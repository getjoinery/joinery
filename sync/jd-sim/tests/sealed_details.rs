//! What legitimate actions do to a vault file whose details carry its content's hash, and a server that leaves the
//! details out of an answer (S101 part B; reviewer3's cases). The hash is sealed only for a server that says its
//! details follow their content (`details: follow_content`); the mock says so unless `details_as_before` is set.
use jd_crypto::drive::CHUNK_BYTES;
use jd_sim::scenario::World;
use jd_sim::SimVault;

fn issues(world: &World, device: &str) -> Vec<(String, String)> {
    world.device(device).store.open_issues().unwrap().iter().map(|i| (i.kind.clone(), i.detail.clone())).collect()
}

const V1: &[u8] = b"the plan as it was first saved";
const V2: &[u8] = b"the plan, second draft, a little longer";
const V3: &[u8] = b"the plan, third draft, typed after the restore";

struct Set { world: World, vault: SimVault, id: i64, cipher1: Vec<u8>, details1: String, details2: String }

/// A vault file two computers hold, saved twice on the laptop: what each version was sealed with is kept.
fn saved_twice(seed: u64) -> Set {
    saved_twice_on(seed, false)
}

fn saved_twice_on(seed: u64, todays_server: bool) -> Set {
    let vault = SimVault::new(seed);
    let mut world = World::new(seed, &["laptop", "desktop"]);
    world.server.details_as_before(todays_server);
    world.give_vault("laptop", &vault);
    world.give_vault("desktop", &vault);
    world.server.set_vault_public_key(1, &vault.public_key_b64);
    world.server.seed_encrypted_folder(None, "Private");
    assert!(world.settle().is_some(), "the vault folder arrives");
    world.device("laptop").fs.user_write("Private/plan.txt", V1);
    assert!(world.settle().is_some());
    let f = world.server.vault_files().remove(0);
    let (id, cipher1, details1) = (f.id, f.ciphertext.clone().unwrap(), f.encrypted_metadata.clone().unwrap());
    world.device("laptop").fs.user_write("Private/plan.txt", V2);
    assert!(world.settle().is_some());
    let f = world.server.vault_files().remove(0);
    let details2 = f.encrypted_metadata.clone().unwrap();
    assert_eq!(world.device("desktop").fs.peek("Private/plan.txt"), Some(V2.to_vec()));
    Set { world, vault, id, cipher1, details1, details2 }
}

fn renamed(set: &Set, blob: &str, name: &str) -> String {
    let f = set.world.server.vault_files().remove(0);
    let key = jd_crypto::drive::open_wrapped_file_key(f.wrapped_file_key.as_deref().unwrap(), &set.vault.secret_key, &set.vault.public_key_b64).unwrap();
    let mut meta = jd_crypto::drive::decrypt_metadata(blob, &key).unwrap();
    meta.name = name.into();
    jd_crypto::drive::encrypt_metadata(&meta, &key).unwrap()
}

/// drive_version_restore as it is on main today: the older bytes are the head again, the details stay as they are.
#[test]
fn a_version_restored_in_the_browser_comes_down() {
    let s = saved_twice_on(7_001, true);
    s.world.server.seed_version(s.id, &s.cipher1);
    s.world.settle();
    for d in ["laptop", "desktop"] {
        assert_eq!(s.world.device(d).fs.peek("Private/plan.txt").map(|b| String::from_utf8(b).unwrap()),
            Some(String::from_utf8(V1.to_vec()).unwrap()), "{d}: issues {:?}", issues(&s.world, d));
    }
}

