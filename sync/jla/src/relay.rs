//! Doing one job: send the site's request to the program that answers it (the
//! app's Ollama, or on an M1 or M2 Mac its Splash) and pass its streamed answer
//! back. Ollama gets the request unchanged; `splash` says what Splash gets.
//!
//! The answer goes back in parts (`Parts`), its first words at once and then at most
//! every half second (sooner once 4 KB is waiting), through `ai_host_stream`. Each of those answers says
//! whether the job is still wanted; when it is not (the person stopped, the
//! site gave up), reading stops and the request to Ollama is dropped, which
//! frees the model. While there is no first word yet (Splash starting, the model
//! loading, a long prompt being read), the app asks every two
//! seconds, so a stop is heard then too, and the site knows the computer is
//! still there; the request itself is dropped as soon as the first words
//! arrive. If none come for `FIRST_WORD_LIMIT`, the job ends as
//! failed: a hung model is bounded from this side as well as the site's.
//!
//! **The first word** is the first piece of text, of thinking or of a tool call.
//! What comes before it is kept back, and Splash's comment lines (one every two
//! seconds while it has nothing to say) are never passed on, so the site's own
//! limits see a silent model as silent. Until the first word a failure of Splash
//! is handed to Ollama.
//!
//! **The end** is reported through `ai_host_finish`, with the reason when it
//! failed. An answer is whole only when its last line, `data: [DONE]`, came: a
//! program that dies closes the connection just as one that is finished does.
//! An error the program reports inside its stream is a failure too.

//!
//! **A program's own request.** Somebody's program on another computer asked the
//! site, which hands the request over as it was written, with the form it has
//! and the model it is for. `others` answers it as one that came here itself, and what
//! that program would have got goes back whole: status, content type and every
//! byte of the answer (`AtSite`).

use crate::ollama::truncate;
use crate::others::{self, Asker, Question, Refusal, PATHS};
use crate::search::{Search, Searcher};
use crate::site::{Site, SiteError};
use crate::splash::{Runners, Turn};
use serde_json::{json, Value};
use std::io::{BufRead, BufReader, Read};
use std::sync::atomic::Ordering;
use std::sync::mpsc::{self, RecvTimeoutError, Sender};
use std::sync::Arc;
use std::time::{Duration, Instant};

pub const FLUSH_EVERY: Duration = Duration::from_millis(500);
pub const FLUSH_BYTES: usize = 4096;
pub const ASK_WHEN_QUIET: Duration = Duration::from_secs(2);
/// The longest wait for Ollama's first words: the default of the site's
/// `joinery_ai_local_timeout_seconds`.
pub const FIRST_WORD_LIMIT: Duration = Duration::from_secs(300);
/// How long a site may be out of reach before its answer is given up: the
/// other sites wait meanwhile.
const LOST_AFTER: Duration = Duration::from_secs(60);
/// The most one part holds; the site takes four times that.
const PART_BYTES: usize = 64 * 1024;

#[derive(Debug, PartialEq)]
pub enum Outcome {
    Done,
    Failed(String),
    /// The site no longer wanted it.
    Stopped,
    /// The credential was refused mid-job.
    Unpaired,
}

enum Piece {
    Line(String),
    End,
    Broke(String),
    /// The request was refused before any answer.
    Refused(String),
}

/// The reason, when a line of the stream says the answer failed.
fn failure_in(line: &str) -> Option<String> {
    let told: Value = serde_json::from_str(line.strip_prefix("data:")?.trim()).ok()?;
    let error = told.get("error").filter(|e| !e.is_null())?;
    Some(error["message"].as_str().or(error.as_str()).unwrap_or("no reason given").to_string())
}

/// Is this line the first word, or a later one: text, thinking or a tool call?
fn is_word(line: &str) -> bool {
    let told: Value = line.strip_prefix("data:").and_then(|l| serde_json::from_str(l.trim()).ok()).unwrap_or(Value::Null);
    told["choices"].as_array().into_iter().flatten().any(|c| {
        let said = |name: &str| c["delta"][name].as_str().is_some_and(|s| !s.is_empty());
        said("content") || said("reasoning") || said("reasoning_content") || c["delta"]["tool_calls"].as_array().is_some_and(|t| !t.is_empty())
    })
}

