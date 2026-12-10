//! The built program, spoken to as OAIY speaks to it: JSON-RPC lines over stdin and stdout, in a
//! folder of its own, with the plugin's windows answered from a file.
//!
//! `cargo test --features scripted-dialogs`. Without the feature there is nobody to answer them.

#![cfg(feature = "scripted-dialogs")]

use std::io::{BufRead, BufReader, Read, Write};
use std::path::{Path, PathBuf};
use std::process::{Child, ChildStdin, Command, Stdio};
use std::sync::atomic::{AtomicU32, Ordering};
use std::sync::mpsc::{channel, Receiver};
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};

use serde_json::{json, Value};

const WORDS: &str = "abandon abandon abandon abandon abandon abandon abandon abandon abandon abandon abandon about";
const OTHER_WORDS: &str = "legal winner thank year wave sausage worth useful legal winner thank yellow";
/// How long a line may take. OAIY allows 10 seconds for init and 5 for health.
const IN_TIME: Duration = Duration::from_secs(5);

static NEXT_FOLDER: AtomicU32 = AtomicU32::new(0);

struct Plugin {
    child: Child,
    stdin: Option<ChildStdin>,
    lines: Receiver<Value>,
    held: Vec<Value>,
    next_id: u64,
    next_request: u64,
    folder: PathBuf,
}

fn folder() -> PathBuf {
    let dir = std::env::temp_dir().join(format!("fl-backups-protocol-{}-{}", std::process::id(), NEXT_FOLDER.fetch_add(1, Ordering::Relaxed)));
    let _ = std::fs::remove_dir_all(&dir);
    std::fs::create_dir_all(dir.join("data")).unwrap();
    std::fs::create_dir_all(dir.join("windows")).unwrap();
    dir
}

impl Plugin {
    fn start() -> Plugin {
        Plugin::start_with(json!({"desktopVersion": "0.1.11", "pluginApiVersion": 1, "devMode": false}))
    }

    /// Started by an OAIY that says it answers `calls` (`hostCalls`, as OAIY's `plugin.init` has it).
    #[cfg(windows)]
    fn start_answering(calls: &[&str]) -> Plugin {
        Plugin::start_with(json!({"desktopVersion": "0.1.12", "pluginApiVersion": 1, "devMode": false, "hostCalls": calls}))
    }

    fn start_with(init: Value) -> Plugin {
        let folder = folder();
        let mut child = Command::new(env!("CARGO_BIN_EXE_formlogic-backups"))
            .env_clear()
            .env("SystemRoot", std::env::var_os("SystemRoot").unwrap_or_default())
            .env("OAIY_PLUGIN_DATA_DIR", folder.join("data"))
            .env("FORMLOGIC_BACKUPS_SCRIPTED", folder.join("windows"))
            .stdin(Stdio::piped())
            .stdout(Stdio::piped())
            .stderr(Stdio::null())
            .spawn()
            .unwrap();
        let stdin = child.stdin.take();
        let stdout = child.stdout.take().unwrap();
        let (send, lines) = channel();
        std::thread::spawn(move || {
            for line in BufReader::new(stdout).lines().map_while(Result::ok) {
                let message: Value = serde_json::from_str(&line).expect("every line is JSON");
                if send.send(message).is_err() {
                    return;
                }
            }
        });
        let mut plugin = Plugin { child, stdin, lines, held: Vec::new(), next_id: 0, next_request: 0, folder };
        assert_eq!(plugin.rpc("plugin.init", init)["result"], json!({"ok": true}));
        plugin
    }

    /// A request the plugin makes of OAIY, once it does.
    #[cfg(windows)]
    fn asked_of_oaiy(&mut self, method: &str) -> Value {
        if let Some(at) = self.held.iter().position(|message| message["method"] == method) {
            return self.held.remove(at);
        }
        loop {
            let message = self.lines.recv_timeout(IN_TIME).unwrap_or_else(|_| panic!("the plugin did not ask OAIY {method} in time"));
            if message["method"] == method {
                return message;
            }
            self.held.push(message);
        }
    }

    /// OAIY's answer to a request of the plugin's: `answer` is its `result` or its `error` member.
    #[cfg(windows)]
    fn answer_as_oaiy(&mut self, id: &Value, answer: Value) {
        let mut line = json!({"jsonrpc": "2.0", "id": id});
        for (key, value) in answer.as_object().unwrap() {
            line[key] = value.clone();
        }
        let stdin = self.stdin.as_mut().unwrap();
        writeln!(stdin, "{line}").unwrap();
        stdin.flush().unwrap();
    }

    fn send(&mut self, id: u64, method: &str, params: Value) {
        let line = json!({"jsonrpc": "2.0", "id": id, "method": method, "params": params}).to_string();
        let stdin = self.stdin.as_mut().unwrap();
        writeln!(stdin, "{line}").unwrap();
        stdin.flush().unwrap();
    }

    fn wait_for(&mut self, id: u64) -> Value {
        if let Some(at) = self.held.iter().position(|message| message["id"] == id) {
            return self.held.remove(at);
        }
        loop {
            let message = self.lines.recv_timeout(IN_TIME).unwrap_or_else(|_| panic!("no answer to {id} in time"));
            if message["id"] == id {
                return message;
            }
            self.held.push(message);
        }
    }

    fn rpc(&mut self, method: &str, params: Value) -> Value {
        self.next_id += 1;
        let id = self.next_id;
        self.send(id, method, params);
        self.wait_for(id)
    }

    /// A command as OAIY forwards one, with the request id it sends for a journalled command.
    fn request(&mut self, command: &str, payload: Value, request: &str) -> Value {
        let params = json!({"connectorId": "formlogic-backups", "command": command, "payload": payload, "requestId": request});
        self.rpc("connector.request", params)["result"].clone()
    }

    fn command(&mut self, command: &str, payload: Value) -> Value {
        self.next_request += 1;
        let request = format!("ui-{}", self.next_request);
        self.request(command, payload, &request)
    }

    fn data(&mut self, command: &str, payload: Value) -> Value {
        let answer = self.command(command, payload);
        assert_eq!(answer["ok"], true, "{command}: {answer}");
        answer["data"].clone()
    }

    fn refused(&mut self, command: &str, payload: Value) -> String {
        let answer = self.command(command, payload);
        assert_eq!(answer["ok"], false, "{command}: {answer}");
        answer["error"]["message"].as_str().unwrap().to_string()
    }

    fn wait_for_job(&mut self, id: &str) -> Value {
        let until = Instant::now() + Duration::from_secs(30);
        loop {
            let job = self.data("jobs.get", json!({"id": id}));
            if job["state"] != "running" {
                return job;
            }
            assert!(Instant::now() < until, "the job did not finish: {job}");
            std::thread::sleep(Duration::from_millis(20));
        }
    }

    fn job(&mut self, command: &str, payload: Value) -> Value {
        let started = self.data(command, payload);
        let id = started["jobId"].as_str().unwrap_or_else(|| panic!("{command} started no job: {started}")).to_string();
        self.wait_for_job(&id)
    }

    fn windows(&self) -> PathBuf {
        self.folder.join("windows")
    }

