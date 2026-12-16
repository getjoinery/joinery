//! Running a whole situation, and checking the two things that matter.
//!
//! A scenario is: some computers, some users doing things to files, a network
//! misbehaving, and processes dying at inconvenient moments. It ends by letting
//! everything settle and then asking two questions.
//!
//! **1. Did they converge?** Once the dust has settled, every device's disk and
//! the server agree about what exists and what is in it.
//!
//! **2. Was anything lost?** Every version that was ever committed is still
//! reachable — as the live file, as a version in the server's history, in a
//! trash, or as a conflict copy beside its winner.
//!
//! The second question is the one that actually matters. A sync engine that
//! fails to converge is annoying and visible; someone notices and complains. A
//! sync engine that loses a file is unforgivable and silent, and the person it
//! happens to finds out months later. So the mock server keeps every version it
//! has ever been given — it is the oracle, and it is why "was anything lost" is
//! a question with a checkable answer rather than a hope.
//!
//! ## Settling
//!
//! There is no "the sync is finished" event, so settling is a fixed point: run
//! passes until nothing changes for a whole round of every device, or give up
//! after a bound. Giving up is itself a finding — a client that never settles
//! is a client that never stops using the network.

use std::collections::{BTreeMap, HashMap};

use jd_core::execute::ExecEnv;
use jd_core::pass::run_pass;
use jd_core::reconcile::Context;
use jd_core::round::DeletePolicy;

use crate::clock::SimClock;
use crate::engine::{env, Device, SimVault};
use crate::rng::SimRng;
use crate::server::MockServer;
use crate::vfs::MemFs;

/// How many passes a device gets before a scenario calls it stuck. Generous:
/// a pass moves one round's worth of work, and a chaotic run legitimately needs
/// many of them because most attempts fail.
pub const MAX_PASSES: usize = 400;

/// What an ENCRYPTED world gets instead.
///
/// Every attempt at an encrypted upload re-encrypts the whole file and runs
/// init, chunks and completion again, so under identical faults it needs
/// materially more passes than the plaintext workload the budget above was
/// tuned for. Four hostile vault seeds out of four hundred were reported as
/// "never settled" on the smaller budget; all four settled on this one, with
/// every tree already in agreement and a single upload still retrying against
/// a transient network error.
///
/// That is the trap this constant exists to close: **running out of passes and
/// being wedged arrive as the same failure**, and telling them apart is the
/// first question worth asking about any of them. A seed that settles at a
/// larger budget was never stuck.
pub const MAX_PASSES_ENCRYPTED: usize = 2_000;

/// A situation: a server, a clock, and the computers attached to it.
pub struct World {
    /// Passes started on any device, in order (`MemFs::passes_now`).
    passes_started: std::sync::Arc<std::sync::atomic::AtomicI64>,
    /// Ask every pass for its trace (`jd_core::trace::PassTrace`), returned in
    /// its outcome. On when `JD_TRACE` is set, so a probe prints the same
    /// record a soak device writes; a test turns it on and off itself.
    pub trace_passes: std::sync::atomic::AtomicBool,
    /// How many passes [`World::settle`] gives the fleet before calling it
    /// stuck. `MAX_PASSES` by default; a vault world raises it to
    /// [`MAX_PASSES_ENCRYPTED`]. `SETTLE_PASSES` overrides either, which is how
    /// a "never settled" failure is told apart from a wedge in one command.
    pub settle_passes: usize,
    pub clock: SimClock,
    pub server: MockServer,
    pub devices: Vec<Device>,
    pub rng: SimRng,
    /// Every vault handed to a device in this world.
    ///
    /// Kept because the no-loss oracle needs it, not because any device does.
    /// The server stores ciphertext and the oracle counts plaintext hashes, so
    /// without a key the harness cannot tell "this version is safe on the
    /// server" from "this version is gone" — and it would answer "safe" to
    /// both, which is the failure mode that matters.
    pub vaults: Vec<SimVault>,
    /// Content the **user** destroyed while a pass was running.
    ///
    /// The custody check attributes everything that leaves a disk during a pass
    /// to the engine, and that is right exactly as long as the user only acts
    /// between passes. `user_saves_during_uploads` breaks that assumption on
    /// purpose — it is the whole point of it — so what it overwrites is
    /// recorded here and excluded from the check.
    ///
    /// This narrows the oracle by precisely one thing and it stays honest: an
    /// entry only lands here because the harness itself performed the write, so
    /// no removal the engine makes can ever reach it. A user who saves over
    /// their own unsynced draft has lost it in a real client too, and the
    /// engine did not do it.
    ///
    /// Cleared at the start of every pass, which is what keeps the exception
    /// the size of the problem. Left to accumulate it would go on excusing that
    /// hash for the rest of the run — including on another device, where the
    /// same content may still be sitting and the engine may yet lose it.
    destroyed_by_the_user: std::sync::Arc<std::sync::Mutex<std::collections::BTreeSet<String>>>,
    /// Content the user wrote **inside** a pass, in the window a download was
    /// landing in.
    ///
    /// The custody check cannot see these. It compares the disk before a pass
    /// with the disk after, and a file that is both written and built over
    /// within one pass was never in either snapshot -- so the one window where
    /// the engine can destroy the only copy of something is the one window the
    /// check is blind to. Recorded here so a scenario can demand them back.
    landing_saves: std::sync::Arc<std::sync::Mutex<std::collections::BTreeSet<String>>>,
    /// How many such saves have been made in total, across every pass.
    ///
    /// The set above is cleared each pass, so a scenario cannot use it to ask
    /// the question that keeps it honest: did the window ever actually open?
    landing_seen: std::sync::Arc<std::sync::Mutex<usize>>,
    /// Every file a pass left owned by no record, counted across the run
    /// (`files_nobody_owns`, `specs/drive_file_ownership.md` design 4).
    /// Counted, not asserted, until the count reads zero.
    ownership: std::sync::Arc<std::sync::Mutex<Ownership>>,
    /// How many name swaps actually fired mid-upload. A hunt that finds
    /// nothing proves nothing unless the disk really did move under the
    /// engine, so the count is readable rather than merely hoped for.
    swaps_seen: std::sync::Arc<std::sync::Mutex<usize>>,
    folder_renames_seen: std::sync::Arc<std::sync::Mutex<usize>>,
    /// How many times a device was power-cycled in this world.
    ///
    /// Counted so a sweep arm that kills can prove it killed. A knob that
    /// silently never fires makes the arm green for the wrong reason, and a
    /// suite that reports coverage it does not have is worse than one that
    /// reports none.
    power_cycles: std::sync::Arc<std::sync::Mutex<usize>>,
    /// One line per pass: which device ran, what it planned, what happened.
    ///
    /// The trace a seed leaves. Two runs of one seed must leave one trace, and
    /// [`World::journal`] is how a test asks; without it "the same seed" is a
    /// claim about the workload's dice, not about what the engine did with
    /// them.
    journal: std::sync::Arc<std::sync::Mutex<Vec<String>>>,
    /// Every pair of bodies a swap separated for ever, with the source of
    /// the swap.
    ///
    /// A swap destroys nothing: both bodies are still on the disk when it
    /// returns, standing at each other's names. From that instant the two
    /// belong to two DIFFERENT files, permanently, and any one server entity
    /// whose version history holds both was handed a stranger's bytes and
    /// recorded them as its own edit (Defect AI). The chain oracle reads this
    /// list; every swap the harness makes -- the chaos name-swapper here, the
    /// workload's slot swaps, rotations and folder trades -- records here.
    swap_pairs: std::sync::Arc<std::sync::Mutex<Vec<SwapPair>>>,
    sightings: std::sync::Mutex<HashMap<String, Sightings>>,
    /// Files the user carried from a plain folder into a vault folder, seen
    /// between two pass points (`note_carries`), and each device's last look.
    carries: std::sync::Mutex<Vec<Carry>>,
    carry_looks: std::sync::Mutex<HashMap<String, HashMap<(u64, u64), CarryLook>>>,
    /// How many of each device's user moves `note_carries` has read.
    carry_moves_read: std::sync::Mutex<HashMap<String, usize>>,
    unseen: std::sync::Mutex<Vec<UnseenReading>>,
    stick_readings: std::sync::Mutex<Vec<StickReading>>,
    stick_looks: std::sync::Mutex<HashMap<String, StickLooks>>,
    /// Per device, which server entity each of its files and directories
    /// was bound to at each pass point (`note_bindings`): what a delete of
    /// the user's there would reach.
    bindings: std::sync::Mutex<HashMap<String, Bindings>>,
}

/// One device's bindings over the run: per file (by soul) and per directory
/// (by birth), each change in the server ids its records bound it to, with
/// the pass point it was seen at -- the device's look, by its number, and
/// `vfs::user_acts_so_far` then. Pass points are ordered by their number:
/// their stamps tie once no act comes between them, and the stamps are drawn
/// from one counter for the whole process, so they tie or not as other worlds
/// in it happen to act.
#[derive(Default)]
struct Bindings {
    files: Timeline,
    dirs: Timeline,
    /// Every pass of the device, as (its start, its end): its scan read the
    /// disk at the start, and the bindings are taken at the end, whether or
    /// not one changed. An act of the user's between the two -- a chaos save
    /// or swap while the pass ran -- is one that scan never saw.
    looks: Vec<(u64, u64)>,
    /// The look each of this device's trashes was made in, by the trash's
    /// index on the server.
    trashed_in: HashMap<usize, usize>,
}

/// Per soul or birth, each change in what it is bound to: (the look, its
/// stamp, the server ids).
type Timeline = HashMap<u64, Vec<(usize, u64, std::collections::BTreeSet<i64>)>>;

impl Bindings {
    /// What `soul` was bound to at the last pass point before the act
    /// `order` -- what an act then reached.
    fn before(timeline: &Timeline, soul: u64, order: u64) -> Option<&std::collections::BTreeSet<i64>> {
        timeline.get(&soul)?.iter().rev().find(|(_, at, _)| *at <= order).map(|(_, _, ids)| ids)
    }

    /// What `soul` was bound to at the end of the device's look `look`.
    fn at_look(timeline: &Timeline, soul: u64, look: usize) -> Option<&std::collections::BTreeSet<i64>> {
        timeline.get(&soul)?.iter().rev().find(|(l, _, _)| *l <= look).map(|(_, _, ids)| ids)
    }

    fn note(timeline: &mut Timeline, now: HashMap<u64, std::collections::BTreeSet<i64>>, look: usize, at: u64) {
        for (soul, line) in timeline.iter_mut() {
            if !now.contains_key(soul) && line.last().is_some_and(|(_, _, ids)| !ids.is_empty()) {
                line.push((look, at, Default::default()));
            }
        }
        for (soul, ids) in now {
            let line = timeline.entry(soul).or_default();
            if line.last().map(|(_, _, last)| last) != Some(&ids) {
                line.push((look, at, ids));
            }
        }
    }
}

/// What the trash oracle found (`World::trashes_no_delete_reached`): every
/// server file in the trash at the end, sorted by the trash that took it.
#[derive(Debug, Default)]
pub struct TrashVerdict {
    pub judged: usize,
    /// Taken by a trash the harness made by hand: a person on the web.
    pub by_hand: usize,
    /// The trash's device's user deleted or renamed over a file or
    /// directory its records bound to what the trash named.
    pub removed: usize,
    /// The user carried the bound file or directory across a vault's edge
    /// -- into one, out of one, or between two -- and the engine bound it to
    /// an entity on the other side after: the conversion's trash of the
    /// plain copy, an undo's of the sealed one, or a move between vaults'.
    pub carried: usize,
    /// On a disk whose ids are no file's identity, the user both moved and
    /// rewrote the bound file before the trash: nothing the engine can go
    /// by -- path, bytes or id -- follows it, so to it the file was deleted
    /// and another made.
    pub unfollowable: usize,
    /// Of those, taken by a folder's trash no delete reached, but each one a
    /// file the trash's device had its own reason to trash.
    pub by_its_own: usize,
    pub unreached: Vec<String>,
}

/// Two bodies a swap separated, and which swap did it.
#[derive(Clone, Debug)]
pub struct SwapPair {
    pub a: Vec<u8>,
    pub b: Vec<u8>,
    /// `chaos`, `slots`, `rotation` or `folders`.
    pub source: &'static str,
    /// Either body stood under a directory the harness marked sealed when the
    /// swap was made. The chain oracle reads version blobs raw and the server
    /// holds ciphertext for these, so it can never match such a pair; the
    /// count says how much of the record it could judge.
    pub sealed: bool,
    /// The body that stood under a sealed directory and was sent to a path
    /// outside every sealed one by this swap: the user's own hand carrying a
    /// sealed file out of the vault. `None` when the swap stayed on one side
    /// of the edge. Read by the sealed oracle to say which leaks the workload
    /// moved out and which the engine published on its own.
    pub crossed_out: Option<Vec<u8>>,
    /// How many passes had started, on any device, when `crossed_out` was
    /// carried out (`MemFs::passes_now`). Compared with the pass in which an
    /// engine could first have known those bytes were sealed: a file carried
    /// out before that pass began is a plain file to every engine (owner
    /// decision Q4), whatever another file with the same bytes then showed a
    /// scan in a vault.
    pub crossed_out_at: Option<i64>,
    /// Where a chaos swap was made, which the ledger cannot say: it follows
    /// the workload's own hand by path, and this one is the harness's. Each
    /// body now stands in the directory the other stood in, whoever put the
    /// other there -- the user, or this device applying someone else's move.
    /// `None` for the workload's own swaps.
    pub stood_in: Option<StoodIn>,
    /// The server's last change id when the swap was made
    /// (`MockServer::latest_change_id`): every version with a change id no
    /// higher was on the server before the swap, so its body had been read
    /// before the two names were traded.
    pub server_change_at: i64,
    /// The device the swap was made on, by its index in the world, where the
    /// recorder knows it.
    pub device: Option<usize>,
}

/// A reading no scan of the device could have told from a save: a record
/// whose own file was destroyed between two of the device's pass points, and
/// which came out of the second bound to a file its scans had never seen --
/// or had seen only beside it, under another name, as the file of a record
/// never sent (the evidence a save by rename is read from). One scan cannot
/// tell a save from a rotation and a save made over the rotated file between
/// two scans; it shrinks only with observation finer than a scan. No body is
/// lost: the record's history holds both. The chain oracle excuses a pair
/// such a reading took, and only when the swap that separated the pair was
/// made in that same window (`excused_unseen`).
#[derive(Clone, Debug)]
pub struct UnseenReading {
    pub device: String,
    pub record: i64,
    /// The device, by its index in the world.
    pub device_index: usize,
    /// The record's own file before, and the one it was bound to after, by
    /// the disk's own id and birth.
    pub from: (u64, u64),
    pub to: (u64, u64),
    /// The bytes the record was bound to, and the bytes of the file it
    /// displaced (its own at the window's start).
    pub body: Vec<u8>,
    pub displaced: Vec<u8>,
    /// The pass points the window ran between (journal indices).
    pub window: (usize, usize),
    /// The swap pairs recorded in that window, by their index.
    pub pairs: std::ops::Range<usize>,
}

/// A save a stick read where its id could not tell it from a trade: a
/// `names_may_have_swapped` report on a FAT or exFAT disk whose ids break
/// ties (`jd_vfs::IdTieBreak`), with whether the file the record took at its
/// name had stood on the disk at any earlier pass point of that device. Only
/// a newcomer no pass could have seen leaves the two readings alike; one a
/// pass saw carries an id that tells them apart (`note_stick_readings`).
#[derive(Clone, Debug)]
pub struct StickReading {
    pub device_index: usize,
    pub record: i64,
    /// The two bodies reported, as the store keeps them (lower hash first).
    pub sha_a: String,
    pub sha_b: String,
    pub newcomer_seen: bool,
}

/// Per device, for `StickReading`: every file that stood on its disk at one
/// of its pass points, by its soul (`MemFs::soul_of`), and what has been read
/// already. By soul, not by the disk's id and birth: those are what the disk
/// shows, and a remount, a restore that renumbers every id, or a rewrite on a
/// volume whose id is the file's first cluster gives a file a pass saw a
/// number no pass saw.
#[derive(Default)]
struct StickLooks {
    stood: std::collections::HashSet<u64>,
    reports_read: std::collections::HashSet<(i64, String, String)>,
}

/// Per device, what its scans have seen, for `UnseenReading`. Files by the
/// disk's own id and birth: an id alone is reused once its file is gone, and
/// a volume with no births shows the engine 0 for every one.
#[derive(Default)]
struct Sightings {
    /// Every sighting of a file, as the own file of a record: was it a record
    /// never sent, and its path (`None` where the path could not be resolved,
    /// which is never beside anything).
    of: HashMap<(u64, u64), Vec<(bool, Option<String>)>>,
    /// Each file record's last live sighting: at the last pass point its own
    /// file stood on this disk, or earlier where it has held none since and
    /// nothing has bound it (`note_unseen_readings`).
    last: HashMap<i64, LastSeen>,
    /// Every path each record has been seen at.
    held: HashMap<i64, std::collections::HashSet<String>>,
    /// How many of the disk's landings have been read.
    landings_read: usize,
    /// Every file the engine laid on this disk.
    laid: std::collections::HashSet<(u64, u64)>,
    /// Where the journal and the swap record stood when the last pass ended:
    /// the start of the pass that runs next.
    noted: (usize, usize),
}

/// A file record's own file (by the disk's identity, and as the engine holds
/// it), path and bytes when last seen live, and where in the journal and the
/// swap record that was.
/// A file the user carried from a plain folder into a vault folder on one
/// device (`World::note_carries`): the server file its record was, and that
/// file's bytes then.
#[derive(Clone, Debug)]
pub struct Carry {
    pub device: String,
    pub device_index: usize,
    pub record: i64,
    pub sha: String,
    pub identity: (u64, u64),
}

/// One file at a pass point: in a vault folder or not, the live file record
/// that owns it, and that record's plain bytes on the server.
struct CarryLook {
    sealed: bool,
    record: Option<i64>,
    plain_sha: Option<String>,
}

struct LastSeen {
    own: (u64, u64),
    seen: jd_vfs::FileIdentity,
    path: String,
    bytes: Vec<u8>,
    at: usize,
    pairs: usize,
}

/// The device a chaos swap was made on (its index in the world) and the
/// directory each body stood in at that moment, by birth.
#[derive(Clone, Copy, Debug)]
pub struct StoodIn {
    pub device: usize,
    pub a: Option<u64>,
    pub b: Option<u64>,
}

/// The chaos name-swapper's hand: two files exchange names through a temp
/// name, the way a filesystem without an atomic swap forces every application
/// to do it -- the window where the first name holds nothing is the whole
/// point. Two different bodies are recorded as separated, with where each
/// stood.
fn swap_two_names(
    disk: &MemFs,
    device: usize,
    a: &str,
    b: &str,
    parked: &str,
    pairs: &std::sync::Mutex<Vec<SwapPair>>,
    server_change_at: i64,
) {
    if let (Some(ba), Some(bb)) = (disk.peek(a), disk.peek(b)) {
        if ba != bb {
            let (sa, sb) = (disk.under_sealed_dir(a), disk.under_sealed_dir(b));
            let crossed_out = match (sa, sb) {
                (true, false) => Some(ba.clone()),
                (false, true) => Some(bb.clone()),
                _ => None,
            };
            let dir = |p: &str| disk.birth_of(p.rsplit_once('/').map(|(d, _)| d).unwrap_or(""));
            let stood_in = Some(StoodIn { device, a: dir(a), b: dir(b) });
            let crossed_out_at = crossed_out.as_ref().and_then(|_| disk.passes_now());
            pairs.lock().unwrap().push(SwapPair {
                a: ba,
                b: bb,
                source: "chaos",
                sealed: sa || sb,
                crossed_out,
                crossed_out_at,
                stood_in,
                server_change_at,
                device: Some(device),
            });
        }
    }
    disk.user_trade_names(a, b, parked);
}

