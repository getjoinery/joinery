import XCTest
@testable import JoineryCalendarKit
@testable import JoineryKit

/// The member's list of calendars: reading it, which calendar an entry's form
/// shows and a save names, and the checkboxes; and the month the store holds.
/// The site is a stand-in that keeps its own list.
@MainActor
final class CalendarListTests: XCTestCase {

    final class Site: URLProtocol {
        nonisolated(unsafe) static var hidden: Set<String> = []
        nonisolated(unsafe) static var refuse: Set<String> = []
        nonisolated(unsafe) static var hasList = true
        nonisolated(unsafe) static var items = ""
        nonisolated(unsafe) static var slowList = 0.0
        nonisolated(unsafe) static var calls: [(action: String, body: JSONValue)] = []
        nonisolated(unsafe) static var changesAtOnce = 0
        nonisolated(unsafe) static var mostAtOnce = 0
        static let turn = NSLock()

        static func reset() {
            hidden = []; refuse = []; hasList = true; items = ""; slowList = 0; calls = []; changesAtOnce = 0; mostAtOnce = 0
        }
        static func count(_ action: String) -> Int { turn.withLock { calls.filter { $0.action == action }.count } }

        static func list() -> String {
            let calendars = [(1, "Mine", true), (2, "Work", false)].map {
                ##"{"id":\##($0.0),"name":"\##($0.1)","hex":"#2563eb","hidden":\##(hidden.contains(String($0.0))),"is_default":\##($0.2)}"##
            }.joined(separator: ",")
            return ##"{"data":{"calendars":[\##(calendars)],"sources":[{"key":"boards","name":"Boards","hex":"#0f766e","hidden":\##(hidden.contains("boards"))}]}}"##
        }

