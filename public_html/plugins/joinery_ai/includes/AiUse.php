<?php
/**
 * AiUse — the address a computer that uses this site's AI is given
 * (`/joinery_ai/use/PASSWORD/v1`, routed here by serve.php).
 *
 * Any program that lets its user add an AI of their own takes that address.
 * Its request goes, as the program wrote it, to a computer paired with this
 * site (AiHostJob), which answers it as it answers a program at home; the
 * answer comes back through here as it is made.
 *
 * WHO. The password is an app credential of the purpose `ai_use`. Each
 * computer that runs AI gets one by itself, and its app shows the address
 * (ai_host_address); it ends with that computer. Others are made on Your
 * Computers, one for a computer that uses the AI, and all are ended there.
 * It stands in the address, since
 * many programs have no good place for a key and some want one whatever it is;
 * with it there no header is looked at. Without it there, `Authorization:
 * Bearer` or `x-api-key` carries it. It opens nothing else, and nothing else
 * opens this. Programs show the address in their error messages and people pass
 * those on, so everything refused over an address with the password in it is a
 * 400, the status the fewest of them print it with. What PHP itself could write
 * to a log loses the password first (forgetPassword()).
 *
 * WHAT. The list of models (models()), and POST in the three common forms
 * (FORMS). `/v1` may be missing or be there twice. A model this site does not
 * offer is answered by the own model of the computer whose app shows the
 * address, else by the site's default one, or the first computer's own.
 *
 * THE ANSWER. Apache holds back what PHP writes until FILLER_BYTES are there, so
 * each piece of a stream is followed by a comment line of that size, which the
 * form of a stream has for this (server-sent events; every program skips them).
 * While the computer says nothing yet, the same lines keep the connection from
 * being given up on the way, and tell this side when the program hung up: then
 * the computer is told to stop.
 *
 * Nothing of a request or an answer is logged, and the row it passes through is
 * deleted at the end.
 *
 * @version 1.3.0 - the list of models says how much each takes in (context_length)
 * @version 1.2.0 - the address a computer's app shows: refused once that computer was removed, and its own model answers for a name nobody has
 * @version 1.1.1 - a place is a database lock, given back however the request ends
 * @version 1.1.0 - busy is a 503 with Retry-After; programs hold a third of the PHP workers at most
 */
class AiUse {

	/** The purpose of the credential (plugin.json appAccess). */
	const PURPOSE = 'ai_use';

	const ROUTE = '/joinery_ai/use';

	/** What can be asked of a model, and in whose way: OpenAI's two, Anthropic's. */
	const FORMS = array('/v1/chat/completions', '/v1/responses', '/v1/messages');

	/** A full window of text is under 1 MB; pictures are more. */
	const MAX_BODY_BYTES = 10485760;

	/** More than Apache holds back of what PHP writes. */
	const FILLER_BYTES = 8192;

	/** Seconds between two looks at the answer, and between two signs of life. */
	const LOOK_SECONDS = 0.15;
	const SIGN_OF_LIFE_SECONDS = 2.0;

	/**
	 * Seconds without a word from the computer after which the answer is begun
	 * from here, so that nothing on the way gives the connection up. Until then
	 * the program gets the computer's own status. A program that wants its
	 * answer in one piece expects to wait.
	 */
	const BEGIN_STREAM_AFTER = 10;
	const BEGIN_WHOLE_AFTER = 60;

	/** Seconds a computer that has the request may be silent: it asks every two whether to go on. */
	const HEARD_SECONDS = 60;

	/** The database locks that are the places of open requests, numbered from 1. */
	const PLACES = 'joinery_ai_use';

	/** Seconds after which a program told that the computer is busy should ask again. */
	const BUSY_ASK_AGAIN = 2;

	/**
	 * How many requests may be open at once: the setting, and never more than a
	 * third of the site's PHP workers. An open request keeps one, and the others
	 * answer the site's visitors and the computer that runs the AI: with all of
	 * them taken, the answer they wait for could not come in.
	 */
	public static function atOnce(?int $workers = null): int {
		$set = (int)Globalvars::get_instance()->get_setting('joinery_ai_use_at_once');
		return max(1, min($set, (int)round(($workers ?? self::phpWorkers()) / 3)));
	}