/// Which operating system's filesystem a device has.
///
/// The point of running these on Linux is that the rules are data, not
/// `#[cfg]`: a Windows-only bug is findable on the dev box, and a scenario can
/// put a Mac and a PC in one world and watch them disagree about whether two
/// files exist.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Platform {
    Linux,
    /// A modern Mac: case-insensitive, normalization-preserving.
    MacOs,
    /// A volume that decomposes — HFS+, or a network share. Kept as its own
    /// platform rather than folded into `MacOs`, because APFS has not
    /// decomposed since 2017 and pretending otherwise tests a filesystem
    /// nobody has.
    Decomposing,
    Windows,
}

impl World {
    pub fn new(seed: u64, device_names: &[&str]) -> World {
        let all: Vec<(&str, Platform)> =
            device_names.iter().map(|n| (*n, Platform::Linux)).collect();
        World::of(seed, &all)
    }

    /// A world whose devices run different operating systems.
    pub fn of(seed: u64, devices: &[(&str, Platform)]) -> World {
        let clock = SimClock::new();
        let server = MockServer::new(clock.clone());
        let passes_started = std::sync::Arc::new(std::sync::atomic::AtomicI64::new(0));
        let devices = devices
            .iter()
            .enumerate()
            .map(|(i, (name, platform))| {
                let seed = seed ^ ((i as u64 + 1) << 8);
                let fs = match platform {
                    Platform::Linux => MemFs::linux(clock.clone()),
                    Platform::MacOs => MemFs::macos(clock.clone()),
                    Platform::Decomposing => MemFs::hfs_plus(clock.clone()),
                    Platform::Windows => MemFs::windows(clock.clone()),
                };
                let changes = server.clone();
                fs.set_change_clock(crate::vfs::ChangeClock(std::sync::Arc::new(move || changes.latest_change_id())));
                let passes = passes_started.clone();
                fs.set_pass_clock(crate::vfs::ChangeClock(std::sync::Arc::new(move || {
                    passes.load(std::sync::atomic::Ordering::SeqCst)
                })));
                Device::new(name, &server, clock.clone(), seed).with_fs(fs)
            })
            .collect();
        World {
            passes_started,
            trace_passes: std::sync::atomic::AtomicBool::new(std::env::var("JD_TRACE").is_ok()),
            settle_passes: std::env::var("SETTLE_PASSES")
                .ok()
                .and_then(|v| v.parse().ok())
                .unwrap_or(MAX_PASSES),
            clock,
            server,
            devices,
            rng: SimRng::new(seed),
            vaults: Vec::new(),
            destroyed_by_the_user: Default::default(),
            landing_saves: Default::default(),
            landing_seen: Default::default(),
            swaps_seen: Default::default(),
            folder_renames_seen: Default::default(),
            power_cycles: Default::default(),
            ownership: Default::default(),
            journal: Default::default(),
            swap_pairs: Default::default(),
            sightings: Default::default(),
            carries: Default::default(),
            carry_looks: Default::default(),
            carry_moves_read: Default::default(),
            unseen: Default::default(),
            stick_readings: Default::default(),
            stick_looks: Default::default(),
            bindings: Default::default(),
        }
    }

    /// Reinstall a device's client on the same disk: a fresh state store, the
    /// sync folder as it was. What a reinstall, a wiped store or a new
    /// enrollment on the same machine looks like to the engine -- it knows
    /// nothing it agreed before, and nothing it minted before is its own.
    pub fn reinstall(&mut self, device_name: &str) {
        let device = self
            .devices
            .iter_mut()
            .find(|d| d.name == device_name)
            .unwrap_or_else(|| panic!("no device called {device_name}"));
        device.store = jd_core::store::Store::open_in_memory().expect("in-memory store");
    }

    /// Link one device with encrypted folders enabled.
    ///
    /// Per device, not per world, because that asymmetry is the interesting
    /// case: one laptop can read the encrypted folder and another cannot, and
    /// they have to sync everything else without either of them getting it
    /// wrong.
    ///
    /// The server learns it too, as the approval records the scopes a device
    /// was handed: after a rotation, giving a device the new key is what
    /// linking it again does.
    pub fn give_vault(&mut self, device_name: &str, vault: &SimVault) {
        self.devices
            .iter_mut()
            .find(|d| d.name == device_name)
            .unwrap_or_else(|| panic!("no device called {device_name}"))
            .set_vault(vault);
        self.server.hand_vault_to(device_name);
        if !self
            .vaults
            .iter()
            .any(|v| v.public_key_b64 == vault.public_key_b64)
        {
            self.vaults.push(vault.clone());
        }
    }

    /// Lock one device's vault: the key is gone until `give_vault` again.
    pub fn lock_vault(&mut self, device_name: &str) {
        self.devices
            .iter_mut()
            .find(|d| d.name == device_name)
            .unwrap_or_else(|| panic!("no device called {device_name}"))
            .lock_vault();
    }

    pub fn device(&self, name: &str) -> &Device {
        self.devices
            .iter()
            .find(|d| d.name == name)
            .unwrap_or_else(|| panic!("no device called {name}"))
    }

    /// Let the user carry on working while the fleet syncs.
    ///
    /// Every scenario until now moved the disk only *between* passes, which
    /// quietly assumed the one thing no client may assume: that a file holds
    /// still while it is being uploaded. It does not. Applications save by
    /// writing a temp file and renaming it over the original, so the path a
    /// client is streaming from can acquire new bytes and a new inode partway
    /// through — and an autosave on a timer makes that likely rather than rare.
    ///
    /// Arming this rewrites one file, on one device, each time an upload
    /// reaches completion: the instant the bytes belong to the server and the
    /// answer has not come back. Which file is chosen from everything on that
    /// disk, so most of the time it is a bystander and some of the time it is
    /// the file going up, which is the case worth reaching.
    ///
    /// `one_in` sets the rate — 1 fires on every completion, 4 on roughly a
    /// quarter of them. Deterministic from the world's seed like everything
    /// else, so a run that finds something replays.
    ///
    /// `budget` is how many saves the user has in them before they go to lunch,
    /// and it is not a convenience. Settling is a fixed point, and a user who
    /// never stops typing has not found a bug by preventing one — every upload
    /// would create the next edit, forever, which is a livelock the harness
    /// built rather than one the client has. The budget is what makes "and then
    /// it went quiet" a question with an answer.
    pub fn user_saves_during_uploads(&mut self, one_in: u64, budget: u64) {
        let disks: Vec<MemFs> = self.devices.iter().map(|d| d.fs.clone()).collect();
        let rng = std::sync::Arc::new(std::sync::Mutex::new(SimRng::new(
            self.rng.next_u64() ^ 0x5a5e_d17e,
        )));
        let destroyed = self.destroyed_by_the_user.clone();
        let mut round: u64 = 0;
        self.server.while_completing_an_upload(move || {
            if round >= budget {
                return;
            }
            let mut rng = rng.lock().unwrap();
            if one_in > 1 && rng.below(one_in) != 0 {
                return;
            }
            let disk = &disks[rng.below(disks.len() as u64) as usize];
            // Files only. `all_paths` lists directories too, and writing bytes
            // over one turns a folder into a file — something no user can do
            // and no filesystem will allow, so the engine below is entitled to
            // assume it never happens. Left in, it is the harness inventing a
            // world rather than simulating one.
            let files: Vec<(String, Vec<u8>)> = disk
                .all_paths()
                .into_iter()
                .filter_map(|p| disk.peek(&p).map(|bytes| (p, bytes)))
                .collect();
            if files.is_empty() {
                return;
            }
            round += 1;
            let (path, gone) = &files[rng.below(files.len() as u64) as usize];
            // Declared before it happens, because the custody check reads
            // everything that leaves a disk mid-pass as the engine's doing.
            // This is the user's doing, and saying so is what keeps the check
            // strict about the removals it is actually there to catch.
            destroyed.lock().unwrap().insert(crate::sha256_hex(gone));
            disk.user_write(path, format!("saved again while syncing, {round}").as_bytes());
        });
    }

    /// The user rearranges *names* mid-upload, rather than rewriting bytes.
    ///
    /// `user_saves_during_uploads` above covers the application that saves over
    /// a file while it is going up. This is the other half, and the soak rig
    /// reaches it constantly: a rotation, a slot swap, a Save As that shuffles
    /// two names — nothing is written and nothing is destroyed, two files
    /// simply exchange places while the engine is mid-pass.
    ///
    /// It is a harder input than a save, because a swap hands each file the
    /// other one's inode and the other one's mtime. The engine sees neither an
    /// edit nor a fresh file: it sees a rename cycle, arriving half-observed,
    /// with every fingerprint it had cached now pointing at the wrong content.
    ///
    /// Nothing may go missing, and that is a sharper claim here than anywhere
    /// else in the harness. A save legitimately destroys what it overwrote, so
    /// the content it replaced has to be excused. A swap destroys nothing —
    /// both bodies are still on the disk when it returns — so every content
    /// that was committed before it is still owed afterwards, with no excuses
    /// to make. Anything the engine drops is a loss with nowhere to hide.
    pub fn user_rearranges_names_during_uploads(&mut self, one_in: u64, budget: u64) {
        let disks: Vec<MemFs> = self.devices.iter().map(|d| d.fs.clone()).collect();
        let rng = std::sync::Arc::new(std::sync::Mutex::new(SimRng::new(
            self.rng.next_u64() ^ 0x5a1d_5eed,
        )));
        let seen = self.swaps_seen.clone();
        let pairs = self.swap_pairs.clone();
        let server = self.server.clone();
        let mut round: u64 = 0;
        self.server.while_completing_an_upload(move || {
            if round >= budget {
                return;
            }
            let mut rng = rng.lock().unwrap();
            if one_in > 1 && rng.below(one_in) != 0 {
                return;
            }
            let device = rng.below(disks.len() as u64) as usize;
            let disk = &disks[device];
            // Files only, for the reason the save hook gives: renaming a
            // directory over a file is not something a user can do, and the
            // engine is entitled to assume the harness will not invent it.
            let files: Vec<String> = disk
                .all_paths()
                .into_iter()
                .filter(|p| disk.peek(p).is_some())
                .collect();
            if files.len() < 2 {
                return;
            }
            let a = &files[rng.below(files.len() as u64) as usize];
            let b = &files[rng.below(files.len() as u64) as usize];
            if a == b {
                return;
            }
            round += 1;
            let (a, b) = (a.clone(), b.clone());
            swap_two_names(disk, device, &a, &b, &format!(".swap-{round}.tmp"), &pairs, server.latest_change_id());
            *seen.lock().unwrap() += 1;
        });
    }

    /// One chaos name swap on this device now, by the same hand and with the
    /// same record as the mid-upload swapper: for pins of the oracles that
    /// read that record.
    pub fn swap_names_by_chaos(&self, device_name: &str, a: &str, b: &str) {
        let device = self
            .devices
            .iter()
            .position(|d| d.name == device_name)
            .unwrap_or_else(|| panic!("no device called {device_name}"));
        swap_two_names(&self.devices[device].fs, device, a, b, ".swap-pin.tmp", &self.swap_pairs, self.server.latest_change_id());
        *self.swaps_seen.lock().unwrap() += 1;
    }

    /// The user saves the very file a download is landing on, in the window
    /// between the engine clearing the path and the file arriving there.
    ///
    /// `OsVfs` names this window in the comment on its own refusal -- "between
    /// that check and this rename the user can save a file, and under a storm
    /// they do" -- and until now nothing could reach it. The guard that closes
    /// it is the reason a download does not land on a file nobody has seen, so
    /// the guard needs a scenario that actually tests it.
    ///
    /// What the custody check then enforces is the half that matters: the bytes
    /// the user just wrote are NOT ledgered, so if the engine puts the download
    /// on top of them they vanish during the pass and the check says so. The
    /// content they replaced IS ledgered, because destroying that was the
    /// user's own doing.
    /// Move a folder's name on the SERVER in the instant a device is creating
    /// that folder on its disk.
    ///
    /// The soak rig does this constantly and the simulator never has: one
    /// machine renames a folder while another is still materialising it, so the
    /// name the second one is building arrives already superseded. Run 209 ended
    /// with two folders recorded `synced` under the server's exact name with no
    /// directory on disk, and every server-side file beneath them unreachable,
    /// while convergence passed and both devices reported themselves quiet.
    ///
    /// The rename goes through the ordinary `drive_rename` action, so the server
    /// answers exactly as it would for any other client.
    pub fn a_folder_is_renamed_while_a_device_creates_it(&mut self, one_in: u64, budget: u64) {
        let seed = self.rng.next_u64() ^ 0xf01d_5eed;
        let seen = self.folder_renames_seen.clone();
        for (i, device) in self.devices.iter().enumerate() {
            let server = self.server.clone();
            let seen = seen.clone();
            let rng = std::sync::Arc::new(std::sync::Mutex::new(SimRng::new(
                seed ^ (i as u64).wrapping_mul(0x9e37_79b9),
            )));
            let mut round: u64 = 0;
            device.fs.while_creating_a_dir(move |target| {
                if round >= budget {
                    return;
                }
                let mut rng = rng.lock().unwrap();
                if one_in > 1 && rng.below(one_in) != 0 {
                    return;
                }
                let Some(rel) = jd_vfs::relative_to(std::path::Path::new("/sync"), target) else {
                    return;
                };
                // The folder this disk is building, as the server currently
                // names it. Absent means the server has already moved on, which
                // is its own interesting state and not one to force.
                let Some(id) = server.folder_id_at(&rel) else {
                    return;
                };
                round += 1;
                let leaf = rel.rsplit('/').next().unwrap_or("folder").to_string();
                let renamed = format!("{leaf} ({round})");
                let _ = server.action(
                    "drive_rename",
                    &serde_json::json!({ "folder_id": id, "name": renamed }),
                );
                *seen.lock().unwrap() += 1;
            });
        }
    }

    pub fn user_saves_while_downloads_land(&mut self, one_in: u64, budget: u64) {
        let destroyed = self.destroyed_by_the_user.clone();
        let landing = self.landing_saves.clone();
        let seen = self.landing_seen.clone();
        let seed = self.rng.next_u64() ^ 0x100d_5a7e;
        for (i, device) in self.devices.iter().enumerate() {
            let disk = device.fs.clone();
            let name = device.name.clone();
            let destroyed = destroyed.clone();
            let landed = landing.clone();
            let seen = seen.clone();
            let rng = std::sync::Arc::new(std::sync::Mutex::new(SimRng::new(
                seed ^ (i as u64).wrapping_mul(0x9e37_79b9),
            )));
            let mut round: u64 = 0;
            device.fs.while_a_download_lands(move |target| {
                if round >= budget {
                    return;
                }
                let mut rng = rng.lock().unwrap();
                if one_in > 1 && rng.below(one_in) != 0 {
                    return;
                }
                // The path the engine is landing on, as this disk names it.
                let Some(rel) = jd_vfs::relative_to(std::path::Path::new("/sync"), target) else {
                    return;
                };
                // Deliberately NOT restricted to paths that still hold a file.
                // The engine has usually just moved the old one out of the way,
                // so by the time it commits the path is empty -- and that is
                // precisely the case worth testing, because a commit with no
                // agreement onto an occupied path is the one the guard refuses.
                // Requiring a file here fired the knob only on the branch that
                // was already safe, and the test passed with the guard removed.
                round += 1;
                if let Some(gone) = disk.peek(&rel) {
                    destroyed.lock().unwrap().insert(crate::sha256_hex(&gone));
                }
                // Named for the device as well as the round: each disk counts
                // its own rounds, and two disks writing the same bytes would
                // give one body two origins, which is what the sealed and
                // chain oracles must never be handed.
                let saved =
                    format!("saved while a download was landing, {round} on {name}").into_bytes();
                landed.lock().unwrap().insert(crate::sha256_hex(&saved));
                *seen.lock().unwrap() += 1;
                disk.user_write_at_the_engines_name(&rel, &saved);
            });
        }
    }

    /// How many times the user has saved into a download's landing window.
    ///
    /// Whether each one survived is settled per pass, in `attempt_pass`, where
    /// the engine's removals can still be told apart from the user's. This
    /// exists so a scenario can assert the window opened at all -- a test that
    /// never enters it would otherwise pass for the wrong reason.
    pub fn saves_made_while_downloads_landed(&self) -> usize {
        *self.landing_seen.lock().unwrap()
    }

    /// How many mid-upload name swaps `user_rearranges_names_during_uploads`
    /// actually performed.
    /// What `files_nobody_owns` found after every pass of the run.
    pub fn ownership(&self) -> Ownership {
        self.ownership.lock().unwrap().clone()
    }

    pub fn swaps_made_during_uploads(&self) -> usize {
        *self.swaps_seen.lock().unwrap()
    }

    /// How many folders `a_folder_is_renamed_while_a_device_creates_it`
    /// actually moved. A dial that never fired makes every green meaningless.
    pub fn folder_renames_during_creation(&self) -> usize {
        *self.folder_renames_seen.lock().unwrap()
    }

    /// One pass on one device, with custody checked around it.
    ///
    /// This is where the no-loss invariant is actually enforced, and it is
    /// enforced continuously rather than at the end. Anything that was on this
    /// disk when the pass began and is not on it when the pass ends was removed
    /// **by the engine**, and must therefore still be reachable somewhere: the
    /// server, another device, a trash, a conflict copy.
    ///
    /// Checking it here rather than at the end of a scenario is what makes it
    /// mean something. A user overwriting their own file between passes is not
    /// a loss and never registers as one, because the snapshot is taken after
    /// they did it. What is left is exactly the engine's own removals.
    pub fn pass(&self, device: &Device) -> jd_core::pass::PassOutcome {
        self.attempt_pass(device).unwrap_or_default()
    }

