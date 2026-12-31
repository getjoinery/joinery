<?php
/**
 * ReleaseVerifier - checks, from anywhere, that a published Joinery release
 * is the public code and is in the public log (spec release_transparency, D7).
 * utils/verify_release.php is its command line.
 *
 * WHAT IT PROVES. The release statement names the public commits a release
 * was built from (core C, agent A) and a hash for every artifact. The checks:
 *
 *  1. The statement is signed by a statement key the commit C lists, its log
 *     entry is proven under a checkpoint key C lists, and the keys it says the
 *     release installs are exactly the ones C's release_keys/ gives. A key
 *     chain, when present, walks from genesis.
 *  2. Every log key C lists is one Sigstore's trusted root publishes.
 *  3. The log, today, serves the same bytes at the entry's index, and the
 *     checkpoint it serves today is signed by that key. The bytes it serves
 *     are not proven under today's checkpoint (no consistency proof from the
 *     stored one); what proves the entry is in the log is check 1's
 *     inclusion proof under a signed checkpoint.
 *  4. Each plugin and theme manifest, rebuilt from C, is the one the
 *     statement records.
 *  5. The core archive the upgrade source serves is signed by a release key C
 *     lists, carries exactly what its manifest lists, and its manifest is the
 *     one the statement records; and every line of that manifest is a file in
 *     C with the same bytes, or a file publish builds that passes its own
 *     check (below).
 *  6. With the pinned Go toolchain, the agent rebuilt from A and each Go
 *     program a plugin ships prebuilt (the relay sealer, the mail gateway,
 *     the DNS servers' two programs),
 *     rebuilt from C, are byte-identical to what the statement records.
 *
 * WHAT PUBLISH BUILDS, and how each is checked: the agent binaries
 * (decompressed, against the statement; rebuilt in 6), the agent bundle's
 * manifest.json (its signatures verify, its keys are C's), the agent's
 * systemd unit (A's file), the support bundle (the statement's hash; its own
 * signed manifest; every file in it from C or a plugin's prebuilt Go binary
 * the statement records), the support bundle's index, each plugin's prebuilt Go binaries
 * (GoBinaryPublisher::PLUGIN_PUBLISHERS) and their source stamp, the license copies (C's files) and every RELEASE_STATEMENT
 * (the statement itself).
 *
 * WHERE THINGS COME FROM. The commits are fetched from the public
 * repositories on GitHub, so what is checked is what anyone can read. The core
 * archive and the statement come from the release's upgrade source, which
 * serves them without a credential. Plugin and theme archives are not
 * needed: their manifests are rebuilt from C.
 *
 * It runs with no site: no settings, no database. Core classes resolve by
 * name (ClassAutoloader::restrictToCore()); the four plugin classes it reuses
 * are loaded by path.
 *
 * @version 1.10 - the release is unpacked and rebuilt in /var/tmp, on disk: /tmp may be memory, with a limit for each account
 * @version 1.9 - a file or commit that does not unpack is reported with what tar said
 * @version 1.8 - root does not compile the rebuilds: they run as BUILD_ACCOUNT in a directory that account makes
 *                for the run, through GoBinaryPublisher::goBuild() (specs/root_loads_no_plugin_class.md WP8a part 3)
 * @version 1.7 - a core commit the public history rewrote is followed through the signed commit map on public main
 *                (ReleaseHistoryMap, specs_private_repo D6); the files the commit ships are listed from the commit
 *                itself (the list was read with git ls-files in an unpacked directory, found nothing, and the
 *                check that every shipped file is listed passed without looking)
 * @version 1.6 - an agent is rebuilt with the release keys it was built with (AgentDistPublisher::bakedReleaseKeys,
 *                specs/release_key_rotation.md R3)
 * @version 1.5 - the support bundle may carry every plugin's prebuilt Go binary the statement records, not only
 *                the relay sealer: 0.8.489's carried the mail gateway and failed (B57)
 * @version 1.4 - the working directory is removed after a rebuild too (Go's module cache is read-only)
 * @version 1.3 - plugin Go binaries are checked and rebuilt for every GoBinaryPublisher::PLUGIN_PUBLISHERS
 *                entry; a release that records none of a program's binaries shipped none of them
 * @version 1.2 - the core check runs both ways: every file the core commit ships must be listed, so an archive
 *                that drops one is refused (WP7 review B5)
 * @version 1.1 - rebuilds with the official toolchain each go.mod pins, fetched checksum-verified by any
 *                local Go (GoBinaryPublisher::officialGo); the statement's go_toolchain must be the agent's pin
 * @version 1.0
 */
class ReleaseVerifier {

	/** @var array options, see __construct() */
	private $opts;

	/** @var callable(string): void */
	private $out;

	/** @var array[] {status: ok|fail|skip, what, detail} */
	private $results = array();

	/** The account root compiles the rebuilds as: an account that owns nothing. */
	const BUILD_ACCOUNT = 'nobody';

	private $work;
	/** @var string|null where the rebuilds compile (openBuildDir()) */
	private $build_dir;
	/** @var string|null BUILD_ACCOUNT when this is root, else null: this process's own account */
	private $build_account;
	private $statement_bytes;
	private $payload;
	private $c_dir;
	private $a_dir;
	private $core_dir;
	private $keys;
	private $c_hashes = array();

	/** @var string the git command prefix for the repository the core commit was read from */
	private $c_git;

	/** @var string the core commit the files were read from: the statement's, or the one the commit map names for it */
	private $c_commit;

