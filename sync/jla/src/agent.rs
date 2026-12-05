//! The app's one loop: pair, check in, get the model ready, take jobs.
//!
//! Runs on its own thread. The menu bar (or the command line) reads `Status`
//! and sends `Command`s; nothing else is shared.
//!
//! Every two seconds it checks in with the site (`ai_host_poll`) with a report
//! of what this computer is and serves. The answer names the profile: which
//! model to run and the Ollama settings, or the sentence saying what this
//! computer lacks. On Windows the app then downloads its Ollama the first
//! time (`ollama_dist`). It starts its Ollama with those settings,
//! downloads the model on a second thread (the check-ins go on, reporting the
//! progress), and once the model is there reports it ready and asks for jobs.
//! A job is done on this thread; check-ins pause while it runs, and the
//! job's own stream calls tell the site the computer is there.

use crate::model::{self, Progress};
use crate::ollama::Ollama;
use crate::ollama_dist;
use crate::relay::{self, Outcome};
use crate::site::{LinkPoll, Site, SiteError};
use crate::store::Store;
use crate::host;
use serde_json::{json, Value};
use std::sync::mpsc::{Receiver, TryRecvError};
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};

#[derive(Debug, Clone, PartialEq)]
pub enum State {
    NotPaired,
    /// Waiting for an admin to approve `code` at `url`.
    Pairing { code: String, url: String },
    Preparing { percent: u64, detail: String },
    Ready,
    Working,
    Problem(String),
}

#[derive(Debug, Clone)]
pub struct Status {
    pub state: State,
    pub site: Option<String>,
    pub name: Option<String>,
    pub model: Option<String>,
}

pub enum Command {
    /// Pair with the site at this address.
    Pair(String),
    /// Leave the site: the credential is revoked there and forgotten here.
    Unpair,
    Quit,
}

#[derive(Clone)]
enum Prep {
    Idle,
    Running(Progress),
    Done(String),
    Failed(String, Instant),
}

pub struct Agent {
    store: Store,
    ollama: Arc<Ollama>,
    status: Arc<Mutex<Status>>,
    prep: Arc<Mutex<Prep>>,
    site: Option<Site>,
    pairing: Option<(crate::site::LinkStart, Instant)>,
    env: Vec<(String, String)>,
    profile_model: Option<String>,
    /// Downloading this app's Ollama (Windows).
    dist: Arc<Mutex<Prep>>,
    /// The old copies are removed once the pinned one runs.
    old_ollamas_removed: bool,
    /// The graphics card, read once: (name, memory in GB).
    gpu: (Option<String>, Option<u64>),
}

const POLL_EVERY: Duration = Duration::from_secs(2);
const RETRY_PREP_AFTER: Duration = Duration::from_secs(60);

impl Agent {
    pub fn new(store: Store, ollama: Ollama) -> Agent {
        let site = store.site().map(|base| Site::new(&base, store.secret()));
        let status = Status {
            state: if site.as_ref().map(|s| s.has_secret()).unwrap_or(false) { State::Preparing { percent: 0, detail: "Starting".into() } } else { State::NotPaired },
            site: store.site(),
            name: store.name(),
            model: None,
        };
        Agent {
            store,
            ollama: Arc::new(ollama),
            status: Arc::new(Mutex::new(status)),
            prep: Arc::new(Mutex::new(Prep::Idle)),
            site,
            pairing: None,
            env: Vec::new(),
            profile_model: None,
            dist: Arc::new(Mutex::new(Prep::Idle)),
            old_ollamas_removed: false,
            gpu: (host::gpu_name(), host::gpu_memory_gb()),
        }
    }

    pub fn status_handle(&self) -> Arc<Mutex<Status>> {
        self.status.clone()
    }

    fn set_state(&self, state: State) {
        let mut s = self.status.lock().unwrap();
        s.state = state;
        s.site = self.store.site();
        s.name = self.store.name();
        s.model = self.profile_model.clone();
    }

