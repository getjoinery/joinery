//! The executor, run against the simulated world.
//!
//! These are not unit tests of helper functions. Each one builds a computer,
//! hands the real `jd-core` executor a real plan, and lets it move bytes over a
//! network that may lose the answer, onto a disk that may fill up. What is
//! asserted afterwards is what a user would care about: is the file there, is
//! it the right file, and is there exactly one of it.

use jd_core::execute::{journal, recover, run_queued, ExecEnv, OpOutcome};
use jd_core::model::{ContentId, EntityId, Entry, LocalStatus, Placement};
use jd_core::order::{plan, PlanItem};
use jd_core::reconcile::Action;
use jd_core::store::OpState;
use jd_sim::engine::{env, Device};
use jd_sim::{sha256_hex, MockServer, NetFaults, SimClock};

// ---------------------------------------------------------------------------
// The rule, enforced mechanically
// ---------------------------------------------------------------------------

/// Only an operation that heard from the server may say where the server has it.
///
/// `entry.remote` is the server's side of the record and `synced_placement` is
/// this computer's. Four separate defects came from one operation writing the
/// other's field, and each looked the same from outside: the two sides agree,
/// reconcile plans nothing for an entry that agrees, and the file sits in the
/// wrong place with no error, no queued work and nothing to look at. The change
/// that would have said otherwise is behind the cursor by then.
///
/// Reviewing for it does not work -- `move_remote` carried the guard the other
/// three lacked, with a comment recording what the rig went through to earn it,
/// and the shape still got copied wrong three times. So the file is read here
/// instead, and a new writer of the field has to come and argue with this list.
///
/// Whole-field assignments only. The by-part writes in `apply_export` and the
/// encrypted-name fixup fold a server export into the entry, which is the one
/// thing that is always entitled to.
#[test]
fn only_an_answer_from_the_server_may_say_where_the_server_has_it() {
    const SOURCE: &str = include_str!("../../jd-core/src/execute.rs");
    // Every one of these takes its placement from a server response in the same
    // breath: the folder the server just created, or a stat of where the thing
    // actually ended up. None of them takes it from the plan.
    const MAY_WRITE: [&str; 2] = ["create_remote_folder", "move_remote"];

    let mut enclosing = "<none>";
    let mut offenders = Vec::new();
    for (n, line) in SOURCE.lines().enumerate() {
        if let Some(rest) = line.strip_prefix("fn ") {
            enclosing = rest.split(['(', '<']).next().unwrap_or("<none>");
        }
        let code = line.split("//").next().unwrap_or("");
        if code.contains("entry.remote = ") && !MAY_WRITE.contains(&enclosing) {
            offenders.push(format!("{} (execute.rs:{})", enclosing, n + 1));
        }
    }
    assert!(
        offenders.is_empty(),
        "these write where the SERVER has the entry, without having asked it: {offenders:?}. \
         An operation that only touched this disk records synced_placement and leaves the \
         disagreement that plans the next pass. If one of these really did hear from the \
         server, add it to MAY_WRITE and say so at the callsite."
    );
}

// ---------------------------------------------------------------------------
// Fixtures
// ---------------------------------------------------------------------------

fn world() -> (SimClock, MockServer, Device) {
    let clock = SimClock::new();
    let server = MockServer::new(clock.clone());
    let device = Device::new("laptop", &server, clock.clone(), 7);
    (clock, server, device)
}

