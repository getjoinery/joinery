import XCTest
@testable import JoineryKit

/// What must not leave the phone, or stay on it: a key sent on by a redirect,
/// an address of another app's, a downloaded file after its sheet closed, and
/// an account's secrets after sign-out.
@MainActor
final class NothingLeavesTests: XCTestCase {

    /// A site that sends every request on to another host, and a host there
    /// that would answer it.
    final class Redirecting: URLProtocol {
        nonisolated(unsafe) static var status = 302
        nonisolated(unsafe) static var asked: [(host: String, key: String?)] = []
        override class func canInit(with request: URLRequest) -> Bool { true }
        override class func canonicalRequest(for request: URLRequest) -> URLRequest { request }
        override func startLoading() {
            let url = request.url!
            Self.asked.append((url.host ?? "", request.value(forHTTPHeaderField: "secret-key")))
            let body = Data(#"{"success":true,"data":{}}"#.utf8)
            if url.host == "site.test" {
                let to = URL(string: "https://elsewhere.test/take")!
                let r = HTTPURLResponse(url: url, statusCode: Self.status, httpVersion: "HTTP/1.1",
                                        headerFields: ["Location": to.absoluteString])!
                var next = request
                next.url = to
                client?.urlProtocol(self, wasRedirectedTo: next, redirectResponse: r)
                client?.urlProtocol(self, didReceive: r, cacheStoragePolicy: .notAllowed)
            } else {
                let r = HTTPURLResponse(url: url, statusCode: 200, httpVersion: "HTTP/1.1", headerFields: nil)!
                client?.urlProtocol(self, didReceive: r, cacheStoragePolicy: .notAllowed)
            }
            client?.urlProtocol(self, didLoad: body)
            client?.urlProtocolDidFinishLoading(self)
        }
        override func stopLoading() {}
    }

    override func setUp() async throws { WebStore.remove = {} }

    private func client() -> APIClient {
        let cfg = URLSessionConfiguration.ephemeral
        cfg.protocolClasses = [Redirecting.self]
        let c = APIClient(config: JoineryConfig(baseURL: URL(string: "https://site.test")!, clientApp: "t",
                                                clientVersion: "0", appName: "T"),
                          urlSession: URLSession(configuration: cfg))
        c.setCredentials(APICredentials(publicKey: "pub", secretKey: "sec"))
        return c
    }

    func testARedirectIsNotFollowedAndIsNoAnswer() async {
        let c = client()
        for status in [301, 302, 303, 307, 308] {
            Redirecting.status = status
            Redirecting.asked = []
            for call in [{ _ = try await c.request("GET", "/api/v1/auth/session") },
                         { _ = try await c.submitMultipart("x", fields: [(key: "a", value: "b")], files: []) }] as [() async throws -> Void] {
                do {
                    try await call()
                    XCTFail("a redirect (\(status)) was taken for an answer")
                } catch JoineryAPIError.server(let type, _, let got) {
                    XCTAssertEqual(type, "Redirected")
                    XCTAssertEqual(got, status)
                } catch { XCTFail("\(error)") }
            }
            XCTAssertEqual(Redirecting.asked.map(\.host), ["site.test", "site.test"], "the other host is never asked (\(status))")
        }
    }

    func testOnlyWebMailAndPhoneAddressesLeaveTheApp() {
        for ok in ["https://a.test/", "HTTP://a.test/", "mailto:a@b.test", "tel:+15551234"] {
            XCTAssertTrue(OutsideLinks.allowed(URL(string: ok)!), ok)
        }
        for no in ["otherapp://x", "file:///etc/passwd", "itms-services://?action=x", "sms:+1555", "/relative"] {
            XCTAssertFalse(OutsideLinks.allowed(URL(string: no)!), no)
        }
    }

    func testAFileIsGoneWhenItsSheetClosesAndAllAtSignOut() throws {
        let there = { (u: URL) in FileManager.default.fileExists(atPath: u.path) }
        let a = try OpenedFiles.write(Data("a".utf8), name: "report/2027.pdf")
        let b = try OpenedFiles.place(for: "b.zip", protection: .completeUnlessOpen)
        try Data("b".utf8).write(to: b)
        XCTAssertEqual(a.lastPathComponent, "report_2027.pdf")
        XCTAssertEqual(try OpenedFiles.place(for: "..").lastPathComponent, "attachment")
        OpenedFiles.remove(a)
        XCTAssertFalse(there(a.deletingLastPathComponent()))
        XCTAssertTrue(there(b), "another one's sheet may be open")
        let elsewhere = FileManager.default.temporaryDirectory.appendingPathComponent("keep-\(UUID().uuidString)")
        try Data("k".utf8).write(to: elsewhere)
        OpenedFiles.remove(elsewhere)
        XCTAssertTrue(there(elsewhere), "only its own files")
        try FileManager.default.removeItem(at: elsewhere)
        // A second download took the first one's sheet over: the one on screen stays.
        var shared = [try OpenedFiles.write(Data("c".utf8), name: "c"), b]
        let c = shared[0]
        OpenedFiles.sheetClosed(&shared, showing: b)
        XCTAssertFalse(there(c))
        XCTAssertTrue(there(b))
        XCTAssertEqual(shared, [b])
        OpenedFiles.sheetClosed(&shared, showing: nil)
        XCTAssertFalse(there(b))
        XCTAssertEqual(shared, [])
        let old = FileManager.default.temporaryDirectory.appendingPathComponent("JoineryDownloads-\(UUID().uuidString)")
        try FileManager.default.createDirectory(at: old, withIntermediateDirectories: true)
        let d = try OpenedFiles.write(Data("d".utf8), name: "d")
        OpenedFiles.removeAll()
        XCTAssertFalse(there(d))
        XCTAssertFalse(there(old), "and what an earlier version left")
    }

    func testSignOutLeavesNoSecretOfTheAccount() async throws {
        let keys = DeviceKeyStore(service: "leaves", protection: .plain, items: MemoryBackend())
        let device = try keys.devicePublicKey()
        try keys.storeVaultSecret(Data(repeating: 9, count: 32), scope: "mail")
        try keys.storeSecret(Data("sk-ai".utf8), name: "deviceai.key")
        let session = SessionController(client: client(), keychain: KeychainStore(items: MemoryBackend()),
                                        deviceKeys: keys, heldKeys: HeldKeys(observeApp: false))
        // No mailbox was opened since the app started, so no screen's own hook runs.
        await session.logout()
        XCTAssertFalse(keys.hasVaultSecret(scope: "mail"))
        XCTAssertNil(keys.secret(name: "deviceai.key", context: nil), "the next account must not send this person's AI key")
        XCTAssertEqual(try keys.devicePublicKey(), device, "the device key stays")
    }

    func testForgettingTheMailKeyForgetsWhatWasKeptBesideIt() throws {
        let keys = DeviceKeyStore(service: "beside", protection: .plain, items: MemoryBackend())
        _ = try keys.devicePublicKey()
        try keys.storeVaultSecret(Data(repeating: 9, count: 32), scope: "mail")
        try keys.storeSecret(Data("sk-ai".utf8), name: "deviceai.key")
        let session = SessionController(client: client(), keychain: KeychainStore(items: MemoryBackend()),
                                        deviceKeys: keys, heldKeys: HeldKeys(observeApp: false))
        let vault = DeviceVault.shared(session: session, scope: "mail")
        vault.companions = ["deviceai.key"]
        vault.forget()
        XCTAssertNil(keys.secret(name: "deviceai.key", context: nil))
    }
}
