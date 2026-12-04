//! `joinery-local-ai`: the Joinery Local AI app.
//!
//! On a Mac it is a menu-bar item (no Dock icon) showing what the app is doing,
//! with Pair with a site…, Open Your Computers, and Leave this site. Elsewhere,
//! or with `--headless`, it runs in the foreground and prints each change.
//!
//!   joinery-local-ai                   run
//!   joinery-local-ai --pair SITE       run, pairing with SITE first
//!   joinery-local-ai --unpair          leave the paired site and exit
//!
//! `JLA_OLLAMA_URL` points it at an Ollama something else runs (development);
//! otherwise it runs the Ollama inside its bundle (`JLA_OLLAMA` overrides).

use jla::agent::{Agent, Command, State, Status};
use jla::ollama::Ollama;
use jla::store::Store;
use std::sync::mpsc;
use std::sync::{Arc, Mutex};
use std::time::Duration;

fn main() {
    let args: Vec<String> = std::env::args().skip(1).collect();
    let dir = Store::default_dir();
    let store = match Store::open(&dir) {
        Ok(s) => s,
        Err(e) => {
            eprintln!("Joinery Local AI cannot use {}: {e}", dir.display());
            std::process::exit(1);
        }
    };
    let _one = match jd_platform::instance::take(&dir, Duration::from_secs(2)) {
        jd_platform::instance::Taken::Held(g) => Some(g),
        jd_platform::instance::Taken::Unguarded(_) => None,
        jd_platform::instance::Taken::AlreadyRunning { .. } => {
            eprintln!("Joinery Local AI is already running.");
            std::process::exit(0);
        }
    };

    if cfg!(target_os = "macos") && !jla::host::apple_silicon() && std::env::var("JLA_OLLAMA_URL").is_err() {
        eprintln!("Joinery Local AI needs a Mac with Apple silicon.");
        std::process::exit(1);
    }

    let ollama = match std::env::var("JLA_OLLAMA_URL") {
        Ok(url) => Ollama::external(&url, store.models_dir()),
        Err(_) => match jla::bundled_ollama() {
            Some(exe) => Ollama::managed(exe, store.models_dir(), Some(dir.join("ollama.log"))),
            None => {
                eprintln!("Joinery Local AI's Ollama is missing from the app. Reinstall the app.");
                std::process::exit(1);
            }
        },
    };

    let mut agent = Agent::new(store, ollama);
    if args.iter().any(|a| a == "--unpair") {
        agent.unpair();
        println!("Left the site.");
        return;
    }
    let status = agent.status_handle();
    let (tx, rx) = mpsc::channel();
    if let Some(i) = args.iter().position(|a| a == "--pair") {
        match args.get(i + 1) {
            Some(site) => {
                let _ = tx.send(Command::Pair(site.clone()));
            }
            None => {
                eprintln!("--pair needs the site's address.");
                std::process::exit(2);
            }
        }
    }
    let worker = std::thread::spawn(move || agent.run(rx));

    // Every change of state goes to app.log in the app's folder, for anyone
    // helping with a problem (and the code to approve, when pairing).
    {
        let status = status.clone();
        let log = dir.join("app.log");
        if std::fs::metadata(&log).map(|m| m.len() > 1_000_000).unwrap_or(false) {
            let _ = std::fs::rename(&log, dir.join("app.log.1"));
        }
        std::thread::spawn(move || {
            use std::io::Write;
            let mut last = String::new();
            loop {
                let line = describe(&status.lock().unwrap());
                if line != last {
                    if let Ok(mut f) = std::fs::OpenOptions::new().create(true).append(true).open(&log) {
                        let _ = writeln!(f, "{} {}", unix_now(), line);
                    }
                    last = line;
                }
                std::thread::sleep(Duration::from_millis(500));
            }
        });
    }

    let headless = args.iter().any(|a| a == "--headless") || !cfg!(target_os = "macos");
    if headless {
        run_headless(status, worker);
    } else {
        #[cfg(target_os = "macos")]
        menu::run(status, tx);
    }
}

fn run_headless(status: Arc<Mutex<Status>>, worker: std::thread::JoinHandle<()>) {
    let mut last = String::new();
    loop {
        let line = describe(&status.lock().unwrap());
        if line != last {
            println!("{line}");
            last = line;
        }
        if worker.is_finished() {
            return;
        }
        std::thread::sleep(Duration::from_millis(500));
    }
}

