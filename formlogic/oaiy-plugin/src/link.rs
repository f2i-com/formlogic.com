//! The plugin's own link to a FormLogic account, separate from OAIY's: a key good for backups and
//! nothing else, kept in `link.json`, which goes with the plugin. There are two ways to get one.
//!
//! - [`sign_in`]: a sign-in in the browser with a one-time code (PKCE, RFC 8252). The plugin opens
//!   the browser itself, so the sign-in address never appears in a command's answer.
//! - [`redeem`]: FormLogic sends a one-time code through OAIY's link to this computer, and the
//!   plugin swaps it. OAIY's own key stays with OAIY: the link only carries the message.

use std::io::{Read as _, Write as _};
use std::net::{Shutdown, TcpListener, TcpStream};
use std::path::Path;
use std::time::{Duration, Instant};

use base64::Engine as _;
use serde::{Deserialize, Serialize};
use serde_json::Value;
use sha2::{Digest, Sha256};
use zeroize::{Zeroize as _, Zeroizing};

use crate::{client, native, run, secret_file};

const FILE: &str = "link.json";
const CLIENT_ID: &str = "formlogic-backups-plugin";
const SCOPE: &str = "data:snapshot";
/// How long the person has to sign in and approve.
const SIGN_IN: Duration = Duration::from_secs(300);
/// Well over any request. A browser sends cookies for 127.0.0.1 here too, whatever their port.
const MAX_REQUEST_BYTES: usize = 65_536;

const URL_SAFE: base64::engine::general_purpose::GeneralPurpose = base64::engine::general_purpose::URL_SAFE_NO_PAD;

/// The linked account. Deliberately not `Debug`: it holds the key, and zeroises it on drop.
#[derive(Clone, Serialize, Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct Account {
    pub base_url: String,
    pub credential: String,
    pub account_id: String,
    pub account_email: String,
    pub api_key_id: String,
    pub linked_at: String,
}

impl Drop for Account {
    fn drop(&mut self) {
        self.credential.zeroize();
    }
}

pub fn load(data: &Path) -> Result<Option<Account>, String> {
    match std::fs::read(data.join(FILE)) {
        Ok(bytes) => {
            let bytes = Zeroizing::new(bytes);
            serde_json::from_slice(&bytes).map(Some).map_err(|_| "This computer's link to FormLogic is damaged. Forget it and connect again.".to_string())
        }
        Err(e) if e.kind() == std::io::ErrorKind::NotFound => Ok(None),
        Err(e) => Err(format!("Could not read this computer's link to FormLogic: {e}")),
    }
}

pub fn save(data: &Path, account: &Account) -> Result<(), String> {
    let bytes = Zeroizing::new(serde_json::to_vec_pretty(account).map_err(|e| e.to_string())?);
    secret_file::write(&data.join(FILE), &*bytes).map_err(|e| format!("Could not save the link: {e}"))
}

/// Saves a link FormLogic has just made, or ends it there. Until it is saved the key is in this
/// program's memory and nowhere else: lost, nothing here can use it and the next start finds no
/// link, while FormLogic goes on holding a key for this computer. So a save that fails ends the
/// link at FormLogic while the key still works, and says so if that could not be done either.
pub fn keep(data: &Path, account: &Account) -> Result<(), String> {
    keep_or(data, account, |account| client::unlink(account).is_ok())
}

fn keep_or(data: &Path, account: &Account, end: impl FnOnce(&Account) -> bool) -> Result<(), String> {
    save(data, account).map_err(|failed| {
        if end(account) {
            format!("{failed}. Nothing was connected.")
        } else {
            format!("{failed}. Nothing was connected here, but FormLogic could not be told and still holds the key it made for this computer. Remove it there, under Settings, API keys.")
        }
    })
}

pub fn remove(data: &Path) -> Result<(), String> {
    match std::fs::remove_file(data.join(FILE)) {
        Err(e) if e.kind() != std::io::ErrorKind::NotFound => Err(format!("Could not forget the link: {e}")),
        _ => Ok(()),
    }
}

fn loopback(host: &str) -> bool {
    matches!(host, "localhost" | "127.0.0.1" | "[::1]")
}

