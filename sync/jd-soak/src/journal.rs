//! The record of what actually happened, which is the only thing in this rig
//! that is allowed to be believed.
//!
//! The daemon has its own logs and its own opinion of its health. Neither is
//! evidence: the bug class this rig exists to catch is a daemon that reports
//! green while a file is gone, and a verifier that consulted the daemon to find
//! out whether the daemon was right would agree with it every time.
//!
//! So there are three independent records, written by three parties that do not
//! read each other:
//!
//! - the **actors** write what they committed to disk (and to the server),
//! - the **chaos agent** writes every fault it injected, with timestamps,
//! - the **verifier** writes its verdicts.
//!
//! Between them, any anomaly arrives with a timeline: which fault was in flight
//! when the last good copy of a file was last seen. That timeline is the
//! substitute for seed replay, and it is what turns a soak finding into a frozen
//! `jd-sim` scenario.
//!
//! **What "committed" means.** An intent is written before the filesystem
//! operation and a commit only after it returned success. The oracle trusts
//! commits and nothing else. An intent with no commit is not loss — it is an
//! operation that may or may not have happened, which is exactly the state a
//! process killed mid-write leaves behind, and recording it is what lets a
//! violation be told apart from a torn actor.
//!
//! Commits are fsync'd; intents are not. The fault model here is process death,
//! not power loss, and a `write()` that has reached the kernel survives a
//! `kill -9` perfectly well. Paying a disk flush per intent on a one-CPU box
//! would slow the actors to the point where the storms stop being storms.

use std::fs::{File, OpenOptions};
use std::io::{BufRead, BufReader, Write};
use std::path::{Path, PathBuf};

use serde::{Deserialize, Serialize};

/// One line of a journal.
///
/// Tagged rather than positional so a record written by an older build still
/// parses: a forensics bundle is read months after the run that produced it, and
/// a field added in between must not turn the whole timeline into a parse error.
#[derive(Debug, Clone, Serialize, Deserialize, PartialEq)]
#[serde(tag = "type", rename_all = "snake_case")]
pub enum Record {
    /// About to do something. May or may not have happened.
    ActorIntent {
        seq: u64,
        actor: String,
        persona: String,
        op: String,
        path: String,
        ts_ms: u64,
    },
    /// Did it, and the filesystem said so.
    ActorCommit {
        seq: u64,
        actor: String,
        persona: String,
        op: String,
        path: String,
        /// Absent for a delete or a directory — there is no content to find later.
        #[serde(default, skip_serializing_if = "Option::is_none")]
        sha256: Option<String>,
        size: u64,
        #[serde(default, skip_serializing_if = "Option::is_none")]
        mtime_ms: Option<u64>,
        /// The inode of the directory the commit happened in, read on the
        /// actor's device as it happened: the folder the user put a content
        /// in, or took it from, whatever that folder is called later. Absent
        /// for the remote actor and in journals older than the custody check;
        /// before 2026-10-03, absent too for a delete, a mkdir and a
        /// directory's rename.
        #[serde(default, skip_serializing_if = "Option::is_none")]
        parent_inode: Option<u64>,
        /// That directory's birth time, in nanoseconds since the epoch, where
        /// the filesystem keeps one: what tells the folder the user chose from
        /// a later one that took over its freed inode.
        #[serde(default, skip_serializing_if = "Option::is_none")]
        parent_birth_ns: Option<u64>,
        /// For a write, a save, an append or a touch, the content of the file
        /// it wrote over, where one stood: the content it is the next version
        /// of. A peer's user who moves that file moves this version with it.
        #[serde(default, skip_serializing_if = "Option::is_none")]
        replaces_sha256: Option<String>,
        ts_ms: u64,
    },
    /// Tried and the filesystem refused. Not a violation on its own — a persona
    /// racing another device legitimately loses — but it explains gaps.
    ActorFailed {
        seq: u64,
        actor: String,
        persona: String,
        op: String,
        path: String,
        error: String,
        ts_ms: u64,
    },
    /// A fault, as injected.
    Fault {
        seq: u64,
        kind: String,
        target: String,
        detail: String,
        ts_ms: u64,
    },
    /// One settle assertion's verdict.
    Verdict {
        seq: u64,
        segment: u64,
        assertion: String,
        ok: bool,
        detail: String,
        ts_ms: u64,
    },
    /// A segment boundary, so the report can bucket everything between two of
    /// them.
    Segment {
        seq: u64,
        index: u64,
        kind: String,
        detail: String,
        ts_ms: u64,
    },
    /// The per-settle leak-watch sample, plus how long this device took to go
    /// quiet — the two things whose *trend* across a campaign says whether the
    /// client is degrading, which no single settle can.
    Sample {
        seq: u64,
        segment: u64,
        device: String,
        rss_kb: u64,
        fd_count: u64,
        spool_files: u64,
        spool_bytes: u64,
        store_bytes: u64,
        pending_ops: u64,
        #[serde(default)]
        tracked: u64,
        /// Absent when the device never settled at all.
        #[serde(default, skip_serializing_if = "Option::is_none")]
        convergence_ms: Option<u64>,
        ts_ms: u64,
    },
}

impl Record {
    pub fn ts_ms(&self) -> u64 {
        match self {
            Record::ActorIntent { ts_ms, .. }
            | Record::ActorCommit { ts_ms, .. }
            | Record::ActorFailed { ts_ms, .. }
            | Record::Fault { ts_ms, .. }
            | Record::Verdict { ts_ms, .. }
            | Record::Segment { ts_ms, .. }
            | Record::Sample { ts_ms, .. } => *ts_ms,
        }
    }

    fn needs_durability(&self) -> bool {
        matches!(
            self,
            Record::ActorCommit { .. } | Record::Fault { .. } | Record::Verdict { .. }
        )
    }
}

#[derive(Debug, thiserror::Error)]
pub enum JournalError {
    #[error("journal io on {path}: {source}")]
    Io {
        path: PathBuf,
        #[source]
        source: std::io::Error,
    },
    #[error("journal line {line} of {path} is not a record: {detail}")]
    Corrupt {
        path: PathBuf,
        line: usize,
        detail: String,
    },
}