/// A rename from a browser tab opened before the second draft (drive.js keeps the opened details until the vault locks, and names no base).
#[test]
fn a_rename_from_an_old_tab_does_not_stop_the_newer_content() {
    let vault = SimVault::new(7_002);
    let mut world = World::new(7_002, &["laptop", "desktop"]);
    world.server.details_as_before(true);
    world.give_vault("laptop", &vault);
    world.give_vault("desktop", &vault);
    world.server.set_vault_public_key(1, &vault.public_key_b64);
    world.server.seed_encrypted_folder(None, "Private");
    assert!(world.settle().is_some());
    world.device("laptop").fs.user_write("Private/plan.txt", V1);
    assert!(world.settle().is_some());
    let f = world.server.vault_files().remove(0);
    let (id, details1) = (f.id, f.encrypted_metadata.clone().unwrap());
    world.device("laptop").fs.user_write("Private/plan.txt", V2);
    world.pass(world.device("laptop"));
    world.pass(world.device("laptop"));
    let set = Set { world, vault, id, cipher1: vec![], details1: details1.clone(), details2: String::new() };
    let stale = renamed(&set, &details1, "plan B.txt");
    set.world.server.put_details(id, &stale);
    set.world.settle();
    for d in ["laptop", "desktop"] {
        assert_eq!(set.world.device(d).fs.peek("Private/plan B.txt").map(|b| String::from_utf8(b).unwrap()),
            Some(String::from_utf8(V2.to_vec()).unwrap()), "{d}: issues {:?}", issues(&set.world, d));
    }
}

/// The details are set right afterwards, the content staying the same: the file has to come down then.
#[test]
fn details_set_right_again_lift_the_refusal() {
    let s = saved_twice(7_003);
    s.world.server.seed_version(s.id, &s.cipher1);
    s.world.settle();
    s.world.server.put_details(s.id, &s.details1);
    s.world.settle();
    for d in ["laptop", "desktop"] {
        assert_eq!(s.world.device(d).fs.peek("Private/plan.txt").map(|b| String::from_utf8(b).unwrap()),
            Some(String::from_utf8(V1.to_vec()).unwrap()), "{d}: issues {:?}", issues(&s.world, d));
    }
}

/// The person goes on typing in the copy that was kept: that has to reach the server and the other computer.
#[test]
fn an_edit_of_the_kept_copy_goes_up() {
    let s = saved_twice(7_004);
    s.world.server.seed_version(s.id, &s.cipher1);
    s.world.settle();
    s.world.device("laptop").fs.user_write("Private/plan.txt", V3);
    s.world.settle();
    let on_server: Vec<usize> = s.world.server.vault_files().iter().map(|f| f.ciphertext.as_ref().map(|c| c.len()).unwrap_or(0)).collect();
    assert_eq!(s.world.device("desktop").fs.peek("Private/plan.txt").map(|b| String::from_utf8(b).unwrap()),
        Some(String::from_utf8(V3.to_vec()).unwrap()),
        "desktop: issues {:?}; laptop: issues {:?}; laptop holds {:?}; server holds {on_server:?} bytes", issues(&s.world, "desktop"), issues(&s.world, "laptop"),
        s.world.device("laptop").fs.peek("Private/plan.txt").map(|b| String::from_utf8(b).unwrap()));
}

/// The same with a server that really holds other bytes (a cut container, numbers to match): the good copy, edited, goes up and heals the file.
#[test]
fn an_edit_heals_a_file_the_server_spoiled() {
    let s = saved_twice(7_005);
    let _ = &s.details2;
    s.world.server.seed_version(s.id, &[]);
    s.world.settle();
    assert_eq!(s.world.device("laptop").fs.peek("Private/plan.txt"), Some(V2.to_vec()), "the copy is kept");
    s.world.device("laptop").fs.user_write("Private/plan.txt", V3);
    s.world.settle();
    assert_eq!(s.world.device("desktop").fs.peek("Private/plan.txt").map(|b| String::from_utf8(b).unwrap()),
        Some(String::from_utf8(V3.to_vec()).unwrap()), "desktop: issues {:?}; laptop: issues {:?}", issues(&s.world, "desktop"), issues(&s.world, "laptop"));
}

