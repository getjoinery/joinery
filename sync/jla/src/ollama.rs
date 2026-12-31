//! The app's own Ollama: a child process it starts, watches and stops, and the
//! few calls it makes to it.
//!
//! It listens on loopback only (`127.0.0.1:11439`, not Ollama's usual 11434,
//! so it never meets an Ollama the person installed themselves) and keeps its
//! models in the app's own folder. Its settings come from the site's profile
//! file (`ollama_env`); the address and the folder are the app's and are never
//! taken from there.
//!
//! On a Mac it gets a cleared environment with five names passed through. On
//! Windows it keeps the PC's environment (the NVIDIA libraries are found
//! through it) less any `OLLAMA_` setting the person made for their own
//! Ollama; it opens no console window, and it runs inside a job object that
//! ends it and everything it started (`llama-server.exe`, which holds the
//! graphics card's memory) when the app stops it or the app itself ends, even
//! by a crash.

use crate::direct::{self, Reply};
use crate::splash::Turn;
use serde_json::{json, Value};
use std::collections::HashMap;
use std::ffi::OsString;
use std::io::Read;
#[cfg(unix)]
use std::path::Path;
use std::path::PathBuf;
use std::process::{Child, Stdio};
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};

pub const PORT: u16 = 11439;
/// How long Ollama gets to start. The first start of a new copy is slow on
/// Windows, which looks through its large files as they are first used: over a
/// minute on a 2015 PC.
const START_LIMIT: Duration = Duration::from_secs(180);
/// How long an Ollama just updated gets for its first answer: it reads the
/// whole model from the disk first.
const TRY_LIMIT: Duration = Duration::from_secs(300);
/// How long Ollama gets to let go of its models before Splash starts.
const UNLOAD_LIMIT: Duration = Duration::from_secs(30);

const REFUSED: &str = "the model refused the request (";

#[derive(Debug)]
pub struct OllamaError(pub String);

impl OllamaError {
    /// The program was reached and would not answer this request.
    pub fn is_refusal(&self) -> bool {
        self.0.starts_with(REFUSED)
    }
}

impl std::fmt::Display for OllamaError {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.write_str(&self.0)
    }
}

pub type OllamaResult<T> = Result<T, OllamaError>;

fn err<E: std::fmt::Display>(what: &str) -> impl FnOnce(E) -> OllamaError + '_ {
    move |e| OllamaError(format!("{what}: {e}"))
}

/// Ask the program at `base` something with a known answer: a wrong one means
/// it does not work with this model on this computer.
pub(crate) fn ask_known(agent: &ureq::Agent, base: &str, model: &str, limit: Duration) -> OllamaResult<()> {
    let question = json!({
        "model": model,
        "messages": [{"role": "user", "content": "What is 17 times 3? Answer with the number alone."}],
        "temperature": 0,
        "max_tokens": 600,
        "reasoning_effort": "none",
    });
    let silent = |e: &dyn std::fmt::Display| OllamaError(format!("it did not answer a test question: {e}"));
    let answer = agent.post(&format!("{base}/v1/chat/completions")).timeout(limit).send_json(question).map_err(|e| silent(&e))?;
    let answer: Value = answer.into_json().map_err(|e| silent(&e))?;
    let said = answer["choices"][0]["message"]["content"].as_str().unwrap_or_default();
    if said.contains("51") {
        return Ok(());
    }
    Err(OllamaError(format!("it got a test question wrong: {}", truncate(said.trim(), 60))))
}

/// Facts about one model, as the site's catalog wants them.
#[derive(Debug, Clone, PartialEq)]
pub struct ModelFacts {
    pub tools: bool,
    pub thinking: bool,
    pub vision: bool,
    pub context: Option<u64>,
}

/// What one model is made of, as Ollama tells it.
#[derive(Debug, Clone, PartialEq)]
pub struct ModelParts {
    /// The SHA-256 of each file it is built from, the model itself first.
    pub files: Vec<String>,
    /// The sampling settings kept with it, by the name a chat request gives them.
    pub sampling: Vec<(String, f64)>,
}

/// The settings kept with a model that a chat request can carry, too.
const SAMPLING: [&str; 4] = ["temperature", "top_p", "top_k", "min_p"];

/// Read a model's parts from the answer to `/api/show`: the files from the
/// `FROM` lines of its modelfile, the settings from `parameters`.
fn parts_of(shown: &Value) -> ModelParts {
    let files = shown["modelfile"]
        .as_str()
        .unwrap_or_default()
        .lines()
        .filter_map(|l| l.strip_prefix("FROM ")?.rsplit_once("sha256-").map(|(_, sha)| sha.trim().to_string()))
        .filter(|sha| sha.len() == 64 && sha.chars().all(|c| c.is_ascii_hexdigit()))
        .collect();
    let sampling = shown["parameters"]
        .as_str()
        .unwrap_or_default()
        .lines()
        .filter_map(|l| {
            let (name, value) = l.trim().split_once(char::is_whitespace)?;
            Some((name.to_string(), value.trim().parse::<f64>().ok()?))
        })
        .filter(|(name, _)| SAMPLING.contains(&name.as_str()))
        .collect();
    ModelParts { files, sampling }
}

pub struct Ollama {
    base: String,
    /// Changed only by an update, between two requests.
    exe: Mutex<Option<PathBuf>>,
    models_dir: PathBuf,
    log: Option<PathBuf>,
    child: Mutex<Option<Running>>,
    agent: ureq::Agent,
}

struct Running {
    child: Child,
    env: Vec<(String, String)>,
    /// Ends the child and what it started when dropped (Windows).
    _tree: Tree,
}

impl Running {
    fn end(self) {
        let Running { mut child, _tree: tree, .. } = self;
        let _ = child.kill();
        // Ending the job ends what Ollama started, too (Windows).
        #[allow(clippy::drop_non_drop, dropping_copy_types)]
        drop(tree);
        let _ = child.wait();
    }
}

