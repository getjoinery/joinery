<?php

require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));
require_once(PathHelper::getIncludePath('plugins/bookings/logic/availability_logic.php'));

$page_vars = process_logic(availability_logic(array_merge($_GET, $_POST, $params ?? [])));
extract($page_vars);

$session = SessionControl::get_instance();

// --- option lists ---
$day_options = [0 => 'Sunday', 1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday'];
$time_options = [];
for ($m = 0; $m < 24 * 60; $m += 30) {
    $h = intdiv($m, 60); $min = $m % 60;
    $val = sprintf('%02d:%02d:00', $h, $min);
    $ampm = $h < 12 ? 'AM' : 'PM';
    $h12 = $h % 12; if ($h12 === 0) { $h12 = 12; }
    $time_options[$val] = sprintf('%d:%02d %s', $h12, $min, $ampm);
}
// Hours end at midnight at the latest, and never where a day starts.
$end_options = array_slice($time_options, 1, NULL, true) + ['24:00:00' => '12:00 AM (midnight)'];
$tz_options = Address::get_timezone_drop_array($schedule->get('sch_timezone'));

/** Render a <select> of times; $selected is an HH:MM:SS value. */
function av_time_select($name, $selected, $time_options) {
    $h = '<select name="' . htmlspecialchars($name) . '">';
    $h .= '<option value="">--</option>';
    foreach ($time_options as $val => $label) {
        $sel = (substr((string)$selected, 0, 8) === $val) ? ' selected' : '';
        $h .= '<option value="' . htmlspecialchars($val) . '"' . $sel . '>' . htmlspecialchars($label) . '</option>';
    }
    return $h . '</select>';
}
function av_day_select($name, $selected, $day_options) {
    $h = '<select name="' . htmlspecialchars($name) . '">';
    foreach ($day_options as $val => $label) {
        $sel = ((string)$selected === (string)$val) ? ' selected' : '';
        $h .= '<option value="' . $val . '"' . $sel . '>' . htmlspecialchars($label) . '</option>';
    }
    return $h . '</select>';
}

$page = new PublicPage();
$hoptions = array(
    'is_valid_page' => $is_valid_page ?? true,
    'title' => 'Availability',
    'breadcrumbs' => array('My Profile' => '/profile', 'Availability' => ''),
);
$page->public_header($hoptions, NULL);
echo PublicPage::BeginPage('Availability', $hoptions);
?>
<div class="jy-ui">
<div class="av-wrap">
<?php if (!empty($saved)): ?>
    <div class="av-saved">Availability saved.</div>
<?php endif; ?>
<?php if (!empty($errors)): ?>
    <div class="av-error"><?php foreach ($errors as $e) { echo htmlspecialchars($e) . '<br>'; } ?></div>
<?php endif; ?>

<?php
$formwriter = $page->getFormWriter('form1', ['action' => '/profile/bookings/availability']);
$formwriter->begin_form();
$formwriter->hiddeninput('save_availability', '', ['value' => '1']);
$formwriter->dropinput('sch_timezone', 'Timezone', [
    'options' => $tz_options,
    'value' => $schedule->get('sch_timezone'),
]);
?>

    <h2>Weekly hours</h2>
    <p class="av-muted">Add the times you're available each week. Overnight spans are entered as two windows on adjacent days, one ending at midnight and one starting at 12:00 AM.</p>
    <div id="av-windows">
<?php
$i = 0;
foreach ($windows as $w) {
    echo '<div class="av-row">';
    echo av_day_select("win_day[$i]", $w->get('scw_day_of_week'), $day_options);
    echo av_time_select("win_start[$i]", $w->get('scw_start_time'), $time_options);
    echo '<span>to</span>';
    echo av_time_select("win_end[$i]", $w->get('scw_end_time'), $end_options);
    echo '<button type="button" class="av-remove">Remove</button>';
    echo '</div>';
    $i++;
}
?>
    </div>
    <button type="button" class="av-add" data-av-add="window">+ Add hours</button>

    <h2>Date overrides</h2>
    <p class="av-muted">Override a specific date — set different hours, or mark it fully unavailable. Overrides replace your weekly hours for that date.</p>
    <div id="av-overrides">
<?php
$j = 0;
foreach ($overrides as $o) {
    $is_unavail = ($o->get('sco_start_time') === NULL && $o->get('sco_end_time') === NULL);
    echo '<div class="av-row">';
    echo '<input type="date" name="ovr_date[' . $j . ']" value="' . htmlspecialchars(substr($o->get('sco_date'), 0, 10)) . '">';
    echo '<label><input type="checkbox" name="ovr_unavailable[' . $j . ']" value="1" data-av-unavailable' . ($is_unavail ? ' checked' : '') . '> Unavailable</label>';
    echo '<span class="av-ovr-times' . ($is_unavail ? ' is-unavailable' : '') . '">';
    echo av_time_select("ovr_start[$j]", $o->get('sco_start_time'), $time_options);
    echo ' <span>to</span> ';
    echo av_time_select("ovr_end[$j]", $o->get('sco_end_time'), $end_options);
    echo '</span>';
    echo '<button type="button" class="av-remove">Remove</button>';
    echo '</div>';
    $j++;
}
?>
    </div>
    <button type="button" class="av-add" data-av-add="override">+ Add override</button>

    <div class="av-actions">
<?php $formwriter->submitbutton('btn_submit', 'Save availability'); ?>
    </div>
<?php $formwriter->end_form(); ?>

    <h2>Preview</h2>
    <p class="av-muted">Your open availability (green) against what's already on your calendar. Updates when you save.</p>
<?php
require_once(PathHelper::getIncludePath('includes/ComponentRenderer.php'));
echo ComponentRenderer::render(null, 'calendar_grid', [
    'view' => 'week',
    'feed_url' => '/api/v1/action/availability_preview',
]);
?>
</div>

<?php echo PageScript::json('availability-config', array(
    'time_options' => array_map(function ($k, $v) { return array((string)$k, (string)$v); }, array_keys($time_options), array_values($time_options)),
    'end_options'  => array_map(function ($k, $v) { return array((string)$k, (string)$v); }, array_keys($end_options), array_values($end_options)),
    'day_options'  => array_map(function ($k, $v) { return array((string)$k, (string)$v); }, array_keys($day_options), array_values($day_options)),
)), PageScript::src('plugins/bookings/assets/js/availability.js'); ?>
</div>

<?php
echo PublicPage::EndPage();
$page->public_footer(array('track' => TRUE));
?>
