<?php
/**
 * PackageFixAuto - the automatic path from "upstream fixed it and Ubuntu has
 * not" to every machine running our build, with no person in it unless it
 * stops (specs/package_fixes_automatic.md WP5, WP7, WP9).
 *
 * One run (package_fix_auto.php, a root timer every ten minutes, one at a
 * time), on the box every release comes from:
 *
 *   1. a person's Withdraw (server_manager_package_fix_withdraw) is taken;
 *   2. each critical or high CVE the watch says to build (UpstreamFixWatch)
 *      is told once ("found"), and, for each package with one not yet tried:
 *      the fix commit is found and the recipe written
 *      (PackageFixRecipeWriter, UpstreamFixFinder), else upstream's fixed
 *      release is used, and the recipe is built (PackageFixPublisher::
 *      buildRecipe(): the package's own tests must pass);
 *   2a. an automatic build Ubuntu has caught up with (the watch says retire,
 *      and every machine reporting it has handed it back) leaves the set;
 *   3. the set (the tree's fixes plus the automatic ones, less what is
 *      withdrawn) is issued when it changed: to the test machines first
 *      (wide=no) when it adds or changes a fix, to every machine at once when
 *      it only removes or withdraws;
 *   4. the soak: once every machine of this plane that takes a new fix
 *      reports it installed, none has opened a failed-service or site-down
 *      incident since, and server_manager_package_fix_soak_hours have
 *      passed, the same set is issued to every machine. A failure withdraws
 *      the new builds at once, back to the ones before them, and tells a
 *      person;
 *   5. what failed is told once ("needs a person"); a fix rolled out
 *      everywhere is a bell notice.
 *
 * On a site other sites upgrade from that does not log releases (getjoinery
 * as a mirror), the run mirrors the channel instead (PackageFixChannel::mirror()).
 *
 * The run's record is a root-owned file (STATE_FILE), readable by the Fleet
 * Security page: what gets signed is built from it, so nothing the web user can
 * write decides what root signs. Three things are read from the database: a
 * person's Withdraw (only a build the set offers) and Try again (only a
 * withdrawn or stopped one), and the watch's list, of which only entries that
 * name a package we make fixes for count (isOurSource()).
 *
 * @version 1.27 - a build that would open a hole the one on offer closes is not made (would_lose): every server keeps
 *                the build it has, a person is told which hole, and may say to build without it (withoutRequest());
 *                for those new fixes only; a built fix counts as built only while the build on offer names it; one that
 *                left our build because Ubuntu's has it is kept on record (settled) and not looked for again;
 *                ours that could not be made again on a newer build of Ubuntu's is told as the failed build it is
 * @version 1.26 - the watch's entries count only when they name a package of ours and a CVE; others are passed over, said,
 *                and one of no shape the watch writes is told (plane:fix_list_malformed). Withdrawing a build goes back
 *                to the one before it, its line and its recipe, in its trial or later; a recipe starts from no
 *                withdrawn build
 * @version 1.25 - what is served counts towards what is signed next only when it is a set we issued, and whether to issue
 *                again is read from root's record of what it issued
 * @version 1.24 - a soak starts when its set is sent, not when the run that built the fix began: the page said a fix
 *                had been on the test servers for the hours its build took, and a soak was called stuck that much early
 * @version 1.23 - a build the machine ends before it finishes (the kernel killing a build process for memory ends the
 *                whole run; the service's time limit; a restart) left no record, so the next run began it again without
 *                end (PHP 8.5 on the publishing box, 2026-12-18: six builds in 21 hours). The build in hand is noted in
 *                BUILDING_FILE; a run that finds the note counts the build as cut short, tries once more, and at
 *                CUT_SHORT_LIMIT stops for a person, and is then not begun again
 *                because the day changed, only when its other inputs do or a person presses Try again
 * @version 1.22 - the issuer is the box root_node names, holding the keys; a box whose code differs from what it last
 *                received no longer issues (the key box issued once mid-update, 2026-12-16)
 * @version 1.21 - named test sites (PackageFixChannel::TEST_SITES_FILE): the soak is judged on the sites the publisher
 *                names and not on its own machine, which takes a fix once it has gone to every machine; a named site
 *                no server here reports as is waited for; the set is issued again when the names change
 * @version 1.20 - a person's Try again also takes a build that stopped for a person (RETRY_STOPPED): its stopped
 *                fixes are attempted at once
 * @version 1.19 - the soak leaves out another machine that takes only its own served copy of the channel (channel_role
 *                issuer or mirror, host_report 1.57; getjoinery on dev): it never takes this plane's test-first set, so
 *                it was waited for without end and the fix never went wide
 * @version 1.18 - a CVE the upstream release Ubuntu's build is on already carries is recorded 'in_ubuntu' (nothing to
 *                build; RETRY_GENERATION 4 so a stuck one is looked at again): silent once no machine is on an older
 *                build of ours, else told once, as a person may be needed (reviewer2 B2)
 * @version 1.17 - an automatic build Ubuntu has caught up with is retired by the run once every machine reporting it
 *                has handed it back (step 2a, everyMachineHandedBack()); a person's recipe is still a person's to retire
 * @version 1.16 - a machine with no report in a day that holds none of the soaking builds is out of the soak (SILENT_SECONDS):
 *                a deleted test box whose node record was left (wh on dev) held OpenSSL's soak for good
 * @version 1.15 - withdrawalSuperseded() reads the channel, so a site that mirrors it decides it too (B8);
 *                madeAutomatically(): a line the release's own fixes/ACTIVE does not carry was built by the runner (B11)
 * @version 1.14 - withdrawalSuperseded(): a withdrawal a later build of the same package replaced is not shown (B8)
 * @version 1.13 - a fix in a release upstream has not tagged yet waits for it (status waiting_release, RETRY_GENERATION 3): it is
 *                looked for again daily and built once the release is out, never shown as needing a person (B7)
 * @version 1.12 - a stuck CVE the watch no longer asks for is dropped from the record, so the page lists only what waits
 * @version 1.11 - the email lists five CVE ids and a count of the rest, and its subject names each package's outcome
 *                (built and testing, built with some left for a person, or a person needed)
 * @version 1.10 - a Try again never ends on the withdrawn build: the writer is told the highest withdrawn revision,
 *                and a build whose version is withdrawn stops as needing a person rather than counting as built
 * @version 1.9 - a stopped attempt is also tried again when what upstream's advisory says of its CVEs changes (fixed
 *                release, fix commits) and once a day, so a release tag published later is found (live on dev,
 *                2026-11-24: OpenSSL's retry ran seconds before the watch first read its advisories' commits)
 * @version 1.8 - one plain email per run (owner, 2026-11-24): what was found and what came of it, sent after the
 *                build attempt, never "found" and then "a person is needed" a minute apart; reasons in plain words,
 *                the raw detail on the Fleet Security page; "Where everything stands" says what is stuck rather than
 *                calling it handled. A site-down incident on a test machine whose machine never answered the plane
 *                while its own report says its site answers is the plane's path, not the fix: that machine is
 *                waited for, not failed (live: dev's IPv4 banned on test_w21 by a fail2ban live check pulled
 *                PostgreSQL's build, 2026-11-23). A person's Try again (server_manager_package_fix_retry) builds a
 *                withdrawn fix again at the next revision. RETRY_GENERATION 2: build.sh 1.6 and the advisory
 *                commits reach every stopped attempt
 * @version 1.7 - the set every machine has is issued again when it, the copy mirrors pass on, predates this
 *                tree's release, read when the check runs: a build can outlast an upgrade (live: joinerydemo on
 *                0.8.647 refused getjoinery's 0.8.645 set while dev had re-issued only the test-first one)
 * @version 1.6 - an attempt that needed a person is tried again when something that could change its outcome
 *                changed (the source's key file, fixes/UPSTREAMS, RETRY_GENERATION), not on every release:
 *                each release re-ran PHP's hour-long build on dev for nothing
 * @version 1.5 - a failed build on upstream's release also says why the fix commits did not fit
 * @version 1.4 - fixes of one package that could not go on with the rest are told in one email, not one each
 *                (live on dev, 2026-11-22: 7 PostgreSQL CVEs sent 7 emails)
 * @version 1.3 - an attempt that needed a person is tried again once this tree's release changes (a key committed
 *                or a fix to the runner arrives with a release); the same failure again tells nobody twice
 *                (live check on dev, 2026-11-22)
 * @version 1.2 - reviewer2's re-review: a build that fails puts the previous automatic recipe back (B21);
 *                apt refusing the source counts once per report (B22); the set is issued again when this
 *                tree's release is newer than the served one's (B23); the set every machine has starts from
 *                what is served wide, else the tree's, never empty (B24); only the Withdraw requests a run
 *                handled are cleared (B25); an email that fails never loses what was recorded (B26); a test
 *                machine that has not taken the soaking set yet is waited for (B27); a set issued again
 *                during a soak keeps the soak's start for what keeps soaking (B28)
 * @version 1.1 - reviewer2's review: a run that stops keeps what it did (B1), and a Withdraw is cleared only
 *                once the state holding it is saved; the soak needs every holder to have reported in the
 *                last two hours, counts from the newest holder's install, and reads a silent agent as a
 *                failure (B2); a container host taking a fix for its base, a machine that handed it back or
 *                is ahead of it never holds the soak (B3); a withdrawal goes to every machine at once even
 *                while another fix soaks (B4); the state is a root-owned file (B6); only apt refusing the
 *                source twice fails the soak, a download that failed is waiting (B9); a CVE a person's
 *                recipe already carries is not built (B14); an automatic recipe whose build failed is
 *                removed, so its patches do not block the next fix (B15)
 * @version 1.0
 */
class PackageFixAuto {

	/** The runner's record: root's to write, everyone's to read. */
	const STATE_FILE = '/var/lib/joinery-package-fixes-build/auto-state.json';
	const WITHDRAW_SETTING = 'server_manager_package_fix_withdraw';
	/** A person's Try again of a withdrawn build: source => the withdrawn version. */
	const RETRY_SETTING = 'server_manager_package_fix_retry';
	/** In a Try again request, in place of a version: the source's build that stopped for a person (or withoutRequest()). */
	const RETRY_STOPPED = 'stopped';
	/** The step a build stops at that would open a hole the build on offer closes. */
	const STEP_KEEPING = 'keeping the earlier fixes';
	/** The step a build itself fails at. */
	const STEP_BUILDING = 'building and testing it';
	const SOAK_SETTING = 'server_manager_package_fix_soak_hours';
	/** Where automatic recipes live: outside the repository, nothing is committed for them. */
	const AUTO_DIR = '/var/lib/joinery-package-fixes-build/auto';
	/**
	 * The build in hand, written before it starts and removed when it ends,
	 * whatever came of it. A run that finds it (one run at a time, so none is
	 * building) knows the last build never ended: the run died with it.
	 */
	const BUILDING_FILE = '/var/lib/joinery-package-fixes-build/auto-building.json';
	/** A package's build cut short this many times running stops for a person. */
	const CUT_SHORT_LIMIT = 2;
	/** Incidents on a machine holding a new fix that fail its soak. */
	const SOAK_FAILURES = array('plane:failed_units', 'plane:site_down', 'plane:agent_silent');
	/** A machine that holds a new fix must have reported within this long for it to go wide. */
	const FRESH_REPORT_SECONDS = 7200;

	/**
	 * A machine with no report for this long that holds none of the soaking
	 * builds cannot test them, and is out of the soak: a test box deleted
	 * with its node record left (wh on dev, 2026-12-02) held OpenSSL's soak
	 * for good. One that holds a build and goes quiet is still waited for.
	 */
	const SILENT_SECONDS = 86400;
	/** apt refusing the fix's source on this many runs in a row fails the soak. */
	const REFUSED_RUNS = 2;
	const SIGNAL_NEWS = 'package_fix.news';
	const SIGNAL_ROLLED_OUT = 'package_fix.rolled_out';
	const LINK = '/admin/server_manager/fleet_security';
	/** A source package's name, whole: it becomes a folder's name. */
	const SOURCE_PATTERN = '/^[a-z0-9][a-z0-9.+-]{0,63}\z/';
	const CVE_PATTERN = '/^CVE-\d{4}-\d{4,}\z/';
	/** How long an entry the watch never writes is told of after it was last seen (IncidentSourceFixListMalformed). */
	const MALFORMED_KEEP = 86400;
	/** Raise when a change to the runner itself should retry every stopped attempt. */
	const RETRY_GENERATION = 4;

