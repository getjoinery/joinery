<?php
/**
 * ForkCombine — Joinery's new copy of a package, combined into a local fork
 * (spec fork_combine_on_deploy, D3 to D5).
 *
 * A local fork is the site's own changed copy of a plugin or theme Joinery
 * ships. At an upgrade there are three copies of every file: the fork's,
 * Joinery's new one, and the one the fork started from. This class decides
 * each file from those three:
 *
 *   - a file the site never changed takes Joinery's new version;
 *   - a file only the site changed stays as the site has it;
 *   - a file both changed is combined line by line;
 *   - where both changed the same lines, nothing is combined at all.
 *
 * Whole or not at all: one clash anywhere holds the whole package, because a
 * package made of Joinery's new files beside the site's old ones would be
 * code nobody wrote. So the work is two steps. plan() reads, decides, and
 * writes nothing into the fork. apply() writes a plan that has no clash into
 * a work folder, and refuses any other plan.
 *
 * Self-contained on purpose. A deploy loads this file from the incoming
 * release before the swap, while every other class is still the running
 * release's, so a fix to the rule works in the upgrade that brings it. It
 * names no class but PackageSignature, which updates itself ahead of a
 * release. What it would otherwise share with DeploymentHelper (the clean
 * environment, the closed runner lock), with ForkRecord (the record's name,
 * reading through no link) and with the mark's writer (the mark set in
 * place) is spelled out here.
 *
 * The files it reads were written by the site's operator, who is not root.
 * So the two programs it runs on them, diff3 and php -l, are never run as
 * root, and never as the web user either, whose other processes could write
 * into the output root then installs: see who().
 *
 * Which fork is combined, where the starting copy's bytes come from, the
 * fork's record and the deploy's words are the caller's.
 *
 * @version 1.1 - a program's output that could not be read to its end is never the combined file; a killed program
 *                that answers 9 is out of time; php -l runs with short_open_tag off, as the sites have it
 * @version 1.0
 */
class ForkCombine {

	/** The account diff3 and php -l run as when this process is root. Nothing else is ever run as it. */
	const ACCOUNT = 'joinery-combine';

	/** The programs, where every host of ours has them (diffutils, coreutils and util-linux are essential). */
	const SETPRIV = '/usr/bin/setpriv';
	const DIFF3   = '/usr/bin/diff3';
	const TIMEOUT = '/usr/bin/timeout';

	/**
	 * What a program run here starts with: nothing of this process's
	 * environment, which in a deploy is root's and can carry keys. The same
	 * line as DeploymentHelper::WEB_USER_ENV but for the home folder: the
	 * account has none, and the web user's is not its to read.
	 */
	const CLEAN_ENV = '/usr/bin/env -i PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin HOME=/nonexistent LANG=C.UTF-8';

	/**
	 * What closes the runner lock for a program run here
	 * (DeploymentHelper::NO_RUNNER_LOCK): root's scripts hold their locks on
	 * descriptor 9 and every child inherits it. Closing a descriptor that is
	 * not open is no error.
	 */
	const NO_RUNNER_LOCK = ' 9>&-';

	/** A file larger than this is not combined line by line. */
	const MAX_TEXT_BYTES = 4194304;

	/** How much more than its three inputs together a program's output may be. */
	const OUTPUT_SLACK = 65536;

	/** How long one program may run, and how long one package's plan may take. */
	const FILE_SECONDS = 20;
	const PACKAGE_SECONDS = 120;

	/** The manifest of each kind of package, by PackageSignature::TREE_PACKAGE_DIRS's keys. */
	const MANIFESTS = array('plugin' => 'plugin.json', 'theme' => 'theme.json');

	/** The fork's record (ForkRecord::FILE_NAME): the caller's to write, never a difference. */
	const RECORD_NAME = 'FORK_RECORD';

	/** Every reason a path, or a whole package under the path '', is not combined, with its words. */
	const WHY = array(
		'same_lines'         => 'both changed the same lines',
		'removed_here'       => 'removed here, changed by Joinery',
		'removed_by_joinery' => 'changed here, removed by Joinery',
		'added_by_both'      => 'added by both',
		'not_text'           => 'not a text file',
		'too_large'          => 'too large to combine line by line',
		'no_starting_copy'   => 'this site has no copy of the file as it started',
		'not_a_file'         => 'a link or a folder is where the file would be',
		'not_valid'          => 'the combined file is not valid',
		'manifest'           => 'both changed the same part of the manifest',
		'time'               => 'it took too long',
		'failed'             => 'it could not be combined',
		'unfinished'         => 'the last upgrade that combined it did not finish',
	);

	/** The words for a reason, for a transcript or a page. */
	public static function why(string $code): string {
		return self::WHY[$code] ?? self::WHY['failed'];
	}

