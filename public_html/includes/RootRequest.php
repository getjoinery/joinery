<?php
/**
 * RootRequest — how the web side asks for something only root can do.
 *
 * The code tree belongs to root and the PHP pool cannot write it
 * (specs/implemented/read_only_tree.md). That closes the door an attacker walked through —
 * one bug that made the web server write a file used to leave PHP in the tree,
 * and the tree is what the next request runs — but it also takes away the
 * upgrade, plugin and theme installs, and the other operator actions that used
 * to write the tree from inside a web request.
 *
 * Those become requests. The web side writes a small JSON file naming a KIND
 * and its arguments; the root actor (the host converger, running
 * _plugin_installers_start.sh as root on a timer) reads it, runs the command
 * that kind maps to from the root-owned tree, and records the transcript.
 *
 * What crosses is a name, never a command. `kind` is checked against a closed
 * set here and mapped to a command by the runner; `args` are stored verbatim
 * and validated by the CLI that carries the kind out, which is the only thing
 * that knows what a valid argument for it looks like. Nothing in a request file
 * is ever passed to a shell by this class. Three kinds are carried out by the
 * runner itself. host_helper names one of a fixed table of root helpers and
 * its words, each held to HELPER_WORD (see HELPERS). run_plugin_installer and
 * run_plugin_remover are the other two, and their `plugin`
 * argument becomes one quoted shell word there - only after it matches
 * ^[a-z][a-z0-9_]{1,49}$ and names, for the installer, an active plugin with a
 * host_installer, or, for the remover, a plugin whose row says uninstalled
 * (PluginRemoval::refusal). These three are the only kinds whose arguments do.
 *
 * A request is a file rather than a database row on purpose: the root actor
 * runs with no settings and no database, and adding either to the one process
 * that repairs a broken box would mean a box too broken to reach its database
 * is a box that cannot be repaired.
 *
 * @version 1.17 - data_root_encrypt is gone: a data root is encrypted with the install or never
 * @version 1.16 - EXIT_TOO_NEW: an install refused because its package is from a newer release than this site
 * @version 1.15 - remove_theme {name}: a deleted theme's files, as remove_plugin for a plugin's (ThemeRemoval)
 * @version 1.14 - $queue_stand_in: under the test harness every kind of request goes to a folder nothing reads, where
 *                only helper calls were stopped before
 * @version 1.13 - host_helper {helper, argv, stdin}: one of the plugins' root helpers, asked for through the queue
 *                because a PHP service that may not gain privileges has no sudo (specs/php_service_sandbox.md D3).
 *                helper() submits one and waits for root's answer, or runs the helper itself when the caller is
 *                root; await() is the wait. HELPERS mirrors the runner's table.
 * @version 1.12 - publish_upgrade {notes}: a site that republishes what it received publishes from its own
 *                Upgrades page while another management node manages it (its agent takes jobs only from there)
 * @version 1.11 - reconcile_composer is gone: a plugin ships its libraries in its own vendor/ (specs/plugin_own_vendor.md)
 * @version 1.10 - the install_package note names the publishing box, which takes no unsigned package (D6)
 * @version 1.9 - a request written into a queue that moved while it was being written is taken back and
 *                refused out loud (reviewer1 B4)
 * @version 1.8 - the queue and the transcripts are where RootState says: root's /var/lib/joinery/sites/<site>
 *                when it exists, the fixture layout under the site root otherwise (specs/shell_command_audit.md D1)
 * @version 1.7 - run_plugin_remover {plugin}: a plugin uninstall whose manifest declares a host_remover runs it
 *                as root and then removes the plugin's files, in one request (specs/plugin_host_removal.md D6).
 *                One per plugin at a time, as run_plugin_installer.
 * @version 1.6 - run_plugin_installer {plugin}: the Plugins page's Run setup again. A second click while one
 *                is queued or running returns the first one's id (plugin_installer_from_the_browser.md D1).
 * @version 1.5 - actorState() reads HostConvergerNotice::runState(): a converger installed minutes ago is
 *                present while its first tick comes, so a new site's upload pages no longer say it has not run
 * @version 1.5 - data_root_tpm2_off: the TPM2 chip no longer opens this server's data root, and data_root_encrypt
 *                takes tpm2 'off' (B43); only the stricter way, since the queue is the web user's to write.
 * @version 1.4 - data_root_encrypt, data_root_reseal and data_root_rekey: a self-hosted server's data root encrypted, and its
 *                break-glass copy sealed, to this site's own recovery key from its Backups page (WP4).
 * @version 1.3 - install_package carries `replace` (the operator confirmed
 *                replacing an installed package from the replace panel), and
 *                set_receives_upgrades handles plugins as well as themes
 *                (specs/package_replace_on_upload.md WP1, WP3).
 * @version 1.2 - remove_plugin: the file half of a plugin uninstall. The web
 *                side marks the row uninstalled; root checks that (and the
 *                manifest's is_system) before deleting the directory
 *                (specs/post_release_fleet_defects.md B1).
 * @version 1.1 - install_package: root verifies a staged package before it
 *                moves it, so the kind the read-only tree left out is back
 *                (specs/package_signing.md WP3). request() reads a request's
 *                body back for the page that has to answer a refusal.
 *                install_theme is install_plugin for a theme, so the
 *                marketplace page and the API install both by request (WP4).
 * @version 1.0
 */