	public static function state(): array {
		return PackageFixChannel::readStateFile(self::STATE_FILE);
	}

	/**
	 * One run. Never throws.
	 *
	 * @param array $opts tests only: 'site', 'now', 'state', 'channel_state', 'watch_state', 'tree_lines', 'nodes',
	 *                    'failures' => callable(int $since): array of node ids, 'issue' => callable, 'write' => callable,
	 *                    'build' => callable, 'dispatch' => callable, 'withdraw_requests' => array, 'save' => false,
	 *                    'role' => 'issuer'|'mirror'|'none', 'soak_hours' => int
	 * @return array{status:string, message:string, state:array}
	 */
	public static function run(array $opts = array()): array {
		$site = $opts['site'] ?? PathHelper::getSiteRoot();
		$role = $opts['role'] ?? self::role();
		if ($role === 'mirror') {
			$r = PackageFixChannel::mirror($site);
			return array('status' => $r['status'] === 'failed' ? 'error' : 'success', 'message' => $r['message'], 'state' => array());
		}
		if ($role !== 'issuer') {
			return array('status' => 'success', 'message' => 'This site is not the box fixes are issued from and serves no releases: no package fix channel to issue or mirror.', 'state' => array());
		}
		$now = $opts['now'] ?? time();
		$state = $opts['state'] ?? self::state();
		$said = array();
		$requests = $opts['withdraw_requests'] ?? self::withdrawRequests();
		$retries = $opts['retry_requests'] ?? self::retryRequests();
		$handled_retries = array();
		// step() folds into $state as it goes: a run that stops keeps every
		// email it sent and every attempt and withdrawal it made.
		$handled = array();
		try {
			self::step($state, $site, $now, $opts, $said, $requests, $handled, $retries, $handled_retries);
			$status = 'success';
		} catch (\Throwable $e) {
			$said[] = 'stopped: ' . $e->getMessage();
			$status = 'error';
		}
		$state['last_run'] = $now;
		$state['last_message'] = implode('; ', $said) ?: 'nothing to do';
		if (($opts['save'] ?? true) !== false) {
			try {
				PackageFixChannel::writeStateFile(self::STATE_FILE, $state);
				// Only now that the state holding them is saved.
				if ($handled && !isset($opts['withdraw_requests'])) {
					self::clearWithdrawRequests($handled);
				}
				if ($handled_retries && !isset($opts['retry_requests'])) {
					self::clearRequests(self::RETRY_SETTING, $handled_retries);
				}
			} catch (\Throwable $e) {
				$state['last_message'] .= '; the record could not be saved: ' . $e->getMessage();
				$status = 'error';
			}
		}
		return array('status' => $status, 'message' => $state['last_message'], 'state' => $state);
	}

	/**
	 * issuer: the one box every release comes from (its root_node setting names
	 * itself) and that holds the keys; mirror: it serves releases it received; none.
	 * One box issues, named on purpose: a box whose code differs from what it
	 * last received may publish a release of its own, but never issues fixes.
	 */
	public static function role(): string {
		return self::roleFor(DeploymentHelper::isOriginNode(), TreeManifestPublisher::signsItsOwnTree(ReleaseLogWatch::siteRoot()),
			DeploymentHelper::isUpgradeServer());
	}

	/** role(), from its three facts. Pure. */
	public static function roleFor(bool $origin, bool $holds_keys, bool $serves_upgrades): string {
		if ($origin && $holds_keys) {
			return 'issuer';
		}
		return $serves_upgrades ? 'mirror' : 'none';
	}

