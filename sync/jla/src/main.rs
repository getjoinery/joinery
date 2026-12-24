//! `joinery-local-ai`: the Joinery Local AI app.
//!
//! On a Mac it has a window, a Dock icon and a menu-bar item, on Windows a
//! notification area icon, showing what the app is doing and, for each site it
//! is paired with, Open Your Computers and Leave; then Add a site…. The window
//! opens when the app is opened, not when it starts at login. Elsewhere, or
//! with `--headless`, it runs in the foreground and prints each change.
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

use jla::agent::{Agent, Command, Status};
use jla::face::describe;
use jla::ollama::Ollama;
use jla::others::{self, Others};
use jla::splash::Splash;
use jla::store::Store;
use std::sync::mpsc;
use std::sync::{Arc, Mutex};
use std::time::Duration;

#[cfg(target_os = "macos")]
mod window;

/// In the app's folder: the app was opened while it runs, by a second copy
/// that then ended. The one running shows itself.
#[cfg(target_os = "macos")]
const SHOW: &str = "show";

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
            #[cfg(target_os = "macos")]
            let _ = std::fs::write(dir.join(SHOW), "");
            #[cfg(target_os = "windows")]
            if args.is_empty() {
                menu::say_where();
            }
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
        menu::run(&dir, status, others, tx);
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

#[cfg(any(target_os = "macos", target_os = "windows"))]
mod menu {
    //! The tray menu and the window, the same list on both systems; `os` is
    //! what differs: the event pump, the icon, the window, the dialogs and
    //! removing the app.

    use super::{Command, Others, Status};
    use jla::agent::{Extra, ExtraState, State};
    use jla::face::{self, Act, Item};
    use std::path::Path;
    use std::sync::mpsc::Sender;
    use std::sync::{Arc, Mutex};
    use std::time::{Duration, Instant};
    use tray_icon::menu::{Menu, MenuEvent, MenuItem, PredefinedMenuItem};
    use tray_icon::{Icon, TrayIcon};

    #[cfg(target_os = "macos")]
    use mac as os;
    #[cfg(target_os = "windows")]
    use win as os;

    #[cfg(target_os = "windows")]
    pub use win::say_where;

    /// What the menu and the window were drawn from: redrawn when it changes.
    #[derive(Clone, PartialEq)]
    struct Shown {
        state: State,
        line: String,
        details: String,
        items: Vec<Item>,
    }

