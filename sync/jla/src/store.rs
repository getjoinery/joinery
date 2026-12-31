//! What the app keeps between runs.
//!
//! `config.json` in the app's folder holds the sites this computer is paired
//! with, in the order paired, each with an id made when its pairing was
//! approved, and the profile and Ollama settings of the site the app follows
//! (so a start does not prepare one model and then another), and what the
//! person answered about each extra model offered to this computer.
//!
//! The app passwords are kept apart from the file: all of them in one slot of
//! the system credential store (macOS Keychain, Windows Credential Manager;
//! a 0600 file where there is none), as a JSON object, site id to password.
//! One slot, so there is one keychain item whatever the number of sites.
//! Windows keeps a value as UTF-16 and allows 2560 bytes, 1280 characters,
//! which is where `MAX_SITES` comes from. A key for web searches is in it too.
//!
//! The passwords in the addresses the sites gave for programs are in
//! `site_addresses.json`, which only this user can read, as the key of the home
//! address is: they open the AI and nothing else, the person pastes them into
//! programs that keep them in files of their own, and the slot has no room.
//!
//! An app before 0.3 kept one site (`site` and `name` in the file) and its
//! password alone in the slot. `Store::open` carries that over: the file is
//! written in list form first, then the slot is rewritten as the one-entry
//! object. Stopped between the two, the slot still holds the bare password,
//! and a list of one site with a slot that is not a JSON object means exactly
//! that: the next read finishes it. The password is never in neither place.
//!
//! A slot that cannot be read (a locked keychain, a start over SSH) is not a
//! site that left: `password` answers `Unreadable` and the site stays listed.
//! A slot that opens and has nothing for a site answers `Missing`.

use jd_platform::secret::{Custody, Secret, SecretError, SecretStore};
use serde::{Deserialize, Serialize};
use serde_json::Value;
use std::collections::BTreeMap;
use std::path::{Path, PathBuf};
use std::sync::Mutex;

pub const KEYCHAIN_SERVICE: &str = "com.joinery.localai";

/// The most sites one computer is paired with: what one Windows credential
/// holds (see `SLOT_LIMIT_UTF16`).
pub const MAX_SITES: usize = 12;

/// The longest value Windows Credential Manager keeps, in UTF-16 units.
pub const SLOT_LIMIT_UTF16: usize = 1280;

/// The passwords in the addresses the sites gave for programs, by site id.
const ADDRESSES: &str = "site_addresses.json";

/// The key for web searches, among the passwords in the slot. No site has this id.
const SEARCH_KEY: &str = "brave";

/// A paired site as the file keeps it.
#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct SavedSite {
    /// Made when the pairing was approved; the key of its password in the slot.
    pub id: String,
    pub base: String,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub name: Option<String>,
}

/// The profile and Ollama settings last taken from the site the app follows.
#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct Followed {
    pub site: String,
    pub profile: Value,
    pub env: Vec<(String, String)>,
}

#[derive(Debug, Default, Clone, Serialize, Deserialize)]
struct Saved {
    /// The one site of an app before 0.3. Never written again.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    site: Option<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    name: Option<String>,
    #[serde(default)]
    sites: Vec<SavedSite>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    followed: Option<Followed>,
    /// Extra models answered about, by model name: true to have it, false not to.
    #[serde(default, skip_serializing_if = "BTreeMap::is_empty")]
    extras: BTreeMap<String, bool>,
    /// The version of Ollama the app was updated to, when not its own pin.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    ollama: Option<String>,
    /// One that did not work here, so it is not offered again.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    ollama_refused: Option<String>,
    /// Updates put off: what, the version, and until when (Unix time).
    #[serde(default, skip_serializing_if = "BTreeMap::is_empty")]
    put_off: BTreeMap<String, (String, u64)>,
}

/// The version of Ollama `dir`'s app was updated to, read without opening the
/// credential store.
pub fn kept_ollama(dir: &Path) -> Option<String> {
    let saved: Saved = serde_json::from_slice(&std::fs::read(dir.join("config.json")).ok()?).ok()?;
    saved.ollama
}

/// Write a file that only this user can read.
pub fn write_private(path: &Path, text: &str) -> std::io::Result<()> {
    use std::io::Write;
    let _ = std::fs::remove_file(path);
    let mut open = std::fs::OpenOptions::new();
    open.write(true).create_new(true);
    #[cfg(unix)]
    std::os::unix::fs::OpenOptionsExt::mode(&mut open, 0o600);
    let mut file = open.open(path)?;
    file.write_all(text.as_bytes())?;
    // On the disk before it takes another's place: a power cut leaves one or the other.
    file.sync_all()
}

fn not_saved(e: std::io::Error) -> String {
    format!("it could not be saved ({e})")
}

