import SwiftUI
import JoineryKit

/// Private mail is opened by the site, in the unlock its owner gives it in a
/// browser. The app's own sign-in never gets that unlock, so here such mail
/// stays locked: nothing is under way, and waiting does not open it. What the
/// app says about it, and the way to read it.
enum PrivateLocked {
    static let row = "Private message"
    static let rowNote = "Locked"
    static let message = "This message is private and locked. Unlock your mail in the browser to read it."
    static let banner = "Private mail is locked, and this app can\u{2019}t unlock it yet. To read it, open your mail in the browser and unlock it there."
    static let button = "Open in Browser"

    /// The site's own mail page.
    static func page(of site: URL) -> URL? {
        URL(string: "/profile/mailbox/mailbox", relativeTo: site)?.absoluteURL
    }
}

/// Says that the Private mail in view is locked, with the one way to read it.
struct PrivateLockedBanner: View {
    let site: URL

    var body: some View {
        VStack(alignment: .leading, spacing: 8) {
            Label(PrivateLocked.banner, systemImage: "lock.fill")
                .font(.subheadline)
                .accessibilityIdentifier("mail_private_locked")
            Button(PrivateLocked.button) {
                if let page = PrivateLocked.page(of: site) { OutsideLinks.open(page) }
            }
            .buttonStyle(.borderedProminent)
            .accessibilityIdentifier("mail_private_open")
        }
        .padding(.vertical, 6)
    }
}
