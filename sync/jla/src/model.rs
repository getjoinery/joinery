//! Getting the profile's model into the app's Ollama.
//!
//! An Ollama-library model is pulled by Ollama. A Hugging Face model is
//! downloaded by this app: each pinned file straight into Ollama's own blob
//! folder under the name Ollama stores it by (`blobs/sha256-{digest}`), so
//! nothing is copied twice and a download that stops resumes where it was.
//! A file is moved into place only once its size and SHA-256 match the pin;
//! one that does not is deleted and refused. Then `/api/create` builds the model
//! from those blobs with the profile's renderer, parser and parameters.
//! A file marked `skip_if_gpu_memory_gb_at_most` is left out on a computer
//! whose graphics card has that much memory or less (the image-reading part,
//! which would take card memory the model needs); the model then reports no
//! vision and the site sends it no images.
//! A file whose `role` is `draft` is the small helper model Ollama guesses
//! ahead with; it is handed to `/api/create` as that, not as part of the model.

use crate::ollama::{Ollama, OllamaError, OllamaResult};
use ring::digest::{Context, SHA256};
use serde_json::Value;
use std::fs::{self, File, OpenOptions};
use std::io::{Read, Write};
use std::path::{Path, PathBuf};
use std::time::Duration;

/// Free space kept beyond what the download needs.
pub const DISK_MARGIN_BYTES: u64 = 5_000_000_000;

#[derive(Debug, Clone)]
pub struct Progress {
    pub done: u64,
    pub total: u64,
    pub detail: String,
}

impl Progress {
    pub fn percent(&self) -> u64 {
        if self.total == 0 { 0 } else { (self.done.min(self.total) * 100) / self.total }
    }
}

/// Make the profile's model ready in `ollama`. `gpu_memory_gb` is the
/// graphics card's memory (None on a Mac). `progress` hears how far it got.
pub fn prepare(ollama: &Ollama, profile: &Value, gpu_memory_gb: Option<u64>, mut progress: impl FnMut(Progress)) -> OllamaResult<()> {
    let model = profile["model"].as_str().ok_or_else(|| OllamaError("the profile names no model".into()))?;
    if ollama.show(model).is_some() {
        return Ok(());
    }
    let source = &profile["source"];
    match source["kind"].as_str() {
        Some("ollama") => {
            let tag = source["tag"].as_str().unwrap_or(model);
            let size = profile["download_bytes"].as_u64().unwrap_or(0);
            ensure_disk(ollama.models_dir(), size)?;
            ollama.pull(tag, size, |done, total| {
                progress(Progress { done, total, detail: format!("Downloading {}", gb_of(done, total)) })
            })
        }
        Some("huggingface") => prepare_hf(ollama, model, source, gpu_memory_gb, &mut progress),
        other => Err(OllamaError(format!("the model comes from a source this app does not know: {}", other.unwrap_or("none")))),
    }
}

struct Pin {
    path: String,
    size: u64,
    sha256: String,
    /// The helper model, not part of the model itself.
    draft: bool,
}

/// The files to download: every pinned file, less one this card is too small for.
fn pins(source: &Value, gpu_memory_gb: Option<u64>) -> OllamaResult<Vec<Pin>> {
    let files = source["files"].as_array().ok_or_else(|| OllamaError("the profile lists no files".into()))?;
    let mut out = Vec::new();
    for f in files {
        if let (Some(at_most), Some(gpu)) = (f["skip_if_gpu_memory_gb_at_most"].as_u64(), gpu_memory_gb) {
            if gpu <= at_most {
                continue;
            }
        }
        let path = f["path"].as_str().unwrap_or_default().to_string();
        let sha256 = f["sha256"].as_str().unwrap_or_default().to_ascii_lowercase();
        let size = f["size"].as_u64().unwrap_or(0);
        if path.is_empty() || path.contains("..") || size == 0 || sha256.len() != 64 || !sha256.chars().all(|c| c.is_ascii_hexdigit()) {
            return Err(OllamaError(format!("the profile's file entry for '{path}' is incomplete")));
        }
        out.push(Pin { path, size, sha256, draft: f["role"].as_str() == Some("draft") });
    }
    Ok(out)
}

