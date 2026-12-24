//! One request to a program on this computer, Ollama or Splash, that ends
//! within a moment of its `Turn`. Both drop a request whose connection closes,
//! but `ureq` lets go of one only between two reads, and of an answer in one
//! piece there is nothing to read before the model is done: a request nobody
//! waits for any more would keep it busy until then.

use crate::splash::Turn;
use std::io::{BufRead, BufReader, Error, ErrorKind, Read, Result, Write};
use std::net::{TcpStream, ToSocketAddrs};
use std::sync::atomic::Ordering;
use std::sync::Arc;
use std::time::Duration;

const MAX_HEAD: u64 = 64 * 1024;
/// How often one that waits looks whether its turn is over.
const LOOK_EVERY: Duration = Duration::from_millis(200);

pub struct Reply {
    pub status: u16,
    /// Its Content-Type.
    pub kind: String,
    pub body: Body,
}

/// The answer; one that breaks off is an error, where its form shows it.
pub struct Body {
    reader: BufReader<Line>,
    left: Left,
}

/// The connection. Closing it from another thread would not do: on Windows
/// that does not wake a read that waits.
struct Line {
    stream: TcpStream,
    turn: Arc<Turn>,
}

impl Read for Line {
    fn read(&mut self, buf: &mut [u8]) -> Result<usize> {
        loop {
            if self.turn.over.load(Ordering::Relaxed) {
                return Err(ErrorKind::ConnectionAborted.into());
            }
            // Peeked first: a peek that is given up loses nothing.
            match self.stream.peek(&mut [0u8; 1]) {
                Ok(_) => return self.stream.read(buf),
                Err(e) if matches!(e.kind(), ErrorKind::WouldBlock | ErrorKind::TimedOut | ErrorKind::Interrupted) => {}
                Err(e) => return Err(e),
            }
        }
    }
}

enum Left {
    /// Of the chunk under way.
    Chunk(u64),
    /// Of the whole answer.
    Length(u64),
    /// It ends when the connection does.
    Unsaid,
    Nothing,
}

/// Send `body` to `path` at `base` (`http://address:port`). There is no limit
/// to how long the answer takes: `turn` ends it.
pub fn post(base: &str, path: &str, body: &str, turn: &Arc<Turn>) -> Result<Reply> {
    let host = base.trim_start_matches("http://");
    let address = host.to_socket_addrs()?.next().ok_or(ErrorKind::NotFound)?;
    let mut stream = TcpStream::connect_timeout(&address, Duration::from_secs(5))?;
    stream.set_read_timeout(Some(LOOK_EVERY))?;
    stream.set_write_timeout(Some(Duration::from_secs(30)))?;
    let head = format!("POST {path} HTTP/1.1\r\nHost: {host}\r\nContent-Type: application/json\r\nContent-Length: {}\r\nConnection: close\r\n\r\n", body.len());
    // One that refuses the request may do so before it has read it all.
    let _ = stream.write_all(head.as_bytes()).and_then(|()| stream.write_all(body.as_bytes()));
    read_reply(BufReader::new(Line { stream, turn: turn.clone() }))
}

fn read_reply(mut reader: BufReader<Line>) -> Result<Reply> {
    let mut head = reader.by_ref().take(MAX_HEAD);
    let mut line = || -> Result<String> {
        let mut line = String::new();
        head.read_line(&mut line)?;
        if line.ends_with('\n') {
            Ok(line.trim_end().to_string())
        } else {
            Err(ErrorKind::UnexpectedEof.into())
        }
    };
    let first = line()?;
    let status = first.strip_prefix("HTTP/1.").and_then(|l| l.split(' ').nth(1)?.parse().ok()).ok_or(ErrorKind::InvalidData)?;
    let (mut kind, mut left) = ("application/json".to_string(), Left::Unsaid);
    loop {
        let l = line()?;
        if l.is_empty() {
            return Ok(Reply { status, kind, body: Body { reader, left } });
        }
        let Some((name, value)) = l.split_once(':') else { continue };
        let value = value.trim();
        match name.to_ascii_lowercase().as_str() {
            "content-type" => kind = value.to_string(),
            "transfer-encoding" if value.eq_ignore_ascii_case("chunked") => left = Left::Chunk(0),
            "content-length" if !matches!(left, Left::Chunk(_)) => left = Left::Length(value.parse().map_err(|_| Error::from(ErrorKind::InvalidData))?),
            _ => {}
        }
    }
}

