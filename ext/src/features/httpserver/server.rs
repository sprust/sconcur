//! The connection side —
//! the per-request hand-off to PHP and the write command that answers it.

use http_body_util::combinators::BoxBody;
use http_body_util::{BodyExt, Full, LengthLimitError, Limited, StreamBody};
use hyper::body::Bytes;
use hyper::service::service_fn;
use hyper::{Request, Response, StatusCode};
use hyper_util::rt::{TokioIo, TokioTimer};
use std::collections::HashMap;
use std::io;
use std::pin::Pin;
use std::sync::atomic::{AtomicBool, AtomicI64, AtomicUsize, Ordering};
use std::sync::{Arc, Mutex, OnceLock};
use std::task::{Context, Poll};
use std::time::Duration;
use tokio::io::{AsyncRead, AsyncWrite, ReadBuf};
use tokio::sync::{Notify, mpsc};
use tokio::time::Sleep;
use tokio_util::sync::CancellationToken;
use tokio_util::task::TaskTracker;

use crate::features::httpserver::listen::Listener;
use crate::features::httpserver::payloads::RequestEvent;
use crate::features::httpserver::requeststats::RequestStats;
use crate::stats::Pusher;

/// Short-circuits every request with a constant 200 "ok" written directly from
/// the connection task — PHP is never called. Rung L0 of the attribution ladder
/// the floor the server gives
/// without PHP. Bench-only; off unless the worker starts with
/// SCONCUR_HTTP_BENCH_L0=1. Read once, at first use.
pub fn bench_ladder_l0() -> bool {
    static FLAG: OnceLock<bool> = OnceLock::new();

    *FLAG.get_or_init(|| std::env::var("SCONCUR_HTTP_BENCH_L0").as_deref() == Ok("1"))
}

/// Default server tuning, used as a fallback when the PHP side sends a zero
/// value. The PHP side normally supplies these (its defaults mirror them).
const DEFAULT_HANDLER_TIMEOUT: Duration = Duration::from_secs(60);

/// Buffers accepted requests handed off by the connection task but not yet
/// pulled by the PHP serve loop. A smoothing buffer for accept bursts, not the
/// real backpressure; beyond it the connection task waits on the send.
const REQUEST_QUEUE_SIZE: usize = 1024;

/// Tags what a write command does to the connection. A one-shot response is a
/// single `Full`; a streamed one is `Head`, then any number of `Chunk`, then
/// `End`.
#[derive(PartialEq, Eq, Clone, Copy)]
pub enum WriteKind {
    Full = 0,
    Head = 1,
    Chunk = 2,
    End = 3,
}

impl WriteKind {
    pub fn from_code(code: i64) -> Option<Self> {
        match code {
            0 => Some(WriteKind::Full),
            1 => Some(WriteKind::Head),
            2 => Some(WriteKind::Chunk),
            3 => Some(WriteKind::End),
            _ => None,
        }
    }
}

pub struct WriteCommand {
    pub kind: WriteKind,
    pub status: u16,
    pub headers: HashMap<String, Vec<String>>,
    pub body: Vec<u8>,
    /// Carries the outcome back to the coroutine that issued the write, so a
    /// streaming handler only continues once its chunk has been taken.
    pub done: tokio::sync::oneshot::Sender<Result<(), String>>,
}

/// The feature's process-wide registries. They live on the Core rather than in
/// statics of their own so that a fork discards them with everything else —
/// a child must not inherit a map of the parent's connections, still less one
/// behind a mutex that may have been locked at the moment of the fork.
///
/// `pending_requests` maps a requestId to the channel its connection task reads
/// the PHP handler's writes from. Keyed per process so httpRespond (arriving on
/// a different flow) can find it, and kept until the response is finished —
/// a streamed one sends several commands through it.
pub struct Registries {
    pending_requests: Mutex<HashMap<String, mpsc::Sender<WriteCommand>>>,
    pub(super) server_states: Mutex<HashMap<String, ServerState>>,
}

impl Registries {
    pub fn new() -> Self {
        Registries {
            pending_requests: Mutex::new(HashMap::new()),
            server_states: Mutex::new(HashMap::new()),
        }
    }

    /// The channel a write goes to. Cloned, not taken: a streamed response
    /// needs the entry to survive its head and chunks, and only the end (or the
    /// connection going away) removes it.
    pub fn writer(&self, request_id: &str) -> Option<mpsc::Sender<WriteCommand>> {
        self.pending_requests.lock().unwrap().get(request_id).cloned()
    }

    pub fn forget(&self, request_id: &str) {
        self.pending_requests.lock().unwrap().remove(request_id);
    }
}