	/**
	 * @param array $opts version (required), source (the upgrade source's URL), statement (a
	 *                    RELEASE_STATEMENT file instead of the core archive's), core_archive (a local
	 *                    archive instead of fetching), core_repo / agent_repo (a local git clone instead
	 *                    of fetching from GitHub), rebuild (bool, default true), go (path), keep (bool),
	 *                    offline (bool: nothing is fetched; the commits come from the local clones, and the checks
	 *                    that need GitHub or Sigstore are reported as not run). For tests: core_url / agent_url (the
	 *                    public repositories), sigstore (false: Sigstore is not asked), map_keys ({statement: DER[],
	 *                    log: origin => DER}: the keys a commit map is checked against, instead of the release's own)
	 * @param callable|null $out one line of output
	 */
	public function __construct(array $opts, $out = null) {
		$this->opts = $opts + array('rebuild' => true, 'keep' => false);
		$this->out = $out ?: function ($line) { echo $line, "\n"; };
	}

	/**
	 * Where a release is unpacked and rebuilt: a few hundred megabytes for one
	 * run. TMPDIR when the caller set it, otherwise the temporary folder that
	 * is on disk; /tmp is often memory, where one account may hold only so much.
	 */
	private static function workBase(): string {
		$temp = sys_get_temp_dir();
		return !getenv('TMPDIR') && is_dir('/var/tmp') && is_writable('/var/tmp') ? '/var/tmp' : $temp;
	}

	/** Run every check. True when none failed. */
	public function run() {
		self::requirePluginClasses();
		$this->work = self::workBase() . '/joinery-verify-' . bin2hex(random_bytes(4));
		mkdir($this->work, 0700);
		// Root's rebuilds compile as another account, which reads the commits
		// where this process unpacks them: under a tight umask of root's they
		// would be closed to it, and a good release would fail its rebuild.
		$is_root = function_exists('posix_geteuid') && posix_geteuid() === 0;
		$umask = $is_root ? umask(0022) : null;
		try {
			$this->steps();
		} catch (ReleaseVerifyStop $e) {
			$this->fail($e->getMessage());
		} finally {
			if ($umask !== null) { umask($umask); }
			if (empty($this->opts['keep'])) {
				$this->closeBuildDir();
				// Go writes its module cache, the fetched toolchain among it,
				// read-only; without u+w the rebuild's cache would stay behind.
				exec('chmod -R u+w ' . escapeshellarg($this->work) . ' 2>/dev/null; rm -rf ' . escapeshellarg($this->work));
			} else {
				$this->say('Working files kept in ' . $this->work
					. ($this->build_account !== null ? ' and, the rebuilds, ' . $this->build_dir : ''));
			}
		}
		return $this->summary();
	}

	/** @return array[] every check: {status, what, detail} */
	public function results() {
		return $this->results;
	}

	private function steps() {
		$version = (string)($this->opts['version'] ?? '');
		if (!preg_match('/^\d+\.\d+\.\d+$/', $version)) {
			throw new ReleaseVerifyStop('a version is three numbers, like 0.8.467');
		}

		$this->section("Release {$version}");
		$this->fetchCore($version);
		$this->readStatement($version);

		$this->section('The public commits');
		$this->c_dir = $this->checkout('core', $this->opts['core_url'] ?? ReleaseProvenance::CORE_REPO, $this->payload['core_commit'], $this->opts['core_repo'] ?? null);
		$this->a_dir = $this->checkout('agent', $this->opts['agent_url'] ?? ReleaseProvenance::AGENT_REPO, $this->payload['agent_commit'], $this->opts['agent_repo'] ?? null);

		$this->section('The statement and the public log');
		$this->checkStatement();
		if (!empty($this->opts['offline']) || (isset($this->opts['sigstore']) && !$this->opts['sigstore'])) {
			$this->skip('Sigstore was not asked (--offline): the commit\'s log keys were not compared with Sigstore\'s trusted root, '
				. 'and the live log was not read');
		} else {
			$this->checkTrustedRoot();
			$this->checkLiveLog();
		}

		$this->section('Plugins and themes, rebuilt from the commit');
		$this->checkExtensions();

		$this->section('The core archive');
		$this->checkCore();

		$this->section('Binaries, rebuilt from source');
		$this->checkRebuilds();
	}

	// ---- inputs -------------------------------------------------------------

	private function fetchCore($version) {
		$archive = (string)($this->opts['core_archive'] ?? '');
		if ($archive === '') {
			$source = rtrim((string)($this->opts['source'] ?? ''), '/');
			if (!preg_match('~^https?://[^/\s]+$~', $source)) {
				throw new ReleaseVerifyStop('name the upgrade source the release came from, as --source=https://example.com '
					. '(the Updates page of a site shows its own)');
			}
			$archive = $this->work . '/joinery-core-' . $version . '.tar.gz';
			$url = $source . '/static_files/joinery-core-' . $version . '.tar.gz';
			$status = self::download($url, $archive);
			if ($status !== 200) {
				throw new ReleaseVerifyStop("{$url} answered HTTP {$status}: the upgrade source does not serve this release's core archive");
			}
			$this->pass('Downloaded the core archive from ' . $source);
		}
		$this->core_dir = $this->work . '/core';
		mkdir($this->core_dir);
		self::run_cmd('tar -xzf ' . escapeshellarg($archive) . ' -C ' . escapeshellarg($this->core_dir), 'unpack the core archive');
	}

