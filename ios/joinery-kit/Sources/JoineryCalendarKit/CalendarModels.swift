import Foundation
import JoineryKit

/// One item on the personal calendar — the `calendar_feed` wire shape. Most
/// items are projections (events, bookings); native personal entries also
/// carry edit coordinates (entryID, occurrenceDate) so the editor can open
/// without parsing web URLs.
public struct CalItem: Identifiable, Equatable, Sendable {
    public let start: String        // UTC "yyyy-MM-dd HH:mm:ss"
    public let end: String
    public let allDay: Bool
    public let title: String
    public let url: String?
    public let colorHex: String
    public let type: String         // event | booking | external | personal
    public let sourceKey: String
    public let blocksAvailability: Bool
    public let status: String       // confirmed | tentative | cancelled
    public let entryID: Int?
    public let occurrenceDate: String?  // "yyyy-MM-dd", virtual occurrences only
    public let timezone: String?    // IANA zone an all-day item's days are in
    /// Encrypted, and the vault is locked: the title is a stand-in.
    public let locked: Bool

    public var id: String { sourceKey }

    public var isCancelled: Bool { status == "cancelled" }
    public var isTentative: Bool { status == "tentative" }
    /// The word shown beside an item that is not simply on; nil when it is.
    public var statusWord: String? { isCancelled ? "Cancelled" : isTentative ? "Tentative" : nil }

    /// Native entries are the ones this module can edit in place, unless locked:
    /// the vault is unlocked on the web page (`webTarget`).
    public var isEditableEntry: Bool { entryID != nil && !locked }
    /// The web page a row opens: a locked entry's own form, or what the feed names.
    public var webTarget: String? {
        guard locked, let entryID else { return url }
        if let occurrenceDate { return "/profile/calendar/entry/\(entryID)/occurrence/\(occurrenceDate)" }
        return "/profile/calendar/entry/\(entryID)"
    }
    public var isRecurringOccurrence: Bool { occurrenceDate != nil }

    init?(json: JSONValue) {
        guard let start = json["start"]?.stringValue, !start.isEmpty else { return nil }
        self.start = start
        end = json["end"]?.stringValue ?? start
        allDay = json["all_day"]?.boolValue ?? false
        title = json["title"]?.stringValue ?? ""
        url = json["url"]?.stringValue
        colorHex = json["color"]?.stringValue ?? "#6b7280"
        type = json["type"]?.stringValue ?? "personal"
        sourceKey = json["source_key"]?.stringValue ?? "\(start)-\(json["title"]?.stringValue ?? "")"
        blocksAvailability = json["blocks_availability"]?.boolValue ?? true
        status = json["status"]?.stringValue ?? "confirmed"
        entryID = json["entry_id"]?.intValue
        occurrenceDate = json["occurrence_date"]?.stringValue
        timezone = json["timezone"]?.stringValue
        locked = json["locked"]?.boolValue ?? false
    }
}

/// One row of the member's list: a calendar of their own, or another source
/// (events, bookings, boards) that can put something on the calendar.
public struct CalListRow: Identifiable, Equatable, Sendable {
    public enum Which: Equatable, Sendable {
        case calendar(Int)
        case source(String)
    }
    public let which: Which
    public let name: String
    public let colorHex: String
    public let isDefault: Bool
    public var hidden: Bool

    public var id: String {
        switch which {
        case .calendar(let id): return String(id)
        case .source(let key): return key
        }
    }
}

/// The `calendar_list` payload, and every list change's answer. A member always
/// has a calendar; a site on a version without the list answers with an error.
public struct CalList: Equatable, Sendable {
    public var rows: [CalListRow]

    public init?(data: JSONValue?) {
        rows = (data?["calendars"]?.arrayValue ?? []).compactMap { json in
            json["id"]?.intValue.map { Self.row(.calendar($0), json) }
        }
        guard !rows.isEmpty else { return nil }
        rows += (data?["sources"]?.arrayValue ?? []).compactMap { json in
            json["key"]?.stringValue.map { Self.row(.source($0), json) }
        }
    }

