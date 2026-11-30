<?php
/**
 * backup_envelope.php — mint and open the per-backup data keys that encrypt an
 * archive.
 *
 * Every backup run gets its own random data key. The archive is encrypted with
 * it, and the key itself is sealed to two recipients and stored beside the
 * archive as a JSON sidecar:
 *
 *   recovery - THIS site's own recovery public key, read from this site's own
 *              settings. The private half lives in a password manager and opens
 *              every backup from every site given the same public key. Always
 *              sealed to; a site with no proven key of its own refuses to mint.
 *   site     - a key the site holds (config/backup_site_key) so it can open
 *              its own backups unattended. Disposable: lose it and recovery
 *              still opens everything.
 *
 * Nobody hands this tool a recovery key. Sealing to a public key always appears
 * to succeed, so a supplied key is a key nobody can verify: seal to a substituted
 * one and every archive reports itself encrypted while only its author can open
 * it. `mint` therefore reads the key from the site and refuses --recovery-pub.
 *
 * The plaintext data key exists only as a 0600 file for the length of the run.
 * It is never passed in argv (visible in ps) and never crosses a management job
 * row. Nothing on the node stays precious: losing the node loses no ability to
 * read any backup it made.
 *
 * Keys are X-Wing (specs/post_quantum_sealing.md): a private key is a 32-byte
 * seed, a public key 1216 bytes, and an envelope is version 2 with each
 * recipient marked `"alg": "xwing"`. A version-1 envelope (X25519 recipients)
 * still reads, and no key opens it.
 *
 * `open`, `relabel` and `site-key` run with NO platform bootstrap, so they work
 * during disaster recovery when the site is gone — which is the moment that
 * matters, and none of them needs to know whose key anything seals to. They
 * need PHP's sodium and FFI extensions, OpenSSL 3.5 or later (Ubuntu 26.04
 * ships it), and a copy of the Joinery tree, whose includes/MlKem768.php,
 * XWing.php and SealedBox.php they load. `mint` runs only on a live site, and bootstraps.
 * Validate with `php -l` only — never the file validator (this is a CLI with a
 * run-on-include body).
 *
 * Usage:
 *   mint:      php backup_envelope.php mint --artifact NAME \
 *                  --key-out PATH --sidecar-out PATH [--site-key PATH]
 *              Mints a data key, seals it to the site's own proven recovery key,
 *              writes the key file (0600) and the sidecar (0640, so the account
 *              that restores can read it back). Prints nothing secret.
 *              This is the one mode that reads the platform's settings, because
 *              it is the one mode that must know whose key this site holds.
 *
 *   open:      php backup_envelope.php open --sidecar PATH [--private PATH] [--key-out PATH]
 *                  [--archive PATH [--index PATH]]
 *                  [--manifest-sha256 HEX | --trust-bucket-manifest]
 *              Recovers the data key. --sidecar takes either a standalone
 *              envelope or a chain's manifest (manifest.json, or a version-3
 *              chain's manifest-NNNN.json), which nests one -- a chain writes no
 *              separate sidecar, so the manifest is the only envelope it has.
 *              A key beginning `tagged.` says the backup carries tamper tags,
 *              and the key is handed over only once they verify:
 *                a chain manifest  every run's tag, in order. Nothing else has
 *                                  to vouch for the manifest; a --manifest-sha256
 *                                  that is given is still enforced.
 *                a sidecar         --archive PATH is required: the archive is
 *                                  checked against the size and hash the tag
 *                                  names. --index PATH checks the offloaded-files
 *                                  index written beside it the same way.
 *              A tag that is missing or wrong exits 3, and no key is written.
 *              A chain manifest whose key carries no such prefix is opened only
 *              against its expected sha256 (--manifest-sha256): the hash the
 *              management node shows beside the run, or the one in the run's
 *              ledger file in the bucket ({space}/ledger/{run}.json). The
 *              manifest names every archive's hash, so a manifest nothing
 *              vouches for vouches for nothing. --trust-bucket-manifest opens
 *              one with no hash, and says so.
 *              --private takes the recovery private key or the site key file;
 *              with neither, the key is read from stdin.
 *              Writes to --key-out (0600) or prints to stdout.
 *
 *   verify-chain: php backup_envelope.php verify-chain --manifest PATH --key-file PATH
 *              Checks a chain manifest's tamper tags with the chain's data key
 *              (what open recovered). Prints CHAIN_TAGS=verified, or
 *              CHAIN_TAGS=none for a key that owes none; exits 3 when a tag is
 *              missing or wrong. Needs no key but the one it is handed, and no
 *              post-quantum support.
 *
 *   relabel:   php backup_envelope.php relabel --sidecar PATH --artifact NAME [--out PATH]
 *              Points an envelope at the archive it belongs to, once the engine
 *              has settled on a filename. Moves only the label.
 *
 *   site-key:  php backup_envelope.php site-key --site-key PATH
 *              Prints the site's PUBLIC key, minting the key if absent.
 *
 * The envelope format written here is the same one includes/BackupEnvelope.php
 * reads; backup_envelope_cli_test.php holds both to that contract. The tamper
 * tag rules (be_key_text() to be_verify_archive_tag()) are the ones in
 * includes/BackupEnvelope.php and BackupChain.php, written again because this
 * tool loads no site; backup_tamper_tags_test.php holds the two to the same
 * answers.
 *
 * @version 1.6 - tamper tags: verify-chain; open verifies a tagged chain's tags (and then needs no
 *                --manifest-sha256) and a tagged sidecar's archive (--archive, --index), hands the
 *                key over only after, and exits 3 on a refused tag
 * @version 1.5 - X-Wing only: open takes a 32-byte seed and opens only `xwing` recipients; a 64-byte
 *                keypair is not a key
 * @version 1.4 - envelope version 2: X-Wing recipients with `alg`, the site key a 32-byte seed; open
 *                reads versions 1 and 2, choosing each recipient by the fingerprint of the key supplied
 * @version 1.3 - open refuses a chain manifest without its expected sha256 (--manifest-sha256) or an
 *                explicit --trust-bucket-manifest (specs/storage_targets.md §6)
 * @version 1.2 - mint seals to the site's own proven recovery key, read on this machine, and
 *                refuses --recovery-pub: no caller supplies the key that opens these archives
 * @version 1.1 - open accepts a chain manifest, not only a standalone sidecar.
 *                A chain produces no sidecar, so recovering its data key -- the
 *                documented restore path -- was impossible with this tool.
 * @version 1.0
 */