    /// The same pass, with the failure still attached.
    ///
    /// Settling needs the difference and nothing else does. A pass that could
    /// not reach the server produces the same empty outcome as a pass that
    /// found nothing to do, and an empty outcome reports itself quiet — so two
    /// unlucky rounds in a row on a hostile network made the harness announce
    /// that everything had converged while a device was still a change behind.
    /// Three seeds sat in the ignored list for that, described as a naming race
    /// they had nothing to do with.
    ///
    /// The real client does not make this mistake — it records the error as a
    /// blocker — which is the argument for the harness not making it either.
    fn attempt_pass(
        &self,
        device: &Device,
    ) -> Result<jd_core::pass::PassOutcome, jd_core::execute::ExecError> {
        let before = held_by(device);
        let started = crate::vfs::user_acts_so_far();
        self.destroyed_by_the_user.lock().unwrap().clear();
        self.landing_saves.lock().unwrap().clear();
        let outcome = self.run_pass_on(device);
        self.journal.lock().unwrap().push(match &outcome {
            Ok(o) => format!("{} plan={:?} exec={:?}", device.name, o.round.plan, o.exec),
            Err(e) => format!("{} failed={e:?}", device.name),
        });
        let after = held_by(device);
        self.note_unseen_readings(device);
        self.note_stick_readings(device);
        self.note_carries(device);
        self.note_bindings(device, started);
        let by_the_user = self.destroyed_by_the_user.lock().unwrap().clone();
        for hash in &before {
            if after.contains(hash) || by_the_user.contains(hash) {
                continue;
            }
            assert!(
                locate(self, hash).is_some(),
                "{} removed content during a pass and it is now nowhere a person could look ({})",
                device.name,
                &hash[..12]
            );
        }

        // What the user saved into a landing window during THIS pass. The two
        // snapshots above cannot see these at all: written and built over
        // inside one pass, they are in neither, which leaves the one window
        // where the engine can destroy the only copy of something as the one
        // window the custody check was blind to.
        //
        // Checked here for the same reason everything else is: inside a single
        // pass, the user wrote it and only the engine can have taken it away.
        let landed = self.landing_saves.lock().unwrap().clone();
        // A pass that failed before its scan has seen nothing new; a file the
        // rig saved at a new path after the pass's walk has not been seen yet.
        if outcome.is_ok() {
            let unowned = files_nobody_owns(device, &landed);
            self.ownership.lock().unwrap().add(&device.name, unowned);
        }
        for hash in &landed {
            // Still here, or the user themselves wrote over it -- the other
            // chaos knob picks paths at random and can land on this one, and
            // what it overwrites is the user's to overwrite. Reading that as
            // the engine's doing blamed the client for the harness's own
            // second actor, on six seeds out of six thousand.
            if after.contains(hash) || by_the_user.contains(hash) {
                continue;
            }
            assert!(
                locate(self, hash).is_some(),
                "{} built over a file the user saved while a download was landing, \
                 and it is now nowhere a person could look ({})",
                device.name,
                &hash[..12]
            );
        }
        outcome
    }

    fn run_pass_on(
        &self,
        device: &Device,
    ) -> Result<jd_core::pass::PassOutcome, jd_core::execute::ExecError> {
        let ctx = Context {
            date: "2026-07-31".into(),
            device_name: device.name.clone(),
            conflict_suffix: 1,
            // From the device's own disk, not a constant. A scenario that gives
            // one device a Windows filesystem and another a Linux one is
            // testing exactly the disagreement this field exists for, and a
            // hardcoded personality here would quietly erase it.
            personality: jd_vfs::Vfs::personality(&device.fs),
            trace: self.trace_passes.load(std::sync::atomic::Ordering::Relaxed),
        };
        let now = device.now();
        let e: ExecEnv = env(device, &now);
        let mut keys = device.key_source();
        // What the records already place in a vault, and (below) what this
        // pass's walk lists in one (owner decision Q4).
        // Everything this pass earns is stamped as of its start (a5's Q1
        // ruling): a plaintext version the pass itself sends after its walk
        // listed the bytes in a vault is later than the stamp, and fires.
        let as_of = self.server.latest_change_id();
        self.passes_started.fetch_add(1, std::sync::atomic::Ordering::SeqCst);
        device.fs.take_listed_in_a_vault();
        device.fs.know_sealed(recorded_in_a_vault(device, as_of, as_of).into_iter().map(|(h, n, _)| (h, n)), as_of);
        // What the daemon does before a pass on a volume with no file ids:
        // every path the watcher reported loses its cached hash, and all of
        // them do when it lost track (`specs/drive_weak_volume_identity.md`,
        // B7).
        if jd_vfs::Vfs::personality(&device.fs).positional_file_ids {
            let touched = device.fs.take_touched();
            // And, as it does, a new mount session when it lost track.
            if touched.is_none() {
                device.store.bump_mount_session().unwrap();
            }
            device.store.forget_path_hashes(touched.as_deref()).unwrap();
        }
        // The pass can be stopped dead part-way through, which is what a real
        // kill does and what nothing here could stage before. Only the death is
        // caught: an assertion that fires inside a pass is a finding, and
        // swallowing it would be the harness hiding the thing it exists to
        // show, so anything else is re-raised exactly as it was.
        let outcome = std::panic::catch_unwind(std::panic::AssertUnwindSafe(|| {
            run_pass(&e, &ctx, DeletePolicy::Guard, &mut keys)
        }));
        // What a record held at the walk is known as of the pass's start;
        // what stands on the disk now, if the walk did not read it, only as
        // of now -- a trade landing mid-pass put it there after the pass's
        // own sends (kill2 75123).
        let after = self.server.latest_change_id();
        for (h, n, at) in recorded_in_a_vault(device, as_of, after) {
            device.fs.know_sealed([(h, n)], at);
        }
        match outcome {
            Ok(o) => {
                // The scan ran to the end of a pass that completed: what its
                // walk listed in a vault, as it listed it, each listing as of
                // the moment it was made.
                for (h, n, at) in device.fs.take_listed_in_a_vault() {
                    device.fs.know_sealed([(h, n)], at.map_or(as_of, |at| at.max(as_of)));
                }
                o
            }
            Err(payload) => {
                let died = payload
                    .downcast_ref::<String>()
                    .map(|m| m.as_str() == crate::net::DIED)
                    .unwrap_or(false);
                if !died {
                    std::panic::resume_unwind(payload);
                }
                // The machine comes back up. Nothing is marked in flight here
                // and that is the point: the executor already recorded the one
                // op it was really running, which is exactly what a kill leaves
                // and what the between-passes kill has to approximate.
                *self.power_cycles.lock().unwrap() += 1;
                device.fs.lose_watch();
                let now = device.now();
                let e = env(device, &now);
                let _ = jd_core::execute::recover(&e);
                // A pass that died is NOT a quiet pass, and the default outcome
                // is quiet -- empty plan, nothing attempted, nothing deferred.
                // Reported that way, a device could die during the very round
                // that settling was waiting on and the fleet would be declared
                // finished on the strength of it. The op it was part-way
                // through is going back on the queue, so say so.
                let mut cut_short = jd_core::pass::PassOutcome::default();
                cut_short.exec.retrying = 1;
                Ok(cut_short)
            }
        }
    }

    /// Cut the power on a device, then bring it back.
    ///
    /// A kill is not a network fault and does not behave like one. The disk and
    /// the journal survive it; everything the process was holding does not, and
    /// the work it was part-way through is left recorded as in flight with no
    /// way to know how far it got. Coming back means asking the server, which
    /// is what `recover` is for.
    ///
    /// Every op the device holds is marked in flight rather than the one that
    /// was really running, because the harness cannot know which that was and
    /// the conservative direction is the safe one: an op that had not started
    /// is asked about and found not done, which is where it already was.
    ///
    /// Worth having as something a scenario can do at any moment rather than a
    /// story one test tells. The soak rig kills a device twice a campaign, and
    /// every unexplained loss it has found landed on the device it killed --
    /// while nothing in the sweeps ever died at all.
    ///
    /// What this does not reach: the pass itself always finishes first, so the
    /// death lands between passes and no reconcile decision is ever lost
    /// half-written. A real kill can arrive inside one. Killing mid-pass needs
    /// a hook inside `run_pass`, and until there is one, a seed that survives
    /// this has been asked the easier of the two questions.
    pub fn power_cycle(&self, device: &Device) {
        // Nothing watches the disk while the engine is down.
        device.fs.lose_watch();
        for op in device.store.queued_ops().unwrap() {
            device
                .store
                .set_op_state(op.op_id, jd_core::store::OpState::InFlight)
                .unwrap();
        }
        let now = device.now();
        let e = env(device, &now);
        // A recovery that cannot reach the server is not a harness failure, and
        // unwrapping here made it one. The daemon records a blocker and carries
        // on, so this does the same -- a machine that comes back up while the
        // network is still down is an ordinary morning, not an impossible one.
        let _ = jd_core::execute::recover(&e);
        *self.power_cycles.lock().unwrap() += 1;
    }

    /// Two bodies a swap is about to separate, on the named device where the
    /// caller knows it. Recorded only when they differ: equal bodies are not
    /// separated by exchanging their names.
    pub fn record_swap_pair(&self, a: &[u8], b: &[u8], source: &'static str, sealed: bool, on: Option<&str>) {
        if a != b {
            let device = on.and_then(|name| self.devices.iter().position(|d| d.name == name));
            self.swap_pairs.lock().unwrap().push(SwapPair {
                a: a.to_vec(),
                b: b.to_vec(),
                source,
                sealed,
                crossed_out: None,
                crossed_out_at: None,
                stood_in: None,
                server_change_at: self.server.latest_change_id(),
                device,
            });
        }
    }

    /// Every pair of bodies a swap separated in this world, in order.
    pub fn swap_pairs(&self) -> Vec<SwapPair> {
        self.swap_pairs.lock().unwrap().clone()
    }

    /// Every save a stick read beside a report of it (`StickReading`).
    pub fn stick_readings(&self) -> Vec<StickReading> {
        self.stick_readings.lock().unwrap().clone()
    }

    /// Every reading no scan could have told from a save (`UnseenReading`).
    pub fn unseen_readings(&self) -> Vec<UnseenReading> {
        self.unseen.lock().unwrap().clone()
    }

    /// At a pass point of this device: which server entity each file and
    /// directory on its disk is bound to now -- a file by the disk's id for
    /// a record's own file, where the engine is shown one, or else by the
    /// path a record places it at; a directory by the path a folder record
    /// places it at. Read by `trashes_no_delete_reached`: a delete of the user's
    /// reaches what its file or directory was bound to when the engine last
    /// looked.
    fn note_bindings(&self, device: &Device, started: u64) {
        let at = crate::vfs::user_acts_so_far();
        let entries = device.store.every_entry().unwrap();
        let souls = device.fs.souls();
        let by_id: HashMap<u64, u64> = souls
            .iter()
            .filter_map(|(path, soul)| device.fs.file_id_of(path).map(|id| (id, *soul)))
            .collect();
        let stable = jd_vfs::Vfs::personality(&device.fs).stable_file_identity;
        let sha_of: HashMap<u64, String> = souls
            .iter()
            .filter_map(|(path, soul)| device.fs.peek(path).map(|b| (*soul, crate::sha256_hex(&b))))
            .collect();
        let mut by_sha: HashMap<&str, Vec<u64>> = HashMap::new();
        for (soul, sha) in &sha_of {
            by_sha.entry(sha.as_str()).or_default().push(*soul);
        }
        let mut files: HashMap<u64, std::collections::BTreeSet<i64>> = HashMap::new();
        let mut dirs: HashMap<u64, std::collections::BTreeSet<i64>> = HashMap::new();
        for e in entries.iter().filter(|e| !e.id.is_provisional() && e.id.server_id > 0 && !e.remote_deleted) {
            match e.id.entity_type {
                // One file per record: its own file by the disk's id where
                // that id is the file's identity to the engine and the file
                // still stands; else the file at the path the record places
                // it at, if it holds the bytes the record agreed on; else the
                // one file anywhere that does; else the file at its path.
                // Both at once, a swap across a vault's edge binds each of
                // two files to both records, and a conversion reads as a
                // sealed file all along; by path alone, a swap made while the
                // record's first upload completed binds it to the other file
                // (plain2 75291 on FAT). By id where the engine takes ids only
                // as a tie-break (births hidden), a file moved and rewritten
                // stays bound through a look that could not follow it (kill2
                // 75101 hidden).
                jd_core::EntityType::File => {
                    let by_own_id = e
                        .own_file
                        .filter(|o| o.file_id != 0 && stable)
                        .and_then(|o| by_id.get(&o.file_id))
                        .copied();
                    let soul = by_own_id.or_else(|| {
                        let name = e.effective_local_name().to_string();
                        let path = match e.local_placement().parent {
                            None => Some(name),
                            Some(id) => local_path_of_folder(device, id).map(|d| format!("{d}/{name}")),
                        };
                        let at_path = path.and_then(|p| device.fs.soul_of(&p));
                        let Some(agreed) = e.synced_content.as_ref().map(|c| c.sha256.as_str()) else { return at_path };
                        if at_path.is_some_and(|s| sha_of.get(&s).map(String::as_str) == Some(agreed)) {
                            return at_path;
                        }
                        match by_sha.get(agreed).map(Vec::as_slice) {
                            Some([only]) => Some(*only),
                            _ => at_path,
                        }
                    });
                    if let Some(soul) = soul {
                        files.entry(soul).or_default().insert(e.id.server_id);
                    }
                }
                jd_core::EntityType::Folder => {
                    if let Some(birth) = local_path_of_folder(device, e.id.server_id).and_then(|p| device.fs.dir_birth_at(&p)) {
                        dirs.entry(birth).or_default().insert(e.id.server_id);
                    }
                }
            }
        }
        let mut all = self.bindings.lock().unwrap();
        let mine = all.entry(device.name.clone()).or_default();
        let look = mine.looks.len();
        Bindings::note(&mut mine.files, files, look, at);
        Bindings::note(&mut mine.dirs, dirs, look, at);
        mine.looks.push((started, at));
        // This device's trashes made since its last look were made in this
        // one: a device calls the server only inside a pass.
        for (i, c) in self.server.trash_calls().iter().enumerate() {
            if c.caller.as_deref() == Some(device.name.as_str()) {
                mine.trashed_in.entry(i).or_insert(look);
            }
        }
    }

    /// Every server file in the trash at the end of the run, judged by the
    /// trash that took it: a trash goes only where a delete reached
    /// (`TrashVerdict`). A trash a device sent is reached when, before it,
    /// that device's user deleted -- or renamed something over -- a file or
    /// directory its records bound to what the trash named at the last pass
    /// point before the act. So a file deleted by hand, a folder deleted
    /// with what is in it, and a sealed file held outside its vault and
    /// deleted there (owner decision D1) all reach; a file the engine took
    /// off the disk itself, and then read as deleted, does not. What a
    /// folder's cascade took is judged by the folder's trash. Excused
    /// besides: the harness's own hand (a person on the web), a file the
    /// user carried across a vault's edge (`TrashVerdict::carried`) and a
    /// file no engine on a disk of weak identity could follow
    /// (`TrashVerdict::unfollowable`).
    ///
    /// Blind spots, recorded rather than closed. A delete reaches every later
    /// trash of the same server id: a file restored after its trash and
    /// trashed again with no new delete would pass, and nothing here restores
    /// (the excuse must be spent at the next look that binds the id to a
    /// file still standing, once something does). A record whose own file
    /// left for an engine reason is bound to the one file anywhere holding
    /// its agreed bytes, so a later delete of that file excuses the record's
    /// trash -- after a loss the content oracles catch. A folder is bound by
    /// its path alone, so a vault's directory standing at a plain folder's
    /// path is bound to both, and is no carry: it crossed no vault's edge.
    /// The unfollowable window opens when a pass starts, a little before
    /// its scan reads the disk, so an act in that gap counts as unseen:
    /// wider than the truth, in the direction of excusing.
    pub fn trashes_no_delete_reached(&self) -> TrashVerdict {
        let mut verdict = TrashVerdict::default();
        let calls = self.server.trash_calls();
        let files = self.server.files();
        let folders = self.server.folders();
        let sealed_file = |id: i64| files.iter().any(|f| f.id == id && f.encrypted);
        let sealed_folder = |id: i64| folders.iter().any(|f| f.id == id && f.encrypted);
        let bindings = self.bindings.lock().unwrap();
        // Each trash judged once, however much it took.
        let mut judged_calls: HashMap<usize, Result<&'static str, String>> = HashMap::new();
        for f in files.iter().filter(|f| f.trashed) {
            verdict.judged += 1;
            let Some(i) = calls.iter().rposition(|c| c.took.contains(&("file", f.id))) else {
                verdict.unreached.push(format!("file {} went to the trash by no trash this server answered", f.id));
                continue;
            };
            let c = &calls[i];
            let mut outcome = judged_calls
                .entry(i)
                .or_insert_with(|| self.trash_reached(&bindings, c, i, c.entity_type, c.id, &sealed_file, &sealed_folder))
                .clone();
            // A file a folder's unreached trash took, which the device that
            // sent it had its own reason to trash: deleted, converted or
            // unfollowable there before the call. The folder's misjudgment
            // cost this file nothing (plat3 95595: a file carried into the
            // vault and sent up sealed, its plain copy taken by a folder
            // trash before its own came).
            if outcome.is_err() && c.entity_type == "folder" {
                if let Ok(own) = self.trash_reached(&bindings, c, i, "file", f.id, &sealed_file, &sealed_folder) {
                    verdict.by_its_own += 1;
                    outcome = Ok(own);
                }
            }
            match outcome {
                Ok("by_hand") => verdict.by_hand += 1,
                Ok("removed") => verdict.removed += 1,
                Ok("carried") => verdict.carried += 1,
                Ok("unfollowable") => verdict.unfollowable += 1,
                Ok(_) => unreachable!(),
                Err(why) => {
                    // Where its bytes still stand: the difference between a
                    // file sent again under a new id and one now only in a
                    // trash. A sealed file's are ciphertext, and not looked
                    // for.
                    let live = if f.encrypted {
                        "sealed, not looked for".to_string()
                    } else {
                        let on_server: Vec<i64> = files.iter().filter(|g| !g.trashed && g.sha256 == f.sha256).map(|g| g.id).collect();
                        let on_disks: Vec<String> = self
                            .devices
                            .iter()
                            .flat_map(|d| {
                                disk_tree(d).into_iter().filter(|(_, h)| h.as_deref() == Some(f.sha256.as_str())).map(move |(p, _)| format!("{}:{p}", d.name))
                            })
                            .collect();
                        format!("server {on_server:?}, disks {on_disks:?}")
                    };
                    verdict.unreached.push(format!("file {}: {why}; its bytes live: {live}", f.id))
                }
            }
        }
        verdict
    }