/// A server as typed, as `https://host[:port][/path]` with no slash at the end. Plain http is for a
/// server on this computer: the sign-in would otherwise cross the network in the open.
pub fn normalise_server(typed: &str) -> Result<String, String> {
    let bad = || "That isn't a server address. Enter it as https://your-formlogic.example.".to_string();
    let typed = typed.trim().trim_end_matches('/');
    // Require printable ASCII graphic characters across scheme, authority, and path so Unicode
    // BiDi override/isolate marks or homoglyphs in the path cannot spoof confirmation dialogs.
    if typed.is_empty() || typed.len() > 200 || typed.chars().any(|c| !c.is_ascii_graphic() || "\\@?#%\"'<>".contains(c)) {
        return Err(bad());
    }
    let (scheme, rest) = match typed.split_once("://") {
        Some((scheme, rest)) => (scheme.to_ascii_lowercase(), rest),
        None => ("https".to_string(), typed),
    };
    let (authority, path) = match rest.split_once('/') {
        Some((authority, path)) => (authority.to_ascii_lowercase(), format!("/{path}")),
        None => (rest.to_ascii_lowercase(), String::new()),
    };
    if path.split('/').any(|part| part == "." || part == "..") {
        return Err(bad());
    }
    let (host, port) = match authority.rsplit_once(':') {
        Some((host, port)) if !authority.ends_with(']') => (host.to_string(), Some(port.to_string())),
        _ => (authority.clone(), None),
    };
    let plain_name = !host.is_empty() && host.chars().all(|c| c.is_ascii_alphanumeric() || c == '-' || c == '.') && !host.starts_with(['-', '.']);
    if !plain_name && !loopback(&host) {
        return Err(bad());
    }
    if port.as_deref().is_some_and(|port| port.parse::<u16>().map_or(true, |number| number == 0)) {
        return Err(bad());
    }
    match scheme.as_str() {
        "https" => {}
        "http" if loopback(&host) => {}
        "http" => return Err("A server across the network must use https.".to_string()),
        _ => return Err(bad()),
    }
    Ok(format!("{scheme}://{authority}{path}"))
}

fn encode(text: &str) -> String {
    text.bytes().map(|b| if b.is_ascii_alphanumeric() || b"-._~".contains(&b) { (b as char).to_string() } else { format!("%{b:02X}") }).collect()
}

fn decode(text: &str) -> String {
    let bytes = text.as_bytes();
    let mut out = Vec::with_capacity(bytes.len());
    let mut at = 0;
    while at < bytes.len() {
        let hex = (bytes[at] == b'%').then(|| bytes.get(at + 1..at + 3)).flatten().and_then(|pair| std::str::from_utf8(pair).ok()).and_then(|pair| u8::from_str_radix(pair, 16).ok());
        match hex {
            Some(byte) => {
                out.push(byte);
                at += 3;
            }
            None => {
                out.push(if bytes[at] == b'+' { b' ' } else { bytes[at] });
                at += 1;
            }
        }
    }
    String::from_utf8_lossy(&out).into_owned()
}

fn random_text() -> Result<String, String> {
    let mut random = [0u8; 32];
    getrandom::fill(&mut random).map_err(|e| e.to_string())?;
    Ok(URL_SAFE.encode(random))
}

fn challenge_of(verifier: &str) -> String {
    URL_SAFE.encode(Sha256::digest(verifier.as_bytes()))
}

fn authorize_url(server: &str, redirect: &str, challenge: &str, state: &str, device: Option<&str>) -> String {
    let mut url = format!(
        "{server}/oauth/authorize?response_type=code&client_id={CLIENT_ID}&redirect_uri={}&scope={}&code_challenge={challenge}&code_challenge_method=S256&state={state}",
        encode(redirect),
        encode(SCOPE),
    );
    if let Some(device) = device {
        url.push_str(&format!("&device={}", encode(device)));
    }
    url
}

/// What the browser came back with.
#[derive(Debug, PartialEq, Eq)]
enum Callback {
    Code(String),
    Refused,
    /// Not for this sign-in: a favicon, another program, a state that doesn't match.
    Ignored,
}

