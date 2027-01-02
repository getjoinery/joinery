<?php
/**
 * AgentDistPublisher - bundles the joinery-agent binary into the platform
 * release (specs/implemented/agent_release_channel.md).
 *
 * Called by publish_upgrade.php before plugin archives are built. Writes
 * public_html/agent_dist/ (manifest.json + gzipped, Ed25519-signed
 * per-arch binaries + the systemd unit). The agent on every management node
 * watches that directory and installs verified updates itself.
 *
 * Behavior contract:
 * - Agent source present and its version differs from the bundled manifest:
 *   cross-compile, sign, regenerate the agent's own files in agent_dist
 *   (ownFile()); what other publishers keep there goes on as it was.
 * - Agent source present, version unchanged: leave agent_dist byte-identical
 *   (keeps the server_manager plugin tree hash stable between publishes).
 * - Agent source absent (a management node publishing without the agent repo):
 *   the existing agent_dist carries forward unchanged. Publishing never
 *   breaks; the agent version simply does not advance.
 * - Signing keypair is generated on first use at {site}/config/
 *   agent_signing_key(.pub) — zero-config, minted on first use.
 *
 * publish() never throws, so a broken agent build cannot abort an unrelated
 * platform publish. It returns a status instead and leaves the policy to the
 * caller: STATUS_FAILED means a rebuild was known to be required and did not
 * happen, which publish_upgrade.php treats as a reason to refuse the release
 * rather than ship a bundle it already knows is stale.
 *
 * @version 2.19 - sourcePath(): only root says where the agent's source is, in the file the agent's own build reads
 * @version 2.18 - assertOwnKeyListed() refuses while the StackScript for new Linodes names other release keys
 *                 than release_keys/release/ does (stackscriptKeys()); keys that do not agree fail the
 *                 publish also when the bundle already holds the source's version
 * @version 2.17 - publish() refuses an agent version this machine's own agent rolled back (rolledBackHere(),
 *                 which reads every build that failed here), also when the bundle already holds it: a publish
 *                 does not ship to every machine an agent that did not keep running on the one that built it
 * @version 2.16 - uncommittedAdvice() reads the core repository alone: a fenced machine's pages see no home folder,
 *                 where the agent source is, and were told there was nothing to publish
 * @version 2.15 - a root publish compiles as the repository's owner: the build is GoBinaryPublisher::goBuild()
 *                 (specs/root_loads_no_plugin_class.md WP8a part 2)
 * @version 2.14 - folder deletes go through PathHelper::deleteTree(), which removes a link and never what it points to
 * @version 2.13 - the build cache is GoBinaryPublisher::privateCacheRoot(), this user's own directory, never
 *                 /var/tmp (specs/shell_command_audit.md C5)
 * @version 2.12 - repoAuthority(): the keys allowed to change the trusted set, from release_keys/authority
 *                (specs/release_key_rotation.md R1, F2); the agent is built with every listed release key
 *                (baked_keys.release_keys, R3), and a key list or signing key changed at the same agent
 *                version is refused (F12)
 * @version 2.11 - a rebuild replaces the agent's own files only (ownFile()): the support bundle and the release
 *                 statement beside them go on into the new agent_dist, so a bundle carried forward is there (B70)
 * @version 2.10 - publish() takes $source: the agent is built from a copy of its source commit, so an
 *                 uncommitted edit in the agent source is not compiled into a release; uncommittedAdvice()
 *                 no longer names agent changes, which are left out rather than in the way;
 *                 readCommittedVersion(): the version at HEAD, which is what a release builds
 * @version 2.10 - uncommittedAdvice() says what each held file is and which session prepared it (ReleaseCommit::blockerNotes)
 * @version 2.9 - uncommittedAdvice() names only the held changes (ReleaseCommit::heldPath()): a release is
 *                built from the commit, so other uncommitted work is left out, not in the way
 * @version 2.8 - uncommittedAdvice(): what stops a publish from this box before it is queued, so the form is not offered
 * @version 2.7 - every key pinned for a log ships, so a key the log rotates to reaches nodes first (WP7 review B7)
 * @version 2.6 - builds with the official toolchain go.mod pins (GoBinaryPublisher::officialGo), never the
 *                box's own Go, so anyone can rebuild the same bytes
 * @version 2.5 - a source version that is not X.Y.Z refuses the publish (VERSION_PATTERN)
 * @version 2.4 - manifest.json records source_commit, the agent commit the binaries were built from.
 *                A bundle whose recorded commit is not the source's HEAD is rebuilt and compared:
 *                the same bytes record HEAD, different bytes at the same version refuse the publish,
 *                so the commit the release statement names always builds the shipped binaries
 *                (release_transparency D3; a verifier rebuilds from that commit)
 * @version 2.3 - each binary is built with the repository's statement and log keys compiled in, which hold
 *                its own self-updates to the public log (release_transparency WP5); manifest.json
 *                records them as baked_keys, the build inputs a verifier needs to rebuild the binary
 * @version 2.2 - manifest.json carries statement_keys, the P-256 release statement keys under
 *                release_keys/statement/, read by the rule the publisher signs statements by
 * @version 2.1 - log_keys read through ReleaseLogClient::repoLogKeys(): only an Ed25519 key in
 *                SubjectPublicKeyInfo form is listed, the same rule the log client pins by
 * @version 2.0 - manifest.json carries release_keys and log_keys, read from the repository's
 *                release_keys/ directory; the publisher refuses to sign with a key not listed
 *                there (spec release_transparency D5). signing_public_key stays for the
 *                converger that reads it today
 * @version 1.9 - the build refuses any Go but the one the agent's go.mod pins
 *                (GoBinaryPublisher::assertToolchain, GOTOOLCHAIN=local), and
 *                manifest.json records which (go_toolchain), so a verifier
 *                rebuilding from the commit uses the same compiler
 *                (spec release_transparency D3)
 * @version 1.8 - manifest.json records the public key the bundle was built with (signing_public_key),
 *                stamped onto an unchanged bundle too where the source is here, and bundleSigningKey()
 *                reads it back: it is how a publish knows whether this site may sign a tree manifest
 * @version 1.7 - a built result reports the version now in the bundle, not the one it replaced
 * @version 1.6 - rrmdir reports whether the tree is actually gone, and the caller names the real
 *                cause. A root-owned agent_dist.old left by a publish that ran as root could not
 *                be cleared by a later publish running as the site user, and the failure surfaced
 *                two steps later as 'cannot move previous agent_dist aside'
 * @version 1.5 - go build runs with -buildvcs=false: the version is already stamped via ldflags,
 *                and VCS stamping made the build fail whenever the publish ran as a user other
 *                than the agent repo's owner (git "dubious ownership" exits 128)
 * @version 1.4 - publish() returns a status result (built/skipped/carried/failed) so the
 *                pipeline can refuse a release whose agent rebuild failed
 * @version 1.4 - the signing key needs no recovery record of its own: it sits in config/, which the
 *                site's own encrypted project backup carries
 * @version 1.3 - only the site's own config/agent_signing_key is escrowed; a key minted into any
 *                other directory is not the fleet trust root, so it files no recovery record
 * @version 1.2 - signing key escrowed on every load (idempotent), not only at first mint,
 *                with truthful source (generated vs migrated)
 * @version 1.1
 */