if (!extension_loaded('sodium')) {
    fwrite(STDERR, "ERROR: the sodium extension is required.\n");
    exit(1);
}

const BE_VERSION = 2;
const BE_READABLE_VERSIONS = [1, 2];
const BE_ALG_XWING = 'xwing';

/**
 * Load the tree's X-Wing classes and fail plainly when ML-KEM cannot run here.
 * Called only where a post-quantum key is needed.
 */
function be_require_pq() {
    $inc = dirname(__DIR__, 2) . '/public_html/includes/';
    foreach (['MlKem768.php', 'XWing.php', 'SealedBox.php'] as $f) {
        if (!is_file($inc . $f)) {
            be_fail("{$inc}{$f} is not here: run this tool from a copy of the Joinery tree.");
        }
        require_once $inc . $f;
    }
    $why = MlKem768::unavailableReason();
    if ($why !== null) {
        be_fail('post-quantum keys cannot be used on this machine: ' . $why . ' ' . MlKem768::FLOOR_MESSAGE);
    }
}
const BE_CIPHER  = 'aes-256-cbc-pbkdf2';

function be_usage($stream = STDERR) {
    fwrite($stream, "Usage:\n");
    fwrite($stream, "  php backup_envelope.php mint --artifact NAME --key-out PATH --sidecar-out PATH [--site-key PATH]\n");
    fwrite($stream, "  php backup_envelope.php open --sidecar PATH|MANIFEST [--private PATH] [--key-out PATH] [--archive PATH [--index PATH]]\n");
    fwrite($stream, "  php backup_envelope.php verify-chain --manifest PATH --key-file PATH\n");
    fwrite($stream, "  php backup_envelope.php relabel --sidecar PATH --artifact NAME [--out PATH]\n");
    fwrite($stream, "  php backup_envelope.php site-key --site-key PATH\n");
}

function be_fail($message) {
    fwrite(STDERR, "ERROR: {$message}\n");
    exit(1);
}

