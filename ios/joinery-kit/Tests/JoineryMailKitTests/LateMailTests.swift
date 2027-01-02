import XCTest
import CryptoKit
import UserNotifications
@testable import JoineryMailKit
@testable import JoineryKit

/// Mail work that waits for the site and then writes on the phone: it writes
/// only for the sign-in it began under, and a message is written down as one
/// this phone cannot open only when that is about the message (card 602).
@MainActor
final class LateMailTests: XCTestCase {

    /// The site as one function of the path. It runs off the main thread while
    /// the test waits, so it can do what happens meanwhile.
    final class Net: URLProtocol {
        nonisolated(unsafe) static var reply: (URLRequest) -> JSONValue? = { _ in nil }
        /// What the site says no to, and with which status.
        nonisolated(unsafe) static var refuse: (URLRequest) -> Int? = { _ in nil }
        nonisolated(unsafe) static var asked: [URLRequest] = []
        override class func canInit(with request: URLRequest) -> Bool { true }
        override class func canonicalRequest(for request: URLRequest) -> URLRequest { request }
        override func startLoading() {
            Self.asked.append(request)
            if let status = Self.refuse(request) {
                let r = HTTPURLResponse(url: request.url!, statusCode: status, httpVersion: nil, headerFields: nil)!
                client?.urlProtocol(self, didReceive: r, cacheStoragePolicy: .notAllowed)
                // A 413 in the web server's words, anything else in the site's.
                client?.urlProtocol(self, didLoad: Data((status == 413 ? "<h1>413 Request Entity Too Large</h1>"
                                                         : #"{"errortype":"ActionError","error":"No."}"#).utf8))
                client?.urlProtocolDidFinishLoading(self)
                return
            }
            guard let data = Self.reply(request) else {
                client?.urlProtocol(self, didFailWithError: URLError(.networkConnectionLost))
                return
            }
            let r = HTTPURLResponse(url: request.url!, statusCode: 200, httpVersion: nil,
                                    headerFields: ["Content-Type": "application/json"])!
            client?.urlProtocol(self, didReceive: r, cacheStoragePolicy: .notAllowed)
            client?.urlProtocol(self, didLoad: JSONValue.object([(key: "data", value: data)]).encodedData())
            client?.urlProtocolDidFinishLoading(self)
        }
        override func stopLoading() {}
    }

    nonisolated private static func meanwhile(_ work: @MainActor () -> Void) {
        DispatchQueue.main.sync { MainActor.assumeIsolated(work) }
    }

    nonisolated private static func object(_ pairs: [(String, JSONValue)]) -> JSONValue {
        .object(pairs.map { (key: $0.0, value: $0.1) })
    }

    /// The JSON body a request carried (URLSession hands it over as a stream).
    nonisolated private static func body(_ request: URLRequest) -> JSONValue? {
        guard let stream = request.httpBodyStream else { return nil }
        stream.open()
        defer { stream.close() }
        var data = Data()
        var buffer = [UInt8](repeating: 0, count: 4096)
        while case let n = stream.read(&buffer, maxLength: buffer.count), n > 0 { data.append(buffer, count: n) }
        return try? JSONValue.parse(data)
    }

    private let app = JoineryConfig(baseURL: URL(string: "https://built.in.test")!, clientApp: "t", clientVersion: "0",
                                    appName: "T", siteChoice: true)
    private var connection: URLSession = .shared
    private let notes = UserDefaults.standard
    private var shown: [String] = []
    private var badges: [Int] = []

    override func setUp() async throws {
        let cfg = URLSessionConfiguration.ephemeral
        cfg.protocolClasses = [Net.self]
        connection = URLSession(configuration: cfg)
        Net.asked = []
        Net.refuse = { _ in nil }
        WebStore.remove = {}
        shown = []
        badges = []
        MailPolling.phone = MailPolling.Phone(cancelCheck: {}, clearShown: {}, badge: { [unowned self] in self.badges.append($0) },
                                              show: { [unowned self] r in await MainActor.run { self.shown.append(r.identifier) } })
        MailPolling.reset()
        badges = []
        FortressWork.forgetUnopened()
    }

    override func tearDown() async throws {
        MailPolling.reset()
        MailPolling.config = nil
        MailPolling.keychain = nil
        FortressWork.forgetUnopened()
    }

    // MARK: The new-mail check

    private func polls(at host: String) -> KeychainStore {
        let keychain = KeychainStore(items: MemoryBackend())
        keychain.save(StoredKey(site: URL(string: "https://\(host)")!, credentials: APICredentials(publicKey: "pub", secretKey: "sec")))
        MailPolling.config = app
        MailPolling.keychain = keychain
        MailPolling.connection = connection
        return keychain
    }

    nonisolated private static func boxes(_ newest: Int) -> JSONValue {
        object([("mailboxes", .array([1, 2].map { id in
            object([("alias_id", .number(Double(id))), ("address", .string("box\(id)@x.test")), ("security_level", .string("private")),
                    ("newest_unread_id", .number(Double(newest))), ("unread", .number(3)), ("own", .bool(true))])
        }))])
    }

    func testTheCheckAsksTheSiteTheKeyBelongsTo() async {
        _ = polls(at: "my.own.test")
        Net.reply = { _ in Self.boxes(5) }
        await MailPolling.check()
        XCTAssertEqual(Net.asked.map { $0.url!.host! }, ["my.own.test"], "not the address built into the app")
        XCTAssertEqual(MailPolling.marks, [1: 5, 2: 5])
        XCTAssertEqual(shown, [], "the first check only records")
        Net.reply = { _ in Self.boxes(6) }
        await MailPolling.check()
        XCTAssertEqual(shown, ["mail-1-6", "mail-2-6"])
        XCTAssertEqual(badges, [6, 6])
    }

    func testACheckThatOutlastsItsSignInWritesNothing() async {
        let keychain = polls(at: "a.test")
        let other = StoredKey(site: URL(string: "https://b.test")!, credentials: APICredentials(publicKey: "new", secretKey: "new"))
        Net.reply = { _ in keychain.save(other); return Self.boxes(5) }
        await MailPolling.check()
        XCTAssertEqual(MailPolling.marks, [:])
        XCTAssertFalse(notes.bool(forKey: MailPolling.seededKey))
        XCTAssertEqual(badges, [])

        // Signed out between the first notification and the second.
        let again = polls(at: "a.test")
        Net.reply = { _ in Self.boxes(5) }
        await MailPolling.check()
        badges = []
        MailPolling.phone.show = { [unowned self] r in
            await MainActor.run { self.shown.append(r.identifier) }
            again.deleteCredentials()
        }
        Net.reply = { _ in Self.boxes(6) }
        await MailPolling.check()
        XCTAssertEqual(shown, ["mail-1-6"])
        XCTAssertEqual(badges, [])
    }

    func testSignOutTakesTheMarksTheNotificationsAndTheNumber() {
        var did: [String] = []
        MailPolling.phone.cancelCheck = { did.append("check") }
        MailPolling.phone.clearShown = { did.append("shown") }
        MailPolling.phone.badge = { did.append("badge \($0)") }
        JoineryMail.registerScreens()
        MailPolling.marks = [1: 5]
        FortressWork.remembered = [4]
        let dir = DeviceSearch.root.appendingPathComponent("7")
        try? FileManager.default.createDirectory(at: dir, withIntermediateDirectories: true)
        // No mailbox was opened since the app started.
        let s = SessionController(client: APIClient(config: app, urlSession: connection), keychain: KeychainStore(items: MemoryBackend()),
                                  deviceKeys: DeviceKeyStore(service: "late", protection: .plain, items: MemoryBackend()))
        s.signOutHere()
        XCTAssertEqual(did, ["check", "shown", "badge 0"])
        XCTAssertEqual(MailPolling.marks, [:])
        XCTAssertEqual(FortressWork.remembered, [])
        XCTAssertTrue(FileManager.default.fileExists(atPath: dir.path), "the sealed index stays at sign-out")
    }

    func testAChangeOfSiteTakesTheSearchIndexToo() async {
        JoineryMail.registerScreens()
        let dir = DeviceSearch.root.appendingPathComponent("7")
        try? FileManager.default.createDirectory(at: dir, withIntermediateDirectories: true)
        await SiteChange.clear(keychain: KeychainStore(items: MemoryBackend()),
                               deviceKeys: DeviceKeyStore(service: "late", protection: .plain, items: MemoryBackend()),
                               defaults: UserDefaults(suiteName: "late-mail-tests")!)
        XCTAssertFalse(FileManager.default.fileExists(atPath: DeviceSearch.root.path))
    }

    // MARK: Relay-sealed mail

    private func work() throws -> (SessionController, FortressWork, publicKey: String, secret: Data) {
        let (secret, pub) = try VaultCrypto.newKeypair()
        let client = APIClient(config: app, urlSession: connection)
        client.setCredentials(APICredentials(publicKey: "pub", secretKey: "sec"))
        let keys = DeviceKeyStore(service: "late", protection: .plain, items: MemoryBackend())
        let s = SessionController(client: client, keychain: KeychainStore(items: MemoryBackend()), deviceKeys: keys,
                                  heldKeys: HeldKeys(observeApp: false))
        let f = FortressSession(session: s)
        s.heldKeys.hold(secret, scope: "mail")
        f.vault.refreshStatus()
        return (s, FortressWork(fortress: f, api: MailAPI(client: client), ai: DeviceAISettings(deviceKeys: keys, userID: 999_002)), pub, secret)
    }

    private func pending(_ id: Int, to pub: String, readable: Bool = true) throws -> JSONValue {
        let dek = VaultCrypto.newDek()
        let raw = Data("From: a@x.test\r\nTo: b@x.test\r\nSubject: hi\r\n\r\nhello\r\n".utf8)
        return Self.object([
            ("id", .number(Double(id))), ("alias_id", .number(5)), ("recipient", .string("b@x.test")), ("raw_ad", .string("raw")),
            ("sealed_dek", .string(try VaultCrypto.sealDek(dek, scope: "mail", toPublicKey: pub))),
            ("sealed_raw", .string(try VaultCrypto.sealEdgeBytes(raw, key: dek, ad: readable ? "raw" : "another message's"))),
        ])
    }

    /// The site's list with `item` in it until the phone names it as skipped.
    nonisolated private static func list(_ item: JSONValue, _ id: Int, _ request: URLRequest) -> JSONValue {
        let skipped = body(request)?["skip"]?.stringValue == String(id)
        return object([("remaining", .number(1)), ("too_large", .number(0)), ("item", skipped ? .null : item)])
    }

    func testADroppedConnectionWritesNoMessageDown() async throws {
        let (_, w, pub, _) = try work()
        let item = try pending(41, to: pub)
        Net.reply = { r in
            switch r.url!.lastPathComponent {
            case "fortress_pending": return Self.list(item, 41, r)
            case "device_rules": return Self.object([("rules", .array([]))])
            default: return nil   // the upload fails on the network
            }
        }
        let stored = await w.drainPending(mailboxes: [])
        XCTAssertEqual(stored, 0)
        XCTAssertTrue(Net.asked.contains { $0.url!.lastPathComponent == "fortress_parse_store" }, "it was opened and sent")
        XCTAssertEqual(FortressWork.remembered, [], "the next run tries it again")
        XCTAssertNil(notes.object(forKey: FortressWork.parsingKey))
    }

    func testAMessageThatWillNotOpenIsWrittenDown() async throws {
        let (_, w, pub, _) = try work()
        let item = try pending(42, to: pub, readable: false)
        Net.reply = { r in
            r.url!.lastPathComponent == "fortress_pending" ? Self.list(item, 42, r) : Self.object([("rules", .array([]))])
        }
        _ = await w.drainPending(mailboxes: [])
        XCTAssertEqual(FortressWork.remembered, [42])
    }

    func testWhatAFailureSaysAboutTheMessage() {
        func server(_ status: Int) -> Error { JoineryAPIError.server(errortype: "X", message: "", status: status) }
        for error in [JoineryAPIError.malformedResponse, JoineryAPIError.rateLimited(message: ""), URLError(.timedOut),
                      JoineryAPIError.authentication(message: "", status: 401),
                      JoineryAPIError.accountHold(owed: "", settle: "", message: ""),
                      server(401), server(403), server(429), server(500), server(503), CancellationError(), FortressError.locked] as [Error] {
            XCTAssertEqual(FortressWork.classify(error), .later, "\(error)")
        }
        for error in [server(413), server(400), JoineryAPIError.validation(message: "", fieldErrors: [:])] as [Error] {
            XCTAssertEqual(FortressWork.classify(error), .refused, "\(error)")
        }
        XCTAssertEqual(FortressWork.classify(FortressError.message("A pending message is missing its parts.")), .cannotOpen)
        XCTAssertEqual(FortressWork.classify(CocoaError(.coderReadCorrupt)), .cannotOpen)
    }

    /// The site hands out the first of these the phone did not name as skipped
    /// and has not stored, as it does: the newest comes first.
    private func waiting(_ ids: [Int], to pub: String, stored: @escaping (Int) -> Void) throws {
        let items = try ids.map { (id: $0, item: try pending($0, to: pub)) }
        nonisolated(unsafe) var done: [Int] = []
        Net.reply = { r in
            switch r.url!.lastPathComponent {
            case "fortress_pending":
                let skip = (Self.body(r)?["skip"]?.stringValue ?? "").split(separator: ",").compactMap { Int($0) }
                let left = items.filter { !done.contains($0.id) }
                return Self.object([("remaining", .number(Double(left.count))), ("too_large", .number(0)),
                                    ("item", left.first { !skip.contains($0.id) }?.item ?? .null)])
            case "device_rules": return Self.object([("rules", .array([]))])
            default:
                let id = Self.uploaded(r)
                done.append(id)
                stored(id)
                return Self.object([("stored", .bool(true))])
            }
        }
    }

    /// Which message an upload is about.
    nonisolated private static func uploaded(_ request: URLRequest) -> Int {
        guard let stream = request.httpBodyStream else { return 0 }
        stream.open()
        defer { stream.close() }
        var data = Data()
        var buffer = [UInt8](repeating: 0, count: 4096)
        while case let n = stream.read(&buffer, maxLength: buffer.count), n > 0 { data.append(buffer, count: n) }
        let text = String(decoding: data, as: UTF8.self)
        guard let name = text.range(of: "name=\"id\"\r\n\r\n") else { return 0 }
        return Int(text[name.upperBound...].prefix { $0.isNumber }) ?? 0
    }

    func testAMessageTheSiteRefusesDoesNotHoldUpTheOnesBehindIt() async throws {
        let (s, w, pub, secret) = try work()
        nonisolated(unsafe) var stored: [Int] = []
        try waiting([52, 51], to: pub) { stored.append($0) }
        nonisolated(unsafe) var refused = 0
        Net.refuse = { r in
            // The first upload is the newest message's: the site says 413.
            guard r.url!.lastPathComponent == "fortress_parse_store", refused == 0 else { return nil }
            refused += 1
            return 413
        }
        let n = await w.drainPending(mailboxes: [])
        XCTAssertEqual(n, 1)
        XCTAssertEqual(stored, [51])
        XCTAssertEqual(FortressWork.remembered, [], "the site may take it another day")
        XCTAssertNil(notes.object(forKey: FortressWork.parsingKey))
        // Not sent up again at every opening of the mailbox, only after the next unlock.
        _ = await w.drainPending(mailboxes: [])
        XCTAssertEqual(stored, [51])
        s.heldKeys.drop(scope: "mail")
        s.heldKeys.hold(secret, scope: "mail")
        _ = await w.drainPending(mailboxes: [])
        XCTAssertEqual(stored, [51, 52])
    }

    func testAFaultAtTheSiteStopsTheRun() async throws {
        let (_, w, pub, _) = try work()
        try waiting([52, 51], to: pub) { _ in XCTFail("stored") }
        Net.refuse = { $0.url!.lastPathComponent == "fortress_parse_store" ? 503 : nil }
        _ = await w.drainPending(mailboxes: [])
        XCTAssertEqual(Net.asked.filter { $0.url!.lastPathComponent == "fortress_parse_store" }.count, 1)
        XCTAssertEqual(FortressWork.remembered, [])
    }

    func testAMessageTheAppEndedOnIsTriedOnceMore() async throws {
        let (_, w, pub, _) = try work()
        nonisolated(unsafe) var stored: [Int] = []
        // iOS ended the app during the upload: the mark stayed.
        notes.set(61, forKey: FortressWork.parsingKey)
        try waiting([61], to: pub) { stored.append($0) }
        _ = await w.drainPending(mailboxes: [])
        XCTAssertEqual(stored, [61])
        XCTAssertEqual(FortressWork.remembered, [])
        XCTAssertEqual(FortressWork.retries, [], "its turn is over")

        // It ended on this one twice: written down, and not asked for.
        notes.set(62, forKey: FortressWork.parsingKey)
        FortressWork.recoverCrashed()
        XCTAssertEqual(FortressWork.remembered, [])
        XCTAssertEqual(FortressWork.retries, [62])
        notes.set(62, forKey: FortressWork.parsingKey)
        try waiting([62], to: pub) { stored.append($0) }
        _ = await w.drainPending(mailboxes: [])
        XCTAssertEqual(stored, [61])
        XCTAssertEqual(FortressWork.remembered, [62])
        XCTAssertEqual(FortressWork.retries, [])
    }

    func testMailWorkLearnsOfASignOutInTheSameStep() throws {
        // An answer queued behind the sign-out runs before any later task.
        let (s, w, _, _) = try work()
        let before = w.fortress.lockEpoch
        s.signOutHere()
        XCTAssertNotEqual(w.fortress.lockEpoch, before)
        XCTAssertFalse(w.fortress.isOpen)
    }

    func testARunThatOutlastsItsSignInWritesNoMessageDown() async throws {
        // While the rules are on their way, and while the upload is.
        for path in ["device_rules", "fortress_parse_store"] {
            let (s, w, pub, _) = try work()
            let item = try pending(43, to: pub, readable: path == "fortress_parse_store")
            Net.reply = { r in
                if r.url!.lastPathComponent == path {
                    // Signed out, and the next person's phone is parsing 43 of their own.
                    Self.meanwhile { s.signOutHere(); UserDefaults.standard.set(7, forKey: FortressWork.parsingKey) }
                }
                switch r.url!.lastPathComponent {
                case "fortress_pending": return Self.list(item, 43, r)
                case "device_rules": return Self.object([("rules", .array([]))])
                default: return nil
                }
            }
            _ = await w.drainPending(mailboxes: [])
            XCTAssertEqual(FortressWork.remembered, [], path)
            XCTAssertEqual(notes.object(forKey: FortressWork.parsingKey) as? Int, 7, "\(path): another run's mark stays")
            notes.removeObject(forKey: FortressWork.parsingKey)
        }
    }

    // MARK: The relay check

    func testARelayCheckThatOutlastsItsSignInWritesNoNote() async throws {
        let note = "joinery.relaypin.5"
        notes.removeObject(forKey: note)
        defer { notes.removeObject(forKey: note); notes.removeObject(forKey: "joinery.relaypintime.5") }
        let box = try XCTUnwrap(Mailbox(json: Self.object([
            ("alias_id", .number(5)), ("address", .string("b@x.test")), ("security_level", .string("fortress")), ("own", .bool(true)),
            ("protection_addons", .array([.string("Seal at the relay")])),
        ])))
        XCTAssertTrue(box.isFortress && box.own && box.protectionAddons.contains("Seal at the relay"))
        let relay = Curve25519.Signing.PrivateKey()
        let identity = relay.publicKey.rawRepresentation.base64EncodedString()
        for signsOut in [true, false] {
            let (s, w, pub, _) = try work()
            Net.reply = { r in
                guard r.url!.lastPathComponent == "relay_seal_target" else {
                    return Self.object([("set_up", .bool(true)), ("public_key", .string(pub)), ("held_by_this_device", .bool(true)),
                                        ("device_linked", .bool(true))])
                }
                let statement = Self.object([
                    ("relay_identity_public_key", .string(identity)), ("recipient", .string("b@x.test")), ("key_scope", .string("mail")),
                    ("key_kind", .string("client")), ("public_key", .string(pub)),
                    ("challenge", .string(Self.body(r)?["challenge"]?.stringValue ?? "")),
                ]).encoded()
                let signature = try! relay.signature(for: Data((FortressWork.sealTargetPrefix + statement).utf8)).base64EncodedString()
                if signsOut { Self.meanwhile { s.signOutHere() } }
                return Self.object([
                    ("relay_answer", .string(Self.object([("statement", .string(statement)), ("signature", .string(signature))]).encoded())),
                    ("relay_identity_public_key", .string(identity)), ("pin", .null),
                ])
            }
            await w.checkRelayPins(mailboxes: [box])
            XCTAssertEqual(notes.string(forKey: note), signsOut ? nil : identity, "signed out meanwhile: \(signsOut)")
            XCTAssertNil(w.relayAlarm)
        }
    }
}
