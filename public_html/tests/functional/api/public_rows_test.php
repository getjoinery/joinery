<?php
/** @joinery-test
 * name: api_public_rows
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * A public model is read over the API as the site shows it (includes/PublicRows.php).
 *
 * - Every model marked $api_public_read says which of its rows are public;
 *   one that does not is not read as public.
 * - A member below the model's read level gets a published row and a 404 for
 *   an unpublished or deleted one; its author and staff get it either way.
 * - A list holds the public rows only, and counts only those.
 * - A post behind a subscription tier comes with its body emptied and
 *   tier_locked set.
 * - An event's notes for registrants, and a session's links, are held from
 *   someone who is not registered.
 *
 * Run: php tests/run.php db --filter=api_public_rows
 *
 * @version 1.0
 */
require_once(__DIR__ . '/api_test_harness.php');
api_test_boot($argv);

section('every public model says which rows are public');
$undeclared = array();
$public_models = 0;
foreach (LibraryFunctions::discover_model_classes() as $class) {
	if (!is_subclass_of($class, 'SystemBase') || empty($class::$api_public_read)) {
		continue;
	}
	$public_models++;
	if (!PublicRows::declared($class)) {
		$undeclared[] = $class;
	}
}
check($public_models > 0, 'public models were found', (string)$public_models);
check(!$undeclared, 'each has is_public_row() and public_list_options()', implode(', ', $undeclared));
check(empty(PageContent::$api_public_read), 'a page block is not public: a visitor gets it as part of its page');

$suffix = strtoupper(LibraryFunctions::random_string(6));
$author = make_user($suffix . 'A');
$member = make_user($suffix . 'M');
$staff  = make_user($suffix . 'S', 10);
// A second factor, as the account would have: one with none is held on the API (AccountHold).
$staff->enable_totp('JBSWY3DPEHPK3PXP');
$headers = array();
foreach (array('author' => $author, 'member' => $member, 'staff' => $staff) as $who => $user) {
	$k = ApiKey::CreateSessionKey($user->key, ucfirst($who) . ' phone ' . $suffix);
	harness_register_key_id($k['api_key']->key);
	$headers[$who] = key_headers($k['api_key']->get('apk_public_key'), $k['secret_key']);
}

function public_rows_page($author, $title, $suffix, $published, $deleted = false) {
	$page = new Page(NULL);
	$page->set('pag_usr_user_id', $author->key);
	$page->set('pag_title', $title . ' ' . $suffix);
	$page->set('pag_link', strtolower('pubrows-' . preg_replace('/\W+/', '-', $title) . '-' . $suffix));
	if ($published) {
		$page->set('pag_published_time', gmdate('Y-m-d H:i:s'));
	}
	if ($deleted) {
		$page->set('pag_delete_time', gmdate('Y-m-d H:i:s'));
	}
	$page->save();
	$page->load();
	harness_register_row(Page::$tablename, Page::$pkey_column, $page->key);
	return $page;
}
$live    = public_rows_page($author, 'Live', $suffix, true);
$draft   = public_rows_page($author, 'Draft', $suffix, false);
$deleted = public_rows_page($author, 'Gone', $suffix, true, true);

section('one row: a member sees what the page shows');
$r = api_request('GET', '/api/v1/Page/' . $live->key, $headers['member']);
check($r['status'] === 200, 'a published page is a 200', 'status ' . $r['status']);
$r = api_request('GET', '/api/v1/Page/' . $draft->key, $headers['member']);
check($r['status'] === 404, 'an unpublished page is a 404', 'status ' . $r['status'] . ' ' . substr((string)$r['raw'], 0, 160));
$r = api_request('GET', '/api/v1/Page/' . $deleted->key, $headers['member']);
check($r['status'] === 404, 'a deleted page is a 404', 'status ' . $r['status']);
$r = api_request('GET', '/api/v1/Page/' . $draft->key, $headers['author']);
check($r['status'] === 200, 'its author reads the unpublished page', 'status ' . $r['status']);
$r = api_request('GET', '/api/v1/Page/' . $draft->key, $headers['staff']);
check($r['status'] === 200, 'staff read the unpublished page', 'status ' . $r['status']);
$r = api_request('GET', '/api/v1/Page/' . $deleted->key, $headers['staff']);
check($r['status'] === 200, 'and the deleted one', 'status ' . $r['status']);

