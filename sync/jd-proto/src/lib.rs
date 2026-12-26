//! jd-proto — the Joinery server API client for the sync clients
//! (specs/drive_sync_clients.md). Speaks the frozen `/api/v1` contract
//! (public_html/docs/api.md): session-key auth headers, the action envelope,
//! the resumable sequential-chunk upload protocol, and signed-URL downloads.
//!
//! Blocking by design: the engine (`jd-core`) runs a small bounded executor
//! (default 3 transfers) where straight-line blocking calls per worker are the
//! simplest correct shape, and the network trait this crate will grow for
//! `jd-sim` injection stays trivially mockable.

pub mod api;
pub mod mtime;

use std::io::{Read, Seek, SeekFrom, Write};

pub use api::{DriveApi, ReadSeek};

use rand_core::{OsRng, RngCore};
use serde::{Deserialize, Serialize};
use serde_json::{json, Value};
use sha2::{Digest, Sha256};

/// Client identity for the 426 upgrade-gate handshake (docs/api.md
/// § Client Versioning).
///
/// One id per operating system, decided by what the binary was compiled for.
/// The gate's minimums are keyed by this string, so an instance can hold back a
/// release that is broken on one platform without locking out the other two —
/// which only works if a Mac never introduces itself as a Linux box.
#[cfg(target_os = "macos")]
pub const CLIENT_APP: &str = "joinery-sync-macos";
#[cfg(target_os = "windows")]
pub const CLIENT_APP: &str = "joinery-sync-windows";
#[cfg(not(any(target_os = "macos", target_os = "windows")))]
pub const CLIENT_APP: &str = "joinery-sync-linux";

/// The workspace version (`sync/Cargo.toml`), which is also the version every
/// installer is stamped with — so the number the gate compares is the number
/// the user installed.
pub const CLIENT_VERSION: &str = env!("CARGO_PKG_VERSION");

/// One file a `keys_needed` refusal names (`ProtoError::keys_needed`).
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct KeysNeeded {
    pub file_id: i64,
    /// This caller's own wrapped key to the file; `None` when they hold none.
    pub wrapped_file_key: Option<String>,
    /// Every reader the key must be wrapped to: (user id, vault public key).
    pub readers: Vec<(i64, String)>,
}

/// What an error answer with no message of its own is given (`ProtoError::Api`).
pub const NO_ERROR_MESSAGE: &str = "(no error message)";

#[derive(Debug, thiserror::Error)]
pub enum ProtoError {
    /// The server answered with an error envelope. `errortype` is from the
    /// closed vocabulary (AuthenticationError, ActionError, ValidationError,
    /// SecurityError, UpgradeRequired, RateLimitError, NotFound,
    /// TransactionError); branch on it plus `status`, never on `message`.
    #[error("{errortype} ({status}): {message}")]
    Api {
        status: u16,
        errortype: String,
        message: String,
        data: Value,
    },
    #[error("transport: {0}")]
    Transport(String),
    /// The server answered with a redirect, which this client never follows.
    ///
    /// Every request carries the device key, and a followed redirect hands it
    /// to whatever address the answer names, then takes that address's reply
    /// for the site's. The API never redirects and a file link never does, so
    /// one is something to wait out and ask again, like a server that is
    /// briefly wrong, and never a place to go.
    #[error("the server answered {status}, sending this computer to {location}; it follows no redirect")]
    Redirected { status: u16, location: String },
    #[error("response violated the API contract: {0}")]
    Contract(String),
    #[error("not authenticated — login first")]
    NoCredentials,
    #[error("local io: {0}")]
    Io(#[from] std::io::Error),
}

/// What was already holding a name a request asked for.
///
/// `sha256` is the hash the SERVER holds, and only a file has one. For an
/// encrypted file that is the hash of the CIPHERTEXT: identical plaintext
/// encrypts to different bytes every time, so it can never compare equal to
/// anything a client is about to send. Adoption is therefore unavailable for
/// encrypted holders, which costs nothing — an encrypted file's server name is
/// `enc-{content id}` and nothing else can be holding it.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct NameHolder {
    pub entity_type: String,
    pub id: i64,
    pub name: String,
    pub sha256: Option<String>,
}

pub type Result<T> = std::result::Result<T, ProtoError>;

impl ProtoError {
    /// The resume offset carried by a 409 chunk-offset conflict, if that is
    /// what this error is.
    pub fn chunk_resync_offset(&self) -> Option<u64> {
        match self {
            ProtoError::Api {
                status: 409, data, ..
            } => data.get("received_bytes").and_then(Value::as_u64),
            _ => None,
        }
    }

    /// Whether the server refused this because a live sibling already holds the
    /// name.
    ///
    /// Read off a marker in the error's data rather than its prose, for the
    /// same reason `chunk_resync_offset` is: the message is written for a
    /// person and may be reworded at any time, and a client branching on
    /// English would go quietly wrong the day somebody improved the wording.
    pub fn name_taken(&self) -> bool {
        match self {
            ProtoError::Api { data, .. } => {
                data.get("reason").and_then(Value::as_str) == Some("name_taken")
            }
            _ => false,
        }
    }

