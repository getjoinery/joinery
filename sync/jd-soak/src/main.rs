//! `jd-soak` — the command line around the soak rig
//! (`specs/drive_sync_soak.md`).
//!
//!   jd-soak init <fleet.json> --base DIR --server URL [--devices N]
//!   jd-soak provision <fleet.json>      link every device to the soak account
//!   jd-soak actor <fleet.json> --device D --persona P [--seconds N]
//!   jd-soak chaos <fleet.json> --device D --fault kill|freeze|partition|restart
//!   jd-soak verify <fleet.json>         one settle, six assertions, no storm
//!   jd-soak orchestrate <fleet.json> [--cycles N] [--stop-on-violation]
//!   jd-soak report <fleet.json>
//!
//! `orchestrate` is what a campaign runs. The other four exist because when
//! something is wrong at three in the morning, being able to run one actor, one
//! fault, or one settle by hand is the difference between diagnosing it and
//! restarting everything and hoping.
//!
//! Exit codes are load-bearing: **non-zero means an invariant was broken**, so a
//! gate script and a systemd unit can both tell a bad run from a good one
//! without parsing prose.

use std::path::PathBuf;
use std::process::ExitCode;
use std::sync::atomic::AtomicBool;
use std::time::{Duration, Instant};

use jd_proto::{Client, Credentials};
use jd_soak::chaos::{Chaos, Fault, RealReach};
use jd_soak::fleet::{Device, Fleet};
use jd_soak::orchestrate::{self, Campaign};
use jd_soak::{journal, mailbox, persona, report, server, verify};

const USAGE: &str = "\
usage: jd-soak init <fleet.json> --base DIR --server URL [--devices N] [--vault]
       jd-soak provision <fleet.json>
       jd-soak vault-key <fleet.json>
       jd-soak totp-secret <fleet.json>
       jd-soak actor <fleet.json> --device D --persona P [--seconds N] [--seed N]
       jd-soak chaos <fleet.json> --device D --fault kill|freeze|partition|restart
       jd-soak verify <fleet.json>
       jd-soak orchestrate <fleet.json> [--cycles N] [--storm-seconds N]
                                        [--settle-seconds N] [--seed N]
                                        [--pace-ms N] [--fault-seconds N]
                                        [--stop-on-violation]
       jd-soak report <fleet.json>
       jd-soak send <file> --server URL [--name NAME]
       jd-soak fetch <dir> --server URL

An ordinary account on the soak instance, from JD_SOAK_ACCOUNT (its sign-in
identifier) and JD_SOAK_PASSWORD. send and fetch use the line's mailbox
account instead, from JD_REPORT_ACCOUNT and JD_REPORT_PASSWORD. Nothing here
sends mail.

vault-key prints the public half of the account's Drive vault key, the one
soak_account_setup.php records for a fleet with the encrypted lane on.
totp-secret prints the account's authenticator secret (base32), the one
soak_account_setup.php enrolls for the same fleet: the server holds a vault
holder until it has a second factor.";

/// Let the group write everything this process creates.
///
/// The actors run as one account and each daemon as its own, so a file or
/// directory the group cannot write is a wall between them — the daemon fails
/// its download with `permission denied` and the settle reports the subtree as
/// missing, which reads exactly like a client losing data. The default `022`
/// builds that wall on every single create, and this rig creates constantly.
///
/// Set here rather than at each creation site because enumerating the creation
/// sites is what failed twice: `create_dir_all` intermediates and ordinary file
/// writes were both missed, and a walk that chmods afterwards can only fix
/// directories it knows to visit. A umask cannot be forgotten.
#[cfg(unix)]
fn share_with_the_daemon_account() {
    // Returns the previous mask and cannot fail.
    unsafe { libc::umask(0o002) };
}

#[cfg(not(unix))]
fn share_with_the_daemon_account() {}