    /// Run until told to quit.
    pub fn run(mut self, commands: Receiver<Command>) {
        let _awake = host::SleepGuard::hold();
        loop {
            match commands.try_recv() {
                Ok(Command::Quit) | Err(TryRecvError::Disconnected) => break,
                Ok(Command::Pair(base)) => self.begin_pairing(&base),
                Ok(Command::Unpair) => self.unpair(),
                Err(TryRecvError::Empty) => {}
            }
            let wait = self.step();
            // Wake early for a command.
            match commands.recv_timeout(wait) {
                Ok(Command::Quit) | Err(std::sync::mpsc::RecvTimeoutError::Disconnected) => break,
                Ok(Command::Pair(base)) => self.begin_pairing(&base),
                Ok(Command::Unpair) => self.unpair(),
                Err(std::sync::mpsc::RecvTimeoutError::Timeout) => {}
            }
        }
        self.ollama.stop();
    }

    /// One turn of the loop; returns how long to wait before the next.
    pub fn step(&mut self) -> Duration {
        if self.pairing.is_some() {
            return self.step_pairing();
        }
        let paired = self.site.as_ref().map(|s| s.has_secret()).unwrap_or(false);
        if !paired {
            if !matches!(self.status.lock().unwrap().state, State::Problem(_)) {
                self.set_state(State::NotPaired);
            }
            return Duration::from_secs(1);
        }
        self.step_paired()
    }

    pub fn begin_pairing(&mut self, base: &str) {
        let site = Site::new(base, None);
        match site.begin_link(&host::computer_name(), host::platform()) {
            Ok(start) => {
                let _ = jd_platform::browser::open_url(&start.verify_url);
                self.set_state(State::Pairing { code: start.code.clone(), url: start.verify_url.clone() });
                self.store.set_site(Some(site.base()));
                self.site = Some(site);
                self.pairing = Some((start, Instant::now()));
            }
            Err(e) => self.set_state(State::Problem(format!("Could not start pairing with {}: {e}", site.base()))),
        }
    }

    fn step_pairing(&mut self) -> Duration {
        let (start, _) = self.pairing.clone().unwrap();
        let Some(site) = self.site.as_mut() else {
            self.pairing = None;
            return Duration::from_secs(1);
        };
        match site.poll_link(&start.poll_token) {
            Ok(LinkPoll::Pending) => Duration::from_secs(start.poll_after),
            Ok(LinkPoll::Approved { password }) => {
                self.pairing = None;
                if let Err(e) = self.store.set_secret(Some(&password)) {
                    self.set_state(State::Problem(format!("Paired, but the credential could not be kept: {e}")));
                    return Duration::from_secs(1);
                }
                site.set_secret(Some(password));
                self.set_state(State::Preparing { percent: 0, detail: "Paired. Checking in".into() });
                Duration::from_millis(100)
            }
            Ok(LinkPoll::Denied) => {
                self.pairing = None;
                self.set_state(State::Problem("The site refused this pairing.".into()));
                Duration::from_secs(1)
            }
            Ok(LinkPoll::Gone(why)) => {
                self.pairing = None;
                self.set_state(State::Problem(format!("The pairing code expired ({why}). Pair again for a new one.")));
                Duration::from_secs(1)
            }
            Err(_) => Duration::from_secs(5),
        }
    }

    pub fn unpair(&mut self) {
        self.pairing = None;
        leave(&self.store);
        self.forget();
        self.set_state(State::NotPaired);
    }

    fn forget(&mut self) {
        let _ = self.store.set_secret(None);
        if let Some(site) = self.site.as_mut() {
            site.set_secret(None);
        }
    }

