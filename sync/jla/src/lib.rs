//! Joinery Local AI: runs a site's AI on a Mac or a Windows PC the admin owns
//! (specs/joinery_ai_mac_host_installer.md, specs/joinery_local_ai_windows.md),
//! for every site it is paired with (specs/local_ai_app_several_sites.md).
//!
//! - `site`: the site's API (pairing, check-ins, the job calls)
//! - `ollama`: the app's own Ollama child and the calls made to it
//! - `ollama_dist`: on Windows, downloading and unpacking that Ollama
//! - `model`: getting the profile's model into it (Ollama pull, or pinned
//!   Hugging Face files into its blob folder)
//! - `relay`: doing one job
//! - `agent`: the loop that ties them together
//! - `store`: what is kept between runs (the list of sites, their passwords)
//! - `host`: what this computer is, and keeping it awake on mains power

pub mod agent;
pub mod host;
pub mod model;
pub mod ollama;
pub mod ollama_dist;
pub mod relay;
pub mod site;
pub mod store;

use std::path::PathBuf;

/// The Ollama binary the app runs: on a Mac the one inside the app bundle
/// (`Contents/Resources/ollama/ollama`); on Windows the pinned copy the app
/// downloads into its folder (which may not be there yet); or `JLA_OLLAMA`
/// when set.
pub fn bundled_ollama() -> Option<PathBuf> {
    if let Ok(p) = std::env::var("JLA_OLLAMA") {
        return Some(PathBuf::from(p));
    }
    if let Some(d) = ollama_dist::for_this_platform() {
        return Some(ollama_dist::exe(&store::Store::default_dir(), d));
    }
    let exe = std::env::current_exe().ok()?;
    let candidate = exe.parent()?.parent()?.join("Resources/ollama/ollama");
    candidate.exists().then_some(candidate)
}
