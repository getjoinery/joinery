//! The app's one loop: get the model ready, pair, check in with every site,
//! take jobs.
//!
//! Runs on its own thread. The menu bar (or the command line) reads `Status`
//! and sends `Command`s; nothing else is shared.
//!
//! One computer serves several sites with one Ollama and one model of its
//! own. Each site is checked in with on its own clock (`ai_host_poll`): every
//! two seconds while it answers, ten seconds after a failure and up to a minute
//! while it stays away, so a site that is down costs the others little. A
//! check-in carries a report of what this computer is and serves.
//!
//! **Which model.** Sites may name different profiles. The app follows the
//! earliest-paired site that gives one (`followed`): its profile and Ollama
//! settings are used, and remembered in `config.json` so the next start does
//! not prepare another site's model first. The other sites are told the model
//! the computer really runs (`own_model`), which each of them always offers.
//! Every other model in the app's Ollama is reported too; a site offers those
//! only when its admin ticks them. Profile and settings are applied only
//! between jobs: a change restarts Ollama. Without a site, or while none gives a
//! profile, the app follows its own pick (`profiles`), so it needs no site to
//! work (specs/local_ai_app_on_its_own.md).
//!
//! **Extra models.** The followed site may also name models this computer can
//! have beside its own (`optional_models`). A computer that follows its own pick
//! is offered none. Once its own model is ready, each
//! is offered to the person once, when the disk has room (`Extra`); the answer
//! is kept in `config.json`, and the menu can change it later. A wanted one is
//! downloaded in the background while jobs go on, and is then one of the other
//! models above: a site offers it when its admin ticks it.
//!
//! **Splash.** On an M1 or M2 Mac a second program answers faster than Ollama
//! (`splash`). The agent only has it fetch what it needs (`tend_splash`) and
//! says which of the two answers; each request is given to one of them as it is
//! sent (`Runners`).
//!
//! **Updates.** Newer versions of the app and of Ollama are looked for once a
//! day and offered (`update`); a site may press Update for Ollama too
//! (`do_update`), for a version offered here. What was fetched is put to use
//! between two requests: the new Ollama is tried, and the old one comes back
//! when it does not work (`step_updates`).
//!
//! **Whose work.** Sites are asked for work in turn, starting after the one
//! last served, one at a time, and the first job handed over is done on this
//! thread. Only a check-in sent while the app holds no job asks for one, and
//! it is the only one that waits the full 30 seconds for its answer: a site
//! that hands over a job must be heard. While a job runs a helper thread goes
//! on checking in with the other sites, saying `busy`, so they wait for this
//! computer instead of calling it gone. The helper reports and nothing else.
//!
//! **Other computers.** A request a program on another computer sent (`others`)
//! arrives as a `Command` and is done on this thread in the same way, every
//! site hearing `busy`. Afterwards the sites are asked for work first.
//!
//! A site that refuses the credential is dropped from the list alone. A
//! password that cannot be read (a locked keychain) is not that: the site
//! stays listed and the slot is tried again every minute. One whose read does
//! not come back (macOS asks on the screen whether the app may, after every
//! update of it) is said to wait for that (`while_it_waits`).

use crate::dist;
use crate::host;
use crate::model::{self, Progress};
use crate::ollama::Ollama;
use crate::others::{self, Asked};
use crate::profiles::{self, Computer};
use crate::relay::{self, Outcome};
use crate::search::{self, Brave, Search, Searcher};
use crate::site::{LinkPoll, LinkStart, Site, SiteError, PROGRAMS};
use crate::splash::{Runners, Splash};
use crate::store::{self, Followed, Password, SavedSite, Store};
use crate::update::{self, Offer, Updates, What};
use serde_json::{json, Value};
use std::collections::VecDeque;
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::mpsc::{Receiver, RecvTimeoutError, Sender, TryRecvError};
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};

#[derive(Debug, Clone, PartialEq)]
pub enum State {
    /// Waiting for an admin to approve `code` at `url`.
    Pairing { code: String, url: String },
    Preparing { percent: u64, detail: String },
    /// This computer can run none of the models this app knows; what it lacks.
    TooSmall(String),
    Ready,
    Working,
    Problem(String),
}

/// One paired site as the menu shows it.
#[derive(Debug, Clone, PartialEq)]
pub struct SiteStatus {
    pub id: String,
    pub base: String,
    pub name: Option<String>,
    /// Empty when all is well; otherwise what is wrong with this site alone.
    pub trouble: String,
    pub address: ProgramAddress,
}

/// The address a site gives for programs: what they are given to use this AI
/// through it, at home and away.
#[derive(Debug, Clone, Default, PartialEq)]
pub enum ProgramAddress {
    /// There is none to show yet.
    #[default]
    None,
    Known(Given),
    /// The site is too old to give this computer one: a person makes one there.
    OnItsPage,
    /// There is none to show, and why. A person can ask for another. `live`:
    /// the site gave one that is not kept here and may be in use; another ends it.
    Gone { why: String, live: bool },
}

/// An address with the password in it, and as it is shown, without.
#[derive(Clone, PartialEq)]
pub struct Given {
    pub whole: String,
    pub shown: String,
}

impl Given {
    pub fn new(base: &str, password: &str) -> Given {
        let with = |password: &str| format!("{base}/{PROGRAMS}/{password}/v1");
        Given { whole: with(password), shown: with(others::HIDDEN) }
    }
}

impl std::fmt::Debug for Given {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.write_str(&self.shown)
    }
}

/// How an extra model stands on this computer.
#[derive(Debug, Clone, PartialEq)]
pub enum ExtraState {
    /// Never answered, and there is room: ask.
    Ask,
    /// Never answered, or turned down; it can be installed from the menu.
    Available,
    /// Not enough free disk; the number is the GB it needs.
    NoRoom(u64),
    Installing { percent: u64, detail: String },
    Failed(String),
    Installed,
}

/// A model this computer can have beside its own, as the menu shows it.
#[derive(Debug, Clone, PartialEq)]
pub struct Extra {
    pub model: String,
    pub label: String,
    /// What it is good for, in the site's words.
    pub about: String,
    pub download_gb: u64,
    pub state: ExtraState,
}

#[derive(Debug, Clone)]
pub struct Status {
    pub state: State,
    pub sites: Vec<SiteStatus>,
    pub model: Option<String>,
    /// Which program answers for that model, where there are two.
    pub runner: Option<String>,
    pub extras: Vec<Extra>,
    /// The models that can be asked now, its own first; empty until that one is ready.
    pub models: Vec<String>,
    /// How many tokens one of them takes in at once, when the settings say.
    pub window: Option<u64>,
    /// Newer versions, less what the person put off.
    pub updates: Vec<Offer>,
    /// There may be a newer app that this one cannot check.
    pub app_unchecked: bool,
    /// Who searches the web for programs; None while that cannot be known.
    pub search: Option<Searching>,
}

/// Who searches the web for the programs that ask here, by their addresses.
#[derive(Debug, Clone, Default, PartialEq)]
pub struct Searching {
    /// The site that does.
    pub site: Option<String>,
    /// There is a key for it in this app.
    pub key: bool,
    /// The site that would, were it to be reached now.
    pub away: Option<String>,
    /// The site where it can be switched on, when none does it.
    pub could: Option<String>,
    /// One that cannot until it is updated, when none could.
    pub too_old: Option<String>,
}

pub enum Command {
    /// Pair with the site at this address, beside the ones already paired.
    Pair(String),
    /// Leave the site with this id: the credential is revoked there and forgotten here.
    Leave(String),
    LeaveAll,
    /// Have the extra model with this name.
    InstallExtra(String),
    /// The question about it was turned down. Never removes anything.
    DeclineExtra(String),
    /// Remove it, after the person confirmed that.
    RemoveExtra(String),
    /// Update to this version, which was on offer.
    Update(What, String),
    /// Not now.
    PutOff(What),
    /// Search the web for programs with this key of the person's, once it has worked.
    SearchKey(String),
    SearchKeyRemove,
    /// Have the site with this id give a new address for programs, in place of
    /// the one there is, and answer with the whole of it, or why there is none.
    NewAddress(String, Sender<Result<String, String>>),
    /// Answer what a program on another computer asked.
    Answer(Asked),
    Quit,
}

#[derive(Clone)]
enum Prep {
    Idle,
    Running(Progress),
    Done(String),
    Failed(String, Instant),
}

/// What is known of one site this run.
#[derive(Debug, Clone, PartialEq)]
enum Standing {
    /// Not answered yet.
    Starting,
    Fine,
    Unreachable(String),
    /// Its saved sign-in cannot be read right now.
    Unreadable,
    /// It has no profile for this computer.
    Shortfall(String),
}

/// What a site last said of the address it gives this computer for programs.
#[derive(Debug, Clone, PartialEq)]
enum Gives {
    /// Nothing: it did not answer yet, or is too old to give one.
    Unsaid,
    /// It never gave one.
    NoneYet,
    /// It gave one whose password begins with this.
    Live(String),
    /// Somebody ended it there.
    Ended,
}

struct Paired {
    saved: SavedSite,
    client: Site,
    standing: Standing,
    due: Instant,
    /// Check-ins it did not answer, since the last it did.
    failed: u32,
    /// The profile and settings of its last answer this run, when it gave one.
    offer: Option<(Value, Vec<(String, String)>)>,
    /// The extra models of that answer.
    optional: Vec<Value>,
    answered: bool,
    /// When a program's request through it was last answered.
    program: Option<Instant>,
    /// Does it search the web for programs? None until it said, which one that
    /// is too old never does.
    searches: Option<bool>,
    /// The password in the address for programs, as it is kept here.
    address: Option<String>,
    gives: Gives,
    /// It was asked for one and the answer never came: one it then calls live
    /// is that one, which nobody has.
    address_lost: bool,
    /// Why the last try to get one failed, and when the next may be.
    address_trouble: String,
    address_due: Instant,
}

impl Paired {
    fn poll_every(&self) -> Duration {
        match self.program.map(|t| t.elapsed()) {
            Some(ago) if ago < SOON_FOR => POLL_SOON,
            Some(ago) if ago < LATER_FOR => POLL_LATER,
            _ => POLL_EVERY,
        }
    }

    /// Is the address kept here the one that works at the site?
    fn holds_the_live_one(&self) -> bool {
        matches!((&self.gives, &self.address), (Gives::Live(id), Some(password)) if password.starts_with(&format!("{id}-")))
    }

    /// Did the site give one that is not kept here? Programs may use it, and
    /// another copy of this app may have it.
    fn live_elsewhere(&self) -> bool {
        self.address.is_none() && matches!(self.gives, Gives::Live(_)) && !self.address_lost
    }

    /// Should it be asked for one, with no person asking? Not once somebody
    /// ended it there, and never in place of one that may be in use.
    fn wants_address(&self) -> bool {
        let gives = matches!(self.gives, Gives::NoneYet | Gives::Live(_));
        self.address.is_none() && gives && !self.live_elsewhere() && !matches!(self.standing, Standing::Unreachable(_))
    }

    fn program_address(&self) -> ProgramAddress {
        let gone = |why: &str| ProgramAddress::Gone { why: why.into(), live: self.live_elsewhere() };
        match (&self.address, &self.gives) {
            (Some(password), _) => ProgramAddress::Known(Given::new(&self.saved.base, password)),
            (None, Gives::Ended) => gone("Its address for programs was ended on the site."),
            _ if self.live_elsewhere() => gone("The address for programs it gave before is not kept here."),
            _ if !self.address_trouble.is_empty() => gone(&format!("It gave no address for programs: {}", self.address_trouble)),
            (None, Gives::Unsaid) if self.answered => ProgramAddress::OnItsPage,
            _ => ProgramAddress::None,
        }
    }
}

/// What one look at this computer found.
#[derive(Clone)]
struct Looked {
    at: Instant,
    state: State,
    /// Its own model, once it is ready.
    ready_model: Option<String>,
    report: Value,
}

struct Pairing {
    site: Site,
    start: LinkStart,
    due: Instant,
}

pub struct Agent {
    store: Store,
    ollama: Arc<Ollama>,
    splash: Option<Arc<Splash>>,
    splash_tended: Option<Instant>,
    status: Arc<Mutex<Status>>,
    prep: Arc<Mutex<Prep>>,
    sites: Vec<Paired>,
    pairing: Option<Pairing>,
    /// Said until the next command: a pairing refused, a site that removed this computer.
    notice: Option<String>,
    started: Instant,
    /// The site followed and what it asked for, or the app's own pick; applied
    /// only between jobs.
    followed: Option<Followed>,
    /// What this computer runs when no site says (its site is `OWN_PICK`), or
    /// why no model does.
    own_pick: Result<Followed, String>,
    computer: Computer,
    env: Vec<(String, String)>,
    profile_model: Option<String>,
    /// The index after which the next ask for work starts.
    last_served: usize,
    /// The extra model being downloaded, or the last one that was.
    extra_prep: Arc<Mutex<(String, Prep)>>,
    /// The other models in Ollama, and when they were read.
    extras: Vec<Value>,
    extras_read: Option<Instant>,
    slot_tried: Instant,
    /// The person's own key for web searches.
    search_key: Option<String>,
    /// Whether there is one could not be read.
    search_key_unread: bool,
    /// Where Brave is.
    brave: String,
    /// Its own model, while that can be asked.
    ready: Option<String>,
    looked: Option<Looked>,
    /// Downloading this app's Ollama (Windows).
    dist: Arc<Mutex<Prep>>,
    /// The old copies are removed once the one in use runs.
    old_ollamas_removed: bool,
    updates: Updates,
    /// The graphics card, read once: (name, memory in GB).
    gpu: (Option<String>, Option<u64>),
    #[cfg(test)]
    free_for_tests: Option<u64>,
}

/// Stands for a site in `Followed` when the app chose the model itself.
const OWN_PICK: &str = "";
const POLL_EVERY: Duration = Duration::from_secs(2);
/// How often a site is asked for work while a program uses this AI through it,
/// and how long after its last request: a coding tool asks again the moment it
/// has the answer, or a little later when it ran something in between. Each ask
/// counts against the person's limit on the site, their mail program's too.
const POLL_SOON: Duration = Duration::from_millis(250);
const SOON_FOR: Duration = Duration::from_secs(12);
const POLL_LATER: Duration = Duration::from_secs(1);
const LATER_FOR: Duration = Duration::from_secs(60);
const RETRY_SITE_AFTER: Duration = Duration::from_secs(10);
/// The longest wait for one that stays away; each failure doubles it.
const RETRY_SITE_AT_LEAST: Duration = Duration::from_secs(60);
const RETRY_PREP_AFTER: Duration = Duration::from_secs(60);
const RETRY_SLOT_AFTER: Duration = Duration::from_secs(60);
const RETRY_ADDRESS_AFTER: Duration = Duration::from_secs(60);
const EXTRAS_EVERY: Duration = Duration::from_secs(30);
/// How long the earliest site is waited for at start before a later one is followed.
pub const FOLLOW_GRACE: Duration = Duration::from_secs(30);
/// The most models one report carries; the site reads no more.
pub const MAX_REPORTED_MODELS: usize = 64;

/// How long a read of the saved sign-ins may take before the app says that it waits.
const SAY_WAITING_AFTER: Duration = if cfg!(test) { Duration::from_millis(50) } else { Duration::from_secs(3) };

/// What it waits for, as the menu and app.log say it. The menu shows 90
/// characters of a line, "Needs attention: " included.
pub const WAITS_FOR_SIGN_INS: &str = if cfg!(target_os = "macos") {
    "enter the Mac's password in the box macOS shows and choose Always Allow"
} else {
    "this computer has not handed over the saved sign-ins yet"
};

/// The status before anything is known.
pub fn first_status() -> Arc<Mutex<Status>> {
    let state = State::Preparing { percent: 0, detail: "Starting".into() };
    Arc::new(Mutex::new(Status { state, sites: Vec::new(), model: None, runner: None, extras: Vec::new(), models: Vec::new(), window: None, updates: Vec::new(), app_unchecked: false, search: None }))
}