    fn step_paired(&mut self) -> Duration {
        let prep = self.prep.lock().unwrap().clone();
        let ready_model = match &prep {
            Prep::Done(m) if Some(m) == self.profile_model.as_ref() => Some(m.clone()),
            _ => None,
        };
        let report = self.report(&prep, ready_model.as_deref());
        let want_job = ready_model.is_some();
        let site = self.site.as_ref().unwrap();
        let data = match site.action("ai_host_poll", &json!({"report": report, "want_job": want_job})) {
            Ok(d) => d,
            Err(SiteError::Unpaired(_)) => {
                self.forget();
                self.set_state(State::Problem("This computer was removed from the site. Pair again to use it.".into()));
                return Duration::from_secs(1);
            }
            Err(e) => {
                self.set_state(State::Problem(format!("Cannot reach {}: {e}", site.base())));
                return Duration::from_secs(10);
            }
        };
        if let Some(name) = data["name"].as_str() {
            self.store.set_name(Some(name));
        }

        let profile = data["profile"].clone();
        if !profile.is_object() {
            let why = data["shortfall"]
                .as_str()
                .filter(|s| !s.is_empty())
                .unwrap_or("This computer is below what any model this site offers needs.");
            self.set_state(State::Problem(why.to_string()));
            return Duration::from_secs(60);
        }
        if let Some(shown) = self.ollama_download() {
            self.set_state(shown);
            return POLL_EVERY;
        }
        self.env = env_of(&data["ollama_env"]);
        if let Err(e) = self.ollama.ensure_running(&self.env) {
            self.set_state(State::Problem(format!("Ollama would not start: {e}")));
            return Duration::from_secs(15);
        }
        if !self.old_ollamas_removed {
            self.old_ollamas_removed = true;
            if let Some(folder) = self.ollama.exe().and_then(|e| e.parent()) {
                if ollama_dist::for_this_platform().is_some() {
                    ollama_dist::remove_others(self.store.dir(), folder);
                }
            }
        }
        let model = profile["model"].as_str().unwrap_or_default().to_string();
        self.profile_model = Some(model.clone());

        if ready_model.as_deref() != Some(model.as_str()) {
            self.start_prep(profile, &prep);
            let shown = match self.prep.lock().unwrap().clone() {
                Prep::Running(p) => State::Preparing { percent: p.percent(), detail: p.detail },
                Prep::Failed(why, _) => State::Problem(why),
                Prep::Done(_) => State::Preparing { percent: 100, detail: "Ready in a moment".into() },
                Prep::Idle => State::Preparing { percent: 0, detail: "Starting".into() },
            };
            self.set_state(shown);
            return POLL_EVERY;
        }

        if data["job"].is_object() {
            self.set_state(State::Working);
            let outcome = relay::run_job(self.site.as_ref().unwrap(), &self.ollama, &data["job"]);
            if outcome == Outcome::Unpaired {
                self.forget();
                self.set_state(State::Problem("This computer was removed from the site. Pair again to use it.".into()));
                return Duration::from_secs(1);
            }
            self.set_state(State::Ready);
            return Duration::from_millis(50);
        }
        self.set_state(State::Ready);
        POLL_EVERY
    }

    /// While this app's Ollama is not there yet: download it (on its own
    /// thread) and say how far it got. None once it is there, or when the
    /// app runs no Ollama of its own.
    fn ollama_download(&self) -> Option<State> {
        let exe = self.ollama.exe()?;
        if exe.exists() {
            return None;
        }
        let Some(dist) = ollama_dist::for_this_platform() else {
            return Some(State::Problem("Joinery Local AI's Ollama is missing from the app. Reinstall the app.".into()));
        };
        let current = self.dist.lock().unwrap().clone();
        match current {
            Prep::Running(p) => return Some(State::Preparing { percent: p.percent(), detail: p.detail }),
            Prep::Failed(why, at) if at.elapsed() < RETRY_PREP_AFTER => return Some(State::Problem(why)),
            Prep::Done(_) => return None,
            _ => {}
        }
        *self.dist.lock().unwrap() = Prep::Running(Progress { done: 0, total: 0, detail: "Downloading Ollama".into() });
        let state = self.dist.clone();
        let dir = self.store.dir().to_path_buf();
        std::thread::spawn(move || {
            let progress_to = state.clone();
            let result = ollama_dist::ensure(&dir, dist, |p| {
                *progress_to.lock().unwrap() = Prep::Running(p);
            });
            *state.lock().unwrap() = match result {
                Ok(_) => Prep::Done(dist.version.to_string()),
                Err(e) => Prep::Failed(e.0, Instant::now()),
            };
        });
        Some(State::Preparing { percent: 0, detail: "Downloading Ollama".into() })
    }

