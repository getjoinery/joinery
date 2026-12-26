//! What this computer is: its chip, memory, graphics card, free disk and
//! power. On a Mac they are read from the system's own tools; on Windows from
//! the system's own calls, and the graphics card from the NVIDIA driver's
//! `nvidia-smi`. Also the one sleep guard: while the app runs, the computer
//! does not sleep on mains power.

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

/// A command that opens no console window on Windows (the app is a tray
/// program; a child with a console would flash one on screen).
pub fn command(program: impl AsRef<std::ffi::OsStr>) -> Command {
    #[allow(unused_mut)]
    let mut cmd = Command::new(program);
    #[cfg(windows)]
    {
        use std::os::windows::process::CommandExt;
        const CREATE_NO_WINDOW: u32 = 0x0800_0000;
        cmd.creation_flags(CREATE_NO_WINDOW);
    }
    cmd
}

/// Let the app have more files and connections open than the 256 a Mac allows a
/// program at first. A Mac hangs up on a caller there is no room for; Linux
/// keeps it waiting, and Windows has no such limit.
#[cfg(target_os = "macos")]
pub fn more_connections() {
    const RLIMIT_NOFILE: i32 = 8;
    const ENOUGH: u64 = 4096;
    #[repr(C)]
    struct Limit {
        now: u64,
        most: u64,
    }
    unsafe extern "C" {
        fn getrlimit(what: i32, limit: *mut Limit) -> i32;
        fn setrlimit(what: i32, limit: *const Limit) -> i32;
    }
    let mut limit = Limit { now: 0, most: 0 };
    // SAFETY: the system's own calls, with its `struct rlimit`: two u64.
    unsafe {
        if getrlimit(RLIMIT_NOFILE, &mut limit) == 0 && limit.now < ENOUGH {
            limit.now = ENOUGH.min(limit.most);
            setrlimit(RLIMIT_NOFILE, &limit);
        }
    }
}

fn run(cmd: &str, args: &[&str]) -> Option<String> {
    let out = command(cmd).args(args).stdin(Stdio::null()).stderr(Stdio::null()).output().ok()?;
    if !out.status.success() {
        return None;
    }
    Some(String::from_utf8_lossy(&out.stdout).trim().to_string())
}

/// "Apple M1 Max", or what the system calls its processor. `JLA_CHIP` stands
/// in for it in tests.
pub fn chip() -> Option<String> {
    if let Ok(c) = std::env::var("JLA_CHIP") {
        return Some(c);
    }
    if cfg!(target_os = "macos") {
        return run("sysctl", &["-n", "machdep.cpu.brand_string"]);
    }
    #[cfg(windows)]
    {
        return win::processor_name();
    }
    #[allow(unreachable_code)]
    let info = std::fs::read_to_string("/proc/cpuinfo").ok()?;
    info.lines().find(|l| l.starts_with("model name")).and_then(|l| l.split(':').nth(1)).map(|s| s.trim().to_string())
}

/// The generation of an Apple chip by its name: 1 for "Apple M1 Max". None
/// for any other processor.
pub fn apple_generation(chip: &str) -> Option<u32> {
    let rest = chip.trim().strip_prefix("Apple M")?;
    let end = rest.find(|c: char| !c.is_ascii_digit()).unwrap_or(rest.len());
    rest[..end].parse().ok()
}

/// The version of macOS, major and minor. None on any other system.
/// `JLA_MACOS` stands in for it in tests.
pub fn macos_version() -> Option<(u32, u32)> {
    let said = match std::env::var("JLA_MACOS") {
        Ok(v) => v,
        Err(_) if cfg!(target_os = "macos") => run("sw_vers", &["-productVersion"])?,
        Err(_) => return None,
    };
    let mut parts = said.trim().split('.');
    Some((parts.next()?.parse().ok()?, parts.next().and_then(|m| m.parse().ok()).unwrap_or(0)))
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
    } else if cfg!(windows) {
        win_memory_bytes()?
    } else {
        let info = std::fs::read_to_string("/proc/meminfo").ok()?;
        let kb: u64 = info.lines().find(|l| l.starts_with("MemTotal:"))?.split_whitespace().nth(1)?.parse().ok()?;
        kb * 1024
    };
    Some((bytes + (1 << 29)) >> 30)
}