    /// Whether a delete reached `entity` (of `entity_type`, `id`), judged for
    /// the trash `c`: its caller and its moment. See
    /// `trashes_no_delete_reached`.
    fn trash_reached(
        &self,
        bindings: &HashMap<String, Bindings>,
        c: &crate::server::TrashCall,
        call: usize,
        entity_type: &str,
        id: i64,
        sealed_file: &dyn Fn(i64) -> bool,
        sealed_folder: &dyn Fn(i64) -> bool,
    ) -> Result<&'static str, String> {
        let Some(device_name) = c.caller.as_deref() else { return Ok("by_hand") };
        let Some(device) = self.devices.iter().find(|d| d.name == device_name) else {
            return Err(format!("{} {} trashed by {device_name}, a device this world does not hold", entity_type, id));
        };
        let empty = Bindings::default();
        let mine = bindings.get(device_name).unwrap_or(&empty);
        // The look the trash was made in; the looks before it are the ones
        // the engine decided it from.
        let made_in = mine.trashed_in.get(&call).copied().unwrap_or(mine.looks.len());
        let (timeline, sealed): (_, &dyn Fn(i64) -> bool) =
            if entity_type == "folder" { (&mine.dirs, sealed_folder) } else { (&mine.files, sealed_file) };
        let (destroyed_files, destroyed_dirs) = device.fs.user_destroyed();
        let destroyed = if entity_type == "folder" { destroyed_dirs } else { destroyed_files };
        let reached = |soul: u64, order: u64| Bindings::before(timeline, soul, order).is_some_and(|ids| ids.contains(&id));
        if destroyed.iter().any(|(soul, order)| *order < c.order && reached(*soul, *order)) {
            return Ok("removed");
        }
        let moves = device.fs.user_carried();
        let dir = entity_type == "folder";
        // Carried across a vault's edge by the user's hand, and sent again
        // on the other side: into a vault (a conversion -- the plain copy
        // goes once the sealed one is up), out of one before it was settled
        // there (an undo -- the plain file is the plain file again), or from
        // one vault into another (sent again there, the first copy trashed).
        // A file or directory bound to this entity at a look before the one
        // the trash was made in, moved by the user across the edge from the
        // side this entity stands on, is bound at a later look to another
        // entity of the side it went to -- sealed in a vault, plain outside
        // -- and no longer to this one. From the side this one stands on:
        // a carry excuses the copy it left behind, never a copy made on the
        // far side later (a sealed copy the engine sends again under a new
        // id is no carry of the user's, however long ago the file came in). The move can come
        // before the binding: a file carried in while its first upload
        // completes is bound to its plain record only at the pass point
        // after. Not a held file: carried out of its vault it stays bound to
        // its own sealed record. Not anything the engine's own hand carried,
        // nor a vault's own directory moved with its vault: no edge crossed.
        // Later by the timeline's own order, not its stamps: once the user
        // stops acting every pass point bears one stamp (plat3 75533).
        // Into a vault, still bound to this one beside its sealed claimant is
        // enough: that is the conversion on its way, the plain copy held until
        // its trash lands, and the file may leave the disk in the very pass the
        // trash does (a park for a name it cannot hold, plat3 75676) before
        // any look sees it bound to the sealed copy alone.
        let carried = timeline.iter().any(|(soul, line)| {
            let Some(first) = line.iter().position(|(look, _, ids)| *look < made_in && ids.contains(&id)) else {
                return false;
            };
            moves.iter().filter(|m| m.soul == *soul && m.dir == dir && m.crossed() && m.order < c.order && m.from_vault.is_some() == sealed(id)).any(|m| {
                let converting = m.from_vault.is_none() && m.to_vault.is_some();
                line[first + 1..].iter().any(|(_, at, ids)| {
                    *at > m.order
                        && (converting || !ids.contains(&id))
                        && ids.iter().any(|other| *other != id && sealed(*other) == m.to_vault.is_some())
                })
            })
        });
        if carried {
            return Ok("carried");
        }
        // Where the disk's ids are no file's identity -- positions on
        // a FAT disk, or ids with no birth, which the engine takes
        // only as a tie-break -- a file the user moved and rewrote
        // between two looks leaves the engine nothing to follow.
        if !dir && !jd_vfs::Vfs::personality(&device.fs).stable_file_identity {
            let writes = device.fs.user_writes();
            // Each file bound to this one after the engine's last
            // look before the trash: moved, and rewritten, since that
            // look's scan read the disk -- its start, since what the
            // user did while it ran is past what it saw. A move one
            // look saw and a rewrite the next saw, the engine saw
            // apart, and could follow.
            let unfollowable = timeline.keys().any(|soul| {
                let Some(since) = mine
                    .looks
                    .iter()
                    .enumerate()
                    .rev()
                    .find(|(look, _)| *look < made_in && Bindings::at_look(timeline, *soul, *look).is_some_and(|ids| ids.contains(&id)))
                    .map(|(_, (start, _))| start)
                else {
                    return false;
                };
                let moved = moves.iter().any(|m| m.soul == *soul && !m.dir && m.order >= *since && m.order < c.order);
                let rewrote = writes.iter().any(|w| w.soul == *soul && w.order >= *since && w.order < c.order);
                moved && rewrote
            });
            if unfollowable {
                return Ok("unfollowable");
            }
        }
        // In soul order: a map's own order differs from one process to the
        // next, and a seed's fire must read the same every run.
        let mut bound: Vec<(u64, String)> = timeline
            .iter()
            .filter(|(_, line)| line.iter().any(|(_, _, ids)| ids.contains(&id)))
            .map(|(soul, line)| {
                let spans: Vec<String> = line.iter().map(|(_, at, ids)| format!("@{at}{ids:?}")).collect();
                let gone = if dir { "" } else if device.fs.engine_trashed().iter().any(|(s, _)| s == soul) { " engine-trashed" } else { "" };
                (*soul, format!("{soul}{gone}:{}", spans.join(",")))
            })
            .collect();
        bound.sort();
        let bound: Vec<String> = bound.into_iter().map(|(_, line)| line).collect();
        Err(format!(
            "{} {}{} trashed by {device_name} @{} (took {}), no delete of its user's reached it; bound=[{}]",
            entity_type,
            id,
            if sealed(id) { " (sealed)" } else { "" },
            c.order,
            c.took.len(),
            bound.join("; ")
        ))
    }

    /// Every file the user carried into a vault folder (`note_carries`).
    pub fn carries(&self) -> Vec<Carry> {
        self.carries.lock().unwrap().clone()
    }

    /// At a pass point of this device: every file standing in a vault folder
    /// now that stood in a plain one at the last pass point, by the disk's own
    /// identity -- the user carried it in; nothing the engine does takes a
    /// plain file into a vault. Kept with the server file its record was
    /// then, and that file's bytes: the conversion trashes that copy once the
    /// sealed one lands. A file the user carried back out of every vault by a
    /// later pass point had its carry undone, and the carry is dropped. Only
    /// where the engine is shown the disk's own id; on a disk whose ids are
    /// positions it knows a file by its bytes, and this is blind there.
    fn note_carries(&self, device: &Device) {
        let Some(index) = self.devices.iter().position(|d| d.name == device.name) else { return };
        let entries = device.store.every_entry().unwrap();
        let files = self.server.files();
        let mut now: HashMap<(u64, u64), CarryLook> = HashMap::new();
        for path in device.fs.all_paths() {
            let Some(identity) = device.fs.true_identity_of(&path) else { continue };
            let record = entries
                .iter()
                .filter(|e| e.id.entity_type == jd_core::EntityType::File && !e.id.is_provisional() && !e.remote_deleted)
                .find(|e| e.own_file.is_some_and(|o| o.file_id != 0 && o.file_id == identity.0))
                .map(|e| e.id.server_id);
            let plain_sha = record.and_then(|id| files.iter().find(|f| f.id == id && !f.trashed && !f.encrypted)).map(|f| f.sha256.clone());
            now.insert(identity, CarryLook { sealed: device.fs.under_sealed_dir(&path), record, plain_sha });
        }
        let moved_by_the_user: std::collections::HashSet<(u64, u64)> = {
            let mut read = self.carry_moves_read.lock().unwrap();
            let from = read.get(&device.name).copied().unwrap_or(0);
            let (moved, all) = device.fs.user_moved_since(from);
            read.insert(device.name.clone(), all);
            moved.into_iter().collect()
        };
        let mut looks = self.carry_looks.lock().unwrap();
        if let Some(before) = looks.get(&device.name) {
            for (identity, look) in &now {
                let Some(was) = before.get(identity) else { continue };
                // Carried back out of every vault by the user: the carry is
                // undone, and the plain copy is theirs again -- whatever the
                // file is called or becomes after. Not by the engine: a file
                // it set aside or rescued out of a vault is still the
                // conversion's, and its plain copy is still judged.
                if was.sealed && !look.sealed && moved_by_the_user.contains(identity) {
                    self.carries.lock().unwrap().retain(|c| !(c.device_index == index && c.identity == *identity));
                    continue;
                }
                if !look.sealed || was.sealed {
                    continue;
                }
                if let (Some(record), Some(sha)) = (was.record, was.plain_sha.clone()) {
                    self.carries.lock().unwrap().push(Carry {
                        device: device.name.clone(),
                        device_index: index,
                        record,
                        sha,
                        identity: *identity,
                    });
                }
            }
        }
        looks.insert(device.name.clone(), now);
    }

    /// At a pass point, on a disk whose ids break ties: each swap report new
    /// since the last, with whether the file now at its record's name stood
    /// on the disk at an earlier pass point (`StickReading`). Where that file
    /// cannot be found by the reported bytes at the record's name it counts
    /// as seen: nothing is excused on a guess.
    fn note_stick_readings(&self, device: &Device) {
        let p = jd_vfs::Vfs::personality(&device.fs);
        if !p.positional_file_ids || p.id_tie_break == jd_vfs::IdTieBreak::None {
            return;
        }
        let Some(index) = self.devices.iter().position(|d| d.name == device.name) else { return };
        let mut all = self.stick_looks.lock().unwrap();
        let mine = all.entry(device.name.clone()).or_default();
        let entries = device.store.every_entry().unwrap();
        for (record, a, b) in device.store.swap_reports().unwrap() {
            if !mine.reports_read.insert((record, a.clone(), b.clone())) {
                continue;
            }
            let newcomer = entries
                .iter()
                .find(|e| e.id.entity_type == jd_core::EntityType::File && e.id.server_id == record)
                .and_then(|e| {
                    let name = e.effective_local_name().to_string();
                    match e.local_placement().parent {
                        None => Some(name),
                        Some(id) => local_path_of_folder(device, id).map(|d| format!("{d}/{name}")),
                    }
                })
                .filter(|path| device.fs.peek(path).is_some_and(|bytes| {
                    let sha = crate::sha256_hex(&bytes);
                    sha == a || sha == b
                }))
                .and_then(|path| device.fs.soul_of(&path));
            let newcomer_seen = newcomer.is_none_or(|soul| mine.stood.contains(&soul));
            self.stick_readings.lock().unwrap().push(StickReading { device_index: index, record, sha_a: a, sha_b: b, newcomer_seen });
        }
        mine.stood.extend(device.fs.souls().into_values());
    }

    /// At a pass point of this device: which records were bound, since each
    /// was last seen holding its own file, to a file its scans had not seen
    /// except beside them, with their own file destroyed; then what its scans
    /// have now seen.
    ///
    /// A record's last live sighting -- its own file standing at the record's
    /// own path -- stands until the record is seen so again. A pass point at
    /// which its own file is gone, or stands where the record has not followed
    /// it, ends nothing, so the reading that follows is judged against the
    /// file it held when last seen, over the window since (kill2 75157: the
    /// record held no file for two pass points before a scan bound it to
    /// another; kill2 75302: a pass that died before its scan left the record
    /// behind its swapped file). Only while the record lives: one deleted or
    /// gone is dropped.
    ///
    /// Files are keyed by the disk's id and birth -- an id alone is reused once
    /// its file is gone -- except on a disk whose births are names (local
    /// NTFS): there a name taken again hands its birth to the next file, so a
    /// swap gives both files new births, while a freed id comes back with its
    /// sequence raised and never repeats (`MemFs::ids_alone_name_files`). The
    /// id alone is the key there, at every use below (kill2 75302: the swap
    /// re-birthed the record's own file and its reading was never seen as
    /// one).
    fn note_unseen_readings(&self, device: &Device) {
        let at = self.journal.lock().unwrap().len();
        let pairs_now = self.swap_pairs.lock().unwrap().len();
        let Some(index) = self.devices.iter().position(|d| d.name == device.name) else { return };
        let id_only = device.fs.ids_alone_name_files();
        // Where an id and its birth can name two files, and the id alone does
        // not either, nothing can be said of what this device's scans saw,
        // and nothing is excused.
        if !id_only && !device.fs.identity_is_unique() {
            return;
        }
        let key = |id: u64, birth: u64| -> (u64, u64) { if id_only { (id, 0) } else { (id, birth) } };
        let entries = device.store.every_entry().unwrap();
        let path_of = |e: &jd_core::model::Entry| -> Option<String> {
            let name = e.effective_local_name().to_string();
            match e.local_placement().parent {
                None => Some(name),
                Some(id) => local_path_of_folder(device, id).map(|d| format!("{d}/{name}")),
            }
        };
        let live = device.fs.true_identities();
        // A record's own file by the disk's identity for it: the file standing
        // on this disk under that id now.
        let owned: Vec<(i64, (u64, u64), jd_vfs::FileIdentity, Option<String>, bool, bool)> = entries
            .iter()
            .filter(|e| e.id.entity_type == jd_core::EntityType::File)
            .filter_map(|e| {
                let own = e.own_file.filter(|o| o.file_id != 0)?;
                let birth = *live.get(&own.file_id)?;
                Some((e.id.server_id, key(own.file_id, birth), own, path_of(e), e.id.is_provisional(), e.remote_deleted))
            })
            .collect();
        let now: HashMap<i64, ((u64, u64), jd_vfs::FileIdentity, String)> = owned
            .iter()
            .filter(|(_, _, _, path, _, deleted)| path.is_some() && !deleted)
            .map(|(r, own, seen, path, _, _)| (*r, (*own, *seen, path.clone().unwrap())))
            .collect();
        let on_disk: std::collections::HashSet<(u64, u64)> = live.iter().map(|(id, b)| key(*id, *b)).collect();
        let folder = |p: &str| p.rsplit_once('/').map(|(d, _)| d.to_string()).unwrap_or_default();
        let mut all = self.sightings.lock().unwrap();
        let mine = all.entry(device.name.clone()).or_default();
        // What the engine itself laid is never a scan's reading.
        let laid = device.fs.landed_since(mine.landings_read);
        mine.landings_read += laid.len();
        mine.laid.extend(laid.into_iter().map(|(id, b)| key(id, b)));
        for (record, (to, seen_to, path)) in &now {
            let Some(last) = mine.last.get(record) else { continue };
            let (from, seen_from, was_at, displaced) = (&last.own, &last.seen, &last.path, &last.bytes);
            // A reading is the engine binding the record to another file: the
            // identity it holds changed, not only the disk's under an id it
            // reused while the engine was shown nothing to tell them apart.
            if from == to || seen_from == seen_to || on_disk.contains(from) || mine.laid.contains(to) {
                continue;
            }
            let held = mine.held.get(record);
            let beside_only = mine.of.get(to).is_none_or(|seen| {
                seen.iter().all(|(never_sent, p)| {
                    *never_sent
                        && p.as_deref().is_some_and(|p| folder(p) == folder(was_at) && held.is_none_or(|h| !h.contains(p)))
                })
            });
            if !beside_only {
                continue;
            }
            // The bytes of the file it was bound to, found by that file's own
            // identity: its path can hold another file by now, a swap made
            // while the pass ran having carried the bound file away (hostile2
            // 94649, read against the wrong bytes and so never excused).
            let bound = device
                .fs
                .all_paths()
                .into_iter()
                .find(|p| device.fs.true_identity_of(p).is_some_and(|(id, birth)| key(id, birth) == *to));
            if let Some(body) = bound.as_deref().or(Some(path.as_str())).and_then(|p| device.fs.peek(p)) {
                self.unseen.lock().unwrap().push(UnseenReading {
                    device: device.name.clone(),
                    device_index: index,
                    record: *record,
                    from: *from,
                    to: *to,
                    body,
                    displaced: displaced.clone(),
                    window: (last.at, at),
                    pairs: last.pairs..pairs_now,
                });
            }
        }
        for (_, own, _, path, never_sent, _) in &owned {
            mine.of.entry(*own).or_default().push((*never_sent, path.clone()));
        }
        for (record, (_, _, path)) in &now {
            mine.held.entry(*record).or_default().insert(path.clone());
        }
        // A record seen live AT ITS OWN PATH starts again from here: its own
        // file stands where the record says, the state a scan that took in
        // the disk leaves. Any other record still living keeps its last such
        // sighting -- its own file gone, or standing somewhere the record has
        // not followed it to, which is a disk no scan has read yet (a pass
        // that died before its scan, kill2 75302).
        let living: std::collections::HashSet<i64> = entries
            .iter()
            .filter(|e| e.id.entity_type == jd_core::EntityType::File && !e.remote_deleted)
            .map(|e| e.id.server_id)
            .collect();
        let at_home = |own: &(u64, u64), path: &str| device.fs.true_identity_of(path).is_some_and(|(id, b)| key(id, b) == *own);
        // A record first bound in this pass whose own file a swap made while
        // the pass ran carried off its path has no sighting at home: its
        // binding is the start of its window all the same, from the start of
        // this pass, with the bytes of the file it is bound to. Waiting for a
        // sighting at home, a reading of a file no scan saw, its own file
        // destroyed in between, was never noted, and a swap made in the pass
        // that first bound it went unexcused (plat3 95631).
        let (at_start, pairs_start) = mine.noted;
        let mut first_bound: HashMap<i64, LastSeen> = HashMap::new();
        for (r, (own, seen, path)) in &now {
            if mine.last.contains_key(r) || at_home(own, path) {
                continue;
            }
            let Some(bound) = device.fs.all_paths().into_iter().find(|p| device.fs.true_identity_of(p).is_some_and(|(id, b)| key(id, b) == *own)) else {
                continue;
            };
            let bytes = device.fs.peek(&bound).unwrap_or_default();
            first_bound.insert(*r, LastSeen { own: *own, seen: *seen, path: path.clone(), bytes, at: at_start, pairs: pairs_start });
        }
        let mut next: HashMap<i64, LastSeen> = now
            .into_iter()
            .filter(|(_, (own, _, path))| at_home(own, path))
            .map(|(r, (own, seen, path))| {
                let bytes = device.fs.peek(&path).unwrap_or_default();
                (r, LastSeen { own, seen, path, bytes, at, pairs: pairs_now })
            })
            .collect();
        for (r, l) in mine.last.drain() {
            if !next.contains_key(&r) && living.contains(&r) {
                next.insert(r, l);
            }
        }
        for (r, l) in first_bound {
            next.entry(r).or_insert(l);
        }
        mine.last = next;
        mine.noted = (at, pairs_now);
    }

    /// Every pass this world has run, in order, as the plan it made and the
    /// report it gave.
    pub fn journal(&self) -> Vec<String> {
        self.journal.lock().unwrap().clone()
    }

    /// How many times a device died and came back here.
    pub fn power_cycles(&self) -> usize {
        *self.power_cycles.lock().unwrap()
    }

    /// Run passes on every device until nothing changes any more.
    ///
    /// Returns how many rounds it took, or `None` if it never settled — which
    /// is a failure worth reporting rather than a timeout to shrug at.
    pub fn settle(&self) -> Option<usize> {
        let mut quiet_rounds = 0;
        for round in 1..=self.settle_passes {
            let mut any_work = false;
            for device in &self.devices {
                // Time moves between passes so backoffs elapse. Without this a
                // scenario with any retry in it would deadlock against its own
                // exponential backoff and look like a convergence failure.
                self.clock.advance_secs(20 * 60);
                // A pass that failed is not a quiet one. It is a device that
                // has not been able to look, and calling that settled is how a
                // world converges on paper while a file is still missing.
                match self.attempt_pass(device) {
                    Ok(outcome) if outcome.quiet() => {}
                    _ => any_work = true,
                }
            }
            if any_work {
                quiet_rounds = 0;
            } else {
                quiet_rounds += 1;
                // Two quiet rounds, because one device can go quiet while
                // another is still pushing work that will wake it again.
                if quiet_rounds >= 2 {
                    return Some(round);
                }
            }
        }
        None
    }
}

