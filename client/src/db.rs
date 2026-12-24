//! Crash-resilient session store (bundled SQLite, WAL mode).
//!
//! A row is inserted the moment a game starts (`finished = 0, synced = 0`), its `ended_at`
//! is checkpointed while the game runs, and it is marked `finished = 1` when the game exits.
//! Only finished rows are ever sent to the server.

use std::collections::HashMap;
use std::path::Path;
use std::sync::{Mutex, MutexGuard};

use rusqlite::{Connection, params};
#[cfg(test)]
use rusqlite::OptionalExtension;

/// `synced` column values.
pub const PENDING: i64 = 0;
pub const SYNCED: i64 = 1;
/// The server refused the row (validation error or UUID conflict). It is only sent again
/// when the user asks for a retry.
pub const REJECTED: i64 = 2;
/// Refused, and the user dismissed it: kept in the file, but no longer shown, sent or counted.
pub const DISMISSED: i64 = 3;

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct SessionRow {
    pub session_uuid: String,
    pub title: String,
    pub executable: String,
    pub started_at: i64,
    pub ended_at: i64,
    pub duration_seconds: i64,
}

/// Seconds recorded on this PC for one title, split by whether the server total can include them.
#[derive(Debug, Clone, Default, PartialEq, Eq)]
pub struct LocalTotal {
    /// Every session that was not refused.
    pub all: i64,
    /// Running, or waiting to upload.
    pub unsynced: i64,
    /// Recent uploads: when each was accepted (unix seconds) and its length.
    pub uploads: Vec<(i64, i64)>,
}

impl LocalTotal {
    /// Playtime to show. The server's total wins once it is known, because sessions can be
    /// edited or deleted on the website. Only what it cannot include yet is added: sessions
    /// not uploaded, or uploaded after the total was fetched.
    pub fn with_server(&self, server: Option<(i64, i64)>) -> i64 {
        let Some((total, fetched_at)) = server else { return self.all };
        let newer: i64 = self.uploads.iter().filter(|(at, _)| *at > fetched_at).map(|(_, secs)| secs).sum();
        total + self.unsynced + newer
    }
}

#[derive(Debug, Clone, Copy, Default, PartialEq, Eq)]
pub struct QueueCounts {
    /// Finished sessions waiting to be uploaded.
    pub queued: usize,
    /// Sessions still being recorded.
    pub active: usize,
    /// Sessions the server refused.
    pub rejected: usize,
}

pub struct Db {
    conn: Mutex<Connection>,
}

impl Db {
    pub fn open(path: &Path) -> rusqlite::Result<Self> {
        Self::init(Connection::open(path)?)
    }

    #[cfg(test)]
    pub fn open_in_memory() -> rusqlite::Result<Self> {
        Self::init(Connection::open_in_memory()?)
    }

    fn init(conn: Connection) -> rusqlite::Result<Self> {
        conn.busy_timeout(std::time::Duration::from_secs(5))?;
        conn.execute_batch(
            "PRAGMA journal_mode = WAL;
             PRAGMA synchronous = NORMAL;
             CREATE TABLE IF NOT EXISTS sessions (
                 id               INTEGER PRIMARY KEY,
                 session_uuid     TEXT    NOT NULL UNIQUE,
                 title            TEXT    NOT NULL,
                 executable       TEXT    NOT NULL,
                 started_at       INTEGER NOT NULL,
                 ended_at         INTEGER NOT NULL,
                 duration_seconds INTEGER NOT NULL DEFAULT 0,
                 finished         INTEGER NOT NULL DEFAULT 0,
                 synced           INTEGER NOT NULL DEFAULT 0,
                 attempts         INTEGER NOT NULL DEFAULT 0,
                 last_error       TEXT,
                 synced_at        INTEGER
             );
             CREATE INDEX IF NOT EXISTS idx_sessions_queue ON sessions (synced, finished);",
        )?;
        // Databases created by 0.7.1 or older have no synced_at column.
        let has_synced_at: bool =
            conn.query_row("SELECT COUNT(*) > 0 FROM pragma_table_info('sessions') WHERE name = 'synced_at'", [], |r| r.get(0))?;
        if !has_synced_at {
            conn.execute_batch("ALTER TABLE sessions ADD COLUMN synced_at INTEGER")?;
        }
        Ok(Self { conn: Mutex::new(conn) })
    }