section('a list: the public rows, and a count of those');
$q = '/api/v1/Pages?pag_usr_user_id=' . $author->key;
$r = api_request('GET', $q, $headers['member']);
$ids = array_map('intval', array_column($r['json']['data'] ?? array(), 'pag_page_id'));
check($r['status'] === 200 && $ids === array((int)$live->key), 'a member lists the published page only', 'status ' . $r['status'] . ' ids ' . json_encode($ids));
check((int)($r['json']['num_results'] ?? -1) === 1, 'and the count is 1', json_encode($r['json']['num_results'] ?? null));
$r = api_request('GET', $q . '&published=false', $headers['member']);
$ids = array_map('intval', array_column($r['json']['data'] ?? array(), 'pag_page_id'));
check($r['status'] === 200 && $ids === array((int)$live->key) && (int)($r['json']['num_results'] ?? -1) === 1,
	'asking for the unpublished ones changes nothing: the model\'s listing rule stands over the caller\'s', 'status ' . $r['status'] . ' ids ' . json_encode($ids));
$r = api_request('GET', $q, $headers['staff']);
check($r['status'] === 200 && (int)($r['json']['num_results'] ?? -1) === 3, 'staff list all three', json_encode($r['json']['num_results'] ?? null));
$r = api_request('GET', '/api/v1/PageContents', $headers['member']);
check($r['status'] === 200 && empty($r['json']['data']) && (int)($r['json']['num_results'] ?? -1) === 0,
	'a member lists no page blocks', 'status ' . $r['status'] . ' ' . json_encode($r['json']['num_results'] ?? null));

section('a post behind a tier: the body is held, as on its page');
$post = new Post(NULL);
$post->set('pst_usr_user_id', $author->key);
$post->set('pst_title', 'Tiered ' . $suffix);
$post->set('pst_link', strtolower('pubrows-tiered-' . $suffix));
$post->set('pst_body', '<p>SECRET-BODY-' . $suffix . '</p>');
$post->set('pst_is_published', true);
$post->set('pst_published_time', gmdate('Y-m-d H:i:s'));
$post->set('pst_tier_min_level', 999);
$post->save();
$post->load();
harness_register_row(Post::$tablename, Post::$pkey_column, $post->key);
$r = api_request('GET', '/api/v1/Post/' . $post->key, $headers['member']);
check($r['status'] === 200 && ($r['json']['data']['pst_title'] ?? '') === 'Tiered ' . $suffix, 'a member gets the post and its title', 'status ' . $r['status']);
check(strpos((string)$r['raw'], 'SECRET-BODY') === false && array_key_exists('pst_body', $r['json']['data'] ?? array()) && $r['json']['data']['pst_body'] === null
	&& ($r['json']['data']['tier_locked'] ?? false) === true, 'with the body emptied and tier_locked set', substr((string)$r['raw'], 0, 200));
$r = api_request('GET', '/api/v1/Posts?pst_usr_user_id=' . $author->key . '&listed=false', $headers['member']);
check(strpos((string)$r['raw'], 'SECRET-BODY') === false, 'a list holds it too', substr((string)$r['raw'], 0, 200));
$r = api_request('GET', '/api/v1/Post/' . $post->key, $headers['staff']);
check(strpos((string)$r['raw'], 'SECRET-BODY') !== false && empty($r['json']['data']['tier_locked']), 'staff get the body', 'status ' . $r['status']);

section('an event: notes and session links are for registrants');
$event = new Event(NULL);
$event->set('evt_name', 'Pubrows ' . $suffix);
$event->set('evt_link', strtolower('pubrows-event-' . $suffix));
$event->set('evt_visibility', Event::VISIBILITY_PUBLIC_UNLISTED);
$event->set('evt_private_info', 'DOOR-CODE-' . $suffix);
$event->save();
$event->load();
harness_register_row(Event::$tablename, Event::$pkey_column, $event->key);
$es = new EventSession(NULL);
$es->set('evs_evt_event_id', $event->key);
$es->set('evs_title', 'Session ' . $suffix);
$es->set('evs_content', 'Join <a href="https://example.com/ROOM-' . $suffix . '">here</a>');
$es->set('evs_links', 'https://example.com/LINK-' . $suffix);
$es->save();
$es->load();
harness_register_row(EventSession::$tablename, EventSession::$pkey_column, $es->key);