class AgentDistPublisher {

	/** Where sourcePath() finds the agent's source, and what names another place for it. */
	const DEFAULT_SOURCE_PATH = '/home/user1/joinery-agent';
	const AGENT_ENV_FILE = '/etc/joinery-agent/joinery-agent.env';
	const SOURCE_KEY = 'AGENT_SOURCE_DIR';
	const SOURCE_ENV = 'JOINERY_AGENT_SOURCE';
	const ARCHES = array('amd64', 'arm64');

	/** A rebuild was required and completed. */
	const STATUS_BUILT = 'built';
	/** Source and bundle already agree; agent_dist left byte-identical. */
	const STATUS_SKIPPED = 'skipped';
	/** No usable agent source here; the existing bundle carries forward. */
	const STATUS_CARRIED = 'carried';
	/** A rebuild was required and did not happen. The bundle is stale. */
	const STATUS_FAILED = 'failed';

	/** Build caches, and the official toolchain's module cache, shared by root and user runs. */
	/** Name of the build cache; the directory is GoBinaryPublisher::privateCacheRoot(). */
	const BUILD_CACHE = 'joinery-agent-build';

	/** The only shape an agent version takes: three numbers. */
	const VERSION_PATTERN = '/^[0-9]+\.[0-9]+\.[0-9]+$/';

	/** Where the agent is installed on a machine: install_agent.sh's BINARY_PATH. */
	const AGENT_BINARY = '/usr/local/bin/joinery-agent';

	/**
	 * What the agent's watchdog writes beside its binary when a new version
	 * did not keep running and the old one was put back: the version, alone
	 * (the agent's Updater.rejectedPath()).
	 */
	const ROLLED_BACK_SUFFIX = '.rejected';

	/**
	 * Beside it, every build that did not keep running here and is not older
	 * than the agent running: for each a version line, then a line with the
	 * binary's sha256, the newest first (the agent's
	 * Updater.rejectedBuildPath()).
	 */
	const ROLLED_BACK_BUILDS_SUFFIX = '.rejected.build';

	/** A test's stand-in for AGENT_BINARY. */
	public static $agent_binary = null;

