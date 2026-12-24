//! `joinery-local-ai`: the Joinery Local AI app.
//!
//! On a Mac it is a menu-bar item (no Dock icon), on Windows a notification
//! area icon, showing what the app is doing and, for each site it is paired
//! with, Open Your Computers and Leave; then Add a site…. Elsewhere, or with
//! `--headless`, it runs in the foreground and prints each change.
//!
//!   joinery-local-ai                   run
//!   joinery-local-ai --pair SITE       run, pairing with SITE as well
//!   joinery-local-ai --unpair SITE     leave SITE and exit
//!   joinery-local-ai --unpair          leave every site and exit
//!
//!   joinery-local-ai --others on       let other computers use this AI, print
//!                                      the address and key they need, and exit
//!   joinery-local-ai --others off      let them in no more and exit
//!   joinery-local-ai --version         print the version and exit
//!
//! `--pair`, `--unpair` and `--others` are for when the app is not running;
//! while it is, its menu does them.
//!
//! `JLA_OLLAMA_URL` points it at an Ollama something else runs (development);
//! otherwise it runs its own: the one inside the app bundle on a Mac, the
//! pinned copy it downloads on Windows (`JLA_OLLAMA` overrides either). On an M1
//! or M2 Mac the Splash inside the bundle answers where it can (`JLA_SPLASH`
//! names another folder for it).

// A tray program: no console window of its own on Windows. `--headless` output
// is read through a pipe.
#![cfg_attr(windows, windows_subsystem = "windows")]

use jla::agent::{Agent, Command, State, Status};
#[cfg(any(target_os = "macos", target_os = "windows"))]
use jla::agent::{Extra, ExtraState};
use jla::ollama::Ollama;
use jla::others::{self, Others};
use jla::splash::Splash;
use jla::store::Store;
use std::sync::mpsc;
use std::sync::{Arc, Mutex};
use std::time::Duration;