fn unix_now() -> u64 {
    std::time::SystemTime::now().duration_since(std::time::UNIX_EPOCH).map(|d| d.as_secs()).unwrap_or(0)
}

/// One line saying what the app is doing.
pub fn describe(s: &Status) -> String {
    match &s.state {
        State::NotPaired => "Not paired with a site".into(),
        State::Pairing { code, url } => format!("Approve code {code} at {url}"),
        State::Preparing { percent, detail } => format!("Getting ready: {detail} ({percent}%)"),
        State::Ready => format!("Ready{}", s.model.as_deref().map(|m| format!(", running {m}")).unwrap_or_default()),
        State::Working => "Working on a request".into(),
        State::Problem(why) => format!("Needs attention: {why}"),
    }
}

#[cfg(target_os = "macos")]
mod menu {
    use super::{describe, Command, State, Status};
    use objc2::MainThreadMarker;
    use objc2_app_kit::{NSApplication, NSApplicationActivationPolicy, NSEventMask};
    use objc2_foundation::{NSDate, NSDefaultRunLoopMode};
    use std::sync::mpsc::Sender;
    use std::sync::{Arc, Mutex};
    use std::time::Duration;
    use tray_icon::menu::{Menu, MenuEvent, MenuItem, PredefinedMenuItem};
    use tray_icon::{TrayIcon, TrayIconBuilder};

    struct Drawn {
        line: String,
        ids: Vec<(String, &'static str)>,
    }

    pub fn run(status: Arc<Mutex<Status>>, commands: Sender<Command>) {
        let Some(mtm) = MainThreadMarker::new() else { return };
        let app = NSApplication::sharedApplication(mtm);
        app.setActivationPolicy(NSApplicationActivationPolicy::Accessory);
        app.finishLaunching();

        let mut icon: Option<TrayIcon> = None;
        let mut drawn: Option<Drawn> = None;
        loop {
            let snapshot = status.lock().unwrap().clone();
            let line = describe(&snapshot);
            if drawn.as_ref().map(|d| d.line != line).unwrap_or(true) {
                drawn = Some(draw(&mut icon, &snapshot, line));
            }
            while let Ok(event) = MenuEvent::receiver().try_recv() {
                let Some(d) = &drawn else { continue };
                let Some((_, id)) = d.ids.iter().find(|(native, _)| *native == event.id.0) else { continue };
                match *id {
                    "pair" => {
                        if let Some(site) = ask_site(snapshot.site.as_deref()) {
                            let _ = commands.send(Command::Pair(site));
                        }
                    }
                    "approve" => {
                        if let State::Pairing { url, .. } = &snapshot.state {
                            let _ = jd_platform::browser::open_url(url);
                        }
                    }
                    "open" => {
                        if let Some(site) = &snapshot.site {
                            let _ = jd_platform::browser::open_url(&format!("{site}/admin/joinery_ai/computers"));
                        }
                    }
                    "unpair" => {
                        if confirm("Leave this site? It will stop sending AI work to this Mac. The downloaded model stays until you remove the app.") {
                            let _ = commands.send(Command::Unpair);
                        }
                    }
                    "remove" => {
                        if confirm_with("Remove Joinery Local AI from this Mac? It leaves the site, and the app and its downloaded model are deleted. macOS asks for an administrator password.", "Remove") {
                            let _ = commands.send(Command::Unpair);
                            std::thread::sleep(Duration::from_secs(2));
                            if remove_app() {
                                std::process::exit(0);
                            }
                        }
                    }
                    "quit" => {
                        let _ = commands.send(Command::Quit);
                        std::thread::sleep(Duration::from_millis(500));
                        std::process::exit(0);
                    }
                    _ => {}
                }
            }
            pump(&app, Duration::from_millis(500));
        }
    }