// ---------------------------------------------------------------------------
// Invariant 1: convergence
// ---------------------------------------------------------------------------

/// Every content hash currently on a device's disk.
fn held_by(device: &Device) -> Vec<String> {
    device
        .fs
        .all_paths()
        .iter()
        .filter_map(|p| device.fs.peek(p))
        .map(|b| crate::sha256_hex(&b))
        .collect()
}

/// What is actually on a device's disk: path → content hash (`None` for a
/// folder). Conflict copies are included — they are real files a user can see.
pub fn disk_tree(device: &Device) -> BTreeMap<String, Option<String>> {
    let mut out = BTreeMap::new();
    for path in device.fs.all_paths() {
        // Per COMPONENT. `is_internal` on the whole path only ever matched a
        // root-level name, so a lingering scratch file at the root was invisible
        // to the oracle while the identical file one folder down failed
        // convergence -- blindness that varied with depth. The sibling filter a
        // few hundred lines below already splits on '/'; this one did not.
        if path.is_empty() || path.split('/').any(jd_vfs::is_internal) {
            continue;
        }
        let hash = device.fs.peek(&path).map(|b| crate::sha256_hex(&b));
        // Composed only where the volume decomposed it in the first place, and
        // therefore only where the engine itself works in the composed spelling.
        // Reading the raw stored keys on such a volume would report it as
        // diverging from the server over a file both of them hold correctly.
        //
        // Composing everywhere is the opposite error and the more expensive one:
        // it makes a device holding a decomposed name look like it holds the
        // composed one, which is precisely the disagreement between the disk and
        // the engine's record that wedges a real client. The harness would
        // report convergence while the client renamed the file at the server
        // forever.
        let path = if jd_vfs::Vfs::personality(&device.fs).decomposes_unicode {
            jd_vfs::nfc(&path)
        } else {
            path
        };
        out.insert(path, hash);
    }
    out
}

/// The server's live tree in the same shape.
///
/// The SERVER's own view: an encrypted file appears here under the opaque title
/// it stores, with the hash of its ciphertext. That is the right answer for
/// anything asking what the server knows -- and the wrong one for anything
/// comparing it with a disk, which is what [`owner_view_of_the_server`] is for.
pub fn server_tree(server: &MockServer) -> BTreeMap<String, Option<String>> {
    server.tree()
}

/// The server's live tree as the holder of the vault key sees it.
///
/// Inside a vault the two sides of every comparison are in different languages.
/// The server stores `enc-<content id>` where the user sees `budget.xlsx`, and
/// the hash it answers with is of ciphertext that changes on every encryption
/// while the plaintext underneath does not. Comparing those directly reports
/// every encrypted file as missing from the disk AND present on the server, so
/// a convergence check run over a vault fails identically whether the engine is
/// perfect or broken -- which is to say it checks nothing.
///
/// So this translates: for each encrypted file, open its grant with a key this
/// world holds, read the real name out of the metadata blob, and decrypt the
/// current version to get a hash in the same domain as the disk's.
///
/// A file no key here opens is deliberately left under its stored name, so it
/// shows up as an unexplained `enc-...` entry the disks do not have rather than
/// quietly disappearing from the comparison. A vault whose key is gone is a
/// loss, and the check should say so rather than excuse it.
pub fn owner_view_of_the_server(world: &World) -> BTreeMap<String, Option<String>> {
    let mut out = server_tree(&world.server);
    for f in world.server.vault_files() {
        let Some((name, hash)) = open_as_the_owner(world, &f) else {
            continue;
        };
        let stored = join_path(&f.folder_path, &f.placeholder);
        out.remove(&stored);
        // Two vault files CAN decrypt to one path -- see
        // `vault_names_the_server_cannot_tell_apart` -- and this map cannot
        // hold both. Whichever lands last wins, so the view alone must never be
        // used to decide anything; the collision is reported separately, first,
        // and by name.
        out.insert(join_path(&f.folder_path, &name), hash);
    }
    out
}

/// Real names the server is holding twice in one folder.
///
/// Outside a vault this cannot happen: the server refuses a name a live sibling
/// already holds. Inside one it cannot even be asked -- uniqueness is enforced
/// on the stored title, and an encrypted file's title is an opaque per-file id,
/// unique by construction. So two files whose real names are both `notes.txt`
/// sit in one folder and the server sees nothing wrong.
///
/// Reported before the trees, because it is the CAUSE and the trees are only
/// where it surfaces. A device can put one file at one path, so it materializes
/// one and parks the other; the comparison then finds the disk holding one
/// file's bytes where the view happens to show the other's, which reads as an
/// unexplained content mismatch and sends you looking at transfers.
pub fn vault_names_the_server_cannot_tell_apart(world: &World) -> Vec<String> {
    let mut seen: BTreeMap<String, i64> = BTreeMap::new();
    let mut clashes = Vec::new();
    for f in world.server.vault_files() {
        let Some((name, _)) = open_as_the_owner(world, &f) else {
            continue;
        };
        let path = join_path(&f.folder_path, &name);
        match seen.get(&path) {
            Some(first) => clashes.push(format!("{path} is held by both file {first} and file {}", f.id)),
            None => {
                seen.insert(path, f.id);
            }
        }
    }
    clashes
}

fn join_path(folder: &str, leaf: &str) -> String {
    if folder.is_empty() {
        leaf.to_string()
    } else {
        format!("{folder}/{leaf}")
    }
}

/// One encrypted file's real name and plaintext hash, if any key in this world
/// opens it.
///
/// The hash is `None` when the grant and the metadata open but the bytes do not
/// -- a file whose key is right and whose content is not, which is a different
/// failure from an unreadable file and deserves to read as one.
/// What one encrypted file really is, for a diagnostic: the name and the
/// content id its metadata blob carries.
///
/// The content id is the one that matters and the one nothing else shows. It is
/// bound into every chunk as authenticated data, so a device holding a
/// different one from the blob's decrypts nothing and says only "decryption
/// failed" -- which reads as corruption and is not.
pub fn what_the_vault_really_holds(
    world: &World,
    f: &crate::server::VaultFile,
) -> Option<(String, String)> {
    let wrapped = f.wrapped_file_key.as_deref()?;
    let blob = f.encrypted_metadata.as_deref()?;
    for vault in &world.vaults {
        let Ok(file_key) = jd_crypto::drive::open_wrapped_file_key(
            wrapped,
            &vault.secret_key,
            &vault.public_key_b64,
        ) else {
            continue;
        };
        if let Ok(meta) = jd_crypto::drive::decrypt_metadata(blob, &file_key) {
            return Some((meta.name, meta.cid));
        }
    }
    None
}

/// Every encrypted file the server is holding that its owner cannot read.
///
/// The encrypted counterpart of the no-loss oracle, and it asks the only
/// question that matters about a vault: is what came back the file? A grant
/// that opens and metadata that decrypts prove nothing about the CONTENT --
/// those travel in the completion body while the bytes go up in chunks, so a
/// chunk corrupted on the way leaves a file with a perfect name, a perfect key,
/// and ciphertext that authenticates against nothing.
///
/// Such a file is lost in the only sense that counts. It occupies a name, it
/// lists, every device agrees it is there, and no device will ever open it --
/// each one reporting, for ever, that decryption failed.
pub fn vault_content_that_will_not_open(world: &World) -> Vec<String> {
    let mut bad = Vec::new();
    for f in world.server.vault_files() {
        let Some((name, cid)) = what_the_vault_really_holds(world, &f) else {
            // No key in this world opens the grant at all. A different problem
            // -- and an ordinary state for a device that was never granted one
            // -- so it is not this check's business.
            continue;
        };
        let opened = f.wrapped_file_key.as_deref().and_then(|wrapped| {
            world.vaults.iter().find_map(|vault| {
                let key = jd_crypto::drive::open_wrapped_file_key(
                    wrapped,
                    &vault.secret_key,
                    &vault.public_key_b64,
                )
                .ok()?;
                let bytes = f.ciphertext.as_ref()?;
                jd_crypto::drive::decrypt_content(bytes, &key, &cid).ok()
            })
        });
        if opened.is_none() {
            bad.push(format!("file {} ({name:?}) does not decrypt", f.id));
        }
    }
    bad
}

/// No device without a key is holding ciphertext on its disk.
///
/// The one thing a keyless device must never do. Ciphertext written to disk is
/// worse than nothing arriving: it lands under the server's placeholder name,
/// nothing on that machine can open it, backup software copies it, and the user
/// has a file they cannot read and cannot explain. Absence is the correct
/// behaviour and the engine says so by name, per file.
pub fn assert_no_ciphertext_on_a_keyless_disk(world: &World) {
    let stored: std::collections::BTreeSet<String> = world
        .server
        .vault_files()
        .iter()
        .filter_map(|f| f.ciphertext.as_ref().map(|c| crate::sha256_hex(c)))
        .collect();
    let mut problems = Vec::new();
    for device in &world.devices {
        if device.vault().is_some() {
            continue;
        }
        for path in device.fs.all_paths() {
            let Some(bytes) = device.fs.peek(&path) else {
                continue;
            };
            if stored.contains(&crate::sha256_hex(&bytes)) {
                problems.push(format!("{} holds ciphertext at {path}", device.name));
            }
        }
    }
    assert!(
        problems.is_empty(),
        "bytes only the server was ever meant to see reached a disk that cannot open them: {problems:?}"
    );
}

/// The vault holds nothing its owner cannot read.
pub fn assert_the_vault_opens(world: &World) {
    let bad = vault_content_that_will_not_open(world);
    assert!(
        bad.is_empty(),
        "the server is holding encrypted content no key in this world can open: {bad:?}"
    );
}

/// A vault file as its owner reads it: the real name, and the hash of the
/// plaintext when the content opens.
pub fn open_as_the_owner(
    world: &World,
    f: &crate::server::VaultFile,
) -> Option<(String, Option<String>)> {
    let wrapped = f.wrapped_file_key.as_deref()?;
    let blob = f.encrypted_metadata.as_deref()?;
    for vault in &world.vaults {
        let Ok(file_key) = jd_crypto::drive::open_wrapped_file_key(
            wrapped,
            &vault.secret_key,
            &vault.public_key_b64,
        ) else {
            continue;
        };
        let Ok(meta) = jd_crypto::drive::decrypt_metadata(blob, &file_key) else {
            continue;
        };
        let hash = f
            .ciphertext
            .as_ref()
            .and_then(|c| jd_crypto::drive::decrypt_content(c, &file_key, &meta.cid).ok())
            .map(|plain| crate::sha256_hex(&plain));
        return Some((meta.name, hash));
    }
    None
}

/// The server's whole path for an entry, walked up through the folders this
/// device's store knows about. `None` when a parent is missing from the store.
fn server_path_of(entries: &[jd_core::model::Entry], e: &jd_core::model::Entry) -> Option<String> {
    let mut parts = vec![e.remote.name.clone()];
    let mut parent = e.remote.parent;
    let mut guard = 0;
    while let Some(id) = parent {
        let f = entries
            .iter()
            .find(|f| f.id.entity_type == jd_core::EntityType::Folder && f.id.server_id == id)?;
        parts.push(f.remote.name.clone());
        parent = f.remote.parent;
        guard += 1;
        if guard > 64 {
            return None;
        }
    }
    parts.reverse();
    Some(parts.join("/"))
}