    /// A refusal that carries no machine-readable reason at all.
    ///
    /// Every refusal this client can act on says which one it is in `data`,
    /// and an older or misconfigured server that answers in prose alone leaves
    /// the client unable to tell a name clash from a validation failure. That
    /// is not hypothetical: the soak rig ran for weeks against a core whose
    /// folder-rename branches sent the message and not the marker, and a device
    /// that met one asked for the same refused move on every pass for the rest
    /// of the campaign.
    ///
    /// 422 only. It is what the platform answers for a refused action, and
    /// widening it would swallow the statuses that already mean something on
    /// their own — 404, 409, 423, 429 and the 5xx family are all classified by
    /// status and need no marker.
    pub fn refused_without_saying_why(&self) -> bool {
        match self {
            ProtoError::Api {
                status: 422, data, ..
            } => data.get("reason").is_none() && data.get("standing").and_then(Value::as_bool) != Some(true),
            _ => false,
        }
    }

    /// The refusal's machine-readable reason, where it gives one
    /// (`docs/drive.md`, Refusal reasons).
    pub fn reason(&self) -> Option<&str> {
        match self {
            ProtoError::Api { data, .. } => data.get("reason").and_then(Value::as_str),
            _ => None,
        }
    }

    /// The bytes did not all arrive as declared -- missing, the wrong size, or
    /// failing their checksum -- which another attempt, sending them again,
    /// cures. The platform's completion says so (`upload_incomplete`); read
    /// without it, a corrupted chunk looked like a name clash and the new
    /// file went up again under a conflict name (B-IR).
    pub fn upload_incomplete(&self) -> bool {
        match self {
            ProtoError::Api { data, .. } => data.get("reason").and_then(Value::as_str) == Some("upload_incomplete"),
            _ => false,
        }
    }

    /// Might this refusal be about the name — including one that would not say?
    ///
    /// The recoveries for a taken name (step aside under a conflict name; park,
    /// reparent and rename) are gated on knowing that is what happened, so a
    /// refusal with no marker makes every one of them unreachable and the
    /// operation is dropped instead. Each of those recoveries is verified by
    /// the server accepting or refusing its own next call, so ATTEMPTING one on
    /// a refusal that turns out to be about something else costs a bounded
    /// handful of calls and ends where it would have ended anyway. Not
    /// attempting one costs the device forever.
    pub fn may_be_about_the_name(&self) -> bool {
        self.name_taken() || self.refused_without_saying_why()
    }

    /// What holds the name, when a `name_taken` refusal says.
    ///
    /// The server has the colliding row in hand at the moment it refuses, so it
    /// can name it for nothing. The client cannot find it otherwise: the index
    /// is a whole-tree cursor walk with no folder scoping, and the occupant is
    /// by definition absent from the local store — that is what makes the
    /// collision undiscoverable until the refusal arrives.
    ///
    /// `None` from an older server that sends the bare marker. Callers must
    /// treat that as no evidence rather than as a mismatch or a match.
    pub fn name_holder(&self) -> Option<NameHolder> {
        if !self.name_taken() {
            return None;
        }
        let ProtoError::Api { data, .. } = self else {
            return None;
        };
        Some(NameHolder {
            entity_type: data.get("holder_type").and_then(Value::as_str)?.to_string(),
            id: data.get("holder_id").and_then(Value::as_i64)?,
            name: data.get("holder_name").and_then(Value::as_str)?.to_string(),
            sha256: data
                .get("holder_sha256")
                .and_then(Value::as_str)
                .map(str::to_owned),
        })
    }

    /// The files a `keys_needed` refusal names, or `None` for any other answer.
    ///
    /// A Fortress move (or restore) that changes who can read its files is
    /// refused until it carries each file's key wrapped to every reader at the
    /// destination (`docs/drive_encryption.md`, Moves). The refusal says, per
    /// file, this caller's own wrapped key and the readers with their public
    /// keys, so a device holding the vault key can answer it by itself. A file
    /// the caller holds no key for comes back with `wrapped_file_key: None`.
    pub fn keys_needed(&self) -> Option<Vec<KeysNeeded>> {
        let ProtoError::Api { data, .. } = self else {
            return None;
        };
        if data.get("reason").and_then(Value::as_str) != Some("keys_needed") {
            return None;
        }
        let files = data.get("files").and_then(Value::as_array)?;
        let mut out = Vec::with_capacity(files.len());
        for f in files {
            let file_id = f.get("file_id").and_then(Value::as_i64)?;
            let wrapped_file_key = f.get("wrapped_file_key").and_then(Value::as_str).map(str::to_owned);
            let mut readers = Vec::new();
            for r in f.get("readers").and_then(Value::as_array).map(Vec::as_slice).unwrap_or(&[]) {
                readers.push((
                    r.get("user_id").and_then(Value::as_i64)?,
                    r.get("public_key").and_then(Value::as_str)?.to_owned(),
                ));
            }
            out.push(KeysNeeded { file_id, wrapped_file_key, readers });
        }
        Some(out)
    }

