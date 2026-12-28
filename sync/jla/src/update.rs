//! Newer versions of what the app installed: itself and its Ollama
//! (spec local_ai_app_updates). Splash is not looked for: its maker does
//! not sign it, so a new one comes with the app version that names it.
//!
//! `Updates` looks once a day and offers what it finds; a person, or for Ollama
//! an admin of a site, says when. Nothing installs by itself.
//!
//! **Ollama** is offered as soon as it is published. GitHub's page says which
//! version is the newest and what its file should be; what makes it trusted is
//! the publisher's own signature, which every program in the unpacked copy must
//! carry before one of them is started (`signed_by_ollama`). It is then started
//! once beside the old one (`first_start`), and the agent tries it in its place
//! and goes back to the old one when it does not work.
//!
//! **The app** is offered with a Joinery release. The release signs a list of
//! its files, the list holds the SHA-256 of the file that names the installer,
//! and that file holds the installer's. getjoinery.com hands out all three; the
//! key they are checked with is compiled in.

use crate::dist::{self, Dist};
use crate::model::{download_pinned, ensure_disk, Progress};
use crate::ollama::{Ollama, OllamaError, OllamaResult};
use crate::store::Store;
use ring::digest::{digest, SHA256};
use ring::signature::{UnparsedPublicKey, ED25519};
use serde_json::{json, Value};
use std::fs;
use std::io::Read;
use std::path::{Path, PathBuf};
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};

const OLLAMA_NEWEST: &str = "https://api.github.com/repos/ollama/ollama/releases/latest";
const OLLAMA_FILES: &str = "https://github.com/ollama/ollama/releases/download/";
/// Where the app is published. `JLA_UPDATES_FROM` names another for trying it
/// out: what comes from there is held to the same key.
const APP_FROM: &str = "https://getjoinery.com";
/// The keys Joinery releases are signed with: those in
/// maintenance_scripts/install_tools/release_keys/release, which
/// tests/unit/local_ai_app_publisher_test.php compares.
const RELEASE_KEYS: &[[u8; 32]] = &[[
    0x6f, 0x5c, 0xba, 0x66, 0x70, 0x07, 0xfe, 0xb5, 0xfd, 0x7c, 0x28, 0x51, 0xd7, 0x84, 0x3d, 0x77,
    0x8a, 0x8d, 0xc9, 0xca, 0x15, 0x94, 0x8f, 0x1e, 0x91, 0x9f, 0x9f, 0x36, 0x28, 0x87, 0x50, 0xb2,
]];
/// The publisher's Apple team, and its name on Windows' certificate.
#[cfg(target_os = "macos")]
const OLLAMA_TEAM: &str = "3MU9H2V9Y9";
#[cfg(windows)]
const OLLAMA_SIGNER: &str = "Ollama Inc.";

const FIRST_LOOK: Duration = Duration::from_secs(60);
const LOOK_EVERY: Duration = Duration::from_secs(24 * 3600);
const LOOK_AGAIN: Duration = Duration::from_secs(3600);
/// How long Later hides an offer, in seconds.
const LATER_FOR: u64 = 7 * 24 * 3600;
/// An installer that runs ends this app; one that has not by then did not work.
const INSTALL_LIMIT: Duration = Duration::from_secs(300);
/// The most an answer may hold; both are well under one.
const ANSWER_LIMIT: u64 = 8_000_000;

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum What {
    App,
    Ollama,
}

impl What {
    pub fn name(self) -> &'static str {
        match self {
            What::App => "Joinery Local AI",
            What::Ollama => "Ollama",
        }
    }

    /// Its name in a report to a site and in `config.json`.
    pub fn key(self) -> &'static str {
        match self {
            What::App => "app",
            What::Ollama => "ollama",
        }
    }
}

#[derive(Debug, Clone, PartialEq)]
pub enum OfferState {
    Offered,
    Downloading(u64),
    /// Here and checked. The new Ollama is being started once beside the old one.
    Starting,
    /// It is put to use once nothing is being answered.
    Waiting,
    Installing,
    Failed(String),
    /// It did not work, and the old one is in use.
    Undone(String),
}

impl OfferState {
    pub fn under_way(&self) -> bool {
        matches!(self, OfferState::Downloading(_) | OfferState::Starting | OfferState::Waiting | OfferState::Installing)
    }
}

/// A newer version, as the menu shows it.
#[derive(Debug, Clone, PartialEq)]
pub struct Offer {
    pub what: What,
    pub version: String,
    /// The version in use.
    pub have: String,
    pub size: u64,
    pub state: OfferState,
}

/// A published version and the file to fetch for this computer.
#[derive(Debug, Clone, Default, PartialEq)]
pub struct Release {
    pub version: String,
    pub file: String,
    pub url: String,
    pub size: u64,
    pub sha256: String,
}

/// Why a proof was not taken.
#[derive(Debug, Clone, PartialEq)]
pub enum Refused {
    /// Signed, but not with the key this app knows: the key has changed since.
    OtherKey,
    Bad(String),
}

fn parts(version: &str) -> Option<Vec<u64>> {
    let parts: Option<Vec<u64>> = version
        .split('.')
        .map(|p| (!p.is_empty() && p.len() <= 6 && p.bytes().all(|b| b.is_ascii_digit())).then(|| p.parse().ok()).flatten())
        .collect();
    parts.filter(|p| (2..=4).contains(&p.len()))
}

/// Is `a` a later version than `b`? Never, when either is not numbers with
/// dots: a trial version is not offered, and no version can name a path.
pub fn newer(a: &str, b: &str) -> bool {
    match (parts(a), parts(b)) {
        (Some(mut a), Some(mut b)) => {
            let long = a.len().max(b.len());
            a.resize(long, 0);
            b.resize(long, 0);
            a > b
        }
        _ => false,
    }
}

fn sha256_text(v: &str) -> Option<String> {
    (v.len() == 64 && v.bytes().all(|b| b.is_ascii_digit() || (b'a'..=b'f').contains(&b))).then(|| v.to_string())
}