fn read_callback(request_line: &str, state: &str) -> Callback {
    let target = request_line.strip_prefix("GET ").and_then(|rest| rest.split(' ').next()).unwrap_or("");
    let Some(query) = target.strip_prefix("/callback?") else { return Callback::Ignored };
    let field = |name: &str| query.split('&').find_map(|pair| pair.split_once('=').filter(|(key, _)| *key == name).map(|(_, value)| decode(value)));
    if !field("state").is_some_and(|sent| oaiy_crypto::zeroize::ct_eq(sent.as_bytes(), state.as_bytes())) {
        return Callback::Ignored;
    }
    match (field("code"), field("error")) {
        (Some(code), None) if !code.is_empty() => Callback::Code(code),
        _ => Callback::Refused,
    }
}

fn answer_browser(stream: &mut TcpStream, status: &str, words: &str) {
    let ok = words == CONNECTED;
    let badge_bg = if ok { "rgba(16,185,129,.16)" } else { "rgba(245,158,11,.16)" };
    let badge_fg = if ok { "#10b981" } else { "#f59e0b" };
    let icon = if ok {
        "<svg viewBox=\"0 0 24 24\" width=22 height=22 fill=none stroke=currentColor stroke-width=2.2 stroke-linecap=round stroke-linejoin=round aria-hidden=true><path d=\"M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z\"/><path d=\"M9 12l2 2 4-4\"/></svg>"
    } else {
        "<svg viewBox=\"0 0 24 24\" width=22 height=22 fill=none stroke=currentColor stroke-width=2.2 stroke-linecap=round stroke-linejoin=round aria-hidden=true><circle cx=12 cy=12 r=10/><line x1=12 y1=8 x2=12 y2=12/><line x1=12 y1=16 x2=12.01 y2=16/></svg>"
    };
    let heading = if ok { "Connected" } else { "FormLogic Backups" };
    let page = format!(
        "<!doctype html><html lang=en><meta charset=utf-8><meta name=viewport content=\"width=device-width,initial-scale=1\"><title>FormLogic Backups</title>\
        <style>:root{{color-scheme:light dark;--bg:#ecefe9;--card:#f8faf6;--border:#d0d7cd;--ink:#14171a;--muted:#525d69;--shadow:0 12px 32px rgba(20,23,26,.08)}}@media(prefers-color-scheme:dark){{:root{{--bg:#101216;--card:#161a21;--border:#2a3140;--ink:#f3f5f8;--muted:#98a2b3;--shadow:0 16px 40px rgba(0,0,0,.45)}}}}*{{box-sizing:border-box}}body{{margin:0;min-height:100vh;display:grid;place-items:center;font:15px/1.5 system-ui,-apple-system,Segoe UI,sans-serif;background:var(--bg);color:var(--ink);padding:24px}}.c{{max-width:420px;width:100%;background:var(--card);color:var(--ink);border:1px solid var(--border);border-radius:14px;padding:28px 26px;text-align:center;box-shadow:var(--shadow)}}.b{{width:44px;height:44px;border-radius:12px;background:{badge_bg};color:{badge_fg};display:inline-flex;align-items:center;justify-content:center;margin:0 auto 14px}}h1{{margin:0 0 8px;font-size:19px;font-weight:650;letter-spacing:-.01em;color:var(--ink)}}p{{margin:0;font-size:14px;color:var(--muted)}}</style>\
        <main class=c><div class=b>{icon}</div><h1>{heading}</h1><p>{words}</p></main></html>"
    );
    let _ = write!(
        stream,
        "HTTP/1.1 {status}\r\nContent-Type: text/html; charset=utf-8\r\nContent-Length: {}\r\nConnection: close\r\nCache-Control: no-store\r\nReferrer-Policy: no-referrer\r\nX-Content-Type-Options: nosniff\r\nContent-Security-Policy: default-src 'none'; style-src 'unsafe-inline'\r\n\r\n{page}",
        page.len()
    );
    let _ = stream.flush();
    // Closed from this end first, and only then let go: closing with bytes unread resets the
    // connection, the browser loses the page, and its retry finds nobody listening.
    let _ = stream.shutdown(Shutdown::Write);
    let _ = stream.set_read_timeout(Some(Duration::from_secs(1)));
    let mut rest = [0u8; 1024];
    while matches!(stream.read(&mut rest), Ok(read) if read > 0) {}
}