	/**
	 * Decide every file of a fork against Joinery's new copy. Writes nothing
	 * into either folder.
	 *
	 * $fork_dir is the fork, or the work copy of it: a folder of the
	 * package's own name holding the RELEASE_MANIFEST it started from.
	 * $new_dir is Joinery's new copy, of the same name, which the caller has
	 * verified as signed. Whether the fork's list is one this site trusts is
	 * the caller's question (ForkRecord::of()); this reads the list as given.
	 *
	 * $start gives the bytes of a file of the starting copy by its path
	 * inside the package, or null. Whatever it returns is used only when its
	 * sha256 is the one the fork's list names, so it need not be trusted.
	 *
	 * 'outcome' is:
	 *   'combined'  — 'actions' turns the fork into the combined package;
	 *   'unchanged' — Joinery's copy has not changed since the fork started:
	 *                 only the three shipped files are taken;
	 *   'held'      — 'clashes' says why, and 'actions' is empty.
	 *
	 * 'actions' is path => ['do' => 'take' (Joinery's file, by 'sha256'),
	 * 'write' ('bytes') or 'remove', 'was' => what the fork held there: a
	 * sha256, 'absent' or 'link']. A path not named stays as the fork has it.
	 * A combined file's bytes are held in the plan until it is applied.
	 *
	 * 'taken' counts Joinery's changes carried over (changed, added,
	 * removed); 'kept' counts the paths where the fork's own version stays;
	 * 'merged' names the files combined from both, the manifest among them.
	 * A clash is ['path', 'why' (a key of WHY), 'detail']; a reason that is
	 * the whole package's has the path ''.
	 *
	 * $options is for tests: 'who' (see who()), 'programs' (diff3, timeout,
	 * php, setpriv), 'tmp' (where the run's folder is made), 'max_bytes',
	 * 'file_seconds', 'package_seconds'.
	 *
	 * Throws nothing: whatever goes wrong inside is a held plan.
	 *
	 * @return array{outcome:string, name:string, type:?string, manifest:?string, fork_dir:string, new_dir:string,
	 *               from:array{listing:?string, subject:?string}, with:array{listing:?string, subject:?string},
	 *               actions:array<string,array>, taken:int, kept:int, merged:string[], version_followed:bool,
	 *               clashes:array<int,array{path:string, why:string, detail:string}>}
	 */
	public static function plan(string $fork_dir, string $new_dir, ?callable $start = null, array $options = array()): array {
		$fork_dir = rtrim($fork_dir, '/');
		$new_dir = rtrim($new_dir, '/');
		$plan = array(
			'outcome' => 'held', 'name' => basename($fork_dir), 'type' => null, 'manifest' => null,
			'fork_dir' => $fork_dir, 'new_dir' => $new_dir,
			'from' => array('listing' => null, 'subject' => null), 'with' => array('listing' => null, 'subject' => null),
			'actions' => array(), 'taken' => 0, 'kept' => 0, 'merged' => array(), 'version_followed' => false,
			'clashes' => array(),
		);
		$ctx = array(
			'fork' => $fork_dir, 'new' => $new_dir, 'start' => $start, 'options' => $options,
			'max' => (int)($options['max_bytes'] ?? self::MAX_TEXT_BYTES),
			'file_seconds' => max(1, (int)($options['file_seconds'] ?? self::FILE_SECONDS)),
			'deadline' => microtime(true) + (float)($options['package_seconds'] ?? self::PACKAGE_SECONDS),
			'late' => false, 'seen' => array(), 'new_seen' => array(), 'gone' => array(),
			'who' => null, 'run' => null,
			'programs' => array_merge(
				array('diff3' => self::DIFF3, 'timeout' => self::TIMEOUT, 'setpriv' => self::SETPRIV, 'php' => self::php()),
				is_array($options['programs'] ?? null) ? $options['programs'] : array()),
		);
		try {
			clearstatcache();
			$old = self::listIn($fork_dir);
			$new = self::listIn($new_dir);
			if ($old === null) {
				self::clash($plan, '', 'failed', 'the fork holds no list of a plugin or a theme of its name to start from');
			} elseif ($new === null) {
				self::clash($plan, '', 'failed', "Joinery's new copy holds no list of a plugin or a theme of its name");
			} elseif ($old['root'] !== $new['root']) {
				self::clash($plan, '', 'failed', 'the two lists are not of the same package');
			} else {
				$plan['type'] = $old['type'];
				$plan['manifest'] = self::MANIFESTS[$old['type']];
				$plan['from'] = array('listing' => $old['hash'], 'subject' => PackageSignature::statementSubject($old['body']));
				$plan['with'] = array('listing' => $new['hash'], 'subject' => PackageSignature::statementSubject($new['body']));
				self::shipped($plan, $ctx);
				if ($plan['from']['subject'] === $plan['with']['subject']) {
					// Nothing of Joinery's changed since the fork started: the
					// site's files are the same bytes as before.
					$plan['outcome'] = 'unchanged';
				} else {
					$plan['outcome'] = 'combined';
					self::manifest($plan, $ctx, $old, $new);
					self::files($plan, $ctx, $old, $new);
					$known = $old['files'] + $new['files'];
					$plan['kept'] += self::added($ctx, '', $old['root'] . '/', $known, $plan['manifest']);
				}
			}
		} catch (Throwable $e) {
			self::clash($plan, '', 'failed', $e->getMessage());
		} finally {
			self::removeRunFolder($ctx);
		}
		if ($plan['clashes'] !== array()) {
			$plan['outcome'] = 'held';
			$plan['actions'] = array();
		}
		sort($plan['merged'], SORT_STRING);
		return $plan;
	}

	/**
	 * Write a plan into $work_dir, the work copy of the fork the plan was
	 * made for. Refuses a plan that is held or names a clash, and a folder
	 * that is no longer what the plan saw: every path is looked at again
	 * before it is written. Nothing is written through a link.
	 *
	 * A refusal part way leaves the folder half written: the caller removes
	 * the work folder and keeps the fork whole (the spec's D7).
	 *
	 * Throws nothing.
	 *
	 * @return array{applied:bool, reason:string, written:int, removed:int}
	 */
	public static function apply(array $plan, string $work_dir): array {
		$work_dir = rtrim($work_dir, '/');
		$out = array('applied' => false, 'reason' => '', 'written' => 0, 'removed' => 0);
		try {
			clearstatcache();
			$outcome = $plan['outcome'] ?? null;
			if (!in_array($outcome, array('combined', 'unchanged'), true) || !empty($plan['clashes']) || !is_array($plan['actions'] ?? null)) {
				$out['reason'] = 'the plan is not one to apply: it is held';
				return $out;
			}
			if (is_link($work_dir) || !is_dir($work_dir)) {
				$out['reason'] = 'the work folder is not a folder';
				return $out;
			}
			$new_dir = rtrim((string)($plan['new_dir'] ?? ''), '/');
			// Removals first: a file Joinery replaced with a folder of the same
			// name, or a folder with a file, makes room for what is taken.
			$order = array('remove' => array(), 'other' => array());
			foreach ($plan['actions'] as $sub => $action) {
				$order[($action['do'] ?? '') === 'remove' ? 'remove' : 'other'][(string)$sub] = $action;
			}
			foreach ($order as $actions) {
				foreach ($actions as $sub => $action) {
					$sub = (string)$sub;
					$why = self::applyOne($work_dir, $new_dir, $sub, $action, $out);
					if ($why !== '') {
						$out['reason'] = $sub . ': ' . $why;
						return $out;
					}
				}
			}
			$out['applied'] = true;
		} catch (Throwable $e) {
			$out['reason'] = $e->getMessage();
		}
		return $out;
	}