class RootRequest {

	/**
	 * Everything root will do on the web side's behalf. A kind not on this
	 * list is refused here, before anything is written.
	 *
	 * Each maps to one command in _plugin_installers_start.sh. Adding a kind
	 * means adding it in both places, and the mechanical test holds the two
	 * lists to each other.
	 */
	const KINDS = array(
		'upgrade',                 // php utils/upgrade.php --verbose
		'install_plugin',          // fetch from the upgrade source, verify, DB install
		'install_theme',           // the same for a theme
		'install_package',         // a staged upload: verify, then install (see below)
		'write_agent_files',
		'save_doc',
		'set_receives_upgrades',   // {type, name, value}: the fork mark in a theme's or plugin's live manifest
		'remove_plugin',           // delete plugins/<name> once its row says uninstalled (PluginRemoval)
		'remove_theme',            // delete theme/<name> once its row says uninstalled and the site does not use it (ThemeRemoval)
		'data_root_reseal',        // seal the data root's break-glass copy to this site's own proven recovery key
		'data_root_rekey',         // re-encrypt this server's data root under a new volume key (a key that may have been seen)
		'data_root_tpm2_off',      // {}: the TPM2 chip no longer opens this server's data root; each boot asks for its key
		'run_plugin_installer',    // {plugin}: run one active plugin's host_installer now (carried out by the runner itself)
		'run_plugin_remover',      // {plugin}: run an uninstalled plugin's host_remover, then delete plugins/<name> (the runner itself)
		'publish_upgrade',         // {notes}: republish the release this site runs (a site that may not mint only)
		'host_helper',             // {helper, argv, stdin?}: one of HELPERS, with its words (the runner itself)
	);

	/**
	 * The root helpers a host_helper request may name, and the first word
	 * each may be given; '-' is a helper that takes no verb and exactly one
	 * word (a domain). The runner holds the same table
	 * (_plugin_installers_start.sh, host_helper_verbs) and is the one that
	 * decides: this copy refuses a mistake before anything is queued, and
	 * tests/unit/root_request_test.php holds the two to each other. A
	 * removal is not here: that is run_plugin_remover's.
	 */
	const HELPERS = array(
		'joinery-dkim-add'      => '-',
		'joinery-dkim-remove'   => '-',
		'joinery-mail-listener' => 'on off',
		'joinery-mail-gateway'  => 'on off status csr install-cert',
		'office-editor-ctl'     => 'off',
	);