#[cfg(windows)]
type Tree = Option<job::Job>;
#[cfg(not(windows))]
type Tree = ();

/// The names on a Mac that pass through to Ollama from the app's environment.
const MAC_PASS: [&str; 5] = ["HOME", "PATH", "TMPDIR", "USER", "LANG"];

/// Ollama's environment, less the address and models folder (always the
/// app's, set after). `keep_all` (Windows) keeps every inherited name except
/// `OLLAMA_` ones; otherwise only `MAC_PASS`. Then the profile's `OLLAMA_`
/// settings, never its address, folder or allowed origins, and last the switch
/// that keeps it from Ollama's own cloud: it would send a request for a cloud
/// model, or a search, to ollama.com.
pub fn child_env(inherited: Vec<(OsString, OsString)>, profile: &[(String, String)], keep_all: bool) -> Vec<(OsString, OsString)> {
    let mut out: Vec<(OsString, OsString)> = inherited
        .into_iter()
        .filter(|(k, _)| {
            let name = k.to_string_lossy().to_ascii_uppercase();
            if keep_all {
                !name.starts_with("OLLAMA_")
            } else {
                MAC_PASS.contains(&k.to_string_lossy().as_ref())
            }
        })
        .collect();
    for (k, v) in profile {
        if k.starts_with("OLLAMA_") && !["OLLAMA_HOST", "OLLAMA_MODELS", "OLLAMA_ORIGINS", "OLLAMA_NO_CLOUD"].contains(&k.as_str()) {
            out.push((k.into(), v.into()));
        }
    }
    out.push(("OLLAMA_NO_CLOUD".into(), "1".into()));
    out
}

/// Is the program running from `running` the app's Ollama at `exe`, or another
/// version of it beside that (`ollama-<version>/ollama` in the same folder)?
#[cfg(unix)]
fn same_program(running: &Path, exe: &Path) -> bool {
    let place = |p: &Path| {
        let copy = p.parent()?;
        copy.file_name()?.to_string_lossy().starts_with("ollama-").then_some(())?;
        Some((copy.parent()?.to_path_buf(), p.file_name()?.to_owned()))
    };
    running == exe || (place(running).is_some() && place(running) == place(exe))
}

impl Ollama {
    /// An Ollama this app runs from `exe`, keeping models under `models_dir`.
    pub fn managed(exe: PathBuf, models_dir: PathBuf, log: Option<PathBuf>) -> Ollama {
        Ollama::build(format!("http://127.0.0.1:{PORT}"), Some(exe), models_dir, log)
    }

    /// An Ollama something else runs, at `base` (tests).
    pub fn external(base: &str, models_dir: PathBuf) -> Ollama {
        Ollama::build(base.trim_end_matches('/').to_string(), None, models_dir, None)
    }

    pub(crate) fn build(base: String, exe: Option<PathBuf>, models_dir: PathBuf, log: Option<PathBuf>) -> Ollama {
        Ollama {
            base,
            exe: Mutex::new(exe),
            models_dir,
            log,
            child: Mutex::new(None),
            agent: ureq::AgentBuilder::new()
                .timeout_connect(Duration::from_secs(5))
                .timeout_read(Duration::from_secs(600))
                .build(),
        }
    }

    pub fn models_dir(&self) -> &PathBuf {
        &self.models_dir
    }

    /// Start it, or restart it when it stopped or its settings changed, and
    /// wait until it answers.
    pub fn ensure_running(&self, env: &[(String, String)]) -> OllamaResult<()> {
        if let Some(log) = &self.log {
            crate::keep_log_short(log);
        }
        let Some(exe) = self.exe() else {
            return self.wait_up(Duration::from_secs(5));
        };
        let mut guard = self.child.lock().unwrap();
        let alive_same = match guard.as_mut() {
            Some(r) => r.child.try_wait().ok().flatten().is_none() && r.env.as_slice() == env,
            None => false,
        };
        if alive_same {
            drop(guard);
            return self.wait_up(Duration::from_secs(5));
        }
        if let Some(old) = guard.take() {
            old.end();
        }
        if !exe.exists() {
            return Err(OllamaError(format!("Ollama is missing ({})", exe.display())));
        }
        std::fs::create_dir_all(&self.models_dir).map_err(err("making the models folder"))?;
        let mut cmd = crate::host::command(&exe);
        cmd.arg("serve");
        cmd.env_clear();
        cmd.envs(child_env(std::env::vars_os().collect(), env, cfg!(windows)));
        cmd.env("OLLAMA_HOST", self.base.trim_start_matches("http://"));
        cmd.env("OLLAMA_MODELS", &self.models_dir);
        cmd.stdin(Stdio::null());
        match &self.log {
            Some(path) => {
                let f = std::fs::OpenOptions::new().create(true).append(true).open(path).map_err(err("opening Ollama's log"))?;
                let f2 = f.try_clone().map_err(err("opening Ollama's log"))?;
                cmd.stdout(f).stderr(f2);
            }
            None => {
                cmd.stdout(Stdio::null()).stderr(Stdio::null());
            }
        }
        self.end_leftover();
        // Another program answering here would be taken for this one. Looked
        // for before the start, because it would answer sooner than the new
        // one finds the port taken. One just told to stop gets a moment.
        let start = Instant::now();
        while self.version().is_some() {
            if start.elapsed() > Duration::from_secs(3) {
                return Err(OllamaError(format!("another program already answers at {}", self.base)));
            }
            std::thread::sleep(Duration::from_millis(300));
        }
        let child = cmd.spawn().map_err(err("starting Ollama"))?;
        #[cfg(windows)]
        let tree: Tree = job::Job::holding(&child);
        #[cfg(not(windows))]
        let tree: Tree = ();
        *guard = Some(Running { child, env: env.to_vec(), _tree: tree });
        drop(guard);
        self.wait_started(START_LIMIT)
    }

