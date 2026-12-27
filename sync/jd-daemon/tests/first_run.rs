//! The real daemon on a computer that is not linked yet.
//!
//! The tray opens the setup by itself once, at the first answer it gets from
//! the daemon (jd-shell `view::SetupPrompt`). So that first answer has to say
//! what is true: an answer that read as a linked computer still starting would
//! leave a new install showing nothing but an icon. Nothing here reaches a
//! network: the daemon is not linked, so it serves the setup and syncs nothing.

use std::path::{Path, PathBuf};
use std::process::{Child, Command, Stdio};
use std::time::{Duration, Instant};

use jd_platform::Endpoint;
use serde_json::{json, Value};

fn temp(tag: &str) -> PathBuf {
    let dir = std::env::temp_dir().join(format!("jd-first-run-{tag}-{}", std::process::id()));
    let _ = std::fs::remove_dir_all(&dir);
    std::fs::create_dir_all(&dir).unwrap();
    dir
}

fn joinery_drive(home: &Path, args: &[&str]) -> Command {
    let mut command = Command::new(env!("CARGO_BIN_EXE_joinery-drive"));
    command
        .args(args)
        .env("JOINERY_DRIVE_HOME", home)
        .env_remove("DISPLAY")
        .env_remove("WAYLAND_DISPLAY")
        // Not under a supervisor, whatever the test runner is under.
        .env_remove("INVOCATION_ID")
        .env_remove("SYSTEMD_EXEC_PID")
        .env_remove("XPC_SERVICE_NAME");
    command
}

/// Stop the daemon and wait for it, failing the test rather than hanging it.
fn stop(home: &Path, mut daemon: Child) {
    let _ = joinery_drive(home, &["stop"]).output();
    let deadline = Instant::now() + Duration::from_secs(60);
    while daemon.try_wait().unwrap().is_none() {
        if Instant::now() > deadline {
            let _ = daemon.kill();
            let _ = daemon.wait();
            panic!("the daemon was still running a minute after stop");
        }
        std::thread::sleep(Duration::from_millis(50));
    }
}

/// The first answer the daemon gives, asked the moment its address is written,
/// as a tray polling at that instant would: the request waits for the channel
/// to start serving.
fn first_answer(home: &Path) -> Option<Value> {
    let endpoint_file = home.join("state").join("control.json");
    let deadline = Instant::now() + Duration::from_secs(30);
    loop {
        if let Some(endpoint) = Endpoint::load(&endpoint_file) {
            if let Some(answer) =
                jd_platform::control::ask(&endpoint, "GET", "/status", Value::Null)
            {
                return Some(answer);
            }
        }
        if Instant::now() > deadline {
            return None;
        }
        std::thread::sleep(Duration::from_millis(1));
    }
}

fn spawn_daemon(home: &Path) -> Child {
    joinery_drive(home, &["daemon"])
        .stdout(Stdio::null())
        .stderr(Stdio::null())
        .spawn()
        .unwrap()
}

#[test]
fn a_daemon_that_is_not_linked_says_so_from_its_first_answer() {
    let home = temp("first-answer");
    let daemon = spawn_daemon(&home);
    let first = first_answer(&home);
    stop(&home, daemon);
    let _ = std::fs::remove_dir_all(&home);

    let first = first.expect("the daemon never answered");
    assert_eq!(first["linked"], json!(false), "first answer: {first}");
}

/// The same while the setup is slow to come up. Before it shows anything the
/// setup reads back a link left pending (`setup::restore_pending`); a named
/// pipe in that file's place holds the read until the test lets it go, so the
/// answer is asked for inside that wait every time, where on a fast disk the
/// wait is too short to land in.
#[cfg(unix)]
#[test]
fn a_daemon_that_is_not_linked_says_so_while_its_setup_is_slow_to_start() {
    let home = temp("slow-setup");
    let state = home.join("state");
    std::fs::create_dir_all(&state).unwrap();
    let pending = state.join("pending_link.json");
    let made = Command::new("mkfifo").arg(&pending).status().unwrap();
    assert!(made.success(), "mkfifo failed");

    let daemon = spawn_daemon(&home);
    let first = first_answer(&home);
    // Let the read go: an empty pending link is no link, and the setup goes on.
    let release = pending.clone();
    std::thread::spawn(move || drop(std::fs::write(release, b"")));
    stop(&home, daemon);
    let _ = std::fs::remove_dir_all(&home);

    let first = first.expect("the daemon never answered");
    assert_eq!(first["linked"], json!(false), "first answer: {first}");
}
