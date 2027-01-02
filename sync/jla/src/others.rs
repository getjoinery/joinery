//! The address: programs use this computer's AI without a site between
//! (specs/local_ai_app_on_its_own.md, specs/local_ai_app_other_computers.md).
//!
//! A person copies one address into a program, and that is all it needs. It is
//! for the programs of this computer, or of the network it is on as well
//! (`network`). What is kept is two files in the app's folder: `KEY_FILE`, with
//! the key they must send, and `KEPT_FILE`, with who is let in. Switching it
//! off empties the first, so on again is a new key. The key is not in the
//! credential store: it only gives less than every program of this user already
//! has, the app's Ollama on the loopback address.
//!
//! **Who gets in.** The app listens on `PORT`, IPv4 and IPv6, at every address or
//! at the loopback one alone. A connection from anywhere but this computer, a private network or
//! Tailscale (`nearby`) is closed unanswered. Then the key is asked for,
//! before anything else of the request is read. There is no encryption of its
//! own: Tailscale has it, a home network relies on its Wi-Fi's.
//!
//! **What they can ask.** The list of models and the three common ways to ask
//! one (`PATHS`), which Ollama and Splash both speak. The request goes to them
//! as it was written, with none of its headers, and the answer comes back
//! piece by piece. Only tools that the maker of a program runs on its own
//! servers are left out (`without_hosted_tools`): nobody here can. In the place
//! of a web search the model gets one of ours, when something here can search
//! (`search`). Nothing of either is written to disk or to a log. Ollama
//! and Splash themselves stay on the loopback address.
//!
//! **One address for any program.** Some have no box for a key, some want one
//! whatever it is, some ask for a model by its maker's name. So the key also
//! stands in the address, `/KEY/v1`, and with it there nothing else is looked at.
//! `/v1` may be missing or be there twice, as some add it themselves. A model
//! this computer does not have is answered by the one it is set to. A program
//! that did not name that one does not know how much it holds, and is told when
//! little room is left (`Filling`). Codex shows the address with every refusal
//! but a 400, and people pass on what they are shown, so a key in the address is
//! refused with nothing else. A program made of web pages may read the answers
//! when it has that address (`opening`).
//!
//! **The number in it.** It is this computer's number on the network, not its name:
//! Windows does not find a Mac by name every time. A router may hand out another
//! one, so the number last copied is kept and compared (`Address::changed`).
//!
//! **Through a site.** What a program asks a paired site from anywhere comes as
//! that site's job (`relay::run_program_job`). It is a `Question` like one asked
//! here, and answered by the same code; only the way back differs (`Asker`).
//!
//! **Taking turns.** A request is a `Command` to the agent, which does it on
//! its own thread like a site's job: the sites hear that this computer is busy
//! meanwhile, and are asked for work before the next one. So a request from
//! here waits for a site's job, a site's job waits for one of these, and never
//! are two models wanted at once.

use crate::agent::{Command, Status};
use crate::direct::Reply;
use crate::search::{self, Offered, Search};
use crate::splash::{Runners, Turn};
use jd_platform::control::new_token;
use serde::{Deserialize, Serialize};
use serde_json::value::RawValue;
use serde_json::{json, Value};
use std::collections::BTreeMap;
use std::io::{Error, ErrorKind, Read, Write};
use std::net::{IpAddr, Ipv4Addr, Ipv6Addr, Shutdown, SocketAddr, TcpListener, TcpStream, UdpSocket};
use std::path::{Path, PathBuf};
use std::sync::atomic::{AtomicBool, AtomicUsize, Ordering};
use std::sync::mpsc::{self, RecvTimeoutError, Sender};
use std::sync::{Arc, Mutex};
use std::thread::JoinHandle;
use std::time::{Duration, Instant};

pub const PORT: u16 = 11441;
pub const KEY_FILE: &str = "other_computers.key";
const KEPT_FILE: &str = "other_computers.json";
/// What can be asked of a model, and in whose way: OpenAI's two, Anthropic's.
pub const PATHS: [&str; 3] = ["/v1/chat/completions", "/v1/responses", "/v1/messages"];
/// The largest request: a full window of text is under 1 MB, pictures are more.
const MAX_BODY: usize = 64 * 1024 * 1024;
const MAX_HEAD: usize = 64 * 1024;
/// The most requests let in at once, the waiting ones included.
const MAX_AT_ONCE: usize = 16;
/// The most connections that have not shown the key yet, and how many of them
/// one address may have: a neighbour without the key cannot take every place.
/// Everybody is a stranger until the key is read, so one address gets more than
/// there are places: a program that asks many at once is told it is too many.
const MAX_STRANGERS: usize = 4 * MAX_STRANGERS_EACH;
const MAX_STRANGERS_EACH: usize = 2 * MAX_AT_ONCE;
/// How long a connection may take to say what it wants and show the key.
const HEAD_LIMIT: Duration = Duration::from_secs(10);
/// How long one read or write may stand still after that.
const SOCKET_LIMIT: Duration = Duration::from_secs(30);
/// The longest a model may say nothing: twice what a site allows it, as the
/// longest prompt Muse can take needs almost six minutes on an M1 Max.
const SILENT_LIMIT: Duration = Duration::from_secs(600);
/// The longest one answer may take, start to end. Ollama lets a model that
/// does not come to an end go on for ten windows, which is hours.
const WHOLE_LIMIT: Duration = Duration::from_secs(3600);
/// More than any line of a stream that names an error.
const MAX_LINE: usize = 64 * 1024;
/// The tokens said to be used when little room is left: more than any model holds.
const FULL: u64 = 2_000_000;
const LOOK_EVERY: Duration = Duration::from_millis(100);
const RETRY_PORT_AFTER: Duration = Duration::from_secs(1);
/// How often it is looked whether its own addresses still lead here (`strays`).
const LOOK_STRAY_EVERY: Duration = Duration::from_secs(60);
/// How long a connection of this computer to itself may take.
const OWN_LIMIT: Duration = Duration::from_millis(500);

/// The switch, and the listening it turns on and off. One for the app.
pub struct Others {
    dir: PathBuf,
    port: u16,
    status: Arc<Mutex<Status>>,
    commands: Sender<Command>,
    open: Mutex<Option<Open>>,
    /// Held while it is switched: a question on its own thread may be answered
    /// the moment something is clicked in the window.
    switching: Mutex<()>,
    /// Why nobody can get in although it is on.
    trouble: Arc<Mutex<Option<String>>>,
    /// The addresses of this computer where another program answers (`strays`).
    theirs: Arc<Mutex<Vec<IpAddr>>>,
    at_once: Arc<AtomicUsize>,
    strangers: Arc<Mutex<Vec<IpAddr>>>,
}

struct Open {
    key: String,
    network: bool,
    closed: Arc<AtomicBool>,
    /// Ends with what it listened by.
    listening: JoinHandle<Vec<TcpListener>>,
}

/// What each connection needs of the switch.
#[derive(Clone)]
struct Door {
    key: String,
    closed: Arc<AtomicBool>,
    status: Arc<Mutex<Status>>,
    commands: Sender<Command>,
    at_once: Arc<AtomicUsize>,
}

/// One of the `MAX_AT_ONCE`, given back when dropped.
struct Place(Arc<AtomicUsize>);

impl Place {
    fn take(count: &Arc<AtomicUsize>) -> Option<Place> {
        let place = Place(count.clone());
        (count.fetch_add(1, Ordering::SeqCst) < MAX_AT_ONCE).then_some(place)
    }
}

impl Drop for Place {
    fn drop(&mut self) {
        self.0.fetch_sub(1, Ordering::SeqCst);
    }
}

/// One of the `MAX_STRANGERS`, given back when dropped.
struct Stranger(Arc<Mutex<Vec<IpAddr>>>, IpAddr);

impl Stranger {
    fn enter(all: &Arc<Mutex<Vec<IpAddr>>>, from: IpAddr) -> Option<Stranger> {
        let from = from.to_canonical();
        let mut there = all.lock().unwrap();
        if there.len() >= MAX_STRANGERS || there.iter().filter(|a| **a == from).count() >= MAX_STRANGERS_EACH {
            return None;
        }
        there.push(from);
        Some(Stranger(all.clone(), from))
    }
}

impl Drop for Stranger {
    fn drop(&mut self) {
        let mut there = self.0.lock().unwrap();
        if let Some(i) = there.iter().position(|a| *a == self.1) {
            there.swap_remove(i);
        }
    }
}

/// What a connection counts as: a stranger until it has shown the key.
enum Stands {
    Outside { _stranger: Stranger },
    Inside { _place: Place },
}

/// What a program asked, as it wrote it.
pub(crate) struct Question {
    path: &'static str,
    model: String,
    body: String,
    /// It asked for the answer as a stream, not in one piece at the end.
    streamed: bool,
    /// The model's window, when the program that asks does not know it.
    untold: Option<u64>,
    /// The web search it offered, which was left out of the body.
    offered: Option<Offered>,
}

/// Who waits for the answer to a `Question`.
pub(crate) trait Asker {
    /// Nobody waits any more. Asked every `LOOK_EVERY`.
    fn over(&mut self) -> bool;
    /// The answer begins, with this status and content type.
    fn head(&mut self, code: u16, kind: &str) -> std::io::Result<()>;
    /// Some of it; never empty.
    fn piece(&mut self, data: &[u8]) -> std::io::Result<()>;
    /// It came to its end; not `whole` when it broke off.
    fn end(self, whole: bool);
    /// Said in place of an answer.
    fn refuse(self, code: u16, why: &str);
}

/// A request that was let in, for the agent to answer.
pub struct Asked {
    stream: TcpStream,
    question: Question,
    /// The key came in the address.
    in_address: bool,
    closed: Arc<AtomicBool>,
    _stands: Stands,
}

/// What stands for a key or a password in an address that is shown.
pub const HIDDEN: &str = "••••••••";

/// Where a program finds this AI.
#[derive(Clone, Debug, PartialEq)]
pub struct Address {
    /// What the program is given. The key is in it.
    pub whole: String,
    /// The same to look at, with `HIDDEN` for the key.
    pub shown: String,
    /// Number and port, as they stand in it.
    pub place: String,
    /// It is for other computers too, not for this one alone.
    pub network: bool,
    /// But this computer is on no network now.
    pub offline: bool,
    /// The address last copied had a number this computer no longer has.
    pub changed: bool,
    /// Number and port on Tailscale, when those are others.
    pub tailscale: Option<String>,
    /// Only programs on this computer can use this address.
    pub alone: bool,
    /// Numbers and port of this computer where another program answers.
    pub theirs: Vec<String>,
}

/// What is kept beside the key. An app before 0.2.9 kept nothing: it let the
/// network in or nobody.
#[derive(Clone, Debug, Serialize, Deserialize)]
struct Kept {
    network: bool,
    /// The number in the address last copied.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    copied: Option<IpAddr>,
}

impl Kept {
    /// A file that cannot be understood lets in no more than this computer.
    fn read(dir: &Path) -> Kept {
        let Ok(text) = std::fs::read_to_string(dir.join(KEPT_FILE)) else { return Kept { network: true, copied: None } };
        serde_json::from_str(&text).unwrap_or(Kept { network: false, copied: None })
    }

    fn write(&self, dir: &Path) -> Result<(), String> {
        std::fs::write(dir.join(KEPT_FILE), json!(self).to_string()).map_err(|e| format!("The setting could not be saved ({e})."))
    }
}

/// Has nobody said yet whether programs are let in? Whoever only ever paired
/// this computer with a site did not install the app for programs: that is a
/// no, and kept, or the start after its last site is gone would let them in.
pub fn undecided(dir: &Path) -> bool {
    if dir.join(KEY_FILE).exists() {
        return false;
    }
    let saved = std::fs::read_to_string(dir.join("config.json")).unwrap_or_default();
    let saved: Value = serde_json::from_str(&saved).unwrap_or_default();
    // An app before 0.2.2 kept one site, in "site".
    let paired = saved["site"].is_string() || saved["sites"].as_array().is_some_and(|s| !s.is_empty());
    if paired {
        let _ = save_off(dir);
    }
    !paired
}

/// The key in the app's folder, when programs are let in.
pub fn saved_key(dir: &Path) -> Option<String> {
    std::fs::read_to_string(dir.join(KEY_FILE)).ok().map(|k| k.trim().to_string()).filter(|k| !k.is_empty())
}

fn save_key(dir: &Path, key: &str) -> std::io::Result<()> {
    crate::store::write_private(&dir.join(KEY_FILE), key)
}

fn save_new_key(dir: &Path) -> Result<String, String> {
    let key = new_token();
    save_key(dir, &key).map_err(|e| format!("The key could not be saved ({e})."))?;
    Ok(key)
}

/// Let the network in from the next start on, and say at which address.
pub fn save_on(dir: &Path) -> Result<String, String> {
    let key = saved_key(dir).map_or_else(|| save_new_key(dir), Ok)?;
    Kept { network: true, ..Kept::read(dir) }.write(dir)?;
    address(&Numbers::now(), PORT, &key, true, None, &[]).map(|a| a.whole)
}

/// The file stays, empty: without it the next start would be a first one.
pub fn save_off(dir: &Path) -> Result<(), String> {
    save_key(dir, "").map_err(|e| format!("The key could not be deleted ({e})."))
}

impl Others {
    /// As it was left: listening when the key is there.
    pub fn new(dir: &Path, port: u16, status: Arc<Mutex<Status>>, commands: Sender<Command>) -> Others {
        let others = Others {
            dir: dir.to_path_buf(),
            port,
            status,
            commands,
            open: Mutex::new(None),
            switching: Mutex::new(()),
            trouble: Arc::default(),
            theirs: Arc::default(),
            at_once: Arc::default(),
            strangers: Arc::default(),
        };
        if let Some(key) = saved_key(dir) {
            others.listen(key, Kept::read(dir).network, Vec::new());
        }
        others
    }

    pub fn is_on(&self) -> bool {
        self.open.lock().unwrap().is_some()
    }

    /// Let in the programs of this computer, or of the `network` as well. The
    /// key stays the one there is.
    pub fn switch_on(&self, network: bool) -> Result<(), String> {
        let _one = self.switching.lock().unwrap();
        if self.open.lock().unwrap().as_ref().is_some_and(|o| o.network == network) {
            return Ok(());
        }
        // Who is let in before the key: a key alone lets the network in.
        Kept { network, ..Kept::read(&self.dir) }.write(&self.dir)?;
        let key = saved_key(&self.dir).map_or_else(|| save_new_key(&self.dir), Ok)?;
        self.shut();
        self.listen(key, network, Vec::new());
        Ok(())
    }