    fn answer(&self, answers: &[&str]) {
        std::fs::write(self.windows().join("answers.txt"), answers.join("\n")).unwrap();
    }

    fn asked(&self) -> String {
        std::fs::read_to_string(self.windows().join("asked.txt")).unwrap_or_default()
    }

    fn data_dir(&self) -> PathBuf {
        self.folder.join("data")
    }

    /// Whatever goes to OAIY, seen together: nothing below should ever be in it.
    fn stop(mut self) -> (std::process::ExitStatus, PathBuf) {
        drop(self.stdin.take());
        (wait(&mut self.child), self.folder.clone())
    }
}

fn wait(child: &mut Child) -> std::process::ExitStatus {
    let until = Instant::now() + IN_TIME;
    loop {
        if let Some(status) = child.try_wait().unwrap() {
            return status;
        }
        assert!(Instant::now() < until, "the program did not exit");
        std::thread::sleep(Duration::from_millis(10));
    }
}

impl Drop for Plugin {
    fn drop(&mut self) {
        let _ = self.child.kill();
        let _ = std::fs::remove_dir_all(&self.folder);
    }
}

fn all_files(dir: &Path, found: &mut Vec<PathBuf>) {
    for entry in std::fs::read_dir(dir).into_iter().flatten().flatten() {
        if entry.path().is_dir() {
            all_files(&entry.path(), found);
        } else {
            found.push(entry.path());
        }
    }
}

#[test]
fn it_answers_init_and_health_and_says_no_to_what_it_does_not_know() {
    let mut plugin = Plugin::start();
    assert_eq!(plugin.rpc("plugin.health", json!({}))["result"], json!({"status": "ok"}));
    assert_eq!(plugin.rpc("plugin.nothing", json!({}))["error"]["code"], -32601);
    assert!(plugin.refused("backup.nothing", json!({})).contains("No command"));
}

#[test]
fn a_command_before_init_is_refused_and_does_not_end_it() {
    let folder = folder();
    let mut child = Command::new(env!("CARGO_BIN_EXE_formlogic-backups"))
        .env("OAIY_PLUGIN_DATA_DIR", folder.join("data"))
        .stdin(Stdio::piped())
        .stdout(Stdio::piped())
        .stderr(Stdio::null())
        .spawn()
        .unwrap();
    let mut stdin = child.stdin.take().unwrap();
    let mut stdout = BufReader::new(child.stdout.take().unwrap());
    writeln!(stdin, "{}", json!({"jsonrpc": "2.0", "id": 1, "method": "connector.request", "params": {"command": "status.get"}})).unwrap();
    writeln!(stdin, "{}", json!({"jsonrpc": "2.0", "id": 2, "method": "plugin.health"})).unwrap();
    writeln!(stdin, "not json").unwrap();
    stdin.flush().unwrap();
    let mut line = String::new();
    stdout.read_line(&mut line).unwrap();
    assert_eq!(serde_json::from_str::<Value>(&line).unwrap()["result"]["error"]["code"], "not_ready");
    line.clear();
    stdout.read_line(&mut line).unwrap();
    assert_eq!(serde_json::from_str::<Value>(&line).unwrap()["result"]["status"], "ok");
    drop(stdin);
    assert!(wait(&mut child).success());
    let _ = std::fs::remove_dir_all(folder);
}

#[test]
fn closing_stdin_ends_the_program() {
    let (status, folder) = Plugin::start().stop();
    assert!(status.success());
    let _ = std::fs::remove_dir_all(folder);
}

#[test]
fn being_told_to_shut_down_ends_the_program() {
    let mut plugin = Plugin::start();
    let line = json!({"jsonrpc": "2.0", "method": "plugin.shutdown"}).to_string();
    let stdin = plugin.stdin.as_mut().unwrap();
    writeln!(stdin, "{line}").unwrap();
    stdin.flush().unwrap();
    assert!(wait(&mut plugin.child).success());
}

#[test]
fn a_new_plugin_says_what_comes_first_and_names_nothing() {
    let mut plugin = Plugin::start();
    let status = plugin.data("status.get", json!({}));
    assert_eq!(status["state"], "needs-link");
    assert_eq!(status["linked"], false);
    assert_eq!(status["canAsk"], true);
    assert!(status["fingerprint"].is_null());
    let folder = plugin.data_dir().to_string_lossy().replace('\\', "\\\\");
    assert!(!status.to_string().contains(&folder), "no path in what the relay can read");
    assert_eq!(plugin.data("settings.get", json!({})), json!({"enabled": false, "everyHours": 24, "keep": 7}));
    assert_eq!(plugin.data("link.get", json!({})), json!({"linked": false, "pendingOffer": null}));
    assert_eq!(plugin.data("backups.list", json!({}))["total"], 0);
}

/// Helper: wait until `link.get` exposes a pending offer and return its `offerId`.
fn wait_for_pending_offer(plugin: &mut Plugin) -> Value {
    let until = Instant::now() + IN_TIME;
    loop {
        let link = plugin.data("link.get", json!({}));
        if link["pendingOffer"].is_object() {
            return link["pendingOffer"].clone();
        }
        assert!(Instant::now() < until, "no pending offer appeared: {link}");
        std::thread::sleep(Duration::from_millis(20));
    }
}

#[test]
fn the_twelve_words_are_shown_in_ui_and_purged_once_confirmed() {
    let mut plugin = Plugin::start();
    let started = plugin.data("key.setup", json!({"action": "begin"}));
    let begin_job_id = started["jobId"].as_str().unwrap().to_string();
    let begin = plugin.wait_for_job(&begin_job_id);
    assert_eq!(begin["state"], "done", "{begin}");
    assert_eq!(plugin.asked(), "", "no native popup opens for the twelve words");

    let words = begin["result"]["words"].as_str().unwrap().to_string();
    let setup_id = begin["result"]["setupId"].as_str().unwrap().to_string();
    let expected_key_id = begin["result"]["keyId"].as_str().unwrap().to_string();
    assert_eq!(words.split_whitespace().count(), 12);
    assert_eq!(expected_key_id.len(), 16);
    assert_eq!(plugin.data("status.get", json!({}))["hasKey"], false, "nothing is saved before confirmation");

    let confirmed = plugin.job("key.setup", json!({"action": "confirm", "setupId": setup_id}));
    assert_eq!(confirmed["state"], "done", "{confirmed}");
    assert_eq!(confirmed["result"]["keyId"], expected_key_id);
    assert!(plugin.refused("jobs.get", json!({"id": begin_job_id})).contains("gone"), "begin job holding the words is purged from RAM");
    assert_eq!(plugin.job("key.setup", json!({"action": "confirm", "setupId": setup_id}))["state"], "failed", "setupId cannot be replayed");

    let first = words.split_whitespace().next().unwrap();
    let mut files = Vec::new();
    all_files(&plugin.data_dir(), &mut files);
    assert!(!files.is_empty());
    for file in files {
        let text = String::from_utf8_lossy(&std::fs::read(&file).unwrap()).to_string();
        assert!(!text.contains(&words), "the words are not stored on disk: {}", file.display());
        assert!(!text.split_whitespace().any(|word| word == first && text.split_whitespace().count() > 1), "{}", file.display());
    }
    assert_eq!(plugin.data("status.get", json!({}))["hasKey"], true);
}

