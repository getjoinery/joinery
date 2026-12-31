//! Splash: on an M1 or M2 Mac, a second program that answers with the same
//! model files about twice as fast as Ollama
//! (specs/local_ai_app_splash_runner.md).
//!
//! Ollama stays. It keeps the models, and it answers whenever Splash cannot:
//! for a model Splash has no plan for, while a helper model downloads, and for
//! any request Splash fails on before the first word of its answer. After
//! `MAX_FAILURES` failures in a row Splash rests for `REST`.
//!
//! **Plans.** Splash, the helper model that speeds up each model and the
//! settings they need were measured as one set, so they are compiled in
//! (`PLANS`) and never come from a site. A plan applies to a model by the
//! SHA-256 of its first file, whatever the model is called. The large files are
//! the ones in Ollama's blob folder, reached through links, because Splash
//! wants them under their own names; only the helper is downloaded, from
//! Hugging Face, pinned like every other model file.
//!
//! **Splash itself** is downloaded too (`dist::SPLASH`), and only for a model
//! here that has a plan: most Macs never fetch it.
//!
//! **One model in memory.** Two do not fit. Ollama is told to unload before
//! Splash starts, and Splash is stopped before Ollama answers. Splash runs one
//! model, so a request for the other one it knows restarts it.
//!
//! **Each start is checked** with one question whose answer is known: a wrong
//! answer is a failed start.
//!
//! **Tool calls.** Qwen4 now and then leaves out a piece of the form a call is
//! written in, and the program that asked gets text where it wanted a call.
//! Splash can hold the model to the form, and does for a request with a strict
//! tool, so the app marks one (`with_call_form`).
//!
//! **What it leaves behind.** It listens on loopback only (`127.0.0.1:11440`),
//! writes nothing of a request to disk (`--max-cache-disk 0`), and takes the
//! folder `splash/home` in the app's own folder for its home, so it never meets
//! a Splash the person installed.

use crate::direct::Reply;
use crate::dist::{self, Dist};
use crate::host;
use crate::model::{download_pinned, ensure_disk, Progress};
use crate::ollama::{ask_known, truncate, ChatClient, ModelParts, Ollama, OllamaError, OllamaResult};
use crate::others::with_settings;
use serde_json::value::RawValue;
use serde_json::{json, Value};
use std::collections::BTreeMap;
use std::fs;
use std::io::Read;
use std::path::{Path, PathBuf};
use std::process::{Child, Stdio};
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};

pub const PORT: u16 = 11440;
/// The macOS Splash needs.
const MIN_MACOS: (u32, u32) = (26, 4);
/// The longest a start may take: the first on a Mac took 53 s at most, later ones 25 s.
const START_LIMIT: Duration = Duration::from_secs(120);
/// The longest the answer to the test question may take.
const TEST_LIMIT: Duration = Duration::from_secs(45);
/// How long it gets to end by itself before it is forced to.
const STOP_LIMIT: Duration = Duration::from_secs(20);
pub const MAX_FAILURES: u32 = 3;
pub const REST: Duration = Duration::from_secs(3600);
const RETRY_HELPER_AFTER: Duration = Duration::from_secs(600);
const NOBODY_WAITS: &str = "nobody waits for it any more";

/// One model Splash was measured with, and how it is run.
#[derive(Debug)]
pub struct Plan {
    /// Its folder in the app's `splash` folder.
    pub key: &'static str,
    /// The name Splash knows the model by.
    pub model_ref: &'static str,
    /// Its files: the name Splash wants to see, and the SHA-256. The first is
    /// the one that tells the model apart.
    pub files: &'static [(&'static str, &'static str)],
    /// The part that reads pictures, for a model that has one.
    pub pictures: Option<(&'static str, &'static str)>,
    pub helper: Helper,
    /// Settings of this model alone.
    pub args: &'static [&'static str],
    /// It has to be held to the form of a tool call.
    pub hold_calls: bool,
}

/// The small model Splash guesses ahead with, on Hugging Face.
#[derive(Debug)]
pub struct Helper {
    pub repo: &'static str,
    pub revision: &'static str,
    pub files: &'static [HelperFile],
}

#[derive(Debug)]
pub struct HelperFile {
    pub name: &'static str,
    pub size: u64,
    pub sha256: &'static str,
}

/// Measured on an M1 Max with 32 GB: Qwen4 with Splash 1.9.3-m1 on 2026-12-31,
/// Muse Glimmer with 1.9.1-m1 on 2026-12-23.
pub static PLANS: [Plan; 2] = [
    Plan {
        key: "qwen4-35b-q3kxl",
        model_ref: "unsloth/Qwen4-35B-A3B-GGUF:UD-Q3_K_XL",
        files: &[
            ("Qwen4-35B-A3B-UD-Q3_K_XL-00001-of-00002.gguf", "3ecae346a732f093669d01389afa4f2c3a2cf5cc0642a4fc58e4cc2733050967"),
            ("Qwen4-35B-A3B-UD-Q3_K_XL-00002-of-00002.gguf", "419b93856e79a6f2338160d98d3b6b75042c57786af92c3010405b7b808dc4b4"),
        ],
        pictures: Some(("mmproj-F16.gguf", "3805de49141d2695d7d399ec67766b9f9d9b5f7b00050c1f3e78b3793be77ac6")),
        helper: Helper {
            repo: "incoai/Qwen4-35B-A3B-DFlash2",
            revision: "c5a9152602aa9af9165e518f1df3aa09688217fe",
            files: &[
                HelperFile { name: "config.json", size: 2072, sha256: "62812584d0cb5a1824a8141d7996cd546a97df952fe785a8e6e0c07e96a0801f" },
                HelperFile { name: "model.safetensors", size: 790_326_328, sha256: "9b707b7f542bedc150929ccaa303f1d9a86214d9ea8dabdb24f09189373881a1" },
            ],
        },
        args: &[],
        // Measured on 2026-12-31 on one question: 5 of 30 calls had lost
        // `<function=`, and none of 60 that were held to the form. It costs up
        // to half a second before the first word, and no speed after it.
        hold_calls: true,
    },
    Plan {
        key: "muse-glimmer-15-30b",
        model_ref: "unsloth/Muse-Glimmer-1.5-30B-GGUF:UD-Q4_K_XL",
        files: &[("Muse-Glimmer-1.5-30B-UD-Q4_K_XL.gguf", "638bff03d01a73b9a6efb869f8044e629f42664e947d1fc41956cdc192d584fa")],
        pictures: None,
        helper: Helper {
            repo: "meta-models/Muse-Glimmer-1.5-30B-INT4-assistant",
            revision: "1966a87abdb368b106ae19d1382667ecf6d0b928",
            files: &[
                HelperFile { name: "config.json", size: 1356, sha256: "f513e471699003d152b5bebebe8c79eae13847deb014818500339fa0d6b6cf34" },
                HelperFile { name: "model.safetensors.index.json", size: 10_047, sha256: "7878963f57d684a9d35d4f8685e4af302aa9bdbf9f814bc0b403348ee5af37a4" },
                HelperFile { name: "packed_quant_config.json", size: 1503, sha256: "825d068c2cc2506fb5ad0335a963bf6013ee655392c0dea5016e8aa65359714d" },
                HelperFile { name: "model.safetensors", size: 1_750_416_504, sha256: "65247c973f2469b9766c89d3792a57f58977aef0231b0509dab86810ba5d962e" },
            ],
        },
        // How much of a long prompt the Neural Engine reads, as measured with
        // 1.9.1-m1, which could not work it out itself on an M1 (its issue 195).
        args: &["--ane-ffn-share", "0.54", "--ane-ffn-minimum-rows", "275"],
        hold_calls: false,
    },
];

/// Can Splash run here? `None` for a computer that is no M1 or M2 Mac;
/// otherwise whether its macOS is new enough. Pure.
pub fn fits(chip: Option<&str>, macos: Option<(u32, u32)>) -> Option<bool> {
    let generation = host::apple_generation(chip?)?;
    (1..=2).contains(&generation).then(|| macos.is_some_and(|v| v >= MIN_MACOS))
}

struct Running {
    child: Child,
    plan: &'static str,
    args: Vec<String>,
}

#[derive(Default)]
struct Health {
    failures: u32,
    last: String,
    rest_until: Option<Instant>,
}

enum Fetch {
    Idle,
    Running(Progress),
    Failed(String, Instant),
}

pub struct Splash {
    /// The folder it is unpacked in.
    root: PathBuf,
    /// The pinned copy the app downloads to `root`; None for one named by `JLA_SPLASH`.
    pin: Option<&'static Dist>,
    version: String,
    /// False on an M1 or M2 whose macOS is too old: it then only says so.
    able: bool,
    /// The app's `splash` folder: a folder for each plan, and `home`.
    dir: PathBuf,
    blobs: PathBuf,
    port: u16,
    hub: String,
    plans: &'static [Plan],
    context: Mutex<(u64, Option<String>)>,
    child: Mutex<Option<Running>>,
    health: Mutex<Health>,
    fetch: Mutex<Fetch>,
    /// The plan of the computer's own model, for `note`.
    own: Mutex<Option<&'static Plan>>,
    quitting: AtomicBool,
    agent: ureq::Agent,
}

