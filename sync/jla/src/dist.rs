//! The programs that run a model, downloaded by the app rather than shipped in
//! its installer: Ollama on every computer, and Splash on a Mac it helps.
//!
//! They are the bulk of what the app needs (200 MB and 140 MB on a Mac, 1.8 GB
//! on Windows, whose Ollama carries the NVIDIA libraries), and most Macs never
//! use Splash. So the installers stay small and an update of the app fetches
//! only what changed. Each pin (version, address, size, SHA-256) is compiled
//! in, so a program changes version only with a release of the app. Ollama alone
//! may also be a newer one the person asked for (`update`), trusted by its
//! publisher's signature.
//!
//! The archive is downloaded beside the app's folder with resume, checked
//! against the pin, unpacked by the system's own `tar` into a temporary folder,
//! and that folder is renamed into place (`ollama-<version>`), so a
//! half-unpacked copy is never run. When its publisher does not give the pinned
//! file, the copy getjoinery.com keeps is asked for, and held to the same pin:
//! where a file came from is never what makes it trusted. Once the new version
//! is there, older copies are removed.
//!
//! The Mac's installer build names these files for the publishing site, which
//! serves the spare copies (sync/packaging/macos-localai/build.sh reads the
//! pins from here).

use crate::model::{download_pinned, ensure_disk, Progress};
use crate::ollama::{OllamaError, OllamaResult};
use crate::update::{newer, Release};
use std::fs;
use std::path::{Path, PathBuf};

/// One pinned build of a program.
#[derive(Debug, Clone)]
pub struct Dist {
    pub name: &'static str,
    /// What its folder and its archive begin with, before a dash.
    pub key: &'static str,
    pub version: &'static str,
    /// The archive's name here and where the spare copy is.
    pub file: &'static str,
    pub url: &'static str,
    /// The same file on getjoinery.com, where one is kept.
    pub spare: Option<&'static str>,
    pub size: u64,
    pub sha256: &'static str,
    /// Room the unpacked copy takes.
    pub unpacked: u64,
    /// The program to start, inside the unpacked folder.
    pub program: &'static str,
    /// The archive holds everything in one folder of its own, which is left out.
    pub in_a_folder: bool,
}

/// The Ollama this app runs on Windows.
pub static OLLAMA_WINDOWS: Dist = Dist {
    name: "Ollama",
    key: "ollama",
    version: "0.40.26",
    file: "ollama-windows-amd64-0.40.26.zip",
    url: "https://github.com/ollama/ollama/releases/download/v0.40.26/ollama-windows-amd64.zip",
    spare: None,
    size: 1_812_044_673,
    sha256: "29af00634c3e9122d0c48bc4973b96b5a1fd62ce359b0a25043c36c522bfc891",
    unpacked: 2_750_000_000,
    program: "ollama.exe",
    in_a_folder: false,
};

/// The Ollama it runs on a Mac.
pub static OLLAMA_MACOS: Dist = Dist {
    name: "Ollama",
    key: "ollama",
    version: "0.40.26",
    file: "ollama-darwin-0.40.26.tgz",
    url: "https://github.com/ollama/ollama/releases/download/v0.40.26/ollama-darwin.tgz",
    spare: Some("https://getjoinery.com/static_files/local_ai/ollama-darwin-0.40.26.tgz"),
    size: 199_141_603,
    sha256: "9398294c675959cbe0e01aa87682dc01efd36a38d307eaa7ce1ba4bae040ab3c",
    unpacked: 680_000_000,
    program: "ollama",
    in_a_folder: false,
};

/// The Splash it runs on an M1 or M2 Mac. What `splash::PLANS` says was measured
/// with this version: change the two together.
pub static SPLASH: Dist = Dist {
    name: "Splash",
    key: "splash",
    version: "1.9.3-m1",
    file: "splash-1.9.3-m1.tgz",
    url: "https://github.com/paperniuk/splash/releases/download/1.9.3-m1/splash-1.9.3-m1-arm64-macos26.tar.gz",
    spare: Some("https://getjoinery.com/static_files/local_ai/splash-1.9.3-m1.tgz"),
    size: 143_975_664,
    sha256: "4d994c86bee07d3c5ab2481515ad6cadb92d50bb63c21f5c4e3400c6a68b54e4",
    unpacked: 495_000_000,
    program: "python/bin/python3",
    in_a_folder: true,
};

