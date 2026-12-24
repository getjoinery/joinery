import XCTest
@testable import JoineryKit

/// The two server gates around an app session (docs/api.md § auth/login,
/// § auth/session, error table): a second factor asked at sign-in (401/429
/// `SecondFactorRequired` + `totp_code`), and a held account (403
/// `AccountHold`, `auth/session` `hold`). The Android kit's SignInGatesTest is
/// the same list.
@MainActor
final class SignInGatesTests: XCTestCase {

    // MARK: A scripted server

    /// Answers each request with the next reply queued for its path; keeps the bodies.
    final class Script: URLProtocol {
        nonisolated(unsafe) static var replies: [String: [(Int, String)]] = [:]
        nonisolated(unsafe) static var bodies: [(path: String, body: String)] = []
        override class func canInit(with request: URLRequest) -> Bool { true }
        override class func canonicalRequest(for request: URLRequest) -> URLRequest { request }
        override func startLoading() {
            let path = request.url!.path
            Self.bodies.append((path, Self.text(of: request)))
            var queue = Self.replies[path] ?? []
            let (status, body) = queue.isEmpty
                ? (500, #"{"errortype":"TransactionError","error":"unscripted"}"#) : queue.removeFirst()
            Self.replies[path] = queue
            let r = HTTPURLResponse(url: request.url!, statusCode: status, httpVersion: nil,
                                    headerFields: ["Content-Type": "application/json"])!
            client?.urlProtocol(self, didReceive: r, cacheStoragePolicy: .notAllowed)
            client?.urlProtocol(self, didLoad: Data(body.utf8))
            client?.urlProtocolDidFinishLoading(self)
        }
        override func stopLoading() {}

        private static func text(of request: URLRequest) -> String {
            guard let stream = request.httpBodyStream else {
                return String(decoding: request.httpBody ?? Data(), as: UTF8.self)
            }
            stream.open()
            defer { stream.close() }
            var data = Data()
            var buffer = [UInt8](repeating: 0, count: 4096)
            while true {
                let n = stream.read(&buffer, maxLength: buffer.count)
                if n <= 0 { break }
                data.append(buffer, count: n)
            }
            return String(decoding: data, as: UTF8.self)
        }
    }

    private static let user = #""user_id":7,"first_name":"Ann","last_name":"Lee","display_name":"Ann Lee","email":"ann@example.test","permission":0"#
    private static let minted = #"{"success":true,"data":{"public_key":"pub","secret_key":"sec","user":{\#(user)}}}"#
    private static let free = #"{"success":true,"data":{\#(user),"hold":null}}"#
    private static func held(_ owed: String, _ settle: String) -> String {
        #"{"success":true,"data":{\#(user),"hold":{"owed":"\#(owed)","settle":"\#(settle)"}}}"#
    }
    private static func refused(_ reason: String) -> String {
        #"{"errortype":"SecondFactorRequired","error":"The server's words.","data":{"reason":"\#(reason)"}}"#
    }

    private func controller() -> SessionController {
        let cfg = URLSessionConfiguration.ephemeral
        cfg.protocolClasses = [Script.self]
        let client = APIClient(config: JoineryConfig(baseURL: URL(string: "https://example.test")!,
                                                     clientApp: "test-app", clientVersion: "0.0.1", appName: "Test"),
                               urlSession: URLSession(configuration: cfg))
        return SessionController(client: client, keychain: KeychainStore(service: "signin-gates-\(UUID().uuidString)"))
    }

    private func on(_ path: String, _ status: Int, _ body: String) {
        Script.replies["/api/v1/" + path, default: []].append((status, body))
    }

    override func setUp() async throws {
        Script.replies = [:]
        Script.bodies = []
    }

    /// The client's handlers reach the controller through a hop to the main actor.
    private func settles(_ session: SessionController, _ done: (SessionController.State) -> Bool) async {
        for _ in 0..<200 where !done(session.state) { try? await Task.sleep(nanoseconds: 10_000_000) }
    }

    private func isIn(_ state: SessionController.State) -> Bool {
        if case .loggedIn = state { return true }
        return false
    }

    // MARK: Error mapping

    private func map(_ status: Int, _ json: String, authenticated: Bool = false) throws -> JoineryAPIError {
        controller().client.mapError(status: status, envelope: try JSONValue.parse(json), authenticated: authenticated)
    }

    func testOnlyAMissingOrWrongCodeAsksForOne() throws {
        for reason in ["second_factor_required", "second_factor_invalid", "second_factor_used"] {
            let error = try map(401, Self.refused(reason))
            XCTAssertTrue(error.asksForCode, reason)
            XCTAssertEqual(error.reason, reason)
            XCTAssertEqual(error.displayMessage, "The server's words.")
        }
        XCTAssertFalse(try map(429, Self.refused("second_factor_limited")).asksForCode)
        XCTAssertFalse(try map(401, Self.refused("second_factor_unavailable")).asksForCode)
    }

