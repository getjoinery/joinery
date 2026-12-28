import Foundation
import JoineryKit

/// Thin typed face over the `joinery_ai/chat_*` actions (the native chat
/// surface). Every call rides the app's session key through APIClient;
/// conversations are owner-scoped entirely server-side. Turns run detached on
/// the server, so `send`/`goOn` return a poll handle and `poll` delivers the
/// streaming result — mirroring the web reader's send-then-poll transport.
public struct ChatAPI: Sendable {
    let client: APIClient

    public init(client: APIClient) {
        self.client = client
    }

    /// The caller's conversations, pinned-first then newest, optional search.
    public func list(search: String = "") async throws -> [ChatConversation] {
        var body: [(key: String, value: JSONValue)] = []
        if !search.isEmpty {
            body.append((key: "search", value: .string(search)))
        }
        let envelope = try await client.submitAction("joinery_ai/chat_list", body: .object(body))
        return (envelope["data"]?["conversations"]?.arrayValue ?? []).compactMap { ChatConversation(data: $0) }
    }

    /// One conversation and its turns.
    public func thread(conversationID: Int) async throws -> ChatThreadPayload {
        let envelope = try await client.submitAction("joinery_ai/chat_thread", body: .object([
            (key: "conversation_id", value: .number(Double(conversationID))),
        ]))
        guard let payload = ChatThreadPayload(data: envelope["data"]) else {
            throw JoineryAPIError.malformedResponse
        }
        return payload
    }

    /// Send a message. Omit `conversationID` to start a new conversation, in
    /// which case `seed` carries the control fields the new chat is created with.
    /// When `attachments` is non-empty the call goes out as multipart so the
    /// files reach the server's `$_FILES['attachments']`; otherwise it's a plain
    /// JSON action.
    public func send(message: String, conversationID: Int?, seed: [String: String] = [:],
                     attachments: [ChatOutgoingAttachment] = []) async throws -> ChatSendResult {
        let envelope: JSONValue
        if attachments.isEmpty {
            var body: [(key: String, value: JSONValue)] = [
                (key: "message", value: .string(message)),
            ]
            if let conversationID {
                body.append((key: "conversation_id", value: .number(Double(conversationID))))
            } else {
                for (key, value) in seed.sorted(by: { $0.key < $1.key }) {
                    body.append((key: key, value: .string(value)))
                }
            }
            envelope = try await client.submitAction("joinery_ai/chat_send", body: .object(body))
        } else {
            var fields: [(key: String, value: String)] = [
                (key: "message", value: message),
            ]
            if let conversationID {
                fields.append((key: "conversation_id", value: String(conversationID)))
            } else {
                for (key, value) in seed.sorted(by: { $0.key < $1.key }) {
                    fields.append((key: key, value: value))
                }
            }
            let files = attachments.map {
                MultipartFile(field: "attachments[]", filename: $0.filename, mimeType: $0.mimeType, data: $0.data)
            }
            envelope = try await client.submitMultipart("joinery_ai/chat_send", fields: fields, files: files)
        }
        return try Self.sendResult(envelope)
    }

    /// The model catalog and default control values for the settings sheet.
    public func controls() async throws -> ChatControlsMeta {
        let envelope = try await client.submitAction("joinery_ai/chat_controls", body: .object([]))
        guard let meta = ChatControlsMeta(data: envelope["data"]) else {
            throw JoineryAPIError.malformedResponse
        }
        return meta
    }

    /// Set one control on an existing conversation (string-valued; booleans as
    /// "1"/"0"). Validated server-side against ChatControls.
    public func setControl(conversationID: Int, field: String, value: String) async throws {
        _ = try await client.submitAction("joinery_ai/chat_set_capabilities", body: .object([
            (key: "conversation_id", value: .number(Double(conversationID))),
            (key: "field", value: .string(field)),
            (key: "value", value: .string(value)),
        ]))
    }

    /// One poll tick for a running turn.
    public func poll(messageID: Int) async throws -> ChatPollResult {
        let envelope = try await client.submitAction("joinery_ai/chat_poll", body: .object([
            (key: "message_id", value: .number(Double(messageID))),
        ]))
        guard let result = ChatPollResult(data: envelope["data"]) else {
            throw JoineryAPIError.malformedResponse
        }
        return result
    }

    /// What this conversation proposed and is still waiting for an answer,
    /// newest first.
    public func queuedActions(conversationID: Int) async throws -> [ChatQueuedAction] {
        let envelope = try await client.submitAction("joinery_ai/ai_actions_list", body: .object([
            (key: "conversation_id", value: .number(Double(conversationID))),
            (key: "status", value: .string("pending")),
        ]))
        return (envelope["data"]?["actions"]?.arrayValue ?? []).compactMap { ChatQueuedAction(data: $0) }
    }

    /// Answer one waiting action. An approved one runs inside this call, as the
    /// person; the card comes back with what became of it.
    public func resolveAction(_ actionID: Int, approve: Bool) async throws -> ChatQueuedAction {
        let envelope = try await client.submitAction("joinery_ai/ai_action_resolve", body: .object([
            (key: "action_id", value: .number(Double(actionID))),
            (key: "resolution", value: .string(approve ? "approve" : "decline")),
        ]))
        guard let card = ChatQueuedAction(data: envelope["data"]?["card"]) else {
            throw JoineryAPIError.malformedResponse
        }
        return card
    }

    /// Start the turn that reads what an approved action brought back: a send
    /// with no message of the person's.
    public func goOn(conversationID: Int) async throws -> ChatSendResult {
        try Self.sendResult(await client.submitAction("joinery_ai/chat_send", body: .object([
            (key: "conversation_id", value: .number(Double(conversationID))),
            (key: "continue", value: .bool(true)),
        ])))
    }

    /// A protected chat whose vault is locked starts no turn: the server says so
    /// in words, which the caller shows.
    private static func sendResult(_ envelope: JSONValue) throws -> ChatSendResult {
        let data = envelope["data"]
        if data?["locked"]?.boolValue == true {
            throw JoineryAPIError.server(
                errortype: "VaultLocked",
                message: data?["message"]?.stringValue ?? "Unlock your vault to continue this protected chat.",
                status: 200)
        }
        guard let result = ChatSendResult(data: data) else { throw JoineryAPIError.malformedResponse }
        return result
    }

    /// Delete a turn; returns the ids the server actually removed (a user turn
    /// takes its paired reply with it).
    @discardableResult
    public func deleteTurn(messageID: Int) async throws -> [Int] {
        let envelope = try await client.submitAction("joinery_ai/chat_turn_action", body: .object([
            (key: "message_id", value: .number(Double(messageID))),
            (key: "action", value: .string("delete")),
        ]))
        return (envelope["data"]?["deleted_ids"]?.arrayValue ?? []).compactMap { $0.intValue }
    }

    public func pin(conversationID: Int, pinned: Bool) async throws {
        try await threadAction("pin", conversationID: conversationID, value: pinned ? "1" : "0")
    }

    public func rename(conversationID: Int, title: String) async throws {
        try await threadAction("rename", conversationID: conversationID, value: title)
    }

    public func deleteConversation(conversationID: Int) async throws {
        try await threadAction("delete", conversationID: conversationID)
    }

    private func threadAction(_ action: String, conversationID: Int, value: String? = nil) async throws {
        var body: [(key: String, value: JSONValue)] = [
            (key: "conversation_id", value: .number(Double(conversationID))),
            (key: "action", value: .string(action)),
        ]
        if let value {
            body.append((key: "value", value: .string(value)))
        }
        _ = try await client.submitAction("joinery_ai/chat_thread_action", body: .object(body))
    }
}