	/** The run's steps, folded into $state as they go. */
	private static function step(array &$state, string $site, int $now, array $opts, array &$said, array $requests, array &$handled,
			array $retries = array(), array &$handled_retries = array()): void {
		foreach (array('attempts', 'automatic', 'withdrawn', 'notified', 'cut_short', 'would_lose') as $k) {
			$state[$k] = is_array($state[$k] ?? null) ? $state[$k] : array();
		}
		// A build the last run never came back from: counted, so it is not
		// begun again without end.
		$note_file = self::buildingFile($opts);
		$note = $note_file !== '' && is_file($note_file) ? json_decode((string)@file_get_contents($note_file), true) : null;
		if ($note_file !== '' && is_file($note_file)) {
			@unlink($note_file);
		}
		if (is_array($note) && self::isSourceName((string)($note['source'] ?? ''))) {
			$cut_source = (string)$note['source'];
			// The count rides in the note: a run that dies with its build saves no record.
			$state['cut_short'][$cut_source] = array('count' => max(0, (int)($note['cut'] ?? 0)) + 1,
				'started' => (int)($note['started'] ?? 0), 'at' => $now);
			$said[] = $cut_source . ': its last build was ended before it finished';
		}
		// What is served withdrawn stays withdrawn, whatever this record says.
		// Believed only when it is a set we issued: it is served from the web
		// user's folder, and what is withdrawn here is signed.
		$served_ours = array_key_exists('served_channel', $opts) ? $opts['served_channel'] : PackageFixChannel::served(PackageFixChannel::dir($site));
		foreach ((array)($served_ours['withdrawn'] ?? array()) as $source => $versions) {
			foreach ((array)$versions as $v) {
				if (!in_array($v, (array)($state['withdrawn'][$source] ?? array()), true)) {
					$state = self::withdraw($state, (string)$source, (string)$v, 'the served set withdraws it', $now);
				}
			}
		}
		// Telling never loses what was recorded: an email that fails is logged.
		$raw_dispatch = $opts['dispatch'] ?? function ($signal, $payload) { SignalBus::dispatch($signal, $payload); };
		$dispatch = function ($signal, $payload) use ($raw_dispatch, &$said) {
			try {
				call_user_func($raw_dispatch, $signal, $payload);
			} catch (\Throwable $e) {
				$said[] = 'could not send ' . $signal . ': ' . $e->getMessage();
				error_log('[PackageFixAuto] ' . $signal . ': ' . $e->getMessage());
			}
		};
		$tree = array_key_exists('tree_lines', $opts) ? $opts['tree_lines'] : PackageFixPublisher::readStamp($site . '/' . PackageFixPublisher::SOURCE_SUBDIR);
		if ($tree === null) {
			throw new Exception('this tree\'s fixes/ACTIVE is not whole');
		}
		// A build the release carries is the release's to offer: gone back to
		// (withdraw()), it is not held here too, or it would outlast the
		// person taking it out of the release.
		foreach ($state['automatic'] as $source => $line) {
			if (($tree[$source]['version'] ?? null) === ($line['version'] ?? '') && ($tree[$source]['sha256'] ?? null) === ($line['sha256'] ?? '')) {
				unset($state['automatic'][$source]);
			}
		}

		// 1. A person's Withdraw: only a build the set offers now.
		$offered = PackageFixChannel::merge($tree, $state['automatic'], array());
		foreach ($requests as $source => $version) {
			$handled[$source] = $version;
			if (!is_string($source) || !is_string($version) || ($offered[$source]['version'] ?? null) !== $version) {
				$said[] = 'ignored a Withdraw of ' . (is_string($source) ? $source : '?') . ': it is not a build the set offers';
				continue;
			}
			$state = self::withdraw($state, $source, $version, 'a person withdrew it from the Fleet Security page', $now);
			$said[] = 'withdrew ' . $source . ' ' . $version . ' (asked from the Fleet Security page)';
		}
		// 1b. A person's Try again of a withdrawn build: its fixes are tried
		// afresh, at the next revision (the withdrawn one stays withdrawn).
		foreach ($retries as $source => $version) {
			$handled_retries[$source] = $version;
			// Build it without an earlier fix: only for the question that stands
			// in this record, for these holes. The request itself is a setting,
			// the web user's to write.
			$without = is_string($source) && is_string($version) && strpos($version, 'without ') === 0;
			if ($without && $version !== self::withoutRequest((array)($state['would_lose'][$source] ?? array()))) {
				$said[] = 'ignored a build of ' . $source . ' without an earlier fix: that is not what it stopped for';
				continue;
			}
			if ($without) {
				$state['would_lose'][$source]['agreed'] = $now;
			}
			// A build that stopped for a person: its stopped fixes are tried
			// again now, without waiting for the day to change.
			if ($without || (is_string($source) && $version === self::RETRY_STOPPED)) {
				$stopped = 0;
				foreach ($state['attempts'] as $k => $a) {
					if (strpos($k, $source . ' ') === 0 && ($a['status'] ?? '') === 'needs_person') { unset($state['attempts'][$k]); $stopped++; }
				}
				if (!$stopped) {
					$said[] = 'ignored a Try again of ' . $source . ': no build of it is waiting for a person';
					continue;
				}
				foreach (array_keys($state['notified']) as $k) {
					if (strpos($k, 'needs_person ' . $source . ' ') === 0) { unset($state['notified'][$k]); }
				}
				$said[] = 'trying ' . $source . ' again' . ($without ? ' without the fix for ' . implode(', ', array_keys($state['would_lose'][$source]['lost'])) : '')
					. ' (asked from the Fleet Security page)';
				continue;
			}
			if (!is_string($source) || !is_string($version) || !in_array($version, (array)($state['withdrawn'][$source] ?? array()), true)) {
				$said[] = 'ignored a Try again of ' . (is_string($source) ? $source : '?') . ': it is not a withdrawn build';
				continue;
			}
			foreach (array_keys($state['attempts']) as $k) {
				if (strpos($k, $source . ' ') === 0) { unset($state['attempts'][$k]); }
			}
			foreach (array_keys($state['notified']) as $k) {
				if (strpos($k, 'needs_person ' . $source . ' ') === 0) { unset($state['notified'][$k]); }
			}
			$state['retried'][$source] = array('version' => $version, 'at' => $now);
			$said[] = 'trying ' . $source . ' again (asked from the Fleet Security page)';
		}

		// 2. What the watch says to build: told once, then tried once per CVE.
		$watch = $opts['watch_state'] ?? UpstreamFixWatch::state();
		$c = $watch ? UpstreamFixWatch::conclusions($watch, $now) : array('build' => array());
		// The watch's answer is a setting, the web user's to write: everything
		// below sees only the entries that name a package we make fixes for
		// and a CVE. One in no shape the watch writes is told (MALFORMED_KEEP).
		$passed = 0;
		$malformed = 0;
		$ours = function (array $e) use ($tree, $state, &$passed, &$malformed) {
			$source = (string)($e['source'] ?? '');
			$shaped = self::isSourceName($source) && (!isset($e['cve']) || preg_match(self::CVE_PATTERN, (string)$e['cve']));
			if ($shaped && self::isOurSource($source, $tree, $state)) { return true; }
			$passed++;
			if (!$shaped) { $malformed++; }
			return false;
		};
		$c['build'] = array_values(array_filter($c['build'], $ours));
		$c['recipes'] = array_values(array_filter((array)($c['recipes'] ?? array()), $ours));
		if ($passed) {
			$said[] = 'passed over ' . $passed . ' entr' . ($passed === 1 ? 'y' : 'ies') . ' of the watch\'s list that name' . ($passed === 1 ? 's' : '') . ' no package of ours';
		}
		if ($malformed) {
			$state['malformed'] = array('count' => $malformed, 'at' => $now);
		} elseif ($now - (int)($state['malformed']['at'] ?? 0) > self::MALFORMED_KEEP) {
			unset($state['malformed']);
		}
		// 2a. An automatic build Ubuntu has caught up with is retired, with no
		// person in it: the watch says retire (every fix is in Ubuntu's build),
		// each fix the tracker trails on is one the watch holds as verified (so
		// it is not built again), and every machine that reports the build has
		// handed it back. It leaves the set, which goes to every machine at once.
		$auto_root_retire = (string)($opts['auto_dir'] ?? self::AUTO_DIR);
		foreach ((array)($c['recipes'] ?? array()) as $r) {
			$source = (string)$r['source'];
			$line = $state['automatic'][$source] ?? null;
			if ($r['action'] !== 'retire' || $line === null || (string)$line['version'] !== (string)$r['version']) {
				continue;
			}
			$held_verified = true;
			foreach ((array)($r['tracker_behind'] ?? array()) as $cve) {
				if (!isset($watch['verified'][$source . ' ' . $cve])) { $held_verified = false; }
			}
			if (!$held_verified || !self::everyMachineHandedBack($opts['nodes'] ?? UpstreamFixWatch::node_summary(), $source, $now)) {
				continue;
			}
			unset($state['automatic'][$source]);
			self::removeTree($auto_root_retire . '/' . $source);
			self::removeTree(self::keptRecipes($auto_root_retire, $source));
			$state['retired'][$source] = array('version' => (string)$line['version'], 'ubuntu' => (string)$r['newest'], 'at' => $now);
			$said[] = 'retired ' . $source . ' ' . $line['version'] . ': Ubuntu\'s ' . $r['newest'] . ' carries its fixes and every machine has gone back to it';
		}
		// A stuck CVE the watch no longer asks for (Ubuntu released it, it is no
		// longer high, or its package is not watched) is not waiting for anyone.
		if ($watch) {
			$asked = array();
			foreach ($c['build'] as $u) { $asked[$u['source'] . ' ' . $u['cve']] = true; }
			foreach ($state['attempts'] as $k => $a) {
				if (in_array($a['status'] ?? '', array('needs_person', 'waiting_release', 'in_ubuntu'), true) && !isset($asked[$k])) {
					unset($state['attempts'][$k]);
					$said[] = 'dropped ' . $k . ': the watch no longer asks for it';
				}
			}
			// One that Ubuntu's build was seen to have is kept on record until its
			// tracker says so too: the watch's list of the package, just read, no
			// longer holds it. (Not once the watch no longer asks: it does not
			// while it knows of a recipe of ours that carries it.)
			foreach (array_keys((array)($state['settled'] ?? array())) as $k) {
				list($source, $cve) = explode(' ', $k, 2);
				$list = $watch['sources'][$source] ?? null;
				if (is_array($list) && ($list['error'] ?? '') === '' && !isset($list['unfixed'][$cve])) { unset($state['settled'][$k]); }
			}
			// The question, and a person's answer to it, stand only while every
			// hole the new build was to close is still asked for.
			foreach ($state['would_lose'] as $source => $q) {
				foreach ((array)($q['new'] ?? array()) as $cve) {
					if (!isset($asked[$source . ' ' . $cve])) { unset($state['would_lose'][$source]); }
				}
			}
		}
		$new = array();
		foreach ($c['build'] as $u) {
			if (!isset($state['notified']['found ' . $u['source'] . ' ' . $u['cve']])) {
				$new[] = $u;
			}
		}
		// Tried once per CVE; one that needed a person is tried again when what
		// could change its outcome changed: the source's key file, the upstream
		// list, the runner (RETRY_GENERATION), what the advisory says of its
		// CVEs, or the day (a tag upstream publishes later). Not on every release.
		$release = (string)($opts['release'] ?? trim((string)@file_get_contents($site . '/public_html/VERSION')));
		// A built fix is one only while the build on offer names it. One that is
		// gone from it (a person had it built without, a build of the release's
		// own took its place) is tried again, unless its own build was pulled
		// back: that waits for a person's Try again.
		$offered = PackageFixChannel::merge($tree, $state['automatic'], $state['withdrawn']);
		$by_source = array();
		$inputs = array();
		$undated = array();
		foreach ($c['build'] as $u) {
			$items = array_values(array_filter($c['build'], function ($x) use ($u) { return $x['source'] === $u['source']; }));
			$inputs[$u['source']] = $inputs[$u['source']] ?? self::retryInputs($site, $u['source'], $opts, $items, $watch, $now);
			$undated[$u['source']] = $undated[$u['source']] ?? self::retryInputs($site, $u['source'], $opts, $items, $watch, $now, false);
			$a = $state['attempts'][$u['source'] . ' ' . $u['cve']] ?? null;
			// A build the machine ended is not begun again because the day
			// changed: a new day gives it no more memory or time. It is tried
			// again when the rest of its inputs change, or a person asks.
			$stale = isset($a['inputs_undated'])
				? (string)$a['inputs_undated'] !== $undated[$u['source']]
				: (string)($a['inputs'] ?? '') !== $inputs[$u['source']];
			$lapsed = self::builtStanding($a, $u['source'], $u['cve'], $offered, $state) === 'lapsed';
			// One that has just left the set is tried at once, then daily: a build
			// the set did not take (a person's is higher) is not made every run.
			$left_set = $lapsed && ($a['offer'] ?? '') !== (string)($offered[$u['source']]['version'] ?? '');
			if ($a === null || $left_set || (($lapsed || in_array($a['status'] ?? '', array('needs_person', 'waiting_release', 'in_ubuntu'), true)) && $stale)) {
				$by_source[$u['source']][$u['cve']] = $u;
			}
		}
		$news = array();
		foreach ($by_source as $source => $cves) {
			$state = self::attempt($state, $site, $source, $cves, $watch, $now,
				array('held' => self::cvesOf($offered, $source), 'offer' => (string)($offered[$source]['version'] ?? ''), 'tree_lines' => $tree)
					+ $opts + array('inputs' => $inputs[$source], 'inputs_undated' => $undated[$source]), $said, $news);
		}
		// In Ubuntu's build, but machines still on an older build of ours,
		// which lacks it: not settled until they hand it back (reviewer2 B2).
		// One that build closes itself is closed on them either way.
		foreach ($c['build'] as $u) {
			if (($state['attempts'][$u['source'] . ' ' . $u['cve']]['status'] ?? '') !== 'in_ubuntu'
					|| isset($state['settled'][$u['source'] . ' ' . $u['cve']])) { continue; }
			$held = UpstreamFixWatch::heldOnOurs($watch, $u['source'], $now);
			if (!$held) { continue; }
			if (!isset($news[$u['source']])) { $news[$u['source']] = array('outcome' => 'in_ubuntu_held', 'cves' => array()); }
			$news[$u['source']]['in_ubuntu_held'][] = $u['cve'];
			$news[$u['source']]['held'] = $held;
			if ($news[$u['source']]['outcome'] === 'in_ubuntu_held') { $news[$u['source']]['cves'][] = $u['cve']; }
		}
		// One email for the run: what is new and what came of each package's
		// attempt, after the attempt, so it never says "handled" and then
		// "a person is needed" a minute later.
		foreach ($news as $source => $n) {
			// Waiting for upstream's release is told once, and again only when what waits changes.
			if (($n['outcome'] ?? '') === 'waiting' || !empty($n['waiting'])) {
				$wkey = 'waiting ' . $source . ' ' . implode(',', self::sorted(array_keys((array)$n['waiting'])));
				$has_new = (bool)array_filter($new, function ($u) use ($source) { return $u['source'] === $source; });
				if (($n['outcome'] ?? '') === 'waiting' && empty($n['left']) && isset($state['notified'][$wkey]) && !$has_new) {
					unset($news[$source]);
					continue;
				}
				$state['notified'][$wkey] = $now;
			}
			if (($n['outcome'] ?? '') === 'in_ubuntu_held') {
				// Told once, and again only when what is held changes.
				$key = 'in_ubuntu_held ' . $source . ' ' . implode(',', self::sorted($n['cves']));
				$has_new = (bool)array_filter($new, function ($u) use ($source) { return $u['source'] === $source; });
				if (isset($state['notified'][$key]) && !$has_new) {
					unset($news[$source]);
					continue;
				}
				$state['notified'][$key] = $now;
			}
			if (($n['outcome'] ?? '') === 'needs_person') {
				$key = 'needs_person ' . $source . ' ' . $n['step'] . ' ' . implode(',', self::sorted($n['cves']))
					. (!empty($n['lost']) ? ' without ' . implode(',', self::sorted(array_keys($n['lost']))) : '');
				$has_new = (bool)array_filter($new, function ($u) use ($source) { return $u['source'] === $source; });
				if (isset($state['notified'][$key]) && !$has_new) {
					unset($news[$source]);
					continue;
				}
				$state['notified'][$key] = $now;
			}
			if (!empty($n['left'])) {
				$state['notified']['needs_person ' . $source . ' finding the fix ' . implode(',', self::sorted(array_keys($n['left'])))] = $now;
			}
		}
		// A fix Ubuntu's build already carries is no news: noted as told, never mailed.
		$new = array_values(array_filter($new, function ($u) use (&$state, $now) {
			if (($state['attempts'][$u['source'] . ' ' . $u['cve']]['status'] ?? '') === 'in_ubuntu') {
				$state['notified']['found ' . $u['source'] . ' ' . $u['cve']] = $now;
				return false;
			}
			return true;
		}));
		if ($new || $news) {
			$soak = (int)($opts['soak_hours'] ?? self::soakHours());
			call_user_func($dispatch, self::SIGNAL_NEWS, self::newsMessage($new, $news, $state, $c['build'], $soak));
			foreach ($new as $u) {
				$state['notified']['found ' . $u['source'] . ' ' . $u['cve']] = $now;
			}
			$said[] = 'told of ' . count($new) . ' new fix(es) and ' . count($news) . ' package outcome(s)';
		}

		$channel = $opts['channel_state'] ?? PackageFixChannel::state();
		$channel_set = (string)($channel['set'] ?? '');
		// The sites named to take a set while it is tested; a file that cannot be
		// read stops the run here, before anything is issued without them.
		$test_sites = array_values((array)($opts['test_sites'] ?? PackageFixChannel::testSites()));
		// The publisher's own machine is the one that waits for the named
		// sites: named itself it would be waited for and never seen.
		$own_host = $test_sites ? DeploymentHelper::normalizeDeploymentHost((string)($opts['own_host'] ?? Globalvars::get_instance()->get_setting('webDir'))) : '';
		if ($own_host !== '' && in_array($own_host, $test_sites, true)) {
			throw new Exception($own_host . ' is this site, and ' . PackageFixChannel::TEST_SITES_FILE . ' names it as a test site: '
				. 'this machine takes a fix only after the named sites have tried it. Take that line out');
		}
		// One list for the whole run: what is issued and what the soak is judged on.
		$opts['test_sites'] = $test_sites;
		$issue = $opts['issue'] ?? function ($lines, $withdrawn, $wide) use ($site, $test_sites) {
			return PackageFixChannel::issue($site, $lines, $withdrawn, $wide, array('test_sites' => $test_sites));
		};
		$send = function (array $lines, bool $wide) use (&$state, $issue, &$said, &$channel_set) {
			$r = call_user_func($issue, $lines, $state['withdrawn'], $wide);
			if (($r['status'] ?? '') !== 'issued') {
				throw new Exception($r['message'] ?? 'the channel could not be issued');
			}
			$said[] = $r['message'];
			$channel_set = PackageFixChannel::setHash($lines, $state['withdrawn']);
			return $r;
		};

		// 3a. A new withdrawal goes to every machine at once, whatever soaks:
		// the set every machine has, less what is withdrawn.
		// The set every machine has: as recorded, else as served wide, else the
		// tree's own: never an empty set because the record was lost (B24).
		if (!is_array($state['wide_lines'] ?? null)) {
			$wide_ours = array_key_exists('served_wide', $opts) ? $opts['served_wide'] : PackageFixChannel::served(PackageFixChannel::wideDir($site));
			$state['wide_lines'] = is_array($wide_ours['lines'] ?? null) ? $wide_ours['lines'] : $tree;
		}
		$wide_lines = $state['wide_lines'];
		// A machine installed from a newer release refuses a channel issued
		// before it: issue again once this tree's release moves (B23).
		// The release as it is now: a build earlier in this run can outlast an
		// upgrade. The copy that matters is the one mirrors pass on (channel-wide/).
		$release = (string)($opts['release'] ?? trim((string)@file_get_contents($site . '/public_html/VERSION')));
		$older = function ($ch) use ($release) {
			$r = (string)($ch['release'] ?? '');
			return is_array($ch) && preg_match('/^\d+\.\d+\.\d+$/', $release) && preg_match('/^\d+\.\d+\.\d+$/', $r) && version_compare($r, $release, '<');
		};
		// The names travel in the signed CHANNEL: a set served under other names
		// is issued again, so a site named (or no longer named) learns it.
		$renamed = function ($ch) use ($test_sites) {
			return is_array($ch) && array_values((array)($ch['test_sites'] ?? array())) != $test_sites;
		};
		// From root's own record. What is served is the web user's to change: an
		// old release written there would have a set issued on every run, each
		// with an entry in the public log. It is asked only where the record
		// does not say (one made before the record held it).
		$last = isset($channel['release']) ? $channel
			: (array_key_exists('served_channel', $opts) ? $opts['served_channel'] : PackageFixChannel::read(PackageFixChannel::dir($site)));
		$last_wide = is_array($channel['last_wide'] ?? null) ? $channel['last_wide']
			: (array_key_exists('served_wide', $opts) ? $opts['served_wide'] : PackageFixChannel::read(PackageFixChannel::wideDir($site)));
		$stale = $older($last_wide) || $older($last) || $renamed($last_wide) || $renamed($last);
		if (($state['wide_withdrawn'] ?? array()) != $state['withdrawn'] || $stale) {
			$wide_set = PackageFixChannel::merge($wide_lines, array(), $state['withdrawn']);
			$send($wide_set, true);
			$state = self::nowWide($state, $wide_set);
			$wide_lines = $wide_set;
			if (isset($state['soak'])) {
				foreach ($state['withdrawn'] as $source => $versions) {
					if (in_array($state['soak']['sources'][$source] ?? null, (array)$versions, true)) {
						unset($state['soak']['sources'][$source]);
					}
				}
				if (empty($state['soak']['sources'])) { unset($state['soak']); }
			}
		}

		// 3b. The whole set, when it changed: a new or changed fix to the test
		// machines first; only removals go to every machine.
		$set = PackageFixChannel::merge($tree, $state['automatic'], $state['withdrawn']);
		$hash = PackageFixChannel::setHash($set, $state['withdrawn']);
		if ($channel_set !== $hash) {
			$adds = self::changedLines($wide_lines, $set);
			$wide = $adds === array();
			$r = $send($set, $wide);
			if ($wide) {
				$state = self::nowWide($state, $set);
				unset($state['soak']);
			} else {
				// A fix already soaking at the same build keeps its clock.
				$held = array();
				foreach ((array)($state['soak']['held'] ?? array()) as $k => $t) {
					$source = explode('|', $k, 2)[1] ?? '';
					if (($state['soak']['sources'][$source] ?? null) === ($adds[$source] ?? '')) { $held[$k] = $t; }
				}
				// What keeps soaking at the same build keeps the soak's start, so
				// an incident opened since then still counts (B28).
				// The soak starts when the set is sent, not when the run began: a
				// build of hours sits between the two in the run that made the fix.
				$started = isset($opts['clock']) ? (int)call_user_func($opts['clock']) : ($opts['now'] ?? time());
				if (isset($state['soak']['started']) && array_intersect_assoc($adds, (array)($state['soak']['sources'] ?? array()))) {
					$started = (int)$state['soak']['started'];
				}
				$state['soak'] = array('serial' => (int)$r['serial'], 'started' => $started, 'set' => $hash, 'sources' => $adds, 'held' => $held,
					'refused' => (array)($state['soak']['refused'] ?? array()));
			}
			return;
		}

		// 4. The soak.
		if (isset($state['soak']) && ($state['soak']['set'] ?? '') === $hash) {
			$state = self::soak($state, $set, $now, $opts, $said, $dispatch, $send);
		}
	}

