<?php
/** @joinery-test
 * name: chat_public_rows
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * A member's chat reads a model with no owner as the site shows it
 * (includes/PublicRows.php), the rule the REST API applies to the same person.
 *
 * - A product that is not active, a private event and a session of a private
 *   event are not in a member's results; staff at the read level get them.
 * - What a page holds back (a product's download link, a session's links) is
 *   held back, and is not a filter.
 * - A product's description is read, unless the product asks for a subscription
 *   tier: here no session is the member's own, so the tier cannot be asked.
 * - A model with no owner and no public-row rule is not open to a member.
 *
 * Run: php tests/run.php db --filter=chat_public_rows
 *
 * @version 1.1
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

if (!PluginHelper::isPluginActive('joinery_ai')) { harness_skip('joinery_ai plugin inactive'); harness_finish(); }
if (!PluginHelper::isPluginActive('store') || !PluginHelper::isPluginActive('event_manager')) {
	harness_skip('store or event_manager plugin inactive'); harness_finish();
}
if (!PublicRows::areaOn('Product') || !PublicRows::areaOn('Event')) {
	harness_skip('products or events are switched off on this site'); harness_finish();
}

$tag = strtoupper(LibraryFunctions::random_string(6));
$member = make_user($tag . 'ME', 0);
$admin = make_user($tag . 'AD', 10);

$context_for = function (User $owner): ChatTurnContext {
	$c = new AiConversation(NULL);
	$c->set('aic_owner_user_id', (int)$owner->key);
	$c->set('aic_security_level', AiConversation::LEVEL_STANDARD);
	$c->set('aic_data_access', true);
	$c->save();
	$c->load();
	harness_register_row('aic_conversations', 'aic_conversation_id', (int)$c->key);
	return new ChatTurnContext($c, (int)$owner->key);
};
$member_ctx = $context_for($member);
$admin_ctx = $context_for($admin);

$product = function (string $name, bool $active, ?int $tier = null) use ($tag): Product {
	$p = new Product(NULL);
	$p->set('pro_name', 'Chatrows ' . $name . ' ' . $tag);
	$p->set('pro_link', strtolower('chatrows-' . $name . '-' . $tag));
	$p->set('pro_is_active', $active);
	$p->set('pro_digital_link', 'https://example.com/DOWNLOAD-' . $tag);
	$p->set('pro_description', 'ABOUT-' . $name . '-' . $tag);
	$p->set('pro_tier_min_level', $tier);
	$p->save();
	$p->load();
	harness_register_row(Product::$tablename, Product::$pkey_column, $p->key);
	return $p;
};
$tiered = $product('tiered', true, 20);
$shown = $product('shown', true);
$draft = $product('draft', false);

$event = function (string $name, int $visibility) use ($tag): array {
	$e = new Event(NULL);
	$e->set('evt_name', 'Chatrows ' . $name . ' ' . $tag);
	$e->set('evt_link', strtolower('chatrows-event-' . $name . '-' . $tag));
	$e->set('evt_visibility', $visibility);
	$e->save();
	$e->load();
	harness_register_row(Event::$tablename, Event::$pkey_column, $e->key);
	$s = new EventSession(NULL);
	$s->set('evs_evt_event_id', $e->key);
	$s->set('evs_title', 'Chatrows session ' . $name . ' ' . $tag);
	$s->set('evs_links', 'https://example.com/LINK-' . $tag);
	$s->save();
	$s->load();
	harness_register_row(EventSession::$tablename, EventSession::$pkey_column, $s->key);
	return array($e, $s);
};
list($open_event, $open_session) = $event('open', Event::VISIBILITY_PUBLIC);
list($private_event, $private_session) = $event('private', Event::VISIBILITY_PRIVATE);

$names = function (string $class, string $field, ToolContext $ctx) use ($tag): array {
	$rows = ModelQueryExecutor::query($class, array($field . '_like' => $tag), array(), 50, null, $ctx);
	return array_column($rows, null, $field);
};
$refused = function (callable $read): bool {
	try { $read(); } catch (InvalidArgumentException $e) { return true; }
	return false;
};

section('a member reads the rows the site shows');
$rows = $names('Product', 'pro_name', $member_ctx);
check(isset($rows[$shown->get('pro_name')]), 'an active product is read');
check(!isset($rows[$draft->get('pro_name')]), 'a product that is not active is not');
$rows = $names('Event', 'evt_name', $member_ctx);
check(isset($rows[$open_event->get('evt_name')]), 'a public event is read');
check(!isset($rows[$private_event->get('evt_name')]), 'a private event is not');
$rows = $names('EventSession', 'evs_title', $member_ctx);
check(isset($rows[$open_session->get('evs_title')]), 'a session of a public event is read');
check(!isset($rows[$private_session->get('evs_title')]), 'a session of a private event is not');

section('what the page holds back is held back');
$rows = $names('Product', 'pro_name', $member_ctx);
$row = $rows[$shown->get('pro_name')] ?? array();
check(array_key_exists('pro_digital_link', $row) && $row['pro_digital_link'] === null,
	'a product comes without its download link');
check(strpos(json_encode($rows), 'DOWNLOAD-' . $tag) === false, 'the link is nowhere in the result');
check(strpos((string)($row['pro_description'] ?? ''), 'ABOUT-shown-' . $tag) !== false, 'a product that asks for no tier comes with its description');
check(isset($rows[$tiered->get('pro_name')]) && strpos(json_encode($rows), 'ABOUT-tiered-' . $tag) === false,
	'one that asks for a tier comes without it');
$rows = $names('EventSession', 'evs_title', $member_ctx);
check(strpos(json_encode($rows), 'LINK-' . $tag) === false, 'a session comes without its links');
check($refused(function () use ($member_ctx, $tag) {
	ModelQueryExecutor::query('Product', array('pro_digital_link_like' => $tag), array(), 5, null, $member_ctx);
}), 'a held field is not a filter');
$one = ModelQueryExecutor::query('Product', array('pro_product_id' => (int)$shown->key), array(), 5, array('pro_name'), $member_ctx);
check(count($one) === 1 && array_keys($one[0]) === array('pro_name'), 'asking for one field returns that field only');

section('a limit is filled from the public rows');
$one = ModelQueryExecutor::query('Product', array('pro_name_like' => $tag), array('pro_product_id' => 'DESC'), 1, array('pro_name'), $member_ctx);
check(count($one) === 1 && $one[0]['pro_name'] === $shown->get('pro_name'),
	'the newest row is not public and the limit of one still returns the public one');

check(ModelQueryExecutor::lastScanCapped() === false, 'and the read does not say it stopped early');
$scan = new ReflectionClassConstant('ModelQueryExecutor', 'PUBLIC_SCAN_ROWS');
$batch = new ReflectionClassConstant('ModelQueryExecutor', 'MAX_LIMIT');
check($batch->getValue() >= 100 && $scan->getValue() / $batch->getValue() <= 20,
	'stored rows are looked through in fixed batches, a bounded number of them');
$source = file_get_contents(PathHelper::getIncludePath('plugins/joinery_ai/includes/ModelQueryExecutor.php'));
check(strpos($source, '$batch_size = $public_only ? self::MAX_LIMIT : $effective_limit;') !== false,
	'the batch is not the caller\'s limit');

section('a model with no public-row rule is not open to a member');
check(!in_array('PageContent', $member_ctx->allowedModels(), true) && !in_array('EventSessionFile', $member_ctx->allowedModels(), true),
	'it is not among the member\'s models');
check(in_array('Product', $member_ctx->allowedModels(), true), 'a model with the rule is');
if (in_array('EventSessionFile', $admin_ctx->allowedModels(), true)) {
	$recipe_like = new class($member_ctx) extends ChatTurnContext {
		public function __construct(ChatTurnContext $inner) { $this->inner = $inner; }
		private $inner;
		public function allowedModels(): array { return array('EventSessionFile'); }
		public function ownerScopedReads(?string $model_class = null): bool { return true; }
		public function actingUserId(): int { return $this->inner->actingUserId(); }
	};
	check($refused(function () use ($recipe_like) {
		ModelQueryExecutor::query('EventSessionFile', array(), array(), 5, null, $recipe_like);
	}), 'and the reader refuses it even when it is named in scope');
}

section('staff at the read level read every row');
$rows = $names('Product', 'pro_name', $admin_ctx);
check(isset($rows[$draft->get('pro_name')]), 'a product that is not active is read');
check(($rows[$shown->get('pro_name')]['pro_digital_link'] ?? null) === 'https://example.com/DOWNLOAD-' . $tag,
	'with its download link');
$rows = $names('Event', 'evt_name', $admin_ctx);
check(isset($rows[$private_event->get('evt_name')]), 'a private event is read');

harness_finish();