/// What the slot says of one site's password.
#[derive(Debug, Clone, PartialEq)]
pub enum Password {
    Known(String),
    /// The slot opens and holds nothing for this site.
    Missing,
    /// The slot cannot be read right now.
    Unreadable(String),
}

/// The one slot the passwords live in. A trait so tests can lock it.
pub trait Slot: Send {
    /// `Ok(None)` when the slot opens and is empty.
    fn get(&self) -> Result<Option<String>, String>;
    fn set(&self, value: &str) -> Result<(), String>;
    fn delete(&self) -> Result<(), String>;
}

/// The system credential store, or the file where there is none.
pub struct SystemSlot {
    store: SecretStore,
    /// This computer has a credential store the passwords belong in.
    native: bool,
}

impl SystemSlot {
    pub fn new(store: SecretStore, native: bool) -> SystemSlot {
        SystemSlot { store, native }
    }
}

impl Slot for SystemSlot {
    fn get(&self) -> Result<Option<String>, String> {
        match self.store.get(Secret::ApiSecret) {
            Ok(v) if v.is_empty() => Ok(None),
            Ok(v) => Ok(Some(v)),
            // Nothing found is "nothing there" only when the credential store
            // itself said so. When it could not be opened (locked, or failing
            // in a way nobody named) the store falls back to its file, and an
            // empty file says nothing about what the keychain holds.
            Err(SecretError::NotFound(_)) if self.native && self.store.custody() == Custody::File => {
                Err("this computer's credential store could not be opened".into())
            }
            Err(SecretError::NotFound(_)) => Ok(None),
            Err(e) => Err(e.to_string()),
        }
    }

    fn set(&self, value: &str) -> Result<(), String> {
        self.store.set(Secret::ApiSecret, value).map_err(|e| e.to_string())
    }

    fn delete(&self) -> Result<(), String> {
        self.store.delete(Secret::ApiSecret).map_err(|e| e.to_string())
    }
}

pub struct Store {
    dir: PathBuf,
    saved: Mutex<Saved>,
    slot: Mutex<Box<dyn Slot>>,
    /// Opens the slot again; None for a slot a test handed in.
    reopen: Option<fn(&Path) -> Box<dyn Slot>>,
}

fn open_slot(dir: &Path) -> Box<dyn Slot> {
    // Tests keep the credential in a file in their own folder.
    if std::env::var("JLA_HOME").is_ok() {
        Box::new(SystemSlot::new(SecretStore::file_only(KEYCHAIN_SERVICE, dir), false))
    } else {
        Box::new(SystemSlot::new(SecretStore::open(KEYCHAIN_SERVICE, dir), cfg!(any(target_os = "macos", windows))))
    }
}

impl Store {
    pub fn default_dir() -> PathBuf {
        if let Ok(d) = std::env::var("JLA_HOME") {
            return PathBuf::from(d);
        }
        let home = jd_platform::dirs::home_dir();
        if cfg!(windows) {
            let local = std::env::var_os("LOCALAPPDATA").map(PathBuf::from).unwrap_or_else(|| home.join("AppData/Local"));
            return local.join("Joinery Local AI");
        }
        if cfg!(target_os = "macos") {
            home.join("Library/Application Support/Joinery Local AI")
        } else {
            home.join(".local/share/joinery-local-ai")
        }
    }

    pub fn open(dir: &Path) -> std::io::Result<Store> {
        std::fs::create_dir_all(dir)?;
        let slot = open_slot(dir);
        Store::with_slot(dir, slot, Some(open_slot))
    }

    /// A store over a slot the caller made (tests).
    pub fn open_with(dir: &Path, slot: Box<dyn Slot>) -> std::io::Result<Store> {
        std::fs::create_dir_all(dir)?;
        Store::with_slot(dir, slot, None)
    }

    fn with_slot(dir: &Path, slot: Box<dyn Slot>, reopen: Option<fn(&Path) -> Box<dyn Slot>>) -> std::io::Result<Store> {
        // No file is a first start. A file that is there and cannot be read
        // or understood is not an empty list: the passwords in the slot are
        // kept by that list, so the app stops and touches nothing.
        let path = dir.join("config.json");
        let saved = match std::fs::read_to_string(&path) {
            Ok(text) => serde_json::from_str(&text).map_err(|e| {
                std::io::Error::new(std::io::ErrorKind::InvalidData, format!("{} cannot be understood ({e}). Put it right or move it away; nothing was changed.", path.display()))
            })?,
            Err(e) if e.kind() == std::io::ErrorKind::NotFound => Saved::default(),
            Err(e) => return Err(std::io::Error::new(e.kind(), format!("{} cannot be read ({e}); nothing was changed.", path.display()))),
        };
        let store = Store { dir: dir.to_path_buf(), saved: Mutex::new(saved), slot: Mutex::new(slot), reopen };
        store.carry_over();
        Ok(store)
    }