/// Do `read`, which uses the credential store, and say in `status` that the
/// app waits for a person when it takes long. Once this returns, nothing here
/// writes to `status` any more.
pub fn while_it_waits<T>(status: &Arc<Mutex<Status>>, read: impl FnOnce() -> T) -> T {
    let (done, over) = std::sync::mpsc::channel::<()>();
    let shown = status.clone();
    let watch = std::thread::spawn(move || {
        if over.recv_timeout(SAY_WAITING_AFTER) == Err(RecvTimeoutError::Timeout) {
            shown.lock().unwrap().state = State::Problem(WAITS_FOR_SIGN_INS.into());
        }
    });
    let out = read();
    drop(done);
    let _ = watch.join();
    out
}

impl Agent {
    /// An agent that shows what it does in `status`.
    pub fn new(store: Store, ollama: Ollama, status: Arc<Mutex<Status>>) -> Agent {
        let followed = store.followed();
        let gpu = (host::gpu_name(), host::gpu_memory_gb());
        let computer =
            Computer { platform: host::platform().into(), memory_gb: host::memory_gb().unwrap_or(0), gpu_memory_gb: gpu.1, gpu: gpu.0.clone() };
        // Not when another Ollama was named (`JLA_OLLAMA`).
        let own = dist::ollama_to_run(store.dir(), store.ollama().as_deref()).filter(|d| ollama.exe() == Some(dist::exe(store.dir(), d)));
        let updates = Updates::new(store.dir(), own, update::installed());
        update::remove_installers(store.dir());
        let own_pick = profiles::pick(&computer).map(|(profile, env)| Followed { site: OWN_PICK.into(), profile, env: env_of(&env) });
        let mut agent = Agent {
            status,
            store,
            ollama: Arc::new(ollama),
            splash: None,
            splash_tended: None,
            prep: Arc::new(Mutex::new(Prep::Idle)),
            sites: Vec::new(),
            pairing: None,
            notice: None,
            started: Instant::now(),
            followed,
            own_pick,
            computer,
            env: Vec::new(),
            profile_model: None,
            last_served: 0,
            extra_prep: Arc::new(Mutex::new((String::new(), Prep::Idle))),
            extras: Vec::new(),
            extras_read: None,
            slot_tried: Instant::now(),
            search_key: None,
            search_key_unread: false,
            brave: search::BRAVE.into(),
            ready: None,
            looked: None,
            dist: Arc::new(Mutex::new(Prep::Idle)),
            old_ollamas_removed: false,
            updates,
            gpu,
            #[cfg(test)]
            free_for_tests: None,
        };
        agent.load_sites();
        // Both clocks start once the first read is over: it may have waited for a person.
        agent.slot_tried = Instant::now();
        agent.started = Instant::now();
        agent.set_state(State::Preparing { percent: 0, detail: "Starting".into() });
        agent
    }

    /// Answer with this Splash where it can.
    pub fn with_splash(mut self, splash: Option<Splash>) -> Agent {
        self.splash = splash.map(Arc::new);
        self
    }

    /// Read the list and the passwords. A site whose password is not there is
    /// dropped; one whose password cannot be read is kept and says so.
    fn load_sites(&mut self) {
        let secrets = while_it_waits(&self.status, || self.store.secrets());
        self.search_key_unread = secrets.is_err();
        let passwords = secrets.map(|(passwords, key)| {
            self.search_key = key;
            passwords
        });
        let mut kept: Vec<Paired> = Vec::new();
        for saved in self.store.sites() {
            let old = self.sites.iter().position(|p| p.saved.id == saved.id).map(|i| self.sites.remove(i));
            let address = self.store.address(&saved.id);
            let secret = match &passwords {
                Ok(map) => match map.get(&saved.id) {
                    Some(p) => Password::Known(p.clone()),
                    None => Password::Missing,
                },
                Err(e) => Password::Unreadable(e.clone()),
            };
            match secret {
                Password::Missing => {
                    self.store.remove_site(&saved.id);
                }
                Password::Known(p) => {
                    let mut site = old.unwrap_or_else(|| new_paired(&saved));
                    if site.standing == Standing::Unreadable {
                        site.standing = Standing::Starting;
                        site.due = Instant::now();
                    }
                    site.client.set_secret(Some(p));
                    site.saved = saved;
                    site.address = address;
                    kept.push(site);
                }
                Password::Unreadable(_) => {
                    let mut site = old.unwrap_or_else(|| new_paired(&saved));
                    if !site.client.has_secret() {
                        site.standing = Standing::Unreadable;
                    }
                    site.saved = saved;
                    site.address = address;
                    kept.push(site);
                }
            }
        }
        self.sites = kept;
    }

    fn site_statuses(&self) -> Vec<SiteStatus> {
        self.sites
            .iter()
            .map(|p| SiteStatus {
                id: p.saved.id.clone(),
                base: p.saved.base.clone(),
                name: p.saved.name.clone(),
                trouble: match &p.standing {
                    Standing::Starting | Standing::Fine => String::new(),
                    Standing::Unreachable(why) => format!("cannot be reached: {why}"),
                    Standing::Unreadable => "this computer's saved sign-in cannot be read right now".into(),
                    Standing::Shortfall(why) => why.clone(),
                },
                address: p.program_address(),
            })
            .collect()
    }

    /// `state` is what the computer is doing. What is shown puts an open
    /// pairing first (its code has to be read), then a notice, then, when the
    /// computer itself is fine, the worst of the sites.
    fn set_state(&self, state: State) {
        let sites = self.site_statuses();
        let shown = if let Some(p) = &self.pairing {
            State::Pairing { code: p.start.code.clone(), url: p.start.verify_url.clone() }
        } else if let (Some(n), true) = (&self.notice, !matches!(state, State::Working)) {
            State::Problem(n.clone())
        } else if state == State::Ready {
            match sites.iter().find(|s| !s.trouble.is_empty()) {
                Some(s) => State::Problem(format!("{}: {}", s.base, s.trouble)),
                None => State::Ready,
            }
        } else {
            state
        };
        let mut s = self.status.lock().unwrap();
        s.state = shown;
        s.sites = sites;
        s.model = self.profile_model.clone();
        s.runner = self.runner_note();
        s.search = self.searching();
    }

    /// The first site that searches the web for programs, if it can be reached.
    fn search_site(&self) -> Option<&Paired> {
        self.sites.iter().find(|p| p.searches == Some(true) && !matches!(p.standing, Standing::Unreachable(_)))
    }

    /// Who searches for a program that asks here: a site first, then the key.
    fn searchers(&self) -> Vec<Searcher> {
        let site = self.search_site().map(|p| Searcher::Site(p.client.clone()));
        let key = self.search_key.as_ref().map(|k| Searcher::Key(Brave::at(&self.brave, k)));
        site.into_iter().chain(key).collect()
    }

    fn searching(&self) -> Option<Searching> {
        let site = self.search_site().map(|p| p.saved.base.clone());
        if site.is_none() && self.search_key_unread {
            return None;
        }
        let base = |p: Option<&Paired>| p.map(|p| p.saved.base.clone()).filter(|_| site.is_none());
        let away = base(self.sites.iter().find(|p| p.searches == Some(true)));
        let is_old = |p: &Paired| p.answered && p.searches.is_none();
        let could = base(self.sites.iter().find(|p| !is_old(p)));
        let too_old = base(self.sites.first()).filter(|_| could.is_none());
        Some(Searching { site, key: self.search_key.is_some(), away, could, too_old })
    }

    /// Keep `key` for web searches, if it works.
    fn take_search_key(&mut self, key: &str) {
        let kept = Brave::at(&self.brave, key).check().and_then(|()| self.store.set_search_key(Some(key.trim())));
        match kept {
            Ok(()) => self.search_key = Some(key.trim().into()),
            Err(why) => self.notice = Some(format!("The Brave key was not kept. {why}")),
        }
    }

    fn remove_search_key(&mut self) {
        match self.store.set_search_key(None) {
            Ok(()) => self.search_key = None,
            Err(why) => self.notice = Some(format!("The Brave key could not be removed: {why}")),
        }
    }

    /// Which program answers for the computer's own model, in a line.
    fn runner_note(&self) -> Option<String> {
        self.splash.as_ref().and_then(|s| s.note())
    }

