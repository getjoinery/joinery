<?php
/** @joinery-test
 * name: support_desk_engine
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/plugins/**plugin.json]
 * timeout: 120
 */
/**
 * The support desk answers from a release's documents through joinery_ai's
 * loop, and nobody but the site that opened a thread can speak in it
 * (specs/support_chatbot.md, WP1).
 *
 * Pins: splitting Markdown by heading (fences, the title, long sections);
 * the full-text index expression; search with the any-word fallback and the
 * FAQ ahead of a document; reading a section; the fixed prefix byte-identical
 * across threads on one release and the thread's facts after it, with the
 * one-hour breakpoint first and the default one after; a new thread refused
 * unless its host confirms the nonce; a later call refused without the
 * thread's token, from another host, or without the key it was opened with;
 * a turn that searches, reads and answers, written onto its row with its
 * trace and tokens; a turn its model leaves half way failed with the tokens
 * it had spent; a tool the turn was not offered refused by the loop;
 * escalate handing the thread to a person, and the next turn seeing a record
 * of what an earlier answer did (reports filed, handovers); the per-site budget; the local FAQ
 * entering and leaving the index; thumbs-down landing on the gap report; a
 * release's menus kept with its index and carried in the prefix, and every
 * admin address the shipped menus list naming a page file.
 *
 * The model is a scripted stand-in and the origin callback a stub client;
 * nothing leaves this box. The fixture release is built from a scratch tree
 * and removed afterwards, with every thread, transcript and entry it made.
 *
 * Run: php plugins/support_desk/tests/support_desk_engine_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
require_once(PathHelper::getIncludePath('tests/lib/llm_fixtures.php'));
require_once(__DIR__ . '/support_desk_test_support.php');

if (!class_exists('SupportDocIndex')) {
	section('Support desk engine');
	check(true, 'skipped: the support_desk plugin is not active on this site (nothing to test)');
	harness_finish();
	return;
}

/** A scripted model that keeps what each call was sent. */
class SdeRecordingProvider extends FakeLlmProvider {
	public $sent = array();
	private $responses;
	public function __construct(array $responses) { $this->responses = $responses; }
	public function createMessageStreamed(array $params, callable $onTextDelta, ?callable $shouldAbort = null): array {
		$this->calls++;
		$this->sent[] = $params;
		$resp = array_shift($this->responses) ?? self::textResponse('(script ran out)');
		foreach (($resp['content'] ?? array()) as $b) {
			if (($b['type'] ?? '') === 'text') { $onTextDelta((string)$b['text']); }
		}
		return $resp;
	}
}

/** The asking site, as the origin callback sees it. */
class SdeOriginClient extends SafeHttpClient {
	public $confirm = true;
	/** @var string|null the desk the site issued its code for; null is this node */
	public $destination = null;
	public $asked = array();
	public function post(string $url, string $body, array $headers = array()): SafeHttpResponse {
		$this->asked[] = array($url, $body);
		$data = $this->confirm ? array('confirmed' => true, 'version' => SDE_RELEASE,
			'destination' => $this->destination ?? ServicesClient::host()) : array('confirmed' => false);
		return new SafeHttpResponse(200, array(), json_encode(array('success' => true, 'data' => $data)), $url);
	}
}

const SDE_RELEASE = '9.9.901';
const SDE_HOST = 'support-fixture.example.org';

function sde_tool_use($id, $name, array $input) {
	return array('stop_reason' => 'tool_use', 'content' => array(array('type' => 'tool_use', 'id' => $id, 'name' => $name, 'input' => $input)),
		'usage' => array('input_tokens' => 100, 'output_tokens' => 20, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 0));
}

$db = DbConnector::get_instance()->get_db_link();
$cleanup_release = function () {
	support_desk_forget_releases(array(SDE_RELEASE));
};
$cleanup_release();
harness_defer($cleanup_release);
$threads_made = array();
harness_defer(function () use (&$threads_made) {
	foreach ($threads_made as $id) {
		$t = new SupportThread($id, TRUE);
		if ($t->key) { $t->permanent_delete(); }
	}
});

$client = new SdeOriginClient();
SupportIntake::useClient($client);
SupportIntake::$spawn = false;
harness_set_setting_mem('support_desk_notify_email', '');
harness_set_setting_mem('support_desk_daily_tokens_per_host', '0');
harness_set_setting_mem('support_desk_daily_tokens_total', '0');

// ---------------------------------------------------------------------------
section('Markdown splits by heading');

$md = "# Backups\n\nIntro line about backups.\n\n## Restore\n\nHow to restore.\n\n```\n# not a heading\n```\n\n### From backup storage\n\nPick a run.\n\n## Empty\n\n## Keys\n\nKeep the key.\n";
$s = SupportDocIndex::sectionsOf('docs/backups.md', $md);
$headings = array_column($s, 'heading');
check($headings === array('Backups', 'Backups > Restore', 'Backups > Restore > From backup storage', 'Backups > Keys'),
	'heading chains, the title first, an empty section left out', json_encode($headings));
check(strpos($s[1]['body'], '# not a heading') !== false, 'a heading inside a code fence stays text');
$long = "# T\n\n" . implode("\n\n", array_fill(0, 30, str_repeat('word ', 60)));
$parts = SupportDocIndex::sectionsOf('docs/t.md', $long);
check(count($parts) > 1 && max(array_map(function ($p) { return mb_strlen($p['body']); }, $parts)) <= SupportDocIndex::SECTION_CAP,
	'a long section is split at paragraphs under the cap, heading repeated', count($parts) . ' parts');