    /// The server says this refusal stands: the same request, against the
    /// same entity, target and account limits, is refused again, so asking
    /// again before something moves only repeats it (`docs/drive.md`, Standing
    /// refusals). A checksum or size mismatch, a cursor, time or the server's
    /// health never stands.
    pub fn standing(&self) -> bool {
        match self {
            ProtoError::Api { data, .. } => data.get("standing").and_then(Value::as_bool) == Some(true),
            _ => false,
        }
    }

    /// Whether the server refused this because the key on it has already been
    /// used for a different request.
    ///
    /// This is the one refusal that cannot improve with time and cannot improve
    /// with a retry either: the key is fixed on the operation, the body will
    /// not match the one the key was spent on, and so the same 409 comes back
    /// for as long as anyone keeps asking. Read off the marker rather than the
    /// prose, for the reason `name_taken` is.
    pub fn key_reused(&self) -> bool {
        match self {
            ProtoError::Api { data, .. } => {
                data.get("reason").and_then(Value::as_str) == Some("idempotency_key_reused")
            }
            _ => false,
        }
    }

    /// Whether the server refused this because the destination folder is in its
    /// trash. Read off the marker rather than the prose, for the reason
    /// `name_taken` is.
    pub fn parent_trashed(&self) -> bool {
        match self {
            ProtoError::Api { data, .. } => {
                data.get("reason").and_then(Value::as_str) == Some("parent_trashed")
            }
            _ => false,
        }
    }

    /// Whether the server refused a move or rename because the item stands in
    /// another folder, or under another name or metadata blob, than the one the
    /// client said it last saw (`from_parent_id`, `from_name`,
    /// `from_metadata_sha256`). Read off the marker, as `parent_trashed` is.
    pub fn moved_since(&self) -> bool {
        match self {
            ProtoError::Api { data, .. } => {
                data.get("reason").and_then(Value::as_str) == Some("moved_since")
            }
            _ => false,
        }
    }

    /// Whether the server refused a new version because the file's head holds
    /// other content than the one it was based on (`base_sha256`). Read off the
    /// marker, as `moved_since` is.
    pub fn head_moved(&self) -> bool {
        match self {
            ProtoError::Api { data, .. } => {
                data.get("reason").and_then(Value::as_str) == Some("head_moved")
            }
            _ => false,
        }
    }

    /// The head a `head_moved` or `moved_since` refusal of a new version names:
    /// its content hash and its content position in the change feed, as the
    /// server stood when it refused. `None` when the refusal names none.
    pub fn refused_head(&self) -> Option<(String, i64)> {
        match self {
            ProtoError::Api { data, .. } => Some((
                data.get("head_sha256")?.as_str()?.to_string(),
                data.get("head_change_id").and_then(Value::as_i64).unwrap_or(0),
            )),
            _ => None,
        }
    }

    /// The size of the head a `head_moved` or `moved_since` refusal names,
    /// when it gives one.
    pub fn refused_head_size(&self) -> Option<u64> {
        match self {
            ProtoError::Api { data, .. } => data.get("head_size").and_then(Value::as_u64),
            _ => None,
        }
    }

    /// Whether the server refused a trash because something in it changed
    /// after the cursor the client sent (`unchanged_since`). Read off the
    /// marker, as `parent_trashed` is.
    pub fn changed_since(&self) -> bool {
        match self {
            ProtoError::Api { data, .. } => {
                data.get("reason").and_then(Value::as_str) == Some("changed_since")
            }
            _ => false,
        }
    }

    /// The folder a `parent_trashed` refusal names, when it names one.
    ///
    /// A client cannot infer this. The destination it sent may not be the one
    /// its operation was planned with — a folder create re-resolves its parent
    /// at the moment it runs — so the only trustworthy answer is the server's.
    /// A refusal without a folder id is not evidence about any folder.
    pub fn parent_trashed_folder_id(&self) -> Option<i64> {
        if !self.parent_trashed() {
            return None;
        }
        match self {
            ProtoError::Api { data, .. } => data
                .get("folder_id")
                .and_then(Value::as_i64)
                .filter(|id| *id > 0),
            _ => None,
        }
    }
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct Credentials {
    pub public_key: String,
    pub secret_key: String,
}

/// An idempotency key as it goes on the wire.
///
/// A header value holds only printable ASCII, spaces and tabs, and the HTTP
/// library refuses any other before the request leaves this computer. A key is
/// made of ids and never holds a file's name, which the server must not read
/// for a sealed file. A journal can still hold a move keyed on a name in
/// another script, a request that could never be sent, tried again every 15
/// minutes for as long as the client ran (soak run 6858). Such a key
/// goes out as the hash of itself: the same key is the same hash on every
/// retry, which is all the server asks of one (it keeps only a hash of it
/// too). A key the library takes goes out as it is, so a retry of a request
/// the server already holds is still recognized as that request.
pub fn wire_key(key: &str) -> std::borrow::Cow<'_, str> {
    if key.bytes().all(|b| matches!(b, b' ' | b'\t' | 0x21..=0x7E)) {
        return std::borrow::Cow::Borrowed(key);
    }
    let digest = Sha256::digest(key.as_bytes());
    let hex: String = digest.iter().map(|b| format!("{b:02x}")).collect();
    std::borrow::Cow::Owned(format!("jd-sha256-{hex}"))
}

