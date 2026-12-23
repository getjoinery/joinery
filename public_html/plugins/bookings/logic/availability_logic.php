<?php

/**
 * Availability editor logic — the subject's single schedule: weekly windows,
 * date overrides, and the timezone the windows are defined in.
 *
 * One schedule per subject. Saving rewrites the whole window/override set from
 * the posted rows (soft-deleting the old set), which keeps the editor stateless
 * and avoids per-row id bookkeeping in the form. A form with anything wrong in
 * it stores nothing.
 */
function availability_logic(array $input): LogicResult {

    require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
    require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
    require_once(PathHelper::getIncludePath('includes/calendar/CalendarSubject.php'));
    require_once(PathHelper::getIncludePath('data/schedules_class.php'));
    require_once(PathHelper::getIncludePath('data/schedule_windows_class.php'));
    require_once(PathHelper::getIncludePath('data/schedule_overrides_class.php'));

    $settings = Globalvars::get_instance();
    if (!$settings->get_setting('bookings_active')) {
        return LogicResult::redirect('/profile');
    }

    $session = SessionControl::get_instance();
    $session->check_permission(0);
    $session->set_return();

    $page_vars = array();
    $page_vars['settings'] = $settings;
    $page_vars['session'] = $session;

    // Viewing the page writes nothing: a member who has never saved
    // availability sees an unsaved schedule in their own timezone, and the
    // row is made by their first save.
    $subject = CalendarSubject::user($session->get_user_id());
    $schedule = Schedule::for_subject($subject);
    if (!$schedule) {
        $schedule = new Schedule(NULL);
        $schedule->set('sch_subject_type', $subject->type);
        $schedule->set('sch_subject_id', $subject->id);
        $schedule->set('sch_timezone', $subject->getTimezone());
    }
    $page_vars['schedule'] = $schedule;
    $page_vars['errors'] = array();

    if (isset($_POST['save_availability'])) {
        // Everything posted is read and checked before anything is stored: a
        // refused form leaves the hours a host already has as they are.
        $timezone = LibraryFunctions::fetch_variable_local($input, 'sch_timezone', $schedule->get('sch_timezone'), '', '', 'safemode', NULL);
        $timezone = LibraryFunctions::time_zone_name($timezone);
        if ($timezone !== '') {
            $schedule->set('sch_timezone', $timezone);
        }
        $windows = availability_posted_windows($input, $page_vars['errors']);
        $overrides = availability_posted_overrides($input, $page_vars['errors']);

        if ($page_vars['errors']) {
            // The form comes back as it was filled in.
            $page_vars['windows'] = $windows;
            $page_vars['overrides'] = $overrides;
            $page_vars['saved'] = false;
            return LogicResult::render($page_vars);
        }

        DbConnector::transaction(function () use ($schedule, $subject, $timezone, $windows, $overrides) {
            if (!$schedule->key) {
                $schedule = Schedule::get_or_create_for_subject($subject);
                if ($timezone !== '') {
                    $schedule->set('sch_timezone', $timezone);
                }
            }
            if ($timezone !== '') {
                $schedule->save();
            }
            foreach (new MultiScheduleWindow(['schedule_id' => $schedule->key, 'deleted' => false]) as $row) {
                $row->soft_delete();
            }
            foreach (new MultiScheduleOverride(['schedule_id' => $schedule->key, 'deleted' => false]) as $row) {
                $row->soft_delete();
            }
            foreach ($windows as $win) {
                $win->set('scw_sch_schedule_id', $schedule->key);
                $win->save();
            }
            foreach ($overrides as $ov) {
                $ov->set('sco_sch_schedule_id', $schedule->key);
                $ov->save();
            }
        });
        return LogicResult::redirect('/profile/bookings/availability?saved=1');
    }

    // --- load current state for display ---
    // An unsaved schedule has no rows; a collection asked for schedule_id
    // NULL would drop the filter and load everyone's.
    $windows = new MultiScheduleWindow(['schedule_id' => $schedule->key ?: 0, 'deleted' => false]);
    $windows->order_by = ['scw_day_of_week' => 'ASC', 'scw_start_time' => 'ASC'];
    $windows->load();
    $page_vars['windows'] = $windows;

    $overrides = new MultiScheduleOverride(['schedule_id' => $schedule->key ?: 0, 'deleted' => false]);
    $overrides->order_by = ['sco_date' => 'ASC'];
    $overrides->load();
    $page_vars['overrides'] = $overrides;

    $page_vars['saved'] = !empty($input['saved']);

    return LogicResult::render($page_vars);
}

