import XCTest
import WebKit
@testable import JoineryKit

/// Signing in to one's own site: the address, whether a Joinery site answers
/// there, which site a stored key belongs to, and what a change to another site
/// leaves on the phone (docs/mobile_apps.md § The site a member app opens).
@MainActor
final class SiteTests: XCTestCase {

    /// The network as one function. It runs off the main thread while the test
    /// waits, so it can also do what happens "while the answer is on its way".
    final class Net: URLProtocol {
        enum Reply { case answer(Int, String, [String: String]); case fails(URLError.Code) }
        nonisolated(unsafe) static var reply: (URLRequest) -> Reply = { _ in .fails(.cannotFindHost) }
        nonisolated(unsafe) static var asked: [URLRequest] = []
        override class func canInit(with request: URLRequest) -> Bool { true }
        override class func canonicalRequest(for request: URLRequest) -> URLRequest { request }
        override func startLoading() {
            Self.asked.append(request)
            switch Self.reply(request) {
            case .fails(let code): client?.urlProtocol(self, didFailWithError: URLError(code))
            case .answer(let status, let body, let headers):
                let r = HTTPURLResponse(url: request.url!, statusCode: status, httpVersion: "HTTP/1.1", headerFields: headers)!
                if (300..<400).contains(status), let to = headers["Location"], let url = URL(string: to, relativeTo: request.url) {
                    var next = request
                    next.url = url.absoluteURL
                    client?.urlProtocol(self, wasRedirectedTo: next, redirectResponse: r)
                }
                client?.urlProtocol(self, didReceive: r, cacheStoragePolicy: .notAllowed)
                client?.urlProtocol(self, didLoad: Data(body.utf8))
                client?.urlProtocolDidFinishLoading(self)
            }
        }
        override func stopLoading() {}

        static func json(_ status: Int, _ body: String) -> Reply { .answer(status, body, ["Content-Type": "application/json"]) }
        static var session: URLSession {
            let cfg = URLSessionConfiguration.ephemeral
            cfg.protocolClasses = [Net.self]
            return URLSession(configuration: cfg)
        }
    }

    /// What the app does meanwhile, from inside a reply.
    nonisolated private static func meanwhile(_ work: @MainActor () -> Void) {
        DispatchQueue.main.sync { MainActor.assumeIsolated(work) }
    }

    private let app = JoineryConfig(baseURL: URL(string: "https://built.in.test")!, clientApp: "t", clientVersion: "0.1",
                                    appName: "T", siteChoice: true)
    private let defaults = UserDefaults(suiteName: "site-tests")!
    private var items = MemoryBackend()
    private var keychain: KeychainStore { KeychainStore(items: items) }

    override func setUp() async throws {
        defaults.removePersistentDomain(forName: "site-tests")
        items = MemoryBackend()
        Net.asked = []
        Net.reply = { _ in .fails(.cannotFindHost) }
        WebStore.remove = {}
    }

    private func url(_ host: String) -> URL { URL(string: "https://\(host)")! }
    private func key(_ host: String, _ name: String = "pub") -> StoredKey {
        StoredKey(site: url(host), credentials: APICredentials(publicKey: name, secretKey: "sec"))
    }
    private func session(at host: String, deviceKeys: DeviceKeyStore? = nil) -> SessionController {
        SessionController(client: APIClient(config: app.at(url(host)), urlSession: Net.session), keychain: keychain,
                          deviceKeys: deviceKeys ?? DeviceKeyStore(service: "site", protection: .plain, items: MemoryBackend()),
                          heldKeys: HeldKeys(observeApp: false))
    }
    /// The client's handlers reach the controller through a hop to the main actor.
    private func handlersRun() async { for _ in 0..<20 { await Task.yield(); try? await Task.sleep(nanoseconds: 2_000_000) } }