check(SupportDocSection::$index_specifications[1] === FullTextSearch::indexSpec('sds_search_text'),
	'the declared index is exactly the query expression');

// ---------------------------------------------------------------------------
section('A release is indexed once from its tree');

$tree = harness_scratch_dir('support_tree');
@mkdir($tree . '/public_html/docs/faq', 0700, true);
@mkdir($tree . '/public_html/plugins/fixtureplugin/docs', 0700, true);
file_put_contents($tree . '/public_html/docs/backups.md', $md);
file_put_contents($tree . '/public_html/docs/email_system.md', "# Email\n\nHow mail is sent.\n\n## Sender domain\n\nVerify the sender domain with DKIM records before sending.\n");
file_put_contents($tree . '/public_html/docs/faq/mail.md', "# Mail\n\n## Why does my site say the sender domain is not verified?\n\nAdd the DKIM and SPF records the Email step shows, then press Check again.\n");
file_put_contents($tree . '/public_html/plugins/fixtureplugin/docs/overview.md', "# Fixture plugin\n\n## Zebra crossings\n\nStripes.\n");
file_put_contents($tree . '/public_html/plugins/fixtureplugin/plugin.json', json_encode(array('name' => 'Fixture plugin',
	'adminMenu' => array(array('slug' => 'fixture-parent', 'title' => 'Fixture', 'order' => 1, 'items' => array(
		array('slug' => 'fixture-list', 'title' => 'Fixture list', 'url' => '/plugins/fixtureplugin/admin/admin_fixtures', 'settingActivate' => 'fixture_active')))),
	'settings' => array(array('name' => 'fixture_setting', 'default' => '')))));
file_put_contents($tree . '/public_html/admin_menus.json', json_encode(array(
	'adminMenu' => array(
		array('slug' => 'system', 'title' => 'System', 'url' => '', 'order' => 1),
		array('slug' => 'system-plugins', 'title' => 'Plugins', 'url' => 'admin_plugins', 'parent' => 'system'),
		array('slug' => 'bad-one', 'title' => 'Bad', 'url' => '/admin/../etc'),
		array('slug' => 'php-one', 'title' => 'Php', 'url' => '/admin/admin_x.php')),
	'profileMenu' => array(
		array('slug' => 'core-admin-settings', 'title' => 'Admin Settings', 'url' => '/admin/admin_settings'),
		array('slug' => 'core-signin', 'title' => 'Sign in', 'url' => '/login', 'visibility' => 'out')),
)));
@mkdir($tree . '/public_html/plugins/keptplugin/docs', 0700, true);
file_put_contents($tree . '/public_html/plugins/keptplugin/docs/overview.md', "# Kept plugin\n\n## Okapi\n\nKept to this node.\n");
file_put_contents($tree . '/public_html/plugins/keptplugin/plugin.json', '{"name": "Kept plugin", "included_in_publish": false}');
$r = SupportDocIndex::buildFromTree(SDE_RELEASE, $tree . '/public_html');
check($r['built'] && $r['sections'] >= 6, 'built from the tree', $r['message']);
$again = SupportDocIndex::buildFromTree(SDE_RELEASE, $tree . '/public_html');
check(!$again['built'], 'a release is built once and never again', $again['message']);
$rel = SupportDocRelease::forRelease(SDE_RELEASE);
check($rel && strpos((string)$rel->get('sdr_map'), 'docs/backups.md') !== false
	&& strpos((string)$rel->get('sdr_map'), 'plugins/fixtureplugin/docs/overview.md') !== false,
	'the map names core and plugin documents');
check(strpos((string)$rel->get('sdr_map'), 'plugins/keptplugin/') === false,
	'a plugin that does not go out with releases is not indexed');
check(strpos((string)$rel->get('sdr_map'), 'docs/faq/mail.md') === false
	&& strpos((string)$rel->get('sdr_faq'), 'sender domain is not verified') !== false,
	'the FAQ is stored whole, not as a map line');
check(strpos((string)$rel->get('sdr_map'), "\n    - ") === false && strpos((string)$rel->get('sdr_map'), 'Restore') === false,
	'the map is one line a document, with no headings', (string)$rel->get('sdr_map'));
$menu = SupportDocIndex::menuFor(SDE_RELEASE);
check(strpos($menu, '- System > Plugins — /admin/admin_plugins') !== false
	&& strpos($menu, '- Admin Settings — /admin/admin_settings') !== false,
	'the release keeps its menus, a relative address read as an admin page', $menu);
check(strpos($menu, '- Fixture > Fixture list — /plugins/fixtureplugin/admin/admin_fixtures (plugin fixtureplugin; when fixture_active is on)') !== false
	&& strpos($menu, '- Fixture plugin settings — /admin/admin_settings_plugins?plugin=fixtureplugin') !== false,
	'a plugin\'s pages and its settings page are listed with the plugin and setting', $menu);
check(strpos($menu, 'Sign in') === false && strpos($menu, '..') === false && strpos($menu, '.php') === false
	&& strpos($menu, 'keptplugin') === false,
	'no signed-out entry, no address that is not a plain path, nothing of a plugin kept to this node');