	/**
	 * Take one of $most places for this request; false with none free. A place
	 * is a lock on this process's own database connection, so it is given back
	 * however the process ends, killed by a reload of PHP included.
	 */
	private static function takePlace(int $most): bool {
		$q = DbConnector::get_instance()->get_db_link()->prepare('SELECT pg_try_advisory_lock(hashtext(?), ?)');
		for ($n = 1; $n <= $most; $n++) {
			$q->execute(array(self::PLACES, $n));
			if ($q->fetchColumn()) return true;
		}
		return false;
	}

	/** This server's PHP workers; the 5 PHP comes with when that cannot be read. */
	private static function phpWorkers(): int {
		$conf = '';
		foreach (glob('/etc/php/' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '/fpm/pool.d/*.conf') ?: array() as $file) {
			$conf .= (string)@file_get_contents($file) . "\n";
		}
		return self::workersIn($conf) ?? 5;
	}

	/** `pm.max_children` of the [www] pool as PHP-FPM reads its files: the last one counts. Pure. */
	public static function workersIn(string $conf): ?int {
		$pool = $workers = null;
		foreach (explode("\n", $conf) as $line) {
			if (preg_match('/^\s*\[([^\]]+)\]/', $line, $m)) {
				$pool = trim($m[1]);
			} elseif ($pool === 'www' && preg_match('/^\s*pm\.max_children\s*=\s*"?(\d+)/', $line, $m)) {
				$workers = (int)$m[1];
			}
		}
		return $workers;
	}

	/** The address a computer is given, with its password in it. */
	public static function address(string $password): string {
		return LibraryFunctions::get_absolute_url(self::ROUTE . '/' . $password . '/v1');
	}

	/**
	 * The addresses there are, first made first.
	 *
	 * @return array<int,ApiKey> by credential id; apk_name is the name of the computer it was made for
	 */
	public static function computers(): array {
		$out = array();
		foreach (new MultiApiKey(array('purpose' => self::PURPOSE, 'deleted' => false), array('apk_api_key_id' => 'ASC')) as $credential) {
			$out[(int)$credential->key] = $credential;
		}
		return $out;
	}

	/** Answer one request at the address. */
	public static function handle(): void {
		list($password, $in_address, $path) = self::readAddress(
			(string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH), $_SERVER);
		self::forgetPassword($password);
		$answer = new AiUseAnswer($in_address);
		$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');

		$who = ApiAuth::authenticateProgram($password, self::PURPOSE);
		$shown_by = isset($who['refused']) ? null : AiHost::ofProgramAddress((int)$who['api_entry']->key);
		// Its credential may have been revoked elsewhere than on Your Computers.
		if ($shown_by && ($shown_by->get('aih_delete_time') || !$shown_by->credentialLive())) {
			$who['refused'] = 'The computer this address came from was removed from this site';
		}
		if (isset($who['refused'])) {
			$answer->refuse(401, $who['refused'] . (AppAccess::isAvailable(self::PURPOSE)
				? '. Copy the address again from Joinery Local AI, or make another under Joinery AI, Your Computers.'
				: '. An administrator can turn it on again; this address then works as before.'));
			return;
		}
		if ($method === 'OPTIONS') {
			$answer->pagesMay();
			return;
		}
		if ($method === 'GET' && $path === '/models') {
			$answer->whole(self::models(AiHost::forPrograms(false), isset($_GET['client_version'])));
			return;
		}
		$form = null;
		foreach (self::FORMS as $f) {
			if ($method === 'POST' && self::afterVersion($f) === $path) $form = $f;
		}
		if ($form === null) {
			$answer->refuse(404, 'Nothing answers ' . $method . ' ' . $path . ' here. There are GET /v1/models and POST ' . implode(', ', self::FORMS) . '.');
			return;
		}
		$body = (string)file_get_contents('php://input', false, null, 0, self::MAX_BODY_BYTES + 1);
		if (strlen($body) > self::MAX_BODY_BYTES) {
			$answer->refuse(413, 'The request is larger than ' . (int)(self::MAX_BODY_BYTES / 1048576) . ' MB.');
			return;
		}
		$asked = json_decode($body);
		if (!is_object($asked)) {
			$answer->refuse(400, 'The request is not a JSON object.');
			return;
		}
		$there = AiHost::forPrograms();
		if (!$there) {
			$answer->refuse(503, self::nobodyThere());
			return;
		}
		$most = self::atOnce();
		$model = self::modelFor(is_string($asked->model ?? null) ? $asked->model : '', $there,
			(string)($there[$shown_by ? (int)$shown_by->key : 0][0]['id'] ?? Globalvars::get_instance()->get_setting('joinery_ai_default_model')));
		$streamed = ($asked->stream ?? false) === true;
		unset($asked);
		if (!self::takePlace($most)) {
			$answer->refuse(503, 'The computer that runs the AI is busy: ' . $most . ' request' . ($most === 1 ? '' : 's') . ' wait here already. Try again in a moment.', self::BUSY_ASK_AGAIN);
			return;
		}
		$job = AiHostJob::enqueueForProgram($model, $form, $body);
		unset($body);
		self::passThrough($answer, $job, $model, $form, $streamed);
	}