fn sha_in_details(set: &Set) -> Option<String> {
    let f = set.world.server.vault_files().remove(0);
    let key = jd_crypto::drive::open_wrapped_file_key(f.wrapped_file_key.as_deref().unwrap(), &set.vault.secret_key, &set.vault.public_key_b64).unwrap();
    jd_crypto::drive::decrypt_metadata(f.encrypted_metadata.as_deref().unwrap(), &key).unwrap().sha
}

/// The site is upgraded while its computers run: no hash before the server's word, the hash from the next save on.
#[test]
fn the_hash_starts_with_the_servers_word() {
    let s = saved_twice_on(7_007, true);
    assert_eq!(sha_in_details(&s), None, "a server that says nothing gets no hash");
    s.world.server.details_as_before(false);
    assert!(s.world.settle().is_some());
    s.world.device("laptop").fs.user_write("Private/plan.txt", V3);
    assert!(s.world.settle().is_some());
    let f = s.world.server.vault_files().remove(0);
    assert_eq!(sha_in_details(&s), Some(jd_sim::sha256_hex(f.ciphertext.as_ref().unwrap())), "the next save carries its own");
    assert_eq!(s.world.device("desktop").fs.peek("Private/plan.txt"), Some(V3.to_vec()));
}

/// The kept copy is edited, the upload fails, the person takes the edit back, and then the details are set right: the
/// server's version has to come down, not be taken for agreed.
#[test]
fn an_edit_taken_back_before_it_landed_agrees_nothing() {
    let s = saved_twice(7_008);
    s.world.server.seed_version(s.id, &s.cipher1);
    s.world.settle();
    s.world.device("laptop").fs.user_write("Private/plan.txt", V3);
    s.world.server.answer_next("drive_upload_init", 503);
    s.world.pass(s.world.device("laptop"));
    s.world.device("laptop").fs.user_write("Private/plan.txt", V2);
    s.world.pass(s.world.device("laptop"));
    let on_server = s.world.server.vault_files().remove(0).ciphertext.unwrap();
    println!("the server still holds the restored version: {}", on_server == s.cipher1);
    s.world.server.put_details(s.id, &s.details1);
    s.world.settle();
    for d in ["laptop", "desktop"] {
        println!("{d}: {:?}; issues {:?}", s.world.device(d).fs.peek("Private/plan.txt").map(|b| String::from_utf8(b).unwrap()), issues(&s.world, d));
    }
    let same = s.world.device("laptop").fs.peek("Private/plan.txt") == s.world.device("desktop").fs.peek("Private/plan.txt");
    assert!(same, "both computers hold the same file");
}

/// Both computers type in the copy they kept after the same refusal: both texts have to be on both, one of them as a conflicted copy.
#[test]
fn two_edits_of_the_kept_copies_are_both_kept() {
    let s = saved_twice(7_009);
    s.world.server.seed_version(s.id, &[]);
    s.world.settle();
    s.world.device("laptop").fs.user_write("Private/plan.txt", V3);
    const V4: &[u8] = b"the plan, another third draft, typed on the desktop";
    s.world.device("desktop").fs.user_write("Private/plan.txt", V4);
    s.world.settle();
    s.world.settle();
    for d in ["laptop", "desktop"] {
        let fs = &s.world.device(d).fs;
        let files: Vec<(String, Vec<u8>)> = fs.all_paths().into_iter().filter_map(|p| fs.peek(&p).map(|b| (p, b))).collect();
        for (what, text) in [("the laptop's", V3), ("the desktop's", V4)] {
            assert!(files.iter().any(|(_, b)| b == text), "{d}: {what} text is there: {:?}; issues {:?}",
                files.iter().map(|(p, b)| (p.clone(), String::from_utf8_lossy(b).into_owned())).collect::<Vec<_>>(), issues(&s.world, d));
        }
    }
}

