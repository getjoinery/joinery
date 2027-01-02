import Foundation

/// The site's address, remembered across starts and sign-outs.
public struct SiteStore {
    static let siteKey = "joinery.site"
    private let defaults: UserDefaults

    public init(defaults: UserDefaults = .standard) { self.defaults = defaults }

    var remembered: SiteAddress? {
        get { defaults.string(forKey: Self.siteKey).flatMap(SiteAddress.init) }
        nonmutating set { defaults.set(newValue?.host, forKey: Self.siteKey) }
    }

    /// For UI tests, which start as on a fresh install.
    public func forget() { remembered = nil }
}

/// Which site the app is on, and the session there. A session never changes its
/// address: another site is another session, and the one before it is retired.
@MainActor
final class SiteSwitcher: ObservableObject {
    /// None until a site is chosen.
    @Published private(set) var session: SessionController?
    /// The site screen is up over a session that is signed out.
    @Published private(set) var choosing = false

    /// The app's own config: its address is the one built into the app.
    let config: JoineryConfig
    private let sites: SiteStore
    private let ask: (SiteAddress) async throws -> SiteAddress
    private let clear: () async -> Void
    private let make: (JoineryConfig) -> SessionController

    convenience init(config: JoineryConfig, keychainService: String) {
        let keychain = KeychainStore(service: keychainService)
        self.init(
            config: config, keychain: keychain, sites: SiteStore(),
            ask: { try await SiteCheck.ask($0, config: config) },
            clear: { await SiteChange.clear(keychain: keychain, deviceKeys: DeviceKeyStore(service: keychainService)) },
            make: { SessionController(config: $0, keychainService: keychainService) }
        )
    }

    init(config: JoineryConfig, keychain: KeychainStore, sites: SiteStore,
         ask: @escaping (SiteAddress) async throws -> SiteAddress,
         clear: @escaping () async -> Void,
         make: @escaping (JoineryConfig) -> SessionController) {
        self.config = config
        self.sites = sites
        self.ask = ask
        self.clear = clear
        self.make = make
        guard config.siteChoice else {
            session = make(config)
            return
        }
        // The stored key names its site. The phone keeps a key when the app is
        // deleted and loses the remembered address, so the key comes first.
        let key = keychain.load(unlabelled: config.builtInURL)
        if let site = key.flatMap({ SiteAddress(url: $0.site) }) ?? sites.remembered {
            sites.remembered = site
            session = make(config.at(site.url))
        }
    }

    /// What the site screen starts with.
    var current: String { sites.remembered?.host ?? "" }

    func showSites() { choosing = true }

    /// Continue on the site screen. What is wrong with the address, or nil.
    /// The order matters: nothing is cleared for an address that does not work,
    /// and the new address is written last, so a stop in between leaves the old
    /// one and the next change clears again.
    func choose(_ typed: String) async -> String? {
        let site: SiteAddress
        do {
            guard let address = SiteAddress(typed) else { throw SiteProblem.notAnAddress }
            site = try await ask(address)
        } catch {
            return error.localizedDescription
        }
        if session == nil || site != sites.remembered {
            session?.retire()
            await clear()
            sites.remembered = site
            session = make(config.at(site.url))
        }
        choosing = false
        return nil
    }
}