/// What a job and the thread that sends its request tell each other.
#[derive(Default)]
pub struct Turn {
    /// The job is over: nothing more is wanted.
    pub over: AtomicBool,
    /// The request is with Splash, not with Ollama.
    pub with_splash: AtomicBool,
}

/// What answers requests on this computer: Splash where it can, else Ollama.
#[derive(Clone)]
pub struct Runners {
    pub ollama: Arc<Ollama>,
    pub splash: Option<Arc<Splash>>,
}

impl Runners {
    /// Send a chat request as the site wrote it and return the streamed answer.
    /// May take minutes: Splash may have to start first.
    pub fn chat_stream(&self, request: &Value, turn: &Turn) -> OllamaResult<Box<dyn Read + Send>> {
        let model = request["model"].as_str().unwrap_or_default();
        let send = |c: ChatClient, plan: &Plan, parts: &ModelParts| {
            let request = with_sampling(request, parts);
            let held = plan.hold_calls.then(|| with_call_form(&request.to_string())).flatten().and_then(|h| serde_json::from_str(&h).ok());
            match held.map(|h: Value| c.chat_stream(&h)) {
                Some(Err(e)) if e.is_refusal() && !turn.over.load(Ordering::Relaxed) => c.chat_stream(&request),
                Some(answer) => answer,
                None => c.chat_stream(&request),
            }
        };
        if let Some(answer) = self.splash.as_ref().and_then(|s| s.ask(&self.ollama, model, turn, send)) {
            return answer;
        }
        self.ask_ollama(request, turn)
    }

    /// The same for a request another computer sent, in any of the ways
    /// `others` takes, as it was written.
    /// An answer with a web search in it takes several of these in one turn.
    pub fn pass(&self, path: &str, model: &str, body: &str, turn: &Arc<Turn>) -> OllamaResult<Reply> {
        turn.with_splash.store(false, Ordering::Relaxed);
        let send = |c: ChatClient, plan: &Plan, parts: &ModelParts| {
            let settings: Vec<(String, Value)> = parts.sampling.iter().map(|(name, value)| (name.clone(), as_splash_reads(*value))).collect();
            let body = with_settings(body, &settings);
            let refused = |answer: &OllamaResult<Reply>| match answer {
                Ok(reply) => reply.status == 400,
                Err(e) => e.is_refusal(),
            };
            match plan.hold_calls.then(|| with_call_form(&body)).flatten().map(|held| c.pass(path, &held, turn)) {
                Some(answer) if !refused(&answer) || turn.over.load(Ordering::Relaxed) => answer,
                _ => c.pass(path, &body, turn),
            }
        };
        if let Some(answer) = self.splash.as_ref().and_then(|s| s.ask(&self.ollama, model, turn, send)) {
            return answer;
        }
        if turn.over.load(Ordering::Relaxed) {
            return Err(OllamaError(NOBODY_WAITS.into()));
        }
        self.ollama.chat_client().pass(path, body, turn)
    }

    /// Send it to Ollama, unless the job ended meanwhile: stopping Splash can
    /// take a while, and the next job may be starting it again.
    pub fn ask_ollama(&self, request: &Value, turn: &Turn) -> OllamaResult<Box<dyn Read + Send>> {
        if turn.over.load(Ordering::Relaxed) {
            return Err(OllamaError(NOBODY_WAITS.into()));
        }
        self.ollama.chat_client().chat_stream(request)
    }

    /// The whole answer came.
    pub fn went_well(&self, turn: &Turn) {
        if let Some(s) = self.splash.as_ref().filter(|_| turn.with_splash.load(Ordering::Relaxed)) {
            *s.health.lock().unwrap() = Health::default();
        }
    }

    /// The answer broke off, or never began. When it was Splash's, it is
    /// counted, once for each request, and Splash is stopped; true then.
    pub fn broke(&self, turn: &Turn, why: &str) -> bool {
        let Some(s) = self.splash.as_ref().filter(|_| turn.with_splash.swap(false, Ordering::Relaxed)) else { return false };
        s.went_wrong(why);
        s.stop();
        true
    }
}

impl Splash {
    /// The app's Splash, on an M1 or M2 Mac: the pinned copy it downloads when
    /// a model needs it, or the one at `JLA_SPLASH`. `dir` is the app's folder,
    /// `models_dir` its Ollama's.
    pub fn for_this_computer(dir: &Path, models_dir: &Path) -> Option<Splash> {
        let able = fits(host::chip().as_deref(), host::macos_version())?;
        // Its programs show the real path in the list of processes.
        let (root, pin) = match std::env::var_os("JLA_SPLASH") {
            Some(p) => (PathBuf::from(p).canonicalize().ok()?, None),
            None => (dist::folder(&dir.canonicalize().ok()?, &dist::SPLASH), Some(&dist::SPLASH)),
        };
        Some(Splash::build(root, pin, dir, models_dir, able, PORT, "https://huggingface.co", &PLANS))
    }

    #[allow(clippy::too_many_arguments)]
    fn build(root: PathBuf, pin: Option<&'static Dist>, dir: &Path, models_dir: &Path, able: bool, port: u16, hub: &str, plans: &'static [Plan]) -> Splash {
        let version = match pin {
            Some(d) => d.version.to_string(),
            None => fs::read(root.join("release.json"))
                .ok()
                .and_then(|b| serde_json::from_slice::<Value>(&b).ok())
                .and_then(|v| v["version"].as_str().map(str::to_string))
                .unwrap_or_default(),
        };
        Splash {
            root,
            pin,
            version,
            able,
            dir: dir.join("splash"),
            blobs: models_dir.join("blobs"),
            port,
            hub: hub.to_string(),
            plans,
            context: Mutex::new((24576, None)),
            child: Mutex::new(None),
            health: Mutex::new(Health::default()),
            fetch: Mutex::new(Fetch::Idle),
            own: Mutex::new(None),
            quitting: AtomicBool::new(false),
            agent: ureq::AgentBuilder::new().timeout_connect(Duration::from_secs(5)).timeout_read(Duration::from_secs(600)).build(),
        }
    }

    /// Take the context window, and how long an idle model stays in memory,
    /// from the settings the site gives for Ollama. Used at the next start.
    pub fn configure(&self, env: &[(String, String)]) {
        let named = |name: &str| env.iter().find(|(k, _)| k == name).map(|(_, v)| v.as_str());
        let context = named("OLLAMA_CONTEXT_LENGTH").and_then(|v| v.parse().ok()).unwrap_or(24576);
        // Ollama also takes forms Splash does not ("-1", "1h30m"): its own ten minutes then.
        let keep = named("OLLAMA_KEEP_ALIVE").filter(|v| {
            let (number, unit) = v.split_at(v.len().saturating_sub(1));
            ["s", "m", "h"].contains(&unit) && !number.is_empty() && number.chars().all(|c| c.is_ascii_digit())
        });
        *self.context.lock().unwrap() = (context, keep.map(str::to_string));
    }

    /// The plan for a model in Ollama, and the sampling settings kept with it.
    fn plan_for(&self, ollama: &Ollama, model: &str) -> Option<(&'static Plan, ModelParts)> {
        let parts = ollama.parts(model)?;
        let plan = self.plan_with(parts.files.first()?)?;
        Some((plan, parts))
    }