    /// End this app's own Ollama when an earlier run of the app left it
    /// behind. On a Mac nothing ends it with an app that crashed or was
    /// killed (on Windows the job object does), and it would hold the port
    /// from the new one. Only the program holding the port is touched, and
    /// only when it is this app's own Ollama file.
    pub fn end_leftover(&self) {
        #[cfg(unix)]
        if let Some(pid) = self.leftover() {
            let kill = |signal: &str, pids: &[String]| {
                let _ = crate::host::command("kill").arg(signal).args(pids).stderr(Stdio::null()).status();
            };
            // What it started (the program holding the model) goes with it
            // when it is asked to end, and not when it is forced to.
            let started = lines_of("pgrep", &["-P", &pid]);
            kill("-TERM", std::slice::from_ref(&pid));
            let start = Instant::now();
            while self.leftover().as_ref() == Some(&pid) {
                if start.elapsed() > Duration::from_secs(5) {
                    kill("-KILL", std::slice::from_ref(&pid));
                    if !started.is_empty() {
                        kill("-KILL", &started);
                    }
                    break;
                }
                std::thread::sleep(Duration::from_millis(200));
            }
        }
    }

    /// The process listening on this app's port, when it is this app's own
    /// Ollama file and not the child this run started.
    #[cfg(unix)]
    fn leftover(&self) -> Option<String> {
        let exe = self.exe()?;
        let port = self.base.rsplit(':').next()?;
        lines_of("lsof", &["-nP", "-t", &format!("-iTCP:{port}"), "-sTCP:LISTEN"])
            .into_iter()
            .find(|pid| lines_of("ps", &["-ww", "-o", "args=", "-p", pid]).first().and_then(|a| a.trim().strip_suffix(" serve").map(|p| same_program(Path::new(p), &exe))).unwrap_or(false))
    }

    /// Wait until the Ollama just started answers, and is the one answering.
    fn wait_started(&self, limit: Duration) -> OllamaResult<()> {
        let start = Instant::now();
        loop {
            let up = self.version().is_some();
            let ended = self.child.lock().unwrap().as_mut().map(|r| r.child.try_wait().ok().flatten().is_some()).unwrap_or(true);
            if ended {
                self.stop();
                return Err(OllamaError(format!("it stopped as it started (is another program using {}?)", self.base)));
            }
            if up {
                return Ok(());
            }
            if start.elapsed() > limit {
                return Err(OllamaError("Ollama did not start answering".into()));
            }
            std::thread::sleep(Duration::from_millis(300));
        }
    }

    pub fn stop(&self) {
        if let Some(r) = self.child.lock().unwrap().take() {
            r.end();
        }
    }

    #[cfg(all(test, unix))]
    pub(crate) fn pid(&self) -> Option<u32> {
        self.child.lock().unwrap().as_ref().map(|r| r.child.id())
    }

    /// The program this app runs, when it runs one.
    pub fn exe(&self) -> Option<PathBuf> {
        self.exe.lock().unwrap().clone()
    }

    /// Run this one from now on. It starts with the next `ensure_running`.
    pub fn turn_to(&self, exe: PathBuf) {
        self.stop();
        *self.exe.lock().unwrap() = Some(exe);
    }

    /// Start the copy at `exe` once on a port of its own, away from the one in
    /// use and its models: `dir` is made for it and removed again. None when no
    /// port is free.
    pub fn beside(exe: PathBuf, dir: PathBuf) -> Option<Ollama> {
        let port = std::net::TcpListener::bind("127.0.0.1:0").and_then(|l| l.local_addr()).ok()?.port();
        Some(Ollama::build(format!("http://127.0.0.1:{port}"), Some(exe), dir, None))
    }

    /// Start it, see that it is `version`, and have `model` answer a question.
    pub fn try_out(&self, env: &[(String, String)], version: &str, model: Option<&str>) -> OllamaResult<()> {
        self.ensure_running(env)?;
        let is = self.version().unwrap_or_default();
        if is != version {
            return Err(OllamaError(format!("it says it is version {is}")));
        }
        model.map_or(Ok(()), |m| ask_known(&self.agent, &self.base, m, TRY_LIMIT))
    }

    /// What a job needs to send a chat from another thread.
    pub fn chat_client(&self) -> ChatClient {
        ChatClient { name: "Ollama", base: self.base.clone(), agent: self.agent.clone() }
    }

    fn wait_up(&self, limit: Duration) -> OllamaResult<()> {
        let start = Instant::now();
        loop {
            if self.version().is_some() {
                return Ok(());
            }
            if start.elapsed() > limit {
                return Err(OllamaError("Ollama did not start answering".into()));
            }
            std::thread::sleep(Duration::from_millis(300));
        }
    }

    pub fn version(&self) -> Option<String> {
        let r = self.agent.get(&format!("{}/api/version", self.base)).timeout(Duration::from_secs(3)).call().ok()?;
        let v: Value = r.into_json().ok()?;
        v["version"].as_str().map(str::to_string)
    }

    fn shown(&self, model: &str) -> Option<Value> {
        self.agent
            .post(&format!("{}/api/show", self.base))
            .timeout(Duration::from_secs(10))
            .send_json(json!({"model": model}))
            .ok()?
            .into_json()
            .ok()
    }

    /// What the model is made of, or None when Ollama does not have it.
    pub fn parts(&self, model: &str) -> Option<ModelParts> {
        self.shown(model).map(|v| parts_of(&v))
    }