	/**
	 * What an address says: the password, whether it stood in the address, and
	 * what is asked for, without `/v1`. Pure.
	 *
	 * @param array $server the headers, as $_SERVER has them
	 * @return array{0:string,1:bool,2:string}
	 */
	public static function readAddress(string $path, array $server): array {
		$rest = substr($path, strlen(self::ROUTE));
		if (preg_match('#^/([^/]*)(.*)$#s', $rest, $m) && ApiKey::SplitAppPassword(rawurldecode($m[1])) !== null) {
			return array(rawurldecode($m[1]), true, self::afterVersion($m[2]));
		}
		$key = trim((string)($server['HTTP_X_API_KEY'] ?? ''));
		if (preg_match('/^Bearer\s+(.+)$/i', trim((string)($server['HTTP_AUTHORIZATION'] ?? $server['REDIRECT_HTTP_AUTHORIZATION'] ?? '')), $m)) {
			$key = trim($m[1]);
		}
		return array($key, false, self::afterVersion($rest));
	}

	/** A path without the `/v1` in front: a program may add its own to the address, or leave it out, or put a `/` between. Pure. */
	public static function afterVersion(string $path): string {
		while (true) {
			if (strpos($path, '/v1/') === 0) $path = substr($path, 3);
			elseif (strpos($path, '//') === 0) $path = substr($path, 1);
			else return $path;
		}
	}

	/** Take the password out of everything a log line could be written from. */
	private static function forgetPassword(string $password): void {
		if ($password === '') {
			return;
		}
		$without = function ($value) use ($password) {
			return is_string($value) ? str_ireplace(array($password, rawurlencode($password)), '***', $value) : $value;
		};
		$_SERVER = array_map($without, $_SERVER);
		$_GET = array_map($without, $_GET);
		$_REQUEST = array_map($without, $_REQUEST);
	}

	/** The model a request is for: the one it names, or $default, when a computer that is there offers it; else the first computer's own. Pure. */
	public static function modelFor(string $named, array $there, string $default = ''): string {
		foreach (array($named, $default) as $wanted) {
			foreach ($there as $facts) {
				if (in_array($wanted, array_column($facts, 'id'), true)) return $wanted;
			}
		}
		return (string)(reset($there)[0]['id'] ?? '');
	}

