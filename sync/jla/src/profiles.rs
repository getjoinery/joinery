//! Which model this computer runs when no site names one
//! (specs/local_ai_app_on_its_own.md D1).
//!
//! The list is the sites' own: `ai_host_profiles.json` here is a copy of
//! `public_html/plugins/joinery_ai/ai_host_profiles.json`, and a test says when
//! the two differ. The rules are those of `AiHostProfiles.php` beside it: the
//! list stands smallest model first and a computer takes the last profile it
//! meets, a Mac by its memory, a Windows PC by the profile's `windows` block.
//! Change both together.

use serde_json::{Map, Value};

const LIST: &str = include_str!("../ai_host_profiles.json");

/// What a profile is chosen by.
#[derive(Debug, Clone)]
pub struct Computer {
    /// As `host::platform` names it.
    pub platform: String,
    pub memory_gb: u64,
    /// The graphics card's own memory, and its name.
    pub gpu_memory_gb: Option<u64>,
    pub gpu: Option<String>,
}

/// The profile and Ollama settings for a computer, or what it lacks for the
/// smallest one, as a whole sentence.
pub fn pick(computer: &Computer) -> Result<(Value, Value), String> {
    pick_from(&list(), computer)
}

/// The models a computer may have beside its own.
pub fn optional(computer: &Computer) -> Vec<Value> {
    entries(&list(), "optional").into_iter().filter(|p| computer.meets(p)).collect()
}

fn list() -> Value {
    serde_json::from_str(LIST).unwrap_or_default()
}

fn entries(list: &Value, name: &str) -> Vec<Value> {
    list[name].as_array().into_iter().flatten().filter(|p| p.is_object()).cloned().collect()
}

fn pick_from(list: &Value, computer: &Computer) -> Result<(Value, Value), String> {
    let all = entries(list, "profiles");
    match all.iter().rfind(|p| computer.meets(p)) {
        Some(p) => Ok((p.clone(), computer.env(list, p))),
        None => Err(computer.shortfall(&all)),
    }
}

fn gb(entry: &Value, name: &str) -> u64 {
    entry[name].as_u64().unwrap_or(0)
}

impl Computer {
    fn windows(&self) -> bool {
        self.platform == "windows"
    }

    fn meets(&self, profile: &Value) -> bool {
        if self.windows() {
            return profile["windows"].is_object() && self.lacks(&profile["windows"]).is_empty();
        }
        profile["min_memory_gb"].as_u64().is_some_and(|min| self.memory_gb >= min)
    }

    /// The settings every computer gets, with the profile's own over them. Its
    /// own were measured on a Mac and never go to a PC.
    fn env(&self, list: &Value, profile: &Value) -> Value {
        let mut env: Map<String, Value> = list["ollama_env"].as_object().cloned().unwrap_or_default();
        if let Some(own) = profile["ollama_env"].as_object().filter(|_| !self.windows()) {
            env.extend(own.clone());
        }
        Value::Object(env)
    }

    fn shortfall(&self, all: &[Value]) -> String {
        if self.windows() {
            let smallest = all.iter().map(|p| &p["windows"]).filter(|w| w.is_object()).min_by_key(|w| gb(w, "min_total_gb"));
            return match smallest {
                Some(w) => {
                    let bare = gb(w, "no_card_min_memory_gb");
                    let or = if bare > 0 && !self.card_fits(w) { format!("{bare} GB of main memory or more (it has {}), or ", self.memory_gb) } else { String::new() };
                    format!("This PC needs {or}{}.", self.lacks(w).join(", and "))
                }
                None => "No model runs on a Windows PC yet.".into(),
            };
        }
        let Some(least) = all.iter().filter_map(|p| p["min_memory_gb"].as_u64()).min() else { return "There is no model for this computer yet.".into() };
        let this = if self.platform == "macos" { "This Mac" } else { "This computer" };
        format!("{this} needs {least} GB of memory or more (it has {}).", self.memory_gb)
    }