pub struct Client {
    base_url: String,
    /// Small API calls, over connections kept for the next call. ureq clears a
    /// connection's timeouts when it keeps one and does not restore them when
    /// it reuses it, so a reply that never comes on a reused connection would
    /// be waited for without limit. Each call here carries its own deadline,
    /// which ureq does apply to a reused connection's reads.
    agent: ureq::Agent,
    /// File bytes, which may take any time as long as they keep moving, so they
    /// cannot carry a deadline. They rely on the silence limit, which holds only
    /// on a new connection, so each transfer opens its own.
    transfer_agent: ureq::Agent,
    /// The most one small API call may take from start to finish.
    answer_limit: std::time::Duration,
    /// The same for completing an upload, where the server does its byte work
    /// on the whole file before it answers.
    completion_limit: std::time::Duration,
    creds: Option<Credentials>,
}

/// How long a connection may sit silent before the client stops waiting on it.
///
/// This is an idle timeout, not a deadline: every byte that arrives resets it,
/// so a large transfer over a slow link is never cut off, and only a connection
/// that has genuinely stopped talking is abandoned. A deadline would do the
/// opposite — kill the honest slow transfer and still wait out the dead one.
///
/// It matters more than it looks. When traffic is dropped rather than refused
/// — a laptop leaving wifi, a NAT forgetting a mapping — the socket stays open
/// and the reply simply never comes. Without this, a worker waits for it
/// forever; with only three transfer workers, one such partition takes the
/// whole executor down and the daemon keeps running while syncing nothing.
pub const SILENCE_LIMIT: std::time::Duration = std::time::Duration::from_secs(60);

/// The most one small API call may take from start to finish, on a client with
/// the standard silence limit: the longest an unanswered call can hold up a
/// stop. Twice the silence limit, so a slow answer that keeps talking still fits.
pub const ANSWER_LIMIT: std::time::Duration = std::time::Duration::from_secs(120);

impl Client {
    /// `base_url` like `https://dev.getjoinery.com` (scheme + host, no path).
    pub fn new(base_url: &str) -> Client {
        Client::with_silence_limit(base_url, SILENCE_LIMIT)
    }

    /// As `new`, with the silence limit chosen by the caller. Tests use a short
    /// one so they can watch the client give up without waiting a real minute.
    pub fn with_silence_limit(base_url: &str, silence_limit: std::time::Duration) -> Client {
        // No redirect is followed (S102): ureq follows five to any host by
        // default and keeps every header but three, the device key's among
        // them. A 3xx then comes back as an answer, and `envelope()` and
        // `download_range_to()` turn it into `Redirected`.
        let builder = || {
            ureq::AgentBuilder::new()
                .redirects(0)
                .timeout_connect(std::time::Duration::from_secs(15))
                .timeout_read(silence_limit)
                .timeout_write(silence_limit)
        };
        Client {
            base_url: base_url.trim_end_matches('/').to_string(),
            agent: builder().build(),
            transfer_agent: builder().max_idle_connections(0).build(),
            answer_limit: silence_limit * 2,
            completion_limit: silence_limit * 30,
            creds: None,
        }
    }

    pub fn with_credentials(base_url: &str, creds: Credentials) -> Client {
        let mut c = Client::new(base_url);
        c.creds = Some(creds);
        c
    }

    pub fn credentials(&self) -> Option<&Credentials> {
        self.creds.as_ref()
    }

    pub fn base_url(&self) -> &str {
        &self.base_url
    }

    fn api_url(&self, path: &str) -> String {
        format!("{}/api/v1/{}", self.base_url, path)
    }

    fn request(&self, method: &str, path: &str, authed: bool) -> Result<ureq::Request> {
        Ok(self
            .request_on(&self.agent, method, path, authed)?
            .timeout(self.answer_limit))
    }