    /// Another key: the address there was lets nobody in any more. The port is
    /// never given up, so nothing can come between.
    pub fn new_address(&self) -> Result<(), String> {
        let _one = self.switching.lock().unwrap();
        let key = save_new_key(&self.dir)?;
        let listeners = self.end();
        self.listen(key, Kept::read(&self.dir).network, listeners);
        Ok(())
    }

    /// Nobody is let in any more, and what is being answered stops. The key goes.
    pub fn switch_off(&self) -> Result<(), String> {
        let _one = self.switching.lock().unwrap();
        self.shut();
        save_off(&self.dir)
    }

    /// Stop listening and answering. The key stays, so the next start listens.
    pub fn close(&self) {
        let _one = self.switching.lock().unwrap();
        self.shut();
    }

    fn shut(&self) {
        drop(self.end());
        *self.trouble.lock().unwrap() = None;
        self.theirs.lock().unwrap().clear();
    }

    fn end(&self) -> Vec<TcpListener> {
        let Some(open) = self.open.lock().unwrap().take() else { return Vec::new() };
        open.closed.store(true, Ordering::SeqCst);
        open.listening.join().unwrap_or_default()
    }

    /// The address, or why no program can use this AI; None while it is off.
    pub fn address(&self) -> Option<Result<Address, String>> {
        let (key, network) = self.open.lock().unwrap().as_ref().map(|o| (o.key.clone(), o.network))?;
        if let Some(why) = &*self.trouble.lock().unwrap() {
            return Some(Err(why.clone()));
        }
        let theirs = self.theirs.lock().unwrap().clone();
        Some(address(&Numbers::now(), self.port, &key, network, Kept::read(&self.dir).copied, &theirs))
    }

    /// The address was copied: a change of its number is told from now on.
    pub fn copied(&self, address: &Address) {
        let number = address.place.parse::<SocketAddr>().ok().map(|a| a.ip());
        let _ = Kept { copied: number, ..Kept::read(&self.dir) }.write(&self.dir);
    }

    /// A line for app.log; None while it is off.
    pub fn line(&self) -> Option<String> {
        let a = match self.address()? {
            Err(why) => return Some(format!("No program can use this AI: {why}")),
            Ok(a) => a,
        };
        let who = match a.alone {
            true => "Programs on this computer can use this AI".into(),
            false => format!("Programs on this network can use this AI at {}", a.place),
        };
        Some(match a.theirs.is_empty() {
            true => who,
            false => format!("{who}, but not at {}: another program here answers there", a.theirs.join(" and ")),
        })
    }

    /// `listeners` are those there are; without any it opens the port.
    fn listen(&self, key: String, network: bool, mut listeners: Vec<TcpListener>) {
        let closed = Arc::new(AtomicBool::new(false));
        let door = Door { key: key.clone(), closed: closed.clone(), status: self.status.clone(), commands: self.commands.clone(), at_once: self.at_once.clone() };
        let (port, trouble, theirs, strangers) = (self.port, self.trouble.clone(), self.theirs.clone(), self.strangers.clone());
        let listening = std::thread::spawn(move || {
            let arrived = |stream: TcpStream, peer: SocketAddr| {
                // Closed unanswered: from the Internet, or one too many.
                if !stream.local_addr().is_ok_and(|own| nearby(peer.ip(), own.ip())) {
                    return;
                }
                let Some(stranger) = Stranger::enter(&strangers, peer.ip()) else { return };
                let door = door.clone();
                std::thread::spawn(move || door.answer(stream, stranger));
            };
            let mut next_try = Instant::now();
            let mut next_look = Instant::now();
            while !door.closed.load(Ordering::SeqCst) {
                if listeners.is_empty() && Instant::now() >= next_try {
                    next_try = Instant::now() + RETRY_PORT_AFTER;
                    next_look = Instant::now();
                    let bound = bind(port, network);
                    *trouble.lock().unwrap() = bound.as_ref().err().map(|e| match taken(e) {
                        true => format!("another program here has its port, {port}"),
                        false => format!("port {port} could not be opened ({e})"),
                    });
                    listeners = bound.unwrap_or_default();
                }
                // For this computer alone it has the very addresses, so nobody else can.
                if network && !listeners.is_empty() && Instant::now() >= next_look {
                    let found = strays(&listeners, &own_addresses(port), &arrived);
                    *theirs.lock().unwrap() = found;
                    next_look = Instant::now() + LOOK_STRAY_EVERY;
                }
                take_all(&listeners, &arrived);
                std::thread::sleep(LOOK_EVERY / 2);
            }
            listeners
        });
        *self.open.lock().unwrap() = Some(Open { key, network, closed, listening });
    }
}

/// Hand on the connections that wait. Not without an end: the switch waits.
fn take_all(listeners: &[TcpListener], mut arrived: impl FnMut(TcpStream, SocketAddr)) {
    for listener in listeners {
        for _ in 0..MAX_STRANGERS {
            let Ok((stream, peer)) = listener.accept() else { break };
            arrived(stream, peer);
        }
    }
}

/// Where programs look for this computer: here, and at the numbers the address may have.
fn own_addresses(port: u16) -> Vec<SocketAddr> {
    let numbers = Numbers::now();
    let here = [IpAddr::V4(Ipv4Addr::LOCALHOST), Ipv6Addr::LOCALHOST.into()];
    here.into_iter().chain(numbers.network).chain(numbers.tailscale).map(|a| SocketAddr::new(a, port)).collect()
}

/// Those of `addresses` where another program answers. A Mac and Windows open
/// the port at every address beside a program that has it at one of them, and
/// say nothing: whoever uses that one reaches the other program and shows it
/// the key. Closing the port would not stop that, so it is said, and that
/// address is not handed out (`address`). To find them the app connects to each
/// of its own: a connection that is made and does not arrive here went there.
/// One that is not made tells nothing, and neither does one while another
/// arrives from this computer: software that carries its connections on makes
/// them anew, from another port. Everybody else who comes meanwhile is handed on.
fn strays(listeners: &[TcpListener], addresses: &[SocketAddr], mut arrived: impl FnMut(TcpStream, SocketAddr)) -> Vec<IpAddr> {
    let own = |ip: IpAddr| addresses.iter().any(|a| a.ip() == ip.to_canonical());
    let mut leads_away = |at: &SocketAddr| {
        // Held to the end, or it would be gone before it is taken.
        let Ok((from, _held)) = TcpStream::connect_timeout(at, OWN_LIMIT).and_then(|s| Ok((s.local_addr()?, s))) else { return false };
        let start = Instant::now();
        let (mut here, mut carried_on) = (false, false);
        loop {
            take_all(listeners, |stream, peer| {
                if (peer.ip().to_canonical(), peer.port()) == (from.ip().to_canonical(), from.port()) {
                    here = true;
                } else {
                    carried_on |= own(peer.ip());
                    arrived(stream, peer);
                }
            });
            if here || start.elapsed() >= OWN_LIMIT {
                return !here && !carried_on;
            }
            std::thread::sleep(Duration::from_millis(5));
        }
    };
    addresses.iter().filter(|at| leads_away(at)).map(|at| at.ip()).collect()
}

/// Listen for the programs of this computer, or for the network's too.
fn bind(port: u16, network: bool) -> std::io::Result<Vec<TcpListener>> {
    let listeners = if network {
        bind_all(port)?
    } else {
        // A computer without IPv6 has the first alone.
        let four = TcpListener::bind((Ipv4Addr::LOCALHOST, port))?;
        std::iter::once(four).chain(TcpListener::bind((Ipv6Addr::LOCALHOST, port)).ok()).collect()
    };
    for l in &listeners {
        l.set_nonblocking(true)?;
    }
    Ok(listeners)
}

/// Listen at every address, IPv4 and IPv6. IPv4 first, and kept: a Mac opens
/// the IPv6 one, which takes IPv4 as well, even while another program has the
/// port for IPv4, and that program would be sent the key. Linux refuses the
/// second for that, so there the IPv6 one is first. Nothing is opened just to
/// look: a program the app starts at that moment would hold it open.
fn bind_all(port: u16) -> std::io::Result<Vec<TcpListener>> {
    let four = || TcpListener::bind((Ipv4Addr::UNSPECIFIED, port));
    let six = || TcpListener::bind((Ipv6Addr::UNSPECIFIED, port));
    if cfg!(target_os = "linux") {
        return match six() {
            Ok(six) => Ok(std::iter::once(six).chain(four().ok()).collect()),
            Err(e) if taken(&e) => Err(e),
            Err(_) => Ok(vec![four()?]),
        };
    }
    let four = four()?;
    // Any other failure of the IPv6 one is a computer without IPv6.
    match six() {
        Ok(six) => Ok(vec![four, six]),
        Err(e) if taken(&e) => Err(e),
        Err(_) => Ok(vec![four]),
    }
}

/// Has another program the port? Windows says 'denied' of one a program has for
/// itself alone.
fn taken(e: &Error) -> bool {
    matches!(e.kind(), ErrorKind::AddrInUse | ErrorKind::PermissionDenied)
}

/// Is `peer` this computer, or on a network that is not the Internet: a
/// private one, Tailscale's, or for IPv6, whose addresses at home are public
/// ones, the same network as the address it reached (`own`)? Two homes behind
/// one Teredo server share those 64 bits (2001:0::/32), so not there.
fn nearby(peer: IpAddr, own: IpAddr) -> bool {
    match (peer.to_canonical(), own.to_canonical()) {
        (IpAddr::V4(p), _) => {
            let [a, b, ..] = p.octets();
            p.is_loopback() || p.is_private() || p.is_link_local() || (a == 100 && (64..128).contains(&b))
        }
        (IpAddr::V6(p), own) => {
            p.is_loopback()
                || p.is_unique_local()
                || p.is_unicast_link_local()
                || (p.segments()[..2] != [0x2001, 0] && matches!(own, IpAddr::V6(o) if o.segments()[..4] == p.segments()[..4]))
        }
    }
}

/// The numbers another computer reaches this one by.
struct Numbers {
    network: Option<IpAddr>,
    tailscale: Option<IpAddr>,
}

impl Numbers {
    /// Asking which address a packet would leave from sends none.
    fn now() -> Numbers {
        let from = |bind: &str, to: &str| -> Option<IpAddr> {
            let s = UdpSocket::bind(bind).ok()?;
            s.connect(to).ok()?;
            Some(s.local_addr().ok()?.ip()).filter(|a| !a.is_unspecified() && !a.is_loopback())
        };
        Numbers {
            // An address nobody has.
            network: from("0.0.0.0:0", "192.0.2.1:53").or_else(|| from("[::]:0", "[2001:db8::1]:53")),
            // Tailscale's own service address.
            tailscale: from("0.0.0.0:0", "100.100.100.100:53").filter(|a| matches!(a, IpAddr::V4(v) if v.octets()[0] == 100)),
        }
    }
}

/// What a program is given, or why there is nothing to give: an address where
/// another program answers (`theirs`) is not.
fn address(numbers: &Numbers, port: u16, key: &str, network: bool, copied: Option<IpAddr>, theirs: &[IpAddr]) -> Result<Address, String> {
    let ours = |a: &IpAddr| !theirs.contains(a);
    let place = |a: IpAddr| SocketAddr::new(a, port).to_string();
    let number = numbers.network.or(numbers.tailscale).filter(|_| network);
    // On no network at all, its own programs still find it.
    let here = number.into_iter().chain([Ipv4Addr::LOCALHOST.into()]).find(ours);
    let here = here.ok_or_else(|| format!("another program here has its port, {port}"))?;
    Ok(Address {
        whole: format!("http://{}/{key}/v1", place(here)),
        shown: format!("http://{}/{HIDDEN}/v1", place(here)),
        place: place(here),
        network,
        offline: network && number.is_none(),
        // One copied for this computer alone goes on working on it.
        changed: number == Some(here) && copied.is_some_and(|c| !c.is_loopback() && Some(c) != numbers.network && Some(c) != numbers.tailscale),
        tailscale: numbers.tailscale.filter(ours).filter(|t| number.is_some_and(|n| n != *t)).map(place),
        alone: here.is_loopback(),
        theirs: theirs.iter().copied().map(place).collect(),
    })
}

/// The networks Windows' firewall lets through: those of `nearby`, so the port
/// does not even show on the Internet.
const NEAR: &str = "LocalSubnet,10.0.0.0/8,172.16.0.0/12,192.168.0.0/16,169.254.0.0/16,100.64.0.0/10,fc00::/7,fe80::/10";

/// What an administrator has to run, for `program` and this port. The blocking
/// rules Windows made for the app go first: they would win. NETSH stands for
/// Windows' own program with its whole path. The uninstaller removes the rule
/// by its name.
#[cfg_attr(not(windows), allow(dead_code))]
fn firewall_commands(program: &str) -> String {
    format!(
        "\"NETSH\" advfirewall firewall delete rule name=all dir=in program=\"{program}\" & \
         \"NETSH\" advfirewall firewall add rule name=\"Joinery Local AI\" dir=in action=allow profile=any protocol=TCP localport={PORT} remoteip={NEAR} program=\"{program}\""
    )
}

/// Have Windows' firewall let other computers through to this app, asking for
/// an administrator when that takes one. Without this Windows blocks the app
/// the moment it listens and asks about it once: missed, it stays blocked and
/// nothing here would know. What runs as administrator is Windows' own, by its
/// whole path: anybody's program can write to the app's folder.
#[cfg(windows)]
pub fn open_firewall() -> Result<(), String> {
    let refused = || "Windows did not give its permission, so other computers cannot use this AI. Programs on this PC can.".to_string();
    let script = "try { $s = [Environment]::SystemDirectory; $c = $env:JLA_RULE.Replace('NETSH', $s + '\\netsh.exe'); \
                  exit (Start-Process -FilePath ($s + '\\cmd.exe') -ArgumentList ('/d /s /c \"' + $c + '\"') -Verb RunAs -WindowStyle Hidden -Wait -PassThru).ExitCode } catch { exit 1 }";
    let me = std::env::current_exe().map_err(|_| refused())?;
    let done = crate::host::command("powershell.exe")
        .args(["-NoProfile", "-NonInteractive", "-ExecutionPolicy", "Bypass", "-Command", script])
        .env("JLA_RULE", firewall_commands(&me.display().to_string()))
        .stdin(std::process::Stdio::null())
        .stdout(std::process::Stdio::null())
        .stderr(std::process::Stdio::null())
        .status();
    if done.is_ok_and(|s| s.success()) {
        Ok(())
    } else {
        Err(refused())
    }
}