/// The newest Ollama out of GitHub's answer. `file` is the name of the file
/// for this kind of computer.
pub fn read_ollama(answer: &Value, file: &str) -> Result<Release, String> {
    let tag = answer["tag_name"].as_str().unwrap_or_default();
    let version = tag.strip_prefix('v').filter(|v| parts(v).is_some()).ok_or("GitHub named no version of Ollama")?;
    if answer["draft"].as_bool() == Some(true) || answer["prerelease"].as_bool() == Some(true) {
        return Err(format!("Ollama {version} is not published for everybody"));
    }
    let assets = answer["assets"].as_array().map(Vec::as_slice).unwrap_or_default();
    let asset = assets.iter().find(|a| a["name"].as_str() == Some(file)).ok_or_else(|| format!("Ollama {version} has no {file}"))?;
    let url = format!("{OLLAMA_FILES}{tag}/{file}");
    let sha256 = asset["digest"].as_str().and_then(|d| d.strip_prefix("sha256:")).and_then(sha256_text);
    match (asset["browser_download_url"].as_str() == Some(url.as_str()), asset["size"].as_u64().filter(|s| *s > 0), sha256) {
        (true, Some(size), Some(sha256)) => Ok(Release { version: version.into(), file: file.into(), url, size, sha256 }),
        _ => Err(format!("GitHub's entry for Ollama {version} is not whole")),
    }
}

/// The installer a Joinery release vouches for, out of getjoinery.com's answer:
/// the release's signed list, its signature (hex) and the file that names the
/// installer.
pub fn read_proof(answer: &Value, platform: &str, keys: &[[u8; 32]], from: &str) -> Result<Release, Refused> {
    let bad = |why: &str| Refused::Bad(why.to_string());
    let text = |name: &str| answer[name].as_str().filter(|t| !t.is_empty()).ok_or_else(|| Refused::Bad(format!("the answer holds no {name}")));
    let (list, signature, pin) = (text("list")?, text("signature")?, text("pin")?);
    let signature: Option<Vec<u8>> = (signature.len() == 128 && signature.is_ascii())
        .then(|| (0..64).map(|i| u8::from_str_radix(&signature[2 * i..2 * i + 2], 16).ok()).collect())
        .flatten();
    let signature = signature.ok_or_else(|| bad("its signature is not one"))?;
    if !keys.iter().any(|key| UnparsedPublicKey::new(&ED25519, key).verify(list.as_bytes(), &signature).is_ok()) {
        return Err(Refused::OtherKey);
    }

    let (name, ending) = match platform {
        "macos" => ("local_ai_app.json", "macos-arm64.pkg"),
        "windows" => ("local_ai_app_windows.json", "windows-x64-setup.exe"),
        _ => return Err(bad("there is no app for this kind of computer")),
    };
    let line = format!("{}  public_html/plugins/joinery_ai/{name}", hex(digest(&SHA256, pin.as_bytes()).as_ref()));
    if !list.lines().any(|l| l == line) {
        return Err(bad("the release did not sign this installer"));
    }
    let pin: Value = serde_json::from_str(pin).map_err(|_| bad("the installer's entry cannot be read"))?;
    let version = pin["version"].as_str().filter(|v| parts(v).is_some()).ok_or_else(|| bad("the installer's entry names no version"))?;
    let file = format!("JoineryLocalAI-{version}-{ending}");
    match (pin["file"].as_str() == Some(file.as_str()), pin["size"].as_u64().filter(|s| *s > 0), pin["sha256"].as_str().and_then(sha256_text)) {
        (true, Some(size), Some(sha256)) => {
            Ok(Release { version: version.into(), url: format!("{from}/static_files/local_ai/{file}"), file, size, sha256 })
        }
        _ => Err(bad("the installer's entry is not whole")),
    }
}

fn hex(bytes: &[u8]) -> String {
    bytes.iter().map(|b| format!("{b:02x}")).collect()
}

fn get_json(url: &str) -> Result<Value, String> {
    let agent = ureq::AgentBuilder::new()
        .timeout_connect(Duration::from_secs(20))
        .timeout(Duration::from_secs(60))
        .user_agent(concat!("JoineryLocalAI/", env!("CARGO_PKG_VERSION")))
        .build();
    let answer = agent.get(url).call().map_err(|e| e.to_string())?;
    let mut text = String::new();
    answer.into_reader().take(ANSWER_LIMIT).read_to_string(&mut text).map_err(|e| e.to_string())?;
    serde_json::from_str(&text).map_err(|e| e.to_string())
}

fn newest_ollama() -> Result<Release, String> {
    let file = if cfg!(windows) { "ollama-windows-amd64.zip" } else { "ollama-darwin.tgz" };
    read_ollama(&get_json(OLLAMA_NEWEST)?, file)
}

fn newest_app() -> Result<Release, Refused> {
    let from = std::env::var("JLA_UPDATES_FROM").unwrap_or_else(|_| APP_FROM.into());
    let platform = crate::host::platform();
    let answer = get_json(&format!("{from}/utils/local_ai_app?proof={platform}")).map_err(Refused::Bad)?;
    read_proof(&answer, platform, RELEASE_KEYS, &from)
}

/// Every file in `folder` that a system would run or load as a program, known
/// by its first bytes. A file that could be started and is no such program (a
/// script) is an error: nobody's signature covers it.
fn programs(folder: &Path) -> Result<Vec<PathBuf>, String> {
    let mut found = Vec::new();
    let mut folders = vec![folder.to_path_buf()];
    let inside = folder.canonicalize().map_err(|e| e.to_string())?;
    while let Some(dir) = folders.pop() {
        for entry in fs::read_dir(&dir).map_err(|e| e.to_string())? {
            let path = entry.map_err(|e| e.to_string())?.path();
            let kind = fs::symlink_metadata(&path).map_err(|e| e.to_string())?;
            if kind.is_symlink() {
                // It stands for a file that is looked at under its own name.
                if !path.canonicalize().is_ok_and(|to| to.starts_with(&inside)) {
                    return Err(format!("{} leads out of its folder", path.display()));
                }
                continue;
            }
            if kind.is_dir() {
                folders.push(path);
                continue;
            }
            let mut first = Vec::new();
            fs::File::open(&path).and_then(|f| f.take(4).read_to_end(&mut first)).map_err(|e| e.to_string())?;
            #[cfg(unix)]
            let can_start = std::os::unix::fs::PermissionsExt::mode(&kind.permissions()) & 0o111 != 0;
            #[cfg(not(unix))]
            let can_start = path.extension().is_some_and(|e| ["bat", "cmd", "com", "ps1", "vbs", "js", "msi"].iter().any(|x| e.eq_ignore_ascii_case(x)));
            if is_program(&first) {
                found.push(path);
            } else if can_start || first.starts_with(b"#!") {
                return Err(format!("{} is no program anybody signs", path.display()));
            }
        }
    }
    Ok(found)
}