	private function readStatement($version) {
		$file = (string)($this->opts['statement'] ?? '');
		$path = $file !== '' ? $file : $this->core_dir . '/public_html/' . PackageSignature::STATEMENT_NAME;
		$bytes = is_file($path) ? (string)file_get_contents($path) : '';
		if ($bytes === '') {
			throw new ReleaseVerifyStop($file !== '' ? "{$file} is empty or missing"
				: 'the core archive carries no release statement: this release was not logged');
		}
		$doc = json_decode($bytes, true);
		$payload = is_array($doc) ? json_decode((string)base64_decode((string)($doc['envelope']['payload'] ?? ''), true), true) : null;
		if (!is_array($payload) || !preg_match('/^[0-9a-f]{40}$/', (string)($payload['core_commit'] ?? ''))
				|| !preg_match('/^[0-9a-f]{40}$/', (string)($payload['agent_commit'] ?? '')) || !is_array($payload['artifacts'] ?? null)) {
			throw new ReleaseVerifyStop('the release statement is not one a publish writes');
		}
		if ((string)($payload['version'] ?? '') !== $version) {
			throw new ReleaseVerifyStop("the statement is for release {$payload['version']}, not {$version}");
		}
		$this->statement_bytes = $bytes;
		$this->payload = $payload;
		$this->pass("The statement names release {$version}: core commit " . substr($payload['core_commit'], 0, 12)
			. ', agent commit ' . substr($payload['agent_commit'], 0, 12) . ', published ' . ($payload['published_at'] ?? 'at an unrecorded time'));
	}

	/**
	 * The commit's files, from a local clone when given, else from the public
	 * repository - once the commit is shown to be on the public main branch.
	 *
	 * Fetching a commit by its hash is not enough: GitHub serves any commit in
	 * a repository's fork network, and one force-pushed off every branch, by
	 * hash through the upstream URL. So the public main's history is fetched
	 * (commits only, no files) and the commit must be an ancestor of its tip,
	 * which is the test publish itself applies (ReleaseCommit::onRemote()).
	 * Offline, that test is reported as not run.
	 *
	 * A core commit main does not contain may have been rewritten: the
	 * public history was rewritten without changing a shipped file, and the
	 * commit map on main, signed by a key this release trusts and proven in
	 * the log, names the commit that stands for it (followMap()). Every later
	 * check then reads that commit.
	 */
	private function checkout($label, $public_url, $commit, $local) {
		$dir = $this->work . '/' . $label . '-commit';
		mkdir($dir);
		$repo = $this->work . '/' . $label . '.git';
		$scratch = 'git -C ' . escapeshellarg($repo);
		self::run_cmd('git init -q --bare ' . escapeshellarg($repo) . ' && ' . $scratch . ' remote add origin ' . escapeshellarg($public_url),
			'create a scratch repository');

		if (!empty($this->opts['offline'])) {
			if (!$local) {
				throw new ReleaseVerifyStop("--offline reads the commits from local clones: pass --{$label}-repo=DIR");
			}
			$this->skip("The {$label} commit " . substr($commit, 0, 12) . ' was not checked against the public repository (--offline)');
			exec('git -C ' . escapeshellarg($local) . ' cat-file -e ' . escapeshellarg($commit . '^{commit}') . ' 2>&1', $o0, $code0);
			if ($code0 !== 0 && $label === 'core') {
				$commit = $this->followMap('git -C ' . escapeshellarg($local), 'main', $commit, $local);
			}
		} else {
			exec($scratch . ' fetch -q --filter=tree:0 origin main 2>&1', $o, $code);
			if ($code !== 0) {
				throw new ReleaseVerifyStop("could not read the main branch of {$public_url}: " . implode(' | ', array_slice($o, -2)));
			}
			exec($scratch . ' merge-base --is-ancestor ' . escapeshellarg($commit) . ' refs/remotes/origin/main 2>&1', $o2, $code2);
			if ($code2 !== 0 && $label === 'core') {
				$commit = $this->followMap($scratch, 'refs/remotes/origin/main', $commit, $public_url);
				exec($scratch . ' merge-base --is-ancestor ' . escapeshellarg($commit) . ' refs/remotes/origin/main 2>&1', $o2, $code2);
			}
			if ($code2 !== 0) {
				throw new ReleaseVerifyStop("the {$label} commit {$commit} is not on the main branch of the public repository {$public_url}");
			}
			$this->pass("The {$label} commit " . substr($commit, 0, 12) . " is on the main branch of {$public_url}");
		}

		if ($local) {
			$git = 'git -C ' . escapeshellarg($local);
			$where = $local;
		} else {
			$git = $scratch;
			$where = $public_url;
		}
		$tar = $this->work . '/' . $label . '.tar';
		exec($git . ' archive --format=tar -o ' . escapeshellarg($tar) . ' ' . escapeshellarg($commit) . ' 2>&1', $o3, $code3);
		if ($code3 === 0) {
			exec('tar -xf ' . escapeshellarg($tar) . ' -C ' . escapeshellarg($dir) . ' 2>&1', $o4, $code3);
		}
		if ($code3 !== 0) {
			throw new ReleaseVerifyStop("could not read the {$label} commit {$commit} from {$where}: " . self::said($o4 ?? $o3, $code3));
		}
		if ($label === 'core') {
			$this->c_git = $git;
			$this->c_commit = $commit;
		}
		return $dir;
	}

