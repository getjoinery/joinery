//! Deciding what each entry is called **on this computer**.
//!
//! The server's namespace is more permissive than any local one. It will store
//! `Q3: final.xlsx`, and `q3: FINAL.xlsx` beside it, and a name whose last
//! character is a space, and a folder called `CON`. A Mac can hold the colon but
//! not both files; a PC can hold neither. Left unresolved, every one of those
//! becomes a filesystem error the executor retries forever — a client that is
//! busy, warm, and permanently wrong.
//!
//! So before any pass decides anything, every entry is asked one question: what
//! is your name here? There are exactly three answers.
//!
//! - **The same as on the server.** The overwhelming majority.
//! - **An adjusted name**, recorded in `local_name`. The recorded mapping is
//!   authoritative — the escape is not relied on to be reversible, so a user's
//!   genuine `%3A` in a filename is not a trap.
//! - **It cannot exist here**, recorded as [`LocalStatus::Unsyncable`] with the
//!   reason. Not an error and never silent: the file stays on the server, the
//!   entry stays tracked, and the user is told which file and why.
//!
//! The third answer is the one that matters most, and the temptation is to avoid
//! it — to materialize the second of two case-clashing siblings under a mangled
//! name so that "everything syncs". That is worse than refusing. The mangled
//! name reads as a rename on the next scan and gets pushed back to the server,
//! so the user's file is renamed on every device by a program they did not ask
//! to rename anything. Refusing and saying so leaves the file exactly where it
//! was.

use std::collections::HashMap;

use jd_vfs::{LocalName, Personality, UnsyncableReason};

use crate::execute::{ExecEnv, ExecError};
use crate::model::{EntityId, EntityType, Entry, LocalStatus, Placement};

/// What one round of naming changed.
#[derive(Debug, Clone, Default, PartialEq, Eq)]
pub struct NamingOutcome {
    /// Entries whose name had to be adjusted to fit this filesystem.
    pub escaped: usize,
    /// Entries that cannot be materialized here, and why.
    pub unsyncable: Vec<(EntityId, UnsyncableReason)>,
    /// Entries that were unsyncable and are not any more — the sibling that was
    /// in the way got renamed or deleted. Recovery has to be automatic, or a
    /// user who fixes the clash sees nothing happen.
    pub recovered: Vec<EntityId>,
    /// Encrypted files this device is renaming because two of them hold one
    /// name, with where each is now and what it is to be called.
    ///
    /// Carried out of here rather than acted on here: renaming is the pass's
    /// business, journalled with a key like every other order, and this stage
    /// only decides.
    pub renames: Vec<(EntityId, Placement, Placement)>,
    /// Entries that are holding a file this disk may not go on holding: the
    /// name clashes with a sibling that outranks them, either where they
    /// already are or in the folder they are moving to. Carried out rather than
    /// acted on here: giving up a local copy is an operation with a filesystem
    /// step and a precondition (the server has to have the bytes first), and
    /// this stage only decides.
    ///
    /// The alternative -- flipping the status to `Unsyncable` here and leaving
    /// the file where it is -- looks like it works and does not. The record
    /// still names the file, so every later scan reports it as a local move
    /// that nothing acts on, for ever, while the user sees a file that is never
    /// scanned, sent, renamed or removed again.
    pub give_up_local_copy: Vec<(EntityId, UnsyncableReason, Option<i64>)>,
    /// Arrivals whose destination is not decidable this pass: the name they
    /// want is held by an entry with an open op of this device's own, so
    /// where that holder stands next is the queue's business. No verdict was
    /// given and the round must plan no move for them either -- planned, the
    /// arrival's move lands on the holder's directory this same pass and the
    /// room-making steps it aside. Judged, and moved, a pass later.
    pub pending: std::collections::HashSet<EntityId>,
    /// Entries with no key here whose server name this disk refuses where the
    /// server puts it: never given up (nothing can rescue or judge what is
    /// inside a locked vault), but not moved there either. The pass keeps their
    /// move off the disk and says why (`RENAME_HELD`); a key arriving hands
    /// them to the ordinary verdict.
    pub held_destinations: Vec<(EntityId, UnsyncableReason, Option<i64>)>,
}

impl NamingOutcome {
    pub fn is_empty(&self) -> bool {
        self.escaped == 0
            && self.unsyncable.is_empty()
            && self.recovered.is_empty()
            && self.renames.is_empty()
    }
}

/// Who keeps a name when two encrypted files in one folder hold it.
///
/// **The problem.** The server enforces name uniqueness on the title it stores,
/// and an encrypted file's stored title is an opaque per-file id — unique by
/// construction. So it cannot refuse a duplicate real name, and two files in
/// one vault folder can genuinely be called the same thing. Neither is a
/// conflicted version of the other; they are two files that arrived at one
/// name. The name resolver marks the loser unsyncable, and unsyncable is not a
/// state this one can leave: nothing about a settled tree changes to release
/// it, so one of the two files simply never appears on any disk, forever.
///
/// **The rule.** The lowest server id keeps the name. Not resolution order,
/// which ranks materialized entries first and therefore differs from one
/// computer to the next: two devices would each rename the other's file and
/// neither would ever hold still. A server id is the same number everywhere and
/// does not move, so every device renames the same file to the same thing and
/// arrives without needing to agree first.
///
/// An entry the server has never seen loses to one it has. It has no id to
/// compare and nothing has been told about it yet, so renaming it costs
/// nothing.
fn duplicate_losers(
    pairs: &[(Entry, jd_vfs::Resolved)],
    personality: &Personality,
    gone: &Gone,
) -> HashMap<EntityId, String> {
    // Only files, and only encrypted ones. A plaintext duplicate cannot happen
    // -- the server refuses it -- so renaming on the strength of one would mean
    // acting on a state the server says is impossible.
    let mut groups: HashMap<String, Vec<&Entry>> = HashMap::new();
    for (entry, resolved) in pairs {
        if !entry.is_encrypted || entry.id.entity_type != EntityType::File {
            continue;
        }
        let name = &competing_placement(entry, gone).name;
        groups
            .entry(jd_vfs::comparison_key(name, personality))
            .or_default()
            .push(entry);
        let _ = resolved;
    }

    // Every name in the folder, so a chosen replacement does not walk into
    // another sibling. Includes the plaintext ones: they are on the same disk
    // and compete for the same slots.
    let taken: Vec<String> = pairs
        .iter()
        .map(|(e, _)| jd_vfs::comparison_key(&competing_placement(e, gone).name, personality))
        .collect();

    let mut out = HashMap::new();
    for (_, mut group) in groups {
        if group.len() < 2 {
            continue;
        }
        // Provisional last, then by id. `sort_by_key` is stable, so equal keys
        // keep the order they came in -- which cannot happen here, because two
        // entries never share a server id.
        group.sort_by_key(|e| (e.id.is_provisional(), e.id.server_id));
        let mut assigned: Vec<String> = Vec::new();
        for loser in group.into_iter().skip(1) {
            let name = competing_placement(loser, gone).name;
            // From 2, the way a person counts copies. Bounded for the same
            // reason the conflict-copy search is: a folder that defeats this
            // has something else wrong with it.
            let free = (2..=1000).find_map(|n| {
                let candidate = jd_vfs::numbered_name(&name, n);
                let key = jd_vfs::comparison_key(&candidate, personality);
                (!taken.contains(&key) && !assigned.contains(&key)).then_some(candidate)
            });
            if let Some(free) = free {
                assigned.push(jd_vfs::comparison_key(&free, personality));
                out.insert(loser.id, free);
            }
        }
    }
    out
}

/// Where an entry is competing for a name, and under what name.
///
/// Normally the last-agreed placement: while a remote move is known but not yet
/// applied the file is physically still in its old folder, and that is the
/// folder whose siblings it is really up against.
///
/// **An entry holding no local file is the exception.** It was never
/// materialized, so it is competing with nobody — and judging it in the folder
/// it was last agreed to be in is how it stays stuck there. For a parked entry
/// that is a closed loop: it lost the name there, so its move was never
/// applied; its move was never applied, so it is still judged there. Nothing
/// about a settled tree ever changes to release it.
///
/// The vault sweep found it as one file frozen in a folder it had already left
/// on one device while the other had applied the move, both reporting
/// themselves settled. Encryption is not required to reach it — it needs only a
/// name taken at the old location — but a vault makes it likelier, because the
/// server cannot refuse the duplicate name that starts it.
///
/// An entry waiting for a key that holds nothing here -- never placed, or its
/// file removed by the user -- is the same bargain and the harm runs the other
/// way: left in its old folder it would park a REAL file that wants that name,
/// freezing a file this device could otherwise sync perfectly well, over a
/// rival that is not there. One that does hold something here (a vault locked
/// after it was open, a stand-in) competes where it stands, like any file.
///
/// `PendingDownload` deliberately still counts as holding its old spot: those
/// bytes are on their way to that path.
fn competing_placement(entry: &Entry, gone: &Gone) -> crate::model::Placement {
    // Parked locally under a scratch name: it holds that name and no other.
    // Judged by its agreement it would still claim the slot it stepped out
    // of -- the slot it stepped out of FOR something else.
    if let Some(scratch) = entry
        .local_name
        .as_deref()
        .filter(|n| n.starts_with(crate::order::SWAP_PREFIX))
    {
        return crate::model::Placement {
            parent: entry.local_placement().parent,
            name: scratch.to_string(),
        };
    }
    if holds(gone, entry) {
        entry.local_placement().clone()
    } else {
        entry.remote.clone()
    }
}

/// Records with no key, or out of scope, that are tied here and whose
/// directory or file no longer stands: they hold nothing on this disk
/// (`pass::holds_here`). Gathered once a pass, because naming asks about
/// every entry many times and the disk once is enough.
type Gone = std::collections::HashSet<EntityId>;

fn gone_from_this_disk(env: &ExecEnv, all: &[Entry]) -> Result<Gone, ExecError> {
    let mut gone = Gone::new();
    for e in all {
        if e.holds_a_local_file() && !crate::pass::holds_here(env, e)? {
            gone.insert(e.id);
        }
    }
    Ok(gone)
}

/// Whether an entry holds something on this disk, as naming reads it.
fn holds(gone: &Gone, entry: &Entry) -> bool {
    entry.holds_a_local_file() && !gone.contains(&entry.id)
}

/// Is this entry standing aside under a local scratch name, mid-operation?
/// Naming leaves it alone: the operation that parked it is the only thing
/// that will ever put it back, and a verdict on the scratch name would park
/// the entry and sweep the directory it stepped into.
fn parked_locally(entry: &Entry) -> bool {
    entry
        .local_name
        .as_deref()
        .is_some_and(|n| n.starts_with(crate::order::SWAP_PREFIX))
}


/// The issue kind for an entry with no key here whose move to its server
/// name is held off this disk; its detail is that name.
pub const RENAME_HELD: &str = "rename_held";

/// The issue kind under which the executor writes down a name the disk
/// refused for an entry; its detail is the refused name.
pub const NAME_REFUSED: &str = "name_refused";