$r = api_request('GET', '/api/v1/Event/' . $event->key, $headers['member']);
check($r['status'] === 200, 'an unlisted event opens by id, as its page does', 'status ' . $r['status'] . ' ' . substr((string)$r['raw'], 0, 160));
check(strpos((string)$r['raw'], 'DOOR-CODE') === false, 'without the notes for registrants', substr((string)$r['raw'], 0, 120));
$r = api_request('GET', '/api/v1/Events?evt_link=' . $event->get('evt_link'), $headers['member']);
check($r['status'] === 200 && empty($r['json']['data']), 'and is in no list, as on the events page', 'status ' . $r['status'] . ' ' . json_encode($r['json']['num_results'] ?? null));
$r = api_request('GET', '/api/v1/EventSession/' . $es->key, $headers['member']);
check($r['status'] === 200 && ($r['json']['data']['evs_title'] ?? '') === 'Session ' . $suffix, 'its session shows its title', 'status ' . $r['status'] . ' ' . substr((string)$r['raw'], 0, 160));
check(strpos((string)$r['raw'], 'ROOM-') === false && strpos((string)$r['raw'], 'LINK-') === false
	&& strpos((string)($r['json']['data']['evs_content'] ?? ''), 'here') !== false, 'with its links taken out', (string)($r['json']['data']['evs_content'] ?? ''));
$r = api_request('GET', '/api/v1/EventSession/' . $es->key, $headers['staff']);
check(strpos((string)$r['raw'], 'ROOM-') !== false && strpos((string)$r['raw'], 'LINK-') !== false, 'staff get the links', 'status ' . $r['status']);

$event->set('evt_visibility', Event::VISIBILITY_PRIVATE);
$event->save();
$r = api_request('GET', '/api/v1/Event/' . $event->key, $headers['member']);
check($r['status'] === 404, 'a private event is a 404', 'status ' . $r['status']);
$r = api_request('GET', '/api/v1/EventSession/' . $es->key, $headers['member']);
check($r['status'] === 404, 'and so is its session', 'status ' . $r['status']);
$r = api_request('GET', '/api/v1/EventSessions?evs_evt_event_id=' . $event->key, $headers['member']);
check($r['status'] === 200 && empty($r['json']['data']) && (int)($r['json']['num_results'] ?? -1) === 0,
	'which no list shows or counts', 'status ' . $r['status'] . ' ' . json_encode($r['json']['num_results'] ?? null));

section('a count never takes in a hidden row, whatever page is asked for');
$r = api_request('GET', '/api/v1/EventSessions?event_id=' . $event->key . '&page=999', $headers['member']);
check($r['status'] === 200 && (int)($r['json']['num_results'] ?? -1) === 0, 'sessions of a private event, past the last page: 0',
	'status ' . $r['status'] . ' ' . json_encode($r['json']['num_results'] ?? null));
$r = api_request('GET', '/api/v1/EventSessions?event_id=' . $event->key . '&future_or_none=1&page=999', $headers['member']);
check($r['status'] === 200 && (int)($r['json']['num_results'] ?? -1) === 0, 'and with the no-start-time filter: 0',
	'status ' . $r['status'] . ' ' . json_encode($r['json']['num_results'] ?? null));
$r = api_request('GET', $q . '&page=999', $headers['member']);
check($r['status'] === 200 && (int)($r['json']['num_results'] ?? -1) === 1, 'the author\'s pages, past the last page: 1',
	json_encode($r['json']['num_results'] ?? null));

section('a held field is not filtered or sorted by');
foreach (array('/api/v1/Events?evt_private_info=x', '/api/v1/Events?private_info=x', '/api/v1/Events?sort=evt_private_info&sdirection=ASC',
		'/api/v1/EventSessions?evs_links=x', '/api/v1/Posts?pst_body=x', '/api/v1/Products?pro_digital_link=x') as $url) {
	$r = api_request('GET', $url, $headers['member']);
	check($r['status'] === 400, 'a member: ' . $url . ' is a 400', 'status ' . $r['status'] . ' ' . substr((string)$r['raw'], 0, 120));
}
$r = api_request('GET', '/api/v1/Events?evt_private_info=x', $headers['staff']);
check($r['status'] === 200, 'staff may', 'status ' . $r['status']);

section('a product: what a purchase delivers is not on its page');
$product = new Product(NULL);
$product->set('pro_name', 'Pubrows ' . $suffix);
$product->set('pro_link', strtolower('pubrows-product-' . $suffix));
$product->set('pro_is_active', true);
$product->set('pro_digital_link', 'https://example.com/DOWNLOAD-' . $suffix);
$product->set('pro_after_purchase_message', 'THANKS-' . $suffix);
$product->save();
$product->load();
harness_register_row(Product::$tablename, Product::$pkey_column, $product->key);
$r = api_request('GET', '/api/v1/Product/' . $product->key, $headers['member']);
check($r['status'] === 200 && strpos((string)$r['raw'], 'DOWNLOAD-') === false && strpos((string)$r['raw'], 'THANKS-') === false,
	'a member gets the product without the download or the after-purchase message', 'status ' . $r['status']);
