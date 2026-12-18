//! The encrypted lane's second factor.
//!
//! The server holds an account with an encrypted vault until it has a second
//! way to sign in (a passkey or an authenticator app): every call but signing
//! in and enrolling is refused with `AccountHold`. The rig's accounts are the
//! encrypted lane's, so each is given an authenticator, and every rig process
//! that signs in with the password sends that authenticator's current code,
//! the way a person types it on the website's sign-in.
//!
//! Like the vault key (`vault.rs`), the authenticator's secret is **derived**
//! from the account's address and password, so provisioning, the approver and
//! the verifier all arrive at it without it being written down;
//! `soak_account_setup.php` enrolls the same secret, handed to it by
//! `jd-soak totp-secret`. Right for the rig's machine-generated password and
//! synthetic accounts; wrong for anything a person typed.
//!
//! The codes are RFC 6238's: HMAC-SHA1 over the 30-second step, six digits,
//! as the server's authenticator check reads them. SHA-1 and HMAC are written
//! out here rather than taken as a crate: this is the only place the rig needs
//! them, and RFC 6238's own test values pin them below.

use std::time::{Duration, SystemTime, UNIX_EPOCH};

use hkdf::Hkdf;
use jd_proto::{Client, Credentials};
use serde_json::{json, Value};
use sha2::Sha256;

/// What makes this derivation the rig's authenticator and nothing else. A
/// change here is a new secret for every account, so it is versioned rather
/// than edited.
const INFO: &[u8] = b"jd-soak authenticator v1";

/// The length of a step, in seconds.
const STEP: u64 = 30;

/// The account's authenticator secret: 20 bytes, the length authenticator apps
/// use. The address is the salt, so two accounts sharing the rig's one
/// password hold different secrets.
pub fn secret(account: &str, password: &str) -> [u8; 20] {
    let mut out = [0u8; 20];
    Hkdf::<Sha256>::new(Some(account.trim().to_lowercase().as_bytes()), password.as_bytes())
        .expand(INFO, &mut out)
        .expect("20 bytes is a valid HKDF-SHA256 length");
    out
}

/// The secret as an authenticator app is given it: RFC 4648 base32, no padding.
pub fn base32(bytes: &[u8]) -> String {
    const ALPHABET: &[u8; 32] = b"ABCDEFGHIJKLMNOPQRSTUVWXYZ234567";
    let mut out = String::new();
    let (mut buffer, mut bits) = (0u32, 0u32);
    for &b in bytes {
        buffer = (buffer << 8) | u32::from(b);
        bits += 8;
        while bits >= 5 {
            bits -= 5;
            out.push(ALPHABET[((buffer >> bits) & 31) as usize] as char);
        }
    }
    if bits > 0 {
        out.push(ALPHABET[((buffer << (5 - bits)) & 31) as usize] as char);
    }
    out
}

/// The code for one step, `digits` long.
pub fn code_at_step(secret: &[u8], step: u64, digits: u32) -> String {
    let mac = hmac_sha1(secret, &step.to_be_bytes());
    let offset = (mac[19] & 0x0f) as usize;
    let binary = (u32::from(mac[offset] & 0x7f) << 24)
        | (u32::from(mac[offset + 1]) << 16)
        | (u32::from(mac[offset + 2]) << 8)
        | u32::from(mac[offset + 3]);
    format!("{:0width$}", binary % 10u32.pow(digits), width = digits as usize)
}

fn now_step() -> u64 {
    SystemTime::now()
        .duration_since(UNIX_EPOCH)
        .map(|d| d.as_secs() / STEP)
        .unwrap_or(0)
}

