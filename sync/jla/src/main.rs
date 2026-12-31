//! `joinery-local-ai`: the Joinery Local AI app.
//!
//! It has a window, and an icon with a menu: in the Mac's menu bar, or in
//! Windows' notification area. They show what the app is doing, the addresses to
//! give a program, and the sites it is paired with. The window opens when the
//! app is opened and on its very first start, not when it starts at login.
//! Elsewhere, or with `--headless`, it runs in the foreground and prints each
//! change.
//!
//!   joinery-local-ai                   run
//!   joinery-local-ai --pair SITE       run, pairing with SITE as well
//!   joinery-local-ai --unpair SITE     leave SITE and exit
//!   joinery-local-ai --unpair          leave every site and exit
//!
//!   joinery-local-ai --at-login        run, with the window shut (Windows'
//!                                      logon entry; a Mac tells by itself)
//!   joinery-local-ai --others on       let programs on the network use this AI,
//!                                      print the address they need, and exit
//!   joinery-local-ai --others off      let no program in any more and exit
//!   joinery-local-ai --version         print the version and exit
//!
//! `--pair`, `--unpair` and `--others` are for when the app is not running;
//! while it is, its menu does them.
//!
//! `JLA_OLLAMA_URL` points it at an Ollama something else runs (development);
//! otherwise it runs its own, the copy it downloads (`JLA_OLLAMA` names
//! another). On an M1 or M2 Mac Splash, downloaded the same way, answers where
//! it can (`JLA_SPLASH` names another folder for it).

// A tray program: no console window of its own on Windows. `--headless` output
// is read through a pipe.
#![cfg_attr(windows, windows_subsystem = "windows")]

use jla::agent::{Agent, Command, Status};
use jla::face::{describe, updates_line};
use jla::ollama::Ollama;
use jla::others::{self, Others};
use jla::splash::Splash;
use jla::store::Store;
use std::sync::mpsc;
use std::sync::{Arc, Mutex};
use std::time::Duration;

#[cfg(target_os = "macos")]
mod window;
#[cfg(target_os = "windows")]
#[path = "window_win.rs"]
mod window;

/// In the app's folder: the app was opened while it runs, by a second copy
/// that then ended. The one running shows itself.
#[cfg(any(target_os = "macos", target_os = "windows"))]
const SHOW: &str = "show";

