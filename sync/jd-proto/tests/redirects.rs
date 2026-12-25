//! A redirect is never followed (S102).
//!
//! Every request carries the device key, and the HTTP library follows a
//! redirect to any host with every header but three, the key's among them. An
//! admin who can store a redirect for an API address could then collect the
//! key of every computer that asks it, and feed those computers answers of
//! their own. The API never redirects and a file link never does, so the
//! client follows none: a redirect is an error to wait out and try again.
//!
//! Two loopback servers: the site, which answers every request with a
//! redirect to the second, and the second, which counts what reaches it and
//! answers as a site would, so a followed redirect would read as a success.

mod common;

use std::io::Write;
use std::net::TcpListener;
use std::sync::atomic::{AtomicU16, AtomicUsize, Ordering};
use std::sync::{Arc, Mutex};

/// The second server: counts every request and keeps its head.
fn elsewhere() -> (String, Arc<AtomicUsize>, Arc<Mutex<Vec<String>>>) {
    let listener = TcpListener::bind("127.0.0.1:0").expect("bind a loopback port");
    let addr = listener.local_addr().expect("read back the bound port");
    let count = Arc::new(AtomicUsize::new(0));
    let heads = Arc::new(Mutex::new(Vec::new()));
    let (c, h) = (count.clone(), heads.clone());
    std::thread::spawn(move || {
        while let Ok((mut sock, _)) = listener.accept() {
            let head = common::read_request(&mut sock);
            // Counted before it answers, so a client that followed has been
            // counted by the time its call returns.
            h.lock().unwrap().push(head);
            c.fetch_add(1, Ordering::SeqCst);
            let body =
                r#"{"api_version":"1","data":{"ok":true,"received_bytes":1,"expected_bytes":1}}"#;
            let _ = sock.write_all(
                format!(
                    "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{body}",
                    body.len()
                )
                .as_bytes(),
            );
        }
    });
    (format!("http://{addr}"), count, heads)
}

/// The site: answers every request with `status`, sending it to `to`.
fn a_site_that_redirects(to: String, status: Arc<AtomicU16>) -> String {
    let listener = TcpListener::bind("127.0.0.1:0").expect("bind a loopback port");
    let addr = listener.local_addr().expect("read back the bound port");
    std::thread::spawn(move || {
        while let Ok((mut sock, _)) = listener.accept() {
            common::read_request(&mut sock);
            let body = "<html>Moved</html>";
            let _ = sock.write_all(
                format!(
                    "HTTP/1.1 {} Moved\r\nLocation: {to}/take\r\nContent-Type: text/html\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{body}",
                    status.load(Ordering::SeqCst),
                    body.len()
                )
                .as_bytes(),
            );
        }
    });
    format!("http://{addr}")
}

#[test]
fn a_redirect_is_never_followed_and_the_key_goes_nowhere_else() {
    let (other, reached, heads) = elsewhere();
    let status = Arc::new(AtomicU16::new(302));
    let site = a_site_that_redirects(other.clone(), status.clone());
    let client = jd_proto::Client::with_credentials(
        &site,
        jd_proto::Credentials {
            public_key: "pub-redirect-test".into(),
            secret_key: "secret-redirect-test".into(),
        },
    );
    let redirected = |e: &jd_proto::ProtoError, s: u16| {
        matches!(e, jd_proto::ProtoError::Redirected { status, location }
            if *status == s && location == &format!("{other}/take"))
    };

    for s in [301u16, 302, 303, 307, 308] {
        status.store(s, Ordering::SeqCst);

        let e = client
            .action("drive_changes", serde_json::json!({}))
            .expect_err("an action answered with a redirect is not a success");
        assert!(
            redirected(&e, s),
            "{s}: an action says it was redirected: {e:?}"
        );

        let e = client
            .session()
            .expect_err("a GET answered with a redirect is not a success");
        assert!(
            redirected(&e, s),
            "{s}: a GET says it was redirected: {e:?}"
        );

        let e = client
            .upload_chunk("tok", 0, 1, b"x")
            .expect_err("a chunk answered with a redirect is not a success");
        assert!(
            redirected(&e, s),
            "{s}: a chunk upload says it was redirected: {e:?}"
        );

        // From byte 0 nothing is checked about the answer but its status, so
        // the redirect's own page would be written as the file.
        let mut file = Vec::new();
        let e = client
            .download_range_to("/uploads/f.bin?expires=1&sig=x", 0, &mut file)
            .expect_err("a download answered with a redirect is not a success");
        assert!(
            redirected(&e, s),
            "{s}: a download says it was redirected: {e:?}"
        );
        assert!(
            file.is_empty(),
            "{s}: nothing is written from a redirect's answer"
        );
    }

    assert_eq!(
        reached.load(Ordering::SeqCst),
        0,
        "the other server got no request, and so no key: {:?}",
        heads.lock().unwrap()
    );
}

#[test]
fn the_address_it_was_sent_to_is_kept_to_200_characters() {
    // The address goes into the log, and the server chooses it.
    let (other, reached, _) = elsewhere();
    let long = format!("{other}/{}", "a".repeat(5000));
    let site = a_site_that_redirects(long.clone(), Arc::new(AtomicU16::new(302)));
    let client = jd_proto::Client::with_credentials(
        &site,
        jd_proto::Credentials {
            public_key: "pub-redirect-test".into(),
            secret_key: "secret-redirect-test".into(),
        },
    );
    let e = client
        .action("drive_changes", serde_json::json!({}))
        .expect_err("an action answered with a redirect is not a success");
    match e {
        jd_proto::ProtoError::Redirected { location, .. } => {
            assert_eq!(location.chars().count(), 200, "kept to 200 characters");
            assert!(long.starts_with(&location), "and it is the address's start");
        }
        other => panic!("not said as a redirect: {other:?}"),
    }
    assert_eq!(reached.load(Ordering::SeqCst), 0, "and nothing went there");
}