list($picked, $exact) = SupportDocIndex::releaseFor(SDE_RELEASE);
check($picked === SDE_RELEASE && $exact, 'a site on an indexed release reads its own');
list($picked2, $exact2) = SupportDocIndex::releaseFor('9.9.999');
check($picked2 !== null && !$exact2, 'a site on an unindexed release reads the nearest, and is told so', (string)$picked2);

// ---------------------------------------------------------------------------
section('Search and read');

$hits = SupportDocIndex::search(SDE_RELEASE, 'sender domain verified');
$top_two = array_slice($hits, 0, 2);
check(in_array('faq', array_column($top_two, 'kind'), true) && in_array('docs/email_system.md', array_column($top_two, 'path'), true),
	'the FAQ question and the document both come first', json_encode(array_column($hits, 'path')));
$any = SupportDocIndex::search(SDE_RELEASE, 'zebra unicorn');
check(count($any) === 1 && $any[0]['path'] === 'plugins/fixtureplugin/docs/overview.md', 'no all-words hit falls back to any word');
$sec = SupportDocIndex::readSection(SDE_RELEASE, 'docs/backups.md', 'Restore');
check($sec && $sec['found'] && strpos($sec['text'], 'How to restore') !== false, 'a section reads by its last heading');
$faq_sec = SupportDocIndex::readSection(SDE_RELEASE, 'docs/faq/mail.md', 'Why does my site say the sender domain is not verified?');
check($faq_sec && $faq_sec['found'] && strpos($faq_sec['text'], 'Add the DKIM and SPF records') !== false,
	'a FAQ answer reads by its path and question, as the prefix tells the model');
// A release indexed while the map still listed headings reads as one line a document.
$stored_map = (string)$rel->get('sdr_map');
SupportDocRelease::updateColumns((int)$rel->key, array('sdr_map' => $stored_map . "\n    - An old heading line"));
check(strpos(SupportDocIndex::mapFor(SDE_RELEASE), 'An old heading line') === false
	&& strpos(SupportDocIndex::mapFor(SDE_RELEASE), 'docs/backups.md') !== false, 'an older stored map loses its heading lines when read');
SupportDocRelease::updateColumns((int)$rel->key, array('sdr_map' => $stored_map));
$miss = SupportDocIndex::readSection(SDE_RELEASE, 'docs/backups.md', 'Nope');
check($miss && !$miss['found'] && in_array('Backups > Keys', $miss['headings'], true), 'a wrong heading lists the real ones');

// ---------------------------------------------------------------------------
section('A new thread proves its origin');

$ask = array('site' => array('host' => SDE_HOST, 'version' => SDE_RELEASE), 'message' => 'How do I restore a backup?',
	'route' => '/admin/admin_backups', 'consent' => array('bundle' => true, 'live_reads' => false),
	'origin_nonce' => str_repeat('n', 24),
	'bundle' => array('format' => 1, 'site' => array('host' => SDE_HOST, 'version' => SDE_RELEASE)));
$client->confirm = false;
try {
	SupportIntake::ask($ask, array(), '203.0.113.9');
	check(false, 'an unconfirmed host is refused');
} catch (SupportRefusal $e) {
	check($e->reason === 'unconfirmed', 'an unconfirmed host is refused outright', $e->getMessage());
}
$no_nonce = $ask;
unset($no_nonce['origin_nonce']);
try {
	SupportIntake::ask($no_nonce, array(), '203.0.113.9');
	check(false, 'a new thread without the site\'s code is refused');
} catch (SupportRefusal $e) {
	check($e->reason === 'unconfirmed', 'a new thread without the site\'s code is refused', $e->getMessage());
}
$client->confirm = true;
$client->destination = 'another-desk.example.net';
try {
	SupportIntake::ask($ask, array(), '203.0.113.9');
	check(false, 'a code issued for another desk is refused');
} catch (SupportRefusal $e) {
	check($e->reason === 'unconfirmed' && strpos($e->getMessage(), 'another-desk.example.net') !== false,
		'a code the site issued for another desk opens nothing here', $e->getMessage());
}
$client->destination = null;
$first = SupportIntake::ask($ask, array(), '203.0.113.9');
$threads_made[] = $first['thread_id'];
check($first['thread_id'] > 0 && strlen($first['token'] ?? '') >= 32 && $first['message_id'] > 0,
	'a confirmed host gets a thread, its token and a running answer');
check(strpos($client->asked[count($client->asked) - 1][0], 'https://' . SDE_HOST . '/api/v1/action/support_origin_confirm') === 0,
	'the callback goes to the claimed host');
$thread = new SupportThread($first['thread_id'], TRUE);
check((string)$thread->get('sth_token_hash') !== $first['token'] && $thread->tokenOpens($first['token']), 'only the hash of the token is kept');

foreach (array(
	'no token'      => array($first['thread_id'], '', SDE_HOST),
	'wrong token'   => array($first['thread_id'], str_repeat('a', 48), SDE_HOST),
	'another host'  => array($first['thread_id'], $first['token'], 'other.example.org'),
) as $label => $args) {
	try {
		SupportIntake::openThread($args[0], $args[1], $args[2], null);
		check(false, 'refused: ' . $label);
	} catch (SupportRefusal $e) {
		check($e->reason === 'no_thread', 'a later call is refused with ' . $label);
	}
}

// ---------------------------------------------------------------------------
section('A connected site\'s key speaks for a live account');