/// A Mac's programs and libraries (alone, or for several processors in one
/// file), or Windows'.
fn is_program(first: &[u8]) -> bool {
    const MAC: [[u8; 4]; 6] = [
        [0xcf, 0xfa, 0xed, 0xfe],
        [0xce, 0xfa, 0xed, 0xfe],
        [0xfe, 0xed, 0xfa, 0xcf],
        [0xfe, 0xed, 0xfa, 0xce],
        [0xca, 0xfe, 0xba, 0xbe],
        [0xca, 0xfe, 0xba, 0xbf],
    ];
    first.starts_with(b"MZ") || MAC.iter().any(|m| first == m)
}

/// Does every program in `folder` carry the signature of Ollama's publisher?
pub fn signed_by_ollama(folder: &Path) -> Result<(), String> {
    let programs = programs(folder)?;
    if programs.is_empty() {
        return Err("it holds no program".into());
    }
    signed(folder, &programs)
}

#[cfg(target_os = "macos")]
fn signed(_folder: &Path, programs: &[PathBuf]) -> Result<(), String> {
    let wanted = format!("=anchor apple generic and certificate leaf[subject.OU] = \"{OLLAMA_TEAM}\"");
    let out = crate::host::command("/usr/bin/codesign")
        .args(["--verify", "--strict", "-R", &wanted])
        .args(programs)
        .output()
        .map_err(|e| format!("macOS could not check it: {e}"))?;
    if out.status.success() {
        return Ok(());
    }
    Err(String::from_utf8_lossy(&out.stderr).lines().next().unwrap_or("macOS refused its signature").to_string())
}

/// Microsoft's libraries travel with Ollama, and Windows names Microsoft as the
/// signer of those it knows: a library may be theirs, a program that is started
/// may not. PowerShell finds the files once more by itself, and the two counts
/// have to agree: one it could not read is then not passed over.
#[cfg(windows)]
fn signed(folder: &Path, programs: &[PathBuf]) -> Result<(), String> {
    const CHECK: &str = "$ErrorActionPreference = 'Stop'; $n = 0; \
        Get-ChildItem -LiteralPath $env:JLA_FOLDER -Recurse -File -Force | ForEach-Object { \
            $b = New-Object byte[] 2; $f = [IO.File]::OpenRead($_.FullName); [void]$f.Read($b, 0, 2); $f.Close(); \
            if ($b[0] -eq 0x4D -and $b[1] -eq 0x5A) { \
                $s = Get-AuthenticodeSignature -LiteralPath $_.FullName; \
                $who = if ($s.SignerCertificate) { $s.SignerCertificate.GetNameInfo('SimpleName', $false) } else { 'nobody' }; \
                $theirs = $_.Extension -eq '.dll' -and $s.SignerCertificate -and ($s.SignerCertificate.SubjectName.Format($true) -split '\\r?\\n') -ccontains 'O=Microsoft Corporation'; \
                if ($s.Status -ne 'Valid' -or ($who -cne $env:JLA_SIGNER -and -not $theirs)) { 'BAD ' + $_.Name + ': ' + $s.Status + ', ' + $who; exit 1 }; \
                $n++ } }; 'GOOD ' + $n";
    let root = std::env::var_os("SystemRoot").map(PathBuf::from).unwrap_or_else(|| PathBuf::from(r"C:\Windows"));
    let out = crate::host::command(root.join(r"System32\WindowsPowerShell\v1.0\powershell.exe"))
        .args(["-NoProfile", "-NonInteractive", "-ExecutionPolicy", "Bypass", "-Command", CHECK])
        .env("JLA_FOLDER", folder)
        .env("JLA_SIGNER", OLLAMA_SIGNER)
        // Another PowerShell's modules, set by whatever started the app, would be loaded first.
        .env_remove("PSModulePath")
        .stdin(std::process::Stdio::null())
        .output()
        .map_err(|e| format!("Windows could not check it: {e}"))?;
    let said = String::from_utf8_lossy(&out.stdout).trim().to_string();
    if out.status.success() && said == format!("GOOD {}", programs.len()) {
        return Ok(());
    }
    Err(said.lines().last().filter(|l| !l.is_empty()).unwrap_or("Windows could not check its signature").to_string())
}

#[cfg(not(any(target_os = "macos", windows)))]
fn signed(_folder: &Path, _programs: &[PathBuf]) -> Result<(), String> {
    Err("this kind of computer cannot check its signature".into())
}

/// Start the app's installer, which ends this app and starts the new one.
/// `Ok(false)`: the person did not give the password.
#[cfg(target_os = "macos")]
fn install(package: &Path, sha256: &str) -> Result<bool, String> {
    // Both reach the script as arguments, never as part of its text.
    const ASK: [&str; 6] = [
        "-e",
        "on run argv",
        "-e",
        "do shell script \"/bin/bash \" & quoted form of (item 1 of argv) & \" \" & quoted form of (item 2 of argv) & \" \" & quoted form of (item 3 of argv) with administrator privileges with prompt \"Joinery Local AI wants to update itself.\"",
        "-e",
        "end run",
    ];
    let exe = std::env::current_exe().map_err(|e| e.to_string())?;
    let script = exe.parent().and_then(Path::parent).map(|c| c.join("Resources/update.sh")).filter(|s| s.exists()).ok_or("the app's own update script is missing")?;
    let out = std::process::Command::new("/usr/bin/osascript")
        .args(ASK)
        .arg(script)
        .arg(package)
        .arg(sha256)
        .output()
        .map_err(|e| e.to_string())?;
    let said = String::from_utf8_lossy(&out.stderr).trim().to_string();
    match out.status.success() {
        true => Ok(true),
        false if said.contains("(-128)") => Ok(false),
        false => Err(said.lines().last().unwrap_or("macOS did not start the installer").to_string()),
    }
}

