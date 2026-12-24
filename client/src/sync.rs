//! Upload of finished sessions to `POST /api/sessions`.
//!
//! The server is only contacted when there is something finished to send (a game exited,
//! crash-recovered rows exist at startup, the user pressed Sync Now, or a retry is due).
//! Nothing is sent while a game is running, so a scale-to-zero backend stays asleep.

use std::sync::Arc;
use std::time::Duration;

use chrono::{DateTime, SecondsFormat, Utc};
use reqwest::StatusCode;
use serde::Serialize;
use tokio::sync::mpsc::UnboundedReceiver;
use tokio::time::Instant;

use crate::config::{AppPaths, Config, log_line};
use crate::db::{self, Db, SessionRow};
use crate::state::{ConnectionTest, Shared, SyncPhase, now_unix};

const BATCH: usize = 50;
/// Delays between automatic retries after a failed upload: 1, 2, 5, 15, then every 30 minutes.
const BACKOFF_SECS: [u64; 5] = [60, 120, 300, 900, 1800];

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum SyncTrigger {
    Startup,
    SessionFinished,
    Manual,
    ConfigChanged,
}

#[derive(Serialize)]
struct SessionPayload<'a> {
    session_uuid: &'a str,
    executable: &'a str,
    title: &'a str,
    started_at: String,
    ended_at: String,
    duration_seconds: i64,
}

enum Outcome {
    Done { uploaded: usize, refused: usize },
    NotConfigured,
    /// Retry later (network down, 5xx, 429...).
    Transient(String),
    /// Retrying will not help until the user fixes the settings (401/403/404).
    NeedsAttention(String),
}

pub fn http_client() -> reqwest::Client {
    reqwest::Client::builder()
        .user_agent(concat!("GameTracker/", env!("APP_VERSION")))
        .connect_timeout(Duration::from_secs(10))
        .timeout(Duration::from_secs(30))
        .build()
        .expect("build HTTP client")
}

pub async fn run(
    shared: Arc<Shared>,
    db: Arc<Db>,
    paths: AppPaths,
    mut rx: UnboundedReceiver<SyncTrigger>,
    library_tx: tokio::sync::mpsc::UnboundedSender<crate::library::LibraryTrigger>,
) {
    let client = http_client();
    let mut failures = 0usize;
    let mut retry_at: Option<Instant> = None;

    loop {
        let trigger = match retry_at {
            Some(at) => tokio::select! {
                msg = rx.recv() => msg,
                _ = tokio::time::sleep_until(at) => Some(SyncTrigger::Manual),
            },
            None => rx.recv().await,
        };
        let Some(_trigger) = trigger else { return };

        // Collapse a burst of triggers (several games closing at once) into one run.
        while rx.try_recv().is_ok() {}

        shared.update_status(|s| {
            s.sync.phase = SyncPhase::Syncing;
            s.sync.next_retry = None;
        });

        let outcome = sync_once(&client, &shared, &db, &paths).await;
        // New playtime reached the server: refresh library totals while it is awake anyway.
        if matches!(outcome, Outcome::Done { uploaded, .. } if uploaded > 0) {
            let _ = library_tx.send(crate::library::LibraryTrigger::Force);
        }
        let now = now_unix();
        shared.publish_queue(&db);
        let queue = shared.status().queue;

        retry_at = match &outcome {
            Outcome::Transient(_) if queue.queued > 0 => {
                let delay = BACKOFF_SECS[failures.min(BACKOFF_SECS.len() - 1)];
                failures += 1;
                Some(Instant::now() + Duration::from_secs(delay))
            }
            _ => {
                failures = 0;
                None
            }
        };
        let next_retry = retry_at.map(|at| now + at.saturating_duration_since(Instant::now()).as_secs() as i64);

        shared.update_status(|s| {
            s.sync.phase = SyncPhase::Idle;
            s.sync.last_attempt = Some(now);
            s.sync.next_retry = next_retry;
            match &outcome {
                Outcome::Done { uploaded, refused } => {
                    s.sync.last_ok = Some(*refused == 0);
                    if *uploaded > 0 || *refused == 0 {
                        s.sync.last_success = Some(now);
                    }
                    s.sync.message = done_message(*uploaded, *refused);
                }
                Outcome::NotConfigured => {
                    s.sync.last_ok = None;
                    s.sync.message = "Sign in under Settings".into();
                }
                Outcome::Transient(e) | Outcome::NeedsAttention(e) => {
                    s.sync.last_ok = Some(false);
                    s.sync.message = e.clone();
                }
            }
        });
    }
}