    nonisolated private static let user = #""user_id":7,"first_name":"Ann","last_name":"Lee","display_name":"Ann Lee","email":"a@b.test","permission":0"#
    nonisolated private static let entered = #"{"api_version":"1.0","data":{\#(user),"hold":null}}"#
    nonisolated private static func minted(_ key: String) -> String {
        #"{"api_version":"1.0","data":{"public_key":"\#(key)","secret_key":"sec","user":{\#(user)}}}"#
    }
    nonisolated private static let refused = #"{"api_version":"1.0","errortype":"AuthenticationError","error":"Invalid key","data":{}}"#

    // MARK: The address (R1)

    func testWhatAPersonTypes() {
        for (typed, host) in [
            ("example.com", "example.com"), ("  Example.COM \n", "example.com"), ("https://example.com/", "example.com"),
            ("http://example.com", "example.com"), ("HTTPS://example.com/page/two?x=1#top", "example.com"),
            ("example.com/login", "example.com"), ("example.com.", "example.com"), ("me:pw@example.com", "example.com"),
            ("a.b-c.example.co.uk", "a.b-c.example.co.uk"), ("bücher.example", "xn--bcher-kva.example"),
            ("xn--bcher-kva.example", "xn--bcher-kva.example"),
        ] {
            XCTAssertEqual(SiteAddress(typed)?.host, host, typed)
            XCTAssertEqual(SiteAddress(typed)?.url.absoluteString, "https://\(host)", typed)
        }
        for typed in ["", "   ", "joinery", "localhost", "https://localhost", "example.com:8443", "https://example.com:443/",
                      "ftp://example.com", "javascript:alert(1)", "two words.com", "example..com", ".example.com", "-a.example",
                      "a_b.example", "[::1]", "https://", "https:///x", "exa%2Fmple.com", "..", "."] {
            XCTAssertNil(SiteAddress(typed), typed)
        }
    }

    // MARK: Does a Joinery site answer there? (R2, R3)

    private func asks(_ host: String) async -> Result<String, SiteProblem> {
        do { return .success(try await SiteCheck.ask(SiteAddress(host)!, config: app, session: Net.session).host) }
        catch let problem as SiteProblem { return .failure(problem) }
        catch { XCTFail("\(error)"); return .failure(.notAnAddress) }
    }

