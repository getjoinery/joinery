<?php
/**
 * AiHost — a computer paired with this site that runs AI work for it
 * (aih_ai_hosts): a Mac or a Windows PC running the Joinery Local AI app.
 *
 * The computer cannot be reached from the site, so it asks: every couple of seconds
 * it calls joinery_ai/ai_host_poll with its app credential (purpose `ai_host`,
 * AppAccess), reports what it serves, and takes any waiting job (AiHostJob).
 * This row is what the site knows about it: who paired it, the hardware, the
 * models it serves with their facts, and when it last asked.
 *
 * The credential IS the computer's identity. Removing the row revokes the
 * credential; a credential revoked anywhere else (the App Sessions list) leaves
 * the row with nothing that can act as it, and it is shown as removed.
 *
 * The models it serves become the `paired` endpoint's catalog
 * (AiEndpointRegistry, models_source paired_hosts) while it is ready and has
 * asked within joinery_ai_paired_host_stale_minutes.
 *
 * @version 1.5.0 - its address for programs (aih_programs_apk_id): newProgramAddress(), programAddress(), ofProgramAddress(); removing the computer ends it
 * @version 1.4.0 - the newer versions a computer offers (aih_updates), and the Ollama an admin asked it to update to (aih_update_asked)
 * @version 1.3.1 - written at the level that may change keys
 * @version 1.3.0 - an app that answers any program's request says so (aih_answers_programs); forPrograms()
 * @version 1.2.0 - a computer says which model is its own (aih_own_model) and when it is busy (aih_busy_time); other models it serves are offered only when an admin ticks them (aih_offered_models); busyFor()
 * @version 1.1.0 - aih_gpu, aih_gpu_memory_gb (a PC's graphics card); lastPollAge()
 * @version 1.0.0
 */
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));

class AiHost extends SystemBase {
	public static $prefix = 'aih';
	public static $tablename = 'aih_ai_hosts';
	public static $access_class = 'keys';
	public static $pkey_column = 'aih_ai_host_id';

	const STATE_PREPARING = 'preparing';
	const STATE_READY     = 'ready';
	const STATE_PROBLEM   = 'problem';

	/** The purpose its credential is minted for (plugin.json appAccess). */
	const PURPOSE = 'ai_host';

	/** Seconds a host may go quiet and still count as up for a job about to be sent. */
	const REACHABLE_SECONDS = 60;

	/** What a computer can update, as its report names it, and as a person reads it. */
	const UPDATE_NAMES = array('app' => 'Joinery Local AI', 'ollama' => 'Ollama');
	/** On offer; being fetched or tried; could not be installed; did not work, so the old one is back. */
	const UPDATE_STATES = array('offered', 'updating', 'failed', 'undone');

	/** In aih_programs_apk_id: its address was ended and the credential deleted for good since. Empty would say it never had one. */
	const ADDRESS_ENDED = 0;

	/** The most models read from one report. */
	const MAX_REPORTED_MODELS = 64;

	protected static $foreign_key_actions = array(
		'aih_usr_user_id'    => array('action' => 'permanent_delete'),
		'aih_apk_api_key_id' => array('action' => 'permanent_delete'),
		'aih_programs_apk_id' => array('action' => 'set_value', 'value' => self::ADDRESS_ENDED, 'source_table' => 'apk_api_keys'),
	);

