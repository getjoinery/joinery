import XCTest
@testable import JoineryAIChatKit
@testable import JoineryKit

/// What waits for the person in a chat: the cards come after a turn, an answer
/// goes to ai_action_resolve, and the chat goes on by itself once the last card
/// that brings something back has been answered. The server is a stand-in that
/// keeps its own pending list.
@MainActor
final class ChatQueuedActionsTests: XCTestCase {
    final class ChatStub: URLProtocol {
        /// (action id, whether the chat goes on once it is approved)
        nonisolated(unsafe) static var pending: [(id: Int, continues: Bool)] = []
        nonisolated(unsafe) static var calls: [(action: String, body: JSONValue)] = []
        nonisolated(unsafe) static var loseNextAnswer = false
        nonisolated(unsafe) static var vaultLocked = false
        nonisolated(unsafe) static var nextStatus = "approved"

        static func reset(_ waiting: [(id: Int, continues: Bool)]) {
            pending = waiting; calls = []; loseNextAnswer = false; vaultLocked = false; nextStatus = "approved"
        }
        static func count(_ action: String) -> Int { calls.filter { $0.action == action }.count }
        static var goOns: Int {
            calls.filter { $0.action == "chat_send" && $0.body["continue"]?.boolValue == true }.count
        }

        override class func canInit(with request: URLRequest) -> Bool { true }
        override class func canonicalRequest(for request: URLRequest) -> URLRequest { request }
        override func stopLoading() {}

