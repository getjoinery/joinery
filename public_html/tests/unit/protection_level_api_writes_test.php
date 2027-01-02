<?php
/** @joinery-test
 * name: protection_level_api_writes
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [public_html/data/*_class.php, public_html/plugins/**_class.php]
 */
/**
 * No key lowers a protection level through the record API (/api/v1/{Model}).
 *
 * A level says who can read a thing. Written as a plain column it would skip
 * everything a change of level asks (the owner, a confirmation, the unlocked
 * vault), and the site would open the content by itself at the owner's next
 * unlock. So on every model the record API writes, a level column is closed to
 * it ($api_unwritable_fields), or its model lets it only go up.
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

/** Models whose own set() refuses a lower level: the column and where it is refused. */
$only_up = array('Conversation' => 'cnv_protection_level');   // Conversation::set()

section('Level columns on models the record API writes');
$root = PathHelper::getIncludePath('');
$seen = 0;
$open = array();
foreach (array_merge(glob($root . 'data/*_class.php'), glob($root . 'plugins/*/data/*_class.php')) as $file) {
	$source = (string)file_get_contents($file);
	if (!preg_match('/[\'"][a-z]{3}_(?:protection|security)_level[\'"]\s*=>/', $source)) {
		continue;
	}
	require_once($file);
	preg_match_all('/^(?:final\s+)?class\s+(\w+)\s+extends\s+SystemBase\b/m', $source, $m);
	foreach ($m[1] as $class) {
		foreach (array_keys($class::$field_specifications) as $column) {
			if (!preg_match('/^[a-z]{3}_(protection|security)_level$/', $column)) {
				continue;
			}
			$seen++;
			$closed = !$class::$api_writable || $class::is_unwritable_field($column) || ($only_up[$class] ?? '') === $column;
			if (!$closed) {
				$open[] = $class . '.' . $column;
			}
		}
	}
}
check($seen >= 5, 'the level columns were found', $seen . ' found');
check($open === array(), 'none can be written by a key', implode(', ', $open));
check(CalendarPreference::$api_writable && CalendarPreference::is_unwritable_field('cpr_protection_level'),
	'a calendar\'s level is closed, on a model that is otherwise written');

section('One that goes only up');
$chat = new Conversation(NULL);
$chat->key = 1;
$chat->set('cnv_protection_level', ProtectionLevel::PRIVATE_, FALSE);   // as read from its row
$refused = false;
try { $chat->set('cnv_protection_level', ProtectionLevel::STANDARD); } catch (ConversationException $e) { $refused = true; }
check($refused && $chat->get('cnv_protection_level') === ProtectionLevel::PRIVATE_, 'a messenger chat refuses a lower level');

harness_finish();
?>