	public static $field_specifications = array(
		'aih_ai_host_id'      => array('type' => 'int8', 'is_nullable' => false, 'serial' => true, 'is_primary_key' => true),
		'aih_name'            => array('type' => 'varchar(64)', 'is_nullable' => false, 'required' => true),
		// The app credential the computer signs in with; one computer, one credential.
		'aih_apk_api_key_id'  => array('type' => 'int8', 'is_nullable' => false, 'required' => true, 'unique' => true),
		// The credential (AiUse) in the address its app shows for programs; empty until the app asked for one.
		'aih_programs_apk_id' => array('type' => 'int8', 'is_nullable' => true, 'index' => true),
		// The admin who approved the pairing. The computer acts as them, so it
		// stops when they can no longer change settings.
		'aih_usr_user_id'     => array('type' => 'int4', 'is_nullable' => false, 'required' => true, 'index' => true),
		'aih_platform'        => array('type' => 'varchar(16)', 'is_nullable' => true),
		'aih_chip'            => array('type' => 'varchar(64)', 'is_nullable' => true),
		'aih_memory_gb'       => array('type' => 'int4', 'is_nullable' => true),
		// The graphics card as the computer names it, and its own memory (a PC; a Mac reports neither).
		'aih_gpu'             => array('type' => 'varchar(64)', 'is_nullable' => true),
		'aih_gpu_memory_gb'   => array('type' => 'int4', 'is_nullable' => true),
		'aih_app_version'     => array('type' => 'varchar(32)', 'is_nullable' => true),
		'aih_ollama_version'  => array('type' => 'varchar(32)', 'is_nullable' => true),
		// The ai_host_profiles.json profile it was handed.
		'aih_profile'         => array('type' => 'varchar(32)', 'is_nullable' => true),
		'aih_state'           => array('type' => 'varchar(16)', 'is_nullable' => false, 'default' => 'preparing'),
		// One line: a download's progress while preparing, the problem while in trouble.
		'aih_state_detail'    => array('type' => 'varchar(255)', 'is_nullable' => true),
		// [{id, tools, thinking, vision, context, loaded_context}] as the computer reported them.
		'aih_models'          => array('type' => 'jsonb', 'is_nullable' => true),
		// The model the computer prepared for itself; always offered. Empty from an app that does not say: the first it reported.
		'aih_own_model'       => array('type' => 'varchar(255)', 'is_nullable' => true),
		// Ids of the other models it serves that an admin chose to offer on this site.
		'aih_offered_models'  => array('type' => 'jsonb', 'is_nullable' => true),
		// When it last said it was working a job (for this site or another); null when it last said it was not.
		'aih_busy_time'       => array('type' => 'timestamp(6)', 'is_nullable' => true),
		// Its app takes a request as a program wrote it (AiHostJob, aij_path), which an app before 0.2.10 does not.
		'aih_answers_programs' => array('type' => 'bool', 'is_nullable' => false, 'default' => false),
		// [{name, version, state}] of what the computer could update: its app and its Ollama (UPDATE_*).
		'aih_updates'         => array('type' => 'jsonb', 'is_nullable' => true),
		// The version of Ollama an admin asked it to update to; empty once it was told.
		'aih_update_asked'    => array('type' => 'varchar(32)', 'is_nullable' => true),
		'aih_on_ac'           => array('type' => 'bool', 'is_nullable' => true),
		'aih_free_disk_gb'    => array('type' => 'int4', 'is_nullable' => true),
		'aih_last_poll_time'  => array('type' => 'timestamp(6)', 'is_nullable' => true),
		'aih_create_time'     => array('type' => 'timestamp(6)', 'is_nullable' => false, 'default' => 'now()'),
		'aih_delete_time'     => array('type' => 'timestamp(6)', 'is_nullable' => true),
	);

	public static $json_vars = array('aih_models', 'aih_offered_models', 'aih_updates');

	/** The live host a credential belongs to, or null. */
	public static function forCredential(int $api_key_id): ?AiHost {
		$hosts = new MultiAiHost(array('apk_api_key_id' => $api_key_id, 'deleted' => false));
		foreach ($hosts as $host) {
			return $host;
		}
		return null;
	}

	/** The models this host reported, as a list of fact arrays. */
	public function models(): array {
		$m = $this->get('aih_models');
		if (is_string($m)) {
			$m = json_decode($m, true);
		}
		return is_array($m) ? array_values(array_filter($m, 'is_array')) : array();
	}

	/** The id of the model that is the computer's own: the one it named, else the first it reported. Null when it serves none. */
	public function ownModel(): ?string {
		return self::ownOf((string)$this->get('aih_own_model'), $this->models());
	}

	private static function ownOf(string $named, array $models): ?string {
		$ids = array();
		foreach ($models as $m) {
			$id = is_array($m) ? trim((string)($m['id'] ?? '')) : '';
			if ($id !== '') $ids[] = $id;
		}
		if (!$ids) {
			return null;
		}
		return $named !== '' && in_array($named, $ids, true) ? $named : $ids[0];
	}