// ---------------------------------------------------------------- tamper tags

/** Exit status of a tamper tag that is missing or wrong: not "this key does not open it". */
const BE_EXIT_TAG = 3;

const BE_TAGGED_PREFIX     = 'tagged.';
const BE_MAC_CONTEXT       = 'joinery-backup-mac:v1';
const BE_RUN_STATEMENT     = 'joinery-backup-run:v1';
const BE_ARCHIVE_STATEMENT = 'joinery-backup-archive:v1';

function be_tag_fail($message) {
    fwrite(STDERR, "ERROR: {$message}\n");
    exit(BE_EXIT_TAG);
}

/** The data key as openssl reads it from a key file: the bytes before the first newline. */
function be_key_text($data_key) {
    $data_key = (string)$data_key;
    $nl = strpos($data_key, "\n");
    return ($nl === false) ? $data_key : substr($data_key, 0, $nl);
}

function be_key_requires_tags($data_key) {
    return strncmp(be_key_text($data_key), BE_TAGGED_PREFIX, strlen(BE_TAGGED_PREFIX)) === 0;
}

function be_tag($data_key, $statement) {
    return hash_hmac('sha256', (string)$statement, hash_hmac('sha256', BE_MAC_CONTEXT, be_key_text($data_key), true));
}

/** One statement field, refused when it could not be read back as written. */
function be_statement_field($what, $value, $type = 'word') {
    if ($type === 'int') {
        if (!is_int($value) || $value < 0) {
            be_tag_fail("this backup records no usable {$what}, so no tag can vouch for it.");
        }
        return (string)$value;
    }
    $value = is_int($value) ? (string)$value : (is_string($value) ? $value : '');
    $ok = ($type === 'bytes') ? (preg_match('/^[1-9][0-9]*\z/', $value) === 1)
        : (($type === 'sha256') ? (preg_match('/^[0-9a-f]{64}\z/', $value) === 1)
        : (preg_match('/^[^\s]+\z/', $value) === 1));
    if (!$ok) {
        be_tag_fail("this backup records no usable {$what}, so no tag can vouch for it.");
    }
    return $value;
}

function be_run_statement(array $manifest, array $run, $prev) {
    $out = BE_RUN_STATEMENT . "\n"
        . 'version ' . be_statement_field('manifest version', $manifest['version'] ?? null, 'int') . "\n"
        . 'chain ' . be_statement_field('chain id', $manifest['chain_id'] ?? '') . "\n"
        . 'seq ' . be_statement_field('run number', $run['seq'] ?? null, 'int') . "\n"
        . 'time ' . be_statement_field('run time', $run['time'] ?? '') . "\n"
        . 'prev ' . be_statement_field('previous tag', $prev) . "\n";
    $artifacts = is_array($run['artifacts'] ?? null) ? $run['artifacts'] : [];
    $kinds = array_map('strval', array_keys($artifacts));
    sort($kinds, SORT_STRING);
    foreach ($kinds as $kind) {
        $a = is_array($artifacts[$kind]) ? $artifacts[$kind] : [];
        $out .= 'artifact ' . be_statement_field('artifact kind', $kind)
            . ' ' . be_statement_field($kind . ' name', $a['name'] ?? '')
            . ' ' . be_statement_field($kind . ' size', $a['bytes'] ?? '', 'bytes')
            . ' ' . be_statement_field($kind . ' hash', $a['sha256'] ?? '', 'sha256')
            . ' ' . (array_key_exists('level', $a) ? be_statement_field($kind . ' level', $a['level'], 'int') : '-') . "\n";
    }
    return $out;
}

function be_archive_statement(array $archive, $index = null) {
    $out = BE_ARCHIVE_STATEMENT . "\n"
        . 'name ' . be_statement_field('archive name', $archive['name'] ?? '') . "\n"
        . 'bytes ' . be_statement_field('archive size', $archive['bytes'] ?? '', 'bytes') . "\n"
        . 'sha256 ' . be_statement_field('archive hash', $archive['sha256'] ?? '', 'sha256') . "\n";
    if ($index !== null) {
        $out .= 'index ' . be_statement_field('index name', $index['name'] ?? '')
            . ' ' . be_statement_field('index size', $index['bytes'] ?? '', 'bytes')
            . ' ' . be_statement_field('index hash', $index['sha256'] ?? '', 'sha256') . "\n";
    }
    return $out;
}

