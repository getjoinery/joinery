import SwiftUI

/// App-level auth state machine: one instance per app, owned by the root
/// view. Holds the session key (Keychain-backed), the signed-in user summary,
/// and the global upgrade gate.
@MainActor
public final class SessionController: ObservableObject {
    public enum State: Equatable {
        /// Checking the Keychain / refreshing on launch.
        case launching
        case loggedOut
        case loggedIn(UserSummary)
        /// Blocking 426 upgrade screen; `message` is the server's text.
        case upgradeRequired(message: String)
        /// The person owes a password change, terms or a second factor (403
        /// `AccountHold`): the app shows `settle`, the website page that
        /// settles it, and nothing else until `checkHold()` finds it settled.
        case held(owed: String, settle: String, message: String)
    }

    @Published public private(set) var state: State = .launching

    /// Runs on every sign-out path (user action or 401 invalidation) —
    /// the navigation shell hooks this to drop the bridged webview session
    /// (cookies) along with the API key.
    public var onSignOut: (() -> Void)?

    public let client: APIClient
    private let keychain: KeychainStore
    /// The device's own keys and the client-custody secrets handed to it
    /// (specs/fortress_mobile_apps.md § R3), and the ones held in memory now.
    public let deviceKeys: DeviceKeyStore
    public let heldKeys: HeldKeys
    private var signOutHooks: [() -> Void] = []

    public init(config: JoineryConfig, keychainService: String) {
        self.client = APIClient(config: config)
        self.keychain = KeychainStore(service: keychainService)
        self.deviceKeys = DeviceKeyStore(service: keychainService)
        self.heldKeys = HeldKeys()
        wireClient()
        // What a closed app left behind: no sheet can be open yet.
        OpenedFiles.removeAll()
    }

    /// Test seam: inject a prepared client/keychain.
    public init(client: APIClient, keychain: KeychainStore,
                deviceKeys: DeviceKeyStore = DeviceKeyStore(service: "test", protection: .plain),
                heldKeys: HeldKeys? = nil) {
        self.client = client
        self.keychain = keychain
        self.deviceKeys = deviceKeys
        self.heldKeys = heldKeys ?? HeldKeys(observeApp: false)
        wireClient()
    }

    /// Runs on every sign-out path — user action or a 401 — after the held
    /// keys are dropped. Modules register what they keep per account (a mail
    /// secret, a search key, a polling schedule) so it goes with the account.
    public func addSignOutHook(_ hook: @escaping () -> Void) {
        signOutHooks.append(hook)
    }

    private func wireClient() {
        client.upgradeRequiredHandler = { [weak self] message in
            Task { @MainActor in
                self?.state = .upgradeRequired(message: message)
            }
        }
        client.sessionInvalidatedHandler = { [weak self] in
            Task { @MainActor in
                // A 401 mid-session: the key was revoked on the Security page,
                // which is how a phone is unlinked (D1).
                self?.signOutLocally(revoked: true)
            }
        }
        client.accountHoldHandler = { [weak self] owed, settle, message in
            Task { @MainActor in
                guard let self, self.client.credentials != nil else { return }
                self.state = .held(owed: owed, settle: settle, message: message)
            }
        }
    }

    // MARK: Lifecycle

    /// Call once at launch: restores the Keychain credentials and validates
    /// them with `auth/session`.
    public func bootstrap() async {
        guard let stored = keychain.loadCredentials() else {
            state = .loggedOut
            return
        }
        client.setCredentials(stored)
        do {
            let envelope = try await client.request("GET", "/api/v1/auth/session")
            if let user = UserSummary(json: envelope["data"]) {
                enterUnlessHeld(envelope, user: user)
            } else {
                // Not the site's answer (a portal's JSON): keep the session.
                state = .loggedIn(UserSummary.offlinePlaceholder)
                Task { await self.refreshUser() }
            }
        } catch {
            if case .upgradeRequired(let message) = error as? JoineryAPIError {
                state = .upgradeRequired(message: message)
            } else if Self.signsOut(on: error) {
                // Key revoked while we were gone.
                signOutLocally(revoked: true)
            } else {
                // Offline, a captive portal's page (not a Joinery envelope), a
                // server error: none of them says the key is bad. The session
                // stays; enter with a placeholder and retry (R9).
                state = .loggedIn(UserSummary.offlinePlaceholder)
                Task { await self.refreshUser() }
            }
        }
    }

    /// Only the site's own authentication error signs a stored session out.
    nonisolated static func signsOut(on error: Error) -> Bool {
        if case .authentication = error as? JoineryAPIError { return true }
        return false
    }