	/**
	 * Who diff3 and php -l run as on this machine.
	 *
	 * A process that is not root runs them itself: it has nothing more to
	 * lose than the operator already has. Root runs them as ACCOUNT, which a
	 * core host installer makes and which nothing else is run as, so no other
	 * process can open their output and write into what root then installs.
	 * Where the account or setpriv is missing, 'refused' says so and no
	 * program is run: never as root, which would be the rule quietly not
	 * applying.
	 *
	 * @return array{root:bool, uid:?int, gid:?int, refused:string}
	 */
	public static function who(array $options = array()): array {
		if (is_array($options['who'] ?? null)) {
			$who = $options['who'];
			return array('root' => !empty($who['root']),
				'uid' => isset($who['uid']) ? (int)$who['uid'] : null, 'gid' => isset($who['gid']) ? (int)$who['gid'] : null,
				'refused' => (string)($who['refused'] ?? ''));
		}
		$root = function_exists('posix_geteuid') ? posix_geteuid() === 0 : trim((string)@shell_exec('id -u')) === '0';
		$out = array('root' => $root, 'uid' => null, 'gid' => null, 'refused' => '');
		if (!$root) {
			return $out;
		}
		$why = ", so no file is combined line by line: root runs no program on a file the site's operator wrote";
		$account = function_exists('posix_getpwnam') ? posix_getpwnam(self::ACCOUNT) : false;
		if (!is_array($account)) {
			$out['refused'] = "there is no '" . self::ACCOUNT . "' account on this machine" . $why;
			return $out;
		}
		if ((int)$account['uid'] === 0 || (int)$account['gid'] === 0) {
			$out['refused'] = "the '" . self::ACCOUNT . "' account is root's own" . $why;
			return $out;
		}
		$setpriv = (string)($options['programs']['setpriv'] ?? self::SETPRIV);
		if (!@is_executable($setpriv)) {
			$out['refused'] = $setpriv . ' is not here to run it as ' . self::ACCOUNT . $why;
			return $out;
		}
		$out['uid'] = (int)$account['uid'];
		$out['gid'] = (int)$account['gid'];
		return $out;
	}

	/**
	 * The shell command that runs one program for a combine: with a clean
	 * environment and the runner lock closed, and for root under the
	 * account's uid and gid with no other group and no way to gain rights.
	 * Each word of $argv is escaped here.
	 *
	 * @param string[] $argv    The program and its arguments
	 * @param array    $who     who()'s answer
	 * @param string   $setpriv The setpriv to switch with
	 * @return array{command:string, refused:string} 'refused' is why it may not run, or ''
	 */
	public static function command(array $argv, array $who, string $setpriv = self::SETPRIV): array {
		if ((string)($who['refused'] ?? '') !== '') {
			return array('command' => '', 'refused' => (string)$who['refused']);
		}
		if ($argv === array()) {
			return array('command' => '', 'refused' => 'no program was named');
		}
		$words = array();
		foreach ($argv as $arg) {
			$words[] = escapeshellarg((string)$arg);
		}
		$line = self::CLEAN_ENV . ' ' . implode(' ', $words);
		if (!empty($who['root'])) {
			$uid = (int)($who['uid'] ?? 0);
			$gid = (int)($who['gid'] ?? 0);
			if ($uid <= 0 || $gid <= 0) {
				return array('command' => '', 'refused' => 'root has no account of its own to run it as');
			}
			$line = escapeshellarg($setpriv) . ' --reuid=' . $uid . ' --regid=' . $gid . ' --clear-groups --no-new-privs -- ' . $line;
		}
		return array('command' => $line . self::NO_RUNNER_LOCK, 'refused' => '');
	}

	// ============================================
	// THE LISTS
	// ============================================

	/**
	 * The RELEASE_MANIFEST in $dir when it lists a plugin or a theme of this
	 * folder's name: its bytes, their hash, the root its paths share, the
	 * kind, and the files by their path inside the package. Null otherwise.
	 */
	private static function listIn(string $dir): ?array {
		$path = $dir . '/' . PackageSignature::MANIFEST_NAME;
		if (is_link($dir) || !is_dir($dir) || is_link($path) || !is_file($path)) {
			return null;
		}
		$body = @file_get_contents($path);
		if (!is_string($body) || $body === '') {
			return null;
		}
		$listed = PackageSignature::parse($body);
		if ($listed === null || $listed === array()) {
			return null;
		}
		$root = PackageSignature::commonRoot(array_map('strval', array_keys($listed)));
		$type = null;
		foreach (PackageSignature::TREE_PACKAGE_DIRS as $kind => $parent) {
			if ($root === $parent . '/' . basename($dir) && isset(self::MANIFESTS[$kind])) {
				$type = $kind;
			}
		}
		if ($type === null) {
			return null;
		}
		$files = array();
		foreach ($listed as $rel => $hash) {
			$sub = (string)substr((string)$rel, strlen($root) + 1);
			if ($sub !== '') {
				$files[$sub] = $hash;
			}
		}
		return array('body' => $body, 'hash' => hash('sha256', $body), 'root' => $root, 'type' => $type, 'files' => $files);
	}

	/** A path the rule for ordinary files does not decide: the three shipped files, the record, the manifest. */
	private static function apart(string $sub, ?string $manifest): bool {
		return $sub === $manifest || $sub === self::RECORD_NAME
			|| in_array($sub, array(PackageSignature::MANIFEST_NAME, PackageSignature::SIGNATURE_NAME, PackageSignature::STATEMENT_NAME), true)
			|| (bool)preg_match('/^' . self::RECORD_NAME . '\.[0-9a-f]{16}\.tmp$/', $sub);
	}

	// ============================================
	// WHAT A FOLDER HOLDS AT A PATH
	// ============================================

	/**
	 * What $dir holds at $sub, read through no link: ['kind' => 'file' (with
	 * its 'sha256'), 'absent', 'link' (a link at the path or anywhere along
	 * it), 'other' (a folder, or something that is not a folder in the way)
	 * or 'unread' (it cannot be seen or read)].
	 */
	private static function state(string $dir, string $sub, array &$seen): array {
		if (isset($seen['state'][$sub])) {
			return $seen['state'][$sub];
		}
		$found = self::look($dir, $sub, $seen);
		$seen['state'][$sub] = $found;
		return $found;
	}