/**
 * Every run's tag, in order from the first. False when the key owes none;
 * exits BE_EXIT_TAG when one is missing or wrong.
 */
function be_verify_chain_tags(array $manifest, $data_key) {
    if (!be_key_requires_tags($data_key)) {
        return false;
    }
    $runs = $manifest['runs'] ?? [];
    if (!is_array($runs) || !$runs) {
        be_tag_fail('this chain manifest lists no runs, so nothing in it is vouched for.');
    }
    $prev = '-';
    $i = 0;
    foreach ($runs as $position => $run) {
        if ($position !== $i || !is_array($run) || (int)($run['seq'] ?? -1) !== $i) {
            be_tag_fail("this chain manifest's runs are not in order at run {$i}. It was altered; nothing is restored from it.");
        }
        $tag = $run['tag'] ?? null;
        if (!is_string($tag) || $tag === '') {
            be_tag_fail("this chain's key says every run carries a tamper tag, and run {$i} has none. "
                . 'The manifest was altered; nothing is restored from it.');
        }
        if (!hash_equals(be_tag($data_key, be_run_statement($manifest, $run, $prev)), $tag)) {
            be_tag_fail("run {$i} of this chain does not match its tamper tag. The manifest was altered, or this is not this chain's key; nothing is restored from it.");
        }
        $prev = $tag;
        $i++;
    }
    return true;
}

function be_verify_tagged_file($path, array $record, $what) {
    if (!is_string($path) || $path === '' || !is_file($path)) {
        be_tag_fail("the {$what} " . (string)$record['name'] . ' is not here to check against its tamper tag.');
    }
    clearstatcache(true, $path);
    if ((int)filesize($path) !== (int)$record['bytes']
            || !hash_equals((string)$record['sha256'], (string)hash_file('sha256', $path))) {
        be_tag_fail(basename($path) . " is not the {$what} its tamper tag names. It was changed or replaced; nothing is restored from it.");
    }
}

/**
 * A standalone archive against its envelope's tag. False when the key owes
 * none; exits BE_EXIT_TAG when the tag, the archive or the index is wrong.
 */
function be_verify_archive_tag(array $envelope, $data_key, $path, $index_path = null) {
    if (!be_key_requires_tags($data_key)) {
        return false;
    }
    $archive = $envelope['archive'] ?? null;
    $tag = $envelope['tag'] ?? null;
    if (!is_array($archive) || !is_string($tag) || $tag === '') {
        be_tag_fail("this backup's key says it carries a tamper tag, and its envelope has none. "
            . 'The envelope was altered; nothing is restored from it.');
    }
    $index = $envelope['index'] ?? null;
    if ($index !== null && !is_array($index)) {
        be_tag_fail("this backup's envelope does not read as the one its run wrote; nothing is restored from it.");
    }
    if (!hash_equals(be_tag($data_key, be_archive_statement($archive, $index)), $tag)) {
        be_tag_fail("this backup's tamper tag does not match its envelope. The envelope was altered; nothing is restored from it.");
    }
    if (!is_string($path) || $path === '') {
        be_tag_fail('this backup carries a tamper tag: pass --archive PATH (the archive this envelope belongs to) so it can '
            . 'be checked before its key is handed over.');
    }
    be_verify_tagged_file($path, $archive, 'archive');
    if (is_string($index_path) && $index_path !== '') {
        if ($index === null) {
            be_tag_fail(basename($index_path) . ' is not an offloaded-files index this backup wrote; nothing is restored from it.');
        }
        be_verify_tagged_file($index_path, $index, 'offloaded-files index');
    }
    return true;
}

/** Minimal --flag value parser. */
function be_opts(array $argv) {
    $opts = [];
    for ($i = 2; $i < count($argv); $i++) {
        $a = $argv[$i];
        if (strpos($a, '--') === 0) {
            $key = substr($a, 2);
            $val = ($i + 1 < count($argv) && strpos($argv[$i + 1], '--') !== 0) ? $argv[++$i] : true;
            $opts[$key] = $val;
        }
    }
    return $opts;
}