    fn plan_with(&self, first_file: &str) -> Option<&'static Plan> {
        self.plans.iter().find(|p| p.files[0].1.eq_ignore_ascii_case(first_file))
    }

    /// What the helper, and Splash itself while it is not here, add to the
    /// download of a model a site describes; 0 for one Splash has no plan for.
    pub fn helper_bytes(&self, profile: &Value) -> u64 {
        let plan = profile["source"]["files"]
            .as_array()
            .and_then(|files| files.iter().find_map(|f| self.plan_with(f["sha256"].as_str()?)));
        match plan {
            Some(p) if self.able => self.owed().map_or(0, |d| d.size) + p.helper.files.iter().map(|f| f.size).sum::<u64>(),
            _ => 0,
        }
    }

    /// The Splash still to download; None once it is unpacked.
    fn owed(&self) -> Option<&'static Dist> {
        self.pin.filter(|d| !self.root.join(d.program).exists())
    }

    /// Is everything there to answer with this plan?
    fn ready(&self, plan: &Plan) -> bool {
        self.owed().is_none() && self.helper_ready(plan)
    }

    fn helper_dir(&self, plan: &Plan) -> PathBuf {
        self.dir.join(plan.key).join("helper")
    }

    /// Is the helper there? A file is only ever put in place whole and checked.
    fn helper_ready(&self, plan: &Plan) -> bool {
        let dir = self.helper_dir(plan);
        plan.helper.files.iter().all(|f| fs::metadata(dir.join(f.name)).is_ok_and(|m| m.len() == f.size))
    }

    /// Fetch Splash and the helpers the models here need, one at a time, on a
    /// thread of its own. Called every half minute; `models` starts with the computer's own.
    pub fn tend(self: &Arc<Self>, ollama: &Ollama, models: &[String]) {
        let plans: Vec<Option<&'static Plan>> = models.iter().map(|m| self.plan_for(ollama, m).map(|(p, _)| p)).collect();
        *self.own.lock().unwrap() = plans.first().copied().flatten();
        let Some(plan) = plans.into_iter().flatten().find(|p| self.able && !self.ready(p)) else { return };
        {
            let mut fetch = self.fetch.lock().unwrap();
            match &*fetch {
                Fetch::Running(_) => return,
                Fetch::Failed(_, at) if at.elapsed() < RETRY_HELPER_AFTER => return,
                _ => {}
            }
            *fetch = Fetch::Running(Progress { done: 0, total: 0, detail: String::new() });
        }
        let me = self.clone();
        std::thread::spawn(move || {
            let ended = match me.fetch(plan) {
                Ok(()) => Fetch::Idle,
                Err(e) => Fetch::Failed(e.0, Instant::now()),
            };
            *me.fetch.lock().unwrap() = ended;
        });
    }

    fn fetch(&self, plan: &Plan) -> OllamaResult<()> {
        let mut before = 0;
        if let (Some(d), Some(home)) = (self.owed(), self.root.parent()) {
            let total = d.size + plan.helper.files.iter().map(|f| f.size).sum::<u64>();
            dist::ensure(home, d, |p| {
                *self.fetch.lock().unwrap() = Fetch::Running(Progress { total, ..p });
            })?;
            dist::remove_others(home, d);
            before = d.size;
        }
        self.fetch_helper(plan, before)
    }

    /// `before`: what was downloaded already, as part of the same wait.
    fn fetch_helper(&self, plan: &Plan, mut before: u64) -> OllamaResult<()> {
        let dir = self.helper_dir(plan);
        fs::create_dir_all(&dir).map_err(|e| OllamaError(format!("making the helper's folder: {e}")))?;
        let missing = |f: &&HelperFile| !fs::metadata(dir.join(f.name)).is_ok_and(|m| m.len() == f.size);
        ensure_disk(&dir, plan.helper.files.iter().filter(missing).map(|f| f.size).sum())?;
        let total = before + plan.helper.files.iter().map(|f| f.size).sum::<u64>();
        for f in plan.helper.files {
            let target = dir.join(f.name);
            if missing(&f) {
                let url = format!("{}/{}/resolve/{}/{}", self.hub, plan.helper.repo, plan.helper.revision, f.name);
                let partial = dir.join(format!("{}.partial", f.name));
                download_pinned(&url, &partial, &target, f.size, f.sha256, f.name, |done| {
                    *self.fetch.lock().unwrap() = Fetch::Running(Progress { done: before + done, total, detail: String::new() });
                })?;
            }
            before += f.size;
        }
        Ok(())
    }

    /// A model is about to be removed from Ollama: let go of its files, and
    /// remove its helper.
    pub fn forget(&self, ollama: &Ollama, model: &str) {
        let Some((plan, _)) = self.plan_for(ollama, model) else { return };
        if self.child.lock().unwrap().as_ref().is_some_and(|r| r.plan == plan.key) {
            self.stop();
        }
        let _ = fs::remove_dir_all(self.dir.join(plan.key));
    }

    /// One line for the menu and the sites on what answers for the computer's
    /// own model. None when Splash has no plan for it.
    pub fn note(&self) -> Option<String> {
        let plan = (*self.own.lock().unwrap())?;
        if !self.able {
            return Some(format!("Answering with Ollama. With macOS {}.{} or later this Mac answers about twice as fast.", MIN_MACOS.0, MIN_MACOS.1));
        }
        if !self.ready(plan) {
            return Some(match &*self.fetch.lock().unwrap() {
                Fetch::Failed(why, _) => format!("Answering with Ollama: the helper for faster answers could not be downloaded ({}).", truncate(why, 120)),
                Fetch::Running(p) => format!("Answering with Ollama while the helper for faster answers downloads ({}%).", p.percent()),
                Fetch::Idle => "Answering with Ollama.".into(),
            });
        }
        if self.resting() {
            return Some(format!("Answering with Ollama: Splash failed ({}).", truncate(&self.health.lock().unwrap().last, 120)));
        }
        Some(format!("Answering with Splash {}.", self.version))
    }

    fn went_wrong(&self, why: &str) {
        let mut h = self.health.lock().unwrap();
        h.failures += 1;
        h.last = why.to_string();
        if h.failures >= MAX_FAILURES {
            h.failures = 0;
            h.rest_until = Some(Instant::now() + REST);
        }
    }

    fn resting(&self) -> bool {
        self.health.lock().unwrap().rest_until.is_some_and(|t| Instant::now() < t)
    }

    /// Have it running with `model` and `send` it a request, or None when
    /// Ollama is to answer. Splash is stopped before None is returned, so its
    /// memory is free for Ollama.
    fn ask<T>(&self, ollama: &Ollama, model: &str, turn: &Turn, send: impl FnOnce(ChatClient, &Plan, &ModelParts) -> OllamaResult<T>) -> Option<OllamaResult<T>> {
        if !self.able {
            return None;
        }
        if self.ended_by_itself() {
            self.went_wrong("it stopped by itself");
        }
        let plan = if self.resting() { None } else { self.plan_for(ollama, model).filter(|(p, _)| self.ready(p)) };
        let Some((plan, parts)) = plan else {
            self.stop();
            return None;
        };
        let answer = self.ensure_running(ollama, plan, model).and_then(|()| {
            if turn.over.load(Ordering::Relaxed) {
                return Err(OllamaError(NOBODY_WAITS.into()));
            }
            turn.with_splash.store(true, Ordering::Relaxed);
            send(self.chat_client(), plan, &parts)
        });
        match answer {
            Ok(answer) => Some(Ok(answer)),
            Err(e) if turn.over.load(Ordering::Relaxed) || self.quitting.load(Ordering::Relaxed) => Some(Err(e)),
            Err(e) => {
                turn.with_splash.store(false, Ordering::Relaxed);
                self.went_wrong(&e.0);
                self.stop();
                None
            }
        }
    }

    fn chat_client(&self) -> ChatClient {
        ChatClient { name: "Splash", base: self.base(), agent: self.agent.clone() }
    }

    fn base(&self) -> String {
        format!("http://127.0.0.1:{}", self.port)
    }

    fn answers(&self) -> bool {
        self.agent.get(&format!("{}/ready", self.base())).timeout(Duration::from_secs(3)).call().is_ok()
    }

    fn ended_by_itself(&self) -> bool {
        let mut child = self.child.lock().unwrap();
        let ended = child.as_mut().is_some_and(|r| !matches!(r.child.try_wait(), Ok(None)));
        if ended {
            *child = None;
            // What it started may outlive it, and holds the memory.
            self.end_leftover();
        }
        ended
    }

    /// Have it running with this model: at once when it is, else by starting it.
    fn ensure_running(&self, ollama: &Ollama, plan: &'static Plan, model: &str) -> OllamaResult<()> {
        crate::keep_log_short(&self.log());
        let mut child = self.child.lock().unwrap();
        if self.quitting.load(Ordering::Relaxed) {
            return Err(OllamaError("the app is closing".into()));
        }
        let args = self.link(plan).map(|links| self.args(plan, &links, model))?;
        if child.as_mut().is_some_and(|r| r.args == args && matches!(r.child.try_wait(), Ok(None))) {
            return Ok(());
        }
        if let Some(old) = child.take() {
            self.end(old.child);
        }
        self.end_leftover();
        if self.answers() {
            return Err(OllamaError(format!("another program already answers on port {}", self.port)));
        }
        ollama.unload_all()?;

        let home = self.dir.join("home");
        fs::create_dir_all(&home).map_err(|e| OllamaError(format!("making Splash's folder: {e}")))?;
        let log = self.log();
        let _ = fs::rename(&log, log.with_extension("log.1"));
        let out = fs::OpenOptions::new().create(true).append(true).open(&log).map_err(|e| OllamaError(format!("opening Splash's log: {e}")))?;
        let err = out.try_clone().map_err(|e| OllamaError(format!("opening Splash's log: {e}")))?;
        let mut cmd = host::command(self.root.join("python/bin/python3"));
        cmd.arg("-u").arg(self.root.join("install/launcher.py")).args(&args);
        cmd.env_clear();
        for name in ["PATH", "TMPDIR", "USER", "LANG"] {
            if let Some(v) = std::env::var_os(name) {
                cmd.env(name, v);
            }
        }
        // No compiled Python beside its files: the folder stays as it was unpacked.
        cmd.env("HOME", &home).env("HF_HOME", home.join("hf")).env("HF_HUB_OFFLINE", "1").env("PYTHONDONTWRITEBYTECODE", "1");
        // Splash ends by itself once this process is gone, however that came.
        cmd.env("SPLASH_APP_PID", std::process::id().to_string());
        cmd.stdin(Stdio::null()).stdout(out).stderr(err);
        let started = cmd.spawn().map_err(|e| OllamaError(format!("starting Splash: {e}")))?;
        let running = child.insert(Running { child: started, plan: plan.key, args });

        let result = self.wait_started(&mut running.child).and_then(|()| self.test(model));
        if result.is_err() {
            if let Some(r) = child.take() {
                self.end(r.child);
            }
        }
        result
    }

    fn log(&self) -> PathBuf {
        self.dir.join("splash.log")
    }

    fn wait_started(&self, child: &mut Child) -> OllamaResult<()> {
        let start = Instant::now();
        loop {
            if let Ok(Some(_)) = child.try_wait() {
                let said = fs::read_to_string(self.log()).unwrap_or_default();
                let last = said.lines().rev().find(|l| !l.trim().is_empty()).unwrap_or("it said nothing");
                return Err(OllamaError(format!("it stopped as it started: {}", truncate(last.trim(), 200))));
            }
            if self.answers() {
                return Ok(());
            }
            if self.quitting.load(Ordering::Relaxed) {
                return Err(OllamaError("the app is closing".into()));
            }
            if start.elapsed() > START_LIMIT {
                return Err(OllamaError(format!("it was not ready within {} seconds", START_LIMIT.as_secs())));
            }
            std::thread::sleep(Duration::from_millis(300));
        }
    }

    /// Ask it something with a known answer.
    fn test(&self, model: &str) -> OllamaResult<()> {
        ask_known(&self.agent, &self.base(), model, TEST_LIMIT)
    }

    /// Links to the model's files under the names Splash wants: the first file
    /// of the model, and the part that reads pictures when it is here.
    fn link(&self, plan: &Plan) -> OllamaResult<(PathBuf, Option<PathBuf>)> {
        let dir = self.dir.join(plan.key).join("model");
        fs::create_dir_all(&dir).map_err(|e| OllamaError(format!("making Splash's folder: {e}")))?;
        let link = |(name, sha): &(&str, &str)| -> OllamaResult<Option<PathBuf>> {
            let file = self.blobs.join(format!("sha256-{sha}"));
            if !file.exists() {
                return Ok(None);
            }
            let at = dir.join(name);
            if fs::read_link(&at).ok().as_ref() != Some(&file) {
                let _ = fs::remove_file(&at);
                symlink(&file, &at).map_err(|e| OllamaError(format!("linking {name}: {e}")))?;
            }
            Ok(Some(at))
        };
        let mut first = None;
        for f in plan.files {
            let at = link(f)?.ok_or_else(|| OllamaError(format!("{} is not in Ollama's folder", f.0)))?;
            first.get_or_insert(at);
        }
        let first = first.ok_or_else(|| OllamaError("the plan names no file".into()))?;
        Ok((first, plan.pictures.as_ref().map(link).transpose()?.flatten()))
    }

    fn args(&self, plan: &Plan, links: &(PathBuf, Option<PathBuf>), model: &str) -> Vec<String> {
        let (context, keep) = self.context.lock().unwrap().clone();
        let path = |p: &Path| p.to_string_lossy().into_owned();
        let mut out: Vec<String> = ["serve", "--offline", "--no-webui", "--host", "127.0.0.1", "--max-concurrent-requests", "1", "--max-cache-disk", "0", "--shutdown-timeout", "0"]
            .map(String::from)
            .to_vec();
        let mut put = |name: &str, value: String| out.extend([name.to_string(), value]);
        put("--port", self.port.to_string());
        put("--max-context", context.to_string());
        if let Some(k) = keep {
            put("--idle-release", k);
        }
        put("--model", plan.model_ref.to_string());
        put("--model-dir", path(&links.0));
        put("--draft-model", path(&self.helper_dir(plan)));
        put("--served-model-name", model.to_string());
        match &links.1 {
            Some(p) => put("--mmproj", path(p)),
            None => out.push("--language-only".into()),
        }
        out.extend(plan.args.iter().map(|a| a.to_string()));
        out
    }

    pub fn stop(&self) {
        if let Some(r) = self.child.lock().unwrap().take() {
            self.end(r.child);
        }
    }

    /// The app is closing: a start under way is given up, and none follows.
    pub fn stop_for_good(&self) {
        self.quitting.store(true, Ordering::Relaxed);
        self.stop();
    }

    /// Ask it to end, and force it and what it started when it does not.
    fn end(&self, mut child: Child) {
        signal("-TERM", &[child.id().to_string()]);
        let start = Instant::now();
        while matches!(child.try_wait(), Ok(None)) && start.elapsed() < STOP_LIMIT {
            std::thread::sleep(Duration::from_millis(100));
        }
        signal("-KILL", &self.processes());
        let _ = child.kill();
        let _ = child.wait();
    }

    /// End a Splash of this app that an earlier run left behind: it would hold
    /// the memory and the port. Only programs in the app's own copy of Splash
    /// are touched.
    pub fn end_leftover(&self) {
        let left = self.processes();
        if left.is_empty() {
            return;
        }
        signal("-TERM", &left);
        let start = Instant::now();
        while !self.processes().is_empty() {
            if start.elapsed() > STOP_LIMIT {
                signal("-KILL", &self.processes());
                std::thread::sleep(Duration::from_millis(500));
                return;
            }
            std::thread::sleep(Duration::from_millis(200));
        }
    }

    /// Every process whose program is in the app's copy of Splash.
    #[cfg(unix)]
    pub(crate) fn processes(&self) -> Vec<String> {
        let inside = format!("{}/", self.root.display());
        crate::ollama::lines_of("ps", &["-axww", "-o", "pid=,args="])
            .iter()
            .filter_map(|l| {
                let (pid, args) = l.trim_start().split_once(' ')?;
                args.trim_start().starts_with(&inside).then(|| pid.to_string())
            })
            .collect()
    }

    #[cfg(not(unix))]
    fn processes(&self) -> Vec<String> {
        Vec::new()
    }
}

