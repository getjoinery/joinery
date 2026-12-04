//! The app's own Ollama: a child process it starts, watches and stops, and the
//! few calls it makes to it.
//!
//! It listens on loopback only (`127.0.0.1:11439`, not Ollama's usual 11434,
//! so it never meets an Ollama the person installed themselves) and keeps its
//! models in the app's own folder. Its settings come from the site's profile
//! file (`ollama_env`); the address and the folder are the app's and are never
//! taken from there.

use serde_json::{json, Value};
use std::io::Read;
use std::path::PathBuf;
use std::process::{Child, Command, Stdio};
use std::sync::Mutex;
use std::time::{Duration, Instant};

pub const PORT: u16 = 11439;

#[derive(Debug)]
pub struct OllamaError(pub String);

impl std::fmt::Display for OllamaError {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.write_str(&self.0)
    }
}

pub type OllamaResult<T> = Result<T, OllamaError>;

fn err<E: std::fmt::Display>(what: &str) -> impl FnOnce(E) -> OllamaError + '_ {
    move |e| OllamaError(format!("{what}: {e}"))
}

/// Facts about one model, as the site's catalog wants them.
#[derive(Debug, Clone, PartialEq)]
pub struct ModelFacts {
    pub tools: bool,
    pub thinking: bool,
    pub vision: bool,
    pub context: Option<u64>,
}

pub struct Ollama {
    base: String,
    exe: Option<PathBuf>,
    models_dir: PathBuf,
    log: Option<PathBuf>,
    child: Mutex<Option<(Child, Vec<(String, String)>)>>,
    agent: ureq::Agent,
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

    fn build(base: String, exe: Option<PathBuf>, models_dir: PathBuf, log: Option<PathBuf>) -> Ollama {
        Ollama {
            base,
            exe,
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
        let Some(exe) = &self.exe else {
            return self.wait_up(Duration::from_secs(5));
        };
        let mut guard = self.child.lock().unwrap();
        let alive_same = match guard.as_mut() {
            Some((child, running_env)) => child.try_wait().ok().flatten().is_none() && running_env.as_slice() == env,
            None => false,
        };
        if alive_same {
            drop(guard);
            return self.wait_up(Duration::from_secs(5));
        }
        if let Some((mut old, _)) = guard.take() {
            let _ = old.kill();
            let _ = old.wait();
        }
        std::fs::create_dir_all(&self.models_dir).map_err(err("making the models folder"))?;
        let mut cmd = Command::new(exe);
        cmd.arg("serve");
        cmd.env_clear();
        for key in ["HOME", "PATH", "TMPDIR", "USER", "LANG"] {
            if let Ok(v) = std::env::var(key) {
                cmd.env(key, v);
            }
        }
        for (k, v) in env {
            if k.starts_with("OLLAMA_") && k != "OLLAMA_HOST" && k != "OLLAMA_MODELS" && k != "OLLAMA_ORIGINS" {
                cmd.env(k, v);
            }
        }
        cmd.env("OLLAMA_HOST", format!("127.0.0.1:{PORT}"));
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
        let child = cmd.spawn().map_err(err("starting Ollama"))?;
        *guard = Some((child, env.to_vec()));
        drop(guard);
        self.wait_up(Duration::from_secs(60))
    }

    pub fn stop(&self) {
        if let Some((mut child, _)) = self.child.lock().unwrap().take() {
            let _ = child.kill();
            let _ = child.wait();
        }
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

    /// The model's facts, or None when Ollama does not have it.
    pub fn show(&self, model: &str) -> Option<ModelFacts> {
        let r = self
            .agent
            .post(&format!("{}/api/show", self.base))
            .timeout(Duration::from_secs(10))
            .send_json(json!({"model": model}))
            .ok()?;
        let v: Value = r.into_json().ok()?;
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

    /// The window `model` is loaded with now, if it is loaded.
    pub fn loaded_context(&self, model: &str) -> Option<u64> {
        let r = self.agent.get(&format!("{}/api/ps", self.base)).timeout(Duration::from_secs(3)).call().ok()?;
        let v: Value = r.into_json().ok()?;
        v["models"].as_array()?.iter().find(|m| m["name"].as_str() == Some(model) || m["model"].as_str() == Some(model))?["context_length"].as_u64()
    }

    /// Pull an Ollama-library tag, reporting (done, total) bytes.
    pub fn pull(&self, tag: &str, mut progress: impl FnMut(u64, u64)) -> OllamaResult<()> {
        let r = self
            .agent
            .post(&format!("{}/api/pull", self.base))
            .send_json(json!({"model": tag, "stream": true}))
            .map_err(err("asking Ollama to download the model"))?;
        let reader = std::io::BufReader::new(r.into_reader());
        use std::io::BufRead;
        for line in reader.lines() {
            let line = line.map_err(err("reading Ollama's download progress"))?;
            let Ok(v) = serde_json::from_str::<Value>(&line) else { continue };
            if let Some(e) = v["error"].as_str() {
                return Err(OllamaError(format!("Ollama could not download the model: {e}")));
            }
            if let (Some(done), Some(total)) = (v["completed"].as_u64(), v["total"].as_u64()) {
                progress(done, total);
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

    /// Build a model from blobs Ollama already holds.
    pub fn create(&self, name: &str, files: &[(String, String)], renderer: Option<&str>, parser: Option<&str>, parameters: &Value) -> OllamaResult<()> {
        let mut file_map = serde_json::Map::new();
        for (file_name, sha) in files {
            file_map.insert(file_name.clone(), Value::String(format!("sha256:{sha}")));
        }
        let mut body = json!({"model": name, "files": file_map, "stream": false});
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
        let r = self
            .agent
            .post(&format!("{}/v1/chat/completions", self.base))
            .send_json(request.clone());
        match r {
            Ok(resp) => Ok(Box::new(resp.into_reader())),
            Err(ureq::Error::Status(code, resp)) => {
                let body = resp.into_string().unwrap_or_default();
                let v: Value = serde_json::from_str(&body).unwrap_or(Value::Null);
                let msg = v["error"]["message"].as_str().or(v["error"].as_str()).map(str::to_string).unwrap_or(body);
                Err(OllamaError(format!("the model refused the request ({code}): {}", truncate(&msg, 300))))
            }
            Err(e) => Err(OllamaError(format!("Ollama could not be reached: {e}"))),
        }
    }
}

impl Drop for Ollama {
    fn drop(&mut self) {
        self.stop();
    }
}

pub fn truncate(s: &str, max: usize) -> String {
    if s.chars().count() <= max {
        s.to_string()
    } else {
        s.chars().take(max).collect::<String>() + "…"
    }
}
