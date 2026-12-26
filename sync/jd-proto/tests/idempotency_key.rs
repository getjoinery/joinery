//! An idempotency key built from a name in another script still goes out.
//!
//! A key that follows a file moved aside is built from the name it moved to.
//! The HTTP library takes only printable ASCII in a header, so a name such as
//! `4-文件.txt` made a move that was refused on this computer every time it
//! was tried, for as long as the client ran, and the device never settled
//! (soak run 6858). Such a key goes out as its hash, the same on every retry;
//! a key the library takes goes out as it is.

mod common;

use std::io::Write;
use std::net::TcpListener;
use std::sync::{Arc, Mutex};

/// A site that answers every action as done, and keeps the head of each request.
fn a_site() -> (String, Arc<Mutex<Vec<String>>>) {
    let listener = TcpListener::bind("127.0.0.1:0").expect("bind a loopback port");
    let addr = listener.local_addr().expect("read back the bound port");
    let heads = Arc::new(Mutex::new(Vec::new()));
    let h = heads.clone();
    std::thread::spawn(move || {
        while let Ok((mut sock, _)) = listener.accept() {
            let head = common::read_request(&mut sock);
            h.lock().unwrap().push(head);
            let body = r#"{"api_version":"1","data":{"ok":true}}"#;
            let _ = sock.write_all(
                format!(
                    "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{body}",
                    body.len()
                )
                .as_bytes(),
            );
        }
    });
    (format!("http://{addr}"), heads)
}

fn client(site: &str) -> jd_proto::Client {
    jd_proto::Client::with_credentials(
        site,
        jd_proto::Credentials {
            public_key: "pub-key-test".into(),
            secret_key: "secret-key-test".into(),
        },
    )
}

/// The Idempotency-Key each request the site got carried.
fn keys_sent(heads: &Arc<Mutex<Vec<String>>>) -> Vec<String> {
    heads
        .lock()
        .unwrap()
        .iter()
        .filter_map(|head| {
            head.lines().find_map(|line| {
                let (name, value) = line.split_once(':')?;
                name.trim()
                    .eq_ignore_ascii_case("idempotency-key")
                    .then(|| value.trim().to_string())
            })
        })
        .collect()
}

#[test]
fn a_key_holding_a_name_in_another_script_goes_out_and_is_the_same_on_a_retry() {
    let (site, heads) = a_site();
    let client = client(&site);
    let key = "ddbf6eac56591f4cd017f56b306a2b9c-owner-5342943-1359565-4-文件 (conflicted copy 2026-12-25 from device-b).TXT-rename";
    let body = serde_json::json!({"file_id": 5342943, "name": "4-文件 (conflicted copy 2026-12-25 from device-b).TXT"});

    client
        .action_idempotent("drive_move", body.clone(), key)
        .expect("the move goes out");
    client
        .action_idempotent("drive_move", body, key)
        .expect("and so does its retry");

    let sent = keys_sent(&heads);
    assert_eq!(sent.len(), 2, "both reached the site: {sent:?}");
    assert_eq!(sent[0], sent[1], "the retry carries the same key, so the server knows it");
    assert!(
        sent[0].starts_with("jd-sha256-") && sent[0].len() == "jd-sha256-".len() + 64,
        "sent as its hash: {}",
        sent[0]
    );
    assert_eq!(jd_proto::wire_key(key), sent[0].as_str());
    assert_ne!(
        jd_proto::wire_key(&format!("{key}x")),
        sent[0].as_str(),
        "another key is another hash"
    );
}

#[test]
fn a_key_the_library_takes_goes_out_as_it_is() {
    let (site, heads) = a_site();
    let client = client(&site);
    // Spaces and brackets are what every key built from a name held before:
    // one the server already holds must still be recognized on its retry.
    let key = "0f2a9c41d7e35b6a8c90d1e2f3a4b5c6-owner-17-root-Report 1 (conflicted copy 2026-12-25 from device-b).docx-rename";
    client
        .action_idempotent("drive_move", serde_json::json!({}), key)
        .expect("the move goes out");
    assert_eq!(keys_sent(&heads), vec![key.to_string()]);
    assert_eq!(jd_proto::wire_key("a\u{1}b").len(), "jd-sha256-".len() + 64, "a control character is hashed too");
}