#[test]
fn cancelling_seed_setup_keeps_nothing_and_purges_words() {
    let mut plugin = Plugin::start();
    let started = plugin.data("key.setup", json!({"action": "begin"}));
    let begin_job_id = started["jobId"].as_str().unwrap().to_string();
    let begin = plugin.wait_for_job(&begin_job_id);
    let setup_id = begin["result"]["setupId"].as_str().unwrap().to_string();

    let cancelled = plugin.job("key.setup", json!({"action": "cancel", "setupId": setup_id}));
    assert_eq!(cancelled["state"], "done");
    assert_eq!(plugin.data("status.get", json!({}))["hasKey"], false);
    assert!(plugin.refused("jobs.get", json!({"id": begin_job_id})).contains("gone"));
    assert_eq!(plugin.job("key.setup", json!({"action": "confirm", "setupId": setup_id}))["state"], "failed");
}

#[test]
fn a_second_key_is_refused_while_one_is_here() {
    let mut plugin = Plugin::start();
    let begin = plugin.job("key.setup", json!({"action": "begin"}));
    let setup_id = begin["result"]["setupId"].as_str().unwrap().to_string();
    assert_eq!(plugin.job("key.setup", json!({"action": "confirm", "setupId": setup_id}))["state"], "done");
    let job = plugin.job("key.setup", json!({"action": "begin"}));
    assert_eq!(job["state"], "failed");
    assert!(job["message"].as_str().unwrap().contains("already"));
}

#[test]
fn a_request_sent_twice_is_one_job() {
    let mut plugin = Plugin::start();
    let first = plugin.request("key.setup", json!({"action": "begin"}), "retried");
    let second = plugin.request("key.setup", json!({"action": "begin"}), "retried");
    assert_eq!(first["data"]["jobId"], second["data"]["jobId"]);
    let id = first["data"]["jobId"].as_str().unwrap().to_string();
    assert_eq!(plugin.wait_for_job(&id)["state"], "done");
}

#[test]
fn health_is_answered_while_a_picker_waits_and_a_second_picker_is_refused() {
    let mut plugin = Plugin::start();
    let chosen = plugin.folder.join("picked");
    std::fs::create_dir_all(&chosen).unwrap();
    plugin.answer(&["slow 3000", &format!("folder {}", chosen.display())]);
    let started = plugin.data("backups.move", json!({"to": "chosen"}));
    std::thread::sleep(Duration::from_millis(120));

    let began = Instant::now();
    assert_eq!(plugin.rpc("plugin.health", json!({}))["result"]["status"], "ok");
    assert!(began.elapsed() < Duration::from_secs(1), "health must not wait for a file picker");

    let second = plugin.job("backups.move", json!({"to": "chosen"}));
    assert_eq!(second["state"], "failed");
    assert!(second["message"].as_str().unwrap().contains("already asking"), "{second}");
    assert_eq!(plugin.wait_for_job(started["jobId"].as_str().unwrap())["state"], "failed");
}

#[test]
fn the_words_are_not_taken_while_the_folder_that_checks_them_is_missing() {
    let mut plugin = Plugin::start();
    let gone = plugin.folder.join("unplugged");
    std::fs::write(plugin.folder.join("data").join("backups-folder.txt"), gone.display().to_string()).unwrap();
    let job = plugin.job("key.recover", json!({"words": WORDS}));
    assert_eq!(job["state"], "failed");
    assert!(job["message"].as_str().unwrap().contains("isn't there"), "{job}");
    assert_eq!(plugin.data("status.get", json!({}))["hasKey"], false);
    assert_eq!(plugin.asked(), "");
}

#[test]
fn the_words_make_the_known_key_without_native_popups() {
    let mut plugin = Plugin::start();
    let job = plugin.job("key.recover", json!({"words": WORDS}));
    assert_eq!(job["state"], "done", "{job}");
    let key_id = job["result"]["keyId"].as_str().unwrap().to_string();
    assert_eq!(plugin.data("status.get", json!({}))["keyId"], key_id);

    let wrong = plugin.job("key.recover", json!({"words": "abandon abandon abandon abandon abandon abandon abandon abandon abandon abandon abandon abandon"}));
    assert_eq!(wrong["state"], "failed");
    assert_eq!(plugin.data("status.get", json!({}))["keyId"], key_id);

    assert_eq!(plugin.job("key.recover", json!({"words": OTHER_WORDS}))["state"], "done", "with no backups here, any valid words are taken");
    assert_ne!(plugin.data("status.get", json!({}))["keyId"], key_id);
    assert_eq!(plugin.asked(), "", "no native confirm popups opened");
}

#[test]
fn words_that_are_not_words_open_no_window() {
    let mut plugin = Plugin::start();
    assert_eq!(plugin.job("key.recover", json!({"words": "not twelve words"}))["state"], "failed");
    assert_eq!(plugin.asked(), "");
}

#[test]
fn a_damaged_link_offers_connect_again() {
    let mut plugin = Plugin::start();
    std::fs::write(plugin.data_dir().join("link.json"), "not json").unwrap();
    assert_eq!(plugin.data("link.get", json!({})), json!({"linked": false, "pendingOffer": null}));
    assert_eq!(plugin.data("status.get", json!({}))["state"], "needs-link");
    assert_eq!(plugin.data("status.get", json!({}))["linkDamaged"], true);
}

#[test]
fn a_server_that_could_not_be_meant_opens_no_window() {
    let mut plugin = Plugin::start();
    assert!(plugin.refused("link.connect", json!({"server": "http://forms.example.com"})).contains("https"));
    assert!(plugin.refused("link.connect", json!({"server": "https://user@forms.example.com"})).contains("server address"));
    assert!(plugin.refused("link.connect", json!({})).contains("required"));
    assert_eq!(plugin.asked(), "");
}

#[test]
fn the_browser_opens_and_the_sign_in_comes_back_through_the_plugin() {
    let mut plugin = Plugin::start();
    let formlogic = fake_formlogic(&[("/api/oauth/authorize-info", 200, json!({"clientName": "FormLogic Backups"}))]);
    let started = plugin.data("link.connect", json!({"server": formlogic.base}));
    let opened = plugin.windows().join("opened.txt");
    let until = Instant::now() + IN_TIME;
    // The whole line: the file is there a moment before what is written to it.
    let url = loop {
        let url = std::fs::read_to_string(&opened).unwrap_or_default();
        if url.ends_with('\n') {
            break url;
        }
        assert!(Instant::now() < until, "the browser never opened");
        std::thread::sleep(Duration::from_millis(20));
    };
    assert!(url.starts_with(&format!("{}/oauth/authorize?", formlogic.base)), "{url}");
    assert!(url.contains("device=Test%20Computer"), "{url}");
    assert!(!started.to_string().contains("oauth/authorize"), "the address is not in an answer");
    assert_eq!(plugin.asked(), "", "no native confirm box before opening browser");

    // The browser says no: this is the answer that ends the wait.
    let field = |name: &str| url.trim().split(['?', '&']).find_map(|pair| pair.strip_prefix(&format!("{name}=")).map(str::to_string)).unwrap();
    let port: u16 = field("redirect_uri").split("%3A").nth(2).unwrap().split('%').next().unwrap().parse().unwrap();
    let mut browser = std::net::TcpStream::connect(("127.0.0.1", port)).unwrap();
    write!(browser, "GET /callback?error=access_denied&state={} HTTP/1.1\r\nHost: x\r\n\r\n", field("state")).unwrap();
    let job = plugin.wait_for_job(started["jobId"].as_str().unwrap());
    assert_eq!(job["state"], "failed");
    assert!(job["message"].as_str().unwrap().contains("refused"), "{job}");
    assert_eq!(plugin.data("link.get", json!({})), json!({"linked": false, "pendingOffer": null}));
}