function be_require_opt(array $opts, $name) {
    $v = $opts[$name] ?? null;
    if (!is_string($v) || $v === '') {
        be_fail("--{$name} is required.");
    }
    return $v;
}

/**
 * Write restricted, creating nothing world-readable along the way.
 *
 * Defaults to owner-only, which is right for a plaintext data key: one process
 * mints it, uses it, and destroys it. Callers pass 0640 for the two things that
 * outlive the run and get read back by a different account — the site key and
 * the envelope sidecar — since the web user writes those on the scheduled run
 * and the deploy account reads them to restore from a shell.
 */
function be_write_private($path, $contents, $mode = 0600) {
    $old = umask(0077);
    $ok = @file_put_contents($path, $contents);
    umask($old);
    if ($ok === false) {
        be_fail("could not write {$path}.");
    }
    @chmod($path, $mode);
}

/**
 * The site's keypair, minting one on first use.
 *
 * Minting is no-clobber: two runs racing to create the key must not end with
 * one holding a keypair the file no longer names, because the backups it sealed
 * would then open only with the recovery key. link() fails when the destination
 * exists, which is the atomic "only if absent" that rename() does not give us;
 * the loser re-reads the winner's file.
 */
function be_site_secret($path) {
    if (is_file($path)) {
        $raw = @file_get_contents($path);
        // Existing-but-unreadable is not the same as absent: falling through to
        // the mint below would write a second key over a live one and orphan
        // the site recipient for every backup sealed to the first.
        if ($raw === false) {
            be_fail("the site key at {$path} exists but is not readable by "
                . (function_exists('posix_getpwuid') && function_exists('posix_geteuid')
                    ? (posix_getpwuid(posix_geteuid())['name'] ?? 'this user')
                    : 'this user')
                . ". Run fix_permissions.sh, or omit --site-key to seal to recovery alone.");
        }
        if (trim($raw) !== '') {
            $seed = base64_decode(trim($raw), true);
            if ($seed === false || strlen($seed) !== 32) {
                be_fail("the site key at {$path} is not a valid key. Move it aside to have a new one minted; "
                    . "backups already made stay openable with the recovery key.");
            }
            return $seed;
        }
    }

    $dir = dirname($path);
    if (!is_dir($dir)) {
        be_fail("the site key directory {$dir} does not exist.");
    }

    $seed = random_bytes(32);
    $tmp  = $path . '.' . getmypid() . '.tmp';
    be_write_private($tmp, base64_encode($seed), 0640);

    if (@link($tmp, $path)) {
        @unlink($tmp);
        return $seed;
    }
    @unlink($tmp);

    $raw = @file_get_contents($path);
    $won = ($raw === false) ? false : base64_decode(trim($raw), true);
    if ($won === false || strlen($won) !== 32) {
        be_fail("could not create the site key at {$path}.");
    }
    return $won;
}

/** A supplied secret as raw bytes (raw or base64): a 32-byte seed. */
function be_secret_bytes($secret) {
    $raw = trim((string)$secret);
    if ($raw === '') {
        be_fail('no key supplied.');
    }
    if (strlen($secret) !== 32) {
        $decoded = base64_decode($raw, true);
        if ($decoded !== false && $decoded !== '') {
            $raw = $decoded;
        }
    } else {
        $raw = $secret;
    }
    if (strlen($raw) !== 32) {
        be_fail('that is not a recovery key. Expected the base64 secret key, not a file path.');
    }
    return $raw;
}

/**
 * The recovery public key THIS site holds and has proven, as raw bytes.
 *
 * The only platform bootstrap in this tool, and it is here for a reason: whose
 * key a backup seals to is a fact about this machine, and reading it anywhere
 * else — argv, a job row, a management node — makes it a fact somebody else can
 * assert. BackupRecoveryKey::public_key() refuses an unset or unproven key, so
 * a site that has not finished recovery setup mints nothing rather than sealing
 * to a value nobody has ever opened a challenge with.
 */