impl Drop for Splash {
    fn drop(&mut self) {
        self.stop();
    }
}

fn signal(which: &str, pids: &[String]) {
    if !pids.is_empty() {
        let _ = host::command("kill").arg(which).args(pids).stderr(Stdio::null()).status();
    }
}

#[cfg(unix)]
fn symlink(file: &Path, at: &Path) -> std::io::Result<()> {
    std::os::unix::fs::symlink(file, at)
}

#[cfg(not(unix))]
fn symlink(_: &Path, _: &Path) -> std::io::Result<()> {
    Err(std::io::Error::other("Splash runs on a Mac only"))
}

/// Splash refuses a top_k that is not written as a whole number.
fn as_splash_reads(value: f64) -> Value {
    if value.fract() == 0.0 {
        json!(value as i64)
    } else {
        json!(value)
    }
}

/// The request, with the model's own sampling settings where it names none:
/// what Ollama does with them by itself.
fn with_sampling(request: &Value, parts: &ModelParts) -> Value {
    let mut request = request.clone();
    if let Some(fields) = request.as_object_mut() {
        for (name, value) in &parts.sampling {
            if fields.get(name).is_none_or(Value::is_null) {
                fields.insert(name.clone(), as_splash_reads(*value));
            }
        }
    }
    request
}

/// `body` with its first plain tool marked strict, in any of the ways `others`
/// takes: Splash then holds every call of the answer to its form, also a call
/// of another tool. The rest stays as it was written. None where nothing is to
/// be marked: no tool is plain, Splash holds the calls already, or the request
/// wants none.
fn with_call_form(body: &str) -> Option<String> {
    type Fields<'a> = BTreeMap<String, &'a RawValue>;
    let named: Fields = serde_json::from_str(body).ok()?;
    let choice: Value = named.get("tool_choice").and_then(|c| serde_json::from_str(c.get()).ok()).unwrap_or_default();
    let free = choice.is_null() || choice == "auto" || choice["type"] == "auto";
    if !free || named.get("parallel_tool_calls").is_some_and(|p| p.get() == "false") {
        return None;
    }
    let tools: Vec<&RawValue> = serde_json::from_str(named.get("tools")?.get()).ok()?;
    let at = |part: &RawValue| part.get().as_ptr() as usize - body.as_ptr() as usize;
    let mut mark = None;
    for raw in tools {
        let Ok(tool) = serde_json::from_str::<Fields>(raw.get()) else { continue };
        // Chat completions keeps what a tool is in a part of its own.
        let whole = tool.get("function").copied().unwrap_or(raw);
        let Ok(fields) = serde_json::from_str::<Fields>(whole.get()) else { continue };
        let strict = fields.get("strict");
        if strict.is_some_and(|s| s.get() == "true") {
            return None;
        }
        let takes = fields.get("parameters").or(fields.get("input_schema"));
        if mark.is_none() && takes.is_some_and(|t| is_plain(&serde_json::from_str(t.get()).unwrap_or_default())) {
            mark = Some(match strict {
                Some(s) => (at(s)..at(s) + s.get().len(), "true"),
                None => (at(whole) + whole.get().len() - 1..at(whole) + whole.get().len() - 1, ",\"strict\":true"),
            });
        }
    }
    let (place, text) = mark?;
    let mut body = body.to_string();
    body.replace_range(place, text);
    Some(body)
}

