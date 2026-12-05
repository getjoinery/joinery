//! Doing one job: send the site's request to the app's Ollama unchanged and
//! pass its streamed answer back.
//!
//! The answer goes back in whole lines, at most every half second (sooner once
//! 4 KB is waiting), through `ai_host_stream`. Each of those answers says
//! whether the job is still wanted; when it is not (the person stopped, the
//! site gave up), reading stops and the request to Ollama is dropped, which
//! frees the model. While Ollama is still reading the prompt and has sent
//! nothing (loading the model, reading a long prompt), the app asks every two
//! seconds, so a stop is heard then too, and the site knows the computer is
//! still there; the request itself is dropped as soon as Ollama's first words
//! arrive. If Ollama sends nothing for `FIRST_WORD_LIMIT`, the job ends as
//! failed: a hung Ollama is bounded from this side as well as the site's.
//!
//! The end is reported through `ai_host_finish`, with Ollama's reason when it
//! failed.

use crate::ollama::{truncate, Ollama};
use crate::site::{Site, SiteError};
use serde_json::{json, Value};
use std::io::{BufRead, BufReader};
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::mpsc::{self, RecvTimeoutError};
use std::sync::Arc;
use std::time::{Duration, Instant};

pub const FLUSH_EVERY: Duration = Duration::from_millis(500);
pub const FLUSH_BYTES: usize = 4096;
pub const ASK_WHEN_QUIET: Duration = Duration::from_secs(2);
/// The longest wait for Ollama's first words: the default of the site's
/// `joinery_ai_local_timeout_seconds`.
pub const FIRST_WORD_LIMIT: Duration = Duration::from_secs(300);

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
    /// Ollama refused the request before answering.
    Refused(String),
}

pub fn run_job(site: &Site, ollama: &Ollama, job: &Value) -> Outcome {
    run_job_within(site, ollama, job, FIRST_WORD_LIMIT)
}

fn run_job_within(site: &Site, ollama: &Ollama, job: &Value, first_word_limit: Duration) -> Outcome {
    let id = job["id"].as_i64().unwrap_or(0);
    let mut request = job["request"].clone();
    if !request.is_object() {
        return finish(site, id, false, "the site sent no request");
    }
    request["stream"] = json!(true);

    let stop = Arc::new(AtomicBool::new(false));
    let (tx, rx) = mpsc::channel::<Piece>();
    let stop_reader = stop.clone();
    let client = ollama.chat_client();
    // The request is sent from the reading thread: Ollama may answer its
    // headers only with the first words, and the loop below must go on asking
    // the site meanwhile.
    let reading = std::thread::spawn(move || {
        let reader = match client.chat_stream(&request) {
            Ok(r) => r,
            Err(e) => {
                let _ = tx.send(Piece::Refused(e.0));
                return;
            }
        };
        let mut lines = BufReader::new(reader);
        let mut line = String::new();
        loop {
            if stop_reader.load(Ordering::Relaxed) {
                return; // dropping the reader closes the request to Ollama
            }
            line.clear();
            match lines.read_line(&mut line) {
                Ok(0) => {
                    let _ = tx.send(Piece::End);
                    return;
                }
                Ok(_) => {
                    if tx.send(Piece::Line(line.clone())).is_err() {
                        return;
                    }
                }
                Err(e) => {
                    let _ = tx.send(Piece::Broke(e.to_string()));
                    return;
                }
            }
        }
    });

    let started = Instant::now();
    let mut heard = false;
    let mut pending = String::new();
    let mut last_send = Instant::now();
    // Set once Ollama's answer ended; what is pending is still sent first.
    let mut ended: Option<Result<(), String>> = None;
    let outcome = loop {
        if ended.is_none() {
            match rx.recv_timeout(Duration::from_millis(100)) {
                Ok(Piece::Line(l)) => {
                    heard = true;
                    pending.push_str(&l);
                }
                Ok(Piece::End) => ended = Some(Ok(())),
                Ok(Piece::Broke(e)) => ended = Some(Err(e)),
                Ok(Piece::Refused(e)) => break finish(site, id, false, &e),
                Err(RecvTimeoutError::Timeout) => {}
                Err(RecvTimeoutError::Disconnected) => ended = Some(Err("the answer stopped".to_string())),
            }
            if !heard && ended.is_none() && started.elapsed() >= first_word_limit {
                break finish(site, id, false, &format!("the model did not start answering within {} seconds", first_word_limit.as_secs()));
            }
        } else {
            std::thread::sleep(Duration::from_millis(500));
        }
        let due = (!pending.is_empty() && (ended.is_some() || pending.len() >= FLUSH_BYTES || last_send.elapsed() >= FLUSH_EVERY))
            || (pending.is_empty() && ended.is_none() && last_send.elapsed() >= ASK_WHEN_QUIET);
        if due {
            let lines = std::mem::take(&mut pending);
            last_send = Instant::now();
            match site.action("ai_host_stream", &json!({"job_id": id, "lines": lines})) {
                Ok(v) if v["status"].as_str() == Some("running") => {}
                Ok(_) => break Outcome::Stopped,
                Err(SiteError::Unpaired(_)) => break Outcome::Unpaired,
                Err(SiteError::Refused(_, _)) => break Outcome::Stopped,
                Err(SiteError::Network(_)) => {
                    // Keep what could not be sent, and send it with the next batch.
                    pending = lines + &pending;
                }
            }
        }
        if pending.is_empty() {
            match &ended {
                Some(Ok(())) => break finish(site, id, true, ""),
                Some(Err(e)) => break finish(site, id, false, &format!("the model's answer broke off: {e}")),
                None => {}
            }
        }
    };
    stop.store(true, Ordering::Relaxed);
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
    use std::io::{Read as _, Write as _};
    use std::net::TcpListener;
    use std::sync::Mutex;

    /// A stand-in site on loopback: answers every `ai_host_stream` with
    /// "running" and records each action's name.
    fn stand_in_site() -> (String, Arc<Mutex<Vec<String>>>) {
        let listener = TcpListener::bind("127.0.0.1:0").unwrap();
        let addr = listener.local_addr().unwrap();
        let calls = Arc::new(Mutex::new(Vec::new()));
        let seen = calls.clone();
        std::thread::spawn(move || {
            for stream in listener.incoming() {
                let Ok(mut stream) = stream else { continue };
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
                let head = String::from_utf8_lossy(&buf).to_string();
                let name = head.split_whitespace().nth(1).unwrap_or("").rsplit('/').next().unwrap_or("").to_string();
                seen.lock().unwrap().push(name);
                let body = r#"{"data":{"status":"running"}}"#;
                let _ = write!(stream, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{body}", body.len());
            }
        });
        (format!("http://{addr}"), calls)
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

    #[test]
    fn a_silent_model_fails_the_job_at_the_first_word_limit_and_the_site_hears_from_the_app_meanwhile() {
        let (base, calls) = stand_in_site();
        let site = Site::new(&base, Some("secret".into()));
        let ollama = Ollama::external(&silent_ollama(), std::env::temp_dir());
        let job = json!({"id": 7, "request": {"model": "m", "messages": []}});
        let started = Instant::now();
        let outcome = run_job_within(&site, &ollama, &job, Duration::from_secs(5));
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
