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
 * @version 1.1.0 - aih_gpu, aih_gpu_memory_gb (a PC's graphics card); lastPollAge()
 * @version 1.0.0
 */
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));

class AiHost extends SystemBase {
	public static $prefix = 'aih';
	public static $tablename = 'aih_ai_hosts';
	public static $access_class = 'config';
	public static $pkey_column = 'aih_ai_host_id';

	const STATE_PREPARING = 'preparing';
	const STATE_READY     = 'ready';
	const STATE_PROBLEM   = 'problem';

	/** The purpose its credential is minted for (plugin.json appAccess). */
	const PURPOSE = 'ai_host';

	/** Seconds a host may go quiet and still count as up for a job about to be sent. */
	const REACHABLE_SECONDS = 60;

	protected static $foreign_key_actions = array(
		'aih_usr_user_id'    => array('action' => 'permanent_delete'),
		'aih_apk_api_key_id' => array('action' => 'permanent_delete'),
	);

	public static $field_specifications = array(
		'aih_ai_host_id'      => array('type' => 'int8', 'is_nullable' => false, 'serial' => true, 'is_primary_key' => true),
		'aih_name'            => array('type' => 'varchar(64)', 'is_nullable' => false, 'required' => true),
		// The app credential the computer signs in with; one computer, one credential.
		'aih_apk_api_key_id'  => array('type' => 'int8', 'is_nullable' => false, 'required' => true, 'unique' => true),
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
		'aih_on_ac'           => array('type' => 'bool', 'is_nullable' => true),
		'aih_free_disk_gb'    => array('type' => 'int4', 'is_nullable' => true),
		'aih_last_poll_time'  => array('type' => 'timestamp(6)', 'is_nullable' => true),
		'aih_create_time'     => array('type' => 'timestamp(6)', 'is_nullable' => false, 'default' => 'now()'),
		'aih_delete_time'     => array('type' => 'timestamp(6)', 'is_nullable' => true),
	);

	public static $json_vars = array('aih_models');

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

	/** Remove the computer: its credential is revoked, then the row. */
	public function remove(): void {
		$key = new ApiKey((int)$this->get('aih_apk_api_key_id'), TRUE);
		if ($key->key && !$key->get('apk_delete_time')) {
			$key->soft_delete();
		}
		AiHostJob::failWaitingFor((int)$this->key, 'The computer was removed from this site.');
		$this->soft_delete();
	}

	/**
	 * Models served right now by hosts that are ready, live and asked within
	 * the stale window, as model id => facts. Where two hosts serve one id the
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
		$q = $db->prepare("SELECT aih_ai_host_id, aih_models FROM aih_ai_hosts
			JOIN apk_api_keys ON apk_api_key_id = aih_apk_api_key_id
			WHERE aih_delete_time IS NULL AND aih_state = 'ready'
			  AND apk_delete_time IS NULL AND apk_is_active = true
			  AND aih_last_poll_time > now() - (INTERVAL '1 minute' * ?)
			ORDER BY aih_ai_host_id");
		$q->execute(array($minutes));
		$out = array();
		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
			$models = json_decode((string)$row['aih_models'], true);
			foreach (is_array($models) ? $models : array() as $m) {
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

	/** The most recently heard-from host serving $model, whatever its age, or null. For an error message. */
	public static function lastSeenFor(string $model): ?AiHost {
		$best = null;
		foreach (new MultiAiHost(array('deleted' => false)) as $host) {
			foreach ($host->models() as $m) {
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