/// An entry that has never synced — the state a locally created file is in.
fn fresh(id: EntityId, parent: Option<i64>, name: &str, status: LocalStatus) -> Entry {
    Entry {
        id,
        remote: Placement {
            parent,
            name: name.into(),
        },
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
        local_name: None,
        status,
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

/// Journal one action and run it, returning what the pass did.
fn do_one(device: &Device, entity: EntityId, action: Action) -> jd_core::ExecReport {
    let items = vec![PlanItem::new(entity, action, 0)];
    let p = plan(items, &jd_vfs::Personality::linux(), &jd_core::order::FolderParents::default());
    {
        let mut keys = device.key_source();
        journal(&device.store, &p, &mut keys).expect("journal");
    }
    let now = device.now();
    let e: ExecEnv = env(device, &now);
    run_queued(&e).expect("run")
}

// ---------------------------------------------------------------------------
// The ordinary paths
// ---------------------------------------------------------------------------

#[test]
fn an_upload_lands_and_records_what_the_two_sides_now_agree_on() {
    let (_clock, server, device) = world();
    let body = b"the quick brown fox jumps";
    device.fs.user_write("notes.txt", body);

    let id = EntityId::file(device.store.next_provisional_id().unwrap());
    device
        .store
        .put_entry(&fresh(id, None, "notes.txt", LocalStatus::PendingUpload))
        .unwrap();

    let report = do_one(
        &device,
        id,
        Action::UploadAsNew {
            placement: Placement {
                parent: None,
                name: "notes.txt".into(),
            },
        },
    );
    assert_eq!(report.done, 1, "the upload should have completed");

    // The server has it.
    assert_eq!(server.blob(&sha256_hex(body)).unwrap(), body);
    assert_eq!(server.live_counts(), (0, 1));

    // And the entry has a real id now, with the agreement written down. Without
    // that last part the file would upload again every round forever.
    let entries = device.store.children_of(None).unwrap();
    assert_eq!(entries.len(), 1);
    let entry = &entries[0];
    assert!(!entry.id.is_provisional(), "the server named it");
    assert_eq!(entry.status, LocalStatus::Synced);
    assert_eq!(
        entry.synced_content.as_ref().map(|c| c.sha256.as_str()),
        Some(sha256_hex(body).as_str())
    );
    assert!(entry.synced_fingerprint.is_some());
}

#[test]
fn a_download_materializes_the_file_and_verifies_what_arrived() {
    let (_clock, server, device) = world();
    let body = b"a body that spans several chunks of three";
    let file_id = server.seed_file(None, "report.txt", body);

    let id = EntityId::file(file_id);
    let mut entry = fresh(id, None, "report.txt", LocalStatus::PendingDownload);
    entry.remote_content = Some(ContentId {
        sha256: sha256_hex(body),
        size: body.len() as u64,
    });
    device.store.put_entry(&entry).unwrap();

    let report = do_one(&device, id, Action::Download);
    assert_eq!(report.done, 1);
    assert_eq!(device.fs.peek("report.txt").unwrap(), body);

    let after = device.store.get_entry(id).unwrap().unwrap();
    assert_eq!(after.status, LocalStatus::Synced);
    assert_eq!(
        after.synced_content.as_ref().map(|c| c.sha256.as_str()),
        Some(sha256_hex(body).as_str())
    );
}

#[test]
fn a_folder_created_here_gets_a_real_id_and_its_children_come_with_it() {
    // The moment a locally created folder becomes real is the moment its
    // children could be orphaned — parented to an id nothing recognizes. This
    // is the test that says they are not.
    let (_clock, server, device) = world();
    let folder = EntityId::folder(device.store.next_provisional_id().unwrap());
    device
        .store
        .put_entry(&fresh(folder, None, "Docs", LocalStatus::PendingUpload))
        .unwrap();

    let child = EntityId::file(device.store.next_provisional_id().unwrap());
    device
        .store
        .put_entry(&fresh(
            child,
            Some(folder.server_id),
            "inside.txt",
            LocalStatus::PendingUpload,
        ))
        .unwrap();

    let report = do_one(
        &device,
        folder,
        Action::CreateRemoteFolder {
            placement: Placement {
                parent: None,
                name: "Docs".into(),
            },
        },
    );
    assert_eq!(report.done, 1);
    assert_eq!(server.live_counts(), (1, 0));

    let roots = device.store.children_of(None).unwrap();
    assert_eq!(roots.len(), 1);
    let real = roots[0].id;
    assert!(!real.is_provisional());

    let kids = device.store.children_of(Some(real.server_id)).unwrap();
    assert_eq!(kids.len(), 1, "the child followed its folder");
    assert_eq!(kids[0].remote.name, "inside.txt");
}

#[test]
fn a_local_delete_goes_to_the_trash_not_to_oblivion() {
    let (_clock, _server, device) = world();
    device.fs.user_write("old.txt", b"still wanted, maybe");
    let id = EntityId::file(1);
    // Agreed on, as every file a plan trashes is (`Entry::is_established`):
    // the trash takes only the file both sides agreed on.
    let mut entry = fresh(id, None, "old.txt", LocalStatus::Synced);
    entry.synced_content = Some(ContentId {
        sha256: jd_sim::sha256_hex(b"still wanted, maybe"),
        size: 19,
    });
    entry.synced_placement = Some(entry.remote.clone());
    device.store.put_entry(&entry).unwrap();

    let report = do_one(&device, id, Action::TrashLocal);
    assert_eq!(report.done, 1);
    assert!(device.fs.peek("old.txt").is_none(), "gone from the tree");
    let trashed = device.fs.trashed();
    assert_eq!(trashed.len(), 1, "and recoverable, because a delete the");
    assert_eq!(trashed[0].0, "old.txt");
    assert_eq!(
        trashed[0].1.as_deref(),
        Some(&b"still wanted, maybe"[..]),
        "the bytes are still there, not just the name"
    );
    assert!(device.store.get_entry(id).unwrap().is_none());
}

/// Where the disk cannot say which file is a record's own, a local trash
/// takes only the file both sides agreed on: another file at its path -- a
/// swap put it there -- stays, and so does the record, for the next scan
/// (kill2 75129; `specs/drive_file_ownership.md`).
#[test]
fn a_local_trash_takes_only_the_file_it_agreed_on() {
    let (_clock, _server, device) = world();
    device.fs.user_write("old.txt", b"another file, swapped onto this path");
    let id = EntityId::file(1);
    let mut entry = fresh(id, None, "old.txt", LocalStatus::Synced);
    entry.synced_content = Some(ContentId {
        sha256: jd_sim::sha256_hex(b"the file the server deleted"),
        size: 27,
    });
    entry.synced_placement = Some(entry.remote.clone());
    device.store.put_entry(&entry).unwrap();

    let report = do_one(&device, id, Action::TrashLocal);
    assert_eq!(report.overtaken, 1, "{report:?}");
    assert_eq!(device.fs.peek("old.txt").as_deref(), Some(&b"another file, swapped onto this path"[..]));
    assert!(device.fs.trashed().is_empty(), "{:?}", device.fs.trashed());
    assert!(device.store.get_entry(id).unwrap().is_some(), "the record waits for the next scan");
}

// ---------------------------------------------------------------------------
// The awkward paths
// ---------------------------------------------------------------------------

#[test]
fn a_server_that_keeps_ending_early_is_resumed_until_the_file_is_whole() {
    // Every response is cut short and says nothing about it. Resuming from the
    // bytes that actually landed — rather than from what a header claimed —
    // means this still finishes, and finishes correct.
    let (_clock, server, device) = world();
    let body = b"twenty-four bytes exactly";
    let file_id = server.seed_file(None, "big.bin", body);
    device.net.set_faults(NetFaults {
        truncate_download: 1000,
        ..NetFaults::none()
    });

    let id = EntityId::file(file_id);
    device
        .store
        .put_entry(&fresh(id, None, "big.bin", LocalStatus::PendingDownload))
        .unwrap();

    let report = do_one(&device, id, Action::Download);
    assert_eq!(report.done, 1);
    assert_eq!(device.fs.peek("big.bin").unwrap(), body);
    assert!(
        device.net.stats().truncated_downloads > 1,
        "the test is worthless unless the truncation actually happened"
    );
}

#[test]
fn a_download_that_dies_partway_leaves_nothing_visible_and_nothing_behind() {
    // The transfer stops for good in the middle. Two things must hold: no half
    // a file where a whole one belongs, and no abandoned spool quietly filling
    // the user's disk.
    let (clock, server, device) = world();
    let body = b"a file that will not arrive today";
    let file_id = server.seed_file(None, "doomed.bin", body);

    let id = EntityId::file(file_id);
    device
        .store
        .put_entry(&fresh(id, None, "doomed.bin", LocalStatus::PendingDownload))
        .unwrap();

    device.net.set_faults(NetFaults {
        drop_before: 1000,
        ..NetFaults::none()
    });
    let report = do_one(&device, id, Action::Download);
    assert_eq!(report.retrying, 1, "it should be waiting to try again");
    assert!(device.fs.peek("doomed.bin").is_none());
    assert_eq!(device.fs.spool_count(), 0);

    // And it recovers on its own once the network stops misbehaving.
    device.net.set_faults(NetFaults::none());
    clock.advance_secs(30 * 60);
    let now = device.now();
    let e = env(&device, &now);
    assert_eq!(run_queued(&e).unwrap().done, 1);
    assert_eq!(device.fs.peek("doomed.bin").unwrap(), body);
}

#[test]
fn a_download_onto_a_file_that_changed_underneath_is_refused() {
    // The decision to download was made against a local file that has since
    // been edited. Writing over it would destroy work nobody has seen.
    let (_clock, server, device) = world();
    let body = b"the server version";
    let file_id = server.seed_file(None, "shared.txt", body);

    device.fs.user_write("shared.txt", b"the old local version");
    let stale = device
        .fs
        .fingerprint_at("shared.txt")
        .expect("a fingerprint");

    let id = EntityId::file(file_id);
    let mut entry = fresh(id, None, "shared.txt", LocalStatus::PendingDownload);
    entry.synced_fingerprint = Some(stale);
    device.store.put_entry(&entry).unwrap();

    // Somebody saves the file while the round is being planned.
    device
        .fs
        .user_write("shared.txt", b"edited while we were not looking");

    let report = do_one(&device, id, Action::Download);
    assert_eq!(report.overtaken, 1);
    assert_eq!(
        device.fs.peek("shared.txt").unwrap(),
        b"edited while we were not looking",
        "the local edit survived"
    );
    // Nothing is raised here. What the user needs to hear about is the conflict
    // this ran into, and that speaks for itself in its own words — see
    // a_conflict_is_reported_by_the_conflict_and_not_by_the_download_that_hit_it.
    let issues = device.store.open_issues().unwrap();
    assert!(
        issues.is_empty(),
        "the refused download is not the story: {issues:?}"
    );
}

#[test]
fn a_lost_answer_to_a_folder_create_does_not_make_two_folders() {
    // The one that the whole journal exists for. The server made the folder;
    // the answer never came back; the client cannot tell that from "it never
    // arrived" and has no choice but to try again.
    let (clock, server, device) = world();
    let id = EntityId::folder(device.store.next_provisional_id().unwrap());
    device
        .store
        .put_entry(&fresh(id, None, "Docs", LocalStatus::PendingUpload))
        .unwrap();
    device.net.set_faults(NetFaults {
        drop_after: 1000,
        ..NetFaults::none()
    });

    let report = do_one(
        &device,
        id,
        Action::CreateRemoteFolder {
            placement: Placement {
                parent: None,
                name: "Docs".into(),
            },
        },
    );
    assert_eq!(report.retrying, 1);
    assert_eq!(server.live_counts(), (1, 0), "the server did it anyway");

    // Retry under the original key.
    device.net.set_faults(NetFaults::none());
    clock.advance_secs(30 * 60);
    let now = device.now();
    let e = env(&device, &now);
    assert_eq!(run_queued(&e).unwrap().done, 1);
    assert_eq!(
        server.live_counts(),
        (1, 0),
        "still exactly one folder, not two"
    );
}

#[test]
fn a_lost_answer_to_an_upload_does_not_make_two_files() {
    let (clock, server, device) = world();
    let body = b"content that only wants to exist once";
    device.fs.user_write("once.txt", body);
    let id = EntityId::file(device.store.next_provisional_id().unwrap());
    device
        .store
        .put_entry(&fresh(id, None, "once.txt", LocalStatus::PendingUpload))
        .unwrap();

    // Lose the answer to the completion call specifically: the bytes are up,
    // the file exists, and the client is none the wiser.
    device.net.set_faults(NetFaults {
        drop_after: 1000,
        ..NetFaults::none()
    });
    let report = do_one(
        &device,
        id,
        Action::UploadAsNew {
            placement: Placement {
                parent: None,
                name: "once.txt".into(),
            },
        },
    );
    assert_eq!(report.retrying, 1);

    device.net.set_faults(NetFaults::none());
    clock.advance_secs(30 * 60);
    let now = device.now();
    let e = env(&device, &now);
    assert_eq!(run_queued(&e).unwrap().done, 1);
    assert_eq!(
        server.live_counts(),
        (0, 1),
        "one file, however many times the answer was lost"
    );
}

#[test]
fn an_upload_retried_after_the_file_changed_is_not_refused_over_its_key() {
    // The window the rig kept finding, and it needs both halves.
    //
    // First the bytes go up, the server takes the completion, and only the
    // answer is lost. Then -- because a person is still working -- the file
    // changes again before the retry runs. The retry therefore uploads
    // different content, so the server cannot recognise it as the same upload
    // and short-circuit; it opens a new upload and is issued a new token.
    //
    // That completion is a genuinely different request. A key written down
    // before the first attempt now names two of them, and the platform refuses
    // that ahead of every other branch -- including the takeover of an
    // abandoned original -- so it fails the same way forever. On the rig this
    // was upload_version sitting at ten attempts while the file never arrived.
    let (clock, _server, device) = world();
    device.fs.user_write("once.txt", b"the first thing that was written");
    let id = EntityId::file(device.store.next_provisional_id().unwrap());
    device
        .store
        .put_entry(&fresh(id, None, "once.txt", LocalStatus::PendingUpload))
        .unwrap();

    // Only the completion answer, so the attempt reaches the end before it is
    // cut. A blanket drop rate loses the init instead and never gets here.
    device.net.set_faults(NetFaults {
        lose_answer_to: Some("drive_upload_complete".into()),
        ..NetFaults::none()
    });

    let report = do_one(
        &device,
        id,
        Action::UploadAsNew {
            placement: Placement {
                parent: None,
                name: "once.txt".into(),
            },
        },
    );
    assert_eq!(report.retrying, 1, "a lost answer is a retry, not a failure");

    // The user carries on typing. This is what stops the retry being waved
    // through by dedup, and it is the ordinary case rather than a corner.
    device
        .fs
        .user_write("once.txt", b"and then it was edited again, at length");

    clock.advance_secs(30 * 60);
    let now = device.now();
    let e = env(&device, &now);
    run_queued(&e).unwrap();

    for op in device.store.queued_ops().unwrap() {
        let err = op.last_error.clone().unwrap_or_default();
        assert!(
            !err.contains("Idempotency-Key"),
            "the completion was refused over its key, which no retry can ever \
             get past: {err}"
        );
    }
}

#[test]
fn a_move_into_a_folder_the_server_has_never_heard_of_waits_instead_of_asking() {
    // A provisional id is a local placeholder. It names nothing the server can
    // look up, so a move that sends one as a destination cannot land -- and the
    // file stays where it was. The rename that follows then asks for a name in
    // the OLD folder, where the old neighbours are still sitting, and that
    // comes back `name_taken`: the one refusal this client waits on forever,
    // because waiting is right when a sibling is genuinely on its way and this
    // sibling never was.
    //
    // Uploading and creating a folder both already check this. Moving did not.
    // On the rig it was three move_remote ops at sixteen, fifteen and ten
    // attempts, each with a negative destination parent, holding two devices
    // apart for every remaining cycle of the campaign.
    let (_clock, server, device) = world();
    let folder = server.seed_folder(None, "Projects");
    let file_id = server.seed_file(Some(folder), "doc-8.txt", b"the one being moved");
    let id = EntityId::file(file_id);
    device
        .store
        .put_entry(&fresh(
            id,
            Some(folder),
            "doc-8.txt",
            LocalStatus::Synced,
        ))
        .unwrap();

    // The neighbour that makes a degenerate move fail as `name_taken` rather
    // than fail quietly -- exactly the collision the rig kept landing on.
    server.seed_file(Some(folder), "doc-8 (copy).txt", b"the neighbour");

    // Created here a moment ago, and not yet on the server.
    let destination = EntityId::folder(device.store.next_provisional_id().unwrap());
    device
        .store
        .put_entry(&fresh(
            destination,
            None,
            "Projects (2)",
            LocalStatus::PendingUpload,
        ))
        .unwrap();

    let report = do_one(
        &device,
        id,
        Action::ApplyLocalMove {
            to: Placement {
                parent: Some(destination.server_id),
                name: "doc-8.txt".into(),
            },
        },
    );

    assert_eq!(report.done, 0, "there is nowhere on the server to move it to");
    assert_eq!((report.waiting, report.retrying), (1, 0), "the folder is coming; this waits for it, and a wait is not a failure");

    let queued = device.store.queued_ops().unwrap();
    assert_eq!(queued.len(), 1);
    let err = queued[0].last_error.clone().unwrap_or_default();
    assert!(
        !err.contains("already using that name"),
        "it asked anyway and got stuck on a name no arriving sibling can free: {err}"
    );
    assert!(
        err.contains("not on the server yet"),
        "it should be waiting on the folder, not on something else: {err}"
    );
}

#[test]
fn a_park_in_a_folder_the_server_has_never_heard_of_asks_the_server_nothing() {
    // A park moves a record to a new name within the folder it stands in now,
    // read from the record. With that folder still waiting to be made, the
    // park waits for it; with the folder gone, it stands down. Either way the
    // local placeholder id is never sent as a real one.
    for folder_still_coming in [true, false] {
        let (_clock, server, device) = world();
        let file_id = server.seed_file(None, "doc-9.txt", b"the one being parked");
        let id = EntityId::file(file_id);
        let folder = EntityId::folder(device.store.next_provisional_id().unwrap());
        device.store.put_entry(&fresh(id, Some(folder.server_id), "doc-9.txt", LocalStatus::Synced)).unwrap();
        if folder_still_coming {
            device.store.put_entry(&fresh(folder, None, "Projects (2)", LocalStatus::PendingUpload)).unwrap();
        }
        device
            .store
            .queue_op("park_remote", id, &serde_json::json!({ "name": "doc-9 (parked).txt" }).to_string(), "key-park")
            .unwrap();
        let calls = device.net.stats().calls;
        let now = device.now();
        let report = run_queued(&env(&device, &now)).unwrap();
        assert_eq!(device.net.stats().calls, calls, "coming={folder_still_coming}: it asked the server: {report:?}");
        if folder_still_coming {
            assert_eq!((report.waiting, report.overtaken), (1, 0), "{report:?}");
        } else {
            assert_eq!((report.waiting, report.overtaken), (0, 1), "{report:?}");
        }
    }
}

#[test]
fn a_move_into_a_provisional_folder_that_no_longer_exists_is_replanned_not_awaited() {
    // The other half. A provisional id is local and is never reissued, so once
    // the entry holding it is gone -- the folder took a real id, or was folded
    // into one that already had it -- nothing will ever answer to it again.
    // Waiting is then waiting forever, and the honest move is to drop the plan
    // and let the next scan write a new one from what is really there.
    //
    // The rig had five of these across two devices at up to nineteen attempts,
    // every one naming a provisional parent with no entry left behind it.
    let (_clock, server, device) = world();
    let folder = server.seed_folder(None, "Projects");
    let file_id = server.seed_file(Some(folder), "doc-7.txt", b"still wanted");
    let id = EntityId::file(file_id);
    device
        .store
        .put_entry(&fresh(id, Some(folder), "doc-7.txt", LocalStatus::Synced))
        .unwrap();

    // A provisional id that nothing is tracking: no entry is ever put for it.
    let vanished = device.store.next_provisional_id().unwrap();

    let report = do_one(
        &device,
        id,
        Action::ApplyLocalMove {
            to: Placement {
                parent: Some(vanished),
                name: "doc-7.txt".into(),
            },
        },
    );

    assert_eq!(report.done, 0, "there was nowhere to put it");
    assert_eq!(
        report.retrying, 0,
        "waiting on an id that can never come back is waiting forever"
    );
    assert!(
        device.store.queued_ops().unwrap().is_empty(),
        "the stale plan is dropped so the next scan can write a real one"
    );
}

#[test]
fn an_interrupted_remote_move_the_server_already_did_leaves_one_file_named_right() {
    // The crash window. The op is in flight, the machine dies, and the journal
    // cannot say whether the server got it.
    //
    // Recovery does not ask -- it puts the op back on the queue and lets it
    // find out, because running it is the only thing that also writes down what
    // happened. What has to hold is the outcome: one file, under the name the
    // move asked for, with the record agreeing.
    let (_clock, server, device) = world();
    let file_id = server.seed_file(None, "a.txt", b"unchanged");
    let id = EntityId::file(file_id);
    device
        .store
        .put_entry(&fresh(id, None, "a.txt", LocalStatus::Synced))
        .unwrap();

    // The move landed on the server...
    server
        .action(
            "drive_rename",
            &serde_json::json!({ "entity_type": "file", "entity_id": file_id, "name": "b.txt" }),
        )
        .unwrap();

    // ...and the local record of it did not get written before the crash.
    let op_id = device
        .store
        .queue_op(
            "move_remote",
            id,
            &serde_json::json!({ "parent": null, "name": "b.txt" }).to_string(),
            "key-move-1",
        )
        .unwrap();
    device.store.set_op_state(op_id, OpState::InFlight).unwrap();

    let now = device.now();
    let e = env(&device, &now);
    assert_eq!(recover(&e).unwrap().retrying, 1, "it goes back on the queue");
    assert_eq!(run_queued(&e).unwrap().done, 1);

    assert_eq!(
        device.store.get_entry(id).unwrap().unwrap().remote.name,
        "b.txt"
    );
    let names: Vec<String> = jd_sim::scenario::server_tree(&server)
        .into_iter()
        .map(|(p, _)| p)
        .collect();
    assert_eq!(names, vec!["b.txt".to_string()], "and only one of it");
}

#[test]
fn an_interrupted_op_that_did_not_land_goes_back_in_the_queue() {
    let (_clock, server, device) = world();
    let file_id = server.seed_file(None, "a.txt", b"unchanged");
    let id = EntityId::file(file_id);
    device
        .store
        .put_entry(&fresh(id, None, "a.txt", LocalStatus::Synced))
        .unwrap();

    let op_id = device
        .store
        .queue_op(
            "move_remote",
            id,
            &serde_json::json!({ "parent": null, "name": "b.txt" }).to_string(),
            "key-move-2",
        )
        .unwrap();
    device.store.set_op_state(op_id, OpState::InFlight).unwrap();

    let now = device.now();
    let e = env(&device, &now);
    assert_eq!(recover(&e).unwrap().retrying, 1);

    // And running the queue finishes it, under the key it was written with.
    assert_eq!(run_queued(&e).unwrap().done, 1);
    assert_eq!(
        device.store.get_entry(id).unwrap().unwrap().remote.name,
        "b.txt"
    );
}

#[test]
fn an_op_whose_premise_is_gone_is_dropped_rather_than_retried_forever() {
    // The file was deleted while the op sat in the queue. Retrying it until the
    // heat death of the universe would leave the client permanently busy and
    // permanently useless.
    let (_clock, _server, device) = world();
    let id = EntityId::file(device.store.next_provisional_id().unwrap());
    device
        .store
        .put_entry(&fresh(id, None, "vanished.txt", LocalStatus::PendingUpload))
        .unwrap();

    let report = do_one(
        &device,
        id,
        Action::UploadAsNew {
            placement: Placement {
                parent: None,
                name: "vanished.txt".into(),
            },
        },
    );
    assert_eq!(report.overtaken, 1);
    assert!(
        device.store.queued_ops().unwrap().is_empty(),
        "the intent is dropped, not left to spin"
    );
    assert!(
        device.store.open_issues().unwrap().is_empty(),
        "deleting a file before it uploaded is an ordinary thing to do"
    );
}

#[test]
fn an_expired_link_is_re_minted_and_the_download_still_completes() {
    // A signed link is short-lived on purpose. A large file can outlive one,
    // and the right answer is a fresh link, not a failed download.
    let (_clock, server, device) = world();
    let body = b"long enough to matter";
    let file_id = server.seed_file(None, "long.bin", body);

    let id = EntityId::file(file_id);
    device
        .store
        .put_entry(&fresh(id, None, "long.bin", LocalStatus::PendingDownload))
        .unwrap();

    // Every link minted before this instant is dead.
    server.expire_signed_urls();

    let report = do_one(&device, id, Action::Download);
    assert_eq!(report.done, 1, "a stale link is not a failure");
    assert_eq!(device.fs.peek("long.bin").unwrap(), body);
}

#[test]
fn the_whole_matrix_at_once_still_ends_with_the_right_bytes() {
    // Everything wrong at the same time. What is being asserted is not that no
    // attempt failed — most will — but that no attempt produced a wrong file,
    // and that persistence gets there in the end.
    let (clock, server, device) = world();
    let body = b"survives everything the network can do to it";
    let file_id = server.seed_file(None, "hardy.txt", body);
    device.net.set_faults(NetFaults::chaos());

    let id = EntityId::file(file_id);
    device
        .store
        .put_entry(&fresh(id, None, "hardy.txt", LocalStatus::PendingDownload))
        .unwrap();
    do_one(&device, id, Action::Download);

    let now = device.now();
    let e = env(&device, &now);
    for _ in 0..40 {
        clock.advance_secs(30 * 60);
        if run_queued(&e).unwrap().done > 0 {
            break;
        }
        // Whatever partial state each attempt left, none of it is visible.
        assert!(
            device
                .fs
                .peek("hardy.txt")
                .map(|b| b == body)
                .unwrap_or(true),
            "a file that exists is always the whole, correct file"
        );
    }
    assert_eq!(
        device.fs.peek("hardy.txt").unwrap(),
        body,
        "and it does eventually get there"
    );
    assert_eq!(server.live_counts(), (0, 1));
}

#[test]
fn an_abandoned_download_leaves_no_spool_behind() {
    let (_clock, server, device) = world();
    server.seed_file(None, "gone.txt", b"here for now");
    let id = EntityId::file(999);
    device
        .store
        .put_entry(&fresh(id, None, "gone.txt", LocalStatus::PendingDownload))
        .unwrap();

    let report = do_one(&device, id, Action::Download);
    assert_eq!(report.overtaken, 1, "the server never had file 999");
    assert_eq!(
        device.fs.spool_count(),
        0,
        "an abandoned transfer leaves nothing on the disk"
    );
}

#[test]
fn an_outcome_is_one_of_three_things_and_never_a_silent_success() {
    // A shape test, deliberately. Every op ends as done, withdrawn or retrying,
    // and the report has to account for each one — an op that finished without
    // being counted is an op nobody will ever look at again.
    let (_clock, server, device) = world();
    let a = EntityId::file(server.seed_file(None, "a.txt", b"aaa"));
    device
        .store
        .put_entry(&fresh(a, None, "a.txt", LocalStatus::PendingDownload))
        .unwrap();
    let report = do_one(&device, a, Action::Download);
    assert_eq!(report.attempted(), 1);
    assert_eq!(report.done + report.withdrawn + report.retrying, 1);
    assert!(matches!(
        OpOutcome::Done,
        OpOutcome::Done | OpOutcome::Withdrawn(_) | OpOutcome::Retry(_)
    ));
}

#[test]
fn a_name_held_by_something_we_already_know_about_is_not_waited_on() {
    // `name_taken` earns a wait only for a name something THIS device is
    // renaming away. Here the occupant is already in the store, live and
    // settled, and nothing is on its way: waiting is forever, and forever
    // costs a device that never reports itself settled. The rig had these at
    // four hundred attempts apiece. And dropping the op for the next pass to
    // choose again chose the same thing from the same disk, for ever. So the
    // move takes the answer the create and the upload give: it lands beside
    // the occupant under a conflict name, and says so.
    let (_clock, server, device) = world();
    let mover = EntityId::file(server.seed_file(None, "draft.txt", b"the one being renamed"));
    let occupant = EntityId::file(server.seed_file(None, "final.txt", b"already here"));
    for (id, name) in [(mover, "draft.txt"), (occupant, "final.txt")] {
        device
            .store
            .put_entry(&fresh(id, None, name, LocalStatus::Synced))
            .unwrap();
    }

    let report = do_one(
        &device,
        mover,
        Action::ApplyLocalMove {
            to: Placement {
                parent: None,
                name: "final.txt".into(),
            },
        },
    );

    assert_eq!(report.retrying, 0, "it has to stop, not wait forever");
    assert_eq!(report.done, 1, "it lands beside the occupant: {report:?}");
    assert!(
        device.store.queued_ops().unwrap().is_empty(),
        "nothing is left waiting on a name that never comes free"
    );
    let tree = server.tree();
    assert!(tree.contains_key("final.txt"), "the occupant was touched: {tree:?}");
    let landed = tree.keys().find(|p| p.starts_with("final (conflicted copy")).cloned();
    assert!(landed.is_some(), "the mover did not land beside the occupant: {tree:?}");
    let moved = device.store.get_entry(mover).unwrap().unwrap();
    assert_eq!(Some(&moved.remote.name), landed.as_ref(), "the record does not say where the server has it");
    let issues = device.store.open_issues().unwrap();
    assert!(
        issues.iter().any(|i| i.kind == "kept_aside" && i.detail.contains("final.txt was already taken on the server")),
        "the user was not told: {issues:?}"
    );
    assert!(issues.iter().all(|i| i.kind != "withdrawn"), "there is nothing here for a person to decide");
}

#[test]
fn a_folder_the_server_says_is_in_its_trash_is_recorded_as_deleted() {
    // The refusal carries a fact: a folder this device still believes in is in
    // the server's trash. Calling the operation overtaken and throwing the fact
    // away leaves the belief standing, so the next pass plans the same work
    // into the same folder and hears the same refusal — resolved only if and
    // when the delete turns up on the change feed, and unbounded until it does.
    //
    // On the rig it did not: a folder made here and deleted from the other
    // machine held a file at three hundred and forty-seven attempts, and the
    // device never went quiet.
    let (_clock, server, device) = world();
    let folder = server.seed_folder(None, "Projects");
    device
        .store
        .put_entry(&fresh(
            EntityId::folder(folder),
            None,
            "Projects",
            LocalStatus::Synced,
        ))
        .unwrap();
    server
        .action(
            "drive_trash",
            &serde_json::json!({ "entity_type": "folder", "entity_id": folder }),
        )
        .expect("trash");

    // Something of ours was still on its way into it.
    let child = EntityId::folder(device.store.next_provisional_id().unwrap());
    device
        .store
        .put_entry(&fresh(
            child,
            Some(folder),
            "Drafts",
            LocalStatus::PendingUpload,
        ))
        .unwrap();
    device.fs.user_mkdir("Projects/Drafts");

    let report = do_one(
        &device,
        child,
        Action::CreateRemoteFolder {
            placement: Placement {
                parent: Some(folder),
                name: "Drafts".into(),
            },
        },
    );

    assert_eq!(report.overtaken, 1, "somebody else's delete got there first");
    assert!(
        device
            .store
            .get_entry(EntityId::folder(folder))
            .unwrap()
            .expect("the folder record is still there")
            .remote_deleted,
        "the server just said this folder is in its trash; believing it is what \
         starts the delete being handled instead of planned around forever"
    );
}

#[test]
fn a_move_with_nowhere_to_move_from_forgets_where_it_thought_the_file_was() {
    // The server moved a file into a folder this device has. Applying that move
    // means renaming the local file — but the record of where it sits here
    // hangs off a folder the store no longer has, so no path can be built for
    // it. Not on this attempt and not on any later one: nothing is going to put
    // that folder back.
    //
    // Reporting the move overtaken and leaving the record alone made that
    // permanent. The next pass read the same unusable placement, planned the
    // same move, and got the same answer — no error, no queued work, nothing to
    // show for it, and a device that never went quiet again.
    let (_clock, server, device) = world();
    let destination = server.seed_folder(None, "Sorted");
    let file = server.seed_file(Some(destination), "receipt.pdf", b"a receipt");
    device
        .store
        .put_entry(&fresh(
            EntityId::folder(destination),
            None,
            "Sorted",
            LocalStatus::Synced,
        ))
        .unwrap();

    // Synced under folder 4242, which is not in the store at all.
    let id = EntityId::file(file);
    let mut entry = fresh(id, Some(destination), "receipt.pdf", LocalStatus::Synced);
    entry.synced_placement = Some(Placement {
        parent: Some(4242),
        name: "receipt.pdf".into(),
    });
    entry.synced_content = Some(jd_core::model::ContentId {
        sha256: "whatever-we-last-agreed".into(),
        size: 9,
    });
    device.store.put_entry(&entry).unwrap();

    let report = do_one(
        &device,
        id,
        Action::ApplyRemoteMove {
            to: Placement {
                parent: Some(destination),
                name: "receipt.pdf".into(),
            },
            agree_at: None,
        },
    );

    assert_eq!(report.overtaken, 1);
    let after = device.store.get_entry(id).unwrap().expect("still tracked");
    assert!(
        after.synced_placement.is_none() && after.synced_content.is_none(),
        "the whole agreement has to go, not half of it: an entry still holding \
         a content agreement reads as established, and an established entry \
         with an unchanged remote gives the pass nothing to do about a file \
         that is not on this disk at all"
    );
    assert_eq!(after.status, LocalStatus::PendingDownload);
}

#[test]
fn a_move_that_is_also_a_rename_does_not_stall_on_a_name_it_is_leaving_behind() {
    // Two calls means one intermediate state, and the order decides which one.
    // Moving first parks the file under its OLD name among the destination's
    // siblings — and the old name is a contested one, which is usually the
    // whole reason a rename is happening. Here `Sorted` already has a
    // `notes.txt`, so the intermediate is refused even though the name the file
    // is actually going to is free.
    //
    // The mock let this through for as long as it existed, so no scenario could
    // see it. Against a server that refuses — which the real one does — every
    // combined move-and-rename out of a folder whose name the destination also
    // used stalled: fifteen seeds of a fifteen-hundred-seed sweep.
    let (_clock, server, device) = world();
    let sorted = server.seed_folder(None, "Sorted");
    server.seed_file(Some(sorted), "notes.txt", b"the one already there");
    let id = EntityId::file(server.seed_file(None, "notes.txt", b"the one being moved"));
    device
        .store
        .put_entry(&fresh(id, None, "notes.txt", LocalStatus::Synced))
        .unwrap();

    let report = do_one(
        &device,
        id,
        Action::ApplyLocalMove {
            to: Placement {
                parent: Some(sorted),
                name: "notes (conflicted copy).txt".into(),
            },
        },
    );

    assert_eq!(report.done, 1, "the name it is going to is free");
    let tree = server.tree();
    assert!(tree.contains_key("Sorted/notes (conflicted copy).txt"));
    assert!(
        tree.contains_key("Sorted/notes.txt"),
        "and the file that was already there is untouched"
    );
}

#[test]
fn a_move_that_is_also_a_rename_falls_back_when_the_old_neighbours_hold_the_new_name() {
    // The mirror case, and why neither order can simply be preferred: renaming
    // first parks the file under its NEW name among the neighbours it has not
    // left yet, and one of them is already using it. Moving first is fine here,
    // because the destination has nothing called `draft.txt`.
    let (_clock, server, device) = world();
    let sorted = server.seed_folder(None, "Sorted");
    server.seed_file(None, "final.txt", b"the neighbour it is leaving");
    let id = EntityId::file(server.seed_file(None, "draft.txt", b"the one being moved"));
    device
        .store
        .put_entry(&fresh(id, None, "draft.txt", LocalStatus::Synced))
        .unwrap();

    let report = do_one(
        &device,
        id,
        Action::ApplyLocalMove {
            to: Placement {
                parent: Some(sorted),
                name: "final.txt".into(),
            },
        },
    );

    assert_eq!(report.done, 1, "one order is refused; the other is not");
    let tree = server.tree();
    assert!(tree.contains_key("Sorted/final.txt"));
    assert!(
        tree.contains_key("final.txt"),
        "and the neighbour that held the name at the old address keeps it"
    );
}

/// A folder moved into a folder that already holds one of its name: the move
/// is refused for the name, and the folder lands beside its namesake under a
/// conflict name. The move after the conflict rename is a new request under a
/// key of its own -- the server stores a refusal and replays it for the same
/// key, so under the first move's key every conflict name was renamed to and
/// then refused again, a thousand times, and the folder never moved (soak run
/// 1499 on a 0.8.452 server).
#[test]
fn a_folder_moved_onto_a_namesake_lands_beside_it_under_a_conflict_name() {
    let (_clock, server, device) = world();
    let from = server.seed_folder(None, "From");
    let into = server.seed_folder(None, "Into");
    server.seed_folder(Some(into), "Sub");
    let id = EntityId::folder(server.seed_folder(Some(from), "Sub"));
    let mut entry = fresh(id, Some(from), "Sub", LocalStatus::Synced);
    entry.synced_placement = Some(entry.remote.clone());
    device.store.put_entry(&entry).unwrap();

    let report = do_one(&device, id, Action::ApplyLocalMove { to: Placement { parent: Some(into), name: "Sub".into() } });

    assert_eq!(report.done, 1, "{report:?}");
    let it = server.folders().into_iter().find(|f| f.id == id.server_id).expect("the folder");
    assert_eq!(it.parent, Some(into), "the folder never moved: {:?}", server.tree());
    assert!(it.name.starts_with("Sub (conflicted copy"), "{}", it.name);
}

#[test]
fn a_rescue_lands_in_the_folder_its_name_was_chosen_for() {
    // The server deleted this file while the user had it open somewhere else,
    // so the content is rescued as a new file. The rescue name is picked to be
    // free among the siblings it is landing beside -- and that is the only
    // place it means anything. Posting it to the folder the deleted entry used
    // to live in asks for a name that folder may already hold, and the refusal
    // that comes back sends the whole thing to the planner, which reads an
    // unchanged tree and decides on the identical rescue again.
    let (_clock, server, device) = world();
    let folder = server.seed_folder(None, "Sub 30 renamed");
    let rescue_name = "contested (conflicted copy 2026-07-31 from laptop).txt";
    // The root already has something by that name, and it is nothing to do with
    // this file.
    server.seed_file(None, rescue_name, b"an unrelated file of the same name");

    let body = b"the work that must not be lost";
    device.fs.user_mkdir("Sub 30 renamed");
    device
        .fs
        .user_write(&format!("Sub 30 renamed/{rescue_name}"), body);

    let mut tracked_folder = fresh(
        EntityId::folder(folder),
        None,
        "Sub 30 renamed",
        LocalStatus::Synced,
    );
    tracked_folder.synced_placement = Some(Placement {
        parent: None,
        name: "Sub 30 renamed".into(),
    });
    device.store.put_entry(&tracked_folder).unwrap();

    // The entry as a rescue finds it: the server has deleted it, and the
    // agreement still points at the drive root where it used to be.
    let id = EntityId::file(1);
    let mut entry = fresh(id, None, "contested.txt", LocalStatus::Synced);
    entry.remote_deleted = true;
    entry.synced_placement = Some(Placement {
        parent: None,
        name: "contested.txt".into(),
    });
    device.store.put_entry(&entry).unwrap();

    let report = do_one(
        &device,
        id,
        Action::UploadAsNew {
            placement: Placement {
                parent: Some(folder),
                name: rescue_name.into(),
            },
        },
    );

    assert_eq!(report.done, 1, "the rescue should land, not bounce");
    let tree = server.tree();
    assert_eq!(
        tree.get(&format!("Sub 30 renamed/{rescue_name}")),
        Some(&Some(sha256_hex(body))),
        "the rescued content should be in the folder the name was chosen for: {:?}",
        tree.keys().collect::<Vec<_>>()
    );
    assert_eq!(
        tree.get(rescue_name),
        Some(&Some(sha256_hex(b"an unrelated file of the same name"))),
        "and the unrelated file at the root keeps its name and its bytes"
    );
}

#[test]
fn a_folder_create_whose_answer_was_lost_does_not_collide_with_its_own_folder() {
    // The create landed; the answer did not come back. Before the retry gets
    // its replayed answer, an index walk picks the folder up under its real id
    // -- and somebody has moved it in the meantime, so the repair that folds a
    // stray provisional into its real twin cannot recognise the pair by name
    // and parent. The retry then tries to take an id its own store already
    // holds, which the database refuses, on every attempt, forever. Everything
    // queued underneath waits on a parent that can never exist.
    let (clock, server, device) = world();
    let elsewhere = server.seed_folder(None, "Sorted");

    let provisional = EntityId::folder(device.store.next_provisional_id().unwrap());
    device
        .store
        .put_entry(&fresh(provisional, None, "Projects", LocalStatus::PendingUpload))
        .unwrap();
    let child = EntityId::folder(device.store.next_provisional_id().unwrap());
    device
        .store
        .put_entry(&fresh(
            child,
            Some(provisional.server_id),
            "Inner",
            LocalStatus::PendingUpload,
        ))
        .unwrap();

    // The create reaches the server and does its work; the answer is lost.
    device.net.set_faults(NetFaults {
        lose_answer_to: Some("drive_folder_create".into()),
        ..NetFaults::none()
    });
    let first = do_one(
        &device,
        provisional,
        Action::CreateRemoteFolder {
            placement: Placement {
                parent: None,
                name: "Projects".into(),
            },
        },
    );
    assert_eq!(first.retrying, 1, "the answer was lost, so it retries");
    device.net.set_faults(NetFaults::none());
    assert!(
        server.tree().contains_key("Projects"),
        "but the folder is on the server: {:?}",
        server.tree().keys().collect::<Vec<_>>()
    );

    // Another device moves it, so the stray provisional and the real folder no
    // longer look alike by name and parent.
    let real = elsewhere + 1;
    server
        .action(
            "drive_move",
            &serde_json::json!({
                "entity_type": "folder",
                "entity_id": real,
                "parent_id": elsewhere,
            }),
        )
        .expect("the move should be accepted");

    // And an index walk takes the folder up under its real id.
    let mut adopted = fresh(
        EntityId::folder(real),
        Some(elsewhere),
        "Projects",
        LocalStatus::Synced,
    );
    adopted.synced_placement = Some(Placement {
        parent: Some(elsewhere),
        name: "Projects".into(),
    });
    device.store.put_entry(&adopted).unwrap();

    // Now the retry gets its replayed answer, naming an id this store has.
    clock.advance_secs(30 * 60);
    let now = device.now();
    let e: ExecEnv = env(&device, &now);
    let report = run_queued(&e).expect("run");

    assert_eq!(
        report.done, 1,
        "the folder is on the server; saying so is the only honest outcome"
    );
    let left: Vec<i64> = device
        .store
        .every_entry()
        .unwrap()
        .iter()
        .filter(|e| e.id.entity_type == jd_core::EntityType::Folder)
        .map(|e| e.id.server_id)
        .collect();
    assert!(
        !left.contains(&provisional.server_id),
        "the duplicate record should be folded away, not left to retry: {left:?}"
    );
    let inner = device.store.get_entry(child).unwrap().expect("the child");
    assert_eq!(
        inner.remote.parent,
        Some(real),
        "and what was inside it now hangs off the folder that really exists"
    );
}

/// The user saves the file again while it is going up.
///
/// The bytes that landed are a real version of the file and this device sent
/// them, so the upload has not failed and there is nothing to tell anyone
/// about. What matters is that the entry comes out of it **findable**: the
/// scanner is offered only entries with an agreed placement, so an entry left
/// without one has no path to be looked for at, and the file sitting on the
/// disk stops belonging to anything the engine knows.
///
/// From there the client never goes quiet again. Each pass reads those bytes as
/// a brand-new file, mints an identity, uploads it, and the server — which
/// allows one name per folder — hands back the id this entry already has, so
/// the record folds away and this one is left exactly as it was. Nothing is
/// queued, nothing is wrong, and the tree matches the server the whole time;
/// the device simply never reports itself settled. The soak rig ran a full
/// campaign like that before this was understood.
#[test]
fn a_file_saved_again_mid_upload_is_still_a_file_the_scanner_can_find() {
    let (_clock, server, device) = world();
    let first = b"the version that goes up";
    let second = b"the version the user saved over it while it was going";
    device.fs.user_write("notes.txt", first);

    // The save happens at the one instant the client cannot see: the bytes are
    // the server's, and the answer has not come back yet.
    let disk = device.fs.clone();
    server.while_completing_an_upload(move || {
        disk.user_write("notes.txt", second);
    });

    let id = EntityId::file(device.store.next_provisional_id().unwrap());
    device
        .store
        .put_entry(&fresh(id, None, "notes.txt", LocalStatus::PendingUpload))
        .unwrap();

    let report = do_one(
        &device,
        id,
        Action::UploadAsNew {
            placement: Placement {
                parent: None,
                name: "notes.txt".into(),
            },
        },
    );
    assert_eq!(report.done, 1, "the bytes landed, so the upload is done");
    assert_eq!(server.blob(&sha256_hex(first)).unwrap(), first);

    let entries = device.store.children_of(None).unwrap();
    assert_eq!(entries.len(), 1);
    let entry = &entries[0];
    assert!(!entry.id.is_provisional(), "the server named it");

    // The whole point: an agreed placement, so the next scan has somewhere to
    // look and the file on the disk is claimed rather than discovered afresh.
    assert_eq!(
        entry.synced_placement.as_ref().map(|p| p.name.as_str()),
        Some("notes.txt"),
        "an entry with no agreed placement is invisible to the scanner"
    );
    assert_eq!(
        entry.synced_content.as_ref().map(|c| c.sha256.as_str()),
        Some(sha256_hex(first).as_str()),
        "the agreement is about the bytes the server actually took"
    );

    // And no fingerprint, which is what stops the newer save being lost. A
    // fingerprint is only ever permission to skip reading the file; without one
    // the next scan re-hashes it, sees bytes that differ from the agreement,
    // and sends them.
    assert!(
        entry.synced_fingerprint.is_none(),
        "recording a fingerprint here would let the next scan skip the file and \
         the user's newer save would never go up"
    );
    assert_eq!(device.fs.peek("notes.txt").unwrap(), second);
}

/// The bytes are already on the disk, and the engine has no record of it.
///
/// An ordinary way to arrive here: the same file reaches the folder from two
/// directions, or a device is re-linked over a drive folder it already has. The
/// download runs, `make_room` is handed the incoming hash, finds exactly those
/// bytes at the path and correctly leaves them alone — and the commit then
/// refuses, because an entry with no agreement has no fingerprint to guard the
/// swap with.
///
/// What that refusal means is "this file is already here", and it used to be
/// read as "somebody edited this while it was downloading". An entry that has
/// never synced has no agreed content to compare against, so that reading was
/// not merely wrong, it was unreachable-by-construction: the answer was always
/// an unseen edit, always Overtaken, and Overtaken drops the operation without
/// touching the record that asked for it. The next pass planned the same
/// download, and so did the one after.
///
/// The rig had it as thirteen files at once on a settled device — empty queue,
/// no error, no issue raised, and every one of those files sitting on the disk
/// at exactly the right size for the whole run.
#[test]
fn a_file_already_on_disk_is_adopted_rather_than_downloaded_forever() {
    let (_clock, server, device) = world();
    let body = b"the same bytes, arrived by some other road";
    let file_id = server.seed_file(None, "report.txt", body);

    // Already there, and nothing in the store knows it.
    device.fs.user_write("report.txt", body);

    let id = EntityId::file(file_id);
    let mut entry = fresh(id, None, "report.txt", LocalStatus::PendingDownload);
    entry.remote_content = Some(ContentId {
        sha256: sha256_hex(body),
        size: body.len() as u64,
    });
    device.store.put_entry(&entry).unwrap();

    let report = do_one(&device, id, Action::Download);
    assert_eq!(
        report.done, 1,
        "the bytes are already here, so the download has nothing left to do"
    );

    // The whole point: the record now says so, and the next pass plans nothing.
    let after = device.store.get_entry(id).unwrap().expect("the entry");
    assert_eq!(after.status, LocalStatus::Synced);
    assert_eq!(
        after.synced_content.as_ref().map(|c| c.sha256.as_str()),
        Some(sha256_hex(body).as_str()),
        "an entry with no agreement is one the next pass downloads again"
    );
    assert!(
        after.synced_fingerprint.is_some(),
        "without a fingerprint the commit guard refuses the same way next time"
    );
    assert_eq!(device.fs.peek("report.txt").unwrap(), body);
}

#[test]
fn a_file_standing_where_a_folder_goes_is_moved_aside_not_built_over() {
    // A path is a file or a directory and never both, so a file holding the
    // name a folder needs has to go somewhere before the folder can exist.
    //
    // Nothing used to move it. Creating the folder read the refusal as
    // "already there is the outcome we wanted" -- true of a folder, and this is
    // not one -- and recorded the folder synced with a file standing in its
    // place. Every child then failed to land, because a disk puts nothing
    // beneath a file, and the refusal they got named the file in the way
    // rather than the file being written: read as an edit here, it dropped the
    // operation and left the record asking for the same download every pass.
    let (_clock, server, device) = world();
    let folder_id = server.seed_folder(None, "Report");
    let body = b"a child of the folder";
    let file_id = server.seed_file(Some(folder_id), "notes.txt", body);

    let mine = b"the user's own notes, never uploaded";
    device.fs.user_write("Report", mine);

    let fid = EntityId::folder(folder_id);
    device
        .store
        .put_entry(&fresh(fid, None, "Report", LocalStatus::PendingDownload))
        .unwrap();

    let placement = Placement {
        parent: None,
        name: "Report".into(),
    };
    let folder = do_one(&device, fid, Action::CreateLocalFolder { placement });
    assert_eq!(folder.done, 1, "the folder is made, the file steps aside");

    // The user's file is still here, under a name that says what happened.
    let kept = device
        .fs
        .all_paths()
        .into_iter()
        .find(|p| device.fs.peek(p).as_deref() == Some(mine.as_slice()))
        .expect("the file the user saved was not destroyed to make room");
    assert_ne!(kept, "Report", "and it is no longer holding the folder's name");
    assert!(
        device
            .store
            .open_issues()
            .unwrap()
            .iter()
            .any(|i| i.kind == "kept_aside"),
        "the user is told their file was moved"
    );

    // And with the folder real, its children land in it.
    let cid = EntityId::file(file_id);
    let mut child = fresh(cid, Some(folder_id), "notes.txt", LocalStatus::PendingDownload);
    child.remote_content = Some(ContentId {
        sha256: sha256_hex(body),
        size: body.len() as u64,
    });
    device.store.put_entry(&child).unwrap();

    let arrived = do_one(&device, cid, Action::Download);
    assert_eq!(arrived.done, 1, "nothing is in the way any more");
    assert_eq!(device.fs.peek("Report/notes.txt").unwrap(), body);
}

#[test]
fn a_download_landing_does_not_overwrite_what_the_user_just_saved() {
    // The same window the fleet-level scenario covers, at the one operation
    // that opens it: the engine has decided this path is clear, and between
    // that decision and the bytes arriving the user saves over it.
    //
    // Nothing here is a conflict either side could have seen coming. The save
    // is the only copy of itself, so it has to survive -- under some name.
    let (_clock, server, device) = world();
    let theirs = b"the version the other device sent";
    let file_id = server.seed_file(None, "notes.txt", theirs);

    let mine_old = b"what this device had a moment ago";
    device.fs.user_write("notes.txt", mine_old);

    // Agreed content but no fingerprint, which is what sends the engine through
    // `make_room` rather than the fingerprint guard.
    let id = EntityId::file(file_id);
    let mut entry = fresh(id, None, "notes.txt", LocalStatus::PendingDownload);
    entry.synced_placement = Some(Placement {
        parent: None,
        name: "notes.txt".into(),
    });
    entry.synced_content = Some(ContentId {
        sha256: sha256_hex(mine_old),
        size: mine_old.len() as u64,
    });
    entry.remote_content = Some(ContentId {
        sha256: sha256_hex(theirs),
        size: theirs.len() as u64,
    });
    device.store.put_entry(&entry).unwrap();

    let mine_new = b"what the user typed while it was landing";
    let fs = device.fs.clone();
    let mut fired = false;
    device.fs.while_a_download_lands(move |_target| {
        if !fired {
            fired = true;
            fs.user_write("notes.txt", mine_new);
        }
    });

    do_one(&device, id, Action::Download);

    let held: Vec<Vec<u8>> = device
        .fs
        .all_paths()
        .iter()
        .filter_map(|p| device.fs.peek(p))
        .collect();
    assert!(
        held.iter().any(|b| b.as_slice() == mine_new.as_slice()),
        "the save made in the landing window was built over"
    );
}

// ---------------------------------------------------------------------------
// A refusal names a folder, and only that folder is condemned
// ---------------------------------------------------------------------------

#[test]
fn a_parent_trashed_refusal_condemns_the_folder_the_server_named() {
    let (_clock, server, device) = world();

    // Two folders of the same name in different places. One is in the trash;
    // the other is live and holds work of its own.
    let trashed = server.seed_folder(None, "Archive");
    let live_parent = server.seed_folder(None, "Projects");
    let live = server.seed_folder(Some(live_parent), "Archive");
    server
        .action(
            "drive_trash",
            &serde_json::json!({ "entity_type": "folder", "entity_id": trashed }),
        )
        .expect("the folder goes to the trash");

    for (id, parent, name) in [
        (trashed, None, "Archive"),
        (live_parent, None, "Projects"),
        (live, Some(live_parent), "Archive"),
    ] {
        device
            .store
            .put_entry(&fresh(
                EntityId::folder(id),
                parent,
                name,
                LocalStatus::Synced,
            ))
            .unwrap();
    }

    // A folder waiting to be created. Its entry says it belongs in the trashed
    // folder — that is what the create will actually send, because a create
    // re-resolves its destination at the moment it runs. Its PLAN still names
    // the live folder of the same name, which is the stale half.
    let new_id = EntityId::folder(device.store.next_provisional_id().unwrap());
    device
        .store
        .put_entry(&fresh(
            new_id,
            Some(trashed),
            "Notes",
            LocalStatus::PendingUpload,
        ))
        .unwrap();

    do_one(
        &device,
        new_id,
        Action::CreateRemoteFolder {
            placement: Placement {
                parent: Some(live),
                name: "Notes".into(),
            },
        },
    );

    let condemned = |id: i64| -> bool {
        device
            .store
            .get_entry(EntityId::folder(id))
            .unwrap()
            .expect("the folder is still tracked")
            .remote_deleted
    };

    assert!(
        !condemned(live),
        "the live folder that merely shares its name is untouched — reading the \
         stale plan instead of the server's answer condemned it, and the device \
         then trashed its own copy and forgot a folder the server still held"
    );
    assert!(!condemned(live_parent), "and neither is anything above it");
    assert!(
        condemned(trashed),
        "the folder the server refused is recorded as gone"
    );
}

#[test]
fn a_refusal_that_names_no_folder_condemns_nothing() {
    // A server that does not say which folder is in the trash leaves the client
    // with no evidence about any folder. Guessing from the plan is what this
    // replaces, so the answer is to record nothing and let the change feed
    // deliver the deletion the ordinary way.
    use jd_proto::ProtoError;

    let named = ProtoError::Api {
        status: 422,
        errortype: "ActionError".into(),
        message: "That folder is in the trash.".into(),
        data: serde_json::json!({ "reason": "parent_trashed", "folder_id": 512 }),
    };
    assert_eq!(named.parent_trashed_folder_id(), Some(512));

    let unnamed = ProtoError::Api {
        status: 422,
        errortype: "ActionError".into(),
        message: "That folder is in the trash.".into(),
        data: serde_json::json!({ "reason": "parent_trashed" }),
    };
    assert!(unnamed.parent_trashed(), "still recognised as the refusal");
    assert_eq!(unnamed.parent_trashed_folder_id(), None);

    let other = ProtoError::Api {
        status: 400,
        errortype: "ActionError".into(),
        message: "A folder with that name already exists here.".into(),
        data: serde_json::json!({ "reason": "name_taken", "folder_id": 512 }),
    };
    assert_eq!(
        other.parent_trashed_folder_id(),
        None,
        "a folder id on some other refusal is not a trashed parent"
    );
}

#[test]
fn a_create_retried_after_its_answer_was_lost_does_not_revive_a_deleted_folder() {
    let (clock, server, device) = world();

    let provisional = EntityId::folder(device.store.next_provisional_id().unwrap());
    device
        .store
        .put_entry(&fresh(provisional, None, "Sub 15", LocalStatus::PendingUpload))
        .unwrap();
    device.fs.user_mkdir("Sub 15");

    // The create reaches the server and does its work; the answer is lost.
    device.net.set_faults(NetFaults {
        lose_answer_to: Some("drive_folder_create".into()),
        ..NetFaults::none()
    });
    let first = do_one(
        &device,
        provisional,
        Action::CreateRemoteFolder {
            placement: Placement {
                parent: None,
                name: "Sub 15".into(),
            },
        },
    );
    assert_eq!(first.retrying, 1, "the answer was lost, so it retries");
    device.net.set_faults(NetFaults::none());

    // Somebody else deletes the folder while this device is still retrying.
    assert!(
        server.tree().contains_key("Sub 15"),
        "the folder reached the server despite the lost answer"
    );
    let id = folder_id_named(&server, "Sub 15").expect("the folder has an id");
    server
        .action(
            "drive_trash",
            &serde_json::json!({ "entity_type": "folder", "entity_id": id }),
        )
        .expect("the trash should be accepted");

    // The retry replays the answer the first attempt produced — a snapshot from
    // before the delete. Taking it at face value leaves this device the only
    // one that thinks the folder is there, AGREEING with a server that does
    // not have it, so nothing it ever does will disagree.
    clock.advance_secs(60 * 60); // past the retry backoff
    let now = device.now();
    let e: ExecEnv = env(&device, &now);
    run_queued(&e).expect("run");

    let entries: Vec<_> = device
        .store
        .every_entry()
        .unwrap()
        .into_iter()
        .filter(|entry| entry.id.entity_type == jd_core::model::EntityType::Folder)
        .collect();
    assert!(
        entries.iter().all(|e| e.remote_deleted),
        "the retry looked, and the folder it created is in the trash: {:?}",
        entries
            .iter()
            .map(|e| (e.id.server_id, e.remote.name.clone(), e.remote_deleted))
            .collect::<Vec<_>>()
    );
    assert!(
        !server.tree().contains_key("Sub 15"),
        "and the server still does not have it"
    );
}

/// A parked entry does not own the path it is parked over.
///
/// Two files in one folder can end up wanting one name. The device materializes
/// one and parks the other, saying so by name -- and the parked one keeps
/// recording the placement it is waiting for, because that is how it says what
/// it is waiting for. It holds no bytes there and never did.
///
/// Reading that record as ownership deadlocks the file that DID win the name.
/// Its upload skips every candidate path as somebody else's, finds the file
/// nowhere, is called overtaken and dropped without touching the entry -- and
/// the next pass plans exactly the same upload, because the disk still differs
/// from what was last agreed. Nothing fails, nothing queues, no issue is
/// raised, and the device never goes quiet again. The vault sweep found it as
/// seed 70119: one device replanning the same UploadVersion for four hundred
/// rounds while every tree in the world already matched.
///
/// A vault is what makes it ordinary rather than exotic. The server enforces
/// name uniqueness on the stored title, and an encrypted file's title is an
/// opaque per-file identifier -- so two files in one vault folder whose real
/// names are both `slot-2.dat` are a state the server cannot see, let alone
/// refuse.
#[test]
fn a_parked_entry_does_not_own_the_path_it_is_parked_over() {
    let (_clock, server, device) = world();
    let body = b"the bytes that won the name";
    device.fs.user_write("slot-2.dat", body);

    // The winner: a real server file, materialized here, whose bytes have since
    // changed on this disk.
    let winner = EntityId::file(server.seed_file(None, "slot-2.dat", b"what the server still has"));
    let mut w = fresh(winner, None, "slot-2.dat", LocalStatus::Synced);
    w.synced_placement = Some(Placement {
        parent: None,
        name: "slot-2.dat".into(),
    });
    device.store.put_entry(&w).unwrap();

    // The rival: a different server file that wants the same name here, parked
    // because this device can only put one file at one path.
    let rival = EntityId::file(server.seed_file(None, "slot-2.dat", b"the other file entirely"));
    let mut r = fresh(
        rival,
        None,
        "slot-2.dat",
        LocalStatus::Unsyncable(jd_vfs::UnsyncableReason::DuplicateName {
            with: "slot-2.dat".into(),
        }),
    );
    r.synced_placement = Some(Placement {
        parent: None,
        name: "slot-2.dat".into(),
    });
    device.store.put_entry(&r).unwrap();

    let report = do_one(&device, winner, Action::UploadVersion);
    assert_eq!(
        (report.done, report.overtaken),
        (1, 0),
        "the upload had to go through; the parked rival holds nothing at that path"
    );
    assert_eq!(
        server.blob(&sha256_hex(body)).map(|b| b.len()),
        Some(body.len()),
        "the new bytes should be on the server"
    );

    // And the rival is untouched -- it is still parked, still waiting, and its
    // own server file was not overwritten by somebody else's bytes.
    let still = device.store.get_entry(rival).unwrap().expect("rival kept");
    assert!(
        matches!(still.status, LocalStatus::Unsyncable(_)),
        "the rival is still parked, got {:?}",
        still.status
    );
}

/// A file another entry is genuinely holding is still off limits.
///
/// The counterpart of the test above, and the reason it has to say `parked`
/// rather than `any other entry`: an entry that is materialized, or has a
/// download on its way to that path, really does own it. Sending those bytes up
/// under this entry's identity would put one file on the server twice, which is
/// invisible once done.
#[test]
fn a_path_another_entry_is_really_holding_is_still_not_ours() {
    let (_clock, server, device) = world();
    device.fs.user_write("slot-2.dat", b"bytes that belong to the holder");

    let holder = EntityId::file(server.seed_file(None, "slot-2.dat", b"the holder's server copy"));
    let mut h = fresh(holder, None, "slot-2.dat", LocalStatus::Synced);
    h.synced_placement = Some(Placement {
        parent: None,
        name: "slot-2.dat".into(),
    });
    device.store.put_entry(&h).unwrap();

    // A second entry with no file of its own, whose agreement points at the
    // same path. It must not send the holder's bytes up as its own.
    let interloper = EntityId::file(server.seed_file(None, "elsewhere.dat", b"a different file"));
    let mut i = fresh(interloper, None, "slot-2.dat", LocalStatus::Synced);
    i.synced_placement = Some(Placement {
        parent: None,
        name: "slot-2.dat".into(),
    });
    device.store.put_entry(&i).unwrap();

    let before = server.all_versions().len();
    let report = do_one(&device, interloper, Action::UploadVersion);
    assert_eq!(
        (report.done, report.overtaken),
        (0, 1),
        "it must not claim a path another entry is holding"
    );
    assert_eq!(
        server.all_versions().len(),
        before,
        "and nothing new should have been committed"
    );
}

/// Nothing crosses the edge of a vault by being moved.
///
/// The server holds no key, so it cannot encrypt or decrypt anything -- which
/// makes a move across that edge a request it can only refuse. The real server
/// does (`drive_move_logic` answers before the write, in both directions and
/// for both files and folders); the mock did not, and took the write.
///
/// What that hid is the whole point of the encrypted design. A plaintext file
/// carried INTO a vault sits there with its real name and its readable bytes,
/// inside the folder the user believes is the private one. An encrypted file
/// carried OUT sits in an ordinary folder as ciphertext under a placeholder
/// name, which no device without the key can ever open. Neither shows up in a
/// tree, a listing, or a convergence check: everything agrees, and the file is
/// wrong.
#[test]
fn nothing_crosses_the_edge_of_a_vault_by_being_moved() {
    let (_clock, server, _device) = world();
    let vault = server.seed_encrypted_folder(None, "Private");
    let ordinary = server.seed_folder(None, "Work");
    let plaintext = server.seed_file(Some(ordinary), "memo.txt", b"an ordinary memo");
    let encrypted = server.seed_encrypted_file(Some(vault), "enc-abc", b"\x00ciphertext\x7f");

    let refused = |entity_type: &str, entity_id: i64, into: Option<i64>| {
        let answer = server.action(
            "drive_move",
            &serde_json::json!({
                "entity_type": entity_type,
                "entity_id": entity_id,
                "parent_id": into,
            }),
        );
        let err = answer.expect_err("the server must refuse a move across a vault edge");
        assert_eq!(
            err.data.get("reason").and_then(|r| r.as_str()),
            Some("protection_boundary"),
            "the refusal has to be one a client can act on, got: {err:?}"
        );
    };

    refused("file", plaintext, Some(vault));
    refused("file", encrypted, Some(ordinary));
    refused("file", encrypted, None);
    refused("folder", vault, Some(ordinary));

    // A vault folder may still sit at the drive root, and moving WITHIN one
    // side of the edge is an ordinary move that has to keep working.
    let inner = server.seed_folder(Some(vault), "Notes");
    server
        .action(
            "drive_move",
            &serde_json::json!({ "entity_type": "file", "entity_id": encrypted, "parent_id": inner }),
        )
        .expect("a move inside the vault is ordinary");
    server
        .action(
            "drive_move",
            &serde_json::json!({ "entity_type": "file", "entity_id": plaintext, "parent_id": null }),
        )
        .expect("a move between plaintext folders is ordinary");
    assert!(
        server.plaintext_inside_a_vault().is_empty(),
        "nothing readable should have reached the vault: {:?}",
        server.plaintext_inside_a_vault()
    );

    // And the detector that says so is not vacuous. Every route the API offers
    // now refuses to produce this state, so the only way to check the check is
    // to reach past the API and build it -- a readable file, under its real
    // name, inside the vault.
    server.seed_file(Some(vault), "tax-return.pdf", b"in the clear where it must not be");
    let readable = server.plaintext_inside_a_vault();
    assert!(
        readable.iter().any(|r| r.contains("tax-return.pdf")),
        "a readable file inside the vault has to be named, got: {readable:?}"
    );
}

/// The server id of the live folder with this name, if there is one.
fn folder_id_named(server: &MockServer, name: &str) -> Option<i64> {
    for id in 1..2000i64 {
        let answer = server.action(
            "drive_stat",
            &serde_json::json!({
                "entities": [{ "entity_type": "folder", "entity_id": id }]
            }),
        );
        if let Ok(v) = answer {
            if let Some(items) = v.get("items").and_then(|i| i.as_array()) {
                if let Some(item) = items.first() {
                    if item.get("name").and_then(|n| n.as_str()) == Some(name) {
                        return Some(id);
                    }
                }
            }
        }
    }
    None
}

#[test]
fn a_rename_retried_after_its_answer_was_lost_records_where_the_file_actually_is() {
    let (clock, server, device) = world();

    // A file both this device and another will rename.
    let id = EntityId::file(server.seed_file(None, "slot-3.dat", b"the contested bytes"));
    let mut entry = fresh(id, None, "slot-3.dat", LocalStatus::Synced);
    entry.synced_placement = Some(Placement {
        parent: None,
        name: "slot-3.dat".into(),
    });
    entry.remote_content = Some(ContentId {
        sha256: sha256_hex(b"the contested bytes"),
        size: 19,
    });
    entry.synced_content = entry.remote_content.clone();
    device.store.put_entry(&entry).unwrap();
    device.fs.user_write("slot-3.dat", b"the contested bytes");

    // The rename reaches the server and does its work; the answer is lost.
    device.net.set_faults(NetFaults {
        lose_answer_to: Some("drive_rename".into()),
        ..NetFaults::none()
    });
    let first = do_one(
        &device,
        id,
        Action::ApplyLocalMove {
            to: Placement {
                parent: None,
                name: "slot-2.dat".into(),
            },
        },
    );
    assert_eq!(first.retrying, 1, "the answer was lost, so it retries");
    device.net.set_faults(NetFaults::none());

    // Another device renames it again before the retry gets its turn.
    server
        .action(
            "drive_rename",
            &serde_json::json!({
                "entity_type": "file",
                "entity_id": id.server_id,
                "name": "slot-1.dat",
            }),
        )
        .expect("the second rename should be accepted");

    clock.advance_secs(60 * 60); // past the retry backoff
    let now = device.now();
    let e: ExecEnv = env(&device, &now);
    run_queued(&e).expect("run");

    let after = device
        .store
        .get_entry(id)
        .unwrap()
        .expect("the entry is still tracked");
    assert_eq!(
        after.remote.name, "slot-1.dat",
        "the retry replayed an answer describing a rename the server has moved \
         past; recording it would leave this device agreeing with a server that \
         calls the file something else, which no later pass can ever notice"
    );
    assert_eq!(
        after.synced_placement.as_ref().map(|p| p.name.as_str()),
        Some("slot-1.dat"),
        "and the agreement says the same"
    );
}

#[test]
fn recovery_needs_no_network_so_nothing_it_finds_can_be_stranded() {
    // A machine comes back up while the network is still down, which is the
    // ordinary case rather than the unlucky one -- startup is exactly when the
    // network is least likely to be there.
    //
    // Recovery used to ask the server whether each interrupted op had already
    // happened, one call apiece, and an op nobody could ask about stayed in
    // flight. Nothing runs an interrupted op, because only queued ops run, and
    // nothing re-plans its entity, because a round leaves anything with an open
    // op alone -- so an unanswered question was not a delay but a freeze, and
    // the first one aborted the loop and froze everything after it too.
    //
    // Asking nothing is what makes that impossible rather than fixed.
    let (_clock, server, device) = world();
    let file_id = server.seed_file(None, "gone.txt", b"the one being deleted");
    let trashed = EntityId::file(file_id);
    device
        .store
        .put_entry(&fresh(trashed, None, "gone.txt", LocalStatus::Synced))
        .unwrap();
    let asking = device
        .store
        .queue_op("trash_remote", trashed, "{}", "key-trash")
        .unwrap();
    device.store.set_op_state(asking, OpState::InFlight).unwrap();

    let new_id = EntityId::file(device.store.next_provisional_id().unwrap());
    device
        .store
        .put_entry(&fresh(new_id, None, "notes.txt", LocalStatus::PendingUpload))
        .unwrap();
    let quiet = device
        .store
        .queue_op(
            "upload_new",
            new_id,
            &serde_json::json!({ "parent": null, "name": "notes.txt" }).to_string(),
            "key-upload",
        )
        .unwrap();
    device.store.set_op_state(quiet, OpState::InFlight).unwrap();

    // Not a packet gets out.
    device.net.set_faults(NetFaults {
        drop_before: 1000,
        ..NetFaults::none()
    });
    let now = device.now();
    let e = env(&device, &now);
    assert_eq!(
        recover(&e).unwrap().retrying,
        2,
        "both come back, on a network that answers nothing"
    );
    assert!(
        device.store.interrupted_ops().unwrap().is_empty(),
        "an op left in flight here is one nothing will ever run or re-plan"
    );
    let queued: Vec<String> = device
        .store
        .queued_ops()
        .unwrap()
        .into_iter()
        .map(|op| op.kind)
        .collect();
    assert_eq!(queued, vec!["trash_remote".to_string(), "upload_new".to_string()]);
}

#[test]
fn an_interrupted_move_the_server_already_did_still_records_where_it_went() {
    // Recovery asks the server whether the interrupted op happened, and when
    // the answer is yes it marks the op done. Done is not the same as finished:
    // the op's own success path is what writes down where the thing now lives,
    // and skipping it leaves the record naming the old place while the server
    // holds the new one.
    //
    // Both sides then believe they agree. Nothing is queued, nothing is
    // planned, and the device is quiet forever with a folder under a name the
    // rest of the fleet stopped using.
    let (_clock, server, device) = world();
    let file_id = server.seed_file(None, "a.txt", b"unchanged");
    let id = EntityId::file(file_id);
    device
        .store
        .put_entry(&fresh(id, None, "a.txt", LocalStatus::Synced))
        .unwrap();

    // The rename reached the server, and the machine died before the answer
    // could be written down.
    server
        .action(
            "drive_rename",
            &serde_json::json!({ "entity_type": "file", "entity_id": file_id, "name": "b.txt" }),
        )
        .unwrap();
    let op_id = device
        .store
        .queue_op(
            "move_remote",
            id,
            &serde_json::json!({ "parent": null, "name": "b.txt" }).to_string(),
            "key-move-3",
        )
        .unwrap();
    device.store.set_op_state(op_id, OpState::InFlight).unwrap();

    let now = device.now();
    let e = env(&device, &now);
    recover(&e).unwrap();
    run_queued(&e).unwrap();

    let entry = device.store.get_entry(id).unwrap().unwrap();
    assert_eq!(
        entry.remote.name, "b.txt",
        "the record still names the place the server moved it out of"
    );
    assert_eq!(
        entry.synced_placement.map(|p| p.name),
        Some("b.txt".to_string()),
        "the agreement was never updated, so neither side will ever raise it again"
    );
}

#[test]
fn a_folder_created_from_a_stale_plan_does_not_overwrite_where_the_server_says_it_is() {
    // An op carries the placement that was chosen when it was planned. If the
    // pass that planned it died before running it, the server can have moved
    // the folder in the meantime -- and the next pass will have absorbed that,
    // because the change feed is read before the queue is run.
    //
    // Writing the old name into the record of where the SERVER has it would
    // destroy the only copy of the newer answer: the agreement set to match,
    // both sides looking settled, and the change that would have said
    // otherwise already gone past the cursor. And the old name is where the
    // folder was, not where it is: a directory standing there now -- one the
    // user has just made of that name -- is not this folder, and taking it
    // trashed the user's folder (B-E1). So the create stands down, and the
    // next pass plans it from where the server has it.
    let (_clock, server, device) = world();
    let folder_id = server.seed_folder(None, "renamed on the server");
    let id = EntityId::folder(folder_id);
    let mut entry = fresh(id, None, "renamed on the server", LocalStatus::PendingDownload);
    entry.synced_placement = None;
    device.store.put_entry(&entry).unwrap();

    // Planned back when the server still called it something else.
    let op_id = device
        .store
        .queue_op(
            "create_local_folder",
            id,
            &serde_json::json!({ "parent": null, "name": "the old name" }).to_string(),
            "key-mkdir",
        )
        .unwrap();
    let now = device.now();
    let e = env(&device, &now);
    let op = device
        .store
        .queued_ops()
        .unwrap()
        .into_iter()
        .find(|o| o.op_id == op_id)
        .unwrap();
    let outcome = jd_core::execute::run_one(&e, &op).unwrap();
    assert!(matches!(outcome, OpOutcome::Overtaken(_)), "{outcome:?}");

    let entry = device.store.get_entry(id).unwrap().unwrap();
    assert_eq!(
        entry.remote.name, "renamed on the server",
        "the operation invented an answer about the server and overwrote the real one"
    );
    assert_eq!(entry.synced_placement, None, "nothing was made, so nothing is agreed");
    assert!(!device.fs.exists("the old name"), "nothing is made where the folder was");
}

#[test]
fn a_local_move_from_a_stale_plan_does_not_overwrite_where_the_server_says_it_is() {
    // Same hazard as the folder above, on the other operation that carries a
    // placement it did not learn from the server. `move_local` is told where to
    // put the file by the plan that queued it, and a plan outlives the pass that
    // wrote it: a pass reads the feed at the top and runs the queue at the
    // bottom, so an op journaled by a pass that died carries a destination the
    // next pass has already been told is wrong.
    //
    // Moving the file to the old place is fine and self-correcting -- the
    // disagreement that is left is exactly what plans the next move. Writing the
    // old place into the record of where the SERVER has it is not: it destroys
    // the newer answer, sets the agreement to match, and both sides then read as
    // settled. The change that would have said otherwise is already behind the
    // cursor, so nothing ever raises it again and the file stays in the wrong
    // folder with the record agreeing that it belongs there.
    let (_clock, server, device) = world();
    let alpha = server.seed_folder(None, "Alpha");
    let beta = server.seed_folder(None, "Beta");
    let file = server.seed_file(Some(beta), "notes.txt", b"a note");

    for (fid, name) in [(alpha, "Alpha"), (beta, "Beta")] {
        let mut folder = fresh(EntityId::folder(fid), None, name, LocalStatus::Synced);
        folder.synced_placement = Some(Placement {
            parent: None,
            name: name.into(),
        });
        device.store.put_entry(&folder).unwrap();
        device.fs.user_mkdir(name);
    }
    device.fs.user_write("notes.txt", b"a note");

    // What this device knows now: the server has it in Beta, the disk has it at
    // the root.
    let id = EntityId::file(file);
    let mut entry = fresh(id, Some(beta), "notes.txt", LocalStatus::Synced);
    entry.synced_placement = Some(Placement {
        parent: None,
        name: "notes.txt".into(),
    });
    device.store.put_entry(&entry).unwrap();

    // The op, planned back when the server still had it in Alpha.
    let op_id = device
        .store
        .queue_op(
            "move_local",
            id,
            &serde_json::json!({ "parent": alpha, "name": "notes.txt" }).to_string(),
            "key-move-local",
        )
        .unwrap();
    let now = device.now();
    let e = env(&device, &now);
    let op = device
        .store
        .queued_ops()
        .unwrap()
        .into_iter()
        .find(|o| o.op_id == op_id)
        .unwrap();
    jd_core::execute::run_one(&e, &op).unwrap();

    let after = device.store.get_entry(id).unwrap().expect("still tracked");
    assert_eq!(
        after.remote.parent,
        Some(beta),
        "the operation invented an answer about the server and overwrote the real one"
    );
    assert_eq!(
        after.synced_placement.map(|p| p.parent),
        Some(Some(alpha)),
        "the agreement has to describe what is actually on this disk"
    );
    // And the mismatch is what makes the next pass fix it.
    assert!(device.fs.exists("Alpha/notes.txt"));
}

#[test]
fn a_folder_rescued_onto_a_name_somebody_else_took_lands_beside_it() {
    // The folder was deleted on the server while this device still had edits
    // under it, so the edits win and the folder is re-created to hold them.
    // Something else has taken the name in the meantime.
    //
    // The refusal is the only way to find that out. Nothing in the store
    // mentions the occupant -- it belongs to a device this one has never
    // synced with -- so no amount of planning ahead can see it, and the plan
    // that comes back from reconcile is the same plan every time. Dropping the
    // op and re-deciding therefore decides the identical thing, which is a
    // device that never goes quiet: three ops overtaken every pass, no error,
    // nothing queued, against a server that said exactly what was wrong.
    let (_clock, server, device) = world();

    // Somebody else's folder, holding the name, unknown to this device.
    server.seed_folder(None, "Shared");

    let id = EntityId::folder(-3);
    let mut entry = fresh(id, None, "Shared", LocalStatus::PendingUpload);
    entry.synced_placement = None;
    device.store.put_entry(&entry).unwrap();
    let op_id = device
        .store
        .queue_op(
            "create_remote_folder",
            id,
            &serde_json::json!({ "parent": null, "name": "Shared" }).to_string(),
            "key-rescue",
        )
        .unwrap();
    let now = device.now();
    let e = env(&device, &now);
    let op = device
        .store
        .queued_ops()
        .unwrap()
        .into_iter()
        .find(|o| o.op_id == op_id)
        .unwrap();
    let outcome = jd_core::execute::run_one(&e, &op).unwrap();

    assert!(
        matches!(outcome, OpOutcome::Done),
        "the rescue has to land somewhere, not be dropped: {outcome:?}"
    );
    // Both folders exist, and the rescue is not the one holding the plain name.
    let names: Vec<String> = jd_sim::scenario::server_tree(&server)
        .into_iter()
        .map(|(p, _)| p)
        .collect();
    assert_eq!(names.len(), 2, "one folder each, not one folder: {names:?}");
    assert!(names.contains(&"Shared".to_string()));

    // And the record says where it actually went, or the next pass rescues it
    // all over again under the same taken name.
    let entry = device.store.get_entry(EntityId::folder(-3)).unwrap();
    let landed = match entry {
        Some(e) => e.remote.name,
        None => device
            .store
            .every_entry()
            .unwrap()
            .into_iter()
            .find(|e| e.id.entity_type == jd_core::model::EntityType::Folder)
            .map(|e| e.remote.name)
            .unwrap(),
    };
    assert_ne!(landed, "Shared", "it kept claiming the name it could not have");
    assert!(names.contains(&landed), "the record names a folder the server does not have: {landed}");
}

#[test]
fn a_create_interrupted_by_a_kill_is_treated_as_the_retry_it_is() {
    // An idempotent replay answers with what the first attempt produced -- a
    // snapshot of a moment that has passed. So a create whose answer never
    // arrived can come back describing a folder somebody has since deleted, and
    // recording that as a fresh agreement leaves this device the only one that
    // believes the folder exists. Believing it AGREES with the server, nothing
    // it ever does will disagree: an empty directory, on one disk, for good.
    //
    // The guard for that asks whether this is a retry, and it asked the attempt
    // count -- which a kill never touches. A failure is counted because
    // something came back to count it; a process that died mid-flight comes back
    // with the attempt unrecorded, so the one case the guard exists for was the
    // one case it sat out.
    let (_clock, server, device) = world();
    let id = EntityId::folder(-3);
    let mut entry = fresh(id, None, "Sub 15", LocalStatus::PendingUpload);
    entry.synced_placement = None;
    device.store.put_entry(&entry).unwrap();

    // The first attempt reached the server. The answer did not come back.
    let made = server
        .action_idempotent(
            "drive_folder_create",
            &serde_json::json!({ "name": "Sub 15" }),
            "key-mkfolder",
        )
        .unwrap();
    let folder_id = made["folder"]["id"].as_i64().unwrap();

    // And while this device was down, the folder was deleted.
    server
        .action(
            "drive_trash",
            &serde_json::json!({ "entity_type": "folder", "entity_id": folder_id }),
        )
        .unwrap();

    // The machine comes back with the op recorded in flight and no attempt
    // against it, which is exactly what a kill leaves.
    let op_id = device
        .store
        .queue_op(
            "create_remote_folder",
            id,
            &serde_json::json!({ "parent": null, "name": "Sub 15" }).to_string(),
            "key-mkfolder",
        )
        .unwrap();
    device.store.set_op_state(op_id, OpState::InFlight).unwrap();

    let now = device.now();
    let e = env(&device, &now);
    recover(&e).unwrap();
    run_queued(&e).unwrap();

    let live: Vec<String> = device
        .store
        .every_entry()
        .unwrap()
        .into_iter()
        .filter(|en| !en.remote_deleted)
        .map(|en| en.remote.name.clone())
        .collect();
    assert!(
        live.is_empty(),
        "the device is the only thing in the world that thinks this folder exists: {live:?}"
    );
}

/// A file's rename refused in prose onto a name this device is itself
/// renaming away waits for that rename, rather than stepping around it (the
/// reset's C12, its second condition). The follower's move to `b.txt` runs
/// first and is refused -- `b.txt` is still the holder's, and the holder's own
/// move off it is queued behind. Stepped aside, the follower would take a
/// conflict name on every device for a collision that clears in the same run.
#[test]
fn a_prose_refusal_of_a_name_this_device_is_vacating_waits() {
    let (_clock, server, device) = world();
    let holder = server.seed_file(None, "b.txt", b"the holder");
    let follower = server.seed_file(None, "a.txt", b"the follower");
    for (id, name) in [(holder, "b.txt"), (follower, "a.txt")] {
        let mut e = fresh(EntityId::file(id), None, name, LocalStatus::Synced);
        e.synced_placement = Some(Placement { parent: None, name: name.into() });
        device.store.put_entry(&e).unwrap();
    }
    device
        .store
        .queue_op(
            "move_remote",
            EntityId::file(follower),
            &serde_json::json!({ "from": { "name": "a.txt", "parent": null }, "name": "b.txt", "parent": null }).to_string(),
            "follower-rename",
        )
        .unwrap();
    device
        .store
        .queue_op(
            "move_remote",
            EntityId::file(holder),
            &serde_json::json!({ "from": { "name": "b.txt", "parent": null }, "name": "c.txt", "parent": null }).to_string(),
            "holder-rename",
        )
        .unwrap();
    server.refuses_without_saying_why(true);
    let now = device.now();
    let report = run_queued(&env(&device, &now)).expect("run");
    let tree = server.tree();
    assert!(!tree.keys().any(|p| p.contains("conflicted copy")), "the follower stepped around a name that was about to clear: {tree:?}");
    assert_eq!(report.retrying, 1, "the follower should have waited: {report:?}");
    assert!(tree.contains_key("c.txt"), "the holder's own rename should have run: {tree:?}");
}

/// A file held outside its vault (owner decision D1) follows its file when a
/// download sets it aside, even though the download lands on the very path
/// the held record agrees it stands at -- and owes the server nothing for it.
///
/// The case-twin guard in `the_owner_follows_its_file` skips a record whose
/// file stands at its own agreed path: following there would push a conflict
/// name to the server for a file nobody moved. A held record pushes nothing,
/// and its slot on this disk is only its own. Left behind, the aside was
/// minted a new PLAIN file and the held record read its absence as a delete of
/// the sealed copy (kill2 75100: the swapper traded the held file with the
/// plain record whose download then landed there). RED without the held
/// exception to that guard.
#[test]
fn a_held_file_set_aside_by_a_download_on_its_own_path_keeps_its_record() {
    let (_clock, server, device) = world();
    let private = server.seed_encrypted_folder(None, "Private");
    let plain = server.seed_folder(None, "Plain");
    let incoming = b"the plain file the server has at this name";
    let arriving = server.seed_file(Some(plain), "doc.txt", incoming);

    let root = jd_vfs::Vfs::root(&device.fs).unwrap();
    for (id, name, encrypted) in [(private, "Private", true), (plain, "Plain", false)] {
        device.fs.user_mkdir(name);
        let mut folder = fresh(EntityId::folder(id), None, name, LocalStatus::Synced);
        folder.is_encrypted = encrypted;
        folder.synced_placement = Some(folder.remote.clone());
        // Its own directory, as the folder scan records it.
        let dir = jd_vfs::Vfs::directory_id(&device.fs, &root.join(name)).unwrap().unwrap();
        folder.synced_fingerprint = Some(jd_vfs::Fingerprint::of_directory(dir, 0));
        device.store.put_entry(&folder).unwrap();
    }
    let held_body = b"sealed on the server, held here outside its vault";
    device.fs.user_write("Plain/doc.txt", held_body);
    let fingerprint = jd_vfs::Vfs::fingerprint(&device.fs, &root.join("Plain/doc.txt")).unwrap();
    let held_id = EntityId::file(9_901);
    let mut held = fresh(held_id, Some(private), "out.txt", LocalStatus::Synced);
    held.is_encrypted = true;
    held.synced_placement = Some(Placement { parent: Some(plain), name: "doc.txt".into() });
    held.synced_fingerprint = fingerprint;
    held.synced_content = Some(ContentId { sha256: sha256_hex(held_body), size: held_body.len() as u64 });
    device.store.put_entry(&held).unwrap();

    let id = EntityId::file(arriving);
    let mut entry = fresh(id, Some(plain), "doc.txt", LocalStatus::PendingDownload);
    entry.remote_content = Some(ContentId { sha256: sha256_hex(incoming), size: incoming.len() as u64 });
    device.store.put_entry(&entry).unwrap();

    let report = do_one(&device, id, Action::Download);
    assert_eq!(report.done, 1, "the download should land");
    assert_eq!(device.fs.peek("Plain/doc.txt").unwrap(), incoming);

    let after = device.store.get_entry(held_id).unwrap().unwrap();
    let agreed = after.synced_placement.clone().expect("the held record keeps an agreement");
    assert!(
        agreed.parent == Some(plain) && agreed.name != "doc.txt",
        "the held record did not follow its file aside: {agreed:?}"
    );
    assert_eq!(
        device.fs.peek(&format!("Plain/{}", agreed.name)).as_deref(),
        Some(&held_body[..]),
        "the held record does not name where its file now is"
    );
    assert_eq!(after.remote, held.remote, "the held record's server side moved");
    let owed: Vec<_> = device
        .store
        .queued_ops()
        .unwrap()
        .into_iter()
        .filter(|op| op.entity == held_id || op.idempotency_key.contains("-owner-9901-"))
        .collect();
    assert!(owed.is_empty(), "a held record owes the server a move: {owed:?}");
    assert!(
        device.store.open_issues().unwrap().iter().any(|i| i.kind == "held_outside_the_vault" && i.entity == Some(held_id)),
        "the hold is not said: {:?}",
        device.store.open_issues().unwrap()
    );
}

// ---------------------------------------------------------------------------
// The executor acts only on the file it planned for
// (`specs/drive_file_identity.md`, T1-D). A swap in the pass -- after the scan
// read the disk and before the op runs -- puts another record's file at the
// path an op was planned against. Each op below stands down for the next scan
// rather than act on that file.
// ---------------------------------------------------------------------------

/// Two files trade names the way an application's Save As or a user's two
/// renames do: through a temp name.
fn swap_names(device: &Device, a: &str, b: &str) {
    device.fs.user_rename(a, ".swap.tmp");
    device.fs.user_rename(b, a);
    device.fs.user_rename(".swap.tmp", b);
}

/// A synced record of the file at `name`, knowing that file as its own.
fn owning(device: &Device, id: EntityId, name: &str) -> Entry {
    let mut e = fresh(id, None, name, LocalStatus::Synced);
    e.synced_placement = Some(Placement { parent: None, name: name.into() });
    let fp = device.fs.fingerprint_at(name).expect("the file stands there");
    e.synced_fingerprint = Some(fp);
    e.own_file = Some(fp.identity());
    e
}

/// The server deleted `gone.txt`; before its local trash ran, a swap put
/// another record's file at its path. Trashing by the path took that file,
/// and the file left at the other record's path read as its replacement
/// (kill2 75129). Only the record's own file goes to the trash.
#[test]
fn a_local_trash_takes_only_the_records_own_file() {
    let (_clock, _server, device) = world();
    device.fs.user_write("gone.txt", b"deleted on the server");
    device.fs.user_write("kept.txt", b"another record's file");
    let id = EntityId::file(1);
    let mut gone = owning(&device, id, "gone.txt");
    gone.remote_deleted = true;
    device.store.put_entry(&gone).unwrap();
    device.store.put_entry(&owning(&device, EntityId::file(2), "kept.txt")).unwrap();
    swap_names(&device, "gone.txt", "kept.txt");

    let report = do_one(&device, id, Action::TrashLocal);
    assert!(device.fs.trashed().is_empty(), "another record's file went to the trash: {:?}", device.fs.trashed());
    assert_eq!(device.fs.peek("gone.txt").as_deref(), Some(&b"another record's file"[..]));
    assert_eq!(device.fs.peek("kept.txt").as_deref(), Some(&b"deleted on the server"[..]));
    assert!(device.store.get_entry(id).unwrap().is_some(), "the record waits for the next scan");
    assert_eq!((report.done, report.overtaken), (0, 1), "the trash stands down");
}

/// The server renamed `a.txt` to `c.txt`; before the local move ran, a swap
/// put another record's file at `a.txt`. The move would have carried that
/// file to `c.txt` under this record's name. Only the record's own file is
/// moved.
/// The same with no births, where an id alone says which file is which, and
/// the file at the path a new one nobody owns yet: the user saved over the
/// record's file after the scan. The move stands down and carries nothing;
/// the next scan reads the save (hidden plat3 75419).
#[test]
fn a_local_move_without_births_carries_no_file_saved_over_its_own() {
    let (_clock, _server, device) = world();
    device.fs.hide_births(true);
    device.fs.user_write("a.txt", b"the file the server renamed");
    let id = EntityId::file(1);
    let mut moving = fresh(id, None, "c.txt", LocalStatus::Synced);
    moving.synced_placement = Some(Placement { parent: None, name: "a.txt".into() });
    let fp = device.fs.fingerprint_at("a.txt").expect("the file stands there");
    moving.synced_fingerprint = Some(fp);
    moving.own_file = Some(fp.identity());
    device.store.put_entry(&moving).unwrap();
    device.fs.user_remove("a.txt");
    device.fs.user_write("a.txt", b"saved over it, a new file");

    let report = do_one(
        &device,
        id,
        Action::ApplyRemoteMove { to: Placement { parent: None, name: "c.txt".into() }, agree_at: None },
    );
    assert!(device.fs.peek("c.txt").is_none(), "the file saved over it was carried to the new name");
    assert_eq!(device.fs.peek("a.txt").as_deref(), Some(&b"saved over it, a new file"[..]));
    assert_eq!((report.done, report.overtaken), (0, 1), "the move stands down");
}

#[test]
fn a_local_move_carries_only_the_records_own_file() {
    let (_clock, _server, device) = world();
    device.fs.user_write("a.txt", b"the file the server renamed");
    device.fs.user_write("b.txt", b"another record's file");
    let id = EntityId::file(1);
    let mut moving = owning(&device, id, "a.txt");
    moving.remote.name = "c.txt".into();
    device.store.put_entry(&moving).unwrap();
    device.store.put_entry(&owning(&device, EntityId::file(2), "b.txt")).unwrap();
    swap_names(&device, "a.txt", "b.txt");

    let report = do_one(
        &device,
        id,
        Action::ApplyRemoteMove { to: Placement { parent: None, name: "c.txt".into() }, agree_at: None },
    );
    assert!(device.fs.peek("c.txt").is_none(), "another record's file was carried to the new name");
    assert_eq!(device.fs.peek("a.txt").as_deref(), Some(&b"another record's file"[..]));
    assert_eq!(device.fs.peek("b.txt").as_deref(), Some(&b"the file the server renamed"[..]));
    assert_eq!((report.done, report.overtaken), (0, 1), "the move stands down");
}

/// A conflict sets this record's copy aside under a conflict name and hands
/// it the record's identity; a swap in the pass put another record's file at
/// the path. Only the record's own file is set aside.
#[test]
fn a_conflict_copy_sets_aside_only_the_records_own_file() {
    let (_clock, _server, device) = world();
    device.fs.user_write("a.txt", b"this record's edit");
    device.fs.user_write("b.txt", b"another record's file");
    let id = EntityId::file(1);
    device.store.put_entry(&owning(&device, id, "a.txt")).unwrap();
    device.store.put_entry(&owning(&device, EntityId::file(2), "b.txt")).unwrap();
    swap_names(&device, "a.txt", "b.txt");

    let report = do_one(&device, id, Action::PreserveLocalAs { name: "a (conflicted copy).txt".into(), parent: None });
    assert!(device.fs.peek("a (conflicted copy).txt").is_none(), "another record's file was set aside");
    assert_eq!(device.fs.peek("a.txt").as_deref(), Some(&b"another record's file"[..]));
    let records = device.store.every_entry().unwrap();
    assert_eq!(records.len(), 2, "no rescued record was minted: {records:?}");
    assert_eq!((report.done, report.overtaken), (0, 1), "the rescue stands down");
}

/// An upload opens its file once and reads everything from that handle. Here
/// the disk swaps two files of one size right after the upload's first look
/// at the path: read again by the path, the hash and the bytes sent were the
/// other file's, sent up as this record's next version under this record's
/// identity.
#[test]
fn an_upload_sends_the_file_it_checked_whatever_the_path_holds_by_then() {
    let (_clock, server, device) = world();
    let server_id = server.seed_file(None, "a.txt", b"the version the server has");
    let edit = b"this record's edit, going up";
    let other = b"another record's file, 28 by";
    assert_eq!(edit.len(), other.len(), "construction: one size, so only the bytes tell them apart");
    device.fs.user_write("a.txt", b"the version the server has");
    device.fs.user_write("b.txt", other);
    let id = EntityId::file(server_id);
    let mut entry = owning(&device, id, "a.txt");
    entry.synced_content = Some(ContentId {
        sha256: sha256_hex(b"the version the server has"),
        size: b"the version the server has".len() as u64,
    });
    device.store.put_entry(&entry).unwrap();
    device.fs.user_write("a.txt", edit);
    device.fs.between_reads("a.txt", |fs| {
        fs.user_rename("a.txt", ".swap.tmp");
        fs.user_rename("b.txt", "a.txt");
        fs.user_rename(".swap.tmp", "b.txt");
    });

    let report = do_one(&device, id, Action::UploadVersion);
    assert_eq!(device.fs.peek("a.txt").as_deref(), Some(&other[..]), "construction: the swap landed during the upload");
    let on_server = server.files().into_iter().find(|f| f.id == server_id).expect("the file is on the server");
    assert_ne!(on_server.sha256, sha256_hex(other), "another record's file went up as this record's version");
    assert_eq!(on_server.sha256, sha256_hex(edit), "the server's version is not the file the upload checked");
    assert_eq!(report.done, 1, "the upload goes through");
}

/// Adopting a match records the file's fingerprint beside the hash it
/// matched on: one handle, so the two are one file's. Here the disk swaps
/// after the first look; read again by the path, the hash was the other
/// file's -- the server's bytes -- recorded beside this file's fingerprint,
/// and the next scan would skip hashing a file whose bytes differ.
#[test]
fn an_adoption_records_the_fingerprint_of_the_file_it_hashed() {
    let (_clock, server, device) = world();
    let matching = b"the bytes the server has";
    let server_id = server.seed_file(None, "a.txt", matching);
    device.fs.user_write("a.txt", b"a different file, first at the path");
    device.fs.user_write("b.txt", matching);
    let id = EntityId::file(server_id);
    let mut entry = fresh(id, None, "a.txt", LocalStatus::PendingDownload);
    entry.remote_content = Some(ContentId { sha256: sha256_hex(matching), size: matching.len() as u64 });
    device.store.put_entry(&entry).unwrap();
    let first = device.fs.fingerprint_at("a.txt").unwrap();
    device.fs.between_reads("a.txt", |fs| {
        fs.user_rename("a.txt", ".swap.tmp");
        fs.user_rename("b.txt", "a.txt");
        fs.user_rename(".swap.tmp", "b.txt");
    });

    do_one(&device, id, Action::Adopt);
    let after = device.store.get_entry(id).unwrap().unwrap();
    assert_ne!(
        after.synced_fingerprint,
        Some(first),
        "the first file's fingerprint was recorded beside the other file's hash"
    );
}

/// A download meets a file saved at its name and never sent, and moves it
/// aside. The file's record goes with it, record first: it says where the
/// file now stands, and the file is never nobody's
/// (`specs/drive_file_ownership.md`, design 2). Left behind, the record
/// named the download's path while its file stood under the conflict name,
/// owned by nothing until the next scan.
#[test]
fn a_download_that_makes_room_takes_a_never_sent_record_along_with_its_file() {
    let (_clock, server, device) = world();
    let body = b"the server's file at this name";
    let file_id = server.seed_file(None, "a.txt", body);
    device.fs.user_write("a.txt", b"saved here, never sent");
    let mine = EntityId::file(device.store.next_provisional_id().unwrap());
    let mut never_sent = fresh(mine, None, "a.txt", LocalStatus::PendingUpload);
    never_sent.own_file = Some(device.fs.fingerprint_at("a.txt").unwrap().identity());
    device.store.put_entry(&never_sent).unwrap();
    let id = EntityId::file(file_id);
    let mut download = fresh(id, None, "a.txt", LocalStatus::PendingDownload);
    download.remote_content = Some(ContentId { sha256: sha256_hex(body), size: body.len() as u64 });
    device.store.put_entry(&download).unwrap();

    let report = do_one(&device, id, Action::Download);
    assert_eq!(report.done, 1);
    assert_eq!(device.fs.peek("a.txt").as_deref(), Some(&body[..]));
    let after = device.store.get_entry(mine).unwrap().expect("the never-sent record is kept");
    assert_eq!(
        device.fs.peek(&after.remote.name).as_deref(),
        Some(&b"saved here, never sent"[..]),
        "the record does not say where its file went: {:?}",
        after.remote
    );
    assert_eq!(jd_sim::scenario::files_nobody_owns(&device, &Default::default()), Vec::new());
}

/// A conflict copy's record is written before the file is renamed. Killed
/// in between, the copy's record already owns the file where it still
/// stands, and the step run again finishes the rename: one copy, one
/// record, never a second record minted for the same file
/// (`specs/drive_file_ownership.md`, design 2).
#[test]
fn a_conflict_copy_interrupted_before_its_rename_is_finished_not_minted_again() {
    let (_clock, _server, device) = world();
    device.fs.user_write("a.txt", b"this record's edit");
    let id = EntityId::file(1);
    let mut entry = owning(&device, id, "a.txt");
    let here = entry.own_file;
    // What the step writes before its rename.
    let copy_id = EntityId::file(device.store.next_provisional_id().unwrap());
    let mut copy = fresh(copy_id, None, "a (conflicted copy).txt", LocalStatus::PendingUpload);
    copy.own_file = here;
    entry.synced_fingerprint = None;
    entry.own_file = None;
    entry.status = LocalStatus::PendingDownload;
    device.store.put_entry(&copy).unwrap();
    device.store.put_entry(&entry).unwrap();

    let report = do_one(&device, id, Action::PreserveLocalAs { name: "a (conflicted copy).txt".into(), parent: None });
    assert_eq!(report.done, 1);
    assert_eq!(device.fs.peek("a (conflicted copy).txt").as_deref(), Some(&b"this record's edit"[..]));
    let records = device.store.every_entry().unwrap();
    assert_eq!(records.len(), 2, "a second record was minted for the copy: {records:?}");
    assert_eq!(jd_sim::scenario::files_nobody_owns(&device, &Default::default()), Vec::new());
}

/// An upload adopts the server file its own crashed attempt left under a
/// conflict name, and the disk follows that name. The file standing there
/// has the same bytes, and it is another record's own. Trashed as a
/// redundant copy, that record read its file's absence as the user deleting
/// it; it goes aside with its record instead (`specs/drive_file_ownership.md`,
/// design 2).
#[test]
fn a_blocker_with_the_same_bytes_is_trashed_only_if_nobody_else_owns_it() {
    let (_clock, server, device) = world();
    let bytes = b"one body, two records";
    server.seed_file(None, "a.txt", b"the file already at the name");
    let aside = jd_vfs::conflict_copy_name("a.txt", "2026-07-31", "laptop", 1);
    server.seed_file(None, &aside, bytes);
    let theirs = server.seed_file(None, "elsewhere.txt", bytes);
    device.fs.user_write("a.txt", bytes);
    device.fs.user_write(&aside, bytes);
    let mine = EntityId::file(device.store.next_provisional_id().unwrap());
    let mut uploading = fresh(mine, None, "a.txt", LocalStatus::PendingUpload);
    uploading.own_file = Some(device.fs.fingerprint_at("a.txt").unwrap().identity());
    device.store.put_entry(&uploading).unwrap();
    let other = EntityId::file(theirs);
    device.store.put_entry(&owning(&device, other, &aside)).unwrap();

    do_one(
        &device,
        mine,
        Action::UploadAsNew { placement: Placement { parent: None, name: "a.txt".into() } },
    );
    let after = device.store.get_entry(other).unwrap().expect("the other record is kept");
    let own = after.own_file.expect("it still knows its file");
    let stands = device
        .fs
        .all_paths()
        .into_iter()
        .any(|p| device.fs.fingerprint_at(&p).is_some_and(|f| f.identity() == own));
    assert!(stands, "another record's file went to the trash as a redundant copy");
    assert_eq!(jd_sim::scenario::files_nobody_owns(&device, &Default::default()), Vec::new());
}

/// A download finds its own bytes already standing at its path, owned by a
/// record saved there and never sent: its own earlier placement, or its own
/// upload whose answer was lost. The download takes the file in the same
/// step and the waiting record is forgotten: one record owns the file,
/// never two (`specs/drive_file_ownership.md`, design 1b).
#[test]
fn a_download_that_finds_its_own_bytes_takes_the_file_from_the_record_waiting_there() {
    let (_clock, server, device) = world();
    let body = b"the same bytes on both sides";
    let file_id = server.seed_file(None, "a.txt", body);
    device.fs.user_write("a.txt", body);
    let waiting = EntityId::file(device.store.next_provisional_id().unwrap());
    let mut record = fresh(waiting, None, "a.txt", LocalStatus::PendingUpload);
    record.own_file = Some(device.fs.fingerprint_at("a.txt").unwrap().identity());
    device.store.put_entry(&record).unwrap();
    let id = EntityId::file(file_id);
    let mut download = fresh(id, None, "a.txt", LocalStatus::PendingDownload);
    download.remote_content = Some(ContentId { sha256: sha256_hex(body), size: body.len() as u64 });
    device.store.put_entry(&download).unwrap();

    let report = do_one(&device, id, Action::Download);
    assert_eq!(report.done, 1);
    assert!(device.store.get_entry(waiting).unwrap().is_none(), "the waiting record still owns the file too");
    let after = device.store.get_entry(id).unwrap().unwrap();
    assert_eq!(after.own_file, record.own_file, "the download does not own the file it found");
    assert_eq!(jd_sim::scenario::files_nobody_owns(&device, &Default::default()), Vec::new());
}

/// A never-sent record's file, carried into another folder in the pass, is
/// set aside there by a download. The record does not follow it across: the
/// next scan does, and decides again whether it goes up sealed and whether
/// it is held there. Followed here, a file saved in a vault and carried out
/// was sent in the clear by the upload already queued for it (hostile2 74427;
/// `specs/drive_file_ownership.md`, design 2).
#[test]
fn a_never_sent_file_carried_into_another_folder_is_not_followed_there_by_a_make_room() {
    let (_clock, server, device) = world();
    let private = server.seed_encrypted_folder(None, "Private");
    let plain = server.seed_folder(None, "Plain");
    let incoming = b"the plain file the server has at this name";
    let arriving = server.seed_file(Some(plain), "doc.txt", incoming);
    let root = jd_vfs::Vfs::root(&device.fs).unwrap();
    for (id, name, encrypted) in [(private, "Private", true), (plain, "Plain", false)] {
        device.fs.user_mkdir(name);
        let mut folder = fresh(EntityId::folder(id), None, name, LocalStatus::Synced);
        folder.is_encrypted = encrypted;
        folder.synced_placement = Some(folder.remote.clone());
        let dir = jd_vfs::Vfs::directory_id(&device.fs, &root.join(name)).unwrap().unwrap();
        folder.synced_fingerprint = Some(jd_vfs::Fingerprint::of_directory(dir, 0));
        device.store.put_entry(&folder).unwrap();
    }
    // Saved in the vault, never sent, and carried into Plain in the pass.
    device.fs.user_write("Plain/doc.txt", b"saved in the vault, never sent");
    let mine = EntityId::file(device.store.next_provisional_id().unwrap());
    let mut never_sent = fresh(mine, Some(private), "new.txt", LocalStatus::PendingUpload);
    never_sent.is_encrypted = true;
    never_sent.own_file = Some(device.fs.fingerprint_at("Plain/doc.txt").unwrap().identity());
    device.store.put_entry(&never_sent).unwrap();
    let id = EntityId::file(arriving);
    let mut download = fresh(id, Some(plain), "doc.txt", LocalStatus::PendingDownload);
    download.remote_content = Some(ContentId { sha256: sha256_hex(incoming), size: incoming.len() as u64 });
    device.store.put_entry(&download).unwrap();

    do_one(&device, id, Action::Download);
    let after = device.store.get_entry(mine).unwrap().expect("kept");
    assert_eq!(after.remote.parent, Some(private), "followed across into a plain folder: {:?}", after.remote);
}

/// A sealed file never sent, whose own file the user moved out of a vault
/// subfolder before the server's trash of that subfolder reached here,
/// follows its file when the folder goes: kept, sealed, where it stands.
/// Forgotten with the folder, a trade had carried it onto a plain record's
/// path and its bytes went up as that record's version (plat3 75422).
#[test]
fn a_never_sent_sealed_file_moved_out_of_a_trashed_folder_follows_its_file() {
    let (clock, server, device) = world();
    let private = server.seed_encrypted_folder(None, "Private");
    let sub = server.seed_encrypted_folder(Some(private), "Sub");
    let root = jd_vfs::Vfs::root(&device.fs).unwrap();
    for (id, parent, name, path) in [(private, None, "Private", "Private"), (sub, Some(private), "Sub", "Private/Sub")] {
        device.fs.user_mkdir(path);
        let mut folder = fresh(EntityId::folder(id), parent, name, LocalStatus::Synced);
        folder.is_encrypted = true;
        folder.synced_placement = Some(folder.remote.clone());
        let dir = jd_vfs::Vfs::directory_id(&device.fs, &root.join(path)).unwrap().unwrap();
        folder.synced_fingerprint = Some(jd_vfs::Fingerprint::of_directory(dir, 0));
        device.store.put_entry(&folder).unwrap();
    }
    // Saved in the subfolder, never sent, and moved out to the root since.
    device.fs.user_write("out.txt", b"saved in the vault, never sent, moved out");
    let mine = EntityId::file(device.store.next_provisional_id().unwrap());
    let mut never_sent = fresh(mine, Some(sub), "draft.txt", LocalStatus::PendingUpload);
    never_sent.is_encrypted = true;
    never_sent.own_file = Some(device.fs.fingerprint_at("out.txt").unwrap().identity());
    device.store.put_entry(&never_sent).unwrap();
    // Another device trashes the subfolder on the server.
    let desk = Device::new("desk", &server, clock.clone(), 8);
    let mut on_desk = fresh(EntityId::folder(sub), Some(private), "Sub", LocalStatus::Synced);
    on_desk.is_encrypted = true;
    on_desk.synced_placement = Some(on_desk.remote.clone());
    desk.store.put_entry(&on_desk).unwrap();
    assert_eq!(do_one(&desk, EntityId::folder(sub), Action::TrashRemote).done, 1);

    do_one(&device, EntityId::folder(sub), Action::TrashLocal);
    let after = device.store.get_entry(mine).unwrap().expect("the record follows its file");
    assert_eq!(after.remote, Placement { parent: None, name: "out.txt".into() });
    assert!(after.is_encrypted, "still sealed");
}

/// A move whose rename landed on its first attempt, its reparent refused,
/// and the cycle's park then landed over it unheard -- the server holds the
/// file under the park in the old folder while the record still names the
/// rename. The retry asks the server where the file is, and renames out of
/// the park under a key of its own: under the rename's key, already used,
/// the server replays the old answer and renames nothing, and the file ended
/// at its new folder under the scratch name for good (hidden kill2 75122).
#[test]
fn a_retried_move_renames_out_of_a_park_that_landed_unheard() {
    let (clock, server, device) = world();
    let body = b"the file being moved";
    let folder = server.seed_folder(None, "F");
    let file = server.seed_file(Some(folder), "in.txt", body);
    let root = jd_vfs::Vfs::root(&device.fs).unwrap();
    device.fs.user_mkdir("F");
    let mut f = fresh(EntityId::folder(folder), None, "F", LocalStatus::Synced);
    f.synced_placement = Some(f.remote.clone());
    f.synced_fingerprint = Some(jd_vfs::Fingerprint::of_directory(jd_vfs::Vfs::directory_id(&device.fs, &root.join("F")).unwrap().unwrap(), 0));
    device.store.put_entry(&f).unwrap();
    // The user moved it to the root under a new name.
    device.fs.user_write("doc.txt", body);
    let id = EntityId::file(file);
    let mut e = fresh(id, Some(folder), "in.txt", LocalStatus::Synced);
    e.synced_placement = Some(e.remote.clone());
    e.synced_content = Some(ContentId { sha256: sha256_hex(body), size: body.len() as u64 });
    e.remote_content = e.synced_content.clone();
    device.store.put_entry(&e).unwrap();

    // First attempt: the rename lands, the reparent is refused.
    device.net.set_faults(NetFaults { refuse_before: Some("drive_move".into()), ..NetFaults::none() });
    let first = do_one(&device, id, Action::ApplyLocalMove { to: Placement { parent: None, name: "doc.txt".into() } });
    device.net.set_faults(NetFaults::none());
    assert_eq!(first.done, 0, "{first:?}");
    let op = device.store.queued_ops().unwrap().into_iter().find(|o| o.entity == id).expect("the move is still queued");
    assert!(op.attempts > 0);
    // The record as the next walk leaves it: the rename it asked for.
    let mut walked = device.store.get_entry(id).unwrap().unwrap();
    walked.remote = Placement { parent: Some(folder), name: "doc.txt".into() };
    device.store.put_entry(&walked).unwrap();
    // The cycle's park lands over it, its answer lost.
    let tag = device.store.park_tag(&op.idempotency_key).unwrap();
    let scratch = jd_core::order::tagged_swap_name(&tag, &op.idempotency_key);
    server.action("drive_rename", &serde_json::json!({ "entity_type": "file", "entity_id": file, "name": scratch })).expect("the park lands");

    clock.advance_secs(30 * 60);
    let now = device.now();
    run_queued(&env(&device, &now)).expect("run");
    let it = server.files().into_iter().find(|f| f.id == file).unwrap();
    assert_eq!((it.folder, it.name.as_str()), (None, "doc.txt"), "{:?}", server.tree());
}

/// A download lands in its folder's own directory. Folder P's record still
/// names the path where folder Q's directory now stands (P's own move off it
/// is agreed later in the batch); the download stands down instead of
/// writing P's file into Q, a folder the user never put it in (hidden
/// hostile2 74401).
#[test]
fn a_download_never_lands_in_another_folders_directory() {
    let (_clock, server, device) = world();
    device.fs.hide_births(true);
    let body = b"the file that belongs in P";
    let p = server.seed_folder(None, "P");
    let q = server.seed_folder(None, "Q");
    let file = server.seed_file(Some(p), "f.txt", body);
    let root = jd_vfs::Vfs::root(&device.fs).unwrap();
    device.fs.user_mkdir("X");
    device.fs.user_mkdir("Y");
    let dir_of = |name: &str| jd_vfs::Fingerprint::of_directory(jd_vfs::Vfs::directory_id(&device.fs, &root.join(name)).unwrap().unwrap(), 0);
    // P's record names X, but X is Q's directory; P's own stands at Y.
    let mut pe = fresh(EntityId::folder(p), None, "P", LocalStatus::Synced);
    pe.synced_placement = Some(Placement { parent: None, name: "X".into() });
    pe.synced_fingerprint = Some(dir_of("Y"));
    let mut qe = fresh(EntityId::folder(q), None, "Q", LocalStatus::Synced);
    qe.synced_placement = Some(Placement { parent: None, name: "X".into() });
    qe.synced_fingerprint = Some(dir_of("X"));
    device.store.put_entry(&pe).unwrap();
    device.store.put_entry(&qe).unwrap();
    let id = EntityId::file(file);
    let mut fe = fresh(id, Some(p), "f.txt", LocalStatus::PendingDownload);
    fe.remote_content = Some(ContentId { sha256: sha256_hex(body), size: body.len() as u64 });
    device.store.put_entry(&fe).unwrap();

    let report = do_one(&device, id, Action::Download);
    assert!(device.fs.peek("X/f.txt").is_none(), "P's file was written into Q's directory");
    assert_eq!((report.done, report.overtaken), (0, 1), "{report:?}");
}

/// A never-sent record's file was set aside since its upload was planned,
/// and its record says the aside. The upload was decided for the place it
/// left, so it stands down and sends nothing; the next pass decides from
/// where the file stands (`specs/drive_file_ownership.md`, design 2).
#[test]
fn an_upload_planned_before_its_file_was_set_aside_stands_down() {
    let (_clock, server, device) = world();
    device.fs.user_write("a (conflicted copy).txt", b"set aside since the plan");
    let mine = EntityId::file(device.store.next_provisional_id().unwrap());
    let mut never_sent = fresh(mine, None, "a (conflicted copy).txt", LocalStatus::PendingUpload);
    never_sent.own_file = Some(device.fs.fingerprint_at("a (conflicted copy).txt").unwrap().identity());
    device.store.put_entry(&never_sent).unwrap();

    let report = do_one(&device, mine, Action::UploadAsNew { placement: Placement { parent: None, name: "a.txt".into() } });
    assert_eq!(report.overtaken, 1, "{report:?}");
    assert!(server.files().is_empty(), "sent under the name planned for the place it left: {:?}", server.files());
}

/// A download's bytes are what its record has last seen: the agreement
/// writes `last_seen_sha`, so the scan never names the record by the bytes it
/// had before (a5's B2; `specs/drive_weak_volume_identity.md`, layer 1).
#[test]
fn a_download_records_the_bytes_it_placed_as_last_seen() {
    let (_clock, server, device) = world();
    let body = b"the version that just arrived";
    let file_id = server.seed_file(None, "r.txt", body);
    let id = EntityId::file(file_id);
    let mut entry = fresh(id, None, "r.txt", LocalStatus::PendingDownload);
    entry.last_seen_sha = Some(sha256_hex(b"what it held before"));
    device.store.put_entry(&entry).unwrap();
    assert_eq!(do_one(&device, id, Action::Download).done, 1);
    let after = device.store.get_entry(id).unwrap().unwrap();
    assert_eq!(after.last_seen_sha.as_deref(), Some(sha256_hex(body).as_str()));
}

/// A folder the server deleted, on a volume with no ids: a child whose file
/// is gone with the folder is not "moved out" to another record's copy of the
/// same bytes -- those bytes name two records, so they name neither, and no
/// second record is minted for the copy (a5's B3;
/// `specs/drive_file_ownership.md`, E1b).
#[test]
fn a_folder_trash_mints_no_record_for_another_records_copy() {
    let (clock, server, device) = world();
    device.fs.file_ids(jd_sim::FileIds::MountSession);
    let body = b"the same bytes in two places";
    let folder = server.seed_folder(None, "P");
    let child = server.seed_file(Some(folder), "a.txt", body);
    let copy = server.seed_file(None, "c.txt", body);
    let agreed = ContentId { sha256: sha256_hex(body), size: body.len() as u64 };
    let placed = |id: EntityId, parent: Option<i64>, name: &str| {
        let mut e = fresh(id, parent, name, LocalStatus::Synced);
        e.synced_placement = Some(e.remote.clone());
        if id.entity_type == jd_core::model::EntityType::File {
            e.synced_content = Some(agreed.clone());
            e.remote_content = Some(agreed.clone());
            e.last_seen_sha = Some(agreed.sha256.clone());
        }
        e
    };
    device.fs.user_mkdir("P");
    device.fs.user_write("c.txt", body);
    for e in [
        placed(EntityId::folder(folder), None, "P"),
        placed(EntityId::file(child), Some(folder), "a.txt"),
        placed(EntityId::file(copy), None, "c.txt"),
    ] {
        device.store.put_entry(&e).unwrap();
    }
    // Another device deletes the folder on the server.
    let desk = Device::new("desk", &server, clock.clone(), 8);
    desk.store.put_entry(&placed(EntityId::folder(folder), None, "P")).unwrap();
    assert_eq!(do_one(&desk, EntityId::folder(folder), Action::TrashRemote).done, 1);

    do_one(&device, EntityId::folder(folder), Action::TrashLocal);
    let files: Vec<EntityId> = device
        .store
        .every_entry()
        .unwrap()
        .into_iter()
        .filter(|e| e.id.entity_type == jd_core::model::EntityType::File)
        .map(|e| e.id)
        .collect();
    assert_eq!(files, vec![EntityId::file(copy)], "c.txt has one record");
}

/// A park never reads the file at its path as another record's by an id that
/// carries no birth: an id alone may be a recycled inode. A record never sent
/// whose own file is known only by id X, and the file standing at the park's
/// path carrying id X, say nothing about whose file it is -- that file is the
/// parked record's unsent edit, and the park stands down rather than disown
/// it. Read by the id alone, the edit was given up as the stranger's.
#[test]
fn a_park_never_reads_a_file_as_anothers_by_an_id_without_a_birth() {
    let (_clock, _server, device) = world();
    device.fs.user_write("x.txt", b"an edit nobody has sent");
    let root = jd_vfs::Vfs::root(&device.fs).unwrap();
    let here = jd_vfs::Vfs::fingerprint(&device.fs, &root.join("x.txt")).unwrap().expect("the file");
    assert!(here.identity().is_strong(), "construction: a volume with births");
    let id = EntityId::file(701);
    let mut entry = fresh(id, None, "x.txt", LocalStatus::Synced);
    entry.synced_placement = Some(entry.remote.clone());
    entry.synced_content = Some(ContentId { sha256: sha256_hex(b"what both sides last agreed"), size: 27 });
    device.store.put_entry(&entry).unwrap();
    let stranger = EntityId::file(device.store.next_provisional_id().unwrap());
    let mut never_sent = fresh(stranger, None, "x.txt", LocalStatus::PendingUpload);
    never_sent.own_file = Some(jd_vfs::FileIdentity { file_id: here.file_id, birth_ns: 0 });
    never_sent.last_seen_sha = Some(sha256_hex(b"some other bytes"));
    device.store.put_entry(&never_sent).unwrap();

    let report = do_one(
        &device,
        id,
        Action::UnmaterializeAndPark { reason: jd_vfs::UnsyncableReason::DuplicateName { with: "x.txt".into() } },
    );
    assert_eq!(report.done, 0, "{report:?}");
    let after = device.store.get_entry(id).unwrap().unwrap();
    assert!(!matches!(after.status, LocalStatus::Unsyncable(_)), "the unsent edit was disowned: {:?}", after.status);
    assert!(after.synced_placement.is_some(), "the record still holds its file");
    assert_eq!(device.fs.peek("x.txt").as_deref(), Some(&b"an edit nobody has sent"[..]));
}

/// A new file whose upload meets, under a conflict name, a holder with the
/// same bytes that this device already has -- its own file standing where it
/// lives -- is a second copy of that file, not a lost record of it, and it
/// lands beside as a file of its own. Folded into the holder, the copy kept no
/// record, was found again as new, walked the same conflict names to the same
/// holder and was folded in again, every pass (plat3 75417). RED without the
/// holder's own copy excluding the adoption.
#[test]
fn a_second_copy_of_a_file_this_device_has_is_never_folded_into_it() {
    let (_clock, server, device) = world();
    let copy = b"the same bytes, standing twice";
    server.seed_file(None, "c.txt", b"the server's c, another file");
    let holder_name = "c (conflicted copy 2026-07-31 from laptop).txt";
    let holder = EntityId::file(server.seed_file(None, holder_name, copy));
    device.fs.user_write(holder_name, copy);
    let root = jd_vfs::Vfs::root(&device.fs).unwrap();
    let held = jd_vfs::Vfs::fingerprint(&device.fs, &root.join(holder_name)).unwrap().expect("the holder's file");
    let mut h = fresh(holder, None, holder_name, LocalStatus::Synced);
    h.synced_placement = Some(h.remote.clone());
    h.synced_content = Some(ContentId { sha256: sha256_hex(copy), size: copy.len() as u64 });
    h.synced_fingerprint = Some(held);
    h.own_file = Some(held.identity());
    h.last_seen_sha = Some(sha256_hex(copy));
    device.store.put_entry(&h).unwrap();

    device.fs.user_write("c.txt", copy);
    let mine = jd_vfs::Vfs::fingerprint(&device.fs, &root.join("c.txt")).unwrap().expect("the new file");
    let id = EntityId::file(device.store.next_provisional_id().unwrap());
    let mut p = fresh(id, None, "c.txt", LocalStatus::PendingUpload);
    p.own_file = Some(mine.identity());
    p.last_seen_sha = Some(sha256_hex(copy));
    device.store.put_entry(&p).unwrap();

    let report = do_one(&device, id, Action::UploadAsNew { placement: Placement { parent: None, name: "c.txt".into() } });
    assert_eq!(report.done, 1, "{report:?}");
    let still = device.store.get_entry(holder).unwrap().unwrap();
    assert_eq!(still.own_file, Some(held.identity()), "the holder keeps its own file");
    let owners: Vec<_> = device
        .store
        .every_entry()
        .unwrap()
        .into_iter()
        .filter(|e| e.own_file == Some(mine.identity()))
        .collect();
    assert_eq!(owners.len(), 1, "the new file has no record of its own: {owners:?}");
    assert_ne!(owners[0].id, holder, "the new file was folded into the holder");
    assert!(!owners[0].id.is_provisional(), "the new file did not go up: {:?}", owners[0]);
    assert_eq!(server.tree().len(), 3, "the copy did not land beside: {:?}", server.tree());
}

/// The same second copy, with the holder's own file unreadable at the moment
/// the upload asks about it -- a sharing violation on Windows. Whether the
/// holder's file stands here is then unknown, and the upload waits to ask
/// again rather than reading unknown as no: read as no, the copy was folded
/// into the holder and left with no record. Once the file reads, the copy
/// lands beside. RED with an unreadable answer reading as no in
/// `holds_its_own_copy_here`.
#[test]
fn a_holder_that_cannot_be_read_is_never_taken_for_a_lost_record() {
    let (clock, server, device) = world();
    let copy = b"the same bytes, one of them locked";
    server.seed_file(None, "c.txt", b"the server's c, another file");
    let holder_name = "c (conflicted copy 2026-07-31 from laptop).txt";
    let holder = EntityId::file(server.seed_file(None, holder_name, copy));
    device.fs.user_write(holder_name, copy);
    let root = jd_vfs::Vfs::root(&device.fs).unwrap();
    let held = jd_vfs::Vfs::fingerprint(&device.fs, &root.join(holder_name)).unwrap().expect("the holder's file");
    let mut h = fresh(holder, None, holder_name, LocalStatus::Synced);
    h.synced_placement = Some(h.remote.clone());
    h.synced_content = Some(ContentId { sha256: sha256_hex(copy), size: copy.len() as u64 });
    h.synced_fingerprint = Some(held);
    h.own_file = Some(held.identity());
    h.last_seen_sha = Some(sha256_hex(copy));
    device.store.put_entry(&h).unwrap();

    device.fs.user_write("c.txt", copy);
    let mine = jd_vfs::Vfs::fingerprint(&device.fs, &root.join("c.txt")).unwrap().expect("the new file");
    let id = EntityId::file(device.store.next_provisional_id().unwrap());
    let mut p = fresh(id, None, "c.txt", LocalStatus::PendingUpload);
    p.own_file = Some(mine.identity());
    p.last_seen_sha = Some(sha256_hex(copy));
    device.store.put_entry(&p).unwrap();

    device.fs.fail_next(jd_sim::FsOp::Fingerprint, Some(holder_name), jd_sim::FailureKind::PermissionDenied, 1000);
    let report = do_one(&device, id, Action::UploadAsNew { placement: Placement { parent: None, name: "c.txt".into() } });
    assert_eq!(report.done, 0, "the copy was taken for the holder's lost record: {report:?}");
    assert_eq!(report.retrying, 1, "it should be waiting to ask again: {report:?}");
    assert_eq!(device.store.get_entry(id).unwrap().map(|e| e.own_file), Some(Some(mine.identity())), "the new file lost its record");
    assert_eq!(device.store.get_entry(holder).unwrap().unwrap().own_file, Some(held.identity()), "the holder keeps its own file");

    device.fs.clear_failures();
    clock.advance_secs(30 * 60);
    let now = device.now();
    let e = env(&device, &now);
    assert_eq!(run_queued(&e).unwrap().done, 1);
    let owners: Vec<_> = device
        .store
        .every_entry()
        .unwrap()
        .into_iter()
        .filter(|e| e.own_file == Some(mine.identity()))
        .collect();
    assert_eq!(owners.len(), 1, "the new file has no record of its own: {owners:?}");
    assert_ne!(owners[0].id, holder, "the new file was folded into the holder");
    assert!(!owners[0].id.is_provisional(), "the new file did not go up: {owners:?}");
    assert_eq!(server.tree().len(), 3, "the copy did not land beside: {:?}", server.tree());
}

/// The same on a disk whose ids are not identity (FAT and exFAT: ids 0 or a
/// position), where no record has an own file to ask: the holder's own file
/// stands here when the file at its path holds the bytes it last saw there,
/// as the scan reads it. Asked by identity alone, the holder read as having
/// nothing here, the copy was folded into it, and the new file kept no record.
/// RED without the bytes reading in `takes_the_uploaded_file`.
#[test]
fn a_second_copy_on_a_disk_without_file_identity_is_never_folded_into_its_holder() {
    for model in [jd_sim::FileIds::DirectorySlot, jd_sim::FileIds::DataCluster, jd_sim::FileIds::MountSession] {
        let (_clock, server, device) = world();
        device.fs.file_ids(model);
        let copy = b"the same bytes, standing twice";
        server.seed_file(None, "c.txt", b"the server's c, another file");
        let holder_name = "c (conflicted copy 2026-07-31 from laptop).txt";
        let holder = EntityId::file(server.seed_file(None, holder_name, copy));
        device.fs.user_write(holder_name, copy);
        let root = jd_vfs::Vfs::root(&device.fs).unwrap();
        let held = jd_vfs::Vfs::fingerprint(&device.fs, &root.join(holder_name)).unwrap().expect("the holder's file");
        let mut h = fresh(holder, None, holder_name, LocalStatus::Synced);
        h.synced_placement = Some(h.remote.clone());
        h.synced_content = Some(ContentId { sha256: sha256_hex(copy), size: copy.len() as u64 });
        h.synced_fingerprint = Some(held);
        h.own_file = Some(held.identity()).filter(|i| i.file_id != 0);
        h.last_seen_sha = Some(sha256_hex(copy));
        device.store.put_entry(&h).unwrap();
        device.fs.user_write("c.txt", copy);
        let id = EntityId::file(device.store.next_provisional_id().unwrap());
        let mut p = fresh(id, None, "c.txt", LocalStatus::PendingUpload);
        p.last_seen_sha = Some(sha256_hex(copy));
        device.store.put_entry(&p).unwrap();

        let report = do_one(&device, id, Action::UploadAsNew { placement: Placement { parent: None, name: "c.txt".into() } });
        assert_eq!(report.done, 1, "{model:?}: {report:?}");
        let files: Vec<Entry> = device
            .store
            .every_entry()
            .unwrap()
            .into_iter()
            .filter(|e| e.id.entity_type == jd_core::model::EntityType::File)
            .collect();
        assert_eq!(files.len(), 2, "{model:?}: the new file was folded into the holder: {files:?}");
        assert!(files.iter().all(|e| !e.id.is_provisional()), "{model:?}: the new file did not go up: {files:?}");
        assert_eq!(server.tree().len(), 3, "{model:?}: the copy did not land beside: {:?}", server.tree());
        assert_eq!(device.store.get_entry(holder).unwrap().unwrap().remote.name, holder_name, "{model:?}");
    }
}

/// A holder that is HELD -- its own file waits elsewhere on purpose, here for
/// a claimant waiting for a vault key -- cannot take an uploaded copy of its
/// bytes either (`pass::may_take_a_merged_file`), so an upload meeting it under
/// a conflict name lands beside: folded into it, the uploaded file could not
/// be handed over and was left with no record. The holder's own file is not
/// standing here, so only the hold says no. RED without the hold counting in
/// `holds_its_own_copy_here`.
#[test]
fn an_upload_meeting_a_held_holder_of_its_bytes_lands_beside() {
    let (_clock, server, device) = world();
    let copy = b"the same bytes, held for a vault";
    server.seed_file(None, "c.txt", b"the server's c, another file");
    let holder_name = "c (conflicted copy 2026-07-31 from laptop).txt";
    let holder = EntityId::file(server.seed_file(None, holder_name, copy));
    let mut h = fresh(holder, None, holder_name, LocalStatus::Synced);
    h.synced_placement = Some(h.remote.clone());
    h.synced_content = Some(ContentId { sha256: sha256_hex(copy), size: copy.len() as u64 });
    h.last_seen_sha = Some(sha256_hex(copy));
    device.store.put_entry(&h).unwrap();
    let claimant = EntityId::file(device.store.next_provisional_id().unwrap());
    let mut waiting = fresh(claimant, None, "sealed.txt", LocalStatus::PendingKey);
    waiting.is_encrypted = true;
    waiting.replaces = Some(holder);
    device.store.put_entry(&waiting).unwrap();
    assert!(device.store.is_held_by_a_provisional(holder).unwrap(), "construction: the holder is held");

    device.fs.user_write("c.txt", copy);
    let root = jd_vfs::Vfs::root(&device.fs).unwrap();
    let mine = jd_vfs::Vfs::fingerprint(&device.fs, &root.join("c.txt")).unwrap().expect("the new file");
    let id = EntityId::file(device.store.next_provisional_id().unwrap());
    let mut p = fresh(id, None, "c.txt", LocalStatus::PendingUpload);
    p.own_file = Some(mine.identity());
    p.last_seen_sha = Some(sha256_hex(copy));
    device.store.put_entry(&p).unwrap();

    let report = do_one(&device, id, Action::UploadAsNew { placement: Placement { parent: None, name: "c.txt".into() } });
    assert_eq!(report.done, 1, "{report:?}");
    let owner = device.store.every_entry().unwrap().into_iter().find(|e| e.own_file == Some(mine.identity()));
    let owner = owner.expect("the new file has no record of its own");
    assert_ne!(owner.id, holder, "the new file was folded into the held holder");
    assert!(!owner.id.is_provisional(), "the new file did not go up: {owner:?}");
    assert_eq!(server.tree().len(), 3, "the copy did not land beside: {:?}", server.tree());
}

/// One file standing at a parked holder's own path, its bytes already on the
/// server under that holder, goes up as ONE file: the bytes going up are read
/// from the holder's own path, so they are its file, not a second copy, on any
/// volume. A parked holder does not veto the upload, so the adoption meets it
/// at the upload's own path; read by bytes alone on a volume without identity,
/// the upload's own file matched the holder's last-seen bytes and one local
/// file became a second server file (reviewer probe rev7). RED without the
/// upload's path in `takes_the_uploaded_file`.
#[test]
fn one_file_at_a_parked_holders_own_path_goes_up_as_one_file() {
    let models: [(&str, Option<jd_sim::FileIds>); 4] = [
        ("strong", None),
        ("win", Some(jd_sim::FileIds::DirectorySlot)),
        ("mac", Some(jd_sim::FileIds::DataCluster)),
        ("linux", Some(jd_sim::FileIds::MountSession)),
    ];
    for (label, model) in models {
        for placed in [false, true] {
            let (_clock, server, device) = world();
            if let Some(m) = model {
                device.fs.file_ids(m);
            }
            let copy = b"one file, two records";
            let real = EntityId::file(server.seed_file(None, "c.txt", copy));
            device.fs.user_write("c.txt", copy);
            let root = jd_vfs::Vfs::root(&device.fs).unwrap();
            let mine = jd_vfs::Vfs::fingerprint(&device.fs, &root.join("c.txt")).unwrap().expect("the file");
            let mut r = fresh(real, None, "c.txt", LocalStatus::Unsyncable(jd_vfs::UnsyncableReason::DuplicateName { with: "c.txt".into() }));
            if placed {
                r.synced_placement = Some(r.remote.clone());
            }
            r.synced_content = Some(ContentId { sha256: sha256_hex(copy), size: copy.len() as u64 });
            r.last_seen_sha = Some(sha256_hex(copy));
            device.store.put_entry(&r).unwrap();
            let id = EntityId::file(device.store.next_provisional_id().unwrap());
            let mut p = fresh(id, None, "c.txt", LocalStatus::PendingUpload);
            p.own_file = Some(mine.identity()).filter(|i| i.file_id != 0);
            p.last_seen_sha = Some(sha256_hex(copy));
            device.store.put_entry(&p).unwrap();

            let report = do_one(&device, id, Action::UploadAsNew { placement: Placement { parent: None, name: "c.txt".into() } });
            assert_eq!(report.done, 1, "{label} placed={placed}: {report:?}");
            let files: Vec<EntityId> = device
                .store
                .every_entry()
                .unwrap()
                .into_iter()
                .filter(|e| e.id.entity_type == jd_core::model::EntityType::File)
                .map(|e| e.id)
                .collect();
            assert_eq!(files, vec![real], "{label} placed={placed}: one file, one record");
            assert_eq!(server.tree().len(), 1, "{label} placed={placed}: one file went up as two: {:?}", server.tree());
        }
    }
}

/// A HELD holder at the upload's own path: its own file waits elsewhere on
/// purpose (here for a claimant waiting for a vault key), so the file standing
/// at its path is another file, and the upload lands beside as a file of its
/// own. The hold is asked before the path.
#[test]
fn a_held_holder_at_the_uploads_own_path_is_still_another_file() {
    let (_clock, server, device) = world();
    let copy = b"the same bytes, held for a vault";
    let holder = EntityId::file(server.seed_file(None, "c.txt", copy));
    let mut h = fresh(holder, None, "c.txt", LocalStatus::Synced);
    h.synced_placement = Some(h.remote.clone());
    h.synced_content = Some(ContentId { sha256: sha256_hex(copy), size: copy.len() as u64 });
    h.last_seen_sha = Some(sha256_hex(copy));
    device.store.put_entry(&h).unwrap();
    let claimant = EntityId::file(device.store.next_provisional_id().unwrap());
    let mut waiting = fresh(claimant, None, "sealed.txt", LocalStatus::PendingKey);
    waiting.is_encrypted = true;
    waiting.replaces = Some(holder);
    device.store.put_entry(&waiting).unwrap();
    device.fs.user_write("c.txt", copy);
    let root = jd_vfs::Vfs::root(&device.fs).unwrap();
    let mine = jd_vfs::Vfs::fingerprint(&device.fs, &root.join("c.txt")).unwrap().expect("the new file");
    let id = EntityId::file(device.store.next_provisional_id().unwrap());
    let mut p = fresh(id, None, "c.txt", LocalStatus::PendingUpload);
    p.own_file = Some(mine.identity());
    p.last_seen_sha = Some(sha256_hex(copy));
    device.store.put_entry(&p).unwrap();

    let report = do_one(&device, id, Action::UploadAsNew { placement: Placement { parent: None, name: "c.txt".into() } });
    assert_eq!(report.done, 1, "{report:?}");
    let owner = device.store.every_entry().unwrap().into_iter().find(|e| e.own_file == Some(mine.identity()));
    let owner = owner.expect("the new file has no record of its own");
    assert_ne!(owner.id, holder, "the new file was folded into the held holder");
    assert!(!owner.id.is_provisional(), "the new file did not go up: {owner:?}");
    assert_eq!(server.tree().len(), 2, "the file did not land beside: {:?}", server.tree());
}

/// A folder parked off a contested name while its own directory stands at
/// another path is not disowned: it was moved, the park stands down with the
/// record untouched, and the next pass re-derives that rename by directory
/// identity. Disowned, its directory stood on with no record and was minted
/// as a new folder, a vault's sealed files with it (WP2's row 4; hostile2
/// 74424).
#[test]
fn a_folder_parked_while_its_directory_stands_elsewhere_keeps_it() {
    let (_clock, _server, device) = world();
    device.fs.user_mkdir("moved-here");
    device.fs.user_mkdir("contested");
    let mine = device.fs.file_id_of("moved-here").expect("a directory id");
    let id = EntityId::folder(501);
    let mut entry = fresh(id, None, "contested", LocalStatus::Synced);
    entry.synced_placement = Some(entry.remote.clone());
    entry.synced_fingerprint = Some(jd_vfs::Fingerprint::of_directory(mine, 0));
    device.store.put_entry(&entry).unwrap();

    let report = do_one(
        &device,
        id,
        Action::UnmaterializeAndPark { reason: jd_vfs::UnsyncableReason::DuplicateName { with: "contested".into() } },
    );
    assert_eq!((report.done, report.overtaken), (0, 1), "{report:?}");
    assert_eq!(device.store.get_entry(id).unwrap().unwrap(), entry, "the park stands down and changes nothing");
}

/// B2: and the passes after it keep the folder. The park used to take the
/// folder out of the contest under a scratch local name with no operation
/// open, which naming reads as an abandoned park: the next pass parked it
/// again for the reserved prefix and disowned it, its directory went up as a
/// new folder, and the folder went to the server's trash. RED with the
/// scratch name written. Run to quiet: which directory the record ends bound
/// to is the folder scan's call (here the path-first rule binds it to the
/// unrecorded directory at its agreed path), so only the record, its status
/// and the server's folder are asserted.
#[test]
fn a_folder_parked_while_its_directory_stands_elsewhere_is_kept_by_the_next_pass() {
    let (clock, server, device) = world();
    let folder = server.seed_folder(None, "contested");
    device.fs.user_mkdir("moved-here");
    device.fs.user_mkdir("contested");
    let mine = device.fs.file_id_of("moved-here").expect("a directory id");
    let id = EntityId::folder(folder);
    let mut entry = fresh(id, None, "contested", LocalStatus::Synced);
    entry.synced_placement = Some(entry.remote.clone());
    entry.synced_fingerprint = Some(jd_vfs::Fingerprint::of_directory(mine, 0));
    device.store.put_entry(&entry).unwrap();
    do_one(
        &device,
        id,
        Action::UnmaterializeAndPark { reason: jd_vfs::UnsyncableReason::DuplicateName { with: "contested".into() } },
    );

    let ctx = jd_core::reconcile::Context {
        date: "2026-07-31".into(),
        device_name: "laptop".into(),
        conflict_suffix: 1,
        personality: jd_vfs::Personality::linux(),
        trace: false,
    };
    let mut quiet = false;
    for _ in 0..10 {
        let now = device.now();
        let e: ExecEnv = env(&device, &now);
        let mut keys = device.key_source();
        let outcome = jd_core::pass::run_pass(&e, &ctx, jd_core::round::DeletePolicy::Guard, &mut keys).unwrap();
        if outcome.quiet() {
            quiet = true;
            break;
        }
        clock.advance_secs(20 * 60);
    }
    assert!(quiet, "the device never went quiet");

    let after = device.store.get_entry(id).unwrap().expect("the folder's record was dropped");
    assert!(!matches!(after.status, LocalStatus::Unsyncable(_)), "{:?}", after.status);
    assert!(after.synced_placement.is_some(), "the folder lost its agreement");
    let theirs = server.folders().into_iter().find(|f| f.id == folder).expect("the server's folder");
    assert!(!theirs.trashed, "the folder went to the server's trash");
}

/// A file parked off a contested name while its own file stands at another
/// path is not disowned: the user moved it, the park stands down with the
/// record untouched, and the next scan re-derives the move by the file's
/// identity. Two ways the agreed path can be empty of it: nothing there, or
/// another record's file there. Disowned, the moved file stood on with no
/// record, a rotation carried it onto another record's path, and the scan
/// read it as that record's edit -- one file's bytes uploaded as a version
/// of another (rig run 1873). RED without `keep_a_moved_file`.
#[test]
fn a_file_parked_while_its_own_file_stands_elsewhere_keeps_it() {
    for anothers_file_at_the_name in [false, true] {
        let label = if anothers_file_at_the_name { "another's file at the name" } else { "nothing at the name" };
        let (_clock, _server, device) = world();
        let body = b"this record's own bytes, moved by the user";
        device.fs.user_write("slot-2.dat", body);
        let root = jd_vfs::Vfs::root(&device.fs).unwrap();
        let mine = jd_vfs::Vfs::fingerprint(&device.fs, &root.join("slot-2.dat")).unwrap().expect("the moved file");
        assert!(mine.identity().is_strong(), "construction: a volume with births");
        let id = EntityId::file(1_873);
        let mut entry = fresh(id, None, "slot-1 (conflicted copy).dat", LocalStatus::Synced);
        entry.synced_placement = Some(Placement { parent: None, name: "slot-3.dat".into() });
        entry.synced_fingerprint = Some(mine);
        entry.own_file = Some(mine.identity());
        entry.synced_content = Some(ContentId { sha256: sha256_hex(body), size: body.len() as u64 });
        entry.last_seen_sha = Some(sha256_hex(body));
        device.store.put_entry(&entry).unwrap();
        if anothers_file_at_the_name {
            let theirs_body = b"the other record's bytes, agreed at slot-3";
            device.fs.user_write("slot-3.dat", theirs_body);
            let theirs_fp = jd_vfs::Vfs::fingerprint(&device.fs, &root.join("slot-3.dat")).unwrap().expect("their file");
            let mut theirs = fresh(EntityId::file(1_874), None, "slot-3.dat", LocalStatus::Synced);
            theirs.synced_placement = Some(theirs.remote.clone());
            theirs.synced_fingerprint = Some(theirs_fp);
            theirs.own_file = Some(theirs_fp.identity());
            theirs.synced_content = Some(ContentId { sha256: sha256_hex(theirs_body), size: theirs_body.len() as u64 });
            theirs.last_seen_sha = Some(sha256_hex(theirs_body));
            device.store.put_entry(&theirs).unwrap();
        }

        let report = do_one(
            &device,
            id,
            Action::UnmaterializeAndPark { reason: jd_vfs::UnsyncableReason::DuplicateName { with: "slot-3.dat".into() } },
        );
        assert_eq!((report.done, report.overtaken), (0, 1), "{label}: {report:?}");
        let after = device.store.get_entry(id).unwrap().unwrap();
        assert_eq!(after.own_file, Some(mine.identity()), "{label}: the record forgot its own file");
        assert_eq!(after, entry, "{label}: the park stands down and changes nothing");
        assert_eq!(device.fs.peek("slot-2.dat").as_deref(), Some(&body[..]), "{label}: the moved file is untouched");
    }
}

/// The other side of the same rule: a record whose own file stands nowhere on
/// this disk has nothing to keep, and the park disowns it as it always did.
#[test]
fn a_file_parked_whose_own_file_stands_nowhere_is_disowned() {
    let (_clock, _server, device) = world();
    let body = b"bytes that left this disk";
    device.fs.user_write("gone.dat", body);
    let root = jd_vfs::Vfs::root(&device.fs).unwrap();
    let was = jd_vfs::Vfs::fingerprint(&device.fs, &root.join("gone.dat")).unwrap().expect("the file");
    device.fs.user_remove("gone.dat");
    let id = EntityId::file(1_875);
    let mut entry = fresh(id, None, "slot-1 (conflicted copy).dat", LocalStatus::Synced);
    entry.synced_placement = Some(Placement { parent: None, name: "slot-3.dat".into() });
    entry.synced_fingerprint = Some(was);
    entry.own_file = Some(was.identity());
    entry.synced_content = Some(ContentId { sha256: sha256_hex(body), size: body.len() as u64 });
    device.store.put_entry(&entry).unwrap();

    let report = do_one(
        &device,
        id,
        Action::UnmaterializeAndPark { reason: jd_vfs::UnsyncableReason::DuplicateName { with: "slot-3.dat".into() } },
    );
    assert_eq!(report.done, 1, "{report:?}");
    let after = device.store.get_entry(id).unwrap().unwrap();
    assert!(matches!(after.status, LocalStatus::Unsyncable(_)), "{:?}", after.status);
    assert!(after.synced_placement.is_none() && after.own_file.is_none(), "{after:?}");
}

/// R1881's executor half: a download for a record whose own file stands away
/// from its agreed path -- moved there by a race's kept half, not yet read by
/// a scan -- replaces that file where it stands, and makes no second copy.
#[test]
fn a_download_replaces_the_records_own_file_where_it_stands() {
    let (_clock, server, device) = world();
    let newer = b"the server's newer bytes";
    let file = server.seed_file(None, "agreed.txt", newer);
    device.fs.user_mkdir("Moved");
    device.fs.user_write("Moved/agreed.txt", b"the older bytes");
    let root = jd_vfs::Vfs::root(&device.fs).unwrap();
    let fp = jd_vfs::Vfs::fingerprint(&device.fs, &root.join("Moved/agreed.txt")).unwrap().unwrap();
    let id = EntityId::file(file);
    let mut e = fresh(id, None, "agreed.txt", LocalStatus::Synced);
    e.synced_placement = Some(e.remote.clone());
    e.synced_fingerprint = Some(fp);
    e.own_file = Some(fp.identity());
    e.synced_content = Some(ContentId { sha256: sha256_hex(b"the older bytes"), size: 15 });
    e.remote_content = Some(ContentId { sha256: sha256_hex(newer), size: newer.len() as u64 });
    device.store.put_entry(&e).unwrap();
    // A stranger's file at the agreed path: another record's, which the
    // download must not touch.
    let stranger = b"another file's bytes";
    device.fs.user_write("agreed.txt", stranger);
    let report = do_one(&device, id, Action::Download);
    assert_eq!(report.done, 1, "{report:?}");
    assert_eq!(device.fs.peek("Moved/agreed.txt").as_deref(), Some(&newer[..]), "the own file was not replaced where it stands");
    assert_eq!(device.fs.peek("agreed.txt").as_deref(), Some(&stranger[..]), "the stranger at the agreed path was touched");
}

/// B5: a vault folder parked while a plain file the user has just dragged into
/// it stands inside, owned by a record the folder's chain does not reach. The
/// park waits for the scan to follow the drag, says so, and trashes nothing.
/// Taken to the trash with the directory, the file's record read as deleted
/// by the user next pass and the delete went to the server. RED without the
/// stranger check.
#[test]
fn a_folder_park_waits_for_a_file_the_user_moved_in() {
    let (_clock, server, device) = world();
    let body = b"the user's file, moved into the folder";
    let folder = server.seed_encrypted_folder(None, "contested");
    let file = server.seed_file(None, "x.txt", body);
    device.fs.user_mkdir("contested");
    device.fs.user_write("contested/x.txt", body);
    let root = jd_vfs::Vfs::root(&device.fs).unwrap();
    let fp = jd_vfs::Vfs::fingerprint(&device.fs, &root.join("contested/x.txt")).unwrap().unwrap();
    let dir = device.fs.file_id_of("contested").unwrap();
    let mut f = fresh(EntityId::folder(folder), None, "contested", LocalStatus::Synced);
    f.is_encrypted = true;
    f.synced_placement = Some(f.remote.clone());
    f.synced_fingerprint = Some(jd_vfs::Fingerprint::of_directory(dir, 0));
    device.store.put_entry(&f).unwrap();
    let mut x = fresh(EntityId::file(file), None, "x.txt", LocalStatus::Synced);
    let content = ContentId { sha256: sha256_hex(body), size: body.len() as u64 };
    x.synced_placement = Some(x.remote.clone());
    x.synced_fingerprint = Some(fp);
    x.own_file = Some(fp.identity());
    x.synced_content = Some(content.clone());
    x.remote_content = Some(content);
    x.last_seen_sha = Some(sha256_hex(body));
    device.store.put_entry(&x).unwrap();

    let report = do_one(
        &device,
        EntityId::folder(folder),
        Action::UnmaterializeAndPark { reason: jd_vfs::UnsyncableReason::CaseClash { with: "Contested".into() } },
    );
    assert_eq!(report.retrying, 1, "{report:?}");
    assert!(device.fs.trashed().is_empty(), "{:?}", device.fs.trashed());
    assert_eq!(device.fs.peek("contested/x.txt").as_deref(), Some(&body[..]));
    let waits: Vec<String> = device
        .store
        .open_issues()
        .unwrap()
        .into_iter()
        .filter(|i| i.kind == "park_waits")
        .map(|i| i.detail)
        .collect();
    assert!(waits.iter().any(|d| d.contains("x.txt was moved in here")), "{waits:?}");
}

/// While a park for an entry is open, nothing places that entry under the
/// name the park refuses: a move that ran beside a waiting park landed on the
/// name refused (B6). A move to another name still runs -- it is what ends a
/// clash read against an agreement the disk has left behind (rig run 1873).
#[test]
fn nothing_places_an_entry_while_its_park_is_open() {
    let (_clock, server, device) = world();
    let folder = server.seed_folder(None, "notes");
    device.fs.user_mkdir("Work");
    device.fs.user_mkdir("Notes");
    let mut f = fresh(EntityId::folder(folder), None, "notes", LocalStatus::Synced);
    f.synced_placement = Some(Placement { parent: None, name: "Work".into() });
    f.synced_fingerprint = Some(jd_vfs::Fingerprint::of_directory(device.fs.file_id_of("Work").unwrap(), 0));
    device.store.put_entry(&f).unwrap();
    // A park that is still waiting, queued ahead of the move.
    let park = plan(
        vec![PlanItem::new(
            EntityId::folder(folder),
            Action::UnmaterializeAndPark { reason: jd_vfs::UnsyncableReason::DuplicateName { with: "notes".into() } },
            0,
        )],
        &jd_vfs::Personality::linux(),
        &jd_core::order::FolderParents::default(),
    );
    device.fs.user_mkdir("notes");
    let mv = plan(
        vec![PlanItem::new(
            EntityId::folder(folder),
            Action::ApplyRemoteMove { to: Placement { parent: None, name: "notes".into() }, agree_at: None },
            0,
        )],
        &jd_vfs::Personality::linux(),
        &jd_core::order::FolderParents::default(),
    );
    {
        let mut keys = device.key_source();
        journal(&device.store, &park, &mut keys).unwrap();
        journal(&device.store, &mv, &mut keys).unwrap();
    }
    let now = device.now();
    let e: ExecEnv = env(&device, &now);
    let mover = device.store.queued_ops().unwrap().into_iter().find(|o| o.kind == "move_local").unwrap();
    let outcome = jd_core::execute::run_one(&e, &mover).unwrap();
    assert!(matches!(outcome, OpOutcome::Overtaken(ref why) if why.contains("a park for this entry is open")), "{outcome:?}");
    assert!(device.fs.exists("Work"), "the folder moved while its park was open");

    // A move to a name the park does not refuse is not held.
    let elsewhere = plan(
        vec![PlanItem::new(
            EntityId::folder(folder),
            Action::ApplyRemoteMove { to: Placement { parent: None, name: "elsewhere".into() }, agree_at: None },
            0,
        )],
        &jd_vfs::Personality::linux(),
        &jd_core::order::FolderParents::default(),
    );
    {
        let mut keys = device.key_source();
        journal(&device.store, &elsewhere, &mut keys).unwrap();
    }
    let mover = device
        .store
        .queued_ops()
        .unwrap()
        .into_iter()
        .find(|o| o.kind == "move_local" && o.params.contains("elsewhere"))
        .unwrap();
    let outcome = jd_core::execute::run_one(&e, &mover).unwrap();
    assert!(!matches!(outcome, OpOutcome::Overtaken(ref why) if why.contains("a park for this entry is open")), "{outcome:?}");
}

/// B3, the exec half: a disk that refuses a name the personality thinks it
/// can hold (an eCryptfs home, an SMB share) is not retried. The move stands
/// down, the refusal is written down under the name the server gives the
/// entry, and the next pass parks it. Retried, it was refused every pass, for
/// ever, with nothing said. RED with the refusal classified as a retry.
#[test]
fn a_name_the_disk_refuses_is_written_down_not_retried() {
    let (_clock, server, device) = world();
    let body = b"held under a name the disk will refuse";
    let file = server.seed_file(None, "refused-here.dat", body);
    device.fs.user_write("x.dat", body);
    let root = jd_vfs::Vfs::root(&device.fs).unwrap();
    let fp = jd_vfs::Vfs::fingerprint(&device.fs, &root.join("x.dat")).unwrap().unwrap();
    let id = EntityId::file(file);
    let mut e = fresh(id, None, "refused-here.dat", LocalStatus::Synced);
    let content = ContentId { sha256: sha256_hex(body), size: body.len() as u64 };
    e.synced_placement = Some(Placement { parent: None, name: "x.dat".into() });
    e.synced_fingerprint = Some(fp);
    e.own_file = Some(fp.identity());
    e.synced_content = Some(content.clone());
    e.remote_content = Some(content);
    device.store.put_entry(&e).unwrap();
    device.fs.fail_next(jd_sim::FsOp::Rename, None, jd_sim::FailureKind::NameRefused, 1);

    let report = do_one(&device, id, Action::ApplyRemoteMove { to: Placement { parent: None, name: "refused-here.dat".into() }, agree_at: None });
    assert_eq!((report.retrying, report.overtaken), (0, 1), "{report:?}");
    let refused: Vec<String> = device
        .store
        .open_issues()
        .unwrap()
        .into_iter()
        .filter(|i| i.kind == jd_core::naming::NAME_REFUSED && i.entity == Some(id))
        .map(|i| i.detail)
        .collect();
    assert_eq!(refused, vec!["refused-here.dat".to_string()]);

    let ctx = jd_core::reconcile::Context {
        date: "2026-07-31".into(),
        device_name: "laptop".into(),
        conflict_suffix: 1,
        personality: jd_vfs::Personality::linux(),
        trace: false,
    };
    let now = device.now();
    let env_ = env(&device, &now);
    let mut keys = device.key_source();
    jd_core::pass::run_pass(&env_, &ctx, jd_core::round::DeletePolicy::Guard, &mut keys).unwrap();
    let after = device.store.get_entry(id).unwrap().unwrap();
    assert!(matches!(after.status, LocalStatus::Unsyncable(jd_vfs::UnsyncableReason::NameTooLong { .. })), "{:?}", after.status);
}

/// B1 residual: a second disk mounted inside the sync folder, and the server
/// moving a file onto it. A rename never crosses from one disk to another, so
/// the move was retried on the backoff for ever with nothing said (traced on
/// the mini, a disk image mounted inside a real root). Withdrawn, held and
/// said once, naming the disk; the file stays where it is, and a different
/// file already at its name on that disk is not set aside for a move that
/// cannot happen. RED with the move read as a retry.
#[test]
fn a_move_onto_another_disk_inside_the_root_is_held_and_said_not_retried() {
    let (_clock, server, device) = world();
    let disk = server.seed_folder(None, "Disk");
    let body = b"stays on the root's own disk";
    let file = server.seed_file(None, "a.txt", body);
    device.fs.user_mkdir("Disk");
    device.fs.mount_another_disk("Disk");
    device.fs.user_write("a.txt", body);
    device.fs.user_write("Disk/a.txt", b"a different file, never synced");
    let root = jd_vfs::Vfs::root(&device.fs).unwrap();
    let fp = jd_vfs::Vfs::fingerprint(&device.fs, &root.join("a.txt")).unwrap().unwrap();
    let mut folder = fresh(EntityId::folder(disk), None, "Disk", LocalStatus::Synced);
    folder.synced_placement = Some(folder.remote.clone());
    device.store.put_entry(&folder).unwrap();
    let id = EntityId::file(file);
    let mut e = fresh(id, Some(disk), "a.txt", LocalStatus::Synced);
    let content = ContentId { sha256: sha256_hex(body), size: body.len() as u64 };
    e.synced_placement = Some(Placement { parent: None, name: "a.txt".into() });
    e.synced_fingerprint = Some(fp);
    e.own_file = Some(fp.identity());
    e.synced_content = Some(content.clone());
    e.remote_content = Some(content);
    device.store.put_entry(&e).unwrap();

    let onto_the_disk = Action::ApplyRemoteMove { to: Placement { parent: Some(disk), name: "a.txt".into() }, agree_at: None };
    let report = do_one(&device, id, onto_the_disk);
    assert_eq!((report.retrying, report.withdrawn), (0, 1), "{report:?}");
    assert!(device.store.queued_ops().unwrap().is_empty(), "nothing is left to retry");
    let said: Vec<String> = device
        .store
        .open_issues()
        .unwrap()
        .into_iter()
        .filter(|i| i.entity == Some(id))
        .map(|i| i.detail)
        .collect();
    assert_eq!(said.len(), 1, "{said:?}");
    assert!(said[0].contains("/sync/a.txt stays where it is, not at /sync/Disk/a.txt: /sync/Disk is a separate disk"), "{said:?}");
    assert_eq!(device.fs.peek("a.txt").as_deref(), Some(&body[..]), "the file stays where it is");
    assert_eq!(
        device.fs.peek("Disk/a.txt").as_deref(),
        Some(&b"a different file, never synced"[..]),
        "the file at its name on the other disk was set aside: {:?}",
        device.fs.all_paths()
    );
    assert_eq!(device.fs.all_paths().len(), 3, "{:?}", device.fs.all_paths());
    assert_eq!(device.store.refusals().unwrap().len(), 1, "held, so the next pass does not ask again");
}

/// The simulated mount follows a Mac: the folder a disk is mounted at
/// renames like any folder and the disk goes with it, and a move onto it
/// under its new name is refused naming the new name. Under the mount it is
/// one disk: a rename inside it is an ordinary rename.
#[test]
fn a_simulated_mount_point_renames_and_its_disk_goes_with_it() {
    let (_clock, _server, device) = world();
    device.fs.user_mkdir("Disk");
    device.fs.user_mkdir("Disk/In");
    device.fs.mount_another_disk("Disk");
    device.fs.user_write("a.txt", b"on the root's disk");
    device.fs.user_write("Disk/b.txt", b"on the other disk");
    let at = |p: &str| std::path::PathBuf::from("/sync").join(p);
    jd_vfs::Vfs::rename(&device.fs, &at("Disk/b.txt"), &at("Disk/In/b.txt")).expect("a rename within one disk");
    jd_vfs::Vfs::rename(&device.fs, &at("Disk"), &at("Disk2")).expect("the mount point itself renames");
    assert_eq!(jd_vfs::Vfs::crosses_a_disk(&device.fs, &at("a.txt"), &at("Disk2/a.txt")), Some(at("Disk2")));
    assert_eq!(jd_vfs::Vfs::crosses_a_disk(&device.fs, &at("Disk2/In/b.txt"), &at("b.txt")), Some(at("Disk2")));
    match jd_vfs::Vfs::rename(&device.fs, &at("a.txt"), &at("Disk2/a.txt")) {
        Err(jd_vfs::VfsError::OtherVolume { mount, .. }) => assert_eq!(mount, at("Disk2")),
        other => panic!("{other:?}"),
    }
    assert_eq!(jd_vfs::Vfs::crosses_a_disk(&device.fs, &at("a.txt"), &at("c.txt")), None);
}

/// B4's guard: a download for a record that already agrees with the server's
/// head, its own file standing here, fetches nothing and stands down.
#[test]
fn a_download_stands_down_when_the_record_already_holds_the_head() {
    let (_clock, server, device) = world();
    let body = b"already here";
    let file = server.seed_file(None, "kept.txt", body);
    device.fs.user_write("kept.txt", body);
    let root = jd_vfs::Vfs::root(&device.fs).unwrap();
    let fp = jd_vfs::Vfs::fingerprint(&device.fs, &root.join("kept.txt")).unwrap().unwrap();
    let id = EntityId::file(file);
    let mut e = fresh(id, None, "kept.txt", LocalStatus::Synced);
    let content = ContentId { sha256: sha256_hex(body), size: body.len() as u64 };
    e.synced_placement = Some(e.remote.clone());
    e.synced_fingerprint = Some(fp);
    e.own_file = Some(fp.identity());
    e.synced_content = Some(content.clone());
    e.remote_content = Some(content);
    device.store.put_entry(&e).unwrap();
    let report = do_one(&device, id, Action::Download);
    assert_eq!((report.done, report.overtaken), (0, 1), "{report:?}");
    let after = device.store.get_entry(id).unwrap().unwrap();
    assert_eq!(after.own_file, Some(fp.identity()), "the record was rebound");
}

/// The same on a USB stick, where neither a file nor a directory has an id:
/// the aside's folder is found by the records' paths, and the held record
/// follows its file there. Asked of the directory id alone, nothing followed,
/// and the aside was minted a new PLAIN file and sent in the clear (FAT
/// hostile2 74403). RED without the path fallback in `aside_placement`.
#[test]
fn a_held_file_set_aside_by_a_download_on_a_usb_stick_keeps_its_record() {
    let (_clock, server, device) = world();
    device.fs.file_ids(jd_sim::FileIds::MountSession);
    let private = server.seed_encrypted_folder(None, "Private");
    let plain = server.seed_folder(None, "Plain");
    let incoming = b"the plain file the server has at this name";
    let arriving = server.seed_file(Some(plain), "doc.txt", incoming);

    for (id, name, encrypted) in [(private, "Private", true), (plain, "Plain", false)] {
        device.fs.user_mkdir(name);
        let mut folder = fresh(EntityId::folder(id), None, name, LocalStatus::Synced);
        folder.is_encrypted = encrypted;
        folder.synced_placement = Some(folder.remote.clone());
        device.store.put_entry(&folder).unwrap();
    }
    let held_body = b"sealed on the server, held here outside its vault";
    device.fs.user_write("Plain/doc.txt", held_body);
    let root = jd_vfs::Vfs::root(&device.fs).unwrap();
    let fingerprint = jd_vfs::Vfs::fingerprint(&device.fs, &root.join("Plain/doc.txt")).unwrap();
    assert_eq!(fingerprint.map(|f| f.file_id), Some(0), "construction: the stick shows no ids");
    let held_id = EntityId::file(9_902);
    let mut held = fresh(held_id, Some(private), "out.txt", LocalStatus::Synced);
    held.is_encrypted = true;
    held.synced_placement = Some(Placement { parent: Some(plain), name: "doc.txt".into() });
    held.synced_fingerprint = fingerprint;
    held.synced_content = Some(ContentId { sha256: sha256_hex(held_body), size: held_body.len() as u64 });
    held.last_seen_sha = Some(sha256_hex(held_body));
    device.store.put_entry(&held).unwrap();

    let id = EntityId::file(arriving);
    let mut entry = fresh(id, Some(plain), "doc.txt", LocalStatus::PendingDownload);
    entry.remote_content = Some(ContentId { sha256: sha256_hex(incoming), size: incoming.len() as u64 });
    device.store.put_entry(&entry).unwrap();

    let report = do_one(&device, id, Action::Download);
    assert_eq!(report.done, 1, "the download should land");
    assert_eq!(device.fs.peek("Plain/doc.txt").unwrap(), incoming);

    let after = device.store.get_entry(held_id).unwrap().unwrap();
    let agreed = after.synced_placement.clone().expect("the held record keeps an agreement");
    assert!(
        agreed.parent == Some(plain) && agreed.name != "doc.txt",
        "the held record did not follow its file aside: {agreed:?}"
    );
    assert_eq!(
        device.fs.peek(&format!("Plain/{}", agreed.name)).as_deref(),
        Some(&held_body[..]),
        "the held record does not name where its file now is"
    );
    assert_eq!(after.remote, held.remote, "the held record's server side moved");
}

/// A leaving folder's park killed after its record and before its rename:
/// the record says the scratch name, the directory still stands at the
/// folder's own, and the folder's trash is still on the list. The create
/// that comes for the name finishes the park and makes a directory of its
/// own, rather than taking the one the record has already given away
/// (B-E1).
#[test]
fn a_create_finishes_a_leaving_folders_park_killed_before_its_rename() {
    let (_clock, _server, device) = world();
    device.fs.user_mkdir("Shared");
    device.fs.user_write("Shared/kept.txt", b"in the leaving folder");
    let park = ".jd-swap-00000000-park";
    let old = EntityId::folder(501);
    let mut leaving = fresh(old, None, "Shared", LocalStatus::Synced);
    leaving.synced_placement = Some(Placement { parent: None, name: "Shared".into() });
    leaving.remote_deleted = true;
    leaving.local_name = Some(park.into());
    device.store.put_entry(&leaving).unwrap();
    device.store.queue_op("trash_local", old, "{}", "key-trash").unwrap();

    let new = EntityId::folder(502);
    device.store.put_entry(&fresh(new, None, "Shared", LocalStatus::PendingDownload)).unwrap();
    let op_id = device
        .store
        .queue_op("create_local_folder", new, &serde_json::json!({ "parent": null, "name": "Shared" }).to_string(), "key-mkdir")
        .unwrap();
    let now = device.now();
    let e = env(&device, &now);
    let op = device.store.queued_ops().unwrap().into_iter().find(|o| o.op_id == op_id).unwrap();
    let outcome = jd_core::execute::run_one(&e, &op).unwrap();

    assert!(matches!(outcome, OpOutcome::Done), "{outcome:?}");
    assert_eq!(device.fs.peek(&format!("{park}/kept.txt")).as_deref(), Some(&b"in the leaving folder"[..]), "the park was not finished: {:?}", device.fs.all_paths());
    assert!(device.fs.exists("Shared") && !device.fs.exists("Shared/kept.txt"), "the new folder took the leaving one's directory: {:?}", device.fs.all_paths());
}

/// The arm beside it: the server has moved the file too, and something that
/// is staying holds the server's placement here -- a file held outside its
/// vault. A move race goes to the server, so the file is due there whatever
/// the user's move says, and standing down, the park was judged again every
/// pass for ever (hostile2 84411). It acts on the record's own file where it
/// stands, as it does for a name the disk cannot hold: holding the agreed
/// bytes, the moved copy goes to the OS trash and the record is parked; the
/// held file is untouched. A file never sent at that name gives it up by
/// itself -- it goes up under a name of its own -- and there the park stands
/// down as before.
#[test]
fn a_file_parked_at_a_taken_server_placement_gives_up_its_moved_copy_only_for_a_holder_that_stays() {
    for staying in [true, false] {
        let label = if staying { "a held file at the name" } else { "a file never sent at the name" };
        let (_clock, _server, device) = world();
        let body = b"this record's own bytes, moved by the user";
        let holder = b"what stands at the server's name here";
        device.fs.user_write("slot-2.dat", body);
        device.fs.user_write("slot-1.dat", holder);
        let root = jd_vfs::Vfs::root(&device.fs).unwrap();
        let mine = jd_vfs::Vfs::fingerprint(&device.fs, &root.join("slot-2.dat")).unwrap().expect("the moved file");
        let theirs_fp = jd_vfs::Vfs::fingerprint(&device.fs, &root.join("slot-1.dat")).unwrap().expect("their file");
        if staying {
            let mut vault = fresh(EntityId::folder(700), None, "Vault", LocalStatus::Synced);
            vault.is_encrypted = true;
            vault.synced_placement = Some(vault.remote.clone());
            device.store.put_entry(&vault).unwrap();
            let mut held = fresh(EntityId::file(1_877), Some(700), "kept.dat", LocalStatus::Synced);
            held.is_encrypted = true;
            held.synced_placement = Some(Placement { parent: None, name: "slot-1.dat".into() });
            held.synced_fingerprint = Some(theirs_fp);
            held.own_file = Some(theirs_fp.identity());
            held.synced_content = Some(ContentId { sha256: sha256_hex(holder), size: holder.len() as u64 });
            device.store.put_entry(&held).unwrap();
        } else {
            let mut new = fresh(EntityId::file(-1), None, "slot-1.dat", LocalStatus::PendingUpload);
            new.own_file = Some(theirs_fp.identity());
            new.last_seen_sha = Some(sha256_hex(holder));
            device.store.put_entry(&new).unwrap();
        }
        let id = EntityId::file(1_876);
        let mut entry = fresh(id, None, "slot-1.dat", LocalStatus::Synced);
        entry.synced_placement = Some(Placement { parent: None, name: "slot-3.dat".into() });
        entry.synced_fingerprint = Some(mine);
        entry.own_file = Some(mine.identity());
        entry.synced_content = Some(ContentId { sha256: sha256_hex(body), size: body.len() as u64 });
        entry.last_seen_sha = Some(sha256_hex(body));
        device.store.put_entry(&entry).unwrap();

        let report = do_one(
            &device,
            id,
            Action::UnmaterializeAndPark { reason: jd_vfs::UnsyncableReason::DuplicateName { with: "slot-1.dat".into() } },
        );
        assert_eq!(device.fs.peek("slot-1.dat").as_deref(), Some(&holder[..]), "{label}: what stands at the server's name was disturbed");
        if staying {
            assert_eq!(report.done, 1, "{label}: {report:?}");
            assert!(device.fs.peek("slot-2.dat").is_none(), "{label}: the moved copy is still on the disk");
            assert!(device.fs.trashed().iter().any(|(_, b)| b.as_deref() == Some(&body[..])), "{label}: the moved copy did not go to the OS trash");
            let after = device.store.get_entry(id).unwrap().unwrap();
            assert!(matches!(after.status, LocalStatus::Unsyncable(_)), "{label}: {:?}", after.status);
        } else {
            assert_eq!((report.done, report.overtaken), (0, 1), "{label}: {report:?}");
            assert_eq!(device.store.get_entry(id).unwrap().unwrap(), entry, "{label}: the park stands down and changes nothing");
            assert_eq!(device.fs.peek("slot-2.dat").as_deref(), Some(&body[..]), "{label}: the moved file is untouched");
        }
    }
}

/// A file the server trashed goes up again as a new file, beside a peer's
/// file at the name it was moved to, and the answer is lost. Before the
/// retry the change feed names the new file, with nothing of it on this disk;
/// the retry meets it holding the conflict name with this upload's bytes and
/// takes it as its own. Taken as the trashed file's record, it kept that
/// trash: the next pass read the trash as the new file's and took the copy
/// here to the local trash, while the server kept the file (kill2 95117).
#[test]
fn a_trashed_file_sent_again_and_adopted_after_a_lost_answer_is_live() {
    let (clock, server, device) = world();
    let body = b"a file the server trashed, sent again";
    let trashed = server.seed_file(None, "f.txt", body);
    server
        .action("drive_trash", &serde_json::json!({ "entity_type": "file", "entity_id": trashed }))
        .expect("trash");
    server.seed_file(None, "g.txt", b"a peer's own file at the name it was moved to");
    device.fs.user_write("g.txt", body);
    let id = EntityId::file(trashed);
    let mut entry = fresh(id, None, "f.txt", LocalStatus::Synced);
    entry.remote_deleted = true;
    entry.synced_placement = Some(Placement { parent: None, name: "f.txt".into() });
    entry.synced_content = Some(ContentId { sha256: sha256_hex(body), size: body.len() as u64 });
    entry.own_file = Some(device.fs.fingerprint_at("g.txt").unwrap().identity());
    device.store.put_entry(&entry).unwrap();

    device.net.set_faults(NetFaults { lose_answer_to: Some("drive_upload_init".into()), ..NetFaults::none() });
    let report = do_one(&device, id, Action::UploadAsNew { placement: Placement { parent: None, name: "g.txt".into() } });
    assert_eq!(report.retrying, 1, "construction: the answer is lost");
    device.net.set_faults(NetFaults::none());
    let new = server
        .files()
        .into_iter()
        .find(|f| !f.trashed && f.sha256 == sha256_hex(body))
        .expect("construction: the upload landed on the server");
    let mut learned = fresh(EntityId::file(new.id), None, &new.name, LocalStatus::PendingDownload);
    learned.remote_content = Some(ContentId { sha256: sha256_hex(body), size: body.len() as u64 });
    device.store.put_entry(&learned).unwrap();

    clock.advance_secs(30 * 60);
    let now = device.now();
    let e = env(&device, &now);
    assert_eq!(run_queued(&e).unwrap().done, 1, "the retry lands");
    let after = device.store.get_entry(EntityId::file(new.id)).unwrap().expect("the record is the new file's");
    assert!(!after.remote_deleted, "the new file's record carries the trashed file's delete");
}

/// A rename this device sends for a record whose download has not landed
/// here -- a vault file given a numbered name because another file holds
/// its name on this disk -- moves the server alone: the record agrees on no
/// placement here. Agreed, it read as having held its new name already, and
/// a file the user saved there while the download was landing was taken as
/// its edit, whose next move carried the record into a folder no one put it
/// in (plat3 95640).
#[test]
fn a_rename_of_a_file_never_placed_here_agrees_on_nothing() {
    let (_clock, server, device) = world();
    let body = b"the server's file, not yet downloaded here";
    let id = EntityId::file(server.seed_file(None, "a.txt", body));
    let mut entry = fresh(id, None, "a.txt", LocalStatus::PendingDownload);
    entry.remote_content = Some(ContentId { sha256: sha256_hex(body), size: body.len() as u64 });
    device.store.put_entry(&entry).unwrap();
    let report = do_one(&device, id, Action::ApplyLocalMove { to: Placement { parent: None, name: "a (2).txt".into() } });
    assert_eq!(report.done, 1, "the rename goes through");
    assert!(server.files().iter().any(|f| f.name == "a (2).txt"), "construction: the server took the rename");
    let after = device.store.get_entry(id).unwrap().unwrap();
    assert_eq!(after.synced_placement, None, "a record never placed here agrees on a placement");
}

// ---------------------------------------------------------------------------
// Standing down
// ---------------------------------------------------------------------------

/// The network, with a download handed over three bytes at a time, as a real
/// one streams it, counting what it has written so far. The simulated network
/// writes a download in one piece, which leaves no "between two pieces" for a
/// stand-down to land in.
struct Trickle<'a> {
    net: &'a jd_sim::SimNet,
    written: std::sync::atomic::AtomicU64,
}

impl jd_proto::DriveApi for Trickle<'_> {
    fn action(&self, name: &str, body: serde_json::Value) -> jd_proto::Result<serde_json::Value> {
        self.net.action(name, body)
    }

    fn action_idempotent(&self, name: &str, body: serde_json::Value, key: &str) -> jd_proto::Result<serde_json::Value> {
        self.net.action_idempotent(name, body, key)
    }

    fn upload(
        &self,
        params: &jd_proto::UploadParams,
        reader: &mut dyn jd_proto::ReadSeek,
    ) -> jd_proto::Result<jd_proto::UploadOutcome> {
        self.net.upload(params, reader)
    }

    fn download(&self, url: &str, from: u64, out: &mut dyn std::io::Write) -> jd_proto::Result<u64> {
        let mut whole = Vec::new();
        self.net.download(url, from, &mut whole)?;
        for piece in whole.chunks(3) {
            out.write_all(piece)?;
            self.written.fetch_add(piece.len() as u64, std::sync::atomic::Ordering::SeqCst);
        }
        Ok(whole.len() as u64)
    }
}

