import SwiftUI

/// "Your site": the address of the Joinery site to sign in to. The first screen
/// of an app with `siteChoice`, and where Change and Use Another Site lead.
struct SiteView: View {
    @ObservedObject var sites: SiteSwitcher

    @State private var address: String
    @State private var problem: String?
    @State private var busy = false
    @FocusState private var focused: Bool

    init(sites: SiteSwitcher) {
        self.sites = sites
        _address = State(initialValue: sites.current)
    }

    var body: some View {
        Form {
            Section {
                VStack(spacing: 8) {
                    Text(sites.config.appName)
                        .font(.largeTitle.bold())
                    Text("Type the address of your site")
                        .foregroundStyle(.secondary)
                }
                .frame(maxWidth: .infinity)
                .listRowBackground(Color.clear)
            }
            Section {
                TextField("Site address", text: $address, prompt: Text("joinery.example.com"))
                    .keyboardType(.URL)
                    .textContentType(.URL)
                    .textInputAutocapitalization(.never)
                    .autocorrectionDisabled()
                    .submitLabel(.continue)
                    .focused($focused)
                    .onSubmit { go() }
                    .accessibilityIdentifier("site_address")
            } footer: {
                if let problem {
                    Text(problem)
                        .foregroundStyle(.red)
                        .accessibilityIdentifier("site_error")
                }
            }
            Section {
                Button(action: go) {
                    if busy {
                        ProgressView().frame(maxWidth: .infinity)
                    } else {
                        Text("Continue").frame(maxWidth: .infinity)
                    }
                }
                .disabled(busy || address.isEmpty)
                .accessibilityIdentifier("site_continue")
            }
        }
        // As the sign-in screen: a readable column on a large screen.
        .scrollContentBackground(.hidden)
        .frame(maxWidth: 520)
        .frame(maxWidth: .infinity)
        .background(Color(.systemGroupedBackground))
        .tint(sites.config.accentColor)
    }

    private func go() {
        guard !busy, !address.isEmpty else { return }
        busy = true
        problem = nil
        Task {
            problem = await sites.choose(address)
            busy = false
        }
    }
}

private struct ChangeSiteKey: EnvironmentKey {
    static let defaultValue: (@MainActor () -> Void)? = nil
}

extension EnvironmentValues {
    /// Opens the site screen; nil in an app with one fixed address.
    var changeSite: (@MainActor () -> Void)? {
        get { self[ChangeSiteKey.self] }
        set { self[ChangeSiteKey.self] = newValue }
    }
}

/// The way out of a screen whose site is gone, moved or wants a newer app.
/// Nothing in an app with one fixed address.
struct UseAnotherSite: View {
    @ObservedObject var session: SessionController
    @Environment(\.changeSite) private var changeSite
    @State private var asking = false

    var body: some View {
        if let changeSite {
            Button("Use Another Site") {
                // Nobody is signed in when a sign-in met this screen.
                if session.client.credentials == nil { changeSite() } else { asking = true }
            }
            .accessibilityIdentifier("use_another_site")
            .confirmationDialog("Use another site?", isPresented: $asking, titleVisibility: .visible) {
                Button("Sign Out of This Phone", role: .destructive) {
                    session.signOutHere()
                    changeSite()
                }
                .accessibilityIdentifier("use_another_site_confirm")
            } message: {
                Text(Self.warning(host: session.client.config.baseURL.host ?? "the site"))
            }
        }
    }

    nonisolated static func warning(host: String) -> String {
        "This signs the phone out without telling \(host). The phone stays listed on that site's Security page until you remove it there."
    }
}