/// Resolve every tracked entry's local name against this filesystem.
///
/// `root_prefix_bytes` is the length of the sync root's own path, which counts
/// against the total path budget: the same tree fits under `D:\jd` and does not
/// fit under `C:\Users\someone\OneDrive\Documents\Joinery Drive`.
///
/// Runs before the local scan, because the scan pairs what is on disk against
/// what the engine believes it is called, and that belief is what this computes.
/// One consequence is worth stating plainly: a file created locally during *this*
/// pass has no entry yet, so it does not claim its slot until the next one. That
/// is self-correcting and costs nothing — a remote sibling arriving into an
/// occupied slot is handled by the ordinary occupied-slot path, which preserves
/// the occupant rather than overwriting it.
pub fn apply_naming(
    env: &ExecEnv,
    personality: &Personality,
    root_prefix_bytes: usize,
) -> Result<NamingOutcome, ExecError> {
    let mut out = NamingOutcome::default();
    // Entries an operation is in the middle of, which the verdict below leaves
    // alone. A rename cycle parks its victim under a scratch name on the
    // server and queues the move that finishes it; between the park and the
    // finish the entry's agreement still names the slot it is LEAVING, and a
    // file another device has just created under that name reads here as a
    // duplicate the entry must lose. Giving up its copy clears the agreement,
    // the finisher finds nothing to finish, and the file is left on the server
    // under the engine's own name with no recorded name to put it back to --
    // while this device uploads the same bytes again as a new file. The round
    // already skips busy entries; the verdict waits a pass, and is usually moot
    // by then. Estate seed 17121565.
    let busy: std::collections::HashSet<EntityId> =
        env.store.entities_with_open_ops()?.into_iter().collect();

    // Group by the folder each entry sits in *locally*. The last-agreed parent,
    // not the remote one: while a remote move is known but not yet applied the
    // file is still in its old folder, and that is the folder whose siblings it
    // is actually competing with. See `competing_placement` for the one case
    // where that is not true.
    let mut by_parent: HashMap<Option<i64>, Vec<Entry>> = HashMap::new();
    let held: std::collections::HashSet<EntityId> = env
        .store
        .open_issues()?
        .into_iter()
        .filter(|i| i.kind == crate::pass::DIRECTORY_DISAGREES)
        .filter_map(|i| i.entity)
        .collect();
    // Names a server file is due at and has not arrived: a real record with
    // no agreement here. A file saved at one of them and never sent waits
    // for that download (`specs/drive_file_ownership.md`, design 1b).
    let all = crate::pass::all_entries(env)?;
    let gone = gone_from_this_disk(env, &all)?;
    let unarrived: std::collections::HashSet<(Option<i64>, String)> = all
        .iter()
        .filter(|e| {
            e.id.entity_type == EntityType::File
                && !e.id.is_provisional()
                && !e.remote_deleted
                && e.synced_placement.is_none()
        })
        .map(|e| (e.remote.parent, jd_vfs::comparison_key(&competing_placement(e, &gone).name, personality)))
        .collect();
    // A source whose file a claimant has taken into a vault holds no file on
    // this disk: it waits on the server for the claimant's upload to replace
    // it. Judged here, its old name competed with whatever the user put there
    // since -- the sealed file traded out into that same slot lost a case
    // clash and was taken off the disk (`specs/drive_file_ownership.md`, E1a).
    // Until it is trashed: the claimant's upload landing ends the hold, and
    // the source's trash follows a pass later.
    let replaced: std::collections::HashSet<EntityId> = all
        .iter()
        .filter(|e| !e.remote_deleted && e.status != LocalStatus::OutOfScope)
        .filter_map(|e| e.replaces)
        .collect();
    let parked = crate::pass::held_by_a_park(env)?;
    let waiting: std::collections::HashSet<EntityId> = env
        .store
        .open_issues()?
        .into_iter()
        .filter(|i| i.kind == crate::pass::NAME_HELD_BY_A_PARKED_VAULT)
        .filter_map(|i| i.entity)
        .collect();
    for entry in all {
        // A folder whose rename waits for a name a parked vault holds on the
        // server keeps the name it wears here; the round asks after it.
        if waiting.contains(&entry.id) {
            continue;
        }
        // Something the server has already deleted is on its way out, and
        // holds no slot against a sibling that wants to exist. Out of scope
        // is a deliberate absence only where nothing of it stands here: a
        // subtree taken out of scope keeps the user's copies where they are,
        // and a vault parked on a weak drive keeps its directory. Those hold
        // their names (`Entry::is_tied_here`), and a folder the server makes
        // under one is that name's duplicate here, never let into the
        // directory. They are never judged themselves (below).
        // A system file only the server holds (`LocalStatus::Ignored`) holds
        // no slot either, and is never judged: refused here, it would raise
        // an issue about a file nobody wanted on this computer.
        if entry.remote_deleted
            || (entry.status == LocalStatus::OutOfScope && !holds(&gone, &entry))
            || (entry.status == LocalStatus::Ignored && !entry.holds_a_local_file())
        {
            continue;
        }
        // Nor is anything under a vault parked on a weak volume judged: it
        // waits with the park, as the round leaves it (D3). Judged, a sealed
        // file of the server's and a file saved into the park under its name
        // were given a park that could never land, retried for ever (FAT
        // hostile2 74418).
        if entry.local_placement().parent.is_some_and(|p| parked.contains(&p)) {
            continue;
        }
        if replaced.contains(&entry.id) {
            continue;
        }
        // A folder the scan is HOLDING -- its directory known to stand at a
        // third path, its files elsewhere, `directory_disagrees` open -- is
        // present and unmoved, but it holds no NAME at the path its record
        // still says, and it is not judged there. Judged there, when the
        // server sent another folder to that name, the duplicate verdict made
        // it give up its stale placement and it was re-created as a FRESH
        // directory under its new server name while its own directory stood
        // orphaned -- a live record's directory re-minted as a stranger on
        // the next pass, the AJ family (the row-5 pin, extended: red with
        // this skip out). A hold may hold the record's own directory, never a
        // path. Asked of the issue and not of the disk: a record whose
        // directory stands elsewhere for one pass during the user's own trade
        // is mid-cycle, and naming's park is what carries that trade through.
        if held.contains(&entry.id) {
            continue;
        }
        // The same for a file held outside its vault whose own file is not at
        // its agreed path (owner decision D1): it holds no name there. Judged
        // there, a new file saved at that path won the name, the held record
        // gave up its agreement, and the hold -- and every wait resting on it
        // -- was gone.
        if crate::pass::held_and_away(env, &entry)? {
            continue;
        }
        // Nor does a file saved in a vault and carried out before it was sent:
        // it is never uploaded under any name. Judged here, it outranked a
        // file the server sent to its name, which was parked as a duplicate
        // for good. That file lands, the one here is moved aside (`make_room`),
        // and the next scan finds it there by its own identity.
        if crate::pass::held_and_never_sent(env, &entry)? {
            continue;
        }
        // Nor does a file saved where a server file is due and never sent: it
        // waits for that download, which settles the two by identity. Judged
        // here, it outranked the file the server holds under that name, which
        // was parked as a duplicate and never downloaded -- and the one here,
        // refused that name, waited for it for ever.
        if entry.id.entity_type == EntityType::File
            && entry.id.is_provisional()
            && entry.synced_placement.is_none()
            && unarrived.contains(&(
                entry.remote.parent,
                jd_vfs::comparison_key(&competing_placement(&entry, &gone).name, personality),
            ))
        {
            continue;
        }
        by_parent
            .entry(competing_placement(&entry, &gone).parent)
            .or_default()
            .push(entry);
    }

    // Folder paths, for the total-path-length check. Computed once from the
    // names as they stand; a folder whose own name changes this pass shifts its
    // children's lengths by a byte or two, which the next pass settles.
    let folder_paths = folder_path_lengths(env)?;
    // Names the disk itself refused for an entry (`NAME_REFUSED`, written by
    // the executor when a rename, create or download was turned away): the
    // disk's answer, which outranks what the personality guessed it would hold.
    // A refusal of a name the server no longer gives the entry is spent.
    let mut refused: HashMap<EntityId, String> = HashMap::new();
    for issue in env.store.open_issues()? {
        if issue.kind != NAME_REFUSED {
            continue;
        }
        let Some(id) = issue.entity else { continue };
        match env.store.get_entry(id)? {
            Some(e) if !e.remote_deleted && e.remote.name == issue.detail => {
                refused.insert(id, issue.detail);
            }
            _ => env.store.dismiss_issue(issue.issue_id)?,
        }
    }

    // Folder -> what actually holds a name in it, filled as each folder is
    // resolved and read by `judge_destinations` afterwards.
    let mut settled: HashMap<Option<i64>, Vec<(EntityId, String)>> = HashMap::new();
    // Entries whose name is about to come free because this round moves them.
    let mut leaving_this_pass: std::collections::HashSet<EntityId> =
        std::collections::HashSet::new();

    for (parent, mut siblings) in by_parent {
        // A file held outside its vault claims first. It reaches here only
        // standing where its record says (`held_and_away` above), so it is on
        // this disk under the name it claims -- and a record agreeing on the
        // same name cannot be: its file is not there. Ranked by agreement, a
        // source whose delete lost to a peer's edit outranked the held file at
        // its old name, and parking the held file stood down on its unsent
        // state every pass, for ever (plat3 95424).
        let mut held_first = std::collections::HashSet::new();
        for e in &siblings {
            if crate::pass::held_outside_its_vault(env, e)? {
                held_first.insert(e.id);
            }
        }
        // The held file outranks a sibling only while that sibling holds no
        // file here. One whose own file stands somewhere else on this disk,
        // where the server has not moved it, has left the name -- carried
        // into a vault, say, to go up sealed -- and the scan follows it there
        // this pass: it is not judged at the name it left, as a park of it
        // would stand down. Judged, it lost to the held file; the scan then
        // handed its file to the vault's new record, so the park found no
        // file of its own anywhere and gave the record up, its move into the
        // vault was never read, and its plain copy stayed on the server in
        // the clear (hostile2 74425). Where the server has moved it too, a
        // move race goes to the server and it is judged as before.
        if !held_first.is_empty() {
            let key = |e: &Entry| jd_vfs::comparison_key(&competing_placement(e, &gone).name, personality);
            let held_names: std::collections::HashSet<String> =
                siblings.iter().filter(|e| held_first.contains(&e.id)).map(key).collect();
            let mut left = std::collections::HashSet::new();
            for e in &siblings {
                if held_first.contains(&e.id) || !held_names.contains(&key(e)) {
                    continue;
                }
                if e.remote != *e.agreed_placement() {
                    continue;
                }
                let Some(own) = e.own_file.filter(|o| o.is_strong()) else { continue };
                if crate::execute::where_file_stands(env, own)?.is_some() {
                    left.insert(e.id);
                }
            }
            siblings.retain(|e| !left.contains(&e.id));
        }
        siblings.sort_by_key(|e| (!held_first.contains(&e.id), resolution_order(e)));
        let names: Vec<String> = siblings
            .iter()
            .map(|e| competing_placement(e, &gone).name.clone())
            .collect();
        let resolved = jd_vfs::resolve_siblings(&names, personality);
        let pairs: Vec<(Entry, jd_vfs::Resolved)> =
            siblings.into_iter().zip(resolved).collect();
        // Names held here by something on its way OUT: a materialized entry
        // the server has moved elsewhere, not yet applied. It still competes
        // for the slot, because the directory is still there -- but an entry
        // that has never been materialized and wants that slot is not a
        // duplicate of it; it is next in line. Parked as a duplicate it never
        // gets created, the leaver's move into it never lands, and the two
        // wait on each other for ever. The round orders them: the leaver
        // steps aside under a scratch name, the newcomer is created, the
        // leaver moves in. Estate seed 22081285.
        // Files held outside their vault (owner decision D1) stand here and
        // are going nowhere: their server placement, in a vault, is not a
        // move this disk will make, so they are neither leaving this folder
        // nor judged at that destination.
        let mut held_here = std::collections::HashSet::new();
        for (e, _) in &pairs {
            if crate::pass::held_outside_its_vault(env, e)? {
                held_here.insert(e.id);
            }
            // A placeholder waiting for its new parent to stand here is not
            // leaving its name either (`pass::placeholder_waits_for_its_parent`):
            // read as leaving, the newcomer under its old name was let in,
            // landed in the placeholder's directory, and was parked again
            // next pass, for ever.
            if crate::pass::placeholder_waits_for_its_parent(env, e)? {
                held_here.insert(e.id);
            }
            // Nor anything out of scope: the round never moves it, so the name
            // it holds here is not freed by any move this pass.
            if e.status == LocalStatus::OutOfScope {
                held_here.insert(e.id);
            }
        }
        // Names held in this folder by something out of scope, and by nothing
        // else. Such a holder never moves, and it binds only an entry the
        // server has merely named: that one must not be let into its
        // directory, and waits as a duplicate. An entry tied here keeps the
        // ordinary rules -- its move makes room at that name, the parked
        // directory steps aside under a conflict name and is followed there.
        let held_out_of_scope: std::collections::HashSet<String> = {
            let key = |e: &Entry| jd_vfs::comparison_key(&competing_placement(e, &gone).name, personality);
            let others: std::collections::HashSet<String> =
                pairs.iter().filter(|(e, _)| e.status != LocalStatus::OutOfScope).map(|(e, _)| key(e)).collect();
            pairs
                .iter()
                .filter(|(e, _)| e.status == LocalStatus::OutOfScope)
                .map(|(e, _)| key(e))
                .filter(|k| !others.contains(k))
                .collect()
        };
        let leaving: std::collections::HashSet<String> = pairs
            .iter()
            .filter(|(e, _)| holds(&gone, &e))
            .filter(|(e, _)| !held_here.contains(&e.id))
            .filter(|(e, _)| {
                let competing = competing_placement(e, &gone);
                e.remote.parent != competing.parent
                    || jd_vfs::comparison_key(&e.remote.name, personality)
                        != jd_vfs::comparison_key(&competing.name, personality)
            })
            .map(|(e, _)| jd_vfs::comparison_key(&competing_placement(e, &gone).name, personality))
            .collect();
        // Decided over the whole folder, before any single entry is judged: who
        // keeps a duplicated name depends on who else is holding it.
        let renamed = duplicate_losers(&pairs, personality, &gone);

        let parent_len = parent
            .and_then(|id| folder_paths.get(&id).copied())
            .map(|len| len + 1) // the separator
            .unwrap_or(0);

        for (entry, r) in pairs {
            // Out of scope and holding its name: it competes, and is not
            // judged -- no verdict, no status of naming's, on something the
            // user or the drive has deliberately set apart.
            if entry.status == LocalStatus::OutOfScope {
                continue;
            }
            // Only while an operation is open on it: the one that parked it,
            // or the finish queued for a park of this device's own that
            // stands with nothing left to finish it
            // (`pass::finish_stranded_local_parks`). A park nobody can come
            // back for -- another device's tag, or its directory gone -- is
            // judged, parked for its reserved prefix, swept, and the entry
            // re-downloaded; that is the abandoned-park path and it stays.
            if parked_locally(&entry) && busy.contains(&entry.id) {
                continue;
            }
            // Wearing a scratch name on the server and never placed here: a
            // device is in the middle of renaming it, and a scratch name is
            // not a name. Judged, it is "reserved" and unsyncable -- an
            // alarm to the user about a rename that is a request away from
            // finishing. It waits, with nothing to name, until the park ends.
            if entry.waiting_on_a_park() {
                continue;
            }
            let (local_name, verdict) = match r.outcome {
                LocalName::AsIs(name) => {
                    // Equal to the server's spelling in the common case. Not
                    // equal when the server holds a decomposed name and this
                    // filesystem wants the composed one, which is a mapping like
                    // any other and has to be recorded as one.
                    //
                    // A spelling already on record that this filesystem cannot
                    // tell apart from the resolved one is KEPT. It is there
                    // because the disk holds the file under it and the server
                    // could not be asked to match -- see
                    // `same_slot_spelling` -- and it is the name
                    // the scan pairs the disk against. Recomputed from the
                    // server's spelling alone it is erased here every pass,
                    // the scan reads the disk as a rename every pass, and the
                    // record is written twice a pass for ever: a livelock the
                    // user never sees, but a livelock.
                    let kept = entry.local_name.as_deref().filter(|kept| {
                        *kept != name
                            && jd_vfs::comparison_key(kept, personality)
                                == jd_vfs::comparison_key(&name, personality)
                    });
                    let mapped = match kept {
                        Some(kept) => Some(kept.to_string()),
                        None => (name != competing_placement(&entry, &gone).name).then_some(name),
                    };
                    (mapped, None)
                }
                LocalName::Escaped { local, .. } => {
                    out.escaped += 1;
                    (Some(local), None)
                }
                // Asked of the STATUS, which means this arm does not fire on
                // the pass that first sees the newcomer: a folder the server
                // has only just announced still holds a local file by this
                // test, so it is parked as a duplicate once, and this recovers
                // it on the pass after. It reads like a rule that prevents the
                // park and it is a rule that undoes one.
                //
                // Left that way on purpose. Asked of the agreement instead --
                // `synced_placement.is_none()`, which is what "never
                // materialized here" really means -- the arm fires a pass
                // earlier and swallows duplicate verdicts that two pins depend
                // on: a file parked mid-swap is no longer disowned-checked
                // (9_280) and a park mid-replacement loses its create's
                // refusal (9_285), both red. The one-pass park costs nothing
                // now that the executor refuses to adopt a directory another
                // folder still holds -- the create waits, nothing is taken
                // over, and the park is undone next pass.
                LocalName::Unsyncable(UnsyncableReason::DuplicateName { with })
                    if !holds(&gone, &entry)
                        && leaving.contains(&jd_vfs::comparison_key(&with, personality)) =>
                {
                    (entry.local_name.clone(), None)
                }
                LocalName::Unsyncable(UnsyncableReason::DuplicateName { with })
                    if entry.is_tied_here()
                        && held_out_of_scope.contains(&jd_vfs::comparison_key(&with, personality)) =>
                {
                    (entry.local_name.clone(), None)
                }
                LocalName::Unsyncable(reason) => (entry.local_name.clone(), Some(reason)),
            };

            // Having no key for something outranks every name verdict, and is
            // checked first because it does not depend on the name at all.
            // Reporting a case clash for a file this device could not have
            // written either way would send the user to rename something that
            // was never the problem.
            if let Some(status) = no_key_for(env, &entry) {
                let mut updated = entry.clone();
                updated.status = status;
                if updated != entry {
                    env.store.put_entry(&updated)?;
                }
                continue;
            }

            // Two encrypted files in one folder holding one name, and this is
            // the one that gives it up. Marking it unsyncable is what used to
            // happen, and nothing ever released it -- the file existed on the
            // server and appeared on no disk anywhere, for good.
            //
            // The new name is given to the entry here, in the same breath as
            // the rename is recorded, and that ordering is the whole point. The
            // rename is a request to a server that may not answer this pass, or
            // the next one; the download is a local act that happens as soon as
            // the queue reaches it. Left to disagree, the file lands on the
            // occupied name, the occupied-name path preserves the occupant as a
            // conflict copy, and the user is told two people edited one file
            // when nobody did.
            let (local_name, verdict) = match renamed.get(&entry.id) {
                Some(to) => {
                    out.renames.push((
                        entry.id,
                        entry.remote.clone(),
                        Placement {
                            parent: entry.remote.parent,
                            name: to.clone(),
                        },
                    ));
                    (Some(to.clone()), None)
                }
                None => (local_name, verdict),
            };

            // Length is checked against the resolved name, because escaping
            // makes names longer — a colon becomes three characters — and a name
            // that only just fitted may not any more.
            // A name the disk refused for this entry is not holdable here,
            // whatever the personality says.
            let verdict = verdict.or_else(|| {
                let name = competing_placement(&entry, &gone).name;
                (refused.get(&entry.id) == Some(&name))
                    .then(|| UnsyncableReason::NameTooLong { bytes: name.len(), limit: 0 })
            });
            let verdict = verdict.or_else(|| {
                let name_len = local_name
                    .as_deref()
                    .unwrap_or(&competing_placement(&entry, &gone).name)
                    .len();
                let total = parent_len + name_len;
                (!jd_vfs::path_fits(total, root_prefix_bytes, personality)).then(|| {
                    UnsyncableReason::PathTooLong {
                        bytes: total + root_prefix_bytes + 1,
                        limit: personality.max_path_bytes,
                    }
                })
            });

            // Was this entry parked, for either of the two reasons an entry
            // gets parked? A key that arrives has to release the file exactly
            // as a cleared name clash does — a status nothing ever clears is a
            // file that never syncs again, and nobody would know why.
            let was_held = matches!(
                entry.status,
                LocalStatus::Unsyncable(_) | LocalStatus::PendingKey
            );
            let mut updated = entry.clone();
            updated.local_name = local_name;

            // Set when this entry is being parked by giving up a copy it is
            // actually holding, so the rest of the loop knows the status has
            // not been flipped here and will not be.
            let mut releasing = false;
            match verdict {
                // Mid-operation: the op that parked it finishes it, and a
                // COLLISION verdict read against the slot it is leaving would
                // release the copy that op is about to place. Judged again
                // next pass. Only collisions: a verdict about the entry's own
                // name -- the reserved prefix of a local park a kill left
                // standing, say -- is about what is on this disk now and has
                // to stand, or the entry reads as deleted once that park is
                // swept and the server copy goes with it.
                //
                // The same for an entry wearing a scratch name on the server
                // with no operation open on it: the pass's put-back owns it,
                // and that put-back is queued after this verdict and answered
                // before the next, so it is never open when naming looks.
                //
                // Only for an entry with an agreement here: one that has
                // stood on this disk, whose open op is placing or moving the
                // copy it has. A file never placed here holds nothing; its
                // open op is a download, and let through it lands on the
                // winner's slot -- `make_room` moves the winner aside and the
                // winner's own name goes to a conflict copy on every device
                // (winname 123817: `memo-23 ` downloaded onto `memo-23%20`,
                // the escape of a sibling's literal name). Parked like any
                // other loser, its download stands down (`download`).
                Some(reason)
                    if (busy.contains(&entry.id) || jd_vfs::is_internal(&entry.remote.name))
                        && holds(&gone, &entry)
                        && entry.synced_placement.is_some()
                        && matches!(
                            reason,
                            UnsyncableReason::CaseClash { .. }
                                | UnsyncableReason::UnicodeClash { .. }
                                | UnsyncableReason::DuplicateName { .. }
                        ) => {}
                Some(reason) => {
                    // A materialized entry cannot be parked by changing a
                    // status. There is a file on the disk, and giving it up has
                    // a precondition (the server must already have these bytes)
                    // and a filesystem step, which is what the park OPERATION
                    // is for. The op flips the status itself, once the copy is
                    // really gone, so the record and the disk change together.
                    if holds(&gone, &entry) && entry.synced_placement.is_some() {
                        releasing = true;
                        out.give_up_local_copy.push((entry.id, reason, parent));
                    } else {
                        // Re-raising the same verdict every pass would fill the
                        // issues panel with one problem repeated a thousand
                        // times.
                        if entry.status != LocalStatus::Unsyncable(reason.clone()) {
                            out.unsyncable.push((entry.id, reason.clone()));
                        }
                        updated.status = LocalStatus::Unsyncable(reason);
                    }
                }
                None if was_held => {
                    // Whatever was in the way has cleared. Whether it can be
                    // synced now is not this layer's call — it says only that
                    // the entry is usable again and hands it back to the
                    // ordinary path, which works out from the agreement what
                    // needs to happen.
                    updated.status = if entry.synced_placement.is_some() {
                        LocalStatus::Synced
                    } else {
                        LocalStatus::PendingDownload
                    };
                    out.recovered.push(entry.id);
                }
                None => {}
            }

            // An entry on its way out of the name does not hold it. Its status
            // still says `Synced` until the park op runs, so the verdict has to
            // be read from the decision rather than from the record.
            if !releasing && !matches!(updated.status, LocalStatus::Unsyncable(_)) {
                // Is this one about to vacate the name it is holding? The
                // server has placed it somewhere else and this round will apply
                // that move, so the name it wears now is not a name anything
                // else has to lose to. Without this a SWAP is unresolvable:
                // each folder wants the name the other is standing on, each is
                // given up as a duplicate before the round can run, and the
                // cycle-breaking park that was planned for exactly this is
                // dropped on entries naming has already parked. Defect AE.
                //
                // Something must actually be here to vacate. The other
                // conditions bound what enters the walk rather than deciding
                // anything: an entry with an operation in flight, or wearing a
                // scratch name on either side, is mid-something and its record
                // does not describe the disk, so it has no business in a chain.
                // The server-side scratch name is load-bearing since the open
                // ending of `trading_names`: a park a peer left standing is
                // not leaving for that name -- the pass's put-back owns it and
                // where it goes is not known here -- and a chain that ended at
                // the park read as ending free, letting an arrival take the
                // parker's slot while the parker was still coming back for it
                // (the peer-put-back kill sweep, die_after=3).
                if holds(&gone, &updated)
                    && updated.remote != *updated.agreed_placement()
                    && updated.remote != *updated.local_placement()
                    && !held_here.contains(&updated.id)
                    && !busy.contains(&updated.id)
                    && !parked_locally(&updated)
                    && !jd_vfs::is_internal(&updated.remote.name)
                {
                    leaving_this_pass.insert(updated.id);
                }
                settled
                    .entry(parent)
                    .or_default()
                    .push((updated.id, competing_placement(&updated, &gone).name.clone()));
            }

            if updated != entry {
                env.store.put_entry(&updated)?;
            }
        }
    }

    // A stranded park's finish is an arrival like any other, and its
    // destination is judged as one. Queued straight to the server's name, it
    // carried a name this disk refuses to the disk every pass, for ever, and
    // a name a sibling here already holds would have been made room for by
    // setting the user's own folder aside. Judged, a name it cannot have
    // gives up its copy here as any arrival's does, and the pass drops the
    // finish with it.
    let stranded: std::collections::HashSet<EntityId> = env
        .store
        .queued_ops()?
        .iter()
        .filter(|op| crate::pass::is_a_stranded_finish(op))
        .map(|op| op.entity)
        .collect();
    let busy: std::collections::HashSet<EntityId> = busy.difference(&stranded).copied().collect();
    judge_destinations(
        env,
        personality,
        &settled,
        &leaving_this_pass,
        &busy,
        &gone,
        &folder_paths,
        root_prefix_bytes,
        &refused,
        &mut out,
    )?;

    Ok(out)
}