/// Releases the request's registration when the connection task goes away,
/// whatever the reason: the handler answered (the entry is already gone and the
/// removal is a no-op), the handler timed out, or the client disconnected and
/// the connection future was dropped mid-flight.
///
/// The equivalent
/// on a dropped future has to be a guard, and without one every client that
/// hangs up while PHP is still handling leaks one map entry, unbounded.
///
/// It carries the telemetry end as well, and for the same reason: something closes a
/// request's counters with a `defer` in ServeHTTP, which fires once the whole
/// response — a streamed one included — has been written. This guard is dropped
/// at exactly that moment on both paths, because a streamed response moves it
/// into its body stream.
struct PendingGuard {
    registries: &'static Registries,
    request_id: String,
    /// None when no collector is configured: an unwatched server records nothing
    /// and pays no lock per request.
    stats: Option<Arc<RequestStats>>,
    started: std::time::Instant,
}

impl Drop for PendingGuard {
    fn drop(&mut self) {
        self.registries
            .pending_requests
            .lock()
            .unwrap()
            .remove(&self.request_id);

        if let Some(stats) = &self.stats {
            stats.request_ended(&self.request_id, self.started);
        }
    }
}

static REQUEST_COUNTER: AtomicI64 = AtomicI64::new(0);

fn next_request_id(flow_key: &str) -> String {
    format!(
        "{}:r:{}",
        flow_key,
        REQUEST_COUNTER.fetch_add(1, Ordering::Relaxed) + 1
    )
}

/// One running server: what the accept loop needs, and what StopAccepting
/// closes.
pub struct ServerState {
    pub stop_accepting: CancellationToken,
    /// Dropped with the state — which is what stops the push loop when the
    /// server flow ends. An explicit stop would need a guard against the second
    /// stop with a sync.Once; here the lifetime says it.
    pub _pusher: Pusher,
}

/// How long a connection is given to send a request once the server stops accepting.
/// Its client may be about to send one it has every right to an answer to — it just
/// connected, or was queued on the socket, or its next request on a keep-alive
/// connection is already on its way and only not read yet — and closing the connection
/// under it would turn that client away. A client sends as soon as it can, so a second
/// is plenty, and bounds what an idle connection can hold the stop up by.
const STOP_GRACE: Duration = Duration::from_secs(1);

/// Network-level timeouts applied per HTTP connection. `None` disables the
/// corresponding timeout (0 from PHP).
#[derive(Clone, Copy, Default)]
pub struct ServerTimeouts {
    pub read_header: Option<Duration>,
    pub read: Option<Duration>,
    pub write: Option<Duration>,
    pub idle: Option<Duration>,
}

/// Backoff on transient accept() errors (such as EMFILE/ENFILE) so a saturated
/// single-worker Tokio runtime does not livelock at 100% CPU.
const ACCEPT_ERROR_BACKOFF: Duration = Duration::from_millis(50);

/// Default upper bound on concurrent live TCP connections when maxConcurrency
/// is uncapped (0), protecting the process against FD/memory exhaustion.
const DEFAULT_MAX_CONNECTIONS: usize = 4096;

/// Wraps an async socket to enforce a write deadline per response flush without
/// touching reads (header and body reads have their own deadlines). The timer
/// starts on the first write and clears only when `poll_flush` completes, so a
/// slow-reading peer accepting 1 byte per tick cannot reset the clock forever.
struct WriteTimeoutStream<S> {
    inner: S,
    write_timeout: Option<Duration>,
    write_sleep: Option<Pin<Box<Sleep>>>,
}

impl<S> WriteTimeoutStream<S> {
    fn new(inner: S, write_timeout: Option<Duration>) -> Self {
        Self {
            inner,
            write_timeout,
            write_sleep: None,
        }
    }

    fn arm_write_deadline(&mut self) {
        if let Some(timeout) = self.write_timeout
            && self.write_sleep.is_none()
        {
            self.write_sleep = Some(Box::pin(tokio::time::sleep(timeout)));
        }
    }

    fn poll_write_deadline(&mut self, cx: &mut Context<'_>) -> Poll<io::Result<()>> {
        self.arm_write_deadline();

        let Some(sleep) = self.write_sleep.as_mut() else {
            return Poll::Pending;
        };

        match sleep.as_mut().poll(cx) {
            Poll::Ready(()) => {
                self.write_sleep = None;
                Poll::Ready(Err(io::Error::new(
                    io::ErrorKind::TimedOut,
                    "http write timeout",
                )))
            }
            Poll::Pending => Poll::Pending,
        }
    }
}

impl<S: AsyncRead + Unpin> AsyncRead for WriteTimeoutStream<S> {
    fn poll_read(
        mut self: Pin<&mut Self>,
        cx: &mut Context<'_>,
        buf: &mut ReadBuf<'_>,
    ) -> Poll<io::Result<()>> {
        Pin::new(&mut self.inner).poll_read(cx, buf)
    }
}