type Result<T> = std::result::Result<T, JournalError>;

/// An append-only JSONL file, one per writer.
///
/// One file per writer rather than one shared file: several actors and a chaos
/// agent appending to the same fd interleave at page boundaries under load, and
/// a torn line in the middle of a forensics bundle is a line nobody can read at
/// the exact moment it matters most. The reader merges them by timestamp.
pub struct Journal {
    file: File,
    path: PathBuf,
    seq: u64,
}

impl Journal {
    /// Open (creating) `dir/{name}.jsonl` for appending.
    ///
    /// The directory must be **outside every sync root**. Journaling into the
    /// tree under test would have the actors' own record show up as files to
    /// sync, and the verifier would then be diffing its own evidence.
    pub fn open(dir: &Path, name: &str) -> Result<Journal> {
        std::fs::create_dir_all(dir).map_err(|e| JournalError::Io {
            path: dir.to_path_buf(),
            source: e,
        })?;
        let path = dir.join(format!("{name}.jsonl"));
        let file = OpenOptions::new()
            .create(true)
            .append(true)
            .open(&path)
            .map_err(|e| JournalError::Io {
                path: path.clone(),
                source: e,
            })?;
        Ok(Journal { file, path, seq: 0 })
    }

    pub fn path(&self) -> &Path {
        &self.path
    }

    /// The next sequence number this journal will use.
    pub fn next_seq(&mut self) -> u64 {
        self.seq += 1;
        self.seq
    }

    pub fn write(&mut self, record: &Record) -> Result<()> {
        let mut line = serde_json::to_string(record).expect("a record serializes");
        line.push('\n');
        self.file
            .write_all(line.as_bytes())
            .map_err(|e| JournalError::Io {
                path: self.path.clone(),
                source: e,
            })?;
        if record.needs_durability() {
            self.file.sync_data().map_err(|e| JournalError::Io {
                path: self.path.clone(),
                source: e,
            })?;
        }
        Ok(())
    }
}

/// Read every `*.jsonl` in a directory, merged into one timeline.
///
/// A line that will not parse is reported rather than skipped. A forensics
/// bundle with a hole in it that nobody was told about is how an investigation
/// concludes the wrong thing.
pub fn read_dir(dir: &Path) -> Result<Vec<Record>> {
    let mut out = Vec::new();
    let entries = std::fs::read_dir(dir).map_err(|e| JournalError::Io {
        path: dir.to_path_buf(),
        source: e,
    })?;
    let mut files: Vec<PathBuf> = entries
        .flatten()
        .map(|e| e.path())
        .filter(|p| p.extension().map(|x| x == "jsonl").unwrap_or(false))
        .collect();
    files.sort();
    for file in files {
        out.extend(read_file(&file)?);
    }
    out.sort_by_key(|r| r.ts_ms());
    Ok(out)
}

pub fn read_file(path: &Path) -> Result<Vec<Record>> {
    let file = File::open(path).map_err(|e| JournalError::Io {
        path: path.to_path_buf(),
        source: e,
    })?;
    let mut out = Vec::new();
    for (i, line) in BufReader::new(file).lines().enumerate() {
        let line = line.map_err(|e| JournalError::Io {
            path: path.to_path_buf(),
            source: e,
        })?;
        if line.trim().is_empty() {
            continue;
        }
        // The last line of a journal whose writer was killed mid-write is
        // genuinely half a line. That one is tolerable and is reported as a
        // truncation; a bad line anywhere else is corruption.
        match serde_json::from_str::<Record>(&line) {
            Ok(record) => out.push(record),
            Err(e) => {
                return Err(JournalError::Corrupt {
                    path: path.to_path_buf(),
                    line: i + 1,
                    detail: e.to_string(),
                })
            }
        }
    }
    Ok(out)
}

/// The last content each path was committed with, across every actor.
///
/// This is the no-loss oracle's left-hand side: for each path, the content that
/// the last completed write put there. Only commits count — an intent with no
/// commit is an operation nobody can say happened.
///
/// **A claim is keyed by where it stands under the sync root**
/// (`persona::standing_path`): the persona's workspace and the path in it.
/// Keyed by the path inside the workspace alone, `office` and its vault twin
/// both writing `Report 1.docx`, or the four sqlite workspaces' `app.db-wal`,
/// were one claim: each write took the other workspace's, and on soak run
/// 6646 42 of 516 last-written contents were held to by no claim. A folder
/// rename moves only its own workspace's claims, for the same reason.
///
/// **A claim follows its directory.** Renaming or deleting a directory moves or
/// destroys everything under it, and claims keyed by full path have to move or
/// go with it. Without that, a file written inside a folder that is later
/// renamed keeps a claim at a path nothing will ever be at again — and when the
/// user overwrites that same file at its new path, the stale claim demands
/// content the user themselves replaced. It reads as data loss and it is not:
/// runs 8 and 9 reported five files that way, and two of them were a file the
/// messy-human persona had overwritten after shuffling its folders.
///
/// **What this still cannot express.** Claims are keyed by path and nothing
/// else, but each device has its own tree and syncing is what eventually makes
/// them agree. Two devices renaming their own copy of a shared folder during a
/// storm both re-key every claim under it, including claims for files the other
/// device wrote — and a rename that arrives on the second device by sync is not
/// journaled by any actor at all, so a claim can be left behind by that too.
///
/// The consequence is bounded: it can only ever move a claim to a path nothing
/// is at, which shows up as a *reported* loss. It cannot hide a real one, since
/// a claim is validated by searching for its **content** across every disk,
/// every trash and the server — never by looking at its path. An oracle that
/// errs toward alarm is the right way round, but it is not free, and this one
/// cost a session. Keying claims by content lineage rather than path is the
/// real answer if this keeps costing.
pub fn last_committed(records: &[Record]) -> std::collections::BTreeMap<String, Committed> {
    last_committed_on(records, &jd_vfs::Personality::linux())
}