/// Only Windows closes itself to an app it has not asked about.
#[cfg(not(windows))]
pub fn open_firewall() -> Result<(), String> {
    Ok(())
}

/// Run `program` with `text` as its input: the systems' own clipboard
/// programs. The key never stands in a command line, where others can read it.
pub fn hand_to(program: &mut std::process::Command, text: &str) {
    let child = program.stdin(std::process::Stdio::piped()).stdout(std::process::Stdio::null()).stderr(std::process::Stdio::null()).spawn();
    if let Ok(mut child) = child {
        if let Some(mut input) = child.stdin.take() {
            let _ = input.write_all(text.as_bytes());
        }
        let _ = child.wait();
    }
}

/// A refusal, as OpenAI's API writes one.
#[derive(Debug)]
pub(crate) struct Refusal(pub u16, pub String);

struct Head {
    method: String,
    path: String,
    key: String,
    length: Option<usize>,
    expects: bool,
    /// What came after it already.
    rest: Vec<u8>,
}

impl Door {
    fn answer(self, mut stream: TcpStream, stranger: Stranger) {
        // On a Mac and on Windows it has this from the listener.
        let _ = stream.set_nonblocking(false);
        let _ = stream.set_nodelay(true);
        let _ = stream.set_write_timeout(Some(SOCKET_LIMIT));
        let mut stands = Stands::Outside { _stranger: stranger };
        let mut in_address = false;
        match self.read(&mut stream, &mut stands, &mut in_address) {
            Ok(Wanted::Models(names, window)) => {
                let one = |name: &String| {
                    let mut model = json!({"id": name, "object": "model", "created": 0, "owned_by": "joinery-local-ai"});
                    // A program that is not told guesses, and its long chats fail on a smaller one.
                    if let Some(tokens) = window {
                        model["context_length"] = tokens.into();
                    }
                    model
                };
                let list: Vec<Value> = names.iter().map(one).collect();
                say(&mut stream, 200, in_address, &json!({"object": "list", "data": list}));
            }
            Ok(Wanted::Answer(question)) => {
                let asked = Asked { stream, question, in_address, closed: self.closed, _stands: stands };
                // Only an app that is closing does not take it.
                let _ = self.commands.send(Command::Answer(asked));
            }
            Ok(Wanted::MayI) => {
                let _ = stream.write_all(PAGES_MAY.as_bytes());
            }
            Err(Refusal(code, why)) => refuse(&mut stream, code, in_address, &why),
        }
    }

    /// Read one request, as far as it is let in.
    fn read(&self, stream: &mut TcpStream, stands: &mut Stands, in_address: &mut bool) -> Result<Wanted, Refusal> {
        let head = read_head(stream)?;
        let mut path = head.path.split('?').next().unwrap_or_default();
        let mut key = head.key.as_str();
        // The key in the address goes no further, not into a refusal either.
        let split = path.get(1..).and_then(|p| p.find('/')).map(|at| path.split_at(at + 1)).filter(|(first, _)| same(&first[1..], &self.key));
        if let Some((first, rest)) = split {
            (key, path) = (&first[1..], rest);
            *in_address = true;
        }
        if !same(key, &self.key) || self.closed.load(Ordering::SeqCst) {
            return Err(Refusal(401, "The key is missing or wrong. Copy the address again from Joinery Local AI.".into()));
        }
        if head.method == "OPTIONS" && *in_address {
            return Ok(Wanted::MayI);
        }
        let place = Place::take(&self.at_once).ok_or_else(|| Refusal(429, format!("{MAX_AT_ONCE} requests are waiting here already. Try again later.")))?;
        *stands = Stands::Inside { _place: place };
        let (models, window) = {
            let s = self.status.lock().unwrap();
            (s.models.clone(), s.window)
        };
        let asked_for = after_version(path);
        if head.method == "GET" && asked_for == "/models" {
            return Ok(Wanted::Models(models, window));
        }
        let Some(path) = PATHS.into_iter().find(|p| head.method == "POST" && after_version(p) == asked_for) else {
            return Err(Refusal(404, format!("Nothing answers {} {path} here. There are GET /v1/models and POST {}.", head.method, PATHS.join(", "))));
        };
        let length = head.length.ok_or_else(|| Refusal(411, "The request does not say how long it is.".into()))?;
        if length > MAX_BODY {
            return Err(Refusal(413, format!("The request is larger than {} MB.", MAX_BODY / 1024 / 1024)));
        }
        if head.expects {
            let _ = stream.write_all(b"HTTP/1.1 100 Continue\r\n\r\n");
        }
        let _ = stream.set_read_timeout(Some(SOCKET_LIMIT));
        let mut body = head.rest;
        body.truncate(length);
        let missing = (length - body.len()) as u64;
        let read = Read::take(&mut *stream, missing).read_to_end(&mut body);
        if read.is_err() || body.len() < length {
            return Err(Refusal(400, "The request broke off.".into()));
        }
        let body = String::from_utf8(body).map_err(|_| Refusal(400, "The request is not text.".into()))?;
        Question::read(path, body, None, &models, window).map(Wanted::Answer)
    }
}

impl Question {
    /// `models` are those of this computer, its own first, and `window` what
    /// one takes in. `chosen` is the one a site picked; without it the request
    /// is for the model it names, or for this computer's own.
    pub(crate) fn read(path: &'static str, mut body: String, chosen: Option<&str>, models: &[String], window: Option<u64>) -> Result<Question, Refusal> {
        let Ok(Value::Object(asked)) = serde_json::from_str::<Value>(&body) else {
            return Err(Refusal(400, "The request is not a JSON object.".into()));
        };
        // Ollama reads names whatever their case and takes the last, so a
        // second one would choose another model than the one looked at here.
        if asked.keys().any(|k| k != "model" && k.eq_ignore_ascii_case("model")) {
            return Err(Refusal(400, "The request names its model twice, or not as \"model\".".into()));
        }
        let named = asked.get("model").and_then(Value::as_str).unwrap_or_default().to_string();
        let streamed = asked.get("stream") == Some(&Value::Bool(true));
        if models.is_empty() {
            return Err(Refusal(503, "The AI on this computer is not ready. Joinery Local AI says why.".into()));
        }
        // By the exact name: Splash is started for one, and Ollama would take
        // a name it does not have for a model to be found elsewhere.
        let model = match chosen {
            Some(site) if models.iter().any(|m| m == site) => site.to_string(),
            Some(site) => return Err(Refusal(503, format!("This computer does not have {site} any more."))),
            None if models.contains(&named) => named.clone(),
            None => models[0].clone(),
        };
        let mut untold = None;
        if model != named {
            body = with_model(&body, &model);
            untold = window;
        }
        let mut offered = None;
        if let Some((rest, search)) = without_hosted_tools(&body) {
            body = rest;
            // The third way to ask has no such search.
            offered = search.filter(|_| path != PATHS[0]);
        }
        if let Some(rest) = without_past_searches(path, &body) {
            body = rest;
        }
        Ok(Question { path, model, body, streamed, untold, offered })
    }
}

/// A path without the `/v1` in front: a program may add its own to the
/// address, or leave it out, or put a `/` between.
fn after_version(path: &str) -> &str {
    let mut rest = path;
    loop {
        rest = match rest.strip_prefix("/v1").filter(|r| r.starts_with('/')) {
            Some(r) => r,
            None if rest.starts_with("//") => &rest[1..],
            None => return rest,
        };
    }
}

enum Wanted {
    /// A page's engine asks whether the page may.
    MayI,
    /// Their names, and what each takes in at once.
    Models(Vec<String>, Option<u64>),
    Answer(Question),
}

/// The request line and the headers, read within `HEAD_LIMIT` as a whole: a
/// connection that dawdles holds one of the few places.
fn read_head(stream: &mut TcpStream) -> Result<Head, Refusal> {
    let started = Instant::now();
    let mut got = Vec::new();
    let end = loop {
        if let Some(at) = got.windows(4).position(|w| w == b"\r\n\r\n") {
            break at;
        }
        let left = HEAD_LIMIT.saturating_sub(started.elapsed());
        if got.len() > MAX_HEAD || left.is_zero() {
            return Err(Refusal(400, "The request's headers are too long or came too slowly.".into()));
        }
        let _ = stream.set_read_timeout(Some(left));
        let mut piece = [0u8; 8192];
        match stream.read(&mut piece) {
            Ok(n) if n > 0 => got.extend_from_slice(&piece[..n]),
            _ => return Err(Refusal(400, "The request broke off.".into())),
        }
    };
    let text = String::from_utf8_lossy(&got[..end]).into_owned();
    let mut lines = text.split("\r\n");
    let mut first = lines.next().unwrap_or_default().split(' ');
    let mut word = || first.next().unwrap_or_default().to_string();
    let mut head = Head { method: word(), path: word(), key: String::new(), length: None, expects: false, rest: got[end + 4..].to_vec() };
    for (name, value) in lines.filter_map(|l| l.split_once(':')) {
        let value = value.trim();
        match name.to_ascii_lowercase().as_str() {
            "authorization" => {
                if let Some((how, key)) = value.split_once(' ') {
                    if how.eq_ignore_ascii_case("bearer") {
                        head.key = key.trim().to_string();
                    }
                }
            }
            // Anthropic's way of sending it.
            "x-api-key" => head.key = value.to_string(),
            "content-length" => head.length = value.parse().ok(),
            "expect" => head.expects = value.eq_ignore_ascii_case("100-continue"),
            _ => {}
        }
    }
    Ok(head)
}

/// Compared by their digests, so the time it takes tells nothing of the key.
fn same(a: &str, b: &str) -> bool {
    let digest = |s: &str| ring::digest::digest(&ring::digest::SHA256, s.as_bytes());
    digest(a).as_ref() == digest(b).as_ref()
}

fn reason(code: u16) -> &'static str {
    match code {
        200 => "OK",
        400 => "Bad Request",
        401 => "Unauthorized",
        404 => "Not Found",
        411 => "Length Required",
        413 => "Payload Too Large",
        429 => "Too Many Requests",
        502 => "Bad Gateway",
        503 => "Service Unavailable",
        504 => "Gateway Timeout",
        _ => "Answer",
    }
}

/// How every answer begins; the empty line that ends it is not in it. Over an
/// address with the key in it every refusal is a 400 (see the top), and a
/// program made of web pages may read the answer: its engine asks for that.
/// Other pages are told nothing of the kind.
fn opening(code: u16, kind: &str, in_address: bool) -> String {
    let code = if in_address && code != 200 { 400 } else { code };
    let pages = if in_address { "Access-Control-Allow-Origin: *\r\n" } else { "" };
    format!("HTTP/1.1 {code} {}\r\nContent-Type: {kind}\r\n{pages}Connection: close\r\n", reason(code))
}

/// What such an engine is told when it asks, before the request itself.
const PAGES_MAY: &str = "HTTP/1.1 204 No Content\r\nAccess-Control-Allow-Origin: *\r\nAccess-Control-Allow-Methods: GET, POST\r\nAccess-Control-Allow-Headers: *, Authorization\r\nAccess-Control-Allow-Private-Network: true\r\nAccess-Control-Max-Age: 600\r\nConnection: close\r\n\r\n";

fn say(stream: &mut TcpStream, code: u16, in_address: bool, body: &Value) {
    let body = body.to_string();
    let text = format!("{}Content-Length: {}\r\n\r\n{body}", opening(code, "application/json", in_address), body.len());
    let _ = stream.write_all(text.as_bytes());
}

/// Refuse, and take in what is still being sent for a moment: a connection
/// closed over unread data takes the refusal back on a Mac and on Windows.
fn refuse(stream: &mut TcpStream, code: u16, in_address: bool, why: &str) {
    say(stream, code, in_address, &json!({"error": {"message": why, "type": "joinery_local_ai", "param": null, "code": null}}));
    let _ = stream.shutdown(Shutdown::Write);
    let until = Instant::now() + Duration::from_secs(2);
    let mut scratch = [0u8; 65536];
    loop {
        let left = until.saturating_duration_since(Instant::now());
        if left.is_zero() || stream.set_read_timeout(Some(left)).is_err() || !matches!(stream.read(&mut scratch), Ok(n) if n > 0) {
            return;
        }
    }
}

impl Asked {
    /// The other side hung up, or other computers are no longer let in.
    pub(crate) fn gone(&self) -> bool {
        if self.closed.load(Ordering::SeqCst) || self.stream.set_nonblocking(true).is_err() {
            return true;
        }
        let gone = match self.stream.peek(&mut [0u8; 1]) {
            Ok(n) => n == 0,
            Err(e) => e.kind() != ErrorKind::WouldBlock,
        };
        self.stream.set_nonblocking(false).is_err() || gone
    }

    /// The question, to be answered to `self`.
    fn take(&mut self) -> Question {
        let q = &mut self.question;
        Question { path: q.path, model: std::mem::take(&mut q.model), body: std::mem::take(&mut q.body), streamed: q.streamed, untold: q.untold, offered: q.offered.take() }
    }

    /// On a thread of its own, because `refuse` lingers and the agent has work.
    pub fn refuse(mut self, code: u16, why: &str) {
        let why = why.to_string();
        std::thread::spawn(move || refuse(&mut self.stream, code, self.in_address, &why));
    }

    fn chunk(&mut self, data: &[u8]) -> std::io::Result<()> {
        let mut out = format!("{:x}\r\n", data.len()).into_bytes();
        out.extend_from_slice(data);
        out.extend_from_slice(b"\r\n");
        self.stream.write_all(&out)
    }
}

impl Asker for Asked {
    fn over(&mut self) -> bool {
        self.gone()
    }

    fn head(&mut self, code: u16, kind: &str) -> std::io::Result<()> {
        let head = format!("{}Cache-Control: no-store\r\nTransfer-Encoding: chunked\r\n\r\n", opening(code, kind, self.in_address));
        self.stream.write_all(head.as_bytes())
    }

    fn piece(&mut self, data: &[u8]) -> std::io::Result<()> {
        self.chunk(data)
    }

    /// The end is a piece of nothing, so an answer that broke off is told from
    /// a whole one.
    fn end(mut self, whole: bool) {
        if whole {
            let _ = self.chunk(b"");
        }
    }

    fn refuse(self, code: u16, why: &str) {
        Asked::refuse(self, code, why);
    }
}

pub(crate) enum Piece {
    Head(u16, String),
    /// Some of the answer, and whether the model said something in it.
    Some(Vec<u8>, bool),
    End,
    Broke,
    Refused(String),
}

/// Have the model answer one request, and pass the answer on as it comes.
/// `search` is what can search the web for it.
pub fn answer(runners: &Runners, mut asked: Asked, search: Search) {
    let question = asked.take();
    answer_to(runners, question, asked, search)
}