	/**
	 * Bundle (or carry forward) the agent artifact. Never throws — a broken
	 * agent build must not abort a platform publish; problems are reported
	 * through $out and the previous artifact stays in place.
	 *
	 * @param string $full_site_dir e.g. /var/www/html/joinerytest
	 * @param callable|null $out    line-output callback (publish_output)
	 * @param array|null $source    ['dir' => a copy of the agent source at one commit
	 *                              (ReleaseCommit::exportCommit()), 'commit' => that commit]:
	 *                              what a release builds from. Null builds from sourcePath()
	 *                              and records its HEAD.
	 * @return array{status:string, message:string, source_version:?string, bundled_version:?string}
	 *         status is one of the STATUS_* constants. Only STATUS_FAILED means
	 *         the release would ship an artifact known to be wrong.
	 */
	public static function publish($full_site_dir, $out = null, $source = null) {
		$say = function ($msg) use ($out) { if ($out) { call_user_func($out, $msg); } };
		// A root publish compiles as the repository's owner (GoBinaryPublisher::buildAccount(),
		// asked where a build is owed: it refuses a repository whose owner it cannot use).
		$account = null;

		$result = function ($status, $message, $source_version = null, $bundled_version = null) {
			return array(
				'status'          => $status,
				'message'         => $message,
				'source_version'  => $source_version,
				'bundled_version' => $bundled_version,
			);
		};

		// Set once a rebuild is known to be required, so the catch block can
		// tell a genuine build failure from a benign carry-forward.
		$rebuild_required = false;
		$agent_version = null;
		$bundled_version = null;

		try {
			$dist_dir = $full_site_dir . '/public_html/agent_dist';
			$manifest = self::readManifest($dist_dir);
			$bundled_version = $manifest['version'] ?? null;

			$src = $source['dir'] ?? self::sourcePath();
			$source_commit = $source['commit'] ?? ReleaseCommit::head($src);
			if (!is_dir($src) || !file_exists($src . '/main.go')) {
				if ($bundled_version) {
					$msg = "Agent artifact: source not present on this box - carrying forward v{$bundled_version}";
				} else {
					$msg = "Agent artifact: WARNING - no agent source at {$src} and no existing artifact; this release ships without an agent bundle";
				}
				$say($msg);
				return $result(self::STATUS_CARRIED, $msg, null, $bundled_version);
			}

			$agent_version = self::readSourceVersion($src);
			if ($agent_version === null) {
				$msg = "Agent artifact: WARNING - could not read agent version from {$src}/main.go; carrying forward" . ($bundled_version ? " v{$bundled_version}" : ' nothing');
				$say($msg);
				return $result(self::STATUS_CARRIED, $msg, null, $bundled_version);
			}

			if (!preg_match(self::VERSION_PATTERN, $agent_version)) {
				// Nodes and the management node compare agent versions as
				// X.Y.Z, and a claim naming any other shape is refused.
				$msg = "Agent artifact: version '{$agent_version}' in {$src}/main.go is not X.Y.Z (three numbers); set it to X.Y.Z and publish again";
				$say($msg);
				return $result(self::STATUS_FAILED, $msg, $agent_version, $bundled_version);
			}

			// Asked before whether the bundle already holds this version. On
			// the box that writes new releases the agent builds itself ahead of
			// a publish (ApplyAndPublish::createPublishJob()), so that publish
			// may have bundled a version which then died inside its three
			// minutes; the next one would find it "already bundled" and ship it.
			if (in_array($agent_version, self::rolledBackHere(), true)) {
				$msg = "Agent artifact: agent v{$agent_version} did not keep running on this machine for three minutes and was "
					. 'rolled back here, so it is not shipped to any other. Fix it, give it a higher version in main.go, and publish again';
				$say($msg);
				return $result(self::STATUS_FAILED, $msg, $agent_version, $bundled_version);
			}

			if ($agent_version === $bundled_version && self::artifactsPresent($dist_dir, $manifest)) {
				// A bundle at the source's version on the box that holds the
				// source was built here, with this site's key. Say so in the
				// manifest if it predates the record, so the answer to "may this
				// site sign" is read, not inferred, from here on.
				$keys = self::ensureKeys($full_site_dir . '/config');
				// Keys that do not agree are a wrong release, not a bundle to
				// carry forward: what follows fails the publish.
				$rebuild_required = true;
				$key_lists = self::assertOwnKeyListed($full_site_dir, $keys['public_b64']);
				// The binaries carry the release keys they were built with and
				// the signature of the key that built them. A changed key list
				// or signing key at the same version would ship a manifest
				// naming keys its binaries do not hold (specs/release_key_rotation.md
				// F12): the version has to move, so they are built again.
				// A manifest from before the signing key was recorded was built
				// here with this site's key, as the refresh below says.
				$signed_by = (string)($manifest['signing_public_key'] ?? '') !== '' ? (string)$manifest['signing_public_key'] : $keys['public_b64'];
				$baked_was = self::bakedReleaseKeys(array('signing_public_key' => $signed_by) + $manifest);
				$baked_now = $key_lists['release_keys'];
				sort($baked_was);
				sort($baked_now);
				if ($baked_was !== $baked_now || $signed_by !== $keys['public_b64']) {
					throw new Exception("the release keys (release_keys/release/) or this site's signing key changed since agent v{$agent_version} "
						. 'was built, and the version did not: its binaries hold the old keys. Raise the version in main.go so the agent '
						. 'is built again with these keys, then publish again');
				}
				$wanted = array('signing_public_key' => $keys['public_b64']) + $key_lists;
				$current = array();
				foreach ($wanted as $k => $v) { $current[$k] = $manifest[$k] ?? null; }
				if ($current !== $wanted) {
					// The key lists come from the repository, so a key added
					// there ships in the next release whether or not the agent
					// itself was rebuilt.
					foreach ($wanted as $k => $v) { $manifest[$k] = $v; }
					file_put_contents($dist_dir . '/manifest.json',
						json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
					$say('Agent artifact: manifest.json key lists refreshed from release_keys/');
				}

				// The release statement names the agent source's HEAD as the
				// commit the binaries are built from, and a verifier rebuilds
				// them from it. A bundle built from an earlier commit at the
				// same version is only that commit's build if the source
				// still builds the same bytes: rebuild and compare, and record
				// HEAD when they match. Different bytes at the same version
				// would ship a binary nobody can rebuild from the named
				// commit, so the version has to move first.
				$head = $source_commit;
				if ($head !== null && ($manifest['source_commit'] ?? null) !== $head) {
					$account = GoBinaryPublisher::buildAccount($full_site_dir);
					$changed = self::rebuildDiffers($src, $agent_version, $manifest, $dist_dir . '.check', $account);
					if ($changed !== array()) {
						throw new Exception('the agent source at ' . substr($head, 0, 12) . ' builds a different binary for '
							. implode(', ', $changed) . " than the bundled v{$agent_version}, and the version did not change. "
							. 'Raise the version in main.go so nodes take the new binary, then publish again');
					}
					$manifest['source_commit'] = $head;
					file_put_contents($dist_dir . '/manifest.json',
						json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
					$say('Agent artifact: v' . $agent_version . ' rebuilt from ' . substr($head, 0, 12) . ' to the same bytes; recorded as its source commit');
				}
				$msg = "Agent artifact: v{$agent_version} already bundled - unchanged";
				$say($msg);
				return $result(self::STATUS_SKIPPED, $msg, $agent_version, $bundled_version);
			}

			// Past this point the bundle is known to be wrong for this release:
			// anything that goes wrong now is a failure, not a carry-forward.
			$rebuild_required = true;

			$keys = self::ensureKeys($full_site_dir . '/config');
			$key_lists = self::assertOwnKeyListed($full_site_dir, $keys['public_b64']);
			$say("Agent artifact: building v{$agent_version} (was " . ($bundled_version ?: 'none') . ") - signing key read from config/agent_signing_key, listed in release_keys/");

			// A box holding agent source newer than the bundle is a publishing
			// management node; a missing toolchain there is a broken box, not a
			// reason to ship the old agent.
			$account = GoBinaryPublisher::buildAccount($full_site_dir);
			$official = self::officialGo($src, $account);
			$go = $official['go'];
			$go_toolchain = $official['toolchain'];
			$say("Agent artifact: toolchain {$go_toolchain} (official, checksum-verified)" . GoBinaryPublisher::compiledAs($account));

			$staging = $dist_dir . '.staging';
			PathHelper::deleteTree($staging);
			if (!mkdir($staging, 0755, true)) {
				throw new Exception("cannot create staging dir {$staging}");
			}

			$binaries = array();
			foreach (self::ARCHES as $arch) {
				$raw_path = $staging . '/joinery-agent-linux-' . $arch;
				self::buildBinary($go, $src, $arch, $agent_version, implode(',', $key_lists['release_keys']), $key_lists, $raw_path, $account);

				$raw = file_get_contents($raw_path);
				if ($raw === false || strlen($raw) < 1024 * 1024) {
					throw new Exception("built binary for {$arch} is missing or implausibly small");
				}
				$signature = sodium_crypto_sign_detached($raw, $keys['secret']);
				// Round-trip check: never ship a bundle the agent would refuse.
				if (!sodium_crypto_sign_verify_detached($signature, $raw, $keys['public'])) {
					throw new Exception("self-verification of the {$arch} signature failed");
				}

				$gz_name = 'joinery-agent-linux-' . $arch . '.gz';
				if (file_put_contents($staging . '/' . $gz_name, gzencode($raw, 9)) === false) {
					throw new Exception("cannot write {$gz_name}");
				}
				unlink($raw_path);

				$binaries['linux-' . $arch] = array(
					'file'      => $gz_name,
					'sha256'    => hash('sha256', $raw),
					'signature' => base64_encode($signature),
				);
				$say('  - ' . $gz_name . ' (' . round(filesize($staging . '/' . $gz_name) / 1048576, 1) . ' MB)');
			}

			$service_src = $src . '/install/joinery-agent.service';
			if (file_exists($service_src)) {
				copy($service_src, $staging . '/joinery-agent.service');
			} else {
				$say('Agent artifact: WARNING - systemd unit missing from agent source; bundle ships without it');
			}

			$manifest_json = json_encode(
				array('version' => $agent_version, 'source_commit' => $source_commit,
				      'go_toolchain' => $go_toolchain, 'binaries' => $binaries,
				      'signing_public_key' => $keys['public_b64'],
				      // What the binaries above were built with. The lists beside
				      // them follow release_keys/ on every publish; these stay as
				      // built until the agent is rebuilt.
				      'baked_keys' => array('release_keys' => $key_lists['release_keys'], 'statement_keys' => $key_lists['statement_keys'], 'log_keys' => $key_lists['log_keys'])) + $key_lists,
				JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
			);
			if (file_put_contents($staging . '/manifest.json', $manifest_json . "\n") === false) {
				throw new Exception('cannot write manifest.json');
			}

			// agent_dist also holds what other publishers put there: the support
			// bundle, the release statement. The rebuild replaces the agent's own
			// files only, so the rest goes on into the new directory, and a
			// publisher that keeps its previous output (a support bundle carried
			// forward) still has it to keep (B70).
			foreach (is_dir($dist_dir) ? (scandir($dist_dir) ?: array()) : array() as $f) {
				if ($f[0] === '.' || self::ownFile($f) || !is_file($dist_dir . '/' . $f) || file_exists($staging . '/' . $f)) {
					continue;
				}
				if (!copy($dist_dir . '/' . $f, $staging . '/' . $f)) {
					throw new Exception("cannot carry {$f} into the new agent_dist");
				}
			}

			// Swap staging into place; the old artifact survives any failure above.
			$old = $dist_dir . '.old';
			if (!PathHelper::deleteTree($old)) {
				// Said here, where it is known, rather than as the rename's
				// failure one line down. The usual cause is ownership: this
				// directory is left behind by whoever published last, and a
				// publish that ran as root leaves one the site user cannot
				// touch.
				$owner = @fileowner($old);
				$who   = ($owner !== false && function_exists('posix_getpwuid'))
					? (string)(@posix_getpwuid($owner)['name'] ?? $owner) : (string)$owner;
				throw new Exception('cannot clear the previous ' . basename($old)
					. ' (owned by ' . ($who !== '' ? $who : 'another user')
					. ', and this publish runs as ' . self::whoami() . '). Remove it and publish again');
			}
			if (is_dir($dist_dir) && !rename($dist_dir, $old)) {
				throw new Exception('cannot move previous agent_dist aside');
			}
			if (!rename($staging, $dist_dir)) {
				if (is_dir($old)) { rename($old, $dist_dir); }
				throw new Exception('cannot move new agent_dist into place');
			}
			PathHelper::deleteTree($old);

			$msg = "Agent artifact: bundled v{$agent_version} for " . implode(', ', self::ARCHES);
			$say($msg);
			// The bundle now holds what was just built; the pre-build version is history.
			return $result(self::STATUS_BUILT, $msg, $agent_version, $agent_version);
		} catch (\Throwable $e) {
			if (isset($staging)) { PathHelper::deleteTree($staging); }

			if (!$rebuild_required) {
				// Nothing was owed for this release, so the existing bundle is
				// still the right one to ship.
				$msg = 'Agent artifact: WARNING - ' . $e->getMessage() . '; previous artifact (if any) carried forward';
				$say($msg);
				return $result(self::STATUS_CARRIED, $msg, $agent_version, $bundled_version);
			}

			$msg = 'Agent artifact: FAILED to build v' . $agent_version
			     . ' (bundle is at ' . ($bundled_version ?: 'none') . ') - ' . $e->getMessage();
			$say($msg);
			return $result(self::STATUS_FAILED, $msg, $agent_version, $bundled_version);
		}
	}

	/**
	 * Why a publish from this box would be refused for uncommitted work, as a
	 * sentence list for a person, or '' when nothing is in the way. The publish
	 * job makes the same check as its first step after the tests; asking it here
	 * means the form is not offered to be refused. Nothing is said about a box
	 * that republishes the release it received (it builds from signed files, not
	 * from its own tree). The agent source is not asked about: nothing in it is
	 * held, a page on a fenced machine cannot see it, and the job looks for itself.
	 *
	 * @return array{lines:string[]} one entry per repository, each naming its files
	 */
	public static function uncommittedAdvice() {
		if (!DeploymentHelper::mayMintReleaseVersion()) {
			return array('lines' => array());
		}
		$b = ReleaseCommit::coreBlockers(PathHelper::getSiteRoot());
		$lines = array();
		$show = function (array $paths) {
			$shown = array_slice($paths, 0, 12);
			return implode(', ', $shown) . (count($paths) > 12 ? ' and ' . (count($paths) - 12) . ' more' : '');
		};
		if ($b['core']) {
			$lines[] = 'The core repository has uncommitted changes that a release reads from this box rather than from the commit: '
				. $show($b['core']) . '.';
			$notes = ReleaseCommit::blockerNotes(PathHelper::getSiteRoot(), array_slice($b['core'], 0, 12));
			foreach ($notes as $path => $about) {
				$lines[] = $path . ' - ' . implode('; ', $about) . '.';
			}
			$lines[] = 'To see which session changed them, run: work --owners ' . implode(' ', array_map('escapeshellarg', array_slice($b['core'], 0, 12)));
		}
		foreach ($b['unreadable'] as $why) {
			$lines[] = ucfirst($why) . '.';
		}
		return array('lines' => $lines);
	}

	/**
	 * The agent's source checkout on this box. A publish, which runs as root,
	 * runs git in it and signs what it builds from it for every server, so only
	 * root says where it is: DEFAULT_SOURCE_PATH, or the folder the SOURCE_KEY
	 * line of root's own environment file for the agent names, which is where
	 * the agent's own build looks too. Never the database: the web user writes
	 * that. The file counts as the agent's own build counts it: a plain file,
	 * root's (or this process's own, where that is not root), writable by
	 * nobody else. A process that may not read it takes the default.
	 *
	 * A test's private copy names its own folder in SOURCE_ENV; root does not
	 * read it.
	 *
	 * @param string $env_file tests only
	 */
	public static function sourcePath(string $env_file = self::AGENT_ENV_FILE) {
		$me = function_exists('posix_geteuid') ? posix_geteuid() : 0;
		$told = (string)getenv(self::SOURCE_ENV);
		if ($told !== '' && $me !== 0) {
			return rtrim($told, '/');
		}
		// lstat: a link is whoever made it, not whoever owns what it points at.
		$st = @lstat($env_file);
		if ($st !== false && in_array($st['uid'], array(0, $me), true) && ($st['mode'] & 0170022) === 0100000
				&& preg_match_all('/^[ \t]*' . self::SOURCE_KEY . '[ \t]*=[ \t]*(["\']?)(\S+)\1[ \t]*$/m', (string)@file_get_contents($env_file), $m)) {
			return rtrim(end($m[2]), '/');   // the last line wins, as for the agent
		}
		return self::DEFAULT_SOURCE_PATH;
	}

	/**
	 * The key lists the repository publishes (spec release_transparency
	 * D5): every Ed25519 release key under release_keys/release/, every P-256
	 * statement key under release_keys/statement/ and every checkpoint key
	 * under release_keys/log/, read from the tree so that a rotation is a
	 * commit diff. The bundle manifest carries the three lists; a node's key
	 * files are derived from them.
	 *
	 * @return array{release_keys:string[], statement_keys:string[], log_keys:array<array{origin:string,key:string}>}
	 */
	public static function repoKeyLists($full_site_dir) {
		$base = rtrim($full_site_dir, '/') . '/maintenance_scripts/install_tools/release_keys';
		$release = array();
		foreach (glob($base . '/release/*.pub') ?: array() as $file) {
			$b64 = trim((string)file_get_contents($file));
			$raw = $b64 !== '' ? base64_decode($b64, true) : false;
			if ($raw !== false && strlen($raw) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
				$release[] = base64_encode($raw);
			}
		}
		// One rule for what a statement or log key is, shared with the log
		// client: a file the publisher would not sign by or pin is never
		// shipped either.
		$statement = array_map('base64_encode', ReleaseLogClient::repoStatementKeys($full_site_dir));
		$log = array();
		foreach (ReleaseLogClient::repoLogKeys($full_site_dir) as $origin => $ders) {
			foreach ($ders as $der) {
				$log[] = array('origin' => $origin, 'key' => base64_encode($der));
			}
		}
		sort($release);
		sort($statement);
		return array('release_keys' => $release, 'statement_keys' => $statement, 'log_keys' => $log);
	}

	/**
	 * The authority this release names (specs/release_key_rotation.md R1, F2):
	 * the release and statement keys allowed to sign the next change to the
	 * keys nodes trust. release_keys/authority lists the files that form it,
	 * one per line ('release/joinery.pub', 'statement/joinery-7516f013.pub');
	 * without that file the authority is every release and statement key
	 * listed. Each line must name a key repoKeyLists() lists, and the
	 * authority must hold at least one of each kind, or nothing could ever
	 * change the set again.
	 *
	 * @return array{release_keys:string[], statement_keys:string[]}
	 * @throws Exception when the file names a key that is not listed, or leaves a kind empty
	 */
	public static function repoAuthority($full_site_dir) {
		$lists = self::repoKeyLists($full_site_dir);
		$base = rtrim($full_site_dir, '/') . '/maintenance_scripts/install_tools/release_keys';
		$file = $base . '/authority';
		if (!is_file($file)) {
			return array('release_keys' => $lists['release_keys'], 'statement_keys' => $lists['statement_keys']);
		}
		$out = array('release_keys' => array(), 'statement_keys' => array());
		foreach (preg_split('/\r\n|\r|\n/', (string)file_get_contents($file)) as $line) {
			$line = trim($line);
			if ($line === '' || $line[0] === '#') {
				continue;
			}
			if (!preg_match('#^(release|statement)/[A-Za-z0-9._-]+\.pub$#', $line, $m) || !is_file($base . '/' . $line)) {
				throw new Exception("release_keys/authority names {$line}, which is not a key file under release_keys/release/ or release_keys/statement/");
			}
			$raw = base64_decode(trim((string)file_get_contents($base . '/' . $line)), true);
			$b64 = $raw === false ? '' : base64_encode($raw);
			$list = $m[1] . '_keys';
			if (!in_array($b64, $lists[$list], true)) {
				throw new Exception("release_keys/authority names {$line}, whose key is not one this release installs");
			}
			if (!in_array($b64, $out[$list], true)) {
				$out[$list][] = $b64;
			}
		}
		foreach ($out as $list => $keys) {
			if ($keys === array()) {
				throw new Exception("release_keys/authority names no {$list}: nothing could change the keys nodes trust after this release");
			}
			sort($out[$list]);
		}
		return $out;
	}

	/**
	 * Refuse to sign with a key the repository does not publish. The lists are
	 * what every node will trust; a key missing from them would verify today
	 * and be invisible to anyone reading the commit.
	 *
	 * The StackScript checks the first release a new Linode installs against
	 * keys of its own, pasted at Linode by hand. It must name the same keys, so
	 * a change of key cannot be published while the script would refuse it.
	 */
	public static function assertOwnKeyListed($full_site_dir, $own_public_b64) {
		$lists = self::repoKeyLists($full_site_dir);
		if (!in_array($own_public_b64, $lists['release_keys'], true)) {
			throw new Exception('this site\'s signing key is not listed in maintenance_scripts/install_tools/release_keys/release/; '
				. 'add its public half there (one base64 line, any name .pub) and commit it, so the key a node trusts is the key the repository shows');
		}
		$pasted = self::stackscriptKeys($full_site_dir);
		if ($pasted !== null && $pasted !== $lists['release_keys']) {
			throw new Exception('the StackScript for new Linodes (' . self::STACKSCRIPT . ') does not name the release keys in '
				. 'maintenance_scripts/install_tools/release_keys/release/; set its RELEASE_KEYS to ' . implode(' ', $lists['release_keys'])
				. ', commit it, and paste the file at Linode before the first release a new key signs, or new installs there stop');
		}
		return $lists;
	}

	/** The text pasted at Linode as our StackScript, under the site root. */
	const STACKSCRIPT = 'maintenance_scripts/install_tools/linode_stackscript_wrapper.sh';

	/**
	 * The release keys the StackScript checks a new Linode's first release
	 * against, sorted as repoKeyLists() sorts them, or null in a tree that
	 * holds no StackScript.
	 *
	 * @return string[]|null
	 */
	public static function stackscriptKeys($full_site_dir): ?array {
		$file = rtrim($full_site_dir, '/') . '/' . self::STACKSCRIPT;
		if (!is_file($file)) {
			return null;
		}
		if (!preg_match('/^RELEASE_KEYS="([^"]*)"$/m', (string)file_get_contents($file), $m)) {
			return array();
		}
		$keys = preg_split('/\s+/', trim($m[1]), -1, PREG_SPLIT_NO_EMPTY);
		sort($keys);
		return $keys;
	}

	/**
	 * The agent versions this machine's own agent rolled back, because a new
	 * binary of each did not keep running here. The agent's watchdog writes
	 * them beside the installed binary, readable by everyone, and removes
	 * each once the agent running is newer. Both files are read: the first
	 * names the newest failure only, and where the release's build of the
	 * version running fails after this machine's own build of a newer one,
	 * the newest is no longer the version the source holds. A power cut
	 * during the three-minute trial ends the same way as a crash, which is
	 * why the refusal says "did not keep running" and not "failed to start".
	 *
	 * @return string[]
	 */
	public static function rolledBackHere(): array {
		$beside = static::$agent_binary ?? self::AGENT_BINARY;
		$named = array();
		$raw = @file_get_contents($beside . self::ROLLED_BACK_SUFFIX, false, null, 0, 64);
		if (is_string($raw)) {
			$named[] = trim($raw);
		}
		$raw = @file_get_contents($beside . self::ROLLED_BACK_BUILDS_SUFFIX, false, null, 0, 4096);
		if (is_string($raw)) {
			$lines = explode("\n", trim($raw));
			for ($i = 0; $i < count($lines); $i += 2) {
				$named[] = trim($lines[$i]);
			}
		}
		$versions = array();
		foreach ($named as $version) {
			if (preg_match(self::VERSION_PATTERN, $version) && !in_array($version, $versions, true)) {
				$versions[] = $version;
			}
		}
		return $versions;
	}

	/** Parse the agent's own version out of main.go. */
	public static function readSourceVersion($src) {
		$main = @file_get_contents($src . '/main.go');
		if ($main && preg_match('/var\s+version\s*=\s*"([^"]+)"/', $main, $m)) {
			return $m[1];
		}
		return null;
	}

	/**
	 * The agent version at the source's HEAD commit: what a release builds
	 * (publish builds from the commit, not the working tree). Null when the
	 * source is not a git checkout or main.go names no version there.
	 */
	public static function readCommittedVersion($src) {
		$r = ReleaseCommit::git($src, array('show', 'HEAD:main.go'));
		if ($r['exit'] === 0 && preg_match('/var\s+version\s*=\s*"([^"]+)"/', implode("\n", $r['out']), $m)) {
			return $m[1];
		}
		return null;
	}

	/** Read agent_dist/manifest.json; returns null when absent/unreadable. */
	public static function readManifest($dist_dir) {
		$raw = @file_get_contents($dist_dir . '/manifest.json');
		if ($raw === false) { return null; }
		$m = json_decode($raw, true);
		return is_array($m) ? $m : null;
	}

	/**
	 * Whether a file in agent_dist is the agent's own (its binaries, its unit,
	 * its manifest), which a rebuild writes afresh; any other belongs to
	 * another publisher and outlives the rebuild.
	 */
	public static function ownFile($name) {
		return $name === 'manifest.json' || strpos($name, 'joinery-agent') === 0;
	}

	/**
	 * The public key compiled into the agent bundle this site ships, base64,
	 * or null when the bundle predates the record (or there is no bundle).
	 */
	public static function bundleSigningKey($full_site_dir) {
		$manifest = self::readManifest($full_site_dir . '/public_html/agent_dist');
		$key = is_array($manifest) ? trim((string)($manifest['signing_public_key'] ?? '')) : '';
		return $key !== '' ? $key : null;
	}

	/** True when every binary the manifest names exists on disk. */
	public static function artifactsPresent($dist_dir, $manifest) {
		if (!$manifest || empty($manifest['binaries'])) { return false; }
		foreach ($manifest['binaries'] as $entry) {
			if (empty($entry['file']) || !file_exists($dist_dir . '/' . $entry['file'])) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Load the Ed25519 signing keypair, generating it on first use.
	 * Secret key: {config_dir}/agent_signing_key (base64, 0600).
	 * Public key: {config_dir}/agent_signing_key.pub (base64).
	 *
	 * @return array{secret:string, public:string, public_b64:string}
	 */
	public static function ensureKeys($config_dir) {
		$secret_path = $config_dir . '/agent_signing_key';
		$public_path = $secret_path . '.pub';

		if (!file_exists($secret_path)) {
			if (!is_dir($config_dir) || !is_writable($config_dir)) {
				throw new Exception("config dir {$config_dir} is not writable; cannot create agent signing key");
			}
			$pair = sodium_crypto_sign_keypair();
			$secret_b64 = base64_encode(sodium_crypto_sign_secretkey($pair));
			$public_b64 = base64_encode(sodium_crypto_sign_publickey($pair));
			// Create the file 0600 BEFORE writing key material so the secret is
			// never briefly world-readable (P-21).
			if (file_put_contents($secret_path, '') === false) {
				throw new Exception("cannot write {$secret_path}");
			}
			if (chmod($secret_path, 0600) === false) {
				@unlink($secret_path);
				throw new Exception("cannot secure {$secret_path} (chmod 600 failed)");
			}
			if (file_put_contents($secret_path, $secret_b64 . "\n") === false) {
				throw new Exception("cannot write {$secret_path}");
			}
			file_put_contents($public_path, $public_b64 . "\n");
			chmod($public_path, 0644);
			$minted = true;
		} else {
			$minted = false;
		}

		$secret_b64 = @file_get_contents($secret_path);
		if ($secret_b64 === false) {
			throw new Exception("cannot read {$secret_path} (created by another user? fix ownership)");
		}

		// The signing key is the fleet trust root, and it lives inside this
		// site's own project tree at config/agent_signing_key — so the site's
		// encrypted project backup already carries it, openable with the
		// recovery key. That is the same guarantee a separate recovery record
		// gave, without a second thing to keep in step.

		$secret = base64_decode(trim($secret_b64), true);
		if ($secret === false || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
			throw new Exception("agent signing key at {$secret_path} is malformed");
		}
		$public = sodium_crypto_sign_publickey_from_secretkey($secret);
		$public_b64 = base64_encode($public);
		// Keep the .pub sibling honest (it is what manual builds embed).
		$on_disk = @file_get_contents($public_path);
		if ($on_disk === false || trim($on_disk) !== $public_b64) {
			@file_put_contents($public_path, $public_b64 . "\n");
			@chmod($public_path, 0644);
		}

		return array('secret' => $secret, 'public' => $public, 'public_b64' => $public_b64);
	}

	/** The official toolchain the agent's go.mod pins (GoBinaryPublisher::officialGo), fetched into the build cache. */
	private static function officialGo($src, $account = null) {
		$cache_root = GoBinaryPublisher::privateCacheRoot(self::BUILD_CACHE, $account);
		return GoBinaryPublisher::officialGo(self::findGo(), $src, $cache_root . '/gomodcache', $cache_root, $account);
	}

	/** Locate the Go that fetches the official toolchain. */
	public static function findGo() {
		foreach (array('/usr/bin/go', '/usr/local/go/bin/go') as $candidate) {
			if (is_executable($candidate)) { return $candidate; }
		}
		$found = trim((string)shell_exec('command -v go 2>/dev/null'));
		return $found !== '' ? $found : null;
	}

	/**
	 * The release-log keys a binary is built with, as its two -X values: the
	 * statement keys comma-separated, the log keys as origin:key pairs
	 * (releaselog.go). A binary holding both requires the public log of its
	 * own next update.
	 *
	 * @return array{statement:string, log:string}
	 */
	public static function bakedKeyFlags(array $key_lists) {
		$log = array();
		foreach ($key_lists['log_keys'] ?? array() as $pair) {
			$log[] = $pair['origin'] . ':' . $pair['key'];
		}
		return array('statement' => implode(',', $key_lists['statement_keys'] ?? array()), 'log' => implode(',', $log));
	}

	/**
	 * The release keys a bundle's binaries were built with (main.updatePubKeyB64,
	 * comma-separated: specs/release_key_rotation.md R3): baked_keys.release_keys,
	 * or for a bundle built before the agent took a list, its one signing key.
	 */
	public static function bakedReleaseKeys(array $manifest) {
		$listed = $manifest['baked_keys']['release_keys'] ?? null;
		if (is_array($listed) && $listed !== array()) {
			return array_values($listed);
		}
		$one = (string)($manifest['signing_public_key'] ?? '');
		return $one === '' ? array() : array($one);
	}

	/**
	 * Build the source again with the inputs the bundle records (its version,
	 * signing key and baked keys) and return the platforms whose binary is not
	 * the bundled one. Empty when the source still builds the bundle's bytes.
	 */
	private static function rebuildDiffers($src, $version, array $manifest, $scratch, $account = null) {
		$go = self::officialGo($src, $account)['go'];
		PathHelper::deleteTree($scratch);
		if (!mkdir($scratch, 0755, true)) {
			throw new Exception("cannot create {$scratch}");
		}
		$changed = array();
		try {
			foreach ($manifest['binaries'] ?? array() as $platform => $bin) {
				$out = $scratch . '/' . $platform;
				self::buildBinary($go, $src, substr($platform, strlen('linux-')), $version,
					implode(',', self::bakedReleaseKeys($manifest)), (array)($manifest['baked_keys'] ?? array()), $out, $account);
				if (hash_file('sha256', $out) !== ($bin['sha256'] ?? null)) {
					$changed[] = $platform;
				}
			}
		} finally {
			PathHelper::deleteTree($scratch);
		}
		return $changed;
	}

	/** Cross-compile one arch with the version, the release keys (comma-separated) and release-log keys baked in. */
	private static function buildBinary($go, $src, $arch, $version, $public_b64, array $key_lists, $out_path, $account = null) {
		$baked = self::bakedKeyFlags($key_lists);
		$ldflags = sprintf('-X main.version=%s -X main.updatePubKeyB64=%s -X main.releaseStatementKeysB64=%s -X main.releaseLogKeysB64=%s',
			$version, $public_b64, $baked['statement'], $baked['log']);
		GoBinaryPublisher::goBuild($go, $src, $arch, $ldflags, $out_path, GoBinaryPublisher::privateCacheRoot(self::BUILD_CACHE, $account), $account);
	}

	/** Recursively remove a directory if it exists. */
	/**
	 * Remove a directory tree. Returns TRUE only if it is actually gone.
	 *
	 * The return value is the whole point, and it was added after a silent
	 * failure cost an evening. A publish that once ran as root leaves
	 * agent_dist.old owned by root; every later publish runs as the site user,
	 * cannot unlink anything inside it, and — when this swallowed that — went on
	 * to fail at the NEXT step with 'cannot move previous agent_dist aside'.
	 * That message names the wrong operation and sends the reader to the wrong
	 * file. The build then refuses, correctly, because it will not ship a stale
	 * agent; but the reason it gives has to be the reason it happened.
	 */
	/** Which account this publish is running as, for an ownership message. */
	private static function whoami() {
		if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
			$u = @posix_getpwuid(posix_geteuid());
			if (is_array($u) && !empty($u['name'])) { return (string)$u['name']; }
		}
		return (string)@get_current_user();
	}

}