fn main() -> ExitCode {
    share_with_the_daemon_account();
    let argv: Vec<String> = std::env::args().skip(1).collect();
    let (command, rest) = match argv.split_first() {
        Some((c, r)) => (c.as_str(), r.to_vec()),
        None => ("help", Vec::new()),
    };

    let outcome = match command {
        "init" => cmd_init(&rest),
        "provision" => cmd_provision(&rest),
        "vault-key" => cmd_vault_key(&rest),
        "totp-secret" => cmd_totp_secret(&rest),
        "actor" => cmd_actor(&rest),
        "chaos" => cmd_chaos(&rest),
        "verify" => cmd_verify(&rest),
        "orchestrate" => cmd_orchestrate(&rest),
        "report" => cmd_report(&rest),
        "send" => cmd_send(&rest),
        "fetch" => cmd_fetch(&rest),
        _ => {
            eprintln!("{USAGE}");
            return ExitCode::from(2);
        }
    };

    match outcome {
        Ok(true) => ExitCode::SUCCESS,
        // A clean exit for a run in which an invariant broke would let a gate
        // pass over the one thing it exists to catch.
        Ok(false) => ExitCode::FAILURE,
        Err(message) => {
            eprintln!("error: {message}");
            ExitCode::from(2)
        }
    }
}

// ---------------------------------------------------------------------------
// init / provision
// ---------------------------------------------------------------------------

fn cmd_init(rest: &[String]) -> Result<bool, String> {
    let args = Args::parse(rest)?;
    let path = args.first_path("init needs somewhere to write the fleet description")?;
    let base = PathBuf::from(
        args.flag("base")
            .ok_or("init needs --base DIR, the directory the rig lives under")?,
    );
    let server = args
        .flag("server")
        .ok_or("init needs --server URL, the soak instance")?;
    let count: usize = args.number("devices").unwrap_or(2) as usize;

    let devices: Vec<Device> = (0..count)
        .map(|i| {
            let letter = (b'a' + i as u8) as char;
            let name = format!("device-{letter}");
            Device {
                home: base.join(&name).join("home"),
                root: base.join(&name).join("root"),
                container: None,
                // Where that account's OS trash lives, which is not the drive
                // home. setup-host.sh creates the accounts with this home.
                unix_home: Some(PathBuf::from(format!("/var/lib/soak-{letter}"))),
                unix_user: Some(format!("soak-{letter}")),
                service: Some(format!("soak-device@{letter}.service")),
                program: None,
                name,
            }
        })
        .collect();

    let fleet = Fleet {
        server,
        devices,
        journal_dir: base.join("journal"),
        bundle_dir: base.join("bundles"),
        storm_seconds: 45 * 60,
        settle_deadline_seconds: 15 * 60,
        poll_seconds: args.number("poll-seconds").unwrap_or(30),
        vault: args.has("vault"),
    };
    for device in &fleet.devices {
        std::fs::create_dir_all(&device.root).map_err(|e| e.to_string())?;
        std::fs::create_dir_all(&device.home).map_err(|e| e.to_string())?;
    }
    std::fs::create_dir_all(&fleet.journal_dir).map_err(|e| e.to_string())?;
    std::fs::create_dir_all(&fleet.bundle_dir).map_err(|e| e.to_string())?;
    fleet.save(&path).map_err(|e| e.to_string())?;

    println!(
        "Wrote {} — {} devices against {}",
        path.display(),
        fleet.devices.len(),
        fleet.server
    );
    println!("Next: jd-soak provision {}", path.display());
    Ok(true)
}

