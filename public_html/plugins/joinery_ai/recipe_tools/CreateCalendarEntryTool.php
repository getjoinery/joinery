<?php
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/RecipeToolInterface.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/QueueableToolInterface.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/ProposedActionFacts.php'));
require_once(PathHelper::getIncludePath('includes/calendar/CalendarEntryImporter.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));

/**
 * Put an entry on the acting user's own calendar — through the one
 * owner-fixed door every AI-originated entry takes, CalendarEntryImporter
 * (specs/joinery_ai_calendar_ai_surface.md).
 *
 * Queueable, and that is the point of it: the email schedule job PROPOSES an
 * entry it found in a stranger's mail by enqueueing this call for the owner
 * (specs/security_inventory.md S17), and the card the owner approves is
 * rendered from these literal arguments. The entry is created only when they
 * approve, and then exactly as the importer always creates one: tentative,
 * on their own calendar, deduped on its provenance so a second proposal for
 * the same message updates the same entry.
 *
 * The subject is always the acting user. Nothing in the input can aim the
 * entry at anyone else's calendar.
 *
 * @version 1.6 - last_day: an all-day entry over several days, on the card too
 * @version 1.5 - a time zone by an old name is taken, not swapped for the owner's
 * @version 1.4 - proposalFields(): the card as labelled fields; the whole
 *   note behind a 'more', the link on one line the owner can expand
 * @version 1.3 - a Fortress source email is named, never read
 * @version 1.2
 * @changelog 1.2 - location, link (shown in full), notes on the card and
 *   through to the importer (specs/calendar_entry_details.md)
 * @changelog 1.1 - the card shows the time in the owner's zone with the
 *   email's own clock alongside, and names the source email (subject, sender,
 *   mailbox) instead of its row id
 */
class CreateCalendarEntryTool implements RecipeToolInterface, QueueableToolInterface, ProposalFieldsInterface {

    /**
     * The card, from the literal arguments, for the owner who will read it:
     *
     *   Add to your calendar: Joinery // Akamai
     *   Mon, Sep 14 · 1:30–2:00 PM EDT (12:30–1:00 PM CDT)
     *   From the email “Joinery // Akamai” sent by Akamai <x@akamai.com> to info@getjoinery.com
     *
     * The time is shown in the OWNER's timezone — that is what their calendar
     * will show and what they will live by — with the event's own wall clock
     * in parentheses when the email named a different zone, so the card can
     * be checked against the email without arithmetic.
     *
     * The source line names the message the proposal came from, looked up by
     * id at render time — never carried in the arguments, where a model could
     * write it. It is shown only if the owner may read that mailbox; a chat
     * model naming a stranger's message id gets a line saying the email
     * cannot be opened, not its subject.
     */
    public function renderProposedAction(array $input, ?int $owner_id = null): array {
        $lines = ProposedActionFacts::titled('Add to your calendar: ', 'Title', $input['title'] ?? '');
        $lines[] = self::whenLine($input, $owner_id);
        $location = trim((string)($input['location'] ?? ''));
        if ($location !== '') $lines = array_merge($lines, ProposedActionFacts::verbatim('Where', $location));
        $link = trim((string)($input['link'] ?? ''));
        if ($link !== '') $lines = array_merge($lines, ProposedActionFacts::verbatim('Link', $link));
        $notes = trim((string)($input['notes'] ?? ''));
        if ($notes !== '') $lines = array_merge($lines, ProposedActionFacts::verbatim('Notes', $notes));
        $source = self::source($input, $owner_id);
        if ($source !== null) $lines[] = $source['line'];
        return $lines;
    }

    /** The same facts as labelled fields (ProposalFieldsInterface). */
    public function proposalFields(array $input, ?int $owner_id = null): array {
        $fields = [];
        $title = trim((string)($input['title'] ?? ''));
        if (count(ProposedActionFacts::titled('', 'Title', $title)) > 1) {
            $fields[] = ProposedActionFacts::field('Title', ProposedActionFacts::revealed($title));
        }
        $fields[] = ProposedActionFacts::field('When', preg_replace('/^When: /', '', self::whenLine($input, $owner_id)));
        $location = trim((string)($input['location'] ?? ''));
        if ($location !== '') $fields[] = ProposedActionFacts::field('Where', ProposedActionFacts::revealed($location));
        $link = trim((string)($input['link'] ?? ''));
        if ($link !== '') {
            $fields[] = ProposedActionFacts::field('Link', ProposedActionFacts::revealed($link),
                ProposedActionFacts::DISPLAY_LINE);
        }
        $notes = trim((string)($input['notes'] ?? ''));
        if ($notes !== '') {
            $fields[] = ProposedActionFacts::field('Notes', ProposedActionFacts::text($notes),
                ProposedActionFacts::DISPLAY_CLAMP);
        }
        $source = self::source($input, $owner_id);
        if ($source !== null) $fields[] = ProposedActionFacts::field('Source', $source['value']);
        return [
            'kicker'   => 'Add to your calendar',
            'headline' => ProposedActionFacts::scalar($input['title'] ?? ''),
            'fields'   => $fields,
        ];
    }

    /**
     * "Mon, Sep 14 · 1:30–2:00 PM EDT (12:30–1:00 PM CDT)". The year appears
     * only when it is not this year; a multi-day span states both ends in
     * full; an all-day entry says so instead of a clock time, after its first
     * and, when there is one, its last day.
     */
    private static function whenLine(array $input, ?int $owner_id): string {
        $start = trim((string)($input['start_local'] ?? ''));
        $end   = trim((string)($input['end_local'] ?? ''));
        $known_tz = LibraryFunctions::time_zone_name($input['timezone'] ?? '');
        $event_tz = $known_tz ?: trim((string)($input['timezone'] ?? ''));
        if (!CalendarEntryImporter::isTime($start)) {
            // Malformed input still renders literally — the card never hides
            // what would be attempted.
            return 'When: ' . ($start === '' ? '(empty)' : ProposedActionFacts::revealed($start))
                . ($event_tz !== '' ? ' ' . ProposedActionFacts::revealed($event_tz) : '');
        }
        if ($known_tz === '') $event_tz = self::ownerTimezone($owner_id);
        if (!empty($input['all_day'])) {
            $days = self::dayLabel($start, $event_tz, $event_tz);
            try {
                $last = CalendarEntryImporter::lastDay($start, $input['last_day'] ?? null);
                if ($last !== substr($start, 0, 10)) {
                    $days .= ' – ' . self::dayLabel($last . ' 00:00:00', $event_tz, $event_tz);
                }
            } catch (InvalidArgumentException $e) {
                // Refused when approved; shown as it was written.
                $days .= ' – ' . ProposedActionFacts::revealed(trim((string)$input['last_day']));
            }
            return $days . ' · all day';
        }
        if (!CalendarEntryImporter::isTime($end)) $end = '';

        $owner_tz = self::ownerTimezone($owner_id);
        $line = self::spanLabel($start, $end, $event_tz, $owner_tz);
        if ($owner_tz !== $event_tz
                && LibraryFunctions::convert_time($start, $event_tz, $owner_tz, 'P')
                    !== LibraryFunctions::convert_time($start, $event_tz, $event_tz, 'P')) {
            // The email's zone keeps a different clock: show its wall time
            // too, so the card can be checked against the email as written.
            $line .= ' (' . self::spanLabel($start, $end, $event_tz, $event_tz, true) . ')';
        }
        return $line;
    }

    /** "Mon, Sep 14 · 1:30–2:00 PM EDT" in $display_tz; $compact drops the day when it is the same. */
    private static function spanLabel(string $start, string $end, string $from_tz,
            string $display_tz, bool $compact = false): string {
        $day = self::dayLabel($start, $from_tz, $display_tz);
        $clock = LibraryFunctions::convert_time($start, $from_tz, $display_tz, 'g:i A');
        $abbr  = LibraryFunctions::convert_time($start, $from_tz, $display_tz, 'T');
        if ($end === '') {
            return ($compact ? '' : $day . ' · ') . $clock . ' ' . $abbr;
        }
        $same_day = LibraryFunctions::convert_time($start, $from_tz, $display_tz, 'Y-m-d')
            === LibraryFunctions::convert_time($end, $from_tz, $display_tz, 'Y-m-d');
        if ($same_day) {
            $end_clock = LibraryFunctions::convert_time($end, $from_tz, $display_tz, 'g:i A');
            // "1:30–2:00 PM", not "1:30 PM–2:00 PM", when both ends share a meridiem.
            if (substr($clock, -3) === substr($end_clock, -3)) $clock = substr($clock, 0, -3);
            return ($compact ? '' : $day . ' · ') . $clock . '–' . $end_clock . ' ' . $abbr;
        }
        return $day . ', ' . $clock . ' – '
            . self::dayLabel($end, $from_tz, $display_tz) . ', '
            . LibraryFunctions::convert_time($end, $from_tz, $display_tz, 'g:i A') . ' ' . $abbr;
    }

    /** "Mon, Sep 14", with the year only when it is not this year. */
    private static function dayLabel(string $when, string $from_tz, string $display_tz): string {
        $this_year = LibraryFunctions::convert_time(gmdate('Y-m-d H:i:s'), 'UTC', $display_tz, 'Y');
        $year = LibraryFunctions::convert_time($when, $from_tz, $display_tz, 'Y');
        return LibraryFunctions::convert_time($when, $from_tz, $display_tz,
            $year === $this_year ? 'D, M j' : 'D, M j, Y');
    }

    /** The owner's profile timezone, else the site default — the same rule the tool contexts use. */
    private static function ownerTimezone(?int $owner_id): string {
        if ($owner_id !== null && $owner_id > 0) {
            $user = new User($owner_id, TRUE);
            $tz = LibraryFunctions::time_zone_name($user->get('usr_timezone'));
            if ($tz !== '') return $tz;
        }
        return LibraryFunctions::time_zone_name(Globalvars::get_instance()->get_setting('default_timezone')) ?: 'UTC';
    }

    /**
     * Which email this came from, as the owner would recognise it: subject,
     * sender, and the mailbox it arrived in — as the card's line ('line') and
     * as its Source field ('value'). Null when there is no source (a chat
     * proposal with no source_ref).
     */
    private static function source(array $input, ?int $owner_id): ?array {
        $ref = trim((string)($input['source_ref'] ?? ''));
        if ($ref === '') return null;
        $said = function (string $line, string $value): array {
            return ['line' => $line, 'value' => $value];
        };
        if (!ctype_digit($ref) || !class_exists('InboundEmailMessage')) {
            $v = ProposedActionFacts::scalar($ref);
            return $said('From: ' . $v, $v);
        }
        $unreadable = $said('From an email you cannot open (#' . $ref . ')',
            'An email you cannot open (#' . $ref . ')');
        if ($owner_id === null || $owner_id <= 0) return $unreadable;

        // A collection lookup, so a model-named id that matches nothing is
        // simply an empty result rather than a logged missing-row error.
        $msg = null;
        foreach (new MultiInboundEmailMessage(['iem_inbound_email_message_id' => (int)$ref, 'deleted' => false]) as $row) {
            $msg = $row;
        }
        if ($msg === null) return $unreadable;
        $alias_id = (int)$msg->get('iem_iea_inbound_email_alias_id');
        $owner = new User($owner_id, TRUE);
        $viewer = MailboxViewer::forUser($owner_id, (int)$owner->get('usr_permission'));
        if ($alias_id <= 0 || !$viewer->canReadMessage($msg)) return $unreadable;

        $mailbox = '';
        $alias = new InboundEmailAlias($alias_id, TRUE);
        if ($alias->key) {
            $domain = new InboundEmailDomain((int)$alias->get('iea_ied_inbound_email_domain_id'), TRUE);
            $mailbox = (string)$alias->get('iea_alias')
                . ($domain->key ? '@' . (string)$domain->get('ied_domain') : '');
        }
        $in_mailbox = $mailbox !== '' ? ' to ' . ProposedActionFacts::scalar($mailbox) : '';

        // Fortress mail opens only on its owner's devices; the server names it, never reads it.
        if (InboundEmailMessage::isBrowserSealed($msg)) {
            return $said('From an end-to-end encrypted email' . $in_mailbox,
                'An end-to-end encrypted email' . $in_mailbox);
        }
        try {
            $subject = ProposedActionFacts::scalar($msg->get('iem_subject'));
            $sender  = ProposedActionFacts::scalar($msg->get('iem_sender'));
        } catch (VaultLockedException $e) {
            // The row's own facts are open but this message is sealed and the
            // window has closed between the two reads.
            return $said('From a sealed email' . $in_mailbox . ' (unlock your vault to see which)',
                'A sealed email' . $in_mailbox . ' (unlock your vault to see which)');
        }
        return $said('From the email “' . $subject . '” sent by ' . $sender . $in_mailbox,
            'The email “' . $subject . '” from ' . $sender . $in_mailbox);
    }

    public static function name(): string {
        return 'create_calendar_entry';
    }

    public static function description(): string {
        return 'Add an entry to the owner\'s own personal calendar. It is created '
             . 'tentative; the owner confirms or removes it in the calendar. '
             . 'Give wall-clock times and an IANA timezone.';
    }

    public static function inputSchema(): array {
        return [
            'type' => 'object',
            'required' => ['title', 'start_local'],
            'properties' => [
                'title'       => ['type' => 'string', 'description' => 'Event title (max 255 chars).'],
                'start_local' => ['type' => 'string', 'description' => 'Start, Y-m-d H:i:s wall clock.'],
                'end_local'   => ['type' => 'string', 'description' => 'End of a timed entry, Y-m-d H:i:s wall clock. Defaults to one hour after the start.'],
                'timezone'    => ['type' => 'string', 'description' => 'IANA timezone (e.g. America/New_York). Defaults to the owner\'s.'],
                'all_day'     => ['type' => 'boolean', 'description' => 'True for a date with no time (a deadline, a due date) or whole days (a trip, a conference).'],
                'last_day'    => ['type' => 'string', 'description' => 'The last day of an all-day entry over several days, Y-m-d; omit it for one day. In an .ics file, and in cal_end_local, the end of an all-day event is the day AFTER its last day.'],
                'location'    => ['type' => 'string', 'description' => 'Where it is, as stated (room, address, venue, "Zoom"). Max 255 chars.'],
                'link'        => ['type' => 'string', 'description' => 'The one http(s) URL that gets the owner in (join, tickets, confirmation), copied exactly.'],
                'notes'       => ['type' => 'string', 'description' => 'Plain-text facts the owner will need (confirmation number, dial-in, what to bring).'],
            ],
        ];
    }

    public function execute(array $input, ToolContext $ctx) {
        $title       = trim((string)($input['title'] ?? ''));
        $start_local = trim((string)($input['start_local'] ?? ''));
        $end_local   = isset($input['end_local']) && trim((string)$input['end_local']) !== ''
            ? trim((string)$input['end_local']) : null;
        $all_day     = !empty($input['all_day']);
        $tz          = LibraryFunctions::time_zone_name($input['timezone'] ?? '');
        if ($tz === '') {
            $tz = $ctx->ownerTimezone();
        }
        if ($end_local === null && !$all_day && CalendarEntryImporter::isTime($start_local)) {
            $end_local = LibraryFunctions::time_shift($start_local, '1 hour', 'Y-m-d H:i:s');
        }

        // Provenance is a dedup key scoped to the acting user's own calendar.
        // The schedule job sets it to the message id so a re-judged message
        // updates its entry rather than adding a second; a model can name one
        // too, and the worst it can do with that is update its own earlier entry.
        $source_ref = isset($input['source_ref']) && trim((string)$input['source_ref']) !== ''
            ? trim((string)$input['source_ref']) : null;

        $fields = [
            'title'       => $title,
            'start_local' => $start_local,
            'end_local'   => $end_local,
            'timezone'    => $tz,
            'all_day'     => $all_day,
            'last_day'    => $input['last_day'] ?? null,
            'source'      => $source_ref !== null ? 'email' : 'assistant',
            'source_ref'  => $source_ref,
        ];
        // Details only when given: a re-proposal that omits one leaves the
        // existing entry's value in place (the importer's rule).
        foreach (['location', 'link', 'notes'] as $k) {
            if (isset($input[$k]) && trim((string)$input[$k]) !== '') {
                $fields[$k] = trim((string)$input[$k]);
            }
        }

        try {
            $entry = CalendarEntryImporter::upsert($ctx->actingUserId(), $fields);
        } catch (InvalidArgumentException $e) {
            return ['content' => 'create_calendar_entry error: ' . $e->getMessage(), 'is_error' => true];
        }

        return json_encode([
            'status'   => 'success',
            'summary'  => 'Added to the calendar as a tentative entry: ' . $title,
            'entry_id' => (int)$entry->key,
        ], JSON_UNESCAPED_SLASHES);
    }

}