async fn sync_once(client: &reqwest::Client, shared: &Shared, db: &Arc<Db>, paths: &AppPaths) -> Outcome {
    let config = shared.config();
    if !config.is_configured() {
        return Outcome::NotConfigured;
    }

    let (mut uploaded, mut refused) = (0, 0);

    loop {
        let db_read = Arc::clone(db);
        let batch = match tokio::task::spawn_blocking(move || db_read.pending(BATCH)).await {
            Ok(Ok(rows)) => rows,
            Ok(Err(e)) => return Outcome::Transient(format!("Local database error: {e}")),
            Err(e) => return Outcome::Transient(format!("Internal error: {e}")),
        };

        if batch.is_empty() {
            return Outcome::Done { uploaded, refused };
        }

        for row in &batch {
            match upload(client, &config, row).await {
                Ok(state) => {
                    mark(db, &row.session_uuid, state, None).await;
                    if state == db::SYNCED {
                        uploaded += 1;
                    }
                }
                Err(UploadError::Rejected(reason)) => {
                    log_line(paths, format!("server rejected {}: {reason}", row.session_uuid));
                    mark(db, &row.session_uuid, db::REJECTED, Some(reason)).await;
                    refused += 1;
                }
                Err(UploadError::Auth(msg)) => return Outcome::NeedsAttention(msg),
                Err(UploadError::Transient(msg)) => {
                    let db_fail = Arc::clone(db);
                    let (uuid, err) = (row.session_uuid.clone(), msg.clone());
                    let _ = tokio::task::spawn_blocking(move || db_fail.record_failure(&uuid, &err)).await;
                    return Outcome::Transient(msg);
                }
            }
        }
    }
}

async fn mark(db: &Arc<Db>, uuid: &str, state: i64, error: Option<String>) {
    let db = Arc::clone(db);
    let uuid = uuid.to_string();
    let _ = tokio::task::spawn_blocking(move || db.mark(&uuid, state, error.as_deref(), now_unix())).await;
}

enum UploadError {
    Rejected(String),
    Auth(String),
    Transient(String),
}

async fn upload(client: &reqwest::Client, config: &Config, row: &SessionRow) -> Result<i64, UploadError> {
    let payload = SessionPayload {
        session_uuid: &row.session_uuid,
        executable: &row.executable,
        title: &row.title,
        started_at: rfc3339(row.started_at),
        ended_at: rfc3339(row.ended_at),
        duration_seconds: row.duration_seconds,
    };

    let response = client
        .post(config.endpoint("sessions"))
        .bearer_auth(&config.api_token)
        .header(reqwest::header::ACCEPT, "application/json")
        .json(&payload)
        .send()
        .await
        .map_err(|e| UploadError::Transient(format!("Server unreachable: {}", short_error(&e))))?;

    let status = response.status();
    match status {
        // 201 created, 200 already stored (idempotent replay).
        StatusCode::OK | StatusCode::CREATED => Ok(db::SYNCED),
        StatusCode::CONFLICT | StatusCode::UNPROCESSABLE_ENTITY => {
            let body = response.text().await.unwrap_or_default();
            // Kept whole enough to stay valid JSON: `explain_refusal` reads it back for the UI.
            Err(UploadError::Rejected(format!("HTTP {}: {}", status.as_u16(), truncate(&body, 4000))))
        }
        StatusCode::UNAUTHORIZED => Err(UploadError::Auth("This PC is no longer connected. Sign in again under Settings.".into())),
        StatusCode::FORBIDDEN => Err(UploadError::Auth("This token is not allowed to upload sessions.".into())),
        StatusCode::NOT_FOUND => Err(UploadError::Auth("The server answered 404 on /api/sessions. Is the tracker up to date?".into())),
        _ => Err(UploadError::Transient(format!("Server returned HTTP {}", status.as_u16()))),
    }
}

