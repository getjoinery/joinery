<?php
/** @joinery-test
 * name: sandbox_fence_models
 * tier: db
 * slow: true
 * env: dev-only
 * needs: [dev-web, installed-site]
 * covers: [public_html/includes/Sandbox*.php, public_html/utils/sandbox_*.php, public_html/data/sandbox_*.php, public_html/adm/admin_sandbox_*.php, public_html/docs/examples/notes_sample/**, public_html/tests/lib/sandbox.php]
 * timeout: 240
 */
/**
 * The model layer inside a sandboxed plugin's fence
 * (specs/sandboxed_php_plugins.md WP4, design 5): native model code, each
 * load, save, trash and list an ask to core.
 *
 * What is pinned here, unfenced through the same PHP command line and, where
 * this box has the plugin's user, in the real fence:
 *  - its own model file, loaded as written (spec sandboxed_plugin_model_files):
 *    create, read, update, list with a filter, a sort and a limit, count,
 *    count_all, trash; a missing id loads no key; the methods it writes, and
 *    its collection yields its class; a class extending it saves to it;
 *  - a core model (Survey) and a native plugin's (Location) it was approved to
 *    read load by id; one it was not approved for throws, saying so;
 *  - a collection with no limit is read a page at a time;
 *  - a filter takes a list of values (any of them), as natively: ids or
 *    texts, an empty list matching no row; a keyed list, a list in a list and
 *    one past 200 values are refused;
 *  - refused, each saying why: "IS NULL" as a value, a split-parenthesis OR,
 *    a NULL filter, an OR collection, two sort columns, an offset off the
 *    page, restoring or removing a row, a collection of its own that writes
 *    getMultiResults(), raw SQL;
 *  - on the site, outside the fence, SystemBase::$remote_store is null.
 *
 * Run: php tests/run.php db --filter=sandbox_fence_models
 *
 * @version 2.0 - the plugin's model is its model file, loaded as written (spec sandboxed_plugin_model_files)
 * @version 1.3 - a collection with no query of its own sends its default options (spec collection_default_query)
 * @version 1.2 - a filter's list of values (spec sandboxed_plugin_ask_speed WP2)
 * @version 1.1 - reviewer2 G1-G3, G5, G6: a clashing model name, the plugin's prepare(), a class in plugin.php,
 *                the code line on the approval screen, fence-only declarations
 * @version 1.0
 */

require_once(__DIR__ . '/../../lib/harness.php');
require_once(__DIR__ . '/../../lib/sandbox.php');
harness_boot();

