<?php
/**
 * VaultHealth - host-hardening checks for the Sealed Vault's unlock window.
 *
 * The unwrapped secret key lives only in the RAM store (includes/RamStore.php,
 * on tmpfs) for the duration of a window (includes/VaultUnlock.php). These
 * checks verify the host facts that keep it off any disk path even so: the
 * store on tmpfs and private to the web user, APCu (the class map's) backed by
 * anonymous shared memory rather than a file on disk, the PHP worker's
 * core dumps disabled (a crash must not write the key to a core file), and
 * swap off or encrypted (an idle worker's pages must not land on disk in the
 * clear). Best-effort and advisory — a check that cannot be verified from
 * within PHP reports 'unknown', never a false pass.
 *
 * Unlike a plugin's provisioners (declared in plugin.json, surfaced on
 * /admin/admin_plugins - docs/plugin_developer_guide.md § Declaring Host
 * Provisioners), this is core and has no such registry to plug into yet, so
 * it is surfaced directly: the five disk-exposure rows through VaultHostHealth
 * (an admin notice and the management node's stats), the others through their
 * own notices, and every row through the CLI,
 * maintenance_scripts/dev_tools/check_vault_health.php.
 *
 * Each check reads its host facts through a parameter with a live default,
 * so tests/vault/vault_health_test.php can hand it a fixture and cover every
 * branch on any box.
 *
 * @version 1.27 - the unsigned row names only packages whose files are on disk, not an uninstalled plugin's record
 * @version 1.26 - the converger row is unmet while the site's permissions sweep keeps failing (HostConvergerNotice)
 * @version 1.25 - a plain swap's reason names host_swap.sh switching it off and how to keep disk swap (encrypt it)
 * @version 1.24 - the swap rule judges a row as zram or dm-crypt only as a block device (Type partition)
 *                sysfs has, and zram only with no backing device; a container finds the host's zram in
 *                sysfs by name (it read unknown). The unseal daemon row accepts a daemon serving unlocked
 *                on swap that never reaches a disk, and words each refusal: disk swap, a swap check that
 *                did not answer, an older installer's memlock, and the launcher's swap refusal
 * @version 1.23 - checkUnsignedExtensions() lists a sandboxed plugin our key did not sign
 * @version 1.22 - a swap device a container cannot see is found by its device-mapper name, else unknown, not plain
 * @version 1.21 - header names where the rows show (VaultHostHealth); no row is shown at vault setup
 * @version 1.20 - the stalled-queue reason names RootState::requestLogDir() (specs/shell_command_audit.md D1)
 * @version 1.19 - the previous-build row states the launcher's rule (four starts with no five-minute run)
 * @version 1.18 - the unseal daemon row says when new windows are held in the pool (the fallback after five silent minutes)
 * @version 1.17 - a row for the unseal daemon (specs/unseal_daemon.md WP3): installed, answering, on the
 *                 current build, not held, its memory locked; checkUnsealDaemon(), read from UnsealDaemon::facts()
 * @version 1.16 - the APCu check is the class map's; comments name the RAM store as the window's home (WP4)
 * @version 1.15 - a row for the RAM store (includes/RamStore.php): its directory is on tmpfs, ours, and
 *                 0700, or the store refuses and no window can open (strategy/object_free_window_store.md);
 *                 from the CLI, every user's directory for the site, each against the uid its name claims;
 *                 unmet too when a reload would not end windows (OPcache off or restricted, or not PHP-FPM)
 * @version 1.14 - a row for post-quantum sealing: PHP-FPM reaches ML-KEM through FFI to OpenSSL 3.5,
 *                 read from php-fpm -i when run from the CLI; advice by cause (specs/post_quantum_sealing.md R4)
 * @version 1.13 - a failed or refused installer names the plugin and the Plugins page, or, for a core
 *                 installer, logs/host_converger.log (plugin_installer_from_the_browser.md D5)
 * @version 1.12 - the converger row reads HostConvergerNotice::runState(): one installed minutes ago that has
 *                 not run yet is unknown rather than unmet
 * @version 1.11 - the converger's advice names the journal: on a host with a data root it logs there
 * @version 1.10 - on an encrypted data root, a row for its break-glass copy: there is one, sealed to a
 *                 key that is held (specs/hosted_data_promise_disk_encryption.md WP4)
 * @version 1.9 - the unsigned row also lists extensions recorded 'unlogged' (signed by us, not in the
 *                public release log), installed on the same acknowledgement
 * @version 1.8 - the unsigned row lists page themes only; a style theme has nothing
 *                that runs (specs/style_themes.md WP4)
 * @version 1.7 - a ninth row: the unsigned plugins and themes present, by
 *   name — advice, never a gate (specs/package_signing.md WP6)
 * @version 1.6 - an eighth check: config/release_verify_keys is present, so
 *   root can tell our archives from a stranger's before it installs one
 *   (specs/package_signing.md WP1)
 * @version 1.5 - a seventh check: this box's own TLS certificate renews on
 *   schedule, read from the summary the host converger writes
 *   (specs/implemented/tls_and_origin_trust.md WP11)
 * @version 1.4 - the host-converger check also fails on a root request queued
 *   for over a day, and on an installer the runner refused to attribute. The
 *   converger carries requests out as well as converging the host, so a
 *   stalled queue is the same machine failing in a way the timer's own
 *   heartbeat cannot show (specs/implemented/read_only_tree.md)
 * @version 1.3 - a sixth check: the host converger has run within a day
 *                (specs/implemented/host_converger.md)
 * @version 1.2 - a fifth check: the parser jail is installed, so strangers'
 *                bytes are never parsed as the web user (specs/parser_jail.md)
 * @version 1.1 - specs/vault_exposure_quick_fixes.md Q2-Q4: the core-dump check
 *                reads kernel.core_pattern (apport ignores the rlimit); the swap
 *                check confirms dm-crypt from sysfs and accepts zram; a fourth
 *                check keeps exception arguments out of the log
 * @version 1.0
 */
class VaultHealth {