fn main() {
    let args: Vec<String> = std::env::args().skip(1).collect();
    if args.iter().any(|a| a == "--version") {
        println!("{}", env!("CARGO_PKG_VERSION"));
        return;
    }
    let dir = Store::default_dir();
    if let Err(e) = std::fs::create_dir_all(&dir) {
        cannot_use(&dir, &e);
    }
    let _one = match jd_platform::instance::take(&dir, Duration::from_secs(2)) {
        jd_platform::instance::Taken::Held(g) => Some(g),
        jd_platform::instance::Taken::Unguarded(_) => None,
        jd_platform::instance::Taken::AlreadyRunning { .. } => {
            if args.iter().any(|a| a == "--pair" || a == "--unpair" || a == "--others") {
                eprintln!("Joinery Local AI is running: use its menu for this.");
                std::process::exit(1);
            }
            eprintln!("Joinery Local AI is already running.");
            std::process::exit(0);
        }
    };

    if cfg!(target_os = "macos") && !jla::host::apple_silicon() && std::env::var("JLA_OLLAMA_URL").is_err() {
        eprintln!("Joinery Local AI needs a Mac with Apple silicon.");
        std::process::exit(1);
    }

    if let Some(i) = args.iter().position(|a| a == "--unpair") {
        let store = Store::open(&dir).unwrap_or_else(|e| cannot_use(&dir, &e));
        match args.get(i + 1).filter(|a| !a.starts_with("--")) {
            Some(site) => {
                match jla::agent::leave_one(&store, site) {
                    Ok(true) => println!("Left {site}."),
                    Ok(false) => println!("This computer is not paired with {site}."),
                    Err(e) => {
                        eprintln!("{e}");
                        std::process::exit(1);
                    }
                }
            }
            None => match jla::agent::leave(&store) {
                Ok(()) => println!("Left every site."),
                Err(e) => {
                    eprintln!("{e}");
                    std::process::exit(1);
                }
            },
        }
        return;
    }

    if let Some(i) = args.iter().position(|a| a == "--others") {
        let done = match args.get(i + 1).map(String::as_str) {
            Some("on") => others::open_firewall()
                .and_then(|()| others::saved_key(&dir).map_or_else(|| others::save_new_key(&dir), Ok))
                .map(|key| others::told_now(&key)),
            Some("off") => others::delete_key(&dir).map(|()| "Other computers are not let in.\n".into()),
            _ => Err("--others needs on or off.".into()),
        };
        match done {
            Ok(said) => print!("{said}"),
            Err(e) => {
                eprintln!("{e}");
                std::process::exit(1);
            }
        }
        return;
    }

    let ollama = match std::env::var("JLA_OLLAMA_URL") {
        Ok(url) => Ollama::external(&url, Store::models_in(&dir)),
        Err(_) => match jla::bundled_ollama() {
            Some(exe) => {
                let ollama = Ollama::managed(exe, Store::models_in(&dir), Some(dir.join("ollama.log")));
                // This is the only copy of the app, so one running now was left behind.
                ollama.end_leftover();
                ollama
            }
            None => {
                eprintln!("Joinery Local AI's Ollama is missing from the app. Reinstall the app.");
                std::process::exit(1);
            }
        },
    };

    let splash = Splash::for_this_computer(&dir, &Store::models_in(&dir));
    if let Some(s) = &splash {
        s.end_leftover();
    }

    let status = jla::agent::first_status();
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
    let others = Arc::new(Others::new(&dir, others::PORT, status.clone(), tx.clone()));

    // The saved sign-ins are read on the worker's thread: macOS may ask the
    // person first, and the menu and app.log have to say so meanwhile.
    let worker = {
        let (dir, status) = (dir.clone(), status.clone());
        std::thread::spawn(move || {
            let store = jla::agent::while_it_waits(&status, || Store::open(&dir)).unwrap_or_else(|e| cannot_use(&dir, &e));
            Agent::new(store, ollama, status).with_splash(splash).run(rx)
        })
    };

    // Every change of state goes to app.log in the app's folder, for anyone
    // helping with a problem (and the code to approve, when pairing).
    {
        let (status, others) = (status.clone(), others.clone());
        let log = dir.join("app.log");
        if std::fs::metadata(&log).map(|m| m.len() > 1_000_000).unwrap_or(false) {
            let _ = std::fs::rename(&log, dir.join("app.log.1"));
        }
        std::thread::spawn(move || {
            use std::io::Write;
            let mut last = [String::new(), String::new()];
            loop {
                let lines = [describe(&status.lock().unwrap()), others.line().unwrap_or_default()];
                for (line, last) in lines.into_iter().zip(&mut last).filter(|(line, last)| line != *last) {
                    if let Ok(mut f) = std::fs::OpenOptions::new().create(true).append(true).open(&log) {
                        let _ = writeln!(f, "{} {}", unix_now(), if line.is_empty() { "Other computers are not let in" } else { &line });
                    }
                    *last = line;
                }
                std::thread::sleep(Duration::from_millis(500));
            }
        });
    }

    let has_tray = cfg!(any(target_os = "macos", target_os = "windows"));
    if args.iter().any(|a| a == "--headless") || !has_tray {
        run_headless(status, worker);
        others.close();
    } else {
        #[cfg(any(target_os = "macos", target_os = "windows"))]
        menu::run(status, others, tx);
    }
}

fn cannot_use(dir: &std::path::Path, e: &std::io::Error) -> ! {
    eprintln!("Joinery Local AI cannot use {}: {e}", dir.display());
    std::process::exit(1);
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
        State::Ready => format!(
            "Ready{}{}{}",
            s.model.as_deref().map(|m| format!(", running {m}")).unwrap_or_default(),
            if s.sites.len() > 1 { format!(" for {} sites", s.sites.len()) } else { String::new() },
            s.runner.as_deref().map(|r| format!(". {r}")).unwrap_or_default()
        ),
        State::Working => "Working on a request".into(),
        State::Problem(why) => format!("Needs attention: {why}"),
    }
}

#[cfg(any(target_os = "macos", target_os = "windows"))]
mod menu {
    //! The tray menu, the same on both systems; `os` is what differs: the
    //! event pump, the icon, the dialogs and removing the app.

