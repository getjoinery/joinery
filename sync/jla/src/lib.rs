//! Joinery Local AI: runs a site's AI on a Mac the admin owns
//! (specs/joinery_ai_mac_host_installer.md).
//!
//! - `site`: the site's API (pairing, check-ins, the job calls)
//! - `ollama`: the app's own Ollama child and the calls made to it
//! - `model`: getting the profile's model into it (Ollama pull, or pinned
//!   Hugging Face files into its blob folder)
//! - `relay`: doing one job
//! - `agent`: the loop that ties them together
//! - `store`: what is kept between runs
//! - `host`: what this computer is, and keeping it awake on mains power

pub mod agent;
pub mod host;
pub mod model;
pub mod ollama;
pub mod relay;
pub mod site;
pub mod store;

use std::path::PathBuf;

/// The Ollama binary the app runs: the one inside the app bundle
/// (`Contents/Resources/ollama/ollama`), or `JLA_OLLAMA` when set.
pub fn bundled_ollama() -> Option<PathBuf> {
    if let Ok(p) = std::env::var("JLA_OLLAMA") {
        return Some(PathBuf::from(p));
    }
    let exe = std::env::current_exe().ok()?;
    let candidate = exe.parent()?.parent()?.join("Resources/ollama/ollama");
    candidate.exists().then_some(candidate)
}