/// How reading one answer ended.
enum Ended {
    Whole,
    /// Nothing more is wanted.
    Over,
    Broke { why: String, spoke: bool },
}

/// Send the request, and pass on the answer. Until its first word, Ollama is
/// asked in the place of a Splash that fails.
fn answer(runners: &Runners, request: &Value, turn: &Turn, tx: &Sender<Piece>) {
    let mut stream = runners.chat_stream(request, turn);
    let last = loop {
        let ended = match stream {
            Ok(reader) => pass_on(reader, turn, tx),
            Err(e) => break Piece::Refused(e.0),
        };
        match ended {
            Ended::Over => return, // dropping the reader closed the request
            Ended::Whole => {
                runners.went_well(turn);
                break Piece::End;
            }
            Ended::Broke { .. } if turn.over.load(Ordering::Relaxed) => return,
            // Splash is stopped before the job is told: the next job must not
            // be given to one that is about to end.
            Ended::Broke { why, spoke } => {
                if runners.broke(turn, &why) && !spoke {
                    stream = runners.ask_ollama(request, turn);
                    continue;
                }
                break Piece::Broke(why);
            }
        }
    };
    let _ = tx.send(last);
}

fn pass_on(reader: impl Read, turn: &Turn, tx: &Sender<Piece>) -> Ended {
    let mut lines = BufReader::new(reader);
    let mut line = String::new();
    // What came before the first word.
    let mut held = String::new();
    let mut spoke = false;
    let mut after_comment = false;
    loop {
        if turn.over.load(Ordering::Relaxed) {
            return Ended::Over;
        }
        line.clear();
        match lines.read_line(&mut line) {
            Ok(0) => return Ended::Broke { why: "it ended in the middle".into(), spoke },
            Ok(_) => {}
            Err(e) => return Ended::Broke { why: e.to_string(), spoke },
        }
        let comment = line.starts_with(':');
        let its_blank_line = after_comment && line.trim().is_empty();
        after_comment = comment;
        if comment || its_blank_line {
            continue;
        }
        if let Some(why) = failure_in(&line) {
            return Ended::Broke { why, spoke };
        }
        let done = line.strip_prefix("data:").is_some_and(|l| l.trim() == "[DONE]");
        held.push_str(&line);
        spoke = spoke || is_word(&line);
        if done {
            held.push('\n');
        }
        if (spoke || done) && tx.send(Piece::Line(std::mem::take(&mut held))).is_err() {
            return Ended::Over;
        }
        if done {
            return Ended::Whole;
        }
    }
}

/// An answer on its way to the site. A part whose reply was lost goes again as
/// it was, and says where in the answer it begins: the site takes it once.
struct Parts<'a> {
    site: &'a Site,
    id: i64,
    /// What came and is in no part yet.
    waiting: Vec<u8>,
    /// The part the site has not said it has.
    part: String,
    /// Where it begins, in characters.
    at: usize,
    /// How the answer to a program begins, until the site has it.
    head: Option<(u16, String)>,
    tried: Instant,
    heard: Instant,
}

