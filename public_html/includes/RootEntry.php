<?php
/**
 * RootEntry - which PHP scripts root may run as root; every other one becomes the web user.
 *
 * A PHP process that loads the site runs the site's code: core's, and through
 * registries, signals and rows in the database, plugins' too. So such a
 * process is the web user unless its entry script is one of root's own
 * tools, listed in ROOT_TOOLS (specs/root_loads_no_plugin_class.md D1, D2).
 *
 * PathHelper asks twice, once the class loader is registered, in a
 * command-line process:
 *
 * check(), the report (D8). A script root started that is not on the list is
 * noted, one line per script, in root's own directory for the site
 * (RootState). It fails open: every failure is swallowed, here and at the
 * call, and a busy file is not waited for. A note is never why a tool fails.
 *
 * act(), the rule (D1). The same script then becomes the web user, in this
 * process, before anything else of the site loads, with a clean environment,
 * and carries on. It fails closed: where the switch cannot be made the
 * process stops with exit EXIT_STILL_ROOT. It never carries on as root. A
 * root process with no entry script (php -r) that loads the site is moved
 * the same way, and nothing can list it; its note names what started it.
 *
 * A listed tool stays root and resolves core's classes alone (D2): no
 * plugin's class, no theme's copy of a core class, no plugin's library. A
 * plugin class it names is then a missing class, which is loud, and a
 * class_exists() probe for one answers no. The step of a root tool that
 * needs a plugin's code is a child it starts as the web user
 * (DeploymentHelper::asWebUser()). The exception is PLUGIN_PAIRS (D5): a
 * listed tool that is a plugin's own file resolves that one plugin's classes
 * too, while the plugin is active.
 *
 * The note goes to root's directory, never the site's logs/: that folder is
 * the web user's, and a file root appends to there could be swapped for a
 * link. Where root has no directory for the site (a scratch site, a box no
 * converger has run on) nothing is written.
 *
 * @version 1.7 - ROOT_TOOLS takes restored_packages.php: a restore's judge of the packages in a backup
 * @version 1.6 - the note of a run with no script names what started it (startedBy()): the parent's program
 *                and its script file, never another argument
 * @version 1.5 - a listed tool loads core's classes alone (ClassAutoloader::restrictToCore()), and the
 *                three that are the server manager's own files load that one plugin beside core (PLUGIN_PAIRS)
 * @version 1.4 - ACTS is true: the rule acts
 * @version 1.3 - ROOT_TOOLS takes verify_backup.php (verify_backup.sh reads root's chain folder and key);
 *                PathHelper calls act() where ACTS says so
 * @version 1.2 - act(): the rule itself, built and switched off (ACTS). An unlisted script root started
 *                becomes the web user in the same process, or stops; never carries on as root.
 *                ROOT_TOOLS takes create_install_sql.php, which a publish starts
 * @version 1.1 - ROOT_TOOLS takes the four tools the fleet's notes named that are root's own: the test
 *                runner, composer_prune.php, verify_package.php, and the package fix runner. A script
 *                under a tests/ folder is noted by its own path: grouped as tests/*, one old line hid
 *                every later one
 * @version 1.0
 */
final class RootEntry {

	/**
	 * Root's own tools, by path under the site root. A listed tool stays root.
	 * Each is here because it writes what only root may (the code tree,
	 * vendor/, root's key files, a build root) or decides what root runs next.
	 * verify_backup.php is the operator's check of a backup chain, started by
	 * verify_backup.sh: the chain's folder and its key file are root's on
	 * purpose, and the other choice would hand the machine's backup key to
	 * the web user. create_install_sql.php is the publish's own child: it writes the
	 * install's SQL into the tree a release is built from, on a box that
	 * publishes. The last three are the server manager's own files and load
	 * it as root (PLUGIN_PAIRS).
	 */
	const ROOT_TOOLS = array(
		'public_html/utils/upgrade.php',
		'public_html/utils/root_request.php',
		'public_html/utils/verify_release.php',
		'public_html/utils/install_extension.php',
		'public_html/utils/install_dns_credential.php',
		'public_html/utils/install_backup_target.php',
		'public_html/utils/composer_install_if_needed.php',
		// The upgrade's last step: swaps vendor/ in the root-owned tree.
		'public_html/utils/composer_prune.php',
		// Root acts on its verdict (a host installer, a package fix, a
		// restore), so the verdict is worked out by a process the web user
		// cannot touch. As root it also writes the node's trusted key files.
		'public_html/utils/verify_package.php',
		'public_html/utils/verify_backup.php',
		// A restore's judge of the plugins and themes in a backup: the unpacked
		// backup is root's, and so is the tree a copy steps out of.
		'public_html/utils/restored_packages.php',
		// Starts each suite as the web user, and a needs: [root] suite as root.
		'public_html/tests/run.php',
		'public_html/utils/create_install_sql.php',
		'maintenance_scripts/sysadmin_tools/install_bundle.php',
		'maintenance_scripts/sysadmin_tools/mail_log_summary.php',
		'public_html/plugins/server_manager/includes/publish_upgrade.php',
		'public_html/plugins/server_manager/utils/write_commit_map.php',
		'public_html/plugins/server_manager/includes/package_fix_auto.php',
	);