#[cfg(windows)]
fn install(package: &Path, _sha256: &str) -> Result<bool, String> {
    crate::host::command(package).arg("/S").spawn().map(|_| true).map_err(|e| e.to_string())
}

#[cfg(not(any(target_os = "macos", windows)))]
fn install(_package: &Path, _sha256: &str) -> Result<bool, String> {
    Err("there is no installer for this kind of computer".into())
}

/// Where news comes from and what is done with it; tests stand in for each.
#[derive(Clone)]
pub struct Ways {
    pub ollama: Arc<dyn Fn() -> Result<Release, String> + Send + Sync>,
    pub app: Arc<dyn Fn() -> Result<Release, Refused> + Send + Sync>,
    pub signed: Arc<dyn Fn(&Path) -> Result<(), String> + Send + Sync>,
    pub install: Arc<dyn Fn(&Path, &str) -> Result<bool, String> + Send + Sync>,
}

impl Default for Ways {
    fn default() -> Ways {
        Ways { ollama: Arc::new(newest_ollama), app: Arc::new(newest_app), signed: Arc::new(signed_by_ollama), install: Arc::new(install) }
    }
}

#[derive(Debug, Clone)]
struct Slot {
    release: Release,
    state: OfferState,
    /// The unpacked copy, once it is here and checked.
    copy: Option<&'static Dist>,
    /// When its installer began. Not before: a person may take their time with the password.
    began: Option<Instant>,
}

#[derive(Default)]
struct Found {
    app: Option<Slot>,
    ollama: Option<Slot>,
    /// The newest app is signed with a key this one does not know.
    other_key: bool,
    looking: bool,
    next: Option<Instant>,
}

impl Found {
    fn slot(&mut self, what: What) -> &mut Option<Slot> {
        match what {
            What::App => &mut self.app,
            What::Ollama => &mut self.ollama,
        }
    }

    fn set(&mut self, what: What, state: OfferState) {
        if let Some(s) = self.slot(what) {
            s.state = state;
            s.began = None;
        }
    }
}

pub struct Updates {
    dir: PathBuf,
    /// The Ollama in use; None when it is not the app's own to change.
    ollama: Option<&'static Dist>,
    /// The app looks for itself: not one that was never installed.
    app: bool,
    found: Arc<Mutex<Found>>,
    /// The new Ollama, while it is started beside the old one.
    beside: Arc<Mutex<Option<Arc<Ollama>>>>,
    pub(crate) ways: Ways,
}

impl Updates {
    pub fn new(dir: &Path, ollama: Option<&'static Dist>, app: bool) -> Updates {
        let found = Found { next: Some(Instant::now() + FIRST_LOOK), ..Found::default() };
        Updates { dir: dir.to_path_buf(), ollama, app, found: Arc::new(Mutex::new(found)), beside: Arc::default(), ways: Ways::default() }
    }

    /// Look when it is time to, on a thread of its own. `refused` is the Ollama
    /// that did not work here.
    pub fn tend(&self, refused: Option<String>) {
        let mut found = self.found.lock().unwrap();
        // An installer that ran would have ended this app.
        if found.app.as_ref().is_some_and(|s| s.began.is_some_and(|t| t.elapsed() > INSTALL_LIMIT)) {
            found.set(What::App, OfferState::Failed("the installer did not finish".into()));
        }
        if found.looking || (self.ollama.is_none() && !self.app) || found.next.is_some_and(|t| Instant::now() < t) {
            return;
        }
        found.looking = true;
        drop(found);
        // Not before it has one: a new installation is fetching its first.
        let ollama = self.ollama.filter(|d| dist::exe(&self.dir, d).exists());
        let (ways, shared, app) = (self.ways.clone(), self.found.clone(), self.app);
        std::thread::spawn(move || {
            let newest = ollama.map(|_| (ways.ollama)());
            let own = app.then(|| (ways.app)());
            let mut found = shared.lock().unwrap();
            let failed = matches!(newest, Some(Err(_))) || matches!(own, Some(Err(Refused::Bad(_))));
            if let (Some(have), Some(Ok(r))) = (ollama, newest) {
                let wanted = newer(&r.version, have.version) && refused.as_deref() != Some(r.version.as_str());
                take_in(&mut found, What::Ollama, r, wanted);
            }
            match own {
                Some(Ok(r)) => {
                    found.other_key = false;
                    let wanted = newer(&r.version, env!("CARGO_PKG_VERSION"));
                    take_in(&mut found, What::App, r, wanted);
                }
                Some(Err(Refused::OtherKey)) => found.other_key = true,
                _ => {}
            }
            found.looking = false;
            found.next = Some(Instant::now() + if failed { LOOK_AGAIN } else { LOOK_EVERY });
        });
    }

    /// Everything found, hidden or not.
    pub fn all(&self) -> Vec<Offer> {
        let found = self.found.lock().unwrap();
        let offer = |what, have: &str, s: &Option<Slot>| {
            // A look may end just after what it found was put to use.
            s.as_ref().filter(|s| newer(&s.release.version, have)).map(|s| Offer { what, version: s.release.version.clone(), have: have.into(), size: s.release.size, state: s.state.clone() })
        };
        let ollama = self.ollama.and_then(|d| offer(What::Ollama, d.version, &found.ollama));
        offer(What::App, env!("CARGO_PKG_VERSION"), &found.app).into_iter().chain(ollama).collect()
    }

    /// What the menu shows: not what the person put off.
    pub fn shown(&self, store: &Store) -> Vec<Offer> {
        self.all().into_iter().filter(|o| o.state.under_way() || !store.is_put_off(o.what.key(), &o.version, now())).collect()
    }