/// Every device agrees with the server, and with each other.
///
/// Panics with the difference rather than a bare false, because "they did not
/// converge" is not a useful thing to read at three in the morning.
pub fn assert_converged(world: &World) {
    // Before the trees, because a stale record is usually the CAUSE of a tree
    // that does not match and the tree is only where it surfaces. Reported the
    // other way round, every one of these reads as an unexplained missing file
    // and sends you looking at transfers.
    assert_records_agree_with_the_server(world);
    // Before the content exemption below gets a chance to hide it: a file the
    // device has stopped claiming is filtered off the DISK side by the same
    // rule that excuses it being absent, so this is the only place it can be
    // seen at all.
    assert_no_disk_file_is_unclaimed(world);
    assert_no_provisional_entry_is_a_ghost(world);
    let clashes = vault_names_the_server_cannot_tell_apart(world);
    assert!(
        clashes.is_empty(),
        "the server is holding one real name twice inside a vault, which no device can \
         put at one path: {clashes:?}"
    );
    // An engine-internal name on the SERVER is transient by contract: a park is
    // a step inside one operation, and nothing is supposed to still be wearing
    // one when the fleet has settled. Its presence at convergence is a defect
    // whatever any entry's verdict says about it.
    //
    // Asserted on where the name LIVES rather than on the park verdict, and the
    // distinction is not academic: a user may legitimately name a local file
    // `.jd-notes`, the engine parks it `ReservedPrefix`, and that park IS a
    // designed end state which `held_back` should go on excusing. Keying this on
    // the verdict would fail convergence for ever over a file the user named
    // themselves. The workload never mints such a name, so no sweep would have
    // shown the difference -- a real user would.
    let internal: Vec<String> = world
        .server
        .tree()
        .into_keys()
        .filter(|p| p.rsplit('/').next().is_some_and(jd_vfs::is_internal))
        .collect();
    assert!(
        internal.is_empty(),
        "the server is holding engine-internal names at convergence, so an \
         operation was left half finished and nothing will ever pick it up: \
         {internal:?}"
    );
    let server = owner_view_of_the_server(world);
    // What each encrypted file really contains, by server id. The exemption
    // below matches a parked entry by CONTENT, and an encrypted entry's own
    // recorded hash is of the ciphertext while the view it is held against is
    // in the plaintext domain. Comparing across the two never matches, so every
    // legitimately parked encrypted file read as one the device simply did not
    // have -- a convergence failure whose stated cause (a missing file) had
    // nothing to do with its real one (a name this disk cannot hold twice).
    let plain_by_id: BTreeMap<i64, String> = world
        .server
        .vault_files()
        .iter()
        .filter_map(|f| {
            open_as_the_owner(world, f)
                .and_then(|(_, hash)| hash)
                .map(|hash| (f.id, hash))
        })
        .collect();
    for device in &world.devices {
        let disk = disk_tree(device);
        // A volume that rewrites the spelling of a name holds one file where
        // two spellings exist, and `disk_tree` has already folded its side to
        // the composed form to say so. The server's side has to be folded the
        // same way, or every decomposed name the server was legitimately given
        // reads as a file the device is missing -- while the device is in fact
        // holding it, under the only spelling that volume has.
        //
        // What this cannot settle is two names on the server that one volume
        // genuinely cannot tell apart. That is the naming layer's decision, it
        // is made by parking one of them, and it is what `platforms.rs` is for;
        // the no-loss oracle still covers the content either way.
        // Content this device has told the user it will not be holding. An
        // entry parked `Unsyncable` is a resting place, not a failure to
        // converge -- the name cannot exist on this filesystem, the device says
        // so by name, and expecting the tree to contain it anyway is asking the
        // device to do the impossible. `PendingKey` is the same bargain for a
        // different reason.
        //
        // Matched on content rather than on path, because the two sides of the
        // difference are spelt differently by construction: the server holds the
        // name the device refused, and the device may hold the same bytes under
        // a conflict-copy name it chose when the slot was taken.
        //
        // The third reason is a file the user moved INTO a vault this device
        // cannot open. The bytes are claimed at their new path by an entry
        // waiting for a key, and the server goes on holding the copy at the old
        // path until that upload lands -- deliberately, because trashing it
        // first would leave the only copy on a disk that cannot send it. The
        // device is not failing to hold that file; it is holding it somewhere
        // else, under a protection it cannot yet apply.
        let entries = device.store.every_entry().unwrap();
        let awaiting_replacement: std::collections::HashSet<jd_core::EntityId> = entries
            .iter()
            .filter(|e| e.id.is_provisional())
            .filter_map(|e| e.replaces)
            .collect();
        let declined: std::collections::HashSet<String> = entries
            .iter()
            .filter(|e| {
                awaiting_replacement.contains(&e.id)
                    || matches!(
                        e.status,
                        jd_core::model::LocalStatus::Unsyncable(_)
                            | jd_core::model::LocalStatus::PendingKey
                    )
            })
            .filter_map(|e| {
                if e.is_encrypted {
                    plain_by_id.get(&e.id.server_id).cloned()
                } else {
                    e.remote_content.as_ref().map(|c| c.sha256.clone())
                }
            })
            .collect();
        let held_back = |h: &Option<String>| h.as_ref().is_some_and(|h| declined.contains(h));
        let held = held_outside_the_vault(device);
        // Where a held record agrees its file stands here.
        let held_path = |e: &jd_core::model::Entry| -> Option<String> {
            let agreed = e.synced_placement.as_ref()?;
            match agreed.parent {
                None => Some(agreed.name.clone()),
                Some(folder) => local_path_of_folder(device, folder).map(|d| format!("{d}/{}", agreed.name)),
            }
        };
        // A held record's path is set aside for the held file, never for
        // another record's: when its own file has left that path and a file
        // some other record owns stands there, that file is judged against
        // the server like any other (reset B8, kill2 75118).
        let root = jd_vfs::Vfs::root(&device.fs);
        let anothers_file_at = |held: &jd_core::model::Entry, path: &str| -> bool {
            let Some(here) = root
                .as_ref()
                .and_then(|r| jd_vfs::Vfs::fingerprint(&device.fs, &r.join(path)).ok().flatten())
                .map(|f| f.identity())
            else {
                return false;
            };
            !held.owns(here)
                && entries
                    .iter()
                    .any(|o| o.id != held.id && o.id.entity_type == jd_core::EntityType::File && o.owns(here))
        };
        // A file declared held stands at its own path by design and is
        // checked there, by path (below): the content excuse must not take it
        // first. A held file carrying the same bytes as a parked server file
        // otherwise reads as the held file missing (hostile2 74424).
        let held_here: std::collections::HashSet<String> = {
            let mut paths: std::collections::HashSet<String> =
                held_never_sent(device).into_iter().map(|(_, p)| p).collect();
            paths.extend(held_under_a_sealed_name(device).into_iter().map(|(_, p)| p));
            paths.extend(held_waiting(device).into_iter().map(|(_, p)| p));
            for e in entries.iter().filter(|e| held.contains(&e.id)) {
                paths.extend(held_path(e).filter(|p| !anothers_file_at(e, p)));
            }
            paths
        };
        let disk: BTreeMap<String, Option<String>> = disk
            .into_iter()
            .filter(|(p, h)| held_here.contains(p) || !held_back(h))
            .collect();
        // A FOLDER moved into a vault this device cannot open is held the same
        // way, and has no content to be matched on. The server keeps it until
        // the claimant standing at the vault path can upload -- so it is
        // excused by its exact path, and only on the server's side: the
        // directory itself stands under the vault, where a keyless device is
        // not asked to account for it at all (below). The files inside it are
        // each held by a claimant of their own and excused by content above;
        // one that is NOT -- a child the user deleted and the engine failed to
        // trash -- must go on failing, which is why this is not a prefix.
        let held_folders: Vec<String> = entries
            .iter()
            .filter(|e| {
                e.id.entity_type == jd_core::EntityType::Folder
                    && awaiting_replacement.contains(&e.id)
            })
            .filter_map(|e| server_path_of(&entries, e))
            .collect();
        // A system file or folder never agreed is each device's own
        // (`LocalStatus::Ignored`): one made here stands only on this disk,
        // and one the server holds was never brought here. Excused by its
        // record, on the side it is on, so a system file that WAS agreed is
        // still held to both.
        let ignored = |made_here: bool| -> std::collections::HashSet<String> {
            entries
                .iter()
                .filter(|e| e.status == jd_core::model::LocalStatus::Ignored && e.id.is_provisional() == made_here)
                .filter_map(|e| server_path_of(&entries, e))
                .collect()
        };
        let (ignored_here, ignored_there) = (ignored(true), ignored(false));
        let disk: BTreeMap<String, Option<String>> =
            disk.into_iter().filter(|(p, _)| !ignored_here.contains(p)).collect();
        let server: BTreeMap<String, Option<String>> = server
            .iter()
            .filter(|(p, _)| !held_folders.contains(p) && !ignored_there.contains(*p))
            .map(|(p, h)| (p.clone(), h.clone()))
            .collect();

        // A folder this volume cannot hold takes everything under it with it.
        //
        // The content exemption above excuses a parked entry by its own bytes,
        // and a folder has none -- but more to the point it never reaches the
        // FILES inside a parked folder. Those have no claimant on this disk and
        // cannot get one: their parent has no directory, so there is nowhere
        // for them to be. Held to the plain tree, a device is asked to produce
        // files underneath a folder it was right to refuse.
        //
        // This is a designed end state rather than the aftermath of one, and no
        // park operation is needed to reach it: a device syncing a server that
        // ALREADY holds a name this volume cannot add lands in exactly the same
        // place (`probe_a_case_twin_that_was_never_holdable_converges`). It went
        // unnoticed because the workload never mints a folder name that folds
        // onto another, so no sweep has ever produced the shape.
        //
        // Excused against a RECORD, not a path prefix, and on the server's side
        // only. A path under a park is forgiven when this device has an entry
        // for it that holds no local copy -- one it has lost track of, or one
        // still claiming a copy, goes on failing -- and anything the device
        // wrongly HAS still shows up as only-on-the-disk. So this can excuse an
        // absence without excusing a mistake.
        // The excuse has to be EARNED, not merely claimed. Keyed on any
        // unsyncable folder, a naming regression that parked folders wrongly
        // would hide their whole subtree from this oracle -- and parking on a
        // stale reading is exactly the class Defect AE was. So a folder parked
        // for a CLASH is only excused where this oracle can see the clash
        // itself: a live sibling whose name folds onto the parked one under
        // this volume's own rule. The other reasons -- a name too long, a
        // character this filesystem forbids -- are self-evident from the name,
        // and `expected_path`'s `to_local_name` arm already drops those paths
        // without help from here.
        let folding = jd_vfs::Vfs::personality(&device.fs);
        let parked_trees: Vec<String> = entries
            .iter()
            .filter(|e| e.id.entity_type == jd_core::EntityType::Folder)
            .filter(|e| match &e.status {
                jd_core::model::LocalStatus::Unsyncable(reason) => match reason {
                    jd_vfs::UnsyncableReason::CaseClash { .. }
                    | jd_vfs::UnsyncableReason::UnicodeClash { .. }
                    | jd_vfs::UnsyncableReason::DuplicateName { .. } => {
                        let mine = jd_vfs::comparison_key(&e.remote.name, &folding);
                        entries.iter().any(|other| {
                            other.id != e.id
                                && !other.remote_deleted
                                && other.remote.parent == e.remote.parent
                                && !matches!(
                                    other.status,
                                    jd_core::model::LocalStatus::Unsyncable(_)
                                )
                                && jd_vfs::comparison_key(&other.remote.name, &folding) == mine
                        })
                    }
                    _ => true,
                },
                _ => false,
            })
            .filter_map(|e| server_path_of(&entries, e))
            .collect();
        let server: BTreeMap<String, Option<String>> = if parked_trees.is_empty() {
            server
        } else {
            let by_server_path: std::collections::HashMap<String, &jd_core::model::Entry> = entries
                .iter()
                .filter(|e| !e.remote_deleted)
                .filter_map(|e| server_path_of(&entries, e).map(|p| (p, e)))
                .collect();
            server
                .into_iter()
                .filter(|(p, _)| {
                    let under_a_park = parked_trees
                        .iter()
                        .any(|t| p == t || p.starts_with(&format!("{t}/")));
                    if !under_a_park {
                        return true;
                    }
                    match by_server_path.get(p.as_str()) {
                        Some(e) => e.synced_placement.is_some(),
                        None => true,
                    }
                })
                .collect()
        };

        // A device with no key materializes no vault folder and nothing under
        // one, on purpose -- see `MockServer::vault_folder_paths`. Holding it to
        // a tree that contains them asks it to produce files it cannot read and
        // a folder it must not create. The content-based exemption above cannot
        // cover this on its own: a FOLDER has no content to match on.
        //
        // Dropped from BOTH sides, because the traffic runs both ways. The vault
        // is invisible on that machine, so nothing stops the user making a
        // folder of the same name and saving into it — and those files are
        // local-only for ever, since the device can neither encrypt them nor
        // send them in the clear into a folder the user believes is private. It
        // says so per file (`PendingKey`); expecting the server to have them is
        // asking it to commit the leak instead.
        //
        // What this must NOT excuse is ciphertext reaching that disk, which is
        // the one thing that would be seriously wrong — and
        // `assert_no_ciphertext_on_a_keyless_disk` checks it separately, by
        // content, so nothing here can hide it.
        let (disk, server): (BTreeMap<String, Option<String>>, BTreeMap<String, Option<String>>) =
            if device.vault().is_none() {
                let vaults = world.server.vault_folder_paths();
                let outside = |path: &String| {
                    !vaults
                        .iter()
                        .any(|v| path == v || path.starts_with(&format!("{v}/")))
                };
                (
                    disk.into_iter().filter(|(p, _)| outside(p)).collect(),
                    server
                        .iter()
                        .filter(|(p, _)| outside(p))
                        .map(|(p, h)| (p.clone(), h.clone()))
                        .collect(),
                )
            } else {
                (disk, server.clone())
            };

        // A vault this device parked because its volume cannot keep a file's
        // identity (owner decision D3, `drive_weak_volume_identity.md`) is not
        // synced here, on purpose: what the user saves into it stays on this
        // disk, and what other devices put in it stays on the server. Dropped
        // from both sides, as for a device with no key. The excuse is earned:
        // the volume must really be weak, and the park must be D3's by its
        // issue. What leaves the vault is still judged, here and by the
        // sealed and vault oracles.
        let weak_parks: Vec<(Option<String>, Option<String>)> =
            if jd_vfs::Vfs::personality(&device.fs).stable_file_identity {
                Vec::new()
            } else {
                let d3: std::collections::HashSet<jd_core::EntityId> = device
                    .store
                    .open_issues()
                    .unwrap()
                    .into_iter()
                    .filter(|i| i.kind == "vault_on_a_weak_drive")
                    .filter_map(|i| i.entity)
                    .collect();
                entries
                    .iter()
                    .filter(|e| {
                        d3.contains(&e.id)
                            && e.id.entity_type == jd_core::EntityType::Folder
                            && e.is_encrypted
                            && e.status == jd_core::model::LocalStatus::OutOfScope
                    })
                    .map(|e| (local_path_of_folder(device, e.id.server_id), server_path_of(&entries, e)))
                    .collect()
            };
        let under = |p: &String, top: &Option<String>| {
            top.as_ref().is_some_and(|t| p == t || p.starts_with(&format!("{t}/")))
        };
        let disk: BTreeMap<String, Option<String>> =
            disk.into_iter().filter(|(p, _)| !weak_parks.iter().any(|(local, _)| under(p, local))).collect();
        let server: BTreeMap<String, Option<String>> =
            server.into_iter().filter(|(p, _)| !weak_parks.iter().any(|(_, remote)| under(p, remote))).collect();

        // What this device SHOULD hold, which is not always what the server
        // calls it. A name the server is perfectly happy with can be one this
        // filesystem cannot write -- a reserved DOS stem, a forbidden
        // character, a trailing dot Windows strips -- and the engine escapes it
        // on the way down. Comparing raw server paths against the disk then
        // reads a correct escape as a divergence.
        //
        // The unicode case was already handled this way; escaping is the same
        // idea, and every previous sweep avoided needing it only because the
        // ordinary name table cannot spell a name any filesystem objects to.
        //
        // A component that cannot be materialized at all takes its whole path
        // out of the expectation: refusing to write it is the designed end
        // state, and the entry is parked and surfaced rather than lost.
        let personality = jd_vfs::Vfs::personality(&device.fs);
        // A path this device has written down a different SPELLING for.
        //
        // Two spellings of one word are two files on the server and one slot on
        // a volume that folds them, so a device can hold the file under a
        // spelling the server does not use -- and the engine records that as a
        // local name rather than asking the server for a rename it will never
        // grant. Read here so the expectation is the spelling the device was
        // right to keep.
        //
        // Only where the two fold EQUAL under this volume's own rule. A local
        // name that means anything else is a divergence and still fails, which
        // is what keeps this from being an oracle that shrugs.
        //
        // Keyed by the entry's whole server path, not its bare name: a spelling
        // one file was granted must not be lent to another file that merely
        // shares its name in a different folder.
        // And a plain folder whose rename waits because the server still gives
        // the name to a vault parked on this weak disk (D3): it stands here
        // under that name by design, told to the user by its issue. Earned as
        // the park's own excuses are: the volume weak, and the issue open.
        let waiting_for_a_parked_vault: std::collections::HashSet<jd_core::EntityId> =
            if jd_vfs::Vfs::personality(&device.fs).stable_file_identity {
                Default::default()
            } else {
                device
                    .store
                    .open_issues()
                    .unwrap()
                    .into_iter()
                    .filter(|i| i.kind == "name_held_by_a_parked_vault")
                    .filter_map(|i| i.entity)
                    .collect()
            };
        // And a plain file that went up keeping its server name because the
        // one it wears here is a sealed file's this disk cannot vouch for
        // (the name hold): earned the same way, the volume positional and the
        // issue open.
        let wearing_a_sealed_name: std::collections::HashSet<jd_core::EntityId> =
            if jd_vfs::Vfs::personality(&device.fs).positional_file_ids {
                device
                    .store
                    .open_issues()
                    .unwrap()
                    .into_iter()
                    .filter(|i| i.kind == "name_of_a_sealed_file_held")
                    .filter_map(|i| i.entity)
                    .filter(|id| !id.is_provisional())
                    .collect()
            } else {
                Default::default()
            };
        let respelled: std::collections::HashMap<String, String> = entries
            .iter()
            .filter(|e| !e.remote_deleted)
            .filter_map(|e| {
                let local = e.local_name.as_deref()?;
                (waiting_for_a_parked_vault.contains(&e.id)
                    || wearing_a_sealed_name.contains(&e.id)
                    || jd_vfs::comparison_key(local, &personality)
                        == jd_vfs::comparison_key(&e.remote.name, &folding))
                .then(|| Some((server_path_of(&entries, e)?, local.to_string())))
                .flatten()
            })
            .collect();
        let expected_path = |p: &str| -> Option<String> {
            let mut out: Vec<String> = Vec::new();
            let mut prefix = String::new();
            for part in p.split('/') {
                if !prefix.is_empty() {
                    prefix.push('/');
                }
                prefix.push_str(part);
                let part = respelled.get(&prefix).map(String::as_str).unwrap_or(part);
                match jd_vfs::to_local_name(part, &personality) {
                    jd_vfs::LocalName::AsIs(n) => out.push(n),
                    jd_vfs::LocalName::Escaped { local, .. } => out.push(local),
                    jd_vfs::LocalName::Unsyncable(_) => return None,
                }
            }
            Some(out.join("/"))
        };
        // Two server files may not be expected at one disk path. A volume that
        // folds two spellings holds one of them and PARKS the other, and the
        // parked one is excused above by its content -- so a collision here is
        // either an entry the engine failed to park or an expectation this
        // oracle built wrongly, and letting the later key win would hide both.
        let mut expected: BTreeMap<String, (String, Option<String>)> = BTreeMap::new();
        for (p, h) in server.iter().filter(|(_, h)| !held_back(h)) {
            let Some(q) = expected_path(p) else { continue };
            if let Some((other, _)) = expected.get(&q) {
                panic!(
                    "{} expects two server files at one path {q:?}: {other:?} and {p:?} -- one of them should have been parked",
                    device.name
                );
            }
            expected.insert(q, (p.clone(), h.clone()));
        }
        let mut server: BTreeMap<String, Option<String>> =
            expected.into_iter().map(|(q, (_, h))| (q, h)).collect();
        // A file held outside its vault stands where the user put it, and the
        // server keeps it sealed where it was: declared per entity (see
        // `held_outside_the_vault`), and still required to BE at its path here.
        let mut disk = disk;
        let waiting = held_waiting(device);
        let mut gone = Vec::new();
        for e in entries.iter().filter(|e| held.contains(&e.id)) {
            // Where the server keeps the sealed copy. Deleted there, it is kept
            // nowhere, and a live file at that path is another's (reset B9).
            let kept = if e.remote_deleted {
                None
            } else {
                server_path_of(&entries, e).and_then(|p| expected_path(&p))
            };
            if let Some(q) = kept {
                server.remove(&q);
            }
            if let Some((_, path)) = waiting.iter().find(|(id, _)| *id == e.id) {
                assert!(disk.remove(path).is_some(), "{}: the waiting file {path:?} is not on the disk", device.name);
                continue;
            }
            assert!(e.synced_placement.is_some(), "a held record has an agreement");
            let here = held_path(e).unwrap_or_default();
            // Another record's file has taken the held path, and is judged as
            // that record's. The held file itself must still stand somewhere
            // on this disk, found by its own identity (reset B11): asked after
            // the trees are compared, so that the other file is judged first.
            if anothers_file_at(e, &here) {
                let stands = root.as_ref().is_some_and(|r| {
                    device.fs.all_paths().into_iter().any(|p| {
                        device.fs.peek(&p).is_some()
                            && jd_vfs::Vfs::fingerprint(&device.fs, &r.join(&p))
                                .ok()
                                .flatten()
                                .is_some_and(|f| e.owns(f.identity()))
                    })
                });
                if !stands {
                    gone.push(format!("{:?} {} (its path {here:?})", e.id.entity_type, e.id.server_id));
                }
                continue;
            }
            assert!(
                disk.remove(&here).is_some(),
                "{}: {:?} {} is held outside its vault at {here:?}, and nothing stands there",
                device.name,
                e.id.entity_type,
                e.id.server_id
            );
        }
        // A file saved in a vault and carried out of it before it was ever
        // sent is held here and nowhere else, by design: declared per entity,
        // and still required to BE at its path here.
        for (id, path) in held_never_sent(device) {
            assert!(
                disk.remove(&path).is_some(),
                "{}: {id:?} is held here, never sent, at {path:?}, and nothing stands there",
                device.name
            );
        }
        // A plain file never sent because its name is a sealed file's this
        // weak disk cannot vouch for (the name hold): here and nowhere else,
        // declared per entity, and still required to BE at its path here.
        for (id, path) in held_under_a_sealed_name(device) {
            assert!(
                disk.remove(&path).is_some(),
                "{}: {id:?} is held under a sealed file's name at {path:?}, and nothing stands there",
                device.name
            );
        }
        if disk != server {
            let only_disk: Vec<_> = disk.keys().filter(|k| !server.contains_key(*k)).collect();
            let only_server: Vec<_> = server.keys().filter(|k| !disk.contains_key(*k)).collect();
            let differing: Vec<_> = disk
                .iter()
                .filter(|(k, v)| server.get(*k).map(|s| s != *v).unwrap_or(false))
                .map(|(k, _)| k)
                .collect();
            panic!(
                "{} did not converge with the server\n  only on the disk: {only_disk:?}\n  only on the server: {only_server:?}\n  same path, different content: {differing:?}",
                device.name
            );
        }
        assert!(
            gone.is_empty(),
            "{}: held file gone: held outside its vault, another record's file stands at its \
             path, and its own file stands nowhere on this disk: {gone:?}",
            device.name
        );
    }
}

/// Every settled record says where its file actually is.
///
/// The trees can match while the bookkeeping behind them does not, and that is
/// not a cosmetic difference. The last-agreed placement is what the next scan
/// searches and what naming counts as this entry's claim on a name, so a record
/// left pointing at a folder its file has left holds a name nothing is using.
/// The file that legitimately wants that name is then treated as a duplicate of
/// something that is not there and parked for good — and because both trees
/// still agree at the moment it happens, every other invariant here passes.
///
/// Checked only once a device has settled, where a difference can no longer be
/// work in progress.
/// Records on a device that stand outside their vault here while the server
/// keeps them sealed inside it: sealed, carrying an open
/// `held_outside_the_vault` issue, the server's parent a vault and the agreed
/// parent a plain folder or the root. The one divergence between a record and
/// the server that is a resting place, declared by entity. One whose sealed
/// copy the server has deleted is still held: the copy edited here stays on
/// this device only, never sent (reset B9).
pub fn held_outside_the_vault(device: &Device) -> Vec<jd_core::model::EntityId> {
    let open: std::collections::HashSet<jd_core::model::EntityId> = device
        .store
        .open_issues()
        .unwrap()
        .into_iter()
        .filter(|i| i.kind == "held_outside_the_vault")
        .filter_map(|i| i.entity)
        .collect();
    let sealed = |parent: Option<i64>| {
        parent.is_some_and(|id| {
            device
                .store
                .get_entry(jd_core::model::EntityId::folder(id))
                .unwrap()
                .is_some_and(|f| f.is_encrypted)
        })
    };
    device
        .store
        .every_entry()
        .unwrap()
        .into_iter()
        .filter(|e| open.contains(&e.id) && e.is_encrypted)
        .filter(|e| {
            e.synced_placement
                .as_ref()
                .is_some_and(|agreed| sealed(e.remote.parent) && !sealed(agreed.parent))
        })
        .map(|e| e.id)
        .collect()
}

/// Files saved in a vault and carried out of it before they were ever sent,
/// held on this device (`specs/drive_file_identity.md`, owner question Q2): a
/// sealed provisional FILE standing in a plain folder or at the root, with an
/// open `held_outside_the_vault` issue. The entity and the path its file stands
/// at; it is on this disk only, and nowhere on the server, on purpose.
pub fn held_never_sent(device: &Device) -> Vec<(jd_core::model::EntityId, String)> {
    let open: std::collections::HashSet<jd_core::model::EntityId> = device
        .store
        .open_issues()
        .unwrap()
        .into_iter()
        .filter(|i| i.kind == "held_outside_the_vault")
        .filter_map(|i| i.entity)
        .collect();
    let sealed = |parent: Option<i64>| {
        parent.is_some_and(|id| {
            device
                .store
                .get_entry(jd_core::model::EntityId::folder(id))
                .unwrap()
                .is_some_and(|f| f.is_encrypted)
        })
    };
    device
        .store
        .every_entry()
        .unwrap()
        .into_iter()
        .filter(|e| {
            e.id.is_provisional()
                && e.id.entity_type == jd_core::model::EntityType::File
                && e.is_encrypted
                && open.contains(&e.id)
                && !sealed(e.remote.parent)
        })
        .filter_map(|e| {
            let name = e.local_name.clone().unwrap_or_else(|| e.remote.name.clone());
            let path = match e.remote.parent {
                None => Some(name),
                Some(id) => local_path_of_folder(device, id).map(|d| format!("{d}/{name}")),
            };
            path.map(|p| (e.id, p))
        })
        .collect()
}