    func testOnlyAJoinerySiteIsTaken() async {
        let answers: [(Net.Reply, Result<String, SiteProblem>)] = [
            (Net.json(200, #"{"api_version":"1.0","data":{}}"#), .success("a.test")),
            (Net.json(500, #"{"api_version":"1.0","errortype":"TransactionError","error":"x"}"#), .success("a.test")),
            (Net.json(426, #"{"api_version":"1.0","errortype":"UpgradeRequired","error":"Get the new app."}"#), .failure(.refused("Get the new app."))),
            (.answer(200, "<html>hello</html>", ["Content-Type": "text/html"]), .failure(.notASite("a.test"))),
            (Net.json(200, #"{"version":"1.0"}"#), .failure(.notASite("a.test"))),
            (Net.json(200, #"{"api_version":1}"#), .failure(.notASite("a.test"))),
            (Net.json(426, #"{"error":"no"}"#), .failure(.notASite("a.test"))),
            (.fails(.cannotFindHost), .failure(.noAnswer("a.test"))),
            (.fails(.timedOut), .failure(.noAnswer("a.test"))),
            (.fails(.serverCertificateUntrusted), .failure(.notSecure("a.test"))),
            (.fails(.serverCertificateHasBadDate), .failure(.notSecure("a.test"))),
            (.fails(.secureConnectionFailed), .failure(.notSecure("a.test"))),
        ]
        for (reply, expected) in answers {
            Net.reply = { _ in reply }
            let got = await asks("a.test")
            XCTAssertEqual(got, expected, "\(reply)")
        }
        XCTAssertEqual(Net.asked.first?.url?.absoluteString, "https://a.test/api/v1/form/password_reset_1")
        XCTAssertEqual(Net.asked.first?.value(forHTTPHeaderField: "client-app"), "t")
        XCTAssertNil(Net.asked.first?.value(forHTTPHeaderField: "secret-key"))
    }

    func testARedirectIsAskedItselfAndOnlyAPlainHostIs() async {
        let yes = Net.json(200, #"{"api_version":"1.0"}"#)
        func sends(_ to: String) -> Net.Reply { .answer(308, "", ["Location": to]) }
        func run(_ replies: [String: Net.Reply]) async -> Result<String, SiteProblem> {
            Net.asked = []
            Net.reply = { replies[$0.url!.host!] ?? .fails(.cannotFindHost) }
            return await asks("a.test")
        }
        var got = await run(["a.test": sends("http://b.test/somewhere/else"), "b.test": yes])
        XCTAssertEqual(got, .success("b.test"))
        XCTAssertEqual(Net.asked.map { $0.url!.absoluteString },
                       ["https://a.test/api/v1/form/password_reset_1", "https://b.test/api/v1/form/password_reset_1"],
                       "the same question, over https, at the same path")
        got = await run(["a.test": sends("https://a.test:8443/api/v1/form/password_reset_1")])
        XCTAssertEqual(got, .failure(.notASite("a.test")), "a port")
        // A host that answers only at the path it was sent to is not asked there.
        Net.asked = []
        Net.reply = { r in
            if r.url!.host == "a.test" { return sends("https://b.test/other") }
            return r.url!.path == "/other" ? yes : .answer(404, "no", [:])
        }
        got = await asks("a.test")
        XCTAssertEqual(got, .failure(.notASite("b.test")))
        got = await run(["a.test": sends("https://b.test/"), "b.test": sends("https://c.test/"), "c.test": sends("https://d.test/"), "d.test": yes])
        XCTAssertEqual(got, .success("d.test"), "three in a row")
        got = await run(["a.test": sends("https://b.test/"), "b.test": sends("https://c.test/"), "c.test": sends("https://d.test/"),
                         "d.test": sends("https://e.test/"), "e.test": yes])
        XCTAssertEqual(got, .failure(.notASite("a.test")), "four in a row")
        XCTAssertFalse(Net.asked.contains { $0.url!.host == "e.test" })
    }

    func testTheQuestionKeepsNoCookiesAndNoCache() {
        let c = APIClient.plainSession.configuration
        XCTAssertNil(c.urlCache)
        XCTAssertNil(c.httpCookieStorage)
    }

    // MARK: Which site a key belongs to (R4)

    private func storeOldForm() {
        items.store["joinery.session.public_key"] = Data("oldpub".utf8)
        items.store["joinery.session.secret_key"] = Data("oldsec".utf8)
    }

    func testAKeyWithoutASiteBelongsToTheBuiltInAddress() {
        storeOldForm()
        let other = app.at(url("chosen.test"))
        let found = keychain.load(unlabelled: other.builtInURL)
        XCTAssertEqual(found, StoredKey(site: url("built.in.test"), credentials: APICredentials(publicKey: "oldpub", secretKey: "oldsec")))
        XCTAssertEqual(Set(items.store.keys), ["joinery.session"], "moved into one item")
        XCTAssertEqual(keychain.load(unlabelled: url("elsewhere.test")), found, "and its site is written down")
    }

    func testAnOldItemThatStayedBehindIsNeverTakenForTheNewKey() {
        keychain.save(key("a.test", "new"))
        storeOldForm()
        XCTAssertEqual(keychain.load(unlabelled: app.builtInURL), key("a.test", "new"))
        keychain.deleteCredentials()
        XCTAssertTrue(items.store.isEmpty, "signing out deletes both forms")
    }

    func testAPhoneThatCannotStoreKeepsTheOldFormAndTheSession() {
        storeOldForm()
        items.refusesWrites = true
        XCTAssertEqual(keychain.load(unlabelled: app.builtInURL)?.credentials.publicKey, "oldpub")
        XCTAssertEqual(items.store.count, 2, "nothing is lost")
    }

    func testAKeyGoesToItsOwnSiteOnly() async {
        keychain.save(key("a.test"))
        let s = session(at: "b.test")
        await s.bootstrap()
        XCTAssertEqual(s.state, .loggedOut)
        XCTAssertTrue(Net.asked.isEmpty)
    }

    func testASignInWhoseKeyCannotBeStoredFailsAndEndsTheKey() async {
        items.refusesWrites = true
        Net.reply = { $0.url!.path.hasSuffix("auth/login") ? Net.json(200, Self.minted("fresh")) : Net.json(200, Self.entered) }
        let s = session(at: "a.test")
        do {
            try await s.login(email: "a", password: "b", deviceLabel: "c")
            XCTFail("signed in with a key the phone does not have")
        } catch { XCTAssertTrue((error as? JoineryAPIError)?.displayMessage.contains("could not store") ?? false) }
        XCTAssertNil(s.client.credentials)
        XCTAssertNotEqual(s.state, .loggedIn(UserSummary.offlinePlaceholder))
        XCTAssertEqual(Net.asked.map { $0.url!.path }, ["/api/v1/auth/login", "/api/v1/auth/logout"])
        XCTAssertEqual(Net.asked.last?.value(forHTTPHeaderField: "public-key"), "fresh")
    }

    // MARK: Which site the app opens on, and changing it (R4, R5, R6)

    private var cleared: [String?] = []
    private func switcher(_ config: JoineryConfig? = nil, finds: [String: String] = [:]) -> SiteSwitcher {
        let sites = SiteStore(defaults: defaults)
        return SiteSwitcher(config: config ?? app, keychain: keychain, sites: sites,
                            ask: { a in
                                guard let to = finds[a.host] else { throw SiteProblem.noAnswer(a.host) }
                                return SiteAddress(to)!
                            },
                            clear: { [unowned self] in self.cleared.append(sites.remembered?.host) },
                            make: { c in
                                SessionController(client: APIClient(config: c, urlSession: Net.session), keychain: self.keychain,
                                                  deviceKeys: DeviceKeyStore(service: "sw", protection: .plain, items: MemoryBackend()),
                                                  heldKeys: HeldKeys(observeApp: false))
                            })
    }
    private func host(_ s: SiteSwitcher) -> String? { s.session?.client.config.baseURL.host }

    func testTheStoredKeyNamesTheSiteThenTheRememberedAddress() {
        XCTAssertNil(switcher().session, "a fresh install asks")
        SiteStore(defaults: defaults).remembered = SiteAddress("b.test")
        XCTAssertEqual(host(switcher()), "b.test")
        keychain.save(key("a.test"))
        XCTAssertEqual(host(switcher()), "a.test")
        XCTAssertEqual(SiteStore(defaults: defaults).remembered?.host, "a.test", "and is remembered again")
    }

    func testTheAppFromBeforeStaysSignedInAtItsAddress() {
        storeOldForm()
        XCTAssertEqual(host(switcher()), "built.in.test")
    }

    func testAnAppWithOneAddressNeverAsks() {
        SiteStore(defaults: defaults).remembered = SiteAddress("b.test")
        let fixed = JoineryConfig(baseURL: url("brand.test"), clientApp: "t", clientVersion: "0", appName: "T")
        XCTAssertEqual(host(switcher(fixed)), "brand.test")
    }

    func testAChangeClearsBeforeTheNewAddressIsWritten() async {
        let s = switcher(finds: ["a.test": "a.test", "www.b.test": "b.test", "b.test": "b.test"])
        // No remembered address counts as different: today's app, signed out.
        var problem = await s.choose("a.test")
        XCTAssertNil(problem)
        XCTAssertEqual(cleared, [nil])
        let first = s.session
        // The same site again: nothing changes.
        s.showSites()
        XCTAssertTrue(s.choosing)
        XCTAssertEqual(s.current, "a.test")
        problem = await s.choose("https://A.test/login")
        XCTAssertNil(problem)
        XCTAssertFalse(s.choosing)
        XCTAssertEqual(cleared, [nil])
        XCTAssertTrue(s.session === first)
        // An address that does not work clears nothing and stays on the screen.
        s.showSites()
        problem = await s.choose("nowhere.test")
        XCTAssertEqual(problem, "Could not reach nowhere.test. Check the address and your connection.")
        problem = await s.choose("joinery")
        XCTAssertEqual(problem, "That is not a web address. Type it like joinery.example.com.")
        XCTAssertTrue(s.choosing)
        XCTAssertEqual(cleared, [nil])
        XCTAssertFalse(first?.retired ?? true)
        // Another site. While it clears, the old address still stands, so a stop
        // there leads to the old site, and the next change clears again.
        problem = await s.choose("www.b.test")
        XCTAssertNil(problem)
        XCTAssertEqual(cleared, [nil, "a.test"])
        XCTAssertTrue(first?.retired ?? false)
        XCTAssertEqual(host(s), "b.test")
        XCTAssertEqual(s.session?.client.config.builtInURL, app.baseURL)
        XCTAssertEqual(host(switcher()), "b.test", "and the next start opens there")
    }

    func testEverythingButTwoNotesGoes() async throws {
        let gone = ["joinery.relaypin.5", "joinery.relaypintime.5", "joinery.deviceai.7.base", "joinery.vault.mail.public",
                    "joinery.vault.mail.handover_key", "joinery.mailpoll.marks", "joinery.mailpoll.enabled", "joinery.mailpoll.seeded",
                    "joinery.fortress.pending_skip", "joinery.fortress.pending_parsing", "joinery.something.added.later"]
        for name in gone { defaults.set("x", forKey: name) }
        defaults.set("a.test", forKey: SiteStore.siteKey)
        defaults.set(15, forKey: HeldKeys.idleMinutesKey)
        defaults.set("x", forKey: "another.apps.note")
        keychain.save(key("a.test"))
        let device = DeviceKeyStore(service: "clear", protection: .plain, items: MemoryBackend())
        _ = try device.devicePublicKey()
        try device.storeVaultSecret(Data(repeating: 9, count: 32), scope: "mail")
        let file = try OpenedFiles.write(Data("a".utf8), name: "a.pdf")
        var order: [String] = []
        WebStore.remove = { try? await Task.sleep(nanoseconds: 20_000_000); order.append("web") }
        SiteChange.atSignOut("test") { order.append("signout") }
        SiteChange.atChange("test") { order.append("change") }
        defer { SiteChange.atSignOut("test") {}; SiteChange.atChange("test") {} }

        await SiteChange.clear(keychain: keychain, deviceKeys: device, defaults: defaults)

        XCTAssertEqual(order, ["signout", "change", "web"], "and the web store is waited for")
        for name in gone { XCTAssertNil(defaults.object(forKey: name), name) }
        XCTAssertEqual(defaults.string(forKey: SiteStore.siteKey), "a.test")
        XCTAssertEqual(defaults.integer(forKey: HeldKeys.idleMinutesKey), 15)
        XCTAssertNotNil(defaults.object(forKey: "another.apps.note"))
        XCTAssertTrue(items.store.isEmpty)
        XCTAssertFalse(device.hasDeviceKey)
        XCTAssertFalse(device.hasVaultSecret(scope: "mail"))
        XCTAssertFalse(FileManager.default.fileExists(atPath: file.path))
    }

    // MARK: Late answers (R5)

    /// Retire the old site's session while its answer is on its way, with the
    /// new site's key stored by then.
    private func late(_ status: Int, _ body: String, at path: String, _ call: (SessionController) async -> Void) async -> SessionController {
        keychain.save(key("old.test", "oldkey"))
        let old = session(at: "old.test")
        old.client.setCredentials(key("old.test", "oldkey").credentials)
        let store = keychain, new = key("new.test", "newkey")
        Net.reply = { r in
            guard r.url!.path.hasSuffix(path) else { return Net.json(200, Self.entered) }
            Self.meanwhile { old.retire(); store.save(new) }
            return Net.json(status, body)
        }
        await call(old)
        await handlersRun()
        XCTAssertEqual(keychain.load(unlabelled: app.builtInURL), new, path)
        XCTAssertEqual(old.state, .loggedOut, path)
        return old
    }

    func testALateAnswerOfTheOldSiteChangesNothing() async {
        _ = await late(401, Self.refused, at: "app/navigation") { _ = try? await $0.client.request("GET", "/api/v1/app/navigation") }
        _ = await late(200, Self.entered, at: "auth/session") { await $0.refreshUser() }
        _ = await late(200, "{}", at: "auth/logout") { await $0.logout() }
        _ = await late(426, #"{"errortype":"UpgradeRequired","error":"new"}"#, at: "app/navigation") {
            _ = try? await $0.client.request("GET", "/api/v1/app/navigation")
        }
        _ = await late(403, #"{"errortype":"AccountHold","error":"x","data":{"owed":"terms","settle":"/t"}}"#, at: "app/navigation") {
            _ = try? await $0.client.request("GET", "/api/v1/app/navigation")
        }
        Net.asked = []
        let old = await late(200, Self.minted("latekey"), at: "auth/login") { _ = try? await $0.login(email: "a", password: "b", deviceLabel: "c") }
        XCTAssertNil(old.client.credentials)
        XCTAssertEqual(Net.asked.last?.url?.absoluteString, "https://old.test/api/v1/auth/logout", "the key nobody has is ended at its site")
        XCTAssertEqual(Net.asked.last?.value(forHTTPHeaderField: "public-key"), "latekey")
    }

    func testA401ForAKeyNoLongerInUseSignsNobodyOut() async throws {
        keychain.save(key("a.test", "first"))
        let device = DeviceKeyStore(service: "late", protection: .plain, items: MemoryBackend())
        _ = try device.devicePublicKey()
        let s = session(at: "a.test", deviceKeys: device)
        s.client.setCredentials(key("a.test", "first").credentials)
        let store = keychain, second = key("a.test", "second")
        // Signed out, and in again, while the first key's answer is on its way.
        Net.reply = { _ in
            Self.meanwhile { s.signOutHere(); store.save(second); s.client.setCredentials(second.credentials) }
            return Net.json(401, Self.refused)
        }
        _ = try? await s.client.request("GET", "/api/v1/app/navigation")
        await handlersRun()
        XCTAssertEqual(keychain.load(unlabelled: app.builtInURL), second)
        XCTAssertEqual(s.client.credentials, second.credentials)
        XCTAssertTrue(device.hasDeviceKey, "and the phone stays linked")
        // The key in use still signs out.
        Net.reply = { _ in Net.json(401, Self.refused) }
        _ = try? await s.client.request("GET", "/api/v1/app/navigation")
        await handlersRun()
        XCTAssertNil(keychain.load(unlabelled: app.builtInURL))
        XCTAssertFalse(device.hasDeviceKey)
    }

    // MARK: The way out (R8)

    func testSigningOutHereAsksTheSiteNothing() {
        keychain.save(key("gone.test"))
        let s = session(at: "gone.test")
        s.client.setCredentials(key("gone.test").credentials)
        var emptied = 0
        WebStore.remove = { emptied += 1 }
        s.signOutHere()
        XCTAssertTrue(items.store.isEmpty)
        XCTAssertNil(s.client.credentials)
        XCTAssertEqual(s.state, .loggedOut)
        XCTAssertTrue(Net.asked.isEmpty)
        let done = expectation(description: "the web store empties with no screen's help")
        Task { await WebStore.settled(); XCTAssertEqual(emptied, 1); done.fulfill() }
        wait(for: [done], timeout: 2)
        XCTAssertTrue(UseAnotherSite.warning(host: "gone.test").contains("gone.test"))
    }

    // MARK: The web store

    func testEveryCookieGoesAndANewWebSessionWaits() async throws {
        let cookies = WKWebsiteDataStore.default().httpCookieStore
        for (name, domain, expires) in [("session", "a.test", nil), ("kept", ".b.test", Date(timeIntervalSinceNow: 86_400))] as [(String, String, Date?)] {
            var p: [HTTPCookiePropertyKey: Any] = [.name: name, .value: "1", .domain: domain, .path: "/"]
            p[.expires] = expires
            await cookies.setCookie(HTTPCookie(properties: p)!)
        }
        var all = await cookies.allCookies()
        XCTAssertEqual(Set(all.map(\.name)), ["session", "kept"])
        WebStore.remove = { await WebStore.removeAll() }
        WebStore.empty()
        await WebStore.settled()
        all = await cookies.allCookies()
        XCTAssertEqual(all, [])
    }

    // MARK: The handover of the mail key (R6)

    nonisolated private static func probe(_ publicKey: String, linked: Bool = true, held: Bool = true) -> Net.Reply {
        Net.json(200, #"{"data":{"set_up":true,"public_key":"\#(publicKey)","held_by_this_device":\#(held),"device_linked":\#(linked)}}"#)
    }

    func testAKeyHandedOverAfterSignOutIsNotKept() async throws {
        let device = DeviceKeyStore(service: "hand", protection: .plain, items: MemoryBackend())
        let (seed, pub) = try VaultCrypto.newKeypair()
        let blob = try VaultCrypto.seal(seed, toPublicKey: try device.devicePublicKey())
        let s = session(at: "a.test", deviceKeys: device)
        s.client.setCredentials(key("a.test").credentials)
        let vault = DeviceVault.shared(session: s, scope: "latehand")
        let noted = "joinery.vault.latehand.public"
        Net.reply = { _ in Self.meanwhile { s.signOutHere() }; return Self.probe(pub) }
        do { try await vault.receive(blob); XCTFail("kept") } catch {}
        XCTAssertFalse(device.hasVaultSecret(scope: "latehand"))
        XCTAssertNil(UserDefaults.standard.object(forKey: noted))
        XCTAssertNil(vault.heldSecret)
        // And with nobody signing out it is.
        Net.reply = { _ in Self.probe(pub) }
        try await vault.receive(blob)
        XCTAssertTrue(device.hasVaultSecret(scope: "latehand"))
        XCTAssertEqual(UserDefaults.standard.string(forKey: noted), pub)
        vault.forget()
    }

    func testAHandoverWaitsForARetryOnlyWhileItsPersonIsSignedIn() async throws {
        let device = DeviceKeyStore(service: "asked", protection: .plain, items: MemoryBackend())
        let (seed, _) = try VaultCrypto.newKeypair()
        let blob = try VaultCrypto.seal(seed, toPublicKey: try device.devicePublicKey())
        let s = session(at: "a.test", deviceKeys: device)
        s.client.setCredentials(key("a.test").credentials)
        let vault = DeviceVault.shared(session: s, scope: "asked")
        defer { vault.forget() }
        let ticket = DeviceVault.Ticket(linkCode: "c", verifyURL: nil, pollToken: "t", expiresTime: "", pollAfter: 3)
        let approved = Net.json(200, #"{"data":{"status":"approved","sealed_vault_keys":{"asked":"\#(blob)"}}}"#)
        // Locked while it was on its way: it comes only once, so it is kept to try again.
        Net.reply = { _ in Self.meanwhile { s.heldKeys.dropAll() }; return approved }
        do { _ = try await vault.poll(ticket); XCTFail("kept") } catch {}
        XCTAssertEqual(vault.pendingHandover, blob)
        // Signed out: the next person here is not offered it.
        Net.reply = { _ in Self.meanwhile { s.signOutHere() }; return approved }
        do { _ = try await vault.poll(ticket); XCTFail("kept") } catch {}
        XCTAssertNil(vault.pendingHandover)
    }

    func testAnUnlinkThatArrivesAfterSignOutTakesNobodysKey() async throws {
        let device = DeviceKeyStore(service: "unlink", protection: .plain, items: MemoryBackend())
        let (seed, pub) = try VaultCrypto.newKeypair()
        _ = try device.devicePublicKey()
        let s = session(at: "a.test", deviceKeys: device)
        s.client.setCredentials(key("a.test").credentials)
        let vault = DeviceVault.shared(session: s, scope: "lateunlink")
        let underThisKey = "joinery.vault.lateunlink.handover_key"
        defer { vault.forget() }
        func hand() throws {
            try device.storeVaultSecret(seed, scope: "lateunlink")
            UserDefaults.standard.set("pub", forKey: underThisKey)
        }
        try hand()
        // The next person enrolled while the answer about the last one was on its way.
        Net.reply = { _ in
            Self.meanwhile { s.heldKeys.dropAll(); try? hand() }
            return Self.probe(pub, linked: false, held: false)
        }
        await vault.checkStillHeld()
        XCTAssertTrue(device.hasDeviceKey)
        XCTAssertTrue(device.hasVaultSecret(scope: "lateunlink"))
        // The same answer in time unlinks.
        Net.reply = { _ in Self.probe(pub, linked: false, held: false) }
        await vault.checkStillHeld()
        XCTAssertFalse(device.hasDeviceKey)
        XCTAssertFalse(device.hasVaultSecret(scope: "lateunlink"))
    }

    // MARK: The rule a change rests on

    /// Every name a note is stored under in the modules the member app links
    /// starts with `joinery.`, so a change of site clears it.
    func testEveryStoredNoteHasANameAChangeClears() throws {
        let sources = URL(fileURLWithPath: #filePath).deletingLastPathComponent().deletingLastPathComponent()
            .deletingLastPathComponent().appendingPathComponent("Sources")
        var notes = 0
        for module in ["JoineryKit", "JoineryMailKit", "JoineryCalendarKit", "JoineryAIChatKit", "JoineryMemberKit"] {
            let dir = sources.appendingPathComponent(module)
            let files = try FileManager.default.subpathsOfDirectory(atPath: dir.path).filter { $0.hasSuffix(".swift") }
            let texts = try files.map { try String(contentsOf: dir.appendingPathComponent($0), encoding: .utf8) }
            let whole = texts.joined(separator: "\n")
            XCTAssertFalse(whole.contains("@AppStorage"), "\(module): this test reads names passed as forKey:")
            for text in texts where text.contains("UserDefaults") {
                for line in text.split(separator: "\n") {
                    // Removing one stores nothing, and a dictionary is no note.
                    guard let at = line.range(of: "forKey: "), !line.contains("remove") else { continue }
                    let named = String(line[at.upperBound...])
                    // The note's own name, or where it is defined.
                    let literal: String
                    if named.hasPrefix("\"") {
                        literal = named
                    } else {
                        let word = named.prefix { $0.isLetter || $0.isNumber || $0 == "." || $0 == "_" }.split(separator: ".").last.map(String.init) ?? ""
                        guard !word.isEmpty, let made = whole.range(of: "\\b\(word)(: String)? (= |\\{ )\"[^\"]*", options: .regularExpression) else {
                            XCTFail("\(module): cannot tell which note this is: \(line)")
                            continue
                        }
                        literal = String(whole[made].drop { $0 != "\"" })
                    }
                    notes += 1
                    XCTAssertTrue(literal.hasPrefix("\"joinery."), "\(module): \(line)")
                }
            }
        }
        XCTAssertGreaterThan(notes, 20, "the sources were read")
    }
}