    /// Is the PC's graphics card of the maker one `windows` block names?
    fn card_is_of_maker(&self, w: &Value) -> bool {
        let maker = w["gpu"].as_str().unwrap_or_default().trim().to_lowercase();
        maker.is_empty() || self.gpu.as_ref().is_some_and(|name| name.to_lowercase().contains(&maker))
    }

    /// Has the PC the graphics card one `windows` block asks for?
    fn card_fits(&self, w: &Value) -> bool {
        let card = self.gpu_memory_gb.unwrap_or(0);
        card > 0 && self.card_is_of_maker(w) && card >= gb(w, "min_gpu_memory_gb")
    }

    /// What a PC lacks for one `windows` block, a phrase each. A card that is
    /// not of the maker the block names is no card. A PC with the main memory
    /// the block asks of one without a card lacks nothing.
    fn lacks(&self, w: &Value) -> Vec<String> {
        let mut out = Vec::new();
        let bare = gb(w, "no_card_min_memory_gb");
        if bare > 0 && self.memory_gb >= bare {
            return out;
        }
        let card = self.gpu_memory_gb.unwrap_or(0);
        let maker = w["gpu"].as_str().unwrap_or_default().trim().to_lowercase();
        let least_card = gb(w, "min_gpu_memory_gb");
        if !self.card_fits(w) {
            let kind = match maker.as_str() {
                "nvidia" => "an NVIDIA graphics card".to_string(),
                "" => "a graphics card".to_string(),
                other => format!("a {other} graphics card"),
            };
            let has = if card > 0 && self.card_is_of_maker(w) { format!(" (its card has {card} GB)") } else { String::new() };
            out.push(format!("{kind} with {least_card} GB or more{has}"));
        }
        let least_main = gb(w, "min_memory_gb");
        if self.memory_gb < least_main {
            out.push(format!("{least_main} GB of main memory or more (it has {})", self.memory_gb));
        }
        // Said only when having the two above would still not be enough.
        let least = gb(w, "min_total_gb");
        if self.memory_gb.max(least_main) + card.max(least_card) < least {
            out.push(format!("{least} GB of graphics and main memory together (it has {})", self.memory_gb + card));
        }
        out
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    fn mac(memory_gb: u64) -> Computer {
        Computer { platform: "macos".into(), memory_gb, gpu_memory_gb: None, gpu: None }
    }

    fn pc(memory_gb: u64, card: Option<(u64, &str)>) -> Computer {
        Computer { platform: "windows".into(), memory_gb, gpu_memory_gb: card.map(|c| c.0), gpu: card.map(|c| c.1.to_string()) }
    }

    fn model(c: &Computer) -> String {
        pick(c).unwrap().0["model"].as_str().unwrap().to_string()
    }

    /// Where only the `sync` folder is, there is nothing to compare with.
    #[test]
    fn the_list_is_the_one_the_sites_have() {
        let theirs = std::path::Path::new(env!("CARGO_MANIFEST_DIR")).join("../../public_html/plugins/joinery_ai/ai_host_profiles.json");
        if let Ok(theirs) = std::fs::read_to_string(theirs) {
            assert!(theirs == LIST, "copy public_html/plugins/joinery_ai/ai_host_profiles.json to sync/jla/ai_host_profiles.json");
        }
        assert!(!entries(&list(), "profiles").is_empty() && !entries(&list(), "optional").is_empty());
    }

    #[test]
    fn a_mac_takes_the_largest_model_its_memory_allows() {
        assert_eq!(model(&mac(8)), "gemma4:e2b-it-qat");
        assert_eq!(model(&mac(12)), "gemma4:e2b-it-qat");
        assert_eq!(model(&mac(16)), "qwen3.5:9b-nvfp4");
        assert_eq!(model(&mac(24)), "qwen3.5:9b-nvfp4");
        assert_eq!(model(&mac(32)), "qwen4-35b-a3b-ud-q3kxl");
        assert_eq!(model(&mac(512)), "qwen4-35b-a3b-ud-q3kxl");
        assert_eq!(pick(&mac(4)).unwrap_err(), "This Mac needs 8 GB of memory or more (it has 4).");
        assert_eq!(optional(&mac(16)).len(), 0);
        assert_eq!(optional(&mac(32))[0]["model"], "muse-glimmer-1.5-30b");
    }

    #[test]
    fn a_pc_takes_one_by_its_card_and_memory_or_hears_what_it_lacks() {
        let nvidia = |gb| Some((gb, "NVIDIA T1000 8GB"));
        for (memory, card) in [(48, 6), (64, 8), (32, 16), (16, 32)] {
            assert_eq!(model(&pc(memory, nvidia(card))), "qwen4-35b-a3b-ud-q3kxl", "{memory} and {card}");
        }
        for (memory, card) in [(16, 8), (32, 8), (16, 24), (32, 12)] {
            assert_eq!(model(&pc(memory, nvidia(card))), "qwen3.5:9b-q4km", "{memory} and {card}");
        }
        for (memory, card) in [(8, 4), (16, 6), (32, 6), (64, 4), (8, 32)] {
            assert_eq!(model(&pc(memory, nvidia(card))), "gemma4:e2b-it-qat", "{memory} and {card}");
        }
        for (c, said) in [
            (pc(4, nvidia(4)), "This PC needs 8 GB of main memory or more (it has 4)."),
            (pc(8, nvidia(2)), "This PC needs 16 GB of main memory or more (it has 8), or an NVIDIA graphics card with 4 GB or more (its card has 2 GB)."),
            (pc(8, None), "This PC needs 16 GB of main memory or more (it has 8), or an NVIDIA graphics card with 4 GB or more."),
            (pc(12, Some((16, "AMD Radeon RX 7800"))), "This PC needs 16 GB of main memory or more (it has 12), or an NVIDIA graphics card with 4 GB or more."),
        ] {
            assert_eq!(pick(&c).unwrap_err(), said);
        }
        for c in [pc(16, None), pc(128, None), pc(16, nvidia(2)), pc(32, Some((16, "AMD Radeon RX 7800")))] {
            assert_eq!(model(&c), "gemma4:e2b-it-qat", "main memory alone: {c:?}");
        }
        let card_only = json!({"profiles": [{"key": "k", "model": "m", "windows": {"min_total_gb": 48, "min_memory_gb": 16, "min_gpu_memory_gb": 6, "gpu": "nvidia"}}]});
        assert_eq!(pick_from(&card_only, &pc(32, None)).unwrap_err(), "This PC needs an NVIDIA graphics card with 6 GB or more, and 48 GB of graphics and main memory together (it has 32).");
        assert!(optional(&pc(64, nvidia(8))).is_empty(), "Muse was not measured on a PC");
        let macs_only = json!({"profiles": [{"key": "k", "min_memory_gb": 16, "model": "m"}]});
        assert_eq!(pick_from(&macs_only, &pc(128, nvidia(24))).unwrap_err(), "No model runs on a Windows PC yet.");
        let pcs_only = json!({"profiles": [{"key": "k", "model": "m", "windows": {"min_total_gb": 1, "min_memory_gb": 1, "min_gpu_memory_gb": 1, "gpu": "nvidia"}}]});
        assert_eq!(pick_from(&pcs_only, &mac(512)).unwrap_err(), "There is no model for this computer yet.");
    }

    #[test]
    fn only_a_mac_gets_the_settings_measured_on_one() {
        let window = |c: &Computer| pick(c).unwrap().1["OLLAMA_CONTEXT_LENGTH"].clone();
        assert_eq!(window(&mac(32)), "131072");
        assert_eq!(window(&mac(16)), "24576");
        assert_eq!(window(&mac(8)), "24576");
        assert_eq!(window(&pc(64, Some((8, "NVIDIA T1000 8GB")))), "24576");
        assert_eq!(pick(&mac(32)).unwrap().1["OLLAMA_NO_CLOUD"], "true");
    }
}