/// Plain files never sent because their name is a sealed file's that a disk
/// with no file identities cannot vouch for (`name_of_a_sealed_file_held`):
/// a plain provisional FILE with that issue open, on a positional volume,
/// whose name is a sealed file's on this device. The entity and the path its
/// file stands at; it is on this disk only, and nowhere on the server, on
/// purpose. Earned by all four: a plain file with the issue anywhere else is
/// not excused.
pub fn held_under_a_sealed_name(device: &Device) -> Vec<(jd_core::model::EntityId, String)> {
    let personality = jd_vfs::Vfs::personality(&device.fs);
    if !personality.positional_file_ids {
        return Vec::new();
    }
    let open: std::collections::HashSet<jd_core::model::EntityId> = device
        .store
        .open_issues()
        .unwrap()
        .into_iter()
        .filter(|i| i.kind == "name_of_a_sealed_file_held")
        .filter_map(|i| i.entity)
        .collect();
    if open.is_empty() {
        return Vec::new();
    }
    let entries = device.store.every_entry().unwrap();
    let sealed_names: std::collections::HashSet<String> = entries
        .iter()
        .filter(|e| e.id.entity_type == jd_core::model::EntityType::File && e.is_encrypted)
        .map(|e| jd_vfs::comparison_key(&e.remote.name, &personality))
        .collect();
    entries
        .iter()
        .filter(|e| {
            e.id.is_provisional()
                && e.id.entity_type == jd_core::model::EntityType::File
                && !e.is_encrypted
                && open.contains(&e.id)
                && sealed_names.contains(&jd_vfs::comparison_key(&e.remote.name, &personality))
        })
        .filter_map(|e| {
            let name = e.local_name.clone().unwrap_or_else(|| e.remote.name.clone());
            let path = match e.remote.parent {
                None => Some(name),
                Some(id) => local_path_of_folder(device, id).map(|d| format!("{d}/{name}")),
            };
            path.map(|p| (e.id, p))
        })
        .collect()
}

/// Held records whose file waits under another record: nothing stands at the
/// held record's agreed path, and exactly one provisional record's file on this
/// disk carries the held record's agreed disk identity -- the engine's W-state
/// (a held file moved and edited in one pass reads as a creation, and neither
/// side acts). The held id and the waiting file's path. Declared by entity,
/// counted on the custody line.
pub fn held_waiting(device: &Device) -> Vec<(jd_core::model::EntityId, String)> {
    let held = held_outside_the_vault(device);
    let entries = device.store.every_entry().unwrap();
    let root = match jd_vfs::Vfs::root(&device.fs) {
        Some(r) => r,
        None => return Vec::new(),
    };
    let inode_at = |path: &str| {
        jd_vfs::Vfs::fingerprint(&device.fs, &root.join(path)).ok().flatten().map(|f| f.file_id)
    };
    let path_of = |e: &jd_core::model::Entry| -> Option<String> {
        let placement = e.synced_placement.as_ref().unwrap_or(&e.remote);
        match placement.parent {
            None => Some(placement.name.clone()),
            Some(id) => local_path_of_folder(device, id).map(|d| format!("{d}/{}", placement.name)),
        }
    };
    let mut out = Vec::new();
    for e in entries.iter().filter(|e| held.contains(&e.id)) {
        let Some(inode) = e.synced_fingerprint.map(|f| f.file_id).filter(|i| *i != 0) else { continue };
        if path_of(e).and_then(|p| inode_at(&p)) == Some(inode) {
            continue;
        }
        let carriers: Vec<String> = entries
            .iter()
            .filter(|p| p.id.is_provisional() && p.id.entity_type == jd_core::model::EntityType::File)
            .filter_map(|p| path_of(p))
            .filter(|p| inode_at(p) == Some(inode))
            .collect();
        if carriers.len() == 1 {
            out.push((e.id, carriers[0].clone()));
        }
    }
    out
}

/// Bodies and leaf names a record on this device places in a vault: an
/// encrypted record's agreed body, the file standing at its path where the
/// record could hold it, and the file carrying its own id -- not on a volume
/// whose ids are only positions, where the engine reads no own id and a slot's
/// id names whatever stands in it now (win kill2 75125). Each with when it was
/// known: `walked` for bytes the record itself holds or last saw, `now` for any
/// other bytes found on the disk, which the walk did not read.
pub fn recorded_in_a_vault(device: &Device, walked: i64, now: i64) -> Vec<(String, String, i64)> {
    if jd_vfs::Vfs::root(&device.fs).is_none() {
        return Vec::new();
    }
    let mut out = Vec::new();
    let files: Vec<String> = device.fs.all_paths();
    for e in device.store.every_entry().unwrap().iter().filter(|e| {
        e.id.entity_type == jd_core::model::EntityType::File && e.is_encrypted
    }) {
        let placement = e.synced_placement.as_ref().unwrap_or(&e.remote);
        let name = e.local_name.clone().unwrap_or_else(|| placement.name.clone());
        if let Some(c) = e.synced_content.as_ref() {
            out.push((c.sha256.clone(), name.clone(), walked));
        }
        let seen = |sha: &str| {
            if e.last_seen_sha.as_deref() == Some(sha) || e.synced_content.as_ref().is_some_and(|c| c.sha256 == sha) {
                walked
            } else {
                now
            }
        };
        let path = match placement.parent {
            None => Some(name.clone()),
            Some(id) => local_path_of_folder(device, id).map(|d| format!("{d}/{name}")),
        };
        // What stands at the record's path, only where that path is IN a
        // vault (Q4: a record placing it in one). A sealed file held outside
        // its vault is placed in a plain folder, and a file the user saves or
        // trades onto that path after the held file moved on was never in a
        // vault on any engine's reading (FAT plat3 75428).
        let in_a_vault = placement.parent.is_some_and(|id| {
            device
                .store
                .get_entry(jd_core::model::EntityId::folder(id))
                .unwrap()
                .is_some_and(|f| f.is_encrypted)
        });
        let positional = jd_vfs::Vfs::personality(&device.fs).positional_file_ids;
        // And only what the record could hold there: anything, where ids are
        // only positions and the path is the identity; its own file; or,
        // with no own file bound, whatever the scan will find by the path of
        // an established record. A record that never held a file on this disk
        // -- a download still to come, or a file never sent with no own file
        // bound -- holds nothing at its path, and bytes the user saved there
        // after the walk and carried out before the next one were never in a
        // vault on any engine's reading (kill2 75312).
        //
        // What a scan read in a vault is counted by the walk's listing, and
        // only from a pass that completed: a pass that listed bytes in a vault,
        // sent them plain and then died is caught by neither, for a record
        // that never held them. That is Q4's "a scan that completed", kept.
        let holds_at = |p: &str, sha: &str| {
            positional
                || e.last_seen_sha.as_deref() == Some(sha)
                || match e.own_file.map(|o| o.file_id).filter(|i| *i != 0) {
                    Some(own) => device.fs.file_id_of(p) == Some(own),
                    None => e.synced_content.is_some(),
                }
        };
        if let Some((p, bytes)) = path.as_deref().filter(|_| in_a_vault).and_then(|p| device.fs.peek(p).map(|b| (p, b))) {
            let sha = crate::sha256_hex(&bytes);
            if holds_at(p, &sha) {
                let at = seen(&sha);
                out.push((sha, name.clone(), at));
            }
        }
        if let Some(own) = e.own_file.map(|o| o.file_id).filter(|i| *i != 0 && !positional) {
            for p in files.iter().filter(|p| device.fs.file_id_of(p) == Some(own)) {
                if let Some(bytes) = device.fs.peek(p) {
                    let sha = crate::sha256_hex(&bytes);
                    let at = seen(&sha);
                    out.push((sha, p.rsplit('/').next().unwrap_or(p).to_string(), at));
                }
            }
        }
    }
    out
}

/// Every file record against the disk: a synced record whose own file is
/// not the file standing where it is placed here, and an own file two live
/// records both claim. Empty is right. `specs/drive_file_identity.md`: the
/// own file is recorded by commit 1 and read by nothing but this.
pub fn own_files_astray(device: &Device) -> Vec<String> {
    let Some(root) = jd_vfs::Vfs::root(&device.fs) else {
        return Vec::new();
    };
    let entries = device.store.every_entry().unwrap();
    let mut out = Vec::new();
    let mut owners: std::collections::BTreeMap<(u64, u64), Vec<jd_core::model::EntityId>> =
        std::collections::BTreeMap::new();
    for e in entries
        .iter()
        .filter(|e| e.id.entity_type == jd_core::model::EntityType::File && !e.remote_deleted)
    {
        if let Some(own) = e.own_file {
            owners.entry((own.file_id, own.birth_ns)).or_default().push(e.id);
        }
        if e.status != jd_core::model::LocalStatus::Synced {
            continue;
        }
        let Some(placement) = e.synced_placement.as_ref() else {
            continue;
        };
        let name = e.local_name.clone().unwrap_or_else(|| placement.name.clone());
        let path = match placement.parent {
            None => Some(name),
            Some(id) => local_path_of_folder(device, id).map(|d| format!("{d}/{name}")),
        };
        let Some(path) = path else { continue };
        let here = jd_vfs::Vfs::fingerprint(&device.fs, &root.join(&path))
            .ok()
            .flatten()
            .map(|f| f.identity());
        if here != e.own_file {
            out.push(format!("{:?} at {path:?}: own {:?}, here {:?}", e.id, e.own_file, here));
        }
    }
    for (own, ids) in owners.into_iter().filter(|(_, ids)| ids.len() > 1) {
        out.push(format!("{own:?} owned by {ids:?}"));
    }
    out
}

/// The folders a D3 park holds on this device: each vault parked on a weak
/// volume by its issue, and every folder under one, locally or on the server.
fn parked_on_a_weak_volume(device: &Device) -> std::collections::HashSet<i64> {
    let entries = device.store.every_entry().unwrap();
    let issued: std::collections::HashSet<jd_core::EntityId> = device
        .store
        .open_issues()
        .unwrap()
        .into_iter()
        .filter(|i| i.kind == "vault_on_a_weak_drive")
        .filter_map(|i| i.entity)
        .collect();
    let mut set: std::collections::HashSet<i64> = entries
        .iter()
        .filter(|e| {
            issued.contains(&e.id)
                && e.id.entity_type == jd_core::EntityType::Folder
                && e.is_encrypted
                && e.status == jd_core::model::LocalStatus::OutOfScope
        })
        .map(|e| e.id.server_id)
        .collect();
    loop {
        let before = set.len();
        for f in entries.iter().filter(|e| e.id.entity_type == jd_core::EntityType::Folder) {
            if f.local_placement().parent.is_some_and(|p| set.contains(&p))
                || f.remote.parent.is_some_and(|p| set.contains(&p))
            {
                set.insert(f.id.server_id);
            }
        }
        if set.len() == before {
            return set;
        }
    }
}

pub fn assert_records_agree_with_the_server(world: &World) {
    for device in &world.devices {
        let held = held_outside_the_vault(device);
        // Under a vault parked on a weak volume (owner decision D3) a move the
        // user makes is followed here and never sent, by design: the record
        // stands where its file does and the server keeps the vault as it was.
        // Earned as the tree comparison's excuse is -- the volume weak, the
        // park D3's by its issue -- and only where BOTH placements are inside
        // such a park; anything that crossed its edge is judged as ever.
        let parked: std::collections::HashSet<i64> =
            if jd_vfs::Vfs::personality(&device.fs).stable_file_identity {
                Default::default()
            } else {
                parked_on_a_weak_volume(device)
            };
        let mut stale = Vec::new();
        for e in device.store.every_entry().unwrap() {
            if held.contains(&e.id) {
                continue;
            }
            if e.synced_placement.as_ref().is_some_and(|p| p.parent.is_some_and(|f| parked.contains(&f)))
                && e.remote.parent.is_some_and(|f| parked.contains(&f))
            {
                continue;
            }
            if e.remote_deleted || e.id.is_provisional() {
                continue;
            }
            // Resting places, not agreements: nothing on this machine is going
            // to move these, and both are reported to the user by name.
            if matches!(
                e.status,
                jd_core::model::LocalStatus::Unsyncable(_)
                    | jd_core::model::LocalStatus::PendingKey
                    | jd_core::model::LocalStatus::OutOfScope
            ) {
                continue;
            }
            if let Some(agreed) = &e.synced_placement {
                if *agreed != e.remote {
                    stale.push(format!(
                        "{:?} {} is recorded at {:?}/{:?} but the server has it at {:?}/{:?}",
                        e.id.entity_type,
                        e.id.server_id,
                        agreed.parent,
                        agreed.name,
                        e.remote.parent,
                        e.remote.name
                    ));
                }
            }
            // At rest, a folder stands where it is agreed: a directory still
            // noted away from its agreement is a move nobody finished. Except
            // a vault's folder carried out into a plain one: it is held there,
            // keeping its record and its directory, by design (B-CARRY).
            let sealed = |parent: Option<i64>| {
                parent.is_some_and(|p| {
                    device.store.get_entry(jd_core::model::EntityId::folder(p)).unwrap().is_some_and(|f| f.is_encrypted)
                })
            };
            let held_out = |a: &jd_core::model::StandsAt| e.is_encrypted && sealed(a.agreed.parent) && !sealed(a.here.parent);
            if let Some(away) = e.standing_away().filter(|a| !held_out(a)) {
                stale.push(format!(
                    "{:?} {} stands at {:?}/{:?}, not at its agreed {:?}/{:?}",
                    e.id.entity_type, e.id.server_id, away.here.parent, away.here.name, away.agreed.parent, away.agreed.name
                ));
            }
        }
        assert!(
            stale.is_empty(),
            "{} agrees with the server about the tree but not about where things are, \
             so it is holding names it is not using: {stale:?}",
            device.name
        );
    }
}

// ---------------------------------------------------------------------------
// Invariant 2: nothing committed is ever lost
// ---------------------------------------------------------------------------

/// Every content hash a scenario ever deliberately created.
///
/// A scenario records what it wrote here. Anything in this set has to still be
/// findable somewhere at the end — that is the whole promise.
#[derive(Debug, Default, Clone)]
pub struct Committed {
    pub hashes: Vec<(String, String)>,
}

impl Committed {
    /// Note that a user deliberately created this content at this path.
    pub fn note(&mut self, path: &str, bytes: &[u8]) {
        let hash = crate::sha256_hex(bytes);
        if !self.hashes.iter().any(|(h, _)| *h == hash) {
            self.hashes.push((hash, path.to_string()));
        }
    }
}

/// Where a piece of content was found. Any of these counts as not lost — a user
/// can reach all of them.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum FoundIn {
    LiveOnServer,
    ServerHistory,
    OnADisk,
    InATrash,
}

/// Look for one hash everywhere it could legitimately be.
pub fn locate(world: &World, hash: &str) -> Option<FoundIn> {
    // The server's version history is the oracle: it is never pruned, so
    // anything that was ever committed is in it.
    if world.server.all_versions().iter().any(|v| v.sha256 == hash) {
        return Some(FoundIn::ServerHistory);
    }
    if world.server.blob(hash).is_some() {
        return Some(FoundIn::LiveOnServer);
    }
    // The same two places again, for content the server cannot read. Its
    // history is kept in ciphertext, so a plaintext hash is only findable in it
    // by actually opening every version with a key from this world.
    for vault in &world.vaults {
        for held in world.server.encrypted_contents() {
            let Ok(file_key) = jd_crypto::drive::open_wrapped_file_key(
                &held.wrapped_file_key,
                &vault.secret_key,
                &vault.public_key_b64,
            ) else {
                continue;
            };
            for ciphertext in &held.ciphertexts {
                if let Ok(plain) =
                    jd_crypto::drive::decrypt_content(ciphertext, &file_key, &held.content_id)
                {
                    if crate::sha256_hex(&plain) == hash {
                        return Some(FoundIn::ServerHistory);
                    }
                }
            }
        }
    }
    for device in &world.devices {
        for path in device.fs.all_paths() {
            if device
                .fs
                .peek(&path)
                .map(|b| crate::sha256_hex(&b))
                .as_deref()
                == Some(hash)
            {
                return Some(FoundIn::OnADisk);
            }
        }
        for (_, bytes) in device.fs.trashed() {
            if bytes.map(|b| crate::sha256_hex(&b)).as_deref() == Some(hash) {
                return Some(FoundIn::InATrash);
            }
        }
    }
    None
}

/// Nothing a user committed has disappeared.
pub fn assert_nothing_lost(world: &World, committed: &Committed) {
    let mut lost = Vec::new();
    for (hash, path) in &committed.hashes {
        if locate(world, hash).is_none() {
            lost.push(format!("{path} ({})", &hash[..12]));
        }
    }
    assert!(
        lost.is_empty(),
        "content that a user committed is gone from everywhere a person could look: {lost:?}"
    );
}

/// Both invariants, which is what every scenario ends with.
pub fn assert_invariants(world: &World, committed: &Committed) {
    // Order matters for readability: a loss is the more serious finding, so it
    // is the one reported first when both fail.
    assert_nothing_lost(world, committed);
    assert_converged(world);
    assert_no_entry_is_stranded(world);
    assert_no_live_orphan_on_the_server(world);
}

/// The server may not hold a live item under a folder that is in its trash.
///
/// The counterpart to [`assert_no_entry_is_stranded`], one level up: that one
/// catches a client losing track of a parent, this one catches the server
/// accepting a placement into a folder that is no longer a place. It is the
/// same race either way — one device puts something into a folder while another
/// deletes it — and the server taking the write is what makes it permanent.
///
/// Checked after every scenario for the same reason as its sibling: nothing
/// visible goes wrong. Every device reports itself busy, the item is never
/// listed, and only counting rows finds it.
pub fn assert_no_live_orphan_on_the_server(world: &World) {
    let orphans = world.server.live_orphans();
    assert!(
        orphans.is_empty(),
        "the server is holding live items under trashed folders, where no \
         listing will ever show them and no client can place them: {orphans:?}"
    );
}