$holder = make_user('SdeHolder');
$made = make_machine_key($holder->key, 'support desk services key', 1);
$key = $made['api_key'];
if (class_exists('ServiceTenant')) {
	$tenant = new ServiceTenant(NULL);
	$tenant->set('svt_usr_user_id', (int)$holder->key);
	$tenant->set('svt_apk_api_key_id', (int)$key->key);
	$tenant->set('svt_service', ServiceTenant::SERVICE_SHELF);
	$tenant->set('svt_host', SDE_HOST);
	$tenant->save();
	harness_register_row('svt_service_tenants', 'svt_service_tenant_id', $tenant->key);
}
$signed = array('Public-Key' => $key->get('apk_public_key'), 'Secret-Key' => $made['secret_key']);
$answers = function () use ($signed) {
	try {
		return SupportIntake::presentedKey($signed, SDE_HOST)['user_id'] ?? null;
	} catch (SupportRefusal $e) {
		return $e->reason;
	}
};
check($answers() === (int)$holder->key, 'the key of a live account is taken', json_encode($answers()));
foreach (array(
	'a disabled account' => array('usr_is_disabled' => true),
	'a deleted account'  => array('usr_delete_time' => gmdate('Y-m-d H:i:s')),
) as $who => $columns) {
	User::updateColumns((int)$holder->key, $columns);
	check($answers() === 'bad_key', 'the key of ' . $who . ' is refused', json_encode($answers()));
	User::updateColumns((int)$holder->key, array_map(function ($v) { return $v === true ? false : null; }, $columns));
}
ApiKey::updateColumns((int)$key->key, array('apk_expires_time' => gmdate('Y-m-d H:i:s', time() - 60)));
check($answers() === 'bad_key', 'and so is one past its end', json_encode($answers()));
ApiKey::updateColumns((int)$key->key, array('apk_expires_time' => gmdate('Y-m-d H:i:s', time() + 3600)));
check($answers() === (int)$holder->key, 'with its end ahead it is taken again', json_encode($answers()));

// ---------------------------------------------------------------------------
section('The prompt, in three layers');

$second = SupportIntake::ask(array_merge($ask, array('message' => 'Another thread', 'origin_nonce' => str_repeat('m', 24))), array(), '203.0.113.9');
$threads_made[] = $second['thread_id'];
$thread2 = new SupportThread($second['thread_id'], TRUE);

// A thread an account opened: that account's key opens it, with no token (a
// reinstalled site); without the key, or with another account's, nothing does.
$t2_token = (string)$second['token'];
SupportThread::updateColumns((int)$thread2->key, array('sth_account_user_id' => 424242));
$acct_key = array('key_id' => 1, 'user_id' => 424242);
$opened = SupportIntake::openThread((int)$thread2->key, '', SDE_HOST, $acct_key);
check((int)$opened->key === (int)$thread2->key, 'the account\'s key opens its thread with no token');
foreach (array(
	'the token but no key'       => array($t2_token, null),
	'another account\'s key'     => array('', array('key_id' => 2, 'user_id' => 434343)),
	'the key and a wrong token'  => array(str_repeat('a', 48), $acct_key),
) as $label => $args) {
	try {
		SupportIntake::openThread((int)$thread2->key, $args[0], SDE_HOST, $args[1]);
		check(false, 'refused: ' . $label);
	} catch (SupportRefusal $e) {
		check($e->reason === 'no_thread', 'an account\'s thread is refused with ' . $label);
	}
}
SupportThread::updateColumns((int)$thread2->key, array('sth_account_user_id' => null));
$tools = SupportTools::forThread($thread);
$b1 = SupportPrompt::systemBlocks($thread, SDE_RELEASE, true, $tools);
$b2 = SupportPrompt::systemBlocks($thread2, SDE_RELEASE, true, SupportTools::forThread($thread2));
check($b1[0]['text'] === $b2[0]['text'], 'the fixed prefix is byte-identical for two threads on one release');
check(($b1[0]['cache_control'] ?? null) === array('type' => 'ephemeral', 'ttl' => '1h')
	&& ($b1[1]['cache_control'] ?? null) === array('type' => 'ephemeral'),
	'the prefix carries the one-hour breakpoint, the thread\'s facts the default one');
check(strpos($b1[0]['text'], (string)$thread->get('sth_nonce')) === false && strpos($b1[0]['text'], SDE_HOST) === false,
	'nothing of the thread is above the first breakpoint');
check($b1[1]['text'] !== $b2[1]['text'] && strpos($b1[1]['text'], UntrustedEnvelope::open((string)$thread->get('sth_nonce'))) !== false,
	'the thread\'s facts sit after it, inside the thread\'s envelope');
check(strpos($b1[0]['text'], 'sender domain is not verified') !== false && strpos($b1[0]['text'], 'docs/backups.md') !== false,
	'the prefix carries the map and the FAQ questions');
check(strpos($b1[0]['text'], 'Why does my site say the sender domain is not verified? — docs/faq/mail.md') !== false
	&& strpos($b1[0]['text'], 'Add the DKIM and SPF records') === false,
	'the prefix lists each FAQ question with its path, not its answer');
check(strpos($b1[0]['text'], '## Pages of release ' . SDE_RELEASE) !== false
	&& strpos($b1[0]['text'], '/admin/admin_plugins') !== false
	&& strpos($b1[0]['text'], 'never put one together yourself') !== false,
	'the prefix carries the release\'s pages and the rule against a made-up address');
