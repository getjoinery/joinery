import XCTest

/// Gate: the Calendar tab renders the NATIVE calendar (JoineryCalendarKit;
/// the entry's navigation destination is `{type: "native", screen:
/// "calendar"}`), month navigation works, and a personal entry round-trips —
/// created in the editor, visible in the agenda, then deleted. A second one is
/// made on another calendar, which is then unchecked in the list and checked
/// again. An entry over three days is on each of them and is moved a week. The
/// runner passes unique titles, that calendar and that entry
/// (phone_calendar_fixtures.php) via the environment and verifies the rows
/// server-side afterwards.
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

    /// From the 10th of this month, 9:00 AM, until the 12th, 5:00 PM.
    func testEntryOverThreeDaysMovesWhole() throws {
        let title = TestEnv.require("JOINERY_CAL_TRIP_TITLE")

        let app = XCUIApplication()
        app.launchJoinery()
        app.signIn(email: TestEnv.email, password: TestEnv.password)
        app.expectSignedIn()
        app.tabBars.buttons["Calendar"].tap()
        app.expect(app.staticTexts["cal_month_title"].firstMatch, timeout: 20, "native month title")

        let row = app.buttons.containing(NSPredicate(format: "label CONTAINS %@", title)).firstMatch
        for (day, time) in [("10", "from 9:00"), ("11", "All day"), ("12", "until 5:00")] {
            app.staticTexts[day].firstMatch.tap()
            app.expect(row, timeout: 10, "the entry on the \(day)th")
            XCTAssertTrue(row.label.contains(time), "the \(day)th says '\(time)', not '\(row.label)'")
        }
        app.staticTexts["13"].firstMatch.tap()
        XCTAssertTrue(row.waitForNonExistence(timeout: 5), "the entry is over on the 13th")

        // A new start date, a week later, takes the end date along.
        app.staticTexts["11"].firstMatch.tap()
        row.tap()
        let start = app.datePickers["cal_entry_date"].firstMatch
        app.expect(start, timeout: 15, "start date of the entry")
        XCTAssertTrue(app.datePickers["cal_entry_end_date"].firstMatch.exists, "end date of the entry")
        start.tap()
        let month = DateFormatter()
        month.locale = Locale(identifier: "en_US_POSIX")
        month.dateFormat = "MMMM"
        let day = app.buttons.matching(NSPredicate(format: "label ENDSWITH %@", month.string(from: Date()) + " 17")).firstMatch
        app.expect(day, timeout: 10, "the 17th in the date picker")
        day.tap()
        // The open date picker lies over the form: a tap beside it closes it.
        app.coordinate(withNormalizedOffset: CGVector(dx: 0.5, dy: 0.97)).tap()
        app.buttons["cal_entry_save"].tap()
        XCTAssertTrue(app.buttons["cal_entry_save"].waitForNonExistence(timeout: 20), "the entry is saved")

        XCTAssertTrue(row.waitForNonExistence(timeout: 20), "the entry has left the 11th")
        app.staticTexts["19"].firstMatch.tap()
        app.expect(row, timeout: 10, "the entry on the 19th")
        XCTAssertTrue(row.label.contains("until 5:00"), "the 19th is the last day: '\(row.label)'")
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
