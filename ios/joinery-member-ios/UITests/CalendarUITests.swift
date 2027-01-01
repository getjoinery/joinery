import XCTest

/// Gate: the Calendar tab renders the NATIVE calendar (JoineryCalendarKit;
/// the entry's navigation destination is `{type: "native", screen:
/// "calendar"}`), month navigation works, and a personal entry round-trips —
/// created in the editor, visible in the agenda, then deleted. A second one is
/// made on another calendar, which is then unchecked in the list and checked
/// again. The runner passes unique titles and that calendar
/// (phone_calendar_fixtures.php) via the environment and verifies the
/// soft-deleted rows server-side afterwards.
final class CalendarUITests: XCTestCase {

    override func setUp() {
        continueAfterFailure = false
    }

    private func monthTitle(offset: Int) -> String {
        let formatter = DateFormatter()
        formatter.locale = Locale(identifier: "en_US_POSIX")
        formatter.dateFormat = "MMMM yyyy"
        let date = Calendar.current.date(byAdding: .month, value: offset, to: Date())!
        return formatter.string(from: date)
    }

    func testNativeCalendarEntryCrud() throws {
        let title = TestEnv.require("JOINERY_CAL_TITLE")

        let app = XCUIApplication()
        app.launchJoinery()
        app.signIn(email: TestEnv.email, password: TestEnv.password)
        app.expectSignedIn()
        app.tabBars.buttons["Calendar"].tap()

        // Native proof: the month grid renders (no webview involved).
        let monthLabel = app.staticTexts["cal_month_title"].firstMatch
        app.expect(monthLabel, timeout: 20, "native month title")
        XCTAssertFalse(app.webViews.firstMatch.exists, "the Calendar tab must be native, not a webview")
        XCTAssertEqual(monthLabel.label, monthTitle(offset: 0))

        // Month navigation round-trip.
        app.buttons["cal_next_month"].tap()
        app.expect(app.staticTexts[monthTitle(offset: 1)].firstMatch, timeout: 10, "next month title")
        app.buttons["cal_today"].tap()
        app.expect(app.staticTexts[monthTitle(offset: 0)].firstMatch, timeout: 10, "back to current month")

        // Create an all-day entry for today via the native editor.
        app.buttons["cal_add"].tap()
        let titleField = app.textFields["cal_entry_title"].firstMatch
        app.expect(titleField, timeout: 10, "entry editor title field")
        titleField.tap()
        titleField.typeText(title)
        app.buttons["cal_entry_save"].tap()

        // The agenda shows the new entry after the reload.
        let row = app.staticTexts[title].firstMatch
        app.expect(row, timeout: 20, "created entry in the agenda")

        // Open it again and delete it (standalone → plain confirm).
        row.tap()
        let deleteButton = app.buttons["cal_entry_delete"].firstMatch
        app.expect(deleteButton, timeout: 15, "delete button in the editor")
        deleteButton.tap()
        let confirm = app.alerts.firstMatch.buttons["Delete"]
        app.expect(confirm, timeout: 10, "delete confirmation")
        confirm.tap()

        // The entry leaves the agenda.
        let gone = XCTNSPredicateExpectation(
            predicate: NSPredicate(format: "exists == false"), object: row)
        XCTAssertEqual(XCTWaiter.wait(for: [gone], timeout: 20), .completed,
                       "deleted entry should leave the agenda")
    }

    func testEntryOnAnotherCalendarAndItsCheckbox() throws {
        let title = TestEnv.require("JOINERY_CAL_OTHER_TITLE")
        let calendar = TestEnv.require("JOINERY_CAL_NAME")
        let rowID = "cal_list_row_" + TestEnv.require("JOINERY_CAL_ID")

        let app = XCUIApplication()
        app.launchJoinery()
        app.signIn(email: TestEnv.email, password: TestEnv.password)
        app.expectSignedIn()
        app.tabBars.buttons["Calendar"].tap()
        app.expect(app.buttons["cal_list"].firstMatch, timeout: 20, "the button to the list of calendars")

        // A new entry starts on the default calendar; pick the other one.
        app.buttons["cal_add"].tap()
        let titleField = app.textFields["cal_entry_title"].firstMatch
        app.expect(titleField, timeout: 10, "entry editor title field")
        titleField.tap()
        titleField.typeText(title + "\n")
        let field = app.buttons["cal_entry_calendar"].firstMatch
        app.expect(field, timeout: 10, "calendar field")
        XCTAssertTrue(field.shows("My Calendar"), "a new entry starts on the default, not \(field.label)")
        field.tap()
        let choice = app.buttons[calendar].firstMatch
        app.expect(choice, timeout: 5, "the other calendar as a choice")
        choice.tap()
        XCTAssertTrue(field.shows(calendar), "the field shows the calendar picked, not \(field.label)")
        app.buttons["cal_entry_save"].tap()
        let entry = app.staticTexts[title].firstMatch
        app.expect(entry, timeout: 20, "created entry in the agenda")

        tapCheckbox(app, rowID, wasShown: true)
        XCTAssertTrue(entry.waitForNonExistence(timeout: 20), "an unchecked calendar's entry leaves the agenda")
        tapCheckbox(app, rowID, wasShown: false)
        app.expect(entry, timeout: 20, "a checked calendar's entry in the agenda")

        // The editor shows the calendar it is on. Delete it.
        entry.tap()
        app.expect(field, timeout: 15, "calendar field of the entry")
        XCTAssertTrue(field.shows(calendar), "the entry is on the calendar picked, not \(field.label)")
        app.buttons["cal_entry_delete"].firstMatch.tap()
        let confirm = app.alerts.firstMatch.buttons["Delete"]
        app.expect(confirm, timeout: 10, "delete confirmation")
        confirm.tap()
        XCTAssertTrue(entry.waitForNonExistence(timeout: 20), "deleted entry should leave the agenda")
    }

    /// Opens the list, taps the calendar's checkbox and closes the list.
    private func tapCheckbox(_ app: XCUIApplication, _ rowID: String, wasShown: Bool) {
        app.buttons["cal_list"].firstMatch.tap()
        let row = app.buttons[rowID].firstMatch
        app.expect(row, timeout: 10, "the calendar in the list")
        XCTAssertEqual(row.isSelected, wasShown)
        row.tap()
        XCTAssertEqual(row.isSelected, !wasShown, "the tick moves at once")
        app.buttons["cal_list_done"].tap()
        XCTAssertTrue(row.waitForNonExistence(timeout: 10), "the list closes")
    }
}

private extension XCUIElement {
    /// A form's picker carries its choice in its label or its value.
    func shows(_ choice: String) -> Bool {
        label.contains(choice) || (value as? String ?? "").contains(choice)
    }
}
