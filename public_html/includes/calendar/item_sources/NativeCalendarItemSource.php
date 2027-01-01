<?php
require_once(PathHelper::getIncludePath('includes/calendar/CalendarItemSource.php'));
require_once(PathHelper::getIncludePath('data/entries_class.php'));
require_once(PathHelper::getIncludePath('data/entry_exceptions_class.php'));

/**
 * Projects native calendar entries — the appointments and blocked-out time a
 * subject creates directly on their own calendar (`cal_entries`). Handles both
 * standalone entries and recurring parents (which are expanded virtually).
 */
class NativeCalendarItemSource implements CalendarItemSource {

    public static function getKey(): string {
        return 'native';
    }

    public function getItems(
        CalendarSubject $subject,
        string $start_utc,
        string $end_utc,
        string $visibility
    ): array {
        $base_opts = [
            'subject_type' => $subject->type,
            'subject_id'   => $subject->id,
            'deleted'      => false,
        ];

        $items = [];

        // 1. Non-recurring entries that overlap the window.
        $non_recurring = new MultiCalendarEntry(array_merge($base_opts, ['non_recurring_only' => true]));
        $non_recurring->load();

        // Content is read only where it may be shown (the busy projection
        // never opens a sealed row), and a closed window makes the item
        // locked rather than failing the feed (CalendarEntry::content()).
        $details = ($visibility === CalendarItem::VIS_DETAILS);
        // The owner's calendars, once, for each item's color; never at busy.
        $calendars = $details ? Calendar::liveFor($subject) : null;

        foreach ($non_recurring as $entry) {
            $s = $entry->get('cal_start_utc');
            $e = $entry->get('cal_end_utc');
            if (!$s) {
                continue;
            }
            if (!$e) {
                $e = $s;
            }
            if (!($s < $end_utc && $e > $start_utc)) {
                continue;
            }
            $content = $details ? $entry->content()
                : ['title' => null, 'location' => null, 'link' => null, 'notes' => null, 'locked' => false];
            $calendar = $calendars ? Calendar::onWhich($entry->get('cal_cln_calendar_id'), $calendars) : null;
            $items[] = new CalendarItem([
                'start_utc'           => $s,
                'end_utc'             => $e,
                'all_day'             => (bool)$entry->get('cal_all_day'),
                'type'                => $entry->get('cal_type') ?: CalendarItem::TYPE_PERSONAL,
                'title'               => $details ? ($content['title'] ?: 'Busy') : null,
                'url'                 => ($details && !$content['locked']) ? '/profile/calendar?edit_entry=' . $entry->key : null,
                'location'            => $details ? $content['location'] : null,
                'link'                => $details ? $content['link'] : null,
                'blocks_availability' => (bool)$entry->get('cal_blocks_availability'),
                'status'              => (string)($entry->get('cal_status') ?: 'confirmed'),
                'visibility'          => $visibility,
                'source'              => self::getKey(),
                'source_key'          => 'native:cal-' . $entry->key,
                'entry_id'            => (int)$entry->key,
                'timezone'            => $entry->get('cal_timezone') ?: null,
                'locked'              => $content['locked'],
                'calendar_id'         => $calendar ? (int)$calendar->key : null,
                'color'               => $calendar ? $calendar->hex() : null,
            ]);
        }

        // 2. Recurring parents whose series overlaps the window — expand via get_instances_for_range().
        // The series' end date is a local one, up to a day behind the UTC date: the
        // pre-filter backs off a day, and the expansion trims by the time.
        $window_start_date = date('Y-m-d', strtotime(substr($start_utc, 0, 10) . ' -1 day'));
        $recurring = new MultiCalendarEntry(array_merge($base_opts, [
            'recurring_only'        => true,
            'start_utc_before'      => $end_utc,
            'end_date_null_or_gte'  => $window_start_date,
        ]));
        $recurring->load();

        // Collect parents in one pass, then load every parent's exceptions in a
        // single query (avoids an N+1 of one exception query per recurring parent).
        $parents = [];
        foreach ($recurring as $parent) {
            $parents[] = $parent;
        }

        $exc_by_parent = [];
        if ($parents) {
            $parent_ids = [];
            foreach ($parents as $p) {
                $parent_ids[] = $p->key;
            }
            $exc = new MultiCalEntryException(['cal_entry_ids' => $parent_ids]);
            $exc->load();
            foreach ($exc as $row) {
                $exc_by_parent[(int)$row->get('cex_cal_entry_id')][$row->get('cex_exception_date')] = true;
            }
        }

        foreach ($parents as $parent) {
            $parent_exc = $exc_by_parent[(int)$parent->key] ?? [];
            $instance_items = $parent->get_instances_for_range($start_utc, $end_utc, $visibility, $parent_exc, $calendars);
            foreach ($instance_items as $item) {
                $items[] = $item;
            }
        }

        return $items;
    }
}