impl<'a> Parts<'a> {
    fn new(site: &'a Site, id: i64) -> Parts<'a> {
        Parts { site, id, waiting: Vec::new(), part: String::new(), at: 0, head: None, tried: Instant::now(), heard: Instant::now() }
    }

    fn all_there(&self) -> bool {
        self.waiting.is_empty() && self.part.is_empty()
    }

    /// How many bytes of `waiting` go into the next part: whole characters, and
    /// at the end of the answer whatever there is.
    fn ready(&self, ended: bool) -> usize {
        let end = self.waiting.len().min(PART_BYTES);
        match std::str::from_utf8(&self.waiting[..end]) {
            Ok(_) => end,
            // The rest of its last character is still to come.
            Err(e) if e.error_len().is_none() && (end < self.waiting.len() || !ended) => e.valid_up_to(),
            Err(e) => e.valid_up_to() + e.error_len().unwrap_or(end - e.valid_up_to()),
        }
    }

    /// Send what is due, or ask whether to go on when nothing came for a while.
    /// The outcome when the answer is not wanted any more, or cannot get there.
    fn send(&mut self, ended: bool) -> Option<Outcome> {
        loop {
            let again = !self.part.is_empty();
            let ready = self.ready(ended);
            let since = self.tried.elapsed();
            let due = match ready {
                _ if again => since >= FLUSH_EVERY,
                0 => !ended && since >= ASK_WHEN_QUIET,
                n => ended || self.at == 0 || n >= FLUSH_BYTES || since >= FLUSH_EVERY,
            };
            if !due {
                return None;
            }
            if !again {
                self.part = String::from_utf8_lossy(&self.waiting[..ready]).into_owned();
                self.waiting.drain(..ready);
            }
            self.tried = Instant::now();
            let mut body = json!({"job_id": self.id, "lines": self.part, "at": self.at});
            if let Some((code, kind)) = self.head.as_ref().filter(|_| !self.part.is_empty()) {
                body["code"] = json!(code);
                body["type"] = json!(kind);
            }
            match self.site.action("ai_host_stream", &body) {
                Ok(v) if v["status"].as_str() == Some("running") => {
                    self.heard = Instant::now();
                    if !self.part.is_empty() {
                        self.at += self.part.chars().count();
                        self.part.clear();
                        self.head = None;
                    }
                }
                Ok(_) => return Some(Outcome::Stopped),
                Err(SiteError::Unpaired(_)) => return Some(Outcome::Unpaired),
                // 502 and 503 come from the web server while the site itself is
                // away for a moment, as in an update: no more an answer than none.
                Err(e @ (SiteError::Network(_) | SiteError::Refused(502 | 503, _))) => {
                    if self.heard.elapsed() < LOST_AFTER {
                        return None;
                    }
                    return Some(Outcome::Failed(e.to_string()));
                }
                Err(SiteError::Refused(_, _)) => return Some(Outcome::Stopped),
            }
        }
    }

    /// Send all there is left.
    fn send_all(&mut self) -> Option<Outcome> {
        while !self.all_there() {
            if let Some(over) = self.send(true) {
                return Some(over);
            }
            if !self.all_there() {
                std::thread::sleep(FLUSH_EVERY);
            }
        }
        None
    }
}

/// A program that asked through a site.
struct AtSite<'a> {
    parts: Parts<'a>,
    outcome: &'a mut Outcome,
}

impl Asker for AtSite<'_> {
    fn over(&mut self) -> bool {
        match self.parts.send(false) {
            Some(why) => {
                *self.outcome = why;
                true
            }
            None => false,
        }
    }

    fn head(&mut self, code: u16, kind: &str) -> std::io::Result<()> {
        self.parts.head = Some((code, kind.to_string()));
        Ok(())
    }

    fn piece(&mut self, data: &[u8]) -> std::io::Result<()> {
        self.parts.waiting.extend_from_slice(data);
        Ok(())
    }

    fn end(mut self, whole: bool) {
        *self.outcome = match self.parts.send_all() {
            Some(over) => over,
            None => finish(self.parts.site, self.parts.id, whole, "the model's answer broke off"),
        };
    }

    fn refuse(self, _code: u16, why: &str) {
        *self.outcome = finish(self.parts.site, self.parts.id, false, why);
    }
}

/// Answer what a program asked through this site. `models` and `window` are
/// what `others` goes by for one that asks here. `searches` when this site makes
/// web searches: no other one does for it, and no key of the person at this computer.
pub fn run_program_job(site: &Site, runners: &Runners, job: &Value, models: &[String], window: Option<u64>, searches: bool) -> Outcome {
    let id = job["id"].as_i64().unwrap_or(0);
    let Some(path) = PATHS.into_iter().find(|p| job["path"].as_str() == Some(*p)) else {
        return finish(site, id, false, "this computer does not know that way to ask. Install the new Joinery Local AI on it");
    };
    let body = job["body"].as_str().unwrap_or_default().to_string();
    let mut outcome = Outcome::Stopped;
    let search = Search::new(if searches { vec![Searcher::Site(site.clone())] } else { Vec::new() }, window);
    match Question::read(path, body, job["model"].as_str(), models, window) {
        Ok(question) => others::answer_to(runners, question, AtSite { parts: Parts::new(site, id), outcome: &mut outcome }, search),
        Err(Refusal(_, why)) => outcome = finish(site, id, false, &why),
    }
    outcome
}

