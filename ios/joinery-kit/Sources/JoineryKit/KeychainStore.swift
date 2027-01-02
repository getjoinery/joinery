import Foundation
import Security

/// A session key and the site that gave it. The key is sent to that site only.
public struct StoredKey: Equatable, Sendable {
    public let site: URL
    public let credentials: APICredentials

    public init(site: URL, credentials: APICredentials) {
        self.site = site
        self.credentials = credentials
    }

    func belongs(to url: URL) -> Bool { site.siteOrigin == url.siteOrigin }
}

/// Session-key storage. Secrets live only in the Keychain — never
/// UserDefaults or plists (spec security note).
///
/// The site and both halves of the key are one item, written in one call, so
/// there is never a half of it or a key beside another site's address. It is
/// available after the first unlock, so the new-mail check can read it, and it
/// never moves to a new device (session keys are per-device).
public struct KeychainStore: Sendable {
    private let items: ItemBackend

    /// `service` namespaces entries per app; pass the bundle id.
    public init(service: String) {
        items = KeychainBackend(service: service)
    }

    init(items: ItemBackend) {
        self.items = items
    }

    static let account = "joinery.session"
    /// The form without a site: two items.
    static let unlabelledPublic = "joinery.session.public_key"
    static let unlabelledSecret = "joinery.session.secret_key"

    /// The stored key. One in the form without a site belongs to `builtIn`, the
    /// address built into the app, and is written down as such. That form is
    /// read only when there is no item of the other.
    public func load(unlabelled builtIn: URL) -> StoredKey? {
        let (status, data) = items.copy(account: Self.account, context: nil)
        if status == errSecSuccess { return data.flatMap(Self.decode) }
        guard status == errSecItemNotFound,
              let publicKey = text(Self.unlabelledPublic), let secretKey = text(Self.unlabelledSecret) else { return nil }
        let key = StoredKey(site: builtIn, credentials: APICredentials(publicKey: publicKey, secretKey: secretKey))
        save(key)
        return key
    }

    /// False when the phone did not take it: nothing is stored then.
    @discardableResult
    public func save(_ key: StoredKey) -> Bool {
        let item = JSONValue.object([
            (key: "site", value: .string(key.site.absoluteString)),
            (key: "public_key", value: .string(key.credentials.publicKey)),
            (key: "secret_key", value: .string(key.credentials.secretKey)),
        ])
        guard items.put(account: Self.account, data: item.encodedData()) == errSecSuccess else { return false }
        deleteUnlabelled()
        return true
    }

    public func deleteCredentials() {
        // The old form first: it would count again once the other is gone.
        deleteUnlabelled()
        items.delete(account: Self.account)
    }

    private func deleteUnlabelled() {
        items.delete(account: Self.unlabelledPublic)
        items.delete(account: Self.unlabelledSecret)
    }

    private func text(_ account: String) -> String? {
        items.copy(account: account, context: nil).1.flatMap { String(data: $0, encoding: .utf8) }
    }

    private static func decode(_ data: Data) -> StoredKey? {
        guard let item = try? JSONValue.parse(data), let site = item["site"]?.stringValue.flatMap(URL.init(string:)),
              let publicKey = item["public_key"]?.stringValue, let secretKey = item["secret_key"]?.stringValue else { return nil }
        return StoredKey(site: site, credentials: APICredentials(publicKey: publicKey, secretKey: secretKey))
    }
}
