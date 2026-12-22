<?php
/** @joinery-test
 * name: site_copy_step_names
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 */
/**
 * Every step a site copy can run has a name in plain words on the Copy tab;
 * one without shows as its internal word.
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

$runner = (string)file_get_contents(PathHelper::getIncludePath('plugins/server_manager/includes/SiteCopyRunner.php'));
$tab = (string)file_get_contents(PathHelper::getIncludePath('plugins/server_manager/includes/node_detail_tabs/copy.php'));

section('The steps the runner lays, and their names');
preg_match_all("/array\\('op' => '([a-z_]+)'\\s*,\\s*'on' => '([a-z_]+)'(?:\\s*,\\s*'arg' => '([a-z_]+)')?/", $runner, $m, PREG_SET_ORDER);
$steps = array();
foreach ($m as $s) { $steps[$s[1] . (isset($s[3]) ? ':' . $s[3] : '') . '/' . $s[2]] = true; }
check(count($steps) > 30, 'the steps were read', (string)count($steps));
preg_match('/\$copy_step_labels = array\((.*?)\n\);/s', $tab, $l);
preg_match_all("/^\\t'([^']+)'\\s*=>/m", $l[1] ?? '', $names);
$unnamed = array_values(array_diff(array_keys($steps), $names[1]));
check($unnamed === array(), 'each has a name', implode(', ', $unnamed));

harness_finish();