    fn request_on(
        &self,
        agent: &ureq::Agent,
        method: &str,
        path: &str,
        authed: bool,
    ) -> Result<ureq::Request> {
        // Hyphen-form header names throughout: Apache→FPM stacks silently drop
        // header names containing underscores, and the server normalizes both
        // spellings to one namespace (api/apiv1.php header normalization).
        let mut req = agent
            .request(method, &self.api_url(path))
            .set("client-app", CLIENT_APP)
            .set("client-version", CLIENT_VERSION);
        if authed {
            let creds = self.creds.as_ref().ok_or(ProtoError::NoCredentials)?;
            req = req
                .set("public-key", &creds.public_key)
                .set("secret-key", &creds.secret_key);
        }
        Ok(req)
    }

    /// A redirect answer as the error it is, or `None` for any other.
    fn redirected(resp: &ureq::Response) -> Option<ProtoError> {
        // The address is the server's to choose, and it goes into the log: at
        // most 200 characters of it.
        (300..400).contains(&resp.status()).then(|| ProtoError::Redirected {
            status: resp.status(),
            location: resp.header("location").unwrap_or("no address").chars().take(200).collect(),
        })
    }

    /// Unwrap a ureq outcome into the success envelope's `data`.
    fn envelope(outcome: std::result::Result<ureq::Response, ureq::Error>) -> Result<Value> {
        match outcome {
            Ok(resp) => {
                if let Some(e) = Self::redirected(&resp) {
                    return Err(e);
                }
                let body: Value = resp
                    .into_json()
                    .map_err(|e| ProtoError::Contract(format!("success body is not JSON: {e}")))?;
                match body.get("data") {
                    Some(d) => Ok(d.clone()),
                    None => Err(ProtoError::Contract(
                        "success envelope missing `data`".into(),
                    )),
                }
            }
            Err(ureq::Error::Status(status, resp)) => {
                let body: Value = resp.into_json().unwrap_or(Value::Null);
                Err(ProtoError::Api {
                    status,
                    errortype: body
                        .get("errortype")
                        .and_then(Value::as_str)
                        .unwrap_or("(no errortype)")
                        .to_string(),
                    message: body
                        .get("error")
                        .and_then(Value::as_str)
                        .unwrap_or(NO_ERROR_MESSAGE)
                        .to_string(),
                    data: body.get("data").cloned().unwrap_or(Value::Null),
                })
            }
            Err(e) => Err(ProtoError::Transport(e.to_string())),
        }
    }

    // ---- auth ---------------------------------------------------------------

    /// `POST /auth/login` — mints the per-device session key and installs it
    /// on this client. Returns the full login `data` (key pair, expiry, user
    /// summary). The secret is only ever returned here; store it in the OS
    /// keychain (the daemon) or the 0600 config file (plumbing CLI).
    pub fn login(&mut self, email: &str, password: &str, device_label: &str) -> Result<Value> {
        let data = Self::envelope(self.request("POST", "auth/login", false)?.send_json(json!({
            "email": email,
            "password": password,
            "device_label": device_label,
        })))?;
        let public_key = data.get("public_key").and_then(Value::as_str);
        let secret_key = data.get("secret_key").and_then(Value::as_str);
        match (public_key, secret_key) {
            (Some(p), Some(s)) => {
                self.creds = Some(Credentials {
                    public_key: p.to_string(),
                    secret_key: s.to_string(),
                });
                Ok(data)
            }
            _ => Err(ProtoError::Contract("login data missing key pair".into())),
        }
    }

    /// `POST /auth/device_link` — start the browser ceremony.
    ///
    /// The device asks for a link, the *user's browser* approves it, and only
    /// then does a credential exist. That order is the whole point: it works for
    /// an account with no password at all, it can demand a step-up the way a
    /// terminal never could, and it is where the vault key can be unlocked and
    /// sealed to this device — none of which a password prompt in a CLI can do.
    ///
    /// `device_pubkey` is this device's X25519 public key, standard base64 of
    /// the raw 32 bytes. It is what an enabled vault key comes back sealed to,
    /// so it has to exist before the ceremony starts rather than after.
    pub fn device_link_begin(
        &self,
        device_name: &str,
        platform: &str,
        device_pubkey: &str,
    ) -> Result<Value> {
        Self::envelope(
            self.request("POST", "auth/device_link", false)?
                .send_json(json!({
                    "device_name": device_name,
                    "platform": platform,
                    "device_pubkey": device_pubkey,
                })),
        )
    }

    /// `POST /auth/device_link/{poll_token}` — wait for the user to approve.
    ///
    /// The credential is delivered on the **first successful poll after
    /// approval and never again** — the server scrubs it immediately. So a
    /// caller that receives `approved` has one chance to store what it was
    /// given, and losing it means starting the ceremony over rather than asking
    /// again.
    pub fn device_link_poll(&self, poll_token: &str) -> Result<Value> {
        Self::envelope(
            self.request("POST", &format!("auth/device_link/{poll_token}"), false)?
                .call(),
        )
    }

    /// Install a credential obtained by some route other than `login`.
    pub fn set_credentials(&mut self, creds: Credentials) {
        self.creds = Some(creds);
    }

