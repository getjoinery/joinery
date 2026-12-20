<?php
/** @joinery-test
 * name: core_audit_1207_db
 * tier: db
 * env: any
 * needs: []
 * covers: [includes/SystemBase.php, data/public_menus_class.php, data/admin_menus_class.php, data/survey_questions_class.php, api/apiv1.php]
 */
/**
 * Fixes from the 12-07 core audit that need the database: a negative page
 * size or start reads as 0, the "no parent" menu filter keeps its OR inside
 * parentheses, a duplicate survey question is refused out loud, and the API
 * refuses a page it cannot multiply.
 *
 * Run: php tests/models/core_audit_1207_db_test.php
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

section('A negative page size or start reads as 0');

$neg = new MultiPublicMenu(array(), NULL, -5, -10);
$threw = null;
try { $neg->count_all(); foreach ($neg as $m) { break; } } catch (Throwable $e) { $threw = $e->getMessage(); }
check($threw === null, 'a collection given -5 and -10 runs instead of failing in SQL', (string)$threw);

section('The parent filters select the right menu rows');

$tag = 'Audit' . bin2hex(random_bytes(4));
$made = array();
$mk = function ($name, $parent) use (&$made, $tag) {
	$m = new PublicMenu(NULL);
	$m->set('pmu_name', $tag . $name);
	$m->set('pmu_link', '/x');
	$m->set('pmu_is_active', false);
	if ($parent !== null) $m->set('pmu_parent_menu_id', $parent);
	$m->save();
	$made[] = $m;
	return $m;
};
harness_defer(function () use (&$made) { foreach (array_reverse($made) as $m) { $m->permanent_delete(); } });
$top_null = $mk('top_null', null);
$top_zero = $mk('top_zero', 0);
$child = $mk('child', (int)$top_null->key);
$mine = array((int)$top_null->key, (int)$top_zero->key, (int)$child->key);
$keys = function (array $opts) use ($mine) {
	$out = array();
	foreach (new MultiPublicMenu($opts) as $m) { if (in_array((int)$m->key, $mine, true)) $out[] = (int)$m->key; }
	sort($out);
	return $out;
};
$tops = array((int)$top_null->key, (int)$top_zero->key); sort($tops);
check($keys(array('has_no_parent_menu_id' => true)) === $tops, 'no parent: the NULL and the 0 rows, not the child');
check($keys(array('has_parent_menu_id' => true)) === array((int)$child->key), 'has a parent: only the child');
check($keys(array('has_no_parent_menu_id' => true, 'pmu_is_active' => true)) === array(), 'a second filter still holds beside the OR (it is parenthesised)');
$admin_none = 0;
foreach (new MultiAdminMenu(array('has_no_parent_menu_id' => true, 'amu_slug' => 'no-such-slug-' . $tag)) as $a) { $admin_none++; }
check($admin_none === 0, 'the admin menu filter, beside another filter, matches nothing it should not');

section('A duplicate survey question is refused, not dropped');

// A real survey, so no row ever points at one that does not exist
// (referential_integrity reads every survey question's survey).
$survey = new Survey(NULL);
$survey->set('svy_name', $tag . ' survey');
$survey->save();
$svy = (int)$survey->key;
$dups = array();
// Runs last (deferred first): the survey goes after its questions.
harness_defer(function () use ($survey) { $survey->permanent_delete(); });
harness_defer(function () use (&$dups) { foreach ($dups as $d) { if ($d->key) $d->permanent_delete(); } });
$first = new SurveyQuestion(NULL);
$first->set('srq_svy_survey_id', $svy);
$first->set('srq_qst_question_id', 7);
$first->save();
$first->load();
harness_defer(function () use ($first) { $first->permanent_delete(); });
$dup = new SurveyQuestion(NULL);
$dup->set('srq_svy_survey_id', $svy);
$dup->set('srq_qst_question_id', 7);
$dups[] = $dup;
$refused = false;
try { $dup->save(); } catch (DisplayableUserException $e) { $refused = true; }
check($refused, 'saving the same question twice throws');
check(count(new MultiSurveyQuestion(array('survey_id' => $svy))) === 1, 'and only one row exists');

section('The API refuses a page it cannot use');

$src = (string)file_get_contents(PathHelper::getIncludePath('api/apiv1.php'));
check(strpos($src, "preg_match('/^[0-9]{1,9}$/', \$url_parts['page'])") !== false, 'page is checked as one to nine digits');
foreach (array('0' => true, '12' => true, '999999999' => true, '' => false, 'abc' => false, '-1' => false, '1.5' => false, '9999999999' => false, '99999999999999999999' => false) as $v => $ok) {
	check((bool)preg_match('/^[0-9]{1,9}$/', (string)$v) === $ok, "page '$v' is " . ($ok ? 'taken' : 'refused'));
}

harness_finish();
