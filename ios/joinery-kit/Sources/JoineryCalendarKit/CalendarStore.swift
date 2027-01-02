import Foundation
import JoineryKit

/// State for the calendar screen: one month window of aggregated items,
/// grouped by local day, plus the selected day and the member's list of
/// calendars. All writes go through CalendarAPI and reload the window — the server (shared with the web
/// calendar) is the single source of truth.
@MainActor
public final class CalendarStore: ObservableObject {
    public enum Phase {
        case loading
        case loaded
        case failed(String)
    }

    @Published public private(set) var phase: Phase = .loading
    @Published public private(set) var itemsByDay: [String: [CalItem]] = [:]
    @Published public private(set) var displayedMonth: Date
    @Published public var selectedDate: Date
    /// The member's calendars and what else can be on theirs; nil until the
    /// site has answered, and always from a site without several calendars.
    @Published public private(set) var list: CalList?
    /// Why the last change to the list was refused.
    @Published public private(set) var listError: String?

    public let api: CalendarAPI
    public let calendar: Calendar
    /// Ignores stale in-flight loads after the month changes.
    private var loadGeneration = 0
    /// Ignores a list read that a change has overtaken.
    private var listGeneration = 0
    /// The list as the site last answered it, without changes on their way.
    private var siteList: CalList?
    private var changesUnderWay = 0
    private var lastChange: Task<Void, Never>?

    public init(api: CalendarAPI, calendar: Calendar = .current, today: Date = Date()) {
        self.api = api
        self.calendar = calendar
        self.displayedMonth = CalMonthMath.monthStart(today, calendar: calendar)
        self.selectedDate = calendar.startOfDay(for: today)
    }

    public var monthTitle: String {
        let f = DateFormatter()
        f.calendar = calendar
        f.setLocalizedDateFormatFromTemplate("MMMM yyyy")
        return f.string(from: displayedMonth)
    }

    public func items(on day: Date) -> [CalItem] {
        (itemsByDay[CalDisplay.dayKey(day, calendar: calendar)] ?? []).sorted(by: CalDisplay.agendaSort)
    }

    public func hasItems(on day: Date) -> Bool {
        !(itemsByDay[CalDisplay.dayKey(day, calendar: calendar)] ?? []).isEmpty
    }

    /// Up to `limit` dot colors for a day cell.
    public func dotColors(on day: Date, limit: Int = 3) -> [String] {
        items(on: day).prefix(limit).map(\.colorHex)
    }

    public func initialLoad() async {
        phase = .loading
        await reload()
    }

    /// Re-fetch the current month window and the list (pull-to-refresh, after
    /// saves, back from a web page).
    public func reload() async {
        async let list: Void = loadList()
        await loadWindow()
        await list
    }

    /// Re-read the list. When it cannot be read, the one shown stays.
    public func loadList() async {
        guard changesUnderWay == 0 else { return }
        listError = nil
        listGeneration += 1
        let generation = listGeneration
        guard let answer = try? await api.list(), generation == listGeneration else { return }
        siteList = answer
        list = answer
    }

    /// Show or hide one row. The tick moves at once. Changes go to the site one
    /// at a time; after the last, the list is what the site says it is and the
    /// calendar is read again.
    public func setHidden(_ hidden: Bool, _ which: CalListRow.Which) async {
        listGeneration += 1
        changesUnderWay += 1
        list = list?.with(which, hidden: hidden)
        listError = nil
        let before = lastChange
        let change = Task {
            await before?.value
            do {
                siteList = try await api.setHidden(hidden, which)
            } catch {
                listError = (error as? JoineryAPIError)?.displayMessage ?? error.localizedDescription
            }
        }
        lastChange = change
        await change.value
        changesUnderWay -= 1
        guard changesUnderWay == 0 else { return }
        list = siteList
        await loadWindow()
    }

    public func show(month: Date) async {
        let anchor = CalMonthMath.monthStart(month, calendar: calendar)
        guard anchor != displayedMonth else { return }
        displayedMonth = anchor
        // Keep a selection inside the visible month.
        if !calendar.isDate(selectedDate, equalTo: anchor, toGranularity: .month) {
            selectedDate = anchor
        }
        await loadWindow()
    }

    public func shiftMonth(by delta: Int) async {
        guard let next = calendar.date(byAdding: .month, value: delta, to: displayedMonth) else { return }
        await show(month: next)
    }

    public func goToToday() async {
        let today = calendar.startOfDay(for: Date())
        selectedDate = today
        await show(month: today)
        if case .loaded = phase { return }
        await loadWindow()
    }

    private func loadWindow() async {
        loadGeneration += 1
        let generation = loadGeneration
        let window = CalMonthMath.fetchWindow(for: displayedMonth, calendar: calendar)
        do {
            let feed = try await api.feed(startUTC: window.start, endUTC: window.end)
            guard generation == loadGeneration else { return }
            let days = CalMonthMath.windowDays(for: displayedMonth, calendar: calendar)
            var grouped: [String: [CalItem]] = [:]
            for item in feed.items {
                for key in CalDisplay.dayKeys(for: item, in: days, calendar: calendar) {
                    grouped[key, default: []].append(item)
                }
            }
            itemsByDay = grouped
            phase = .loaded
        } catch {
            guard generation == loadGeneration else { return }
            if case .loaded = phase { return }
            phase = .failed((error as? JoineryAPIError)?.displayMessage ?? error.localizedDescription)
        }
    }
}