/** The plugin's source, for a plugin named $name. */
function sbx_fm_files(string $name): array {
	$plugin_php = <<<'PHP'
<?php
function sbx_try(callable $fn) {
	try {
		return array('ok' => $fn());
	} catch (Throwable $e) {
		return array('threw' => get_class($e), 'message' => $e->getMessage());
	}
}

function on_ui(array $input) {
	$v = $input['values'] ?? array();
	$o = array();
	$n = new Note();
	$n->set('qfn_text', 'alpha');
	$n->set('qfn_qty', 3);
	$n->save();
	$o['created'] = $n->key;
	$o['class'] = get_class($n);
	$n2 = new Note();
	$n2->set('qfn_text', 'alpha');
	$n2->set('qfn_qty', 9);
	$n2->save();
	$read = new Note($n->key, TRUE);
	$o['read_text'] = $read->get('qfn_text');
	$o['shout'] = $read->shout();
	$read->set('qfn_qty', 4);
	$read->save();
	$o['updated_qty'] = (new Note($n->key, TRUE))->get('qfn_qty');
	$list = new MultiNote(array('text' => 'alpha', 'deleted' => false), array('qfn_qty' => 'DESC'), 10);
	$o['list_count'] = count($list);
	$o['list_order'] = array();
	foreach ($list as $row) {
		$o['list_order'][] = (int)$row->get('qfn_qty');
		$o['list_class'] = get_class($row);
	}
	$o['count_all'] = (new MultiNote(array('text' => 'alpha')))->count_all();
	// Several rows by a list of values, one ask (spec sandboxed_plugin_ask_speed WP2).
	$pk = Note::$pkey_column;
	$o['by_ids'] = array();
	foreach (new MultiNote(array($pk => array($n->key, $n2->key, 999999999)), array('qfn_qty' => 'ASC')) as $row) {
		$o['by_ids'][] = (int)$row->key;
	}
	$o['want_ids'] = array((int)$n->key, (int)$n2->key);
	$o['by_texts'] = count(new MultiNote(array('text' => array('alpha', 'nothing like it'))));
	$o['by_empty'] = count(new MultiNote(array($pk => array())));
	$o['by_keyed'] = sbx_try(function () use ($pk) { return count(new MultiNote(array($pk => array('a' => 1)))); });
	$o['by_nested'] = sbx_try(function () use ($pk) { return count(new MultiNote(array($pk => array(array(1))))); });
	$o['by_too_many'] = sbx_try(function () use ($pk) { return count(new MultiNote(array($pk => range(1, 201)))); });
	$o['missing'] = (new Note(999999999, TRUE))->key;
	$o['trash'] = sbx_try(function () use ($n2) { return $n2->soft_delete(); });
	$o['trashed_time'] = (new Note($n2->key, TRUE))->get('qfn_delete_time') !== null;
	$o['live_after_trash'] = count(new MultiNote(array('text' => 'alpha', 'deleted' => false)));
	$o['all_after_trash'] = count(new MultiNote(array('text' => 'alpha')));
	$o['default_live'] = sbx_try(function () { return count(new MultiSbxLiveNotes(array('text' => 'alpha'))); });
	$o['undelete'] = sbx_try(function () use ($n2) { return $n2->undelete(); });
	$o['permanent'] = sbx_try(function () use ($n2) { return $n2->permanent_delete(); });
	$o['survey'] = (new Survey((int)$v['survey'], TRUE))->get('svy_name');
	$o['location'] = (new Location((int)$v['location'], TRUE))->get('loc_name');
	$o['user'] = sbx_try(function () use ($v) { return (new User((int)$v['user'], TRUE))->key; });
	$o['unlimited'] = count(new MultiNote(array()));
	$o['is_null'] = sbx_try(function () { return count(new MultiNote(array('text' => 'IS NULL'))); });
	$o['paren'] = sbx_try(function () { return count(new MultiNote(array('(text' => "= 'a' OR 1=1)"))); });
	$o['null'] = sbx_try(function () { return count(new MultiNote(array('text' => null))); });
	$o['or'] = sbx_try(function () { return count(new MultiNote(array('text' => 'a', 'qty' => 1), array(), null, null, 'OR')); });
	$o['two_sorts'] = sbx_try(function () { return count(new MultiNote(array(), array('qfn_qty' => 'ASC', 'qfn_text' => 'ASC'))); });
	$o['offset'] = sbx_try(function () { return count(new MultiNote(array(), array(), 10, 5)); });
	$o['own_sql'] = sbx_try(function () { return count(new MultiSbxSqlNotes(array())); });
	$o['raw_sql'] = sbx_try(function () { return DbConnector::get_instance()->get_db_link()->query('SELECT 1'); });
	$o['rule'] = sbx_try(function () { $b = new Note(); $b->set('qfn_text', 'bad'); $b->save(); return $b->key; });
	$o['bad_rows'] = count(new MultiNote(array('text' => 'bad')));
	$o['inline'] = sbx_try(function () { $i = new SbxInlineNote(); $i->set('qfn_text', 'inline'); $i->save(); return $i->key; });
	return $o;
}
PHP;
	// A class written in plugin.php itself that extends its model.
	$plugin_php .= "\nclass SbxInlineNote extends Note {}\n";
	return array(
		'plugin.php' => $plugin_php,
		// Its model file, as a first-party one is written, with methods of its own.
		'data/notes_class.php' => sandbox_model_file('Note', 'qfn', array(
			'text' => array('type' => 'varchar(80)'),
			'qty'  => array('type' => 'int8'),
		), array(), "\tfunction shout() { return strtoupper((string)\$this->get('qfn_text')); }\n"
			. "\tfunction prepare() { if (\$this->get('qfn_text') === 'bad') { throw new RuntimeException('no bad notes'); } }\n"),
		// Collections of its own, in src/includes: one with no query of its
		// own and a default option (a column filter the fence must send), one
		// that writes SQL.
		'includes/LiveNotes.php' => "<?php\nclass MultiSbxLiveNotes extends SystemMultiBase {\n\tprotected static \$model_class = 'Note';\n"
			. "\tprotected static \$default_options = array('deleted' => false);\n}\n",
		'includes/SqlNotes.php' => "<?php\nclass MultiSbxSqlNotes extends MultiNote {\n\tprotected function getMultiResults(\$only_count = false, \$debug = false) { return null; }\n}\n",
	);
}

$manifest = array(
	'permissions' => array('records' => array('Survey' => array('read'), 'Location' => array('read'))),
	'limits' => array('memory_mb' => 32, 'timeout_ms' => 10000),
);