	/**
	 * The commit the commit map on $ref names for release $version's core
	 * commit, after checking the map is signed by a statement key the release
	 * trusts and proven under a log key it lists (specs_private_repo D4).
	 * Stops, with the reason, when main carries no map, the map does not list
	 * the commit for this version, or a listed rewrite does not verify.
	 */
	private function followMap($git, $ref, $commit, $where) {
		$version = (string)$this->payload['version'];
		$not_on_main = "the core commit {$commit} is not on the main branch of the public repository {$where}";
		$out = array();
		exec($git . ' show ' . escapeshellarg($ref . ':' . ReleaseHistoryMap::PATH) . ' 2>/dev/null', $out, $code);
		if ($code !== 0) {
			throw new ReleaseVerifyStop($not_on_main . ', and main carries no commit map');
		}
		if (isset($this->opts['map_keys'])) {
			$statement_keys = (array)$this->opts['map_keys']['statement'];
			$log_keys = (array)$this->opts['map_keys']['log'];
		} else {
			$statement_keys = array();
			foreach ($this->payload['keys_installed']['statement_keys'] ?? array() as $b64) {
				$statement_keys[] = (string)base64_decode((string)$b64, true);
			}
			$log_keys = array();
			foreach ($this->payload['keys_installed']['log_keys'] ?? array() as $pair) {
				$log_keys[(string)($pair['origin'] ?? '')][] = (string)base64_decode((string)($pair['key'] ?? ''), true);
			}
		}
		try {
			$found = ReleaseHistoryMap::parse(implode("\n", $out))->verifiedFor($version, $commit, $statement_keys, $log_keys);
		} catch (ReleaseHistoryMapException $e) {
			throw new ReleaseVerifyStop($not_on_main . '; ' . $e->getMessage());
		}
		if ($found === null) {
			throw new ReleaseVerifyStop($not_on_main . ", and its commit map does not list it for release {$version}");
		}
		foreach ($found['hops'] as $hop) {
			$this->pass("The core commit " . substr($hop['old'], 0, 12) . ' was rewritten to ' . substr($hop['new'], 0, 12)
				. ' on ' . ($hop['rewritten_at'] !== '' ? $hop['rewritten_at'] : 'an unrecorded date')
				. " (log entry {$hop['log_index']} at {$hop['log_origin']}), by a key this release trusts; "
				. 'the shipped files are checked against ' . substr($found['commit'], 0, 12));
		}
		return $found['commit'];
	}

	// ---- the statement and the log ------------------------------------------

	private function checkStatement() {
		$this->keys = AgentDistPublisher::repoKeyLists($this->c_dir);
		try {
			ReleaseStatementPublisher::verifyDocument($this->statement_bytes, $this->keys, array());
		} catch (Exception $e) {
			throw new ReleaseVerifyStop($e->getMessage());
		}
		$doc = json_decode($this->statement_bytes, true);
		$this->pass('The statement is signed by a statement key the commit lists, and its log entry is proven under a log key the commit lists'
			. (!empty($doc['key_chain']) ? '; its key chain walks from the first logged release' : ''));
		$this->pass('The keys the release installs are exactly the ones in the commit\'s release_keys/ ('
			. count($this->keys['release_keys']) . ' release, ' . count($this->keys['statement_keys']) . ' statement, '
			. count($this->keys['log_keys']) . ' log)');
	}

	private function checkTrustedRoot() {
		try {
			$root = (new ReleaseLogClient(array(), null))->trustedRoot();
		} catch (Exception $e) {
			$this->fail('Could not read Sigstore\'s trusted root: ' . $e->getMessage());
			return;
		}
		foreach ($this->keys['log_keys'] as $pair) {
			$this->check(ReleaseLogClient::rootListsKey($root, $pair['origin'], (string)base64_decode($pair['key'], true)),
				"Sigstore's trusted root publishes the commit's key for {$pair['origin']}",
				"the commit's key for {$pair['origin']} is not the one Sigstore publishes: a log key nobody can check");
		}
	}

	private function checkLiveLog() {
		$doc = json_decode($this->statement_bytes, true);
		$origin = (string)$doc['entry']['log_origin'];
		$index = (int)$doc['entry']['log_index'];
		$log_keys = array();
		foreach ($this->keys['log_keys'] as $pair) {
			$log_keys[$pair['origin']] = (string)base64_decode($pair['key'], true);
		}
		try {
			$reader = new LogTileReader();
			$checkpoint = $reader->checkpoint($origin, $log_keys);
			$served = $reader->entry($origin, $index, $checkpoint['tree_size']);
		} catch (Exception $e) {
			$this->fail("Could not read entry {$index} from {$origin}: " . $e->getMessage());
			return;
		}
		$this->check(hash_equals((string)base64_decode((string)$doc['entry']['leaf'], true), $served),
			"{$origin} serves this statement's entry at index {$index} today, and the checkpoint it serves today "
				. "({$checkpoint['tree_size']} entries) is signed by its key",
			"{$origin} serves different bytes at index {$index} than the statement's entry");
	}

	// ---- manifests ----------------------------------------------------------

	private function checkExtensions() {
		foreach ($this->payload['artifacts'] as $name => $recorded) {
			if (!preg_match('~^(plugin|theme)/([A-Za-z0-9_.-]+)$~', $name, $m)) {
				continue;
			}
			$root = 'public_html/' . ($m[1] === 'plugin' ? 'plugins' : 'theme') . '/' . $m[2];
			if (!is_dir($this->c_dir . '/' . $root)) {
				$this->fail("{$name}: the commit has no {$root}");
				continue;
			}
			$entries = PackageSignature::parse(TreeManifestPublisher::build($this->c_dir . '/' . $root, $this->c_dir));
			$missing = $this->addBuiltBinaries($root, $entries);
			if ($missing !== '') {
				$this->fail("{$name}: {$missing}");
				continue;
			}
			$subject = PackageSignature::statementSubject(TreeManifestPublisher::render($entries));
			$this->check(hash_equals($recorded, $subject), "{$name}: " . count($entries) . ' files, the manifest the statement records',
				"{$name}: the manifest rebuilt from the commit is not the one the statement records");
		}
	}