/// `last_committed`, with two spellings the volume holds as one name filed
/// as one claim: keyed by the comparison form (`tree::key_for`), each claim
/// keeping the spelling it was last written under.
///
/// On a case-insensitive volume `plans.txt` and `PLANS.TXT` are one file, so a
/// write under either is the next version of the file under both. Keyed by
/// the string, the first claim was left demanding the content its own author
/// had replaced -- reported as a loss although the file stood, with its new
/// content, on every disk and on the server (Mac soak run 38).
pub fn last_committed_on(
    records: &[Record],
    personality: &jd_vfs::Personality,
) -> std::collections::BTreeMap<String, Committed> {
    let key = |actor: &str, persona: &str, p: &str| {
        let device = actor.split('/').next().unwrap_or_default();
        crate::tree::key_for(&crate::persona::standing_path(device, persona, p), personality)
    };
    let mut out: std::collections::BTreeMap<String, Committed> = std::collections::BTreeMap::new();
    // A rename journals its source and then its destination, in that order —
    // but only within one actor's own stream. These records are every actor on
    // every device merged by timestamp, so another actor writing a file in the
    // same millisecond lands between the two halves, and a single pending slot
    // would be cleared before the destination arrived. The rename would then do
    // nothing, every claim under the old folder would keep its old key forever,
    // and each one becomes a path nothing is at — reported as a loss for the
    // rest of the campaign. One campaign spent four cycles reporting a file the
    // user had simply overwritten seven seconds after renaming its folder.
    // Actor -> the key of the folder or file it is renaming, and how many
    // names deep that is inside its workspace.
    let mut renamed_from: std::collections::HashMap<String, (String, usize)> =
        std::collections::HashMap::new();
    // The other names each folder is known by. Only ever added to: a name a
    // device used is a name a claim may have been filed under, and that stays
    // true for the rest of the campaign.
    let mut aliases = Aliases::default();
    for record in records {
        if let Record::ActorCommit {
            actor,
            persona,
            op,
            path,
            sha256,
            size,
            ts_ms,
            replaces_sha256,
            ..
        } = record
        {
            match op.as_str() {
                // A delete removes the claim: the user asked for it to be gone,
                // so its absence everywhere is correct rather than loss. For a
                // directory that means everything inside it, which went too.
                "remove" | "remove_dir" | "trash" => {
                    renamed_from.remove(actor);
                    let gone = key(actor, persona, path);
                    out.remove(&gone);
                    for inside in under(&out, &gone) {
                        out.remove(&inside);
                    }
                }
                // The source of a rename holds nothing any more. What was
                // inside it is not gone though — it is at the destination,
                // which arrives in this actor's next record, though not
                // necessarily in the next record overall.
                "rename" => {
                    let from = key(actor, persona, path);
                    out.remove(&from);
                    renamed_from.insert(actor.clone(), (from, path.split('/').count()));
                }
                "rename_into" => {
                    let to = key(actor, persona, path);
                    if let Some((from, depth)) = renamed_from.remove(actor) {
                        aliases.union(&from, &to);
                        for inside in under(&out, &from) {
                            let Some(mut claim) = out.remove(&inside) else {
                                continue;
                            };
                            // The same components below the folder, in the
                            // spelling the claim was written under.
                            let rest = claim.path.splitn(depth + 1, '/').nth(depth).unwrap_or_default().to_string();
                            claim.path = format!("{path}/{rest}");
                            out.insert(format!("{to}/{}", &inside[from.len() + 1..]), claim);
                        }
                    }
                    supersede_aliases(&mut out, &aliases, &to);
                    insert_claim(&mut out, &to, path, sha256, *size, actor, persona, *ts_ms);
                }
                _ => {
                    renamed_from.remove(actor);
                    let mut at = key(actor, persona, path);
                    let mut spelled = path.clone();
                    supersede_aliases(&mut out, &aliases, &at);
                    if let Some(earlier) = replaced_elsewhere(&out, &aliases, &at, replaces_sha256.as_deref()) {
                        if let Some(old) = out.remove(&earlier) {
                            let name = path.rsplit('/').next().unwrap_or(path);
                            spelled = match old.path.rfind('/') {
                                Some(cut) => format!("{}/{name}", &old.path[..cut]),
                                None => name.to_string(),
                            };
                        }
                        at = earlier;
                    }
                    insert_claim(&mut out, &at, &spelled, sha256, *size, actor, persona, *ts_ms);
                }
            }
        }
    }
    out
}

/// The names one folder is known by, because a folder can have more than one.
///
/// Each device renames its own copy, and during a storm neither rename has
/// reached the other yet, so one folder genuinely wears two names at once —
/// `Projects (4) (8)` on the device that renamed it first and
/// `Projects (4) (11)` on the device that renamed its own copy second. Sync
/// settles that later; the oracle sees it while it is still true.
///
/// A claim can only be filed under one name. Whichever it is, a later write by
/// the OTHER device's name for the same folder has to be recognised as landing
/// on the same file — otherwise it supersedes nothing, and the original claim
/// is left demanding content its own author replaced. That is run 177: reported
/// as a lost file, for the rest of the campaign.
#[derive(Default)]
struct Aliases {
    group_of: std::collections::HashMap<String, usize>,
    groups: Vec<Vec<String>>,
}

impl Aliases {
    /// Two names for one folder, from here on.
    fn union(&mut self, a: &str, b: &str) {
        let ga = self.group_of.get(a).copied();
        let gb = self.group_of.get(b).copied();
        match (ga, gb) {
            (Some(x), Some(y)) if x != y => {
                let moved = std::mem::take(&mut self.groups[y]);
                for name in &moved {
                    self.group_of.insert(name.clone(), x);
                }
                self.groups[x].extend(moved);
            }
            // Already the same group: nothing to join.
            (Some(_), Some(_)) => {}
            (Some(x), None) => {
                self.groups[x].push(b.to_string());
                self.group_of.insert(b.to_string(), x);
            }
            (None, Some(y)) => {
                self.groups[y].push(a.to_string());
                self.group_of.insert(a.to_string(), y);
            }
            (None, None) => {
                let id = self.groups.len();
                self.groups.push(vec![a.to_string(), b.to_string()]);
                self.group_of.insert(a.to_string(), id);
                self.group_of.insert(b.to_string(), id);
            }
        }
    }

