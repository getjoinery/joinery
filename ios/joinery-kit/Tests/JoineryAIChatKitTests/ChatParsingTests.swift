import XCTest
@testable import JoineryAIChatKit
@testable import JoineryKit

/// Model parsing over captured API envelopes: the native chat surface must read
/// the joinery_ai/chat_* action responses exactly as the server emits them.
final class ChatParsingTests: XCTestCase {

    /// Load a captured envelope and return its `data` node.
    private func fixture(_ name: String) throws -> JSONValue {
        let url = try XCTUnwrap(
            Bundle.module.url(forResource: "Fixtures/\(name).json", withExtension: nil)
                ?? Bundle.module.url(forResource: "\(name).json", withExtension: nil, subdirectory: "Fixtures"),
            "missing fixture \(name).json")
        let envelope = try JSONValue.parse(Data(contentsOf: url))
        return try XCTUnwrap(envelope["data"], "fixture \(name) has no data")
    }

    func testThreadParsesConversationAndTurns() throws {
        let payload = try XCTUnwrap(ChatThreadPayload(data: fixture("chat_thread")))

        XCTAssertEqual(payload.conversation.id, 29)
        XCTAssertEqual(payload.conversation.title, "Dovetail guide")
        XCTAssertTrue(payload.conversation.pinned)
        XCTAssertEqual(payload.conversation.model, "accounts/fireworks/models/glm-5p2")
        XCTAssertEqual(payload.conversation.usageLabel, "1,565 tokens used · ~$0.0051")

        XCTAssertEqual(payload.messages.count, 3)

        let user = payload.messages[0]
        XCTAssertEqual(user.role, .user)
        XCTAssertEqual(user.status, .complete)

        let assistant = payload.messages[1]
        XCTAssertEqual(assistant.role, .assistant)
        XCTAssertTrue(assistant.content.contains("Dovetail"))
        XCTAssertEqual(assistant.costLabel, "~$0.0051")
        XCTAssertEqual(assistant.toolCalls.count, 1)
        XCTAssertEqual(assistant.toolCalls.first?.name, "web_search")
        XCTAssertEqual(assistant.toolCalls.first?.durationMs, 412)
        XCTAssertFalse(assistant.toolCalls.first?.isError ?? true)
    }

    func testWaitingActionsParse() throws {
        let cards = (try fixture("ai_actions_list")["actions"]?.arrayValue ?? []).compactMap { ChatQueuedAction(data: $0) }
        XCTAssertEqual(cards.map(\.id), [412, 411, 410, 409])

        let page = cards[0]   // facts as lines: the first is the headline
        XCTAssertEqual(page.headline, "Fetch a web page from example.com")
        XCTAssertEqual(page.facts, ["URL: https://example.com/dovetail/jigs?size=12"])
        XCTAssertTrue(page.why.hasPrefix("This chat holds content of yours"))
        XCTAssertEqual(page.modelNote, "The page lists the jig sizes you asked about.")
        XCTAssertTrue(page.continues)
        XCTAssertFalse(page.locked)

        let entry = cards[1]  // labelled fields: the lines would say it twice
        XCTAssertEqual(entry.kicker, "Add to your calendar")
        XCTAssertEqual(entry.headline, "Workshop")
        XCTAssertTrue(entry.facts.isEmpty)
        XCTAssertEqual(entry.fields.map(\.label), ["When", "Where", "Notes"])
        XCTAssertEqual(entry.fields[2].display, "clamp")
        XCTAssertEqual(entry.why, "")
        XCTAssertFalse(entry.continues)

        XCTAssertTrue(cards[3].locked)
        XCTAssertEqual(cards[3].headline, "")
    }

    func testListParses() throws {
        let data = try fixture("chat_list")
        let conversations = (data["conversations"]?.arrayValue ?? []).compactMap { ChatConversation(data: $0) }
        XCTAssertEqual(conversations.count, 3)
        XCTAssertEqual(conversations.first?.id, 29)
        XCTAssertTrue(conversations.first?.pinned ?? false)
        XCTAssertFalse(conversations[1].pinned)
    }

    func testSendResultParsesPollHandle() throws {
        let result = try XCTUnwrap(ChatSendResult(data: fixture("chat_send")))
        XCTAssertEqual(result.conversationID, 44)
        XCTAssertEqual(result.messageID, 86)
        XCTAssertTrue(result.isNew)
        XCTAssertEqual(result.status, .running)
        XCTAssertNil(result.assistantMessage)          // async path: no finished turn yet
        XCTAssertEqual(result.userMessage?.role, .user)
        XCTAssertEqual(result.userMessage?.content, "Reply with exactly: SPAWN OK")
    }

    func testPollCompleteParsesFinishedTurn() throws {
        let result = try XCTUnwrap(ChatPollResult(data: fixture("chat_poll_complete")))
        XCTAssertEqual(result.status, .complete)
        XCTAssertEqual(result.usageLabel, "543 tokens used")
        let message = try XCTUnwrap(result.message)
        XCTAssertEqual(message.id, 86)
        XCTAssertEqual(message.content, "SPAWN OK")
        XCTAssertEqual(message.status, .complete)
    }