pub fn run_job(site: &Site, runners: &Runners, job: &Value) -> Outcome {
    run_job_within(site, runners, job, FIRST_WORD_LIMIT)
}

fn run_job_within(site: &Site, runners: &Runners, job: &Value, first_word_limit: Duration) -> Outcome {
    let id = job["id"].as_i64().unwrap_or(0);
    let mut request = job["request"].clone();
    if !request.is_object() {
        return finish(site, id, false, "the site sent no request");
    }
    request["stream"] = json!(true);

    let turn = Arc::new(Turn::default());
    let (tx, rx) = mpsc::channel::<Piece>();
    let (reader_turn, reader_runners) = (turn.clone(), runners.clone());
    // The request is sent from the reading thread: Splash may have to start
    // first, the headers may come only with the first words, and the loop below
    // must go on asking the site meanwhile.
    let reading = std::thread::spawn(move || {
        answer(&reader_runners, &request, &reader_turn, &tx);
    });

    let started = Instant::now();
    let mut heard = false;
    let mut parts = Parts::new(site, id);
    // Set once the answer ended; what is left is still sent first.
    let mut ended: Option<Result<(), String>> = None;
    let outcome = loop {
        match rx.recv_timeout(Duration::from_millis(100)) {
            Ok(Piece::Line(l)) => {
                heard = true;
                parts.waiting.extend_from_slice(l.as_bytes());
            }
            Ok(Piece::End) => ended = Some(Ok(())),
            Ok(Piece::Broke(e)) => ended = Some(Err(e)),
            Ok(Piece::Refused(e)) => break finish(site, id, false, &e),
            Err(RecvTimeoutError::Timeout) => {}
            Err(RecvTimeoutError::Disconnected) => ended = Some(Err("the answer stopped".to_string())),
        }
        if !heard && ended.is_none() && started.elapsed() >= first_word_limit {
            turn.over.store(true, Ordering::Relaxed);
            runners.broke(&turn, "no first word");
            break finish(site, id, false, &format!("the model did not start answering within {} seconds", first_word_limit.as_secs()));
        }
        let over = if ended.is_some() { parts.send_all() } else { parts.send(false) };
        if let Some(over) = over {
            break over;
        }
        match &ended {
            Some(Ok(())) => break finish(site, id, true, ""),
            Some(Err(e)) => break finish(site, id, false, &format!("the model's answer broke off: {e}")),
            None => {}
        }
    };
    turn.over.store(true, Ordering::Relaxed);
    drop(rx);
    // The reader leaves at its next line; nothing waits for it.
    drop(reading);
    outcome
}

