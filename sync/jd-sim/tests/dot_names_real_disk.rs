//! S46 on the real disk: the engine and `OsVfs` in a folder of their own, the
//! mock server holding folders named `..` and `.`. A folder called `..` once
//! led out of the sync folder: an editor of a folder the member owns could
//! write the member's `~/.bashrc`, and the member's own file there went up to
//! the server as a conflict copy. The sim's disk cannot show it, since its
//! paths are only keys; this runs where `..` means what it means.
//!
//! One test in its own binary, because it points `HOME` (where the real trash
//! goes) at its own folder.

use std::collections::BTreeMap;
use std::path::{Path, PathBuf};

use jd_core::execute::ExecEnv;
use jd_core::reconcile::Context;
use jd_core::round::DeletePolicy;
use jd_core::store::Store;
use jd_sim::{MockServer, SimClock, SimNet};
use jd_vfs::{OsVfs, Vfs};

struct Play {
    home: PathBuf,
    root: PathBuf,
    clock: SimClock,
    server: MockServer,
    net: SimNet,
    store: Store,
    vfs: OsVfs,
}

fn play(base: &Path, tag: &str) -> Play {
    // Folders above home, so a `..` or two that got out would still land in
    // this test's own folder, where the check below sees it.
    let home = base.join(tag).join("p1/p2/p3/home");
    let root = home.join("Joinery Drive");
    std::fs::create_dir_all(&root).unwrap();
    let clock = SimClock::new();
    let server = MockServer::new(clock.clone());
    let net = SimNet::new(server.clone(), clock.clone(), 7, "laptop");
    let store = Store::open_in_memory().unwrap();
    let vfs = OsVfs::new(root.clone(), base.join(tag).join("spool")).unwrap();
    let root = vfs.root_path().to_path_buf();
    Play {
        home,
        root,
        clock,
        server,
        net,
        store,
        vfs,
    }
}

impl Play {
    /// One pass; whether it planned anything.
    fn pass(&self, n: usize) -> bool {
        let clock = self.clock.clone();
        let now = move || clock.now_ms();
        let namer = |n: &str, s: u32| jd_vfs::conflict_copy_name(n, "2026-12-24", "laptop", s);
        let env = ExecEnv {
            store: &self.store,
            vfs: &self.vfs,
            api: &self.net,
            now_ms: &now,
            conflict_name: &namer,
            vault: None,
            stand_down: &|| false,
        };
        let ctx = Context {
            date: "2026-12-24".into(),
            device_name: "laptop".into(),
            conflict_suffix: 1,
            personality: self.vfs.personality(),
            trace: false,
        };
        let mut k = 0u64;
        let mut keys = || {
            k += 1;
            format!("key-{n}-{k}")
        };
        let outcome = jd_core::pass::run_pass(&env, &ctx, DeletePolicy::Guard, &mut keys)
            .expect("a pass runs");
        self.clock.advance_ms(3_600_000);
        !outcome.round.plan.ops.is_empty()
    }

    /// Passes until one plans nothing, at most `most`; whether it settled.
    fn settle(&self, most: usize) -> bool {
        (0..most).any(|n| !self.pass(n))
    }

    /// Every file and folder outside the sync folder, from the test's top.
    ///
    /// Listed from the top's resolved spelling, the one the sync folder is
    /// held in: on Windows that starts `\\?\`, and a path spelled the other
    /// way is never equal to it.
    fn outside(&self, top: &Path) -> BTreeMap<String, Option<Vec<u8>>> {
        let top = std::fs::canonicalize(top).unwrap();
        let mut out = BTreeMap::new();
        walk(&top, &top, &self.root, &mut out);
        out
    }

    /// A file inside the sync folder by its names joined with `/`, joined on
    /// one by one: a `\\?\` path takes no `/` as a separator.
    fn inside(&self, rel: &str) -> Option<Vec<u8>> {
        let path = rel
            .split('/')
            .fold(self.root.clone(), |p, name| p.join(name));
        std::fs::read(path).ok()
    }
}

fn walk(top: &Path, dir: &Path, skip: &Path, out: &mut BTreeMap<String, Option<Vec<u8>>>) {
    let Ok(rd) = std::fs::read_dir(dir) else {
        return;
    };
    for e in rd.flatten() {
        let p = e.path();
        if p == skip {
            continue;
        }
        let rel = p.strip_prefix(top).unwrap().display().to_string();
        if p.is_dir() {
            out.insert(rel, None);
            walk(top, &p, skip, out);
        } else {
            out.insert(rel, std::fs::read(&p).ok());
        }
    }
}