	/**
	 * The listed tools that are a plugin's own file, and the one plugin each
	 * loads beside core as root while that plugin is active (D5): the two publishing tools, on a box that
	 * publishes, and the package fix runner, on a box that issues or mirrors
	 * the fix channel. The runner is here as what it is today; whether it is
	 * split so that root only builds and writes the one file is the owner's
	 * to decide (spec Q6). Every other listed tool loads core alone.
	 */
	const PLUGIN_PAIRS = array(
		'public_html/plugins/server_manager/includes/publish_upgrade.php' => 'server_manager',
		'public_html/plugins/server_manager/utils/write_commit_map.php' => 'server_manager',
		'public_html/plugins/server_manager/includes/package_fix_auto.php' => 'server_manager',
	);

	/**
	 * Whether the rule acts. True: an unlisted script root starts is noted
	 * and then becomes the web user. False would leave it noted and nothing
	 * more. The switch is this line in core, never a setting: a setting is
	 * the web user's to write. PathHelper's one call of act() is the one
	 * place that reads it; act() itself never tests it.
	 */
	const ACTS = true;

	/** What a process that could not leave root exits with. */
	const EXIT_STILL_ROOT = 70;

	/** The environment an unlisted script carries on with; HOME is added from the account. */
	const WEB_USER_ENV = array(
		'PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin',
		'LANG' => 'C.UTF-8',
	);

	/** Where the agent keeps the signed copy of a script it runs in place of an edited one, mirroring the tree. */
	const SIGNED_COPIES = '/var/lib/joinery-agent/signed-copies';

	/** The file of notes, in root's directory for the site. */
	const NOTES_FILE = 'unlisted_root_scripts.log';

	/** No more notes than this: the file is an inventory, not a log. */
	const MAX_NOTES = 300;

	/**
	 * Of those, at most this many for scripts outside the site, which are
	 * named by full path: something that writes a script under a new name
	 * each run must not use up the room for the tree's own.
	 */
	const MAX_OUTSIDE_NOTES = 50;

	/**
	 * Note this process's entry script when root started it and it is not one
	 * of root's tools. Fails open on purpose: this is the report. The rule,
	 * when it acts, is a method of its own with the opposite failure rule.
	 */
	public static function check(): void {
		try {
			if (PHP_SAPI !== 'cli' || !function_exists('posix_geteuid') || posix_geteuid() !== 0) {
				return;
			}
			$script = self::entryScript();
			$site_root = PathHelper::getSiteRoot();
			if (self::listed($script, $site_root)) {
				return;
			}
			$dir = RootState::dir();
			// Root's directory, as root made it: nobody else can put a link
			// under the file's name between the look and the write.
			if ($dir === null || @fileowner($dir) !== 0 || (((int)@fileperms($dir)) & 0022) !== 0) {
				return;
			}
			$label = self::label($script, $site_root);
			if ($label === '(no entry script)') {
				// Nothing else says what the run was: name what started it.
				$by = self::startedBy();
				$label = $by === '' ? $label : '(no entry script, started by ' . $by . ')';
			}
			self::note($label, $dir);
		} catch (Throwable $e) {
			// A report must never be why a tool failed.
		}
	}