    /// The Ollama in use, when it is the app's own.
    pub fn ollama(&self) -> Option<&'static Dist> {
        self.ollama
    }

    /// This one is in use from now on.
    pub fn uses_ollama(&mut self, d: &'static Dist) {
        self.ollama = Some(d);
    }

    /// Is a newer Ollama being fetched or tried?
    pub fn changing_ollama(&self) -> bool {
        self.found.lock().unwrap().ollama.as_ref().is_some_and(|s| s.state.under_way())
    }

    /// The newest app is signed with a key this one does not know.
    pub fn other_key(&self) -> bool {
        self.found.lock().unwrap().other_key
    }

    /// What a site is told is on offer.
    pub fn report(&self) -> Value {
        let word = |s: &OfferState| match s {
            OfferState::Offered => "offered",
            OfferState::Downloading(_) | OfferState::Starting | OfferState::Waiting | OfferState::Installing => "updating",
            OfferState::Failed(_) => "failed",
            OfferState::Undone(_) => "undone",
        };
        self.all().iter().map(|o| json!({"name": o.what.key(), "version": o.version, "state": word(&o.state)})).collect()
    }

    pub fn put_off(&self, store: &Store, what: What) {
        if let Some(o) = self.all().into_iter().find(|o| o.what == what) {
            store.put_off(what.key(), &o.version, now() + LATER_FOR);
        }
    }

    /// Fetch and check it. `version` is what whoever pressed Update saw: a newer
    /// one found since is not taken for it. False when it is not on offer.
    pub fn start(&self, what: What, version: &str) -> bool {
        let mut found = self.found.lock().unwrap();
        let Some(slot) = found.slot(what).as_mut().filter(|s| s.release.version == version && matches!(s.state, OfferState::Offered | OfferState::Failed(_))) else {
            return false;
        };
        slot.state = OfferState::Downloading(0);
        let release = slot.release.clone();
        drop(found);
        let (shared, dir, pin, signed) = (self.found.clone(), self.dir.clone(), self.ollama, self.ways.signed.clone());
        let beside = self.beside.clone();
        std::thread::spawn(move || {
            let progress_to = shared.clone();
            let progress = move |p: Progress| progress_to.lock().unwrap().set(what, OfferState::Downloading(p.percent()));
            let done = match (what, pin) {
                (What::Ollama, Some(pin)) => {
                    let new = pin.at(&release);
                    match dist::ensure_checked(&dir, new, &*signed, progress) {
                        Ok(exe) => {
                            shared.lock().unwrap().set(what, OfferState::Starting);
                            first_start(&dir, new, exe, &beside).map(|_| Some(new))
                        }
                        Err(e) => Err(Ended::Failed(e)),
                    }
                }
                (What::Ollama, None) => Err(Ended::Failed(OllamaError("this Ollama is not the app's own".into()))),
                (What::App, _) => fetch_app(&dir, &release, progress).map(|_| None).map_err(Ended::Failed),
            };
            let mut found = shared.lock().unwrap();
            match done {
                Ok(copy) => {
                    found.set(what, OfferState::Waiting);
                    if let Some(s) = found.slot(what) {
                        s.copy = copy;
                    }
                }
                Err(Ended::Failed(e)) => found.set(what, OfferState::Failed(e.0)),
                Err(Ended::Undone(e)) => found.set(what, OfferState::Undone(e.0)),
            }
        });
        true
    }

    /// The Ollama to turn to, once it is here.
    pub fn waiting_ollama(&self) -> Option<&'static Dist> {
        self.found.lock().unwrap().ollama.as_ref().filter(|s| s.state == OfferState::Waiting).and_then(|s| s.copy)
    }

    /// The Ollama that did not work here, until it was made sure of that it is
    /// not offered again.
    pub fn undone_ollama(&self) -> Option<String> {
        self.found.lock().unwrap().ollama.as_ref().filter(|s| matches!(s.state, OfferState::Undone(_))).map(|s| s.release.version.clone())
    }

    /// The app is closing.
    pub fn stop(&self) {
        if let Some(o) = self.beside.lock().unwrap().take() {
            o.stop();
        }
    }

    /// It is being tried.
    pub fn trying_ollama(&self) {
        self.found.lock().unwrap().set(What::Ollama, OfferState::Installing);
    }

    /// How that went.
    pub fn tried_ollama(&mut self, new: &'static Dist, tried: OllamaResult<()>) {
        let mut found = self.found.lock().unwrap();
        match tried {
            Ok(()) => {
                self.ollama = Some(new);
                found.ollama = None;
            }
            Err(e) => found.set(What::Ollama, OfferState::Undone(e.0)),
        }
    }

    /// Run the app's installer once it is here. On a Mac it waits for the
    /// person's password, so on a thread of its own.
    pub fn install_waiting_app(&self) {
        let mut found = self.found.lock().unwrap();
        let Some(release) = found.app.as_ref().filter(|s| s.state == OfferState::Waiting).map(|s| s.release.clone()) else { return };
        found.set(What::App, OfferState::Installing);
        drop(found);
        let (shared, install, package) = (self.found.clone(), self.ways.install.clone(), self.dir.join(&release.file));
        std::thread::spawn(move || {
            let ended = install(&package, &release.sha256);
            let mut found = shared.lock().unwrap();
            match ended {
                Ok(true) => {
                    if let Some(s) = &mut found.app {
                        s.began = Some(Instant::now());
                    }
                }
                Ok(false) => found.set(What::App, OfferState::Offered),
                Err(e) => found.set(What::App, OfferState::Failed(e)),
            }
        });
    }
}

/// Keep what was found, unless what is under way is about an older one.
fn take_in(found: &mut Found, what: What, release: Release, wanted: bool) {
    let slot = found.slot(what);
    let busy = slot.as_ref().is_some_and(|s| s.state.under_way());
    let same = slot.as_ref().is_some_and(|s| s.release == release);
    if busy || (same && wanted) {
        return;
    }
    *slot = wanted.then(|| Slot { release, state: OfferState::Offered, copy: None, began: None });
}

/// Why an update did not come to be: not fetched, or fetched and of no use here.
enum Ended {
    Failed(OllamaError),
    Undone(OllamaError),
}

/// Start the new Ollama once on a port of its own while the old one goes on
/// answering. One that cannot start here is never turned to, and on Windows the
/// first start, which can take minutes, holds nobody up.
fn first_start(dir: &Path, new: &Dist, exe: PathBuf, beside: &Mutex<Option<Arc<Ollama>>>) -> Result<(), Ended> {
    // Named so that what a run cut short left behind goes with the old copies.
    let own = dir.join(format!("{}-{}.first", new.key, new.version));
    let ollama = Arc::new(Ollama::beside(exe, own.clone()).ok_or_else(|| Ended::Failed(OllamaError("there is no free port to try it on".into())))?);
    *beside.lock().unwrap() = Some(ollama.clone());
    let tried = ollama.try_out(&[], new.version, None);
    beside.lock().unwrap().take();
    ollama.stop();
    let _ = fs::remove_dir_all(&own);
    tried.map_err(Ended::Undone)
}