	/** The helpers whose verb is followed by more words; every other takes exactly one word. */
	const HELPER_MORE_WORDS = array('joinery-mail-gateway');

	/** Where the helpers are installed. */
	const HELPER_DIR = '/usr/local/sbin';

	/**
	 * Every word handed to a helper: a letter or digit first, then letters,
	 * digits and . _ : , - only. No word can be an option, a path or shell
	 * syntax. Verbs, site names, domains and addresses all fit.
	 */
	const HELPER_WORD = '/^[A-Za-z0-9][A-Za-z0-9._:,-]{0,252}$/D';

	/** The most words, and the most input text, a helper request carries. */
	const HELPER_MAX_WORDS = 8;
	const HELPER_MAX_STDIN = 65536;

	/** How long a root caller lets a helper run, as the runner does. */
	const HELPER_TIMEOUT = 600;
	/*
	 * run_plugin_installer (plugin_installer_from_the_browser.md D1)
	 * adds no power: root reads only the plugin's name from the request, and
	 * works out the installer, its trust and its signature from the root-owned
	 * tree, exactly as the daily pass does. A forged request makes an install
	 * happen sooner; it cannot change what runs. utils/root_request.php
	 * refuses it, since only the runner may carry it out.
	 *
	 * run_plugin_remover (plugin_host_removal.md D6) is the uninstall moment
	 * of a plugin that declares a host_remover: one request, because two from
	 * one call run in random order and the files would be gone before the
	 * remover half the time. Root reads the plugin's name, asks the same
	 * checks remove_plugin asks (the row says uninstalled and not active, the
	 * manifest not is_system, a real directory under plugins/) through
	 * utils/root_request.php, runs the declared remover under the installer's
	 * trust and signature checks, and only then removes the directory through
	 * the same path remove_plugin uses. A forged request for an installed
	 * plugin is refused before anything runs.
	 *
	 * publish_upgrade is how a site that serves releases, and is managed by
	 * another management node, publishes: its agent takes jobs only from that
	 * node, and a management node upgrades a site but does not publish for it.
	 * Root carries it out only on a site that may not mint a version
	 * (DeploymentHelper::mayMintReleaseVersion()), where a publish republishes
	 * the signed release the site runs, file for file against its manifest: a
	 * forged request signs no new code. The notes are the one argument, and
	 * reach the publisher as one argv word.
	 */
	/*
	 * data_root_reseal, data_root_rekey, data_root_tpm2_off
	 * (specs/hosted_data_promise_disk_encryption.md WP4, D2, D8): an encrypted
	 * server not hosted by an operator, sealed and re-keyed from its own
	 * Backups page. No kind encrypts one that is not: a data root is encrypted
	 * with the install or never, so a broken-into site cannot ask for it. The
	 * request carries nothing; root reads the conditions (DataRootStatus) and
	 * the key itself. The key is this site's backup recovery key, the one every
	 * backup is already sealed to, so a web tier that could swap it to its own
	 * (it is a setting) already has the backups; the break-glass copy trusts
	 * nothing the backups do not. data_root_tpm2_off can only make the machine
	 * stricter: from then on the TPM2 chip never opens the data root (B43).
	 * Nothing read from a request lets the chip back in; that is root's own
	 * command (joinery_data_root.sh tpm2 on).
	 */

