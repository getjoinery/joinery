package com.getjoinery.calendar

import com.getjoinery.android.JsonValue
import java.text.DateFormat
import java.text.DateFormatSymbols
import java.text.SimpleDateFormat
import java.util.Calendar
import java.util.Date
import java.util.Locale
import java.util.TimeZone

/** One item on the personal calendar — the `calendar_feed` wire shape. Most
 *  items are projections (events, bookings); native personal entries also
 *  carry edit coordinates (entryId, occurrenceDate) so the editor can open
 *  without parsing web URLs. */
data class CalItem(
    val start: String,          // UTC "yyyy-MM-dd HH:mm:ss"
    val end: String,
    val allDay: Boolean,
    val title: String,
    val url: String?,
    val colorHex: String,
    val type: String,           // event | booking | external | personal
    val sourceKey: String,
    val blocksAvailability: Boolean,
    val status: String,         // confirmed | tentative | cancelled
    val entryId: Int?,
    val occurrenceDate: String?, // "yyyy-MM-dd", virtual occurrences only
    val timezone: String?,      // IANA zone an all-day item's days are in
    /** Encrypted, and the vault is locked: the title is a stand-in. */
    val locked: Boolean,
) {
    val isCancelled: Boolean get() = status == "cancelled"
    val isTentative: Boolean get() = status == "tentative"

    /** The word shown beside an item that is not simply on; null when it is. */
    val statusWord: String?
        get() = when {
            isCancelled -> "Cancelled"
            isTentative -> "Tentative"
            else -> null
        }

    /** Native entries are the ones this module can edit in place, unless
     *  locked: the vault is unlocked on the web page ([webTarget]). */
    val isEditableEntry: Boolean get() = entryId != null && !locked

    /** The web page a row opens: a locked entry's own form, or what the feed names. */
    val webTarget: String?
        get() = when {
            !locked || entryId == null -> url
            occurrenceDate != null -> "/profile/calendar/entry/$entryId/occurrence/$occurrenceDate"
            else -> "/profile/calendar/entry/$entryId"
        }
    val isRecurringOccurrence: Boolean get() = occurrenceDate != null

    companion object {
        fun from(json: JsonValue): CalItem? {
            val start = json["start"]?.stringValue ?: return null
            if (start.isEmpty()) return null
            return CalItem(
                start = start,
                end = json["end"]?.stringValue ?: start,
                allDay = json["all_day"]?.boolValue ?: false,
                title = json["title"]?.stringValue ?: "",
                url = json["url"]?.takeUnless { it.isNull }?.stringValue,
                colorHex = json["color"]?.stringValue ?: "#6b7280",
                type = json["type"]?.stringValue ?: "personal",
                sourceKey = json["source_key"]?.stringValue
                    ?: "$start-${json["title"]?.stringValue ?: ""}",
                blocksAvailability = json["blocks_availability"]?.boolValue ?: true,
                status = json["status"]?.stringValue ?: "confirmed",
                entryId = json["entry_id"]?.takeUnless { it.isNull }?.intValue,
                occurrenceDate = json["occurrence_date"]?.takeUnless { it.isNull }?.stringValue,
                timezone = json["timezone"]?.takeUnless { it.isNull }?.stringValue,
                locked = json["locked"]?.boolValue ?: false,
            )
        }
    }
}

/** One row of the member's list: a calendar of their own, or another source
 *  (events, bookings, boards) that can put something on the calendar. */
data class CalListRow(
    val which: Which,
    val name: String,
    val colorHex: String,
    val isDefault: Boolean,
    val hidden: Boolean,
) {
    sealed class Which {
        data class Calendar(val id: Int) : Which()
        data class Source(val key: String) : Which()
    }

    val id: String
        get() = when (which) {
            is Which.Calendar -> which.id.toString()
            is Which.Source -> which.key
        }
}

/** One of the member's own calendars, as a choice for an entry. */
data class CalChoice(val id: Int, val name: String, val isDefault: Boolean)

/** The `calendar_list` payload, and every list change's answer. A member always
 *  has a calendar; a site on a version without the list answers with an error. */
data class CalList(val rows: List<CalListRow>) {

    /** The same list with one row shown or hidden. */
    fun with(which: CalListRow.Which, hidden: Boolean): CalList =
        CalList(rows.map { if (it.which == which) it.copy(hidden = hidden) else it })

    /** The member's own calendars, the choices of an entry. */
    val calendars: List<CalChoice>
        get() = rows.mapNotNull { row ->
            (row.which as? CalListRow.Which.Calendar)?.let { CalChoice(it.id, row.name, row.isDefault) }
        }

