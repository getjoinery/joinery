import Foundation
import WebKit

/// Everything the app's web pages left on the phone: cookies, storage, caches.
/// It goes at every sign-out, whichever screen is up.
@MainActor
enum WebStore {
    /// A seam for unit tests.
    static var remove: () async -> Void = removeAll

    private static var last: Task<Void, Never>?

    static func removeAll() async {
        await WKWebsiteDataStore.default().removeData(ofTypes: WKWebsiteDataStore.allWebsiteDataTypes(),
                                                      modifiedSince: .distantPast)
    }

    @discardableResult
    static func empty() -> Task<Void, Never> {
        let before = last
        let task = Task {
            await before?.value
            await remove()
        }
        last = task
        return task
    }

    /// A new web session starts only after the last clearing is over, or the
    /// clearing would take it too.
    static func settled() async { await last?.value }
}