/// Judge an entry on its way somewhere against the folder it is going TO.
///
/// `competing_placement` resolves a materialized entry against its last AGREED
/// placement, deliberately -- until the move applies the file is still in its
/// old folder, competing with its old siblings. The consequence is that nothing
/// asks whether the DESTINATION can hold it, and `path_for` then derives a local
/// name from the destination name alone: a strictly weaker computation that
/// cannot see siblings, so it cannot see that the name it derived is already
/// taken.
///
/// What that cost: a user with a file genuinely called `%43ON.txt`, and
/// `CON.txt` moved into the same folder. Windows escapes `CON.txt` onto exactly
/// that name, the move landed on it, and `make_room` moved the user's real file
/// aside as a conflict copy -- which propagated to the server and to every other
/// device, including a Linux one where the two names never collided. It
/// converged, so no sweep could find it.
///
/// The entrant is judged LAST so the file already wearing the name keeps it,
/// and losing is not a rename of anybody: the loser gives up its own local copy
/// and parks. Nothing that belongs to the winner is touched.
#[allow(clippy::too_many_arguments)]
fn judge_destinations(
    env: &ExecEnv,
    personality: &Personality,
    settled: &HashMap<Option<i64>, Vec<(EntityId, String)>>,
    leaving_this_pass: &std::collections::HashSet<EntityId>,
    busy: &std::collections::HashSet<EntityId>,
    gone: &Gone,
    folder_paths: &HashMap<i64, usize>,
    root_prefix_bytes: usize,
    refused: &HashMap<EntityId, String>,
    out: &mut NamingOutcome,
) -> Result<(), ExecError> {
    // At most one park per entity per batch.
    //
    // The in-place verdict above no longer writes `Unsyncable` to the store --
    // the park op does, when the copy is really gone -- so an entity it decided
    // to release still reads as holding a file here. Judged again, it would be
    // pushed a second time and journalled twice. The first op clears the record
    // and the second then resolves its path through the fallback to `remote`,
    // finds the WINNER's file answering at that name, and retries against it
    // for ever: never destructive, because the agreement it would need is gone,
    // but a device that is never quiet again.
    let already: std::collections::HashSet<EntityId> =
        out.give_up_local_copy.iter().map(|(id, _, _)| *id).collect();
    let (trading, pending) = trading_names(env, personality, settled, leaving_this_pass, busy)?;
    let parked = crate::pass::held_by_a_park(env)?;
    let all = crate::pass::all_entries(env)?;
    // A source a claimant replaces is going, as the main loop reads it: its
    // file is the claimant's, and its trash follows the claimant's upload
    // wherever the server has moved it. Judged at the server's new name, it
    // was given up as a clash there, its record went with it, its trash never
    // ran, and its plain copy stayed on the server beside the sealed one
    // (plat3 75407).
    let replaced: std::collections::HashSet<EntityId> = all
        .iter()
        .filter(|e| !e.remote_deleted && e.status != LocalStatus::OutOfScope)
        .filter_map(|e| e.replaces)
        .collect();
    for entry in all {
        if entry.status == LocalStatus::OutOfScope
            || entry.remote_deleted
            || (entry.status == LocalStatus::Ignored && !entry.holds_a_local_file())
        {
            continue;
        }
        if replaced.contains(&entry.id) {
            continue;
        }
        if entry.local_placement().parent.is_some_and(|p| parked.contains(&p)) {
            continue;
        }
        if !holds(gone, &entry) || already.contains(&entry.id) {
            continue;
        }
        // No key, so never GIVEN UP over a name, as in the main loop: what
        // such an entry holds here -- a placeholder's directory, a vault
        // locked after it was open -- cannot be rescued or judged. Given up, a
        // waiting placeholder lost its destination to the folder still leaving
        // it, and its directory went to the trash with the user's files
        // inside. But its destination is still JUDGED, and a refusal is a
        // hold (`held_destinations`): skipped altogether, a locked vault's
        // move landed on a name this disk refuses and made room by moving the
        // user's own folder aside (B8). Judged, a keyless entry also passes
        // the busy and pending waits below, as any entry does: a verdict
        // against a slot an open op is changing waits a pass for it too, which
        // only delays a hold.
        let keyless = no_key_for(env, &entry).is_some();
        // Mid-operation, as the main loop reads it: a verdict against the
        // slot an open op of this device is about to change waits a pass.
        // The same for an arrival whose chain runs into such an entry -- the
        // name it wants is held by something whose next state is decided by
        // the queue this pass runs, not by this judgement. Judged for real
        // once the op has completed or been overtaken. Without this, a swap
        // this device was half-way through (its cycle-breaker's park
        // answered, then a kill) read every ring as a holder that was not
        // leaving, and three directories were given up as duplicates of
        // each other on the strength of one interrupted op -- finding C3 of
        // the reset's WP1d.
        if busy.contains(&entry.id) {
            continue;
        }
        if pending.contains(&entry.id) {
            out.pending.insert(entry.id);
            continue;
        }
        // Placement inequality, not parent inequality. A server rename inside
        // one folder reaches the same clash with nothing reparented, and a
        // trigger watching only the parent would sail straight past it.
        //
        // Against the agreement, and where it stands: a folder the user has
        // moved here and not agreed is not arriving anywhere -- its move goes
        // up -- and one standing where the server now puts it has arrived.
        if entry.remote == *entry.agreed_placement() || entry.remote == *entry.local_placement() {
            continue;
        }
        // Not moving there at all (see `held_here` above). Judged there, a
        // case twin at its server name made it give up its only copy here.
        if crate::pass::held_outside_its_vault(env, &entry)? {
            continue;
        }
        let mut names: Vec<String> = settled
            .get(&entry.remote.parent)
            .map(|v| {
                v.iter()
                    .filter(|(id, _)| *id != entry.id)
                    // A sibling this same round is moving out of its name does
                    // not hold that name against THIS arrival -- but only when
                    // the two are trading, so that letting go is guaranteed to
                    // free the name, and only for the one arrival that takes
                    // it. See `trading_names`. Defect AE.
                    .filter(|(id, _)| trading.get(&entry.id) != Some(id))
                    .map(|(_, n)| n.clone())
                    .collect()
            })
            .unwrap_or_default();
        let entrant = names.len();
        names.push(entry.remote.name.clone());
        let resolved = jd_vfs::resolve_siblings(&names, personality);
        // A collision with something already in the destination, and -- the
        // half nothing else judges -- whether the destination name can be
        // held here at all. The main loop resolves an entry against its
        // AGREED name, so for an entry the server has just renamed nobody has
        // asked of the new name; the move then carried an unholdable name to
        // the disk, which refused it every pass, for ever, with nothing said.
        // Too long and empty are this verdict's; so is a name the disk itself
        // refused (`NAME_REFUSED`), which outranks the personality's guess.
        //
        // ReservedPrefix stays out, and the reason is load-bearing. An entry
        // whose server name is `.jd-swap-...` is one an interrupted rename
        // left half finished, and the operation that renames it back is the
        // only thing that will ever clean it up. Parking it here for
        // `ReservedPrefix` -- which is true of the name, and beside the point
        // -- cancels that recovery and strands the scratch name on the server
        // for ever.
        let refused_here = refused.get(&entry.id).is_some_and(|n| *n == entry.remote.name);
        let taken = match &resolved[entrant].outcome {
            jd_vfs::LocalName::Unsyncable(reason) => matches!(
                reason,
                UnsyncableReason::CaseClash { .. }
                    | UnsyncableReason::UnicodeClash { .. }
                    | UnsyncableReason::DuplicateName { .. }
                    | UnsyncableReason::NameTooLong { .. }
                    | UnsyncableReason::Empty
            )
            .then(|| reason.clone()),
            _ if refused_here => Some(UnsyncableReason::NameTooLong { bytes: entry.remote.name.len(), limit: 0 }),
            jd_vfs::LocalName::AsIs(name) | jd_vfs::LocalName::Escaped { local: name, .. } => {
                // Length is checked against the resolved name, as the main
                // loop does: escaping lengthens. Measured in the destination's
                // own folder.
                let parent_len = entry
                    .remote
                    .parent
                    .and_then(|id| folder_paths.get(&id).copied())
                    .map(|len| len + 1)
                    .unwrap_or(0);
                let total = parent_len + name.len();
                (!jd_vfs::path_fits(total, root_prefix_bytes, personality)).then(|| {
                    UnsyncableReason::PathTooLong {
                        bytes: total + root_prefix_bytes + 1,
                        limit: personality.max_path_bytes,
                    }
                })
            }
        };
        if let Some(reason) = taken {
            if keyless {
                out.held_destinations.push((entry.id, reason, entry.remote.parent));
            } else {
                out.give_up_local_copy.push((entry.id, reason, entry.remote.parent));
            }
        }
    }
    Ok(())
}