/// The port a sign-in's address says the plugin listens on, and its state.
#[cfg(windows)]
fn sign_in_in(url: &str) -> (u16, String) {
    let field = |name: &str| url.trim().split(['?', '&']).find_map(|pair| pair.strip_prefix(&format!("{name}=")).map(str::to_string)).unwrap();
    let port = field("redirect_uri").split("%3A").nth(2).unwrap().split('%').next().unwrap().parse().unwrap();
    (port, field("state"))
}

/// On Windows a browser the plugin starts itself is in the job OAIY ends when it exits, so one
/// first started by Connect was closed with OAIY, every tab in it too. An OAIY that opens pages
/// itself is asked to, and the plugin opens nothing of its own.
#[cfg(windows)]
#[test]
fn on_windows_an_oaiy_that_opens_the_browser_is_asked_to_and_the_plugin_opens_none_itself() {
    let mut plugin = Plugin::start_answering(&["flow.run", "oaiy.browser.open"]);
    let formlogic = fake_formlogic(&[("/api/oauth/authorize-info", 200, json!({"clientName": "FormLogic Backups"}))]);
    let started = plugin.data("link.connect", json!({"server": formlogic.base}));
    let asked = plugin.asked_of_oaiy("oaiy.browser.open");
    let url = asked["params"]["url"].as_str().unwrap().to_string();
    assert!(url.starts_with(&format!("{}/oauth/authorize?", formlogic.base)), "{url}");
    assert!(asked["id"].is_string(), "{asked}");
    plugin.answer_as_oaiy(&asked["id"], json!({"result": {"ok": true}}));

    // The sign-in goes on as it did: the browser says no, and the wait ends. The plugin opened none.
    let (port, state) = sign_in_in(&url);
    let mut browser = std::net::TcpStream::connect(("127.0.0.1", port)).unwrap();
    write!(browser, "GET /callback?error=access_denied&state={state} HTTP/1.1\r\nHost: x\r\n\r\n").unwrap();
    let job = plugin.wait_for_job(started["jobId"].as_str().unwrap());
    assert_eq!(job["state"], "failed", "{job}");
    assert!(!plugin.windows().join("opened.txt").exists(), "the plugin opened a browser of its own");
}

/// An OAIY that will not open it (the person did not grant the plugin that, or it could not)
/// leaves the plugin to open it, as it always did.
#[cfg(windows)]
#[test]
fn on_windows_an_oaiy_that_does_not_open_the_browser_leaves_the_plugin_to_open_it_itself() {
    let mut plugin = Plugin::start_answering(&["oaiy.browser.open"]);
    let formlogic = fake_formlogic(&[("/api/oauth/authorize-info", 200, json!({"clientName": "FormLogic Backups"}))]);
    let started = plugin.data("link.connect", json!({"server": formlogic.base}));
    let asked = plugin.asked_of_oaiy("oaiy.browser.open");
    let refused = json!({"code": -32601, "message": "formlogic-backups does not declare the oaiy.browser.open capability", "data": {"code": "capability_denied"}});
    plugin.answer_as_oaiy(&asked["id"], json!({"error": refused}));
    let (port, state) = sign_in_opened(&plugin);
    let mut browser = std::net::TcpStream::connect(("127.0.0.1", port)).unwrap();
    write!(browser, "GET /callback?error=access_denied&state={state} HTTP/1.1\r\nHost: x\r\n\r\n").unwrap();
    assert_eq!(plugin.wait_for_job(started["jobId"].as_str().unwrap())["state"], "failed");
}

/// The sign-in the plugin opened a browser for, once it has: the port it listens on, and its state.
fn sign_in_opened(plugin: &Plugin) -> (u16, String) {
    let opened = plugin.windows().join("opened.txt");
    let until = Instant::now() + IN_TIME;
    let url = loop {
        let url = std::fs::read_to_string(&opened).unwrap_or_default();
        if url.contains("&state=") && url.ends_with('\n') {
            break url;
        }
        assert!(Instant::now() < until, "the browser never opened");
        std::thread::sleep(Duration::from_millis(20));
    };
    let field = |name: &str| url.trim().split(['?', '&']).find_map(|pair| pair.strip_prefix(&format!("{name}=")).map(str::to_string)).unwrap();
    let port = field("redirect_uri").split("%3A").nth(2).unwrap().split('%').next().unwrap().parse().unwrap();
    (port, field("state"))
}

/// The key FormLogic answers a sign-in with is in the plugin's memory until it is saved. With
/// nowhere to save it the tab had already said "connected", FormLogic went on holding a key for
/// a computer that had none, and the next start found no link.
#[test]
fn a_sign_in_whose_link_cannot_be_saved_connects_nothing_and_ends_it_at_formlogic() {
    let mut plugin = Plugin::start();
    let formlogic = fake_formlogic(&[
        ("/api/oauth/authorize-info", 200, json!({"clientName": "FormLogic Backups"})),
        ("/api/oauth/token", 200, json!({"formlogic_api_key": "flk_test", "api_key_id": "k1", "account_id": "u1", "account_email": "owner@example.test"})),
        ("/api/v1/data-node/self", 200, json!({"data": {"ok": true}})),
    ]);
    // A folder has the link's name, so no file can take it.
    std::fs::create_dir(plugin.data_dir().join("link.json")).unwrap();
    let started = plugin.data("link.connect", json!({"server": formlogic.base}));
    let (port, state) = sign_in_opened(&plugin);

    let mut browser = std::net::TcpStream::connect(("127.0.0.1", port)).unwrap();
    write!(browser, "GET /callback?code=the-code&state={state} HTTP/1.1\r\nHost: x\r\n\r\n").unwrap();
    let mut shown = String::new();
    browser.read_to_string(&mut shown).unwrap();
    assert!(shown.contains("Nothing was connected"), "{shown}");
    assert!(!shown.contains("is connected"), "{shown}");

    let job = plugin.wait_for_job(started["jobId"].as_str().unwrap());
    assert_eq!(job["state"], "failed", "{job}");
    let said = job["message"].as_str().unwrap();
    assert!(said.starts_with("Could not save the link: ") && said.ends_with(". Nothing was connected."), "{job}");
    assert!(formlogic.saw("POST /api/oauth/token"), "the code was swapped");
    assert!(formlogic.saw("DELETE /api/v1/data-node/self"), "the key it got is ended");
    assert!(!formlogic.saw("/api/v1/data-node/register"), "and FormLogic is not told of a computer that kept nothing");
    assert_eq!(plugin.data("link.get", json!({})), json!({"linked": false, "pendingOffer": null}));
}

