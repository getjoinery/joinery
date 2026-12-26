//! Carrying out a plan, on a machine that may be switched off mid-instruction.
//!
//! Deciding what should happen is a pure function ([`reconcile`](crate::reconcile)).
//! Doing it is not: every step touches a disk that can fill up and a network
//! that can lose an answer after the work was already done. The discipline that
//! makes that survivable is one rule applied without exception:
//!
//! > **Write down what you are about to do, with the key you will do it under,
//! > before you do it.**
//!
//! That is the ops journal. Each intent is a row carrying an idempotency key,
//! and the key is durable *before* the first byte goes out. So the awkward case
//! — the server applied the change and the answer never came back — costs a
//! retry that the server recognizes rather than a second copy of the file.
//!
//! ## What happens after a crash
//!
//! Anything found `InFlight` at startup was interrupted somewhere unknowable.
//! It is **not** re-run. It is re-derived: the executor asks the server what is
//! actually there now and compares that against the intent. If the server has
//! already done it, the op is finished and the agreement is recorded. If not,
//! it goes back to `Queued` and runs again under its original key. Re-running
//! blindly would be correct for some ops and destructive for others, and the
//! journal cannot tell which from the row alone — only the server can.
//!
//! ## What the executor refuses to be clever about
//!
//! - **Nothing is adopted on a fingerprint's word.** A download is verified by
//!   hashing what actually landed, and the spool is committed only if the file
//!   it replaces still matches what the decision was made against.
//! - **A local file is never unlinked.** Removals go to the trash, so a delete
//!   the engine got wrong is recoverable by the person it happened to.
//! - **A failure is never silently absorbed.** It goes back in the journal with
//!   a backoff, or it is withdrawn on the record because its premise is gone.

use std::io::{Seek, Write};
use std::path::PathBuf;

use serde_json::{json, Value};
use sha2::{Digest, Sha256};

use jd_proto::{DriveApi, ProtoError, UploadParams};
use jd_vfs::Vfs;

use crate::model::{ContentId, EntityId, EntityType, Entry, LocalStatus, Placement};
use crate::order::Plan;
use crate::pass::stat_one;
use crate::reconcile::Action;
use crate::remote::RemoteState;
use crate::round::retry_delay_ms;
use crate::store::{Op, OpState, Store, StoreError};

/// How many times a download will re-mint an expired link before giving up on
/// this attempt. One is enough: a second expiry inside one attempt means
/// something is wrong beyond a stale link, and hammering it is not the answer.
const URL_REMINTS: u32 = 1;

#[derive(Debug, thiserror::Error)]
pub enum ExecError {
    #[error(transparent)]
    Store(#[from] StoreError),
    #[error(transparent)]
    Vfs(#[from] jd_vfs::VfsError),
    #[error(transparent)]
    Proto(#[from] ProtoError),
    /// The server answered something the contract does not allow. Never
    /// retried: repeating a request that produced nonsense produces nonsense.
    #[error("the server answered outside the contract: {0}")]
    Contract(String),
    /// The journal holds an op the executor cannot make sense of — a newer
    /// client's kind, or a corrupted row.
    #[error("unrecognized operation: {0}")]
    UnknownOp(String),
    /// A disk that would not take the bytes: the scratch file an encrypted
    /// upload is written to, most of the time. Retried, because a full or busy
    /// disk is a thing that stops being full or busy.
    #[error("could not write a working file: {0}")]
    Io(#[from] std::io::Error),
    /// The pass was asked to stand down (`ExecEnv::stand_down`) while this op
    /// was in flight, between two chunks of its transfer. Not a failure, and
    /// never classified as one: `run_one` puts the op straight back on the
    /// queue as it was, nothing counted and nothing said.
    #[error("asked to stand down mid-transfer")]
    StoodDown,
}

/// How one operation ended.
#[derive(Debug, Clone, PartialEq, Eq)]
pub enum OpOutcome {
    /// Applied, and the agreement now reflects it.
    Done,
    /// Refused in a way another attempt will not change: the server rejected
    /// it, or this build cannot carry it out. Dropped rather than retried, and
    /// raised as an issue — a person has to decide what happens next.
    Withdrawn(String),
    /// The premise no longer holds — the file was deleted while the op sat in
    /// the queue, the entry is gone from the server. Dropped rather than
    /// retried; the next round decides afresh from what is actually there.
    ///
    /// Separate from `Withdrawn` because nothing here is anybody's problem.
    /// Deleting a file while it happens to be uploading is an ordinary thing to
    /// do, and a soak run found it leaving behind an item asking the user to
    /// look at a file they had just thrown away. The work still stops; it just
    /// stops quietly.
    Overtaken(String),
    /// Try again later. Carries what to say about it in the meantime.
    ///
    /// Only ever for progress some OTHER actor can make while this op sits in
    /// the journal: external state such as a vault unlock or a grant off the
    /// feed, another entity's operation, or an impediment this op has just
    /// cleared itself. Work the ROUND has to plan for this op's own entity can
    /// never be waited for here -- an entity with an open op is skipped by the
    /// round, so the op is what stops the round doing the thing it is waiting
    /// for. That reads as a device politely retrying and is a deadlock.
    ///
    /// The park is the instance: it refused while the local copy held bytes the
    /// server did not have, waiting for an upload only the round could plan,
    /// and spent two thousand attempts doing it. Stand down with `Overtaken`
    /// instead and let the next round decide afresh.
    Retry(String),
    /// Not ready: it waits for another entity's work that is still to come --
    /// the folder it places something in has no server id yet, and that
    /// folder's own create is queued. Decided before the op is in flight
    /// (`readiness`), so nothing was attempted: no attempt is counted, no
    /// backoff is set, and it runs on the first run after the folder lands.
    ///
    /// A timer stood in for this, and outlived it: an upload that asked
    /// while its folder was still being made waited out its backoff (up to
    /// fifteen minutes) after the folder had arrived, while a file saved in
    /// the same folder a moment later went up at once (B-RETRYWAIT).
    Waits(String),
}

/// What one pass over the journal did.
#[derive(Debug, Clone, Default, PartialEq, Eq)]
pub struct ExecReport {
    pub done: usize,
    pub withdrawn: usize,
    /// Dropped because the world moved on. Counted apart from `withdrawn` so a
    /// quiet drop still shows up somewhere — a pass that silently abandoned
    /// half its work would otherwise look like a pass with less to do.
    pub overtaken: usize,
    pub retrying: usize,
    /// Ops left alone because their backoff has not elapsed.
    pub deferred: usize,
    /// When the first of those backoffs ends, in the clock's milliseconds.
    pub next_retry_at: Option<i64>,
    /// Ops not ready yet, waiting for another entity's work still to come
    /// (`OpOutcome::Waits`). Pending, like `deferred`, and counted apart from
    /// it and from `retrying`: a wait is not a failure.
    pub waiting: usize,
    /// The run stopped early because it was asked to (`ExecEnv::stand_down`).
    /// What it did not reach, and an op it stopped in the middle of, are still
    /// queued: work is left, whatever the counts say.
    pub stood_down: bool,
}

impl ExecReport {
    pub fn attempted(&self) -> usize {
        self.done + self.withdrawn + self.overtaken + self.retrying
    }
}

/// Everything the executor is allowed to touch.
///
/// The filesystem, the network and the clock all arrive here rather than being
/// reached for, which is what lets the simulator run this exact code against a
/// world that loses answers and fills up disks.
pub struct ExecEnv<'a> {
    pub store: &'a Store,
    pub vfs: &'a dyn Vfs,
    pub api: &'a dyn DriveApi,
    /// Milliseconds since the epoch. Injected so backoff is reproducible.
    pub now_ms: &'a dyn Fn() -> u64,
    /// Given a filename, the name a losing copy of it is kept under.
    ///
    /// The executor needs this because a move or a download can find something
    /// already sitting where it has to go — something nobody has uploaded and
    /// nothing is tracking. It is never overwritten; it is moved aside under a
    /// name that says what it is, and picked up as a new file next pass.
    /// Builds the name a rescued copy is kept under. Takes the suffix that
    /// disambiguates repeats, because the same file conflicting twice in one day
    /// must not produce the same name twice — see `free_conflict_path`.
    pub conflict_name: &'a dyn Fn(&str, u32) -> String,
    /// The key for encrypted folders, if this device was given one.
    ///
    /// `None` is an ordinary state, not a degraded one: an account with no
    /// encrypted folders never needs it, and a laptop linked without them syncs
    /// everything else exactly as it would have. What it must never be is
    /// silently absent — a device that had a vault and lost it would otherwise
    /// look identical to one that never had it, and the two need opposite
    /// advice.
    pub vault: Option<&'a crate::vault::Vault>,
    /// Should the pass stop now? Asked between two operations and between two
    /// chunks of a transfer, so a person who stops or pauses the client is not
    /// left waiting out a transfer of a large file before anything happens.
    ///
    /// Answered by whoever runs the engine: the daemon says yes the moment a
    /// stop or a pause is posted to it. The ops not reached stay queued,
    /// untouched. An op stopped in its transfer goes back on the queue as it
    /// was, under its own key, and runs again from its start, which the engine
    /// already does safely for an op a kill interrupted. A caller that never
    /// stops a pass passes `&|| false`.
    pub stand_down: &'a dyn Fn() -> bool,
}

// ---------------------------------------------------------------------------
// Journaling
// ---------------------------------------------------------------------------

/// Write a plan into the journal.
///
/// Every op is recorded before any of them runs, in the order they must run.
/// Two things follow from that. A crash between planning and acting loses
/// nothing — the work is on disk. And the idempotency key each op will carry
/// exists before the request that uses it, which is the whole point.
///
/// `key_for` supplies the keys; it is a parameter so a simulated run produces
/// the same ones from its seed.
pub fn journal(
    store: &Store,
    plan: &Plan,
    key_for: &mut dyn FnMut() -> String,
) -> Result<Vec<i64>, ExecError> {
    let mut ids = Vec::new();
    let ordered = plan.ordered();
    // Every move's key is minted before any park is written down, because a
    // park is NAMED after the move that finishes it. `move_remote` knows its
    // own park by `swap_name(its key)` and completes the dance from there; a
    // park named any other way reads, once it has been recorded, as somebody
    // else's move of the same file, and the finisher is dropped as overtaken
    // -- with the file left on the server under the engine's own name for
    // ever. Estate seed 8060024, with the two ops running back to back.
    let keys: Vec<String> = ordered.iter().map(|_| key_for()).collect();

    // Parking first. A cycle's victim has to be out of its slot before any of
    // the moves that want it can run, and the moves are journaled below in the
    // order the planner ranked them.
    //
    // Only beside its finisher. A park is made to clear the way for the move
    // that finishes it and is named after that move, so a cycle whose
    // victim's move is no longer in the plan has no park to write: the pass
    // drops the round's move to a name naming refused that same pass, and
    // naming's own park frees the slot instead. Written regardless, it went
    // up as a server rename to the engine's scratch name that nothing would
    // ever finish, and stayed there until another device's pass happened to
    // settle it (rig runs 2298, 2314: P1).
    for entity in &plan.broken_cycles {
        let Some(finisher) = ordered.iter().position(|o| o.entity == *entity) else {
            continue;
        };
        let side = match ordered[finisher].action {
            Action::ApplyRemoteMove { .. } => "park_local",
            _ => "park_remote",
        };
        let token = keys[finisher].clone();
        // Tagged with this device, so a peer never takes the park for one
        // nobody is coming back for (see `order::tagged_swap_name`).
        let scratch = crate::order::tagged_swap_name(&store.park_tag(&token)?, &token);
        let mut params = json!({ "name": scratch });
        // A server park is its finisher's first call, so it starts where the
        // finisher was decided against and says so as the finisher does: a
        // peer's rename landing before the park is then refused over, not
        // renamed over unseen. A disk park renames what is on the disk now.
        //
        // Except from a scratch name there: that is a step inside another
        // operation, not a placement anybody chose, so the park starts from
        // it. A plain move against an entry wearing one waits for the park to
        // end (`waiting_on_a_park`); a cycle's park cannot wait, being what
        // breaks the cycle. Asked about the scratch name, a peer that has
        // since given the entry a real name still refuses it.
        if side == "park_remote" {
            if let Some(from) = &ordered[finisher].from {
                let start = match store.get_entry(*entity)? {
                    Some(e) if e.remote.parent == from.parent && e.remote.name.starts_with(crate::order::SWAP_PREFIX) => e.remote,
                    _ => from.clone(),
                };
                params["from"] = place(&start);
            }
        }
        ids.push(store.queue_op(side, *entity, &params.to_string(), &key_for())?);
    }

    for (op, key) in ordered.iter().zip(keys) {
        let (kind, mut params) = encode(&op.action);
        // Where the thing is right now, recorded while it is still known. A
        // file the user moved on this computer is not at the agreed placement,
        // and by the time the op runs there is nothing left to work that out
        // from.
        if let Some(from) = &op.from {
            params["from"] = place(from);
        }
        ids.push(store.queue_op(kind, op.entity, &params.to_string(), &key)?);
    }
    Ok(ids)
}

/// The action an op carries out and its target, as a refusal is held against
/// it: its kind and parameters, less where the thing stood (`from`) and the
/// feed position a trash was decided at, which say nothing of what is asked.
pub(crate) fn action_key(kind: &str, params: &str) -> String {
    let mut p: Value = serde_json::from_str(params).unwrap_or(Value::Null);
    if let Some(o) = p.as_object_mut() {
        o.remove("from");
        o.remove("decided_at");
    }
    format!("{kind} {p}")
}

/// `action_key` of an action a round planned, before it is journaled.
pub(crate) fn planned_action_key(action: &Action) -> String {
    let (kind, params) = encode(action);
    action_key(kind, &params.to_string())
}

/// The entity as a refusal of it was asked about, on both sides: what this
/// disk last held and where, and what the server has and where. A rename or
/// a move here, an edit, or any change on the server is a new question.
pub(crate) fn refusal_inputs(e: &Entry) -> String {
    format!(
        "{:?}|{:?}|{:?}|{:?}|{}|{}",
        e.last_seen_sha, e.local_placement(), e.remote, e.remote_content, e.remote_deleted, e.head_change_id
    )
}


/// An edit sent back to the folder it was made in, refused there, while that
/// folder leaves this computer: the folder is no longer the account's, and
/// the server takes nothing into it from here. There is nothing of the
/// user's to hold -- they asked for no upload -- and nothing to hold it at:
/// the path is on its way to the trash. The bytes stay, as a new file at the
/// top of the sync folder, `name (unsynced local edit).ext`, which the next
/// scan sends up as the account's own; the record that asked is forgotten.
/// `None` for anything else, which is held.
fn keep_a_refused_rescue(env: &ExecEnv, op: &Op) -> Result<Option<String>, ExecError> {
    if op.kind != "upload_new" {
        return Ok(None);
    }
    let params: Value = serde_json::from_str(&op.params).unwrap_or(Value::Null);
    let Some(parent) = params.get("parent").and_then(Value::as_i64) else {
        return Ok(None);
    };
    if !env.store.get_entry(EntityId::folder(parent))?.is_some_and(|f| f.remote_deleted) {
        return Ok(None);
    }
    let (Some(entry), Some(root)) = (env.store.get_entry(op.entity)?, env.vfs.root()) else {
        return Ok(None);
    };
    let Placed::At(here) = local_path(env, &entry)? else {
        return Ok(None);
    };
    let name = entry.effective_local_name().to_string();
    let (stem, ext) = match name.rsplit_once('.') {
        Some((stem, ext)) if !stem.is_empty() => (stem.to_string(), format!(".{ext}")),
        _ => (name.clone(), String::new()),
    };
    for n in 1..=1000 {
        let kept = if n == 1 {
            format!("{stem} (unsynced local edit){ext}")
        } else {
            format!("{stem} (unsynced local edit {n}){ext}")
        };
        let to = root.join(&kept);
        if env.vfs.fingerprint(&to)?.is_some() || env.vfs.directory_identity(&to)?.is_some() {
            continue;
        }
        env.vfs.rename(&here, &to)?;
        env.store.forget_entry(op.entity)?;
        return Ok(Some(format!(
            "{name} could not go back to its folder, which is no longer in your Drive, so your \
             changes were kept as {kept} at the top of your Drive"
        )));
    }
    Ok(None)
}

fn encode(action: &Action) -> (&'static str, Value) {
    match action {
        Action::Download => ("download", json!({})),
        Action::UploadVersion => ("upload_version", json!({})),
        Action::UploadAsNew { placement } => ("upload_new", place(placement)),
        Action::CreateRemoteFolder { placement } => ("create_remote_folder", place(placement)),
        Action::CreateLocalFolder { placement } => ("create_local_folder", place(placement)),
        Action::ApplyLocalMove { to } => ("move_remote", place(to)),
        Action::ApplyRemoteMove { to, agree_at } => {
            let mut params = place(to);
            if let Some(at) = agree_at {
                params["agree_at"] = place(at);
            }
            ("move_local", params)
        }
        Action::TrashLocal => ("trash_local", json!({})),
        Action::TrashRemote => ("trash_remote", json!({})),
        Action::PreserveLocalAs { name, parent } => ("preserve_local_as", json!({ "name": name, "parent": parent })),
        Action::Forget => ("forget", json!({})),
        Action::Adopt => ("adopt", json!({})),
        Action::AdoptPlacement { to } => ("adopt_placement", place(to)),
        Action::RemoveFromScope => ("remove_from_scope", json!({})),
        Action::UnmaterializeAndPark { reason } => (
            "unmaterialize_and_park",
            json!({ "reason": crate::store::encode_reason(reason) }),
        ),
    }
}

fn place(p: &Placement) -> Value {
    json!({ "parent": p.parent, "name": p.name })
}

fn read_place(params: &Value) -> Result<Placement, ExecError> {
    let name = params
        .get("name")
        .and_then(Value::as_str)
        .ok_or_else(|| ExecError::UnknownOp("operation has no name".into()))?;
    Ok(Placement {
        parent: params.get("parent").and_then(Value::as_i64),
        name: name.to_string(),
    })
}

// ---------------------------------------------------------------------------
// Running
// ---------------------------------------------------------------------------

/// Run every queued op whose backoff has elapsed, in journal order.
pub fn run_queued(env: &ExecEnv) -> Result<ExecReport, ExecError> {
    run_queued_with(env, &mut |_, _| {})
}

/// `run_queued`, telling `seen` how each op it ran ended (a pass's trace).
///
/// Stops early, with `stood_down` set, when it is asked to
/// (`ExecEnv::stand_down`): before the next op, or in the middle of one's
/// transfer. Nothing it did not finish is recorded as having ended.
pub fn run_queued_with(env: &ExecEnv, seen: &mut dyn FnMut(&Op, &OpOutcome)) -> Result<ExecReport, ExecError> {
    let now = (env.now_ms)() as i64;
    let mut report = ExecReport::default();

    for queued in env.store.queued_ops()? {
        // Asked to stand down: what is not started yet stays queued, untouched,
        // for the next pass.
        if (env.stand_down)() {
            report.stood_down = true;
            break;
        }
        // Read again, not run from the copy: an op earlier in this run can
        // have rewritten this one's parameters (`redirect_queued_parent`),
        // or dropped it.
        let Some(op) = env.store.get_op(queued.op_id)? else {
            continue;
        };
        if op.state != OpState::Queued {
            continue;
        }
        if let Some(due) = op.next_retry_time.filter(|t| *t > now) {
            report.deferred += 1;
            report.next_retry_at = Some(report.next_retry_at.map_or(due, |first| first.min(due)));
            continue;
        }
        let outcome = match run_one(env, &op) {
            // Stopped in its transfer and put back on the queue (`run_one`):
            // it has not ended, so nothing is told it did.
            Err(ExecError::StoodDown) => {
                report.stood_down = true;
                break;
            }
            other => other?,
        };
        seen(&op, &outcome);
        match outcome {
            OpOutcome::Done => report.done += 1,
            OpOutcome::Withdrawn(_) => report.withdrawn += 1,
            OpOutcome::Overtaken(_) => report.overtaken += 1,
            OpOutcome::Retry(_) => report.retrying += 1,
            OpOutcome::Waits(_) => report.waiting += 1,
        }
    }
    Ok(report)
}

fn the_credential_was_refused(e: &ExecError) -> bool {
    matches!(e, ExecError::Proto(ProtoError::Api { status: 401, .. }))
}

/// Run one op, marking the crash window around it and recording how it ended.
pub fn run_one(env: &ExecEnv, op: &Op) -> Result<OpOutcome, ExecError> {
    // The server answered this op with a refusal that stands, or the disk
    // with a move between two volumes: the same request is refused again
    // until something it asked about moves (`held_here`). Never a transport
    // failure, a timeout, a 5xx, or a refusal a retry can cure (a checksum
    // mismatch at completion): those go as they always went.
    let mut refused = false;
    // This computer's disk refused the work, for want of room or of
    // permission: kept with the failure, and said by the pass.
    let mut disk_refused = None;
    let outcome = match readiness(env, op)? {
        // Decided before anything is in flight: an op that never left needs
        // no recovery and has nothing to ask the server about.
        Some(not_now) => not_now,
        None => {
            // In flight from here. If the process dies now, recovery finds this
            // row and asks the server what actually happened rather than
            // assuming either way.
            env.store.set_op_state(op.op_id, OpState::InFlight)?;
            match perform(env, op) {
                Ok(o) => o,
                // Asked to stand down between two chunks of its transfer.
                // Straight back on the queue under its own key, as it was:
                // attempts, retry time and last error untouched, and it runs
                // again from its start. Not counted as a kill's attempt is: a
                // stand-down fires only before a transfer's completion call,
                // so the server holds nothing of it but an abandoned upload
                // session. Counted, ten pauses of one large upload read as an
                // op that keeps failing, with no reason, and put its next real
                // failure at the longest backoff.
                Err(ExecError::StoodDown) => {
                    env.store.set_op_state(op.op_id, OpState::Queued)?;
                    return Err(ExecError::StoodDown);
                }
                // Refused for the credential, not for this op, and every op
                // after it would be too. Each refusal costs this device's
                // address a failed sign-in on a server that counts them, so the
                // run ends here. Back on the queue as it was, as for a stand-down:
                // nothing about this entity failed, and it runs when the
                // credential is good again.
                Err(e) if the_credential_was_refused(&e) => {
                    env.store.set_op_state(op.op_id, OpState::Queued)?;
                    return Err(e);
                }
                Err(e) => {
                    note_the_parent_is_in_the_trash(env, &e)?;
                    note_a_refused_name(env, op, &e)?;
                    let outcome = match classify(&e) {
                        // A server that gives every refusal a reason sent one
                        // without: its fault, and said so, so the issue tells
                        // it from an ordinary withdrawal.
                        OpOutcome::Withdrawn(why)
                            if refusals_reasoned(env)
                                && matches!(&e, ExecError::Proto(p) if p.refused_without_saying_why()) =>
                        {
                            OpOutcome::Withdrawn(format!("refused without a reason: {why}"))
                        }
                        other => other,
                    };
                    refused = matches!(outcome, OpOutcome::Withdrawn(_)) && held_here(&e);
                    if matches!(outcome, OpOutcome::Retry(_)) {
                        disk_refused = refused_by_this_disk(&e);
                    }
                    outcome
                }
            }
        }
    };

    // A file this op placed, moved or sent: the id it stands under now, on a
    // volume whose ids may break a tie, so a swap before the next scan is
    // still told apart (a download's bytes are otherwise an id short until
    // then). Bookkeeping only: a failure here fails nothing.
    if matches!(outcome, OpOutcome::Done) && op.entity.entity_type == EntityType::File {
        let _ = the_tie_break_of_its_file(env, op.entity);
    }

    match &outcome {
        OpOutcome::Done => {
            env.store.set_op_state(op.op_id, OpState::Done)?;
            // Carried out at last: any refusal held for it, and what was
            // said about it, however long ago the hold lifted.
            env.store.clear_refusal(op.entity)?;
            env.store.dismiss_issues_about(op.entity, "withdrawn")?;
        }
        OpOutcome::Withdrawn(why) if refused => {
            let now = (env.now_ms)() as i64;
            let detail = match keep_a_refused_rescue(env, op)? {
                Some(kept) => kept,
                None => {
                    // Held, not asked again, until something it was asked
                    // about moves (`pass::lift_or_keep_refusals`): asked again
                    // unchanged, the server answers the same. An upload over
                    // quota went up whole every pass, for ever (B-SH3).
                    if let Some(entry) = env.store.get_entry(op.entity)? {
                        env.store.hold_refusal(op.entity, &action_key(&op.kind, &op.params), &refusal_inputs(&entry), -1, now)?;
                    }
                    format!("{} was not carried out: {why}", op.kind)
                }
            };
            // One issue per entity, in the words of its latest refusal.
            env.store.dismiss_issues_about(op.entity, "withdrawn")?;
            env.store.raise_issue(Some(op.entity), "withdrawn", &detail, now)?;
            env.store.drop_op(op.op_id)?;
        }
        OpOutcome::Withdrawn(why) => {
            env.store.raise_issue(
                Some(op.entity),
                "withdrawn",
                &format!("{} was not carried out: {why}", op.kind),
                (env.now_ms)() as i64,
            )?;
            env.store.drop_op(op.op_id)?;
        }
        OpOutcome::Overtaken(why) => {
            // No issue: there is nothing here for a person to decide. The next
            // scan plans from what is on the disk and the server now.
            //
            // Except for a stranded park's finish. Nothing plans that one
            // afresh: it is queued again next pass, as it was, and overtaken
            // every time it would leave the folder under the engine's scratch
            // name for good with nothing said.
            if crate::pass::is_a_stranded_finish(op) {
                let name = env.store.get_entry(op.entity)?.map(|e| e.remote.name).unwrap_or_default();
                env.store.raise_issue(
                    Some(op.entity),
                    crate::pass::PARK_UNFINISHED,
                    &format!(
                        "{name} is set aside under a temporary name on this computer and \
                         could not be put back yet: {why}"
                    ),
                    (env.now_ms)() as i64,
                )?;
            }
            env.store.drop_op(op.op_id)?;
        }
        OpOutcome::Retry(why) => {
            let delay = retry_delay_ms(op.attempts + 1) as i64;
            env.store
                .record_op_failure(op.op_id, why, (env.now_ms)() as i64 + delay, disk_refused.as_ref())?;
        }
        OpOutcome::Waits(why) => {
            // Written once: asked again every run, the row is already what a
            // second wait would make it.
            env.store.record_op_wait(op.op_id, why)?;
        }
    }
    Ok(outcome)
}

/// The issue for a file this computer's disk will not let Sync in, one per
/// file (`pass::say_what_keeps_failing`).
pub(crate) const DISK_REFUSED: &str = "disk_refused";

/// The one issue for a full disk: the first file it holds back, and how many
/// more (`pass::say_what_keeps_failing`).
pub(crate) const DISK_FULL: &str = "disk_full";

/// The disk here refusing an op's work, which only the person can put right:
/// room to free, or a permission to give. Tried again on its backoff all the
/// same, and said from its first refusal, not once the backoff reaches its
/// cap: a quarter of an hour of doubling retries told them nothing (B8).
fn refused_by_this_disk(e: &ExecError) -> Option<crate::store::DiskRefusal> {
    use crate::store::DiskRefusal;
    match e {
        ExecError::Vfs(jd_vfs::VfsError::OutOfSpace(p)) => Some(DiskRefusal::NoRoom(p.display().to_string())),
        ExecError::Vfs(jd_vfs::VfsError::PermissionDenied(p)) => {
            Some(DiskRefusal::NoPermission(p.display().to_string()))
        }
        _ => None,
    }
}

/// A folder with no server id at a call that would send it. `readiness`
/// answers every kind that sends a folder before it is in flight; this is the
/// floor under that, so a kind it does not name stands down (and the next
/// round decides afresh) rather than sending a local placeholder as a real id.
fn sends_a_provisional_folder(parent: Option<i64>) -> Option<OpOutcome> {
    parent.filter(|p| *p < 0).map(|_| {
        OpOutcome::Overtaken("its folder has no server id yet, and nothing answered for it before it was sent".into())
    })
}

/// Can this op be carried out now? `None` when it can. An op that places
/// something in a folder with no server id yet cannot: a provisional id names
/// nothing the server can look up. It waits while that folder is still to be
/// created -- its create queued, or the folder pending and planned again by
/// the next round -- and stands down when it is not: parked as a name this
/// device cannot send, out of scope, folded into another folder or forgotten,
/// where a wait would be a wait for ever. The next round decides afresh from
/// where things stand.
///
/// The folder is the one the op itself will use: an upload's planned folder
/// where the plan named a real one, else the record's own folder as it stands
/// now (a provisional plan is re-read from the record, which learns the real
/// id when the folder gets one); a folder create's record's own folder; a
/// move's destination, which lives in the op.
fn readiness(env: &ExecEnv, op: &Op) -> Result<Option<OpOutcome>, ExecError> {
    let params: Value = serde_json::from_str(&op.params).unwrap_or_else(|_| json!({}));
    let planned = params.get("parent").and_then(Value::as_i64);
    let current = || -> Result<Option<i64>, ExecError> {
        Ok(env.store.get_entry(op.entity)?.and_then(|e| e.remote.parent))
    };
    let parent = match op.kind.as_str() {
        "upload_new" => match planned {
            Some(p) if p < 0 => current()?,
            other => other,
        },
        // A park moves the record within the folder it stands in now.
        "upload_version" | "create_remote_folder" | "park_remote" => current()?,
        "move_remote" => planned,
        // No other kind sends a folder to the server. A kind that comes to is
        // named here, and the send sites stand down on a provisional folder
        // regardless (`sends_a_provisional_folder`).
        _ => None,
    };
    let Some(folder) = parent.filter(|p| *p < 0).map(EntityId::folder) else {
        return Ok(None);
    };
    // Coming: its create is queued, or the folder still waits to be sent and
    // the next round plans the create. A withdrawn create leaves the folder
    // pending and planned again, so a child waits for work that is coming, and
    // what a person sees is the folder's own issue. That PendingUpload counts
    // as coming holds only while the round plans every pending provisional
    // folder; a rule that skipped one would leave this child waiting with
    // nothing counting, and a device that never reads quiet is the alarm.
    // Not coming: parked as unsyncable or out of scope, or its record gone --
    // folded into a real folder or forgotten.
    let coming = match env.store.get_entry(folder)? {
        Some(f) => f.status == LocalStatus::PendingUpload || env.store.has_queued_op(folder, "create_remote_folder")?,
        None => false,
    };
    if coming {
        return Ok(Some(OpOutcome::Waits("the folder it belongs in is not on the server yet".into())));
    }
    Ok(Some(OpOutcome::Overtaken(
        "the folder it was going into is no longer waiting to be created; deciding again from where things stand".into(),
    )))
}

/// Which failures are worth another go.
///
/// The distinction that matters is between "this did not work" and "this cannot
/// work". A transport error, a 5xx, a rate limit and a full disk are all the
/// first: the world may differ in a minute. A validation refusal or a missing
/// entity is the second, and retrying it forever is how a client ends up busy
/// and useless.
fn classify(e: &ExecError) -> OpOutcome {
    // A refused name is not a broken operation, and it is not something to give
    // up on and tell somebody about. It is a plan that has gone out of date: a
    // name was chosen against what this device knew a moment ago, and the server
    // has just said that picture is wrong. Nothing about *this* operation can
    // improve, because the name it carries is fixed — so it is dropped, and the
    // next pass chooses again knowing what it knows then.
    //
    // Waiting was tried, on the reasoning that the sibling holding the name
    // would arrive on a later index walk and landing it would move our copy
    // aside. That holds only when the name we want is one our own copy is
    // sitting on. It is false for every other case, and the two that matter are
    // ordinary: the occupant is a live entry already in this store, so nothing
    // is on its way; or the name is a conflict copy's, chosen from the siblings
    // we had heard of, and the other device minted the same one at the same
    // moment. Nothing will ever free that name. The operation waited anyway —
    // four hundred attempts, in every unsettled seed of a fifteen-hundred-seed
    // sweep, with no error a person could see and no queue that appeared to be
    // growing.
    //
    // Choosing the next free name is emphatically the planner's job and not
    // this one's: the convention for what a copy is called lives with naming,
    // and the executor has no business inventing one.
    if let ExecError::Proto(p) = e {
        // A key already spent on something else. Nothing about this operation
        // can be made to fit the request the key was spent on, so it is dropped
        // and the next pass plans afresh with a key of its own. Retrying earns
        // the same refusal every time, and the loop is silent: no growing
        // queue, no issue, nothing anybody could look at.
        if p.key_reused() {
            return OpOutcome::Overtaken(
                "the key on this was already used for something else; planning it again".into(),
            );
        }
        if p.name_taken() {
            return OpOutcome::Overtaken(
                "something else is using that name; choosing again from what is there now".into(),
            );
        }
        // The bytes did not all arrive; sent again, they do.
        if p.upload_incomplete() {
            return OpOutcome::Retry("the upload did not arrive whole; sending it again".into());
        }
        // The destination went to the server's trash while we were working
        // towards it, so this op was overtaken by somebody else's delete rather
        // than failing. Saying so is what stops it being retried against a
        // folder that is never coming back: the same index walk that carries
        // the delete will trash our copy of the folder, and anything of ours
        // inside it that the server never took is rescued on the way out.
        if p.parent_trashed() {
            return OpOutcome::Overtaken("the folder it was going into is in the trash".into());
        }
        // What the rest of the reasons say (`docs/drive.md`, Refusal reasons).
        // Gone, or a plan that cannot be carried out as it stands: planned
        // again from what is there. The server's state, not the request:
        // tried again. Anything else keeps its status's reading, and a
        // standing one is held.
        if let ProtoError::Api { message, .. } = p {
            match p.reason() {
                Some("not_found" | "parent_not_found" | "move_into_self") => {
                    return OpOutcome::Overtaken(message.clone());
                }
                Some("no_room" | "storage_failed" | "drive_disabled" | "signed_out" | "action_failed") => {
                    return OpOutcome::Retry(message.clone());
                }
                // Private content changes only inside its owner's unlock
                // window, and the window is a browser session's: this
                // computer never holds one, so asking again changes nothing.
                // Held like a standing refusal (`stands_here`), and said.
                Some("vault_needed") => {
                    return OpOutcome::Withdrawn(format!(
                        "{message} Private files change only in a browser, never through this computer."
                    ));
                }
                _ => {}
            }
        }
    }
    match e {
        ExecError::Proto(ProtoError::Transport(m)) => OpOutcome::Retry(m.clone()),
        ExecError::Proto(ProtoError::Io(m)) => OpOutcome::Retry(m.to_string()),
        ExecError::Proto(ProtoError::Api {
            status, message, ..
        }) => match status {
            // Gone. Nothing to retry against; the next round re-derives, and
            // there is nothing here to tell anybody about.
            404 => OpOutcome::Overtaken(message.clone()),
            // Out of step with the server, which is a thing that resolves.
            409 | 423 | 429 => OpOutcome::Retry(message.clone()),
            // The credential, not this op: the account's to put right, and
            // nothing about this entity. Held as a refusal of it, every
            // entity it touched would wait an hour after the sign-in came
            // back.
            401 => OpOutcome::Retry(message.clone()),
            s if *s >= 500 => OpOutcome::Retry(message.clone()),
            _ => OpOutcome::Withdrawn(message.clone()),
        },
        ExecError::Proto(other) => OpOutcome::Retry(other.to_string()),
        ExecError::Vfs(jd_vfs::VfsError::NotFound(p)) => {
            OpOutcome::Overtaken(format!("{} is no longer there", p.display()))
        }
        // A move or a folder create into a folder that is not at its name
        // here: the user moved or removed it since the pass looked, and no
        // engine write makes it again (`Vfs::create_dir`). The next pass
        // plans from where it now stands.
        ExecError::Vfs(jd_vfs::VfsError::NoFolder(p)) => OpOutcome::Overtaken(format!(
            "the folder {} it is going into is not on this disk; planning again",
            p.display()
        )),
        // The disk refused the name. No retry changes that; the refusal is
        // written down (`note_a_refused_name`) and naming parks the entry on
        // the next pass, as it parks any name this disk cannot hold.
        ExecError::Vfs(jd_vfs::VfsError::NameRefused(p)) => OpOutcome::Overtaken(format!(
            "this disk cannot hold the name {}; naming will park it",
            p.display()
        )),
        // A path that leads out of the sync folder (S46): asked again, refused
        // again, and nothing on it is touched. Held and said.
        ExecError::Vfs(jd_vfs::VfsError::OutsideSyncFolder(p)) => OpOutcome::Withdrawn(format!(
            "{} is not inside the sync folder, so nothing is read or written there",
            p.display()
        )),
        // A second disk mounted inside the sync folder, and a move onto it or
        // off it: a rename never crosses, so a retry asks the same question
        // of the same two disks for ever. Withdrawn and held (`held_here`)
        // until something it was asked about moves, and said, naming the
        // disk. A copy would be a new file standing for this one.
        ExecError::Vfs(jd_vfs::VfsError::OtherVolume { from, to, mount }) => OpOutcome::Withdrawn(format!(
            "{} stays where it is, not at {}: {} is a separate disk inside the sync folder, and sync \
             cannot move anything onto it or off it. Move it there yourself, or take that disk out of \
             the sync folder",
            from.display(),
            to.display(),
            mount.display()
        )),
        // The folder a second disk is mounted at, on a system that will not
        // rename it while the disk is mounted: asked again, refused again.
        // Held and said the same way.
        ExecError::Vfs(jd_vfs::VfsError::MountPoint { from, to }) => OpOutcome::Withdrawn(format!(
            "{} stays where it is, not at {}: a separate disk is mounted at {}, and this computer \
             cannot rename or move a folder while a disk is mounted at it. Unmount the disk, move the \
             folder, and mount the disk again there, or take that disk out of the sync folder",
            from.display(),
            to.display(),
            from.display()
        )),
        // A folder going to the trash with a second disk mounted at it or
        // inside it: no system takes a mount point to the trash, and a folder
        // above one would take the disk there, still mounted, with everything
        // on it. Held and said the same way; once the disk is unmounted, the
        // hold lifts (`pass::lift_or_keep_refusals`) and the trash goes ahead.
        ExecError::Vfs(jd_vfs::VfsError::DiskInside { folder, mount }) => OpOutcome::Withdrawn(format!(
            "{} stays here: a separate disk is mounted at {}, and sync never puts a disk in the trash. \
             Unmount that disk and sync puts {} in the trash within the hour, or delete it yourself",
            folder.display(),
            mount.display(),
            folder.display()
        )),
        ExecError::Vfs(other) => OpOutcome::Retry(other.to_string()),
        ExecError::Contract(m) | ExecError::UnknownOp(m) => OpOutcome::Withdrawn(m.clone()),
        // A failing state store is not something the next attempt escapes.
        ExecError::Store(m) => OpOutcome::Retry(m.to_string()),
        ExecError::Io(m) => OpOutcome::Retry(m.to_string()),
        // Never an outcome: `run_one` puts a stood-down op back on the queue
        // before anything classifies it. Read as the retry it amounts to,
        // should a path ever reach here with one.
        ExecError::StoodDown => OpOutcome::Retry("asked to stand down mid-transfer".into()),
    }
}

/// A refusal the same request would meet again from here: one the server
/// says stands, or one only an unlock window lifts (`vault_needed`), which
/// this computer never holds. Held, not asked again, until something it was
/// asked about moves (`pass::lift_or_keep_refusals`).
fn stands_here(p: &ProtoError) -> bool {
    p.standing() || p.reason() == Some("vault_needed")
}

/// A withdrawal asked again unchanged is answered the same, so it is held
/// (`pass::lift_or_keep_refusals`): a refusal that stands here, a move
/// between two disks, which no rename carries out, a move of the folder a
/// disk is mounted at, which this system will not make, or a trash of a
/// folder with a disk mounted at it or inside it.
fn held_here(e: &ExecError) -> bool {
    match e {
        ExecError::Proto(p) => stands_here(p),
        ExecError::Vfs(
            jd_vfs::VfsError::OtherVolume { .. }
            | jd_vfs::VfsError::MountPoint { .. }
            | jd_vfs::VfsError::DiskInside { .. },
        ) => true,
        _ => false,
    }
}

/// Has this server said every refusal it sends names its reason
/// (`refusals: reasoned` on its feed)? Then a refusal with none is a fault of
/// the server's, withdrawn like any other, never a name clash to guess at
/// (`docs/drive.md`, Refusal reasons).
fn refusals_reasoned(env: &ExecEnv) -> bool {
    env.store.get_meta(crate::pass::REFUSALS_REASONED).ok().flatten().as_deref() == Some("1")
}

/// A refusal with no reason, from a server that may refuse so.
fn refused_without_saying_why(env: &ExecEnv, p: &ProtoError) -> bool {
    p.refused_without_saying_why() && !refusals_reasoned(env)
}

/// A refusal that may be about the name: a taken name, or one with no reason
/// from a server that may refuse so (`ProtoError::may_be_about_the_name`).
fn may_be_about_the_name(env: &ExecEnv, p: &ProtoError) -> bool {
    p.name_taken() || refused_without_saying_why(env, p)
}

/// Write down what a `parent_trashed` refusal just told us.
///
/// Calling the operation overtaken is right — somebody else's delete got there
/// first — but it is only half an answer. The other half is that the server has
/// just said, plainly, that a folder this device still believes in is in its
/// trash. Throwing that away leaves the belief standing, so the next pass plans
/// the same work into the same trashed folder and hears the same refusal, and
/// the one after that.
///
/// It resolves eventually *if* the delete turns up on the change feed, which is
/// what the classification quietly assumes. When it has not turned up yet the
/// loop is unbounded, and it costs a device that never reports itself settled:
/// on the rig, a folder created here and deleted from the other machine held a
/// file at three hundred and forty-seven attempts.
///
/// Recording it starts the ordinary handling of a remote delete — the local
/// folder goes to the trash, and anything inside it the server never took is
/// rescued on the way out — instead of waiting for the feed to say the same
/// thing later.
/// What the server holds for this entity now, when the op has been tried before.
///
/// An idempotent retry replays the response the FIRST attempt produced. That is
/// the correct guarantee — the action happened once — but the payload is a
/// snapshot of a moment that has passed, and nothing in it says so. A mutation
/// whose answer was lost comes back describing an entity another device has
/// since renamed, moved or deleted.
///
/// Writing that snapshot down as a fresh agreement is what makes it permanent:
/// the device then believes it AGREES with the server, so nothing it plans will
/// ever disagree, and the difference survives every pass. A long hostile sweep
/// found it as an empty folder living on one device for good, and as a file one
/// device called `slot-3.dat` while the server and both its peers called it
/// `slot-1.dat` — every device quiet, every other invariant satisfied.
///
/// Only retries pay for the extra call. A first attempt's answer describes what
/// the server did a moment ago and is as fresh as anything can be.
fn server_view_after_retry(
    env: &ExecEnv,
    op: &Op,
    id: EntityId,
) -> Result<Option<RemoteState>, ExecError> {
    if op.attempts == 0 {
        return Ok(None);
    }
    stat_one(env, id)
}

/// Write down a name the disk just refused for this op's entry, as the name
/// the server gives it, where naming reads it as the verdict
/// (`naming::NAME_REFUSED`). Without it the op is planned again every pass:
/// the personality judged the name holdable and nothing else ever disagrees.
fn note_a_refused_name(env: &ExecEnv, op: &Op, e: &ExecError) -> Result<(), ExecError> {
    if !matches!(e, ExecError::Vfs(jd_vfs::VfsError::NameRefused(_))) {
        return Ok(());
    }
    let params: Value = serde_json::from_str(&op.params).unwrap_or_else(|_| json!({}));
    let name = match op.kind.as_str() {
        "download" => env.store.get_entry(op.entity)?.map(|e| e.remote.name),
        _ => params.get("name").and_then(Value::as_str).map(str::to_string),
    };
    let Some(name) = name else { return Ok(()) };
    for issue in env.store.open_issues()? {
        if issue.kind == crate::naming::NAME_REFUSED && issue.entity == Some(op.entity) {
            env.store.dismiss_issue(issue.issue_id)?;
        }
    }
    env.store.raise_issue(Some(op.entity), crate::naming::NAME_REFUSED, &name, (env.now_ms)() as i64)?;
    Ok(())
}

fn note_the_parent_is_in_the_trash(env: &ExecEnv, e: &ExecError) -> Result<(), ExecError> {
    let ExecError::Proto(p) = e else {
        return Ok(());
    };
    if !p.parent_trashed() {
        return Ok(());
    }
    // Only the folder the SERVER names. The op's own plan is not evidence: an
    // operation may send a destination it re-resolved at the moment it ran —
    // `create_remote_folder` does exactly that, since a parent that was
    // provisional when the work was planned may be real by the time it runs —
    // so the plan and the request can name different folders. Reading the plan
    // condemned a live folder that merely shared its name with the trashed one
    // the server had refused about. The ordinary deletion path then trashed the
    // local copy and forgot the record, and the change feed had long since
    // moved past that folder's creation, so nothing ever re-learned it: one
    // seed in seventeen thousand, ending with a folder and a file missing from
    // a device while the server still held both.
    //
    // Without a named folder there is nothing to record, and guessing is what
    // this is here to stop. Nothing is lost by staying quiet: a trashed folder
    // arrives as deleted through the change feed like any other.
    let Some(parent) = p.parent_trashed_folder_id() else {
        return Ok(());
    };
    if let Some(mut folder) = env.store.get_entry(EntityId::folder(parent))? {
        if !folder.remote_deleted {
            folder.remote_deleted = true;
            env.store.put_entry(&folder)?;
        }
    }
    Ok(())
}

/// Whether a park for this same entry is still queued and refuses the name
/// this op would place it under.
fn a_park_is_open(env: &ExecEnv, op: &Op, params: &Value) -> Result<bool, ExecError> {
    // Asked of every placing op, so by index, never by reading the queue:
    // on a first sync that is one op per file.
    let parks: Vec<jd_vfs::UnsyncableReason> = env
        .store
        .queued_params_of("unmaterialize_and_park", op.entity, op.op_id)?
        .into_iter()
        .filter_map(|raw| {
            let p: Value = serde_json::from_str(&raw).ok()?;
            crate::store::decode_reason(p.get("reason")?.as_str()?)
        })
        .collect();
    // A held destination refuses its name the same way, with no park queued.
    let held: Vec<String> = env.store.open_issue_details(crate::naming::RENAME_HELD, op.entity)?;
    if parks.is_empty() && held.is_empty() {
        return Ok(false);
    }
    let name = match op.kind.as_str() {
        "download" => env.store.get_entry(op.entity)?.map(|e| e.remote.name),
        _ => params.get("name").and_then(Value::as_str).map(str::to_string),
    };
    let Some(name) = name else { return Ok(false) };
    let personality = env.vfs.personality();
    Ok(held.iter().any(|h| *h == name) || parks.iter().any(|r| crate::pass::a_park_refuses(r, &name, &personality)))
}

fn perform(env: &ExecEnv, op: &Op) -> Result<OpOutcome, ExecError> {
    let params: Value = serde_json::from_str(&op.params).unwrap_or_else(|_| json!({}));
    // An open park for this entry is naming's verdict standing: this disk
    // cannot hold its name. Nothing places it here meanwhile -- a move that
    // ran beside a park still waiting landed on the very name refused, and
    // made room by moving aside whatever held it (B5, B6). The pass keeps
    // these out of the plan; this is the guard for any already queued.
    if matches!(
        op.kind.as_str(),
        "download" | "create_local_folder" | "move_local" | "preserve_local_as" | "adopt_placement"
    ) && a_park_is_open(env, op, &params)?
    {
        return Ok(OpOutcome::Overtaken("a park for this entry is open and refuses that name".into()));
    }
    match op.kind.as_str() {
        "download" => download(env, op),
        "upload_version" => upload(env, op, None),
        "upload_new" => upload(env, op, Some(read_place(&params)?)),
        "create_remote_folder" => create_remote_folder(env, op, read_place(&params)?),
        "create_local_folder" => create_local_folder(env, op, read_place(&params)?),
        "move_remote" => {
            let from = params.get("from").and_then(|v| read_place(v).ok());
            move_remote(env, op, read_place(&params)?, from)
        }
        "move_local" => {
            let from = params.get("from").and_then(|v| read_place(v).ok());
            move_local(env, op, read_place(&params)?, from)
        }
        "park_remote" => {
            let entry = match env.store.get_entry(op.entity)? {
                Some(e) => e,
                None => return Ok(OpOutcome::Overtaken("the entry is gone".into())),
            };
            let to = Placement {
                parent: entry.remote.parent,
                name: read_place(&params)?.name,
            };
            // Where its finisher was decided against (`journal`), asked of the
            // server with the rename. A park journaled before it was recorded
            // says nothing.
            let from = params.get("from").and_then(|v| read_place(v).ok());
            move_remote(env, op, to, from)
        }
        "park_local" => {
            let entry = match env.store.get_entry(op.entity)? {
                Some(e) => e,
                None => return Ok(OpOutcome::Overtaken("the entry is gone".into())),
            };
            // In place: a local park is a rename inside the folder the
            // directory is in NOW, not the one the server has it in -- that
            // one may not exist here yet, which can be the very reason for
            // the park.
            let to = Placement {
                parent: entry.local_placement().parent,
                name: read_place(&params)?.name,
            };
            move_local(env, op, to, None)
        }
        "trash_local" => trash_local(env, op),
        "trash_remote" => trash_remote(env, op),
        "preserve_local_as" => preserve_local_as(env, op, &params),
        "forget" => {
            // Everything under a folder names it as their parent, and
            // `all_entries` builds its list by walking DOWN from the root -- so
            // dropping the folder alone leaves its children with no way back.
            // No pass visits them, nothing plans against them, nothing clears
            // them, and no issue is raised: they are simply never seen again.
            // Soak run 209 left six live files that way, under a folder this
            // very operation had forgotten. `delete_subtree` was written for
            // exactly this and its doc comment describes the same failure.
            //
            // Folders only. `children_of` matches on parent id alone, with
            // nothing to say the parent is a folder, and a file's server id can
            // coincide with a folder's -- so handing it a file id would sweep
            // away an unrelated folder's contents.
            //
            // Deliberately NOT the confirmed forget that `trash_local` and
            // `trash_remote` use, though the same stale-belief argument applies
            // on paper. This op is reached when the folder is gone from the
            // server, and asking about the children then invites the opposite
            // failure: a child the server still answers for, kept, under a
            // parent this op is about to delete -- stranded, which is the state
            // `delete_subtree` exists to prevent and which cost soak run 209 six
            // live files. `forgetting_a_folder_takes_what_was_under_it` holds
            // that line and fails the moment this asks.
            //
            // It is also unreachable rather than merely unreproduced. This op
            // is planned only once the folder's trash row has been absorbed,
            // and a spared child's move committed before that trash, so its row
            // is lower and was absorbed in the same batch first: the pointer is
            // already repaired before anything here decides what to forget. See
            // `forget_folder_the_server_confirms` for the full statement.
            if op.entity.entity_type == EntityType::Folder {
                env.store.delete_subtree(op.entity)?;
            } else {
                env.store.delete_entry(op.entity)?;
            }
            Ok(OpOutcome::Done)
        }
        "adopt" => adopt(env, op),
        "adopt_placement" => adopt_placement(env, op, read_place(&params)?),
        "unmaterialize_and_park" => {
            let raw = params
                .get("reason")
                .and_then(Value::as_str)
                .ok_or_else(|| ExecError::UnknownOp("park has no reason".into()))?;
            let reason = crate::store::decode_reason(raw)
                .ok_or_else(|| ExecError::UnknownOp("park has an unreadable reason".into()))?;
            unmaterialize_and_park(env, op, reason)
        }
        "remove_from_scope" => {
            if let Some(mut entry) = env.store.get_entry(op.entity)? {
                entry.status = LocalStatus::OutOfScope;
                env.store.put_entry(&entry)?;
            }
            Ok(OpOutcome::Done)
        }
        other => Err(ExecError::UnknownOp(other.to_string())),
    }
}

// ---------------------------------------------------------------------------
// Paths
// ---------------------------------------------------------------------------

/// Why something has no path on this computer.
///
/// These are two unrelated conditions and they want opposite treatment, so they
/// are kept apart all the way to the caller. They used to arrive as one bare
/// `None` and every caller reported the first of them: the soak rig met it as a
/// `move_local` retrying ten times against a sync folder that was plainly on
/// disk the whole time, holding a device open for the rest of the campaign. A
/// user would have been told their sync folder had gone missing.
enum Unplaced {
    /// The sync folder itself is not there — an unplugged drive, a folder moved
    /// while the daemon ran. Waiting is right, because it may well come back,
    /// and treating an absent volume as a mass delete would be the single worst
    /// bug this program could have.
    SyncFolderGone,
    /// A folder between here and the root is not in the store, so there is no
    /// chain left to build a path out of. Trying again cannot put it back; the
    /// next round plans afresh against the tree as it actually is.
    AncestorMissing,
    /// A name on the way is not one name: `.`, `..`, empty, or holding a
    /// separator. Naming escapes every such name before it is placed, so
    /// meeting one here is a fault, and the path it would build leads out of
    /// the folder it belongs in -- a `..` out of the sync folder itself.
    NotOneName,
}

impl Unplaced {
    /// What an operation should do about it.
    fn outcome(self) -> OpOutcome {
        match self {
            Unplaced::SyncFolderGone => OpOutcome::Retry("the sync folder is not available".into()),
            // Deliberately quiet. Nothing here is the user's problem, and an
            // item asking them to look at a folder the engine has simply
            // stopped tracking would be noise they cannot act on.
            Unplaced::AncestorMissing => {
                OpOutcome::Overtaken("the folder it was in is no longer tracked".into())
            }
            Unplaced::NotOneName => {
                OpOutcome::Withdrawn("a name on its path is not one this computer can place".into())
            }
        }
    }
}

/// Where an entry lives on this computer, or why it cannot be said.
enum Placed {
    At(PathBuf),
    Not(Unplaced),
}

impl Placed {
    /// The path, for callers weighing one candidate against another.
    fn path(&self) -> Option<&PathBuf> {
        match self {
            Placed::At(p) => Some(p),
            Placed::Not(_) => None,
        }
    }

    /// The reason there is no path, if there is none.
    fn reason(self) -> Option<Unplaced> {
        match self {
            Placed::At(_) => None,
            Placed::Not(why) => Some(why),
        }
    }
}

/// Where an entry lives on this computer.
///
/// Built by walking parents, because the store keys by identity and the
/// filesystem addresses by path. A missing link in that chain is not an error
/// worth retrying — it means the tree changed underneath us and the next round
/// will produce a plan that fits the tree as it now is.
///
/// Each folder on the way is read where its directory stands, which for a
/// folder the user has moved and not yet agreed is not its agreed place
/// (`Entry::stands_at`): a file a peer moved into such a folder went to the
/// directory wearing the folder's old name -- after a swap, the vault's
/// (plat3 75424). A walk that meets a folder twice, from mixing one folder's
/// noted place with another's newer agreement, reads the agreements instead
/// (`pass::relative_path`).
fn local_path(env: &ExecEnv, entry: &Entry) -> Result<Placed, ExecError> {
    match walk_to(env, entry, true)? {
        Some(placed) => Ok(placed),
        None => Ok(walk_to(env, entry, false)?.unwrap_or(Placed::Not(Unplaced::AncestorMissing))),
    }
}

/// Where the agreements put an entry: its own and every folder's above it.
/// For the one reader that must not follow a folder the user has moved --
/// the park that rescues and removes what stands at the folder's path.
fn agreed_local_path(env: &ExecEnv, entry: &Entry) -> Result<Placed, ExecError> {
    Ok(walk_to(env, entry, false)?.unwrap_or(Placed::Not(Unplaced::AncestorMissing)))
}

/// The walk under both, `None` when it meets a folder twice.
fn walk_to(env: &ExecEnv, entry: &Entry, where_it_stands: bool) -> Result<Option<Placed>, ExecError> {
    let Some(root) = env.vfs.root() else {
        return Ok(Some(Placed::Not(Unplaced::SyncFolderGone)));
    };
    let name = |e: &Entry| if where_it_stands { e.effective_local_name().to_string() } else { e.agreed_local_name().to_string() };
    let parent_of = |e: &Entry| if where_it_stands { e.local_placement().parent } else { e.agreed_placement().parent };
    let mut parts = vec![name(entry)];
    let mut parent = parent_of(entry);
    let mut seen = std::collections::HashSet::new();
    while let Some(id) = parent {
        if !seen.insert(id) {
            return Ok(None);
        }
        let Some(folder) = env.store.get_entry(EntityId::folder(id))? else {
            return Ok(Some(Placed::Not(Unplaced::AncestorMissing)));
        };
        parts.push(name(&folder));
        parent = parent_of(&folder);
    }
    let mut path = root;
    for part in parts.iter().rev() {
        if !one_name(part) {
            return Ok(Some(Placed::Not(Unplaced::NotOneName)));
        }
        path.push(part);
    }
    Ok(Some(Placed::At(path)))
}

/// Whether `part` is one name on this computer's disks, read by the platform's
/// own path rules: not `.` or `..`, not empty, no separator, no drive prefix.
/// What a walk pushes is joined onto the sync folder, and anything else would
/// carry the path somewhere other than where the name stands.
fn one_name(part: &str) -> bool {
    let mut parts = std::path::Path::new(part).components();
    matches!(
        (parts.next(), parts.next()),
        (Some(std::path::Component::Normal(name)), None) if name == std::ffi::OsStr::new(part)
    )
}

/// Why `path`'s directory is not the directory of folder `parent`, when this
/// volume's directory ids can say so: another folder's directory stands
/// there, or the folder's own stands elsewhere and this one is new. `None`
/// when it is the folder's, when the folder is the root, or when nothing can
/// tell -- a volume without directory ids, a folder that knows no id, or an
/// id its folder merely no longer recognises (a restore, a re-made root),
/// which refuses nothing.
///
/// Asked by what places a thing INTO a folder, at the moment it acts. The
/// path was resolved from where the last scan found the folder standing
/// (`Entry::stands_at`), and the user can have moved the directory again
/// since; what lands there then lands in whatever folder now wears the name.
fn not_its_folders_directory(env: &ExecEnv, parent: Option<i64>, path: &std::path::Path) -> Result<Option<&'static str>, ExecError> {
    if env.vfs.personality().positional_file_ids {
        return Ok(None);
    }
    let (Some(pid), Some(dir)) = (parent, path.parent()) else {
        return Ok(None);
    };
    let Some(here) = env.vfs.directory_id(dir)?.filter(|id| *id != 0) else {
        return Ok(None);
    };
    let mine = env.store.get_entry(EntityId::folder(pid))?.and_then(|f| f.synced_fingerprint).map(|f| f.file_id).filter(|id| *id != 0);
    let Some(mine) = mine.filter(|mine| *mine != here) else {
        return Ok(None);
    };
    for other in env.store.live_holders_of(EntityType::Folder, here)? {
        if other.id != EntityId::folder(pid) && !other.id.is_provisional() {
            return Ok(Some("the folder it belongs in is another folder's directory here; deciding again from where its folder is"));
        }
    }
    let (_, dir_identity) = crate::pass::observed_dirs(env)?;
    if dir_identity.values().any(|id| *id == mine) {
        return Ok(Some("the folder it belongs in stands elsewhere; the directory at its old name is a new one"));
    }
    Ok(None)
}

/// Where a placement would put something.
fn path_for(env: &ExecEnv, p: &Placement) -> Result<Placed, ExecError> {
    // What this filesystem would actually call it. A placement carries the
    // SERVER's name, and a name the server is happy with can be one this disk
    // cannot write -- a reserved DOS stem, a forbidden character, a trailing dot
    // Windows strips. Left raw, a move lands the file under a name the volume
    // silently alters, so it ends up somewhere the engine never looks while the
    // record insists it is elsewhere.
    //
    // Derived rather than read from the store because the destination name is
    // new: naming records the mapping on the pass AFTER the move, and the file
    // has to go to the right place now. Deriving forwards is deterministic and
    // is the same function naming itself uses; only the reverse direction is
    // unreliable, and nothing here reverses it. The parents are unaffected --
    // they come from stored entries and already carry their own local names.
    let local_leaf = match jd_vfs::to_local_name(&p.name, &env.vfs.personality()) {
        jd_vfs::LocalName::Escaped { local, .. } => Some(local),
        // Unsyncable is left alone: refusing to place it is naming's verdict to
        // make and it parks the entry visibly, which is not this function's job.
        jd_vfs::LocalName::AsIs(_) | jd_vfs::LocalName::Unsyncable(_) => None,
    };
    let probe = Entry {
        id: EntityId::file(0),
        downloaded_file: None,
        own_file_seen_at: None,
        remote_unsyncable: false,
        remote: p.clone(),
        remote_content: None,
        remote_modified_time: None,
        head_change_id: 0,
        remote_deleted: false,
        is_encrypted: false,
        content_id: None,
        synced_remote_content: None,
        synced_content: None,
        synced_placement: None,
        synced_fingerprint: None,
        local_name: local_leaf,
        status: LocalStatus::Synced,
        wrapped_file_key: None,
        replaces: None,
        stand_in: None,
        stands_at: None,
        own_file: None,
        last_seen_sha: None,
    };
    local_path(env, &probe)
}

/// The root, or a retry if the volume is not mounted.
///
/// Deliberately never "everything was deleted". An unplugged drive that read as
/// a mass delete would be the single worst bug this program could have.
fn require_entry(env: &ExecEnv, id: EntityId) -> Result<Option<Entry>, ExecError> {
    Ok(env.store.get_entry(id)?)
}

// ---------------------------------------------------------------------------
// Transfers
// ---------------------------------------------------------------------------

/// A writer that counts and hashes on the way past.
///
/// Both numbers have to come from the bytes that actually reached the spool,
/// not from what the server said it would send. A download that ends early
/// without saying so is a real failure mode, and the only defence against it is
/// measuring the arriving bytes rather than believing a header.
struct Landing<'a> {
    inner: &'a mut dyn Write,
    hasher: Sha256,
    written: u64,
}

impl<'a> Write for Landing<'a> {
    fn write(&mut self, buf: &[u8]) -> std::io::Result<usize> {
        let n = self.inner.write(buf)?;
        self.hasher.update(&buf[..n]);
        self.written += n as u64;
        Ok(n)
    }
    fn flush(&mut self) -> std::io::Result<()> {
        self.inner.flush()
    }
}

/// What a download writes into: the bytes the server sent, on their way to
/// becoming the file the user has.
///
/// For a plaintext file those are the same bytes and this is a pass-through.
/// For an encrypted one they are not, and the difference has to be accounted
/// for on both sides at once:
///
/// - **The ciphertext side** is what the server measured and what a resumed
///   request has to count from. Its hash is the only thing the server's answer
///   can be checked against.
/// - **The plaintext side** is what lands on disk and what the agreement is
///   recorded in.
///
/// Every chunk is authenticated before any of its plaintext is written, so a
/// tampered or transplanted chunk stops the transfer instead of reaching the
/// spool. Nothing that failed to verify is ever committed.
struct Arrival<'a> {
    cipher_hasher: Sha256,
    cipher_written: u64,
    sink: ArrivalSink<'a>,
    /// A decrypt failure, kept because `Write` can only report io errors and
    /// "the tag did not match" must not be reported as a disk problem.
    fault: Option<String>,
}

enum ArrivalSink<'a> {
    Plain(Landing<'a>),
    Encrypted(Box<jd_crypto::drive::ContentDecryptor<Landing<'a>>>),
}

/// What a completed download turned out to be, in both domains.
struct Arrived {
    cipher: ContentId,
    plain: ContentId,
}

/// A download that did not survive its own container.
struct Damaged {
    why: String,
    /// What actually arrived, measured the way the *server* measures it. This is
    /// the arbiter: compared against what the server said it was sending, it
    /// says whether the bytes were spoiled in transit or handed over spoiled.
    cipher: ContentId,
}

impl<'a> Arrival<'a> {
    fn plain(spool: &'a mut dyn Write) -> Arrival<'a> {
        Arrival {
            cipher_hasher: Sha256::new(),
            cipher_written: 0,
            sink: ArrivalSink::Plain(Landing {
                inner: spool,
                hasher: Sha256::new(),
                written: 0,
            }),
            fault: None,
        }
    }

    fn encrypted(
        spool: &'a mut dyn Write,
        file_key: &jd_crypto::drive::FileKey,
        content_id: &str,
    ) -> Arrival<'a> {
        Arrival {
            cipher_hasher: Sha256::new(),
            cipher_written: 0,
            sink: ArrivalSink::Encrypted(Box::new(jd_crypto::drive::ContentDecryptor::new(
                Landing {
                    inner: spool,
                    hasher: Sha256::new(),
                    written: 0,
                },
                file_key,
                content_id,
            ))),
            fault: None,
        }
    }

    /// Close the container and report both identities.
    ///
    /// A failure reports what arrived as well as what went wrong. Without it the
    /// caller cannot tell a transfer that was damaged on the way from bytes that
    /// were already wrong when the server handed them over, and those two need
    /// opposite answers: one is worth another go, the other never will be.
    fn finish(self) -> Result<Arrived, Damaged> {
        let cipher = ContentId {
            sha256: hex(&self.cipher_hasher.finalize()),
            size: self.cipher_written,
        };
        if let Some(fault) = self.fault {
            return Err(Damaged { why: fault, cipher });
        }
        let landing = match self.sink {
            ArrivalSink::Plain(landing) => landing,
            // Errors here are the ones only the end can see: a container that
            // stopped mid-block, or no chunks at all where an empty file would
            // still have one.
            ArrivalSink::Encrypted(dec) => match dec.finish() {
                Ok(l) => l.0,
                Err(e) => {
                    return Err(Damaged {
                        why: e.to_string(),
                        cipher,
                    })
                }
            },
        };
        Ok(Arrived {
            cipher,
            plain: ContentId {
                sha256: hex(&landing.hasher.finalize()),
                size: landing.written,
            },
        })
    }
}

impl<'a> Write for Arrival<'a> {
    fn write(&mut self, buf: &[u8]) -> std::io::Result<usize> {
        self.cipher_hasher.update(buf);
        self.cipher_written += buf.len() as u64;
        if self.fault.is_some() {
            // The container is already broken and nothing more will be kept.
            // The rest of the stream is still taken in, purely to finish
            // measuring what the server actually sent: a partial hash cannot be
            // compared with what was advertised, and that comparison is the only
            // thing that separates bytes spoiled on the way here from bytes that
            // were spoiled before they left. Give that up and the choice is
            // between retrying something hopeless for ever and abandoning a file
            // that one more attempt would have fetched perfectly.
            return Ok(buf.len());
        }
        match &mut self.sink {
            ArrivalSink::Plain(landing) => landing.write_all(buf)?,
            ArrivalSink::Encrypted(dec) => {
                if let Err(e) = dec.push(buf) {
                    // Recorded, not returned. Handed back as an io error this
                    // reads to the caller as a transfer that broke — the one
                    // thing it is not — and gets retried on that footing for
                    // ever. `finish` reports it as what it is.
                    self.fault = Some(e.to_string());
                }
            }
        }
        Ok(buf.len())
    }
    fn flush(&mut self) -> std::io::Result<()> {
        match &mut self.sink {
            ArrivalSink::Plain(landing) => landing.flush(),
            ArrivalSink::Encrypted(_) => Ok(()),
        }
    }
}

/// A download's spool, watched for the disk refusing its bytes.
///
/// A write the disk refuses reaches the executor only as a bare io error, and
/// not even that: through the transport it is one more failed transfer, and
/// through the decryptor of an encrypted file a container that would not
/// open. Kept here by its kind, it is said as what it is, the disk refusing
/// this file (`VfsError::refused_by_disk`). Every other failure passes as it
/// was.
struct DiskWatched<'a> {
    inner: &'a mut dyn Write,
    refused: &'a std::cell::Cell<Option<std::io::ErrorKind>>,
}

impl DiskWatched<'_> {
    fn watch<T>(&self, r: std::io::Result<T>) -> std::io::Result<T> {
        if let Err(e) = &r {
            if jd_vfs::VfsError::disk_refuses(e.kind()) {
                self.refused.set(Some(e.kind()));
            }
        }
        r
    }
}

impl Write for DiskWatched<'_> {
    fn write(&mut self, buf: &[u8]) -> std::io::Result<usize> {
        let r = self.inner.write(buf);
        self.watch(r)
    }
    fn flush(&mut self) -> std::io::Result<()> {
        let r = self.inner.flush();
        self.watch(r)
    }
}

/// A download that stops taking bytes in once the disk has refused them
/// (`DiskWatched`): failed with the refusal's own kind, which the download
/// says as the disk refusing the file.
struct StopOnceRefused<'a, T: ?Sized> {
    inner: &'a mut T,
    refused: &'a std::cell::Cell<Option<std::io::ErrorKind>>,
}

impl<T: Write + ?Sized> Write for StopOnceRefused<'_, T> {
    fn write(&mut self, buf: &[u8]) -> std::io::Result<usize> {
        if let Some(kind) = self.refused.get() {
            return Err(std::io::Error::new(kind, "the disk refused this download's bytes"));
        }
        self.inner.write(buf)
    }
    fn flush(&mut self) -> std::io::Result<()> {
        self.inner.flush()
    }
}

/// The file being uploaded, handed to the transport.
///
/// A shim rather than a direct pass: the filesystem and the network each define
/// their own "readable and rewindable", and one trait object does not become
/// another just because their contents match. Wrapping in something concrete
/// satisfies both without either crate having to know about the other.
struct Source<'a>(&'a mut dyn jd_vfs::ReadSeek);

impl std::io::Read for Source<'_> {
    fn read(&mut self, buf: &mut [u8]) -> std::io::Result<usize> {
        self.0.read(buf)
    }
}

impl std::io::Seek for Source<'_> {
    fn seek(&mut self, pos: std::io::SeekFrom) -> std::io::Result<u64> {
        self.0.seek(pos)
    }
}

/// A transfer's bytes, moved only while the pass is still wanted.
///
/// Wraps an upload's source and a download's sink, and asks
/// `ExecEnv::stand_down` before every read and every write. An upload reads
/// its source just before it sends each chunk, and a download writes as the
/// bytes arrive, so a stop or a pause lands within a chunk instead of when
/// the file is done. Once the answer is yes the read or write fails with
/// `StandDownAsked`, which the transport hands back as its own error and the
/// op turns into `ExecError::StoodDown` (`stood_down`). A chunk already on the
/// wire is let finish; nothing after it is sent or kept.
struct Heeding<'a, T: ?Sized> {
    inner: &'a mut T,
    stand_down: &'a dyn Fn() -> bool,
}

impl<T: ?Sized> Heeding<'_, T> {
    fn still_wanted(&self) -> std::io::Result<()> {
        if (self.stand_down)() {
            return Err(std::io::Error::other(StandDownAsked));
        }
        Ok(())
    }
}

impl<T: std::io::Read + ?Sized> std::io::Read for Heeding<'_, T> {
    fn read(&mut self, buf: &mut [u8]) -> std::io::Result<usize> {
        self.still_wanted()?;
        self.inner.read(buf)
    }
}

impl<T: std::io::Seek + ?Sized> std::io::Seek for Heeding<'_, T> {
    fn seek(&mut self, pos: std::io::SeekFrom) -> std::io::Result<u64> {
        self.inner.seek(pos)
    }
}

impl<T: Write + ?Sized> Write for Heeding<'_, T> {
    fn write(&mut self, buf: &[u8]) -> std::io::Result<usize> {
        self.still_wanted()?;
        self.inner.write(buf)
    }
    fn flush(&mut self) -> std::io::Result<()> {
        self.inner.flush()
    }
}

/// What a heeded transfer fails with once a stand-down is asked (`Heeding`).
/// A type of its own, so the failure is told apart from every real one by
/// what it is, never by its words.
#[derive(Debug)]
struct StandDownAsked;

impl std::fmt::Display for StandDownAsked {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.write_str("the pass was asked to stand down")
    }
}

impl std::error::Error for StandDownAsked {}

/// Did this transfer stop because the pass was asked to stand down
/// (`Heeding`), rather than fail?
fn stood_down(e: &ProtoError) -> bool {
    matches!(e, ProtoError::Io(io) if io.get_ref().is_some_and(|inner| inner.is::<StandDownAsked>()))
}

/// Clear a path for something that has to go there, without destroying what is
/// already in it.
///
/// This is the quiet way a sync engine loses a file. A remote move arrives, its
/// destination happens to hold something the user made here and nothing has
/// uploaded yet, and the rename lands on top of it. No error, no warning, and
/// the only copy that ever existed is gone. So anything in the way is moved
/// aside first, where the next pass finds it and uploads it as a new file.
///
/// Identical content is not in the way — replacing bytes with the same bytes
/// loses nothing, and treating it as a conflict would litter the folder with
/// copies of things that already agree.
/// A conflict-copy path nothing is at yet.
///
/// `conflict_copy_name` takes a suffix precisely so that repeats within one day
/// can be told apart, and for a long time nobody passed anything but 1. The
/// result was that every conflicted copy of one file, on one day, from one
/// device, was handed the identical name — and both places that rescue a file
/// land it with a plain rename, which silently destroys whatever is already
/// there. The two functions whose whole purpose is not losing the user's work
/// were overwriting the copy they had rescued an hour earlier.
///
/// So the name is chosen against the disk rather than computed and hoped for.
///
/// `taken` extends that to the other place a name can already be spoken for.
/// Two computers meeting the same conflict on the same day derive the same
/// name, and whichever uploads first owns it; the other's copy is then refused
/// that name for as long as it keeps asking, because the file holding it has
/// arrived and settled and is not going to move. Free has to mean free on both
/// sides — a disk this rescue can land on, and a name the server has not
/// already given away.
/// Is this path completely empty — no file AND no directory?
///
/// `fingerprint` alone cannot answer it: it returns `None` for a directory
/// exactly as it does for an empty spot, so "no file here" has been read as
/// "nothing here" at more than one place that then wrote into an occupied path.
fn nothing_at(env: &ExecEnv, path: &std::path::Path) -> Result<bool, ExecError> {
    Ok(env.vfs.fingerprint(path)?.is_none() && env.vfs.read_dir(path).is_err())
}

pub(crate) fn free_conflict_path(
    env: &ExecEnv,
    beside: &std::path::Path,
    name: &str,
    taken: &[String],
) -> Result<PathBuf, ExecError> {
    // Bounded so a directory that somehow defeats this cannot spin forever;
    // a thousand conflicted copies of one file in one day is already a story.
    for suffix in 1..=1000 {
        let candidate_name = (env.conflict_name)(name, suffix);
        if taken.iter().any(|t| t == &candidate_name) {
            continue;
        }
        let candidate = beside.with_file_name(&candidate_name);
        // Free means NOTHING is there, not "no file is there". `fingerprint`
        // answers `None` for a directory exactly as it does for an empty spot,
        // so a conflict name already held by a folder read as available and the
        // suffix never advanced past it. For a file the search works and the rig
        // shows the proof -- `slot-1 (conflicted copy ...) 3.dat` -- while a
        // second folder conflict at one name on one day picked the same name
        // every time, and `rename` onto a non-empty directory is `ENOTEMPTY` on
        // every real filesystem. The operation failed, was retried, and got the
        // same answer for as long as it kept asking.
        if nothing_at(env, &candidate)? {
            return Ok(candidate);
        }
    }
    Err(ExecError::Contract(format!(
        "no free conflict-copy name for {name} after a thousand tries"
    )))
}

/// The names the server has already given out inside one folder.
///
/// Live only: a trashed sibling is not holding anything, and the server's own
/// uniqueness rule says the same, so treating one as an obstacle would push
/// every rescue a suffix further along for no reason.
/// Make the disk wear the name the server settled on.
///
/// Both arms of a contested upload need this and for one reason: an entry whose
/// `remote` names one thing while the disk names another is read by the next
/// scan as a user rename, and pushed back at the server as a move onto the
/// occupant's name — refused, dropped, re-derived, for ever. The gap IS the
/// defect; closing it is not a tidy-up.
///
/// Only from the name refused. A file the user moved or renamed after the
/// upload was planned is sent from where it stands (`where_file_stands`), and
/// renaming it to the server's name carried it out of the folder the user had
/// put it in (rig runs 2341, 2342). Left where it is, the gap between it and
/// the record is the user's own move, and the next scan sends it as one.
///
/// Returns where the file now is. Never silent where the file stands at the
/// name refused: if the destination is occupied or unplaceable the rename
/// cannot happen, and that leaves exactly the gap above, so it is said out
/// loud rather than skipped.
fn follow_the_server_name(
    env: &ExecEnv,
    id: EntityId,
    from: &std::path::Path,
    wanted: &Placement,
    asked_for: &str,
    server_holds: &str,
) -> Result<PathBuf, ExecError> {
    let refused = Placement { parent: wanted.parent, name: asked_for.to_string() };
    if !matches!(path_for(env, &refused)?, Placed::At(ref at) if at == from) {
        return Ok(from.to_path_buf());
    }
    let Placed::At(to) = path_for(env, wanted)? else {
        env.store.raise_issue(
            Some(id),
            "reconcile",
            &format!(
                "{asked_for} was taken, so the server holds this as {}; the local copy \
                 could not be renamed to match",
                wanted.name
            ),
            (env.now_ms)() as i64,
        )?;
        return Ok(from.to_path_buf());
    };
    if to == from {
        return Ok(to);
    }
    // `nothing_at`, not `fingerprint().is_none()`. A directory answers None to a
    // fingerprint exactly as an empty spot does, and this file names that trap
    // twice already. Walking past a directory here would hand `rename` a
    // kind mismatch — `NotADirectory` in the sim, `EISDIR` on a real disk —
    // AFTER the server side has succeeded, so the op fails and retries into the
    // same wall for ever.
    if !nothing_at(env, &to)? {
        // Something is in the way. If it is provably the same bytes the server
        // now holds under this very name, it is a redundant copy — most often
        // OUR OWN, left by an upload that landed and died before its rename —
        // and keeping it would mint the duplicate adoption exists to prevent.
        //
        // Proven with the same ladder `make_room` uses, including the
        // mtime-granularity guard that defuses a same-tick rewrite. Compared
        // against the hash the SERVER holds under the name, not against a
        // re-read of our own file: if ours was edited mid-upload the two differ,
        // and the whole justification for disposing of the blocker is that the
        // server already has its bytes.
        //
        // TRASH, never delete: the bytes survive on the server, in the copy
        // being renamed into place, and in the OS recycle bin. A directory can
        // never be hash-equal to a file, so one always takes the move-aside arm
        // below. On doubt — unreadable, or any error — move aside rather than
        // dispose. A duplicate is an annoyance; a wrong removal is loss.
        let blocker = env.vfs.fingerprint(&to)?;
        let identical = match blocker {
            Some(fp) => {
                let existing = match env
                    .store
                    .cached_hash(fp, env.vfs.personality().mtime_granularity_ns)?
                {
                    Some(h) => Some(h),
                    None => env.vfs.hash(&to).ok(),
                };
                existing.as_deref() == Some(server_holds)
            }
            None => false,
        };
        // Whose it is decides whether it may go to the trash. A record that
        // has an agreement would read its file's absence as the user deleting
        // it, and trash the server copy with it; only a file nobody owns, or
        // one a never-sent record owns (forgotten in the same step), is
        // disposable here (`specs/drive_file_ownership.md`, design 2).
        let owners = match blocker {
            Some(fp) => owners_here(env, &to, fp, true)?,
            None => Vec::new(),
        };
        let disposable = owners
            .iter()
            .all(|o| o.id != id && o.id.is_provisional() && o.synced_placement.is_none());
        if identical && disposable {
            for o in &owners {
                env.store.delete_subtree(o.id)?;
            }
            env.vfs.trash(&to)?;
        } else {
            let aside = free_conflict_path(env, &to, &wanted.name, &[])?;
            if let Some(fp) = blocker {
                the_owner_follows_its_file(env, &to, fp, &aside, &format!("{}-blocker", id.server_id), Beside::InPlace)?;
            }
            env.vfs.rename(&to, &aside)?;
            the_owner_follows_its_directory(env, &aside)?;
            env.store.raise_issue(
                Some(id),
                "kept_aside",
                &format!(
                    "{} was moved aside to make room for the synced copy",
                    wanted.name
                ),
                (env.now_ms)() as i64,
            )?;
        }
    }
    env.vfs.rename(from, &to)?;
    env.store.raise_issue(
        Some(id),
        "kept_aside",
        &format!("{asked_for} was already taken here, so this copy is {}", wanted.name),
        (env.now_ms)() as i64,
    )?;
    Ok(to)
}

/// Does the server list something under this exact name in this folder now?
/// Asked of the server, not the records here, which can lag it: the very
/// refusal this answers is one the records may not explain.
fn the_server_lists(env: &ExecEnv, parent: Option<i64>, name: &str) -> Result<bool, ExecError> {
    let mut offset = 0usize;
    for _ in 0..1000 {
        let mut body = json!({ "offset": offset });
        if let Some(p) = parent {
            body["folder_id"] = json!(p);
        }
        let page = env.api.action("drive_list", body)?;
        let items = page.get("items").and_then(Value::as_array).cloned().unwrap_or_default();
        if items.iter().any(|i| i.get("name").and_then(Value::as_str) == Some(name)) {
            return Ok(true);
        }
        if page.get("truncated").and_then(Value::as_bool) != Some(true) || items.is_empty() {
            return Ok(false);
        }
        offset += items.len();
    }
    Ok(false)
}

fn names_the_server_has(env: &ExecEnv, parent: Option<i64>) -> Result<Vec<String>, ExecError> {
    Ok(env
        .store
        .every_entry()?
        .into_iter()
        .filter(|e| !e.remote_deleted && !e.id.is_provisional() && e.remote.parent == parent)
        .map(|e| e.remote.name)
        .collect())
}

/// A directory was just moved aside under a conflict name: whose was it? A
/// folder record that knows that directory as its own FOLLOWS it -- its
/// agreed placement takes the aside name, so the next scan finds the
/// directory where the record says, corroborated by identity, and detects no
/// local move; the record's `remote` still names the server's placement, so
/// reconcile reads a REMOTE move and applies the server's placement to the
/// directory from the aside. Left behind, the record went on believing it
/// stood at a path that now holds the incoming folder's directory -- a
/// stranger by identity -- and a PLAIN folder, which may not claim its
/// directory back, sat contested there for ever with its files withdrawn.
/// This is not a claim: the engine moved the directory itself and knows
/// exactly whose it was. The design's make_room rule
/// (`specs/drive_directory_identity.md`): the owner's record follows it.
///
/// Not for a HELD owner (open `directory_disagrees`): the user was told
/// nothing moves until they put one back, and the engine's own room-making
/// must not lift that; left believing the old path, the hold stands on its
/// own directory as the rule says. Not when two live records carry the id:
/// which one is the owner is then a question this cannot answer.
fn the_owner_follows_its_directory(env: &ExecEnv, aside: &std::path::Path) -> Result<(), ExecError> {
    let Some(aside_id) = env.vfs.directory_id(aside)?.filter(|id| *id != 0) else {
        return Ok(());
    };
    let aside_name = aside
        .file_name()
        .map(|n| n.to_string_lossy().to_string())
        .unwrap_or_default();
    let held: std::collections::HashSet<EntityId> = env
        .store
        .open_issues()?
        .into_iter()
        .filter(|i| i.kind == crate::pass::DIRECTORY_DISAGREES)
        .filter_map(|i| i.entity)
        .collect();
    let mut owners: Vec<Entry> = env
        .store
        .every_entry()?
        .into_iter()
        .filter(|o| {
            o.id.entity_type == EntityType::Folder
                && !o.remote_deleted
                && o.synced_fingerprint.map(|fp| fp.file_id) == Some(aside_id)
        })
        .collect();
    if owners.len() != 1 {
        return Ok(());
    }
    let mut owner = owners.remove(0);
    if held.contains(&owner.id) {
        return Ok(());
    }
    if let Some(agreed) = owner.synced_placement.as_mut() {
        agreed.name = aside_name;
        env.store.put_entry(&owner)?;
    }
    Ok(())
}

/// A file was just moved aside under a conflict name: whose was it? The
/// file-side twin of `the_owner_follows_its_directory`, for the same reason.
///
/// A download's destination is taken by a file this store already agrees on:
/// the user moved it there after the pass planned the download (a mid-pass
/// rename; no scan stands between the two). Moved aside with no owner, it
/// was the next scan's stranger: that record's inode under a conflict name
/// was minted as a new file, while the record, finding another file at its
/// agreed path, read those bytes as its edit -- one file with two records,
/// and each version history holding the other file's past (the reset's T1).
/// The engine moved this file itself and knows exactly whose it is.
///
/// The record's agreed placement takes the aside, and the server is owed
/// the same move: a `move_remote` to the aside is queued with it, in one
/// write, so the user's move stands -- under the conflict name, in the folder
/// the user put the file in. Undoing it instead (reconcile reading the
/// server's placement as a remote move and taking the file home) put the
/// file back in a folder the user had moved it out of whenever the move
/// crossed folders (plat3 75427), which breaks the reset's custody invariant.
/// End state: the download at the name it came for, the user's file at that
/// name's conflict name in the folder the user chose, on the server too;
/// nothing duplicated and no bytes lost. The entity is busy while the move
/// is queued, so no pass plans it back in between. A sealed file's move goes
/// through `move_remote` like any other, which sends its sealed name.
///
/// The key is derived from the op that made room, the way an op's own
/// retries derive theirs -- the executor has no key source of its own, and
/// this move exists only because that op ran -- plus the owner and the
/// placement it is sent to (see `owed_key`).
///
/// Parent and name, where the folder rule sets only the name: the aside sits
/// beside the download's destination, and the move that put the file there
/// can have crossed folders. An agreement naming the owner's old folder with
/// the aside's name points at a path where nothing stands, and the next scan
/// reads the file as gone. The aside's folder is read by its directory
/// identity; if no single live folder record holds it, nothing follows.
///
/// Only for exactly one live FILE record holding that identity (nonzero),
/// whose file is not standing at its own agreed path (then it was not
/// moved), with an agreed placement to move, and not a held source (a provisional
/// stands in for it and its bytes are known to be elsewhere): two holders is
/// a question this cannot answer, and a held record's hold is not the
/// engine's to lift.
/// Where the engine is moving a file to, for a never-sent owner.
#[derive(Clone, Copy, PartialEq, Eq)]
enum Beside {
    /// Aside in the folder it stands in, to make room there. The record
    /// follows only if that is the folder it says: a file carried into
    /// another folder in the pass is followed by the next scan, which decides
    /// again whether it goes up sealed and whether it is held there. Followed
    /// here, a file saved in a vault and carried out was sent in the clear
    /// (hostile2 74427).
    InPlace,
    /// A folder the engine chose itself -- the rescue out of a trashed folder.
    Anywhere,
}

/// The file records that own the file `fp` standing at `path`: by its
/// identity where the volume gives one; on a volume with no ids (FAT, exFAT)
/// by its bytes -- every record whose last-seen or agreed bytes they are.
/// More than one is the bytes naming nobody for certain: a caller that needs
/// the one owner gets none, and one asking whether anybody owns it gets all
/// (`specs/drive_weak_volume_identity.md`, inventory 5).
pub(crate) fn owners_here(
    env: &ExecEnv,
    path: &std::path::Path,
    fp: jd_vfs::Fingerprint,
    live_only: bool,
) -> Result<Vec<Entry>, ExecError> {
    if fp.file_id != 0 {
        return Ok(env.store.owners_of_file(fp.identity(), live_only)?);
    }
    if !env.vfs.personality().positional_file_ids {
        return Ok(Vec::new());
    }
    const EMPTY_SHA256: &str = "e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855";
    let here = env.vfs.hash(path)?;
    if here == EMPTY_SHA256 {
        return Ok(Vec::new());
    }
    Ok(env
        .store
        .every_entry()?
        .into_iter()
        .filter(|e| e.id.entity_type == EntityType::File && !(live_only && e.remote_deleted))
        .filter(|e| {
            e.last_seen_sha.as_deref() == Some(here.as_str())
                || e.synced_content.as_ref().is_some_and(|c| c.sha256 == here)
        })
        .collect())
}

fn the_owner_follows_its_file(
    env: &ExecEnv,
    from: &std::path::Path,
    fp: jd_vfs::Fingerprint,
    aside: &std::path::Path,
    key: &str,
    beside: Beside,
) -> Result<(), ExecError> {
    let here = fp.identity();
    let mut owners = owners_here(env, from, fp, true)?;
    if owners.len() != 1 {
        return Ok(());
    }
    let mut owner = owners.remove(0);
    // Never sent: there is no server file to move and no agreement to
    // change. Its placement is where its file stands, so the record says the
    // aside before the rename, and the file is never nobody's
    // (`specs/drive_file_ownership.md`, design 2). Held outside its vault, it
    // stays held where it lands: the hold is read from where it stands.
    //
    // Into a folder the server has deleted whose directory still stands here
    // too -- a rescue out of a deleted folder inside another -- it follows all
    // the same: that folder's own trash rescues the file again, and it follows
    // on. Left behind, the record was forgotten with the folder its file had
    // left, and a file saved in a vault and carried out of it before it was
    // sent was minted a new PLAIN file at the next scan and went up in the
    // clear (plat3 85604).
    if owner.id.is_provisional() && owner.synced_placement.is_none() {
        let to = match aside_placement(env, aside)? {
            Some(to) => to,
            None => match placement_in_a_leaving_folder(env, aside)? {
                Some(to) => to,
                None => return Ok(()),
            },
        };
        if beside == Beside::InPlace && to.parent != owner.remote.parent {
            return Ok(());
        }
        owner.own_file_seen_at = Some(to.clone());
        owner.remote = to;
        owner.local_name = None;
        env.store.put_entry(&owner)?;
        return Ok(());
    }
    if owner.synced_placement.is_none() || env.store.is_held_by_a_provisional(owner.id)? {
        return Ok(());
    }
    // Not moved at all: the file stands where its record agrees it does, and
    // is in the way only because the incoming name lands on the same slot --
    // a case twin on a disk that folds case. That is naming's question (the
    // loser is re-mapped), not the user's move, and following it would push a
    // conflict name to the server for a file nobody touched. Asked of the
    // disk by identity, so a folded spelling of the agreed path counts.
    //
    // Except for a file held outside its vault (owner decision D1): nothing
    // is pushed for it, and the slot it stands in is only ever its own on
    // this disk. Left behind, the aside is minted a new PLAIN file and the
    // held record reads its absence as a delete of the sealed copy (kill2
    // 75100: a download of the record the user traded it with landed there).
    if !crate::pass::held_outside_its_vault(env, &owner)? {
        if let Placed::At(home) = local_path(env, &owner)? {
            // With no ids, the slot itself: its own path, in any spelling
            // the volume folds together.
            let same = if here.file_id == 0 {
                home == from
                    || jd_vfs::nfc(&home.to_string_lossy()).to_lowercase()
                        == jd_vfs::nfc(&from.to_string_lossy()).to_lowercase()
            } else {
                env.vfs.fingerprint(&home)?.is_some_and(|fp| fp.identity() == here)
            };
            if same {
                return Ok(());
            }
        }
    }
    let Some(to) = aside_placement(env, aside)? else {
        return Ok(());
    };
    // A PLAIN file whose file now stands inside a vault does not follow it
    // there: the server refuses a plain file in a vault folder, and only the
    // scan's crossing converts one -- a sealed copy at the new place, the
    // plain one trashed. Agreed here, the record named the vault folder as
    // where it already was, so the next scan saw no move to convert, the owed
    // move was refused, and once the server deleted the file its rescue went
    // up in the clear into the vault, refused every pass (plat3 75603). Left
    // at its agreement, the next scan reads the file moved into the vault and
    // converts it. The mirror of the hold below.
    if !owner.is_encrypted && crate::pass::parent_is_encrypted(env, to.parent)? {
        return Ok(());
    }
    owner.synced_placement = Some(to.clone());
    owner.local_name = None;
    // A sealed file whose file now stands outside its vault is HELD there, not
    // moved: the server refuses a sealed file in a plain folder, and a move
    // owed for ever is the loop the hold exists to end (owner decision D1).
    if crate::pass::held_outside_its_vault(env, &owner)? {
        env.store.put_entry(&owner)?;
        crate::pass::say_it_is_held(env, &owner)?;
        return Ok(());
    }
    // A key of its own for each follow, made with its journal row. One op can
    // make room more than once -- a download retried after its rename failed,
    // with something new standing at the first aside name, or another owner's
    // file in the way -- and the server refuses for good a key offered again
    // with a different body (`idempotency_key_reused`), leaving the entity
    // busy with a move that never completes.
    env.store.agree_and_owe_move(&owner, &to, key, (env.now_ms)())?;
    Ok(())
}

/// Where a file moved aside now stands, as a placement: its folder read by
/// the directory's identity. `None` when no single live folder record holds
/// that directory, and then nothing follows.
fn aside_placement(env: &ExecEnv, aside: &std::path::Path) -> Result<Option<Placement>, ExecError> {
    let (Some(root), Some(dir)) = (env.vfs.root(), aside.parent()) else {
        return Ok(None);
    };
    let parent = if dir == root.as_path() {
        None
    } else {
        match env.vfs.directory_id(dir)?.filter(|id| *id != 0) {
            Some(dir_id) => {
                let folders = env.store.live_holders_of(EntityType::Folder, dir_id)?;
                let [folder] = folders.as_slice() else {
                    return Ok(None);
                };
                Some(folder.id.server_id)
            }
            // A volume with no directory identities: the records decide, as
            // they do for a folder's own move. Asked of the id alone, nothing
            // followed on a FAT disk, and a sealed file held outside its vault
            // and set aside for a download was minted as a new PLAIN file and
            // went up in the clear (FAT linux hostile2 74403).
            None if env.vfs.personality().positional_file_ids => {
                let mut holders = Vec::new();
                for other in env.store.every_entry()? {
                    if other.id.entity_type != EntityType::Folder
                        || other.remote_deleted
                        || (other.synced_placement.is_none() && other.stand_in.is_none())
                    {
                        continue;
                    }
                    if let Placed::At(theirs) = local_path(env, &other)? {
                        if theirs == dir {
                            holders.push(other.id.server_id);
                        }
                    }
                }
                let [folder] = holders.as_slice() else {
                    return Ok(None);
                };
                Some(*folder)
            }
            None => return Ok(None),
        }
    };
    let name = aside
        .file_name()
        .map(|n| n.to_string_lossy().to_string())
        .unwrap_or_default();
    Ok(Some(Placement { parent, name }))
}

/// Where `aside` stands when its directory is a folder the server has
/// deleted and this disk has not yet let go of: the one such record holding
/// that directory, by its identity, or on a volume with none by where the
/// records place it.
fn placement_in_a_leaving_folder(env: &ExecEnv, aside: &std::path::Path) -> Result<Option<Placement>, ExecError> {
    let (Some(root), Some(dir)) = (env.vfs.root(), aside.parent()) else {
        return Ok(None);
    };
    if dir == root.as_path() {
        return Ok(None);
    }
    let dir_id = env.vfs.directory_id(dir)?.filter(|id| *id != 0);
    let mut holders = Vec::new();
    for other in env.store.every_entry()? {
        if other.id.entity_type != EntityType::Folder || !other.remote_deleted {
            continue;
        }
        let here = match dir_id {
            Some(id) => other.synced_fingerprint.is_some_and(|fp| fp.file_id == id),
            None => matches!(local_path(env, &other)?, Placed::At(p) if p == dir),
        };
        if here {
            holders.push(other.id.server_id);
        }
    }
    let [folder] = holders.as_slice() else {
        return Ok(None);
    };
    let name = aside
        .file_name()
        .map(|n| n.to_string_lossy().to_string())
        .unwrap_or_default();
    Ok(Some(Placement { parent: Some(*folder), name }))
}

/// Is the file standing at `path` another record's own file, of a record
/// that holds no name on this disk (`held_and_never_sent`)?
fn holds_no_name_here(env: &ExecEnv, entry: &Entry, path: &std::path::Path) -> Result<bool, ExecError> {
    let Some(here) = env.vfs.fingerprint(path)? else {
        return Ok(false);
    };
    for owner in env.store.owners_of_file(here.identity(), false)? {
        if owner.id != entry.id && crate::pass::held_and_never_sent(env, &owner)? {
            return Ok(true);
        }
    }
    Ok(false)
}

pub(crate) fn make_room(
    env: &ExecEnv,
    path: &std::path::Path,
    incoming: Option<&str>,
    key: &str,
) -> Result<(), ExecError> {
    match env.vfs.fingerprint(path)? {
        Some(fingerprint) => {
            let existing = match env
                .store
                .cached_hash(fingerprint, env.vfs.personality().mtime_granularity_ns)?
            {
                Some(h) => h,
                None => env.vfs.hash(path)?,
            };
            if Some(existing.as_str()) == incoming {
                return Ok(());
            }
        }
        // Not a file. A *folder* can be in the way just as much as a file, and
        // this used to walk straight past one — there is no fingerprint for a
        // directory, so it read as an empty spot.
        //
        // What happened next depended entirely on the filesystem. A real one
        // refuses to rename a folder over a non-empty folder, so the operation
        // failed and was retried forever against a name that was never going to
        // free itself. The simulated one merged the two instead, and the merge
        // silently overwrote a file inside that had never been uploaded
        // anywhere — the rig's own oracle caught it as content the engine
        // removed that nobody could find again.
        //
        // Moving it aside is the same answer a file in the way gets, and it
        // keeps everything underneath: the user ends up with both folders, one
        // under a conflict name, rather than one folder and a hole in it.
        None => {
            if env.vfs.read_dir(path).is_err() {
                return Ok(());
            }
        }
    }
    let name = path
        .file_name()
        .map(|n| n.to_string_lossy().to_string())
        .unwrap_or_default();
    // No server-side names to avoid: this moves aside whatever is sitting at a
    // path, which may be nothing the server has ever heard of.
    let aside = free_conflict_path(env, path, &name, &[])?;
    // A file's owner follows BEFORE the rename: its agreement and the server
    // move it owes are written first, so a device killed between the two
    // comes back with the move queued and the file where it was, which the
    // next scan finds by its own inode. Renamed first, a kill there left the
    // file under the conflict name with nothing to say whose it was -- the
    // very state this exists to prevent. (A directory's owner reads the
    // directory at the aside, so it follows after.)
    if let Some(fp) = env.vfs.fingerprint(path)? {
        the_owner_follows_its_file(env, path, fp, &aside, key, Beside::InPlace)?;
    }
    env.vfs.rename(path, &aside)?;
    the_owner_follows_its_directory(env, &aside)?;
    env.store.raise_issue(
        None,
        "kept_aside",
        &format!(
            "{name} was moved aside to {} to make room for the synced copy",
            aside
                .file_name()
                .map(|n| n.to_string_lossy().to_string())
                .unwrap_or_default()
        ),
        (env.now_ms)() as i64,
    )?;
    Ok(())
}

/// Ask the server for this entity's current state, with a fresh signed link.
fn stat(env: &ExecEnv, id: EntityId, urls: bool) -> Result<Option<Value>, ExecError> {
    let body = json!({
        "entities": [{ "entity_type": id.entity_type.to_string(), "entity_id": id.server_id }],
        "urls": urls,
    });
    let out = env.api.action("drive_stat", body)?;
    Ok(out
        .get("items")
        .and_then(Value::as_array)
        .and_then(|a| a.first())
        .cloned())
}

fn download(env: &ExecEnv, op: &Op) -> Result<OpOutcome, ExecError> {
    let Some(entry) = require_entry(env, op.entity)? else {
        return Ok(OpOutcome::Overtaken(
            "the entry is no longer tracked".into(),
        ));
    };
    // Already here: the record agrees with the server's head and its own file
    // stands on this disk. Two paths can learn of one entity in a batch -- the
    // change feed and this device's own upload completing -- and a download
    // planned from the first, run after the second, laid a second copy beside
    // the record's file (B4). Nothing is fetched; where the file stands
    // against where the server has it is the next pass's ordinary move.
    if already_holds_the_head(env, &entry)? {
        return Ok(OpOutcome::Overtaken("this computer already holds the server's bytes".into()));
    }
    // A peer's park reached the record after this download was planned: the
    // server has the file under a scratch name, and with no agreement here
    // that name is the only place there is to land it. Landed there, the
    // walk could not see it, naming gave the copy up for its reserved name,
    // and the next scan read the file as deleted here and trashed it on the
    // server, with a peer's edit this device never had (kill2 75281). The
    // planner already waits on such an entry; the download waits with it.
    if entry.waiting_on_a_park() {
        return Ok(OpOutcome::Overtaken("a peer is renaming it; waiting for its real name".into()));
    }
    // Naming parked it after this download was queued: its name is a
    // sibling's on this disk, and landed, it would take the sibling's slot --
    // `make_room` moves the sibling's file aside and renames it on the server
    // to a conflict copy. Dropped, as the move drops itself (`move_local`);
    // the park is already said, with an issue of its own.
    if matches!(entry.status, LocalStatus::Unsyncable(_)) {
        return Ok(OpOutcome::Overtaken("this disk cannot hold its name beside a sibling's".into()));
    }
    let mut path = match local_path(env, &entry)? {
        Placed::At(p) => p,
        Placed::Not(why) => return Ok(why.outcome()),
    };
    // A download replaces the record's OWN file, wherever the user has it.
    // The two coincide except in one window: a move race that kept this
    // side's half moves the file to its merged place and agrees at the
    // server's (`agree_at`), until the next scan reads the kept half as a move.
    // Landed at the agreed path in that window, the bytes made a second copy
    // there and the record followed it, leaving the user's file recordless to
    // go up again as a new one (R1881, seed 9137). Asked only when the own file
    // is not at the path, so an ordinary download walks nothing. It stays above
    // the folder checks below, which judge the AGREED placement's folder: the
    // file already stands where it lands and nothing is created, and moved
    // below them the landing would be skipped and the duplicate made again.
    // It can never overwrite an edit: the write below stands down unless the
    // file it lands on holds the agreed bytes or the arriving ones.
    if let Some(own) = trusted_own_file(env, &entry) {
        let here = env.vfs.fingerprint(&path)?.map(|fp| fp.identity());
        if here != Some(own) {
            if let Some(stands) = where_file_stands(env, own)? {
                path = stands;
            }
        }
    }
    // Where these bytes go, and so the placement the agreement records once
    // they are there: the record's place on this disk, not the server's. In
    // the kept-half window above it stays the agreement (`agree_at`), not where
    // the file stands: the kept half is the next scan's move to send. They
    // differ while a remote move is pending, and the move is its own op --
    // waiting, perhaps, for a folder this disk cannot make yet. Agreed at the
    // server's placement, the record said the file had moved while it stood
    // where it was, and the next scan read it as the user moving it back: a
    // peer's move into a new folder, with an edit after it, was undone on
    // every device (soak rig run 1746).
    let written_at = entry.local_placement().clone();
    // The folder it goes into has to be on this disk as ITSELF, exactly as a
    // folder's create asks of its parent: tied here by an agreement or a
    // stand-in. A folder the server has only named has no directory here,
    // and the path derived from its name is whatever directory wears that
    // name -- a vault's parked on a weak drive, a renamed folder's -- so the
    // bytes landed in a folder the user never put them in. The download
    // waits for its folder's create.
    if let Some(pid) = entry.local_placement().parent {
        if let Some(parent) = env.store.get_entry(EntityId::folder(pid))? {
            if !parent.is_tied_here() {
                return Ok(OpOutcome::Overtaken(
                    "the folder it goes into is not on this disk yet; planning again".into(),
                ));
            }
        }
    }
    // A download lands in its folder's own directory. The folder's record can
    // name a path where ANOTHER folder's directory stands -- its own move off
    // that path agreed later in this same batch -- and the bytes went into
    // that other folder, one the user never put the file in (hidden hostile2
    // 74401). On a volume whose ids hold, the directory's id says whose it
    // is; the download stands down and the next pass places it where its
    // folder now is. An id this folder merely no longer recognises -- its own
    // directory standing nowhere, a restore or a re-made root -- refuses
    // nothing.
    //
    // Nor a directory the user made again at the folder's old name while the
    // folder's own directory stands elsewhere: the folder was renamed, a save
    // through the old name rebuilt it, and the folder's own rename had not
    // reached its record yet. The bytes landed in the rebuilt directory, the
    // next scan read the file's own inode there as a move, and both devices
    // carried the file out of the folder it belongs to (soak run 1504). The
    // download waits a pass for the scan to place its folder. A folder whose
    // own directory is parked under an engine scratch name also reads as
    // standing elsewhere; that download waits for the park to lift.
    if let Some(why) = not_its_folders_directory(env, entry.local_placement().parent, &path)? {
        return Ok(OpOutcome::Overtaken(why.into()));
    }

    // Abandoning the download is right in both cases below -- there is nothing
    // to fetch. Abandoning it and saying nothing is what was wrong: the record
    // that asked for these bytes is left exactly as it was, so the next pass
    // reads the same entry, wants the same bytes, and asks again. No attempt
    // count rises and nothing stays queued between passes, so it looks like an
    // idle client that merely never goes quiet -- the soak rig had a download
    // journalled, run and gone every few seconds for a whole campaign.
    //
    // Writing down what the server said hands the entry to the ordinary
    // deletion path, which knows what to do with it: forget it if there is
    // nothing here, and rescue the bytes to a new file if the user still has
    // them on this disk.
    let gone = |why: &str| -> Result<OpOutcome, ExecError> {
        let mut entry = entry.clone();
        entry.remote_deleted = true;
        env.store.put_entry(&entry)?;
        Ok(OpOutcome::Overtaken(why.into()))
    };
    //
    // Only ever on a plain answer from the server. A refusal it could not
    // deliver -- an outage, a rate limit, a dropped connection -- comes back as
    // an error and is retried; `None` here means the server looked and has no
    // such file, which is the only footing on which a record should be retired.
    //
    // A signed link is minted here rather than remembered, because a link that
    // was fresh when the round was planned may not be by the time a queue of
    // large files reaches this one.
    let Some(item) = stat(env, op.entity, true)? else {
        return gone("the server no longer has it");
    };
    if item.get("deleted").and_then(Value::as_bool) == Some(true) {
        return gone("it is in the server's trash");
    }
    let want_sha = item
        .get("content_sha256")
        .and_then(Value::as_str)
        .ok_or_else(|| ExecError::Contract("file export has no content hash".into()))?
        .to_string();
    let want_size = item.get("size").and_then(Value::as_u64).unwrap_or(0);
    let mut url = item
        .get("download_url")
        .and_then(Value::as_str)
        .ok_or_else(|| ExecError::Contract("file export has no download link".into()))?
        .to_string();

    // An encrypted file needs its key before a single byte is worth fetching.
    // Asked for here rather than at the top: an entry can lose its grant between
    // the round that planned this and the moment it runs.
    //
    // So the grant is the one in this answer, not the one the record holds.
    // `drive_stat` carries the caller's grant on every encrypted file, null
    // when they hold none, and the record keeps whatever grant it last heard
    // of (`absorb_remote` never erases one). Read from the record, a key the
    // owner withdrew after the round planned this still opened the file, and
    // its plaintext was written here after the server had said this user may
    // no longer read it.
    let entry = match item.get("wrapped_file_key").and_then(Value::as_str) {
        Some(arrived) if entry.is_encrypted => {
            let hold = crate::pass::grant_to_hold(env, entry.wrapped_file_key.as_deref(), arrived);
            if entry.wrapped_file_key.as_deref() == Some(hold.as_str()) {
                entry
            } else {
                let mut entry = entry;
                entry.wrapped_file_key = Some(hold);
                env.store.put_entry(&entry)?;
                entry
            }
        }
        None if entry.is_encrypted && entry.wrapped_file_key.is_some() => {
            // Withdrawn. The record forgets the grant, so naming holds the
            // file as one waiting for a key (`no_key_for`) and nothing plans
            // this download again until a key arrives on the feed; the
            // issue says so, and the download that lands then withdraws it.
            let mut entry = entry;
            entry.wrapped_file_key = None;
            env.store.put_entry(&entry)?;
            return Ok(OpOutcome::Withdrawn(
                "the key to this encrypted file was withdrawn before it arrived, so nothing of it \
                 was written to this computer; it comes down if the key is given again"
                    .into(),
            ));
        }
        _ => entry,
    };
    let file_key = if entry.is_encrypted {
        let (Some(vault), Some(wrapped)) = (env.vault, entry.wrapped_file_key.as_deref()) else {
            return Ok(OpOutcome::Retry(
                "waiting for a key for this encrypted file".into(),
            ));
        };
        match vault.open_file_key(wrapped) {
            Ok(k) => Some(k),
            Err(e) => return Ok(OpOutcome::Retry(e.to_string())),
        }
    } else {
        None
    };
    let content_id = entry.content_id.clone();
    if entry.is_encrypted && content_id.is_none() {
        // Without it no chunk can be authenticated, and downloading anyway
        // would mean writing bytes nothing has checked.
        return Ok(OpOutcome::Retry(
            "this encrypted file's details have not been read yet".into(),
        ));
    }
    // The details carry the hash of the container they were sealed with
    // (`FileMetadata::sha`), which only a holder of the key can write. The
    // checks after the transfer hold the bytes to the hash and size the server
    // reports, and a server that reports other bytes with numbers to match
    // passes them: a container cut after a whole chunk, emptied, or made of two
    // versions' chunks decrypts. One whose details name other bytes is asked
    // once more, and is then written off against this content and this key, as
    // bytes that do not open are. Nothing of it is fetched, the copy on this
    // computer stays, and the issue says why. Details without the hash are
    // read as before.
    //
    // An answer without details that open is not one of those: the server
    // leaves out what would convict it, and the record says this file has them
    // (`content_id`). It is asked again, with the usual backoff.
    let sealed = match file_key.as_ref().map(|key| sealed_sha(&item, key)) {
        None => None,
        Some(Some(sealed)) => sealed,
        Some(None) => {
            return Ok(OpOutcome::Retry(
                "the server's answer for this encrypted file came without its details, so its bytes cannot be checked".into(),
            ))
        }
    };
    if let Some(sealed) = sealed {
        if sealed != want_sha {
            let Some(fresh) = stat(env, op.entity, true)? else {
                // As `gone` above says it: the server looked and has no such file.
                let mut entry = entry;
                entry.remote_deleted = true;
                env.store.put_entry(&entry)?;
                return Ok(OpOutcome::Overtaken("the server no longer has it".into()));
            };
            let fresh_says = fresh.get("content_sha256").and_then(Value::as_str);
            let fresh_sealed = file_key.as_ref().and_then(|key| sealed_sha(&fresh, key)).flatten();
            if fresh_sealed.is_none() || fresh_sealed.as_deref() == fresh_says {
                // A retry, not a decision to make again at once: a server that
                // answers the two looks differently every time is then said.
                return Ok(OpOutcome::Retry(
                    "the server's two answers about this encrypted file do not agree, so its bytes cannot be checked yet".into(),
                ));
            }
            env.store.mark_unreadable(
                op.entity,
                &ContentId { sha256: want_sha, size: want_size },
                entry.wrapped_file_key.as_deref(),
                (env.now_ms)() as i64,
            )?;
            return Ok(OpOutcome::Withdrawn(
                "the server holds other bytes for this encrypted file than its details were sealed with, \
                 so none of them were written to this computer and anything of it here stays as it was; \
                 an edit made here goes up as its next version"
                    .into(),
            ));
        }
    }

    // Nothing at the folder's name: the user renamed or removed it since the
    // pass looked, and the spool will not make it again (`Vfs::spool`). The
    // next pass places the file from where its folder now stands (soak runs
    // 1509, 1571).
    let mut spool = match env.vfs.spool(&path, op.op_id) {
        Ok(spool) => spool,
        Err(jd_vfs::VfsError::NoFolder(_)) => {
            return Ok(OpOutcome::Overtaken(
                "the folder it belongs in is not at its name here; deciding again from where it stands".into(),
            ));
        }
        Err(e) => return Err(e.into()),
    };
    // Into the folder it is for, not another folder at that folder's name:
    // the user renamed the folder away and made a new one at its old name
    // before the bytes arrived. Where the volume's identities hold and the
    // folder's record knows its directory by id and birth, a directory at
    // that name with another id and birth is another folder. Landed in it,
    // the file went into a folder its user never put it in, and the next
    // pass read that directory as a new folder holding it (soak run 2285).
    // The spool's own check only asks that the directory stay the same while
    // the bytes are in flight. Stricter than `not_its_folders_directory` on
    // purpose: a mismatch here costs one pass, and the scan records a
    // replaced directory again before it plans.
    if env.vfs.personality().stable_file_identity {
        if let (Some(folder), Some(dir)) = (entry.local_placement().parent, path.parent()) {
            let known = env
                .store
                .get_entry(EntityId::folder(folder))?
                .and_then(|f| f.synced_fingerprint)
                .filter(|fp| fp.file_id != 0 && fp.birth_ns != 0)
                .map(|fp| jd_vfs::FileIdentity { file_id: fp.file_id, birth_ns: fp.birth_ns });
            let here = env.vfs.directory_identity(dir)?.filter(|id| id.file_id != 0 && id.birth_ns != 0);
            if let (Some(known), Some(here)) = (known, here) {
                if here != known {
                    spool.discard();
                    return Ok(OpOutcome::Overtaken(
                        "another folder stands at the name of the folder it belongs in; deciding again from where it stands".into(),
                    ));
                }
            }
        }
    }
    let disk_said_no = std::cell::Cell::new(None);
    let mut watched = DiskWatched { inner: &mut *spool, refused: &disk_said_no };
    let mut landing = match (&file_key, &content_id) {
        (Some(key), Some(cid)) => Arrival::encrypted(&mut watched, key, cid),
        _ => Arrival::plain(&mut watched),
    };
    // The disk refused the bytes (`DiskWatched`): said as the disk's refusal
    // of this file, whatever the transport or the decryptor made of it.
    let refused_by_disk =
        || disk_said_no.get().and_then(|kind| jd_vfs::VfsError::refused_by_disk(&path, kind)).map(ExecError::Vfs);

    let mut remints = 0u32;
    while landing.cipher_written < want_size {
        let from = landing.cipher_written;
        // Stopped once the disk has refused: the decryptor takes the rest of a
        // broken container in only to measure it, and a vault file on a full
        // disk was fetched whole on every retry for a hash nothing reads.
        let mut stopping = StopOnceRefused { inner: &mut landing, refused: &disk_said_no };
        let mut heeded = Heeding {
            inner: &mut stopping,
            stand_down: env.stand_down,
        };
        match env.api.download(&url, from, &mut heeded) {
            Ok(0) => {
                // The server had nothing more to give at an offset it accepted.
                // Continuing would spin, so let the backoff have it.
                break;
            }
            Ok(_) => {}
            // Asked to stand down while the bytes were arriving. What landed
            // goes with the spool, as it does for any download that does not
            // finish, and the op goes back on the queue (`run_one`): the next
            // run fetches the file again from its start.
            Err(e) if stood_down(&e) => {
                spool.discard();
                return Err(ExecError::StoodDown);
            }
            Err(_) if disk_said_no.get().is_some() => {
                spool.discard();
                return Err(refused_by_disk().expect("only a kind the disk refuses is kept"));
            }
            Err(ProtoError::Api { status: 403, .. }) if remints < URL_REMINTS => {
                // The link expired mid-transfer. The file is fine; the link is
                // not. Re-mint and carry on from where the bytes stopped —
                // starting over would punish exactly the largest files.
                remints += 1;
                let Some(fresh) = stat(env, op.entity, true)? else {
                    return Ok(OpOutcome::Overtaken("the server no longer has it".into()));
                };
                url = fresh
                    .get("download_url")
                    .and_then(Value::as_str)
                    .ok_or_else(|| ExecError::Contract("re-minted export has no link".into()))?
                    .to_string();
            }
            // A link the server handed out a moment ago, answering 404: the
            // bytes are missing there, or its file store does not answer.
            // `drive_stat` has just said the file is there, and a deletion
            // reaches this computer by the change feed, so it is a fault to
            // wait out, not a file gone. Read as overtaken it was asked for
            // again at once on every pass, for ever, with nothing said (B661).
            Err(ProtoError::Api { status: 404, message, .. }) => {
                spool.discard();
                return Ok(OpOutcome::Retry(format!("its link answered 404: {message}")));
            }
            Err(e) => {
                // Whatever landed stays in the spool; the spool is discarded
                // with it, because a partial file must never become visible.
                let written = landing.cipher_written;
                spool.discard();
                return Ok(match classify(&ExecError::Proto(e)) {
                    OpOutcome::Done => OpOutcome::Retry(format!("stopped after {written} bytes")),
                    other => other,
                });
            }
        }
    }

    let arrived = match landing.finish() {
        Ok(a) => a,
        Err(damaged) => {
            // Not the bytes at all: the disk would not take the plaintext,
            // which the decryptor can say only as a failed write.
            if let Some(refusal) = refused_by_disk() {
                spool.discard();
                return Err(refusal);
            }
            // Ciphertext that did not authenticate. Never committed either way;
            // what is left is to work out whether another attempt could do any
            // better, and the bytes themselves answer that.
            spool.discard();
            if damaged.cipher.size != want_size || damaged.cipher.sha256 != want_sha {
                // Not what the server set out to send. Something between there
                // and here spoiled it, which is an ordinary transfer failure and
                // is treated as one: no issue raised, because the next attempt
                // very likely succeeds and nobody needs to hear about a retry.
                let got = damaged.cipher.size;
                return Ok(OpOutcome::Retry(format!(
                    "what arrived does not match what was asked for ({got} of {want_size} bytes)"
                )));
            }
            // Byte for byte what the server meant to hand over, and it still
            // will not open. Fetching it again gets the same bytes and opens
            // them with the same key, so retrying is not patience — it is a
            // device that never goes quiet, reporting only "decryption failed"
            // for as long as it runs.
            //
            // Written off against this content and this key, so the moment
            // either changes the file is picked back up on its own.
            env.store.mark_unreadable(
                op.entity,
                &damaged.cipher,
                entry.wrapped_file_key.as_deref(),
                (env.now_ms)() as i64,
            )?;
            return Ok(OpOutcome::Withdrawn(damaged.why));
        }
    };

    if arrived.cipher.size != want_size || arrived.cipher.sha256 != want_sha {
        // Nothing is ever adopted on a fingerprint's word, and nothing is ever
        // committed on a byte count's word either. A truncated or corrupted
        // transfer dies here rather than becoming the file the user opens.
        //
        // Measured against the CIPHERTEXT for an encrypted file, because that is
        // the only thing the server ever saw and therefore the only thing its
        // answer can be checked against.
        spool.discard();
        let got = arrived.cipher.size;
        return Ok(OpOutcome::Retry(format!(
            "what arrived does not match what was asked for ({got} of {want_size} bytes)"
        )));
    }

    // With no agreement there is no fingerprint to guard the swap, so anything
    // already at this path is something the engine has never seen. It is not
    // overwritten.
    //
    // Nor is a file standing here that holds no name: one saved in a vault
    // and carried out before it was ever sent. It is never uploaded under any
    // name, so naming gives the server's file this one; set aside, it is
    // found by its own identity on the next scan, still held. Left standing,
    // the gate below refused this download as decided against another file,
    // the round planned it again, and the device never went quiet (a plain
    // file traded places with a never-sent vault file while a peer edited
    // it: kill2 75110).
    if entry.synced_fingerprint.is_none() || holds_no_name_here(env, &entry, &path)? {
        // Compared in the plaintext domain: the question is whether the file
        // already sitting there is this same file, and what is on disk is
        // plaintext whatever the server holds.
        // The same bytes are no reason to adopt another record's own file:
        // set aside, its record follows it, and this download lands beside.
        let incoming = (!anothers_sent_file_is_here(env, &entry, &path)?).then_some(arrived.plain.sha256.as_str());
        make_room(env, &path, incoming, &op.idempotency_key)?;
    }

    // The last gate before bytes are destroyed, and the only one that cannot be
    // defeated by history.
    //
    // The guard below compares fingerprints, and a fingerprint is a claim about
    // content made by something that looked earlier. Every such claim can be
    // wrong about the file standing here NOW -- the recorded agreement, the
    // hash cache, an operation that refreshed the fingerprint on its way past
    // -- and each of them has been. A cheaper discriminator is defeated by
    // construction for the same reason: it is one of the suspects.
    //
    // So the file is read. It costs one hash of a file this operation is about
    // to rewrite in full, and only when something is actually standing there.
    // A file standing here is the only precondition. This used to also require
    // a recorded fingerprint, which read as a hole and was not one: with no
    // fingerprint, `spool.commit` is handed a `None` expectation, and both
    // filesystems refuse that outright over any standing file (`jd-vfs`
    // real.rs, and the simulator alongside it) precisely because a file the
    // engine has never seen may be the only copy of it. Every content case
    // landed in the same place either way -- the refusal arm below adopts,
    // refreshes or stands down exactly as this gate does, one call later.
    //
    // It is removed because of what the comment above claims. A gate described
    // as the one that cannot be defeated by history must not borrow its
    // totality from a guard two crates away: stated here, it should be true
    // here. Nothing about behaviour changes.
    //
    // The state that provoked the question, so the next reader finds the answer
    // rather than the doubt: an upload that finishes against a file the user
    // has already saved over records the agreement with no fingerprint on
    // purpose, so the next scan re-hashes and sends the newer save. That is the
    // record at its least trustworthy, and it is covered -- here now, and in
    // `commit` all along.
    if env.vfs.fingerprint(&path)?.is_some() {
        let here = env.vfs.hash(&path)?;
        let agreed = entry.synced_content.as_ref().map(|c| c.sha256.as_str());
        if here != arrived.plain.sha256 && agreed != Some(here.as_str()) {
            // Neither what has just arrived nor what both sides last agreed on.
            // Whatever it is, nobody has seen it, and it is not this
            // operation's to overwrite: the scan meets it as a conflict, which
            // keeps both copies. The same three-way answer the refusal arm
            // below gives, asked before the write rather than after it.
            if let Some(fp) = env.vfs.fingerprint(&path)? {
                record_a_file_found_landing(env, &entry, &path, fp)?;
            }
            return Ok(OpOutcome::Overtaken(
                "the file standing here is not the one this download was decided against".into(),
            ));
        }
    }

    // The date its content was last changed, as the device that wrote it said,
    // so the file shows the same date here as everywhere else rather than the
    // moment it arrived. It goes on the spool, never on the path afterwards,
    // so the fingerprint the commit returns -- what the agreement below
    // records -- is the file with its date. One taken before the date went on
    // describes a file that is no longer there, and the next scan reads every
    // download as an edit (`SpoolFile::set_modified`).
    let modified = content_time(&item, file_key.as_ref());
    if let Some(at) = modified.as_deref().and_then(jd_proto::mtime::parse) {
        spool.set_modified(at);
    }

    // The guard: if the local file changed while this was in flight, the
    // decision that produced this download was made against something that no
    // longer exists, and overwriting would discard an edit nobody has seen.
    let fingerprint = match spool.commit(&path, entry.synced_fingerprint) {
        Ok(fp) => fp,
        // The user moved the folder while the bytes were in flight, after the
        // checks above found it where its record says (soak run 1536). The
        // next pass places the file where its folder now stands.
        Err(jd_vfs::VfsError::FolderMoved(_)) => {
            return Ok(OpOutcome::Overtaken(
                "the folder it belongs in moved while this downloaded; deciding again from where it stands".into(),
            ));
        }
        Err(jd_vfs::VfsError::AlreadyExists(blocked)) => {
            let blocked = Some(blocked);
            // The guard fired. It compares fingerprints, and a fingerprint
            // drifts for reasons that are not edits — an application that saves
            // by writing a temporary and renaming it over the original leaves
            // the same bytes behind a new inode and a new mtime.
            //
            // The scan reads that correctly, because it compares content, and
            // reports nothing changed. So the two disagree about what "changed"
            // means, and the disagreement does not resolve: the pass keeps
            // planning a download the guard keeps refusing, with no error and
            // nothing queued to show for it.
            //
            // Asking the question the guard was really asking — is there an
            // edit here nobody has seen? — settles it. If the bytes still match
            // the agreement then there is not, and the only thing wrong is a
            // stale fingerprint, which is recorded so the next attempt gets
            // past. If they do differ, the local edit is real and the scan will
            // meet it as a conflict on the next pass.
            // The refusal may not be about the target at all. A file standing
            // where one of this path's folders should be is reported by name,
            // and the file being written does not exist and cannot until
            // somebody moves that one. Reading it as an edit here sends it to
            // Overtaken, which drops the operation without touching the record
            // that asked for it -- so the next pass plans the same download,
            // and every pass after that.
            if let Some(blocker) = blocked.filter(|b| b != &path) {
                return Ok(OpOutcome::Retry(format!(
                    "{} cannot be written while {} is a file",
                    path.display(),
                    blocker.display(),
                )));
            }
            // The fingerprint is taken BEFORE the hash, and the order is
            // load-bearing rather than incidental. These are two instants, and
            // on a file the size a real application saves they are milliseconds
            // apart -- a user save landing between them is not exotic.
            //
            // Taken in this order, such a save leaves the fingerprint stale in
            // the safe direction: it describes the file as it was BEFORE the
            // save, so nothing here can conclude the two agree, and the next
            // scan re-hashes and meets the edit. Reversed, the hash would
            // describe the old bytes and the fingerprint the new file, and the
            // adopt below would bind them together as one fact -- the edit
            // recorded as already synced, and swallowed without a trace.
            //
            // No simulator can catch a reversal: its map is behind a lock, so
            // nothing can land between the two calls. This comment is the only
            // thing standing between that ordering and a tidy-looking refactor.
            let Some(fp) = env.vfs.fingerprint(&path)? else {
                return Ok(OpOutcome::Overtaken(
                    "the file changed here while it was downloading".into(),
                ));
            };
            let here = env.vfs.hash(&path)?;

            // Is the file already the one that just arrived? Then there is
            // nothing to write and nothing wrong — the bytes are here, and all
            // that is missing is the record saying so.
            //
            // This is the case `make_room` walks away from a few lines above:
            // it is handed the incoming hash, finds the same content already at
            // the path, and correctly leaves it alone rather than shoving a
            // file aside to replace it with itself. The commit then refuses,
            // because with no agreement there is no fingerprint to guard the
            // swap with, and the two decisions disagree.
            //
            // Reading that refusal as an unseen edit is what made it endless.
            // An entry that has never synced has NO agreed content, so the
            // comparison below could never once be true for one — the answer
            // was always "somebody edited this", always Overtaken, and
            // Overtaken drops the operation without touching the record that
            // asked for it. So the next pass planned the same download, and the
            // one after that. On the rig it was thirteen files at a time, on a
            // device with an empty queue, no error and no issue raised: the
            // bytes were already on the disk, byte for byte, and the engine
            // went on asking for them for the whole run.
            if here == arrived.plain.sha256 {
                let mut entry = entry.clone();
                entry.remote_content = Some(arrived.cipher.clone());
                entry.head_change_id = item
                    .get("head_change_id")
                    .and_then(Value::as_i64)
                    .unwrap_or(entry.head_change_id);
                entry.synced_remote_content = entry.is_encrypted.then(|| arrived.cipher.clone());
                agree(&mut entry, Some(arrived.plain), Some(fp));
                entry.synced_placement = Some(written_at.clone());
                // The file here may have a record of its own: saved at this
                // slot and never sent, waiting for this download. The same
                // bytes make it this download's own -- its own earlier
                // placement, or its own upload whose answer was lost -- and it
                // is handed over in the same step, never owned by both
                // (`specs/drive_file_ownership.md`, design 1b).
                let mut waiting: Vec<EntityId> = owners_here(env, &path, fp, true)?
                    .into_iter()
                    .filter(|o| o.id != entry.id && o.id.is_provisional() && o.synced_placement.is_none())
                    .map(|o| o.id)
                    .collect();
                // And a record the server has deleted whose file this is, here:
                // it is leaving, and what its trash would take is this
                // download's file now; forgotten, its queued trash goes with
                // it. Left owning it, its trash ran after this
                // in the same pass and took the only copy here, the next scan
                // read this file as deleted, and its delete went to the server
                // and to every device -- a file deleted and saved again with
                // the same bytes, lost (P4). Only at this path: on a volume
                // known by bytes alone, a deleted record's same bytes elsewhere
                // are its own file there.
                for o in owners_here(env, &path, fp, false)? {
                    if o.id != entry.id
                        && o.remote_deleted
                        && !waiting.contains(&o.id)
                        && matches!(local_path(env, &o)?, Placed::At(ref theirs) if *theirs == path)
                    {
                        waiting.push(o.id);
                    }
                }
                env.store.put_and_forget(&entry, &waiting)?;
                env.store.cache_hash(
                    fp,
                    &here,
                    Some(op.entity),
                    (env.now_ms)().saturating_mul(1_000_000),
                )?;
                return Ok(OpOutcome::Done);
            }

            // Still the bytes both sides last agreed on, so the only thing that
            // moved is the fingerprint — an application that saves by writing a
            // temporary and renaming it over the original leaves the same
            // content behind a new inode and a new mtime. Record the new
            // fingerprint so the next attempt gets past the guard.
            let agreed = entry.synced_content.as_ref().map(|c| c.sha256.as_str());
            if agreed == Some(here.as_str()) {
                let mut entry = entry.clone();
                entry.synced_fingerprint = Some(fp);
                // The rewrite is a new file: the same bytes, its own identity.
                entry.own_file = Some(fp.identity());
                env.store.put_entry(&entry)?;
                return Ok(OpOutcome::Retry(
                    "the file was rewritten with the same content".into(),
                ));
            }

            // Neither what arrived nor what was agreed: a real edit nobody has
            // seen. Recorded now, and the scan meets it as a conflict.
            record_a_file_found_landing(env, &entry, &path, fp)?;
            return Ok(OpOutcome::Overtaken(
                "the file changed here while it was downloading".into(),
            ));
        }
        Err(e) => return Err(e.into()),
    };

    env.store.cache_hash(
        fingerprint,
        &arrived.plain.sha256,
        Some(op.entity),
        (env.now_ms)().saturating_mul(1_000_000),
    )?;

    let mut entry = entry;
    entry.remote_content = Some(arrived.cipher.clone());
    entry.head_change_id = item
        .get("head_change_id")
        .and_then(Value::as_i64)
        .unwrap_or(entry.head_change_id);
    // Both sides of the agreement, in the domain each side speaks. For a
    // plaintext file they are the same thing and the second is left unset; for
    // an encrypted one, recording only the plaintext half would mean every
    // later pass compared the server's ciphertext hash against a plaintext one
    // and reported an edit that never happened.
    entry.synced_remote_content = entry.is_encrypted.then(|| arrived.cipher.clone());
    agree(&mut entry, Some(arrived.plain), Some(fingerprint));
    // The file standing for the record is this engine's work, laid just now.
    entry.downloaded_file = entry.own_file;
    entry.synced_placement = Some(written_at);
    entry.remote_modified_time = modified;
    env.store.put_entry(&entry)?;
    Ok(OpOutcome::Done)
}

/// When the content a download fetched was last changed, as the device that
/// uploaded it said: the export's `modified_time` for a plaintext file, and
/// the `mtime` sealed into the metadata for an encrypted one, whose time the
/// server is never told. Read from the same answer the bytes were fetched by,
/// so the date is the one that came with these bytes. `None` when nobody
/// said -- the browser's uploader declares none -- and the file keeps the
/// time it landed.
fn content_time(item: &Value, file_key: Option<&jd_crypto::drive::FileKey>) -> Option<String> {
    match file_key {
        None => item.get("modified_time").and_then(Value::as_str).map(str::to_string),
        Some(key) => {
            let blob = item.get("encrypted_metadata").and_then(Value::as_str)?;
            jd_crypto::drive::decrypt_metadata(blob, key).ok()?.mtime
        }
    }
}

/// The container hash sealed into an encrypted file's details, from the same
/// answer as the rest. The outer `None` is an answer whose details are missing
/// or do not open, which says nothing of the bytes; the inner one is details
/// that were sealed without a hash.
fn sealed_sha(item: &Value, key: &jd_crypto::drive::FileKey) -> Option<Option<String>> {
    let blob = item.get("encrypted_metadata").and_then(Value::as_str)?;
    let meta = jd_crypto::drive::decrypt_metadata(blob, key).ok()?;
    Some(meta.sha.map(|sha| sha.to_ascii_lowercase()))
}

fn upload(env: &ExecEnv, op: &Op, as_new: Option<Placement>) -> Result<OpOutcome, ExecError> {
    let Some(entry) = require_entry(env, op.entity)? else {
        return Ok(OpOutcome::Overtaken(
            "the entry is no longer tracked".into(),
        ));
    };
    // A new version of a file the server has since deleted. The op was planned
    // when the file was there; somebody trashed it while this upload was still
    // retrying, and the answer is no longer a version of anything.
    //
    // Sending it anyway is worse than useless. The bytes land against a row in
    // the trash, which nothing lists — so on this device the file appears to
    // come back, and on the device that deleted it nothing arrives at all,
    // because it dropped the tombstone once both sides agreed. The two never
    // speak about that file again and both report themselves settled. Chaos is
    // what makes it reachable: the upload has to still be retrying when the
    // delete lands, which a healthy network never leaves time for.
    //
    // Dropped rather than refused, because there IS a right answer and this op
    // cannot carry it: an edit beats a delete, so the next plan rescues these
    // bytes as a new file where the old one lived. Only reconcile can decide
    // that, and it never gets the chance while this op keeps succeeding.
    if as_new.is_none() && entry.remote_deleted {
        return Ok(OpOutcome::Overtaken(
            "the server deleted it while this upload was in flight".into(),
        ));
    }
    // A new version over a head this device has heard moved past what it
    // agreed: a peer's save landed while this one was queued (B10). Sent, it
    // would bury the peer's save under a version nobody was told about. Stood
    // down, the next round sees both sides changed and keeps both, one as a
    // conflicted copy. The one exception is a head this device sent itself, an
    // encrypted version whose answer was lost: that is this device's own
    // earlier save, so it becomes the agreement and this edit goes on top.
    //
    // And a head this device refused for good (`mark_unreadable`): nothing of
    // it is on this disk and nothing of it is asked for again, so there are no
    // two sides to keep here. The edit goes on top of it, and it stays in the
    // file's history.
    let written_off =
        as_new.is_none() && entry.is_encrypted && env.store.written_off_now()?.contains(&entry.id);
    let entry = if as_new.is_none()
        && !op.entity.is_provisional()
        && !written_off
        && crate::reconcile::server_moved_past_agreement(&entry)
    {
        let head = entry.remote_content.clone();
        match head.as_ref().map(|h| own_sent(env, &entry, &h.sha256)).transpose()?.flatten() {
            Some(plain) => {
                let landed = adopt_landed(entry, head.expect("matched"), plain);
                env.store.put_entry(&landed)?;
                landed
            }
            None => {
                return Ok(OpOutcome::Overtaken(
                    "the file changed on the server since this edit was decided; deciding again with both".into(),
                ))
            }
        }
    } else {
        entry
    };
    // A never-sent record whose file was set aside since this was planned:
    // its record says the aside now, and this upload was decided for the
    // place it left. It stands down and the next pass decides from where the
    // file stands (`specs/drive_file_ownership.md`, design 2). Sent anyway,
    // the bytes went up under the name planned for the place it left.
    if entry.id.is_provisional() && as_new.as_ref().is_some_and(|p| *p != entry.remote) {
        return Ok(OpOutcome::Overtaken(
            "the file was set aside since this upload was planned; deciding again from where it stands".into(),
        ));
    }
    // Where the bytes are on this computer.
    //
    // Three places are worth looking, and every one of them can be the stale
    // one, so this takes whichever actually has a file rather than trusting any
    // of them:
    //
    // - **The plan's placement**, when there is one. This is where the file
    //   really is in every case that produces one: a local creation names the
    //   path it was found at, and both rescue rules name where the user moved
    //   it to.
    // - **The agreed placement**, which is right for an ordinary upload and
    //   exactly wrong for a rescue — the rescue happens *because* the user
    //   moved the file, so the agreement points at the spot they moved it out
    //   of.
    // - **The server's placement**, for the mirror case: a rename that has
    //   already been applied here, where the agreement still names the old
    //   spelling and the file has been sitting under the new one all along.
    //
    // Looking in only one of them and giving up is not a slow path but an
    // endless one. Nothing is wrong, so nothing is reported; the operation is
    // called overtaken and dropped without touching the entry, and the next
    // pass plans the same upload against the same empty path. No error, no
    // queued work, no end — the client simply never goes quiet again.
    //
    // A placement another live entry already claims is skipped whatever it
    // holds. Those are that entry's bytes, and sending them up under this one's
    // identity would put a single file on the server twice — the expensive way
    // to be wrong, and invisible once done.
    //
    // Unless that entry is PARKED, which is the difference between recording a
    // placement and holding a file. An entry the device has told the user it
    // will not be materializing has no bytes at that path and never had; what
    // is sitting there belongs to whoever won the name. Counting its claim
    // anyway is a deadlock: this upload is skipped over every candidate, found
    // nowhere, called overtaken, and planned again on the very next pass, while
    // the parked entry waits for a change that a settled tree will never
    // produce. Neither one is failing, nothing is queued, no issue is raised,
    // and the device simply never goes quiet again.
    //
    // A vault is where this stops being hypothetical. The server enforces name
    // uniqueness on the stored title, and an encrypted file's title is an
    // opaque per-file identifier -- so two files in one vault folder whose REAL
    // names are both `slot-2.dat` are a state the server cannot even see, let
    // alone refuse. The client is the only thing that can tell, it parks one of
    // them, and before this the other could never upload again.
    //
    // A HELD source is the same distinction from the other side. Its bytes are
    // known to stand elsewhere -- inside a vault this device has no key for,
    // claimed there by an entry waiting for the key -- and its record keeps
    // the server's placement only so the copy the rest of the fleet can reach
    // is not trashed. Nothing of its is at that path. Counting its claim
    // vetoed every upload of a stranger the user saved under the old name:
    // minted by one scan, dropped here, minted again by the next, for ever.
    //
    // And a file held outside its vault whose own file no longer stands at
    // its agreed path -- waiting while a file carrying its identity stands
    // elsewhere (owner decision D1) -- holds nothing there either. A stranger
    // saved at that path is the user's new file and goes up as one.
    let mine = |p: &Placement| -> Result<bool, ExecError> {
        let all = env.store.every_entry()?;
        let mut held: std::collections::HashSet<EntityId> = all
            .iter()
            .filter(|c| c.id.is_provisional())
            .filter_map(|c| c.replaces)
            .collect();
        for e in &all {
            if e.local_placement() == p && crate::pass::held_and_away(env, e)? {
                held.insert(e.id);
            }
        }
        for e in all {
            if e.id != op.entity
                && !e.remote_deleted
                && e.id.entity_type == EntityType::File
                && !held.contains(&e.id)
                && e.local_placement() == p
                && crate::pass::holds_here(env, &e)?
            {
                return Ok(false);
            }
        }
        Ok(true)
    };
    // The record's own file, where the volume can say which file that is
    // (`specs/drive_file_identity.md`, T1-D). A candidate holding another
    // file is not this record's to send: a file swapped onto its path went up
    // as its next version, and the file itself stood elsewhere, minted new.
    let own = trusted_own_file(env, &entry);
    // Without births, a record never sent knows its file by the id it was
    // minted for, and the scan reads it so (`never_sent_own_id`). The upload
    // asks the same: sent by its path, a file a swap carried there went up as
    // this record, and the record whose file it was, seeing that copy at
    // home, took the file here as its edit (plain2 75204;
    // `specs/drive_file_ownership.md`, 2b).
    // Not on a volume whose ids are only positions: every id is 0 there, and
    // an id a record kept from before the volume was read that way names
    // nothing (it refused every upload, for ever).
    let own_id = own
        .is_none()
        .then(|| never_sent_own_id(&entry))
        .flatten()
        .filter(|_| !env.vfs.personality().positional_file_ids);
    let mut not_its_own = false;
    let mut vetoed = false;
    let mut found = None;
    let mut found_at: Option<Placement> = None;
    let candidates = [
        as_new.clone(),
        Some(entry.local_placement().clone()),
        Some(entry.remote.clone()),
    ];
    let mut unplaced = None;
    for candidate in candidates.iter().flatten() {
        if !mine(candidate)? {
            vetoed = true;
            continue;
        }
        match path_for(env, candidate)? {
            // Opened once, and everything from here reads that handle: the
            // identity checked, the bytes hashed and the bytes sent are one
            // file's whatever the path holds by the time they are read.
            Placed::At(path) => {
                if let Some((reader, fp)) = env.vfs.open_file(&path)? {
                    if own.is_some_and(|own| fp.identity() != own) || own_id.is_some_and(|id| fp.file_id != id) {
                        not_its_own = true;
                        continue;
                    }
                    found = Some((path, fp, reader));
                    found_at = Some(candidate.clone());
                    break;
                }
            }
            // Remembered rather than returned. An unplaceable candidate is not
            // the answer while another candidate may still have the file, and
            // the reason only matters if none of them do.
            Placed::Not(why) => unplaced = unplaced.or(Some(why)),
        }
    }
    // None of the paths the record names holds it, but its own file stands
    // somewhere else on this disk, known by identity: the user moved it and
    // the move has not landed here (the server's name for it may be one this
    // disk cannot hold, and its move refused). Its edit is still work only
    // this disk has, so it goes up from where it stands; the placement agreed
    // stays the old one, the move still owed. Not found, the upload stood
    // down every pass while the park waited for it (B3b). Only where nothing
    // stands at any of those paths: a stranger at one is the next scan's to
    // decide, as above.
    if found.is_none() && !not_its_own && !vetoed {
        if let Some(own) = own {
            if let Some(stands) = where_file_stands(env, own)? {
                if let Some((reader, fp)) = env.vfs.open_file(&stands)? {
                    if fp.identity() == own {
                        found = Some((stands, fp, reader));
                        found_at = entry.synced_placement.clone();
                    }
                }
            }
        }
    }
    let Some((mut path, fingerprint, mut reader)) = found else {
        if let Some(why) = unplaced {
            return Ok(why.outcome());
        }
        // Its own file stands somewhere this op does not name: the next scan
        // finds it there, by its identity, and decides from that.
        if not_its_own {
            return Ok(OpOutcome::Overtaken(
                "the file at this path is another file; deciding again from what is there now".into(),
            ));
        }
        // Every candidate was refused because another entry already holds the
        // name -- which means the file is still HERE. Deleting the identity now
        // would say the opposite, and the next scan would find the same
        // untracked file, mint another identity, and arrive back here, for ever.
        //
        // The entry is left alone instead, so that naming -- which is what
        // decides who gets a contested name -- sees it on the next pass and
        // parks the loser visibly. A provisional is minted AFTER naming has run
        // for its pass, so surviving one pass is the only way it can ever be
        // judged.
        //
        // Deliberately silent. Naming raises the `unsyncable` issue when it
        // parks, and that is the only issue kind a pass withdraws again once the
        // state ends. An issue raised from here would describe a state that
        // resolves a pass later and would then sit in the user's list for ever,
        // clearable only by hand -- exactly what the dismissal block at the top
        // of a pass exists to prevent.
        if vetoed {
            return Ok(OpOutcome::Overtaken(
                "another file already holds this name".into(),
            ));
        }
        // A provisional entry exists for exactly one reason: a file was found on
        // this disk that nothing was tracking. It has no server side, so nothing
        // will ever arrive to resolve it — and with no file of its own left
        // anywhere, there is nothing it can ever be about. Keeping it means
        // planning this upload again on every pass, forever, over a file that is
        // gone or was never ours.
        //
        // Letting it go is safe in the direction that matters: if a file for it
        // does turn up, the next scan finds it as something new and uploads it,
        // which costs a transfer and loses nothing.
        // Unless it knows its own file: then the file may simply have moved,
        // and forgetting the record here is how a file saved in a vault and
        // carried out of it was minted again as a new plain one and sent in
        // the clear. The next scan finds it by its identity wherever it is --
        // on a disk without births, by the id it was minted for -- or reads it
        // gone and forgets the record then (`specs/drive_file_ownership.md`).
        if op.entity.is_provisional() && entry.own_file.is_some() {
            return Ok(OpOutcome::Overtaken(
                "the file is not where this upload looked; deciding again from what is there now".into(),
            ));
        }
        if op.entity.is_provisional() {
            env.store.delete_entry(op.entity)?;
            return Ok(OpOutcome::Overtaken(
                "nothing here to upload, and nothing on the server waiting for it".into(),
            ));
        }
        return Ok(OpOutcome::Overtaken(
            "the file is no longer on this computer".into(),
        ));
    };

    let sha = match env
        .store
        .cached_hash(fingerprint, env.vfs.personality().mtime_granularity_ns)?
    {
        Some(s) => s,
        None => {
            let s = hash_of(&mut *reader)?;
            env.store.cache_hash(
                fingerprint,
                &s,
                Some(op.entity),
                (env.now_ms)().saturating_mul(1_000_000),
            )?;
            s
        }
    };

    // On a volume that cannot say which file is which, what is sent must be
    // the file the plan was made from: the bytes the scan that planned this
    // saw (`last_seen_sha`). A swap between that scan and this upload put
    // another file here, and its bytes went up as this record's version, or
    // under its name (kill2 75100, 75122; rule U,
    // `specs/drive_weak_volume_identity.md`). A file edited since is not
    // sent either; the next scan reads it as it stands.
    if !env.vfs.personality().stable_file_identity
        && entry.last_seen_sha.as_deref().is_some_and(|planned| planned != sha)
    {
        return Ok(OpOutcome::Overtaken(
            "the file here is not the one this upload was planned from; deciding again from what is there now".into(),
        ));
    }

    // An encrypted version the server already holds, agreed: this device's own
    // landed save (adopted above) of exactly these bytes. Encrypting them again
    // would only mint a version of the same file.
    if entry.is_encrypted
        && as_new.is_none()
        && !op.entity.is_provisional()
        && !crate::reconcile::server_moved_past_agreement(&entry)
        && entry.synced_content.as_ref().is_some_and(|c| c.sha256 == sha)
    {
        let mut agreed = entry.clone();
        let content = ContentId { sha256: sha.clone(), size: fingerprint.size };
        agree(&mut agreed, Some(content), Some(fingerprint));
        env.store.put_entry(&agreed)?;
        env.store.forget_sent_ciphers(agreed.id.server_id)?;
        return Ok(OpOutcome::Done);
    }

    // Name and destination folder come from the same decision, because the name
    // was chosen for that folder and means nothing anywhere else. A rescue name
    // is picked to be free among the siblings the file is landing beside; using
    // it in a different folder asks the server for a name that folder may well
    // already have, and `name_taken` sends the whole thing back to the planner,
    // which re-derives the identical plan from an unchanged tree. That is a
    // client that never goes quiet again, with nothing queued and nothing
    // wrong — the sweep had it as a rescue aimed at a subfolder being posted to
    // the drive root, where a file of that name already sat.
    //
    // The entry answers instead when the plan named a folder that did not exist
    // on the server yet: the plan was written against a provisional id and the
    // folder has since acquired a real one, which the entry already knows.
    let planned_parent = as_new
        .as_ref()
        .map(|p| p.parent)
        .filter(|p| !p.is_some_and(|id| id < 0));
    let placement = Placement {
        name: as_new
            .as_ref()
            .map(|p| p.name.clone())
            .unwrap_or_else(|| entry.remote.name.clone()),
        parent: planned_parent.unwrap_or(entry.remote.parent),
    };
    // A folder with no server id yet was answered before this op was in
    // flight (`readiness`).
    if let Some(not_sent) = sends_a_provisional_folder(placement.parent) {
        return Ok(not_sent);
    }
    // A new entry, or a new version of the one we already have. The old id is
    // only usable when the server still has it — which is exactly what
    // `UploadAsNew` exists to say it does not.
    let file_id = if as_new.is_some() || op.entity.is_provisional() {
        None
    } else {
        Some(op.entity.server_id)
    };
    // When the content being sent was last changed, as this disk says: the
    // date every other device puts on its copy. Read off the handle the bytes
    // are sent from, so it is those bytes' date. A rename or a move sends no
    // content and so never comes here: it keeps the date the content had.
    let modified = jd_proto::mtime::declared(fingerprint.mtime_ns, (env.now_ms)().saturating_mul(1_000_000));

    let mut params = UploadParams {
        name: placement.name.clone(),
        folder_id: placement.parent,
        file_id,
        size_bytes: fingerprint.size,
        sha256: sha.clone(),
        mime_type: None,
        // Journaled before the first byte went out, and scoped per attempt at
        // the point of use: an upload cannot be resumed across attempts, so the
        // completion of each one is its own request. A lost completion answer
        // is kept from producing a second copy by dedup at init, which matches
        // the retry on content hash.
        idempotency_key: Some(key_base(op)),
        encrypted_metadata: None,
        wrapped_file_keys: Vec::new(),
        modified_time: modified.clone(),
        // What this version was based on: the head this device last agreed,
        // as the server named it (ciphertext, for an encrypted file). Without
        // it a version replaces whatever the head holds (B10).
        // A version refused here for good is the head the edit goes on top of:
        // it was never agreed, and nothing of it is on this disk.
        base_sha256: file_id.and_then(|_| {
            if entry.is_encrypted && written_off {
                entry.remote_content.as_ref()
            } else if entry.is_encrypted {
                entry.synced_remote_content.as_ref()
            } else {
                entry.synced_content.as_ref()
            }
            .map(|c| c.sha256.clone())
        }),
        base_metadata_sha256: None,
    };

    // A plaintext version is written down before it is sent, as an encrypted
    // one is below: a version that lands while its answer is lost is then
    // known for this device's own when its head comes back, and an edit made
    // since goes on top of it rather than meeting it as a stranger (B10).
    if let (Some(id), false) = (file_id, entry.is_encrypted) {
        let plain = ContentId { sha256: sha.clone(), size: fingerprint.size };
        env.store.note_sent_cipher(id, &sha, &plain, (env.now_ms)() as i64)?;
    }

    // Encrypted uploads send ciphertext from a scratch file rather than the
    // file itself. Everything the server is told changes with it: the name
    // becomes a placeholder, the size becomes the ciphertext's, and the hash
    // goes away entirely — a plaintext hash would let the server's dedup
    // short-circuit match this file against somebody else's, and it never
    // matches anyway. The date goes inside the metadata with the real name: a
    // plaintext time beside ciphertext tells the server when the file was
    // last worked on, and the server refuses one.
    let mut ciphertext = None;
    if entry.is_encrypted {
        match encrypt_for_upload(
            env,
            &entry,
            &mut *reader,
            &placement.name,
            fingerprint.size,
            file_id,
            modified.clone(),
        )? {
            Ok(packed) => {
                params.name = format!("enc-{}", packed.content_id);
                params.size_bytes = packed.cipher_size;
                // The CIPHERTEXT's hash, not the plaintext's. See `Packed`.
                params.sha256 = packed.cipher_sha256.clone();
                // What the server holds is ciphertext, and so is its type;
                // the real one is in the metadata.
                params.mime_type = Some("application/octet-stream".into());
                params.modified_time = None;
                params.encrypted_metadata = Some(packed.metadata);
                params.wrapped_file_keys = packed.wrapped_file_keys;
                params.base_metadata_sha256 = packed.base_metadata;
                // Written down before a byte goes: the only way a version that
                // lands while its answer is lost is known for this device's own
                // afterwards, every attempt being encrypted afresh.
                if let Some(id) = file_id {
                    let plain = ContentId { sha256: sha.clone(), size: fingerprint.size };
                    env.store.note_sent_cipher(id, &packed.cipher_sha256, &plain, (env.now_ms)() as i64)?;
                }
                ciphertext = Some(packed.bytes);
                // Carried forward whatever happens next: a re-keyed entry that
                // forgot its content id could not encrypt its own next version.
                let mut with_id = entry.clone();
                with_id.content_id = Some(packed.content_id.clone());
                env.store.put_entry(&with_id)?;
            }
            Err(why) => return Ok(why),
        }
    }

    // Land beside an occupant rather than ask for its name for ever.
    //
    // The same refusal a folder create can meet, for the same reason and with
    // the same answer: the rival is a live file on the server this device has
    // never been told about, so nothing in the store can see it and no amount
    // of re-planning learns anything new. Read strictly, the refusal leaves the
    // entry `pending_upload`, the operation is minted and dropped on every pass,
    // and the device never goes quiet -- with the tree correct and the audit
    // green throughout, because only the bookkeeping is stuck. Soak rig run 302
    // is exactly that, against the real platform.
    //
    // The server settles on the conflict name and this disk keeps the original,
    // which is what the folder path does. That asymmetry is transient: when the
    // occupant syncs down, the ordinary conflict-copy machinery moves the local
    // file aside, and both sides end where the tracked same-name race already
    // ends.
    //
    // Encrypted files never reach this. Their server name is `enc-{content id}`,
    // which nothing else can be holding.
    let mut attempt = 0u32;
    let outcome = loop {
        let sent = match &mut ciphertext {
            Some(reader) => {
                let mut source = Source(&mut **reader);
                env.api.upload(&params, &mut Heeding { inner: &mut source, stand_down: env.stand_down })
            }
            None => {
                reader.seek(std::io::SeekFrom::Start(0))?;
                let mut source = Source(&mut *reader);
                env.api.upload(&params, &mut Heeding { inner: &mut source, stand_down: env.stand_down })
            }
        };
        // Whether a holder of these very bytes is a file this device already
        // has, with its own file standing here (`holds_its_own_copy_here`).
        // Asked once, of the answer, before the arms below read it.
        let own_copy = match &sent {
            Err(e) => e
                .name_holder()
                .filter(|h| h.entity_type == "file" && h.sha256.as_deref() == Some(params.sha256.as_str()))
                .map(|h| holds_its_own_copy_here(env, h.id, &path)),
            Ok(_) => None,
        };
        match sent {
            Ok(out) => break out,
            // The server holds a head this version was not based on (B10), or
            // for an encrypted file a name rewritten since. Either it is this
            // device's own version, landed while its answer was lost -- it
            // finishes as landed, from the server's description of the file --
            // or it is somebody else's, and the edit stands down: the next
            // round sees both sides changed and keeps both, one as a
            // conflicted copy, told in the issues panel.
            Err(e) if file_id.is_some() && (e.head_moved() || (entry.is_encrypted && e.moved_since())) => {
                let own = match e.refused_head() {
                    Some((head, _)) => own_sent(env, &entry, &head)?.map(|plain| (head, plain)),
                    None => None,
                };
                if let Some((head, plain)) = own {
                    // These very bytes: this upload landed, its answer lost.
                    if plain.sha256 == sha && e.head_moved() {
                        let Some(file) = stat(env, op.entity, false)? else {
                            return Ok(OpOutcome::Overtaken("the server no longer has it".into()));
                        };
                        break jd_proto::UploadOutcome { deduped: false, file };
                    }
                    // An earlier save of this device's: it becomes the
                    // agreement, and the next round sends this edit on top.
                    let size = e.refused_head_size().unwrap_or(0);
                    let landed = adopt_landed(entry.clone(), ContentId { sha256: head, size }, plain);
                    env.store.put_entry(&landed)?;
                    return Ok(OpOutcome::Overtaken(
                        "an earlier save of this device's had landed; sending this edit on top of it".into(),
                    ));
                }
                // The head as the server stands, taken as the change feed would
                // have given it, so the next round plans from it at once rather
                // than sending this edit again until the feed catches up.
                if let Some((head, change_id)) = e.refused_head() {
                    if let Some(mut known) = env.store.get_entry(op.entity)? {
                        let size = e.refused_head_size().or(known.remote_content.as_ref().map(|c| c.size)).unwrap_or(0);
                        known.remote_content = Some(ContentId { sha256: head, size });
                        known.head_change_id = known.head_change_id.max(change_id);
                        env.store.put_entry(&known)?;
                    }
                }
                return Ok(OpOutcome::Overtaken(
                    "the file changed on the server since this edit was decided; deciding again with both".into(),
                ));
            }
            // Asked to stand down between two chunks. The upload the server
            // opened for this attempt is abandoned with it, as a kill there
            // would abandon it, and the op goes back on the queue (`run_one`):
            // an upload never resumes across attempts, so the next run starts
            // again at init and finishes under its own key.
            Err(e) if stood_down(&e) => return Err(ExecError::StoodDown),
            // A name this device can account for is not a name to step around:
            // the holder is on its way somewhere else and the refusal lifts by
            // itself. Renaming around it would hand the user a conflict name,
            // on every device, permanently, for a collision that was about to
            // clear.
            //
            // Gated on `may_be_about_the_name`, so a server answering in prose
            // alone still reaches it. The evidence here is entirely LOCAL -- a
            // tracked live sibling under that name with a server-side rename
            // this device still owes -- so it holds whatever the refusal turns
            // out to have been about, and it clears itself: once the owed
            // rename is Done, Withdrawn or Overtaken it leaves the queue, the
            // predicate goes false, and the next attempt meets the real
            // refusal.
            Err(e)
                if may_be_about_the_name(env, &e)
                    && held_by_a_rename_this_device_owes(env, op.entity, &params.name, params.folder_id)? =>
            {
                return waits_after_a_refusal(env, op, "the name is spoken for by something this device is renaming");
            }
            // The server already holds OUR bytes under that name. This is not a
            // contested name at all: it is a lost record, and the repair is to
            // take the server's entity as ours rather than mint a conflict copy
            // of a file the user never conflicted over.
            //
            // Soak rig run 302 is this case and only this case — seven entries
            // stuck `pending_upload` while `audited-green` passed, because the
            // disk and the server already agreed and only the bookkeeping had
            // been lost. Landing beside there would have manufactured seven
            // duplicates on the rig's one confirmed real-platform failure.
            //
            // Keyed on hash equality, never on name equality, and only when the
            // holder is a FILE — a folder holding the name is a kind mismatch
            // and adoption means nothing. A holder with no hash is no evidence
            // and must not compare equal to anything.
            //
            // Two byte-identical files at one placement are the same file for
            // every purpose a user has. If the identities really did differ they
            // diverge later and the ordinary conflict machinery catches it then,
            // so adopting cannot lose data — while landing beside on identical
            // content manufactures a visible duplicate out of nothing.
            //
            // Unless the holder is a file this device already has, with its own
            // file standing here (`takes_the_uploaded_file` says no). That is no
            // lost record: the server's entity is accounted for, and the bytes
            // this upload holds are a second copy of it, standing elsewhere --
            // the device met its own upload as a stranger while the answer was
            // lost, and downloaded it. Folded in, the copy kept no record, was
            // found again as new, walked the same conflict names to the same
            // holder and was folded in again, every pass, while the record
            // parked at the name it stood on never came back (plat3 75417). A
            // second copy is a file of its own, and it lands beside.
            //
            // A record or a disk that cannot be read here answers neither way,
            // and the upload waits to ask again. Read as no, a sharing
            // violation on the holder's file folded a genuine second copy into
            // it, and the copy was left with no record.
            Err(_) if matches!(own_copy, Some(Err(_))) => {
                let why = own_copy.as_ref().and_then(|r| r.as_ref().err()).expect("just matched");
                return waits_after_a_refusal(
                    env,
                    op,
                    &format!("could not tell whether the file holding the name is a copy this device already has: {why}"),
                );
            }
            Err(ref e) if matches!(own_copy, Some(Ok(false))) => {
                let holder = e.name_holder().expect("just matched");
                let target = EntityId {
                    entity_type: EntityType::File,
                    server_id: holder.id,
                };
                let mut feed_row = None;
                if let Some(real) = env.store.get_entry(target)? {
                    // A record the change feed named, with nothing of it on
                    // this disk, is this upload learned twice: the upload's
                    // record becomes it below, agreement and all. Folded in, it
                    // kept no agreement, the feed's download laid a second copy
                    // beside the user's file, and that file went up again as a
                    // new one (B4).
                    let feed_learned = real.synced_placement.is_none()
                        && real.stand_in.is_none()
                        && !real.remote_deleted
                        && real.own_file.is_none();
                    if !feed_learned {
                        // Both records exist here; folding them is the whole
                        // repair. The real one takes the uploaded file: the arm
                        // is entered only when it can (`holds_its_own_copy_here`
                        // said no).
                        env.store.merge_file(entry.id, target, true)?;
                        return Ok(OpOutcome::Done);
                    }
                    // Nothing is lost with the feed's row: its date and change
                    // id are carried into the adoption below.
                    env.store.delete_entry(target)?;
                    feed_row = Some(real);
                }
                let mut adopted = entry.clone();
                env.store.rekey_entry(entry.id, target)?;
                adopted.id = target;
                // The server's exact spelling, which an insensitive match can
                // make different from the name we asked for.
                adopted.remote = Placement {
                    parent: placement.parent,
                    name: holder.name.clone(),
                };
                adopted.synced_placement = Some(adopted.remote.clone());
                adopted.synced_content = Some(ContentId {
                    sha256: params.sha256.clone(),
                    size: fingerprint.size,
                });
                adopted.synced_fingerprint = Some(fingerprint);
                adopted.own_file = Some(fingerprint.identity());
                adopted.status = LocalStatus::Synced;
                // The server's side as of now. Its bytes are this upload's:
                // that is what the server's answer just matched, and the
                // answer is fresher than anything the feed said this pass.
                // The date and change id are the feed row's, where it named
                // the file. Left empty, the record agreed on bytes the server
                // held without knowing the server held them, so the download
                // the feed had planned ran and landed over the user's own
                // file with the same bytes (`already_holds_the_head` asks
                // both sides; B5).
                adopted.remote_content = adopted.synced_content.clone();
                if let Some(row) = feed_row {
                    adopted.remote_modified_time = row.remote_modified_time;
                    adopted.head_change_id = row.head_change_id;
                }
                // The holder of a name is a live file, whatever the record it
                // is taken as believed of the file it was (above).
                adopted.remote_deleted = false;
                // The disk has to follow here as well, and the crash window is
                // why. An upload that lands beside under a conflict name and
                // dies before its rename comes back through recovery: the
                // original name is still refused, the same conflict name is
                // minted again (the generator is deterministic and the counter
                // restarts), and it is now held by our OWN crashed upload — so
                // the hashes match and adoption fires. Returning here without
                // the rename would leave the record on the conflict name and
                // the disk on the original: the very gap this change exists to
                // close, reproduced by its own recovery.
                let settled_at = follow_the_server_name(
                    env,
                    adopted.id,
                    &path,
                    &adopted.remote,
                    &placement.name,
                    &params.sha256,
                )?;
                // Deliberately NOT re-fingerprinted here. A rename carries size,
                // mtime and file id across unchanged, so a re-read can only
                // return the fingerprint already recorded above — or, if the
                // user edited the file while the upload was in flight, the
                // POST-EDIT one. Recording that would be the worst outcome
                // available: adoption matched on the old hash, so the agreed
                // content is the old bytes while the agreed fingerprint is the
                // new ones, and the next scan sees a fingerprint that matches
                // the disk and skips hashing it. The edit would never be sent,
                // and both sides would report themselves settled while the
                // contents differed.
                //
                // A fingerprint is only ever permission to SKIP a hash. Leaving
                // the pre-upload one is the safe direction: it stops matching
                // the moment the file changes, the next scan re-hashes, and the
                // edit goes up.
                let _ = settled_at;
                env.store.put_entry(&adopted)?;
                return Ok(OpOutcome::Done);
            }
            Err(e) if e.name_taken() && !entry.is_encrypted && attempt < 1000 => {
                attempt += 1;
                params.name = (env.conflict_name)(&placement.name, attempt);
                // A fresh key per name, for the reason the folder create gives:
                // a key is a promise that the request behind it does not change.
                params.idempotency_key =
                    Some(format!("{}-n{attempt}", key_base(op)));
            }
            // A refusal that would not say why. Read strictly this arm does not
            // exist, and a server answering in prose alone leaves the upload
            // undone and the identical one planned again on every pass -- no
            // growing queue and no issue, only a device that never goes quiet.
            // Sweep seed 93128 is that; `move_remote` was widened for its twin,
            // seed 90664, and this path was left behind.
            //
            // Capped hard, and far below the marked cap, for the reason the
            // folder create gives: a refusal that really is about something
            // else would otherwise cost a thousand attempts a pass against a
            // server that was never going to take any of them -- and here each
            // attempt can be a full re-upload of the body.
            //
            // What this arm cannot do is tell a taken name from OUR OWN BYTES
            // already on the server under it. The marked path adopts those
            // (above), but adoption needs the holder the marker carries, so
            // under a silent server it is unreachable and this arm lands beside
            // instead -- leaving the user two identical copies. Both sides
            // converge and nothing is lost, which is why it is preferred to the
            // forever-loop, but it is a real cost and the cap of two is what
            // bounds it.
            Err(e) if refused_without_saying_why(env, &e) && !entry.is_encrypted && attempt < 2 => {
                // Only where the name is held. A refusal that would not say
                // why may be about anything, and stepping aside "succeeds"
                // whatever it was about: refused for its bytes, a new file went
                // up again as a conflicted copy of itself, beside nothing
                // (B-IR). The server's own listing of the folder settles it --
                // one call, made only on this silent path, and only for the
                // name the file asked for.
                if attempt == 0 && !the_server_lists(env, placement.parent, &placement.name)? {
                    return Err(e.into());
                }
                // A conflict name this device already knows the server holds
                // is no attempt at all: it earns the same refusal, and with a
                // cap of two a folder already holding the first two such names
                // was never left (hostile2 74400 on a stick). Skipped, the two
                // attempts are spent on names that may be free.
                let taken = names_the_server_has(env, placement.parent)?;
                attempt += 1;
                let mut n = attempt;
                loop {
                    let candidate = (env.conflict_name)(&placement.name, n);
                    if !taken.iter().any(|t| *t == candidate) || n > attempt + 1000 {
                        params.name = candidate;
                        break;
                    }
                    n += 1;
                }
                params.idempotency_key =
                    Some(format!("{}-n{attempt}-{}", key_base(op), n));
            }
            Err(e) => return Err(e.into()),
        }
    };
    drop(ciphertext);
    drop(reader);

    // The disk has to follow the server across a land-beside.
    //
    // Left alone, the local file keeps the name the occupant now holds while the
    // entry claims the conflict name the server settled on — and the next scan
    // reads that gap as a user rename and pushes `move_remote` onto the
    // occupant's name, refused, dropped, re-derived, for ever. A second loop
    // exactly like the one this whole branch exists to end.
    //
    // The occupant syncing down would move the local file aside by itself, and
    // where that happens this rename is a no-op the machinery repeats
    // harmlessly. But the case that produced the defect is the one where it
    // never does: the device's record of the occupant is gone and its cursor is
    // past it, so nothing brings the rival down and nothing displaces our copy.
    // Doing it here does not depend on the rival ever arriving.
    if attempt > 0 {
        let kept = Placement {
            parent: placement.parent,
            name: params.name.clone(),
        };
        path = follow_the_server_name(
            env,
            entry.id,
            &path,
            &kept,
            &placement.name,
            &params.sha256,
        )?;
    }

    let file = outcome.file;
    let new_id = file
        .get("id")
        .and_then(Value::as_i64)
        .ok_or_else(|| ExecError::Contract("upload result has no file id".into()))?;

    // The file may have been edited while it was going up. The bytes on the
    // server are still a real version of it, so nothing is wrong — but calling
    // this the agreed state would mean the newer content never gets sent.
    let settled = env.vfs.fingerprint(&path)?.filter(|fp| *fp == fingerprint);
    // Without ids a fingerprint is size and a two-second time, which a
    // same-sized file swapped in while this went up matches: agreed only when
    // the bytes here are still the ones sent.
    let settled = match settled {
        Some(_) if !env.vfs.personality().stable_file_identity => {
            settled.filter(|_| env.vfs.hash(&path).is_ok_and(|now| now == sha))
        }
        other => other,
    };

    let mut entry = entry;
    let target = EntityId {
        entity_type: EntityType::File,
        server_id: new_id,
    };
    if target != entry.id {
        // The same collision a folder create can hit, for the same reason: the
        // upload landed, the answer was lost, and an index walk has since taken
        // the file up under its real id. The bytes are on the server either
        // way, so this is done — what is left is two records of one file, and
        // folding them is the whole repair.
        if let Some(real) = env.store.get_entry(target)? {
            let hand_over = takes_the_uploaded_file(env, &real, &path)?;
            // A record the change feed named before this answer came back,
            // with nothing of it on this disk: no agreement, no stand-in. It
            // is this upload, learned twice. The upload's own record becomes
            // it and the agreement is written below, as for any upload.
            // Folded in instead, the server's record kept no agreement, read
            // as never downloaded, and the download the feed had planned laid
            // a second copy beside the user's file -- which, recordless, went
            // up again as a new file (B4).
            let feed_learned = hand_over
                && real.synced_placement.is_none()
                && real.stand_in.is_none()
                && !real.remote_deleted
                && real.own_file.is_none();
            if !feed_learned {
                env.store.merge_file(entry.id, target, hand_over)?;
                return Ok(OpOutcome::Done);
            }
            // Nothing is lost with the feed's row: the completion's `file`
            // describes the entity as of now, and `apply_export` below writes
            // it, so a head newer than this upload (a peer's edit in the
            // window) comes back as an ordinary pending download.
            env.store.delete_entry(target)?;
        }
        env.store.rekey_entry(entry.id, target)?;
        entry.id = target;
    }
    // No replayed-snapshot guard here, unlike a create or a move, and the
    // reason is in the upload protocol itself: the completion's idempotency key
    // carries the token a FRESH init produced, so a retry never replays an
    // older answer. What stops a lost completion from making a second copy is
    // dedup at init, which short-circuits to the file the server already has
    // and describes it as of now.
    let was_encrypted = entry.is_encrypted;
    let content_id = entry.content_id.clone();
    apply_export(&mut entry, &file);
    // `apply_export` speaks the server's language, and for an encrypted file
    // that language says the name is `enc-…`. The name this device just sent up
    // inside the metadata blob is the real one, and it is the one every later
    // pass has to resolve against.
    if was_encrypted {
        entry.remote.name = placement.name.clone();
        entry.content_id = entry.content_id.clone().or(content_id);
        entry.synced_remote_content = entry.remote_content.clone();
        entry.remote_modified_time = modified;
    }
    let content = ContentId {
        sha256: sha.clone(),
        size: fingerprint.size,
    };
    // A new version read from the record's own agreed placement while the
    // server names another keeps that placement. The move between the two is
    // still owed -- `make_room` has just had the record follow its file aside,
    // or the server renamed it and the rename has not run here yet -- and
    // agreeing on the server's placement would erase it: the file stays where
    // it is, the record says it is at the server's name, and the next scan
    // reads whatever stands there as this record's edit (the reset's T1,
    // held-out 75239). Only then: an ordinary upload agrees in full.
    let owed_move = if as_new.is_none()
        && found_at.as_ref() == entry.synced_placement.as_ref()
        && entry.synced_placement.as_ref() != Some(&entry.remote)
    {
        entry.synced_placement.clone()
    } else {
        None
    };
    match settled {
        Some(fp) => {
            agree(&mut entry, Some(content), Some(fp));
            // The inode-to-entity link, written as the download writes it.
            // The scan cached this file's hash first, with no entity to name,
            // and the cached branch above never wrote one -- so a file this
            // device WROTE was never linked to its entity, and
            // `entity_for_file_id` answered "never seen it" for every such
            // file: the rescue then carried a locally written file the server
            // already held out of a folder being trashed, and `plaintext_
            // source_of` read one moved into a keyless vault as unseen. The
            // completion is the one place that knows both the inode and the
            // entity. The plaintext hash, for a sealed upload as for a plain
            // one: the link is about the file on this disk.
            env.store.cache_hash(fp, &sha, Some(entry.id), (env.now_ms)().saturating_mul(1_000_000))?;
        }
        None => {
            // The file moved on while its bytes were going up. What the server
            // took is still a real version of it, and this device is what sent
            // it, so there IS an agreement to record — about the content, and
            // emphatically not about the file now on the disk.
            //
            // Leaving the fingerprint off is what keeps those two apart. The
            // fingerprint is only ever a licence to skip reading the file, so
            // an entry without one is re-hashed by the next scan, which finds
            // bytes that differ from the agreed hash and sends them. Nothing
            // newer is lost by calling this agreed.
            //
            // Recording nothing at all was the alternative, and it is how an
            // entry goes invisible. `known_local` offers the scanner only
            // entries with an agreed placement, so one without a placement has
            // no path to be looked for at — and the file sitting on the disk
            // then belongs to nothing the engine knows. Every pass reads it as
            // a brand-new file, mints an identity, uploads it, and folds the
            // result back into this entry, which is never repaired, so the
            // pass after does the same. The rig had it as a device that stayed
            // busy for a whole run against a tree that already matched the
            // server: nothing queued, nothing wrong, never quiet.
            agree(&mut entry, Some(content), None);
            entry.synced_fingerprint = None;
        }
    }
    if owed_move.is_some() {
        entry.synced_placement = owed_move;
    }
    env.store.put_entry(&entry)?;
    // Agreed: nothing sent before this can come back as a head to recognize.
    env.store.forget_sent_ciphers(entry.id.server_id)?;
    Ok(OpOutcome::Done)
}

/// What `head` holds, when it is a version this device sent itself -- landed,
/// its answer lost. `None` for anybody else's. For a plaintext file the two are
/// the same content; for an encrypted one, the plaintext the ciphertext holds.
fn own_sent(env: &ExecEnv, entry: &Entry, head: &str) -> Result<Option<ContentId>, ExecError> {
    Ok(env.store.sent_cipher(entry.id.server_id, head)?)
}

/// Take a landed version of this device's own as the agreement: the server
/// holds `head`, which is `plain` (the same content, for a plaintext file). The fingerprint is left as it was, so the
/// next scan still compares the disk against what was agreed.
fn adopt_landed(mut entry: Entry, head: ContentId, plain: ContentId) -> Entry {
    let head = match &entry.remote_content {
        Some(known) if known.sha256 == head.sha256 => known.clone(),
        _ => head,
    };
    entry.remote_content = Some(head.clone());
    if entry.is_encrypted {
        entry.synced_remote_content = Some(head);
    }
    entry.synced_content = Some(plain);
    entry
}

/// Re-encrypt an encrypted file's metadata under a new name.
///
/// The current blob is fetched rather than reconstructed, and that is the whole
/// care in this function. It carries the mime type, the size, the thumbnail flag
/// and the modification time as well as the name — and another device may have
/// changed any of them since this one last looked. Building a fresh blob from
/// what this device happens to remember would silently discard whatever it did
/// not know about, which is a data loss that looks exactly like a rename.
///
/// `seen` is the name the rename was decided against. A blob that names
/// something else was renamed by somebody else since, and resealing it would
/// put this name over theirs unseen. Returned beside the new blob is the hash
/// of the one it was built from, for the server to ask about
/// (`from_metadata_sha256`): the new blob is sent again on every retry, and
/// another rename or version can land in between.
fn reseal_metadata(
    env: &ExecEnv,
    entry: &Entry,
    new_name: &str,
    seen: Option<&str>,
) -> Result<Result<(String, String), OpOutcome>, ExecError> {
    let (Some(vault), Some(wrapped)) = (env.vault, entry.wrapped_file_key.as_deref()) else {
        return Ok(Err(OpOutcome::Retry(
            "waiting for a key for this encrypted file".into(),
        )));
    };
    let file_key = match vault.open_file_key(wrapped) {
        Ok(k) => k,
        Err(e) => return Ok(Err(OpOutcome::Retry(e.to_string()))),
    };
    let Some(item) = stat(env, entry.id, false)? else {
        return Ok(Err(OpOutcome::Overtaken(
            "the server no longer has it".into(),
        )));
    };
    let Some(blob) = item.get("encrypted_metadata").and_then(Value::as_str) else {
        return Ok(Err(OpOutcome::Retry(
            "the server did not send this file's details".into(),
        )));
    };
    let mut meta = match jd_crypto::drive::decrypt_metadata(blob, &file_key) {
        Ok(m) => m,
        Err(e) => return Ok(Err(OpOutcome::Retry(e.to_string()))),
    };
    if seen.is_some_and(|seen| meta.name != seen && meta.name != new_name) {
        return Ok(Err(OpOutcome::Overtaken(
            "the server has moved it since this was planned".into(),
        )));
    }
    let base = hex(&Sha256::digest(blob.as_bytes()));
    meta.name = new_name.to_string();
    let sealed = jd_crypto::drive::encrypt_metadata(&meta, &file_key)
        .map_err(|e| ExecError::Contract(format!("sealing file metadata: {e}")))?;
    Ok(Ok((sealed, base)))
}

/// An encrypted upload, ready to send.
struct Packed {
    bytes: Box<dyn jd_vfs::ReadSeek>,
    cipher_size: u64,
    /// The hash of the ciphertext, which is what the upload declares and what
    /// the server checks the assembled bytes against.
    ///
    /// The PLAINTEXT hash is never sent and never could be: it would tell the
    /// server what it is holding, and it is what the dedup short-circuit
    /// matches on, so sending it would hand somebody else's file back as this
    /// one. The ciphertext hash gives away nothing — the server has those exact
    /// bytes — and cannot collide with anything, because every encryption uses
    /// fresh IVs. Without it an encrypted upload has no integrity check at all,
    /// and a chunk corrupted on the way up becomes a file that no device can
    /// ever open, reported for ever as "decryption failed".
    cipher_sha256: String,
    content_id: String,
    metadata: String,
    wrapped_file_keys: Vec<(i64, String)>,
    /// For a new version: the hash of the metadata blob the server holds now,
    /// the one the new blob replaces (`base_metadata_sha256`).
    base_metadata: Option<String>,
}

/// A writer that hashes what passes through it on the way to another writer.
struct Tallied<W: Write> {
    inner: W,
    hasher: Sha256,
}

impl<W: Write> Write for Tallied<W> {
    fn write(&mut self, buf: &[u8]) -> std::io::Result<usize> {
        self.hasher.update(buf);
        self.inner.write_all(buf)?;
        Ok(buf.len())
    }
    fn flush(&mut self) -> std::io::Result<()> {
        self.inner.flush()
    }
}

/// Turn a local file into what an encrypted upload actually sends.
///
/// Three things are produced here and none of them can be produced later.
///
/// **The ciphertext**, written to a scratch file rather than encrypted on the
/// fly. A chunked upload that has to resume must re-send bytes identical to the
/// ones it sent before, and encryption cannot reproduce them: every IV is fresh,
/// so re-encrypting the same file yields a different stream. Encrypting into a
/// file the transfer can seek within is what makes resume possible at all.
///
/// **The metadata blob**, carrying the name, the type, the size and the
/// modification time the server is never told. Everything in it is under the
/// file key. The type is the one a browser gives a file of this name
/// (`crate::mime`): the server cannot read it from ciphertext, and the browser
/// shows the file by it. The time is the content's, `mtime` (when this disk
/// says the bytes being sent were last changed), so a new version carries its
/// own date rather than the one before it.
///
/// **The wrapped keys** — but only for a file the server does not have yet. A
/// new *version* reuses the existing key and content id, and the server refuses
/// a key payload on that path: minting a fresh key would leave the new content
/// readable only by this device, behind grants that all wrap the old one.
/// Seal a new file's key to every reader `drive_public_keys` named: the grants,
/// and how many readers have no Drive vault (counted, not sealed to). A
/// public key that is not an X-Wing key is a broken server answer (Contract):
/// the upload stops for every reader rather than waiting on a key that cannot
/// change, the deliberate cost of one bad key.
fn seal_to_readers(
    file_key: &jd_crypto::drive::FileKey,
    list: &[Value],
) -> Result<Result<(Vec<(i64, String)>, usize), OpOutcome>, ExecError> {
    let mut wrapped = Vec::new();
    let mut without_vault = 0usize;
    for reader in list {
        let Some(user_id) = reader.get("user_id").and_then(Value::as_i64) else {
            continue;
        };
        match reader.get("public_key").and_then(Value::as_str) {
            Some(public_key) if !public_key.is_empty() => {
                match jd_crypto::drive::wrap_file_key_to(file_key, public_key) {
                    Ok(sealed) => wrapped.push((user_id, sealed)),
                    Err(e) => return Err(ExecError::Contract(format!("sealing a file key: {e}"))),
                }
            }
            // A member with no Drive vault cannot be given a key. Counted
            // and reported once rather than failing the upload: the file is
            // still readable by everyone who can read it, and refusing would
            // mean one member without a vault blocks the folder for the rest.
            _ => without_vault += 1,
        }
    }
    Ok(Ok((wrapped, without_vault)))
}

/// The keys a `keys_needed` refusal asks for, wrapped by this device: each
/// named file's key opened with the vault and sealed to each of its readers,
/// as `{ file_id: { user_id: wrapped_file_key } }`. `None` when this device
/// cannot answer for every file -- no vault key here, a file it holds no key
/// for, a key that does not open, or a reader key that cannot be sealed to --
/// in which case the refusal stands as it came.
fn wrap_for_new_readers(env: &ExecEnv, files: &[jd_proto::KeysNeeded]) -> Option<Value> {
    let vault = env.vault?;
    let mut out = serde_json::Map::new();
    for f in files {
        let file_key = vault.open_file_key(f.wrapped_file_key.as_deref()?).ok()?;
        let mut per_reader = serde_json::Map::new();
        for (user_id, public_key) in &f.readers {
            let sealed = jd_crypto::drive::wrap_file_key_to(&file_key, public_key).ok()?;
            per_reader.insert(user_id.to_string(), Value::String(sealed));
        }
        out.insert(f.file_id.to_string(), Value::Object(per_reader));
    }
    Some(Value::Object(out))
}

fn encrypt_for_upload(
    env: &ExecEnv,
    entry: &Entry,
    reader: &mut dyn jd_vfs::ReadSeek,
    name: &str,
    plain_size: u64,
    file_id: Option<i64>,
    mtime: Option<String>,
) -> Result<Result<Packed, OpOutcome>, ExecError> {
    let Some(vault) = env.vault else {
        return Ok(Err(OpOutcome::Retry(
            "this device has no key for encrypted folders".into(),
        )));
    };

    // A new version reuses the file's existing key; a new file mints one. The
    // grant is the only proof this device may reuse the key, and the server
    // checks it too.
    let (file_key, content_id, is_new_file) = match (file_id, entry.wrapped_file_key.as_deref()) {
        (Some(_), Some(wrapped)) => {
            let Some(cid) = entry.content_id.clone() else {
                return Ok(Err(OpOutcome::Retry(
                    "this encrypted file's details have not been read yet".into(),
                )));
            };
            match vault.open_file_key(wrapped) {
                Ok(k) => (k, cid, false),
                Err(e) => return Ok(Err(OpOutcome::Retry(e.to_string()))),
            }
        }
        (Some(_), None) => {
            return Ok(Err(OpOutcome::Retry(
                "waiting for a key for this encrypted file".into(),
            )))
        }
        (None, _) => (
            jd_crypto::drive::FileKey::generate(),
            jd_crypto::drive::new_content_id(),
            true,
        ),
    };

    // Seal the key to the destination's FULL reader set, not just to this user.
    // A file in somebody's vault that its owner cannot open would be a file they
    // can see, are billed for, and have permanently lost — so the server
    // requires the owner's entry and refuses the upload without it.
    let mut wrapped_file_keys = Vec::new();
    if is_new_file {
        let readers = env.api.action(
            "drive_public_keys",
            json!({ "folder_id": entry.remote.parent }),
        )?;
        let list = readers
            .get("keys")
            .and_then(Value::as_array)
            .ok_or_else(|| ExecError::Contract("drive_public_keys returned no keys".into()))?;
        let without_vault;
        (wrapped_file_keys, without_vault) = match seal_to_readers(&file_key, list)? {
            Ok(sealed) => sealed,
            Err(outcome) => return Ok(Err(outcome)),
        };
        if wrapped_file_keys.is_empty() {
            return Ok(Err(OpOutcome::Retry(
                "nobody who can reach this folder has a Drive vault to unlock it with".into(),
            )));
        }
        if without_vault > 0 {
            env.store.raise_issue(
                Some(entry.id),
                "no_vault",
                &format!(
                    "{without_vault} member(s) of this folder have no Drive vault yet and cannot open {name}"
                ),
                (env.now_ms)() as i64,
            )?;
        }
    }

    // A new version replaces the file's metadata blob, and the new blob names
    // the file as this device last agreed. A rename landed since -- this
    // device not told yet -- would be put back by it, so the blob the server
    // holds now is read: one naming something else stands this down for the
    // next round to apply the rename first, and its hash goes with the upload
    // for the server to ask again where the version is written (B10).
    let mut base_metadata = None;
    if !is_new_file {
        let Some(item) = stat(env, entry.id, false)? else {
            return Ok(Err(OpOutcome::Overtaken("the server no longer has it".into())));
        };
        if let Some(blob) = item.get("encrypted_metadata").and_then(Value::as_str) {
            match jd_crypto::drive::decrypt_metadata(blob, &file_key) {
                Ok(held) if held.name != entry.remote.name && held.name != name => {
                    return Ok(Err(OpOutcome::Overtaken(
                        "it was renamed on the server since this edit was decided; deciding again with the new name".into(),
                    )));
                }
                Ok(_) => base_metadata = Some(hex(&Sha256::digest(blob.as_bytes()))),
                // A blob that will not open names nothing a rename could have
                // changed for this device to put back. Waiting on it would hold
                // the file's every new version for ever; the version is sent
                // with no name base and its blob replaces the damaged one, the
                // content base still checked.
                Err(_) => {}
            }
        }
    }

    let mut scratch = env.vfs.scratch()?;
    // From the upload's own handle, from its start: the file whose identity
    // was checked and whose plaintext was hashed.
    reader.seek(std::io::SeekFrom::Start(0))?;
    // Hashed on the way past rather than by reading the scratch back: these are
    // the exact bytes the upload will send, and re-reading them to hash would
    // be a second chance for the two to disagree.
    let cipher_sha256 = {
        let tallied = Tallied {
            inner: &mut *scratch,
            hasher: Sha256::new(),
        };
        let mut encryptor =
            jd_crypto::drive::ContentEncryptor::new(tallied, &file_key, &content_id);
        std::io::copy(reader, &mut encryptor)?;
        hex(&encryptor.finish()?.hasher.finalize())
    };

    // Sealed after the bytes, so they carry the hash of the container this
    // device made (`FileMetadata::sha`): a reader holds what the server sends
    // to it, and a server cannot write another.
    let mut meta = jd_crypto::drive::FileMetadata::new(
        name,
        crate::mime::for_name(name),
        plain_size,
        &content_id,
    );
    meta.mtime = mtime;
    // Only for a server that keeps the two together (`DETAILS_FOLLOW_CONTENT`).
    if env.store.get_meta(crate::pass::DETAILS_FOLLOW_CONTENT)?.is_some() {
        meta.sha = Some(cipher_sha256.clone());
    }
    let metadata = jd_crypto::drive::encrypt_metadata(&meta, &file_key)
        .map_err(|e| ExecError::Contract(format!("sealing file metadata: {e}")))?;

    Ok(Ok(Packed {
        bytes: scratch.finish()?,
        cipher_sha256,
        // Computed rather than measured: the container's size is an exact
        // function of the plaintext's, and the server's own size ceiling uses
        // the same function. A measured size that disagreed with it would be a
        // bug worth failing on, not a number to send.
        cipher_size: jd_crypto::drive::encrypted_size(plain_size),
        content_id,
        metadata,
        wrapped_file_keys,
        base_metadata,
    }))
}

/// The losing side of a content conflict, kept beside the winner.
///
/// The remote head keeps the path the user knows; the local content is renamed
/// out of the way and then uploaded under that name, so both survive and both
/// are reachable from every device. Nothing is discarded because two people
/// were editing at once.
fn preserve_local_as(env: &ExecEnv, op: &Op, params: &Value) -> Result<OpOutcome, ExecError> {
    let Some(entry) = require_entry(env, op.entity)? else {
        return Ok(OpOutcome::Overtaken(
            "the entry is no longer tracked".into(),
        ));
    };
    let name = params
        .get("name")
        .and_then(Value::as_str)
        .ok_or_else(|| ExecError::UnknownOp("no conflict-copy name".into()))?
        .to_string();
    let from = match local_path(env, &entry)? {
        Placed::At(p) => p,
        Placed::Not(why) => return Ok(why.outcome()),
    };
    // The folder the local version stands in, as reconcile read it; an op
    // journaled before the plan said so keeps the server's folder.
    let beside = match params.get("parent") {
        Some(Value::Null) => None,
        Some(v) => Some(v.as_i64().ok_or_else(|| ExecError::UnknownOp("a conflict copy's folder is not an id".into()))?),
        None => entry.remote.parent,
    };
    let kept = Placement {
        parent: beside,
        name: name.clone(),
    };
    let to = match path_for(env, &kept)? {
        Placed::At(p) => p,
        Placed::Not(why) => return Ok(why.outcome()),
    };
    let Some(here) = env.vfs.fingerprint(&from)? else {
        return Ok(OpOutcome::Overtaken(
            "the local copy is no longer there".into(),
        ));
    };
    // The copy set aside is this record's own file (T1-D). Another file at
    // the path -- swapped there in the pass -- is not this record's to rename
    // or to hand its identity to; its own file stands elsewhere, and the next
    // scan finds it there.
    if trusted_own_file(env, &entry).is_some_and(|own| here.identity() != own) {
        return Ok(OpOutcome::Overtaken(
            "the file here is another file; deciding again from what is there now".into(),
        ));
    }
    // Killed after the records below were written and before the rename: the
    // copy's record already owns this file. The step is finished by renaming
    // it to where that record says it is, never by minting a second record.
    if let Some(copy) = owners_here(env, &from, here, true)?
        .into_iter()
        .find(|o| o.id != entry.id && o.id.is_provisional() && o.synced_placement.is_none())
    {
        if let Placed::At(to) = path_for(env, &copy.remote)? {
            if nothing_at(env, &to)? {
                env.vfs.rename(&from, &to)?;
                if let Some(at) = aside_placement(env, &to)? {
                    let mut copy = copy.clone();
                    copy.own_file_seen_at = Some(at);
                    env.store.put_entry(&copy)?;
                }
            }
        }
        return Ok(OpOutcome::Done);
    }
    // The name came from the plan, which can see neither the disk nor the
    // server. Something already at this path is an earlier rescue of this same
    // file, and renaming over it would destroy the copy that rescue was for.
    // A name the server has already given to another device's rescue is the
    // same problem seen from the other side: landing here would earn a refusal
    // that never lifts, because the file holding the name has settled.
    let spoken_for = names_the_server_has(env, beside)?;
    let to = if env.vfs.fingerprint(&to)?.is_some() || spoken_for.iter().any(|t| t == &kept.name) {
        free_conflict_path(env, &to, &entry.remote.name, &spoken_for)?
    } else {
        to
    };

    // Where it is going, which is not always where the plan said. When the
    // planned path was occupied the search above picked another one, and an
    // entry recorded under the planned name would claim a name that is already
    // somebody else's — the earlier rescue's, which by now is a real file on the
    // server. It then uploads under that name forever: a second live file with
    // one name, which no device can ever fully materialize. That is where the
    // soak rig's duplicate names came from, and a permissive server took every
    // one of them without complaint.
    let kept = Placement {
        parent: beside,
        name: to
            .file_name()
            .map(|n| n.to_string_lossy().to_string())
            .unwrap_or(kept.name),
    };

    // The rescued copy is a new entry with its own identity: it has never
    // agreed with anything, so it uploads as a creation on the next round.
    let id = EntityId {
        entity_type: EntityType::File,
        server_id: env.store.next_provisional_id()?,
    };
    let rescued = Entry {
        id,
        // Minted from the file it keeps, which stands there.
        downloaded_file: None,
        own_file_seen_at: Some(kept.clone()),
        remote_unsyncable: false,
        remote: kept,
        remote_content: None,
        remote_modified_time: None,
        head_change_id: 0,
        remote_deleted: false,
        // Never less sealed than the file it was, nor than the folder it is
        // kept in.
        is_encrypted: entry.is_encrypted || crate::pass::parent_is_encrypted(env, beside)?,
        // A rescued copy is a NEW file with its own key: the content id and the
        // grant belong to the file it was copied away from, and carrying them
        // here would claim this file's bytes are that file's bytes.
        content_id: None,
        synced_content: None,
        synced_remote_content: None,
        synced_placement: None,
        synced_fingerprint: None,
        local_name: None,
        status: LocalStatus::PendingUpload,
        wrapped_file_key: None,
        replaces: None,
        stand_in: None,
        stands_at: None,
        // The file renamed aside is the one this copy stands for: its own
        // file, handed over, never copied -- two records owning one file is
        // not a hard link, and nothing could tell them apart. Read from the
        // file itself, so a replay after a kill finds this record by it.
        own_file: Some(here.identity()),
        last_seen_sha: Some(env.vfs.hash(&from)?),
    };
    // The original entry has no local file from here on; the download of the
    // winning content is a separate op in the same round. Both records are
    // written, as one step, BEFORE the rename: a kill in between leaves the
    // file where it was, owned by the copy's record, and the replay above
    // finishes the rename (`specs/drive_file_ownership.md`, design 2).
    let mut entry = entry;
    entry.synced_fingerprint = None;
    entry.own_file = None;
    entry.status = LocalStatus::PendingDownload;
    env.store.put_entries(&[&rescued, &entry])?;
    env.vfs.rename(&from, &to)?;
    let _ = record_tie_break(env, rescued.id, &to);
    Ok(OpOutcome::Done)
}

/// Record the tie-break id of the file standing at `path` for `entity`, in
/// this mount session, where the volume's ids may break a tie at all.
fn record_tie_break(env: &ExecEnv, entity: EntityId, path: &std::path::Path) -> Result<(), ExecError> {
    if env.vfs.personality().id_tie_break == jd_vfs::IdTieBreak::None {
        return Ok(());
    }
    let id = env.vfs.tie_break_id(path)?;
    env.store.set_tie_break(entity, id, env.store.mount_session()?)?;
    Ok(())
}

fn the_tie_break_of_its_file(env: &ExecEnv, entity: EntityId) -> Result<(), ExecError> {
    if env.vfs.personality().id_tie_break == jd_vfs::IdTieBreak::None {
        return Ok(());
    }
    let Some(entry) = env.store.get_entry(entity)? else { return Ok(()) };
    if let Placed::At(path) = local_path(env, &entry)? {
        record_tie_break(env, entity, &path)?;
    }
    Ok(())
}

// ---------------------------------------------------------------------------
// Structure
// ---------------------------------------------------------------------------

/// The base of every idempotency key an op sends. The op's own key, until
/// the op has met a definite refusal it chose to wait out: then a generation
/// is added, so the next attempt is a new request.
///
/// The server stores a refusal with its key and replays it for the same key,
/// as it replays a success. An op that waited for a name this device was
/// renaming away asked again under the key that had been refused, and was
/// told the old answer for as long as it asked -- the name long free by then
/// (the soak rig on 0.8.452, whose server replays refusals). A lost answer
/// raises no generation: the retry has to be the same request, so a create
/// or an upload that landed unheard is replayed, never made twice.
fn key_base(op: &Op) -> String {
    let generation = serde_json::from_str::<Value>(&op.params)
        .ok()
        .and_then(|p| p.get("refused_generation").and_then(Value::as_u64))
        .unwrap_or(0);
    match generation {
        0 => op.idempotency_key.clone(),
        g => format!("{}-g{g}", op.idempotency_key),
    }
}

/// Note on the op that its last request was refused, definitely, and that it
/// is waiting to ask again: the next attempt sends under a new key base.
fn waits_after_a_refusal(env: &ExecEnv, op: &Op, why: &str) -> Result<OpOutcome, ExecError> {
    // The params as stored now, not as this attempt began: a write the
    // attempt made to them before its refusal is kept.
    let stored = env.store.get_op(op.op_id)?.map(|o| o.params).unwrap_or_else(|| op.params.clone());
    let mut params = serde_json::from_str::<Value>(&stored).unwrap_or_else(|_| json!({}));
    let next = params.get("refused_generation").and_then(Value::as_u64).unwrap_or(0) + 1;
    params["refused_generation"] = json!(next);
    env.store.set_op_params(op.op_id, &params.to_string())?;
    Ok(OpOutcome::Retry(why.into()))
}

/// Does the server keep a live folder other than `asker` at `name` under
/// `parent`, as this device last heard it?
fn a_folder_the_server_keeps_holds(env: &ExecEnv, asker: EntityId, name: &str, parent: Option<i64>) -> Result<bool, ExecError> {
    Ok(env.store.children_of(parent)?.into_iter().any(|e| {
        e.id != asker && e.id.entity_type == EntityType::Folder && !e.remote_deleted && e.remote.name == name
    }))
}

/// Is that name held by something this batch is already about to move off it?
///
/// The refusal itself cannot say. `name_taken` means the server has something
/// there, and the useful question is whether this device already knows what and
/// has decided it is leaving.
///
/// It nearly always does, when it does at all. Folders are created before
/// anything is moved -- a child cannot be created before its parent exists --
/// so a batch that both renames a folder and builds a new one under its old
/// name attempts them in exactly the order that collides. The whole plan is
/// journaled before any of it runs, so the rename is sitting in the queue at
/// the moment the create is refused.
///
/// Waiting costs one pass. Stepping around it costs the user a conflict name,
/// on every device, permanently, for a collision that was about to resolve
/// itself.
fn held_by_a_rename_this_device_owes(
    env: &ExecEnv,
    asker: EntityId,
    name: &str,
    parent: Option<i64>,
) -> Result<bool, ExecError> {
    // Only the operations that change a name ON THE SERVER. A local move
    // rearranges this disk and leaves the server calling it exactly what it
    // calls it now, so waiting for one would be waiting for nothing. A trash
    // there frees the name as surely as a rename: a file the user moved over
    // another waits for the one it replaced to go, where stepping aside would
    // rename the user's own file on their disk to a conflict name.
    let owed: Vec<Op> = env
        .store
        .queued_ops()?
        .into_iter()
        .filter(|op| matches!(op.kind.as_str(), "move_remote" | "park_remote" | "trash_remote"))
        .collect();
    let holders_of = |name: &str, parent: Option<i64>| -> Result<Vec<EntityId>, ExecError> {
        Ok(env
            .store
            .children_of(parent)?
            .into_iter()
            .filter(|e| e.remote.name == name && !e.remote_deleted)
            .map(|e| e.id)
            .collect())
    };
    // A wait that cannot end is not a wait. The holder's own rename can be
    // waiting on a name the asker holds -- directly, or along a chain of
    // renames each waiting on the next -- and then every rename in the
    // cycle waits for ever: two folders the user swapped, their renames
    // queued in different passes so the round never saw the cycle to park
    // it, each refused onto the other's name and each waiting for the other
    // to leave (kill2 75102). Such a holder is not leaving; the asker steps
    // aside under a conflict name, as it does for any name that is taken.
    let leaves_without_waiting_on = |holder: EntityId| -> Result<bool, ExecError> {
        let mut seen = std::collections::HashSet::from([asker]);
        let mut at = holder;
        loop {
            if !seen.insert(at) {
                return Ok(true);
            }
            // The chain ends at something not leaving: the rename before it
            // is refused in turn and steps aside, and the name frees.
            let Some(rename) = owed.iter().find(|op| op.entity == at) else {
                return Ok(true);
            };
            if rename.kind != "move_remote" {
                return Ok(true);
            }
            let Ok(target) = serde_json::from_str::<Value>(&rename.params).map_err(|_| ()).and_then(|v| read_place(&v).map_err(|_| ())) else {
                return Ok(true);
            };
            match holders_of(&target.name, target.parent)?.into_iter().find(|h| *h != at) {
                Some(next) if next == asker => return Ok(false),
                Some(next) => at = next,
                None => return Ok(true),
            }
        }
    };
    for holder in holders_of(name, parent)? {
        if owed.iter().any(|op| op.entity == holder) && leaves_without_waiting_on(holder)? {
            return Ok(true);
        }
    }
    Ok(false)
}

/// A provisional folder has just taken its real id: point every queued
/// operation that named the provisional id as a parent at the real one.
///
/// A move into a folder created moments earlier in the same round carries the
/// provisional id in its journaled destination, and the executor cannot send
/// that. Dropped and re-planned a pass later it would usually be harmless,
/// except that the round goes on: a delete of the folder the thing is leaving
/// runs after the moves, the server's cascade takes the thing with it, and a
/// folder the user merely renamed alongside its parent is trashed and minted
/// again with its grants gone. Redirected here, the move runs in its turn.
///
/// Safe under the idempotency rule -- a key promises the request behind it
/// does not change -- because an operation naming a provisional parent has
/// never been sent: it is turned back before the call.
pub(crate) fn redirect_queued_parent(env: &ExecEnv, old: i64, new: i64) -> Result<(), ExecError> {
    for op in env.store.queued_ops()? {
        let Ok(mut params) = serde_json::from_str::<Value>(&op.params) else {
            continue;
        };
        let mut changed = false;
        if params.get("parent").and_then(Value::as_i64) == Some(old) {
            params["parent"] = json!(new);
            changed = true;
        }
        if params
            .get("from")
            .and_then(|f| f.get("parent"))
            .and_then(Value::as_i64)
            == Some(old)
        {
            params["from"]["parent"] = json!(new);
            changed = true;
        }
        if changed {
            env.store.set_op_params(op.op_id, &params.to_string())?;
        }
    }
    Ok(())
}

fn create_remote_folder(
    env: &ExecEnv,
    op: &Op,
    planned: Placement,
) -> Result<OpOutcome, ExecError> {
    // Same reason as an upload: the parent may have been provisional when this
    // was planned and real by the time it runs.
    let parent = match env.store.get_entry(op.entity)? {
        Some(e) => e.remote.parent,
        None => {
            return Ok(OpOutcome::Overtaken(
                "the entry is no longer tracked".into(),
            ))
        }
    };
    // A parent with no server id yet was answered before this op was in
    // flight (`readiness`).
    let placement = Placement {
        name: planned.name,
        parent,
    };
    if let Some(not_sent) = sends_a_provisional_folder(placement.parent) {
        return Ok(not_sent);
    }
    // The name the plan chose may already be spoken for, by a folder belonging
    // to a device this one has never met -- so nothing in this store can see
    // it, and the refusal is the only way to find out.
    //
    // Which makes the refusal an answer rather than a dead end. Dropping the op
    // and re-deciding re-decides the same thing: reconcile hands back the last
    // place the folder was known to live, every pass, and nothing it can see
    // has changed. Three operations overtaken per pass, forever, no error
    // raised and nothing queued -- a device that never goes quiet against a
    // server that said exactly what was wrong. Landing beside the occupant is
    // what the local side does when two things want one name, and it is the
    // same answer here: both survive, one wears a conflict name.
    //
    // Only ever in answer to a refusal, never ahead of one. Asking for a
    // different name up front -- because this store happens to hold an entry
    // under that name -- breaks the case this operation most needs to survive:
    // a create that landed while the answer was lost. The retry carries the
    // same key, the server replays the same folder, and the two records are
    // folded together below, but only if the retry asks for the SAME name.
    // Renaming first makes it a different request, and there are then
    // genuinely two folders with nothing to fold.
    let mut attempt = 0u32;
    let mut wanted = placement.name.clone();
    let out = loop {
        let mut body = json!({ "name": wanted });
        if let Some(parent) = placement.parent {
            body["parent_id"] = json!(parent);
        }
        // A fresh key per name. The key is a promise that the request behind it
        // does not change, and asking for a different name is a different
        // request -- under the original key the server would refuse every
        // attempt after the first, identically and forever.
        let key = match attempt {
            0 => key_base(op),
            n => format!("{}-n{n}", key_base(op)),
        };
        match env.api.action_idempotent("drive_folder_create", body, &key) {
            Ok(out) => break out,
            // A name this device can account for is not a name to step around.
            // The whole case for landing beside an occupant is that nothing in
            // this store can see it, so no amount of re-planning learns
            // anything new. When the holder IS tracked here and is on its way
            // to another name, the refusal is temporary and the answer is to
            // wait: renaming around it would give the user a conflict name for
            // a collision that resolves itself moments later, permanently, on
            // every device.
            Err(e)
                if e.name_taken()
                    && held_by_a_rename_this_device_owes(env, op.entity, &wanted, placement.parent)? =>
            {
                return waits_after_a_refusal(env, op, "the name is spoken for by something this device is renaming");
            }
            Err(e) if e.name_taken() && attempt < 1000 => {
                attempt += 1;
                wanted = (env.conflict_name)(&placement.name, attempt);
            }
            // A refusal that would not say why. It may be the name; nothing
            // here can tell. Stepping aside is the one answer that costs
            // nothing when it is right and one call when it is wrong -- and
            // read strictly this arm does not exist, so a server answering in
            // prose alone leaves the folder uncreated and the same create
            // planned again on every pass.
            //
            // Capped hard, and far below the marked cap. A refusal that really
            // is about something else would otherwise mint a thousand conflict
            // names against a server that was never going to take any of them.
            Err(e) if refused_without_saying_why(env, &e) && attempt < 2 => {
                attempt += 1;
                wanted = (env.conflict_name)(&placement.name, attempt);
            }
            Err(e) => return Err(e.into()),
        }
    };
    let planned_name = placement.name.clone();
    let placement = Placement {
        name: wanted,
        parent: placement.parent,
    };
    let folder = out
        .get("folder")
        .ok_or_else(|| ExecError::Contract("folder create returned no folder".into()))?;
    let new_id = folder
        .get("id")
        .and_then(Value::as_i64)
        .ok_or_else(|| ExecError::Contract("created folder has no id".into()))?;

    let Some(mut entry) = require_entry(env, op.entity)? else {
        return Ok(OpOutcome::Overtaken(
            "the entry is no longer tracked".into(),
        ));
    };
    // The folder landed under a name other than the one the directory here
    // wears. The disk follows, as it does for a file that lands beside an
    // occupant: left under the planned name, the record says one thing and
    // the directory another, the next pass reads the folder as gone from its
    // path and trashes it, adopts the directory as new, and lands it beside
    // again -- a folder minted on the server every pass, for ever.
    if placement.name != planned_name {
        if let (Placed::At(from), Placed::At(to)) =
            (local_path(env, &entry)?, path_for(env, &placement)?)
        {
            if from != to && env.vfs.read_dir(&from).is_ok() {
                make_room(env, &to, None, &op.idempotency_key)?;
                env.vfs.rename(&from, &to)?;
            }
        }
    }
    let target = EntityId::folder(new_id);
    if target != entry.id {
        // The id may already be in this store, and then re-keying onto it is
        // not a rename but a collision: two rows claiming one identity, which
        // the database refuses outright. It happens when the create landed and
        // the answer did not arrive — the retry replays the same answer, and by
        // then an index walk has picked the folder up under its real id.
        //
        // The repair that folds a stray provisional into its real twin matches
        // on name and parent, and cannot help here: whoever moved the folder in
        // the meantime is exactly why the two records no longer look alike. So
        // this settles it with the one fact that repair does not have — the
        // server has just said, by id, that these are the same folder.
        //
        // Left alone it is a store error on every attempt forever, and it takes
        // the whole subtree with it: everything queued underneath waits on a
        // parent that can never be created. The sweep found it at 347 attempts
        // with four uploads and a folder stacked up behind it.
        if env.store.get_entry(target)?.is_some() {
            env.store.merge_folder(entry.id, target)?;
            redirect_queued_parent(env, entry.id.server_id, new_id)?;
            return Ok(OpOutcome::Done);
        }
        // A folder the server deleted while this device kept it, made again
        // (`restore_remotely`): what it held went into the server's trash with
        // it, under the old id, and the cascade is silent, so nothing else will
        // ever say so. Asked now, before anything changes here, so an answer
        // that does not come retries the whole create.
        let taken_by_the_trash = if entry.id.is_provisional() {
            Vec::new()
        } else {
            what_the_trash_took(env, entry.id)?
        };
        env.store.rekey_entry(entry.id, target)?;
        redirect_queued_parent(env, entry.id.server_id, new_id)?;
        entry.id = target;
        for id in taken_by_the_trash {
            never_sent_again(env, id)?;
        }
    }
    entry.remote = placement;
    // On a RETRY the answer cannot be taken at face value. An idempotent replay
    // returns what the first attempt produced — a snapshot of a moment that has
    // passed — so a create whose answer was lost comes back describing a folder
    // another device has since deleted. Recording that as a fresh agreement
    // makes this device the only one that believes the folder exists, and
    // because it believes it AGREES with the server, nothing it ever does will
    // disagree: the empty directory sits there for good, on one device, with
    // every invariant but the tree itself satisfied. A long hostile sweep found
    // it twice, and it is invisible to a healthy network, which never leaves an
    // answer in flight long enough for a delete to overtake it.
    //
    // Only retries pay for this. A first attempt's answer describes the folder
    // the server made a moment ago and is as fresh as anything can be.
    match server_view_after_retry(env, op, entry.id)? {
        Some(state) if state.deleted => {
            entry.remote_deleted = true;
            env.store.put_entry(&entry)?;
            return Ok(OpOutcome::Done);
        }
        Some(state) => entry.remote = state.placement,
        None => {}
    }
    agree(&mut entry, None, None);
    entry.synced_placement = Some(entry.remote.clone());
    env.store.put_entry(&entry)?;
    Ok(OpOutcome::Done)
}

/// The descendants a folder's server trash took with it: every real record
/// under it that the server now calls deleted. One the server spares -- moved
/// out of the folder before the trash ran -- is absorbed where the server has
/// it instead, as the forget path does.
fn what_the_trash_took(env: &ExecEnv, root: EntityId) -> Result<Vec<EntityId>, ExecError> {
    let real: Vec<EntityId> = env
        .store
        .subtree_ids(root)?
        .into_iter()
        .filter(|id| *id != root && !id.is_provisional())
        .collect();
    if real.is_empty() {
        return Ok(Vec::new());
    }
    let mut taken = Vec::new();
    for (id, state) in crate::pass::stat_all(env, &real)? {
        if state.deleted {
            taken.push(id);
        } else {
            crate::pass::absorb_remote(env, id, &state)?;
        }
    }
    Ok(taken)
}

/// A record whose server side went into the trash with its folder, while the
/// folder came back: the file or folder is still here, inside the folder made
/// again, and goes up again as new -- the record a scan would have minted for
/// it, keeping what it knows of its own file, its bytes and its sealing.
///
/// Carried across with the folder's re-key instead, its agreement named the
/// folder made again, where the server never put it: it read as settled and
/// was never sent (soak run 1509, doc-12 and doc-14 in 406770 while the server
/// had them only in the trashed 406763).
fn never_sent_again(env: &ExecEnv, id: EntityId) -> Result<(), ExecError> {
    let fresh = EntityId {
        entity_type: id.entity_type,
        server_id: env.store.next_provisional_id()?,
    };
    // Its children follow it to the new id; they are re-minted in their turn.
    env.store.rekey_entry(id, fresh)?;
    for op in env.store.queued_ops()? {
        if op.entity == fresh {
            env.store.drop_op(op.op_id)?;
        }
    }
    let Some(mut entry) = env.store.get_entry(fresh)? else {
        return Ok(());
    };
    let here = Placement {
        name: entry.effective_local_name().to_string(),
        parent: entry.local_placement().parent,
    };
    let bytes = entry
        .last_seen_sha
        .clone()
        .or(entry.synced_content.as_ref().map(|c| c.sha256.clone()));
    let mut minted = crate::pass::blank(fresh, &here);
    minted.is_encrypted = entry.is_encrypted;
    if fresh.entity_type == EntityType::Folder {
        // A folder's own directory, as a minted folder knows it.
        minted.synced_fingerprint = entry.synced_fingerprint;
    } else {
        minted.own_file = entry.own_file.take();
        minted.last_seen_sha = bytes;
        // Re-minted from its agreement, which is not where the file was seen:
        // where it stands now, found by its identity, or not known.
        minted.own_file_seen_at = match minted.own_file {
            Some(own) => match where_file_stands(env, own)? {
                Some(path) => aside_placement(env, &path)?,
                None => None,
            },
            None => None,
        };
    }
    if minted.is_encrypted && env.vault.is_none() {
        minted.status = LocalStatus::PendingKey;
    }
    env.store.put_entry(&minted)?;
    Ok(())
}

/// Is this entry's local trash on the list?
fn trash_local_is_queued(env: &ExecEnv, entity: EntityId) -> Result<bool, ExecError> {
    Ok(env.store.queued_ops()?.iter().any(|o| o.kind == "trash_local" && o.entity == entity))
}

/// A folder parked aside under a scratch name whose directory never left its
/// own name: the park was killed after its record was written and before the
/// rename. Where the directory stands, if it is there -- by the directory's id
/// where the volume keeps one, else by the path alone.
pub(crate) fn parked_directory_left_at_its_name(env: &ExecEnv, entry: &Entry) -> Result<Option<PathBuf>, ExecError> {
    if entry.id.entity_type != EntityType::Folder
        || !entry.local_name.as_deref().is_some_and(|n| n.starts_with(crate::order::SWAP_PREFIX))
    {
        return Ok(None);
    }
    let Placed::At(parked) = local_path(env, entry)? else {
        return Ok(None);
    };
    if env.vfs.read_dir(&parked).is_ok() {
        return Ok(None);
    }
    let at = parked.with_file_name(&entry.agreed_placement().name);
    if env.vfs.read_dir(&at).is_err() {
        return Ok(None);
    }
    let own = entry.synced_fingerprint.map(|f| f.file_id).filter(|id| *id != 0);
    let here = env.vfs.directory_id(&at)?.filter(|id| *id != 0);
    Ok(match (own, here) {
        (Some(own), Some(here)) if own != here => None,
        _ => Some(at),
    })
}

fn create_local_folder(
    env: &ExecEnv,
    op: &Op,
    placement: Placement,
) -> Result<OpOutcome, ExecError> {
    // A create planned before the server moved the folder again is not this
    // folder's to run: its path is where the folder was, and a directory
    // standing there now -- one the user has just made of that name, still
    // waiting to go up -- is not this folder. Taken, the two records shared
    // it, this folder's move carried it away, and the user's folder read as
    // deleted and went to the server's trash with what was in it (B-E1,
    // kill2 75125). As `adopt_placement` does, it stands down, and the next
    // pass plans from where the folder is now.
    if env.store.get_entry(op.entity)?.is_some_and(|entry| entry.remote != placement) {
        return Ok(OpOutcome::Overtaken("the server has moved it since this was planned".into()));
    }
    let path = match path_for(env, &placement)? {
        Placed::At(p) => p,
        Placed::Not(why) => return Ok(why.outcome()),
    };
    // The folder this one goes into has to be on this disk as ITSELF. A path
    // is derived from the parent's NAME, and a parent with no directory of its
    // own -- parked as a duplicate, or simply not created yet -- still has a
    // name, so the child lands inside whatever directory wears it: the
    // directory of the folder its parent is waiting to replace. Two server
    // folders then share one directory, everything made below goes into a
    // stranger's, and a later move of one under the other is refused as a
    // folder moving into its own subtree -- which by then is true, and the
    // refusal is right. `move_local` has always made this test; the create
    // never did. Estate v29 seeds 25040644 and 25043283.
    if let Some(p) = placement.parent {
        if let Some(parent) = env.store.get_entry(EntityId::folder(p))? {
            if parent.synced_placement.is_none() && parent.stand_in.is_none() {
                return Ok(OpOutcome::Overtaken(
                    "the folder it is going into is not on this disk yet; planning again".into(),
                ));
            }
        }
    }
    // A file holding the name this folder needs is moved aside, exactly as one
    // holding a file's name is -- `make_room` is the same answer to the same
    // question, and it keeps the user's copy under a conflict name rather than
    // destroying it. Only a FILE: a directory already here IS this folder, and
    // moving that aside would rename the tree out from under itself every pass.
    if env.vfs.fingerprint(&path)?.is_some() {
        make_room(env, &path, None, &op.idempotency_key)?;
    }
    // A directory has been standing in for this folder while the device had
    // no key (`Entry::stand_in`). It is this folder, and what the user saved
    // under it is this folder's: a second directory made beside it would
    // leave those files in a plain folder of the old name. So the stand-in
    // becomes the folder, renamed to where the server has it when the two
    // still differ -- the pass keeps them the same, and they differ here only
    // while something else stands at the server's path.
    if let Some(entry) = env.store.get_entry(op.entity)? {
        if entry.stand_in.is_some() && entry.synced_placement.is_none() {
            if let Placed::At(from) = local_path(env, &entry)? {
                if from != path && env.vfs.read_dir(&from).is_ok() {
                    // A respelling of the same slot -- a case-only rename on
                    // a folding disk -- finds the stand-in itself at the
                    // destination, which is not something in the way.
                    // Compared name by name, as the engine names places: a
                    // native path's whole string is one segment on Windows.
                    let rel = |p: &std::path::Path| {
                        env.vfs
                            .root()
                            .and_then(|root| jd_vfs::relative_to(&root, p))
                            .unwrap_or_else(|| p.to_string_lossy().to_string())
                    };
                    let respell = same_slot(&rel(&from), &rel(&path), &env.vfs.personality());
                    if !respell && env.vfs.read_dir(&path).is_ok() {
                        return Ok(OpOutcome::Retry(format!(
                            "{} stands where the vault's directory {} must go",
                            path.display(),
                            from.display(),
                        )));
                    }
                    env.vfs.rename(&from, &path)?;
                }
            }
        }
    }
    // A directory standing here that another folder still holds is not this
    // one's to adopt. `create_dir` below is content to find a directory
    // already at the path, and for a stand-in, or a re-run of this very op,
    // that is exactly right. It is wrong when the directory belongs to a
    // DIFFERENT tracked folder whose own move has not run yet: the server
    // renamed that folder and gave its old name to a new one, and the new one
    // reaches the disk first. Adopting agrees this entry lives in the other's
    // directory; the other's rename then carries that directory away, this
    // entry reads as locally deleted, and the folder the user made is trashed
    // on the server -- with the two entries agreeing on one directory in the
    // meantime. The same for a folder the server deleted whose local trash
    // has not run yet: a peer deleted a folder and made another of the same
    // name, the new one's create comes first in the round, and the old
    // one's trash then took the directory from under it, and the peer's new
    // files with it (B-E1, plat3 75406).
    //
    // What kept the create from being planned at all used to be a naming
    // verdict: the newcomer lost the name as a duplicate and was parked. That
    // verdict is gone deliberately -- it deadlocked against the leaver's own
    // move -- so the invariant it was carrying by accident is stated here
    // instead, in the layer that owns the question of whether a directory is
    // this folder's. The file case one block up is the same question in the
    // other voice: a FILE in the way is moved aside because nothing else is
    // coming for it; a tracked FOLDER in the way is waited for, because
    // something is. Estate seed 22081285, reviewer probe p1b.
    if env.vfs.read_dir(&path).is_ok() {
        // The records, asked by path. The scan is what makes records
        // identity-correct -- eviction by identity, the ring by identity,
        // the encrypted claim, the tracker skip, the path map built from
        // `tracked` -- so by the time this runs a record resolves to the
        // path its directory stands at. A second identity check here (a
        // directory another live folder record knows as its own is never
        // adopted) was tried in the reset's WP2 and fired only while the
        // scan was still wrong about a never-materialized tracker; with the
        // scan right it had no reachable shape (both 75415 shapes, the E1
        // pins, the sweep seed with the swap off), and it came out. A
        // download that lands only in its folder's own directory gave it one,
        // and it is back, below.
        for other in env.store.every_entry()? {
            if other.id == op.entity
                || other.id.entity_type != EntityType::Folder
                || !crate::pass::holds_here(env, &other)?
            {
                continue;
            }
            // A provisional is not a rival. It is this device's own record for
            // a directory the server has not seen yet, and the folder arriving
            // from the server may be that same directory coming back with an
            // id on it -- which is why adopting it is right. Refusing left the
            // pass minting a fresh provisional for the same directory every
            // time round, and uploading a new conflict copy of it each pass.
            // The directory this guard protects is one a SERVER-BACKED folder
            // holds. Estate v28 seed 24042460.
            if other.id.is_provisional() {
                continue;
            }
            // A park of a leaving folder that died between its record and its
            // rename: the record says the scratch name, the directory still
            // stands here under the folder's own. Finished now, so the create
            // never takes the directory the record already gave away.
            if other.remote_deleted && parked_directory_left_at_its_name(env, &other)?.as_deref() == Some(path.as_path()) {
                env.vfs.rename(&path, &path.with_file_name(other.effective_local_name()))?;
                continue;
            }
            // And by the directory's own id, on a volume whose ids hold: a
            // directory another server-backed folder knows as its own is that
            // folder's, wherever its record says it is. A folder the user
            // renamed here onto the name the server gives a folder this device
            // has not met still names its old path by its record; the
            // newcomer's create took its directory by the path, the two shared
            // it, and a download for the newcomer then had no folder of its own
            // to land in (the download's own-directory check, hidden hostile2
            // 74401). Refused here, naming gives the newcomer a name of its own.
            let its_directory = !env.vfs.personality().positional_file_ids
                && other.synced_fingerprint.map(|f| f.file_id).filter(|id| *id != 0).is_some_and(|own| {
                    env.vfs.directory_id(&path).ok().flatten() == Some(own)
                });
            if its_directory || matches!(local_path(env, &other), Ok(Placed::At(ref theirs)) if *theirs == path) {
                // A folder the server deleted, whose trash here is queued, is
                // leaving: its directory is parked aside under a scratch name
                // and this folder gets a directory of its own. Waiting for the
                // trash instead can close a ring -- the trash waits for a child
                // the server has moved into THIS folder, and the child's move
                // waits for this folder to exist -- which a park breaks, as a
                // rename cycle on the server is broken (B-E1, reviewer probe
                // seed 9982). The record is written first, as every park is,
                // so the directory is never nobody's; the trash finds it by
                // that spelling and takes it, rescuing unsent work beside it.
                // With no trash queued nobody is coming for it, and a park
                // would hide the user's folder under a dot-name for good. Nor
                // one whose directory wears a spelling of this disk's own (a
                // name the volume cannot hold, escaped): the park overwrites
                // that spelling, and a park killed before its rename is found
                // again only at the folder's own name. It waits, as any rival.
                if other.remote_deleted && other.local_name.is_none() && trash_local_is_queued(env, other.id)? {
                    let scratch = crate::order::tagged_swap_name(
                        &env.store.park_tag(&op.idempotency_key)?,
                        &op.idempotency_key,
                    );
                    let mut leaving = other.clone();
                    leaving.local_name = Some(scratch.clone());
                    env.store.put_entry(&leaving)?;
                    env.vfs.rename(&path, &path.with_file_name(&scratch))?;
                    continue;
                }
                // Not this folder's directory, and not this operation's
                // problem to solve. Standing down re-derives the plan next
                // pass, which is where the answer comes from: naming keeps
                // the name for an entrant whose rival is on its way out,
                // and gives the entrant a name of its own when the rival
                // is staying. Waiting here instead cost three attempts at
                // guessing who was coming back -- a settled folder that
                // was never leaving, a provisional being uploaded that
                // could not leave, and a leaver stuck behind one of those
                // -- each a fresh forever-loop. The executor knows a
                // directory is not its own; it does not know who will
                // eventually own the name. Estate v28 seeds 24079086 and
                // 24042460.
                return Ok(OpOutcome::Overtaken(format!(
                    "{} belongs to another folder; deciding again from what is there now",
                    path.display(),
                )));
            }
        }
    }
    match env.vfs.create_dir(&path) {
        // A folder that was already there is `Ok`: `create_dir` is content to
        // find its work done. Creating a folder is the one operation where "it
        // was already done" and "I did it" are the same result, which is why
        // it needs no key. A parent not on the disk is refused (`NoFolder`),
        // never made, and reads as overtaken (`classify`).
        Ok(()) => {}
        // Room was just made at this path, so a refusal now is about one of the
        // folders ABOVE it -- a file stands where a parent should be. That
        // parent has an operation of its own and folders are created
        // shallowest-first, so this clears once that one runs: waiting is
        // right, and waiting quietly is not. Reading it as "already there is
        // what we wanted" recorded this folder as synced with a file in its
        // place, and every child that tried to land inside it was then refused
        // by a disk that puts nothing beneath a file.
        Err(jd_vfs::VfsError::AlreadyExists(blocker)) => {
            return Ok(OpOutcome::Retry(format!(
                "{} cannot be created while {} is a file",
                path.display(),
                blocker.display(),
            )));
        }
        Err(e) => return Err(e.into()),
    }
    // Look before recording agreement. `create_dir` answering Ok and a directory
    // actually standing at that path are two different claims, and the rig has
    // ended runs with folders recorded `synced`, under the server's exact name,
    // with nothing on the disk: reconcile then plans nothing forever and every
    // server-side file underneath is unreachable, while convergence passes and
    // the device reports itself quiet.
    //
    // Whether the directory is never made or made and then taken away is not
    // settled -- this guard tells the two apart, because it fires only in the
    // first case. Retrying is bounded and costs a syscall; recording agreement
    // on a directory that is not there is neither bounded nor visible.
    if let Err(why) = env.vfs.read_dir(&path) {
        return Ok(OpOutcome::Retry(format!(
            "{} was created but is not there: {why}",
            path.display()
        )));
    }
    let Some(mut entry) = require_entry(env, op.entity)? else {
        return Ok(OpOutcome::Overtaken(
            "the entry is no longer tracked".into(),
        ));
    };
    // Where the SERVER has it is not this operation's to say, and it used to
    // say it anyway. The placement here is the one the plan chose, which can be
    // older than what the device already knows: the feed is read at the top of
    // a pass and the queue is run at the bottom, so an op journaled by a pass
    // that died carries a name the next pass has already been told is wrong.
    //
    // Writing it over `remote` destroyed the only copy of the newer answer, and
    // then agreed with it. Both sides looked settled, nothing was queued and
    // nothing was planned, and the change that would have said otherwise was
    // long past the cursor -- a folder left under a name the rest of the fleet
    // had stopped using, for good.
    //
    // The agreement describes what is on this disk, which is the folder just
    // created under the planned name. If the server has moved on, that now
    // disagrees with `remote`, and disagreeing is precisely what gets the move
    // planned on the next pass.
    //
    // The record knows its directory from the moment this device makes it,
    // as a folder minted from a directory does. Left to
    // `record_directory_identities` on the next scan, a server rename and a
    // new folder under the old name arriving first found a record with a
    // path and no directory: the scan read the folder as deleted here, the
    // newcomer took its directory by name, and the folder's files went with
    // it (soak run 1650).
    //
    // Never an id another live folder record already names as its own, the
    // rule `record_directory_identities` keeps: that is one directory with two
    // owners. A vault locked after it was open keeps its directory under the
    // old name when a peer renames it, and the rival guard above passes over
    // a record that holds no file here, so a plain folder made under that name
    // adopts the vault's directory. Given the vault's id too, the next save
    // beside the vault's files went up in the clear.
    let mut identity = env
        .vfs
        .directory_identity(&path)?
        .filter(|i| i.file_id != 0)
        .map(|i| jd_vfs::Fingerprint::of_directory(i.file_id, i.birth_ns));
    if let Some(fp) = identity {
        for other in env.store.every_entry()? {
            if other.id != entry.id
                && other.id.entity_type == EntityType::Folder
                && !other.remote_deleted
                && !other.id.is_provisional()
                && other.synced_fingerprint.map(|f| f.file_id) == Some(fp.file_id)
            {
                identity = None;
                break;
            }
        }
    }
    agree(&mut entry, None, identity);
    entry.synced_placement = Some(placement);
    entry.stand_in = None;
    env.store.put_entry(&entry)?;
    Ok(OpOutcome::Done)
}

/// Is `name` the scratch name this op parks under, or was parked under by
/// the planner on its behalf? Tagged with this device's park tag, or -- for
/// an op journaled before names were tagged -- the untagged form.
fn is_this_ops_park(env: &ExecEnv, op: &Op, name: &str) -> Result<bool, ExecError> {
    if name == crate::order::swap_name(&op.idempotency_key) {
        return Ok(true);
    }
    Ok(env
        .store
        .own_park_tag()?
        .is_some_and(|tag| name == crate::order::tagged_swap_name(&tag, &op.idempotency_key)))
}

/// Is the planner's park for this move still queued, unanswered? It may have
/// landed all the same.
fn its_park_is_unanswered(env: &ExecEnv, op: &Op) -> Result<bool, ExecError> {
    for raw in env.store.queued_params_of("park_remote", op.entity, op.op_id)? {
        let name = serde_json::from_str::<Value>(&raw)
            .ok()
            .and_then(|p| p.get("name").and_then(Value::as_str).map(str::to_owned));
        if let Some(name) = name {
            if is_this_ops_park(env, op, &name)? {
                return Ok(true);
            }
        }
    }
    Ok(false)
}

/// Apply this computer's move to the server.
fn move_remote(
    env: &ExecEnv,
    op: &Op,
    to: Placement,
    from: Option<Placement>,
) -> Result<OpOutcome, ExecError> {
    let Some(mut entry) = require_entry(env, op.entity)? else {
        return Ok(OpOutcome::Overtaken(
            "the entry is no longer tracked".into(),
        ));
    };
    if op.entity.is_provisional() {
        return Ok(OpOutcome::Overtaken(
            "it does not exist on the server yet".into(),
        ));
    }
    // A retry asks the server where the entity is before deciding anything.
    // An earlier attempt of this op, or a park ahead of it in the round, may
    // have landed with its answer lost, and the record still names where the
    // last walk saw it. Read from the record, a park that landed unheard
    // after this op's own rename had landed looked like that rename, half
    // done: the move finished with the reparent alone and left the file under
    // the scratch name for good (hidden kill2 75122). And a first attempt
    // whose park is still queued asks too: the park ran this round and its
    // answer was lost, so this move would say it starts at a name the server
    // no longer has, and be refused as overtaken by its own park.
    if op.attempts > 0 || its_park_is_unanswered(env, op)? {
        if let Some((_, state)) = crate::pass::stat_all(env, &[op.entity])?.into_iter().next() {
            crate::pass::absorb_remote(env, op.entity, &state)?;
            if let Some(fresh) = env.store.get_entry(op.entity)? {
                entry = fresh;
            }
        }
    }
    // Where the server had this when the move was decided. If it has since put
    // it somewhere else, somebody else moved it and this op describes a journey
    // that no longer starts where it thought — so pushing it fights them for a
    // name their file may now hold. Reconcile settles move against move, and it
    // never gets the chance while a stale rename is retried into a refusal that
    // waiting cannot lift. The soak rig found it as a move_remote on twenty-one
    // attempts, still asking for a name another file had taken hours earlier.
    // Our own half-finished dance is not somebody else's move.
    //
    // The park below renames the entity to `.jd-swap-{this op's key}` as a step
    // inside this very operation. If the process dies between that step and the
    // ones after it, the next pass's index walk records the scratch name as
    // `entry.remote` — correctly, because that IS where the server has it. The
    // recovered op then arrives here, the guard sees `entry.remote` differing
    // from `from`, and drops the operation as overtaken. The park stands, the
    // naming pass reads the reserved prefix, and the entry self-locks
    // `Unsyncable(ReservedPrefix)` — skipped by every later pass, with the
    // user's file on the server under a name nobody chose and its real name
    // gone from the record too.
    //
    // The scratch name carries the key of the op that minted it, so the op can
    // recognise its own work and finish it. Checked before the guard, because
    // the guard is what destroys it.
    //
    // The planner's park is the same step taken early: `journal` names a
    // cycle-breaking park after the key of the move that finishes it, so the
    // finisher arrives here looking at a name that is its own -- whether the
    // park ran a moment ago or a pass boundary lies between them.
    //
    // And the same for a move HALF done. Rename and reparent are two calls,
    // and this op can die, or lose its answer, between them: the server then
    // holds the entity under the new name in the old folder, or under the old
    // name in the new one. Both are this op's own work, one call from
    // finished. Read as somebody else's move it stood down, the next pass
    // re-derived the move from the disk against a record whose agreement was
    // now a pass stale, and naming disowned the record for a name it no longer
    // held: the same bytes uploaded again beside the half-moved copy.
    // Pinned by `a_half_applied_move_is_finished_as_ours_after_a_kill`.
    //
    // Only on a retry, and only HALF done. A first attempt has done nothing
    // yet, so a half-shape it meets is somebody else's move that merely looks
    // like one -- a peer moving the file into the same folder under its old
    // name -- and that is the overtaken case below, exactly as before. And a
    // move the server has already completed (a lost answer to a move that
    // changed only the folder, say, where the half IS the whole) has nothing
    // left to finish: proceeding would write the agreement here, blind to
    // what stands at the new path on this disk, which the ordinary path
    // looks at before it agrees to anything.
    let ours_to_finish = is_this_ops_park(env, op, &entry.remote.name)?
        || (op.attempts > 0
            && entry.remote != to
            && from.as_ref().is_some_and(|f| {
                entry.remote == Placement { parent: f.parent, name: to.name.clone() }
                    || entry.remote == Placement { parent: to.parent, name: f.name.clone() }
            }));
    // And the same move WHOLE: the server completed it and the answer was
    // lost. Left Overtaken, the record kept the old placement while the rest
    // of the round -- the other half of a rename chain -- rightly took that
    // path, and the next scan read the newcomer's file there as this file's
    // edit and minted this file, standing at its new name, as a new one
    // beside itself (the reset's D2 blocker 2). The objection in the comment
    // above -- agreeing blind to what stands at the new path -- is answered
    // by looking: this file's own inode (never its bytes: a user may have
    // edited it since, and that is the scan's to read as an edit) standing
    // at the new path on this disk. Only the placement is agreed.
    //
    // Files only: a folder's completed move is re-derived from its
    // directory identity on the next pass. Not where the inode is unknown
    // (zero, or no stable ids): nothing then says the file there is this
    // one, and today's reading stands. Not for an encrypted file: the
    // server records its name as a sealed placeholder, so `entry.remote`
    // never equals the name this op asked for, and it stays Overtaken.
    let completed_here = !ours_to_finish
        && op.attempts > 0
        && op.entity.entity_type == EntityType::File
        && entry.remote == to
        && from.as_ref().is_some_and(|f| entry.synced_placement.as_ref() == Some(f))
        && match entry.own_file_id() {
            Some(_) => match path_for(env, &to)? {
                Placed::At(dest) => env.vfs.fingerprint(&dest)?.is_some_and(|fp| entry.owns(fp.identity())),
                Placed::Not(_) => false,
            },
            None => false,
        };
    if completed_here {
        entry.synced_placement = Some(to.clone());
        env.store.put_entry(&entry)?;
        return Ok(OpOutcome::Done);
    }
    if !ours_to_finish && from.as_ref().is_some_and(|f| entry.remote != *f) {
        return Ok(OpOutcome::Overtaken(
            "the server has moved it since this was planned".into(),
        ));
    }
    // The folder this is moving INTO may not exist on the server yet, and a
    // provisional id names nothing the server can look up. Uploading and
    // creating a folder both already wait for this; moving did not, and sent
    // the negative id as a real one. The server cannot honour it, the file
    // stays where it was, and the rename that follows then asks for a name its
    // old neighbours are still using — which comes back `name_taken`, the one
    // refusal this client waits on forever. The soak rig had it on sixteen
    // attempts with the destination folder still uncreated.
    // A destination with no server id yet was answered before this op was in
    // flight (`readiness`): waited for while the folder is coming, stood down
    // when nothing will ever answer to the provisional id.
    if let Some(not_sent) = sends_a_provisional_folder(to.parent) {
        return Ok(not_sent);
    }
    // On a volume that cannot say which file is which, a move is only this
    // record's if the file where it went is not identifiably another's: a
    // swap back after the scan leaves another record's file at the
    // destination, and moving the server's copy there names that file with
    // this record (plain2 75201; rule U, `specs/drive_weak_volume_identity.md`).
    // Its bytes decide, and only another record's: an edit made since the
    // scan is still this file, moved, and the next scan reads the edit.
    if op.entity.entity_type == EntityType::File && !env.vfs.personality().stable_file_identity {
        if let Placed::At(dest) = path_for(env, &to)? {
            if env.vfs.fingerprint(&dest)?.is_some() {
                let here = env.vfs.hash(&dest)?;
                if bytes_of_another_record(env, entry.id, &here)? {
                    return Ok(OpOutcome::Overtaken(
                        "the file where it was moved is another file; deciding again from what is there now".into(),
                    ));
                }
            }
        }
    }
    let t = op.entity.entity_type.to_string();

    // Where the server has it as this op's own steps leave it, said with every
    // call (`from_parent_id`, `from_name`): a move or rename another device
    // made after this one was decided is then refused as `moved_since`, not
    // put back unseen. The guard above sees only what this device has heard,
    // and a first attempt does not ask the server, so a peer's move landing
    // between the pass's look and this call was overwritten (rig run 2416).
    //
    // Seeded from where the op was decided against, never from the record:
    // every body is then a function of the op and its own landed steps, so a
    // call sent again is the same request under the same key (a different one
    // is refused as a reused key), and a retry that absorbed a peer's move into
    // the record does not vouch for it. A park of this op's own already
    // standing is where its name starts, the park itself then sending nothing.
    // No `from`, nothing is said, as before.
    let parked_already = is_this_ops_park(env, op, &entry.remote.name)?;
    let at = std::cell::RefCell::new(from.clone().map(|f| match parked_already {
        true => Placement { parent: f.parent, name: entry.remote.name.clone() },
        false => f,
    }));

    // Rename and reparent are separate calls, and a crash between them leaves
    // the entry renamed but not moved. That is a state the next round reads
    // correctly and finishes, which is why they do not need to be one call.
    // `attempt` keys the reparent as it keys the rename. The body names no
    // name, so a reparent after a rename to a conflict name is byte for byte
    // the request that was refused before it -- and the server stores a
    // refusal and replays it for the same key. Under one key the move was
    // refused once for the name, then replayed as refused a thousand times
    // while each attempt renamed the folder afresh: it stood under the
    // thousandth conflict name, never moved (soak run 1499).
    let reparent = |attempt: u32, stage: &str| -> Result<(), ExecError> {
        let mut body = json!({ "entity_type": t, "entity_id": op.entity.server_id });
        // `parent_id`, which is the only destination key `drive_move` declares.
        // Sending anything else is not a rejected request -- an undeclared key
        // is simply not read, so the move is taken as one to the drive root and
        // the file lands there. It succeeds, it is silent, and the file is gone
        // from where the user put it.
        body["parent_id"] = match to.parent {
            Some(p) => json!(p),
            None => Value::Null,
        };
        // 0 for the top: a null is read as nothing said.
        if let Some(seen) = at.borrow().as_ref() {
            body["from_parent_id"] = json!(seen.parent.unwrap_or(0));
        }
        let key = match attempt {
            0 => format!("{}-move{stage}", key_base(op)),
            n => format!("{}-move{stage}-n{n}", key_base(op)),
        };
        match env.api.action_idempotent("drive_move", body.clone(), &key) {
            Ok(_) => {}
            // A Fortress move that changes who reads its files is refused until
            // it carries their keys, naming each file, this device's own key to
            // it and the readers to wrap it to. A device holding the vault key
            // answers it and asks once more, under a key of its own (the body
            // differs, so the refused request's key cannot be reused). A device
            // that cannot -- no vault key here, a file it holds no key for, a
            // reader whose key cannot be sealed to yet -- leaves the refusal
            // standing, held until something changes, as before.
            Err(p) => match p.keys_needed().and_then(|files| wrap_for_new_readers(env, &files)) {
                Some(file_keys) => {
                    let mut keyed = body;
                    keyed["file_keys"] = file_keys;
                    env.api.action_idempotent("drive_move", keyed, &format!("{key}-keyed"))?;
                }
                None => return Err(p.into()),
            },
        }
        if let Some(seen) = at.borrow_mut().as_mut() {
            seen.parent = to.parent;
        }
        Ok(())
    };
    // An encrypted FILE has no plaintext name to send. Its name lives inside
    // the metadata blob, so renaming it means decrypting that blob, changing
    // one field, and encrypting it again under the same file key — the server
    // stores the result without ever learning either name. Sending the name
    // itself would hand over the one thing the whole arrangement exists to
    // keep, and the server refuses it outright.
    //
    // Folders are not encrypted this way: a vault folder's own name is
    // plaintext on the server, and only its contents are private.
    //
    // Sealed once, and remembered. The blob carries a fresh random nonce every
    // time it is built, so resealing on each attempt would send a different
    // request under one idempotency key -- which the server refuses, and which
    // is refused identically every time after, so the op retries for as long as
    // the computer is on. Any transport hiccup during a vault rename was enough
    // to trigger it.
    //
    // Only for a rename: a move alone sends no name, and resealing for it asked
    // the blob about a name the move does not change.
    //
    // It says which blob it was sealed from, as a plaintext rename says where
    // it was decided against: the server cannot read the name, so it is asked
    // whether the blob it holds is that one. Said on every sealed rename, an
    // owed move with no `from` too (a file set aside to make room): the blob
    // also names the content's hash, and a rename that names no base would put
    // back the details of content a new version has replaced, so the server
    // refuses one.
    let sealed_name = entry.is_encrypted && op.entity.entity_type == EntityType::File;
    let sealed_body = if sealed_name && entry.remote.name != to.name {
        let params: Value = serde_json::from_str(&op.params).unwrap_or_else(|_| json!({}));
        let stored = params.get("sealed_name").and_then(Value::as_str).map(str::to_owned);
        let (blob, base) = match stored {
            Some(blob) => (blob, params.get("sealed_from").and_then(Value::as_str).map(str::to_owned)),
            None => {
                let seen = at.borrow().as_ref().map(|seen| seen.name.clone());
                match reseal_metadata(env, &entry, &to.name, seen.as_deref())? {
                    Ok((blob, base)) => {
                        let mut params = params;
                        params["sealed_name"] = json!(blob);
                        params["sealed_from"] = json!(base);
                        env.store.set_op_params(op.op_id, &params.to_string())?;
                        (blob, Some(base))
                    }
                    Err(why) => return Ok(why),
                }
            }
        };
        let mut body = json!({
            "entity_type": t,
            "entity_id": op.entity.server_id,
            "encrypted_metadata": blob,
        });
        if let Some(base) = base {
            body["from_metadata_sha256"] = json!(base);
        }
        Some(body)
    } else {
        None
    };
    // `attempt` 0 asks for the planned name under the op's own key; each
    // later attempt asks for a conflict name under a key of its own, for the
    // reason the folder create gives: a key is a promise that the request
    // behind it does not change.
    // A rename out of this op's own park is a request of its own: the park
    // can land AFTER this op's rename did -- a park retried and answered too
    // late -- and the rename sent again under the key it already used is
    // replayed, not applied.
    let out_of_its_park = parked_already;
    // `stage` names where in the sequence a call stands: empty for the first
    // order, or after the step that came before it. A rename retried after a
    // reparent is not the request that was refused before it, whatever its
    // body says, and the server replays a stored refusal for the same key --
    // so the fallback's rename asked again under the first rename's key was
    // refused for ever by an answer about a neighbour it had already left.
    let rename = |wanted: &str, attempt: u32, stage: &str| -> Result<(), ExecError> {
        // A sealed name says nothing: the server's title for it is its
        // placeholder, whatever it is called.
        let body = match &sealed_body {
            Some(body) => body.clone(),
            None if sealed_name => {
                return Err(ExecError::Contract("an encrypted file's rename was not sealed".into()));
            }
            None => {
                let mut body = json!({
                    "entity_type": t,
                    "entity_id": op.entity.server_id,
                    "name": wanted,
                });
                if let Some(seen) = at.borrow().as_ref() {
                    body["from_name"] = json!(seen.name);
                }
                body
            }
        };
        let step = if out_of_its_park { "unpark" } else { "rename" };
        let key = match attempt {
            0 => format!("{}-{step}{stage}", key_base(op)),
            n => format!("{}-{step}{stage}-n{n}", key_base(op)),
        };
        env.api.action_idempotent("drive_rename", body, &key)?;
        if let Some(seen) = at.borrow_mut().as_mut() {
            seen.name = wanted.to_string();
        }
        Ok(())
    };
    // The way through when both intermediate states are occupied: step aside
    // into a name nothing can be using. `.jd-` is refused for real files, so a
    // swap name cannot collide with a user's file even deliberately, and it is
    // the same device the rename planner uses to break a cycle of renames.
    //
    // An encrypted file is left out. Its name lives inside a sealed blob, and
    // parking it would mean two extra reseals to hide a name the server never
    // learns anyway — so it takes the ordinary two orders and, if both are
    // refused, goes back to the planner.
    let park = || -> Result<(), ExecError> {
        if entry.is_encrypted && op.entity.entity_type == EntityType::File {
            return Err(ExecError::Contract(
                "an encrypted file cannot be parked under a scratch name".into(),
            ));
        }
        // Already standing aside under this op's own name: the planner's park,
        // being finished now. Asking the server for the name it has is noise.
        if is_this_ops_park(env, op, &entry.remote.name)? {
            return Ok(());
        }
        let scratch = crate::order::tagged_swap_name(
            &env.store.park_tag(&op.idempotency_key)?,
            &op.idempotency_key,
        );
        let mut body = json!({
            "entity_type": t,
            "entity_id": op.entity.server_id,
            "name": scratch,
        });
        if let Some(seen) = at.borrow().as_ref() {
            body["from_name"] = json!(seen.name);
        }
        env.api.action_idempotent("drive_rename", body, &format!("{}-park", key_base(op)))?;
        if let Some(seen) = at.borrow_mut().as_mut() {
            seen.name = scratch;
        }
        Ok(())
    };

    let reparenting = entry.remote.parent != to.parent;
    let renaming = entry.remote.name != to.name;
    // Both. Two calls means one intermediate state, and there is no order
    // that cannot land in an occupied one: move first and the OLD name
    // arrives among the destination's siblings; rename first and the NEW
    // name arrives among the old neighbours. Neither can be assumed free —
    // a contested name is usually the whole reason for the rename.
    //
    // So it takes the order that puts the chosen name in the place it was
    // chosen for. A conflict copy's name is picked from what the
    // destination already holds, which says nothing about the folder it is
    // leaving, so renaming first is the half that was actually checked. If
    // the old neighbours refuse it, the other order gets its turn.
    //
    // Moving first unconditionally is what this used to do, and the server
    // that let it — the mock, not the real one — hid it completely. Against
    // a server that refuses, every combined move-and-rename out of a folder
    // whose name the destination also used stalled: fifteen seeds of a
    // fifteen-hundred-seed sweep, all of them this.
    //
    // Both can be occupied at once, and then neither order works while the
    // destination the file is actually going to sits free. Stepping aside
    // into a scratch name first costs one extra call and always works, so it
    // is the last resort rather than the rule.
    //
    // Gated on `may_be_about_the_name` rather than `name_taken`, so a
    // server that refuses in prose alone still reaches all three orders.
    // Read strictly, a refusal with no marker skips every branch here and
    // falls out to the caller, which drops the operation and leaves the
    // record exactly as it was -- and the next pass derives the identical
    // move from the same disk, for ever. Sweep seed 90664 is that, and the
    // soak rig ran into the same thing against a real core whose
    // folder-rename branches sent no marker. Each order below is verified
    // by the server taking or refusing its own call, so trying them on a
    // refusal that was about something else costs three calls and ends in
    // the same place.
    let orders = |wanted: &str, attempt: u32| -> Result<(), ExecError> {
        match (reparenting, renaming || attempt > 0) {
            (true, true) => match rename(wanted, attempt, "") {
                Ok(()) => reparent(attempt, "")?,
                Err(ExecError::Proto(p)) if may_be_about_the_name(env, &p) => match reparent(attempt, "-first") {
                    Ok(()) => rename(wanted, attempt, "-after-move")?,
                    Err(ExecError::Proto(p)) if may_be_about_the_name(env, &p) => {
                        park()?;
                        reparent(attempt, "-after-park")?;
                        rename(wanted, attempt, "-after-park")?;
                    }
                    Err(e) => return Err(e),
                },
                Err(e) => return Err(e),
            },
            (true, false) => reparent(attempt, "")?,
            (false, true) => rename(wanted, attempt, "")?,
            (false, false) => {}
        }
        Ok(())
    };
    // The name the plan chose may be spoken for on the server by something
    // this device cannot see -- a sibling made on another device that has not
    // reached this store, most often a folder created at the same name the
    // user gave a directory here. Every order above ends at the same refusal,
    // and a refused name is a plan gone out of date, so the op was dropped
    // for the next pass to choose again: the pass then read the same disk
    // against the same record and derived the same move, for ever, with
    // nothing queued and nothing raised (clean2 75415: the user renamed the
    // vault's directory to a name a peer's plain folder held on the server).
    //
    // The engine already answers this at the create and the upload: land
    // beside the occupant under a conflict name, then bring the disk along.
    // The move takes the same answer. A name taken by something THIS device
    // is renaming away is the one temporary case, and that one waits.
    //
    // Only in answer to a refusal, never ahead of one, for the reason the
    // create gives: a retry of a move whose answer was lost has to ask for
    // the SAME name to be replayed as the same request. An encrypted FILE's
    // name is sealed into the request itself, so it takes the ordinary
    // orders and no conflict name.
    let mut attempt = 0u32;
    let mut wanted = to.name.clone();
    loop {
        match orders(&wanted, attempt) {
            Ok(()) => break,
            // Moved or renamed by somebody else after this was decided, and
            // the server said so rather than let this put it back. The next
            // pass hears their change and settles the halves as changes made
            // on both sides are settled: the server's value for a half both
            // changed, said in the issues panel.
            Err(ExecError::Proto(p)) if p.moved_since() => {
                return Ok(OpOutcome::Overtaken(
                    "the server has moved it since this was planned".into(),
                ));
            }
            Err(ExecError::Proto(p)) if p.name_taken() && !sealed_name && attempt < 1000 => {
                if held_by_a_rename_this_device_owes(env, op.entity, &wanted, to.parent)? {
                    return waits_after_a_refusal(env, op, "the name is spoken for by something this device is renaming");
                }
                attempt += 1;
                wanted = (env.conflict_name)(&to.name, attempt);
            }
            // A refusal that would not say why. It may be the name; nothing
            // here can tell. The create and the upload step aside under a
            // conflict name on it, and the move did not: it was dropped, the
            // record stayed at its old path with nothing queued, and the next
            // scan -- the evidence for the move gone -- read a stranger's bytes
            // at that path as the file's edit (the reset's C12, frozen 111120:
            // a true move against a server that refuses in prose alone).
            //
            // Capped as the create caps it: a refusal really about something
            // else costs two calls and ends where it did. The wait for a name
            // this device is renaming away is asked first, as the marked arm
            // asks it -- stepping around a collision that resolves itself mints
            // a conflict name on every device for a trade that needed none.
            //
            // FILES only. A withdrawn FOLDER move loses nothing: the disk still
            // wears the new name, and the next pass re-derives the rename from
            // the folder's directory identity and completes it once the name
            // frees up -- stepping aside would leave a permanent conflict name
            // for a collision that clears (pinned by
            // `a_rename_refused_onto_a_siblings_name_is_re_derived_once_the_name_frees_up`).
            // A withdrawn FILE move loses the scan's evidence: nothing
            // re-derives it by identity, and the stranger's bytes are read as
            // the file's edit.
            //
            // Not for an encrypted file, as the marked arm is not: its name is
            // sealed into the request and is `enc-{id}` on the server, which no
            // sibling holds, so a refusal of it is not about a name and a
            // conflict name would change nothing; it is withdrawn as before.
            Err(ExecError::Proto(p))
                if refused_without_saying_why(env, &p)
                    && op.entity.entity_type == EntityType::File
                    && !sealed_name
                    && attempt < 2 =>
            {
                if held_by_a_rename_this_device_owes(env, op.entity, &wanted, to.parent)? {
                    return waits_after_a_refusal(env, op, "the name is spoken for by something this device is renaming");
                }
                // As the upload does: a conflict name this device already
                // knows the server holds earns the same refusal, and two such
                // tries were the whole budget (kill2 75104 on a stick).
                let taken = names_the_server_has(env, to.parent)?;
                attempt += 1;
                let mut n = attempt;
                wanted = loop {
                    let candidate = (env.conflict_name)(&to.name, n);
                    if !taken.iter().any(|t| *t == candidate) || n > attempt + 1000 {
                        break candidate;
                    }
                    n += 1;
                };
            }
            // A FOLDER refused in prose is withdrawn, as the arm above says,
            // and re-derived until its name frees up -- except where this
            // device knows what holds it: a live folder the server keeps at
            // that name, which this device is not renaming away. Then the wait
            // can last for ever: the occupant's own arrival here waits for
            // this folder's directory to leave the name, and this folder waits
            // for the occupant to leave the server's -- two devices that
            // rotated the same folders at once, refused and re-derived every
            // pass (kill2 75140, plat3 75636, and five more of the ring). It
            // steps aside under a conflict name, as a marked refusal does, at
            // the same cost: a holder a peer was about to rename away leaves a
            // conflict name behind that waiting would not have.
            Err(ExecError::Proto(p))
                if refused_without_saying_why(env, &p)
                    && op.entity.entity_type == EntityType::Folder
                    && attempt < 2
                    && a_folder_the_server_keeps_holds(env, op.entity, &wanted, to.parent)?
                    && !held_by_a_rename_this_device_owes(env, op.entity, &wanted, to.parent)? =>
            {
                let taken = names_the_server_has(env, to.parent)?;
                attempt += 1;
                let mut n = attempt;
                wanted = loop {
                    let candidate = (env.conflict_name)(&to.name, n);
                    if !taken.iter().any(|t| *t == candidate) || n > attempt + 1000 {
                        break candidate;
                    }
                    n += 1;
                };
            }
            Err(e) => {
                if attempt == 0 {
                    record_a_landed_rename(env, entry.id, at.borrow().as_ref(), &to.name)?;
                }
                return Err(e);
            }
        }
    }
    let asked_for = to.name.clone();
    let to = Placement { parent: to.parent, name: wanted };
    // The server took a conflict name, so the disk follows it: the move was
    // derived from this disk, which already wears the planned name. Left
    // there, the record would say one thing and the disk another, and the
    // next scan would read the gap as the user renaming it back and push the
    // refused name again. Server first, then disk, then the record.
    //
    // Only this entity's OWN directory or file follows, by identity. What
    // stands at the planned path now is not necessarily what the move was
    // derived from: an op earlier in the same pass can have put something
    // else there -- the server's move of the vault into this name, with the
    // room-making stepping this folder's directory aside (clean2 74023: the
    // desktop rotated the three rings while the server carried the laptop's
    // swap; the plain ring's refused move then renamed the VAULT's directory
    // to the plain folder's conflict name, and the sealed file inside went
    // up in the clear under it). A directory carrying another id is not
    // this folder's, however it is named, and is left where it is: the
    // record takes the server's name and the next scan finds this folder's
    // own directory wherever it stands, by identity. Where either side does
    // not know the id, today's rule: the thing at the planned path is what
    // the move was about.
    if attempt > 0 {
        if let (Placed::At(from), Placed::At(dest)) = (
            path_for(env, &Placement { parent: to.parent, name: asked_for.clone() })?,
            path_for(env, &to)?,
        ) {
            // A folder by its directory's id (its agreement's fingerprint), a
            // file by its own file.
            let its_own = match entry.id.entity_type {
                EntityType::Folder => {
                    let own = entry.synced_fingerprint.map(|fp| fp.file_id).filter(|id| *id != 0);
                    match (own, env.vfs.directory_id(&from)?.filter(|id| *id != 0)) {
                        (Some(own), Some(here)) => own == here,
                        _ => !nothing_at(env, &from)?,
                    }
                }
                EntityType::File => match (entry.own_file_id(), env.vfs.fingerprint(&from)?) {
                    (Some(_), Some(here)) if here.file_id != 0 => entry.owns(here.identity()),
                    _ => !nothing_at(env, &from)?,
                },
            };
            if from != dest && its_own {
                make_room(env, &dest, None, &op.idempotency_key)?;
                env.vfs.rename(&from, &dest)?;
            }
        }
        env.store.raise_issue(
            Some(entry.id),
            "kept_aside",
            &format!(
                "{asked_for} was already taken on the server, so this is now {}",
                to.name
            ),
            (env.now_ms)() as i64,
        )?;
    }

    // Where it ACTUALLY is, when this op has been tried before — the calls above
    // may have been idempotent replays describing a journey the server has
    // since taken further. See server_view_after_retry.
    match server_view_after_retry(env, op, entry.id)? {
        Some(state) if state.deleted => {
            entry.remote_deleted = true;
            env.store.put_entry(&entry)?;
            return Ok(OpOutcome::Done);
        }
        // The answer comes back in the SERVER's language, and for an encrypted
        // file that language has no name in it: the stored title is
        // `enc-{content id}` for the life of the file, and the real name lives
        // sealed in the metadata blob beside it. Recording the answer whole
        // therefore writes the placeholder into the agreement -- and
        // `local_placement` prefers the agreement over everything else, so from
        // that moment the user's file IS called `enc-...`. The next download
        // lands under that name, the scan meets a file no entry knows, and the
        // engine offers it back to the server as a brand new file whose real
        // name is another file's placeholder: a name the vault exists to keep
        // secret, stored in the clear.
        //
        // The blob rides along with the stat, so opening it here recovers the
        // name exactly as the change feed does. The upload path already states
        // this rule; this is the other place that adopts a server view, and it
        // has to obey it too.
        Some(state) => {
            // The blob rides along with the stat, but opening it needs the
            // vault -- and the vault can be locked by the time a queued op is
            // retried, because the skip that gates PLANNING does not gate the
            // queue. Adopting anyway would put the placeholder into the
            // agreement exactly as before, and nothing re-stats an entry that
            // reads as settled, so it would never repair itself.
            //
            // So it waits, which is what every other wait in this engine does.
            // Scoped to files: a folder inside a vault wears its real name on
            // the server and has no blob to open, so asking it to produce one
            // would be a wait with nothing to wait for.
            entry.remote = state.placement.clone();
            let opened = crate::pass::open_metadata(env, &mut entry, &state);
            if entry.id.entity_type == EntityType::File && state.is_encrypted && !opened {
                // Nothing has been written down: `entry` is this call's own
                // copy and the store is only touched below.
                return Ok(OpOutcome::Retry(
                    "the vault is not open, so the server's answer cannot be read \
                     back into the file's real name"
                        .into(),
                ));
            }
        }
        None => entry.remote = to,
    }
    // A park is one step inside another operation, not a place the two sides
    // agreed on, and it is recorded as `remote` alone: that IS where the server
    // has the file. Written into the agreement it would take the real name
    // with it, and the recovery in `pass` that puts an abandoned park back
    // "where both sides last agreed" would find only the scratch name there.
    // The disk still wears the real name too, so the spelling stays.
    //
    // The same for a put-back the pass queued for an abandoned park: it is a
    // rename on the SERVER, of something the disk has not followed -- the
    // park may stand in another folder from the one the agreement names, or
    // go back under the next free name. Written into the agreement it says
    // the directory is already there, and the pass then reads the directory
    // where it really is as the user moving it back (or, once its parent's
    // trash has taken it, as the user deleting it: the server's copy followed
    // into the trash, estate seed 16062180). Recorded as `remote` alone, the
    // ordinary local move brings the disk along next pass.
    let disk_follows = serde_json::from_str::<Value>(&op.params)
        .ok()
        .and_then(|p| p.get("disk_follows").and_then(Value::as_bool))
        .unwrap_or(false);
    if op.kind != "park_remote" && !disk_follows {
        // Not for a record whose download has not landed: it agrees on
        // nothing here, and its rename moves the server alone. Agreed here,
        // it read as having held its new name already: a file the user saved
        // there while the download was landing was taken as its edit rather
        // than met as a stranger, and that file's next move carried the
        // record -- every device's copy -- into a folder no one put it in
        // (plat3 95640).
        if !(entry.synced_placement.is_none() && entry.status == LocalStatus::PendingDownload) {
            entry.synced_placement = Some(entry.remote.clone());
        }
        // A rename this device derived from its own disk says the file wears
        // the new name byte for byte, and the server now calls it that too.
        // Any spelling written down earlier is not a fact about the disk any
        // more. Kept, it would send the next scan looking for the file under a
        // name it no longer has -- and edited bytes are then found by neither
        // path nor content, which reads as a deletion plus a stranger. A
        // reparent alone changes no name and keeps its mapping.
        if renaming || attempt > 0 {
            entry.local_name = None;
        }
    }
    if entry.status == LocalStatus::Synced || entry.synced_content.is_some() {
        entry.status = LocalStatus::Synced;
    }
    env.store.put_entry(&entry)?;
    Ok(OpOutcome::Done)
}

/// Apply the server's move to this computer.
///
/// `source` is where the plan says the file actually is, which is not always
/// where the agreement says. When both sides moved the same file the server
/// wins — and the file is still sitting wherever this computer's user put it.
/// Looking only at the agreed path finds nothing, and the move then fails every
/// round forever, because nothing about that situation changes on its own.
/// Is this kind of thing standing at that path?
///
/// `fingerprint` answers only for a regular FILE: handed a directory it returns
/// `None`, which is indistinguishable from "there is nothing here". So every
/// question of the form "is it there?" asked about something that might be a
/// folder has to be asked by kind, or it gets a confident no about a directory
/// that is plainly on disk -- and the caller then acts on a lie.
///
/// Two of those lies lived in `move_local`. Choosing between a planned and an
/// agreed starting point tested both candidates with `fingerprint`, so for a
/// folder both tests were dead and the planned path was always taken, blindly,
/// which is the thing that choice exists to avoid. And the replay guard below
/// -- already at the destination, so the move landed and only the answer was
/// lost -- was dead for the same reason, which turned a repeated folder move
/// into an error that no amount of retrying could ever clear.
fn is_at(
    env: &ExecEnv,
    kind: EntityType,
    path: &std::path::Path,
) -> Result<bool, ExecError> {
    Ok(match kind {
        EntityType::File => env.vfs.fingerprint(path)?.is_some(),
        EntityType::Folder => env.vfs.read_dir(path).is_ok(),
    })
}

fn move_local(
    env: &ExecEnv,
    op: &Op,
    to: Placement,
    source: Option<Placement>,
) -> Result<OpOutcome, ExecError> {
    let Some(mut entry) = require_entry(env, op.entity)? else {
        return Ok(OpOutcome::Overtaken(
            "the entry is no longer tracked".into(),
        ));
    };
    // Belt and braces beside the cancellation in `pass`. Naming may have parked
    // this entry because the destination cannot hold its name, and an op that
    // ran anyway would land on the occupied name and `make_room` would move a
    // file nobody touched out of the way. Dropped quietly: the park is already
    // a visible statement with an issue of its own.
    if matches!(entry.status, LocalStatus::Unsyncable(_)) {
        return Ok(OpOutcome::Overtaken(
            "the destination cannot hold this name".into(),
        ));
    }
    let agreed = local_path(env, &entry)?;
    let planned = match &source {
        Some(p) => Some(path_for(env, p)?),
        None => None,
    };
    // Prefer whichever candidate a file is actually at. Either can be stale,
    // and trusting one blindly is how a move retries against a path nothing has
    // been at for hours.
    let planned_at = planned.as_ref().and_then(Placed::path).cloned();
    let agreed_at = agreed.path().cloned();
    // A parked entry is at its scratch name and nowhere else: the path the
    // plan named is the one it stepped out of, and something else may be
    // standing there by now -- the folder it stepped aside FOR. Its record
    // says where it is; that is read first.
    let parked = entry
        .local_name
        .as_deref()
        .is_some_and(|n| n.starts_with(crate::order::SWAP_PREFIX));
    let from = match (planned_at, agreed_at) {
        (_, Some(a)) if parked && is_at(env, op.entity.entity_type, &a)? => a,
        (Some(p), _) if is_at(env, op.entity.entity_type, &p)? => p,
        (_, Some(a)) if is_at(env, op.entity.entity_type, &a)? => a,
        (Some(p), _) => p,
        (_, Some(a)) => a,
        // Neither candidate can be placed, so say which condition stopped us.
        // Assuming the volume is gone is how an untracked ancestor came to be
        // retried forever against something no retry can mend.
        _ => {
            let why = planned
                .and_then(Placed::reason)
                .or_else(|| agreed.reason())
                .unwrap_or(Unplaced::SyncFolderGone);
            if matches!(why, Unplaced::AncestorMissing) {
                // The record of where this file sits here hangs off a folder
                // this device has stopped tracking, so it cannot be turned into
                // a path — not now and not on any later attempt, because
                // nothing is going to put that folder back.
                //
                // Reporting the move overtaken and leaving the record alone is
                // what makes that permanent: the next pass reads the same
                // unusable placement, plans the same move, and gets the same
                // answer. It costs no error and no queued work, so nothing
                // shows it, and the device simply never goes quiet again.
                //
                // Forgetting where it was says the true thing — this file has
                // no known place on this disk — and leaves the entry to be
                // materialized fresh at the place the server now has it.
                //
                // The whole agreement goes, not just the placement. Half of one
                // is worse than none: an entry still holding a content
                // agreement reads as established, an established entry's remote
                // side reads as unchanged, and the pass then has nothing to do
                // about a file that is not on this disk at all. It would go
                // quiet — correctly, by its own lights — while silently short a
                // file.
                // Only for a file. Its bytes are on the server, so forgetting
                // where it used to be costs a download and settles the matter.
                //
                // A folder has no bytes to come back. What it has is a
                // directory on this disk with the whole subtree inside it, and
                // "materialize it fresh" means CREATE A SECOND ONE -- an empty
                // folder at the server's current name, recorded as agreed,
                // while the original and everything under it sits at the old
                // name belonging to nothing. Both devices then report
                // themselves settled and the audit disagrees with them, which
                // is what the rig had: one entity, two create_local_folder ops
                // and a move, and `Sub 3/Sub 6` stranded under a parent name
                // that had been superseded hours earlier.
                //
                // So the placement stays. If the ancestor never comes back the
                // entry is stranded, which `sweep_stranded_entries` counts and
                // answers with an index walk -- the escape hatch built for
                // exactly this. If it does come back, the placement is still
                // known and reconcile plans the rename it should have planned.
                if op.entity.entity_type == EntityType::File {
                    entry.synced_placement = None;
                    entry.synced_fingerprint = None;
                    // No known place here means no file here to call its own.
                    entry.own_file = None;
                    entry.synced_content = None;
                    entry.synced_remote_content = None;
                    entry.status = LocalStatus::PendingDownload;
                    env.store.put_entry(&entry)?;
                }
            }
            return Ok(why.outcome());
        }
    };
    // On a volume with no file ids the file standing at the path is this
    // record's only as far as its bytes say. Saved over mid-pass and taken up
    // as another record's file (a landing, a creation) before this move ran,
    // it is that record's now, and moving it along with this one carried the
    // other record's file into this one's new folder (FAT plat3 75419).
    if op.entity.entity_type == EntityType::File && env.vfs.personality().positional_file_ids {
        if let Some(fp) = env.vfs.fingerprint(&from)? {
            let owners = owners_here(env, &from, fp, true)?;
            if !owners.is_empty() && !owners.iter().any(|o| o.id == entry.id) {
                return Ok(OpOutcome::Overtaken(
                    "the file here is another record's now; deciding again from what is there".into(),
                ));
            }
        }
    }
    // On a volume whose ids hold, a file at the path with an id other than
    // the record's own is another file: one the user saved over this one
    // after the scan, whoever owns it yet. Its id says so with no birth to
    // back it -- two files never share an id at once -- and the move stands
    // down for the next scan to read the save. Moved, a save made as a
    // download landed was carried into the folder this record was going to,
    // a folder the user never put it in (hidden plat3 75419; the positional
    // case above is the same seed on a FAT stick).
    if op.entity.entity_type == EntityType::File && !env.vfs.personality().positional_file_ids {
        if let (Some(own), Some(fp)) = (entry.own_file_id().filter(|id| *id != 0), env.vfs.fingerprint(&from)?) {
            if fp.file_id != 0 && fp.file_id != own {
                return Ok(OpOutcome::Overtaken(
                    "the file here is another file; deciding again from what is there now".into(),
                ));
            }
        }
    }
    let dest = match path_for(env, &to)? {
        Placed::At(p) => p,
        Placed::Not(why) => return Ok(why.outcome()),
    };
    // Into its folder's own directory, as a download lands
    // (`not_its_folders_directory`): a peer's move into a folder whose
    // directory the user had just swapped with the vault's put a plain file
    // in the vault (plat3 75424).
    if let Some(why) = not_its_folders_directory(env, to.parent, &dest)? {
        return Ok(OpOutcome::Overtaken(why.into()));
    }
    // Has this already happened, with only the answer lost? Ask before touching
    // anything. `make_room` is about to treat whatever stands at the destination
    // as an impostor and move it aside, and for a folder it has no way to
    // recognise its own arrival -- for a file it compares the content hash and
    // steps back, but a directory has no hash to compare. So a replayed folder
    // move made a conflict copy of the folder out of the folder itself, and left
    // the real one wearing the copy's name.
    //
    // Source gone AND the destination occupied is the replay's signature. While
    // the source is still on disk this cannot fire, so an unrelated rival
    // holding the destination name is still moved aside exactly as before.
    // Into a folder that is not on this disk yet. Its path would resolve by
    // the server's name alone, which is whatever directory happens to wear
    // that name here -- this entry's own, when the server replaced the folder
    // with a namesake and moved this one inside it. Nothing to do until the
    // folder exists, and waiting here keeps this entry busy so the round
    // never plans the park that would let the folder be created: the op
    // stands down and the next round plans both, in order.
    //
    // Not for an entry whose park is this plan's own: the folder's create is
    // queued ahead of this finisher, and if the create is still being retried
    // the finisher waits with it. Standing down would leave the park with no
    // operation open on it, which reads as abandoned: judged, swept, and the
    // folder downloaded again.
    //
    // Asked of the PLAN, not of the disk. The scratch name appears only once
    // the park has landed, and park, create and finisher are three ops that
    // fail independently -- refuse the park's rename once and this finisher
    // runs first, sees an ordinary name, stands down as overtaken and is
    // dropped; the park lands a pass later with nothing left to finish it.
    // For a file the give-up that follows costs a re-download, which is the
    // case it was designed for. For a FOLDER it trashes the directory with
    // everything inside it, and the next scan pushes every child's deletion
    // to the server. So a park still queued counts exactly as much as one
    // already worn. Reviewer probe p2.
    let park_queued = env
        .store
        .queued_ops()?
        .iter()
        .any(|o| o.kind == "park_local" && o.entity == entry.id);
    let parked_here = park_queued
        || entry
            .local_name
            .as_deref()
            .is_some_and(|n| n.starts_with(crate::order::SWAP_PREFIX));
    // A finisher whose own park has not landed -- refused, retrying -- waits
    // for it. Run first, it moved the folder straight from its old name to the
    // new one, where the other folder of the swap still stood waiting for the
    // park, and made room by setting that one aside under a conflict name.
    if op.kind == "move_local" && park_queued {
        return Ok(OpOutcome::Retry("its park has not landed yet".into()));
    }
    if let Some(p) = to.parent {
        if let Some(parent) = env.store.get_entry(EntityId::folder(p))? {
            if parent.synced_placement.is_none() && parent.stand_in.is_none() {
                if parked_here {
                    return Ok(OpOutcome::Retry(
                        "the folder it is going into is not on this disk yet".into(),
                    ));
                }
                return Ok(OpOutcome::Overtaken(
                    "the folder it is going into is not on this disk yet; planning again".into(),
                ));
            }
        }
    }
    // A folder cannot be moved into its own subtree: the server's tree got
    // there by moving what is inside it out first, and this device applies
    // that move first too. Asked out of order -- the planner orders moves by
    // ancestry, this is the belt to its braces -- it waits for the subtree
    // to move out rather than asking the disk for something no filesystem
    // does, and rather than writing an agreement that says a folder sits
    // inside itself. Estate seed 21093056.
    //
    // But first: whose directory is that? `from` was chosen because a directory
    // stands at that path, and a directory carries no identity to check -- so
    // when a namesake has taken the old name over, `from` is the NAMESAKE's
    // directory and every test from here down is made against it. The subtree
    // refusal reads this folder as moving inside itself and waits for contents
    // that are not its to leave; the rename, if it got that far, would carry
    // the namesake's directory away.
    //
    // The disk cannot answer it, so a record is asked, exactly as
    // `create_local_folder` asks before adopting a directory: a folder that
    // holds a directory by its own agreement, at this path, owns what stands
    // here. Overtaken rather than retried, because no amount of waiting hands
    // the directory over -- only the next round, deciding again from the whole
    // tree, can place this entity.
    //
    // Estate v30 seed 26090313 sat on the subtree refusal at three hundred and
    // forty-one attempts. Asking the disk instead ("is the destination already
    // there?") looked like it fixed the seed and did not: for an entry with
    // nothing agreed, `local_path` falls back to the REMOTE placement, so its
    // own path IS the destination by construction and the test collapsed to
    // "is a directory there" -- the very question that cannot be answered.
    // What it read was a directory `download` had minted on the way to a file.
    //
    // The directory CAN answer it now, where both it and the record know
    // their identity (`specs/drive_directory_identity.md`, the reset's WP2):
    // the directory at `from` carrying this folder's own id is this folder's,
    // whatever any other record's placement says -- records lag the disk by
    // a pass after a name trade, and reading them here refused a folder its
    // own directory for ever (clean2 74033: the server's move of the plain
    // ring, its source directory judged another folder's by a stale
    // placement, overtaken every pass). A directory carrying a DIFFERENT id
    // is not this folder's, however the records read. Where either side
    // does not know, the records decide as they did.
    // The id read at `from` is the directory this op moves, and it is what
    // the landing records as the folder's identity below.
    let mut directory_moved: Option<u64> = None;
    if entry.id.entity_type == EntityType::Folder && from != dest {
        let mine = entry.synced_fingerprint.map(|fp| fp.file_id).filter(|id| *id != 0);
        let there = env.vfs.directory_id(&from)?.filter(|id| *id != 0);
        directory_moved = there;
        match (mine, there) {
            (Some(mine), Some(there)) if mine == there => {}
            (Some(_), Some(_)) => {
                return Ok(OpOutcome::Overtaken(format!(
                    "{} is not this folder's directory; deciding again from what is there now",
                    from.display(),
                )));
            }
            _ => {
                for other in env.store.every_entry()? {
                    if other.id == entry.id
                        || other.id.entity_type != EntityType::Folder
                        || other.remote_deleted
                        || (other.synced_placement.is_none() && other.stand_in.is_none())
                    {
                        continue;
                    }
                    if let Placed::At(theirs) = local_path(env, &other)? {
                        if theirs == from {
                            return Ok(OpOutcome::Overtaken(format!(
                                "{} belongs to another folder; deciding again from what is there now",
                                from.display(),
                            )));
                        }
                    }
                }
            }
        }
    }
    if entry.id.entity_type == EntityType::Folder && from != dest && dest.starts_with(&from) {
        return Ok(OpOutcome::Retry(
            "it is being moved into its own subtree; waiting for what is inside to move out".into(),
        ));
    }
    let landed = from != dest
        && !is_at(env, entry.id.entity_type, &from)?
        && is_at(env, entry.id.entity_type, &dest)?;
    if from != dest && !landed {
        // The file this op moves is this record's own (T1-D). A swap in the
        // pass can have put another file at the path the plan read, and the
        // rename would carry that one off under this record's name -- a park
        // too, which is a rename. The record's own file stands elsewhere, and
        // the next scan finds it there by its identity.
        if let Some(own) = trusted_own_file(env, &entry) {
            if env.vfs.fingerprint(&from)?.is_some_and(|here| here.identity() != own) {
                return Ok(OpOutcome::Overtaken(format!(
                    "{} is another file; deciding again from what is there now",
                    from.display(),
                )));
            }
        }
        // The file at the destination is one this device is about to trash:
        // the server replaced it with this one. Setting it aside instead would
        // hand it a conflict name, and the trash would then find nothing at
        // its path. It goes first.
        if entry.id.entity_type == EntityType::File {
            for queued in env.store.queued_ops()? {
                if queued.kind != "trash_local" || queued.entity == entry.id {
                    continue;
                }
                let Some(going) = env.store.get_entry(queued.entity)? else { continue };
                if matches!(local_path(env, &going)?, Placed::At(p) if p == dest) {
                    return Ok(OpOutcome::Retry(
                        "the file at that name is being moved to the trash first".into(),
                    ));
                }
            }
        }
        // And what stands there is one this device is parking out of the way,
        // its park refused and retrying: a swap's first step, which waits on
        // nothing. It goes first too. Made room for instead, a folder's own
        // directory was set aside under a conflict name with its record
        // following it, the swap's finisher no longer found it, and the next
        // pass made the folder afresh and trashed the files left in the old
        // directory -- one refused rename losing a file (a two-folder swap
        // applied here).
        for queued in env.store.queued_ops()? {
            if queued.kind != "park_local" || queued.entity == entry.id {
                continue;
            }
            let Some(going) = env.store.get_entry(queued.entity)? else { continue };
            if matches!(local_path(env, &going)?, Placed::At(p) if p == dest) {
                return Ok(OpOutcome::Retry(
                    "what stands at that name is being moved out of the way first".into(),
                ));
            }
        }
        // A rename lands on top of whatever is at the destination. If that is
        // something nobody has uploaded, this is the moment it would disappear.
        let moving = env
            .vfs
            .fingerprint(&from)?
            .and_then(|fp| {
                env.store
                    .cached_hash(fp, env.vfs.personality().mtime_granularity_ns)
                    .ok()
                    .flatten()
            });
        // Onto or off a second disk inside the root no rename crosses, and
        // whatever stands at the destination would be set aside for a move
        // that cannot happen. Refused first, as the rename would refuse it.
        if let Some(mount) = env.vfs.crosses_a_disk(&from, &dest) {
            return Err(jd_vfs::VfsError::OtherVolume { from, to: dest, mount }.into());
        }
        // Nor is the folder a disk is mounted at moved where the system will
        // not move it while the disk is mounted.
        if env.vfs.is_a_fixed_mount_point(&from) {
            return Err(jd_vfs::VfsError::MountPoint { from, to: dest }.into());
        }
        // The same bytes standing at the destination are no reason to land on
        // them when the file there is another record's own: the rename would
        // destroy that record's file. Set aside like any other occupant, its
        // record follows it (`anothers_sent_file_is_here`).
        let moving = if anothers_sent_file_is_here(env, &entry, &dest)? { None } else { moving };
        make_room(env, &dest, moving.as_deref(), &op.idempotency_key)?;
        match env.vfs.rename(&from, &dest) {
            Ok(()) => {}
            // Already at the destination — a repeat of a move that landed
            // before the answer got back. The wanted state holds either way.
            Err(jd_vfs::VfsError::NotFound(_)) if is_at(env, entry.id.entity_type, &dest)? => {}
            Err(e) => return Err(e.into()),
        }
    }
    // Only the agreement, never where the server has it. This operation is told
    // its destination by the plan that queued it, and a plan outlives the pass
    // that wrote it: the feed is read at the top of a pass and the queue is run
    // at the bottom, so an op left over from a pass that died carries a place
    // the device has since been told is wrong. Writing that into `remote`
    // destroys the newer answer and then agrees with itself, which reads as
    // settled -- and the change that said otherwise is already behind the
    // cursor. Recording only what this disk now holds leaves the disagreement
    // that plans the next move.
    // The name this file is NOW materialized under, recorded in the same breath
    // as the placement it belongs to.
    //
    // Without this the two halves of the entry disagree for a pass: the
    // placement is fresh and the mapping is stale, because naming resolves an
    // entry against its last AGREED name (see `competing_placement`) and so has
    // never looked at this destination. `effective_local_name` then bolts the
    // new placement to the old mapping and answers with a path the file is not
    // at -- the raw server name, which on Windows is one the volume would have
    // altered anyway. Anything resolving a path in that window writes there: a
    // download landing beside the file it was meant to replace, and a scan that
    // finds the result, does not recognise it, and offers it to the server as a
    // brand new file every pass for ever.
    //
    // `dest` is where this operation actually put it, so it is the one answer
    // that cannot be stale. Equal to the server's spelling in the ordinary case,
    // which is recorded as no mapping at all.
    let landed_as = dest
        .file_name()
        .and_then(|n| n.to_str())
        .map(|n| n.to_string());
    // A record never sent: this is where its file now stands.
    if entry.id.is_provisional() && entry.id.entity_type == EntityType::File {
        entry.own_file_seen_at = Some(Placement { parent: to.parent, name: landed_as.clone().unwrap_or_else(|| to.name.clone()) });
    }
    if op.kind == "park_local" {
        // A park is one step inside another operation, not a place the two
        // sides agreed on: recorded as the spelling this disk holds and
        // nothing else, as a remote park is recorded as `remote` alone. Into
        // the agreement, the scratch name became the entry's real name --
        // naming judged it unholdable, parked the entry, and swept the
        // directory it had just stepped aside into. Estate seed 22081285.
        entry.local_name = landed_as;
    } else {
        entry.local_name = match landed_as {
            Some(ref n) if *n != to.name => Some(n.clone()),
            _ => None,
        };
        // The server's half of a race each side won half of: the file now
        // stands at `to`, the server still has it at `agree_at`, and the
        // agreement is the server's. Recorded at `to`, the next scan would
        // read the server's placement as a fresh remote move and take the
        // file back, dropping the half this side won; recorded at the
        // server's, it reads that half as this side's own move and sends it.
        let agree_at = serde_json::from_str::<Value>(&op.params)
            .ok()
            .and_then(|p| p.get("agree_at").and_then(|v| read_place(v).ok()));
        entry.synced_placement = Some(agree_at.unwrap_or(to));
    }
    // A fingerprint is only ever recorded about bytes that have been looked at.
    //
    // This runs moments before the download guard uses it, and that guard has
    // no other reference point: it asks whether the local file changed since
    // the decision that planned the download, and it asks by comparing the
    // recorded fingerprint with the disk. Recording the fingerprint of whatever
    // happens to be standing at the destination hands that guard a reference
    // that matches by construction. The rig found the shape: the file at the
    // destination was a different one (a different inode) holding bytes nothing
    // had ever uploaded, this line recorded ITS fingerprint against a content
    // hash belonging to the old file, and the download in the same pass sailed
    // through the guard and destroyed the only copy.
    //
    // Asked by content rather than by inode, because inodes are reused and the
    // question is not whether this is the same file but whether these are the
    // bytes the entry agreed about. No agreement is the honest answer when they
    // are not: the download path then makes room instead of overwriting, and
    // the scan meets the bytes as the change they are. `synced_content` stays,
    // so a genuine local edit is still met as a conflict rather than as a
    // stranger.
    // Both halves have to be readable for the answer to mean anything. An
    // unreadable file and an entry with no content agreement are both `None`,
    // and letting those compare equal would record a fingerprint about bytes
    // nobody managed to read -- accidentally safe, because with no content
    // agreement every later guard falls through to its refusal arm, but safe by
    // luck rather than by decision.
    //
    // A folder's fingerprint is its directory's identity, and the directory
    // this operation just moved is the one it read at `from` before the
    // rename (`directory_moved`): recorded here, at the moment of the move,
    // because the scan records an identity only at the record's agreed path
    // and a second operation in the same pass can meet this directory before
    // any scan does. Where this op did not do the rename -- the move had
    // already landed, or there was nothing to move -- the directory at `dest`
    // is asked instead. Asking `fingerprint` here answered `None` for a
    // directory and threw a known identity away with every move: a folder
    // moved onto another's name and then stepped aside by the next op's
    // room-making had no id for the follow to find, its record kept naming
    // the path it had left, two records named one path, and the one read as
    // gone was trashed with the other's file inside.
    let agreed = entry.synced_content.as_ref().map(|c| c.sha256.clone());
    entry.synced_fingerprint = match (entry.id.entity_type, &agreed) {
        (EntityType::Folder, _) => {
            // A rename keeps a directory's birth, so the one at `dest` is the
            // moved directory's wherever its id is.
            let at_dest = env.vfs.directory_identity(&dest)?.filter(|i| i.file_id != 0);
            match directory_moved.filter(|_| from != dest && !landed) {
                Some(id) => Some(jd_vfs::Fingerprint::of_directory(
                    id,
                    at_dest.filter(|i| i.file_id == id).map(|i| i.birth_ns).unwrap_or(0),
                )),
                None => at_dest.map(|i| jd_vfs::Fingerprint::of_directory(i.file_id, i.birth_ns)),
            }
        }
        (EntityType::File, Some(agreed))
            if env.vfs.hash(&dest).ok().as_deref() == Some(agreed.as_str()) =>
        {
            env.vfs.fingerprint(&dest)?
        }
        (EntityType::File, _) => None,
    };

    // An agreement was just recorded, so say what that means for the entry's
    // status too. Leaving it behind is not cosmetic: an entry still claiming to
    // be waiting for bytes agrees with the server about everything there is to
    // agree about, so both deltas come back empty, the pass skips it, and
    // nothing ever looks at it again -- while every health count reads it as
    // work in flight and the client never reports itself up to date.
    //
    // Soak run 228 failed convergence on five of its six cycles over two
    // folders in exactly this state, sitting correctly on both devices, one
    // completed `move_local` apiece and nothing queued.
    //
    // Only from `pending_download`, and only on evidence. `pending_upload` is
    // owed work and still is; `unsyncable`, `pending_key` and `out_of_scope`
    // are verdicts this operation has no standing to overturn. The evidence
    // differs by kind: a directory at the destination IS the whole of a folder,
    // which is the same thing `create_local_folder` demands before it records
    // agreement, while a file is only here if its bytes were agreed -- without
    // that a download is genuinely still owed and the status is telling the
    // truth.
    if entry.status == LocalStatus::PendingDownload {
        let materialized = match entry.id.entity_type {
            EntityType::Folder => is_at(env, EntityType::Folder, &dest)?,
            EntityType::File => {
                entry.synced_content.is_some() && entry.synced_fingerprint.is_some()
            }
        };
        if materialized {
            entry.status = LocalStatus::Synced;
        }
    }
    env.store.put_entry(&entry)?;
    Ok(OpOutcome::Done)
}

/// Do two paths name the same slot on this filesystem?
///
/// Folded per component, because the clashes that produce a park are decided
/// folded: a case-insensitive volume and a normalizing one both hand one file
/// to two spellings, and `resolve_siblings` groups them by exactly this key.
/// Comparing the strings raw would answer "different slot" for the very
/// collisions that put a stranger's file in front of a park.
pub(crate) fn same_slot(a: &str, b: &str, personality: &jd_vfs::Personality) -> bool {
    let (mut a, mut b) = (a.split('/'), b.split('/'));
    loop {
        match (a.next(), b.next()) {
            (None, None) => return true,
            (Some(x), Some(y)) => {
                if jd_vfs::comparison_key(x, personality)
                    != jd_vfs::comparison_key(y, personality)
                {
                    return false;
                }
            }
            _ => return false,
        }
    }
}

/// Whose file is the one standing at `path`?
///
/// Asked the way the scan answers it (`scan::pair_files`), so that the
/// executor never reads one disk two ways. Where the volume can say which file
/// is which -- a strong identity, an id and a birth, on a volume whose ids hold
/// (`trusted_own_file`) -- the file is the record's whose own file it is, and
/// nobody else's: a file whose strong identity a record owns is claimed by that
/// record or by nobody, wherever either stands. A birth is what makes that
/// safe against a recycled inode: an id alone, or a record's own file with no
/// birth, never names the file here.
///
/// Where no record owns it so, a record claims it as the scan pairs the files
/// no record owns: by the slot it resolves to and the bytes it holds there.
/// Its agreed content -- bytes the server holds, so nothing is lost by reading
/// the file as theirs. And, on a volume whose ids are not identity, where the
/// scan reads every record by path and bytes, the bytes its scan last saw.
///
/// A parked record owns no file (parked implies nothing of it is here), nor
/// does one the server deleted, nor a held record: its bytes stand elsewhere,
/// inside a vault or carried by a claimant, and its claim on this slot only
/// keeps the server's copy from being trashed.
///
/// Empty when nothing proves whose it is. That is not "nobody's": a record the
/// volume cannot read by identity is paired by the scan with whatever stands
/// at its path (`scan::pair_with`, rule 1), and two such records at one path
/// are a naming problem, both holding it. So a park that cannot prove
/// the file another's leaves it where it stands: giving up work nobody has
/// sent is worse than waiting.
///
/// Two questions are asked about a file standing at a path, and this answers
/// only the first. Whose FILE is this? -- identity where the volume has it, the
/// park's question: a park gives up this record's claim on the slot and moves
/// nothing, so it may do that exactly when the file is another's. Who holds
/// the NAME, and is the plan still current? -- the upload's veto and the
/// download's gate: a new file that is provably its own record's still waits
/// for the record leaving that name to leave it, and a download planned before
/// a file moved stands down rather than push that file aside. Those consult
/// ownership only about the record asking, never this.
pub(crate) fn owner_of(
    env: &ExecEnv,
    path: &std::path::Path,
    fp: jd_vfs::Fingerprint,
) -> Result<Vec<Entry>, ExecError> {
    let personality = env.vfs.personality();
    let here = fp.identity();
    let parked = |e: &Entry| matches!(e.status, LocalStatus::Unsyncable(_));
    if personality.stable_file_identity && here.is_strong() {
        let strong: Vec<Entry> = env
            .store
            .owners_of_file(here, true)?
            .into_iter()
            .filter(|e| !parked(e) && trusted_own_file(env, e) == Some(here))
            .collect();
        if !strong.is_empty() {
            return Ok(strong);
        }
    }
    let Some(slot) = env
        .vfs
        .root()
        .and_then(|root| jd_vfs::relative_to(&root, path))
    else {
        return Ok(Vec::new());
    };
    let all = crate::pass::all_entries(env)?;
    let replaced: std::collections::HashSet<EntityId> =
        all.iter().filter(|c| c.id.is_provisional()).filter_map(|c| c.replaces).collect();
    let mut bytes: Option<String> = None;
    let mut owners = Vec::new();
    for other in all {
        if other.id.entity_type != EntityType::File
            || other.remote_deleted
            || parked(&other)
            || replaced.contains(&other.id)
        {
            continue;
        }
        let Some(theirs) = crate::pass::relative_path(env, &other)? else {
            continue;
        };
        if !same_slot(&slot, &theirs, &personality) || crate::pass::held_and_away(env, &other)? {
            continue;
        }
        let seen = other.last_seen_sha.as_deref().filter(|_| !personality.stable_file_identity);
        if other.synced_content.is_none() && seen.is_none() {
            continue;
        }
        let hash = match &bytes {
            Some(h) => h.clone(),
            None => {
                let h = env.vfs.hash(path)?;
                bytes = Some(h.clone());
                h
            }
        };
        if other.synced_content.as_ref().is_some_and(|agreed| agreed.sha256 == hash)
            || seen == Some(hash.as_str())
        {
            owners.push(other);
        }
    }
    Ok(owners)
}

/// Is the file standing at `path` the own file of a record other than
/// `entry` that has been sent and is live -- read by the disk's identity, on
/// a volume whose ids name files? Such a file is that record's, whatever its
/// bytes: a move or download landing on it, or adopting it because the
/// bytes match, leaves its record with no file, and the next scan reads it
/// as deleted here and trashes it on the server, a delete nobody made (plat3
/// 42654, 42918). A record never sent at this slot, or one the server has
/// deleted, is no such owner: its file is handed over by design. Nor is a
/// record whose file another record here was minted to replace (`replaces`:
/// the user moved it into a vault this device has no key for): the file is
/// the replacement's now, and a download of the replacement's own upload
/// adopting it is that create landing (kill2 75102).
fn anothers_sent_file_is_here(env: &ExecEnv, entry: &Entry, path: &std::path::Path) -> Result<bool, ExecError> {
    let p = env.vfs.personality();
    if !p.stable_file_identity || p.positional_file_ids {
        return Ok(false);
    }
    let Some(fp) = env.vfs.fingerprint(path)? else { return Ok(false) };
    if fp.file_id == 0 {
        return Ok(false);
    }
    let owners = owners_here(env, path, fp, true)?;
    Ok(owners.iter().any(|o| {
        o.id != entry.id
            && !o.remote_deleted
            && !(o.id.is_provisional() && o.synced_placement.is_none())
            && !owners.iter().any(|r| r.replaces == Some(o.id))
    }))
}

/// Is the file standing at this park's path somebody else's?
///
/// The question a park has to ask before it decides what to do about a file
/// that is not what it agreed: a stranger's file and this entry's own unsent
/// edit both differ from the agreement, so the bytes alone cannot separate
/// them. It is [`owner_of`]: another record owns the file here. Where the
/// volume can say which file is which, that is the file's identity -- the
/// record that owns it, even one never sent and holding bytes the server has
/// not got, which is safe because a park moves no file and deletes none: this
/// entry gives up a claim on the slot, never bytes, and the owner sends them.
/// A claim on the slot alone is never enough: naming ranks by records rather
/// than by disk, so an entry whose own file has already left can win a name
/// while the loser's edited copy still lies at it, and disowning on the claim
/// would throw away work nobody has sent.
fn the_file_here_is_another_entrys(
    env: &ExecEnv,
    entry: &Entry,
    path: &std::path::Path,
    fp: jd_vfs::Fingerprint,
) -> Result<bool, ExecError> {
    Ok(owner_of(env, path, fp)?.iter().any(|o| o.id != entry.id))
}

/// Give up the local copy, then park.
///
/// Reached when the name the server has given this entry cannot be held on this
/// disk beside what is already there. The entry has to stop claiming a slot it
/// cannot occupy, and the file it currently has is a materialization of a
/// placement the server no longer holds -- so it is a stale copy under a name
/// that means nothing anywhere else.
///
/// The order is the whole point. Flipping the status first would leave a parked
/// entry with a file on the disk, and "parked implies nothing of this entry is
/// here" is relied on in at least four places: `competing_placement` judges a
/// parked entry by its remote placement, the scan's reserved set skips it, the
/// adoption path treats its path as free, and the convergence oracle expects
/// nothing on disk for it. A status flip alone strands the file under a
/// superseded name, which is exactly the class of defect this engine exists to
/// avoid.
///
/// Nothing is destroyed. The bytes are on the server -- proven here, not
/// assumed -- and the copy goes to the OS trash rather than being unlinked, so
/// a user who disagrees can take it back. A local edit that is NOT on the
/// server yet stops this cold: the op retries, the ordinary upload runs first,
/// and the park happens on a later pass once the work is safe.
fn unmaterialize_and_park(
    env: &ExecEnv,
    op: &Op,
    reason: jd_vfs::UnsyncableReason,
) -> Result<OpOutcome, ExecError> {
    let Some(mut entry) = require_entry(env, op.entity)? else {
        return Ok(OpOutcome::Overtaken(
            "the entry is no longer tracked".into(),
        ));
    };
    // The server is the only thing making this safe. If it has let go of the
    // entry, the local copy may be the last one and must not be touched here --
    // the deletion path knows how to rescue it.
    if entry.remote_deleted {
        return Ok(OpOutcome::Overtaken(
            "the server no longer has it, so the deletion path owns this".into(),
        ));
    }
    // A source a claimant replaces is going: its file went into a vault and
    // is going up sealed, and its trash follows that upload wherever the
    // server has moved it. Naming can decide this park before the scan of
    // the same pass reads the carry; given up, the record lost its agreement,
    // its trash never ran, and the plain copy stayed on the server in the
    // clear -- a move race read against what was a conversion (kill2 75281).
    if crate::pass::all_entries(env)?
        .iter()
        .any(|e| e.replaces == Some(entry.id) && !e.remote_deleted && e.status != LocalStatus::OutOfScope)
    {
        return Ok(OpOutcome::Overtaken(
            "its file went into a vault, and the conversion decides what becomes of it".into(),
        ));
    }
    // At the AGREED path, never where a folder the user moved stands: what
    // is found there is told apart from the folder's own directory below by
    // identity, and the folder's own directory, moved away, is parked under
    // a scratch name and never removed (row 4). Read where it stands, the
    // identity check passed on the user's moved directory and removed it,
    // with its unpushed move.
    let path = match agreed_local_path(env, &entry)? {
        Placed::At(p) => p,
        Placed::Not(why) => return Ok(why.outcome()),
    };
    // A DIRECTORY has no fingerprint, so a folder used to fall straight past
    // everything below: the record was cleared, the directory and everything
    // in it was left on the disk claimed by no entry at all -- nothing would
    // ever scan, send, move or remove it again -- and the user was told it had
    // gone to the trash, which it had not. Defect B2.
    //
    // A folder is given up here the way a folder is given up everywhere else in
    // this file. Work the server does not have is rescued out beside it first,
    // then the directory goes to the OS trash with what remains.
    //
    // The descendants' records go with the directory, because they say a copy
    // is here and after this there is not one. They are put back to waiting for
    // a download rather than marked unsyncable: there is nothing wrong with
    // their names, it is their PARENT that cannot be held on this disk, and
    // saying otherwise would tell the user their file is broken when it is not.
    // They are not forgotten either -- the server still has them, and the whole
    // point of a park is that it comes back the moment the clash is resolved.
    let mut trashed = false;
    let mut trashed_as: Option<String> = None;
    if entry.id.entity_type == EntityType::Folder {
        // Is the directory standing here even ours?
        //
        // `local_path` resolves from THIS entry's record, and naming ranks by
        // records rather than by what is on the disk, so the slot it names can
        // be another live folder's directory -- the escaped spelling of one
        // name and the literal spelling of another landing on the same string.
        // The file arm below has `the_file_here_is_another_entrys` for exactly
        // this. The folder arm had nothing, so a park could rescue another
        // folder's files out from under it and send its directory to the trash.
        // Same rule as the source-holder check that fixed Defect AC: ask a
        // record, not the path. There is nothing of ours to give up in that
        // case -- the record is what has to change, and the directory belongs
        // to somebody who is looking after it.
        //
        // Asked of the DIRECTORY first, where both it and this record know
        // their identity (the reset's WP2): our own id standing here means
        // it is ours whatever a lagging record says; another id means it is
        // not. On clean2 74037 a remote rotation applied in rank order moved
        // the vault's directory aside, a record that lagged the user's own
        // rotation then said another folder stood at the vault's path, and
        // this arm disowned the vault -- placement, id and all -- so the
        // next scan found its directory with no record and minted it plain.
        let disown = {
            let mine = entry.synced_fingerprint.map(|fp| fp.file_id).filter(|id| *id != 0);
            let there = env.vfs.directory_id(&path)?.filter(|id| *id != 0);
            match (mine, there) {
                (Some(mine), Some(there)) => mine != there,
                _ => {
                    let mut anothers = false;
                    for other in env.store.every_entry()? {
                        if other.id == entry.id
                            || other.id.entity_type != EntityType::Folder
                            || other.remote_deleted
                            || matches!(other.status, LocalStatus::Unsyncable(_))
                            || (other.synced_placement.is_none() && other.stand_in.is_none())
                        {
                            continue;
                        }
                        if let Placed::At(theirs) = local_path(env, &other)? {
                            if theirs == path {
                                anothers = true;
                                break;
                            }
                        }
                    }
                    anothers
                }
            }
        };
        // WP2's row 4, which this arm never asked: the directory at the agreed
        // path is not this record's, but is this record's own directory
        // standing somewhere else? Then the folder was moved, and the clash
        // naming judged is against an agreement the disk has left behind. The
        // park stands down, changes nothing, and hands the case to the folder
        // scan, which decides from what the disk shows: where the agreed path
        // holds another record's directory it follows this one by identity
        // (C12); where it holds a directory no record has, the scan's
        // path-first rule binds the record to that one and mints the moved
        // directory as a new folder (soak 1504). Either way nothing is
        // trashed and no history is lost. Disowned, its directory stood on
        // with no record, was minted as a new plain folder, and a vault's
        // sealed file inside went up in the clear (hostile2 74424; Defect
        // AF's family).
        //
        // Not a scratch local name: a record wearing one with no operation
        // open is an abandoned park to naming, which parked the folder again
        // next pass for the reserved prefix and disowned it after all -- the
        // moved directory went up as a new folder, its files as new files,
        // and the folder with its history went to the server's trash (B2).
        if disown {
            if let Some(mine) = entry.synced_fingerprint.map(|fp| fp.file_id).filter(|id| *id != 0) {
                let (_, dir_identity) = crate::pass::observed_dirs(env)?;
                if dir_identity.values().any(|id| *id == mine) {
                    return Ok(OpOutcome::Overtaken(
                        "its own directory stands elsewhere; deciding again from what is there now".into(),
                    ));
                }
            }
        }
        if disown {
            entry.synced_placement = None;
            entry.synced_fingerprint = None;
            entry.own_file = None;
            entry.synced_content = None;
            entry.synced_remote_content = None;
            entry.local_name = None;
            entry.status = LocalStatus::Unsyncable(reason.clone());
            env.store.put_entry(&entry)?;
            env.store.raise_issue(
                Some(entry.id),
                "unsyncable",
                &format!("{reason:?}"),
                (env.now_ms)() as i64,
            )?;
            return Ok(OpOutcome::Done);
        }
        no_disk_inside(env, &path)?;
        // Whose COPY is inside this directory, which is not the same question as
        // whose record the server files under this folder.
        //
        // `subtree_ids` walks the REMOTE parent, and in a round that also moved
        // something the two trees disagree. A child the server has just moved
        // INTO this folder is in the remote subtree while its copy is still
        // sitting where it was, so resetting its record hands the scan a
        // stranger and the next pass uploads a second copy of it. A child the
        // server has just moved OUT is not in the remote subtree at all, while
        // its copy is still in this directory and about to go to the trash with
        // it. Only the local chain answers the question actually being asked
        // here, which is what the server-side trash already does.
        let mut inside: Vec<Entry> = Vec::new();
        for e in env.store.every_entry()? {
            if e.id == entry.id || e.id.is_provisional() || e.remote_deleted {
                continue;
            }
            if local_chain_passes(env, &e, entry.id.server_id)? {
                inside.push(e);
            }
        }
        // A copy in here that the server now keeps somewhere else is neither
        // rescued nor trashed: the rescue saves only what never reached the
        // server, and trashing it would leave a record with an agreement and no
        // directory, which the next pass reads as the user deleting it and the
        // server's copy follows the local one into the trash. The server-side
        // trash waits for exactly this (estate seed 16062180) and so does the
        // park. Retrying is safe here in a way it is not in the file arm below:
        // the move being waited for is planned on the CHILD, which has no open
        // operation, so this is not an operation waiting on work its own
        // existence prevents.
        for e in &inside {
            if sits_under(env, e.id, entry.id.server_id)? {
                continue;
            }
            // Held outside its vault: its server copy lives sealed in the
            // vault for good, and nothing will ever move it here. The rescue
            // below carries it out instead, as the trash's does. Waited for,
            // the park was retried every pass, for ever.
            if crate::pass::held_outside_its_vault(env, e)? {
                continue;
            }
            if local_chain_parked(env, e, entry.id.server_id)? {
                env.store.raise_issue(
                    Some(entry.id),
                    "park_waits",
                    &format!(
                        "{} cannot be held on this computer under the name it now has on \
                         the server, but {} inside it now lives elsewhere on the server and \
                         cannot be moved there here yet; the folder stays until it can",
                        entry.remote.name, e.remote.name
                    ),
                    (env.now_ms)() as i64,
                )?;
            }
            return Ok(OpOutcome::Retry(format!(
                "something inside it now lives elsewhere on the server and has not been \
                 moved here yet ({})",
                e.id.server_id
            )));
        }
        // And a file standing in this directory that another record owns by
        // identity, a record this folder's chain does not reach: the user
        // moved it in, and the scan has not yet followed. A file saved in here
        // and never sent is one too (its provisional record is outside
        // `inside`): the park waits for its upload rather than rescuing it out
        // as unsent work or, in a vault, trashing it with the folder -- and a
        // sealed one waiting for a key holds the park, said by park_waits, for
        // as long as there is no key. It is that record's
        // file, not this folder's -- neither rescued as unsent work nor taken
        // to the trash with the directory. Taken, its record read as deleted
        // by the user on the next pass and the delete went to the server and
        // to every device (B5, shown kill2 75125). The park waits, as it
        // waits above for a child the server has moved out: the move it waits
        // for is planned on the OTHER record, which has no open operation.
        //
        // Only where ids are identity; on a volume without them the file is
        // known by its bytes, and a file both edited and dragged in is the
        // gap 1873's file arm states too.
        if env.vfs.personality().stable_file_identity {
            if let Some(stranger) = a_strangers_file_inside(env, &path, &inside, entry.id)? {
                let name = env.store.get_entry(stranger)?.map(|e| e.remote.name).unwrap_or_default();
                env.store.raise_issue(
                    Some(entry.id),
                    "park_waits",
                    &format!(
                        "{} cannot be held on this computer under the name it now has on \
                         the server, but {name} was moved in here and has not been followed \
                         yet; the folder stays until it has",
                        entry.remote.name
                    ),
                    (env.now_ms)() as i64,
                )?;
                return Ok(OpOutcome::Retry(format!(
                    "a file another record owns stands inside it and has not been followed yet ({})",
                    stranger.server_id
                )));
            }
        }
        for issue in env.store.open_issues()? {
            if issue.kind == "park_waits" && issue.entity == Some(entry.id) {
                env.store.dismiss_issue(issue.issue_id)?;
            }
        }
        // What the records say the server already holds, for the copies that
        // are actually in here. Gathered before anything moves, because the
        // rescue below asks it about files whose folder is on its way out.
        let mut agreed_here = AgreedHere { folder: Some(entry.id.server_id), ..AgreedHere::default() };
        for under in &inside {
            // Files only, said so: a folder record carries its directory's
            // id in the same slot, and this map is keyed by file inode.
            if under.id.entity_type != EntityType::File {
                continue;
            }
            let Some(content) = under.synced_content.as_ref() else {
                continue;
            };
            agreed_here.contents.insert(content.sha256.clone());
            if let Some(fingerprint) = under.synced_fingerprint.filter(|f| f.file_id != 0) {
                agreed_here.by_id.insert(fingerprint.file_id, fingerprint);
            }
        }
        if env.vfs.read_dir(&path).is_ok() {
            if let Some(parent) = path.parent() {
                let sealed_dirs = sealed_folder_dirs(env)?;
                let mut refused: Vec<String> = Vec::new();
                let rescued = rescue_unsynced(
                    env,
                    &path,
                    parent,
                    &agreed_here,
                    entry.is_encrypted,
                    &sealed_dirs,
                    &mut refused,
                )?;
                if !refused.is_empty() {
                    // Said out loud, because the alternative is a file the user
                    // cannot find and was never told about.
                    env.store.raise_issue(
                        Some(entry.id),
                        "sealed_not_rescued",
                        &format!(
                            "{} file(s) here are inside a vault and were left in the \
                             folder rather than moved out of it, because moving them \
                             out would publish them. They went to the trash with the \
                             folder and can be recovered from there: {}",
                            refused.len(),
                            summarise(&refused),
                        ),
                        (env.now_ms)() as i64,
                    )?;
                }
                if !rescued.is_empty() {
                    env.store.raise_issue(
                        Some(entry.id),
                        "rescued_from_trash",
                        &format!(
                            "{} file(s) here had not reached the server yet and were \
                             moved to {} rather than going to the trash with the \
                             folder: {}",
                            rescued.len(),
                            parent.display(),
                            summarise(&rescued),
                        ),
                        (env.now_ms)() as i64,
                    )?;
                }
            }
            match env.vfs.trash(&path) {
                Ok(()) => trashed = true,
                Err(jd_vfs::VfsError::NotFound(_)) => {}
                Err(e) => return Err(e.into()),
            }
        }
        for child in inside {
            let Some(mut child) = env.store.get_entry(child.id)? else {
                continue;
            };
            if child.synced_placement.is_none()
                && child.synced_fingerprint.is_none()
                && child.local_name.is_none()
            {
                continue;
            }
            // Held outside its vault: its copy here was never the folder's.
            // The rescue has carried it out, and its record holds it where
            // it lands -- following it there now, or finding it there at the
            // next scan where its bytes name more than one record. Always
            // carried out: a held file's folder is plain, and so is every
            // folder above it (a vault's whole tree is sealed, and the server
            // refuses a move across that boundary), so the rescue never
            // refuses it as a disclosure; and a rename that fails fails the
            // park before the directory goes. Reset, the record let go of it,
            // and the next scan minted it a new PLAIN file and sent it up in
            // the clear. `trash_local` has no twin of this: it forgets only
            // what the server confirms went with the folder, and a held
            // record's server copy never did.
            if crate::pass::held_outside_its_vault(env, &child)? {
                continue;
            }
            child.synced_placement = None;
            child.synced_fingerprint = None;
            child.own_file = None;
            child.synced_content = None;
            child.synced_remote_content = None;
            child.local_name = None;
            child.status = LocalStatus::PendingDownload;
            env.store.put_entry(&child)?;
        }
    }
    let on_disk = if entry.id.entity_type == EntityType::Folder {
        None
    } else {
        env.vfs.fingerprint(&path)?
    };
    if let Some(now) = on_disk {
        let agreed = entry.synced_fingerprint.filter(|agreed| {
            now.unchanged_from(agreed, &env.vfs.personality())
        });
        if agreed.is_none() || entry.synced_content.is_none() {
            // Is what is standing here even ours?
            //
            // A park's path is derived from an agreement the naming pass has
            // just overruled, so it can name a spot another entry now holds --
            // the escaped spelling of one file and the literal name of another
            // land on the same string, and the loser's path is the winner's
            // file. There is nothing of this entry's to give up in that case:
            // the record is what has to change, and the file belongs to
            // somebody else who is looking after it.
            //
            // It takes two things to say so, and the claim is not one of them
            // on its own: another live entry has to say it lives at this slot,
            // AND the file standing here has to hold that entry's agreed
            // content. Naming ranks by records rather than by disk, so an entry
            // whose own file has already left can win a name while the loser's
            // edited copy is still lying at it -- and disowning on the claim
            // alone would throw away work nobody has sent, which is the one
            // thing this operation exists to refuse.
            if the_file_here_is_another_entrys(env, &entry, &path, now)? {
                // Not this record's file. If its own file stands elsewhere --
                // the user moved it -- what happens to that one turns on the
                // reason (`keep_a_moved_file`).
                match keep_a_moved_file(env, &entry, &path, &reason)? {
                    MovedFile::StandDown(o) => return Ok(o),
                    MovedFile::Trashed(name) => {
                        trashed = true;
                        trashed_as = Some(name);
                    }
                    MovedFile::NotMoved => {}
                }
            }
            if !trashed && the_file_here_is_another_entrys(env, &entry, &path, now)? {
                entry.synced_placement = None;
                entry.synced_fingerprint = None;
                entry.own_file = None;
                entry.synced_content = None;
                entry.synced_remote_content = None;
                entry.local_name = None;
                entry.status = LocalStatus::Unsyncable(reason.clone());
                env.store.put_entry(&entry)?;
                // The state complaint, in the one shape every "unsyncable"
                // issue has: the reason as naming would have raised it. The
                // pass withdraws a complaint whose reason no longer matches the
                // entry's status, so a second wording here would be withdrawn
                // as stale on the next pass and leave the park silent. Nothing
                // was moved -- the file standing at the name was never this
                // entry's -- so there is no event to report alongside it.
                env.store.raise_issue(
                    Some(entry.id),
                    "unsyncable",
                    &format!("{reason:?}"),
                    (env.now_ms)() as i64,
                )?;
                return Ok(OpOutcome::Done);
            }
            // Stand down rather than retry, and the difference is the whole
            // operation. A retry keeps this op in the journal, an entity with
            // an open op is skipped by the round, and the upload this is
            // waiting for is planned by the round -- so retrying waits for work
            // that its own existence prevents anyone from doing. The rig found
            // it as a park on two thousand attempts against a file the user had
            // simply gone on editing, with the device never once quiet.
            //
            // Dropping it is not giving up. The clash that provoked the park is
            // still there, so the naming pass derives it again on a later pass
            // -- by which time the entity is free, the ordinary upload has run,
            // and the copy standing here is one the server has. That is the
            // order this operation always meant to run in.
            if !trashed {
                return Ok(OpOutcome::Overtaken(
                    "the copy here has work the server does not have yet"
                        .into(),
                ));
            }
        }
        if !trashed {
            match env.vfs.trash(&path) {
                Ok(()) => trashed = true,
                Err(jd_vfs::VfsError::NotFound(_)) => {}
                Err(e) => return Err(e.into()),
            }
        }
    } else {
        // Nothing at the agreed path, and the record's own file standing
        // elsewhere: the user moved it.
        match keep_a_moved_file(env, &entry, &path, &reason)? {
            MovedFile::StandDown(o) => return Ok(o),
            MovedFile::Trashed(name) => {
                trashed = true;
                trashed_as = Some(name);
            }
            MovedFile::NotMoved => {}
        }
    }
    let told = trashed_as.unwrap_or_else(|| {
        entry
            .synced_placement
            .as_ref()
            .map(|p| p.name.clone())
            .unwrap_or_else(|| entry.remote.name.clone())
    });
    // Everything that said "there is a copy of this here" goes with the copy.
    // Left behind, they would describe a file that is not there any more; and
    // the entry has to look un-downloaded so that releasing it fetches the
    // bytes again under whatever name it is then allowed.
    entry.synced_placement = None;
    entry.synced_fingerprint = None;
    entry.own_file = None;
    entry.synced_content = None;
    entry.synced_remote_content = None;
    entry.local_name = None;
    entry.status = LocalStatus::Unsyncable(reason.clone());
    env.store.put_entry(&entry)?;
    // Two things to tell the user, and they are different kinds. The STATE --
    // this name cannot be held here -- goes under "unsyncable" in the one
    // shape every such complaint has, the reason as naming raises it, so the
    // pass can withdraw it when the state ends and only then. The EVENT -- a
    // copy was moved to the trash -- happened, and no later state makes it
    // untrue, so it stands until the user waves it away.
    env.store.raise_issue(
        Some(entry.id),
        "unsyncable",
        &format!("{reason:?}"),
        (env.now_ms)() as i64,
    )?;
    // The EVENT, and only if it happened. A copy that was never on this disk
    // was not moved to the trash, and saying so sends the user looking through
    // their trash for something that was never in it. The state complaint above
    // is the part that is always true.
    if trashed {
        env.store.raise_issue(
            Some(entry.id),
            "parked",
            &format!(
                "{told} was moved to the trash: this computer cannot hold the name \
                 it now has on the server ({reason:?}). It is safe on the server, \
                 and it comes back here if the clash is resolved."
            ),
            (env.now_ms)() as i64,
        )?;
    }
    Ok(OpOutcome::Done)
}

/// A few names and a count, so one issue can describe a folder full of files
/// without becoming unreadable.
/// The absolute path of every folder this device tracks as encrypted. A
/// rescue walking down through a trashed directory asks this at each level,
/// so a vault standing inside a plain folder is recognised as one.
fn sealed_folder_dirs(env: &ExecEnv) -> Result<std::collections::HashSet<PathBuf>, ExecError> {
    let mut out = std::collections::HashSet::new();
    let Some(root) = env.vfs.root() else {
        return Ok(out);
    };
    for entry in crate::pass::all_entries(env)? {
        if entry.id.entity_type != EntityType::Folder || !entry.is_encrypted {
            continue;
        }
        if let Some(rel) = crate::pass::relative_path(env, &entry)? {
            out.insert(root.join(rel));
        }
    }
    Ok(out)
}

fn summarise(names: &[String]) -> String {
    const SHOWN: usize = 3;
    if names.len() <= SHOWN {
        return names.join(", ");
    }
    format!(
        "{}, and {} more",
        names[..SHOWN].join(", "),
        names.len() - SHOWN
    )
}

/// Whether the server can be shown to already hold what is on disk here.
///
/// Two things both have to hold: the engine agreed some content with the server
/// for this file, and the bytes on disk are still that content. Either one
/// alone is not enough — an entry can be established and then edited, and an
/// edit nobody has uploaded is exactly the work worth saving.
///
/// Anything this cannot vouch for is treated as not uploaded. Being wrong that
/// way costs a spare copy beside the folder; being wrong the other way costs
/// the file.
/// What the records say the server already holds for the files of a folder
/// on its way out: by disk id, and by agreed content for a volume that has no
/// ids (`positional_file_ids`).
#[derive(Default)]
struct AgreedHere {
    by_id: std::collections::HashMap<u64, jd_vfs::Fingerprint>,
    contents: std::collections::HashSet<String>,
    /// The folder being given up, so a record found by identity counts only
    /// when the server holds it in there.
    folder: Option<i64>,
}

fn is_on_the_server(
    env: &ExecEnv,
    path: &std::path::Path,
    child: &jd_vfs::DirEntry,
    agreed_here: &AgreedHere,
) -> Result<bool, ExecError> {
    // Files only. A directory's listing entry carries a fingerprint too now
    // (its identity, with size and mtime zeroed), and comparing that against
    // a file record would answer nonsense quietly; the caller switches on the
    // kind before asking, and this says so the day one does not.
    debug_assert!(
        child.kind == jd_vfs::EntryKind::File,
        "is_on_the_server asked about {:?}, which is not a file",
        child.name
    );
    let Some(fp) = child.fingerprint else {
        return Ok(false);
    };
    // A file held outside its vault is on the server only sealed, in the
    // vault -- never at this path. Trashed with this folder, the user's copy
    // would go and the scan would then read its absence as a delete of the
    // sealed copy too. It is carried out like anything unsent, and stays held
    // where it lands. Asked before the bytes alone answer, of the owners this
    // disk can name -- by its own identity where it has ids, by its bytes
    // where it has none (`owners_here` answers both): asked after, a held
    // file on a FAT volume whose bytes the folder's records agreed on went to
    // the trash with the folder (kill2 75102).
    for holder in owners_here(env, path, fp, true)? {
        if crate::pass::held_outside_its_vault(env, &holder)? {
            return Ok(false);
        }
    }
    // No id to know the file by, so it is known by its bytes: on the server
    // when they are what a record in this folder agreed on. A folder's worth
    // of hashing, once, on a FAT or exFAT volume only.
    if fp.file_id == 0 {
        let here = env.vfs.hash(path)?;
        return Ok(agreed_here.contents.contains(&here));
    }
    // What the caller knows from the RECORDS, asked first.
    //
    // The index below is built by the scan, and a folder given up in the same
    // pass that scanned it can have children the index holds no row for --
    // `entity_for_file_id` then answers "never seen it" about a file the server
    // is holding, and the rescue carries a copy out of a folder that was about
    // to come back, leaving the user a duplicate at the root of their tree.
    // Callers that already know the subtree pass what its entries say. The same
    // freshness test still has to pass, so an edit nobody has uploaded is still
    // work worth saving.
    if let Some(recorded) = agreed_here.by_id.get(&fp.file_id) {
        if fp.unchanged_from(recorded, &env.vfs.personality()) {
            return Ok(true);
        }
    }
    let Some(id) = env.store.entity_for_file_id(fp.file_id)? else {
        return Ok(false);
    };
    let Some(entry) = env.store.get_entry(id)? else {
        return Ok(false);
    };
    if entry.synced_content.is_none() {
        return Ok(false);
    }
    // On the server IN THIS FOLDER, which is what goes with it. A file whose
    // record the server holds somewhere else was moved in here by the user, a
    // move the server never took -- the folder went to its trash first. Left
    // to go with the directory, the file was gone from this disk, the next
    // scan read its record as deleted by the user, and the delete went to the
    // server and to every device (S3, hostile2 74496, kill2 75241). It is work
    // the server never took, and is rescued out like any other.
    if let Some(folder) = agreed_here.folder {
        if !entry.remote_deleted && !sits_under(env, entry.id, folder)? {
            return Ok(false);
        }
    }
    let Some(synced) = entry.synced_fingerprint else {
        return Ok(false);
    };
    Ok(fp.unchanged_from(&synced, &env.vfs.personality()))
}

/// Move work nobody has uploaded out of a folder that is about to be trashed.
///
/// Trashing a folder is a single rename and *everything* underneath goes with
/// it, including files the engine has no record of. On a device that was dead
/// or offline while the user kept working, those files are the user's only
/// copy: never uploaded, and about to be in the system trash without the user
/// having deleted anything.
///
/// So they are moved beside the folder first and picked up as new files on the
/// next pass, which uploads them. Files the server already has in this
/// folder are left to go with it — they are recoverable from the server, and
/// rescuing them would litter the tree with copies of things nobody lost.
fn rescue_unsynced(
    env: &ExecEnv,
    folder: &std::path::Path,
    into: &std::path::Path,
    agreed_here: &AgreedHere,
    sealed: bool,
    sealed_dirs: &std::collections::HashSet<PathBuf>,
    refused: &mut Vec<String>,
) -> Result<Vec<String>, ExecError> {
    let mut rescued = Vec::new();
    let children = match env.vfs.read_dir(folder) {
        Ok(c) => c,
        // A folder that is already gone has nothing to save out of it.
        Err(jd_vfs::VfsError::NotFound(_)) => return Ok(rescued),
        Err(e) => return Err(e.into()),
    };
    for child in children {
        let path = folder.join(&child.name);
        // What a system or an application keeps for itself
        // (`jd_vfs::is_system_file`, `is_system_folder`) is not work: it goes
        // to the trash with the folder, and what is inside a system folder
        // with it. Rescued, a file from a disk's own trash folder came back out
        // of it under an ordinary name and went up to the server.
        let system = match child.kind {
            jd_vfs::EntryKind::Directory => jd_vfs::is_system_folder(&child.name),
            jd_vfs::EntryKind::File => jd_vfs::is_system_file(&child.name),
            _ => false,
        };
        if system {
            continue;
        }
        match child.kind {
            jd_vfs::EntryKind::Directory => {
                // Re-asked at every directory on the way down, and it can only
                // ever become MORE sealed. The server refuses a vault under a
                // plain folder, so on its rules this never differs from the
                // parent's answer; it is written this way so the refusal does
                // not depend on that rule staying true.
                let sealed_here = sealed || sealed_dirs.contains(&path);
                rescued.extend(rescue_unsynced(
                    env,
                    &path,
                    into,
                    agreed_here,
                    sealed_here,
                    sealed_dirs,
                    refused,
                )?);
            }
            jd_vfs::EntryKind::File => {
                if is_on_the_server(env, &path, &child, agreed_here)? {
                    continue;
                }
                // A rescue carries a file OUT of the folder it was in and lets
                // the scan pick it up as something new. Out of an ENCRYPTED
                // folder into a PLAIN one that is a disclosure: the rescued
                // copy is minted as a plain file and goes up with its real name
                // and its bytes in the clear. The user sealed it; no engine
                // housekeeping may unseal it. Into a folder that is itself in
                // the vault it discloses nothing -- it goes up sealed from
                // there -- so a vault subfolder deleted elsewhere gives up its
                // unsent work like any other (B-E3, hostile2 74716). A file
                // left goes to the trash WITH its folder and can be brought
                // back from there; the issue raised by the caller says so.
                if sealed && !sealed_dirs.contains(into) {
                    refused.push(child.name.clone());
                    continue;
                }
                // Its own name where that is free, because this is a rescue and
                // not a conflict — calling it a conflicted copy would describe
                // something that did not happen. The conflict name is the
                // fallback that keeps the rescue from overwriting anything.
                let plain = into.join(&child.name);
                // Anything at all standing there, including a DIRECTORY of the
                // same name -- `into` is a real folder in the user's tree and
                // can hold either. Asked with `fingerprint` alone, a directory
                // read as an empty spot and the rescue renamed a file onto it,
                // which no filesystem allows: the error travelled up out of
                // `trash_local` and the operation was retried against a
                // directory that was never going to move.
                let to = if nothing_at(env, &plain)? {
                    plain
                } else {
                    free_conflict_path(env, &plain, &child.name, &[])?
                };
                // A file held outside its vault keeps its record: the record
                // follows it out and stays held where it lands. Left behind,
                // the scan would mint these bytes as a new PLAIN file. A
                // never-sent record follows too. Both are written before the
                // rename, so the file is never nobody's
                // (`specs/drive_file_ownership.md`, design 2). An established
                // record here is one the server spared: its file is found by
                // its identity at the next scan, and no server move is owed.
                let mut held = None;
                if let Some(fp) = child.fingerprint {
                    let mut follows = false;
                    for h in owners_here(env, &path, fp, true)? {
                        if crate::pass::held_outside_its_vault(env, &h)? {
                            held = Some(h.id);
                            follows = true;
                        } else if h.id.is_provisional() && h.synced_placement.is_none() {
                            follows = true;
                        }
                    }
                    if follows {
                        the_owner_follows_its_file(env, &path, fp, &to, "rescue", Beside::Anywhere)?;
                    }
                }
                env.vfs.rename(&path, &to)?;
                if let Some(id) = held {
                    let name = to
                        .file_name()
                        .map(|n| n.to_string_lossy().to_string())
                        .unwrap_or_default();
                    let where_to = match env.vfs.root().and_then(|r| into.strip_prefix(&r).ok().map(PathBuf::from)) {
                        Some(rel) if !rel.as_os_str().is_empty() => rel.display().to_string(),
                        _ => "the top of your drive".to_string(),
                    };
                    env.store.raise_issue(
                        Some(id),
                        "rescued_from_trash",
                        &format!(
                            "The folder {name} was in was deleted on the server, so it was \
                             moved to {where_to}. It is still encrypted on the server and kept \
                             only on this device until you move it back into the vault."
                        ),
                        (env.now_ms)() as i64,
                    )?;
                    continue;
                }
                rescued.push(child.name.clone());
            }
            _ => {}
        }
    }
    Ok(rescued)
}

/// Forget a folder, and of what was under it only what the SERVER confirms went
/// with it.
///
/// The two cascades are not the same cascade. The server takes the descendants
/// that are there when the trash runs; this store knows the descendants it last
/// believed were there. Those disagree exactly when a child left the folder
/// without this device learning of it yet — its own move whose answer was lost,
/// or another device's move that has not reached the feed here. A record
/// deleted on the strength of the stale half is not recoverable: the strand
/// sweep finds entries whose parent is missing, and a deleted entry is not
/// there to be found, while every change row that described it is already
/// behind this cursor.
///
/// So the believed subtree is only a list of QUESTIONS. Stat answers them, the
/// answers go through the ordinary absorb path, and only what came back gone is
/// forgotten. A spared child comes back alive at its real parent, absorption
/// re-parents it, and it stops being a descendant of this folder at all — it
/// survives structurally rather than by being exempted, which is why the same
/// code covers the lost answer, the other device and a lost stat alike.
///
/// The cost is one extra call for almost any real folder: `drive_stat` is
/// batched five hundred at a time on both sides, and this is paid only on
/// deletes. A stat that fails takes the whole operation with it rather than
/// falling back on belief — the operation retries, and trashing is idempotent.
///
/// # Why the other belief-based forgets are safe, and this one is not
///
/// **Spared implies moved-before-trashed implies absorbed-before-planned.** A
/// child the server spares is one whose move committed BEFORE the trash ran, so
/// its move row carries the lower change id — the feed is ordered by that id on
/// both the mock and the platform, and a pass absorbs the whole batch in order
/// before it plans anything. So any deletion MOTIVATED BY ABSORBED SERVER
/// KNOWLEDGE — `forget`, the `trash_local` arms, the strand sweep — has already
/// repaired the child's parent pointer by the time it decides what to forget,
/// and a spared child cannot be in its doomed set at all.
///
/// The deletion that escapes is the one motivated by nothing the server has
/// said yet: a device trashing a folder it deleted itself, in the same pass as
/// its own move whose FIRST attempt lost its answer. Nothing has been absorbed
/// to correct it and no retry has happened to repair it. That is `trash_remote`,
/// and that is sweep seed 93128.
///
/// `trash_local` is wired through here as well. Under the invariant above that
/// is belt-and-braces rather than load-bearing — it costs one call and covers
/// shapes nobody has enumerated, but a green estate is not evidence it was
/// needed.
/// `None` once done; what to say while it waits where the disk would not
/// hold still long enough to be read (`OpOutcome::Retry`).
fn forget_folder_the_server_confirms(env: &ExecEnv, root: EntityId) -> Result<Option<String>, ExecError> {
    let believed = env.store.subtree_ids(root)?;
    let (provisional, real): (Vec<EntityId>, Vec<EntityId>) = believed
        .into_iter()
        .filter(|id| *id != root)
        .partition(|id| id.is_provisional());

    // A provisional has no server side to ask about, and asking is worse than
    // pointless: `drive_stat` drops every id at or below zero, so provisionals
    // come back in neither `items` nor `missing` -- and a chunk that is ALL
    // provisional leaves nothing to ask, which both servers refuse with a 400
    // that classifies as Withdrawn and puts a spurious warning in front of the
    // user. Belief is the only account of a provisional that exists, which is
    // the same reason the provisional-root arm forgets its subtree wholesale.
    //
    // Nothing is lost by it here: a local file that has not reached the server
    // is rescued out of the folder before the trash, not forgotten with it.
    // One the user moved out of the folder first follows its file, below.

    // With nothing real under it there is nothing to ask the server, but a
    // held file placed here on this disk is still asked after below.
    let answers = if real.is_empty() { Default::default() } else { crate::pass::stat_all(env, &real)? };
    // A SEALED record whose file is still on this disk is not disownable,
    // whatever the server says about the entity. The believed path cannot
    // answer that -- a folder-name trade moves the file without the engine
    // knowing -- so the disk is asked for the inode, once, for the whole loop.
    //
    // Scoped to sealed records for the same reason the folder-mint guard is:
    // forgetting a plain record whose file is still here is a mistake the
    // engine recovers from (the file is re-minted and re-uploaded as itself,
    // and three tests pin that). Forgetting a sealed one lets the next scan
    // meet the file as a stranger and publish it, which nothing undoes.
    //
    // Both halves below carry the same test. For an entity the server calls
    // deleted, `absorb_remote` writes exactly one thing -- `remote_deleted`
    // -- and leaves placement, fingerprint and content alone. So what the
    // skip preserves is that flag staying false: a kept record that said the
    // server had deleted it would be read as a server deletion on the next
    // pass and trashed locally, which is the outcome being refused.
    //
    // What the keep buys, measured: the file is not re-minted plain during
    // this pass. The folder's local trash then takes the directory and the
    // sealed file with it -- sealed, recoverable from the trash, never in the
    // tree as a stranger. The record is left describing a file the trash
    // holds; it does no harm there and is not the thing that publishes.
    //
    // Both questions below are asked of one look at the disk, checked as the
    // pass's own is (`look_at_the_disk`): unchecked, a sealed file moved
    // between two folders while the walk was between them stood nowhere, its
    // record was forgotten, and the next scan published it. Where the folder
    // holds a sealed record, a look that would not settle forgets nothing and
    // the op is tried again. A plain folder goes on with the look it has: a
    // plain child that look missed is met by the next scan where it stands
    // and sent as new, as any child moved out before the delete is, and
    // waiting would tie a folder's trash to churn anywhere on the disk.
    let look = crate::pass::look_at_the_disk(env)?;
    let mut holds_sealed = false;
    for id in env.store.subtree_ids(root)? {
        if env.store.get_entry(id)?.is_some_and(|e| e.is_encrypted) {
            holds_sealed = true;
            break;
        }
    }
    if !look.unsettled.is_empty() && holds_sealed {
        return Ok(Some(format!(
            "files kept changing while this computer read {}; the folder's records are let go once they hold still",
            look.unsettled.iter().map(|u| if u.is_empty() { "the sync folder" } else { u.as_str() }).collect::<Vec<_>>().join(", ")
        )));
    }
    let still_here: std::collections::HashSet<u64> = look.files.iter().map(|o| o.fingerprint.file_id).collect();
    let keep = |id: &EntityId| -> Result<bool, ExecError> {
        Ok(env
            .store
            .get_entry(*id)?
            // A FILE that is sealed: a sealed subfolder carries its directory's
            // id in the same slot, and `still_here` is a set of file inodes.
            .filter(|e| e.is_encrypted && e.id.entity_type == EntityType::File)
            .and_then(|e| e.own_file_id())
            .is_some_and(|id| still_here.contains(&id)))
    };
    // A child the user moved out of the folder before the server's delete
    // reached this device: its own file stands outside the folder. Its
    // record goes with the folder, and the file gets a record of its own
    // where it stands, sent as new -- it is never left without one.
    // Forgotten with nothing in its place, a swap carried it onto another
    // record's path, where it read as that record's edit (hostile2 74414;
    // `specs/drive_file_ownership.md`, E1b). Known by its own id, or on a
    // volume with no ids by its bytes, held by that record alone.
    let on_disk = look.files;
    let positional = env.vfs.personality().positional_file_ids;
    let under = |path: &str, dir: &str| path.starts_with(&format!("{dir}/"));
    let folder_path = match env.store.get_entry(root)? {
        Some(r) => crate::pass::relative_path(env, &r)?,
        None => None,
    };
    let everyone = env.store.every_entry()?;
    let moved_out = |id: &EntityId| -> Result<Option<crate::scan::ObservedFile>, ExecError> {
        let (Some(e), Some(dir)) = (env.store.get_entry(*id)?, folder_path.as_deref()) else {
            return Ok(None);
        };
        if e.id.entity_type != EntityType::File {
            return Ok(None);
        }
        let by_id = e.own_file_id().filter(|id| *id != 0);
        // By bytes only when they are this record's alone, as everywhere in
        // layer 1: another record's file with the same bytes (a copy the
        // user made) is that record's, and minting a second record for it
        // would give one file two (a5's B3).
        let by_bytes = e
            .last_seen_sha
            .clone()
            .or(e.synced_content.as_ref().map(|c| c.sha256.clone()))
            .filter(|sha| {
                everyone.iter().filter(|r| {
                    r.id.entity_type == EntityType::File
                        && (r.last_seen_sha.as_deref() == Some(sha.as_str())
                            || r.synced_content.as_ref().is_some_and(|c| &c.sha256 == sha))
                }).count() == 1
            });
        let hits: Vec<&crate::scan::ObservedFile> = on_disk
            .iter()
            .filter(|o| match by_id {
                Some(id) => o.fingerprint.file_id == id,
                None => positional && by_bytes.as_deref() == Some(o.sha256.as_str()),
            })
            .collect();
        Ok(match hits.as_slice() {
            [o] if !under(&o.path, dir) => Some((*o).clone()),
            _ => None,
        })
    };
    // The names of what was kept, for the user and for the reset's reading
    // of this belt (R8: a belt reports the shape it fired on). Raised once
    // below, on the folder.
    let mut kept: Vec<String> = Vec::new();
    let mut kept_a_child = false;
    // Absorbed before anything is deleted, and deliberately including the ones
    // about to go: if this process dies between here and the deletes below,
    // every confirmed-gone descendant is left marked deleted and the next pass
    // clears it through the ordinary path, instead of the truth dying with the
    // process and the whole question being re-derived from nothing.
    for (id, state) in &answers {
        if state.deleted && keep(id)? {
            kept_a_child = true;
            if let Some(e) = env.store.get_entry(*id)? {
                kept.push(e.effective_local_name().to_string());
            }
            continue;
        }
        crate::pass::absorb_remote(env, *id, state)?;
    }
    // `deleted` here is the server declining to show it to us, which is not
    // quite the same statement as "trashed": a `missing` row means gone OR no
    // longer visible, so an entity this caller has merely lost access to counts
    // as gone. That is the right call for a record whose whole purpose is to
    // tie a local file to something reachable on the server -- but it is two
    // different server statements wearing one flag, and worth knowing if a
    // sharing change ever makes an entity stop being visible without being
    // deleted.
    let gone: std::collections::HashSet<EntityId> = answers
        .iter()
        .filter(|(_, state)| state.deleted)
        .map(|(id, _)| *id)
        .collect();
    // A sealed file held outside its vault (D1) in this folder. Its server
    // side is in its vault, so the folder's subtree does not list it, and
    // forgotten under it the held record named a folder with no record: no
    // path, out of every scan, while its file stood on. A trade had carried
    // that file onto a plain record's path, it read as that record's edit,
    // and its sealed bytes went up as that record's version (hidden kill2
    // 75129). Moved out, it follows its file, still held, as a moved-out
    // child gets a record where it stands; still inside, or found nowhere,
    // it keeps the folder's record, as a kept sealed child does.
    let doomed_folders: std::collections::HashSet<i64> = env
        .store
        .subtree_ids(root)?
        .into_iter()
        .filter(|id| id.entity_type == EntityType::Folder)
        .map(|id| id.server_id)
        .collect();
    // A file never uploaded whose own file the user moved out of the folder
    // before the server's delete reached this device follows its file, as
    // the pass follows one (T1-C): the record is where it stands, and whether
    // it goes up sealed is decided from there. Forgotten, a trade had carried
    // a sealed one onto a plain record's path, the next scan read it as that
    // record's edit, and the vault's bytes went up as a plain version (plat3
    // 75422). Still inside, it goes with the folder to the trash.
    for id in &provisional {
        if id.entity_type == EntityType::File {
            if let (Some(file), Some(root_dir), Some(mut entry)) = (moved_out(id)?, env.vfs.root(), env.store.get_entry(*id)?) {
                if let Some(placement) = aside_placement(env, &root_dir.join(&file.path))?
                    .filter(|p| !p.parent.is_some_and(|f| doomed_folders.contains(&f)))
                {
                    crate::pass::follow_its_file(env, &mut entry, placement)?;
                    continue;
                }
            }
        }
        env.store.forget_entry(*id)?;
    }
    for held in &everyone {
        if held.id.entity_type != EntityType::File
            || held.remote_deleted
            || !held.synced_placement.as_ref().is_some_and(|p| p.parent.is_some_and(|f| doomed_folders.contains(&f)))
            || !crate::pass::held_outside_its_vault(env, held)?
        {
            continue;
        }
        if let (Some(file), Some(root_dir)) = (moved_out(&held.id)?, env.vfs.root()) {
            if let Some(placement) = aside_placement(env, &root_dir.join(&file.path))?
                .filter(|p| !p.parent.is_some_and(|f| doomed_folders.contains(&f)))
            {
                let mut follows = held.clone();
                follows.synced_placement = Some(placement);
                follows.local_name = None;
                env.store.put_entry(&follows)?;
                crate::pass::say_it_is_held(env, &follows)?;
                continue;
            }
        }
        kept_a_child = true;
        kept.push(held.effective_local_name().to_string());
    }
    for id in real {
        if gone.contains(&id) {
            if keep(&id)? {
                kept_a_child = true;
                continue;
            }
            if let (Some(file), Some(root_dir)) = (moved_out(&id)?, env.vfs.root()) {
                if let Some(placement) = aside_placement(env, &root_dir.join(&file.path))? {
                    let mut found = crate::pass::blank(EntityId::file(env.store.next_provisional_id()?), &placement);
                    found.own_file = Some(file.fingerprint.identity()).filter(|i| i.file_id != 0);
                    found.last_seen_sha = Some(file.sha256.clone());
                    found.is_encrypted = crate::pass::parent_is_encrypted(env, placement.parent)?;
                    if found.is_encrypted && env.vault.is_none() {
                        found.status = LocalStatus::PendingKey;
                    }
                    if let Some(mut old) = env.store.get_entry(id)? {
                        old.own_file = None;
                        env.store.put_entry(&old)?;
                    }
                    env.store.put_entry(&found)?;
                }
            }
            env.store.forget_entry(id)?;
        }
    }
    // A kept child needs its parent chain to resolve, or it is kept in name
    // only: `known_local` drops any entry whose path cannot be built, so the
    // scan sees the file as untracked and mints it anyway. Forgetting the
    // folder under a child just refused to be disowned undoes the refusal.
    if kept_a_child {
        // Said once per folder: the user is owed the sentence, and the
        // sweep reads the belt's fires from it.
        let already = env
            .store
            .open_issues()?
            .iter()
            .any(|i| i.kind == SEALED_RECORD_KEPT && i.entity == Some(root));
        if !already {
            kept.sort();
            kept.dedup();
            env.store.raise_issue(
                Some(root),
                SEALED_RECORD_KEPT,
                &format!(
                    "{} sealed file(s) here are still on this computer although the server \
                     has deleted their folder; their records were kept so nothing is sent \
                     again in the clear, and the files go to this computer's trash with the \
                     folder: {}",
                    kept.len(),
                    summarise(&kept),
                ),
                (env.now_ms)() as i64,
            )?;
        }
        return Ok(None);
    }
    env.store.forget_entry(root)?;
    Ok(None)
}

/// A sealed file's record kept although the server deleted its folder --
/// fix 4 of 87ca2389 (the keep-record belt) has fired. The reset's WP3
/// reads this belt's bar from these issues.
pub(crate) const SEALED_RECORD_KEPT: &str = "sealed_record_kept";

/// A folder with a second disk mounted at it or inside it does not go to the
/// trash ([`jd_vfs::VfsError::DiskInside`]). Asked before anything is carried
/// out of the folder for its trash: what never reached the server is on that
/// disk, and a rescue off it is a move no rename makes (traced on a Linux run:
/// the disk's own trash folder rescued, refused, and said as a move between
/// disks nobody asked for).
fn no_disk_inside(env: &ExecEnv, path: &std::path::Path) -> Result<(), ExecError> {
    match env.vfs.disk_mounted_in(path) {
        Some(mount) => Err(jd_vfs::VfsError::DiskInside { folder: path.to_path_buf(), mount }.into()),
        None => Ok(()),
    }
}

fn trash_local(env: &ExecEnv, op: &Op) -> Result<OpOutcome, ExecError> {
    let Some(entry) = require_entry(env, op.entity)? else {
        return Ok(OpOutcome::Overtaken(
            "the entry is no longer tracked".into(),
        ));
    };
    let path = match local_path(env, &entry)? {
        Placed::At(p) => p,
        // No chain of folders left to build a path from, so there is provably
        // nothing on this disk to put in the trash — and the record has to go
        // with that conclusion rather than survive it. Returning here and
        // leaving the entry is how a device ends up planning the same trash
        // every pass forever: the operation is dropped as overtaken, nothing
        // changes, and the entry keeps saying it is waiting on work that can
        // never happen.
        //
        // An unplugged drive is the opposite case and keeps waiting. The whole
        // point of telling the two apart is that a volume that is not there
        // must never be read as "every file is gone".
        Placed::Not(Unplaced::AncestorMissing) => {
            // Belief-based, and safe for the reason
            // `forget_folder_the_server_confirms` sets out: this arm is reached
            // off absorbed server knowledge, so a spared child's move row has
            // already been taken in and its pointer repaired.
            if op.entity.entity_type == EntityType::Folder {
                env.store.delete_subtree(op.entity)?;
            } else {
                env.store.delete_entry(op.entity)?;
            }
            return Ok(OpOutcome::Overtaken(
                "the folder it was in is no longer tracked".into(),
            ));
        }
        Placed::Not(why) => return Ok(why.outcome()),
    };
    // Only this record's own file goes to the trash (T1-D). A swap in the pass
    // can have put another file at its path, and trashing that one took
    // another record's file while the file left at that record's path read as
    // its replacement (kill2 75129). The record stays, and the next scan
    // decides from where its own file is.
    if let Some(own) = trusted_own_file(env, &entry) {
        if env.vfs.fingerprint(&path)?.is_some_and(|here| here.identity() != own) {
            return Ok(OpOutcome::Overtaken(format!(
                "{} is another file; deciding again from what is there now",
                path.display(),
            )));
        }
    }
    // And the file must still hold what both sides agreed. Where the disk
    // cannot say which file is the record's own, the bytes say it, as the
    // download's last gate reads them: on a disk without births the path's
    // word trashed the file a swap had put there. Where it can, its own file
    // by identity is not enough either: the user can edit it in place after
    // the look this trash was decided on -- a trash queued in a pass that
    // died before running it, then run in the next, after the edit. An edit
    // beats a delete, and one nobody else has seen exists only here; it
    // stands down, and the next look meets the edit (killplat 81365).
    if op.entity.entity_type == EntityType::File && !its_agreed_file_is_here(env, &entry, &path)? {
        return Ok(OpOutcome::Overtaken(format!(
            "{} is not the file the server deleted; deciding again from what is there now",
            path.display(),
        )));
    }
    // Parked aside by the create that took its name, and killed before the
    // rename: the record says the scratch name, the directory still stands at
    // the folder's own. Read as already gone, the trash would record itself
    // done and leave the directory for the create to take. The park is
    // undone instead, and the next round parks it again with the moves out
    // of it in hand, so the parked state lasts no longer than it has to.
    if op.entity.entity_type == EntityType::Folder && parked_directory_left_at_its_name(env, &entry)?.is_some() {
        let mut home = entry.clone();
        home.local_name = None;
        env.store.put_entry(&home)?;
        return Ok(OpOutcome::Overtaken("its park never happened; deciding again from where it stands".into()));
    }
    if op.entity.entity_type == EntityType::Folder {
        // A file standing at the folder's path is not the folder. The folder
        // went, something else took the name, and this op is not about it: the
        // state it wanted -- that folder gone from here -- already holds.
        //
        // Falling through instead is wrong twice over. Reading the folder to
        // rescue what is inside it cannot be done to a file, so the op fails
        // and retries on a premise that will never come back true; and if it
        // got past that, the trash below would bin a file this op was never
        // about. A folder trashed on the server while another device sent a
        // file of the same name is all it takes, and the rig found the fleet
        // still busy on an empty plan a whole campaign later.
        if env.vfs.fingerprint(&path)?.is_some() {
            env.store.delete_subtree(op.entity)?;
            return Ok(OpOutcome::Done);
        }
        no_disk_inside(env, &path)?;
        // Nor while a folder the user moved in stands inside it unseen: one
        // whose directory is here, by its id, while both its agreement and the
        // server keep it elsewhere, and that nothing yet notes as standing
        // away. The look this op was decided on came before the move -- a
        // create answered on a retry agreed the folder where its first
        // attempt asked for it, or the user moved it while the pass ran -- so
        // the put-back below cannot see it, and trashed with this folder it
        // goes whole, read by the next scan as deleted here and trashed on
        // the server with everything in it (winname 123909). Tried again
        // after the next look, which notes where it stands, and kept queued
        // meanwhile: a park this trash is to take -- a deleted folder's
        // directory set aside under a scratch name for it (B-E1) -- counts as
        // live only while its trash is on the list, and dropped here, the
        // walk swept the park as litter with the unsent work inside it
        // (plat-four-long 43211).
        if let Some(name) = a_folder_moved_in_unseen(env, &path, op.entity.server_id)? {
            return Ok(OpOutcome::Retry(format!(
                "{name} was moved into it since this was decided; trying again once the next look notes where it stands"
            )));
        }
        // Not while something inside this directory belongs elsewhere on the
        // server. The trash below takes what is under the directory now; the
        // rescue before it saves only what never reached the server; and a
        // child the server has MOVED OUT -- live, under another folder, its
        // local copy still here because its new name cannot be placed on this
        // disk yet -- is neither. Trashed with the parent, its record stands
        // with an agreement and no directory, the next pass reads that as the
        // user deleting it, and the server's copy goes to the trash after the
        // local one. The server-side trash already waits for a move still on
        // its way out; this is the same rule for a move still on its way in,
        // kept across the passes until the child can be placed. Estate seed
        // 16062180, by way of a peer's abandoned park.
        // Read from the store again once a folder has gone back: the list is
        // a snapshot, and its copy of the folder still stands where the user
        // dropped it. Judged from that copy, the folder now sitting at its
        // own home reads as something in the way, and the trash waits on a
        // put-back already done.
        let mut put_back_one = false;
        for snapshot in env.store.every_entry()? {
            let e = if put_back_one {
                match env.store.get_entry(snapshot.id)? {
                    Some(e) => e,
                    None => continue,
                }
            } else {
                snapshot
            };
            if e.id == op.entity || e.id.is_provisional() || e.remote_deleted {
                continue;
            }
            if !local_chain_passes(env, &e, op.entity.server_id)? {
                continue;
            }
            if sits_under(env, e.id, op.entity.server_id)? {
                continue;
            }
            // Held outside its vault: its server copy lives elsewhere for good,
            // and nothing will ever move it here. The rescue below carries it
            // out instead.
            if crate::pass::held_outside_its_vault(env, &e)? {
                continue;
            }
            // A child that can move on its own -- a park being put back, a
            // move still queued -- clears in a pass or two, and the wait is
            // nobody's business. A child parked for good as far as this
            // device can see (no key for it, out of scope, a name this disk
            // cannot hold) holds the folder here until that ends, and a wait
            // with no end in sight and nothing said is the silent-busy shape
            // this engine refuses. Said as a state: raised while the trash
            // waits, and withdrawn below the moment it stops waiting.
            //
            // Parked anywhere on its way up to this folder: a file inside a
            // subfolder waiting for a key is itself Synced, and it is the
            // subfolder that cannot move.
            // Here only because the user moved it in: a folder whose directory
            // stands in this one while the server keeps it outside, where it
            // was. That move can never reach the server -- the folder it went
            // into is in the trash -- and nothing will ever bring the child
            // here either, so the wait above has no end. The move loses to the
            // delete: the directory goes back where the server keeps it, with
            // everything in it, and the user is told. Read from where it
            // stands, not from the queue: a move refused as overtaken is off
            // the queue between plans (seed 73036).
            match put_back_a_folder_moved_in(env, &entry, op.entity.server_id, &e)? {
                PutBack::Done => {
                    put_back_one = true;
                    continue;
                }
                PutBack::NotMovedIn => {}
                PutBack::Blocked(name) => {
                    env.store.raise_issue(
                        Some(op.entity),
                        "trash_waits",
                        &format!(
                            "{} was deleted on the server, but {name} was moved into it here and \
                             cannot go back to where the server keeps it yet; the folder stays \
                             until it can",
                            entry.remote.name
                        ),
                        (env.now_ms)() as i64,
                    )?;
                    return Ok(OpOutcome::Retry(format!(
                        "{name} was moved into it here and cannot go back yet ({})",
                        e.id.server_id
                    )));
                }
            }
            if local_chain_parked(env, &e, op.entity.server_id)? {
                env.store.raise_issue(
                    Some(op.entity),
                    "trash_waits",
                    &format!(
                        "{} was deleted on the server, but {} inside it now lives elsewhere on \
                         the server and cannot be moved there on this device yet; the folder \
                         stays until it can",
                        entry.remote.name, e.remote.name
                    ),
                    (env.now_ms)() as i64,
                )?;
            }
            return Ok(OpOutcome::Retry(format!(
                "something inside it now lives elsewhere on the server and has not been moved here yet ({})",
                e.id.server_id
            )));
        }
        for issue in env.store.open_issues()? {
            if issue.kind == "trash_waits" && issue.entity == Some(op.entity) {
                env.store.dismiss_issue(issue.issue_id)?;
            }
        }
        if let Some(parent) = path.parent() {
            let sealed_dirs = sealed_folder_dirs(env)?;
            let mut refused: Vec<String> = Vec::new();
            // No ids to go on (a FAT or exFAT volume): what the server held
            // here is known by the bytes its records agreed on. The server
            // took them with the folder, so deleted records count -- and only
            // what the SERVER had under it. A file the user moved in here,
            // followed by its bytes while its move had not reached the
            // server, is not taken by the server's cascade: it is carried out
            // beside the folder like any work the server does not have here.
            // Counted by where it stood here, it went to the trash with the
            // folder, its record read it as deleted, and that delete took an
            // edit made on another device to the server's trash (FAT kill2
            // 75102).
            let mut agreed_here = AgreedHere { folder: Some(entry.id.server_id), ..AgreedHere::default() };
            if env.vfs.personality().positional_file_ids {
                for e in env.store.every_entry()? {
                    if e.id.entity_type == EntityType::File
                        && !e.id.is_provisional()
                        && sits_under(env, e.id, entry.id.server_id)?
                    {
                        if let Some(c) = e.synced_content.as_ref() {
                            agreed_here.contents.insert(c.sha256.clone());
                        }
                    }
                }
            }
            let rescued = rescue_unsynced(
                env,
                &path,
                parent,
                &agreed_here,
                entry.is_encrypted,
                &sealed_dirs,
                &mut refused,
            )?;
            if !refused.is_empty() {
                env.store.raise_issue(
                    Some(entry.id),
                    "sealed_not_rescued",
                    &format!(
                        "{} file(s) here are inside a vault and were left in the \
                         folder rather than moved out of it, because moving them \
                         out would publish them. They went to the trash with the \
                         folder and can be recovered from there: {}",
                        refused.len(),
                        summarise(&refused),
                    ),
                    (env.now_ms)() as i64,
                )?;
            }
            if !rescued.is_empty() {
                let detail = format!(
                    "{} file(s) here had not reached the server yet and were moved to {} \
                     rather than going to the trash with the folder: {}",
                    rescued.len(),
                    parent.display(),
                    summarise(&rescued),
                );
                env.store.raise_issue(
                    Some(op.entity),
                    "rescued_from_trash",
                    &detail,
                    (env.now_ms)() as i64,
                )?;
            }
        }
    }
    match env.vfs.trash(&path) {
        Ok(()) => {}
        // Gone already is the outcome we wanted.
        Err(jd_vfs::VfsError::NotFound(_)) => {}
        Err(e) => return Err(e.into()),
    }
    if op.entity.entity_type == EntityType::Folder {
        // The whole subtree, not just the folder. Deleting the folder alone
        // leaves its children naming a parent that is gone, and an entry with
        // no parent has no path — a pass finds work by resolving paths, so
        // those entries are never considered again and the files behind them
        // sit there forever.
        //
        // But only what the server actually took: it cascaded over what was
        // there, and this store may still believe a child is inside that has
        // already left.
        if let Some(why) = forget_folder_the_server_confirms(env, op.entity)? {
            return Ok(OpOutcome::Retry(why));
        }
    } else {
        env.store.delete_entry(op.entity)?;
    }
    Ok(OpOutcome::Done)
}

fn trash_remote(env: &ExecEnv, op: &Op) -> Result<OpOutcome, ExecError> {
    // A folder goes with everything under it, here as everywhere else.
    // `all_entries` walks DOWN from the root, so an entry whose parent has been
    // dropped is never visited, never decided about and never cleared -- and no
    // issue is raised, because nothing can see it to complain. `trash_local`
    // and `forget` are already written this way; this verb was not, and it is
    // the one the user reaches by deleting a folder on their own computer.
    //
    // Folders only. `children_of` matches on parent id alone, with nothing to
    // say the parent is a folder, and a file's server id can coincide with a
    // folder's -- so handing it a file id would sweep away an unrelated
    // folder's contents.
    // `Some`: what to say while the folder's records wait for the disk to
    // hold still (`forget_folder_the_server_confirms`).
    let forget_here = |env: &ExecEnv| -> Result<Option<String>, ExecError> {
        if op.entity.entity_type == EntityType::Folder {
            // Only what the server confirms went with it. Its cascade took the
            // descendants that were there; this store knows the ones it last
            // believed were there, and a child that left without this device
            // hearing of it is in the second list and not the first.
            return forget_folder_the_server_confirms(env, op.entity);
        }
        env.store.delete_entry(op.entity)?;
        Ok(None)
    };
    if op.entity.is_provisional() {
        // It never reached the server. Forgetting it locally is the whole job --
        // and a provisional folder can perfectly well have provisional children
        // beneath it, which have nowhere to belong once it goes.
        //
        // Belief is the only account of a provisional subtree that exists, so
        // it is forgotten wholesale: there is nothing to ask the server about,
        // and nothing it could answer.
        if op.entity.entity_type == EntityType::Folder {
            env.store.delete_subtree(op.entity)?;
        } else {
            env.store.delete_entry(op.entity)?;
        }
        return Ok(OpOutcome::Done);
    }
    // A folder is not trashed while something inside it is still on its way
    // out. The server's cascade takes whatever is under the folder at the
    // moment of the trash, and a move that has not landed yet -- refused for
    // now, or waiting on a folder still being created -- leaves its entity
    // under this one. Deletes run last in a round for exactly this reason;
    // this is the same rule, kept across the retries the round cannot see.
    if op.entity.entity_type == EntityType::Folder {
        for queued in env.store.queued_ops()? {
            if queued.kind != "move_remote" || queued.op_id == op.op_id {
                continue;
            }
            if sits_under(env, queued.entity, op.entity.server_id)? {
                return Ok(OpOutcome::Retry(format!(
                    "something inside it is still being moved out ({})",
                    queued.entity.server_id
                )));
            }
        }
    }
    // A file of its own is not trashed once the server has moved past this
    // device's agreement: a delete only ever wins against unchanged content,
    // and a round never plans one otherwise, so a head past the agreement is
    // an edit that came in after this was decided -- queued in an earlier
    // pass, refused or killed. Stood down, it leaves the journal, and the
    // next round decides again, where the edit wins (B-O1).
    if op.entity.entity_type == EntityType::File {
        if let Some(e) = env.store.get_entry(op.entity)? {
            if !e.remote_deleted && crate::reconcile::server_moved_past_agreement(&e) {
                return Ok(OpOutcome::Overtaken("it was edited on the server since this was decided".into()));
            }
        }
    }
    // Nor a folder while a file inside it has been edited on the server since
    // this device agreed on it AND since the trash was decided. A trash
    // decided before the edit was heard of would have the server's cascade
    // take it; stood down, it leaves the journal, and the next round decides
    // again: an edit beats a delete, and the folder comes back for it
    // (`round`, B-O1). What the server had changed when the trash was
    // decided, that round judged (`decided_at`); stood down for that too, a
    // file moved in from elsewhere with an edit -- which no round keeps a
    // folder for -- held the trash every pass for ever. A file another device
    // saved that this device never had counts the same, once it arrived after
    // the trash was decided: new content beats a delete as an edit does, and
    // the next round keeps the folder for it (owner decision D1). Not this
    // device's own file never sent, which goes with the folder its user
    // deleted. Walked down the server's tree as this store has it, folder by
    // folder.
    if op.entity.entity_type == EntityType::Folder {
        let decided_at = serde_json::from_str::<Value>(&op.params)
            .ok()
            .and_then(|p| p.get("decided_at").and_then(Value::as_i64))
            .unwrap_or(0);
        let mut below = vec![op.entity.server_id];
        let mut guard = 0;
        while let Some(folder) = below.pop() {
            guard += 1;
            if guard > 100_000 {
                return Err(ExecError::Contract("folder tree has a loop in it".into()));
            }
            for e in env.store.children_of(Some(folder))? {
                match e.id.entity_type {
                    EntityType::Folder => below.push(e.id.server_id),
                    EntityType::File => {
                        if !e.remote_deleted && e.head_change_id > decided_at && crate::reconcile::server_moved_past_agreement(&e) {
                            return Ok(OpOutcome::Overtaken(format!(
                                "a file inside it was edited on the server since this was decided ({})",
                                e.id.server_id
                            )));
                        }
                        if !e.remote_deleted && e.head_change_id > decided_at && !e.is_established() && !e.id.is_provisional() {
                            return Ok(OpOutcome::Overtaken(format!(
                                "a new file arrived in it since this was decided ({})",
                                e.id.server_id
                            )));
                        }
                    }
                }
            }
        }
    }
    // What this device had heard of when the trash was decided, so the server
    // refuses it if something inside changed after: an edit or a new file
    // that reached the server between this device's last read of the feed
    // and this request, which no walk above can see (clean3 74927;
    // `specs/drive_trash_unchanged_since.md`): the change the round was
    // decided at, fixed in the op so a retry sends the same request under the
    // same key. Left out when there is none -- an op journalled before trashes
    // carried one -- rather than sent as zero, which the server reads as
    // "nothing agreed".
    let unchanged_since = serde_json::from_str::<Value>(&op.params)
        .ok()
        .and_then(|p| p.get("decided_at").and_then(Value::as_i64))
        .filter(|c| *c > 0);
    let mut body = json!({
        "entity_type": op.entity.entity_type.to_string(),
        "entity_id": op.entity.server_id,
    });
    if let Some(since) = unchanged_since {
        body["unchanged_since"] = json!(since);
    }
    match env
        .api
        .action_idempotent("drive_trash", body, &op.idempotency_key)
    {
        Ok(_) => {}
        // Already gone from the server is the outcome we wanted.
        Err(ProtoError::Api { status: 404, .. }) => {}
        Err(e) if e.reason() == Some("not_found") => {}
        // Something inside changed after this was decided. Nothing is wrong:
        // somebody else's work arrived. The next pass reads it and decides
        // again, keeping the folder for it (B-O1, D1). A refusal in prose
        // alone keeps its ordinary reading -- withdrawn, and said -- since
        // nothing says it was this one.
        Err(e) if e.changed_since() => {
            return Ok(OpOutcome::Overtaken("something in it changed on the server since this was decided".into()));
        }
        Err(e) => return Err(e.into()),
    }
    // The server took the folder, and its own cascade takes what was inside it,
    // so there is nothing under here left to agree about.
    if let Some(why) = forget_here(env)? {
        return Ok(OpOutcome::Retry(why));
    }
    Ok(OpOutcome::Done)
}

/// A folder record whose directory stands under `top`, the directory of the
/// folder `folder`, while its agreement and the server both keep it outside
/// `folder`, and that is not noted as standing away nor carried by a folder
/// that is. Read by directory id, on volumes whose ids name directories;
/// elsewhere `None`.
fn a_folder_moved_in_unseen(env: &ExecEnv, top: &std::path::Path, folder: i64) -> Result<Option<String>, ExecError> {
    let personality = env.vfs.personality();
    if !personality.stable_file_identity || personality.positional_file_ids {
        return Ok(None);
    }
    let agreed_outside = |e: &Entry| -> Result<bool, ExecError> {
        let mut parent = e.agreed_placement().parent;
        let mut guard = 0;
        while let Some(p) = parent {
            if p == folder {
                return Ok(false);
            }
            guard += 1;
            if guard > 512 {
                return Err(ExecError::Contract("folder tree has a loop in it".into()));
            }
            parent = env.store.get_entry(EntityId::folder(p))?.and_then(|f| f.agreed_placement().parent);
        }
        Ok(true)
    };
    // A folder noted as standing away is the put-back's (below), and so is
    // everything it carries: the walk does not go into it.
    // Keyed by id and birth, read as the scan reads them: a birth of 0, on
    // either side, is one the volume did not say, and matches any. An id a
    // deleted folder left behind and a new directory took has a new birth,
    // and is no record's.
    let mut outside: std::collections::HashMap<(u64, u64), String> = std::collections::HashMap::new();
    let mut standing: std::collections::HashSet<(u64, u64)> = std::collections::HashSet::new();
    for e in env.store.every_entry()? {
        if e.id.entity_type != EntityType::Folder
            || e.id.is_provisional()
            || e.id.server_id == folder
            || e.remote_deleted
        {
            continue;
        }
        let Some(fp) = e.synced_fingerprint.filter(|f| f.file_id != 0) else { continue };
        let id = (fp.file_id, fp.birth_ns);
        if e.standing_away().is_some() {
            standing.insert(id);
            continue;
        }
        if sits_under(env, e.id, folder)? || !agreed_outside(&e)? {
            continue;
        }
        outside.insert(id, e.effective_local_name().to_string());
    }
    if outside.is_empty() {
        return Ok(None);
    }
    let mut stack = vec![top.to_path_buf()];
    let mut guard = 0;
    while let Some(dir) = stack.pop() {
        guard += 1;
        if guard > 100_000 {
            return Err(ExecError::Contract("folder tree too deep to read".into()));
        }
        // A directory gone or unlistable holds nothing to find here; what the
        // trash makes of it is the trash's to say, as it always has.
        let Ok(children) = env.vfs.read_dir(&dir) else { continue };
        for child in children {
            if child.kind != jd_vfs::EntryKind::Directory {
                continue;
            }
            let at = dir.join(&child.name);
            let here = env.vfs.directory_identity(&at).ok().flatten();
            let is = |(file_id, birth): &(u64, u64)| {
                here.is_some_and(|h| h.file_id == *file_id && (h.birth_ns == 0 || *birth == 0 || h.birth_ns == *birth))
            };
            if let Some((_, name)) = outside.iter().find(|(k, _)| is(k)) {
                return Ok(Some(name.clone()));
            }
            if standing.iter().any(is) {
                continue;
            }
            stack.push(at);
        }
    }
    Ok(None)
}

/// A move's rename landed and the move after it was refused: the server now
/// holds the new name, in the old folder. Written down at once, so nothing
/// later in this pass acts on the old name -- a put-back of the folder this
/// one was moved into sent it home under a name the server no longer gives it,
/// and the next pass renamed it again (B-VP4). Its agreement takes the name
/// where it agreed the folder, and a note of where it stands keeps measuring
/// against that agreement.
fn record_a_landed_rename(env: &ExecEnv, id: EntityId, at: Option<&Placement>, planned: &str) -> Result<(), ExecError> {
    let Some(at) = at else { return Ok(()) };
    // Only the name this op was planned for, which is the name the disk
    // already wears: a scratch name a park stepped into, or a conflict name
    // the disk has not followed yet, is no name to agree on. Those halves are
    // left as before, for the change feed to bring.
    if at.name != planned || jd_vfs::is_internal(&at.name) {
        return Ok(());
    }
    let Some(mut entry) = env.store.get_entry(id)? else { return Ok(()) };
    if entry.remote.parent != at.parent || entry.remote.name == at.name {
        return Ok(());
    }
    let was_standing = entry.standing_away().is_some();
    entry.remote.name = at.name.clone();
    // The local name on record was the old name's; the new one is what the
    // disk wears where it stands, and none where that is the name itself.
    if entry.local_name.is_some() {
        entry.local_name = entry
            .standing_away()
            .map(|s| s.here.name.clone())
            .filter(|here| *here != at.name);
    }
    if let Some(agreed) = entry.synced_placement.as_mut() {
        if agreed.parent == at.parent {
            agreed.name = at.name.clone();
        }
    }
    if was_standing {
        if let (Some(stands), Some(agreed)) = (entry.stands_at.as_mut(), entry.synced_placement.clone()) {
            stands.agreed = agreed;
        }
    }
    env.store.put_entry(&entry)?;
    Ok(())
}

/// What became of a folder the user moved into a folder being trashed here.
enum PutBack {
    /// It went back where the server keeps it.
    Done,
    /// Nothing on the way down to this entry was moved in by the user.
    NotMovedIn,
    /// One was, and it cannot go back yet: named.
    Blocked(String),
}

/// Put back the folder the user moved into `folder`, on `child`'s way down
/// to it: the highest folder on that chain whose directory stands away from
/// its agreement (`Entry::standing_away`) while its agreement and the server
/// both keep it outside `folder`. A folder the server moved IN is not one of
/// them -- it has no `stands_at` -- and keeps the wait above.
///
/// The directory is renamed to its agreed path, its note of where it stood is
/// cleared and its queued move withdrawn in the same step, so the next scan
/// reads it as home and plans nothing. Blocked when its agreed parent is not
/// on this disk, or something already stands at its agreed name.
fn put_back_a_folder_moved_in(
    env: &ExecEnv,
    trashed: &Entry,
    folder: i64,
    child: &Entry,
) -> Result<PutBack, ExecError> {
    let agreed_outside = |e: &Entry| -> Result<bool, ExecError> {
        let mut parent = e.agreed_placement().parent;
        let mut guard = 0;
        while let Some(p) = parent {
            if p == folder {
                return Ok(false);
            }
            guard += 1;
            if guard > 512 {
                return Err(ExecError::Contract("folder tree has a loop in it".into()));
            }
            parent = env.store.get_entry(EntityId::folder(p))?.and_then(|f| f.agreed_placement().parent);
        }
        Ok(true)
    };
    let mut moved_in: Option<Entry> = None;
    let mut at = Some(child.clone());
    let mut guard = 0;
    while let Some(e) = at {
        if e.id.entity_type == EntityType::Folder && e.id.server_id == folder {
            break;
        }
        guard += 1;
        if guard > 512 {
            return Err(ExecError::Contract("folder tree has a loop in it".into()));
        }
        if e.id.entity_type == EntityType::Folder
            && !e.id.is_provisional()
            && e.standing_away().is_some()
            && !sits_under(env, e.id, folder)?
            && agreed_outside(&e)?
        {
            moved_in = Some(e.clone());
        }
        at = match e.local_placement().parent {
            Some(p) => env.store.get_entry(EntityId::folder(p))?,
            None => None,
        };
    }
    let Some(mut moved) = moved_in else {
        return Ok(PutBack::NotMovedIn);
    };
    let name = moved.effective_local_name().to_string();
    let (Placed::At(from), Placed::At(home)) = (local_path(env, &moved)?, agreed_local_path(env, &moved)?) else {
        return Ok(PutBack::Blocked(name));
    };
    let home_parent_here = home.parent().is_some_and(|p| env.vfs.read_dir(p).is_ok());
    if !home_parent_here || !nothing_at(env, &home)? {
        return Ok(PutBack::Blocked(name));
    }
    // A home on the other side of a second disk mounted inside the root is
    // one no rename reaches: the folder cannot go back, so the trash waits
    // and says why, the same as for a home that is taken.
    if env.vfs.crosses_a_disk(&from, &home).is_some() {
        return Ok(PutBack::Blocked(name));
    }
    match env.vfs.rename(&from, &home) {
        Ok(()) => {}
        Err(jd_vfs::VfsError::OtherVolume { .. }) => return Ok(PutBack::Blocked(name)),
        Err(e) => return Err(e.into()),
    }
    moved.stands_at = None;
    env.store.put_entry(&moved)?;
    for queued in env.store.queued_ops()? {
        if queued.kind == "move_remote" && queued.entity == moved.id {
            env.store.drop_op(queued.op_id)?;
        }
    }
    env.store.raise_issue(
        Some(moved.id),
        "move_undone",
        &format!(
            "{name} was moved into {} on this computer while {} was deleted on another, so the \
             move could not be kept: {name} is back where it was, with everything in it",
            trashed.remote.name, trashed.remote.name
        ),
        (env.now_ms)() as i64,
    )?;
    Ok(PutBack::Done)
}

/// Is this entity, as the server has it, somewhere under this folder?
/// Does this entry's LOCAL placement -- the agreement, or the placeholder tie,
/// or failing both the server's word -- lie under `folder`? The local twin of
/// `sits_under`, which asks the same of where the server has it.
fn local_chain_passes(env: &ExecEnv, entry: &Entry, folder: i64) -> Result<bool, ExecError> {
    let mut parent = entry.local_placement().parent;
    let mut guard = 0;
    while let Some(p) = parent {
        if p == folder {
            return Ok(true);
        }
        guard += 1;
        if guard > 512 {
            return Err(ExecError::Contract("folder tree has a loop in it".into()));
        }
        parent = match env.store.get_entry(EntityId::folder(p))? {
            Some(f) => f.local_placement().parent,
            None => None,
        };
    }
    Ok(false)
}

/// Is this entry, or any folder on its local chain below `folder`, parked --
/// anything but `Synced`, so waiting for a key, out of scope, or unsyncable?
fn local_chain_parked(env: &ExecEnv, entry: &Entry, folder: i64) -> Result<bool, ExecError> {
    if entry.status != LocalStatus::Synced {
        return Ok(true);
    }
    let mut parent = entry.local_placement().parent;
    let mut guard = 0;
    while let Some(p) = parent {
        if p == folder {
            break;
        }
        guard += 1;
        if guard > 512 {
            return Err(ExecError::Contract("folder tree has a loop in it".into()));
        }
        parent = match env.store.get_entry(EntityId::folder(p))? {
            Some(f) if f.status != LocalStatus::Synced => return Ok(true),
            Some(f) => f.local_placement().parent,
            None => None,
        };
    }
    Ok(false)
}

fn sits_under(env: &ExecEnv, id: EntityId, folder: i64) -> Result<bool, ExecError> {
    let Some(entry) = env.store.get_entry(id)? else {
        return Ok(false);
    };
    let mut parent = entry.remote.parent;
    let mut guard = 0;
    while let Some(p) = parent {
        if p == folder {
            return Ok(true);
        }
        guard += 1;
        if guard > 512 {
            return Err(ExecError::Contract("folder tree has a loop in it".into()));
        }
        parent = match env.store.get_entry(EntityId::folder(p))? {
            Some(f) => f.remote.parent,
            None => None,
        };
    }
    Ok(false)
}

/// The two sides already hold the same thing. Record the agreement and move no
/// bytes — but only after checking, because adopting on a guess is how a sync
/// engine loses an edit it never looked at.
fn adopt(env: &ExecEnv, op: &Op) -> Result<OpOutcome, ExecError> {
    let Some(mut entry) = require_entry(env, op.entity)? else {
        return Ok(OpOutcome::Overtaken(
            "the entry is no longer tracked".into(),
        ));
    };
    if entry.id.entity_type == EntityType::Folder {
        entry.synced_placement = Some(entry.remote.clone());
        entry.status = LocalStatus::Synced;
        env.store.put_entry(&entry)?;
        return Ok(OpOutcome::Done);
    }

    let path = match local_path(env, &entry)? {
        Placed::At(p) => p,
        Placed::Not(why) => return Ok(why.outcome()),
    };
    // One handle, as the upload reads: the fingerprint recorded below is the
    // file whose bytes were hashed, whatever the path holds by then.
    let Some((mut reader, fingerprint)) = env.vfs.open_file(&path)? else {
        return Ok(OpOutcome::Overtaken(
            "the file is no longer on this computer".into(),
        ));
    };
    let local_sha = match env
        .store
        .cached_hash(fingerprint, env.vfs.personality().mtime_granularity_ns)?
    {
        Some(s) => s,
        None => {
            let s = hash_of(&mut *reader)?;
            env.store.cache_hash(
                fingerprint,
                &s,
                Some(op.entity),
                (env.now_ms)().saturating_mul(1_000_000),
            )?;
            s
        }
    };
    let remote_sha = entry.remote_content.as_ref().map(|c| c.sha256.clone());
    if remote_sha.as_deref() != Some(local_sha.as_str()) {
        return Ok(OpOutcome::Overtaken(
            "the two sides turned out not to match after all".into(),
        ));
    }

    let content = entry.remote_content.clone();
    agree(&mut entry, content, Some(fingerprint));
    // The link, for the same reason the upload's settled arm writes it: the
    // cached branch above named no entity.
    env.store.cache_hash(fingerprint, &local_sha, Some(entry.id), (env.now_ms)().saturating_mul(1_000_000))?;
    env.store.put_entry(&entry)?;
    Ok(OpOutcome::Done)
}

/// Write down that this computer and the server put the file in the same place.
///
/// Nothing is moved, uploaded or downloaded — the file is already where both
/// sides want it. What changes is the record of where the engine believes it
/// lives, which is what the next scan searches and what naming treats as this
/// entry's claim on a name.
///
/// Guarded on the server's placement being the one that was agreed to, because
/// between planning this and running it somebody may have moved the file again;
/// recording an agreement that has already lapsed is how a record starts
/// describing a folder the file is not in, which is the very thing this exists
/// to prevent.
fn adopt_placement(env: &ExecEnv, op: &Op, to: Placement) -> Result<OpOutcome, ExecError> {
    let Some(mut entry) = require_entry(env, op.entity)? else {
        return Ok(OpOutcome::Overtaken(
            "the entry is no longer tracked".into(),
        ));
    };
    if entry.remote != to {
        return Ok(OpOutcome::Overtaken(
            "the server has moved it since this was planned".into(),
        ));
    }
    entry.synced_placement = Some(to);
    env.store.put_entry(&entry)?;
    Ok(OpOutcome::Done)
}

// ---------------------------------------------------------------------------
// Recovery
// ---------------------------------------------------------------------------

/// What the crash window left behind, put back on the queue.
///
/// Every `InFlight` op died at an unknowable instruction, so nothing here knows
/// whether the server acted on it. It does not need to: every op is written to
/// survive being run a second time, which is what its idempotency key, the
/// server's replay cache and its own check of where the server has the thing
/// now are all for. Re-running one is how it finds out.
///
/// This used to ask the server instead -- one call per op, and if the answer
/// was yes, the op was marked done. That is where it went wrong. Done is not
/// the same as finished: the op's own success path is what writes down what
/// happened, so an op retired on the strength of the answer left the record
/// naming the place the server had already moved the thing out of. Both sides
/// then believed they agreed, nothing was queued and nothing was planned, and
/// the device stayed quiet forever with a folder under a name the rest of the
/// fleet had stopped using.
///
/// Asking also made recovery need the network, at the one moment it is least
/// likely to be there -- a machine coming back up. An op nobody could ask about
/// stayed in flight, and an op in flight is not run and its entity is not
/// re-planned, so a single unreachable server froze a set of files with no
/// error and no symptom.
pub fn recover(env: &ExecEnv) -> Result<ExecReport, ExecError> {
    let mut report = ExecReport::default();
    for op in env.store.interrupted_ops()? {
        // Back in the queue under its original key, which is what makes the
        // retry recognizable rather than repeated -- and counted as the attempt
        // it was, so that everything downstream asking whether this is a retry
        // gets the true answer.
        env.store.requeue_interrupted_op(op.op_id)?;
        report.retrying += 1;
    }
    Ok(report)
}

// ---------------------------------------------------------------------------
// Bookkeeping
// ---------------------------------------------------------------------------

/// Could a record this device already has for this server file NOT take an
/// uploaded copy of its bytes (`takes_the_uploaded_file` says no)? Yes when its
/// own file stands where it lives here -- the bytes going up are then a second
/// copy -- and yes for a HELD record (`pass::may_take_a_merged_file`), whose own
/// file stands elsewhere on purpose: folded into it, the uploaded file could
/// not be handed over either, and would be left with no record the same way.
/// An adoption that cannot hand the file over is not one; the upload lands
/// beside. No record here answers no: the server's file is a lost record and
/// is adopted. A store or disk that cannot be read is no answer, and is
/// returned as the error it is. `uploaded_from` is where the bytes going up
/// were read (`takes_the_uploaded_file`).
fn holds_its_own_copy_here(env: &ExecEnv, server_id: i64, uploaded_from: &std::path::Path) -> Result<bool, ExecError> {
    let Some(real) = env.store.get_entry(EntityId { entity_type: EntityType::File, server_id })? else {
        return Ok(false);
    };
    Ok(!takes_the_uploaded_file(env, &real, uploaded_from)?)
}

/// Does the real entry an upload turned out to be take the uploaded file as
/// its own? The server has said the bytes are that entry's, so yes -- unless
/// it is held (`pass::may_take_a_merged_file`), or its own file still stands
/// where it lives here, which makes the uploaded one a second copy.
///
/// "Its own file stands here" is read as the scan reads it. Where the volume's
/// ids are identity, by the record's own file. Where they are not -- FAT and
/// exFAT, whose ids are 0 or a position -- by the bytes the record last saw at
/// its path (its agreed content where it saw none): a record there has no own
/// file to ask, and asked by identity alone every such record read as having
/// nothing here, so a second copy of its file was folded into it and left with
/// no record.
///
/// The question is whether the bytes going up are a SECOND file, so it is
/// asked of the file they were read from (`uploaded_from`). A record whose path
/// is that path holds that one file -- the file standing there IS the upload --
/// and takes it, on any volume: read by its bytes on a volume without identity,
/// the upload's own file matched them and one file went up as two (a parked
/// holder does not veto the upload, so the adoption meets it at the upload's
/// own path). A held record is asked first: its own file stands elsewhere on
/// purpose, so even a file at its path is another file.
fn takes_the_uploaded_file(env: &ExecEnv, real: &Entry, uploaded_from: &std::path::Path) -> Result<bool, ExecError> {
    if !crate::pass::may_take_a_merged_file(env, real)? {
        return Ok(false);
    }
    let Placed::At(path) = local_path(env, real)? else {
        return Ok(true);
    };
    if path == uploaded_from {
        return Ok(true);
    }
    let Some(fp) = env.vfs.fingerprint(&path)? else {
        return Ok(true);
    };
    if env.vfs.personality().stable_file_identity {
        return Ok(!real.own_file.is_some_and(|_| real.owns(fp.identity())));
    }
    let seen = real
        .last_seen_sha
        .as_deref()
        .or(real.synced_content.as_ref().map(|c| c.sha256.as_str()));
    let Some(seen) = seen else {
        return Ok(true);
    };
    Ok(env.vfs.hash(&path)? != seen)
}

/// Record that the two sides now agree.
///
/// The one write that everything else depends on. Every delta the engine will
/// ever compute is measured from here, so it is written **after** the bytes
/// have landed and never before — an agreement recorded ahead of the work it
/// describes is a change the engine will never look for again.
fn agree(entry: &mut Entry, content: Option<ContentId>, fingerprint: Option<jd_vfs::Fingerprint>) {
    entry.synced_placement = Some(entry.remote.clone());
    // Agreed where it is: a note of standing elsewhere is over, and is not
    // left to come back should the agreement return to the one it was
    // measured against before the next scan notes again.
    entry.stands_at = None;
    let bytes_given = content.is_some();
    if content.is_some() {
        entry.synced_content = content;
    }
    if fingerprint.is_some() {
        entry.synced_fingerprint = fingerprint;
    }
    // The file both sides now agree on is this record's own: the one an
    // upload sent, or the one a download placed (read at the committed
    // target, never from the spool, which is somewhere else).
    if let Some(fp) = fingerprint.filter(|_| entry.id.entity_type == EntityType::File) {
        // An id of 0 is no identity (a volume with none): nothing to own by.
        entry.own_file = Some(fp.identity()).filter(|i| i.file_id != 0);
        // And its bytes are the agreed ones, standing here now: what the
        // record has last seen of its file. Left as they were, a download's
        // record still named the bytes it had before, and the scan could
        // follow an old copy of them elsewhere (layer 1).
        if let Some(c) = entry.synced_content.as_ref().filter(|_| bytes_given) {
            entry.last_seen_sha = Some(c.sha256.clone());
        }
    }
    entry.status = LocalStatus::Synced;
}

/// Fold a server file export into the entry.
fn apply_export(entry: &mut Entry, file: &Value) {
    if let Some(name) = file.get("name").and_then(Value::as_str) {
        entry.remote.name = name.to_string();
    }
    entry.remote.parent = file.get("folder_id").and_then(Value::as_i64);
    if let Some(sha) = file.get("content_sha256").and_then(Value::as_str) {
        entry.remote_content = Some(ContentId {
            sha256: sha.to_string(),
            size: file.get("size").and_then(Value::as_u64).unwrap_or(0),
        });
    }
    // A plaintext file's date is the server's to state, and a null states that
    // none is known for this content. An encrypted file's is never exported
    // (it lives in the metadata), so its null says nothing.
    if file.get("encrypted").and_then(Value::as_bool) != Some(true) {
        entry.remote_modified_time = file
            .get("modified_time")
            .and_then(Value::as_str)
            .map(str::to_string);
    }
    if let Some(c) = file.get("head_change_id").and_then(Value::as_i64) {
        entry.head_change_id = c;
    }
    // Whether the server holds this file in its trash is the server's to
    // state too. An upload rescues an edit as a new file when the server
    // deleted the old one (an edit beats a delete), and the record then
    // names the new file, which is live. Had the record kept the old file's
    // deletion, it would read the new file as gone on the server from the
    // moment it was made.
    if let Some(deleted) = file.get("deleted").and_then(Value::as_bool) {
        entry.remote_deleted = deleted;
    }
}

/// The SHA-256 of what a handle reads, from its start, in the form
/// `Vfs::hash` gives for a path. Left at the end; every reader after it seeks.
/// Are these bytes one other live file record's own -- the bytes it last saw
/// or last agreed, held by that record alone? Not `me`'s, and never empty.
fn bytes_of_another_record(env: &ExecEnv, me: EntityId, sha: &str) -> Result<bool, ExecError> {
    const EMPTY_SHA256: &str = "e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855";
    if sha == EMPTY_SHA256 {
        return Ok(false);
    }
    let mut owners = Vec::new();
    for e in env.store.every_entry()? {
        if e.id.entity_type != EntityType::File || e.remote_deleted {
            continue;
        }
        let seen = e.last_seen_sha.as_deref() == Some(sha);
        let agreed = e.synced_content.as_ref().is_some_and(|c| c.sha256 == sha);
        if seen || agreed {
            owners.push(e.id);
        }
    }
    Ok(owners.len() == 1 && owners[0] != me)
}

/// The SHA-256 of what an open file reads, from its start to its end.
pub(crate) fn hash_of(reader: &mut dyn jd_vfs::ReadSeek) -> Result<String, ExecError> {
    reader.seek(std::io::SeekFrom::Start(0))?;
    let mut hasher = Sha256::new();
    let mut buf = vec![0u8; 256 * 1024];
    loop {
        let n = reader.read(&mut buf)?;
        if n == 0 {
            break;
        }
        hasher.update(&buf[..n]);
    }
    Ok(hex(&hasher.finalize()))
}

/// This record's own file, where the volume can say which file that is: a
/// strong identity on a volume whose ids can be trusted
/// (`specs/drive_file_identity.md`, T1-D). An op that reads, moves or trashes
/// a local file acts only on this one. `None` elsewhere, and there the op acts
/// on its path, as it always has: on a weak volume nothing rebinds the own
/// file, so an id kept from before a save with the same bytes would refuse
/// that file for ever.
/// A file this download found at a slot it has never held, that no record
/// owns: recorded here, the moment the engine meets it, as the scan would
/// record it (`specs/drive_file_ownership.md`, design 1b) -- placed where the
/// download is due, so it waits for that download the same way. Left for the
/// scan, it
/// had no record for as long as passes failed before their scan, and a swap
/// in that window carried it onto a synced file's path, where it read as that
/// file's edit (plain2 75236, 75281).
fn record_a_file_found_landing(
    env: &ExecEnv,
    download: &Entry,
    path: &std::path::Path,
    fp: jd_vfs::Fingerprint,
) -> Result<(), ExecError> {
    // Only at a slot this download has never held: where it has, a file at
    // its path is its own record's edit, which the scan reads as one. With
    // no id the file is known by its bytes, on a volume that has none.
    let positional = env.vfs.personality().positional_file_ids;
    if download.synced_placement.is_some()
        || (fp.file_id == 0 && !positional)
        || !owners_here(env, path, fp, false)?.is_empty()
    {
        return Ok(());
    }
    let placement = download.local_placement().clone();
    let mut found = crate::pass::blank(EntityId::file(env.store.next_provisional_id()?), &placement);
    found.local_name = download.local_name.clone();
    found.own_file = Some(fp.identity()).filter(|_| fp.file_id != 0);
    found.last_seen_sha = Some(env.vfs.hash(path)?);
    found.is_encrypted = crate::pass::parent_is_encrypted(env, placement.parent)?;
    if found.is_encrypted && env.vault.is_none() {
        found.status = LocalStatus::PendingKey;
    }
    env.store.put_entry(&found)?;
    Ok(())
}

/// What the park did about a record's own file standing away from its agreed
/// path.
enum MovedFile {
    /// Its own file is not elsewhere (or cannot be told): park as before.
    NotMoved,
    /// The park stands down with the record untouched.
    StandDown(OpOutcome),
    /// Its own file, where it stands, went to the OS trash: park it. The
    /// name it stood under, for what the user is told.
    Trashed(String),
}

/// The park's row 4 for a file, as the folder arm above asks it of a
/// directory: nothing of this record's stands at the agreed path, but does
/// its own file stand somewhere else on this disk? Then the user moved it.
/// What follows turns on WHY the park was judged.
///
/// A clash may be judged against an agreement the disk has left behind, and
/// the move the next scan finds is what ends it: the park stands down and
/// changes nothing. Disowned instead, the file stood on with no record, the
/// user's next rename carried it onto another record's path, and the scan
/// read it there as that record's edit: one file's bytes went up as a
/// version of another (rig run 1873).
///
/// A name this disk cannot hold at all -- too long, a path too long, refused
/// by the disk -- is about the server's name itself, and no local move makes
/// it holdable: standing down re-parked it every pass for ever while the
/// race gave the name to the server (B3b). So the park acts on the record's
/// own file where it stands: holding the agreed bytes, it goes to the OS
/// trash and the record is parked, as a copy at the agreed path would be;
/// holding work the server does not have, the park stands down for that
/// upload and comes again.
///
/// Where ids are not identity the file is known by its bytes, and the scan of
/// this same pass has already said where it went: a move it found is queued
/// for this record, and the file at that move's destination holds the bytes
/// the record agreed. Asked by identity alone, a stick never had an answer:
/// the record was disowned beside its own move, its file stood on with no
/// record and went up again as new, and the original went to the server's
/// trash with no delete behind it (P2).
///
/// `NotMoved` when the question cannot be asked (a folder) or the answer is
/// no.
fn keep_a_moved_file(
    env: &ExecEnv,
    entry: &Entry,
    agreed: &std::path::Path,
    reason: &jd_vfs::UnsyncableReason,
) -> Result<MovedFile, ExecError> {
    use jd_vfs::UnsyncableReason as R;
    let found = match trusted_own_file(env, entry) {
        Some(own) => where_file_stands(env, own)?,
        None => where_its_move_found_it(env, entry)?,
    };
    let stands = match found {
        Some(stands) if stands != agreed => stands,
        _ => return Ok(MovedFile::NotMoved),
    };
    let unholdable = matches!(reason, R::NameTooLong { .. } | R::PathTooLong { .. } | R::Empty);
    // Taken at the server's placement by something that is staying, where the
    // server has moved the file too: a move race goes to the server, so the
    // file is due there whatever the user's move here says, and no move made
    // here ends the clash. Standing down, the park was judged again every pass
    // for ever (hostile2 84411: the server's move onto the name a file held
    // outside its vault stands at here). A holder on its way out leaves the
    // name to the move a pass later, and a clash anywhere else -- the agreed
    // name, with the server's placement free -- the move ends, as before.
    let taken_where_the_server_sends_it = entry.remote != *entry.agreed_placement()
        && match path_for(env, &entry.remote)? {
            Placed::At(dest) if dest != stands => held_by_something_staying(env, &dest)?,
            _ => false,
        };
    if !unholdable && !taken_where_the_server_sends_it {
        return Ok(MovedFile::StandDown(OpOutcome::Overtaken(format!(
            "its own file stands at {}; deciding again from what is there now",
            stands.display(),
        ))));
    }
    if !its_agreed_file_is_here(env, entry, &stands)? || entry.synced_content.is_none() {
        return Ok(MovedFile::StandDown(OpOutcome::Overtaken(format!(
            "its own file at {} has work the server does not have yet",
            stands.display(),
        ))));
    }
    let name = stands.file_name().map(|n| n.to_string_lossy().to_string()).unwrap_or_default();
    match env.vfs.trash(&stands) {
        Ok(()) => Ok(MovedFile::Trashed(name)),
        Err(jd_vfs::VfsError::NotFound(_)) => Ok(MovedFile::NotMoved),
        Err(e) => Err(e.into()),
    }
}

/// Where a move the scan found for this file, queued and not yet sent, says
/// it stands -- when the file there holds the bytes the record agreed. How a
/// file is followed where ids are not identity: by its bytes.
fn where_its_move_found_it(env: &ExecEnv, entry: &Entry) -> Result<Option<std::path::PathBuf>, ExecError> {
    if entry.id.entity_type != EntityType::File {
        return Ok(None);
    }
    let Some(agreed) = entry.synced_content.as_ref() else {
        return Ok(None);
    };
    for raw in env.store.queued_params_of("move_remote", entry.id, i64::MIN)? {
        let Ok(params) = serde_json::from_str::<Value>(&raw) else { continue };
        let Ok(to) = read_place(&params) else { continue };
        let Placed::At(dest) = path_for(env, &to)? else { continue };
        if env.vfs.fingerprint(&dest)?.is_some() && env.vfs.hash(&dest)? == agreed.sha256 {
            return Ok(Some(dest));
        }
    }
    Ok(None)
}

/// Does something stand at `path` that is staying there? A record held where
/// it stands (outside its vault, or never sent from a vault), or one the
/// server keeps at this very placement. Anything else gives the name up by
/// itself: a record the server has moved elsewhere moves out, and a file
/// never sent -- or not yet read -- goes up under a name of its own when the
/// server's name is taken.
fn held_by_something_staying(env: &ExecEnv, path: &std::path::Path) -> Result<bool, ExecError> {
    let holders: Vec<Entry> = if let Some(fp) = env.vfs.fingerprint(path)? {
        let mut owners = owners_here(env, path, fp, true)?;
        if owners.is_empty() {
            for e in env.store.every_entry()? {
                if e.id.entity_type == EntityType::File && !e.remote_deleted && matches!(local_path(env, &e)?, Placed::At(p) if p == path) {
                    owners.push(e);
                }
            }
        }
        owners
    } else if env.vfs.read_dir(path).is_ok() {
        let mut folders = Vec::new();
        for e in env.store.every_entry()? {
            if e.id.entity_type == EntityType::Folder && !e.remote_deleted && matches!(local_path(env, &e)?, Placed::At(p) if p == path) {
                folders.push(e);
            }
        }
        folders
    } else {
        return Ok(false);
    };
    for h in &holders {
        if crate::pass::held_outside_its_vault(env, h)? || crate::pass::held_and_never_sent(env, h)? {
            return Ok(true);
        }
        if !h.id.is_provisional() && matches!(path_for(env, &h.remote)?, Placed::At(p) if p == path) {
            return Ok(true);
        }
    }
    Ok(false)
}

/// Where on this disk the file with this identity stands, if anywhere. The
/// engine's scratch names count -- a file standing under one stands -- but
/// a scratch directory is not walked into, as `observed_dirs` does not.
pub(crate) fn where_file_stands(
    env: &ExecEnv,
    own: jd_vfs::FileIdentity,
) -> Result<Option<std::path::PathBuf>, ExecError> {
    let Some(root) = env.vfs.root() else {
        return Ok(None);
    };
    let mut queue = vec![root];
    let mut guard = 0;
    while let Some(dir) = queue.pop() {
        guard += 1;
        if guard > 100_000 {
            return Err(ExecError::Contract("the local walk does not end".into()));
        }
        // A folder that will not list holds nothing this can see, and is no
        // reason to fail: called from naming, a failure here ended the pass.
        let Ok(children) = env.vfs.read_dir_all(&dir) else {
            continue;
        };
        for child in children {
            match child.kind {
                jd_vfs::EntryKind::File => {
                    if child.fingerprint.is_some_and(|fp| fp.identity() == own) {
                        return Ok(Some(dir.join(&child.name)));
                    }
                }
                jd_vfs::EntryKind::Directory if !jd_vfs::is_internal(&child.name) => {
                    queue.push(dir.join(&child.name));
                }
                _ => {}
            }
        }
    }
    Ok(None)
}

/// A file standing anywhere under `dir` whose own file is a live record's,
/// where that record is neither the folder nor one of `inside`.
fn a_strangers_file_inside(
    env: &ExecEnv,
    dir: &std::path::Path,
    inside: &[Entry],
    folder: EntityId,
) -> Result<Option<EntityId>, ExecError> {
    let mut queue = vec![dir.to_path_buf()];
    let mut guard = 0;
    while let Some(d) = queue.pop() {
        guard += 1;
        if guard > 100_000 {
            return Err(ExecError::Contract("the local walk does not end".into()));
        }
        let listing = match env.vfs.read_dir_all(&d) {
            Ok(l) => l,
            Err(jd_vfs::VfsError::NotFound(_)) => continue,
            Err(e) => return Err(e.into()),
        };
        for child in listing {
            match child.kind {
                jd_vfs::EntryKind::Directory if !jd_vfs::is_internal(&child.name) => queue.push(d.join(&child.name)),
                jd_vfs::EntryKind::File => {
                    let Some(fp) = child.fingerprint.filter(|fp| fp.identity().is_strong()) else { continue };
                    for owner in env.store.owners_of_file(fp.identity(), true)? {
                        if owner.id != folder && !inside.iter().any(|e| e.id == owner.id) {
                            // A sealed file saved in a vault and carried in
                            // here before it was sent is held, never uploaded
                            // (D1): a wait for its upload never ends. The
                            // rescue carries it out beside the folder, its
                            // record following, still held where it lands.
                            // Waited for, the park was retried every pass,
                            // for ever (plat3 95595).
                            if crate::pass::held_and_never_sent(env, &owner)? {
                                continue;
                            }
                            return Ok(Some(owner.id));
                        }
                    }
                }
                _ => {}
            }
        }
    }
    Ok(None)
}

/// The record already agrees with the server's head and its file stands here:
/// by its own identity where ids are identity, by its path and bytes
/// elsewhere. The cheap half first: no hashing unless the agreement matches.
fn already_holds_the_head(env: &ExecEnv, entry: &Entry) -> Result<bool, ExecError> {
    if entry.id.entity_type != EntityType::File {
        return Ok(false);
    }
    let (Some(agreed), Some(head)) = (entry.synced_content.as_ref(), entry.remote_content.as_ref()) else {
        return Ok(false);
    };
    if agreed.sha256 != head.sha256 {
        return Ok(false);
    }
    if let Some(own) = trusted_own_file(env, entry) {
        return Ok(where_file_stands(env, own)?.is_some());
    }
    let Placed::At(path) = local_path(env, entry)? else {
        return Ok(false);
    };
    if env.vfs.fingerprint(&path)?.is_none() {
        return Ok(false);
    }
    Ok(env.vfs.hash(&path)? == head.sha256)
}

/// Is the file at this path the one both sides agreed on: unchanged since, or
/// holding exactly the agreed bytes? Nothing there is an answer too: there is
/// nothing to act on.
fn its_agreed_file_is_here(env: &ExecEnv, entry: &Entry, path: &std::path::Path) -> Result<bool, ExecError> {
    let Some(here) = env.vfs.fingerprint(path)? else {
        return Ok(true);
    };
    if entry.synced_fingerprint.is_some_and(|agreed| here.unchanged_from(&agreed, &env.vfs.personality())) {
        return Ok(true);
    }
    let Some(agreed) = entry.synced_content.as_ref() else {
        return Ok(false);
    };
    Ok(env.vfs.hash(path)? == agreed.sha256)
}

/// The file id a record never sent was minted for, which is all it knows its
/// file by where births are not shown. `None` for a record ever sent, and for
/// a zero id.
pub(crate) fn never_sent_own_id(entry: &Entry) -> Option<u64> {
    if entry.id.entity_type != EntityType::File || !entry.id.is_provisional() || entry.synced_fingerprint.is_some() {
        return None;
    }
    entry.own_file.map(|o| o.file_id).filter(|id| *id != 0)
}

fn trusted_own_file(env: &ExecEnv, entry: &Entry) -> Option<jd_vfs::FileIdentity> {
    if entry.id.entity_type != EntityType::File {
        return None;
    }
    entry.own_file.filter(|o| o.is_strong() && env.vfs.personality().stable_file_identity)
}

fn hex(bytes: &[u8]) -> String {
    let mut s = String::with_capacity(bytes.len() * 2);
    for b in bytes {
        s.push_str(&format!("{b:02x}"));
    }
    s
}

#[cfg(test)]
mod tests {

    /// What a walk joins onto the sync folder is one name or nothing: `..`
    /// would leave the folder, `.` and a separator would land elsewhere in it.
    #[test]
    fn only_one_name_is_joined_onto_a_path() {
        for name in [
            "report.txt",
            "...",
            ".hidden",
            "%2E%2E",
            "a b",
            ".jd-swap-local-1",
        ] {
            assert!(super::one_name(name), "{name:?} is one name");
        }
        for name in ["", ".", "..", "a/b", "a/", "/etc", "./a", "../a"] {
            assert!(!super::one_name(name), "{name:?} is not one name");
        }
        #[cfg(windows)]
        for name in ["a\\b", "C:x", "C:\\"] {
            assert!(
                !super::one_name(name),
                "{name:?} is not one name on Windows"
            );
        }
    }

    /// Each reader with an X-Wing key is sealed to and a reader with no vault
    /// is counted. A 32-byte key is a broken answer (Contract), never a Retry
    /// that waits forever for a rotation.
    #[test]
    fn a_reader_key_that_is_not_x_wing_is_a_contract_error_not_a_wait() {
        let fk = jd_crypto::drive::FileKey::generate();
        let current = jd_crypto::vault::generate_vault_keypair();
        let readers = vec![
            json!({ "user_id": 1, "public_key": current.public_key_b64 }),
            json!({ "user_id": 2, "public_key": "" }),
        ];
        let (sealed, without) = seal_to_readers(&fk, &readers).unwrap().unwrap();
        assert_eq!((sealed.len(), sealed[0].0, without), (1, 1, 1));

        let mut with_short = readers.clone();
        with_short.push(json!({ "user_id": 3, "public_key": jd_crypto::b64::encode(&[4u8; 32]) }));
        assert!(matches!(seal_to_readers(&fk, &with_short), Err(ExecError::Contract(_))));

        let broken = vec![json!({ "user_id": 4, "public_key": "AAAA" })];
        assert!(matches!(seal_to_readers(&fk, &broken), Err(ExecError::Contract(_))));
    }
    use super::*;
    use crate::order::{PlannedOp, Stage};

    fn keys() -> impl FnMut() -> String {
        let mut n = 0;
        move || {
            n += 1;
            format!("k{n}")
        }
    }

    /// Each reason a reasoned server gives reads as its outcome
    /// (`docs/drive.md`, Refusal reasons): gone or unplannable as it stands is
    /// planned again, the server's own state is tried again, the rest keep
    /// their status's reading.
    #[test]
    fn refusal_reasons_read_as_their_outcomes() {
        let refusal = |reason: &str| {
            ExecError::Proto(ProtoError::Api {
                status: 422,
                errortype: "ActionError".into(),
                message: reason.into(),
                data: serde_json::json!({ "reason": reason }),
            })
        };
        for r in ["not_found", "parent_not_found", "move_into_self", "parent_trashed", "name_taken"] {
            assert!(matches!(classify(&refusal(r)), OpOutcome::Overtaken(_)), "{r}");
        }
        for r in ["no_room", "storage_failed", "drive_disabled", "signed_out", "action_failed", "upload_incomplete"] {
            assert!(matches!(classify(&refusal(r)), OpOutcome::Retry(_)), "{r}");
        }
        for r in ["invalid_request", "forbidden", "key_unavailable", "level_change_refused", "too_deep", "name_too_long", "vault_needed"] {
            assert!(matches!(classify(&refusal(r)), OpOutcome::Withdrawn(_)), "{r}");
        }
    }

    /// A cycle's park is written beside the move that finishes it, and
    /// named after that move's key.
    #[test]
    fn a_park_is_written_beside_its_finisher() {
        let store = Store::open_in_memory().unwrap();
        let victim = EntityId::file(901);
        let plan = Plan {
            ops: vec![PlannedOp {
                entity: victim,
                action: Action::ApplyRemoteMove {
                    to: Placement { parent: None, name: "b.txt".into() },
                    agree_at: None,
                },
                stage: Stage::Move,
                rank: 0,
                from: None,
            }],
            broken_cycles: vec![victim],
        };
        journal(&store, &plan, &mut keys()).unwrap();
        let kinds: Vec<String> = store.queued_ops().unwrap().into_iter().map(|o| o.kind).collect();
        assert_eq!(kinds, vec!["park_local".to_string(), "move_local".to_string()]);
    }

    /// No finisher in the plan, no park: the pass dropped the victim's move
    /// for a name naming refused, and a park written anyway is a server
    /// rename to a scratch name that nothing ever finishes (P1).
    #[test]
    fn a_park_whose_finisher_is_not_planned_is_not_written() {
        let store = Store::open_in_memory().unwrap();
        let plan = Plan { ops: Vec::new(), broken_cycles: vec![EntityId::file(901)] };
        journal(&store, &plan, &mut keys()).unwrap();
        let kinds: Vec<String> = store.queued_ops().unwrap().into_iter().map(|o| o.kind).collect();
        assert!(kinds.is_empty(), "a park with nothing to finish it: {kinds:?}");
    }
}
