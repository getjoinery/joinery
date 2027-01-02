import SwiftUI

/// The app shell a brand target mounts as its root view. In an app with
/// `siteChoice` it asks for the site first; then it shows the session there.
public struct JoineryAppRoot: View {
    @StateObject private var sites: SiteSwitcher

    public init(config: JoineryConfig, keychainService: String) {
        _sites = StateObject(wrappedValue: SiteSwitcher(config: config, keychainService: keychainService))
    }

    public var body: some View {
        if let session = sites.session, !sites.choosing {
            SessionView(session: session)
                // Another site is another view: its start runs again, and what
                // was typed for the one before goes with it.
                .id(session.client.config.baseURL)
                .environment(\.changeSite, changeSite)
        } else {
            SiteView(sites: sites)
        }
    }

    private var changeSite: (@MainActor () -> Void)? {
        guard sites.config.siteChoice else { return nil }
        return { [sites] in sites.showSites() }
    }
}

/// One session's screen: launch, login, upgrade, a step the person owes, and
/// the signed-in surface — the navigation shell (server-driven tab bar + More).
struct SessionView: View {
    @ObservedObject var session: SessionController

    var body: some View {
        Group {
            switch session.state {
            case .launching:
                ProgressView()
                    .accessibilityIdentifier("root_launching")
            case .loggedOut:
                LoginView(session: session)
            case .upgradeRequired(let message):
                UpgradeRequiredView(session: session, message: message)
            case .held(let owed, let settle, let message):
                AccountHoldView(session: session, owed: owed, settle: settle, message: message)
                    .tint(session.client.config.accentColor)
            case .loggedIn(let user):
                NavigationShell(session: session, user: user)
                    .tint(session.client.config.accentColor)
            }
        }
        .task { await session.bootstrap() }
    }
}
