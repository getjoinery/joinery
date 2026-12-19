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

use serde_json::{json, Value};
use std::ffi::OsString;
use std::io::Read;
use std::path::PathBuf;
use std::process::{Child, Stdio};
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
/// settings, never its address, folder or allowed origins.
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
        if k.starts_with("OLLAMA_") && k != "OLLAMA_HOST" && k != "OLLAMA_MODELS" && k != "OLLAMA_ORIGINS" {
            out.push((k.into(), v.into()));
        }
    }
    out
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
        let mut cmd = crate::host::command(exe);
        cmd.arg("serve");
        cmd.env_clear();
        cmd.envs(child_env(std::env::vars_os().collect(), env, cfg!(windows)));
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
        self.end_leftover();
        // Another program answering here would be taken for this one. Looked
        // for before the start, because it would answer sooner than the new
        // one finds the port taken. One just told to stop gets a moment.
        let start = Instant::now();
        while self.version().is_some() {
            if start.elapsed() > Duration::from_secs(3) {
                return Err(OllamaError(format!("another program already answers on port {PORT}")));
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
        self.wait_started(Duration::from_secs(60))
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
        let serve = format!("{} serve", self.exe.as_ref()?.display());
        let port = self.base.rsplit(':').next()?;
        lines_of("lsof", &["-nP", "-t", &format!("-iTCP:{port}"), "-sTCP:LISTEN"])
            .into_iter()
            .find(|pid| lines_of("ps", &["-ww", "-o", "args=", "-p", pid]).first().map(|a| a.trim() == serve).unwrap_or(false))
    }

    /// Wait until the Ollama just started answers, and is the one answering.
    fn wait_started(&self, limit: Duration) -> OllamaResult<()> {
        let start = Instant::now();
        loop {
            let up = self.version().is_some();
            let ended = self.child.lock().unwrap().as_mut().map(|r| r.child.try_wait().ok().flatten().is_some()).unwrap_or(true);
            if ended {
                self.stop();
                return Err(OllamaError(format!("it stopped as it started (is another program using port {PORT}?)")));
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

    /// The program this app runs, when it runs one.
    pub fn exe(&self) -> Option<&PathBuf> {
        self.exe.as_ref()
    }

    /// What a job needs to send a chat from another thread.
    pub fn chat_client(&self) -> ChatClient {
        ChatClient { base: self.base.clone(), agent: self.agent.clone() }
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

/// Sends chats to the app's Ollama; cheap to clone and owned by a job's
/// reading thread, so the job's loop goes on while Ollama reads the prompt.
#[derive(Clone)]
pub struct ChatClient {
    base: String,
    agent: ureq::Agent,
}

impl ChatClient {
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

/// A command's output by line; empty when it could not run or said nothing.
#[cfg(unix)]
fn lines_of(program: &str, args: &[&str]) -> Vec<String> {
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
    /// run) and answers as an Ollama on the port it is given.
    #[cfg(unix)]
    #[test]
    fn serve() {
        use std::io::{BufRead, BufReader, Write};
        let Ok(port) = std::env::var("OLLAMA_STAND_IN_PORT") else { return };
        let listener = std::net::TcpListener::bind(format!("127.0.0.1:{port}")).unwrap();
        for stream in listener.incoming().flatten() {
            let mut reader = BufReader::new(stream.try_clone().unwrap());
            let mut line = String::new();
            while reader.read_line(&mut line).unwrap_or(0) > 0 && line != "\r\n" {
                line.clear();
            }
            let body = format!(r#"{{"version":"pid-{}"}}"#, std::process::id());
            let _ = write!(&stream, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nConnection: close\r\nContent-Length: {}\r\n\r\n{body}", body.len());
        }
    }

    /// An app folder with a space in its name holding a stand-in Ollama, the
    /// port it uses, and one left running from before. `stuck`: it ignores
    /// being asked to end (what the shell ignores stays so through exec).
    #[cfg(unix)]
    fn left_behind(tag: &str, stuck: bool) -> (Ollama, Vec<(String, String)>, Child) {
        let port = std::net::TcpListener::bind("127.0.0.1:0").unwrap().local_addr().unwrap().port();
        let dir = std::env::temp_dir().join(format!("jla left {tag} {}", std::process::id()));
        std::fs::create_dir_all(&dir).unwrap();
        let exe = dir.join("ollama");
        std::fs::copy(std::env::current_exe().unwrap(), &exe).unwrap();
        let env = vec![("OLLAMA_STAND_IN_PORT".to_string(), port.to_string())];
        let o = Ollama::build(format!("http://127.0.0.1:{port}"), Some(exe.clone()), dir.join("models"), None);
        let old = std::process::Command::new("/bin/sh")
            .args(["-c", if stuck { "trap '' TERM; exec \"$0\" serve" } else { "exec \"$0\" serve" }])
            .arg(&exe)
            .envs(env.clone()).stdout(Stdio::null()).stderr(Stdio::null()).spawn().unwrap();
        o.wait_up(Duration::from_secs(20)).unwrap();
        assert_eq!(o.version(), Some(format!("pid-{}", old.id())));
        (o, env, old)
    }

    #[cfg(unix)]
    #[test]
    fn the_apps_own_ollama_left_from_before_is_ended_and_a_new_one_started() {
        let (o, env, mut old) = left_behind("polite", false);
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
    fn one_left_behind_that_does_not_end_when_asked_is_forced_to() {
        let (o, _, mut old) = left_behind("stuck", true);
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
        let profile = vec![("OLLAMA_KEEP_ALIVE".to_string(), "1h".to_string()), ("OLLAMA_HOST".to_string(), "0.0.0.0:1".to_string()), ("NOT_OLLAMA".to_string(), "x".to_string())];
        let out = names(&child_env(inherited, &profile, true));
        assert_eq!(out, ["SystemRoot=C:\\Windows", "PATH=C:\\x", "CUDA_PATH=C:\\cuda", "OLLAMA_KEEP_ALIVE=1h"]);
    }

    #[test]
    fn on_a_mac_ollama_gets_five_names_and_the_profiles_settings() {
        let inherited = pairs(&[("HOME", "/Users/a"), ("PATH", "/usr/bin"), ("SECRET", "x"), ("OLLAMA_DEBUG", "1")]);
        let profile = vec![("OLLAMA_FLASH_ATTENTION".to_string(), "1".to_string()), ("OLLAMA_MODELS".to_string(), "/tmp".to_string())];
        let out = names(&child_env(inherited, &profile, false));
        assert_eq!(out, ["HOME=/Users/a", "PATH=/usr/bin", "OLLAMA_FLASH_ATTENTION=1"]);
    }
}