/// Memory on a separate graphics card in whole GB, from the NVIDIA driver's
/// own `nvidia-smi`; the largest card when there are several. None on a Mac,
/// whose graphics share the main memory, and where no card answers.
/// `JLA_GPU_MEMORY_GB` stands in for it in tests.
pub fn gpu_memory_gb() -> Option<u64> {
    if let Some(gb) = std::env::var("JLA_GPU_MEMORY_GB").ok().and_then(|v| v.parse().ok()) {
        return Some(gb);
    }
    if cfg!(target_os = "macos") {
        return None;
    }
    let out = run("nvidia-smi", &["--query-gpu=memory.total", "--format=csv,noheader,nounits"])?;
    let mib = out.lines().filter_map(|l| l.trim().parse::<u64>().ok()).max()?;
    Some((mib + 512) / 1024)
}

/// The graphics card's name ("NVIDIA T1000 8GB"), from `nvidia-smi`; the one
/// with the most memory when there are several. None on a Mac and where no
/// NVIDIA card answers. `JLA_GPU` stands in for it in tests.
pub fn gpu_name() -> Option<String> {
    if let Ok(n) = std::env::var("JLA_GPU") {
        return Some(n);
    }
    if cfg!(target_os = "macos") {
        return None;
    }
    let out = run("nvidia-smi", &["--query-gpu=memory.total,name", "--format=csv,noheader,nounits"])?;
    out.lines()
        .filter_map(|l| {
            let (mib, name) = l.split_once(',')?;
            Some((mib.trim().parse::<u64>().ok()?, name.trim().to_string()))
        })
        .max_by_key(|(mib, _)| *mib)
        .map(|(_, name)| name)
        .filter(|n| !n.is_empty())
}

/// Free bytes on the disk holding `dir`.
pub fn free_bytes(dir: &Path) -> Option<u64> {
    let mut probe = dir.to_path_buf();
    while !probe.exists() {
        probe = probe.parent()?.to_path_buf();
    }
    #[cfg(windows)]
    {
        return win::free_bytes(&probe);
    }
    #[allow(unreachable_code)]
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
    #[cfg(windows)]
    {
        return win::on_ac();
    }
    #[allow(unreachable_code)]
    None
}

/// Keeps the computer awake on mains power while the app runs. On a Mac,
/// `caffeinate -s` holds a system-sleep assertion that macOS honours only on
/// AC, and `-w` ends it with this process. On Windows a thread asks the
/// system not to sleep (`SetThreadExecutionState`) while on AC, checking the
/// power every minute, and lets go on battery. A laptop on battery still sleeps.
pub struct SleepGuard(Option<Child>);

impl SleepGuard {
    pub fn hold() -> SleepGuard {
        #[cfg(windows)]
        {
            win::hold_awake_on_ac();
            return SleepGuard(None);
        }
        #[allow(unreachable_code)]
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
    if cfg!(windows) {
        if let Ok(n) = std::env::var("COMPUTERNAME") {
            if !n.trim().is_empty() {
                return n.trim().to_string();
            }
        }
    }
    if cfg!(target_os = "macos") {
        if let Some(n) = run("scutil", &["--get", "ComputerName"]) {
            if !n.is_empty() {
                return n;
            }
        }
    }
    run("hostname", &[]).filter(|s| !s.is_empty()).unwrap_or_else(|| "My computer".into())
}

#[cfg(windows)]
fn win_memory_bytes() -> Option<u64> {
    win::memory_bytes()
}

#[cfg(not(windows))]
fn win_memory_bytes() -> Option<u64> {
    None
}

#[cfg(windows)]
mod win {
    use std::path::Path;
    use std::time::Duration;
    use windows_sys::Win32::Storage::FileSystem::GetDiskFreeSpaceExW;
    use windows_sys::Win32::System::Power::{GetSystemPowerStatus, SetThreadExecutionState, ES_CONTINUOUS, ES_SYSTEM_REQUIRED, SYSTEM_POWER_STATUS};
    use windows_sys::Win32::System::Registry::{RegGetValueW, HKEY_LOCAL_MACHINE, RRF_RT_REG_SZ};
    use windows_sys::Win32::System::SystemInformation::{GetPhysicallyInstalledSystemMemory, GlobalMemoryStatusEx, MEMORYSTATUSEX};