    /** The calendar an entry's form shows: the one picked, else the one the
     *  entry is on, else (a new entry, [entry] null) the default. null: the
     *  form has no such field, because there is nothing to choose or the list
     *  does not have the entry's calendar yet. */
    fun shown(picked: Int?, entry: CalEntryDetail?): Int? {
        val calendars = this.calendars
        if (calendars.size < 2) return null
        if (calendars.any { it.id == picked }) return picked
        if (entry == null) return calendars.firstOrNull { it.isDefault }?.id
        return calendars.firstOrNull { it.id == entry.calendarId }?.id
    }

    /** The calendar a save names: for a new entry the one shown, for an old one
     *  only another than it is on. null: the site decides (the default, no change). */
    fun sent(picked: Int?, entry: CalEntryDetail?): Int? =
        shown(picked, entry).takeUnless { it == entry?.calendarId }

    companion object {
        fun from(data: JsonValue?): CalList? {
            val calendars = (data?.get("calendars")?.arrayValue ?: emptyList()).mapNotNull { json ->
                json["id"]?.intValue?.let { row(CalListRow.Which.Calendar(it), json) }
            }
            if (calendars.isEmpty()) return null
            val sources = (data?.get("sources")?.arrayValue ?: emptyList()).mapNotNull { json ->
                json["key"]?.stringValue?.let { row(CalListRow.Which.Source(it), json) }
            }
            return CalList(calendars + sources)
        }

        private fun row(which: CalListRow.Which, json: JsonValue) = CalListRow(
            which = which,
            name = json["name"]?.stringValue ?: "",
            colorHex = json["hex"]?.stringValue ?: "#6b7280",
            isDefault = json["is_default"]?.boolValue ?: false,
            hidden = json["hidden"]?.boolValue ?: false,
        )
    }
}

/** The `calendar_feed` payload. */
data class CalendarFeed(
    val items: List<CalItem>,
    val timezone: String,
) {
    companion object {
        fun from(data: JsonValue?): CalendarFeed? {
            if (data == null) return null
            return CalendarFeed(
                items = (data["items"]?.arrayValue ?: emptyList()).mapNotNull { CalItem.from(it) },
                timezone = data["timezone"]?.stringValue ?: "",
            )
        }
    }
}

/** Stored recurrence settings on a native entry (`calendar_entry`). */
data class CalRecurrence(
    val type: String?,          // daily | weekly | monthly | yearly | null
    val interval: Int,
    val daysOfWeek: List<Int>,  // weekly: 0=Sun…6=Sat; monthly by-weekday: single value
    val weekOfMonth: Int?,      // monthly by-weekday: 1-4, -1 = last
    val endDate: String?,       // "yyyy-MM-dd"
) {
    companion object {
        fun from(json: JsonValue?): CalRecurrence {
            val raw = json?.get("days_of_week")?.stringValue ?: ""
            return CalRecurrence(
                type = json?.get("type")?.takeUnless { it.isNull }?.stringValue,
                interval = maxOf(1, json?.get("interval")?.intValue ?: 1),
                daysOfWeek = raw.split(",").mapNotNull { it.trim().toIntOrNull() }.filter { it in 0..6 },
                weekOfMonth = json?.get("week_of_month")?.takeUnless { it.isNull }?.intValue,
                endDate = json?.get("end_date")?.takeUnless { it.isNull }?.stringValue,
            )
        }
    }
}