/// Journal these actions as one plan; their op ids, in journal order.
fn journal_all(device: &Device, items: Vec<PlanItem>) -> Vec<i64> {
    let p = plan(items, &jd_vfs::Personality::linux(), &jd_core::order::FolderParents::default());
    let mut keys = device.key_source();
    journal(&device.store, &p, &mut keys).expect("journal")
}

/// Was this op put back on the queue as it was before it ran: no attempt
/// counted, no retry time, nothing said? Not failed, not retried.
fn back_in_the_queue_as_it_was(device: &Device, op_id: i64) {
    let op = device.store.get_op(op_id).unwrap().expect("the op is still journaled");
    assert_eq!(op.state, OpState::Queued, "{op:?}");
    assert_eq!(op.attempts, 0, "a stand-down is not an attempt: {op:?}");
    assert_eq!(op.last_error, None, "{op:?}");
    assert_eq!(op.next_retry_time, None, "{op:?}");
    assert_eq!(op.disk_refused, None, "a stand-down is not the disk refusing it: {op:?}");
}

/// A pass asked to stand down stops at the next op: what it had not started
/// stays queued, untouched -- no attempt counted, nothing sent -- and the next
/// pass carries all of it out, each thing once.
#[test]
fn a_pass_asked_to_stand_down_leaves_the_rest_of_its_queue_for_the_next() {
    let (clock, server, device) = world();
    for (name, body) in [("a.txt", "the first file"), ("b.txt", "the second file"), ("c.txt", "the third file")] {
        device.fs.user_write(name, body.as_bytes());
    }
    let ctx = jd_core::reconcile::Context {
        date: "2026-07-31".into(),
        device_name: "laptop".into(),
        conflict_suffix: 1,
        personality: jd_vfs::Personality::linux(),
        trace: true,
    };

    // Asked once the first file is up: the person pressed stop while it went.
    let one_is_up = || server.live_counts().1 >= 1;
    let now = device.now();
    let e = ExecEnv { stand_down: &one_is_up, ..env(&device, &now) };
    let mut keys = device.key_source();
    let cut = jd_core::pass::run_pass(&e, &ctx, jd_core::round::DeletePolicy::Guard, &mut keys).unwrap();
    assert!(cut.exec.stood_down, "{:?}", cut.exec);
    assert_eq!(cut.exec.done, 1, "{:?}", cut.exec);
    assert!(!cut.quiet(), "a pass that left work behind is not a quiet one");
    assert!(cut.trace.as_ref().is_some_and(|t| t.stood_down), "the trace says it was cut short");
    assert_eq!(server.live_counts(), (0, 1));
    assert_eq!(server.upload_inits(), 1, "nothing after the stand-down reached the server");
    assert!(device.store.interrupted_ops().unwrap().is_empty(), "nothing was left part-way");
    let left = device.store.queued_ops().unwrap();
    assert_eq!(left.len(), 2, "{left:?}");
    for op in &left {
        assert_eq!((op.attempts, op.last_error.as_deref(), op.next_retry_time), (0, None, None), "{op:?}");
    }

    // Asked again before it starts anything: nothing is planned, the journal
    // already holds the work, and nothing runs. Still not a quiet pass: a
    // device that read it as one would be called settled with two files
    // never sent.
    let at_once = || true;
    let e = ExecEnv { stand_down: &at_once, ..env(&device, &now) };
    let mut keys = device.key_source();
    let again = jd_core::pass::run_pass(&e, &ctx, jd_core::round::DeletePolicy::Guard, &mut keys).unwrap();
    assert!(again.round.plan.is_empty(), "{:?}", again.round.plan);
    assert_eq!((again.exec.attempted(), again.exec.stood_down), (0, true), "{:?}", again.exec);
    assert!(!again.quiet(), "a pass that stood down with work queued read as quiet");
    assert_eq!(device.store.queued_ops().unwrap().len(), 2);

    let mut quiet = false;
    for _ in 0..10 {
        clock.advance_secs(60);
        let now = device.now();
        let e = env(&device, &now);
        let mut keys = device.key_source();
        if jd_core::pass::run_pass(&e, &ctx, jd_core::round::DeletePolicy::Guard, &mut keys).unwrap().quiet() {
            quiet = true;
            break;
        }
    }
    assert!(quiet, "the device never went quiet after the stand-down");
    let mut names: Vec<String> = server.files().into_iter().filter(|f| !f.trashed).map(|f| f.name).collect();
    names.sort();
    assert_eq!(names, ["a.txt", "b.txt", "c.txt"], "each file once on the server");
    assert_eq!(server.upload_inits(), 3, "no file was sent twice");
    assert_eq!(server.key_conflicts(), 0);
}