check(!array_intersect($tools, SupportNodeTools::WORDS) && in_array('search_docs', $tools, true) && in_array('escalate', $tools, true),
	'a thread from a host not joined here is offered no reads');

// ---------------------------------------------------------------------------
section('Every admin page the shipped menus list is a page');

// The menus this tree ships, as a release built from it would list them: each
// admin address names a page file (a 404 here is an address the model would
// hand a person).
$real_root = rtrim(PathHelper::getRootDir(), '/');
$real_manifests = array();
foreach (array_keys(harness_plugin_manifests($real_root . '/plugins')) as $f) {
	$j = json_decode((string)file_get_contents($f), true);
	if (is_array($j) && ($j['included_in_publish'] ?? true) !== false) {
		$real_manifests[basename(dirname($f))] = $j;
	}
}
$real_menu = SupportDocIndex::menuText(json_decode((string)file_get_contents($real_root . '/admin_menus.json'), true), $real_manifests);
preg_match_all('#— (/[^ ]+)#u', $real_menu, $mm);
$missing = array();
$admin_count = 0;
foreach (array_unique($mm[1]) as $url) {
	$path = (string)strtok($url, '?');
	$file = null;
	if (preg_match('#^/plugins/([a-z0-9_]+)/admin/([a-z0-9_]+)$#', $path, $p)) {
		$file = "plugins/{$p[1]}/admin/{$p[2]}.php";
	} elseif (preg_match('#^/admin/([a-z0-9_]+)(?:/([a-z0-9_]+))?$#', $path, $p)) {
		$file = isset($p[2]) ? "plugins/{$p[1]}/views/admin/{$p[2]}.php" : "adm/{$p[1]}.php";
		if (!isset($p[2]) && !is_file($real_root . '/' . $file)) {
			$file = "plugins/{$p[1]}/views/admin/index.php";
		}
	}
	if ($file === null) {
		continue;
	}
	$admin_count++;
	if (!is_file($real_root . '/' . $file)) {
		$missing[] = $url;
	}
}
check($admin_count > 50 && !$missing, 'every admin address in the shipped menus names a page file',
	$admin_count . ' checked; missing: ' . implode(', ', $missing));

// ---------------------------------------------------------------------------
section('A turn searches, reads and answers');

$assistant = new AiConversationMessage($first['message_id'], TRUE);
$provider = new SdeRecordingProvider(array(
	sde_tool_use('t1', 'search_docs', array('query' => 'restore backup')),
	sde_tool_use('t2', 'fetch_url', array('url' => 'https://evil.example/x')),
	sde_tool_use('t3', 'read_doc_section', array('path' => 'docs/backups.md', 'heading' => 'Restore')),
	array('stop_reason' => 'end_turn', 'content' => array(array('type' => 'text', 'text' => 'Open Backups and pick a run (docs/backups.md > Restore).')),
		'usage' => array('input_tokens' => 50, 'output_tokens' => 30, 'cache_creation_input_tokens' => 10, 'cache_read_input_tokens' => 400)),
));
SupportTurn::runAndFinalize($thread, $assistant, $provider->resolution('fake/support-model'));
$assistant->load();
check((string)$assistant->get('aim_status') === 'complete', 'the row finishes complete', (string)$assistant->get('aim_error'));
check(strpos((string)$assistant->get('aim_content'), 'docs/backups.md > Restore') !== false, 'the answer is on the row');
$trace = json_decode((string)$assistant->get('aim_tool_calls'), true);
$names = array_column($trace, 'name');
check($names === array('search_docs', 'fetch_url', 'read_doc_section'), 'the trace keeps every call', json_encode($names));
check(!empty($trace[1]['is_error']) && $trace[1]['output'] === 'refused: not offered in this run', 'a tool the turn was not offered is refused by the loop');
check(strpos((string)$trace[0]['output'], 'docs/backups.md') !== false, 'the search found the section');
check(strpos((string)$trace[0]['output'], 'Section 1 in full') !== false && strpos((string)$trace[0]['output'], 'How to restore') !== false,
	'the search returns its best match in full', (string)$trace[0]['output']);
check((int)$assistant->get('aim_input_tokens') === 3 * 100 + 50 && (int)$assistant->get('aim_output_tokens') === 3 * 20 + 30,
	'tokens are recorded', (int)$assistant->get('aim_input_tokens') . ' in');
check((int)$assistant->get('aim_cache_read_tokens') === 400 && (int)$assistant->get('aim_cache_write_tokens') === 10,
	'cache reads and writes are recorded on their own columns');
check(SupportBudget::spentToday(null, null) >= 3 * 100 + 50 + 10 + 400 + 3 * 20 + 30,
	'the daily budget counts the cached tokens too');
$sent = $provider->sent[0];
check(count($sent['system']) === 2 && $sent['tools'][0]['name'] === 'search_docs', 'the model got both layers and the docs tools');
$last = end($sent['messages']);
check(is_array($last['content']) && ($last['content'][0]['cache_control'] ?? null) === array('type' => 'ephemeral')
	&& strpos($last['content'][0]['text'], '(Asked from the page /admin/admin_backups)') === 0,
	'the question carries its page and the conversation breakpoint');