/// Reads the whole request and gives back its first line. A browser also opens connections it
/// sends nothing on, so a silent one is let go after a moment, and a slow one no later: this is one
/// connection at a time, and nothing here should be able to hold up the sign-in.
fn first_line(stream: &mut TcpStream) -> Option<String> {
    stream.set_read_timeout(Some(Duration::from_secs(1))).ok()?;
    let until = Instant::now() + Duration::from_secs(3);
    let mut bytes = Vec::new();
    let mut chunk = [0u8; 4096];
    while Instant::now() < until && bytes.len() < MAX_REQUEST_BYTES && !bytes.windows(4).any(|end| end == b"\r\n\r\n") {
        let read = stream.read(&mut chunk).ok()?;
        if read == 0 {
            break;
        }
        bytes.extend_from_slice(&chunk[..read]);
    }
    String::from_utf8_lossy(&bytes).lines().next().map(str::to_string)
}

const CONNECTED: &str = "FormLogic Backups is connected. You can close this tab.";
const NOT_CONNECTED: &str = "Nothing was connected. FormLogic Backups says why. You can close this tab and try again.";

/// Waits for the browser to come back with this sign-in's code, and has `swap` exchange it while
/// the browser waits for its page. The code arriving is not the link: FormLogic can still refuse
/// the exchange (a code used or expired, an account with no room for another computer), and the
/// key it answers with can fail to be saved. The tab said "connected" beside a window saying it
/// had failed. So `swap` is everything up to a link this computer keeps, and the tab is told once
/// it has answered, and told which.
fn wait_for_code<T>(listener: &TcpListener, state: &str, until: Instant, swap: impl FnOnce(&str) -> Result<T, String>) -> Result<T, String> {
    listener.set_nonblocking(true).map_err(|e| e.to_string())?;
    while Instant::now() < until {
        let mut stream = match listener.accept() {
            Ok((stream, _)) => stream,
            Err(e) if e.kind() == std::io::ErrorKind::WouldBlock => {
                std::thread::sleep(Duration::from_millis(100));
                continue;
            }
            Err(e) => return Err(format!("The sign-in stopped: {e}")),
        };
        let _ = stream.set_nonblocking(false);
        match first_line(&mut stream).map(|line| read_callback(&line, state)) {
            Some(Callback::Code(code)) => {
                let swapped = swap(&code);
                answer_browser(&mut stream, "200 OK", if swapped.is_ok() { CONNECTED } else { NOT_CONNECTED });
                return swapped;
            }
            Some(Callback::Refused) => {
                answer_browser(&mut stream, "200 OK", "Nothing was connected. You can close this tab.");
                return Err("The sign-in was refused in the browser.".to_string());
            }
            _ => answer_browser(&mut stream, "404 Not Found", "Not found."),
        }
    }
    Err("The sign-in timed out. Try again.".to_string())
}

/// Why FormLogic refused, in its own words. The token exchange answers as OAuth does (RFC 6749
/// §5.2: `error`, a code, and `error_description`, a sentence), and the swap of a code sent through
/// a link as the rest of FormLogic does (`error: true` and a `message`). Read for `message` alone,
/// every refused exchange said only that FormLogic did not finish connecting.
fn refusal_words(body: &Value) -> Option<String> {
    let said = |field: &str| body.get(field).and_then(Value::as_str).map(str::trim).filter(|said| !said.is_empty());
    if let Some(oauth) = said("error_description").or_else(|| said("error")) {
        return Some(run::short(&format!("FormLogic did not finish connecting: {oauth}")));
    }
    said("message").map(run::short)
}

