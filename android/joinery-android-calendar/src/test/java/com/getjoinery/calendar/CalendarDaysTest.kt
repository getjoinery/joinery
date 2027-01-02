package com.getjoinery.calendar

import com.getjoinery.android.JsonValue
import java.util.Calendar
import java.util.Locale
import java.util.TimeZone
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

/** Entries over several days: which days of a month an item is on, what each of
 *  them says, and the two dates of the form. CalendarDaysTests.swift has the same cases. */
class CalendarDaysTest {

    private val locale = Locale.getDefault()

    @Before
    fun inEnglish() = Locale.setDefault(Locale.US)

    @After
    fun asItWas() = Locale.setDefault(locale)

    private fun calendar(zone: String = "America/New_York"): Calendar =
        Calendar.getInstance(TimeZone.getTimeZone(zone)).apply { firstDayOfWeek = Calendar.SUNDAY }

    private fun item(start: String, end: String, allDay: Boolean = false, zone: String? = null): CalItem {
        val more = if (zone == null) "" else ""","timezone":"$zone""""
        return CalItem.from(JsonValue.parse("""{"start":"$start","end":"$end","title":"T","all_day":$allDay$more}"""))!!
    }

    /** The days of a month's window an item is on, as "first … last, count". */
    private fun days(item: CalItem, calendar: Calendar, month: String = "2027-01-15"): String {
        val window = CalMonthMath.windowDays(CalDisplay.date("$month 12:00:00")!!, calendar)
        val keys = CalDisplay.dayKeys(item, window, calendar)
        return if (keys.isEmpty()) "none" else "${keys.first()} … ${keys.last()}, ${keys.size}"
    }

    private fun says(item: CalItem, day: String, calendar: Calendar): String =
        CalDisplay.timeLabel(item, day, calendar).replace('\u202F', ' ')

    // MARK: Which days

    @Test
    fun aTimedItemIsOnEachOfItsDays() {
        val trip = item("2027-01-12 14:00:00", "2027-01-14 22:00:00", zone = "America/New_York")  // 9 AM to 5 PM there
        assertEquals("2027-01-12 … 2027-01-14, 3", days(trip, calendar()))
        assertEquals("read in the viewer's zone", "2027-01-12 … 2027-01-15, 4", days(trip, calendar("Asia/Tokyo")))
        assertEquals("from 9:00 AM", says(trip, "2027-01-12", calendar()))
        assertEquals("All day", says(trip, "2027-01-13", calendar()))
        assertEquals("until 5:00 PM", says(trip, "2027-01-14", calendar()))
        assertEquals("from 11:00 PM", says(trip, "2027-01-12", calendar("Asia/Tokyo")))
        assertEquals("until 7:00 AM", says(trip, "2027-01-15", calendar("Asia/Tokyo")))
    }

    @Test
    fun anEndAtMidnightIsNotOnTheNextDay() {
        val party = item("2027-01-13 01:00:00", "2027-01-13 05:00:00")  // 8 PM to midnight
        assertEquals("2027-01-12 … 2027-01-12, 1", days(party, calendar()))
        assertEquals("8:00 PM – 12:00 AM", says(party, "2027-01-12", calendar()))
        val shift = item("2027-01-13 03:00:00", "2027-01-13 11:00:00")  // 10 PM to 6 AM
        assertEquals("2027-01-12 … 2027-01-13, 2", days(shift, calendar()))
        assertEquals("from 10:00 PM", says(shift, "2027-01-12", calendar()))
        assertEquals("until 6:00 AM", says(shift, "2027-01-13", calendar()))
    }

    @Test
    fun anAllDayItemIsReadInItsOwnZone() {
        val one = item("2027-01-12 05:00:00", "2027-01-13 05:00:00", true, "America/New_York")
        val three = item("2027-01-12 05:00:00", "2027-01-15 05:00:00", true, "America/New_York")
        for (zone in listOf("America/New_York", "America/Los_Angeles", "Asia/Tokyo")) {
            assertEquals(zone, "2027-01-12 … 2027-01-12, 1", days(one, calendar(zone)))
            assertEquals(zone, "2027-01-12 … 2027-01-14, 3", days(three, calendar(zone)))
        }
        assertEquals("All day", says(three, "2027-01-12", calendar()))
        for (zone in listOf(null, "", "Nowhere/Land")) {
            val old = item("2027-01-12 05:00:00", "2027-01-13 05:00:00", true, zone)
            assertEquals("no zone it knows: the viewer's", "2027-01-12 … 2027-01-12, 1", days(old, calendar()))
        }
    }