impl Read for Body {
    fn read(&mut self, buf: &mut [u8]) -> Result<usize> {
        if buf.is_empty() {
            return Ok(0);
        }
        if let Left::Chunk(0) = self.left {
            let mut size = String::new();
            self.reader.by_ref().take(MAX_HEAD).read_line(&mut size)?;
            let size = size.split(';').next().unwrap_or_default().trim();
            self.left = match u64::from_str_radix(size, 16) {
                Ok(0) => Left::Nothing,
                Ok(n) => Left::Chunk(n),
                Err(_) => return Err(ErrorKind::UnexpectedEof.into()),
            };
        }
        let left = match &mut self.left {
            Left::Nothing | Left::Length(0) => return Ok(0),
            Left::Unsaid => return self.reader.read(buf),
            Left::Chunk(n) | Left::Length(n) => n,
        };
        let got = self.reader.by_ref().take(*left).read(buf)?;
        if got == 0 {
            return Err(ErrorKind::UnexpectedEof.into());
        }
        *left -= got as u64;
        if let Left::Chunk(0) = self.left {
            self.reader.read_exact(&mut [0u8; 2])?;
        }
        Ok(got)
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::net::{Shutdown, TcpListener};
    use std::sync::mpsc;
    use std::time::Instant;

    /// A program that reads one request and writes `answer`; then it closes, or
    /// for None waits until the other side does. What it read comes out.
    fn program(answer: Option<&'static str>) -> (String, mpsc::Receiver<String>) {
        let listener = TcpListener::bind("127.0.0.1:0").unwrap();
        let base = format!("http://{}", listener.local_addr().unwrap());
        let (tx, rx) = mpsc::channel();
        std::thread::spawn(move || {
            let (mut stream, _) = listener.accept().unwrap();
            let mut got = Vec::new();
            let mut piece = [0u8; 4096];
            while !got.ends_with(b"{}") {
                let n = stream.read(&mut piece).unwrap();
                got.extend_from_slice(&piece[..n]);
            }
            tx.send(String::from_utf8(got).unwrap()).unwrap();
            match answer {
                Some(a) => stream.write_all(a.as_bytes()).unwrap(),
                None => while matches!(stream.read(&mut piece), Ok(n) if n > 0) {},
            }
            let _ = stream.shutdown(Shutdown::Both);
            let _ = tx.send("closed".into());
        });
        (base, rx)
    }

    fn whole(answer: &'static str) -> (u16, String, Result<String>) {
        let mut reply = post(&program(Some(answer)).0, "/p", "{}", &Arc::default()).unwrap();
        let mut said = String::new();
        let read = reply.body.read_to_string(&mut said).map(|_| said);
        (reply.status, reply.kind, read)
    }

    #[test]
    fn each_form_of_an_answer_is_read_to_its_end_and_a_cut_one_is_an_error() {
        let (status, kind, said) = whole("HTTP/1.1 200 OK\r\ncontent-type: text/event-stream\r\nTransfer-Encoding: chunked\r\n\r\n5\r\nhello\r\nB;x=1\r\n over there\r\n0\r\n\r\n");
        assert_eq!((status, kind.as_str(), said.unwrap().as_str()), (200, "text/event-stream", "hello over there"));
        let (status, _, said) = whole("HTTP/1.1 400 Bad Request\r\nContent-Length: 5\r\n\r\nhellowed");
        assert_eq!((status, said.unwrap().as_str()), (400, "hello"));
        assert_eq!(whole("HTTP/1.0 200 OK\r\n\r\nuntil it closes").2.unwrap(), "until it closes");
        for cut in ["Transfer-Encoding: chunked\r\n\r\n5\r\nhel", "Transfer-Encoding: chunked\r\n\r\n5\r\nhello\r\n", "Content-Length: 9\r\n\r\nhello"] {
            let answer: &'static str = Box::leak(format!("HTTP/1.1 200 OK\r\n{cut}").into_boxed_str());
            assert!(whole(answer).2.is_err(), "{cut}");
        }
        for none in ["", "HTTP/1.1 200 OK\r\nContent-", "nonsense\r\n\r\n"] {
            assert!(post(&program(Some(none)).0, "/p", "{}", &Arc::default()).is_err(), "{none}");
        }
    }

    #[test]
    fn the_request_is_sent_as_it_is_and_ends_with_its_turn() {
        let (base, heard) = program(None);
        let turn: Arc<Turn> = Arc::default();
        let (its, at) = (turn.clone(), base.clone());
        let asking = std::thread::spawn(move || post(&at, "/v1/x", "{}", &its).is_err());
        let sent = heard.recv().unwrap();
        assert!(sent.starts_with("POST /v1/x HTTP/1.1\r\n") && sent.contains("\r\nContent-Length: 2\r\n") && sent.ends_with("\r\n\r\n{}"), "{sent}");
        // It waits for as long as it is wanted.
        std::thread::sleep(3 * LOOK_EVERY);
        assert!(!asking.is_finished());
        let started = Instant::now();
        turn.over.store(true, Ordering::Relaxed);
        assert!(asking.join().unwrap(), "it waits for nothing any more");
        assert_eq!(heard.recv_timeout(Duration::from_secs(5)).unwrap(), "closed", "and the program sees the connection close");
        assert!(started.elapsed() < Duration::from_secs(3));

        // One that is over before it is sent ends at once too.
        assert!(post(&program(None).0, "/p", "{}", &turn).is_err());
    }
}