/// What a FormLogic that knows this plugin answers with: a key, and whose it is.
fn account_from(server: &str, sent: Result<ureq::Response, ureq::Error>) -> Result<Account, String> {
    const REFUSED: &str = "FormLogic did not finish connecting. Try again.";
    let body: Value = match sent {
        Ok(response) if response.status() == 200 => client::read_json(response).ok_or(REFUSED)?,
        Err(ureq::Error::Status(_, response)) => {
            let said = client::read_json(response).as_ref().and_then(refusal_words);
            return Err(said.unwrap_or_else(|| REFUSED.to_string()));
        }
        _ => return Err(REFUSED.to_string()),
    };
    let text = |field: &str| body.get(field).and_then(Value::as_str).map(str::to_string).filter(|value| !value.is_empty());
    let (Some(credential), Some(api_key_id), Some(account_id)) = (text("formlogic_api_key"), text("api_key_id"), text("account_id")) else {
        return Err(REFUSED.to_string());
    };
    Ok(Account {
        base_url: server.to_string(),
        credential,
        api_key_id,
        account_id,
        account_email: text("account_email").unwrap_or_default(),
        linked_at: chrono::Utc::now().to_rfc3339_opts(chrono::SecondsFormat::Secs, true),
    })
}

fn exchange(server: &str, code: &str, verifier: &str, redirect: &str) -> Result<Account, String> {
    account_from(
        server,
        client::agent(Duration::from_secs(30)).post(&format!("{server}/api/oauth/token")).send_form(&[
            ("grant_type", "authorization_code"),
            ("client_id", CLIENT_ID),
            ("code", code),
            ("code_verifier", verifier),
            ("redirect_uri", redirect),
        ]),
    )
}

/// Swaps a one-time code FormLogic sent through OAIY's link for this plugin's key.
pub fn redeem(server: &str, code: &str) -> Result<Account, String> {
    account_from(server, client::agent(Duration::from_secs(30)).post(&format!("{server}/api/oauth/backup-link")).send_form(&[("code", code)]))
}

/// Whether an account's name is one line of plain text, fit for a window. Whoever sends it chose it.
pub fn plain_name(name: &str) -> bool {
    !name.is_empty()
        && name.len() <= 254
        && !name.chars().any(|c| c.is_control() || c.is_whitespace() || matches!(c, '\u{061c}' | '\u{200b}'..='\u{200f}' | '\u{202a}'..='\u{202e}' | '\u{2060}'..='\u{206f}' | '\u{feff}'))
}

/// Whether this server knows the plugin, before a browser opens on a page that says it doesn't.
fn check_server(server: &str) -> Result<(), String> {
    let probe = format!(
        "{server}/api/oauth/authorize-info?client_id={CLIENT_ID}&redirect_uri={}&scope={}&code_challenge={}&code_challenge_method=S256",
        encode("http://127.0.0.1/callback"),
        encode(SCOPE),
        "a".repeat(43),
    );
    const NOT_FORMLOGIC: &str = "That server didn't answer as FormLogic does. Check the address.";
    match client::agent(Duration::from_secs(15)).get(&probe).call() {
        Ok(response) if response.status() == 200 => client::read_json(response).map(|_| ()).ok_or_else(|| NOT_FORMLOGIC.to_string()),
        Err(ureq::Error::Status(_, response)) => match client::read_json(response) {
            Some(body) if body.get("error").and_then(Value::as_str) == Some("invalid_client") => {
                Err("This FormLogic doesn't know the backup plugin yet. It needs updating to a version that has FormLogic Backups.".to_string())
            }
            _ => Err(NOT_FORMLOGIC.to_string()),
        },
        Err(ureq::Error::Transport(failure)) => Err(format!("Could not reach that server: {}", failure.kind())),
        _ => Err(NOT_FORMLOGIC.to_string()),
    }
}