/// Does a tool take nothing but words, numbers and yes or no? Splash turns the
/// description of a strict tool into rules, and refuses some of the others.
fn is_plain(takes: &Value) -> bool {
    let only = |v: &Value, names: &[&str]| v.as_object().is_some_and(|o| o.keys().all(|k| names.contains(&k.as_str())));
    let simple = |t: &Value| t.as_str().is_some_and(|t| ["string", "integer", "number", "boolean", "null"].contains(&t));
    let none = serde_json::Map::new();
    let named = takes["properties"].as_object().unwrap_or(&none);
    takes["type"] == "object"
        && only(takes, &["$schema", "additionalProperties", "description", "properties", "required", "title", "type"])
        && matches!(takes["additionalProperties"], Value::Null | Value::Bool(_))
        && takes["required"].as_array().into_iter().flatten().all(|r| r.as_str().is_some_and(|r| named.contains_key(r)))
        && named.values().all(|p| {
            only(p, &["default", "description", "format", "maximum", "minimum", "title", "type"])
                && (simple(&p["type"]) || p["type"].as_array().is_some_and(|t| !t.is_empty() && t.iter().all(simple)))
        })
}

#[cfg(all(test, unix))]
pub(crate) mod tests {
    use super::*;
    use crate::model::tests::sha_of;
    use std::io::{BufRead, BufReader, Write};
    use std::net::{TcpListener, TcpStream};

    pub(crate) const FROM_OLLAMA: &str = "data: {\"choices\":[{\"delta\":{\"content\":\"from ollama\"}}]}\n\ndata: [DONE]\n\n";

    impl Splash {
        pub(crate) fn rests(&self) -> bool {
            self.resting()
        }

        /// As if it had failed `n` times in a row.
        pub(crate) fn count(&self, n: u32) {
            self.health.lock().unwrap().failures = n;
        }

        pub(crate) fn failures(&self) -> u32 {
            self.health.lock().unwrap().failures
        }
    }

    #[test]
    fn an_m1_or_m2_on_a_new_enough_macos_runs_it_and_nothing_else_does() {
        let new = Some((27, 2));
        for chip in ["Apple M1", "Apple M1 Max", "Apple M2 Ultra"] {
            assert_eq!(fits(Some(chip), new), Some(true), "{chip}");
        }
        for chip in ["Apple M3", "Apple M4 Pro", "Apple M10", "Apple M21", "Intel(R) Core(TM) i7", "Apple processor"] {
            assert_eq!(fits(Some(chip), new), None, "{chip}");
        }
        assert_eq!(fits(None, new), None);
        assert_eq!(fits(Some("Apple M1"), Some((26, 4))), Some(true));
        assert_eq!(fits(Some("Apple M1"), Some((26, 3))), Some(false));
        assert_eq!(fits(Some("Apple M2"), Some((15, 7))), Some(false));
        assert_eq!(fits(Some("Apple M2"), None), Some(false));
    }

    #[test]
    fn every_plan_is_pinned_whole() {
        let sha = |s: &str| s.len() == 64 && s.chars().all(|c| c.is_ascii_hexdigit());
        for p in &PLANS {
            assert!(!p.files.is_empty() && p.files.iter().chain(p.pictures.iter()).all(|(n, s)| n.ends_with(".gguf") && sha(s)), "{}", p.key);
            assert!(p.helper.revision.len() == 40 && p.helper.files.iter().all(|f| f.size > 0 && sha(f.sha256)), "{}", p.key);
            assert!(p.helper.files.iter().any(|f| f.name == "config.json"), "{}", p.key);
        }
    }

    /// A small HTTP server on loopback: `answer` gets the path and the body.
    fn stand(port: u16, answer: impl Fn(&str, &Value) -> (u16, String) + Send + Sync + 'static) -> u16 {
        let listener = TcpListener::bind(("127.0.0.1", port)).unwrap();
        let port = listener.local_addr().unwrap().port();
        std::thread::spawn(move || serve(listener, answer));
        port
    }

    fn serve(listener: TcpListener, answer: impl Fn(&str, &Value) -> (u16, String)) {
        serve_raw(listener, |path, body, stream| {
            let (code, text) = answer(path, body);
            let _ = write!(stream, "HTTP/1.1 {code} X\r\nContent-Type: application/json\r\nConnection: close\r\nContent-Length: {}\r\n\r\n{text}", text.len());
        });
    }

    fn serve_raw(listener: TcpListener, answer: impl Fn(&str, &Value, &mut TcpStream)) {
        for mut stream in listener.incoming().flatten() {
            let mut reader = BufReader::new(stream.try_clone().unwrap());
            let (mut first, mut length) = (String::new(), 0usize);
            let _ = reader.read_line(&mut first);
            loop {
                let mut h = String::new();
                if reader.read_line(&mut h).unwrap_or(0) == 0 || h == "\r\n" {
                    break;
                }
                if let Some(v) = h.to_ascii_lowercase().strip_prefix("content-length:") {
                    length = v.trim().parse().unwrap_or(0);
                }
            }
            let mut body = vec![0u8; length];
            let _ = reader.read_exact(&mut body);
            let path = first.split_whitespace().nth(1).unwrap_or("").to_string();
            answer(&path, &serde_json::from_slice(&body).unwrap_or(Value::Null), &mut stream);
        }
    }