impl<S: AsyncWrite + Unpin> AsyncWrite for WriteTimeoutStream<S> {
    fn poll_write(
        mut self: Pin<&mut Self>,
        cx: &mut Context<'_>,
        buf: &[u8],
    ) -> Poll<io::Result<usize>> {
        self.arm_write_deadline();

        if let Poll::Ready(Err(error)) = self.poll_write_deadline(cx) {
            return Poll::Ready(Err(error));
        }

        Pin::new(&mut self.inner).poll_write(cx, buf)
    }

    fn poll_flush(mut self: Pin<&mut Self>, cx: &mut Context<'_>) -> Poll<io::Result<()>> {
        match Pin::new(&mut self.inner).poll_flush(cx) {
            Poll::Ready(result) => {
                self.write_sleep = None;
                Poll::Ready(result)
            }
            Poll::Pending => match self.poll_write_deadline(cx) {
                Poll::Ready(Err(error)) => Poll::Ready(Err(error)),
                _ => Poll::Pending,
            },
        }
    }

    fn poll_shutdown(mut self: Pin<&mut Self>, cx: &mut Context<'_>) -> Poll<io::Result<()>> {
        match Pin::new(&mut self.inner).poll_shutdown(cx) {
            Poll::Ready(result) => {
                self.write_sleep = None;
                Poll::Ready(result)
            }
            Poll::Pending => match self.poll_write_deadline(cx) {
                Poll::Ready(Err(error)) => Poll::Ready(Err(error)),
                _ => Poll::Pending,
            },
        }
    }
}

struct ActiveRequestGuard {
    active: Arc<AtomicUsize>,
    notify: Arc<Notify>,
}

impl Drop for ActiveRequestGuard {
    fn drop(&mut self) {
        self.active.fetch_sub(1, Ordering::AcqRel);
        self.notify.notify_one();
    }
}

/// Keeps `ActiveRequestGuard` and the `maxConcurrency` permit alive for the
/// entire response body lifetime (including chunked/SSE streamed responses), so
/// `idle_expired` never severs an active stream and `maxConcurrency` is enforced
/// until the stream actually finishes.
struct GuardedBody {
    inner: ResponseBody,
    _active_guard: ActiveRequestGuard,
    _permit: Option<tokio::sync::OwnedSemaphorePermit>,
}

impl hyper::body::Body for GuardedBody {
    type Data = Bytes;
    type Error = std::convert::Infallible;

    fn poll_frame(
        mut self: Pin<&mut Self>,
        cx: &mut Context<'_>,
    ) -> Poll<Option<Result<hyper::body::Frame<Self::Data>, Self::Error>>> {
        Pin::new(&mut self.inner).poll_frame(cx)
    }

    fn is_end_stream(&self) -> bool {
        self.inner.is_end_stream()
    }

    fn size_hint(&self) -> hyper::body::SizeHint {
        self.inner.size_hint()
    }
}

/// What one connection needs from the server it belongs to, shared by all of them.
#[derive(Clone)]
struct ConnectionContext {
    registries: &'static Registries,
    flow_key: String,
    requests: mpsc::Sender<RequestEvent>,
    timeouts: ServerTimeouts,
    handler_timeout: Duration,
    max_request_body: i64,
    slots: Option<Arc<tokio::sync::Semaphore>>,
    stats: Option<Arc<RequestStats>>,
    stopping: CancellationToken,
    force_close: CancellationToken,
}