    private static func row(_ which: CalListRow.Which, _ json: JSONValue) -> CalListRow {
        CalListRow(which: which, name: json["name"]?.stringValue ?? "", colorHex: json["hex"]?.stringValue ?? "#6b7280",
                   isDefault: json["is_default"]?.boolValue ?? false, hidden: json["hidden"]?.boolValue ?? false)
    }

    /// The same list with one row shown or hidden.
    func with(_ which: CalListRow.Which, hidden: Bool) -> CalList {
        var copy = self
        for i in copy.rows.indices where copy.rows[i].which == which { copy.rows[i].hidden = hidden }
        return copy
    }

    /// The member's own calendars, the choices of an entry.
    public var calendars: [(id: Int, name: String, isDefault: Bool)] {
        rows.compactMap { row in
            if case .calendar(let id) = row.which { return (id, row.name, row.isDefault) }
            return nil
        }
    }

    /// The calendar an entry's form shows: the one picked, else the one the
    /// entry is on, else (a new entry, `entry` nil) the default. nil: the form
    /// has no such field, because there is nothing to choose or the list does
    /// not have the entry's calendar yet.
    public func shown(picked: Int?, for entry: CalEntryDetail?) -> Int? {
        let calendars = self.calendars
        guard calendars.count > 1 else { return nil }
        if let picked, calendars.contains(where: { $0.id == picked }) { return picked }
        guard let entry else { return calendars.first(where: \.isDefault)?.id }
        return calendars.first { $0.id == entry.calendarID }?.id
    }

    /// The calendar a save names: for a new entry the one shown, for an old one
    /// only another than it is on. nil: the site decides (the default, no change).
    public func sent(picked: Int?, for entry: CalEntryDetail?) -> Int? {
        let shown = shown(picked: picked, for: entry)
        return shown == entry?.calendarID ? nil : shown
    }
}

/// The `calendar_feed` payload.
public struct CalendarFeed: Equatable, Sendable {
    public let items: [CalItem]
    public let timezone: String

    public init?(data: JSONValue?) {
        guard let data else { return nil }
        items = (data["items"]?.arrayValue ?? []).compactMap(CalItem.init(json:))
        timezone = data["timezone"]?.stringValue ?? ""
    }
}

/// Stored recurrence settings on a native entry (`calendar_entry`).
public struct CalRecurrence: Equatable, Sendable {
    public let type: String?        // daily | weekly | monthly | yearly | nil
    public let interval: Int
    public let daysOfWeek: [Int]    // weekly: 0=Sun…6=Sat; monthly by-weekday: single value
    public let weekOfMonth: Int?    // monthly by-weekday: 1-4, -1 = last
    public let endDate: String?     // "yyyy-MM-dd"

    init(json: JSONValue?) {
        type = json?["type"]?.stringValue
        interval = max(1, json?["interval"]?.intValue ?? 1)
        let raw = json?["days_of_week"]?.stringValue ?? ""
        daysOfWeek = raw.split(separator: ",").compactMap { Int($0) }.filter { (0...6).contains($0) }
        weekOfMonth = json?["week_of_month"]?.intValue
        endDate = json?["end_date"]?.stringValue
    }
}

/// The `calendar_entry` payload — one native entry shaped for the editor.
public struct CalEntryDetail: Equatable, Sendable {
    public let entryID: Int
    public let title: String
    public let date: String         // wall-clock "yyyy-MM-dd"
    public let endDate: String      // the day it ends on; from a site that does not say, the start date
    public let startTime: String    // "HH:mm:ss"
    public let endTime: String
    public let timezone: String     // IANA zone the wall-clock values are in
    public let allDay: Bool
    public let blocksAvailability: Bool
    public let isRecurringParent: Bool
    public let recurrenceDescription: String
    public let recurrence: CalRecurrence
    public let calendarID: Int?     // nil from a site without several calendars
    /// Encrypted, and the vault is locked: the content is empty.
    public let locked: Bool

