<?php
/** @joinery-test
 * name: joinery_ai_run_outcomes
 * tier: test-db
 * env: dev-only
 * needs: [test-db]
 * timeout: 120
 */
/**
 * How a run or a chat turn ends, and what it is charged for:
 *
 *  - the monthly cap counts every run that cost something, however it ended;
 *  - a provider that stops answering part way through ends the turn with the
 *    tokens its earlier calls spent: on the recipe run, which sends its failure
 *    email, and on the chat message, in the words each has for it;
 *  - a refusal is a refusal whether or not a tool call came with it;
 *  - a run still judging items is not reaped for its age, one gone quiet is;
 *  - query_model's "equals null" finds empty columns and "equals false" the
 *    rows that say no.
 *
 * The model is a stand-in served on this machine's loopback address
 * (fixtures/stand_in_model.php) through a catalog of its own; mail goes to a
 * capture. Runs on the test database.
 *
 * Run: php tests/run.php test-db --filter=joinery_ai_run_outcomes
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/llm_fixtures.php');
harness_boot();
require_once(PathHelper::getIncludePath('plugins/joinery_ai/tasks/RecipeDispatcher.php'));
harness_test_mode();
$db = DbConnector::get_instance()->get_db_link();

// ---------------------------------------------------------------------------
// The stand-in model server and a catalog that knows only it.

$sock = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
fclose($sock);
$server = proc_open(array(PHP_BINARY, '-S', '127.0.0.1:' . $port, __DIR__ . '/fixtures/stand_in_model.php'),
	array(0 => array('file', '/dev/null', 'r'), 1 => array('file', '/dev/null', 'w'), 2 => array('file', '/dev/null', 'w')), $pipes);
harness_defer(function () use ($server) { proc_terminate($server); proc_close($server); });
for ($i = 0; $i < 50 && !($up = @fsockopen('127.0.0.1', $port, $en, $es, 0.2)); $i++) usleep(100000);
if ($up) fclose($up);

/** Serve these stand-in models and no others, so there is no sibling to fall over to. */
function ro_catalog(array $ids, string $trust = 'cloud'): void {
	global $port;
	static $previous = null;
	$dir = harness_scratch_dir('run_outcomes_catalog');
	file_put_contents($dir . '/ai_endpoints.json', json_encode(array('endpoints' => array(array(
		'key' => 'standin', 'label' => 'Stand-in', 'dialect' => 'openai', 'base_url' => "http://127.0.0.1:$port/v1",
		'api_key_setting' => null, 'trust' => $trust, 'trust_note' => 'A stand-in.',
		'models' => array_map(function (string $id): array {
			return array('id' => $id, 'label' => 'Stand-in ' . $id, 'tier' => 'capable', 'thinking' => 'none', 'tools' => true,
				'context' => 32768, 'max_output' => 4096, 'cost' => array('input' => 10, 'output' => 50));
		}, $ids))))));
	file_put_contents($dir . '/ai_model_reference.json', '[]');
	$was = AiEndpointRegistry::useCatalogFiles($dir . '/ai_endpoints.json', $dir . '/ai_model_reference.json');
	AiEndpointRegistry::clearCache();
	if ($previous === null) {
		$previous = $was;
		harness_defer(function () use ($previous) {
			AiEndpointRegistry::useCatalogFiles($previous[0] ?? null, $previous[1] ?? null);
		});
	}
}
harness_set_setting_mem('joinery_ai_global_monthly_token_cap', '0');

$mail = array();
EmailSender::$capture = function ($template, $to, $vars, $message) use (&$mail) {
	$mail[] = array('to' => $to, 'subject' => (string)$message->getSubject());
	return true;
};
harness_defer(function () { EmailSender::$capture = null; });

$owner = make_user('RunOutcomes', 10);