    fn draw(icon: &mut Option<TrayIcon>, s: &Status, line: String) -> Drawn {
        let menu = Menu::new();
        let mut ids = Vec::new();
        let mut add = |label: &str, id: &'static str, enabled: bool| {
            let item = MenuItem::new(label, enabled, None);
            if !id.is_empty() {
                ids.push((item.id().0.clone(), id));
            }
            let _ = menu.append(&item);
        };
        add(&line, "", false);
        if let Some(site) = &s.site {
            add(&format!("Site: {site}"), "", false);
        }
        let _ = menu.append(&PredefinedMenuItem::separator());
        match &s.state {
            State::NotPaired => add("Pair with a site…", "pair", true),
            State::Pairing { .. } => {
                add("Open the approval page", "approve", true);
                add("Pair with a different site…", "pair", true);
            }
            State::Problem(_) if s.site.is_none() => add("Pair with a site…", "pair", true),
            _ => {
                add("Open Your Computers", "open", s.site.is_some());
                add("Pair with a different site…", "pair", true);
                add("Leave this site", "unpair", true);
            }
        }
        let _ = menu.append(&PredefinedMenuItem::separator());
        add("Remove from this Mac…", "remove", true);
        add("Quit Joinery Local AI", "quit", true);

        let glyph = match &s.state {
            State::Ready => "◉",
            State::Working => "◉•",
            State::Preparing { percent, .. } => {
                let _ = percent;
                "◌"
            }
            State::Problem(_) => "◉!",
            _ => "○",
        };
        match icon {
            Some(i) => {
                let _ = i.set_menu(Some(Box::new(menu)));
                let _ = i.set_title(Some(glyph));
                let _ = i.set_tooltip(Some(&line));
            }
            None => {
                *icon = TrayIconBuilder::new().with_menu(Box::new(menu)).with_title(glyph).with_tooltip(&line).build().ok();
            }
        }
        Drawn { line, ids }
    }

    fn pump(app: &NSApplication, timeout: Duration) {
        let until = NSDate::dateWithTimeIntervalSinceNow(timeout.as_secs_f64());
        // SAFETY: an immutable string constant AppKit exports for this argument.
        let mode = unsafe { NSDefaultRunLoopMode };
        while let Some(event) = app.nextEventMatchingMask_untilDate_inMode_dequeue(NSEventMask::Any, Some(&until), mode, true) {
            app.sendEvent(&event);
            if until.timeIntervalSinceNow() <= 0.0 {
                break;
            }
        }
    }

    /// The system's own dialog, through osascript: no window code in the app.
    fn ask_site(current: Option<&str>) -> Option<String> {
        let default = current.unwrap_or("https://");
        let script = format!(
            "text returned of (display dialog \"The address of your Joinery site:\" default answer \"{}\" with title \"Joinery Local AI\" buttons {{\"Cancel\", \"Pair\"}} default button \"Pair\")",
            default.replace('\\', "").replace('"', "")
        );
        let out = std::process::Command::new("/usr/bin/osascript").args(["-e", &script]).output().ok()?;
        if !out.status.success() {
            return None;
        }
        let site = String::from_utf8_lossy(&out.stdout).trim().to_string();
        (!site.is_empty() && site != "https://").then_some(site)
    }

    fn confirm(question: &str) -> bool {
        confirm_with(question, "Leave")
    }

    fn confirm_with(question: &str, button: &str) -> bool {
        let script = format!(
            "button returned of (display dialog \"{}\" with title \"Joinery Local AI\" buttons {{\"Cancel\", \"{}\"}} default button \"Cancel\")",
            question.replace('"', "'"),
            button
        );
        std::process::Command::new("/usr/bin/osascript")
            .args(["-e", &script])
            .output()
            .map(|o| String::from_utf8_lossy(&o.stdout).trim() == button)
            .unwrap_or(false)
    }

    /// Run the bundled uninstaller through the system's administrator prompt.
    fn remove_app() -> bool {
        let Ok(exe) = std::env::current_exe() else { return false };
        let Some(script) = exe.parent().and_then(|m| m.parent()).map(|c| c.join("Resources/uninstall.sh")) else { return false };
        let user = std::env::var("USER").unwrap_or_default();
        if !script.exists() || user.is_empty() || !user.chars().all(|c| c.is_ascii_alphanumeric() || c == '_' || c == '-' || c == '.') {
            return false;
        }
        let path = script.to_string_lossy().replace('\'', "");
        let osa = format!(
            "do shell script \"/bin/bash '{path}' --user {user}\" with administrator privileges with prompt \"Joinery Local AI wants to remove itself.\""
        );
        std::process::Command::new("/usr/bin/osascript").args(["-e", &osa]).status().map(|s| s.success()).unwrap_or(false)
    }
}
