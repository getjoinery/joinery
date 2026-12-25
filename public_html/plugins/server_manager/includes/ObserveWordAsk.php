<?php
/**
 * ObserveWordAsk — ask a joined node one observe word and wait for its answer.
 *
 * The one way anything off the node page asks a node a question: the support
 * desk's tool turns (SupportNodeTools) and a working session's API call
 * (server_manager/ask_node). Each ask is one ManagementJob on the node's own
 * job list, so the owner reads every answer on the node page, and the job
 * ledger is the audit.
 *
 * WORDS is the closed list: observe words only, each of which changes nothing
 * on the node (specs/agent_recipes_and_vocabulary.md, Rules every word obeys).
 * build() maps a word and its input onto JobCommandBuilder's own builder, which
 * holds the closed parameter sets and refuses a value outside them, a node
 * whose agent does not report the word, and a log word while the node's owner
 * has log access switched off. A builder whose envelope names another
 * primitive than the word asked for is refused here, so the list cannot be
 * widened to an operate word by a builder's mapping.
 *
 * @version 1.13.1 - a parameter that is a number refuses text (NUMBERS): a date given as since was read as 2026 seconds
 *                   after 1970, and the counts came back as if for that day
 * @version 1.13.0 - a node with no paired agent (one handed over, or that left) offers no words: its row keeps the list its
 *                   agent last reported, and an ask queued a job nothing collects
 * @version 1.13.0 - php_sandbox_status, which takes nothing (agent 1.155.0)
 * @version 1.12.0 - top_processes, which takes nothing (agent 1.153.0)
 * @version 1.11.0 - kernel_module, module passed through (agent 1.152.0)
 * @version 1.10.0 - an ask naming a parameter its word does not take is refused, naming the ones it takes (KEYS):
 *                   it was dropped unsaid, so disk_usage asked about a path answered about the site tree.
 *                   package_signatures: what the signature check says of each plugin and theme, no parameters
 * @version 1.9.0 - vault_unlocker_counts: counts of the site's vaults and unlock rows, no parameters
 * @version 1.8.0 - site_validations, asked at most once in ten minutes per node: a second ask gets the last job
 *                  (specs/site_validations_report.md WP4)
 * @version 1.7.0 - unit_journal takes ago_minutes, window_minutes and count
 * @version 1.6.0 - at most WAIT_SLOTS web requests wait on a node at once: a waiting ask holds a PHP
 *                  worker, and the agent's answer needs one too, so asks in parallel could take every
 *                  worker and stall the management node until each timed out. ask() answers 'busy'
 *                  before queueing; waitFor() on a job already queued looks once and says 'waiting'
 * @version 1.5.0 - log_table_tail takes older_than_hours (specs/agent_words_outbox_email_window.md WP1)
 * @version 1.4.0 - mail_log_summary, hours passed through (specs/mailbox_diagnosis_words.md WP4)
 * @version 1.3.0 - quiet_check (specs/automatic_reboot_when_quiet.md)
 * @version 1.2.0 - log_table_tail takes kind (the error table's kinds, agent 1.127.0)
 * @version 1.1.0 - mailbox_status, sent as spam_learning_status to an older agent
 * @version 1.0.0 - shared by SupportNodeTools and ask_node (the 2026-11-10 running-list entry)
 */
class ObserveWordAsk {

	/** Every observe word this class can ask. Callers narrow it (SupportNodeTools::WORDS). */
	const WORDS = array(
		'host_report', 'check_status', 'install_report', 'site_log', 'site_log_count', 'log_table_tail',
		'unit_journal', 'site_converger', 'file_head', 'disk_usage', 'largest_files', 'schema_probe',
		'page_probe', 'container_inventory', 'listening_sockets', 'site_state_report', 'net_health',
		'web_workers', 'mailbox_status', 'relay_status', 'quiet_check', 'mail_log_summary', 'site_validations',
		'vault_unlocker_counts', 'package_signatures', 'kernel_module', 'top_processes',
		'php_sandbox_status',
	);

	/**
	 * The parameters each word reads, and no others: build() refuses an ask
	 * naming any other. A word not listed takes none. Without this an unknown
	 * parameter was dropped and the ask answered about something else, with
	 * nothing to say so. A test holds this list to what build() reads.
	 */
	const KEYS = array(
		'site_log'         => array('file', 'previous', 'lines'),
		'site_log_count'   => array('since'),
		'log_table_tail'   => array('table', 'rows', 'event', 'hours', 'kind', 'older_than_hours'),
		'unit_journal'     => array('unit', 'lines', 'ago_minutes', 'window_minutes', 'count'),
		'site_converger'   => array('site', 'lines'),
		'file_head'        => array('file', 'lines', 'site'),
		'schema_probe'     => array('table'),
		'page_probe'       => array('page', 'viewer'),
		'mailbox_status'   => array('domain'),
		'mail_log_summary' => array('hours'),
		'kernel_module'    => array('module'),
	);