/// Entries that are trading names with each other this round.
///
/// A holder about to vacate its name should not make an arrival give up its
/// copy -- but "about to vacate" read from the record alone is too generous. It
/// also describes a holder whose move is half-finished, stuck, or being put back
/// by a peer, and exempting one of those hands the arrival a name that never
/// comes free: the estate's peer-put-back kill sweep fails exactly there.
///
/// The safe case is a CLOSED one. If the name this entry wants is held by
/// somebody who wants the name held by somebody... and the chain comes back
/// here, then every name in it is vacated by the same round, and the planner's
/// cycle-breaker already knows how to sequence that -- it parks one, moves the
/// rest, and brings the parked one in last. That is the machinery that was
/// planned and then thrown away when naming parked the entities first: on the
/// two-folder case the planner had `broken_cycles` right and its ops were
/// refused because the entries were already `Unsyncable`.
///
/// Anything that does not close is left alone and judged as before.
fn trading_names(
    env: &ExecEnv,
    personality: &Personality,
    settled: &HashMap<Option<i64>, Vec<(EntityId, String)>>,
    leaving_this_pass: &std::collections::HashSet<EntityId>,
    busy: &std::collections::HashSet<EntityId>,
) -> Result<(HashMap<EntityId, EntityId>, std::collections::HashSet<EntityId>), ExecError> {
    // Who is standing on each name, and what each mover is reaching for.
    let mut holder_of: HashMap<(Option<i64>, String), EntityId> = HashMap::new();
    for (parent, names) in settled {
        for (id, name) in names {
            holder_of.insert((*parent, jd_vfs::comparison_key(name, personality)), *id);
        }
    }
    let mut wants: HashMap<EntityId, (Option<i64>, String)> = HashMap::new();
    // Holders the server has under an engine scratch name: a park this
    // pass's put-back owns, so where each stands next is decided this pass,
    // as for a busy holder.
    let mut scratch_named: std::collections::HashSet<EntityId> = std::collections::HashSet::new();
    for entry in crate::pass::all_entries(env)? {
        if jd_vfs::is_internal(&entry.remote.name) {
            scratch_named.insert(entry.id);
        }
        if leaving_this_pass.contains(&entry.id) {
            wants.insert(
                entry.id,
                (
                    entry.remote.parent,
                    jd_vfs::comparison_key(&entry.remote.name, personality),
                ),
            );
        }
    }
    // Each arrival, and the ONE holder it displaces.
    //
    // A closed chain vacates every name in it, but each of those names is
    // handed to exactly one member -- so the exemption is a pairing, not a
    // pass. Written as a set, a trading holder stopped counting against EVERY
    // arrival in the parent, and an unrelated newcomer at the same slot walked
    // past a clash nobody had resolved: on a folding volume, a server holding
    // `A`, `B` and `b` while `A` and `B` traded names ended with the user's
    // third folder conflict-renamed ON THE SERVER by a device that had only
    // been told about renames. The planner cannot catch that -- a mover waits
    // on one blocker and the occupant map holds current slots only. Found in
    // review by public-html-0e; pinned by
    // `a_swap_does_not_let_an_unrelated_case_twin_past_the_clash`.
    //
    // Four endings to the walk. CLOSED, back at the start: every name in
    // the chain is vacated by the round and each arrival is paired with the
    // holder it displaces -- the original rule. OPEN, at a name NO settled
    // entry holds: the chain is vacated by the round too, by the holders'
    // own moves and nothing else, and the arrival is paired with the one
    // holder it displaces just the same (`R` arriving at `P` while `P`
    // leaves for a free `Q`: parked as a duplicate of `P` instead, `R` gave
    // up its own directory to the OS trash and was re-created from the
    // server, the lagging-record family in naming). STOPPED, at a holder
    // that is not moving, or at a repeat that is not the start (a cycle the
    // arrival is not part of): no exemption, judged as before. PENDING, at a
    // holder with an open op of this device's own (`busy`): where that
    // holder stands next is decided by the queue this pass runs, so the
    // arrival is neither paired nor judged -- it waits a pass, as a busy
    // arrival itself does in the main loop. Built on
    // `leaving_this_pass` and nothing wider: a parked or half-parked holder
    // has a remote placement unlike the one it holds and is NOT leaving this
    // pass, and exempting it hands the arrival a name that never comes free
    // (a finisher then runs ahead of its park). Identity plays no part: the
    // planner sequences the arrival behind the holder's move, so it never
    // meets the holder's directory and nothing is stepped aside.
    //
    // At most ONE arrival per vacated slot, whichever the walk pairs first
    // by lowest entity id: two arrivals whose names fold to one vacated key
    // are the server naming two entities for one local slot, a real clash
    // whatever the holder does, and the second is judged as before. In the
    // case-twin pin the retake makes `A` and `B`'s chain close through each
    // other, so the twin's walk stops at a holder that is not its own start
    // and it is judged as before -- both halves hold.
    let mut trading: HashMap<EntityId, EntityId> = HashMap::new();
    let mut pending: std::collections::HashSet<EntityId> = std::collections::HashSet::new();
    let mut slot_taken: HashMap<(Option<i64>, String), EntityId> = HashMap::new();
    let mut starts: Vec<EntityId> = wants.keys().copied().collect();
    starts.sort_by_key(|id| (id.is_provisional(), id.server_id));
    for start in starts {
        let mut at = start;
        let Some(target) = wants.get(&start).cloned() else { continue };
        let displaces = holder_of.get(&target).copied();
        // Bounded by the number of movers: a chain longer than that has
        // repeated somebody, and a repeat that is not the start is a chain
        // running into a cycle it is not part of.
        let mut paired = false;
        for _ in 0..=wants.len() {
            let Some(next_target) = wants.get(&at) else { break };
            let Some(next) = holder_of.get(next_target) else {
                // Open: the chain ends at a name nobody holds.
                paired = true;
                break;
            };
            if *next == start {
                // Closed.
                paired = true;
                break;
            }
            if busy.contains(next) || scratch_named.contains(next) {
                // Pending: the holder is mid-operation on this device, or
                // stands under a scratch name the put-back is resolving. A
                // chain stopped there judged every arrival behind it a
                // duplicate of names the round was vacating, and the park of
                // an arrival whose own directory stood at its own name sent
                // that directory to the trash, rescuing a save not yet sent
                // out to the root as a new file (shown kill2 75112, swap off).
                pending.insert(start);
                break;
            }
            at = *next;
        }
        if !paired {
            continue;
        }
        let Some(holder) = displaces else { continue };
        if slot_taken.contains_key(&target) {
            continue;
        }
        slot_taken.insert(target, start);
        trading.insert(start, holder);
    }
    Ok((trading, pending))
}