/// Runs the accept loop until the flow is cancelled or accepting is stopped.
/// Each accepted connection is served by its own task on the shared runtime,
/// tracked by `connections`, which is closed once the loop ends: its wait() then
/// says when the last connection is gone.
///
/// Once accepting stops, the connections the kernel had queued on the socket and
/// this server had not accepted yet are taken and served (Listener::take_queued),
/// rather than reset with the socket. Then every connection is shut down gracefully
/// (`serve_connection`).
#[allow(clippy::too_many_arguments)]
pub async fn accept_loop(
    registries: &'static Registries,
    mut listener: Listener,
    flow_key: String,
    requests: mpsc::Sender<RequestEvent>,
    timeouts: ServerTimeouts,
    handler_timeout_ms: i64,
    max_request_body: i64,
    max_concurrency: i64,
    stats: Option<Arc<RequestStats>>,
    flow_ctx: CancellationToken,
    stop_accepting: CancellationToken,
    force_close: CancellationToken,
    connections: TaskTracker,
) {
    let context = ConnectionContext {
        registries,
        flow_key,
        requests,
        timeouts,
        handler_timeout: if handler_timeout_ms > 0 {
            Duration::from_millis(handler_timeout_ms as u64)
        } else {
            DEFAULT_HANDLER_TIMEOUT
        },
        max_request_body,
        // Caps requests in flight, which bounds buffered bodies as much as it bounds
        // work: the permit is taken before the body is read, and read_timeout bounds
        // how long a slow body can hold a slot.
        slots: (max_concurrency > 0).then(|| Arc::new(tokio::sync::Semaphore::new(max_concurrency as usize))),
        stats,
        stopping: stop_accepting.clone(),
        force_close,
    };

    let max_connections = if max_concurrency > 0 {
        (max_concurrency as usize).saturating_mul(4).clamp(1024, 8192)
    } else {
        DEFAULT_MAX_CONNECTIONS
    };
    let connection_permits = Arc::new(tokio::sync::Semaphore::new(max_connections));

    loop {
        let conn_permit = tokio::select! {
            biased;

            _ = flow_ctx.cancelled() => break,
            _ = stop_accepting.cancelled() => break,
            permit = connection_permits.clone().acquire_owned() => match permit {
                Ok(permit) => permit,
                Err(_) => break,
            },
        };

        let accepted = tokio::select! {
            biased;

            _ = flow_ctx.cancelled() => break,
            _ = stop_accepting.cancelled() => break,
            accepted = listener.accept() => accepted,
        };

        let Ok((stream, remote_addr)) = accepted else {
            drop(conn_permit);
            // Back off on transient accept errors (EMFILE/ENFILE) so we do not
            // spin at 100% CPU on the single runtime worker thread.
            tokio::select! {
                _ = flow_ctx.cancelled() => break,
                _ = stop_accepting.cancelled() => break,
                _ = tokio::time::sleep(ACCEPT_ERROR_BACKOFF) => {}
            }
            continue;
        };

        let context = context.clone();
        connections.spawn(async move {
            let _conn_permit = conn_permit;
            serve_connection(context, stream, remote_addr).await;
        });
    }

    // A stop, not the flow going away: the clients waiting in the socket's queue are
    // this server's to answer before it closes the socket.
    if !flow_ctx.is_cancelled() {
        for (stream, remote_addr) in listener.take_queued() {
            connections.spawn(serve_connection(context.clone(), stream, remote_addr));
        }
    }

    connections.close();
}

/// Serves one connection until it closes. Once the server stops accepting, every
/// response goes out with `Connection: close` and the connection closes after it, so
/// its client sends its next request to whoever still accepts. A connection still open
/// STOP_GRACE after the stop is then shut down gracefully: one still serving a request
/// finishes it and closes, an idle one closes at once.
async fn serve_connection(context: ConnectionContext, stream: tokio::net::TcpStream, remote_addr: std::net::SocketAddr) {
    let _ = stream.set_nodelay(true);

    let stopping = context.stopping.clone();
    let force_close = context.force_close.clone();
    let timeouts = context.timeouts;
    let active_requests = Arc::new(AtomicUsize::new(0));
    let seen_request = Arc::new(AtomicBool::new(false));
    let activity_notify = Arc::new(Notify::new());

    let svc_active = Arc::clone(&active_requests);
    let svc_seen = Arc::clone(&seen_request);
    let svc_notify = Arc::clone(&activity_notify);

    let service = service_fn(move |request: Request<hyper::body::Incoming>| {
        let context = context.clone();
        let active = Arc::clone(&svc_active);
        let seen = Arc::clone(&svc_seen);
        let notify = Arc::clone(&svc_notify);

        async move {
            seen.store(true, Ordering::Release);
            active.fetch_add(1, Ordering::AcqRel);
            notify.notify_one();

            let active_guard = ActiveRequestGuard { active, notify };

            // Bounded by force_close and handler_timeout so queued requests
            // return 503 instead of being killed silently by idle_expired.
            let permit = match &context.slots {
                Some(slots) => {
                    let acquired = tokio::select! {
                        _ = context.force_close.cancelled() => None,
                        outcome = tokio::time::timeout(
                            context.handler_timeout,
                            slots.clone().acquire_owned(),
                        ) => outcome.ok().and_then(Result::ok),
                    };

                    let Some(permit) = acquired else {
                        let mut response = text_response(
                            StatusCode::SERVICE_UNAVAILABLE,
                            "Service Unavailable",
                        );
                        response.headers_mut().insert(
                            hyper::header::CONNECTION,
                            hyper::header::HeaderValue::from_static("close"),
                        );

                        return Ok::<_, std::convert::Infallible>(response);
                    };

                    Some(permit)
                }
                None => None,
            };

            let mut response = serve_request(
                context.registries,
                request,
                context.flow_key,
                context.requests,
                remote_addr,
                context.timeouts.read,
                context.handler_timeout,
                context.max_request_body,
                context.stats,
            )
            .await;

            // hyper closes a connection after a response that says so.
            if context.stopping.is_cancelled() {
                response
                    .headers_mut()
                    .insert(hyper::header::CONNECTION, hyper::header::HeaderValue::from_static("close"));
            }

            let response = response.map(|body| {
                BodyExt::boxed(GuardedBody {
                    inner: body,
                    _active_guard: active_guard,
                    _permit: permit,
                })
            });

            Ok::<_, std::convert::Infallible>(response)
        }
    });

    let mut builder = hyper::server::conn::http1::Builder::new();
    builder.timer(TokioTimer::new());

    // Always set explicitly: passing None disables hyper's default 30s
    // header_read_timeout when readHeaderTimeoutMs == 0 so long idle keep-alive
    // connections are governed only by idleTimeoutMs.
    builder.header_read_timeout(timeouts.read_header);

    let io = TokioIo::new(WriteTimeoutStream::new(stream, timeouts.write));
    let connection = builder.serve_connection(io, service);

    tokio::pin!(connection);

    let idle_expired = async {
        loop {
            if active_requests.load(Ordering::Acquire) > 0 {
                activity_notify.notified().await;
                continue;
            }

            // Before the first request arrives, bound a silent connection by
            // read_header (or idle if read_header is disabled); between keep-alive
            // requests, bound by idle.
            let wait = if !seen_request.load(Ordering::Acquire) {
                timeouts.read_header.or(timeouts.idle)
            } else {
                timeouts.idle
            };

            let Some(duration) = wait else {
                activity_notify.notified().await;
                continue;
            };

            tokio::select! {
                _ = tokio::time::sleep(duration) => {
                    if active_requests.load(Ordering::Acquire) == 0 {
                        break;
                    }
                }
                _ = activity_notify.notified() => {}
            }
        }
    };

    tokio::pin!(idle_expired);

    tokio::select! {
        _ = connection.as_mut() => return,
        _ = force_close.cancelled() => return,
        _ = &mut idle_expired => {
            connection.as_mut().graceful_shutdown();
            let _ = tokio::select! {
                _ = connection.as_mut() => {},
                _ = force_close.cancelled() => {},
                _ = tokio::time::sleep(STOP_GRACE) => {},
            };
            return;
        }
        _ = stopping.cancelled() => {}
    }

    // A request that comes now is answered with `Connection: close`, and the connection
    // ends after it.
    tokio::select! {
        _ = connection.as_mut() => return,
        _ = force_close.cancelled() => return,
        _ = tokio::time::sleep(STOP_GRACE) => {}
    }

    connection.as_mut().graceful_shutdown();

    let _ = tokio::select! {
        _ = connection.as_mut() => {},
        _ = force_close.cancelled() => {},
    };
}