fn prepare_hf(ollama: &Ollama, model: &str, source: &Value, gpu_memory_gb: Option<u64>, progress: &mut impl FnMut(Progress)) -> OllamaResult<()> {
    let repo = source["repo"].as_str().unwrap_or_default();
    let revision = source["revision"].as_str().unwrap_or_default();
    if repo.is_empty() || revision.len() != 40 {
        return Err(OllamaError("the profile's Hugging Face source is not pinned to a revision".into()));
    }
    let pins = pins(source, gpu_memory_gb)?;
    let total: u64 = pins.iter().map(|p| p.size).sum();
    let blobs = ollama.models_dir().join("blobs");
    fs::create_dir_all(&blobs).map_err(|e| OllamaError(format!("making the model folder: {e}")))?;

    let mut needed = 0u64;
    for p in &pins {
        if !ollama.has_blob(&p.sha256) {
            let partial = partial_path(&blobs, &p.sha256);
            needed += p.size.saturating_sub(fs::metadata(&partial).map(|m| m.len()).unwrap_or(0));
        }
    }
    ensure_disk(ollama.models_dir(), needed)?;

    let mut before = 0u64;
    for p in &pins {
        if !ollama.has_blob(&p.sha256) {
            let url = format!("https://huggingface.co/{repo}/resolve/{revision}/{}", p.path);
            download_blob(&url, &blobs, p, |done| {
                let all = before + done;
                progress(Progress { done: all, total, detail: format!("Downloading {}", gb_of(all, total)) })
            })?;
        }
        before += p.size;
        progress(Progress { done: before, total, detail: format!("Downloading {}", gb_of(before, total)) });
    }

    progress(Progress { done: total, total, detail: "Setting up the model".into() });
    let named = |draft: bool| -> Vec<(String, String)> {
        pins.iter()
            .filter(|p| p.draft == draft)
            .map(|p| (Path::new(&p.path).file_name().unwrap().to_string_lossy().into_owned(), p.sha256.clone()))
            .collect()
    };
    ollama.create(model, &named(false), &named(true), source["renderer"].as_str(), source["parser"].as_str(), &source["parameters"])?;
    if ollama.show(model).is_none() {
        return Err(OllamaError("Ollama built the model but does not list it".into()));
    }
    Ok(())
}

fn partial_path(blobs: &Path, sha: &str) -> PathBuf {
    blobs.join(format!("sha256-{sha}-partial"))
}

/// Download one pinned file into the blob folder, resuming a partial one.
fn download_blob(url: &str, blobs: &Path, pin: &Pin, progress: impl FnMut(u64)) -> OllamaResult<()> {
    let partial = partial_path(blobs, &pin.sha256);
    let target = blobs.join(format!("sha256-{}", pin.sha256));
    download_pinned(url, &partial, &target, pin.size, &pin.sha256, &pin.path, progress)
}

/// Download `url` to `target` through `partial`, resuming what `partial`
/// already holds. The file is renamed to `target` only once its size and
/// SHA-256 match; one that does not is deleted and refused.
pub(crate) fn download_pinned(url: &str, partial: &Path, target: &Path, size: u64, sha256: &str, what: &str, mut progress: impl FnMut(u64)) -> OllamaResult<()> {
    let agent = ureq::AgentBuilder::new()
        .timeout_connect(Duration::from_secs(20))
        .timeout_read(Duration::from_secs(120))
        .redirects(0)
        .user_agent(concat!("JoineryLocalAI/", env!("CARGO_PKG_VERSION")))
        .build();

    let mut attempts = 0;
    loop {
        attempts += 1;
        let have = fs::metadata(partial).map(|m| m.len()).unwrap_or(0);
        if have > size {
            let _ = fs::remove_file(partial);
            continue;
        }
        if have < size {
            match fetch_range(&agent, url, partial, have, size, &mut progress) {
                Ok(()) => {}
                Err(e) if attempts < 6 => {
                    std::thread::sleep(Duration::from_secs(5 * attempts));
                    let _ = e;
                    continue;
                }
                Err(e) => return Err(e),
            }
        }
        // Whole: check it against the pin before Ollama may see it.
        let digest = sha256_file(partial)?;
        if digest != sha256 {
            let _ = fs::remove_file(partial);
            if attempts < 3 {
                continue;
            }
            return Err(OllamaError(format!("{what} did not match its pinned checksum and was deleted; the download is refused")));
        }
        fs::rename(partial, target).map_err(|e| OllamaError(format!("putting {what} in place: {e}")))?;
        return Ok(());
    }
}