pub(crate) fn answer_to(runners: &Runners, question: Question, asker: impl Asker, search: Search) {
    answer_within(runners, question, asker, search, SILENT_LIMIT, WHOLE_LIMIT)
}

fn answer_within(runners: &Runners, question: Question, mut asker: impl Asker, search: Search, silent_limit: Duration, whole_limit: Duration) {
    if asker.over() {
        return;
    }
    let Question { path, model, body, streamed, untold, offered } = question;
    let turn = Arc::new(Turn::default());
    let (tx, rx) = mpsc::channel();
    {
        // On a thread of its own, as in `relay`: Splash may have to start, and
        // a long prompt may be read, while the other side hangs up.
        let (runners, turn) = (runners.clone(), turn.clone());
        let filling = untold.map(Filling::new);
        std::thread::spawn(move || {
            let mut events = Events::default();
            let last = match offered.filter(|_| search.can()) {
                Some(offered) => {
                    let asked = search::Asked { path, model: &model, body: &body, offered, search };
                    search::answer(&runners, asked, &turn, &tx, &mut events, filling)
                }
                None => match runners.pass(path, &model, &body, &turn) {
                    Ok(reply) => pass_on(reply, &turn, &tx, &mut events, filling),
                    Err(e) => Piece::Refused(e.0),
                },
            };
            // Before the agent is told, as in `relay`: Splash is stopped first.
            match &last {
                // Whole for the asker, who is told of the error in it.
                Piece::End if events.failed => {
                    runners.broke(&turn, "it reported an error");
                }
                Piece::End => runners.went_well(&turn),
                Piece::Broke if !turn.over.load(Ordering::Relaxed) => {
                    runners.broke(&turn, "its answer broke off");
                }
                _ => {}
            }
            let _ = tx.send(last);
        });
    }
    let started = Instant::now();
    let (mut looked, mut heard) = (started, started);
    let mut begun = false;
    loop {
        let sent = match rx.recv_timeout(LOOK_EVERY) {
            Ok(Piece::Head(code, kind)) => {
                begun = true;
                asker.head(code, &kind)
            }
            Ok(Piece::Some(data, spoke)) => {
                if spoke {
                    heard = Instant::now();
                }
                // A piece of nothing would be the end: a long line is held back until it is whole.
                if data.is_empty() { Ok(()) } else { asker.piece(&data) }
            }
            Ok(Piece::End) => {
                asker.end(true);
                break;
            }
            Ok(Piece::Refused(why)) => {
                asker.refuse(502, &why);
                break;
            }
            Ok(Piece::Broke) | Err(RecvTimeoutError::Disconnected) => {
                asker.end(false);
                break;
            }
            Err(RecvTimeoutError::Timeout) => Ok(()),
        };
        if sent.is_err() {
            break;
        }
        if looked.elapsed() >= LOOK_EVERY {
            looked = Instant::now();
            if asker.over() {
                break;
            }
        }
        let silent = heard.elapsed() >= silent_limit;
        if silent || started.elapsed() >= whole_limit {
            turn.over.store(true, Ordering::Relaxed);
            // An answer in one piece is silent until it is there: no fault of the program's.
            if silent && streamed {
                runners.broke(&turn, "it said nothing for too long");
            }
            if begun {
                asker.end(false);
            } else {
                let minutes = if silent { silent_limit } else { whole_limit }.as_secs() / 60;
                let why = if streamed { "The model said nothing" } else { "The answer was not there" };
                let hint = if streamed { "" } else { " Ask for it as a stream (\"stream\": true), which may take longer." };
                asker.refuse(504, &format!("{why} after {minutes} minutes.{hint}"));
            }
            break;
        }
    }
    // The request to the program is dropped within a moment (`direct`).
    turn.over.store(true, Ordering::Relaxed);
}

/// Read the program's answer to its end and hand it over in pieces.
fn pass_on(reply: Reply, turn: &Turn, tx: &Sender<Piece>, events: &mut Events, filling: Option<Filling>) -> Piece {
    let streamed = reply.kind.starts_with("text/event-stream");
    let mut filling = filling.filter(|_| streamed);
    if tx.send(Piece::Head(reply.status, reply.kind)).is_err() {
        return Piece::Broke;
    }
    let mut reader = reply.body;
    let mut buffer = vec![0u8; 16 * 1024];
    loop {
        if turn.over.load(Ordering::Relaxed) {
            return Piece::Broke;
        }
        let n = match reader.read(&mut buffer) {
            Ok(n) => n,
            Err(_) => return Piece::Broke,
        };
        if n == 0 {
            // A stream says itself that it is at its end; the program closes
            // the connection just the same when it dies.
            if let Some(rest) = filling.as_mut().map(Filling::rest) {
                let _ = tx.send(Piece::Some(rest, false));
            }
            return if !streamed || events.ended { Piece::End } else { Piece::Broke };
        }
        let spoke = !streamed || events.hear(&buffer[..n]);
        let data = match &mut filling {
            Some(f) => f.pass(&buffer[..n]),
            None => buffer[..n].to_vec(),
        };
        if tx.send(Piece::Some(data, spoke)).is_err() {
            return Piece::Broke;
        }
    }
}

/// Tells a program that does not know the model's window when little room is
/// left in it. Such a program sums up what was said once the tokens used come
/// near the window of the model it asked for, so then it is told of more than
/// any model holds. That is the only event changed.
pub(crate) struct Filling {
    /// From this many tokens on: a quarter of the window is left for what a
    /// tool puts out, the answer, and the summing up.
    from: u64,
    /// A line that has not come to its end.
    line: Vec<u8>,
    at_end: bool,
}

impl Filling {
    fn new(window: u64) -> Filling {
        Filling { from: window / 4 * 3, line: Vec::new(), at_end: false }
    }

    /// What to hand on for `data`: whole lines.
    pub(crate) fn pass(&mut self, data: &[u8]) -> Vec<u8> {
        let mut out = Vec::new();
        for part in data.split_inclusive(|b| *b == b'\n') {
            self.line.extend_from_slice(part);
            if !part.ends_with(b"\n") {
                break;
            }
            out.extend(self.rest());
        }
        out
    }

    /// What to hand on for the line held back: a whole one, or the last, which
    /// may have no end.
    fn rest(&mut self) -> Vec<u8> {
        let line = std::mem::take(&mut self.line);
        if let Some(name) = line.strip_prefix(b"event:") {
            self.at_end = name.trim_ascii() == b"response.completed";
        }
        line.strip_prefix(b"data:").filter(|_| self.at_end).and_then(|data| self.told(data)).unwrap_or(line)
    }

    /// The end of an answer with `FULL` in it; None while there is room.
    fn told(&self, data: &[u8]) -> Option<Vec<u8>> {
        let mut end: Value = serde_json::from_slice(data).ok()?;
        let usage = end.get_mut("response")?.get_mut("usage")?;
        if usage["total_tokens"].as_u64()? < self.from {
            return None;
        }
        usage["input_tokens"] = json!(FULL);
        usage["total_tokens"] = json!(FULL + usage["output_tokens"].as_u64().unwrap_or(0));
        Some(format!("data: {end}\n").into_bytes())
    }
}

/// Follows a stream of events for three things: is the model saying something,
/// did the answer come to its end, and did the program say that it failed?
#[derive(Default)]
pub(crate) struct Events {
    line: Vec<u8>,
    /// The name of the event under way.
    event: String,
    ended: bool,
    failed: bool,
}

impl Events {
    /// Take in what came; true when some of it was said by the model.
    pub(crate) fn hear(&mut self, data: &[u8]) -> bool {
        let mut spoke = false;
        for b in data {
            if *b == b'\n' {
                spoke |= self.hear_line();
                self.line.clear();
            } else if self.line.len() < MAX_LINE {
                self.line.push(*b);
            }
        }
        spoke
    }

    fn hear_line(&mut self) -> bool {
        let line = String::from_utf8_lossy(&self.line);
        let line = line.trim();
        if line.is_empty() || line.starts_with(':') {
            return false;
        }
        if let Some(name) = line.strip_prefix("event:") {
            self.event = name.trim().to_string();
            self.ended |= ["response.completed", "response.incomplete", "response.failed", "message_stop", "error"].contains(&self.event.as_str());
            return false;
        }
        if let Some(data) = line.strip_prefix("data:").map(str::trim) {
            self.ended |= data == "[DONE]";
            self.failed |= failure(&self.event, data);
        }
        // The others only show that the program is there.
        !["response.in_progress", "ping"].contains(&self.event.as_str())
    }
}

/// Does this event say that the program failed? One that finds fault with the
/// request does not: that is the asker's.
fn failure(event: &str, data: &str) -> bool {
    let named = ["response.failed", "error"].contains(&event);
    if !named && !data.contains("\"error\"") {
        return false;
    }
    let told: Value = serde_json::from_str(data).unwrap_or(Value::Null);
    let error = [&told["error"], &told["response"]["error"]].into_iter().find(|e| !e.is_null());
    match error {
        Some(e) => e["type"] != "invalid_request_error",
        None => named,
    }
}

/// `body` with the settings it does not name put in front, for a program that
/// does not know the model's own. The rest stays as it was written.
pub fn with_settings(body: &str, settings: &[(String, Value)]) -> String {
    let Ok(Value::Object(named)) = serde_json::from_str::<Value>(body) else { return body.to_string() };
    let mut front = String::from("{");
    for (name, value) in settings.iter().filter(|(n, _)| !named.contains_key(n)) {
        front.push_str(&format!("{}:{value},", json!(name)));
    }
    format!("{front}{}", body.trim_start().trim_start_matches('{'))
}

/// `body` for another model than it names. The rest stays as it was written.
fn with_model(body: &str, model: &str) -> String {
    let Ok(named) = serde_json::from_str::<BTreeMap<String, &RawValue>>(body) else { return body.to_string() };
    let others = named.iter().filter(|(n, _)| *n != "model").map(|(n, v)| format!(",{}:{v}", json!(n)));
    format!("{{\"model\":{}{}}}", json!(model), others.collect::<String>())
}

/// `body` without the tools that run on the servers of a program's maker, such
/// as OpenAI's and Anthropic's web search: Splash refuses a request with one, and
/// no model here could use it. What the program runs itself has one of these
/// types or none. With it comes the web search that was among them, unless the
/// program has a tool of its own by that name. None when there is nothing to leave out.
fn without_hosted_tools(body: &str) -> Option<(String, Option<Offered>)> {
    let named: BTreeMap<String, &RawValue> = serde_json::from_str(body).ok()?;
    let tools: Vec<&RawValue> = serde_json::from_str(named.get("tools")?.get()).ok()?;
    let (mut kept, mut offered, mut own_search) = (Vec::new(), None, false);
    for raw in &tools {
        let tool: Value = serde_json::from_str(raw.get()).unwrap_or_default();
        if tool["type"].as_str().is_none_or(|t| ["function", "custom", "namespace"].contains(&t)) {
            // The tools of a server the person added come together, in one of that server's.
            let within = tool["tools"].as_array().into_iter().flatten();
            own_search |= within.chain([&tool]).any(|t| t["name"] == search::TOOL);
            kept.push(raw.get());
        } else {
            offered = offered.or_else(|| Offered::read(&tool));
        }
    }
    if kept.len() == tools.len() {
        return None;
    }
    // Which of them to use is no question any more when none is left, or when
    // the one that is named is gone.
    let chosen: Value = named.get("tool_choice").and_then(|c| serde_json::from_str(c.get()).ok()).unwrap_or_default();
    let gone = kept.is_empty() || chosen["type"].as_str().is_some_and(|t| t.starts_with(search::TOOL)) || chosen["name"] == search::TOOL && !own_search;
    let others = named.iter().filter(|(n, _)| *n != "tools" && (*n != "tool_choice" || !gone));
    let mut parts: Vec<String> = others.map(|(n, v)| format!("{}:{v}", json!(n))).collect();
    if !kept.is_empty() {
        parts.push(format!("\"tools\":[{}]", kept.join(",")));
    }
    Some((format!("{{{}}}", parts.join(",")), offered.filter(|_| !own_search)))
}