/// The same for a link FormLogic offered: the key the code was swapped for is ended, not left.
#[test]
fn an_offered_link_that_cannot_be_saved_is_ended_at_formlogic() {
    let mut plugin = Plugin::start();
    let formlogic = fake_formlogic(&[
        ("/api/oauth/backup-link", 200, json!({"formlogic_api_key": "flk_test", "api_key_id": "k1", "account_id": "u1", "account_email": "owner@example.test"})),
        ("/api/v1/data-node/self", 200, json!({"data": {"ok": true}})),
    ]);
    std::fs::create_dir(plugin.data_dir().join("link.json")).unwrap();

    let started = plugin.data("link.accept", offer(&formlogic.base));
    let pending = wait_for_pending_offer(&mut plugin);
    let offer_job = plugin.job("link.offer", json!({"action": "accept", "offerId": pending["id"]}));
    let job = plugin.wait_for_job(started["jobId"].as_str().unwrap());

    assert_eq!(offer_job["state"], "failed", "{offer_job}");
    assert_eq!(job["state"], "failed", "{job}");
    let said = job["message"].as_str().unwrap();
    assert!(said.starts_with("Could not save the link: ") && said.ends_with(". Nothing was connected."), "{job}");
    assert!(formlogic.saw("DELETE /api/v1/data-node/self"), "the key it got is ended");
    assert!(!formlogic.saw("/api/v1/data-node/register"));
    assert_eq!(plugin.data("link.get", json!({})), json!({"linked": false, "pendingOffer": null}));
    assert_eq!(plugin.data("status.get", json!({}))["detail"], "That didn't connect. Start again from FormLogic", "the plugin's page says so too");
}

/// A stand-in for FormLogic: answers each path it is given, and says what it was sent.
struct FakeFormLogic {
    base: String,
    seen: Arc<Mutex<Vec<String>>>,
}

impl FakeFormLogic {
    fn saw(&self, what: &str) -> bool {
        self.seen.lock().unwrap().iter().any(|line| line.contains(what))
    }
}

fn fake_formlogic(answers: &[(&str, u16, Value)]) -> FakeFormLogic {
    let listener = std::net::TcpListener::bind(("127.0.0.1", 0)).unwrap();
    let base = format!("http://127.0.0.1:{}", listener.local_addr().unwrap().port());
    let answers: Vec<(String, u16, String)> = answers.iter().map(|(path, status, body)| (path.to_string(), *status, body.to_string())).collect();
    let seen = Arc::new(Mutex::new(Vec::new()));
    let log = seen.clone();
    std::thread::spawn(move || {
        for stream in listener.incoming().map_while(Result::ok) {
            let mut stream = stream;
            let mut bytes = Vec::new();
            let mut chunk = [0u8; 4096];
            while !bytes.windows(4).any(|end| end == b"\r\n\r\n") {
                match stream.read(&mut chunk) {
                    Ok(0) | Err(_) => break,
                    Ok(read) => bytes.extend_from_slice(&chunk[..read]),
                }
            }
            let head_end = bytes.windows(4).position(|end| end == b"\r\n\r\n").map_or(bytes.len(), |at| at + 4);
            let head = String::from_utf8_lossy(&bytes[..head_end]).to_string();
            let length = head.lines().find_map(|line| line.to_ascii_lowercase().strip_prefix("content-length: ").and_then(|n| n.trim().parse::<usize>().ok())).unwrap_or(0);
            while bytes.len() < head_end + length {
                match stream.read(&mut chunk) {
                    Ok(0) | Err(_) => break,
                    Ok(read) => bytes.extend_from_slice(&chunk[..read]),
                }
            }
            let request = head.lines().next().unwrap_or_default().to_string();
            log.lock().unwrap().push(format!("{request} {}", String::from_utf8_lossy(&bytes[head_end..])));
            let path = request.split(' ').nth(1).unwrap_or_default();
            let (status, body) = answers.iter().find(|(known, _, _)| path.starts_with(known.as_str())).map_or((404, "{}".to_string()), |(_, status, body)| (*status, body.clone()));
            let _ = write!(stream, "HTTP/1.1 {status} X\r\nContent-Type: application/json\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{body}", body.len());
        }
    });
    FakeFormLogic { base, seen }
}

fn formlogic_that_takes_a_code() -> FakeFormLogic {
    fake_formlogic(&[
        ("/api/oauth/backup-link", 200, json!({"formlogic_api_key": "flk_test", "api_key_id": "k1", "account_id": "u1", "account_email": "owner@example.test"})),
        ("/api/v1/data-node/register", 200, json!({"data": {"node": {"status": "pending", "approved": false}}})),
    ])
}

const A_CODE: &str = "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef";
const OWNER: &str = "owner@example.test";

fn offer(server: &str) -> Value {
    json!({"server": server, "code": A_CODE, "account": OWNER})
}

#[test]
fn a_code_through_the_link_becomes_the_plugins_own_key_once_the_person_agrees() {
    let mut plugin = Plugin::start();
    let formlogic = formlogic_that_takes_a_code();

    let started = plugin.data("link.accept", offer(&formlogic.base));
    let pending = wait_for_pending_offer(&mut plugin);
    assert_eq!(pending["server"], formlogic.base);
    assert_eq!(pending["accountEmail"], OWNER);
    assert!(pending.get("code").is_none(), "code is never returned to the UI");
    let st = plugin.data("status.get", json!({}));
    assert_eq!(st["pendingOffer"], true);
    assert!(!st.to_string().contains(OWNER), "no PII in unjournalled status.get");

    let accepted = plugin.job("link.offer", json!({"action": "accept", "offerId": pending["id"]}));
    assert_eq!(accepted["state"], "done", "{accepted}");
    let job = plugin.wait_for_job(started["jobId"].as_str().unwrap());
    assert_eq!(job["state"], "done", "{job}");
    assert_eq!(plugin.asked(), "", "no native confirm popup opened");
    assert!(formlogic.saw(&format!("code={A_CODE}")));
    assert!(formlogic.saw("/api/v1/data-node/register"), "and it tells FormLogic who it is");
    let link = plugin.data("link.get", json!({}));
    assert_eq!(link["linked"], true);
    assert_eq!(link["server"], formlogic.base);
    assert_eq!(link["accountEmail"], "owner@example.test");
    assert!(link["scope"].as_str().is_some_and(|s| s.len() == 16));
    assert!(link["pendingOffer"].is_null());
    assert_eq!(plugin.data("status.get", json!({}))["nodeStatus"], "pending");
}

#[test]
fn what_the_relay_is_told_is_a_job_and_nothing_else() {
    let mut plugin = Plugin::start();
    let formlogic = formlogic_that_takes_a_code();
    let answer = plugin.data("link.accept", offer(&formlogic.base));
    assert_eq!(answer.as_object().unwrap().keys().collect::<Vec<_>>(), ["jobId"]);
}

