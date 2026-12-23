//! "Sign in": connect this PC to an account through the browser, without copying a token.
//!
//! 1. Listen on a random 127.0.0.1 port and open `<site>/connect` in the browser.
//! 2. The user logs in there and clicks "Connect this PC". The site sends the browser back to
//!    `http://127.0.0.1:<port>/callback` with a single-use code.
//! 3. Swap the code for the API token, which the UI thread saves like a pasted one.
//!
//! The site only gives the token to whoever holds the PKCE verifier, which never leaves this
//! process, so another program that sees the code cannot use it.

use std::net::{Ipv4Addr, TcpListener};
use std::sync::Arc;
use std::time::Duration;

use base64::Engine;
use base64::prelude::BASE64_URL_SAFE_NO_PAD;
use reqwest::{StatusCode, Url};
use serde::Deserialize;
use tokio::io::{AsyncReadExt, AsyncWriteExt};
use tokio::net::TcpStream;
use tokio::sync::mpsc;

use crate::config::{AppPaths, api_base, log_line};
use crate::state::Shared;
use crate::sync::{http_client, short_error};

/// Long enough to log in or register first.
const WAIT: Duration = Duration::from_secs(600);
const READ_TIMEOUT: Duration = Duration::from_secs(10);
const MAX_REQUEST: usize = 8 * 1024;

#[derive(Debug, Clone, Default, PartialEq, Eq)]
pub enum SignInState {
    #[default]
    Idle,
    /// The browser is open; the URL is kept for "Copy link".
    Waiting(String),
    Failed(String),
}

/// The new token, handed to the UI thread to save.
#[derive(Deserialize)]
pub struct SignedIn {
    pub token: String,
    pub email: String,
}

/// A sign-in that is ready to receive the browser's answer.
pub struct Attempt {
    listener: TcpListener,
    state: String,
    verifier: String,
    pub url: String,
}

#[derive(Debug, PartialEq, Eq)]
enum Callback {
    Code(String),
    Denied,
    /// Favicon requests, other programs, or a tab left over from an earlier attempt.
    NotOurs,
}

impl Attempt {
    pub fn start() -> Result<Self, String> {
        // Loopback only: not reachable from the network, and no Windows Firewall prompt.
        let listener = TcpListener::bind((Ipv4Addr::LOCALHOST, 0)).map_err(|e| format!("Could not start the sign-in: {e}"))?;
        listener.set_nonblocking(true).map_err(|e| format!("Could not start the sign-in: {e}"))?;
        let port = listener.local_addr().map_err(|e| format!("Could not start the sign-in: {e}"))?.port();

        let state = random_token();
        let verifier = random_token();
        let url = Url::parse_with_params(
            &format!("{}/connect", api_base()),
            [
                ("port", port.to_string()),
                ("state", state.clone()),
                ("code_challenge", challenge(&verifier)),
                ("name", pc_name()),
            ],
        )
        .map_err(|e| format!("Could not start the sign-in: {e}"))?
        .to_string();

        Ok(Self { listener, state, verifier, url })
    }

    /// Wait for the browser, then publish the token (or the failure) through [`Shared`].
    pub async fn finish(self, shared: Arc<Shared>, paths: AppPaths) {
        let result = match tokio::time::timeout(WAIT, self.wait()).await {
            Ok(result) => result,
            Err(_) => Err("Sign-in timed out. Please try again.".into()),
        };
        match result {
            Ok(Some(signed_in)) => {
                shared.put_signed_in(signed_in);
                shared.set_sign_in(SignInState::Idle);
            }
            Ok(None) => shared.set_sign_in(SignInState::Idle),
            Err(e) => {
                log_line(&paths, format!("sign-in failed: {e}"));
                shared.set_sign_in(SignInState::Failed(e));
            }
        }
    }

    /// `None` when the user pressed Cancel on the website.
    async fn wait(self) -> Result<Option<SignedIn>, String> {
        let listener = tokio::net::TcpListener::from_std(self.listener).map_err(|e| format!("Could not start the sign-in: {e}"))?;
        let (tx, mut rx) = mpsc::channel::<(TcpStream, String)>(8);

        loop {
            tokio::select! {
                accepted = listener.accept() => {
                    let Ok((mut stream, _)) = accepted else {
                        tokio::time::sleep(Duration::from_millis(100)).await;
                        continue;
                    };
                    // Browsers open spare connections that stay silent, so never wait on just one.
                    let tx = tx.clone();
                    tokio::spawn(async move {
                        if let Ok(Some(target)) = tokio::time::timeout(READ_TIMEOUT, read_target(&mut stream)).await {
                            let _ = tx.send((stream, target)).await;
                        }
                    });
                }
                Some((mut stream, target)) = rx.recv() => match parse_callback(&target, &self.state) {
                    Callback::NotOurs => respond(&mut stream, "404 Not Found", None, "Not found").await,
                    Callback::Denied => {
                        redirect(&mut stream, &api_base()).await;
                        return Ok(None);
                    }
                    Callback::Code(code) => {
                        let result = exchange(&code, &self.verifier).await;
                        match &result {
                            Ok(_) => redirect(&mut stream, &format!("{}/connect/done", api_base())).await,
                            Err(e) => respond(&mut stream, "502 Bad Gateway", None, &format!("{e}\n\nGo back to Game Tracker and try again.")).await,
                        }
                        return result.map(Some);
                    }
                },
            }
        }
    }
}