/// `body` without the searches made earlier in the chat, which Splash refuses
/// the whole request for: the answer that came of them stays. None when there is none.
fn without_past_searches(path: &str, body: &str) -> Option<String> {
    let gone = ["web_search_call", "server_tool_use", "web_search_tool_result"];
    // Most requests are long and have none.
    if !gone.iter().any(|t| body.contains(t)) {
        return None;
    }
    let named: BTreeMap<String, &RawValue> = serde_json::from_str(body).ok()?;
    let is_search = |raw: &RawValue| {
        #[derive(Deserialize)]
        struct Part {
            #[serde(default)]
            r#type: String,
        }
        serde_json::from_str::<Part>(raw.get()).is_ok_and(|p| gone.contains(&p.r#type.as_str()))
    };
    let list_name = if path == PATHS[1] { "input" } else { "messages" };
    let list: Vec<&RawValue> = serde_json::from_str(named.get(list_name)?.get()).ok()?;
    let mut kept: Vec<String> = Vec::new();
    let mut found = false;
    for raw in &list {
        if is_search(raw) {
            found = true;
            continue;
        }
        let message: BTreeMap<String, &RawValue> = serde_json::from_str(raw.get()).unwrap_or_default();
        let blocks: Vec<&RawValue> = message.get("content").and_then(|c| serde_json::from_str(c.get()).ok()).unwrap_or_default();
        let rest: Vec<&str> = blocks.iter().filter(|b| !is_search(b)).map(|b| b.get()).collect();
        if rest.len() == blocks.len() {
            kept.push(raw.get().into());
            continue;
        }
        found = true;
        // A message of nothing else goes as a whole.
        if !rest.is_empty() {
            let others = message.iter().filter(|(n, _)| *n != "content").map(|(n, v)| format!("{}:{v},", json!(n)));
            kept.push(format!("{{{}\"content\":[{}]}}", others.collect::<String>(), rest.join(",")));
        }
    }
    if !found {
        return None;
    }
    let others = named.iter().filter(|(n, _)| *n != list_name).map(|(n, v)| format!("{}:{v},", json!(n)));
    Some(format!("{{{}\"{list_name}\":[{}]}}", others.collect::<String>(), kept.join(",")))
}

#[cfg(test)]
pub(crate) mod tests {
    use super::*;
    use crate::agent::first_status;
    use crate::ollama::Ollama;
    use crate::store::tests::temp_dir;
    use std::sync::mpsc::Receiver;

    const MODEL: &str = "own-model";
    const SPOKEN: &str = "event: response.output_text.delta\ndata: {\"delta\":\"hi\"}\n\n";
    const ENDED: &str = "event: response.completed\ndata: {}\n\n";

    fn answer_in(runners: &Runners, mut asked: Asked, silent_limit: Duration, whole_limit: Duration) {
        let question = asked.take();
        answer_within(runners, question, asked, Search::default(), silent_limit, whole_limit)
    }

    /// An app letting other computers in at a free port, with `model` ready.
    struct App {
        dir: PathBuf,
        others: Others,
        commands: Receiver<Command>,
        key: String,
    }

    /// A port like the app's own: not one the system gives to connections that
    /// go out, which would hold it now and then. Nothing is opened to find it:
    /// a program another test starts at that moment would keep it open.
    #[cfg(unix)]
    pub(crate) fn free_port() -> u16 {
        static NEXT: AtomicUsize = AtomicUsize::new(0);
        // As the app does when it starts.
        #[cfg(target_os = "macos")]
        crate::host::more_connections();
        loop {
            let port = 20_000 + (std::process::id() as usize * 97 + NEXT.fetch_add(1, Ordering::SeqCst)) % 10_000;
            if TcpStream::connect((Ipv4Addr::LOCALHOST, port as u16)).is_err() {
                return port as u16;
            }
        }
    }

    /// Windows keeps some ranges for itself, and hands nothing open to a
    /// program that is started.
    #[cfg(windows)]
    pub(crate) fn free_port() -> u16 {
        TcpListener::bind((Ipv6Addr::UNSPECIFIED, 0)).unwrap().local_addr().unwrap().port()
    }

    fn until(what: &str, done: impl Fn() -> bool) {
        let start = Instant::now();
        while !done() {
            assert!(start.elapsed() < Duration::from_secs(10), "{what}");
            std::thread::sleep(Duration::from_millis(10));
        }
    }

    impl App {
        fn new(tag: &str) -> App {
            let dir = temp_dir(tag);
            let status = first_status();
            {
                let mut s = status.lock().unwrap();
                s.models = vec![MODEL.into(), "other".into()];
                s.window = Some(65536);
            }
            let (tx, commands) = mpsc::channel();
            let others = Others::new(&dir, free_port(), status, tx);
            assert!(!others.is_on() && others.line().is_none(), "off until somebody switches it on");
            others.switch_on(true).unwrap();
            let key = saved_key(&dir).unwrap();
            let app = App { dir, others, commands, key };
            app.wait_open();
            app
        }

        fn wait_open(&self) {
            until("it does not listen", || self.connect("127.0.0.1").is_ok());
        }

        /// A program another test starts may hold the port a moment longer.
        fn wait_shut(&self) {
            until("it still listens", || self.connect("127.0.0.1").is_err());
        }

        fn connect(&self, host: &str) -> std::io::Result<TcpStream> {
            let stream = TcpStream::connect((host, self.others.port))?;
            stream.set_read_timeout(Some(Duration::from_secs(10)))?;
            Ok(stream)
        }

        /// Send `text` and read all that comes back.
        fn raw(&self, host: &str, text: &str) -> String {
            let mut stream = self.connect(host).unwrap();
            let _ = stream.write_all(text.as_bytes());
            let mut out = Vec::new();
            let _ = stream.read_to_end(&mut out);
            String::from_utf8_lossy(&out).into_owned()
        }

        fn post(&self, path: &str, body: &str) -> String {
            format!("POST {path} HTTP/1.1\r\nHost: x\r\nAuthorization: Bearer {}\r\nContent-Length: {}\r\n\r\n{body}", self.key, body.len())
        }

        /// Send a request, and answer it as the agent would, with `ollama`.
        fn asked(&self, body: &str) -> (TcpStream, Asked) {
            let mut stream = self.connect("127.0.0.1").unwrap();
            stream.write_all(self.post("/v1/responses", body).as_bytes()).unwrap();
            let Ok(Command::Answer(asked)) = self.commands.recv_timeout(Duration::from_secs(10)) else { panic!("it did not reach the agent") };
            (stream, asked)
        }
    }

    impl Drop for App {
        fn drop(&mut self) {
            self.others.close();
            let _ = std::fs::remove_dir_all(&self.dir);
        }
    }

    /// An Ollama that writes `pieces`, a moment apart, and closes; what it was
    /// sent comes out of the channel, and true once a write failed.
    fn ollama(pieces: Vec<&'static str>) -> (Runners, Receiver<String>, Arc<AtomicBool>) {
        let listener = TcpListener::bind("127.0.0.1:0").unwrap();
        let base = format!("http://{}", listener.local_addr().unwrap());
        let (tx, rx) = mpsc::channel();
        let hung_up = Arc::new(AtomicBool::new(false));
        let gone = hung_up.clone();
        std::thread::spawn(move || {
            for mut stream in listener.incoming().flatten() {
                let Ok(head) = read_head(&mut stream) else { continue };
                let mut body = head.rest;
                let missing = head.length.unwrap_or(0) - body.len();
                let _ = Read::take(&mut stream, missing as u64).read_to_end(&mut body);
                let _ = tx.send(format!("{} {}", head.path, String::from_utf8_lossy(&body)));
                for p in &pieces {
                    if stream.write_all(p.as_bytes()).is_err() {
                        gone.store(true, Ordering::SeqCst);
                        break;
                    }
                    std::thread::sleep(Duration::from_millis(30));
                }
            }
        });
        (Runners { ollama: Arc::new(Ollama::external(&base, PathBuf::from("/nowhere"))), splash: None }, rx, hung_up)
    }

    const STREAM: &str = "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nX-Secret: no\r\nConnection: close\r\n\r\n";

    fn rest_of(mut stream: TcpStream) -> String {
        let mut out = String::new();
        let _ = stream.read_to_string(&mut out);
        out
    }

    #[test]
    fn only_this_computer_a_private_network_and_tailscale_are_near() {
        let near = |peer: &str, own: &str| nearby(peer.parse().unwrap(), own.parse().unwrap());
        for peer in ["127.0.0.1", "10.1.2.3", "172.16.0.9", "172.31.255.1", "192.168.1.20", "169.254.7.7", "100.64.0.1", "100.127.255.254", "::ffff:192.168.1.20", "::ffff:100.69.1.1"] {
            assert!(near(peer, "192.168.1.167"), "{peer}");
            assert!(near(peer, "::ffff:192.168.1.167"), "{peer}");
        }
        for peer in ["8.8.8.8", "172.32.0.1", "192.169.0.1", "100.63.0.1", "100.128.0.1", "::ffff:8.8.8.8", "2600:4040:772b:9b00::5"] {
            assert!(!near(peer, "192.168.1.167"), "{peer}");
        }
        let own = "2600:4040:772b:9b00:1471:f244:4ded:27c0";
        for peer in ["::1", "fe80::1", "fd7a:115c:a1e0::b138:8546", "2600:4040:772b:9b00:1::9"] {
            assert!(near(peer, own), "{peer}");
        }
        for peer in ["2600:4040:772b:9b01::9", "2001:4860:4860::8888"] {
            assert!(!near(peer, own), "{peer}");
        }
        assert!(!near("2001:0:4136:e378:8000:63bf:3fff:fdd2", "2001:0:4136:e378:1::7"), "two homes with one Teredo server");
        // And Windows' firewall lets through nobody else.
        for net in NEAR.split(',').skip(1) {
            assert!(near(net.split('/').next().unwrap(), "192.168.1.167"), "{net}");
        }
    }

    #[test]
    fn nothing_is_told_without_the_key_and_the_models_are_told_with_it() {
        let app = App::new("others-key");
        let get = |auth: &str| format!("GET /v1/models?client_version=1 HTTP/1.1\r\nHost: x\r\n{auth}\r\n");
        for auth in ["", "Authorization: Bearer \r\n", "Authorization: Bearer wrong\r\n", "Authorization: Basic x\r\n", "x-api-key: wrong\r\n"] {
            let said = app.raw("127.0.0.1", &get(auth));
            assert!(said.starts_with("HTTP/1.1 401 ") && !said.contains(MODEL), "{auth}: {said}");
        }
        // Refused before its body came, however large it says that is.
        assert!(app.raw("127.0.0.1", "POST /v1/responses HTTP/1.1\r\nContent-Length: 99999999\r\n\r\n").starts_with("HTTP/1.1 401 "));
        for auth in [format!("Authorization: Bearer {}\r\n", app.key), format!("authorization: bearer {}\r\n", app.key), format!("X-Api-Key: {}\r\n", app.key)] {
            for host in ["127.0.0.1", "::1"] {
                let said = app.raw(host, &get(&auth));
                assert!(said.starts_with("HTTP/1.1 200 OK") && said.contains(r#""id":"own-model""#) && said.contains(r#""id":"other""#), "{said}");
            }
        }
        assert!(app.commands.try_recv().is_err(), "none of it is the agent's work");
    }

    #[test]
    fn what_cannot_be_answered_is_refused_with_the_reason() {
        let app = App::new("others-refused");
        let post = |path: &str, body: &str| app.raw("127.0.0.1", &app.post(path, body));
        let ask = format!(r#"{{"model":"{MODEL}"}}"#);
        assert!(post("/api/delete", &ask).starts_with("HTTP/1.1 404 "), "Ollama's own ways in stay closed");
        assert!(post("/v1/responses/resp_1", &ask).starts_with("HTTP/1.1 404 "));
        assert!(post("/v1/responses", "[1]").contains("not a JSON object"));
        assert!(post("/v1/responses", "{").contains("not a JSON object"));
        for second in ["MODEL", "Model", "mod\\u0045l"] {
            let said = post("/v1/responses", &format!(r#"{{"model":"{MODEL}","{second}":"gpt-oss:120b-cloud"}}"#));
            assert!(said.starts_with("HTTP/1.1 400 ") && said.contains("names its model twice"), "Ollama would take the last: {said}");
        }
        let head = |more: &str| format!("POST /v1/responses HTTP/1.1\r\nAuthorization: Bearer {}\r\n{more}\r\n", app.key);
        assert!(app.raw("127.0.0.1", &head("Transfer-Encoding: chunked\r\n")).starts_with("HTTP/1.1 411 "));
        assert!(app.raw("127.0.0.1", &head("Content-Length: 99999999\r\n")).starts_with("HTTP/1.1 413 "));
        assert!(app.raw("127.0.0.1", &format!("GET / HTTP/1.1\r\nX: {}\r\n\r\n", "x".repeat(MAX_HEAD + 9000))).starts_with("HTTP/1.1 400 "));
        app.others.status.lock().unwrap().models.clear();
        assert!(post("/v1/responses", &ask).starts_with("HTTP/1.1 503 "), "no model is ready");
        assert!(app.commands.try_recv().is_err());
    }

    #[test]
    fn a_request_goes_on_as_it_was_written_and_its_answer_comes_back_whole() {
        let app = App::new("others-whole");
        let (runners, sent, _) = ollama(vec![STREAM, SPOKEN, ENDED]);
        // The order, the spaces and a number no float holds stay.
        let body = format!(r#"{{ "z": 12345678901234567890123, "model": "{MODEL}", "a":[1, 2]}}"#);
        let (stream, asked) = app.asked(&body);
        answer(&runners, asked, Search::default());
        assert_eq!(sent.recv().unwrap(), format!("/v1/responses {body}"));
        let said = rest_of(stream);
        assert!(said.starts_with("HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\n"), "{said}");
        assert!(!said.contains("X-Secret"), "{said}");
        assert!(said.contains(SPOKEN) && said.contains(ENDED) && said.ends_with("\r\n0\r\n\r\n"), "{said:?}");

        // A program that asks first whether it may send.
        let mut stream = app.connect("127.0.0.1").unwrap();
        stream.write_all(format!("POST /v1/responses HTTP/1.1\r\nExpect: 100-continue\r\nAuthorization: Bearer {}\r\nContent-Length: {}\r\n\r\n", app.key, body.len()).as_bytes()).unwrap();
        let mut said = [0u8; 25];
        stream.read_exact(&mut said).unwrap();
        assert_eq!(&said, b"HTTP/1.1 100 Continue\r\n\r\n");
        stream.write_all(body.as_bytes()).unwrap();
        assert!(matches!(app.commands.recv_timeout(Duration::from_secs(10)), Ok(Command::Answer(a)) if a.question.body == body));
    }

    #[test]
    fn an_answer_that_breaks_off_does_not_look_whole_and_a_refusal_is_passed_on() {
        let app = App::new("others-broken");
        let body = format!(r#"{{"model":"{MODEL}"}}"#);
        let run = |pieces| {
            let (stream, asked) = app.asked(&body);
            answer(&ollama(pieces).0, asked, Search::default());
            rest_of(stream)
        };
        let said = run(vec![STREAM, SPOKEN]);
        assert!(said.contains(SPOKEN) && !said.ends_with("0\r\n\r\n"), "{said:?}");
        let said = run(vec!["HTTP/1.1 400 Bad Request\r\nContent-Type: application/json\r\nContent-Length: 11\r\n\r\n{\"too\":big}"]);
        assert!(said.starts_with("HTTP/1.1 400 ") && said.contains("{\"too\":big}") && said.ends_with("0\r\n\r\n"), "{said:?}");
        let said = run(vec!["HTTP/1.1 500 X\r\nContent-Length: 28\r\n\r\n{\"error\":\"the runner stopped\"}"]);
        assert!(said.starts_with("HTTP/1.1 502 ") && said.contains("the runner stopped"), "{said:?}");
        let said = run(vec!["HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: 99\r\n\r\n{\"half\":"]);
        assert!(!said.ends_with("0\r\n\r\n"), "an answer in one piece, cut: {said:?}");
    }

    #[test]
    fn one_who_hangs_up_or_is_shut_out_is_answered_no_further() {
        let app = App::new("others-gone");
        let body = format!(r#"{{"model":"{MODEL}"}}"#);
        let long = || {
            let mut pieces = vec![STREAM];
            pieces.extend(std::iter::repeat_n(SPOKEN, 600));
            ollama(pieces)
        };
        let (runners, sent, hung_up) = long();
        let (stream, asked) = app.asked(&body);
        let started = Instant::now();
        let answering = std::thread::spawn(move || answer(&runners, asked, Search::default()));
        sent.recv().unwrap();
        drop(stream);
        answering.join().unwrap();
        assert!(started.elapsed() < Duration::from_secs(5));
        until("the model goes on for nobody", || hung_up.load(Ordering::SeqCst));

        // One who hung up while waiting is not asked about at all.
        let (runners, sent, _) = long();
        let (stream, asked) = app.asked(&body);
        drop(stream);
        std::thread::sleep(Duration::from_millis(50));
        answer(&runners, asked, Search::default());
        assert!(sent.try_recv().is_err());

        let (stream, asked) = app.asked(&body);
        let answering = std::thread::spawn(move || answer(&runners, asked, Search::default()));
        sent.recv().unwrap();
        app.others.switch_off().unwrap();
        answering.join().unwrap();
        assert!(!rest_of(stream).ends_with("0\r\n\r\n"));
    }

    #[test]
    fn a_model_that_only_shows_it_is_there_is_given_up() {
        let app = App::new("others-silent");
        let mut pieces = vec![STREAM];
        pieces.extend(std::iter::repeat_n("event: response.in_progress\ndata: {}\n\n: still here\n\n", 600));
        let (stream, asked) = app.asked(&format!(r#"{{"model":"{MODEL}","stream":true}}"#));
        let started = Instant::now();
        answer_in(&ollama(pieces).0, asked, Duration::from_millis(500), WHOLE_LIMIT);
        assert!((500..5000).contains(&(started.elapsed().as_millis() as u64)));
        assert!(!rest_of(stream).ends_with("0\r\n\r\n"));
    }

    #[test]
    fn a_model_that_does_not_come_to_an_end_is_given_up() {
        let app = App::new("others-endless");
        let mut pieces = vec![STREAM];
        pieces.extend(std::iter::repeat_n(SPOKEN, 600));
        let (runners, _sent, hung_up) = ollama(pieces);
        let (stream, asked) = app.asked(&format!(r#"{{"model":"{MODEL}","stream":true}}"#));
        let started = Instant::now();
        answer_in(&runners, asked, SILENT_LIMIT, Duration::from_millis(700));
        assert!((700..5000).contains(&(started.elapsed().as_millis() as u64)));
        let said = rest_of(stream);
        assert!(said.contains(SPOKEN) && !said.ends_with("0\r\n\r\n"), "{said:?}");
        until("the model goes on", || hung_up.load(Ordering::SeqCst));
    }

    /// An Ollama that says nothing until the other side closes; true then.
    fn mute() -> (Runners, Receiver<()>, Arc<AtomicBool>) {
        let listener = TcpListener::bind("127.0.0.1:0").unwrap();
        let base = format!("http://{}", listener.local_addr().unwrap());
        let (tx, rx) = mpsc::channel();
        let closed = Arc::new(AtomicBool::new(false));
        let its = closed.clone();
        std::thread::spawn(move || {
            let (mut stream, _) = listener.accept().unwrap();
            let _ = read_head(&mut stream);
            let _ = tx.send(());
            let _ = stream.set_read_timeout(None);
            while matches!(stream.read(&mut [0u8; 4096]), Ok(n) if n > 0) {}
            its.store(true, Ordering::SeqCst);
        });
        (Runners { ollama: Arc::new(Ollama::external(&base, PathBuf::from("/nowhere"))), splash: None }, rx, closed)
    }

    #[test]
    fn an_answer_in_one_piece_that_takes_too_long_is_refused_and_one_nobody_waits_for_ends() {
        let app = App::new("others-one-piece");
        for (more, hint) in [("", true), (r#","stream":true"#, false)] {
            let (runners, _sent, closed) = mute();
            let (stream, asked) = app.asked(&format!(r#"{{"model":"{MODEL}"{more}}}"#));
            answer_in(&runners, asked, Duration::from_millis(300), WHOLE_LIMIT);
            let said = rest_of(stream);
            assert!(said.starts_with("HTTP/1.1 504 ") && said.contains("Ask for it as a stream") == hint, "{said}");
            until("the model goes on", || closed.load(Ordering::SeqCst));
        }

        let (runners, sent, closed) = mute();
        let (stream, asked) = app.asked(&format!(r#"{{"model":"{MODEL}"}}"#));
        let answering = std::thread::spawn(move || answer(&runners, asked, Search::default()));
        sent.recv().unwrap();
        assert!(!closed.load(Ordering::SeqCst));
        drop(stream);
        answering.join().unwrap();
        until("the model goes on for nobody", || closed.load(Ordering::SeqCst));
    }

    #[test]
    fn those_without_the_key_do_not_take_the_places_of_those_with_it() {
        let app = App::new("others-places");
        let get = format!("GET /v1/models HTTP/1.1\r\nAuthorization: Bearer {}\r\n\r\n", app.key);
        // As many at once as there are places, all with the key: each is answered.
        for _ in 0..5 {
            let all: Vec<TcpStream> = (0..MAX_AT_ONCE).map(|_| app.connect("127.0.0.1").unwrap()).collect();
            for mut stream in all {
                stream.write_all(get.as_bytes()).unwrap();
                assert!(rest_of(stream).starts_with("HTTP/1.1 200 "));
            }
        }
        until("the ones before are still there", || app.others.strangers.lock().unwrap().is_empty());

        // A neighbour takes all it can get and says nothing.
        let idle: Vec<TcpStream> = (0..40).map(|_| app.connect("127.0.0.1").unwrap()).collect();
        until("they are not there", || app.others.strangers.lock().unwrap().len() == MAX_STRANGERS_EACH);
        assert!(app.raw("::1", &get).starts_with("HTTP/1.1 200 "), "another address has its own places");
        assert_eq!(app.others.at_once.load(Ordering::SeqCst), 0);
        drop(idle);
        until("their places are not given back", || app.others.strangers.lock().unwrap().is_empty());
        assert!(app.raw("127.0.0.1", &get).starts_with("HTTP/1.1 200 "));

        // Together they get no more than their part.
        let all: Arc<Mutex<Vec<IpAddr>>> = Arc::default();
        let there: Vec<Stranger> = (0..200u8).filter_map(|i| Stranger::enter(&all, Ipv4Addr::new(10, 0, 0, i).into())).collect();
        assert_eq!(there.len(), MAX_STRANGERS);
        drop(there);
        assert!(all.lock().unwrap().is_empty());
        let one: IpAddr = "::ffff:10.0.0.1".parse().unwrap();
        let _there: Vec<Stranger> = (1..MAX_STRANGERS_EACH).filter_map(|_| Stranger::enter(&all, one)).collect();
        let _last = Stranger::enter(&all, one.to_canonical()).unwrap();
        assert!(Stranger::enter(&all, one).is_none(), "one address, however it is written");

        // With the key there is an end too, and it is said.
        let body = format!(r#"{{"model":"{MODEL}"}}"#);
        let mut waiting = Vec::new();
        for _ in 0..MAX_AT_ONCE {
            waiting.push(app.asked(&body));
        }
        assert!(app.others.strangers.lock().unwrap().is_empty());
        assert!(app.raw("127.0.0.1", &get).starts_with("HTTP/1.1 429 "));
        waiting.pop();
        assert!(app.raw("127.0.0.1", &get).starts_with("HTTP/1.1 200 "));
    }

    #[test]
    fn the_firewall_is_opened_for_this_program_this_port_and_near_networks_only() {
        let said = firewall_commands(r"C:\Users\Tom & Ann\Joinery Local AI\joinery-local-ai.exe");
        let (first, second) = said.split_once("\" & \"NETSH").unwrap();
        assert_eq!(first, r#""NETSH" advfirewall firewall delete rule name=all dir=in program="C:\Users\Tom & Ann\Joinery Local AI\joinery-local-ai.exe"#);
        assert!(second.contains("action=allow") && second.contains(" localport=11441 remoteip=LocalSubnet,10.0.0.0/8,") && second.ends_with(r#"ai.exe""#), "{second}");
        assert_eq!(said.matches("NETSH").count(), 2);
    }

    #[test]
    fn switching_it_off_ends_the_key_and_closing_the_app_does_not() {
        let app = App::new("others-switch");
        #[cfg(unix)]
        assert_eq!(std::os::unix::fs::PermissionsExt::mode(&std::fs::metadata(app.dir.join(KEY_FILE)).unwrap().permissions()) & 0o777, 0o600);
        assert_eq!(app.key.len(), 64);
        app.others.switch_on(true).unwrap();
        assert_eq!(saved_key(&app.dir).unwrap(), app.key, "on again while it is on changes nothing");
        assert!(app.others.line().unwrap().starts_with("Programs on this "));

        app.others.close();
        assert!(!app.others.is_on());
        app.wait_shut();
        let again = Others::new(&app.dir, app.others.port, app.others.status.clone(), app.others.commands.clone());
        assert!(again.is_on(), "the next start lets them in");
        app.wait_open();
        assert!(again.address().unwrap().unwrap().whole.ends_with(&format!("/{}/v1", app.key)));

        // Another address ends the one there was, and lets in the same ones.
        again.new_address().unwrap();
        let second = saved_key(&app.dir).unwrap();
        assert_ne!(second, app.key);
        let get = |key: &str| app.raw("127.0.0.1", &format!("GET /{key}/v1/models HTTP/1.1\r\n\r\n"));
        assert!(get(&app.key).starts_with("HTTP/1.1 401 ") && get(&second).starts_with("HTTP/1.1 200 "));
        assert!(Kept::read(&app.dir).network);

        again.switch_off().unwrap();
        assert!(!again.is_on() && saved_key(&app.dir).is_none() && again.address().is_none());
        app.wait_shut();
        assert!(!undecided(&app.dir), "switched off is decided");
        assert!(!Others::new(&app.dir, app.others.port, app.others.status.clone(), app.others.commands.clone()).is_on());
        again.switch_on(true).unwrap();
        assert!(![app.key.clone(), second].contains(&saved_key(&app.dir).unwrap()), "and a new key after");
        app.wait_open();
        assert!(app.raw("127.0.0.1", &app.post("/v1/responses", "{}")).starts_with("HTTP/1.1 401 "));
        again.close();
    }

    #[test]
    fn this_computer_alone_is_let_in_until_the_network_is_too_with_one_key() {
        let dir = temp_dir("others-reach");
        assert!(undecided(&dir));
        let others = Others::new(&dir, free_port(), first_status(), mpsc::channel().0);
        others.switch_on(false).unwrap();
        let open = |host: IpAddr| TcpStream::connect_timeout(&(host, others.port).into(), Duration::from_secs(1)).is_ok();
        until("it does not listen", || open(Ipv4Addr::LOCALHOST.into()));
        let here = others.address().unwrap().unwrap();
        assert!(!here.network && here.place == format!("127.0.0.1:{}", others.port) && here.tailscale.is_none());
        let number = Numbers::now().network;
        if let Some(number) = number {
            assert!(!open(number), "another computer would reach it at {number}");
        }

        others.switch_on(true).unwrap();
        // A program another test starts may hold the first listener a moment.
        until("it does not listen", || open(number.unwrap_or(Ipv4Addr::LOCALHOST.into())));
        let there = others.address().unwrap().unwrap();
        assert_eq!(there.whole.split('/').nth(3), here.whole.split('/').nth(3), "the one copied goes on working here");
        if let Some(number) = number {
            assert!(open(number) && !there.offline && there.place.starts_with(&SocketAddr::new(number, 0).to_string().replace(":0", "")));
        }
        others.close();
        let again = Others::new(&dir, others.port, first_status(), mpsc::channel().0);
        assert!(again.address().unwrap().unwrap().network, "kept for the next start");
        again.switch_off().unwrap();
        let _ = std::fs::remove_dir_all(&dir);
    }

    #[test]
    fn a_computer_that_was_only_ever_paired_is_not_opened_to_programs() {
        for (kept, asked) in [
            (r#"{"sites":[{"id":"a1","base":"https://a.example"}]}"#, false),
            (r#"{"site":"https://a.example"}"#, false),
            (r#"{"sites":[]}"#, true),
            ("not json", true),
        ] {
            let dir = temp_dir("others-paired");
            std::fs::write(dir.join("config.json"), kept).unwrap();
            assert_eq!(undecided(&dir), asked, "{kept}");
            // Its last site goes: the next start is no other.
            std::fs::write(dir.join("config.json"), r#"{"sites":[]}"#).unwrap();
            assert_eq!(undecided(&dir), asked, "{kept}");
            assert!(saved_key(&dir).is_none());
            let _ = std::fs::remove_dir_all(&dir);
        }
    }

    /// What 0.2.8 left behind: the key alone, and the network let in.
    #[test]
    fn an_app_updated_from_before_keeps_its_key_and_who_it_let_in() {
        let dir = temp_dir("others-before");
        std::fs::write(dir.join(KEY_FILE), "abc").unwrap();
        assert!(!undecided(&dir));
        let others = Others::new(&dir, free_port(), first_status(), mpsc::channel().0);
        assert!(others.is_on() && Kept::read(&dir).network);
        let now = others.address().unwrap().unwrap();
        assert!(now.whole.ends_with("/abc/v1") && !now.changed);
        others.close();
        let _ = std::fs::remove_dir_all(&dir);
    }

    /// A program the app starts holds what the app has open until it has begun.
    /// So the port is never opened just to look: whoever came in that moment
    /// would reach nobody, and the port would seem to be taken.
    #[cfg(unix)]
    #[test]
    fn the_first_one_to_come_is_answered_while_programs_are_started() {
        let dir = temp_dir("others-first");
        let done = Arc::new(AtomicBool::new(false));
        let starting: Vec<_> = (0..3)
            .map(|_| {
                let done = done.clone();
                std::thread::spawn(move || {
                    while !done.load(Ordering::SeqCst) {
                        let _ = std::process::Command::new("true").status();
                    }
                })
            })
            .collect();
        let mut wrong = Vec::new();
        for _ in 0..60 {
            let others = Others::new(&dir, free_port(), first_status(), mpsc::channel().0);
            others.switch_on(true).unwrap();
            let start = Instant::now();
            let said = loop {
                if let Ok(mut stream) = TcpStream::connect((Ipv4Addr::LOCALHOST, others.port)) {
                    let _ = stream.write_all(b"GET /v1/models HTTP/1.1\r\n\r\n");
                    break rest_of(stream);
                }
                assert!(start.elapsed() < Duration::from_secs(4), "it does not listen: {:?}", others.line());
            };
            if !said.starts_with("HTTP/1.1 401 ") {
                wrong.push(format!("{said:?} {:?}", others.line()));
            }
            others.switch_off().unwrap();
        }
        done.store(true, Ordering::SeqCst);
        starting.into_iter().for_each(|t| t.join().unwrap());
        assert!(wrong.is_empty(), "{} of 60: {:?}", wrong.len(), wrong.first());
        let _ = std::fs::remove_dir_all(&dir);
    }

    #[test]
    fn a_port_another_program_has_is_said() {
        let dir = temp_dir("others-port");
        for address in [IpAddr::from(Ipv4Addr::UNSPECIFIED), Ipv6Addr::UNSPECIFIED.into()] {
            let taken = TcpListener::bind((address, 0)).unwrap();
            let port = taken.local_addr().unwrap().port();
            let others = Others::new(&dir, port, first_status(), mpsc::channel().0);
            others.switch_on(true).unwrap();
            until("it is not said", || others.line().unwrap().contains("another program here has its port"));
            // Not by halves either: its own connections would be answered.
            for host in ["127.0.0.1", "::1"] {
                let Ok(mut stream) = TcpStream::connect((host, port)) else { continue };
                stream.set_read_timeout(Some(Duration::from_millis(300))).unwrap();
                let _ = stream.write_all(b"GET /v1/models HTTP/1.1\r\n\r\n");
                assert!(!matches!(stream.read(&mut [0u8; 9]), Ok(n) if n > 0), "{address} taken, answered at {host}");
            }
            others.switch_off().unwrap();
        }
        let _ = std::fs::remove_dir_all(&dir);
    }

    #[test]
    fn an_address_of_its_own_that_leads_to_another_program_is_found() {
        let ours = TcpListener::bind("127.0.0.1:0").unwrap();
        ours.set_nonblocking(true).unwrap();
        let theirs = TcpListener::bind("127.0.0.1:0").unwrap();
        let (here, there) = (ours.local_addr().unwrap(), theirs.local_addr().unwrap());
        let nobody = TcpListener::bind("127.0.0.1:0").unwrap().local_addr().unwrap();

        // Somebody who comes at that moment is not lost.
        let waiting = TcpStream::connect(here).unwrap();
        let mut others = Vec::new();
        let listeners = [ours];
        assert!(strays(&listeners, &[nobody, here], |_, peer| others.push(peer)).is_empty());
        assert_eq!(others, [waiting.local_addr().unwrap()], "its own connection is not one of them");
        assert_eq!(strays(&listeners, &[here, there, here], |_, _| ()), [there.ip()]);

        // Carried on by software of this computer, it arrives from another port.
        let _carried_on = TcpStream::connect(here).unwrap();
        assert!(strays(&listeners, &[there], |_, _| ()).is_empty());
    }

    /// What Linux refuses: the port at every address beside a program that has it at one.
    #[cfg(not(target_os = "linux"))]
    #[test]
    fn a_port_another_program_has_at_one_address_is_said() {
        let dir = temp_dir("others-stray");
        let theirs = TcpListener::bind("127.0.0.1:0").unwrap();
        let port = theirs.local_addr().unwrap().port();
        let others = Others::new(&dir, port, first_status(), mpsc::channel().0);
        others.switch_on(true).unwrap();
        until("it is not said", || {
            let line = others.line().unwrap();
            line.contains(&format!("not at 127.0.0.1:{port}: another program here answers there")) || line.contains("another program here has its port")
        });
        // Everybody else still gets in, by an address that leads here.
        if let Some(number) = Numbers::now().network {
            assert!(others.address().unwrap().unwrap().place.starts_with(&SocketAddr::new(number, port).to_string()));
            let mut stream = TcpStream::connect((number, port)).unwrap();
            stream.write_all(b"GET /v1/models HTTP/1.1\r\n\r\n").unwrap();
            assert!(rest_of(stream).starts_with("HTTP/1.1 401 "));
        }
        drop(theirs);
        others.switch_off().unwrap();
        assert!(others.theirs.lock().unwrap().is_empty());
        let _ = std::fs::remove_dir_all(&dir);
    }

    #[test]
    fn the_address_has_the_home_number_and_says_when_that_changed() {
        let ip = |a: &str| a.parse::<IpAddr>().unwrap();
        let numbers = |network: &str, tailscale: &str| Numbers { network: network.parse().ok(), tailscale: tailscale.parse().ok() };
        let home = numbers("192.168.1.167", "");
        let told = |numbers: &Numbers, network, copied: Option<&str>| address(numbers, PORT, "abc", network, copied.map(ip), &[]).unwrap();

        let a = told(&home, true, None);
        assert_eq!((a.whole.as_str(), a.shown.as_str(), a.network, a.tailscale.as_deref()), ("http://192.168.1.167:11441/abc/v1", "http://192.168.1.167:11441/••••••••/v1", true, None));
        assert_eq!(told(&numbers("fd7a::1", ""), true, None).whole, "http://[fd7a::1]:11441/abc/v1");

        // The home number, though Tailscale's is there: most computers at home are not on it.
        let both = numbers("192.168.1.167", "100.69.133.69");
        let a = told(&both, true, None);
        assert_eq!((a.place.as_str(), a.tailscale.as_deref()), ("192.168.1.167:11441", Some("100.69.133.69:11441")));
        let a = told(&numbers("", "100.69.133.69"), true, None);
        assert_eq!((a.place.as_str(), a.network, a.tailscale), ("100.69.133.69:11441", true, None));

        assert!(!told(&home, true, Some("192.168.1.167")).changed);
        assert!(told(&home, true, Some("192.168.1.20")).changed);
        assert!(!told(&both, true, Some("100.69.133.69")).changed, "0.2.8 gave Tailscale's");
        assert!(!told(&home, true, Some("127.0.0.1")).changed, "copied for this computer, where it still works");

        // For this computer alone, or on no network: its own programs find it.
        for (a, network) in [(told(&both, false, Some("192.168.1.20")), false), (told(&numbers("", ""), true, Some("192.168.1.20")), true)] {
            assert_eq!((a.whole.as_str(), a.network, a.offline, a.changed, a.tailscale), ("http://127.0.0.1:11441/abc/v1", network, network, false, None));
        }

        // Another program answers at some of them: those are never given.
        let beside = |numbers: &Numbers, theirs: &[&str]| address(numbers, PORT, "abc", true, None, &theirs.iter().map(|a| ip(a)).collect::<Vec<_>>());
        let a = beside(&both, &["127.0.0.1"]).unwrap();
        assert_eq!((a.place.as_str(), a.alone, a.theirs), ("192.168.1.167:11441", false, vec!["127.0.0.1:11441".to_string()]));
        let a = beside(&both, &["192.168.1.167"]).unwrap();
        assert_eq!((a.whole.as_str(), a.alone, a.offline, a.tailscale.as_deref()), ("http://127.0.0.1:11441/abc/v1", true, false, Some("100.69.133.69:11441")));
        assert_eq!(beside(&both, &["100.69.133.69"]).unwrap().tailscale, None);
        assert!(beside(&both, &["127.0.0.1", "192.168.1.167"]).unwrap_err().contains("another program here has its port, 11441"));

        let dir = temp_dir("others-copied");
        let others = Others::new(&dir, free_port(), first_status(), mpsc::channel().0);
        others.switch_on(true).unwrap();
        let mut a = others.address().unwrap().unwrap();
        others.copied(&a);
        assert!(!others.address().unwrap().unwrap().changed);
        a.place = "192.0.2.77:11441".into();
        others.copied(&a);
        assert_eq!(others.address().unwrap().unwrap().changed, !a.offline);
        others.switch_off().unwrap();
        let _ = std::fs::remove_dir_all(&dir);
    }

    #[test]
    fn a_program_may_add_its_own_v1_or_leave_it_out() {
        let app = App::new("others-paths");
        for way in ["/v1/models", "/models", "/v1/v1/models", "/v1//models", "//v1/models", "/v1/models?limit=1000"] {
            let said = app.raw("127.0.0.1", &format!("GET /{}{way} HTTP/1.1\r\n\r\n", app.key));
            assert!(said.starts_with("HTTP/1.1 200 ") && said.contains(MODEL), "{way}: {said}");
        }
        for (way, path) in [("/v1/v1/messages?beta=true", PATHS[2]), ("/messages", PATHS[2]), ("/chat/completions", PATHS[0]), ("/v1/responses", PATHS[1])] {
            let _stream = {
                let mut stream = app.connect("127.0.0.1").unwrap();
                stream.write_all(format!("POST /{}{way} HTTP/1.1\r\nx-api-key: whatever\r\nContent-Length: 2\r\n\r\n{{}}", app.key).as_bytes()).unwrap();
                stream
            };
            assert!(matches!(app.commands.recv_timeout(Duration::from_secs(10)), Ok(Command::Answer(a)) if a.question.path == path), "{way}");
        }
        for way in ["/v1", "/v1/", "/v2/models", "/v1x/models", "/models/v1", "/v1/api/tags"] {
            assert!(app.raw("127.0.0.1", &format!("GET /{}{way} HTTP/1.1\r\n\r\n", app.key)).contains("Nothing answers GET"), "{way}");
        }
    }

    #[test]
    fn the_list_says_what_a_model_takes_in() {
        let app = App::new("others-window");
        let list = || -> Value {
            let said = app.raw("127.0.0.1", &format!("GET /{}/v1/models HTTP/1.1\r\n\r\n", app.key));
            serde_json::from_str(said.split_once("\r\n\r\n").unwrap().1).unwrap()
        };
        let model = |id: &str| json!({"id": id, "object": "model", "created": 0, "owned_by": "joinery-local-ai", "context_length": 65536});
        assert_eq!(list(), json!({"object": "list", "data": [model(MODEL), model("other")]}));
        app.others.status.lock().unwrap().window = None;
        assert!(list()["data"][0].get("context_length").is_none(), "nothing is made up when the settings name none");
    }

    /// A desktop program made of web pages has an engine that asks before a page
    /// may read another computer's answer.
    #[test]
    fn a_program_made_of_web_pages_may_read_the_answers_when_it_has_the_address() {
        let app = App::new("others-pages");
        let allows = |said: &str| said.contains("\r\nAccess-Control-Allow-Origin: *\r\n");
        let ask = |method: &str, path: &str, more: &str| app.raw("127.0.0.1", &format!("{method} {path} HTTP/1.1\r\nOrigin: app://chat\r\n{more}\r\n"));
        let asks = "Access-Control-Request-Method: POST\r\nAccess-Control-Request-Headers: authorization, content-type\r\n";
        let right = format!("/{}/v1/chat/completions", app.key);
        let said = ask("OPTIONS", &right, asks);
        assert!(said.starts_with("HTTP/1.1 204 ") && allows(&said) && said.contains("Allow-Headers: *, Authorization\r\n") && said.ends_with("\r\n\r\n"), "{said}");
        assert!(allows(&ask("GET", &format!("/{}/v1/models", app.key), "")));
        let refused = ask("POST", &right, "");
        assert!(refused.starts_with("HTTP/1.1 400 ") && allows(&refused), "so the program can say why: {refused}");
        // Any other page learns nothing, not even with the key beside the address.
        let bearer = format!("Authorization: Bearer {}\r\n", app.key);
        for (method, path, more) in [("OPTIONS", "/v1/chat/completions", asks), ("OPTIONS", "/wrong/v1/models", asks), ("GET", "/", ""), ("GET", "/v1/models", &bearer), ("OPTIONS", "/v1/models", &bearer)] {
            let said = ask(method, path, more);
            assert!(!said.contains("Access-Control") && !said.starts_with("HTTP/1.1 204"), "{method} {path}: {said}");
        }
    }

    #[test]
    fn the_key_in_the_address_lets_in_and_never_comes_back() {
        let app = App::new("others-address");
        let get = |path: &str| app.raw("127.0.0.1", &format!("GET {path} HTTP/1.1\r\nHost: x\r\n\r\n"));
        for path in ["/v1/models", "//v1/models", "/wrong/v1/models", "/", "", "/é/v1/models", "/v1/models?key=KEY", "/v1/KEY/models", "/KEY", "/KEYx/v1/models"] {
            let said = get(&path.replace("KEY", &app.key));
            assert!(said.starts_with("HTTP/1.1 401 ") && !said.contains(MODEL) && !said.contains(&app.key), "{path}: {said}");
        }
        assert!(get(&format!("/{}/v1/models?client_version=1", app.key)).contains(r#""id":"own-model""#));

        // Every refusal is a 400: Codex shows the address with the others.
        let refused = |said: &str, why: &str| assert!(said.starts_with("HTTP/1.1 400 ") && said.contains(why) && !said.contains(&app.key), "{said}");
        refused(&get(&format!("/{}/v1/other", app.key)), "Nothing answers GET /v1/other here");
        let ask = |ollama_says: &'static str| {
            // With a key of its maker's beside it, as a program signed in there sends.
            let mut stream = app.connect("127.0.0.1").unwrap();
            stream.write_all(format!("POST /{}/v1/responses HTTP/1.1\r\nAuthorization: Bearer theirs\r\nContent-Length: 2\r\n\r\n{{}}", app.key).as_bytes()).unwrap();
            let Ok(Command::Answer(asked)) = app.commands.recv_timeout(Duration::from_secs(10)) else { panic!("it did not reach the agent") };
            answer(&ollama(vec![ollama_says]).0, asked, Search::default());
            rest_of(stream)
        };
        refused(&ask("HTTP/1.1 500 X\r\nContent-Length: 28\r\n\r\n{\"error\":\"the runner stopped\"}"), "the runner stopped");
        refused(&ask("HTTP/1.1 404 X\r\nContent-Type: application/json\r\nContent-Length: 12\r\n\r\n{\"no\":\"way\"}"), "{\"no\":\"way\"}");
        assert!(ask("HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: 2\r\n\r\n{}").starts_with("HTTP/1.1 200 "));
        app.others.status.lock().unwrap().models.clear();
        refused(&app.raw("127.0.0.1", &format!("POST /{}/v1/responses HTTP/1.1\r\nContent-Length: 2\r\n\r\n{{}}", app.key)), "is not ready");
    }

    #[test]
    fn a_model_this_computer_does_not_have_is_answered_by_its_own() {
        let app = App::new("others-model");
        let went_on = |body: &str| {
            let (_stream, asked) = app.asked(body);
            (asked.question.model.clone(), asked.question.body.clone(), asked.question.untold)
        };
        let own = |body: &str| (MODEL.to_string(), body.to_string(), Some(65536));
        assert_eq!(
            went_on(r#"{ "z": 12345678901234567890123, "model": "gpt-9", "stream":true, "a":[1, {"y":1,"b":2}]}"#),
            own(r#"{"model":"own-model","a":[1, {"y":1,"b":2}],"stream":true,"z":12345678901234567890123}"#)
        );
        // Never by one that Ollama would find elsewhere.
        for body in ["{}", r#"{"model":"own-model:cloud"}"#, r#"{"model":"own-model","model":"x:cloud"}"#, r#"{"model":["x:cloud"]}"#, r#"{"mod\u0065l":"x:cloud"}"#] {
            assert_eq!(went_on(body), own(r#"{"model":"own-model"}"#), "{body}");
        }
        // One that names a model of this computer has been told of it.
        assert_eq!(went_on(r#"{ "model": "other"}"#), ("other".into(), r#"{ "model": "other"}"#.into(), None));
    }

    #[test]
    fn a_program_that_does_not_know_the_window_is_told_when_little_room_is_left() {
        let end = |used: u64| format!("event: response.completed\ndata: {{\"response\":{{\"id\":\"r\",\"usage\":{{\"input_tokens\":{},\"output_tokens\":7,\"total_tokens\":{used}}}}}}}\n\n", used - 7);
        // However the pieces are cut.
        let pass = |text: &str, size: usize| {
            let mut f = Filling::new(65536);
            String::from_utf8(text.as_bytes().chunks(size).flat_map(|c| f.pass(c)).collect()).unwrap()
        };
        for size in [1, 7, 4096] {
            let room = format!("{SPOKEN}{}", end(49151));
            assert_eq!(pass(&room, size), room, "as it was written");
            let said = pass(&format!("{SPOKEN}{}", end(49152)), size);
            assert!(said.starts_with(SPOKEN) && said.ends_with("\n\n"), "{said}");
            let told: Value = serde_json::from_str(said.lines().last().filter(|l| !l.is_empty()).or(said.lines().rev().nth(1)).unwrap().strip_prefix("data:").unwrap()).unwrap();
            assert_eq!(told["response"], json!({"id": "r", "usage": {"input_tokens": FULL, "output_tokens": 7, "total_tokens": FULL + 7}}));
        }
        for odd in ["event: response.completed\ndata: {}\n\n", "event: response.completed\ndata: {\"response\":{\"usage\":null}}\n\n", "event: response.completed\r\ndata: x\r\n\r\n", "data: {\"response\":{\"usage\":{\"total_tokens\":99999}}}\n\n"] {
            assert_eq!(pass(odd, 5), odd);
        }

        // On the whole way through, and only for one who does not know.
        let app = App::new("others-filling");
        let answered = |untold| {
            let (stream, mut asked) = app.asked(&format!(r#"{{"model":"{MODEL}","stream":true}}"#));
            asked.question.untold = untold;
            answer(&ollama(vec![STREAM, SPOKEN, "event: response.completed\ndata: {\"response\":{\"usage\":{\"total_", "tokens\":60000,\"output_tokens\":5}}}\n\n"]).0, asked, Search::default());
            rest_of(stream)
        };
        let said = answered(Some(65536));
        assert!(said.contains(SPOKEN) && said.contains("2000005") && !said.contains("60000") && said.ends_with("\r\n0\r\n\r\n"), "{said:?}");
        let said = answered(None);
        assert!(said.contains("60000") || said.contains("tokens\":60000"), "{said:?}");
        assert!(!said.contains("2000005"), "{said:?}");
    }

    /// The answer in a chunked body, and whether it came to its end there.
    fn unchunked(said: &str) -> (String, bool) {
        let mut rest = said.split_once("\r\n\r\n").unwrap().1;
        let mut out = String::new();
        while let Some((size, after)) = rest.split_once("\r\n") {
            let size = usize::from_str_radix(size, 16).unwrap();
            if size == 0 {
                return (out, after == "\r\n");
            }
            out.push_str(&after[..size]);
            rest = &after[size + 2..];
        }
        (out, false)
    }

    #[test]
    fn a_line_longer_than_a_piece_and_a_last_one_without_an_end_come_through() {
        let app = App::new("others-long-line");
        let through = |pieces: &[&'static str]| {
            let (stream, mut asked) = app.asked(&format!(r#"{{"model":"{MODEL}","stream":true}}"#));
            asked.question.untold = Some(65536);
            answer(&ollama([&[STREAM], pieces].concat()).0, asked, Search::default());
            unchunked(&rest_of(stream))
        };
        // The second piece ends no line, and nor does the third.
        let long = ["event: response.output_item.done\ndata: {\"item\":\"a long", " file, its middle", " and more", " and its end\"}\n\n", ENDED];
        assert_eq!(through(&long), (long.concat(), true));
        let last = ["event: response.completed\ndata: {\"response\":{\"usage\":{\"total_tokens\":6,\"output_tokens\":5}}}"];
        assert_eq!(through(&last), (last.concat(), true));
        let (said, whole) = through(&["event: response.completed\ndata: {\"response\":{\"usage\":{\"total_tokens\":60000,\"output_tokens\":5}}}"]);
        assert!(whole && said.contains("2000005"), "{said}");
    }

    #[test]
    fn the_end_and_the_words_of_each_way_to_answer_are_known() {
        let hear = |text: &str| {
            let mut e = Events::default();
            // However it is cut into pieces.
            let spoke = text.as_bytes().chunks(3).fold(false, |s, c| e.hear(c) | s);
            (spoke, e.ended)
        };
        assert_eq!(hear(": here\n\n"), (false, false));
        assert_eq!(hear("event: response.in_progress\ndata: {}\n\n"), (false, false));
        assert_eq!(hear("event: ping\r\ndata: {}\r\n\r\n"), (false, false));
        assert_eq!(hear(SPOKEN), (true, false));
        assert_eq!(hear("data: {\"choices\":[]}\n\n"), (true, false));
        assert_eq!(hear("data: {\"choices\":[]}\n\ndata: [DONE]\n\n"), (true, true));
        for name in ["response.completed", "response.incomplete", "response.failed", "message_stop", "error"] {
            assert!(hear(&format!("event: {name}\ndata: {{}}\n\n")).1, "{name}");
        }
    }

    #[test]
    fn a_program_that_says_it_failed_is_told_from_one_that_finds_fault_with_the_request() {
        let failed = |text: &str| {
            let mut e = Events::default();
            for c in text.as_bytes().chunks(5) {
                e.hear(c);
            }
            e.failed
        };
        let long = "x".repeat(2000);
        assert!(failed("data: {\"error\": {\"message\": \"the engine stopped\", \"type\": \"server_error\"}}\n\ndata: [DONE]\n\n"));
        assert!(failed("data: {\"error\":\"plain\"}\n\n"));
        assert!(failed("event: error\ndata: {\"type\":\"error\",\"error\":{\"type\":\"api_error\",\"message\":\"x\"}}\n\n"));
        assert!(failed("event: response.failed\ndata: {\"response\":{\"error\":{\"message\":\"x\",\"type\":\"server_error\"}}}\n\n"));
        assert!(failed("event: response.failed\ndata: not to be read\n\n"));
        for fine in [
            format!("data: {{\"error\":{{\"message\":\"{long}\",\"type\":\"invalid_request_error\"}}}}\n\n"),
            "event: response.completed\ndata: {\"response\":{\"error\":null}}\n\n".into(),
            "data: {\"choices\":[{\"delta\":{\"content\":\"{\\\"error\\\":1}\"}}]}\n\n".into(),
        ] {
            assert!(!failed(&fine), "{fine}");
        }
    }

    #[test]
    fn a_tool_that_runs_on_its_makers_servers_is_left_out() {
        let read = |body: &str| Question::read(PATHS[1], body.into(), None, &[MODEL.into()], None).unwrap().body;
        let mine = r#"{"type":"function","name":"run","parameters":{"n":1.0}},{"name":"no type"},{"type":"namespace","name":"n","tools":[]}"#;
        assert_eq!(
            read(&format!(r#"{{"model":"{MODEL}","tools":[{mine},{{"type":"web_search"}},{{"type":"web_search_20250305","name":"w"}}],"tool_choice":"auto"}}"#)),
            format!(r#"{{"model":"{MODEL}","tool_choice":"auto","tools":[{mine}]}}"#)
        );
        assert_eq!(read(&format!(r#"{{"input":"x","model":"{MODEL}","tools":[{{"type":"web_search"}}],"tool_choice":{{"type":"web_search"}}}}"#)), format!(r#"{{"input":"x","model":"{MODEL}"}}"#));
        for same in [format!(r#"{{ "model":"{MODEL}", "tools":[{mine}] }}"#), format!(r#"{{"model":"{MODEL}","tools":[]}}"#), format!(r#"{{"model":"{MODEL}","tools":null}}"#)] {
            assert_eq!(read(&same), same, "nothing to leave out, so not a letter changed");
        }
    }

    #[test]
    fn settings_are_put_in_front_and_only_where_none_is_named() {
        let settings = [("top_k".to_string(), json!(20)), ("temperature".to_string(), json!(0.5))];
        assert_eq!(with_settings(r#" {"b": 1, "temperature":1 }"#, &settings), r#"{"top_k":20,"b": 1, "temperature":1 }"#);
        assert_eq!(with_settings(r#"{"b":1}"#, &[]), r#"{"b":1}"#);
        assert_eq!(with_settings("[]", &settings), "[]");
    }

    #[cfg(unix)]
    #[test]
    fn splash_answers_where_it_can_and_a_bad_request_is_not_its_failure() {
        let rig = crate::splash::tests::Rig::new("others").with_helper();
        let pass = |path: &str| {
            let turn: Arc<Turn> = Arc::default();
            let mut reply = rig.runners.pass(path, "known", r#"{"model":"known","messages":[{"role":"user","content":"hello"}]}"#, &turn).unwrap();
            let (code, with_splash) = (reply.status, turn.with_splash.load(Ordering::Relaxed));
            let mut said = String::new();
            let _ = reply.body.read_to_string(&mut said);
            (code, with_splash, said)
        };
        let (code, with_splash, said) = pass("/v1/chat/completions");
        assert!(code == 200 && with_splash && said.contains("from splash"), "{code} {said}");
        let sent = std::fs::read_to_string(rig.dir.join("requests")).unwrap();
        assert!(sent.contains(r#""top_k":20"#) && sent.contains(r#""temperature":1"#), "with the model's own settings: {sent}");

        rig.mode("refuse");
        for _ in 0..crate::splash::MAX_FAILURES {
            let (code, with_splash, said) = pass("/v1/chat/completions");
            assert!(code == 400 && with_splash && said.contains("exceeds the context window"), "{code} {said}");
        }
        assert_eq!(rig.splash().failures(), 0);
        rig.mode("die");
        assert!(pass("/v1/chat/completions").2.contains("from ollama"), "one that dies leaves it to Ollama");
        assert_eq!(rig.splash().failures(), 1);

        // One that fails within its answer: the asker is told, and it counts,
        // as in a site's job, until Splash rests.
        let app = App::new("others-splash");
        app.others.status.lock().unwrap().models = vec!["known".into()];
        let ask = || {
            let mut stream = app.connect("127.0.0.1").unwrap();
            let body = r#"{"model":"known","stream":true,"messages":[{"role":"user","content":"hello"}]}"#;
            stream.write_all(app.post("/v1/chat/completions", body).as_bytes()).unwrap();
            let Ok(Command::Answer(asked)) = app.commands.recv_timeout(Duration::from_secs(10)) else { panic!("it did not reach the agent") };
            answer(&rig.runners, asked, Search::default());
            rest_of(stream)
        };
        // Neither an answer in one piece that takes long nor one without an end
        // is its fault. It answers once before, so that it is running.
        rig.mode("");
        assert!(ask().contains("from splash"));
        assert_eq!(rig.splash().failures(), 0);
        rig.mode("silent");
        for (stream, silent, whole) in [(false, 300, 60_000), (true, 60_000, 300)] {
            let mut asking = app.connect("127.0.0.1").unwrap();
            let body = format!(r#"{{"model":"known","stream":{stream},"messages":[{{"role":"user","content":"hello"}}]}}"#);
            asking.write_all(app.post("/v1/chat/completions", &body).as_bytes()).unwrap();
            let Ok(Command::Answer(asked)) = app.commands.recv_timeout(Duration::from_secs(10)) else { panic!("it did not reach the agent") };
            answer_in(&rig.runners, asked, Duration::from_millis(silent), Duration::from_millis(whole));
            assert_eq!(rig.splash().failures(), 0, "stream {stream}");
        }
        rig.mode("cut");
        for failures in 1..=crate::splash::MAX_FAILURES {
            let said = ask();
            assert!(said.contains("the engine stopped") && said.ends_with("0\r\n\r\n"), "{said:?}");
            // The last of them starts its rest, and the count over.
            assert_eq!(rig.splash().failures(), failures % crate::splash::MAX_FAILURES);
        }
        assert!(ask().contains("from ollama"), "it rests");
    }

    #[test]
    fn a_new_address_and_a_stop_end_what_is_under_way() {
        let app = App::new("others-under-way");
        let (_program, asked) = app.asked("{}");
        assert!(!asked.gone());
        app.others.new_address().unwrap();
        assert!(asked.gone(), "asked at the old address");
        app.wait_open();
        let key = saved_key(&app.dir).unwrap();
        let mut stream = app.connect("127.0.0.1").unwrap();
        stream.write_all(format!("POST /{key}/v1/responses HTTP/1.1\r\nContent-Length: 2\r\n\r\n{{}}").as_bytes()).unwrap();
        let Ok(Command::Answer(asked)) = app.commands.recv_timeout(Duration::from_secs(10)) else { panic!("it did not reach the agent") };
        assert!(!asked.gone());
        app.others.switch_off().unwrap();
        assert!(asked.gone(), "asked before the stop");
    }

    #[test]
    fn a_damaged_file_lets_in_no_more_than_this_computer() {
        let dir = temp_dir("others-damaged");
        let others = Others::new(&dir, free_port(), first_status(), mpsc::channel().0);
        others.switch_on(false).unwrap();
        others.close();
        std::fs::write(dir.join(KEPT_FILE), "").unwrap();
        let again = Others::new(&dir, others.port, first_status(), mpsc::channel().0);
        assert!(!again.address().unwrap().unwrap().network);
        again.close();
        let _ = std::fs::remove_dir_all(&dir);
    }

    #[test]
    fn two_who_switch_it_on_at_once_leave_nothing_open_after_a_stop() {
        let dir = temp_dir("others-two");
        let others = Others::new(&dir, free_port(), first_status(), mpsc::channel().0);
        others.switch_on(false).unwrap();
        let open = || TcpStream::connect((Ipv4Addr::LOCALHOST, others.port)).is_ok();
        until("it does not listen", open);
        std::thread::scope(|s| {
            for _ in 0..2 {
                s.spawn(|| others.switch_on(true).unwrap());
            }
        });
        until("it does not listen", open);
        others.switch_off().unwrap();
        std::thread::sleep(RETRY_PORT_AFTER + Duration::from_millis(300));
        assert!(!open(), "the one nobody knows of still listens");
        let _ = std::fs::remove_dir_all(&dir);
    }
}