    /// Run until told to quit.
    pub fn run(mut self, commands: Receiver<Command>) {
        let _awake = host::SleepGuard::hold();
        // What other computers asked, in the order it came: one for each turn
        // of the loop, so the sites are asked for work between any two, and
        // none before what the person here wants, which may be to quit.
        let mut asked: VecDeque<Asked> = VecDeque::new();
        'run: loop {
            loop {
                match commands.try_recv() {
                    Ok(Command::Quit) | Err(TryRecvError::Disconnected) => break 'run,
                    Ok(Command::Answer(a)) => asked.push_back(a),
                    Ok(c) => self.command(c),
                    Err(TryRecvError::Empty) => break,
                }
            }
            asked.retain(|a| !a.gone());
            if let Some(a) = asked.pop_front() {
                self.command(Command::Answer(a));
            }
            let wait = self.step();
            // Wake early for a command.
            match commands.recv_timeout(if asked.is_empty() { wait } else { Duration::ZERO }) {
                Ok(Command::Quit) | Err(RecvTimeoutError::Disconnected) => break,
                Ok(Command::Answer(a)) => asked.push_back(a),
                Ok(c) => self.command(c),
                Err(RecvTimeoutError::Timeout) => {}
            }
        }
        if let Some(s) = &self.splash {
            s.stop_for_good();
        }
        self.updates.stop();
        self.ollama.stop();
    }

    fn command(&mut self, c: Command) {
        // Nobody at this computer sent it, so what the menu says stays.
        if let Command::Answer(asked) = c {
            return self.answer(asked);
        }
        self.notice = None;
        self.looked = None;
        match c {
            Command::Pair(base) => self.begin_pairing(&base),
            Command::Leave(id) => self.leave_site(&id),
            Command::LeaveAll => self.leave_all(),
            Command::InstallExtra(model) => self.install_extra(&model),
            Command::DeclineExtra(model) => self.decline_extra(&model),
            Command::RemoveExtra(model) => self.remove_extra(&model),
            Command::Update(what, version) => {
                self.updates.start(what, &version);
            }
            Command::SearchKey(key) => self.take_search_key(&key),
            Command::SearchKeyRemove => self.remove_search_key(),
            Command::PutOff(what) => self.updates.put_off(&self.store, what),
            Command::NewAddress(id, tell) => {
                let got = match self.sites.iter().position(|p| p.saved.id == id) {
                    Some(i) => self.get_address(i),
                    None => Err("This computer is no longer added to that site.".into()),
                };
                let _ = tell.send(got);
            }
            Command::Answer(_) | Command::Quit => {}
        }
    }

    /// One turn of the loop; returns how long to wait before the next.
    pub fn step(&mut self) -> Duration {
        self.step_pairing();
        let unread = self.search_key_unread || self.sites.iter().any(|p| p.standing == Standing::Unreadable);
        if unread && self.slot_tried.elapsed() >= RETRY_SLOT_AFTER {
            while_it_waits(&self.status, || self.store.reopen_slot());
            self.load_sites();
            // After the read, which may have waited for a person: a minute from the answer.
            self.slot_tried = Instant::now();
        }
        let prep = self.prep.lock().unwrap().clone();
        self.step_updates(&prep);
        let Looked { state, ready_model, report, .. } = self.look(&prep);
        if ready_model.is_some() {
            self.step_addresses();
        }

        // Sites in turn, starting after the one last served.
        let n = self.sites.len();
        let order: Vec<usize> = (1..=n).map(|k| (self.last_served + k) % n).collect();
        for i in order {
            if i >= self.sites.len() {
                break;
            }
            if !self.sites[i].client.has_secret() || Instant::now() < self.sites[i].due {
                continue;
            }
            // One that did not answer is only asked whether it is back: the
            // short way, because all else waits for it.
            let want_job = ready_model.is_some() && !matches!(self.sites[i].standing, Standing::Unreachable(_));
            let body = json!({"report": report, "want_job": want_job});
            // Only an ask for work may be handed a job, and it waits for its answer.
            let answer = if want_job { self.sites[i].client.action("ai_host_poll", &body) } else { self.sites[i].client.quick_action("ai_host_poll", &body) };
            let job = match self.hear(i, answer) {
                Heard::Dropped => return Duration::from_millis(100),
                Heard::Nothing => continue,
                Heard::Job(job) => job,
            };
            self.set_state(State::Working);
            let id = self.sites[i].saved.id.clone();
            let outcome = self.work(i, &job, &prep, ready_model.as_deref());
            if job["path"].is_string() {
                if let Some(p) = self.sites.iter_mut().find(|p| p.saved.id == id) {
                    p.program = Some(Instant::now());
                }
            }
            self.all_due();
            // By id: what the other sites answered meanwhile may have dropped
            // one, and the sites after it moved up.
            if let Some(now) = self.sites.iter().position(|p| p.saved.id == id) {
                self.last_served = now;
                if outcome == Outcome::Unpaired {
                    let base = self.sites[now].saved.base.clone();
                    self.drop_site(now, &format!("{base} removed this computer. Add the site again to use it there."));
                }
            }
            self.set_state(State::Ready);
            return Duration::from_millis(50);
        }
        self.set_state(state);
        let now = Instant::now();
        self.sites
            .iter()
            .filter(|p| p.client.has_secret())
            .map(|p| p.due.saturating_duration_since(now))
            .min()
            .unwrap_or(POLL_EVERY)
            .clamp(Duration::from_millis(50), POLL_EVERY)
    }

    /// Once the AI can answer, get the address for programs from each site
    /// that gives one: the person finds it in the window and copies it. One a turn.
    fn step_addresses(&mut self) {
        let now = Instant::now();
        if let Some(i) = self.sites.iter().position(|p| p.wants_address() && now >= p.address_due) {
            let _ = self.get_address(i);
        }
    }

    /// Have site `i` give an address for programs, in place of any there is, and
    /// keep it. Returns the whole of it.
    fn get_address(&mut self, i: usize) -> Result<String, String> {
        let p = &mut self.sites[i];
        p.address_due = Instant::now() + RETRY_ADDRESS_AFTER;
        // The site ends the one there is, so first: could another be kept?
        let answer = self.store.can_keep_address(&p.saved.id).and_then(|()| {
            p.client.quick_action("ai_host_address", &json!({})).map_err(|e| {
                p.address_lost |= matches!(e, SiteError::Network(_));
                e.to_string()
            })
        });
        let got = answer.and_then(|data| {
            // PREFIX-NAME-SECRET: the site calls it by the first two.
            let password = data["password"].as_str().unwrap_or_default().to_string();
            // It is copied, and from there it may end up in a terminal.
            if !password.chars().all(|c| c.is_ascii_alphanumeric() || c == '-') {
                return Err("what the site sent is no password".into());
            }
            let name = password.rsplit_once('-').map(|(name, _)| name.to_string()).filter(|n| !n.is_empty());
            let name = name.ok_or("the site sent none")?;
            self.store.set_address(&p.saved.id, Some(&password))?;
            Ok((name, password))
        });
        match got {
            Ok((name, password)) => {
                p.gives = Gives::Live(name);
                p.address_lost = false;
                p.address_trouble.clear();
                let whole = Given::new(&p.saved.base, &password).whole;
                p.address = Some(password);
                Ok(whole)
            }
            Err(why) => {
                // The one there was may still work.
                if p.address.is_none() {
                    p.address_trouble = why.clone();
                }
                Err(why)
            }
        }
    }

    /// See to this computer and its programs, and what it can say of itself. It
    /// starts several small programs and asks Ollama, so while a site is asked
    /// more often than `POLL_EVERY`, what was found last is said again.
    fn look(&mut self, prep: &Prep) -> Looked {
        let soon = self.sites.iter().any(|p| p.poll_every() < POLL_EVERY);
        if let Some(l) = self.looked.as_ref().filter(|l| soon && l.ready_model.is_some() && l.at.elapsed() < POLL_EVERY) {
            return l.clone();
        }
        self.follow();
        let (state, ready_model) = self.prepare(prep);
        let report = self.report(prep, ready_model.as_deref(), false);
        self.set_models(ready_model.as_deref(), report["models"].as_array().map_or(&[], Vec::as_slice));
        self.tend_splash(ready_model.as_deref());
        let extras = self.step_extras(ready_model.as_deref());
        self.status.lock().unwrap().extras = extras;
        self.set_state(state.clone());
        let looked = Looked { at: Instant::now(), state, ready_model, report };
        self.looked = Some(looked.clone());
        looked
    }

    /// Everyone is due at once, so the turn order decides who is asked next
    /// and not whose clock happens to have run out: without this the site just
    /// served is the only one due and takes every turn.
    fn all_due(&mut self) {
        let at = Instant::now();
        for p in self.sites.iter_mut().filter(|p| !matches!(p.standing, Standing::Unreachable(_))) {
            p.due = at;
        }
    }

    /// What can be asked now: the models of the last report, once its own is ready.
    fn set_models(&mut self, own: Option<&str>, models: &[Value]) {
        self.ready = own.map(str::to_string);
        let names = models.iter().filter_map(|m| m["id"].as_str().map(str::to_string)).collect();
        let mut s = self.status.lock().unwrap();
        s.models = if own.is_some() { names } else { Vec::new() };
        s.window = context_setting(&self.env);
    }

    /// Answer what a program on another computer asked, as `work` does a job.
    fn answer(&mut self, asked: Asked) {
        let Some(own) = self.ready.clone() else {
            return asked.refuse(503, "The AI on this computer is not ready. Joinery Local AI says why.");
        };
        self.set_state(State::Working);
        let prep = self.prep.lock().unwrap().clone();
        let runners = self.runners();
        let search = Search::new(self.searchers(), self.status.lock().unwrap().window);
        self.while_busy(None, &prep, Some(&own), |_| others::answer(&runners, asked, search));
        self.all_due();
        self.set_state(State::Ready);
    }

    /// Take in one check-in's answer.
    fn hear(&mut self, i: usize, answer: Result<Value, SiteError>) -> Heard {
        let data = match answer {
            Ok(d) => d,
            Err(SiteError::Unpaired(_)) => {
                let base = self.sites[i].saved.base.clone();
                self.drop_site(i, &format!("{base} removed this computer. Add the site again to use it there."));
                return Heard::Dropped;
            }
            Err(e) => {
                let p = &mut self.sites[i];
                p.standing = Standing::Unreachable(e.to_string());
                p.due = Instant::now() + (RETRY_SITE_AFTER * (1 << p.failed.min(3))).min(RETRY_SITE_AT_LEAST);
                p.failed += 1;
                return Heard::Nothing;
            }
        };
        let p = &mut self.sites[i];
        p.due = Instant::now() + p.poll_every();
        p.failed = 0;
        p.answered = true;
        if let Some(name) = data["name"].as_str() {
            if p.saved.name.as_deref() != Some(name) {
                p.saved.name = Some(name.to_string());
                self.store.set_name(&p.saved.id, Some(name));
            }
        }
        // An admin pressed Update there. Only what is on offer here is started.
        if let Some(version) = data["do_update"].as_str() {
            self.updates.start(What::Ollama, version);
        }
        p.searches = data["web_search"].as_bool();
        let address = &data["program_address"];
        p.gives = match address["state"].as_str() {
            Some("live") => Gives::Live(address["id"].as_str().unwrap_or_default().into()),
            Some("ended") => Gives::Ended,
            Some(_) => Gives::NoneYet,
            None => Gives::Unsaid,
        };
        if p.address.is_none() && matches!(p.gives, Gives::Live(_)) {
            // It may be here all the same: its file could not be read before.
            p.address = self.store.address(&p.saved.id);
        }
        if p.holds_the_live_one() || matches!(p.gives, Gives::NoneYet | Gives::Ended) {
            p.address_lost = false;
        }
        if p.gives != Gives::Unsaid && p.address.is_some() && !p.holds_the_live_one() {
            p.address = None;
            let _ = self.store.set_address(&p.saved.id, None);
        }
        p.optional = data["optional_models"].as_array().cloned().unwrap_or_default();
        if data["profile"].is_object() {
            p.offer = Some((data["profile"].clone(), env_of(&data["ollama_env"])));
            p.standing = Standing::Fine;
        } else {
            p.offer = None;
            p.standing = Standing::Shortfall(
                data["shortfall"]
                    .as_str()
                    .filter(|s| !s.is_empty())
                    .unwrap_or("This computer is below what any model this site offers needs.")
                    .to_string(),
            );
        }
        if data["job"].is_object() {
            Heard::Job(data["job"].clone())
        } else {
            Heard::Nothing
        }
    }

    /// Choose the site to follow: the earliest-paired that gives a profile.
    /// What it last asked for is remembered, so a later site answering first
    /// changes nothing; a later one is followed only when no earlier one
    /// gives a profile, or the earliest has nothing remembered and has not
    /// answered within `FOLLOW_GRACE` of the start. Until one is, the app goes
    /// by its own pick.
    fn follow(&mut self) {
        let views: Vec<FollowView> = self
            .sites
            .iter()
            .map(|p| FollowView { id: &p.saved.id, answered: p.answered, offer: p.offer.as_ref() })
            .collect();
        // Nothing is remembered and a site has not answered yet: it is heard before gigabytes are fetched.
        let waits = self.followed.is_none() && self.started.elapsed() < FOLLOW_GRACE && self.sites.iter().any(|p| !p.answered);
        let chosen = choose_followed(&views, self.followed.as_ref(), self.started.elapsed()).or_else(|| self.own_pick.clone().ok().filter(|_| !waits));
        if chosen != self.followed {
            self.followed = chosen;
            self.store.set_followed(self.followed.as_ref());
        }
    }

    /// Get Ollama and the followed profile's model ready. Returns what the
    /// computer is doing and, once it is ready, its own model.
    fn prepare(&mut self, prep: &Prep) -> (State, Option<String>) {
        let Some(followed) = self.followed.clone() else {
            // Too small for every model this app knows. A site may know a smaller one.
            let asked = self.started.elapsed() < FOLLOW_GRACE && self.sites.iter().any(|p| p.standing == Standing::Starting);
            return match &self.own_pick {
                Err(why) if !asked => (State::TooSmall(why.clone()), None),
                _ => (State::Preparing { percent: 0, detail: "Starting".into() }, None),
            };
        };
        // Said before anything is downloaded: it can run one.
        let model = followed.profile["model"].as_str().unwrap_or_default().to_string();
        self.profile_model = Some(model.clone());
        if let Some(shown) = self.ollama_download() {
            return (shown, None);
        }
        self.env = followed.env.clone();
        if let Some(s) = &self.splash {
            s.configure(&self.env);
        }
        if let Err(e) = self.ollama.ensure_running(&self.env) {
            return (State::Problem(format!("Ollama would not start: {e}")), None);
        }
        if !self.old_ollamas_removed && !self.updates.changing_ollama() {
            self.old_ollamas_removed = self.updates.ollama().is_none_or(|d| dist::remove_others(self.store.dir(), d));
        }
        if matches!(prep, Prep::Done(m) if *m == model) {
            return (State::Ready, Some(model));
        }
        self.start_prep(followed.profile.clone(), prep);
        let shown = match self.prep.lock().unwrap().clone() {
            Prep::Running(p) => State::Preparing { percent: p.percent(), detail: p.detail },
            Prep::Failed(why, _) => State::Problem(why),
            Prep::Done(_) => State::Preparing { percent: 100, detail: "Ready in a moment".into() },
            Prep::Idle => State::Preparing { percent: 0, detail: "Starting".into() },
        };
        (shown, None)
    }

    fn runners(&self) -> Runners {
        Runners { ollama: self.ollama.clone(), splash: self.splash.clone() }
    }

    /// Do one job for site `i`.
    fn work(&mut self, i: usize, job: &Value, prep: &Prep, ready_model: Option<&str>) -> Outcome {
        let runners = self.runners();
        if !job["path"].is_string() {
            return self.while_busy(Some(i), prep, ready_model, |sites| relay::run_job(&sites[i].client, &runners, job));
        }
        let (models, window) = {
            let s = self.status.lock().unwrap();
            (s.models.clone(), s.window)
        };
        self.while_busy(Some(i), prep, ready_model, |sites| {
            relay::run_program_job(&sites[i].client, &runners, job, &models, window, sites[i].searches == Some(true))
        })
    }

    /// Do `doing`, for site `i` or for another computer. Meanwhile the other
    /// sites hear that this computer is there and busy; what they answer is
    /// taken in afterwards, except profiles and settings, which wait for
    /// `follow` between jobs.
    fn while_busy<T>(&mut self, i: Option<usize>, prep: &Prep, ready_model: Option<&str>, doing: impl FnOnce(&[Paired]) -> T) -> T {
        let busy = json!({"report": self.report(prep, ready_model, true), "want_job": false});
        let stop = AtomicBool::new(false);
        let heard: Mutex<Vec<(usize, Result<Value, SiteError>)>> = Mutex::new(Vec::new());
        let others: Vec<(usize, &Site, Instant)> = self
            .sites
            .iter()
            .enumerate()
            .filter(|(k, p)| Some(*k) != i && p.client.has_secret())
            .map(|(k, p)| (k, &p.client, p.due))
            .collect();
        let sites = &self.sites;
        let outcome = std::thread::scope(|scope| {
            scope.spawn(|| {
                let mut due: Vec<Instant> = others.iter().map(|o| o.2).collect();
                while !stop.load(Ordering::Relaxed) {
                    for (n, (k, client, _)) in others.iter().enumerate() {
                        if stop.load(Ordering::Relaxed) {
                            break;
                        }
                        if Instant::now() < due[n] {
                            continue;
                        }
                        let answer = client.quick_action("ai_host_poll", &busy);
                        due[n] = Instant::now() + if answer.is_ok() { POLL_EVERY } else { RETRY_SITE_AFTER };
                        let mut list = heard.lock().unwrap();
                        list.retain(|(seen, _)| seen != k);
                        list.push((*k, answer));
                    }
                    std::thread::sleep(Duration::from_millis(200));
                }
            });
            let outcome = doing(sites);
            stop.store(true, Ordering::Relaxed);
            outcome
        });
        // Highest index first: dropping a site moves the ones after it.
        let mut heard = heard.into_inner().unwrap();
        heard.sort_by(|a, b| b.0.cmp(&a.0));
        for (k, answer) in heard {
            if Some(k) != i {
                let _ = self.hear(k, answer.map(without_job));
            }
        }
        outcome
    }

    pub fn begin_pairing(&mut self, base: &str) {
        let site = Site::new(base, None);
        let listed = self.sites.iter().any(|p| p.saved.base == site.base());
        if !listed && self.sites.len() >= store::MAX_SITES {
            // Refused before a code is opened: no site approves a pairing this computer cannot keep.
            self.notice = Some(store::too_many());
            return;
        }
        match site.begin_link(&host::computer_name(), host::platform()) {
            Ok(start) => {
                let _ = jd_platform::browser::open_url(&start.verify_url);
                self.pairing = Some(Pairing { site, start, due: Instant::now() });
            }
            Err(e) => self.notice = Some(format!("Could not add {}: {e}", site.base())),
        }
    }

    /// Ask how an open pairing went. The other sites are served meanwhile.
    fn step_pairing(&mut self) {
        let Some(p) = self.pairing.as_mut() else { return };
        if Instant::now() < p.due {
            return;
        }
        match p.site.poll_link(&p.start.poll_token) {
            Ok(LinkPoll::Pending) => p.due = Instant::now() + Duration::from_secs(p.start.poll_after),
            Ok(LinkPoll::Approved { password }) => {
                let base = p.site.base().to_string();
                self.pairing = None;
                self.keep_pairing(&base, password);
            }
            Ok(LinkPoll::Denied) => {
                self.pairing = None;
                self.notice = Some("The site refused to add this computer.".into());
            }
            Ok(LinkPoll::Gone(why)) => {
                self.pairing = None;
                self.notice = Some(format!("The code to add this computer expired ({why}). Add the site again for a new one."));
            }
            Err(_) => p.due = Instant::now() + Duration::from_secs(5),
        }
    }

    /// An approved pairing: the site joins the list, or, already listed,
    /// keeps its place with the new password.
    fn keep_pairing(&mut self, base: &str, password: String) {
        let id = match self.sites.iter().position(|p| p.saved.base == base) {
            Some(i) => {
                // The site would otherwise keep a second row for this computer.
                if self.sites[i].client.has_secret() {
                    let _ = self.sites[i].client.quick_action("ai_host_unlink", &json!({}));
                }
                self.sites[i].saved.id.clone()
            }
            None => match self.store.add_site(base, None) {
                Ok(saved) => saved.id,
                Err(e) => {
                    let _ = Site::new(base, Some(password)).quick_action("ai_host_unlink", &json!({}));
                    self.notice = Some(e);
                    return;
                }
            },
        };
        if let Err(e) = self.store.set_password(&id, Some(&password)) {
            // Nothing kept: the site is told, and is not left in the list without a password.
            let _ = Site::new(base, Some(password)).quick_action("ai_host_unlink", &json!({}));
            if !self.sites.iter().any(|p| p.saved.id == id) {
                self.store.remove_site(&id);
            }
            self.notice = Some(format!("Added, but the sign-in could not be kept: {e}"));
            return;
        }
        self.load_sites();
        if let Some(p) = self.sites.iter_mut().find(|p| p.saved.id == id) {
            p.standing = Standing::Starting;
            p.due = Instant::now();
            p.address_due = Instant::now();
        }
    }

    fn leave_site(&mut self, id: &str) {
        let Some(i) = self.sites.iter().position(|p| p.saved.id == id) else { return };
        // Leaving tells the site and removes the password; neither can be
        // done while the saved sign-ins cannot be read.
        if let Err(e) = self.store.passwords() {
            self.notice = Some(cannot_leave(&e));
            return;
        }
        if self.sites[i].client.has_secret() {
            let _ = self.sites[i].client.quick_action("ai_host_unlink", &json!({}));
        }
        self.forget(i);
    }

    fn leave_all(&mut self) {
        self.pairing = None;
        if let Err(e) = leave(&self.store) {
            self.notice = Some(e);
            return;
        }
        self.sites.clear();
        self.search_key = None;
        self.followed = None;
        self.last_served = 0;
    }

    /// Site `i` said this computer is no longer paired with it.
    fn drop_site(&mut self, i: usize, why: &str) {
        self.forget(i);
        self.notice = Some(why.to_string());
    }

    fn forget(&mut self, i: usize) {
        let id = self.sites[i].saved.id.clone();
        let _ = self.store.set_password(&id, None);
        self.store.remove_site(&id);
        self.sites.remove(i);
        if self.last_served >= self.sites.len() {
            self.last_served = 0;
        }
        if self.followed.as_ref().map(|f| f.site == id).unwrap_or(false) {
            self.followed = None;
        }
    }

    /// While this app's Ollama is not there yet: download it (on its own
    /// thread) and say how far it got. None once it is there, or when the
    /// app runs no Ollama of its own.
    fn ollama_download(&mut self) -> Option<State> {
        let exe = self.ollama.exe()?;
        if exe.exists() {
            return None;
        }
        let Some(d) = dist::ollama() else {
            return Some(State::Problem("Joinery Local AI has no Ollama for this kind of computer.".into()));
        };
        // The one it was updated to is gone: the pinned one again.
        if self.updates.ollama().is_some_and(|u| u.version != d.version) {
            self.ollama.turn_to(dist::exe(self.store.dir(), d));
            self.updates.uses_ollama(d);
            return self.ollama_download();
        }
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
            let result = dist::ensure(&dir, d, |p| {
                *progress_to.lock().unwrap() = Prep::Running(p);
            });
            *state.lock().unwrap() = match result {
                Ok(_) => Prep::Done(d.version.to_string()),
                Err(e) => Prep::Failed(e.0, Instant::now()),
            };
        });
        Some(State::Preparing { percent: 0, detail: "Downloading Ollama".into() })
    }

    /// Look for newer versions, and put to use what was fetched. Called between
    /// two requests, so nothing is being answered.
    fn step_updates(&mut self, prep: &Prep) {
        self.updates.tend(self.store.ollama_refused());
        self.updates.install_waiting_app();
        // Ollama downloads the models: not while it does.
        let running = |p: &Prep| matches!(p, Prep::Running(_));
        let loading = running(prep) || running(&self.extra_prep.lock().unwrap().1) || running(&self.dist.lock().unwrap());
        if let Some(new) = self.updates.waiting_ollama().filter(|_| !loading) {
            self.change_ollama(new, prep);
        }
        // Whether it did not start beside the old one or did not work in its place.
        if let Some(v) = self.updates.undone_ollama().filter(|v| self.store.ollama_refused().as_ref() != Some(v)) {
            self.store.refuse_ollama(&v);
            self.old_ollamas_removed = false;
        }
        self.show_updates();
    }

    fn show_updates(&self) {
        let updates = self.updates.shown(&self.store);
        let mut s = self.status.lock().unwrap();
        s.updates = updates;
        s.app_unchecked = self.updates.other_key();
    }

    /// Turn to the new Ollama, and back when it does not work here.
    fn change_ollama(&mut self, new: &'static dist::Dist, prep: &Prep) {
        let Some(before) = self.ollama.exe() else { return };
        self.updates.trying_ollama();
        self.show_updates();
        // Splash would keep the memory the question needs. It starts again with the next request.
        if let Some(s) = &self.splash {
            s.stop();
        }
        let (dir, env, own) = (self.store.dir().to_path_buf(), self.env.clone(), self.ready.clone());
        let ollama = self.ollama.clone();
        let tried = self.while_busy(None, prep, own.as_deref(), |_| {
            ollama.turn_to(dist::exe(&dir, new));
            let tried = ollama.try_out(&env, new.version, own.as_deref());
            if tried.is_err() {
                ollama.turn_to(before);
                // `prepare` says so when even that one does not start.
                let _ = ollama.ensure_running(&env);
            }
            tried
        });
        if tried.is_ok() {
            self.store.set_ollama(new.version);
        }
        self.updates.tried_ollama(new, tried);
        // `prepare` removes the one that is not in use.
        self.old_ollamas_removed = false;
        self.looked = None;
        self.extras_read = None;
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

    /// Have Splash fetch what it needs for the models here, once the
    /// computer's own is ready: it is served by Ollama meanwhile.
    fn tend_splash(&mut self, own: Option<&str>) {
        let (Some(splash), Some(own)) = (&self.splash, own) else { return };
        if self.splash_tended.map(|t| t.elapsed() < EXTRAS_EVERY).unwrap_or(false) {
            return;
        }
        self.splash_tended = Some(Instant::now());
        let others = self.extras.iter().filter_map(|m| m["id"].as_str().map(str::to_string));
        let models: Vec<String> = std::iter::once(own.to_string()).chain(others).collect();
        splash.tend(&self.ollama, &models);
    }

    /// The extra models the followed site names for this computer.
    fn optional(&self) -> Vec<Value> {
        let Some(f) = &self.followed else { return Vec::new() };
        if f.site == OWN_PICK {
            return profiles::optional(&self.computer);
        }
        self.sites.iter().find(|p| p.saved.id == f.site).map(|p| p.optional.clone()).unwrap_or_default()
    }

    /// How each extra model stands, starting the download of a wanted one.
    /// Nothing is offered or fetched until the computer's own model is ready,
    /// nor to a computer no site named a model for: there it only lists what is
    /// installed, to be removed.
    fn step_extras(&mut self, own: Option<&str>) -> Vec<Extra> {
        let Some(own) = own else { return Vec::new() };
        let alone = self.followed.as_ref().is_some_and(|f| f.site == OWN_PICK);
        let mut out = Vec::new();
        for o in self.optional() {
            let Some(model) = o["model"].as_str().filter(|m| !m.is_empty() && *m != own).map(str::to_string) else { continue };
            let bytes = o["download_bytes"].as_u64().unwrap_or(0) + self.splash.as_ref().map(|s| s.helper_bytes(&o)).unwrap_or(0);
            let (current, prep) = self.extra_prep.lock().unwrap().clone();
            let mine = current == model;
            let state = match &prep {
                Prep::Running(p) if mine => ExtraState::Installing { percent: p.percent(), detail: p.detail.clone() },
                _ if self.ollama.show(&model).is_some() => {
                    if mine && matches!(prep, Prep::Done(_)) {
                        // New since the list was last read: report it at once.
                        *self.extra_prep.lock().unwrap() = (String::new(), Prep::Idle);
                        self.extras_read = None;
                    }
                    ExtraState::Installed
                }
                _ if alone => continue,
                _ => match self.store.extra_choice(&model) {
                    Some(true) => match &prep {
                        Prep::Failed(why, at) if mine && at.elapsed() < RETRY_PREP_AFTER => ExtraState::Failed(why.clone()),
                        // One at a time.
                        Prep::Running(_) => ExtraState::Installing { percent: 0, detail: "Waiting".into() },
                        _ => {
                            self.start_extra(&model, o.clone());
                            ExtraState::Installing { percent: 0, detail: "Starting".into() }
                        }
                    },
                    choice => {
                        let needed = bytes + model::DISK_MARGIN_BYTES;
                        let room = self.extra_room().map(|free| free >= needed).unwrap_or(false);
                        match (room, choice) {
                            (false, _) => ExtraState::NoRoom(needed.div_ceil(1_000_000_000)),
                            (true, None) => ExtraState::Ask,
                            (true, _) => ExtraState::Available,
                        }
                    }
                },
            };
            out.push(Extra {
                label: o["label"].as_str().unwrap_or(&model).to_string(),
                about: o["about"].as_str().unwrap_or_default().to_string(),
                download_gb: bytes.div_ceil(1_000_000_000),
                model,
                state,
            });
        }
        out
    }

    /// Free disk where the models are kept.
    fn extra_room(&self) -> Option<u64> {
        #[cfg(test)]
        if let Some(free) = self.free_for_tests {
            return Some(free);
        }
        // Before the first download the folder itself may not be there.
        host::free_bytes(self.ollama.models_dir()).or_else(|| host::free_bytes(self.store.dir()))
    }

    fn start_extra(&self, model: &str, profile: Value) {
        *self.extra_prep.lock().unwrap() = (model.to_string(), Prep::Running(Progress { done: 0, total: 0, detail: "Starting".into() }));
        let slot = self.extra_prep.clone();
        let ollama = self.ollama.clone();
        let gpu_memory_gb = self.gpu.1;
        let model = model.to_string();
        std::thread::spawn(move || {
            let progress_to = slot.clone();
            let name = model.clone();
            let result = model::prepare(&ollama, &profile, gpu_memory_gb, |p| {
                *progress_to.lock().unwrap() = (name.clone(), Prep::Running(p));
            });
            let ended = match result {
                Ok(()) => Prep::Done(model.clone()),
                Err(e) => Prep::Failed(e.0, Instant::now()),
            };
            *slot.lock().unwrap() = (model, ended);
        });
    }

    /// Does the followed site name this as an extra for this computer?
    fn is_optional(&self, model: &str) -> bool {
        self.optional().iter().any(|o| o["model"].as_str() == Some(model))
    }

    fn install_extra(&mut self, model: &str) {
        if self.is_optional(model) {
            self.store.set_extra_choice(model, true);
        }
    }

    /// A question may be answered days after it was asked, so a no counts only
    /// while nothing else was answered, and it records and does nothing more.
    fn decline_extra(&mut self, model: &str) {
        if self.is_optional(model) && self.store.extra_choice(model).is_none() {
            self.store.set_extra_choice(model, false);
        }
    }

    /// Only a model the followed site names as an extra can be removed, and
    /// never the computer's own: not the one it runs (`profile_model`), nor
    /// the one it was just asked to run and has not turned to yet (`followed`).
    fn remove_extra(&mut self, model: &str) {
        let Some(followed) = &self.followed else { return };
        let own = followed.profile["model"].as_str() == Some(model) || self.profile_model.as_deref() == Some(model);
        let downloading = matches!(&*self.extra_prep.lock().unwrap(), (m, Prep::Running(_)) if m == model);
        if own || downloading || !self.is_optional(model) {
            return;
        }
        self.store.set_extra_choice(model, false);
        if self.ollama.show(model).is_some() {
            if let Some(s) = &self.splash {
                s.forget(&self.ollama, model);
            }
            if let Err(e) = self.ollama.delete(model) {
                self.notice = Some(e.0);
            }
            self.extras_read = None;
        }
    }

    fn facts(&self, id: &str) -> Option<Value> {
        let f = self.ollama.show(id)?;
        // Ollama says only that a model thinks. One that cannot be told not
        // to is named so by the site.
        let always = self.optional().iter().any(|o| o["model"].as_str() == Some(id) && o["thinking"].as_str() == Some("always"));
        Some(json!({
            "id": id,
            "tools": f.tools,
            "thinking": if !f.thinking { "none" } else if always { "always" } else { "optional" },
            "vision": f.vision,
            "context": f.context,
            "loaded_context": self.ollama.loaded_context(id).or_else(|| context_setting(&self.env)),
        }))
    }

    /// The other models in the app's Ollama (put there by hand), by name.
    /// Read every `EXTRAS_EVERY`, not every check-in.
    fn other_models(&mut self, own: &str) -> Vec<Value> {
        if self.extras_read.map(|t| t.elapsed() >= EXTRAS_EVERY).unwrap_or(true) {
            self.extras_read = Some(Instant::now());
            if let Some(names) = self.ollama.installed() {
                self.extras = extra_names(&names, own).iter().filter_map(|n| self.facts(n)).collect();
            }
        }
        self.extras.clone()
    }

    fn report(&mut self, prep: &Prep, ready_model: Option<&str>, busy: bool) -> Value {
        let (state, detail) = match prep {
            _ if ready_model.is_some() => ("ready", self.runner_note().unwrap_or_default()),
            Prep::Running(p) => ("preparing", format!("{} ({}%)", p.detail, p.percent())),
            Prep::Failed(why, _) => ("problem", why.clone()),
            _ => ("preparing", "Starting".to_string()),
        };
        // Its own model first, then the others by name.
        let mut models = Vec::new();
        if let Some(m) = ready_model {
            if let Some(f) = self.facts(m) {
                models.push(f);
                models.extend(self.other_models(m));
                models.truncate(MAX_REPORTED_MODELS);
            }
        }
        let own = if models.is_empty() { None } else { ready_model };
        json!({
            "app_version": env!("CARGO_PKG_VERSION"),
            "ollama_version": self.ollama.version(),
            "updates": self.updates.report(),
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
            "own_model": own,
            "busy": busy,
            // A program's own request is answered too (`relay::run_program_job`).
            "answers_programs": true,
        })
    }
}