    fn start_prep(&self, profile: Value, current: &Prep) {
        match current {
            Prep::Running(_) => return,
            Prep::Failed(_, at) if at.elapsed() < RETRY_PREP_AFTER => return,
            _ => {}
        }
        let model = profile["model"].as_str().unwrap_or_default().to_string();
        if let Prep::Done(m) = current {
            if *m == model {
                return;
            }
        }
        *self.prep.lock().unwrap() = Prep::Running(Progress { done: 0, total: 0, detail: "Checking the model".into() });
        let prep = self.prep.clone();
        let ollama = self.ollama.clone();
        let gpu_memory_gb = self.gpu.1;
        std::thread::spawn(move || {
            let progress_to = prep.clone();
            let result = model::prepare(&ollama, &profile, gpu_memory_gb, |p| {
                *progress_to.lock().unwrap() = Prep::Running(p);
            });
            *prep.lock().unwrap() = match result {
                Ok(()) => Prep::Done(model),
                Err(e) => Prep::Failed(e.0, Instant::now()),
            };
        });
    }

    fn report(&self, prep: &Prep, ready_model: Option<&str>) -> Value {
        let (state, detail) = match prep {
            _ if ready_model.is_some() => ("ready", String::new()),
            Prep::Running(p) => ("preparing", format!("{} ({}%)", p.detail, p.percent())),
            Prep::Failed(why, _) => ("problem", why.clone()),
            _ => ("preparing", "Starting".to_string()),
        };
        let mut models = Vec::new();
        if let Some(m) = ready_model {
            if let Some(f) = self.ollama.show(m) {
                models.push(json!({
                    "id": m,
                    "tools": f.tools,
                    "thinking": if f.thinking { "optional" } else { "none" },
                    "vision": f.vision,
                    "context": f.context,
                    "loaded_context": self.ollama.loaded_context(m).or_else(|| context_setting(&self.env)),
                }));
            }
        }
        json!({
            "app_version": env!("CARGO_PKG_VERSION"),
            "ollama_version": self.ollama.version(),
            "chip": host::chip(),
            "memory_gb": host::memory_gb(),
            "gpu": self.gpu.0,
            "gpu_memory_gb": self.gpu.1,
            "free_disk_gb": host::free_bytes(self.ollama.models_dir()).map(|b| b / 1_000_000_000),
            "on_ac": host::on_ac(),
            "platform": host::platform(),
            "state": if models.is_empty() && state == "ready" { "preparing" } else { state },
            "state_detail": detail,
            "models": models,
        })
    }
}

/// Leave the paired site: revoke the credential there (best effort; the
/// site may be unreachable) and forget it here. Needs no Ollama, so the
/// uninstaller can run it on a PC where Ollama was never downloaded.
pub fn leave(store: &Store) {
    if let (Some(base), Some(secret)) = (store.site(), store.secret()) {
        let _ = Site::new(&base, Some(secret)).action("ai_host_unlink", &json!({}));
    }
    let _ = store.set_secret(None);
}

fn env_of(v: &Value) -> Vec<(String, String)> {
    let mut out: Vec<(String, String)> = v
        .as_object()
        .map(|o| o.iter().filter_map(|(k, val)| val.as_str().map(|s| (k.clone(), s.to_string()))).collect())
        .unwrap_or_default();
    out.sort();
    out
}

/// The window every model is loaded with, when the settings name one.
fn context_setting(env: &[(String, String)]) -> Option<u64> {
    env.iter().find(|(k, _)| k == "OLLAMA_CONTEXT_LENGTH").and_then(|(_, v)| v.parse().ok())
}