#[test]
fn saying_no_to_the_offer_spends_nothing() {
    let mut plugin = Plugin::start();
    let formlogic = formlogic_that_takes_a_code();

    let started = plugin.data("link.accept", offer(&formlogic.base));
    let pending = wait_for_pending_offer(&mut plugin);
    assert_eq!(plugin.job("link.offer", json!({"action": "decline", "offerId": pending["id"]}))["state"], "done");
    assert_eq!(plugin.wait_for_job(started["jobId"].as_str().unwrap())["message"], "Nothing was changed.");

    assert!(!formlogic.saw("backup-link"));
    assert_eq!(plugin.data("link.get", json!({})), json!({"linked": false, "pendingOffer": null}));
}

#[test]
fn an_offer_to_a_computer_already_connected_is_refused_where_formlogic_can_hear() {
    let mut plugin = Plugin::start();
    linked(&plugin);
    assert!(plugin.refused("link.accept", offer("https://forms.example.com")).contains("connected already"));
    assert_eq!(plugin.asked(), "");
}

#[test]
fn an_offer_that_could_not_be_meant_opens_no_window() {
    let mut plugin = Plugin::start();
    assert!(plugin.refused("link.accept", offer("http://forms.example.com")).contains("https"));
    let server = "https://forms.example.com";
    assert!(plugin.refused("link.accept", json!({"server": server, "code": "not a code", "account": OWNER})).contains("can't be right"));
    assert!(plugin.refused("link.accept", json!({"server": server, "code": "a".repeat(129), "account": OWNER})).contains("can't be right"));
    assert!(plugin.refused("link.accept", json!({"server": server, "account": OWNER})).contains("required"));
    assert!(plugin.refused("link.accept", json!({"server": server, "code": A_CODE})).contains("required"));
    for account in ["", "two\nlines@example.test", "bell\u{7}@example.test", "a b@example.test", "owner\u{202e}@example.test", "\u{200b}owner@example.test"] {
        assert!(plugin.refused("link.accept", json!({"server": server, "code": A_CODE, "account": account})).contains("can't be right") || account.is_empty(), "{account}");
    }
    assert!(plugin.refused("link.accept", json!({"server": server, "code": A_CODE, "account": "a".repeat(255)})).contains("can't be right"));
    assert_eq!(plugin.asked(), "");
}

#[test]
fn an_offer_does_not_cut_in_on_a_sign_in() {
    let mut plugin = Plugin::start();
    let formlogic = fake_formlogic(&[("/api/oauth/authorize-info", 200, json!({"clientName": "FormLogic Backups"}))]);
    plugin.data("link.connect", json!({"server": formlogic.base}));
    let opened = plugin.windows().join("opened.txt");
    let until = Instant::now() + IN_TIME;
    while !opened.exists() {
        assert!(Instant::now() < until, "the browser never opened");
        std::thread::sleep(Duration::from_millis(20));
    }

    assert!(plugin.refused("link.accept", offer(&formlogic.base)).contains("already waiting"));
    assert!(plugin.data("link.get", json!({}))["pendingOffer"].is_null());
}

#[test]
fn a_second_offer_while_one_is_waiting_is_refused_where_formlogic_can_hear() {
    let mut plugin = Plugin::start();
    let formlogic = formlogic_that_takes_a_code();
    plugin.data("link.accept", offer(&formlogic.base));
    let _pending = wait_for_pending_offer(&mut plugin);

    assert!(plugin.refused("link.accept", offer(&formlogic.base)).contains("already waiting"));
}

#[test]
fn a_code_from_another_account_is_given_back_whatever_the_offer_said() {
    let mut plugin = Plugin::start();
    let formlogic = fake_formlogic(&[
        ("/api/oauth/backup-link", 200, json!({"formlogic_api_key": "flk_test", "api_key_id": "k1", "account_id": "u2", "account_email": "someone-else@example.test"})),
        ("/api/v1/data-node/self", 200, json!({})),
    ]);

    let started = plugin.data("link.accept", offer(&formlogic.base));
    let pending = wait_for_pending_offer(&mut plugin);
    let accepted = plugin.job("link.offer", json!({"action": "accept", "offerId": pending["id"]}));
    let job = plugin.wait_for_job(started["jobId"].as_str().unwrap());

    assert!(accepted["message"].as_str().unwrap().contains("different account"), "{accepted}");
    assert!(job["message"].as_str().unwrap().contains("different account"), "{job}");
    assert!(formlogic.saw("DELETE /api/v1/data-node/self"), "the key it got is ended");
    assert_eq!(plugin.data("link.get", json!({})), json!({"linked": false, "pendingOffer": null}));
    assert!(!plugin.data_dir().join("link.json").exists());
    assert_eq!(plugin.data("status.get", json!({}))["detail"], "That didn't connect. Start again from FormLogic");
}

#[test]
fn the_account_may_differ_only_in_how_it_is_written() {
    let mut plugin = Plugin::start();
    let formlogic = formlogic_that_takes_a_code();
    let started = plugin.data("link.accept", json!({"server": formlogic.base, "code": A_CODE, "account": "Owner@Example.test"}));
    let pending = wait_for_pending_offer(&mut plugin);
    assert_eq!(plugin.job("link.offer", json!({"action": "accept", "offerId": pending["id"]}))["state"], "done");
    let job = plugin.wait_for_job(started["jobId"].as_str().unwrap());
    assert_eq!(job["state"], "done", "{job}");
}

#[test]
fn offers_are_rate_limited() {
    let mut plugin = Plugin::start();
    let formlogic = formlogic_that_takes_a_code();
    let started = plugin.data("link.accept", offer(&formlogic.base));
    let pending = wait_for_pending_offer(&mut plugin);
    assert_eq!(plugin.job("link.offer", json!({"action": "decline", "offerId": pending["id"]}))["state"], "done");
    assert_eq!(plugin.wait_for_job(started["jobId"].as_str().unwrap())["message"], "Nothing was changed.");

    assert!(plugin.refused("link.accept", offer(&formlogic.base)).contains("too soon"));
}

#[test]
fn a_code_formlogic_refuses_says_so_in_its_words() {
    let mut plugin = Plugin::start();
    let formlogic = fake_formlogic(&[("/api/oauth/backup-link", 400, json!({"message": "That code is not valid. Start again from FormLogic."}))]);
    let started = plugin.data("link.accept", offer(&formlogic.base));
    let pending = wait_for_pending_offer(&mut plugin);
    let _ = plugin.job("link.offer", json!({"action": "accept", "offerId": pending["id"]}));
    let job = plugin.wait_for_job(started["jobId"].as_str().unwrap());
    assert_eq!(job["message"], "That code is not valid. Start again from FormLogic.");
    assert_eq!(plugin.data("link.get", json!({})), json!({"linked": false, "pendingOffer": null}));
    assert_eq!(plugin.data("status.get", json!({}))["detail"], "That didn't connect. Start again from FormLogic", "the plugin's page says so too");
}

#[test]
fn an_answer_without_a_key_links_nothing() {
    let mut plugin = Plugin::start();
    let formlogic = fake_formlogic(&[("/api/oauth/backup-link", 200, json!({"api_key_id": "k1", "account_id": "u1"}))]);
    let started = plugin.data("link.accept", offer(&formlogic.base));
    let pending = wait_for_pending_offer(&mut plugin);
    let _ = plugin.job("link.offer", json!({"action": "accept", "offerId": pending["id"]}));
    let job = plugin.wait_for_job(started["jobId"].as_str().unwrap());
    assert_eq!(job["message"], "FormLogic did not finish connecting. Try again.", "{job}");
    assert_eq!(plugin.data("link.get", json!({})), json!({"linked": false, "pendingOffer": null}));
}

