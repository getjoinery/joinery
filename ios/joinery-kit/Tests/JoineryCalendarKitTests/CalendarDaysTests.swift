import XCTest
@testable import JoineryCalendarKit
@testable import JoineryKit

/// Entries over several days: which days of a month an item is on, what each of
/// them says, and the two dates of the form. CalendarDaysTest.kt has the same cases.
final class CalendarDaysTests: XCTestCase {

    private func calendar(_ zone: String = "America/New_York") -> Calendar {
        var calendar = Calendar(identifier: .gregorian)
        calendar.timeZone = TimeZone(identifier: zone)!
        calendar.firstWeekday = 1
        return calendar
    }

    private func item(_ start: String, _ end: String, allDay: Bool = false, zone: String? = nil) throws -> CalItem {
        let more = zone.map { #","timezone":"\#($0)""# } ?? ""
        return try XCTUnwrap(CalItem(json: JSONValue.parse(Data(
            #"{"start":"\#(start)","end":"\#(end)","title":"T","all_day":\#(allDay)\#(more)}"#.utf8))))
    }

    /// The days of a month's window an item is on, as "first … last, count".
    private func days(_ item: CalItem, _ calendar: Calendar, month: String = "2027-01-15") -> String {
        let window = CalMonthMath.windowDays(for: CalDisplay.date(month + " 12:00:00")!, calendar: calendar)
        let keys = CalDisplay.dayKeys(for: item, in: window, calendar: calendar)
        return keys.isEmpty ? "none" : "\(keys.first!) … \(keys.last!), \(keys.count)"
    }

    private func says(_ item: CalItem, _ day: String, _ calendar: Calendar) -> String {
        CalDisplay.timeLabel(item, on: day, calendar: calendar).replacingOccurrences(of: "\u{202F}", with: " ")
            .replacingOccurrences(of: "\u{2009}", with: " ")
    }

    // MARK: Which days

    func testATimedItemIsOnEachOfItsDays() throws {
        let trip = try item("2027-01-12 14:00:00", "2027-01-14 22:00:00", zone: "America/New_York")  // 9 AM to 5 PM there
        XCTAssertEqual(days(trip, calendar()), "2027-01-12 … 2027-01-14, 3")
        XCTAssertEqual(days(trip, calendar("Asia/Tokyo")), "2027-01-12 … 2027-01-15, 4", "read in the viewer's zone")
        XCTAssertEqual(says(trip, "2027-01-12", calendar()), "from 9:00 AM")
        XCTAssertEqual(says(trip, "2027-01-13", calendar()), "All day")
        XCTAssertEqual(says(trip, "2027-01-14", calendar()), "until 5:00 PM")
        XCTAssertEqual(says(trip, "2027-01-12", calendar("Asia/Tokyo")), "from 11:00 PM")
        XCTAssertEqual(says(trip, "2027-01-15", calendar("Asia/Tokyo")), "until 7:00 AM")
    }

    func testAnEndAtMidnightIsNotOnTheNextDay() throws {
        let party = try item("2027-01-13 01:00:00", "2027-01-13 05:00:00")  // 8 PM to midnight
        XCTAssertEqual(days(party, calendar()), "2027-01-12 … 2027-01-12, 1")
        XCTAssertEqual(says(party, "2027-01-12", calendar()), "8:00 PM – 12:00 AM")
        let shift = try item("2027-01-13 03:00:00", "2027-01-13 11:00:00")  // 10 PM to 6 AM
        XCTAssertEqual(days(shift, calendar()), "2027-01-12 … 2027-01-13, 2")
        XCTAssertEqual(says(shift, "2027-01-12", calendar()), "from 10:00 PM")
        XCTAssertEqual(says(shift, "2027-01-13", calendar()), "until 6:00 AM")
    }

    func testAnAllDayItemIsReadInItsOwnZone() throws {
        let one = try item("2027-01-12 05:00:00", "2027-01-13 05:00:00", allDay: true, zone: "America/New_York")
        let three = try item("2027-01-12 05:00:00", "2027-01-15 05:00:00", allDay: true, zone: "America/New_York")
        for zone in ["America/New_York", "America/Los_Angeles", "Asia/Tokyo"] {
            XCTAssertEqual(days(one, calendar(zone)), "2027-01-12 … 2027-01-12, 1", zone)
            XCTAssertEqual(days(three, calendar(zone)), "2027-01-12 … 2027-01-14, 3", zone)
        }
        XCTAssertEqual(says(three, "2027-01-12", calendar()), "All day")
        for zone in [nil, "", "Nowhere/Land"] {
            let old = try item("2027-01-12 05:00:00", "2027-01-13 05:00:00", allDay: true, zone: zone)
            XCTAssertEqual(days(old, calendar()), "2027-01-12 … 2027-01-12, 1", "no zone it knows: the viewer's")
        }
    }

    func testAnAllDayItemOverTheChangeOfTheClocks() throws {
        let spring = try item("2027-03-13 05:00:00", "2027-03-16 04:00:00", allDay: true, zone: "America/New_York")
        XCTAssertEqual(days(spring, calendar(), month: "2027-03-15"), "2027-03-13 … 2027-03-15, 3")
    }

    func testOnlyTheLoadedWeeks() throws {
        // January 2027 loads December 25 to February 7.
        let long = try item("2026-11-01 04:00:00", "2027-02-09 05:00:00", allDay: true, zone: "America/New_York")
        XCTAssertEqual(days(long, calendar()), "2026-12-25 … 2027-02-07, 45", "100 days, more than the month holds")
        let before = try item("2026-12-20 15:00:00", "2026-12-25 15:00:00")
        XCTAssertEqual(days(before, calendar()), "2026-12-25 … 2026-12-25, 1")
        let after = try item("2027-02-07 15:00:00", "2027-02-20 15:00:00")
        XCTAssertEqual(days(after, calendar()), "2027-02-07 … 2027-02-07, 1")
        XCTAssertEqual(days(try item("2027-02-08 15:00:00", "2027-02-20 15:00:00"), calendar()), "none")
    }

    func testAnItemThatEndsWhenItStartsOrBefore() throws {
        for end in ["2027-01-12 05:00:00", "2027-01-10 14:00:00"] {
            XCTAssertEqual(days(try item("2027-01-12 05:00:00", end), calendar()), "2027-01-12 … 2027-01-12, 1")
        }
        // "No end", as some programs write it, is in the year 10000 in Tokyo.
        XCTAssertEqual(days(try item("2027-01-12 05:00:00", "9999-12-31 23:59:59"), calendar("Asia/Tokyo")), "2027-01-12 … 2027-01-12, 1")
    }

    func testADayWithoutAMidnightIsInTheWindowOnce() {
        // In Chile the clocks go forward at midnight on September 5, 2027.
        let days = CalMonthMath.windowDays(for: CalDisplay.date("2027-09-15 12:00:00")!, calendar: calendar("America/Santiago"))
        XCTAssertEqual(days.count, 44)
        XCTAssertEqual(days, Array(Set(days)).sorted())
        XCTAssertEqual(days.first, "2027-08-25")
        XCTAssertEqual(days.last, "2027-10-07")
        XCTAssertTrue(days.contains("2027-09-05"))
    }

    // MARK: The form

    private func entry(_ fields: String) throws -> CalEntryDetail {
        try XCTUnwrap(CalEntryDetail(data: JSONValue.parse(Data(#"{"entry":{"entry_id":9,\#(fields)}}"#.utf8))))
    }

    func testANewStartTakesTheEndAlong() {
        var days = EntryDays(day: "2027-01-30")
        days.move(to: "2027-01-31")
        XCTAssertEqual([days.start, days.end], ["2027-01-31", "2027-01-31"])
        days.end = "2027-02-02"
        days.move(to: "2027-03-13")     // over the change of the clocks
        XCTAssertEqual([days.start, days.end], ["2027-03-13", "2027-03-15"])
        days.move(to: "2026-12-30")     // back, over the end of a year
        XCTAssertEqual([days.start, days.end], ["2026-12-30", "2027-01-01"])
        days.end = "2026-12-01"
        days.move(to: "2027-01-05")     // an end before the start has no length to keep
        XCTAssertEqual([days.start, days.end], ["2027-01-05", "2027-01-05"])
    }

    func testAnEntryOpensWithItsOwnDates() throws {
        let series = try entry(#""date":"2027-01-04","end_date":"2027-01-06""#)
        XCTAssertEqual(EntryDays(series, occurrence: nil).end, "2027-01-06")
        let third = EntryDays(series, occurrence: "2027-01-18")
        XCTAssertEqual([third.start, third.end], ["2027-01-18", "2027-01-20"], "one date of a series ends as many days later")
        for older in [#""date":"2027-01-04""#, #""date":"2027-01-04","end_date":null"#] {
            XCTAssertEqual(EntryDays(try entry(older), occurrence: nil).end, "2027-01-04", "a site that does not say")
        }
    }
}