    /// The model's facts, or None when Ollama does not have it.
    pub fn show(&self, model: &str) -> Option<ModelFacts> {
        let v = self.shown(model)?;
        let caps: Vec<&str> = v["capabilities"].as_array().map(|a| a.iter().filter_map(|c| c.as_str()).collect()).unwrap_or_default();
        let mut context = None;
        if let Some(info) = v["model_info"].as_object() {
            for (k, val) in info {
                if k.ends_with(".context_length") {
                    context = val.as_u64();
                }
            }
        }
        Some(ModelFacts {
            tools: caps.contains(&"tools"),
            thinking: caps.contains(&"thinking"),
            vision: caps.contains(&"vision"),
            context,
        })
    }

    /// The names of the models in this Ollama's store, sorted. None when it
    /// does not answer.
    pub fn installed(&self) -> Option<Vec<String>> {
        let r = self.agent.get(&format!("{}/api/tags", self.base)).timeout(Duration::from_secs(5)).call().ok()?;
        let v: Value = r.into_json().ok()?;
        let mut names: Vec<String> = v["models"]
            .as_array()?
            .iter()
            .filter_map(|m| m["name"].as_str().or_else(|| m["model"].as_str()).map(str::to_string))
            .collect();
        names.sort();
        names.dedup();
        Some(names)
    }

    /// The window `model` is loaded with now, if it is loaded.
    pub fn loaded_context(&self, model: &str) -> Option<u64> {
        let r = self.agent.get(&format!("{}/api/ps", self.base)).timeout(Duration::from_secs(3)).call().ok()?;
        let v: Value = r.into_json().ok()?;
        v["models"].as_array()?.iter().find(|m| m["name"].as_str() == Some(model) || m["model"].as_str() == Some(model))?["context_length"].as_u64()
    }

    /// The names of the models it holds in memory now; None when it does not say.
    fn loaded(&self) -> Option<Vec<String>> {
        let v: Value = self.agent.get(&format!("{}/api/ps", self.base)).timeout(Duration::from_secs(3)).call().ok()?.into_json().ok()?;
        let models = v["models"].as_array()?;
        Some(models.iter().filter_map(|m| m["name"].as_str().or_else(|| m["model"].as_str()).map(str::to_string)).collect())
    }

    /// Have it let go of every model it holds in memory, and wait until it says
    /// it did. No answer is not taken for "nothing": a Mac short of memory, where
    /// it matters, is where Ollama answers late.
    pub fn unload_all(&self) -> OllamaResult<()> {
        self.unload_within(UNLOAD_LIMIT)
    }

    fn unload_within(&self, limit: Duration) -> OllamaResult<()> {
        let start = Instant::now();
        let mut asked = Vec::new();
        loop {
            let loaded = self.loaded();
            if loaded.as_ref().is_some_and(Vec::is_empty) {
                return Ok(());
            }
            for m in loaded.into_iter().flatten() {
                if !asked.contains(&m) {
                    // A request with no prompt and no time to keep it is how Ollama is told to unload.
                    let _ = self.agent.post(&format!("{}/api/generate", self.base)).timeout(Duration::from_secs(20)).send_json(json!({"model": m, "keep_alive": 0}));
                    asked.push(m);
                }
            }
            if start.elapsed() > limit {
                return Err(OllamaError("Ollama did not let go of its model".into()));
            }
            std::thread::sleep(Duration::from_millis(200));
        }
    }

    /// Pull an Ollama-library tag, reporting (done, total) bytes of the whole
    /// model. Ollama tells of one part at a time and names no sum, so `size` is
    /// what the model is known to take; the parts count when they come to
    /// clearly more. A little more is the few small files at the end, which
    /// Ollama never says are done: the count stays full then.
    pub fn pull(&self, tag: &str, size: u64, mut progress: impl FnMut(u64, u64)) -> OllamaResult<()> {
        let r = self
            .agent
            .post(&format!("{}/api/pull", self.base))
            .send_json(json!({"model": tag, "stream": true}))
            .map_err(err("asking Ollama to download the model"))?;
        let reader = std::io::BufReader::new(r.into_reader());
        use std::io::BufRead;
        let mut parts: HashMap<String, (u64, u64)> = HashMap::new();
        for line in reader.lines() {
            let line = line.map_err(err("reading Ollama's download progress"))?;
            let Ok(v) = serde_json::from_str::<Value>(&line) else { continue };
            if let Some(e) = v["error"].as_str() {
                return Err(OllamaError(format!("Ollama could not download the model: {e}")));
            }
            // A part with nothing here yet comes without `completed`.
            if let (Some(part), Some(total)) = (v["digest"].as_str(), v["total"].as_u64()) {
                parts.insert(part.into(), (v["completed"].as_u64().unwrap_or(0), total));
                let (done, known) = parts.values().fold((0, 0), |(d, t), p| (d + p.0, t + p.1));
                let total = if known > size + size / 100 { known } else { size };
                progress(done.min(total), total);
            }
            if v["status"].as_str() == Some("success") {
                return Ok(());
            }
        }
        Err(OllamaError("Ollama's download ended without finishing".into()))
    }

    /// Does Ollama hold a blob with this SHA-256?
    pub fn has_blob(&self, sha256: &str) -> bool {
        self.agent
            .head(&format!("{}/api/blobs/sha256:{}", self.base, sha256))
            .timeout(Duration::from_secs(10))
            .call()
            .map(|r| r.status() == 200)
            .unwrap_or(false)
    }

    /// Remove a model; its files go unless another model uses them.
    pub fn delete(&self, model: &str) -> OllamaResult<()> {
        self.agent
            .request("DELETE", &format!("{}/api/delete", self.base))
            .timeout(Duration::from_secs(60))
            .send_json(json!({"model": model}))
            .map(|_| ())
            .map_err(err("removing the model"))
    }