#[test]
fn a_server_too_old_for_the_plugin_says_so_before_any_browser_opens() {
    let mut plugin = Plugin::start();
    let formlogic = fake_formlogic(&[("/api/oauth/authorize-info", 400, json!({"error": "invalid_client"}))]);
    let job = plugin.job("link.connect", json!({"server": formlogic.base}));
    assert!(job["message"].as_str().unwrap().contains("needs updating"), "{job}");
    assert!(!plugin.windows().join("opened.txt").exists());
}

#[test]
fn a_server_that_is_not_formlogic_says_so_before_any_browser_opens() {
    let mut plugin = Plugin::start();
    let formlogic = fake_formlogic(&[]);
    let job = plugin.job("link.connect", json!({"server": formlogic.base}));
    assert!(job["message"].as_str().unwrap().contains("Check the address"), "{job}");
    assert!(!plugin.windows().join("opened.txt").exists());
}

#[test]
fn a_backup_this_computer_does_not_have_opens_no_window() {
    let mut plugin = Plugin::start();
    for command in ["backup.save", "backup.restore", "backup.delete"] {
        assert!(plugin.refused(command, json!({"id": "../../link"})).contains("not on this computer"), "{command}");
    }
    assert_eq!(plugin.asked(), "");
}

#[test]
fn forgetting_needs_a_link_and_running_needs_one_too() {
    let mut plugin = Plugin::start();
    assert_eq!(plugin.job("link.forget", json!({}))["state"], "failed");
    let run = plugin.job("backup.run", json!({}));
    assert_eq!(run["state"], "done", "a run that can't start says why, and is kept as the last run");
    assert!(run["result"]["stopped"].as_str().unwrap().contains("Connect"), "{run}");
    let status = plugin.data("status.get", json!({}));
    assert!(status["lastRun"]["stopped"].as_str().unwrap().contains("Connect"));
}

#[test]
fn schedule_settings_save_and_clamp_without_native_popups() {
    let mut plugin = Plugin::start();
    assert_eq!(plugin.job("settings.set", json!({"enabled": true, "everyHours": 12, "keep": 10}))["state"], "done");
    assert_eq!(plugin.data("settings.get", json!({})), json!({"enabled": true, "everyHours": 12, "keep": 10}));

    assert_eq!(plugin.job("settings.set", json!({"enabled": false, "everyHours": 9999, "keep": 0}))["state"], "done");
    assert_eq!(plugin.data("settings.get", json!({})), json!({"enabled": false, "everyHours": 720, "keep": 1}));
    assert_eq!(plugin.asked(), "", "no native confirm popups opened");
}

#[test]
fn a_list_of_backups_comes_in_pages() {
    let mut plugin = Plugin::start();
    let data = plugin.data_dir();
    let scope = data.join("backups").join("0123456789abcdef").join("app-a1-00000000");
    std::fs::create_dir_all(&scope).unwrap();
    for n in 0..3 {
        std::fs::write(scope.join(format!("2026103{n}T000000000Z.flbk")), b"sealed").unwrap();
    }
    let page = plugin.data("backups.list", json!({"offset": 1, "limit": 1}));
    assert_eq!(page["total"], 3);
    assert_eq!(page["backups"].as_array().unwrap().len(), 1);
    assert!(page["backups"][0]["id"].as_str().unwrap().ends_with("20261031T000000000Z"));
    assert!(!page.to_string().contains(".flbk"), "no path in the answer");
}

#[test]
fn deleting_removes_backup_and_sidecar_without_native_popup() {
    let mut plugin = Plugin::start();
    let id = "0123456789abcdef/app-a1-00000000/20261031T000000000Z";
    let folder = plugin.data_dir().join("backups").join("0123456789abcdef").join("app-a1-00000000");
    std::fs::create_dir_all(&folder).unwrap();
    std::fs::write(folder.join("20261031T000000000Z.flbk"), b"sealed").unwrap();
    std::fs::write(folder.join("20261031T000000000Z.json"), json!({"name": "Bookings", "sourceId": "a1"}).to_string()).unwrap();

    assert_eq!(plugin.job("backup.delete", json!({"id": id}))["state"], "done");
    assert_eq!(plugin.data("backups.list", json!({}))["total"], 0);
    assert!(!folder.join("20261031T000000000Z.json").exists());
    assert_eq!(plugin.asked(), "", "no native confirm popup opened");
}

#[test]
fn a_plain_copy_goes_where_the_window_says() {
    let mut plugin = Plugin::start();
    assert_eq!(plugin.job("key.recover", json!({"words": WORDS}))["state"], "done");

    // Not sealed to this key, so nothing is written where the person chose.
    let id = "0123456789abcdef/app-a1-00000000/20261031T000000000Z";
    let folder = plugin.data_dir().join("backups").join("0123456789abcdef").join("app-a1-00000000");
    std::fs::create_dir_all(&folder).unwrap();
    std::fs::write(folder.join("20261031T000000000Z.flbk"), b"not a backup").unwrap();
    let chosen = plugin.folder.join("chosen.zip");

    plugin.answer(&[&format!("save {}", chosen.display())]);
    assert_eq!(plugin.job("backup.save", json!({"id": id}))["state"], "failed");
    assert!(!chosen.exists());
    assert!(plugin.asked().contains("Anyone who gets this file can read everything in it"), "{}", plugin.asked());

    plugin.answer(&["cancel"]);
    assert_eq!(plugin.job("backup.save", json!({"id": id}))["message"], "Nothing was changed.");
}

/// A link as the sign-in leaves one, to a server nothing is listening on.
fn linked(plugin: &Plugin) {
    let link = json!({
        "baseUrl": "http://127.0.0.1:9", "credential": "flk_test", "accountId": "u1", "accountEmail": "owner@example.test",
        "apiKeyId": "k1", "linkedAt": "2026-10-31T00:00:00Z",
    });
    std::fs::write(plugin.data_dir().join("link.json"), link.to_string()).unwrap();
}

#[test]
fn forgetting_still_forgets_when_the_server_is_gone() {
    let mut plugin = Plugin::start();
    linked(&plugin);

    let job = plugin.job("link.forget", json!({}));
    assert_eq!(job["result"]["endedAtServer"], false, "the page then says where to finish the job: {job}");
    assert_eq!(plugin.data("link.get", json!({})), json!({"linked": false, "pendingOffer": null}));
    assert!(!plugin.data_dir().join("link.json").exists());
    assert_eq!(plugin.asked(), "", "no native confirm popup opened");
}

#[test]
fn a_second_link_is_refused_until_the_first_is_forgotten() {
    let mut plugin = Plugin::start();
    linked(&plugin);
    let job = plugin.job("link.connect", json!({"server": "https://forms.example.com"}));
    assert_eq!(job["state"], "failed");
    assert!(job["message"].as_str().unwrap().contains("linked already"), "{job}");
    assert_eq!(plugin.asked(), "");
}