	private static function look(string $dir, string $sub, array &$seen): array {
		$none = array('kind' => 'absent', 'sha256' => null);
		$parts = explode('/', $sub);
		$last = count($parts) - 1;
		$at = '';
		foreach ($parts as $i => $part) {
			if ($part === '' || $part === '.' || $part === '..') {
				return array('kind' => 'other', 'sha256' => null);
			}
			$at = $at === '' ? $part : $at . '/' . $part;
			if (!isset($seen['link'][$at])) {
				$seen['link'][$at] = is_link($dir . '/' . $at);
			}
			if ($seen['link'][$at]) {
				return array('kind' => 'link', 'sha256' => null);
			}
			if ($i === $last) {
				break;
			}
			$folder = $dir . '/' . $at;
			if (!is_dir($folder)) {
				if (file_exists($folder)) {
					return array('kind' => 'other', 'sha256' => null);
				}
				return self::canEnter(dirname($folder)) ? $none : array('kind' => 'unread', 'sha256' => null);
			}
		}
		$full = $dir . '/' . $sub;
		if (is_file($full)) {
			$hash = @hash_file('sha256', $full);
			return $hash === false ? array('kind' => 'unread', 'sha256' => null) : array('kind' => 'file', 'sha256' => $hash);
		}
		if (file_exists($full)) {
			return array('kind' => 'other', 'sha256' => null);
		}
		return self::canEnter(dirname($full)) ? $none : array('kind' => 'unread', 'sha256' => null);
	}

	/** Whether this process can enter a folder: a name inside it answers only then. */
	private static function canEnter(string $folder): bool {
		return file_exists($folder . '/.');
	}

	/** What an action records of the fork's path, for apply() to find again. */
	private static function was(array $state): string {
		return $state['kind'] === 'file' ? (string)$state['sha256'] : $state['kind'];
	}

	/**
	 * Whether what is in the way at $sub goes with the plan's own removals:
	 * a file Joinery removed where it now ships a folder of that name, or a
	 * folder every file of which Joinery removed where it now ships a file.
	 */
	private static function cleared(array $ctx, string $sub): bool {
		$parts = explode('/', $sub);
		array_pop($parts);
		$at = '';
		foreach ($parts as $part) {
			$at = $at === '' ? $part : $at . '/' . $part;
			if (!is_dir($ctx['fork'] . '/' . $at)) {
				return isset($ctx['gone'][$at]);
			}
		}
		return is_dir($ctx['fork'] . '/' . $sub) && self::emptied($ctx, $sub) > 0;
	}

	/**
	 * How many files the plan removes from the folder at $sub, when they are
	 * all it holds; 0 when anything else is in it, or nothing is. An empty
	 * folder the site put where a file was is the site's change, not room
	 * Joinery made.
	 */
	private static function emptied(array $ctx, string $sub): int {
		$names = @scandir($ctx['fork'] . '/' . $sub);
		if ($names === false) {
			return 0;
		}
		$removed = 0;
		foreach ($names as $name) {
			if ($name === '.' || $name === '..') {
				continue;
			}
			$child = $sub . '/' . $name;
			$full = $ctx['fork'] . '/' . $child;
			if (is_link($full)) {
				return 0;
			}
			$inside = is_dir($full) ? self::emptied($ctx, $child) : (isset($ctx['gone'][$child]) ? 1 : 0);
			if ($inside === 0) {
				return 0;
			}
			$removed += $inside;
		}
		return $removed;
	}

	private static function clash(array &$plan, string $path, string $why, string $detail = ''): void {
		$plan['clashes'][] = array('path' => $path, 'why' => isset(self::WHY[$why]) ? $why : 'failed', 'detail' => $detail);
	}

	/** Past the package's time: said once, for the package, and nothing more is combined line by line. */
	private static function late(array &$plan, array &$ctx): bool {
		if (!$ctx['late'] && microtime(true) > $ctx['deadline']) {
			$ctx['late'] = true;
			self::clash($plan, '', 'time', 'the package was not decided in its time');
		}
		return $ctx['late'];
	}

	// ============================================
	// THE RULE FOR EACH FILE (D3)
	// ============================================

	/**
	 * The three shipped files are always Joinery's new ones: they describe
	 * the new starting point. A link of such a name is replaced, never
	 * written through.
	 */
	private static function shipped(array &$plan, array &$ctx): void {
		foreach (array(PackageSignature::MANIFEST_NAME, PackageSignature::SIGNATURE_NAME, PackageSignature::STATEMENT_NAME) as $name) {
			$theirs = self::state($ctx['new'], $name, $ctx['new_seen']);
			$mine = self::state($ctx['fork'], $name, $ctx['seen']);
			if ($mine['kind'] === 'other') {
				self::clash($plan, $name, 'not_a_file');
			} elseif ($mine['kind'] === 'unread') {
				self::clash($plan, $name, 'failed', 'the file could not be read');
			} elseif ($theirs['kind'] === 'file') {
				if ($mine['kind'] !== 'file' || $mine['sha256'] !== $theirs['sha256']) {
					$plan['actions'][$name] = array('do' => 'take', 'sha256' => $theirs['sha256'], 'was' => self::was($mine));
				}
			} elseif ($theirs['kind'] === 'absent') {
				if ($mine['kind'] !== 'absent') {
					$plan['actions'][$name] = array('do' => 'remove', 'was' => self::was($mine));
				}
			} else {
				self::clash($plan, $name, 'failed', "Joinery's new copy holds no plain file of that name");
			}
		}
	}

	/** Every path either list names, but for the ones apart(): the table of the spec's D3. */
	private static function files(array &$plan, array &$ctx, array $old, array $new): void {
		$prefix = $old['root'] . '/';
		$paths = array_map('strval', array_keys($old['files'] + $new['files']));
		sort($paths, SORT_STRING);
		// What Joinery removed is decided first: a removal can make room for
		// what it added under the same name (cleared()).
		foreach (array(true, false) as $removals) {
			foreach ($paths as $sub) {
				$s = $old['files'][$sub] ?? null;
				$n = $new['files'][$sub] ?? null;
				if (($s !== null && $n === null) !== $removals) {
					continue;
				}
				// A path the lists leave out stays as the fork has it, by
				// today's rule: a fork's list can be older than the rule.
				if (self::apart($sub, $plan['manifest']) || PackageSignature::excluded($prefix . $sub)) {
					continue;
				}
				self::one($plan, $ctx, $sub, $s, $n);
			}
		}
	}