	/**
	 * install_package {type, staged_dir, replace?, unsigned_ack?} — install a
	 * package the web side unpacked and checked under uploads/staging.
	 *
	 * `replace: true` says the operator confirmed, on the replace panel, that
	 * the installed copy of the same name is to be set aside for this one.
	 * The dispatcher turns it into the installer's --replace and nothing
	 * else. It is safe to read from the request for the same reason `type`
	 * and `staged_dir` are: it decides what happens to the directory that is
	 * there, never whether anything installs — that stays with the verdict
	 * and the acknowledgement below. Without it, an upload of an installed
	 * name is refused (exit 2) with the current copy untouched.
	 *
	 * WHY THIS KIND IS SAFE TO HAVE. Both this queue and uploads/staging are
	 * www-data-writable — they have to be, the web side writes them — so a
	 * request file proves only that something running as the web user wrote
	 * it, never that an operator asked. A kind that moved a staged directory
	 * into the tree on the strength of the request alone would turn the
	 * read-only tree's own premise (one bug that lets an attacker write one
	 * file) into root code execution: stage a plugin.json and a
	 * migrations/migrations.php, queue the request, and root moves it into
	 * plugins/ and includes the migration.
	 *
	 * So root does not trust the request. It copies the staged directory into
	 * a working directory of its own and asks who built it
	 * (PackageSignature::verify, against config/release_verify_keys — a file
	 * root owns). A package our release key signed installs: the bytes came
	 * from us whoever queued the request, which is the same trust
	 * `install_plugin` places in a marketplace download. Anything else is
	 * refused, and the request fails with exit 3 and the verdict in its
	 * transcript.
	 *
	 * The one way past the refusal is `unsigned_ack`: the owner's answer to
	 * the warning page, minted by PackageAcknowledgement::mint() behind a
	 * fresh second-factor confirmation and checked by root through
	 * PackageAcknowledgement::check() before anything moves. An acknowledged
	 * unsigned package installs under the unsigned restrictions: its
	 * migrations run as the web user rather than root, its row records
	 * plg_trust = 'unsigned' (thm_trust for a theme), every superadmin is
	 * emailed, and the event log has a row. The marker behind the
	 * acknowledgement is a database row, which the pool writes — so an
	 * attacker already running code in the web tier can forge one and have
	 * root copy PHP into the tree. That attacker is the accepted residual;
	 * what they cannot do is run anything as root (the publishing box, whose
	 * host installers run unverified, takes no unsigned package at all:
	 * PackageAcknowledgement::refusal()), and what a stolen admin session
	 * cannot do is produce the marker at all.
	 *
	 * The shell command still works for a self-hoster with one:
	 *
	 *     php utils/install_extension.php plugin --staged=<dir> [--acknowledged]
	 */
	const PACKAGE_KIND = 'install_package';

	/** The exit code a refused-unverified install_package records: the one outcome with a next step for the operator. */
	const EXIT_UNVERIFIED = 3;

	/** The exit code of an install whose package is from a newer release than this site: its `refused: ` line is the answer to show. */
	const EXIT_TOO_NEW = 4;

	/** Where requests, their transcripts and their outcomes live. */
	/** The fixture layout, under the site root, where no root directory exists (RootState). */
	const QUEUE_DIR = 'cache/root_requests';
	const LOG_DIR   = 'logs/root_requests';

	/** A request still queued after this long is reported, never dropped. */
	const STALE_AFTER = 86400;

	/**
	 * The exit code the runner records against a request no run ever finished —
	 * one that was in flight when its runner was killed. EX_TEMPFAIL, chosen
	 * because no handler produces it and because it is a NUMBER: the word that
	 * used to be written here cast to 0, and the page said "Failed, exit 0".
	 */
	const ABANDONED_EXIT = 75;

	// ---- submitting --------------------------------------------------------

	/**
	 * Queue a request. Returns its id.
	 *
	 * The id carries the submission time so the runner can take the oldest
	 * first by name alone, without stat'ing every file, and enough randomness
	 * that two submissions in the same second cannot collide.
	 *
	 * @throws InvalidArgumentException on a kind that is not in KINDS
	 */
	public static function submit(string $kind, array $args = array(), ?int $user_id = null): string {
		if (!in_array($kind, self::KINDS, true)) {
			throw new InvalidArgumentException(
				'RootRequest: unknown kind "' . $kind . '". Known kinds: ' . implode(', ', self::KINDS));
		}

		// One install (or removal) at a time per plugin: a second click returns
		// the request already queued or running. pending() carries no
		// arguments, so each body is read.
		if ($kind === 'run_plugin_installer' || $kind === 'run_plugin_remover') {
			$existing = self::open_plugin_request($kind, (string)($args['plugin'] ?? ''));
			if ($existing !== null) {
				return $existing;
			}
		}

		$dir = self::queue_dir();
		if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
			throw new RuntimeException('RootRequest: could not create the queue directory at ' . $dir);
		}