enum Heard {
    Nothing,
    Job(Value),
    /// The site removed this computer; the list changed.
    Dropped,
}

fn new_paired(saved: &SavedSite) -> Paired {
    Paired {
        saved: saved.clone(),
        client: Site::new(&saved.base, None),
        standing: Standing::Starting,
        due: Instant::now(),
        failed: 0,
        offer: None,
        optional: Vec::new(),
        answered: false,
        program: None,
        searches: None,
        address: None,
        gives: Gives::Unsaid,
        address_lost: false,
        address_trouble: String::new(),
        address_due: Instant::now(),
    }
}

/// A check-in that asked for no work is handed none; were one ever in its
/// answer it is not this thread's to take.
fn without_job(mut data: Value) -> Value {
    if let Some(o) = data.as_object_mut() {
        o.remove("job");
    }
    data
}

/// What `choose_followed` needs of one site, in list order.
pub struct FollowView<'a> {
    pub id: &'a str,
    /// It has answered a check-in this run.
    pub answered: bool,
    /// The profile and settings of that answer, when it gave a profile.
    pub offer: Option<&'a (Value, Vec<(String, String)>)>,
}

/// The site to follow and what it asks for. Pure.
///
/// In list order: a site that answered with a profile is followed; one that
/// answered without (a shortfall) is passed over; one not heard yet this run
/// is followed on what is remembered of it, and otherwise waited for until
/// `FOLLOW_GRACE` has passed since the start, then passed over.
pub fn choose_followed(sites: &[FollowView], remembered: Option<&Followed>, since_start: Duration) -> Option<Followed> {
    for s in sites {
        if s.answered {
            if let Some((profile, env)) = s.offer {
                return Some(Followed { site: s.id.to_string(), profile: profile.clone(), env: env.clone() });
            }
            continue;
        }
        if let Some(r) = remembered.filter(|r| r.site == s.id) {
            return Some(r.clone());
        }
        if since_start < FOLLOW_GRACE {
            // Wait for it; meanwhile go on with what is already followed.
            return remembered.filter(|r| sites.iter().any(|x| x.id == r.site)).cloned();
        }
    }
    None
}

/// The names in Ollama's store other than `own`, as a site should hear them:
/// `name:latest` is `name`, sorted, once each.
pub fn extra_names(installed: &[String], own: &str) -> Vec<String> {
    let plain = |n: &str| n.strip_suffix(":latest").unwrap_or(n).to_string();
    let own = plain(own);
    let mut out: Vec<String> = installed.iter().map(|n| plain(n)).filter(|n| !n.is_empty() && *n != own).collect();
    out.sort();
    out.dedup();
    out
}

/// Leave every site: revoke each credential there (best effort; a site may be
/// unreachable) and forget them all here. Needs no Ollama, so the
/// uninstallers can run it where Ollama was never downloaded.
///
/// Refused while the saved sign-ins cannot be read: no site could be told,
/// and the passwords would stay behind, live.
pub fn leave(store: &Store) -> Result<(), String> {
    let passwords = store.passwords().map_err(|e| cannot_leave(&e))?;
    for saved in store.sites() {
        if let Some(p) = passwords.get(&saved.id) {
            let _ = Site::new(&saved.base, Some(p.clone())).quick_action("ai_host_unlink", &json!({}));
        }
        store.remove_site(&saved.id);
    }
    let _ = store.clear_passwords();
    store.set_followed(None);
    Ok(())
}

fn cannot_leave(why: &str) -> String {
    format!("This computer's saved sign-ins cannot be read right now ({why}), so no site can be left. Unlock the computer's keychain and try again.")
}