async fn exchange(code: &str, verifier: &str) -> Result<SignedIn, String> {
    let response = http_client()
        .post(format!("{}/api/connect/token", api_base()))
        .header(reqwest::header::ACCEPT, "application/json")
        .json(&serde_json::json!({ "code": code, "code_verifier": verifier }))
        .send()
        .await
        .map_err(|e| format!("Could not reach the server: {}", short_error(&e)))?;

    match response.status() {
        s if s.is_success() => response.json().await.map_err(|_| "The server sent an unexpected answer.".into()),
        StatusCode::BAD_REQUEST => Err("This sign-in has expired. Please try again.".into()),
        s => Err(format!("Server returned HTTP {}.", s.as_u16())),
    }
}

/// The request target ("/callback?code=...") of an HTTP GET, once its headers have arrived.
async fn read_target(stream: &mut TcpStream) -> Option<String> {
    let mut buf = Vec::new();
    let mut chunk = [0u8; 1024];
    while !buf.windows(4).any(|w| w == b"\r\n\r\n") {
        let n = stream.read(&mut chunk).await.ok()?;
        if n == 0 || buf.len() + n > MAX_REQUEST {
            return None;
        }
        buf.extend_from_slice(&chunk[..n]);
    }
    let head = String::from_utf8_lossy(&buf);
    let mut parts = head.lines().next()?.split(' ');
    (parts.next() == Some("GET")).then(|| parts.next().map(str::to_string))?
}

fn parse_callback(target: &str, expected_state: &str) -> Callback {
    let Ok(url) = Url::parse(&format!("http://127.0.0.1{target}")) else { return Callback::NotOurs };
    let param = |name: &str| url.query_pairs().find(|(k, _)| k == name).map(|(_, v)| v.into_owned());

    if url.path() != "/callback" || param("state").as_deref() != Some(expected_state) {
        return Callback::NotOurs;
    }
    match param("code") {
        Some(code) if !code.is_empty() => Callback::Code(code),
        _ => Callback::Denied,
    }
}

async fn redirect(stream: &mut TcpStream, location: &str) {
    respond(stream, "302 Found", Some(location), "").await;
}

async fn respond(stream: &mut TcpStream, status: &str, location: Option<&str>, body: &str) {
    let location = location.map(|l| format!("Location: {l}\r\n")).unwrap_or_default();
    let response = format!(
        "HTTP/1.1 {status}\r\n{location}Content-Type: text/plain; charset=utf-8\r\nContent-Length: {}\r\nCache-Control: no-store\r\nReferrer-Policy: no-referrer\r\nConnection: close\r\n\r\n{body}",
        body.len()
    );
    let _ = stream.write_all(response.as_bytes()).await;
    let _ = stream.shutdown().await;
}

/// 244 random bits from the OS, as 64 URL-safe characters.
fn random_token() -> String {
    format!("{}{}", uuid::Uuid::new_v4().simple(), uuid::Uuid::new_v4().simple())
}

/// PKCE S256.
fn challenge(verifier: &str) -> String {
    BASE64_URL_SAFE_NO_PAD.encode(ring::digest::digest(&ring::digest::SHA256, verifier.as_bytes()))
}

/// Shown on the website, so the user can tell their PCs apart.
fn pc_name() -> String {
    sysinfo::System::host_name()
        .ok()
        .map(|n| n.trim().chars().take(64).collect::<String>())
        .filter(|n| !n.is_empty())
        .unwrap_or_else(|| "Desktop tracker".into())
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn challenge_matches_rfc_7636() {
        assert_eq!(challenge("dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk"), "E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM");
    }

    #[test]
    fn attempts_are_unpredictable_and_fit_the_server_rules() {
        let (a, b) = (random_token(), random_token());
        assert_ne!(a, b);
        assert_eq!(a.len(), 64);
        assert_eq!(challenge(&a).len(), 43);
    }

    #[test]
    fn only_our_callback_is_accepted() {
        assert_eq!(parse_callback("/callback?code=abc&state=s1", "s1"), Callback::Code("abc".into()));
        assert_eq!(parse_callback("/callback?error=access_denied&state=s1", "s1"), Callback::Denied);
        assert_eq!(parse_callback("/callback?code=abc&state=other", "s1"), Callback::NotOurs);
        assert_eq!(parse_callback("/callback?code=abc", "s1"), Callback::NotOurs);
        assert_eq!(parse_callback("/favicon.ico", "s1"), Callback::NotOurs);
    }

    #[tokio::test]
    async fn a_silent_connection_does_not_block_the_answer() {
        let attempt = Attempt::start().unwrap();
        let addr = attempt.listener.local_addr().unwrap();
        let state = attempt.state.clone();
        let waiting = tokio::spawn(attempt.wait());

        let _silent = TcpStream::connect(addr).await.unwrap();
        let mut browser = TcpStream::connect(addr).await.unwrap();
        browser
            .write_all(format!("GET /callback?error=access_denied&state={state} HTTP/1.1\r\nHost: x\r\n\r\n").as_bytes())
            .await
            .unwrap();

        let result = tokio::time::timeout(Duration::from_secs(5), waiting).await.expect("answered").unwrap();
        assert!(matches!(result, Ok(None)));
    }
}
