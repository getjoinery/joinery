import Foundation

/// What the phone lets go of at sign-out, and when it changes to another site
/// (docs/mobile_apps.md § The site a member app opens).
///
/// Members and mailboxes are numbered from 1 on every site, so a note about
/// "mailbox 5" would be taken for the new site's. A change therefore clears
/// everything but `staying`: a stored note added later needs no line here, as
/// long as its name starts with `joinery.`.
///
/// A module says what else is its own, once, when it registers its screens, so
/// it is cleared whether or not its screen was opened since the app started.
@MainActor
public enum SiteChange {
    private static var signOut: [String: () -> Void] = [:]
    private static var change: [String: () -> Void] = [:]

    /// Runs at every sign-out, and before a change.
    public static func atSignOut(_ module: String, _ clear: @escaping () -> Void) { signOut[module] = clear }

    /// Runs only when the app changes to another site.
    public static func atChange(_ module: String, _ clear: @escaping () -> Void) { change[module] = clear }

    static func signedOut() { signOut.values.forEach { $0() } }

    /// The remembered address, which is written after the clearing, and how
    /// soon the mail key locks, a choice about the phone.
    static let staying: Set<String> = [SiteStore.siteKey, HeldKeys.idleMinutesKey]

    /// Done when everything is gone: only then is the new address written.
    static func clear(keychain: KeychainStore, deviceKeys: DeviceKeyStore,
                      defaults: UserDefaults = .standard) async {
        keychain.deleteCredentials()
        // The phone's own key too: kept, two sites could tell it is one phone.
        deviceKeys.forgetDeviceKey()
        signedOut()
        change.values.forEach { $0() }
        for name in defaults.dictionaryRepresentation().keys
        where name.hasPrefix("joinery.") && !staying.contains(name) {
            defaults.removeObject(forKey: name)
        }
        OpenedFiles.removeAll()
        HTTPCookieStorage.shared.removeCookies(since: .distantPast)
        URLCache.shared.removeAllCachedResponses()
        await WebStore.empty().value
    }
}