    fn conn(&self) -> MutexGuard<'_, Connection> {
        // A panic while holding the lock cannot corrupt SQLite; keep going.
        self.conn.lock().unwrap_or_else(|e| e.into_inner())
    }

    pub fn insert_active(&self, row: &SessionRow) -> rusqlite::Result<()> {
        self.conn().execute(
            "INSERT INTO sessions (session_uuid, title, executable, started_at, ended_at, duration_seconds, finished, synced)
             VALUES (?1, ?2, ?3, ?4, ?5, ?6, 0, 0)",
            params![row.session_uuid, row.title, row.executable, row.started_at, row.ended_at, row.duration_seconds],
        )?;
        Ok(())
    }

    /// Persist progress of a running session so a crash loses at most one checkpoint interval.
    pub fn checkpoint(&self, uuid: &str, ended_at: i64, duration: i64) -> rusqlite::Result<()> {
        self.conn().execute(
            "UPDATE sessions SET ended_at = ?2, duration_seconds = ?3 WHERE session_uuid = ?1 AND finished = 0",
            params![uuid, ended_at, duration],
        )?;
        Ok(())
    }

    pub fn finish(&self, uuid: &str, ended_at: i64, duration: i64) -> rusqlite::Result<()> {
        self.conn().execute(
            "UPDATE sessions SET ended_at = ?2, duration_seconds = ?3, finished = 1 WHERE session_uuid = ?1",
            params![uuid, ended_at, duration],
        )?;
        Ok(())
    }

    pub fn delete(&self, uuid: &str) -> rusqlite::Result<()> {
        self.conn().execute("DELETE FROM sessions WHERE session_uuid = ?1", params![uuid])?;
        Ok(())
    }

    /// After a crash or power loss: close every unfinished row at its last checkpoint.
    /// Rows shorter than `min_seconds` are dropped. Returns how many rows were recovered.
    pub fn recover_unfinished(&self, min_seconds: i64) -> rusqlite::Result<usize> {
        let conn = self.conn();
        conn.execute(
            "DELETE FROM sessions WHERE finished = 0 AND (ended_at - started_at) < ?1",
            params![min_seconds],
        )?;
        conn.execute(
            "UPDATE sessions SET finished = 1, duration_seconds = MAX(0, MIN(duration_seconds, ended_at - started_at))
             WHERE finished = 0",
            [],
        )
    }

    /// Oldest finished sessions that still need uploading.
    pub fn pending(&self, limit: usize) -> rusqlite::Result<Vec<SessionRow>> {
        let conn = self.conn();
        let mut stmt = conn.prepare_cached(
            "SELECT session_uuid, title, executable, started_at, ended_at, duration_seconds
             FROM sessions WHERE finished = 1 AND synced = ?1 ORDER BY started_at LIMIT ?2",
        )?;
        let rows = stmt.query_map(params![PENDING, limit as i64], session_row)?;
        rows.collect()
    }

    /// Sessions the server refused, newest first, with its answer.
    pub fn rejected(&self) -> rusqlite::Result<Vec<(SessionRow, String)>> {
        let conn = self.conn();
        let mut stmt = conn.prepare_cached(
            "SELECT session_uuid, title, executable, started_at, ended_at, duration_seconds, COALESCE(last_error, '')
             FROM sessions WHERE synced = ?1 ORDER BY started_at DESC",
        )?;
        let rows = stmt.query_map(params![REJECTED], |r| Ok((session_row(r)?, r.get(6)?)))?;
        rows.collect()
    }

    /// Put a refused session back in the upload queue.
    pub fn retry_rejected(&self, uuid: &str) -> rusqlite::Result<usize> {
        self.move_rejected(uuid, PENDING)
    }

    /// Take a refused session off the list for good.
    pub fn dismiss_rejected(&self, uuid: &str) -> rusqlite::Result<usize> {
        self.move_rejected(uuid, DISMISSED)
    }

    fn move_rejected(&self, uuid: &str, state: i64) -> rusqlite::Result<usize> {
        self.conn().execute(
            "UPDATE sessions SET synced = ?1 WHERE synced = ?2 AND session_uuid = ?3",
            params![state, REJECTED, uuid],
        )
    }

    /// `now`: unix seconds, stored as the upload time when `state` is `SYNCED`.
    pub fn mark(&self, uuid: &str, state: i64, error: Option<&str>, now: i64) -> rusqlite::Result<()> {
        self.conn().execute(
            "UPDATE sessions SET synced = ?2, last_error = ?3, attempts = attempts + 1, synced_at = ?4 WHERE session_uuid = ?1",
            params![uuid, state, error, (state == SYNCED).then_some(now)],
        )?;
        Ok(())
    }

    pub fn record_failure(&self, uuid: &str, error: &str) -> rusqlite::Result<()> {
        self.conn().execute(
            "UPDATE sessions SET attempts = attempts + 1, last_error = ?2 WHERE session_uuid = ?1",
            params![uuid, error],
        )?;
        Ok(())
    }

    /// After a rename: sessions not uploaded yet (or refused, and maybe retried later)
    /// should upload under the new title.
    pub fn rename_unsynced(&self, old_title: &str, new_title: &str) -> rusqlite::Result<usize> {
        self.conn().execute(
            "UPDATE sessions SET title = ?2 WHERE title = ?1 AND synced != 1",
            params![old_title, new_title],
        )
    }

    /// Playtime recorded on this PC per lower-cased title. Refused and dismissed sessions do not count.
    /// Uploads accepted before `recent_since` are left out of `LocalTotal::uploads`.
    pub fn local_totals(&self, recent_since: i64) -> rusqlite::Result<HashMap<String, LocalTotal>> {
        let conn = self.conn();
        let mut totals: HashMap<String, LocalTotal> = HashMap::new();

        let mut stmt = conn.prepare_cached("SELECT title, duration_seconds, synced, synced_at FROM sessions WHERE synced IN (?1, ?2)")?;
        let mut rows = stmt.query(params![PENDING, SYNCED])?;
        while let Some(r) = rows.next()? {
            let (title, secs, synced): (String, i64, i64) = (r.get(0)?, r.get(1)?, r.get(2)?);
            let total = totals.entry(title.to_lowercase()).or_default();
            total.all += secs;
            if synced == PENDING {
                total.unsynced += secs;
            } else if let Some(at) = r.get::<_, Option<i64>>(3)?.filter(|at| *at >= recent_since) {
                total.uploads.push((at, secs));
            }
        }
        Ok(totals)
    }

    pub fn counts(&self) -> rusqlite::Result<QueueCounts> {
        self.conn()
            .query_row(
                "SELECT
                     COALESCE(SUM(finished = 1 AND synced = 0), 0),
                     COALESCE(SUM(finished = 0), 0),
                     COALESCE(SUM(synced = 2), 0)
                 FROM sessions",
                [],
                |r| {
                    Ok(QueueCounts {
                        queued: r.get::<_, i64>(0)? as usize,
                        active: r.get::<_, i64>(1)? as usize,
                        rejected: r.get::<_, i64>(2)? as usize,
                    })
                },
            )
    }

    #[cfg(test)]
    pub fn get(&self, uuid: &str) -> rusqlite::Result<Option<(SessionRow, i64, i64)>> {
        self.conn()
            .query_row(
                "SELECT session_uuid, title, executable, started_at, ended_at, duration_seconds, finished, synced
                 FROM sessions WHERE session_uuid = ?1",
                params![uuid],
                |r| {
                    Ok((
                        SessionRow {
                            session_uuid: r.get(0)?,
                            title: r.get(1)?,
                            executable: r.get(2)?,
                            started_at: r.get(3)?,
                            ended_at: r.get(4)?,
                            duration_seconds: r.get(5)?,
                        },
                        r.get(6)?,
                        r.get(7)?,
                    ))
                },
            )
            .optional()
    }
}

