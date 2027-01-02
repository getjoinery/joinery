<?php
/** @joinery-test
 * name: joinery_ai_pipeline_items
 * tier: test-db
 * env: dev-only
 * needs: [test-db]
 */
/**
 * One item never decides about a whole pipeline run (PipelineRunner::run()):
 *
 *  - an item that cannot be shown to the model, whose answer cannot be stored,
 *    or that is too long for the model is logged and the next one is judged;
 *    three in a row that the model had to judge end the run;
 *  - a provider that is down, or a vault that closes, leaves the item for a
 *    later run; one that waits with the vault open fails the run;
 *  - however a run ends, it says what it spent;
 *  - a mail the digest cannot be built for comes out of the email jobs as such
 *    an item, and a text attachment in an older encoding is read.
 *
 * The model is a script (tests/lib/llm_fixtures.php). Runs on the test database.
 *
 * Run: php tests/run.php test-db --only=plugins/joinery_ai/tests/pipeline_items_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/llm_fixtures.php');
require_once(__DIR__ . '/../../../tests/lib/vault_fixtures.php');
harness_boot();
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/PipelineRunner.php'));
harness_test_mode();

/** Hands out the items it is given, in order, as a job reading its log would. */
class HarnessItemsJob implements PipelineJobInterface {
	public static $items = array();
	public static $recorded = array();
	public function id(): string { return 'harness_items'; }
	public function label(): string { return 'Harness items'; }
	public function arrivalLabel(): ?string { return null; }
	public function configDescriptor(): array { return array('input' => array()); }
	public function validateConfig(array $config, Recipe $recipe): void {}
	public function untrustedDigest(): bool { return true; }
	public function requiresVaultScope(array $config): ?string { return UserEncryptionVault::SCOPE_USER; }
	public function hasUnsealedBinding(array $config): bool { return true; }
	public function processingConsent(array $config): string { return 'cloud'; }
	public function minTier(): string { return 'basic'; }
	public function defaultTrustFloor(): string { return 'cloud'; }
	public function nextItem(array $config, Recipe $recipe, AiModelResolution $model): ?array {
		foreach (self::$items as $key => $item) {
			$seen = (new MultiAipRecipeItemLog(array('recipe_id' => (int)$recipe->key, 'item_key' => (string)$key)))->first();
			if ($seen) continue;
			if ($item instanceof Throwable) { self::closing($item); throw $item; }
			return array('item_key' => (string)$key, 'label' => (string)$key) + $item;
		}
		return null;
	}
	public function hasWork(array $config, Recipe $recipe, ?string $posture = null): bool { return true; }
	public function countWork(array $config, Recipe $recipe, ?string $posture = null): int { return 1; }
	public function verdictDescriptor(): array { return array('input' => array('verdict' => array('type' => 'string', 'required' => true, 'label' => 'Verdict'))); }
	public function validateVerdict(array $verdict): void {}
	public function recordVerdict(string $item_key, array $verdict, Recipe $recipe, string $model): void {
		$then = self::$items[$item_key]['then'] ?? null;
		if ($then instanceof Throwable) { self::closing($then); throw $then; }
		self::$recorded[] = $item_key;
	}
	/** A locked item whose message is 'closes' is one the owner's window closes on. */
	private static function closing(Throwable $e): void {
		if ($e->getMessage() === 'closes') VaultUnlock::lockAll($GLOBALS['owner']->key);
	}
	public function deviceCapable(): bool { return false; }
	public function coverageNotes(array $config, Recipe $recipe): array { return array(); }
	public function defaultPrompt(): string { return 'Judge.'; }
}
PipelineJobRegistry::all();
$jobs = new ReflectionProperty('PipelineJobRegistry', 'jobs');
$jobs->setValue(null, $jobs->getValue() + array('harness_items' => 'HarnessItemsJob'));