$r = api_request('GET', '/api/v1/Product/' . $product->key, $headers['staff']);
check(strpos((string)$r['raw'], 'DOWNLOAD-') !== false, 'staff get them', 'status ' . $r['status']);

section('the listing rule cannot be displaced, and no OR runs loose');
// The SQL each public model's list runs for a member who also sends every
// column of the model as a filter of their own, in both spellings.
function public_rows_sql($class, array $caller) {
	$multi = 'Multi' . $class;
	ob_start();
	try {
		(new $multi($class::public_list_options() + $caller))->count_all(true);
	} catch (Throwable $e) {
		ob_end_clean();
		return null;
	}
	$out = ob_get_clean();
	return preg_match('/SQL Query: (.*?)<br>/s', $out, $m) ? $m[1] : null;
}
function public_rows_where($sql) {
	return preg_match('/\bWHERE\b(.*?)(\bORDER BY\b|\bLIMIT\b|$)/is', (string)$sql, $m) ? trim($m[1]) : '';
}
/** Whether the text holds an OR outside every bracket. */
function public_rows_loose_or($where) {
	$depth = 0;
	foreach (preg_split('/(\(|\)|\bOR\b)/i', $where, -1, PREG_SPLIT_DELIM_CAPTURE) as $piece) {
		if ($piece === '(') { $depth++; }
		elseif ($piece === ')') { $depth--; }
		elseif (strtoupper($piece) === 'OR' && $depth === 0) { return true; }
	}
	return false;
}
$displaced = array();
$loose = array();
foreach (LibraryFunctions::discover_model_classes() as $class) {
	if (!is_subclass_of($class, 'SystemBase') || empty($class::$api_public_read) || !PublicRows::declared($class)) {
		continue;
	}
	$base = public_rows_where(public_rows_sql($class, array()));
	if ($base === '' && $class::public_list_options()) {
		$displaced[] = $class . ' (no WHERE for its own options)';
		continue;
	}
	$base_clauses = array_map('trim', preg_split('/\s+AND\s+(?![^()]*\))/i', $base));
	foreach (array_keys($class::$field_specifications) as $column) {
		$bare = substr($column, strlen($class::$prefix) + 1);
		$type = strtolower((string)($class::$field_specifications[$column]['type'] ?? ''));
		$value = strpos($type, 'bool') !== false ? 'false' : (strpos($type, 'time') !== false || strpos($type, 'date') !== false ? '2001-01-01' : '0');
		foreach (array($column, $bare) as $key) {
			if (array_key_exists($key, $class::public_list_options())) {
				continue;
			}
			$sql = public_rows_sql($class, array($key => $value));
			if ($sql === null) {
				continue;   // the collection refuses the key: nothing runs
			}
			$where = public_rows_where($sql);
			foreach ($base_clauses as $clause) {
				if ($clause !== '' && strpos($where, $clause) === false) {
					$displaced[] = "$class: ?$key drops [$clause]";
				}
			}
		}
	}
	// Each of the collection's own options, switched on beside the listing rule.
	$source = (string)file_get_contents((new ReflectionClass('Multi' . $class))->getFileName());
	preg_match_all('/options\[\'([a-z_]+)\'\]/', $source, $m);
	foreach (array_unique($m[1]) as $option) {
		if (array_key_exists($option, $class::public_list_options())) {
			continue;
		}
		$sql = public_rows_sql($class, array($option => '1'));
		if ($sql !== null && public_rows_loose_or(public_rows_where($sql))) {
			$loose[] = "$class: ?$option";
		}
	}
}
check(!$displaced, 'no caller filter drops a clause of a public model\'s listing rule', implode('; ', array_slice($displaced, 0, 6)));
check(!$loose, 'no option of a public model\'s collection writes an OR outside brackets', implode('; ', $loose));

section('the fields a model holds are the fields it lists');
$event->set('evt_visibility', Event::VISIBILITY_PUBLIC);
$event->save();
$guest = SessionControl::get_instance();
foreach (array($event, new EventSession($es->key, TRUE), $product) as $row) {
	$extra = array_diff(array_keys($row->fields_held_from($guest)), PublicRows::holdableFields(get_class($row)));
	check(!$extra, get_class($row) . ': every held field is in $held_fields', implode(', ', $extra));
}

harness_finish();
