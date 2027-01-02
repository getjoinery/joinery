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
 *   - the subscription tier of a post, a page, an event and a product (the
 *     level, and the delay after which it opens to everyone) is saved and
 *     drawn the same way: their pages drew the two dropdowns and saved neither
 *   - a stored level lets in whom the dropdown names: none everyone, 0 anyone
 *     signed in, 5 and up that staff level; a file and a video ask it alike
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
/** Stands in for a post or an event, whose tier gate can lift by itself. */
class AccessFieldsTestTimedRecord extends AccessFieldsTestRecord {
    public static $field_specifications = ['pst_tier_min_level' => [], 'pst_tier_public_after_hours' => [], 'pst_published_time' => [],
        'evt_tier_min_level' => [], 'evt_tier_public_after_hours' => []];
}
/** Records what a form is asked to draw. */
class AccessFieldsTestForm {
    public $drawn = [];
    public function dropinput($name, $label, $options) { $this->drawn[$name] = $options; }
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
check(substr_count($draw, 'self::keepStored(') === 4 && substr_count($draw, 'self::gateOptions($current)') === 1,
    'all five dropdowns keep the stored value: level, group, tier and its delay through keepStored, the gate through gateOptions');

section('A stored level lets in whom the dropdown names');
/** Stands in for the session of a visitor (no user), a member or staff. */
class AccessFieldsTestSession {
    public function __construct(private ?int $user_id, private int $permission) {}
    public function get_user_id() { return $this->user_id; }
    public function get_permission() { return $this->permission; }
}
$people = ['a visitor' => new AccessFieldsTestSession(null, 0), 'a member' => new AccessFieldsTestSession(7, 0),
    'an assistant' => new AccessFieldsTestSession(8, 5), 'an admin' => new AccessFieldsTestSession(9, 8)];
$let_in = function (callable $asks) use ($people): string {
    return implode(', ', array_keys(array_filter($people, $asks)));
};
foreach ([[null, 'a visitor, a member, an assistant, an admin'], ['', 'a visitor, a member, an assistant, an admin'],
    [0, 'a member, an assistant, an admin'], ['0', 'a member, an assistant, an admin'], [5, 'an assistant, an admin'], ['8', 'an admin']] as [$level, $expected]) {
    foreach (['File' => 'fil', 'Video' => 'vid'] as $model => $p) {
        $record = new $model(NULL);
        $record->set("{$p}_min_permission", $level);
        $got = $let_in(fn($session) => $record->is_viewable($session));
        check($got === $expected, "$model, level " . var_export($level, true) . ": $expected", $got);
    }
    $record = new File(NULL);
    $record->set('fil_min_permission', $level);
    check($record->is_public() === ($level === null || $level === ''), '  and the file counts as public only with no level');
}

section('The subscription tier of a post, a page, an event, a product');
$tier_applied = function (string $prefix, array $post, $record) {
    AccessFields::applyTier($record, $prefix, $post);
    return $record->set;
};
check($tier_applied('pst', ['pst_tier_min_level' => '20', 'pst_tier_public_after_hours' => '72'], new AccessFieldsTestTimedRecord())
    === ['pst_tier_min_level' => 20, 'pst_tier_public_after_hours' => 72], 'the level and the delay chosen are the ones stored');
check($tier_applied('pst', ['pst_tier_min_level' => '', 'pst_tier_public_after_hours' => ''], new AccessFieldsTestTimedRecord())
    === ['pst_tier_min_level' => null, 'pst_tier_public_after_hours' => null], 'left empty, both are stored as NULL');
check($tier_applied('pst', ['pst_title' => 'x'], new AccessFieldsTestTimedRecord()) === [], 'a form that sends neither changes neither');
check($tier_applied('pro', ['pro_tier_min_level' => '10', 'pro_tier_public_after_hours' => '72'], new AccessFieldsTestRecord())
    === ['pro_tier_min_level' => 10], 'a model with no delay column stores the level alone');

$draw_tier = function (string $prefix, $record): array {
    $form = new AccessFieldsTestForm();
    AccessFields::drawTier($form, $record, $prefix, 'post');
    return $form->drawn;
};
$drawn = $draw_tier('pst', new AccessFieldsTestTimedRecord(['pst_tier_min_level' => 987, 'pst_tier_public_after_hours' => 5]));
check(array_keys($drawn) === ['pst_tier_min_level', 'pst_tier_public_after_hours'], 'both dropdowns are drawn', implode(',', array_keys($drawn)));
check(($drawn['pst_tier_min_level']['options'][987] ?? '') === 'Level 987 (no active tier)', 'a level whose tier was switched off is shown, so a save sends it back');
check(($drawn['pst_tier_public_after_hours']['options'][5] ?? '') === '5 hours', 'and so is a delay the list does not hold');
check(array_key_first($drawn['pst_tier_min_level']['options']) === '' && array_key_first($drawn['pst_tier_public_after_hours']['options']) === '',
    'no tier and never are the first choices');
check(strpos($drawn['pst_tier_public_after_hours']['helptext'], 'publish time') !== false
    && strpos($draw_tier('evt', new AccessFieldsTestTimedRecord())['evt_tier_public_after_hours']['helptext'], 'creation time') !== false,
    'the delay counts from publishing where there is a publish time, else from creation');
check(array_keys($draw_tier('pro', new AccessFieldsTestRecord())) === ['pro_tier_min_level'], 'a model with no delay column draws the level alone');

section('Both edit pages go through it');
foreach (['adm/admin_file_edit.php' => 'fil', 'adm/admin_video_edit.php' => 'vid'] as $page => $p) {
    $source = file_get_contents(PathHelper::getIncludePath($page));
    check(strpos($source, "AccessFields::apply(") !== false && strpos($source, "AccessFields::draw(") !== false, "$page saves and draws with AccessFields");
    $by_hand = preg_match_all("/['\"]{$p}_(?:min_permission|grp_group_id|access_provider|access_ref|tier_min_level)['\"]/", $source);
    check($by_hand === 0, "$page names none of the five columns itself", "$by_hand mentions");
}

section('The four edit pages save and draw the tier through it');
foreach (['plugins/joinery_blog/admin/admin_post_edit.php' => ['pst', null], 'plugins/joinery_pages/admin/admin_page_edit.php' => ['pag', null],
    'plugins/event_manager/admin/admin_event_edit.php' => ['evt', 'plugins/event_manager/admin/logic/admin_event_edit_logic.php'],
    'plugins/store/admin/admin_product_edit.php' => ['pro', 'plugins/store/admin/logic/admin_product_edit_logic.php']] as $page => [$p, $saver]) {
    $source = file_get_contents(PathHelper::getIncludePath($page));
    $saves = $saver ? file_get_contents(PathHelper::getIncludePath($saver)) : $source;
    check(preg_match('/AccessFields::applyTier\(\$\w+, \'' . $p . '\', \$(_POST|input)\)/', $saves) === 1, ($saver ?: $page) . ' saves it');
    check(preg_match('/AccessFields::drawTier\(\$formwriter, \$\w+, \'' . $p . '\', /', $source) === 1
        && !preg_match("/['\"]{$p}_tier_(?:min_level|public_after_hours)['\"]/", $source . $saves), "$page draws it, and names neither column itself");
}

harness_finish();
