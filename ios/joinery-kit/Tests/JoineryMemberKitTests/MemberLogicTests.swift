import XCTest
@testable import JoineryMemberKit
@testable import JoineryKit

/// Pure logic tests: status filtering and the conversation thread's cursor
/// math — no network, no fixtures.
final class MemberLogicTests: XCTestCase {

    // MARK: EventStatusFilter

    func testEventStatusFilterCasesMatchServerVocabulary() {
        // logic/my_events_logic.php derives exactly these five status strings;
        // the filter's raw values must round-trip through the `status` param.
        let expected: Set<String> = ["all", "active", "expired", "canceled", "completed"]
        XCTAssertEqual(Set(EventStatusFilter.allCases.map(\.rawValue)), expected)
    }

    func testEventStatusFilterTitlesAreHumanReadable() {
        for status in EventStatusFilter.allCases {
            XCTAssertFalse(status.title.isEmpty)
        }
    }

    // MARK: ThreadCursorMath

    private func message(_ id: Int) -> ThreadMessage {
        ThreadMessage(messageID: id, senderID: 1, body: "line \(id)", time: "2026-07-01 10:00:00", isMine: true)
    }

    func testOlderCursorIsTheFirstLoadedMessage() {
        XCTAssertEqual(ThreadCursorMath.olderCursor(messages: [message(7), message(8)], hasMore: true), 7)
    }

    func testOlderCursorNilWhenNoMore() {
        XCTAssertNil(ThreadCursorMath.olderCursor(messages: [message(7)], hasMore: false))
    }

    func testOlderCursorNilWhenEmpty() {
        XCTAssertNil(ThreadCursorMath.olderCursor(messages: [], hasMore: true))
    }

    func testOlderPageGoesInFrontEachMessageOnce() {
        let merged = ThreadCursorMath.withOlder([message(5), message(6), message(7)], before: [message(7), message(8)])
        XCTAssertEqual(merged.map(\.messageID), [5, 6, 7, 8])
    }

    // MARK: MemberDisplay

    func testDateLabelHandlesMissingTime() {
        XCTAssertEqual(MemberDisplay.dateLabel(nil), "")
        XCTAssertEqual(MemberDisplay.dateLabel(""), "")
    }

    func testDateParsesTruncatedMicroseconds() {
        // security_overview's created_time carries fractional seconds
        // ("2026-07-07 15:50:57.791146"); the display helpers must still parse.
        let date = MemberDisplay.date("2026-07-07 15:50:57.791146")
        XCTAssertNotNil(date)
    }
}