    use super::{describe, Command, Extra, ExtraState, Others, State, Status};
    use std::sync::mpsc::Sender;
    use std::sync::{Arc, Mutex};
    use std::time::{Duration, Instant};
    use tray_icon::menu::{Menu, MenuEvent, MenuItem, PredefinedMenuItem};
    use tray_icon::TrayIcon;

    #[cfg(target_os = "macos")]
    use mac as os;
    #[cfg(target_os = "windows")]
    use win as os;

    struct Drawn {
        /// What the menu was drawn from: redrawn when it changes.
        key: String,
        /// Native item id, what it does, and the site it is for (empty for none).
        ids: Vec<(String, &'static str, String)>,
    }

    /// Everything the menu shows, as one string.
    fn key_of(s: &Status, line: &str, others: Option<&str>) -> String {
        let mut k = format!("{line}|{others:?}|{}", s.models.is_empty());
        for site in &s.sites {
            k.push_str(&format!("|{}|{}|{}", site.id, site.base, site.trouble));
        }
        for e in &s.extras {
            k.push_str(&format!("|{}|{:?}", e.model, e.state));
        }
        k
    }

    pub fn run(status: Arc<Mutex<Status>>, others: Arc<Others>, commands: Sender<Command>) {
        let Some(app) = os::start() else { return };
        let mut icon: Option<TrayIcon> = None;
        let mut drawn: Option<Drawn> = None;
        // Asked about in this run: one question a model, whatever comes of it.
        let mut asked: Vec<String> = Vec::new();
        // Models with a question on the screen now: never two for one model.
        let open: Arc<Mutex<Vec<String>>> = Arc::default();
        loop {
            let snapshot = status.lock().unwrap().clone();
            if let Some(e) = snapshot.extras.iter().find(|e| e.state == ExtraState::Ask && !asked.contains(&e.model)) {
                asked.push(e.model.clone());
                offer(e, commands.clone(), open.clone());
            }
            let line = describe(&snapshot);
            let others_line = others.line();
            let key = key_of(&snapshot, &line, others_line.as_deref());
            if drawn.as_ref().map(|d| d.key != key).unwrap_or(true) {
                drawn = Some(draw(&mut icon, &snapshot, others_line.as_deref(), line, key));
            }
            while let Ok(event) = MenuEvent::receiver().try_recv() {
                let Some(d) = &drawn else { continue };
                let Some((_, id, site_id)) = d.ids.iter().find(|(native, _, _)| *native == event.id.0) else { continue };
                let site = snapshot.sites.iter().find(|s| s.id == *site_id);
                match *id {
                    "pair" => {
                        if let Some(site) = os::ask_site(None) {
                            let _ = commands.send(Command::Pair(site));
                        }
                    }
                    "approve" => {
                        if let State::Pairing { url, .. } = &snapshot.state {
                            let _ = jd_platform::browser::open_url(url);
                        }
                    }
                    "open" => {
                        if let Some(site) = site {
                            let _ = jd_platform::browser::open_url(&format!("{}/admin/joinery_ai/computers", site.base));
                        }
                    }
                    "unpair" => {
                        if let Some(site) = site {
                            let q = format!("Leave {}? It will stop sending AI work to this {}. The downloaded model stays until you remove the app.", site.base, os::COMPUTER);
                            if os::confirm(&q, "Leave") {
                                let _ = commands.send(Command::Leave(site.id.clone()));
                            }
                        }
                    }
                    "extra-install" => {
                        if let Some(e) = snapshot.extras.iter().find(|e| e.model == *site_id) {
                            offer(e, commands.clone(), open.clone());
                        }
                    }
                    "extra-remove" => {
                        if let Some(e) = snapshot.extras.iter().find(|e| e.model == *site_id) {
                            if os::confirm(&format!("Remove {} from this {}? It frees {} GB. Sites using it go back to what else they have.", e.label, os::COMPUTER, e.download_gb), "Remove") {
                                let _ = commands.send(Command::RemoveExtra(e.model.clone()));
                            }
                        }
                    }
                    "others-on" => {
                        if os::confirm(&format!("Let other computers use the AI on this {}?\n\nPrograms such as Codex can then use it from computers on your home network or your Tailscale. They need a key, which this menu gives you. Their requests take turns with your sites' work.\n\nOnly Tailscale encrypts what they send, so use that on a network you share with strangers.{}", os::COMPUTER, os::OTHERS_NOTE), "Allow") {
                            tell_if_failed(jla::others::open_firewall().and_then(|()| others.switch_on()));
                        }
                    }
                    "others-codex" => os::copy(&others.codex_settings().unwrap_or_default()),
                    "others-key" => os::copy(&others.address_and_key().unwrap_or_default()),
                    "others-off" => {
                        if os::confirm("Stop letting other computers use this AI? Their key stops working for good: allowing them again makes a new one.", "Stop") {
                            tell_if_failed(others.switch_off());
                        }
                    }
                    "remove" => {
                        if os::confirm(os::REMOVE_QUESTION, "Remove") {
                            others.close();
                            let _ = commands.send(Command::LeaveAll);
                            std::thread::sleep(Duration::from_secs(2));
                            if os::remove_app() {
                                std::process::exit(0);
                            }
                        }
                    }
                    "quit" => {
                        others.close();
                        // The app's programs are ended before it goes. The sending
                        // fails once they are; a request under way may take longer.
                        let asked = Instant::now();
                        while commands.send(Command::Quit).is_ok() && asked.elapsed() < Duration::from_secs(15) {
                            std::thread::sleep(Duration::from_millis(100));
                        }
                        std::process::exit(0);
                    }
                    _ => {}
                }
            }
            os::pump(&app, Duration::from_millis(500));
        }
    }