function be_site_recovery_key() {
    // The web root is conventionally public_html/ but is not required to be, and
    // this tool has no configuration of its own to be told. One sibling holds
    // includes/PathHelper.php; that one is the site.
    $site_root = dirname(__DIR__, 2);
    $bootstrap = $site_root . '/public_html/includes/PathHelper.php';
    if (!is_file($bootstrap)) {
        $found = glob($site_root . '/*/includes/PathHelper.php');
        $bootstrap = (is_array($found) && count($found) === 1) ? $found[0] : '';
    }
    if ($bootstrap === '' || !is_file($bootstrap)) {
        be_fail("no Joinery site was found beside this tool (looked under {$site_root}), so the "
            . 'recovery key it holds cannot be read. mint runs on a live site; open and relabel are '
            . 'the modes that work without one.');
    }
    require_once($bootstrap);
    require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
    require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
    require_once(PathHelper::getIncludePath('includes/BackupRecoveryKey.php'));

    try {
        return BackupRecoveryKey::public_key();
    } catch (Throwable $e) {
        be_fail('this site has no proven recovery key of its own, so no backup taken here can be '
            . 'encrypted and none will run. Set one up at Admin -> System -> Backups on this site '
            . 'and open the verification challenge with it. (' . $e->getMessage() . ')');
    }
}

$mode = $argv[1] ?? '';

// ---------------------------------------------------------------------- mint

if ($mode === 'mint') {
    $opts        = be_opts($argv);
    $artifact    = be_require_opt($opts, 'artifact');
    $key_out     = be_require_opt($opts, 'key-out');
    $sidecar_out = be_require_opt($opts, 'sidecar-out');

    // Refused, not ignored. A caller passing a key believes it is choosing who
    // can open these archives, and it is not — saying so is the whole point.
    if (isset($opts['recovery-pub'])) {
        be_fail('--recovery-pub is refused. This site seals its backups to the recovery key it '
            . 'holds and has proven, read from its own settings; no caller supplies one. A job '
            . 'still passing this flag comes from a management node that is out of date.');
    }

    $recovery = be_site_recovery_key();

    $recipients = [['kind' => 'recovery', 'pub' => $recovery]];

    // The site recipient is what lets the site restore itself unattended. It is
    // optional only because a bare archive job may run somewhere with no site
    // config directory; recovery alone still opens the result.
    be_require_pq();
    $site_key_path = $opts['site-key'] ?? null;
    if (is_string($site_key_path) && $site_key_path !== '') {
        $recipients[] = ['kind' => 'site', 'pub' => (new XWing())->publicKey(be_site_secret($site_key_path))];
    }

    $data_key = base64_encode(random_bytes(32));

    $sealed = [];
    foreach ($recipients as $r) {
        $sealed[] = [
            'kind'        => $r['kind'],
            'alg'         => BE_ALG_XWING,
            'fingerprint' => hash('sha256', $r['pub']),
            'sealed'      => base64_encode(SealedBox::sealV2($data_key, $r['pub'])),
        ];
    }

    $envelope = [
        'version'    => BE_VERSION,
        'artifact'   => $artifact,
        'cipher'     => BE_CIPHER,
        'created'    => gmdate('Y-m-d\TH:i:s\Z'),
        'recipients' => $sealed,
    ];

    $json = json_encode($envelope, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        be_fail('could not encode the backup envelope.');
    }

    be_write_private($key_out, $data_key);
    be_write_private($sidecar_out, $json . "\n", 0640);

    // Names only — the caller needs to know where things landed, and neither of
    // these lines may ever carry key material into a job output row.
    fwrite(STDOUT, "ENVELOPE_KEY_FILE={$key_out}\n");
    fwrite(STDOUT, "ENVELOPE_SIDECAR={$sidecar_out}\n");
    fwrite(STDOUT, 'ENVELOPE_RECIPIENTS=' . implode(',', array_column($sealed, 'kind')) . "\n");
    exit(0);
}

// ---------------------------------------------------------------------- open