fn fetch_range(agent: &ureq::Agent, url: &str, partial: &Path, from: u64, size: u64, progress: &mut impl FnMut(u64)) -> OllamaResult<()> {
    // Hugging Face and GitHub answer a file with a redirect to their CDN; the
    // range goes to where it lands.
    let mut location = url.to_string();
    let mut resp = None;
    for _ in 0..6 {
        let r = agent.get(&location).set("Range", &format!("bytes={from}-")).call();
        match r {
            Ok(rsp) if (300..400).contains(&rsp.status()) => {
                let next = rsp.header("location").ok_or_else(|| OllamaError("a redirect named nowhere".into()))?;
                location = if next.starts_with("http") { next.to_string() } else { format!("https://huggingface.co{next}") };
            }
            Ok(rsp) => {
                resp = Some(rsp);
                break;
            }
            Err(ureq::Error::Status(416, _)) if from == size => return Ok(()),
            Err(e) => return Err(OllamaError(format!("downloading: {e}"))),
        }
    }
    let resp = resp.ok_or_else(|| OllamaError("too many redirects".into()))?;
    let restart = resp.status() == 200; // the server ignored the range
    let mut file = if restart || from == 0 {
        File::create(partial)
    } else {
        OpenOptions::new().append(true).open(partial)
    }
    .map_err(|e| OllamaError(format!("writing the download: {e}")))?;
    let mut have = if restart { 0 } else { from };
    let mut reader = resp.into_reader();
    let mut buf = vec![0u8; 1 << 20];
    let mut since = 0u64;
    loop {
        let n = reader.read(&mut buf).map_err(|e| OllamaError(format!("downloading: {e}")))?;
        if n == 0 {
            break;
        }
        file.write_all(&buf[..n]).map_err(|e| OllamaError(format!("writing the download: {e}")))?;
        have += n as u64;
        since += n as u64;
        if since >= 64 << 20 {
            since = 0;
            progress(have);
        }
        if have > size {
            break;
        }
    }
    file.sync_all().ok();
    progress(have);
    if have < size {
        return Err(OllamaError("the download stopped early".into()));
    }
    Ok(())
}

pub(crate) fn sha256_file(path: &Path) -> OllamaResult<String> {
    let mut f = File::open(path).map_err(|e| OllamaError(format!("reading the download: {e}")))?;
    let mut ctx = Context::new(&SHA256);
    let mut buf = vec![0u8; 4 << 20];
    loop {
        let n = f.read(&mut buf).map_err(|e| OllamaError(format!("reading the download: {e}")))?;
        if n == 0 {
            break;
        }
        ctx.update(&buf[..n]);
    }
    Ok(ctx.finish().as_ref().iter().map(|b| format!("{b:02x}")).collect())
}

pub(crate) fn ensure_disk(dir: &Path, needed: u64) -> OllamaResult<()> {
    if needed == 0 {
        return Ok(());
    }
    if let Some(free) = crate::host::free_bytes(dir) {
        if free < needed + DISK_MARGIN_BYTES {
            return Err(OllamaError(format!(
                "Not enough free disk space: {} GB more is needed and {} GB is free.",
                (needed + DISK_MARGIN_BYTES).div_ceil(1_000_000_000),
                free / 1_000_000_000
            )));
        }
    }
    Ok(())
}

fn gb_of(done: u64, total: u64) -> String {
    format!("{:.1} of {:.1} GB", done as f64 / 1e9, total as f64 / 1e9)
}

#[cfg(test)]
pub(crate) mod tests {
    use super::*;

    #[test]
    fn a_download_is_told_in_tenths_of_a_gigabyte() {
        assert_eq!(gb_of(0, 4_336_000_000), "0.0 of 4.3 GB");
        assert_eq!(gb_of(986_833_312, 4_336_000_000), "1.0 of 4.3 GB");
    }

    #[test]
    fn a_pin_must_be_complete() {
        let src = serde_json::json!({"files": [{"path": "a.gguf", "size": 3, "sha256": "zz"}]});
        assert!(pins(&src, None).is_err());
        let src = serde_json::json!({"files": [{"path": "../a.gguf", "size": 3, "sha256": "a".repeat(64)}]});
        assert!(pins(&src, None).is_err());
        let src = serde_json::json!({"files": [{"path": "d/a.gguf", "size": 3, "sha256": "A".repeat(64)}]});
        assert_eq!(pins(&src, None).unwrap()[0].sha256, "a".repeat(64));
    }

    #[test]
    fn a_small_card_leaves_out_the_file_marked_for_it() {
        let src = serde_json::json!({"files": [
            {"path": "model.gguf", "size": 3, "sha256": "a".repeat(64)},
            {"path": "mmproj.gguf", "size": 3, "sha256": "b".repeat(64), "skip_if_gpu_memory_gb_at_most": 8}
        ]});
        let names = |g| pins(&src, g).unwrap().into_iter().map(|p| p.path).collect::<Vec<_>>();
        assert_eq!(names(Some(8)), ["model.gguf"]);
        assert_eq!(names(Some(4)), ["model.gguf"]);
        assert_eq!(names(Some(12)), ["model.gguf", "mmproj.gguf"]);
        assert_eq!(names(None), ["model.gguf", "mmproj.gguf"], "a Mac has no separate card and keeps it");
    }

