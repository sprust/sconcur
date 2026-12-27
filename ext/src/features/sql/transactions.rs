//! An open transaction and the connection it holds for its whole life.
//!
//! A transaction outlives the task that opened it: PHP begins on one task and
//! then sends queries, execs and the final commit on tasks of their own. The
//! begin task stays alive as a registered stream (hasNext) so its pooled
//! connection survives for the transaction's whole life.

use std::collections::HashMap;
use std::sync::{Arc, Mutex};
use std::time::Instant;

use sqlx::{AssertSqlSafe, Connection, Executor};

use crate::dto::{Message, Result, Value};
use crate::helpers::calc_execution_ms;
use crate::states::{StateCloseFuture, StateContract, StateFuture};

use super::pools::Acquired;

/// The live transaction. sqlx's MySQL commit/rollback consume it; Postgres holds
/// its PoolConnection directly so any session-scoped PREPARE statements left behind
/// by failed EXECUTE calls can be DEALLOCATEd on the same connection right after
/// ROLLBACK/COMMIT before it returns to the pool.
pub enum TxHandle {
    Mysql(sqlx::Transaction<'static, sqlx::MySql>),
    Pgsql {
        connection: sqlx::pool::PoolConnection<sqlx::Postgres>,
        pending_deallocate: Vec<String>,
    },
}

pub struct TransactionSession {
    pub id: String,
    /// An async mutex, not a std one: a query on this transaction is held across
    /// an await, and the driver serialises statements on one connection anyway.
    pub handle: tokio::sync::Mutex<Option<TxHandle>>,
    /// Released when the session is dropped, so no explicit cleanup path has to
    /// remember to do it.
    _acquired: Acquired,
}

impl TransactionSession {
    pub fn new(id: String, handle: TxHandle, acquired: Acquired) -> Self {
        TransactionSession {
            id,
            handle: tokio::sync::Mutex::new(Some(handle)),
            _acquired: acquired,
        }
    }

    pub async fn commit(&self) -> std::result::Result<(), String> {
        self.finalize(true).await
    }

    pub async fn rollback(&self) -> std::result::Result<(), String> {
        self.finalize(false).await
    }

    /// Runs at most once: whichever of commit, rollback or the holder's cleanup
    /// arrives first takes the handle, and the rest find nothing to do.
    async fn finalize(&self, is_commit: bool) -> std::result::Result<(), String> {
        let Some(handle) = self.handle.lock().await.take() else {
            return Ok(());
        };

        let outcome = match (handle, is_commit) {
            (TxHandle::Mysql(transaction), true) => transaction.commit().await,
            (TxHandle::Mysql(transaction), false) => transaction.rollback().await,
            (
                TxHandle::Pgsql {
                    mut connection,
                    pending_deallocate,
                },
                commit,
            ) => {
                let statement = if commit { "COMMIT" } else { "ROLLBACK" };
                let result = (&mut *connection)
                    .execute(sqlx::raw_sql(AssertSqlSafe(statement)))
                    .await
                    .map(|_| ());

                let mut dirty = result.is_err();

                for name in pending_deallocate {
                    let deallocate = format!("DEALLOCATE {name}");
                    if (&mut *connection)
                        .execute(sqlx::raw_sql(AssertSqlSafe(deallocate.as_str())))
                        .await
                        .is_err()
                    {
                        dirty = true;
                    }
                }

                // If COMMIT/ROLLBACK or DEALLOCATE failed (e.g. a query inside the
                // transaction was cancelled mid-stream), detach and close the
                // connection rather than returning a poisoned session to the pool.
                if dirty {
                    let detached = connection.detach();
                    if let Ok(handle) = tokio::runtime::Handle::try_current() {
                        handle.spawn(async move {
                            let _ = detached.close().await;
                        });
                    }
                }

                result
            }
        };

        outcome.map_err(|error| error.to_string())
    }
}

/// Maps a transaction id (the begin task key) to its live session, so a
/// query/exec/commit/rollback arriving on its own task finds the pinned
/// transaction. On the Core, like every other registry here, so a fork does not
/// hand a child transactions belonging to another process.
pub struct Transactions {
    sessions: Mutex<HashMap<String, Arc<TransactionSession>>>,
}

impl Transactions {
    pub fn new() -> Self {
        Transactions {
            sessions: Mutex::new(HashMap::new()),
        }
    }

    /// Stores the session unless the id is taken. Mirrors LoadOrStore: a false
    /// return means a duplicate, which the caller reports rather than papering
    /// over.
    pub fn store(&self, session: Arc<TransactionSession>) -> bool {
        let mut sessions = self.sessions.lock().unwrap();

        if sessions.contains_key(&session.id) {
            return false;
        }

        sessions.insert(session.id.clone(), session);

        true
    }

    pub fn load(&self, id: &str) -> Option<Arc<TransactionSession>> {
        self.sessions.lock().unwrap().get(id).cloned()
    }

    pub fn remove(&self, id: &str) -> Option<Arc<TransactionSession>> {
        self.sessions.lock().unwrap().remove(id)
    }
}

/// Keeps the begin task alive (registered with hasNext) so the pinned connection
/// survives across the transaction's commands. Its `next` is the release marker
/// PHP pulls after commit/rollback; `close` rolls back as a safety net, which is
/// a no-op once the transaction was already finalised.
pub struct TransactionHolderState {
    pub session: Arc<TransactionSession>,
    pub message: Arc<Message>,
    pub start_time: Instant,
    pub timeout_ms: i64,
}

impl StateContract for TransactionHolderState {
    fn next(&self) -> StateFuture<'_> {
        Box::pin(async move {
            Result::success(&self.message, Value::Nil, calc_execution_ms(self.start_time))
        })
    }

    fn close(&self) -> StateCloseFuture<'_> {
        Box::pin(async move {
            // The safety-net rollback, awaited now that close() can be: a
            // transaction left open until the connection drops would hold its
            // locks for as long as the pool keeps that connection alive.
            // Cleanup must have a budget of its own: the flow's token is
            // already cancelled here, but rollback still needs a chance to run.
            let _ = super::with_timeout(
                self.timeout_ms,
                &tokio_util::sync::CancellationToken::new(),
                self.session.rollback(),
            ).await;
        })
    }
}