    /// Build a model from blobs Ollama already holds. `drafts` is the helper
    /// model's files, empty for a model without one.
    #[allow(clippy::too_many_arguments)]
    pub fn create(&self, name: &str, files: &[(String, String)], drafts: &[(String, String)], renderer: Option<&str>, parser: Option<&str>, parameters: &Value) -> OllamaResult<()> {
        let mapped = |list: &[(String, String)]| -> Value {
            Value::Object(list.iter().map(|(n, sha)| (n.clone(), Value::String(format!("sha256:{sha}")))).collect())
        };
        let mut body = json!({"model": name, "files": mapped(files), "stream": false});
        if !drafts.is_empty() {
            body["draft_files"] = mapped(drafts);
        }
        if let Some(r) = renderer {
            body["renderer"] = json!(r);
        }
        if let Some(p) = parser {
            body["parser"] = json!(p);
        }
        if parameters.is_object() {
            body["parameters"] = parameters.clone();
        }
        let r = self.agent.post(&format!("{}/api/create", self.base)).send_json(body);
        match r {
            Ok(resp) => {
                let v: Value = resp.into_json().unwrap_or(Value::Null);
                match v["error"].as_str() {
                    Some(e) => Err(OllamaError(format!("Ollama could not build the model: {e}"))),
                    None => Ok(()),
                }
            }
            Err(ureq::Error::Status(_, resp)) => {
                let v: Value = resp.into_json().unwrap_or(Value::Null);
                Err(OllamaError(format!("Ollama could not build the model: {}", v["error"].as_str().unwrap_or("no reason given"))))
            }
            Err(e) => Err(OllamaError(format!("Ollama could not build the model: {e}"))),
        }
    }

    /// Send a chat request as the site wrote it and return the streamed answer.
    pub fn chat_stream(&self, request: &Value) -> OllamaResult<Box<dyn Read + Send>> {
        self.chat_client().chat_stream(request)
    }
}

/// Sends chats to a program on this computer that answers them (the app's
/// Ollama, or its Splash); cheap to clone and owned by a job's reading thread,
/// so the job's loop goes on while the prompt is read.
#[derive(Clone)]
pub struct ChatClient {
    pub(crate) name: &'static str,
    pub(crate) base: String,
    pub(crate) agent: ureq::Agent,
}

impl ChatClient {
    /// Send a chat request as the site wrote it and return the streamed answer.
    pub fn chat_stream(&self, request: &Value) -> OllamaResult<Box<dyn Read + Send>> {
        let r = self
            .agent
            .post(&format!("{}/v1/chat/completions", self.base))
            .send_json(request.clone());
        r.map(|resp| Box::new(resp.into_reader()) as Box<dyn Read + Send>).map_err(|e| self.failed(e))
    }

    /// Send what another computer asked as it wrote it, and return the answer
    /// whatever it is: a refusal is one too, and says what is wrong with the
    /// request. Only a failure of the program itself is an error.
    pub fn pass(&self, path: &str, body: &str, turn: &Arc<Turn>) -> OllamaResult<Reply> {
        let reply = direct::post(&self.base, path, body, turn).map_err(|e| self.not_reached(&e))?;
        if reply.status < 500 {
            return Ok(reply);
        }
        let mut said = Vec::new();
        let _ = reply.body.take(64 * 1024).read_to_end(&mut said);
        Err(refused(reply.status, String::from_utf8_lossy(&said).into_owned()))
    }

    fn failed(&self, e: ureq::Error) -> OllamaError {
        match e {
            ureq::Error::Status(code, resp) => refused(code, resp.into_string().unwrap_or_default()),
            e => self.not_reached(&e),
        }
    }

    fn not_reached(&self, e: &dyn std::fmt::Display) -> OllamaError {
        OllamaError(format!("{} could not be reached: {e}", self.name))
    }
}

fn refused(code: u16, body: String) -> OllamaError {
    let v: Value = serde_json::from_str(&body).unwrap_or(Value::Null);
    let msg = v["error"]["message"].as_str().or(v["error"].as_str()).map(str::to_string).unwrap_or(body);
    OllamaError(format!("{REFUSED}{code}): {}", truncate(&msg, 300)))
}

/// A command's output by line; empty when it could not run or said nothing.
#[cfg(unix)]
pub(crate) fn lines_of(program: &str, args: &[&str]) -> Vec<String> {
    crate::host::command(program)
        .args(args)
        .stdin(Stdio::null())
        .stderr(Stdio::null())
        .output()
        .map(|o| String::from_utf8_lossy(&o.stdout).lines().map(str::to_string).filter(|l| !l.trim().is_empty()).collect())
        .unwrap_or_default()
}

impl Drop for Ollama {
    fn drop(&mut self) {
        self.stop();
    }
}

#[cfg(windows)]
mod job {
    //! A job object set to end everything in it when its last handle closes.
    //! The child is put in it right after it starts; what the child starts
    //! later joins it by inheritance.

    use std::os::windows::io::AsRawHandle;
    use std::process::Child;
    use windows_sys::Win32::Foundation::{CloseHandle, HANDLE};
    use windows_sys::Win32::System::JobObjects::{
        AssignProcessToJobObject, CreateJobObjectW, JobObjectExtendedLimitInformation, SetInformationJobObject,
        JOBOBJECT_EXTENDED_LIMIT_INFORMATION, JOB_OBJECT_LIMIT_KILL_ON_JOB_CLOSE,
    };

    pub struct Job(HANDLE);

    // SAFETY: a job handle is a kernel handle usable from any thread.
    unsafe impl Send for Job {}

