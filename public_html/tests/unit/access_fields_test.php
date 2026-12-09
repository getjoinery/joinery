<?php
/** @joinery-test
 * name: access_fields
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 */
/**
 * PURPOSE: the "who can open this" fields of a file and a video are saved by
 * one piece of code.
 *
 * The file edit page and the video edit page each carried their own copy of
 * the save and of the four dropdowns. A mistake made in one was made in both:
 * the group dropdown saved the wrong group, and the tier dropdown was drawn
 * and never saved, on both pages at once.
 *
 * What is pinned:
 *   - AccessFields::apply() stores each choice, and stores an empty choice as
 *     NULL (no restriction), under whichever prefix it is handed
 *   - a gate placed by other code, which no provider lists (the forum post an
 *     attachment belongs to), is a choice in the dropdown; left out, the form
 *     showed All and the next save lifted the restriction
 *   - the same holds for a stored level, group or tier the list does not hold
 *     (a tier since switched off, a group since removed)
 *   - a field the form did not send is left as stored, and a gate that is not
 *     one of the choices is not stored
 *   - both edit pages save and draw through AccessFields and set none of the
 *     five columns themselves
 *
 * Runs offline — no network, no DB.
 *
 * Run:  php tests/unit/access_fields_test.php
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

/** Stands in for a File or Video: records what is set. */
class AccessFieldsTestRecord {
    public $stored = [];
    public $set = [];
    public function __construct(array $stored = []) { $this->stored = $stored; }
    public function get($column) { return $this->stored[$column] ?? null; }
    public function set($column, $value) { $this->set[$column] = $value; }
}
function applied(string $prefix, array $post, array $stored = []): array {
    $record = new AccessFieldsTestRecord($stored);
    AccessFields::apply($record, $prefix, $post);
    return $record->set;
}

foreach (['fil', 'vid'] as $p) {
    section("Saving, prefix $p");
    $all = ["{$p}_min_permission", "{$p}_grp_group_id", "{$p}_access_provider", "{$p}_access_ref", "{$p}_tier_min_level"];

    $holds = ["{$p}_access_provider" => 'event_registration', "{$p}_access_ref" => 28];
    $got = applied($p, ["{$p}_min_permission" => '5', "{$p}_grp_group_id" => '42', 'access_gate' => 'event_registration:28', "{$p}_tier_min_level" => '3'], $holds);
    check(array_keys($got) == $all, 'all five columns are set, and nothing else', implode(',', array_keys($got)));
    check($got["{$p}_min_permission"] === '5' && $got["{$p}_grp_group_id"] === '42', 'the level and the group chosen are the ones stored');
    check($got["{$p}_access_provider"] === 'event_registration' && $got["{$p}_access_ref"] === 28, 'the gate is split into its provider and its reference');
    check($got["{$p}_tier_min_level"] === 3, 'the tier is stored');

    $got = applied($p, ["{$p}_min_permission" => '', "{$p}_grp_group_id" => '', 'access_gate' => '', "{$p}_tier_min_level" => '']);
    check($got === array_fill_keys($all, null), 'every choice left empty is stored as NULL');

    check(applied($p, []) === [], 'a form that sends none of them changes none of them');
    check(array_keys(applied($p, ["{$p}_tier_min_level" => ''])) === ["{$p}_tier_min_level"], 'a form that sends one of them changes that one alone');

    $got = applied($p, ["{$p}_min_permission" => '0', "{$p}_tier_min_level" => '0']);
    check($got["{$p}_min_permission"] === '0', 'level 0 (any signed-in member) is kept, not read as empty');
    check($got["{$p}_tier_min_level"] === 0, 'tier 0 is kept, not read as empty');

    $got = applied($p, ['access_gate' => 'some_gate:'], ["{$p}_access_provider" => 'some_gate']);
    check($got["{$p}_access_provider"] === 'some_gate' && $got["{$p}_access_ref"] === null, 'a gate with no reference stores the provider alone');

    $got = applied($p, ['access_gate' => 'made_up:9'], $holds);
    check($got === [], 'a gate that is not one of the choices is not stored; the record keeps the one it has');
}

section('A gate no provider offers as a choice is kept');
// A forum attachment is gated on its post; the forum offers no list of posts.
$options = AccessFields::gateOptions('no_such_provider:6');
check(isset($options['no_such_provider:6']), 'the record\'s own gate is one of the choices, so a save sends it back',
    implode(',', array_keys($options)));
check(array_key_first($options) === '' && $options[''] === 'All', 'All is still the first choice');
check(!isset(AccessFields::gateOptions('')['no_such_provider:6']) && count(AccessFields::gateOptions('')) === count($options) - 1,
    'a record with no gate adds nothing');
$sent_back = applied('fil', ['access_gate' => 'no_such_provider:6'], ['fil_access_provider' => 'no_such_provider', 'fil_access_ref' => 6]);
check($sent_back['fil_access_provider'] === 'no_such_provider' && $sent_back['fil_access_ref'] === 6, 'sent back, it is stored as it was');

section('A stored level, group or tier the list does not hold is kept');
$list = ['' => 'None', 0 => 'Zero', 5 => 'Five'];
check(AccessFields::keepStored($list, 7, 'Level 7') === $list + ['7' => 'Level 7'], 'a value missing from the list is added, under the label given');
check(AccessFields::keepStored($list, '5', 'x') === $list && AccessFields::keepStored($list, 0, 'x') === $list, 'a value the list holds adds nothing (5, and 0)');
check(AccessFields::keepStored($list, null, 'x') === $list && AccessFields::keepStored($list, '', 'x') === $list, 'no stored value adds nothing');
$draw = file_get_contents(PathHelper::getIncludePath('includes/AccessFields.php'));
check(substr_count($draw, 'self::keepStored(') === 3 && substr_count($draw, 'self::gateOptions($current)') === 1,
    'all four dropdowns keep the stored value: level, group and tier through keepStored, the gate through gateOptions');

section('Both edit pages go through it');
foreach (['adm/admin_file_edit.php' => 'fil', 'adm/admin_video_edit.php' => 'vid'] as $page => $p) {
    $source = file_get_contents(PathHelper::getIncludePath($page));
    check(strpos($source, "AccessFields::apply(") !== false && strpos($source, "AccessFields::draw(") !== false, "$page saves and draws with AccessFields");
    $by_hand = preg_match_all("/['\"]{$p}_(?:min_permission|grp_group_id|access_provider|access_ref|tier_min_level)['\"]/", $source);
    check($by_hand === 0, "$page names none of the five columns itself", "$by_hand mentions");
}

harness_finish();