	/** Why no computer can take a request, for the person who reads it in their program. */
	public static function nobodyThere(): string {
		$asleep = null;
		$old = null;
		foreach (new MultiAiHost(array('deleted' => false), array('aih_ai_host_id' => 'ASC')) as $host) {
			$age = $host->secondsSincePoll();
			if ($age === null || !$host->credentialLive()) continue;
			if ($age > AiHost::REACHABLE_SECONDS) {
				if ($asleep === null || $age < $asleep->secondsSincePoll()) $asleep = $host;
			} elseif ($host->get('aih_state') !== AiHost::STATE_READY) {
				return $host->get('aih_name') . ' is not ready yet. Joinery Local AI on it says why.';
			} elseif (!$host->get('aih_answers_programs')) {
				$old = $host;
			}
		}
		if ($old !== null) {
			return $old->get('aih_name') . ' has an older Joinery Local AI, which answers this site alone. Install the new version on it.';
		}
		if ($asleep !== null) {
			return $asleep->get('aih_name') . ' cannot be reached: it last checked in ' . PairedHostProvider::ago((int)$asleep->secondsSincePoll())
				. '. It may be asleep, off, or offline.';
		}
		return 'No computer that runs AI was added to this site.';
	}

	/**
	 * The list of models, each once, with the window it runs with: a program
	 * that is not told one guesses, and its long chats fail on a smaller one.
	 * Of several computers with one model the smallest window is told, since any
	 * of them may answer. Codex asks with its `client_version` and shows what it
	 * is told only in its own form.
	 */
	public static function models(array $hosts, bool $for_codex): array {
		$facts = array();
		foreach ($hosts as $of_host) {
			foreach ($of_host as $f) {
				$id = (string)$f['id'];
				$facts[$id] = $facts[$id] ?? $f;
				$least = (int)($facts[$id]['loaded_context'] ?? 0);
				$window = (int)($f['loaded_context'] ?? 0);
				if ($window > 0 && ($least === 0 || $window < $least)) $facts[$id]['loaded_context'] = $window;
			}
		}
		if (!$for_codex) {
			$list = array();
			foreach ($facts as $id => $f) {
				$window = (int)($f['loaded_context'] ?? 0);
				$list[] = array('id' => (string)$id, 'object' => 'model', 'created' => 0, 'owned_by' => 'joinery-local-ai')
					+ ($window > 0 ? array('context_length' => $window) : array());
			}
			return array('object' => 'list', 'data' => $list);
		}
		$models = array();
		foreach (array_values($facts) as $i => $f) {
			$label = AiEndpointRegistry::model((string)$f['id'])['label'] ?? '';
			$models[] = self::codexModel($f, (string)$label !== '' ? (string)$label : (string)$f['id'], $i);
		}
		return array('models' => $models);
	}

	/**
	 * One model as Codex wants it told (its ModelInfo; every field here is one
	 * it insists on, or one with a fact of ours). With the real window it
	 * shortens a chat in time by itself. A Codex that wants more shows its own
	 * names instead and still works. Pure.
	 */
	public static function codexModel(array $facts, string $label, int $place): array {
		$window = (int)($facts['loaded_context'] ?? 0) ?: (int)($facts['context'] ?? 0);
		$model = array(
			'slug' => (string)$facts['id'],
			'display_name' => $label,
			'description' => 'Runs on a computer of your own, through your Joinery site.',
			'supported_reasoning_levels' => array(),
			'shell_type' => 'shell_command',
			'visibility' => 'list',
			'supported_in_api' => true,
			'priority' => $place,
			'availability_nux' => null,
			'upgrade' => null,
			'base_instructions' => self::INSTRUCTIONS,
			'supports_reasoning_summaries' => false,
			'support_verbosity' => false,
			'default_verbosity' => null,
			'apply_patch_tool_type' => null,
			'truncation_policy' => array('mode' => 'bytes', 'limit' => 10000),
			'supports_parallel_tool_calls' => false,
			'experimental_supported_tools' => array(),
			'input_modalities' => empty($facts['vision']) ? array('text') : array('text', 'image'),
		);
		if ($window > 0) {
			$model += array('context_window' => $window, 'max_context_window' => $window);
		}
		return $model;
	}