/// Is this an encrypted entry this device has no key for?
///
/// `Some(PendingKey)` means it waits: not an error, not a defect, and not
/// something the user does anything about *here* — the key arrives from
/// somewhere else or it does not. `None` means carry on with the ordinary name
/// resolution, which for an encrypted file runs against its **decrypted** name,
/// because that is the name that has to fit on this disk and the name a case
/// clash would be about.
///
/// A folder with no key is held back, and that is the load-bearing half. A
/// folder is encrypted so that everything inside it is; materializing one on a
/// device that cannot encrypt means the next file the user drops into it goes up
/// in the clear, into a folder they were told was private.
fn no_key_for(env: &ExecEnv, entry: &Entry) -> Option<LocalStatus> {
    if !entry.is_encrypted {
        return None;
    }
    if env.vault.is_none() {
        return Some(LocalStatus::PendingKey);
    }
    if entry.id.entity_type == EntityType::Folder {
        // A folder's own name is plaintext on the server; the vault key is what
        // makes it safe to have, not what makes it readable.
        return None;
    }
    if entry.id.is_provisional() {
        // Created here, inside an encrypted folder, and not yet uploaded. There
        // is no grant to hold because the file does not exist on the server —
        // this device mints its key when it uploads.
        return None;
    }
    // A grant, and a name that came out of it. The name is the proof that
    // matters: a grant that will not open, or metadata this build could not
    // read, leaves the entry holding the server's placeholder, and materializing
    // *that* is the exact failure the whole design is avoiding.
    match (entry.wrapped_file_key.is_some(), entry.content_id.is_some()) {
        (true, true) => None,
        _ => Some(LocalStatus::PendingKey),
    }
}

/// Who gets first claim on a name.
///
/// Anything already on this disk claims first. That is not a preference, it is
/// the only answer that does not delete data: demoting a materialized file
/// because a lower-numbered sibling turned up would mean removing a file the
/// user can currently see, to make room for one they cannot, over a name clash
/// neither of them caused.
///
/// Everything else goes by server id, which is stable, identical on every
/// device, and survives a state rebuild.
///
/// The consequence, stated honestly: two devices that downloaded a clashing pair
/// in different orders keep different members of it. Both files remain on the
/// server and both devices report the clash, so nothing is lost and the user is
/// told — which is the whole bargain of refusing rather than mangling.
///
/// "Already on this disk" has to mean already on this disk UNDER THE NAME IT IS
/// CLAIMING. Without that, an entry mid-move or mid-rename satisfies it from the
/// placement it is leaving, so a lower-numbered arrival outranks the file
/// already wearing the name and the settled file is the one demoted -- which
/// cost a user the filename they chose, on every device they owned, over a
/// clash that existed on one of them.
///
/// It is the PLACEMENT that has to be settled, not the parent. A rename inside
/// one folder claims a new name with nothing reparented, and a rule comparing
/// folders would call both of them incumbents and let the claimant win on id.
fn resolution_order(e: &Entry) -> (u8, i64) {
    let materialized =
        e.synced_placement.is_some() || e.synced_fingerprint.is_some() || e.id.is_provisional();
    let settled_here = e
        .synced_placement
        .as_ref()
        .map_or(true, |p| *p == e.remote);
    let rank = match (materialized, settled_here) {
        (true, true) => 0,
        (true, false) => 1,
        (false, _) => 2,
    };
    (rank, e.id.server_id)
}