	/**
	 * Words asked of a node at most once in so many minutes. A second ask
	 * within them queues nothing and gets the last job: its answer, its
	 * failure, or still waiting. site_validations calls the site's payment
	 * and mail providers with its keys, and each call lands in the owner's
	 * provider logs. package_signatures makes the site hash its whole code
	 * tree, and nothing on the node spaces the asks.
	 */
	const ONCE_IN_MINUTES = array('site_validations' => 10, 'package_signatures' => 10);

	/** The older observe word a builder may send instead, to an agent that predates the word asked for. */
	const OLDER_NAMES = array('mailbox_status' => array('spam_learning_status'));

	/** The parameters that are whole numbers, and what each counts. unit_journal's minutes are checked where it is built. */
	const NUMBERS = array('since' => 'seconds since 1970 (UTC)', 'lines' => 'lines', 'rows' => 'rows', 'hours' => 'hours',
		'older_than_hours' => 'hours');

	/** Seconds between looks at the job while waiting. */
	const POLL_SECONDS = 1.5;

	/**
	 * How many web requests may wait on a node's answer at once. A waiting
	 * request keeps its PHP worker, and the agent's claim that carries the
	 * answer needs a free worker too; a small management node runs five, so
	 * waits past this share would starve the very answers they wait for.
	 */
	const WAIT_SLOTS = 2;

	/** Whether the plane's agent machinery is here at all. */
	public static function available(): bool {
		return class_exists('JobCommandBuilder') && class_exists('ManagementJob') && class_exists('ManagedNode');
	}

	/** The WORDS a node reported at its last poll, in WORDS order; empty below the agent floor, and with no paired agent. */
	public static function offered($node, array $words = self::WORDS): array {
		if (!self::available() || !$node || !JobCommandBuilder::has_agent_channel($node) || AgentVocabulary::below_floor($node)) {
			return array();
		}
		$reported = AgentVocabulary::reported_words($node);
		foreach (self::OLDER_NAMES as $word => $older) {
			if (array_intersect($older, $reported)) {
				$reported[] = $word;
			}
		}
		return array_values(array_intersect(array_intersect($words, self::WORDS), $reported));
	}