    fn tell_if_failed(done: Result<(), String>) {
        if let Err(why) = done {
            os::tell(&why);
        }
    }

    /// Ask about an extra model, on a thread of its own: the question may stay
    /// open for days on a computer nobody sits at, and the menu goes on.
    /// A no is kept only when a person gave it; a question that could not be
    /// shown is asked again at the next start.
    fn offer(e: &Extra, commands: Sender<Command>, open: Arc<Mutex<Vec<String>>>) {
        {
            let mut open = open.lock().unwrap();
            if open.contains(&e.model) {
                return;
            }
            open.push(e.model.clone());
        }
        let question = format!(
            "Also install {}? ({} GB download)\n\n{} Your current model stays the default.",
            e.label, e.download_gb, e.about
        );
        let model = e.model.clone();
        std::thread::spawn(move || {
            let answer = os::ask(&question, "Install");
            open.lock().unwrap().retain(|m| *m != model);
            let _ = match answer {
                Some(true) => commands.send(Command::InstallExtra(model)),
                Some(false) => commands.send(Command::DeclineExtra(model)),
                None => Ok(()),
            };
        });
    }

    fn draw(icon: &mut Option<TrayIcon>, s: &Status, others: Option<&str>, line: String, key: String) -> Drawn {
        let menu = Menu::new();
        let mut ids = Vec::new();
        let mut add = |label: &str, id: &'static str, site: &str, enabled: bool| {
            let item = MenuItem::new(label, enabled, None);
            if !id.is_empty() {
                ids.push((item.id().0.clone(), id, site.to_string()));
            }
            let _ = menu.append(&item);
        };
        // The whole line is in the tooltip and app.log; the menu keeps to one
        // readable width.
        add(&jla::ollama::truncate(&line, 90), "", "", false);
        if matches!(s.state, State::Pairing { .. }) {
            add("Open the approval page", "approve", "", true);
        }
        // Each site, what is wrong with it if anything, and what can be done with it.
        for site in &s.sites {
            let _ = menu.append(&PredefinedMenuItem::separator());
            add(&jla::ollama::truncate(&site.base, 90), "", "", false);
            if !site.trouble.is_empty() {
                add(&jla::ollama::truncate(&format!("  {}", site.trouble), 90), "", "", false);
            }
            add("  Open Your Computers", "open", &site.id, true);
            add("  Leave", "unpair", &site.id, true);
        }
        let _ = menu.append(&PredefinedMenuItem::separator());
        add(if s.sites.is_empty() { "Pair with a site…" } else { "Add a site…" }, "pair", "", true);
        if !s.extras.is_empty() {
            let _ = menu.append(&PredefinedMenuItem::separator());
        }
        for e in &s.extras {
            match &e.state {
                ExtraState::Ask | ExtraState::Available => add(&format!("Install {} ({} GB)…", e.label, e.download_gb), "extra-install", &e.model, true),
                ExtraState::NoRoom(gb) => add(&format!("{} needs {gb} GB of free disk", e.label), "", "", false),
                ExtraState::Installing { percent, detail } => add(&jla::ollama::truncate(&format!("Installing {}: {detail} ({percent}%)", e.label), 90), "", "", false),
                ExtraState::Failed(why) => add(&jla::ollama::truncate(&format!("{} could not be installed: {why}", e.label), 90), "", "", false),
                ExtraState::Installed => add(&format!("Remove {}…", e.label), "extra-remove", &e.model, true),
            }
        }
        let _ = menu.append(&PredefinedMenuItem::separator());
        match others {
            Some(line) => {
                add(&jla::ollama::truncate(line, 90), "", "", false);
                add("  Copy the settings for Codex", "others-codex", "", !s.models.is_empty());
                add("  Copy the address and key", "others-key", "", true);
                add("  Stop letting them in…", "others-off", "", true);
            }
            None => add("Let other computers use this AI…", "others-on", "", true),
        }
        let _ = menu.append(&PredefinedMenuItem::separator());
        add(&format!("Remove from this {}…", os::COMPUTER), "remove", "", true);
        add("Quit Joinery Local AI", "quit", "", true);
        os::show(icon, menu, &s.state, &line);
        Drawn { key, ids }
    }