/// Sign `client` in as `email`, sending the authenticator's current code.
///
/// The server takes each step's code once: a second sign-in inside the same
/// 30 seconds is refused as `second_factor_used`, so that one waits for the
/// next step and tries again; a network failure or a 502/503/504 is tried
/// again after ten seconds; four tries in all. Any other refusal is returned.
/// The key pair the server mints is installed on `client`, as
/// `Client::login` does; the login `data` is returned.
pub fn login(
    client: &mut Client,
    server: &str,
    email: &str,
    password: &str,
    device_label: &str,
) -> Result<Value, String> {
    let key = secret(email, password);
    let url = format!("{}/api/v1/auth/login", server.trim_end_matches('/'));
    let agent = ureq::AgentBuilder::new()
        .timeout_connect(Duration::from_secs(15))
        .timeout_read(jd_proto::SILENCE_LIMIT)
        .max_idle_connections(0)
        .build();
    let mut last = String::new();
    for attempt in 1..=4 {
        let body = json!({
            "email": email,
            "password": password,
            "device_label": device_label,
            "totp_code": code_at_step(&key, now_step(), 6),
        });
        let answer = match agent.post(&url).send_json(body) {
            Ok(r) => r.into_json::<Value>().map_err(|e| format!("auth/login: {e}"))?,
            // A network failure, or the web server saying the site is not
            // answering, is tried again after ten seconds within the same
            // count, and said on stderr so the run log keeps the count; a
            // refusal below is not.
            Err(ureq::Error::Status(code @ 502..=504, _)) => {
                last = format!("the web server answered {code}");
                if attempt < 4 {
                    eprintln!("{device_label}: sign-in got {code}; trying again in 10 s");
                    std::thread::sleep(Duration::from_secs(10));
                }
                continue;
            }
            Err(ureq::Error::Status(_, r)) => r.into_json::<Value>().unwrap_or(Value::Null),
            Err(e) => {
                last = e.to_string();
                if attempt < 4 {
                    eprintln!("{device_label}: sign-in failed ({last}); trying again in 10 s");
                    std::thread::sleep(Duration::from_secs(10));
                }
                continue;
            }
        };
        let data = answer.get("data").cloned().unwrap_or(Value::Null);
        let public_key = data.get("public_key").and_then(Value::as_str);
        let secret_key = data.get("secret_key").and_then(Value::as_str);
        if let (Some(p), Some(s)) = (public_key, secret_key) {
            client.set_credentials(Credentials {
                public_key: p.to_string(),
                secret_key: s.to_string(),
            });
            return Ok(data);
        }
        let reason = find_str(&answer, "reason").unwrap_or_default();
        last = find_str(&answer, "message")
            .or_else(|| find_str(&answer, "error"))
            .unwrap_or_else(|| answer.to_string());
        if reason != "second_factor_used" {
            return Err(format!("auth/login: {last}"));
        }
        let wait = STEP - SystemTime::now()
            .duration_since(UNIX_EPOCH)
            .map(|d| d.as_secs() % STEP)
            .unwrap_or(0);
        std::thread::sleep(Duration::from_secs(wait + 1));
    }
    Err(format!("auth/login: {last}"))
}

/// A string anywhere in a refusal: the envelope nests its error differently
/// by version, and only the words matter here.
fn find_str(v: &Value, name: &str) -> Option<String> {
    match v {
        Value::Object(map) => {
            if let Some(Value::String(s)) = map.get(name) {
                return Some(s.clone());
            }
            map.values().find_map(|x| find_str(x, name))
        }
        Value::Array(items) => items.iter().find_map(|x| find_str(x, name)),
        _ => None,
    }
}

// ---------------------------------------------------------------------------
// SHA-1 (FIPS 180-4) and HMAC (RFC 2104), for the code above only
// ---------------------------------------------------------------------------

fn sha1(message: &[u8]) -> [u8; 20] {
    let mut h: [u32; 5] = [0x67452301, 0xEFCDAB89, 0x98BADCFE, 0x10325476, 0xC3D2E1F0];
    let mut data = message.to_vec();
    let bit_len = (message.len() as u64).wrapping_mul(8);
    data.push(0x80);
    while data.len() % 64 != 56 {
        data.push(0);
    }
    data.extend_from_slice(&bit_len.to_be_bytes());
    for chunk in data.chunks(64) {
        let mut w = [0u32; 80];
        for (i, word) in chunk.chunks(4).enumerate() {
            w[i] = u32::from_be_bytes([word[0], word[1], word[2], word[3]]);
        }
        for i in 16..80 {
            w[i] = (w[i - 3] ^ w[i - 8] ^ w[i - 14] ^ w[i - 16]).rotate_left(1);
        }
        let (mut a, mut b, mut c, mut d, mut e) = (h[0], h[1], h[2], h[3], h[4]);
        for (i, &wi) in w.iter().enumerate() {
            let (f, k) = match i {
                0..=19 => ((b & c) | (!b & d), 0x5A827999),
                20..=39 => (b ^ c ^ d, 0x6ED9EBA1),
                40..=59 => ((b & c) | (b & d) | (c & d), 0x8F1BBCDC),
                _ => (b ^ c ^ d, 0xCA62C1D6),
            };
            let t = a
                .rotate_left(5)
                .wrapping_add(f)
                .wrapping_add(e)
                .wrapping_add(k)
                .wrapping_add(wi);
            e = d;
            d = c;
            c = b.rotate_left(30);
            b = a;
            a = t;
        }
        h[0] = h[0].wrapping_add(a);
        h[1] = h[1].wrapping_add(b);
        h[2] = h[2].wrapping_add(c);
        h[3] = h[3].wrapping_add(d);
        h[4] = h[4].wrapping_add(e);
    }
    let mut out = [0u8; 20];
    for (i, word) in h.iter().enumerate() {
        out[i * 4..i * 4 + 4].copy_from_slice(&word.to_be_bytes());
    }
    out
}