fn main() {
    let args: Vec<String> = std::env::args().skip(1).collect();
    if args.iter().any(|a| a == "--version") {
        println!("{}", env!("CARGO_PKG_VERSION"));
        return;
    }
    #[cfg(target_os = "macos")]
    jla::host::more_connections();
    let dir = Store::default_dir();
    if let Err(e) = std::fs::create_dir_all(&dir) {
        cannot_use(&dir, &e);
    }
    // Before the wait for the lock, so a window that is asked for comes at once.
    // With no other copy, this one takes the file away when it starts.
    #[cfg(target_os = "windows")]
    if args.is_empty() {
        window::let_another_come_forward();
        let _ = std::fs::write(dir.join(SHOW), "");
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
                    Ok(false) => println!("This computer is not added to {site}."),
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
                .and_then(|()| others::save_on(&dir))
                .map(|address| format!("{address}\n")),
            Some("off") => others::save_off(&dir).map(|()| "No program is let in.\n".into()),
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
        Err(_) => match jla::own_ollama() {
            Some(exe) => {
                let ollama = Ollama::managed(exe, Store::models_in(&dir), Some(dir.join("ollama.log")));
                // This is the only copy of the app, so one running now was left behind.
                ollama.end_leftover();
                ollama
            }
            None => {
                eprintln!("Joinery Local AI has no Ollama for this kind of computer.");
                std::process::exit(1);
            }
        },
    };

    let splash = Splash::for_this_computer(&dir, &Store::models_in(&dir));
    if let Some(s) = &splash {
        s.end_leftover();
    }

    // Asked before the agent keeps anything.
    #[cfg(any(target_os = "macos", target_os = "windows"))]
    let (first, undecided) = (!dir.join("config.json").exists(), others::undecided(&dir));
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
            let mut last = [String::new(), String::new(), String::new()];
            loop {
                let snapshot = status.lock().unwrap().clone();
                let lines = [describe(&snapshot), others.line().unwrap_or_default(), updates_line(&snapshot).unwrap_or_default()];
                let nothing = ["", "No other program is let in", "No update is on offer"];
                for ((line, last), nothing) in lines.into_iter().zip(&mut last).zip(nothing).filter(|((line, last), _)| line != *last) {
                    if let Ok(mut f) = std::fs::OpenOptions::new().create(true).append(true).open(&log) {
                        let _ = writeln!(f, "{} {}", unix_now(), if line.is_empty() { nothing } else { &line });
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
        menu::run(&dir, first, undecided, status, others, tx);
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
    use jla::agent::{Extra, ExtraState, ProgramAddress, State};
    use jla::face::{self, Act, Item};
    use std::path::Path;
    use std::sync::mpsc::{channel, Receiver, Sender, TryRecvError};
    use std::sync::{Arc, Mutex};
    use std::time::{Duration, Instant};
    use tray_icon::menu::{Menu, MenuEvent, MenuItem, PredefinedMenuItem};
    use tray_icon::{Icon, TrayIcon};

    #[cfg(target_os = "macos")]
    use mac as os;
    #[cfg(target_os = "windows")]
    use win as os;

    /// What the menu and the window were drawn from: redrawn when it changes.
    #[derive(Clone, PartialEq)]
    struct Shown {
        state: State,
        line: String,
        details: String,
        /// A newer version is on offer.
        update: bool,
        items: Vec<Item>,
    }

    /// `first` is the first start of a new installation. `undecided`: nobody
    /// has said yet whether programs are let in.
    pub fn run(dir: &Path, first: bool, undecided: bool, status: Arc<Mutex<Status>>, others: Arc<Others>, commands: Sender<Command>) {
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
        let mut first_address = undecided;
        // New addresses asked of a site: the agent gets them between two answers of the AI.
        let mut coming: Vec<Receiver<Result<String, String>>> = Vec::new();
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
                    update: face::offers_update(&snapshot),
                    items: face::items(&snapshot, others.address().as_ref(), os::COMPUTER),
                };
                if shown.as_ref() != Some(&now) {
                    let menu;
                    (menu, ids) = draw(&now);
                    os::show(&app, &mut icon, menu, &now);
                    shown = Some(now.clone());
                }
                // Started at login the app stays out of the way, unless it needs somebody.
                if os::wanted(&app) || !opened && (first || !os::at_login() || face::waits_for_a_person(&snapshot.state)) {
                    opened = true;
                    os::open(&app, &now);
                }
                // A new installation lets them in as soon as it has chosen a
                // model, which a computer that is too small never does.
                if first_address && snapshot.model.is_some() {
                    first_address = false;
                    os::first_address(&others);
                }
                coming.retain(|answer| match answer.try_recv() {
                    Ok(Ok(whole)) => {
                        copy_site_address(&whole);
                        false
                    }
                    Ok(Err(why)) => {
                        os::tell(&format!("There is no new address: {why}"), true);
                        false
                    }
                    Err(e) => e == TryRecvError::Empty,
                });
                for act in acts {
                    let base = |id: &str| snapshot.sites.iter().find(|s| s.id == id).map(|s| s.base.clone());
                    let extra = |model: &str| snapshot.extras.iter().find(|e| e.model == model);
                    match act {
                        Act::Pair => {
                            if let Some(site) = os::ask_line(&face::site_question(snapshot.sites.is_empty(), os::COMPUTER), "https://", "Connect") {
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
                                let _ = jd_platform::browser::open_url(&format!("{base}/admin/joinery_ai/computers?add"));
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
                        Act::AddressOn => tell_if_failed(os::let_in(&others)),
                        Act::Copy => copy_address(&others),
                        Act::CopySite(id) => {
                            if let Some(ProgramAddress::Known(given)) = snapshot.sites.iter().find(|s| s.id == id).map(|s| &s.address) {
                                copy_site_address(&given.whole);
                            }
                        }
                        Act::NewSiteAddress(id) => {
                            let ends = snapshot.sites.iter().find(|s| s.id == id).and_then(|s| match s.address {
                                ProgramAddress::Known(_) => Some(ANOTHER),
                                ProgramAddress::Gone { live: true, .. } => Some(IN_PLACE),
                                _ => None,
                            });
                            if ends.is_none_or(|question| os::confirm(question, "New address")) {
                                let (tell, answer) = channel();
                                let _ = commands.send(Command::NewAddress(id, tell));
                                coming.push(answer);
                                if snapshot.state == State::Working {
                                    os::tell("The new address comes once your AI has finished the answer it is on.", false);
                                }
                            }
                        }
                        Act::NewAddress => {
                            if os::confirm(ANOTHER, "New address") {
                                match others.new_address() {
                                    Ok(()) => copy_address(&others),
                                    Err(why) => os::tell(&why, true),
                                }
                            }
                        }
                        Act::AddressOff => {
                            let sites = if snapshot.sites.is_empty() { "" } else { " Your sites go on using it." };
                            if os::confirm(&format!("Stop other programs from using this AI?\n\nThe address stops working for good: allow them again and you get a new one.{sites}"), "Stop") {
                                tell_if_failed(others.switch_off());
                            }
                        }
                        Act::SearchSite(base) => {
                            let _ = jd_platform::browser::open_url(&face::search_settings(&base));
                        }
                        Act::SearchKey => {
                            if let Some(key) = os::ask_line(face::SEARCH_KEY_QUESTION, "", "Try it") {
                                let _ = commands.send(Command::SearchKey(key));
                            }
                        }
                        Act::SearchKeyRemove => {
                            if os::confirm("Remove the Brave key?\n\nPrograms can then search the web only through a Joinery site that does it. The key itself stays valid at Brave.", "Remove") {
                                let _ = commands.send(Command::SearchKeyRemove);
                            }
                        }
                        Act::Update(what, version) => {
                            let _ = commands.send(Command::Update(what, version));
                        }
                        Act::PutOff(what) => {
                            let _ = commands.send(Command::PutOff(what));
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

    /// Asked before an address is replaced.
    const ANOTHER: &str = "Make a new address?\n\nUse this when the address got into the wrong hands. Programs with the old one stop working until you paste the new one.";

    /// The same, where the one it ends is not kept here.
    const IN_PLACE: &str = "Make a new address?\n\nThe site gave one before that is not kept here. Programs that have it stop working until you paste the new one.";

    /// Copy the address a site gives for programs and say what to do with it.
    fn copy_site_address(whole: &str) {
        os::copy(whole);
        say_copied(&format!("It works at home and away, while this {} is on. {WHOEVER}", os::COMPUTER));
    }

    const WHOEVER: &str = "Whoever has it can use this AI, so send it in a private way, and take it out of an error message before you pass one on.";

    fn say_copied(reach: &str) {
        os::tell(&format!("The address is copied.\n\nPaste it where your program asks for the address of your own AI, often called Base URL or API URL. If it also wants a key or a model, type anything.\n\n{reach}"), false);
    }

    /// Copy the address at home and say what to do with it.
    fn copy_address(others: &Others) {
        let Some(Ok(address)) = others.address() else { return };
        os::copy(&address.whole);
        others.copied(&address);
        let reach = match !address.alone {
            true => format!("It works on your home network, while this {} is on. {WHOEVER}", os::COMPUTER),
            false => format!("It works in programs on this {}.", os::COMPUTER),
        };
        let tailscale = address.tailscale.map(|t| format!("\n\nFor a computer on your Tailscale, put {t} in place of {}. That works away from home too.", address.place)).unwrap_or_default();
        say_copied(&format!("{reach}{tailscale}"));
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

    /// A picture `build.rs` drew. Two pixels to a point: the menu bar draws its
    /// 36 as 18 points. Windows has no points and does not read it.
    fn picture(rgba: &[u8], side: u32) -> Option<Icon> {
        Icon::from_rgba_with_scale(rgba.to_vec(), side, side, 2.0).ok()
    }

    #[cfg(target_os = "macos")]
    mod mac {
        use super::super::{window, Others, SHOW};
        use super::{picture, Act, Shown, State};
        use objc2::rc::{autoreleasepool, Retained};
        use objc2::MainThreadMarker;
        use objc2_app_kit::{NSApplication, NSApplicationActivationPolicy, NSEventMask};
        use objc2_foundation::{NSDate, NSDefaultRunLoopMode};
        use std::path::{Path, PathBuf};
        use std::sync::Arc;
        use std::time::Duration;
        use tray_icon::menu::{Menu, PredefinedMenuItem, Submenu};
        use tray_icon::{TrayIcon, TrayIconBuilder};

        pub use window::confirm;

        pub const COMPUTER: &str = "Mac";
        pub const REMOVE_QUESTION: &str = "Remove Joinery Local AI from this Mac? It leaves every site it was added to, and the app and its downloaded model are deleted. macOS asks for an administrator password.";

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
                State::Ready if now.update => "↑",
                State::Ready => "",
                State::Working => "•",
                State::Problem(_) | State::TooSmall(_) => "!",
                _ => "…",
            };
            match icon {
                Some(i) => {
                    i.set_menu(Some(Box::new(menu)));
                    i.set_title(Some(sign));
                    let _ = i.set_tooltip(Some(line));
                }
                None => {
                    let mut b = TrayIconBuilder::new().with_menu(Box::new(menu)).with_title(sign).with_tooltip(line);
                    if let Some(j) = picture(include_bytes!(concat!(env!("OUT_DIR"), "/menu.rgba")), 36) {
                        b = b.with_icon_templated(j);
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

        pub fn ask_line(question: &str, start: &str, button: &str) -> Option<String> {
            window::ask_line(question, start, button)
        }

        pub fn tell(what: &str, _trouble: bool) {
            window::tell(what);
        }

        /// The window says what it is for. A Mac whose own firewall is on asks.
        pub fn first_address(others: &Arc<Others>) {
            super::tell_if_failed(others.switch_on(true));
        }

        pub fn let_in(others: &Arc<Others>) -> Result<(), String> {
            let question = "Let other programs use this AI?\n\nYou get an address to paste into them. It works on this Mac and on your home network, for whoever has it. What they send is not encrypted, so do not use it on a network you share with strangers.";
            if !confirm(question, "Allow") {
                return Ok(());
            }
            others.switch_on(true)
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
        use super::super::{window, Others, SHOW};
        use super::{picture, Act, Shown, State};
        use std::path::{Path, PathBuf};
        use std::sync::atomic::{AtomicBool, Ordering};
        use std::sync::Arc;
        use std::time::{Duration, Instant};
        use tray_icon::menu::Menu;
        use tray_icon::{MouseButton, MouseButtonState, TrayIcon, TrayIconBuilder, TrayIconEvent};
        use windows_sys::Win32::UI::WindowsAndMessaging::{
            DispatchMessageW, MessageBoxW, MsgWaitForMultipleObjects, PeekMessageW, TranslateMessage, IDYES, MB_DEFBUTTON2,
            MB_ICONINFORMATION, MB_ICONQUESTION, MB_ICONWARNING, MB_SETFOREGROUND, MB_TOPMOST, MB_YESNO, MSG, PM_REMOVE, QS_ALLINPUT,
        };

        pub const COMPUTER: &str = "PC";
        pub const REMOVE_QUESTION: &str = "Remove Joinery Local AI from this PC? It leaves every site it was added to, and the app, its Ollama and its downloaded model are deleted.";

        /// The icon was clicked with the left button; the right one opens the menu.
        static CLICKED: AtomicBool = AtomicBool::new(false);

        pub struct App {
            window: window::Window,
            show: PathBuf,
        }

        pub fn start(dir: &Path, _end: Box<dyn Fn()>) -> Option<App> {
            let show = dir.join(SHOW);
            let _ = std::fs::remove_file(&show);
            TrayIconEvent::set_event_handler(Some(|event| {
                if matches!(event, TrayIconEvent::Click { button: MouseButton::Left, button_state: MouseButtonState::Up, .. }) {
                    CLICKED.store(true, Ordering::SeqCst);
                }
            }));
            Some(App { window: window::Window::new()?, show })
        }

        pub fn turn(turn: impl FnOnce()) {
            turn();
        }

        /// Started by the logon entry, not by a person.
        pub fn at_login() -> bool {
            std::env::args().any(|a| a == "--at-login")
        }

        pub fn open(app: &App, now: &Shown) {
            draw(app, now);
            app.window.open();
        }

        fn draw(app: &App, now: &Shown) {
            app.window.draw(jla::face::headline(&now.state), &now.details, &now.items);
        }

        /// The icon was clicked, or the app opened while it runs.
        pub fn wanted(app: &App) -> bool {
            CLICKED.swap(false, Ordering::SeqCst) | std::fs::remove_file(&app.show).is_ok()
        }

        pub fn pressed(app: &App) -> Vec<Act> {
            app.window.pressed()
        }

        /// This PC's own programs at once. Those of other computers take an
        /// administrator, so that is asked, on a thread of its own: the
        /// question may stay open and the window goes on.
        pub fn first_address(others: &Arc<Others>) {
            super::tell_if_failed(others.switch_on(false));
            let others = others.clone();
            std::thread::spawn(move || super::tell_if_failed(let_in(&others)));
        }

        /// Without its question answered with yes, for this PC alone.
        pub fn let_in(others: &Arc<Others>) -> Result<(), String> {
            if !others.is_on() {
                others.switch_on(false)?;
            }
            let question = "Do you want to use this AI from other computers at home too?\n\nYes: they can use it with the address you copy here. Windows then asks for an administrator's permission. What they send is not encrypted, so do not do this on a network you share with strangers.\n\nNo: only programs on this PC can use it. You can change this later.";
            if ask(question, "") == Some(true) {
                window::meanwhile(jla::others::open_firewall)?;
                others.switch_on(true)?;
            }
            Ok(())
        }

        /// The app icon in the state's colour; the notification area shows only
        /// images.
        pub fn show(app: &App, icon: &mut Option<TrayIcon>, menu: Menu, now: &Shown) {
            // One nobody sees is drawn when it is opened.
            if app.window.is_out() {
                draw(app, now);
            }
            // The icon has no room for a sign, so an update is said in words.
            let line = &if now.update { format!("Update ready. {}", now.line) } else { now.line.clone() };
            let image = match now.state {
                State::Ready | State::Working => picture(include_bytes!(concat!(env!("OUT_DIR"), "/ready.rgba")), 32),
                State::Preparing { .. } => picture(include_bytes!(concat!(env!("OUT_DIR"), "/busy.rgba")), 32),
                State::Problem(_) | State::TooSmall(_) => picture(include_bytes!(concat!(env!("OUT_DIR"), "/trouble.rgba")), 32),
                _ => picture(include_bytes!(concat!(env!("OUT_DIR"), "/idle.rgba")), 32),
            };
            match icon {
                Some(i) => {
                    let _ = i.set_menu(Some(Box::new(menu)));
                    let _ = i.set_icon(image);
                    let _ = i.set_tooltip(Some(tooltip(line)));
                }
                None => {
                    let mut b = TrayIconBuilder::new().with_menu(Box::new(menu)).with_tooltip(tooltip(line)).with_menu_on_left_click(false);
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

        pub fn pump(app: &App, timeout: Duration) {
            let deadline = Instant::now() + timeout;
            loop {
                // SAFETY: MSG is plain data, and every call gets a pointer to
                // this one live, writable value.
                let mut msg: MSG = unsafe { std::mem::zeroed() };
                while unsafe { PeekMessageW(&mut msg, std::ptr::null_mut(), 0, 0, PM_REMOVE) } != 0 {
                    if app.window.takes(&msg) {
                        continue;
                    }
                    unsafe {
                        TranslateMessage(&msg);
                        DispatchMessageW(&msg);
                    }
                }
                if app.window.has_news() || CLICKED.load(Ordering::SeqCst) {
                    return;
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
        /// The question reaches it through the environment, never through the
        /// script's text. None when the line was left as it was or cancelled.
        /// `_button` names the Mac's button.
        pub fn ask_line(question: &str, start: &str, _button: &str) -> Option<String> {
            let script = "Add-Type -AssemblyName Microsoft.VisualBasic; \
                [Console]::OutputEncoding = [Text.Encoding]::UTF8; \
                [Microsoft.VisualBasic.Interaction]::InputBox($env:JLA_ASK, 'Joinery Local AI', $env:JLA_START)";
            let mut asking = jla::host::command("powershell.exe");
            asking.args(["-NoProfile", "-NonInteractive", "-ExecutionPolicy", "Bypass", "-Command", script])
                .env("JLA_ASK", question)
                .env("JLA_START", start)
                .stdin(std::process::Stdio::null());
            let out = window::meanwhile(move || asking.output()).ok()?;
            let line = String::from_utf8_lossy(&out.stdout).trim().to_string();
            (!line.is_empty() && line != start).then_some(line)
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
                MessageBoxW(window::owner(), text.as_ptr(), title.as_ptr(), MB_YESNO | MB_ICONQUESTION | MB_DEFBUTTON2 | MB_SETFOREGROUND | MB_TOPMOST)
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
            unsafe { MessageBoxW(window::owner(), text.as_ptr(), title.as_ptr(), sign | MB_SETFOREGROUND | MB_TOPMOST) };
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