	/**
	 * Whether every machine reporting a fix of this source has handed it back
	 * to Ubuntu's build, and at least one has. A row not handed back (a machine
	 * still on ours, or a container host keeping it for its containers' base)
	 * holds the retirement. A machine silent past SILENT_SECONDS is not waited
	 * for: when it returns, the fix is gone from the set and it takes Ubuntu's.
	 */
	public static function everyMachineHandedBack(array $nodes, string $source, int $now): bool {
		$rows = 0;
		foreach ($nodes as $n) {
			if ($now - (int)($n['reported_at'] ?? 0) > self::SILENT_SECONDS) { continue; }
			foreach ((array)($n['fixes'] ?? array()) as $f) {
				if (($f['source'] ?? '') !== $source) { continue; }
				if (($f['handed_back'] ?? null) === null) { return false; }
				$rows++;
			}
		}
		return $rows > 0;
	}

	private static function isSourceName(string $source): bool {
		return preg_match(self::SOURCE_PATTERN, $source) === 1;
	}

	/**
	 * Whether $source is a package we make fixes for: one the watch's own list
	 * names, one the release's fixes/ACTIVE ($tree) carries, or one root's own
	 * record holds a build of. Never by what is served or stored: both are the
	 * web user's to write. Pure.
	 */
	public static function isOurSource(string $source, array $tree, array $state): bool {
		return self::isSourceName($source) && (in_array($source, UpstreamFixWatch::WATCHED_SOURCES, true)
			|| isset($tree[$source]) || isset($state['automatic'][$source]));
	}

	/** Try one package: find and write the recipe, then build it. */
	private static function attempt(array $state, string $site, string $source, array $cves, array $watch, int $now, array $opts, array &$said, array &$news): array {
		// The name becomes a folder root copies and removes.
		if (!self::isSourceName($source)) {
			throw new Exception('a name that is no package name was asked for');
		}
		$inputs = (string)($opts['inputs'] ?? '');
		// CVEs the release Ubuntu's build is on already carries: recorded as such, never marked otherwise.
		$in_ubuntu = array();
		// Set when this attempt stops because the machine ended its build.
		$cut_stop = false;
		// The earlier holes a person said to go on without, and those this build would open.
		$question = (array)($state['would_lose'][$source] ?? array());
		$without = array();
		$for = array();
		if (!empty($question['agreed'])) {
			$without = array_keys((array)$question['lost']);
			$for = (array)($question['new'] ?? array());
		} else {
			unset($state['would_lose'][$source]);
		}
		$lost = array();
		$w = array();
		$mark = function (array $state, string $status, string $step, string $reason) use ($source, $cves, $now, $inputs, &$in_ubuntu) {
			foreach (array_keys(array_diff_key($cves, $in_ubuntu)) as $cve) {
				$state['attempts'][$source . ' ' . $cve] = array('status' => $status, 'step' => $step, 'reason' => $reason, 'at' => $now, 'inputs' => $inputs);
			}
			return $state;
		};
		// Each hole asked for that the recipe cannot carry, by itself: one whose
		// release is not out yet waits for it, any other is a person's.
		$waiting = array();
		$left = array();
		$owed = function (array $state, array $w, array $list) use ($source, $now, $inputs, &$waiting, &$left) {
			foreach ($list as $cve) {
				$a = array('status' => 'needs_person', 'step' => 'finding the fix', 'reason' => (string)($w['failed'][$cve] ?? 'no upstream commit found'));
				if (isset($w['waiting'][$cve])) {
					$waiting[$cve] = (string)$w['waiting'][$cve];
					$a = array('status' => 'waiting_release', 'step' => 'waiting for upstream\'s release',
						'reason' => 'upstream fixes it in ' . $waiting[$cve] . ', which it has not released yet', 'release' => $waiting[$cve]);
				} else {
					$left[$cve] = $a['reason'];
				}
				$state['attempts'][$source . ' ' . $cve] = $a + array('at' => $now, 'inputs' => $inputs);
			}
			return $state;
		};
		// The automatic recipe as it stands is that of the build on offer, never
		// one of a build pulled back: its patches would be carried on. It is
		// kept under its build's version: put back if the next build fails, so
		// its fixes are never dropped (B21), or is withdrawn.
		$auto_root = (string)($opts['auto_dir'] ?? self::AUTO_DIR);
		$auto_dir = $auto_root . '/' . $source;
		$kept = self::keptRecipes($auto_root, $source);
		$standing = (string)($state['automatic'][$source]['version'] ?? '');
		$prev = $kept . '/' . ($standing !== '' ? $standing : 'unnamed');
		if (in_array(PackageFixRecipeWriter::versionIn($auto_dir), (array)($state['withdrawn'][$source] ?? array()), true)) {
			self::removeTree($auto_dir);
			if ($standing !== '' && is_dir($prev)) {
				@rename($prev, $auto_dir);
			}
		}
		foreach (glob($kept . '/*', GLOB_ONLYDIR) ?: array() as $d) {
			if (!in_array(basename($d), array($standing, $state['wide_lines'][$source]['version'] ?? '', $state['before'][$source]['version'] ?? ''), true)) {
				self::removeTree($d);
			}
		}
		// Not over the kept copy with a recipe whose build was ended before it
		// finished: that one is no build's.
		if (is_dir($auto_dir) && (!is_dir($prev) || PackageFixRecipeWriter::versionIn($auto_dir) === $standing)) {
			self::removeTree($prev);
			self::copyTree($auto_dir, $prev);
		}
		try {
			$want = array();
			foreach ($cves as $cve => $u) {
				$want[$cve] = array('fixed_in' => (string)($u['fixed_in'] ?? '')) + UpstreamFixWatch::adviceFor($watch, $cve);
			}
			// What a build of ours recorded of its patches, by its version, from root's own copy of it.
			$lines = array($state['automatic'][$source] ?? null, $state['wide_lines'][$source] ?? null, $state['before'][$source] ?? null, $opts['tree_lines'][$source] ?? null);
			$prints = $opts['fingerprints'] ?? array(PackageFixPublisher::class, 'fingerprints');
			$recorded = function (string $version) use ($lines, $prints) {
				foreach ($lines as $line) {
					if (is_array($line) && ($line['version'] ?? '') === $version) { return (array)call_user_func($prints, $line); }
				}
				return array();
			};
			$settled = array();
			foreach ((array)($state['settled'] ?? array()) as $k => $was) {
				if (strtok($k, ' ') === $source) { $settled[substr($k, strlen($source) + 1)] = (array)$was; }
			}
			$write = $opts['write'] ?? function ($source, $want, $keep) use ($state) {
				return PackageFixRecipeWriter::write($source, $want, $keep + array(
					'ubuntu_version' => PackageFixRecipeWriter::newestUbuntuVersion($source),
					'min_revision'   => self::maxRevision($state, $source),
					'withdrawn_revision' => self::withdrawnRevision($state, $source),
					'withdrawn'      => (array)($state['withdrawn'][$source] ?? array()),
				));
			};
			try {
				$w = call_user_func($write, $source, $want, array('held' => (array)($opts['held'] ?? array()), 'without' => $without, 'for' => $for,
					'settled' => $settled, 'fingerprints' => $recorded, 'watch_state' => $watch));
			} catch (\Throwable $e) {
				throw new PackageFixAutoStop('finding the fix', $e->getMessage());
			}
			// Already in the upstream release Ubuntu's build is on (Ubuntu's
			// tracker trails it): nothing to build, nothing to tell, no one needed.
			// One our build closed and Ubuntu's now does is kept on record with that
			// build, so it is not looked for again while the tracker trails.
			foreach ((array)($w['settled'] ?? array()) as $cve => $was) { $state['settled'][$source . ' ' . $cve] = $was; }
			$in_ubuntu = array_intersect_key((array)($w['in_ubuntu'] ?? array()), $cves);
			foreach ($in_ubuntu as $cve => $why) {
				$state['attempts'][$source . ' ' . $cve] = array('status' => 'in_ubuntu', 'step' => 'nothing to build',
					'reason' => (string)$why, 'at' => $now, 'inputs' => $inputs);
			}
			if (($w['status'] ?? '') === 'in_ubuntu') {
				$said[] = $source . ': Ubuntu\'s build already carries ' . implode(', ', array_keys($in_ubuntu));
				return $state;
			}
			// Upstream fixes it in a release it has not put out: nothing to build
			// yet; looked for again daily (retryInputs), built once it is out.
			if (($w['status'] ?? '') === 'waiting') {
				$state = $owed($state, $w, array_keys(array_diff_key($cves, $in_ubuntu)));
				$news[$source] = array('outcome' => 'waiting', 'cves' => array_keys($waiting), 'waiting' => $waiting, 'left' => $left);
				$said[] = $source . ': waiting for upstream\'s ' . implode(', ', array_unique(array_values($waiting)));
				return $state;
			}
			if (($w['status'] ?? '') === 'failed') {
				$reasons = array();
				foreach ((array)($w['failed'] ?? array()) as $cve => $why) { $reasons[] = $cve . ': ' . $why; }
				throw new PackageFixAutoStop('finding the fix', implode('; ', $reasons) ?: 'the recipe could not be written');
			}
			// A build with this fix would open a hole the one on offer closes:
			// nothing is built, and a person says which it is to be.
			if (($w['status'] ?? '') === 'would_lose') {
				$lost = array_map('strval', (array)($w['lost'] ?? array()));
				$reasons = array();
				foreach ($lost as $cve => $why) { $reasons[] = $cve . ': ' . $why; }
				throw new PackageFixAutoStop(self::STEP_KEEPING, 'the build on offer closes ' . implode(', ', array_keys($lost))
					. ', and one with this fix would open ' . (count($lost) === 1 ? 'it' : 'them') . ' again. ' . implode('; ', $reasons));
			}
			// Nothing written and no automatic recipe: a person's recipe already
			// carries what was asked (the writer started from it).
			$dir = (string)($w['dir'] ?? '');
			if (($w['status'] ?? '') === 'unchanged' && $dir !== '' && !is_file($dir . '/RECIPE')) {
				$state = $mark($state, 'carried', 'write', 'a person\'s recipe already carries it');
				$news[$source] = array('outcome' => 'carried', 'cves' => array_keys($cves));
				$said[] = $source . ': a person\'s recipe already carries it';
				return $state;
			}
			$build = $opts['build'] ?? function ($source) use ($site) { return PackageFixPublisher::buildRecipe($site, self::AUTO_DIR, $source); };
			$note_file = self::buildingFile($opts);
			$cut = (int)($state['cut_short'][$source]['count'] ?? 0);
			try {
				if ($cut >= self::CUT_SHORT_LIMIT) {
					$cut_stop = true;
					// The next try (when what could change the outcome changed) gets one build, not two.
					$state['cut_short'][$source]['count'] = self::CUT_SHORT_LIMIT - 1;
					throw new Exception('the build was ended before it finished, ' . $cut . ' times running (the last began '
						. gmdate('Y-m-d H:i', (int)($state['cut_short'][$source]['started'] ?? 0)) . ' UTC): the machine stopped it, '
						. 'most often the kernel ending a build process for want of memory, or the run\'s time limit. '
						. 'Busiest programs on this machine\'s page lists what the kernel ended');
				}
				if ($note_file !== '') {
					PackageFixChannel::writeStateFile($note_file, array('source' => $source, 'cves' => array_keys($cves), 'started' => $now, 'cut' => $cut));
				}
				try {
					$line = call_user_func($build, $source);
				} finally {
					// It ended, whatever came of it.
					if ($note_file !== '') {
						@unlink($note_file);
					}
					unset($state['cut_short'][$source]);
				}
			} catch (\Throwable $e) {
				// Its patches must not be carried into the next fix's recipe: the
				// recipe the shipped build was made from goes back (B21).
				if ($dir !== '' && strpos($dir, $auto_root . '/') === 0) {
					self::removeTree($dir);
					if (is_dir($prev)) {
						@rename($prev, $dir);
					}
				}
				// Built on upstream's release because no commit fitted: say why
				// the commits did not, too, not only why the release failed.
				$why = $e->getMessage();
				if (($w['fallback'] ?? null) === 'upstream_release' && !empty($w['failed'])) {
					$why = 'upstream\'s fix commits did not fit (' . implode('; ', array_map(function ($c, $y) { return $c . ': ' . $y; },
						array_keys((array)$w['failed']), (array)$w['failed'])) . '), so upstream\'s fixed release was tried, and: ' . $why;
				}
				throw new PackageFixAutoStop(self::STEP_BUILDING, $why);
			}
			if (in_array((string)($line['version'] ?? ''), (array)($state['withdrawn'][$source] ?? array()), true)) {
				throw new PackageFixAutoStop(self::STEP_BUILDING, 'the build came out as ' . $line['version'] . ', a version already withdrawn');
			}
			$state['automatic'][$source] = $line;
			unset($state['would_lose'][$source]);
			$state = $mark($state, 'built', 'build', ($w['fallback'] ?? null) === 'upstream_release'
				? 'built on upstream\'s fixed release' : 'built with upstream\'s fix commit');
			foreach (array_keys(array_diff_key($cves, $in_ubuntu)) as $cve) {
				$state['attempts'][$source . ' ' . $cve]['version'] = (string)$line['version'];
				$state['attempts'][$source . ' ' . $cve]['offer'] = (string)($opts['offer'] ?? '');
			}
			// A CVE the writer could not carry is still owed; say so. Built on
			// upstream's fixed release, the release carries every one.
			// One email for the package, listing each fix it could not carry.
			$state = $owed($state, $w, ($w['fallback'] ?? null) === 'upstream_release' ? array()
				: array_keys(array_intersect_key((array)($w['failed'] ?? array()), $cves)));
			$news[$source] = array('outcome' => 'built', 'cves' => array_values(array_diff(array_keys($cves), array_keys($left), array_keys($waiting), array_keys($in_ubuntu))),
				'version' => (string)$line['version'], 'left' => $left, 'waiting' => $waiting,
				'in_ubuntu' => array_keys((array)($w['in_ubuntu'] ?? array())), 'without' => array_keys((array)($w['lost'] ?? array())));
			$said[] = 'built ' . $source . ' ' . $line['version']
				. (!empty($w['in_ubuntu']) ? ', on Ubuntu\'s build that already carries ' . implode(', ', array_keys($w['in_ubuntu'])) : '')
				. (!empty($w['lost']) ? ', without the fix for ' . implode(', ', array_keys($w['lost'])) . ' (a person\'s choice)' : '');
		} catch (PackageFixAutoStop $e) {
			// The servers stay on our older build, which has other fixes: what
			// Ubuntu's newer one closes is as open on them as the rest, unless
			// ours closes it too.
			$held = (array)($opts['held'] ?? array());
			if ($e->step === self::STEP_BUILDING && $held) { $in_ubuntu = array_intersect_key($in_ubuntu, array_flip($held)); }
			$state = $mark($state, 'needs_person', $e->step, $e->getMessage());
			$stuck = array_keys(array_diff_key($cves, $in_ubuntu));
			if ($lost) {
				// What is asked is between the two: a hole the new build could not
				// carry either is no part of it.
				$state = $owed($state, $w, array_values(array_diff($stuck, (array)($w['carried'] ?? array()))));
				$stuck = array_values(array_intersect($stuck, (array)($w['carried'] ?? array())));
				$state['would_lose'][$source] = array('lost' => $lost, 'new' => $stuck, 'at' => $now);
			}
			if ($cut_stop) {
				foreach ($stuck as $cve) {
					$state['attempts'][$source . ' ' . $cve]['inputs_undated'] = (string)($opts['inputs_undated'] ?? '');
				}
			}
			if ($stuck) {
				$news[$source] = array('outcome' => 'needs_person', 'cves' => $stuck, 'step' => $e->step, 'why' => $e->getMessage(),
					'lost' => $lost, 'left' => $left, 'waiting' => $waiting, 'in_ubuntu' => array_values(array_intersect($stuck, array_keys((array)($w['in_ubuntu'] ?? array())))),
					'earlier' => array_values(array_intersect($held, (array)($w['carried'] ?? array()))));
			}
			$said[] = $source . ': stopped at ' . $e->step;
		}
		return $state;
	}

