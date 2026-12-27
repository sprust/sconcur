//! Process-wide state, and what it takes to survive a `fork`.
//!
//! A runtime started inside `dlopen` would already have threads in the process
//! by the time PHP's `MINIT` runs — which is what makes `pcntl_fork` after
//! loading unsafe, and what rules FPM and mod_php out.
//! Nothing here starts until the first push, so a process that loads the
//! extension and forks without using it hands each child a clean slate.
//!
//! A fork *after* first use is the harder case and is handled explicitly: only
//! the forking thread survives into the child, so the inherited runtime is a
//! shell with no worker threads behind it. A `pthread_atfork` child handler
//! flags that, and the next access rebuilds everything.
//!
//! The old state is **leaked, never dropped**: dropping a `tokio::Runtime`
//! joins its worker threads, and in the child those threads do not exist — the
//! join would block forever. Leaking is correct here, not sloppy: the child's
//! copy-on-write image already holds those pages, and the process either
//! rebuilds and runs, or exits.

use std::sync::atomic::{AtomicBool, AtomicPtr, Ordering};
use std::sync::{Arc, Mutex, Once, RwLock};

use crate::features::amqp;
use crate::features::files;
use crate::features::httpclient;
use crate::features::httpserver;
use crate::features::mongodb;
use crate::features::redis;
use crate::features::socketclient;
use crate::features::socketserver;
use crate::features::sql;
use crate::features::wsclient;
use crate::features::wsserver;
use crate::handler::Handler;
use crate::logger::Logger;
use crate::states::States;
use crate::stats;

pub struct Core {
    runtime: tokio::runtime::Runtime,
    /// Behind a lock only because `destroy()` replaces it; every export takes an
    /// uncontended read (PHP is NTS — one thread issues them all).
    handler: RwLock<Arc<Handler>>,
    /// The HTTP feature's registries live here rather than in their own statics
    /// so a fork throws them away with everything else, instead of leaving the
    /// child holding a map of the parent's connections behind a mutex that may
    /// have been locked at the moment of the fork.
    http: httpserver::HttpRegistries,
    /// The SQL feature's pools and live transactions, here for the same reason:
    /// a pool handle and an open transaction belong to the process that made
    /// them, and a child must start with neither.
    sql: sql::Registries,
    /// The MongoDB clients, here for the same reason: a driver topology
    /// belongs to the process that opened it.
    mongodb: mongodb::Registries,
    /// The socket server's connections and listeners, for the same reason.
    socketserver: socketserver::Registries,
    /// The WebSocket server's connections and listeners, for the same reason.
    wsserver: wsserver::Registries,
    /// The socket client's dialed connections, for the same reason.
    socketclient: socketclient::Registries,
    /// The WebSocket client's dialed connections, for the same reason.
    wsclient: wsclient::Registries,
    /// The HTTP client's pooled clients and open uploads, for the same reason.
    httpclient: httpclient::Registries,
    files: files::writer::Registries,
    /// The AMQP connections, channels and supervised delivery streams, for the
    /// same reason: a socket to the broker and the channels multiplexed over it
    /// belong to the process that opened them.
    amqp: amqp::Registries,
    /// The Redis connections — the pooled multiplexed ones, the dedicated ones
    /// the blocking commands hold, and the live subscriptions — for the same
    /// reason: every one of them is a socket this process opened.
    redis: redis::Registries,
    /// The streams `next()` drives — cursor batches, request-body chunks, client
    /// message streams — for the same reason: each reads from a connection this
    /// process opened, and the map sits behind a mutex a runtime thread may have
    /// held at the moment of a fork.
    states: States,
    /// The telemetry push loop's registrations, for the same reason: a child that
    /// inherited them would find the loop marked as running, start none of its own
    /// and report nothing.
    stats: stats::Registry,
    /// The access-log sink, for the same reason: its writer is a thread, and a child
    /// has none, so the lines it queued to an inherited channel would never be
    /// written.
    logger: Logger,
}

/// The core of this process, null until the first build. A plain pointer rather
/// than a lock around one: a runtime thread reads it on every call into a
/// registry, and a read lock held by one at the moment of a fork would be held
/// forever in the child, where the rebuild then waits on it.
static CORE: AtomicPtr<Core> = AtomicPtr::new(std::ptr::null_mut());