		$id = time() . '-' . bin2hex(random_bytes(4));
		$body = json_encode(array(
			'kind'         => $kind,
			'args'         => $args,
			'requested_by' => $user_id,
			'requested_at' => time(),
		), JSON_UNESCAPED_SLASHES);

		// json_encode returns false on invalid UTF-8, which a save_doc body can
		// carry. Writing `false` queued an empty file that root refused with
		// exit 2 and no transcript — a save that failed for a reason nobody
		// could see. Refuse here, where the caller can say so.
		if ($body === false) {
			throw new InvalidArgumentException(
				'RootRequest: the arguments for "' . $kind . '" could not be encoded ('
				. json_last_error_msg() . '). Content has to be valid UTF-8.');
		}

		// Written under a temp name and renamed, so the runner can never read a
		// half-written request — it polls this directory on a timer and has no
		// way to know a write is in progress.
		$path = $dir . '/' . $id . '.json';
		$temp = $path . '.tmp';
		if (@file_put_contents($temp, $body) === false) {
			throw new RuntimeException('RootRequest: could not write the request at ' . $temp);
		}
		@chmod($temp, 0640);
		if (!@rename($temp, $path)) {
			@unlink($temp);
			throw new RuntimeException('RootRequest: could not place the request at ' . $path);
		}
		// Root's first run makes its own queue and carries over what waited in
		// the old one exactly once. A request written into the old queue in the
		// moment between that run's start and this write would be removed with
		// the old queue and never carried out, so it is taken back and the caller
		// told, rather than lost in silence (specs/shell_command_audit.md B4).
		if (self::queue_dir() !== $dir) {
			@unlink($path);
			throw new RuntimeException('RootRequest: the server is moving its request queue; try again in a moment.');
		}

