//! What a vault file's sealed details say of its bytes, and a link that
//! answers 404 (S101, B661).
//!
//! A container counts nothing and marks no end, so one cut after a whole chunk
//! or emptied still decrypts. A server that holds such bytes and reports their
//! own size and hash for them passes every check the transfer makes. The
//! details carry the hash of the container they were sealed with, which only a
//! holder of the key can write: bytes that are not that container are never
//! written to the disk, the copy there is kept, and an issue says why.

use jd_crypto::drive::CHUNK_BYTES;
use jd_sim::scenario::World;
use jd_sim::{sha256_hex, SimVault};

fn issues(world: &World, device: &str) -> Vec<(String, String)> {
    world
        .device(device)
        .store
        .open_issues()
        .unwrap()
        .iter()
        .map(|i| (i.kind.clone(), i.detail.clone()))
        .collect()
}

fn a_settled_vault_file(seed: u64) -> (World, i64, Vec<u8>) {
    let vault = SimVault::new(seed);
    let mut world = World::new(seed, &["laptop"]);
    world.give_vault("laptop", &vault);
    world.server.set_vault_public_key(1, &vault.public_key_b64);
    let private = world.server.seed_encrypted_folder(None, "Private");
    let plain: Vec<u8> = (0..CHUNK_BYTES + 777).map(|i| (i % 251) as u8).collect();
    let id = world.server.seed_vault_file(Some(private), "report.txt", &plain, &vault.public_key_b64);
    assert!(world.settle().is_some(), "the file comes down");
    assert_eq!(world.device("laptop").fs.peek("Private/report.txt"), Some(plain.clone()));
    (world, id, plain)
}

fn the_server_vouches_for(world: &World, id: i64, plain: &[u8], spoil: impl Fn(&[u8]) -> Vec<u8>, what: &str) {
    let whole = world.server.encrypted_contents()[0].ciphertexts.last().unwrap().clone();
    let spoiled = spoil(&whole);
    // Its own size and hash, its details left as they were.
    world.server.seed_version(id, &spoiled);
    world.settle();
    assert_eq!(
        world.device("laptop").fs.peek("Private/report.txt").as_deref(),
        Some(plain),
        "{what}: the copy on this computer is kept"
    );
    let said = issues(world, "laptop");
    assert!(
        said.iter().any(|(kind, detail)| kind == "withdrawn" && detail.contains("its details were sealed with")),
        "{what}: an issue says why: {said:?}"
    );
}

#[test]
fn a_vault_file_cut_after_a_whole_chunk_is_not_written() {
    let (world, id, plain) = a_settled_vault_file(101);
    the_server_vouches_for(&world, id, &plain, |whole| whole[..CHUNK_BYTES + 32].to_vec(), "cut");
}

#[test]
fn an_emptied_vault_file_is_not_written() {
    let (world, id, plain) = a_settled_vault_file(102);
    the_server_vouches_for(&world, id, &plain, |_| Vec::new(), "emptied");
}

#[test]
fn a_link_that_answers_404_is_waited_out_and_said() {
    let mut world = World::new(661, &["laptop"]);
    let id = world.server.seed_file(None, "a.txt", b"one");
    assert!(world.settle().is_some());
    world.server.seed_version(id, b"two");
    let lost = world.server.lose_blob(&sha256_hex(b"two")).expect("the new version's bytes");
    world.settle_passes = 60;
    world.settle();
    assert_eq!(world.device("laptop").fs.peek("a.txt"), Some(b"one".to_vec()), "the copy here is kept");
    let said = issues(&world, "laptop");
    assert!(
        said.iter().any(|(kind, detail)| kind == "keeps_failing" && detail.contains("404")),
        "the failing download is said: {said:?}"
    );
    world.server.restore_blob(lost);
    world.settle_passes = jd_sim::scenario::MAX_PASSES;
    assert!(world.settle().is_some(), "settles once the bytes are back");
    assert_eq!(world.device("laptop").fs.peek("a.txt"), Some(b"two".to_vec()));
    assert!(
        !issues(&world, "laptop").iter().any(|(kind, _)| kind == "keeps_failing"),
        "and the issue is lifted"
    );
}

fn sealed(world: &World, vault: &SimVault) -> (jd_crypto::drive::FileMetadata, i64, Vec<u8>) {
    let files = world.server.vault_files();
    assert_eq!(files.len(), 1, "one vault file: {files:?}");
    let f = &files[0];
    let key = jd_crypto::drive::open_wrapped_file_key(
        f.wrapped_file_key.as_deref().expect("a grant"),
        &vault.secret_key,
        &vault.public_key_b64,
    )
    .expect("the vault opens its key");
    let meta = jd_crypto::drive::decrypt_metadata(f.encrypted_metadata.as_deref().expect("its details"), &key)
        .expect("the details open");
    (meta, f.id, f.ciphertext.clone().expect("its bytes"))
}

/// What this computer puts up carries the hash of the container it made, an
/// edit carries its own, and a rename keeps it; another computer is held to it.
#[test]
fn a_computers_own_vault_file_carries_its_hash_and_another_is_held_to_it() {
    let vault = SimVault::new(1_101);
    let mut world = World::new(1_101, &["laptop", "desktop"]);
    world.give_vault("laptop", &vault);
    world.give_vault("desktop", &vault);
    world.server.set_vault_public_key(1, &vault.public_key_b64);
    world.server.seed_encrypted_folder(None, "Private");
    assert!(world.settle().is_some(), "the vault folder arrives");

    let first: Vec<u8> = (0..CHUNK_BYTES + 99).map(|i| (i % 241) as u8).collect();
    world.device("laptop").fs.user_write("Private/plan.txt", &first);
    assert!(world.settle().is_some());
    let (meta, id, stored) = sealed(&world, &vault);
    assert_eq!(meta.sha.as_deref(), Some(sha256_hex(&stored).as_str()), "sealed with its container's hash");
    assert_eq!(world.device("desktop").fs.peek("Private/plan.txt"), Some(first.clone()));

    let edited: Vec<u8> = (0..CHUNK_BYTES + 501).map(|i| (i % 239) as u8).collect();
    world.device("laptop").fs.user_write("Private/plan.txt", &edited);
    assert!(world.settle().is_some());
    let (meta, _, stored) = sealed(&world, &vault);
    assert_eq!(meta.sha.as_deref(), Some(sha256_hex(&stored).as_str()), "an edit seals its own");
    assert_eq!(world.device("desktop").fs.peek("Private/plan.txt"), Some(edited.clone()));

    world.device("laptop").fs.user_rename("Private/plan.txt", "Private/plan 2.txt");
    assert!(world.settle().is_some());
    let (meta, _, stored) = sealed(&world, &vault);
    assert_eq!(meta.name, "plan 2.txt");
    assert_eq!(meta.sha.as_deref(), Some(sha256_hex(&stored).as_str()), "a rename keeps it");

    // Cut by the server after a whole chunk, with numbers to match.
    world.server.seed_version(id, &stored[..CHUNK_BYTES + 32]);
    world.settle();
    for device in ["laptop", "desktop"] {
        assert_eq!(
            world.device(device).fs.peek("Private/plan 2.txt"),
            Some(edited.clone()),
            "{device} keeps its copy"
        );
        let said = issues(&world, device);
        assert!(
            said.iter().any(|(kind, detail)| kind == "withdrawn" && detail.contains("its details were sealed with")),
            "{device} says why: {said:?}"
        );
    }
}
