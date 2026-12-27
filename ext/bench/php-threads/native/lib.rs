//! Experimental PHP interpreter threads. No Zend values enter this module.

use std::ffi::{c_int, c_void};
use std::collections::HashMap;
use std::sync::{Arc, Mutex, OnceLock, mpsc};
use std::sync::atomic::{AtomicU64, AtomicUsize, Ordering};
use std::time::Duration;

struct Context {
    sender: mpsc::Sender<Completion>,
    receiver: Mutex<mpsc::Receiver<Completion>>,
    cancel: tokio::sync::watch::Sender<bool>,
}

#[derive(Clone, Copy, Debug, Default, PartialEq)]
#[repr(C)]
pub struct Completion {
    context_id: u64,
    task_id: u64,
}

static CONTEXTS: OnceLock<Mutex<HashMap<u64, Arc<Context>>>> = OnceLock::new();
static NEXT_CONTEXT: AtomicU64 = AtomicU64::new(1);
static TIMERS: AtomicUsize = AtomicUsize::new(0);
static RUNTIME: OnceLock<Mutex<Option<tokio::runtime::Runtime>>> = OnceLock::new();

fn contexts() -> &'static Mutex<HashMap<u64, Arc<Context>>> {
    CONTEXTS.get_or_init(|| Mutex::new(HashMap::new()))
}

fn spawn(future: impl std::future::Future<Output = ()> + Send + 'static) {
    let mut runtime = RUNTIME.get_or_init(|| Mutex::new(None)).lock().unwrap();
    runtime.get_or_insert_with(|| tokio::runtime::Builder::new_multi_thread()
        .worker_threads(1).enable_time().build().expect("probe runtime")).spawn(future);
}

/// Stop native threads before the module's code can be unloaded. Worker request
/// teardown only closes that worker's context; it must never call this.
#[unsafe(no_mangle)]
pub extern "C" fn sconcur_probe_shutdown() {
    let _ = std::panic::catch_unwind(|| {
        for (_, context) in contexts().lock().unwrap().drain() {
            context.cancel.send_replace(true);
        }
        if let Some(slot) = RUNTIME.get() {
            let runtime = slot.lock().unwrap().take();
            drop(runtime);
        }
    });
}

#[unsafe(no_mangle)]
pub extern "C" fn sconcur_probe_context_open() -> u64 {
    std::panic::catch_unwind(|| {
        let id = NEXT_CONTEXT.fetch_add(1, Ordering::Relaxed);
        let (sender, receiver) = mpsc::channel();
        let (cancel, _) = tokio::sync::watch::channel(false);
        contexts().lock().unwrap().insert(id, Arc::new(Context {
            sender, receiver: Mutex::new(receiver), cancel,
        }));
        id
    }).unwrap_or(0)
}

#[unsafe(no_mangle)]
pub extern "C" fn sconcur_probe_context_close(id: u64) {
    let _ = std::panic::catch_unwind(|| {
        if let Some(context) = contexts().lock().unwrap().remove(&id) {
            context.cancel.send_replace(true);
        }
    });
}

struct TimerGuard;
impl Drop for TimerGuard {
    fn drop(&mut self) {
        TIMERS.fetch_sub(1, Ordering::SeqCst);
    }
}

#[unsafe(no_mangle)]
pub extern "C" fn sconcur_probe_timer(id: u64, task: u64, delay_us: u64) -> c_int {
    std::panic::catch_unwind(|| {
        let Some(context) = contexts().lock().unwrap().get(&id).cloned() else {
            return -1;
        };
        let mut cancel = context.cancel.subscribe();
        TIMERS.fetch_add(1, Ordering::SeqCst);
        let guard = TimerGuard;
        spawn(async move {
            let _guard = guard;
            if *cancel.borrow() {
                return;
            }
            tokio::select! {
                biased;
                _ = cancel.changed() => {}
                _ = tokio::time::sleep(Duration::from_micros(delay_us)) => {
                    let _ = context.sender.send(Completion { context_id: id, task_id: task });
                }
            }
        });
        0
    }).unwrap_or(-1)
}

#[unsafe(no_mangle)]
pub extern "C" fn sconcur_probe_wait(id: u64) -> Completion {
    std::panic::catch_unwind(|| {
        let Some(context) = contexts().lock().unwrap().get(&id).cloned() else {
            return Completion::default();
        };
        context.receiver.lock().unwrap().recv_timeout(Duration::from_secs(2)).unwrap_or_default()
    }).unwrap_or_default()
}

#[unsafe(no_mangle)]
pub extern "C" fn sconcur_probe_context_count() -> usize {
    std::panic::catch_unwind(|| contexts().lock().unwrap().len()).unwrap_or(usize::MAX)
}

#[unsafe(no_mangle)]
pub extern "C" fn sconcur_probe_timer_count() -> usize {
    TIMERS.load(Ordering::SeqCst)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn colliding_local_task_ids_keep_their_owner() {
        let left = sconcur_probe_context_open();
        let right = sconcur_probe_context_open();
        assert_ne!(left, right);
        assert_eq!(sconcur_probe_timer(left, 1, 1000), 0);
        assert_eq!(sconcur_probe_timer(right, 1, 1000), 0);
        assert_eq!(sconcur_probe_wait(left), Completion { context_id: left, task_id: 1 });
        assert_eq!(sconcur_probe_wait(right), Completion { context_id: right, task_id: 1 });
        sconcur_probe_context_close(left);
        sconcur_probe_context_close(right);
    }

    #[test]
    fn closing_a_context_with_pending_work_preserves_its_sibling() {
        let leaving = sconcur_probe_context_open();
        let survivor = sconcur_probe_context_open();
        assert_eq!(sconcur_probe_timer(leaving, 1, 1_000_000), 0);
        assert_eq!(sconcur_probe_timer(survivor, 1, 1000), 0);
        sconcur_probe_context_close(leaving);
        assert_eq!(sconcur_probe_wait(leaving), Completion::default());
        assert_eq!(sconcur_probe_wait(survivor), Completion { context_id: survivor, task_id: 1 });
        sconcur_probe_context_close(survivor);
    }
}

unsafe extern "C" {
    fn sconcur_probe_worker(job: *mut c_void);
}

/// The caller owns the native job array until every thread has joined. Each
/// thread gets one disjoint entry; the PHP VM is entered only inside the C
/// callback, on that same OS thread for its entire lifetime.
#[unsafe(no_mangle)]
pub extern "C" fn sconcur_probe_dispatch(
    jobs: *mut c_void,
    stride: usize,
    count: usize,
    parallel: c_int,
) -> c_int {
    std::panic::catch_unwind(|| {
        let base = jobs as usize;
        let mut threads = Vec::with_capacity(count);
        let mut failed = false;

        for index in 0..count {
            let address = base + index * stride;
            let started = std::thread::Builder::new()
                .name(format!("php-probe-{index}"))
                .spawn(move || unsafe { sconcur_probe_worker(address as *mut c_void) });

            match started {
                Ok(thread) if parallel == 0 => failed |= thread.join().is_err(),
                Ok(thread) => threads.push(thread),
                Err(_) => {
                    failed = true;
                    break;
                }
            }
        }

        for thread in threads {
            failed |= thread.join().is_err();
        }

        if failed { -1 } else { 0 }
    }).unwrap_or(-1)
}