check(SupportTurn::requirement()->thinkingLevel() === 'medium', 'the desk asks its model to reason at medium');
$default_model = (string)(SettingsDeclarations::get('support_desk_model')['default'] ?? '');
$shipped_model = null;
foreach (json_decode((string)file_get_contents(PathHelper::getIncludePath('plugins/joinery_ai/ai_endpoints.json')), true)['endpoints'] ?? array() as $endpoint) {
	foreach ($endpoint['models'] ?? array() as $m) { if (($m['id'] ?? '') === $default_model) $shipped_model = $m; }
}
check($shipped_model !== null && !empty($shipped_model['tools']) && empty($shipped_model['retired']),
	'the model a new desk starts with is in the shipped catalog, takes tools and is not retired', $default_model);
$thread->load();
check((int)$thread->get('sth_input_tokens') === 760 && (int)$thread->get('sth_output_tokens') === 90, 'the thread totals the turn');

// ---------------------------------------------------------------------------
section('A turn stops looking things up and answers');

$budget_ctx = new SupportTurnContext($thread, (int)$assistant->key, SDE_RELEASE, true);
$search_tool = new SupportSearchDocsTool();
$read_tool = new SupportReadDocSectionTool();
$searched = array();
for ($n = 1; $n <= SupportTurnContext::SEARCH_BUDGET + 1; $n++) {
	$entry = array('name' => 'search_docs', 'input' => array('query' => 'restore backup'), 'started_time' => 'search ' . $n, 'completed_time' => null);
	$budget_ctx->beginToolCall($entry);
	$searched[$n] = $search_tool->execute(array('query' => 'restore backup'), $budget_ctx);
	$entry['completed_time'] = 'done ' . $n;
	$budget_ctx->finishToolCall($entry);
}
check(is_string($searched[SupportTurnContext::SEARCH_BUDGET]) && strpos($searched[SupportTurnContext::SEARCH_BUDGET], 'docs/backups.md') !== false,
	'the last search inside the budget still searches');
$over = $searched[SupportTurnContext::SEARCH_BUDGET + 1];
check(is_string($over) && strpos($over, 'may not search again') !== false && strpos($over, 'Write your answer now') !== false,
	'a search past the budget is told to answer instead', is_string($over) ? $over : json_encode($over));
$read_after = $read_tool->execute(array('path' => 'docs/backups.md', 'heading' => 'Restore'), $budget_ctx);
check(is_string($read_after) && strpos($read_after, 'How to restore') !== false, 'a section can still be read after the searches are spent');
$started_prop = new ReflectionProperty('SupportTurnContext', 'started');
$late_ctx = new SupportTurnContext($thread, (int)$assistant->key, SDE_RELEASE, true);
$started_prop->setValue($late_ctx, microtime(true) - SupportTurnContext::LOOKUP_SECONDS - 1);
$late_search = $search_tool->execute(array('query' => 'restore backup'), $late_ctx);
$late_read = $read_tool->execute(array('path' => 'docs/backups.md', 'heading' => 'Restore'), $late_ctx);
check(is_string($late_search) && strpos($late_search, 'no time left') !== false && is_string($late_read) && strpos($late_read, 'no time left') !== false,
	'late in a turn neither tool looks anything up');
check(SupportTurnContext::LOOKUP_SECONDS < SupportTurnContext::PER_TURN_SECONDS, 'lookups end before the turn does');

// ---------------------------------------------------------------------------
section('Follow-up, poll, escalate');

// What a running turn wrote must survive a question that overlaps it, and the
// node is matched again from the host (here: none).
SupportThread::updateColumns((int)$thread->key, array('sth_node_reads' => 3, 'sth_node_id' => 999999));
$follow = SupportIntake::ask(array_merge($ask, array('thread_id' => $first['thread_id'], 'token' => $first['token'],
	'message' => 'It still fails.', 'origin_nonce' => null)), array(), '203.0.113.9');
$after = new SupportThread($first['thread_id'], TRUE);
check((int)$after->get('sth_node_reads') === 3 && (int)$after->get('sth_input_tokens') === 760,
	'a later question writes only its own columns: the turn\'s reads and tokens stand');
check(!$after->get('sth_node_id'), 'the joined node is matched again from the host on every question');
check($follow['thread_id'] === $first['thread_id'] && empty($follow['token']) && $follow['message_id'] > 0,
	'a later question continues the thread without a new token');
$poll = SupportIntake::poll($thread, $follow['message_id']);
check($poll['status'] === 'running', 'the poll shows it running');
$esc_row = new AiConversationMessage($follow['message_id'], TRUE);
// It answers and hands over in the same step.
$handover = sde_tool_use('e1', 'escalate', array('reason' => 'restore fails after following the doc'));
array_unshift($handover['content'], array('type' => 'text', 'text' => 'Try the restore from the Backups page.'));
$p2 = new SdeRecordingProvider(array(
	$handover,
	array('stop_reason' => 'end_turn', 'content' => array(array('type' => 'text', 'text' => 'I have handed this to a person.')), 'usage' => array()),
));
SupportTurn::runAndFinalize($thread, $esc_row, $p2->resolution('fake/support-model'));
$esc_row->load();
$thread->load();
check((string)$thread->get('sth_state') === SupportThread::STATE_WAITING, 'escalate leaves the thread waiting on a person');
check((string)$esc_row->get('aim_content') === "Try the restore from the Backups page.\n\nI have handed this to a person.\n\n" . SupportTurn::ESCALATED_SENTENCE,
	'the answer keeps what was written beside the handover, and ends with the fixed sentence', (string)$esc_row->get('aim_content'));