    fn wide(s: &str) -> Vec<u16> {
        s.encode_utf16().chain(std::iter::once(0)).collect()
    }

    pub fn processor_name() -> Option<String> {
        let key = wide(r"HARDWARE\DESCRIPTION\System\CentralProcessor\0");
        let value = wide("ProcessorNameString");
        let mut buf = [0u16; 256];
        let mut len = (buf.len() * 2) as u32;
        // SAFETY: the key and value names are NUL-terminated, and `len` is the
        // byte size of `buf`, which the call writes no further than.
        let rc = unsafe {
            RegGetValueW(HKEY_LOCAL_MACHINE, key.as_ptr(), value.as_ptr(), RRF_RT_REG_SZ, std::ptr::null_mut(), buf.as_mut_ptr().cast(), &mut len)
        };
        if rc != 0 {
            return None;
        }
        let chars = (len as usize / 2).min(buf.len());
        let s = String::from_utf16_lossy(&buf[..chars]);
        let s = s.trim_end_matches('\0').trim().to_string();
        (!s.is_empty()).then_some(s)
    }

    /// The memory installed, as the PC was sold. What Windows has to give is
    /// less where built-in graphics keep some for themselves (a 16 GB laptop
    /// can show 14), so that is asked only when the firmware does not say.
    pub fn memory_bytes() -> Option<u64> {
        let mut kb: u64 = 0;
        // SAFETY: one out value, written before the call returns.
        if unsafe { GetPhysicallyInstalledSystemMemory(&mut kb) } != 0 && kb > 0 {
            return Some(kb * 1024);
        }
        // SAFETY: plain data; dwLength set as the call requires.
        let mut m: MEMORYSTATUSEX = unsafe { std::mem::zeroed() };
        m.dwLength = std::mem::size_of::<MEMORYSTATUSEX>() as u32;
        (unsafe { GlobalMemoryStatusEx(&mut m) } != 0).then_some(m.ullTotalPhys)
    }

    pub fn free_bytes(dir: &Path) -> Option<u64> {
        let p = wide(&dir.to_string_lossy());
        let mut free: u64 = 0;
        // SAFETY: a NUL-terminated path; the two totals not asked for are null.
        let ok = unsafe { GetDiskFreeSpaceExW(p.as_ptr(), &mut free, std::ptr::null_mut(), std::ptr::null_mut()) };
        (ok != 0).then_some(free)
    }

    pub fn on_ac() -> Option<bool> {
        // SAFETY: plain data the call fills in.
        let mut s: SYSTEM_POWER_STATUS = unsafe { std::mem::zeroed() };
        if unsafe { GetSystemPowerStatus(&mut s) } == 0 {
            return None;
        }
        match s.ACLineStatus {
            0 => Some(false),
            1 => Some(true),
            _ => None,
        }
    }

    /// A thread for the life of the process: while on AC (or where the
    /// system does not say, as on most desktops) it holds the system awake;
    /// on battery it lets go. The request belongs to the thread and ends
    /// with the process.
    pub fn hold_awake_on_ac() {
        std::thread::spawn(|| loop {
            let flags = if on_ac() != Some(false) { ES_CONTINUOUS | ES_SYSTEM_REQUIRED } else { ES_CONTINUOUS };
            // SAFETY: no pointers; it sets this thread's own request.
            unsafe { SetThreadExecutionState(flags) };
            std::thread::sleep(Duration::from_secs(60));
        });
    }
}