/// Stopped between two chunks of an upload, the op goes straight back on the
/// queue as it was -- not failed, not retried, no attempt counted -- and the
/// next run sends it again from the start, landing once.
#[test]
fn an_upload_stood_down_between_chunks_is_queued_again_and_lands_once_after() {
    let (_clock, server, device) = world();
    let body: Vec<u8> = (0..30u8).collect(); // ten chunks of three
    device.fs.user_write("big.bin", &body);
    let id = EntityId::file(device.store.next_provisional_id().unwrap());
    device.store.put_entry(&fresh(id, None, "big.bin", LocalStatus::PendingUpload)).unwrap();
    let ops = journal_all(
        &device,
        vec![PlanItem::new(id, Action::UploadAsNew { placement: Placement { parent: None, name: "big.bin".into() } }, 0)],
    );

    // Asked once the server holds the upload's init and two of its chunks.
    let start = device.net.stats().calls;
    let two_chunks_in = || device.net.stats().calls >= start + 3;
    let now = device.now();
    let e = ExecEnv { stand_down: &two_chunks_in, ..env(&device, &now) };
    let report = run_queued(&e).unwrap();
    assert!(report.stood_down, "{report:?}");
    assert_eq!(report.attempted(), 0, "nothing ended: {report:?}");
    back_in_the_queue_as_it_was(&device, ops[0]);
    assert_eq!(server.upload_inits(), 1);
    assert!(device.net.stats().calls < start + 11, "it stopped before the last chunk");
    assert_eq!(server.live_counts(), (0, 0), "nothing was completed");
    assert_eq!(device.store.get_entry(id).unwrap().unwrap().status, LocalStatus::PendingUpload);

    let e = env(&device, &now);
    assert_eq!(recover(&e).unwrap().retrying, 0, "nothing was left in flight");
    assert_eq!(run_queued(&e).unwrap().done, 1);
    assert_eq!(server.live_counts(), (0, 1), "one file");
    assert_eq!(server.blob(&sha256_hex(&body)).unwrap(), body);
    assert_eq!(server.upload_inits(), 2, "sent again from its start: an upload never resumes across attempts");
    assert_eq!(server.key_conflicts(), 0);
}