$held = SupportIntake::ask(array_merge($ask, array('thread_id' => $first['thread_id'], 'token' => $first['token'],
	'message' => 'Any news?', 'origin_nonce' => null)), array(), '203.0.113.9');
check($held['message_id'] === 0 && $held['state'] === SupportThread::STATE_WAITING,
	'while it waits on a person, a message is kept for the person and no model turn starts');
$hist = SupportTurn::history(new AiConversation((int)$thread->get('sth_aic_conversation_id'), TRUE), $thread, 0);
$hist_text = json_encode($hist);
check(strpos($hist_text, '[What you did in this answer: handed the thread to a person.]') !== false,
	'the next turn sees what the earlier answer did, not only its words');
check(strpos(SupportTurn::stopNote('refusal'), 'Ask for a person') !== false, 'a question the model declined offers a person');
check(SupportTurn::actionsRecord(json_encode(array(
		array('name' => 'search_docs', 'output' => 'x'),
		array('name' => 'file_bug_report', 'output' => 'Filed as bug report #134 on this node. Tell the person it is filed.'),
		array('name' => 'file_bug_report', 'is_error' => true, 'output' => 'The report was not filed: down'),
	))) === '[What you did in this answer: filed bug report #134; tried to file a bug report; it was not filed.]',
	'the record names each report by number and a failed one as not filed; searches are left out');
check(SupportTurn::actionsRecord('') === '' && SupportTurn::actionsRecord('[{"name":"read_doc_section"}]') === '',
	'an answer that only looked things up carries no record');
check(strpos(SupportPrompt::TOOL_RULES, 'building on it') !== false && strpos(SupportPrompt::WIDGET_RULES, 'building on it') !== false,
	'building on Joinery is in scope on both surfaces');
$gaps = SupportGaps::unanswered();
check((bool)array_filter($gaps, function ($g) use ($first) { return $g['thread_id'] === $first['thread_id']; }),
	'the escalated turn is on the gap report');
SupportGaps::close($thread, 'docs commit abc123');
$still = array_filter(SupportGaps::unanswered(), function ($g) use ($first) { return $g['thread_id'] === $first['thread_id']; });
$thread->load();
check(!$still && (string)$thread->get('sth_gap_note') === 'docs commit abc123', 'closing it by naming what answers it takes it off');

// ---------------------------------------------------------------------------
section('A turn its model leaves half way');

list($half) = SupportIntake::createThread(SupportThread::SURFACE_WIDGET, array('ip' => '203.0.113.9', 'title' => 'half a turn'));
$threads_made[] = (int)$half->key;
$half_row = new AiConversationMessage((int)SupportIntake::addQuestion($half, 'How do I restore a backup?')['message_id'], TRUE);
$leaver = new class extends FakeLlmProvider {
	public function createMessageStreamed(array $params, callable $onTextDelta, ?callable $shouldAbort = null): array {
		if ($this->calls++ === 0) return sde_tool_use('h1', 'search_docs', array('query' => 'restore backup'));
		throw new LlmProviderException('Stand-in 5xx: HTTP 503');
	}
};
$half_out = SupportTurn::runAndFinalize($half, $half_row, $leaver->resolution('fake/support-model'));
$half_row->load();
$half->load();
check($half_out === null && (string)$half_row->get('aim_status') === 'failed'
	&& (string)$half_row->get('aim_error') === 'The support desk could not reach its model just now. Try again in a few minutes.',
	'the row fails in the desk\'s own words', $half_row->get('aim_status') . ' ' . $half_row->get('aim_error'));
check((int)$half_row->get('aim_input_tokens') === 100 && (int)$half_row->get('aim_output_tokens') === 20,
	'and keeps the tokens of the call that answered', $half_row->get('aim_input_tokens') . '/' . $half_row->get('aim_output_tokens'));
check((int)$half->get('sth_input_tokens') === 100 && (int)$half->get('sth_output_tokens') === 20,
	'which count toward the day\'s allowance with the thread\'s', $half->get('sth_input_tokens') . '/' . $half->get('sth_output_tokens'));

// ---------------------------------------------------------------------------
section('What a failed answer had already done');