/**
 * One posted time as HH:MM:SS, '' for none chosen, or null for something that
 * is not a time. An end of midnight is the end of that day, 24:00:00: the
 * column keeps it, and the slot generator reads it as the next day's start.
 */
function availability_posted_time($posted, bool $is_end): ?string {
    $time = is_string($posted) ? trim($posted) : '';
    if ($time === '') {
        return '';
    }
    if ($is_end && in_array($time, ['00:00:00', '24:00:00'], true)) {
        return '24:00:00';
    }
    return preg_match('/^([01]\d|2[0-3]):[0-5]\d:[0-5]\d$/', $time) ? $time : null;
}

/**
 * The weekly windows of a posted form, unsaved. A row nothing was chosen in is
 * left out; what is wrong with any other is added to $errors.
 *
 * @return ScheduleWindow[]
 */
function availability_posted_windows(array $input, array &$errors): array {
    $column = function (string $name) use ($input): array {
        return isset($input[$name]) && is_array($input[$name]) ? $input[$name] : [];
    };
    $starts = $column('win_start');
    $ends = $column('win_end');
    $windows = [];
    foreach ($column('win_day') as $i => $day) {
        $start = availability_posted_time($starts[$i] ?? '', false);
        $end = availability_posted_time($ends[$i] ?? '', true);
        if ($start === '' && $end === '') {
            continue;
        }
        if (!is_string($day) || !preg_match('/^[0-6]$/', $day) || !$start || !$end) {
            $errors[] = 'Weekly hours need a day, a start time and an end time.';
        } elseif ($end <= $start) {
            $errors[] = "A window's end time must be after its start time.";
        }
        $window = new ScheduleWindow(NULL);
        $window->set('scw_day_of_week', is_string($day) ? (int)$day : 0);
        $window->set('scw_start_time', $start ?: NULL);
        $window->set('scw_end_time', $end ?: NULL);
        $windows[] = $window;
    }
    $errors = array_values(array_unique($errors));
    return $windows;
}

/**
 * The date overrides of a posted form, unsaved. A row with no date is left
 * out; what is wrong with any other is added to $errors.
 *
 * @return ScheduleOverride[]
 */
function availability_posted_overrides(array $input, array &$errors): array {
    $column = function (string $name) use ($input): array {
        return isset($input[$name]) && is_array($input[$name]) ? $input[$name] : [];
    };
    $unavailable = $column('ovr_unavailable');
    $starts = $column('ovr_start');
    $ends = $column('ovr_end');
    $overrides = [];
    foreach ($column('ovr_date') as $i => $date) {
        $date = is_string($date) ? trim($date) : '';
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            continue;
        }
        $start = $end = NULL;   // both NULL: unavailable that day
        if (empty($unavailable[$i])) {
            $start = (string)availability_posted_time($starts[$i] ?? '', false);
            $end = (string)availability_posted_time($ends[$i] ?? '', true);
            if ($start === '' || $end === '' || $end <= $start) {
                $errors[] = "Override $date needs a valid start/end time, or mark it unavailable.";
            }
        }
        $override = new ScheduleOverride(NULL);
        $override->set('sco_date', $date);
        $override->set('sco_start_time', $start);
        $override->set('sco_end_time', $end);
        $overrides[] = $override;
    }
    return $overrides;
}