/// Give every device a credential and a config, so the real daemon can be
/// started against it with nothing else done to it.
///
/// The daemon itself is never modified and never told it is being tested
/// (spec S2). What this does is exactly what a person does at a keyboard, minus
/// the keyboard: obtain a credential and write the two files the client reads.
///
/// A plaintext fleet uses the **password login**: it mints a real per-device
/// session key through the real API, and the one thing the browser ceremony
/// adds — a vault key sealed to the device — is nothing to a fleet that never
/// touches an encrypted folder. A fleet with the encrypted lane (`vault`) links
/// every device through the **ceremony** instead, the client's own code on the
/// device's side and the rig approving as a browser would
/// (spec § The encrypted lane, E2).
fn cmd_provision(rest: &[String]) -> Result<bool, String> {
    let args = Args::parse(rest)?;
    let fleet = load_fleet(&args)?;
    let (email, password) = Fleet::credentials().map_err(|e| e.to_string())?;

    let approving = if fleet.vault {
        let key = jd_soak::vault::drive_key(&email, &password);
        let approver = jd_soak::ceremony::BrowserSession::open(&fleet.server, &email, &password, fleet.vault)?;
        // The approver's own key, not a second sign-in: an account with an
        // authenticator takes each step's code once, and the approver has
        // just spent two (totp.rs).
        let api = approver.api_client().ok_or("the approver holds no session key")?;
        jd_soak::vault::ensure_vault_folder(&api)?;
        Some((key, approver))
    } else {
        None
    };

    for device in &fleet.devices {
        std::fs::create_dir_all(&device.root).map_err(|e| e.to_string())?;
        // Resolved by setting the variable and asking, rather than by building
        // the three paths here. The daemon works them out the same way, and two
        // implementations of "where does this device keep its things" agree
        // until one of them is edited — at which point the rig writes a
        // credential the client cannot find and reports it as unlinked.
        std::env::set_var("JOINERY_DRIVE_HOME", &device.home);
        let paths = jd_platform::Paths::discover();
        paths.create().map_err(|e| e.to_string())?;
        let secrets = jd_platform::SecretStore::for_installation(&paths);

        let (credentials, device_id, vault_enabled) = match &approving {
            None => {
                let mut client = Client::new(&fleet.server);
                let data = client
                    .login(&email, &password, &device.name)
                    .map_err(|e| format!("{} could not sign in: {e}", device.name))?;
                let credentials = client
                    .credentials()
                    .cloned()
                    .ok_or_else(|| format!("{} signed in without a credential", device.name))?;
                // Secrets first, and before anything that could fail. A config
                // written before the credential was stored leaves a device that
                // believes it is linked and holds nothing to prove it.
                secrets
                    .set(jd_platform::Secret::ApiSecret, &credentials.secret_key)
                    .map_err(|e| format!("{} could not store its credential: {e}", device.name))?;
                (credentials, data.get("device_id").and_then(|v| v.as_i64()), false)
            }
            Some((key, approver)) => {
                let approved = link_through_the_ceremony(&fleet, device, &secrets, key, approver)?;
                (approved.credentials, approved.device_id, true)
            }
        };

        jd_daemon::config::Config {
            base_url: fleet.server.clone(),
            sync_root: device.root.clone(),
            device_name: device.name.clone(),
            device_id,
            account_id: None,
            public_key: credentials.public_key.clone(),
            poll_seconds: fleet.poll_seconds,
            excluded: Vec::new(),
            vault_enabled,
            autostart: false,
        }
        .save(&paths.config_file())
        .map_err(|e| e.to_string())?;

        println!(
            "{} linked — root {}, keys {}{}",
            device.name,
            device.root.display(),
            secrets.describe(secrets.custody()),
            if vault_enabled { ", encrypted folders on" } else { "" }
        );
    }

    println!(
        "\nStart each daemon with JOINERY_DRIVE_HOME set to its home and: joinery-drive daemon"
    );
    Ok(true)
}

/// Link one device the way `joinery-drive login` does, with the rig at the
/// approval page. Fails rather than linking a device that came away without
/// the vault key: a vault lane with a device that cannot open the vault is a
/// plaintext campaign reported as an encrypted one.
fn link_through_the_ceremony(
    fleet: &Fleet,
    device: &Device,
    secrets: &jd_platform::SecretStore,
    key: &jd_soak::vault::DriveKey,
    approver: &jd_soak::ceremony::BrowserSession,
) -> Result<jd_daemon::link::Approved, String> {
    use jd_daemon::link;
    if !secrets.can_keep(jd_platform::Secret::VaultKey) {
        return Err(format!(
            "{} cannot keep a vault key here (this session cannot open the credential store)",
            device.name
        ));
    }
    let client = Client::new(&fleet.server);
    let pending = link::begin(&client, &device.name, jd_platform::platform_name(), true)
        .map_err(|e| format!("{} could not start a link: {e}", device.name))?;
    jd_soak::ceremony::approve(approver, &pending.link_code, key)
        .map_err(|e| format!("{}: {e}", device.name))?;
    let deadline = Instant::now() + Duration::from_secs(60);
    let approved = loop {
        match link::poll(&client, &pending).map_err(|e| format!("{}: {e}", device.name))? {
            link::Outcome::Approved(a) => break a,
            link::Outcome::Pending if Instant::now() < deadline => {
                std::thread::sleep(Duration::from_millis(500))
            }
            other => {
                return Err(format!("{}: the approved link came back {other:?}", device.name))
            }
        }
    };
    let handoff = link::store_approved(secrets, &pending, &approved)?;
    if !handoff.enabled() {
        return Err(format!(
            "{} was linked without the vault key ({handoff:?})",
            device.name
        ));
    }
    Ok(approved)
}