    /// `auth/login`: mints a session key, stores it, enters the app. An
    /// account that proves a second factor at every sign-in is refused with
    /// `JoineryAPIError.secondFactor` until `totpCode` (an authenticator or
    /// backup code) rides along.
    public func login(email: String, password: String, deviceLabel: String, totpCode: String? = nil) async throws {
        var fields: [(key: String, value: JSONValue)] = [
            (key: "email", value: .string(email)),
            (key: "password", value: .string(password)),
            (key: "device_label", value: .string(deviceLabel)),
        ]
        let code = (totpCode ?? "").trimmingCharacters(in: .whitespacesAndNewlines)
        if !code.isEmpty { fields.append((key: "totp_code", value: .string(code))) }
        let envelope = try await client.request(
            "POST", "/api/v1/auth/login",
            body: .object(fields), authenticated: false
        )
        guard let result = LoginResult(data: envelope["data"]) else {
            throw JoineryAPIError.malformedResponse
        }
        client.setCredentials(result.credentials)
        keychain.saveCredentials(result.credentials)
        // A held person's key still answers auth/session, which says what is owed.
        await refreshUser(fallback: result.user)
    }

    /// Ask the server whether a hold is over: `auth/session` carries `hold`
    /// (null, or what is owed and the page that settles it). Settled terms
    /// enter the app; a settled password change revoked this key, so the call
    /// answers 401 and the client's handler signs the app out to sign in again.
    public func checkHold() async {
        await refreshUser()
    }

    /// Enter the app, or the hold screen when `auth/session` says one is owed.
    private func enterUnlessHeld(_ envelope: JSONValue, user: UserSummary) {
        let hold = envelope["data"]?["hold"]
        let settle = hold?["settle"]?.stringValue ?? ""
        guard !settle.isEmpty else {
            state = .loggedIn(user)
            return
        }
        let owed = hold?["owed"]?.stringValue ?? ""
        state = .held(owed: owed, settle: settle, message: Self.holdMessage(owed))
    }

    /// What the hold screen says for what is owed (`auth/session` `hold.owed`).
    nonisolated static func holdMessage(_ owed: String) -> String {
        switch owed {
        case "terms": return "Please accept the terms to continue."
        case "password_change": return "Please choose a new password to continue."
        case "second_factor": return "Please set up a second sign-in step (an authenticator app or a passkey) to continue."
        default: return "Please finish this step on the website to continue."
        }
    }

    /// `auth/logout` (revokes the key server-side), then clears local state.
    /// Local sign-out proceeds even if the revoke call fails — the user asked
    /// to leave, and a dead key is inert server-side anyway.
    public func logout() async {
        _ = try? await client.request("POST", "/api/v1/auth/logout", body: .object([]))
        signOutLocally()
    }

    /// Re-fetch the user summary (e.g. after account_edit changes the name).
    /// `fallback` is entered with when the fetch fails (sign-in already handed
    /// one over).
    public func refreshUser(fallback: UserSummary? = nil) async {
        guard client.credentials != nil else { return }
        do {
            let envelope = try await client.request("GET", "/api/v1/auth/session")
            // Signed out while the answer was on its way: it changes nothing.
            guard client.credentials != nil else { return }
            if let user = UserSummary(json: envelope["data"]) ?? fallback {
                enterUnlessHeld(envelope, user: user)
            }
        } catch {
            // A refused key has signed the app out, and an app too old shows
            // the upgrade screen: neither enters.
            if case .upgradeRequired = error as? JoineryAPIError { return }
            if let fallback, !Self.signsOut(on: error) { state = .loggedIn(fallback) }
        }
    }

    private func signOutLocally(revoked: Bool = false) {
        client.setCredentials(nil)
        keychain.deleteCredentials()
        // Signing out wipes the held secrets and the stored ones; the device
        // key stays, so the next enrollment approves the same public key —
        // unless the session was revoked, which unlinks the phone: then the
        // device key goes too.
        heldKeys.dropAll()
        deviceKeys.forgetSecrets()
        if revoked { deviceKeys.forgetDeviceKey() }
        OpenedFiles.removeAll()
        signOutHooks.forEach { $0() }
        onSignOut?()
        state = .loggedOut
    }
}

extension UserSummary {
    /// Shown when the app launches offline with stored credentials.
    static var offlinePlaceholder: UserSummary {
        UserSummary(json: .object([
            (key: "user_id", value: .number(0)),
            (key: "display_name", value: .string("")),
        ]))!
    }
}