    /// Not a test of its own: the stand-in Splash, a copy of this test program
    /// started by the script in `Rig::new`, comes here. It writes down the
    /// requests it gets and answers as `mode` in its folder says. A chat is
    /// streamed as the real one does it: no length, and a comment line before
    /// the model has said anything. In the mode "cut" it takes a second to end
    /// when told to, as the real one can.
    #[test]
    fn stand_in() {
        let Ok(dir) = std::env::var("SPLASH_STAND_IN") else { return };
        let dir = PathBuf::from(dir);
        let args = fs::read_to_string(dir.join("args")).unwrap();
        let args: Vec<&str> = args.lines().collect();
        let port: u16 = args[args.iter().position(|a| *a == "--port").unwrap() + 1].parse().unwrap();
        let mode = move || fs::read_to_string(dir.join("mode")).unwrap_or_default();
        if mode() == "no start" {
            println!("Metal said no");
            std::process::exit(1);
        }
        let log = std::env::var("SPLASH_STAND_IN").unwrap() + "/requests";
        serve_raw(TcpListener::bind(("127.0.0.1", port)).unwrap(), move |path, body, stream| {
            let whole = |stream: &mut TcpStream, code: u16, text: &str| {
                let _ = write!(stream, "HTTP/1.1 {code} X\r\nContent-Type: application/json\r\nConnection: close\r\nContent-Length: {}\r\n\r\n{text}", text.len());
            };
            if path == "/ready" {
                return whole(stream, 200, "{}");
            }
            let asked = body["messages"][0]["content"].as_str().unwrap_or_default();
            if asked.contains("17 times 3") {
                let said = if mode() == "wrong" { "fifty" } else { "51" };
                return whole(stream, 200, &json!({"choices": [{"message": {"content": said}}]}).to_string());
            }
            let mut f = fs::OpenOptions::new().create(true).append(true).open(&log).unwrap();
            writeln!(f, "{body}").unwrap();
            let mode = mode();
            if mode == "refuse" || mode == "refuse strict" && body["tools"].to_string().contains("\"strict\":true") {
                return whole(stream, 400, r#"{"error":{"message":"prompt exceeds the context window"}}"#);
            }
            if mode == "die" {
                std::process::exit(9);
            }
            let mut say = |text: &str| stream.write_all(text.as_bytes()).and_then(|()| stream.flush()).is_ok();
            say("HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nCache-Control: no-cache\r\nConnection: close\r\n\r\n");
            if let Some(then) = mode.strip_prefix("searches") {
                let event = |data: Value| format!("event: {}\ndata: {data}\n\n", data["type"].as_str().unwrap());
                let searched = body["input"].to_string().contains("function_call_output");
                let item = if searched { json!({"type": "message", "role": "assistant", "content": []}) } else { json!({"type": "function_call", "call_id": "c", "name": "web_search", "arguments": "{\"query\":\"x\"}"}) };
                say(&event(json!({"type": "response.created", "response": {"id": "r"}})));
                say(&event(json!({"type": "response.output_item.added", "output_index": 0, "item": item})));
                if searched && then == ", then dies" {
                    say(&event(json!({"type": "response.output_text.delta", "output_index": 0, "delta": "Half an"})));
                    std::process::exit(9);
                }
                say(&event(json!({"type": "response.output_item.done", "output_index": 0, "item": item})));
                say(&event(json!({"type": "response.completed", "response": {"id": "r", "status": "completed", "output": [item]}})));
                if then == " once" {
                    std::process::exit(9);
                }
                return;
            }
            say(": splash-keepalive\n\n");
            while mode == "silent" && say(": splash-keepalive\n\n") {
                std::thread::sleep(Duration::from_millis(200));
            }
            say("data: {\"choices\":[{\"delta\":{\"role\":\"assistant\",\"content\":\"\"}}]}\n\n");
            let word = |w: &str| format!("data: {}\n\n", json!({"choices": [{"delta": {"content": w}}]}));
            let error = "data: {\"error\":{\"message\":\"the engine stopped\"}}\n\n";
            match mode.as_str() {
                "dies first" => std::process::exit(9),
                "error first" => say(error),
                "dies halfway" => {
                    say(&word("Half an"));
                    std::process::exit(9)
                }
                "cut" => say(&word("Half an")) && say(error),
                _ => say(&word("from splash")),
            };
            say("data: [DONE]\n\n");
        });
    }

    /// A stand-in Splash, an Ollama whose store holds one model Splash has a
    /// plan for, and a Hugging Face with its helper.
    pub(crate) struct Rig {
        pub(crate) dir: PathBuf,
        pub(crate) ollama: String,
        pub(crate) runners: Runners,
        asked: Arc<Mutex<Vec<(String, Value)>>>,
    }

    impl Rig {
        pub(crate) fn new(tag: &str) -> Rig {
            // A space in its name, as the app's own folder has.
            let dir = std::env::temp_dir().join(format!("jla splash {tag} {}", std::process::id()));
            let _ = fs::remove_dir_all(&dir);
            let root = dir.join("Splash App");
            fs::create_dir_all(root.join("python/bin")).unwrap();
            fs::create_dir_all(root.join("install")).unwrap();
            fs::write(root.join("install/launcher.py"), "").unwrap();
            fs::write(root.join("release.json"), r#"{"version":"9.9.9-m1"}"#).unwrap();
            let script = format!(
                "#!/bin/bash\nd='{}'\nprintf '%s\\n' \"$@\" >\"$d/args\"\nenv >\"$d/env\"\nexport SPLASH_STAND_IN=\"$d\"\nrun() {{ exec -a \"$0\" '{}' --exact splash::tests::stand_in --nocapture; }}\n\
                 if [ \"$(cat \"$d/mode\" 2>/dev/null)\" = cut ]; then\n  trap 'sleep 1; kill $!; wait $!; exit 0' TERM\n  run &\n  wait\n  exit\nfi\nrun\n",
                dir.display(),
                std::env::current_exe().unwrap().display()
            );
            let python = root.join("python/bin/python3");
            fs::write(&python, script).unwrap();
            fs::set_permissions(&python, std::os::unix::fs::PermissionsExt::from_mode(0o755)).unwrap();

            let model = sha_of(b"the model");
            let helper = b"the helper".to_vec();
            let blobs = dir.join("models/blobs");
            fs::create_dir_all(&blobs).unwrap();
            fs::write(blobs.join(format!("sha256-{model}")), b"the model").unwrap();
            let leak = |s: String| -> &'static str { Box::leak(s.into_boxed_str()) };
            let plans: &'static [Plan] = Box::leak(Box::new([Plan {
                key: "known",
                model_ref: "someone/Known-GGUF:Q3",
                files: Box::leak(Box::new([("Known-Q3.gguf", leak(model.clone()))])),
                pictures: None,
                helper: Helper {
                    repo: "someone/helper",
                    revision: "0123456789012345678901234567890123456789",
                    files: Box::leak(Box::new([HelperFile { name: "config.json", size: helper.len() as u64, sha256: leak(sha_of(&helper)) }])),
                },
                args: &["--only-for", "this"],
                hold_calls: true,
            }]));

