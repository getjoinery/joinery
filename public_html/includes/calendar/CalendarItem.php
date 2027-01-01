<?php

/**
 * One thing on a timeline.
 *
 * A value object — NOT necessarily a stored row. Most items are projected live
 * from their owning system (an event, a booking) and exist only for the length
 * of a request; native personal entries are the exception and are persisted in
 * cal_entries, but they too travel through the system as CalendarItem instances.
 *
 * All instants are UTC strings (Y-m-d H:i:s) — every wire value in the platform
 * is UTC; the viewer's timezone is applied only at render time.
 */
class CalendarItem {

    // type — drives colour + icon in the UI
    const TYPE_EVENT    = 'event';
    const TYPE_BOOKING  = 'booking';
    const TYPE_EXTERNAL = 'external';
    const TYPE_PERSONAL = 'personal';

    // visibility — how much of the item a viewer may see
    const VIS_DETAILS = 'details';   // owner sees title/url
    const VIS_BUSY    = 'busy';      // opaque block, no title/url

    /** The title a locked native entry shows in place of its sealed one. */
    const LOCKED_TITLE = 'Locked entry';

    public $start_utc;
    public $end_utc;
    public $all_day = false;
    public $type = self::TYPE_PERSONAL;
    public $title = null;               // owner-visible only
    public $url = null;                 // owner-visible only
    public $location = null;            // owner-visible only (native entries)
    public $link = null;                // owner-visible only (native entries): the join/open URL
    public $blocks_availability = true;
    // Firmness axis, distinct from blocks_availability (busy/free): 'tentative'
    // (AI/pipeline-extracted, unconfirmed) | 'confirmed' (default; every
    // human-authored and non-native source) | 'cancelled' (an .ics import's; it
    // takes no time in the busy projection).
    public $status = 'confirmed';
    public $visibility = self::VIS_DETAILS;
    public $source = null;              // CalendarItemSource key that produced it
    public $source_key = null;          // stable id per item: "{source}:{record-id}"

    // Native-entry edit coordinates (owner-visible only). Set by the native
    // source so consumers can open the right editor without parsing the url:
    // entry_id is the cal_entries row (the parent for a recurring occurrence),
    // occurrence_date (Y-m-d) is present only on virtual occurrences.
    public $entry_id = null;
    public $occurrence_date = null;

    // Which of the owner's calendars a native entry is on (Calendar). With its
    // color, for the owner only: a stranger learns neither.
    public $calendar_id = null;

    // The zone the item was written in (IANA id; native entries and Boards). The
    // instants above are UTC regardless; this lets a viewer in another zone
    // see "9:00 AM in Los Angeles" beside their own local rendering, and says
    // which days an all-day item is on (days()).
    public $timezone = null;

    // A native entry on a Private calendar whose owner's vault window is
    // closed: the times are real, the title is LOCKED_TITLE, location, link
    // and url are stripped, and the edit coordinates stay so a tap can offer
    // the unlock (docs/calendar.md § Protection level). A closed window is a
    // state the item carries, never an error the feed throws.
    public $locked = false;

    /** Default colour per type; a source may override via the `color` key. */
    private $color = null;

    const TYPE_COLORS = [
        self::TYPE_EVENT    => '#7e22ce',  // purple
        self::TYPE_BOOKING  => '#15803d',  // green
        self::TYPE_EXTERNAL => '#9333ea',  // violet
        self::TYPE_PERSONAL => '#2563eb',  // blue — the calendar's default look
    ];

    public function __construct(array $data = []) {
        foreach ($data as $k => $v) {
            if (property_exists($this, $k)) {
                $this->$k = $v;
            }
        }
        if (isset($data['color'])) {
            $this->color = $data['color'];
        }
    }

    public function getColor(): string {
        if ($this->color) {
            return $this->color;
        }
        return self::TYPE_COLORS[$this->type] ?? self::TYPE_COLORS[self::TYPE_PERSONAL];
    }

    /**
     * The first and the last day the item is on, [Y-m-d, Y-m-d]: the day it starts
     * and the day of its last moment. The end itself does not count, so an item
     * that ends at midnight is not on the day after.
     *
     * A timed item is read in the viewer's zone, an all-day one in its own: January
     * 12 is January 12 wherever the viewer is. spanOf() in assets/js/calendar-grid.js is the
     * same rule for the web grid.
     */
    public function days(string $viewer_tz): array {
        $tz    = ($this->all_day && $this->timezone) ? $this->timezone : $viewer_tz;
        $first = LibraryFunctions::convert_time($this->start_utc, 'UTC', $tz, 'Y-m-d');
        if (!$this->end_utc || $this->end_utc <= $this->start_utc) {
            return [$first, $first];
        }
        $last = LibraryFunctions::convert_time(
            LibraryFunctions::time_shift($this->end_utc, '-1 second', 'Y-m-d H:i:s'), 'UTC', $tz, 'Y-m-d');
        return [$first, max($first, $last)];
    }

    /**
     * Return a copy reduced to the given visibility. At `busy` level the title,
     * the url, the calendar and its color are stripped so nothing leaks to a stranger — enforced here at the
     * projection boundary, never by trusting a source to have done it.
     */
    public function atVisibility(string $visibility): CalendarItem {
        if ($visibility === self::VIS_BUSY) {
            $copy = clone $this;
            $copy->title = null;
            $copy->url = null;
            $copy->location = null;
            $copy->link = null;
            $copy->entry_id = null;
            $copy->occurrence_date = null;
            $copy->timezone = null;
            $copy->calendar_id = null;
            $copy->color = null;
            $copy->visibility = self::VIS_BUSY;
            return $copy;
        }
        return $this;
    }

    /** Shape the calendar_grid component consumes. */
    public function toArray(): array {
        return [
            'start'               => $this->start_utc,
            'end'                 => $this->end_utc,
            'all_day'             => $this->all_day,
            'title'               => $this->title,
            'url'                 => $this->url,
            'location'            => $this->location,
            'link'                => $this->link,
            'color'               => $this->getColor(),
            'type'                => $this->type,
            'source_key'          => $this->source_key,
            'blocks_availability' => $this->blocks_availability,
            'status'              => $this->status,
            'entry_id'            => $this->entry_id,
            'occurrence_date'     => $this->occurrence_date,
            'timezone'            => $this->timezone,
            'calendar_id'         => $this->calendar_id,
            'locked'              => (bool)$this->locked,
        ];
    }
}
