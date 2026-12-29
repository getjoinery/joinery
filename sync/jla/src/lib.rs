//! Joinery Local AI: runs an AI on a Mac or a Windows PC its owner has
//! (specs/joinery_ai_mac_host_installer.md, specs/joinery_local_ai_windows.md),
//! for any program its owner gives the address (specs/local_ai_app_on_its_own.md)
//! and for every site it is paired with (specs/local_ai_app_several_sites.md).
//!
//! - `site`: the site's API (pairing, check-ins, the job calls)
//! - `ollama`: the app's own Ollama child and the calls made to it
//! - `dist`: downloading, checking and unpacking that Ollama, and Splash
//! - `update`: newer versions of the app and of Ollama
//!   (specs/local_ai_app_updates.md)
//! - `model`: getting the profile's model into it (Ollama pull, or pinned
//!   Hugging Face files into its blob folder)
//! - `splash`: on an M1 or M2 Mac, the faster program that answers instead of
//!   Ollama where it can (specs/local_ai_app_splash_runner.md)
//! - `profiles`: which model this computer runs when no site names one
//! - `relay`: doing one job
//! - `others`: letting programs on other computers use the AI directly
//!   (specs/local_ai_app_other_computers.md)
//! - `agent`: the loop that ties them together
//! - `face`: what the menu and the Mac's window show and offer
//! - `store`: what is kept between runs (the list of sites, their passwords)
//! - `host`: what this computer is, and keeping it awake on mains power

pub mod agent;
pub mod direct;
pub mod dist;
pub mod face;
pub mod host;
pub mod model;
pub mod ollama;
pub mod others;
pub mod profiles;
pub mod relay;
pub mod search;
pub mod site;
pub mod splash;
pub mod store;
pub mod update;

use std::fs::OpenOptions;
use std::io::{Read, Seek, SeekFrom, Write};
use std::path::{Path, PathBuf};

const LOG_LIMIT: u64 = 10_000_000;
const LOG_KEPT: u64 = 1_000_000;

/// Cut a log that has passed `LOG_LIMIT` down to its last `LOG_KEPT` bytes.
/// Ollama writes a line for every question the app asks it, several a second,
/// and runs for weeks, so this is done while the program has the file open. It
/// must have it open for appending: its next line then goes to the new end.
pub(crate) fn keep_log_short(path: &Path) {
    if std::fs::metadata(path).map(|m| m.len() <= LOG_LIMIT).unwrap_or(true) {
        return;
    }
    let cut = || -> std::io::Result<()> {
        let mut file = OpenOptions::new().read(true).write(true).open(path)?;
        file.seek(SeekFrom::End(-(LOG_KEPT as i64)))?;
        let mut kept = Vec::new();
        Read::take(&file, LOG_KEPT).read_to_end(&mut kept)?;
        let whole = kept.iter().position(|b| *b == b'\n').map_or(0, |p| p + 1);
        let mut end = OpenOptions::new().append(true).open(path)?;
        file.set_len(0)?;
        end.write_all(&kept[whole..])
    };
    let _ = cut();
}

/// The Ollama the app runs: the copy it downloads into its folder (which may
/// not be there yet), or `JLA_OLLAMA` when set.
pub fn own_ollama() -> Option<PathBuf> {
    if let Ok(p) = std::env::var("JLA_OLLAMA") {
        return Some(PathBuf::from(p));
    }
    let dir = store::Store::default_dir();
    dist::ollama_to_run(&dir, store::kept_ollama(&dir).as_deref()).map(|d| dist::exe(&dir, d))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_log_is_cut_to_its_last_lines_while_a_program_writes_it() {
        let path = std::env::temp_dir().join(format!("jla-log-{}", std::process::id()));
        let _ = std::fs::remove_file(&path);
        let mut program = OpenOptions::new().create(true).append(true).open(&path).unwrap();
        program.write_all(b"a short log\n").unwrap();
        keep_log_short(&path);
        assert_eq!(std::fs::read(&path).unwrap(), b"a short log\n", "left as it is");

        let lines: String = (0..400_000).map(|n| format!("line {n:06} of the program's log\n")).collect();
        program.write_all(lines.as_bytes()).unwrap();
        assert!(std::fs::metadata(&path).unwrap().len() > LOG_LIMIT);
        keep_log_short(&path);
        program.write_all(b"written after the cut\n").unwrap();

        let left = std::fs::read_to_string(&path).unwrap();
        let _ = std::fs::remove_file(&path);
        assert!(left.len() as u64 <= LOG_KEPT + 100 && left.len() as u64 > LOG_KEPT - 100, "{}", left.len());
        assert!(left.starts_with("line "), "whole lines only: {:?}", &left[..40]);
        assert!(left.ends_with("line 399999 of the program's log\nwritten after the cut\n"), "{:?}", &left[left.len() - 80..]);
    }
}