    impl Job {
        /// A job holding `child`; None when Windows refuses one (the child
        /// then runs unguarded, as it would on a Mac).
        pub fn holding(child: &Child) -> Option<Job> {
            // SAFETY: null attributes and name ask for an unnamed job with
            // default security; the handle is checked before use.
            let h = unsafe { CreateJobObjectW(std::ptr::null(), std::ptr::null()) };
            if h.is_null() {
                return None;
            }
            let job = Job(h);
            // SAFETY: plain data, filled in before the call reads it.
            let mut info: JOBOBJECT_EXTENDED_LIMIT_INFORMATION = unsafe { std::mem::zeroed() };
            info.BasicLimitInformation.LimitFlags = JOB_OBJECT_LIMIT_KILL_ON_JOB_CLOSE;
            let ok = unsafe {
                SetInformationJobObject(
                    job.0,
                    JobObjectExtendedLimitInformation,
                    (&info as *const JOBOBJECT_EXTENDED_LIMIT_INFORMATION).cast(),
                    std::mem::size_of::<JOBOBJECT_EXTENDED_LIMIT_INFORMATION>() as u32,
                )
            };
            if ok == 0 {
                return None;
            }
            // SAFETY: the child's process handle is live for this call.
            if unsafe { AssignProcessToJobObject(job.0, child.as_raw_handle() as HANDLE) } == 0 {
                return None;
            }
            Some(job)
        }
    }

    impl Drop for Job {
        fn drop(&mut self) {
            // SAFETY: our own handle, closed once. Closing the last handle
            // ends every process in the job.
            unsafe { CloseHandle(self.0) };
        }
    }
}