function ro_recipe(int $owner_id, string $label, string $model = 'works'): Recipe {
	$r = new Recipe(NULL);
	$r->set('rcp_name', harness_fixture_name('outcomes ' . $label));
	$r->set('rcp_owner_user_id', $owner_id);
	$r->set('rcp_enabled', false);
	$r->set('rcp_mode', Recipe::MODE_AGENT);
	$r->set('rcp_prompt', 'Do the thing.');
	$r->set('rcp_model', $model);
	$r->set('rcp_max_iterations', 5);
	$r->set('rcp_max_tokens', 8000);
	$r->prepare();
	$r->save();
	harness_register_row('rcp_recipes', 'rcp_recipe_id', (int)$r->key);
	return new Recipe((int)$r->key, TRUE);
}

function ro_run(Recipe $recipe, string $status, array $columns = array()): RecipeRun {
	$run = new RecipeRun(NULL);
	$run->set('rcr_rcp_recipe_id', (int)$recipe->key);
	$run->set('rcr_status', $status);
	$run->set('rcr_trigger', RecipeRun::TRIGGER_MANUAL);
	foreach ($columns as $column => $value) $run->set($column, $value);
	$run->save();
	harness_register_row('rcr_recipe_runs', 'rcr_recipe_run_id', (int)$run->key);
	return $run;
}