/// `vault-key`: the public half of the account's Drive vault key, for
/// soak_account_setup.php to record (spec § The encrypted lane, E1).
fn cmd_vault_key(rest: &[String]) -> Result<bool, String> {
    let args = Args::parse(rest)?;
    let fleet = load_fleet(&args)?;
    if !fleet.vault {
        return Err("this fleet does not run the encrypted lane (\"vault\": true)".into());
    }
    let (email, password) = Fleet::credentials().map_err(|e| e.to_string())?;
    println!("{}", jd_soak::vault::drive_key(&email, &password).public_key);
    Ok(true)
}

/// `totp-secret`: the account's authenticator secret, for
/// soak_account_setup.php to enroll (totp.rs).
fn cmd_totp_secret(rest: &[String]) -> Result<bool, String> {
    let args = Args::parse(rest)?;
    let fleet = load_fleet(&args)?;
    if !fleet.vault {
        return Err("this fleet does not run the encrypted lane (\"vault\": true)".into());
    }
    let (email, password) = Fleet::credentials().map_err(|e| e.to_string())?;
    println!("{}", jd_soak::totp::base32(&jd_soak::totp::secret(&email, &password)));
    Ok(true)
}

// ---------------------------------------------------------------------------
// one actor / one fault / one settle
// ---------------------------------------------------------------------------

fn cmd_actor(rest: &[String]) -> Result<bool, String> {
    let args = Args::parse(rest)?;
    let fleet = load_fleet(&args)?;
    let device = args.device(&fleet)?;
    let name = args.flag("persona").ok_or_else(|| {
        format!(
            "actor needs --persona; one of: {}",
            persona::PHASE_A_LOCAL.join(", ")
        )
    })?;
    let built = persona::build(&name).ok_or_else(|| {
        format!(
            "{name} is not a persona; one of: {}",
            persona::PHASE_A_LOCAL.join(", ")
        )
    })?;
    let seconds = args.number("seconds").unwrap_or(60);
    let seed = args.number("seed").unwrap_or(1);

    let workspace = device.root.join(persona::workspace(&device.name, &name));
    let mut actor = jd_soak::Actor::new(&device.name, &workspace, built, seed, &fleet.journal_dir)
        .map_err(|e| e.to_string())?;
    let until = Instant::now() + Duration::from_secs(seconds);
    while Instant::now() < until {
        actor.step().map_err(|e| e.to_string())?;
        std::thread::sleep(Duration::from_millis(250));
    }
    println!(
        "{} ran {name} for {seconds}s — {} operations into {}",
        device.name,
        actor.ops_done(),
        workspace.display()
    );
    Ok(true)
}

fn cmd_chaos(rest: &[String]) -> Result<bool, String> {
    let args = Args::parse(rest)?;
    let fleet = load_fleet(&args)?;
    let device = args.device(&fleet)?;
    let seconds = args.number("seconds").unwrap_or(60);
    let fault = match args.flag("fault").as_deref() {
        Some("kill") => Fault::Kill,
        Some("freeze") => Fault::Freeze { seconds },
        Some("partition") => Fault::Partition { seconds },
        Some("restart") => Fault::Restart,
        _ => return Err("chaos needs --fault kill|freeze|partition|restart".into()),
    };

    let reach = RealReach;
    let mut chaos = Chaos::new(
        &reach,
        &orchestrate::server_host(&fleet.server),
        &fleet.journal_dir,
    )
    .map_err(|e| e.to_string())?;
    chaos
        .inject(&device, fault, &|d| std::thread::sleep(d))
        .map_err(|e| e.to_string())?;
    println!("{} on {}: {}", fault.kind(), device.name, fault.detail());
    Ok(true)
}