/// Stopped while a download's bytes are arriving, nothing of it is kept --
/// no partial file, no spool -- and the op goes back on the queue as it was;
/// the next run fetches it whole.
#[test]
fn a_download_stood_down_mid_stream_keeps_nothing_and_lands_whole_after() {
    let (_clock, server, device) = world();
    let body: Vec<u8> = (0..40u8).collect();
    let id = EntityId::file(server.seed_file(None, "report.bin", &body));
    let mut entry = fresh(id, None, "report.bin", LocalStatus::PendingDownload);
    entry.remote_content = Some(ContentId { sha256: sha256_hex(&body), size: body.len() as u64 });
    device.store.put_entry(&entry).unwrap();
    let ops = journal_all(&device, vec![PlanItem::new(id, Action::Download, 0)]);

    let trickle = Trickle { net: &device.net, written: Default::default() };
    let partway = || trickle.written.load(std::sync::atomic::Ordering::SeqCst) >= 9;
    let now = device.now();
    let e = ExecEnv { api: &trickle, stand_down: &partway, ..env(&device, &now) };
    let report = run_queued(&e).unwrap();
    assert!(report.stood_down, "{report:?}");
    assert_eq!(report.attempted(), 0, "nothing ended: {report:?}");
    back_in_the_queue_as_it_was(&device, ops[0]);
    let got = trickle.written.load(std::sync::atomic::Ordering::SeqCst);
    assert!((9..40).contains(&got), "construction: it stopped part-way ({got} bytes)");
    assert!(device.fs.peek("report.bin").is_none(), "no partial file where the whole one belongs");
    assert_eq!(device.fs.spool_count(), 0, "what arrived went with the spool");
    let after = device.store.get_entry(id).unwrap().unwrap();
    assert_eq!((after.status, after.synced_content), (LocalStatus::PendingDownload, None));

    let e = env(&device, &now);
    assert_eq!(run_queued(&e).unwrap().done, 1);
    assert_eq!(device.fs.peek("report.bin").unwrap(), body);
    assert_eq!(device.fs.spool_count(), 0);
}

