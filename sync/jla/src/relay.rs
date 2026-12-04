//! Doing one job: send the site's request to the app's Ollama unchanged and
//! pass its streamed answer back.
//!
//! The answer goes back in whole lines, at most every half second (sooner once
//! 4 KB is waiting), through `ai_host_stream`. Each of those answers says
//! whether the job is still wanted; when it is not (the person stopped, the
//! site gave up), reading stops and the request to Ollama is dropped, which
//! frees the model. While Ollama is still reading the prompt and has sent
//! nothing, the app asks every two seconds, so a stop is heard then too; the
//! request itself is dropped as soon as Ollama's first words arrive.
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
}

pub fn run_job(site: &Site, ollama: &Ollama, job: &Value) -> Outcome {
    let id = job["id"].as_i64().unwrap_or(0);
    let mut request = job["request"].clone();
    if !request.is_object() {
        return finish(site, id, false, "the site sent no request");
    }
    request["stream"] = json!(true);

    let reader = match ollama.chat_stream(&request) {
        Ok(r) => r,
        Err(e) => return finish(site, id, false, &e.0),
    };

    let stop = Arc::new(AtomicBool::new(false));
    let (tx, rx) = mpsc::channel::<Piece>();
    let stop_reader = stop.clone();
    let reading = std::thread::spawn(move || {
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

    let mut pending = String::new();
    let mut last_send = Instant::now();
    // Set once Ollama's answer ended; what is pending is still sent first.
    let mut ended: Option<Result<(), String>> = None;
    let outcome = loop {
        if ended.is_none() {
            match rx.recv_timeout(Duration::from_millis(100)) {
                Ok(Piece::Line(l)) => pending.push_str(&l),
                Ok(Piece::End) => ended = Some(Ok(())),
                Ok(Piece::Broke(e)) => ended = Some(Err(e)),
                Err(RecvTimeoutError::Timeout) => {}
                Err(RecvTimeoutError::Disconnected) => ended = Some(Err("the answer stopped".to_string())),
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
