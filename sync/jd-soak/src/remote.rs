//! `remote-user` — the person on the website, with no device of their own.
//!
//! Everything the other personas do arrives at a daemon as a local change. This
//! one arrives as a **remote delta**, which is the entirely different half of
//! the engine: the change feed, restore classification, move detection from the
//! server's side, and the whole question of what a device does about something
//! it did not do itself.
//!
//! It is also the only way to reach several states at all without a second
//! device sitting there being the other half of a race — and, from Phase C, the
//! only way to populate an encrypted folder while the devices still refuse to.
//!
//! Its journal records are the ordinary actor ones, so the no-loss oracle treats
//! a file uploaded through the API exactly as it treats one written to a disk.
//! That is the correct reading: the user put content somewhere and the system
//! promised to keep it. Where they were standing at the time is not the
//! system's business.

use std::io::Cursor;

use jd_proto::{DriveApi, ProtoError, UploadParams};
use serde_json::{json, Value};

use crate::actor::{hash_bytes, now_ms};
use crate::journal::{Journal, Record};
use crate::rng::{content_bytes, Rng};

/// What the remote user did.
#[derive(Debug, Clone, PartialEq, Eq)]
pub enum RemoteOp {
    CreateFolder { name: String },
    Upload { name: String, folder: Option<i64> },
    NewVersion { file_id: i64 },
    Rename { file_id: i64, to: String },
    Move { file_id: i64, folder: Option<i64> },
    Trash { file_id: i64 },
    Restore { file_id: i64 },
    RestoreVersion { file_id: i64 },
}

impl RemoteOp {
    pub fn kind(&self) -> &'static str {
        match self {
            RemoteOp::CreateFolder { .. } => "remote_folder",
            RemoteOp::Upload { .. } => "remote_upload",
            RemoteOp::NewVersion { .. } => "remote_version",
            RemoteOp::Rename { .. } => "remote_rename",
            RemoteOp::Move { .. } => "remote_move",
            RemoteOp::Trash { .. } => "remote_trash",
            RemoteOp::Restore { .. } => "remote_restore",
            RemoteOp::RestoreVersion { .. } => "remote_version_restore",
        }
    }
}

/// A file the remote user made, as it last left it.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct MadeFile {
    pub id: i64,
    pub name: String,
    /// The folder it stands in; `None` is the drive root.
    pub folder: Option<i64>,
    /// What it holds now: the bytes of its last upload, or of the version it
    /// was last restored to.
    pub sha256: String,
    pub size: u64,
}

/// The remote actor's own memory of what it has made.
///
/// Deliberately its own rather than a re-read of the server: an actor that
/// re-derived its world from the thing under test would follow the server into
/// whatever wrong state it had reached, and the two would agree all the way
/// down.
#[derive(Debug, Default)]
pub struct Made {
    pub folders: Vec<(i64, String)>,
    pub files: Vec<MadeFile>,
    pub trashed: Vec<i64>,
    pub versioned: Vec<i64>,
}

/// One completed operation as the oracle reads it: an ordinary actor op
/// (`write`, `rename` then `rename_into`, `trash`, ...) at the path a device
/// will see, so a file changed on the website is followed exactly as one
/// changed on a disk.
struct Commit {
    op: &'static str,
    path: String,
    sha256: Option<String>,
    size: u64,
    replaces: Option<String>,
}

impl Commit {
    /// Nothing stands at `path` any more: a trash, or the old half of a move.
    fn gone(op: &'static str, path: String) -> Commit {
        Commit { op, path, sha256: None, size: 0, replaces: None }
    }

    /// `file` stands at `path` with what it holds now.
    fn stands(op: &'static str, path: String, file: &MadeFile, replaces: Option<String>) -> Commit {
        Commit { op, path, sha256: Some(file.sha256.clone()), size: file.size, replaces }
    }
}

/// The web user, one for a whole campaign.
///
/// Its memory is the only record of what it made and where, so it lives
/// across storms: a fresh one each storm knew no home folder, asked the server
/// for `Web` again, was refused (the folder exists), and did nothing else for
/// the rest of the campaign (soak run 6646: 25 of 26 folder creates refused,
/// 3 uploads in six storms).
pub struct RemoteActor<'a> {
    api: &'a dyn DriveApi,
    rng: Rng,
    journal: Journal,
    made: Made,
    /// A folder every file goes into, so the remote user's work is not scattered
    /// through the personas' workspaces where a collision would be noise rather
    /// than a finding.
    home: Option<i64>,
    home_name: String,
    /// One idempotency key for making the home folder, kept until it is made:
    /// a create whose answer was lost is asked again under the same key and
    /// answered with the folder it made, rather than refused as a second one.
    home_key: String,
    /// Where idempotency keys come from: the campaign's seed mixed with the
    /// moment the actor started, apart from `rng` so the choice of what to do
    /// stays the seed's alone. Keys from the seed only would repeat when a run
    /// is started again under its seed (a deploy restarts the run in flight),
    /// and the server, holding them for its retention window, would answer
    /// with folders and files the purge between the two had deleted.
    keys: Rng,
    /// Uploads chosen so far, which names the next one. Counted when chosen,
    /// not when answered: a file the server made whose answer was lost still
    /// holds its name, and asking for that name again is refused every time.
    uploads: u64,
    ops: u64,
}