fn done_message(uploaded: usize, refused: usize) -> String {
    let sessions = |n: usize| if n == 1 { "1 session".to_string() } else { format!("{n} sessions") };
    match (uploaded, refused) {
        (0, 0) => "Up to date".into(),
        (n, 0) => format!("Uploaded {}", sessions(n)),
        (0, r) => format!("The server refused {}", sessions(r)),
        (n, r) => format!("Uploaded {}, the server refused {r}", sessions(n)),
    }
}

/// Longest session `POST /api/sessions` accepts (StoreGameSessionRequest::MAX_DURATION_SECONDS).
const MAX_SESSION_SECS: i64 = 7 * 86_400;

/// Why a session was refused, and what the user can do with it.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct Refusal {
    pub reason: String,
    /// `false` when the server will never accept it.
    pub can_retry: bool,
    /// Only for sessions that cannot be uploaded to this account.
    pub can_dismiss: bool,
}

/// Why the server refused a session, in words that say what to do about it. `answer` is the
/// stored "HTTP <status>: <body>"; tracker 0.7.1 and older cut the body at 300 characters.
pub fn explain_refusal(row: &SessionRow, answer: &str) -> Refusal {
    let refusal = |reason: String, can_retry, can_dismiss| Refusal { reason, can_retry, can_dismiss };
    let (status, body) = answer.strip_prefix("HTTP ").and_then(|a| a.split_once(": ")).unwrap_or(("", answer));
    if status == "409" {
        let reason = "This session is already saved in a different account. Dismiss it, or sign in to that account and retry.";
        return refusal(reason.into(), true, true);
    }

    let json: serde_json::Value = serde_json::from_str(body).unwrap_or_default();
    let refused = |field: &str| json["errors"].get(field).is_some();
    if refused("ended_at") && row.ended_at >= row.started_at {
        let reason = "It ended in the future when it was sent, so this PC's clock was probably wrong. Retry works once that time has passed.";
        return refusal(reason.into(), true, false);
    }
    if refused("duration_seconds") && row.duration_seconds > MAX_SESSION_SECS {
        return refusal("It is longer than 7 days, the most the server accepts, so it can't be uploaded.".into(), false, true);
    }
    if refused("title") {
        return refusal("The server did not accept the game's name. Rename the game in Library, then retry.".into(), true, false);
    }

    let reason = match json["message"].as_str().map(str::trim).filter(|m| !m.is_empty()) {
        Some(message) => format!("The server said: {}", truncate(message, 200)),
        None if !status.is_empty() => format!("The server refused it without a reason (HTTP {status})."),
        None => "The server refused it without a reason.".into(),
    };
    refusal(reason, true, false)
}

/// "Test Connection": `GET /api/user` with the saved token.
pub async fn test_connection(shared: Arc<Shared>, api_token: String) {
    shared.update_status(|s| s.connection = ConnectionTest::Testing);

    let config = Config { api_token, ..Default::default() }.normalized();
    let result = if !config.is_configured() {
        ConnectionTest::Failed("Sign in first.".into())
    } else {
        match http_client()
            .get(config.endpoint("user"))
            .bearer_auth(&config.api_token)
            .header(reqwest::header::ACCEPT, "application/json")
            .send()
            .await
        {
            Ok(r) if r.status().is_success() => match r.json::<serde_json::Value>().await {
                Ok(v) => ConnectionTest::Ok(format!(
                    "Connected as {}",
                    v.get("email").and_then(|e| e.as_str()).unwrap_or("unknown user")
                )),
                Err(_) => ConnectionTest::Failed("The server answered, but not with JSON.".into()),
            },
            Ok(r) if r.status() == StatusCode::UNAUTHORIZED => ConnectionTest::Failed("This PC is no longer connected. Sign in again.".into()),
            Ok(r) => ConnectionTest::Failed(format!("Server returned HTTP {}.", r.status().as_u16())),
            Err(e) => ConnectionTest::Failed(format!("Could not reach the server: {}", short_error(&e))),
        }
    };

    shared.update_status(|s| s.connection = result);
}