/// One large upload paused again and again is not an op that keeps failing.
/// Each stand-down puts it back on the queue as it was, so after a dozen of
/// them it has no attempts, no backoff and no error, the device raises no
/// "keeps failing" issue, and the next pass sends it at once. Counted as a
/// kill's attempt is, ten would have reached the longest backoff, raised the
/// issue with no reason to give, and held its next real failure there.
#[test]
fn an_upload_paused_a_dozen_times_is_not_said_to_keep_failing() {
    let (clock, server, device) = world();
    let body: Vec<u8> = (0..30u8).collect();
    device.fs.user_write("big.bin", &body);
    let ctx = jd_core::reconcile::Context {
        date: "2026-07-31".into(),
        device_name: "laptop".into(),
        conflict_suffix: 1,
        personality: jd_vfs::Personality::linux(),
        trace: false,
    };
    for round in 0..12 {
        // Asked once this pass's upload has begun on the server: mid-transfer.
        let inits = server.upload_inits();
        let begun = || server.upload_inits() > inits;
        let now = device.now();
        let e = ExecEnv { stand_down: &begun, ..env(&device, &now) };
        let mut keys = device.key_source();
        let out = jd_core::pass::run_pass(&e, &ctx, jd_core::round::DeletePolicy::Guard, &mut keys).unwrap();
        assert!(out.exec.stood_down, "round {round}: {:?}", out.exec);
        clock.advance_secs(20 * 60);
    }
    assert_eq!(server.upload_inits(), 12, "construction: twelve uploads begun, each stood down");
    let left = device.store.queued_ops().unwrap();
    assert_eq!(left.len(), 1, "{left:?}");
    assert_eq!((left[0].attempts, left[0].next_retry_time, left[0].last_error.as_deref()), (0, None, None), "{:?}", left[0]);
    let said: Vec<_> = device.store.open_issues().unwrap().into_iter().map(|i| (i.kind, i.detail)).collect();
    assert!(!said.iter().any(|(kind, _)| kind == "keeps_failing"), "{said:?}");

    let now = device.now();
    let e = env(&device, &now);
    let mut keys = device.key_source();
    let out = jd_core::pass::run_pass(&e, &ctx, jd_core::round::DeletePolicy::Guard, &mut keys).unwrap();
    assert_eq!(out.exec.done, 1, "{:?}", out.exec);
    assert_eq!(server.blob(&sha256_hex(&body)).unwrap(), body);
    assert_eq!(server.live_counts(), (0, 1));
}