fn fetch_app(dir: &Path, r: &Release, mut progress: impl FnMut(Progress)) -> OllamaResult<()> {
    let package = dir.join(&r.file);
    let partial = dir.join(format!("{}.partial", r.file));
    if crate::model::sha256_file(&package).is_ok_and(|s| s == r.sha256) {
        return Ok(());
    }
    ensure_disk(dir, r.size)?;
    download_pinned(&r.url, &partial, &package, r.size, &r.sha256, "the app's download", |done| {
        progress(Progress { done, total: r.size, detail: String::new() })
    })
}

/// Was this app put here by its installer? Only then can the next one replace it.
pub fn installed() -> bool {
    let Some(folder) = std::env::current_exe().ok().and_then(|e| e.parent().map(Path::to_path_buf)) else { return false };
    if cfg!(target_os = "macos") {
        folder.parent().is_some_and(|c| c.join("Resources/update.sh").exists())
    } else {
        cfg!(windows) && folder.join("uninstall.exe").exists()
    }
}

/// Remove installers the app fetched: the one that brought this version, or
/// one that was never run.
pub fn remove_installers(dir: &Path) {
    for entry in fs::read_dir(dir).into_iter().flatten().flatten() {
        if entry.file_name().to_string_lossy().starts_with("JoineryLocalAI-") {
            let _ = fs::remove_file(entry.path());
        }
    }
}

fn now() -> u64 {
    std::time::SystemTime::now().duration_since(std::time::UNIX_EPOCH).map(|d| d.as_secs()).unwrap_or(0)
}

#[cfg(test)]
pub(crate) mod tests {
    use super::*;
    use crate::model::tests::{serve, sha_of};
    use crate::store::tests::{temp_dir, FakeSlot};
    use ring::signature::{Ed25519KeyPair, KeyPair};

    impl Updates {
        /// The next `tend` looks.
        pub(crate) fn look_now(&self) {
            self.found.lock().unwrap().next = None;
        }

        fn wait(&self, what: What, until: impl Fn(Option<&OfferState>) -> bool) {
            let start = Instant::now();
            while !until(self.all().iter().find(|o| o.what == what).map(|o| &o.state)) || self.found.lock().unwrap().looking {
                assert!(start.elapsed() < Duration::from_secs(20), "{:?}", self.all());
                std::thread::sleep(Duration::from_millis(10));
            }
        }
    }

    fn release(version: &str, body: &[u8]) -> Release {
        Release { version: version.into(), file: format!("JoineryLocalAI-{version}-x"), url: serve(body.to_vec()), size: body.len() as u64, sha256: sha_of(body) }
    }

    fn no_app() -> Result<Release, Refused> {
        Err(Refused::Bad("no app in this test".into()))
    }

    #[test]
    fn versions_are_compared_number_by_number() {
        for (a, b, is) in [
            ("0.40.26", "0.40.21", true),
            ("0.40.10", "0.40.9", true),
            ("0.41", "0.40.9", true),
            ("1.0.0", "0.99.99", true),
            ("0.40.21", "0.40.21", false),
            ("0.40.0", "0.40", false),
            ("0.40.9", "0.40.10", false),
            ("0.41.0-rc1", "0.40.0", false),
            ("v0.41.0", "0.40.0", false),
            ("../0.41", "0.40.0", false),
            ("", "0.40.0", false),
            ("9.9.9", "nonsense", false),
        ] {
            assert_eq!(newer(a, b), is, "{a} after {b}");
        }
    }

    #[test]
    fn githubs_entry_is_taken_only_whole_and_from_ollamas_own_page() {
        let sha = "a".repeat(64);
        let good = json!({"tag_name": "v0.40.26", "draft": false, "prerelease": false, "assets": [
            {"name": "ollama-linux.tgz", "size": 1},
            {"name": "ollama-darwin.tgz", "size": 7, "digest": format!("sha256:{sha}"), "browser_download_url": "https://github.com/ollama/ollama/releases/download/v0.40.26/ollama-darwin.tgz"},
        ]});
        let got = read_ollama(&good, "ollama-darwin.tgz").unwrap();
        assert_eq!((got.version.as_str(), got.size, got.sha256.as_str()), ("0.40.26", 7, sha.as_str()));
        assert!(read_ollama(&good, "ollama-windows-amd64.zip").unwrap_err().contains("has no"));
        for (at, bad) in [
            ("/tag_name", json!("v0.41.0-rc1")),
            ("/tag_name", json!("v../../x")),
            ("/tag_name", Value::Null),
            ("/prerelease", json!(true)),
            ("/draft", json!(true)),
            ("/assets/1/digest", Value::Null),
            ("/assets/1/digest", json!("sha256:abc")),
            ("/assets/1/digest", json!(format!("md5:{sha}"))),
            ("/assets/1/size", json!(0)),
            ("/assets/1/browser_download_url", json!("https://example.com/ollama-darwin.tgz")),
            ("/assets/1/browser_download_url", json!("https://github.com/ollama/ollama/releases/download/v0.40.25/ollama-darwin.tgz")),
        ] {
            let mut answer = good.clone();
            *answer.pointer_mut(at).unwrap() = bad.clone();
            assert!(read_ollama(&answer, "ollama-darwin.tgz").is_err(), "{at} {bad}");
        }
    }