impl<'a> RemoteActor<'a> {
    pub fn new(
        api: &'a dyn DriveApi,
        seed: u64,
        home_name: &str,
        journal_dir: &std::path::Path,
    ) -> Result<RemoteActor<'a>, crate::journal::JournalError> {
        let started = std::time::SystemTime::now()
            .duration_since(std::time::UNIX_EPOCH)
            .map(|d| d.as_nanos() as u64)
            .unwrap_or_default();
        // And a count of actors this process has started, for two started in
        // the same tick of a coarse clock.
        static STARTED: std::sync::atomic::AtomicU64 = std::sync::atomic::AtomicU64::new(0);
        let nth = STARTED.fetch_add(1, std::sync::atomic::Ordering::Relaxed);
        let mut keys = Rng::new(
            seed ^ started ^ u64::from(std::process::id()).rotate_left(32) ^ nth.wrapping_mul(0x9e37_79b9_7f4a_7c15),
        );
        let home_key = new_key(&mut keys);
        Ok(RemoteActor {
            api,
            rng: Rng::new(seed),
            journal: Journal::open(journal_dir, "actor-remote-user")?,
            made: Made::default(),
            home: None,
            home_name: home_name.to_string(),
            home_key,
            keys,
            uploads: 0,
            ops: 0,
        })
    }

    pub fn ops_done(&self) -> u64 {
        self.ops
    }

    /// Pick something to do and do it.
    pub fn step(&mut self) -> Result<(), crate::journal::JournalError> {
        let op = self.choose();
        self.run(op)
    }

    /// Do `op` and journal it: the intent, then what it left where, or the
    /// server's refusal.
    fn run(&mut self, op: RemoteOp) -> Result<(), crate::journal::JournalError> {
        let seq = self.journal.next_seq();
        self.journal.write(&Record::ActorIntent {
            seq,
            actor: crate::persona::REMOTE_USER.into(),
            persona: crate::persona::REMOTE_USER.into(),
            op: op.kind().into(),
            path: describe(&op),
            ts_ms: now_ms(),
        })?;

        self.ops += 1;
        match self.perform(&op) {
            Ok(commits) => {
                for commit in commits {
                    let seq = self.journal.next_seq();
                    self.journal.write(&Record::ActorCommit {
                        seq,
                        actor: crate::persona::REMOTE_USER.into(),
                        persona: crate::persona::REMOTE_USER.into(),
                        op: commit.op.into(),
                        path: commit.path,
                        sha256: commit.sha256,
                        size: commit.size,
                        mtime_ms: None,
                        // The server has no directory for it to have landed in.
                        parent_inode: None,
                        parent_birth_ns: None,
                        replaces_sha256: commit.replaces,
                        ts_ms: now_ms(),
                    })?;
                }
                Ok(())
            }
            Err(e) => {
                let seq = self.journal.next_seq();
                self.journal.write(&Record::ActorFailed {
                    seq,
                    actor: crate::persona::REMOTE_USER.into(),
                    persona: crate::persona::REMOTE_USER.into(),
                    op: op.kind().into(),
                    path: describe(&op),
                    error: e.to_string(),
                    ts_ms: now_ms(),
                })
            }
        }
    }

    fn choose(&mut self) -> RemoteOp {
        if self.home.is_none() {
            return RemoteOp::CreateFolder {
                name: self.home_name.clone(),
            };
        }
        let live: Vec<i64> = self
            .made
            .files
            .iter()
            .map(|f| f.id)
            .filter(|id| !self.made.trashed.contains(id))
            .collect();
        if live.len() < 3 {
            return self.upload();
        }
        let file_id = live[self.rng.below(live.len())];
        match self.rng.below(10) {
            0 | 1 => self.upload(),
            2 | 3 => RemoteOp::NewVersion { file_id },
            4 => RemoteOp::Rename {
                file_id,
                to: format!("renamed-{}-{}.txt", file_id, self.rng.below(1000)),
            },
            5 => RemoteOp::Move {
                file_id,
                // Back to the drive root and then into the folder again, which
                // is a move a device has to follow in both directions.
                folder: if self.rng.chance(50) { None } else { self.home },
            },
            6 => RemoteOp::Trash { file_id },
            // A restore is the classification the engine is most likely to
            // get wrong — it looks exactly like a create at a path that used to
            // exist. Any trashed file, not the first: one whose restore was
            // answered but the answer lost would otherwise be asked for ever.
            7 => match self.pick(self.made.trashed.clone()) {
                Some(id) => RemoteOp::Restore { file_id: id },
                None => RemoteOp::Trash { file_id },
            },
            // A file in the trash is not one the user is editing.
            _ => {
                let versioned: Vec<i64> = self.made.versioned.iter().copied().filter(|id| live.contains(id)).collect();
                match self.pick(versioned) {
                    Some(id) => RemoteOp::RestoreVersion { file_id: id },
                    None => RemoteOp::NewVersion { file_id },
                }
            }
        }
    }

    /// The next upload, under a name never asked for before.
    fn upload(&mut self) -> RemoteOp {
        self.uploads += 1;
        RemoteOp::Upload {
            name: format!("web-{:03}.txt", self.uploads),
            folder: self.home,
        }
    }

    /// One of `ids` at random, or `None` when there are none.
    fn pick(&mut self, ids: Vec<i64>) -> Option<i64> {
        if ids.is_empty() {
            return None;
        }
        Some(ids[self.rng.below(ids.len())])
    }

    /// The commits to journal for a completed operation.
    fn perform(&mut self, op: &RemoteOp) -> Result<Vec<Commit>, ProtoError> {
        match op {
            RemoteOp::CreateFolder { name } => {
                let key = if *name == self.home_name { self.home_key.clone() } else { new_key(&mut self.keys) };
                let answer = self.api.action_idempotent("drive_folder_create", json!({ "name": name }), &key)?;
                let id = folder_id(&answer)?;
                self.made.folders.push((id, name.clone()));
                if self.home.is_none() {
                    self.home = Some(id);
                }
                Ok(vec![Commit::gone("mkdir", name.clone())])
            }
            RemoteOp::Upload { name, folder } => {
                let seed = self.rng.next_u64();
                let size = self.rng.range(200, 200_000) as usize;
                let bytes = content_bytes(seed, size);
                let sha = hash_bytes(&bytes);
                let mut params =
                    UploadParams::plain(name.clone(), *folder, bytes.len() as u64, sha.clone());
                params.idempotency_key = Some(new_key(&mut self.keys));
                let outcome = self.api.upload(&params, &mut Cursor::new(bytes.clone()))?;
                let file = MadeFile {
                    id: file_id(&outcome.file)?,
                    name: name.clone(),
                    folder: *folder,
                    sha256: sha,
                    size: bytes.len() as u64,
                };
                let commit = Commit::stands("write", self.path_of(&file.name, file.folder), &file, None);
                self.made.files.push(file);
                Ok(vec![commit])
            }
            RemoteOp::NewVersion { file_id: id } => {
                let before = self.file(*id);
                let seed = self.rng.next_u64();
                let size = self.rng.range(200, 200_000) as usize;
                let bytes = content_bytes(seed, size);
                let sha = hash_bytes(&bytes);
                let mut params =
                    UploadParams::plain(before.name.clone(), before.folder, bytes.len() as u64, sha.clone());
                params.file_id = Some(*id);
                params.idempotency_key = Some(new_key(&mut self.keys));
                self.api.upload(&params, &mut Cursor::new(bytes.clone()))?;
                if !self.made.versioned.contains(id) {
                    self.made.versioned.push(*id);
                }
                let after = self.update(*id, |f| {
                    f.sha256 = sha;
                    f.size = bytes.len() as u64;
                });
                let path = self.path_of(&after.name, after.folder);
                Ok(vec![Commit::stands("write", path, &after, Some(before.sha256))])
            }
            RemoteOp::Rename { file_id: id, to } => {
                self.api.action_idempotent(
                    "drive_rename",
                    json!({ "entity_type": "file", "entity_id": id, "name": to }),
                    &new_key(&mut self.keys),
                )?;
                let before = self.file(*id);
                let after = self.update(*id, |f| f.name = to.clone());
                Ok(self.moved(&before, &after))
            }
            RemoteOp::Move {
                file_id: id,
                folder,
            } => {
                // The drive root is expressed by *omitting* parent_id, not by
                // sending null: the server reads an absent or non-positive
                // parent as the root, and a null would be an int that is not
                // one.
                let mut body = json!({ "entity_type": "file", "entity_id": id });
                if let Some(f) = folder {
                    body["parent_id"] = json!(f);
                }
                self.api
                    .action_idempotent("drive_move", body, &new_key(&mut self.keys))?;
                let before = self.file(*id);
                let after = self.update(*id, |f| f.folder = *folder);
                Ok(self.moved(&before, &after))
            }
            RemoteOp::Trash { file_id: id } => {
                self.api.action_idempotent(
                    "drive_trash",
                    json!({ "entity_type": "file", "entity_id": id }),
                    &new_key(&mut self.keys),
                )?;
                if !self.made.trashed.contains(id) {
                    self.made.trashed.push(*id);
                }
                // A trash withdraws the live claim. The content still has to be
                // findable — the server's trash is one of the legitimate places
                // — but no device is expected to hold it any more.
                let file = self.file(*id);
                Ok(vec![Commit::gone("trash", self.path_of(&file.name, file.folder))])
            }
            RemoteOp::Restore { file_id: id } => {
                self.api.action_idempotent(
                    "drive_restore",
                    json!({ "entity_type": "file", "entity_id": id }),
                    &new_key(&mut self.keys),
                )?;
                self.made.trashed.retain(|t| t != id);
                // Back where it was, with what it held: its folder is never
                // trashed, and its name is its own. Were the server to suffix
                // it, the claim names a path nothing is at, which the oracle
                // counts as unjudged rather than lost.
                let file = self.file(*id);
                Ok(vec![Commit::stands("restore", self.path_of(&file.name, file.folder), &file, None)])
            }
            RemoteOp::RestoreVersion { file_id: id } => {
                let versions = self
                    .api
                    .action("drive_versions", json!({ "file_id": id }))?;
                let Some(chosen) = versions
                    .get("versions")
                    .and_then(Value::as_array)
                    .and_then(|list| list.last())
                    .cloned()
                else {
                    return Ok(Vec::new());
                };
                let Some(version) = chosen.get("version_id").and_then(Value::as_i64) else {
                    return Ok(Vec::new());
                };
                let answer = self.api.action_idempotent(
                    "drive_version_restore",
                    json!({ "file_id": id, "version_id": version }),
                    &new_key(&mut self.keys),
                )?;
                // What the file holds now: the server's own word for its head,
                // else the version it was restored to. Without either the
                // content cannot be named, and nothing is claimed.
                let head = answer.get("file").unwrap_or(&Value::Null);
                let sha = head
                    .get("content_sha256")
                    .and_then(Value::as_str)
                    .or_else(|| chosen.get("content_sha256").and_then(Value::as_str))
                    .map(String::from);
                let size = head
                    .get("size")
                    .and_then(Value::as_u64)
                    .or_else(|| chosen.get("size").and_then(Value::as_u64));
                let (Some(sha), Some(size)) = (sha, size) else {
                    return Ok(Vec::new());
                };
                let before = self.file(*id);
                let after = self.update(*id, |f| {
                    f.sha256 = sha;
                    f.size = size;
                });
                let path = self.path_of(&after.name, after.folder);
                Ok(vec![Commit::stands("restore_version", path, &after, Some(before.sha256))])
            }
        }
    }

    /// The file as the actor last left it. Every id it acts on is one it made.
    fn file(&self, id: i64) -> MadeFile {
        self.made
            .files
            .iter()
            .find(|f| f.id == id)
            .cloned()
            .expect("the remote actor acts only on files it made")
    }

    /// Change the remembered file and return it as it now is.
    fn update(&mut self, id: i64, change: impl FnOnce(&mut MadeFile)) -> MadeFile {
        let file = self
            .made
            .files
            .iter_mut()
            .find(|f| f.id == id)
            .expect("the remote actor acts only on files it made");
        change(file);
        file.clone()
    }

    /// A rename or a move: the old path stops being a place anything should
    /// be, and the new one carries the same content forward. Journaled as the
    /// pair a device's own rename is, so the oracle follows the file.
    fn moved(&self, before: &MadeFile, after: &MadeFile) -> Vec<Commit> {
        vec![
            Commit::gone("rename", self.path_of(&before.name, before.folder)),
            Commit::stands("rename_into", self.path_of(&after.name, after.folder), after, None),
        ]
    }

    /// The path a device will see this file at, which is what the oracle keys
    /// on — not the server's id.
    fn path_of(&self, name: &str, folder: Option<i64>) -> String {
        match folder {
            Some(id) => match self.made.folders.iter().find(|(f, _)| *f == id) {
                Some((_, folder_name)) => format!("{folder_name}/{name}"),
                None => name.to_string(),
            },
            None => name.to_string(),
        }
    }
}