    @Test
    fun anAllDayItemOverTheChangeOfTheClocks() {
        val spring = item("2027-03-13 05:00:00", "2027-03-16 04:00:00", true, "America/New_York")
        assertEquals("2027-03-13 … 2027-03-15, 3", days(spring, calendar(), "2027-03-15"))
    }

    @Test
    fun onlyTheLoadedWeeks() {
        // January 2027 loads December 25 to February 7.
        val long = item("2026-11-01 04:00:00", "2027-02-09 05:00:00", true, "America/New_York")
        assertEquals("100 days, more than the month holds", "2026-12-25 … 2027-02-07, 45", days(long, calendar()))
        val before = item("2026-12-20 15:00:00", "2026-12-25 15:00:00")
        assertEquals("2026-12-25 … 2026-12-25, 1", days(before, calendar()))
        val after = item("2027-02-07 15:00:00", "2027-02-20 15:00:00")
        assertEquals("2027-02-07 … 2027-02-07, 1", days(after, calendar()))
        assertEquals("none", days(item("2027-02-08 15:00:00", "2027-02-20 15:00:00"), calendar()))
    }

    @Test
    fun anItemThatEndsWhenItStartsOrBefore() {
        for (end in listOf("2027-01-12 05:00:00", "2027-01-10 14:00:00")) {
            assertEquals("2027-01-12 … 2027-01-12, 1", days(item("2027-01-12 05:00:00", end), calendar()))
        }
        // "No end", as some programs write it, is in the year 10000 in Tokyo.
        assertEquals("2027-01-12 … 2027-01-12, 1", days(item("2027-01-12 05:00:00", "9999-12-31 23:59:59"), calendar("Asia/Tokyo")))
    }

    @Test
    fun aDayWithoutAMidnightIsInTheWindowOnce() {
        // In Chile the clocks go forward at midnight on September 5, 2027.
        val days = CalMonthMath.windowDays(CalDisplay.date("2027-09-15 12:00:00")!!, calendar("America/Santiago"))
        assertEquals(44, days.size)
        assertEquals(days.toSortedSet().toList(), days)
        assertEquals("2027-08-25", days.first())
        assertEquals("2027-10-07", days.last())
        assertTrue("2027-09-05" in days)
    }

    // MARK: The form

    private fun entry(fields: String): CalEntryDetail =
        CalEntryDetail.from(JsonValue.parse("""{"entry":{"entry_id":9,$fields}}"""))!!

    @Test
    fun aNewStartTakesTheEndAlong() {
        var days = EntryDays("2027-01-30", "2027-01-30").movedTo("2027-01-31")
        assertEquals(EntryDays("2027-01-31", "2027-01-31"), days)
        days = days.copy(end = "2027-02-02").movedTo("2027-03-13")      // over the change of the clocks
        assertEquals(EntryDays("2027-03-13", "2027-03-15"), days)
        days = days.movedTo("2026-12-30")                               // back, over the end of a year
        assertEquals(EntryDays("2026-12-30", "2027-01-01"), days)
        days = days.copy(end = "2026-12-01").movedTo("2027-01-05")      // an end before the start has no length to keep
        assertEquals(EntryDays("2027-01-05", "2027-01-05"), days)
    }

    @Test
    fun anEntryOpensWithItsOwnDates() {
        val series = entry(""""date":"2027-01-04","end_date":"2027-01-06"""")
        assertEquals("2027-01-06", EntryDays.of(series, null).end)
        assertEquals(
            "one date of a series ends as many days later",
            EntryDays("2027-01-18", "2027-01-20"), EntryDays.of(series, "2027-01-18"),
        )
        for (older in listOf(""""date":"2027-01-04"""", """"date":"2027-01-04","end_date":null""")) {
            assertEquals("a site that does not say", "2027-01-04", EntryDays.of(entry(older), null).end)
        }
    }
}