function sbx_fm_checks(array $result, string $label, string $name, array $values): void {
	check($result['status'] === SandboxLog::STATUS_OK, $label . ': the call is answered', json_encode(array($result['status'], $result['message'])));
	$o = is_array($result['output'] ?? null) ? $result['output'] : array();
	$class = SandboxManifest::classFor($name, 'Note');
	$prefix = 'qfn';
	check(($o['created'] ?? 0) > 0 && ($o['class'] ?? '') === 'Note', $label . ': new Note() and save() made a row, as its own class', json_encode(array($o['created'] ?? null, $o['class'] ?? null)));
	$row = new $class((int)($o['created'] ?? 0), TRUE);
	check($row->key && $row->get($prefix . '_text') === 'alpha', $label . ': the row is in its table, its column set by its own name');
	check(($o['read_text'] ?? null) === 'alpha' && ($o['shout'] ?? null) === 'ALPHA', $label . ': new Note($id, TRUE) read it, with the method its class adds');
	check(($o['updated_qty'] ?? null) == 4, $label . ': an update saved', json_encode($o['updated_qty'] ?? null));
	check(($o['list_count'] ?? 0) === 2 && ($o['list_order'] ?? array()) === array(9, 4) && ($o['list_class'] ?? '') === 'Note',
		$label . ': a filtered, sorted, limited list, yielding its own class', json_encode(array($o['list_count'] ?? null, $o['list_order'] ?? null, $o['list_class'] ?? null)));
	check(($o['count_all'] ?? null) === 2, $label . ': count_all()', json_encode($o['count_all'] ?? null));
	check(array_key_exists('missing', $o) && $o['missing'] === null, $label . ': a missing id loads no key');
	check(($o['trash']['ok'] ?? null) === true && ($o['trashed_time'] ?? false) === true && ($o['live_after_trash'] ?? null) === 1,
		$label . ': soft_delete() puts a row in the trash', json_encode(array($o['trash'] ?? null, $o['live_after_trash'] ?? null)));
	check(($o['all_after_trash'] ?? 0) > ($o['live_after_trash'] ?? 0) && ($o['default_live']['ok'] ?? null) === ($o['live_after_trash'] ?? -1),
		$label . ': a collection with no query of its own sends its default options as filters', json_encode(array($o['all_after_trash'] ?? null, $o['default_live'] ?? null)));
	check(strpos((string)($o['undelete']['message'] ?? ''), 'admin') !== false && strpos((string)($o['permanent']['message'] ?? ''), 'never removes') !== false,
		$label . ': restoring or removing a row is refused', json_encode(array($o['undelete'] ?? null, $o['permanent'] ?? null)));
	check(($o['survey'] ?? null) === $values['survey_name'], $label . ': a core model it may read (Survey) loads by id', json_encode($o['survey'] ?? null));
	check(($o['location'] ?? null) === $values['location_name'], $label . ': a native plugin\'s model it may read (Location) loads by id', json_encode($o['location'] ?? null));
	check(($o['user']['threw'] ?? '') === 'SandboxPipeException' && strpos((string)($o['user']['message'] ?? ''), 'not approved') !== false,
		$label . ': a model it was not approved for is refused, saying so', json_encode($o['user'] ?? null));
	check(($o['by_ids'] ?? null) === ($o['want_ids'] ?? false), $label . ': a list of ids reads those rows in one list, a missing id adding none',
		json_encode(array($o['by_ids'] ?? null, $o['want_ids'] ?? null)));
	check(($o['by_texts'] ?? null) === 2 && ($o['by_empty'] ?? null) === 0,
		$label . ': a list of texts matches any of them; an empty list matches no row', json_encode(array($o['by_texts'] ?? null, $o['by_empty'] ?? null)));
	foreach (array('by_keyed' => 'keyed entries', 'by_nested' => 'list of numbers', 'by_too_many' => 'at most 200') as $key => $words) {
		check(strpos((string)($o[$key]['message'] ?? ''), $words) !== false, $label . ': refused, saying why: ' . $key, json_encode($o[$key] ?? null));
	}
	check(($o['unlimited'] ?? null) === 2, $label . ': a list with no limit is read whole', json_encode($o['unlimited'] ?? null));
	check(strpos((string)($o['rule']['message'] ?? ''), 'no bad notes') !== false && ($o['bad_rows'] ?? null) === 0,
		$label . ': its own prepare() runs and refuses the save, which never reaches core', json_encode(array($o['rule'] ?? null, $o['bad_rows'] ?? null)));
	$inline = new $class((int)($o['inline']['ok'] ?? 0), TRUE);
	check($inline->key && $inline->get($prefix . '_text') === 'inline', $label . ': a model class written in plugin.php saves to its model', json_encode($o['inline'] ?? null));
	foreach (array('is_null' => 'SQL text', 'paren' => 'SQL text', 'null' => 'not carried', 'or' => 'OR collection', 'two_sorts' => 'one column',
		'offset' => 'whole number of pages', 'own_sql' => 'getMultiResults', 'raw_sql' => 'no database') as $key => $words) {
		check(strpos((string)($o[$key]['message'] ?? ''), $words) !== false, $label . ': refused, saying why: ' . $key, json_encode($o[$key] ?? null));
	}
}