    #[test]
    fn an_installer_is_taken_only_when_the_release_signed_for_it() {
        let key = Ed25519KeyPair::from_seed_unchecked(&[7; 32]).unwrap();
        let other = Ed25519KeyPair::from_seed_unchecked(&[8; 32]).unwrap();
        let pin = |name: &str| json!({"version": "0.2.15", "file": name, "size": 9, "sha256": "b".repeat(64)}).to_string();
        let list = |file: &str, pin: &str| format!("{}  public_html/plugins/joinery_ai/a.php\n{}  public_html/plugins/joinery_ai/{file}\n", "c".repeat(64), sha_of(pin.as_bytes()));
        let answer = |list: &str, pin: &str, by: &Ed25519KeyPair| json!({"list": list, "signature": hex(by.sign(list.as_bytes()).as_ref()), "pin": pin});
        let known: Vec<[u8; 32]> = [[1; 32].as_slice(), key.public_key().as_ref()].iter().map(|k| (*k).try_into().unwrap()).collect();
        let read = |a: &Value, platform: &str| read_proof(a, platform, &known, "https://getjoinery.com");
        let bad = |r: Result<Release, Refused>| matches!(r, Err(Refused::Bad(_)));

        let mac = pin("JoineryLocalAI-0.2.15-macos-arm64.pkg");
        let signed = list("local_ai_app.json", &mac);
        let good = answer(&signed, &mac, &key);
        let got = read(&good, "macos").unwrap();
        assert_eq!((got.version.as_str(), got.url.as_str()), ("0.2.15", "https://getjoinery.com/static_files/local_ai/JoineryLocalAI-0.2.15-macos-arm64.pkg"));
        let pc = pin("JoineryLocalAI-0.2.15-windows-x64-setup.exe");
        assert!(read(&answer(&list("local_ai_app_windows.json", &pc), &pc, &key), "windows").is_ok());

        assert!(bad(read(&good, "windows")), "the Mac's is not a PC's");
        assert!(bad(read(&good, "linux")));
        assert_eq!(read(&answer(&signed, &mac, &other), "macos"), Err(Refused::OtherKey));
        let mut changed = good.clone();
        changed["list"] = json!(signed.replace("a.php", "b.php"));
        assert_eq!(read(&changed, "macos"), Err(Refused::OtherKey), "one word of the list changed");
        changed = good.clone();
        changed["pin"] = json!(mac.replace("0.2.15", "0.2.16"));
        assert!(bad(read(&changed, "macos")), "the installer's entry changed");
        for (name, value) in [("signature", json!("zz")), ("signature", json!("é".repeat(64))), ("signature", Value::Null), ("list", json!("")), ("pin", Value::Null)] {
            changed = good.clone();
            changed[name] = value;
            assert!(bad(read(&changed, "macos")), "{name}");
        }
        // Signed, but not what the app fetches.
        for pin in [pin("../x.pkg"), pin("JoineryLocalAI-0.2.14-macos-arm64.pkg"), mac.replace("0.2.15", "../a"), "{}".into(), "no json".into()] {
            assert!(bad(read(&answer(&list("local_ai_app.json", &pin), &pin, &key), "macos")), "{pin}");
        }
    }

    #[cfg(unix)]
    #[test]
    fn every_program_is_found_and_a_script_is_refused() {
        use std::os::unix::fs::{symlink, PermissionsExt};
        let dir = temp_dir("programs");
        let write = |name: &str, body: &[u8], mode: u32| {
            let at = dir.join(name);
            fs::create_dir_all(at.parent().unwrap()).unwrap();
            fs::write(&at, body).unwrap();
            fs::set_permissions(&at, fs::Permissions::from_mode(mode)).unwrap();
        };
        write("ollama", &[0xcf, 0xfa, 0xed, 0xfe, 1], 0o755);
        write("lib/a.dylib", &[0xca, 0xfe, 0xba, 0xbe, 1], 0o644);
        write("lib/ggml.dll", b"MZ..", 0o644);
        write("LICENSE", b"words", 0o644);
        write("empty", b"", 0o644);
        symlink("a.dylib", dir.join("lib/b.dylib")).unwrap();
        let mut found: Vec<String> = programs(&dir).unwrap().iter().map(|p| p.strip_prefix(&dir).unwrap().display().to_string()).collect();
        found.sort();
        assert_eq!(found, ["lib/a.dylib", "lib/ggml.dll", "ollama"]);
        for (name, body, mode) in [("lib/run", &b"#!/bin/sh"[..], 0o644), ("lib/run", &b"echo hello"[..], 0o755)] {
            write(name, body, mode);
            assert!(programs(&dir).unwrap_err().contains("no program anybody signs"));
            fs::remove_file(dir.join(name)).unwrap();
        }
        symlink("/bin/sh", dir.join("lib/sh")).unwrap();
        assert!(programs(&dir).unwrap_err().contains("leads out"));
        fs::remove_dir_all(&dir).unwrap();
        fs::create_dir_all(&dir).unwrap();
        assert!(signed_by_ollama(&dir).is_err(), "an empty folder is not signed");
        fs::remove_dir_all(&dir).unwrap();
    }