	/**
	 * The soak check; promotes or withdraws. A machine's row for a soaking fix
	 * is one of: holding it (installed at that version), waiting (not yet, or
	 * its download failed), refused (apt refused the source), or out of it (a
	 * container host taking it only for its containers' base, a machine that
	 * handed it back or runs a newer Ubuntu build): those never hold the soak.
	 * Another machine that takes only its own served copy of the channel (it
	 * holds a signing key, or passes releases on) is out of the soak altogether:
	 * it never takes the set being tested. This plane's own machine is not one.
	 *
	 * With test sites named (PackageFixChannel::testSites()) it is the other
	 * way about: a named site's machine is in the soak though it passes
	 * releases on, since it serves itself the set being tested; this plane's
	 * own machine is out, since it then takes only what every machine has; and
	 * a named site no server here reports as is waited for, so a fix never goes
	 * to every machine untried.
	 */
	private static function soak(array $state, array $set, int $now, array $opts, array &$said, callable $dispatch, callable $send): array {
		$soak = $state['soak'];
		$soak['held'] = is_array($soak['held'] ?? null) ? $soak['held'] : array();
		$soak['refused'] = is_array($soak['refused'] ?? null) ? $soak['refused'] : array();
		$nodes = $opts['nodes'] ?? UpstreamFixWatch::node_summary();
		$fail_info = isset($opts['failures']) ? call_user_func($opts['failures'], (int)$soak['started']) : self::soakFailures((int)$soak['started']);
		// A plain list is every node failing (tests); otherwise failing, and the
		// nodes the plane could not reach whose own report says the site answers.
		$failing = array_key_exists('failing', $fail_info) ? (array)$fail_info['failing'] : $fail_info;
		$unreachable = (array)($fail_info['unreachable'] ?? array());
		$holding = array();
		$waiting = array();
		$bad = array();
		$refused_now = array();
		// step()'s list: the one the set was issued under.
		$test_sites = array_values((array)($opts['test_sites'] ?? array()));
		$named_seen = array();
		$named_silent = array();
		foreach ($nodes as $n) {
			$host = DeploymentHelper::normalizeDeploymentHost((string)($n['host'] ?? ''));
			$named = $host !== '' && in_array($host, $test_sites, true);
			if ($test_sites && !empty($n['own'])) {
				$said[] = $n['name'] . ' is left out of the soak: the named test sites try a fix first, and this machine takes it once it has gone to every machine';
				continue;
			}
			$fresh = (int)($n['reported_at'] ?? 0) >= $now - self::FRESH_REPORT_SECONDS;
			if ((int)($n['reported_at'] ?? 0) < $now - self::SILENT_SECONDS) {
				$holds = false;
				foreach ($n['fixes'] ?? array() as $f) {
					if (($soak['sources'][$f['source']] ?? null) === $f['version'] && !empty($f['installed'])) { $holds = true; }
				}
				if (!$holds && $named) {
					// A named site is never left out: it is waited for, and said to be quiet.
					$named_silent[$host] = $n['name'];
					continue;
				}
				if (!$holds) {
					$said[] = $n['name'] . ' is left out of the soak: no report in a day, and it holds none of the builds';
					continue;
				}
			}
			if (($n['channel_role'] ?? null) !== null && empty($n['own']) && !$named) {
				$said[] = $n['name'] . ' is left out of the soak: it takes only its own copy of the fixes, never a set being tested here';
				continue;
			}
			if ($named) {
				$named_seen[$host] = true;
			}
			// A machine that has not taken this set yet: its rows are the old
			// set's, so it is waited for on every soaking fix (B27).
			if (isset($n['channel']) && is_int($n['channel']) && $n['channel'] < (int)$soak['serial']) {
				foreach (array_keys($soak['sources']) as $source) {
					$waiting[$source][] = $n['name'] . ' (has not taken this set yet)';
				}
				continue;
			}
			foreach ($n['fixes'] ?? array() as $f) {
				$want = $soak['sources'][$f['source']] ?? null;
				if ($want === null || !empty($f['for_base']) || ($f['handed_back'] ?? null) !== null || ($f['ahead_of_build'] ?? null) !== null) {
					continue;
				}
				$key = (int)$n['id'] . '|' . $f['source'];
				if ($f['version'] === $want && $f['installed']) {
					$soak['held'][$key] = $soak['held'][$key] ?? $now;
					if (in_array((int)$n['id'], $failing, true)) {
						$bad[$f['source']][] = $n['name'];
					} elseif (isset($unreachable[(int)$n['id']])) {
						$waiting[$f['source']][] = $n['name'] . ' (' . $unreachable[(int)$n['id']] . ')';
					} elseif (!$fresh) {
						$waiting[$f['source']][] = $n['name'] . ' (no report in two hours)';
					} else {
						$holding[$f['source']][] = $n['name'];
					}
				} elseif ($f['version'] === $want && !empty($f['source_refused']) && empty($f['fetch_failed'])) {
					// Counted once per report, not once per run (B22).
					$was = is_array($soak['refused'][$key] ?? null) ? $soak['refused'][$key] : array('n' => 0, 'at' => 0);
					$at = (int)($n['reported_at'] ?? 0);
					$refused_now[$key] = $at > (int)$was['at'] ? array('n' => (int)$was['n'] + 1, 'at' => $at) : $was;
					if ($refused_now[$key]['n'] >= self::REFUSED_RUNS) {
						$bad[$f['source']][] = $n['name'] . ' (apt refused its package source)';
					} else {
						$waiting[$f['source']][] = $n['name'];
					}
				} else {
					$waiting[$f['source']][] = $n['name'];
				}
			}
		}
		foreach ($test_sites as $host) {
			if (!isset($named_seen[$host])) {
				foreach (array_keys($soak['sources']) as $source) {
					$waiting[$source][] = isset($named_silent[$host])
						? $named_silent[$host] . ' (named as a test site; it has not reported in a day)'
						: $host . ' (named as a test site; no server on this dashboard reports as it)';
				}
			}
		}
		$soak['refused'] = $refused_now;
		$state['soak'] = $soak;
		if ($bad) {
			foreach ($bad as $source => $names) {
				$version = $soak['sources'][$source];
				$why = 'on the test machines, ' . implode(', ', array_unique($names)) . ' failed after taking it';
				$state = self::withdraw($state, $source, $version, $why, $now);
				$state = self::tellNeedsPerson($state, $source, self::cvesOf($set, $source), 'the test machines', $why
					. ' (a failed service, the site not answering, or its agent going quiet). It was pulled back from every server, and the test servers went back to the build before it',
					$now, $dispatch, false, 'was pulled back',
					'look at ' . implode(', ', array_unique($names)) . ' on its node page. If the problem had nothing to do with this build, press Try again for '
					. IncidentSourceFixAheadOfUbuntu::package_name($source) . ' on the Fleet Security page: it is built again and goes back to the test servers.');
				$said[] = 'withdrew ' . $source . ' ' . $version . ': ' . $why;
			}
			// The withdrawal goes out on the next run, to every machine at once (step 3a).
			return $state;
		}
		$hours = (int)($opts['soak_hours'] ?? self::soakHours());
		// The clock runs from the newest holder's install, not from the issue.
		$since = 0;
		$all_held = true;
		foreach ($soak['sources'] as $source => $version) {
			if (empty($holding[$source]) || !empty($waiting[$source])) {
				$all_held = false;
			}
			foreach ($soak['held'] as $k => $t) {
				if ((explode('|', $k, 2)[1] ?? '') === $source) { $since = max($since, (int)$t); }
			}
		}
		$done = $all_held && $since > 0 && $now - $since >= $hours * 3600;
		if (!$done) {
			// Twice the soak with a fix not held everywhere: tell a person, once.
			if ($now - (int)$soak['started'] >= 2 * $hours * 3600) {
				foreach ($soak['sources'] as $source => $version) {
					if ((!empty($holding[$source]) && empty($waiting[$source])) || isset($state['notified']['stuck ' . $source . ' ' . $version])) {
						continue;
					}
					$state['notified']['stuck ' . $source . ' ' . $version] = $now;
					$state = self::tellNeedsPerson($state, $source, self::cvesOf($set, $source), 'the test machines',
						$version . ' is not held on every test machine after ' . (2 * $hours) . ' hours'
						. (!empty($waiting[$source]) ? ' (waiting: ' . implode(', ', array_unique($waiting[$source])) . ')' : ' (none of them runs it)'),
						$now, $dispatch, true, 'is stuck on the test servers',
						'look at the waiting servers on their node pages: a build is promoted only once every test server that takes it reports it installed and healthy.');
				}
			}
			$waited = array();
			foreach ($waiting as $names) {
				$waited = array_merge($waited, $names);
			}
			$waited = array_values(array_unique($waited));
			$said[] = 'soaking serial ' . $soak['serial'] . ($since > 0 ? ' (' . round(($now - $since) / 3600, 1) . ' of ' . $hours . ' hours since the last install)' : ' (not installed yet)')
				. ($waited ? ', waiting for ' . implode(', ', $waited) : '');
			return $state;
		}
		$r = $send($set, true);
		$state = self::nowWide($state, $set);
		unset($state['soak']);
		$names = array();
		foreach ($soak['sources'] as $source => $version) {
			$names[] = IncidentSourceFixAheadOfUbuntu::package_name($source) . ' ' . $version;
		}
		call_user_func($dispatch, self::SIGNAL_ROLLED_OUT, array(
			'title' => 'Security fix rolled out: ' . implode(', ', $names),
			'body'  => 'It held on the test machines for ' . $hours . ' hours (' . implode('; ', array_map(function ($s, $n) {
				return IncidentSourceFixAheadOfUbuntu::package_name($s) . ': ' . implode(', ', array_unique($n));
			}, array_keys($holding), $holding)) . '). Every other machine takes it within the hour.',
			'link'  => self::LINK,
		));
		$said[] = 'rolled out serial ' . ($r['serial'] ?? '?') . ' to every machine';
		return $state;
	}