fn cut_with_the_link_answer_saying(seed: u64, details: Option<&'static str>, what: &str) {
    let vault = SimVault::new(seed);
    let mut world = World::new(seed, &["laptop"]);
    world.give_vault("laptop", &vault);
    world.server.set_vault_public_key(1, &vault.public_key_b64);
    let private = world.server.seed_encrypted_folder(None, "Private");
    let plain: Vec<u8> = (0..CHUNK_BYTES + 777).map(|i| (i % 251) as u8).collect();
    let id = world.server.seed_vault_file(Some(private), "report.txt", &plain, &vault.public_key_b64);
    assert!(world.settle().is_some(), "the file comes down");
    let whole = world.server.encrypted_contents()[0].ciphertexts.last().unwrap().clone();
    let server = world.server.clone();
    world.server.while_minting_a_download(move || server.answer_with_details(id, details));
    world.server.seed_version(id, &whole[..CHUNK_BYTES + 32]);
    world.settle_passes = 60;
    world.settle();
    let here = world.device("laptop").fs.peek("Private/report.txt");
    let said: Vec<_> = world.device("laptop").store.open_issues().unwrap().iter().map(|i| (i.kind.clone(), i.detail.clone())).collect();
    println!("{what}: the copy here is {:?} bytes, it was {}; issues {said:?}", here.as_ref().map(Vec::len), plain.len());
    assert!(here.as_deref() == Some(&plain[..]), "{what}: the good copy is kept");
    assert!(said.iter().any(|(kind, detail)| kind == "keeps_failing" && detail.contains("without its details")), "{what}: and it is said: {said:?}");
}

#[test]
fn details_left_out_of_the_answer_do_not_switch_the_check_off() {
    cut_with_the_link_answer_saying(8_001, None, "left out");
}

#[test]
fn details_that_do_not_open_do_not_switch_the_check_off() {
    cut_with_the_link_answer_saying(8_002, Some("bm90IHRoZSBkZXRhaWxz"), "not openable");
}

/// The server has lost the bytes of its newer version (B661), and the person goes on typing here. The edit waits, and it
/// is said; both texts are on both sides once the bytes are back.
#[test]
fn an_edit_beside_lost_bytes_is_kept_with_them() {
    let mut world = World::new(8_010, &["laptop"]);
    let id = world.server.seed_file(None, "a.txt", b"one");
    assert!(world.settle().is_some());
    world.server.seed_version(id, b"two");
    let lost = world.server.lose_blob(&jd_sim::sha256_hex(b"two")).expect("the new version's bytes");
    world.settle_passes = 40;
    world.settle();
    let typed: &[u8] = b"three, typed while the server had lost two";
    world.device("laptop").fs.user_write("a.txt", typed);
    world.settle();
    assert_eq!(world.device("laptop").fs.peek("a.txt").as_deref(), Some(typed), "what was typed stays here meanwhile");
    assert!(issues(&world, "laptop").iter().any(|(kind, _)| kind == "keeps_failing"), "and it is said: {:?}", issues(&world, "laptop"));
    world.server.restore_blob(lost);
    world.settle_passes = jd_sim::scenario::MAX_PASSES;
    assert!(world.settle().is_some(), "settles once the bytes are back");
    let there = jd_sim::scenario::owner_view_of_the_server(&world);
    for (what, text) in [("the server's version", &b"two"[..]), ("what was typed", typed)] {
        let hash = jd_sim::sha256_hex(text);
        assert!(there.values().any(|h| h.as_deref() == Some(hash.as_str())), "{what} is on the server: {there:?}");
        let fs = &world.device("laptop").fs;
        assert!(fs.all_paths().iter().any(|p| fs.peek(p).as_deref() == Some(text)), "{what} is here: {:?}", fs.all_paths());
    }
}