pub fn rfc3339(unix: i64) -> String {
    DateTime::<Utc>::from_timestamp(unix, 0)
        .unwrap_or_default()
        .to_rfc3339_opts(SecondsFormat::Secs, true)
}

pub fn short_error(e: &reqwest::Error) -> String {
    if e.is_timeout() {
        "timed out".into()
    } else if e.is_connect() {
        "connection failed".into()
    } else {
        truncate(&e.to_string(), 120)
    }
}

fn truncate(s: &str, max: usize) -> String {
    if s.chars().count() <= max {
        s.to_string()
    } else {
        s.chars().take(max).collect::<String>() + "…"
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn timestamps_are_utc_rfc3339() {
        assert_eq!(rfc3339(0), "1970-01-01T00:00:00Z");
        assert_eq!(rfc3339(1_797_500_000), "2026-12-17T09:33:20Z");
    }

    fn row(ended_at: i64, duration_seconds: i64) -> SessionRow {
        SessionRow {
            session_uuid: "u".into(),
            title: "Hades".into(),
            executable: "hades.exe".into(),
            started_at: 1000,
            ended_at,
            duration_seconds,
        }
    }

    #[test]
    fn refusals_are_explained() {
        let r = row(2000, 1000);
        let future = r#"HTTP 422: {"message":"The ended at field must be a date before or equal to x.","errors":{"ended_at":["..."]}}"#;
        assert!(explain_refusal(&r, future).reason.contains("clock"));
        let long = r#"HTTP 422: {"message":"m","errors":{"duration_seconds":["..."]}}"#;
        assert!(explain_refusal(&row(900_000, 800_000), long).reason.contains("7 days"));
        let title = r#"HTTP 422: {"message":"m","errors":{"title":["..."]}}"#;
        assert!(explain_refusal(&r, title).reason.contains("Rename"));
        assert!(explain_refusal(&r, r#"HTTP 409: {"message":"This session_uuid is already in use."}"#).reason.contains("different account"));

        let other = r#"HTTP 422: {"message":"The executable field is required.","errors":{"executable":["..."]}}"#;
        assert_eq!(explain_refusal(&r, other).reason, "The server said: The executable field is required.");

        let actions = |row: &SessionRow, answer: &str| {
            let r = explain_refusal(row, answer);
            (r.can_retry, r.can_dismiss)
        };
        assert_eq!(actions(&row(900_000, 800_000), long), (false, true), "can never upload");
        assert_eq!(actions(&r, "HTTP 409: {}"), (true, true));
        assert_eq!(actions(&r, future), (true, false));
        assert_eq!(actions(&r, other), (true, false));
        // Cut-off JSON from an older version, and nothing at all.
        assert_eq!(explain_refusal(&r, "HTTP 422: {\"message\":\"The ti…").reason, "The server refused it without a reason (HTTP 422).");
        assert_eq!(explain_refusal(&r, "").reason, "The server refused it without a reason.");
    }

    #[test]
    fn result_messages() {
        assert_eq!(done_message(0, 0), "Up to date");
        assert_eq!(done_message(1, 0), "Uploaded 1 session");
        assert_eq!(done_message(0, 2), "The server refused 2 sessions");
        assert_eq!(done_message(3, 1), "Uploaded 3 sessions, the server refused 1");
    }
}