/// The pinned Ollama for this computer, where the app knows one.
pub fn ollama() -> Option<&'static Dist> {
    if cfg!(all(windows, target_arch = "x86_64")) {
        Some(&OLLAMA_WINDOWS)
    } else if cfg!(all(target_os = "macos", target_arch = "aarch64")) {
        Some(&OLLAMA_MACOS)
    } else {
        None
    }
}

impl Dist {
    /// The same program at another version. Made once for each update a person
    /// asks for, and kept for as long as the app runs.
    pub fn at(&self, r: &Release) -> &'static Dist {
        let kept = |s: String| -> &'static str { Box::leak(s.into_boxed_str()) };
        Box::leak(Box::new(Dist {
            version: kept(r.version.clone()),
            file: kept(self.file.replace(self.version, &r.version)),
            url: kept(r.url.clone()),
            spare: None,
            size: r.size,
            sha256: kept(r.sha256.clone()),
            unpacked: self.unpacked / 100 * (r.size * 100 / self.size.max(1)).max(100),
            ..self.clone()
        }))
    }
}

/// The Ollama to run from `dir`: the one it was updated to (`kept`), while that
/// is newer than the pin and there; otherwise the pin.
pub fn ollama_to_run(dir: &Path, kept: Option<&str>) -> Option<&'static Dist> {
    let pin = ollama()?;
    Some(kept_or_pin(dir, kept, pin))
}