/// Details from before the server's word carry no hash. A server that cut the file and was refused hands them back:
/// that does not lift the refusal, and the good copy here stays. RED if details without a hash count as fitting.
#[test]
fn older_details_without_a_hash_handed_back_do_not_lift_a_refusal() {
    let vault = SimVault::new(8_003);
    let mut world = World::new(8_003, &["laptop"]);
    world.server.details_as_before(true);
    world.give_vault("laptop", &vault);
    world.server.set_vault_public_key(1, &vault.public_key_b64);
    world.server.seed_encrypted_folder(None, "Private");
    assert!(world.settle().is_some(), "the vault folder arrives");
    world.device("laptop").fs.user_write("Private/report.txt", b"the first draft, sealed before the server's word");
    assert!(world.settle().is_some());
    let f = world.server.vault_files().remove(0);
    let (id, older) = (f.id, f.encrypted_metadata.clone().unwrap());
    world.server.details_as_before(false);
    assert!(world.settle().is_some(), "the word is heard");
    let good: Vec<u8> = (0..CHUNK_BYTES + 777).map(|i| (i % 251) as u8).collect();
    world.device("laptop").fs.user_write("Private/report.txt", &good);
    assert!(world.settle().is_some());
    let whole = world.server.encrypted_contents()[0].ciphertexts.last().unwrap().clone();
    world.server.seed_version(id, &whole[..CHUNK_BYTES + 32]);
    world.settle();
    let said = issues(&world, "laptop");
    assert!(said.iter().any(|(kind, _)| kind == "withdrawn"), "the premise: the cut version is refused: {said:?}");
    world.server.put_details(id, &older);
    world.settle();
    assert!(
        world.device("laptop").fs.peek("Private/report.txt").as_deref() == Some(&good[..]),
        "the good copy stays: {:?} bytes here; issues {:?}",
        world.device("laptop").fs.peek("Private/report.txt").map(|b| b.len()),
        issues(&world, "laptop")
    );
}

/// The good version is put back on the server, as a restore in the browser does: the computers have it already, so nothing
/// comes down, and the notice has to go all the same. RED while only an operation carried out takes the notice away.
#[test]
fn a_version_put_back_takes_the_notice_with_it() {
    let s = saved_twice(7_010);
    let whole = s.world.server.vault_files().remove(0).ciphertext.unwrap();
    s.world.server.seed_version(s.id, &[]);
    s.world.settle();
    for d in ["laptop", "desktop"] {
        assert!(issues(&s.world, d).iter().any(|(kind, _)| kind == "withdrawn"), "{d}: the premise: refused, and said");
    }
    s.world.server.seed_version(s.id, &whole);
    assert!(s.world.settle().is_some());
    for d in ["laptop", "desktop"] {
        assert_eq!(s.world.device(d).fs.peek("Private/plan.txt").as_deref(), Some(V2), "{d}");
        assert!(issues(&s.world, d).is_empty(), "{d}: nothing is said any more: {:?}", issues(&s.world, d));
    }
}

/// The same for bytes that did not open (details from before the server's word, a container damaged where it is stored).
#[test]
fn damaged_bytes_put_right_take_the_notice_with_them() {
    let s = saved_twice_on(7_011, true);
    let whole = s.world.server.vault_files().remove(0).ciphertext.unwrap();
    let mut damaged = whole.clone();
    *damaged.last_mut().unwrap() ^= 1;
    s.world.server.seed_version(s.id, &damaged);
    s.world.settle();
    assert!(issues(&s.world, "laptop").iter().any(|(kind, _)| kind == "withdrawn"), "the premise: refused, and said");
    s.world.server.seed_version(s.id, &whole);
    assert!(s.world.settle().is_some());
    for d in ["laptop", "desktop"] {
        assert_eq!(s.world.device(d).fs.peek("Private/plan.txt").as_deref(), Some(V2), "{d}");
        assert!(issues(&s.world, d).is_empty(), "{d}: nothing is said any more: {:?}", issues(&s.world, d));
    }
}