    #[cfg(target_os = "macos")]
    mod mac {
        use super::State;
        use objc2::rc::Retained;
        use objc2::MainThreadMarker;
        use objc2_app_kit::{NSApplication, NSApplicationActivationPolicy, NSEventMask};
        use objc2_foundation::{NSDate, NSDefaultRunLoopMode};
        use std::time::Duration;
        use tray_icon::menu::Menu;
        use tray_icon::{TrayIcon, TrayIconBuilder};

        pub const COMPUTER: &str = "Mac";
        pub const OTHERS_NOTE: &str = "";
        pub const REMOVE_QUESTION: &str = "Remove Joinery Local AI from this Mac? It leaves every site it is paired with, and the app and its downloaded model are deleted. macOS asks for an administrator password.";

        pub fn start() -> Option<Retained<NSApplication>> {
            let mtm = MainThreadMarker::new()?;
            let app = NSApplication::sharedApplication(mtm);
            app.setActivationPolicy(NSApplicationActivationPolicy::Accessory);
            app.finishLaunching();
            Some(app)
        }

        /// A text glyph in the menu bar.
        pub fn show(icon: &mut Option<TrayIcon>, menu: Menu, state: &State, line: &str) {
            let glyph = match state {
                State::Ready => "◉",
                State::Working => "◉•",
                State::Preparing { .. } => "◌",
                State::Problem(_) => "◉!",
                _ => "○",
            };
            match icon {
                Some(i) => {
                    let _ = i.set_menu(Some(Box::new(menu)));
                    let _ = i.set_title(Some(glyph));
                    let _ = i.set_tooltip(Some(line));
                }
                None => {
                    *icon = TrayIconBuilder::new().with_menu(Box::new(menu)).with_title(glyph).with_tooltip(line).build().ok();
                }
            }
        }

