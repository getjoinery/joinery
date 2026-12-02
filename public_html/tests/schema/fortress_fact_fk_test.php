<?php
/** @joinery-test
 * name: fortress_fact_fk
 * tier: db
 * env: any
 * needs: []
 * covers: [public_html/includes/FortressAnchor.php, public_html/data/user_encryption_vaults_class.php, public_html/data/folders_class.php, public_html/data/files_class.php]
 */
/**
 * No table that carries a Fortress fact has its rows deleted or changed by
 * the database itself (specs/fortress_new_material_anchors.md D5).
 *
 * A foreign key with ON DELETE CASCADE, SET NULL or SET DEFAULT removes or
 * changes sealed rows where no code runs: the anchor never retires their
 * seals or re-seals them. Such a dependency runs through the model instead
 * ($foreign_key_actions), whose raw cascade the anchor sees. Checked twice:
 * in every model's declared foreign keys, and in the live schema.
 *
 * Run: php tests/run.php db --filter=fortress_fact_fk
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$fact_tables = array();
foreach (FortressAnchor::FACTS as $fact => $def) {
	$fact_tables[$def[0]] = $fact;
}

section('Declared foreign keys');

$declared = array();
$classes = LibraryFunctions::discover_model_classes(array(
	'require_tablename' => true,
	'require_field_specifications' => true,
	'include_plugins' => true,
));
$seen = 0;
foreach ($classes as $class) {
	if (!isset($fact_tables[$class::$tablename])) {
		continue;
	}
	$seen++;
	foreach ($class::$field_specifications as $field => $spec) {
		$on_delete = strtoupper(trim((string)($spec['foreign_key']['on_delete'] ?? '')));
		if (in_array($on_delete, array('CASCADE', 'SET NULL', 'SET DEFAULT'), true)) {
			$declared[] = $class . '::' . $field . ' ON DELETE ' . $on_delete;
		}
	}
}
check($seen >= 3, '(setup) the fact tables\' models were found', (string)$seen);
check(!$declared, 'no fact table declares a foreign key the database acts on', implode('; ', $declared));

section('The live schema');

$db = DbConnector::get_instance()->get_db_link();
$q = $db->prepare("SELECT conrelid::regclass::text AS tbl, conname, confdeltype FROM pg_constraint
	WHERE contype = 'f' AND confdeltype IN ('c', 'n', 'd') AND conrelid::regclass::text = ANY (?::text[])");
$q->execute(array('{' . implode(',', array_keys($fact_tables)) . '}'));
$live = array();
foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
	$live[] = $row['tbl'] . '.' . $row['conname'] . ' (' . $row['confdeltype'] . ')';
}
check(!$live, 'no foreign key on a fact table deletes or changes its rows', implode('; ', $live));

harness_finish();