/// The first six columns of every session query, in this order.
fn session_row(r: &rusqlite::Row<'_>) -> rusqlite::Result<SessionRow> {
    Ok(SessionRow {
        session_uuid: r.get(0)?,
        title: r.get(1)?,
        executable: r.get(2)?,
        started_at: r.get(3)?,
        ended_at: r.get(4)?,
        duration_seconds: r.get(5)?,
    })
}

#[cfg(test)]
mod tests {
    use super::*;

    fn row(uuid: &str, start: i64) -> SessionRow {
        SessionRow {
            session_uuid: uuid.into(),
            title: "Hades".into(),
            executable: "hades.exe".into(),
            started_at: start,
            ended_at: start,
            duration_seconds: 0,
        }
    }

    #[test]
    fn lifecycle_and_queue() {
        let db = Db::open_in_memory().unwrap();
        db.insert_active(&row("a", 1000)).unwrap();
        db.checkpoint("a", 1060, 60).unwrap();
        assert_eq!(db.counts().unwrap(), QueueCounts { queued: 0, active: 1, rejected: 0 });
        assert!(db.pending(10).unwrap().is_empty(), "active sessions are never uploaded");

        db.finish("a", 1100, 100).unwrap();
        let pending = db.pending(10).unwrap();
        assert_eq!(pending.len(), 1);
        assert_eq!(pending[0].duration_seconds, 100);

        db.mark("a", SYNCED, None, 2000).unwrap();
        assert_eq!(db.counts().unwrap().queued, 0);
        assert_eq!(db.local_totals(0).unwrap()["hades"].all, 100);
    }

