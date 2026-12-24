<?php
/** @joinery-test
 * name: formwriter_field_errors
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 */
/**
 * PURPOSE: every field type shows its errors and help the same way.
 *
 * Each field type once wrote its own error list and help line. The copies
 * drifted: the image picker showed neither, the checkbox list, time and
 * date-time controls did not point at their error (so a screen reader never
 * read it), and autofocus worked on text fields alone while every other field
 * accepted the option and dropped it.
 *
 * What is pinned, for every field type FormWriter offers:
 *   - an error is written once, under the id {name}_error, and at least one
 *     control points at that id
 *   - a field with no error writes no error block and no pointer
 *   - help text is written once
 *   - autofocus lands on exactly one control
 *   - a read-only choice in a checkbox list is disabled and still submitted
 *   - the error block and the help line each have one writer in the source
 *
 * Runs offline — no network, no DB.
 *
 * Run:  php tests/unit/formwriter_field_errors_test.php
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$_SERVER['REQUEST_URI'] = '/x';

function render_field(callable $fn): string {
    ob_start();
    $returned = $fn();
    return ob_get_clean() . (is_string($returned) ? $returned : '');
}

// name => [the name its errors are filed under, how to draw it]
$choices = ['options' => ['a' => 'A', 'b' => 'B']];
$fields = [
    'text'     => ['text',     fn($fw, $o) => $fw->textinput('text', 'Text', $o)],
    'password' => ['password', fn($fw, $o) => $fw->passwordinput('password', 'Password', $o)],
    'number'   => ['number',   fn($fw, $o) => $fw->numberinput('number', 'Number', $o)],
    'drop'     => ['drop',     fn($fw, $o) => $fw->dropinput('drop', 'Drop', $o + $choices)],
    'checkbox' => ['checkbox', fn($fw, $o) => $fw->checkboxinput('checkbox', 'Checkbox', $o)],
    'radio'    => ['radio',    fn($fw, $o) => $fw->radioinput('radio', 'Radio', $o + $choices)],
    'list'     => ['list',     fn($fw, $o) => $fw->checkboxList('list', 'List', $o + $choices)],
    'date'     => ['date',     fn($fw, $o) => $fw->dateinput('date', 'Date', $o)],
    'time'     => ['time',     fn($fw, $o) => $fw->timeinput('time', 'Time', $o)],
    'datetime' => ['datetime_dateinput', fn($fw, $o) => $fw->datetimeinput('datetime', 'Date and time', $o)],
    'file'     => ['file',     fn($fw, $o) => $fw->fileinput('file', 'File', $o)],
    'textbox'  => ['textbox',  fn($fw, $o) => $fw->textbox('textbox', 'Textbox', $o + ['htmlmode' => 'no'])],
    'textarea' => ['textarea', fn($fw, $o) => $fw->textarea('textarea', 'Textarea', $o)],
    'image'    => ['image',    fn($fw, $o) => $fw->imageinput('image', 'Image', $o)],
];
// The image picker is a strip of hidden radio buttons under a hover panel:
// nothing in it takes focus or an aria pointer.
$no_single_control = ['image'];

section('A field with an error');
foreach ($fields as $name => [$error_key, $draw]) {
    $fw = new FormWriterV2HTML5('errs_' . $name);
    $fw->addError($error_key, 'Refused <b>');
    $html = render_field(fn() => $draw($fw, []));
    $id = $name . '_error';
    check(substr_count($html, 'id="' . $id . '"') === 1 && substr_count($html, 'class="form-error"') === 1,
        "$name: one error block, under $id", substr_count($html, 'class="form-error"') . ' blocks');
    check(strpos($html, '<li>Refused &lt;b&gt;</li>') !== false, "$name: the message is written, escaped");
    if (!in_array($name, $no_single_control, true)) {
        check(strpos($html, 'aria-describedby="' . $id . '"') !== false && strpos($html, 'aria-invalid="true"') !== false,
            "$name: a control points at its error");
    }
}

section('The date-time pair: either half');
$fw = new FormWriterV2HTML5('errs_pair');
$fw->addError('when_timeinput', 'Bad time');
$html = render_field(fn() => $fw->datetimeinput('when', 'When', []));
check(substr_count($html, 'id="when_error"') === 1 && strpos($html, '<li>Bad time</li>') !== false, 'a time error is shown, in the one block');
check(preg_match('/<input type="number"[^>]*aria-describedby="when_error"/', $html) === 1, 'the time half points at it');
check(preg_match_all('/<input type="number"[^>]*class="[^"]*is-invalid/', $html) === 2 && preg_match('/<input type="date"[^>]*is-invalid/', $html) === 0, 'the two time boxes are marked, the date box is not');
check(preg_match('/<input type="date"[^>]*aria-describedby/', $html) === 0, 'the date half, which is fine, does not');

section('A field with no error');
foreach ($fields as $name => [$error_key, $draw]) {
    $fw = new FormWriterV2HTML5('clean_' . $name);
    $html = render_field(fn() => $draw($fw, []));
    check(strpos($html, 'form-error') === false && strpos($html, 'aria-invalid') === false && strpos($html, 'aria-describedby') === false,
        "$name: no error block, no pointer");
}

section('Help text');
foreach ($fields as $name => [$error_key, $draw]) {
    $fw = new FormWriterV2HTML5('help_' . $name);
    $html = render_field(fn() => $draw($fw, ['helptext' => 'Read <this>']));
    check(substr_count($html, '<small class="form-help">Read &lt;this&gt;</small>') === 1, "$name: written once, escaped");
}

section('autofocus');
foreach ($fields as $name => [$error_key, $draw]) {
    if (in_array($name, $no_single_control, true)) { continue; }
    $fw = new FormWriterV2HTML5('focus_' . $name);
    $html = render_field(fn() => $draw($fw, ['autofocus' => true]));
    check(preg_match_all('/<(?:input|select|textarea)\b[^>]*\sautofocus[\s>]/', $html) === 1, "$name: exactly one control takes the focus",
        preg_match_all('/\sautofocus[\s>]/', $html) . ' found');
    $fw = new FormWriterV2HTML5('nofocus_' . $name);
    $html = render_field(fn() => $draw($fw, []));
    check(strpos($html, ' autofocus') === false, "$name: none unless asked");
}

section('autocomplete');
foreach (['text', 'drop', 'date', 'textarea', 'textbox'] as $name) {
    $fw = new FormWriterV2HTML5('ac_' . $name);
    $html = render_field(fn() => $fields[$name][1]($fw, ['autocomplete' => 'off']));
    check(substr_count($html, ' autocomplete="off"') === 1, "$name: written once");
}

section('A read-only choice in a checkbox list');
$fw = new FormWriterV2HTML5('ro_list');
$html = render_field(fn() => $fw->checkboxList('ro', 'List', ['options' => [1 => 'One', 2 => 'Two', 3 => 'Three'], 'checked' => [1, 2], 'readonly' => [2, 3]]));
$box = function (int $n) use ($html): string { return preg_match('/<input type="checkbox"[^>]* value="' . $n . '"[^>]*>/', $html, $m) ? $m[0] : ''; };
check($box(1) !== '' && strpos($box(1), ' disabled') === false, 'the other choice can be changed', $box(1));
check(strpos($box(2), ' checked') !== false && strpos($box(2), ' disabled') !== false && strpos($box(3), ' disabled') !== false,
    'a read-only choice cannot', $box(2) . $box(3));
preg_match_all('/<input type="hidden" name="ro\[\]" value="(\d+)"/', $html, $hidden);
check($hidden[1] === ['2'], 'a checked one is still submitted, an unchecked one is not', json_encode($hidden[1]));
$html = render_field(fn() => $fw->checkboxList('ro2', 'List', ['options' => [1 => 'One', 2 => 'Two'], 'checked' => [2], 'readonly' => true]));
check(substr_count($html, ' disabled') === 2 && preg_match_all('/<input type="hidden" name="ro2\[\]" value="2"/', $html) === 1,
    'readonly true is every choice, and the checked one is still submitted', $html);
$html = render_field(fn() => $fw->checkboxList('ro3', 'List', ['options' => [1 => 'One', 2 => 'Two'], 'disabled' => true, 'readonly' => false]));
check(substr_count($html, ' disabled') === 2 && strpos($html, 'type="hidden"') === false, 'disabled true is every choice, readonly false is none', $html);

section('One writer each');
$source = file_get_contents(PathHelper::getIncludePath('includes/FormWriterV2HTML5.php'));
check(substr_count($source, 'class="form-error"') === 1, 'the error block is written in one place (buildErrorBlock)',
    substr_count($source, 'class="form-error"') . ' places');
check(substr_count($source, '<small class="form-help">') === 1, 'the help line is written in one place (buildHelpText)',
    substr_count($source, '<small class="form-help">') . ' places');
check(substr_count($source, "aria-describedby=\"' . htmlspecialchars(") === 0, 'no renderer writes the error pointer by hand (buildErrorAttributes)');

harness_finish();