    pub fn run(dir: &Path, status: Arc<Mutex<Status>>, others: Arc<Others>, commands: Sender<Command>) {
        let end = {
            let (others, commands) = (others.clone(), commands.clone());
            move || end(&others, &commands)
        };
        let Some(app) = os::start(dir, Box::new(end.clone())) else { return };
        let mut icon: Option<TrayIcon> = None;
        let mut shown: Option<Shown> = None;
        // Native item id, and what it does.
        let mut ids: Vec<(String, Act)> = Vec::new();
        // Asked about in this run: one question a model, whatever comes of it.
        let mut asked: Vec<String> = Vec::new();
        // Models with a question on the screen now: never two for one model.
        let open: Arc<Mutex<Vec<String>>> = Arc::default();
        let mut opened = false;
        loop {
            os::turn(|| {
                let snapshot = status.lock().unwrap().clone();
                if let Some(e) = snapshot.extras.iter().find(|e| e.state == ExtraState::Ask && !asked.contains(&e.model)) {
                    asked.push(e.model.clone());
                    offer(e, commands.clone(), open.clone());
                }
                // Looked up before the menu is drawn anew: what is clicked was in the
                // menu as it was, which stays open while the state goes on changing.
                let mut acts = os::pressed(&app);
                while let Ok(event) = MenuEvent::receiver().try_recv() {
                    acts.extend(ids.iter().find(|(native, _)| *native == event.id.0).map(|(_, act)| act.clone()));
                }
                let now = Shown {
                    state: snapshot.state.clone(),
                    line: face::describe(&snapshot),
                    details: face::details(&snapshot),
                    items: face::items(&snapshot, others.line().as_deref(), os::COMPUTER),
                };
                if shown.as_ref() != Some(&now) {
                    let menu;
                    (menu, ids) = draw(&now);
                    os::show(&app, &mut icon, menu, &now);
                    shown = Some(now.clone());
                }
                // Started at login the app stays out of the way, unless it needs somebody.
                if os::wanted(&app) || !opened && (!os::at_login() || face::waits_for_a_person(&snapshot.state)) {
                    opened = true;
                    os::open(&app, &now);
                }
                for act in acts {
                    let base = |id: &str| snapshot.sites.iter().find(|s| s.id == id).map(|s| s.base.clone());
                    let extra = |model: &str| snapshot.extras.iter().find(|e| e.model == model);
                    match act {
                        Act::Pair => {
                            if let Some(site) = os::ask_site(None) {
                                let _ = commands.send(Command::Pair(site));
                            }
                        }
                        Act::Approve => {
                            if let State::Pairing { url, .. } = &snapshot.state {
                                let _ = jd_platform::browser::open_url(url);
                            }
                        }
                        Act::Open(id) => {
                            if let Some(base) = base(&id) {
                                let _ = jd_platform::browser::open_url(&format!("{base}/admin/joinery_ai/computers"));
                            }
                        }
                        Act::Leave(id) => {
                            if let Some(base) = base(&id) {
                                let q = format!("Leave {base}? It will stop sending AI work to this {}. The downloaded model stays until you remove the app.", os::COMPUTER);
                                if os::confirm(&q, "Leave") {
                                    let _ = commands.send(Command::Leave(id));
                                }
                            }
                        }
                        Act::InstallExtra(model) => {
                            if let Some(e) = extra(&model) {
                                offer(e, commands.clone(), open.clone());
                            }
                        }
                        Act::RemoveExtra(model) => {
                            if let Some(e) = extra(&model) {
                                if os::confirm(&format!("Remove {} from this {}? It frees {} GB. Sites using it go back to what else they have.", e.label, os::COMPUTER, e.download_gb), "Remove") {
                                    let _ = commands.send(Command::RemoveExtra(model));
                                }
                            }
                        }
                        Act::OthersOn => {
                            if os::confirm(&format!("Let other computers use the AI on this {}?\n\nPrograms such as Codex can then use it from computers on your home network or your Tailscale. They need a key, which you can copy here afterwards. Their requests take turns with your sites' work.\n\nOnly Tailscale encrypts what they send, so use that on a network you share with strangers.{}", os::COMPUTER, os::OTHERS_NOTE), "Allow") {
                                tell_if_failed(jla::others::open_firewall().and_then(|()| others.switch_on()));
                            }
                        }
                        Act::CopyCodex => {
                            if let Some((address, or)) = others.whole_address() {
                                os::copy(&address);
                                let or = or.map(|or| format!("\n\n{or}")).unwrap_or_default();
                                os::tell(&format!("The address for Codex is copied.\n\nIn the Codex app on the other computer, open Settings, then Model Providers, then Add, and pick Gateway or custom provider. Name it Joinery Local AI, paste the address as the Base URL, and leave the box for an API key empty. Switch on Set as current provider and save.{or}\n\nThe address contains the key, so send it in a private way. Codex shows it in some of its error messages: take it out before you pass one on."), false);
                            }
                        }
                        Act::CopyKey => {
                            if let Some(text) = others.address_and_key() {
                                os::copy(&text);
                                os::tell("The address and key are copied.\n\nPaste them where the other program asks for them. Whoever has the key can use this AI, so send it in a private way.", false);
                            }
                        }
                        Act::OthersOff => {
                            if os::confirm("Stop letting other computers use this AI? Their key stops working for good: allowing them again makes a new one.", "Stop") {
                                tell_if_failed(others.switch_off());
                            }
                        }
                        Act::Remove => {
                            if os::confirm(os::REMOVE_QUESTION, "Remove") {
                                others.close();
                                let _ = commands.send(Command::LeaveAll);
                                std::thread::sleep(Duration::from_secs(2));
                                if os::remove_app() {
                                    std::process::exit(0);
                                }
                            }
                        }
                        Act::Quit => {
                            end();
                            std::process::exit(0);
                        }
                    }
                }
                os::pump(&app, Duration::from_millis(500));
            });
        }
    }

    /// End the app's programs before it goes. The sending fails once they are;
    /// a request under way may take longer.
    fn end(others: &Others, commands: &Sender<Command>) {
        others.close();
        let asked = Instant::now();
        while commands.send(Command::Quit).is_ok() && asked.elapsed() < Duration::from_secs(15) {
            std::thread::sleep(Duration::from_millis(100));
        }
    }