        private static func change(_ body: JSONValue) -> (Int, String) {
            changesAtOnce -= 1
            let id = body["calendar_id"]?.stringValue ?? body["source"]?.stringValue ?? ""
            if refuse.contains(id) { return (422, #"{"errortype":"ActionError","error":"Calendar not found."}"#) }
            if body["hidden"]?.boolValue == true { hidden.insert(id) } else { hidden.remove(id) }
            return (200, list())
        }

        override class func canInit(with request: URLRequest) -> Bool { true }
        override class func canonicalRequest(for request: URLRequest) -> URLRequest { request }
        override func stopLoading() {}
        override func startLoading() {
            let action = request.url!.lastPathComponent
            let body = (try? JSONValue.parse(Self.data(of: request))) ?? .null
            // A list is read when it is asked for, a change is made after its wait.
            let isChange = action == "calendar_save" || action == "calendar_source_save"
            let (read, wait): ((Int, String), Double) = Self.turn.withLock {
                Self.calls.append((action, body))
                if isChange {
                    Self.changesAtOnce += 1
                    Self.mostAtOnce = max(Self.mostAtOnce, Self.changesAtOnce)
                    return ((0, ""), 0.1)
                }
                switch action {
                case "calendar_list":
                    return Self.hasList ? ((200, Self.list()), Self.slowList)
                        : ((404, #"{"errortype":"ActionError","error":"Unknown action."}"#), 0)
                case "calendar_entry_save":
                    return ((200, #"{"data":{"entry_id":9}}"#), 0)
                default:
                    return ((200, #"{"data":{"items":[\#(Self.items)],"timezone":"UTC"}}"#), 0)
                }
            }
            DispatchQueue.global().asyncAfter(deadline: .now() + wait) { [self] in
                let (status, text) = isChange ? Self.turn.withLock { Self.change(body) } : read
                let response = HTTPURLResponse(url: request.url!, statusCode: status, httpVersion: nil,
                                               headerFields: ["Content-Type": "application/json"])!
                client?.urlProtocol(self, didReceive: response, cacheStoragePolicy: .notAllowed)
                client?.urlProtocol(self, didLoad: Data(text.utf8))
                client?.urlProtocolDidFinishLoading(self)
            }
        }

        private static func data(of request: URLRequest) -> Data {
            guard let stream = request.httpBodyStream else { return request.httpBody ?? Data() }
            stream.open()
            defer { stream.close() }
            var data = Data()
            var buffer = [UInt8](repeating: 0, count: 4096)
            while true {
                let n = stream.read(&buffer, maxLength: buffer.count)
                if n <= 0 { return data }
                data.append(buffer, count: n)
            }
        }
    }

    private func store() -> CalendarStore {
        Site.reset()
        let cfg = URLSessionConfiguration.ephemeral
        cfg.protocolClasses = [Site.self]
        return CalendarStore(api: CalendarAPI(client: APIClient(
            config: JoineryConfig(baseURL: URL(string: "https://example.invalid")!, clientApp: "t", clientVersion: "0", appName: "T"),
            urlSession: URLSession(configuration: cfg))))
    }

    private func hidden(_ store: CalendarStore) -> [String] { (store.list?.rows ?? []).filter(\.hidden).map(\.id) }

    private func entry(on calendar: String, more: String = "") throws -> CalEntryDetail {
        try XCTUnwrap(CalEntryDetail(data: JSONValue.parse(Data(#"{"entry":{"entry_id":9\#(calendar)\#(more)}}"#.utf8))))
    }

    // MARK: Reading

    func testListFixtureParses() throws {
        let url = try XCTUnwrap(Bundle.module.url(forResource: "calendar_list.json", withExtension: nil, subdirectory: "Fixtures"))
        let list = try XCTUnwrap(CalList(data: JSONValue.parse(Data(contentsOf: url))["data"]))
        XCTAssertEqual(list.rows.map(\.name), ["My Calendar", "Work", "Boards", "Bookings", "Events"])
        XCTAssertEqual(list.rows.map(\.hidden), [false, true, false, false, false])
        XCTAssertEqual(list.rows[1], CalListRow(which: .calendar(317), name: "Work", colorHex: "#0369a1", isDefault: false, hidden: true))
        XCTAssertEqual(list.rows[2].which, .source("boards"))
        XCTAssertEqual(list.calendars.map(\.isDefault), [true, false])
        XCTAssertNil(CalList(data: .object([])))
    }

    func testALockedEntryOpensItsWebForm() throws {
        func item(_ more: String) throws -> CalItem {
            try XCTUnwrap(CalItem(json: JSONValue.parse(Data(#"{"start":"2027-01-12 15:00:00","title":"T","entry_id":60,"url":"/x"\#(more)}"#.utf8))))
        }
        let open = try item("")
        XCTAssertTrue(open.isEditableEntry)
        XCTAssertEqual(open.webTarget, "/x")
        let locked = try item(#","locked":true"#)
        XCTAssertFalse(locked.isEditableEntry)
        XCTAssertEqual(locked.webTarget, "/profile/calendar/entry/60")
        XCTAssertEqual(try item(#","locked":true,"occurrence_date":"2027-01-12""#).webTarget, "/profile/calendar/entry/60/occurrence/2027-01-12")
        XCTAssertTrue(try entry(on: "", more: #","locked":true"#).locked)
    }

    // MARK: The calendar of an entry

    func testTheFormShowsAndSendsTheRightCalendar() throws {
        Site.reset()
        let list = try XCTUnwrap(CalList(data: JSONValue.parse(Data(Site.list().utf8))["data"]))
        XCTAssertEqual(list.shown(picked: nil, for: nil), 1, "a new entry starts on the default")
        XCTAssertEqual(list.sent(picked: nil, for: nil), 1)
        XCTAssertEqual(list.sent(picked: 2, for: nil), 2)
        XCTAssertEqual(list.sent(picked: 7, for: nil), 1, "one deleted meanwhile is no choice")

        let onWork = try entry(on: #","calendar_id":2"#)
        XCTAssertEqual(list.shown(picked: nil, for: onWork), 2)
        XCTAssertNil(list.sent(picked: nil, for: onWork), "an entry nobody moved is not moved")
        XCTAssertNil(list.sent(picked: 2, for: onWork))
        XCTAssertEqual(list.sent(picked: 1, for: onWork), 1)

        let onNewer = try entry(on: #","calendar_id":3"#)
        XCTAssertNil(list.shown(picked: nil, for: onNewer), "a list older than the entry's calendar shows no field")
        XCTAssertNil(list.sent(picked: nil, for: onNewer))

        var one = list
        one.rows.remove(at: 1)
        XCTAssertNil(one.shown(picked: nil, for: nil), "nothing to choose, no field")
        XCTAssertNil(one.sent(picked: nil, for: nil))
    }

    func testASaveNamesTheCalendarOnlyWhenAsked() async throws {
        let api = store().api
        for calendar in [2, nil] {
            try await api.save(entryID: nil, occurrenceDate: nil, scope: nil, date: "2027-01-12", endDate: "2027-01-14", title: "T", allDay: true,
                               startTime: nil, endTime: nil, blocks: true, timezone: "UTC", recurrence: nil, calendarID: calendar)
        }
        XCTAssertEqual(Site.calls.map { $0.body["calendar_id"]?.intValue }, [2, nil])
        XCTAssertEqual(Site.calls.map { $0.body["end_date"]?.stringValue }, ["2027-01-14", "2027-01-14"])
    }

    // MARK: The month

    func testAnItemIsOnEveryDayOfTheMonthItLastsThrough() async throws {
        let store = store()
        Site.items = #"{"start":"2001-01-01 00:00:00","end":"2099-01-01 00:00:00","title":"Long","all_day":true}"#
        await store.initialLoad()
        let month = CalMonthMath.gridDays(for: store.displayedMonth, calendar: store.calendar).compactMap { $0 }
        XCTAssertGreaterThan(month.count, 27)
        XCTAssertEqual(month.filter { store.items(on: $0).map(\.title) == ["Long"] }.count, month.count)
    }

    // MARK: The checkboxes

    func testACheckboxHidesAndReadsTheCalendarAgain() async throws {
        let store = store()
        await store.initialLoad()
        XCTAssertEqual(hidden(store), [])
        let feeds = Site.count("calendar_feed")
        await store.setHidden(true, .source("boards"))
        XCTAssertEqual(hidden(store), ["boards"])
        XCTAssertEqual(Site.hidden, ["boards"])
        XCTAssertEqual(Site.count("calendar_feed"), feeds + 1)
        await store.setHidden(false, .source("boards"))
        XCTAssertEqual(hidden(store), [])
    }

    func testChangesGoOutOneAtATime() async throws {
        let store = store()
        await store.initialLoad()
        let feeds = Site.count("calendar_feed")
        async let first: Void = store.setHidden(true, .calendar(1))
        async let second: Void = store.setHidden(true, .calendar(2))
        async let third: Void = store.setHidden(true, .source("boards"))
        _ = await (first, second, third)
        XCTAssertEqual(Site.mostAtOnce, 1)
        XCTAssertEqual(hidden(store), ["1", "2", "boards"])
        XCTAssertEqual(Site.count("calendar_feed"), feeds + 1, "the calendar is read once, after the last")
    }

    func testARefusedChangePutsTheTickBackAndSaysWhy() async throws {
        let store = store()
        await store.initialLoad()
        Site.refuse = ["2"]
        async let kept: Void = store.setHidden(true, .calendar(1))
        async let refused: Void = store.setHidden(true, .calendar(2))
        _ = await (kept, refused)
        XCTAssertEqual(hidden(store), ["1"])
        XCTAssertEqual(store.listError, "Calendar not found.")
        await store.loadList()
        XCTAssertNil(store.listError)
    }

    func testAListReadOvertakenByAChangeIsNotDrawn() async throws {
        let store = store()
        await store.initialLoad()
        Site.slowList = 0.5
        async let read: Void = store.loadList()
        while Site.count("calendar_list") < 2 { try await Task.sleep(for: .milliseconds(10)) }
        await store.setHidden(true, .calendar(2))
        await read
        XCTAssertEqual(hidden(store), ["2"])
    }

    func testAListReadDuringAChangeDoesNotPutTheTickBack() async throws {
        let store = store()
        await store.initialLoad()
        Site.slowList = 0.3
        async let change: Void = store.setHidden(true, .calendar(2))
        while Site.count("calendar_save") < 1 { try await Task.sleep(for: .milliseconds(5)) }
        await store.loadList()
        await change
        XCTAssertEqual(hidden(store), ["2"])
    }

    func testASiteWithoutTheListStillShowsTheCalendar() async throws {
        let store = store()
        Site.hasList = false
        await store.initialLoad()
        XCTAssertNil(store.list)
        guard case .loaded = store.phase else { return XCTFail("the calendar did not load") }
    }
}
