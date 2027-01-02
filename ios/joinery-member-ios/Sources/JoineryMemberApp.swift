import SwiftUI
import JoineryKit
import JoineryMailKit
import JoineryCalendarKit
import JoineryAIChatKit
import JoineryMemberKit

/// The Joinery member app: pure brand shell. All behavior lives in
/// JoineryKit and its layered modules; this target supplies configuration
/// and module registration only.
@main
struct JoineryMemberApp: App {
    private static let keychainService = "com.getjoinery.member"

    init() {
        // Native modules register their navigation screens; the server's
        // routing table lights them up (screen "mailbox" → JoineryMailKit,
        // screen "calendar" → JoineryCalendarKit, screen "ai_chat" →
        // JoineryAIChatKit, screen "profile"/"orders"/"subscriptions"/
        // "events"/"conversations"/"security" → JoineryMemberKit).
        JoineryMail.registerScreens()
        JoineryCalendar.registerScreens()
        JoineryAIChat.registerScreens()
        JoineryMember.registerScreens()
        // New-mail notifications by polling: the task must be registered
        // before launch finishes (specs/fortress_mobile_apps.md § R15).
        MailPolling.registerBackgroundTask(config: Self.config, keychainService: Self.keychainService)
        #if DEBUG
        if ProcessInfo.processInfo.arguments.contains("--poll-on-foreground") {
            MailPolling.enableForegroundChecksForTesting()
        }

        // Deterministic UI-test startup: wipe stored credentials so every
        // test run begins signed out.
        if ProcessInfo.processInfo.arguments.contains("--reset-auth") {
            KeychainStore(service: Self.keychainService).deleteCredentials()
            SiteStore().forget()
            // And any mail key a previous run's account left on the phone.
            DeviceKeyStore(service: Self.keychainService, protection: .plain).forgetVaultSecret(scope: "mail")
        }
        #endif
    }

    var body: some Scene {
        WindowGroup {
            JoineryAppRoot(config: Self.config, keychainService: Self.keychainService)
        }
    }

    static var config: JoineryConfig {
        var given: String?
        var version = Bundle.main.infoDictionary?["CFBundleShortVersionString"] as? String ?? "0.1.0"
        // UI tests may point the app at a different deployment or masquerade
        // as a different build number; a released app knows no such names.
        #if DEBUG
        let env = ProcessInfo.processInfo.environment
        given = env["JOINERY_BASE_URL"]
        version = env["JOINERY_CLIENT_VERSION"] ?? version
        #endif
        return JoineryConfig(
            // The address this app had before it asked for one: a key stored
            // then belongs to it.
            baseURL: URL(string: given ?? "https://dev.getjoinery.com")!,
            clientApp: "joinery-member-ios",
            clientVersion: version,
            appName: "Joinery",
            appStoreURL: nil,
            registrationEnabled: false,
            accentColor: Color(red: 0.16, green: 0.42, blue: 0.75),
            // People sign in to their own site; a test names one and skips the question.
            siteChoice: given == nil
        )
    }
}