    #[test]
    fn the_app_is_offered_fetched_and_handed_to_its_installer_once() {
        let dir = temp_dir("update-app");
        let store = Store::open_with(&dir, Box::new(FakeSlot::default())).unwrap();
        let mut u = Updates::new(&dir, None, true);
        let new = release("9.0.0", b"the installer");
        let ran: Arc<Mutex<Vec<PathBuf>>> = Arc::default();
        let (seen, answers) = (ran.clone(), Arc::new(Mutex::new(vec![Err("it broke".to_string()), Ok(false)])));
        let found = new.clone();
        u.ways = Ways {
            app: Arc::new(move || Ok(found.clone())),
            ollama: Arc::new(|| panic!("an Ollama that is not the app's is not looked after")),
            install: Arc::new(move |p, sha| {
                assert_eq!(crate::model::sha256_file(p).unwrap(), sha);
                seen.lock().unwrap().push(p.to_path_buf());
                answers.lock().unwrap().pop().unwrap_or(Ok(true))
            }),
            ..Ways::default()
        };
        u.tend(None);
        assert!(u.all().is_empty() && !u.found.lock().unwrap().looking, "not in the first minute");
        u.look_now();
        u.tend(None);
        u.wait(What::App, |s| s == Some(&OfferState::Offered));
        assert_eq!(u.report(), json!([{"name": "app", "version": "9.0.0", "state": "offered"}]));
        assert!(u.found.lock().unwrap().next.unwrap() > Instant::now() + LOOK_AGAIN, "and the next look is tomorrow");

        u.put_off(&store, What::App);
        assert!(u.shown(&store).is_empty() && u.all().len() == 1);
        assert!(store.is_put_off("app", "9.0.0", now() + LATER_FOR - 9) && !store.is_put_off("app", "9.0.0", now() + LATER_FOR + 9) && !store.is_put_off("app", "9.0.1", now()));

        assert!(!u.start(What::App, "9.0.1") && !u.start(What::Ollama, "9.0.0"), "only what is on offer");
        fs::write(dir.join(&new.file), b"another file of that name").unwrap();
        for ends in [OfferState::Offered, OfferState::Failed("it broke".into()), OfferState::Installing] {
            assert!(u.start(What::App, "9.0.0") && !u.start(What::App, "9.0.0"), "and once at a time");
            u.wait(What::App, |s| s == Some(&OfferState::Waiting));
            assert_eq!(u.shown(&store).len(), 1, "under way it is shown");
            u.install_waiting_app();
            u.install_waiting_app();
            u.wait(What::App, |s| s == Some(&ends));
        }
        while ran.lock().unwrap().len() < 3 {
            std::thread::sleep(Duration::from_millis(10));
        }
        assert_eq!(*ran.lock().unwrap(), vec![dir.join(&new.file); 3]);
        if let Some(earlier) = Instant::now().checked_sub(INSTALL_LIMIT + Duration::from_secs(1)) {
            u.tend(None);
            assert_eq!(u.all()[0].state, OfferState::Installing);
            u.found.lock().unwrap().app.as_mut().unwrap().began = Some(earlier);
            u.tend(None);
            assert_eq!(u.all()[0].state, OfferState::Failed("the installer did not finish".into()));
        }
        remove_installers(&dir);
        assert!(!dir.join(&new.file).exists() && dir.exists());
        fs::remove_dir_all(&dir).unwrap();
    }

    #[test]
    fn a_look_leaves_what_is_under_way_alone() {
        let r = |v: &str| Release { version: v.into(), ..Release::default() };
        for (state, stays) in [
            (OfferState::Offered, false),
            (OfferState::Failed(String::new()), false),
            (OfferState::Downloading(5), true),
            (OfferState::Starting, true),
            (OfferState::Waiting, true),
            (OfferState::Installing, true),
        ] {
            let mut found = Found::default();
            take_in(&mut found, What::App, r("9.0.0"), true);
            found.set(What::App, state.clone());
            take_in(&mut found, What::App, r("9.0.1"), true);
            assert_eq!(found.app.unwrap().release.version, if stays { "9.0.0" } else { "9.0.1" }, "{state:?}");
        }
    }

    #[test]
    fn a_look_that_failed_is_repeated_sooner_and_a_changed_key_is_said() {
        let dir = temp_dir("update-fail");
        let mut u = Updates::new(&dir, None, true);
        u.ways.app = Arc::new(no_app);
        u.look_now();
        u.tend(None);
        u.wait(What::App, |s| s.is_none());
        assert!(u.found.lock().unwrap().next.unwrap() <= Instant::now() + LOOK_AGAIN && !u.other_key());
        u.ways.app = Arc::new(|| Err(Refused::OtherKey));
        u.look_now();
        u.tend(None);
        u.wait(What::App, |s| s.is_none());
        assert!(u.other_key() && u.all().is_empty());
        let _ = fs::remove_dir_all(&dir);
    }

    #[test]
    fn no_newer_ollama_is_looked_for_before_there_is_one() {
        let dir = temp_dir("update-none");
        let mut u = Updates::new(&dir, Some(&dist::OLLAMA_MACOS), false);
        let new = release("0.40.26", b"x");
        u.ways.ollama = Arc::new(move || Ok(new.clone()));
        u.look_now();
        u.tend(None);
        u.wait(What::Ollama, |s| s.is_none());
        let program = dist::exe(&dir, &dist::OLLAMA_MACOS);
        fs::create_dir_all(program.parent().unwrap()).unwrap();
        fs::write(program, b"").unwrap();
        u.look_now();
        u.tend(None);
        u.wait(What::Ollama, |s| s == Some(&OfferState::Offered));
        let _ = fs::remove_dir_all(&dir);
    }

    #[test]
    fn what_was_just_put_to_use_is_not_offered_by_a_look_that_ends_late() {
        let dir = temp_dir("update-late");
        let mut u = Updates::new(&dir, Some(&dist::OLLAMA_MACOS), false);
        let program = dist::exe(&dir, &dist::OLLAMA_MACOS);
        fs::create_dir_all(program.parent().unwrap()).unwrap();
        fs::write(program, b"").unwrap();
        let new = release("0.40.26", b"x");
        let (go, wait) = std::sync::mpsc::channel::<()>();
        let (found, wait) = (new.clone(), Mutex::new(wait));
        u.ways.ollama = Arc::new(move || {
            let _ = wait.lock().unwrap().recv();
            Ok(found.clone())
        });
        u.look_now();
        u.tend(None);
        u.uses_ollama(dist::OLLAMA_MACOS.at(&new));
        drop(go);
        u.wait(What::Ollama, |s| s.is_none());
        assert!(u.all().is_empty());
        let _ = fs::remove_dir_all(&dir);
    }

    /// The newest programs as they are published today. Run by hand on a Mac
    /// or a PC: `cargo test -p jla -- --ignored the_newest`.
    #[cfg(any(target_os = "macos", windows))]
    #[test]
    #[ignore = "downloads up to 1.9 GB"]
    fn the_newest_ollama_is_signed_by_its_publisher_and_a_changed_one_is_not() {
        let dir = temp_dir("newest");
        fs::create_dir_all(&dir).unwrap();
        let r = newest_ollama().unwrap();
        println!("newest: {} {} bytes", r.version, r.size);
        let new = dist::ollama().unwrap().at(&r);
        let program = dist::ensure_checked(&dir, new, &signed_by_ollama, |_| {}).unwrap();
        let mut bytes = fs::read(&program).unwrap();
        let middle = bytes.len() / 2;
        bytes[middle] ^= 1;
        fs::write(&program, bytes).unwrap();
        let e = signed_by_ollama(&dist::folder(&dir, new)).unwrap_err();
        println!("a changed one: {e}");
        println!("the app: {:?}", newest_app());
        fs::remove_dir_all(&dir).unwrap();
    }
}