    /// Every path that names the same place as `path`, itself excluded.
    ///
    /// An ancestor carries its whole subtree: renaming `Projects (4)` renames
    /// what is inside it too, so `Projects (4)/Sub 7` is the same folder as
    /// `Projects (4) (8)/Sub 7`. Each ancestor split is tried, longest first,
    /// because the nearest rename is the one most likely to be the answer.
    fn others(&self, path: &str) -> Vec<String> {
        let mut out = Vec::new();
        let mut cut = Some(path.len());
        while let Some(at) = cut {
            let (prefix, rest) = path.split_at(at);
            let rest = rest.strip_prefix('/').unwrap_or(rest);
            if let Some(id) = self.group_of.get(prefix) {
                for name in &self.groups[*id] {
                    if name == prefix {
                        continue;
                    }
                    out.push(if rest.is_empty() {
                        name.clone()
                    } else {
                        format!("{name}/{rest}")
                    });
                }
            }
            cut = prefix.rfind('/');
        }
        out
    }
}

/// Drop any claim on this same file filed under another of its folder's names.
fn supersede_aliases(
    out: &mut std::collections::BTreeMap<String, Committed>,
    aliases: &Aliases,
    path: &str,
) {
    let Some(cut) = path.rfind('/') else {
        return;
    };
    let (dir, name) = (&path[..cut], &path[cut + 1..]);
    for other in aliases.others(dir) {
        out.remove(&format!("{other}/{name}"));
    }
}

/// The claim an overwrite replaces, when it is filed under another path.
///
/// A write over a file names the content it replaced. Where the write's own
/// path holds no claim with that content, but exactly one claim elsewhere
/// does, under the same file name, that claim is the file
/// the user saved over: its folders were renamed on another device, and the
/// writer's device had not yet seen the renames, so the two name one folder
/// differently. `Aliases` joins one renamed folder level at a time, and two
/// levels renamed by the peer (`Projects` to `Projects (32)`, then `Sub 1` to
/// `Sub 1 (31)`) were past it: the old claim kept demanding the version its
/// own author replaced, reported as a loss while the new version stood at
/// that path on both disks (soak run 6646). The new version takes the old
/// claim's place, so it is judged where the file actually is.
///
/// Content and name must agree, the claim must stand in the write's own
/// folder under other names (`same_folder`: the folder renames the journal
/// holds, through any number of levels, which never cross from one workspace
/// to another, since claims are keyed with their workspace), and one claim
/// only. A
/// file with the same name and content in another folder is a different
/// file, never touched by this write, and taking its claim would stop the
/// checker holding the sync to it. Two candidates leave the claims as they
/// are, which errs toward a reported loss, never toward a hidden one.
fn replaced_elsewhere(
    out: &std::collections::BTreeMap<String, Committed>,
    aliases: &Aliases,
    at: &str,
    replaces: Option<&str>,
) -> Option<String> {
    let replaces = replaces?;
    if out.get(at).is_some_and(|c| c.sha256 == replaces) {
        return None;
    }
    let (dir, name) = split_dir(at);
    let mut found = out.iter().filter(|(k, c)| {
        c.sha256 == replaces && split_dir(k).1 == name && same_folder(aliases, dir, split_dir(k).0)
    });
    let (first, _) = found.next()?;
    if found.next().is_some() {
        return None;
    }
    Some(first.clone())
}

/// A path's folder and its last name; a top-level name has the folder "".
fn split_dir(path: &str) -> (&str, &str) {
    match path.rfind('/') {
        Some(cut) => (&path[..cut], &path[cut + 1..]),
        None => ("", path),
    }
}

/// How many names `same_folder` tries before it gives up and answers no.
const SAME_FOLDER_SEARCH_LIMIT: usize = 4096;

/// Is `to` the folder `from` under other names, by the renames the journal
/// holds? `Aliases::others` swaps one renamed level; this keeps swapping, so a
/// folder whose parent and grandparent were both renamed is still found. A
/// search past `SAME_FOLDER_SEARCH_LIMIT` names answers no: a claim not
/// followed is a reported loss, never a hidden one.
fn same_folder(aliases: &Aliases, from: &str, to: &str) -> bool {
    if from == to {
        return true;
    }
    let mut seen: std::collections::HashSet<String> = std::collections::HashSet::from([from.to_string()]);
    let mut queue: std::collections::VecDeque<String> = std::collections::VecDeque::from([from.to_string()]);
    while let Some(path) = queue.pop_front() {
        for other in aliases.others(&path) {
            if other == to {
                return true;
            }
            if seen.len() >= SAME_FOLDER_SEARCH_LIMIT {
                return false;
            }
            if seen.insert(other.clone()) {
                queue.push_back(other);
            }
        }
    }
    false
}

/// Every claimed path that sits inside `dir`.
///
/// Matched on a `/`-terminated prefix so a folder called `Sub 1` never drags
/// `Sub 12` along with it.
fn under(out: &std::collections::BTreeMap<String, Committed>, dir: &str) -> Vec<String> {
    let prefix = format!("{dir}/");
    out.keys()
        .filter(|k| k.starts_with(&prefix))
        .cloned()
        .collect()
}

#[allow(clippy::too_many_arguments)]
fn insert_claim(
    out: &mut std::collections::BTreeMap<String, Committed>,
    key: &str,
    path: &str,
    sha256: &Option<String>,
    size: u64,
    actor: &str,
    persona: &str,
    ts_ms: u64,
) {
    // A directory commit carries no content, so there is nothing to look for
    // later and nothing to record.
    let Some(sha) = sha256 else {
        return;
    };
    out.insert(
        key.to_string(),
        Committed {
            path: path.to_string(),
            sha256: sha.clone(),
            size,
            actor: actor.to_string(),
            persona: persona.to_string(),
            ts_ms,
        },
    );
}

/// One entry of the no-loss oracle.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct Committed {
    pub path: String,
    pub sha256: String,
    pub size: u64,
    pub actor: String,
    pub persona: String,
    pub ts_ms: u64,
}

