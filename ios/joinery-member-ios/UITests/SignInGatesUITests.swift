import XCTest

/// Gate: a member whose authenticator app is asked at every sign-in, and who
/// owes a new password. The app asks for the code in place, then shows only
/// the page that settles what is owed, and returns to sign-in once the new
/// password has ended the session (signin_gates_fixture.php makes the member).
final class SignInGatesUITests: XCTestCase {

    override func setUp() {
        continueAfterFailure = false
    }

    func testCodeThenOwedPassword() {
        let app = XCUIApplication()
        app.launchJoinery()
        app.signIn(email: TestEnv.email, password: TestEnv.password)

        // The code is asked on the same screen, the email and password kept.
        let code = app.textFields["login_code"]
        app.expect(code, timeout: 20, "code box")
        XCTAssertFalse(app.buttons["login_submit"].isEnabled, "nothing to send without a code")
        shot("code box")

        // Another account may owe no code: a changed email takes the box away.
        let email = app.textFields["login_email"]
        email.tap()
        email.typeText("x")
        XCTAssertTrue(code.waitForNonExistence(timeout: 5), "the code box stayed for another email")
        email.typeText(XCUIKeyboardKey.delete.rawValue)
        app.buttons["login_submit"].tap()
        app.expect(code, timeout: 20, "code box, asked again")

        code.tap()
        code.typeText("000000")
        app.buttons["login_submit"].tap()
        let refused = app.staticTexts["login_error"]
        app.expect(refused, "what was wrong with the code")
        expectation(for: NSPredicate(format: "label CONTAINS 'did not match'"), evaluatedWith: refused)
        waitForExpectations(timeout: 15)
        app.expect(code, "code box after a wrong code")

        code.tap()
        code.typeText(TestEnv.require("JOINERY_TEST_CODE"))
        app.buttons["login_submit"].tap()

        // What is owed comes first: no tab bar, the settling page and a way out.
        app.expect(app.staticTexts["account_hold_message"], timeout: 25, "what is owed")
        app.dismissSavePasswordPrompt()
        app.expect(app.buttons["account_hold_sign_out"], "Sign Out")
        XCTAssertFalse(app.tabBars.buttons["More"].exists)
        let page = app.webViews.firstMatch
        let fields = page.secureTextFields
        app.expect(fields.element(boundBy: 0), timeout: 25, "new password field")
        shot("owed password")
        let new = "Gate_\(UUID().uuidString.prefix(12))"
        app.dismissCookieConsent()
        for i in 0..<2 {
            // A page still settling can lose the first tap.
            let field = fields.element(boundBy: i)
            for _ in 0..<3 {
                field.tap()
                let focused = NSPredicate(format: "hasKeyboardFocus == true")
                if XCTWaiter.wait(for: [expectation(for: focused, evaluatedWith: field)], timeout: 4) == .completed { break }
            }
            field.typeText(new)
        }
        // Return sends the form; the keyboard covers its button.
        app.typeText("\n")

        // The change ended every session of the account, this one too.
        app.expect(app.textFields["login_email"], timeout: 30, "sign-in after the change")
    }

    private func shot(_ name: String) {
        let a = XCTAttachment(screenshot: XCUIScreen.main.screenshot())
        a.name = name
        a.lifetime = .keepAlways
        add(a)
    }
}
