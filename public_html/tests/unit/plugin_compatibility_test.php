<?php
/** @joinery-test
 * name: plugin_compatibility
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [public_html/includes/PluginCompatibility.php]
 */
/**
 * The compatibility reader (includes/PluginCompatibility.php): what it finds
 * when a plugin is read against a plugin it is built on, with the target's
 * earlier copy and without one, and what it leaves alone.
 *
 * Every case is a pair of small plugin folders written to a temporary
 * directory: nothing of the site is read and nothing is loaded.
 *
 * Run: php tests/run.php --filter=plugin_compatibility
 *
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$base = sys_get_temp_dir() . '/plugin_compat_' . getmypid() . '_' . bin2hex(random_bytes(4));
mkdir($base, 0700, true);
register_shutdown_function(function () use ($base) {
	if (strpos($base, sys_get_temp_dir() . '/plugin_compat_') !== 0 || !is_dir($base)) {
		return;
	}
	$walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
	foreach ($walk as $f) {
		($f->isDir() && !$f->isLink()) ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
	}
	@rmdir($base);
});

// Writes a plugin folder NAME under a fresh parent and returns its path.
$n = 0;
$folder = function (string $name, array $files) use ($base, &$n): string {
	$dir = $base . '/' . (++$n) . '/' . $name;
	foreach ($files as $rel => $body) {
		$path = $dir . '/' . $rel;
		if (!is_dir(dirname($path))) {
			mkdir(dirname($path), 0700, true);
		}
		file_put_contents($path, $body);
	}
	if (!is_dir($dir)) {
		mkdir($dir, 0700, true);
	}
	return $dir;
};
$kinds = function (array $items): array {
	$out = array();
	foreach ($items as $i) {
		$out[] = $i['kind'] . ' ' . $i['name'];
	}
	sort($out);
	return $out;
};
$show = function (array $items) use ($kinds): string {
	return 'found: ' . (implode('; ', $kinds($items)) ?: 'nothing');
};

// ---- the target, before and after ---------------------------------------
$target_before = array(
	'includes/Box.php' => '<?php
class Box {
	const KEPT = 1;
	const DROPPED = 2;
	public function __construct($a, $b = null) {}
	public static function kept($a) {}
	public static function dropped() {}
	public static function grew($a) {}
	public static function shrank($a, $b = 1) {}
	public function send_now($x) {}
	public function format($x) {}
	public function shared_name() {}
}
class Gone { public static function make() {} }
class Plain {}
class Child extends Box {}
',
	'data/letters_class.php' => '<?php
class Letter {
	public static $prefix = \'ltr\';
	public static $tablename = \'ltr_letters\';
	public static $field_specifications = array(
		\'ltr_letter_id\' => array(\'type\' => \'int8\'),
		\'ltr_subject\' => array(\'type\' => \'text\'),
		\'ltr_dropped\' => array(\'type\' => \'text\'),
	);
}
class Stamp {
	public static $tablename = \'stp_stamps\';
}
',
	'includes/helper.php' => '<?php // a fragment',
	'includes/old_helper.php' => '<?php // a fragment',
);
$target_after = array(
	'includes/Box.php' => '<?php
class Box {
	const KEPT = 1;
	public function __construct($a, $b = null) {}
	public static function kept($a) {}
	public static function grew($a, $b) {}
	public static function shrank($a) {}
	public function shared_name() {}
}
class Plain { public function __construct($must) {} }
class Child extends Box {}
',
	'data/letters_class.php' => '<?php
class Letter {
	public static $prefix = \'ltr\';
	public static $tablename = \'ltr_letters\';
	public static $field_specifications = array(
		\'ltr_letter_id\' => array(\'type\' => \'int8\'),
		\'ltr_subject\' => array(\'type\' => \'text\'),
	);
}
',
	'includes/helper.php' => '<?php // a fragment',
);
$plugin = array(
	'includes/Reader.php' => '<?php
// Box::in_a_comment() and ltr_in_a_comment are never read.
class Reader {
	public function run($box, $pdo) {
		Box::kept(1);
		Box::dropped();
		Box::grew(1);
		Box::shrank(1, 2);
		Box::shrank(...$args);
		Child::dropped();
		$x = Box::KEPT + Box::DROPPED;
		$g = Gone::make();
		$name = Gone::class;
		$b = new Box(1);
		$p = new Plain();
		$box->send_now(1);
		$box->shared_name();
		$pdo->format(1);
		$sql = "SELECT ltr_subject, ltr_dropped FROM ltr_letters JOIN stp_stamps ON 1=1";
		require_once(PathHelper::getIncludePath(\'plugins/letters/includes/helper.php\'));
		require_once(PathHelper::getIncludePath(\'plugins/letters/includes/old_helper.php\'));
		self::own();
		Unknown::thing();
	}
}
',
	'tests/not_read_test.php' => '<?php Box::in_tests(); new Gone();',
	'vendor/lib/x.php' => '<?php Box::in_vendor();',
);

$before = PluginCompatibility::surface($folder('letters', $target_before));
$after = PluginCompatibility::surface($folder('letters', $target_after));
$uses = PluginCompatibility::uses($folder('reports', $plugin));
$third = PluginCompatibility::surface($folder('third', array('includes/T.php' => '<?php class T { public function unrelated() {} }')));

section('What is read');
check(isset($before['classes']['Box']['methods']['dropped']), 'a class and its methods are read');
check(($before['classes']['Box']['methods']['shrank'] ?? null) === array(1, 2, true), 'required and most arguments, and static, are read',
	json_encode($before['classes']['Box']['methods']['shrank'] ?? null));
check(isset($before['tables']['ltr_letters'], $before['tables']['stp_stamps']), 'a model\'s table is read');
check(isset($before['columns']['ltr_dropped']) && !isset($before['columns']['type']), 'a model\'s columns are read, by its prefix');
check(isset($before['files']['includes/old_helper.php']), 'file paths are read');
check($before['name'] === 'letters', 'the surface carries the folder\'s name');
$static_names = array_map(function ($s) { return $s[0] . '::' . $s[1]; }, $uses['static']);
check(!in_array('Box::in_tests', $static_names, true) && !in_array('Box::in_vendor', $static_names, true), 'tests/ and vendor/ are not read');
check(!in_array('Box::in_a_comment', $static_names, true) && !isset($uses['words']['ltr_in_a_comment']), 'a comment is not read');
check(!in_array('self::own', $static_names, true), 'self:: is not a use of another class');

section('With a before: each kind of item');
$items = PluginCompatibility::conflicts($uses, $before, $after, array($third));
$found = $kinds($items);
foreach (array(
	'class Gone' => 'a class that is gone',
	'method Box::dropped' => 'a static method that is gone',
	'method Child::dropped' => 'a static method that is gone, reached through a child class',
	'constant Box::DROPPED' => 'a constant that is gone',
	'arguments Box::grew' => 'a static call that now needs more arguments',
	'arguments new Plain' => 'a constructor that now needs an argument',
	'object_method send_now' => 'a method called on an object that no class has any more',
	'table stp_stamps' => 'a table that is gone',
	'column ltr_dropped' => 'a column that is gone',
	'file includes/old_helper.php' => 'a file that is gone',
) as $want => $label) {
	check(in_array($want, $found, true), $label, $show($items));
}
check(count($items) === 10, 'and nothing else', $show($items));
check(!in_array('arguments Box::shrank', $found, true), 'more arguments than a method now takes is no item: PHP accepts them', $show($items));
$where = '';
foreach ($items as $i) {
	if ($i['kind'] === 'method' && $i['name'] === 'Box::dropped') { $where = $i['where']; }
	check($i['target'] === 'letters', 'item ' . $i['kind'] . ' ' . $i['name'] . ' names its target');
}
check($where === 'includes/Reader.php:6', 'an item says where in the plugin', $where);
check(strpos(PluginCompatibility::describe($items[0]), 'letters') !== false, 'an item can be put in words');

section('With a before: what is left alone');
check(!in_array('object_method format', $found, true), 'a method name PHP\'s own classes have is never the target\'s', $show($items));
check(!in_array('object_method shared_name', $found, true), 'a method the target still has is no item');
check(!in_array('method Box::kept', $found, true) && !in_array('constant Box::KEPT', $found, true), 'what is still there is no item');
check(!in_array('table ltr_letters', $found, true) && !in_array('column ltr_subject', $found, true), 'a table and a column still there are no items');
check(PluginCompatibility::conflicts($uses, $before, $before, array()) === array(), 'a target that did not change gives nothing');
$with_same_name = PluginCompatibility::surface($folder('other', array('includes/O.php' => '<?php class O { public function send_now() {} }')));
check(!in_array('object_method send_now', $kinds(PluginCompatibility::conflicts($uses, $before, $after, array($with_same_name))), true),
	'a call on an object is no item while another plugin has a method of that name');
// A call that never fitted the before is not an alarm.
$u2 = PluginCompatibility::uses($folder('reports', array('a.php' => '<?php Box::grew(); Box::never_was();')));
check(PluginCompatibility::conflicts($u2, $before, $after, array()) === array(), 'a call that did not fit the before either is no item');
// A constructor the class no longer declares.
$b3 = PluginCompatibility::surface($folder('letters', array('a.php' => '<?php class K { public function __construct($a = 1) {} } class L { public function __construct($a) {} }')));
$a3 = PluginCompatibility::surface($folder('letters', array('a.php' => '<?php class K {} class L {}')));
$u3 = PluginCompatibility::uses($folder('reports', array('a.php' => '<?php new K(); new K(1); new L(1);')));
check(PluginCompatibility::conflicts($u3, $b3, $a3, array()) === array(), 'a constructor no longer declared is no item', $show(PluginCompatibility::conflicts($u3, $b3, $a3, array())));
// A parent outside what was read: cannot tell.
$b4 = PluginCompatibility::surface($folder('letters', array('a.php' => '<?php class M extends Outside { public static function gone() {} }')));
$a4 = PluginCompatibility::surface($folder('letters', array('a.php' => '<?php class M extends Outside {}')));
$u4 = PluginCompatibility::uses($folder('reports', array('a.php' => '<?php M::gone(); $c = M::SOMETHING;')));
check(PluginCompatibility::conflicts($u4, $b4, $a4, array()) === array(), 'a method that may be on a parent nobody read is no item');
$outside_has = array('name' => 'core', 'classes' => array('Outside' => array('methods' => array(), 'consts' => array(), 'parents' => array())), 'methodnames' => array());
check($kinds(PluginCompatibility::conflicts($u4, $b4, $a4, array($outside_has))) === array('method M::gone'), 'once the parent is read and lacks it, it is an item');
// A class that moved to core or another plugin is still there.
$moved = PluginCompatibility::surface($folder('core', array('Gone.php' => '<?php class Gone { public static function make() {} }')));
check(!in_array('class Gone', $kinds(PluginCompatibility::conflicts($uses, $before, $after, array($moved))), true), 'a class that moved to another folder on the site is not gone');

section('Without a before: the narrower form');
$narrow = PluginCompatibility::conflicts($uses, null, $after, array());
$nfound = $kinds($narrow);
check(in_array('method Box::dropped', $nfound, true), 'a static method the class lacks', $show($narrow));
check(in_array('constant Box::DROPPED', $nfound, true), 'a constant the class lacks', $show($narrow));
check(in_array('arguments Box::grew', $nfound, true), 'too few arguments', $show($narrow));
check(!in_array('arguments Box::shrank', $nfound, true), 'too many arguments is no item', $show($narrow));
check(in_array('arguments new Plain', $nfound, true), 'a constructor given too few', $show($narrow));
check(in_array('method Child::dropped', $nfound, true), 'a static method reached through a child class');
check(count($narrow) === 5, 'and nothing else: a class, table, column, file or object method that is gone is not seen', $show($narrow));
$u5 = PluginCompatibility::uses($folder('reports', array('a.php' => '<?php new K(1); new K();')));
check(PluginCompatibility::conflicts($u5, null, $a3, array()) === array(), 'arguments given to a class with no constructor are no item');
// A class that answers any static call, itself or through a parent.
$magic = PluginCompatibility::surface($folder('letters', array('a.php' => '<?php class Magic { public static function __callStatic($n, $a) {} } class MagicChild extends Magic {} class Plainer {}')));
$u7 = PluginCompatibility::uses($folder('reports', array('a.php' => '<?php Magic::anything(); MagicChild::anything(1); Plainer::anything();')));
check($kinds(PluginCompatibility::conflicts($u7, null, $magic, array())) === array('method Plainer::anything'), 'a class with __callStatic, its own or a parent\'s, is never said to lack a static method',
	$show(PluginCompatibility::conflicts($u7, null, $magic, array())));
// An enum: what PHP gives it is not declared, and its backing type is no parent.
$enums = PluginCompatibility::surface($folder('letters', array('a.php' => '<?php enum Mode { case A; case B; public static function pick(): static { return self::A; } public function label() {} } enum Backed: string implements Named { case X = "x"; }')));
$u9 = PluginCompatibility::uses($folder('reports', array('a.php' => '<?php Mode::cases(); Mode::from(1); Mode::tryFrom(1); Mode::nothing(); Backed::cases();')));
check($kinds(PluginCompatibility::conflicts($u9, null, $enums, array())) === array('method Mode::nothing'), 'cases, from and tryFrom on an enum are never said to be missing',
	$show(PluginCompatibility::conflicts($u9, null, $enums, array())));
check(($enums['classes']['Backed']['parents'] ?? null) === array('Named'), 'an enum\'s backing type is not read as a parent', json_encode($enums['classes']['Backed'] ?? null));
check(($enums['classes']['Mode']['methods']['pick'][2] ?? null) === true && ($enums['classes']['Mode']['methods']['label'][2] ?? null) === false,
	'a return type of static does not make the next method static', json_encode($enums['classes']['Mode']['methods'] ?? null));
// A parameter with an attribute, and an argument holding one.
$attr = PluginCompatibility::surface($folder('letters', array('a.php' => '<?php class Safe { public static function secret(#[\\SensitiveParameter] string $pw, $x) {} public static function one(#[A(1, 2)] $a = [1, 2]) {} }')));
check(($attr['classes']['Safe']['methods']['secret'] ?? null) === array(2, 2, true) && ($attr['classes']['Safe']['methods']['one'] ?? null) === array(0, 1, true),
	'a parameter attribute does not end the parameter list', json_encode($attr['classes']['Safe']['methods'] ?? null));
$u8 = PluginCompatibility::uses($folder('reports', array('a.php' => '<?php Safe::secret("p", 1); Safe::secret(function (#[X] $a, $b) {}, 2); Safe::secret(1);')));
check($kinds(PluginCompatibility::conflicts($u8, null, $attr, array())) === array('arguments Safe::secret'), 'and a correct call to it is no item; one argument short is',
	$show(PluginCompatibility::conflicts($u8, null, $attr, array())));
check(PluginCompatibility::conflicts($u4, null, $a4, array()) === array(), 'cannot tell is no item here either');
check(PluginCompatibility::conflicts($uses, null, $before, array()) === array(), 'a plugin that fits gives nothing', $show(PluginCompatibility::conflicts($uses, null, $before, array())));

section('Stored items: which still hold');
check(count(PluginCompatibility::stillLost($items, $uses, $after)) === 10, 'all hold while nothing changed', $show(PluginCompatibility::stillLost($items, $uses, $after)));
check(PluginCompatibility::stillLost($items, $uses, $before) === array(), 'none holds once the target has everything again', $show(PluginCompatibility::stillLost($items, $uses, $before)));
$fixed = $plugin;
$fixed['includes/Reader.php'] = '<?php class Reader { public function run() { Box::kept(1); } }';
check(PluginCompatibility::stillLost($items, PluginCompatibility::uses($folder('reports', $fixed)), $after) === array(), 'none holds once the plugin no longer names them');
$object_item = array(array('target' => 'letters', 'kind' => 'object_method', 'name' => 'send_now', 'where' => 'x:1'));
check(count(PluginCompatibility::stillLost($object_item, $uses, $after, array($with_same_name))) === 1,
	'a call on an object stays lost when only another plugin has a method of that name');
$m_item = array(array('target' => 'letters', 'kind' => 'method', 'name' => 'M::gone', 'where' => 'x:1'));
check(PluginCompatibility::stillLost($m_item, $u4, $a4) === array(), 'an item that can no longer be told is dropped');
check(count(PluginCompatibility::stillLost($m_item, $u4, $a4, array($outside_has))) === 1, 'the others are used to follow a class\'s parents');

section('Same item, and overridden');
$a = array('target' => 't', 'kind' => 'method', 'name' => 'A::b', 'where' => 'one.php:1');
$b = array('target' => 't', 'kind' => 'method', 'name' => 'A::b', 'where' => 'two.php:9');
check(PluginCompatibility::sameItem($a, $b), 'where does not make two items differ');
check(!PluginCompatibility::sameItem($a, array('target' => 'u') + $a), 'another target is another item');
check(PluginCompatibility::withoutOverridden(array($a, $items[0]), array($b)) === array($items[0]), 'an overridden item is taken out');

section('What is never read');
$dir = $folder('reports', array('a.php' => '<?php Box::dropped();', 'big.php' => '<?php Box::in_big();' . str_repeat(' ', PluginCompatibility::MAX_FILE_BYTES)));
$outside = $folder('elsewhere', array('b.php' => '<?php Box::through_link();'));
symlink($outside, $dir . '/linked');
symlink($outside . '/b.php', $dir . '/linked.php');
$u6 = PluginCompatibility::uses($dir);
$names = array_map(function ($s) { return $s[1]; }, $u6['static']);
check($names === array('dropped'), 'a linked folder, a linked file and a file over the size limit are skipped', implode(', ', $names));
$linked_root = $base . '/root_link';
symlink($dir, $linked_root);
check(PluginCompatibility::uses($linked_root)['static'] === array(), 'a plugin folder that is itself a link is not read');
check(PluginCompatibility::surface($base . '/no_such_folder')['classes'] === array(), 'a folder that is not there reads as empty');
$broken = PluginCompatibility::surface($folder('letters', array('a.php' => '<?php class Half { public function ')));
check(is_array($broken['classes']), 'a file that does not parse does not stop the reading');

harness_finish();