fn cmd_verify(rest: &[String]) -> Result<bool, String> {
    let args = Args::parse(rest)?;
    let fleet = load_fleet(&args)?;
    let api = api_client(&fleet)?;
    let records = journal::read_dir(&fleet.journal_dir).map_err(|e| e.to_string())?;
    let personality = jd_vfs::Personality::probe(&fleet.devices[0].root);

    let verification = verify::settle(
        &fleet,
        &api,
        &records,
        &personality,
        &Default::default(),
        &[],
        &Default::default(),
        Duration::from_secs(fleet.settle_deadline_seconds),
        &|d| std::thread::sleep(d),
    );

    for verdict in &verification.verdicts {
        println!(
            "{} {:<16} {}",
            if verdict.ok { "PASS" } else { "FAIL" },
            verdict.assertion,
            verdict.detail
        );
    }
    Ok(!verification.violated())
}

// ---------------------------------------------------------------------------
// the campaign
// ---------------------------------------------------------------------------

fn cmd_orchestrate(rest: &[String]) -> Result<bool, String> {
    let args = Args::parse(rest)?;
    let fleet = load_fleet(&args)?;
    let api = api_client(&fleet)?;
    let campaign = Campaign {
        storm: Duration::from_secs(args.number("storm-seconds").unwrap_or(fleet.storm_seconds)),
        settle_deadline: Duration::from_secs(
            args.number("settle-seconds")
                .unwrap_or(fleet.settle_deadline_seconds),
        ),
        cycles: args.number("cycles"),
        pace: Duration::from_millis(args.number("pace-ms").unwrap_or(250)),
        fault_interval: Duration::from_secs(args.number("fault-seconds").unwrap_or(20 * 60)),
        seed: args.number("seed").unwrap_or(1),
        stop_on_violation: args.has("stop-on-violation"),
    };

    println!(
        "campaign against {} — {} devices, {}s storms, {}s settle deadline",
        fleet.server,
        fleet.devices.len(),
        campaign.storm.as_secs(),
        campaign.settle_deadline.as_secs()
    );

    // Before anything is written: can this server answer the question the
    // campaign exists to ask?
    match server::version_oracle(&api) {
        Ok(server::VersionOracle::Answers) => {}
        Ok(server::VersionOracle::NothingToAsk) => {
            println!(
                "note: no file on this server has a second version yet, so whether it will \
                 identify version contents is still unknown"
            );
        }
        Ok(server::VersionOracle::Anonymous) => {
            if !args.has("ignore-blind-server") {
                return Err(
                    "this server lists file versions without saying what any of them holds, so \
                     the no-loss invariant cannot be measured against it — every search of \
                     version history will come back empty however much the server is keeping, \
                     and content it holds safely will be reported as permanently lost. Upgrade \
                     the server to one whose drive_versions carries content_sha256, or pass \
                     --ignore-blind-server to run a campaign that cannot answer the question."
                        .into(),
                );
            }
            println!(
                "WARNING: this server does not identify version contents. no-loss is NOT being \
                 measured this campaign."
            );
        }
        Err(e) => println!("note: could not establish whether the server identifies versions: {e}"),
    }

    let personality = orchestrate::probe_fleet(&fleet)?;

    let reach = RealReach;
    let stop = AtomicBool::new(false);
    let outcome = orchestrate::run(&fleet, &campaign, &api, &reach, &stop, &personality)
        .map_err(|e| e.to_string())?;

    println!("\n{} cycle(s) run", outcome.cycles);
    // One fixed line, for the ledger to read: how much of the last no-loss
    // verdict was a judgement.
    if let Some(c) = outcome.coverage {
        println!(
            "NO-LOSS COVERAGE: judged {} of {} live claim(s); {} at dead paths",
            c.claims - c.at_dead_paths,
            c.claims,
            c.at_dead_paths
        );
    }
    if outcome.clean() {
        println!("No invariant was broken.");
    } else {
        println!("INVARIANT VIOLATIONS: {}", outcome.violations.len());
        for violation in &outcome.violations {
            println!("  {violation}");
        }
        for bundle in &outcome.bundles {
            println!("  evidence: {}", bundle.display());
        }
    }
    println!("Report: {}", fleet.journal_dir.join("report.txt").display());
    Ok(outcome.clean())
}

fn cmd_report(rest: &[String]) -> Result<bool, String> {
    let args = Args::parse(rest)?;
    let fleet = load_fleet(&args)?;
    let records = journal::read_dir(&fleet.journal_dir).map_err(|e| e.to_string())?;
    let summary = report::summarize(&records);
    print!("{}", report::render(&summary));
    Ok(summary.violations.is_empty())
}