/// An upload killed between its success path and its op being marked done.
///
/// The upload has landed and its answer has been written down -- the record
/// carries the server's id -- but the op is still in flight, so the restart
/// runs it again, and the replay asks for a new file at the name its own file
/// already holds. The refusal names the holder, whose bytes are the upload's,
/// and the upload finishes as that file. Soak rig run 2584 met this against a
/// platform that named no holder: the replay landed beside under the next
/// conflict name and moved its record there, a duplicate on the server and a
/// device that no longer knew one of its own uploads. That the platform names
/// the holder is `drive_sync_contract`'s to show; this keeps the client's side.
#[test]
fn an_upload_killed_after_it_landed_and_was_recorded_is_still_one_file() {
    let (_clock, server, device) = world();
    let body = b"the editor's backup, copied aside";
    device.fs.user_write("notes.txt~", body);

    let id = EntityId::file(device.store.next_provisional_id().unwrap());
    device
        .store
        .put_entry(&fresh(id, None, "notes.txt~", LocalStatus::PendingUpload))
        .unwrap();
    let report = do_one(
        &device,
        id,
        Action::UploadAsNew {
            placement: Placement {
                parent: None,
                name: "notes.txt~".into(),
            },
        },
    );
    assert_eq!(report.done, 1);
    let landed = server
        .files()
        .into_iter()
        .find(|f| !f.trashed && f.name == "notes.txt~")
        .expect("the upload landed")
        .id;
    let real = EntityId::file(landed);
    assert!(device.store.get_entry(real).unwrap().is_some(), "and was recorded");

    // The kill: the success path has run, the op was never marked done.
    let op_id = (1..100)
        .find(|n| {
            device
                .store
                .get_op(*n)
                .unwrap()
                .is_some_and(|op| op.kind == "upload_new")
        })
        .expect("the upload's op");
    device.store.set_op_state(op_id, OpState::InFlight).unwrap();

    let now = device.now();
    let e = env(&device, &now);
    recover(&e).unwrap();
    run_queued(&e).unwrap();

    let on_server: Vec<String> = jd_sim::scenario::server_tree(&server)
        .into_iter()
        .map(|(p, _)| p)
        .collect();
    assert_eq!(on_server, vec!["notes.txt~".to_string()], "one file on the server");
    let on_disk: Vec<String> = jd_sim::scenario::disk_tree(&device)
        .into_iter()
        .map(|(p, _)| p)
        .collect();
    assert_eq!(on_disk, vec!["notes.txt~".to_string()], "one file on the disk, at its name");
    let entry = device
        .store
        .get_entry(real)
        .unwrap()
        .expect("the record of the server file the upload made");
    assert_eq!(entry.status, LocalStatus::Synced);
}