        override func startLoading() {
            let action = request.url!.lastPathComponent
            let body = (try? JSONValue.parse(Self.data(of: request))) ?? .null
            Self.calls.append((action, body))
            guard let answer = Self.answer(action, body) else {
                client?.urlProtocol(self, didFailWithError: URLError(.timedOut))
                return
            }
            let r = HTTPURLResponse(url: request.url!, statusCode: 200, httpVersion: nil,
                                    headerFields: ["Content-Type": "application/json"])!
            client?.urlProtocol(self, didReceive: r, cacheStoragePolicy: .notAllowed)
            client?.urlProtocol(self, didLoad: Data(#"{"api_version":"1.0","data":\#(answer)}"#.utf8))
            client?.urlProtocolDidFinishLoading(self)
        }

        private static func card(_ id: Int, _ continues: Bool, _ status: String) -> String {
            #"{"action_id":\#(id),"status":"\#(status)","locked":false,"facts":["Do \#(id)"],"fields":null,"why":null,"#
                + #""model_note":"","continues":\#(continues),"conversation_id":29,"#
                + #""result":\#(status == "pending" ? "null" : "\"Result \(id)\"")}"#
        }

        /// nil loses the answer after the server has done its part.
        private static func answer(_ action: String, _ body: JSONValue) -> String? {
            switch action {
            case "ai_actions_list":
                return #"{"actions":[\#(pending.map { card($0.id, $0.continues, "pending") }.joined(separator: ","))]}"#
            case "ai_action_resolve":
                let id = body["action_id"]?.intValue ?? 0
                let continues = pending.first { $0.id == id }?.continues ?? false
                pending.removeAll { $0.id == id }
                if loseNextAnswer { loseNextAnswer = false; return nil }
                let status = body["resolution"]?.stringValue == "approve" ? nextStatus : "declined"
                return #"{"card":\#(card(id, continues, status)),"pending_count":\#(pending.count)}"#
            case "chat_send":
                return vaultLocked
                    ? #"{"locked":true,"conversation_id":29,"message":"Unlock your vault to continue this protected chat."}"#
                    : #"{"conversation_id":29,"message_id":90,"is_new":false,"title":"Jigs","user_message":null,"status":"running"}"#
            case "chat_poll":
                return #"{"status":"complete","message":{"id":90,"role":"assistant","content":"The page says 12 mm.","status":"complete"}}"#
            case "chat_thread":
                return #"{"conversation":{"id":29,"title":"Jigs"},"messages":[{"id":80,"role":"assistant","content":"I asked.","status":"complete"}]}"#
            default:
                return nil
            }
        }

        private static func data(of request: URLRequest) -> Data {
            guard let stream = request.httpBodyStream else { return request.httpBody ?? Data() }
            stream.open()
            defer { stream.close() }
            var data = Data()
            var buffer = [UInt8](repeating: 0, count: 4096)
            while true {
                let n = stream.read(&buffer, maxLength: buffer.count)
                if n <= 0 { break }
                data.append(buffer, count: n)
            }
            return data
        }
    }

    private func chat(_ waiting: [(id: Int, continues: Bool)]) async -> ChatThreadStore {
        ChatStub.reset(waiting)
        let cfg = URLSessionConfiguration.ephemeral
        cfg.protocolClasses = [ChatStub.self]
        let client = APIClient(config: JoineryConfig(baseURL: URL(string: "https://site.example")!,
                                                     clientApp: "t", clientVersion: "0", appName: "T"),
                               urlSession: URLSession(configuration: cfg))
        let store = ChatThreadStore(api: ChatAPI(client: client), conversationID: 29, title: "Jigs")
        await store.load()
        return store
    }

    private func until(_ what: String, _ condition: () -> Bool) async throws {
        for _ in 0..<1000 {
            if condition() { return }
            try await Task.sleep(nanoseconds: 10_000_000)
        }
        XCTFail("never: \(what)")
    }

    func testAnOpenedChatShowsItsCardsAndADeclineRunsNothing() async throws {
        let store = await chat([(5, true)])
        XCTAssertEqual(store.queued.map(\.id), [5])
        XCTAssertEqual(store.queued.first?.headline, "Do 5")

        await store.resolve(store.queued[0], approve: false)
        XCTAssertTrue(store.queued.isEmpty)
        XCTAssertEqual(store.queuedNotice, "Declined — nothing was run.")
        XCTAssertEqual(ChatStub.calls.last { $0.action == "ai_action_resolve" }?.body["resolution"]?.stringValue, "decline")
        XCTAssertEqual(ChatStub.goOns, 0)
    }

    func testTheChatGoesOnOnceTheLastWebCardIsAnswered() async throws {
        let store = await chat([(5, true), (6, true), (7, false)])
        await store.resolve(store.queued[0], approve: true)
        XCTAssertEqual(ChatStub.goOns, 0, "a second page still waits")
        XCTAssertEqual(store.queuedNotice, "Approved — done. Result 5")

        await store.resolve(store.queued[0], approve: true)
        XCTAssertEqual(ChatStub.goOns, 1, "a card that brings nothing back holds nothing up")
        try await until("the answer arrives") { store.messages.last?.content == "The page says 12 mm." }
        let sent = try XCTUnwrap(ChatStub.calls.last { $0.action == "chat_send" }?.body)
        XCTAssertEqual(sent["conversation_id"]?.intValue, 29)
        XCTAssertNil(sent["message"], "no message of the person's is sent")
        try await until("the cards are read again after the turn") { ChatStub.count("ai_actions_list") >= 4 }
        XCTAssertEqual(store.queued.map(\.id), [7])
        XCTAssertEqual(ChatStub.goOns, 1)
    }

    func testAFailedCallGoesOnTooAndAWriteDoesNot() async throws {
        let store = await chat([(5, true)])
        ChatStub.nextStatus = "failed"
        await store.resolve(store.queued[0], approve: true)
        XCTAssertEqual(ChatStub.goOns, 1, "the model reads why it failed")
        try await until("the turn ends") { !store.isTurnRunning }

        let write = await chat([(5, false)])
        await write.resolve(write.queued[0], approve: true)
        XCTAssertEqual(write.queuedNotice, "Approved — done. Result 5")
        XCTAssertEqual(ChatStub.goOns, 0)
    }

    func testAnAnswerLostOnTheWayBackIsReadFromTheList() async throws {
        let store = await chat([(5, true)])
        ChatStub.loseNextAnswer = true
        await store.resolve(store.queued[0], approve: true)
        XCTAssertEqual(ChatStub.goOns, 1, "the card is gone, so it ran and the chat goes on")
        XCTAssertNil(store.resolvingID)
    }

    func testALockedVaultIsSaidInWordsAndTheChatStaysUsable() async throws {
        let store = await chat([(5, true)])
        ChatStub.vaultLocked = true
        await store.resolve(store.queued[0], approve: true)
        XCTAssertEqual(store.messages.last?.status, .failed)
        XCTAssertEqual(store.messages.last?.error, "Unlock your vault to continue this protected chat.")
        XCTAssertFalse(store.isSending)
        await store.refreshQueued()
        XCTAssertEqual(ChatStub.goOns, 1, "it does not try again by itself")
    }
}
