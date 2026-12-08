<?php
/**
 * user_search — typeahead user lookup for admin select fields.
 *
 * Read-only, staff-only (floor 5). Feeds FormWriter's AJAX select autocomplete
 * (data.items = [{id, text}]). Search branches: an '@' searches by email; a
 * multi-word term searches full name; a single word searches first/last/nickname
 * and, when numeric, the user id.
 * Deleted users are left out unless searchdeleted is sent.
 */

function user_search_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('data/users_class.php'));

	$numperpage   = 50;
	$aoffset      = isset($input['aoffset']) ? (int) $input['aoffset'] : 0;
	$asort        = !empty($input['asort']) ? $input['asort'] : 'last_name';
	$asdirection  = !empty($input['asdirection']) ? $input['asdirection'] : 'ASC';
	$searchterm   = isset($input['q']) ? (string) $input['q'] : '';
	$includenone  = !empty($input['includenone']);
	$searchdeleted = !empty($input['searchdeleted']);

	// What the search looks for: a user matching any one term is found.
	$search_terms = array();
	$search_criteria = array();

	if (strstr($searchterm, '@')) {
		$search_terms['email_like'] = $searchterm;
	} elseif ($searchterm != '') {
		$fsearch = trim(preg_replace('/\s+/', ' ', $searchterm));
		$fsearch = str_replace(' ', ' | ', $fsearch);

		if (strstr($searchterm, ' ')) {
			$search_terms['name_like'] = $fsearch;
		} else {
			$search_terms['first_name_like'] = $fsearch;
			$search_terms['last_name_like']  = $fsearch;
			$search_terms['nickname_like']   = $fsearch;
			$search_terms['username_like']   = ltrim($searchterm, '@');
		}

		if (is_numeric($searchterm) && (int) $searchterm > 0 && (int) $searchterm < 2147483647) {
			$search_terms['user_id'] = (int) $searchterm;
		}
	}

	// Deleted users are left out unless the caller asks for them.
	if (!$searchdeleted) {
		$search_criteria['deleted'] = false;
	}

	$search_criteria['any'] = $search_terms;

	$users = new MultiUser(
		$search_criteria,
		array($asort => $asdirection),
		$numperpage,
		$aoffset
	);
	$users->load();

	$items = array();
	if ($includenone) {
		$items[] = ['id' => 0, 'text' => 'None'];
	}
	foreach ($users as $user) {
		$items[] = [
			'id'   => $user->key,
			'text' => $user->display_name() . ' - ' . $user->login_label(),
		];
	}

	return LogicResult::render(['items' => $items]);
}

function user_search_logic_descriptor(): array {
	return [
		'description' => 'Typeahead user search for admin select fields (returns {id, text} rows).',
		'mutates'     => false,
		'auth'        => [
			'capability'          => 'read',
			'min_user_permission' => 'personal:read',
		],
		'input'       => [
			'q'            => ['type' => 'string', 'required' => false, 'label' => 'Search term'],
			'includenone'  => ['type' => 'bool',   'required' => false, 'label' => 'Prepend a None row'],
			'searchdeleted'=> ['type' => 'bool',   'required' => false, 'label' => 'Include deleted users'],
			'aoffset'      => ['type' => 'int',    'required' => false, 'label' => 'Result offset'],
			'asort'        => ['type' => 'string', 'required' => false, 'label' => 'Sort column'],
			'asdirection'  => ['type' => 'string', 'required' => false, 'label' => 'Sort direction'],
		],
	];
}
?>