    /// An app before 0.3 kept one site. Write the file in list form first;
    /// the slot is rewritten by the next read of it (`passwords`).
    fn carry_over(&self) {
        if self.saved.lock().unwrap().site.is_none() {
            return;
        }
        // A pairing begun and never approved left a site and no password:
        // that is no site. A slot that cannot be read may hold one: keep it.
        let slot = self.slot.lock().unwrap().get();
        let nothing_there = matches!(slot, Ok(None));
        // An earlier start may have rewritten the slot and failed to write the
        // file (a full disk): the id is then the one the slot already uses.
        let id_in_slot = match slot.as_ref().ok().and_then(|v| v.as_deref()).map(serde_json::from_str::<Value>) {
            Some(Ok(Value::Object(o))) if o.len() == 1 => o.keys().next().cloned(),
            _ => None,
        };
        let mut s = self.saved.lock().unwrap();
        let Some(base) = s.site.take() else { return };
        let name = s.name.take();
        if s.sites.is_empty() && !nothing_there {
            s.sites.push(SavedSite { id: id_in_slot.unwrap_or_else(new_id), base, name });
        }
        self.write(&s);
    }

    /// Open the slot again: one that was locked when the app started stays
    /// so for the life of that handle.
    pub fn reopen_slot(&self) {
        if let Some(open) = self.reopen {
            *self.slot.lock().unwrap() = open(&self.dir);
        }
    }

    pub fn dir(&self) -> &Path {
        &self.dir
    }

    pub fn models_dir(&self) -> PathBuf {
        Store::models_in(&self.dir)
    }

    /// Where the models are, in the app's folder `dir`.
    pub fn models_in(dir: &Path) -> PathBuf {
        dir.join("models")
    }

    pub fn sites(&self) -> Vec<SavedSite> {
        self.saved.lock().unwrap().sites.clone()
    }

    /// Add a site at the end of the list and return it, or say why not.
    pub fn add_site(&self, base: &str, name: Option<&str>) -> Result<SavedSite, String> {
        let mut s = self.saved.lock().unwrap();
        if s.sites.len() >= MAX_SITES {
            return Err(too_many());
        }
        let mut id = new_id();
        while s.sites.iter().any(|x| x.id == id) {
            id = new_id();
        }
        let site = SavedSite { id, base: base.to_string(), name: name.map(str::to_string) };
        s.sites.push(site.clone());
        self.write(&s);
        Ok(site)
    }

    pub fn remove_site(&self, id: &str) {
        let mut s = self.saved.lock().unwrap();
        let before = s.sites.len();
        s.sites.retain(|x| x.id != id);
        let followed_gone = s.followed.as_ref().map(|f| f.site == id).unwrap_or(false);
        if followed_gone {
            s.followed = None;
        }
        if s.sites.len() != before || followed_gone {
            self.write(&s);
        }
        drop(s);
        let _ = self.set_address(id, None);
    }

    /// The password in the address this site gave for programs.
    pub fn address(&self, id: &str) -> Option<String> {
        self.addresses().ok()?.remove(id)
    }

    /// Could one of this site be kept? Tried before the site gives it, which
    /// ends the one there is.
    pub fn can_keep_address(&self, id: &str) -> Result<(), String> {
        let mut all = self.addresses()?;
        all.insert(id.into(), "x".repeat(128));
        let tmp = self.dir.join(format!("{ADDRESSES}.tmp"));
        write_private(&tmp, &encode(&all)).and_then(|()| std::fs::remove_file(&tmp)).map_err(not_saved)
    }

    /// Keep, replace or (None) forget it.
    pub fn set_address(&self, id: &str, password: Option<&str>) -> Result<(), String> {
        let mut all = self.addresses()?;
        let before = match password {
            Some(p) => all.insert(id.into(), p.into()),
            None => all.remove(id),
        };
        if before.as_deref() == password {
            return Ok(());
        }
        let tmp = self.dir.join(format!("{ADDRESSES}.tmp"));
        write_private(&tmp, &encode(&all)).and_then(|()| std::fs::rename(&tmp, self.dir.join(ADDRESSES))).map_err(not_saved)
    }

    /// A file that cannot be read may hold those of every site, so it is not
    /// taken for none, nor written over. One that is no list holds nothing for
    /// anybody: the next address starts it again.
    fn addresses(&self) -> Result<BTreeMap<String, String>, String> {
        match std::fs::read(self.dir.join(ADDRESSES)) {
            Ok(text) => Ok(serde_json::from_slice(&text).unwrap_or_default()),
            Err(e) if e.kind() == std::io::ErrorKind::NotFound => Ok(BTreeMap::new()),
            Err(e) => Err(format!("{ADDRESSES} cannot be read ({e})")),
        }
    }