    /// `GET /auth/session` — who am I / key expiry probe.
    pub fn session(&self) -> Result<Value> {
        Self::envelope(self.request("GET", "auth/session", true)?.call())
    }

    /// `POST /auth/logout` — revoke this device's session key.
    pub fn logout(&mut self) -> Result<Value> {
        let out = Self::envelope(
            self.request("POST", "auth/logout", true)?
                .send_json(json!({})),
        );
        if out.is_ok() {
            self.creds = None;
        }
        out
    }

    // ---- actions ------------------------------------------------------------

    /// `POST /action/{name}` with a JSON body; resolves to the envelope `data`.
    pub fn action(&self, name: &str, body: Value) -> Result<Value> {
        Self::envelope(
            self.request("POST", &format!("action/{name}"), true)?
                .send_json(body),
        )
    }

    /// Same, carrying an `Idempotency-Key` (client convention: every mutating
    /// action; fresh key per logical operation, reused only for its retries).
    pub fn action_idempotent(&self, name: &str, body: Value, key: &str) -> Result<Value> {
        Self::envelope(
            self.request("POST", &format!("action/{name}"), true)?
                .set("Idempotency-Key", &wire_key(key))
                .send_json(body),
        )
    }

    /// A fresh idempotency key (32 hex chars).
    pub fn new_idempotency_key() -> String {
        let mut raw = [0u8; 16];
        OsRng.fill_bytes(&mut raw);
        raw.iter().map(|b| format!("{b:02x}")).collect()
    }

    // ---- upload (resumable, sequential chunks) ------------------------------

    /// `PUT /drive_upload/{token}` — one raw chunk. Returns the server's new
    /// `(received_bytes, expected_bytes)`. A 409 (offset mismatch) surfaces as
    /// `ProtoError::Api`; read the resume offset via `chunk_resync_offset()`.
    pub fn upload_chunk(
        &self,
        token: &str,
        start: u64,
        total: u64,
        bytes: &[u8],
    ) -> Result<(u64, u64)> {
        let end = start + bytes.len() as u64 - 1;
        let data = Self::envelope(
            self.request_on(&self.transfer_agent, "PUT", &format!("drive_upload/{token}"), true)?
                .set("Content-Range", &format!("bytes {start}-{end}/{total}"))
                .set("Content-Type", "application/octet-stream")
                .send_bytes(bytes),
        )?;
        Self::progress_pair(&data)
    }

    /// `GET /drive_upload/{token}` — `(received_bytes, expected_bytes)`.
    pub fn upload_status(&self, token: &str) -> Result<(u64, u64)> {
        let data = Self::envelope(
            self.request("GET", &format!("drive_upload/{token}"), true)?
                .call(),
        )?;
        Self::progress_pair(&data)
    }

    fn progress_pair(data: &Value) -> Result<(u64, u64)> {
        match (
            data.get("received_bytes").and_then(Value::as_u64),
            data.get("expected_bytes").and_then(Value::as_u64),
        ) {
            (Some(r), Some(e)) => Ok((r, e)),
            _ => Err(ProtoError::Contract(
                "upload progress missing byte counts".into(),
            )),
        }
    }

    /// The whole upload protocol: `drive_upload_init` → sequential chunk PUTs
    /// (realigning on 409) → idempotent `drive_upload_complete`. The reader
    /// must yield exactly `params.size_bytes` bytes and supports seeking for
    /// resume. Returns the completed file export (`deduped` short-circuits
    /// without moving bytes).
    pub fn upload_from_reader<R: Read + Seek>(
        &self,
        params: &UploadParams,
        mut reader: R,
    ) -> Result<UploadOutcome> {
        let init = self.action("drive_upload_init", params.init_body())?;

        if init.get("deduped").and_then(Value::as_bool) == Some(true) {
            let file = init
                .get("file")
                .cloned()
                .ok_or_else(|| ProtoError::Contract("dedup response missing file".into()))?;
            return Ok(UploadOutcome {
                deduped: true,
                file,
            });
        }

        let token = init
            .get("upload_token")
            .and_then(Value::as_str)
            .ok_or_else(|| ProtoError::Contract("init response missing upload_token".into()))?
            .to_string();
        let chunk_bytes = init
            .get("chunk_bytes")
            .and_then(Value::as_u64)
            .filter(|&n| n > 0)
            .ok_or_else(|| ProtoError::Contract("init response missing chunk_bytes".into()))?
            as usize;

        let total = params.size_bytes;
        let mut offset: u64 = 0;
        let mut resyncs_at_offset = 0u32;
        let mut buf = vec![0u8; chunk_bytes];
        while offset < total {
            let want = std::cmp::min(chunk_bytes as u64, total - offset) as usize;
            reader.seek(SeekFrom::Start(offset))?;
            reader.read_exact(&mut buf[..want])?;
            match self.upload_chunk(&token, offset, total, &buf[..want]) {
                Ok((received, _expected)) => {
                    offset = received;
                    resyncs_at_offset = 0;
                }
                Err(e) => match e.chunk_resync_offset() {
                    // realign to the server's truth; a server that keeps
                    // reporting the same offset is not making progress
                    Some(server_offset) => {
                        if server_offset == offset {
                            resyncs_at_offset += 1;
                            if resyncs_at_offset > 3 {
                                return Err(ProtoError::Contract(
                                    "chunk upload loops at one offset without progress".into(),
                                ));
                            }
                        } else {
                            resyncs_at_offset = 0;
                        }
                        offset = server_offset;
                    }
                    None => return Err(e),
                },
            }
        }

        // Scoped to this attempt, because that is what it is. A retry cannot
        // resume an upload — it starts again at init and is issued a fresh
        // token — so the completion it sends names a different upload and is a
        // genuinely different request. A key outliving the token would arrive
        // attached to a request it no longer describes, and the platform
        // refuses that ahead of every other branch, including the takeover of
        // an abandoned original: it fails the same way forever.
        //
        // What stops a lost completion answer from producing a second copy is
        // dedup at init, not this key. The retry offers the same content hash
        // and the server short-circuits to the file it already has.
        let complete_key = match &params.idempotency_key {
            Some(key) => format!("{key}-complete-{token}"),
            None => Self::new_idempotency_key(),
        };
        let complete = Self::envelope(
            self.request("POST", "action/drive_upload_complete", true)?
                .timeout(self.completion_limit)
                .set("Idempotency-Key", &wire_key(&complete_key))
                .send_json(params.complete_body(&token)),
        )?;
        let file = complete
            .get("file")
            .cloned()
            .ok_or_else(|| ProtoError::Contract("complete response missing file".into()))?;
        Ok(UploadOutcome {
            deduped: false,
            file,
        })
    }