    public init?(data: JSONValue?) {
        guard let entry = data?["entry"], let id = entry["entry_id"]?.intValue else { return nil }
        entryID = id
        title = entry["title"]?.stringValue ?? ""
        date = entry["date"]?.stringValue ?? ""
        endDate = entry["end_date"]?.stringValue ?? date
        startTime = entry["start_time"]?.stringValue ?? ""
        endTime = entry["end_time"]?.stringValue ?? ""
        timezone = entry["timezone"]?.stringValue ?? ""
        allDay = entry["all_day"]?.boolValue ?? false
        blocksAvailability = entry["blocks_availability"]?.boolValue ?? true
        isRecurringParent = entry["is_recurring_parent"]?.boolValue ?? false
        recurrenceDescription = entry["recurrence_description"]?.stringValue ?? ""
        recurrence = CalRecurrence(json: entry["recurrence"])
        calendarID = entry["calendar_id"]?.intValue
        locked = entry["locked"]?.boolValue ?? false
    }
}

/// The two dates of an entry's form, "yyyy-MM-dd".
struct EntryDays: Equatable, Sendable {
    private(set) var start: String
    var end: String

    /// A new entry: on the one day it was opened for.
    init(day: String) {
        start = day
        end = day
    }

    /// An old entry. For one date of a series the site gives the series' first
    /// dates; this one's end is as many days after its start.
    init(_ entry: CalEntryDetail, occurrence: String?) {
        start = entry.date
        end = entry.endDate
        if let occurrence { move(to: occurrence) }
    }

    /// A new start date takes the end date along, so the length stays.
    mutating func move(to day: String) {
        end = CalDisplay.day(day, plus: max(0, CalDisplay.days(from: start, to: end)))
        start = day
    }
}

// MARK: - Date math (pure, unit-tested)

public enum CalDisplay {
    static let dbFormatter: DateFormatter = {
        let f = DateFormatter()
        f.locale = Locale(identifier: "en_US_POSIX")
        f.timeZone = TimeZone(identifier: "UTC")
        f.dateFormat = "yyyy-MM-dd HH:mm:ss"
        return f
    }()

    /// Server times are UTC "yyyy-MM-dd HH:mm:ss(.ffffff)".
    public static func date(_ dbTime: String) -> Date? {
        dbFormatter.date(from: String(dbTime.prefix(19)))
    }

    /// Local day key ("yyyy-MM-dd" in the calendar's zone) for grouping.
    public static func dayKey(_ date: Date, calendar: Calendar) -> String {
        let c = calendar.dateComponents([.year, .month, .day], from: date)
        return String(format: "%04d-%02d-%02d", c.year ?? 0, c.month ?? 0, c.day ?? 0)
    }

    /// The first and last day an item is on: the day it starts and the day of its
    /// last moment, so one that ends at midnight is not on the day after. A timed
    /// item is read in the calendar's zone, an all-day one in its own: January 12
    /// is January 12 wherever the member is.
    public static func span(of item: CalItem, calendar: Calendar) -> (first: String, last: String)? {
        guard let start = date(item.start) else { return nil }
        var own = calendar
        if item.allDay, let name = item.timezone, !name.isEmpty, let zone = TimeZone(identifier: name) {
            own.timeZone = zone
        }
        let first = dayKey(start, calendar: own)
        guard let end = date(item.end) else { return (first, first) }
        // Never before the first: an import can hold an item that ends when it starts.
        return (first, max(first, dayKey(end.addingTimeInterval(-1), calendar: own)))
    }

    /// Those of `days` that an item is on.
    public static func dayKeys(for item: CalItem, in days: [String], calendar: Calendar) -> [String] {
        guard let span = span(of: item, calendar: calendar) else { return [] }
        return days.filter { span.first <= $0 && $0 <= span.last }
    }

    /// How many days `to` is after `from`, both "yyyy-MM-dd".
    static func days(from: String, to: String) -> Int {
        guard let a = date(from + " 00:00:00"), let b = date(to + " 00:00:00") else { return 0 }
        return Int(b.timeIntervalSince(a) / 86400)
    }

    /// The day `count` days after `day`, both "yyyy-MM-dd".
    static func day(_ day: String, plus count: Int) -> String {
        guard let start = date(day + " 00:00:00") else { return day }
        return String(dbFormatter.string(from: start.addingTimeInterval(Double(count) * 86400)).prefix(10))
    }