/// Serializes the builds. Only the PHP thread ever builds: the runtime does not
/// exist before the first build, and after a fork the forking thread is the only
/// one left. No other thread can be holding this when a fork happens.
static BUILD: Mutex<()> = Mutex::new(());

/// Set by the `pthread_atfork` child handler. Checked with a relaxed load on
/// every access — one atomic against a crossing measured in microseconds.
static FORKED_IN_CHILD: AtomicBool = AtomicBool::new(false);

static REGISTER_ATFORK: Once = Once::new();

/// Runs in the child right after `fork`, where only async-signal-safe work is
/// allowed. A single relaxed store qualifies; the rebuild itself happens later,
/// on the child's next access, in ordinary code.
extern "C" fn on_fork_in_child() {
    FORKED_IN_CHILD.store(true, Ordering::Relaxed);
}

pub fn get() -> &'static Core {
    built().unwrap_or_else(build)
}

/// The core this process has built, or None when it has built none: never used,
/// or forked from a process that had one and not used since.
///
/// For the exports that only act on work already running. With none running
/// there is nothing to act on, and building a core to find that out would start
/// the runtime's threads in a process that may be about to fork.
pub fn built() -> Option<&'static Core> {
    if FORKED_IN_CHILD.load(Ordering::Relaxed) {
        return None;
    }

    let core = CORE.load(Ordering::Acquire);

    // Set once from a leaked box and only ever replaced by another one, so a
    // non-null pointer is valid for the life of the process.
    unsafe { core.as_ref() }
}

/// Stops active flows/handlers and joins the logger thread during module
/// shutdown. Does nothing if no core was built in this process (or if this
/// process is a freshly forked child).
pub fn shutdown() {
    let Some(core) = built() else {
        return;
    };

    core.handler().destroy();
    core.replace_handler();
    core.logger().shutdown();
}

#[cold]
fn build() -> &'static Core {
    // A build that panicked leaves nothing half-done behind it: the pointer is
    // only stored once the core is whole.
    let _build = BUILD.lock().unwrap_or_else(|poisoned| poisoned.into_inner());

    // Racing callers: the first one through clears the flag and rebuilds, the
    // rest find the fresh core already in the slot.
    if FORKED_IN_CHILD.swap(false, Ordering::Relaxed) {
        // Forget the pointer, not the value. See the module comment.
        CORE.store(std::ptr::null_mut(), Ordering::Release);
    }

    if let Some(core) = unsafe { CORE.load(Ordering::Acquire).as_ref() } {
        return core;
    }

    // Registered once per process image. A child inherits the registration, so
    // a fork of a fork is covered without registering again — and `Once` is
    // inherited already-completed, which is exactly the behaviour wanted.
    REGISTER_ATFORK.call_once(|| unsafe {
        libc::pthread_atfork(None, None, Some(on_fork_in_child));
    });

    let core: &'static Core = Box::leak(Box::new(Core::new()));

    CORE.store(core as *const Core as *mut Core, Ordering::Release);

    core
}