/// Length in bytes of each tracked folder's path below the root.
fn folder_path_lengths(env: &ExecEnv) -> Result<HashMap<i64, usize>, ExecError> {
    let mut out = HashMap::new();
    for entry in crate::pass::all_entries(env)? {
        if entry.id.entity_type != EntityType::Folder {
            continue;
        }
        if let Some(path) = crate::pass::relative_path(env, &entry)? {
            out.insert(entry.id.server_id, path.len());
        }
    }
    Ok(out)
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::model::{ContentId, Placement};
    use crate::store::Store;
    use jd_vfs::Fingerprint;

    fn entry(id: EntityId, name: &str) -> Entry {
        Entry {
            id,
            remote: Placement {
                parent: None,
                name: name.into(),
            },
            remote_content: Some(ContentId {
                sha256: "sha".into(),
                size: 1,
            }),
            remote_modified_time: None,
            head_change_id: 1,
            remote_deleted: false,
            is_encrypted: false,
            content_id: None,
            synced_remote_content: None,
            synced_content: None,
            synced_placement: None,
            synced_fingerprint: None,
            local_name: None,
            status: LocalStatus::PendingDownload,
            wrapped_file_key: None,
            replaces: None,
            stand_in: None,
            stands_at: None,
            own_file: None,
            last_seen_sha: None,
            downloaded_file: None,
            own_file_seen_at: None,
            remote_unsyncable: false,
        }
    }

    /// An entry that has completed a sync and is therefore on this disk.
    fn materialized(id: EntityId, name: &str) -> Entry {
        let mut e = entry(id, name);
        e.synced_placement = Some(e.remote.clone());
        e.synced_content = e.remote_content.clone();
        e.synced_fingerprint = Some(Fingerprint {
            size: 1,
            mtime_ns: 1,
            file_id: id.server_id as u64,
            birth_ns: 0,
        });
        e.status = LocalStatus::Synced;
        e
    }

    struct Fixture {
        _dir: std::path::PathBuf,
        store: Store,
    }

    fn fixture(tag: &str) -> Fixture {
        let dir = std::env::temp_dir().join(format!(
            "jd-naming-{}-{}-{:?}",
            tag,
            std::process::id(),
            std::thread::current().id()
        ));
        let _ = std::fs::remove_dir_all(&dir);
        std::fs::create_dir_all(&dir).unwrap();
        let store = Store::open(&dir.join("state.db")).unwrap();
        Fixture { _dir: dir, store }
    }

    impl Drop for Fixture {
        fn drop(&mut self) {
            let _ = std::fs::remove_dir_all(&self._dir);
        }
    }

    /// Naming needs a store and nothing else, so the rest of the environment is
    /// a stub that would panic loudly if this layer ever reached for it.
    fn env(store: &Store) -> ExecEnv<'_> {
        crate::execute::ExecEnv {
            store,
            vfs: &NoFs,
            api: &NoNet,
            now_ms: &|| 0,
            conflict_name: &|n: &str, _s: u32| n.to_string(),
            vault: None,
            stand_down: &|| false,
        }
    }

    /// The same, on a device that was linked with encrypted folders enabled.
    fn env_with_vault<'a>(store: &'a Store, vault: &'a crate::vault::Vault) -> ExecEnv<'a> {
        ExecEnv {
            vault: Some(vault),
            ..env(store)
        }
    }

    fn a_vault() -> (crate::vault::Vault, String) {
        let kp = jd_crypto::vault::generate_vault_keypair();
        let public = kp.public_key_b64.clone();
        (
            crate::vault::Vault::from_secret_key(&kp.secret_key).unwrap(),
            public,
        )
    }

    struct NoFs;
    impl jd_vfs::Vfs for NoFs {
        fn personality(&self) -> Personality {
            Personality::linux()
        }
        fn root(&self) -> Option<std::path::PathBuf> {
            None
        }
        fn read_dir(&self, _p: &std::path::Path) -> jd_vfs::VfsResult<Vec<jd_vfs::DirEntry>> {
            Ok(Vec::new())
        }
        fn read_dir_all(&self, _p: &std::path::Path) -> jd_vfs::VfsResult<Vec<jd_vfs::DirEntry>> {
            Ok(Vec::new())
        }
        fn fingerprint(&self, _p: &std::path::Path) -> jd_vfs::VfsResult<Option<Fingerprint>> {
            Ok(None)
        }
        fn fingerprint_and_change_time(&self, _p: &std::path::Path) -> jd_vfs::VfsResult<Option<(Fingerprint, u64)>> {
            Ok(None)
        }
        fn directory_id(&self, _p: &std::path::Path) -> jd_vfs::VfsResult<Option<u64>> {
            Ok(None)
        }
        fn hash(&self, _p: &std::path::Path) -> jd_vfs::VfsResult<String> {
            unreachable!("naming does not read file contents")
        }
        fn create_dir(&self, _p: &std::path::Path) -> jd_vfs::VfsResult<()> {
            unreachable!("naming does not touch the filesystem")
        }
        fn rename(&self, _a: &std::path::Path, _b: &std::path::Path) -> jd_vfs::VfsResult<()> {
            unreachable!("naming does not touch the filesystem")
        }
        fn trash(&self, _p: &std::path::Path) -> jd_vfs::VfsResult<()> {
            unreachable!("naming never deletes anything")
        }
        fn spool(&self, _t: &std::path::Path, _op: i64) -> jd_vfs::VfsResult<Box<dyn jd_vfs::SpoolFile>> {
            unreachable!("naming does not transfer bytes")
        }
        fn open_read(&self, _p: &std::path::Path) -> jd_vfs::VfsResult<Box<dyn jd_vfs::ReadSeek>> {
            unreachable!("naming does not transfer bytes")
        }
        #[allow(clippy::type_complexity)]
        fn open_file(
            &self,
            _p: &std::path::Path,
        ) -> jd_vfs::VfsResult<Option<(Box<dyn jd_vfs::ReadSeek>, jd_vfs::Fingerprint)>> {
            unreachable!("naming does not transfer bytes")
        }
        fn scratch(&self) -> jd_vfs::VfsResult<Box<dyn jd_vfs::ScratchFile>> {
            unreachable!("naming does not transfer bytes")
        }
    }

    struct NoNet;
    impl jd_proto::DriveApi for NoNet {
        fn action(
            &self,
            _name: &str,
            _body: serde_json::Value,
        ) -> Result<serde_json::Value, jd_proto::ProtoError> {
            unreachable!("naming does not talk to the server")
        }
        fn action_idempotent(
            &self,
            _name: &str,
            _body: serde_json::Value,
            _key: &str,
        ) -> Result<serde_json::Value, jd_proto::ProtoError> {
            unreachable!("naming does not talk to the server")
        }
        fn upload(
            &self,
            _p: &jd_proto::UploadParams,
            _r: &mut dyn jd_proto::ReadSeek,
        ) -> Result<jd_proto::UploadOutcome, jd_proto::ProtoError> {
            unreachable!("naming does not transfer bytes")
        }
        fn download(
            &self,
            _url: &str,
            _from: u64,
            _out: &mut dyn std::io::Write,
        ) -> Result<u64, jd_proto::ProtoError> {
            unreachable!("naming does not transfer bytes")
        }
    }

    #[test]
    fn a_spelling_the_disk_holds_is_kept_when_the_volume_cannot_tell_it_apart() {
        // The Mac agreed on the composed spelling and its disk holds the
        // decomposed one -- written down as the local name because the server
        // could not be asked to match (the byte-name is another file's). The
        // resolved name is `AsIs` and equal to the agreement, which used to
        // mean "no mapping" and erased the record every pass; the scan then
        // read the disk as a rename every pass, and the record was written
        // twice a pass for ever.
        let f = fixture("respell-kept");
        let mut e = materialized(EntityId::file(1), "caf\u{e9}-1.txt");
        e.local_name = Some("cafe\u{301}-1.txt".into());
        f.store.put_entry(&e).unwrap();

        let out = apply_naming(&env(&f.store), &Personality::macos(), 10).unwrap();
        assert!(out.is_empty());
        let e = f.store.get_entry(EntityId::file(1)).unwrap().unwrap();
        assert_eq!(
            e.local_name.as_deref(),
            Some("cafe\u{301}-1.txt"),
            "a spelling this volume cannot distinguish from the agreed one is the disk's answer, not a stale mapping"
        );
    }

    #[test]
    fn a_local_name_that_means_something_else_is_still_recomputed() {
        // The keep is narrow: only a spelling that folds equal. Anything else
        // on record is a mapping this personality does not produce and is
        // brought back in step, exactly as before.
        let f = fixture("respell-not-kept");
        let mut e = materialized(EntityId::file(1), "caf\u{e9}-1.txt");
        e.local_name = Some("coffee-1.txt".into());
        f.store.put_entry(&e).unwrap();

        apply_naming(&env(&f.store), &Personality::macos(), 10).unwrap();
        let e = f.store.get_entry(EntityId::file(1)).unwrap().unwrap();
        assert_eq!(e.local_name, None);
    }

    #[test]
    fn a_legal_name_gets_no_mapping_at_all() {
        let f = fixture("plain");
        f.store
            .put_entry(&entry(EntityId::file(1), "Report.txt"))
            .unwrap();

        let out = apply_naming(&env(&f.store), &Personality::linux(), 10).unwrap();
        assert!(out.is_empty());
        let e = f.store.get_entry(EntityId::file(1)).unwrap().unwrap();
        assert_eq!(
            e.local_name, None,
            "no mapping means no row to keep in step"
        );
    }

    #[test]
    fn a_parked_entry_is_judged_where_the_server_says_it_is() {
        // It lost the name in folder 1 and was parked. The server has since put
        // it in folder 2, where nothing else wants that name -- so the park is
        // over, and saying so is the only way it ever gets there. Judging it in
        // the folder it was last agreed to be in is a closed loop: it lost the
        // name there, so its move was never applied; its move was never
        // applied, so it is still judged there. One device applied the move and
        // the other kept the file frozen in a folder it had already left, both
        // reporting themselves settled.
        let f = fixture("parkedmove");
        // Both folders have to exist as entries: everything in a pass is found
        // by walking down from the root, so a file under a folder nothing
        // tracks is never reached at all.
        f.store
            .put_entry(&materialized(EntityId::folder(1), "Shared"))
            .unwrap();
        f.store
            .put_entry(&materialized(EntityId::folder(2), "Elsewhere"))
            .unwrap();

        // The one holding the name, and holding the file.
        let mut winner = materialized(EntityId::file(1), "slot-2.dat");
        winner.remote.parent = Some(1);
        winner.synced_placement = Some(Placement {
            parent: Some(1),
            name: "slot-2.dat".into(),
        });
        f.store.put_entry(&winner).unwrap();

        // The parked one, whose agreement still points at folder 1 while the
        // server has it in folder 2.
        let mut parked = entry(EntityId::file(2), "slot-2.dat");
        parked.remote.parent = Some(2);
        parked.synced_placement = Some(Placement {
            parent: Some(1),
            name: "slot-2.dat".into(),
        });
        parked.status = LocalStatus::Unsyncable(UnsyncableReason::DuplicateName {
            with: "slot-2.dat".into(),
        });
        f.store.put_entry(&parked).unwrap();

        apply_naming(&env(&f.store), &Personality::linux(), 10).unwrap();

        let after = f.store.get_entry(EntityId::file(2)).unwrap().unwrap();
        assert_eq!(
            after.status,
            LocalStatus::Synced,
            "the clash is over -- it is not in that folder any more"
        );
        assert_eq!(
            f.store.get_entry(EntityId::file(1)).unwrap().unwrap().status,
            LocalStatus::Synced,
            "and the one that won the name is untouched"
        );
    }

    #[test]
    fn a_parked_entry_that_has_not_moved_stays_parked() {
        // The counterpart, and the reason the rule says "where the server says
        // it is" rather than "somewhere else": an entry still sitting in the
        // folder it lost the name in has nothing new to say.
        let f = fixture("parkedstill");
        f.store
            .put_entry(&materialized(EntityId::folder(1), "Shared"))
            .unwrap();

        let mut winner = entry(EntityId::file(1), "slot-2.dat");
        winner.remote.parent = Some(1);
        winner.synced_placement = Some(Placement {
            parent: Some(1),
            name: "slot-2.dat".into(),
        });
        f.store.put_entry(&winner).unwrap();

        let mut parked = entry(EntityId::file(2), "slot-2.dat");
        parked.remote.parent = Some(1);
        parked.synced_placement = Some(Placement {
            parent: Some(1),
            name: "slot-2.dat".into(),
        });
        parked.status = LocalStatus::Unsyncable(UnsyncableReason::DuplicateName {
            with: "slot-2.dat".into(),
        });
        f.store.put_entry(&parked).unwrap();

        apply_naming(&env(&f.store), &Personality::linux(), 10).unwrap();

        assert!(
            matches!(
                f.store.get_entry(EntityId::file(2)).unwrap().unwrap().status,
                LocalStatus::Unsyncable(UnsyncableReason::DuplicateName { .. })
            ),
            "two live entries still want one name in one folder"
        );
    }

    #[test]
    fn an_entry_waiting_for_a_key_does_not_park_a_real_file_in_a_folder_it_has_left() {
        // The harm runs the other way here. A device with no key for an
        // encrypted file holds nothing on disk for it; if the server moves that
        // file elsewhere, the stale agreement keeps it claiming a name in the
        // old folder -- and a real file that wants that name is parked against
        // a rival which is not there, and which nothing will ever move.
        let f = fixture("pendingkeymove");
        f.store
            .put_entry(&materialized(EntityId::folder(1), "Shared"))
            .unwrap();
        f.store
            .put_entry(&materialized(EntityId::folder(2), "Elsewhere"))
            .unwrap();

        // No key for this one, and the server has since moved it to folder 2.
        let mut keyless = entry(EntityId::file(1), "notes.txt");
        keyless.is_encrypted = true;
        keyless.remote.parent = Some(2);
        keyless.synced_placement = Some(Placement {
            parent: Some(1),
            name: "notes.txt".into(),
        });
        keyless.status = LocalStatus::PendingKey;
        f.store.put_entry(&keyless).unwrap();

        // An ordinary file that wants that name in folder 1, and can have it.
        let mut real = entry(EntityId::file(2), "notes.txt");
        real.remote.parent = Some(1);
        f.store.put_entry(&real).unwrap();

        apply_naming(&env(&f.store), &Personality::linux(), 10).unwrap();

        let after = f.store.get_entry(EntityId::file(2)).unwrap().unwrap();
        assert!(
            !matches!(after.status, LocalStatus::Unsyncable(_)),
            "nothing is in that folder to clash with, got {:?}",
            after.status
        );
        assert_eq!(
            f.store.get_entry(EntityId::file(1)).unwrap().unwrap().status,
            LocalStatus::PendingKey,
            "and the one waiting for a key is still waiting for it"
        );
    }

    #[test]
    fn a_colon_is_escaped_on_windows_and_left_alone_on_linux() {
        for (personality, expect) in [
            (Personality::windows(), Some("Q3%3A final.xlsx".to_string())),
            (Personality::linux(), None),
        ] {
            let f = fixture("colon");
            f.store
                .put_entry(&entry(EntityId::file(1), "Q3: final.xlsx"))
                .unwrap();
            apply_naming(&env(&f.store), &personality, 10).unwrap();
            assert_eq!(
                f.store
                    .get_entry(EntityId::file(1))
                    .unwrap()
                    .unwrap()
                    .local_name,
                expect
            );
        }
    }

    #[test]
    fn the_second_of_two_case_clashing_siblings_is_refused_not_mangled() {
        // The temptation is to materialize it as `report (1).txt` so that
        // "everything syncs". That name reads as a rename on the next scan and
        // gets pushed back to the server, renaming the user's file on every
        // device they own.
        let f = fixture("caseclash");
        f.store
            .put_entry(&entry(EntityId::file(1), "Report.txt"))
            .unwrap();
        f.store
            .put_entry(&entry(EntityId::file(2), "report.txt"))
            .unwrap();

        let out = apply_naming(&env(&f.store), &Personality::macos(), 10).unwrap();

        assert_eq!(out.unsyncable.len(), 1);
        assert_eq!(out.unsyncable[0].0, EntityId::file(2));
        assert!(matches!(
            out.unsyncable[0].1,
            UnsyncableReason::CaseClash { .. }
        ));
        // The winner is untouched and materializes normally.
        let winner = f.store.get_entry(EntityId::file(1)).unwrap().unwrap();
        assert_eq!(winner.status, LocalStatus::PendingDownload);
        assert_eq!(winner.local_name, None);
    }

    #[test]
    fn both_case_variants_materialize_where_the_volume_can_tell_them_apart() {
        let f = fixture("caseok");
        f.store
            .put_entry(&entry(EntityId::file(1), "Report.txt"))
            .unwrap();
        f.store
            .put_entry(&entry(EntityId::file(2), "report.txt"))
            .unwrap();

        let out = apply_naming(&env(&f.store), &Personality::linux(), 10).unwrap();
        assert!(out.unsyncable.is_empty());
    }

    #[test]
    fn a_file_already_on_this_disk_keeps_its_name_against_a_lower_numbered_sibling() {
        // Ordering by server id alone would demote the materialized file, and
        // demoting it means removing a file the user can currently see to make
        // room for one they cannot.
        let f = fixture("materialized");
        f.store
            .put_entry(&entry(EntityId::file(1), "Report.txt"))
            .unwrap();
        f.store
            .put_entry(&materialized(EntityId::file(2), "report.txt"))
            .unwrap();

        let out = apply_naming(&env(&f.store), &Personality::macos(), 10).unwrap();

        assert_eq!(out.unsyncable.len(), 1);
        assert_eq!(
            out.unsyncable[0].0,
            EntityId::file(1),
            "the one that is not on disk yields"
        );
        assert_eq!(
            f.store
                .get_entry(EntityId::file(2))
                .unwrap()
                .unwrap()
                .status,
            LocalStatus::Synced
        );
    }

    #[test]
    fn an_entry_recovers_by_itself_when_the_clash_clears() {
        // A user who renames the offending sibling and sees nothing happen has
        // no reason to believe the client works.
        let f = fixture("recover");
        f.store
            .put_entry(&entry(EntityId::file(1), "Report.txt"))
            .unwrap();
        f.store
            .put_entry(&entry(EntityId::file(2), "report.txt"))
            .unwrap();
        apply_naming(&env(&f.store), &Personality::macos(), 10).unwrap();
        assert!(matches!(
            f.store
                .get_entry(EntityId::file(2))
                .unwrap()
                .unwrap()
                .status,
            LocalStatus::Unsyncable(_)
        ));

        // The user renames the winner out of the way on another device.
        let mut winner = f.store.get_entry(EntityId::file(1)).unwrap().unwrap();
        winner.remote.name = "Quarterly.txt".into();
        f.store.put_entry(&winner).unwrap();

        let out = apply_naming(&env(&f.store), &Personality::macos(), 10).unwrap();
        assert_eq!(out.recovered, vec![EntityId::file(2)]);
        assert_eq!(
            f.store
                .get_entry(EntityId::file(2))
                .unwrap()
                .unwrap()
                .status,
            LocalStatus::PendingDownload
        );
    }

    #[test]
    fn a_standing_clash_is_not_re_reported_every_pass() {
        // One problem repeated a thousand times is a panel nobody reads.
        let f = fixture("norepeat");
        f.store
            .put_entry(&entry(EntityId::file(1), "Report.txt"))
            .unwrap();
        f.store
            .put_entry(&entry(EntityId::file(2), "report.txt"))
            .unwrap();

        let first = apply_naming(&env(&f.store), &Personality::macos(), 10).unwrap();
        let second = apply_naming(&env(&f.store), &Personality::macos(), 10).unwrap();

        assert_eq!(first.unsyncable.len(), 1);
        assert!(second.unsyncable.is_empty(), "already told them");
    }

    #[test]
    fn something_the_server_deleted_does_not_hold_a_slot_against_a_live_sibling() {
        let f = fixture("deleted");
        let mut gone = entry(EntityId::file(1), "Report.txt");
        gone.remote_deleted = true;
        f.store.put_entry(&gone).unwrap();
        f.store
            .put_entry(&entry(EntityId::file(2), "report.txt"))
            .unwrap();

        let out = apply_naming(&env(&f.store), &Personality::macos(), 10).unwrap();
        assert!(
            out.unsyncable.is_empty(),
            "the surviving file takes the name the deleted one had"
        );
    }

    #[test]
    fn a_path_too_deep_for_the_volume_is_refused_with_that_reason_not_a_name_one() {
        // Every name is legal; the tree is simply deeper than Windows will hold.
        // Told apart from a name problem because the fix is different — the user
        // moves the folder, they do not rename the file.
        let f = fixture("deep");
        let tight = Personality {
            max_path_bytes: 40,
            ..Personality::windows()
        };
        f.store
            .put_entry(&entry(EntityId::file(1), &"a".repeat(30)))
            .unwrap();

        let out = apply_naming(&env(&f.store), &tight, 20).unwrap();
        assert!(matches!(
            out.unsyncable.first().map(|(_, r)| r),
            Some(UnsyncableReason::PathTooLong { .. })
        ));
    }

    /// B3, the path arm. A file held here under a short name that the server
    /// renames to one whose path is too long for this volume is given up at
    /// its DESTINATION, before any move carries the name to the disk.
    /// Judged only by its agreed name, it fitted, and the move went to the
    /// disk to be refused.
    #[test]
    fn a_server_rename_whose_path_is_too_long_here_gives_up_the_copy() {
        let f = fixture("deeprename");
        let tight = Personality {
            max_path_bytes: 40,
            ..Personality::windows()
        };
        let mut e = entry(EntityId::file(1), &"a".repeat(30));
        e.synced_placement = Some(crate::model::Placement { parent: None, name: "a.txt".into() });
        f.store.put_entry(&e).unwrap();

        let out = apply_naming(&env(&f.store), &tight, 20).unwrap();
        assert!(
            out.give_up_local_copy.iter().any(|(id, r, _)| *id == EntityId::file(1) && matches!(r, UnsyncableReason::PathTooLong { .. })),
            "{:?}",
            out.give_up_local_copy
        );
    }

    #[test]
    fn the_same_file_fits_or_does_not_depending_on_where_the_root_is() {
        let deep_root = Personality {
            max_path_bytes: 60,
            ..Personality::windows()
        };
        for (prefix, expect_refused) in [(5usize, false), (45usize, true)] {
            let f = fixture("rootlen");
            f.store
                .put_entry(&entry(EntityId::file(1), &"a".repeat(30)))
                .unwrap();
            let out = apply_naming(&env(&f.store), &deep_root, prefix).unwrap();
            assert_eq!(!out.unsyncable.is_empty(), expect_refused);
        }
    }

    #[test]
    fn out_of_scope_entries_are_left_entirely_alone() {
        // A descoped subtree holds no local presence, so it competes for no
        // names — and touching its status here would undo the descoping.
        let f = fixture("scope");
        let mut descoped = entry(EntityId::file(1), "Report.txt");
        descoped.status = LocalStatus::OutOfScope;
        f.store.put_entry(&descoped).unwrap();
        f.store
            .put_entry(&entry(EntityId::file(2), "report.txt"))
            .unwrap();

        let out = apply_naming(&env(&f.store), &Personality::macos(), 10).unwrap();
        assert!(out.unsyncable.is_empty());
        assert_eq!(
            f.store
                .get_entry(EntityId::file(1))
                .unwrap()
                .unwrap()
                .status,
            LocalStatus::OutOfScope
        );
    }

    #[test]
    fn siblings_in_different_folders_do_not_compete() {
        let f = fixture("folders");
        let mut folder = entry(EntityId::folder(9), "Sub");
        folder.status = LocalStatus::Synced;
        folder.synced_placement = Some(folder.remote.clone());
        f.store.put_entry(&folder).unwrap();

        f.store
            .put_entry(&entry(EntityId::file(1), "Report.txt"))
            .unwrap();
        let mut nested = entry(EntityId::file(2), "report.txt");
        nested.remote.parent = Some(9);
        f.store.put_entry(&nested).unwrap();

        let out = apply_naming(&env(&f.store), &Personality::macos(), 10).unwrap();
        assert!(out.unsyncable.is_empty());
    }

    #[test]
    fn resolution_is_the_same_on_two_runs_over_the_same_state() {
        // Two devices, and the same device after a state rebuild, must agree
        // about which sibling is real.
        let f = fixture("stable");
        for (id, name) in [(1, "A.txt"), (2, "a.txt"), (3, "a.TXT")] {
            f.store.put_entry(&entry(EntityId::file(id), name)).unwrap();
        }
        let first = apply_naming(&env(&f.store), &Personality::windows(), 10).unwrap();

        let g = fixture("stable2");
        for (id, name) in [(3, "a.TXT"), (1, "A.txt"), (2, "a.txt")] {
            g.store.put_entry(&entry(EntityId::file(id), name)).unwrap();
        }
        let second = apply_naming(&env(&g.store), &Personality::windows(), 10).unwrap();

        assert_eq!(first.unsyncable, second.unsyncable);
        assert_eq!(
            first
                .unsyncable
                .iter()
                .map(|(id, _)| *id)
                .collect::<Vec<_>>(),
            vec![EntityId::file(2), EntityId::file(3)],
            "the lowest server id wins, whatever order they arrived in"
        );
    }

    // ---- encrypted entries -------------------------------------------------

    /// An encrypted file with `wrapped`, as the server would send it: a
    /// placeholder name, because the real one is inside the metadata blob.
    fn encrypted_file(id: i64, wrapped: Option<&str>) -> Entry {
        let mut e = entry(EntityId::file(id), &format!("encrypted-file-{id}"));
        e.is_encrypted = true;
        e.wrapped_file_key = wrapped.map(str::to_string);
        e
    }

    fn status_of(store: &Store, id: EntityId) -> LocalStatus {
        store.get_entry(id).unwrap().unwrap().status
    }

    #[test]
    fn an_encrypted_file_on_a_device_with_no_key_waits_for_one() {
        // Not a naming problem and not a defect. This is what every device
        // looks like before its user turns on encrypted folders, and the only
        // thing that fixes it happens somewhere else.
        let f = fixture("enc-nokey");
        f.store.put_entry(&encrypted_file(1, None)).unwrap();
        f.store
            .put_entry(&encrypted_file(2, Some("a grant this device cannot use")))
            .unwrap();

        let out = apply_naming(&env(&f.store), &Personality::linux(), 10).unwrap();

        assert_eq!(
            status_of(&f.store, EntityId::file(1)),
            LocalStatus::PendingKey
        );
        assert_eq!(
            status_of(&f.store, EntityId::file(2)),
            LocalStatus::PendingKey,
            "a grant is worth nothing without the vault key it was sealed to"
        );
        assert!(
            out.unsyncable.is_empty(),
            "waiting for a key is not something to alert about, per file, forever"
        );
    }

    #[test]
    fn an_encrypted_file_whose_grant_has_not_arrived_waits_for_it() {
        // The device can read encrypted folders; this particular file has not
        // been granted to it yet. Common while somebody is still sharing.
        let f = fixture("enc-nogrant");
        let (vault, _) = a_vault();
        f.store.put_entry(&encrypted_file(1, None)).unwrap();

        apply_naming(&env_with_vault(&f.store, &vault), &Personality::linux(), 10).unwrap();

        assert_eq!(
            status_of(&f.store, EntityId::file(1)),
            LocalStatus::PendingKey
        );
    }

    #[test]
    fn an_encrypted_file_this_device_can_open_gets_an_ordinary_name_verdict() {
        // Once the grant is held and the metadata has been read, the file is a
        // file: its DECRYPTED name is what has to fit on this disk and what a
        // case clash would be about. Nothing about it is special any more.
        let f = fixture("enc-grantable");
        let (vault, public) = a_vault();
        let grant =
            jd_crypto::drive::wrap_file_key_to(&jd_crypto::drive::FileKey::generate(), &public)
                .unwrap();
        let mut e = encrypted_file(1, Some(&grant));
        e.remote.name = "Quarterly plan.docx".into();
        e.content_id = Some("cid-1".into());
        f.store.put_entry(&e).unwrap();

        let out =
            apply_naming(&env_with_vault(&f.store, &vault), &Personality::linux(), 10).unwrap();

        assert_eq!(
            status_of(&f.store, EntityId::file(1)),
            LocalStatus::PendingDownload,
            "it is ready to be fetched, not waiting and not refused"
        );
        assert!(out.unsyncable.is_empty());
    }

    #[test]
    fn a_grant_whose_metadata_never_opened_leaves_the_file_waiting() {
        // A grant is not enough on its own. If the blob it unlocks could not be
        // read, the entry is still holding the SERVER's placeholder name, and
        // materializing that is the exact failure the design exists to avoid.
        let f = fixture("enc-nometa");
        let (vault, public) = a_vault();
        let grant =
            jd_crypto::drive::wrap_file_key_to(&jd_crypto::drive::FileKey::generate(), &public)
                .unwrap();
        let mut e = encrypted_file(1, Some(&grant));
        e.content_id = None;
        f.store.put_entry(&e).unwrap();

        apply_naming(&env_with_vault(&f.store, &vault), &Personality::linux(), 10).unwrap();

        assert_eq!(
            status_of(&f.store, EntityId::file(1)),
            LocalStatus::PendingKey
        );
    }

    #[test]
    fn an_encrypted_folder_materializes_only_where_its_contents_could_be_encrypted() {
        // The half that leaks. A materialized encrypted folder is an ordinary
        // directory to the user, so the next thing they drop into it goes
        // straight up — and on a device that cannot encrypt, it goes up in the
        // clear, into a folder they were told was private. Holding the folder
        // off THAT disk is what makes it impossible rather than unlikely.
        let (vault, _) = a_vault();
        for with_key in [false, true] {
            let f = fixture(if with_key { "enc-dir-key" } else { "enc-dir" });
            let mut folder = entry(EntityId::folder(1), "Private");
            folder.is_encrypted = true;
            f.store.put_entry(&folder).unwrap();

            let e = env(&f.store);
            let with_vault = env_with_vault(&f.store, &vault);
            apply_naming(
                if with_key { &with_vault } else { &e },
                &Personality::linux(),
                10,
            )
            .unwrap();

            let status = status_of(&f.store, EntityId::folder(1));
            if with_key {
                assert_ne!(
                    status,
                    LocalStatus::PendingKey,
                    "a device that can encrypt may hold the folder"
                );
            } else {
                assert_eq!(
                    status,
                    LocalStatus::PendingKey,
                    "a device that cannot encrypt must not hold the folder"
                );
            }
        }
    }

    #[test]
    fn a_file_created_locally_inside_a_vault_is_not_kept_waiting_for_a_grant() {
        // It has no grant because it does not exist on the server yet — this
        // device mints its key when it uploads. Treating that as "waiting for a
        // key" would mean a file dropped into a vault folder never leaves the
        // computer.
        let f = fixture("enc-local-new");
        let (vault, _) = a_vault();
        let mut e = entry(EntityId::file(-3), "notes.txt");
        e.is_encrypted = true;
        e.status = LocalStatus::PendingUpload;
        f.store.put_entry(&e).unwrap();

        apply_naming(&env_with_vault(&f.store, &vault), &Personality::linux(), 10).unwrap();

        assert_eq!(
            status_of(&f.store, EntityId::file(-3)),
            LocalStatus::PendingUpload
        );
    }

    #[test]
    fn a_grant_arriving_moves_a_waiting_file_off_the_waiting_list() {
        // The recovery direction. A file that waited for a key and then got one
        // has to leave PendingKey by itself — a status nothing ever clears is a
        // file that never syncs again.
        let f = fixture("enc-grant-arrives");
        let (vault, public) = a_vault();
        f.store.put_entry(&encrypted_file(1, None)).unwrap();
        let env = env_with_vault(&f.store, &vault);
        apply_naming(&env, &Personality::linux(), 10).unwrap();
        assert_eq!(
            status_of(&f.store, EntityId::file(1)),
            LocalStatus::PendingKey
        );

        let grant =
            jd_crypto::drive::wrap_file_key_to(&jd_crypto::drive::FileKey::generate(), &public)
                .unwrap();
        let mut e = f.store.get_entry(EntityId::file(1)).unwrap().unwrap();
        e.wrapped_file_key = Some(grant);
        e.content_id = Some("cid-1".into());
        f.store.put_entry(&e).unwrap();

        apply_naming(&env, &Personality::linux(), 10).unwrap();
        assert_ne!(
            status_of(&f.store, EntityId::file(1)),
            LocalStatus::PendingKey,
            "the key arrived; it is not waiting for one any more"
        );
    }
    // ---- two encrypted files with one name ---------------------------------

    fn vault_file(id: i64, name: &str) -> Entry {
        let mut e = entry(
            EntityId {
                entity_type: EntityType::File,
                server_id: id,
            },
            name,
        );
        e.is_encrypted = true;
        e
    }

    fn losers(entries: &[Entry]) -> Vec<(i64, String)> {
        let names: Vec<String> = entries.iter().map(|e| e.remote.name.clone()).collect();
        let p = Personality::linux();
        let resolved = jd_vfs::resolve_siblings(&names, &p);
        let pairs: Vec<(Entry, jd_vfs::Resolved)> =
            entries.iter().cloned().zip(resolved).collect();
        let mut out: Vec<(i64, String)> = duplicate_losers(&pairs, &p, &Gone::new())
            .into_iter()
            .map(|(id, name)| (id.server_id, name))
            .collect();
        out.sort();
        out
    }

    #[test]
    fn the_lower_server_id_keeps_a_duplicated_name() {
        let got = losers(&[vault_file(7, "report.txt"), vault_file(9, "report.txt")]);
        assert_eq!(got, vec![(9, "report (2).txt".to_string())]);
    }

    #[test]
    fn who_gives_up_the_name_does_not_depend_on_the_order_they_are_seen_in() {
        // The whole reason the rule is the server id. Resolution order ranks
        // materialized entries first, so a file already on disk here and not on
        // the other computer would be the winner here and the loser there --
        // each device renaming the other's file, forever, neither ever holding
        // still. The id is the same number on every computer.
        let mut here = vault_file(9, "report.txt");
        here.synced_placement = Some(here.remote.clone());
        let there = vault_file(7, "report.txt");
        assert_eq!(
            losers(&[here.clone(), there.clone()]),
            losers(&[there, here]),
            "both computers have to rename the same file"
        );
    }

    #[test]
    fn a_third_file_with_the_same_name_gets_the_next_number() {
        let got = losers(&[
            vault_file(7, "report.txt"),
            vault_file(9, "report.txt"),
            vault_file(11, "report.txt"),
        ]);
        assert_eq!(
            got,
            vec![
                (9, "report (2).txt".to_string()),
                (11, "report (3).txt".to_string()),
            ]
        );
    }

    #[test]
    fn a_number_already_taken_by_a_sibling_is_skipped() {
        let got = losers(&[
            vault_file(7, "report.txt"),
            vault_file(9, "report.txt"),
            vault_file(11, "report (2).txt"),
        ]);
        assert_eq!(got, vec![(9, "report (3).txt".to_string())]);
    }

    #[test]
    fn a_file_the_server_has_never_seen_is_the_one_that_gives_way() {
        // It has no id to compare and nobody has been told about it, so
        // renaming it costs nothing and disturbs nothing.
        let mut fresh = vault_file(-4, "report.txt");
        fresh.id.server_id = -4;
        let known = vault_file(9, "report.txt");
        let got = losers(&[fresh, known]);
        assert_eq!(got, vec![(-4, "report (2).txt".to_string())]);
    }

    #[test]
    fn a_plaintext_duplicate_is_left_alone() {
        // The server enforces uniqueness on a plaintext title, so two of them
        // cannot exist. Renaming on the strength of one would mean acting on a
        // state the server says is impossible -- and the name resolver's
        // ordinary clash reporting is the right answer if it somehow does.
        let mut a = vault_file(7, "report.txt");
        let mut b = vault_file(9, "report.txt");
        a.is_encrypted = false;
        b.is_encrypted = false;
        assert!(losers(&[a, b]).is_empty());
    }

    #[test]
    fn two_different_names_are_not_a_duplicate() {
        assert!(losers(&[vault_file(7, "a.txt"), vault_file(9, "b.txt")]).is_empty());
    }

}