/// The first look names other bytes than the details, and the second look, asked for to be sure, comes without the details,
/// every time. RED while that is decided again at once: asked for on every pass, for ever, with nothing said.
#[test]
fn two_looks_that_never_agree_are_said() {
    let s = saved_twice(7_012);
    let (server, id, details) = (s.world.server.clone(), s.id, s.details2.clone());
    let mut looks = 0;
    s.world.server.while_minting_a_download(move || {
        looks += 1;
        server.answer_with_details(id, (looks % 2 == 1).then_some(details.as_str()));
    });
    let mut world = s.world;
    world.devices.truncate(1);
    world.server.seed_version(id, &[]);
    world.settle_passes = 60;
    world.settle();
    assert_eq!(world.device("laptop").fs.peek("Private/plan.txt").as_deref(), Some(V2), "the copy is kept");
    assert!(issues(&world, "laptop").iter().any(|(kind, _)| kind == "keeps_failing"), "and it is said: {:?}", issues(&world, "laptop"));
}

/// Refused here, renamed by another computer, and edited here: the new name and the new text on both, no copy beside it. RED
/// if only a plain edit on the server is left out of the comparison, and not one that came with a new name.
#[test]
fn an_edit_of_the_kept_copy_of_a_file_renamed_elsewhere() {
    let s = saved_twice(7_013);
    s.world.server.seed_version(s.id, &[]);
    s.world.settle();
    let blob = renamed(&s, &s.details2, "plan B.txt");
    s.world.server.put_details(s.id, &blob);
    s.world.device("laptop").fs.user_write("Private/plan.txt", V3);
    assert!(s.world.settle().is_some());
    for d in ["laptop", "desktop"] {
        let fs = &s.world.device(d).fs;
        let files: Vec<String> = fs.all_paths().into_iter().filter(|p| fs.peek(p).is_some()).collect();
        assert_eq!(files, vec!["Private/plan B.txt".to_string()], "{d}: one file, under its new name");
        assert_eq!(fs.peek("Private/plan B.txt").as_deref(), Some(V3), "{d}: with the new text");
        assert!(issues(&s.world, d).is_empty(), "{d}: {:?}", issues(&s.world, d));
    }
}

/// Refused here, taken out of the vault, edited there, and put into another vault folder: the same end as for a file that was
/// never refused. RED if the refused version counts as a change where a file held outside its vault is planned: the edit then
/// goes up as a conflicted copy beside the refused file.
#[test]
fn an_edit_made_outside_the_vault_and_brought_back_into_another_folder() {
    let end = |refuse: bool| {
        let s = saved_twice(7_014);
        s.world.server.seed_encrypted_folder(None, "Second");
        s.world.server.seed_folder(None, "Open");
        assert!(s.world.settle().is_some());
        if refuse {
            s.world.server.seed_version(s.id, &[]);
            assert!(s.world.settle().is_some());
            assert!(issues(&s.world, "laptop").iter().any(|(kind, _)| kind == "withdrawn"), "the premise: refused, and said");
        }
        let laptop = &s.world.device("laptop").fs;
        laptop.user_rename("Private/plan.txt", "Open/plan.txt");
        assert!(s.world.settle().is_some());
        laptop.user_write("Open/plan.txt", V3);
        assert!(s.world.settle().is_some());
        laptop.user_rename("Open/plan.txt", "Second/plan.txt");
        assert!(s.world.settle().is_some());
        ["laptop", "desktop"].map(|d| {
            let fs = &s.world.device(d).fs;
            fs.all_paths().into_iter().filter_map(|p| fs.peek(&p).map(|b| (p, String::from_utf8(b).unwrap()))).collect::<Vec<_>>()
        })
    };
    let refused = end(true);
    assert_eq!(refused, end(false), "refused or not, it ends the same");
    assert_eq!(refused[1], vec![("Second/plan.txt".to_string(), String::from_utf8(V3.to_vec()).unwrap())], "the edit on the other computer");
}