#[test]
fn restoring_another_accounts_backup_requires_explicit_opt_in() {
    let mut plugin = Plugin::start();
    linked(&plugin);
    assert_eq!(plugin.job("key.recover", json!({"words": WORDS}))["state"], "done");
    let id = "0123456789abcdef/app-a1-00000000/20261031T000000000Z";
    let folder = plugin.data_dir().join("backups").join("0123456789abcdef").join("app-a1-00000000");
    std::fs::create_dir_all(&folder).unwrap();
    std::fs::write(folder.join("20261031T000000000Z.flbk"), b"sealed").unwrap();
    std::fs::write(folder.join("20261031T000000000Z.json"), json!({"name": "Bookings", "sourceId": "a1", "server": "https://other.example", "accountEmail": "else@example.test"}).to_string()).unwrap();

    let blocked = plugin.job("backup.restore", json!({"id": id}));
    assert_eq!(blocked["state"], "failed");
    assert!(blocked["message"].as_str().unwrap().contains("another account"), "{blocked}");

    // With allowOtherAccount: true, it proceeds to opening the sealed file (which fails here since bytes are dummy).
    let opted = plugin.job("backup.restore", json!({"id": id, "allowOtherAccount": true}));
    assert_eq!(opted["state"], "failed");
    assert!(!opted["message"].as_str().unwrap().contains("another account"), "{opted}");
    assert_eq!(plugin.asked(), "", "no native confirm popups opened");
}

fn a_backup_in(folder: &Path) -> String {
    let source = folder.join("0123456789abcdef").join("app-a1");
    std::fs::create_dir_all(&source).unwrap();
    std::fs::write(source.join("20261031T000000000Z.flbk"), b"sealed").unwrap();
    std::fs::write(source.join("20261031T000000000Z.json"), json!({"name": "Bookings", "sourceId": "a1"}).to_string()).unwrap();
    "0123456789abcdef/app-a1/20261031T000000000Z".to_string()
}

#[test]
fn backups_move_to_a_folder_only_the_person_can_name() {
    let mut plugin = Plugin::start();
    let id = a_backup_in(&plugin.data_dir().join("backups"));
    let chosen = plugin.folder.join("my backups");
    std::fs::create_dir_all(&chosen).unwrap();

    assert!(plugin.refused("backups.move", json!({"to": chosen.to_string_lossy()})).contains("chosen or plugin"), "a caller can't name one");

    plugin.answer(&["cancel"]);
    assert_eq!(plugin.job("backups.move", json!({"to": "chosen"}))["message"], "Nothing was changed.");
    assert!(plugin.asked().contains("FOLDER"), "{}", plugin.asked());
    assert!(plugin.data("backups.list", json!({}))["folder"].is_null());

    plugin.answer(&[&format!("folder {}", chosen.display())]);
    let job = plugin.job("backups.move", json!({"to": "chosen"}));
    assert_eq!(job["result"]["moved"], 2, "{job}");

    let list = plugin.data("backups.list", json!({}));
    assert_eq!(list["backups"][0]["id"], id.as_str(), "the same id, so the page needn't know");
    assert_eq!(list["folder"], chosen.to_string_lossy().as_ref());
    assert!(chosen.join("FormLogic Backups").join(&id).with_extension("flbk").is_file());
    assert!(!plugin.data_dir().join("backups").join(&id).with_extension("flbk").exists());
    assert!(!plugin.data("status.get", json!({})).to_string().contains("my backups"), "no path in what the relay can read");
}

#[test]
fn moving_back_to_plugin_folder_works_without_native_popup() {
    let mut plugin = Plugin::start();
    let id = a_backup_in(&plugin.data_dir().join("backups"));
    let chosen = plugin.folder.join("mine");
    std::fs::create_dir_all(&chosen).unwrap();
    plugin.answer(&[&format!("folder {}", chosen.display())]);
    assert_eq!(plugin.job("backups.move", json!({"to": "chosen"}))["state"], "done");

    assert_eq!(plugin.job("backups.move", json!({"to": "plugin"}))["state"], "done");
    assert!(plugin.data_dir().join("backups").join(&id).with_extension("flbk").is_file());
    assert!(plugin.data("backups.list", json!({}))["folder"].is_null());
}

#[test]
fn a_folder_inside_the_plugins_own_is_refused_and_a_gone_drive_stops_a_run() {
    let mut plugin = Plugin::start();
    let inside = plugin.data_dir().join("inside");
    std::fs::create_dir_all(&inside).unwrap();
    plugin.answer(&[&format!("folder {}", inside.display())]);
    assert!(plugin.job("backups.move", json!({"to": "chosen"}))["message"].as_str().unwrap().contains("uninstalled"));

    let chosen = plugin.folder.join("usb drive");
    std::fs::create_dir_all(&chosen).unwrap();
    plugin.answer(&[&format!("folder {}", chosen.display())]);
    assert_eq!(plugin.job("backups.move", json!({"to": "chosen"}))["state"], "done");
    linked(&plugin);
    assert_eq!(plugin.job("key.recover", json!({"words": WORDS}))["state"], "done");
    std::fs::remove_dir_all(&chosen).unwrap();

    let status = plugin.data("status.get", json!({}));
    assert_eq!(status["folderMissing"], true);
    assert_eq!(status["state"], "folder-missing");
    let run = plugin.job("backup.run", json!({}));
    assert!(run["result"]["stopped"].as_str().unwrap().contains("isn't there"), "it stops before asking FormLogic for anything: {run}");
}

#[test]
fn backup_verify_checks_sealed_integrity_without_writing_plaintext() {
    let mut plugin = Plugin::start();
    assert_eq!(plugin.job("key.recover", json!({"words": WORDS}))["state"], "done");

    let id = "0123456789abcdef/app-a1/20261031T000000000Z";
    let folder = plugin.data_dir().join("backups").join("0123456789abcdef").join("app-a1");
    std::fs::create_dir_all(&folder).unwrap();
    // Write a corrupt payload — verify must reject cleanly with no dialog opened.
    std::fs::write(folder.join("20261031T000000000Z.flbk"), b"not a valid FLBK1 file").unwrap();

    let bad = plugin.job("backup.verify", json!({"id": id}));
    assert_eq!(bad["state"], "failed");
    assert!(bad["message"].as_str().unwrap().contains("not a sealed backup"), "{bad}");
    assert_eq!(plugin.asked(), "", "verify opens no native window");

    // Listing reports aggregate totalBytes too.
    let listed = plugin.data("backups.list", json!({}));
    assert_eq!(listed["total"], 1);
    assert_eq!(listed["totalBytes"], 22);
}

#[test]
fn restore_without_a_key_fails_before_opening_a_dialog() {
    let mut plugin = Plugin::start();
    linked(&plugin);
    let id = a_backup_in(&plugin.data_dir().join("backups"));

    let job = plugin.job("backup.restore", json!({"id": id}));
    assert_eq!(job["state"], "failed");
    assert!(job["message"].as_str().unwrap().contains("twelve words"), "{job}");
    assert_eq!(plugin.asked(), "", "no dialog opened when key is missing");
}