fn describe(op: &RemoteOp) -> String {
    match op {
        RemoteOp::CreateFolder { name } => name.clone(),
        RemoteOp::Upload { name, .. } => name.clone(),
        RemoteOp::NewVersion { file_id }
        | RemoteOp::Trash { file_id }
        | RemoteOp::Restore { file_id }
        | RemoteOp::RestoreVersion { file_id }
        | RemoteOp::Move { file_id, .. } => format!("file {file_id}"),
        RemoteOp::Rename { file_id, to } => format!("file {file_id} -> {to}"),
    }
}

/// A fresh idempotency key. Every mutating call carries one — a retry after a
/// lost answer is otherwise a second file, which is the one upload failure a
/// user actually notices.
fn new_key(rng: &mut Rng) -> String {
    format!("{:016x}{:016x}", rng.next_u64(), rng.next_u64())
}

fn folder_id(answer: &Value) -> Result<i64, ProtoError> {
    answer
        .get("folder")
        .and_then(|f| f.get("id"))
        .and_then(Value::as_i64)
        .or_else(|| answer.get("id").and_then(Value::as_i64))
        .ok_or_else(|| ProtoError::Contract("folder create answered without an id".into()))
}

fn file_id(file: &Value) -> Result<i64, ProtoError> {
    file.get("id")
        .and_then(Value::as_i64)
        .ok_or_else(|| ProtoError::Contract("upload answered without a file id".into()))
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::cell::RefCell;
    use std::io::Write;

    /// A server that records what it was asked and answers plausibly.
    struct Spy {
        calls: RefCell<Vec<String>>,
        next_id: RefCell<i64>,
    }

    impl Spy {
        fn new() -> Spy {
            Spy {
                calls: RefCell::new(Vec::new()),
                next_id: RefCell::new(100),
            }
        }
        fn take_id(&self) -> i64 {
            let mut id = self.next_id.borrow_mut();
            *id += 1;
            *id
        }
        fn saw(&self, name: &str) -> bool {
            self.calls.borrow().iter().any(|c| c == name)
        }
    }

    impl DriveApi for Spy {
        fn action(&self, name: &str, _body: Value) -> Result<Value, ProtoError> {
            self.calls.borrow_mut().push(name.to_string());
            Ok(match name {
                "drive_folder_create" => json!({"folder": {"id": self.take_id()}}),
                "drive_versions" => json!({"versions": [{"version_id": 7}]}),
                "drive_version_restore" => json!({"ok": true, "file": {"content_sha256": "c0ffee", "size": 5}}),
                _ => json!({"ok": true}),
            })
        }
        fn action_idempotent(
            &self,
            name: &str,
            body: Value,
            key: &str,
        ) -> Result<Value, ProtoError> {
            assert!(
                !key.is_empty(),
                "{name} was sent without an idempotency key"
            );
            self.action(name, body)
        }
        fn upload(
            &self,
            params: &UploadParams,
            reader: &mut dyn jd_proto::ReadSeek,
        ) -> Result<jd_proto::UploadOutcome, ProtoError> {
            self.calls.borrow_mut().push("upload".into());
            let mut sink = Vec::new();
            std::io::copy(reader, &mut sink).unwrap();
            assert_eq!(
                sink.len() as u64,
                params.size_bytes,
                "the reader did not yield the size the params promised"
            );
            assert_eq!(
                hash_bytes(&sink),
                params.sha256,
                "the bytes sent do not hash to the sha the params claimed"
            );
            Ok(jd_proto::UploadOutcome {
                deduped: false,
                file: json!({"id": self.take_id()}),
            })
        }
        fn download(&self, _u: &str, _f: u64, _o: &mut dyn Write) -> Result<u64, ProtoError> {
            unimplemented!()
        }
    }

    unsafe impl Sync for Spy {}
    unsafe impl Send for Spy {}

    fn dir(tag: &str) -> std::path::PathBuf {
        let p = std::env::temp_dir().join(format!(
            "jd-soak-remote-{}-{}-{:?}",
            tag,
            std::process::id(),
            std::thread::current().id()
        ));
        let _ = std::fs::remove_dir_all(&p);
        std::fs::create_dir_all(&p).unwrap();
        p
    }

    #[test]
    fn the_first_thing_it_does_is_make_itself_somewhere_to_work() {
        let dir = dir("home");
        let api = Spy::new();
        let mut actor = RemoteActor::new(&api, 1, "Web", &dir).unwrap();
        actor.step().unwrap();
        assert!(api.saw("drive_folder_create"));
        let _ = std::fs::remove_dir_all(&dir);
    }

    #[test]
    fn a_run_exercises_every_remote_delta_the_engine_has_to_classify() {
        // Upload, new version, rename, move, trash, restore and version restore
        // are seven different arrivals on the device side, and a rig that only
        // ever uploaded would be testing one of them.
        let dir = dir("coverage");
        let api = Spy::new();
        let mut actor = RemoteActor::new(&api, 8_675_309, "Web", &dir).unwrap();
        for _ in 0..400 {
            actor.step().unwrap();
        }
        for call in [
            "drive_folder_create",
            "upload",
            "drive_rename",
            "drive_move",
            "drive_trash",
            "drive_restore",
            "drive_version_restore",
        ] {
            assert!(api.saw(call), "{call} never happened in 400 steps");
        }
        let _ = std::fs::remove_dir_all(&dir);
    }

    #[test]
    fn an_upload_is_journaled_at_the_path_a_device_will_see_it_at() {
        // The oracle keys on paths, not server ids. A file uploaded into a
        // folder that was journaled at its bare name would be looked for at the
        // drive root and reported missing.
        let dir = dir("paths");
        let api = Spy::new();
        let mut actor = RemoteActor::new(&api, 5, "Web", &dir).unwrap();
        for _ in 0..6 {
            actor.step().unwrap();
        }
        let oracle = crate::journal::last_committed(&crate::journal::read_dir(&dir).unwrap());
        assert!(
            oracle.keys().any(|k| k.starts_with("Web/")),
            "nothing was journaled under the remote user's folder: {:?}",
            oracle.keys().collect::<Vec<_>>()
        );
        let _ = std::fs::remove_dir_all(&dir);
    }

    #[test]
    fn a_trash_withdraws_the_live_claim_on_that_path() {
        // Otherwise every file the remote user deleted is reported as loss.
        let dir = dir("trash");
        let api = Spy::new();
        let mut actor = RemoteActor::new(&api, 8_675_309, "Web", &dir).unwrap();
        for _ in 0..400 {
            actor.step().unwrap();
        }
        let records = crate::journal::read_dir(&dir).unwrap();
        let trashed: Vec<&str> = records
            .iter()
            .filter_map(|r| match r {
                Record::ActorCommit { op, path, .. } if op == "trash" => Some(path.as_str()),
                _ => None,
            })
            .collect();
        assert!(!trashed.is_empty());
        // Withdrawn for real: the last trash's path holds no claim unless the
        // file came back after it.
        let last_trash = records
            .iter()
            .rposition(|r| matches!(r, Record::ActorCommit { op, .. } if op == "trash"))
            .unwrap();
        let oracle = crate::journal::last_committed(&records[..=last_trash]);
        let path = trashed.last().unwrap();
        assert!(!oracle.contains_key(*path), "{path} is still claimed after its trash");
        let _ = std::fs::remove_dir_all(&dir);
    }

    #[test]
    fn a_rename_moves_the_claim_to_the_new_path() {
        let dir = dir("rename");
        let api = Spy::new();
        let mut actor = RemoteActor::new(&api, 8_675_309, "Web", &dir).unwrap();
        for _ in 0..400 {
            actor.step().unwrap();
        }
        let records = crate::journal::read_dir(&dir).unwrap();
        let count = |name: &str| {
            records
                .iter()
                .filter(|r| matches!(r, Record::ActorCommit { op, .. } if op == name))
                .count()
        };
        assert!(
            count("rename") >= 1 && count("rename") == count("rename_into"),
            "renames and moves are journaled in pairs (old path away, new path in): {} and {}",
            count("rename"),
            count("rename_into")
        );
        let _ = std::fs::remove_dir_all(&dir);
    }

    #[test]
    fn a_server_that_refuses_is_recorded_and_the_actor_keeps_going() {
        // The remote actor races the devices for the same entities, so refusals
        // are ordinary. Stopping on one would silence the remote lane for the
        // rest of the segment.
        struct Refuses;
        impl DriveApi for Refuses {
            fn action(&self, _n: &str, _b: Value) -> Result<Value, ProtoError> {
                Err(ProtoError::Contract("nope".into()))
            }
            fn action_idempotent(
                &self,
                _n: &str,
                _b: Value,
                _k: &str,
            ) -> Result<Value, ProtoError> {
                Err(ProtoError::Contract("nope".into()))
            }
            fn upload(
                &self,
                _p: &UploadParams,
                _r: &mut dyn jd_proto::ReadSeek,
            ) -> Result<jd_proto::UploadOutcome, ProtoError> {
                Err(ProtoError::Contract("nope".into()))
            }
            fn download(&self, _u: &str, _f: u64, _o: &mut dyn Write) -> Result<u64, ProtoError> {
                unimplemented!()
            }
        }
        let dir = dir("refused");
        let api = Refuses;
        let mut actor = RemoteActor::new(&api, 3, "Web", &dir).unwrap();
        for _ in 0..5 {
            actor.step().unwrap();
        }
        let records = crate::journal::read_dir(&dir).unwrap();
        assert!(records
            .iter()
            .any(|r| matches!(r, Record::ActorFailed { .. })));
        assert!(crate::journal::last_committed(&records).is_empty());
        let _ = std::fs::remove_dir_all(&dir);
    }

    /// The oracle's claims after the given ops, done in order.
    fn claims_after(tag: &str, ops: &[RemoteOp]) -> std::collections::BTreeMap<String, crate::journal::Committed> {
        let dir = dir(tag);
        let api = Spy::new();
        let mut actor = RemoteActor::new(&api, 1, "Web", &dir).unwrap();
        actor.step().unwrap(); // makes Web, folder 101
        for op in ops {
            actor.run(op.clone()).unwrap();
        }
        let claims = crate::journal::last_committed(&crate::journal::read_dir(&dir).unwrap());
        let _ = std::fs::remove_dir_all(&dir);
        claims
    }

    fn upload() -> RemoteOp {
        RemoteOp::Upload { name: "web-001.txt".into(), folder: Some(101) }
    }

    #[test]
    fn a_move_to_the_root_and_a_new_version_there_are_claimed_where_the_file_is() {
        // File 102 is the upload. Moved to the root, it stands at its bare
        // name; its next version is saved there, not in Web/.
        let claims = claims_after(
            "moveroot",
            &[upload(), RemoteOp::Move { file_id: 102, folder: None }, RemoteOp::NewVersion { file_id: 102 }],
        );
        assert!(!claims.contains_key("Web/web-001.txt"), "{claims:?}");
        assert_eq!(claims.len(), 1, "{claims:?}");
        let moved = claims_after("moveonly", &[upload(), RemoteOp::Move { file_id: 102, folder: None }]);
        let uploaded = claims_after("upfirst", &[upload()]);
        assert_eq!(moved["web-001.txt"].sha256, uploaded["Web/web-001.txt"].sha256, "the move carries the content");
        assert_ne!(claims["web-001.txt"].sha256, uploaded["Web/web-001.txt"].sha256, "the new version is what is claimed");
    }

    #[test]
    fn a_trash_withdraws_the_claim_and_a_restore_puts_it_back_with_its_content() {
        let trashed = claims_after("trashonly", &[upload(), RemoteOp::Trash { file_id: 102 }]);
        assert!(trashed.is_empty(), "{trashed:?}");

        let uploaded = claims_after("uponly", &[upload()]);
        let restored = claims_after(
            "restore",
            &[upload(), RemoteOp::Trash { file_id: 102 }, RemoteOp::Restore { file_id: 102 }],
        );
        assert_eq!(restored["Web/web-001.txt"].sha256, uploaded["Web/web-001.txt"].sha256);
    }

    #[test]
    fn a_version_restore_is_claimed_with_what_the_server_says_the_file_now_holds() {
        let claims = claims_after(
            "verrestore",
            &[upload(), RemoteOp::NewVersion { file_id: 102 }, RemoteOp::RestoreVersion { file_id: 102 }],
        );
        assert_eq!(claims["Web/web-001.txt"].sha256, "c0ffee");
        assert_eq!(claims["Web/web-001.txt"].size, 5);
    }

    #[test]
    fn a_campaign_started_again_under_its_seed_asks_under_new_keys() {
        // A deploy restarts the run in flight under the same seed. Keys from
        // the seed alone would be the first start's, which the server still
        // holds and answers with ids the purge has since deleted.
        let (one, two) = (dir("seedkeys1"), dir("seedkeys2"));
        let api = Spy::new();
        let first = RemoteActor::new(&api, 7, "Web", &one).unwrap();
        let again = RemoteActor::new(&api, 7, "Web", &two).unwrap();
        assert_ne!(first.home_key, again.home_key);
        let _ = std::fs::remove_dir_all(&one);
        let _ = std::fs::remove_dir_all(&two);
    }

    #[test]
    fn a_lost_answer_to_making_the_home_folder_is_asked_again_under_the_same_key() {
        // A create the server carried out, whose answer never arrived, asked
        // again under a new key is a second folder by the same name: refused,
        // and the web user would ask for ever.
        struct LosesFirstAnswer {
            keys: RefCell<Vec<String>>,
        }
        impl DriveApi for LosesFirstAnswer {
            fn action(&self, _n: &str, _b: Value) -> Result<Value, ProtoError> {
                Ok(json!({"ok": true}))
            }
            fn action_idempotent(&self, name: &str, _b: Value, key: &str) -> Result<Value, ProtoError> {
                assert_eq!(name, "drive_folder_create");
                self.keys.borrow_mut().push(key.to_string());
                if self.keys.borrow().len() == 1 {
                    return Err(ProtoError::Transport("connection reset".into()));
                }
                Ok(json!({"folder": {"id": 9}}))
            }
            fn upload(
                &self,
                _p: &UploadParams,
                _r: &mut dyn jd_proto::ReadSeek,
            ) -> Result<jd_proto::UploadOutcome, ProtoError> {
                Ok(jd_proto::UploadOutcome { deduped: false, file: json!({"id": 10}) })
            }
            fn download(&self, _u: &str, _f: u64, _o: &mut dyn Write) -> Result<u64, ProtoError> {
                unimplemented!()
            }
        }
        unsafe impl Sync for LosesFirstAnswer {}
        let dir = dir("homekey");
        let api = LosesFirstAnswer { keys: RefCell::new(Vec::new()) };
        let mut actor = RemoteActor::new(&api, 1, "Web", &dir).unwrap();
        actor.step().unwrap();
        actor.step().unwrap();
        let keys = api.keys.borrow().clone();
        assert_eq!(keys.len(), 2);
        assert_eq!(keys[0], keys[1], "the retry carried a new key");
        assert_eq!(actor.home, Some(9));
        let _ = std::fs::remove_dir_all(&dir);
    }
}