/// Every content the actors ever committed, whatever happened to it afterwards.
///
/// The stronger half of assertion 3: a file that was overwritten twenty times is
/// allowed to have nineteen of those versions only on the server, but it is not
/// allowed for any of them to have stopped existing — the soak instance keeps
/// all versions on purpose so the server is a Mock-Server-grade oracle.
pub fn all_committed_content(records: &[Record]) -> std::collections::BTreeSet<String> {
    records
        .iter()
        .filter_map(|r| match r {
            Record::ActorCommit { sha256, .. } => sha256.clone(),
            _ => None,
        })
        .collect()
}

#[cfg(test)]
mod tests {
    use super::*;

    pub(super) fn commit(seq: u64, op: &str, path: &str, sha: Option<&str>, ts: u64) -> Record {
        Record::ActorCommit {
            seq,
            actor: "device-a".into(),
            persona: "office".into(),
            op: op.into(),
            path: path.into(),
            sha256: sha.map(String::from),
            size: 10,
            mtime_ms: Some(ts),
            parent_inode: None,
            parent_birth_ns: None,
            replaces_sha256: None,
            ts_ms: ts,
        }
    }

    fn commit_by(
        seq: u64,
        actor: &str,
        op: &str,
        path: &str,
        sha: Option<&str>,
        ts: u64,
    ) -> Record {
        Record::ActorCommit {
            seq,
            actor: actor.into(),
            persona: "messy-human".into(),
            op: op.into(),
            path: path.into(),
            sha256: sha.map(String::from),
            size: 10,
            mtime_ms: Some(ts),
            parent_inode: None,
            parent_birth_ns: None,
            replaces_sha256: None,
            ts_ms: ts,
        }
    }

    #[test]
    fn a_rename_still_pairs_when_another_actor_writes_between_its_halves() {
        // These records are every actor on every device merged by timestamp, so
        // the two halves of one actor's rename are routinely not adjacent. If
        // the pairing is lost, every claim under the old folder keeps its old
        // key, becomes a path nothing is at, and is reported as a loss for the
        // rest of the campaign. That is a rig fault reported as data loss, which
        // is the most expensive kind of wrong this program can be.
        let records = vec![
            commit_by(
                1,
                "device-b/messy",
                "write",
                "Projects/doc.txt",
                Some("aa"),
                10,
            ),
            commit_by(2, "device-b/messy", "rename", "Projects", None, 20),
            // Another actor, in between, exactly as the merged timeline gives it.
            commit_by(
                3,
                "device-b/editor",
                "atomic_write",
                "notes.txt",
                Some("bb"),
                21,
            ),
            commit_by(
                4,
                "device-b/messy",
                "rename_into",
                "Projects (18)",
                None,
                22,
            ),
        ];
        let out = last_committed(&records);
        let keys: Vec<&String> = out.keys().collect();
        assert!(
            out.contains_key("Shared-messy-human/Projects (18)/doc.txt"),
            "the claim should have followed the folder: {keys:?}"
        );
        assert!(
            !out.contains_key("Shared-messy-human/Projects/doc.txt"),
            "and must not be left behind at a path that no longer exists: {keys:?}"
        );
    }

    #[test]
    fn two_devices_renaming_one_folder_do_not_strand_each_others_claims() {
        // Run 177, reduced. Both devices rename their own copy of a shared
        // folder during a storm, so the one folder acquires two names, one per
        // device -- neither of which is wrong, and sync settles it later.
        //
        // A claim keyed by path alone can only follow one of them. Device-b's
        // rename carried device-a's claim off into device-b's lineage, so when
        // device-a overwrote that very file under the name ITS OWN tree used,
        // the write landed on a different key and superseded nothing. The
        // stranded claim then demanded content its own author had replaced, and
        // was reported as a lost file for the rest of the campaign.
        let records = vec![
            commit_by(
                1,
                "device-a/messy",
                "write",
                "Projects (4)/notes.txt",
                Some("e3ac"),
                10,
            ),
            // Device-b renames the shared folder its way.
            commit_by(2, "device-b/messy", "rename", "Projects (4)", None, 20),
            commit_by(
                3,
                "device-b/messy",
                "rename_into",
                "Projects (4) (8)",
                None,
                21,
            ),
            // Device-a renames the same folder its own way.
            commit_by(4, "device-a/messy", "rename", "Projects (4)", None, 30),
            commit_by(
                5,
                "device-a/messy",
                "rename_into",
                "Projects (4) (11)",
                None,
                31,
            ),
            // And device-a overwrites its own file, under the name it knows.
            commit_by(
                6,
                "device-a/messy",
                "write",
                "Projects (4) (11)/notes.txt",
                Some("1f8b"),
                40,
            ),
        ];
        let latest = last_committed(&records);
        let held: Vec<&str> = latest.values().map(|c| c.sha256.as_str()).collect();
        assert!(
            !held.contains(&"e3ac"),
            "the author replaced those bytes itself; demanding they survive \
             reports the user's own overwrite as data loss: {:?}",
            latest.keys().collect::<Vec<_>>()
        );
        assert_eq!(held, vec!["1f8b"], "one file, one claim, the last content");
    }

    #[test]
    fn one_actors_rename_does_not_consume_anothers() {
        // Two actors renaming at once must not cross wires: each destination
        // belongs to the source its own actor journaled.
        let records = vec![
            commit_by(1, "device-a/one", "write", "A/x.txt", Some("aa"), 10),
            commit_by(2, "device-b/two", "write", "B/y.txt", Some("bb"), 11),
            commit_by(3, "device-a/one", "rename", "A", None, 20),
            commit_by(4, "device-b/two", "rename", "B", None, 21),
            commit_by(5, "device-a/one", "rename_into", "A2", None, 22),
            commit_by(6, "device-b/two", "rename_into", "B2", None, 23),
        ];
        let out = last_committed(&records);
        let keys: Vec<&String> = out.keys().collect();
        assert!(out.contains_key("Shared-messy-human/A2/x.txt"), "{keys:?}");
        assert!(out.contains_key("Shared-messy-human/B2/y.txt"), "{keys:?}");
    }

    fn tmp(tag: &str) -> PathBuf {
        let p = std::env::temp_dir().join(format!(
            "jd-soak-journal-{}-{}-{:?}",
            tag,
            std::process::id(),
            std::thread::current().id()
        ));
        let _ = std::fs::remove_dir_all(&p);
        std::fs::create_dir_all(&p).unwrap();
        p
    }