/// A response body is either one buffer or a stream of chunks, so it is boxed.
/// Infallible: nothing this server produces can fail mid-body — a stream that
/// ends early simply ends.
pub type ResponseBody = BoxBody<Bytes, std::convert::Infallible>;

/// Percent-decodes a request path.
///
/// The handler is given the path already decoded, and both the
/// request event PHP receives and the access line are built from it. hyper keeps
/// the raw path, so decoding here is not a nicety — without it `%2F` reaches an
/// application router as three characters, and an encoded newline slips into the
/// log unescaped because there is no control character left to escape.
///
/// An invalid escape is left as written, the way a permissive decoder should:
/// the alternative is rejecting a request over a log detail.
fn decode_path(path: &str) -> String {
    if !path.contains('%') {
        return path.to_string();
    }

    let raw = path.as_bytes();
    let mut decoded: Vec<u8> = Vec::with_capacity(raw.len());
    let mut index = 0;

    while index < raw.len() {
        if raw[index] == b'%' && index + 2 < raw.len() {
            let high = (raw[index + 1] as char).to_digit(16);
            let low = (raw[index + 2] as char).to_digit(16);

            if let (Some(high), Some(low)) = (high, low) {
                decoded.push((high * 16 + low) as u8);
                index += 3;

                continue;
            }
        }

        decoded.push(raw[index]);
        index += 1;
    }

    String::from_utf8_lossy(&decoded).into_owned()
}

/// One access-log line for a finished request:
/// `<ISO-start-time> <method> <path> <status> <ms>ms`. The method and the path
/// are escaped, so a crafted request cannot forge a line of its own.
fn access_line(
    started_at: std::time::SystemTime,
    elapsed: std::time::Duration,
    method: &str,
    path: &str,
    status: u16,
) -> String {
    format!(
        "{} {} {} {} {:.2}ms\n",
        crate::logger::timestamp(started_at),
        crate::logger::sanitize(method),
        crate::logger::sanitize(path),
        status,
        elapsed.as_secs_f64() * 1000.0,
    )
}

