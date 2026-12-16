//! The site's API, as this app speaks it.
//!
//! Two halves. Pairing happens before there is a credential: a device-link
//! ceremony opened for the app purpose `ai_host` (`POST /api/v1/auth/device_link`),
//! approved by an admin on the site's Your Computers page, and collected once
//! from the poll. After that every call is a `joinery_ai/ai_host_*` action
//! carrying the app password in `X-Joinery-App-Secret`.
//!
//! A refused credential (401/403), or an answer saying the computer is no
//! longer paired, is `SiteError::Unpaired`: the app forgets the credential and
//! offers to pair again.

use serde_json::{json, Value};
use std::time::Duration;

pub const PURPOSE: &str = "ai_host";

#[derive(Debug)]
pub enum SiteError {
    /// The credential is refused or the computer was removed.
    Unpaired(String),
    /// The site answered with an error.
    Refused(u16, String),
    /// The site could not be reached.
    Network(String),
}

impl std::fmt::Display for SiteError {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        match self {
            SiteError::Unpaired(m) => write!(f, "no longer paired: {m}"),
            SiteError::Refused(c, m) => write!(f, "the site refused ({c}): {m}"),
            SiteError::Network(m) => write!(f, "the site could not be reached: {m}"),
        }
    }
}

pub type SiteResult<T> = Result<T, SiteError>;

/// What opening a ceremony answers.
#[derive(Debug, Clone)]
pub struct LinkStart {
    pub code: String,
    pub poll_token: String,
    pub verify_url: String,
    pub poll_after: u64,
}

#[derive(Debug, Clone, PartialEq)]
pub enum LinkPoll {
    Pending,
    Approved { password: String },
    Denied,
    /// Expired, claimed or unknown: start again.
    Gone(String),
}

pub struct Site {
    base: String,
    agent: ureq::Agent,
    /// For a check-in that asks for no work: short, so a site that does not
    /// answer costs the others little.
    quick: ureq::Agent,
    secret: Option<String>,
}

impl Site {
    /// `base` is the site's address, e.g. `https://example.com`.
    pub fn new(base: &str, secret: Option<String>) -> Site {
        Site {
            base: normalize_base(base),
            agent: ureq::AgentBuilder::new()
                .timeout_connect(Duration::from_secs(10))
                .timeout_read(Duration::from_secs(30))
                .timeout_write(Duration::from_secs(30))
                .user_agent(concat!("JoineryLocalAI/", env!("CARGO_PKG_VERSION")))
                .build(),
            quick: ureq::AgentBuilder::new()
                .timeout_connect(Duration::from_secs(5))
                .timeout_read(Duration::from_secs(10))
                .timeout_write(Duration::from_secs(10))
                .user_agent(concat!("JoineryLocalAI/", env!("CARGO_PKG_VERSION")))
                .build(),
            secret,
        }
    }

    pub fn base(&self) -> &str {
        &self.base
    }

    pub fn set_secret(&mut self, secret: Option<String>) {
        self.secret = secret;
    }

    pub fn has_secret(&self) -> bool {
        self.secret.is_some()
    }

    /// Open a pairing ceremony for this computer.
    pub fn begin_link(&self, device_name: &str, platform: &str) -> SiteResult<LinkStart> {
        let body = json!({"device_name": device_name, "platform": platform, "purpose": PURPOSE});
        let v = self.call_plain(&format!("{}/api/v1/auth/device_link", self.base), &body)?;
        let d = &v["data"];
        let s = |k: &str| d[k].as_str().unwrap_or_default().to_string();
        if s("link_code").is_empty() || s("poll_token").is_empty() {
            return Err(SiteError::Refused(200, "the site did not open a pairing".into()));
        }
        Ok(LinkStart {
            code: s("link_code"),
            poll_token: s("poll_token"),
            verify_url: s("verify_url"),
            poll_after: d["poll_after"].as_u64().unwrap_or(3).clamp(1, 30),
        })
    }

    /// Ask how the ceremony went.
    pub fn poll_link(&self, poll_token: &str) -> SiteResult<LinkPoll> {
        if !poll_token.chars().all(|c| c.is_ascii_hexdigit()) {
            return Ok(LinkPoll::Gone("not a poll token".into()));
        }
        let url = format!("{}/api/v1/auth/device_link/{}", self.base, poll_token);
        match self.call_plain(&url, &json!({})) {
            Ok(v) => {
                let d = &v["data"];
                Ok(match d["status"].as_str().unwrap_or_default() {
                    "approved" => match d["app_password"].as_str() {
                        Some(p) if !p.is_empty() => LinkPoll::Approved { password: p.to_string() },
                        _ => LinkPoll::Gone("approved, but no credential was handed over".into()),
                    },
                    "denied" => LinkPoll::Denied,
                    _ => LinkPoll::Pending,
                })
            }
            Err(SiteError::Refused(code, m)) if code == 404 || code == 409 => Ok(LinkPoll::Gone(m)),
            Err(e) => Err(e),
        }
    }