/** The `calendar_entry` payload — one native entry shaped for the editor. */
data class CalEntryDetail(
    val entryId: Int,
    val title: String,
    val date: String,           // wall-clock "yyyy-MM-dd"
    val endDate: String,        // the day it ends on; from a site that does not say, the start date
    val startTime: String,      // "HH:mm:ss"
    val endTime: String,
    val timezone: String,       // IANA zone the wall-clock values are in
    val allDay: Boolean,
    val blocksAvailability: Boolean,
    val isRecurringParent: Boolean,
    val recurrenceDescription: String,
    val recurrence: CalRecurrence,
    val calendarId: Int?,       // null from a site without several calendars
    /** Encrypted, and the vault is locked: the content is empty. */
    val locked: Boolean,
) {
    companion object {
        fun from(data: JsonValue?): CalEntryDetail? {
            val entry = data?.get("entry") ?: return null
            val id = entry["entry_id"]?.intValue ?: return null
            val date = entry["date"]?.stringValue ?: ""
            return CalEntryDetail(
                entryId = id,
                title = entry["title"]?.stringValue ?: "",
                date = date,
                endDate = entry["end_date"]?.takeUnless { it.isNull }?.stringValue ?: date,
                startTime = entry["start_time"]?.stringValue ?: "",
                endTime = entry["end_time"]?.stringValue ?: "",
                timezone = entry["timezone"]?.stringValue ?: "",
                allDay = entry["all_day"]?.boolValue ?: false,
                blocksAvailability = entry["blocks_availability"]?.boolValue ?: true,
                isRecurringParent = entry["is_recurring_parent"]?.boolValue ?: false,
                recurrenceDescription = entry["recurrence_description"]?.stringValue ?: "",
                recurrence = CalRecurrence.from(entry["recurrence"]),
                calendarId = entry["calendar_id"]?.takeUnless { it.isNull }?.intValue,
                locked = entry["locked"]?.boolValue ?: false,
            )
        }
    }
}

/** The two dates of an entry's form, "yyyy-MM-dd". */
data class EntryDays(val start: String, val end: String) {

    /** A new start date takes the end date along, so the length stays. */
    fun movedTo(day: String): EntryDays =
        EntryDays(day, CalDisplay.dayPlus(day, maxOf(0, CalDisplay.daysBetween(start, end))))

    companion object {
        /** An entry's. For one date of a series the site gives the series' first
         *  dates; this one's end is as many days after its start. */
        fun of(entry: CalEntryDetail, occurrence: String?): EntryDays {
            val days = EntryDays(entry.date, entry.endDate)
            return if (occurrence == null) days else days.movedTo(occurrence)
        }
    }
}

// MARK: - Date math (pure, unit-tested)

object CalDisplay {
    fun dbFormatter(): SimpleDateFormat =
        SimpleDateFormat("yyyy-MM-dd HH:mm:ss", Locale.US).apply {
            timeZone = TimeZone.getTimeZone("UTC")
        }

    /** Server times are UTC "yyyy-MM-dd HH:mm:ss(.ffffff)". */
    fun date(dbTime: String): Date? {
        if (dbTime.length < 19) return null
        return try {
            dbFormatter().parse(dbTime.substring(0, 19))
        } catch (e: Exception) {
            null
        }
    }

    /** Local day key ("yyyy-MM-dd" in the calendar's zone) for grouping. */
    fun dayKey(date: Date, calendar: Calendar): String {
        val c = calendar.clone() as Calendar
        c.time = date
        return String.format(
            Locale.US, "%04d-%02d-%02d",
            c.get(Calendar.YEAR), c.get(Calendar.MONTH) + 1, c.get(Calendar.DAY_OF_MONTH),
        )
    }

    fun startOfDay(date: Date, calendar: Calendar): Date {
        val c = calendar.clone() as Calendar
        c.time = date
        c.set(Calendar.HOUR_OF_DAY, 0)
        c.set(Calendar.MINUTE, 0)
        c.set(Calendar.SECOND, 0)
        c.set(Calendar.MILLISECOND, 0)
        return c.time
    }

    /** The first and last day an item is on: the day it starts and the day of its
     *  last moment, so one that ends at midnight is not on the day after. A timed
     *  item is read in the calendar's zone, an all-day one in its own: January 12
     *  is January 12 wherever the member is. */
    fun span(item: CalItem, calendar: Calendar): Pair<String, String>? {
        val start = date(item.start) ?: return null
        val own = calendar.clone() as Calendar
        if (item.allDay && item.timezone != null) {
            // For a name it does not know, getTimeZone() answers GMT.
            TimeZone.getTimeZone(item.timezone).takeIf { it.id == item.timezone }?.let { own.timeZone = it }
        }
        val first = dayKey(start, own)
        val end = date(item.end) ?: return first to first
        // Never before the first: an import can hold an item that ends when it starts.
        return first to maxOf(first, dayKey(Date(end.time - 1), own))
    }

    /** Those of [days] that an item is on. */
    fun dayKeys(item: CalItem, days: List<String>, calendar: Calendar): List<String> {
        val (first, last) = span(item, calendar) ?: return emptyList()
        return days.filter { it in first..last }
    }

    /** How many days [to] is after [from], both "yyyy-MM-dd". */
    fun daysBetween(from: String, to: String): Int {
        val a = date("$from 00:00:00") ?: return 0
        val b = date("$to 00:00:00") ?: return 0
        return ((b.time - a.time) / DAY_MS).toInt()
    }