#[allow(clippy::too_many_arguments)]
async fn serve_request(
    registries: &'static Registries,
    request: Request<hyper::body::Incoming>,
    flow_key: String,
    requests: mpsc::Sender<RequestEvent>,
    remote_addr: std::net::SocketAddr,
    read_timeout: Option<Duration>,
    handler_timeout: Duration,
    max_request_body: i64,
    stats: Option<Arc<RequestStats>>,
) -> Response<ResponseBody> {
    let started_at = std::time::SystemTime::now();
    let started = std::time::Instant::now();
    let deadline = std::time::Instant::now() + handler_timeout;

    if bench_ladder_l0() {
        let response = text_response(StatusCode::OK, "ok");

        crate::logger::access(access_line(
            started_at,
            started.elapsed(),
            request.method().as_str(),
            &decode_path(request.uri().path()),
            response.status().as_u16(),
        ));

        return response;
    }

    let request_id = next_request_id(&flow_key);

    let method = request.method().to_string();
    let proto = format!("{:?}", request.version());
    let path = decode_path(request.uri().path());
    let query = request.uri().query().unwrap_or_default().to_string();

    let mut headers: Vec<(String, Vec<String>)> = Vec::with_capacity(request.headers().len());
    let mut host = String::new();

    for (name, value) in request.headers() {
        let name = name.as_str().to_string();
        let value = value.to_str().unwrap_or_default().to_string();

        if name.eq_ignore_ascii_case("host") {
            host = value.clone();
        }

        match headers.iter_mut().find(|(existing, _)| *existing == name) {
            Some((_, values)) => values.push(value),
            None => headers.push((name, vec![value])),
        }
    }

    // Refused on the declared length before a byte is read, and again on what
    // actually arrived — a chunked body declares nothing.
    let declared = request
        .headers()
        .get(hyper::header::CONTENT_LENGTH)
        .and_then(|value| value.to_str().ok())
        .and_then(|value| value.parse::<i64>().ok());

    if max_request_body > 0 && declared.is_some_and(|length| length > max_request_body) {
        return error_close_response(
            StatusCode::PAYLOAD_TOO_LARGE,
            "Payload Too Large",
            started_at,
            started,
            &method,
            &path,
        );
    }

    let body = match collect_body(request.into_body(), max_request_body, read_timeout).await {
        Ok(bytes) => bytes,
        Err(BodyReadError::TooLarge) => {
            return error_close_response(
                StatusCode::PAYLOAD_TOO_LARGE,
                "Payload Too Large",
                started_at,
                started,
                &method,
                &path,
            );
        }
        Err(BodyReadError::TimedOut) => {
            return error_close_response(
                StatusCode::REQUEST_TIMEOUT,
                "Request Timeout",
                started_at,
                started,
                &method,
                &path,
            );
        }
        Err(BodyReadError::ReadFailed) => {
            return error_close_response(
                StatusCode::BAD_REQUEST,
                "Bad Request",
                started_at,
                started,
                &method,
                &path,
            );
        }
    };

    // Capacity one: a write hands over and waits for the next, which is the
    // backpressure a streaming handler needs — it must not run ahead of the
    // client.
    let (writes_tx, mut writes_rx) = mpsc::channel::<WriteCommand>(1);

    registries
        .pending_requests
        .lock()
        .unwrap()
        .insert(request_id.clone(), writes_tx);

    if let Some(stats) = &stats {
        stats.request_began(&request_id, started);
    }

    let pending_guard = PendingGuard {
        registries,
        request_id: request_id.clone(),
        stats,
        started,
    };

    let event = RequestEvent {
        request_id: request_id.clone(),
        method,
        path,
        query,
        headers,
        body,
        body_key: String::new(),
        remote_addr: remote_addr.to_string(),
        host,
        proto,
    };

    let log_method = event.method.clone();
    let log_path = event.path.clone();

    let response = match tokio::time::timeout(handler_timeout, requests.send(event)).await {
        Ok(Ok(())) => {
            let remaining = deadline.saturating_duration_since(std::time::Instant::now());
            match tokio::time::timeout(remaining, writes_rx.recv()).await {
                Ok(Some(command)) if command.kind == WriteKind::Head => {
                    // A streamed response: the head goes out now and the body is
                    // fed by the chunks that follow. The guard moves into the body,
                    // so the registration lives exactly as long as the stream.
                    stream_response(command, writes_rx, pending_guard, deadline)
                }
                Ok(Some(command)) => build_response(command),
                // The handler never answered, or the request was dropped without
                // one. The guard releases the registration either way.
                _ => text_response(StatusCode::GATEWAY_TIMEOUT, "Gateway Timeout"),
            }
        }
        Ok(Err(_)) => text_response(StatusCode::SERVICE_UNAVAILABLE, "Service Unavailable"),
        Err(_) => text_response(StatusCode::GATEWAY_TIMEOUT, "Gateway Timeout"),
    };

    crate::logger::access(access_line(
        started_at,
        started.elapsed(),
        &log_method,
        &log_path,
        response.status().as_u16(),
    ));

    response
}