	/**
	 * The prebuilt Go binaries an extension ships (GoBinaryPublisher::
	 * PLUGIN_PUBLISHERS: the relay sealer in mailbox, the mail gateway in
	 * mail_apps, the DNS servers' two programs in dns_filtering): each binary as the statement records it, and the stamp of the
	 * source in C it was built from. A release that predates a program records
	 * none of its binaries and shipped none, so nothing is added for it; one that
	 * records some must record every architecture. Returns '' or why it cannot.
	 */
	private function addBuiltBinaries($root, array &$entries) {
		foreach (GoBinaryPublisher::pluginPublishers() as $publisher) {
			$bin = $publisher::BIN_SUBDIR;
			if (strpos($bin . '/', $root . '/') !== 0) {
				continue;
			}
			$recorded = array();
			foreach (array_keys($publisher::ARCHES) as $machine) {
				$sha = $this->payload['artifacts'][$publisher::artifactName($machine)] ?? null;
				if ($sha !== null) {
					$recorded[$machine] = $sha;
				}
			}
			if (!$recorded) {
				continue;
			}
			foreach (array_keys($publisher::ARCHES) as $machine) {
				if (!isset($recorded[$machine])) {
					return 'the statement records no ' . $publisher::artifactName($machine);
				}
				$entries[$bin . '/' . $publisher::BINARY . '-' . $machine] = $recorded[$machine];
			}
			$entries[$bin . '/' . $publisher::STAMP_FILE] = hash('sha256',
				$publisher::sourceHash($this->c_dir . '/' . $publisher::SOURCE_SUBDIR) . "\n");
		}
		return '';
	}

	private function checkCore() {
		$keys_file = $this->work . '/release_verify_keys';
		file_put_contents($keys_file, implode("\n", $this->keys['release_keys']) . "\n");
		$log = array('required' => true, 'statement_keys' => array(), 'log_keys' => array());
		foreach ($this->keys['statement_keys'] as $b64) {
			$log['statement_keys'][] = (string)base64_decode($b64, true);
		}
		foreach ($this->keys['log_keys'] as $pair) {
			$log['log_keys'][$pair['origin']][] = (string)base64_decode($pair['key'], true);
		}
		$verdict = PackageSignature::verify($this->core_dir, $keys_file, array('fresh' => true, 'log' => $log));
		if (!$verdict->signed() || $verdict->root !== '') {
			$this->fail('The core archive does not verify: ' . $verdict->line());
			return;
		}
		$this->pass('The core archive is signed by a release key the commit lists, carries exactly what its manifest lists ('
			. (int)$verdict->files . ' files), and its manifest is the one the statement records');

		$listed = PackageSignature::parse((string)file_get_contents($this->core_dir . '/' . PackageSignature::MANIFEST_NAME));
		$from_commit = 0;
		$built = array();
		$bad = array();
		foreach ($listed as $rel => $sha) {
			$in_commit = $this->commitHash($rel);
			if ($in_commit !== null) {
				if (hash_equals($in_commit, $sha)) {
					$from_commit++;
				} else {
					$bad[] = "{$rel} is not the commit's file";
				}
				continue;
			}
			$why = $this->builtFile($rel, $this->core_dir . '/' . $rel);
			if ($why === null) {
				$bad[] = "{$rel} is neither in the commit nor a file publish builds";
			} elseif ($why === '') {
				$built[] = $rel;
			} else {
				$bad[] = "{$rel}: {$why}";
			}
		}
		// And the other direction: every file the commit ships into the core
		// archive is listed. A listing can only be checked line by line; an
		// archive that left a file out (a gate, a verifier helper) would
		// otherwise pass.
		$dropped = array();
		foreach ($this->coreFilesOfCommit() as $rel) {
			if (!isset($listed[$rel])) {
				$dropped[] = $rel;
			}
		}
		$this->check($dropped === array(), 'Every file the core commit ships is in the core manifest',
			'The core manifest leaves out ' . count($dropped) . ' file(s) the commit ships: ' . implode(', ', array_slice($dropped, 0, 10))
			. (count($dropped) > 10 ? ', and ' . (count($dropped) - 10) . ' more' : ''));

		$this->check($bad === array(), "Every line of the core manifest derives from the commits: {$from_commit} files are the commit's own, "
			. count($built) . ' are built by publish and pass their checks', implode('; ', array_slice($bad, 0, 10))
			. (count($bad) > 10 ? '; and ' . (count($bad) - 10) . ' more' : ''));
	}

	/**
	 * The files of commit C that publish puts in the core archive: public_html
	 * as publish copies it (its rsync exclusions; plugins/ and theme/ ship as
	 * their own archives; agent_dist is built and checked as built files), and
	 * maintenance_scripts/install_tools and sysadmin_tools, less what no
	 * manifest lists. Publish ships only files git knows, which is exactly the
	 * commit's own list.
	 */
	private function coreFilesOfCommit() {
		$out = array();
		$lines = array();
		exec($this->c_git . ' ls-tree -r -z --name-only ' . escapeshellarg($this->c_commit) . ' 2>/dev/null', $lines, $code);
		if ($code !== 0 || $lines === array()) {
			throw new ReleaseVerifyStop("could not list the files of the core commit {$this->c_commit}");
		}
		$skip_names = array('specs', 'uploads', 'cache', 'logs', 'backups', '.playwright-mcp', 'theme-sources', '.claude', '.git', '.gitignore',
			'CLAUDE.md', 'GEMINI.md', 'AGENTS.md');
		foreach (explode("\0", implode("\n", $lines)) as $rel) {
			$rel = trim($rel, "\n");
			if ($rel === '') { continue; }
			if (strpos($rel, 'public_html/') === 0) {
				$parts = explode('/', substr($rel, strlen('public_html/')));
				if (in_array($parts[0], array('theme', 'plugins'), true) || strpos($parts[0], 'agent_dist') === 0
						|| array_intersect($parts, $skip_names)) {
					continue;
				}
			} elseif (strpos($rel, 'maintenance_scripts/install_tools/') === 0 || strpos($rel, 'maintenance_scripts/sysadmin_tools/') === 0) {
				if (array_intersect(explode('/', $rel), array('.git', '.gitignore'))) { continue; }
			} else {
				continue;
			}
			if (TreeManifestPublisher::excluded($rel)) { continue; }
			$out[] = $rel;
		}
		return $out;
	}