	/**
	 * The builder envelope for a word and its input. Throws with the plane's
	 * reason (a value outside the closed set, the log switch, an old agent).
	 */
	public static function build($node, string $word, array $in): array {
		if (!in_array($word, self::WORDS, true)) {
			throw new Exception("'$word' is not an observe word that can be asked from here.");
		}
		$unknown = self::unknownParameter($word, $in);
		if ($unknown !== null) {
			throw new Exception($unknown);
		}
		// Text that is not a whole number is refused, not read as the digits it starts with.
		foreach (array_intersect_key(self::NUMBERS, $in) as $key => $counts) {
			if ($in[$key] !== null && $in[$key] !== '' && filter_var($in[$key], FILTER_VALIDATE_INT) === false) {
				throw new Exception($key . ' is a whole number of ' . $counts . '.');
			}
		}
		switch ($word) {
			case 'site_log':
				$built = JobCommandBuilder::build_site_log($node, (string)($in['file'] ?? ''), !empty($in['previous']), (int)($in['lines'] ?? 100));
				break;
			case 'site_log_count':
				$built = JobCommandBuilder::build_site_log_count($node, (int)($in['since'] ?? 0));
				break;
			case 'log_table_tail':
				$built = JobCommandBuilder::build_log_table_tail($node, (string)($in['table'] ?? ''), (int)($in['rows'] ?? 50),
					isset($in['event']) && $in['event'] !== '' ? (string)$in['event'] : null,
					isset($in['hours']) && $in['hours'] !== '' ? (int)$in['hours'] : null,
					isset($in['kind']) && $in['kind'] !== '' ? (string)$in['kind'] : null,
					isset($in['older_than_hours']) && $in['older_than_hours'] !== '' ? (int)$in['older_than_hours'] : null);
				break;
			case 'unit_journal':
				// The window is integers or nothing: text that is not a whole
				// number is refused here, not read as zero.
				$whole = function ($key) use ($in) {
					if (!isset($in[$key]) || $in[$key] === '') { return null; }
					if (is_int($in[$key])) { return $in[$key]; }
					if (is_string($in[$key]) && preg_match('/^[0-9]{1,5}$/', $in[$key])) { return (int)$in[$key]; }
					throw new Exception($key . ' is a whole number of minutes.');
				};
				$built = JobCommandBuilder::build_unit_journal($node, (string)($in['unit'] ?? ''), (int)($in['lines'] ?? 100),
					$whole('ago_minutes'), $whole('window_minutes'),
					isset($in['count']) && $in['count'] !== '' ? (string)$in['count'] : null);
				break;
			case 'site_converger':
				$built = JobCommandBuilder::build_site_converger($node, (string)($in['site'] ?? ''), (int)($in['lines'] ?? 100));
				break;
			case 'file_head':
				$built = JobCommandBuilder::build_file_head($node, (string)($in['file'] ?? ''), (int)($in['lines'] ?? 200),
					isset($in['site']) && $in['site'] !== '' ? (string)$in['site'] : null);
				break;
			case 'schema_probe':
				$built = JobCommandBuilder::build_schema_probe($node, (string)($in['table'] ?? ''));
				break;
			case 'page_probe':
				$built = JobCommandBuilder::build_page_probe($node, (string)($in['page'] ?? ''), (string)($in['viewer'] ?? ''));
				break;
			case 'host_report':         $built = JobCommandBuilder::build_host_report($node); break;
			case 'check_status':        $built = JobCommandBuilder::build_check_status($node); break;
			case 'install_report':      $built = JobCommandBuilder::build_install_report($node); break;
			case 'disk_usage':          $built = JobCommandBuilder::build_disk_usage($node); break;
			case 'largest_files':       $built = JobCommandBuilder::build_largest_files($node); break;
			case 'container_inventory': $built = JobCommandBuilder::build_container_inventory($node); break;
			case 'listening_sockets':   $built = JobCommandBuilder::build_listening_sockets($node); break;
			case 'site_state_report':   $built = JobCommandBuilder::build_site_state_report($node); break;
			case 'net_health':          $built = JobCommandBuilder::build_net_health($node); break;
			case 'web_workers':         $built = JobCommandBuilder::build_web_workers($node); break;
			case 'top_processes':       $built = JobCommandBuilder::build_top_processes($node); break;
			case 'php_sandbox_status':  $built = JobCommandBuilder::build_php_sandbox_status($node); break;
			case 'vault_unlocker_counts': $built = JobCommandBuilder::build_vault_unlocker_counts($node); break;
			case 'quiet_check':         $built = JobCommandBuilder::build_quiet_check($node); break;
			case 'mailbox_status':
				$built = JobCommandBuilder::build_mailbox_status($node, isset($in['domain']) ? (string)$in['domain'] : null);
				break;
			case 'relay_status':        $built = JobCommandBuilder::build_relay_status($node); break;
			case 'site_validations':    $built = JobCommandBuilder::build_site_validations($node); break;
			case 'package_signatures':  $built = JobCommandBuilder::build_package_signatures($node); break;
			case 'kernel_module':
				$built = JobCommandBuilder::build_kernel_module($node, (string)($in['module'] ?? ''));
				break;
			case 'mail_log_summary':
				$built = JobCommandBuilder::build_mail_log_summary($node, isset($in['hours']) && $in['hours'] !== '' ? $in['hours'] : 24);
				break;
			default:
				throw new Exception("'$word' is not an observe word that can be asked from here.");
		}
		// check_status on a node with no agent is the plane's own health probe
		// over HTTP (NodeHealthProbe), which also only reads.
		$probe = ($word === 'check_status' && is_array($built) && isset($built['probe']));
		$primitive = is_array($built) ? ($built['primitive'] ?? null) : null;
		if (!$probe && $primitive !== $word && !in_array($primitive, self::OLDER_NAMES[$word] ?? array(), true)) {
			throw new Exception("The plane built something other than '$word' for it, so it was not queued.");
		}
		return $built;
	}

	/**
	 * Why an ask is refused for naming a parameter its word does not take
	 * (KEYS), or null when every one is the word's own. A caller that spends
	 * something per ask (the support desk's daily reads) asks this first.
	 */
	public static function unknownParameter(string $word, array $in): ?string {
		$takes = self::KEYS[$word] ?? array();
		foreach (array_keys($in) as $key) {
			if (!in_array($key, $takes, true)) {
				// The key is the caller's text: only its safe characters are said back.
				$shown = substr(preg_replace('/[^A-Za-z0-9_.-]/', '', (string)$key), 0, 40);
				return "'$word' does not take '" . $shown . "'. "
					. ($takes ? 'It takes: ' . implode(', ', $takes) . '.' : 'It takes no parameters.');
			}
		}
		return null;
	}