    func testARefusedCodeDoesNotSignOut() throws {
        XCTAssertFalse(SessionController.signsOut(on: try map(401, Self.refused("second_factor_invalid"), authenticated: true)))
    }

    func testAHoldFiresTheHandlerOnlyForAKey() throws {
        let client = controller().client
        nonisolated(unsafe) var seen: [String] = []
        client.accountHoldHandler = { owed, settle, _ in seen.append(owed + settle) }
        let body = try JSONValue.parse(#"{"errortype":"AccountHold","error":"Accept the terms","data":{"owed":"terms","settle":"/terms-accept"}}"#)
        _ = client.mapError(status: 403, envelope: body, authenticated: false)
        XCTAssertEqual(seen, [])
        guard case .accountHold(let owed, let settle, let message) = client.mapError(status: 403, envelope: body, authenticated: true) else {
            return XCTFail("a hold was not mapped")
        }
        XCTAssertEqual([owed, settle, message], ["terms", "/terms-accept", "Accept the terms"])
        XCTAssertEqual(seen, ["terms/terms-accept"])
    }

    // MARK: Sign-in

    func testCodeIsAskedThenSentWithTheSameSignIn() async throws {
        on("auth/login", 401, Self.refused("second_factor_required"))
        on("auth/login", 200, Self.minted)
        on("auth/session", 200, Self.free)
        let session = controller()
        do {
            try await session.login(email: "ann@example.test", password: "pw", deviceLabel: "phone")
            XCTFail("a sign-in that owes a code went through")
        } catch let error as JoineryAPIError {
            XCTAssertTrue(error.asksForCode)
        }
        XCTAssertFalse(Script.bodies[0].body.contains("totp_code"))
        XCTAssertNil(session.client.credentials)

        try await session.login(email: "ann@example.test", password: "pw", deviceLabel: "phone", totpCode: " 123456 ")
        XCTAssertTrue(Script.bodies[1].body.contains(#""totp_code":"123456""#), Script.bodies[1].body)
        XCTAssertTrue(isIn(session.state))
    }

    func testASignInWhoseSummaryCannotBeFetchedStillEnters() async throws {
        on("auth/login", 200, Self.minted)
        let session = controller()
        try await session.login(email: "ann@example.test", password: "pw", deviceLabel: "phone")
        guard case .loggedIn(let user) = session.state else { return XCTFail("\(session.state)") }
        XCTAssertEqual(user.displayName, "Ann Lee")
    }

    // MARK: Holds

    func testAHeldAccountShowsTheSettlingPageAndEntersOnceSettled() async throws {
        on("auth/login", 200, Self.minted)
        on("auth/session", 200, Self.held("terms", "/terms-accept"))
        on("auth/session", 200, Self.held("terms", "/terms-accept"))
        on("auth/session", 200, Self.free)
        let session = controller()
        try await session.login(email: "ann@example.test", password: "pw", deviceLabel: "phone")
        let hold = SessionController.State.held(owed: "terms", settle: "/terms-accept",
                                                message: "Please accept the terms to continue.")
        XCTAssertEqual(session.state, hold)
        await session.checkHold()
        XCTAssertEqual(session.state, hold)
        await session.checkHold()
        XCTAssertTrue(isIn(session.state))
    }

    func testASettledPasswordChangeReturnsToSignIn() async throws {
        on("auth/login", 200, Self.minted)
        on("auth/session", 200, Self.held("password_change", "/change-password-required"))
        // The password change revoked every session key, this one too.
        on("auth/session", 401, #"{"errortype":"AuthenticationError","error":"Invalid key","data":{}}"#)
        let session = controller()
        try await session.login(email: "ann@example.test", password: "pw", deviceLabel: "phone")
        await session.checkHold()
        await settles(session) { $0 == .loggedOut }
        XCTAssertEqual(session.state, .loggedOut)
        XCTAssertNil(session.client.credentials)
    }

    func testAHoldMetMidSessionSwitchesToTheSettlingPage() async throws {
        on("auth/login", 200, Self.minted)
        on("auth/session", 200, Self.free)
        on("app/navigation", 403, #"{"errortype":"AccountHold","error":"Choose a new password","data":{"owed":"password_change","settle":"/change-password-required"}}"#)
        let session = controller()
        try await session.login(email: "ann@example.test", password: "pw", deviceLabel: "phone")
        XCTAssertTrue(isIn(session.state))
        _ = try? await session.client.request("GET", "/api/v1/app/navigation")
        await settles(session) { !self.isIn($0) }
        XCTAssertEqual(session.state, .held(owed: "password_change", settle: "/change-password-required",
                                            message: "Choose a new password"))
    }

    func testEveryHoldHasWords() {
        XCTAssertTrue(SessionController.holdMessage("second_factor").contains("second sign-in step"))
        XCTAssertEqual(AccountHoldView.title("second_factor"), "Security")
        XCTAssertFalse(SessionController.holdMessage("something_new").isEmpty)
        XCTAssertFalse(AccountHoldView.title("something_new").isEmpty)
    }
}
