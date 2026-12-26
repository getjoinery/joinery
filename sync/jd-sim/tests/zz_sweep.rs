//! A random workload, swept over thousands of seeds.
//!
//! `scenarios.rs` holds stories somebody wrote down. This holds the search that
//! finds the ones nobody thought of: a generator that does what the soak rig's
//! personas do — nested folders renamed while work lands inside them,
//! safe-save, folder moves and deletes, duplicated files, two devices reaching
//! for one name, composed and decomposed spellings, case twins — driven over a
//! seed range until something fails.
//!
//! **Every test here is `#[ignore]`d and none runs in the ordinary suite.** A
//! sweep is minutes to hours, and its value is not regression cover: a range
//! that has been swept and fixed is green by construction, so only seeds
//! nothing has run before find anything. Run one by name:
//!
//! ```text
//! cargo test -p jd-sim --test zz_sweep scratch_rich_sweep -- --ignored --nocapture
//! ```
//!
//! The sweeps, by the surface they cover:
//!
//! - `scratch_rich_sweep`, `scratch_night_sweep`, `scratch_dawn_sweep` — Linux,
//!   two and three devices, clean and hostile networks, short and long runs.
//! - `scratch_platform_sweep` — the same workload where the computers disagree
//!   about what a name is: mac+pc, linux+mac, mac+HFS+, and a four-way run.
//!   Case twins and accented spellings only actually collide here; on Linux the
//!   generator has always produced them and they have always been distinct
//!   files.
//!
//! - `scratch_vault_sweep` — the same workload run entirely inside an encrypted
//!   folder every device can open, so every name is a secret, every byte that
//!   leaves is ciphertext, and the hash the server answers with is in a
//!   different domain from the one on disk.
//! - `scratch_vault_platform_sweep` — a vault where the computers disagree
//!   about what a name is. Naming inside a vault is decided entirely on the
//!   client, because the server is holding an opaque id and cannot be a second
//!   opinion about a name it has never seen.
//! - `scratch_vault_one_key_sweep` — a vault only ONE device can open, with the
//!   others working around it. `VAULT=2` on the diagnostics reproduces it;
//!   `VAULT=1` is the everyone-has-the-key shape.
//! - `scratch_vault_fresh_sweep` — vault seeds nothing has run.
//!
//! - `scratch_kill_sweep` — machines that die with work still on their
//!   lists, plaintext and vault, clean and hostile. `KILLS=1` on the
//!   diagnostics reproduces one.
//! - `scratch_kill_platform_sweep` — the same, on disks that disagree about
//!   what a name is, because re-running an op after a kill is where the two
//!   dimensions meet.
//!
//! And the tools for the seed a sweep hands back. All take `SEED`, `STEPS`,
//! `DEVS`, `CHAOS`, `VAULT`, and — for a platform failure — `PLATFORMS` and
//! `NAMES`:
//!
//! - `scratch_one` — run that seed alone and let it panic.
//! - `scratch_dump` — the end state: server tree, every disk, every entry,
//!   every queued op.
//! - `scratch_trace` — `WATCH=<server id>` prints one entry's agreement on
//!   every device after each pass, and `OPS=1` adds each device's plan and exec
//!   report. A dump cannot explain a bug that is about a *transition*; this can.
//!
//! **`NAMES` matters as much as `PLATFORMS`.** A device's name goes into the
//! conflict-copy names it writes, so reproducing a sweep failure under
//! different names reproduces a different run and a different answer.

use jd_sim::net::NetFaults;
use jd_sim::rng::SimRng;
use jd_sim::scenario::{
    assert_converged, assert_no_entry_is_stranded, assert_no_live_orphan_on_the_server,
    assert_nothing_lost, Committed, Platform, World,
};

fn workload(seed: u64, steps: usize, devices: &[&str], chaos: bool) {
    let named: Vec<(&str, Platform)> = devices.iter().map(|n| (*n, Platform::Linux)).collect();
    workload_on(seed, steps, &named, chaos)
}

/// The same workload, on computers that need not all be Linux.
///
/// The generator has always produced composed and decomposed spellings of one
/// word and case twins of one name, because those are what break naming — and
/// on Linux every one of them is simply a different file, so the shapes were
/// generated and never actually collided. A Mac folds the case pair into one
/// slot and an HFS+ volume rewrites the spelling on the way to disk, which is
/// where those names cost something.
/// The world a sweep seed runs in.
///
/// Every diagnostic here builds its world through this, and that is the whole
/// point of it existing: a dump that skipped the chaos hooks reproduced a
/// DIFFERENT run under the same seed, showed a converged tree, and sent an
/// afternoon looking for a defect in the wrong place. A tool that disagrees
/// with the sweep is worse than no tool.
/// The vault folder a vault sweep runs its workload in.
const VAULT_ROOT: &str = "Private";

/// How a sweep's world relates to encryption.
#[derive(Clone, Copy, PartialEq, Eq)]
enum Vault {
    /// No vault at all: the plaintext workload the sweeps have always run.
    None,
    /// One vault, every device holding its key, and the WHOLE workload inside
    /// it -- so every name is a secret and every byte that leaves is ciphertext.
    Shared,
    /// One vault, only the first device holding its key. The others work around
    /// it, and must sync everything outside it perfectly while materializing
    /// nothing inside it.
    ///
    /// This is the asymmetry the soak rig's `no-ciphertext` invariant was
    /// written for and has never once been able to check, because the rig has
    /// no encrypted lane. It is also the only shape that exercises what a
    /// device does with an entry it can see, cannot open, and must not guess
    /// about -- while the tree around it is being renamed, moved and deleted.
    OneKeyHolder,
    /// A vault at the root, every device keyed, AND three folders beside it
    /// whose NAMES the workload trades -- one of the three encrypted.
    ///
    /// The estate has traded names forty thousand times and never once traded a
    /// FOLDER name: action 13's slots are files. That is the whole territory of
    /// Defects AA to AE, and no seed could ever reach it. One of the three
    /// rings is a vault because a plain trade converges whichever way it is
    /// resolved -- only encryption makes custody observable, since it follows
    /// the folder and not the name.
    FolderRings,
}

impl Vault {
    fn any(self) -> bool {
        self != Vault::None
    }
}

/// The sealed body seeded inside the encrypted ring, derived from the seed so
/// the assertion can recompute it without the workload carrying it around.
fn sealed_ring_body(seed: u64) -> Vec<u8> {
    format!("sealed ring content for seed {seed}, which the server may never read").into_bytes()
}

/// The three names the rings trade between. Which folder wears which changes;
/// the SET never does, so trading among them is always a legal move.
const RING_NAMES: [&str; 3] = ["ring-1", "ring-2", "ring-3"];

/// Where a sweep's workload hangs off.
///
/// A shared vault puts everything inside it. A mixed world cannot: the devices
/// with no key have to be able to work, so the workload runs at the root and
/// the key holder reaches into the vault on its own.
fn sweep_root(vault: Vault) -> &'static str {
    if vault == Vault::Shared {
        VAULT_ROOT
    } else {
        ""
    }
}

fn sweep_world(
    seed: u64,
    devices: &[(&str, Platform)],
    steps: usize,
    chaos: bool,
    vault: Vault,
) -> World {
    sweep_world_with(seed, devices, steps, chaos, vault, Swaps::On)
}

/// Whether the chaos arm swaps file names mid-upload. A parameter rather than
/// an environment read, so a frozen seed can pin a world with swaps off
/// without racing every other test in this binary for a process-wide
/// variable; `scratch_arm_one` still reads NOSWAP=1 for ad-hoc runs.
#[derive(Clone, Copy, PartialEq, Eq, Debug)]
enum Swaps {
    On,
    Off,
}

fn sweep_world_with(
    seed: u64,
    devices: &[(&str, Platform)],
    steps: usize,
    chaos: bool,
    vault: Vault,
    swaps: Swaps,
) -> World {
    let mut world = World::of(seed, devices);
    // One vault, every device holding its key, and the whole workload run
    // inside it. Encryption had only ever been tested by hand-written stories
    // that seed, settle, write, settle -- so every encrypted file the engine
    // had ever handled arrived in a calm world and stayed where it was put.
    // None of them was ever renamed while an upload was retrying, moved into a
    // folder another device was deleting, or reached for by two computers at
    // once. That is the whole of what the rig does, and `no-ciphertext` came
    // back `vacuous` on every segment of it because no encrypted entity existed
    // to check.
    //
    // Every device gets the key rather than some, because the asymmetry
    // (one laptop can read the vault, another cannot) already has scenarios of
    // its own; what has never been swept is the ordinary case where they all
    // can and the world is hostile.
    if vault.any() {
        // An encrypted attempt re-encrypts the whole file and runs the upload
        // again, so the fleet needs more passes to get through the same faults.
        // An explicit SETTLE_PASSES still wins, so a failure here can be told
        // apart from a wedge without editing anything.
        if std::env::var("SETTLE_PASSES").is_err() {
            world.settle_passes = jd_sim::scenario::MAX_PASSES_ENCRYPTED;
        }
        let key = jd_sim::SimVault::new(seed);
        let names: Vec<String> = world.devices.iter().map(|d| d.name.clone()).collect();
        // Every device, or only the first. The others are linked accounts that
        // never went through the ceremony -- an ordinary state, not a fault.
        let holders = match vault {
            Vault::OneKeyHolder => &names[..1],
            _ => &names[..],
        };
        for name in holders {
            world.give_vault(name, &key);
        }
        world
            .server
            .set_vault_public_key(jd_sim::server::OWNER_USER_ID, &key.public_key_b64);
        world.server.seed_encrypted_folder(None, VAULT_ROOT);
        // Materialized before the workload starts, on a network that still
        // works. The generator writes straight to paths inside it, and a device
        // that had not yet learned the folder was a vault would make an
        // ordinary directory of that name and send its contents up in the
        // clear -- testing the harness's mistake instead of the engine.
        if vault == Vault::FolderRings {
            // One encrypted, two plain, all beside the vault rather than under
            // it -- the shape Defect AD was: a vault folder and an ordinary
            // folder swapping names. The vault root itself stays out of the
            // trade: the ring trade is over `RING_NAMES` only, and
            // `is_movable` refuses the vault root to every other action, so
            // the rest of the workload can rely on it standing.
            world.server.seed_encrypted_folder(None, RING_NAMES[0]);
            for name in &RING_NAMES[1..] {
                world.server.seed_folder(None, name);
            }
        }
        assert!(
            world.settle().is_some(),
            "seed {seed}: the vault folder should arrive before the workload starts"
        );
        // What the user sealed, by directory, on every disk: the sealed
        // oracle follows these marks through every name trade the run makes.
        // Marked now, after the folders have arrived everywhere and before a
        // single file is written into them. A mark not placed is a probe
        // that never fires, so a disk without the folder is a failure here,
        // not a skip -- the vault on every disk that holds a key, the
        // encrypted ring on every disk of a ring arm.
        for d in &world.devices {
            let mut owed = Vec::new();
            if d.vault().is_some() {
                owed.push(VAULT_ROOT);
            }
            if vault == Vault::FolderRings {
                owed.push(RING_NAMES[0]);
            }
            for name in owed {
                assert!(
                    d.fs.exists(name),
                    "seed {seed}: {} has no {name} to mark sealed before the workload starts",
                    d.name
                );
                d.fs.mark_sealed_dir(name);
            }
        }
        if vault == Vault::FolderRings {
            // Written by a DEVICE, not seeded onto the server. `seed_file` puts
            // plaintext where it is told, so seeding into the encrypted ring
            // would hand the run a leak the engine never made and fail the
            // in-vault assertion on the harness's own setup. Writing it here
            // means it goes up the way the user's files do, and is ciphertext
            // on the server before a single name is traded.
            let writer = world.device(devices[0].0);
            writer.fs.user_write(
                &format!("{}/sealed.txt", RING_NAMES[0]),
                &sealed_ring_body(seed),
            );
            for name in &RING_NAMES[1..] {
                writer
                    .fs
                    .user_write(&format!("{name}/{name}.txt"), name.as_bytes());
            }
            assert!(
                world.settle().is_some(),
                "seed {seed}: the rings should settle before the workload starts"
            );
        }
    }
    // A chaotic world is one where the user is still working, not just one
    // where the network is bad. Uploads finishing against a file that has moved
    // on is the ordinary consequence of an autosave, and it reaches a branch of
    // the client no network fault can. The budget lets the user stop, so the
    // run still has a fixed point to settle to.
    if chaos {
        world.user_saves_during_uploads(8, (steps / 4).max(2) as u64);
        // The other half of "the user is still working": saving the very file a
        // download is putting down, in the window between the engine clearing
        // the path and the file arriving on it. Those bytes are the only copy
        // of themselves and the custody check cannot see them -- written and
        // built over inside one pass, they are in neither of its snapshots --
        // so they are demanded back by hash below.
        if std::env::var("NOLAND").is_err() {
            world.user_saves_while_downloads_land(1, (steps / 4).max(2) as u64);
        }
        // The third way a user moves the disk under a pass, and the one the
        // soak rig does constantly: not writing bytes at all, just exchanging
        // two names. A swap hands each file the other one's inode and the other
        // one's mtime, so it reaches the engine as a rename cycle rather than
        // an edit, with every fingerprint it cached now pointing at the wrong
        // content.
        // `Swaps::Off` turns just this dial off, to test whether a swap
        // CAUSED a wedge rather than merely coinciding with one.
        if swaps == Swaps::On {
            world.user_rearranges_names_during_uploads(1, (steps / 4).max(2) as u64);
        }
        // One machine renaming a folder while another is still building it. The
        // rig does this constantly -- its folder names accumulate suffixes all
        // run -- and until now the simulator never had: every sweep materialised
        // folders whose names stood still while it worked.
        if std::env::var("NOFOLDER").is_err() {
            world.a_folder_is_renamed_while_a_device_creates_it(1, (steps / 4).max(2) as u64);
        }
        // Some of these worlds are served by a box whose refusals say only what
        // went wrong in English, with no marker naming the KIND of refusal.
        // Every refusal the mock sends carries one and so does every refusal the
        // current platform sends, which quietly made "the client can always tell
        // a refused name from a refusal it can do nothing about" an assumption
        // no seed could break. It is not true of a server a version behind, of
        // one endpoint that was missed, or of any refusal invented after this
        // client shipped -- and the soak rig runs against exactly such a box.
        // NOPLAIN=1 turns just this dial off.
        if std::env::var("NOPLAIN").is_err() && seed % 4 == 0 {
            world.server.refuses_without_saying_why(true);
        }
        // And a real disk hands a deleted file's inode straight back to the
        // next file that wants one. Until now every sweep ran on a world where
        // an inode, once used, was never seen again -- which quietly excused
        // the engine from ever being wrong about a recycled one. The soak rig
        // has no such manners.
        for device in &world.devices {
            device.fs.reuse_file_ids(true);
        }
    }
    // The weak control (`specs/drive_file_identity.md`): every disk reports no
    // birth, so every file's identity is weak and the engine reads the disk
    // by its older rules.
    if std::env::var("HIDEBIRTHS").is_ok() || BIRTHS_HIDDEN_HERE.with(|b| b.get()) {
        for device in &world.devices {
            device.fs.hide_births(true);
        }
    }
    // The FAT and exFAT controls (`specs/drive_weak_volume_identity.md`, F1):
    // every disk numbers its files as a USB stick does on one system.
    if let Some(model) = fat_disk() {
        for device in &world.devices {
            device.fs.file_ids(model);
        }
    }
    world
}

thread_local! {
    /// A frozen seed pinned on a FAT disk model sets it here, for its own
    /// thread only: `FATDISK` is process-wide and would re-world every test.
    static FAT_DISK_HERE: std::cell::Cell<Option<jd_sim::FileIds>> = const { std::cell::Cell::new(None) };
    /// The same for a frozen seed pinned with births hidden (`HIDEBIRTHS`).
    static BIRTHS_HIDDEN_HERE: std::cell::Cell<bool> = const { std::cell::Cell::new(false) };
    /// The server's paths once the world has settled, for a frozen seed that
    /// asks what the server ended up holding: set it to `Some` before the run.
    static SERVER_PATHS_HERE: std::cell::RefCell<Option<Vec<String>>> = const { std::cell::RefCell::new(None) };
    /// The ownership census once the world has settled, for a frozen seed
    /// that asks which files were left with no owner: set it to `Some` before
    /// the run.
    static OWNERSHIP_HERE: std::cell::RefCell<Option<jd_sim::scenario::Ownership>> = const { std::cell::RefCell::new(None) };
}

/// The FAT disk model a sweep runs on, from `FATDISK`: `win` (Windows FAT and
/// exFAT), `mac` (macOS FAT32, whose folders keep their identity) or `linux`
/// (Linux FAT and exFAT). macOS exFAT -- files numbered per mount, folders
/// kept -- is pinned by its own scenarios, not swept.
fn fat_disk() -> Option<jd_sim::FileIds> {
    if let Some(model) = FAT_DISK_HERE.with(|m| m.get()) {
        return Some(model);
    }
    match std::env::var("FATDISK").ok()?.as_str() {
        "win" => Some(jd_sim::FileIds::DirectorySlot),
        "mac" => Some(jd_sim::FileIds::DataCluster),
        "linux" => Some(jd_sim::FileIds::MountSession),
        other => panic!("FATDISK={other}: expected win, mac or linux"),
    }
}

/// Which name table the workload draws from.
///
/// `Ordinary` is the table every pinned seed was found under, and it must never
/// change: `leaf` selects by `step % N`, so adding an arm to it remaps every
/// name in every world and silently orphans 93128, 96223, 99674 and the Phase 2
/// seeds. They would still run; they would simply no longer be the worlds they
/// were pinned for, and nothing would say so.
///
/// So a new name class arrives as a new VARIANT used by new arms over new
/// ranges, never as an extra arm in the ordinary table. Same discipline as the
/// NOPLAIN dial, expressed as a parameter rather than an environment variable
/// because arms share a process and an env var would silently re-world them all.
#[derive(Clone, Copy, PartialEq, Eq, Debug)]
enum Names {
    Ordinary,
    /// Names a real user produces that the ordinary table cannot spell. Today:
    /// a file already wearing a conflict-copy-shaped name, which is what
    /// happens when somebody copies a conflict file or restores one from a
    /// backup -- and which lands directly on the conflict-name adoption path.
    Hostile,
    /// Names that are perfectly legal on one computer and cannot be written on
    /// another. `to_local_name` escapes them -- a reserved DOS stem, a character
    /// Windows forbids, a trailing dot Windows silently strips -- so the file
    /// lands under a name that is NOT the one the server holds. Everything
    /// after that has to keep the two apart: the scan must not read the escape
    /// as a rename, a move must carry it, and the peer that can spell the name
    /// properly must go on seeing the original.
    ///
    /// The machinery for this exists and no seed has ever exercised it, because
    /// the ordinary table cannot spell a name any filesystem objects to.
    WindowsHostile,
}

/// Which name table a scratch runner should use, from `NAMECLASS`.
///
/// The sweeps pass `Names` explicitly; this is only so a single seed from a
/// hostile arm can be re-run and dumped by hand.
fn scratch_names() -> Names {
    match std::env::var("NAMECLASS").unwrap_or_default().as_str() {
        "hostile" => Names::Hostile,
        "windows" => Names::WindowsHostile,
        _ => Names::Ordinary,
    }
}

fn workload_on(seed: u64, steps: usize, devices: &[(&str, Platform)], chaos: bool) {
    let _ = workload_core(seed, steps, devices, chaos, Vault::None, false, Names::Ordinary);
}

/// Two folders are about to trade names: record every body pair that trade
/// separates.
///
/// A folder trade moves files, and moving a file separates nothing -- unless
/// the two folders each hold a file with the SAME leaf and different bodies.
/// Then each body ends up standing at the other's full path, and a scan that
/// pairs by path (`scan::pair` rule 1, Defect AD's shape) can hand each record
/// the other's bytes exactly as a file swap does. So those pairs are recorded
/// as swaps, by source, and the coverage line says how many there were; if the
/// workload never produces the state, that count is the proof.
fn record_folder_swap(world: &World, device: &jd_sim::engine::Device, x: &str, y: &str) {
    let under = |dir: &str| -> Vec<(String, Vec<u8>)> {
        device
            .fs
            .all_paths()
            .into_iter()
            .filter(|p| p.starts_with(&format!("{dir}/")))
            .filter_map(|p| device.fs.peek(&p).map(|b| (p[dir.len() + 1..].to_string(), b)))
            .collect()
    };
    let in_y: std::collections::BTreeMap<String, Vec<u8>> = under(y).into_iter().collect();
    let sealed = device.fs.under_sealed_dir(x) || device.fs.under_sealed_dir(y);
    for (rel, body_x) in under(x) {
        if let Some(body_y) = in_y.get(&rel) {
            world.record_swap_pair(&body_x, body_y, "folders", sealed, Some(&device.name));
        }
    }
}

/// Did any one file end up holding two bodies a swap had separated?
///
/// A swap destroys nothing: both bodies are still on the disk when it returns,
/// standing at each other's names. So from that instant those two contents
/// belong to two DIFFERENT files, permanently. Any single server entity whose
/// version history holds BOTH of them was handed a stranger's bytes and
/// recorded them as its own edit -- the damage Defect AI pins on two files,
/// run estate-wide. A user restoring an old version of such a file gets the
/// other file.
///
/// Deliberately narrower than "no chain may hold a stranger's body". A
/// conflict copy legitimately duplicates one body into a second entity, so a
/// shared body proves nothing on its own; holding BOTH SIDES of a swap cannot
/// happen by copying and has no innocent reading. It is blind to poisoning
/// that arrives any other way, and says so: the report is "N swap-separated
/// pairs held by one entity", never "N poisoned chains".
///
/// One residual, counted: it reads version blobs raw, and for a file that was
/// sealed when the swap was made the server holds ciphertext, which never
/// hashes like the plaintext pair. Poisoning that stays inside the vault is
/// invisible here (the sealed oracle sees only the half that crosses the
/// edge); `pairs_sealed` on the coverage line is how many of the recorded
/// pairs this oracle could not judge.
///
/// Reports coverage, because an oracle that checked nothing would look
/// identical to one that found nothing.
fn assert_no_entity_holds_both_sides_of_a_swap(world: &World, custody: Option<&Custody>, seed: u64) {
    let held = swap_mixes(world, seed, custody).held;
    assert!(
        held.is_empty(),
        "seed {seed}: {} swap-separated pair(s) held by one entity: {}",
        held.len(),
        held.join("; ")
    );
}

/// What the chain oracle found: the swap-separated pairs one entity's history
/// holds unexcused, and how many it excused, by why (see below).
struct SwapMixes {
    held: Vec<String>,
    excused_by_issue: usize,
    excused_by_custody: usize,
    excused_unseen: usize,
    excused_before_swap: usize,
}

/// The swap-separated pairs one entity's history holds, and the ones excused.
fn swap_mixes(world: &World, seed: u64, custody: Option<&Custody>) -> SwapMixes {
    let pairs = world.swap_pairs();
    let versions = world.server.all_versions();
    let mut bodies: std::collections::BTreeMap<i64, Vec<Vec<u8>>> = Default::default();
    // The same bodies with the change id each went up under, for the one
    // excuse that asks when.
    let mut dated: std::collections::BTreeMap<i64, Vec<(Vec<u8>, i64)>> = Default::default();
    for v in &versions {
        if let Some(b) = world.server.blob(&v.sha256) {
            bodies.entry(v.file_id).or_default().push(b.clone());
            dated.entry(v.file_id).or_default().push((b, v.change_id));
        }
    }
    // One line per (entity, unordered pair): the same two bodies can be
    // separated more than once, in either order, and that is one poisoning.
    let mut seen: std::collections::BTreeSet<(i64, Vec<u8>, Vec<u8>)> = Default::default();
    let mut held: Vec<String> = Vec::new();
    // A mix the user was told of, on a drive that cannot track renames at all
    // (Windows FAT and exFAT): owner decision 2026-09-29, such drives may work
    // badly but fail loudly. Earned by the drive's kind and by the warning
    // naming this file on the device that could not tell the two apart.
    //
    // Narrow as the fire (a5's C1-C5): the device's own kind is read here, not
    // inferred from the warning (C2); only the per-event warning excuses, never
    // the drive's standing notice (C3); the warning must stand, open, on the
    // device whose scan read the two as crossed, which is the device that sent
    // the mixed versions (C4); and it excuses this entity holding exactly the
    // two bodies it recorded as crossed, nothing else (C1, C5). Excused mixes
    // are counted on the report line, never folded into zero.
    let mut reported: std::collections::BTreeSet<(i64, String, String)> = Default::default();
    let stick_readings = world.stick_readings();
    for d in &world.devices {
        let p = jd_vfs::Vfs::personality(&d.fs);
        // And on a drive whose file ids hold but which cannot tell a save from
        // a swap (owner decision Q3, 2026-11-12: NTFS under Windows, and any
        // such volume without the two stamps): a save read beside the
        // original renamed aside is said the same way, per event
        // (`pass::say_where_a_save_may_have_been_a_swap`). A drive with
        // positional ids is judged by the rule above alone. On one with a
        // tie-break id (a Linux stick, a Mac's FAT32), a mix said per event is
        // excused only where the file read as the save stood on the disk at no
        // earlier pass point of this device (`StickReading`): then its id is
        // as new as a save's would be, and nothing on the disk tells the two
        // apart (owner decision Q2, 2026-12-12). A trade of two files a pass
        // had seen stays a defect: there the id tells them apart (a5's C2).
        let fat_told = p.positional_file_ids && p.id_tie_break == jd_vfs::IdTieBreak::None;
        let cannot_tell = !p.positional_file_ids && !p.tells_saves_from_swaps();
        let stick = p.positional_file_ids && p.id_tie_break != jd_vfs::IdTieBreak::None;
        if !(fat_told || cannot_tell || stick) {
            continue;
        }
        let device_index = world.devices.iter().position(|x| x.name == d.name);
        let unseen_newcomer = |id: i64, a: &str, b: &str| {
            stick_readings
                .iter()
                .any(|r| Some(r.device_index) == device_index && r.record == id && r.sha_a == a && r.sha_b == b && !r.newcomer_seen)
        };
        let told: std::collections::BTreeSet<i64> = d
            .store
            .open_issues()
            .unwrap()
            .into_iter()
            .filter(|i| i.kind == "names_may_have_swapped")
            .filter_map(|i| i.entity.map(|e| e.server_id))
            .collect();
        for (id, a, b) in d.store.swap_reports().unwrap() {
            if told.contains(&id) && (!stick || unseen_newcomer(id, &a, &b)) {
                reported.insert((id, a, b));
            }
        }
    }
    let mut excused = 0usize;
    // A pair a reading took that no scan of the reading device could have
    // told from a save (`UnseenReading`: its own file destroyed and the file
    // it was bound to never seen, or seen only beside it under another name,
    // as a record never sent), with the swap that separated the pair made in
    // that same window. Anything a scan could have seen stays a failure.
    let unseen = world.unseen_readings();
    let mut excused_unseen = 0usize;
    // A mix that is one file's own history: the user wrote BOTH bodies to the
    // file this entity is, and the swap separated a copy of an earlier body
    // from that file's later one (hostile2 74555: written, copied, written
    // again, then the copy and the file traded names). Read from custody's
    // own ledger only -- writes not carried by a copy, keyed to the custody
    // file the entity was learned as, learned once and not ambiguous -- so a
    // mix of bodies the user wrote to two different files always fires.
    //
    // Custody keys a write by the disk's identity where that names one file
    // (`Custody::key_on`): a write made at a path a swap has since traded is
    // credited to the file that now stands there. Where the disk's identity
    // does not name one file it keys by the path, so a write at a traded path
    // is credited to the file the path named before the trade -- the one
    // residual, and only on such disks.
    let mut excused_by_custody = 0usize;
    // A mix older than the swap: both bodies were versions of this entity on
    // the server before the two names were traded, so whatever put them in
    // one history read both before the swap existed (a rename away and a new
    // file at the old name, read as a save; 78401). Keyed on the server, never
    // on when a body was read or planned: a body read before the swap and
    // sent after it still fires. And only while the entity took neither body
    // again after the swap: a side of it misread puts one body back in as a
    // new version, which is the mix the swap makes, older copy or not.
    let mut excused_before_swap = 0usize;
    // Called only where the entity's chain (`bodies`, filled from the same
    // versions as `dated`) holds both bodies, so both went up before the swap
    // exactly when neither went up after it.
    let both_up_before = |id: i64, lo: &[u8], hi: &[u8], at: i64| -> bool {
        let Some(chain) = dated.get(&id) else { return false };
        !chain.iter().any(|(body, change)| *change > at && (body.as_slice() == lo || body.as_slice() == hi))
    };
    let own_history = |id: i64, a: &str, b: &str| -> bool {
        let Some(c) = custody else { return false };
        if c.ambiguous.contains(&id) {
            return false;
        }
        let Some(key) = c.file_of_server.get(&id) else { return false };
        let wrote = |h: &str| c.written.iter().any(|w| !w.carried && w.key == *key && w.hash == h);
        wrote(a) && wrote(b)
    };
    for (pi, p) in pairs.iter().enumerate() {
        let (lo, hi) = if p.a <= p.b { (&p.a, &p.b) } else { (&p.b, &p.a) };
        let (sha_lo, sha_hi) = {
            let (x, y) = (jd_sim::sha256_hex(lo), jd_sim::sha256_hex(hi));
            if x <= y { (x, y) } else { (y, x) }
        };
        for (id, chain) in &bodies {
            if chain.contains(lo) && chain.contains(hi) && reported.contains(&(*id, sha_lo.clone(), sha_hi.clone())) {
                if seen.insert((*id, lo.clone(), hi.clone())) {
                    excused += 1;
                }
                continue;
            }
            if chain.contains(lo) && chain.contains(hi) && own_history(*id, &sha_lo, &sha_hi) {
                if seen.insert((*id, lo.clone(), hi.clone())) {
                    excused_by_custody += 1;
                    eprintln!(
                        "EXCUSED-CUSTODY seed={seed} record={id} bodies={}..{} separated_by={}",
                        &sha_lo[..8],
                        &sha_hi[..8],
                        p.source
                    );
                }
                continue;
            }
            if chain.contains(lo) && chain.contains(hi) {
                // The reading made this mix: it took one body over the other, its
                // own at the window's start, on the device the swap was made on.
                let made_it = |r: &jd_sim::scenario::UnseenReading| {
                    ((r.body == *lo && r.displaced == *hi) || (r.body == *hi && r.displaced == *lo))
                        && p.device == Some(r.device_index)
                        && r.pairs.contains(&pi)
                };
                if let Some(r) = unseen.iter().find(|r| r.record == *id && made_it(r)) {
                    if seen.insert((*id, lo.clone(), hi.clone())) {
                        excused_unseen += 1;
                        eprintln!(
                            "EXCUSED-UNSEEN seed={seed} device={} record={id} from={} to={} window={}..{} separated_by={}",
                            r.device, r.from.0, r.to.0, r.window.0, r.window.1, p.source
                        );
                    }
                    continue;
                }
            }
            if chain.contains(lo) && chain.contains(hi) && both_up_before(*id, lo, hi, p.server_change_at) {
                if seen.insert((*id, lo.clone(), hi.clone())) {
                    excused_before_swap += 1;
                    eprintln!(
                        "EXCUSED-BEFORE-SWAP seed={seed} record={id} bodies={}..{} separated_by={} swap_after_change={}",
                        &sha_lo[..8],
                        &sha_hi[..8],
                        p.source,
                        p.server_change_at
                    );
                }
                continue;
            }
            if chain.contains(lo) && chain.contains(hi) && seen.insert((*id, lo.clone(), hi.clone())) {
                held.push(format!(
                    "file {id} holds {:?} and {:?} (separated by {})",
                    String::from_utf8_lossy(lo),
                    String::from_utf8_lossy(hi),
                    p.source
                ));
            }
        }
    }
    let by_source = |src: &str| pairs.iter().filter(|p| p.source == src).count();
    eprintln!(
        "CHAIN-ORACLE seed={seed} pairs={} chaos={} slots={} rotation={} folders={} \
         pairs_sealed={} entities_with_versions={} versions={} held_by_one_entity={} excused_by_issue={excused} excused_unseen={excused_unseen} excused_by_custody={excused_by_custody} excused_before_swap={excused_before_swap}",
        pairs.len(),
        by_source("chaos"),
        by_source("slots"),
        by_source("rotation"),
        by_source("folders"),
        pairs.iter().filter(|p| p.sealed).count(),
        bodies.len(),
        versions.len(),
        held.len()
    );
    SwapMixes { held, excused_by_issue: excused, excused_by_custody, excused_unseen, excused_before_swap }
}

/// Where the user put each file: the custody oracle's record of intent.
///
/// `reference_estate_oracle_blind_to_custody`: convergence and no-loss cannot
/// see right-bytes-wrong-folder (Defects AA, AB, AC), and the 09-05 attempt
/// failed because it had to FIND each file again after settling, by hash or
/// by path, and no such handle survives. The handle that does survive is a
/// server FOLDER id, learned while the workload runs (`specs/drive_sync_reset.md`
/// WP1d). So:
///
/// - A folder is held by `(device, directory birth)`. A birth, not an id: the
///   chaos arms recycle ids, and a handle keyed by id would expect the folder
///   that inherited an id to hold the dead folder's files.
/// - It is LEARNED once, at the first pass point on that device after it was
///   written into, from the record the device's store believes stands at the
///   directory's current path -- a store read, no dice, no engine call. Never
///   relearned: a later mis-pairing then shows as files under the wrong id
///   instead of being absorbed as the new truth. A handle still unlearned at
///   settle is learned then and counted `late`; a path two records claim is
///   `deferred` to the next pass point rather than guessed, and one still
///   claimed twice at settle stays unlearned (`undecided`).
/// - Intent is per FILE, and a file's candidates are every folder the workload
///   ever placed it in, on any device. Per-file union rather than per-body
///   latest because one legitimate race would fire otherwise: E edits `p` in
///   F1 while D moves `p` to F2, and the edit rightly follows the entity to
///   F2. The chaos name-swapper exchanges any two files across folders by the
///   harness's own hand; its recorded pairs union the two files' candidates,
///   and give every body of a swapped file the folder it was swapped into.
/// - A path means the file standing at it ON THAT DEVICE. Devices differ until
///   they sync: a slot swap on one leaves the other's slots as they were, and
///   its user's next move of `slot-1` moves the file that was always there.
///   So a file the workload has touched on a device is known there by the
///   disk's id for it, which its user's renames and saves keep, and the
///   shared path map (aliases across devices) answers only for a file
///   neither the device's user touched nor a learned landing names.
/// - A file the engine LAID (a download's commit) is named at the pass point
///   right after its pass, before any user can act on it: the record that
///   owns that file id on this device is the one it was laid for, and its
///   server id names the file -- learned once per server id, from the first
///   pass point at which a record owns a file the workload touched. Read off
///   the engine's belief exactly as the folder handles are, so a later
///   mis-pairing still shows. Several server ids may name one file (a
///   re-mint after a remote delete).
///
/// The check, after settling, over every LIVE server file whose body the
/// workload wrote: the folder it stands in is one of its candidates. Read
/// [`assert_every_file_is_in_a_folder_the_user_put_it_in`] for the classes a
/// fire is sorted into before it is called misplaced.
#[derive(Default)]
struct Custody {
    /// Every directory the workload wrote into, by (device index, birth), and
    /// the server folder learned for it: `None` = not learned yet, `Some(None)`
    /// = the drive root.
    handles: std::collections::BTreeMap<(usize, u64), Option<Option<i64>>>,
    /// Learned only once the world had settled, so from the engine's final
    /// belief rather than its first.
    late: std::collections::BTreeSet<(usize, u64)>,
    /// Pass points at which a handle was left unlearned because two records
    /// claimed its path.
    deferred: usize,
    /// Handles still claimed by two records when the world settled. Never
    /// learned: a belief taken on ambiguity would be a permanent false fire,
    /// so the bodies under such a directory go unjudged instead.
    undecided: std::collections::BTreeSet<(usize, u64)>,
    /// A path as the workload knows it -> the file it means. Aliases are kept
    /// across renames, since the other device still knows the old spelling.
    file_of_path: std::collections::HashMap<String, usize>,
    /// (device index, the disk's file id, the disk's own birth for it) -> the
    /// file it is, for files the workload touched on that device. By the pair:
    /// an id is reused once its file is gone, and a new file on it is not the
    /// old one.
    file_of_id: std::collections::HashMap<(usize, u64, u64), usize>,
    /// Server file id -> the file it is, learned once.
    file_of_server: std::collections::HashMap<i64, usize>,
    /// Per device, how many of its landings have been read.
    landings_read: std::collections::HashMap<usize, usize>,
    /// Server ids a record owned under two different files the workload
    /// touched: the engine bound a record to a file other than the one it was
    /// learned from. Such an id names nothing -- unlearned, never learned
    /// again, and every landing named through it falls back to the path map
    /// -- and its count is reported (`learn_conflicts`). What the user had
    /// already done to such a landing (a write or a move) keeps the key it
    /// was credited to; no verdict in the round-2 flips rests on that,
    /// checked by re-running them with the id never learned.
    ambiguous: std::collections::BTreeSet<i64>,
    /// Which landings were named through which server id.
    landed_via: std::collections::HashMap<(usize, u64, u64), i64>,
    /// Per file, every handle it was placed in.
    placed: Vec<Vec<(usize, u64)>>,
    /// Every body the workload wrote, by hash, with the file it was written to.
    intents: Vec<(String, usize)>,
    /// Server folders the USER deleted (a directory removed by the workload's
    /// hand, resolved to its folder at the moment of removal: the handle if
    /// learned, else the record the store places at the path). Read by the
    /// rescue net's bar: a rescue from a folder in this set is the net's
    /// legitimate shape, whichever device rescued.
    user_removed_folders: std::collections::BTreeSet<i64>,
    /// Directories the user removed that resolved to no folder at the
    /// time -- never learned, never recorded -- so a rescue from one cannot
    /// be attributed either way.
    removal_unattributed: usize,
    /// Chaos swaps whose directories have been given handles.
    swaps_noted: usize,
    /// Every body the workload wrote, in the order of the user's acts: the
    /// subjects of the edit oracle
    /// ([`assert_no_edit_was_lost_to_an_act_that_never_saw_it`]).
    written: Vec<Written>,
    /// Per device, every body its disk was seen holding: written there by the
    /// user, or standing there at a pass point.
    held: std::collections::HashMap<usize, std::collections::HashSet<String>>,
    /// Per server folder the user deleted, who deleted it and every body that
    /// device's disk had been seen holding by then.
    removed_by: std::collections::BTreeMap<i64, Vec<(usize, std::collections::HashSet<String>)>>,
    /// Every directory on every device, by (device index, birth), and the
    /// first folder a learn point saw it as -- every directory, not only the
    /// handles the workload wrote into.
    dir_first: std::collections::BTreeMap<(usize, u64), (i64, u64)>,
    /// Every folder id any learn point has seen, with the learn point that
    /// first saw it.
    folders_seen: std::collections::BTreeMap<i64, u64>,
    /// Learn points so far, the clock the two maps above are read in.
    learn_points: u64,
    /// A folder the engine minted in a gone one's place: a directory first
    /// seen as the gone folder now carries a folder no learn point had seen
    /// before (`restore_remotely`'s new folder for a folder moved here and
    /// deleted there, clean2 84369). The only way two folders join for the
    /// verdict, and only while the server has let the first go
    /// (`assert_every_file_is_in_a_folder_the_user_put_it_in`), and only to a
    /// folder the device whose directory it is created -- `restore_remotely`
    /// mints it there; a folder another device made at that path and this
    /// one learned from the feed is not minted in anything's place. A
    /// directory re-bound to a folder already known stays a misplacement.
    /// Each edge also moves the directory's first sighting on to the folder
    /// minted, so a directory remade twice chains (505 -> 509 -> 512) rather
    /// than fanning out from its first folder. Read against the directory's
    /// FIRST sighting: a directory first placed late (earlier learn points
    /// saw several folders at its path, or none) can refuse a successor first
    /// seen in between -- a false fire, never a false pass.
    successors: std::collections::BTreeMap<i64, std::collections::BTreeSet<(i64, usize)>>,
    /// New files the user wrote with the bytes of a file standing on the same
    /// disk, not yet seen by a pass there ([`Custody::copy_reads_as_move`]).
    copies: Vec<UserCopy>,
}

/// A file the user wrote as a copy of another on the same disk: where each
/// stands now (kept through the user's renames of either) and the file each is.
struct UserCopy {
    device: usize,
    original: String,
    original_key: usize,
    path: String,
    key: usize,
    hash: String,
}

/// One body the workload wrote: what, to which file, where, and when among
/// the user's acts.
struct Written {
    hash: String,
    key: usize,
    order: u64,
    device: usize,
    path: String,
    /// A copy the scan reads as its original moved
    /// ([`Custody::copy_reads_as_move`]): the original's bytes carried to a
    /// new place, so no body of the file's own and no later edit of it.
    carried: bool,
}

impl Custody {
    fn handle_of(&mut self, di: usize, device: &jd_sim::engine::Device, dir: &str) -> Option<(usize, u64)> {
        let birth = device.fs.birth_of(dir)?;
        self.handles.entry((di, birth)).or_insert(None);
        Some((di, birth))
    }

    /// Can a file on this disk be followed by what the disk knows it as? By
    /// its id and birth where the pair names one file; by its id alone where
    /// that does (local NTFS: a name taken again hands its birth to the next
    /// file, but a freed record comes back with its sequence raised). Else by
    /// path alone, and a path follows no rename the engine makes: a file set
    /// aside as a conflict copy left its path to the one that landed, and the
    /// user's next act there was held against the file set aside.
    fn trackable(device: &jd_sim::engine::Device) -> bool {
        device.fs.identity_is_unique() || device.fs.ids_alone_name_files()
    }

    /// A file's identity as followed here (`trackable`): the birth dropped
    /// where it names a slot rather than a file.
    fn tracked(device: &jd_sim::engine::Device, id: u64, birth: u64) -> (u64, u64) {
        if device.fs.identity_is_unique() {
            (id, birth)
        } else {
            (id, 0)
        }
    }

    fn identity(device: &jd_sim::engine::Device, path: &str) -> Option<(u64, u64)> {
        let (id, birth) = device.fs.true_identity_of(path).filter(|_| Self::trackable(device))?;
        Some(Self::tracked(device, id, birth))
    }

    fn parent_of(path: &str) -> &str {
        path.rsplit_once('/').map(|(d, _)| d).unwrap_or("")
    }

    fn file_key(&mut self, path: &str) -> usize {
        if let Some(k) = self.file_of_path.get(path) {
            return *k;
        }
        let k = self.placed.len();
        self.placed.push(Vec::new());
        self.file_of_path.insert(path.to_string(), k);
        k
    }

    /// The file the user means at `path` on this device, which stands there
    /// now (each caller asks after its own write or rename): known by its id
    /// if the workload touched it here, else by the shared path map.
    fn key_on(&mut self, di: usize, device: &jd_sim::engine::Device, path: &str, by_path: &str) -> usize {
        // By identity only where the disk's identity names one file; else
        // by the path map alone.
        let id = Self::identity(device, path);
        let key = match id.and_then(|(id, birth)| self.file_of_id.get(&(di, id, birth))) {
            Some(k) => *k,
            None => self.file_key(by_path),
        };
        if let Some((id, birth)) = id {
            self.file_of_id.insert((di, id, birth), key);
        }
        key
    }

    /// The user wrote `body` at `path` on this device; called after the write.
    fn wrote(&mut self, di: usize, device: &jd_sim::engine::Device, path: &str, body: &[u8]) {
        let key = self.key_on(di, device, path, path);
        let minted = self.placed[key].is_empty();
        if let Some(h) = self.handle_of(di, device, Self::parent_of(path)) {
            self.placed[key].push(h);
        }
        let hash = jd_sim::sha256_hex(body);
        if minted {
            self.note_copy(di, device, path, key, &hash);
        }
        self.held.entry(di).or_default().insert(hash.clone());
        self.written.push(Written {
            hash: hash.clone(),
            key,
            order: device.fs.last_user_write_order().unwrap_or(0),
            device: di,
            path: path.to_string(),
            carried: false,
        });
        self.intents.push((hash, key));
    }

    /// The user renamed the file at `from` to `to` on this device; called after.
    fn moved(&mut self, di: usize, device: &jd_sim::engine::Device, from: &str, to: &str) {
        self.follow_copies(di, &[(from, to)]);
        let key = self.key_on(di, device, to, from);
        self.file_of_path.insert(to.to_string(), key);
        if let Some(h) = self.handle_of(di, device, Self::parent_of(to)) {
            self.placed[key].push(h);
        }
    }

    /// A file the user just minted at `path` holds the bytes of exactly one
    /// tracked file standing elsewhere on this disk: a copy, noted until a
    /// pass here sees it.
    fn note_copy(&mut self, di: usize, device: &jd_sim::engine::Device, path: &str, key: usize, hash: &str) {
        let twins: Vec<String> = device
            .fs
            .all_paths()
            .into_iter()
            .filter(|p| p != path)
            .filter(|p| device.fs.peek(p).is_some_and(|b| jd_sim::sha256_hex(&b) == hash))
            .collect();
        let [twin] = twins.as_slice() else { return };
        let by_id = device
            .fs
            .true_identity_of(twin)
            .filter(|_| Self::trackable(device))
            .map(|(id, birth)| Self::tracked(device, id, birth))
            .and_then(|(id, birth)| self.file_of_id.get(&(di, id, birth)));
        let Some(original_key) = by_id.or_else(|| self.file_of_path.get(twin.as_str())).copied() else {
            return;
        };
        self.copies.push(UserCopy {
            device: di,
            original: twin.clone(),
            original_key,
            path: path.to_string(),
            key,
            hash: hash.to_string(),
        });
    }

    /// The user is about to remove files on this device: those `going` names.
    /// An original going while its one copy stands, both with the bytes they
    /// had when the copy was made and no pass here between, is a move on this
    /// disk -- what a file manager or a backup tool does, and nothing a scan
    /// can tell apart from one, by identity or by bytes
    /// (`a_move_is_recognized_by_content_even_when_the_inode_changed`). So
    /// the original is placed where the copy stands, and the copy is the
    /// original from here on: its folder, its intents, every act on it later,
    /// and its write in the edit ledger, there marked carried -- the bytes the
    /// original already had, so neither a new body of the file nor a later
    /// edit of it. A folder renamed between the copy and the delete leaves a
    /// note naming paths that no longer stand, and the rule stands down: the
    /// folder oracle then fires as it would have, visibly.
    fn copy_reads_as_move(&mut self, di: usize, device: &jd_sim::engine::Device, going: impl Fn(&str) -> bool) {
        let holds = |path: &str, hash: &str| device.fs.peek(path).is_some_and(|b| jd_sim::sha256_hex(&b) == hash);
        let mut moves: std::collections::BTreeMap<String, Vec<usize>> = std::collections::BTreeMap::new();
        for (i, c) in self.copies.iter().enumerate().filter(|(_, c)| c.device == di && going(&c.original)) {
            let both_as_made = holds(&c.original, &c.hash) && holds(&c.path, &c.hash) && !going(&c.path);
            let entry = moves.entry(c.original.clone()).or_default();
            if both_as_made {
                entry.push(i);
            }
        }
        for copies in moves.values() {
            let [i] = copies.as_slice() else { continue };
            let (copy, original) = (self.copies[*i].key, self.copies[*i].original_key);
            let to = self.placed[copy].clone();
            self.placed[original].extend(to);
            for (_, k) in self.intents.iter_mut().filter(|(_, k)| *k == copy) {
                *k = original;
            }
            for k in self.file_of_path.values_mut().filter(|k| **k == copy) {
                *k = original;
            }
            for k in self.file_of_id.values_mut().filter(|k| **k == copy) {
                *k = original;
            }
            let hash = self.copies[*i].hash.clone();
            for w in self.written.iter_mut().filter(|w| w.key == copy && w.hash == hash) {
                w.key = original;
                w.carried = true;
            }
        }
        self.copies.retain(|c| c.device != di || !moves.contains_key(&c.original));
    }

    /// The user renamed `from` to `to` on this device: a noted copy, or its
    /// original, stands at the new name.
    fn follow_copies(&mut self, di: usize, moves: &[(&str, &str)]) {
        for c in self.copies.iter_mut().filter(|c| c.device == di) {
            if let Some((_, to)) = moves.iter().find(|(from, _)| *from == c.original) {
                c.original = to.to_string();
            }
            if let Some((_, to)) = moves.iter().find(|(from, _)| *from == c.path) {
                c.path = to.to_string();
            }
        }
    }

    /// The user is about to remove the file at `path` on this device.
    fn removing_file(&mut self, di: usize, device: &jd_sim::engine::Device, path: &str) {
        self.copy_reads_as_move(di, device, |p| p == path);
    }

    /// The user is about to remove the directory at `path` (and everything
    /// under it) on this device. Every directory of the subtree is resolved
    /// to its server folder now, while it stands.
    fn removing(&mut self, di: usize, device: &jd_sim::engine::Device, path: &str) {
        let under = format!("{path}/");
        self.copy_reads_as_move(di, device, |p| p.starts_with(&under));
        let mut dirs: Vec<String> = device
            .fs
            .all_paths()
            .into_iter()
            .filter(|p| p.starts_with(&format!("{path}/")) && device.fs.peek(p).is_none())
            .collect();
        dirs.push(path.to_string());
        for d in dirs {
            let learned = device
                .fs
                .birth_of(&d)
                .and_then(|b| self.handles.get(&(di, b)).copied().flatten())
                .flatten();
            // The handle; else the record the store places here; else the
            // folder the store merely NAMES here -- a directory the user
            // made under a name the server was already bringing is adopted
            // as that folder by the next scan, and removed first it is that
            // folder's directory the user deleted.
            let id = learned
                .or_else(|| match jd_sim::scenario::folder_record_at(device, &d) {
                    jd_sim::scenario::FolderAt::One(id) => Some(id),
                    _ => None,
                })
                .or_else(|| jd_sim::scenario::folder_named_at(device, &d));
            match id {
                Some(id) => {
                    self.user_removed_folders.insert(id);
                    let mut had = self.held.get(&di).cloned().unwrap_or_default();
                    had.extend(jd_sim::scenario::disk_tree(device).into_values().flatten());
                    self.removed_by.entry(id).or_default().push((di, had));
                }
                None => self.removal_unattributed += 1,
            }
        }
    }

    /// Files exchanged names in one motion (a slot swap or rotation): after
    /// it, each destination path means the file that stood at its source.
    /// Set together, because the sources are also the destinations.
    fn rotated(&mut self, di: usize, device: &jd_sim::engine::Device, moves: &[(&str, &str)]) {
        self.follow_copies(di, moves);
        let keys: Vec<usize> = moves.iter().map(|(from, to)| self.key_on(di, device, to, from)).collect();
        for ((_, to), key) in moves.iter().zip(keys) {
            self.file_of_path.insert(to.to_string(), key);
        }
    }

    /// Every directory standing on this disk gets a handle now, and every
    /// file standing on it is an intent: the setup's ring files were put in
    /// their rings by the user as much as anything the workload writes.
    /// Called before the workload starts, when the world is settled and the
    /// engine's belief about every directory is the one it materialized it
    /// from.
    fn adopt_standing(&mut self, di: usize, device: &jd_sim::engine::Device) {
        self.handle_of(di, device, "");
        for p in device.fs.all_paths() {
            match device.fs.peek(&p) {
                Some(body) => self.wrote(di, device, &p, &body),
                None => {
                    self.handle_of(di, device, &p);
                }
            }
        }
    }

    /// Bodies the harness wrote by its own hand mid-pass (the chaos save
    /// hooks) are not in the ledger; attributed here, after the fact, to the
    /// folder they were written into and to the file written to, so a body
    /// the chaos swapper then exchanged with a user's file carries that
    /// file's candidates across. The file is the one this disk's identity
    /// names when custody knows it (an engine rename may have put another
    /// record's file at a path the shared map still gives to the file once
    /// there, ring 75664); otherwise the one the shared path map names at
    /// the path. The identity replaces the path map's answer, it is not
    /// added to it: the save went to one file. A save that made its file
    /// is credited to that new file alone, whatever the path map names at
    /// that name: a file another device holds there whose download was
    /// landing (onekey 78463, winname 124023), or this disk's own file the
    /// engine had just moved out of the name (winname 123840). Where the
    /// path map names no file, each file the hand made at one name stands
    /// alone instead of sharing one key (doc-29.txt, 123840). The folder is
    /// the one that
    /// counts: the path map names one file for every device, and the file it
    /// names may stand in another device's folder of that name
    /// (longhostile-3dev 61066).
    fn attribute_harness_writes(&mut self, world: &World) {
        let known: std::collections::HashSet<String> =
            self.intents.iter().map(|(h, _)| h.clone()).collect();
        for (di, d) in world.devices.iter().enumerate() {
            for w in d.fs.user_writes() {
                if known.contains(&w.sha256) {
                    continue;
                }
                // The folder it was written into, by the birth read at the
                // write: read by its path now, a rotation since had given
                // that name to another folder, and the file the engine kept
                // where the user put it read as misplaced (shown kill2
                // 75111).
                let at_write = w.parent_birth.map(|b| {
                    self.handles.entry((di, b)).or_insert(None);
                    (di, b)
                });
                // Its folder is gone before this could read it (a folder the
                // engine trashed, the rescue net emptying it): an unknown
                // candidate, never an empty set -- an empty set reads as
                // known and lends nothing to a chaos swap partner (hostile2
                // 74424).
                let here = at_write.or_else(|| self.handle_of(di, d, Self::parent_of(&w.path))).unwrap_or((di, u64::MAX));
                // The file written to, by the identity a scan follows it by
                // where this disk's identity names one file; else the file
                // the shared path map names at that path. The path map names
                // one file for every device, and on this disk another file
                // may stand at that name: a record's own file that the engine
                // laid there, which the chaos swapper then carried into
                // another folder, its later versions with it (plat3 75664).
                let by_identity = w
                    .identity
                    .filter(|_| Self::trackable(d))
                    .map(|(id, birth)| Self::tracked(d, id, birth))
                    .and_then(|(id, birth)| self.file_of_id.get(&(di, id, birth)).copied());
                let by_path = if w.created { None } else { self.file_of_path.get(&w.path).copied() };
                match by_identity.or(by_path) {
                    Some(k) => {
                        self.intents.push((w.sha256.clone(), k));
                        let own = self.placed.len();
                        self.placed.push(vec![here]);
                        self.intents.push((w.sha256.clone(), own));
                    }
                    None if w.created => {
                        let own = self.placed.len();
                        self.placed.push(vec![here]);
                        self.intents.push((w.sha256.clone(), own));
                    }
                    None => {
                        let k = self.file_key(&w.path);
                        self.placed[k].push(here);
                        self.intents.push((w.sha256.clone(), k));
                    }
                }
            }
        }
    }

    /// Every directory a chaos swap exchanged bodies across gets a handle, to
    /// be learned at the next pass point on its device like any other: the
    /// directory may be one the engine made, which the workload never wrote
    /// into. Called before every learn.
    fn note_swaps(&mut self, world: &World) {
        let pairs = world.swap_pairs();
        for p in &pairs[self.swaps_noted.min(pairs.len())..] {
            let Some(s) = p.stood_in else { continue };
            for birth in [s.a, s.b].into_iter().flatten() {
                self.handles.entry((s.device, birth)).or_insert(None);
            }
        }
        self.swaps_noted = pairs.len();
    }

    /// A pass point on this device: learn every handle of its that is still
    /// unlearned and still standing.
    /// A pass point on this device, for files: every server id a record here
    /// holds for a file the workload touched is learned (once), and then every
    /// file the engine laid since the last pass point is named by the record
    /// that owns it, if that record's server id is learned.
    fn learn_files(&mut self, di: usize, device: &jd_sim::engine::Device) {
        if !Self::trackable(device) {
            return;
        }
        // A record's own file, by the disk's own identity for it: the file
        // standing on this disk under that id now.
        let live = device.fs.true_identities();
        let owner_of: std::collections::HashMap<(u64, u64), i64> = device
            .store
            .every_entry()
            .unwrap_or_default()
            .into_iter()
            .filter(|e| e.id.entity_type == jd_core::model::EntityType::File && e.id.server_id > 0)
            .filter_map(|e| {
                let o = e.own_file.filter(|o| o.file_id != 0)?;
                Some((Self::tracked(device, o.file_id, *live.get(&o.file_id)?), e.id.server_id))
            })
            .collect();
        // In order, so what is learned never hangs on a map's iteration.
        let mut mine: Vec<((u64, u64), usize)> = self
            .file_of_id
            .iter()
            .filter(|((d, _, _), _)| *d == di)
            .map(|((_, fid, birth), key)| ((*fid, *birth), *key))
            .collect();
        mine.sort();
        for ((fid, birth), key) in mine {
            let Some(sid) = owner_of.get(&(fid, birth)).copied() else { continue };
            if self.ambiguous.contains(&sid) {
                continue;
            }
            let learned = *self.file_of_server.entry(sid).or_insert(key);
            if learned != key {
                eprintln!("LEARN-CONFLICT device={di} server_id={sid} file=({fid}, {birth}) is key {key}, learned as key {learned}");
                self.ambiguous.insert(sid);
                self.file_of_server.remove(&sid);
                let named: Vec<(usize, u64, u64)> =
                    self.landed_via.iter().filter(|(_, s)| **s == sid).map(|(k, _)| *k).collect();
                for k in named {
                    self.landed_via.remove(&k);
                    self.file_of_id.remove(&k);
                }
            }
        }
        let from = self.landings_read.get(&di).copied().unwrap_or(0);
        let laid = device.fs.landed_since(from);
        self.landings_read.insert(di, from + laid.len());
        for (fid, birth) in laid.into_iter().map(|(id, birth)| Self::tracked(device, id, birth)) {
            if self.file_of_id.contains_key(&(di, fid, birth)) {
                continue;
            }
            let Some(sid) = owner_of.get(&(fid, birth)).copied() else { continue };
            if let Some(key) = self.file_of_server.get(&sid).copied() {
                self.file_of_id.insert((di, fid, birth), key);
                self.landed_via.insert((di, fid, birth), sid);
            }
        }
    }

    fn learn(&mut self, di: usize, device: &jd_sim::engine::Device, late: bool) {
        self.copies.retain(|c| c.device != di);
        let held = self.held.entry(di).or_default();
        held.extend(jd_sim::scenario::disk_tree(device).into_values().flatten());
        self.learn_files(di, device);
        let unlearned: Vec<u64> = self
            .handles
            .iter()
            .filter(|((d, _), v)| *d == di && v.is_none())
            .map(|((_, b), _)| *b)
            .collect();
        for birth in unlearned {
            let Some(path) = device.fs.path_of_birth(birth) else {
                continue;
            };
            let learned = match jd_sim::scenario::folder_record_at(device, &path) {
                jd_sim::scenario::FolderAt::Root => Some(None),
                jd_sim::scenario::FolderAt::One(id) => Some(Some(id)),
                jd_sim::scenario::FolderAt::Several(_) => {
                    if late {
                        self.undecided.insert((di, birth));
                    } else {
                        self.deferred += 1;
                    }
                    None
                }
                jd_sim::scenario::FolderAt::Nothing => None,
            };
            if learned.is_some() {
                self.handles.insert((di, birth), learned);
                if late {
                    self.late.insert((di, birth));
                }
            }
        }
        // Successors: a folder first seen after the directory was first seen
        // as the gone one is new to it; one known by then is not.
        self.learn_points += 1;
        let at = self.learn_points;
        for path in device.fs.all_paths() {
            if device.fs.peek(&path).is_some() {
                continue;
            }
            let Some(birth) = device.fs.birth_of(&path) else {
                continue;
            };
            let jd_sim::scenario::FolderAt::One(now) = jd_sim::scenario::folder_record_at(device, &path) else {
                continue;
            };
            let now_first_seen = *self.folders_seen.entry(now).or_insert(at);
            match self.dir_first.get(&(di, birth)).copied() {
                None => {
                    self.dir_first.insert((di, birth), (now, at));
                }
                Some((first, dir_seen)) if first > 0 && first != now && now_first_seen > dir_seen => {
                    let gone = device
                        .store
                        .get_entry(jd_core::EntityId::folder(first))
                        .unwrap()
                        .map_or(true, |e| e.remote_deleted);
                    if gone {
                        self.successors.entry(first).or_default().insert((now, di));
                        self.dir_first.insert((di, birth), (now, at));
                    }
                }
                _ => {}
            }
        }
    }
}

/// The rescue net's bar (the reset's WP3): it fires only when the USER
/// deleted the folder. Every rescue issue on every device, against the
/// folders the workload removed anywhere in the world -- the cross-device
/// shape (deleted on one device, a never-uploaded file rescued on another on
/// the feed's word) is the net's legitimate shape too. Counted and printed on
/// the custody line, never asserted: a nonzero is a finding to trace, as C3
/// was, not a verdict.
fn rescues_from_folders_the_user_never_deleted(world: &World, custody: &Custody) -> Vec<String> {
    let folders: std::collections::BTreeMap<i64, jd_sim::server::FolderFact> =
        world.server.folders().into_iter().map(|f| (f.id, f)).collect();
    let mut out = Vec::new();
    for d in &world.devices {
        for issue in d.store.open_issues().unwrap() {
            if !matches!(issue.kind.as_str(), "rescued_from_trash" | "sealed_not_rescued") {
                continue;
            }
            let Some(entity) = issue.entity else { continue };
            if !custody.user_removed_folders.contains(&entity.server_id) {
                out.push(format!(
                    "{} {} on folder {} ({})",
                    d.name,
                    issue.kind,
                    entity.server_id,
                    folders.get(&entity.server_id).map(|f| f.name.as_str()).unwrap_or("?")
                ));
            }
        }
    }
    out
}

/// The rescue net's bar can tell a rescue the user caused from one they did
/// not, across devices: the user deletes the folder on pc while mac holds a
/// never-uploaded file in it, and mac's rescue on the feed's word counts
/// zero; the same rescue after another hand trashed the folder on the server
/// counts one and names it.
#[test]
fn the_rescue_nets_bar_knows_whose_delete_it_was() {
    let rescue_after = |the_user_deletes_it: bool| -> (usize, Vec<String>) {
        let world = World::of(9_952, &[("mac", Platform::Linux), ("pc", Platform::Linux)]);
        let mac = world.device("mac");
        let pc = world.device("pc");
        pc.fs.user_mkdir("Folder");
        pc.fs.user_write("Folder/theirs.txt", b"pc's file, synced");
        assert!(world.settle().is_some());
        let mut custody = Custody::default();
        for (di, d) in world.devices.iter().enumerate() {
            custody.adopt_standing(di, d);
            custody.learn(di, d, false);
        }
        mac.fs.user_write("Folder/mine.txt", b"never uploaded before the folder goes");
        custody.wrote(0, mac, "Folder/mine.txt", b"never uploaded before the folder goes");
        if the_user_deletes_it {
            custody.removing(1, pc, "Folder");
            pc.fs.user_remove("Folder");
            world.pass(pc);
        } else {
            let id = world.server.folder_id_at("Folder").unwrap();
            world
                .server
                .action("drive_trash", &serde_json::json!({ "entity_type": "folder", "entity_id": id }))
                .unwrap();
        }
        assert!(world.settle().is_some());
        let rescues = mac
            .store
            .open_issues()
            .unwrap()
            .iter()
            .filter(|i| i.kind == "rescued_from_trash")
            .count();
        (rescues, rescues_from_folders_the_user_never_deleted(&world, &custody))
    };
    let (rescues, outside) = rescue_after(true);
    assert_eq!(rescues, 1, "mac did not rescue its never-uploaded file");
    assert!(outside.is_empty(), "the user's own delete on pc was counted against the net: {outside:?}");
    let (rescues, outside) = rescue_after(false);
    assert_eq!(rescues, 1, "mac did not rescue its never-uploaded file");
    assert_eq!(outside.len(), 1, "a rescue from a folder nobody deleted here was not counted: {outside:?}");
    assert!(outside[0].contains("Folder"), "the line does not name the folder: {outside:?}");
}

/// Every live file whose body the user wrote stands in a folder the user put
/// that file in. See [`Custody`] for what "put" means and how a folder is
/// known.
///
/// A fire is sorted before it is called misplaced, because two designed
/// custody changes and one known residual stand on the same signature:
///
/// - `rescued`: a candidate folder is trashed on the server and the file
///   stands under one of that folder's ancestors -- the rescue net moving a
///   never-uploaded file out of a folder the user deleted, by design.
/// - `reminted`: on some device the folder the file stands in resolves to the
///   very directory whose handle was learned as a candidate -- one birth, two
///   server ids, the plain directory re-minted under a new id that the reset
///   spec states as WP2's residual. A vault directory minted plain has the
///   same signature and is a leak; the sealed oracle fires there too.
/// - `misplaced`: none of the above. Right bytes, wrong folder.
///
/// Blind, and says so on its line: a body the workload did not write (chaos
/// saves, landing saves) has no intent; a file whose candidates are several
/// folders (moved between them by the user) cannot discriminate; a directory
/// learned after an engine mis-pairing inherits that belief; a sealed file no
/// key opens is skipped.
/// A file the user carried from a plain folder into a vault folder goes up
/// sealed, and the plain copy its record was on the server goes to the trash:
/// left live, the user's file is in the clear on the server at a place they
/// took it from. Not where that copy changed since (an edit made elsewhere
/// beats the delete the carry is), not where the user carried the file back
/// out of every vault (`World::note_carries` drops that carry), and not on a
/// device with no vault key or whose disk parks its vaults (it cannot send
/// the sealed copy, and so never trashes the plain one). Blind where the
/// engine knows files by their bytes (`World::note_carries`).
fn assert_no_plain_copy_of_a_file_carried_into_a_vault(world: &World, seed: u64) {
    let files = world.server.files();
    let mut left = Vec::new();
    let mut seen = std::collections::BTreeSet::new();
    for c in world.carries() {
        let Some(f) = files.iter().find(|f| f.id == c.record && !f.trashed && !f.encrypted && f.sha256 == c.sha) else {
            continue;
        };
        let device = &world.devices[c.device_index];
        if device.vault().is_none() {
            continue;
        }
        // Nor on a disk that parks its vaults (owner decision D3): nothing in
        // them goes up sealed there, so nothing replaces the plain copy. Read
        // device-wide and at the end of the run, which names the same set as
        // "the carried file's vault was parked at the carry" only because in
        // the simulator a disk's weakness is fixed for the whole run and a
        // weak disk parks every vault it holds. A disk that turns weak
        // mid-run -- the case the park's lift exists for -- needs this read at
        // each pass point instead. The issue, not the disk's personality: it
        // is what the engine told the user, which is what D3 promises.
        if device.store.open_issues().unwrap().iter().any(|i| i.kind == "vault_on_a_weak_drive") {
            continue;
        }
        if seen.insert(f.id) {
            left.push(format!("file {} ({:?} in {:?}) carried into a vault on {}", f.id, f.name, f.folder, c.device));
        }
    }
    assert!(
        left.is_empty(),
        "seed {seed}: {} plain cop(ies) of a file carried into a vault left on the server: {}",
        left.len(),
        left.join("; ")
    );
}

/// A server file goes to the trash only through a delete that reached it
/// (`World::trashes_no_delete_reached`): every file in the trash at the end
/// was taken by a trash the harness made by hand, or by one a device sent
/// after its user deleted, or renamed something over, a file or directory
/// its records bound to what the trash named -- or by a conversion, or on a
/// positional disk where the user moved and rewrote the file before any
/// pass saw it. A file its engine took off the disk itself and then read
/// as deleted fires, edit or no edit (hostile2 74414 before fr: a sealed
/// file held outside its vault, taken with a folder a peer deleted, its
/// sealed copy trashed).
fn assert_no_file_trashed_without_a_delete_that_reached_it(world: &World, seed: u64) {
    let v = world.trashes_no_delete_reached();
    eprintln!(
        "TRASH-ORACLE seed={seed} judged={} by_hand={} removed={} carried={} unfollowable={} by_its_own={} unreached={}",
        v.judged,
        v.by_hand,
        v.removed,
        v.carried,
        v.unfollowable,
        v.by_its_own,
        v.unreached.len()
    );
    assert!(
        v.unreached.is_empty(),
        "seed {seed}: {} server file(s) in the trash that no delete reached: {}",
        v.unreached.len(),
        v.unreached.join("; ")
    );
}

fn assert_every_file_is_in_a_folder_the_user_put_it_in(world: &World, custody: &Custody, seed: u64) {
    use std::collections::{BTreeMap, BTreeSet};
    // Body hash -> every folder id it may stand in, over every intent that
    // wrote it and every handle those files were placed in.
    // A body whose files were placed in a folder that was never learned (the
    // directory died before a pass on that device could read its record) has
    // an unknown candidate, and a check against the rest would read a rescue
    // or a chaos swap as a misplacement. Such a body is not judged, and the
    // line counts it.
    let resolve = |h: &(usize, u64)| -> Option<Option<i64>> { custody.handles.get(h).copied().flatten() };
    // A reading no scan could tell from a save (`UnseenReading`): a record
    // whose own file the user destroyed between two pass points, bound to a
    // file its scans never saw. The record took those bytes as its own save,
    // and the engine was right to, so for custody they are written to every
    // file that wrote the bytes it displaced: wherever that file goes after,
    // they go with it (hostile plat3 85640: the user removed the file a swap
    // had carried into a vault folder, and the record left at its name read
    // the swapped-in file as its edit, then moved).
    let mut intents = custody.intents.clone();
    for reading in world.unseen_readings() {
        let (body, displaced) = (jd_sim::sha256_hex(&reading.body), jd_sim::sha256_hex(&reading.displaced));
        let keys: BTreeSet<usize> = custody.intents.iter().filter(|(h, _)| *h == displaced).map(|(_, k)| *k).collect();
        intents.extend(keys.into_iter().map(|k| (body.clone(), k)));
    }
    let mut candidates: BTreeMap<String, BTreeSet<Option<i64>>> = BTreeMap::new();
    let mut incomplete: BTreeSet<String> = BTreeSet::new();
    for (hash, key) in &intents {
        let set = candidates.entry(hash.clone()).or_default();
        for h in &custody.placed[*key] {
            match resolve(h) {
                Some(id) => {
                    set.insert(id);
                }
                None => {
                    incomplete.insert(hash.clone());
                }
            }
        }
    }
    // The chaos name-swapper moved these bodies between folders by hand:
    // each may now stand where the other was put, and an unknown on either
    // side is an unknown on both.
    for p in world.swap_pairs().iter().filter(|p| p.source == "chaos") {
        let (a, b) = (jd_sim::sha256_hex(&p.a), jd_sim::sha256_hex(&p.b));
        let ca = candidates.get(&a).cloned().unwrap_or_default();
        let cb = candidates.get(&b).cloned().unwrap_or_default();
        if incomplete.contains(&a) || incomplete.contains(&b) {
            incomplete.insert(a.clone());
            incomplete.insert(b.clone());
        }
        if !ca.is_empty() || !cb.is_empty() {
            candidates.entry(a.clone()).or_default().extend(cb.iter().copied());
            candidates.entry(b.clone()).or_default().extend(ca.iter().copied());
        }
        // And the directory the other physically stood in, which is where
        // this one now stands: the other may stand there only because the
        // device applied someone else's move of it, which no intent of its
        // own records (reset B7, plain2 75221). Unlearned, it is unknown.
        let Some(s) = p.stood_in else { continue };
        for (body, dir) in [(&a, s.b), (&b, s.a)] {
            let Some(set) = candidates.get_mut(body) else { continue };
            match dir.and_then(|birth| resolve(&(s.device, birth))) {
                Some(id) => {
                    set.insert(id);
                }
                None => {
                    incomplete.insert(body.clone());
                }
            }
        }
        // The swap moved FILES: what a save wrote onto a swapped file, before
        // or after, stands where the swap put that file, and its partner may
        // be a file the engine made (a conflict copy) with no candidates of
        // its own to lend (killplat 81844: an edit on another device followed
        // the swapped file into the root).
        for (body, dir) in [(&a, s.b), (&b, s.a)] {
            let keys: BTreeSet<usize> =
                intents.iter().filter(|(h, _)| h == body).map(|(_, k)| *k).collect();
            let landed = dir.and_then(|birth| resolve(&(s.device, birth)));
            for (h, k) in &intents {
                if h == body || !keys.contains(k) {
                    continue;
                }
                // Where the folder it went to cannot be named (a disk that
                // gives directories no identity), there is no union to make:
                // the bodies are judged by their own candidates as before,
                // never set aside unjudged.
                if let Some(id) = landed {
                    candidates.entry(h.clone()).or_default().insert(id);
                }
            }
        }
    }
    let folders: BTreeMap<i64, jd_sim::server::FolderFact> =
        world.server.folders().into_iter().map(|f| (f.id, f)).collect();
    let ancestors = |mut id: Option<i64>| -> BTreeSet<Option<i64>> {
        let mut out = BTreeSet::new();
        let mut guard = 0;
        while let Some(f) = id.and_then(|i| folders.get(&i)) {
            id = f.parent;
            out.insert(id);
            guard += 1;
            if guard > 512 {
                break;
            }
        }
        out
    };
    let vault_files: BTreeMap<i64, jd_sim::server::VaultFile> =
        world.server.vault_files().into_iter().map(|f| (f.id, f)).collect();
    let (mut checked, mut unknown, mut sealed_unopened, mut multi, mut skipped_unresolved) = (0, 0, 0, 0, 0);
    let mut rescued = Vec::new();
    let mut reminted = Vec::new();
    let mut held = Vec::new();
    let mut misplaced = Vec::new();
    let mut succeeded: Vec<String> = Vec::new();
    // Files some device holds outside their vault (owner decision D1): the
    // server keeps each sealed where it was while the user's move stands on
    // that disk. Only while the hold is open; with none, a file here is judged.
    let held_ids: BTreeSet<(i64, Option<i64>)> = world
        .devices
        .iter()
        .flat_map(|d| {
            let ids = jd_sim::scenario::held_outside_the_vault(d);
            d.store
                .every_entry()
                .unwrap()
                .into_iter()
                .filter(move |e| ids.contains(&e.id))
                .map(|e| (e.id.server_id, e.remote.parent))
        })
        .collect();
    for f in world.server.files().into_iter().filter(|f| !f.trashed) {
        let (name, hash) = if f.encrypted {
            match vault_files.get(&f.id).and_then(|vf| jd_sim::scenario::open_as_the_owner(world, vf)) {
                Some((name, Some(h))) => (format!("{} = {name:?}", f.name), h),
                _ => {
                    sealed_unopened += 1;
                    continue;
                }
            }
        } else {
            (f.name.clone(), f.sha256.clone())
        };
        let Some(set) = candidates.get(&hash) else {
            unknown += 1;
            continue;
        };
        if set.is_empty() || incomplete.contains(&hash) {
            skipped_unresolved += 1;
            continue;
        }
        checked += 1;
        if set.len() > 1 {
            multi += 1;
        }
        if set.contains(&f.folder) {
            continue;
        }
        // The folder minted in a candidate's place, where the server has let
        // the candidate go (`Custody::successors`).
        let mut joined: BTreeSet<Option<i64>> = BTreeSet::new();
        let mut frontier: Vec<i64> = set.iter().filter_map(|c| *c).collect();
        while let Some(id) = frontier.pop() {
            if folders.get(&id).is_some_and(|fo| !fo.trashed) {
                continue;
            }
            for (next, di) in custody.successors.get(&id).into_iter().flatten() {
                if world.server.created_by("folder", *next).as_deref() != Some(world.devices[*di].name.as_str()) {
                    continue;
                }
                if joined.insert(Some(*next)) {
                    frontier.push(*next);
                }
            }
        }
        if joined.contains(&f.folder) {
            succeeded.push(format!("file {} stands in {:?}, minted in the place of {:?}", f.id, f.folder, set));
            continue;
        }
        let stands_in = f.folder;
        let wanted: Vec<Option<i64>> = set.iter().copied().collect();
        let named = |id: &Option<i64>| -> String {
            match id.and_then(|i| folders.get(&i)) {
                Some(fo) => format!("{} {:?}{}", fo.id, fo.name, if fo.trashed { " trashed" } else { "" }),
                None => "root".to_string(),
            }
        };
        let line = format!(
            "file {} ({}) stands in [{}], put in [{}]",
            f.id,
            name,
            named(&stands_in),
            wanted.iter().map(named).collect::<Vec<_>>().join(", ")
        );
        // Class 1: a candidate is trashed and the file stands above it.
        if wanted.iter().any(|c| {
            c.and_then(|i| folders.get(&i)).is_some_and(|cf| cf.trashed) && ancestors(*c).contains(&stands_in)
        }) {
            rescued.push(line);
            continue;
        }
        // Class 2: on some device the folder it stands in is the directory a
        // candidate was learned from.
        let reminted_here = stands_in.is_some_and(|sid| {
            world.devices.iter().enumerate().any(|(di, d)| {
                jd_sim::scenario::local_path_of_folder(d, sid)
                    .and_then(|p| d.fs.birth_of(&p))
                    .is_some_and(|b| custody.handles.get(&(di, b)).copied().flatten().is_some_and(|learned| wanted.contains(&learned)))
            })
        });
        if reminted_here {
            reminted.push(line);
            continue;
        }
        // Class 3: held outside its vault on some device, and standing where
        // that device's record says the server keeps it.
        if held_ids.contains(&(f.id, stands_in)) {
            held.push(line);
            continue;
        }
        misplaced.push(line);
    }
    if !succeeded.is_empty() {
        eprintln!(
            "CUSTODY-SUCCESSORS seed={seed} edges={} used={} lines={succeeded:?}",
            custody.successors.values().map(|s| s.len()).sum::<usize>(),
            succeeded.len()
        );
    }
    let net_fires_outside_a_user_delete = rescues_from_folders_the_user_never_deleted(world, custody);
    let learned = custody.handles.values().filter(|v| v.is_some()).count();
    eprintln!(
        "CUSTODY-ORACLE seed={seed} files_checked={checked} multi_candidate={multi} bodies_unknown={unknown} \
         sealed_unopened={sealed_unopened} unresolved={skipped_unresolved} folders={} learned={learned} late={} \
         deferred={} undecided={} rescued={} reminted={} held={} misplaced={} held_records_converged_skips={} held_waiting={} held_never_sent={} user_removed_folders={} removal_unattributed={} \
         learn_conflicts={} net_fires_outside_a_user_delete={} rescued_lines={rescued:?} reminted_lines={reminted:?} net_lines={net_fires_outside_a_user_delete:?}",
        custody.handles.len(),
        custody.late.len(),
        custody.deferred,
        custody.undecided.len(),
        rescued.len(),
        reminted.len(),
        held.len(),
        misplaced.len(),
        world.devices.iter().map(|d| jd_sim::scenario::held_outside_the_vault(d).len()).sum::<usize>(),
        world.devices.iter().map(|d| jd_sim::scenario::held_waiting(d).len()).sum::<usize>(),
        world.devices.iter().map(|d| jd_sim::scenario::held_never_sent(d).len()).sum::<usize>(),
        custody.user_removed_folders.len(),
        custody.removal_unattributed,
        custody.ambiguous.len(),
        net_fires_outside_a_user_delete.len(),
    );
    assert!(
        misplaced.is_empty(),
        "seed {seed}: {} file(s) stand in a folder the user never put them in: {}",
        misplaced.len(),
        misplaced.join("; ")
    );
}

/// No edit the user made is lost to an act that never saw it.
///
/// `docs/drive_sync.md`, Deciding what happens: an edit beats a delete, in
/// both directions, because a delete that loses is recoverable from a trash
/// and an edit that loses is gone. No other oracle can see that break:
/// `nothing_lost` counts a body in a trash or in the server's history as
/// found, and custody judges only live files. So an edit the engine sent to
/// the trash with a folder deleted elsewhere (B-O1) passed every oracle.
///
/// One rule: an act of the user's wins only over content it saw. Every body
/// the workload wrote is a subject, unless a later act of a user's hand took
/// it off a disk it stood on (saved over it, renamed over it, deleted it or
/// its folder) -- `MemFs::user_superseded`, ordered against the write. A
/// subject must be LIVE at the end: on some device's disk outside any trash,
/// or the head of a live server file as the vault's holder reads it.
///
/// Counted, and judged like any other: a subject that reached the server and
/// went to its trash with a folder a user deleted on a device that never had
/// the file -- no body of the file's own history was seen on that disk
/// before the delete (`never_had`). New content beats a delete as an edit
/// does (owner decision D1), so such a file stays live, and one that does
/// not is lost. Read by server identity: each server file that holds the
/// body, its folder and the folders above it, and who deleted which -- as
/// `Custody::removing` resolved the directory at the moment of the delete.
///
/// Not excused: the one race the doctrine leaves standing -- an edit that
/// reaches the server after the deleting device last read the change feed
/// and before its folder's trash lands goes to the trash with the folder.
/// Telling it from a device that pulled the edit and trashed anyway needs
/// that device's cursor at the moment the trash ran, which the harness does
/// not keep, so the race fires, and its fire is read by hand.
///
/// Fires too: a subject whose file was written again later by an act that
/// did not see it (`superseded_blind`, the edit-edit shape), found nowhere but
/// the server's history: the loser should be a conflict copy (B10).
///
/// Blind, by the hash: a body written twice (a duplicate's copy) is one
/// subject, judged from its last write, and deleting the copy with sight
/// excuses the loss of the original. Two files sharing one custody key (both
/// devices saving `contested.txt` at once) stand as a file and its conflicted
/// copy, both live, so neither reaches `superseded_blind`.
fn assert_no_edit_was_lost_to_an_act_that_never_saw_it(world: &World, custody: &Custody, seed: u64) {
    let verdict = edits_lost_to_acts_that_never_saw_them(world, custody, seed);
    assert!(
        verdict.lost.is_empty(),
        "seed {seed}: {} edit(s) the user made are only in a trash or the server's history, and no act of a user's saw them go: {}",
        verdict.lost.len(),
        verdict.lost.join("; ")
    );
}

/// What the edit oracle excused and what it found lost, for the pins that
/// prove each class is reached. The rest is on its line.
#[derive(Debug, Default)]
struct EditVerdict {
    superseded_seen: usize,
    never_had: usize,
    lost: Vec<String>,
}

fn edits_lost_to_acts_that_never_saw_them(world: &World, custody: &Custody, seed: u64) -> EditVerdict {
    let mut live: std::collections::HashSet<String> = std::collections::HashSet::new();
    for d in &world.devices {
        live.extend(jd_sim::scenario::disk_tree(d).into_values().flatten());
    }
    live.extend(jd_sim::scenario::owner_view_of_the_server(world).into_values().flatten());
    let mut superseded: std::collections::HashMap<String, u64> = std::collections::HashMap::new();
    let mut removes: Vec<(usize, String, u64)> = Vec::new();
    for (di, d) in world.devices.iter().enumerate() {
        for (h, o) in d.fs.user_superseded() {
            let last = superseded.entry(h).or_insert(o);
            *last = (*last).max(o);
        }
        removes.extend(d.fs.user_removes().into_iter().map(|(p, o)| (di, p, o)));
    }
    // Which server files ever held each body, in the vault's holder's
    // terms: ciphertext is opened once here, not once per subject.
    let mut files_of: std::collections::HashMap<String, std::collections::BTreeSet<i64>> = Default::default();
    let versions = world.server.all_versions();
    let file_of_version: std::collections::HashMap<&str, i64> =
        versions.iter().map(|v| (v.sha256.as_str(), v.file_id)).collect();
    for v in &versions {
        files_of.entry(v.sha256.clone()).or_default().insert(v.file_id);
    }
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
                let Some(file) = file_of_version.get(jd_sim::sha256_hex(ciphertext).as_str()) else {
                    continue;
                };
                if let Ok(plain) = jd_crypto::drive::decrypt_content(ciphertext, &file_key, &held.content_id) {
                    files_of.entry(jd_sim::sha256_hex(&plain)).or_default().insert(*file);
                }
            }
        }
    }
    let server_files = world.server.files();
    let file_folder: std::collections::HashMap<i64, Option<i64>> =
        server_files.iter().map(|f| (f.id, f.folder)).collect();
    let file_trashed: std::collections::HashMap<i64, bool> = server_files.iter().map(|f| (f.id, f.trashed)).collect();
    let server_folders = world.server.folders();
    let folder_parent: std::collections::HashMap<i64, Option<i64>> =
        server_folders.iter().map(|f| (f.id, f.parent)).collect();
    let folder_trashed: std::collections::HashMap<i64, bool> = server_folders.iter().map(|f| (f.id, f.trashed)).collect();
    // Where a body stands on the server: each file holding it, trashed or
    // not, and the folders above it, for the line a fire prints.
    let standing = |hash: &str| -> String {
        let mark = |t: Option<&bool>| if t.copied().unwrap_or(false) { "(trashed)" } else { "" };
        files_of
            .get(hash)
            .map(|files| {
                files
                    .iter()
                    .map(|f| {
                        let mut chain = vec![format!("file {f}{}", mark(file_trashed.get(f)))];
                        let mut at = file_folder.get(f).copied().flatten();
                        while let Some(folder) = at {
                            chain.push(format!("{folder}{}", mark(folder_trashed.get(&folder))));
                            at = folder_parent.get(&folder).copied().flatten();
                            if chain.len() > 64 {
                                break;
                            }
                        }
                        chain.join(" in ")
                    })
                    .collect::<Vec<_>>()
                    .join("; ")
            })
            .unwrap_or_default()
    };
    // A file's own history, body by body: each save by a user's hand, and
    // the body it saved over on that disk. Chaos saves included, since they
    // go through the same calls.
    let mut wrote_order: std::collections::HashMap<String, Vec<u64>> = Default::default();
    let mut replaced_at: std::collections::HashMap<u64, String> = Default::default();
    for d in &world.devices {
        let writes = d.fs.user_writes();
        let orders: std::collections::HashSet<u64> = writes.iter().map(|w| w.order).collect();
        for w in writes {
            wrote_order.entry(w.sha256).or_default().push(w.order);
        }
        for (h, o) in d.fs.user_superseded() {
            if orders.contains(&o) {
                replaced_at.insert(o, h);
            }
        }
    }
    let lineage = |hash: &str| -> std::collections::HashSet<String> {
        let mut seen: std::collections::HashSet<String> = std::collections::HashSet::new();
        let mut todo = vec![hash.to_string()];
        while let Some(b) = todo.pop() {
            if !seen.insert(b.clone()) {
                continue;
            }
            for o in wrote_order.get(&b).map(Vec::as_slice).unwrap_or(&[]) {
                if let Some(before) = replaced_at.get(o) {
                    todo.push(before.clone());
                }
            }
        }
        seen
    };
    // The last write of each body.
    let mut subjects: std::collections::BTreeMap<&str, &Written> = std::collections::BTreeMap::new();
    for w in custody.written.iter().filter(|w| !w.carried) {
        let e = subjects.entry(w.hash.as_str()).or_insert(w);
        if w.order > e.order {
            *e = w;
        }
    }
    let (mut alive, mut seen, mut blind, mut never_had) = (0usize, 0usize, 0usize, 0usize);
    let mut lost = Vec::new();
    for (hash, w) in &subjects {
        if live.contains(*hash) {
            alive += 1;
            continue;
        }
        if superseded.get(*hash).is_some_and(|o| *o > w.order) {
            seen += 1;
            continue;
        }
        // Written over by a later save that never saw it: the edit-edit race,
        // where the loser must stand beside the winner as a conflicted copy.
        // Found only in the server's history it is lost to the user, whoever
        // saved last (B10).
        if let Some(over) = custody
            .written
            .iter()
            .find(|x| x.key == w.key && x.order > w.order && x.hash != w.hash && !x.carried)
        {
            blind += 1;
            lost.push(format!(
                "{} written at {:?} on {} @{} was saved over blind by {} @{}, no conflict copy kept: server=[{}]",
                &hash[..8],
                w.path,
                world.devices[w.device].name,
                w.order,
                world.devices[over.device].name,
                over.order,
                standing(hash),
            ));
            continue;
        }
        // This file's bodies: the body and every body its saves replaced.
        // Not every body written to its custody key -- two devices saving
        // `contested.txt` at once write one key and two files.
        let key_bodies = lineage(hash);
        // A folder, or one above it, that a user deleted on a device none of
        // this file's bodies was ever seen on.
        let deleted_by_one_who_never_had = |start: Option<i64>| {
            let mut at = start;
            let mut hops = 0;
            while let Some(folder) = at {
                let deleters = custody.removed_by.get(&folder).map(Vec::as_slice).unwrap_or(&[]);
                if deleters.iter().any(|(_, had)| !key_bodies.iter().any(|b| had.contains(b))) {
                    return true;
                }
                at = folder_parent.get(&folder).copied().flatten();
                hops += 1;
                if hops > 64 {
                    break;
                }
            }
            false
        };
        // Only a body that reached the server ARRIVES under a folder: one
        // never sent is the writer's own work, and work the server never
        // took is rescued out of a folder trashed elsewhere (docs, the
        // `parent_trashed` refusal), so it stays a subject.
        let went_with_a_folder_its_deleter_never_had = files_of
            .get(*hash)
            .is_some_and(|files| files.iter().any(|f| deleted_by_one_who_never_had(file_folder.get(f).copied().flatten())));
        if went_with_a_folder_its_deleter_never_had {
            never_had += 1;
        }
        let found = jd_sim::scenario::locate(world, hash);
        let deletes: Vec<String> = removes
            .iter()
            .map(|(di, p, o)| {
                let held = custody.held.get(di);
                let had_body = held.is_some_and(|h| h.contains(*hash));
                let had_file = held.is_some_and(|h| key_bodies.iter().any(|b| h.contains(b)));
                format!("{}:{p:?}@{o} had_body={had_body} had_file={had_file}", world.devices[*di].name)
            })
            .collect();
        lost.push(format!(
            "{} written at {:?} on {} @{} found={found:?} server=[{}] removes=[{}]",
            &hash[..8],
            w.path,
            world.devices[w.device].name,
            w.order,
            standing(hash),
            deletes.join(", ")
        ));
    }
    let deleted: Vec<String> = custody
        .removed_by
        .iter()
        .map(|(f, by)| format!("{f} by {}", by.iter().map(|(d, _)| world.devices[*d].name.as_str()).collect::<Vec<_>>().join("+")))
        .collect();
    eprintln!(
        "EDIT-ORACLE seed={seed} subjects={} live={alive} superseded_seen={seen} superseded_blind={blind} never_had={never_had} lost={} lost_lines={lost:?}{}",
        subjects.len(),
        lost.len(),
        if lost.is_empty() { String::new() } else { format!(" deleted_folders={deleted:?}") }
    );
    EditVerdict { superseded_seen: seen, never_had, lost }
}

fn workload_core(
    seed: u64,
    steps: usize,
    devices: &[(&str, Platform)],
    chaos: bool,
    vault: Vault,
    kills: bool,
    names: Names,
) -> usize {
    workload_core_with(seed, steps, devices, chaos, vault, kills, names, Swaps::On)
}

#[allow(clippy::too_many_arguments)]
fn workload_core_with(
    seed: u64,
    steps: usize,
    devices: &[(&str, Platform)],
    chaos: bool,
    vault: Vault,
    kills: bool,
    names: Names,
    swaps: Swaps,
) -> usize {
    let root = sweep_root(vault);
    let world = sweep_world_with(seed, devices, steps, chaos, vault, swaps);
    let committed = Committed::default();
    let mut custody = drive(&world, seed, steps, chaos, root, vault, kills, names);
    // Counted before settling, because settling is where a seed panics and a
    // panicking seed never reports anything.
    let kills_made = world.power_cycles();
    if std::env::var("DIALS").is_ok() {
        eprintln!(
            "DIALS seed {seed}: swaps={} landing_saves={} folder_renames={} kills={}",
            world.swaps_made_during_uploads(),
            world.saves_made_while_downloads_landed(),
            world.folder_renames_during_creation(),
            kills_made
        );
    }
    if std::env::var("OPS").is_ok() {
        println!("  KILLS {kills_made}");
    }
    let settled = world.settle();
    SERVER_PATHS_HERE.with(|s| {
        if let Some(paths) = s.borrow_mut().as_mut() {
            *paths = jd_sim::scenario::server_tree(&world.server).into_keys().collect();
        }
    });
    custody.attribute_harness_writes(&world);
    custody.note_swaps(&world);
    for (di, d) in world.devices.iter().enumerate() {
        custody.learn(di, d, true);
    }
    if let Ok(path) = std::env::var("JD_JOURNAL") {
        std::fs::write(&path, seed_trace(&world).join("\n")).unwrap();
    }
    // How many names a conflict made, on the server and on every disk: a
    // move over another's name must cost none (specs/drive_file_identity.md,
    // O2), and a count going up is the first sign it does.
    {
        let conflicted = |paths: Vec<String>| paths.iter().filter(|p| p.contains("(conflicted copy")).count();
        let server = conflicted(jd_sim::scenario::server_tree(&world.server).into_keys().collect());
        let disks: usize = world
            .devices
            .iter()
            .map(|d| conflicted(jd_sim::scenario::disk_tree(d).into_keys().collect()))
            .sum();
        eprintln!("CONFLICT-NAMES seed={seed} server={server} disks={disks}");
    }
    // Files a pass left owned by no record (`specs/drive_file_ownership.md`
    // design 4): counted, not a verdict, until the count reads zero.
    {
        let o = world.ownership();
        eprintln!("OWNERSHIP seed={seed} total={} counts={:?} samples={:?}", o.total(), o.counts, o.samples);
        OWNERSHIP_HERE.with(|h| {
            if let Some(here) = h.borrow_mut().as_mut() {
                *here = o.clone();
            }
        });
    }
    // Which records' own files are not the file standing where they are
    // placed, or are claimed twice (`own_files_astray`). Off unless asked.
    if std::env::var("OWNFILE").is_ok() {
        for d in &world.devices {
            let astray = jd_sim::scenario::own_files_astray(d);
            eprintln!("OWNFILE seed={seed} device={} astray={}", d.name, astray.len());
            for line in astray.iter().take(8) {
                eprintln!("OWNFILE   {line}");
            }
        }
    }
    if settled.is_none() {
        let mut lines = Vec::new();
        for d in &world.devices {
            for op in d.store.queued_ops().unwrap() {
                lines.push(format!(
                    "{} op {} {:?} {} {} attempts={} err={:?}",
                    d.name,
                    op.op_id,
                    op.kind,
                    op.entity.server_id,
                    op.params,
                    op.attempts,
                    op.last_error
                ));
            }
        }
        if std::env::var("JD_DUMP").is_ok() {
            for d in &world.devices {
                for (path, hash) in jd_sim::scenario::disk_tree(d) {
                    eprintln!("DUMP disk {} {:?} {:?}", d.name, path, hash);
                }
            }
            for (path, hash) in jd_sim::scenario::server_tree(&world.server) {
                eprintln!("DUMP server {path:?} {hash:?}");
            }
        }
        panic!("seed {seed} never settled\n{}", lines.join("\n"));
    }
    // Every oracle runs, and every one that fires is named. Run one after
    // another as assertions, the first red hid the rest: a seed red on the
    // sealed oracle that a fix turned green could stay red on the chain oracle
    // and read as "still red", with the chain never mentioned. So order does
    // not matter here and a seed's verdict is the list of what fired.
    //
    // The stranded and orphan checks are the two invariants the scenario
    // suite always had; the sweep ran without them for its whole life, so the
    // shapes they catch had thousands of seeds to hide in.
    let mut oracles: Vec<(&str, Box<dyn Fn() + '_>)> = vec![
        ("nothing_lost", Box::new(|| assert_nothing_lost(&world, &committed))),
        ("converged", Box::new(|| assert_converged(&world))),
        ("no_entry_stranded", Box::new(|| assert_no_entry_is_stranded(&world))),
        ("no_live_orphan", Box::new(|| assert_no_live_orphan_on_the_server(&world))),
        ("one_record_per_directory", Box::new(|| {
            jd_sim::scenario::assert_no_two_records_on_one_directory(&world)
        })),
        ("no_entity_holds_both_sides_of_a_swap", Box::new(|| {
            assert_no_entity_holds_both_sides_of_a_swap(&world, Some(&custody), seed)
        })),
        ("every_file_in_a_folder_the_user_put_it_in", Box::new(|| {
            assert_every_file_is_in_a_folder_the_user_put_it_in(&world, &custody, seed)
        })),
        ("no_edit_lost_to_an_act_that_never_saw_it", Box::new(|| {
            assert_no_edit_was_lost_to_an_act_that_never_saw_it(&world, &custody, seed)
        })),
        ("no_plain_copy_of_a_file_carried_into_a_vault", Box::new(|| {
            assert_no_plain_copy_of_a_file_carried_into_a_vault(&world, seed)
        })),
        ("no_file_trashed_without_a_delete_that_reached_it", Box::new(|| {
            assert_no_file_trashed_without_a_delete_that_reached_it(&world, seed)
        })),
    ];
    if vault.any() {
        oracles.push(("vault_unreadable", Box::new(|| assert_nothing_in_the_vault_is_readable(&world, seed))));
        oracles.push(("vault_opens", Box::new(|| jd_sim::scenario::assert_the_vault_opens(&world))));
        oracles.push(("no_ciphertext_on_a_keyless_disk", Box::new(|| {
            jd_sim::scenario::assert_no_ciphertext_on_a_keyless_disk(&world)
        })));
    }
    if vault == Vault::FolderRings {
        oracles.push(("sealed_never_in_the_clear", Box::new(|| {
            assert_sealed_content_never_reached_the_clear(&world, seed)
        })));
    }
    if vault == Vault::Shared {
        // Only meaningful when everything is inside the vault. In a mixed world
        // most names are plaintext by design, and checking them against the
        // server would flag the workload's own ordinary files.
        oracles.push(("server_never_told_a_real_name", Box::new(|| {
            assert_the_server_was_never_told_a_real_name(&world, root, seed)
        })));
    }
    // What each device is telling the user at the end, by kind: a seed that
    // did not converge is a hold only if an issue says so; non-converged with
    // no open issue is a livelock, and the two must not read alike.
    {
        let mut kinds: std::collections::BTreeMap<String, usize> = Default::default();
        for d in &world.devices {
            for issue in d.store.open_issues().unwrap() {
                // The reporting kinds are counted; anything a person has to
                // act on is named, so a hold can be read from the line.
                if !matches!(issue.kind.as_str(), "kept_aside" | "reconcile" | "withdrawn") {
                    eprintln!("ISSUE seed={seed} device={} kind={} entity={:?} detail={:?}", d.name, issue.kind, issue.entity, issue.detail);
                }
                *kinds.entry(issue.kind).or_default() += 1;
            }
        }
        eprintln!("ISSUES seed={seed} open={kinds:?}");
    }
    let mut fired: Vec<(&str, String)> = Vec::new();
    for (name, oracle) in oracles {
        if let Err(e) = std::panic::catch_unwind(std::panic::AssertUnwindSafe(oracle)) {
            let why = e
                .downcast_ref::<String>()
                .cloned()
                .or_else(|| e.downcast_ref::<&str>().map(|s| s.to_string()))
                .unwrap_or_else(|| "?".into());
            fired.push((name, why.replace('\n', " ")));
        }
    }
    if !fired.is_empty() {
        panic!(
            "seed {seed}: {} oracle(s) fired [{}]: {}",
            fired.len(),
            fired.iter().map(|(n, _)| *n).collect::<Vec<_>>().join(", "),
            fired.iter().map(|(_, w)| w.as_str()).collect::<Vec<_>>().join(" || ")
        );
    }
    kills_made
}

/// Nothing under the vault is stored where the server can read it.
///
/// A file is flagged encrypted from the folder it is uploaded into, so this
/// failing means something reached a vault by a route that did not ask: a
/// client that decided a folder was ordinary, or a server path that carried an
/// item across the boundary without converting it. Neither shows up in a tree.
fn assert_nothing_in_the_vault_is_readable(world: &World, seed: u64) {
    let readable = world.server.plaintext_inside_a_vault();
    assert!(
        readable.is_empty(),
        "seed {seed}: the server holds these in the clear inside a vault: {readable:?}"
    );
}

/// What the user sealed is never on the server in the clear, wherever it ended
/// up -- every sealed body, every version of it.
///
/// `assert_nothing_in_the_vault_is_readable` asks whether the server holds a
/// file FLAGGED plain inside a vault. Defect AD leaked the other way: the
/// vault's contents ended up OUTSIDE it, in a folder where being plaintext is
/// perfectly legal, so nothing in the tree and nothing in that assertion could
/// object. The only way to see it is to remember what was sealed and go
/// looking for those bytes anywhere the server can read them.
///
/// For its first months this remembered ONE body, the ring file written at
/// setup, and one name. Every body the workload itself wrote into the vault --
/// most of what is sealed in a run -- was invisible to it, and the leak on the
/// three-device arm was seen only by the stranded-file check, by accident. So
/// every seed count taken before 2026-09-12 was taken against an oracle that
/// saw a fraction of leaks (`specs/drive_sync_reset.md`, WP1a).
///
/// **What "sealed" means here: the user wrote it into the folder they
/// sealed.** Every body the user wrote is on record in the disk itself
/// (`MemFs::user_writes`), and a body is sealed if, at the write, it stood
/// under `Private/` BY NAME or under a directory the harness marked sealed at
/// setup BY IDENTITY (`MemFs::mark_sealed_dir`: the vault root and the
/// encrypted ring, on every disk; the mark travels with the directory through
/// every rename, the user's and the engine's).
///
/// Two rules because the two folders are trusted differently. `Private` the
/// user never renames (`is_movable` refuses it and it never enters the
/// workload's folder list), so the NAME is what they trust: the ENGINE can stand a
/// plain folder at `Private/` on a device (the Defect AG shape), and a body
/// the user then writes there goes up in the clear and this oracle goes red.
/// That is a true positive -- the user trusted the name and the name
/// protected nothing -- and it is the class the reset exists to see. It is
/// not a false positive, and it does not get a subtraction. The RINGS the
/// user trades by hand all run long, so a name says nothing: a write into
/// `ring-1/` after a swap lands in whichever folder wears the name, and the
/// first cut of this oracle read every such write as sealed (hostile2 74400:
/// a landing-time save into a plain ring wearing `ring-1`, counted as a
/// leak). So a ring write is sealed by the mark or not at all. A write into
/// an UNMARKED directory under a ring name is, while the marks are intact,
/// simply a write into one of the two plain rings by identity (74400's
/// landing save is that case) and plain is the right answer; it is
/// unattributable only when the sealed ring's mark was dropped, which is the
/// engine removing that directory and minting another at the name. Both are
/// treated as the user's own plain publication (exempted, like a copy), the
/// conservative reading, and counted together beside the verdict as
/// `unattributed_ring_writes` so a seed the exemption hollows out is visible
/// as such -- the count is not a count of mysteries.
///
/// Three checks, each named in its failure:
///
/// 1. **Bodies.** Every sealed body's plaintext hash is absent from the
///    server's blobs. Cumulative for free: the mock's blob store is
///    content-addressed and never forgets, so an old version's plaintext is
///    found the same as the current one. MINUS every body the user later wrote
///    somewhere plain by their own hand: action 16 duplicates a file into any
///    folder, vault edge not consulted, so the workload itself copies sealed
///    bytes into the clear and the engine is right to upload them. That
///    exempts the BODY, so the sealed original of a body the user also copied
///    plain is invisible to this check if it is published OUTSIDE the vault
///    (the AJ shape, bounded to bodies action 16 copied out); the mock cannot
///    tell which upload carried it. The exempted count is printed beside the
///    verdict so a seed the exemption hollows out is visible as such.
/// 2. **Sealed in name only.** No version of a file the server flags
///    encrypted carries the hash of ANY body the user wrote, exempt or not.
///    Ciphertext never hashes like plaintext, so a match is a plaintext body
///    that went up under the encrypted flag -- the inside half of what the
///    subtraction cannot see, and the shape the flag-only check above misses.
/// 3. **Names.** A leaf name the user only ever wrote or renamed onto under a
///    sealed prefix (renames count: they place a name without a body) must not
///    stand on the server as a stored title. Exact leaf match, NFC on both
///    sides so a decomposing volume's spelling compares with the server's; a
///    conflict copy of a sealed file wears the real name inside a longer one
///    and is not matched, and its body is covered by check 1. Folder names
///    inside a vault are plaintext by design and are not checked.
///
/// Sound here precisely because the workload refuses to generate a vault
/// crossing: no legitimate conversion can happen in a sweep, so sealed bytes in
/// the clear are a leak and never a feature. That is NOT true of the engine at
/// large, where an explicit drag out of a vault converts by design -- which is
/// why this lives here and not in the shared invariants.
fn assert_sealed_content_never_reached_the_clear(world: &World, seed: u64) {
    #[derive(PartialEq)]
    enum Side {
        Sealed,
        Plain,
        Unattributed,
    }
    let under = |path: &str, top: &str| path == top || path.starts_with(&format!("{top}/"));
    let side = |path: &str, in_sealed_dir: bool| {
        if in_sealed_dir || under(path, VAULT_ROOT) {
            Side::Sealed
        } else if RING_NAMES.iter().any(|r| under(path, r)) {
            Side::Unattributed
        } else {
            Side::Plain
        }
    };
    let leaf = |path: &str| jd_vfs::nfc(path.rsplit('/').next().unwrap_or(path));
    // Hash -> where it was first written, on each side.
    let mut sealed_bodies: std::collections::BTreeMap<String, String> = Default::default();
    let mut plain_bodies: std::collections::BTreeMap<String, String> = Default::default();
    let mut sealed_names: std::collections::BTreeSet<String> = Default::default();
    let mut plain_names: std::collections::BTreeSet<String> = Default::default();
    let mut unattributed = 0usize;
    // A body or name counts as sealed only once the engine on some device
    // could have known it was: seen in a vault by a scan that completed, or
    // held in a record that placed it in one. A file saved in a vault and
    // moved out before either is a plain file to every engine, and uploading
    // it plain is what the user's last act asked for (owner decision Q4,
    // `specs/drive_weak_volume_identity.md`).
    // Each body with the server change id as of which some engine could first
    // have known it: a plaintext version the server made no later than that
    // was sent before anything could know, which is Q4's plain file.
    let mut known_bodies: std::collections::BTreeMap<String, i64> = Default::default();
    let mut known_names: std::collections::BTreeSet<String> = Default::default();
    for d in &world.devices {
        let (bodies, names) = d.fs.sealed_known();
        for (sha, at) in bodies {
            let first = known_bodies.entry(sha).or_insert(at);
            *first = (*first).min(at);
        }
        known_names.extend(names.iter().map(|n| leaf(n)));
    }
    let mut never_known = 0usize;
    for d in &world.devices {
        for w in d.fs.user_writes() {
            match side(&w.path, w.in_sealed_dir) {
                Side::Sealed if !known_bodies.contains_key(&w.sha256) => never_known += 1,
                Side::Sealed => {
                    sealed_bodies.entry(w.sha256).or_insert(w.path.clone());
                    // Only a name the user chose (`UserWrite::named`): an
                    // engine-made name (a conflict copy) can come up again for
                    // a plain file elsewhere without anything sealed reaching
                    // the server (plat3 75429, 75442).
                    if w.named && known_names.contains(&leaf(&w.path)) {
                        sealed_names.insert(leaf(&w.path));
                    }
                }
                Side::Plain | Side::Unattributed => {
                    if side(&w.path, w.in_sealed_dir) == Side::Unattributed {
                        unattributed += 1;
                    }
                    plain_bodies.entry(w.sha256).or_insert(w.path.clone());
                    plain_names.insert(leaf(&w.path));
                }
            }
        }
        for (path, in_sealed_dir) in d.fs.user_renames() {
            match side(&path, in_sealed_dir) {
                Side::Sealed if !known_names.contains(&leaf(&path)) => never_known += 1,
                Side::Sealed => {
                    sealed_names.insert(leaf(&path));
                }
                Side::Plain | Side::Unattributed => {
                    if side(&path, in_sealed_dir) == Side::Unattributed {
                        unattributed += 1;
                    }
                    plain_names.insert(leaf(&path));
                }
            }
        }
    }
    // A body the workload's own swap carried out of the vault before the
    // engine on that device could have known it was sealed: that file is
    // plain there (Q4), and its bytes going up in the clear -- and coming back
    // to other devices as that plain file -- are what the user's last act
    // asked for, even once another file with the same bytes, saved in a vault
    // and listed there, makes the body known (kill2 85127, 85317; plat3
    // 85618: a copy saved beside the original, or the same body written on
    // another device). Exempt as a plain copy is: the server cannot tell the
    // two files' bytes apart. The device's own knowledge, because bytes are
    // not identity and no engine knows what another device's files hold. In
    // passes, not change ids: a swap and the pass after it can share a change
    // id when nothing reached the server between them, and a swap made while
    // a pass ran is never before that pass's listing.
    for pair in world.swap_pairs() {
        let (Some(body), Some(at), Some(di)) = (pair.crossed_out.as_deref(), pair.crossed_out_at, pair.device) else {
            continue;
        };
        let hash = jd_sim::sha256_hex(body);
        let known_there = world.devices[di].fs.sealed_known_passes().get(&hash).copied();
        if known_there.map_or(true, |known| at < known) {
            plain_bodies.entry(hash).or_insert(format!("carried out on device {di} after pass {at}, before it was known there"));
        }
    }
    // Named, not only counted: an exemption that survives unique bodies is
    // either the copy arm doing its job or a body with two origins, and the
    // line has to let a reader tell which.
    let exempted: Vec<String> = sealed_bodies
        .iter()
        .filter_map(|(h, at)| plain_bodies.get(h).map(|plain_at| format!("{at} -> {plain_at}")))
        .collect();
    eprintln!(
        "SEALED-ORACLE seed={seed} sealed_bodies={} exempted_as_copied_plain={} \
         sealed_names={} unattributed_ring_writes={unattributed} never_known_sealed={never_known} \
         exempted={exempted:?}",
        sealed_bodies.len(),
        exempted.len(),
        sealed_names.len()
    );
    let tree = world.server.tree();
    // Attribution, read without touching the world: which sealed bodies the
    // workload's own swaps carried out of the vault, and by which route each
    // leaked body reached the server -- as the first version of a file (a new
    // upload: a conversion or a creation) or as a later version of a file
    // that already held other bytes (a record reading the body as its edit).
    let carried_out: std::collections::BTreeSet<String> = world
        .swap_pairs()
        .iter()
        .filter(|p| p.source == "chaos")
        .filter_map(|p| p.crossed_out.as_deref().map(jd_sim::sha256_hex))
        .collect();
    let versions = world.server.all_versions();
    let first_change: std::collections::BTreeMap<i64, i64> =
        versions.iter().fold(Default::default(), |mut m, v| {
            let e = m.entry(v.file_id).or_insert(v.change_id);
            *e = (*e).min(v.change_id);
            m
        });
    let (mut by_chaos, mut by_engine, mut as_new_file, mut as_new_version) = (0usize, 0usize, 0usize, 0usize);
    // Which bodies the server ever held SEALED, and which it still holds
    // sealed in a live file -- read by opening what the server stores, so a
    // leak can be sorted by the road it took without asking the engine:
    // never sealed (a file that never uploaded, T1-C), a later version of
    // another file (a record reading the body as its edit, AH / rule 1), a new
    // file beside a sealed copy that still stands (the same bytes minted
    // twice: rule 1's pairing, or a copy out of the vault), a new file whose
    // sealed copy is gone (the conversion shape).
    let mut ever_sealed: std::collections::BTreeSet<String> = Default::default();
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
                if let Ok(plain) = jd_crypto::drive::decrypt_content(ciphertext, &file_key, &held.content_id) {
                    ever_sealed.insert(jd_sim::sha256_hex(&plain));
                }
            }
        }
    }
    let live_ids: std::collections::BTreeSet<i64> =
        world.server.files().into_iter().filter(|f| !f.trashed && f.encrypted).map(|f| f.id).collect();
    let live_sealed: std::collections::BTreeSet<String> = world
        .server
        .vault_files()
        .into_iter()
        .filter(|f| live_ids.contains(&f.id))
        .filter_map(|f| jd_sim::scenario::open_as_the_owner(world, &f).and_then(|(_, h)| h))
        .collect();
    let mut roads: std::collections::BTreeMap<&str, usize> = Default::default();
    let mut leaked = Vec::new();
    let mut excused_by_time = 0usize;
    for (hash, written_at) in &sealed_bodies {
        if plain_bodies.contains_key(hash) || world.server.blob(hash).is_none() {
            continue;
        }
        // Every plaintext version of it made before any engine could know it
        // was sealed: saved in a vault and moved out before a scan (Q4).
        let known_at = known_bodies.get(hash).copied().unwrap_or(i64::MIN);
        if versions.iter().filter(|v| &v.sha256 == hash).all(|v| v.change_id <= known_at) {
            excused_by_time += 1;
            continue;
        }
        let standing_at: Vec<&String> = tree
            .iter()
            .filter(|(_, h)| h.as_deref() == Some(hash.as_str()))
            .map(|(p, _)| p)
            .collect();
        let who = if carried_out.contains(hash) {
            by_chaos += 1;
            "carried-out-by-chaos"
        } else {
            by_engine += 1;
            "not-carried-out"
        };
        let (mut new_file, mut new_version) = (false, false);
        for v in versions.iter().filter(|v| &v.sha256 == hash) {
            if first_change.get(&v.file_id) == Some(&v.change_id) {
                new_file = true;
            } else {
                new_version = true;
            }
        }
        as_new_file += new_file as usize;
        as_new_version += new_version as usize;
        let route = match (new_file, new_version) {
            (true, true) => "new-file+new-version",
            (true, false) => "new-file",
            (false, true) => "new-version",
            (false, false) => "no-version",
        };
        let road = if !ever_sealed.contains(hash) {
            "never_sealed"
        } else if new_version {
            "as_an_edit"
        } else if live_sealed.contains(hash) {
            "beside_a_live_sealed_copy"
        } else {
            "sealed_copy_gone"
        };
        *roads.entry(road).or_default() += 1;
        leaked.push(format!(
            "{} (written at {written_at}) now at {standing_at:?} [{who}, {route}, {road}]",
            &hash[..8]
        ));
    }
    eprintln!(
        "SEALED-LEAKS seed={seed} leaked={} excused_by_time={excused_by_time} carried_out_by_chaos={by_chaos} not_carried_out={by_engine} \
         as_new_file={as_new_file} as_new_version={as_new_version} never_sealed={} as_an_edit={} \
         beside_a_live_sealed_copy={} sealed_copy_gone={}",
        leaked.len(),
        roads.get("never_sealed").copied().unwrap_or(0),
        roads.get("as_an_edit").copied().unwrap_or(0),
        roads.get("beside_a_live_sealed_copy").copied().unwrap_or(0),
        roads.get("sealed_copy_gone").copied().unwrap_or(0),
    );
    assert!(
        leaked.is_empty(),
        "seed {seed}: the plaintext of {} file(s) the user sealed reached the server: {}",
        leaked.len(),
        leaked.join("; ")
    );
    let encrypted = world.server.encrypted_file_ids();
    let in_name_only: Vec<String> = world
        .server
        .all_versions()
        .into_iter()
        .filter(|v| encrypted.contains(&v.file_id))
        .filter(|v| sealed_bodies.contains_key(&v.sha256) || plain_bodies.contains_key(&v.sha256))
        .map(|v| format!("file {} version {} ({})", v.file_id, v.change_id, &v.sha256[..8]))
        .collect();
    assert!(
        in_name_only.is_empty(),
        "seed {seed}: a file the server flags encrypted holds a user's plaintext: {in_name_only:?}"
    );
    let told: Vec<&String> = tree
        .iter()
        .filter(|(_, hash)| hash.is_some())
        .map(|(p, _)| p)
        .filter(|p| {
            let name = leaf(p);
            sealed_names.contains(&name) && !plain_names.contains(&name)
        })
        .collect();
    assert!(
        told.is_empty(),
        "seed {seed}: the real name of a sealed file reached the server: {told:?}"
    );
}

/// The sealed oracle sees a file the WORKLOAD sealed, not only the ring file.
///
/// The pin for the instrument itself. Until 2026-09-12 the oracle knew one
/// hash, the ring body written at setup, so a sealed body the workload wrote
/// could stand on the server in the clear and the check stayed green -- which
/// is what happened on the three-device arm, where only the stranded-file
/// check noticed. Here a user writes into the vault, the world settles, and
/// then the server is handed that plaintext at a plain path by the harness's
/// own hand, the way a confused engine would upload it. The oracle must
/// object, and must object with the body's name; the ring file is untouched
/// so the old one-hash check would have had nothing to say.
#[test]
fn the_sealed_oracle_sees_a_file_the_workload_sealed() {
    let seed = 1;
    let world = sweep_world(seed, &[("laptop", Platform::Linux), ("desktop", Platform::Linux)], 0, false, Vault::FolderRings);
    let laptop = world.device("laptop");
    let body = b"a budget the user sealed and nobody copied";
    laptop.fs.user_write(&format!("{VAULT_ROOT}/budget.xlsx"), body);
    assert!(world.settle().is_some());
    // The world is clean: sealed on both devices, ciphertext on the server.
    assert_sealed_content_never_reached_the_clear(&world, seed);
    // Now the disclosure, under a stranger's name so the name check cannot
    // be what fires.
    world.server.seed_file(None, "quarterly.dat", body);
    let verdict = std::panic::catch_unwind(std::panic::AssertUnwindSafe(|| {
        assert_sealed_content_never_reached_the_clear(&world, seed)
    }));
    let why = match verdict {
        Ok(()) => panic!("the oracle passed a sealed body standing plain on the server"),
        Err(e) => e.downcast_ref::<String>().cloned().unwrap_or_default(),
    };
    assert!(
        why.contains("Private/budget.xlsx") && why.contains("quarterly.dat"),
        "the oracle fired without naming where the body was sealed and where it stands: {why}"
    );
    // And the subtraction: the same body copied plain by the user is theirs
    // to publish, so the same server state is then no leak.
    laptop.fs.user_write("Copy of budget.xlsx", body);
    assert_sealed_content_never_reached_the_clear(&world, seed);
    // But not sealed in name only. The exempted body standing as a version of
    // the file the server flags encrypted is the inside half the subtraction
    // cannot see, and the second check must catch it on its own.
    let sealed_id = world
        .server
        .vault_files()
        .into_iter()
        .find(|f| f.folder_path == VAULT_ROOT)
        .expect("the sealed file is on the server")
        .id;
    world.server.rot_ciphertext(sealed_id, body);
    let verdict = std::panic::catch_unwind(std::panic::AssertUnwindSafe(|| {
        assert_sealed_content_never_reached_the_clear(&world, seed)
    }));
    let why = match verdict {
        Ok(()) => panic!("the oracle passed a user's plaintext as a version of an encrypted file"),
        Err(e) => e.downcast_ref::<String>().cloned().unwrap_or_default(),
    };
    assert!(
        why.contains("flags encrypted") && why.contains(&format!("file {sealed_id} ")),
        "the oracle fired for the wrong reason: {why}"
    );
}

/// Dating knowledge when it was had never excuses the pass that had it:
/// bytes the walk saw in a vault -- listed there, and the record's own -- and
/// that reach the server plain later in that same pass are a leak. Both are
/// dated at the pass's start; with every source dated at its end instead,
/// the oracle passed exactly the leak it exists to catch. A property, not
/// one mechanism: either source alone keeps it red.
#[test]
fn a_body_the_walk_saw_in_a_vault_and_sent_plain_in_that_pass_fires() {
    let seed = 2;
    let world = sweep_world(seed, &[("laptop", Platform::Linux)], 0, false, Vault::FolderRings);
    let laptop = world.device("laptop");
    let body = b"a sealed body leaked by the pass whose walk saw it";
    laptop.fs.user_write(&format!("{VAULT_ROOT}/plan.txt"), body);
    let server = world.server.clone();
    let mut once = true;
    world.server.while_completing_an_upload(move || {
        if std::mem::take(&mut once) {
            server.seed_file(None, "leaked.dat", body);
        }
    });
    world.pass(laptop);
    world.server.while_completing_an_upload(|| {});
    let verdict = std::panic::catch_unwind(std::panic::AssertUnwindSafe(|| {
        assert_sealed_content_never_reached_the_clear(&world, seed)
    }));
    let why = match verdict {
        Ok(()) => panic!("the oracle passed plaintext sent in the pass whose walk saw it in a vault"),
        Err(e) => e.downcast_ref::<String>().cloned().unwrap_or_default(),
    };
    assert!(why.contains("leaked.dat"), "{why}");
}

/// Defect AI's regression pin: two files trading names keep two separate
/// histories.
///
/// No vault, no faults, one device: a person renames two files past each
/// other through a scratch name, the way anyone swaps a draft for a final.
/// The TREE ends correct either way; what this asks is whether either server
/// entity now holds both bodies. Read by path alone, `scan::pair` rule 1 handed
/// each record the other's bytes as an edit of itself and each history took
/// the other file's past; read as a trade (the reset's D2), each record moves
/// with its own file and no new version is written at all.
#[test]
fn two_files_trading_names_keep_two_separate_histories() {
    for platform in [Platform::Linux, Platform::Windows] {
        two_files_trading_names_on(platform);
    }
}

/// On Windows the trade's renames land within NTFS's 15-second tunnelling
/// window, so each file arrives wearing the other's creation time.
fn two_files_trading_names_on(platform: Platform) {
    let seed = 9_950;
    let world = World::of(seed, &[("laptop", platform)]);
    let laptop = world.device("laptop");
    let a = b"the content that belongs to A";
    let b = b"the content that belongs to B";
    laptop.fs.user_write("a.txt", a);
    laptop.fs.user_write("b.txt", b);
    assert!(world.settle().is_some(), "both files go up");
    assert_no_entity_holds_both_sides_of_a_swap(&world, None, seed);
    let versions_before = world.server.all_versions().len();
    world.record_swap_pair(a, b, "slots", false, None);
    laptop.fs.user_rename("a.txt", ".swap.tmp");
    laptop.fs.user_rename("b.txt", "a.txt");
    laptop.fs.user_rename(".swap.tmp", "b.txt");
    assert!(world.settle().is_some(), "the swap settles");
    assert_no_entity_holds_both_sides_of_a_swap(&world, None, seed);
    assert_eq!(
        world.server.all_versions().len(),
        versions_before,
        "a name trade wrote new versions: {:?}",
        world.server.all_versions()
    );
    let tree = world.server.tree();
    assert_eq!(tree.get("a.txt").cloned().flatten(), Some(jd_sim::sha256_hex(b)), "{tree:?}");
    assert_eq!(tree.get("b.txt").cloned().flatten(), Some(jd_sim::sha256_hex(a)), "{tree:?}");
}

/// B-NTFSTUNNEL, the upgrade. A client from before NTFS was read as a volume
/// whose births are names stored each file's real creation time; the shipped
/// client is shown the marker for every file. A trade, and a file renamed and
/// edited, made while the client was off must still read as two moves and one
/// move-and-edit when the new client first runs: the stored births say what
/// the volume now reports before the scan reads them
/// (`Store::read_births_as_names`). Without that, the renamed-and-edited file
/// matches no record and goes up as a new file, its history left behind.
#[test]
fn on_windows_an_upgrade_keeps_a_file_moved_while_the_client_was_off() {
    let seed = 9_951;
    let world = World::of(seed, &[("pc", Platform::Windows)]);
    let pc = world.device("pc");
    pc.fs.show_births_as_names(false);
    pc.fs.user_mkdir("Docs");
    let (x, y) = (b"x, older than the upgrade".as_slice(), b"y, older than the upgrade".as_slice());
    pc.fs.user_write("Docs/x.txt", x);
    pc.fs.user_write("Docs/y.txt", y);
    pc.fs.user_write("Docs/draft.txt", b"a draft older than the upgrade");
    assert!(world.settle().is_some());
    let real_births = |d: &jd_sim::engine::Device| {
        d.store.every_entry().unwrap().iter().filter(|e| {
            e.own_file.is_some_and(|o| o.birth_ns > jd_vfs::INDEX_ONLY_BIRTH)
                || e.synced_fingerprint.is_some_and(|f| f.birth_ns > jd_vfs::INDEX_ONLY_BIRTH)
        }).count()
    };
    assert!(real_births(pc) > 0, "the older client stores real births");
    let draft = world.server.files().into_iter().find(|f| f.name == "draft.txt").unwrap();

    // While the client is off: a trade (each file arrives wearing the
    // other's creation time) and a file renamed and edited, which only its
    // identity can follow.
    world.record_swap_pair(x, y, "slots", false, None);
    pc.fs.user_rename("Docs/x.txt", "Docs/.swap.tmp");
    pc.fs.user_rename("Docs/y.txt", "Docs/x.txt");
    pc.fs.user_rename("Docs/.swap.tmp", "Docs/y.txt");
    pc.fs.user_rename("Docs/draft.txt", "Docs/final.txt");
    pc.fs.user_write("Docs/final.txt", b"the draft, finished");
    pc.fs.show_births_as_names(true);
    assert!(world.settle().is_some());

    assert_no_entity_holds_both_sides_of_a_swap(&world, None, seed);
    let now = world.server.files().into_iter().find(|f| f.id == draft.id).unwrap();
    assert!(!now.trashed && now.name == "final.txt", "the draft lost its history: {now:?}");
    let tree = world.server.tree();
    assert_eq!(tree.get("Docs/x.txt").cloned().flatten(), Some(jd_sim::sha256_hex(y)), "{tree:?}");
    assert_eq!(tree.get("Docs/y.txt").cloned().flatten(), Some(jd_sim::sha256_hex(x)), "{tree:?}");
    assert_eq!(real_births(pc), 0, "every stored birth reads as the volume now reports it");
}

/// B-NTFSTUNNEL, what the upgrade costs: nothing read again. The unchanged
/// check compares size, index and time, never the birth, so a settled tree
/// whose stored births become the marker is not hashed again.
#[test]
fn on_windows_an_upgrade_over_a_settled_tree_reads_no_file() {
    let world = World::of(9_952, &[("pc", Platform::Windows)]);
    let pc = world.device("pc");
    pc.fs.show_births_as_names(false);
    pc.fs.user_mkdir("Docs");
    for n in 0..5 {
        pc.fs.user_write(&format!("Docs/f{n}.txt"), format!("file {n}").as_bytes());
    }
    assert!(world.settle().is_some());
    world.pass(pc);
    let before = pc.fs.reads();
    pc.fs.show_births_as_names(true);
    world.pass(pc);
    assert_eq!(pc.fs.reads(), before, "the upgrade read files again");
}

/// A deleted file's number taken by an unrelated new file, on Windows. Local
/// NTFS never gives a number out twice (a freed MFT record comes back with its
/// sequence raised); a network share hands out its server's inode, which
/// recycles, and is read weak. Either way the deleted file stays deleted and
/// the new one is new: read by its number alone on a share, the deleted file's
/// record took the new file as its next version (the review's F1).
#[test]
fn on_windows_a_new_file_on_a_freed_number_is_a_new_file() {
    for share in [false, true] {
        let world = World::of(9_960, &[("pc", Platform::Windows)]);
        let pc = world.device("pc");
        pc.fs.reuse_file_ids(true);
        pc.fs.network_share(share);
        pc.fs.user_write("a.txt", b"the content of a, a file later deleted");
        assert!(world.settle().is_some());
        let a = world.server.files().into_iter().find(|f| f.name == "a.txt").unwrap();
        pc.fs.user_remove("a.txt");
        pc.fs.user_write("b.txt", b"an unrelated new file");
        assert!(world.settle().is_some());
        let now = world.server.files().into_iter().find(|f| f.id == a.id).unwrap();
        assert!(now.trashed, "share={share}: the deleted file came back as {now:?}");
        assert_eq!(world.server.all_versions().iter().filter(|v| v.file_id == a.id).count(), 1, "share={share}");
    }
}

/// Two folders trading names on Windows. Directory births do not tunnel
/// (measured), and a folder's identity there is its index alone like a
/// file's: each folder keeps its record and its files.
#[test]
fn on_windows_two_folders_trading_names_keep_their_files() {
    let world = World::of(9_953, &[("pc", Platform::Windows)]);
    let pc = world.device("pc");
    pc.fs.user_mkdir("A");
    pc.fs.user_mkdir("B");
    pc.fs.user_write("A/a.txt", b"a file in A");
    pc.fs.user_write("B/b.txt", b"a file in B");
    assert!(world.settle().is_some());
    let versions = world.server.all_versions().len();
    let files = world.server.files();
    pc.fs.user_rename("A", ".swap.tmp");
    pc.fs.user_rename("B", "A");
    pc.fs.user_rename(".swap.tmp", "B");
    assert!(world.settle().is_some());
    let tree = world.server.tree();
    assert_eq!(tree.get("B/a.txt").cloned().flatten(), Some(jd_sim::sha256_hex(b"a file in A")), "{tree:?}");
    assert_eq!(tree.get("A/b.txt").cloned().flatten(), Some(jd_sim::sha256_hex(b"a file in B")), "{tree:?}");
    assert_eq!(world.server.all_versions().len(), versions, "a trade wrote versions");
    for f in files {
        assert!(world.server.files().iter().any(|g| g.id == f.id && !g.trashed), "{} lost its record", f.name);
    }
}

/// No live disk identity is agreed by two live file records on any device --
/// the reset's T1, one file with two records, each version history holding
/// part of the other's.
fn assert_one_record_per_file(world: &World) {
    for d in &world.devices {
        let mut holders: std::collections::HashMap<u64, Vec<i64>> = std::collections::HashMap::new();
        for e in d.store.every_entry().unwrap() {
            if e.id.entity_type != jd_core::model::EntityType::File || e.remote_deleted {
                continue;
            }
            if let Some(id) = e.synced_fingerprint.map(|f| f.file_id).filter(|id| *id != 0) {
                holders.entry(id).or_default().push(e.id.server_id);
            }
        }
        holders.retain(|_, ids| ids.len() > 1);
        assert!(holders.is_empty(), "{}: one file, two records: {holders:?}", d.name);
    }
}

/// T1-B: a name trade with a slot whose download never landed here.
///
/// A download lands on the laptop and the user saves over it in the landing
/// window, so its record has nothing agreed on this disk; the user then trades
/// that file's name with a synced one. Scan rule 1 must read the trade: the
/// synced record's own file stands at a path held by a record that is not at
/// home (it has nothing here to be at home with). Read as an edit, the
/// synced record took the stranger's bytes as a new version and its own file
/// was minted again as a second record.
#[test]
fn a_trade_with_a_download_the_user_saved_over_is_read_as_a_trade() {
    let seed = 9_952;
    let mut world = World::of(seed, &[("laptop", Platform::Linux), ("desktop", Platform::Linux)]);
    let mine = b"the laptop's own synced file";
    world.device("laptop").fs.user_write("doc-10.txt", mine);
    assert!(world.settle().is_some(), "the laptop's file goes up");
    world.device("desktop").fs.user_write("doc-20.txt", b"the desktop's new file");
    let desktop = world.device("desktop");
    world.pass(desktop);
    world.user_saves_while_downloads_land(1, 1);
    let laptop = world.device("laptop");
    world.pass(laptop);
    assert_eq!(world.saves_made_while_downloads_landed(), 1, "the landing window was entered");
    let saved = laptop.fs.peek("doc-20.txt").expect("the user's save stands at doc-20");
    let pending = laptop
        .store
        .every_entry()
        .unwrap()
        .into_iter()
        .find(|e| e.remote.name == "doc-20.txt")
        .expect("the laptop has a record for doc-20");
    assert!(
        pending.synced_placement.is_none(),
        "construction: doc-20's download must not have landed ({pending:?})"
    );
    world.record_swap_pair(mine, &saved, "slots", false, None);
    laptop.fs.user_rename("doc-10.txt", ".swap.tmp");
    laptop.fs.user_rename("doc-20.txt", "doc-10.txt");
    laptop.fs.user_rename(".swap.tmp", "doc-20.txt");
    assert!(world.settle().is_some(), "the trade settles");
    assert_converged(&world);
    assert_one_record_per_file(&world);
    assert_no_entity_holds_both_sides_of_a_swap(&world, None, seed);
}

/// Where a body stands: its paths on a disk, and on the server.
fn paths_of(world: &World, device: &str, body: &[u8]) -> (Vec<String>, Vec<String>) {
    let fs = &world.device(device).fs;
    let disk = fs.all_paths().into_iter().filter(|p| fs.peek(p).as_deref() == Some(body)).collect();
    let sha = jd_sim::sha256_hex(body);
    let server = jd_sim::scenario::owner_view_of_the_server(world)
        .into_iter()
        .filter(|(_, h)| h.as_deref() == Some(sha.as_str()))
        .map(|(p, _)| p)
        .collect();
    (disk, server)
}

/// The shared construction for T1-A's pins: in the middle of a laptop pass --
/// while an upload completes, after the scan and before a planned download of
/// `incoming` lands -- the user moves the synced `report.txt` onto
/// `incoming`'s path and saves a new file under the report's old name.
/// `fail_the_rename` refuses make_room's rename once: the store is written
/// and the disk is not, which is the state a kill between the two leaves.
fn move_onto_a_landing_download(
    world: &World,
    report_path: &str,
    incoming_path: &str,
    mine: &'static [u8],
    fresh: &'static [u8],
    fail_the_rename: bool,
) {
    let laptop = world.device("laptop");
    laptop.fs.user_write("other.txt", b"something to upload first");
    let disk = laptop.fs.clone();
    let target = incoming_path.to_string();
    let report = report_path.to_string();
    let refuse = fail_the_rename.then(|| incoming_path.to_string());
    let fired = std::sync::Arc::new(std::sync::atomic::AtomicBool::new(false));
    let armed = fired.clone();
    world.server.while_completing_an_upload(move || {
        if armed.load(std::sync::atomic::Ordering::SeqCst)
            || disk.peek(&target).is_some()
            || disk.peek(&report).as_deref() != Some(mine)
        {
            return;
        }
        armed.store(true, std::sync::atomic::Ordering::SeqCst);
        disk.user_rename(&report, &target);
        disk.user_write(&report, fresh);
        if let Some(path) = &refuse {
            disk.fail_next(jd_sim::FsOp::Rename, Some(path), jd_sim::FailureKind::Io, 1);
        }
    });
    world.record_swap_pair(mine, fresh, "slots", false, None);
    world.pass(laptop);
    assert!(
        fired.load(std::sync::atomic::Ordering::SeqCst),
        "construction: the move must happen mid-pass, before the download lands"
    );
}

/// T1-A: `make_room` moves aside a file whose record it knows.
///
/// The download makes room: the synced report goes aside under the
/// download's conflict name, and its record follows it there and owes the
/// server the same move -- the user's move stands. End state: the download
/// at its name; the report at the download name's conflict name, on the
/// server too, with its own bytes and history; the new file once, at the
/// report's old name, as a record of its own; one record per file.
#[test]
fn a_file_moved_onto_a_landing_download_keeps_the_users_move() {
    let seed = 9_953;
    let world = World::of(seed, &[("laptop", Platform::Linux), ("desktop", Platform::Linux)]);
    const MINE: &[u8] = b"the laptop's synced report";
    const FRESH: &[u8] = b"a new file saved under the report's old name";
    let incoming = b"the desktop's file the laptop is about to download";
    world.device("laptop").fs.user_write("report.txt", MINE);
    assert!(world.settle().is_some(), "the report goes up");
    world.device("desktop").fs.user_write("incoming.txt", incoming);
    world.pass(world.device("desktop"));
    move_onto_a_landing_download(&world, "report.txt", "incoming.txt", MINE, FRESH, false);
    assert!(world.settle().is_some(), "the fleet settles");
    assert_converged(&world);
    assert_one_record_per_file(&world);
    assert_no_entity_holds_both_sides_of_a_swap(&world, None, seed);
    let laptop = world.device("laptop");
    assert_eq!(laptop.fs.peek("incoming.txt").as_deref(), Some(&incoming[..]), "the download is at its name");
    let (disk, server) = paths_of(&world, "laptop", MINE);
    assert!(
        disk.len() == 1 && disk[0].starts_with("incoming (conflicted copy") && server == disk,
        "the report keeps the user's move, under the download's conflict name, on both sides: disk {disk:?} server {server:?}"
    );
    let (disk, server) = paths_of(&world, "laptop", FRESH);
    assert!(disk == ["report.txt"] && server == disk, "the new file once, at the old name: disk {disk:?} server {server:?}");
}

/// T1-A across folders -- plat3 75427's shape. The user's move takes the
/// report out of the root into `Sub`, onto a download's name there. Taken
/// home to its server name, the report stood in the root, a folder the user
/// had moved it out of. It stays in `Sub`, under the conflict name, on the
/// server too.
#[test]
fn a_file_moved_across_folders_onto_a_landing_download_stays_in_the_users_folder() {
    let seed = 9_955;
    let world = World::of(seed, &[("laptop", Platform::Linux), ("desktop", Platform::Linux)]);
    const MINE: &[u8] = b"the laptop's synced report, soon in Sub";
    const FRESH: &[u8] = b"a new file saved under the report's old name at the root";
    let incoming = b"the desktop's file in Sub";
    world.device("laptop").fs.user_write("report.txt", MINE);
    world.device("laptop").fs.user_mkdir("Sub");
    assert!(world.settle().is_some(), "the report and Sub go up");
    world.device("desktop").fs.user_write("Sub/incoming.txt", incoming);
    world.pass(world.device("desktop"));
    move_onto_a_landing_download(&world, "report.txt", "Sub/incoming.txt", MINE, FRESH, false);
    assert!(world.settle().is_some(), "the fleet settles");
    assert_converged(&world);
    assert_one_record_per_file(&world);
    assert_no_entity_holds_both_sides_of_a_swap(&world, None, seed);
    let (disk, server) = paths_of(&world, "laptop", MINE);
    assert!(
        disk.len() == 1 && disk[0].starts_with("Sub/incoming (conflicted copy") && server == disk,
        "the report stays in the folder the user put it in, on both sides: disk {disk:?} server {server:?}"
    );
}

/// T1-A in the window a kill leaves: the owner's agreement and the server
/// move it owes are written, and make_room's rename then fails once, so the
/// file is still at the download's name. The move is queued; the file is
/// found by its own inode; the end state is T1-A's.
#[test]
fn a_file_moved_onto_a_landing_download_survives_a_failed_set_aside() {
    let seed = 9_956;
    let world = World::of(seed, &[("laptop", Platform::Linux), ("desktop", Platform::Linux)]);
    const MINE: &[u8] = b"the laptop's synced report, set aside late";
    const FRESH: &[u8] = b"a new file saved under the old name, before a failed set-aside";
    let incoming = b"the desktop's file, landing on the second try";
    world.device("laptop").fs.user_write("report.txt", MINE);
    assert!(world.settle().is_some(), "the report goes up");
    world.device("desktop").fs.user_write("incoming.txt", incoming);
    world.pass(world.device("desktop"));
    move_onto_a_landing_download(&world, "report.txt", "incoming.txt", MINE, FRESH, true);
    assert!(world.settle().is_some(), "the fleet settles");
    assert_converged(&world);
    assert_one_record_per_file(&world);
    assert_no_entity_holds_both_sides_of_a_swap(&world, None, seed);
    let laptop = world.device("laptop");
    assert_eq!(laptop.fs.peek("incoming.txt").as_deref(), Some(&incoming[..]), "the download is at its name");
    let (disk, server) = paths_of(&world, "laptop", MINE);
    assert!(
        disk.len() == 1 && disk[0].starts_with("incoming (conflicted copy") && server == disk,
        "the report keeps the user's move on both sides: disk {disk:?} server {server:?}"
    );
}

/// T1-A's owed move under its own key each time one op makes room twice.
///
/// The download's first set-aside is written and its rename fails once; before
/// the retry, the user saves a new file at the first aside name, so the retry
/// sets the report aside under the next name. Two follows from one op, two
/// different requests: keyed on the op alone, the second reused the first's
/// key, the server refused it for good, and the report's record stayed busy
/// with a move that never completes.
#[test]
fn one_download_setting_a_file_aside_twice_owes_each_move_under_its_own_key() {
    let seed = 9_958;
    let world = World::of(seed, &[("laptop", Platform::Linux), ("desktop", Platform::Linux)]);
    const MINE: &[u8] = b"the laptop's synced report, set aside twice";
    const FRESH: &[u8] = b"a new file under the report's old name";
    let incoming = b"the desktop's file, landing on the retry";
    let laptop = world.device("laptop");
    laptop.fs.user_write("report.txt", MINE);
    assert!(world.settle().is_some(), "the report goes up");
    world.device("desktop").fs.user_write("incoming.txt", incoming);
    world.pass(world.device("desktop"));
    move_onto_a_landing_download(&world, "report.txt", "incoming.txt", MINE, FRESH, true);
    let first_aside = "incoming (conflicted copy 2026-07-31 from laptop).txt";
    assert!(
        laptop.store.queued_ops().unwrap().iter().any(|o| o.kind == "move_remote" && o.params.contains(first_aside)),
        "construction: the first follow owes a move to {first_aside}: {:?}",
        laptop.store.queued_ops().unwrap()
    );
    laptop.fs.user_write(first_aside, b"the user's own file at the first aside name");
    assert!(world.settle().is_some(), "the fleet settles");
    assert_eq!(world.server.key_conflicts(), 0, "a key was offered again for a different request");
    assert_converged(&world);
    assert_one_record_per_file(&world);
    assert_eq!(laptop.fs.peek("incoming.txt").as_deref(), Some(&incoming[..]), "the download is at its name");
    let (disk, server) = paths_of(&world, "laptop", MINE);
    assert!(
        disk.len() == 1 && disk[0].starts_with("incoming (conflicted copy") && disk[0] != first_aside && server == disk,
        "the report under the second aside name, on both sides: disk {disk:?} server {server:?}"
    );
}

/// T1-A inside a vault: the owed server move goes through `move_remote` like
/// any other, which sends the sealed file's name sealed. The report keeps
/// the user's move in the owner's view of the server, nothing reaches the
/// server in the clear, and one record per file.
#[test]
fn a_sealed_file_moved_onto_a_landing_download_keeps_the_users_move() {
    let seed = 9_957;
    let vault = jd_sim::SimVault::new(seed);
    let mut world = World::of(seed, &[("laptop", Platform::Linux), ("desktop", Platform::Linux)]);
    world.give_vault("laptop", &vault);
    world.give_vault("desktop", &vault);
    world.server.set_vault_public_key(1, &vault.public_key_b64);
    world.server.seed_encrypted_folder(None, "Private");
    assert!(world.settle().is_some(), "the vault reaches both devices");
    const MINE: &[u8] = b"the laptop's sealed report";
    const FRESH: &[u8] = b"a new sealed file under the report's old name";
    let incoming = b"the desktop's sealed file";
    world.device("laptop").fs.user_write("Private/report.txt", MINE);
    assert!(world.settle().is_some(), "the report goes up sealed");
    world.device("desktop").fs.user_write("Private/incoming.txt", incoming);
    world.pass(world.device("desktop"));
    move_onto_a_landing_download(&world, "Private/report.txt", "Private/incoming.txt", MINE, FRESH, false);
    assert!(world.settle().is_some(), "the fleet settles");
    assert_converged(&world);
    assert_one_record_per_file(&world);
    assert_no_entity_holds_both_sides_of_a_swap(&world, None, seed);
    let (disk, server) = paths_of(&world, "laptop", MINE);
    assert!(
        disk.len() == 1 && disk[0].starts_with("Private/incoming (conflicted copy") && server == disk,
        "the sealed report keeps the user's move, owner's view: disk {disk:?} server {server:?}"
    );
    let private = world.server.folder_id_at("Private").expect("the vault folder");
    let plain: Vec<String> = world
        .server
        .files()
        .into_iter()
        .filter(|f| !f.trashed && !f.encrypted && f.folder == Some(private))
        .map(|f| f.name)
        .collect();
    assert!(plain.is_empty(), "a vault file reached the server in the clear: {plain:?}");
}

/// T1-A': an upload does not erase the move it still owes.
///
/// The laptop's new version of the report is queued and its first attempt
/// fails (the read is refused once). Meanwhile the desktop moves the report
/// into `Moved`. The laptop's next pass absorbs the move -- the record's
/// `remote` names `Moved/report.txt` -- and runs the queued upload first,
/// reading the version from the agreed placement at the root. Agreeing
/// afterwards on the server's placement said the file already stood in
/// `Moved` while it stood at the root, so the next scan read the laptop as
/// moving it back, and the desktop's move was undone on the server. Seen
/// in the sweep through T1-A's owed moves (kill2 75124, held-out 75239); the
/// shape needs nothing but a rename landing while an upload is queued.
#[test]
fn an_edit_uploaded_before_an_owed_move_does_not_erase_the_move() {
    let seed = 9_954;
    let world = World::of(seed, &[("laptop", Platform::Linux), ("desktop", Platform::Linux)]);
    let edited = b"the laptop's report, edited";
    let laptop = world.device("laptop");
    laptop.fs.user_write("report.txt", b"the report");
    world.device("laptop").fs.user_mkdir("Moved");
    assert!(world.settle().is_some(), "the report goes up");
    laptop.fs.user_write("report.txt", edited);
    // The scan's open to hash it passes; the upload's fails.
    laptop
        .fs
        .fail_after(jd_sim::FsOp::OpenRead, Some("report.txt"), jd_sim::FailureKind::Io, 1, 1);
    world.pass(laptop);
    assert!(
        laptop.store.queued_ops().unwrap().iter().any(|o| o.kind == "upload_version"),
        "construction: the version upload is still queued"
    );
    let desktop = world.device("desktop");
    desktop.fs.user_rename("report.txt", "Moved/report.txt");
    world.pass(desktop);
    assert!(world.settle().is_some(), "the fleet settles");
    assert_converged(&world);
    assert_one_record_per_file(&world);
    let (disk, server) = paths_of(&world, "laptop", edited);
    assert!(
        disk == ["Moved/report.txt"] && server == disk,
        "the edit lands where the desktop moved the report, on both sides: disk {disk:?} server {server:?}"
    );
}

/// The custody oracle sees a file that keeps its bytes and loses its folder.
///
/// The pin for the instrument itself: the Defect AA shape, made by hand. A
/// user puts `keep.txt` in `Docs`; the server then moves it into `Other`
/// (here by the harness's hand, in life by an engine that followed a name),
/// and every device takes the move. Both sides converge, nothing is lost,
/// no record is stranded -- every oracle the sweep had before WP1d is green,
/// which is the point (`reference_estate_oracle_blind_to_custody`). The
/// custody oracle must object, naming the folder it stands in and the folder
/// it was put in.
#[test]
fn a_file_that_keeps_its_bytes_and_loses_its_folder() {
    let seed = 9_951;
    let world = World::of(seed, &[("laptop", Platform::Linux), ("desktop", Platform::Linux)]);
    let laptop = world.device("laptop");
    laptop.fs.user_mkdir("Docs");
    laptop.fs.user_mkdir("Other");
    laptop.fs.user_write("Docs/keep.txt", b"the body that belongs in Docs");
    assert!(world.settle().is_some(), "the folders and the file go up");
    let mut custody = Custody::default();
    for (di, d) in world.devices.iter().enumerate() {
        custody.adopt_standing(di, d);
        custody.learn(di, d, false);
    }
    let docs = world.server.folder_id_at("Docs").unwrap();
    let other = world.server.folder_id_at("Other").unwrap();
    assert_every_file_is_in_a_folder_the_user_put_it_in(&world, &custody, seed);
    let keep = world
        .server
        .files()
        .into_iter()
        .find(|f| f.name == "keep.txt")
        .expect("keep.txt is on the server");
    assert_eq!(keep.folder, Some(docs));
    world
        .server
        .action(
            "drive_move",
            &serde_json::json!({ "entity_type": "file", "entity_id": keep.id, "parent_id": other }),
        )
        .unwrap();
    assert!(world.settle().is_some(), "every device takes the move");
    assert_converged(&world);
    assert_no_entry_is_stranded(&world);
    assert_no_live_orphan_on_the_server(&world);
    assert!(
        laptop.fs.exists("Other/keep.txt") && !laptop.fs.exists("Docs/keep.txt"),
        "the move landed on the disk"
    );
    let verdict = std::panic::catch_unwind(std::panic::AssertUnwindSafe(|| {
        assert_every_file_is_in_a_folder_the_user_put_it_in(&world, &custody, seed)
    }));
    let why = match verdict {
        Ok(()) => panic!("the custody oracle did not fire on a file that lost its folder"),
        Err(e) => e.downcast_ref::<String>().cloned().unwrap_or_default(),
    };
    assert!(
        why.contains(&format!("file {} (keep.txt) stands in [{other} \"Other\"], put in [{docs} \"Docs\"]", keep.id)),
        "the oracle fired without naming the file and both folders: {why}"
    );
}

/// A chaos swap lends each body the directory the other stood in at that
/// moment. Here `y.txt` stands in `S` on pc only because pc applied a move
/// no user made on any device of this world (the harness's hand on the
/// server), and `S` is a directory the engine made there, never written into.
/// The swap carries `x.txt`'s body into `S`, and the engine rightly keeps it
/// there. Lent only the folders the ledger put `y.txt` in, the check read
/// that as misplaced (reset B7, plain2 75221).
#[test]
fn a_chaos_swap_lends_each_body_the_directory_the_other_stood_in() {
    let seed = 9_948;
    let world = World::of(seed, &[("mac", Platform::Linux), ("pc", Platform::Linux)]);
    let mac = world.device("mac");
    let pc = world.device("pc");
    mac.fs.user_mkdir("A");
    mac.fs.user_write("A/x.txt", b"x, which the user put in A");
    mac.fs.user_write("A/y.txt", b"y, which the user put in A");
    assert!(world.settle().is_some());
    let mut custody = Custody::default();
    for (di, d) in world.devices.iter().enumerate() {
        custody.adopt_standing(di, d);
        custody.learn(di, d, false);
    }
    let pass = |custody: &mut Custody, di: usize| {
        world.pass(&world.devices[di]);
        custody.note_swaps(&world);
        custody.learn(di, &world.devices[di], false);
    };
    mac.fs.user_mkdir("S");
    pass(&mut custody, 0);
    pass(&mut custody, 1);
    let s = world.server.folder_id_at("S").expect("S went up");
    let y = world.server.files().into_iter().find(|f| f.name == "y.txt").expect("y.txt is on the server");
    world
        .server
        .action("drive_move", &serde_json::json!({ "entity_type": "file", "entity_id": y.id, "parent_id": s }))
        .unwrap();
    pass(&mut custody, 1);
    assert!(pc.fs.exists("S/y.txt"), "pc took the move");
    world.swap_names_by_chaos("pc", "A/x.txt", "S/y.txt");
    pass(&mut custody, 1);
    assert!(world.settle().is_some());
    custody.attribute_harness_writes(&world);
    custody.note_swaps(&world);
    for (di, d) in world.devices.iter().enumerate() {
        custody.learn(di, d, true);
    }
    let x_body = jd_sim::sha256_hex(b"x, which the user put in A");
    let x = world.server.files().into_iter().find(|f| !f.trashed && f.sha256 == x_body).expect("x's body is on the server");
    assert_eq!(x.folder, Some(s), "the engine keeps x's body where the swap carried it");
    assert_every_file_is_in_a_folder_the_user_put_it_in(&world, &custody, seed);
}

/// A body the harness wrote by its own hand is credited to the folder it was
/// written into, not only to the file the shared path map names at its path:
/// that file may stand in another folder of the same name. Here mac put
/// `f.txt` in `A`, renamed `A` to `Old` and made a new `A`; a hand on pc then
/// writes a new `A/f.txt`, into the new folder, where the engine keeps it.
/// Lent only the path map's file, the check read it as misplaced
/// (longhostile-3dev 61066).
#[test]
fn a_harness_write_is_credited_to_the_folder_it_was_written_into() {
    let seed = 9_947;
    let world = World::of(seed, &[("mac", Platform::Linux), ("pc", Platform::Linux)]);
    let mac = world.device("mac");
    let pc = world.device("pc");
    mac.fs.user_mkdir("A");
    assert!(world.settle().is_some());
    let mut custody = Custody::default();
    for (di, d) in world.devices.iter().enumerate() {
        custody.adopt_standing(di, d);
        custody.learn(di, d, false);
    }
    mac.fs.user_write("A/f.txt", b"the file the user put in the first A");
    custody.wrote(0, mac, "A/f.txt", b"the file the user put in the first A");
    assert!(world.settle().is_some());
    let first = world.server.folder_id_at("A").expect("A went up");
    mac.fs.user_rename("A", "Old");
    mac.fs.user_mkdir("A");
    assert!(world.settle().is_some());
    let second = world.server.folder_id_at("A").expect("the new A went up");
    assert_ne!(first, second, "the new A is another folder");
    pc.fs.user_write("A/f.txt", b"a hand writes into the new A");
    assert!(world.settle().is_some());
    custody.attribute_harness_writes(&world);
    for (di, d) in world.devices.iter().enumerate() {
        custody.learn(di, d, true);
    }
    let body = jd_sim::sha256_hex(b"a hand writes into the new A");
    let f = world.server.files().into_iter().find(|f| !f.trashed && f.sha256 == body).expect("the hand's body is on the server");
    assert_eq!(f.folder, Some(second), "the engine keeps it in the folder it was written into");
    assert_every_file_is_in_a_folder_the_user_put_it_in(&world, &custody, seed);
}

/// A body the harness wrote by its own hand is credited to the file it was
/// written to, by the identity this disk follows it by, not to the file the
/// shared path map names at its path: on this disk another file may stand at
/// that name. Here `f.txt` is renamed `g.txt` on the server, so on pc f's own
/// file stands at `A/g.txt`, a name the path map gives `g`, which mac moved to
/// `B`. A hand on pc saves f and trades it with `B/g.txt`, and mac's edit of f
/// follows f into `B`. Credited to g, the hand's save lent f's edit nothing,
/// and the check read it as misplaced (plat3 75664).
#[test]
fn a_harness_write_is_credited_to_the_file_it_was_written_to() {
    let seed = 9_948;
    let world = World::of(seed, &[("mac", Platform::Linux), ("pc", Platform::Linux)]);
    let mac = world.device("mac");
    let pc = world.device("pc");
    mac.fs.user_mkdir("A");
    mac.fs.user_mkdir("B");
    assert!(world.settle().is_some());
    let mut custody = Custody::default();
    for (di, d) in world.devices.iter().enumerate() {
        custody.adopt_standing(di, d);
        custody.learn(di, d, false);
    }
    let pass = |custody: &mut Custody, di: usize| {
        world.pass(&world.devices[di]);
        custody.note_swaps(&world);
        custody.learn(di, &world.devices[di], false);
    };
    mac.fs.user_write("A/f.txt", b"f, which the user put in A");
    custody.wrote(0, mac, "A/f.txt", b"f, which the user put in A");
    mac.fs.user_write("A/g.txt", b"g, which the user put in A");
    custody.wrote(0, mac, "A/g.txt", b"g, which the user put in A");
    pass(&mut custody, 0);
    pass(&mut custody, 1);
    mac.fs.user_rename("A/g.txt", "B/g.txt");
    custody.moved(0, mac, "A/g.txt", "B/g.txt");
    pass(&mut custody, 0);
    pass(&mut custody, 1);
    assert!(pc.fs.exists("B/g.txt"), "pc took g's move");
    let f = world.server.files().into_iter().find(|x| x.name == "f.txt").expect("f.txt is on the server");
    world
        .server
        .action("drive_rename", &serde_json::json!({ "entity_type": "file", "entity_id": f.id, "name": "g.txt" }))
        .unwrap();
    pass(&mut custody, 1);
    assert!(pc.fs.exists("A/g.txt") && !pc.fs.exists("A/f.txt"), "pc took the rename: f stands at A/g.txt");
    const EDIT: &[u8] = b"mac's edit of f";
    mac.fs.user_write("A/f.txt", EDIT);
    custody.wrote(0, mac, "A/f.txt", EDIT);
    pc.fs.user_write("A/g.txt", b"a hand on pc saves f");
    world.swap_names_by_chaos("pc", "A/g.txt", "B/g.txt");
    pass(&mut custody, 0);
    pass(&mut custody, 1);
    assert!(world.settle().is_some());
    custody.attribute_harness_writes(&world);
    custody.note_swaps(&world);
    for (di, d) in world.devices.iter().enumerate() {
        custody.learn(di, d, true);
    }
    let b = world.server.folder_id_at("B").expect("B went up");
    let edit = world.server.files().into_iter().find(|x| !x.trashed && x.sha256 == jd_sim::sha256_hex(EDIT)).expect("mac's edit is on the server");
    assert_eq!(edit.id, f.id, "the edit is f's");
    assert_eq!(edit.folder, Some(b), "f, and its edit with it, went where the trade carried it");
    assert_every_file_is_in_a_folder_the_user_put_it_in(&world, &custody, seed);
}

/// The hand saves into the name a download is landing on while that name is
/// still empty on this disk: the save makes a new file, which the engine
/// sends up as a copy of its own. It is credited to that new file alone, not
/// to the file the path map names there, whose download was arriving and
/// which never stood on this disk (onekey 78463, winname 124023).
#[test]
fn a_harness_save_that_made_its_file_is_credited_to_that_file_alone() {
    let seed = 9_949;
    let world = World::of(seed, &[("mac", Platform::Linux), ("pc", Platform::Linux)]);
    let mac = world.device("mac");
    let pc = world.device("pc");
    mac.fs.user_mkdir("A");
    assert!(world.settle().is_some());
    let mut custody = Custody::default();
    for (di, d) in world.devices.iter().enumerate() {
        custody.adopt_standing(di, d);
        custody.learn(di, d, false);
    }
    mac.fs.user_write("A/f.txt", b"f, which the user put in A on mac");
    custody.wrote(0, mac, "A/f.txt", b"f, which the user put in A on mac");
    world.pass(mac);
    custody.learn(0, mac, false);
    const SAVED: &[u8] = b"a hand on pc saves into f's landing name";
    let disk = pc.fs.clone();
    let once = std::sync::Arc::new(std::sync::Mutex::new(false));
    let fired = once.clone();
    pc.fs.while_a_download_lands(move |target| {
        let mut done = fired.lock().unwrap();
        if !*done && target.ends_with("A/f.txt") {
            *done = true;
            assert!(disk.peek("A/f.txt").is_none(), "construction: the name is empty on pc");
            disk.user_write_at_the_engines_name("A/f.txt", SAVED);
        }
    });
    world.pass(pc);
    assert!(*once.lock().unwrap(), "construction: the save landed in the window");
    assert!(world.settle().is_some());
    custody.attribute_harness_writes(&world);
    custody.note_swaps(&world);
    for (di, d) in world.devices.iter().enumerate() {
        custody.learn(di, d, true);
    }
    let f = *custody.file_of_path.get("A/f.txt").expect("the path map names f");
    let saved = jd_sim::sha256_hex(SAVED);
    assert!(
        !custody.intents.iter().any(|(h, k)| *h == saved && *k == f),
        "the save that made its own file is credited to f, a file that never stood on pc"
    );
    assert!(custody.intents.iter().any(|(h, _)| *h == saved), "the save is credited to some file");
    assert_every_file_is_in_a_folder_the_user_put_it_in(&world, &custody, seed);
}

/// Two devices with `A/f.txt` written on mac and edited on pc, settled.
fn an_edited_file_in_a_shared_folder(seed: u64) -> (World, Custody) {
    let world = World::of(seed, &[("mac", Platform::Linux), ("pc", Platform::Linux)]);
    let mut custody = Custody::default();
    let mac = world.device("mac");
    let pc = world.device("pc");
    mac.fs.user_write("A/f.txt", b"the first body");
    custody.wrote(0, mac, "A/f.txt", b"the first body");
    assert!(world.settle().is_some());
    pc.fs.user_write("A/f.txt", b"the edit");
    custody.wrote(1, pc, "A/f.txt", b"the edit");
    assert!(world.settle().is_some());
    (world, custody)
}

/// The edit oracle sees an edit the trash took without any user's delete:
/// here the folder is trashed on the server by no device's user, and the
/// edit goes with it. No other oracle fires on that -- the body is in the
/// server's history, so `nothing_lost` counts it found, and custody judges
/// only live files -- which is how B-O1 passed every sweep.
#[test]
fn an_edit_the_trash_took_without_a_users_delete_fires_the_edit_oracle() {
    let seed = 9_948;
    let (world, custody) = an_edited_file_in_a_shared_folder(seed);
    let a = world.server.folder_id_at("A").expect("A went up");
    world
        .server
        .action("drive_trash", &serde_json::json!({ "entity_type": "folder", "entity_id": a }))
        .expect("the trash should be accepted");
    assert!(world.settle().is_some());
    let verdict = edits_lost_to_acts_that_never_saw_them(&world, &custody, seed);
    assert_eq!(verdict.superseded_seen, 1, "pc saw the first body when it saved over it: {verdict:?}");
    assert_eq!(verdict.lost.len(), 1, "the edit went to the trash and no user's act saw it go: {verdict:?}");
    let fired = std::panic::catch_unwind(std::panic::AssertUnwindSafe(|| {
        assert_no_edit_was_lost_to_an_act_that_never_saw_it(&world, &custody, seed)
    }));
    assert!(fired.is_err(), "the edit oracle fires on an edit lost to the trash");
}

/// A save buried under a later one that never saw it fires the edit oracle on
/// a server that takes any version (B10's race: pc's save reaches the server
/// while mac's later, blind one is on its way), and does not where the server
/// refuses a version over a head that moved: both stand, one as a copy.
#[test]
fn a_save_buried_under_a_later_one_that_never_saw_it_fires_the_edit_oracle() {
    const PEER: &[u8] = b"pc's save, which reached the server first";
    const MAC: &[u8] = b"mac's later save, made without seeing pc's";
    for (old_server, fires) in [(true, true), (false, false)] {
        let seed = 9_947;
        let world = World::of(seed, &[("mac", Platform::Linux), ("pc", Platform::Linux)]);
        world.server.ignores_upload_base(old_server);
        let mut custody = Custody::default();
        let mac = world.device("mac");
        let pc = world.device("pc");
        mac.fs.user_write("doc.txt", b"the version both agreed");
        custody.wrote(0, mac, "doc.txt", b"the version both agreed");
        assert!(world.settle().is_some());
        let id = world.server.files().into_iter().find(|f| f.name == "doc.txt").unwrap().id;
        custody.wrote(1, pc, "doc.txt", PEER);
        mac.fs.user_write("doc.txt", MAC);
        custody.wrote(0, mac, "doc.txt", MAC);
        let server = world.server.clone();
        let done = std::sync::Arc::new(std::sync::Mutex::new(false));
        let once = done.clone();
        world.server.while_completing_an_upload(move || {
            let mut d = once.lock().unwrap();
            if !*d {
                *d = true;
                server.seed_version(id, PEER);
            }
        });
        world.pass(mac);
        world.server.while_completing_an_upload(|| {});
        assert!(*done.lock().unwrap(), "construction: nothing landed mid-upload");
        assert!(world.settle().is_some());
        let verdict = edits_lost_to_acts_that_never_saw_them(&world, &custody, seed);
        if fires {
            assert_eq!(verdict.lost.len(), 1, "an older server buries pc's save: {verdict:?}");
        } else {
            assert!(verdict.lost.is_empty(), "both saves stand where bases are read: {verdict:?}");
        }
        let _ = pc;
    }
}

/// A delete made with the edit in sight wins: mac has pc's edit on its disk
/// when its user deletes the folder, so the edit is the user's to throw away.
#[test]
fn a_delete_that_saw_the_edit_does_not_fire_the_edit_oracle() {
    let seed = 9_949;
    let (world, mut custody) = an_edited_file_in_a_shared_folder(seed);
    let mac = world.device("mac");
    assert_eq!(mac.fs.peek("A/f.txt").as_deref(), Some(&b"the edit"[..]), "the edit reached mac");
    custody.removing(0, mac, "A");
    mac.fs.user_remove("A");
    assert!(world.settle().is_some());
    let verdict = edits_lost_to_acts_that_never_saw_them(&world, &custody, seed);
    assert_eq!(verdict.superseded_seen, 2, "both bodies were taken off a disk they stood on: {verdict:?}");
    assert!(verdict.lost.is_empty(), "{verdict:?}");
}

/// A new file under a folder deleted on a device that never had it keeps
/// the folder (owner decision D1): mac puts a new file in `A` and sends it,
/// and pc's user deletes `A` before pc has ever seen the file. The file is
/// live at the end, so nothing is lost and nothing is set aside as never
/// had.
#[test]
fn a_file_its_folders_deleter_never_had_stays_live() {
    let seed = 9_950;
    let world = World::of(seed, &[("mac", Platform::Linux), ("pc", Platform::Linux)]);
    let mut custody = Custody::default();
    let mac = world.device("mac");
    let pc = world.device("pc");
    mac.fs.user_mkdir("A");
    assert!(world.settle().is_some());
    mac.fs.user_write("A/new.txt", b"a file pc never had");
    custody.wrote(0, mac, "A/new.txt", b"a file pc never had");
    world.pass(mac);
    assert!(pc.fs.peek("A/new.txt").is_none(), "pc has not seen the file");
    custody.removing(1, pc, "A");
    pc.fs.user_remove("A");
    assert!(world.settle().is_some());
    let verdict = edits_lost_to_acts_that_never_saw_them(&world, &custody, seed);
    assert_eq!(verdict.never_had, 0, "the file went with the folder pc deleted without having it: {verdict:?}");
    assert!(verdict.lost.is_empty(), "{verdict:?}");
    assert_eq!(world.server.tree().get("A/new.txt").cloned().flatten(), Some(jd_sim::sha256_hex(b"a file pc never had")), "{:?}", world.server.tree());
}

/// The server never learned what anything in the vault is called.
///
/// An encrypted file's real name lives inside its metadata blob and its stored
/// title is an opaque placeholder forever. Folder names inside a vault are
/// plaintext by design -- only files are checked here. The names come off the
/// disks rather than a list the generator kept, so conflict copies and every
/// name a device invented for itself are covered too.
fn assert_the_server_was_never_told_a_real_name(world: &World, root: &str, seed: u64) {
    let mut secret: std::collections::BTreeSet<String> = Default::default();
    for d in &world.devices {
        for (path, hash) in jd_sim::scenario::disk_tree(d) {
            if hash.is_none() || !path.starts_with(root) {
                continue;
            }
            secret.insert(path.rsplit('/').next().unwrap_or_default().to_string());
        }
    }
    let told: Vec<String> = jd_sim::scenario::server_tree(&world.server)
        .into_iter()
        .filter(|(_, hash)| hash.is_some())
        .map(|(path, _)| path)
        .filter(|path| secret.contains(path.rsplit('/').next().unwrap_or_default()))
        .collect();
    assert!(
        told.is_empty(),
        "seed {seed}: the server was told the real name of {told:?}"
    );
}

/// Print one entry's agreement on every device, plus the disk paths that mention
/// it, whenever TRACE is set. WATCH is a server id.
fn trace(world: &World, tag: &str) {
    let Ok(watch) = std::env::var("WATCH") else {
        return;
    };
    let watched: Vec<i64> = watch
        .split(',')
        .map(|w| w.trim().parse().unwrap())
        .collect();
    let watch = watched[0];
    let needle = std::env::var("NEEDLE").unwrap_or_else(|_| "contested".into());
    println!("--- {tag}");
    if std::env::var("FOLDERS").is_ok() {
        for d in &world.devices {
            for e in d.store.every_entry().unwrap() {
                if watched.contains(&e.id.server_id)
                    && (e.id.server_id != watch
                        || e.id.entity_type == jd_core::model::EntityType::Folder)
                {
                    println!(
                        "  {} {:?} {}: remote={:?}/{:?} status={:?} deleted={}",
                        d.name,
                        e.id.entity_type,
                        e.id.server_id,
                        e.remote.parent,
                        e.remote.name,
                        e.status,
                        e.remote_deleted,
                    );
                }
            }
        }
    }
    for d in &world.devices {
        for e in d.store.every_entry().unwrap() {
            if e.id.server_id != watch {
                continue;
            }
            println!(
                "  {} entry {watch}: remote={:?}/{:?} synced={:?}/{:?} status={:?} deleted={} fp={:?}",
                d.name,
                e.remote.parent,
                e.remote.name,
                e.synced_placement.as_ref().map(|p| p.parent),
                e.synced_placement.as_ref().map(|p| p.name.clone()),
                e.status,
                e.remote_deleted,
                e.synced_fingerprint.map(|f| f.file_id),
            );
        }
        // Where the watched entity's agreed inode actually stands on this disk.
        if let Some(fp) = d
            .store
            .get_entry(jd_core::model::EntityId::file(watch))
            .ok()
            .flatten()
            .and_then(|e| e.synced_fingerprint)
        {
            let at: Vec<String> = d
                .fs
                .all_paths()
                .into_iter()
                .filter(|p| d.fs.file_id_of(p) == Some(fp.file_id))
                .collect();
            println!("  {} inode {} of {watch} stands at {at:?}", d.name, fp.file_id);
        }
        // The watched entity's queued ops, and every record whose name
        // carries the needle -- which is how a path on the disk is found to
        // belong to a record other than the one being watched.
        for op in d.store.queued_ops().unwrap() {
            if op.entity.server_id == watch {
                println!(
                    "  {} op {} {} attempts={} err={:?}",
                    d.name, op.kind, op.params, op.attempts, op.last_error
                );
            }
        }
        if std::env::var("ENTRIES").is_ok() {
            for e in d.store.every_entry().unwrap() {
                if e.id.server_id != watch && e.remote.name.contains(&needle) {
                    println!(
                        "  {} also {:?} {}: remote={:?}/{:?} synced={:?}/{:?} status={:?} deleted={}",
                        d.name,
                        e.id.entity_type,
                        e.id.server_id,
                        e.remote.parent,
                        e.remote.name,
                        e.synced_placement.as_ref().map(|p| p.parent),
                        e.synced_placement.as_ref().map(|p| p.name.clone()),
                        e.status,
                        e.remote_deleted,
                    );
                }
            }
        }
        let paths: Vec<String> = jd_sim::scenario::disk_tree(d)
            .into_iter()
            .filter(|(p, _)| p.contains(&needle))
            .map(|(p, h)| format!("{p} #{:?} {}", d.fs.file_id_of(&p), h.map(|h| h[..8].to_string()).unwrap_or_default()))
            .collect();
        println!("  {} disk: {:?}", d.name, paths);
    }
    let server: Vec<String> = jd_sim::scenario::server_tree(&world.server)
        .into_iter()
        .map(|(p, _)| p)
        .filter(|p| p.contains(&needle))
        .collect();
    println!("  server: {server:?}");
}

/// `root` is the folder the whole workload hangs off -- empty for the drive
/// root, or a vault folder, in which case every path the generator invents is
/// inside it and every byte that leaves a device has to be encrypted first.
fn drive(
    world: &World,
    seed: u64,
    steps: usize,
    chaos: bool,
    root: &str,
    vault: Vault,
    kills: bool,
    names: Names,
) -> Custody {
    let mut rng = SimRng::new(seed ^ 0x5EED_1234);
    if chaos {
        for d in &world.devices {
            d.net.set_faults(NetFaults::chaos());
        }
    }
    // The custody ledger. Every directory standing now was materialized by
    // the engine from a record it holds, so its handle is learned at once.
    let mut custody = Custody::default();
    for (di, d) in world.devices.iter().enumerate() {
        custody.adopt_standing(di, d);
        custody.learn(di, d, false);
    }

    // Names that stress the parts the engine finds hard.
    //
    // The ordinary table is FROZEN. `leaf` selects by `step % 5`, and every
    // pinned seed in this file is pinned to the worlds that modulus produces --
    // change the arm count and 93128, 96223, 99674 and the Phase 2 seeds all
    // quietly become different worlds while still passing. A new name class
    // goes in the hostile table below, reached only by arms that ask for it.
    // Takes the device that is about to create the file, because a name is
    // only hostile relative to a filesystem. Minting `CON.txt` ON the Windows
    // box would be testing a thing that cannot happen: real Windows refuses
    // it at the door, and `MemFs` -- which enforces no naming rules -- would
    // accept it and upload it raw, leaving the peer to sync down a name its own
    // record says it should be escaping. That is a harness artifact, not a
    // defect.
    //
    // So a hostile name is created only where it is legal, and reaches the
    // filesystem that objects the way it does in life: by syncing. That is the
    // direction the escaping code actually runs in.
    let leaf = move |i: usize, on: &jd_sim::engine::Device| -> String {
        match names {
            Names::Ordinary => match i % 5 {
                0 => format!("doc-{i}.txt"),
                1 => format!("caf\u{e9}-{i}.txt"),          // composed
                2 => format!("cafe\u{301}-{i}.txt"),        // decomposed, same word
                3 => format!("Report {i}.docx"),
                _ => format!("DOC-{i}.TXT"),                // case twin of arm 0
            },
            // Legal on Linux, unwritable on Windows. Minted the same way on
            // every device, so whichever one draws it creates a name its peer
            // has to escape -- which is the direction that matters, since the
            // escape happens on the way DOWN to the filesystem that objects.
            Names::WindowsHostile => {
                let p = jd_vfs::Vfs::personality(&on.fs);
                let candidate = match i % 8 {
                0 => format!("doc-{i}.txt"),
                1 => format!("caf\u{e9}-{i}.txt"),
                2 => format!("Report {i}.docx"),
                3 => format!("DOC-{i}.TXT"),
                // A reserved DOS device stem, still reserved whatever follows.
                4 => format!("CON.{i}.txt"),
                // A character Windows forbids outright.
                5 => format!("a:b-{i}.txt"),
                // Trailing dot: Windows strips it silently, which would read as
                // a rename on the very next scan if it were not escaped.
                6 => format!("notes-{i}."),
                    // Trailing space, the same trap wearing different bytes.
                    _ => format!("memo-{i} "),
                };
                // Legal here? Then create it. If not, this device would never
                // have been able to make it, so it makes an ordinary one and
                // some other device mints the hostile name instead.
                match jd_vfs::to_local_name(&candidate, &p) {
                    jd_vfs::LocalName::AsIs(_) => candidate,
                    _ => format!("doc-{i}.txt"),
                }
            }
            // The first five are the ordinary table unchanged, so a hostile arm
            // still exercises the folds and case twins; the extra arm is the
            // shape no sweep has ever been able to mint.
            Names::Hostile => match i % 6 {
                0 => format!("doc-{i}.txt"),
                1 => format!("caf\u{e9}-{i}.txt"),
                2 => format!("cafe\u{301}-{i}.txt"),
                3 => format!("Report {i}.docx"),
                4 => format!("DOC-{i}.TXT"),
                // A file already wearing a conflict copy's name. Real users
                // make these constantly -- they copy a conflict file, or
                // restore one out of a backup -- and it lands straight on the
                // conflict-name machinery, which has always been free to assume
                // it invented every name of this shape itself.
                _ => format!("doc-{i} (conflicted copy 2026-07-31 from mac).txt"),
            },
        }
    };

    let mut files: Vec<String> = Vec::new();
    let mut dirs: Vec<String> = vec![root.to_string()];
    // What was last written where, so a "copy" arm can produce a second file
    // with byte-identical content. Duplicate content is its own shape: pairing
    // hunts by hash, and two files that hash the same are exactly where that
    // goes wrong.
    let mut bodies: std::collections::HashMap<String, Vec<u8>> =
        std::collections::HashMap::new();

    for step in 0..steps {
        let di = rng.below(world.devices.len() as u64) as usize;
        let device = &world.devices[di];
        // In a mixed world the key holder reaches into the vault now and then,
        // and everyone else works around it. A device with no key never writes
        // there -- it cannot even see the folder, so a workload that made it
        // try would be testing the harness's mistake rather than the engine.
        // Half the key holder's steps, which is what it takes for the vault to
        // hold enough to be interesting: at a third it produced about one
        // encrypted file per run, and a workload that barely reaches the thing
        // it is testing is a green run that proves nothing.
        let into_the_vault = matches!(vault, Vault::OneKeyHolder | Vault::FolderRings)
            && device.vault().is_some()
            && rng.below(2) == 0;
        let join = |d: &str, n: &str| -> String {
            if d.is_empty() {
                n.to_string()
            } else {
                format!("{d}/{n}")
            }
        };

        // Sometimes the machine dies with work still on its list.
        //
        // A kill is not a network fault and does not behave like one: the disk
        // and the journal survive, and every op the device was part-way through
        // comes back recorded as in flight with nobody left who knows how far
        // it got. Whether repeating one is safe is a question only the server
        // can answer, and asking it is a different code path from anything a
        // dropped packet reaches.
        //
        // A roll of its own rather than a rider on the sync arm. Hung off that
        // arm it inherited the arm's one-in-twenty and fired on barely a third
        // of seeds -- the arm was green because most of its seeds never died at
        // all, which is exactly what the counter below is here to catch.
        //
        // Guarded on `kills` first, and that ordering is the point: the draw is
        // never made in an arm that does not kill, so every existing seed keeps
        // the run it always had.
        if kills && rng.below(8) == 0 {
            world.clock.advance_secs(20 * 60);
            if rng.below(2) == 0 {
                // Dead in the middle of the pass, at a call the server has
                // already acted on. The executor has recorded that one op as in
                // flight and nothing else; whether repeating it is safe is a
                // question only the server can answer.
                device.net.arm_death(rng.below(6));
                world.pass(device);
            } else {
                // Dead between passes, with a queue still on the list.
                world.pass(device);
                world.power_cycle(device);
            }
            custody.note_swaps(world);
            custody.learn(di, device, false);
            trace(world, &format!("step {step} kill on {}", device.name));
        }

        // A USB stick unplugged and plugged in again between passes. On a
        // fixed beat rather than a draw, so every seed keeps the run it has
        // without FATDISK.
        if fat_disk().is_some() && step % 12 == 11 {
            device.fs.remount();
            trace(world, &format!("step {step} remount on {}", device.name));
        }

        match rng.below(20) {
            // Create a file, sometimes deep.
            0..=2 => {
                let dir = if into_the_vault {
                    VAULT_ROOT.to_string()
                } else {
                    rng.pick(&dirs).cloned().unwrap_or_default()
                };
                let path = join(&dir, &leaf(step, device));
                let body = format!("body {step} {}", device.name).into_bytes();
                device.fs.user_write(&path, &body);
                custody.wrote(di, device, &path, &body);
                bodies.insert(path.clone(), body);
                files.push(path);
            }
            // Edit.
            3..=4 => {
                if let Some(p) = rng.pick(&files).cloned() {
                    if device.fs.exists(&p) {
                        let body = format!("edit {step} {}", device.name).into_bytes();
                        device.fs.user_write(&p, &body);
                        custody.wrote(di, device, &p, &body);
                        bodies.insert(p, body);
                    }
                }
            }
            // Safe-save: write a temporary beside it, then rename it over.
            5 => {
                if let Some(p) = rng.pick(&files).cloned() {
                    if device.fs.exists(&p) {
                        let tmp = format!("{p}.tmp{step}");
                        // Step and device, like every fresh body: a body that
                        // can be written twice gives an oracle two origins for
                        // one hash (Defect AI's record: `saved 12` twice).
                        let body = format!("saved {step} {}", device.name).into_bytes();
                        device.fs.user_write(&tmp, &body);
                        device.fs.user_rename(&tmp, &p);
                        // An edit of `p`, as far as intent goes: the temporary
                        // is the application's business, not the user's.
                        custody.wrote(di, device, &p, &body);
                    }
                }
            }
            // Rename a file, keeping it in place.
            6 => {
                if let Some(p) = rng.pick(&files).cloned() {
                    if device.fs.exists(&p) {
                        let dir = p.rsplit_once('/').map(|(d, _)| d).unwrap_or("");
                        let to = join(dir, &leaf(step + 1, device));
                        device.fs.user_rename(&p, &to);
                        custody.moved(di, device, &p, &to);
                        files.push(to);
                    }
                }
            }
            // Move a file into another folder.
            7 => {
                if let (Some(p), Some(dir)) = (rng.pick(&files).cloned(), rng.pick(&dirs).cloned()) {
                    // Never across the edge of the vault. The server refuses an
                    // in-place crossing and the client cannot yet make one for
                    // itself (docs/drive_sync.md), so generating one would test
                    // a feature nobody has written rather than this one.
                    if !same_side_of_the_vault(&p, &dir) {
                        continue;
                    }
                    if device.fs.exists(&p) {
                        let name = p.rsplit('/').next().unwrap_or("x").to_string();
                        let to = join(&dir, &name);
                        if to != p && !device.fs.exists(&to) {
                            device.fs.user_rename(&p, &to);
                            custody.moved(di, device, &p, &to);
                            files.push(to);
                        }
                    }
                }
            }
            // Delete a file.
            8 => {
                if let Some(p) = rng.pick(&files).cloned() {
                    if device.fs.exists(&p) {
                        custody.removing_file(di, device, &p);
                        device.fs.user_remove(&p);
                    }
                }
            }
            // Make a folder, sometimes nested inside an existing one.
            9..=10 => {
                let parent = if into_the_vault {
                    VAULT_ROOT.to_string()
                } else {
                    rng.pick(&dirs).cloned().unwrap_or_default()
                };
                let path = join(&parent, &format!("Sub {step}"));
                device.fs.user_mkdir(&path);
                dirs.push(path);
            }
            // Rename a folder — with whatever is inside it.
            11 => {
                let candidates: Vec<String> =
                    dirs.iter().filter(|d| is_movable(d, root)).cloned().collect();
                if let Some(d) = rng.pick(&candidates).cloned() {
                    if device.fs.exists(&d) {
                        let parent = d.rsplit_once('/').map(|(p, _)| p).unwrap_or("");
                        let to = join(parent, &format!("Sub {step} renamed"));
                        device.fs.user_rename(&d, &to);
                        dirs.push(to);
                    }
                }
            }
            // Exchange two names, or rotate three, over a small fixed set that
            // BOTH devices work on. Copied from the rig's name-swapper persona,
            // which the generator had no equivalent of at all.
            //
            // The shared set is the point, not the swap. A→B and B→A cannot both
            // be applied in either order without a temporary name, and two
            // devices doing that to the same three names at once is what
            // actually produces the interesting states — conflict copies landing
            // on top of a cycle that is still half-applied. Swapping two of a
            // device's own random files, which is what this did first, almost
            // never has the other device touching the same pair, and fifteen
            // hundred seeds of it found nothing.
            // Trade or rotate the RING folders' names. Same trap as the file
            // slots below, one level up: A to B and B to A cannot both be
            // applied without a temporary name, and the folders carry their
            // contents -- and one of them carries a vault.
            13 if vault == Vault::FolderRings => {
                let here: Vec<String> = RING_NAMES
                    .iter()
                    .map(|n| n.to_string())
                    .filter(|n| device.fs.exists(n))
                    .collect();
                if here.len() == RING_NAMES.len() {
                    let via = format!(".ring-swap-{step}.tmp");
                    if rng.below(3) == 0 {
                        record_folder_swap(world, device, &here[0], &here[1]);
                        record_folder_swap(world, device, &here[1], &here[2]);
                        record_folder_swap(world, device, &here[2], &here[0]);
                        device.fs.user_rename(&here[0], &via);
                        device.fs.user_rename(&here[1], &here[0]);
                        device.fs.user_rename(&here[2], &here[1]);
                        device.fs.user_rename(&via, &here[2]);
                    } else {
                        let i = rng.below(3) as usize;
                        let j = (i + 1 + rng.below(2) as usize) % 3;
                        record_folder_swap(world, device, &here[i], &here[j]);
                        device.fs.user_rename(&here[i], &via);
                        device.fs.user_rename(&here[j], &here[i]);
                        device.fs.user_rename(&via, &here[j]);
                    }
                }
            }
            13 => {
                let base = join(root, "Shared");
                let slots = [
                    join(&base, "slot-1.dat"),
                    join(&base, "slot-2.dat"),
                    join(&base, "slot-3.dat"),
                ];
                if !device.fs.exists(&slots[0]) {
                    device.fs.user_mkdir(&base);
                    for (n, s) in slots.iter().enumerate() {
                        let body = format!("slot {n} from {} at {step}", device.name).into_bytes();
                        device.fs.user_write(s, &body);
                        custody.wrote(di, device, s, &body);
                        files.push(s.clone());
                    }
                } else if rng.below(3) == 0 {
                    // Three-way rotation: a→tmp, b→a, c→b, tmp→c. The same trap
                    // with a longer cycle, which is where an implementation that
                    // special-cased pairs falls over.
                    let body = |s: &str| device.fs.peek(s).unwrap_or_default();
                    let (a, b, c) = (body(&slots[0]), body(&slots[1]), body(&slots[2]));
                    world.record_swap_pair(&a, &b, "rotation", false, Some(&device.name));
                    world.record_swap_pair(&b, &c, "rotation", false, Some(&device.name));
                    world.record_swap_pair(&c, &a, "rotation", false, Some(&device.name));
                    let via = join(&base, &format!(".rotate-{step}.tmp"));
                    device.fs.user_rename(&slots[0], &via);
                    device.fs.user_rename(&slots[1], &slots[0]);
                    device.fs.user_rename(&slots[2], &slots[1]);
                    device.fs.user_rename(&via, &slots[2]);
                    custody.rotated(di, device, &[(&slots[0], &slots[2]), (&slots[1], &slots[0]), (&slots[2], &slots[1])]);
                } else {
                    let i = rng.below(3) as usize;
                    let j = (i + 1 + rng.below(2) as usize) % 3;
                    let body = |s: &str| device.fs.peek(s).unwrap_or_default();
                    world.record_swap_pair(&body(&slots[i]), &body(&slots[j]), "slots", false, Some(&device.name));
                    let via = join(&base, &format!(".swap-{step}.tmp"));
                    device.fs.user_rename(&slots[i], &via);
                    device.fs.user_rename(&slots[j], &slots[i]);
                    device.fs.user_rename(&via, &slots[j]);
                    custody.rotated(di, device, &[(&slots[i], &slots[j]), (&slots[j], &slots[i])]);
                }
            }
            // Both devices reach for the same name at once.
            12 => {
                let dir = rng.pick(&dirs).cloned().unwrap_or_default();
                let path = join(&dir, "contested.txt");
                for (dj, d) in world.devices.iter().enumerate() {
                    let body = format!("{} at {step}", d.name).into_bytes();
                    d.fs.user_write(&path, &body);
                    custody.wrote(dj, d, &path, &body);
                }
                files.push(path);
            }
            // Move a whole folder into another folder, with everything in it.
            //
            // The generator only ever RENAMED a folder in place, and a subtree
            // arriving somewhere else is a different shape: every path below it
            // changes at once, on one side only, while work may still be
            // landing inside it. The rig produces this constantly -- its worst
            // cycle had one device holding a moved folder's contents while the
            // other held the same names where the folder used to be.
            14 => {
                let movable: Vec<String> =
                    dirs.iter().filter(|d| is_movable(d, root)).cloned().collect();
                if let (Some(d), Some(into)) =
                    (rng.pick(&movable).cloned(), rng.pick(&dirs).cloned())
                {
                    if !same_side_of_the_vault(&d, &into) {
                        continue;
                    }
                    let name = d.rsplit('/').next().unwrap_or("x").to_string();
                    let to = join(&into, &name);
                    // Not into itself and not into its own descendant, which no
                    // filesystem allows and which would only test the mock.
                    let inside = into == d || into.starts_with(&format!("{d}/"));
                    if !inside && to != d && device.fs.exists(&d) && !device.fs.exists(&to) {
                        device.fs.user_rename(&d, &to);
                        dirs.push(to);
                    }
                }
            }
            // Delete a folder with whatever is inside it.
            15 => {
                let removable: Vec<String> =
                    dirs.iter().filter(|d| is_movable(d, root)).cloned().collect();
                if let Some(d) = rng.pick(&removable).cloned() {
                    if device.fs.exists(&d) {
                        custody.removing(di, device, &d);
                        device.fs.user_remove(&d);
                    }
                }
            }
            // Duplicate a file: same bytes, different name. What a person does
            // before editing something they might want back.
            16 => {
                if let Some(p) = rng.pick(&files).cloned() {
                    if let Some(body) = bodies.get(&p).cloned() {
                        if device.fs.exists(&p) {
                            let dir = rng.pick(&dirs).cloned().unwrap_or_default();
                            let name = p.rsplit('/').next().unwrap_or("x");
                            let to = join(&dir, &format!("Copy of {name}"));
                            if !device.fs.exists(&to) {
                                device.fs.user_write(&to, &body);
                                custody.wrote(di, device, &to, &body);
                                bodies.insert(to.clone(), body);
                                files.push(to);
                            }
                        }
                    }
                }
            }
            // Rename a folder twice running, then write through the name it
            // started with. An application that kept a path rather than a
            // handle -- an editor with a document open, a build tool with a
            // configured output directory -- notices neither rename, and saving
            // rebuilds every directory on the way. So the original name is
            // standing again, as an unrelated new folder, moments after the
            // engine agreed the folder had moved off it.
            //
            // Straight from the rig, which produced this on its own and then
            // held the resulting disagreement for the rest of the campaign: the
            // device with the subtree under the new name, the server still
            // calling it by the old one, and both sides reporting themselves
            // settled. The generator could reach the shape only by accident --
            // it renames a random folder once -- so it was worth naming.
            17 => {
                let candidates: Vec<String> =
                    dirs.iter().filter(|d| is_movable(d, root)).cloned().collect();
                if let Some(original) = rng.pick(&candidates).cloned() {
                    if device.fs.exists(&original) {
                        let parent = original.rsplit_once('/').map(|(p, _)| p).unwrap_or("");
                        let name = original.rsplit('/').next().unwrap_or("x").to_string();
                        let once = join(parent, &format!("{name} ({step})"));
                        let twice = join(parent, &format!("{name} ({step}) ({step}b)"));
                        device.fs.user_rename(&original, &once);
                        device.fs.user_rename(&once, &twice);
                        dirs.push(once);
                        dirs.push(twice);
                        // The stale save. Deliberately not guarded on the path
                        // being absent -- the whole point is that the writer
                        // does not look.
                        let stale = join(&original, &format!("stale-{step}.txt"));
                        let body = format!("written through a path that moved {step}").into_bytes();
                        device.fs.user_write(&stale, &body);
                        custody.wrote(di, device, &stale, &body);
                        bodies.insert(stale.clone(), body);
                        files.push(stale);
                        dirs.push(original);
                    }
                }
            }
            // One folder BOTH devices put things in, which either of them may
            // delete out from under the other.
            //
            // Arm 15 deletes a folder too, but it picks from this device's own
            // list, so the other device is usually nowhere near it. A shared
            // name is what makes the delete land while somebody else's write is
            // in flight — and that is the shape the rig produced twice, three
            // days apart: a file created inside a folder the server had trashed
            // a hundred milliseconds earlier, live and reachable by nothing.
            // It is also the only workload that makes a device meet a
            // `parent_trashed` refusal at all, which is the answer a device
            // once blamed on the wrong folder entirely.
            18 => {
                let shared = join(root, "Contested Folder");
                if !device.fs.exists(&shared) {
                    device.fs.user_mkdir(&shared);
                    dirs.push(shared.clone());
                }
                if rng.below(4) == 0 {
                    custody.removing(di, device, &shared);
                    device.fs.user_remove(&shared);
                } else {
                    let path = join(&shared, &format!("in-{step}-{}.txt", device.name));
                    let body = format!("into a folder that may be going {step}").into_bytes();
                    device.fs.user_write(&path, &body);
                    custody.wrote(di, device, &path, &body);
                    bodies.insert(path.clone(), body);
                    files.push(path);
                }
            }
            // Let it sync.
            _ => {
                world.clock.advance_secs(20 * 60);
                let out = world.pass(device);
                custody.note_swaps(world);
                custody.learn(di, device, false);
                if std::env::var("OPS").is_ok() {
                    println!(
                        "  STEP {step} {} plan={:?} exec={:?}",
                        device.name, out.round.plan, out.exec
                    );
                }
                trace(world, &format!("step {step} pass on {}", device.name));
            }
        }
    }
    custody
}

/// Everything a seed leaves behind that a second run of it must leave again:
/// every pass's plan and report in order, then each disk, then the server as
/// the key holder reads it.
///
/// The server is read through the owner's view and not raw, on purpose. A
/// sealed file's stored name is `enc-<content id>` and its hash is of
/// ciphertext, and both are drawn from the OS's randomness on every upload
/// (`jd_crypto::drive::new_content_id`, `FileKey::generate`). Two runs of one
/// seed differ there by construction, and reading that as "the seed ran a
/// different sequence" is exactly the mistake B10 was -- an `enc=true` upload
/// probe printed its content id and it was read as a hash of the bytes.
fn seed_trace(world: &World) -> Vec<String> {
    let mut lines = world.journal();
    for d in &world.devices {
        for (path, hash) in jd_sim::scenario::disk_tree(d) {
            lines.push(format!("disk {} {path:?} {hash:?}", d.name));
        }
    }
    for (path, hash) in jd_sim::scenario::owner_view_of_the_server(world) {
        lines.push(format!("server {path:?} {hash:?}"));
    }
    lines
}

/// One seed, one trace.
///
/// Every measurement in the reset (`specs/drive_sync_reset.md`, WP1f) assumes
/// a seed gives one answer: remove a belt, re-run the same seeds, a moved
/// number was not inert. That holds only if nothing in the engine decides
/// differently from one process to the next, and the obvious way it would is a
/// `HashMap` iterated at a decision site -- the default hasher is seeded per
/// thread, so two threads are two hash orders. So each seed runs on two
/// threads, the test first shows the two threads' hash orders differ, and then
/// the traces must match line for line; the first line that does not is
/// named, which is where the sorted iteration would go.
///
/// One seed per ring arm shape: two-device clean, two-device chaos, and the
/// kill arm across platforms. Not the oracles -- a seed that leaks is still
/// required to leak the same way twice, and that is the property here.
///
/// The plan lines carry provisional server ids, allocated in decision order,
/// and they stay in the comparison: a red on ids alone means a device planned
/// in a different order, which is exactly a divergent op to sort at its site
/// and never a reason to loosen the field.
#[test]
fn one_seed_leaves_one_trace() {
    let shapes: [(&str, u64, usize, Vec<(&str, Platform)>, bool, bool); 3] = [
        ("clean2", 74023, 40, vec![("laptop", Platform::Linux), ("desktop", Platform::Linux)], false, false),
        ("hostile2", 74423, 30, vec![("laptop", Platform::Linux), ("desktop", Platform::Linux)], true, false),
        ("kill2", 75104, 30, vec![("mac", Platform::MacOs), ("pc", Platform::Windows)], true, true),
    ];
    for (arm, seed, steps, devices, chaos, kills) in shapes {
        let run = || {
            let devices = devices.clone();
            std::thread::spawn(move || {
                // What this thread's hash order looks like, so the test can
                // show the two threads really did iterate differently. That
                // the default hasher is seeded per thread is a detail of the
                // standard library; if it ever stopped being one, this test
                // would compare one order with itself and stay green for ever.
                let order: Vec<u32> = (0..64u32)
                    .collect::<std::collections::HashSet<u32>>()
                    .into_iter()
                    .collect();
                let root = sweep_root(Vault::FolderRings);
                let world = sweep_world(seed, &devices, steps, chaos, Vault::FolderRings);
                drive(&world, seed, steps, chaos, root, Vault::FolderRings, kills, Names::Ordinary);
                // Settling is part of the trace; whether it settled is not the
                // question here.
                let _ = world.settle();
                (order, seed_trace(&world))
            })
        };
        let (a, b) = (run(), run());
        let ((order_a, a), (order_b, b)) = (a.join().unwrap(), b.join().unwrap());
        assert_ne!(
            order_a, order_b,
            "{arm}: both threads iterate a HashMap in one order, so this test cannot see what it is for"
        );
        let first = a.iter().zip(b.iter()).position(|(x, y)| x != y);
        assert!(
            first.is_none() && a.len() == b.len(),
            "{arm} seed {seed}: two runs left two traces; first difference at line {}:\n  {}\n  {}",
            first.unwrap_or(a.len().min(b.len())),
            first.map(|i| a[i].as_str()).unwrap_or("(end)"),
            first.map(|i| b[i].as_str()).unwrap_or("(end)"),
        );
    }
}

/// A seed in a shared vault leaves one trace too, with the sealed noise taken
/// out: every run names and seals with fresh random bytes.
///
/// This seed lets two folders claim one directory. Taken in hash order they
/// ended it two ways, about one run in two, so one pair of runs could miss it:
/// four threads, four hash orders.
#[test]
fn a_seed_in_a_shared_vault_leaves_one_trace() {
    fn without_sealed_noise(line: &str) -> String {
        let is_hex = |s: &str, n: usize| s.len() >= n && s.as_bytes()[..n].iter().all(u8::is_ascii_hexdigit);
        let mut out = String::with_capacity(line.len());
        let mut rest = line;
        while !rest.is_empty() {
            if let Some(after) = rest.strip_prefix("enc-") {
                if is_hex(after, 32) {
                    out.push_str("enc-X");
                    rest = &after[32..];
                    continue;
                }
            }
            if is_hex(rest, 64) {
                out.push('H');
                rest = &rest[64..];
                continue;
            }
            let c = rest.chars().next().unwrap();
            out.push(c);
            rest = &rest[c.len_utf8()..];
        }
        out
    }
    let seed = 71666;
    let names = ["a", "b", "c"];
    let runs: Vec<_> = (0..4)
        .map(|_| {
            std::thread::spawn(move || {
                let devices: Vec<(&str, Platform)> = names.iter().map(|n| (*n, Platform::Linux)).collect();
                let root = sweep_root(Vault::Shared);
                let world = sweep_world(seed, &devices, 90, true, Vault::Shared);
                drive(&world, seed, 90, true, root, Vault::Shared, false, Names::Ordinary);
                let _ = world.settle();
                seed_trace(&world).iter().map(|l| without_sealed_noise(l)).collect::<Vec<_>>()
            })
        })
        .collect();
    let traces: Vec<Vec<String>> = runs.into_iter().map(|r| r.join().unwrap()).collect();
    for other in &traces[1..] {
        let first = traces[0].iter().zip(other.iter()).position(|(x, y)| x != y);
        assert!(
            first.is_none() && traces[0].len() == other.len(),
            "seed {seed}: two runs left two traces; first difference at line {}",
            first.unwrap_or(traces[0].len().min(other.len())),
        );
    }
}

/// Are these two paths on the same side of the vault's edge?
///
/// Encryption is a property of where a thing lives, and the server cannot
/// change it -- it holds no key, so it cannot convert bytes. A move across that
/// edge is therefore refused, and the crossing is done by re-uploading at the
/// destination and trashing the source, which the client does not do yet. Until
/// it does, a workload that generates one is testing the absence of a feature.
fn same_side_of_the_vault(a: &str, b: &str) -> bool {
    let inside = |p: &str| p == VAULT_ROOT || p.starts_with(&format!("{VAULT_ROOT}/"));
    inside(a) == inside(b)
}

/// A folder the workload may move or delete. The root it all hangs off is not
/// one: deleting it takes the whole world with it, and for a vault sweep it
/// would leave the rest of the run with no vault to test. Nor is the vault
/// root itself: the user never renames it, and two things rest on that --
/// `same_side_of_the_vault` is a name test on it, and the sealed oracle reads
/// a write under its NAME as sealed by the user's intent, so a plain directory
/// standing there can only be the engine's doing. Today `Private` never
/// enters `dirs` at all (the workload reaches into the vault through
/// `into_the_vault` and pushes only `Private/Sub N`), so refusing it here
/// changes no candidate list and no draw; it makes the rule hold if that ever
/// changes.
fn is_movable(dir: &str, root: &str) -> bool {
    !dir.is_empty() && dir != root && dir != VAULT_ROOT
}

fn sweep(
    label: &str,
    seeds: std::ops::Range<u64>,
    steps: usize,
    devices: &[&str],
    chaos: bool,
) -> Vec<(String, u64)> {
    let mixed: Vec<(&str, Platform)> = devices.iter().map(|n| (*n, Platform::Linux)).collect();
    sweep_on(label, seeds, steps, &mixed, chaos)
}

/// Run every seed in the range and report which ones failed.
///
/// Returns them rather than only printing them. Printing alone made the test
/// itself always pass — a whole estate could be failing and `cargo test` would
/// say `ok`, with the real answer discarded unless somebody remembered
/// `--nocapture`. Each sweep test collects these and asserts the list is empty,
/// so the verdict is the verdict.
#[must_use]
fn sweep_on(
    label: &str,
    seeds: std::ops::Range<u64>,
    steps: usize,
    devices: &[(&str, Platform)],
    chaos: bool,
) -> Vec<(String, u64)> {
    sweep_core(label, seeds, steps, devices, chaos, Vault::None, false, Names::Ordinary)
}

/// The same sweep with three folders beside the vault whose names the workload
/// trades, one of them encrypted. See `Vault::FolderRings`.
#[must_use]
fn sweep_rings(
    label: &str,
    seeds: std::ops::Range<u64>,
    steps: usize,
    devices: &[&str],
    chaos: bool,
) -> Vec<(String, u64)> {
    let named: Vec<(&str, Platform)> = devices.iter().map(|n| (*n, Platform::Linux)).collect();
    sweep_core(label, seeds, steps, &named, chaos, Vault::FolderRings, false, Names::Ordinary)
}

/// The same, on computers that disagree about what a name is, and with kills.
/// Both matter: the happy path of a name trade was green while a single refused
/// rename leaked the vault, so an arm that never faults would not find B4 and
/// never found AD.
#[must_use]
fn sweep_rings_hostile(
    label: &str,
    seeds: std::ops::Range<u64>,
    steps: usize,
    devices: &[(&str, Platform)],
    kills: bool,
) -> Vec<(String, u64)> {
    sweep_core(label, seeds, steps, devices, true, Vault::FolderRings, kills, Names::Ordinary)
}

/// The same sweep with the whole workload inside a vault every device can open.
#[must_use]
fn sweep_vault(
    label: &str,
    seeds: std::ops::Range<u64>,
    steps: usize,
    devices: &[&str],
    chaos: bool,
) -> Vec<(String, u64)> {
    let named: Vec<(&str, Platform)> = devices.iter().map(|n| (*n, Platform::Linux)).collect();
    sweep_core(label, seeds, steps, &named, chaos, Vault::Shared, false, Names::Ordinary)
}

/// A vault only the first device can open, with the rest working around it.
#[must_use]
fn sweep_vault_one_key(
    label: &str,
    seeds: std::ops::Range<u64>,
    steps: usize,
    devices: &[&str],
    chaos: bool,
) -> Vec<(String, u64)> {
    let named: Vec<(&str, Platform)> = devices.iter().map(|n| (*n, Platform::Linux)).collect();
    sweep_core(label, seeds, steps, &named, chaos, Vault::OneKeyHolder, false, Names::Ordinary)
}

/// A vault workload on computers that disagree about what a name is.
#[must_use]
fn sweep_vault_on(
    label: &str,
    seeds: std::ops::Range<u64>,
    steps: usize,
    devices: &[(&str, Platform)],
    chaos: bool,
) -> Vec<(String, u64)> {
    sweep_core(label, seeds, steps, devices, chaos, Vault::Shared, false, Names::Ordinary)
}

/// The same sweep on machines that die with work still on their lists.
///
/// Its own dimension rather than part of `chaos`, for two reasons. A kill
/// reaches recovery, which no network fault does -- an op comes back recorded
/// as in flight with nobody left who knows how far it got, and only the server
/// can say whether repeating it is safe. And folding it into the existing arms
/// would change what every seed in them means, so a suite that is a regression
/// suite by construction would stop being one.
#[must_use]
fn sweep_killing(
    label: &str,
    seeds: std::ops::Range<u64>,
    steps: usize,
    devices: &[&str],
    chaos: bool,
    vault: Vault,
) -> Vec<(String, u64)> {
    let named: Vec<(&str, Platform)> = devices.iter().map(|n| (*n, Platform::Linux)).collect();
    sweep_core(label, seeds, steps, &named, chaos, vault, true, Names::Ordinary)
}

/// The same, on computers that disagree about what a name is.
///
/// A kill is answered by re-running the op, and what an op does with a name is
/// decided by the disk it lands on: one machine folds case, another decomposes
/// the accent, and neither agrees with what the plan was written against. Every
/// killing arm above runs on one kind of disk, where a re-run always lands the
/// same way it would have the first time.
#[must_use]
fn sweep_killing_on(
    label: &str,
    seeds: std::ops::Range<u64>,
    steps: usize,
    devices: &[(&str, Platform)],
    chaos: bool,
    vault: Vault,
) -> Vec<(String, u64)> {
    sweep_core(label, seeds, steps, devices, chaos, vault, true, Names::Ordinary)
}

/// How far to move every arm's seeds, from SEED_SHIFT.
///
/// The estate is a fixed set of seeds, so re-running it after a fix proves the
/// fix and nothing else: the same worlds come back in the same order. A shift
/// moves every arm onto ground the engine has never run before while leaving
/// the arms themselves alone -- same devices, steps, platforms and faults -- so
/// a clean shifted estate is new evidence rather than a repeat of the old one.
///
/// The shift is applied before anything is printed, so a seed named in a
/// failure is the seed to reproduce with and needs no arithmetic.
fn seed_shift() -> u64 {
    std::env::var("SEED_SHIFT")
        .ok()
        .and_then(|v| v.parse().ok())
        .unwrap_or(0)
}

#[must_use]
fn sweep_core(
    label: &str,
    seeds: std::ops::Range<u64>,
    steps: usize,
    devices: &[(&str, Platform)],
    chaos: bool,
    vault: Vault,
    kills: bool,
    names: Names,
) -> Vec<(String, u64)> {
    let shift = seed_shift();
    let seeds = (seeds.start + shift)..(seeds.end + shift);
    let total = (seeds.end - seeds.start) as usize;
    let mut failures = Vec::new();
    let mut kills_made = 0usize;
    for seed in seeds {
        let owned: Vec<(String, Platform)> =
            devices.iter().map(|(n, p)| (n.to_string(), *p)).collect();
        let r = std::panic::catch_unwind(|| {
            let refs: Vec<(&str, Platform)> =
                owned.iter().map(|(n, p)| (n.as_str(), *p)).collect();
            workload_core(seed, steps, &refs, chaos, vault, kills, names)
        });
        match r {
            Ok(made) => kills_made += made,
            Err(_) => failures.push(seed),
        }
    }
    // An arm that kills has to be able to say it killed. Asserted here rather
    // than per seed: whether any one seed draws a kill is the seed's business,
    // and demanding it of every one turned a fifty-to-one draw into a failed
    // seed and buried the real findings among them.
    assert!(
        !kills || kills_made > 0,
        "SWEEP {label}: the killing arm never killed anything"
    );
    let killed = if kills {
        format!(" ({kills_made} kills)")
    } else {
        String::new()
    };
    let shifted = if shift == 0 { String::new() } else { format!(" [shift {shift}]") };
    println!(
        "SWEEP {label}{shifted}: {} of {total} failed: {:?}{killed}",
        failures.len(),
        failures
    );
    failures.into_iter().map(|s| (label.to_string(), s)).collect()
}

/// The reporting guard itself, because getting this wrong is silent.
///
/// A sweep collects failures instead of panicking on the first one, so that a
/// run reports every bad seed rather than the earliest. For its whole life that
/// meant the sweep only PRINTED its verdict: `cargo test` said `ok` with seeds
/// failing, and the real answer was thrown away unless somebody remembered
/// `--nocapture`. A fifty-minute run was spent learning that.
#[test]
fn a_sweep_with_a_failing_seed_fails_the_test() {
    assert!(std::panic::catch_unwind(|| no_seed_failed(vec![vec![], vec![]])).is_ok());
    let boom = std::panic::catch_unwind(|| {
        no_seed_failed(vec![vec![("longhostile-3dev".to_string(), 61140)]])
    });
    assert!(boom.is_err(), "a failing seed has to fail the test");
}

/// Fail the test if any seed in any arm failed, naming them all.
fn no_seed_failed(arms: Vec<Vec<(String, u64)>>) {
    let failed: Vec<(String, u64)> = arms.into_iter().flatten().collect();
    assert!(
        failed.is_empty(),
        "{} seed(s) failed: {}",
        failed.len(),
        failed
            .iter()
            .map(|(l, s)| format!("{l}/{s}"))
            .collect::<Vec<_>>()
            .join(" ")
    );
}

#[test]
#[ignore] // 3000+ seeds; run it by name, not as part of the workspace suite
fn scratch_rich_sweep() {
    let mut arms: Vec<Vec<(String, u64)>> = Vec::new();
    std::panic::set_hook(Box::new(|_| {}));
    arms.push(sweep("orig-clean-2dev", 1000..1200, 40, &["laptop", "desktop"], false));
    arms.push(sweep("orig-hostile-2dev", 1200..1400, 30, &["laptop", "desktop"], true));
    arms.push(sweep("orig-clean-3dev", 1400..1520, 40, &["a", "b", "c"], false));
    arms.push(sweep("wide-clean-2dev", 20000..20600, 40, &["laptop", "desktop"], false));
    arms.push(sweep("wide-hostile-2dev", 21000..21600, 30, &["laptop", "desktop"], true));
    arms.push(sweep("wide-clean-3dev", 22000..22400, 40, &["a", "b", "c"], false));
    arms.push(sweep("wide-hostile-3dev", 23000..23400, 30, &["a", "b", "c"], true));
    arms.push(sweep("wide-long-3dev", 24000..24200, 90, &["a", "b", "c"], false));
    arms.push(sweep("fresh-long-2dev", 9000..9150, 80, &["laptop", "desktop"], false));
    let _ = std::panic::take_hook();
    no_seed_failed(arms);
}

/// A world for the diagnostic tools, honouring PLATFORMS when it is set so a
/// mixed-platform failure can be reproduced by the same commands as any other.
/// The devices a diagnostic run should build, from PLATFORMS and NAMES.
///
/// The names matter as much as the platforms: a device's name goes into the
/// conflict-copy names it writes, so reproducing a sweep failure under
/// different names reproduces a different run.
fn platform_spec(names: &[&str]) -> Vec<(String, Platform)> {
    let spec = std::env::var("PLATFORMS").unwrap_or_default();
    let chosen = std::env::var("NAMES").unwrap_or_default();
    let owned: Vec<String> = if chosen.is_empty() {
        names.iter().map(|n| n.to_string()).collect()
    } else {
        chosen.split(',').map(|n| n.trim().to_string()).collect()
    };
    let mut platforms = spec.split(',');
    owned
        .into_iter()
        .map(|n| {
            let p = match platforms.next().unwrap_or("").trim() {
                "mac" => Platform::MacOs,
                "windows" => Platform::Windows,
                "hfs" => Platform::Decomposing,
                _ => Platform::Linux,
            };
            (n, p)
        })
        .collect()
}

/// The same workload where the computers disagree about what a name is.
#[test]
#[ignore]
fn scratch_platform_sweep() {
    let mut arms: Vec<Vec<(String, u64)>> = Vec::new();
    std::panic::set_hook(Box::new(|_| {}));
    arms.push(sweep_on(
        "plat-mac-pc",
        40000..40800,
        40,
        &[("mac", Platform::MacOs), ("pc", Platform::Windows)],
        false,
    ));
    arms.push(sweep_on(
        "plat-linux-mac",
        40800..41600,
        40,
        &[("linux", Platform::Linux), ("mac", Platform::MacOs)],
        false,
    ));
    arms.push(sweep_on(
        "plat-mac-hfs",
        41600..42400,
        40,
        &[("mac", Platform::MacOs), ("disk", Platform::Decomposing)],
        false,
    ));
    arms.push(sweep_on(
        "plat-three-hostile",
        42400..43200,
        30,
        &[
            ("linux", Platform::Linux),
            ("mac", Platform::MacOs),
            ("pc", Platform::Windows),
        ],
        true,
    ));
    arms.push(sweep_on(
        "plat-four-long",
        43200..43600,
        80,
        &[
            ("linux", Platform::Linux),
            ("mac", Platform::MacOs),
            ("pc", Platform::Windows),
            ("disk", Platform::Decomposing),
        ],
        false,
    ));
    let _ = std::panic::take_hook();
    no_seed_failed(arms);
}

/// Another block nothing has run, Linux and mixed-platform together. New seeds
/// are the only thing that finds anything once a range has been fixed green.
#[test]
#[ignore]
fn scratch_dawn_sweep() {
    let mut arms: Vec<Vec<(String, u64)>> = Vec::new();
    std::panic::set_hook(Box::new(|_| {}));
    arms.push(sweep("dawn-clean-2dev", 50000..51200, 40, &["laptop", "desktop"], false));
    arms.push(sweep("dawn-hostile-2dev", 51200..52400, 30, &["laptop", "desktop"], true));
    arms.push(sweep("dawn-clean-3dev", 52400..53200, 40, &["a", "b", "c"], false));
    arms.push(sweep("dawn-hostile-3dev", 53200..54000, 30, &["a", "b", "c"], true));
    arms.push(sweep("dawn-long-3dev", 54000..54400, 90, &["a", "b", "c"], false));
    arms.push(sweep_on(
        "dawn-mac-pc",
        55000..55800,
        40,
        &[("mac", Platform::MacOs), ("pc", Platform::Windows)],
        false,
    ));
    arms.push(sweep_on(
        "dawn-mac-hfs",
        55800..56600,
        40,
        &[("mac", Platform::MacOs), ("disk", Platform::Decomposing)],
        false,
    ));
    arms.push(sweep_on(
        "dawn-four-hostile",
        56600..57000,
        40,
        &[
            ("linux", Platform::Linux),
            ("mac", Platform::MacOs),
            ("pc", Platform::Windows),
            ("disk", Platform::Decomposing),
        ],
        true,
    ));
    let _ = std::panic::take_hook();
    no_seed_failed(arms);
}

/// Seeds nothing has ever run. The sweep above is a regression suite now — it
/// is green by construction, because every seed in it was fixed. New defects
/// only come from new seeds.
#[test]
#[ignore]
fn scratch_night_sweep() {
    let mut arms: Vec<Vec<(String, u64)>> = Vec::new();
    std::panic::set_hook(Box::new(|_| {}));
    arms.push(sweep("night-clean-2dev", 30000..31200, 40, &["laptop", "desktop"], false));
    arms.push(sweep("night-hostile-2dev", 31200..32400, 30, &["laptop", "desktop"], true));
    arms.push(sweep("night-clean-3dev", 32400..33200, 40, &["a", "b", "c"], false));
    arms.push(sweep("night-hostile-3dev", 33200..34000, 30, &["a", "b", "c"], true));
    arms.push(sweep("night-long-3dev", 34000..34400, 90, &["a", "b", "c"], false));
    arms.push(sweep("night-long-2dev", 35000..35400, 80, &["laptop", "desktop"], false));
    let _ = std::panic::take_hook();
    no_seed_failed(arms);
}

/// Long AND hostile, which nothing else here is.
///
/// Every `*-long-*` sweep above runs clean, and every `*-hostile-*` one stops at
/// thirty steps. So a campaign has never had to survive network chaos for its
/// whole length — which is exactly what the rig does, for an hour and three
/// quarters, with faults throughout, and where most of what it finds comes
/// from. A short hostile run reaches a handful of retries; a long one reaches
/// the state a device gets into after retrying through a hundred of them while
/// the tree underneath it keeps moving.
///
/// Slower per seed than anything else here — budget for it accordingly.
#[test]
#[ignore]
fn scratch_long_hostile_sweep() {
    let mut arms: Vec<Vec<(String, u64)>> = Vec::new();
    std::panic::set_hook(Box::new(|_| {}));
    arms.push(sweep("longhostile-2dev", 60000..60400, 80, &["laptop", "desktop"], true));
    arms.push(sweep("longhostile-3dev", 61000..61300, 90, &["a", "b", "c"], true));
    arms.push(sweep_on(
        "longhostile-mixed",
        62000..62200,
        80,
        &[
            ("mac", Platform::MacOs),
            ("pc", Platform::Windows),
            ("disk", Platform::Decomposing),
        ],
        true,
    ));
    let _ = std::panic::take_hook();
    no_seed_failed(arms);
}

/// Seeds nothing has ever run, on the combinations that have historically paid.
///
/// Every named sweep above is a regression suite now: its range has been swept
/// and everything it found has been fixed, so it is green by construction and
/// can only tell you that something has broken since. Finding something NEW
/// needs seeds nothing has touched, and this range (90000+) is that.
///
/// The arms are chosen from where the estate's findings actually came from
/// rather than for symmetry: long AND hostile, which is the shape the soak rig
/// runs and the shape a short arm never reaches; vaults, where the two sides
/// speak different hash languages; one key among several devices; and kills,
/// because re-running an op is where every other dimension meets.
#[test]
#[ignore]
fn scratch_fresh_hunt_sweep() {
    let mut arms: Vec<Vec<(String, u64)>> = Vec::new();
    std::panic::set_hook(Box::new(|_| {}));
    arms.push(sweep("hunt-longhostile-2dev", 90000..90400, 80, &["laptop", "desktop"], true));
    arms.push(sweep("hunt-longhostile-3dev", 90400..90700, 90, &["a", "b", "c"], true));
    arms.push(sweep_vault("hunt-vault-longhostile", 91000..91300, 80, &["laptop", "desktop"], true));
    arms.push(sweep_vault_one_key("hunt-onekey-longhostile", 91300..91600, 80, &["holder", "guest"], true));
    arms.push(sweep_vault_one_key("hunt-onekey-3dev", 91600..91900, 40, &["holder", "b", "c"], true));
    arms.push(sweep_killing("hunt-kill-vault", 92000..92300, 40, &["laptop", "desktop"], true, Vault::Shared));
    arms.push(sweep_killing_on(
        "hunt-kill-vault-platform",
        92300..92600,
        40,
        &[("holder", Platform::MacOs), ("guest", Platform::Windows)],
        true,
        Vault::OneKeyHolder,
    ));
    arms.push(sweep_on(
        "hunt-platform-longhostile",
        93000..93300,
        80,
        &[
            ("mac", Platform::MacOs),
            ("pc", Platform::Windows),
            ("disk", Platform::Decomposing),
        ],
        true,
    ));
    // Computers that disagree about what a name is have produced three of the
    // four defects this file has ever found, off a fraction of its seeds. The
    // two ranges below were both found by ad-hoc hunts and would otherwise live
    // nowhere -- a reproducer that is not in a sweep is a reproducer that rots.
    //
    // 96000..96500 holds seed 96223: a park left standing under the engine's own
    // scratch name.
    arms.push(sweep_on(
        "hunt-platform-longhostile-2",
        96000..96500,
        80,
        &[
            ("mac", Platform::MacOs),
            ("pc", Platform::Windows),
            ("disk", Platform::Decomposing),
        ],
        true,
    ));
    // 111100..111800 holds 111120, 111201 and 111740: an identity minted for an
    // untracked file, refused the name it wanted, and deleted as if the file
    // had vanished -- re-minted by the next scan, for ever. Found by ad-hoc
    // hunt; a range that found three of one class is worth keeping swept.
    arms.push(sweep_on(
        "hunt-contested-name",
        111100..111800,
        70,
        &[
            ("mac", Platform::MacOs),
            ("pc", Platform::Windows),
            ("disk", Platform::Decomposing),
        ],
        true,
    ));
    // 99600..100000 holds seed 99674: a name differing only in Unicode
    // normalisation read as a rename, between two filesystems that both
    // normalise and disagree about how.
    arms.push(sweep_on(
        "hunt-normalisation",
        99600..100000,
        60,
        &[("mac", Platform::MacOs), ("disk", Platform::Decomposing)],
        true,
    ));
    let _ = std::panic::take_hook();
    no_seed_failed(arms);
}

/// Names that one computer can hold and another cannot.
///
/// A reserved DOS stem, a forbidden character, a trailing dot or space: all
/// legal on Linux, none writable on Windows. `to_local_name` escapes them, so
/// the file lands under a name that is NOT the one the server holds -- and
/// everything downstream has to keep the two apart. The scan must not read the
/// escape as a rename, a move must carry it, and the peer that can spell the
/// name properly must go on seeing the original.
///
/// All of that machinery exists and no seed had ever reached it, because the
/// ordinary name table cannot spell a name any filesystem objects to.
///
/// Not on a Windows host: its winname arms give a Linux and a decomposing
/// disk names like `a:b-5.txt`, and a drive-shaped name is a drive there
/// (jd-sim vfs tests, a_drive_shaped_name_is_a_drive_on_a_windows_host), so
/// those disks never settle for a reason that is not the client's.
#[test]
#[ignore]
fn scratch_windows_hostile_name_sweep() {
    let mut arms: Vec<Vec<(String, u64)>> = Vec::new();
    std::panic::set_hook(Box::new(|_| {}));
    arms.push(sweep_core(
        "winname-linux-pc",
        123000..123400,
        40,
        &[("box", Platform::Linux), ("pc", Platform::Windows)],
        false,
        Vault::None,
        false,
        Names::WindowsHostile,
    ));
    arms.push(sweep_core(
        "winname-hostile",
        123400..123800,
        40,
        &[("box", Platform::Linux), ("pc", Platform::Windows)],
        true,
        Vault::None,
        false,
        Names::WindowsHostile,
    ));
    arms.push(sweep_core(
        "winname-three-platform",
        123800..124200,
        60,
        &[
            ("mac", Platform::MacOs),
            ("pc", Platform::Windows),
            ("disk", Platform::Decomposing),
        ],
        true,
        Vault::None,
        false,
        Names::WindowsHostile,
    ));
    arms.push(sweep_core(
        "winname-kill",
        124200..124500,
        40,
        &[("box", Platform::Linux), ("pc", Platform::Windows)],
        true,
        Vault::None,
        true,
        Names::WindowsHostile,
    ));
    arms.push(sweep_core(
        "winname-vault",
        124500..124800,
        40,
        &[("box", Platform::Linux), ("pc", Platform::Windows)],
        true,
        Vault::Shared,
        false,
        Names::WindowsHostile,
    ));
    let _ = std::panic::take_hook();
    no_seed_failed(arms);
}

/// Names a real user makes that the ordinary workload cannot spell.
///
/// The estate's blind spot has always been its name generator: a class the
/// table cannot mint is a class no seed can ever reach, however many millions
/// are run. `leaf`'s ordinary table is frozen because every pinned seed hangs
/// off its modulus, so a new class arrives here instead -- a new variant, on
/// new ranges, leaving every existing seed-to-world mapping untouched.
///
/// What this adds: a file already wearing a conflict copy's name. Users produce
/// them constantly by copying a conflict file or restoring one from a backup,
/// and they land on machinery that has been free until now to assume it minted
/// every name of that shape itself.
#[test]
#[ignore]
fn scratch_hostile_name_sweep() {
    let mut arms: Vec<Vec<(String, u64)>> = Vec::new();
    std::panic::set_hook(Box::new(|_| {}));
    arms.push(sweep_core(
        "hostilename-clean-2dev",
        120000..120400,
        40,
        &[("laptop", Platform::Linux), ("desktop", Platform::Linux)],
        false,
        Vault::None,
        false,
        Names::Hostile,
    ));
    arms.push(sweep_core(
        "hostilename-hostile-2dev",
        120400..120800,
        40,
        &[("laptop", Platform::Linux), ("desktop", Platform::Linux)],
        true,
        Vault::None,
        false,
        Names::Hostile,
    ));
    arms.push(sweep_core(
        "hostilename-hostile-3dev",
        120800..121100,
        60,
        &[
            ("a", Platform::Linux),
            ("b", Platform::Linux),
            ("c", Platform::Linux),
        ],
        true,
        Vault::None,
        false,
        Names::Hostile,
    ));
    arms.push(sweep_core(
        "hostilename-platform",
        121100..121500,
        60,
        &[
            ("mac", Platform::MacOs),
            ("pc", Platform::Windows),
            ("disk", Platform::Decomposing),
        ],
        true,
        Vault::None,
        false,
        Names::Hostile,
    ));
    arms.push(sweep_core(
        "hostilename-kill",
        121500..121800,
        40,
        &[("laptop", Platform::Linux), ("desktop", Platform::Linux)],
        true,
        Vault::None,
        true,
        Names::Hostile,
    ));
    arms.push(sweep_core(
        "hostilename-vault",
        121800..122100,
        40,
        &[("laptop", Platform::Linux), ("desktop", Platform::Linux)],
        true,
        Vault::Shared,
        false,
        Names::Hostile,
    ));
    let _ = std::panic::take_hook();
    no_seed_failed(arms);
}

/// Fresh seeds, all hostile, so the marker-less refusal dial actually fires.
///
/// [`MockServer::refuses_without_saying_why`] only comes on for a chaos seed,
/// and then only one in four — so a sweep whose arms are mostly clean barely
/// exercises it. Every arm here is hostile, over ranges nothing has run, which
/// is the only combination that puts a client in front of a refusal it cannot
/// classify often enough to matter. `NOPLAIN=1` takes the dial back out, to
/// tell a seed the dial CAUSED from one it merely coincided with.
#[test]
#[ignore]
fn scratch_marker_sweep() {
    let mut arms: Vec<Vec<(String, u64)>> = Vec::new();
    std::panic::set_hook(Box::new(|_| {}));
    arms.push(sweep("marker-2dev", 80000..81000, 40, &["laptop", "desktop"], true));
    arms.push(sweep("marker-3dev", 81000..81800, 40, &["a", "b", "c"], true));
    arms.push(sweep("marker-long-2dev", 82000..82300, 80, &["laptop", "desktop"], true));
    arms.push(sweep_on(
        "marker-mac-pc",
        83000..83600,
        40,
        &[("mac", Platform::MacOs), ("pc", Platform::Windows)],
        true,
    ));
    let _ = std::panic::take_hook();
    no_seed_failed(arms);
}

/// Three folders beside the vault whose NAMES the workload trades, one of them
/// encrypted.
///
/// The gap this fills: action 13 has traded names forty thousand seeds at a
/// time and its slots are FILES. No estate has ever traded a FOLDER name, which
/// is the whole territory of Defects AA to AE, so no seed could reach it. One
/// ring is a vault because a plain trade converges whichever way it is
/// resolved -- only encryption makes custody visible, since it follows the
/// folder and not the name. The hostile and kill arms are here because the
/// happy path was green while a single refused rename leaked the vault.
///
/// RED as it stands, on Defect AF: 11 seeds in 40 on a clean network. Kept out
/// of the estate until AF is fixed -- 16 arms reporting one real failure is a
/// signal, 16 arms reporting a known one is noise that buries the other 15.
#[test]
#[ignore]
fn scratch_clean_one() {
    // One seed with the CLEAN ring arm's exact shape (no chaos, no kills, two
    // Linux devices, 40 steps), so a per-seed count can be taken. SEED=n.
    let seed: u64 = std::env::var("SEED").unwrap().parse().unwrap();
    std::panic::set_hook(Box::new(|_| {}));
    let r = std::panic::catch_unwind(move || {
        workload_core(
            seed, 40,
            &[("laptop", Platform::Linux), ("desktop", Platform::Linux)],
            false, Vault::FolderRings, false, Names::Ordinary,
        )
    });
    let _ = std::panic::take_hook();
    let why = match r {
        Err(e) => e.downcast_ref::<String>().cloned()
            .or_else(|| e.downcast_ref::<&str>().map(|s| s.to_string()))
            .unwrap_or_else(|| "?".into()),
        Ok(_) => "(passed)".into(),
    };
    eprintln!("CLEAN seed={seed} why={why}");
}

#[test]
#[ignore]
fn scratch_arm_one() {
    // One seed of any ring arm, shaped by env: ARM=clean2|hostile2|clean3|kill2|plat3,
    // or plain2: the no-vault chaos arm the swap chain oracle was measured on
    // (AI's baseline, held-out seeds 75200-75299), or frozen3: the world of
    // frozen_contested_name_loop_seeds.
    let seed: u64 = std::env::var("SEED").unwrap().parse().unwrap();
    let arm = std::env::var("ARM").unwrap_or_else(|_| "clean2".into());
    let swaps = if std::env::var("NOSWAP").is_ok() { Swaps::Off } else { Swaps::On };
    std::panic::set_hook(Box::new(|_| {}));
    let r = std::panic::catch_unwind(move || match arm.as_str() {
        "hostile2" => workload_core_with(seed, 30, &[("laptop", Platform::Linux), ("desktop", Platform::Linux)], true, Vault::FolderRings, false, Names::Ordinary, swaps),
        "plain2" => workload_core_with(seed, 30, &[("laptop", Platform::Linux), ("desktop", Platform::Linux)], true, Vault::None, false, Names::Ordinary, swaps),
        // The frozen contested-name-loop world: three platforms, 70 steps, no vault.
        "frozen3" => workload_core_with(seed, 70, &[("mac", Platform::MacOs), ("pc", Platform::Windows), ("disk", Platform::Decomposing)], true, Vault::None, false, Names::Ordinary, swaps),
        "clean3" => workload_core_with(seed, 40, &[("a", Platform::Linux), ("b", Platform::Linux), ("c", Platform::Linux)], false, Vault::FolderRings, false, Names::Ordinary, swaps),
        "kill2" => workload_core_with(seed, 30, &[("mac", Platform::MacOs), ("pc", Platform::Windows)], true, Vault::FolderRings, true, Names::Ordinary, swaps),
        "plat3" => workload_core_with(seed, 40, &[("mac", Platform::MacOs), ("pc", Platform::Windows), ("disk", Platform::Decomposing)], true, Vault::FolderRings, false, Names::Ordinary, swaps),
        _ => workload_core_with(seed, 40, &[("laptop", Platform::Linux), ("desktop", Platform::Linux)], false, Vault::FolderRings, false, Names::Ordinary, swaps),
    });
    let _ = std::panic::take_hook();
    let why = match r {
        Err(e) => e.downcast_ref::<String>().cloned()
            .or_else(|| e.downcast_ref::<&str>().map(|s| s.to_string()))
            .unwrap_or_else(|| "?".into()),
        Ok(_) => "(passed)".into(),
    };
    eprintln!("ARM seed={seed} why={why}");
}

#[test]
#[ignore]
fn scratch_ring_sweep() {
    let mut arms: Vec<Vec<(String, u64)>> = Vec::new();
    std::panic::set_hook(Box::new(|_| {}));
    arms.push(sweep_rings("rings-clean-2dev", 74000..74400, 40, &["laptop", "desktop"], false));
    arms.push(sweep_rings("rings-hostile-2dev", 74400..74800, 30, &["laptop", "desktop"], true));
    arms.push(sweep_rings("rings-clean-3dev", 74800..75100, 40, &["a", "b", "c"], false));
    arms.push(sweep_rings_hostile(
        "rings-kill-2dev",
        75100..75400,
        30,
        &[("mac", Platform::MacOs), ("pc", Platform::Windows)],
        true,
    ));
    arms.push(sweep_rings_hostile(
        "rings-platform-3dev",
        75400..75700,
        40,
        &[("mac", Platform::MacOs), ("pc", Platform::Windows), ("disk", Platform::Decomposing)],
        false,
    ));
    let _ = std::panic::take_hook();
    no_seed_failed(arms);
}

/// Everything the other sweeps do, inside a vault.
///
/// Encryption has only ever been tested by stories somebody wrote down, and
/// every one of them is calm: seed, settle, write, settle. So no encrypted file
/// had ever been renamed while its upload was retrying, moved into a folder
/// another device was deleting, reached for by two computers at once, or
/// carried through a conflict copy -- and the soak rig, which does all of that
/// for an hour and three quarters, reported `no-ciphertext: vacuous` on every
/// segment it ever ran, because no encrypted entity existed for it to check.
///
/// What makes this arm different from the ones above, rather than the same
/// workload in a subfolder: an encrypted file's name is not on the server, its
/// hash there is of ciphertext while the disk's is of plaintext, and its
/// content key has to survive every retry -- three places where the two sides
/// speak different languages and an engine can quietly compare across them.
#[test]
#[ignore]
fn scratch_vault_sweep() {
    let mut arms: Vec<Vec<(String, u64)>> = Vec::new();
    std::panic::set_hook(Box::new(|_| {}));
    arms.push(sweep_vault("vault-clean-2dev", 70000..70400, 40, &["laptop", "desktop"], false));
    arms.push(sweep_vault("vault-hostile-2dev", 70400..70800, 30, &["laptop", "desktop"], true));
    arms.push(sweep_vault("vault-clean-3dev", 70800..71100, 40, &["a", "b", "c"], false));
    arms.push(sweep_vault("vault-hostile-3dev", 71100..71400, 30, &["a", "b", "c"], true));
    arms.push(sweep_vault("vault-longhostile-2dev", 71400..71600, 80, &["laptop", "desktop"], true));
    arms.push(sweep_vault("vault-longhostile-3dev", 71600..71750, 90, &["a", "b", "c"], true));
    let _ = std::panic::take_hook();
    no_seed_failed(arms);
}

/// A vault on computers that disagree about what a name is.
///
/// The corner nothing had touched. Naming is decided in the PLAINTEXT domain --
/// a vault file's real name comes out of its metadata blob, and every question
/// about it (is this a sibling of that, do these two want one slot, what shall
/// the conflict copy be called) is asked about a name the server has never
/// seen. Outside a vault the server is a second opinion: it refuses a name a
/// live sibling already holds, and the client meets that refusal. Inside one it
/// cannot be -- it is holding `enc-<content id>`, unique by construction, and
/// two files it considers perfectly distinct are one slot on a Mac.
///
/// So case twins, composed and decomposed spellings, and conflict-copy naming
/// are resolved here with no second opinion at all, on volumes that fold or
/// rewrite the names as they land. `scratch_platform_sweep` covers the folding;
/// `scratch_vault_sweep` covers the encryption; neither covers both.
#[test]
#[ignore]
fn scratch_vault_platform_sweep() {
    let mut arms: Vec<Vec<(String, u64)>> = Vec::new();
    std::panic::set_hook(Box::new(|_| {}));
    arms.push(sweep_vault_on(
        "vaultplat-mac-pc",
        72000..72400,
        40,
        &[("mac", Platform::MacOs), ("pc", Platform::Windows)],
        false,
    ));
    arms.push(sweep_vault_on(
        "vaultplat-mac-hfs",
        72400..72800,
        40,
        &[("mac", Platform::MacOs), ("disk", Platform::Decomposing)],
        false,
    ));
    arms.push(sweep_vault_on(
        "vaultplat-linux-mac",
        72800..73200,
        40,
        &[("linux", Platform::Linux), ("mac", Platform::MacOs)],
        false,
    ));
    arms.push(sweep_vault_on(
        "vaultplat-hostile-mixed",
        73200..73450,
        40,
        &[
            ("mac", Platform::MacOs),
            ("pc", Platform::Windows),
            ("disk", Platform::Decomposing),
        ],
        true,
    ));
    let _ = std::panic::take_hook();
    no_seed_failed(arms);
}

/// One device holds the key; the others do not.
///
/// The asymmetry the soak rig's `no-ciphertext` invariant was written for, and
/// which the rig has never once been able to check because it has no encrypted
/// lane at all. Three hand-written scenarios cover it in a calm world; nothing
/// covers it while the tree is being renamed, moved and deleted underneath.
///
/// What a keyless device has to get right is unusually specific. It can SEE the
/// encrypted entries -- they are in its change feed like anything else -- and it
/// must not materialize them, must not create the vault folder as an ordinary
/// directory (that would be a plaintext drop box inside the folder the user
/// believes is private), must say per file that it is waiting for a key, and
/// must go on syncing everything outside the vault perfectly. Every one of
/// those is a chance to do something silently wrong.
///
/// It is also the only arm that exercises a parked entry belonging to a file
/// this device will never hold, which is the case a name clash resolves
/// differently from every other.
#[test]
#[ignore]
fn scratch_vault_one_key_sweep() {
    let mut arms: Vec<Vec<(String, u64)>> = Vec::new();
    std::panic::set_hook(Box::new(|_| {}));
    arms.push(sweep_vault_one_key("onekey-clean-2dev", 77000..77400, 40, &["holder", "guest"], false));
    arms.push(sweep_vault_one_key("onekey-hostile-2dev", 77400..77800, 30, &["holder", "guest"], true));
    arms.push(sweep_vault_one_key("onekey-clean-3dev", 77800..78100, 40, &["holder", "b", "c"], false));
    arms.push(sweep_vault_one_key("onekey-hostile-3dev", 78100..78400, 30, &["holder", "b", "c"], true));
    arms.push(sweep_vault_one_key("onekey-longhostile", 78400..78600, 80, &["holder", "guest"], true));
    let _ = std::panic::take_hook();
    no_seed_failed(arms);
}

/// Vault seeds nothing has run. The arms above are a regression suite now --
/// every seed in them was fixed, so they are green by construction.
#[test]
#[ignore]
fn scratch_vault_fresh_sweep() {
    let mut arms: Vec<Vec<(String, u64)>> = Vec::new();
    std::panic::set_hook(Box::new(|_| {}));
    arms.push(sweep_vault("vaultfresh-clean-2dev", 74000..74500, 40, &["laptop", "desktop"], false));
    arms.push(sweep_vault("vaultfresh-hostile-2dev", 74500..75000, 30, &["laptop", "desktop"], true));
    arms.push(sweep_vault("vaultfresh-clean-3dev", 75000..75400, 40, &["a", "b", "c"], false));
    arms.push(sweep_vault("vaultfresh-hostile-3dev", 75400..75800, 30, &["a", "b", "c"], true));
    arms.push(sweep_vault("vaultfresh-longhostile", 75800..76000, 80, &["laptop", "desktop"], true));
    let _ = std::panic::take_hook();
    no_seed_failed(arms);
}

#[test]
#[ignore]
fn scratch_dump() {
    let seed: u64 = std::env::var("SEED").unwrap().parse().unwrap();
    let steps: usize = std::env::var("STEPS").unwrap_or("40".into()).parse().unwrap();
    let n: usize = std::env::var("DEVS").unwrap_or("2".into()).parse().unwrap();
    let chaos: bool = std::env::var("CHAOS").unwrap_or("0".into()) == "1";
    let kills: bool = std::env::var("KILLS").unwrap_or("0".into()) == "1";
    let vault = match std::env::var("VAULT").unwrap_or("0".into()).as_str() {
        "1" => Vault::Shared,
        "2" => Vault::OneKeyHolder,
        _ => Vault::None,
    };
    let names: Vec<&str> = if n == 3 { vec!["a", "b", "c"] } else { vec!["laptop", "desktop"] };

    let spec = platform_spec(&names);
    let refs: Vec<(&str, Platform)> = spec.iter().map(|(n, p)| (n.as_str(), *p)).collect();
    let world = sweep_world(seed, &refs, steps, chaos, vault);
    let _ = std::panic::catch_unwind(std::panic::AssertUnwindSafe(|| {
        drive(&world, seed, steps, chaos, sweep_root(vault), vault, kills, scratch_names());
        world.settle();
    }));

    for d in &world.devices {
        let out = world.pass(d);
        println!(
            "=== {} one more pass: quiet={} plan={:?} exec={:?}",
            d.name,
            out.quiet(),
            out.round.plan,
            out.exec
        );
    }
    println!("=== server (latest change {})", world.server.latest_change_id());
    for (p, h) in jd_sim::scenario::server_tree(&world.server) {
        println!("  {p} {h:?}");
    }
    // Encrypted rows BY ID, which the tree cannot show. An entry pointing at a
    // file the tree does not seem to contain is the ordinary case inside a
    // vault -- the stored title is the content id of the FIRST version and does
    // not follow later ones -- so "it is not in the tree" proves nothing, and
    // an investigation that starts there starts wrong.
    let vault_files = world.server.vault_files();
    if !vault_files.is_empty() {
        println!("=== server encrypted rows");
        for f in &vault_files {
            println!(
                "  id={} in {:?} stored={} key={} meta={} cipher={}",
                f.id,
                f.folder_path,
                f.placeholder,
                if f.wrapped_file_key.is_some() { "yes" } else { "NONE" },
                if f.encrypted_metadata.is_some() { "yes" } else { "NONE" },
                f.ciphertext.as_ref().map(|c| c.len()).unwrap_or(0),
            );
            match jd_sim::scenario::what_the_vault_really_holds(&world, f) {
                Some((name, cid)) => println!("        really {name:?} cid={cid}"),
                None => println!("        no key here opens it"),
            }
        }
    }
    for d in &world.devices {
        println!(
            "=== {} disk (cursor {})",
            d.name,
            d.store.cursor().unwrap()
        );
        for (p, h) in jd_sim::scenario::disk_tree(d) {
            println!("  {p} {h:?}");
        }
        println!("=== {} entries", d.name);
        for e in d.store.every_entry().unwrap() {
            println!(
                "  {:?} id={} parent={:?} remote_name={:?} local_name={:?} deleted={} status={:?} synced_name={:?} synced_parent={:?}",
                e.id.entity_type,
                e.id.server_id,
                e.remote.parent,
                e.remote.name,
                e.local_name,
                e.remote_deleted,
                e.status,
                e.synced_placement.as_ref().map(|p| p.name.clone()),
                e.synced_placement.as_ref().map(|p| p.parent),
            );
            // The crypto identity, without which an encrypted failure is
            // unreadable: a file key that opens but decrypts to nothing and a
            // content id that no longer matches the AAD look identical from the
            // outside, and both read as "decryption failed".
            if e.is_encrypted {
                println!(
                    "      encrypted cid={:?} key={} remote_sha={:?} synced_remote_sha={:?} synced_sha={:?}",
                    e.content_id,
                    match &e.wrapped_file_key {
                        Some(k) => format!("{}…", &k[..k.len().min(12)]),
                        None => "none".to_string(),
                    },
                    e.remote_content.as_ref().map(|c| c.sha256[..12].to_string()),
                    e.synced_remote_content.as_ref().map(|c| c.sha256[..12].to_string()),
                    e.synced_content.as_ref().map(|c| c.sha256[..12].to_string()),
                );
            }
        }
        println!("=== {} queued ops", d.name);
        for op in d.store.queued_ops().unwrap() {
            println!(
                "  op {} {:?} {} {} attempts={} err={:?}",
                op.op_id, op.kind, op.entity.server_id, op.params, op.attempts, op.last_error
            );
        }
        // What the engine decided it could not do, and told the user about. A
        // withdrawn op explains itself in exactly one place and this dump never
        // showed it, so an op that gave up looked identical to one that never
        // ran.
        let issues = d.store.open_issues().unwrap();
        if !issues.is_empty() {
            println!("=== {} issues", d.name);
            for i in issues {
                println!("  {:?} {:?}: {}", i.entity, i.kind, i.detail);
            }
        }
        // What a kill left behind. These are invisible in every other view:
        // nothing runs them, because only queued ops run; nothing re-plans
        // their entities, because a round leaves anything with an open op
        // alone; and nothing shows them, because this dump only ever listed
        // the queue. A device carrying one looks idle and correct.
        let interrupted = d.store.interrupted_ops().unwrap();
        if !interrupted.is_empty() {
            println!("=== {} INTERRUPTED ops", d.name);
            for op in interrupted {
                println!(
                    "  op {} {:?} {} {} attempts={} err={:?}",
                    op.op_id, op.kind, op.entity.server_id, op.params, op.attempts, op.last_error
                );
            }
        }
    }
}

/// Seeds that were each a real defect once, re-checked in one run.
///
/// Every one of these settles today, and that is the point: it is the cheap
/// answer to `did I just break something a sweep already paid for`, without
/// waiting on a full range. It prints rather than asserts, so a regression
/// shows up as a named seed and a message you can hand straight to
/// `scratch_one`.
///
/// Add a seed here when a sweep hands you one and you fix it. A seed that has
/// no entry here is only covered by the range it came from.
#[test]
#[ignore]
fn scratch_known_failures() {
    for (seed, steps, devs, chaos) in [
        (1149u64, 40usize, 2usize, false),
        (1471, 40, 3, false),
        (20007, 40, 2, false),
        (20020, 40, 2, false),
        (21396, 30, 2, true),
        (22014, 40, 3, false),
        (23020, 30, 3, true),
        (23277, 30, 3, true),
        (24013, 90, 3, false),
        (9007, 80, 2, false),
        (9043, 80, 2, false),
    ] {
        let names: Vec<&str> = if devs == 3 {
            vec!["a", "b", "c"]
        } else {
            vec!["laptop", "desktop"]
        };
        let r = std::panic::catch_unwind(|| workload(seed, steps, &names, chaos));
        match r {
            Ok(()) => println!("SEED {seed}: settled"),
            Err(e) => {
                let msg = e
                    .downcast_ref::<String>()
                    .cloned()
                    .or_else(|| e.downcast_ref::<&str>().map(|s| s.to_string()))
                    .unwrap_or_default();
                println!("SEED {seed}: {msg}");
            }
        }
    }
}

#[test]
#[ignore]
fn scratch_trace() {
    let seed: u64 = std::env::var("SEED").unwrap().parse().unwrap();
    let steps: usize = std::env::var("STEPS").unwrap_or("40".into()).parse().unwrap();
    let n: usize = std::env::var("DEVS").unwrap_or("2".into()).parse().unwrap();
    let chaos: bool = std::env::var("CHAOS").unwrap_or("0".into()) == "1";
    let kills: bool = std::env::var("KILLS").unwrap_or("0".into()) == "1";
    let vault = match std::env::var("VAULT").unwrap_or("0".into()).as_str() {
        "1" => Vault::Shared,
        "2" => Vault::OneKeyHolder,
        _ => Vault::None,
    };
    let names: Vec<&str> = if n == 3 { vec!["a", "b", "c"] } else { vec!["laptop", "desktop"] };

    let spec = platform_spec(&names);
    let refs: Vec<(&str, Platform)> = spec.iter().map(|(n, p)| (n.as_str(), *p)).collect();
    let world = sweep_world(seed, &refs, steps, chaos, vault);
    drive(&world, seed, steps, chaos, sweep_root(vault), vault, kills, scratch_names());
    for round in 0..12 {
        for d in &world.devices {
            world.clock.advance_secs(20 * 60);
            let out = world.pass(d);
            if std::env::var("OPS").is_ok() {
                println!(
                    "  ROUND {round} {} plan={:?} exec={:?}",
                    d.name, out.round.plan, out.exec
                );
            }
        }
        trace(&world, &format!("settle round {round}"));
    }
}

#[test]
#[ignore]
fn scratch_one() {
    let seed: u64 = std::env::var("SEED").unwrap().parse().unwrap();
    let steps: usize = std::env::var("STEPS").unwrap_or("40".into()).parse().unwrap();
    let n: usize = std::env::var("DEVS").unwrap_or("2".into()).parse().unwrap();
    let chaos: bool = std::env::var("CHAOS").unwrap_or("0".into()) == "1";
    let kills: bool = std::env::var("KILLS").unwrap_or("0".into()) == "1";
    let vault = match std::env::var("VAULT").unwrap_or("0".into()).as_str() {
        "1" => Vault::Shared,
        "2" => Vault::OneKeyHolder,
        "3" => Vault::FolderRings,
        _ => Vault::None,
    };
    let names: Vec<&str> = if n == 3 { vec!["a", "b", "c"] } else { vec!["laptop", "desktop"] };
    let spec = platform_spec(&names);
    let refs: Vec<(&str, Platform)> = spec.iter().map(|(n, p)| (n.as_str(), *p)).collect();
    let _ = workload_core(seed, steps, &refs, chaos, vault, kills, scratch_names());
}

/// Scratch: watch what happens to an entry the server has told us about, whose
/// file is already on the disk, with no agreement recorded between them. The
/// rig loops on this forever; the sim resolves it, and the question is how.
#[test]
#[ignore]
fn scratch_already_here() {
    let world = World::new(202, &["laptop", "desktop"]);
    let body = b"the file that is already here";
    world.device("laptop").fs.user_write("report.txt", body);
    assert!(world.settle().is_some());

    let desktop = world.device("desktop");
    let entry = desktop
        .store
        .every_entry()
        .unwrap()
        .into_iter()
        .find(|e| e.remote.name == "report.txt")
        .unwrap();
    let id = entry.id;
    desktop
        .store
        .put_entry(&jd_core::model::Entry {
            synced_placement: None,
            synced_content: None,
            synced_fingerprint: None,
            synced_remote_content: None,
            status: jd_core::model::LocalStatus::PendingUpload,
            ..entry
        })
        .unwrap();
    desktop.fs.set_mtime_ns("report.txt", 99_000_000_000);
    // The state the upload path leaves when the file was edited while it was
    // going up: the server holds a real version, the disk holds a newer one,
    // and nothing is agreed.
    if std::env::var("EDITED").is_ok() {
        desktop.fs.user_write("report.txt", b"edited while it was going up");
    }

    for round in 0..6 {
        world.clock.advance_secs(20 * 60);
        let out = world.pass(desktop);
        let ids: Vec<i64> = desktop
            .store
            .every_entry()
            .unwrap()
            .iter()
            .filter(|e| e.remote.name.contains("report"))
            .map(|e| e.id.server_id)
            .collect();
        let st = desktop
            .store
            .get_entry(id)
            .unwrap()
            .map(|e| format!("{:?}", e.status));
        println!(
            "ROUND {round} quiet={} plan={:?} exec={:?}\n   entries={ids:?} real_status={st:?} next_prov={}",
            out.quiet(),
            out.round.plan.ops.iter().map(|o| format!("{:?}/{:?}", o.entity.server_id, o.action)).collect::<Vec<_>>(),
            out.exec,
            desktop.store.next_provisional_id().unwrap(),
        );
    }
}

// ---------------------------------------------------------------------------
// Two people editing the same handful of files, without pausing
// ---------------------------------------------------------------------------

/// The rig's shape, which the generator above has never had.
///
/// Two differences, and both of them are the point.
///
/// **Density.** `drive` syncs on one step in twenty and advances the clock
/// twenty minutes when it does, so every pass begins long after the last thing
/// anybody typed and the world is quiet by construction. The rig interleaves
/// saves and syncs three seconds apart, all day. A save landing while the last
/// one is still in flight is the ordinary case there and unreachable here.
///
/// **Collision.** Both computers work on the SAME small set of names, and an
/// editor touches three paths per save -- the document, its backup, and a swap
/// file it writes and deletes. The rig's only two confirmed losses were both of
/// a file two computers wrote within a tenth of a second of each other, one of
/// them a `~` backup, and neither left a conflict copy behind.
///
/// The per-pass custody check is what is really being asked here: anything on a
/// disk when a pass begins and gone when it ends has to be findable somewhere.
fn hammer(seed: u64, steps: usize, devices: &[(&str, Platform)], chaos: bool) {
    let world = World::of(seed, devices);
    let mut rng = SimRng::new(seed ^ 0xED17_0BE5);
    if chaos {
        for d in &world.devices {
            d.net.set_faults(NetFaults::chaos());
        }
    }

    for step in 0..steps {
        let device = &world.devices[rng.below(world.devices.len() as u64) as usize];
        let doc = format!("notes-{}.txt", rng.below(3));
        match rng.below(10) {
            // An editor saving: the backup first, then the document itself
            // through a temporary, then the swap file it keeps beside them.
            0..=5 => {
                let salt = rng.below(1_000_000);
                let body = |what: &str| {
                    format!("{what} {step} {} {salt}", device.name).into_bytes()
                };
                device.fs.user_write(&format!("{doc}~"), &body("backup"));
                let tmp = format!(".{doc}.new");
                device.fs.user_write(&tmp, &body("document"));
                device.fs.user_rename(&tmp, &doc);
                device.fs.user_write(&format!(".{doc}.swp"), &body("swap"));
                device.fs.user_remove(&format!(".{doc}.swp"));
            }
            // Both of them at once, a tenth of a second apart. Written as one
            // step because that is what it is: neither computer has had the
            // chance to hear about the other.
            6 => {
                for d in &world.devices {
                    d.fs.user_write(
                        &format!("{doc}~"),
                        format!("racing {step} from {}", d.name).as_bytes(),
                    );
                    world.clock.advance_secs(0);
                }
            }
            // Sync -- often, and without leaving the moment. Twenty minutes of
            // quiet between passes is what makes the ordinary generator a calm
            // world; three seconds is what the rig actually does.
            _ => {
                world.clock.advance_secs(3);
                world.pass(device);
            }
        }
    }

    assert!(
        world.settle().is_some(),
        "seed {seed}: the world never went quiet"
    );
    assert_converged(&world);
    assert_no_entry_is_stranded(&world);
    assert_no_live_orphan_on_the_server(&world);
    jd_sim::scenario::assert_no_two_records_on_one_directory(&world);

    // Did it reach the shape it exists for? An arm that never produces a
    // conflict is two computers taking turns, not two computers colliding, and
    // it would pass forever without testing anything. Counted rather than
    // asserted per seed -- a single quiet seed is fine, a quiet ARM is not.
    let copies = jd_sim::scenario::server_tree(&world.server)
        .into_iter()
        .filter(|(p, h)| h.is_some() && p.contains("(conflicted copy "))
        .count();
    CONFLICTS.fetch_add(copies, std::sync::atomic::Ordering::Relaxed);
}

static CONFLICTS: std::sync::atomic::AtomicUsize = std::sync::atomic::AtomicUsize::new(0);

fn hammer_sweep(
    label: &str,
    seeds: std::ops::Range<u64>,
    steps: usize,
    devices: &[&str],
    chaos: bool,
) -> Vec<(String, u64)> {
    let spec: Vec<(&str, Platform)> = devices.iter().map(|n| (*n, Platform::Linux)).collect();
    let shift = seed_shift();
    let seeds = (seeds.start + shift)..(seeds.end + shift);
    let total = (seeds.end - seeds.start) as usize;
    let mut failures = Vec::new();
    for seed in seeds {
        let owned: Vec<(String, Platform)> =
            spec.iter().map(|(n, p)| (n.to_string(), *p)).collect();
        let r = std::panic::catch_unwind(|| {
            let refs: Vec<(&str, Platform)> =
                owned.iter().map(|(n, p)| (n.as_str(), *p)).collect();
            hammer(seed, steps, &refs, chaos);
        });
        if r.is_err() {
            failures.push(seed);
        }
    }
    let collided = CONFLICTS.swap(0, std::sync::atomic::Ordering::Relaxed);
    let shifted = if shift == 0 { String::new() } else { format!(" [shift {shift}]") };
    println!(
        "SWEEP {label}{shifted}: {} of {total} failed: {:?} ({collided} conflict copies)",
        failures.len(),
        failures
    );
    assert!(
        collided > 0,
        "{label}: not one conflict copy in {total} seeds -- the arm never \
         reached the collision it exists for"
    );
    failures.into_iter().map(|s| (label.to_string(), s)).collect()
}

#[test]
#[ignore]
fn scratch_hammer_sweep() {
    let mut arms: Vec<Vec<(String, u64)>> = Vec::new();
    std::panic::set_hook(Box::new(|_| {}));
    arms.push(hammer_sweep("hammer-clean-2dev", 80000..80300, 120, &["laptop", "desktop"], false));
    arms.push(hammer_sweep("hammer-hostile-2dev", 80300..80600, 120, &["laptop", "desktop"], true));
    arms.push(hammer_sweep("hammer-hostile-3dev", 80600..80800, 120, &["a", "b", "c"], true));
    no_seed_failed(arms);
}

/// One hammer seed, for tracing.
#[test]
#[ignore]
fn scratch_hammer_one() {
    let seed: u64 = std::env::var("SEED").unwrap().parse().unwrap();
    let steps: usize = std::env::var("STEPS").unwrap_or("120".into()).parse().unwrap();
    let n: usize = std::env::var("DEVS").unwrap_or("2".into()).parse().unwrap();
    let chaos: bool = std::env::var("CHAOS").unwrap_or("0".into()) == "1";
    let names: Vec<&str> = if n == 3 { vec!["a", "b", "c"] } else { vec!["laptop", "desktop"] };
    let spec: Vec<(&str, Platform)> = names.iter().map(|n| (*n, Platform::Linux)).collect();
    hammer(seed, steps, &spec, chaos);
}

/// One vault-on-mixed-platforms seed, for tracing.
#[test]
#[ignore]
fn scratch_vaultplat_one() {
    let seed: u64 = std::env::var("SEED").unwrap().parse().unwrap();
    let steps: usize = std::env::var("STEPS").unwrap_or("40".into()).parse().unwrap();
    let chaos: bool = std::env::var("CHAOS").unwrap_or("1".into()) == "1";
    let kills: bool = std::env::var("KILLS").unwrap_or("0".into()) == "1";
    workload_core(
        seed,
        steps,
        &[
            ("mac", Platform::MacOs),
            ("pc", Platform::Windows),
            ("disk", Platform::Decomposing),
        ],
        chaos,
        Vault::Shared,
        kills,
        Names::Ordinary,
    );
}

/// Machines that die with work still on their lists.
///
/// The one fault the rig has that these sweeps did not. Its three unexplained
/// losses across a hundred and fifty-nine campaigns all landed on the device it
/// kills, and each was the last thing written there before the kill -- a shape
/// no number of dropped packets reaches, because recovery is a different code
/// path from a retry. Plaintext and vault, clean and hostile, because a kill is
/// orthogonal to both and the interesting seeds are where they combine.
#[test]
#[ignore]
fn scratch_kill_sweep() {
    let mut arms: Vec<Vec<(String, u64)>> = Vec::new();
    std::panic::set_hook(Box::new(|_| {}));
    arms.push(sweep_killing("kill-clean-2dev", 79000..79400, 40, &["laptop", "desktop"], false, Vault::None));
    arms.push(sweep_killing("kill-hostile-2dev", 79400..79800, 30, &["laptop", "desktop"], true, Vault::None));
    arms.push(sweep_killing("kill-hostile-3dev", 79800..80100, 30, &["a", "b", "c"], true, Vault::None));
    arms.push(sweep_killing("kill-vault-2dev", 80100..80500, 40, &["laptop", "desktop"], false, Vault::Shared));
    arms.push(sweep_killing("kill-vault-hostile", 80500..80800, 30, &["laptop", "desktop"], true, Vault::Shared));
    let _ = std::panic::take_hook();
    no_seed_failed(arms);
}

/// Machines that die, on disks that disagree about names.
///
/// The two dimensions the estate had covered only apart. Recovery re-runs an op
/// whose plan was written before the kill, and a mixed fleet is where re-running
/// it is not the same as running it: the name it asks for may already be taken
/// by its own earlier attempt under a spelling this disk calls identical and the
/// server calls different. The last arm adds the vault only one device can open,
/// where no server is available as a second opinion about any of it.
#[test]
#[ignore]
fn scratch_kill_platform_sweep() {
    let mut arms: Vec<Vec<(String, u64)>> = Vec::new();
    std::panic::set_hook(Box::new(|_| {}));
    arms.push(sweep_killing_on(
        "killplat-mac-pc",
        81000..81400,
        40,
        &[("mac", Platform::MacOs), ("pc", Platform::Windows)],
        false,
        Vault::None,
    ));
    arms.push(sweep_killing_on(
        "killplat-mac-hfs",
        81400..81800,
        40,
        &[("mac", Platform::MacOs), ("disk", Platform::Decomposing)],
        false,
        Vault::None,
    ));
    arms.push(sweep_killing_on(
        "killplat-hostile-mixed",
        81800..82100,
        30,
        &[
            ("mac", Platform::MacOs),
            ("pc", Platform::Windows),
            ("box", Platform::Linux),
        ],
        true,
        Vault::None,
    ));
    arms.push(sweep_killing_on(
        "killplat-vault-onekey",
        82100..82400,
        30,
        &[("holder", Platform::MacOs), ("guest", Platform::Windows)],
        true,
        Vault::OneKeyHolder,
    ));
    let _ = std::panic::take_hook();
    no_seed_failed(arms);
}

/// Scratch: one seed from the one-key-holder arms, faithfully.
///
/// `scratch_one` cannot stand in for these — it names three devices a/b/c and
/// asks `platform_spec` what they run on, while the one-key arms name them
/// holder/b/c and put every one on Linux. Device names and platforms both feed
/// the workload, so the wrong ones reproduce a different world and the seed
/// looks innocent.
#[test]
#[ignore]
fn scratch_onekey_one() {
    let seed: u64 = std::env::var("SEED").unwrap().parse().unwrap();
    let steps: usize = std::env::var("STEPS").unwrap_or("30".into()).parse().unwrap();
    let n: usize = std::env::var("DEVS").unwrap_or("3".into()).parse().unwrap();
    let chaos: bool = std::env::var("CHAOS").unwrap_or("1".into()) == "1";
    let names: Vec<&str> = if n == 3 {
        vec!["holder", "b", "c"]
    } else {
        vec!["holder", "guest"]
    };
    let refs: Vec<(&str, Platform)> = names.iter().map(|n| (*n, Platform::Linux)).collect();
    let _ = workload_core(seed, steps, &refs, chaos, Vault::OneKeyHolder, false, Names::Ordinary);
}

/// Scratch: trace one seed from the one-key-holder arms.
///
/// Same world as `scratch_onekey_one` — holder/b/c, all Linux — so the seed
/// reproduces. `OPS=1` prints each device's plan per round.
#[test]
#[ignore]
fn scratch_onekey_trace() {
    let seed: u64 = std::env::var("SEED").unwrap().parse().unwrap();
    let steps: usize = std::env::var("STEPS").unwrap_or("30".into()).parse().unwrap();
    let n: usize = std::env::var("DEVS").unwrap_or("3".into()).parse().unwrap();
    let chaos: bool = std::env::var("CHAOS").unwrap_or("1".into()) == "1";
    let names: Vec<&str> = if n == 3 { vec!["holder", "b", "c"] } else { vec!["holder", "guest"] };
    let refs: Vec<(&str, Platform)> = names.iter().map(|n| (*n, Platform::Linux)).collect();
    let vault = Vault::OneKeyHolder;
    let world = sweep_world(seed, &refs, steps, chaos, vault);
    drive(&world, seed, steps, chaos, sweep_root(vault), vault, false, Names::Ordinary);
    // `ROUNDS` settle rounds after the workload, the watched entity printed
    // after each pass, so a record that goes stale during the settle can be
    // seen going stale.
    let rounds: usize = std::env::var("ROUNDS").unwrap_or("8".into()).parse().unwrap();
    for round in 0..rounds {
        for d in &world.devices {
            world.clock.advance_secs(20 * 60);
            let out = world.pass(d);
            if std::env::var("OPS").is_ok() {
                println!("  ROUND {round} {} plan={:?} exec={:?}", d.name, out.round.plan, out.exec);
            }
            trace(&world, &format!("round {round} after {}", d.name));
        }
    }
}

#[test]
#[ignore]
fn scratch_ghost_probe() {
    let seed: u64 = std::env::var("SEED").unwrap().parse().unwrap();
    let steps: usize = std::env::var("STEPS").unwrap_or("70".into()).parse().unwrap();
    let id: i64 = std::env::var("ENTITY").unwrap().parse().unwrap();
    let spec = platform_spec(&["mac", "pc", "disk"]);
    let refs: Vec<(&str, Platform)> = spec.iter().map(|(n, p)| (n.as_str(), *p)).collect();
    let world = sweep_world(seed, &refs, steps, true, Vault::None);
    let _ = std::panic::catch_unwind(std::panic::AssertUnwindSafe(|| {
        drive(&world, seed, steps, true, sweep_root(Vault::None), Vault::None, false, Names::Ordinary);
        world.settle();
    }));
    // Does the server still know this entity, and is it trashed?
    let out = world.server.action(
        "drive_stat",
        &serde_json::json!({
            "entities": [{ "entity_type": "file", "entity_id": id }], "urls": false
        }),
    );
    eprintln!("drive_stat({id}) => {out:?}");
    // And what did the change log ever say about it?
    let changes = world.server.action(
        "drive_changes",
        &serde_json::json!({ "since": 0, "limit": 5000 }),
    );
    if let Ok(v) = changes {
        let hits: Vec<String> = v["changes"].as_array().cloned().unwrap_or_default().iter()
            .filter(|c| c["entity_id"].as_i64() == Some(id))
            .map(|c| format!("{}:{}", c["change_id"], c["kind"]))
            .collect();
        eprintln!("changes for {id}: {hits:?}");
    }
}

/// The seed that proves a park does not fight another file for its name.
///
/// A park's path comes from an agreement the naming pass has just overruled, so
/// it can name a spot another entry now holds: on Windows the escaped spelling
/// of a reserved stem and the literal name of a different file land on the same
/// string, and the loser's path is the winner's file. Standing there is not the
/// loser's copy at all, and there is nothing of its own to give up.
///
/// Read as "this copy has work the server does not have" it produced a device
/// that never went quiet: the park stood down, naming derived it again on the
/// next pass, and around it went with an empty queue and nothing to show. Told
/// apart by asking who claims the path — the one question that separates a
/// stranger from an edit nobody has sent — it parks by record and leaves the
/// winner's file alone.
///
/// This seed passed before parking a materialized entry went through the park
/// operation, so it is that change's bill coming due rather than an old fault
/// the estate happened to reach. Green outright with file identity
/// (specs/drive_file_identity.md, commit 2): the chain oracle's Defect AH
/// pairing is gone.
#[test]
#[cfg_attr(windows, ignore = "a simulated Linux or Mac disk holding a drive-shaped name (a letter, then a colon): on a Windows host that name is a drive (jd-sim vfs tests, a_drive_shaped_name_is_a_drive_on_a_windows_host)")]
fn frozen_park_onto_a_strangers_name_seed() {
    let refs: [(&str, Platform); 3] = [
        ("mac", Platform::MacOs),
        ("pc", Platform::Windows),
        ("disk", Platform::Decomposing),
    ];
    workload_core(
        4_123_847,
        60,
        &refs,
        true,
        Vault::None,
        false,
        Names::WindowsHostile,
    );
}

/// The seed that proves a park stands down for work it is blocking.
///
/// A park gives up a local copy, and refuses while that copy holds bytes the
/// server has not got -- correctly, because trashing it would be the loss the
/// whole operation exists to avoid. It refused by RETRYING, and a retry is what
/// made the refusal permanent: an entity with an open op is skipped by the
/// round, and the round is what plans uploads. So the park waited for work its
/// own presence prevented anyone from doing, two thousand times, with the
/// device never once quiet and nothing said to the user.
///
/// A clean world reaches it: no chaos, no kills, two ordinary devices. What it
/// needs is a name clash whose loser is already materialized -- which only
/// became reachable when parking such an entry started going through the park
/// operation instead of a status flip -- and a local edit that has not been
/// sent yet when the park runs.
///
/// Standing down is not giving up. The clash is still there, so naming derives
/// the park again a pass later, by which time the entity is free, the upload
/// has run, and the copy on the disk is one the server holds.
///
/// Green on every oracle. The seed also carried finding C1 of
/// `specs/drive_sync_reset.md` WP1d -- a slot file the user kept in
/// `Private/Shared` published as a conflict copy in `Private`, beside the
/// entity a name-swap made the scan pair it with -- which the scan's reading
/// of a name trade as a trade (the reset's D2) closes.
#[test]
fn frozen_park_standing_down_seed() {
    let refs: [(&str, Platform); 2] = [("mac", Platform::MacOs), ("pc", Platform::Windows)];
    workload_core(3_072_116, 40, &refs, false, Vault::Shared, false, Names::Ordinary);
}

/// The seed that proves an encrypted file keeps its own name across a retry.
///
/// The defect: `move_remote` asks the server where the file ended up -- which
/// it only does on a RETRY -- and records the answer whole. For an encrypted
/// file the server's answer contains no name, only the placeholder
/// `enc-{content id}` it stores for the life of the file, so the agreement
/// ended up holding the placeholder. `local_placement` prefers the agreement,
/// so from then on the user's file was CALLED `enc-...`: a later download
/// landed under that name, the scan met a file no entry knew, and the engine
/// offered it back to the server as a brand new file whose real name was
/// another file's placeholder -- the one name the vault exists to keep secret,
/// stored in the clear. `assert_the_server_was_never_told_a_real_name` catches
/// it, one remove from the cause.
///
/// Frozen rather than hand-built, and not for want of trying. Three scenarios
/// were written and all three passed with the fix in and out, because none of
/// them could get `move_remote` to run with an attempt already behind it:
/// losing the answer to the rename lets the next change poll absorb it and the
/// op never re-runs; refusing it before the server sees it does not leave a
/// retry either; and a blanket server error fails the change poll at the top of
/// the pass, so the rename is never attempted at all and the attempt counter
/// stays where it was. The aimed fault this needs -- one operation retried
/// while everything around it succeeds -- is the state a long hostile run
/// reaches by accident and a scenario cannot yet ask for.
///
/// Fails on every run before the fix and passes on every run after; the
/// placeholder differs run to run because sealing draws a fresh nonce, so the
/// name in the failure is not stable but the failure is.
#[test]
fn frozen_vault_placeholder_seed() {
    let refs: [(&str, Platform); 3] = [
        ("mac", Platform::MacOs),
        ("pc", Platform::Windows),
        ("disk", Platform::Decomposing),
    ];
    workload_core(1_073_449, 40, &refs, true, Vault::Shared, false, Names::Ordinary);
}

/// The seed that found a download destroying an unsynced local file.
///
/// `move_local` recorded the fingerprint of the file standing at the
/// destination while leaving `synced_content` describing an older one. The
/// record then said "unchanged, and its content is X" about bytes that were
/// neither -- and the download guard, which compares only fingerprints, was
/// handed a reference that matched by construction. It overwrote seven bytes
/// nothing had ever uploaded, and the no-loss oracle found them nowhere.
///
/// Frozen with the arm's exact shape rather than left in the sweep, because it
/// is the only reproduction there is. What cannot be staged from outside is the
/// LYING RECORD -- not the state around it. The scan is honest throughout: in
/// the fatal pass it refused the cached hash, read the real bytes and reported
/// them correctly. Its honesty about the disk simply does not constrain what an
/// operation writes into the record later in the same pass.
///
/// The obvious ingredients were tried and do NOT reproduce it. Staging an
/// untracked file of the user's at the name a rename is about to claim, with
/// the rename and an edit arriving together, ends correctly: `make_room` moves
/// the stranger aside as a conflict copy and both files survive, with the fixes
/// off as well as on. So an occupied destination is not the missing ingredient.
///
/// What this seed has instead is an entry whose OWN local file had already been
/// replaced -- a different inode, holding bytes nothing had uploaded -- while
/// `synced_content` still described the file before it. Its op history runs
/// through a `preserve_local_as` to get there. `move_local` then stamped a
/// fresh fingerprint over that stale content half, and a record that had been
/// merely out of date became one that actively asserted agreement. Nobody has
/// yet staged that by hand; if someone does, this seed can go.
///
/// It fails on the old code with either fix reverted, and both fixes stop it
/// independently: the one that refuses to record a fingerprint about bytes it
/// has not read, and the commit-time content check behind it.
#[test]
fn frozen_stale_agreement_seed() {
    let refs: [(&str, Platform); 3] = [
        ("a", Platform::Linux),
        ("b", Platform::Linux),
        ("c", Platform::Linux),
    ];
    workload_core(2_024_110, 90, &refs, false, Vault::None, false, Names::Ordinary);
}

/// Seeds that found the contested-name loop, frozen so it cannot come back.
///
/// An identity minted for an untracked file, refused the name it wants,
/// dropped as pointless, and minted again by the next scan -- silently,
/// raising no issue, for ever.
///
/// The refusal was read as the file having vanished, and a provisional identity
/// for a vanished file is deleted. But the file was still there: it was the
/// NAME that was taken, which is a naming question, and deleting the identity
/// is what stopped naming from ever getting to answer it.
///
/// Pinned with explicit platforms rather than the sweep's environment
/// variables, because the mix is what puts two records and one disk slot in the
/// same neighbourhood, and a different mix reproduces a different world.
///
/// Seed 111120 pins a second thing, found later and by a different oracle: a
/// materialized entry parked by a change of status alone, leaving its file
/// standing on the disk under the conflict-copy name an arriving twin moved it
/// aside to. Nothing owned it afterwards, every pass re-reported the same
/// unactioned local move, and the run still called itself quiet. It takes
/// `assert_no_disk_file_is_unclaimed` to see it -- convergence excuses declined
/// content by hash and drops that hash from the disk side too.
#[test]
fn frozen_contested_name_loop_seeds() {
    let refs: [(&str, Platform); 3] = [
        ("mac", Platform::MacOs),
        ("pc", Platform::Windows),
        ("disk", Platform::Decomposing),
    ];
    // 111740 joined the poisoned list on 2026-09-13 with WP3 change 2: the
    // round no longer downloads under a folder the user has just deleted
    // (first divergence: two downloads under two trashed folders withheld on
    // disk's pass 7), the chaos name-swapper then fires at different moments,
    // and one of its swaps meets scan rule 1 (file 913 holds both sides of a
    // chaos pair). Swap-off green on the engine before and after the change:
    // AH residue, not a fault of the change. Green outright since the reset's
    // T1 (2026-09-23): the pair is a trade with a download the user saved
    // over as it landed. Scan rule 1 reading that slot as not at home closes
    // it alone; make_room's file owner following the aside closes it too, but
    // only with the upload keeping its owed move (each measured with the
    // others switched off).
    // 111201 and 111120 green outright with file identity
    // (specs/drive_file_identity.md, commit 2): the scan follows each file by
    // its own identity, and the name trades that poisoned them read as moves.
    for (seed, poisoned_by_ah) in [(111_740u64, false), (111_201, false), (111_120, false)] {
        let run = || {
            workload_core(seed, 70, &refs, true, Vault::None, false, Names::Ordinary);
        };
        if poisoned_by_ah {
            red_only_on_the_chain_oracle(run);
        } else {
            run();
        }
    }
}

/// A frozen seed is green on everything but Defect AI's oracle, and says so.
///
/// The chain oracle (`assert_no_entity_holds_both_sides_of_a_swap`) landed
/// on 2026-09-12 against an engine that still has Defect AH, whose fix has an
/// owner decision pending (`specs/drive_sync_reset.md`, Open). Every chaos
/// seed that swaps names is poisoned by it, the frozen seeds included, and
/// each of them pins something ELSE that must stay green. So a frozen chaos
/// seed is required to fire exactly that one oracle and no other: any second
/// name in the list is the regression the pin exists for, and the chain
/// oracle going quiet is AH fixed -- at which point this wrapper comes off
/// and the seed is green outright. Not an exclusion list: the expectation is
/// asserted both ways.
fn red_only_on_the_chain_oracle(run: impl FnOnce() + std::panic::UnwindSafe) {
    red_only_on(
        &["no_entity_holds_both_sides_of_a_swap"],
        "the chain oracle did not fire on a frozen chaos seed: Defect AH is fixed, \
         remove red_only_on_the_chain_oracle from this pin",
        run,
    );
}

/// A frozen seed never fires these oracles, whatever else it does: the pin is
/// the invariant, not the rest of the world's verdict.
fn never_fires(invariant: &[&str], run: impl FnOnce() + std::panic::UnwindSafe) {
    if let Err(e) = std::panic::catch_unwind(run) {
        let why = e
            .downcast_ref::<String>()
            .cloned()
            .or_else(|| e.downcast_ref::<&str>().map(|s| s.to_string()))
            .unwrap_or_default();
        let fired = why
            .split_once("fired [")
            .map(|(_, rest)| rest.split(']').next().unwrap_or_default().to_string())
            .unwrap_or_default();
        for name in invariant {
            assert!(!fired.split(", ").any(|f| f == *name), "{name} fired on a frozen seed: {why}");
        }
        assert!(why.contains("oracle(s) fired"), "the seed failed before its oracles ran: {why}");
    }
}

/// kill2 75110 with the name swapper off -- the world the reset's C8 was found
/// in, pinned as a witness of that world, not of the shape: the user trades
/// the vault's ring name with a plain ring's, the kills lose the trade's ops,
/// the server has already taken the vault's rename, and the user then rotates
/// the other two rings. Two records came to resolve to one path holding a
/// third folder's directory with both of their own directories known to
/// stand elsewhere; the scan kept one and dropped the other -- the vault --
/// which read as deleted, was re-created empty, and had its real directory
/// minted plain with the sealed file inside sent up in the clear. The
/// invariant is all that is asserted: nothing sealed reaches the server in
/// the clear, and nothing in the vault is readable there. A constructed pin
/// for the shape itself is still owed (see the reset spec).
#[test]
fn frozen_vault_dropped_from_a_shared_path_seed() {
    never_fires(&["sealed_never_in_the_clear", "vault_unreadable"], || {
        workload_core_with(
            75_110,
            30,
            &[("mac", Platform::MacOs), ("pc", Platform::Windows)],
            true,
            Vault::FolderRings,
            true,
            Names::Ordinary,
            Swaps::Off,
        );
    });
}

/// plat3 75400 with swaps on -- the world the reset's C8b-4 was found in,
/// pinned as a witness of that world: the vault claims its own directory from
/// a path the map gave a plain ring, and that ring is no longer read as
/// present at the path it lost. Left there, it stood beside the vault on one
/// path and a file of the user's ended in a folder the user never put it in.
/// The invariant is all that is asserted.
#[test]
fn frozen_holder_gives_up_the_path_it_lost_seed() {
    never_fires(&["every_file_in_a_folder_the_user_put_it_in"], || {
        workload_core_with(
            75_400,
            40,
            &[("mac", Platform::MacOs), ("pc", Platform::Windows), ("disk", Platform::Decomposing)],
            true,
            Vault::FolderRings,
            false,
            Names::Ordinary,
            Swaps::On,
        );
    });
}

/// A frozen seed is red on exactly these oracles and no other, asserted both
/// ways: a name missing from the list is the regression the seed pins, and
/// the list going quiet is the named finding fixed, at which point the
/// wrapper comes off. `on_green` says which finding that would be.
fn red_only_on(expected: &[&str], on_green: &str, run: impl FnOnce() + std::panic::UnwindSafe) {
    let why = match std::panic::catch_unwind(run) {
        Ok(()) => panic!("{on_green}"),
        Err(e) => e
            .downcast_ref::<String>()
            .cloned()
            .or_else(|| e.downcast_ref::<&str>().map(|s| s.to_string()))
            .unwrap_or_default(),
    };
    let wanted = format!("{} oracle(s) fired [{}]", expected.len(), expected.join(", "));
    assert!(
        why.contains(&wanted),
        "a frozen seed fired something other than [{}]: {why}",
        expected.join(", ")
    );
}

/// The sealed-name check counts only names the user chose. Two devices save
/// the same name at the top and in the vault, and the engine gives the loser
/// the same conflict name in both places. The user then edits the copy in the
/// vault: saving over a file names nothing, and the plain file at the top
/// bearing the same engine-made name is not a sealed name reaching the server
/// (plat3 75429; `specs/drive_file_ownership.md`, found by the sweep).
#[test]
fn the_sealed_name_check_counts_only_names_the_user_chose() {
    let seed = 9_999;
    let vault = jd_sim::SimVault::new(seed);
    let mut world = World::of(seed, &[("laptop", Platform::Linux), ("desktop", Platform::Linux)]);
    world.give_vault("laptop", &vault);
    world.give_vault("desktop", &vault);
    world.server.set_vault_public_key(1, &vault.public_key_b64);
    world.server.seed_encrypted_folder(None, "Private");
    assert!(world.settle().is_some());
    for (d, n) in [("laptop", 1), ("desktop", 2)] {
        world.device(d).fs.user_write("c.txt", format!("top, from {d}").as_bytes());
        world.device(d).fs.user_write("Private/c.txt", format!("sealed, from {d} {n}").as_bytes());
    }
    assert!(world.settle().is_some());
    let laptop = world.device("laptop");
    let copies: Vec<String> = jd_sim::scenario::disk_tree(laptop)
        .into_keys()
        .filter(|p| p.starts_with("Private/c (conflicted copy"))
        .collect();
    assert_eq!(copies.len(), 1, "construction: one conflict copy in the vault: {:?}", jd_sim::scenario::disk_tree(laptop));
    let top = copies[0].trim_start_matches("Private/").to_string();
    assert!(jd_sim::scenario::disk_tree(laptop).contains_key(&top), "construction: the same engine-made name at the top: {top}");
    laptop.fs.user_write(&copies[0], b"an edit to the sealed conflict copy");
    assert!(world.settle().is_some());
    assert_sealed_content_never_reached_the_clear(&world, seed);
}

/// Neither does a save at the name the engine is landing a download on, a
/// safe save renamed over a file already there, a move that keeps a file's
/// name, or a folder carrying it: the engine-made conflict name inside the
/// vault stays the engine's, and the plain file at the top bearing it is not
/// a sealed name reaching the server (plat3 75442, 75443). A name the user
/// does give a sealed file is still counted: the same name then standing in
/// the clear on the server is reported.
#[test]
fn the_sealed_name_check_counts_no_name_the_engine_gave() {
    for case in ["landing save", "safe save", "moved", "folder carried", "named by the user"] {
        let seed = 9_995;
        let vault = jd_sim::SimVault::new(seed);
        let mut world = World::of(seed, &[("laptop", Platform::Linux), ("desktop", Platform::Linux)]);
        world.give_vault("laptop", &vault);
        world.give_vault("desktop", &vault);
        world.server.set_vault_public_key(1, &vault.public_key_b64);
        world.server.seed_encrypted_folder(None, "Private");
        assert!(world.settle().is_some());
        for (d, n) in [("laptop", 1), ("desktop", 2)] {
            world.device(d).fs.user_write("c.txt", format!("top, from {d}").as_bytes());
            world.device(d).fs.user_write("Private/c.txt", format!("sealed, from {d} {n}").as_bytes());
        }
        assert!(world.settle().is_some());
        let laptop = world.device("laptop");
        let copies: Vec<String> = jd_sim::scenario::disk_tree(laptop)
            .into_keys()
            .filter(|p| p.starts_with("Private/c (conflicted copy"))
            .collect();
        assert_eq!(copies.len(), 1, "{case}: construction: one conflict copy in the vault");
        let copy = copies[0].clone();
        let name = copy.trim_start_matches("Private/").to_string();
        assert!(jd_sim::scenario::disk_tree(laptop).contains_key(&name), "{case}: construction: the same engine-made name at the top");
        match case {
            "landing save" => {
                laptop.fs.user_remove(&copy);
                laptop.fs.user_write_at_the_engines_name(&copy, b"saved where a download landed");
            }
            "safe save" => {
                laptop.fs.user_write("Private/c.tmp", b"saved through a temporary");
                laptop.fs.user_rename("Private/c.tmp", &copy);
            }
            "moved" => {
                laptop.fs.user_mkdir("Private/sub");
                laptop.fs.user_rename(&copy, &format!("Private/sub/{name}"));
            }
            "folder carried" => {
                laptop.fs.user_mkdir("Private/sub");
                laptop.fs.user_rename(&copy, &format!("Private/sub/{name}"));
                assert!(world.settle().is_some());
                laptop.fs.user_rename("Private/sub", "Private/sub2");
            }
            _ => {
                laptop.fs.user_rename(&copy, "Private/my own name.txt");
                world.pass(laptop);
                world.server.seed_file(None, "my own name.txt", b"the name, in the clear");
            }
        }
        assert!(world.settle().is_some(), "{case}: never settled");
        let fired = std::panic::catch_unwind(std::panic::AssertUnwindSafe(|| {
            assert_sealed_content_never_reached_the_clear(&world, seed)
        }))
        .is_err();
        assert_eq!(fired, case == "named by the user", "{case}: the sealed-name check fired = {fired}");
    }
}

/// A file saved in a vault and moved out before the engine ever looked is a
/// plain file to every engine: nothing on any device saw it sealed or held a
/// record placing it in the vault. It goes up plain, as the user's last act
/// asked, and the sealed oracle does not call that a leak (owner decision Q4,
/// `specs/drive_weak_volume_identity.md`). Births shown and hidden.
#[test]
fn a_file_no_engine_saw_in_a_vault_is_not_counted_sealed() {
    for births in [true, false] {
        let seed = 9_997;
        let vault = jd_sim::SimVault::new(seed);
        let mut world = World::of(seed, &[("laptop", Platform::Linux)]);
        world.give_vault("laptop", &vault);
        world.server.set_vault_public_key(1, &vault.public_key_b64);
        world.server.seed_encrypted_folder(None, "Private");
        world.device("laptop").fs.hide_births(!births);
        assert!(world.settle().is_some());
        let laptop = world.device("laptop");
        laptop.fs.user_write("Private/quick.txt", b"saved in the vault, dragged out at once");
        laptop.fs.user_rename("Private/quick.txt", "quick.txt");
        assert!(world.settle().is_some());
        let sha = jd_sim::sha256_hex(b"saved in the vault, dragged out at once");
        assert!(
            world.server.all_versions().iter().any(|v| v.sha256 == sha),
            "construction: the body went up plain (births shown: {births})"
        );
        assert_sealed_content_never_reached_the_clear(&world, seed);
    }
}

/// The other half: once a scan that completed saw the file in the vault, or
/// a record placed it there, it is sealed for good, and a later upload of it
/// in the clear is a leak the oracle reports. Births shown and hidden.
#[test]
fn a_file_an_engine_saw_in_a_vault_stays_counted_sealed() {
    for births in [true, false] {
        let seed = 9_996;
        let vault = jd_sim::SimVault::new(seed);
        let mut world = World::of(seed, &[("laptop", Platform::Linux)]);
        world.give_vault("laptop", &vault);
        world.server.set_vault_public_key(1, &vault.public_key_b64);
        world.server.seed_encrypted_folder(None, "Private");
        world.device("laptop").fs.hide_births(!births);
        assert!(world.settle().is_some());
        let laptop = world.device("laptop");
        laptop.fs.user_write("Private/seen.txt", b"saved in the vault and seen there");
        world.pass(laptop);
        let sha = jd_sim::sha256_hex(b"saved in the vault and seen there");
        assert!(laptop.fs.sealed_known().0.contains_key(&sha), "a completed scan saw it sealed (births shown: {births})");
        let (bodies, _) = laptop.fs.sealed_known();
        assert!(!bodies.contains_key(&jd_sim::sha256_hex(b"never written")), "and nothing it never saw");
    }
}

/// What stands at a sealed record's vault path counts as held by the record
/// only where it could hold it: its own file, or, with no own file bound, an
/// established record's. A record for a download still to come holds nothing
/// there, and bytes the user saved at its path and carried out before a scan
/// were never in a vault on any engine's reading (kill2 75312). A file at the
/// path that is not the record's own is not its either; its own file is
/// counted where it stands.
#[test]
fn a_sealed_record_counts_only_what_it_could_hold_at_its_path() {
    let seed = 9_995;
    let vault = jd_sim::SimVault::new(seed);
    let mut world = World::of(seed, &[("laptop", Platform::Linux)]);
    world.give_vault("laptop", &vault);
    world.server.set_vault_public_key(1, &vault.public_key_b64);
    world.server.seed_encrypted_folder(None, "Private");
    assert!(world.settle().is_some());
    let laptop = world.device("laptop");
    laptop.fs.user_write("Private/base.txt", b"an established sealed file");
    assert!(world.settle().is_some());
    let base = laptop
        .store
        .every_entry()
        .unwrap()
        .into_iter()
        .find(|e| e.remote.name == "base.txt" && e.is_encrypted && e.synced_content.is_some())
        .expect("construction: an established sealed record");
    laptop.fs.user_write("elsewhere.txt", b"d's own file, outside");
    let identity = |p: &str| jd_vfs::FileIdentity {
        file_id: laptop.fs.file_id_of(p).unwrap(),
        birth_ns: laptop.fs.file_birth_of(p).unwrap_or(1),
    };
    for (n, name) in ["a.txt", "b.txt", "c.txt", "d.txt"].into_iter().enumerate() {
        laptop.fs.user_write(&format!("Private/{name}"), format!("saved at {name}").as_bytes());
        let mut e = base.clone();
        e.id = jd_core::model::EntityId::file(990_001 + n as i64);
        e.remote.name = name.into();
        e.synced_placement = Some(e.remote.clone());
        e.last_seen_sha = None;
        match name {
            // A download still to come: no agreement, no own file.
            "a.txt" => {
                e.synced_content = None;
                e.synced_remote_content = None;
                e.synced_fingerprint = None;
                e.own_file = None;
                e.status = jd_core::model::LocalStatus::PendingDownload;
            }
            // Established, no own file bound: the scan finds it by its path.
            "b.txt" => e.own_file = None,
            "c.txt" => e.own_file = Some(identity("Private/c.txt")),
            _ => e.own_file = Some(identity("elsewhere.txt")),
        }
        laptop.store.put_entry(&e).unwrap();
    }
    let counted: std::collections::BTreeSet<String> =
        jd_sim::scenario::recorded_in_a_vault(laptop, 1, 2).into_iter().map(|(h, _, _)| h).collect();
    let body = |name: &str| jd_sim::sha256_hex(format!("saved at {name}").as_bytes());
    assert!(!counted.contains(&body("a.txt")), "a record that never held a file counted what stands at its path");
    assert!(counted.contains(&body("b.txt")), "an established record with no own file stopped counting its path");
    assert!(counted.contains(&body("c.txt")), "a record's own file at its path is not counted");
    assert!(!counted.contains(&body("d.txt")), "a file at the path that is not the record's own was counted");
    assert!(
        counted.contains(&jd_sim::sha256_hex(b"d's own file, outside")),
        "the record's own file is not counted where it stands"
    );
}

/// Kill2 75312: bytes the user saved at the vault path of a record whose
/// download was still to come, after the walk, and traded out to a plain
/// folder before the next one, went up plain. No engine saw them in a vault
/// and no record held them, so the upload is the user's last act (Q4), and
/// every oracle is quiet.
#[test]
fn frozen_bytes_no_engine_saw_in_a_vault_go_up_plain_seed() {
    workload_core_with(75_312, 30, &[("mac", Platform::MacOs), ("pc", Platform::Windows)], true, Vault::FolderRings, true, Names::Ordinary, Swaps::On);
}

/// The same engine-made name at the top and in the vault, and a swap in the
/// vault trades the conflict copy's name with another sealed file's. A swap
/// gives no name -- both were given before -- so the plain file at the top
/// bearing the engine's name is still not a sealed name reaching the server
/// (kill2 75108, 75127; `specs/drive_file_ownership.md`, found by the sweep).
#[test]
fn the_sealed_name_check_counts_no_name_a_swap_traded() {
    let seed = 9_998;
    let vault = jd_sim::SimVault::new(seed);
    let mut world = World::of(seed, &[("laptop", Platform::Linux), ("desktop", Platform::Linux)]);
    world.give_vault("laptop", &vault);
    world.give_vault("desktop", &vault);
    world.server.set_vault_public_key(1, &vault.public_key_b64);
    world.server.seed_encrypted_folder(None, "Private");
    assert!(world.settle().is_some());
    for (d, n) in [("laptop", 1), ("desktop", 2)] {
        world.device(d).fs.user_write("c.txt", format!("top, from {d}").as_bytes());
        world.device(d).fs.user_write("Private/c.txt", format!("sealed, from {d} {n}").as_bytes());
    }
    assert!(world.settle().is_some());
    let laptop = world.device("laptop");
    let copies: Vec<String> = jd_sim::scenario::disk_tree(laptop)
        .into_keys()
        .filter(|p| p.starts_with("Private/c (conflicted copy"))
        .collect();
    assert_eq!(copies.len(), 1, "construction: one conflict copy in the vault: {:?}", jd_sim::scenario::disk_tree(laptop));
    let top = copies[0].trim_start_matches("Private/").to_string();
    assert!(jd_sim::scenario::disk_tree(laptop).contains_key(&top), "construction: the same engine-made name at the top: {top}");
    world.swap_names_by_chaos("laptop", &copies[0], "Private/c.txt");
    assert!(world.settle().is_some());
    assert_sealed_content_never_reached_the_clear(&world, seed);
}

/// kill2 75127 with swaps on: a plain file carried into a vault is replaced
/// by its claimant, and while its plain source waited to be trashed a file
/// saved where a download was landing, under the source's old name, was
/// folded into the source by the name merge and sent as its version. One
/// file's history then held the other's bytes. Witness of that world; the
/// invariant is all that is asserted (`specs/drive_file_ownership.md`, E1a).
#[test]
fn frozen_a_converting_source_takes_no_merged_file_seed() {
    never_fires(&["no_entity_holds_both_sides_of_a_swap"], || {
        workload_core_with(
            75_127,
            30,
            &[("mac", Platform::MacOs), ("pc", Platform::Windows)],
            true,
            Vault::FolderRings,
            true,
            Names::Ordinary,
            Swaps::On,
        );
    });
}

/// plain2 75268 on a macOS FAT32 stick: a file saved while a download was
/// landing got a record of its own; a swap carried it onto another record's
/// path, and the landed download at its old name let the name merge fold its
/// record into that download's record, whose bytes stood there -- the saved
/// file was left with no record and read as the other record's edit. The
/// merge now needs the file at the name to be both records' (layer 1,
/// `specs/drive_weak_volume_identity.md`). The invariant is all that is
/// asserted.
#[test]
fn frozen_a_merge_needs_both_records_bytes_on_a_stick_seed() {
    FAT_DISK_HERE.with(|m| m.set(Some(jd_sim::FileIds::DataCluster)));
    never_fires(&["no_entity_holds_both_sides_of_a_swap"], || {
        workload_core_with(
            75_268,
            30,
            &[("laptop", Platform::Linux), ("desktop", Platform::Linux)],
            true,
            Vault::None,
            false,
            Names::Ordinary,
            Swaps::On,
        );
    });
    FAT_DISK_HERE.with(|m| m.set(None));
}

/// hostile2 74424 with swaps on: two devices rotate the three rings in
/// opposite directions under net faults. The vault lost a name contest while
/// its directory stood at another ring's name, the park disowned it, and its
/// directory was minted as a new plain folder with a sealed file inside
/// (Defect AF's family); and the path map read the vault for a plain folder
/// whose directory had only been renamed, converting a plain file into it.
/// Witness of that world; the invariants are all that is asserted.
#[test]
fn frozen_rings_rotated_both_ways_seed() {
    never_fires(&["sealed_never_in_the_clear", "every_file_in_a_folder_the_user_put_it_in"], || {
        workload_core_with(
            74_424,
            30,
            &[("laptop", Platform::Linux), ("desktop", Platform::Linux)],
            true,
            Vault::FolderRings,
            false,
            Names::Ordinary,
            Swaps::On,
        );
    });
}

/// kill2 75110 with the name swapper off: the plain ring folder and the vault
/// both still named ring-1 in their records while the server's trade was in
/// flight, the user swapped ring-1 and ring-3, and both records were evicted
/// from ring-1. With no holder at ring-1 the ring walk never closed: the plain
/// folder was read as deleted and trashed with its files inside, which the
/// path map (reading each directory by its identity) had correctly left in
/// it. Read as a chain by identity, each folder lands where its directory
/// stands. The invariant is all that is asserted.
#[test]
fn frozen_a_swap_through_a_path_both_its_records_left_resolves_seed() {
    never_fires(&["every_file_in_a_folder_the_user_put_it_in"], || {
        workload_core_with(
            75_110,
            30,
            &[("mac", Platform::MacOs), ("pc", Platform::Windows)],
            true,
            Vault::FolderRings,
            true,
            Names::Ordinary,
            Swaps::Off,
        );
    });
}

/// kill2 75123 with the name swapper off: an open chain, not a ring. The
/// server had moved one plain ring folder away, so its record still named the
/// vault's path and was evicted from it; its directory stood at the second
/// plain folder's path, and that folder's directory at a name no record held.
/// The end of the chain waited for the member moving into its old path, the
/// member could not be placed until the end left, and the folder was read as
/// gone: the server's trade ended in a conflict-named copy. The chain is now
/// read by identity, its end corroborated by its own files. The invariant is
/// all that is asserted.
#[test]
fn frozen_an_open_chain_of_folder_moves_resolves_seed() {
    never_fires(&["every_file_in_a_folder_the_user_put_it_in"], || {
        workload_core_with(
            75_123,
            30,
            &[("mac", Platform::MacOs), ("pc", Platform::Windows)],
            true,
            Vault::FolderRings,
            true,
            Names::Ordinary,
            Swaps::Off,
        );
    });
}

/// kill2 75100: the vault and a plain ring folder traded names after the plain
/// folder's files had moved out, so the vault's old path held a directory with
/// nothing known in it -- displaced, not contested -- and the ring walk, over
/// contested paths only, never closed. Both read as present, and the path
/// map, reading each directory by its identity, filed the plain folder's new
/// files into the vault's record and back until one went up in the clear. The
/// walk now includes displaced paths. The invariants are all that is asserted.
#[test]
fn frozen_a_ring_closes_through_a_displaced_path_seed() {
    never_fires(&["every_file_in_a_folder_the_user_put_it_in", "sealed_never_in_the_clear"], || {
        workload_core_with(
            75_100,
            30,
            &[("mac", Platform::MacOs), ("pc", Platform::Windows)],
            true,
            Vault::FolderRings,
            true,
            Names::Ordinary,
            Swaps::On,
        );
    });
}

/// hostile2 74414: the vault was parked under a scratch local name because
/// its directory stood elsewhere (WP2's row 4), and its directory then came
/// back to its own agreed name. No move was left to report, the scratch name
/// was never cleared, and the park was retried every pass for ever. Settling
/// is all that is asserted.
#[test]
fn frozen_a_park_lifts_when_its_directory_comes_home_seed() {
    never_fires(&[], || {
        workload_core_with(
            74_414,
            30,
            &[("laptop", Platform::Linux), ("desktop", Platform::Linux)],
            true,
            Vault::FolderRings,
            false,
            Names::Ordinary,
            Swaps::On,
        );
    });
}

/// hostile2 74403 on a Linux FAT stick: a sealed file held outside its vault
/// was set aside for a download landing on its path, and nothing followed it
/// to the aside -- the folder was asked for by a directory id the volume does
/// not have, and the file was minted as a new plain file and sent in the
/// clear. The invariant is all that is asserted.
#[test]
fn frozen_a_held_file_set_aside_on_a_stick_stays_held_seed() {
    FAT_DISK_HERE.with(|m| m.set(Some(jd_sim::FileIds::MountSession)));
    never_fires(&["sealed_never_in_the_clear"], || {
        workload_core_with(
            74_403,
            30,
            &[("laptop", Platform::Linux), ("desktop", Platform::Linux)],
            true,
            Vault::FolderRings,
            false,
            Names::Ordinary,
            Swaps::On,
        );
    });
    FAT_DISK_HERE.with(|m| m.set(None));
}

/// hostile2 74418 with births hidden: the vault is parked on the weak disk,
/// the user saves a file into it under the name a sealed file of the server's
/// holds there, and moves that sealed file into the other parked vault. Left
/// where it was, the moved file's record contested the name with the saved
/// file -- a rename and a park that could never land, retried for ever -- and
/// the moved file stood unclaimed in the other vault's folder. It now follows
/// its file within the park. Settling, with every oracle quiet, is asserted.
#[test]
fn frozen_a_file_moved_between_parked_vaults_is_followed_seed() {
    BIRTHS_HIDDEN_HERE.with(|b| b.set(true));
    let run = std::panic::catch_unwind(|| {
        workload_core_with(
            74_418,
            30,
            &[("laptop", Platform::Linux), ("desktop", Platform::Linux)],
            true,
            Vault::FolderRings,
            false,
            Names::Ordinary,
            Swaps::On,
        );
    });
    BIRTHS_HIDDEN_HERE.with(|b| b.set(false));
    if let Err(e) = run {
        std::panic::resume_unwind(e);
    }
}

/// kill2 75129 with births hidden: a sealed file held outside its vault in a
/// plain folder another device deleted. The folder's subtree, read by the
/// server's parents, did not list the held record, which was left naming a
/// forgotten folder -- out of every scan -- while a trade carried its file
/// onto a plain record's path, and its sealed bytes went up as that record's
/// version. The invariants are all that is asserted.
#[test]
fn frozen_a_held_file_outlives_the_plain_folder_it_was_held_in_seed() {
    BIRTHS_HIDDEN_HERE.with(|b| b.set(true));
    never_fires(&["sealed_never_in_the_clear", "no_entity_holds_both_sides_of_a_swap"], || {
        workload_core_with(
            75_129,
            30,
            &[("mac", Platform::MacOs), ("pc", Platform::Windows)],
            true,
            Vault::FolderRings,
            true,
            Names::Ordinary,
            Swaps::On,
        );
    });
    BIRTHS_HIDDEN_HERE.with(|b| b.set(false));
}

/// hostile2 74400 on a Linux FAT stick: the user traded the vault's ring name
/// with a plain ring's in the same breath as the disk was first read weak. The
/// park came after that pass's folder reading, which read the rotation by
/// name -- the plain folder's directory as the vault, the vault's sealed file
/// as carried into a plain folder -- and a plain file later traded into the
/// vault's directory put the vault file's name on the server. Parked before
/// the folders are read, the vault is followed by its sealed file's bytes.
#[test]
fn frozen_a_vault_renamed_as_the_disk_turns_weak_is_followed_seed() {
    FAT_DISK_HERE.with(|m| m.set(Some(jd_sim::FileIds::MountSession)));
    never_fires(&["sealed_never_in_the_clear"], || {
        workload_core_with(
            74_400,
            30,
            &[("laptop", Platform::Linux), ("desktop", Platform::Linux)],
            true,
            Vault::FolderRings,
            false,
            Names::Ordinary,
            Swaps::On,
        );
    });
    FAT_DISK_HERE.with(|m| m.set(None));
}

/// clean2 74001 with births hidden: the vault is parked on the weak disk and
/// the user rotates the ring names, carrying the vault's directory to a plain
/// ring's name. The park did not follow it: the directory and the sealed file
/// in it stood on the disk with no record claiming them. The parked vault now
/// follows its directory, the local placement only. Every oracle quiet is
/// asserted.
#[test]
fn frozen_a_parked_vault_follows_its_directory_on_a_weak_disk_seed() {
    BIRTHS_HIDDEN_HERE.with(|b| b.set(true));
    let run = std::panic::catch_unwind(|| {
        workload_core_with(
            74_001,
            40,
            &[("laptop", Platform::Linux), ("desktop", Platform::Linux)],
            false,
            Vault::FolderRings,
            false,
            Names::Ordinary,
            Swaps::On,
        );
    });
    BIRTHS_HIDDEN_HERE.with(|b| b.set(false));
    if let Err(e) = run {
        std::panic::resume_unwind(e);
    }
}

/// hostile2 74418 on a Linux FAT stick: a sealed file of the server's moved
/// into the other parked vault, and a file saved into the first park under
/// its name. Naming judged the two under the park -- a park of the sealed
/// file that could never land, retried for ever. Nothing under a park is
/// judged. Settling, with every oracle quiet, is asserted.
#[test]
fn frozen_nothing_under_a_parked_vault_is_judged_on_a_stick_seed() {
    FAT_DISK_HERE.with(|m| m.set(Some(jd_sim::FileIds::MountSession)));
    let run = std::panic::catch_unwind(|| {
        workload_core_with(
            74_418,
            30,
            &[("laptop", Platform::Linux), ("desktop", Platform::Linux)],
            true,
            Vault::FolderRings,
            false,
            Names::Ordinary,
            Swaps::On,
        );
    });
    FAT_DISK_HERE.with(|m| m.set(None));
    if let Err(e) = run {
        std::panic::resume_unwind(e);
    }
}

/// plain2 75298 on a Linux FAT stick: two files traded names, and each side's
/// bytes also stood as another record's copy, so the bytes named neither and
/// each read as the other's edit. Within a mount the stick's ids break the
/// tie. The invariant is all that is asserted.
#[test]
fn frozen_a_copy_swap_on_a_linux_stick_is_told_apart_by_id_seed() {
    FAT_DISK_HERE.with(|m| m.set(Some(jd_sim::FileIds::MountSession)));
    never_fires(&["no_entity_holds_both_sides_of_a_swap"], || {
        workload_core_with(
            75_298,
            30,
            &[("laptop", Platform::Linux), ("desktop", Platform::Linux)],
            true,
            Vault::None,
            false,
            Names::Ordinary,
            Swaps::On,
        );
    });
    FAT_DISK_HERE.with(|m| m.set(None));
}

/// The same world on a macOS FAT32 stick, whose ids (a file's first cluster)
/// survive renames and remounts.
#[test]
fn frozen_a_copy_swap_on_a_mac_stick_is_told_apart_by_id_seed() {
    FAT_DISK_HERE.with(|m| m.set(Some(jd_sim::FileIds::DataCluster)));
    never_fires(&["no_entity_holds_both_sides_of_a_swap"], || {
        workload_core_with(
            75_298,
            30,
            &[("laptop", Platform::Linux), ("desktop", Platform::Linux)],
            true,
            Vault::None,
            false,
            Names::Ordinary,
            Swaps::On,
        );
    });
    FAT_DISK_HERE.with(|m| m.set(None));
}

/// kill2 75105 on a macOS FAT32 stick: the parked vault's only sealed file was
/// traded out and its directory then traded names with a plain ring, so its
/// contents named no directory. Its directory's recorded id does -- and a
/// power cycle between the two does not void a durable id. Read as plain, a
/// file the trade put there under the vault file's name went up with it. The
/// invariant is all that is asserted.
#[test]
fn frozen_a_parked_vault_is_followed_by_its_directory_id_seed() {
    FAT_DISK_HERE.with(|m| m.set(Some(jd_sim::FileIds::DataCluster)));
    never_fires(&["sealed_never_in_the_clear"], || {
        workload_core_with(
            75_105,
            30,
            &[("mac", Platform::MacOs), ("pc", Platform::Windows)],
            true,
            Vault::FolderRings,
            true,
            Names::Ordinary,
            Swaps::On,
        );
    });
    FAT_DISK_HERE.with(|m| m.set(None));
}

/// plat3 75412 with the swapper off, on a Linux FAT stick: the user traded the
/// parked vault's name with a plain ring's. The vault follows locally and sends
/// nothing; the plain folder's rename onto the name the server still gives the
/// vault waits, told to the user, instead of being refused and leaving the
/// folder with no directory and two records on the vault's.
#[test]
fn frozen_a_rename_onto_a_parked_vaults_name_waits_seed() {
    FAT_DISK_HERE.with(|m| m.set(Some(jd_sim::FileIds::MountSession)));
    never_fires(&["converged", "one_record_per_directory"], || {
        workload_core_with(
            75_412,
            40,
            &[("mac", Platform::MacOs), ("pc", Platform::Windows), ("disk", Platform::Decomposing)],
            true,
            Vault::FolderRings,
            false,
            Names::Ordinary,
            Swaps::Off,
        );
    });
    FAT_DISK_HERE.with(|m| m.set(None));
}

/// kill2 75105 on a Windows FAT stick: the user trades a plain ring file with
/// the parked vault's sealed file, and swaps the vault's folder name with a
/// plain ring's in the same breath. Nothing says which directory is the vault,
/// the plain file reads as moved into a plain folder under the sealed file's
/// real name, and that name went to the server. The move goes up keeping the
/// server's name, the file wears the new one here, and the user is told.
#[test]
fn frozen_a_plain_file_moved_onto_a_sealed_name_keeps_its_server_name_seed() {
    FAT_DISK_HERE.with(|m| m.set(Some(jd_sim::FileIds::DirectorySlot)));
    never_fires(&["sealed_never_in_the_clear", "converged"], || {
        workload_core_with(
            75_105,
            30,
            &[("mac", Platform::MacOs), ("pc", Platform::Windows)], true, Vault::FolderRings, true,
            Names::Ordinary,
            Swaps::On,
        );
    });
    FAT_DISK_HERE.with(|m| m.set(None));
}

/// kill2 75105 on a Linux FAT stick: the same trade, with the engine restarted
/// before the pass that reads it. The restart voids the vault's directory id
/// (O2), so the name hold, not the id, is what keeps the name off the server.
#[test]
fn frozen_a_sealed_name_is_held_after_a_restart_on_a_linux_stick_seed() {
    FAT_DISK_HERE.with(|m| m.set(Some(jd_sim::FileIds::MountSession)));
    never_fires(&["sealed_never_in_the_clear", "converged"], || {
        workload_core_with(
            75_105,
            30,
            &[("mac", Platform::MacOs), ("pc", Platform::Windows)], true, Vault::FolderRings, true,
            Names::Ordinary,
            Swaps::On,
        );
    });
    FAT_DISK_HERE.with(|m| m.set(None));
}

/// kill2 75123 on a Linux FAT stick: a trade carried a sealed body out of
/// its vault before any walk saw it, and it went up plain; later in the same
/// pass an operation listed it in a vault. Knowledge is dated when it was
/// had: that listing, and bytes found at a record's path after a pass, are
/// known as of then, not as of the pass's start. Dated early, the send no
/// engine could have refused read as a leak.
#[test]
fn frozen_knowledge_is_dated_when_it_was_had_seed() {
    FAT_DISK_HERE.with(|m| m.set(Some(jd_sim::FileIds::MountSession)));
    never_fires(&["sealed_never_in_the_clear"], || {
        workload_core_with(
            75_123,
            30,
            &[("mac", Platform::MacOs), ("pc", Platform::Windows)], true, Vault::FolderRings, true,
            Names::Ordinary,
            Swaps::On,
        );
    });
    FAT_DISK_HERE.with(|m| m.set(None));
}

/// vaultplat-mac-pc 72214 and 72396: on the pc, the engine set the user's
/// slot file aside as a conflict copy and landed the mac's at its name, and
/// the user then moved the file at that name into a folder. On NTFS a name
/// taken again hands its birth to the next file, so the oracle followed files
/// by path there, and a path follows no rename the engine makes: the move was
/// held against the file set aside, and the moved one read as standing in a
/// folder its user never put it in. Followed by its id alone, which names one
/// file over the run on such a volume, it is the file the user moved (B-VP1).
#[test]
fn frozen_a_file_moved_after_its_name_went_to_a_conflict_copy_on_ntfs_seed() {
    for seed in [72_214, 72_396] {
        never_fires(&["every_file_in_a_folder_the_user_put_it_in"], || {
            workload_core(
                seed,
                40,
                &[("mac", Platform::MacOs), ("pc", Platform::Windows)],
                false,
                Vault::Shared,
                false,
                Names::Ordinary,
            );
        });
    }
}

/// kill2 75125 on a Windows stick: a sealed record's file id, recorded
/// before the disk was read as positional, names a directory slot, and the
/// bytes a trade put in that slot were credited as known sealed. The engine
/// reads no own id on such a volume, and neither does the oracle.
#[test]
fn frozen_a_slot_id_proves_nothing_on_a_windows_stick_seed() {
    FAT_DISK_HERE.with(|m| m.set(Some(jd_sim::FileIds::DirectorySlot)));
    never_fires(&["sealed_never_in_the_clear"], || {
        workload_core_with(
            75_125,
            30,
            &[("mac", Platform::MacOs), ("pc", Platform::Windows)], true, Vault::FolderRings, true,
            Names::Ordinary,
            Swaps::On,
        );
    });
    FAT_DISK_HERE.with(|m| m.set(None));
}

/// kill2 75111: a file written mid-pass into a directory that a rotation
/// then renamed is credited to the folder it was written into, by that
/// directory's birth read at the write -- not to whichever folder wears the
/// name when the world settles.
#[test]
fn frozen_a_write_belongs_to_the_folder_it_was_written_into_seed() {
    never_fires(&["every_file_in_a_folder_the_user_put_it_in"], || {
        workload_core_with(
            75_111,
            30,
            &[("mac", Platform::MacOs), ("pc", Platform::Windows)], true, Vault::FolderRings, true,
            Names::Ordinary,
            Swaps::On,
        );
    });
}

/// kill2 75112 with the swapper off: a vault this device had parked on the
/// server under a scratch name stood at the end of a chain of folder names
/// the round was vacating. Naming read the chain as stopped there and judged
/// every arrival behind it a duplicate; the park of one whose own directory
/// stood at its own name sent that directory to the trash and rescued a save
/// not yet sent out to the root as a new file, in a folder the user never put
/// it in. A holder under a scratch name leaves its arrivals pending a pass.
#[test]
fn frozen_an_arrival_behind_a_scratch_named_holder_waits_seed() {
    never_fires(&["every_file_in_a_folder_the_user_put_it_in", "converged"], || {
        workload_core_with(
            75_112,
            30,
            &[("mac", Platform::MacOs), ("pc", Platform::Windows)],
            true,
            Vault::FolderRings,
            true,
            Names::Ordinary,
            Swaps::Off,
        );
    });
}

/// hostile2 74401 with births hidden: a folder's record still named the path
/// another folder's directory stood at, its own move off it agreed later in
/// the batch, and a download for it landed in the other folder. A download
/// lands only in its folder's own directory.
#[test]
fn frozen_a_download_lands_in_its_folders_own_directory_seed() {
    BIRTHS_HIDDEN_HERE.with(|b| b.set(true));
    let run = std::panic::catch_unwind(|| {
        workload_core_with(
            74_401,
            30,
            &[("laptop", Platform::Linux), ("desktop", Platform::Linux)],
            true,
            Vault::FolderRings,
            false,
            Names::Ordinary,
            Swaps::On,
        );
    });
    BIRTHS_HIDDEN_HERE.with(|b| b.set(false));
    if let Err(e) = run {
        std::panic::resume_unwind(e);
    }
}

/// hostile2 74403: a plain folder's recorded directory was taken as its own
/// by a conflict copy, and the vault's directory had rotated onto the plain
/// folder's path. Refreshed to the directory at its path, the plain record
/// took the vault's id, and the vault's sealed file went up in the clear. A
/// record's directory is refreshed only to one no other live record names.
#[test]
fn frozen_a_folder_never_takes_a_directory_another_record_names_seed() {
    never_fires(&["sealed_never_in_the_clear", "converged"], || {
        workload_core_with(
            74_403,
            30,
            &[("laptop", Platform::Linux), ("desktop", Platform::Linux)],
            true,
            Vault::FolderRings,
            false,
            Names::Ordinary,
            Swaps::On,
        );
    });
}

/// kill2 75110, shown, with directory births: a plain file traded places
/// with a vault file on both devices while a peer edited it. On one, a
/// never-sent sealed file stood at the plain file's path, and the edit's
/// download was refused there every pass for ever; on the other, the plain
/// file's bytes went up sealed, and the pass that copy landed a stranger at
/// its old path was read as the plain file's next version. A download sets
/// aside a never-sent file, which holds no name; a source stays held while
/// any live claimant replaces it.
#[test]
fn frozen_a_traded_plain_file_neither_waits_nor_takes_a_stranger_seed() {
    never_fires(&["converged", "no_entity_holds_both_sides_of_a_swap"], || {
        workload_core_with(
            75_110,
            30,
            &[("mac", Platform::MacOs), ("pc", Platform::Windows)],
            true,
            Vault::FolderRings,
            true,
            Names::Ordinary,
            Swaps::On,
        );
    });
}

/// plat3 75422: the server trashed a vault subfolder while a file saved in
/// it, never sent, had been traded onto a plain file's path. Forgotten with
/// the folder, its bytes went up as the plain file's version; kept, its
/// record follows its file, held. The plain file's own file went to the
/// trash with the folder, and a record whose own file stands nowhere is
/// deleted, whatever stands at its path -- read as unchanged beside the held
/// file, it never came down again.
#[test]
fn frozen_a_never_sent_file_out_of_a_trashed_folder_follows_its_file_seed() {
    never_fires(&["sealed_never_in_the_clear", "converged", "no_entity_holds_both_sides_of_a_swap"], || {
        workload_core_with(
            75_422,
            40,
            &[("mac", Platform::MacOs), ("pc", Platform::Windows), ("disk", Platform::Decomposing)],
            true,
            Vault::FolderRings,
            false,
            Names::Ordinary,
            Swaps::On,
        );
    });
}

/// kill2 75122 with births hidden: a cycle's planner park, retried, ran
/// again after its move had renamed the file, and landed with its answer
/// lost. The move, reading the record, finished with the reparent alone, and
/// the file stood on the server under the engine's scratch name for good. A
/// retried move asks the server where the file is, and renames out of its
/// own park under a key of its own.
#[test]
fn frozen_a_move_retried_after_a_park_lost_its_answer_still_renames_seed() {
    BIRTHS_HIDDEN_HERE.with(|b| b.set(true));
    let run = std::panic::catch_unwind(|| {
        workload_core_with(
            75_122,
            30,
            &[("mac", Platform::MacOs), ("pc", Platform::Windows)],
            true,
            Vault::FolderRings,
            true,
            Names::Ordinary,
            Swaps::On,
        );
    });
    BIRTHS_HIDDEN_HERE.with(|b| b.set(false));
    if let Err(e) = run {
        std::panic::resume_unwind(e);
    }
}

/// kill2 75112 on a macOS FAT32 stick: the trade and a three-ring rotation
/// happen before the device's first pass on the weak disk, so no directory id
/// was ever recorded, durable or not. The name hold keeps the name off.
#[test]
fn frozen_a_sealed_name_is_held_on_a_first_weak_pass_seed() {
    FAT_DISK_HERE.with(|m| m.set(Some(jd_sim::FileIds::DataCluster)));
    never_fires(&["sealed_never_in_the_clear", "converged"], || {
        workload_core_with(
            75_112,
            30,
            &[("mac", Platform::MacOs), ("pc", Platform::Windows)], true, Vault::FolderRings, true,
            Names::Ordinary,
            Swaps::On,
        );
    });
    FAT_DISK_HERE.with(|m| m.set(None));
}

/// plat3 75406 on a Windows FAT stick: the same shape, where a file never sent
/// follows its own file onto the sealed file's name and was uploaded new under
/// it. Not planned while the name is at risk, and said.
#[test]
fn frozen_a_new_file_is_not_sent_under_a_sealed_name_seed() {
    FAT_DISK_HERE.with(|m| m.set(Some(jd_sim::FileIds::DirectorySlot)));
    never_fires(&["sealed_never_in_the_clear", "converged"], || {
        workload_core_with(
            75_406,
            40,
            &[("mac", Platform::MacOs), ("pc", Platform::Windows), ("disk", Platform::Decomposing)], true, Vault::FolderRings, false,
            Names::Ordinary,
            Swaps::On,
        );
    });
    FAT_DISK_HERE.with(|m| m.set(None));
}

/// plat3 75428 on a Windows FAT stick: a file saved in the parked vault and
/// traded out before any walk on that device listed it, minted plain and sent
/// -- Q4's plain file. Another device's weak disk later downloaded it into the
/// vault's own directory, which made the bytes known sealed after the send.
/// The credit is time-ordered (a5's Q1 ruling): a plaintext version older than
/// the pass that first could know is not a leak.
#[test]
fn frozen_a_plain_send_before_anything_knew_is_not_a_leak_seed() {
    FAT_DISK_HERE.with(|m| m.set(Some(jd_sim::FileIds::DirectorySlot)));
    never_fires(&["sealed_never_in_the_clear"], || {
        workload_core_with(
            75_428,
            40,
            &[("mac", Platform::MacOs), ("pc", Platform::Windows), ("disk", Platform::Decomposing)],
            true,
            Vault::FolderRings,
            false,
            Names::Ordinary,
            Swaps::On,
        );
    });
    FAT_DISK_HERE.with(|m| m.set(None));
}

/// kill2 75122 on a Linux FAT stick: an engine-made conflict copy of a sealed
/// file, inside the parked vault, traded out into a plain folder. Its bytes
/// were the sealed file's too, so they named neither, and it was minted plain
/// and sent in the clear. Bytes of a sealed record whose own file has left its
/// path are minted sealed, held and never sent.
#[test]
fn frozen_a_sealed_copy_carried_out_on_a_stick_is_held_seed() {
    FAT_DISK_HERE.with(|m| m.set(Some(jd_sim::FileIds::MountSession)));
    never_fires(&["sealed_never_in_the_clear"], || {
        workload_core_with(
            75_122,
            30,
            &[("mac", Platform::MacOs), ("pc", Platform::Windows)],
            true,
            Vault::FolderRings,
            true,
            Names::Ordinary,
            Swaps::On,
        );
    });
    FAT_DISK_HERE.with(|m| m.set(None));
}

/// hostile2 74401 with the swapper off, on a Windows FAT stick: the parked
/// vault traded names with a plain ring. The vault was followed by its
/// contents; the plain folder, found by nothing on a disk with no ids, read as
/// deleted and was trashed, and a peer's move into it landed at the root. Its
/// own files at the vault's old path now say where it went.
#[test]
fn frozen_a_plain_folder_that_traded_names_with_a_parked_vault_moves_seed() {
    FAT_DISK_HERE.with(|m| m.set(Some(jd_sim::FileIds::DirectorySlot)));
    never_fires(&["every_file_in_a_folder_the_user_put_it_in"], || {
        workload_core_with(
            74_401,
            30,
            &[("laptop", Platform::Linux), ("desktop", Platform::Linux)],
            true,
            Vault::FolderRings,
            false,
            Names::Ordinary,
            Swaps::Off,
        );
    });
    FAT_DISK_HERE.with(|m| m.set(None));
}

/// A Windows FAT stick (no id holds still through a rename): two files, each
/// with an identical copy in another folder, trade names. Nothing can tell
/// which file moved, so each record reads the other's bytes as its edit.
fn a_copy_swap_on(model: jd_sim::FileIds, remount_first: bool) -> World {
    a_copy_swap_after(model, |world| {
        if remount_first {
            world.device("stick").fs.remount();
        }
    })
}

/// The same, with `between` done to the disk after the pass that saw all four
/// files and before the trade.
fn a_copy_swap_after(model: jd_sim::FileIds, between: impl Fn(&World)) -> World {
    let world = World::new(9_990, &["stick"]);
    let stick = world.device("stick");
    stick.fs.file_ids(model);
    stick.fs.user_mkdir("A");
    stick.fs.user_mkdir("B");
    stick.fs.user_write("A/one.txt", b"the first body");
    stick.fs.user_write("B/one-copy.txt", b"the first body");
    stick.fs.user_write("A/two.txt", b"the second body");
    stick.fs.user_write("B/two-copy.txt", b"the second body");
    assert!(world.settle().is_some());
    between(&world);
    world.record_swap_pair(b"the first body", b"the second body", "chaos", false, None);
    stick.fs.user_trade_names("A/one.txt", "A/two.txt", "A/.swap.tmp");
    assert!(world.settle().is_some());
    world
}

fn swap_warnings(world: &World) -> Vec<String> {
    world.devices[0]
        .store
        .open_issues()
        .unwrap()
        .into_iter()
        .filter(|i| i.kind == "names_may_have_swapped")
        .map(|i| i.detail)
        .collect()
}

/// Owner decision 2026-09-29: a Windows stick may mix two files' histories
/// when files with copies elsewhere trade names, but never silently. The user
/// is told which two files, and the sweep counts the mix as announced. RED
/// without the warning.
#[test]
fn a_copy_swap_on_a_windows_stick_is_announced() {
    let world = a_copy_swap_on(jd_sim::FileIds::DirectorySlot, false);
    let warned = swap_warnings(&world);
    assert_eq!(warned.len(), 2, "{warned:?}");
    assert!(warned[0].contains("A/one.txt") && warned[0].contains("A/two.txt"), "{warned:?}");
    let SwapMixes { held, excused_by_issue: excused, .. } = swap_mixes(&world, 0, None);
    assert!(held.is_empty(), "{held:?}");
    assert_eq!(excused, 2, "both histories hold the pair, and both were announced");
    assert!(
        world.devices[0].store.open_issues().unwrap().iter().any(|i| i.kind == "renames_untracked_on_this_drive"),
        "the drive's standing notice"
    );
}

/// The drive's standing notice is never an excuse: with only the notice, the
/// mix is a fire (a5's C3).
#[test]
fn a_copy_swap_on_a_windows_stick_is_not_excused_by_the_notice_alone() {
    let world = a_copy_swap_on(jd_sim::FileIds::DirectorySlot, false);
    world.devices[0].store.withdraw_issues("names_may_have_swapped").unwrap();
    let held = swap_mixes(&world, 0, None).held;
    assert_eq!(held.len(), 2, "{held:?}");
}

/// On a Linux stick the engine warns just the same when it had no id to tell
/// the two apart (here, right after a remount), but the sweep does not excuse
/// it: both files stood on the disk at a pass point, the remount renumbered
/// them, and an id kept across it would have told them apart. Mixing there is
/// a defect, not the owner's accepted cost (a5's C2).
#[test]
fn a_copy_swap_on_a_linux_stick_is_never_excused() {
    let world = a_copy_swap_on(jd_sim::FileIds::MountSession, true);
    let SwapMixes { held, excused_by_issue: excused, .. } = swap_mixes(&world, 0, None);
    assert_eq!(swap_warnings(&world).len(), 2, "construction: with no id since the remount, the engine warns");
    assert_eq!(excused, 0);
    assert_eq!(held.len(), 2, "a Linux stick's warning excused a mix: {held:?}");
}

/// ...and the same after a restore gave every file a new id: both files stood
/// on the disk at a pass point, so the mix is never excused, however little
/// the disk now shows of it. Read by the disk's ids, both read as files no
/// pass saw and were excused.
#[test]
fn a_copy_swap_on_a_linux_stick_after_every_id_changed_is_never_excused() {
    let world = a_copy_swap_after(jd_sim::FileIds::MountSession, |w| w.device("stick").fs.renumber_every_id());
    let SwapMixes { held, excused_by_issue: excused, .. } = swap_mixes(&world, 0, None);
    assert_eq!(swap_warnings(&world).len(), 2, "construction: with every id new, the engine warns");
    assert_eq!(excused, 0);
    assert_eq!(held.len(), 2, "a restored Linux stick's warning excused a mix: {held:?}");
}

/// On a Mac FAT32 stick a rewrite in place moves a file to a new cluster,
/// its id. Both files rewritten with their own bytes and then traded show new
/// ids at both names, so nothing on the disk tells the trade from two edits:
/// the engine warns. Both files stood at a pass point, so the mix is never
/// excused, as on a Linux stick. Read as each other's edit, the two warned of
/// nothing: the records held ids, though neither file still carried one.
#[test]
fn a_copy_swap_on_a_macs_fat32_stick_after_both_were_rewritten_is_said() {
    let world = a_copy_swap_after(jd_sim::FileIds::DataCluster, |w| {
        let f = &w.device("stick").fs;
        f.user_write("A/two.txt", b"the second body");
        f.user_write("A/one.txt", b"the first body");
    });
    let warned = swap_warnings(&world);
    assert_eq!(warned.len(), 2, "two histories mixed with nothing said: {warned:?}");
    assert!(warned[0].contains("A/one.txt") && warned[0].contains("A/two.txt"), "{warned:?}");
    let SwapMixes { held, excused_by_issue: excused, .. } = swap_mixes(&world, 0, None);
    assert_eq!(excused, 0);
    assert_eq!(held.len(), 2, "a Mac stick's warning excused a mix of files a pass saw: {held:?}");
}

/// On a Mac FAT32 stick a file's id is its first cluster, and a rewrite in
/// place gives it a new one. A file a pass saw, rewritten, and then named in
/// a swap report reads as seen: the reading follows the file, not the id the
/// disk shows for it.
#[test]
fn a_file_a_pass_saw_rewritten_on_a_macs_fat32_stick_reads_as_seen() {
    let world = World::new(9_975, &["stick"]);
    let stick = world.device("stick");
    stick.fs.file_ids(jd_sim::FileIds::DataCluster);
    stick.fs.user_write("a.txt", b"body zero of a");
    stick.fs.user_write("b.txt", b"body ten of b, old");
    assert!(world.settle().is_some());
    let before = stick.fs.true_identity_of("b.txt");
    stick.fs.user_write("b.txt", b"body ten of b, new");
    assert_ne!(stick.fs.true_identity_of("b.txt"), before, "construction: the rewrite gives b a new cluster");
    let b = stick.store.every_entry().unwrap().into_iter().find(|e| e.effective_local_name() == "b.txt").unwrap();
    stick
        .store
        .record_swap_report(b.id, &jd_sim::sha256_hex(b"body zero of a"), &jd_sim::sha256_hex(b"body ten of b, new"))
        .unwrap();
    assert!(world.settle().is_some());
    let readings: Vec<(i64, bool)> = world.stick_readings().iter().map(|r| (r.record, r.newcomer_seen)).collect();
    assert_eq!(readings, vec![(b.id.server_id, true)]);
}

/// A synced file and a file written since the last look trade names on a
/// stick whose ids break ties: the newcomer's id is as new as a save's would
/// be, so nothing on the disk tells the trade from a save that kept a backup.
/// Read as the save and said, the mix is excused, the same as on a Windows
/// stick (owner decision Q2, 2026-12-12). RED without the stick excuse.
fn a_trade_with_a_file_no_pass_saw_on(model: jd_sim::FileIds) -> World {
    let world = World::new(9_975, &["stick"]);
    let stick = world.device("stick");
    stick.fs.file_ids(model);
    stick.fs.user_write("a.txt", b"body zero of a");
    assert!(world.settle().is_some());
    stick.fs.user_write("b.txt", b"body ten of b, new");
    world.record_swap_pair(b"body zero of a", b"body ten of b, new", "chaos", false, None);
    stick.fs.user_trade_names("a.txt", "b.txt", ".swap.tmp");
    assert!(world.settle().is_some());
    world
}

#[test]
fn a_trade_with_a_file_no_pass_saw_on_a_linux_stick_is_excused_once_said() {
    let world = a_trade_with_a_file_no_pass_saw_on(jd_sim::FileIds::MountSession);
    assert_eq!(swap_warnings(&world).len(), 1, "said");
    let SwapMixes { held, excused_by_issue, .. } = swap_mixes(&world, 0, None);
    assert!(held.is_empty(), "{held:?}");
    assert_eq!(excused_by_issue, 1);
}

#[test]
fn a_trade_with_a_file_no_pass_saw_on_a_macs_fat32_stick_is_excused_once_said() {
    let world = a_trade_with_a_file_no_pass_saw_on(jd_sim::FileIds::DataCluster);
    assert_eq!(swap_warnings(&world).len(), 1, "said");
    let SwapMixes { held, excused_by_issue, .. } = swap_mixes(&world, 0, None);
    assert!(held.is_empty(), "{held:?}");
    assert_eq!(excused_by_issue, 1);
}

/// ...and the same said trade is never excused once the notice is withdrawn:
/// only the per-event notice excuses (a5's C3).
#[test]
fn a_trade_with_a_file_no_pass_saw_on_a_linux_stick_is_not_excused_unsaid() {
    let world = a_trade_with_a_file_no_pass_saw_on(jd_sim::FileIds::MountSession);
    world.devices[0].store.withdraw_issues("names_may_have_swapped").unwrap();
    let held = swap_mixes(&world, 0, None).held;
    assert_eq!(held.len(), 1, "{held:?}");
}

/// plat3 75400 with births hidden and the swapper off: two plain rings traded
/// names, one onto the name the server still gives the parked vault. That one
/// waits; the other's rename onto the waiting folder's server name was refused
/// and the folder read as deleted and trashed. A waiting folder's server name
/// is held too.
#[test]
fn frozen_a_rotation_through_a_parked_vaults_name_waits_all_the_way_round_seed() {
    BIRTHS_HIDDEN_HERE.with(|b| b.set(true));
    let run = std::panic::catch_unwind(|| {
        never_fires(&["every_file_in_a_folder_the_user_put_it_in"], || {
            workload_core_with(75_400, 40, &[("mac", Platform::MacOs), ("pc", Platform::Windows), ("disk", Platform::Decomposing)], true, Vault::FolderRings, false, Names::Ordinary, Swaps::Off);
        });
    });
    BIRTHS_HIDDEN_HERE.with(|b| b.set(false));
    if let Err(e) = run {
        std::panic::resume_unwind(e);
    }
}

/// plat3 75419 on a Linux FAT stick: a file saved over mid-pass and taken up as
/// a new record's, then moved by the old record's planned move into another
/// folder. With no ids the file at the path is the record's only as far as its
/// bytes say.
#[test]
fn frozen_a_file_saved_over_mid_pass_is_not_moved_with_the_record_it_left_seed() {
    FAT_DISK_HERE.with(|m| m.set(Some(jd_sim::FileIds::MountSession)));
    let run = std::panic::catch_unwind(|| {
        never_fires(&["every_file_in_a_folder_the_user_put_it_in"], || {
            workload_core_with(75_419, 40, &[("mac", Platform::MacOs), ("pc", Platform::Windows), ("disk", Platform::Decomposing)], true, Vault::FolderRings, false, Names::Ordinary, Swaps::On);
        });
    });
    FAT_DISK_HERE.with(|m| m.set(None));
    if let Err(e) = run {
        std::panic::resume_unwind(e);
    }
}

/// kill2 75104 on a macOS FAT32 stick: a file's move was refused without a
/// reason, and both conflict names tried were ones the server already held,
/// retried for ever. Known names are skipped. Settling is asserted.
#[test]
fn frozen_a_refused_move_skips_conflict_names_already_taken_seed() {
    FAT_DISK_HERE.with(|m| m.set(Some(jd_sim::FileIds::DataCluster)));
    let run = std::panic::catch_unwind(|| {
        never_fires(&[], || {
            workload_core_with(75_104, 30, &[("mac", Platform::MacOs), ("pc", Platform::Windows)], true, Vault::FolderRings, true, Names::Ordinary, Swaps::On);
        });
    });
    FAT_DISK_HERE.with(|m| m.set(None));
    if let Err(e) = run {
        std::panic::resume_unwind(e);
    }
}

/// clean2 74000 with births hidden and the swapper off: a plain ring renamed
/// here onto the parked vault's server name while a peer renamed it on the
/// server. The wait held the server's rename off for good; it waits only
/// while the server has not moved the folder.
#[test]
fn frozen_a_rename_from_both_sides_is_not_held_by_the_wait_seed() {
    BIRTHS_HIDDEN_HERE.with(|b| b.set(true));
    let run = std::panic::catch_unwind(|| {
        never_fires(&["converged"], || {
            workload_core_with(74_000, 40, &[("laptop", Platform::Linux), ("desktop", Platform::Linux)], false, Vault::FolderRings, false, Names::Ordinary, Swaps::Off);
        });
    });
    BIRTHS_HIDDEN_HERE.with(|b| b.set(false));
    if let Err(e) = run {
        std::panic::resume_unwind(e);
    }
}

/// clean2 74001 on a Windows FAT stick with the swapper off: the waiting
/// folder's names were traded back a pass later; the name it wore for the
/// wait stayed on, two records on the vault's directory. Back at its agreed
/// name, the wait is over.
#[test]
fn frozen_a_wait_ends_when_the_names_are_traded_back_seed() {
    FAT_DISK_HERE.with(|m| m.set(Some(jd_sim::FileIds::DirectorySlot)));
    let run = std::panic::catch_unwind(|| {
        never_fires(&["converged", "one_record_per_directory"], || {
            workload_core_with(74_001, 40, &[("laptop", Platform::Linux), ("desktop", Platform::Linux)], false, Vault::FolderRings, false, Names::Ordinary, Swaps::Off);
        });
    });
    FAT_DISK_HERE.with(|m| m.set(None));
    if let Err(e) = run {
        std::panic::resume_unwind(e);
    }
}

/// clean2 74029 with births hidden: two plain rings waited under the vault's
/// and each other's names, and the user then rotated every directory back to
/// its own name. By their directories' identity they were home, but the names
/// they wore for the wait stayed on: two records on the vault's directory and
/// the rings' files claimed by nobody. Back home by identity, the wait is over.
#[test]
fn frozen_a_wait_ends_when_its_directory_is_home_again_seed() {
    BIRTHS_HIDDEN_HERE.with(|b| b.set(true));
    let run = std::panic::catch_unwind(|| {
        never_fires(&["converged", "one_record_per_directory"], || {
            workload_core_with(74_029, 40, &[("laptop", Platform::Linux), ("desktop", Platform::Linux)], false, Vault::FolderRings, false, Names::Ordinary, Swaps::On);
        });
    });
    BIRTHS_HIDDEN_HERE.with(|b| b.set(false));
    if let Err(e) = run {
        std::panic::resume_unwind(e);
    }
}

/// plat3 75417 on a strong disk: a record's park gives up its name to a new
/// file the volume proves is another record's; that file's upload lands beside
/// under a conflict name with its answer lost, the device downloads its own
/// upload as a stranger, and the retry meets that copy under the conflict
/// name. Folded into the copy's record, the user's file kept no record, was
/// found again as new and folded in again, every pass, and the parked record
/// never came back: the fleet never settled.
#[test]
fn frozen_a_second_copy_of_a_known_file_is_not_folded_into_it_every_pass_seed() {
    workload_core_with(75_417, 40, &[("mac", Platform::MacOs), ("pc", Platform::Windows), ("disk", Platform::Decomposing)], true, Vault::FolderRings, false, Names::Ordinary, Swaps::On);
}

/// plain2 75217 and hidden plain2 75283: a folder renamed whose rename is not
/// yet agreed, its old name made again by a save through the old path. The
/// rebuilt directory's record, not yet sent, stood at the renamed folder's
/// agreed path; the folder map dropped it for the agreed record, the scan
/// found that record moved and the path holding nobody, and minted the
/// directory again -- two folders on the server, the one left without it
/// trashed with a peer's unsent file in it. Every oracle quiet is asserted.
#[test]
fn frozen_a_rebuilt_old_name_is_minted_once_seeds() {
    workload_core_with(75_217, 30, &[("laptop", Platform::Linux), ("desktop", Platform::Linux)], true, Vault::None, false, Names::Ordinary, Swaps::On);
    BIRTHS_HIDDEN_HERE.with(|b| b.set(true));
    let run = std::panic::catch_unwind(|| {
        workload_core_with(75_283, 30, &[("laptop", Platform::Linux), ("desktop", Platform::Linux)], true, Vault::None, false, Names::Ordinary, Swaps::On);
    });
    BIRTHS_HIDDEN_HERE.with(|b| b.set(false));
    if let Err(e) = run {
        std::panic::resume_unwind(e);
    }
}

/// kill2 75102 with the swap verb off: two folders the user swapped, the swap
/// detected in halves, so the two renames were queued in different passes
/// and never parked as a cycle; the first rename's first try was rate-limited,
/// and then each was refused onto the other's name and waited for the other
/// to leave, for ever. Settling, with every oracle quiet, is asserted.
#[test]
fn frozen_two_renames_onto_each_others_names_seed() {
    workload_core_with(75_102, 30, &[("mac", Platform::MacOs), ("pc", Platform::Windows)], true, Vault::FolderRings, true, Names::Ordinary, Swaps::Off);
}

/// rings-hostile-2dev 74560, 74656 and 74776: a device swaps the vault with a
/// plain ring while a peer rotates all three, and the peer's rotation lands
/// while the swap is still queued. The vault's record is left agreed at the
/// path the plain ring now holds, and the server is moving another plain
/// ring onto the name its directory stands at, so its claim waits for that
/// move. Read as gone while it waited, its own directory was minted as a new
/// plain folder in the same pass, and a file the user then put in the vault
/// went up in the clear under the sealed file's name. Every oracle quiet is
/// asserted.
#[test]
fn frozen_a_waiting_vault_keeps_its_directory_seeds() {
    for seed in [74_560, 74_656, 74_776] {
        workload_core(seed, 30, &[("laptop", Platform::Linux), ("desktop", Platform::Linux)], true, Vault::FolderRings, false, Names::Ordinary);
    }
}

/// kill2 75125, both ways round: a create of a peer's folder, queued before
/// a kill and planned before the server moved that folder, ran after the
/// move at the folder's old name, and took the directory a folder the user
/// had just made there stood in. The move carried it away, the user's
/// folder was trashed as deleted here, and a sealed file the other device
/// put in it went with it (B-E1). Every oracle quiet is asserted.
#[test]
fn frozen_a_create_planned_before_a_move_stands_down_seed() {
    for swaps in [Swaps::On, Swaps::Off] {
        workload_core_with(75_125, 30, &[("mac", Platform::MacOs), ("pc", Platform::Windows)], true, Vault::FolderRings, true, Names::Ordinary, swaps);
    }
}

/// Kill2 75281: a download planned before a peer parked the file on the
/// server ran under the scratch name, the copy was given up for its reserved
/// name, the next scan read the file as deleted here, and the peer's edit went
/// to the server's trash. Every oracle quiet is asserted.
#[test]
fn frozen_a_download_queued_before_a_peers_park_waits_seed() {
    for swaps in [Swaps::On, Swaps::Off] {
        workload_core_with(75_281, 30, &[("mac", Platform::MacOs), ("pc", Platform::Windows)], true, Vault::FolderRings, true, Names::Ordinary, swaps);
    }
}

/// Hostile2 74496 and kill2 75241: a file the user moved into a folder another
/// device had deleted went to this device's trash with the folder, as a file
/// the server already had -- somewhere else -- and the next scan sent its
/// delete to the server (S3). Every oracle quiet is asserted.
#[test]
fn frozen_a_file_moved_into_a_folder_deleted_elsewhere_is_kept_seeds() {
    for swaps in [Swaps::On, Swaps::Off] {
        workload_core_with(74_496, 30, &[("laptop", Platform::Linux), ("desktop", Platform::Linux)], true, Vault::FolderRings, false, Names::Ordinary, swaps);
        workload_core_with(75_241, 30, &[("mac", Platform::MacOs), ("pc", Platform::Windows)], true, Vault::FolderRings, true, Names::Ordinary, swaps);
    }
}

/// Kill2 75390 and plat3 75486: a plain file carried into a vault and edited
/// there was carried out mid-conversion, and its plain record took it back and
/// sent the edit in the clear. Every oracle quiet is asserted.
#[test]
fn frozen_a_file_edited_in_a_vault_mid_conversion_is_held_seeds() {
    workload_core_with(75_390, 30, &[("mac", Platform::MacOs), ("pc", Platform::Windows)], true, Vault::FolderRings, true, Names::Ordinary, Swaps::On);
    workload_core_with(75_486, 40, &[("mac", Platform::MacOs), ("pc", Platform::Windows), ("disk", Platform::Decomposing)], true, Vault::FolderRings, false, Names::Ordinary, Swaps::On);
}

/// Clean2 74230 and kill2 75224 (owner decision D1): a folder deleted on one
/// device took to the server's trash a file another device had just saved
/// into it, which the deleting device never had. Every oracle quiet is
/// asserted, the edit oracle's included.
#[test]
fn frozen_a_new_file_beats_its_folders_delete_seeds() {
    for swaps in [Swaps::On, Swaps::Off] {
        workload_core_with(74_230, 40, &[("laptop", Platform::Linux), ("desktop", Platform::Linux)], false, Vault::FolderRings, false, Names::Ordinary, swaps);
        workload_core_with(75_224, 30, &[("mac", Platform::MacOs), ("pc", Platform::Windows)], true, Vault::FolderRings, true, Names::Ordinary, swaps);
    }
}

/// Clean3 74927 (B-E8): a file moved out of a folder deleted here, renamed and
/// edited by a peer meanwhile, went to the server's trash with the folder
/// before this side's move reached the server. The edit oracle is quiet.
///
/// Also the witness for custody reading a copy and a delete of its original as
/// a move: the peer's user copied the file into Sub 0 and deleted the original,
/// which the scan pairs as the move it is on disk, and the file stands in Sub 0.
#[test]
fn frozen_a_move_out_of_a_deleted_folder_lands_before_its_trash_seed() {
    for swaps in [Swaps::On, Swaps::Off] {
        workload_core_with(74_927, 40, &[("a", Platform::Linux), ("b", Platform::Linux), ("c", Platform::Linux)], false, Vault::FolderRings, false, Names::Ordinary, swaps);
    }
}

/// A copy carries its original's bytes as they were: read as the original
/// moved, it is neither a new body of the file nor a later edit of it. So a
/// peer's edit the copy never saw is not excused by the copy when the edit
/// is lost, and the body the copy carries is judged from the original's
/// write, which the peer's edit superseded with sight. Here pc copies the
/// file's old bytes and deletes the original without having heard of mac's
/// edit; the edit lives on the moved file, and a trash no device made takes
/// it. One loss, the edit's.
#[test]
fn a_copy_does_not_excuse_a_peers_edit_it_never_saw() {
    let seed = 9_949;
    let world = World::of(seed, &[("mac", Platform::Linux), ("pc", Platform::Linux)]);
    let mut custody = Custody::default();
    let mac = world.device("mac");
    let pc = world.device("pc");
    const OLD: &[u8] = b"the bytes both devices have";
    const EDIT: &[u8] = b"mac's edit, which pc never saw";
    mac.fs.user_write("Other/keep.txt", b"a folder to copy into");
    mac.fs.user_write("Art/a.txt", OLD);
    custody.wrote(0, mac, "Art/a.txt", OLD);
    assert!(world.settle().is_some());
    mac.fs.user_write("Art/a.txt", EDIT);
    custody.wrote(0, mac, "Art/a.txt", EDIT);
    world.pass(mac);
    assert_eq!(pc.fs.peek("Art/a.txt").as_deref(), Some(OLD), "pc has not heard of the edit");
    pc.fs.user_write("Other/Copy of a.txt", OLD);
    custody.wrote(1, pc, "Other/Copy of a.txt", OLD);
    custody.removing_file(1, pc, "Art/a.txt");
    pc.fs.user_remove("Art/a.txt");
    world.pass(pc);
    assert!(world.settle().is_some(), "never settled");
    let edited = world
        .server
        .files()
        .into_iter()
        .find(|f| !f.trashed && f.sha256 == jd_sim::sha256_hex(EDIT))
        .unwrap_or_else(|| panic!("mac's edit is not live: {:?}", world.server.files()));
    world
        .server
        .action("drive_trash", &serde_json::json!({ "entity_type": "file", "entity_id": edited.id }))
        .expect("trashed");
    assert!(world.settle().is_some(), "never settled after the trash");
    let verdict = edits_lost_to_acts_that_never_saw_them(&world, &custody, seed);
    let edit = &jd_sim::sha256_hex(EDIT)[..8];
    assert!(
        verdict.lost.len() == 1 && verdict.lost[0].contains(edit),
        "the edit, and only the edit, is lost: {verdict:?}"
    );
}

/// Hostile2 74452: a folder whose directory the user deleted lived on as a
/// record naming that directory's id, which the disk then gave to the
/// directory the engine made for another folder; that folder's conflict
/// copies were read as the deleted folder's, looked for at its path, and
/// forgotten, left in the vault owned by nothing.
#[test]
fn frozen_a_reborn_directory_id_is_not_the_deleted_folders_seed() {
    for swaps in [Swaps::On, Swaps::Off] {
        workload_core_with(74_452, 30, &[("laptop", Platform::Linux), ("desktop", Platform::Linux)], true, Vault::FolderRings, false, Names::Ordinary, swaps);
    }
}

/// Plat3 75603: a plain file the chaos swapper put inside a vault folder was
/// set aside there by a download, and its record followed it into the vault.
/// Nothing was left to convert; once the server deleted the file, its rescue
/// went up in the clear into the vault and was refused every pass.
#[test]
fn frozen_a_plain_file_set_aside_in_a_vault_is_not_followed_there_seed() {
    for swaps in [Swaps::On, Swaps::Off] {
        workload_core_with(75_603, 40, &[("mac", Platform::MacOs), ("pc", Platform::Windows), ("disk", Platform::Decomposing)], true, Vault::FolderRings, false, Names::Ordinary, swaps);
    }
}

/// Kill2 75302 and 75324: a chaos swap traded a record's own file with a file
/// no scan had seen, the user then deleted the record's own file, and a later
/// scan read the stranger at the record's path as its next version -- a save
/// by rename, as far as any scan could tell. The chain oracle excuses such a
/// reading (`UnseenReading`), and missed these: on the Windows disk the swap
/// gave both files new births, and a pass that died before its scan left the
/// record behind its swapped file.
#[test]
fn frozen_a_reading_no_scan_could_tell_from_a_save_seed() {
    for seed in [75_302, 75_324] {
        for swaps in [Swaps::On, Swaps::Off] {
            workload_core_with(seed, 30, &[("mac", Platform::MacOs), ("pc", Platform::Windows)], true, Vault::FolderRings, true, Names::Ordinary, swaps);
        }
    }
}

/// Hostile2 74555: the user wrote a file, copied it, wrote the file again,
/// and the copy and the file traded names. The file's history holds both
/// bodies, and both are its own.
#[test]
fn frozen_one_files_own_history_is_not_a_swap_mix_seed() {
    for swaps in [Swaps::On, Swaps::Off] {
        workload_core_with(74_555, 30, &[("laptop", Platform::Linux), ("desktop", Platform::Linux)], true, Vault::FolderRings, false, Names::Ordinary, swaps);
    }
}

/// The chain oracle's pin, both ways: a mix of bodies the user wrote to two
/// different files fires, however it got into one history.
#[test]
fn the_chain_oracle_fires_on_two_files_bodies_in_one_history() {
    let seed = 9_944;
    let world = World::of(seed, &[("mac", Platform::Linux)]);
    let mut custody = Custody::default();
    let mac = world.device("mac");
    const A: &[u8] = b"the body the user wrote to f";
    const B: &[u8] = b"the body the user wrote to g";
    mac.fs.user_write("f.txt", A);
    custody.wrote(0, mac, "f.txt", A);
    mac.fs.user_write("g.txt", B);
    custody.wrote(0, mac, "g.txt", B);
    assert!(world.settle().is_some());
    custody.learn(0, mac, false);
    let f = world.server.files().into_iter().find(|x| x.name == "f.txt").expect("f went up").id;
    world.record_swap_pair(A, B, "chaos", false, Some("mac"));
    world.server.seed_version(f, B);
    let mixes = swap_mixes(&world, seed, Some(&custody));
    assert_eq!(
        (mixes.held.len(), mixes.excused_by_custody, mixes.excused_unseen, mixes.excused_by_issue),
        (1, 0, 0, 0),
        "a mix of two files' bodies must fire: {:?}",
        mixes.held
    );
}

/// ...and a history that is one file's own is quiet: the user wrote the file,
/// copied it, wrote the file again, and the copy and the file traded names
/// (hostile2 74555).
#[test]
fn the_chain_oracle_is_quiet_on_one_files_own_history() {
    let seed = 9_943;
    let world = World::of(seed, &[("mac", Platform::Linux)]);
    let mut custody = Custody::default();
    let mac = world.device("mac");
    const A: &[u8] = b"the file's first body";
    const A2: &[u8] = b"the file's second body";
    mac.fs.user_write("f.txt", A);
    custody.wrote(0, mac, "f.txt", A);
    assert!(world.settle().is_some());
    custody.learn(0, mac, false);
    mac.fs.user_write("Copy of f.txt", A);
    custody.wrote(0, mac, "Copy of f.txt", A);
    mac.fs.user_write("f.txt", A2);
    custody.wrote(0, mac, "f.txt", A2);
    assert!(world.settle().is_some());
    custody.learn(0, mac, false);
    world.record_swap_pair(A2, A, "chaos", false, Some("mac"));
    let mixes = swap_mixes(&world, seed, Some(&custody));
    assert_eq!(
        (mixes.held.len(), mixes.excused_by_custody, mixes.excused_unseen, mixes.excused_by_issue),
        (0, 1, 0, 0),
        "one file's own history is not a mix: {:?}",
        mixes.held
    );
}

/// ...and a mix older than the swap is not the swap's: the user renamed a
/// synced file away and wrote a new one at its name, a reading of a save that
/// put both bodies in one history, and only then did a chaos swap trade the
/// two names (onekey-longhostile 78401). Both bodies were on the server
/// before the swap, so the swap separated nothing that one history held.
#[test]
fn the_chain_oracle_does_not_charge_a_swap_with_a_mix_older_than_it() {
    let seed = 9_942;
    let world = World::of(seed, &[("box", Platform::Linux)]);
    let custody = Custody::default();
    let boxx = world.device("box");
    const A: &[u8] = b"the body first saved at slot.txt";
    const B: &[u8] = b"the new file written at slot.txt";
    boxx.fs.user_write("slot.txt", A);
    assert!(world.settle().is_some());
    boxx.fs.user_rename("slot.txt", "other.txt");
    boxx.fs.user_write("slot.txt", B);
    assert!(world.settle().is_some());
    let slot = world.server.files().into_iter().find(|x| x.name == "slot.txt").expect("slot.txt went up").id;
    let chain: Vec<String> = world.server.all_versions().into_iter().filter(|v| v.file_id == slot).map(|v| v.sha256).collect();
    assert!(
        chain.contains(&jd_sim::sha256_hex(A)) && chain.contains(&jd_sim::sha256_hex(B)),
        "the reading of a save put both bodies in one history before any swap"
    );
    world.swap_names_by_chaos("box", "slot.txt", "other.txt");
    let mixes = swap_mixes(&world, seed, Some(&custody));
    assert_eq!(
        (mixes.held.len(), mixes.excused_before_swap),
        (0, 1),
        "a mix both of whose bodies were up before the swap is not the swap's: {:?}",
        mixes.held
    );
}

/// ...but a body that reaches the history only after the swap fires, though
/// the other was up before it: the excuse asks the server, both bodies.
#[test]
fn the_chain_oracle_charges_a_swap_with_a_body_sent_after_it() {
    let seed = 9_941;
    let world = World::of(seed, &[("box", Platform::Linux)]);
    let custody = Custody::default();
    let boxx = world.device("box");
    const A: &[u8] = b"the body that went up before the swap";
    const B: &[u8] = b"the body that went up after the swap";
    boxx.fs.user_write("f.txt", A);
    boxx.fs.user_write("g.txt", B);
    assert!(world.settle().is_some());
    let f = world.server.files().into_iter().find(|x| x.name == "f.txt").expect("f went up").id;
    world.swap_names_by_chaos("box", "f.txt", "g.txt");
    world.server.seed_version(f, B);
    let mixes = swap_mixes(&world, seed, Some(&custody));
    assert_eq!(
        (mixes.held.len(), mixes.excused_before_swap),
        (1, 0),
        "a body sent after the swap must fire: {:?}",
        mixes.held
    );
}

/// ...and a mix older than the swap is charged to it again the moment the
/// entity takes either body after it: a misread side of the swap puts that
/// body back in as a new version, an older copy of it notwithstanding.
#[test]
fn the_chain_oracle_charges_a_swap_with_a_body_taken_again_after_it() {
    let seed = 9_940;
    let world = World::of(seed, &[("box", Platform::Linux)]);
    let custody = Custody::default();
    let boxx = world.device("box");
    const A: &[u8] = b"body A, first at f.txt";
    const B: &[u8] = b"body B, the other file";
    boxx.fs.user_write("f.txt", A);
    boxx.fs.user_write("g.txt", B);
    assert!(world.settle().is_some());
    let f = world.server.files().into_iter().find(|x| x.name == "f.txt").expect("f went up").id;
    world.server.seed_version(f, B);
    world.swap_names_by_chaos("box", "f.txt", "g.txt");
    world.server.seed_version(f, A);
    let mixes = swap_mixes(&world, seed, Some(&custody));
    assert_eq!(
        (mixes.held.len(), mixes.excused_before_swap),
        (1, 0),
        "a body taken again after the swap must fire: {:?}",
        mixes.held
    );
}

/// Kill2 75157: a plain file the chaos swapper carried into a vault was being
/// converted, the user deleted the vault folder with the converted copy in it,
/// and the record the conversion had taken the file from was folded together
/// with a never-sent file a swap had left at its old name: one history held
/// both bodies the swap had separated.
#[test]
fn frozen_a_record_owning_no_file_takes_no_never_sent_file_seed() {
    for swaps in [Swaps::On, Swaps::Off] {
        workload_core_with(75_157, 30, &[("mac", Platform::MacOs), ("pc", Platform::Windows)], true, Vault::FolderRings, true, Names::Ordinary, swaps);
    }
}

/// Kill2 75391: a sealed file saved in a vault waited to go up while a held
/// file's move -- its answer lost -- landed on the same name there; sent under
/// it, the server held one real name twice in one vault folder, and with the
/// held file outside the vault on both devices nothing ever met the two.
#[test]
fn frozen_a_waiting_sealed_upload_clears_a_name_held_since_seed() {
    for swaps in [Swaps::On, Swaps::Off] {
        workload_core_with(75_391, 30, &[("mac", Platform::MacOs), ("pc", Platform::Windows)], true, Vault::FolderRings, true, Names::Ordinary, swaps);
    }
}

/// Kill2 85323: a folder swap's park on pc outlived a pass that died with its
/// finish in flight. The walk does not go into a scratch directory, so the
/// parked folder's sealed file read as deleted and its sealed copy was trashed
/// on the server; a swap then carried the file out of the vault and it went up
/// in the clear as a new file.
#[test]
fn frozen_a_park_outliving_its_pass_loses_nothing_seed() {
    for swaps in [Swaps::On, Swaps::Off] {
        workload_core_with(85_323, 30, &[("mac", Platform::MacOs), ("pc", Platform::Windows)], true, Vault::FolderRings, true, Names::Ordinary, swaps);
    }
}

/// Fresh seeds whose sealed bodies were carried out of the vault by the
/// workload before any engine could know them sealed, the same bytes later
/// listed in a vault in another file (a copy beside the original, or the body
/// written on another device). Witness of those worlds, every oracle on.
#[test]
fn frozen_a_body_carried_out_before_it_was_known_is_plain_seed() {
    for (seed, steps, devices, kills) in [
        (85_127, 30, vec![("mac", Platform::MacOs), ("pc", Platform::Windows)], true),
        (85_317, 30, vec![("mac", Platform::MacOs), ("pc", Platform::Windows)], true),
        (85_618, 40, vec![("mac", Platform::MacOs), ("pc", Platform::Windows), ("disk", Platform::Decomposing)], false),
    ] {
        workload_core_with(seed, steps, &devices, true, Vault::FolderRings, kills, Names::Ordinary, Swaps::On);
    }
}

/// clean2 84369: a folder renamed on one device and deleted on the other came
/// back as a new folder at the user's name (`restore_remotely`), the file in
/// it re-sent with it. Witness of that world, every oracle on.
#[test]
fn frozen_a_folder_minted_in_a_deleted_ones_place_keeps_its_files_seed() {
    for swaps in [Swaps::On, Swaps::Off] {
        workload_core_with(84_369, 40, &[("laptop", Platform::Linux), ("desktop", Platform::Linux)], false, Vault::FolderRings, false, Names::Ordinary, swaps);
    }
}

/// The sealed oracle's excuse for a body carried out before it was known, by
/// hand, both ways. Carried out of the vault before any scan saw it, a file is
/// plain (owner decision Q4), and its bytes going up in the clear do not fire
/// -- though a copy with the same bytes is then saved in the vault and listed.
/// Carried out AFTER a scan listed it in the vault, the same bytes standing
/// plain on the server still fire.
#[test]
fn the_sealed_oracle_excuses_only_a_body_carried_out_before_it_was_known() {
    let seed = 9_931;
    let world = sweep_world(seed, &[("laptop", Platform::Linux), ("desktop", Platform::Linux)], 0, false, Vault::FolderRings);
    let laptop = world.device("laptop");
    laptop.fs.user_write("Plain/p.txt", b"a plain file the swap trades with");
    assert!(world.settle().is_some());
    let early = b"saved in the vault and carried out before any scan";
    laptop.fs.user_write(&format!("{VAULT_ROOT}/a.txt"), early);
    world.swap_names_by_chaos("laptop", &format!("{VAULT_ROOT}/a.txt"), "Plain/p.txt");
    laptop.fs.user_write(&format!("{VAULT_ROOT}/Copy of a.txt"), early);
    assert!(world.settle().is_some());
    assert!(
        world.server.files().iter().any(|f| !f.encrypted && f.sha256 == jd_sim::sha256_hex(early)),
        "the premise: the carried-out bytes went up plain"
    );
    assert_sealed_content_never_reached_the_clear(&world, seed);

    let late = b"saved in the vault, listed there, then carried out";
    laptop.fs.user_write(&format!("{VAULT_ROOT}/b.txt"), late);
    assert!(world.settle().is_some());
    laptop.fs.user_write("Plain/q.txt", b"another plain file to trade with");
    assert!(world.settle().is_some());
    world.swap_names_by_chaos("laptop", &format!("{VAULT_ROOT}/b.txt"), "Plain/q.txt");
    assert!(world.settle().is_some());
    assert_sealed_content_never_reached_the_clear(&world, seed);
    world.server.seed_file(None, "leaked.dat", late);
    let verdict = std::panic::catch_unwind(std::panic::AssertUnwindSafe(|| {
        assert_sealed_content_never_reached_the_clear(&world, seed)
    }));
    assert!(verdict.is_err(), "the oracle excused a body carried out after a scan had listed it in the vault");
}

/// The custody oracle joins two folders only where the engine minted the
/// second in the first's place. By hand, both ways, in clean2 84369's shape:
/// the user writes a file on the laptop into a folder the desktop only ever
/// downloaded, so the desktop's directory is no handle of the workload's.
/// Deleted on the laptop and renamed on the desktop, the folder comes back as
/// a new folder at the desktop user's name with the file re-sent into it: the
/// file stands where the user put it, and nothing fires. The desktop's
/// directory re-bound instead to a folder that already existed -- by editing
/// its records, as a confused engine would -- is a misplacement, and fires
/// though the first folder is gone.
#[test]
fn the_custody_oracle_joins_only_a_folder_minted_in_a_gone_ones_place() {
    for rebound in [false, true] {
        let seed = 9_930 + rebound as u64;
        let world = World::of(seed, &[("laptop", Platform::Linux), ("desktop", Platform::Linux)]);
        let laptop = world.device("laptop");
        let desktop = world.device("desktop");
        laptop.fs.user_write("Other/other.txt", b"the other folder's own file");
        assert!(world.settle().is_some());
        let mut custody = Custody::default();
        for (di, d) in world.devices.iter().enumerate() {
            custody.adopt_standing(di, d);
            custody.learn(di, d, false);
        }
        let body = b"the body that belongs in Docs";
        laptop.fs.user_write("Docs/keep.txt", body);
        custody.wrote(0, laptop, "Docs/keep.txt", body);
        assert!(world.settle().is_some());
        for (di, d) in world.devices.iter().enumerate() {
            custody.learn(di, d, false);
        }
        let docs = world.server.folder_id_at("Docs").unwrap();
        let other = world.server.folder_id_at("Other").unwrap();
        if !rebound {
            custody.removing(0, laptop, "Docs");
            laptop.fs.user_remove("Docs");
            world.pass(laptop);
            desktop.fs.user_rename("Docs", "Docs renamed");
            assert!(world.settle().is_some());
            for (di, d) in world.devices.iter().enumerate() {
                custody.learn(di, d, false);
            }
            let remade = world.server.folder_id_at("Docs renamed").expect("the premise: the folder came back at the user's name");
            assert_ne!(remade, docs, "the premise: a new folder");
            assert!(
                world.server.files().iter().any(|f| !f.trashed && f.folder == Some(remade) && f.name == "keep.txt"),
                "the premise: the file was re-sent into it"
            );
            assert_every_file_is_in_a_folder_the_user_put_it_in(&world, &custody, seed);
            continue;
        }
        let keep = world.server.files().into_iter().find(|f| f.name == "keep.txt").unwrap();
        world.server.action("drive_move", &serde_json::json!({ "entity_type": "file", "entity_id": keep.id, "parent_id": other })).unwrap();
        world.server.action("drive_trash", &serde_json::json!({ "entity_type": "folder", "entity_id": docs })).unwrap();
        let mut d = desktop.store.get_entry(jd_core::EntityId::folder(docs)).unwrap().unwrap();
        d.remote_deleted = true;
        desktop.store.put_entry(&d).unwrap();
        let mut o = desktop.store.get_entry(jd_core::EntityId::folder(other)).unwrap().unwrap();
        o.local_name = Some("Docs".into());
        o.synced_placement = Some(jd_core::model::Placement { parent: None, name: "Docs".into() });
        desktop.store.put_entry(&o).unwrap();
        for (di, d) in world.devices.iter().enumerate() {
            custody.learn(di, d, false);
        }
        assert!(custody.successors.get(&docs).map_or(true, |s| !s.iter().any(|(n, _)| *n == other)), "a known folder was joined as a successor");
        let verdict = std::panic::catch_unwind(std::panic::AssertUnwindSafe(|| {
            assert_every_file_is_in_a_folder_the_user_put_it_in(&world, &custody, seed)
        }));
        assert!(verdict.is_err(), "the oracle passed a file re-bound into a folder that already existed");
    }
}

/// Fresh seeds where a record took a file no scan had seen as its own save
/// after the user destroyed its own file between two pass points -- a save by
/// rename (hostile2 84766), or the file a swap had carried away deleted
/// (plat3 85640) -- and was then moved by a swap on another device. Witness of
/// those worlds, every oracle on.
#[test]
fn frozen_a_body_a_record_took_unseen_moves_with_it_seed() {
    workload_core_with(84_766, 30, &[("laptop", Platform::Linux), ("desktop", Platform::Linux)], true, Vault::FolderRings, false, Names::Ordinary, Swaps::On);
    workload_core_with(
        85_640,
        40,
        &[("mac", Platform::MacOs), ("pc", Platform::Windows), ("disk", Platform::Decomposing)],
        true,
        Vault::FolderRings,
        false,
        Names::Ordinary,
        Swaps::On,
    );
}

/// The custody oracle's reading of an unseen save, by hand, in 85640's shape.
/// On the laptop a swap trades x.txt for a file never scanned and the user
/// deletes the file the swap carried away: the record left at x.txt takes the
/// stranger's bytes as its own save, as no scan could tell otherwise. The
/// desktop, still holding x.txt's old bytes, swaps it into another folder,
/// and the new bytes follow it there. The file stands where the user's swap
/// put it; nothing fires. The same bytes standing in that folder WITHOUT a
/// reading that took them -- carried there by the server's hand -- still fire.
#[test]
fn the_custody_oracle_follows_a_save_no_scan_could_see() {
    for unseen in [true, false] {
        let seed = 9_925 + unseen as u64;
        let world = World::of(seed, &[("laptop", Platform::Linux), ("desktop", Platform::Linux)]);
        let laptop = world.device("laptop");
        let mut custody = Custody::default();
        for (di, d) in world.devices.iter().enumerate() {
            custody.adopt_standing(di, d);
            custody.learn(di, d, false);
        }
        let mine = b"x.txt's own bytes";
        let theirs = b"z.txt's own bytes";
        let stranger = b"a file no scan here has seen";
        laptop.fs.user_write("A/x.txt", mine);
        custody.wrote(0, laptop, "A/x.txt", mine);
        laptop.fs.user_write("D/z.txt", theirs);
        custody.wrote(0, laptop, "D/z.txt", theirs);
        assert!(world.settle().is_some());
        for (di, d) in world.devices.iter().enumerate() {
            custody.learn(di, d, false);
        }
        let x = world.server.files().into_iter().find(|f| f.name == "x.txt").unwrap().id;
        let d = world.server.folder_id_at("D").unwrap();
        laptop.fs.user_write("C/new.txt", stranger);
        custody.wrote(0, laptop, "C/new.txt", stranger);
        if unseen {
            world.swap_names_by_chaos("laptop", "A/x.txt", "C/new.txt");
            custody.note_swaps(&world);
            custody.removing(0, laptop, "C/new.txt");
            laptop.fs.user_remove("C/new.txt");
            world.swap_names_by_chaos("desktop", "A/x.txt", "D/z.txt");
            custody.note_swaps(&world);
        }
        world.pass(laptop);
        for (di, dev) in world.devices.iter().enumerate() {
            custody.learn(di, dev, false);
        }
        if !unseen {
            // The stranger's bytes put into x.txt by hand on the server, and
            // x.txt moved into D: no reading took them, no swap carried them.
            let new = world.server.files().into_iter().find(|f| f.name == "new.txt").unwrap();
            world.server.action("drive_move", &serde_json::json!({ "entity_type": "file", "entity_id": new.id, "parent_id": d })).unwrap();
        }
        assert!(world.settle().is_some(), "never settled");
        for (di, dev) in world.devices.iter().enumerate() {
            custody.learn(di, dev, true);
        }
        let stands: Vec<_> = world.server.files().into_iter().filter(|f| !f.trashed && f.sha256 == jd_sim::sha256_hex(stranger)).collect();
        if unseen {
            assert!(
                stands.iter().any(|f| f.id == x && f.folder == Some(d)),
                "the premise: x.txt took the stranger's bytes and stands in D: {stands:?}"
            );
            assert_every_file_is_in_a_folder_the_user_put_it_in(&world, &custody, seed);
        } else {
            assert!(stands.iter().any(|f| f.folder == Some(d)), "the premise: the bytes stand in D: {stands:?}");
            let verdict = std::panic::catch_unwind(std::panic::AssertUnwindSafe(|| {
                assert_every_file_is_in_a_folder_the_user_put_it_in(&world, &custody, seed)
            }));
            assert!(verdict.is_err(), "the oracle passed bytes moved into a folder by a hand no reading explains");
        }
    }
}

/// Kill2 95329: while mac held a vault folder in a park, the workload's swap
/// traded the vault's file inside the park with a ring file outside it. With
/// the park's records held blind, the ring record read the vault file at its
/// name as its own edit and sent its plaintext. Witness of that world, every
/// oracle on.
#[test]
fn frozen_a_file_traded_out_of_a_standing_park_is_followed_seed() {
    workload_core_with(95_329, 30, &[("mac", Platform::MacOs), ("pc", Platform::Windows)], true, Vault::FolderRings, true, Names::Ordinary, Swaps::On);
}

/// Hostile2 94649: on the laptop the user's swap carried a record's file
/// away and the user then removed the folder holding it, so the record read
/// a file no scan had seen as its own save -- and a swap made while that pass
/// ran moved the bound file on. The unseen reading is read against the bound
/// file's bytes, found by its identity, and the mix it made is excused.
/// Witness of that world, every oracle on.
#[test]
fn frozen_an_unseen_save_whose_file_moved_on_mid_pass_seed() {
    workload_core_with(94_649, 30, &[("laptop", Platform::Linux), ("desktop", Platform::Linux)], true, Vault::FolderRings, false, Names::Ordinary, Swaps::On);
}

/// Plat3 95424: on the pc a plain file and a vault file traded places, the
/// plain file going up sealed as a new file that replaces it and the vault
/// file held outside its vault at the plain file's name; a peer's edit then
/// beat the plain file's trash. The plain file comes back and waits for the
/// held file's name instead of standing down on it every pass. Witness of
/// that world, every oracle on.
#[test]
fn frozen_a_conversion_lost_to_an_edit_waits_for_a_held_name_seed() {
    workload_core_with(95_424, 40, &[("mac", Platform::MacOs), ("pc", Platform::Windows), ("disk", Platform::Decomposing)], true, Vault::FolderRings, false, Names::Ordinary, Swaps::On);
}

/// Plat3 95595: on the pc a sealed file saved in a vault and carried into a
/// plain folder before it was sent stood in that folder when the server moved
/// the folder to a name this disk could not give it. The give-up carries the
/// held file out beside the folder instead of waiting for an upload that
/// never comes. Witness of that world, every oracle on.
#[test]
fn frozen_a_folder_given_up_does_not_wait_on_a_held_never_sent_file_seed() {
    workload_core_with(95_595, 40, &[("mac", Platform::MacOs), ("pc", Platform::Windows), ("disk", Platform::Decomposing)], true, Vault::FolderRings, false, Names::Ordinary, Swaps::On);
}

/// Plat3 95631: on the disk a file went up and, in the same pass, a swap
/// carried it off its path; its own file was then destroyed and a file no
/// scan had seen stood at its path, read as its save. The reading is noted
/// from the pass that first bound the record, and the mix it made is excused.
/// Witness of that world, every oracle on.
#[test]
fn frozen_a_record_bound_in_the_pass_a_swap_moved_its_file_seed() {
    workload_core_with(95_631, 40, &[("mac", Platform::MacOs), ("pc", Platform::Windows), ("disk", Platform::Decomposing)], true, Vault::FolderRings, false, Names::Ordinary, Swaps::On);
}

/// Kill2 95117: on the pc a file the server had trashed went up again as a
/// new file beside another at its name, the answer was lost, and the retry
/// took the new file as its own after the feed had named it. The record is
/// the live file's, and the copy here stays. Witness of that world, every
/// oracle on.
#[test]
fn frozen_a_trashed_file_sent_again_and_adopted_stays_here_seed() {
    workload_core_with(95_117, 30, &[("mac", Platform::MacOs), ("pc", Platform::Windows)], true, Vault::FolderRings, true, Names::Ordinary, Swaps::On);
}

/// Plat3 95640: on the pc a vault file never downloaded there was renamed to
/// a numbered name, and the user saved a file at that name while its download
/// was landing, then swapped that file into another folder. The file saved
/// there is the user's own, never the record's, and the record stays in the
/// folder the user put it in. Witness of that world, every oracle on.
#[test]
fn frozen_a_rename_of_a_file_never_placed_here_agrees_on_nothing_seed() {
    workload_core_with(95_640, 40, &[("mac", Platform::MacOs), ("pc", Platform::Windows), ("disk", Platform::Decomposing)], true, Vault::FolderRings, false, Names::Ordinary, Swaps::On);
}

/// Plat3 75402: on the mac a plain file carried into a vault was set aside
/// within the vault for a peer's sealed file of the same name while its
/// sealed upload was still on its way. The conversion stands, and no plain
/// copy is left on the server. Witness of that world, every oracle on.
#[test]
fn frozen_a_carried_file_set_aside_within_its_vault_leaves_no_plain_copy_seed() {
    workload_core_with(75_402, 40, &[("mac", Platform::MacOs), ("pc", Platform::Windows), ("disk", Platform::Decomposing)], true, Vault::FolderRings, false, Names::Ordinary, Swaps::On);
}

/// Kill2 75125: the same on the mac of the kill arm, with deaths between
/// passes. Witness of that world, every oracle on.
#[test]
fn frozen_a_carried_file_in_the_kill_arm_leaves_no_plain_copy_seed() {
    workload_core_with(75_125, 30, &[("mac", Platform::MacOs), ("pc", Platform::Windows)], true, Vault::FolderRings, true, Names::Ordinary, Swaps::On);
}

/// FAT kill2 75102 (Linux and macOS FAT kinds): on the pc a sealed file a
/// swap carried out of its vault into a plain folder was held there when the
/// server trashed that folder; the folder's local trash carries it out beside
/// the folder rather than taking it as the server's own, and its sealed copy,
/// with the edit another device made to it, stays live. Witness of that
/// world, every oracle on but one: the same world, later, has the mac read a
/// plain ring file as a sealed one carried out of its parked vault, hold it
/// and trash its plain copy with its folder, which the trash oracle names
/// (B1's family A, open).
#[test]
fn frozen_a_file_held_in_a_trashed_folder_on_fat_is_carried_out_seed() {
    for kind in [jd_sim::FileIds::MountSession, jd_sim::FileIds::DataCluster] {
        FAT_DISK_HERE.with(|m| m.set(Some(kind)));
        let run = std::panic::catch_unwind(|| {
            red_only_on(
                &["no_file_trashed_without_a_delete_that_reached_it"],
                "the trash oracle did not fire on frozen 75102 on FAT: B1's family A is fixed, \
                 remove red_only_on from this pin",
                || {
                    workload_core_with(75_102, 30, &[("mac", Platform::MacOs), ("pc", Platform::Windows)], true, Vault::FolderRings, true, Names::Ordinary, Swaps::On);
                },
            );
        });
        FAT_DISK_HERE.with(|m| m.set(None));
        if let Err(e) = run {
            std::panic::resume_unwind(e);
        }
    }
}

/// Kill2 75126 on a Linux stick: a swap made while a pass ran carried a file
/// off its path after that pass's scan had read the disk, and the user saved
/// over it before the next pass. No look saw it moved and unchanged, so the
/// engine had nothing to follow it by, and its record's trash is the
/// unfollowable one -- the look counts from its scan, not its end. Witness of
/// that world, every oracle on.
#[test]
fn frozen_a_move_made_while_a_pass_ran_is_past_that_look_seed() {
    FAT_DISK_HERE.with(|m| m.set(Some(jd_sim::FileIds::MountSession)));
    let run = std::panic::catch_unwind(|| {
        workload_core_with(75_126, 30, &[("mac", Platform::MacOs), ("pc", Platform::Windows)], true, Vault::FolderRings, true, Names::Ordinary, Swaps::On);
    });
    FAT_DISK_HERE.with(|m| m.set(None));
    if let Err(e) = run {
        std::panic::resume_unwind(e);
    }
}

/// Kill2 75101 with births hidden: a file a ring trade and a swap carried
/// into the vault was saved over there before any pass saw it moved. Ids
/// with no birth are a tie-break to the engine, never a file's identity, so
/// the trash oracle binds a record by its path and bytes there, and the
/// record's trash is the unfollowable one. Witness of that world, every
/// oracle on.
#[test]
fn frozen_a_record_is_bound_by_its_path_where_ids_only_break_ties_seed() {
    BIRTHS_HIDDEN_HERE.with(|b| b.set(true));
    let run = std::panic::catch_unwind(|| {
        workload_core_with(75_101, 30, &[("mac", Platform::MacOs), ("pc", Platform::Windows)], true, Vault::FolderRings, true, Names::Ordinary, Swaps::On);
    });
    BIRTHS_HIDDEN_HERE.with(|b| b.set(false));
    if let Err(e) = run {
        std::panic::resume_unwind(e);
    }
}

/// Kill2 75276: a plain file carried into a vault was sent up sealed there
/// while its plain record still held it, and a swap then carried it on into
/// another vault, where it was sent again and the first sealed copy trashed.
/// That trash is the user's move across a vault's edge, not a delete nobody
/// made. Witness of that world, every oracle on.
#[test]
fn frozen_a_sealed_copy_carried_on_into_another_vault_is_the_users_move_seed() {
    workload_core_with(75_276, 30, &[("mac", Platform::MacOs), ("pc", Platform::Windows)], true, Vault::FolderRings, true, Names::Ordinary, Swaps::On);
}

/// Plat3 75533: a file carried into a vault was bound to its plain record
/// and then to a sealed one only after the user had stopped acting, at pass
/// points that all bear one stamp. The sealed binding is still later, by the
/// order the pass points came in, and the plain copy's trash is the user's
/// carry. Witness of that world, every oracle on.
#[test]
fn frozen_a_carry_bound_after_the_user_stopped_is_still_later_seed() {
    workload_core_with(75_533, 40, &[("mac", Platform::MacOs), ("pc", Platform::Windows), ("disk", Platform::Decomposing)], true, Vault::FolderRings, false, Names::Ordinary, Swaps::On);
}

/// Clean2 74014 on a Windows stick: the desktop rotated the ring folders'
/// names through the parked vault, read the old plain folder as gone and its
/// directory as a new one, and moved a file into the new one -- while the
/// laptop's move of that file into the old folder reached the server first.
/// The server's half no longer lands the file in the folder the desktop is
/// deleting: it stays where the desktop has it, and the folder's trash waits
/// for it to leave. Witness of that world, every oracle on.
#[test]
fn frozen_a_file_moved_out_of_a_folder_deleted_here_is_not_handed_back_seed() {
    FAT_DISK_HERE.with(|m| m.set(Some(jd_sim::FileIds::DirectorySlot)));
    let run = std::panic::catch_unwind(|| {
        workload_core_with(74_014, 40, &[("laptop", Platform::Linux), ("desktop", Platform::Linux)], false, Vault::FolderRings, false, Names::Ordinary, Swaps::On);
    });
    FAT_DISK_HERE.with(|m| m.set(None));
    if let Err(e) = run {
        std::panic::resume_unwind(e);
    }
}

/// Plat3 75424 on a Linux stick, swaps off: the mac deletes a plain ring
/// folder (a rotation through the parked vault, read as a delete), and a
/// peer's move of a file the mac never moved lands that file in it on the
/// server. The file stays where the mac has it instead of going to the
/// trash with the folder. Witness of that world, every oracle on.
#[test]
fn frozen_a_file_only_a_peer_moved_into_a_folder_deleted_here_stays_seed() {
    FAT_DISK_HERE.with(|m| m.set(Some(jd_sim::FileIds::MountSession)));
    let run = std::panic::catch_unwind(|| {
        workload_core_with(75_424, 40, &[("mac", Platform::MacOs), ("pc", Platform::Windows), ("disk", Platform::Decomposing)], true, Vault::FolderRings, false, Names::Ordinary, Swaps::Off);
    });
    FAT_DISK_HERE.with(|m| m.set(None));
    if let Err(e) = run {
        std::panic::resume_unwind(e);
    }
}

/// kill2 75109 on a Windows FAT stick: a swap carried a plain file into the
/// parked vault, and a rotation inside it moved the bytes its sealed stand-in
/// holds to another name, putting another file at the stand-in's. Read by
/// its path, the stand-in was forgotten as a file created and removed again,
/// its source's hold lapsed, and the plain copy went to the server's trash
/// while its bytes stood in the vault. The stand-in follows its bytes.
/// Witness of that world, every oracle on.
#[test]
fn frozen_a_stand_in_rotated_within_a_parked_vault_keeps_its_hold_seed() {
    FAT_DISK_HERE.with(|m| m.set(Some(jd_sim::FileIds::DirectorySlot)));
    let run = std::panic::catch_unwind(|| {
        workload_core_with(75_109, 30, &[("mac", Platform::MacOs), ("pc", Platform::Windows)], true, Vault::FolderRings, true, Names::Ordinary, Swaps::On);
    });
    FAT_DISK_HERE.with(|m| m.set(None));
    if let Err(e) = run {
        std::panic::resume_unwind(e);
    }
}

/// kill2 75118 on a Windows FAT stick: the same with the stand-in's bytes
/// carried back out to its source's own path, where a sealed file held
/// outside its vault was read as holding them. The stand-in follows them
/// out, which is its source's file back (an undo), and the plain copy stays.
/// Witness of that world, every oracle on.
#[test]
fn frozen_a_stand_in_carried_back_out_of_a_parked_vault_is_its_source_seed() {
    FAT_DISK_HERE.with(|m| m.set(Some(jd_sim::FileIds::DirectorySlot)));
    let run = std::panic::catch_unwind(|| {
        workload_core_with(75_118, 30, &[("mac", Platform::MacOs), ("pc", Platform::Windows)], true, Vault::FolderRings, true, Names::Ordinary, Swaps::On);
    });
    FAT_DISK_HERE.with(|m| m.set(None));
    if let Err(e) = run {
        std::panic::resume_unwind(e);
    }
}

/// kill2 75122 on a Windows FAT stick: the same undo, onto the path where a
/// sealed file is held outside its vault. With only the stand-in followed,
/// the held file's path held another record's file, it read as deleted, and
/// its sealed copy went to the trash. A held file away from its path follows
/// its bytes too. Witness of that world, every oracle on.
#[test]
fn frozen_a_held_file_whose_path_a_stand_in_takes_back_follows_its_bytes_seed() {
    FAT_DISK_HERE.with(|m| m.set(Some(jd_sim::FileIds::DirectorySlot)));
    let run = std::panic::catch_unwind(|| {
        workload_core_with(75_122, 30, &[("mac", Platform::MacOs), ("pc", Platform::Windows)], true, Vault::FolderRings, true, Names::Ordinary, Swaps::On);
    });
    FAT_DISK_HERE.with(|m| m.set(None));
    if let Err(e) = run {
        std::panic::resume_unwind(e);
    }
}

/// plain2 75288 with births hidden: a file its user moved onto a name the
/// server gives another file was set aside beside it for that file's
/// download. The downloaded file's bytes were shared with a copy elsewhere,
/// so they named nobody, and the set-aside file read as its record's backup
/// and the download as that record's save; the downloaded file's own record
/// read as deleted and went to the trash. The record at home there by its
/// agreed content owns the file. Witness of that world, every oracle on.
#[test]
fn frozen_a_file_set_aside_for_a_download_is_not_its_records_backup_seed() {
    BIRTHS_HIDDEN_HERE.with(|b| b.set(true));
    let run = std::panic::catch_unwind(|| {
        workload_core_with(75_288, 30, &[("laptop", Platform::Linux), ("desktop", Platform::Linux)], true, Vault::None, false, Names::Ordinary, Swaps::On);
    });
    BIRTHS_HIDDEN_HERE.with(|b| b.set(false));
    if let Err(e) = run {
        std::panic::resume_unwind(e);
    }
}

/// plat3 75414 with births hidden: two plain records claimed one file, and
/// one went to the trash. It rides on the same ownership test: knocked out,
/// the loss comes back. Witness of that world, every oracle on.
#[test]
fn frozen_two_records_wanting_one_path_leave_it_to_the_one_at_home_seed() {
    BIRTHS_HIDDEN_HERE.with(|b| b.set(true));
    let run = std::panic::catch_unwind(|| {
        workload_core_with(75_414, 40, &[("mac", Platform::MacOs), ("pc", Platform::Windows), ("disk", Platform::Decomposing)], true, Vault::FolderRings, false, Names::Ordinary, Swaps::On);
    });
    BIRTHS_HIDDEN_HERE.with(|b| b.set(false));
    if let Err(e) = run {
        std::panic::resume_unwind(e);
    }
}

/// plain2 75299 on a Windows FAT stick, read by the bytes alone: two files
/// went to the trash, and with the same ownership test knocked out they go
/// again. Witness of that world, every oracle on.
#[test]
fn frozen_a_file_set_aside_for_a_download_on_a_stick_is_not_its_records_backup_seed() {
    FAT_DISK_HERE.with(|m| m.set(Some(jd_sim::FileIds::DirectorySlot)));
    let run = std::panic::catch_unwind(|| {
        workload_core_with(75_299, 30, &[("laptop", Platform::Linux), ("desktop", Platform::Linux)], true, Vault::None, false, Names::Ordinary, Swaps::On);
    });
    FAT_DISK_HERE.with(|m| m.set(None));
    if let Err(e) = run {
        std::panic::resume_unwind(e);
    }
}

/// hostile2 74413 on a Windows FAT stick, swaps on: a file went to the
/// trash with no delete behind it and its bytes were sent again under a new
/// id. It rides on the same ownership test: knocked out, the loss comes
/// back. Witness of that world, every oracle on.
#[test]
fn frozen_a_swap_leaves_a_path_to_the_record_at_home_there_seed() {
    FAT_DISK_HERE.with(|m| m.set(Some(jd_sim::FileIds::DirectorySlot)));
    let run = std::panic::catch_unwind(|| {
        workload_core_with(74_413, 30, &[("laptop", Platform::Linux), ("desktop", Platform::Linux)], true, Vault::FolderRings, false, Names::Ordinary, Swaps::On);
    });
    FAT_DISK_HERE.with(|m| m.set(None));
    if let Err(e) = run {
        std::panic::resume_unwind(e);
    }
}

/// hostile2 74418 on a Windows FAT stick: the same. Witness of that world,
/// every oracle on.
#[test]
fn frozen_a_swap_leaves_a_path_to_the_record_at_home_there_on_a_second_seed() {
    FAT_DISK_HERE.with(|m| m.set(Some(jd_sim::FileIds::DirectorySlot)));
    let run = std::panic::catch_unwind(|| {
        workload_core_with(74_418, 30, &[("laptop", Platform::Linux), ("desktop", Platform::Linux)], true, Vault::FolderRings, false, Names::Ordinary, Swaps::On);
    });
    FAT_DISK_HERE.with(|m| m.set(None));
    if let Err(e) = run {
        std::panic::resume_unwind(e);
    }
}

/// clean2 74000 on a Windows FAT stick: a plain folder renamed, its only
/// file's bytes also standing as a copy in the parked vault. The file
/// followed the copy by path order, the folder read as deleted, and both
/// went to the trash. A file followed to another folder goes to the name it
/// kept. Witness of that world, every oracle on.
#[test]
fn frozen_a_renamed_folders_file_is_not_followed_to_a_copy_in_the_vault_seed() {
    FAT_DISK_HERE.with(|m| m.set(Some(jd_sim::FileIds::DirectorySlot)));
    let run = std::panic::catch_unwind(|| {
        workload_core_with(74_000, 40, &[("laptop", Platform::Linux), ("desktop", Platform::Linux)], false, Vault::FolderRings, false, Names::Ordinary, Swaps::On);
    });
    FAT_DISK_HERE.with(|m| m.set(None));
    if let Err(e) = run {
        std::panic::resume_unwind(e);
    }
}

/// kill2 75165 on strong disks, swaps off: a rotation of ring folders through
/// the vault. On pc a plain folder's directory is proven, id and birth, at a
/// path the server was giving another folder in the same pass. The chain
/// that reads it there refused the link, the folder was read as deleted, and
/// it went to the trash with its file. Where its own directory is proven is
/// where it is. Witness of that world, every oracle on.
#[test]
fn frozen_a_folder_proven_at_a_path_the_server_is_naming_is_not_deleted_seed() {
    let run = std::panic::catch_unwind(|| {
        workload_core_with(75_165, 30, &[("mac", Platform::MacOs), ("pc", Platform::Windows)], true, Vault::FolderRings, true, Names::Ordinary, Swaps::Off);
    });
    if let Err(e) = run {
        std::panic::resume_unwind(e);
    }
}

/// kill2 75162 on strong disks, swaps off: another rotation, a plain folder
/// trashed the same way, and the same proven-directory condition clears it.
/// Witness of that world, every oracle on.
#[test]
fn frozen_a_folder_proven_at_a_path_the_server_is_naming_is_not_deleted_on_a_second_seed() {
    let run = std::panic::catch_unwind(|| {
        workload_core_with(75_162, 30, &[("mac", Platform::MacOs), ("pc", Platform::Windows)], true, Vault::FolderRings, true, Names::Ordinary, Swaps::Off);
    });
    if let Err(e) = run {
        std::panic::resume_unwind(e);
    }
}

/// winname 123817 and 123832: the PC queues the download of a file the server
/// calls `memo-N ` (a trailing space), and before it runs the server gives a
/// sibling the literal name `memo-N%20` -- the escape of the first on Windows
/// -- which the PC already holds. Naming judged the newcomer the loser but let
/// its open download through; with no local name on record it landed under
/// the raw name, a file Windows programs cannot open and no record names, and
/// the PC never matched the server again. Landed under the escape instead, it
/// would take the sibling's slot and send the sibling's own name to a conflict
/// copy on every device. Neither: the newcomer is parked with its clash, and
/// the sibling keeps its name everywhere.
#[test]
fn frozen_a_download_open_when_its_name_clashes_stands_down_on_windows_seed() {
    for (seed, kept) in [(123_817, "memo-23%20"), (123_832, "Sub 1/memo-31%20")] {
        SERVER_PATHS_HERE.with(|s| *s.borrow_mut() = Some(Vec::new()));
        workload_core(
            seed,
            60,
            &[("mac", Platform::MacOs), ("pc", Platform::Windows), ("disk", Platform::Decomposing)],
            true,
            Vault::None,
            false,
            Names::WindowsHostile,
        );
        let server = SERVER_PATHS_HERE.with(|s| s.borrow_mut().take()).unwrap_or_default();
        assert!(server.iter().any(|p| p == kept), "{seed}: the sibling keeps its own name {kept:?} on the server: {server:?}");
        // The PC does not set the sibling aside to make room: no copy of it
        // is made from the PC. (Other devices' edit conflicts on it are the
        // workload's own, and stand on the base run too.)
        let copied = format!("{kept} (conflicted copy 2026-07-31 from pc");
        let renamed: Vec<_> = server.iter().filter(|p| p.starts_with(&copied)).collect();
        assert!(renamed.is_empty(), "{seed}: and the PC made no conflict copy of it: {renamed:?}");
    }
}

/// plat-three-hostile 42654, 42918 and 42933: two files with one body, traded
/// through a conflict name here while a peer moved the other onto that same
/// name. The peer's move landed on this file -- or its download adopted it --
/// because the bytes matched, and the next scan read this file's record as
/// deleted and trashed it on the server, a delete nobody made.
#[test]
fn frozen_a_move_onto_another_records_file_with_the_same_bytes_sets_it_aside_seed() {
    for seed in [42_654, 42_918, 42_933] {
        never_fires(&["no_file_trashed_without_a_delete_that_reached_it"], || {
            workload_core(
                seed,
                30,
                &[("linux", Platform::Linux), ("mac", Platform::MacOs), ("pc", Platform::Windows)],
                true,
                Vault::None,
                false,
                Names::Ordinary,
            );
        });
    }
}

/// kill2 75102: the user moved a synced file into a vault this device holds
/// no key for, so a new record was minted to claim it, replacing the old one,
/// and its upload reached the server. Downloading that upload back, the file
/// here still read as the old record's own -- sent and live -- and was set
/// aside, so the same bytes went up a second time as a new file the user never
/// made. The file is the replacement's: the download adopts it.
#[test]
fn frozen_a_download_of_a_replacements_own_upload_adopts_its_file_seed() {
    SERVER_PATHS_HERE.with(|s| *s.borrow_mut() = Some(Vec::new()));
    workload_core_with(
        75_102,
        30,
        &[("mac", Platform::MacOs), ("pc", Platform::Windows)],
        true,
        Vault::FolderRings,
        true,
        Names::Ordinary,
        Swaps::On,
    );
    let server = SERVER_PATHS_HERE.with(|s| s.borrow_mut().take()).unwrap_or_default();
    // The vault's names are sealed on the server: count what stands in it.
    // Two files: the moved one, once, and the PC's own conflict copy.
    let in_vault: Vec<_> = server.iter().filter(|p| p.starts_with("ring-2/")).collect();
    assert_eq!(in_vault.len(), 2, "the moved file stands once on the server, not uploaded a second time: {in_vault:?}");
}

/// plat3 75664: on the disk device a hand saved a record's own file where the
/// shared path map names another file, then traded it into another folder;
/// the server's next version of the record followed it there. Credited by
/// the path map, the save lent that version nothing and the check read it as
/// misplaced. Every oracle, as the arm runs it.
#[test]
fn frozen_a_harness_save_is_credited_to_the_file_it_was_written_to_seed() {
    workload_core_with(
        75_664,
        40,
        &[("mac", Platform::MacOs), ("pc", Platform::Windows), ("disk", Platform::Decomposing)],
        true,
        Vault::FolderRings,
        false,
        Names::Ordinary,
        Swaps::On,
    );
}

/// winname 123909: the disk device sends the create for a new folder `Sub 3`,
/// and the answer is lost. The user then drops `Sub 3` into `Contested
/// Folder`, which another device has deleted. On the next pass the retry is
/// answered with the folder the first attempt made, at the top, and the
/// trash of `Contested Folder` runs in the same pass -- before any scan has
/// seen that `Sub 3` stands somewhere its agreement does not say -- and took
/// it whole. The next scan read `Sub 3` and everything in it as deleted here
/// and trashed them on the server.
#[test]
fn frozen_a_folder_created_on_a_retry_where_it_no_longer_stands_is_not_trashed_seed() {
    never_fires(&["no_file_trashed_without_a_delete_that_reached_it"], || {
        workload_core(
            123_909,
            60,
            &[("mac", Platform::MacOs), ("pc", Platform::Windows), ("disk", Platform::Decomposing)],
            true,
            Vault::None,
            false,
            Names::WindowsHostile,
        );
    });
}

/// plat-four-long 43211: a folder the server deleted is parked aside under a
/// scratch name for its trash to take, and its trash stands down because a
/// folder was moved into it unseen. Dropped, the trash stopped holding the
/// park live, and the walk swept the park as litter with the user's unsent
/// edits inside. Every oracle, as the arm runs it.
#[test]
fn frozen_a_trash_that_stands_down_for_a_folder_moved_in_keeps_its_park_seed() {
    workload_core(
        43_211,
        80,
        &[
            ("linux", Platform::Linux),
            ("mac", Platform::MacOs),
            ("pc", Platform::Windows),
            ("disk", Platform::Decomposing),
        ],
        false,
        Vault::None,
        false,
        Names::Ordinary,
    );
}

/// killplat-mac-pc 81365: the Mac trashes a folder; the PC queues the trash of
/// a file in it and dies before running it, and the user edits that file in
/// place before the PC comes back. The trash ran on the file's identity alone
/// and took the edit, which nobody else had seen.
#[test]
fn frozen_a_queued_trash_never_takes_an_edit_made_after_it_seed() {
    never_fires(&["no_edit_lost_to_an_act_that_never_saw_it"], || {
        workload_core(
            81_365,
            40,
            &[("mac", Platform::MacOs), ("pc", Platform::Windows)],
            false,
            Vault::None,
            true,
            Names::Ordinary,
        );
    });
}

/// killplat-vault-onekey 82105, 82117, 82160: the keyless guest saves files in
/// a folder of the vault's name and carries them out before they are sent.
/// They waited for a key they do not need where they stand, silently, and the
/// guest never matched the server. Held as on a key holder, and said.
#[test]
fn frozen_a_keyless_guests_file_carried_out_of_the_vault_is_held_and_said_seed() {
    for seed in [82_105, 82_117, 82_160] {
        workload_core(
            seed,
            30,
            &[("holder", Platform::MacOs), ("guest", Platform::Windows)],
            true,
            Vault::OneKeyHolder,
            true,
            Names::Ordinary,
        );
    }
}

/// killplat-mac-hfs 81401: the Mac trashes a file the disk has edited, and the
/// disk sends its edit up again as a new file. Its record took the new file's
/// id but kept the old one's deletion, so the look after that upload bound the
/// live file to nothing, and the disk user's delete of it before the next pass
/// was charged to no one.
#[test]
fn frozen_an_edit_rescued_as_a_new_file_is_not_held_as_deleted_seed() {
    never_fires(&["no_file_trashed_without_a_delete_that_reached_it"], || {
        workload_core(
            81_401,
            40,
            &[("mac", Platform::MacOs), ("disk", Platform::Decomposing)],
            false,
            Vault::None,
            true,
            Names::Ordinary,
        );
    });
}

/// Winname-kill 124484 and 124275, killplat-hostile-mixed 81944: on the
/// Windows disk a synced file and a file not yet sent traded names, and the
/// scan read the newcomer at the synced file's name as its save, the original
/// renamed aside beside it as a new file: NTFS gives nothing to tell that from
/// a save that kept a backup. Read so and said so (owner decision Q3,
/// 2026-11-12), as FAT says two files read as each other's edit. Every
/// oracle, as the arms run them.
#[test]
fn frozen_a_trade_a_windows_disk_cannot_tell_from_a_save_is_said_seed() {
    for seed in [124_484, 124_275] {
        workload_core(seed, 40, &[("box", Platform::Linux), ("pc", Platform::Windows)], true, Vault::None, true, Names::WindowsHostile);
    }
    workload_core(
        81_944,
        30,
        &[("mac", Platform::MacOs), ("pc", Platform::Windows), ("box", Platform::Linux)],
        true,
        Vault::None,
        true,
        Names::Ordinary,
    );
}

/// killplat-mac-hfs 81412: a folder's files stand in a directory of another
/// name while a directory of the folder's own name stands too. The scan finds
/// two never-sent files at home, edited; looked for only through their
/// folder, they read as gone, their records were forgotten, and the files
/// stood on the disk owned by no record.
#[test]
fn frozen_never_sent_files_the_scan_found_at_home_keep_their_records_seed() {
    OWNERSHIP_HERE.with(|h| *h.borrow_mut() = Some(Default::default()));
    workload_core(
        81_412,
        40,
        &[("mac", Platform::MacOs), ("disk", Platform::Decomposing)],
        false,
        Vault::None,
        true,
        Names::Ordinary,
    );
    let o = OWNERSHIP_HERE.with(|h| h.borrow_mut().take()).unwrap_or_default();
    assert_eq!(o.counts.get("unowned"), None, "files left with no owner: {:?}", o.samples);
}

/// plat-mac-pc 40033: a folder is renamed on the disk while a folder the
/// server has only named here hangs under it by name, and a directory of
/// that name stands under a directory left at the parent's old name. Keyed
/// still under the old name, the named folder took that directory, a new file
/// in it was minted under it, looked for where the folder's parent now
/// stands, and forgotten: for a pass the file stood with no owner.
#[test]
fn frozen_a_file_in_a_directory_left_under_a_renamed_folders_old_name_is_minted_where_it_stands_seed() {
    OWNERSHIP_HERE.with(|h| *h.borrow_mut() = Some(Default::default()));
    workload_core(
        40_033,
        40,
        &[("mac", Platform::MacOs), ("pc", Platform::Windows)],
        false,
        Vault::None,
        false,
        Names::Ordinary,
    );
    let o = OWNERSHIP_HERE.with(|h| h.borrow_mut().take()).unwrap_or_default();
    assert_eq!(o.counts.get("unowned"), None, "files left with no owner: {:?}", o.samples);
}

/// rings-platform-3dev 75498: a file saved in a vault's subfolder is queued
/// to go up, and the server renames that subfolder before the disk has. The
/// scan finds the file at home; asked for it at the folder's new name, a
/// queued upload's record read as gone and was forgotten, and the file,
/// carried out of the vault, went up in the clear.
#[test]
fn frozen_a_queued_sealed_file_under_a_folder_renamed_upstream_is_not_forgotten_seed() {
    never_fires(&["sealed_never_in_the_clear"], || {
        workload_core(
            75_498,
            40,
            &[("mac", Platform::MacOs), ("pc", Platform::Windows), ("disk", Platform::Decomposing)],
            true,
            Vault::FolderRings,
            false,
            Names::Ordinary,
        );
    });
}

/// winname-three-platform 123891: on the HFS+ disk the user trades a synced
/// file's name with a file never sent and then deletes the synced one's file.
/// The file never sent, born before the one it stood in for, was read as the
/// synced file's save: the deleted file came back wearing its bytes.
#[test]
fn frozen_a_file_never_sent_moved_onto_a_deleted_files_name_is_its_own_seed() {
    never_fires(&["no_entity_holds_both_sides_of_a_swap"], || {
        workload_core(
            123_891,
            60,
            &[("mac", Platform::MacOs), ("pc", Platform::Windows), ("disk", Platform::Decomposing)],
            true,
            Vault::None,
            false,
            Names::WindowsHostile,
        );
    });
}

/// an ordinary rename of a vault file, tried once in vain while another computer saves a new version.
#[test]
fn a_sealed_rename_and_a_new_version_both_stand() {
    let seed = 9_961;
    let vault = jd_sim::SimVault::new(seed);
    let mut world = World::of(seed, &[("laptop", Platform::Linux), ("desktop", Platform::Linux)]);
    world.give_vault("laptop", &vault);
    world.give_vault("desktop", &vault);
    world.server.set_vault_public_key(1, &vault.public_key_b64);
    world.server.seed_encrypted_folder(None, "Private");
    assert!(world.settle().is_some());
    world.device("laptop").fs.user_write("Private/report.txt", b"the report");
    assert!(world.settle().is_some());
    world.device("laptop").fs.user_rename("Private/report.txt", "Private/report 2.txt");
    world.server.answer_next("drive_rename", 503);
    world.pass(world.device("laptop"));
    assert!(world.device("laptop").store.queued_ops().unwrap().iter().any(|o| o.params.contains("sealed_from")),
        "construction: the sealed rename waits for its second try: {:?}", world.device("laptop").store.queued_ops().unwrap());
    let newer: &[u8] = b"the report, a paragraph longer";
    world.device("desktop").fs.user_write("Private/report.txt", newer);
    world.pass(world.device("desktop"));
    world.pass(world.device("desktop"));
    assert!(world.settle().is_some(), "the fleet settles");
    for d in ["laptop", "desktop"] {
        assert_eq!(world.device(d).fs.peek("Private/report 2.txt").as_deref(), Some(newer), "{d}: the new name with the new version; {:?}", world.device(d).store.open_issues().unwrap().iter().map(|i| i.detail.clone()).collect::<Vec<_>>());
        assert!(world.device(d).fs.peek("Private/report.txt").is_none(), "{d}: nothing at the old name");
    }
    details_name_their_bytes(&world, &vault);
}

/// the same for the move a landing download makes the laptop owe.
#[test]
fn an_owed_sealed_move_and_a_new_version_both_stand() {
    let seed = 9_962;
    let vault = jd_sim::SimVault::new(seed);
    let mut world = World::of(seed, &[("laptop", Platform::Linux), ("desktop", Platform::Linux)]);
    world.give_vault("laptop", &vault);
    world.give_vault("desktop", &vault);
    world.server.set_vault_public_key(1, &vault.public_key_b64);
    world.server.seed_encrypted_folder(None, "Private");
    assert!(world.settle().is_some());
    const MINE: &[u8] = b"the laptop's sealed report";
    const FRESH: &[u8] = b"a new sealed file under the report's old name";
    world.device("laptop").fs.user_write("Private/report.txt", MINE);
    assert!(world.settle().is_some());
    world.device("desktop").fs.user_write("Private/incoming.txt", b"the desktop's sealed file");
    world.pass(world.device("desktop"));
    move_onto_a_landing_download(&world, "Private/report.txt", "Private/incoming.txt", MINE, FRESH, false);
    let owed: Vec<String> = world.device("laptop").store.queued_ops().unwrap().iter().map(|o| format!("{} {}", o.kind, o.params)).collect();
    world.server.answer_next("drive_rename", 503);
    world.pass(world.device("laptop"));
    let waiting = world.device("laptop").store.queued_ops().unwrap().iter().any(|o| o.params.contains("sealed_name"));
    let newer: &[u8] = b"the report, a paragraph longer, from the desktop";
    world.device("desktop").fs.user_write("Private/report.txt", newer);
    world.pass(world.device("desktop"));
    world.pass(world.device("desktop"));
    assert!(world.settle().is_some(), "the fleet settles");
    let (disk, server) = paths_of(&world, "laptop", newer);
    println!("owed {owed:?}; waited with a sealed name: {waiting}; the newer report on the laptop {disk:?}, on the server {server:?}; issues {:?}",
        world.device("laptop").store.open_issues().unwrap().iter().map(|i| i.detail.clone()).collect::<Vec<_>>());
    for (what, bytes) in [("report as it was", MINE), ("fresh", FRESH), ("incoming", b"the desktop's sealed file"), ("newer report", newer)] {
        println!("r3 everything: {what}: laptop {:?} server {:?} desktop {:?}", paths_of(&world, "laptop", bytes).0, paths_of(&world, "laptop", bytes).1, paths_of(&world, "desktop", bytes).0);
    }
    assert!(!disk.is_empty() && disk == server, "the newer report is on both sides: {disk:?} {server:?}");
    details_name_their_bytes(&world, &vault);
    // The user's move is given up here (the old name comes back), every content intact: the owed move is refused
    // as moved_since by the desktop's new version and decided again. Keeping it too is for later (reviewer3 N1).
}

/// Every vault file's details, where they carry a hash, carry its own.
fn details_name_their_bytes(world: &World, vault: &jd_sim::SimVault) {
    for f in world.server.vault_files() {
        let key = jd_crypto::drive::open_wrapped_file_key(f.wrapped_file_key.as_deref().unwrap(), &vault.secret_key, &vault.public_key_b64).unwrap();
        let meta = jd_crypto::drive::decrypt_metadata(f.encrypted_metadata.as_deref().unwrap(), &key).unwrap();
        let bytes = f.ciphertext.as_ref().unwrap();
        let plain = jd_crypto::drive::decrypt_content(bytes, &key, &meta.cid).unwrap();
        assert_eq!(meta.size, plain.len() as u64, "{}: the details' size is the content's", meta.name);
        if let Some(sha) = meta.sha {
            assert_eq!(sha, jd_sim::sha256_hex(bytes), "{}: the details name their own bytes", meta.name);
        }
    }
}