	/** Ids of the other models an admin chose to offer on this site. */
	public function offeredModels(): array {
		$o = $this->get('aih_offered_models');
		if (is_string($o)) {
			$o = json_decode($o, true);
		}
		return is_array($o) ? array_values(array_filter(array_map('strval', $o), 'strlen')) : array();
	}

	/** The reported models this site offers: its own, and the others ticked. */
	public function offeredFacts(): array {
		return self::offeredOf($this->models(), (string)$this->get('aih_own_model'), $this->offeredModels());
	}

	/** Pure: of $models, the own one and those whose id is in $ticked. */
	public static function offeredOf(array $models, string $named, array $ticked): array {
		$own = self::ownOf($named, $models);
		$out = array();
		foreach ($models as $m) {
			$id = is_array($m) ? trim((string)($m['id'] ?? '')) : '';
			if ($id !== '' && ($id === $own || in_array($id, $ticked, true))) {
				$out[] = $m;
			}
		}
		return $out;
	}

	/** Pure: what a report's `updates` says, one entry a program, less what is not understood. */
	public static function readUpdates($reported): array {
		$out = array();
		foreach (array_slice(is_array($reported) ? $reported : array(), 0, 8) as $u) {
			$name = is_array($u) ? ($u['name'] ?? null) : null;
			$version = is_array($u) && is_string($u['version'] ?? null) ? $u['version'] : '';
			if (is_string($name) && isset(self::UPDATE_NAMES[$name]) && in_array($u['state'] ?? null, self::UPDATE_STATES, true)
					&& strlen($version) <= 32 && preg_match('/^\d+(\.\d+){1,3}$/D', $version)) {
				$out[$name] = array('name' => $name, 'version' => $version, 'state' => $u['state']);
			}
		}
		return array_values($out);
	}

	/** What the computer last said it could update, by name. */
	public function updates(): array {
		$u = $this->get('aih_updates');
		if (is_string($u)) {
			$u = json_decode($u, true);
		}
		return array_column(self::readUpdates($u), null, 'name');
	}

	/** The version of Ollama it can be asked to update to, or null. */
	public function ollamaOnOffer(): ?string {
		$u = $this->updates()['ollama'] ?? null;
		return $u !== null && in_array($u['state'], array('offered', 'failed'), true) ? $u['version'] : null;
	}

	/** Did it say it was working within REACHABLE_SECONDS, or is it working a job of this site's? */
	public function busy(): bool {
		$t = $this->get('aih_busy_time');
		if ($t !== null && $t !== '' && time() - strtotime($t . ' UTC') <= self::REACHABLE_SECONDS) {
			return true;
		}
		return AiHostJob::hostBusy((int)$this->key);
	}

	/** Seconds since it last asked for work, or null when it never has. */
	public function secondsSincePoll(): ?int {
		$t = $this->get('aih_last_poll_time');
		if ($t === null || $t === '') {
			return null;
		}
		return max(0, time() - strtotime($t . ' UTC'));
	}