    func testStatusDefaultsToComplete() {
        XCTAssertEqual(ChatStatus(nil), .complete)
        XCTAssertEqual(ChatStatus("bogus"), .complete)
        XCTAssertEqual(ChatStatus("running"), .running)
        XCTAssertEqual(ChatStatus("failed"), .failed)
    }

    // MARK: Attachments

    func testMessageParsesAttachments() throws {
        let data = JSONValue.object([
            (key: "id", value: .number(500)),
            (key: "role", value: .string("user")),
            (key: "content", value: .string("See attached")),
            (key: "attachments", value: .array([
                .object([
                    (key: "file_id", value: .number(12)),
                    (key: "name", value: .string("statement.pdf")),
                    (key: "category", value: .string("pdf")),
                    (key: "image_url", value: .string("")),
                ]),
                .object([
                    (key: "file_id", value: .number(13)),
                    (key: "name", value: .string("chart.png")),
                    (key: "category", value: .string("image")),
                    (key: "image_url", value: .string("/uploads/chart.png?expires=1&sig=ab")),
                ]),
            ])),
        ])
        let message = try XCTUnwrap(ChatMessage(data: data))
        XCTAssertEqual(message.attachments.count, 2)
        XCTAssertEqual(message.attachments[0].category, "pdf")
        XCTAssertFalse(message.attachments[0].isImage)          // no image_url → chip
        XCTAssertTrue(message.attachments[1].isImage)
        XCTAssertEqual(message.attachments[1].name, "chart.png")
    }

    // MARK: Turn activity (specs/ai_chat_turn_activity.md)

    func testPollResultParsesActivityExtras() throws {
        let data = JSONValue.object([
            (key: "status", value: .string("running")),
            (key: "partial_text", value: .string("")),
            (key: "activity", value: .string("Waiting for glm-5p2…")),
            (key: "running_seconds", value: .number(160)),
        ])
        let result = try XCTUnwrap(ChatPollResult(data: data))
        XCTAssertEqual(result.activity, "Waiting for glm-5p2…")
        XCTAssertEqual(result.runningSeconds, 160)
    }

    func testPollResultToleratesMissingActivity() throws {
        // Older servers omit the fields — the running tick still parses.
        let data = JSONValue.object([
            (key: "status", value: .string("running")),
            (key: "partial_text", value: .string("Hi")),
        ])
        let result = try XCTUnwrap(ChatPollResult(data: data))
        XCTAssertEqual(result.activity, "")
        XCTAssertNil(result.runningSeconds)
    }

    func testRunningMessageParsesActivityExtras() throws {
        let data = JSONValue.object([
            (key: "id", value: .number(7)),
            (key: "role", value: .string("assistant")),
            (key: "status", value: .string("running")),
            (key: "activity", value: .string("Running tool: web_search…")),
            (key: "running_seconds", value: .number(12)),
        ])
        let message = try XCTUnwrap(ChatMessage(data: data))
        XCTAssertEqual(message.activity, "Running tool: web_search…")
        XCTAssertEqual(message.runningSeconds, 12)
    }

    func testElapsedFormatting() {
        XCTAssertEqual(MessageRow.formatElapsed(5), "5s")
        XCTAssertEqual(MessageRow.formatElapsed(160), "2m 40s")
        XCTAssertEqual(MessageRow.formatElapsed(-3), "0s")
    }

    func testSendResultParsesAttachmentWarning() {
        let data = JSONValue.object([
            (key: "message_id", value: .number(90)),
            (key: "conversation_id", value: .number(44)),
            (key: "status", value: .string("running")),
            (key: "attachment_warning", value: .string("Couldn’t send “x.pdf”.")),
        ])
        let result = ChatSendResult(data: data)
        XCTAssertEqual(result?.attachmentWarning, "Couldn’t send “x.pdf”.")
    }

    func testMultipartBodyEncodesFieldsAndFiles() {
        let file = MultipartFile(
            field: "attachments[]",
            filename: "a\"b.pdf",                                // embedded quote
            mimeType: "application/pdf",
            data: Data([0x25, 0x50, 0x44, 0x46]))               // %PDF
        let body = APIClient.multipartBody(
            boundary: "B",
            fields: [(key: "message", value: "hi")],
            files: [file])
        let text = String(decoding: body, as: UTF8.self)

        XCTAssertTrue(text.contains("--B\r\n"))
        XCTAssertTrue(text.contains("Content-Disposition: form-data; name=\"message\"\r\n\r\nhi\r\n"))
        XCTAssertTrue(text.contains("name=\"attachments[]\"; filename=\"a'b.pdf\""))  // quote sanitized
        XCTAssertTrue(text.contains("Content-Type: application/pdf"))
        XCTAssertTrue(text.contains("%PDF"))
        XCTAssertTrue(text.hasSuffix("--B--\r\n"))
    }
}