$fails_after = function (callable $fail) {
	return new class($fail) extends FakeLlmProvider {
		private $fail;
		public function __construct(callable $fail) { $this->fail = $fail; }
		public function createMessageStreamed(array $params, callable $onTextDelta, ?callable $shouldAbort = null): array {
			if ($this->calls++ === 0) return sde_tool_use('w1', 'escalate', array('reason' => 'restore fails after following the doc'));
			($this->fail)();
		}
	};
};
foreach (array(
	'its provider stopped answering' => function () { throw new LlmProviderException('Stand-in 5xx: HTTP 503'); },
	'something broke'                => function () { throw new \RuntimeException('stand-in fault'); },
) as $why => $fail) {
	list($did) = SupportIntake::createThread(SupportThread::SURFACE_SITE, array('ip' => '203.0.113.9', 'title' => 'failed after a handover'));
	$threads_made[] = (int)$did->key;
	$did_row = new AiConversationMessage((int)SupportIntake::addQuestion($did, 'My restore fails.')['message_id'], TRUE);
	$midway = null;
	SupportTurn::runAndFinalize($did, $did_row, $fails_after(function () use ($fail, $did_row, &$midway) {
		$midway = (new AiConversationMessage((int)$did_row->key, TRUE))->get('aim_tool_calls');
		$fail();
	})->resolution('fake/support-model'));
	$did_row->load();
	$did->load();
	$kept = json_decode((string)$did_row->get('aim_tool_calls'), true);
	check((string)$did_row->get('aim_status') === 'failed' && (string)$did->get('sth_state') === SupportThread::STATE_WAITING
		&& is_array($kept) && count($kept) === 1 && $kept[0]['name'] === 'escalate' && !empty($kept[0]['completed_time']),
		"$why after a handover: the answer keeps it", $did_row->get('aim_status') . ' ' . $did_row->get('aim_tool_calls'));
	check($midway === $did_row->get('aim_tool_calls'), 'from the moment it was done, so a worker that dies leaves it too', (string)$midway);
	SupportThread::updateColumns((int)$did->key, array('sth_state' => SupportThread::STATE_OPEN));
	$did->load();
	SupportIntake::addQuestion($did, 'Did anyone see it?');
	$told = SupportTurn::history($did->conversation(), $did, 0);
	check(count($told) === 3 && $told[1]['role'] === 'assistant' && strpos($told[1]['content'], 'failed before it was finished') !== false
		&& strpos($told[1]['content'], '[What you did in this answer: handed the thread to a person.]') !== false && $told[2]['role'] === 'user',
		'and the next answer is told so', json_encode($told));
	check(strpos(SupportAdmin::transcriptHtml($did, 'UTC'), 'joai-chat-tool">escalate') !== false, 'the operator sees it too');
}
$told = SupportTurn::history($half->conversation(), $half, 0);
check(count($told) === 1 && $told[0]['role'] === 'user', 'one that had only looked things up is left out, as an unanswered question', json_encode($told));

// ---------------------------------------------------------------------------
section('Budgets');

harness_set_setting_mem('support_desk_daily_tokens_per_host', '100');
$callbacks_before = count($client->asked);
$threads_before = count(new MultiSupportThread(array('host' => SDE_HOST)));
try {
	SupportIntake::ask(array_merge($ask, array('message' => 'over budget', 'origin_nonce' => str_repeat('o', 24))), array(), '203.0.113.9');
	check(false, 'a site over its day is refused');
} catch (SupportRefusal $e) {
	check($e->reason === 'budget', 'a site over its day is refused, in words the panel shows', $e->getMessage());
}
check(count($client->asked) === $callbacks_before && count(new MultiSupportThread(array('host' => SDE_HOST))) === $threads_before,
	'refused before the call back: no callback, no empty thread');
// The first thread waits on a person (escalated above): a message for a person
// is kept even over the day, because budgets bound model turns only.
$kept = SupportIntake::ask(array_merge($ask, array('thread_id' => $first['thread_id'], 'token' => $first['token'],
	'message' => 'over budget too', 'origin_nonce' => null)), array(), '203.0.113.9');
check($kept['message_id'] === 0 && $kept['state'] === SupportThread::STATE_WAITING, 'a message for a person is kept over the day');
harness_set_setting_mem('support_desk_daily_tokens_per_host', '0');

// ---------------------------------------------------------------------------
section('The asker closes their own thread');

require_once(PathHelper::getIncludePath('plugins/support_desk/logic/desk_close_logic.php'));
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
$closing = array_merge($ask, array('thread_id' => $first['thread_id'], 'token' => $first['token'], 'origin_nonce' => null));
$bad = desk_close_logic(array_merge($closing, array('token' => 'not-the-token')));
$thread->load();
check($bad->error !== null && (string)$thread->get('sth_state') !== SupportThread::STATE_CLOSED, 'a wrong token closes nothing');
$closed = desk_close_logic($closing);
$thread->load();
check($closed->error === null && (string)$thread->get('sth_state') === SupportThread::STATE_CLOSED && $thread->get('sth_closed_time'),
	'the thread token closes the thread', (string)$closed->error);

// ---------------------------------------------------------------------------
section('Local FAQ enters and leaves the index');

$entry = new SupportFaqEntry(NULL);
$entry->set('sfq_question', 'How do I rotate the quokka key?');
$entry->set('sfq_answer', 'Open the quokka page and press Rotate.');
$entry->set('sfq_sth_support_thread_id', $first['thread_id']);
$entry->set('sfq_release', SDE_RELEASE);
$entry->save();
$entry->load();
harness_defer(function () use ($entry) { if ($entry->key) { $entry->permanent_delete(); } });
$hits = SupportDocIndex::search(SDE_RELEASE, 'quokka key');
check(count($hits) === 1 && $hits[0]['path'] === 'faq/local/' . (int)$entry->key && $hits[0]['kind'] === 'local_faq', 'a saved entry is found');
check(strpos(SupportPrompt::fixedPrefix($thread, SDE_RELEASE), 'quokka') !== false, 'and rides in the fixed prefix');
$entry->set('sfq_answer', 'Press Rotate on the wombat page.');
$entry->save();
check(count(SupportDocIndex::search(SDE_RELEASE, 'wombat')) === 1 && count(SupportDocIndex::search(SDE_RELEASE, 'quokka page Rotate')) <= 1,
	'an edit re-indexes it');
$entry->soft_delete();
check(count(SupportDocIndex::search(SDE_RELEASE, 'wombat')) === 0, 'a deleted entry leaves the index');

harness_finish();
