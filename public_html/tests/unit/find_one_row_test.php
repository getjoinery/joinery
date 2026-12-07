<?php
/** @joinery-test
 * name: find_one_row
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * The two ways to ask for one row.
 *
 * A collection's first() is the first row it matches, read as one row and not
 * as a count followed by every row. A model's GetByColumn() is the row whose
 * column holds a value: a live row unless deleted ones are asked for, and the
 * same row every time when several match.
 *
 * Run: php tests/unit/find_one_row_test.php
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

/** Counts the statements run on the connection while it is the statement class. */
class FindOneRowCountingStatement extends PDOStatement {
	public static $run = 0;
	public static $last = '';
	protected function __construct() {}
	public function execute(?array $params = null): bool {
		self::$run++;
		self::$last = $this->queryString;
		return parent::execute($params);
	}
}

/** How many statements $fn runs. */
function statements_run(callable $fn): int {
	$db = DbConnector::get_instance()->get_db_link();
	$db->setAttribute(PDO::ATTR_STATEMENT_CLASS, array('FindOneRowCountingStatement', array()));
	FindOneRowCountingStatement::$run = 0;
	try {
		$fn();
	} finally {
		$db->setAttribute(PDO::ATTR_STATEMENT_CLASS, array('PDOStatement'));
	}
	return FindOneRowCountingStatement::$run;
}

try {
	// Three people who share a first name nobody else has.
	$name = 'FindOne' . bin2hex(random_bytes(5));
	$people = array();
	foreach (array('A', 'B', 'C') as $suffix) {
		$person = make_user('FindOne' . $suffix);
		$person->set('usr_first_name', $name);
		$person->save();
		$people[] = $person;
	}
	$ids = array_map(function ($p) { return (int)$p->key; }, $people);
	sort($ids);

	section('first() is the first row a collection matches');
	$found = null;
	$ran = statements_run(function () use (&$found, $name) {
		$found = (new MultiUser(array('usr_first_name' => $name), array('usr_user_id' => 'DESC')))->first();
	});
	check($found instanceof User && (int)$found->key === $ids[2], 'in the collection\'s own order: the highest id when sorted downwards');
	check($ran === 1 && stripos(FindOneRowCountingStatement::$last, 'LIMIT 1') !== false, "it is one statement, limited to one row ($ran)");
	$upwards = (new MultiUser(array('usr_first_name' => $name), array('usr_user_id' => 'ASC')))->first();
	check((int)$upwards->key === $ids[0], 'and the lowest when sorted upwards');
	check((new MultiUser(array('usr_first_name' => $name . '-nobody')))->first() === null, 'a collection that matches nothing gives NULL');

	$unread = new MultiUser(array('usr_first_name' => $name), array('usr_user_id' => 'ASC'));
	$unread->first();
	check(count($unread) === 3, 'asking an unread collection for its first row does not shorten it: all three are still there');
	$ran = statements_run(function () use ($unread, &$found) { $found = $unread->first(); });
	check($ran === 0 && (int)$found->key === $ids[0], "a collection already read answers from what it holds ($ran statements)");

	$second_page = (new MultiUser(array('usr_first_name' => $name), array('usr_user_id' => 'ASC'), 2, 1))->first();
	check((int)$second_page->key === $ids[1], 'an offset is kept: the first row of the second page');

	$by_hand = new MultiUser(array());
	$by_hand->add($people[1]);
	check($by_hand->first() === $people[1], 'a collection built by hand gives its first member, and asks nothing');

	section('GetByColumn() finds a live row unless asked for deleted ones');
	$by_email = User::GetByColumn('usr_email', $people[0]->get('usr_email'));
	check($by_email instanceof User && (int)$by_email->key === (int)$people[0]->key, 'a live row is found by a column\'s value');
	check(User::GetByColumn('usr_email', 'nobody-' . $name . '@example.invalid') === null, 'no match gives NULL');
	check((int)User::GetByColumn('usr_first_name', $name)->key === $ids[0], 'of several matches the lowest id is the answer');

	$lowest = new User($ids[0], TRUE);
	$lowest_email = $lowest->get('usr_email');
	$lowest->soft_delete();
	check((int)User::GetByColumn('usr_first_name', $name)->key === $ids[1], 'a deleted row is passed over for the next live one');
	check((int)User::GetByColumn('usr_first_name', $name, true)->key === $ids[1],
		'asked for deleted rows too, a live row still comes before a deleted one');
	check(User::GetByColumn('usr_user_id', $ids[0]) === null, 'a row that is deleted is not found on its own');
	$deleted = User::GetByColumn('usr_user_id', $ids[0], true);
	check($deleted instanceof User && (int)$deleted->key === $ids[0] && $deleted->get('usr_delete_time'),
		'unless deleted rows are asked for');

	section('What GetByColumn() refuses');
	$threw = false;
	try { User::GetByColumn('usr_no_such_column', 'x'); } catch (SystemBaseException $e) { $threw = true; }
	check($threw, 'a column the model does not declare');
	$threw = false;
	try { User::GetByColumn('usr_email', ''); } catch (SystemBaseException $e) { $threw = true; }
	check($threw, 'an empty value');
	check(Setting::GetByColumn('stg_name', 'webDir') instanceof Setting && Setting::GetByColumn('stg_name', 'webDir', true) instanceof Setting,
		'on a model with no delete column the argument changes nothing');

} catch (\Throwable $e) {
	check(false, 'no exception', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
}

harness_finish();