    pub fn set_name(&self, id: &str, name: Option<&str>) {
        let mut s = self.saved.lock().unwrap();
        let Some(site) = s.sites.iter_mut().find(|x| x.id == id) else { return };
        if site.name.as_deref() == name {
            return;
        }
        site.name = name.map(str::to_string);
        self.write(&s);
    }

    pub fn followed(&self) -> Option<Followed> {
        self.saved.lock().unwrap().followed.clone()
    }

    pub fn set_followed(&self, followed: Option<&Followed>) {
        let mut s = self.saved.lock().unwrap();
        if s.followed.as_ref() == followed {
            return;
        }
        s.followed = followed.cloned();
        self.write(&s);
    }

    /// What was answered about an extra model; None when it was never asked.
    pub fn extra_choice(&self, model: &str) -> Option<bool> {
        self.saved.lock().unwrap().extras.get(model).copied()
    }

    pub fn set_extra_choice(&self, model: &str, wanted: bool) {
        let mut s = self.saved.lock().unwrap();
        if s.extras.insert(model.to_string(), wanted) != Some(wanted) {
            self.write(&s);
        }
    }

    pub fn ollama(&self) -> Option<String> {
        self.saved.lock().unwrap().ollama.clone()
    }

    pub fn set_ollama(&self, version: &str) {
        let mut s = self.saved.lock().unwrap();
        s.ollama = Some(version.into());
        self.write(&s);
    }

    pub fn ollama_refused(&self) -> Option<String> {
        self.saved.lock().unwrap().ollama_refused.clone()
    }

    pub fn refuse_ollama(&self, version: &str) {
        let mut s = self.saved.lock().unwrap();
        s.ollama_refused = Some(version.into());
        self.write(&s);
    }

    pub fn put_off(&self, what: &str, version: &str, until: u64) {
        let mut s = self.saved.lock().unwrap();
        s.put_off.insert(what.into(), (version.into(), until));
        self.write(&s);
    }

    pub fn is_put_off(&self, what: &str, version: &str, now: u64) -> bool {
        self.saved.lock().unwrap().put_off.get(what).is_some_and(|(v, until)| v == version && now < *until)
    }

    /// Every password, site id to password. `Err` when the slot cannot be read.
    ///
    /// A slot holding something that is not a JSON object is an old app's bare
    /// password. With one site in the list it is that site's, and the slot is
    /// rewritten as the object here (the carry-over's second half).
    pub fn passwords(&self) -> Result<BTreeMap<String, String>, String> {
        self.secrets().map(|(passwords, _)| passwords)
    }

    /// Every password, and the key for web searches, in one read: on a Mac
    /// each may ask the person.
    pub fn secrets(&self) -> Result<(BTreeMap<String, String>, Option<String>), String> {
        let mut all = self.kept()?;
        let key = all.remove(SEARCH_KEY);
        Ok((all, key))
    }

    /// Keep or (None) forget the key for web searches.
    pub fn set_search_key(&self, key: Option<&str>) -> Result<(), String> {
        self.keep(SEARCH_KEY, key, || "There is no room for the key beside the sign-ins of so many sites. Leave one first.".into())
    }

    fn kept(&self) -> Result<BTreeMap<String, String>, String> {
        let slot = self.slot.lock().unwrap();
        let Some(text) = slot.get()? else { return Ok(BTreeMap::new()) };
        let sites = self.saved.lock().unwrap().sites.clone();
        if let Ok(Value::Object(o)) = serde_json::from_str::<Value>(&text) {
            let all: BTreeMap<String, String> = o.into_iter().filter_map(|(k, v)| v.as_str().map(|p| (k, p.to_string()))).collect();
            // A password whose site is no longer listed could not be removed
            // when the site was (the slot was unreadable then): it goes now.
            let kept: BTreeMap<String, String> = all.iter().filter(|(k, _)| *k == SEARCH_KEY || sites.iter().any(|s| s.id == **k)).map(|(k, v)| (k.clone(), v.clone())).collect();
            if kept.len() != all.len() {
                let _ = if kept.is_empty() { slot.delete() } else { slot.set(&encode(&kept)) };
            }
            return Ok(kept);
        }
        let mut map = BTreeMap::new();
        if sites.len() == 1 {
            map.insert(sites[0].id.clone(), text);
            slot.set(&encode(&map))?;
            match slot.get()? {
                Some(back) if back == encode(&map) => {}
                _ => return Err("the saved sign-in could not be read back".into()),
            }
        }
        Ok(map)
    }

    pub fn password(&self, id: &str) -> Password {
        match self.passwords() {
            Ok(map) => map.get(id).cloned().map(Password::Known).unwrap_or(Password::Missing),
            Err(e) => Password::Unreadable(e),
        }
    }

    /// Keep, replace or (None) forget one site's password.
    pub fn set_password(&self, id: &str, value: Option<&str>) -> Result<(), String> {
        self.keep(id, value, too_many)
    }