		return $id;
	}

	/** The id of a $kind (run_plugin_installer or run_plugin_remover) request for this plugin still queued or running, or null. */
	private static function open_plugin_request(string $kind, string $plugin): ?string {
		$paths = array_merge(glob(self::queue_dir() . '/*.json') ?: array(),
		                     glob(RootState::outcomeDir() . '/running/*.json') ?: array());
		foreach ($paths as $path) {
			$body = json_decode((string)@file_get_contents($path), true);
			if (is_array($body) && ($body['kind'] ?? null) === $kind
				&& is_array($body['args'] ?? null) && ($body['args']['plugin'] ?? null) === $plugin) {
				return basename($path, '.json');
			}
		}
		return null;
	}

	// ---- a root helper ------------------------------------------------------

	/** Stands in for the whole of helper() in tests: fn(helper, argv, stdin, wait) => helper()'s answer. */
	public static $helper_stand_in = null;

	/**
	 * Why these are not a helper request root would carry out, or null when
	 * they are. The runner asks the same questions again.
	 */
	public static function helperRefusal(string $helper, array $argv, string $stdin = ''): ?string {
		if (!isset(self::HELPERS[$helper])) {
			return 'no helper of that name may be asked for';
		}
		if (count($argv) > self::HELPER_MAX_WORDS) {
			return 'too many words';
		}
		foreach ($argv as $word) {
			if (!is_string($word) || preg_match(self::HELPER_WORD, $word) !== 1) {
				return 'a word is not letters, digits and . _ : , - with a letter or digit first';
			}
		}
		$argv = array_values($argv);
		if (self::HELPERS[$helper] === '-') {
			if (count($argv) !== 1) {
				return $helper . ' takes exactly one word';
			}
		} elseif (!isset($argv[0]) || !in_array($argv[0], explode(' ', self::HELPERS[$helper]), true)) {
			return $helper . ' may be asked for: ' . self::HELPERS[$helper];
		} elseif (count($argv) !== 1 && !in_array($helper, self::HELPER_MORE_WORDS, true)) {
			return $helper . ' takes exactly one word';
		}
		if (strlen($stdin) > self::HELPER_MAX_STDIN) {
			return 'the input text is too long';
		}
		return null;
	}

	/**
	 * Run one of the plugins' root helpers and say what came of it.
	 *
	 * A caller that is root runs the helper itself: an upgrade or an
	 * installer already holds the runner's lock, and a request made there
	 * would wait on the runner that is running it. Any other caller queues a
	 * host_helper request and waits up to $wait seconds for root's answer.
	 *
	 * state is 'done' (the helper ran; code and output are its own),
	 * 'refused' (nothing was asked: output says why), or 'queued' (root has
	 * not answered inside $wait; id names the request, and await() or
	 * status() reads it later). A caller that does something after a helper
	 * succeeds must cope with 'queued': the helper may still succeed, so what
	 * the site believes afterwards is read from a fact on disk or from the
	 * request's outcome, never assumed from this answer. $asked, if given, is
	 * called with the request's id as soon as it is queued, before the wait.
	 *
	 * @return array{state:string, code:?int, output:string, id:?string}
	 */
	public static function helper(string $helper, array $argv, string $stdin = '', int $wait = 25, ?int $user_id = null, ?callable $asked = null): array {
		$argv = array_values($argv);
		if (self::$helper_stand_in !== null) {
			return (self::$helper_stand_in)($helper, $argv, $stdin, $wait);
		}
		$refusal = self::helperRefusal($helper, $argv, $stdin);
		if ($refusal !== null) {
			return array('state' => 'refused', 'code' => null, 'output' => $refusal, 'id' => null);
		}
		if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
			return self::run_helper_as_root($helper, $argv, $stdin);
		}
		try {
			$args = array('helper' => $helper, 'argv' => $argv);
			if ($stdin !== '') {
				$args['stdin'] = $stdin;
			}
			$id = self::submit('host_helper', $args, $user_id);
		} catch (\Throwable $e) {
			return array('state' => 'refused', 'code' => null, 'output' => $e->getMessage(), 'id' => null);
		}
		// Before the wait: a caller that must know the outcome whatever
		// becomes of this process keeps the id now. A PHP restart during the
		// wait (an upgrade is the usual reason root is slow) ends the caller,
		// and root still carries the request out.
		if ($asked !== null) {
			$asked($id);
		}
		$answer = self::await($id, $wait);
		return array('state' => $answer['state'], 'code' => $answer['code'], 'output' => $answer['output'], 'id' => $id);
	}

	/**
	 * Wait up to $seconds for request $id to be carried out.
	 *
	 * @return array{state:string, code:?int, output:string} state is 'done'
	 *         once root has finished with it, whatever the exit code, and
	 *         'queued' while it has not (waiting, or running).
	 */
	public static function await(string $id, float $seconds): array {
		$until = microtime(true) + max(0.0, $seconds);
		$pause = 50000;
		while (true) {
			clearstatcache();
			$status = self::status($id);
			if ($status['state'] === 'done' || $status['state'] === 'failed') {
				// The exit file is written before the request is moved, so a
				// finished request always has its code.
				return array('state' => 'done', 'code' => $status['exit_code'], 'output' => trim(self::transcript($id)));
			}
			if (microtime(true) >= $until) {
				return array('state' => 'queued', 'code' => null, 'output' => '');
			}
			usleep($pause);
			$pause = min(500000, (int)($pause * 1.5));
		}
	}

	/** The line a page shows when root has not answered a helper request in time. */
	public static function helperQueuedNote(): string {
		$warning = self::actorWarning();
		return $warning !== '' ? $warning
			: 'The server has the request and has not carried it out yet; it is busy with an upgrade or an install. It will be done when that finishes.';
	}

	/** A root caller's own run of a helper: no shell, the words as given. */
	private static function run_helper_as_root(string $helper, array $argv, string $stdin): array {
		$path = self::HELPER_DIR . '/' . $helper;
		if (!is_file($path) || is_link($path)) {
			return array('state' => 'done', 'code' => 2, 'output' => $helper . ' is not installed on this server', 'id' => null);
		}
		$proc = @proc_open(array('timeout', '-k', '10', (string)self::HELPER_TIMEOUT, $path, ...$argv),
			array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('redirect', 1)), $pipes);
		if (!is_resource($proc)) {
			return array('state' => 'done', 'code' => 2, 'output' => $helper . ' could not be started', 'id' => null);
		}
		if ($stdin !== '') {
			fwrite($pipes[0], $stdin);
		}
		fclose($pipes[0]);
		$output = trim((string)stream_get_contents($pipes[1]));
		fclose($pipes[1]);
		return array('state' => 'done', 'code' => proc_close($proc), 'output' => $output, 'id' => null);
	}

	// ---- reading back ------------------------------------------------------

	/**
	 * What became of a request.
	 *
	 * State is where the file is, not a field inside it: the runner moves a
	 * request between directories as it goes, so a run killed mid-way leaves a
	 * request that reads as `running` rather than one whose file claims a state
	 * nothing reached.
	 *
	 * @return array{state:string, id:string, kind:?string, exit_code:?int,
	 *               requested_at:?int, finished_at:?int}
	 */
	public static function status(string $id): array {
		$id = self::clean_id($id);
		$out = array('state' => 'unknown', 'id' => $id, 'kind' => null,
			'exit_code' => null, 'abandoned' => false,
			'requested_at' => null, 'finished_at' => null);
		if ($id === '') {
			return $out;
		}

		foreach (array('' => 'queued', 'running/' => 'running',
		               'done/' => 'done', 'failed/' => 'failed') as $sub => $state) {
			$base = ($sub === '' ? self::queue_dir() . '/' : RootState::outcomeDir() . '/' . $sub);
			$path = $base . $id . '.json';
			if (!is_file($path)) {
				continue;
			}
			$out['state'] = $state;
			$body = json_decode((string)@file_get_contents($path), true);
			if (is_array($body)) {
				$out['kind'] = isset($body['kind']) ? (string)$body['kind'] : null;
				$out['requested_at'] = isset($body['requested_at']) ? (int)$body['requested_at'] : null;
			}
			$exit_file = $base . $id . '.exit';
			if (is_file($exit_file)) {
				$raw = trim((string)@file_get_contents($exit_file));
				// Only a number is an exit code. Anything else is a file that
				// was not written by the runner, and reading it as 0 would
				// report a failure as a success.
				$out['exit_code'] = preg_match('/^\d+$/', $raw) === 1 ? (int)$raw : null;
				$out['abandoned'] = ($out['exit_code'] === self::ABANDONED_EXIT);
				$out['finished_at'] = (int)@filemtime($exit_file);
			}
			return $out;
		}

		return $out;
	}

	/**
	 * A request's body — kind, args, requested_by, requested_at — wherever it
	 * is in the queue, or null when there is no such request. The warning
	 * page reads a refused install_package back through this to learn what
	 * was staged, rather than trusting a directory named in the URL.
	 */
	public static function request(string $id): ?array {
		$id = self::clean_id($id);
		if ($id === '') {
			return null;
		}
		foreach (array('', 'running/', 'done/', 'failed/') as $sub) {
			$path = ($sub === '' ? self::queue_dir() . '/' : RootState::outcomeDir() . '/' . $sub) . $id . '.json';
			if (!is_file($path)) {
				continue;
			}
			$body = json_decode((string)@file_get_contents($path), true);
			return is_array($body) ? $body : null;
		}
		return null;
	}

	/** The run's output so far. Empty until the runner has started it. */
	public static function transcript(string $id): string {
		$id = self::clean_id($id);
		if ($id === '') {
			return '';
		}
		$path = RootState::requestLogDir() . '/' . $id . '.log';
		return is_file($path) ? (string)@file_get_contents($path) : '';
	}

	/**
	 * Requests waiting to be carried out, oldest first, with the age of each.
	 * Used by the admin notice: a queue that is not moving is a box whose root
	 * actor has stopped, and that is worth saying out loud.
	 */
	public static function pending(): array {
		$out = array();
		foreach (glob(self::queue_dir() . '/*.json') ?: array() as $path) {
			$body = json_decode((string)@file_get_contents($path), true);
			$out[] = array(
				'id'           => basename($path, '.json'),
				'kind'         => is_array($body) && isset($body['kind']) ? (string)$body['kind'] : null,
				'requested_at' => is_array($body) && isset($body['requested_at'])
					? (int)$body['requested_at'] : (int)@filemtime($path),
			);
		}
		usort($out, function ($a, $b) { return $a['requested_at'] <=> $b['requested_at']; });
		return $out;
	}

	/** The oldest pending request's age in seconds, or null when none wait. */
	public static function oldest_pending_age(): ?int {
		$pending = self::pending();
		if (!$pending) {
			return null;
		}
		return max(0, time() - (int)$pending[0]['requested_at']);
	}

	// ---- is there anybody to carry it out ----------------------------------

	/**
	 * Whether this machine has a root actor, which decides whether a page
	 * should promise that a request will be carried out.
	 *
	 * present — a converger is installed and has run recently, or was installed
	 *           minutes ago and its first tick is coming.
	 * stale   — installed, but its last run is older than a converger's day, or
	 *           it has never run although it was installed long enough ago to.
	 * absent  — no timer and no cron entry: nothing will pick a request up.
	 *
	 * HostConvergerNotice::runState() decides; this is its answer in three words.
	 */
	public static function actorState(): string {
		switch (HostConvergerNotice::runState(HostConvergerNotice::facts(), time())) {
			case 'absent':
				return 'absent';
			case 'fresh':
			case 'starting':
				return 'present';
			default:
				return 'stale';
		}
	}

	/**
	 * The line a page shows above a button that submits a request, when this
	 * machine cannot promise to carry one out. Empty when it can.
	 *
	 * The request is still written either way — a converger that comes back
	 * finds it waiting. What is never done is letting a button look like it
	 * worked on a box where nothing will act on it.
	 */
	public static function actorWarning(): string {
		switch (self::actorState()) {
			case 'absent':
				return 'This machine has no root actor; the request will wait until one runs.';
			case 'stale':
				return 'This machine\'s root actor has not run recently; the request will wait until it does.';
			default:
				return '';
		}
	}

	// ---- internals ---------------------------------------------------------

	/**
	 * A folder that stands in for root's queue in tests. A suite run from a
	 * terminal or from the dashboard is able to write the real queue, and root
	 * carries out what it finds there, so the harness points every suite at a
	 * folder nothing reads (tests/lib/harness.php). Null is the real queue.
	 */
	public static ?string $queue_stand_in = null;

	private static function queue_dir(): string {
		return self::$queue_stand_in ?? RootState::queueDir();
	}

	/**
	 * An id is `<unix>-<8 hex>` and nothing else. Every caller of status() and
	 * transcript() is reachable from a request parameter, and both build a path
	 * from what they are given.
	 */
	private static function clean_id(string $id): string {
		return preg_match('/^\d{9,12}-[0-9a-f]{8}$/', $id) === 1 ? $id : '';
	}
}