    // ---- download -----------------------------------------------------------

    /// Stream a signed `download_url` (from a file export) into `out`.
    /// Returns bytes written.
    pub fn download_to<W: Write>(&self, download_url: &str, out: &mut W) -> Result<u64> {
        self.download_range_to(download_url, 0, out)
    }

    /// The same, resuming at byte `from` (`docs/file_signed_urls.md` range
    /// contract).
    ///
    /// A server that answers 200 to a range request has ignored it and is
    /// sending the file from the beginning. Writing that into a partial spool
    /// would corrupt it silently, so the mismatch is refused rather than
    /// accommodated: the caller restarts the download from zero, which costs
    /// bandwidth and nothing else.
    pub fn download_range_to<W: Write + ?Sized>(
        &self,
        download_url: &str,
        from: u64,
        out: &mut W,
    ) -> Result<u64> {
        let url = if download_url.starts_with("http://") || download_url.starts_with("https://") {
            download_url.to_string()
        } else {
            format!("{}{}", self.base_url, download_url)
        };
        let mut req = self.transfer_agent.request("GET", &url);
        if from > 0 {
            req = req.set("Range", &format!("bytes={from}-"));
        }
        let resp = match req.call() {
            Ok(r) => r,
            Err(ureq::Error::Status(status, _)) => {
                return Err(ProtoError::Api {
                    status,
                    errortype: "DownloadError".into(),
                    message: format!("signed URL answered {status}"),
                    data: Value::Null,
                })
            }
            Err(e) => return Err(ProtoError::Transport(e.to_string())),
        };
        // Before a byte is written: from 0, the redirect's own page would
        // otherwise land in the file.
        if let Some(e) = Self::redirected(&resp) {
            return Err(e);
        }
        if from > 0 && resp.status() != 206 {
            return Err(ProtoError::Contract(format!(
                "resume from {from} was answered {} — the range was ignored",
                resp.status()
            )));
        }
        let mut reader = resp.into_reader();
        let written = std::io::copy(&mut reader, out)?;
        Ok(written)
    }
}