	private static function one(array &$plan, array &$ctx, string $sub, ?string $s, ?string $n): void {
		$mine = self::state($ctx['fork'], $sub, $ctx['seen']);
		if ($s !== null && $n !== null && hash_equals($s, $n)) {
			// Joinery left it alone: the fork's stays, whatever it is.
			if ($mine['kind'] !== 'file' || $mine['sha256'] !== $s) {
				$plan['kept']++;
			}
			return;
		}
		if ($mine['kind'] === 'other' && $n !== null && self::cleared($ctx, $sub)) {
			$mine = array('kind' => 'absent', 'sha256' => null);
		}
		if ($mine['kind'] === 'link' || $mine['kind'] === 'other') {
			self::clash($plan, $sub, 'not_a_file');
			return;
		}
		if ($mine['kind'] === 'unread') {
			self::clash($plan, $sub, 'failed', 'the file could not be read');
			return;
		}
		$absent = $mine['kind'] === 'absent';
		$f = $mine['sha256'];
		if ($s !== null && $n !== null) {                 // Joinery changed it
			if ($absent) {
				self::clash($plan, $sub, 'removed_here');
			} elseif ($f === $s) {
				self::take($plan, $ctx, $sub, $n, $mine);
			} elseif ($f !== $n) {
				self::text($plan, $ctx, $sub, $s, $n, (string)$f);
			}
		} elseif ($s !== null) {                          // Joinery removed it
			if ($absent) {
				return;
			}
			if ($f === $s) {
				$plan['actions'][$sub] = array('do' => 'remove', 'was' => self::was($mine));
				$plan['taken']++;
				$ctx['gone'][$sub] = true;
			} else {
				self::clash($plan, $sub, 'removed_by_joinery');
			}
		} elseif ($n !== null) {                          // Joinery added it
			if ($absent) {
				self::take($plan, $ctx, $sub, $n, $mine);
			} elseif ($f !== $n) {
				self::clash($plan, $sub, 'added_by_both');
			}
		}
	}

	/** Joinery's file, when its new copy holds what its list says, read through no link. */
	private static function take(array &$plan, array &$ctx, string $sub, string $n, array $mine): void {
		$theirs = self::state($ctx['new'], $sub, $ctx['new_seen']);
		if ($theirs['kind'] !== 'file' || $theirs['sha256'] !== $n) {
			self::clash($plan, $sub, 'failed', "Joinery's new copy of the file is not what its list says");
			return;
		}
		$plan['actions'][$sub] = array('do' => 'take', 'sha256' => $n, 'was' => self::was($mine));
		$plan['taken']++;
	}

	/**
	 * How many files the fork holds that neither list names: added here,
	 * and staying. A link is counted and never followed; a folder the lists
	 * leave out whole (cache/, .git/) is not entered.
	 */
	private static function added(array &$ctx, string $under, string $prefix, array $known, ?string $manifest): int {
		$names = @scandir($under === '' ? $ctx['fork'] : $ctx['fork'] . '/' . $under);
		$count = 0;
		foreach ($names === false ? array() : $names as $name) {
			if ($name === '.' || $name === '..') {
				continue;
			}
			$sub = $under === '' ? $name : $under . '/' . $name;
			$full = $ctx['fork'] . '/' . $sub;
			if (!is_link($full) && is_dir($full)) {
				if (!PackageSignature::excluded($prefix . $sub . '/x')) {
					$count += self::added($ctx, $sub, $prefix, $known, $manifest);
				}
				continue;
			}
			if (!isset($known[$sub]) && !self::apart($sub, $manifest) && !PackageSignature::excluded($prefix . $sub)) {
				$count++;
			}
		}
		return $count;
	}

	// ============================================
	// ONE FILE, LINE BY LINE (D4)
	// ============================================

	private static function text(array &$plan, array &$ctx, string $sub, string $s, string $n, string $f): void {
		if (self::late($plan, $ctx)) {
			return;
		}
		$got = self::combineText($ctx, $sub, $s, $n, $f);
		if (isset($got['why'])) {
			self::clash($plan, $sub, $got['why'], (string)($got['detail'] ?? ''));
			return;
		}
		if (hash('sha256', $got['bytes']) === $f) {
			$plan['kept']++;   // every change of Joinery's was already in the fork's file
			return;
		}
		$plan['actions'][$sub] = array('do' => 'write', 'bytes' => $got['bytes'], 'was' => $f);
		$plan['merged'][] = $sub;
	}

	/**
	 * The fork's file and Joinery's, combined from the one both started
	 * from: ['bytes' => the combined file], or ['why', 'detail'].
	 *
	 * In the spec's order: no starting bytes; a size or a NUL byte that says
	 * it is not text; diff3 -m -E (plain -m calls the same change made on
	 * both sides a clash); then the result must still be valid PHP or JSON.
	 */
	private static function combineText(array &$ctx, string $sub, string $s, string $n, string $f): array {
		$start = null;
		if ($ctx['start'] !== null) {
			$bytes = ($ctx['start'])($sub);
			if (is_string($bytes) && hash_equals($s, hash('sha256', $bytes))) {
				$start = $bytes;
			}
		}
		if ($start === null) {
			return array('why' => 'no_starting_copy');
		}
		$theirs = self::state($ctx['new'], $sub, $ctx['new_seen']);
		if ($theirs['kind'] !== 'file' || $theirs['sha256'] !== $n) {
			return array('why' => 'failed', 'detail' => "Joinery's new copy of the file is not what its list says");
		}
		$fork_file = $ctx['fork'] . '/' . $sub;
		$new_file = $ctx['new'] . '/' . $sub;
		if (strlen($start) > $ctx['max'] || (int)@filesize($fork_file) > $ctx['max'] || (int)@filesize($new_file) > $ctx['max']) {
			return array('why' => 'too_large');
		}
		$mine = @file_get_contents($fork_file);
		$their = @file_get_contents($new_file);
		if (!is_string($mine) || !is_string($their) || hash('sha256', $mine) !== $f || hash('sha256', $their) !== $n) {
			return array('why' => 'failed', 'detail' => 'the file changed while it was read');
		}
		if (strpos($start, "\0") !== false || strpos($mine, "\0") !== false || strpos($their, "\0") !== false) {
			return array('why' => 'not_text');
		}
		if (!self::putAll($ctx, array('fork' => $mine, 'start' => $start, 'joinery' => $their))) {
			return array('why' => 'failed', 'detail' => $ctx['who']['refused'] !== '' ? $ctx['who']['refused'] : 'the files could not be set out for diff3');
		}
		// Names of our own: a package's file name could be read as an option.
		$ran = self::run($ctx, array($ctx['programs']['diff3'], '-m', '-E', '--', 'fork', 'start', 'joinery'),
			strlen($start) + strlen($mine) + strlen($their) + self::OUTPUT_SLACK);
		if ($ran['why'] !== '') {
			return array('why' => $ran['why'], 'detail' => $ran['detail']);
		}
		if ($ran['code'] === 1) {
			return array('why' => 'same_lines');
		}
		if ($ran['code'] !== 0) {
			return array('why' => 'failed', 'detail' => 'diff3 ended with ' . $ran['code']);
		}
		$combined = $ran['out'];
		$ext = strtolower((string)pathinfo($sub, PATHINFO_EXTENSION));
		if ($ext === 'php') {
			if (!self::putAll($ctx, array('combined' => $combined))) {
				return array('why' => 'failed', 'detail' => 'the combined file could not be set out for its check');
			}
			// -n reads no php.ini, which turns short_open_tag on; the sites have it
			// off, and with it on a file that opens with a literal <?xml is not PHP.
			$lint = self::run($ctx, array($ctx['programs']['php'], '-n', '-d', 'short_open_tag=0', '-l', 'combined'), self::OUTPUT_SLACK);
			if ($lint['why'] !== '') {
				return array('why' => $lint['why'], 'detail' => $lint['detail']);
			}
			if ($lint['code'] !== 0) {
				return array('why' => 'not_valid', 'detail' => 'the combined file is not valid PHP');
			}
		} elseif ($ext === 'json') {
			json_decode($combined);
			if (json_last_error() !== JSON_ERROR_NONE) {
				return array('why' => 'not_valid', 'detail' => 'the combined file is not valid JSON');
			}
		}
		return array('bytes' => $combined);
	}