	/** What Codex tells a model it learned of here; it insists on some. Its tools are described to the model apart. */
	const INSTRUCTIONS = <<<'TEXT'
You are a coding agent working in a person's project on their computer. You work with the tools you are given: you run commands, read files and change them until the task is done.

How to work:
- Find out before you change anything. Read the files that matter and look at how the code around them is written. Prefer fast searches such as `rg` when it is there.
- Do what was asked, at its cause, with the smallest change that does it well. Keep to the style of the project. Leave unrelated code and unrelated problems alone, and mention them at the end.
- After a change, check it: run the tests or the program that show whether it works. If a check fails, read what it says and go on until it passes or you know why it cannot.
- Never undo or overwrite changes you did not make. Do not commit, delete or install anything unless you were asked to.
- Follow any AGENTS.md file of the project for the files below it. What the person says comes first.
- Work on by yourself while you can. Ask only when the answer changes what you would do and you cannot find it out.

How to answer:
- Be brief and plain. Before a group of commands, say in one short sentence what you are about to do.
- At the end say what you changed, in which files, and what you checked. Say so when something is not done or was not checked.
- Name files by their path. Do not paste whole files the person can open.
TEXT;

	/** Give a computer's answer to the queued request $job to the program. */
	private static function passThrough(AiUseAnswer $answer, int $job, string $model, string $form, bool $streamed): void {
		// The program hanging up is noticed below, where the computer is told.
		ignore_user_abort(true);
		set_time_limit(0);
		$open = true;
		$end = function () use ($job, &$open) {
			if (!$open) return;
			$open = false;
			AiHostJob::cancel($job);
			AiHostJob::release($job);
		};
		// Whatever ends this process, the text does not stay behind.
		register_shutdown_function($end);
		try {
			$why = self::follow($answer, $job, $model, $form, $streamed);
			if ($why !== null) {
				$answer->fail($form, $why);
			}
		} finally {
			$end();
		}
	}

	/** Pass the answer on until its end. Null when it is over; else why it failed. */
	private static function follow(AiUseAnswer $answer, int $job, string $model, string $form, bool $streamed): ?string {
		$wait = new AiHostWait($model, max(10, (int)Globalvars::get_instance()->get_setting('joinery_ai_local_timeout_seconds') ?: 300));
		$offset = 0;
		$heard_check = 0.0;
		while (true) {
			$r = AiHostJob::readFrom($job, $offset);
			if ($r === null) {
				return 'The request was removed on the site.';
			}
			if ($r['code'] !== null) {
				$answer->begin($r['code'], (string)$r['type']);
			}
			if ($r['text'] !== '') {
				$offset = $r['offset'];
				$answer->piece($r['text']);
			}
			switch ($r['status']) {
				case AiHostJob::STATUS_DONE:
					$answer->end($form);
					return null;
				case AiHostJob::STATUS_CANCELLED:
					return 'The request was stopped on the site.';
				case AiHostJob::STATUS_FAILED:
					return (string)($r['error'] ?? 'The computer did not say why.');
				case AiHostJob::STATUS_WAITING:
					$over = $wait->over();
					if ($over === AiHostWait::NOBODY) {
						return AiHost::forPrograms() ? 'No computer took the request.' : self::nobodyThere();
					}
					if ($over === AiHostWait::BUSY) {
						return 'The computer was busy with other work for ' . (int)$wait->seconds() . ' seconds and did not get to this request.';
					}
					break;
				default:
					// How long the model may think is the computer's to say. Here
					// it counts whether the computer is still there.
					$now = microtime(true);
					if ($r['host_id'] !== null && $now - $heard_check >= 1.0) {
						$heard_check = $now;
						$age = AiHost::lastPollAge((int)$r['host_id']);
						if ($age === null || $age > self::HEARD_SECONDS) {
							return 'The computer took the request, then was not heard from for ' . ($age === null ? 'a while' : (int)$age . ' seconds') . '.';
						}
					}
			}
			if (!$answer->begun() && $wait->seconds() > ($streamed ? self::BEGIN_STREAM_AFTER : self::BEGIN_WHOLE_AFTER)) {
				$answer->begin(200, $streamed ? 'text/event-stream' : 'application/json', true);
			}
			if (!$answer->alive()) {
				return null;
			}
			usleep((int)(self::LOOK_SECONDS * 1000000));
		}
	}
}