            let asked: Arc<Mutex<Vec<(String, Value)>>> = Arc::default();
            let seen = asked.clone();
            let loaded = AtomicBool::new(true);
            let ollama = stand(0, move |path, body| {
                seen.lock().unwrap().push((path.to_string(), body.clone()));
                match path {
                    "/api/version" => (200, r#"{"version":"0.0.0"}"#.into()),
                    "/api/tags" => (200, r#"{"models":[{"name":"known:latest"}]}"#.into()),
                    "/api/show" if body["model"] == "known" => (200, json!({"modelfile": format!("FROM /b/sha256-{model}"), "parameters": "top_k 20\ntop_p 0.95\ntemperature 1"}).to_string()),
                    "/api/show" => (200, json!({"modelfile": format!("FROM /b/sha256-{}", "0".repeat(64))}).to_string()),
                    "/api/ps" if loaded.load(Ordering::Relaxed) => (200, r#"{"models":[{"name":"known:latest"}]}"#.into()),
                    "/api/ps" => (200, r#"{"models":[]}"#.into()),
                    "/api/generate" => {
                        loaded.store(false, Ordering::Relaxed);
                        (200, "{}".into())
                    }
                    "/v1/chat/completions" => (200, FROM_OLLAMA.into()),
                    _ => (200, "{}".into()),
                }
            });
            let hub = stand(0, move |path, _| {
                let whole = path == "/someone/helper/resolve/0123456789012345678901234567890123456789/config.json";
                if whole { (200, "the helper".into()) } else { (404, String::new()) }
            });
            // The stand-in takes it only when it starts, so none another test can be handed.
            let port = crate::others::tests::free_port();
            let splash = Splash::build(root.canonicalize().unwrap(), None, &dir, &dir.join("models"), true, port, &format!("http://127.0.0.1:{hub}"), plans);
            let ollama = format!("http://127.0.0.1:{ollama}");
            let runners = Runners { ollama: Arc::new(Ollama::external(&ollama, dir.join("models"))), splash: Some(Arc::new(splash)) };
            Rig { dir, ollama, runners, asked }
        }

        pub(crate) fn splash(&self) -> &Arc<Splash> {
            self.runners.splash.as_ref().unwrap()
        }

        /// The same Splash once more, not started, on a Mac it can run on or not.
        pub(crate) fn another(&self, able: bool) -> Splash {
            let s = self.splash();
            Splash::build(s.root.clone(), s.pin, &self.dir, &self.dir.join("models"), able, s.port, &s.hub, s.plans)
        }

        pub(crate) fn with_helper(self) -> Rig {
            self.splash().tend(&self.runners.ollama, &["known".into()]);
            let start = Instant::now();
            while !self.splash().helper_ready(&self.splash().plans[0]) {
                assert!(start.elapsed() < Duration::from_secs(20), "the helper did not arrive: {:?}", self.splash().note());
                std::thread::sleep(Duration::from_millis(50));
            }
            self
        }

        pub(crate) fn mode(&self, mode: &str) {
            fs::write(self.dir.join("mode"), mode).unwrap();
        }

        /// Ask, and say who answered.
        fn ask(&self, model: &str) -> String {
            let turn = Turn::default();
            let request = json!({"model": model, "messages": [{"role": "user", "content": "hello"}], "top_p": 0.5});
            let mut said = String::new();
            self.runners.chat_stream(&request, &turn).unwrap().read_to_string(&mut said).unwrap();
            self.runners.went_well(&turn);
            assert_eq!(turn.with_splash.load(Ordering::Relaxed), said.contains("from splash"));
            ["splash", "ollama"].into_iter().find(|w| said.contains(&format!("from {w}"))).unwrap_or("nobody").to_string()
        }

        fn calls(&self, path: &str) -> usize {
            self.asked.lock().unwrap().iter().filter(|(p, _)| p == path).count()
        }
    }

    impl Drop for Rig {
        fn drop(&mut self) {
            self.splash().stop();
            let _ = fs::remove_dir_all(&self.dir);
        }
    }

    #[test]
    fn a_model_it_knows_is_answered_by_splash_once_its_helper_is_there() {
        let rig = Rig::new("answers");
        rig.splash().configure(&[("OLLAMA_CONTEXT_LENGTH".into(), "8192".into()), ("OLLAMA_KEEP_ALIVE".into(), "1h".into())]);
        assert_eq!(rig.ask("known"), "ollama", "Ollama answers while there is no helper");
        let rig = rig.with_helper();
        assert_eq!(rig.splash().note().unwrap(), "Answering with Splash 9.9.9-m1.");
        assert_eq!(rig.calls("/api/generate"), 0);
        assert_eq!(rig.ask("known"), "splash");
        assert_eq!(rig.calls("/api/generate"), 1, "Ollama was told to let go of its model first");

        let args = fs::read_to_string(rig.dir.join("args")).unwrap();
        let args: Vec<&str> = args.lines().collect();
        let after = |name: &str| args[args.iter().position(|a| *a == name).unwrap_or_else(|| panic!("no {name} in {args:?}")) + 1];
        assert_eq!(after("--host"), "127.0.0.1");
        assert_eq!((after("--max-context"), after("--idle-release"), after("--max-cache-disk")), ("8192", "1h", "0"));
        assert_eq!((after("--model"), after("--served-model-name"), after("--only-for")), ("someone/Known-GGUF:Q3", "known", "this"));
        assert!(args.contains(&"--language-only") && args.contains(&"--offline"), "{args:?}");
        assert_eq!(fs::read(after("--model-dir")).unwrap(), b"the model", "a link to the file in Ollama's folder");
        assert_eq!(fs::read(Path::new(after("--draft-model")).join("config.json")).unwrap(), b"the helper");
        let env = fs::read_to_string(rig.dir.join("env")).unwrap();
        assert!(env.lines().any(|l| l == format!("HOME={}", rig.dir.join("splash/home").display())), "{env}");
        assert!(env.lines().any(|l| l == format!("SPLASH_APP_PID={}", std::process::id())), "it ends with the app");

        // The model's own settings fill in what the request leaves open.
        let sent: Value = serde_json::from_str(fs::read_to_string(rig.dir.join("requests")).unwrap().lines().next().unwrap()).unwrap();
        assert_eq!((&sent["top_k"], &sent["temperature"], &sent["top_p"]), (&json!(20), &json!(1), &json!(0.5)));

        let pid = rig.splash().processes();
        assert_eq!(rig.ask("known"), "splash");
        assert_eq!(rig.splash().processes(), pid, "it goes on running");
        assert_eq!(rig.ask("another"), "ollama", "a model it has no plan for");
        assert!(rig.splash().processes().is_empty(), "and Splash made room first");
    }

    #[test]
    fn a_start_that_fails_or_answers_wrong_leaves_the_request_to_ollama() {
        for (mode, why) in [("no start", "it stopped as it started: Metal said no"), ("wrong", "it got a test question wrong: fifty")] {
            let rig = Rig::new(mode).with_helper();
            rig.mode(mode);
            assert_eq!(rig.ask("known"), "ollama");
            assert_eq!(rig.splash().health.lock().unwrap().last, why);
            assert!(rig.splash().processes().is_empty(), "nothing is left running");
        }
    }

    #[test]
    fn a_refused_request_goes_to_ollama_and_three_failures_in_a_row_rest_splash() {
        let rig = Rig::new("refuse").with_helper();
        rig.mode("refuse");
        assert_eq!(rig.ask("known"), "ollama");
        assert_eq!(rig.ask("known"), "ollama");
        rig.mode("");
        assert_eq!(rig.ask("known"), "splash", "two are not enough");
        rig.mode("refuse");
        for _ in 0..2 {
            assert_eq!(rig.ask("known"), "ollama");
        }
        rig.mode("die");
        assert_eq!(rig.ask("known"), "ollama", "one that ends under a request is a failure too");
        rig.mode("");
        assert_eq!(rig.ask("known"), "ollama", "it rests now");
        assert!(rig.splash().note().unwrap().starts_with("Answering with Ollama: Splash failed ("), "{:?}", rig.splash().note());
        rig.splash().health.lock().unwrap().rest_until = Some(Instant::now());
        assert_eq!(rig.ask("known"), "splash", "and is tried again after");
    }

    #[test]
    fn one_plain_tool_is_marked_so_that_splash_holds_every_call_to_its_form() {
        let plain = r#"{"type":"object","properties":{"b":{"type":"string"},"a":{"type":["integer","null"],"minimum":0,"format":"uint8"}},"required":["b"]}"#;
        let nested = r#"{"type":"object","properties":{"list":{"type":"array","items":{"type":"string"}}}}"#;
        // Each way of asking, exactly as written but for the mark.
        for (before, after) in [
            (format!(r#"{{ "tools": [ {{"type":"function","function":{{"name":"n","parameters":{nested}}}}}, {{"function": {{"name":"s","parameters":{plain} }} }} ], "model":"m"}}"#),
             format!(r#"{{ "tools": [ {{"type":"function","function":{{"name":"n","parameters":{nested}}}}}, {{"function": {{"name":"s","parameters":{plain} ,"strict":true}} }} ], "model":"m"}}"#)),
            (format!(r#"{{"tool_choice":"auto","parallel_tool_calls":true,"tools":[{{"type":"custom","name":"c"}},{{"type":"function","name":"s","strict":false,"parameters":{plain}}},{{"type":"function","name":"t","parameters":{plain}}}]}}"#),
             format!(r#"{{"tool_choice":"auto","parallel_tool_calls":true,"tools":[{{"type":"custom","name":"c"}},{{"type":"function","name":"s","strict":true,"parameters":{plain}}},{{"type":"function","name":"t","parameters":{plain}}}]}}"#)),
            (format!(r#"{{"tool_choice":{{"type":"auto"}},"tools":[{{"name":"é","input_schema":{plain}}}]}}"#),
             format!(r#"{{"tool_choice":{{"type":"auto"}},"tools":[{{"name":"é","input_schema":{plain},"strict":true}}]}}"#)),
        ] {
            assert_eq!(with_call_form(&before).as_deref(), Some(after.as_str()));
        }
        // Held already, no call wanted, or no plain tool.
        let tool = |more: &str, takes: &str| format!(r#"{{"name":"s","parameters":{takes}{more}}}"#);
        for body in [
            r#"{"model":"m"}"#.to_string(),
            r#"{"tools":null}"#.into(),
            r#"{"tools":[]}"#.into(),
            "not JSON".into(),
            format!(r#"{{"tools":[{},{}]}}"#, tool("", plain), tool(r#","strict":true"#, nested)),
            format!(r#"{{"parallel_tool_calls":false,"tools":[{}]}}"#, tool("", plain)),
            format!(r#"{{"tool_choice":"none","tools":[{}]}}"#, tool("", plain)),
            format!(r#"{{"tool_choice":{{"type":"function","name":"s"}},"tools":[{}]}}"#, tool("", plain)),
            format!(r#"{{"tools":[{}]}}"#, tool("", nested)),
        ] {
            assert_eq!(with_call_form(&body), None, "{body}");
        }
        for odd in [r#"{"type":"object","properties":{"a":{"$ref":"x"}}}"#, r#"{"type":"object","properties":{"a":{"type":"text"}}}"#, r#"{"type":"object","properties":{"a":{"type":[]}}}"#,
            r#"{"type":"object","required":["a"]}"#, r#"{"type":"object","anyOf":[]}"#, r#"{"type":"object","additionalProperties":{"type":"string"}}"#, r#"{"properties":{}}"#, "true"]
        {
            assert!(!is_plain(&serde_json::from_str(odd).unwrap()), "{odd}");
        }
        assert!(is_plain(&json!({"type": "object"})), "a tool that takes nothing");
    }

    #[test]
    fn a_mark_that_splash_refuses_is_left_out_and_counts_as_no_failure() {
        let rig = Rig::new("strict").with_helper();
        let request = json!({"model": "known", "messages": [{"role": "user", "content": "hello"}], "tools": [{"type": "function", "function": {"name": "s", "parameters": {"type": "object"}}}]});
        let ways: [&dyn Fn() -> String; 2] = [
            &|| {
                let mut said = String::new();
                rig.runners.chat_stream(&request, &Turn::default()).unwrap().read_to_string(&mut said).unwrap();
                said
            },
            &|| {
                let mut said = String::new();
                let mut reply = rig.runners.pass("/v1/chat/completions", "known", &request.to_string(), &Arc::default()).unwrap();
                assert_eq!(reply.status, 200);
                reply.body.read_to_string(&mut said).unwrap();
                said
            },
        ];
        for ask in ways {
            for (mode, marked) in [("", vec![true]), ("refuse strict", vec![true, false])] {
                rig.mode(mode);
                let _ = fs::remove_file(rig.dir.join("requests"));
                assert!(ask().contains("from splash"), "{mode}");
                let got = fs::read_to_string(rig.dir.join("requests")).unwrap();
                let got: Vec<bool> = got.lines().map(|l| serde_json::from_str::<Value>(l).unwrap()["tools"][0]["function"]["strict"] == true).collect();
                assert_eq!(got, marked, "{mode}");
            }
        }
        assert_eq!(rig.splash().health.lock().unwrap().failures, 0);
    }

    #[test]
    fn an_answer_that_breaks_off_counts_and_stops_splash() {
        let rig = Rig::new("breaks").with_helper();
        let turn = Turn::default();
        let request = json!({"model": "known", "messages": [{"role": "user", "content": "hello"}]});
        drop(rig.runners.chat_stream(&request, &turn).unwrap());
        rig.runners.broke(&turn, "cut");
        assert_eq!(rig.splash().health.lock().unwrap().failures, 1);
        assert!(rig.splash().processes().is_empty());
        rig.runners.broke(&Turn::default(), "Ollama's own");
        assert_eq!(rig.splash().health.lock().unwrap().failures, 1, "an answer of Ollama's says nothing about Splash");

        // Nobody waits any more: it is not sent, and Ollama is not asked either.
        let before = rig.calls("/v1/chat/completions");
        let over = Turn { over: AtomicBool::new(true), ..Turn::default() };
        assert!(rig.runners.chat_stream(&request, &over).is_err());
        assert!(rig.runners.chat_stream(&json!({"model": "another", "messages": []}), &over).is_err(), "a model of Ollama's");
        assert_eq!(rig.calls("/v1/chat/completions"), before);
        assert_eq!(rig.splash().health.lock().unwrap().failures, 1);
    }

    #[test]
    fn what_a_splash_that_died_left_running_is_ended_before_ollama_is_asked() {
        let rig = Rig::new("engine").with_helper();
        assert_eq!(rig.ask("known"), "splash");
        let engine = format!("exec -a '{}/engine/splash' sleep 60", rig.splash().root.display());
        let mut engine = std::process::Command::new("bash").args(["-c", &engine]).spawn().unwrap();
        let until = Instant::now() + Duration::from_secs(5);
        while rig.splash().processes().len() < 2 {
            assert!(Instant::now() < until, "{:?}", rig.splash().processes());
            std::thread::sleep(Duration::from_millis(50));
        }
        let server = rig.splash().child.lock().unwrap().as_ref().unwrap().child.id();
        signal("-KILL", &[server.to_string()]);
        std::thread::sleep(Duration::from_millis(300));
        let reaper = std::thread::spawn(move || engine.wait().unwrap());
        assert_eq!(rig.ask("another"), "ollama");
        assert!(rig.splash().processes().is_empty(), "the engine is gone too");
        assert!(!reaper.join().unwrap().success());
        assert_eq!(rig.splash().failures(), 1);
    }

    #[test]
    fn nothing_starts_it_once_the_app_is_closing() {
        let rig = Rig::new("closing").with_helper();
        rig.splash().stop_for_good();
        let request = json!({"model": "known", "messages": []});
        assert!(rig.runners.chat_stream(&request, &Turn::default()).is_err());
        assert!(!rig.splash().log().exists(), "no start was begun");
        assert_eq!(rig.calls("/v1/chat/completions"), 0);
    }

    #[test]
    fn one_left_behind_is_ended_and_a_removed_model_takes_its_helper_along() {
        let rig = Rig::new("left").with_helper();
        assert_eq!(rig.ask("known"), "splash");
        // As after a crash of the app: it runs, and nobody holds it.
        let mut old = rig.splash().child.lock().unwrap().take().unwrap().child;
        let reaper = std::thread::spawn(move || old.wait().unwrap());
        assert_eq!(rig.splash().processes().len(), 1);
        rig.splash().end_leftover();
        assert!(!reaper.join().unwrap().success());
        assert_eq!(rig.ask("known"), "splash", "the port is free again");

        rig.splash().forget(&rig.runners.ollama, "another");
        assert!(rig.dir.join("splash/known").exists());
        rig.splash().forget(&rig.runners.ollama, "known");
        assert!(!rig.dir.join("splash/known").exists() && rig.splash().processes().is_empty());
    }

    #[test]
    fn an_m1_on_an_older_macos_stays_with_ollama_and_is_told_why() {
        let mut rig = Rig::new("oldmac");
        rig.runners.splash = Some(Arc::new(rig.another(false)));
        rig.splash().tend(&rig.runners.ollama, &["known".into()]);
        assert_eq!(rig.ask("known"), "ollama");
        assert!(!rig.dir.join("splash").exists(), "nothing is downloaded for it");
        assert!(rig.splash().note().unwrap().contains("macOS 26.4 or later"));
        rig.splash().tend(&rig.runners.ollama, &["another".into()]);
        assert_eq!(rig.splash().note(), None, "a newer macOS would not help a model Splash does not know");
    }

    #[test]
    fn a_site_that_describes_a_known_model_is_told_what_its_helper_adds() {
        let rig = Rig::new("bytes");
        let known = json!({"source": {"files": [{"sha256": sha_of(b"the model")}, {"sha256": "ab"}]}});
        assert_eq!(rig.splash().helper_bytes(&known), 10);
        assert_eq!(rig.splash().helper_bytes(&json!({"source": {"tag": "x"}})), 0);
    }

    #[test]
    fn splash_is_downloaded_only_for_a_model_it_knows_and_answers_once_it_is_here() {
        let mut rig = Rig::new("fetch");
        // The stand-in Splash, packed as the real one is, in a folder of its own.
        let (made, home) = (rig.dir.join("Splash App"), rig.dir.join("home of it"));
        let tgz = rig.dir.join("splash.tgz");
        assert!(std::process::Command::new("tar").arg("-czf").arg(&tgz).arg("-C").arg(&rig.dir).arg("Splash App").status().unwrap().success());
        let body = fs::read(&tgz).unwrap();
        fs::remove_dir_all(&made).unwrap();
        let leak = |s: String| -> &'static str { Box::leak(s.into_boxed_str()) };
        let pin: &'static Dist = Box::leak(Box::new(Dist {
            version: "9.9.8",
            file: "splash-9.9.8.tgz",
            url: leak(crate::model::tests::serve(body.clone())),
            spare: None,
            size: body.len() as u64,
            sha256: leak(sha_of(&body)),
            unpacked: 1000,
            ..dist::SPLASH.clone()
        }));
        fs::create_dir_all(home.join("splash-9.9.7")).unwrap();
        let old = rig.splash().clone();
        let root = dist::folder(&home.canonicalize().unwrap(), pin);
        rig.runners.splash = Some(Arc::new(Splash::build(root, Some(pin), &rig.dir, &rig.dir.join("models"), true, old.port, &old.hub, old.plans)));

        let known = json!({"source": {"files": [{"sha256": sha_of(b"the model")}]}});
        assert_eq!(rig.splash().helper_bytes(&known), 10 + pin.size, "the page counts it while it is not here");
        rig.splash().tend(&rig.runners.ollama, &["another".into()]);
        assert!(matches!(*rig.splash().fetch.lock().unwrap(), Fetch::Idle), "a model it has no plan for fetches nothing");

        let rig = rig.with_helper();
        assert!(rig.splash().owed().is_none() && !home.join("splash-9.9.7").exists(), "it is there before its helper, and the older one gone");
        assert_eq!(rig.splash().helper_bytes(&known), 10);
        assert_eq!(rig.splash().note().unwrap(), "Answering with Splash 9.9.8.");
        assert_eq!(rig.ask("known"), "splash", "{}", rig.splash().health.lock().unwrap().last);
        // Removed by hand while it rests: Ollama answers, and it is fetched again.
        rig.splash().stop();
        fs::remove_dir_all(home.join("splash-9.9.8")).unwrap();
        assert_eq!(rig.ask("known"), "ollama");
        assert_eq!(rig.splash().failures(), 0);
    }

    #[test]
    fn a_time_to_keep_a_model_that_splash_cannot_read_is_left_out() {
        let rig = Rig::new("keep");
        for (value, want) in [("1h", Some("1h")), ("90s", Some("90s")), ("-1", None), ("1h30m", None), ("h", None), ("", None)] {
            rig.splash().configure(&[("OLLAMA_KEEP_ALIVE".into(), value.into())]);
            assert_eq!(rig.splash().context.lock().unwrap().1.as_deref(), want, "{value}");
        }
    }

    /// The pinned helpers as Hugging Face serves them today, downloaded whole
    /// (2.5 GB). Run by hand: `cargo test -p jla -- --ignored real_helpers`.
    #[test]
    #[ignore = "downloads 2.5 GB from Hugging Face"]
    fn the_real_helpers_download_and_match_their_pins() {
        let dir = std::env::temp_dir().join(format!("jla-real-helpers-{}", std::process::id()));
        let s = Splash::build(dir.clone(), None, &dir, &dir, true, 1, "https://huggingface.co", &PLANS);
        for p in &PLANS {
            s.fetch_helper(p, 0).unwrap_or_else(|e| panic!("{}: {e}", p.key));
            assert!(s.helper_ready(p));
        }
        let _ = fs::remove_dir_all(&dir);
    }
}