    /** The day [count] days after [day], both "yyyy-MM-dd". */
    fun dayPlus(day: String, count: Int): String {
        val start = date("$day 00:00:00") ?: return day
        return dbFormatter().format(Date(start.time + count * DAY_MS)).substringBefore(' ')
    }

    private const val DAY_MS = 86_400_000L

    /** Agenda ordering: all-day items first, then by start instant. */
    val agendaComparator: Comparator<CalItem> =
        compareByDescending<CalItem> { it.allDay }.thenBy { it.start }.thenBy { it.sourceKey }

    /** What the agenda of [day] says: "2:00 PM – 3:30 PM", and for an item over
     *  several days "from 9:00 AM", "All day" and "until 5:00 PM". */
    fun timeLabel(item: CalItem, day: String, calendar: Calendar): String {
        if (item.allDay) return "All day"
        val start = date(item.start) ?: return ""
        val end = date(item.end) ?: return ""
        val (first, last) = span(item, calendar) ?: return ""
        val f = DateFormat.getTimeInstance(DateFormat.SHORT).apply { timeZone = calendar.timeZone }
        return when {
            first == last -> "${f.format(start)} – ${f.format(end)}"
            day == first -> "from ${f.format(start)}"
            day == last -> "until ${f.format(end)}"
            else -> "All day"
        }
    }
}

object CalMonthMath {
    /** The first instant of the month containing [anchor]. */
    fun monthStart(anchor: Date, calendar: Calendar): Date {
        val c = calendar.clone() as Calendar
        c.time = anchor
        c.set(Calendar.DAY_OF_MONTH, 1)
        c.set(Calendar.HOUR_OF_DAY, 0)
        c.set(Calendar.MINUTE, 0)
        c.set(Calendar.SECOND, 0)
        c.set(Calendar.MILLISECOND, 0)
        return c.time
    }

    /** Cells for a month grid honoring the calendar's first weekday:
     *  leading nulls, then one Date per day. */
    fun gridDays(anchor: Date, calendar: Calendar): List<Date?> {
        val first = monthStart(anchor, calendar)
        val c = calendar.clone() as Calendar
        c.time = first
        val dayCount = c.getActualMaximum(Calendar.DAY_OF_MONTH)
        val firstWeekday = c.get(Calendar.DAY_OF_WEEK)
        val leading = (firstWeekday - calendar.firstDayOfWeek + 7) % 7
        val cells = ArrayList<Date?>(leading + dayCount)
        repeat(leading) { cells.add(null) }
        for (day in 0 until dayCount) {
            val d = calendar.clone() as Calendar
            d.time = first
            d.add(Calendar.DAY_OF_MONTH, day)
            cells.add(d.time)
        }
        return cells
    }

    /** Weekday header symbols (single letters) in the calendar's display order. */
    fun weekdaySymbols(calendar: Calendar): List<String> {
        // DateFormatSymbols.shortWeekdays is 1-indexed (1 = Sunday).
        val shorts = DateFormatSymbols().shortWeekdays
        return (0 until 7).map { offset ->
            val weekday = ((calendar.firstDayOfWeek - 1 + offset) % 7) + 1
            shorts[weekday].take(1)
        }
    }

    /** What a month view loads: the month padded a week on each side, so
     *  leading/trailing grid cells have data too. */
    private fun window(anchor: Date, calendar: Calendar): Pair<Calendar, Calendar> {
        val first = monthStart(anchor, calendar)
        val start = calendar.clone() as Calendar
        start.time = first
        start.add(Calendar.DAY_OF_MONTH, -7)
        val end = calendar.clone() as Calendar
        end.time = first
        end.add(Calendar.MONTH, 1)
        end.add(Calendar.DAY_OF_MONTH, 7)
        return start to end
    }

    /** That window in UTC, as the feed is asked for it. */
    fun fetchWindow(anchor: Date, calendar: Calendar): Pair<String, String> {
        val (start, end) = window(anchor, calendar)
        val f = CalDisplay.dbFormatter()
        return f.format(start.time) to f.format(end.time)
    }

    /** The days of that window. */
    fun windowDays(anchor: Date, calendar: Calendar): List<String> {
        val (day, end) = window(anchor, calendar)
        val days = ArrayList<String>()
        while (day.before(end)) {
            days.add(CalDisplay.dayKey(day.time, calendar))
            day.add(Calendar.DAY_OF_MONTH, 1)
        }
        return days
    }
}