	/**
	 * $set is what every machine has from now on. The line each of its builds
	 * takes the place of is noted ('before'): what withdraw() goes back to.
	 */
	private static function nowWide(array $state, array $set): array {
		foreach ($set as $source => $line) {
			$was = $state['wide_lines'][$source] ?? null;
			if ($was === null) {
				unset($state['before'][$source]);
			} elseif ($was['version'] !== $line['version']) {
				$state['before'][$source] = $was;
			}
		}
		$state['before'] = array_intersect_key((array)($state['before'] ?? array()), $set);
		$state['wide_lines'] = $set;
		$state['wide_withdrawn'] = $state['withdrawn'];
		return $state;
	}

	/**
	 * Withdraw one build: never offered again, and machines holding it go back
	 * to the one before it. That is the build every machine has or, when it is
	 * that one which is withdrawn, the one it took the place of; with neither,
	 * or both withdrawn, the package is offered no build of ours. The recipe
	 * follows the line (attempt()).
	 */
	private static function withdraw(array $state, string $source, string $version, string $why, int $now): array {
		$state['withdrawn'][$source] = array_values(array_unique(array_merge((array)($state['withdrawn'][$source] ?? array()), array($version))));
		$sound = function ($line) use ($state, $source) {
			return is_array($line) && !in_array($line['version'] ?? '', $state['withdrawn'][$source], true);
		};
		$dropped = false;
		if (($state['automatic'][$source]['version'] ?? null) === $version) {
			unset($state['automatic'][$source]);
			$dropped = true;
		}
		if (($state['wide_lines'][$source]['version'] ?? null) === $version && $sound($state['before'][$source] ?? null)) {
			$state['wide_lines'][$source] = $state['before'][$source];
			unset($state['before'][$source]);
			$dropped = true;
		}
		if ($dropped && !isset($state['automatic'][$source]) && $sound($state['wide_lines'][$source] ?? null)) {
			$state['automatic'][$source] = $state['wide_lines'][$source];
		}
		$state['withdrawals'][] = array('source' => $source, 'version' => $version, 'why' => $why, 'at' => $now);
		$state['withdrawals'] = array_slice($state['withdrawals'], -50);
		return $state;
	}

	/**
	 * Tell a person about a build already out on the test machines (withdrawn,
	 * or stuck there), once per package, step and set of CVEs.
	 */
	private static function tellNeedsPerson(array $state, string $source, array $cves, string $step, string $why, int $now, callable $dispatch, bool $force = false, string $headline = 'could not be finished automatically', string $todo = ''): array {
		$cves = self::sorted($cves);
		$key = 'needs_person ' . $source . ' ' . $step . ' ' . implode(',', $cves);
		if (isset($state['notified'][$key]) && !$force) {
			return $state;
		}
		$state['notified'][$key] = $now;
		$name = IncidentSourceFixAheadOfUbuntu::package_name($source);
		call_user_func($dispatch, self::SIGNAL_NEWS, array(
			'kind'  => 'needs_person',
			'title' => 'A person is needed: the ' . $name . ' security fix ' . $headline,
			'body'  => 'What: our own build of ' . $name . ' with ' . self::fixCount(count($cves)) . ' (' . implode(', ', $cves) . ").\n"
				. 'What happened: ' . $why . ".\n\n"
				. ($todo !== '' ? 'What to do: ' . $todo . "\n\n" : '')
				. 'Until then every server runs the build it had before, and Ubuntu\'s own update replaces it whenever Ubuntu ships one.',
			'link'  => self::LINK,
		));
		return $state;
	}

