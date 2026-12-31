<?php
/**
 * joinery_ai/ai_host_poll — a paired computer checks in: it reports what it
 * is and what it serves, gets its profile (the model to run and how), and,
 * when it is ready and idle, takes the next waiting job.
 *
 * Called every couple of seconds. The report replaces what the site would
 * otherwise learn by asking Ollama itself (`/api/show`), which it cannot
 * reach. A model is offered to the site only once the computer says it is
 * ready and lists it, and only when it is the computer's own model
 * (`own_model`) or one an admin ticked on Your Computers. The first time it is
 * ready, its own model becomes the default for new chats if the default names
 * nothing this site can reach. A computer working a job for another site says
 * `busy`, so requests here wait for it instead of calling it unreachable.
 *
 * A computer also says what it could update. An admin's Update for its Ollama
 * is handed over once, to a check-in that is not made during a job, and only
 * while the computer still offers that very version.
 *
 * `web_search` says whether this site makes web searches for the programs that
 * use the computer's AI (ai_host_search).
 *
 * `program_address` says how the address its app shows for programs stands
 * (AiHost::programAddress()). An app that does not hold the one that is live
 * asks for one (ai_host_address); one an admin ended here it does not ask for
 * by itself.
 *
 * @version 1.7.0 - says how the computer's address for programs stands (program_address)
 * @version 1.6.0 - says whether this site searches the web for programs (web_search)
 * @version 1.5.0 - reads the report's updates, and hands over the update an admin asked for (do_update)
 * @version 1.4.1 - a name another endpoint declares is not made the site's default model
 * @version 1.4.0 - the report's answers_programs: this computer is handed the requests of computers that use this site's AI
 * @version 1.3.0 - answers with the models the computer may have beside its own (optional_models)
 * @version 1.2.0 - the report's own_model (always offered, the default at first ready) and busy; up to 64 models read; a job is handed over only for a model this site offers
 * @version 1.1.0 - reads the graphics card (gpu, gpu_memory_gb); the profile by forComputer(); a computer below every profile is told what it lacks (shortfall)
 * @version 1.0.0
 */