/// Leave a file in the line's mailbox (`mailbox.rs`), under its own name or
/// `--name`.
fn cmd_send(rest: &[String]) -> Result<bool, String> {
    let args = Args::parse(rest)?;
    let path = args.first_path("send needs the path of the file to send")?;
    let bytes = std::fs::read(&path).map_err(|e| format!("{}: {e}", path.display()))?;
    let name = match args.flag("name") {
        Some(n) => n,
        None => path
            .file_name()
            .and_then(|n| n.to_str())
            .ok_or("the file to send has no name")?
            .to_string(),
    };
    let id = with_the_mailbox(&args, |api| mailbox::send(api, &name, &bytes))?;
    println!("sent {name} ({} bytes) as file {id}", bytes.len());
    Ok(true)
}

/// Copy the messages the mailbox holds that `<dir>` does not.
fn cmd_fetch(rest: &[String]) -> Result<bool, String> {
    let args = Args::parse(rest)?;
    let dir = args.first_path("fetch needs the folder to copy messages into")?;
    let fetched = with_the_mailbox(&args, |api| mailbox::fetch(api, &dir))?;
    for name in &fetched {
        println!("{name}");
    }
    println!("{} new message(s) in {}", fetched.len(), dir.display());
    Ok(true)
}

/// Sign in to the mailbox account, do `work`, and sign out again whatever it
/// did: a line sends a dozen messages a day, and each sign-in mints a session
/// the server keeps until it is ended.
fn with_the_mailbox<T>(
    args: &Args,
    work: impl FnOnce(&Client) -> Result<T, String>,
) -> Result<T, String> {
    let server = args.flag("server").ok_or("this command needs --server URL")?;
    let email = std::env::var("JD_REPORT_ACCOUNT").map_err(|_| "JD_REPORT_ACCOUNT is not set")?;
    let password =
        std::env::var("JD_REPORT_PASSWORD").map_err(|_| "JD_REPORT_PASSWORD is not set")?;
    let mut client = Client::new(&server);
    client
        .login(&email, &password, "jd-soak mailbox")
        .map_err(|e| format!("the mailbox would not sign in: {e}"))?;
    let outcome = work(&client);
    if let Err(e) = client.logout() {
        eprintln!("warning: the mailbox session was not ended: {e}");
    }
    outcome
}

// ---------------------------------------------------------------------------
// Odds and ends
// ---------------------------------------------------------------------------

fn load_fleet(args: &Args) -> Result<Fleet, String> {
    let path = args.first_path("this command needs the path to a fleet description")?;
    Fleet::load(&path).map_err(|e| e.to_string())
}

/// A client for the verifier and the remote actor.
///
/// It signs in as the same account the devices use, which is the point: it has
/// to see exactly what they see, through the same API, or it is auditing
/// something else.
fn api_client(fleet: &Fleet) -> Result<Client, String> {
    let (email, password) = Fleet::credentials().map_err(|e| e.to_string())?;
    let mut client = Client::new(&fleet.server);
    // The encrypted lane's account has an authenticator (totp.rs), which
    // retries a network failure itself.
    if fleet.vault {
        jd_soak::totp::login(&mut client, &fleet.server, &email, &password, "jd-soak verifier").map(|_| ())
    } else {
        // A network failure, or the web server saying the site is not
        // answering (502, 503, 504), is tried twice more, ten seconds apart:
        // one connect timeout otherwise costs the whole run its verdict
        // (Windows run 135). A refusal is never retried; a wrong password
        // counts toward the account's lockout.
        let mut tries = 0;
        loop {
            tries += 1;
            match client.login(&email, &password, "jd-soak verifier") {
                Ok(_) => break Ok(()),
                Err(e @ jd_proto::ProtoError::Transport(_)) | Err(e @ jd_proto::ProtoError::Api { status: 502..=504, .. })
                    if tries < 3 =>
                {
                    eprintln!("the verifier's sign-in failed ({e}); trying again in 10 s");
                    std::thread::sleep(std::time::Duration::from_secs(10));
                }
                Err(e) => break Err(e.to_string()),
            }
        }
    }
    .map_err(|e| format!("the verifier could not sign in: {e}"))?;
    let credentials = client
        .credentials()
        .cloned()
        .ok_or("the verifier signed in without a credential")?;
    Ok(Client::with_credentials(
        &fleet.server,
        Credentials {
            public_key: credentials.public_key,
            secret_key: credentials.secret_key,
        },
    ))
}