#[test]
fn folders_named_dot_and_dot_dot_stay_inside_the_sync_folder() {
    let base = std::env::temp_dir().join(format!("jd-dot-names-{}", std::process::id()));
    let _ = std::fs::remove_dir_all(&base);
    std::fs::create_dir_all(&base).unwrap();
    // The real trash, kept in this folder too.
    std::env::set_var("HOME", base.join("trash-home"));
    std::env::set_var("XDG_DATA_HOME", base.join("trash-home/.local/share"));

    // An editor of a folder the member owns makes `..` in it, `..` in that,
    // and files there that would be the member's own.
    {
        let p = play(&base, "shared");
        std::fs::write(p.home.join(".bashrc"), "the member's own .bashrc").unwrap();
        std::fs::create_dir_all(p.home.join(".config/autostart")).unwrap();
        let shared = p.server.seed_folder(None, "Shared");
        p.server
            .seed_file(Some(shared), "ordinary.txt", b"ordinary");
        assert!(p.settle(4), "the ordinary folder settles");
        let before = p.outside(&base.join("shared"));

        let up1 = p.server.seed_folder(Some(shared), "..");
        let up2 = p.server.seed_folder(Some(up1), "..");
        p.server.seed_file(Some(up2), "planted.txt", b"planted");
        p.server
            .seed_file(Some(up2), ".bashrc", b"the editor's .bashrc");
        let config = p.server.seed_folder(Some(up2), ".config");
        let auto = p.server.seed_folder(Some(config), "autostart");
        p.server
            .seed_file(Some(auto), "evil.desktop", b"[Desktop Entry]");
        let settled = p.settle(8);

        let after = p.outside(&base.join("shared"));
        assert_eq!(after, before, "nothing outside the sync folder changed");
        assert!(settled, "it settles: a later pass plans nothing");
        assert_eq!(
            p.inside("Shared/%2E%2E/%2E%2E/.bashrc").as_deref(),
            Some(&b"the editor's .bashrc"[..])
        );
        assert!(p.inside("Shared/%2E%2E/%2E%2E/planted.txt").is_some());
        assert!(p
            .inside("Shared/%2E%2E/%2E%2E/.config/autostart/evil.desktop")
            .is_some());
        let names: Vec<String> = p.server.tree().keys().cloned().collect();
        assert!(
            names.iter().any(|n| n == "Shared/../../.bashrc"),
            "the server keeps its names; nothing renames or trashes them: {names:?}"
        );
        assert!(
            !names.iter().any(|n| n.contains("conflicted copy")),
            "nothing of the member's went up as a conflict copy: {names:?}"
        );
    }

    // A `..` at the top of the Drive: the member's own file beside the sync
    // folder has the name of one in it.
    {
        let p = play(&base, "top");
        std::fs::write(p.home.join("mine.txt"), "the member's own file").unwrap();
        std::fs::write(p.root.join("synced.txt"), "a synced file").unwrap();
        assert!(p.settle(4), "the first file settles");
        let before = p.outside(&base.join("top"));
        let up = p.server.seed_folder(None, "..");
        p.server
            .seed_file(Some(up), "mine.txt", b"the editor's mine.txt");
        let settled = p.settle(8);
        assert_eq!(
            p.outside(&base.join("top")),
            before,
            "nothing outside the sync folder changed"
        );
        assert!(settled, "it settles");
        assert_eq!(
            p.inside("%2E%2E/mine.txt").as_deref(),
            Some(&b"the editor's mine.txt"[..])
        );
    }

    // A folder named `.`, whose files share names with its parent's.
    {
        let p = play(&base, "dot");
        let shared = p.server.seed_folder(None, "Shared");
        p.server.seed_file(Some(shared), "a.txt", b"a");
        assert!(p.settle(4), "the folder settles");
        let dot = p.server.seed_folder(Some(shared), ".");
        p.server.seed_file(Some(dot), "a.txt", b"another a");
        p.server.seed_file(Some(dot), "b.txt", b"b");
        assert!(p.settle(8), "a folder named . settles");
        assert_eq!(
            p.inside("Shared/a.txt").as_deref(),
            Some(&b"a"[..]),
            "its parent's file is its parent's"
        );
        assert_eq!(
            p.inside("Shared/%2E/a.txt").as_deref(),
            Some(&b"another a"[..])
        );
        assert_eq!(p.inside("Shared/%2E/b.txt").as_deref(), Some(&b"b"[..]));
    }

    let _ = std::fs::remove_dir_all(&base);
}