if ($mode === 'open') {
    $opts    = be_opts($argv);
    $sidecar = be_require_opt($opts, 'sidecar');

    $raw = @file_get_contents($sidecar);
    if ($raw === false) {
        be_fail("could not read the backup envelope at {$sidecar}.");
    }
    $envelope = json_decode($raw, true);
    if (!is_array($envelope)) {
        be_fail('this backup envelope is not readable JSON.');
    }

    // A chain writes one manifest.json and no separate sidecar, and carries its
    // envelope nested under "envelope". Accept either shape: this is the tool the
    // restore instructions send people to for a chain's data key, and at disaster
    // time nobody should have to know which of the two files they are holding.
    // Unwrap BEFORE the version check, so the version compared is the envelope's
    // own rather than the manifest's — they are separate formats that are free to
    // diverge, and comparing the wrong one would reject a readable envelope.
    $manifest = null;
    $manifest_actual = '';
    $manifest_vouched = false;
    if (isset($envelope['envelope']) && is_array($envelope['envelope'])) {
        // A chain manifest names every archive's size and hash, so the archives
        // are only as trustworthy as it is. A hash that is given is enforced
        // here; what vouches for a manifest given none is settled once its key
        // is open and says whether the chain carries tamper tags.
        $expected = strtolower(trim((string)($opts['manifest-sha256'] ?? '')));
        $manifest_actual = hash('sha256', $raw);
        if ($expected !== '') {
            if (!preg_match('/^[0-9a-f]{64}$/', $expected)) {
                be_fail('--manifest-sha256 takes the 64-character hex sha256 of the manifest.');
            }
            if (!hash_equals($expected, $manifest_actual)) {
                be_fail("this manifest's sha256 is {$manifest_actual}, not the {$expected} recorded when it was written. "
                    . 'It is not the manifest that run wrote; do not restore from it.');
            }
            $manifest_vouched = true;
        }
        $manifest = $envelope;
        $envelope = $envelope['envelope'];
    }

    if (!in_array((int)($envelope['version'] ?? 0), BE_READABLE_VERSIONS, true)) {
        be_fail('unsupported backup envelope version ' . (int)($envelope['version'] ?? 0)
            . '; this build reads versions ' . implode(' and ', BE_READABLE_VERSIONS) . '.');
    }
    $recipients = $envelope['recipients'] ?? null;
    if (!is_array($recipients) || !$recipients) {
        be_fail('this backup envelope lists no recipients.');
    }

    $private_path = $opts['private'] ?? null;
    if (is_string($private_path) && $private_path !== '') {
        $secret = @file_get_contents($private_path);
        if ($secret === false) {
            be_fail("could not read the key file at {$private_path}.");
        }
    } else {
        $secret = stream_get_contents(STDIN);
    }
    $secret = trim((string)$secret);
    if ($secret === '') {
        be_fail('no key supplied (use --private PATH or pipe the key on stdin).');
    }

    // An old public key is the same 32 bytes as a secret key, so only the
    // envelope can tell them apart — and the two mistakes need opposite fixes.
    $probe = base64_decode($secret, true);
    if ($probe !== false && in_array(strlen($probe), [SODIUM_CRYPTO_BOX_PUBLICKEYBYTES, 1216], true)) {
        foreach ($recipients as $r) {
            if (hash_equals((string)($r['fingerprint'] ?? ''), hash('sha256', $probe))) {
                be_fail('that is the PUBLIC half of the ' . (string)($r['kind'] ?? 'recovery') . ' key — it seals '
                    . 'backups but cannot open them. Supply the private key you saved when the keypair was generated.');
            }
        }
    }

    // Derive the seed's public key and open the X-Wing recipient whose
    // recorded fingerprint matches.
    $raw_secret = be_secret_bytes($secret);
    be_require_pq();
    $v2_fpr = hash('sha256', (new XWing())->publicKey($raw_secret));

    $data_key = false;
    foreach ($recipients as $r) {
        $blob = base64_decode((string)($r['sealed'] ?? ''), true);
        if ($blob === false || $blob === '' || ($r['alg'] ?? '') !== BE_ALG_XWING) {
            continue;
        }
        $fpr = (string)($r['fingerprint'] ?? '');
        if ($fpr !== '' && !hash_equals($fpr, $v2_fpr)) {
            continue;
        }
        try {
            $data_key = SealedBox::openV2($blob, $raw_secret);
            break;
        } catch (RuntimeException $e) {
            continue;
        }
    }

    if ($data_key === false) {
        be_fail('that key does not open this backup. The envelope is sealed to: '
            . implode(', ', array_column($recipients, 'kind')) . '.');
    }

    // Nothing is handed over until what the key opens is vouched for: by its
    // tamper tags where the key says it carries them, and for a chain from
    // before tags by the hash recorded when its manifest was written.
    if ($manifest !== null) {
        if (!be_verify_chain_tags($manifest, $data_key) && !$manifest_vouched) {
            if (!empty($opts['trust-bucket-manifest'])) {
                fwrite(STDERR, "WARNING: nothing vouches for this manifest (sha256 {$manifest_actual}). Its archives are checked against "
                    . "it, so a replaced manifest would pass a replaced archive. Opened only because --trust-bucket-manifest was given.\n");
            } else {
                be_fail("this chain carries no tamper tags, so its manifest is opened against its expected sha256: pass "
                    . "--manifest-sha256 with the hash the management node shows beside the run, or the one in the run's ledger "
                    . "file in the bucket ({space}/ledger/{run}.json). This manifest's sha256 is {$manifest_actual}. Only for a "
                    . "bucket with neither, pass --trust-bucket-manifest.");
            }
        }
    } else {
        $archive_path = $opts['archive'] ?? null;
        $index_path   = $opts['index'] ?? null;
        be_verify_archive_tag($envelope, $data_key, is_string($archive_path) ? $archive_path : '',
            is_string($index_path) ? $index_path : '');
    }

    $key_out = $opts['key-out'] ?? null;
    if (is_string($key_out) && $key_out !== '') {
        be_write_private($key_out, $data_key);
        fwrite(STDOUT, "ENVELOPE_KEY_FILE={$key_out}\n");
    } else {
        fwrite(STDOUT, $data_key . "\n");
    }
    exit(0);
}