/// Leave the site at `base`, if this computer is paired with it. Returns
/// whether it was. Refused while the saved sign-ins cannot be read.
pub fn leave_one(store: &Store, base: &str) -> Result<bool, String> {
    let base = crate::site::normalize_base(base);
    let Some(saved) = store.sites().into_iter().find(|s| s.base == base) else { return Ok(false) };
    let passwords = store.passwords().map_err(|e| cannot_leave(&e))?;
    if let Some(p) = passwords.get(&saved.id) {
        let _ = Site::new(&saved.base, Some(p.clone())).quick_action("ai_host_unlink", &json!({}));
    }
    store.set_password(&saved.id, None).map_err(|e| cannot_leave(&e))?;
    store.remove_site(&saved.id);
    Ok(true)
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

#[cfg(test)]
mod tests {
    use super::*;
    use crate::store::tests::{temp_dir, FakeSlot};
    use std::io::{BufRead, BufReader, Read, Write};
    use std::net::{TcpListener, TcpStream};

    fn followed(site: &str, model: &str) -> Followed {
        Followed { site: site.into(), profile: json!({"model": model}), env: vec![] }
    }

    #[test]
    fn the_earliest_site_that_gives_a_profile_is_followed() {
        let a = (json!({"model": "ma"}), vec![]);
        let b = (json!({"model": "mb"}), vec![]);
        let late = Duration::from_secs(120);
        let v = |id, answered, offer| FollowView { id, answered, offer };

        let got = choose_followed(&[v("a", true, Some(&a)), v("b", true, Some(&b))], None, late);
        assert_eq!(got, Some(followed("a", "ma")));

        // A shortfall is passed over while it lasts.
        let got = choose_followed(&[v("a", true, None), v("b", true, Some(&b))], Some(&followed("a", "ma")), late);
        assert_eq!(got, Some(followed("b", "mb")));

        // A later site answering first changes nothing: the earliest is remembered.
        let got = choose_followed(&[v("a", false, None), v("b", true, Some(&b))], Some(&followed("a", "ma")), Duration::from_secs(1));
        assert_eq!(got, Some(followed("a", "ma")));
        // And is still followed while it cannot be reached.
        let got = choose_followed(&[v("a", false, None), v("b", true, Some(&b))], Some(&followed("a", "ma")), late);
        assert_eq!(got, Some(followed("a", "ma")));

        // Nothing remembered of the earliest: it is waited for, then passed over.
        let got = choose_followed(&[v("a", false, None), v("b", true, Some(&b))], None, Duration::from_secs(5));
        assert_eq!(got, None);
        let got = choose_followed(&[v("a", false, None), v("b", true, Some(&b))], None, late);
        assert_eq!(got, Some(followed("b", "mb")));

        // Waiting for a new earliest site does not drop the one already followed.
        let got = choose_followed(&[v("a", false, None), v("b", true, Some(&b))], Some(&followed("b", "mb")), Duration::from_secs(5));
        assert_eq!(got, Some(followed("b", "mb")));

        // What is remembered of a site no longer listed is not followed.
        let got = choose_followed(&[v("b", false, None)], Some(&followed("gone", "mx")), Duration::from_secs(5));
        assert_eq!(got, None);
        assert_eq!(choose_followed(&[], Some(&followed("gone", "mx")), late), None);
    }

    /// Without a site: it prepares the app's own pick, is ready, and a request
    /// from a program is answered. Then a site joins and decides.
    #[test]
    fn without_a_site_it_runs_its_own_pick_until_one_gives_a_profile() {
        let ollama = pretend_ollama(Duration::ZERO);
        let (mut agent, _) = agent_for("alone", &[], &ollama);
        assert!(agent.own_pick.is_err(), "too small in tests");
        steps(&mut agent, 2);
        assert_eq!(shown(&agent), State::TooSmall("too small for tests".into()));

        agent.own_pick = Ok(followed(OWN_PICK, OWN));
        steps(&mut agent, 3);
        assert_eq!(shown(&agent), State::Ready);
        assert_eq!(agent.status.lock().unwrap().models, [OWN, "trial"]);
        assert!(agent.status.lock().unwrap().extras.is_empty(), "no second model is offered");
        assert_eq!(agent.store.followed(), Some(followed(OWN_PICK, OWN)), "so the next start is not a first one");

        // Paired and not heard yet: it goes on with its own.
        let site = pretend_site(Some("theirs"), vec![]);
        let saved = agent.store.add_site(&site.base, None).unwrap();
        agent.store.set_password(&saved.id, Some("secret")).unwrap();
        agent.load_sites();
        agent.follow();
        assert_eq!(agent.followed, Some(followed(OWN_PICK, OWN)));
        steps(&mut agent, 2);
        assert_eq!(agent.followed.as_ref().map(|f| (f.site.as_str(), f.profile["model"].as_str())), Some((saved.id.as_str(), Some("theirs"))));

        agent.leave_site(&saved.id);
        steps(&mut agent, 2);
        assert_eq!(agent.followed, Some(followed(OWN_PICK, OWN)), "after the last site it is its own again");
    }

    #[test]
    fn other_models_are_named_plainly_without_its_own() {
        let installed: Vec<String> = ["zeta:latest", "own-model:latest", "alpha:7b", "alpha:7b", "beta"].iter().map(|s| s.to_string()).collect();
        assert_eq!(extra_names(&installed, "own-model"), vec!["alpha:7b", "beta", "zeta"]);
        assert_eq!(extra_names(&installed, "alpha:7b"), vec!["beta", "own-model", "zeta"]);
    }

    /// A stand-in for a site and for Ollama on loopback. Every request is
    /// recorded as (path, body); `answer` decides what goes back.
    struct Stand {
        base: String,
        seen: Arc<Mutex<Vec<(String, Value)>>>,
    }

    fn stand(answer: impl Fn(&str, &Value) -> (u16, String) + Send + Sync + 'static) -> Stand {
        let listener = TcpListener::bind("127.0.0.1:0").unwrap();
        let base = format!("http://{}", listener.local_addr().unwrap());
        let seen: Arc<Mutex<Vec<(String, Value)>>> = Arc::new(Mutex::new(Vec::new()));
        let record = seen.clone();
        let answer = Arc::new(answer);
        std::thread::spawn(move || {
            for stream in listener.incoming() {
                let Ok(stream) = stream else { continue };
                let record = record.clone();
                let answer = answer.clone();
                std::thread::spawn(move || serve(stream, &record, &*answer));
            }
        });
        Stand { base, seen }
    }

    fn serve(mut stream: TcpStream, record: &Mutex<Vec<(String, Value)>>, answer: &dyn Fn(&str, &Value) -> (u16, String)) {
        let mut reader = BufReader::new(stream.try_clone().unwrap());
        loop {
            let mut line = String::new();
            if reader.read_line(&mut line).unwrap_or(0) == 0 {
                return;
            }
            let path = line.split_whitespace().nth(1).unwrap_or("").to_string();
            let mut length = 0usize;
            loop {
                let mut h = String::new();
                if reader.read_line(&mut h).unwrap_or(0) == 0 {
                    return;
                }
                if h.trim().is_empty() {
                    break;
                }
                if let Some(v) = h.to_ascii_lowercase().strip_prefix("content-length:") {
                    length = v.trim().parse().unwrap_or(0);
                }
            }
            let mut body = vec![0u8; length];
            if reader.read_exact(&mut body).is_err() {
                return;
            }
            let body: Value = serde_json::from_slice(&body).unwrap_or(Value::Null);
            record.lock().unwrap().push((path.clone(), body.clone()));
            let (code, text) = answer(&path, &body);
            let head = format!("HTTP/1.1 {code} X\r\nContent-Type: application/json\r\nContent-Length: {}\r\n\r\n", text.len());
            if stream.write_all(head.as_bytes()).is_err() || stream.write_all(text.as_bytes()).is_err() {
                return;
            }
        }
    }

    const OWN: &str = "own-model";

    /// An Ollama that has `OWN` and one model put there by hand, and answers
    /// a chat after `slow`.
    fn pretend_ollama(slow: Duration) -> Stand {
        stand(move |path, _| match path {
            "/api/version" => (200, r#"{"version":"0.0.0"}"#.into()),
            "/api/tags" => (200, format!(r#"{{"models":[{{"name":"trial:latest"}},{{"name":"{OWN}:latest"}}]}}"#)),
            "/api/show" => (200, r#"{"capabilities":["tools"],"model_info":{"x.context_length":4096}}"#.into()),
            "/api/ps" => (200, r#"{"models":[]}"#.into()),
            "/v1/chat/completions" => {
                std::thread::sleep(slow);
                (200, "data: {\"choices\":[{\"index\":0,\"delta\":{\"content\":\"hi\"}}]}\n\ndata: [DONE]\n\n".into())
            }
            _ => (200, "{}".into()),
        })
    }

    /// A site: its check-ins answer `profile` (or a shortfall) and hand over
    /// each id in `jobs` once, to a check-in that asks.
    fn pretend_site(profile: Option<&'static str>, jobs: Vec<i64>) -> Stand {
        let jobs = Mutex::new(jobs);
        stand(move |path, body| {
            if path.ends_with("/ai_host_poll") {
                let job = if body["want_job"].as_bool() == Some(true) { jobs.lock().unwrap().pop() } else { None };
                let job = match job {
                    Some(id) => json!({"id": id, "request": {"model": profile.unwrap_or(OWN), "messages": []}}),
                    None => Value::Null,
                };
                let profile = match profile {
                    Some(m) => json!({"key": "k", "model": m}),
                    None => Value::Null,
                };
                let data = json!({"name": "Pretend", "profile": profile, "shortfall": if profile.is_null() { json!("too small") } else { Value::Null },
                    "ollama_env": {"OLLAMA_KEEP_ALIVE": "1h"}, "job": job});
                return (200, json!({"data": data}).to_string());
            }
            if path.ends_with("/ai_host_stream") {
                return (200, r#"{"data":{"status":"running"}}"#.into());
            }
            (200, r#"{"data":{}}"#.into())
        })
    }

    fn polls(s: &Stand) -> Vec<Value> {
        s.seen.lock().unwrap().iter().filter(|(p, _)| p.ends_with("/ai_host_poll")).map(|(_, b)| b.clone()).collect()
    }

    fn calls(s: &Stand, action: &str) -> usize {
        s.seen.lock().unwrap().iter().filter(|(p, _)| p.ends_with(action)).count()
    }

    /// An agent paired with `sites`, its own model already prepared.
    fn agent_for(tag: &str, sites: &[&Stand], ollama: &Stand) -> (Agent, Vec<String>) {
        let dir = temp_dir(tag);
        let store = Store::open_with(&dir, Box::new(FakeSlot::default())).unwrap();
        let mut ids = Vec::new();
        for s in sites {
            let saved = store.add_site(&s.base, None).unwrap();
            store.set_password(&saved.id, Some("secret")).unwrap();
            ids.push(saved.id);
        }
        let mut agent = Agent::new(store, Ollama::external(&ollama.base, dir.join("models")), first_status());
        // Whatever the box that runs the tests could run.
        agent.own_pick = Err("too small for tests".into());
        *agent.prep.lock().unwrap() = Prep::Done(OWN.into());
        (agent, ids)
    }

    fn steps(agent: &mut Agent, n: usize) {
        for _ in 0..n {
            agent.step();
            for p in agent.sites.iter_mut() {
                p.due = Instant::now();
            }
        }
    }

    fn shown(agent: &Agent) -> State {
        agent.status.lock().unwrap().state.clone()
    }

    #[test]
    fn a_site_a_program_asks_through_is_asked_for_work_sooner_without_another_look_at_the_computer() {
        let ollama = pretend_ollama(Duration::ZERO);
        let handed = AtomicBool::new(false);
        let a = stand(move |path, body| {
            let job = path.ends_with("/ai_host_poll") && body["want_job"] == true && !handed.swap(true, Ordering::SeqCst);
            let job = if job { json!({"id": 1, "model": OWN, "path": "/v1/chat/completions", "body": "{\"stream\":true}"}) } else { Value::Null };
            (200, json!({"data": {"status": "running", "profile": {"key": "k", "model": OWN}, "job": job}}).to_string())
        });
        let b = pretend_site(Some(OWN), vec![]);
        let (mut agent, _) = agent_for("sooner", &[&a, &b], &ollama);
        while calls(&a, "/ai_host_finish") == 0 {
            agent.step();
        }
        assert!(polls(&a)[0]["report"]["answers_programs"] == true);
        agent.step(); // everybody is due after a job
        let looks = calls(&ollama, "/api/show");
        let wait = agent.step();
        assert!(wait <= POLL_SOON, "{wait:?}");
        assert!(agent.sites[0].due <= Instant::now() + POLL_SOON && agent.sites[1].due > Instant::now() + POLL_SOON, "the other site as always");
        std::thread::sleep(POLL_SOON);
        let before = polls(&a).len();
        agent.step();
        assert_eq!(polls(&a).len(), before + 1);
        assert_eq!(calls(&ollama, "/api/show"), looks, "what was found last is said again");
        for (ago, every) in [(0, POLL_SOON), (13, POLL_LATER), (61, POLL_EVERY)] {
            agent.sites[0].program = Instant::now().checked_sub(Duration::from_secs(ago));
            assert_eq!(agent.sites[0].poll_every(), every, "{ago} s after a request");
        }
    }

    /// An agent that runs its own Ollama, a stand-in of the pinned version, and is
    /// offered 0.99.1, whose program is the shell script `new`. In it, SELF is
    /// what a working one runs.
    #[cfg(unix)]
    fn agent_with_a_newer_ollama(tag: &str, new: &str, sites: &[&Stand]) -> Agent {
        use std::os::unix::fs::PermissionsExt;
        let port = crate::others::tests::free_port();
        let stand_in = pretend_ollama(Duration::ZERO);
        let (mut agent, _) = agent_for(tag, sites, &stand_in);
        let dir = agent.store.dir().to_path_buf();
        let own = format!("exec '{}' serve", std::env::current_exe().unwrap().display());
        let script = |at: &std::path::Path, body: &str| {
            std::fs::create_dir_all(at.parent().unwrap()).unwrap();
            std::fs::write(at, format!("#!/bin/sh\n{}\n", body.replace("SELF", &own))).unwrap();
            std::fs::set_permissions(at, std::fs::Permissions::from_mode(0o755)).unwrap();
        };
        let old: &'static dist::Dist = &dist::OLLAMA_MACOS;
        script(&dist::exe(&dir, old), &format!("export OLLAMA_STAND_IN_VERSION={}; SELF", old.version));
        let making = dir.join("making");
        script(&making.join("ollama"), new);
        let made = dir.join("made.tgz");
        assert!(std::process::Command::new("tar").arg("-czf").arg(&made).arg("-C").arg(&making).arg("ollama").status().unwrap().success());
        let body = std::fs::read(&made).unwrap();
        let release = update::Release {
            version: "0.99.1".into(),
            file: "ollama-darwin.tgz".into(),
            size: body.len() as u64,
            sha256: crate::model::tests::sha_of(&body),
            url: crate::model::tests::serve(body),
        };
        agent.ollama = Arc::new(Ollama::build(format!("http://127.0.0.1:{port}"), Some(dist::exe(&dir, old)), dir.join("models"), None));
        agent.updates.uses_ollama(old);
        agent.updates.ways.ollama = Arc::new(move || Ok(release.clone()));
        agent.updates.ways.signed = Arc::new(|_| Ok(()));
        agent.own_pick = Ok(Followed { ..followed(OWN_PICK, OWN) });
        agent.updates.look_now();
        agent
    }

    #[cfg(unix)]
    fn until(agent: &mut Agent, what: &str, is: impl Fn(&Agent) -> bool) {
        let start = Instant::now();
        while !is(agent) {
            assert!(start.elapsed() < Duration::from_secs(30), "{what}: {:?}", agent.status.lock().unwrap());
            agent.step();
            std::thread::sleep(Duration::from_millis(20));
        }
    }

    #[cfg(unix)]
    fn offer(agent: &Agent) -> Option<update::OfferState> {
        agent.status.lock().unwrap().updates.first().map(|o| o.state.clone())
    }

    #[cfg(unix)]
    #[test]
    fn a_newer_ollama_takes_over_once_nothing_else_is_under_way() {
        let mut agent = agent_with_a_newer_ollama("newer", "export OLLAMA_STAND_IN_VERSION=0.99.1; SELF", &[]);
        until(&mut agent, "offered", |a| offer(a) == Some(update::OfferState::Offered) && shown(a) == State::Ready);
        assert_eq!(agent.ollama.version().as_deref(), Some(dist::OLLAMA_MACOS.version));
        assert_eq!(agent.report(&Prep::Idle, None, false)["updates"], json!([{"name": "ollama", "version": "0.99.1", "state": "offered"}]));

        // A model is being downloaded through the old one: it waits.
        *agent.extra_prep.lock().unwrap() = ("other".into(), Prep::Running(Progress { done: 0, total: 0, detail: String::new() }));
        agent.command(Command::Update(What::Ollama, "0.99.1".into()));
        until(&mut agent, "waiting", |a| offer(a) == Some(update::OfferState::Waiting));
        // Nor does tidying up the old copies take it away.
        agent.old_ollamas_removed = false;
        steps(&mut agent, 3);
        assert!(agent.store.dir().join("ollama-0.99.1/ollama").exists(), "it is still there");
        assert_eq!((offer(&agent), agent.ollama.version().as_deref()), (Some(update::OfferState::Waiting), Some(dist::OLLAMA_MACOS.version)));
        *agent.extra_prep.lock().unwrap() = (String::new(), Prep::Idle);

        agent.step();
        assert_eq!((offer(&agent), agent.ollama.version().as_deref()), (None, Some("0.99.1")));
        steps(&mut agent, 1);
        let dir = agent.store.dir().to_path_buf();
        assert_eq!(store::kept_ollama(&dir).as_deref(), Some("0.99.1"), "the next start runs it");
        assert!(!dist::exe(&dir, &dist::OLLAMA_MACOS).exists() && dir.join("ollama-0.99.1").exists(), "the old one is gone");
        steps(&mut agent, 2);
        assert_eq!(shown(&agent), State::Ready);
        // Asked again, there is nothing newer.
        agent.updates.look_now();
        steps(&mut agent, 3);
        assert_eq!(offer(&agent), None);
        agent.ollama.stop();
        let _ = std::fs::remove_dir_all(dir);
    }

    #[cfg(unix)]
    #[test]
    fn the_old_ollama_comes_back_when_the_new_one_does_not_work() {
        for (tag, new, why, beside) in [
            // Seen beside the old one, which goes on; the last two only once it is in its place.
            ("ends", "exit 3", "stopped as it started", true),
            ("lies", "export OLLAMA_STAND_IN_VERSION=0.99.0; SELF", "version 0.99.0", true),
            ("later", "case $OLLAMA_MODELS in */models) exit 3;; esac; export OLLAMA_STAND_IN_VERSION=0.99.1; SELF", "stopped as it started", false),
            ("wrong", "export OLLAMA_STAND_IN_VERSION=0.99.1 OLLAMA_STAND_IN_SAYS=apple; SELF", "test question wrong", false),
        ] {
            let mut agent = agent_with_a_newer_ollama(tag, new, &[]);
            until(&mut agent, "offered", |a| offer(a) == Some(update::OfferState::Offered) && shown(a) == State::Ready);
            let old = agent.ollama.pid();
            agent.command(Command::Update(What::Ollama, "0.99.1".into()));
            until(&mut agent, "undone", |a| matches!(offer(a), Some(update::OfferState::Undone(e)) if e.contains(why)));
            assert_eq!(agent.ollama.version().as_deref(), Some(dist::OLLAMA_MACOS.version), "{tag}");
            assert_eq!(agent.ollama.pid() == old, beside, "{tag}: did the old one go on?");
            steps(&mut agent, 1);
            assert_eq!(shown(&agent), State::Ready, "{tag}");
            let dir = agent.store.dir().to_path_buf();
            assert_eq!((store::kept_ollama(&dir), agent.store.ollama_refused().as_deref()), (None, Some("0.99.1")), "{tag}");
            assert!(dist::exe(&dir, &dist::OLLAMA_MACOS).exists() && !dir.join("ollama-0.99.1").exists(), "{tag}");
            assert!(!agent.updates.start(What::Ollama, "0.99.1"), "{tag}: not tried again");
            agent.updates.look_now();
            until(&mut agent, "not offered again", |a| offer(a).is_none());
            agent.ollama.stop();
            let _ = std::fs::remove_dir_all(dir);
        }
    }

    #[cfg(unix)]
    #[test]
    fn a_site_can_press_update_for_what_is_on_offer_and_for_nothing_else() {
        let wanted = Arc::new(Mutex::new("0.99.2".to_string()));
        let asks = wanted.clone();
        let site = stand(move |path, _| {
            let data = if path.ends_with("/ai_host_poll") { json!({"shortfall": "none", "do_update": *asks.lock().unwrap()}) } else { json!({}) };
            (200, json!({"data": data}).to_string())
        });
        let mut agent = agent_with_a_newer_ollama("asked", "export OLLAMA_STAND_IN_VERSION=0.99.1; SELF", &[&site]);
        until(&mut agent, "offered", |a| offer(a) == Some(update::OfferState::Offered) && a.ready.is_some());
        steps(&mut agent, 3);
        assert_eq!(offer(&agent), Some(update::OfferState::Offered), "another version than the one on offer");
        *wanted.lock().unwrap() = "0.99.1".into();
        for p in agent.sites.iter_mut() {
            p.due = Instant::now();
        }
        until(&mut agent, "updated", |a| a.ollama.version().as_deref() == Some("0.99.1"));
        let polled = polls(&site);
        assert!(polled.iter().any(|p| p["report"]["updates"][0]["state"] == "offered"));
        agent.ollama.stop();
        let _ = std::fs::remove_dir_all(agent.store.dir());
    }

    #[test]
    fn two_sites_are_served_in_turn_and_each_hears_its_own_model_and_the_others() {
        let ollama = pretend_ollama(Duration::ZERO);
        let a = pretend_site(Some(OWN), vec![11]);
        let b = pretend_site(Some(OWN), vec![22, 21]);
        let (mut agent, _) = agent_for("turn", &[&a, &b], &ollama);
        steps(&mut agent, 8);

        assert_eq!(calls(&a, "/ai_host_finish"), 1, "the first site's job was done");
        assert_eq!(calls(&b, "/ai_host_finish"), 2, "and both of the second's");
        // The order jobs finished in: b's first never came before a's turn.
        let done: Vec<i64> = [&a, &b]
            .iter()
            .flat_map(|s| s.seen.lock().unwrap().iter().filter(|(p, _)| p.ends_with("/ai_host_finish")).map(|(_, b)| b["job_id"].as_i64().unwrap()).collect::<Vec<_>>())
            .collect();
        assert_eq!(done, vec![11, 21, 22]);

        for site in [&a, &b] {
            let ready = polls(site).into_iter().find(|p| p["report"]["state"] == "ready").expect("a ready report");
            assert_eq!(ready["report"]["own_model"], OWN);
            let ids: Vec<&str> = ready["report"]["models"].as_array().unwrap().iter().map(|m| m["id"].as_str().unwrap()).collect();
            assert_eq!(ids, vec![OWN, "trial"], "its own first, then the others by name");
        }
    }

    #[test]
    fn a_site_with_work_waiting_does_not_take_two_turns_while_another_waits() {
        // No clock is pushed here: after the first site's job the other
        // sites' clocks were just set by what they heard during it.
        // A job longer than the check-in clock: at its end the site served is
        // long due and the other heard from the computer a moment ago.
        let ollama = pretend_ollama(Duration::from_millis(2600));
        let a = pretend_site(Some(OWN), vec![12, 11]);
        let b = pretend_site(Some(OWN), vec![22, 21]);
        let (mut agent, _) = agent_for("turn2", &[&a, &b], &ollama);
        let until = Instant::now() + Duration::from_secs(40);
        while calls(&a, "/ai_host_finish") + calls(&b, "/ai_host_finish") < 2 && Instant::now() < until {
            agent.step();
        }
        // Both have more waiting, and each was served once.
        assert_eq!(calls(&a, "/ai_host_finish"), 1, "neither site took two turns running");
        assert_eq!(calls(&b, "/ai_host_finish"), 1);
    }

    #[test]
    fn while_a_job_runs_the_other_site_hears_busy_and_is_never_asked_for_work() {
        let ollama = pretend_ollama(Duration::from_millis(1500));
        let a = pretend_site(Some(OWN), vec![]);
        let b = pretend_site(Some(OWN), vec![7]);
        let (mut agent, _) = agent_for("busy", &[&a, &b], &ollama);
        steps(&mut agent, 3);
        assert_eq!(calls(&b, "/ai_host_finish"), 1);
        let busy: Vec<Value> = polls(&a).into_iter().filter(|p| p["report"]["busy"] == true).collect();
        assert!(!busy.is_empty(), "the other site heard this computer was busy");
        for p in &busy {
            assert_eq!(p["want_job"], false, "a busy check-in never asks for work");
            assert_eq!(p["report"]["state"], "ready", "and still says ready, with its models");
            assert_eq!(p["report"]["own_model"], OWN);
        }
        assert!(polls(&b).iter().all(|p| p["report"]["busy"] == false), "the site being worked for hears it through the job");
    }

    /// The whole loop: every request of another computer has a site's job
    /// before and after it, and quitting starts nothing.
    #[test]
    fn many_requests_from_another_computer_wait_their_turn_each_and_quitting_does_not_wait_for_them() {
        use std::io::Write;
        let ollama = pretend_ollama(Duration::from_millis(150));
        let a = pretend_site(Some(OWN), (1..=40).collect());
        let (agent, _) = agent_for("queue", &[&a], &ollama);
        let status = agent.status.clone();
        let dir = temp_dir("others-queue");
        let (tx, rx) = std::sync::mpsc::channel();
        let port = others::tests::free_port();
        let others = others::Others::new(&dir, port, status.clone(), tx.clone());
        others.switch_on(true).unwrap();
        let key = others::saved_key(&dir).unwrap();
        let until = |what: &str, done: &dyn Fn() -> bool| {
            let start = Instant::now();
            while !done() {
                assert!(start.elapsed() < Duration::from_secs(20), "{what}");
                std::thread::sleep(Duration::from_millis(5));
            }
        };
        let ask = |n: usize| -> Vec<TcpStream> {
            until("it does not listen", &|| TcpStream::connect(("127.0.0.1", port)).is_ok());
            (0..n)
                .map(|_| {
                    let mut stream = TcpStream::connect(("127.0.0.1", port)).unwrap();
                    let body = json!({"model": OWN, "messages": [], "from": "other"}).to_string();
                    write!(stream, "POST /v1/chat/completions HTTP/1.1\r\nAuthorization: Bearer {key}\r\nContent-Length: {}\r\n\r\n{body}", body.len()).unwrap();
                    stream
                })
                .collect()
        };
        let order = || -> String {
            let seen = ollama.seen.lock().unwrap();
            seen.iter().filter(|(p, _)| p == "/v1/chat/completions").map(|(_, b)| if b["from"] == "other" { 'o' } else { 'S' }).collect()
        };
        let running = std::thread::spawn(move || agent.run(rx));
        until("no job was done", &|| order().starts_with('S'));
        let _streams = ask(6);
        until("they were not answered", &|| order().matches('o').count() == 6);
        let said = order();
        assert!(!said.contains("oo"), "{said}");

        let _streams = ask(10);
        std::thread::sleep(Duration::from_millis(100));
        others.close();
        let before = order().len();
        let started = Instant::now();
        tx.send(Command::Quit).unwrap();
        running.join().unwrap();
        assert!(started.elapsed() < Duration::from_secs(3), "{:?}", started.elapsed());
        assert!(order().len() <= before + 1, "what was under way may end, nothing else is begun");
    }

    #[test]
    fn another_computer_and_the_sites_take_turns() {
        use std::io::{Read, Write};
        let ollama = pretend_ollama(Duration::from_millis(1200));
        let a = pretend_site(Some(OWN), vec![1]);
        let (mut agent, _) = agent_for("others", &[&a], &ollama);
        let dir = temp_dir("others-agent");
        let (tx, rx) = std::sync::mpsc::channel();
        let port = others::tests::free_port();
        let others = others::Others::new(&dir, port, agent.status.clone(), tx);
        others.switch_on(true).unwrap();
        let key = others::saved_key(&dir).unwrap();
        let ask = || {
            let start = Instant::now();
            let mut stream = loop {
                match TcpStream::connect(("127.0.0.1", port)) {
                    Ok(s) => break s,
                    Err(e) => assert!(start.elapsed() < Duration::from_secs(10), "{e}"),
                }
                std::thread::sleep(Duration::from_millis(20));
            };
            let body = json!({"model": OWN, "messages": []}).to_string();
            write!(stream, "POST /v1/chat/completions HTTP/1.1\r\nAuthorization: Bearer {key}\r\nContent-Length: {}\r\n\r\n{body}", body.len()).unwrap();
            stream
        };
        let read = |mut s: TcpStream| {
            let mut out = String::new();
            let _ = s.read_to_string(&mut out);
            out
        };
        assert!(read(ask()).starts_with("HTTP/1.1 503 "), "before the first step no model is ready");

        agent.status.lock().unwrap().models = vec![OWN.into()];
        let early = ask();
        agent.command(rx.recv_timeout(Duration::from_secs(10)).unwrap());
        assert!(read(early).starts_with("HTTP/1.1 503 "), "nor for one that was let in as it went away");

        // The first step hears which model the site wants, the second does its job.
        steps(&mut agent, 2);
        assert_eq!(calls(&ollama, "/v1/chat/completions"), 1);
        assert_eq!(agent.status.lock().unwrap().models, vec![OWN.to_string(), "trial".into()]);
        let stream = ask();
        let before = polls(&a).len();
        agent.notice = Some("said to the person here".into());
        agent.command(rx.recv_timeout(Duration::from_secs(10)).unwrap());
        let said = read(stream);
        assert!(said.starts_with("HTTP/1.1 200 ") && said.contains("hi") && said.ends_with("0\r\n\r\n"), "{said:?}");
        assert!(agent.notice.is_some());
        let heard = polls(&a)[before..].to_vec();
        assert!(!heard.is_empty() && heard.iter().all(|b| b["report"]["busy"] == true && b["want_job"] == false), "{heard:?}");
        assert!(agent.sites[0].due <= Instant::now(), "the site is asked for work before the next one");

        // Without a site there is no model.
        agent.leave_all();
        agent.step();
        assert!(agent.status.lock().unwrap().models.is_empty() && agent.ready.is_none());
        others.close();
    }

    #[test]
    fn a_site_that_removes_the_computer_is_dropped_alone() {
        let ollama = pretend_ollama(Duration::ZERO);
        let gone = stand(|_, _| (403, r#"{"error":"no","data":{"unpaired":true}}"#.into()));
        let b = pretend_site(Some(OWN), vec![5]);
        let (mut agent, ids) = agent_for("gone", &[&gone, &b], &ollama);
        steps(&mut agent, 4);
        assert_eq!(agent.sites.len(), 1);
        assert_eq!(agent.sites[0].saved.id, ids[1]);
        assert_eq!(agent.store.sites().len(), 1, "it is gone from the file");
        assert_eq!(agent.store.password(&ids[0]), Password::Missing, "and its password from the slot");
        assert_eq!(agent.store.password(&ids[1]), Password::Known("secret".into()));
        assert_eq!(calls(&b, "/ai_host_finish"), 1, "the other is served");
    }

    #[test]
    fn a_site_that_stays_away_is_asked_less_often_and_only_whether_it_is_back() {
        let ollama = pretend_ollama(Duration::ZERO);
        let back = Arc::new(AtomicBool::new(true));
        let up = back.clone();
        let a = stand(move |path, body| match path.ends_with("/ai_host_poll") {
            true if !up.load(Ordering::SeqCst) => (500, "{}".into()),
            true => (200, json!({"data": {"profile": {"key": "k", "model": OWN}, "job": if body["want_job"] == true { json!({"id": 1, "request": {"model": OWN, "messages": []}}) } else { Value::Null }}}).to_string()),
            false => (200, r#"{"data":{"status":"running"}}"#.into()),
        });
        let (mut agent, _) = agent_for("away", &[&a], &ollama);
        agent.step();
        back.store(false, Ordering::SeqCst);
        let mut waits = Vec::new();
        for _ in 0..5 {
            agent.sites[0].due = Instant::now();
            agent.step();
            waits.push(agent.sites[0].due.saturating_duration_since(Instant::now()).as_secs() + 1);
        }
        assert_eq!(waits, vec![10, 20, 40, 60, 60]);
        back.store(true, Ordering::SeqCst);
        agent.sites[0].due = Instant::now();
        steps(&mut agent, 2);
        let asked: Vec<bool> = polls(&a).iter().map(|b| b["want_job"] == true).collect();
        assert_eq!(asked, vec![false, true, false, false, false, false, false, true], "work is asked for once it answered again");
        assert_eq!(calls(&a, "/ai_host_finish"), 1);
        assert_eq!(agent.sites[0].failed, 0);
    }

    #[test]
    fn a_site_that_does_not_answer_is_tried_again_later_and_does_not_hold_the_other() {
        let ollama = pretend_ollama(Duration::ZERO);
        let dead = Stand { base: "http://127.0.0.1:9".into(), seen: Arc::new(Mutex::new(Vec::new())) };
        let b = pretend_site(Some(OWN), vec![3]);
        let (mut agent, _) = agent_for("dead", &[&dead, &b], &ollama);
        agent.step();
        assert!(matches!(agent.sites[0].standing, Standing::Unreachable(_)));
        assert!(agent.sites[0].due > Instant::now() + Duration::from_secs(5), "it is left alone for a while");
        // With nothing remembered the dead earliest site is waited for, then passed over.
        agent.started = Instant::now() - FOLLOW_GRACE - Duration::from_secs(1);
        for _ in 0..3 {
            agent.step();
            agent.sites[1].due = Instant::now();
        }
        assert_eq!(calls(&b, "/ai_host_finish"), 1);
        assert_eq!(agent.status.lock().unwrap().sites[0].trouble.is_empty(), false);
    }

    #[test]
    fn the_earliest_site_is_followed_and_a_shortfall_is_passed_over() {
        let ollama = pretend_ollama(Duration::ZERO);
        let small = pretend_site(None, vec![]);
        let b = pretend_site(Some(OWN), vec![]);
        let c = pretend_site(Some("another-model"), vec![]);
        let (mut agent, ids) = agent_for("follow", &[&small, &b, &c], &ollama);
        steps(&mut agent, 3);
        assert_eq!(agent.followed.as_ref().map(|f| f.site.clone()), Some(ids[1].clone()), "the first that gives a profile");
        assert_eq!(agent.store.followed().map(|f| f.site), Some(ids[1].clone()), "and it is remembered");
        assert!(matches!(agent.sites[0].standing, Standing::Shortfall(_)));
        // The site whose own profile differs still hears the model the computer runs.
        let last = polls(&c).pop().unwrap();
        assert_eq!(last["report"]["own_model"], OWN);
        assert_eq!(last["report"]["state"], "ready");
    }

    #[cfg(unix)]
    #[test]
    fn a_mac_with_splash_works_at_once_and_turns_to_it_when_its_helper_is_there() {
        let rig = crate::splash::tests::Rig::new("agent");
        let site = pretend_site(Some("known"), vec![2, 1]);
        let ollama = Stand { base: rig.ollama.clone(), seen: Arc::default() };
        let (agent, _) = agent_for("splash", &[&site], &ollama);
        let mut agent = agent.with_splash(Some(rig.another(true)));
        *agent.prep.lock().unwrap() = Prep::Done("known".into());

        let note = "Answering with Splash 9.9.9-m1.";
        let until = Instant::now() + Duration::from_secs(20);
        agent.follow();
        steps(&mut agent, 1); // the site says which model; nothing is ready before that
        steps(&mut agent, 1);
        assert_eq!(calls(&site, "/ai_host_finish"), 1, "a request is answered while the helper downloads");
        while agent.runner_note().as_deref() != Some(note) {
            assert!(Instant::now() < until, "{:?}", agent.runner_note());
            std::thread::sleep(Duration::from_millis(50));
        }
        steps(&mut agent, 2);
        assert_eq!(calls(&site, "/ai_host_finish"), 2);
        let sent: Vec<String> = site.seen.lock().unwrap().iter().filter(|(p, _)| p.ends_with("/ai_host_stream")).map(|(_, b)| b["lines"].as_str().unwrap_or_default().to_string()).collect();
        assert!(sent.concat().contains("from splash"), "{sent:?}");
        let last = polls(&site).pop().unwrap();
        assert_eq!((&last["report"]["state"], &last["report"]["state_detail"]), (&json!("ready"), &json!(note)), "and the site is told");
        assert_eq!(agent.status.lock().unwrap().runner.as_deref(), Some(note));
        assert_eq!(agent.splash.as_ref().unwrap().helper_bytes(&json!({})), 0);
    }

    /// A site that also names an extra model, and an Ollama that lists it
    /// once it was pulled and not after it was deleted.
    fn with_extra(tag: &str) -> (Agent, Stand, Stand) {
        let has = Arc::new(AtomicBool::new(false));
        let ollama = stand(move |path, body| match path {
            "/api/version" => (200, r#"{"version":"0.0.0"}"#.into()),
            "/api/tags" if has.load(Ordering::Relaxed) => (200, format!(r#"{{"models":[{{"name":"extra:1b"}},{{"name":"{OWN}:latest"}}]}}"#)),
            "/api/tags" => (200, format!(r#"{{"models":[{{"name":"{OWN}:latest"}}]}}"#)),
            "/api/show" if body["model"] == "extra:1b" && !has.load(Ordering::Relaxed) => (404, r#"{"error":"not found"}"#.into()),
            "/api/show" => (200, r#"{"capabilities":["tools","thinking"],"model_info":{"x.context_length":4096}}"#.into()),
            "/api/pull" => {
                has.store(true, Ordering::Relaxed);
                (200, "{\"status\":\"success\"}\n".into())
            }
            "/api/delete" => {
                has.store(false, Ordering::Relaxed);
                (200, "{}".into())
            }
            _ => (200, "{}".into()),
        });
        let site = stand(|path, _| {
            if !path.ends_with("/ai_host_poll") {
                return (200, r#"{"data":{}}"#.into());
            }
            let extra = json!({"model": "extra:1b", "label": "Extra", "about": "Good at much.", "thinking": "always",
                "source": {"kind": "ollama", "tag": "extra:1b"}, "download_bytes": 1_000});
            (200, json!({"data": {"name": "P", "profile": {"key": "k", "model": OWN}, "ollama_env": {}, "job": null, "optional_models": [extra]}}).to_string())
        });
        let (mut agent, _) = agent_for(tag, &[&site], &ollama);
        agent.free_for_tests = Some(1_000_000_000_000);
        (agent, site, ollama)
    }

    fn extra_state(agent: &Agent) -> ExtraState {
        agent.status.lock().unwrap().extras[0].state.clone()
    }

    #[test]
    fn an_extra_model_is_asked_about_and_only_a_yes_installs_it() {
        let (mut agent, site, ollama) = with_extra("extra");
        steps(&mut agent, 3);
        assert_eq!(extra_state(&agent), ExtraState::Ask);
        assert_eq!(calls(&ollama, "/api/pull"), 0, "nothing is fetched unasked");

        agent.command(Command::DeclineExtra("extra:1b".into()));
        steps(&mut agent, 2);
        assert_eq!(extra_state(&agent), ExtraState::Available, "a no is not asked again, and can be changed");
        assert_eq!(calls(&ollama, "/api/pull"), 0);
        let again = Store::open_with(agent.store.dir(), Box::new(FakeSlot::default())).unwrap();
        assert_eq!(again.extra_choice("extra:1b"), Some(false), "the answer outlives the app");

        agent.command(Command::InstallExtra("extra:1b".into()));
        let until = Instant::now() + Duration::from_secs(20);
        while (agent.status.lock().unwrap().extras[0].state != ExtraState::Installed) && Instant::now() < until {
            steps(&mut agent, 1);
        }
        assert_eq!(extra_state(&agent), ExtraState::Installed);
        steps(&mut agent, 2);
        let last = polls(&site).pop().unwrap();
        assert_eq!(last["report"]["own_model"], OWN, "its own model stays its own");
        let models = last["report"]["models"].as_array().unwrap().clone();
        assert_eq!(models.iter().map(|m| m["id"].as_str().unwrap()).collect::<Vec<_>>(), vec![OWN, "extra:1b"]);
        assert_eq!(models[0]["thinking"], "optional");
        assert_eq!(models[1]["thinking"], "always", "the site's word that it cannot be told not to think");

        // A question left open from before, closed only now.
        agent.command(Command::DeclineExtra("extra:1b".into()));
        steps(&mut agent, 2);
        assert_eq!(calls(&ollama, "/api/delete"), 0, "turning a question down never removes a model");
        assert_eq!(extra_state(&agent), ExtraState::Installed);
        assert_eq!(agent.store.extra_choice("extra:1b"), Some(true), "nor undoes the later yes");

        agent.command(Command::RemoveExtra("extra:1b".into()));
        steps(&mut agent, 2);
        assert_eq!(calls(&ollama, "/api/delete"), 1);
        assert_eq!(extra_state(&agent), ExtraState::Available);
    }

    #[test]
    fn an_extra_model_waits_for_room_and_for_the_computers_own_model() {
        let (mut agent, _site, _ollama) = with_extra("extraroom");
        agent.free_for_tests = Some(model::DISK_MARGIN_BYTES);
        steps(&mut agent, 3);
        assert_eq!(extra_state(&agent), ExtraState::NoRoom(6), "not asked about without room");
        agent.free_for_tests = Some(model::DISK_MARGIN_BYTES + 1_000);
        steps(&mut agent, 1);
        assert_eq!(extra_state(&agent), ExtraState::Ask);
        assert!(agent.step_extras(None).is_empty(), "nothing is offered before the computer's own model is ready");

    }

    #[test]
    fn the_computers_own_model_and_one_put_there_by_hand_are_never_removed() {
        let (mut agent, _site, ollama) = with_extra("extraguard");
        steps(&mut agent, 3);
        agent.command(Command::RemoveExtra(OWN.into()));
        agent.command(Command::RemoveExtra("trial".into()));
        assert_eq!(calls(&ollama, "/api/delete"), 0, "neither is an extra");

        // A site may name its main model among the extras too. OWN is there
        // in this Ollama, so only the guards keep it.
        agent.sites[0].optional.push(json!({"model": OWN}));
        agent.command(Command::RemoveExtra(OWN.into()));
        assert_eq!(calls(&ollama, "/api/delete"), 0);
        // Followed already, while the computer still runs another.
        agent.profile_model = Some("the-old-one".into());
        agent.command(Command::RemoveExtra(OWN.into()));
        assert_eq!(calls(&ollama, "/api/delete"), 0, "the model it was just asked to run");
        // Still running it, while another is already followed.
        agent.profile_model = Some(OWN.into());
        agent.followed.as_mut().unwrap().profile = json!({"model": "the-new-one"});
        agent.command(Command::RemoveExtra(OWN.into()));
        assert_eq!(calls(&ollama, "/api/delete"), 0, "the model it still runs");
        agent.followed = None;
        agent.profile_model = None;
        agent.command(Command::RemoveExtra(OWN.into()));
        assert_eq!(calls(&ollama, "/api/delete"), 0, "nothing while no site is followed");
    }

    #[test]
    fn a_read_that_waits_for_a_person_is_said_and_then_taken_back() {
        /// A credential store that answers once somebody lets it.
        struct Asking(FakeSlot, Mutex<Receiver<()>>);
        impl store::Slot for Asking {
            fn get(&self) -> Result<Option<String>, String> {
                let _ = self.1.lock().unwrap().recv();
                self.0.get()
            }
            fn set(&self, value: &str) -> Result<(), String> {
                self.0.set(value)
            }
            fn delete(&self) -> Result<(), String> {
                self.0.delete()
            }
        }
        let ollama = pretend_ollama(Duration::ZERO);
        let a = pretend_site(Some(OWN), vec![]);
        let dir = temp_dir("asking");
        let slot = FakeSlot::default();
        let store = Store::open_with(&dir, Box::new(slot.clone())).unwrap();
        let saved = store.add_site(&a.base, None).unwrap();
        store.set_password(&saved.id, Some("secret")).unwrap();

        let (allow, answer) = std::sync::mpsc::channel();
        let store = Store::open_with(&dir, Box::new(Asking(slot, Mutex::new(answer)))).unwrap();
        let status = first_status();
        assert_eq!(status.lock().unwrap().state, State::Preparing { percent: 0, detail: "Starting".into() });
        let (shown, model_dir, base) = (status.clone(), dir.join("models"), ollama.base.clone());
        let starting = std::thread::spawn(move || Agent::new(store, Ollama::external(&base, model_dir), shown));
        let until = Instant::now() + Duration::from_secs(5);
        while !matches!(status.lock().unwrap().state, State::Problem(_)) && Instant::now() < until {
            std::thread::sleep(Duration::from_millis(5));
        }
        assert_eq!(status.lock().unwrap().state, State::Problem(WAITS_FOR_SIGN_INS.into()), "said while the question is open");
        assert!("Needs attention: ".len() + WAITS_FOR_SIGN_INS.chars().count() <= 90, "the menu cuts off the rest");
        let answered = Instant::now();
        drop(allow);
        let agent = starting.join().unwrap();
        assert!(agent.started >= answered && agent.slot_tried >= answered, "the wait for a person does not count: it would use up what the sites and the next read are given");
        assert!(matches!(status.lock().unwrap().state, State::Preparing { .. }), "and no longer once it is answered");
        assert!(agent.sites[0].client.has_secret());
        assert_eq!(while_it_waits(&status, || 7), 7);
        assert!(matches!(status.lock().unwrap().state, State::Preparing { .. }), "a quick read says nothing");
    }

    #[test]
    fn a_sign_in_that_cannot_be_read_keeps_the_site_and_one_that_is_gone_drops_it() {
        let ollama = pretend_ollama(Duration::ZERO);
        let a = pretend_site(Some(OWN), vec![]);
        let dir = temp_dir("unreadable");
        let slot = FakeSlot::default();
        let store = Store::open_with(&dir, Box::new(slot.clone())).unwrap();
        let saved = store.add_site(&a.base, None).unwrap();
        store.set_password(&saved.id, Some("secret")).unwrap();
        *slot.locked.lock().unwrap() = true;

        let mut agent = Agent::new(Store::open_with(&dir, Box::new(slot.clone())).unwrap(), Ollama::external(&ollama.base, dir.join("models")), first_status());
        agent.step();
        assert_eq!(agent.sites.len(), 1, "locked is not left");
        assert_eq!(agent.sites[0].standing, Standing::Unreadable);
        assert!(polls(&a).is_empty(), "nothing is sent without the sign-in");
        assert!(agent.status.lock().unwrap().sites[0].trouble.contains("cannot be read"));

        *slot.locked.lock().unwrap() = false;
        agent.slot_tried = Instant::now() - RETRY_SLOT_AFTER;
        agent.step();
        assert_eq!(agent.sites[0].standing, Standing::Fine, "read again once it opens");

        *slot.value.lock().unwrap() = None;
        agent.load_sites();
        assert!(agent.sites.is_empty(), "a slot that opens and holds nothing is a site that is gone");
    }

    /// Paired, and nothing remembered of the site: its answer comes first.
    #[test]
    fn a_paired_computer_fetches_nothing_of_its_own_before_the_site_has_answered() {
        let ollama = stand(|path, _| match path {
            "/api/version" => (200, r#"{"version":"0.0.0"}"#.into()),
            "/api/show" => (404, "{}".into()),
            "/api/pull" => (200, "{\"status\":\"success\"}\n".into()),
            _ => (200, r#"{"models":[]}"#.into()),
        });
        let named = |model: &str| json!({"model": model, "source": {"kind": "ollama", "tag": model}});
        let site = stand(move |_, _| (200, json!({"data": {"profile": named("theirs"), "ollama_env": {}}}).to_string()));
        let (mut agent, _) = agent_for("asked-first", &[&site], &ollama);
        agent.own_pick = Ok(Followed { site: OWN_PICK.into(), profile: named("mine"), env: vec![] });
        *agent.prep.lock().unwrap() = Prep::Idle;
        let start = Instant::now();
        while calls(&ollama, "/api/pull") == 0 && start.elapsed() < Duration::from_secs(10) {
            steps(&mut agent, 1);
            std::thread::sleep(Duration::from_millis(20));
        }
        let first = ollama.seen.lock().unwrap().iter().find(|(p, _)| p == "/api/pull").map(|(_, b)| b.to_string()).unwrap();
        assert!(first.contains("theirs"), "{first}");
    }

    /// A site that answers every check-in with `word` about web searches.
    fn site_that_searches(word: Value) -> Stand {
        stand(move |path, _| {
            let mut data = json!({"profile": {"key": "k", "model": OWN}, "job": null});
            if path.ends_with("/ai_host_poll") && !word.is_null() {
                data["web_search"] = word.clone();
            }
            (200, json!({"data": data}).to_string())
        })
    }

    /// What a pretend site does about the address for programs.
    #[derive(Clone, Default)]
    struct Office {
        /// As the check-in says it; Null from a site that is too old.
        says: Arc<Mutex<Value>>,
        /// It refuses to give one, with this.
        refuses: Arc<Mutex<Option<String>>>,
        /// It gives one and the answer does not arrive whole.
        loses: Arc<Mutex<bool>>,
        /// How many it gave.
        given: Arc<Mutex<u32>>,
    }

    /// A site that gives addresses, `jm-givenN-SECRETN` the Nth.
    fn site_that_gives(office: &Office) -> Stand {
        let office = office.clone();
        stand(move |path, _| {
            if path.ends_with("/ai_host_address") {
                if let Some(why) = office.refuses.lock().unwrap().clone() {
                    return (422, json!({"error": why}).to_string());
                }
                let mut n = office.given.lock().unwrap();
                *n += 1;
                *office.says.lock().unwrap() = json!({"state": "live", "id": format!("jm-given{n}")});
                if *office.loses.lock().unwrap() {
                    return (200, "{".into());
                }
                return (200, json!({"data": {"password": format!("jm-given{n}-SECRET{n}")}}).to_string());
            }
            (200, json!({"data": {"profile": {"key": "k", "model": OWN}, "program_address": *office.says.lock().unwrap()}}).to_string())
        })
    }

    fn address_shown(agent: &Agent) -> ProgramAddress {
        agent.status.lock().unwrap().sites[0].address.clone()
    }

    /// Why none is shown, and whether another ends one that may be in use.
    fn none_shown(agent: &Agent) -> (String, bool) {
        match address_shown(agent) {
            ProgramAddress::Gone { why, live } => (why, live),
            other => panic!("{other:?}"),
        }
    }

    fn asked_by_a_person(agent: &mut Agent, id: &str) -> Result<String, String> {
        let (tell, answer) = std::sync::mpsc::channel();
        agent.command(Command::NewAddress(id.into(), tell));
        answer.recv().unwrap()
    }

    fn offices<const N: usize>() -> ([Office; N], [Stand; N]) {
        let offices: [Office; N] = std::array::from_fn(|_| Office { says: Arc::new(Mutex::new(json!({"state": "none"}))), ..Office::default() });
        let sites = std::array::from_fn(|i| site_that_gives(&offices[i]));
        (offices, sites)
    }

    fn whole(site: &Stand, n: u32) -> String {
        format!("{}/joinery_ai/use/jm-given{n}-SECRET{n}/v1", site.base)
    }

    #[test]
    fn a_site_gives_its_address_without_being_asked_by_a_person_and_once() {
        let ollama = pretend_ollama(Duration::ZERO);
        let office = Office::default();
        *office.says.lock().unwrap() = json!({"state": "none"});
        let site = site_that_gives(&office);
        let (mut agent, ids) = agent_for("address", &[&site], &ollama);
        *agent.prep.lock().unwrap() = Prep::Running(Progress { done: 1, total: 2, detail: "Downloading".into() });
        steps(&mut agent, 3);
        assert_eq!((address_shown(&agent), calls(&site, "/ai_host_address")), (ProgramAddress::None, 0), "not before the AI can answer");

        *agent.prep.lock().unwrap() = Prep::Done(OWN.into());
        steps(&mut agent, 4);
        let ProgramAddress::Known(given) = address_shown(&agent) else { panic!("{:?}", address_shown(&agent)) };
        assert_eq!((given.whole, given.shown), (whole(&site, 1), format!("{}/joinery_ai/use/••••••••/v1", site.base)));
        assert_eq!(calls(&site, "/ai_host_address"), 1);

        // The next start has it, before the site said a word.
        let (dir, slot) = (agent.store.dir().to_path_buf(), FakeSlot::default());
        *slot.value.lock().unwrap() = Some(json!({&ids[0]: "secret"}).to_string());
        let again = Agent::new(Store::open_with(&dir, Box::new(slot)).unwrap(), Ollama::external(&ollama.base, dir.join("models")), first_status());
        assert_eq!(again.site_statuses()[0].address, address_shown(&agent));

        // A new one, asked for by a person.
        let ask = |agent: &mut Agent| asked_by_a_person(agent, &ids[0]);
        assert_eq!(ask(&mut agent), Ok(whole(&site, 2)));
        steps(&mut agent, 2);
        assert!(matches!(address_shown(&agent), ProgramAddress::Known(g) if g.whole == whole(&site, 2)));
        assert_eq!(calls(&site, "/ai_host_address"), 2);
        // Refused, the one there is stays.
        *office.refuses.lock().unwrap() = Some("Not for you.".into());
        assert!(ask(&mut agent).unwrap_err().contains("Not for you."));
        steps(&mut agent, 2);
        assert!(matches!(address_shown(&agent), ProgramAddress::Known(g) if g.whole == whole(&site, 2)));
        *office.refuses.lock().unwrap() = None;

        // Ended on the site: gone here, and no other until a person asks.
        *office.says.lock().unwrap() = json!({"state": "ended"});
        steps(&mut agent, 3);
        let (why, live) = none_shown(&agent);
        assert!(why.contains("ended on the site") && !live, "{why}");
        assert_eq!((agent.store.address(&ids[0]), calls(&site, "/ai_host_address")), (None, 3));
        assert_eq!(ask(&mut agent), Ok(whole(&site, 3)));

        agent.command(Command::Leave(ids[0].clone()));
        assert_eq!(agent.store.address(&ids[0]), None, "it goes with the site");
        assert!(ask(&mut agent).is_err());
    }

    #[test]
    fn a_site_that_gives_no_address_is_shown_with_the_reason() {
        let ollama = pretend_ollama(Duration::ZERO);
        let office = Office::default();
        let old = site_that_gives(&office);
        let (mut agent, _) = agent_for("address-old", &[&old], &ollama);
        assert_eq!(address_shown(&agent), ProgramAddress::None, "it has not said");
        steps(&mut agent, 3);
        assert_eq!((address_shown(&agent), calls(&old, "/ai_host_address")), (ProgramAddress::OnItsPage, 0));

        // Updated since, but it refuses: said, and tried again a minute later.
        *office.says.lock().unwrap() = json!({"state": "none"});
        *office.refuses.lock().unwrap() = Some("This account may not.".into());
        steps(&mut agent, 5);
        assert!(none_shown(&agent).0.contains("This account may not."));
        assert_eq!(calls(&old, "/ai_host_address"), 1);
        *office.refuses.lock().unwrap() = None;
        agent.sites[0].address_due = Instant::now();
        steps(&mut agent, 2);
        assert!(matches!(address_shown(&agent), ProgramAddress::Known(_)));

        // What is no password is not copied, nor kept.
        let odd = stand(|path, _| match path.ends_with("/ai_host_address") {
            true => (200, json!({"data": {"password": "jm-given1-\nrun this\n-SECRET1"}}).to_string()),
            false => (200, json!({"data": {"profile": {"key": "k", "model": OWN}, "program_address": {"state": "none"}}}).to_string()),
        });
        let (mut agent, ids) = agent_for("address-odd", &[&odd], &ollama);
        steps(&mut agent, 10);
        assert_eq!((none_shown(&agent).0.contains("no password"), calls(&odd, "/ai_host_address")), (true, 1), "nor asked for at every turn");
        assert!(asked_by_a_person(&mut agent, &ids[0]).unwrap_err().contains("no password"));
        assert_eq!(agent.store.address(&ids[0]), None);
    }

    /// Two copies of the app with one sign-in, as on a Mac that was copied to a new one.
    #[test]
    fn an_address_in_use_is_never_replaced_unasked() {
        let ollama = pretend_ollama(Duration::ZERO);
        let ([office], [site]) = offices();
        let (mut one, ids) = agent_for("address-one", &[&site], &ollama);
        let (mut two, theirs) = agent_for("address-two", &[&site], &ollama);
        let turns = |one: &mut Agent, two: &mut Agent| {
            for _ in 0..8 {
                for agent in [&mut *one, &mut *two] {
                    agent.sites[0].address_due = Instant::now();
                    steps(agent, 1);
                }
            }
        };
        steps(&mut one, 3);
        turns(&mut one, &mut two);
        assert!(matches!(address_shown(&one), ProgramAddress::Known(g) if g.whole == whole(&site, 1)), "the first keeps its own");
        let (why, live) = none_shown(&two);
        assert!(why.contains("not kept here") && live, "{why}");
        assert_eq!(calls(&site, "/ai_host_address"), 1);
        // A person at the other wants one all the same: the first says so and leaves it at that.
        assert_eq!(asked_by_a_person(&mut two, &theirs[0]), Ok(whole(&site, 2)));
        turns(&mut one, &mut two);
        assert!(none_shown(&one).1 && one.store.address(&ids[0]).is_none());
        assert_eq!(calls(&site, "/ai_host_address"), 2);

        // The one that was lost on the way here is nobody's: another in its place.
        *office.says.lock().unwrap() = json!({"state": "none"});
        *office.loses.lock().unwrap() = true;
        steps(&mut one, 3);
        assert_eq!((calls(&site, "/ai_host_address"), none_shown(&one).1), (3, false));
        *office.loses.lock().unwrap() = false;
        // Refused between: it is still the lost one.
        *office.refuses.lock().unwrap() = Some("Not now.".into());
        one.sites[0].address_due = Instant::now();
        steps(&mut one, 2);
        *office.refuses.lock().unwrap() = None;
        one.sites[0].address_due = Instant::now();
        steps(&mut one, 2);
        assert!(matches!(address_shown(&one), ProgramAddress::Known(g) if g.whole == whole(&site, 4)));
    }

    #[test]
    fn a_list_of_addresses_that_cannot_be_read_ends_none() {
        let ollama = pretend_ollama(Duration::ZERO);
        let ([a, b], [at_a, at_b]) = offices();
        let (mut agent, ids) = agent_for("address-unread", &[&at_a, &at_b], &ollama);
        steps(&mut agent, 6);
        let given = |site: &Stand| calls(site, "/ai_host_address");
        assert_eq!((given(&at_a), given(&at_b)), (1, 1));

        // A folder in its place: there, and no reading it.
        let (file, aside) = (agent.store.dir().join("site_addresses.json"), agent.store.dir().join("aside"));
        std::fs::rename(&file, &aside).unwrap();
        std::fs::create_dir(&file).unwrap();
        agent.load_sites();
        steps(&mut agent, 6);
        assert!(none_shown(&agent).1);
        assert!(asked_by_a_person(&mut agent, &ids[0]).unwrap_err().contains("cannot be read"));
        assert!(agent.store.set_address(&ids[0], Some("jm-x-Y")).is_err(), "nor is it written over");

        std::fs::remove_dir(&file).unwrap();
        std::fs::rename(&aside, &file).unwrap();
        steps(&mut agent, 6);
        assert!(agent.site_statuses().iter().all(|s| matches!(s.address, ProgramAddress::Known(_))), "both are back");
        assert_eq!((given(&at_a), given(&at_b), *a.given.lock().unwrap(), *b.given.lock().unwrap()), (1, 1, 1, 1));
    }

    #[test]
    fn an_address_that_could_not_be_kept_is_not_asked_for() {
        let ollama = pretend_ollama(Duration::ZERO);
        let ([office], [site]) = offices();
        let (mut agent, ids) = agent_for("address-full", &[&site], &ollama);
        steps(&mut agent, 3);
        // As on a full disk.
        let blocked = agent.store.dir().join("site_addresses.json.tmp");
        std::fs::create_dir(&blocked).unwrap();
        assert!(asked_by_a_person(&mut agent, &ids[0]).unwrap_err().contains("could not be saved"));
        steps(&mut agent, 3);
        assert!(matches!(address_shown(&agent), ProgramAddress::Known(g) if g.whole == whole(&site, 1)), "the one in use stays");

        // Nor over and over where there is none yet.
        std::fs::remove_file(agent.store.dir().join("site_addresses.json")).unwrap();
        agent.sites[0].address = None;
        *office.says.lock().unwrap() = json!({"state": "none"});
        for _ in 0..5 {
            agent.sites[0].address_due = Instant::now();
            steps(&mut agent, 1);
        }
        assert!(none_shown(&agent).0.contains("could not be saved"));
        assert_eq!(calls(&site, "/ai_host_address"), 1);
        std::fs::remove_dir(&blocked).unwrap();
        agent.sites[0].address_due = Instant::now();
        steps(&mut agent, 2);
        assert!(matches!(address_shown(&agent), ProgramAddress::Known(g) if g.whole == whole(&site, 2)));
    }

    #[test]
    fn a_site_searches_before_the_key_and_each_is_shown() {
        let ollama = pretend_ollama(Duration::ZERO);
        let (old, off, on) = (site_that_searches(Value::Null), site_that_searches(json!(false)), site_that_searches(json!(true)));
        let shown = |agent: &Agent| agent.status.lock().unwrap().search.clone().unwrap();
        let at = |s: &Stand| Some(s.base.clone());
        let kinds = |agent: &Agent| agent.searchers().iter().map(|s| if matches!(s, Searcher::Site(_)) { "site" } else { "key" }).collect::<Vec<_>>();
        let key = "BSA-the-key";

        let (mut agent, _) = agent_for("search-none", &[], &ollama);
        steps(&mut agent, 2);
        assert_eq!((shown(&agent), kinds(&agent)), (Searching::default(), vec![]));

        let (mut agent, _) = agent_for("search-old", &[&old], &ollama);
        steps(&mut agent, 2);
        assert_eq!((shown(&agent), kinds(&agent)), (Searching { too_old: at(&old), ..Searching::default() }, vec![]));

        let (mut agent, _) = agent_for("search-off", &[&old, &off], &ollama);
        agent.store.set_search_key(Some(key)).unwrap();
        agent.load_sites();
        steps(&mut agent, 2);
        assert_eq!((shown(&agent), kinds(&agent)), (Searching { key: true, could: at(&off), ..Searching::default() }, vec!["key"]));

        let (mut agent, _) = agent_for("search-on", &[&off, &on], &ollama);
        agent.store.set_search_key(Some(key)).unwrap();
        agent.load_sites();
        steps(&mut agent, 2);
        assert_eq!((shown(&agent), kinds(&agent)), (Searching { site: at(&on), key: true, ..Searching::default() }, vec!["site", "key"]));
        // It cannot be reached: the key, at once.
        agent.sites[1].standing = Standing::Unreachable("x".into());
        assert_eq!(kinds(&agent), ["key"]);
        assert_eq!(agent.searching().unwrap().away, at(&on));
        // Leaving a site keeps the key; removing the app does not.
        let id = agent.sites[1].saved.id.clone();
        agent.leave_site(&id);
        assert_eq!(agent.store.secrets().unwrap().1.as_deref(), Some(key));
        agent.leave_all();
        assert_eq!((agent.store.secrets().unwrap().1, kinds(&agent)), (None, vec![]));
    }

    #[test]
    fn a_key_is_kept_once_it_has_worked() {
        let ollama = pretend_ollama(Duration::ZERO);
        let brave = stand(|_, body| match body["q"].as_str() {
            Some(_) => (200, r#"{"grounding":{"generic":[]}}"#.into()),
            None => (400, "{}".into()),
        });
        let refuses = stand(|_, _| (422, r#"{"error":{"code":"SUBSCRIPTION_TOKEN_INVALID"}}"#.into()));
        let (mut agent, _) = agent_for("search-key", &[], &ollama);
        agent.brave = refuses.base.clone();
        agent.command(Command::SearchKey("WRONG-KEY".into()));
        assert_eq!((agent.store.secrets().unwrap().1, agent.searchers().len()), (None, 0));
        assert_eq!(agent.notice.as_deref(), Some("The Brave key was not kept. Brave does not know this key."));

        agent.brave = brave.base.clone();
        agent.command(Command::SearchKey(" RIGHT-KEY\n".into()));
        assert_eq!((agent.notice.clone(), agent.store.secrets().unwrap().1.as_deref()), (None, Some("RIGHT-KEY")));
        steps(&mut agent, 1);
        assert!(!format!("{:?}", agent.status.lock().unwrap()).contains("RIGHT-KEY"), "never shown");
        // The next start has it.
        agent.search_key = None;
        agent.load_sites();
        assert_eq!(agent.searchers().len(), 1);
        agent.command(Command::SearchKeyRemove);
        assert_eq!((agent.store.secrets().unwrap().1, agent.searchers().len()), (None, 0));
    }

    /// A request through a site is searched for by that site or by nobody.
    #[test]
    fn a_request_through_a_site_never_uses_the_key_or_another_site() {
        for (word, searches) in [(json!(true), 1), (json!(false), 0)] {
            let calls_a_tool = r#"{"id":"r","status":"completed","output":[{"type":"function_call","call_id":"c","name":"web_search","arguments":"{\"query\":\"x\"}"}]}"#;
            let answers = r#"{"id":"r","status":"completed","output":[{"type":"message","role":"assistant","content":[]}]}"#;
            let ollama = stand(move |path, body| match path {
                "/v1/responses" => (200, if body["input"].to_string().contains("function_call_output") || body.get("tools").is_none() { answers } else { calls_a_tool }.into()),
                "/api/version" => (200, r#"{"version":"0.0.0"}"#.into()),
                "/api/tags" => (200, format!(r#"{{"models":[{{"name":"{OWN}:latest"}}]}}"#)),
                "/api/show" => (200, r#"{"capabilities":["tools"],"model_info":{"x.context_length":4096}}"#.into()),
                _ => (200, "{}".into()),
            });
            let handed = AtomicBool::new(false);
            let through = stand(move |path, body| {
                let job = path.ends_with("/ai_host_poll") && body["want_job"] == true && !handed.swap(true, Ordering::SeqCst);
                let asked = r#"{"input":"x","tools":[{"type":"web_search"}]}"#;
                let job = if job { json!({"id": 1, "model": OWN, "path": "/v1/responses", "body": asked}) } else { Value::Null };
                (200, json!({"data": {"status": "running", "web_search": word, "pages": [], "profile": {"key": "k", "model": OWN}, "job": job}}).to_string())
            });
            let other = site_that_searches(json!(true));
            let brave = stand(|_, _| (200, "{}".into()));
            let (mut agent, _) = agent_for("search-through", &[&other, &through], &ollama);
            agent.brave = brave.base.clone();
            agent.store.set_search_key(Some("KEY")).unwrap();
            agent.load_sites();
            for _ in 0..20 {
                steps(&mut agent, 1);
                if calls(&through, "/ai_host_finish") > 0 {
                    break;
                }
            }
            assert_eq!(calls(&through, "/ai_host_finish"), 1);
            assert_eq!(calls(&through, "/ai_host_search"), searches);
            assert_eq!((calls(&other, "/ai_host_search"), brave.seen.lock().unwrap().len()), (0, 0));
        }
    }
}