	/**
	 * Run every check and return a flat result list.
	 * @return array<array{key:string,label:string,state:string,reason:string}>
	 *         state is one of 'verified' | 'unmet' | 'unknown'.
	 */
	public static function runAll(): array {
		$checks = [
			self::checkApcuAnonymous(),
			self::checkRamStore(),
			self::checkCoredumpsDisabled(),
			self::checkExceptionArgs(),
			self::checkSwapSafe(),
			self::checkParserJail(),
			self::checkUnsealDaemon(),
			self::checkHostConverger(),
			self::checkCertificates(),
			self::checkReleaseVerifyKeys(),
			self::checkUnsignedExtensions(),
			self::checkPostQuantum(),
		];
		// Only on a server whose data root is encrypted: elsewhere there is
		// no break-glass copy to have.
		$data_root = DataRootStatus::read();
		if (DataRootStatus::encrypted($data_root)) {
			$checks[] = self::checkDataRootBreakGlass($data_root);
		}
		return $checks;
	}

	/**
	 * Post-quantum key protection (specs/post_quantum_sealing.md R4): PHP-FPM,
	 * the process that seals for web requests, reaches ML-KEM-768 through FFI
	 * to OpenSSL 3.5. A web request answers for itself. The CLI (the only
	 * caller today, check_vault_health.php) accepts ffi.enable = preload for
	 * itself, so it also reads PHP-FPM's own effective settings with
	 * `php-fpmX.Y -i`, which sees a conf.d override as well as php.ini.
	 *
	 * The advice follows the cause: an FFI setting is the host converger's to
	 * fix; OpenSSL older than 3.5 (or no libcrypto 3) only a newer OS fixes.
	 *
	 * @param array|null $facts Injected for tests: ['reason' => ?string,
	 *   'cause' => ?string, 'fpm' => null|false|['ffi_loaded' => bool, 'enable' => string]]
	 *   where fpm null means "this is the web process", false "could not read".
	 */
	public static function checkPostQuantum(?array $facts = null): array {
		$key = 'post_quantum';
		$label = 'PHP-FPM can protect keys with post-quantum sealing (ML-KEM through OpenSSL 3.5)';
		if ($facts === null) {
			$facts = [
				'reason' => SealedBox::pqReadyReason(),
				'cause'  => SealedBox::pqReadyCause(),
				'fpm'    => (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') ? self::fpmFfiFacts() : null,
			];
		}
		$converger = ' The host converger sets ffi.enable = On for PHP-FPM on its next run: '
			. HostConvergerNotice::installCommand();
		$os_bound = in_array($facts['cause'], [MlKem768::CAUSE_OPENSSL, MlKem768::CAUSE_LIBCRYPTO], true);
		// An FFI setting or extension missing in the CLI says nothing about
		// PHP-FPM, which has its own ini: when PHP-FPM's facts are at hand,
		// they answer. Only libcrypto is shared by every SAPI on the host.
		if ($facts['reason'] !== null && !$os_bound && $facts['fpm'] !== null) {
			$facts['reason'] = null;
		}
		if ($facts['reason'] !== null) {
			return ['key' => $key, 'label' => $label, 'state' => 'unmet',
				'reason' => $facts['reason'] . ($os_bound
					? ' This cannot be fixed in place: the site has to move to a server running Ubuntu 26.04 or later.'
					: $converger)];
		}
		$fpm = $facts['fpm'];
		if ($fpm === false) {
			return ['key' => $key, 'label' => $label, 'state' => 'unknown',
				'reason' => 'PHP-FPM\'s own settings could not be read (php-fpm -i gave no answer). Open Recovery Readiness '
					. 'in the browser, which answers for PHP-FPM itself.'];
		}
		if (is_array($fpm)) {
			$on = in_array(strtolower($fpm['enable']), ['1', 'on', 'true', 'yes'], true);
			if (!$fpm['ffi_loaded'] || !$on) {
				return ['key' => $key, 'label' => $label, 'state' => 'unmet',
					'reason' => 'PHP-FPM ' . ($fpm['ffi_loaded']
						? 'has ffi.enable = "' . $fpm['enable'] . '", so web requests cannot reach ML-KEM.'
						: 'does not load the FFI extension, so web requests cannot reach ML-KEM.')
						. $converger];
			}
		}
		return ['key' => $key, 'label' => $label, 'state' => 'verified', 'reason' => ''];
	}

	/**
	 * PHP-FPM's FFI settings, read from `php-fpmX.Y -i` for the version Apache
	 * hands PHP to (conf-enabled/phpX.Y-fpm.conf, as host_housekeeping.sh
	 * finds it; the CLI's own version when there is none): ['ffi_loaded' =>
	 * bool, 'enable' => string], or false when the binary is absent or gave
	 * no answer. `-i` reads the ini on disk, not the running workers; the
	 * converger restarts PHP-FPM after every change it writes, so the two
	 * differ for at most one converge.
	 */
	public static function fpmFfiFacts() {
		$version = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
		$enabled = glob('/etc/apache2/conf-enabled/php*-fpm.conf') ?: [];
		if (count($enabled) === 1 && preg_match('/php(\d+\.\d+)-fpm\.conf$/', $enabled[0], $m)) {
			$version = $m[1];
		}
		$lines = self::fpmInfoLines($version);
		return $lines === false ? false : self::parseFpmFfi($lines);
	}

	/**
	 * `php-fpmX.Y -i` for the version Apache hands requests to (the CLI's own
	 * when there is none), read once per process: [] when it fails, false when
	 * there is no such binary.
	 */
	private static function fpmInfoLines(?string $version = null) {
		static $cache = [];
		if ($version === null) {
			$version = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
			$enabled = glob('/etc/apache2/conf-enabled/php*-fpm.conf') ?: [];
			if (count($enabled) === 1 && preg_match('/php(\d+\.\d+)-fpm\.conf$/', $enabled[0], $m)) {
				$version = $m[1];
			}
		}
		if (array_key_exists($version, $cache)) {
			return $cache[$version];
		}
		$bin = '/usr/sbin/php-fpm' . $version;
		if (!is_executable($bin) || !function_exists('exec')) {
			return $cache[$version] = false;
		}
		$out = [];
		$rc = 1;
		@exec(escapeshellarg($bin) . ' -i 2>/dev/null', $out, $rc);
		return $cache[$version] = ($rc === 0 ? $out : []);
	}

	/** The FFI lines of a `php-fpm -i` listing; false when it has none. */
	public static function parseFpmFfi(array $lines) {
		$loaded = false;
		$enable = null;
		foreach ($lines as $line) {
			if (preg_match('/^FFI support\s*=>\s*enabled/i', $line)) {
				$loaded = true;
			} elseif (preg_match('/^ffi\.enable\s*=>\s*(\S+)/', $line, $m)) {
				$enable = $m[1];
			}
		}
		if (!$loaded && $enable === null) {
			return count($lines) ? ['ffi_loaded' => false, 'enable' => ''] : false;
		}
		return ['ffi_loaded' => $loaded, 'enable' => (string)$enable];
	}

	/**
	 * The encrypted data root's break-glass copy (specs/hosted_data_promise_disk_encryption.md
	 * WP4): there is one, and it is sealed to this site's recovery key or to
	 * the operator's, not to a key retired or given at install. Without it a
	 * lost key slot leaves nothing that opens the server's data.
	 *
	 * @param array|null  $status   Injected for tests: DataRootStatus::read() otherwise.
	 * @param string|null $site_fpr Injected for tests: this site's proven recovery key's fingerprint otherwise.
	 */
	public static function checkDataRootBreakGlass(?array $status = null, ?string $site_fpr = null): array {
		$key = 'data_root_break_glass';
		$label = 'The encrypted data root has a break-glass copy sealed to a key that is held';
		$status = $status ?? DataRootStatus::read();
		$ready = BackupRecoveryKey::is_ready();
		if ($site_fpr === null) {
			$site_fpr = $ready ? (string)BackupRecoveryKey::key_report()['fingerprint'] : '';
		}
		$problems = array();
		foreach (DataRootStatus::advice($status, $site_fpr, $ready) as $a) {
			if ($a['level'] !== 'info') {
				$problems[] = $a['text'];
			}
		}
		if (!$problems) {
			return ['key' => $key, 'label' => $label, 'state' => 'verified', 'reason' => ''];
		}
		return ['key' => $key, 'label' => $label, 'state' => 'unmet',
			'reason' => implode(' ', $problems) . ' The Backups page seals it to this site\'s recovery key.'];
	}

	/**
	 * Every plugin and page theme installed on a superadmin's acknowledgement
	 * of the unsigned warning, by name. Each has everything the site has and
	 * nobody we know wrote it; the owner said yes, and this row is where
	 * that stays visible. Advice, never a gate: nothing here deactivates
	 * anything.
	 *
	 * A style theme is never listed: it is stylesheets, fonts and images,
	 * which have everything the site has in the way a stylesheet does, and
	 * that is what the operator chose when they applied it
	 * (specs/style_themes.md).
	 *
	 * Nor is one whose files are gone, such as the record an uninstall leaves:
	 * there is no code of it here.
	 *
	 * @param array|null $unsigned Injected for tests: ['plugins' => [...names], 'themes' => [...names]]
	 */
	public static function checkUnsignedExtensions(?array $unsigned = null): array {
		$key = 'unsigned_extensions';
		$label = 'Every installed plugin and theme was built by Joinery';
		if ($unsigned === null) {
			$unsigned = ['plugins' => [], 'themes' => []];
			try {
				// 'unlogged' is signed by us but not in the public release log:
				// installed on the same acknowledgement, listed the same way.
				// 'sandboxed' is a plugin of that kind that our key did not
				// sign: someone else's code on the box, so listed too. No
				// theme carries it.
				foreach (array('unsigned', 'unlogged', 'sandboxed', AbstractExtensionManager::TRUST_FOUND) as $trust) {
					foreach (new MultiPlugin(['plg_trust' => $trust]) as $p) {
						if (!is_dir(PathHelper::getAbsolutePath('plugins/' . $p->get('plg_name')))) { continue; }
						$unsigned['plugins'][] = (string)$p->get('plg_name');
					}
					if ($trust === 'sandboxed') { continue; }
					foreach (new MultiTheme(['thm_trust' => $trust]) as $t) {
						if ($t->is_style() || !is_dir(PathHelper::getAbsolutePath('theme/' . $t->get('thm_name')))) { continue; }
						$unsigned['themes'][] = (string)$t->get('thm_name');
					}
				}
			} catch (\Throwable $e) {
				return ['key' => $key, 'label' => $label, 'state' => 'unknown',
					'reason' => 'Could not read the plugin and theme registry: ' . $e->getMessage()];
			}
		}
		$plugins = array_values(array_filter(array_map('strval', $unsigned['plugins'] ?? [])));
		$themes  = array_values(array_filter(array_map('strval', $unsigned['themes'] ?? [])));
		if ($plugins === [] && $themes === []) {
			return ['key' => $key, 'label' => $label, 'state' => 'verified', 'reason' => ''];
		}
		$parts = [];
		if ($plugins !== []) {
			$parts[] = count($plugins) . ' unsigned plugin' . (count($plugins) === 1 ? '' : 's') . ' (' . implode(', ', $plugins) . ')';
		}
		if ($themes !== []) {
			$parts[] = count($themes) . ' unsigned theme' . (count($themes) === 1 ? '' : 's') . ' (' . implode(', ', $themes) . ')';
		}
		return ['key' => $key, 'label' => $label, 'state' => 'unmet',
			'reason' => 'Not built by Joinery (installed on a superadmin\'s acknowledgement of the warning, or found in the site\'s files): '
				. implode('; ', $parts) . '. Each has access to everything on this site, including all mail. '
				. 'Their host installers are never run as root. Uninstall any you did not mean to keep.'];
	}

	/**
	 * Root installs code only after PackageSignature has matched the archive
	 * against the keys in config/release_verify_keys. With no key file every
	 * install and every upgrade is refused for want of a key, which is safe
	 * and useless; the host converger writes the file from the agent bundle
	 * on every tick, so its absence means the converger has not run since
	 * this release arrived, or the tree ships no bundle to read it from.
	 *
	 * @param string|null $keys_file Injected for tests; the node's own otherwise.
	 */
	public static function checkReleaseVerifyKeys(?string $keys_file = null): array {
		$key = 'release_verify_keys';
		$label = 'Root holds the release key it verifies packages against';
		$keys_file = $keys_file ?? PackageSignature::keysPath();
		$count = count(PackageSignature::readKeys($keys_file));
		if ($count > 0) {
			return ['key' => $key, 'label' => $label, 'state' => 'verified', 'reason' => ''];
		}
		return ['key' => $key, 'label' => $label, 'state' => 'unmet',
			'reason' => 'There is no usable key in ' . PackageSignature::KEYS_FILE . ', so every plugin, theme and '
				. 'core upgrade is refused as unverifiable until there is one. The host converger writes it from '
				. 'the agent bundle in the tree on its next run: ' . HostConvergerNotice::installCommand()
				. ' A box whose tree ships no bundle takes the key from its upgrade source at install '
				. '(install.sh, ?serve-verify-key=1).'];
	}

	/**
	 * A self-hosted box has no management node watching its certificate, so
	 * it reads certbot's own records — through the summary the host converger
	 * writes, since /etc/letsencrypt is root's — and says when renewal has
	 * stopped, before the site dies of it. CertificateNotice::forState() is
	 * the one verdict; this row is that verdict in the health panel's shape.
	 *
	 * @param array|null $facts     Injected for tests; CertificateNotice::facts() otherwise.
	 * @param int|null   $now       Injected for tests.
	 * @param string|null $site_name Injected for tests; CertificateNotice::siteName() otherwise.
	 */
	public static function checkCertificates(?array $facts = null, ?int $now = null, ?string $site_name = null): array {
		$key = 'certificates';
		$label = 'The TLS certificate renews on schedule';
		$facts = $facts ?? CertificateNotice::facts();
		$now = $now ?? time();
		$site_name = $site_name ?? CertificateNotice::siteName();
		$verdict = CertificateNotice::forState($facts, $now, $site_name);
		$state = $verdict['state'] === 'met' ? 'verified' : ($verdict['state'] === 'advice' ? 'unmet' : $verdict['state']);
		$reason = $verdict['state'] === 'met' ? '' : trim($verdict['lead'] . ' ' . $verdict['body']
			. ($verdict['command'] !== '' ? ' ' . $verdict['command'] : ''));
		return ['key' => $key, 'label' => $label, 'state' => $state, 'reason' => $reason];
	}

	/**
	 * The root half of an upgrade (PHP extensions, the host installers) is done
	 * by a root timer on a self-hosted box, a job on a managed node, and the
	 * container start in Docker. Where a timer is installed, it must be
	 * running: a box whose code moves on while its host does not is one whose
	 * jail launcher, agent artifact and plugin services are silently stale.
	 *
	 * @param array|null $facts Injected for tests; HostConvergerNotice::facts() otherwise.
	 * @param int|null   $now   Injected for tests.
	 */
	public static function checkHostConverger(?array $facts = null, ?int $now = null): array {
		$key = 'host_converger';
		$label = 'The host converger follows upgrades (runs within a day)';
		$facts = $facts ?? HostConvergerNotice::facts();
		$now = $now ?? time();
		if (!$facts['installed']) {
			return ['key' => $key, 'label' => $label, 'state' => 'unknown',
				'reason' => 'No host converger is installed on this machine. A container converges at every start and a managed node through its upgrade job; a bare-metal box upgraded from the browser needs one: ' . HostConvergerNotice::installCommand()];
		}
		$run = HostConvergerNotice::runState($facts, $now);
		if ($run === 'starting') {
			return ['key' => $key, 'label' => $label, 'state' => 'unknown',
				'reason' => 'The host converger was installed minutes ago and has not had its first run yet; it runs within a minute.'];
		}
		if ($run === 'never') {
			return ['key' => $key, 'label' => $label, 'state' => 'unmet',
				'reason' => 'The host converger is installed and has never run. On the host: ' . HostConvergerNotice::installCommand()];
		}
		if ($run === 'stale') {
			return ['key' => $key, 'label' => $label, 'state' => 'unmet',
				'reason' => 'The host converger last ran ' . gmdate('Y-m-d H:i', $facts['last_run']) . ' UTC, over a day ago. On the host: ' . HostConvergerNotice::installCommand()];
		}
		if (HostConvergerNotice::permissionsFailing($facts['permissions_failed_since'] ?? null, $now)) {
			return ['key' => $key, 'label' => $label, 'state' => 'unmet',
				'reason' => HostConvergerNotice::permissionsFailedAdvice((int)$facts['permissions_failed_since'])];
		}
		if ($facts['outcome'] === 'installer-failed' || $facts['outcome'] === 'installer-refused') {
			return ['key' => $key, 'label' => $label, 'state' => 'unmet',
				'reason' => 'The host converger ran, but an installer did not. '
					. HostConvergerNotice::failedRunAdvice($facts['outcome'],
						$facts['failed_plugins'] ?? array())];
		}
		// The converger is also what carries out root requests, so a queue that
		// is not moving is the same fact as a converger that is not running,
		// seen from the other side: the timer may tick while every request it
		// picks up fails, and an upgrade nobody notices did not happen is worse
		// than one that visibly failed (specs/implemented/read_only_tree.md).
		$oldest = $facts['oldest_request_age'] ?? RootRequest::oldest_pending_age();
		if ($oldest !== null && $oldest >= RootRequest::STALE_AFTER) {
			return ['key' => $key, 'label' => $label, 'state' => 'unmet',
				'reason' => 'A root request has been queued for ' . (int)round($oldest / 3600)
					. ' hours without being carried out. The host converger is installed and running, '
					. 'so the requests themselves are failing; see ' . RootState::requestLogDir() . '/ on the host.'];
		}
		return ['key' => $key, 'label' => $label, 'state' => 'verified', 'reason' => ''];
	}

	/**
	 * Attachments, deliverability reports, received HTML and the AI's fetched
	 * pages are parsed by C libraries, and a parser bug runs code as whoever
	 * called it. With the launcher installed that is a user which holds no
	 * key, no config and no database; without it, it is the web user, in the
	 * same process family as every open vault window.
	 *
	 * A launcher that is installed and refuses every run is the other failure:
	 * nothing is parsed at all, so image sizes, the file-type check, document
	 * text and PDFs fail on every upload while pages load.
	 *
	 * @param bool|null  $installed Injected for tests; DocumentText::jailAvailable() otherwise.
	 * @param array|null $runs      Injected for tests; DocumentText::jailRuns() otherwise.
	 */
	public static function checkParserJail(?bool $installed = null, ?array $runs = null): array {
		$key = 'parser_jail';
		$label = "Strangers' bytes are parsed by the jail user, never the web user";
		$installed = $installed ?? DocumentText::jailAvailable();
		if ($installed) {
			$runs = $runs ?? DocumentText::jailRuns();
			if (empty($runs['ok'])) {
				$why = (string)($runs['reason'] ?? '');
				return ['key' => $key, 'label' => $label, 'state' => 'unmet',
					'reason' => 'The parser jail is installed and cannot run here (' . ($why !== '' ? $why : 'no reason given')
						. '), so uploaded files are saved and never processed: no image sizes, no file-type check, '
						. 'no document text, no PDF. ' . DocumentText::jailRefusalAdvice($why)];
			}
			return ['key' => $key, 'label' => $label, 'state' => 'verified', 'reason' => ''];
		}
		return ['key' => $key, 'label' => $label, 'state' => 'unmet',
			'reason' => 'The parser jail launcher is not installed at ' . DocumentText::JAIL_LAUNCHER
				. ', so attachments, reports and fetched pages are parsed as the web user on this node. '
				. 'On the host: ' . self::parserJailInstallCommand()];
	}

	/**
	 * The unseal daemon (specs/unseal_daemon.md): installed by root, answering
	 * on its socket, running the current release's build (not the previous one
	 * its launcher falls back to after four starts with no run lasting five minutes), not held by
	 * a security case, and with its memory locked.
	 *
	 * @param array|null $facts Injected for tests; UnsealDaemon::facts() otherwise.
	 */
	public static function checkUnsealDaemon(?array $facts = null): array {
		$key = 'unseal_daemon';
		$label = 'The unseal daemon is installed and answering';
		$facts = $facts ?? UnsealDaemon::facts();
		$unmet = function (string $why) use ($key, $label) {
			return ['key' => $key, 'label' => $label, 'state' => 'unmet', 'reason' => $why];
		};
		$refused = empty($facts['installed']) ? ($facts['refused'] ?? null) : null;
		$detail = trim((string)($facts['refused_detail'] ?? ''));
		$pool = ' An open vault window\'s key is held in the PHP pool.';
		if ($refused === 'disk_swap') {
			return $unmet('The unseal daemon is not installed: this site container cannot lock memory, and this server\'s '
				. 'swap can reach a disk' . ($detail !== '' ? ' (' . $detail . ')' : '') . ', so the daemon could not keep keys '
				. 'off it.' . $pool . ' Where swap is compressed memory with no backing device (the installer\'s zram) or '
				. 'encrypted, the daemon serves without locked memory; it installs at the next upgrade once swap is.');
		}
		if ($refused === 'check_failed') {
			return $unmet('The unseal daemon is not installed: this site container cannot lock memory, and the check of '
				. 'whether this server\'s swap can reach a disk did not answer' . ($detail !== '' ? ' (' . $detail . ')' : '')
				. '.' . $pool . ' The installer asks again at the next upgrade.');
		}
		if ($refused === 'memlock') {
			return $unmet('The unseal daemon is not installed: an earlier installer refused every site container that '
				. 'cannot lock memory.' . $pool . ' This release serves without locked memory where swap never reaches a '
				. 'disk; the installer judges this server\'s swap at the next upgrade.');
		}
		if (empty($facts['installed'])) {
			return $unmet('The unseal daemon is not installed on this node, so an open vault window\'s key is held '
				. 'in the PHP pool. The host converger installs it at its next run; by hand, on the host: '
				. UnsealDaemon::installCommand());
		}
		if (!empty($facts['installed']) && is_string($facts['swap_refused'] ?? null)) {
			$why = trim($facts['swap_refused']);
			return $unmet('The unseal daemon is stopped: this site container cannot lock memory, and this server\'s swap '
				. 'can reach a disk' . ($why !== '' ? ' (' . $why . ')' : '') . ', so it does not start until swap is '
				. 'compressed memory with no backing device or encrypted. New vault windows are held in the PHP pool.');
		}
		if (empty($facts['asked'])) {
			// Only the pool user may ask it; a check run from a shell reads the process table.
			if (!empty($facts['running'])) {
				return ['key' => $key, 'label' => $label, 'state' => 'unknown',
					'reason' => 'The unseal daemon is running; only the web server\'s user can ask it for its status, '
						. 'so a check run from a shell cannot say more. The site\'s own health page asks it.'];
			}
			return $unmet('The unseal daemon is installed but not running. Its supervisor restarts it within seconds; '
				. 'if this persists, see the daemon\'s journal or /var/log/joinery-unseal-' . UnsealDaemon::key() . '.log.');
		}
		if (empty($facts['answering'])) {
			$since = $facts['down_since'] ?? null;
			$pool = (is_int($since) && time() - $since >= VaultUnlock::POOL_RUNG_SECONDS)
				? ' It has not answered since ' . gmdate('Y-m-d H:i', $since) . ' UTC, so new vault windows on this site '
					. 'are held in the PHP pool until it does.'
				: '';
			return $unmet('The unseal daemon is installed but did not answer on ' . (string)($facts['socket'] ?? '?')
				. ' (' . (string)($facts['error'] ?? 'no answer') . '). Its supervisor restarts it within seconds; '
				. 'if this persists, see the daemon\'s journal or /var/log/joinery-unseal-' . UnsealDaemon::key() . '.log.' . $pool);
		}
		if (!empty($facts['held'])) {
			return $unmet('The unseal daemon is held by a security case: no Private vault opens on this node until '
				. 'root lifts the hold.');
		}
		if (($facts['binary'] ?? 'current') === 'previous') {
			return $unmet('The unseal daemon is running the previous build: this release\'s build did not stay up '
				. '(four starts with no run lasting five minutes). The next release with a working build moves it back.');
		}
		if (empty($facts['memory_locked']) && empty($facts['swap_ram_only'])) {
			return $unmet('The unseal daemon is running without locked memory, so its keys could reach swap.');
		}
		$crashes = (int)($facts['crashes_hour'] ?? 0);
		return ['key' => $key, 'label' => $label, 'state' => 'verified',
			'reason' => 'Version ' . (string)($facts['daemon'] ?? '?')
				. (empty($facts['memory_locked']) ? '; memory not locked (this site container cannot), serving because '
					. 'swap never reaches a disk, which it checks every second' : '')
				. ($crashes > 0 ? '; ' . $crashes . ' crash' . ($crashes === 1 ? '' : 'es') . ' in the last hour' : '')];
	}

	/** The one command that installs the jail on this machine. */
	public static function parserJailInstallCommand(): string {
		return 'sudo bash ' . PathHelper::getSiteRoot() . '/maintenance_scripts/install_tools/install_parser_jail.sh';
	}

	/**
	 * apc.mmap_file_mask must be empty - APCu's shared memory segment is then
	 * anonymous (POSIX shm), never a file-backed mmap that someone with disk
	 * access could read or edit. APCu holds only the class map (ClassAutoloader);
	 * every window entry is in the RAM store, checked by checkRamStore().
	 */
	public static function checkApcuAnonymous(): array {
		$key = 'apcu_anonymous_shm';
		$label = 'APCu uses anonymous shared memory (apc.mmap_file_mask unset)';
		if (!extension_loaded('apcu')) {
			return ['key' => $key, 'label' => $label, 'state' => 'unknown', 'reason' => 'ext-apcu is not loaded.'];
		}
		$mask = ini_get('apc.mmap_file_mask');
		if ($mask === '' || $mask === false) {
			return ['key' => $key, 'label' => $label, 'state' => 'verified', 'reason' => ''];
		}
		return ['key' => $key, 'label' => $label, 'state' => 'unmet',
			'reason' => 'apc.mmap_file_mask is set to "' . $mask . '" - APCu is backed by a file on disk, not anonymous memory.'];
	}

	/**
	 * The RAM store (includes/RamStore.php) holds what a window needs between
	 * requests. Its directory must be on tmpfs, a real directory owned by the
	 * web user, and mode 0700; otherwise the store refuses and no window can
	 * open. A web request checks its own directory. The CLI runs as someone
	 * else, so it checks every user's directory this site has, each against
	 * the uid its name claims (another account that made the web user's
	 * directory first is caught), and creates none; with none yet, the
	 * filesystem alone is judged.
	 *
	 * Windows end at a PHP-FPM reload because the store names their directory
	 * after the master's OPcache segment; with OPcache off or
	 * opcache.restrict_api set (read from php-fpm -i in the CLI), or a web
	 * server that is not PHP-FPM, that promise is gone and the row says so.
	 *
	 * @param array|null $status Injected for tests: RamStore::status()'s shape.
	 * @param string|false|null $lifetime Injected for tests: the lifetime problem, false for none.
	 */
	public static function checkRamStore(?array $status = null, $lifetime = null): array {
		$key = 'ram_store';
		$label = 'The RAM store is on tmpfs and private to the web user';
		if ($status === null) {
			$status = PHP_SAPI === 'cli' ? self::ramStoreCliStatus() : RamStore::status();
		}
		if ($lifetime === null) {
			$lifetime = PHP_SAPI === 'cli' ? self::parseFpmOpcache(self::fpmInfoLines() ?: []) : RamStore::lifetimeProblem();
		}
		if (!empty($status['ok']) && is_string($lifetime) && $lifetime !== '') {
			return ['key' => $key, 'label' => $label, 'state' => 'unmet',
				'reason' => 'The store works, but ' . $lifetime . '. Turn OPcache on for PHP-FPM and leave opcache.restrict_api empty.'];
		}
		if (!empty($status['ok'])) {
			return ['key' => $key, 'label' => $label, 'state' => 'verified', 'reason' => ''];
		}
		return ['key' => $key, 'label' => $label, 'state' => 'unmet',
			'reason' => 'The store refuses ' . ($status['dir'] ?? 'its directory') . ': ' . ($status['reason'] ?? 'unknown reason')
				. '. No vault window can open until it is fixed. If another account made the directory, remove it; '
				. 'if /dev/shm is not tmpfs, mount it as tmpfs.'];
	}

	/**
	 * From php-fpm -i lines: why a reload would not end windows (OPcache off,
	 * or opcache.restrict_api set, for PHP-FPM), or false when it would or the
	 * lines say nothing.
	 */
	public static function parseFpmOpcache(array $lines) {
		foreach ($lines as $line) {
			if (preg_match('/^opcache\.enable\s*=>\s*(\S+)/', $line, $m) && strcasecmp($m[1], 'On') !== 0 && $m[1] !== '1') {
				return 'PHP-FPM runs with OPcache off: a reload does not end vault windows, only a restart does';
			}
			if (preg_match('/^opcache\.restrict_api\s*=>\s*(.*?)\s*=>/', $line, $m) && $m[1] !== '' && $m[1] !== 'no value') {
				return 'PHP-FPM sets opcache.restrict_api, so the store cannot read OPcache\'s start time: a reload does not end vault windows, only a restart does';
			}
		}
		return false;
	}

	/** RamStore::status()'s shape for the site's existing directories, read from the CLI. */
	private static function ramStoreCliStatus(): array {
		foreach (RamStore::siteDirectories() as $dir => $uid) {
			$reason = RamStore::checkDirectory($dir, $uid);
			if ($reason !== null) {
				return ['ok' => false, 'dir' => $dir, 'reason' => $reason];
			}
		}
		return RamStore::status(false);
	}

	/**
	 * A crash while the vault window is open must not write the unwrapped key
	 * anywhere. Two facts decide it. The worker's core-dump size limit
	 * (`ulimit -c`, which a forked child inherits from the running worker) is
	 * the whole story only when kernel.core_pattern names a file. When it is a
	 * pipe the kernel hands the core to the named handler regardless of the
	 * rlimit: Ubuntu's apport reads the whole core from stdin into its
	 * /var/crash report, so a box with apport enabled keeps cores whatever the
	 * limit says; systemd-coredump honours the limit, so there the rlimit
	 * check stands; any other handler is unknown territory.
	 *
	 * @param array|null $facts Injected facts for tests; see coredumpFacts().
	 */
	public static function checkCoredumpsDisabled(?array $facts = null): array {
		$key = 'coredumps_disabled';
		$label = 'PHP worker core dumps are disabled';
		$facts = $facts ?? self::coredumpFacts();
		$rlimit = $facts['rlimit'];
		$pattern = trim((string)($facts['core_pattern'] ?? ''));

		if ($pattern !== '' && $pattern[0] === '|') {
			$handler = trim(substr($pattern, 1));
			if (strpos($handler, 'apport') !== false) {
				if ($facts['apport_enabled'] === null) {
					return ['key' => $key, 'label' => $label, 'state' => 'unknown',
						'reason' => 'Cores are piped to apport and its state could not be read. Check /etc/default/apport and the apport unit on the host.'];
				}
				if ($facts['apport_enabled']) {
					return ['key' => $key, 'label' => $label, 'state' => 'unmet',
						'reason' => 'Cores are piped to apport, which keeps them in /var/crash whatever the rlimit says. On the host: sudo systemctl disable --now apport, and set enabled=0 in /etc/default/apport.'];
				}
				// apport is off: the pipe target discards, and the rlimit
				// governs the plain core file apport would otherwise also write.
			} elseif (strpos($handler, 'systemd-coredump') === false) {
				return ['key' => $key, 'label' => $label, 'state' => 'unknown',
					'reason' => 'Cores are piped to "' . $handler . '", which is not a handler this check knows. Confirm on the host that it discards them.'];
			}
		}

		if ($rlimit === null) {
			return ['key' => $key, 'label' => $label, 'state' => 'unknown', 'reason' => 'Could not read the worker core-dump limit (exec() is disabled or ulimit gave no answer).'];
		}
		if ($rlimit === '0') {
			return ['key' => $key, 'label' => $label, 'state' => 'verified', 'reason' => ''];
		}
		return ['key' => $key, 'label' => $label, 'state' => 'unmet',
			'reason' => 'Core dump size limit is "' . $rlimit . '", not 0 - set rlimit_core = 0 in the FPM pool.'];
	}

	/**
	 * The live facts checkCoredumpsDisabled() decides on.
	 *
	 * rlimit: the worker's `ulimit -c` as a string, null when unreadable.
	 * core_pattern: /proc/sys/kernel/core_pattern (not namespaced, so inside a
	 *   container this is the host's - which is the right thing to read).
	 * apport_enabled: true when /etc/default/apport says enabled=1 AND the
	 *   apport unit is active, false when either says off, null when neither
	 *   could be read. Only consulted when the pattern pipes to apport.
	 */
	public static function coredumpFacts(): array {
		$rlimit = null;
		if (function_exists('exec')) {
			$output = [];
			$status = null;
			@exec('ulimit -c 2>&1', $output, $status);
			$value = trim(implode('', $output));
			if ($value !== '') {
				$rlimit = $value;
			}
		}

		$pattern = @file_get_contents('/proc/sys/kernel/core_pattern');
		$pattern = is_string($pattern) ? trim($pattern) : '';

		$apport_enabled = null;
		if (strpos($pattern, 'apport') !== false) {
			$defaults = @file_get_contents('/etc/default/apport');
			if (is_string($defaults)) {
				$apport_enabled = (bool)preg_match('/^\s*enabled\s*=\s*1\s*$/m', $defaults);
			}
			if ($apport_enabled !== false && function_exists('exec')) {
				$output = [];
				$status = null;
				@exec('systemctl is-active apport 2>/dev/null', $output, $status);
				$state = trim(implode('', $output));
				if ($state !== '') {
					$apport_enabled = ($state === 'active') && ($apport_enabled ?? true);
				}
			}
		}

		return ['rlimit' => $rlimit, 'core_pattern' => $pattern, 'apport_enabled' => $apport_enabled];
	}

	/**
	 * An uncaught exception's trace must not carry its arguments into the
	 * error log: the secret key is a string argument on the VaultCrypto open
	 * methods, and with zend.exception_ignore_args off the log would hold its
	 * leading bytes. The ini is PHP_INI_ALL, so a test can flip it.
	 */
	public static function checkExceptionArgs(): array {
		$key = 'exception_args_ignored';
		$label = 'Exception traces omit their arguments (zend.exception_ignore_args = On)';
		$value = ini_get('zend.exception_ignore_args');
		if (filter_var($value, FILTER_VALIDATE_BOOLEAN)) {
			return ['key' => $key, 'label' => $label, 'state' => 'verified', 'reason' => ''];
		}
		return ['key' => $key, 'label' => $label, 'state' => 'unmet',
			'reason' => 'zend.exception_ignore_args is off - a logged exception carries the key bytes it was called with. Set zend.exception_ignore_args = On in php.ini.'];
	}

	/**
	 * Swap must be off, or every active swap device must be one whose pages
	 * never reach disk in the clear - an idle worker's pages holding the
	 * unwrapped key must not land on an unencrypted disk. Every device-mapper
	 * device states its type in /sys/block/dm-N/dm/uuid: CRYPT- is dm-crypt
	 * (verified), LVM- is a plain logical volume (unmet). zram is compressed
	 * RAM and reaches a disk only through its writeback feature, so it is
	 * verified when /sys/block/zramN/backing_dev reads none (or is absent: a
	 * kernel without writeback) and unmet when it names a device. The unseal
	 * daemon serves unlocked by this same rule (joinery_unseal/swap_linux.go).
	 *
	 * @param string $proc_swaps Path of /proc/swaps, or a fixture.
	 * @param string $sys_block  Path of /sys/block, or a fixture tree.
	 */
	public static function checkSwapSafe(string $proc_swaps = '/proc/swaps', string $sys_block = '/sys/block'): array {
		$key = 'swap_off_or_encrypted';
		$label = 'Swap is off, or every active swap device is encrypted';
		if (!is_readable($proc_swaps)) {
			return ['key' => $key, 'label' => $label, 'state' => 'unknown', 'reason' => '/proc/swaps is not readable on this host.'];
		}
		$lines = @file($proc_swaps, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
		if ($lines === false) {
			return ['key' => $key, 'label' => $label, 'state' => 'unknown', 'reason' => 'Could not read /proc/swaps.'];
		}
		$devices = array_slice($lines, 1); // first line is the column header
		if (empty($devices)) {
			return ['key' => $key, 'label' => $label, 'state' => 'verified', 'reason' => ''];
		}
		foreach ($devices as $line) {
			$cols = preg_split('/\s+/', trim($line));
			$path = str_replace('\\040', ' ', (string)($cols[0] ?? ''));
			if ($path === '') {
				continue;
			}
			// Judged as zram or device-mapper only as a block device the kernel
			// lists (Type partition) that sysfs has: a swap file, or a name
			// sysfs does not know, is a disk whatever it is called.
			if (($cols[1] ?? '') !== 'partition') {
				return ['key' => $key, 'label' => $label, 'state' => 'unmet',
					'reason' => 'Active swap "' . $path . '" is a file - its pages reach disk in the clear. The host converger (host_swap.sh) switches it off and zeroes it once compressed-memory swap is on and memory has room; to keep disk swap, encrypt it (dm-crypt).'];
			}
			$real = @realpath($path);
			$name = basename($real !== false ? $real : $path);
			if (!is_dir($sys_block . '/' . $name)) {
				if ($real !== false) {
					// In this /dev but not a whole device in sysfs: a partition
					// (sysfs lists those under their disk), a plain device.
					return ['key' => $key, 'label' => $label, 'state' => 'unmet',
						'reason' => 'Active swap device "' . $path . '" is a plain device - its pages reach disk in the clear. The host converger (host_swap.sh) switches it off and zeroes it once compressed-memory swap is on and memory has room; to keep disk swap, encrypt it (dm-crypt).'];
				}
				// Inside a container /proc/swaps lists the host's devices, which
				// its /dev does not have: /dev/mapper/cryptswap cannot be
				// resolved here. sysfs still names the dm-N behind it by its
				// dm/name; a device not found there cannot be judged from here,
				// which is unknown, not a plain device.
				$mapped = self::dmDeviceNamed($sys_block, basename($path));
				if ($mapped === null) {
					return ['key' => $key, 'label' => $label, 'state' => 'unknown',
						'reason' => 'Active swap device "' . $path . '" is not visible in sysfs from here (a container sees the host\'s swap); check it on the host.'];
				}
				$name = $mapped;
			}

			if (strpos($name, 'zram') === 0) {
				$backing_file = $sys_block . '/' . $name . '/backing_dev';
				if (!file_exists($backing_file)) {
					continue; // the device is in sysfs: a kernel without zram writeback cannot write one out
				}
				$backing = @file_get_contents($backing_file);
				if (!is_string($backing)) {
					return ['key' => $key, 'label' => $label, 'state' => 'unknown',
						'reason' => 'Active swap device "' . $path . '" is zram whose backing device could not be read from sysfs.'];
				}
				$backing = trim($backing);
				if ($backing === '' || $backing === 'none') {
					continue;
				}
				return ['key' => $key, 'label' => $label, 'state' => 'unmet',
					'reason' => 'Active swap device "' . $path . '" is zram writing idle pages back to ' . $backing
						. ' - those pages reach that disk in the clear.'];
			}
			if (strpos($name, 'dm-') === 0) {
				$uuid = @file_get_contents($sys_block . '/' . $name . '/dm/uuid');
				if (!is_string($uuid) || trim($uuid) === '') {
					return ['key' => $key, 'label' => $label, 'state' => 'unknown',
						'reason' => 'Active swap device "' . $path . '" is a device-mapper device whose type could not be read from sysfs.'];
				}
				$uuid = trim($uuid);
				if (strpos($uuid, 'CRYPT-') === 0) {
					continue;
				}
				$type = explode('-', $uuid)[0];
				return ['key' => $key, 'label' => $label, 'state' => 'unmet',
					'reason' => 'Active swap device "' . $path . '" is a ' . $type . ' mapping, not dm-crypt - its pages reach disk in the clear.'];
			}
			return ['key' => $key, 'label' => $label, 'state' => 'unmet',
				'reason' => 'Active swap device "' . $path . '" is a plain device - its pages reach disk in the clear. The host converger (host_swap.sh) switches it off and zeroes it once compressed-memory swap is on and memory has room; to keep disk swap, encrypt it (dm-crypt).'];
		}
		return ['key' => $key, 'label' => $label, 'state' => 'verified', 'reason' => ''];
	}

	/** The dm-N whose device-mapper name is $mapper_name, from sysfs, or null. */
	private static function dmDeviceNamed(string $sys_block, string $mapper_name): ?string {
		foreach (glob($sys_block . '/dm-*', GLOB_NOSORT) ?: array() as $dir) {
			$name = @file_get_contents($dir . '/dm/name');
			if (is_string($name) && trim($name) === $mapper_name) {
				return basename($dir);
			}
		}
		return null;
	}
}
?>
