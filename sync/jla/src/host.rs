//! What this computer is: its chip, memory, free disk and power, read from the
//! system's own tools so the app needs no system library. Also the one
//! sleep guard: while the app runs, the Mac does not sleep on mains power.

use std::path::Path;
use std::process::{Child, Command, Stdio};

/// The platform name the site's device links know.
pub fn platform() -> &'static str {
    if cfg!(target_os = "macos") {
        "macos"
    } else if cfg!(target_os = "windows") {
        "windows"
    } else {
        "linux"
    }
}

fn run(cmd: &str, args: &[&str]) -> Option<String> {
    let out = Command::new(cmd).args(args).stderr(Stdio::null()).output().ok()?;
    if !out.status.success() {
        return None;
    }
    Some(String::from_utf8_lossy(&out.stdout).trim().to_string())
}

/// "Apple M1 Max", or what the system calls its processor.
pub fn chip() -> Option<String> {
    if cfg!(target_os = "macos") {
        return run("sysctl", &["-n", "machdep.cpu.brand_string"]);
    }
    let info = std::fs::read_to_string("/proc/cpuinfo").ok()?;
    info.lines().find(|l| l.starts_with("model name")).and_then(|l| l.split(':').nth(1)).map(|s| s.trim().to_string())
}

/// Is this a Mac with Apple silicon?
pub fn apple_silicon() -> bool {
    cfg!(all(target_os = "macos", target_arch = "aarch64"))
}

/// Memory in whole GB, as the profiles count it. `JLA_MEMORY_GB` stands in
/// for it in tests, so one box can play a Mac of any size.
pub fn memory_gb() -> Option<u64> {
    if let Some(gb) = std::env::var("JLA_MEMORY_GB").ok().and_then(|v| v.parse().ok()) {
        return Some(gb);
    }
    let bytes = if cfg!(target_os = "macos") {
        run("sysctl", &["-n", "hw.memsize"])?.parse::<u64>().ok()?
    } else {
        let info = std::fs::read_to_string("/proc/meminfo").ok()?;
        let kb: u64 = info.lines().find(|l| l.starts_with("MemTotal:"))?.split_whitespace().nth(1)?.parse().ok()?;
        kb * 1024
    };
    Some((bytes + (1 << 29)) >> 30)
}

/// Free bytes on the disk holding `dir`.
pub fn free_bytes(dir: &Path) -> Option<u64> {
    let mut probe = dir.to_path_buf();
    while !probe.exists() {
        probe = probe.parent()?.to_path_buf();
    }
    let out = run("df", &["-k", &probe.to_string_lossy()])?;
    let line = out.lines().nth(1)?;
    // Filesystem 1K-blocks Used Available ...
    let avail: u64 = line.split_whitespace().nth(3)?.parse().ok()?;
    Some(avail * 1024)
}

/// On mains power? None where the system does not say (a desktop says AC).
pub fn on_ac() -> Option<bool> {
    if cfg!(target_os = "macos") {
        let out = run("pmset", &["-g", "batt"])?;
        return Some(out.contains("'AC Power'"));
    }
    None
}

/// Keeps the Mac awake on mains power while the app runs: `caffeinate -s`
/// holds a system-sleep assertion that macOS honours only on AC, and `-w`
/// ends it with this process. A laptop on battery still sleeps.
pub struct SleepGuard(Option<Child>);

impl SleepGuard {
    pub fn hold() -> SleepGuard {
        if !cfg!(target_os = "macos") {
            return SleepGuard(None);
        }
        let pid = std::process::id().to_string();
        SleepGuard(
            Command::new("/usr/bin/caffeinate")
                .args(["-s", "-w", &pid])
                .stdin(Stdio::null())
                .stdout(Stdio::null())
                .stderr(Stdio::null())
                .spawn()
                .ok(),
        )
    }
}

impl Drop for SleepGuard {
    fn drop(&mut self) {
        if let Some(mut c) = self.0.take() {
            let _ = c.kill();
            let _ = c.wait();
        }
    }
}

/// The computer's name, for the site's list.
pub fn computer_name() -> String {
    if cfg!(target_os = "macos") {
        if let Some(n) = run("scutil", &["--get", "ComputerName"]) {
            if !n.is_empty() {
                return n;
            }
        }
    }
    run("hostname", &[]).filter(|s| !s.is_empty()).unwrap_or_else(|| "My computer".into())
}