/// Builds the streamed response: status and headers now, body chunks as they
/// arrive. The absence of a Content-Length is what makes it a chunked transfer,
/// which is the observable difference a caller checks for.
fn stream_response(
    head: WriteCommand,
    writes: mpsc::Receiver<WriteCommand>,
    guard: PendingGuard,
    deadline: std::time::Instant,
) -> Response<ResponseBody> {
    let mut builder = Response::builder()
        .status(StatusCode::from_u16(head.status).unwrap_or(StatusCode::OK));

    for (name, values) in &head.headers {
        for value in values {
            builder = builder.header(name.as_str(), value.as_str());
        }
    }

    let body = StreamBody::new(futures_util::stream::unfold(
        (writes, guard),
        move |(mut writes, guard)| async move {
            // The same deadline that bounds a one-shot handler bounds this one,
            // or a handler that stops writing would hold the connection open
            // for as long as it liked.
            let command = tokio::time::timeout_at(deadline.into(), writes.recv())
                .await
                .ok()
                .flatten()?;

            match command.kind {
                WriteKind::Chunk => {
                    let _ = command.done.send(Ok(()));

                    Some((
                        Ok(hyper::body::Frame::data(Bytes::from(command.body))),
                        (writes, guard),
                    ))
                }
                // End, or anything else arriving mid-stream, finishes the body.
                _ => {
                    let _ = command.done.send(Ok(()));

                    None
                }
            }
        },
    ));

    match builder.body(BodyExt::boxed(body)) {
        Ok(response) => {
            let _ = head.done.send(Ok(()));
            response
        }
        Err(error) => {
            let _ = head.done.send(Err(error.to_string()));
            text_response(StatusCode::INTERNAL_SERVER_ERROR, "Internal Server Error")
        }
    }
}

fn build_response(command: WriteCommand) -> Response<ResponseBody> {
    let mut builder = Response::builder()
        .status(StatusCode::from_u16(command.status).unwrap_or(StatusCode::OK));

    let mut has_content_type = false;

    for (name, values) in &command.headers {
        if name.eq_ignore_ascii_case("content-type") {
            has_content_type = true;
        }

        for value in values {
            builder = builder.header(name.as_str(), value.as_str());
        }
    }

    // net/http sniffs a Content-Type when the handler set none, so a response
    // it writes carries 39 bytes this one otherwise would not. That difference
    // lands directly in the ladder's transfer figures, so the header is
    // mirrored here to keep the two servers byte-comparable.
    //
    // Simplification: the body is assumed to be text rather than sniffed.
    // The only body any spike feature emits is the ladder's constant.
    if !has_content_type && !command.body.is_empty() {
        builder = builder.header("Content-Type", "text/plain; charset=utf-8");
    }

    let body = BodyExt::boxed(Full::new(Bytes::from(command.body)));

    match builder.body(body) {
        Ok(response) => {
            let _ = command.done.send(Ok(()));
            response
        }
        Err(error) => {
            let _ = command.done.send(Err(error.to_string()));
            text_response(StatusCode::INTERNAL_SERVER_ERROR, "Internal Server Error")
        }
    }
}

#[derive(Debug, PartialEq, Eq)]
enum BodyReadError {
    TooLarge,
    TimedOut,
    ReadFailed,
}

async fn collect_body<B>(
    body: B,
    max_request_body: i64,
    read_timeout: Option<Duration>,
) -> Result<Vec<u8>, BodyReadError>
where
    B: hyper::body::Body + Send,
    B::Error: Into<Box<dyn std::error::Error + Send + Sync>>,
{
    let read_future = async {
        if max_request_body > 0 {
            let limited = Limited::new(body, max_request_body as usize);

            match limited.collect().await {
                Ok(collected) => Ok(collected.to_bytes().to_vec()),
                Err(error) => {
                    if error.downcast_ref::<LengthLimitError>().is_some() {
                        Err(BodyReadError::TooLarge)
                    } else {
                        Err(BodyReadError::ReadFailed)
                    }
                }
            }
        } else {
            match body.collect().await {
                Ok(collected) => Ok(collected.to_bytes().to_vec()),
                Err(_) => Err(BodyReadError::ReadFailed),
            }
        }
    };

    match read_timeout {
        Some(timeout) => match tokio::time::timeout(timeout, read_future).await {
            Ok(result) => result,
            Err(_) => Err(BodyReadError::TimedOut),
        },
        None => read_future.await,
    }
}

/// Logs and returns an error response with `Connection: close`, used when a
/// request body exceeds the limit, times out, or fails to decode.
fn error_close_response(
    status: StatusCode,
    message: &'static str,
    started_at: std::time::SystemTime,
    started: std::time::Instant,
    method: &str,
    path: &str,
) -> Response<ResponseBody> {
    let mut response = text_response(status, message);

    response
        .headers_mut()
        .insert(hyper::header::CONNECTION, hyper::header::HeaderValue::from_static("close"));

    crate::logger::access(access_line(
        started_at,
        started.elapsed(),
        method,
        path,
        response.status().as_u16(),
    ));

    response
}