    fn tell_if_failed(done: Result<(), String>) {
        if let Err(why) = done {
            os::tell(&why, true);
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

    fn draw(now: &Shown) -> (Menu, Vec<(String, Act)>) {
        let menu = Menu::new();
        let mut ids = Vec::new();
        let words = |text: &str| {
            let _ = menu.append(&MenuItem::new(text, false, None));
        };
        // The whole line is in the tooltip and app.log; the menu keeps to one
        // readable width.
        words(&jla::ollama::truncate(&now.line, 90));
        for item in &now.items {
            if item.gap {
                let _ = menu.append(&PredefinedMenuItem::separator());
            }
            let indent = if item.text.is_empty() { "" } else { "  " };
            if !item.text.is_empty() {
                words(&item.text);
            }
            if !item.note.is_empty() {
                words(&format!("  {}", item.note));
            }
            for b in &item.buttons {
                let line = MenuItem::new(format!("{indent}{}", b.label), b.enabled, None);
                ids.push((line.id().0.clone(), b.act.clone()));
                let _ = menu.append(&line);
            }
        }
        (menu, ids)
    }

    /// A picture `build.rs` drew.
    fn picture(rgba: &[u8], side: u32) -> Option<Icon> {
        Icon::from_rgba(rgba.to_vec(), side, side).ok()
    }

    #[cfg(target_os = "macos")]
    mod mac {
        use super::super::{window, SHOW};
        use super::{picture, Act, Shown, State};
        use objc2::rc::{autoreleasepool, Retained};
        use objc2::MainThreadMarker;
        use objc2_app_kit::{NSApplication, NSApplicationActivationPolicy, NSEventMask};
        use objc2_foundation::{NSDate, NSDefaultRunLoopMode};
        use std::path::{Path, PathBuf};
        use std::time::Duration;
        use tray_icon::menu::{Menu, PredefinedMenuItem, Submenu};
        use tray_icon::{TrayIcon, TrayIconBuilder};

        pub use window::confirm;

        pub const COMPUTER: &str = "Mac";
        pub const OTHERS_NOTE: &str = "";
        pub const REMOVE_QUESTION: &str = "Remove Joinery Local AI from this Mac? It leaves every site it is paired with, and the app and its downloaded model are deleted. macOS asks for an administrator password.";

        pub struct App {
            app: Retained<NSApplication>,
            window: window::Window,
            show: PathBuf,
            /// The app's own menu, in the menu bar while its window is in front.
            _menu: Menu,
        }

        pub fn start(dir: &Path, end: Box<dyn Fn()>) -> Option<App> {
            let mtm = MainThreadMarker::new()?;
            let app = NSApplication::sharedApplication(mtm);
            app.setActivationPolicy(NSApplicationActivationPolicy::Regular);
            let window = window::Window::new(&app, mtm);
            window.on_end(end);
            let menu = Menu::new();
            let own = Submenu::new("Joinery Local AI", true);
            let _ = own.append_items(&[&PredefinedMenuItem::hide(None), &PredefinedMenuItem::separator(), &PredefinedMenuItem::quit(None)]);
            let edit = Submenu::new("Edit", true);
            let _ = edit.append_items(&[
                &PredefinedMenuItem::cut(None),
                &PredefinedMenuItem::copy(None),
                &PredefinedMenuItem::paste(None),
                &PredefinedMenuItem::select_all(None),
            ]);
            let windows = Submenu::new("Window", true);
            let _ = windows.append_items(&[&PredefinedMenuItem::minimize(None), &PredefinedMenuItem::close_window(None)]);
            let _ = menu.append_items(&[&own, &edit, &windows]);
            menu.init_for_nsapp();
            let show = dir.join(SHOW);
            let _ = std::fs::remove_file(&show);
            app.finishLaunching();
            Some(App { app, window, show, _menu: menu })
        }

        /// One turn of the app's loop. Nothing else empties the main thread's
        /// pool, since the loop is the app's own: without this everything AppKit
        /// hands out in it, menus and windows, would stay in memory.
        pub fn turn(turn: impl FnOnce()) {
            autoreleasepool(|_| turn());
        }

        /// Started by the login item, not by a person.
        pub fn at_login() -> bool {
            std::env::var("XPC_SERVICE_NAME").is_ok_and(|name| name == "com.getjoinery.localai")
        }

        pub fn open(app: &App, now: &Shown) {
            draw(app, now);
            app.window.open(&app.app);
        }

        fn draw(app: &App, now: &Shown) {
            app.window.draw(&app.app, jla::face::headline(&now.state), &now.details, &now.items);
        }

        pub fn wanted(app: &App) -> bool {
            app.window.wanted() | std::fs::remove_file(&app.show).is_ok()
        }

        pub fn pressed(app: &App) -> Vec<Act> {
            app.window.pressed()
        }

        /// The window, and the Joinery J in the menu bar with a sign beside it
        /// while there is something to say.
        pub fn show(app: &App, icon: &mut Option<TrayIcon>, menu: Menu, now: &Shown) {
            // Closed, it is drawn when it opens.
            if app.window.is_out() {
                draw(app, now);
            }
            let line = &now.line;
            let sign = match now.state {
                State::Ready => "",
                State::Working => "•",
                State::Problem(_) => "!",
                _ => "…",
            };
            match icon {
                Some(i) => {
                    i.set_menu(Some(Box::new(menu)));
                    i.set_title(Some(sign));
                    let _ = i.set_tooltip(Some(line));
                }
                None => {
                    let mut b = TrayIconBuilder::new().with_menu(Box::new(menu)).with_title(sign).with_tooltip(line).with_icon_as_template(true);
                    if let Some(j) = picture(include_bytes!(concat!(env!("OUT_DIR"), "/menu.rgba")), 36) {
                        b = b.with_icon(j);
                    }
                    *icon = b.build().ok();
                }
            }
        }

        pub fn pump(app: &App, timeout: Duration) {
            let until = NSDate::dateWithTimeIntervalSinceNow(timeout.as_secs_f64());
            // SAFETY: an immutable string constant AppKit exports for this argument.
            let mode = unsafe { NSDefaultRunLoopMode };
            while let Some(event) = app.app.nextEventMatchingMask_untilDate_inMode_dequeue(NSEventMask::Any, Some(&until), mode, true) {
                app.app.sendEvent(&event);
                app.app.updateWindows();
                if app.window.has_news() || until.timeIntervalSinceNow() <= 0.0 {
                    break;
                }
            }
        }

        pub fn ask_site(current: Option<&str>) -> Option<String> {
            window::ask_line("The address of your Joinery site:", current.unwrap_or("https://"), "Pair")
        }

        pub fn tell(what: &str, _trouble: bool) {
            window::tell(what);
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

        /// Ask from a thread that is not the main one, through osascript: the
        /// question may stay open for days and the window goes on. What the
        /// person chose; None when the question could not be shown.
        pub fn ask(question: &str, button: &str) -> Option<bool> {
            let out = std::process::Command::new("/usr/bin/osascript").args(ASK).args([question, button]).output().ok()?;
            if out.status.success() {
                return Some(String::from_utf8_lossy(&out.stdout).trim() == button);
            }
            // Cancel ends the script with AppleScript's error -128.
            String::from_utf8_lossy(&out.stderr).contains("(-128)").then_some(false)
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
        use super::{picture, Act, Shown, State};
        use std::path::Path;
        use std::time::{Duration, Instant};
        use tray_icon::menu::Menu;
        use tray_icon::{TrayIcon, TrayIconBuilder};
        use windows_sys::Win32::UI::WindowsAndMessaging::{
            DispatchMessageW, MessageBoxW, MsgWaitForMultipleObjects, PeekMessageW, TranslateMessage, IDYES, MB_DEFBUTTON2,
            MB_ICONINFORMATION, MB_ICONQUESTION, MB_ICONWARNING, MB_SETFOREGROUND, MB_TOPMOST, MB_YESNO, MSG, PM_REMOVE, QS_ALLINPUT,
        };

        pub const COMPUTER: &str = "PC";
        pub const OTHERS_NOTE: &str = "\n\nWindows then asks for an administrator's permission, to open its firewall for this app.";
        pub const REMOVE_QUESTION: &str = "Remove Joinery Local AI from this PC? It leaves every site it is paired with, and the app, its Ollama and its downloaded model are deleted.";

        pub fn start(_: &Path, _: Box<dyn Fn()>) -> Option<()> {
            Some(())
        }

        pub fn turn(turn: impl FnOnce()) {
            turn();
        }

        /// There is no window here; opening the app again says where its icon is.
        pub fn at_login() -> bool {
            true
        }

        pub fn open(_: &(), _: &Shown) {}

        pub fn wanted(_: &()) -> bool {
            false
        }

        pub fn pressed(_: &()) -> Vec<Act> {
            Vec::new()
        }

        /// For somebody who opens the app while it runs.
        pub fn say_where() {
            tell("Joinery Local AI is running.\n\nIts icon, a J, is at the right end of the taskbar, near the clock. If you do not see it, click the small arrow (^) there. Click the icon to see what the app is doing and what you can do.", false);
        }

        /// The app icon in the state's colour; the notification area shows only
        /// images.
        pub fn show(_: &(), icon: &mut Option<TrayIcon>, menu: Menu, now: &Shown) {
            let line = &now.line;
            let image = match now.state {
                State::Ready | State::Working => picture(include_bytes!(concat!(env!("OUT_DIR"), "/ready.rgba")), 32),
                State::Preparing { .. } => picture(include_bytes!(concat!(env!("OUT_DIR"), "/busy.rgba")), 32),
                State::Problem(_) => picture(include_bytes!(concat!(env!("OUT_DIR"), "/trouble.rgba")), 32),
                _ => picture(include_bytes!(concat!(env!("OUT_DIR"), "/idle.rgba")), 32),
            };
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

        pub fn tell(what: &str, trouble: bool) {
            let sign = if trouble { MB_ICONWARNING } else { MB_ICONINFORMATION };
            let (text, title) = (wide(what), wide("Joinery Local AI"));
            // SAFETY: both strings are NUL-terminated and live for the call.
            unsafe { MessageBoxW(std::ptr::null_mut(), text.as_ptr(), title.as_ptr(), sign | MB_SETFOREGROUND | MB_TOPMOST) };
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