	/**
	 * Seconds since host $host_id was last heard from (a check-in, or a job's
	 * append or finish, AiHostAction::touch), read fresh from the database,
	 * or null when it never was or is gone.
	 */
	public static function lastPollAge(int $host_id): ?float {
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			"SELECT EXTRACT(EPOCH FROM (now() - aih_last_poll_time)) FROM aih_ai_hosts WHERE aih_ai_host_id = ? AND aih_last_poll_time IS NOT NULL");
		$q->execute(array($host_id));
		$v = $q->fetchColumn();
		return $v === false || $v === null ? null : max(0.0, (float)$v);
	}

	/** Is its credential still live? A credential revoked elsewhere leaves nothing to act as it. */
	public function credentialLive(): bool {
		$key = new ApiKey((int)$this->get('aih_apk_api_key_id'), TRUE);
		return $key->key && !$key->get('apk_delete_time') && $key->get('apk_is_active');
	}

	/** Its credential or its admin deleted for good takes this row along: the address for programs ends with it. */
	public function permanent_delete($debug = false) {
		if ($debug) {
			return parent::permanent_delete($debug);
		}
		return $this->alone(function () {
			self::endCredential((int)$this->get('aih_programs_apk_id'));
			return parent::permanent_delete();
		});
	}

	/** Remove the computer: its credential and its address for programs end, then the row. */
	public function remove(): void {
		$this->alone(function () {
			self::endCredential((int)$this->get('aih_apk_api_key_id'));
			self::endCredential((int)$this->get('aih_programs_apk_id'));
			AiHostJob::failWaitingFor((int)$this->key, 'The computer was removed from this site.');
			$this->soft_delete();
		});
	}

	/**
	 * Give the computer an address for programs, in place of any it has: the
	 * app shows it, and its programs reach this site's AI by it (AiUse). It
	 * belongs to the admin the computer acts as, and ends with the computer.
	 *
	 * @return string the password in it, which is not kept here
	 * @throws ApiKeyException when that admin may not have one, or the computer is gone
	 */
	public function newProgramAddress(): string {
		return $this->alone(function () {
			if ($this->get('aih_delete_time')) {
				throw new ApiKeyException('This computer was removed from this site.');
			}
			$made = ApiKey::CreateAppPassword((int)$this->get('aih_usr_user_id'), AiUse::PURPOSE, 'AI address of ' . $this->get('aih_name'));
			self::endCredential((int)$this->get('aih_programs_apk_id'));
			$this->set('aih_programs_apk_id', (int)$made['api_key']->key);
			$this->save();
			return $made['password'];
		});
	}

	/**
	 * How its address for programs stands: `none` when it never had one, `ended`
	 * when an admin ended it here, or `live`, with `id`, what its password
	 * begins with: the app sees by that whether it is the one it holds.
	 */
	public function programAddress(): array {
		$id = $this->get('aih_programs_apk_id');
		if ($id === null) {
			return array('state' => 'none');
		}
		$key = (int)$id !== self::ADDRESS_ENDED ? new ApiKey((int)$id, TRUE) : null;
		if (!$key || !$key->key || $key->get('apk_delete_time') || !$key->get('apk_is_active')) {
			return array('state' => 'ended');
		}
		$prefix = ApiKey::APP_PASSWORD_PREFIX;
		return array('state' => 'live', 'id' => $prefix . '-' . substr((string)$key->get('apk_public_key'), strlen($prefix)));
	}

	/** The computer whose app shows the address with this credential, a removed one too; null for one made on Your Computers. */
	public static function ofProgramAddress(int $api_key_id): ?AiHost {
		return (new MultiAiHost(array('programs_apk_id' => $api_key_id)))->first();
	}

	private static function endCredential(int $api_key_id): void {
		$key = $api_key_id ? new ApiKey($api_key_id, TRUE) : null;
		if ($key && $key->key && !$key->get('apk_delete_time')) {
			$key->soft_delete();
		}
	}

	/** Do $what in one transaction with this row locked and read again: an address made while the computer is removed would outlive it. */
	private function alone(callable $what) {
		$db = DbConnector::get_instance()->get_db_link();
		$own = !$db->inTransaction();
		if ($own) $db->beginTransaction();
		try {
			$db->prepare('SELECT 1 FROM aih_ai_hosts WHERE aih_ai_host_id = ? FOR UPDATE')->execute(array((int)$this->key));
			$this->load();
			$out = $what();
			if ($own) $db->commit();
			return $out;
		} catch (Throwable $e) {
			if ($own) $db->rollBack();
			throw $e;
		}
	}

	/**
	 * Models served right now by hosts that are ready, live and asked within
	 * the stale window, as model id => facts: each host's own model and the
	 * others an admin ticked for it, nothing else. Where two hosts serve one id the
	 * first-paired host's facts stand; either host may take the job.
	 *
	 * @return array<string,array{facts:array,host_ids:int[]}>
	 */
	public static function servedModels(): array {
		$minutes = (int)Globalvars::get_instance()->get_setting('joinery_ai_paired_host_stale_minutes');
		if ($minutes <= 0) {
			$minutes = 10;
		}
		$db = DbConnector::get_instance()->get_db_link();
		$q = $db->prepare("SELECT aih_ai_host_id, aih_models, aih_own_model, aih_offered_models FROM aih_ai_hosts
			JOIN apk_api_keys ON apk_api_key_id = aih_apk_api_key_id
			WHERE aih_delete_time IS NULL AND aih_state = 'ready'
			  AND apk_delete_time IS NULL AND apk_is_active = true
			  AND aih_last_poll_time > now() - (INTERVAL '1 minute' * ?)
			ORDER BY aih_ai_host_id");
		$q->execute(array($minutes));
		$out = array();
		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
			$models = json_decode((string)$row['aih_models'], true);
			$ticked = json_decode((string)$row['aih_offered_models'], true);
			$models = self::offeredOf(is_array($models) ? $models : array(), (string)$row['aih_own_model'],
				is_array($ticked) ? array_map('strval', $ticked) : array());
			foreach ($models as $m) {
				$id = is_array($m) ? trim((string)($m['id'] ?? '')) : '';
				if ($id === '') continue;
				if (!isset($out[$id])) {
					$out[$id] = array('facts' => $m, 'host_ids' => array());
				}
				$out[$id]['host_ids'][] = (int)$row['aih_ai_host_id'];
			}
		}
		return $out;
	}

	/**
	 * The host serving $model that asked most recently within REACHABLE_SECONDS,
	 * or null. What a job about to be sent asks: is anyone there to take it?
	 */
	public static function reachableFor(string $model): ?AiHost {
		$served = self::servedModels();
		if (!isset($served[$model])) {
			return null;
		}
		$best = null;
		foreach ($served[$model]['host_ids'] as $id) {
			$host = new AiHost($id, TRUE);
			$age = $host->secondsSincePoll();
			if ($age !== null && $age <= self::REACHABLE_SECONDS
					&& ($best === null || $age < $best->secondsSincePoll())) {
				$best = $host;
			}
		}
		return $best;
	}

	/**
	 * The computers that answer a program's request (AiUse), first-paired
	 * first, as id => the facts of the models this site offers from each, its
	 * own model first. Those there now, or with $now false also one that is
	 * asleep: what it serves is known all the same.
	 *
	 * @return array<int,array>
	 */
	public static function forPrograms(bool $now = true): array {
		$out = array();
		foreach (new MultiAiHost(array('deleted' => false), array('aih_ai_host_id' => 'ASC')) as $host) {
			$age = $host->secondsSincePoll();
			if (!$host->get('aih_answers_programs') || $host->get('aih_state') !== self::STATE_READY
					|| $age === null || ($now && $age > self::REACHABLE_SECONDS) || !$host->credentialLive()) {
				continue;
			}
			$own = $host->ownModel();
			$facts = $host->offeredFacts();
			usort($facts, function ($a, $b) use ($own) { return ($b['id'] === $own) <=> ($a['id'] === $own); });
			if ($facts) {
				$out[(int)$host->key] = $facts;
			}
		}
		return $out;
	}

	/**
	 * Is a reachable host serving $model busy (with this site's work or
	 * another's)? What a waiting request asks before giving up on being taken.
	 */
	public static function busyFor(string $model): bool {
		$served = self::servedModels();
		foreach ($served[$model]['host_ids'] ?? array() as $id) {
			$host = new AiHost($id, TRUE);
			$age = $host->secondsSincePoll();
			if ($age !== null && $age <= self::REACHABLE_SECONDS && $host->busy()) {
				return true;
			}
		}
		return false;
	}

	/** The most recently heard-from host serving $model, whatever its age, or null. For an error message. */
	public static function lastSeenFor(string $model): ?AiHost {
		$best = null;
		foreach (new MultiAiHost(array('deleted' => false)) as $host) {
			foreach ($host->offeredFacts() as $m) {
				if ((string)($m['id'] ?? '') !== $model) continue;
				$age = $host->secondsSincePoll();
				if ($age !== null && ($best === null || $age < $best->secondsSincePoll())) {
					$best = $host;
				}
			}
		}
		return $best;
	}
}

/** Filters on the model's own columns only (apk_api_key_id, deleted); the built-in query does them. */
class MultiAiHost extends SystemMultiBase {
	protected static $model_class = 'AiHost';
}
?>