try {
	check(SystemBase::$remote_store === null, 'On the site the model layer goes to the database (no remote store)');
	$clash = SandboxPluginManager::modelCollisions('hts_clash', array('Survey' => array('file' => 'surveys_class.php')));
	check(strpos(implode(' ', $clash), 'taken by the site') !== false, 'A model named like a core class (Survey) is refused at install', json_encode($clash));
	$described = SandboxConsent::describe(SandboxConsent::grantsOf(SandboxManifest::fromArray(array('name' => 'hts_desc', 'title' => 'x', 'version' => '1.0.0',
		'platform' => 1, 'id' => '0123456789abcdef0123456789abcdef', 'permissions' => array('records' => array('Location' => array('read'), 'Survey' => array('read')))), 'hts_desc')));
	check(isset($described['Read this program code']) && count($described['Read this program code']) === 1,
		'Approving a native plugin\'s model names that plugin\'s code too, and core\'s none', json_encode($described['Read this program code'] ?? null));
	if (!class_exists('Location')) {
		harness_skip('The fenced model layer', 'the event_manager plugin is not active here, and the test reads one of its models');
		harness_finish();
	}
	$admin = make_user('SbxModelsAdmin', 10);
	$other = make_user('SbxModelsOther', 0);
	$survey = new Survey(NULL);
	$survey->set('svy_name', 'Sandbox fence survey ' . bin2hex(random_bytes(3)));
	$survey->save();
	$survey->load();
	harness_register_model('Survey', (int)$survey->key);
	$location = new Location(NULL);
	$location->set('loc_name', 'Sandbox fence hall ' . bin2hex(random_bytes(3)));
	$location->set('loc_link', 'sbx-fence-hall-' . bin2hex(random_bytes(4)));
	$location->save();
	$location->load();
	harness_register_model('Location', (int)$location->key);
	$values = array('survey' => (int)$survey->key, 'location' => (int)$location->key, 'user' => (int)$other->key,
		'survey_name' => $survey->get('svy_name'), 'location_name' => $location->get('loc_name'));

	$run = function (string $name, string $label, bool $fenced) use ($manifest, $admin, $values) {
		// The site never includes the plugin's model file.
		check(!class_exists('Note', false), $label . ': the site has no class Note of its own (the file is read, never run)');
		$pm = PluginManager::getInstance();
		$pm->install($name, false);
		sandbox_approve($name);
		$pm->activate($name);
		SandboxPlugins::reset();
		if (!$fenced) {
			SandboxRunner::$command_override = function (array $envelope) {
				$cmd = SandboxRunner::command($envelope);
				return array_slice($cmd, array_search('--', $cmd, true) + 1);
			};
		}
		$started = microtime(true);
		$result = SandboxHost::ui($name, 'go', array('survey' => $values['survey'], 'location' => $values['location'], 'user' => $values['user']), $admin);
		$ms = (int)round((microtime(true) - $started) * 1000);
		SandboxRunner::$command_override = null;
		sbx_fm_checks($result, $label, $name, $values);
		$asks = count(array_filter($result['calls'] ?? array(), function ($c) { return $c['door'] === 'api'; }));
		check(true, $label . ': ' . $asks . ' asks in ' . $ms . ' ms (V4)');
	};

	section('Unfenced, the same PHP command line');
	harness_defer(function () { SandboxRunner::$command_override = null; });
	$name = sandbox_fixture_name();
	sandbox_fixture_plugin($manifest, array('name' => $name, 'files' => sbx_fm_files($name)));
	$run($name, 'Unfenced', false);

	section('In the fence');
	$fence = 'sbxmodels';
	$why = SandboxRunner::unavailable('hts_none');
	if ($why === SandboxRunner::NO_FENCE || $why === SandboxRunner::OLD_LAUNCHER) {
		harness_skip('The fenced model layer', 'this box has no launcher 2.1 with the allowlist');
	} else {
		$ready = sandbox_fence_ready($fence);
		sandbox_fixture_plugin($manifest, array('name' => $fence, 'files' => sbx_fm_files($fence)));
		if (!$ready) {
			harness_skip('The fenced model layer', 'jpx-' . $fence . ' is not there, and the root step did not come to make it');
		} else {
			$run($fence, 'Fenced', true);
		}
	}
} catch (Throwable $e) {
	check(false, 'Unexpected ' . get_class($e), $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
}

harness_finish();