struct Args {
    positional: Vec<String>,
    flags: std::collections::HashMap<String, String>,
    switches: std::collections::HashSet<String>,
}

impl Args {
    fn parse(raw: &[String]) -> Result<Args, String> {
        // A flag whose value is missing is an error rather than a default. The
        // alternative silently runs a different campaign from the one somebody
        // typed.
        const SWITCHES: &[&str] = &["stop-on-violation", "vault"];
        let mut positional = Vec::new();
        let mut flags = std::collections::HashMap::new();
        let mut switches = std::collections::HashSet::new();
        let mut i = 0;
        while i < raw.len() {
            match raw[i].strip_prefix("--") {
                Some(name) if SWITCHES.contains(&name) => {
                    switches.insert(name.to_string());
                }
                Some(name) => {
                    i += 1;
                    let value = raw
                        .get(i)
                        .ok_or_else(|| format!("--{name} needs a value"))?;
                    flags.insert(name.to_string(), value.clone());
                }
                None => positional.push(raw[i].clone()),
            }
            i += 1;
        }
        Ok(Args {
            positional,
            flags,
            switches,
        })
    }

    fn flag(&self, name: &str) -> Option<String> {
        self.flags.get(name).cloned()
    }

    fn has(&self, name: &str) -> bool {
        self.switches.contains(name)
    }

    fn number(&self, name: &str) -> Option<u64> {
        self.flags.get(name).and_then(|v| v.parse().ok())
    }

    fn first_path(&self, complaint: &str) -> Result<PathBuf, String> {
        self.positional
            .first()
            .map(PathBuf::from)
            .ok_or_else(|| complaint.to_string())
    }

    fn device(&self, fleet: &Fleet) -> Result<Device, String> {
        let name = self
            .flag("device")
            .ok_or("this command needs --device NAME")?;
        fleet.device(&name).cloned().ok_or_else(|| {
            format!(
                "{name} is not in this fleet; it has: {}",
                fleet
                    .devices
                    .iter()
                    .map(|d| d.name.as_str())
                    .collect::<Vec<_>>()
                    .join(", ")
            )
        })
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn args(raw: &[&str]) -> Args {
        Args::parse(&raw.iter().map(|s| s.to_string()).collect::<Vec<_>>()).unwrap()
    }

    #[test]
    fn flags_switches_and_positionals_are_told_apart() {
        let a = args(&["fleet.json", "--cycles", "3", "--stop-on-violation"]);
        assert_eq!(a.positional, vec!["fleet.json"]);
        assert_eq!(a.number("cycles"), Some(3));
        assert!(a.has("stop-on-violation"));
        assert!(!a.has("cycles"));
    }

    #[test]
    fn a_flag_with_no_value_is_an_error_rather_than_a_default() {
        // Silently defaulting would run a different campaign from the one
        // somebody typed, and the run would look fine.
        let raw = vec!["fleet.json".to_string(), "--cycles".to_string()];
        assert!(Args::parse(&raw).is_err());
    }

    #[test]
    fn a_switch_does_not_swallow_the_argument_after_it() {
        // `--stop-on-violation fleet.json` must not consume the path.
        let a = args(&["--stop-on-violation", "fleet.json"]);
        assert!(a.has("stop-on-violation"));
        assert_eq!(a.positional, vec!["fleet.json"]);
    }

    #[test]
    fn asking_for_a_device_that_is_not_there_lists_the_ones_that_are() {
        let fleet = Fleet {
            server: "https://x.example.com".into(),
            devices: vec![Device {
                name: "device-a".into(),
                home: "/soak/a/home".into(),
                root: "/soak/a/root".into(),
                container: None,
                unix_home: None,
                unix_user: Some("soak-a".into()),
                service: None,
                program: None,
            }],
            journal_dir: "/soak/journal".into(),
            bundle_dir: "/soak/bundles".into(),
            storm_seconds: 60,
            settle_deadline_seconds: 60,
            poll_seconds: 30,
            vault: false,
        };
        let err = args(&["--device", "device-z"]).device(&fleet).unwrap_err();
        assert!(err.contains("device-a"), "{err}");
    }
}