	/** sha256 of a path in commit C, or null when C has no such file. */
	private function commitHash($rel) {
		if (!array_key_exists($rel, $this->c_hashes)) {
			$path = $this->c_dir . '/' . $rel;
			$this->c_hashes[$rel] = (is_file($path) && !is_link($path)) ? hash_file('sha256', $path) : null;
		}
		return $this->c_hashes[$rel];
	}

	/**
	 * A file publish builds: '' when it passes its check, why when it does
	 * not, null when $rel is not a file publish builds.
	 */
	private function builtFile($rel, $abs) {
		$artifacts = $this->payload['artifacts'];
		if (basename($rel) === PackageSignature::STATEMENT_NAME) {
			return hash_equals(hash('sha256', $this->statement_bytes), hash_file('sha256', $abs)) ? '' : 'it is not this release\'s statement';
		}
		if ($rel === 'public_html/LICENSE.md' || $rel === 'public_html/LICENSE-BUSINESS.md') {
			$source = $this->commitHash(basename($rel));
			return ($source !== null && hash_equals($source, hash_file('sha256', $abs))) ? '' : 'it is not the commit\'s ' . basename($rel);
		}
		if (preg_match('~^public_html/agent_dist/joinery-agent-(linux-[a-z0-9]+)\.gz$~', $rel, $m)) {
			$raw = @gzdecode((string)file_get_contents($abs));
			$want = $artifacts['agent/' . $m[1]] ?? '';
			return ($raw !== false && $want !== '' && hash_equals($want, hash('sha256', $raw))) ? '' : "it is not the agent binary the statement records for {$m[1]}";
		}
		if ($rel === 'public_html/agent_dist/manifest.json') {
			return $this->agentManifest($abs);
		}
		if ($rel === 'public_html/agent_dist/joinery-agent.service') {
			$source = $this->a_dir . '/install/joinery-agent.service';
			return (is_file($source) && hash_equals(hash_file('sha256', $source), hash_file('sha256', $abs))) ? '' : 'it is not the agent commit\'s install/joinery-agent.service';
		}
		if ($rel === 'public_html/agent_dist/support_bundle.tar.gz') {
			return $this->supportBundle($abs);
		}
		if ($rel === 'public_html/agent_dist/support_bundle.json') {
			$info = json_decode((string)file_get_contents($abs), true);
			$tar = dirname($abs) . '/support_bundle.tar.gz';
			return (is_array($info) && is_file($tar) && ($info['sha256'] ?? '') === hash_file('sha256', $tar)
				&& (int)($info['bytes'] ?? -1) === filesize($tar) && ($info['file'] ?? '') === 'support_bundle.tar.gz')
				? '' : 'it does not describe the support bundle beside it';
		}
		return null;
	}

	/** The agent bundle's manifest.json: its binaries are the statement's and signed, its keys are the commit's. */
	private function agentManifest($abs) {
		$m = json_decode((string)file_get_contents($abs), true);
		if (!is_array($m) || !is_array($m['binaries'] ?? null)) {
			return 'it is not an agent bundle manifest';
		}
		$signer = (string)base64_decode((string)($m['signing_public_key'] ?? ''), true);
		if (!in_array((string)($m['signing_public_key'] ?? ''), $this->keys['release_keys'], true)) {
			return 'the binaries are signed by a key the commit does not list';
		}
		foreach ($m['binaries'] as $platform => $bin) {
			$gz = dirname($abs) . '/' . basename((string)($bin['file'] ?? ''));
			$raw = is_file($gz) ? @gzdecode((string)file_get_contents($gz)) : false;
			$sig = base64_decode((string)($bin['signature'] ?? ''), true);
			if ($raw === false || ($this->payload['artifacts']['agent/' . $platform] ?? '') !== ($bin['sha256'] ?? null)
					|| hash('sha256', $raw) !== $bin['sha256'] || $sig === false || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES
					|| !sodium_crypto_sign_verify_detached($sig, $raw, $signer)) {
				return "its {$platform} binary is not the statement's, or its signature does not verify";
			}
		}
		foreach (array('release_keys', 'statement_keys', 'log_keys') as $list) {
			if (($m[$list] ?? null) !== $this->keys[$list]) {
				return "its {$list} are not the commit's";
			}
		}
		if (($m['go_toolchain'] ?? null) !== ($this->payload['go_toolchain'] ?? '')) {
			return 'it names a different Go toolchain than the statement';
		}
		if (isset($m['source_commit']) && $m['source_commit'] !== $this->payload['agent_commit']) {
			return 'it says the binaries were built from agent commit ' . $m['source_commit'] . ', not the one the statement names';
		}
		return '';
	}

	/** The support bundle: the statement's hash, its own signed manifest, every file from C or a prebuilt Go binary the statement records. */
	private function supportBundle($abs) {
		if (($this->payload['artifacts']['support_bundle'] ?? '') !== hash_file('sha256', $abs)) {
			return 'it is not the support bundle the statement records';
		}
		$dir = $this->work . '/support_bundle';
		@mkdir($dir);
		exec('tar -xzf ' . escapeshellarg($abs) . ' -C ' . escapeshellarg($dir) . ' 2>&1', $o, $code);
		if ($code !== 0) {
			return 'it does not unpack: ' . self::said($o, $code);
		}
		$verdict = PackageSignature::verify($dir, $this->work . '/release_verify_keys', array('fresh' => true));
		if (!$verdict->signed()) {
			return 'its own manifest does not verify: ' . $verdict->line();
		}
		$built = array();
		foreach (GoBinaryPublisher::pluginPublishers() as $publisher) {
			foreach (array_keys($publisher::ARCHES) as $machine) {
				$built[$publisher::BIN_SUBDIR . '/' . $publisher::BINARY . '-' . $machine] = $this->payload['artifacts'][$publisher::artifactName($machine)] ?? '';
			}
		}
		foreach (PackageSignature::parse((string)file_get_contents($dir . '/' . PackageSignature::MANIFEST_NAME)) as $rel => $sha) {
			$want = $built[$rel] ?? $this->commitHash($rel);
			if ($want === null || !hash_equals((string)$want, $sha)) {
				return "its {$rel} is neither the commit's file nor a prebuilt Go binary the statement records";
			}
		}
		return '';
	}