/// The folder a second disk is mounted at, on a system that will not rename
/// it while the disk is mounted (Linux answers `EBUSY`, read until now as a
/// passing fault and retried for ever with nothing said). The move is held
/// and said once, naming the folder; nothing at the destination is set aside
/// for a move that cannot happen. RED with the busy folder retried.
#[test]
fn a_move_of_a_folder_a_disk_is_mounted_at_is_held_and_said_not_retried() {
    let (_clock, server, device) = world();
    let disk = server.seed_folder(None, "Disk");
    device.fs.user_mkdir("Disk");
    device.fs.user_write("Disk/a.txt", b"on the other disk");
    device.fs.user_mkdir("Disk2");
    device.fs.user_write("Disk2/b.txt", b"a different folder, never synced");
    device.fs.mount_another_disk("Disk");
    device.fs.mount_points_stay();
    let mut folder = fresh(EntityId::folder(disk), None, "Disk", LocalStatus::Synced);
    folder.synced_placement = Some(folder.remote.clone());
    device.store.put_entry(&folder).unwrap();
    let id = EntityId::folder(disk);

    let renamed = Action::ApplyRemoteMove { to: Placement { parent: None, name: "Disk2".into() }, agree_at: None };
    let report = do_one(&device, id, renamed);
    assert_eq!((report.retrying, report.withdrawn), (0, 1), "{report:?}");
    assert!(device.store.queued_ops().unwrap().is_empty(), "nothing is left to retry");
    let said: Vec<String> =
        device.store.open_issues().unwrap().into_iter().filter(|i| i.entity == Some(id)).map(|i| i.detail).collect();
    assert_eq!(said.len(), 1, "{said:?}");
    assert!(said[0].contains("/sync/Disk stays where it is, not at /sync/Disk2: a separate disk is mounted at /sync/Disk"), "{said:?}");
    assert_eq!(device.fs.peek("Disk/a.txt").as_deref(), Some(&b"on the other disk"[..]));
    assert_eq!(
        device.fs.peek("Disk2/b.txt").as_deref(),
        Some(&b"a different folder, never synced"[..]),
        "the folder at the destination was set aside: {:?}",
        device.fs.all_paths()
    );
    assert_eq!(device.fs.all_paths().len(), 4, "{:?}", device.fs.all_paths());
    assert_eq!(device.store.refusals().unwrap().len(), 1, "held, so the next pass does not ask again");
}

/// B4: the server deleted the folder a second disk is mounted at here. No
/// system takes a mount point to the trash, and before it went there a file
/// never sent was carried off the disk, which no rename does: on a Linux run
/// the disk's own trash folder was rescued, refused, and said as a move
/// between disks nobody asked for. The trash is held and said once, naming
/// the disk; nothing on it moves. RED with the rescue asked first.
#[test]
fn a_trash_of_a_folder_a_disk_is_mounted_at_is_held_and_said_not_retried() {
    let (_clock, server, device) = world();
    let disk = server.seed_folder(None, "Disk");
    device.fs.user_mkdir("Disk");
    device.fs.user_write("Disk/new.txt", b"on the other disk, never sent");
    device.fs.mount_another_disk("Disk");
    let mut folder = fresh(EntityId::folder(disk), None, "Disk", LocalStatus::Synced);
    folder.synced_placement = Some(folder.remote.clone());
    device.store.put_entry(&folder).unwrap();
    let id = EntityId::folder(disk);

    let report = do_one(&device, id, Action::TrashLocal);
    assert_eq!((report.retrying, report.withdrawn), (0, 1), "{report:?}");
    assert!(device.store.queued_ops().unwrap().is_empty(), "nothing is left to retry");
    let said: Vec<String> =
        device.store.open_issues().unwrap().into_iter().filter(|i| i.entity == Some(id)).map(|i| i.detail).collect();
    assert_eq!(said.len(), 1, "{said:?}");
    assert!(
        said[0].contains("/sync/Disk stays here: a separate disk is mounted at /sync/Disk, and sync never puts a disk in the trash"),
        "{said:?}"
    );
    assert_eq!(device.fs.peek("Disk/new.txt").as_deref(), Some(&b"on the other disk, never sent"[..]));
    assert_eq!(device.fs.all_paths().len(), 2, "{:?}", device.fs.all_paths());
    assert!(device.fs.trashed().is_empty(), "{:?}", device.fs.trashed());
    assert_eq!(device.store.refusals().unwrap().len(), 1, "held, so the next pass does not ask again");
}

/// A folder above one a disk is mounted at goes to the trash with the disk
/// still mounted inside it, and everything on the disk with it (traced on a
/// Mac and on Linux). Held and said, naming where the disk is mounted.
#[test]
fn a_trash_of_a_folder_holding_a_mounted_disk_is_held_and_said() {
    let (_clock, server, device) = world();
    let media = server.seed_folder(None, "Media");
    device.fs.user_mkdir("Media");
    device.fs.user_mkdir("Media/Disk");
    device.fs.user_write("Media/Disk/new.txt", b"on the other disk, never sent");
    device.fs.mount_another_disk("Media/Disk");
    let mut folder = fresh(EntityId::folder(media), None, "Media", LocalStatus::Synced);
    folder.synced_placement = Some(folder.remote.clone());
    device.store.put_entry(&folder).unwrap();
    let id = EntityId::folder(media);

    let report = do_one(&device, id, Action::TrashLocal);
    assert_eq!((report.retrying, report.withdrawn), (0, 1), "{report:?}");
    let said: Vec<String> =
        device.store.open_issues().unwrap().into_iter().filter(|i| i.entity == Some(id)).map(|i| i.detail).collect();
    assert_eq!(said.len(), 1, "{said:?}");
    assert!(said[0].contains("/sync/Media stays here: a separate disk is mounted at /sync/Media/Disk"), "{said:?}");
    assert_eq!(device.fs.peek("Media/Disk/new.txt").as_deref(), Some(&b"on the other disk, never sent"[..]));
    assert!(device.fs.trashed().is_empty(), "{:?}", device.fs.trashed());
    assert_eq!(device.store.refusals().unwrap().len(), 1);
}

/// The other way a folder leaves this computer for the trash: its name on
/// the server can no longer be held here, and its copy is given up. With a
/// disk mounted at it, it is held and said as a trash of it is; nothing on
/// the disk is carried off it first. RED with the rescue asked first.
#[test]
fn a_folder_a_disk_is_mounted_at_is_not_given_up_to_the_trash() {
    let (_clock, server, device) = world();
    let disk = server.seed_folder(None, "Disk");
    device.fs.user_mkdir("Disk");
    device.fs.user_write("Disk/new.txt", b"on the other disk, never sent");
    device.fs.mount_another_disk("Disk");
    let mine = device.fs.file_id_of("Disk").expect("a directory id");
    let id = EntityId::folder(disk);
    let mut folder = fresh(id, None, "Disk", LocalStatus::Synced);
    folder.synced_placement = Some(folder.remote.clone());
    folder.synced_fingerprint = Some(jd_vfs::Fingerprint::of_directory(mine, 0));
    device.store.put_entry(&folder).unwrap();

    let report = do_one(
        &device,
        id,
        Action::UnmaterializeAndPark { reason: jd_vfs::UnsyncableReason::DuplicateName { with: "disk".into() } },
    );
    assert_eq!((report.retrying, report.withdrawn), (0, 1), "{report:?}");
    let said: Vec<String> =
        device.store.open_issues().unwrap().into_iter().filter(|i| i.entity == Some(id)).map(|i| i.detail).collect();
    assert_eq!(said.len(), 1, "{said:?}");
    assert!(said[0].contains("/sync/Disk stays here: a separate disk is mounted at /sync/Disk"), "{said:?}");
    assert_eq!(device.fs.peek("Disk/new.txt").as_deref(), Some(&b"on the other disk, never sent"[..]));
    assert!(device.fs.trashed().is_empty(), "{:?}", device.fs.trashed());
    assert_eq!(device.store.get_entry(id).unwrap().unwrap().status, LocalStatus::Synced);
}

/// Where the folder a disk is mounted at stays put, a folder above it still
/// moves, and the disk with it; the mount point itself is refused by the
/// rename as the real volume refuses it.
#[test]
fn a_mount_point_that_stays_is_refused_and_its_parent_still_moves() {
    let (_clock, _server, device) = world();
    device.fs.user_mkdir("Media");
    device.fs.user_mkdir("Media/Disk");
    device.fs.user_write("Media/Disk/a.txt", b"on the other disk");
    device.fs.mount_another_disk("Media/Disk");
    device.fs.mount_points_stay();
    let at = |p: &str| std::path::PathBuf::from("/sync").join(p);
    assert!(jd_vfs::Vfs::is_a_fixed_mount_point(&device.fs, &at("Media/Disk")));
    assert!(!jd_vfs::Vfs::is_a_fixed_mount_point(&device.fs, &at("Media")));
    match jd_vfs::Vfs::rename(&device.fs, &at("Media/Disk"), &at("Media/Disk2")) {
        Err(jd_vfs::VfsError::MountPoint { from, .. }) => assert_eq!(from, at("Media/Disk")),
        other => panic!("{other:?}"),
    }
    jd_vfs::Vfs::rename(&device.fs, &at("Media"), &at("Media2")).expect("a folder above a mount point moves");
    assert!(jd_vfs::Vfs::is_a_fixed_mount_point(&device.fs, &at("Media2/Disk")));
    assert_eq!(device.fs.peek("Media2/Disk/a.txt").as_deref(), Some(&b"on the other disk"[..]));
}

/// A pass that only finds a download waiting out its backoff is not quiet, the
/// journal still owes it, and has no reason to run again before that backoff
/// ends. It says when that is.
#[test]
fn a_pass_with_only_a_backoff_left_says_when_it_ends_and_asks_for_nothing_sooner() {
    let (_clock, server, device) = world();
    let ctx = jd_core::reconcile::Context {
        date: "2026-07-31".into(),
        device_name: "laptop".into(),
        conflict_suffix: 1,
        personality: jd_vfs::Personality::linux(),
        trace: false,
    };
    server.seed_file(None, "spoiled.bin", b"the bytes");
    device.fs.fail_next(jd_sim::vfs::FsOp::Spool, None, jd_sim::vfs::FailureKind::Io, 1);
    let now = device.now();
    let e = env(&device, &now);
    let mut keys = device.key_source();
    let failed = jd_core::pass::run_pass(&e, &ctx, jd_core::round::DeletePolicy::Guard, &mut keys).unwrap();
    assert_eq!(failed.exec.retrying, 1, "{:?}", failed.exec);
    assert!(failed.made_progress(), "the attempt itself is followed up");

    let waiting = jd_core::pass::run_pass(&e, &ctx, jd_core::round::DeletePolicy::Guard, &mut keys).unwrap();
    assert_eq!(waiting.exec.deferred, 1, "{:?}", waiting.exec);
    assert!(!waiting.quiet(), "work is still owed");
    assert!(!waiting.made_progress(), "and nothing a pass run now would change");
    let due = waiting.exec.next_retry_at.expect("it says when the backoff ends");
    let queued = device.store.queued_ops().unwrap();
    assert_eq!(Some(due), queued[0].next_retry_time);
}