    #[test]
    fn a_record_survives_a_round_trip_through_the_file() {
        let dir = tmp("roundtrip");
        let mut j = Journal::open(&dir, "device-a").unwrap();
        let records = vec![
            commit(1, "atomic_write", "a/b.docx", Some("aa"), 100),
            Record::Fault {
                seq: 2,
                kind: "kill".into(),
                target: "device-a".into(),
                detail: "SIGKILL to the daemon".into(),
                ts_ms: 200,
            },
        ];
        for r in &records {
            j.write(r).unwrap();
        }
        assert_eq!(read_file(j.path()).unwrap(), records);
        let _ = std::fs::remove_dir_all(&dir);
    }

    #[test]
    fn journals_from_several_writers_merge_into_one_timeline() {
        // The whole forensics story: correlating a loss window against the fault
        // that was in flight requires the actor's record and the chaos agent's
        // record on one line of time.
        let dir = tmp("merge");
        let mut a = Journal::open(&dir, "actor").unwrap();
        let mut c = Journal::open(&dir, "chaos").unwrap();
        a.write(&commit(1, "write", "x", Some("aa"), 10)).unwrap();
        c.write(&Record::Fault {
            seq: 1,
            kind: "partition".into(),
            target: "device-a".into(),
            detail: "".into(),
            ts_ms: 20,
        })
        .unwrap();
        a.write(&commit(2, "write", "y", Some("bb"), 30)).unwrap();

        let all = read_dir(&dir).unwrap();
        assert_eq!(all.len(), 3);
        let stamps: Vec<u64> = all.iter().map(|r| r.ts_ms()).collect();
        assert_eq!(stamps, vec![10, 20, 30]);
        let _ = std::fs::remove_dir_all(&dir);
    }

    #[test]
    fn a_line_that_will_not_parse_is_reported_and_not_skipped() {
        // A bundle with a silent hole in it is how an investigation reaches the
        // wrong conclusion at exactly the moment it matters most.
        let dir = tmp("corrupt");
        let path = dir.join("bad.jsonl");
        std::fs::write(&path, "{\"type\":\"segment\"} nonsense\n").unwrap();
        assert!(matches!(
            read_file(&path),
            Err(JournalError::Corrupt { .. })
        ));
        let _ = std::fs::remove_dir_all(&dir);
    }

    #[test]
    fn only_committed_writes_reach_the_oracle() {
        // An intent with no commit is an operation nobody can say happened. If it
        // counted, every actor killed mid-write would be reported as data loss.
        let records = vec![
            Record::ActorIntent {
                seq: 1,
                actor: "device-a".into(),
                persona: "office".into(),
                op: "write".into(),
                path: "never.docx".into(),
                ts_ms: 5,
            },
            commit(2, "write", "real.docx", Some("aa"), 10),
        ];
        let oracle = last_committed(&records);
        assert!(oracle.contains_key("Shared-office/real.docx"));
        assert!(!oracle.contains_key("Shared-office/never.docx"));
    }

    #[test]
    fn on_a_case_insensitive_volume_a_write_under_another_case_replaces_the_claim() {
        // Mac soak run 38: `Copy of plans.txt` written, its folder renamed, then
        // the user saved `Copy of PLANS.TXT` over it -- one file on APFS. Keyed
        // by the string, the first claim demanded the content its own author
        // had replaced.
        let records = vec![
            commit(1, "write", "Projects/Copy of plans.txt", Some("first"), 10),
            commit(2, "rename", "Projects", None, 20),
            commit(3, "rename_into", "Projects (10)", None, 21),
            commit(4, "write", "Projects (10)/Copy of PLANS.TXT", Some("second"), 30),
        ];
        let mac = last_committed_on(&records, &jd_vfs::Personality::macos());
        assert_eq!(mac.len(), 1, "{mac:?}");
        let claim = mac.values().next().unwrap();
        assert_eq!((claim.sha256.as_str(), claim.path.as_str()), ("second", "Projects (10)/Copy of PLANS.TXT"));
        // Where the volume tells the spellings apart they are two files.
        assert_eq!(last_committed(&records).len(), 2);
    }

    #[test]
    fn a_renamed_folder_keeps_each_claims_own_spelling() {
        let records = vec![
            commit(1, "write", "Docs/Plans.TXT", Some("x"), 10),
            commit(2, "rename", "docs", None, 20),
            commit(3, "rename_into", "Archive", None, 21),
        ];
        let mac = last_committed_on(&records, &jd_vfs::Personality::macos());
        assert_eq!(mac.values().map(|c| c.path.as_str()).collect::<Vec<_>>(), vec!["Archive/Plans.TXT"]);
    }

    #[test]
    fn the_last_write_wins_and_a_delete_withdraws_the_claim() {
        // A file the user deleted is meant to be gone. Keeping the claim would
        // report every intentional delete as loss.
        let records = vec![
            commit(1, "write", "a.txt", Some("first"), 10),
            commit(2, "write", "a.txt", Some("second"), 20),
            commit(3, "write", "b.txt", Some("keep"), 30),
            commit(4, "remove", "b.txt", None, 40),
        ];
        let oracle = last_committed(&records);
        assert_eq!(oracle["Shared-office/a.txt"].sha256, "second");
        assert!(!oracle.contains_key("Shared-office/b.txt"));
    }

    #[test]
    fn every_content_ever_committed_is_remembered_even_after_it_is_overwritten() {
        // The stronger half of the no-loss assertion: the soak server keeps all
        // versions, so a superseded one must still be findable.
        let records = vec![
            commit(1, "write", "a.txt", Some("first"), 10),
            commit(2, "write", "a.txt", Some("second"), 20),
        ];
        let all = all_committed_content(&records);
        assert!(all.contains("first") && all.contains("second"));
        assert_eq!(last_committed(&records)["Shared-office/a.txt"].sha256, "second");
    }

