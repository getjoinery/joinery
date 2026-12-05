//! What the app keeps between runs: the site it is paired with and the name
//! the site gave it (a small JSON file), and the app password (the system
//! keychain, through jd-platform's secret store, under its own service name).
//!
//! Where: `~/Library/Application Support/Joinery Local AI` on a Mac,
//! `%LOCALAPPDATA%\Joinery Local AI` on Windows (Local, not Roaming: the model
//! and Ollama belong to this machine), `~/.local/share/joinery-local-ai`
//! elsewhere, or `JLA_HOME` when set (tests).

use jd_platform::secret::{Secret, SecretStore};
use serde::{Deserialize, Serialize};
use std::path::{Path, PathBuf};
use std::sync::Mutex;

pub const KEYCHAIN_SERVICE: &str = "com.joinery.localai";

#[derive(Debug, Default, Clone, Serialize, Deserialize)]
struct Saved {
    site: Option<String>,
    name: Option<String>,
}

pub struct Store {
    dir: PathBuf,
    saved: Mutex<Saved>,
    secrets: SecretStore,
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
        let saved = std::fs::read_to_string(dir.join("config.json"))
            .ok()
            .and_then(|s| serde_json::from_str(&s).ok())
            .unwrap_or_default();
        // Tests keep the credential in a file in their own folder.
        let secrets = if std::env::var("JLA_HOME").is_ok() {
            SecretStore::file_only(KEYCHAIN_SERVICE, dir)
        } else {
            SecretStore::open(KEYCHAIN_SERVICE, dir)
        };
        Ok(Store { dir: dir.to_path_buf(), saved: Mutex::new(saved), secrets })
    }

    pub fn dir(&self) -> &Path {
        &self.dir
    }

    pub fn models_dir(&self) -> PathBuf {
        self.dir.join("models")
    }

    pub fn site(&self) -> Option<String> {
        self.saved.lock().unwrap().site.clone()
    }

    pub fn name(&self) -> Option<String> {
        self.saved.lock().unwrap().name.clone()
    }

    pub fn set_site(&self, site: Option<&str>) {
        let mut s = self.saved.lock().unwrap();
        s.site = site.map(str::to_string);
        self.write(&s);
    }

    pub fn set_name(&self, name: Option<&str>) {
        let mut s = self.saved.lock().unwrap();
        if s.name.as_deref() == name {
            return;
        }
        s.name = name.map(str::to_string);
        self.write(&s);
    }

    pub fn secret(&self) -> Option<String> {
        self.secrets.get(Secret::ApiSecret).ok().filter(|s| !s.is_empty())
    }

    pub fn set_secret(&self, value: Option<&str>) -> Result<(), String> {
        match value {
            Some(v) => self.secrets.set(Secret::ApiSecret, v).map_err(|e| e.to_string()),
            None => {
                let _ = self.secrets.delete(Secret::ApiSecret);
                Ok(())
            }
        }
    }

    fn write(&self, s: &Saved) {
        let tmp = self.dir.join("config.json.tmp");
        if std::fs::write(&tmp, serde_json::to_vec_pretty(s).unwrap_or_default()).is_ok() {
            let _ = std::fs::rename(&tmp, self.dir.join("config.json"));
        }
    }
}