/// The whole sign-in, from opening the browser to a link kept in `data`. `server` is already
/// normal. The link is saved before the browser's tab is answered: see [`wait_for_code`].
pub fn sign_in(server: &str, device: Option<&str>, data: &Path) -> Result<Account, String> {
    check_server(server)?;
    let listener = TcpListener::bind(("127.0.0.1", 0)).map_err(|e| format!("Could not listen for the sign-in: {e}"))?;
    let port = listener.local_addr().map_err(|e| e.to_string())?.port();
    let redirect = format!("http://127.0.0.1:{port}/callback");
    let verifier = random_text()?;
    let state = random_text()?;
    native::open_url(&authorize_url(server, &redirect, &challenge_of(&verifier), &state, device))?;
    wait_for_code(&listener, &state, Instant::now() + SIGN_IN, |code| {
        let account = exchange(server, code, &verifier, &redirect)?;
        keep(data, &account)?;
        Ok(account)
    })
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_server_is_put_in_one_form() {
        assert_eq!(normalise_server("https://Forms.Example.com/").unwrap(), "https://forms.example.com");
        assert_eq!(normalise_server("forms.example.com").unwrap(), "https://forms.example.com");
        assert_eq!(normalise_server(" https://example.com:8443/formlogic/ ").unwrap(), "https://example.com:8443/formlogic");
        assert_eq!(normalise_server("http://127.0.0.1:8091").unwrap(), "http://127.0.0.1:8091");
        assert_eq!(normalise_server("http://localhost:8091").unwrap(), "http://localhost:8091");
        assert_eq!(normalise_server("http://[::1]:8091").unwrap(), "http://[::1]:8091");
    }

    #[test]
    fn plain_http_is_only_for_this_computer() {
        assert!(normalise_server("http://forms.example.com").unwrap_err().contains("https"));
        assert!(normalise_server("http://localhost.example.com").is_err());
        assert!(normalise_server("http://127.0.0.1.example.com").is_err());
    }

    #[test]
    fn an_address_that_could_mean_two_things_is_refused() {
        for bad in [
            "", "ftp://example.com", "file:///etc/passwd", "https://user:pw@example.com", "https://good.example@evil.example", "https://example.com?x=1", "https://example.com#x",
            "https://exa mple.com", "https://example.com\\@evil.example", "https://example.com/../x", "https://example.com:99999", "https://example.com:0", "https://example.com:x",
            "https://-example.com", "https:///x", "javascript:alert(1)",
            "https://evil.example/\u{202e}moc.cigolmrof", "https://evil.example/\u{061c}spoof",
        ] {
            assert!(normalise_server(bad).is_err(), "{bad}");
        }
        assert!(!plain_name("user\u{061c}@example.com"));
    }

    #[test]
    fn the_challenge_is_rfc_7636s() {
        // RFC 7636, appendix B.
        assert_eq!(challenge_of("dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk"), "E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM");
    }

    #[test]
    fn the_sign_in_address_asks_for_the_one_scope() {
        let url = authorize_url("https://x.example", "http://127.0.0.1:5111/callback", "abc", "st", Some("Front Desk"));
        assert!(url.starts_with("https://x.example/oauth/authorize?"), "{url}");
        assert!(url.contains("client_id=formlogic-backups-plugin"));
        assert!(url.contains("redirect_uri=http%3A%2F%2F127.0.0.1%3A5111%2Fcallback"));
        assert!(url.contains("scope=data%3Asnapshot"));
        assert!(url.contains("code_challenge_method=S256"));
        assert!(url.contains("device=Front%20Desk"));
    }

    #[test]
    fn only_this_sign_ins_answer_counts() {
        let state = "right-state";
        assert_eq!(read_callback("GET /callback?code=c1&state=right-state HTTP/1.1", state), Callback::Code("c1".to_string()));
        assert_eq!(read_callback("GET /callback?error=access_denied&state=right-state HTTP/1.1", state), Callback::Refused);
        assert_eq!(read_callback("GET /callback?code=c1&state=wrong HTTP/1.1", state), Callback::Ignored);
        assert_eq!(read_callback("GET /callback?code=c1 HTTP/1.1", state), Callback::Ignored);
        assert_eq!(read_callback("GET /favicon.ico HTTP/1.1", state), Callback::Ignored);
        assert_eq!(read_callback("POST /callback?code=c1&state=right-state HTTP/1.1", state), Callback::Ignored);
    }

    #[test]
    fn the_browser_comes_back_through_the_listener() {
        let listener = TcpListener::bind(("127.0.0.1", 0)).unwrap();
        let port = listener.local_addr().unwrap().port();
        let browser = std::thread::spawn(move || {
            for target in ["/favicon.ico", "/callback?code=wrong&state=other", "/callback?code=the%2Dcode&state=st"] {
                let mut stream = TcpStream::connect(("127.0.0.1", port)).unwrap();
                write!(stream, "GET {target} HTTP/1.1\r\nHost: x\r\n\r\n").unwrap();
                let mut answer = String::new();
                stream.read_to_string(&mut answer).unwrap();
                assert!(answer.contains("Connection: close"), "{answer}");
            }
        });
        assert_eq!(wait_for_code(&listener, "st", Instant::now() + Duration::from_secs(20), |code| Ok(code.to_string())).unwrap(), "the-code");
        browser.join().unwrap();
    }

    /// One browser coming back with a code, and what its tab was shown.
    fn browser_with_code(port: u16) -> std::thread::JoinHandle<String> {
        std::thread::spawn(move || {
            let mut stream = TcpStream::connect(("127.0.0.1", port)).unwrap();
            write!(stream, "GET /callback?code=c&state=st HTTP/1.1\r\nHost: x\r\n\r\n").unwrap();
            let mut answer = String::new();
            stream.read_to_string(&mut answer).unwrap();
            answer
        })
    }

    /// The code arriving is not the link. The tab said "connected" as soon as it had, and
    /// FormLogic then refused the exchange.
    #[test]
    fn the_tab_says_connected_only_once_the_code_was_swapped() {
        let listener = TcpListener::bind(("127.0.0.1", 0)).unwrap();
        let browser = browser_with_code(listener.local_addr().unwrap().port());
        let refused = wait_for_code(&listener, "st", Instant::now() + Duration::from_secs(20), |_| Err::<Account, _>("FormLogic did not finish connecting: Authorization code expired".to_string()));
        assert_eq!(refused.err().unwrap(), "FormLogic did not finish connecting: Authorization code expired");
        let shown = browser.join().unwrap();
        assert!(shown.contains("Nothing was connected"), "{shown}");
        assert!(!shown.contains("is connected"), "{shown}");

        // And it waits for the swap: nothing is shown while FormLogic has not answered.
        let listener = TcpListener::bind(("127.0.0.1", 0)).unwrap();
        let browser = browser_with_code(listener.local_addr().unwrap().port());
        let swapped = wait_for_code(&listener, "st", Instant::now() + Duration::from_secs(20), |code| {
            assert!(!browser.is_finished(), "the tab was answered before the swap");
            std::thread::sleep(Duration::from_millis(300));
            assert!(!browser.is_finished(), "the tab was answered before the swap");
            Ok(code.to_string())
        });
        assert_eq!(swapped.unwrap(), "c");
        assert!(browser.join().unwrap().contains("FormLogic Backups is connected"));
    }

    /// FormLogic answering an exchange with a refusal.
    fn refusal(status: u16, body: Value) -> ureq::Error {
        ureq::Error::Status(status, ureq::Response::new(status, "Refused", &body.to_string()).unwrap())
    }

    #[test]
    fn a_refused_exchange_says_why_in_formlogics_words() {
        let why = |status: u16, body: Value| account_from("https://x.example", Err(refusal(status, body))).err().unwrap();
        // The token exchange, as OAuth answers (McpOAuthController::oauthError).
        assert_eq!(
            why(400, serde_json::json!({"error": "invalid_grant", "error_description": "Authorization code expired"})),
            "FormLogic did not finish connecting: Authorization code expired"
        );
        assert_eq!(why(401, serde_json::json!({"error": "invalid_client"})), "FormLogic did not finish connecting: invalid_client");
        // A code sent through a link, as the rest of FormLogic answers (BackupLinkController::redeem).
        assert_eq!(
            why(400, serde_json::json!({"error": true, "message": "That code is not valid. Start again from FormLogic.", "code": "backup_link_invalid"})),
            "That code is not valid. Start again from FormLogic."
        );
        // Nothing said, or nothing readable.
        assert_eq!(why(500, serde_json::json!({"error": true})), "FormLogic did not finish connecting. Try again.");
        assert_eq!(why(400, serde_json::json!({"error_description": "x".repeat(10_000)})).chars().count(), 200);
    }

    /// What a browser does: an idle connection first, then a long request. Closing with its
    /// headers unread would reset the connection and lose the page.
    #[test]
    fn a_browsers_long_request_gets_its_page() {
        let listener = TcpListener::bind(("127.0.0.1", 0)).unwrap();
        let port = listener.local_addr().unwrap().port();
        let browser = std::thread::spawn(move || {
            let _idle = TcpStream::connect(("127.0.0.1", port)).unwrap();
            let mut stream = TcpStream::connect(("127.0.0.1", port)).unwrap();
            let cookies = "x".repeat(20_000);
            write!(stream, "GET /callback?code=c&state=st HTTP/1.1\r\nHost: x\r\nCookie: {cookies}\r\n\r\n").unwrap();
            let mut answer = String::new();
            stream.read_to_string(&mut answer).unwrap();
            answer
        });
        assert_eq!(wait_for_code(&listener, "st", Instant::now() + Duration::from_secs(20), |code| Ok(code.to_string())).unwrap(), "c");
        assert!(browser.join().unwrap().contains("FormLogic Backups is connected"));
    }

    #[test]
    fn a_sign_in_nobody_finishes_gives_up() {
        let listener = TcpListener::bind(("127.0.0.1", 0)).unwrap();
        assert!(wait_for_code(&listener, "st", Instant::now() + Duration::from_millis(200), |code| Ok(code.to_string())).unwrap_err().contains("timed out"));
    }

    #[test]
    fn the_link_is_saved_and_forgotten() {
        let dir = std::env::temp_dir().join(format!("fl-backups-link-{}", std::process::id()));
        let _ = std::fs::remove_dir_all(&dir);
        std::fs::create_dir_all(&dir).unwrap();
        assert!(load(&dir).unwrap().is_none());
        let account = Account { base_url: "https://x.example".into(), credential: "flk_x".into(), account_id: "u1".into(), account_email: "a@x.example".into(), api_key_id: "k1".into(), linked_at: "now".into() };
        save(&dir, &account).unwrap();
        assert_eq!(load(&dir).unwrap().unwrap().credential, "flk_x");
        remove(&dir).unwrap();
        assert!(load(&dir).unwrap().is_none());
        remove(&dir).unwrap();
        let _ = std::fs::remove_dir_all(dir);
    }

    /// The key FormLogic answers with is only in memory until it is saved. With nowhere to save
    /// it, FormLogic was left holding a key for a computer that had none.
    #[test]
    fn a_link_that_cannot_be_saved_is_ended_at_formlogic() {
        let dir = std::env::temp_dir().join(format!("fl-backups-keep-{}", std::process::id()));
        let _ = std::fs::remove_dir_all(&dir);
        std::fs::create_dir_all(&dir).unwrap();
        // A file where the plugin's folder should be: nothing can be saved in it.
        let nowhere = dir.join("data");
        std::fs::write(&nowhere, b"not a folder").unwrap();
        let account = Account { base_url: "https://x.example".into(), credential: "flk_x".into(), account_id: "u1".into(), account_email: "a@x.example".into(), api_key_id: "k1".into(), linked_at: "now".into() };

        let mut ended = Vec::new();
        let failed = keep_or(&nowhere, &account, |account| {
            ended.push(account.api_key_id.clone());
            true
        })
        .unwrap_err();
        assert!(failed.starts_with("Could not save the link: "), "{failed}");
        assert!(failed.ends_with(". Nothing was connected."), "{failed}");
        assert_eq!(ended, ["k1"], "the key it could not keep is ended");

        // FormLogic out of reach as well: the person is told where the key is left.
        let failed = keep_or(&nowhere, &account, |_| false).unwrap_err();
        assert!(failed.starts_with("Could not save the link: "), "{failed}");
        assert!(failed.contains("FormLogic could not be told") && failed.ends_with("under Settings, API keys."), "{failed}");

        // A link that is saved is not ended.
        keep_or(&dir.join("kept"), &account, |_| panic!("a saved link was ended")).unwrap();
        assert_eq!(load(&dir.join("kept")).unwrap().unwrap().credential, "flk_x");
        let _ = std::fs::remove_dir_all(dir);
    }
}