    fn keep(&self, id: &str, value: Option<&str>, no_room: impl Fn() -> String) -> Result<(), String> {
        let mut map = self.kept()?;
        match value {
            Some(v) => {
                map.insert(id.to_string(), v.to_string());
            }
            None => {
                if map.remove(id).is_none() {
                    return Ok(());
                }
            }
        }
        let slot = self.slot.lock().unwrap();
        if map.is_empty() {
            return slot.delete();
        }
        let text = encode(&map);
        if text.encode_utf16().count() > SLOT_LIMIT_UTF16 {
            return Err(no_room());
        }
        slot.set(&text)
    }

    /// Forget every password, and the key for web searches.
    pub fn clear_passwords(&self) -> Result<(), String> {
        self.slot.lock().unwrap().delete()
    }

    fn write(&self, s: &Saved) {
        let tmp = self.dir.join("config.json.tmp");
        if std::fs::write(&tmp, serde_json::to_vec_pretty(s).unwrap_or_default()).is_ok() {
            let _ = std::fs::rename(&tmp, self.dir.join("config.json"));
        }
    }
}

pub fn too_many() -> String {
    format!("This computer is added to {MAX_SITES} sites, the most it can keep. Leave one first.")
}

fn encode(map: &BTreeMap<String, String>) -> String {
    serde_json::to_string(map).unwrap_or_else(|_| "{}".into())
}

/// Eight hex characters. Short on purpose: the ids share the slot's 1280
/// characters with the passwords.
fn new_id() -> String {
    use ring::rand::{SecureRandom, SystemRandom};
    let mut b = [0u8; 4];
    if SystemRandom::new().fill(&mut b).is_err() {
        let n = std::time::SystemTime::now().duration_since(std::time::UNIX_EPOCH).map(|d| d.subsec_nanos()).unwrap_or(0);
        b = n.to_le_bytes();
    }
    b.iter().map(|x| format!("{x:02x}")).collect()
}

#[cfg(test)]
pub mod tests {
    use super::*;
    use std::sync::Arc;

    /// A slot in memory that a test can lock.
    #[derive(Clone, Default)]
    pub struct FakeSlot {
        pub value: Arc<Mutex<Option<String>>>,
        pub locked: Arc<Mutex<bool>>,
    }

    impl Slot for FakeSlot {
        fn get(&self) -> Result<Option<String>, String> {
            if *self.locked.lock().unwrap() {
                return Err("the keychain is locked".into());
            }
            Ok(self.value.lock().unwrap().clone())
        }
        fn set(&self, value: &str) -> Result<(), String> {
            if *self.locked.lock().unwrap() {
                return Err("the keychain is locked".into());
            }
            *self.value.lock().unwrap() = Some(value.to_string());
            Ok(())
        }
        fn delete(&self) -> Result<(), String> {
            if *self.locked.lock().unwrap() {
                return Err("the keychain is locked".into());
            }
            *self.value.lock().unwrap() = None;
            Ok(())
        }
    }

    /// A folder for one test. Threads of a test may still write to it when the
    /// test ends, so many are left; each run removes those of runs over an hour ago.
    pub fn temp_dir(tag: &str) -> PathBuf {
        static SWEPT: std::sync::Once = std::sync::Once::new();
        SWEPT.call_once(|| {
            for old in std::fs::read_dir(std::env::temp_dir()).into_iter().flatten().flatten() {
                let name = old.file_name().to_string_lossy().into_owned();
                let mut ends = name.rsplit('-');
                let id = ends.next().is_some_and(|e| e.len() == 8 && e.bytes().all(|b| b.is_ascii_hexdigit()));
                let run = ends.next().is_some_and(|e| !e.is_empty() && e.bytes().all(|b| b.is_ascii_digit()));
                let age = old.metadata().and_then(|m| m.modified()).ok().and_then(|t| t.elapsed().ok());
                if name.starts_with("jla-") && id && run && age.is_some_and(|a| a.as_secs() > 3600) {
                    let _ = std::fs::remove_dir_all(old.path());
                }
            }
        });
        let d = std::env::temp_dir().join(format!("jla-{tag}-{}-{}", std::process::id(), new_id()));
        std::fs::create_dir_all(&d).unwrap();
        d
    }

    /// A password of the shape the site mints: a prefix, 16 and 52 characters.
    fn password(n: usize) -> String {
        format!("jyapp{n:03}-{}-{}", "a".repeat(16), "b".repeat(52))
    }