	// ---- rebuilds -----------------------------------------------------------

	private function checkRebuilds() {
		if (empty($this->opts['rebuild'])) {
			$this->skip('Rebuilding the binaries was turned off (--no-rebuild)');
			return;
		}
		// Any Go fetches the official toolchain each go.mod pins
		// (GoBinaryPublisher::officialGo), the one publish builds with.
		$downloader = (string)($this->opts['go'] ?? '') ?: trim((string)shell_exec('command -v go 2>/dev/null'));
		try {
			$this->openBuildDir();
		} catch (Exception $e) {
			$this->skip('The binaries were not rebuilt: ' . $e->getMessage());
			return;
		}
		$cache = $this->build_dir;
		$account = $this->build_account;
		$official = function ($src, $what) use ($downloader, $cache, $account) {
			try {
				return GoBinaryPublisher::officialGo($downloader, $src, $cache . '/gomodcache', $cache, $account);
			} catch (Exception $e) {
				$this->skip("{$what} was not rebuilt: " . $e->getMessage());
				return null;
			}
		};

		$agent_manifest = json_decode((string)@file_get_contents($this->core_dir . '/public_html/agent_dist/manifest.json'), true);
		$want = (string)($this->payload['go_toolchain'] ?? '');
		if (!is_array($agent_manifest)) {
			$this->fail('The agent cannot be rebuilt: the core archive has no agent bundle manifest');
		} elseif (GoBinaryPublisher::pinnedToolchain($this->a_dir) !== $want) {
			$this->fail("The statement says the agent was built with {$want}, and the agent commit's go.mod pins "
				. (GoBinaryPublisher::pinnedToolchain($this->a_dir) ?? 'no toolchain'));
		} elseif (($go = $official($this->a_dir, 'The agent')) !== null) {
			$baked = AgentDistPublisher::bakedKeyFlags((array)($agent_manifest['baked_keys'] ?? array()));
			$ldflags = sprintf('-X main.version=%s -X main.updatePubKeyB64=%s -X main.releaseStatementKeysB64=%s -X main.releaseLogKeysB64=%s',
				$agent_manifest['version'] ?? '', implode(',', AgentDistPublisher::bakedReleaseKeys($agent_manifest)), $baked['statement'], $baked['log']);
			foreach (array_keys($agent_manifest['binaries'] ?? array()) as $platform) {
				$goarch = substr($platform, strlen('linux-'));
				$this->compareBuild($go['go'], $this->a_dir, $goarch, $ldflags, $this->payload['artifacts']['agent/' . $platform] ?? '',
					"The agent for {$platform}, built from the agent commit");
			}
		}

		foreach (GoBinaryPublisher::pluginPublishers() as $publisher) {
			$machines = array_filter(array_keys($publisher::ARCHES), function ($machine) use ($publisher) {
				return isset($this->payload['artifacts'][$publisher::artifactName($machine)]);
			});
			$src = $this->c_dir . '/' . $publisher::SOURCE_SUBDIR;
			if (!$machines || !is_dir($src) || ($go = $official($src, $publisher::LABEL)) === null) {
				continue;
			}
			foreach ($machines as $machine) {
				$this->compareBuild($go['go'], $src, $publisher::ARCHES[$machine], '-s -w',
					$this->payload['artifacts'][$publisher::artifactName($machine)],
					$publisher::LABEL . " for {$machine}, built from the core commit");
			}
		}
	}