	// ============================================
	// RUNNING A PROGRAM
	// ============================================

	/**
	 * Write files into the run's folder, making it first: a folder of a
	 * random name under the system's temporary folder, outside staging,
	 * which the account cannot enter. For root it is root's, with the
	 * account's group able to read and enter and nobody else anything: the
	 * programs read their inputs there and can write nothing.
	 */
	private static function putAll(array &$ctx, array $files): bool {
		if ($ctx['who'] === null) {
			$ctx['who'] = self::who($ctx['options']);
		}
		$who = $ctx['who'];
		if ($who['refused'] !== '') {
			return false;
		}
		if ($ctx['run'] === null) {
			$base = rtrim((string)($ctx['options']['tmp'] ?? sys_get_temp_dir()), '/');
			$dir = $base . '/joinery-combine-' . bin2hex(random_bytes(12));
			if (!@mkdir($dir, 0700)) {
				return false;
			}
			$ctx['run'] = $dir;
			if ($who['root'] && (!@chgrp($dir, (int)$who['gid']) || !@chmod($dir, 0750))) {
				return false;
			}
		}
		foreach ($files as $name => $bytes) {
			$path = $ctx['run'] . '/' . $name;
			if (@file_put_contents($path, $bytes) !== strlen($bytes)) {
				return false;
			}
			if ($who['root'] ? (!@chgrp($path, (int)$who['gid']) || !@chmod($path, 0640)) : !@chmod($path, 0600)) {
				return false;
			}
		}
		return true;
	}

	private static function removeRunFolder(array &$ctx): void {
		$dir = $ctx['run'];
		if (!is_string($dir) || $dir === '' || is_link($dir) || !is_dir($dir)) {
			return;
		}
		foreach (array('fork', 'start', 'joinery', 'combined') as $name) {
			if (is_link($dir . '/' . $name) || is_file($dir . '/' . $name)) {
				@unlink($dir . '/' . $name);
			}
		}
		@rmdir($dir);
		$ctx['run'] = null;
	}