	/**
	 * The rule (D1): a command-line process root started whose entry script
	 * is not one of root's tools becomes the web user, here, before anything
	 * else of the site loads, and carries on. A process that sets its user
	 * from root cannot get root back.
	 *
	 * The opposite failure rule to check(): where the switch cannot be made
	 * (no posix functions, no such account, a call that fails, an id that did
	 * not change) the process stops with a message. It never carries on as
	 * root.
	 *
	 * Root's environment is replaced by WEB_USER_ENV: it can carry keys the
	 * web user has no business reading. The working directory is kept when
	 * the web user can open it, so a relative argument still names the same
	 * file, and becomes the account's home when it cannot.
	 *
	 * A listed tool stays root and from here on resolves core's classes
	 * alone, with the one plugin PLUGIN_PAIRS names for it.
	 *
	 * Only the command line is covered: another way to run PHP by hand as
	 * root (php-cgi, phpdbg) returns at the first line.
	 */
	public static function act(): void {
		if (PHP_SAPI !== 'cli') {
			return;
		}
		// Root is the real or the effective user being 0: a process that
		// only lowered its effective user can take root back. Without the
		// posix functions /proc says who this process is; where neither can
		// say, it is treated as root.
		if (function_exists('posix_geteuid') && function_exists('posix_getuid')) {
			$root = (posix_geteuid() === 0 || posix_getuid() === 0);
		} else {
			$owner = @fileowner('/proc/self');
			$root = ($owner === false || $owner === 0);
		}
		if (!$root) {
			return;
		}
		$script = self::entryScript();
		$site_root = PathHelper::getSiteRoot();
		if (self::listed($script, $site_root)) {
			ClassAutoloader::restrictToCore(self::pairedPlugin($script, $site_root));
			return;
		}
		$name = DeploymentHelper::WEB_USER;
		foreach (array('posix_getpwnam', 'posix_setgid', 'posix_initgroups', 'posix_setuid', 'posix_geteuid', 'posix_getuid', 'posix_getegid', 'posix_getgid') as $function) {
			if (!function_exists($function)) {
				self::stop("PHP's posix functions are not here to become " . $name . ' with');
			}
		}
		$account = posix_getpwnam($name);
		if ($account === false || (int)$account['uid'] === 0 || (int)$account['gid'] === 0) {
			self::stop("there is no '" . $name . "' account to become");
		}
		$uid = (int)$account['uid'];
		$gid = (int)$account['gid'];
		self::replaceEnvironment(self::WEB_USER_ENV + array('HOME' => (string)$account['dir']));
		if (!posix_setgid($gid) || !posix_initgroups($name, $gid) || !posix_setuid($uid)) {
			self::stop('the switch to ' . $name . ' failed');
		}
		if (posix_geteuid() !== $uid || posix_getuid() !== $uid || posix_getegid() !== $gid || posix_getgid() !== $gid || @posix_setuid(0) || @posix_setgid(0)) {
			self::stop('the switch to ' . $name . ' did not take');
		}
		// The path, not the handle: a process keeps a working directory
		// whose parents it could never have walked.
		$cwd = getcwd();
		if (($cwd === false || @opendir($cwd) === false) && !@chdir((string)$account['dir'])) {
			@chdir('/');
		}
	}

	/**
	 * Make this process's environment exactly $env: every variable it has is
	 * removed, from the process and from PHP's own copies, then $env is set.
	 */
	public static function replaceEnvironment(array $env): void {
		foreach (array_keys((array)getenv()) as $key) {
			putenv((string)$key);
			unset($_ENV[$key]);
			// PHP's own entries stay, whatever a variable was named.
			if (!in_array($key, array('argv', 'argc', 'SCRIPT_FILENAME', 'SCRIPT_NAME', 'PHP_SELF', 'PATH_TRANSLATED', 'DOCUMENT_ROOT', 'REQUEST_TIME', 'REQUEST_TIME_FLOAT'), true)) {
				unset($_SERVER[$key]);
			}
		}
		foreach ($env as $key => $value) {
			putenv($key . '=' . $value);
			$_ENV[$key] = $value;
			$_SERVER[$key] = $value;
		}
	}

	/** Stop a process that is root, is not root's tool, and could not stop being root. */
	private static function stop(string $why): void {
		$label = self::label(self::entryScript(), PathHelper::getSiteRoot());
		fwrite(STDERR, 'Not run: ' . $label . " was started as root and is not one of root's tools, and " . $why . ". It is not run as root.\n");
		exit(self::EXIT_STILL_ROOT);
	}

	/**
	 * The file PHP itself opened to start this process, or '' when there is
	 * none (php -r, standard input). The absolute path PHP used, not the path
	 * as typed: a tool started by a relative path may have changed directory
	 * since.
	 */
	public static function entryScript(): string {
		if ((string)($_SERVER['SCRIPT_FILENAME'] ?? '') === '') {
			return '';
		}
		return (string)(get_included_files()[0] ?? '');
	}

	/**
	 * Whether an entry script is one of root's own tools: its real path is a
	 * ROOT_TOOLS path under this site's root, or under the agent's signed
	 * copies, which mirror the tree.
	 */
	public static function listed(string $script, string $site_root): bool {
		$relative = self::relative($script, $site_root);
		return $relative !== null && in_array($relative, self::ROOT_TOOLS, true);
	}

	/** The plugin a listed entry script loads beside core as root (PLUGIN_PAIRS), or null for core alone. */
	public static function pairedPlugin(string $script, string $site_root): ?string {
		$relative = self::relative($script, $site_root);
		return $relative === null ? null : (self::PLUGIN_PAIRS[$relative] ?? null);
	}

