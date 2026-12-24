import SwiftUI

/// The person owes a password change, terms or a second factor (403
/// `AccountHold`): the rest of the API refuses them until it is settled, so the
/// app shows only the website page that settles it, signed in through the
/// web-session bridge, and a Sign Out button.
///
/// Every page load asks `auth/session` whether the hold is over: settling may
/// leave the person on the same page (a second factor set up on
/// /profile/security reloads it). No hold enters the app; a settled password
/// change revoked the key, so the app returns to sign-in (docs/api.md
/// § auth/session).
struct AccountHoldView: View {
    @ObservedObject var session: SessionController
    let owed: String
    let settle: String
    let message: String

    @State private var web: WebSessionCoordinator?

    var body: some View {
        NavigationStack {
            VStack(alignment: .leading, spacing: 0) {
                Text(message)
                    .padding()
                    .accessibilityIdentifier("account_hold_message")
                if let web {
                    WebScreen(title: Self.title(owed), target: settle, client: session.client, web: web) {
                        Task { await session.checkHold() }
                    }
                    // A different page to settle is a different web view.
                    .id(settle)
                }
            }
            .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .topLeading)
            .toolbar {
                ToolbarItem(placement: .topBarTrailing) {
                    Button("Sign Out") { Task { await session.logout() } }
                        .accessibilityIdentifier("account_hold_sign_out")
                }
            }
        }
        .task {
            guard web == nil else { return }
            let coordinator = WebSessionCoordinator(client: session.client)
            web = coordinator
            session.onSignOut = { Task { await coordinator.reset() } }
        }
    }

    /// The screen's title for what is owed (`data.owed`).
    nonisolated static func title(_ owed: String) -> String {
        switch owed {
        case "terms": return "Terms"
        case "password_change": return "New Password"
        case "second_factor": return "Security"
        default: return "Your Account"
        }
    }
}