fn kept_or_pin(dir: &Path, kept: Option<&str>, pin: &'static Dist) -> &'static Dist {
    let Some(version) = kept.filter(|v| newer(v, pin.version)) else { return pin };
    let there = pin.at(&Release { version: version.into(), size: pin.size, ..Release::default() });
    if exe(dir, there).exists() { there } else { pin }
}

/// The folder a build is unpacked into.
pub fn folder(dir: &Path, d: &Dist) -> PathBuf {
    dir.join(format!("{}-{}", d.key, d.version))
}

/// The program inside it.
pub fn exe(dir: &Path, d: &Dist) -> PathBuf {
    folder(dir, d).join(d.program)
}

/// Make sure the pinned build is unpacked in `dir`, downloading it when it is
/// not. Returns the program's path.
pub fn ensure(dir: &Path, d: &Dist, progress: impl FnMut(Progress)) -> OllamaResult<PathBuf> {
    ensure_checked(dir, d, &|_| Ok(()), progress)
}

/// The same; the unpacked copy is put in place only once `check` passes it.
pub fn ensure_checked(dir: &Path, d: &Dist, check: &dyn Fn(&Path) -> Result<(), String>, mut progress: impl FnMut(Progress)) -> OllamaResult<PathBuf> {
    let program = exe(dir, d);
    if program.exists() {
        return Ok(program);
    }
    let name = d.name;
    fs::create_dir_all(dir).map_err(|e| OllamaError(format!("making the app's folder: {e}")))?;
    let archive = dir.join(d.file);
    let partial = dir.join(format!("{}.partial", d.file));

    // One a run that was cut off left whole is checked like a new one.
    if archive.exists() && crate::model::sha256_file(&archive).ok().as_deref() != Some(d.sha256) {
        let _ = fs::remove_file(&archive);
    }
    if archive.exists() {
        ensure_disk(dir, d.unpacked)?;
    } else {
        let have = fs::metadata(&partial).map(|m| m.len()).unwrap_or(0);
        ensure_disk(dir, d.size.saturating_sub(have) + d.unpacked)?;
        let detail = format!("Downloading {name}");
        progress(Progress { done: have, total: d.size, detail: detail.clone() });
        let mut from = |url: &str| {
            download_pinned(url, &partial, &archive, d.size, d.sha256, &format!("{name}'s download"), |done| {
                progress(Progress { done, total: d.size, detail: detail.clone() })
            })
        };
        // Its publisher's own failure is the one to tell when the spare fails too.
        from(d.url).or_else(|e| d.spare.and_then(|url| from(url).ok()).ok_or(e))?;
    }

    progress(Progress { done: d.size, total: d.size, detail: format!("Unpacking {name}") });
    let unpacking = dir.join(format!("{}-{}.unpacking", d.key, d.version));
    let _ = fs::remove_dir_all(&unpacking);
    fs::create_dir_all(&unpacking).map_err(|e| OllamaError(format!("unpacking {name}: {e}")))?;
    let mut tar = crate::host::command(tar_program());
    tar.arg("-xf").arg(&archive).arg("-C").arg(&unpacking);
    if d.in_a_folder {
        tar.args(["--strip-components", "1"]);
    }
    let failed = match tar.stdin(std::process::Stdio::null()).output() {
        Ok(o) if o.status.success() => None,
        Ok(o) => Some(String::from_utf8_lossy(&o.stderr).trim().chars().take(200).collect::<String>()),
        Err(e) => Some(format!("{} could not run: {e}", tar_program().display())),
    };
    let wrong = match failed {
        Some(why) => Some(format!("{name}'s download would not unpack: {why}")),
        None if !unpacking.join(d.program).exists() => Some(format!("{name}'s download did not hold the {name} program")),
        None => check(&unpacking).err().map(|why| format!("{name} {} is not known to be its publisher's: {why}", d.version)),
    };
    if let Some(why) = wrong {
        let _ = fs::remove_dir_all(&unpacking);
        // An archive that will not unpack is downloaded again next time.
        let _ = fs::remove_file(&archive);
        return Err(OllamaError(why));
    }
    let target = folder(dir, d);
    let _ = fs::remove_dir_all(&target);
    fs::rename(&unpacking, &target).map_err(|e| OllamaError(format!("putting {name} in place: {e}")))?;
    let _ = fs::remove_file(&archive);
    Ok(program)
}

/// Remove every other version of `d` in `dir`: unpacked copies, downloads and
/// leftovers. False when something would not go: Windows keeps the files of a
/// program for a moment after it ended.
pub fn remove_others(dir: &Path, d: &Dist) -> bool {
    let Ok(entries) = fs::read_dir(dir) else { return false };
    let mut all = true;
    let (keep, begins) = (folder(dir, d), format!("{}-", d.key));
    for entry in entries.flatten() {
        let path = entry.path();
        if path == keep || !entry.file_name().to_string_lossy().starts_with(&begins) {
            continue;
        }
        let gone = if path.is_dir() { fs::remove_dir_all(&path) } else { fs::remove_file(&path) };
        all &= gone.is_ok();
    }
    all
}

/// The system's own tar (bsdtar, which reads zip files too), by its full path
/// so another earlier on PATH (Git for Windows ships GNU's) is never picked.
fn tar_program() -> PathBuf {
    if cfg!(windows) {
        let root = std::env::var_os("SystemRoot").map(PathBuf::from).unwrap_or_else(|| PathBuf::from(r"C:\Windows"));
        return root.join("System32").join("tar.exe");
    }
    PathBuf::from(if cfg!(target_os = "macos") { "/usr/bin/tar" } else { "tar" })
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

    /// A pin for `body`, served on loopback.
    fn pin(version: &'static str, body: &[u8]) -> Dist {
        Dist {
            version,
            file: leak(format!("ollama-test-{version}.tgz")),
            url: leak(serve(body.to_vec())),
            spare: None,
            size: body.len() as u64,
            sha256: leak(sha_of(body)),
            unpacked: 1000,
            program: "ollama",
            ..OLLAMA_MACOS.clone()
        }
    }

    fn left(dir: &Path) -> Vec<String> {
        let mut left: Vec<String> = fs::read_dir(dir).unwrap().map(|e| e.unwrap().file_name().to_string_lossy().into_owned()).collect();
        left.sort();
        left
    }

    #[test]
    fn every_pin_is_whole_and_its_spare_copy_is_the_same_file() {
        for d in [&OLLAMA_WINDOWS, &OLLAMA_MACOS, &SPLASH] {
            assert!(d.sha256.len() == 64 && d.sha256.chars().all(|c| c.is_ascii_hexdigit() && !c.is_ascii_uppercase()), "{}", d.file);
            assert!(d.size > 0 && d.unpacked > d.size && d.url.starts_with("https://github.com/"), "{}", d.file);
            assert!(d.url.contains(d.version) && d.file.contains(d.version) && d.file.starts_with(&format!("{}-", d.key)), "{}", d.file);
            if let Some(spare) = d.spare {
                assert_eq!(spare, format!("https://getjoinery.com/static_files/local_ai/{}", d.file));
            }
        }
    }

    #[test]
    fn an_ollama_updated_to_is_run_only_while_it_is_newer_than_the_pin_and_there() {
        let dir = scratch("kept");
        let runs = |kept: Option<&str>| kept_or_pin(&dir, kept, &OLLAMA_MACOS).version;
        assert_eq!(runs(Some("0.40.30")), "0.40.26", "its folder is not there");
        for v in ["0.40.30", "0.40.9"] {
            fs::create_dir_all(dir.join(format!("ollama-{v}"))).unwrap();
            fs::write(dir.join(format!("ollama-{v}/ollama")), b"").unwrap();
        }
        assert_eq!(runs(Some("0.40.30")), "0.40.30");
        assert_eq!(runs(Some("0.40.9")), "0.40.26", "a newer app brings a newer one");
        assert_eq!((runs(None), runs(Some("../x"))), ("0.40.26", "0.40.26"));
        let at = OLLAMA_WINDOWS.at(&Release { version: "0.41.0".into(), size: 2 * OLLAMA_WINDOWS.size, ..Release::default() });
        assert_eq!((at.file, at.spare, at.program), ("ollama-windows-amd64-0.41.0.zip", None, "ollama.exe"));
        assert!(at.unpacked > OLLAMA_WINDOWS.unpacked * 19 / 10, "{}", at.unpacked);
        fs::remove_dir_all(&dir).unwrap();
    }

    #[cfg(unix)]
    #[test]
    fn a_copy_its_publisher_did_not_sign_is_never_put_in_place() {
        let dir = scratch("unsigned");
        let body = packed(&dir, &["ollama"]);
        let home = dir.join("home");
        let d = Dist { in_a_folder: true, ..pin("7.7.9", &body) };
        let e = ensure_checked(&home, &d, &|copy| if copy.join("ollama").exists() { Err("nobody signed it".into()) } else { Ok(()) }, |_| {}).unwrap_err();
        assert!(e.0.contains("not known to be its publisher's: nobody signed it"), "{}", e.0);
        assert!(left(&home).is_empty(), "{:?}", left(&home));
        fs::remove_dir_all(&dir).unwrap();
    }

    #[test]
    fn a_download_that_does_not_match_the_pin_is_refused_and_nothing_is_unpacked() {
        let dir = scratch("refuse");
        let d = Dist { sha256: leak("0".repeat(64)), ..pin("9.9.9", &b"not the pinned file".repeat(1000)) };
        let e = ensure(&dir, &d, |_| {}).unwrap_err();
        assert!(e.0.contains("did not match its pinned checksum"), "{}", e.0);
        assert!(left(&dir).is_empty(), "nothing is put in place and the bad download is deleted: {:?}", left(&dir));
        fs::remove_dir_all(&dir).unwrap();
    }

    #[test]
    fn an_archive_that_will_not_unpack_is_deleted_so_the_next_try_downloads_again() {
        // The file matches its pin but is no archive.
        let dir = scratch("bad");
        let d = pin("9.9.8", &b"pinned, but no archive".repeat(1000));
        let mut seen = Vec::new();
        assert!(ensure(&dir, &d, |p| seen.push(p.detail)).is_err());
        assert!(seen.iter().any(|s| s == "Downloading Ollama") && seen.iter().any(|s| s == "Unpacking Ollama"), "{seen:?}");
        assert!(left(&dir).is_empty(), "{:?}", left(&dir));
        fs::remove_dir_all(&dir).unwrap();
    }

    #[test]
    fn an_unpacked_copy_is_used_without_downloading() {
        let dir = scratch("present");
        let d = Dist { url: "http://127.0.0.1:9/never", ..pin("1.2.3", b"x") };
        fs::create_dir_all(folder(&dir, &d)).unwrap();
        fs::write(exe(&dir, &d), b"").unwrap();
        assert_eq!(ensure(&dir, &d, |_| panic!("nothing to report")).unwrap(), exe(&dir, &d));
        fs::remove_dir_all(&dir).unwrap();
    }

    #[test]
    fn older_copies_are_removed_and_the_rest_of_the_folder_is_kept() {
        let dir = scratch("others");
        for n in ["ollama-0.1.0", "ollama-0.2.0", "splash-1.0.0", "splash", "models"] {
            fs::create_dir_all(dir.join(n)).unwrap();
        }
        for n in ["ollama-0.1.0.zip.partial", "ollama.log", "config.json"] {
            fs::write(dir.join(n), b"x").unwrap();
        }
        assert!(remove_others(&dir, &pin("0.2.0", b"x")));
        assert_eq!(left(&dir), ["config.json", "models", "ollama-0.2.0", "ollama.log", "splash", "splash-1.0.0"]);
        fs::remove_dir_all(&dir).unwrap();
    }

    /// An archive of `top/<file>` for each file, made by the system's tar.
    #[cfg(unix)]
    fn packed(dir: &Path, files: &[&str]) -> Vec<u8> {
        use std::os::unix::fs::PermissionsExt;
        for f in files {
            let at = dir.join("top").join(f);
            fs::create_dir_all(at.parent().unwrap()).unwrap();
            fs::write(&at, b"stand-in").unwrap();
            fs::set_permissions(&at, fs::Permissions::from_mode(0o755)).unwrap();
        }
        let tgz = dir.join("made.tgz");
        assert!(std::process::Command::new(tar_program()).arg("-czf").arg(&tgz).arg("-C").arg(dir).arg("top").status().unwrap().success());
        fs::read(&tgz).unwrap()
    }

    /// The real unpacking, and the way there: the publisher gives another file
    /// and the spare copy the pinned one.
    #[cfg(unix)]
    #[test]
    fn the_spare_copy_is_used_when_the_publisher_gives_another_file() {
        use std::os::unix::fs::PermissionsExt;
        let dir = scratch("spare");
        let body = packed(&dir, &["ollama", "lib/x.dylib"]);
        let home = dir.join("home of it");
        let good = pin("7.7.7", &body);
        let d = Dist { url: leak(serve(vec![b'x'; body.len()])), spare: Some(good.url), in_a_folder: true, ..good };
        let program = ensure(&home, &d, |_| {}).unwrap();
        assert_eq!((program.clone(), fs::read(&program).unwrap()), (exe(&home, &d), b"stand-in".to_vec()));
        assert_eq!(fs::metadata(&program).unwrap().permissions().mode() & 0o777, 0o755, "it can be started");
        assert!(folder(&home, &d).join("lib/x.dylib").exists());
        assert_eq!(left(&home), ["ollama-7.7.7"], "the archive is removed once unpacked");
        fs::remove_dir_all(&dir).unwrap();
    }

    #[cfg(unix)]
    #[test]
    fn a_spare_copy_is_held_to_the_same_pin_and_so_is_an_archive_already_there() {
        let dir = scratch("held");
        let body = packed(&dir, &["ollama"]);
        let home = dir.join("home");
        fs::create_dir_all(&home).unwrap();
        let bad = || leak(serve(vec![b'x'; body.len()]));
        let d = Dist { url: bad(), spare: Some(bad()), in_a_folder: true, ..pin("7.7.8", &body) };
        fs::write(home.join(d.file), b"left by somebody").unwrap();
        let e = ensure(&home, &d, |_| {}).unwrap_err();
        assert!(e.0.contains("did not match its pinned checksum"), "{}", e.0);
        assert!(left(&home).is_empty(), "{:?}", left(&home));
        // Matches its pin, but holds no such program.
        fs::write(home.join(d.file), &body).unwrap();
        let other = Dist { program: "splash", ..d };
        assert!(ensure(&home, &other, |_| {}).unwrap_err().0.contains("did not hold the Ollama program"));
        assert!(left(&home).is_empty(), "{:?}", left(&home));
        fs::remove_dir_all(&dir).unwrap();
    }

    /// The pinned files as they are served today, downloaded whole and
    /// unpacked. Run by hand: `cargo test -p jla -- --ignored real_programs`.
    /// `JLA_REAL_SPARES=1` takes the spare copies instead, and `JLA_KEEP` names
    /// a folder to leave them in.
    #[cfg(unix)]
    #[test]
    #[ignore = "downloads 340 MB from GitHub"]
    fn the_real_programs_download_match_their_pins_and_unpack() {
        let keep = std::env::var_os("JLA_KEEP").map(PathBuf::from);
        let dir = keep.clone().unwrap_or_else(|| scratch("real"));
        for d in [&OLLAMA_MACOS, &SPLASH] {
            let spares = std::env::var_os("JLA_REAL_SPARES").is_some();
            let d = Dist { url: if spares { d.spare.unwrap() } else { d.url }, spare: None, ..d.clone() };
            let program = ensure(&dir, &d, |_| {}).unwrap_or_else(|e| panic!("{}: {e}", d.file));
            assert!(program.exists());
        }
        assert_eq!(left(&dir), ["ollama-0.40.26", "splash-1.9.3-m1"]);
        if keep.is_none() {
            fs::remove_dir_all(&dir).unwrap();
        }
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
        let d = Dist { file: "ollama-test-7.7.7.zip", program: "ollama.exe", ..pin("7.7.7", &body) };
        let home = dir.join("home");
        let program = ensure(&home, &d, |_| {}).unwrap();
        assert_eq!(program, exe(&home, &d));
        assert_eq!(fs::read(&program).unwrap(), b"stand-in");
        assert!(folder(&home, &d).join("lib").join("x.dll").exists());
        assert!(!home.join(d.file).exists(), "the zip is removed once unpacked");
        fs::remove_dir_all(&dir).unwrap();
    }
}