function ai_host_poll_logic(array $input): LogicResult {
	$host = AiHostAction::callingHost();
	if (!$host) {
		return AiHostAction::unpaired();
	}

	$report = is_array($input['report'] ?? null) ? $input['report'] : array();
	$text = function ($key, $max) use ($report) {
		$v = isset($report[$key]) && is_scalar($report[$key]) ? trim((string)$report[$key]) : '';
		return $v === '' ? null : mb_substr($v, 0, $max);
	};
	$int = function ($key, $min, $max) use ($report) {
		if (!isset($report[$key]) || !is_numeric($report[$key])) return null;
		return max($min, min($max, (int)$report[$key]));
	};

	$was_ready = (string)$host->get('aih_state') === AiHost::STATE_READY;
	$memory_gb = $int('memory_gb', 0, 65536);
	foreach (array(
		'aih_app_version'    => $text('app_version', 32),
		'aih_ollama_version' => $text('ollama_version', 32),
		'aih_chip'           => $text('chip', 64),
		'aih_gpu'            => $text('gpu', 64),
		'aih_platform'       => $text('platform', 16),
		'aih_state_detail'   => $text('state_detail', 255),
	) as $col => $value) {
		$host->set($col, $value);
	}
	if ($memory_gb !== null) $host->set('aih_memory_gb', $memory_gb);
	$host->set('aih_gpu_memory_gb', $int('gpu_memory_gb', 0, 1024));
	$host->set('aih_free_disk_gb', $int('free_disk_gb', 0, 1048576));
	$host->set('aih_on_ac', isset($report['on_ac']) ? (bool)$report['on_ac'] : null);

	$state = (string)($report['state'] ?? '');
	if (!in_array($state, array(AiHost::STATE_PREPARING, AiHost::STATE_READY, AiHost::STATE_PROBLEM), true)) {
		$state = AiHost::STATE_PREPARING;
	}

	// The profile follows the memory (and on a PC the graphics card) the computer reports.
	$computer = array((string)$host->get('aih_platform'), (int)($memory_gb ?? $host->get('aih_memory_gb') ?? 0),
		$host->get('aih_gpu_memory_gb') === null ? null : (int)$host->get('aih_gpu_memory_gb'),
		$host->get('aih_gpu') === null ? null : (string)$host->get('aih_gpu'));
	$profile = AiHostProfiles::forComputer(...$computer);
	$shortfall = $profile === null ? AiHostProfiles::shortfall(...$computer) : null;
	$host->set('aih_profile', $profile ? mb_substr((string)($profile['key'] ?? ''), 0, 32) : null);
	if ($profile === null) {
		$state = AiHost::STATE_PROBLEM;
		$host->set('aih_state_detail', mb_substr((string)$shortfall, 0, 255));
	}

	$models = array();
	foreach (array_slice(is_array($report['models'] ?? null) ? $report['models'] : array(), 0, AiHost::MAX_REPORTED_MODELS) as $m) {
		if (!is_array($m)) continue;
		$id = trim((string)($m['id'] ?? ''));
		if ($id === '' || mb_strlen($id) > 255) continue;
		$thinking = (string)($m['thinking'] ?? 'none');
		$models[] = array(
			'id'             => $id,
			'tools'          => !empty($m['tools']),
			'thinking'       => in_array($thinking, array('none', 'optional', 'always'), true) ? $thinking : 'none',
			'vision'         => !empty($m['vision']),
			'context'        => isset($m['context']) && (int)$m['context'] > 0 ? (int)$m['context'] : null,
			'loaded_context' => isset($m['loaded_context']) && (int)$m['loaded_context'] > 0 ? (int)$m['loaded_context'] : null,
		);
	}
	// Ready means serving something.
	if ($state === AiHost::STATE_READY && !$models) {
		$state = AiHost::STATE_PREPARING;
	}
	$host->set('aih_models', $models);
	$own = trim((string)(is_scalar($report['own_model'] ?? null) ? $report['own_model'] : ''));
	$host->set('aih_own_model', $own !== '' && in_array($own, array_column($models, 'id'), true) ? $own : null);
	$host->set('aih_answers_programs', !empty($report['answers_programs']));
	$host->set('aih_updates', AiHost::readUpdates($report['updates'] ?? null));
	$do_update = null;
	$asked = (string)$host->get('aih_update_asked');
	if ($asked !== '' && empty($report['busy'])) {
		$do_update = $host->ollamaOnOffer() === $asked ? $asked : null;
		$host->set('aih_update_asked', null);
	}
	$host->set('aih_busy_time', !empty($report['busy']) ? gmdate('Y-m-d H:i:s') : null);
	$host->set('aih_state', $state);
	$host->set('aih_last_poll_time', gmdate('Y-m-d H:i:s'));
	$host->save();

	// The first time a computer is ready, new chats start on it when the
	// site's default names nothing it can reach. A name another endpoint
	// declares is that endpoint's model, so it is never set here.
	if ($state === AiHost::STATE_READY && !$was_ready) {
		$default = (string)Globalvars::get_instance()->get_setting('joinery_ai_default_model');
		AiEndpointRegistry::clearCache();
		if (($default === '' || AiEndpointRegistry::model($default) === null)
			&& !isset(AiEndpointRegistry::fixedModelIds()[(string)$host->ownModel()])) {
			Setting::put('joinery_ai_default_model', (string)$host->ownModel());
		}
	}

	$job = null;
	if ($state === AiHost::STATE_READY && !empty($input['want_job'])) {
		$job = AiHostJob::claimFor((int)$host->key, array_column($host->offeredFacts(), 'id'),
			(bool)$host->get('aih_answers_programs'));
	}

	return LogicResult::render(array(
		'host_id'    => (int)$host->key,
		'name'       => (string)$host->get('aih_name'),
		'profile'    => $profile,
		'shortfall'  => $shortfall,
		'optional_models' => $profile ? AiHostProfiles::optionalFor(...$computer) : array(),
		'ollama_env' => AiHostProfiles::ollamaEnv($profile, $computer[0]),
		'do_update'  => $do_update,
		'web_search' => WebSearch::offered(),
		'program_address' => $host->programAddress(),
		'job'        => $job,
		'poll_after' => 2,
	));
}

function ai_host_poll_logic_descriptor(): array {
	return AiHostAction::descriptor(
		'A paired computer checks in: reports its state and models, gets its profile, and takes a waiting job when idle',
		array(
			'report'   => array('type' => 'object', 'required' => true, 'label' => 'What the computer is and serves'),
			'want_job' => array('type' => 'bool', 'required' => false, 'label' => 'Idle and able to take a job'),
		)
	);
}
?>