    #[test]
    fn an_update_is_remembered_and_an_older_file_has_none() {
        let dir = temp_dir("kept-ollama");
        std::fs::create_dir_all(&dir).unwrap();
        assert_eq!(kept_ollama(&dir), None);
        std::fs::write(dir.join("config.json"), r#"{"sites":[],"extras":{"m":true}}"#).unwrap();
        let store = Store::open_with(&dir, Box::new(FakeSlot::default())).unwrap();
        assert_eq!((store.ollama(), store.ollama_refused(), kept_ollama(&dir)), (None, None, None));
        store.set_extra_choice("m", true);
        assert!(!std::fs::read_to_string(dir.join("config.json")).unwrap().contains("ollama"), "nothing is written of it before there is one");
        store.set_ollama("0.40.26");
        store.refuse_ollama("0.40.27");
        store.put_off("app", "9.0.0", 100);
        assert_eq!(kept_ollama(&dir).as_deref(), Some("0.40.26"));
        let again = Store::open_with(&dir, Box::new(FakeSlot::default())).unwrap();
        assert_eq!(again.ollama_refused().as_deref(), Some("0.40.27"));
        assert!(again.is_put_off("app", "9.0.0", 99) && !again.is_put_off("app", "9.0.0", 100));
        std::fs::remove_dir_all(&dir).unwrap();
    }

    #[test]
    fn sites_are_kept_in_order_each_with_its_own_password() {
        let dir = temp_dir("list");
        let slot = FakeSlot::default();
        let store = Store::open_with(&dir, Box::new(slot.clone())).unwrap();
        let a = store.add_site("https://a.example", Some("Studio")).unwrap();
        let b = store.add_site("https://b.example", None).unwrap();
        assert_ne!(a.id, b.id);
        assert_eq!(a.id.len(), 8);
        store.set_password(&a.id, Some("pa")).unwrap();
        store.set_password(&b.id, Some("pb")).unwrap();
        assert_eq!(store.password(&a.id), Password::Known("pa".into()));
        assert_eq!(store.password(&b.id), Password::Known("pb".into()));

        // Another run reads the same list and the same slot.
        let again = Store::open_with(&dir, Box::new(slot.clone())).unwrap();
        assert_eq!(again.sites(), vec![a.clone(), b.clone()]);
        assert_eq!(again.password(&b.id), Password::Known("pb".into()));

        // Forgetting one leaves the other; forgetting the last empties the slot.
        again.set_password(&a.id, None).unwrap();
        again.remove_site(&a.id);
        assert_eq!(again.sites(), vec![b.clone()]);
        assert_eq!(again.password(&a.id), Password::Missing);
        assert_eq!(again.password(&b.id), Password::Known("pb".into()));
        again.set_password(&b.id, None).unwrap();
        assert!(slot.value.lock().unwrap().is_none());
        let _ = std::fs::remove_dir_all(&dir);
    }

    #[test]
    fn a_full_slot_fits_what_windows_keeps_and_one_more_site_is_refused() {
        let dir = temp_dir("full");
        let store = Store::open_with(&dir, Box::new(FakeSlot::default())).unwrap();
        let mut map = BTreeMap::new();
        for n in 0..MAX_SITES {
            let s = store.add_site(&format!("https://s{n}.example"), None).unwrap();
            store.set_password(&s.id, Some(&password(n))).unwrap();
            map.insert(s.id, password(n));
        }
        let units = encode(&map).encode_utf16().count();
        assert!(units <= SLOT_LIMIT_UTF16, "{units} UTF-16 units for {MAX_SITES} sites");
        let refused = store.add_site("https://one-more.example", None).unwrap_err();
        assert!(refused.contains("Leave one first"), "{refused}");
        assert_eq!(store.sites().len(), MAX_SITES);
        let _ = std::fs::remove_dir_all(&dir);
    }

    #[test]
    fn the_address_of_a_site_goes_with_it_and_only_this_user_can_read_it() {
        let dir = temp_dir("addresses");
        let store = Store::open_with(&dir, Box::new(FakeSlot::default())).unwrap();
        let ids: Vec<String> = ["a", "b"].iter().map(|n| store.add_site(&format!("https://{n}.example"), None).unwrap().id).collect();
        store.set_address(&ids[0], None).unwrap();
        assert!(!dir.join(ADDRESSES).exists(), "nothing is written before there is one");
        store.set_address(&ids[0], Some("jm-first")).unwrap();
        store.set_address(&ids[0], Some("jm-second")).unwrap();
        store.set_address(&ids[1], Some("jm-other")).unwrap();
        #[cfg(unix)]
        assert_eq!(std::os::unix::fs::PermissionsExt::mode(&std::fs::metadata(dir.join(ADDRESSES)).unwrap().permissions()) & 0o777, 0o600);
        assert!(!std::fs::read_to_string(dir.join("config.json")).unwrap().contains("jm-"));
        let again = Store::open_with(&dir, Box::new(FakeSlot::default())).unwrap();
        assert_eq!(again.address(&ids[0]).as_deref(), Some("jm-second"));
        again.remove_site(&ids[0]);
        assert_eq!((again.address(&ids[0]), again.address(&ids[1]).as_deref()), (None, Some("jm-other")));
        std::fs::remove_dir_all(&dir).unwrap();
        assert!(again.set_address(&ids[0], Some("jm-third")).is_err(), "said when it cannot be kept");
    }

    fn old_form(dir: &Path) {
        std::fs::write(dir.join("config.json"), r#"{"site":"https://old.example","name":"Old Mac"}"#).unwrap();
    }

    #[test]
    fn an_old_single_site_carries_over() {
        let dir = temp_dir("carry");
        old_form(&dir);
        let slot = FakeSlot::default();
        *slot.value.lock().unwrap() = Some("the-old-password".into());
        let store = Store::open_with(&dir, Box::new(slot.clone())).unwrap();
        let sites = store.sites();
        assert_eq!(sites.len(), 1);
        assert_eq!(sites[0].base, "https://old.example");
        assert_eq!(sites[0].name.as_deref(), Some("Old Mac"));
        // The file is in list form before the slot is touched.
        let file = std::fs::read_to_string(dir.join("config.json")).unwrap();
        assert!(file.contains("\"sites\"") && !file.contains("\"site\":"), "{file}");
        assert_eq!(slot.value.lock().unwrap().as_deref(), Some("the-old-password"));
        // The first read of the passwords finishes it.
        assert_eq!(store.password(&sites[0].id), Password::Known("the-old-password".into()));
        let now = slot.value.lock().unwrap().clone().unwrap();
        assert_eq!(now, format!("{{\"{}\":\"the-old-password\"}}", sites[0].id));
        let _ = std::fs::remove_dir_all(&dir);
    }

    #[test]
    fn a_carry_over_stopped_half_way_is_finished_by_the_next_start() {
        let dir = temp_dir("carry2");
        old_form(&dir);
        let slot = FakeSlot::default();
        *slot.value.lock().unwrap() = Some("the-old-password".into());
        // First run: the file is rewritten, then the app stops.
        let id = Store::open_with(&dir, Box::new(slot.clone())).unwrap().sites()[0].id.clone();
        // Second run: list form, and a slot that is still the bare password.
        let store = Store::open_with(&dir, Box::new(slot.clone())).unwrap();
        assert_eq!(store.sites()[0].id, id, "the site keeps its id");
        assert_eq!(store.password(&id), Password::Known("the-old-password".into()));
        assert!(slot.value.lock().unwrap().clone().unwrap().starts_with('{'));
        let _ = std::fs::remove_dir_all(&dir);
    }

    #[test]
    fn a_pairing_never_approved_carries_over_as_no_site() {
        let dir = temp_dir("carry3");
        old_form(&dir);
        let store = Store::open_with(&dir, Box::new(FakeSlot::default())).unwrap();
        assert!(store.sites().is_empty());
        let _ = std::fs::remove_dir_all(&dir);
    }

    #[test]
    fn a_slot_that_cannot_be_read_keeps_the_site_and_an_empty_one_does_not() {
        let dir = temp_dir("locked");
        old_form(&dir);
        let slot = FakeSlot::default();
        *slot.value.lock().unwrap() = Some("the-old-password".into());
        *slot.locked.lock().unwrap() = true;
        let store = Store::open_with(&dir, Box::new(slot.clone())).unwrap();
        let id = store.sites()[0].id.clone();
        assert!(matches!(store.password(&id), Password::Unreadable(_)), "locked is not missing");
        assert!(store.set_password(&id, None).is_err(), "and nothing is written through a locked slot");
        // Unlocked, the password is there after all.
        *slot.locked.lock().unwrap() = false;
        assert_eq!(store.password(&id), Password::Known("the-old-password".into()));
        // Someone deleted the item: the slot opens and has nothing.
        *slot.value.lock().unwrap() = None;
        assert_eq!(store.password(&id), Password::Missing);
        let _ = std::fs::remove_dir_all(&dir);
    }

    #[test]
    fn a_list_file_that_cannot_be_understood_stops_the_app_and_costs_no_password() {
        let dir = temp_dir("badfile");
        let slot = FakeSlot::default();
        let store = Store::open_with(&dir, Box::new(slot.clone())).unwrap();
        let a = store.add_site("https://a.example", None).unwrap();
        store.set_password(&a.id, Some("pa")).unwrap();
        let before = slot.value.lock().unwrap().clone();
        std::fs::write(dir.join("config.json"), "{ not json").unwrap();
        assert!(Store::open_with(&dir, Box::new(slot.clone())).is_err());
        assert_eq!(*slot.value.lock().unwrap(), before, "the passwords are as they were");
        let _ = std::fs::remove_dir_all(&dir);
    }

    #[test]
    fn a_rewritten_slot_with_an_old_file_keeps_the_slots_id() {
        // The slot was rewritten and the file was not (a full disk).
        let dir = temp_dir("carry4");
        old_form(&dir);
        let slot = FakeSlot::default();
        *slot.value.lock().unwrap() = Some(r#"{"abcd1234":"the-old-password"}"#.into());
        let store = Store::open_with(&dir, Box::new(slot.clone())).unwrap();
        assert_eq!(store.sites()[0].id, "abcd1234");
        assert_eq!(store.password("abcd1234"), Password::Known("the-old-password".into()));
        let _ = std::fs::remove_dir_all(&dir);
    }

    #[test]
    fn a_password_whose_site_is_gone_from_the_list_goes_at_the_next_read() {
        let dir = temp_dir("prune");
        let slot = FakeSlot::default();
        let store = Store::open_with(&dir, Box::new(slot.clone())).unwrap();
        let a = store.add_site("https://a.example", None).unwrap();
        let b = store.add_site("https://b.example", None).unwrap();
        store.set_password(&a.id, Some("pa")).unwrap();
        store.set_password(&b.id, Some("pb")).unwrap();
        // The site is removed while the slot cannot be written.
        *slot.locked.lock().unwrap() = true;
        assert!(store.set_password(&a.id, None).is_err());
        store.remove_site(&a.id);
        *slot.locked.lock().unwrap() = false;
        assert_eq!(store.password(&b.id), Password::Known("pb".into()));
        assert!(!slot.value.lock().unwrap().clone().unwrap().contains(&a.id), "the stranded entry is gone");
        let _ = std::fs::remove_dir_all(&dir);
    }

    #[test]
    fn an_empty_file_beside_a_credential_store_that_would_not_open_is_not_nothing_there() {
        let dir = temp_dir("native");
        // A store that fell back to its file, on a computer that has a credential store.
        let fell_back = SystemSlot::new(SecretStore::file_only("jla-test", &dir), true);
        assert!(fell_back.get().is_err(), "the keychain may hold the passwords");
        // Where a file is all there is, empty is empty.
        let file_only = SystemSlot::new(SecretStore::file_only("jla-test", &dir), false);
        assert_eq!(file_only.get(), Ok(None));
        file_only.set("x").unwrap();
        assert_eq!(fell_back.get(), Ok(Some("x".into())), "what the file does hold is read");
        let _ = std::fs::remove_dir_all(&dir);
    }

    #[test]
    fn the_followed_profile_is_remembered_and_goes_with_its_site() {
        let dir = temp_dir("followed");
        let store = Store::open_with(&dir, Box::new(FakeSlot::default())).unwrap();
        let a = store.add_site("https://a.example", None).unwrap();
        let f = Followed { site: a.id.clone(), profile: serde_json::json!({"model": "m"}), env: vec![("OLLAMA_KEEP_ALIVE".into(), "1h".into())] };
        store.set_followed(Some(&f));
        let again = Store::open_with(&dir, Box::new(FakeSlot::default())).unwrap();
        assert_eq!(again.followed(), Some(f));
        again.remove_site(&a.id);
        assert_eq!(again.followed(), None);
        let _ = std::fs::remove_dir_all(&dir);
    }

    #[test]
    fn a_search_key_fits_beside_the_most_sites_and_is_none_itself() {
        let dir = temp_dir("search-key");
        let slot = FakeSlot::default();
        let store = Store::open_with(&dir, Box::new(slot.clone())).unwrap();
        let ids: Vec<String> = (0..MAX_SITES).map(|n| store.add_site(&format!("https://{n}.example"), None).unwrap().id).collect();
        for (n, id) in ids.iter().enumerate() {
            store.set_password(id, Some(&password(n))).unwrap();
        }
        // As long as Brave's are.
        let key = "BSA".to_string() + &"k".repeat(28);
        store.set_search_key(Some(&key)).unwrap();
        assert!(slot.value.lock().unwrap().as_ref().unwrap().encode_utf16().count() <= SLOT_LIMIT_UTF16);
        let (passwords, kept) = store.secrets().unwrap();
        assert_eq!((passwords.len(), kept.as_deref()), (MAX_SITES, Some(key.as_str())));
        assert_eq!(store.passwords().unwrap(), passwords, "never handed out as a site's");

        for id in &ids {
            store.set_password(id, None).unwrap();
            store.remove_site(id);
        }
        assert_eq!(store.secrets().unwrap(), (BTreeMap::new(), Some(key.clone())), "it stays when the sites are left");
        assert!(!std::fs::read_to_string(dir.join("config.json")).unwrap().contains(&key));
        store.set_search_key(None).unwrap();
        assert_eq!(*slot.value.lock().unwrap(), None);
        assert!(store.set_search_key(Some(&"k".repeat(1300))).unwrap_err().contains("no room"));
    }
}