fn finish(site: &Site, id: i64, ok: bool, error: &str) -> Outcome {
    let body = if ok { json!({"job_id": id, "ok": true}) } else { json!({"job_id": id, "ok": false, "error": truncate(error, 480)}) };
    for attempt in 0..5 {
        match site.action("ai_host_finish", &body) {
            Ok(_) => break,
            Err(SiteError::Unpaired(_)) => return Outcome::Unpaired,
            Err(SiteError::Network(_)) if attempt < 4 => std::thread::sleep(Duration::from_secs(2)),
            Err(_) => break,
        }
    }
    if ok { Outcome::Done } else { Outcome::Failed(error.to_string()) }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::ollama::Ollama;
    use std::io::Write as _;
    use std::net::TcpListener;
    use std::sync::Mutex;

    /// One whole request, head and body. Windows resets a connection that is
    /// closed with some of it unread, and the answer is lost.
    fn read_request(stream: &mut std::net::TcpStream) -> String {
        let mut buf = Vec::new();
        let mut chunk = [0u8; 4096];
        // Read the head, then the body by its length.
        let (head_end, length) = loop {
            let n = stream.read(&mut chunk).unwrap_or(0);
            if n == 0 {
                break (0, 0);
            }
            buf.extend_from_slice(&chunk[..n]);
            if let Some(p) = buf.windows(4).position(|w| w == b"\r\n\r\n") {
                let head = String::from_utf8_lossy(&buf[..p]).to_ascii_lowercase();
                let len = head.lines().find_map(|l| l.strip_prefix("content-length:").map(|v| v.trim().parse::<usize>().unwrap_or(0))).unwrap_or(0);
                break (p + 4, len);
            }
        };
        while buf.len() < head_end + length {
            let n = stream.read(&mut chunk).unwrap_or(0);
            if n == 0 {
                break;
            }
            buf.extend_from_slice(&chunk[..n]);
        }
        String::from_utf8_lossy(&buf).to_string()
    }

    /// A stand-in site on loopback: answers every `ai_host_stream` with
    /// "running" and records each action's name, and the lines of the answer.
    fn stand_in_site() -> (String, Arc<Mutex<Vec<String>>>, Arc<Mutex<String>>) {
        let listener = TcpListener::bind("127.0.0.1:0").unwrap();
        let addr = listener.local_addr().unwrap();
        let calls = Arc::new(Mutex::new(Vec::new()));
        let seen = calls.clone();
        let lines = Arc::new(Mutex::new(String::new()));
        let got = lines.clone();
        std::thread::spawn(move || {
            for stream in listener.incoming() {
                let Ok(mut stream) = stream else { continue };
                let head = read_request(&mut stream);
                let name = head.split_whitespace().nth(1).unwrap_or("").rsplit('/').next().unwrap_or("").to_string();
                seen.lock().unwrap().push(name);
                let sent: Value = head.split_once("\r\n\r\n").and_then(|(_, b)| serde_json::from_str(b).ok()).unwrap_or(Value::Null);
                got.lock().unwrap().push_str(sent["lines"].as_str().unwrap_or_default());
                let body = r#"{"data":{"status":"running"}}"#;
                let _ = write!(stream, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{body}", body.len());
            }
        });
        (format!("http://{addr}"), calls, lines)
    }

    /// An Ollama that takes the request and never answers.
    fn silent_ollama() -> String {
        let listener = TcpListener::bind("127.0.0.1:0").unwrap();
        let addr = listener.local_addr().unwrap();
        std::thread::spawn(move || {
            let mut held = Vec::new();
            for stream in listener.incoming().flatten() {
                held.push(stream);
            }
        });
        format!("http://{addr}")
    }

    fn only_ollama(base: &str) -> Runners {
        Runners { ollama: Arc::new(Ollama::external(base, std::env::temp_dir())), splash: None }
    }

    /// An Ollama that answers every chat with this stream.
    fn ollama_saying(body: &'static str) -> String {
        let listener = TcpListener::bind("127.0.0.1:0").unwrap();
        let addr = listener.local_addr().unwrap();
        std::thread::spawn(move || {
            for mut stream in listener.incoming().flatten() {
                read_request(&mut stream);
                let _ = write!(stream, "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nConnection: close\r\n\r\n{body}");
            }
        });
        format!("http://{addr}")
    }

    fn job() -> Value {
        json!({"id": 9, "request": {"model": "known", "messages": [{"role": "user", "content": "hello"}]}})
    }

    #[test]
    fn a_whole_answer_goes_to_the_site_line_by_line_without_comments() {
        let whole = "data: {\"choices\":[{\"delta\":{\"role\":\"assistant\"}}]}\n\ndata: {\"choices\":[{\"delta\":{\"content\":\"hi\"}}]}\n\ndata: [DONE]\n\n";
        let (base, calls, lines) = stand_in_site();
        let site = Site::new(&base, Some("secret".into()));
        let ollama = ollama_saying(": ping\n\ndata: {\"choices\":[{\"delta\":{\"role\":\"assistant\"}}]}\n\n: ping\n\ndata: {\"choices\":[{\"delta\":{\"content\":\"hi\"}}]}\n\n: ping\n\ndata: [DONE]\n\n");
        assert_eq!(run_job(&site, &only_ollama(&ollama), &job()), Outcome::Done);
        assert_eq!(*lines.lock().unwrap(), whole);
        let calls = calls.lock().unwrap().clone();
        assert!(calls.len() >= 2 && calls[..calls.len() - 1].iter().all(|c| c == "ai_host_stream") && calls.last().unwrap() == "ai_host_finish", "{calls:?}");
    }

    #[test]
    fn a_part_of_an_answer_is_sent_and_the_job_fails() {
        for (rest, why) in [
            ("data: {\"error\":{\"message\":\"the engine stopped\"}}\n\ndata: [DONE]\n\n", "the engine stopped"),
            ("", "it ended in the middle"),
            ("data: {\"choices\":[{\"del", "it ended in the middle"),
        ] {
            let (base, calls, lines) = stand_in_site();
            let site = Site::new(&base, Some("secret".into()));
            let body = format!("data: {{\"choices\":[{{\"delta\":{{\"content\":\"Half an\"}}}}]}}\n\n{rest}");
            let outcome = run_job(&site, &only_ollama(&ollama_saying(body.leak())), &job());
            assert_eq!(outcome, Outcome::Failed(format!("the model's answer broke off: {why}")));
            assert!(lines.lock().unwrap().contains("Half an"), "the first part was sent");
            assert_eq!(calls.lock().unwrap().last().map(String::as_str), Some("ai_host_finish"));
        }
    }

    #[test]
    fn a_line_is_an_error_a_word_or_neither() {
        assert_eq!(failure_in("data: {\"error\":\"plain\"}\n"), Some("plain".into()));
        for fine in ["data: [DONE]\n", "\n", "data: {\"choices\":[],\"error\":null}\n", ": ping\n", "data: {\"choices\":[{\"delta\":{\"content\":\"{\\\"error\\\":1}\"}}]}\n"] {
            assert_eq!(failure_in(fine), None, "{fine}");
        }
        for word in ["{\"content\":\"a\"}", "{\"reasoning\":\"a\"}", "{\"reasoning_content\":\"a\"}", "{\"content\":\"\",\"tool_calls\":[{\"index\":0}]}"] {
            assert!(is_word(&format!("data: {{\"choices\":[{{\"delta\":{word}}}]}}\n")), "{word}");
        }
        for none in ["{\"role\":\"assistant\"}", "{\"role\":\"assistant\",\"content\":\"\"}", "{\"content\":null,\"tool_calls\":[]}", "{}"] {
            assert!(!is_word(&format!("data: {{\"choices\":[{{\"delta\":{none}}}]}}\n")), "{none}");
        }
        assert!(!is_word("data: [DONE]\n") && !is_word(": splash-keepalive\n") && !is_word("\n"));
    }

    #[cfg(unix)]
    #[test]
    fn a_splash_whose_answer_broke_off_is_counted_and_gone_before_the_job_ends() {
        for (mode, why) in [("cut", "the engine stopped"), ("dies halfway", "it ended in the middle")] {
            let rig = crate::splash::tests::Rig::new(&format!("relay {mode}")).with_helper();
            rig.mode(mode);
            let (base, _, lines) = stand_in_site();
            let site = Site::new(&base, Some("secret".into()));
            let outcome = run_job(&site, &rig.runners, &job());
            assert!(rig.splash().processes().is_empty(), "{mode}: the next job starts a new one");
            assert_eq!(outcome, Outcome::Failed(format!("the model's answer broke off: {why}")));
            assert_eq!(rig.splash().failures(), 1, "{mode}");
            assert!(lines.lock().unwrap().contains("Half an") && !lines.lock().unwrap().contains("ollama"), "{mode}");
        }
    }

    #[cfg(unix)]
    #[test]
    fn until_its_first_word_ollama_answers_for_a_splash_that_fails() {
        for mode in ["error first", "dies first"] {
            let rig = crate::splash::tests::Rig::new(&format!("relay {mode}")).with_helper();
            rig.mode(mode);
            let (base, _, lines) = stand_in_site();
            let site = Site::new(&base, Some("secret".into()));
            assert_eq!(run_job(&site, &rig.runners, &job()), Outcome::Done, "{mode}");
            assert_eq!(*lines.lock().unwrap(), crate::splash::tests::FROM_OLLAMA, "{mode}: nothing of Splash's");
            assert_eq!(rig.splash().failures(), 1, "{mode}");
            assert!(rig.splash().processes().is_empty(), "{mode}: it made room first");
        }
    }

    #[cfg(unix)]
    #[test]
    fn a_splash_that_only_keeps_the_line_open_fails_at_the_first_word_limit_and_is_counted_once() {
        let rig = crate::splash::tests::Rig::new("relay silent").with_helper();
        rig.mode("silent");
        let (base, calls, lines) = stand_in_site();
        let site = Site::new(&base, Some("secret".into()));
        let started = Instant::now();
        let outcome = run_job_within(&site, &rig.runners, &job(), Duration::from_secs(5));
        assert_eq!(outcome, Outcome::Failed("the model did not start answering within 5 seconds".into()));
        assert!(started.elapsed() < Duration::from_secs(10), "{:?}", started.elapsed());
        assert!(rig.splash().processes().is_empty());
        assert_eq!(*lines.lock().unwrap(), "", "the site was sent nothing it could take for a word");
        assert!(calls.lock().unwrap().iter().filter(|c| *c == "ai_host_stream").count() >= 2, "and heard from the app");
        // The reader saw the connection close too, which is no end of an answer.
        std::thread::sleep(Duration::from_millis(500));
        assert_eq!(rig.splash().failures(), 1);
    }

    /// Where the parts of the answer began, and what came with them, as one text.
    type Sent = Arc<Mutex<Vec<Value>>>;

    /// A site that takes each part as the real one does, by where it begins.
    /// `lose` parts are taken and their reply is lost; after `stop_after`
    /// calls it wants no more.
    fn strict_site(lose: usize, stop_after: usize) -> (String, Sent, Arc<Mutex<String>>) {
        let listener = TcpListener::bind("127.0.0.1:0").unwrap();
        let base = format!("http://{}", listener.local_addr().unwrap());
        let (calls, text): (Sent, Arc<Mutex<String>>) = Default::default();
        let (seen, got) = (calls.clone(), text.clone());
        std::thread::spawn(move || {
            let mut lost = 0;
            for mut stream in listener.incoming().flatten() {
                let request = read_request(&mut stream);
                let mut sent: Value = request.split_once("\r\n\r\n").and_then(|(_, b)| serde_json::from_str(b).ok()).unwrap_or(Value::Null);
                sent["action"] = json!(request.split_whitespace().nth(1).and_then(|p| p.rsplit('/').next()));
                let lines = sent["lines"].as_str().unwrap_or_default().to_string();
                let mut whole = got.lock().unwrap();
                if sent["at"].as_u64() == Some(whole.chars().count() as u64) {
                    whole.push_str(&lines);
                }
                drop(whole);
                let mut all = seen.lock().unwrap();
                all.push(sent);
                if !lines.is_empty() && lost < lose {
                    lost += 1;
                    if lost == 2 {
                        let _ = write!(stream, "HTTP/1.1 503 x\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
                    }
                    continue; // taken, and nobody says so
                }
                let status = if all.len() > stop_after { "cancelled" } else { "running" };
                let body = json!({"data": {"status": status}}).to_string();
                let _ = write!(stream, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{body}", body.len());
            }
        });
        (base, calls, text)
    }

    fn asked_there(body: &str) -> Value {
        json!({"id": 5, "model": "own", "path": "/v1/responses", "body": body})
    }

    fn ask_there(site: &str, ollama: &str, job: &Value) -> Outcome {
        run_program_job(&Site::new(site, Some("secret".into())), &only_ollama(ollama), job, &["own".into(), "other".into()], Some(1000), false)
    }

    const WHOLE: &str = "event: response.output_text.delta\ndata: {\"delta\":\"h\u{e9}llo \u{1f600}\"}\n\nevent: response.completed\ndata: {\"response\":{\"usage\":{\"input_tokens\":3,\"total_tokens\":4}}}\n\n";

    #[test]
    fn a_programs_request_through_a_site_gets_the_whole_answer_even_when_a_reply_is_lost() {
        // The first reply is lost, and in place of the second the web server says 503.
        for lose in [0, 1, 2] {
            let (site, calls, text) = strict_site(lose, usize::MAX);
            let outcome = ask_there(&site, &ollama_saying(WHOLE), &asked_there("{\"model\":\"own\",\"stream\":true}"));
            assert_eq!(outcome, Outcome::Done);
            assert_eq!(*text.lock().unwrap(), WHOLE, "{lose} lost");
            let calls = calls.lock().unwrap();
            assert_eq!((calls[0]["code"].as_u64(), calls[0]["type"].as_str(), calls[0]["at"].as_u64()), (Some(200), Some("text/event-stream"), Some(0)), "{calls:?}");
            assert_eq!(calls.last().unwrap()["ok"], true);
        }
    }

    #[test]
    fn the_model_is_the_one_the_site_picked() {
        let said = |job: Value| {
            let (site, calls, _) = strict_site(0, usize::MAX);
            let outcome = ask_there(&site, &ollama_saying(WHOLE), &job);
            let last = calls.lock().unwrap().last().unwrap().clone();
            (outcome, last["error"].as_str().unwrap_or_default().to_string())
        };
        assert_eq!(said(asked_there("{\"model\":\"gpt-5\",\"stream\":true}")).0, Outcome::Done);
        let mut gone = asked_there("{}");
        gone["model"] = json!("removed");
        assert!(said(gone).1.contains("does not have removed any more"));
        let mut unknown = asked_there("{}");
        unknown["path"] = json!("/v1/videos");
        assert!(said(unknown).1.contains("Install the new"));
        assert!(said(asked_there("[]")).1.contains("not a JSON object"));
    }

    #[test]
    fn a_program_that_left_the_site_frees_the_model() {
        let (site, calls, _) = strict_site(0, 1);
        let started = Instant::now();
        assert_eq!(ask_there(&site, &silent_ollama(), &asked_there("{\"stream\":true}")), Outcome::Stopped);
        assert!(started.elapsed() < Duration::from_secs(8), "{:?}", started.elapsed());
        assert!(calls.lock().unwrap().iter().all(|c| c["action"] == "ai_host_stream"), "nothing is said to be finished");
    }

    #[test]
    fn a_part_never_ends_inside_a_character() {
        let site = Site::new("http://127.0.0.1:1", None);
        let mut parts = Parts::new(&site, 1);
        parts.waiting = "a\u{1f600}".as_bytes()[..3].to_vec();
        assert_eq!((parts.ready(false), parts.ready(true)), (1, 3));
        parts.waiting = "\u{1f600}".repeat(PART_BYTES / 4 + 1).into_bytes();
        parts.waiting.insert(0, b'a');
        assert_eq!(parts.ready(true), PART_BYTES - 3);
        parts.waiting = vec![b'a', 0xff, b'b'];
        assert_eq!(parts.ready(false), 2, "what is no character at all does not hold it up");
    }

    #[test]
    fn a_silent_model_fails_the_job_at_the_first_word_limit_and_the_site_hears_from_the_app_meanwhile() {
        let (base, calls, _) = stand_in_site();
        let site = Site::new(&base, Some("secret".into()));
        let runners = only_ollama(&silent_ollama());
        let job = json!({"id": 7, "request": {"model": "m", "messages": []}});
        let started = Instant::now();
        let outcome = run_job_within(&site, &runners, &job, Duration::from_secs(5));
        let took = started.elapsed();
        match outcome {
            Outcome::Failed(why) => assert!(why.contains("did not start answering within 5 seconds"), "{why}"),
            other => panic!("expected a failure, got {other:?}"),
        }
        assert!(took >= Duration::from_secs(5) && took < Duration::from_secs(10), "{took:?}");
        let calls = calls.lock().unwrap().clone();
        let asks = calls.iter().filter(|c| *c == "ai_host_stream").count();
        assert!(asks >= 2, "the app kept asking while it waited: {calls:?}");
        assert_eq!(calls.last().map(String::as_str), Some("ai_host_finish"), "{calls:?}");
    }
}