	/**
	 * Run one program in the run's folder under its time limit, and read
	 * what it writes, up to $cap bytes.
	 *
	 * ['why' => '' when it ran to its end, with its exit 'code' and 'out';
	 * else 'time' or 'failed' with a 'detail'].
	 */
	private static function run(array &$ctx, array $argv, int $cap): array {
		$out = array('why' => '', 'detail' => '', 'code' => -1, 'out' => '');
		$fail = function (string $why, string $detail) use ($out): array {
			return array_merge($out, array('why' => $why, 'detail' => $detail));
		};
		$seconds = (int)$ctx['file_seconds'];
		foreach (array($ctx['programs']['timeout'], $argv[0]) as $program) {
			if (!@is_executable((string)$program)) {
				return $fail('failed', $program . ' is not on this machine');
			}
		}
		$built = self::command(array_merge(array($ctx['programs']['timeout'], '-k', '2', (string)$seconds), $argv),
			$ctx['who'], (string)$ctx['programs']['setpriv']);
		if ($built['refused'] !== '') {
			return $fail('failed', $built['refused']);
		}
		$pipes = array();
		$proc = @proc_open('exec ' . $built['command'],
			array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('file', '/dev/null', 'w')),
			$pipes, $ctx['run']);
		if (!is_resource($proc)) {
			return $fail('failed', 'the program could not be started');
		}
		stream_set_blocking($pipes[1], false);
		$until = microtime(true) + $seconds + 5;
		$late = false;
		$over = false;
		// The read ended before the program's output did: what was read is a
		// part of a file, and a program that still ends with 0 must not make it
		// the combined file.
		$cut = false;
		while (true) {
			$left = $until - microtime(true);
			if ($left <= 0) {
				$late = true;
				break;
			}
			$read = array($pipes[1]);
			$write = null;
			$except = null;
			$ready = @stream_select($read, $write, $except, (int)$left, (int)(($left - (int)$left) * 1000000));
			if ($ready === false) {
				$cut = true;
				break;
			}
			if ($ready === 0) {
				continue;
			}
			$chunk = fread($pipes[1], 65536);
			if ($chunk === false) {
				$cut = true;
				break;
			}
			if ($chunk === '' && feof($pipes[1])) {
				break;
			}
			$out['out'] .= $chunk;
			if (strlen($out['out']) > $cap) {
				$over = true;
				break;
			}
		}
		fclose($pipes[1]);
		if ($late || $over || $cut) {
			@proc_terminate($proc, 15);
			usleep(200000);
			@proc_terminate($proc, 9);
		}
		$out['code'] = (int)proc_close($proc);
		if ($cut) {
			return $fail('failed', 'its output could not be read to the end');
		}
		if ($over) {
			return $fail('failed', 'the program wrote more than its inputs allow');
		}
		// timeout's own answers: 124 when it stopped the program; when it had
		// to kill it, 137, which reaches here as 9 on some machines (seen in an
		// Ubuntu 24.04 container). Neither diff3 nor php -l ends with 9 itself.
		if ($late || in_array($out['code'], array(124, 137, 9), true)) {
			return $fail('time', basename((string)$argv[0]) . ' did not end in ' . $seconds . ' seconds');
		}
		return $out;
	}

	/** The command-line PHP, as DeploymentHelper finds it. */
	private static function php(): string {
		foreach (array(PHP_BINDIR . '/php', '/usr/bin/php', '/usr/local/bin/php') as $candidate) {
			if (@is_executable($candidate)) {
				return $candidate;
			}
		}
		return '/usr/bin/php';
	}

	// ============================================
	// THE MANIFEST (D5)
	// ============================================

	/**
	 * A manifest's text with the fork mark set to $value and every other
	 * byte kept, or null when the text holds no mark to set
	 * (AbstractExtensionManager::manifestWithMark(), the mark's one writer,
	 * which a deploy's old core may not have as this release writes it).
	 */
	private static function withMark(string $contents, bool $value): ?string {
		$out = preg_replace('/("receives_upgrades"\s*:\s*)(true|false)/', '${1}' . ($value ? 'true' : 'false'), $contents, 1, $count);
		return $count === 1 && is_string($out) ? $out : null;
	}

	/** One value of a manifest as text that two equal values share. */
	private static function same($a, $b): bool {
		$flags = JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION;
		return json_encode($a, $flags) === json_encode($b, $flags);
	}

	/**
	 * plugin.json or theme.json, member by member and not line by line: a
	 * fork raises its version with each change and Joinery raises its own
	 * with each release, so by lines that one line would hold every combine.
	 *
	 * Joinery's manifest unchanged: the fork's stays. Otherwise each member
	 * follows the files' rule (the side that changed it wins, both the same
	 * is that, both differently is a clash), except: receives_upgrades is
	 * false; version is Joinery's when both changed it; security_fixes is
	 * the two lists together, the fork's line where both list a version.
	 */
	private static function manifest(array &$plan, array &$ctx, array $old, array $new): void {
		$name = (string)$plan['manifest'];
		$s = $old['files'][$name] ?? null;
		$n = $new['files'][$name] ?? null;
		$mine = self::state($ctx['fork'], $name, $ctx['seen']);
		if ($mine['kind'] === 'link' || $mine['kind'] === 'other') {
			self::clash($plan, $name, 'not_a_file');
			return;
		}
		if ($mine['kind'] !== 'file') {
			self::clash($plan, $name, $mine['kind'] === 'absent' ? 'manifest' : 'failed',
				$mine['kind'] === 'absent' ? 'the fork has no manifest' : 'the file could not be read');
			return;
		}
		$theirs = self::state($ctx['new'], $name, $ctx['new_seen']);
		if ($n === null || $theirs['kind'] !== 'file' || $theirs['sha256'] !== $n) {
			self::clash($plan, $name, 'failed', "Joinery's new copy holds no manifest its list names");
			return;
		}
		$fork_file = $ctx['fork'] . '/' . $name;
		$too_large = (int)@filesize($fork_file) > $ctx['max'] || (int)@filesize($ctx['new'] . '/' . $name) > $ctx['max'];
		if ($s !== null && hash_equals($s, $n) && ($too_large || $mine['sha256'] === $s)) {
			// Joinery left it alone and there is nothing to read it for: the fork's stays.
			if ($mine['sha256'] !== $s) {
				$plan['kept']++;
			}
			return;
		}
		if ($too_large) {
			self::clash($plan, $name, 'too_large');
			return;
		}
		$fork_text = @file_get_contents($fork_file);
		$new_text = @file_get_contents($ctx['new'] . '/' . $name);
		if (!is_string($fork_text) || !is_string($new_text) || hash('sha256', $fork_text) !== $mine['sha256'] || hash('sha256', $new_text) !== $n) {
			self::clash($plan, $name, 'failed', 'the file changed while it was read');
			return;
		}
		// The starting manifest: the fork's own text when the mark is its only change.
		$start_text = null;
		$only_mark = false;
		foreach ($s === null ? array() : array($fork_text, self::withMark($fork_text, true), self::withMark($fork_text, false)) as $candidate) {
			if ($candidate !== null && hash_equals($s, hash('sha256', $candidate))) {
				$start_text = $candidate;
				$only_mark = true;
				break;
			}
		}
		if ($s !== null && hash_equals($s, $n)) {
			if (!$only_mark) {
				$plan['kept']++;
			}
			return;
		}
		if ($start_text === null && $s !== null && $ctx['start'] !== null) {
			$bytes = ($ctx['start'])($name);
			if (is_string($bytes) && hash_equals($s, hash('sha256', $bytes))) {
				$start_text = $bytes;
			}
		}
		$fork_doc = json_decode($fork_text);
		$new_doc = json_decode($new_text);
		$start_doc = $start_text === null ? null : json_decode($start_text);
		if (!is_object($new_doc)) {
			self::clash($plan, $name, 'failed', "Joinery's new manifest does not parse");
			return;
		}
		if (!is_object($fork_doc)) {
			self::clash($plan, $name, 'manifest', "the fork's manifest does not parse");
			return;
		}
		if (!is_object($start_doc)) {
			$start_doc = null;
		}
		$result = self::members($plan, $name, $fork_doc, $new_doc, $start_doc);
		if ($result === null) {
			return;
		}
		if (!is_string($result->name ?? null) || !is_string($new_doc->name ?? null) || $result->name !== $new_doc->name) {
			self::clash($plan, $name, 'manifest', 'its name would change');
			return;
		}
		// Joinery's own text with the mark set in place, where that is the
		// result: then the manifest is still the signed file but for the mark.
		$text = null;
		$marked = self::withMark($new_text, false);
		if ($marked !== null && self::same(json_decode($marked), $result)) {
			$text = $marked;
		}
		if ($text === null) {
			$encoded = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
			$check = is_string($encoded) ? json_decode($encoded) : null;
			if (!is_object($check) || ($check->receives_upgrades ?? null) !== false) {
				self::clash($plan, $name, 'failed', 'the combined manifest could not be written');
				return;
			}
			$text = $encoded . "\n";
		}
		if ($text === $fork_text) {
			if (!$only_mark) {
				$plan['kept']++;
			}
			return;
		}
		$plan['actions'][$name] = array('do' => 'write', 'bytes' => $text, 'was' => (string)$mine['sha256']);
		if ($only_mark) {
			$plan['taken']++;
		} else {
			$plan['merged'][] = $name;
		}
	}

	/**
	 * The combined manifest's members, in Joinery's order with the fork's
	 * own after them, or null when a member clashes (said in the plan).
	 * $start is null when this site has no starting manifest: then a member
	 * the two disagree on, other than the three with a rule, is a clash.
	 */
	private static function members(array &$plan, string $name, object $fork, object $new, ?object $start): ?object {
		$keys = array();
		foreach (array($new, $fork) as $doc) {
			foreach ($doc as $key => $value) {
				$keys[(string)$key] = true;
			}
		}
		$result = new stdClass();
		$clashed = false;
		foreach (array_keys($keys) as $key) {
			$key = (string)$key;
			$f = self::member($fork, $key);
			$n = self::member($new, $key);
			$s = $start === null ? null : self::member($start, $key);
			if ($key === 'receives_upgrades') {
				$result->{$key} = false;
				continue;
			}
			if ($key === 'security_fixes' && ($f[0] ? is_object($f[1]) : true) && ($n[0] ? is_object($n[1]) : true)) {
				$fixes = new stdClass();
				foreach (array($n, $f) as $side) {
					foreach ($side[0] ? $side[1] : array() as $version => $line) {
						$fixes->{(string)$version} = $line;   // the fork's line last, so it is the one that stays
					}
				}
				$result->{$key} = $fixes;
				continue;
			}
			$chosen = null;
			if (self::same($f, $n)) {
				$chosen = $f;
			} elseif ($key === 'version') {
				// Joinery's unless only the fork changed it: the copy is
				// Joinery's release plus the site's changes.
				$only_here = $s !== null && self::same($n, $s);
				$chosen = $only_here ? $f : $n;
				if (!$only_here && $f[0] && ($s === null || !self::same($f, $s))) {
					$plan['version_followed'] = true;   // the fork had a version of its own, and it gave way
				}
			} elseif ($s === null) {
				$clashed = true;
				self::clash($plan, $name, 'manifest', "'" . $key . "' differs, and this site has no starting manifest to tell who changed it");
				continue;
			} elseif (self::same($f, $s)) {
				$chosen = $n;
			} elseif (self::same($n, $s)) {
				$chosen = $f;
			} else {
				$clashed = true;
				self::clash($plan, $name, 'manifest', "both changed '" . $key . "'");
				continue;
			}
			if ($chosen[0]) {
				$result->{$key} = $chosen[1];
			}
		}
		$result->receives_upgrades = false;
		return $clashed ? null : $result;
	}

	/** A member of a manifest as [whether it is there, its value]. */
	private static function member(object $doc, string $key): array {
		return property_exists($doc, $key) ? array(true, $doc->{$key}) : array(false, null);
	}

	// ============================================
	// WRITING A PLAN
	// ============================================

	/** One action of a plan, written into the work folder. '' when done, else why not. */
	private static function applyOne(string $work, string $new_dir, string $sub, array $action, array &$out): string {
		$parts = explode('/', $sub);
		foreach ($parts as $part) {
			if ($part === '' || $part === '.' || $part === '..') {
				return 'it is not a path inside the package';
			}
		}
		$leaf = array_pop($parts);
		$at = '';
		foreach ($parts as $part) {
			$at = $at === '' ? $part : $at . '/' . $part;
			if (is_link($work . '/' . $at)) {
				return 'a link is along its path';
			}
		}
		$full = $work . '/' . $sub;
		$now = is_link($full) ? 'link' : (is_file($full) ? (string)@hash_file('sha256', $full) : (file_exists($full) ? 'other' : 'absent'));
		if ($now !== (string)($action['was'] ?? '')) {
			return 'the folder is not what the plan saw';
		}
		$do = $action['do'] ?? '';
		if ($do === 'remove') {
			if ($now !== 'absent' && !@unlink($full)) {
				return 'it could not be removed';
			}
			// A folder Joinery emptied goes with its last file. rmdir() takes only an empty folder, and no link.
			$parent = implode('/', $parts);
			while ($parent !== '' && @rmdir($work . '/' . $parent)) {
				$parent = (string)substr($parent, 0, (int)strrpos($parent, '/'));
			}
			$out['removed']++;
			return '';
		}
		if ($do !== 'take' && $do !== 'write') {
			return 'the plan names no way to write it';
		}
		$at = '';
		foreach ($parts as $part) {
			$at = $at === '' ? $part : $at . '/' . $part;
			if (!is_dir($work . '/' . $at) && !@mkdir($work . '/' . $at, 0755)) {
				return 'its folder could not be made';
			}
		}
		$mode = $now !== 'absent' && $now !== 'link' ? (@fileperms($full) & 0777) : 0644;
		if ($do === 'take') {
			$source = $new_dir . '/' . $sub;
			$their_seen = array();
			$theirs = self::look($new_dir, $sub, $their_seen);
			if ($new_dir === '' || $theirs['kind'] !== 'file' || $theirs['sha256'] !== (string)($action['sha256'] ?? '')) {
				return "Joinery's new copy of it is not what the plan saw";
			}
			$in = @fopen($source, 'rb');
			$mode = (@fileperms($source) & 0777) ?: 0644;
		} else {
			$in = (string)($action['bytes'] ?? '');
		}
		// A new file under a random name, opened so that an existing name is
		// refused, then renamed onto the path: a rename replaces a link and
		// does not follow one.
		$tmp = dirname($full) . '/.' . $leaf . '.' . bin2hex(random_bytes(8)) . '.combine.tmp';
		$handle = @fopen($tmp, 'xb');
		if ($handle === false || $in === false) {
			if (is_resource($handle)) {
				fclose($handle);
				@unlink($tmp);
			}
			if (is_resource($in)) {
				fclose($in);
			}
			return 'it could not be written';
		}
		$ok = is_resource($in) ? stream_copy_to_stream($in, $handle) !== false : fwrite($handle, $in) === strlen($in);
		if (is_resource($in)) {
			fclose($in);
		}
		$ok = fclose($handle) && $ok;
		if ($ok && $do === 'take') {
			$ok = @hash_file('sha256', $tmp) === (string)$action['sha256'];
		}
		if (!$ok || !@chmod($tmp, $mode ?: 0644) || !@rename($tmp, $full)) {
			@unlink($tmp);
			return 'it could not be written';
		}
		$out['written']++;
		return '';
	}
}
