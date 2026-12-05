import XCTest

/// Gate: the deliberately-web member surfaces render inside the app through
/// the bridged webview, reached from their native entry points — Change Plan
/// from the native subscriptions screen, Notifications from the native
/// profile dashboard — chrome-less and with no login prompt.
final class WebviewUITests: XCTestCase {

    override func setUp() {
        continueAfterFailure = false
    }

    private func signedInApp() -> XCUIApplication {
        let app = XCUIApplication()
        app.launchJoinery()
        app.signIn(email: TestEnv.email, password: TestEnv.password)
        app.expectSignedIn()
        return app
    }

    func testChangePlanLoadsFromNativeSubscriptions() {
        let app = signedInApp()
        app.openDashboardLink("profile_tile_subscriptions", "Subscriptions tile")
        app.expect(app.navigationBars["Subscriptions"].firstMatch, timeout: 20, "native subscriptions screen")

        app.buttons["subscriptions_change_plan"].firstMatch.tap()

        // The page the site names for changing plan renders in the bridged
        // webview, no login page: the plans page while the site shows it,
        // else the change-tier page.
        let webView = app.webViews.firstMatch
        let heading = webView.staticTexts.matching(NSPredicate(
            format: "label IN %@", ["Our Pricing Plans", "Plans", "Choose Your Membership Level"])).firstMatch
        app.expect(heading, timeout: 30, "plans or change-tier page heading in webview")
    }

    func testNotificationsLoadFromProfileDashboard() {
        let app = signedInApp()
        app.openDashboardLink("profile_notifications", "Notifications row on dashboard")

        // The notifications page renders in the bridged webview and the app
        // stays foreground (same-origin content never hands off to Safari).
        let webView = app.webViews.firstMatch
        app.expect(webView.staticTexts["Notifications"].firstMatch, timeout: 30,
                   "notifications page heading in webview")
        XCTAssertEqual(app.state, .runningForeground)
    }
}