#[derive(Debug, Clone)]
pub struct UploadParams {
    pub name: String,
    /// Destination folder (None = drive root).
    pub folder_id: Option<i64>,
    /// Set to upload a new VERSION of an existing file.
    pub file_id: Option<i64>,
    pub size_bytes: u64,
    /// Lowercase hex sha256 of the exact bytes being uploaded (enables the
    /// possessed-hash dedup short-circuit).
    pub sha256: String,
    pub mime_type: Option<String>,
    /// The key the completion call carries.
    ///
    /// Supply one that outlives the process — written down before the upload
    /// starts — and a retry after a lost completion answer is recognized rather
    /// than performed again. Without it the retry creates a second file, which
    /// is the one upload failure the user actually notices. `None` generates a
    /// fresh key, which is only safe for a one-shot caller that will not retry.
    pub idempotency_key: Option<String>,
    /// For an encrypted upload: the `{name, mime, size, cid, …}` blob under the
    /// file key. The server stores it and never opens it — this is the only
    /// place the file's real name exists once it leaves the device.
    pub encrypted_metadata: Option<String>,
    /// For a NEW encrypted file: the file key sealed to each reader's vault
    /// public key, by user id. The destination's owner must be present, or the
    /// server refuses — a vault file its own owner can never read must not be
    /// creatable.
    ///
    /// Left empty for a new **version**, where the server refuses a key payload
    /// outright: versions reuse the existing key, so a fresh one would strand
    /// the new content behind grants that wrap the old one.
    pub wrapped_file_keys: Vec<(i64, String)>,
    /// The content's modification time, ISO-8601 UTC.
    ///
    /// Never sent for an encrypted upload — a plaintext timestamp on an
    /// encrypted file would tell the server when somebody last worked on it,
    /// and the server refuses one. It rides inside the metadata blob instead.
    pub modified_time: Option<String>,
    /// For a new VERSION: the head content it was based on — the hash the
    /// server gave for the head this device last agreed (ciphertext, for an
    /// encrypted file). A head holding anything else refuses `head_moved`, so
    /// two saves of one file in one window meet as a conflict rather than the
    /// later arrival silently burying the earlier (`docs/drive.md`).
    pub base_sha256: Option<String>,
    /// For a new version of an encrypted file: the hash of the metadata blob
    /// the new one was sealed from. The new blob carries the name this device
    /// last agreed, so one rewritten since by a rename refuses `moved_since`
    /// rather than putting the old name back.
    pub base_metadata_sha256: Option<String>,
}

impl UploadParams {
    /// The `drive_upload_init` body these params describe.
    ///
    /// Built here rather than at each call site because there are two callers —
    /// the real client and the simulator's network — and a wire format with two
    /// authors has two versions of itself the moment one of them is edited. The
    /// simulator would then be testing a protocol nothing speaks.
    pub fn init_body(&self) -> Value {
        let mut body = json!({
            "name": self.name,
            "size_bytes": self.size_bytes,
            "sha256": self.sha256,
        });
        if let Some(folder_id) = self.folder_id {
            body["folder_id"] = json!(folder_id);
        }
        if let Some(file_id) = self.file_id {
            body["file_id"] = json!(file_id);
        }
        if let Some(mime) = &self.mime_type {
            body["mime_type"] = json!(mime);
        }
        if let Some(modified) = &self.modified_time {
            body["modified_time"] = json!(modified);
        }
        self.add_bases(&mut body);
        body
    }

    /// The bases go to both calls: init asks before a byte is sent, and
    /// completion is where the server's answer counts.
    fn add_bases(&self, body: &mut Value) {
        if let Some(base) = &self.base_sha256 {
            body["base_sha256"] = json!(base);
        }
        if let Some(base) = &self.base_metadata_sha256 {
            body["base_metadata_sha256"] = json!(base);
        }
    }

    /// The `drive_upload_complete` body, carrying whatever encryption payloads
    /// this upload has. Absent fields mean absent, not empty: a plaintext upload
    /// sends neither, and the server refuses either one on that path.
    pub fn complete_body(&self, upload_token: &str) -> Value {
        let mut body = json!({ "upload_token": upload_token });
        if let Some(blob) = &self.encrypted_metadata {
            body["encrypted_metadata"] = json!(blob);
        }
        if !self.wrapped_file_keys.is_empty() {
            // A JSON object keyed by user id, which is what the server reads.
            let mut keys = serde_json::Map::new();
            for (user_id, wrapped) in &self.wrapped_file_keys {
                keys.insert(user_id.to_string(), json!(wrapped));
            }
            body["wrapped_file_keys"] = Value::Object(keys);
        }
        self.add_bases(&mut body);
        body
    }

    /// A plaintext upload with nothing encryption-related set.
    pub fn plain(name: String, folder_id: Option<i64>, size_bytes: u64, sha256: String) -> Self {
        UploadParams {
            name,
            folder_id,
            file_id: None,
            size_bytes,
            sha256,
            mime_type: None,
            idempotency_key: None,
            encrypted_metadata: None,
            wrapped_file_keys: Vec::new(),
            modified_time: None,
            base_sha256: None,
            base_metadata_sha256: None,
        }
    }
}

#[derive(Debug)]
pub struct UploadOutcome {
    pub deduped: bool,
    /// The file export (`DriveHelper::file_export` shape).
    pub file: Value,
}

/// Hash a reader's full contents to lowercase-hex sha256, returning
/// `(sha256, size_bytes)`.
pub fn sha256_reader<R: Read>(mut reader: R) -> std::io::Result<(String, u64)> {
    let mut hasher = Sha256::new();
    let mut buf = [0u8; 65536];
    let mut total: u64 = 0;
    loop {
        let n = reader.read(&mut buf)?;
        if n == 0 {
            break;
        }
        hasher.update(&buf[..n]);
        total += n as u64;
    }
    let digest = hasher.finalize();
    Ok((digest.iter().map(|b| format!("{b:02x}")).collect(), total))
}