/// Every file on a disk is claimed by an entry that says it is holding one.
///
/// A device declines a name by parking the entry: it says by name that it will
/// not hold this file here, gives up the local copy, and clears every record
/// that pointed at it. Convergence then EXCUSES that content -- and it excuses
/// it on both sides, because the exemption is matched by content hash rather
/// than by path. So a park that flips the status but leaves the file sitting on
/// the disk is excused by the very rule written to excuse the file being gone,
/// and no oracle above sees the difference between the two.
///
/// What is left behind is worse than a stray file. No entry claims the path, so
/// no scan adopts it, no upload sends it, no rename moves it and no delete
/// removes it; the next thing that wants that name writes straight over bytes
/// the user can still see in their folder.
///
/// Only a park releases a claim. `PendingKey` and `OutOfScope` legitimately
/// leave the user's bytes where they are, so both go on claiming their path
/// here -- see `holds_a_local_file` for why the three are not one rule.
pub fn assert_no_disk_file_is_unclaimed(world: &World) {
    for device in &world.devices {
        let entries = device.store.every_entry().unwrap();
        let composes = jd_vfs::Vfs::personality(&device.fs).decomposes_unicode;
        let folders: std::collections::HashMap<i64, &jd_core::model::Entry> = entries
            .iter()
            .filter(|e| e.id.entity_type == jd_core::EntityType::Folder)
            .map(|e| (e.id.server_id, e))
            .collect();
        // The path this entry's file would be at, walking its parents up to the
        // root by the names those folders actually wear on this disk. A parent
        // that is not in the store has no path at all, which is a different
        // fault with an invariant of its own.
        let path_of = |e: &jd_core::model::Entry| -> Option<String> {
            let mut parts = vec![e.effective_local_name().to_string()];
            let mut parent = e.local_placement().parent;
            let mut guard = 0;
            while let Some(id) = parent {
                let f = folders.get(&id)?;
                parts.push(f.effective_local_name().to_string());
                parent = f.local_placement().parent;
                guard += 1;
                if guard > 64 {
                    return None;
                }
            }
            parts.reverse();
            let path = parts.join("/");
            Some(if composes { jd_vfs::nfc(&path) } else { path })
        };
        // Every entry names its path, EXCEPT one parked `Unsyncable`: that is
        // the one status that means the local copy was deliberately given up.
        // For `PendingKey` and `OutOfScope` the file legitimately stays where
        // it is -- a keyless device keeps the local-only files it made under a
        // vault folder it cannot read, and taking a subtree out of scope
        // leaves the user's copies alone. Those two are still claims; only a
        // park is a release.
        let claimed: std::collections::HashSet<String> = entries
            .iter()
            .filter(|e| !matches!(e.status, jd_core::model::LocalStatus::Unsyncable(_)))
            .filter_map(|e| path_of(e))
            .collect();
        let unclaimed: Vec<String> = disk_tree(device)
            .into_keys()
            .filter(|p| !claimed.contains(p))
            .collect();
        assert!(
            unclaimed.is_empty(),
            "{} is holding files no entry claims, so nothing will ever scan, \
             send, move or remove them: {unclaimed:?}",
            device.name
        );
    }
}

/// Every entry that exists only here has a file behind it.
///
/// A provisional entry is one the server has never heard of, so the disk is the
/// only thing that can say whether it is real. When the file goes -- the user
/// deletes it, or moves it and the scan mints a fresh identity at the new path
/// -- the entry has nothing left to be about, and an entry about nothing is not
/// harmless. It goes on claiming a name nothing else may use, it is counted by
/// anything that asks what this device is holding, and while it sits there
/// anything derived from its existence sits with it: the hold one of these puts
/// on the server copy it is going to replace never lapses, and the file that
/// hold was protecting never moves again.
///
/// Convergence cannot see this. It compares the disk against the SERVER, and a
/// provisional entry is by definition on neither side of that comparison. This
/// is the mirror of `assert_no_disk_file_is_unclaimed`: that one finds bytes no
/// record owns, and this one finds records that own no bytes.
pub fn assert_no_provisional_entry_is_a_ghost(world: &World) {
    for device in &world.devices {
        let entries = device.store.every_entry().unwrap();
        let composes = jd_vfs::Vfs::personality(&device.fs).decomposes_unicode;
        let folders: std::collections::HashMap<i64, &jd_core::model::Entry> = entries
            .iter()
            .filter(|e| e.id.entity_type == jd_core::EntityType::Folder)
            .map(|e| (e.id.server_id, e))
            .collect();
        let path_of = |e: &jd_core::model::Entry| -> Option<String> {
            let mut parts = vec![e.effective_local_name().to_string()];
            let mut parent = e.local_placement().parent;
            let mut guard = 0;
            while let Some(id) = parent {
                let f = folders.get(&id)?;
                parts.push(f.effective_local_name().to_string());
                parent = f.local_placement().parent;
                guard += 1;
                if guard > 64 {
                    return None;
                }
            }
            parts.reverse();
            let path = parts.join("/");
            Some(if composes { jd_vfs::nfc(&path) } else { path })
        };
        let disk = disk_tree(device);
        // A parent chain that does not reach the root has an invariant of its
        // own (`assert_no_entry_is_stranded`), so it is named here rather than
        // judged: this oracle is about the disk, and an entry with no path has
        // no disk answer to give.
        let ghosts: Vec<String> = entries
            .iter()
            .filter(|e| e.id.is_provisional())
            .filter_map(|e| match path_of(e) {
                None => Some(format!("{:?} (no path to the root)", e.id)),
                Some(path) if !disk.contains_key(&path) => Some(path),
                Some(_) => None,
            })
            .collect();
        assert!(
            ghosts.is_empty(),
            "{} is keeping records of files that are not there and that no \
             server has ever heard of: {ghosts:?}",
            device.name
        );
    }
}

/// No entry may name a parent that is not in the store.
///
/// A pass finds work by resolving each entry to a path, and a path is built by
/// following parents up to the root. An entry whose parent has gone has no
/// path, so nothing is ever planned for it and nothing is ever raised about it:
/// it sits in `pending_upload` for as long as the client runs. A soak run ended
/// with thirty-two files exactly there, and every device reported itself busy
/// rather than broken.
///
/// Checked after every scenario because the state is cheap to detect and
/// impossible to notice from the outside — which is the combination that makes
/// an invariant worth having.
pub fn assert_no_entry_is_stranded(world: &World) {
    for device in &world.devices {
        let entries = device.store.every_entry().unwrap();
        let known: std::collections::HashSet<i64> = entries
            .iter()
            .filter(|e| e.id.entity_type == jd_core::EntityType::Folder)
            .map(|e| e.id.server_id)
            .collect();
        let stranded: Vec<_> = entries
            .iter()
            .filter_map(|e| e.local_placement().parent.map(|p| (e, p)))
            .filter(|(_, p)| !known.contains(p))
            .map(|(e, p)| format!("{} (parent {p} is not in the store)", e.remote.name))
            .collect();
        assert!(
            stranded.is_empty(),
            "{} has entries with no way back to the root, so no pass will ever \
             consider them: {stranded:?}",
            device.name
        );
    }
}

/// The slot a folder record claims on this device, folded the way the volume
/// folds it. `None` when the chain does not reach the root, which
/// [`assert_no_entry_is_stranded`] is the one to complain about.
fn claimed_slot(
    folders: &std::collections::HashMap<i64, jd_core::model::Entry>,
    entry: &jd_core::model::Entry,
    p: &jd_vfs::Personality,
) -> Option<Vec<String>> {
    let mut parts = vec![jd_vfs::comparison_key(entry.effective_local_name(), p)];
    let mut parent = entry.local_placement().parent;
    let mut guard = 0;
    while let Some(id) = parent {
        guard += 1;
        if guard > 512 {
            return None;
        }
        let folder = folders.get(&id)?;
        parts.push(jd_vfs::comparison_key(folder.effective_local_name(), p));
        parent = folder.local_placement().parent;
    }
    parts.reverse();
    Some(parts)
}

/// What this device's store believes stands at a path, for an oracle that
/// LEARNS a folder's server id from a directory it has a handle on.
#[derive(Debug, PartialEq, Eq)]
pub enum FolderAt {
    Root,
    One(i64),
    /// Two or more settled records resolve to the slot and the directory's
    /// identity does not pick one -- the lagging-record shape a pass sorts out
    /// by identity and a reading by path cannot. Not an answer: a caller
    /// that learns from it learns one of two beliefs for good.
    Several(Vec<i64>),
    Nothing,
}

/// The folder record whose local placement resolves to `path` -- folded the
/// way the volume folds -- non-provisional and not deleted. Where the path
/// alone gives several, the one whose recorded directory identity is the
/// directory's wins; where none does, `Several`.
///
/// Reads exactly what the engine believes at that moment and nothing more,
/// which is why the custody oracle asks it once per directory and never again.
pub fn folder_record_at(device: &Device, path: &str) -> FolderAt {
    if path.is_empty() {
        return FolderAt::Root;
    }
    let personality = jd_vfs::Vfs::personality(&device.fs);
    let entries = device.store.every_entry().unwrap();
    let folders: std::collections::HashMap<i64, jd_core::model::Entry> = entries
        .iter()
        .filter(|e| e.id.entity_type == jd_core::EntityType::Folder)
        .map(|e| (e.id.server_id, e.clone()))
        .collect();
    let wanted: Vec<String> = path
        .split('/')
        .map(|seg| jd_vfs::comparison_key(seg, &personality))
        .collect();
    let mut here: Vec<&jd_core::model::Entry> = folders
        .values()
        .filter(|e| !e.id.is_provisional() && !e.remote_deleted)
        .filter(|e| e.synced_placement.is_some() || e.stand_in.is_some())
        .filter(|e| claimed_slot(&folders, e, &personality).as_ref() == Some(&wanted))
        .collect();
    here.sort_by_key(|e| e.id.server_id);
    match here.len() {
        0 => FolderAt::Nothing,
        1 => FolderAt::One(here[0].id.server_id),
        _ => {
            let id = device.fs.file_id_of(path).filter(|id| *id != 0);
            let by_identity: Vec<&&jd_core::model::Entry> = here
                .iter()
                .filter(|e| id.is_some() && e.synced_fingerprint.map(|f| f.file_id) == id)
                .collect();
            if by_identity.len() == 1 {
                FolderAt::One(by_identity[0].id.server_id)
            } else {
                FolderAt::Several(here.iter().map(|e| e.id.server_id).collect())
            }
        }
    }
}

/// The server folder this device's store NAMES at `path` by its remote
/// placement, whatever its local state -- a folder the feed has announced
/// and nothing has materialized here yet answers too. Not for learning a
/// handle (a named-only record has never stood anywhere); for attributing a
/// user's removal of a directory that would have been adopted as that folder.
pub fn folder_named_at(device: &Device, path: &str) -> Option<i64> {
    let personality = jd_vfs::Vfs::personality(&device.fs);
    let entries = device.store.every_entry().unwrap();
    let wanted: Vec<String> = path
        .split('/')
        .map(|seg| jd_vfs::comparison_key(seg, &personality))
        .collect();
    let folders: Vec<&jd_core::model::Entry> = entries
        .iter()
        .filter(|e| e.id.entity_type == jd_core::EntityType::Folder && !e.id.is_provisional())
        .collect();
    let mut ids: Vec<i64> = folders
        .iter()
        .filter(|e| {
            server_path_of(&entries, e)
                .map(|p| p.split('/').map(|seg| jd_vfs::comparison_key(seg, &personality)).collect::<Vec<_>>())
                .as_ref()
                == Some(&wanted)
        })
        .map(|e| e.id.server_id)
        .collect();
    ids.sort();
    ids.dedup();
    match ids.as_slice() {
        [one] => Some(*one),
        _ => None,
    }
}

/// Where this device's store places a server folder, as a path on its disk;
/// `None` when the record is missing, provisional or deleted.
pub fn local_path_of_folder(device: &Device, id: i64) -> Option<String> {
    let entries = device.store.every_entry().unwrap();
    let folders: std::collections::HashMap<i64, jd_core::model::Entry> = entries
        .iter()
        .filter(|e| e.id.entity_type == jd_core::EntityType::Folder)
        .map(|e| (e.id.server_id, e.clone()))
        .collect();
    let e = folders.get(&id)?;
    if e.remote_deleted || !(e.synced_placement.is_some() || e.stand_in.is_some()) {
        return None;
    }
    // The slot is folded; the disk path is not. Walk the stored names.
    let mut parts = vec![e.effective_local_name().to_string()];
    let mut parent = e.local_placement().parent;
    let mut guard = 0;
    while let Some(pid) = parent {
        guard += 1;
        if guard > 512 {
            return None;
        }
        let f = folders.get(&pid)?;
        parts.push(f.effective_local_name().to_string());
        parent = f.local_placement().parent;
    }
    parts.reverse();
    Some(parts.join("/"))
}

/// No two folder records claim one directory.
///
/// The oracle this sweep has always run proves two things: both sides converge,
/// and no bytes are lost. CUSTODY is neither -- which folder a file belongs to,
/// and which record owns a directory. Defects AA, AB and AC were all custody
/// defects and every one of them passed: the bytes were right, both sides
/// agreed, and the file sat in the wrong folder consistently everywhere. That
/// whole family had to be found by reading the code, because forty thousand
/// seeds could not see it.
///
/// A directory carries no identity of its own, so the question can only be
/// asked of the RECORDS: two folders that resolve to one path have one
/// directory between them, whatever the disk says. Folded the way the volume
/// folds, because on a case-insensitive disk `readme` and `README` genuinely
/// are one slot.
///
/// **This is not a custody check and must not be cited as one.** It is a true
/// invariant that costs nothing to hold, but it has never fired on a known
/// defect: AB parks the rival with no directory, so only one record claims the
/// slot, and AC's loser had none either. The custody oracle the sweep actually
/// needs is described in `specs/drive_sync_estate_fidelity.md` -- it cannot be
/// built from runtime state, because by the time the defect has settled both
/// sides agree.
pub fn assert_no_two_records_on_one_directory(world: &World) {
    for device in &world.devices {
        let personality = jd_vfs::Vfs::personality(&device.fs);
        let entries = device.store.every_entry().unwrap();
        let folders: std::collections::HashMap<i64, jd_core::model::Entry> = entries
            .iter()
            .filter(|e| e.id.entity_type == jd_core::EntityType::Folder)
            .map(|e| (e.id.server_id, e.clone()))
            .collect();
        // A record holds a directory when its own agreement says so -- either
        // the placement both sides settled on, or the stand-in it is wearing.
        let holds_a_directory = |e: &jd_core::model::Entry| {
            e.synced_placement.is_some() || e.stand_in.is_some()
        };

        let mut claimed: std::collections::HashMap<Vec<String>, i64> =
            std::collections::HashMap::new();
        for entry in folders.values() {
            if entry.remote_deleted || !holds_a_directory(entry) {
                continue;
            }
            let Some(slot) = claimed_slot(&folders, entry, &personality) else {
                continue;
            };
            if let Some(other) = claimed.insert(slot.clone(), entry.id.server_id) {
                panic!(
                    "{}: folders {} and {} both claim {} -- one directory, two owners",
                    device.name,
                    other,
                    entry.id.server_id,
                    slot.join("/"),
                );
            }
        }

        // And by the directory's own id, where the volume's ids hold: two
        // records can carry one id at two paths (the soak's stores-whole
        // reading). A positional id names whatever stands in the slot, so
        // it says nothing there.
        if !personality.positional_file_ids {
            let mut carried: std::collections::HashMap<u64, i64> = std::collections::HashMap::new();
            for entry in folders.values() {
                if entry.remote_deleted || entry.id.is_provisional() {
                    continue;
                }
                let Some(id) = entry.synced_fingerprint.map(|f| f.file_id).filter(|id| *id != 0) else {
                    continue;
                };
                if let Some(other) = carried.insert(id, entry.id.server_id) {
                    panic!(
                        "{}: folders {} and {} both carry directory {} -- one directory, two owners",
                        device.name, other, entry.id.server_id, id,
                    );
                }
            }
        }
    }
}


/// Files a pass left owned by no record, over a run: counts by kind, and the
/// first few of each for a trace.
#[derive(Debug, Clone, Default)]
pub struct Ownership {
    pub counts: BTreeMap<&'static str, usize>,
    pub samples: Vec<String>,
}

impl Ownership {
    fn add(&mut self, device: &str, found: Vec<(&'static str, String)>) {
        for (kind, line) in found {
            *self.counts.entry(kind).or_default() += 1;
            if self.samples.len() < 12 {
                self.samples.push(format!("{device} {kind} {line}"));
            }
        }
    }
    pub fn total(&self) -> usize {
        self.counts.values().sum()
    }
}

/// Every file on this disk that no record owns, as a pass leaves it
/// (`specs/drive_file_ownership.md`, the rule). Empty is right.
///
/// On a trusted volume a file is owned by the one live record whose own file
/// it is: `unowned` when no record's identity and no record's path is it,
/// `slot` when only a record whose bytes have not arrived holds its path,
/// `path_only` when a settled record holds its path and not its identity,
/// `twice` when two live records own it. On a volume without trusted identity
/// records own by path, and a file is `unheld` when no record holds its path.
///
/// `excused`: content hashes the rig wrote at a new path inside the pass,
/// after its walk. The engine has not seen those yet. An overwrite keeps the
/// file's identity and needs no excuse.
pub fn files_nobody_owns(device: &Device, excused: &std::collections::BTreeSet<String>) -> Vec<(&'static str, String)> {
    let Some(root) = jd_vfs::Vfs::root(&device.fs) else {
        return Vec::new();
    };
    let trusted = jd_vfs::Vfs::personality(&device.fs).stable_file_identity;
    let entries = device.store.every_entry().unwrap();
    let files: Vec<&jd_core::model::Entry> =
        entries.iter().filter(|e| e.id.entity_type == jd_core::EntityType::File).collect();
    // Where each record says its file is on this disk, spelt as the disk
    // compares names.
    let path_of = |e: &jd_core::model::Entry| -> Option<String> {
        let name = e.effective_local_name().to_string();
        let path = match e.local_placement().parent {
            None => Some(name),
            Some(id) => local_path_of_folder(device, id).map(|d| format!("{d}/{name}")),
        }?;
        Some(jd_vfs::nfc(&path))
    };
    let held_paths: Vec<(String, &jd_core::model::Entry)> =
        files.iter().filter_map(|e| path_of(e).map(|p| (p, *e))).collect();
    let mut out = Vec::new();
    for p in device.fs.all_paths() {
        let Some(bytes) = device.fs.peek(&p) else { continue };
        // The engine's own scratch (a park under `.jd-swap-`) is its record's;
        // that rule is the walk's and stays (design 1d).
        if p.split('/').any(|c| c.starts_with(".jd-swap-")) {
            continue;
        }
        if excused.contains(&crate::sha256_hex(&bytes)) {
            continue;
        }
        let Some(f) = jd_vfs::Vfs::fingerprint(&device.fs, &root.join(&p)).ok().flatten() else {
            continue;
        };
        let here = f.identity();
        let key = jd_vfs::nfc(&p);
        let at_path: Vec<&jd_core::model::Entry> =
            held_paths.iter().filter(|(q, _)| *q == key).map(|(_, e)| *e).collect();
        if !(trusted && here.is_strong()) {
            if at_path.is_empty() {
                out.push(("unheld", format!("{p:?}")));
            }
            continue;
        }
        let owners: Vec<&&jd_core::model::Entry> =
            files.iter().filter(|e| e.own_file.is_some() && e.owns(here)).collect();
        let live_owners = owners.iter().filter(|e| !e.remote_deleted).count();
        let kind = if live_owners > 1 {
            "twice"
        } else if !owners.is_empty() {
            continue;
        } else if at_path.iter().any(|e| e.synced_placement.is_some()) {
            "path_only"
        } else if !at_path.is_empty() {
            "slot"
        } else {
            "unowned"
        };
        let ids: Vec<i64> = owners.iter().map(|e| e.id.server_id).chain(at_path.iter().map(|e| e.id.server_id)).collect();
        out.push((kind, format!("{p:?} records {ids:?}")));
    }
    out
}