impl Core {
    fn new() -> Self {
        // One thread, because one process per core is the deployment model: the
        // worker master starts as many workers as there are cores, and the PHP
        // side of each is a single thread anyway.
        //
        // This used to follow `available_parallelism`, which reads the affinity
        // mask. That only gave the right answer
        // under `taskset`, which the benchmark harness does and the worker
        // master does not — so the number was right in every measurement and
        // wrong in production, where an N-core box ran N processes of N threads
        // each.
        //
        // Measured on the empty endpoint, unpinned, 12 workers: +4.2% rps at
        // -8.6% CPU per request. Neutral where the runtime has real work to
        // schedule — /all (six DB operations per request) and a single process
        // decoding fifty 1 MiB results at once both land inside the noise.
        //
        // SCONCUR_RUNTIME_THREADS raises it, which is what a single long-lived
        // process wants if it expects the extension to use more than one core.
        let worker_threads = std::env::var("SCONCUR_RUNTIME_THREADS")
            .ok()
            .and_then(|value| value.parse::<usize>().ok())
            .unwrap_or(1)
            .max(1);

        // One crypto provider for the process, chosen here rather than left to
        // whichever dependency initializes TLS first. rustls refuses to guess
        // when a build carries more than one, and says so on every connection;
        // ring is the one lapin and the MongoDB driver already ask for.
        //
        // The error means another provider was installed first — nothing to do
        // about it here, and nothing worth failing the whole runtime over.
        let _ = rustls::crypto::ring::default_provider().install_default();

        // The runtime's blocking pool. Every file syscall lands here, because
        // tokio::fs hands each one to it rather than to a worker thread — which
        // is what keeps a read from a cold disk from standing in front of the
        // whole runtime, with one worker thread by default.
        //
        // It is the process's pool, not the file feature's: hyper resolves names
        // on it, and so does anything else that hands over blocking work. Left
        // at tokio's own 512 for that reason. Lowering it to bound file fan-out
        // — which an earlier version did, at 64 — bounds name resolution for
        // every other feature in the same breath.
        let blocking_threads = std::env::var("SCONCUR_BLOCKING_THREADS")
            .ok()
            .and_then(|value| value.parse::<usize>().ok())
            .unwrap_or(512)
            .max(1);

        let runtime = tokio::runtime::Builder::new_multi_thread()
            .worker_threads(worker_threads)
            .max_blocking_threads(blocking_threads)
            .enable_all()
            .thread_name("sconcur")
            .build()
            .expect("sconcur: failed to build the async runtime");

        Core {
            runtime,
            handler: RwLock::new(Arc::new(Handler::new())),
            http: httpserver::HttpRegistries::new(),
            sql: sql::Registries::new(),
            mongodb: mongodb::Registries::new(),
            socketserver: socketserver::Registries::new(),
            wsserver: wsserver::Registries::new(),
            socketclient: socketclient::Registries::new(),
            wsclient: wsclient::Registries::new(),
            httpclient: httpclient::Registries::new(),
            files: files::writer::Registries::new(),
            amqp: amqp::Registries::new(),
            redis: redis::Registries::new(),
            states: States::new(),
            stats: stats::Registry::new(),
            logger: Logger::new(),
        }
    }

    pub fn runtime(&'static self) -> &'static tokio::runtime::Runtime {
        &self.runtime
    }

    pub fn handler(&'static self) -> Arc<Handler> {
        self.handler.read().unwrap().clone()
    }

    pub fn http(&'static self) -> &'static httpserver::HttpRegistries {
        &self.http
    }

    pub fn sql(&'static self) -> &'static sql::Registries {
        &self.sql
    }

    pub fn mongodb(&'static self) -> &'static mongodb::Registries {
        &self.mongodb
    }

    pub fn socketserver(&'static self) -> &'static socketserver::Registries {
        &self.socketserver
    }

    pub fn wsserver(&'static self) -> &'static wsserver::Registries {
        &self.wsserver
    }

    pub fn socketclient(&'static self) -> &'static socketclient::Registries {
        &self.socketclient
    }

    pub fn wsclient(&'static self) -> &'static wsclient::Registries {
        &self.wsclient
    }

    pub fn files(&'static self) -> &'static files::writer::Registries {
        &self.files
    }

    pub fn httpclient(&'static self) -> &'static httpclient::Registries {
        &self.httpclient
    }

    pub fn amqp(&'static self) -> &'static amqp::Registries {
        &self.amqp
    }

    pub fn redis(&'static self) -> &'static redis::Registries {
        &self.redis
    }

    pub fn states(&'static self) -> &'static States {
        &self.states
    }

    pub fn stats(&'static self) -> &'static stats::Registry {
        &self.stats
    }

    pub fn logger(&'static self) -> &'static Logger {
        &self.logger
    }

    /// Mirrors Handler.fresh(): the destroyed handler is dropped and a new one
    /// takes its place, so the next push starts from a clean registry and a
    /// fresh results channel. The runtime is kept — `destroy()` ends the work,
    /// not the process.
    pub fn replace_handler(&'static self) {
        *self.handler.write().unwrap() = Arc::new(Handler::new());
    }
}