	/**
	 * The run's one email: each package with something new, what came of its
	 * attempt, then where every package stands. Pure.
	 *
	 * @param array $new   the watch's newly found CVEs (source, cve, rating, fixed_in, upstream_fixed)
	 * @param array $news  source => outcome of this run's attempt: outcome built|needs_person|carried,
	 *                     cves, and version + left + in_ubuntu + without (built) or step + why + lost + in_ubuntu + earlier (needs_person)
	 * @param array $state the runner's record (attempts, soak, wide_lines, automatic)
	 * @param array $all   every CVE the watch says to build
	 */
	public static function newsMessage(array $new, array $news, array $state, array $all, int $soak_hours): array {
		$by = array();
		foreach ($new as $u) { $by[$u['source']][] = $u; }
		$sources = array_values(array_unique(array_merge(array_keys($by), array_keys($news))));
		$blocks = array();
		$stuck = array();
		$built = array();
		$top = '';
		foreach ($sources as $source) {
			$name = IncidentSourceFixAheadOfUbuntu::package_name($source);
			$lines = array();
			if (!empty($by[$source])) {
				$ratings = array();
				$fixed_in = '';
				foreach ($by[$source] as $u) {
					$ratings[(string)$u['rating']] = true;
					if ($u['rating'] === 'critical') { $top = 'critical'; }
					if (($u['upstream_fixed'] ?? null) === true && (string)($u['fixed_in'] ?? '') !== '') { $fixed_in = (string)$u['fixed_in']; }
				}
				$rating = isset($ratings['critical']) ? 'critical' : 'high';
				$ids = array_map(function ($u) { return $u['cve']; }, $by[$source]);
				$lines[] = $name . ': ' . count($ids) . ' new ' . $rating . '-rated security fix' . (count($ids) === 1 ? '' : 'es')
					. ' (' . self::cveList($ids) . ')' . ($fixed_in !== '' ? ', fixed upstream in ' . $fixed_in : '') . ', not yet shipped by Ubuntu.';
			} elseif (($news[$source]['outcome'] ?? '') === 'built' && empty($news[$source]['cves'])) {
				$lines[] = $name . ': our build was made again on Ubuntu\'s newer one.';
			} elseif (($news[$source]['outcome'] ?? '') !== 'in_ubuntu_held') {
				$lines[] = $name . ': tried again (' . self::cveList($news[$source]['cves'] ?? array()) . ').';
			}
			$n = $news[$source] ?? null;
			$outcome = $n['outcome'] ?? self::lastOutcome($state, $source);
			$hole = count($n['cves'] ?? ($by[$source] ?? array())) === 1 ? 'this hole' : 'these holes';
			if ($outcome === 'built') {
				$built[] = $name;
				$lines[] = 'Done automatically: we built our own ' . $name . ' with the fix' . (isset($n['version']) ? ' (' . $n['version'] . ')' : '')
					. '. It goes to the test servers now, and to every server once they have stayed healthy for ' . $soak_hours . ' hours. Nothing to do.';
				if (!empty($n['in_ubuntu'])) {
					$lines[] = 'Ubuntu\'s own build, which ours stands on, already has the fix for ' . self::cveList($n['in_ubuntu']) . '.';
				}
				if (!empty($n['without'])) {
					$lines[] = 'Built without the fix for ' . self::cveList($n['without']) . ', as chosen on the Fleet Security page: '
						. (count($n['without']) === 1 ? 'it is' : 'they are') . ' open on each server that takes this build, until Ubuntu or a later build of ours closes '
						. (count($n['without']) === 1 ? 'it' : 'them') . '.';
				}
				if (!empty($n['left'])) {
					$stuck[] = $name;
					$left = self::sorted(array_keys($n['left']));
					$lines[] = 'Not in this build: ' . self::cveList($left) . '. ' . ucfirst(self::plainReason('finding the fix', implode('; ', $n['left']))) . '.'
						. ' A person is needed for ' . (count($left) === 1 ? 'that one' : 'those') . ': ask a Claude session "build the package fix for '
						. $source . ', ' . implode(' ', $left) . '".';
				}
				if (!empty($n['waiting'])) {
					$lines[] = self::waitingLine($n['waiting']);
				}
			} elseif ($outcome === 'waiting') {
				$waits = (array)($n['waiting'] ?? self::waitingOf($state, $source));
				$lines[] = self::waitingLine($waits) . ' Until then every server keeps the ' . $name . ' it has.';
				if (!empty($n['left'])) {
					$stuck[] = $name;
					$left = self::sorted(array_keys($n['left']));
					$lines[] = 'Not covered by that release: ' . self::cveList($left) . '. ' . ucfirst(self::plainReason('finding the fix', implode('; ', $n['left']))) . '.'
						. ' A person is needed for ' . (count($left) === 1 ? 'that one' : 'those') . ': ask a Claude session "build the package fix for '
						. $source . ', ' . implode(' ', $left) . '".';
				}
			} elseif ($outcome === 'carried') {
				$lines[] = 'Already covered: a fix built by hand carries it. Nothing to do.';
			} elseif ($outcome === 'in_ubuntu_held') {
				$stuck[] = $name;
			} elseif ($outcome === 'needs_person') {
				$stuck[] = $name;
				$why = $n['why'] ?? '';
				$step = $n['step'] ?? '';
				if ($n === null) {
					foreach ((array)($state['attempts'] ?? array()) as $k => $a) {
						if (strpos($k, $source . ' ') === 0 && ($a['status'] ?? '') === 'needs_person') { $why = (string)$a['reason']; $step = (string)$a['step']; break; }
					}
				}
				$cves = self::sorted($n['cves'] ?? array_map(function ($u) { return $u['cve']; }, $by[$source] ?? array()));
				$lost = self::sorted(array_keys((array)($n['lost'] ?? ($step === self::STEP_KEEPING ? ($state['would_lose'][$source]['lost'] ?? array()) : array()))));
				if ($lost) {
					$this_one = $hole === 'this hole' ? 'it' : 'them';
					$lines[] = 'Not built: our ' . $name . ' build on the servers closes ' . self::cveList($lost) . ', and one that also closes ' . self::cveList($cves)
						. ' could not be made. A build for ' . $this_one . ' alone would open ' . self::cveList($lost) . ' again.';
					$lines[] = 'Nothing has changed: every server keeps the build it has, with ' . self::cveList($lost) . ' closed and ' . self::cveList($cves) . ' open.';
					$lines[] = 'What to do: choose on the Fleet Security page. "' . self::withoutLabel($lost) . '" closes ' . self::cveList($cves) . ' and opens '
						. self::cveList($lost) . '. Or ask a Claude session "build the package fix for ' . $source . ', ' . implode(' ', array_merge($lost, $cves)) . '" to get both.';
					if (!empty($n['left'])) {
						$lines[] = 'In neither: ' . self::cveList(self::sorted(array_keys($n['left']))) . '. ' . ucfirst(self::plainReason('finding the fix', implode('; ', $n['left']))) . '.';
					}
					if (!empty($n['waiting'])) { $lines[] = self::waitingLine($n['waiting']); }
				} else {
					$lines[] = 'Not done: ' . self::plainReason($step, $why) . '.';
					$there = self::sorted((array)($n['in_ubuntu'] ?? array()));
					$rest = array_values(array_diff($cves, $there));
					$lines[] = 'Until someone builds it, every server keeps the ' . $name . ' it has, which still has ' . $hole . '.'
						. ($rest ? ' Ubuntu\'s own update fixes ' . ($there ? self::cveList($rest) : ($hole === 'this hole' ? 'it' : 'them')) . ' whenever Ubuntu ships one.' : '');
					if ($there) {
						$lines[] = 'Ubuntu\'s newer ' . $name . ' already has the fix for ' . self::cveList($there)
							. '. The servers stay on our build, for the other fixes it has, until ours is made again on top of that one.';
					}
					// A build by hand has to close what ours closes too.
					$lines[] = 'What to do: ask a Claude session "build the package fix for ' . $source . ', '
						. implode(' ', array_unique(array_merge(self::sorted((array)($n['earlier'] ?? array())), $rest))) . '".';
				}
			} elseif ($outcome !== 'in_ubuntu_held') {
				$lines[] = 'Being built now; the next email says how it went.';
			}
			if (!empty($n['in_ubuntu_held'])) {
				if ($outcome !== 'in_ubuntu_held') { $stuck[] = $name; }
				$held = (array)($n['held'] ?? array());
				$lines[] = 'Already in Ubuntu\'s own ' . $name . ': ' . self::cveList(self::sorted($n['in_ubuntu_held'])) . '. But '
					. count($held) . ' server' . (count($held) === 1 ? '' : 's') . ' (' . implode(', ', array_slice($held, 0, 5)) . (count($held) > 5 ? ', ...' : '')
					. ') still run our older build, which lacks ' . (count($n['in_ubuntu_held']) === 1 ? 'it' : 'them')
					. ', until each hands it back to Ubuntu\'s. Fleet Security says why it has not; a person may be needed.';
			}
			$blocks[] = implode("\n", $lines);
		}

		// Where everything stands, from the record: never "handled" for what is stuck.
		$stand = array();
		$name_of = function ($s) { return IncidentSourceFixAheadOfUbuntu::package_name($s); };
		$everywhere = array();
		foreach ((array)($state['wide_lines'] ?? array()) as $s => $l) {
			$everywhere[] = $name_of($s) . ' (' . self::fixCount(count(self::cvesOf($state['wide_lines'], $s))) . ')';
		}
		$testing = array();
		foreach (array_keys((array)($state['soak']['sources'] ?? array())) as $s) { $testing[$s] = $name_of($s); }
		foreach ($news as $s => $n) { if (($n['outcome'] ?? '') === 'built') { $testing[$s] = $name_of($s); } }
		$waiting = array();
		$open = array();
		foreach ($all as $u) { $open[$u['source'] . ' ' . $u['cve']] = $u['source']; }
		foreach ((array)($state['attempts'] ?? array()) as $k => $a) {
			if (isset($open[$k]) && ($a['status'] ?? '') === 'needs_person') { $waiting[$open[$k]] = ($waiting[$open[$k]] ?? 0) + 1; }
		}
		foreach ($news as $s => $n) {
			foreach (($n['outcome'] ?? '') === 'needs_person' ? (array)$n['cves'] : array_keys((array)($n['left'] ?? array())) as $c) {
				if (!isset($state['attempts'][$s . ' ' . $c]) || ($state['attempts'][$s . ' ' . $c]['status'] ?? '') !== 'needs_person') {
					$waiting[$s] = ($waiting[$s] ?? 0) + 1;
				}
			}
		}
		$upstream = array();
		foreach ((array)($state['attempts'] ?? array()) as $k => $a) {
			if (isset($open[$k]) && ($a['status'] ?? '') === 'waiting_release') {
				$upstream[$open[$k]][(string)($a['release'] ?? '')] = ($upstream[$open[$k]][(string)($a['release'] ?? '')] ?? 0) + 1;
			}
		}
		if ($everywhere) { $stand[] = '- On every server, our own build: ' . implode(', ', $everywhere); }
		if ($testing) { $stand[] = '- On the test servers now: ' . implode(', ', array_values($testing)); }
		if ($waiting) {
			ksort($waiting);
			$stand[] = '- Waiting for a person: ' . implode(', ', array_map(function ($s, $c) use ($name_of) { return $name_of($s) . ' (' . self::fixCount($c) . ')'; },
				array_keys($waiting), $waiting));
		}

		if ($upstream) {
			ksort($upstream);
			$u_parts = array();
			foreach ($upstream as $s => $rels) {
				foreach ($rels as $rel => $count) { $u_parts[] = $name_of($s) . ' ' . $rel . ' (' . self::fixCount($count) . ')'; }
			}
			$stand[] = '- Waiting for upstream\'s release, then built automatically: ' . implode(', ', $u_parts);
		}

		$parts = array();
		foreach ($sources as $source) {
			$n = $news[$source] ?? null;
			$outcome = $n['outcome'] ?? self::lastOutcome($state, $source);
			$name = $name_of($source);
			if ($outcome === 'built' && !empty($n['left'])) {
				$parts[] = $name . ' built (' . self::fixCount(count((array)$n['cves'])) . ', testing now), ' . count($n['left']) . ' need a person';
			} elseif ($outcome === 'built') {
				$parts[] = $name . ' built, testing now';
			} elseif ($outcome === 'needs_person') {
				$parts[] = 'a person is needed for ' . $name;
			} elseif ($outcome === 'waiting') {
				$rels = array_values(array_unique(array_values((array)($n['waiting'] ?? self::waitingOf($state, $source)))));
				$parts[] = $name . ' waits for upstream\'s ' . implode(', ', $rels) . (!empty($n['left']) ? ', ' . count($n['left']) . ' need a person' : '');
			} elseif ($outcome === 'carried') {
				$parts[] = $name . ' already covered';
			} elseif ($outcome === 'in_ubuntu_held') {
				$parts[] = $name . ' fixed in Ubuntu\'s build, servers still on ours';
			} else {
				$parts[] = $name;
			}
		}
		$title = 'Security fix' . (count($sources) === 1 ? '' : 'es') . ' ahead of Ubuntu: ' . implode('; ', $parts);
		if ($top === 'critical') { $title .= ' (critical)'; }
		return array(
			'kind'  => $stuck ? 'needs_person' : 'found',
			'title' => $title,
			'body'  => implode("\n\n", $blocks) . ($stand ? "\n\nWhere everything stands:\n" . implode("\n", $stand) : '')
				. "\n\nThe full detail for each fix is on the Fleet Security page.",
			'link'  => self::LINK,
		);
	}

	/**
	 * Why an attempt stopped, in plain words: the raw reason (patch rejects,
	 * build log lines) stays on the Fleet Security page. Pure.
	 */
	public static function plainReason(string $step, string $raw): string {
		if ($step === self::STEP_KEEPING) {
			return 'this fix and one in the build the servers have could not go into one build';
		}
		if (preg_match('/no signing key (is committed )?for /', $raw)) {
			return 'upstream\'s signing key is not on file yet, so its release could not be checked';
		}
		if (strpos($raw, 'failed after taking it') !== false) {
			return $raw;
		}
		$no_apply = (bool)preg_match('/does not apply|hunks? FAILED/', $raw);
		$no_commit = (bool)preg_match('/no (upstream )?commit/', $raw);
		$release_blocked = strpos($raw, 'neither applies to upstream') !== false || strpos($raw, 'would not go on upstream') !== false;
		$release_tried = strpos($raw, 'so upstream\'s fixed release was tried') !== false;
		$first = '';
		if ($no_apply && $no_commit) {
			$first = 'upstream\'s fix does not fit Ubuntu\'s version of the code for some of them, and for the others we could not find upstream\'s exact fix';
		} elseif ($no_apply) {
			$first = 'upstream\'s fix does not fit Ubuntu\'s version of the code';
		} elseif ($no_commit) {
			$first = 'we could not find upstream\'s exact fix';
		}
		if ($release_blocked) {
			return ($first !== '' ? $first : 'upstream\'s fix could not be used') . ', and Ubuntu\'s own changes to the package do not fit upstream\'s fixed release';
		}
		if ($release_tried) {
			return ($first !== '' ? $first : 'upstream\'s fix could not be used') . ', and building on upstream\'s fixed release failed';
		}
		if ($first !== '') {
			return $first;
		}
		if (strpos($raw, 'the build was ended before it finished') !== false) {
			return 'the machine ended the build before it finished, more than once: most likely it ran out of memory';
		}
		if ($step === self::STEP_BUILDING) {
			return 'the build or the package\'s own tests failed';
		}
		$plain = trim((string)preg_replace('/^(CVE-\d{4}-\d+: )+/', '', trim((string)preg_split('/[|\n;]/', $raw)[0])));
		return $plain !== '' ? rtrim(mb_substr($plain, 0, 200), '.') : 'it stopped at ' . ($step !== '' ? $step : 'an unknown step');
	}

	private static function lastOutcome(array $state, string $source): string {
		$out = '';
		foreach ((array)($state['attempts'] ?? array()) as $k => $a) {
			if (strpos($k, $source . ' ') === 0) {
				$out = (string)($a['status'] ?? '');
				if ($out === 'needs_person') { return $out; }
				if ($out === 'waiting_release') { $out = 'waiting'; }
			}
		}
		return $out;
	}

	/** CVE => release, for a source's attempts that wait for upstream's release. */
	private static function waitingOf(array $state, string $source): array {
		$out = array();
		foreach ((array)($state['attempts'] ?? array()) as $k => $a) {
			if (strpos($k, $source . ' ') === 0 && ($a['status'] ?? '') === 'waiting_release') { $out[substr($k, strlen($source) + 1)] = (string)($a['release'] ?? ''); }
		}
		return $out;
	}

