//! Windows: the app's own Ollama, downloaded by the app rather than shipped in
//! its installer (specs/joinery_local_ai_windows.md W6).
//!
//! Ollama's Windows build carries the NVIDIA libraries and is 1.7 GB, so the
//! installer stays small and the app fetches it once the site has named a
//! model for this PC. The pin (version, address, size, SHA-256) is compiled
//! in, so Ollama changes version only with an app release.
//!
//! The zip is downloaded beside the app's folder with resume, checked against
//! the pin, unpacked by Windows' own `tar.exe` into a temporary folder, and
//! that folder is renamed into place (`ollama-<version>`), so a half-unpacked
//! copy is never run. Once the new version runs, older copies are removed.

use crate::model::{download_pinned, ensure_disk, Progress};
use crate::ollama::{OllamaError, OllamaResult};
use std::fs;
use std::path::{Path, PathBuf};

/// One pinned Ollama build.
#[derive(Debug, Clone)]
pub struct Dist {
    pub version: &'static str,
    pub url: &'static str,
    pub size: u64,
    pub sha256: &'static str,
}

/// The Ollama this app runs on Windows.
pub const PINNED: Dist = Dist {
    version: "0.40.21",
    url: "https://github.com/ollama/ollama/releases/download/v0.40.21/ollama-windows-amd64.zip",
    size: 1_742_541_101,
    sha256: "fa72024c5efea1161a595d09838e045f2a100feb8ab0c01f4d5b3c9d92c64130",
};

/// Room the unpacked copy takes beyond the zip (2.4 GB for 0.40.21).
const UNPACKED_FACTOR_PERCENT: u64 = 150;

const PREFIX: &str = "ollama-";

/// The pinned Ollama for this platform, where the app downloads one.
pub fn for_this_platform() -> Option<&'static Dist> {
    cfg!(all(windows, target_arch = "x86_64")).then_some(&PINNED)
}

/// The folder a build is unpacked into.
pub fn folder(dir: &Path, d: &Dist) -> PathBuf {
    dir.join(format!("{PREFIX}{}", d.version))
}

/// The program inside it.
pub fn exe(dir: &Path, d: &Dist) -> PathBuf {
    folder(dir, d).join(if cfg!(windows) { "ollama.exe" } else { "ollama" })
}

/// Make sure the pinned build is unpacked in `dir`, downloading it when it is
/// not. Returns the program's path.
pub fn ensure(dir: &Path, d: &Dist, mut progress: impl FnMut(Progress)) -> OllamaResult<PathBuf> {
    let program = exe(dir, d);
    if program.exists() {
        return Ok(program);
    }
    fs::create_dir_all(dir).map_err(|e| OllamaError(format!("making the app's folder: {e}")))?;
    let zip = dir.join(format!("{PREFIX}{}.zip", d.version));
    let partial = dir.join(format!("{PREFIX}{}.zip.partial", d.version));

    if !zip.exists() {
        let have = fs::metadata(&partial).map(|m| m.len()).unwrap_or(0);
        ensure_disk(dir, d.size.saturating_sub(have) + d.size * UNPACKED_FACTOR_PERCENT / 100)?;
        let total = d.size;
        progress(Progress { done: have, total, detail: "Downloading Ollama".into() });
        download_pinned(d.url, &partial, &zip, d.size, d.sha256, "Ollama's download", |done| {
            progress(Progress { done, total, detail: "Downloading Ollama".into() })
        })?;
    } else {
        ensure_disk(dir, d.size * UNPACKED_FACTOR_PERCENT / 100)?;
    }

    progress(Progress { done: d.size, total: d.size, detail: "Unpacking Ollama".into() });
    let unpacking = dir.join(format!("{PREFIX}{}.unpacking", d.version));
    let _ = fs::remove_dir_all(&unpacking);
    fs::create_dir_all(&unpacking).map_err(|e| OllamaError(format!("unpacking Ollama: {e}")))?;
    let out = crate::host::command(tar_program())
        .arg("-xf")
        .arg(&zip)
        .arg("-C")
        .arg(&unpacking)
        .stdin(std::process::Stdio::null())
        .output();
    let failed = match &out {
        Ok(o) if o.status.success() => None,
        Ok(o) => Some(String::from_utf8_lossy(&o.stderr).trim().chars().take(200).collect::<String>()),
        Err(e) => Some(format!("{} could not run: {e}", tar_program().display())),
    };
    if let Some(why) = failed {
        let _ = fs::remove_dir_all(&unpacking);
        // A zip that will not unpack is downloaded again next time.
        let _ = fs::remove_file(&zip);
        return Err(OllamaError(format!("Ollama's download would not unpack: {why}")));
    }
    // The program sits at the top of the zip.
    let inner = unpacking.join(program.file_name().unwrap_or_default());
    if !inner.exists() {
        let _ = fs::remove_dir_all(&unpacking);
        let _ = fs::remove_file(&zip);
        return Err(OllamaError("Ollama's download did not hold the Ollama program".into()));
    }
    let target = folder(dir, d);
    let _ = fs::remove_dir_all(&target);
    fs::rename(&unpacking, &target).map_err(|e| OllamaError(format!("putting Ollama in place: {e}")))?;
    let _ = fs::remove_file(&zip);
    Ok(program)
}