fn hmac_sha1(key: &[u8], message: &[u8]) -> [u8; 20] {
    let mut block = [0u8; 64];
    if key.len() > 64 {
        block[..20].copy_from_slice(&sha1(key));
    } else {
        block[..key.len()].copy_from_slice(key);
    }
    let mut inner = block.iter().map(|b| b ^ 0x36).collect::<Vec<u8>>();
    inner.extend_from_slice(message);
    let mut outer = block.iter().map(|b| b ^ 0x5c).collect::<Vec<u8>>();
    outer.extend_from_slice(&sha1(&inner));
    sha1(&outer)
}

#[cfg(test)]
mod tests {
    use super::*;

    fn hex(bytes: &[u8]) -> String {
        bytes.iter().map(|b| format!("{b:02x}")).collect()
    }

    #[test]
    fn sha1_matches_its_standard_values() {
        assert_eq!(hex(&sha1(b"abc")), "a9993e364706816aba3e25717850c26c9cd0d89d");
        assert_eq!(hex(&sha1(b"")), "da39a3ee5e6b4b0d3255bfef95601890afd80709");
        assert_eq!(
            hex(&sha1(b"abcdbcdecdefdefgefghfghighijhijkijkljklmklmnlmnomnopnopq")),
            "84983e441c3bd26ebaae4aa1f95129e5e54670f1"
        );
        // Both sides of the padding boundary: 55 bytes fit one block, 64 need two.
        assert_eq!(hex(&sha1(&[b'a'; 55])), "c1c8bbdc22796e28c0e15163d20899b65621d65a");
        assert_eq!(hex(&sha1(&[b'a'; 64])), "0098ba824b5c16427bd7a1122a5a442a25ec644d");
    }

    #[test]
    fn hmac_sha1_matches_rfc_2202() {
        assert_eq!(hex(&hmac_sha1(&[0x0b; 20], b"Hi There")), "b617318655057264e28bc0b6fb378c8ef146be00");
        assert_eq!(
            hex(&hmac_sha1(b"Jefe", b"what do ya want for nothing?")),
            "effcdf6ae5eb2fa2d27416d5f184df9c259a7c79"
        );
        assert_eq!(
            hex(&hmac_sha1(&[0xaa; 80], b"Test Using Larger Than Block-Size Key - Hash Key First")),
            "aa4ae5e15272d00e95705637ce8a3b55ed402112"
        );
    }

    #[test]
    fn codes_match_rfc_6238_sha1() {
        let key = b"12345678901234567890";
        for (time, want) in [
            (59u64, "94287082"),
            (1111111109, "07081804"),
            (1111111111, "14050471"),
            (1234567890, "89005924"),
            (2000000000, "69279037"),
            (20000000000, "65353130"),
        ] {
            assert_eq!(code_at_step(key, time / STEP, 8), want, "at {time}");
        }
        assert_eq!(code_at_step(key, 59 / STEP, 6), "287082");
    }

    #[test]
    fn base32_matches_rfc_4648() {
        assert_eq!(base32(b""), "");
        assert_eq!(base32(b"f"), "MY");
        assert_eq!(base32(b"foobar"), "MZXW6YTBOI");
        assert_eq!(base32(b"12345678901234567890"), "GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ");
    }

    #[test]
    fn each_account_has_its_own_secret() {
        let a = secret("soak-rig-1@getjoinery.com", "pw");
        assert_eq!(a, secret(" SOAK-RIG-1@getjoinery.com ", "pw"));
        assert_ne!(a, secret("soak-rig-2@getjoinery.com", "pw"));
        assert_eq!(base32(&a).len(), 32);
    }
}