	/**
	 * The name a note gives an entry script. A script under the site root, or
	 * the agent's signed copy of one, is named by its path under the site
	 * root; anything else by its full
	 * path; a process with no script file as '(no entry script)'.
	 */
	public static function label(string $script, string $site_root): string {
		$real = $script !== '' ? realpath($script) : false;
		if ($real === false || !is_file($real)) {
			return '(no entry script)';
		}
		$relative = self::relative($script, $site_root);
		if ($relative === null) {
			return self::clean($real);
		}
		return self::clean($relative);
	}

	/**
	 * What started a process, for the note of a run with no script: the
	 * parent's program name and, where its first argument is a file, that
	 * file. Never another argument: a command line can hold a secret, and a
	 * management node reads this note. '' where the parent cannot be read.
	 */
	public static function startedBy(?int $ppid = null): string {
		$ppid = $ppid ?? (function_exists('posix_getppid') ? posix_getppid() : 0);
		$raw = $ppid > 0 ? @file_get_contents('/proc/' . $ppid . '/cmdline') : false;
		if (!is_string($raw) || trim($raw, "\0") === '') {
			return '';
		}
		$argv = explode("\0", rtrim($raw, "\0"));
		$by = basename($argv[0]);
		$first = $argv[1] ?? '';
		if ($first !== '' && $first[0] !== '-') {
			if ($first[0] !== '/') {
				$cwd = @readlink('/proc/' . $ppid . '/cwd');
				$first = is_string($cwd) ? $cwd . '/' . $first : '';
			}
			$real = $first !== '' ? realpath($first) : false;
			if ($real !== false && is_file($real)) {
				$by .= ' ' . $real;
			}
		}
		return self::clean($by);
	}

	/** A script's path under the site root or under the signed copies, or null when it is under neither. */
	private static function relative(string $script, string $site_root): ?string {
		$real = $script !== '' ? realpath($script) : false;
		if ($real === false || !is_file($real)) {
			return null;
		}
		$root = realpath($site_root);
		foreach (array($root === false ? null : $root, self::SIGNED_COPIES) as $base) {
			if ($base !== null && strncmp($real, $base . '/', strlen($base) + 1) === 0) {
				return substr($real, strlen($base) + 1);
			}
		}
		return null;
	}

	/**
	 * Add one line for $label to the notes in $dir unless it is there already.
	 * Returns whether a line was written.
	 */
	public static function note(string $label, string $dir): bool {
		$file = rtrim($dir, '/') . '/' . self::NOTES_FILE;
		if (!is_dir($dir) || is_link($file)) {
			return false;
		}
		$handle = @fopen($file, 'c+');
		if ($handle === false) {
			return false;
		}
		$wrote = false;
		try {
			// Never waits: a busy file is noted by the next run.
			if (!flock($handle, LOCK_EX | LOCK_NB)) {
				return false;
			}
			$lines = 0;
			$outside = 0;
			while (($line = fgets($handle)) !== false) {
				$lines++;
				$parts = explode("\t", rtrim($line, "\n"), 2);
				if (($parts[1] ?? null) === $label) {
					return false;
				}
				if ((($parts[1] ?? '')[0] ?? '') === '/') {
					$outside++;
				}
			}
			if ($lines >= self::MAX_NOTES || ($label[0] === '/' && $outside >= self::MAX_OUTSIDE_NOTES)) {
				return false;
			}
			fseek($handle, 0, SEEK_END);
			$wrote = fwrite($handle, gmdate('Y-m-d H:i:s') . "\t" . $label . "\n") !== false;
			fflush($handle);
		} finally {
			flock($handle, LOCK_UN);
			fclose($handle);
		}
		// Root's directory is read by the site through its group.
		@chmod($file, 0640);
		$group = @filegroup($dir);
		if ($group !== false) {
			@chgrp($file, $group);
		}
		return $wrote;
	}

	/**
	 * The scripts noted so far for this site, oldest first, as
	 * [['time' => 'Y-m-d H:i:s', 'script' => label], ...]. Empty when root has
	 * no directory here or has noted nothing.
	 */
	public static function noted(?string $dir = null): array {
		$dir = $dir ?? RootState::dir();
		$file = $dir === null ? null : rtrim($dir, '/') . '/' . self::NOTES_FILE;
		if ($file === null || !is_file($file) || is_link($file)) {
			return array();
		}
		$out = array();
		foreach ((array)@file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
			$parts = explode("\t", (string)$line, 2);
			if (count($parts) === 2) {
				$out[] = array('time' => $parts[0], 'script' => $parts[1]);
			}
		}
		return $out;
	}

	/** A label is one line of printable text. */
	private static function clean(string $label): string {
		return substr((string)preg_replace('/[^\x20-\x7E]/', '?', $label), 0, 300);
	}
}