fn text_response(status: StatusCode, body: &'static str) -> Response<ResponseBody> {
    Response::builder()
        .status(status)
        // Same reason as in build_response: net/http would sniff this header,
        // and the L0 rung must put the same bytes on the wire as the full one.
        .header("Content-Type", "text/plain; charset=utf-8")
        .body(BodyExt::boxed(Full::new(Bytes::from_static(body.as_bytes()))))
        .expect("static response is always valid")
}

pub const fn request_queue_size() -> usize {
    REQUEST_QUEUE_SIZE
}

#[cfg(test)]
mod tests {
    use super::*;
    use tokio::io::AsyncWriteExt;

    #[tokio::test]
    async fn collect_body_rejects_oversize_stream_without_buffering_past_limit() {
        let chunks: Vec<Result<hyper::body::Frame<Bytes>, io::Error>> = vec![
            Ok(hyper::body::Frame::data(Bytes::from_static(b"12345"))),
            Ok(hyper::body::Frame::data(Bytes::from_static(b"67890"))),
            Ok(hyper::body::Frame::data(Bytes::from_static(b"overflow"))),
        ];
        let body = StreamBody::new(futures_util::stream::iter(chunks));

        let result = collect_body(body, 10, Some(Duration::from_secs(1))).await;

        assert_eq!(result, Err(BodyReadError::TooLarge));
    }

    #[tokio::test]
    async fn collect_body_returns_read_failed_instead_of_empty_bytes() {
        let chunks: Vec<Result<hyper::body::Frame<Bytes>, io::Error>> = vec![
            Ok(hyper::body::Frame::data(Bytes::from_static(b"part"))),
            Err(io::Error::new(io::ErrorKind::UnexpectedEof, "client reset")),
        ];
        let body = StreamBody::new(futures_util::stream::iter(chunks));

        let result = collect_body(body, 1024, Some(Duration::from_secs(1))).await;

        assert_eq!(result, Err(BodyReadError::ReadFailed));
    }

    #[tokio::test]
    async fn collect_body_enforces_read_timeout() {
        let stream = futures_util::stream::unfold((), |()| async {
            tokio::time::sleep(Duration::from_secs(5)).await;
            Some((Ok::<_, io::Error>(hyper::body::Frame::data(Bytes::from_static(b"late"))), ()))
        });
        let body = StreamBody::new(stream);

        let result = collect_body(body, 1024, Some(Duration::from_millis(30))).await;

        assert_eq!(result, Err(BodyReadError::TimedOut));
    }

    #[tokio::test]
    async fn write_timeout_stream_fails_when_peer_stalls() {
        let (client, _server) = tokio::io::duplex(16);
        let mut stream = WriteTimeoutStream::new(client, Some(Duration::from_millis(30)));
        let big = vec![b'x'; 1024];

        let err = stream.write_all(&big).await.expect_err("expected write timeout");

        assert_eq!(err.kind(), io::ErrorKind::TimedOut);
    }

    #[tokio::test]
    async fn guarded_body_keeps_active_count_and_permit_until_dropped() {
        let active = Arc::new(AtomicUsize::new(1));
        let notify = Arc::new(Notify::new());
        let slots = Arc::new(tokio::sync::Semaphore::new(1));
        let permit = slots.clone().acquire_owned().await.unwrap();

        let chunks: Vec<Result<hyper::body::Frame<Bytes>, std::convert::Infallible>> = vec![
            Ok(hyper::body::Frame::data(Bytes::from_static(b"chunk-1"))),
            Ok(hyper::body::Frame::data(Bytes::from_static(b"chunk-2"))),
        ];
        let mut body = GuardedBody {
            inner: BodyExt::boxed(StreamBody::new(futures_util::stream::iter(chunks))),
            _active_guard: ActiveRequestGuard {
                active: Arc::clone(&active),
                notify: Arc::clone(&notify),
            },
            _permit: Some(permit),
        };

        assert_eq!(active.load(Ordering::Acquire), 1);
        assert_eq!(slots.available_permits(), 0);

        let first = body.frame().await.unwrap().unwrap().into_data().unwrap();
        assert_eq!(first, Bytes::from_static(b"chunk-1"));
        assert_eq!(active.load(Ordering::Acquire), 1);
        assert_eq!(slots.available_permits(), 0);

        let second = body.frame().await.unwrap().unwrap().into_data().unwrap();
        assert_eq!(second, Bytes::from_static(b"chunk-2"));
        assert!(body.frame().await.is_none());

        drop(body);

        assert_eq!(active.load(Ordering::Acquire), 0);
        assert_eq!(slots.available_permits(), 1);
    }
}