    /// Agenda ordering: all-day items first, then by start instant.
    public static func agendaSort(_ a: CalItem, _ b: CalItem) -> Bool {
        if a.allDay != b.allDay { return a.allDay }
        if a.start != b.start { return a.start < b.start }
        return a.sourceKey < b.sourceKey
    }

    /// What the agenda of `day` says: "2:00 – 3:30 PM", and for an item over
    /// several days "from 9:00 AM", "All day" and "until 5:00 PM".
    public static func timeLabel(_ item: CalItem, on day: String, calendar: Calendar) -> String {
        if item.allDay { return "All day" }
        guard let start = date(item.start), let end = date(item.end),
              let span = span(of: item, calendar: calendar) else { return "" }
        let f = DateFormatter()
        f.timeZone = calendar.timeZone
        f.dateStyle = .none
        f.timeStyle = .short
        if span.first != span.last {
            if day == span.first { return "from " + f.string(from: start) }
            return day == span.last ? "until " + f.string(from: end) : "All day"
        }
        guard calendar.isDate(start, inSameDayAs: end) else {
            // To midnight: an interval would be written with both its dates.
            return f.string(from: start) + " – " + f.string(from: end)
        }
        let interval = DateIntervalFormatter()
        interval.timeZone = calendar.timeZone
        interval.dateStyle = .none
        interval.timeStyle = .short
        return interval.string(from: start, to: end)
    }
}

public enum CalMonthMath {
    /// The first instant of the month containing `anchor`.
    public static func monthStart(_ anchor: Date, calendar: Calendar) -> Date {
        let comps = calendar.dateComponents([.year, .month], from: anchor)
        return calendar.date(from: comps) ?? anchor
    }

    /// Cells for a month grid honoring the calendar's first weekday:
    /// leading nils, then one Date per day.
    public static func gridDays(for anchor: Date, calendar: Calendar) -> [Date?] {
        let first = monthStart(anchor, calendar: calendar)
        guard let range = calendar.range(of: .day, in: .month, for: first) else { return [] }
        let firstWeekday = calendar.component(.weekday, from: first)
        let leading = (firstWeekday - calendar.firstWeekday + 7) % 7
        var cells: [Date?] = Array(repeating: nil, count: leading)
        for day in range {
            cells.append(calendar.date(byAdding: .day, value: day - 1, to: first))
        }
        return cells
    }

    /// Weekday header symbols in the calendar's display order.
    public static func weekdaySymbols(_ calendar: Calendar) -> [String] {
        let symbols = calendar.veryShortWeekdaySymbols
        let shift = calendar.firstWeekday - 1
        return Array(symbols[shift...] + symbols[..<shift])
    }

    /// What a month view loads: the month padded a week on each side, so
    /// leading/trailing grid cells have data too.
    private static func window(for anchor: Date, calendar: Calendar) -> (start: Date, end: Date) {
        let first = monthStart(anchor, calendar: calendar)
        let nextMonth = calendar.date(byAdding: .month, value: 1, to: first) ?? first
        return (calendar.date(byAdding: .day, value: -7, to: first) ?? first,
                calendar.date(byAdding: .day, value: 7, to: nextMonth) ?? nextMonth)
    }

    /// That window in UTC, as the feed is asked for it.
    public static func fetchWindow(for anchor: Date, calendar: Calendar) -> (start: String, end: String) {
        let window = window(for: anchor, calendar: calendar)
        let f = CalDisplay.dbFormatter
        return (f.string(from: window.start), f.string(from: window.end))
    }

    /// The days of that window.
    public static func windowDays(for anchor: Date, calendar: Calendar) -> [String] {
        let window = window(for: anchor, calendar: calendar)
        var days: [String] = []
        var day = window.start
        while day < window.end {
            days.append(CalDisplay.dayKey(day, calendar: calendar))
            guard let next = calendar.date(byAdding: .day, value: 1, to: day) else { break }
            day = next
        }
        return days
    }
}