    #[test]
    fn a_rename_stops_the_oracle_looking_for_the_old_path() {
        // The commit for a rename names the destination; the source is not a
        // place anything should still be.
        let records = vec![
            commit(1, "write", "tmp1234.tmp", Some("aa"), 10),
            commit(2, "rename", "tmp1234.tmp", None, 20),
            commit(3, "rename_into", "Report.docx", Some("aa"), 20),
        ];
        let oracle = last_committed(&records);
        assert!(!oracle.contains_key("Shared-office/tmp1234.tmp"));
        assert_eq!(oracle["Shared-office/Report.docx"].sha256, "aa");
    }
}

#[cfg(test)]
mod claim_follows_its_folder {
    use super::tests::commit;
    use super::*;

    /// Replayed from run 9's journal, which reported this file as lost.
    ///
    /// The persona wrote it, shuffled the folders above it twice, then
    /// overwrote it at the path it had been carried to. Nothing was lost — the
    /// user replaced their own file — but a claim left behind at the old path
    /// demanded content that no longer existed anywhere.
    #[test]
    fn a_file_overwritten_after_its_folders_were_renamed_is_not_lost() {
        let records = vec![
            commit(
                1,
                "write",
                "Projects/Sub 12/Copy of doc-9.txt",
                Some("14a3"),
                10,
            ),
            commit(2, "rename", "Projects/Sub 12", None, 20),
            commit(3, "rename_into", "Projects/Sub 12 (18)", None, 20),
            commit(4, "rename", "Projects", None, 30),
            commit(5, "rename_into", "Projects (19)", None, 30),
            commit(
                6,
                "write",
                "Projects (19)/Sub 12 (18)/Copy of doc-9.txt",
                Some("37a2"),
                40,
            ),
        ];
        let latest = last_committed(&records);
        assert_eq!(
            latest.keys().collect::<Vec<_>>(),
            vec!["Shared-office/Projects (19)/Sub 12 (18)/Copy of doc-9.txt"],
            "one file, at the one path it is actually at"
        );
        assert_eq!(latest.values().next().unwrap().sha256, "37a2");
    }

    #[test]
    fn deleting_a_folder_takes_the_claims_inside_it() {
        let records = vec![
            commit(1, "write", "Work/report.txt", Some("aaaa"), 10),
            commit(2, "write", "Work/deep/notes.txt", Some("bbbb"), 11),
            commit(3, "write", "Workbook.txt", Some("cccc"), 12),
            commit(4, "remove_dir", "Work", None, 20),
        ];
        let latest = last_committed(&records);
        assert_eq!(
            latest.keys().collect::<Vec<_>>(),
            vec!["Shared-office/Workbook.txt"],
            "the folder went and took its contents; the similarly named file stayed"
        );
    }

    #[test]
    fn a_folder_rename_does_not_drag_in_a_longer_neighbour() {
        let records = vec![
            commit(1, "write", "Sub 1/a.txt", Some("aaaa"), 10),
            commit(2, "write", "Sub 12/b.txt", Some("bbbb"), 11),
            commit(3, "rename", "Sub 1", None, 20),
            commit(4, "rename_into", "Sub 1 (2)", None, 20),
        ];
        let latest = last_committed(&records);
        let mut keys: Vec<_> = latest.keys().cloned().collect();
        keys.sort();
        assert_eq!(keys, vec!["Shared-office/Sub 1 (2)/a.txt", "Shared-office/Sub 12/b.txt"]);
    }

    #[test]
    fn a_renamed_file_still_moves_its_own_claim() {
        // The case that already worked, kept so the folder handling cannot
        // break it.
        let records = vec![
            commit(1, "write", "old.txt", Some("aaaa"), 10),
            commit(2, "rename", "old.txt", None, 20),
            commit(3, "rename_into", "new.txt", Some("aaaa"), 20),
        ];
        let latest = last_committed(&records);
        assert_eq!(latest.keys().collect::<Vec<_>>(), vec!["Shared-office/new.txt"]);
    }
}

#[cfg(test)]
mod overwrite_follows_the_file {
    use super::*;

    fn rec(seq: u64, actor: &str, op: &str, path: &str, sha: Option<&str>, replaces: Option<&str>) -> Record {
        Record::ActorCommit {
            seq,
            actor: actor.into(),
            persona: "messy-human".into(),
            op: op.into(),
            path: path.into(),
            sha256: sha.map(String::from),
            size: 10,
            mtime_ms: Some(seq),
            parent_inode: None,
            parent_birth_ns: None,
            replaces_sha256: replaces.map(String::from),
            ts_ms: seq,
        }
    }

    /// Run 6646, in its journal's order: device-b writes the file and renames
    /// its folder; device-a renames two folders above it; device-b, not yet
    /// having seen those, saves over the file under the old names. The file
    /// stood with the new version at the renamed path on both disks.
    fn run_6646() -> Vec<Record> {
        let (a, b) = ("device-a/messy-human", "device-b/messy-human");
        vec![
            rec(1, b, "write", "Projects/Sub 1/Sub 10/Copy of DOC-2.TXT", Some("old"), None),
            rec(2, b, "rename", "Projects/Sub 1/Sub 10", None, None),
            rec(3, b, "rename_into", "Projects/Sub 1/Sub 10 (15)", None, None),
            rec(4, a, "rename", "Projects/Sub 1", None, None),
            rec(5, a, "rename_into", "Projects/Sub 1 (31)", None, None),
            rec(6, a, "rename", "Projects", None, None),
            rec(7, a, "rename_into", "Projects (32)", None, None),
            rec(8, b, "write", "Projects/Sub 1/Sub 10 (15)/Copy of DOC-2.TXT", Some("new"), Some("old")),
        ]
    }

    #[test]
    fn an_overwrite_under_a_peers_old_folder_names_replaces_the_file_it_saved_over() {
        let latest = last_committed(&run_6646());
        assert!(
            !latest.values().any(|c| c.sha256 == "old"),
            "the replaced version is still owed: {latest:?}"
        );
        let claim = &latest["Shared-messy-human/Projects (32)/Sub 1 (31)/Sub 10 (15)/Copy of DOC-2.TXT"];
        assert_eq!(claim.sha256, "new");
        assert_eq!(claim.path, "Projects (32)/Sub 1 (31)/Sub 10 (15)/Copy of DOC-2.TXT");
        assert_eq!(latest.len(), 1);
    }