try {

	// -----------------------------------------------------------------------
	section('The cap counts every run that cost something');

	$costed = ro_recipe((int)$owner->key, 'costed');
	$tokens = 1;
	foreach (array(RecipeRun::STATUS_SUCCESS, RecipeRun::STATUS_FAILED, RecipeRun::STATUS_TIMEOUT,
			RecipeRun::STATUS_RUNNING, RecipeRun::STATUS_INCOMPLETE, RecipeRun::STATUS_CANCELLED) as $status) {
		ro_run($costed, $status, array('rcr_started_time' => gmdate('Y-m-d H:i:s'),
			'rcr_input_tokens' => $tokens, 'rcr_output_tokens' => 0, 'rcr_cost_estimate' => '0.0100'));
		$tokens *= 10;
	}
	ro_run($costed, RecipeRun::STATUS_SUCCESS, array('rcr_started_time' => gmdate('Y-m-d H:i:s'),
		'rcr_input_tokens' => 5000000, 'rcr_output_tokens' => 0, 'rcr_cost_estimate' => '0'));
	$used = (new ReflectionMethod('CostGuard', 'tokensUsedSince'))->invoke(null, gmdate('Y-m-01 00:00:00'), (int)$costed->key);
	check($used === 111111, 'success, failed, timeout, running, incomplete and cancelled all count; a free run does not', (string)$used);

	// -----------------------------------------------------------------------
	section('A recipe whose provider stops answering part way through');

	ro_catalog(array('breaks'));
	$broken = ro_recipe((int)$owner->key, 'broken', 'breaks');
	$run = ro_run($broken, RecipeRun::STATUS_PENDING);
	RecipeRunner::run($run);
	$run = new RecipeRun((int)$run->key, TRUE);
	check($run->get('rcr_status') === RecipeRun::STATUS_FAILED, 'the run fails', $run->get('rcr_status') . ' ' . $run->get('rcr_error'));
	check(strpos((string)$run->get('rcr_error'), 'stand-in failure') !== false, 'with the provider\'s error', (string)$run->get('rcr_error'));
	check((int)$run->get('rcr_input_tokens') === 100 && (int)$run->get('rcr_output_tokens') === 20 && (float)$run->get('rcr_cost_estimate') > 0,
		'and the tokens and cost of the call before it',
		$run->get('rcr_input_tokens') . '/' . $run->get('rcr_output_tokens') . '/' . $run->get('rcr_cost_estimate'));
	check(count($mail) === 1 && strpos($mail[0]['subject'] ?? '', 'outcomes broken') !== false && strpos($mail[0]['subject'], 'failed') !== false,
		'and its owner is sent the failure email', json_encode($mail));

	$mail = array();
	ro_catalog(array());
	$lost = ro_recipe((int)$owner->key, 'nomodel', '');
	$run = ro_run($lost, RecipeRun::STATUS_PENDING);
	RecipeRunner::run($run);
	$run = new RecipeRun((int)$run->key, TRUE);
	check($run->get('rcr_status') === RecipeRun::STATUS_FAILED && count($mail) === 1,
		'a recipe with no model to run on sends it too', $run->get('rcr_error') . ' ' . json_encode($mail));

	ro_catalog(array('works'));
	$fine = ro_recipe((int)$owner->key, 'fine', 'works');
	$run = ro_run($fine, RecipeRun::STATUS_PENDING);
	RecipeRunner::run($run);
	$run = new RecipeRun((int)$run->key, TRUE);
	check($run->get('rcr_status') === RecipeRun::STATUS_SUCCESS && (int)$run->get('rcr_input_tokens') === 150,
		'the same recipe on a provider that answers succeeds', $run->get('rcr_status') . ' ' . $run->get('rcr_error'));

	// -----------------------------------------------------------------------
	section('A member\'s own copy of a shipped mail recipe');

	ro_catalog(array('judges'), 'local'); // mail is read by a model on this server
	$mail = array();
	$member = make_user('RunOutcomesMember', 0);
	$domain = new InboundEmailDomain(NULL);
	$domain->set('ied_domain', 'ro-' . bin2hex(random_bytes(4)) . '.example');
	$domain->set('ied_is_enabled', true);
	$domain->set('ied_ai_processing_enabled', true);
	$domain->save();
	harness_register_row('ied_inbound_email_domains', 'ied_inbound_email_domain_id', (int)$domain->key);
	/** One mailbox somebody holds, with one letter in it. */
	$mailbox = function (string $local, int $holder_id) use ($domain): array {
		$alias = new InboundEmailAlias(NULL);
		$alias->set('iea_ied_inbound_email_domain_id', (int)$domain->key);
		$alias->set('iea_alias', $local);
		$alias->set('iea_delivery_mode', InboundEmailAlias::MODE_STORE);
		$alias->set('iea_is_enabled', true);
		$alias->save();
		harness_register_row('iea_inbound_email_aliases', 'iea_inbound_email_alias_id', (int)$alias->key);
		$grant = new InboundEmailMailboxGrant(NULL);
		$grant->set('ieg_iea_inbound_email_alias_id', (int)$alias->key);
		$grant->set('ieg_usr_user_id', $holder_id);
		$grant->save();
		harness_register_row('ieg_inbound_email_mailbox_grants', 'ieg_inbound_email_mailbox_grant_id', (int)$grant->key);
		$letter = new InboundEmailMessage(NULL);
		$letter->set('iem_ied_inbound_email_domain_id', (int)$domain->key);
		$letter->set('iem_iea_inbound_email_alias_id', (int)$alias->key);
		$letter->set('iem_direction', 'inbound');
		$letter->set('iem_sender', 'sender@elsewhere.example');
		$letter->set('iem_recipient', $local . '@' . $domain->get('ied_domain'));
		$letter->set('iem_subject', 'Letter for ' . $local);
		$letter->set('iem_body_plain', 'Hello ' . $local);
		$letter->set('iem_message_id_header', 'ro-' . bin2hex(random_bytes(8)) . '@example.com');
		$letter->set('iem_received_time', gmdate('Y-m-d H:i:s', time() - 600));
		$letter->save();
		harness_register_model('InboundEmailMessage', (int)$letter->key);
		return array($local . '@' . $domain->get('ied_domain'), (int)$letter->key, $grant);
	};
	list($mine, $my_letter, $my_grant) = $mailbox('mine', (int)$member->key);
	list($theirs, $their_letter) = $mailbox('theirs', (int)$owner->key);
	$summary = function (int $id): string { return trim((string)(new InboundEmailMessage($id, TRUE))->get('iem_ai_summary')); };

	// The switch is pressed by the member, signed in.
	$before = array($_SESSION['loggedin'] ?? null, $_SESSION['usr_user_id'] ?? null, $_SESSION['permission'] ?? null);
	list($_SESSION['loggedin'], $_SESSION['usr_user_id'], $_SESSION['permission']) = array(1, (int)$member->key, 0);
	try {
		$card = AiPanelService::toggle((int)$member->key, 0, 'mailbox', array('mailbox' => $mine), null, 'email_triage_default', true, true);
		$said = 'on';
	} catch (Throwable $e) {
		$said = get_class($e) . ': ' . $e->getMessage();
	}
	$written = new Recipe(NULL);
	$written->set('rcp_name', harness_fixture_name('outcomes a member wrote'));
	$written->set('rcp_owner_user_id', (int)$member->key);
	$written->set('rcp_prompt', 'Do the thing.');
	$asked = new ReflectionMethod('SystemBase', 'authenticate_write');
	try { $asked->invoke($written, array('current_user_id' => (int)$member->key, 'current_user_permission' => 0)); $refused = false; }
	catch (SystemAuthenticationError $e) { $refused = true; }
	list($_SESSION['loggedin'], $_SESSION['usr_user_id'], $_SESSION['permission']) = $before;
	$own = (new MultiRecipe(array('owner_user_id' => (int)$member->key, 'deleted' => false)))->first();
	check($own !== null && ($card['covered'] ?? null) === true, 'a member switches a card on', $said);
	check($refused, 'and may still not write a recipe of their own');
	harness_register_row('rcp_recipes', 'rcp_recipe_id', (int)$own->key);

	// It runs in the background worker, whose writes no person makes
	// (docs/permissions.md: the command line is not checked).
	Access::$check_cli_persons = false;
	harness_defer(function () { Access::$check_cli_persons = true; });
	$run = ro_run($own, RecipeRun::STATUS_PENDING);
	RecipeRunner::run($run);
	$run = new RecipeRun((int)$run->key, TRUE);
	check($run->get('rcr_status') === RecipeRun::STATUS_SUCCESS, 'switched on from the mail page, it runs', $run->get('rcr_status') . ' ' . $run->get('rcr_error'));
	check($summary($my_letter) === 'A summary from the stand-in.', 'and the member\'s letter has its summary', $summary($my_letter));

	// Pointed at a mailbox somebody else holds, behind the panel's back.
	$own->load();
	$db->prepare('UPDATE rcp_recipes SET rcp_source_config = ? WHERE rcp_recipe_id = ?')
		->execute(array(json_encode(array('mailbox_aliases' => array($theirs))), (int)$own->key));
	$run = ro_run(new Recipe((int)$own->key, TRUE), RecipeRun::STATUS_PENDING);
	RecipeRunner::run($run);
	check($summary($their_letter) === '', 'a mailbox the member does not hold is not read', $summary($their_letter));

	$owner_check = new ReflectionMethod('RecipeRunner', 'checkOwnerActive');
	foreach (array(
		'one a member owns that names no shipped recipe' => array('rcp_template_key' => null),
		'one that names a recipe nobody ships' => array('rcp_template_key' => 'nobody_ships_this'),
		'a copy pointed at another job' => array('rcp_pipeline_job' => 'email_schedule'),
		'a copy turned into a free prompt' => array('rcp_mode' => Recipe::MODE_AGENT),
	) as $which => $columns) {
		$other = new Recipe((int)$own->key, TRUE);
		foreach ($columns as $column => $value) $other->set($column, $value);
		check(strpos((string)$owner_check->invoke(null, $other), 'no longer a permission-10 admin') !== false,
			$which . ' does not run', var_export($owner_check->invoke(null, $other), true));
	}
	$member->set('usr_is_disabled', true);
	$member->save();
	check(strpos((string)$owner_check->invoke(null, $own), 'has been disabled') !== false, 'nor does a disabled member\'s copy');
	$member->set('usr_is_disabled', false);
	$member->save();

	// What each is told when it fails.
	ro_catalog(array());
	$bodies = array();
	EmailSender::$capture = function ($template, $to, $vars, $message) use (&$bodies) { $bodies[] = (string)$message->getTextBody(); return true; };
	RecipeRunner::run(ro_run(new Recipe((int)$own->key, TRUE), RecipeRun::STATUS_PENDING));
	RecipeRunner::run(ro_run(ro_recipe((int)$owner->key, 'nomodel2', ''), RecipeRun::STATUS_PENDING));
	check(count($bodies) === 2 && strpos($bodies[0], '/admin/') === false, 'a member\'s failure email names no admin page', json_encode($bodies));
	check(preg_match('#Run details: https?://[^/\s]+/admin/joinery_ai/run\?#', $bodies[1] ?? '') === 1, 'an administrator\'s gives the run\'s whole address', $bodies[1] ?? '');
	EmailSender::$capture = function ($template, $to, $vars, $message) use (&$mail) {
		$mail[] = array('to' => $to, 'subject' => (string)$message->getSubject());
		return true;
	};

	SessionControl::get_instance()->clear_api_user();
	Access::$check_cli_persons = true;

	// -----------------------------------------------------------------------
	section('An item whose provider stops answering on the second try');

	ro_catalog(array('garbles'));
	$judge = new class implements PipelineJobInterface {
		public function id(): string { return 'harness_judge'; }
		public function label(): string { return 'Harness judge'; }
		public function arrivalLabel(): ?string { return null; }
		public function configDescriptor(): array { return array(); }
		public function validateConfig(array $config, Recipe $recipe): void {}
		public function untrustedDigest(): bool { return false; }
		public function requiresVaultScope(array $config): ?string { return null; }
		public function hasUnsealedBinding(array $config): bool { return false; }
		public function processingConsent(array $config): string { return ''; }
		public function minTier(): string { return 'basic'; }
		public function defaultTrustFloor(): string { return 'cloud'; }
		public function nextItem(array $config, Recipe $recipe, AiModelResolution $model): ?array { return null; }
		public function hasWork(array $config, Recipe $recipe, ?string $posture = null): bool { return false; }
		public function countWork(array $config, Recipe $recipe, ?string $posture = null): int { return 0; }
		public function verdictDescriptor(): array { return array('verdict' => array('type' => 'string', 'required' => true)); }
		public function validateVerdict(array $verdict): void {}
		public function recordVerdict(string $item_key, array $verdict, Recipe $recipe, string $model): void {}
		public function deviceCapable(): bool { return false; }
		public function coverageNotes(array $config, Recipe $recipe): array { return array(); }
		public function defaultPrompt(): string { return ''; }
	};
	$spent = (new ReflectionMethod('PipelineRunner', 'judgeItem'))->invoke(null,
		RecipeVaultScope::resolveForRecipe(ro_recipe((int)$owner->key, 'garbled', 'garbles')),
		array(array('type' => 'text', 'text' => 'Judge.')), 'One item.', $judge->verdictDescriptor(), null, null, array(), $judge);
	check($spent[0] === null && ($spent[6] ?? null) instanceof LlmProviderException && $spent[1] === 30 && $spent[2] === 7,
		'the tokens of the first try come back with the failure', json_encode(array_slice($spent, 1, 5)));

	// -----------------------------------------------------------------------
	section('A chat message whose provider stops answering part way through');

	ro_catalog(array('breaks'));
	$conversation = new AiConversation(NULL);
	$conversation->set('aic_owner_user_id', (int)$owner->key);
	$conversation->set('aic_security_level', AiConversation::LEVEL_STANDARD);
	$conversation->set('aic_model', 'breaks');
	$conversation->save();
	harness_register_row('aic_conversations', 'aic_conversation_id', (int)$conversation->key);
	$conversation->load();
	$rows = array();
	foreach (array('user' => 'What is new?', 'assistant' => '') as $role => $text) {
		$m = new AiConversationMessage(NULL);
		$m->set('aim_aic_conversation_id', (int)$conversation->key);
		$m->set('aim_role', $role);
		$m->set('aim_content', $text);
		$m->set('aim_status', $role === 'user' ? AiConversationMessage::STATUS_COMPLETE : AiConversationMessage::STATUS_RUNNING);
		$m->save();
		harness_register_row('aim_conversation_messages', 'aim_conversation_message_id', (int)$m->key);
		$rows[$role] = $m;
	}
	ChatTurn::runAndFinalize($conversation, (int)$owner->key, $rows['assistant']);
	$m = new AiConversationMessage((int)$rows['assistant']->key, TRUE);
	check($m->get('aim_status') === AiConversationMessage::STATUS_FAILED, 'the message fails', $m->get('aim_status') . ' ' . $m->get('aim_content'));
	$as_ever = LlmProviderException::operatorMessage(new LlmProviderException('Local model 5xx: HTTP 500 — stand-in failure'));
	check(substr((string)$m->get('aim_error'), 0, 40) === substr($as_ever, 0, 40), 'in the words used for it everywhere', (string)$m->get('aim_error'));
	check((int)$m->get('aim_input_tokens') === 100 && (int)$m->get('aim_output_tokens') === 20 && (float)$m->get('aim_cost_estimate') > 0,
		'with the tokens and cost of the call before it', $m->get('aim_input_tokens') . '/' . $m->get('aim_output_tokens') . '/' . $m->get('aim_cost_estimate'));
	$conversation->load();
	check((int)$conversation->get('aic_total_input_tokens') === 100 && (int)$conversation->get('aic_total_output_tokens') === 20,
		'and the conversation\'s totals have them');

	// -----------------------------------------------------------------------
	section('A refusal is a refusal without a tool call');

	$refuser = new ScriptedLlmProvider(array(array('stop_reason' => 'refusal',
		'content' => array(array('type' => 'text', 'text' => 'I will not.')), 'usage' => array('input_tokens' => 7, 'output_tokens' => 3))));
	$ctx = new RecipeRunContext($fine, $run);
	$result = AgentLoop::run($refuser->resolution('fake/refuses'), array(), array(array('role' => 'user', 'content' => 'Hello')),
		array(), $ctx, 3, 8000);
	check($result['stop_reason'] === 'refusal' && $result['detail'] === 'Model refused: I will not.', 'the loop says so',
		$result['stop_reason'] . ' ' . $result['detail']);
	$refused = ro_run($fine, RecipeRun::STATUS_RUNNING, array('rcr_started_time' => gmdate('Y-m-d H:i:s')));
	(new ReflectionMethod('RecipeRunner', 'finishFromResult'))->invoke(null, $refused, $fine, $result, 3);
	$refused = new RecipeRun((int)$refused->key, TRUE);
	check($refused->get('rcr_status') === RecipeRun::STATUS_FAILED && (int)$refused->get('rcr_input_tokens') === 7,
		'and a recipe run records it as a failure, not a success', $refused->get('rcr_status'));

	// -----------------------------------------------------------------------
	section('Only a run gone quiet is declared dead');

	$ago = function (int $seconds): string { return gmdate('Y-m-d H:i:s', time() - $seconds); };
	$ceiling = RecipeDispatcher::silenceCeilingSeconds();
	$item = function (RecipeRun $r, string $key, string $when) use ($costed) {
		$log = new AipRecipeItemLog(NULL);
		$log->set('aip_rcp_recipe_id', (int)$costed->key);
		$log->set('aip_item_key', $key);
		$log->set('aip_rcr_recipe_run_id', (int)$r->key);
		$log->set('aip_status', AipRecipeItemLog::STATUS_DONE);
		$log->set('aip_processed_time', $when);
		$log->save();
		harness_register_row('aip_recipe_item_log', 'aip_recipe_item_log_id', (int)$log->key);
	};
	$busy  = ro_run($costed, RecipeRun::STATUS_RUNNING, array('rcr_started_time' => $ago($ceiling * 3)));
	$item($busy, 'ro-1', $ago($ceiling * 2));
	$item($busy, 'ro-2', $ago(30));
	$dead  = ro_run($costed, RecipeRun::STATUS_RUNNING, array('rcr_started_time' => $ago($ceiling * 3)));
	$item($dead, 'ro-3', $ago($ceiling * 2));
	$never = ro_run($costed, RecipeRun::STATUS_RUNNING, array('rcr_started_time' => $ago($ceiling + 60)));
	$slow  = ro_run($costed, RecipeRun::STATUS_RUNNING, array('rcr_started_time' => $ago($ceiling - 60)));
	(new ReflectionMethod('RecipeDispatcher', 'reapStuckRuns'))->invoke(new RecipeDispatcher());
	$status = function (RecipeRun $r): string { return (string)(new RecipeRun((int)$r->key, TRUE))->get('rcr_status'); };
	check($status($busy) === RecipeRun::STATUS_RUNNING, 'a long batch that logged an item just now goes on', $status($busy));
	check($status($slow) === RecipeRun::STATUS_RUNNING, 'so does a run whose first answer may still be coming', $status($slow));
	check($status($dead) === RecipeRun::STATUS_TIMEOUT, 'one whose last item is long past is dead', $status($dead));
	check($status($never) === RecipeRun::STATUS_TIMEOUT, 'and so is one that never logged any', $status($never));

	// -----------------------------------------------------------------------
	section('query_model: equals null and equals false');

	$entry = function (bool $all_day, ?string $notes) use ($owner): int {
		$e = new CalendarEntry(NULL);
		$e->set('cal_subject_type', CalendarSubject::TYPE_USER);
		$e->set('cal_subject_id', (int)$owner->key);
		$e->set('cal_start_utc', '2026-05-04 09:00:00');
		$e->set('cal_end_utc', '2026-05-04 10:00:00');
		$e->set('cal_all_day', $all_day);
		$e->set('cal_notes', $notes);
		$e->save();
		harness_register_row('cal_entries', 'cal_entry_id', (int)$e->key);
		return (int)$e->key;
	};
	$timed_blank = $entry(false, null);
	$timed_noted = $entry(false, 'Bring the plan');
	$day_noted   = $entry(true, 'Closed');
	$reader = new class($fine, $run) extends RecipeRunContext {
		public function allowedModels(): array { return array('CalendarEntry'); }
	};
	$find = function (array $filters) use ($reader, $owner) {
		try {
			$rows = ModelQueryExecutor::query('CalendarEntry', $filters + array('cal_subject_id' => (int)$owner->key),
				array('cal_entry_id' => 'ASC'), 50, array('cal_entry_id'), $reader);
			return array_map('intval', array_column($rows, 'cal_entry_id'));
		} catch (Throwable $e) {
			return $e->getMessage();
		}
	};
	check($find(array('cal_notes' => null)) === array($timed_blank), 'equals null finds the empty column', json_encode($find(array('cal_notes' => null))));
	check($find(array('cal_all_day' => false)) === array($timed_blank, $timed_noted), 'equals false finds the rows that say no',
		json_encode($find(array('cal_all_day' => false))));
	check($find(array('cal_all_day' => true)) === array($day_noted), 'equals true the one that says yes', json_encode($find(array('cal_all_day' => true))));
	check($find(array('cal_notes' => 'Closed')) === array($day_noted), 'and a word still matches itself');

} catch (Throwable $e) {
	check(false, 'unexpected exception', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
}

harness_finish();