        pub fn pump(app: &NSApplication, timeout: Duration) {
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
        pub fn ask_site(current: Option<&str>) -> Option<String> {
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

        /// The question and the button reach the script as arguments, never as
        /// part of its text: some of the words are a site's.
        const ASK: [&str; 6] = [
            "-e",
            "on run argv",
            "-e",
            "button returned of (display dialog (item 1 of argv) with title \"Joinery Local AI\" buttons {\"Cancel\", (item 2 of argv)} default button \"Cancel\")",
            "-e",
            "end run",
        ];

        /// What the person chose; None when the question could not be shown.
        pub fn ask(question: &str, button: &str) -> Option<bool> {
            let out = std::process::Command::new("/usr/bin/osascript").args(ASK).args([question, button]).output().ok()?;
            if out.status.success() {
                return Some(String::from_utf8_lossy(&out.stdout).trim() == button);
            }
            // Cancel ends the script with AppleScript's error -128.
            String::from_utf8_lossy(&out.stderr).contains("(-128)").then_some(false)
        }

        pub fn confirm(question: &str, button: &str) -> bool {
            ask(question, button) == Some(true)
        }

        pub fn tell(what: &str) {
            const TELL: [&str; 6] = ["-e", "on run argv", "-e", "display dialog (item 1 of argv) with title \"Joinery Local AI\" buttons {\"OK\"} default button \"OK\"", "-e", "end run"];
            let _ = std::process::Command::new("/usr/bin/osascript").args(TELL).arg(what).output();
        }

        /// Put `text` on the clipboard.
        pub fn copy(text: &str) {
            jla::others::hand_to(std::process::Command::new("/usr/bin/pbcopy").env("LANG", "en_US.UTF-8"), text);
        }

        /// Run the bundled uninstaller through the system's administrator prompt.
        pub fn remove_app() -> bool {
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

    #[cfg(target_os = "windows")]
    mod win {
        use super::State;
        use std::time::{Duration, Instant};
        use tray_icon::menu::Menu;
        use tray_icon::{Icon, TrayIcon, TrayIconBuilder};
        use windows_sys::Win32::UI::WindowsAndMessaging::{
            DispatchMessageW, MessageBoxW, MsgWaitForMultipleObjects, PeekMessageW, TranslateMessage, IDYES, MB_DEFBUTTON2,
            MB_ICONQUESTION, MB_ICONWARNING, MB_SETFOREGROUND, MB_TOPMOST, MB_YESNO, MSG, PM_REMOVE, QS_ALLINPUT,
        };

        pub const COMPUTER: &str = "PC";
        pub const OTHERS_NOTE: &str = "\n\nWindows then asks for an administrator's permission, to open its firewall for this app.";
        pub const REMOVE_QUESTION: &str = "Remove Joinery Local AI from this PC? It leaves every site it is paired with, and the app, its Ollama and its downloaded model are deleted.";

        pub fn start() -> Option<()> {
            Some(())
        }

        /// A filled circle in the state's colour; the notification area shows
        /// only images.
        pub fn show(icon: &mut Option<TrayIcon>, menu: Menu, state: &State, line: &str) {
            let colour = match state {
                State::Ready | State::Working => (40, 170, 70),
                State::Preparing { .. } => (230, 160, 0),
                State::Problem(_) => (210, 50, 50),
                _ => (140, 140, 140),
            };
            let image = circle(colour);
            match icon {
                Some(i) => {
                    let _ = i.set_menu(Some(Box::new(menu)));
                    let _ = i.set_icon(image);
                    let _ = i.set_tooltip(Some(tooltip(line)));
                }
                None => {
                    let mut b = TrayIconBuilder::new().with_menu(Box::new(menu)).with_tooltip(tooltip(line)).with_menu_on_left_click(true);
                    if let Some(img) = image {
                        b = b.with_icon(img);
                    }
                    *icon = b.build().ok();
                }
            }
        }

        /// The notification area shows about 64 characters of a tooltip
        /// (seen on Windows 11); a longer one ends with "…" rather than mid-word.
        fn tooltip(line: &str) -> String {
            jla::ollama::truncate(line, 62)
        }

        /// 32×32 RGBA, the edge softened over one pixel.
        pub(crate) fn circle((r, g, b): (u8, u8, u8)) -> Option<Icon> {
            const N: u32 = 32;
            let mut px = Vec::with_capacity((N * N * 4) as usize);
            let c = (N as f32 - 1.0) / 2.0;
            let radius = N as f32 / 2.0 - 2.0;
            for y in 0..N {
                for x in 0..N {
                    let d = ((x as f32 - c).powi(2) + (y as f32 - c).powi(2)).sqrt();
                    let a = (radius + 0.5 - d).clamp(0.0, 1.0);
                    px.extend_from_slice(&[r, g, b, (a * 255.0) as u8]);
                }
            }
            Icon::from_rgba(px, N, N).ok()
        }

        pub fn pump(_: &(), timeout: Duration) {
            let deadline = Instant::now() + timeout;
            loop {
                // SAFETY: MSG is plain data, and every call gets a pointer to
                // this one live, writable value.
                let mut msg: MSG = unsafe { std::mem::zeroed() };
                while unsafe { PeekMessageW(&mut msg, std::ptr::null_mut(), 0, 0, PM_REMOVE) } != 0 {
                    unsafe {
                        TranslateMessage(&msg);
                        DispatchMessageW(&msg);
                    }
                }
                let left = deadline.saturating_duration_since(Instant::now());
                if left.is_zero() {
                    return;
                }
                // SAFETY: no handles, so the null array is never read.
                unsafe { MsgWaitForMultipleObjects(0, std::ptr::null(), 0, left.as_millis() as u32, QS_ALLINPUT) };
            }
        }

        /// Windows' own input box, through PowerShell started with no console.
        /// The current address reaches it through the environment, never
        /// through the script's text.
        pub fn ask_site(current: Option<&str>) -> Option<String> {
            let script = "Add-Type -AssemblyName Microsoft.VisualBasic; \
                [Console]::OutputEncoding = [Text.Encoding]::UTF8; \
                [Microsoft.VisualBasic.Interaction]::InputBox('The address of your Joinery site:', 'Joinery Local AI', $env:JLA_ASK_DEFAULT)";
            let out = jla::host::command("powershell.exe")
                .args(["-NoProfile", "-NonInteractive", "-ExecutionPolicy", "Bypass", "-Command", script])
                .env("JLA_ASK_DEFAULT", current.unwrap_or("https://"))
                .stdin(std::process::Stdio::null())
                .output()
                .ok()?;
            let site = String::from_utf8_lossy(&out.stdout).trim().to_string();
            (!site.is_empty() && site != "https://").then_some(site)
        }

        fn wide(s: &str) -> Vec<u16> {
            s.encode_utf16().chain(std::iter::once(0)).collect()
        }

        /// A Yes/No box; No is the default. `_button` names the Mac's button.
        /// None when it could not be shown.
        pub fn ask(question: &str, _button: &str) -> Option<bool> {
            let text = wide(question);
            let title = wide("Joinery Local AI");
            // SAFETY: both strings are NUL-terminated and live for the call.
            let answer = unsafe {
                MessageBoxW(std::ptr::null_mut(), text.as_ptr(), title.as_ptr(), MB_YESNO | MB_ICONQUESTION | MB_DEFBUTTON2 | MB_SETFOREGROUND | MB_TOPMOST)
            };
            (answer != 0).then_some(answer == IDYES)
        }

        pub fn confirm(question: &str, button: &str) -> bool {
            ask(question, button) == Some(true)
        }

        pub fn tell(what: &str) {
            let (text, title) = (wide(what), wide("Joinery Local AI"));
            // SAFETY: both strings are NUL-terminated and live for the call.
            unsafe { MessageBoxW(std::ptr::null_mut(), text.as_ptr(), title.as_ptr(), MB_ICONWARNING | MB_SETFOREGROUND | MB_TOPMOST) };
        }

        /// Put `text` on the clipboard.
        pub fn copy(text: &str) {
            jla::others::hand_to(&mut jla::host::command("clip.exe"), text);
        }

        /// Start the installer's uninstaller beside the program; it stops this
        /// app, leaves every site and deletes everything (the app exits first).
        pub fn remove_app() -> bool {
            let Ok(exe) = std::env::current_exe() else { return false };
            let Some(uninstaller) = exe.parent().map(|d| d.join("uninstall.exe")) else { return false };
            uninstaller.exists() && jla::host::command(&uninstaller).spawn().is_ok()
        }
    }
}