    #[test]
    fn rename_touches_only_unsynced_rows() {
        let db = Db::open_in_memory().unwrap();
        db.insert_active(&row("synced", 0)).unwrap();
        db.finish("synced", 100, 100).unwrap();
        db.mark("synced", SYNCED, None, 150).unwrap();
        db.insert_active(&row("queued", 200)).unwrap();
        db.finish("queued", 300, 100).unwrap();

        assert_eq!(db.rename_unsynced("Hades", "Hades II").unwrap(), 1);
        assert_eq!(db.get("queued").unwrap().unwrap().0.title, "Hades II");
        assert_eq!(db.get("synced").unwrap().unwrap().0.title, "Hades");
    }

    #[test]
    fn crash_recovery_uses_last_checkpoint() {
        let db = Db::open_in_memory().unwrap();
        db.insert_active(&row("long", 0)).unwrap();
        db.checkpoint("long", 600, 600).unwrap();
        db.insert_active(&row("blip", 0)).unwrap();

        assert_eq!(db.recover_unfinished(30).unwrap(), 1);
        let (r, finished, synced) = db.get("long").unwrap().unwrap();
        assert_eq!((r.ended_at, r.duration_seconds, finished, synced), (600, 600, 1, PENDING));
        assert!(db.get("blip").unwrap().is_none());
    }

    fn finished(db: &Db, uuid: &str, start: i64, secs: i64) {
        db.insert_active(&row(uuid, start)).unwrap();
        db.finish(uuid, start + secs, secs).unwrap();
    }

