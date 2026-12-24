import XCTest
@testable import JoineryMailKit
@testable import JoineryKit

/// A send whose draft was sent or deleted from another window or device: the
/// refusal is told apart by its reason, and the compose goes on without that
/// draft.
@MainActor
final class DraftGoneTests: XCTestCase {
    /// Answers `mailbox/send` and `draft_get` with a refusal and `draft_save` with draft 8, and
    /// keeps every body posted.
    final class MailStub: URLProtocol {
        nonisolated(unsafe) static var reason = ""
        nonisolated(unsafe) static var posted: [String] = []
        override class func canInit(with request: URLRequest) -> Bool { true }
        override class func canonicalRequest(for request: URLRequest) -> URLRequest { request }
        override func startLoading() {
            Self.posted.append(Self.text(of: request))
            let asked = ["/mailbox/send", "/mailbox/draft_get"].contains { request.url!.path.hasSuffix($0) }
            let refused = asked && !Self.reason.isEmpty
            let body = refused
                ? #"{"api_version":"1.0","errortype":"ActionError","error":"The server's words.","data":{"reason":"\#(Self.reason)"}}"#
                : #"{"api_version":"1.0","data":{"sent":true,"draft_id":8,"attachments":[]}}"#
            let r = HTTPURLResponse(url: request.url!, statusCode: refused ? 422 : 200, httpVersion: nil,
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

    private func api() -> MailAPI {
        MailStub.posted = []
        let cfg = URLSessionConfiguration.ephemeral
        cfg.protocolClasses = [MailStub.self]
        return MailAPI(client: APIClient(config: JoineryConfig(baseURL: URL(string: "https://example.invalid")!,
                                                               clientApp: "t", clientVersion: "0", appName: "T"),
                                         urlSession: URLSession(configuration: cfg)))
    }

    private func refusal(_ reason: String, attachments: [MailOutgoingAttachment] = []) async -> Error? {
        MailStub.reason = reason
        do {
            _ = try await api().send(mode: .new, aliasID: 3, to: "you@example.test", cc: "", subject: "S",
                                     body: "B", attachments: attachments, draftID: 7)
            return nil
        } catch {
            return error
        }
    }

    func testOnlyASentOrDeletedDraftIsGone() async throws {
        let file = MailOutgoingAttachment(filename: "r.pdf", mimeType: "application/pdf", data: Data([1]))
        for reason in ["draft_sent", "draft_gone"] {
            for files in [[], [file]] {
                let error = await refusal(reason, attachments: files)
                XCTAssertEqual(try DraftGone(XCTUnwrap(error))?.text, "The server's words.", reason)
            }
        }
        let sending = await refusal("draft_sending")
        XCTAssertNil(try DraftGone(XCTUnwrap(sending)), "a draft being sent keeps its id")
        XCTAssertEqual((sending as? JoineryAPIError)?.displayMessage, "The server's words.")
        XCTAssertNil(DraftGone(JoineryAPIError.validation(message: "Add a recipient.", fieldErrors: [:])))
        XCTAssertNil(DraftGone(JoineryAPIError.malformedResponse))
    }

    func testTheNoticeNamesTheFilesOnlyThatDraftHeld() async throws {
        let error = await refusal("draft_gone")
        let gone = try XCTUnwrap(DraftGone(XCTUnwrap(error)))
        XCTAssertEqual(gone.notice(lost: []),
                       "The server's words. What you typed is still here: press Send again to send it as a new message.")
        XCTAssertEqual(gone.notice(lost: ["a.pdf", "b.png"]),
                       "The server's words. What you typed is still here: press Send again to send it as a new message. First attach again: a.pdf, b.png.")
    }

    func testADraftWhoseFilesCannotBeFetchedIsAskedAfter() async throws {
        let draft = DraftSession(api: api(), fortress: nil, isFortress: true, draftID: 7)
        for reason in ["draft_sent", "draft_gone"] {
            MailStub.reason = reason
            let error = await draft.goneDraft(7)
            XCTAssertEqual(try DraftGone(XCTUnwrap(error))?.text, "The server's words.", reason)
        }
        MailStub.reason = "draft_sending"
        let sending = await draft.goneDraft(7)
        XCTAssertNil(sending, "a refusal that is not about a lost draft says nothing")
        MailStub.reason = ""
        let there = await draft.goneDraft(7)
        XCTAssertNil(there, "nor does a draft that is still there")
    }

    func testTheNextSaveMakesANewDraftAndTheNextSendNamesNone() async throws {
        MailStub.reason = ""
        let api = api()
        var c = DraftContent(aliasID: 3, mode: .new, sourceID: nil)
        c.body = "What was typed"
        let old = DraftSession(api: api, fortress: nil, isFortress: false, draftID: 7)
        try await old.save(c)
        XCTAssertTrue(MailStub.posted[0].contains("name=\"draft_id\"\r\n\r\n7\r\n"))

        let next = DraftSession(api: api, fortress: nil, isFortress: false)
        _ = try await api.send(mode: .new, aliasID: 3, to: "you@example.test", cc: "", subject: "S", body: c.body,
                               draftID: next.draftID)
        XCTAssertFalse(MailStub.posted[1].contains("draft_id"))
        try await next.save(c)
        XCTAssertFalse(MailStub.posted[2].contains("draft_id"))
        XCTAssertTrue(MailStub.posted[2].contains("What was typed"))
        XCTAssertEqual(next.draftID, 8)
    }
}