	/**
	 * Where the rebuilds compile, and as which account. Root does not run the
	 * compiler: it compiles as BUILD_ACCOUNT, in a directory that account makes
	 * for this run and removes after it, and reads the commits in place, so the
	 * working directory is opened to be passed through (everything in it is
	 * public). Any other account compiles as itself inside the working
	 * directory. Throws when root cannot make the switch; the rebuild is then
	 * not run, never run as root.
	 */
	private function openBuildDir() {
		if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
			$this->build_account = null;
			$this->build_dir = $this->work . '/gocache';
			return;
		}
		$pw = function_exists('posix_getpwnam') ? posix_getpwnam(self::BUILD_ACCOUNT) : false;
		if (!is_array($pw) || (int)$pw['uid'] === 0) {
			throw new Exception('this is root, which does not compile, and there is no ' . self::BUILD_ACCOUNT . ' account to compile as');
		}
		$made = array();
		exec(GoBinaryPublisher::asAccount(self::BUILD_ACCOUNT, 'umask 077 && mktemp -d ' . escapeshellarg(self::workBase() . '/joinery-verify-build-XXXXXXXX')) . ' 2>&1', $made, $code);
		$dir = trim((string)end($made));
		clearstatcache(true, $dir);
		$st = $code === 0 && preg_match('#^' . preg_quote(self::workBase(), '#') . '/joinery-verify-build-[A-Za-z0-9]{8}$#', $dir) ? @lstat($dir) : false;
		if ($st === false || ($st['mode'] & 0170000) !== 0040000 || $st['uid'] !== (int)$pw['uid'] || ($st['mode'] & 0077) !== 0) {
			throw new Exception('this is root, which does not compile, and ' . self::BUILD_ACCOUNT . ' could not make a directory to compile in');
		}
		$this->build_account = self::BUILD_ACCOUNT;
		$this->build_dir = $dir;
		// Passed through, not listed, by other accounts. Everything this class
		// writes here is public (the archive, public keys, the commits); nothing
		// secret may ever be written under it.
		chmod($this->work, 0711);
		foreach (array($this->a_dir, $this->c_dir) as $src) {
			$code = 1;
			exec(GoBinaryPublisher::asAccount(self::BUILD_ACCOUNT, 'test -r ' . escapeshellarg($src . '/.') . ' && test -x ' . escapeshellarg($src . '/.')) . ' 2>&1', $ignored, $code);
			if ($code !== 0) {
				throw new Exception('this is root, which does not compile, and ' . self::BUILD_ACCOUNT . ' cannot read the commit in ' . $src);
			}
		}
	}

	/** Remove the directory BUILD_ACCOUNT compiled in: that account removes its own files. */
	private function closeBuildDir() {
		if ($this->build_account === null || $this->build_dir === null) {
			return;
		}
		$dir = escapeshellarg($this->build_dir);
		try {
			exec(GoBinaryPublisher::asAccount($this->build_account, 'chmod -R u+w ' . $dir . ' 2>/dev/null; rm -rf ' . $dir) . ' 2>&1');
		} catch (Exception $e) {
			// The switch that made it is gone; the directory is left where it is.
		}
	}

	/** Build one Go program the way publish does (GoBinaryPublisher::goBuild()), and compare its sha256 with the statement's. */
	private function compareBuild($go, $src, $goarch, $ldflags, $want, $what) {
		$out = $this->work . '/build-' . bin2hex(random_bytes(4));
		try {
			GoBinaryPublisher::goBuild($go, $src, $goarch, $ldflags, $out, $this->build_dir, $this->build_account);
		} catch (Exception $e) {
			$this->fail("{$what}: " . $e->getMessage());
			return;
		}
		$this->check($want !== '' && hash_equals($want, hash_file('sha256', $out)), "{$what} is byte-identical to the release's",
			"{$what} is not the binary the release ships");
	}

	// ---- results ------------------------------------------------------------

	private function summary() {
		$failed = array_filter($this->results, function ($r) { return $r['status'] === 'fail'; });
		$skipped = array_filter($this->results, function ($r) { return $r['status'] === 'skip'; });
		$this->say('');
		if ($failed) {
			$this->say('NOT VERIFIED: ' . count($failed) . ' check(s) failed.');
			return false;
		}
		$version = (string)($this->payload['version'] ?? $this->opts['version']);
		$doc = json_decode((string)$this->statement_bytes, true);
		$this->say("VERIFIED: release {$version} is built from public commit {$this->payload['core_commit']}"
			. ($this->c_commit !== null && $this->c_commit !== $this->payload['core_commit'] ? ", now {$this->c_commit} on main," : '')
			. " (agent {$this->payload['agent_commit']}) and is in the public log {$doc['entry']['log_origin']} at index {$doc['entry']['log_index']}."
			. ($skipped ? ' ' . count($skipped) . ' check(s) were not run; see above.' : ''));
		return true;
	}

	private function section($title) {
		$this->say('');
		$this->say($title);
	}

	private function check($ok, $what, $why) {
		$ok ? $this->pass($what) : $this->fail($why);
	}

	private function pass($what) { $this->record('ok', $what); }
	private function fail($what) { $this->record('fail', $what); }
	private function skip($what) { $this->record('skip', $what); }

	private function record($status, $what) {
		$this->results[] = array('status' => $status, 'what' => $what);
		$this->say(array('ok' => '  ok    ', 'fail' => '  FAIL  ', 'skip' => '  --    ')[$status] . $what);
	}

	private function say($line) {
		call_user_func($this->out, $line);
	}

	// ---- plumbing -----------------------------------------------------------

	/**
	 * The plugin classes this reuses. A plugin's classes resolve by name only
	 * on a site where it is active, and this runs with no site.
	 */
	public static function requirePluginClasses() {
		foreach (array('server_manager/includes/TreeManifestPublisher.php', 'server_manager/includes/AgentDistPublisher.php',
				'server_manager/includes/ReleaseStatementPublisher.php') as $file) {
			require_once(PathHelper::getIncludePath('plugins/' . $file));
		}
		GoBinaryPublisher::pluginPublishers();
	}

	private static function download($url, $path) {
		$fh = fopen($path, 'wb');
		$ch = curl_init($url);
		curl_setopt_array($ch, array(CURLOPT_FILE => $fh, CURLOPT_FOLLOWLOCATION => true, CURLOPT_CONNECTTIMEOUT => 15,
			CURLOPT_TIMEOUT => 600, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_FAILONERROR => false));
		curl_exec($ch);
		$status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		fclose($fh);
		return $status;
	}

	private static function run_cmd($cmd, $what) {
		exec($cmd . ' 2>&1', $output, $code);
		if ($code !== 0) {
			throw new ReleaseVerifyStop("could not {$what}: " . self::said($output, $code));
		}
	}

	/** What a failed command said, its first line and its last two: a full disk is not a bad release, and only its words tell. */
	private static function said(array $output, $code) {
		$lines = array_values(array_filter(array_map('trim', $output), 'strlen'));
		if (!$lines) {
			return "exit {$code}, nothing said";
		}
		$shown = count($lines) > 3 ? array_merge(array($lines[0]), array_slice($lines, -2)) : $lines;
		return mb_substr(implode(' | ', $shown), 0, 500);
	}
}

/** A check whose failure leaves nothing after it worth running. */
class ReleaseVerifyStop extends Exception {}