    #[test]
    fn a_helper_model_is_told_apart_from_the_model() {
        let src = serde_json::json!({"files": [
            {"path": "model.gguf", "size": 3, "sha256": "a".repeat(64)},
            {"path": "helper.gguf", "size": 3, "sha256": "b".repeat(64), "role": "draft"}
        ]});
        assert_eq!(pins(&src, None).unwrap().into_iter().map(|p| p.draft).collect::<Vec<_>>(), [false, true]);
    }

    /// A file server on loopback that honours Range, cuts the first answer
    /// off halfway, and redirects /redirect to /file as the Hugging Face CDN does.
    pub(crate) fn serve(body: Vec<u8>) -> String {
        use std::io::{BufRead, BufReader};
        use std::net::TcpListener;
        let listener = TcpListener::bind("127.0.0.1:0").unwrap();
        let addr = listener.local_addr().unwrap();
        std::thread::spawn(move || {
            let mut served = 0;
            for stream in listener.incoming() {
                let Ok(mut stream) = stream else { continue };
                let mut reader = BufReader::new(stream.try_clone().unwrap());
                let mut first = String::new();
                reader.read_line(&mut first).unwrap();
                let mut from = 0usize;
                loop {
                    let mut h = String::new();
                    if reader.read_line(&mut h).unwrap() == 0 || h == "\r\n" {
                        break;
                    }
                    if let Some(r) = h.to_ascii_lowercase().strip_prefix("range: bytes=") {
                        from = r.trim().trim_end_matches('-').parse().unwrap_or(0);
                    }
                }
                if first.contains("/redirect") {
                    let _ = write!(stream, "HTTP/1.1 302 Found\r\nLocation: http://{addr}/file\r\nContent-Length: 0\r\n\r\n");
                    continue;
                }
                served += 1;
                let part = &body[from..];
                let _ = write!(stream, "HTTP/1.1 206 Partial Content\r\nContent-Length: {}\r\n\r\n", part.len());
                if served == 1 {
                    let _ = stream.write_all(&part[..part.len() / 2]);
                    continue; // dropped: the download must resume
                }
                let _ = stream.write_all(part);
            }
        });
        format!("http://{addr}/redirect")
    }

    pub(crate) fn sha_of(b: &[u8]) -> String {
        ring::digest::digest(&SHA256, b).as_ref().iter().map(|x| format!("{x:02x}")).collect()
    }

    #[test]
    fn a_download_resumes_and_is_put_in_place_only_when_it_matches() {
        let body: Vec<u8> = (0..3_000_000u32).map(|i| (i % 251) as u8).collect();
        let dir = std::env::temp_dir().join(format!("jla-dl-{}", std::process::id()));
        let _ = fs::remove_dir_all(&dir);
        fs::create_dir_all(&dir).unwrap();
        let url = serve(body.clone());
        let pin = Pin { path: "x.gguf".into(), size: body.len() as u64, sha256: sha_of(&body), draft: false };
        download_blob(&url, &dir, &pin, |_| {}).unwrap();
        let placed = dir.join(format!("sha256-{}", pin.sha256));
        assert_eq!(fs::read(&placed).unwrap(), body, "the whole file is in place under its digest");
        assert!(!partial_path(&dir, &pin.sha256).exists(), "no partial is left");

        let wrong = Pin { path: "y.gguf".into(), size: body.len() as u64, sha256: "0".repeat(64), draft: false };
        let url = serve(body.clone());
        let e = download_blob(&url, &dir, &wrong, |_| {}).unwrap_err();
        assert!(e.0.contains("did not match its pinned checksum"), "{}", e.0);
        assert!(!dir.join(format!("sha256-{}", wrong.sha256)).exists(), "a file that does not match is never put in place");
        assert!(!partial_path(&dir, &wrong.sha256).exists(), "and is deleted");
        fs::remove_dir_all(&dir).unwrap();
    }

    #[test]
    fn a_file_is_hashed_as_sha256() {
        let dir = std::env::temp_dir().join(format!("jla-hash-{}", std::process::id()));
        fs::create_dir_all(&dir).unwrap();
        let p = dir.join("x");
        fs::write(&p, b"abc").unwrap();
        assert_eq!(sha256_file(&p).unwrap(), "ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad");
        fs::remove_dir_all(&dir).unwrap();
    }
}