pub fn truncate(s: &str, max: usize) -> String {
    if s.chars().count() <= max {
        s.to_string()
    } else {
        s.chars().take(max).collect::<String>() + "…"
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_models_files_and_sampling_are_read_from_what_ollama_shows() {
        // As Ollama 0.40.21 answers for the 35B, its folder with spaces in it.
        let (a, b) = ("3e".repeat(32), "38".repeat(32));
        let shown = json!({
            "modelfile": format!("# Modelfile generated by \"ollama show\"\n# FROM qwen4:latest\n\nFROM /Users/a/Library/Application Support/Joinery Local AI/models/blobs/sha256-{a}\nFROM /x/blobs/sha256-{b}\nDRAFT /x/blobs/sha256-{a}\nTEMPLATE {{{{ .Prompt }}}}\nPARAMETER top_k 20\n"),
            "parameters": "draft_num_predict              1\nmin_p                          0\ntemperature                    1\ntop_k                          20\ntop_p                          0.95",
        });
        let p = parts_of(&shown);
        assert_eq!(p.files, [a, b], "the files it is built from, in order, and not its helper");
        let named = |n: &str, v: f64| (n.to_string(), v);
        assert_eq!(p.sampling, [named("min_p", 0.0), named("temperature", 1.0), named("top_k", 20.0), named("top_p", 0.95)]);
        // A model from Ollama's library names a tag or nothing at all.
        assert_eq!(parts_of(&json!({"modelfile": "FROM qwen3.5:9b"})), ModelParts { files: vec![], sampling: vec![] });
    }

    /// As Ollama 0.40.21 tells it of Gemma 4 E2B: one part after another, each with its own size.
    #[test]
    fn a_download_of_several_parts_is_counted_as_one() {
        use std::io::{BufRead, BufReader, Read, Write};
        let part = |of: &str, total: u64, done: Option<u64>| {
            let mut v = json!({"status": format!("pulling {of}"), "digest": format!("sha256:{of}"), "total": total});
            if let Some(done) = done {
                v["completed"] = done.into();
            }
            v.to_string()
        };
        let lines = [
            r#"{"status":"pulling manifest"}"#.to_string(),
            part("58c1", 986_833_312, None),
            part("58c1", 986_833_312, Some(500_000_000)),
            part("58c1", 986_833_312, Some(986_833_312)),
            part("3646", 3_349_514_112, Some(1_000_000_000)),
            part("3646", 3_349_514_112, Some(3_349_514_112)),
            part("0d54", 10_174, None),
            r#"{"status":"verifying sha256 digest"}"#.into(),
            r#"{"status":"success"}"#.into(),
        ]
        .join("\n");
        let listener = std::net::TcpListener::bind("127.0.0.1:0").unwrap();
        let base = format!("http://{}", listener.local_addr().unwrap());
        std::thread::spawn(move || {
            for mut stream in listener.incoming().flatten() {
                let mut reader = BufReader::new(stream.try_clone().unwrap());
                let mut length = 0;
                let mut line = String::new();
                while reader.read_line(&mut line).unwrap_or(0) > 0 && line != "\r\n" {
                    if let Some(n) = line.to_ascii_lowercase().strip_prefix("content-length:") {
                        length = n.trim().parse().unwrap();
                    }
                    line.clear();
                }
                let _ = std::io::copy(&mut reader.take(length), &mut std::io::sink());
                let _ = write!(stream, "HTTP/1.1 200 OK\r\nConnection: close\r\nContent-Length: {}\r\n\r\n{lines}", lines.len());
            }
        });
        let o = Ollama::external(&base, PathBuf::new());
        let pull = |size: u64| {
            let mut seen = Vec::new();
            o.pull("gemma4:e2b-it-qat", size, |done, total| seen.push((done, total))).unwrap();
            seen
        };
        let size = 4_336_000_000;
        assert_eq!(
            pull(size),
            [(0, size), (500_000_000, size), (986_833_312, size), (1_986_833_312, size), (size, size), (size, size)],
            "one count out of the whole model, that never goes back"
        );
        assert_eq!(pull(2_000_000_000).last(), Some(&(4_336_347_424, 4_336_357_598)), "a model that grew since its size was listed");
        assert_eq!(pull(0).last(), Some(&(4_336_347_424, 4_336_357_598)), "a size nobody gave is made up of the parts");
    }

    /// Ollama's memory is free only when it says so: an answer that fails, or
    /// comes late, is asked for again.
    #[test]
    fn a_model_counts_as_unloaded_only_when_ollama_says_so() {
        use std::io::{BufRead, BufReader, Write};
        for (answers, freed) in [
            (vec![(500, "{}"), (200, r#"{"models":[{"name":"big"}]}"#), (200, r#"{"models":[]}"#)], true),
            (vec![(500, "{}")], false),
            (vec![(200, r#"{"error":"busy"}"#)], false),
            (vec![(200, r#"{"models":[{"name":"big"}]}"#)], false),
        ] {
            let listener = std::net::TcpListener::bind("127.0.0.1:0").unwrap();
            let base = format!("http://{}", listener.local_addr().unwrap());
            let told = std::sync::Arc::new(Mutex::new(Vec::new()));
            let seen = told.clone();
            let want = answers.clone();
            std::thread::spawn(move || {
                let mut asked = 0;
                for mut stream in listener.incoming().flatten() {
                    let mut reader = BufReader::new(stream.try_clone().unwrap());
                    let (mut first, mut length) = (String::new(), 0u64);
                    let _ = reader.read_line(&mut first);
                    let mut h = String::new();
                    while reader.read_line(&mut h).unwrap_or(0) > 2 {
                        if let Some(v) = h.to_ascii_lowercase().strip_prefix("content-length:") {
                            length = v.trim().parse().unwrap_or(0);
                        }
                        h.clear();
                    }
                    let mut body = String::new();
                    let _ = reader.take(length).read_to_string(&mut body);
                    let (code, text) = if first.contains("/api/ps") {
                        asked += 1;
                        want[(asked - 1).min(want.len() - 1)]
                    } else {
                        seen.lock().unwrap().push(body);
                        (200, "{}")
                    };
                    let _ = write!(stream, "HTTP/1.1 {code} X\r\nConnection: close\r\nContent-Length: {}\r\n\r\n{text}", text.len());
                }
            });
            let ollama = Ollama::external(&base, std::env::temp_dir());
            assert_eq!(ollama.unload_within(Duration::from_secs(1)).is_ok(), freed, "{answers:?}");
            let told = told.lock().unwrap();
            let named = answers.iter().any(|(_, t)| t.contains("big"));
            assert_eq!(told.len(), usize::from(named), "told once for each model: {told:?}");
            assert!(told.iter().all(|t| t.contains("\"keep_alive\":0") && t.contains("big")), "{told:?}");
        }
    }

    fn pairs(v: &[(&str, &str)]) -> Vec<(OsString, OsString)> {
        v.iter().map(|(k, v)| (OsString::from(k), OsString::from(v))).collect()
    }

    fn names(v: &[(OsString, OsString)]) -> Vec<String> {
        v.iter().map(|(k, val)| format!("{}={}", k.to_string_lossy(), val.to_string_lossy())).collect()
    }

    /// An Ollama run from `exe` that looks for its answers at `base`.
    #[cfg(unix)]
    fn run_from(exe: &str, base: String, tag: &str) -> Ollama {
        let dir = std::env::temp_dir().join(format!("jla-ollama-{tag}-{}", std::process::id()));
        Ollama::build(base, Some(exe.into()), dir, None)
    }

    #[cfg(unix)]
    #[test]
    fn another_program_on_the_port_is_never_taken_for_the_apps_ollama() {
        use std::io::{BufRead, BufReader, Write};
        let listener = std::net::TcpListener::bind("127.0.0.1:0").unwrap();
        let base = format!("http://{}", listener.local_addr().unwrap());
        std::thread::spawn(move || {
            for stream in listener.incoming().flatten() {
                let mut reader = BufReader::new(stream.try_clone().unwrap());
                let mut line = String::new();
                while reader.read_line(&mut line).unwrap_or(0) > 0 && line != "\r\n" {
                    line.clear();
                }
                let body = r#"{"version":"0.0.1"}"#;
                let _ = write!(&stream, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nConnection: close\r\nContent-Length: {}\r\n\r\n{body}", body.len());
            }
        });
        let o = run_from("/bin/cat", base, "stranger");
        assert_eq!(o.version().as_deref(), Some("0.0.1"), "the stranger answers");
        let e = o.ensure_running(&[]).unwrap_err();
        assert!(e.0.contains("another program already answers"), "{}", e.0);
        assert!(o.child.lock().unwrap().is_none(), "and nothing was started beside it");
        let _ = std::fs::remove_dir_all(o.models_dir());
    }

    /// Not a test of its own: a copy of this test program, run as
    /// `ollama serve`, comes here (`serve` is then the name of the test to
    /// run) and answers as an Ollama at the address it is given.
    #[cfg(unix)]
    #[test]
    fn serve() {
        use std::io::{BufRead, BufReader, Write};
        if !std::env::args().skip(1).eq(["serve"]) {
            return;
        }
        let listener = std::net::TcpListener::bind(std::env::var("OLLAMA_HOST").unwrap()).unwrap();
        for stream in listener.incoming().flatten() {
            let mut reader = BufReader::new(stream.try_clone().unwrap());
            let (mut line, mut length) = (String::new(), 0);
            while reader.read_line(&mut line).unwrap_or(0) > 0 && line != "\r\n" {
                if let Some(n) = line.to_ascii_lowercase().strip_prefix("content-length:") {
                    length = n.trim().parse().unwrap_or(0);
                }
                line.clear();
            }
            // Read whole, or closing the connection breaks it off (macOS).
            let _ = std::io::copy(&mut reader.take(length), &mut std::io::sink());
            // A version and an answer it was told to give, or else who it is.
            let told = |name: &str, or: String| std::env::var(name).unwrap_or(or);
            let body = json!({
                "version": told("OLLAMA_STAND_IN_VERSION", format!("pid-{}", std::process::id())),
                "capabilities": ["tools"], "model_info": {}, "models": [],
                "choices": [{"message": {"content": told("OLLAMA_STAND_IN_SAYS", "51".into())}}],
            });
            let body = body.to_string();
            let _ = write!(&stream, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nConnection: close\r\nContent-Length: {}\r\n\r\n{body}", body.len());
        }
    }

    /// An app folder with a space in its name holding a stand-in Ollama, the
    /// port it uses, and one left running from before. `stuck`: it ignores
    /// being asked to end (what the shell ignores stays so through exec).
    #[cfg(unix)]
    fn left_behind(tag: &str, stuck: bool) -> (Ollama, Child) {
        let port = crate::others::tests::free_port();
        let dir = std::env::temp_dir().join(format!("jla left {tag} {}", std::process::id()));
        std::fs::create_dir_all(&dir).unwrap();
        let exe = dir.join("ollama");
        // A link, not a copy: a program still open for writing in another test's child cannot be started.
        std::os::unix::fs::symlink(std::env::current_exe().unwrap(), &exe).unwrap();
        let o = Ollama::build(format!("http://127.0.0.1:{port}"), Some(exe.clone()), dir.join("models"), None);
        let old = std::process::Command::new("/bin/sh")
            .args(["-c", if stuck { "trap '' TERM; exec \"$0\" serve" } else { "exec \"$0\" serve" }])
            .arg(&exe)
            .env("OLLAMA_HOST", format!("127.0.0.1:{port}")).stdout(Stdio::null()).stderr(Stdio::null()).spawn().unwrap();
        o.wait_up(Duration::from_secs(20)).unwrap();
        assert_eq!(o.version(), Some(format!("pid-{}", old.id())));
        (o, old)
    }

    #[cfg(unix)]
    #[test]
    fn the_apps_own_ollama_left_from_before_is_ended_and_a_new_one_started() {
        let (o, mut old) = left_behind("polite", false);
        let env = [];
        // Reaped as it ends, as it would be by the system.
        let reaper = std::thread::spawn(move || old.wait().unwrap());
        o.ensure_running(&env).unwrap();
        assert!(!reaper.join().unwrap().success(), "the one left behind was ended");
        let child = o.child.lock().unwrap().as_ref().unwrap().child.id();
        assert_eq!(o.version(), Some(format!("pid-{child}")), "and the new one answers");
        // The running one is this app's child: asking again changes nothing.
        o.ensure_running(&env).unwrap();
        assert_eq!(o.version(), Some(format!("pid-{child}")));
        o.stop();
        let _ = std::fs::remove_dir_all(o.models_dir().parent().unwrap());
    }

    #[cfg(unix)]
    #[test]
    fn another_version_beside_it_is_the_apps_own_and_nothing_else_is() {
        let exe = Path::new("/u/Joinery Local AI/ollama-0.40.21/ollama");
        for (running, own) in [
            ("/u/Joinery Local AI/ollama-0.40.21/ollama", true),
            ("/u/Joinery Local AI/ollama-0.40.26/ollama", true),
            ("/u/Joinery Local AI/ollama-0.40.26/other", false),
            ("/u/Joinery Local AI/splash-1.0/ollama", false),
            ("/v/ollama-0.40.26/ollama", false),
            ("ollama", false),
        ] {
            assert_eq!(same_program(Path::new(running), exe), own, "{running}");
        }
    }

    #[cfg(unix)]
    #[test]
    fn one_left_behind_that_does_not_end_when_asked_is_forced_to() {
        let (o, mut old) = left_behind("stuck", true);
        let start = Instant::now();
        o.end_leftover();
        let ended = old.wait().unwrap();
        assert_eq!(std::os::unix::process::ExitStatusExt::signal(&ended), Some(9));
        assert!(start.elapsed() < Duration::from_secs(15));
        let _ = std::fs::remove_dir_all(o.models_dir().parent().unwrap());
    }

    #[cfg(unix)]
    #[test]
    fn an_ollama_that_stops_as_it_starts_is_said_at_once() {
        // `cat serve` ends at once: there is no such file.
        let o = run_from("/bin/cat", "http://127.0.0.1:9".into(), "ended");
        let start = Instant::now();
        let e = o.ensure_running(&[]).unwrap_err();
        assert!(e.0.contains("stopped as it started"), "{}", e.0);
        assert!(start.elapsed() < Duration::from_secs(20));
        let _ = std::fs::remove_dir_all(o.models_dir());
    }

    #[test]
    fn on_windows_ollama_keeps_the_environment_less_the_persons_ollama_settings() {
        let inherited = pairs(&[("SystemRoot", "C:\\Windows"), ("PATH", "C:\\x"), ("CUDA_PATH", "C:\\cuda"), ("OLLAMA_KEEP_ALIVE", "-1"), ("ollama_host", "0.0.0.0")]);
        let profile = vec![("OLLAMA_KEEP_ALIVE".to_string(), "1h".to_string()), ("OLLAMA_HOST".to_string(), "0.0.0.0:1".to_string()), ("NOT_OLLAMA".to_string(), "x".to_string()), ("OLLAMA_NO_CLOUD".to_string(), "0".to_string())];
        let out = names(&child_env(inherited, &profile, true));
        assert_eq!(out, ["SystemRoot=C:\\Windows", "PATH=C:\\x", "CUDA_PATH=C:\\cuda", "OLLAMA_KEEP_ALIVE=1h", "OLLAMA_NO_CLOUD=1"]);
    }

    #[test]
    fn on_a_mac_ollama_gets_five_names_and_the_profiles_settings() {
        let inherited = pairs(&[("HOME", "/Users/a"), ("PATH", "/usr/bin"), ("SECRET", "x"), ("OLLAMA_DEBUG", "1")]);
        let profile = vec![("OLLAMA_FLASH_ATTENTION".to_string(), "1".to_string()), ("OLLAMA_MODELS".to_string(), "/tmp".to_string())];
        let out = names(&child_env(inherited, &profile, false));
        assert_eq!(out, ["HOME=/Users/a", "PATH=/usr/bin", "OLLAMA_FLASH_ATTENTION=1", "OLLAMA_NO_CLOUD=1"]);
    }
}