/// The web user against a server that keeps state, from reviewer2's review
/// of this actor: names clash, a key repeats its answer, and an answer can be
/// lost after the work was done. What the actor claims has to be what the
/// server holds, and a lost answer must not stop it.
#[cfg(test)]
mod against_a_server_with_state {
    use super::*;
    use std::cell::RefCell;
    use std::collections::BTreeMap;
    use std::io::Write;
    #[derive(Clone)]
    struct F { name: String, folder: Option<i64>, trashed: bool, versions: Vec<(i64, String, u64)> }
    /// A server with state: names clash, keys repeat their answer, and an answer may be lost after the work was done.
    struct Model { files: RefCell<BTreeMap<i64, F>>, folders: RefCell<BTreeMap<i64, String>>, keys: RefCell<BTreeMap<String, Value>>, next: RefCell<i64>, lose: RefCell<Rng>, pct: u64, lost: RefCell<u64>, only_first_upload: RefCell<bool> }
    fn taken() -> ProtoError { ProtoError::Api { status: 422, errortype: "ActionError".into(), message: "already exists here.".into(), data: json!({"reason": "name_taken"}) } }
    fn no(m: &str) -> ProtoError { ProtoError::Api { status: 422, errortype: "ActionError".into(), message: m.into(), data: json!({}) } }
    impl Model {
        fn new(pct: u64) -> Model { Model { files: Default::default(), folders: Default::default(), keys: Default::default(), next: RefCell::new(100), lose: RefCell::new(Rng::new(99)), pct, lost: RefCell::new(0), only_first_upload: RefCell::new(false) } }
        fn id(&self) -> i64 { *self.next.borrow_mut() += 1; *self.next.borrow() }
        fn holder(&self, folder: Option<i64>, name: &str, but: i64) -> bool { self.files.borrow().iter().any(|(i, f)| *i != but && !f.trashed && f.folder == folder && f.name == name) }
        fn loses(&self) -> bool { let l = self.pct > 0 && self.lose.borrow_mut().chance(self.pct as _); if l { *self.lost.borrow_mut() += 1; } l }
        fn truth(&self) -> BTreeMap<String, String> {
            self.files.borrow().values().filter(|f| !f.trashed).map(|f| {
                let p = match f.folder { Some(i) => format!("{}/{}", self.folders.borrow()[&i], f.name), None => f.name.clone() };
                (p, f.versions.last().unwrap().1.clone())
            }).collect()
        }
    }
    impl DriveApi for Model {
        fn action(&self, name: &str, b: Value) -> Result<Value, ProtoError> {
            assert_eq!(name, "drive_versions");
            let files = self.files.borrow();
            let f = files.get(&b["file_id"].as_i64().unwrap()).ok_or_else(|| no("File not found."))?;
            Ok(json!({"versions": f.versions.iter().rev().map(|(i, s, z)| json!({"version_id": i, "content_sha256": s, "size": z})).collect::<Vec<_>>()}))
        }
        fn action_idempotent(&self, name: &str, b: Value, key: &str) -> Result<Value, ProtoError> {
            if let Some(v) = self.keys.borrow().get(key) { return Ok(v.clone()); }
            let answer = if name == "drive_folder_create" {
                let n = b["name"].as_str().unwrap().to_string();
                if self.folders.borrow().values().any(|x| *x == n) { return Err(taken()); }
                let id = self.id(); self.folders.borrow_mut().insert(id, n); json!({"folder": {"id": id}})
            } else {
                let id = b.get("entity_id").or(b.get("file_id")).and_then(Value::as_i64).unwrap();
                let was = self.files.borrow().get(&id).cloned().ok_or_else(|| no("not found"))?;
                let mut f = was.clone();
                match name {
                    "drive_rename" => { f.name = b["name"].as_str().unwrap().into(); if self.holder(f.folder, &f.name, id) { return Err(taken()); } }
                    "drive_move" => { f.folder = b.get("parent_id").and_then(Value::as_i64); if self.holder(f.folder, &f.name, id) { return Err(taken()); } }
                    "drive_trash" => { if f.trashed { return Err(no("already in trash")); } f.trashed = true; }
                    "drive_restore" => { if !f.trashed { return Err(no("not in trash")); } f.trashed = false; }
                    "drive_version_restore" => { let v = f.versions.iter().find(|v| v.0 == b["version_id"].as_i64().unwrap()).cloned().unwrap(); let vid = self.id(); f.versions.push((vid, v.1, v.2)); }
                    other => panic!("{other}"),
                }
                let head = f.versions.last().unwrap().clone();
                self.files.borrow_mut().insert(id, f);
                if name == "drive_restore" { json!({"ok": true}) } else { json!({"ok": true, "file": {"content_sha256": head.1, "size": head.2}}) }
            };
            self.keys.borrow_mut().insert(key.into(), answer.clone());
            if self.loses() { return Err(ProtoError::Transport("connection reset".into())); }
            Ok(answer)
        }
        fn upload(&self, p: &UploadParams, _r: &mut dyn jd_proto::ReadSeek) -> Result<jd_proto::UploadOutcome, ProtoError> {
            let vid = self.id();
            let id = if let Some(id) = p.file_id {
                let mut files = self.files.borrow_mut();
                let f = files.get_mut(&id).unwrap();
                if f.trashed { return Err(no("That file is in the trash.")); }
                f.versions.push((vid, p.sha256.clone(), p.size_bytes)); id
            } else {
                if self.holder(p.folder_id, &p.name, 0) { return Err(taken()); }
                let id = self.id();
                self.files.borrow_mut().insert(id, F { name: p.name.clone(), folder: p.folder_id, trashed: false, versions: vec![(vid, p.sha256.clone(), p.size_bytes)] }); id
            };
            let first = std::mem::take(&mut *self.only_first_upload.borrow_mut());
            if first || self.loses() { return Err(ProtoError::Transport("connection reset".into())); }
            Ok(jd_proto::UploadOutcome { deduped: false, file: json!({"id": id}) })
        }
        fn download(&self, _u: &str, _f: u64, _o: &mut dyn Write) -> Result<u64, ProtoError> { unimplemented!() }
    }
    unsafe impl Sync for Model {}
    fn dir(tag: &str) -> std::path::PathBuf { let d = std::env::temp_dir().join(format!("r2-model-{tag}-{}", std::process::id())); let _ = std::fs::remove_dir_all(&d); std::fs::create_dir_all(&d).unwrap(); d }
    fn ops(records: &[Record]) -> (BTreeMap<String, usize>, usize) {
        let mut m = BTreeMap::new(); let mut failed = 0;
        for r in records { match r { Record::ActorCommit { op, .. } => *m.entry(op.clone()).or_insert(0) += 1, Record::ActorFailed { .. } => failed += 1, _ => {} } }
        (m, failed)
    }
    #[test]
    fn claims_are_the_servers_own_state() {
        for seed in 1..=6u64 {
            let d = dir(&format!("s{seed}")); let api = Model::new(0);
            let mut a = RemoteActor::new(&api, seed, "Web", &d).unwrap();
            for n in 1..=600 { a.step().unwrap(); if n % 60 == 0 {
                let l = crate::journal::last_committed(&crate::journal::read_dir(&d).unwrap());
                let claims: BTreeMap<String, String> = l.iter().map(|(k, c)| (k.clone(), c.sha256.clone())).collect();
                assert_eq!(claims, api.truth(), "seed {seed} step {n}");
            } }
            let _ = std::fs::remove_dir_all(&d);
        }
    }
    #[test]
    fn one_lost_upload_answer() {
        let d = dir("up"); let api = Model::new(0); *api.only_first_upload.borrow_mut() = true;
        let mut a = RemoteActor::new(&api, 1, "Web", &d).unwrap();
        for _ in 0..200 { a.step().unwrap(); }
        // The lost one costs its own step and no other: the next upload asks
        // for a name the server has not given out.
        let (m, failed) = ops(&crate::journal::read_dir(&d).unwrap());
        let _ = std::fs::remove_dir_all(&d);
        assert_eq!(failed, 1, "{m:?}");
        assert!(m.get("write").copied().unwrap_or(0) >= 3, "{m:?}");
    }
    #[test]
    fn answers_lost_now_and_then() {
        for seed in 1..=4u64 {
            let d = dir(&format!("l{seed}")); let api = Model::new(2);
            let mut a = RemoteActor::new(&api, seed, "Web", &d).unwrap();
            for _ in 0..600 { a.step().unwrap(); }
            let r = crate::journal::read_dir(&d).unwrap();
            let held: std::collections::BTreeSet<String> = api.files.borrow().values().flat_map(|f| f.versions.iter().map(|v| v.1.clone())).collect();
            let l = crate::journal::last_committed(&r);
            let nowhere = l.values().filter(|c| !held.contains(&c.sha256)).count();
            let (m, failed) = ops(&r);
            let _ = std::fs::remove_dir_all(&d);
            assert_eq!(nowhere, 0, "seed {seed}: a claim names content the server never held");
            // About one answer in fifty lost costs a handful of steps each, not
            // the rest of the campaign.
            assert!(failed < 60, "seed {seed}: {failed} of 600 steps failed, {} answers lost: {m:?}", api.lost.borrow());
        }
    }
}
