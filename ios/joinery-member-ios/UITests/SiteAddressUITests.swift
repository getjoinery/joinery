import XCTest

/// Gate: a fresh install asks for the person's own site, says what is wrong
/// with an address, signs in there, and can leave it again. Every other suite
/// names its site (JOINERY_BASE_URL) and never meets these screens.
final class SiteAddressUITests: XCTestCase {

    override func setUp() {
        continueAfterFailure = false
    }

    private func launchWithoutASite(reset: Bool, version: String? = nil) -> XCUIApplication {
        let app = XCUIApplication()
        if reset { app.launchArguments += ["--reset-auth"] }
        if let version { app.launchEnvironment["JOINERY_CLIENT_VERSION"] = version }
        app.launch()
        return app
    }

    private func type(_ address: String, in app: XCUIApplication) {
        let field = app.textFields["site_address"]
        app.expect(field, "the site screen")
        field.tapForKeyboard()
        let there = field.value as? String ?? ""
        if !there.isEmpty && there != field.placeholderValue {
            field.press(forDuration: 1.2)
            let all = app.menuItems["Select All"]
            if all.waitForExistence(timeout: 3) { all.tap() }
            field.typeText(XCUIKeyboardKey.delete.rawValue)
        }
        field.typeText(address)
        app.buttons["site_continue"].tap()
    }

    func testAWrongAddressTheRightOneAndChange() {
        let host = URL(string: TestEnv.require("JOINERY_BASE_URL"))?.host ?? ""
        let app = launchWithoutASite(reset: true)

        type("joinery", in: app)
        app.expect(app.staticTexts["site_error"], "why it was refused")
        XCTAssertEqual(app.staticTexts["site_error"].label, "That is not a web address. Type it like joinery.example.com.")

        type("example.com", in: app)
        let none = app.staticTexts["There is no Joinery site at example.com."]
        app.expect(none, timeout: 25, "no Joinery site there")
        XCTAssertFalse(app.textFields["login_email"].exists)

        type("https://\(host)/login", in: app)
        app.expect(app.staticTexts["login_site"], timeout: 25, "the sign-in screen")
        XCTAssertEqual(app.staticTexts["login_site"].label, "Signing in to \(host)")

        app.buttons["login_change_site"].tap()
        app.expect(app.textFields["site_address"], "the site screen again")
        XCTAssertEqual(app.textFields["site_address"].value as? String, host, "with the address that is set")
        app.buttons["site_continue"].tap()
        app.signIn(email: TestEnv.email, password: TestEnv.password)
        app.expectSignedIn()

        // The address and the sign-in outlast the app.
        app.terminate()
        var again = launchWithoutASite(reset: false)
        again.expectSignedIn()

        // A site that wants a newer app is not the end: this phone can leave.
        again.terminate()
        guard let old = TestEnv.optional("JOINERY_TOO_OLD_VERSION"), !old.isEmpty else { return }
        again = launchWithoutASite(reset: false, version: old)
        again.expect(again.staticTexts["upgrade_title"], timeout: 25, "the update screen")
        again.buttons["use_another_site"].firstMatch.tap()
        let confirm = again.buttons["use_another_site_confirm"].firstMatch
        again.expect(confirm, "what signing out here means")
        confirm.tap()
        again.expect(again.textFields["site_address"], "the site screen after leaving")
        again.terminate()
        again = launchWithoutASite(reset: false)
        again.expect(again.staticTexts["login_site"], "signed out, at the remembered address")
    }

    /// A stored sign-in whose site does not answer with a menu: Try Again alone
    /// would hold the person there at every start.
    func testAMenuThatDoesNotLoadCanBeLeft() {
        let host = URL(string: TestEnv.require("JOINERY_BASE_URL"))?.host ?? ""
        let app = launchWithoutASite(reset: true)
        type(host, in: app)
        app.expect(app.textFields["login_email"], timeout: 25, "the sign-in screen")
        app.signIn(email: TestEnv.email, password: TestEnv.password)
        app.expectSignedIn()
        app.terminate()

        app.launchArguments = []
        app.launchEnvironment["JOINERY_TEST_NO_ANSWER"] = "app/navigation"
        app.launch()
        app.expect(app.buttons["nav_retry"], timeout: 25, "the menu that did not load")
        app.buttons["use_another_site"].firstMatch.tap()
        let confirm = app.buttons["use_another_site_confirm"].firstMatch
        app.expect(confirm, "what signing out here means")
        confirm.tap()
        app.expect(app.textFields["site_address"], "the site screen")
    }
}