	/**
	 * Queue the word as a job on the node's list and wait for it to settle, up
	 * to $ceiling seconds. $abort, when given, is asked between looks and ends
	 * the wait early. Returns ['job' => ManagementJob, 'status' => 'completed' |
	 * 'failed' | 'waiting' | 'aborted']; a job still waiting finishes on the
	 * node's list. Throws when the word cannot be built or queued.
	 */
	public static function ask($node, string $word, array $in, string $requested_by, $created_by,
			int $ceiling, ?callable $abort = null): array {
		$built = self::build($node, $word, $in);
		$recent = self::recentJob($node, $word);
		if ($recent !== null) {
			$slot = self::takeWaitSlot();
			if ($slot === null) {
				return array('job' => null, 'status' => 'busy');
			}
			return self::waitFor($recent, $ceiling, $abort, $slot) + array('reused' => true);
		}
		// Taken before the job is queued, so a busy answer leaves nothing on
		// the node's list and the caller simply asks again.
		$slot = self::takeWaitSlot();
		if ($slot === null) {
			return array('job' => null, 'status' => 'busy');
		}
		$job = ManagementJob::createFromBuild((int)$node->key, $word, $built,
			array('requested_by' => $requested_by), $created_by);
		return self::waitFor($job, $ceiling, $abort, $slot);
	}

	/**
	 * The job a word asked within its ONCE_IN_MINUTES already made on this
	 * node, newest first, or null: none was, or the word has no such limit.
	 */
	public static function recentJob($node, string $word) {
		$minutes = self::ONCE_IN_MINUTES[$word] ?? 0;
		if ($minutes <= 0 || !$node) {
			return null;
		}
		$job = (new MultiManagementJob(array('node_id' => (int)$node->key, 'job_type' => $word, 'deleted' => false),
			array('mjb_management_job_id' => 'DESC'), 1))->first();
		if ($job === null) {
			return null;
		}
		$made = strtotime((string)$job->get('mjb_create_time') . ' UTC');
		return ($made !== false && $made > time() - $minutes * 60) ? $job : null;
	}

	/**
	 * One of the WAIT_SLOTS places to wait in, held until released or until
	 * the request ends; null when every one is taken. A command-line run holds
	 * no web worker, so it always gets one (true); $web says which this is.
	 *
	 * @return resource|true|null
	 */
	public static function takeWaitSlot(?bool $web = null) {
		if (!($web ?? PHP_SAPI !== 'cli')) {
			return true;
		}
		$base = sys_get_temp_dir() . '/joinery_observe_wait_' . md5((string)PathHelper::getSiteRoot()) . '_';
		for ($i = 0; $i < self::WAIT_SLOTS; $i++) {
			$handle = @fopen($base . $i . '.lock', 'c');
			if ($handle === false) {
				continue;
			}
			if (flock($handle, LOCK_EX | LOCK_NB)) {
				return $handle;
			}
			fclose($handle);
		}
		return null;
	}

	/** @param resource|true|null $slot */
	public static function releaseWaitSlot($slot): void {
		if (is_resource($slot)) {
			flock($slot, LOCK_UN);
			fclose($slot);
		}
	}

	/**
	 * Wait for a queued job to settle, up to $ceiling seconds, as ask() does.
	 * For a caller that queued its own job (mail_test_send, an operate word
	 * with its own action).
	 */
	public static function waitFor($job, int $ceiling, ?callable $abort = null, $slot = null): array {
		$slot = $slot ?? self::takeWaitSlot();
		if ($slot === null) {
			// Every place to wait is taken: look once, and a job still running
			// finishes on the node's list.
			$ceiling = 0;
		}
		$job_id = (int)$job->key;
		$deadline = microtime(true) + $ceiling;
		try {
			while (true) {
				$job = new ManagementJob($job_id, TRUE);
				$status = (string)$job->get('mjb_status');
				if ($status === 'completed' || $status === 'failed') {
					return array('job' => $job, 'status' => $status);
				}
				if (microtime(true) >= $deadline) {
					return array('job' => $job, 'status' => 'waiting');
				}
				if ($abort && $abort()) {
					return array('job' => $job, 'status' => 'aborted');
				}
				usleep((int)(self::POLL_SECONDS * 1000000));
			}
		} finally {
			self::releaseWaitSlot($slot);
		}
	}
}