// -------------------------------------------------------------- verify-chain

if ($mode === 'verify-chain') {
    $opts = be_opts($argv);
    $manifest_path = be_require_opt($opts, 'manifest');
    $key_path = be_require_opt($opts, 'key-file');

    $raw = @file_get_contents($manifest_path);
    if ($raw === false) {
        be_fail("could not read the chain manifest at {$manifest_path}.");
    }
    $manifest = json_decode($raw, true);
    if (!is_array($manifest) || !is_array($manifest['runs'] ?? null)) {
        be_fail('this chain manifest is not readable JSON.');
    }
    $data_key = @file_get_contents($key_path);
    if ($data_key === false || be_key_text($data_key) === '') {
        be_fail("could not read the chain key at {$key_path}.");
    }
    fwrite(STDOUT, 'CHAIN_TAGS=' . (be_verify_chain_tags($manifest, $data_key) ? 'verified' : 'none') . "\n");
    exit(0);
}

// ------------------------------------------------------------------- relabel

// The data key has to exist before the backup runs, but the archive's name is
// only settled once the engine has written it (the engine stamps its own
// timestamp). So the envelope is minted under a working name and renamed to sit
// beside the finished archive. Only the label moves — the sealed keys are
// untouched, so this can never invalidate an envelope.
if ($mode === 'relabel') {
    $opts     = be_opts($argv);
    $sidecar  = be_require_opt($opts, 'sidecar');
    $artifact = be_require_opt($opts, 'artifact');
    $out      = $opts['out'] ?? ($artifact . '.keys.json');

    $raw = @file_get_contents($sidecar);
    if ($raw === false) {
        be_fail("could not read the backup envelope at {$sidecar}.");
    }
    $envelope = json_decode($raw, true);
    if (!is_array($envelope) || !is_array($envelope['recipients'] ?? null)) {
        be_fail('this backup envelope is not readable JSON.');
    }

    $envelope['artifact'] = basename($artifact);
    $json = json_encode($envelope, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        be_fail('could not encode the backup envelope.');
    }

    be_write_private($out, $json . "\n", 0640);
    if (realpath($sidecar) !== realpath($out)) {
        @unlink($sidecar);
    }
    fwrite(STDOUT, "ENVELOPE_SIDECAR={$out}\n");
    exit(0);
}

// ------------------------------------------------------------------ site-key

if ($mode === 'site-key') {
    $opts = be_opts($argv);
    $path = be_require_opt($opts, 'site-key');
    be_require_pq();
    fwrite(STDOUT, base64_encode((new XWing())->publicKey(be_site_secret($path))) . "\n");
    exit(0);
}

be_usage();
exit(1);