/** Answers every item with a verdict worth 100 tokens in and 10 out, or throws what the item's digest names. */
class HarnessItemsModel extends FakeLlmProvider {
	public static $throws = array();
	public function createMessageStreamed(array $params, callable $onTextDelta, ?callable $shouldAbort = null): array {
		$this->calls++;
		foreach (self::$throws as $word => $e) {
			if (strpos(json_encode($params['messages'], JSON_INVALID_UTF8_SUBSTITUTE), $word) !== false) throw $e;
		}
		return self::textResponse('{"verdict":"fine"}', array('input_tokens' => 100, 'output_tokens' => 10,
			'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 0));
	}
}

$owner = make_user('PipelineItems', 10);
vault_ensure_session();
$owner_vault = vault_fixture_server_vault((int)$owner->key);
/** The owner's window, open again. */
function pit_open(): void {
	global $owner, $owner_vault;
	vault_fixture_open_window((int)$owner->key, $owner_vault['secret'], UserEncryptionVault::SCOPE_USER, array('idle' => null, 'absolute' => null));
}

/** A fresh recipe over $items, run once. */
function pit_run(array $items, int $max = 10): array {
	global $owner;
	HarnessItemsJob::$items = $items;
	HarnessItemsJob::$recorded = array();
	$recipe = new Recipe(NULL);
	$recipe->set('rcp_name', harness_fixture_name('pipeline items'));
	$recipe->set('rcp_owner_user_id', (int)$owner->key);
	$recipe->set('rcp_enabled', false);
	$recipe->set('rcp_mode', Recipe::MODE_PIPELINE);
	$recipe->set('rcp_pipeline_job', 'harness_items');
	$recipe->set('rcp_allow_tainted_writes', true);
	$recipe->set('rcp_prompt', 'Judge.');
	$recipe->prepare();
	$recipe->save();
	harness_register_row('rcp_recipes', 'rcp_recipe_id', (int)$recipe->key);
	return array(pit_again($recipe, $max), $recipe);
}

function pit_again(Recipe $recipe, int $max = 10): array {
	$run = new RecipeRun(NULL);
	$run->set('rcr_rcp_recipe_id', (int)$recipe->key);
	$run->set('rcr_status', RecipeRun::STATUS_RUNNING);
	$run->set('rcr_trigger', RecipeRun::TRIGGER_MANUAL);
	$run->set('rcr_started_time', gmdate('Y-m-d H:i:s'));
	$run->save();
	harness_register_row('rcr_recipe_runs', 'rcr_recipe_run_id', (int)$run->key);
	try {
		$result = PipelineRunner::run((new HarnessItemsModel())->resolution('fake/items'), $recipe,
			new RecipeRunContext($recipe, $run), $max, 8000, null, null);
	} catch (Throwable $e) {
		return array('stop_reason' => 'threw ' . get_class($e) . ': ' . $e->getMessage(), 'input_tokens' => 0);
	}
	(new ReflectionMethod('RecipeRunner', 'finishFromResult'))->invoke(null, $run, $recipe, $result, $max);
	$result['run'] = new RecipeRun((int)$run->key, TRUE);
	return $result;
}

function pit_logged(Recipe $recipe): string {
	$said = array();
	foreach (new MultiAipRecipeItemLog(array('recipe_id' => (int)$recipe->key), array('aip_recipe_item_log_id' => 'ASC')) as $row) {
		$said[] = $row->get('aip_item_key') . '=' . $row->get('aip_status');
	}
	return implode(' ', $said);
}

EmailSender::$capture = function () { return true; };
harness_defer(function () { EmailSender::$capture = null; });

try {
	section('An item with trouble of its own is passed over');

	list($r, $recipe) = pit_run(array('a' => array('digest' => 'one'), 'b' => array('error' => 'will not render'), 'c' => array('digest' => 'three')));
	check($r['stop_reason'] === 'end_turn' && HarnessItemsJob::$recorded === array('a', 'c'), 'the items on both sides of it are judged', $r['stop_reason'] . ' ' . json_encode(HarnessItemsJob::$recorded));
	check(pit_logged($recipe) === 'a=done b=error c=done', 'and it is logged, so no later run meets it again', pit_logged($recipe));
	check($r['input_tokens'] === 200 && strpos($r['assistant_text'], 'will not render') !== false, 'the report names it', $r['assistant_text']);

	list($r, $recipe) = pit_run(array('a' => array('digest' => 'one'), 'b' => array('digest' => "Caf\xE9"), 'c' => array('digest' => 'three')));
	check($r['stop_reason'] === 'end_turn' && pit_logged($recipe) === 'a=done b=error c=done', 'so is one whose text cannot be marked as a stranger\'s', $r['stop_reason'] . ' ' . pit_logged($recipe));

	HarnessItemsModel::$throws = array('huge' => new LlmProviderException('Anthropic 4xx: invalid_request_error: prompt is too long: 250000 tokens > 200000 maximum', 400));
	list($r, $recipe) = pit_run(array('a' => array('digest' => 'one'), 'b' => array('digest' => 'huge'), 'c' => array('digest' => 'three')));
	check($r['stop_reason'] === 'end_turn' && pit_logged($recipe) === 'a=done b=error c=done', 'and one too long for the model', $r['stop_reason'] . ' ' . pit_logged($recipe));

	list($r, $recipe) = pit_run(array('a' => array('digest' => 'huge'), 'b' => array('digest' => 'huge'), 'c' => array('digest' => 'three')));
	check($r['stop_reason'] === 'end_turn' && pit_logged($recipe) === 'a=error b=error c=done', 'two of them one after the other too', $r['stop_reason'] . ' ' . pit_logged($recipe));
	$all = array();
	for ($i = 0; $i < 6; $i++) $all['long' . $i] = array('digest' => 'huge');
	list($r, $recipe) = pit_run($all);
	check($r['stop_reason'] === 'tool_errors' && $r['run']->get('rcr_status') === RecipeRun::STATUS_FAILED
		&& pit_logged($recipe) === 'long0=error long1=error long2=error',
		'three in a row say the model has too little room: the run fails and leaves the rest', $r['stop_reason'] . ' ' . pit_logged($recipe));
	check(strpos((string)$r['run']->get('rcr_error'), 'too long for the model') !== false, 'and its error says so', (string)$r['run']->get('rcr_error'));

	list($r, $recipe) = pit_run(array('a' => array('digest' => 'one'), 'b' => array('digest' => 'two', 'then' => new RuntimeException('no such day')), 'c' => array('digest' => 'three')));
	check($r['stop_reason'] === 'end_turn' && pit_logged($recipe) === 'a=done b=error c=done', 'and one whose verdict cannot be stored', $r['stop_reason'] . ' ' . pit_logged($recipe));
	check($r['input_tokens'] === 300, 'whose call is counted all the same', (string)$r['input_tokens']);

	$odd = array();
	for ($i = 0; $i < 6; $i++) $odd['odd' . $i] = array('error' => 'will not render');
	list($r, $recipe) = pit_run($odd + array('good' => array('digest' => 'one')));
	check($r['stop_reason'] === 'end_turn' && HarnessItemsJob::$recorded === array('good'), 'any number of them in a row stops nobody', $r['stop_reason']);
	list($r, $recipe) = pit_run($odd, 4);
	check($r['stop_reason'] === 'max_iterations', 'and each counts towards the size of the batch', $r['stop_reason']);

	$lost = array();
	for ($i = 0; $i < 5; $i++) $lost['lost' . $i] = array('digest' => 'one', 'then' => new RuntimeException('the table is gone'));
	list($r, $recipe) = pit_run($lost);
	check($r['stop_reason'] === 'tool_errors' && $r['input_tokens'] === 300, 'three verdicts in a row that cannot be stored end the run', $r['stop_reason'] . ' ' . $r['input_tokens']);

	// -----------------------------------------------------------------------
	section('What is not the item\'s fault leaves it for a later run');

	HarnessItemsModel::$throws = array('down' => new LlmProviderException('Anthropic 5xx: overloaded_error: Overloaded', 529));
	list($r, $recipe) = pit_run(array('a' => array('digest' => 'one'), 'b' => array('digest' => 'down')));
	check($r['stop_reason'] === 'provider_error' && pit_logged($recipe) === 'a=done', 'a provider that is down', $r['stop_reason'] . ' ' . pit_logged($recipe));
	check($r['run']->get('rcr_status') === RecipeRun::STATUS_FAILED && (int)$r['run']->get('rcr_input_tokens') === 100, 'with what was spent before it', (string)$r['run']->get('rcr_input_tokens'));
	HarnessItemsModel::$throws = array();

	HarnessItemsModel::$throws = array('busy' => new LlmProviderException('Bedrock 4xx: Too many tokens, please wait before trying again.', 429));
	list($r, $recipe) = pit_run(array('a' => array('digest' => 'one'), 'b' => array('digest' => 'busy')));
	check($r['stop_reason'] === 'provider_error' && pit_logged($recipe) === 'a=done', 'a provider that asks for fewer requests, in whatever words', $r['stop_reason'] . ' ' . pit_logged($recipe));
	HarnessItemsModel::$throws = array();

	foreach (array('before the model is asked' => new VaultLockedException('closes'), 'before its verdict is stored' => array('digest' => 'two', 'then' => new VaultLockedException('closes'))) as $when => $b) {
		pit_open();
		list($r, $recipe) = pit_run(array('a' => array('digest' => 'one'), 'b' => $b));
		check($r['stop_reason'] === 'deadline' && pit_logged($recipe) === 'a=done', 'a vault that closes ' . $when, $r['stop_reason'] . ' ' . pit_logged($recipe));
		check($r['run']->get('rcr_status') === RecipeRun::STATUS_SUCCESS && (int)$r['run']->get('rcr_input_tokens') >= 100, 'is an ordinary end, counted', $r['run']->get('rcr_status') . ' ' . $r['run']->get('rcr_input_tokens'));
		HarnessItemsJob::$items['b'] = array('digest' => 'two');
		pit_again($recipe);
		check(pit_logged($recipe) === 'a=done b=done', 'and the next run judges it', pit_logged($recipe));
	}

	pit_open();
	list($r, $recipe) = pit_run(array('a' => array('digest' => 'one'), 'b' => new VaultLockedException('being re-secured')));
	check($r['stop_reason'] === 'tool_errors' && $r['run']->get('rcr_status') === RecipeRun::STATUS_FAILED && pit_logged($recipe) === 'a=done',
		'an item not readable yet with the vault open fails the run, so the next one waits', $r['stop_reason'] . ' ' . pit_logged($recipe));
	VaultUnlock::lockAll((int)$owner->key);
	list($r, $recipe) = pit_run(array('a' => new VaultLockedException('closes')));
	check($r['stop_reason'] === 'tool_errors', 'and so does one met by a run that never had the window', $r['stop_reason']);

	list($r, $recipe) = pit_run(array('a' => array('digest' => 'one'), 'b' => new LogicException('our own fault')));
	check($r['stop_reason'] === 'tool_errors' && $r['run']->get('rcr_status') === RecipeRun::STATUS_FAILED, 'a fault of our own fails the run', $r['stop_reason']);
	check((int)$r['run']->get('rcr_input_tokens') === 100 && (int)$r['run']->get('rcr_output_tokens') === 10, 'and the run still says what it spent', (string)$r['run']->get('rcr_input_tokens'));

	// -----------------------------------------------------------------------
	section('Mail');

	$ics = (new ReflectionMethod('EmailAttachmentDigest', 'renderIcsEvents'));
	$used = 0;
	$said = $ics->invokeArgs(null, array("BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nSUMMARY:Caf\xE9\r\nDTSTART:20270110T100000Z\r\nDTEND:20270110T110000Z\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n", &$used));
	check(strpos($said, "ICS EVENT: Caf\u{00E9}") !== false, 'an invitation in the old Western encoding is read', $said);
	$used = 0;
	$said = $ics->invokeArgs(null, array("BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nSUMMARY:Caf\xC3\r\n \xA9 \u{041F}\u{0440}\r\nDTSTART:20270110T100000Z\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n", &$used));
	check(strpos($said, "ICS EVENT: Caf\u{00E9} \u{041F}\u{0440}") !== false, 'one folded inside a letter stays what it was', $said);
	$charset = new ReflectionMethod('EmailAttachmentDigest', 'charset');
	check($charset->invoke(null, 'text/plain; format=flowed; charset="iso-8859-2"') === 'iso-8859-2' && $charset->invoke(null, 'text/plain') === '', 'the encoding a part names is used');

	$email_job = new class extends EmailTriageJob {
		protected function digestFor(InboundEmailMessage $msg): string { throw new RuntimeException('secret words of the mail'); }
	};
	$domain = new InboundEmailDomain(NULL);
	$domain->set('ied_domain', 'pit-' . bin2hex(random_bytes(4)) . '.example');
	$domain->set('ied_is_enabled', true);
	$domain->set('ied_ai_processing_enabled', true);
	$domain->save();
	harness_register_row('ied_inbound_email_domains', 'ied_inbound_email_domain_id', (int)$domain->key);
	$alias = new InboundEmailAlias(NULL);
	$alias->set('iea_ied_inbound_email_domain_id', (int)$domain->key);
	$alias->set('iea_alias', 'box');
	$alias->set('iea_delivery_mode', InboundEmailAlias::MODE_STORE);
	$alias->set('iea_is_enabled', true);
	$alias->save();
	harness_register_row('iea_inbound_email_aliases', 'iea_inbound_email_alias_id', (int)$alias->key);
	$grant = new InboundEmailMailboxGrant(NULL);
	$grant->set('ieg_iea_inbound_email_alias_id', (int)$alias->key);
	$grant->set('ieg_usr_user_id', (int)$owner->key);
	$grant->save();
	harness_register_row('ieg_inbound_email_mailbox_grants', 'ieg_inbound_email_mailbox_grant_id', (int)$grant->key);
	$letter = new InboundEmailMessage(NULL);
	$letter->set('iem_ied_inbound_email_domain_id', (int)$domain->key);
	$letter->set('iem_iea_inbound_email_alias_id', (int)$alias->key);
	$letter->set('iem_direction', 'inbound');
	$letter->set('iem_sender', 'sender@elsewhere.example');
	$letter->set('iem_recipient', 'box@' . $domain->get('ied_domain'));
	$letter->set('iem_subject', 'A letter');
	$letter->set('iem_body_plain', 'Hello');
	$letter->set('iem_message_id_header', 'pit-' . bin2hex(random_bytes(8)) . '@example.com');
	$letter->set('iem_received_time', gmdate('Y-m-d H:i:s', time() - 600));
	$letter->save();
	harness_register_model('InboundEmailMessage', (int)$letter->key);
	$item = $email_job->nextItem(array('mailbox_aliases' => array('box@' . $domain->get('ied_domain')), 'lookback_days' => 7),
		$recipe, (new HarnessItemsModel())->resolution('fake/items'));
	check(($item['item_key'] ?? '') === (string)$letter->key && !empty($item['error']) && !isset($item['digest']), 'a mail that cannot be prepared comes back with its number', json_encode($item));
	check(strpos(json_encode($item), 'secret') === false, 'and says nothing of what it holds');

} catch (Throwable $e) {
	check(false, 'no exception', get_class($e) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
}

harness_finish();