/// Remove every other unpacked Ollama, download and leftover in `dir`,
/// keeping only `keep` (the folder of the copy now running).
pub fn remove_others(dir: &Path, keep: &Path) {
    let Ok(entries) = fs::read_dir(dir) else { return };
    let keep_name = keep.file_name().map(|n| n.to_os_string());
    for entry in entries.flatten() {
        let name = entry.file_name();
        if Some(&name) == keep_name.as_ref() {
            continue;
        }
        let text = name.to_string_lossy();
        if !text.starts_with(PREFIX) {
            continue;
        }
        let path = entry.path();
        if path.is_dir() {
            let _ = fs::remove_dir_all(&path);
        } else {
            let _ = fs::remove_file(&path);
        }
    }
}

/// Windows' own tar (bsdtar, which reads zip files), by its full path so a
/// GNU tar earlier on PATH (Git for Windows ships one) is never picked.
fn tar_program() -> PathBuf {
    if cfg!(windows) {
        let root = std::env::var_os("SystemRoot").map(PathBuf::from).unwrap_or_else(|| PathBuf::from(r"C:\Windows"));
        return root.join("System32").join("tar.exe");
    }
    PathBuf::from("bsdtar")
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::model::tests::{serve, sha_of};

    fn scratch(name: &str) -> PathBuf {
        let d = std::env::temp_dir().join(format!("jla-dist-{name}-{}", std::process::id()));
        let _ = fs::remove_dir_all(&d);
        fs::create_dir_all(&d).unwrap();
        d
    }

    fn leak(s: String) -> &'static str {
        Box::leak(s.into_boxed_str())
    }

    #[test]
    fn a_download_that_does_not_match_the_pin_is_refused_and_nothing_is_unpacked() {
        let dir = scratch("refuse");
        let body = b"not the pinned file".repeat(1000);
        let d = Dist { version: "9.9.9", url: leak(serve(body.clone())), size: body.len() as u64, sha256: leak("0".repeat(64)) };
        let e = ensure(&dir, &d, |_| {}).unwrap_err();
        assert!(e.0.contains("did not match its pinned checksum"), "{}", e.0);
        assert!(!folder(&dir, &d).exists(), "nothing is put in place");
        assert!(!dir.join("ollama-9.9.9.zip").exists() && !dir.join("ollama-9.9.9.zip.partial").exists(), "the bad download is deleted");
        fs::remove_dir_all(&dir).unwrap();
    }

    #[test]
    fn a_zip_that_will_not_unpack_is_deleted_so_the_next_try_downloads_again() {
        // The file matches its pin but is no zip: the unpack step fails (or,
        // with no bsdtar on this machine, cannot run) and nothing is kept.
        let dir = scratch("badzip");
        let body = b"pinned, but not a zip".repeat(1000);
        let sha = sha_of(&body);
        let d = Dist { version: "9.9.8", url: leak(serve(body.clone())), size: body.len() as u64, sha256: leak(sha) };
        let mut seen = Vec::new();
        assert!(ensure(&dir, &d, |p| seen.push(p.detail)).is_err());
        assert!(seen.iter().any(|s| s == "Downloading Ollama") && seen.iter().any(|s| s == "Unpacking Ollama"), "{seen:?}");
        assert!(!folder(&dir, &d).exists());
        assert!(!dir.join("ollama-9.9.8.unpacking").exists(), "the half-unpacked folder is removed");
        fs::remove_dir_all(&dir).unwrap();
    }

    #[test]
    fn an_unpacked_copy_is_used_without_downloading() {
        let dir = scratch("present");
        let d = Dist { version: "1.2.3", url: "http://127.0.0.1:9/never", size: 1, sha256: "x" };
        fs::create_dir_all(folder(&dir, &d)).unwrap();
        fs::write(exe(&dir, &d), b"").unwrap();
        assert_eq!(ensure(&dir, &d, |_| panic!("nothing to report")).unwrap(), exe(&dir, &d));
        fs::remove_dir_all(&dir).unwrap();
    }

    #[test]
    fn older_copies_are_removed_and_the_rest_of_the_folder_is_kept() {
        let dir = scratch("others");
        for n in ["ollama-0.1.0", "ollama-0.2.0", "models"] {
            fs::create_dir_all(dir.join(n)).unwrap();
        }
        fs::write(dir.join("ollama-0.1.0.zip.partial"), b"x").unwrap();
        fs::write(dir.join("config.json"), b"{}").unwrap();
        remove_others(&dir, &dir.join("ollama-0.2.0"));
        let mut left: Vec<String> = fs::read_dir(&dir).unwrap().map(|e| e.unwrap().file_name().to_string_lossy().into_owned()).collect();
        left.sort();
        assert_eq!(left, ["config.json", "models", "ollama-0.2.0"]);
        fs::remove_dir_all(&dir).unwrap();
    }

    /// The real unpacking, with Windows' own tar, of a zip built by
    /// PowerShell's Compress-Archive.
    #[cfg(windows)]
    #[test]
    fn windows_tar_unpacks_the_zip_into_place() {
        let dir = scratch("unpack");
        let src = dir.join("src");
        fs::create_dir_all(src.join("lib")).unwrap();
        fs::write(src.join("ollama.exe"), b"stand-in").unwrap();
        fs::write(src.join("lib").join("x.dll"), b"x").unwrap();
        let zip = dir.join("made.zip");
        let ok = std::process::Command::new("powershell")
            .args(["-NoProfile", "-Command", &format!("Compress-Archive -Path '{}\\*' -DestinationPath '{}'", src.display(), zip.display())])
            .status()
            .unwrap()
            .success();
        assert!(ok);
        let body = fs::read(&zip).unwrap();
        let d = Dist { version: "7.7.7", url: leak(serve(body.clone())), size: body.len() as u64, sha256: leak(sha_of(&body)) };
        let home = dir.join("home");
        let program = ensure(&home, &d, |_| {}).unwrap();
        assert_eq!(program, exe(&home, &d));
        assert_eq!(fs::read(&program).unwrap(), b"stand-in");
        assert!(folder(&home, &d).join("lib").join("x.dll").exists());
        assert!(!home.join("ollama-7.7.7.zip").exists(), "the zip is removed once unpacked");
        fs::remove_dir_all(&dir).unwrap();
    }
}
