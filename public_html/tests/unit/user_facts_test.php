<?php
/**
 * @joinery-test
 * name: user_facts
 * tier: safe
 * env: any
 * needs: []
 * covers: [public_html/includes/UserFacts.php, public_html/contracts.json]
 */
/**
 * UserFacts: what plugins record about a user, asked in one place
 * (contract user_facts).
 *
 *  - A provider is asked only for an audience its entry lists.
 *  - An answer is made regular: a title, rows of text and detail, a note; an
 *    answer with no title or no usable row shows nothing.
 *  - One provider throwing costs its own section only.
 *  - A guest (user id 0) has no facts; an audience nobody named is refused.
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

class MfProviders {
	public static $seen = array();
	public static function orders(int $user_id, string $audience, array $context): ?array {
		self::$seen[] = array('orders', $user_id, $audience, $context);
		return array('title' => " Recent\n orders ", 'rows' => array(
			array('text' => '#1 · Paid', 'detail' => '$5.00'), array('text' => ''), 'junk', array('detail' => 'no text'),
			array('text' => str_repeat('x', 700)),
		), 'note' => array('not', 'text'));
	}
	public static function sites(int $user_id, string $audience, array $context): ?array {
		self::$seen[] = array('sites', $user_id, $audience, $context);
		return array('title' => 'Hosted sites', 'rows' => array(array('text' => 'Site a.example')),
			'note' => $audience === 'self' ? 'Speak of a site by its name.' : '');
	}
	public static function nothing(int $user_id, string $audience, array $context): ?array { return null; }
	public static function throws(int $user_id, string $audience, array $context): ?array { throw new RuntimeException('broken'); }
	public static function untitled(int $user_id, string $audience, array $context): ?array { return array('rows' => array(array('text' => 'x'))); }
	public static function many(int $user_id, string $audience, array $context): ?array {
		return array('title' => 'Many', 'rows' => array_fill(0, 40, array('text' => 'r')));
	}
}

$dir = harness_scratch_dir('user_facts') . '/' . bin2hex(random_bytes(4));
$write = function (string $plugin, array $entries) use ($dir) {
	mkdir("$dir/$plugin", 0770, true);
	file_put_contents("$dir/$plugin/plugin.json", json_encode(array('name' => $plugin, 'contracts' => array('user_facts' => $entries))));
};
$write('mf_a', array(
	array('key' => 'mf_orders', 'class' => 'MfProviders', 'method' => 'orders', 'audiences' => array('staff')),
	array('key' => 'mf_nothing', 'class' => 'MfProviders', 'method' => 'nothing', 'audiences' => array('staff', 'self')),
	array('key' => 'mf_throws', 'class' => 'MfProviders', 'method' => 'throws', 'audiences' => array('staff', 'self')),
	array('key' => 'mf_untitled', 'class' => 'MfProviders', 'method' => 'untitled', 'audiences' => array('staff', 'self')),
	array('key' => 'mf_no_audience', 'class' => 'MfProviders', 'method' => 'sites'),
));
$write('mf_b', array(
	array('key' => 'mf_sites', 'class' => 'MfProviders', 'method' => 'sites', 'audiences' => array('self', 'staff')),
	array('key' => 'mf_orders', 'class' => 'MfProviders', 'method' => 'sites', 'audiences' => array('self')),
	array('key' => 'mf_many', 'class' => 'MfProviders', 'method' => 'many', 'audiences' => array('staff')),
));
PluginContracts::resetForTests();
PluginContracts::useForTest($dir, array('mf_a', 'mf_b'));

section('Each audience gets only what was listed for it');
$staff = UserFacts::about(7, 'staff');
check(array_column($staff, 'key') === array('mf_orders', 'mf_sites', 'mf_many'),
	'staff get every staff answer, in plugin order; nothing, a throw and no title are left out', json_encode(array_column($staff, 'key')));
check(array_column($staff, 'plugin') === array('mf_a', 'mf_b', 'mf_b'), 'each section names its plugin', json_encode(array_column($staff, 'plugin')));
MfProviders::$seen = array();
$self = UserFacts::about(7, 'self', array('route' => '/x'));
check(array_column($self, 'key') === array('mf_sites'), 'the self audience gets only what a plugin listed for it', json_encode(array_column($self, 'key')));
check(MfProviders::$seen === array(array('sites', 7, 'self', array('route' => '/x'))),
	'a staff-only provider is never called for the self audience; a key is the first plugin\'s to hold it', json_encode(MfProviders::$seen));
check($self[0]['note'] === 'Speak of a site by its name.' && $staff[1]['note'] === '', 'a provider may say more to one audience than another');

section('An answer is made regular');
check($staff[0]['title'] === 'Recent orders', 'a title is one line of text', json_encode($staff[0]['title']));
check(count($staff[0]['rows']) === 2 && $staff[0]['rows'][0] === array('text' => '#1 · Paid', 'detail' => '$5.00'),
	'a row is text and detail; a row with no text is dropped', json_encode($staff[0]['rows'][0] ?? null));
check(mb_strlen($staff[0]['rows'][1]['text']) === UserFacts::MAX_TEXT && $staff[0]['rows'][1]['detail'] === '',
	'a text is bounded and a missing detail is empty');
check($staff[0]['note'] === '', 'a note that is not text is empty');
check(count($staff[2]['rows']) === UserFacts::MAX_ROWS, 'a section holds a bounded number of rows', (string)count($staff[2]['rows']));

section('Who can be asked about');
check(UserFacts::about(0, 'staff') === array(), 'a guest has no facts');
$threw = false;
try { UserFacts::about(7, 'public'); } catch (InvalidArgumentException $e) { $threw = true; }
check($threw, 'an audience this class does not name is refused');
$errors = implode(' | ', PluginContracts::errorsFor('mf_a', array('mf_a', 'mf_b')));
check(strpos($errors, 'audiences') !== false, 'the manifest check refuses an entry that lists no audience', $errors);

section('The real plugins');
PluginContracts::resetForTests();
$audiences = array();
foreach (PluginContracts::entries('user_facts') as $entry) {
	$audiences[$entry['key']] = $entry['audiences'];
	check(array_diff($entry['audiences'], UserFacts::AUDIENCES) === array(),
		"{$entry['key']} lists only audiences UserFacts names", json_encode($entry['audiences']));
}
if (PluginHelper::isPluginActive('server_manager')) {
	// A site's record is config-class; staff here need only read personal data.
	check(($audiences['hosted_sites'] ?? null) === array('self'), 'hosted_sites answers the self audience only', json_encode($audiences['hosted_sites'] ?? null));
}
foreach (array('store' => 'store_orders', 'event_manager' => 'event_registrations') as $plugin => $key) {
	if (PluginHelper::isPluginActive($plugin)) {
		check(($audiences[$key] ?? null) === array('staff'), "$key answers staff only", json_encode($audiences[$key] ?? null));
	}
}

harness_finish();