    #[test]
    fn refused_sessions_are_listed_and_can_be_retried() {
        let db = Db::open_in_memory().unwrap();
        for (uuid, start) in [("a", 0), ("b", 1000), ("c", 2000)] {
            finished(&db, uuid, start, 100);
            db.mark(uuid, REJECTED, Some("HTTP 422: no"), 5000).unwrap();
        }
        let listed: Vec<_> = db.rejected().unwrap().into_iter().map(|(r, e)| (r.session_uuid, e)).collect();
        assert_eq!(listed[0], ("c".into(), "HTTP 422: no".into()), "newest first");
        assert_eq!(listed.len(), 3);
        assert!(db.pending(10).unwrap().is_empty());

        // A renamed game's refused sessions must go up under the new title.
        db.rename_unsynced("Hades", "Hades II").unwrap();

        assert_eq!(db.retry_rejected("b").unwrap(), 1);
        let pending = db.pending(10).unwrap();
        assert_eq!((pending.len(), pending[0].title.as_str()), (1, "Hades II"));

        db.mark("b", SYNCED, None, 6000).unwrap();
        assert_eq!(db.retry_rejected("b").unwrap(), 0, "an uploaded session is never sent again");
        assert_eq!(db.dismiss_rejected("b").unwrap(), 0, "nor hidden");

        assert_eq!(db.dismiss_rejected("a").unwrap(), 1);
        assert_eq!(db.retry_rejected("a").unwrap(), 0);
        assert_eq!(db.counts().unwrap(), QueueCounts { queued: 0, active: 0, rejected: 1 });
        assert_eq!(db.rejected().unwrap()[0].0.session_uuid, "c");
        assert_eq!(db.local_totals(0).unwrap()["hades ii"].all, 100, "only the uploaded one counts");
        assert!(db.get("a").unwrap().is_some(), "the recording itself is kept");
    }

    #[test]
    fn server_total_wins_plus_what_it_cannot_include() {
        let db = Db::open_in_memory().unwrap();
        finished(&db, "old", 0, 30_000);
        db.mark("old", SYNCED, None, 40_000).unwrap();
        finished(&db, "fresh", 50_000, 600);
        db.mark("fresh", SYNCED, None, 51_000).unwrap();
        finished(&db, "queued", 60_000, 60);
        finished(&db, "refused", 70_000, 7);
        db.mark("refused", REJECTED, Some("no"), 71_000).unwrap();

        let t = db.local_totals(0).unwrap().remove("hades").unwrap();
        assert_eq!(t.with_server(None), 30_660, "no server total yet: everything recorded here");
        // "old" was cut to 1000 s on the website; the total was fetched before "fresh" went up.
        assert_eq!(t.with_server(Some((1000, 45_000))), 1660);
        // Fetched again after the upload: "fresh" is in the server total now, so nothing dips or doubles.
        assert_eq!(t.with_server(Some((1600, 51_000))), 1660);
    }

    #[test]
    fn databases_from_older_versions_are_upgraded() {
        let conn = Connection::open_in_memory().unwrap();
        conn.execute_batch(
            "CREATE TABLE sessions (id INTEGER PRIMARY KEY, session_uuid TEXT NOT NULL UNIQUE, title TEXT NOT NULL,
                 executable TEXT NOT NULL, started_at INTEGER NOT NULL, ended_at INTEGER NOT NULL,
                 duration_seconds INTEGER NOT NULL DEFAULT 0, finished INTEGER NOT NULL DEFAULT 0,
                 synced INTEGER NOT NULL DEFAULT 0, attempts INTEGER NOT NULL DEFAULT 0, last_error TEXT);
             INSERT INTO sessions (session_uuid, title, executable, started_at, ended_at, duration_seconds, finished, synced)
                 VALUES ('x', 'Hades', 'hades.exe', 0, 100, 100, 1, 1);",
        )
        .unwrap();
        let db = Db::init(conn).unwrap();
        let t = db.local_totals(0).unwrap().remove("hades").unwrap();
        assert_eq!(t.with_server(Some((40, 1))), 40, "already on the server");
        finished(&db, "y", 200, 50);
        db.mark("y", SYNCED, None, 300).unwrap();
    }
}