    #[test]
    fn two_files_with_the_replaced_content_and_name_keep_both_claims() {
        // A second claim with the same name and content, in the same folder
        // under other names two renamed levels away (Sub 1 and Sub 10, where
        // one level is already the same file): which one was saved over
        // cannot be told, so neither claim is taken.
        let mut records = run_6646();
        records.insert(
            7,
            rec(7, "device-a/messy-human", "write", "Projects/Sub 1 (31)/Sub 10/Copy of DOC-2.TXT", Some("old"), None),
        );
        let latest = last_committed(&records);
        assert_eq!(latest.values().filter(|c| c.sha256 == "old").count(), 2);
        assert_eq!(latest["Shared-messy-human/Projects/Sub 1/Sub 10 (15)/Copy of DOC-2.TXT"].sha256, "new");
    }

    fn write(seq: u64, actor: &str, persona: &str, path: &str, sha: &str, replaces: Option<&str>) -> Record {
        let mut r = rec(seq, actor, "write", path, Some(sha), replaces);
        if let Record::ActorCommit { persona: p, .. } = &mut r {
            *p = persona.into();
        }
        r
    }

    /// From reviewer2: a file and an untouched twin (same name, same content,
    /// another folder). The first is saved over on one device, then again by
    /// a device that had not yet received that save. The twin was never
    /// written to, so its content stays owed.
    #[test]
    fn a_stale_save_over_a_file_leaves_its_untouched_twin_claimed() {
        let (a, b, p) = ("device-a/messy-human", "device-b/messy-human", "messy-human");
        let records = vec![
            write(1, a, p, "Docs/C.txt", "twin-content", None),
            write(2, a, p, "Other/C.txt", "twin-content", None),
            write(3, a, p, "Docs/C.txt", "newer", Some("twin-content")),
            write(4, b, p, "Docs/C.txt", "stale-save", Some("twin-content")),
        ];
        let latest = last_committed(&records);
        assert_eq!(latest["Shared-messy-human/Other/C.txt"].sha256, "twin-content", "{latest:?}");
    }

    /// From reviewer2: the same, where the write's own key holds another
    /// workspace's file of the same relative path (the persona's vault twin).
    #[test]
    fn another_workspaces_file_on_the_same_key_leaves_the_twin_claimed() {
        let (a, v) = ("device-a/messy-human", "device-a/vault-messy-human");
        let records = vec![
            write(1, a, "messy-human", "Docs/C.txt", "twin-content", None),
            write(2, a, "messy-human", "Other/C.txt", "twin-content", None),
            write(3, v, "vault-messy-human", "Docs/C.txt", "vault-file", None),
            write(4, a, "messy-human", "Docs/C.txt", "next", Some("twin-content")),
        ];
        let latest = last_committed(&records);
        assert_eq!(latest["Shared-messy-human/Other/C.txt"].sha256, "twin-content", "{latest:?}");
    }
}

#[cfg(test)]
mod claims_keep_their_workspace {
    use super::*;

    fn rec(seq: u64, actor: &str, persona: &str, op: &str, path: &str, sha: Option<&str>) -> Record {
        Record::ActorCommit {
            seq,
            actor: actor.into(),
            persona: persona.into(),
            op: op.into(),
            path: path.into(),
            sha256: sha.map(String::from),
            size: 10,
            mtime_ms: Some(seq),
            parent_inode: None,
            parent_birth_ns: None,
            replaces_sha256: None,
            ts_ms: seq,
        }
    }

    fn vault(path: &str) -> String {
        format!("{}/{path}", crate::vault::VAULT_FOLDER)
    }

    /// `office` and its vault twin both keep a `Report 1.docx`: two files in
    /// two folders, so two claims, each held to its own content.
    #[test]
    fn two_workspaces_writing_one_relative_path_keep_two_claims() {
        let records = vec![
            rec(1, "device-a/office", "office", "write", "Report 1.docx", Some("plain")),
            rec(2, "device-a/vault-office", "vault-office", "write", "Report 1.docx", Some("sealed")),
        ];
        let latest = last_committed(&records);
        assert_eq!(latest.len(), 2, "{latest:?}");
        assert_eq!(latest["Shared-office/Report 1.docx"].sha256, "plain");
        assert_eq!(latest[&vault("Shared-office/Report 1.docx")].sha256, "sealed");
    }

    /// Each device's sqlite app has a workspace of its own: the same file name
    /// on two devices is two files.
    #[test]
    fn each_devices_private_workspace_keeps_its_own_claim() {
        let records = vec![
            rec(1, "device-a/sqlite-app", "sqlite-app", "write", "app.db-wal", Some("a-wal")),
            rec(2, "device-b/sqlite-app", "sqlite-app", "write", "app.db-wal", Some("b-wal")),
        ];
        let latest = last_committed(&records);
        assert_eq!(latest["device-a-sqlite-app/app.db-wal"].sha256, "a-wal");
        assert_eq!(latest["device-b-sqlite-app/app.db-wal"].sha256, "b-wal");
    }

    /// The vault twin renaming its own `Docs` moves its claims only; the
    /// plain workspace's `Docs` is another folder and keeps its claim in place.
    #[test]
    fn a_folder_rename_moves_only_its_own_workspaces_claims() {
        let (plain, sealed) = ("device-a/office", "device-a/vault-office");
        let records = vec![
            rec(1, plain, "office", "write", "Docs/a.txt", Some("aa")),
            rec(2, sealed, "vault-office", "write", "Docs/b.txt", Some("bb")),
            rec(3, sealed, "vault-office", "rename", "Docs", None),
            rec(4, sealed, "vault-office", "rename_into", "Docs2", None),
        ];
        let latest = last_committed(&records);
        assert_eq!(latest["Shared-office/Docs/a.txt"].sha256, "aa", "{latest:?}");
        assert_eq!(latest[&vault("Shared-office/Docs2/b.txt")].sha256, "bb", "{latest:?}");
        assert_eq!(latest.len(), 2, "{latest:?}");
    }
}