    /// Call one of the computer actions (`joinery_ai/{name}`) and return its `data`.
    pub fn action(&self, name: &str, body: &Value) -> SiteResult<Value> {
        self.call_action(&self.agent, name, body)
    }

    /// The same, giving up sooner. Never for a call that can be handed a job:
    /// an answer given up on is a job the site believes this computer has.
    pub fn quick_action(&self, name: &str, body: &Value) -> SiteResult<Value> {
        self.call_action(&self.quick, name, body)
    }

    fn call_action(&self, agent: &ureq::Agent, name: &str, body: &Value) -> SiteResult<Value> {
        let secret = self
            .secret
            .as_deref()
            .ok_or_else(|| SiteError::Unpaired("no credential".into()))?;
        let url = format!("{}/api/v1/action/joinery_ai/{}", self.base, name);
        let res = agent
            .post(&url)
            .set("X-Joinery-App-Secret", secret)
            .set("Accept", "application/json")
            .send_json(body.clone());
        let v = read(res)?;
        Ok(v["data"].clone())
    }

    fn call_plain(&self, url: &str, body: &Value) -> SiteResult<Value> {
        read(self.agent.post(url).set("Accept", "application/json").send_json(body.clone()))
    }
}

fn read(res: Result<ureq::Response, ureq::Error>) -> SiteResult<Value> {
    match res {
        Ok(r) => r
            .into_json::<Value>()
            .map_err(|e| SiteError::Network(format!("unreadable answer: {e}"))),
        Err(ureq::Error::Status(code, r)) => {
            let v: Value = r.into_json().unwrap_or(Value::Null);
            let msg = v["error"].as_str().unwrap_or("no reason given").to_string();
            if code == 401 || code == 403 || v["data"]["unpaired"].as_bool() == Some(true) {
                Err(SiteError::Unpaired(msg))
            } else {
                Err(SiteError::Refused(code, msg))
            }
        }
        Err(e) => Err(SiteError::Network(e.to_string())),
    }
}

/// `example.com` → `https://example.com`; trailing slashes and paths dropped.
///
/// The credential and every prompt travel to this address, so it is always
/// `https`: an address typed with `http://` is read as `https://`. The one
/// exception is this computer's own loopback address (development and tests),
/// which never leaves the machine.
pub fn normalize_base(input: &str) -> String {
    let t = input.trim().trim_end_matches('/');
    let with_scheme = if t.starts_with("http://") || t.starts_with("https://") {
        t.to_string()
    } else {
        format!("https://{t}")
    };
    // Keep scheme://host[:port] only.
    let after = with_scheme.find("://").map(|i| i + 3).unwrap_or(0);
    let origin = match with_scheme[after..].find('/') {
        Some(slash) => with_scheme[..after + slash].to_string(),
        None => with_scheme,
    };
    match origin.strip_prefix("http://") {
        Some(rest) if !is_loopback(rest) => format!("https://{rest}"),
        _ => origin,
    }
}

/// Is `host[:port]` this computer itself? Anything with a user part is not.
fn is_loopback(host_port: &str) -> bool {
    if host_port.contains('@') {
        return false;
    }
    let host = match host_port.strip_prefix('[') {
        Some(v6) => v6.split(']').next().unwrap_or(""),
        None => host_port.split(':').next().unwrap_or(""),
    };
    host.eq_ignore_ascii_case("localhost") || host == "::1" || host == "127.0.0.1"
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_site_address_is_reduced_to_its_origin() {
        assert_eq!(normalize_base("example.com"), "https://example.com");
        assert_eq!(normalize_base(" https://example.com/admin/joinery_ai/ "), "https://example.com");
        assert_eq!(normalize_base("http://127.0.0.1:8080/x"), "http://127.0.0.1:8080");
    }

    #[test]
    fn a_site_is_never_reached_without_encryption() {
        assert_eq!(normalize_base("http://example.com"), "https://example.com");
        assert_eq!(normalize_base("http://example.com:8080/x"), "https://example.com:8080");
        assert_eq!(normalize_base("http://127.0.0.1.example.com"), "https://127.0.0.1.example.com");
        assert_eq!(normalize_base("http://localhost@example.com"), "https://localhost@example.com");
        // This computer's own address stays as typed.
        assert_eq!(normalize_base("http://localhost:8080"), "http://localhost:8080");
        assert_eq!(normalize_base("http://[::1]:8080/x"), "http://[::1]:8080");
    }
}