	/** The plain line for fixes waiting on a release upstream has not put out. */
	private static function waitingLine(array $waiting): string {
		$by = array();
		foreach ($waiting as $cve => $rel) { $by[$rel][] = $cve; }
		ksort($by);
		$out = array();
		foreach ($by as $rel => $cves) {
			$out[] = 'Waiting for upstream: ' . self::cveList(self::sorted($cves)) . ' ' . (count($cves) === 1 ? 'is' : 'are') . ' fixed in ' . $rel
				. ', which upstream has not released yet. We build it automatically once it is out, and an email says so. Nothing to do.';
		}
		return implode(' ', $out);
	}

	/** At most five CVE ids, then how many more. */
	private static function cveList(array $cves): string {
		$cves = self::sorted($cves);
		$more = count($cves) - 5;
		return implode(', ', array_slice($cves, 0, 5)) . ($more > 0 ? ' and ' . $more . ' more' : '');
	}

	private static function fixCount(int $n): string {
		return $n . ' fix' . ($n === 1 ? '' : 'es');
	}

	private static function sorted(array $a): array {
		$a = array_values(array_map('strval', $a));
		sort($a);
		return $a;
	}

	/** Lines in $now that are new or changed against $before: source => version. Pure. */
	public static function changedLines(array $before, array $now): array {
		$out = array();
		foreach ($now as $source => $line) {
			if (!isset($before[$source]) || $before[$source]['version'] !== $line['version'] || $before[$source]['sha256'] !== $line['sha256']) {
				$out[$source] = $line['version'];
			}
		}
		ksort($out);
		return $out;
	}

	/** The highest +joinery revision this box ever used for a source: the next build goes above it. */
	public static function maxRevision(array $state, string $source): int {
		$max = 0;
		$versions = array();
		foreach (array($state['automatic'] ?? array(), $state['wide_lines'] ?? array()) as $set) {
			if (isset($set[$source]['version'])) { $versions[] = $set[$source]['version']; }
		}
		foreach ((array)($state['withdrawn'][$source] ?? array()) as $v) { $versions[] = $v; }
		foreach ($versions as $v) {
			if (preg_match('/\+joinery(\d+)$/', (string)$v, $m)) { $max = max($max, (int)$m[1]); }
		}
		return $max;
	}

	/** The highest +joinery revision withdrawn for a source (0 when none). */
	public static function withdrawnRevision(array $state, string $source): int {
		$max = 0;
		foreach ((array)($state['withdrawn'][$source] ?? array()) as $v) {
			if (preg_match('/\+joinery(\d+)$/', (string)$v, $m)) { $max = max($max, (int)$m[1]); }
		}
		return $max;
	}

	/**
	 * A source's withdrawal is behind it: the channel offers a build of it above
	 * the highest withdrawn revision. The withdrawn versions stay in the channel
	 * so machines keep refusing them; the page stops listing them. Read from the
	 * channel (PackageFixChannel::read()), which a mirror holds as the issuer does.
	 */
	public static function withdrawalSuperseded(array $channel, string $source): bool {
		$withdrawn = self::withdrawnRevision(array('withdrawn' => (array)($channel['withdrawn'] ?? array())), $source);
		if ($withdrawn === 0) { return false; }
		return preg_match('/\+joinery(\d+)$/', (string)($channel['lines'][$source]['version'] ?? ''), $m) === 1 && (int)$m[1] > $withdrawn;
	}

	/**
	 * Whether a channel line was built by the runner: the release's own
	 * fixes/ACTIVE (hand-built fixes, committed) does not carry that version.
	 * $tree: PackageFixPublisher::readStamp() of the tree's fixes folder.
	 */
	public static function madeAutomatically(?array $tree, string $source, string $version): bool {
		return (string)($tree[$source]['version'] ?? '') !== $version;
	}

	/**
	 * A 'built' attempt against the set on offer ($offered: source => line):
	 * 'offered' (its line names the hole), 'pulled' (the build was withdrawn: a
	 * person's Try again builds it afresh) or 'lapsed' (another build without it
	 * took its place). '' for an attempt that is not 'built'. Pure.
	 */
	public static function builtStanding(?array $attempt, string $source, string $cve, array $offered, array $state): string {
		if (($attempt['status'] ?? '') !== 'built') { return ''; }
		if (in_array($cve, self::cvesOf($offered, $source), true)) { return 'offered'; }
		$withdrawn = (array)($state['withdrawn'][$source] ?? array());
		$pulled = isset($attempt['version']) ? in_array($attempt['version'], $withdrawn, true) : (bool)$withdrawn;
		return $pulled ? 'pulled' : 'lapsed';
	}

	/**
	 * What the page's button asks the runner for, in RETRY_SETTING in place of a
	 * version: build $question's new fixes without the earlier ones it would
	 * lose. It spells both out, so it answers that question and no other. ''
	 * where there is none. $question: the record's would_lose entry.
	 */
	public static function withoutRequest(array $question): string {
		$lost = self::sorted(array_keys((array)($question['lost'] ?? array())));
		$new = self::sorted((array)($question['new'] ?? array()));
		return $lost && $new ? 'without ' . implode(' ', $lost) . ' for ' . implode(' ', $new) : '';
	}

	/** The question that stands for $source, not answered yet: the record's would_lose entry, or an empty array. */
	public static function openQuestion(array $state, string $source): array {
		$q = (array)($state['would_lose'][$source] ?? array());
		return empty($q['agreed']) && self::withoutRequest($q) !== '' ? $q : array();
	}

	/** The words on that button. */
	public static function withoutLabel(array $lost): string {
		return 'Build it without the fix for ' . self::cveList(self::sorted($lost));
	}

	private static function cvesOf(array $set, string $source): array {
		return isset($set[$source]['cves']) ? preg_split('/\s+/', trim((string)$set[$source]['cves'])) : array();
	}

	/**
	 * The soak's failures since $since: nodes with a failed-service, site-down
	 * or silent-agent incident opened since then. A site-down incident is not
	 * counted when the machine never answered the plane (refused, timed out)
	 * and its own report, read after the incident opened, says its site
	 * answers: the plane's path to it is broken (a ban, a route), not the
	 * build. Such a node is waited for instead.
	 *
	 * @return array{failing: list<int>, unreachable: array<int, string>}
	 */
	private static function soakFailures(int $since): array {
		$failing = array();
		$unreachable = array();
		foreach (self::SOAK_FAILURES as $source) {
			foreach (new MultiIncidentRecord(array('source' => $source, 'deleted' => false)) as $inc) {
				$t = strtotime((string)$inc->get('inc_opened_time') . ' UTC');
				if ($t === false || $t < $since) {
					continue;
				}
				$id = (int)$inc->get('inc_mgn_managed_node_id');
				if ($source === IncidentSourceSiteDown::NAME) {
					try {
						$node = new ManagedNode($id, TRUE);
						$excuse = self::siteDownExcuse($node->get('mgn_uptime_down_answered'), $node->get('mgn_last_host_report'), $t);
					} catch (\Throwable $e) {
						$excuse = null;
					}
					if ($excuse !== null) {
						$unreachable[$id] = $excuse;
						continue;
					}
				}
				$failing[] = $id;
			}
		}
		$failing = array_values(array_unique($failing));
		foreach ($failing as $id) { unset($unreachable[$id]); }
		return array('failing' => $failing, 'unreachable' => $unreachable);
	}

	/**
	 * Why a site-down incident opened at $opened is the plane's path rather
	 * than the machine, or null when it may be the machine. Pure.
	 *
	 * @param mixed $answered the node's mgn_uptime_down_answered: FALSE only when the
	 *                        failing probe got no answer at all
	 * @param mixed $report   the node's mgn_last_host_report (JSON or array)
	 */
	public static function siteDownExcuse($answered, $report, int $opened): ?string {
		if ($answered !== false && $answered !== 'f' && $answered !== 0 && $answered !== '0') {
			return null;
		}
		if (is_string($report)) {
			$report = json_decode($report, true);
		}
		if (!is_array($report) || (int)($report['generated_at'] ?? 0) < $opened) {
			return null;
		}
		$answers = is_array($report['answers'] ?? null) ? $report['answers'] : array();
		if (($answers['apache2'] ?? '') !== 'yes' || !in_array($answers['php-fpm'] ?? '', array('yes', 'quiet'), true)) {
			return null;
		}
		return 'the plane cannot reach its site, but the machine says its site answers: not counted as a failure';
	}

	private static function withdrawRequests(): array {
		$r = json_decode((string)Globalvars::get_instance()->get_setting(self::WITHDRAW_SETTING), true);
		return is_array($r) ? $r : array();
	}

	/**
	 * What could change a stopped attempt's outcome for $source, as one hash:
	 * its key file, the upstream list, RETRY_GENERATION, what the advisory says
	 * of each of its CVEs (fixed release, fix commits), and the UTC day, so an
	 * attempt stopped for want of a tag upstream had not published yet is tried
	 * again daily. With $dated false the day is left out: what a build the
	 * machine ended is held to.
	 *
	 * @param array $items the watch's build items for $source
	 */
	public static function retryInputs(string $site, string $source, array $opts = array(), array $items = array(), array $watch = array(), int $now = 0, bool $dated = true): string {
		if (isset($opts['retry_inputs'])) {
			return (string)call_user_func($opts['retry_inputs'], $source, $dated);
		}
		$fixes = rtrim($site, '/') . '/' . PackageFixPublisher::SOURCE_SUBDIR;
		$said = array();
		foreach ($items as $u) {
			$commits = UpstreamFixWatch::commitsFor($watch, (string)$u['cve']);
			sort($commits);
			$said[] = $u['cve'] . '|' . (string)($u['fixed_in'] ?? '') . '|' . implode(',', $commits);
		}
		sort($said);
		return hash('sha256', self::RETRY_GENERATION . "\0" . (string)@file_get_contents($fixes . '/UPSTREAMS')
			. "\0" . (string)@file_get_contents($fixes . '/upstream_keys/' . $source . '.asc')
			. "\0" . implode("\n", $said) . ($dated ? "\0" . gmdate('Y-m-d', $now ?: time()) : ''));
	}

	/** Where the build in hand is noted: '' for none (a test standing in for the build that names no file). */
	private static function buildingFile(array $opts): string {
		if (isset($opts['building_file'])) {
			return (string)$opts['building_file'];
		}
		return array_key_exists('build', $opts) ? '' : self::BUILDING_FILE;
	}

	private static function retryRequests(): array {
		$r = json_decode((string)Globalvars::get_instance()->get_setting(self::RETRY_SETTING), true);
		return is_array($r) ? $r : array();
	}

	/** Remove the Withdraw requests this run took; one pressed meanwhile stays. */
	private static function clearWithdrawRequests(array $taken): void {
		self::clearRequests(self::WITHDRAW_SETTING, $taken);
	}

	/** Remove the requests (source => version) this run took from $setting; one pressed meanwhile stays. */
	private static function clearRequests(string $setting, array $taken): void {
		Globalvars::get_instance()->forget_setting($setting);
		$left = json_decode((string)Globalvars::get_instance()->get_setting($setting), true);
		$left = is_array($left) ? $left : array();
		foreach ($taken as $source => $version) {
			if (($left[$source] ?? null) === $version) { unset($left[$source]); }
		}
		Setting::put($setting, $left ? json_encode($left, JSON_UNESCAPED_SLASHES) : '');
	}

	/** Where the recipes of a package's earlier builds are kept, each under its build's version. */
	private static function keptRecipes(string $auto_root, string $source): string {
		return $auto_root . '/.kept/' . $source;
	}

	private static function copyTree(string $from, string $to): void {
		if (is_link($to) || file_exists($to)) {
			throw new Exception('not copied to ' . $to . ': something is there already');
		}
		@mkdir($to, 0755, true);
		$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
		foreach ($it as $f) {
			$dest = $to . '/' . substr($f->getPathname(), strlen($from) + 1);
			if ($f->isLink()) { continue; }
			$f->isDir() ? @mkdir($dest, 0755, true) : @copy($f->getPathname(), $dest);
		}
	}

	private static function removeTree(string $dir): void {
		if (!is_dir($dir) || is_link($dir)) { return; }
		$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
		foreach ($it as $f) { $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
		@rmdir($dir);
	}

	public static function soakHours(): int {
		$h = (int)Globalvars::get_instance()->get_setting(self::SOAK_SETTING);
		return $h >= 1 ? $h : 6;
	}
}

/** The automatic path stopped at a step a person must take over. */
class PackageFixAutoStop extends Exception {
	public $step;
	public function __construct(string $step, string $why) {
		parent::__construct($why);
		$this->step = $step;
	}
}
?>
