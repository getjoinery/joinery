import UIKit

/// Addresses that leave the app: a web page, a mail or a phone number. Any
/// other scheme would hand another app what the page or the mail's sender wrote.
public enum OutsideLinks {
    private static let schemes: Set<String> = ["http", "https", "mailto", "tel"]

    public static func allowed(_ url: URL) -> Bool {
        schemes.contains(url.scheme?.lowercased() ?? "")
    }

    /// Open `url` outside the app; one with another scheme does nothing.
    @MainActor
    public static func open(_ url: URL) {
        if allowed(url) { UIApplication.shared.open(url) }
    }
}
