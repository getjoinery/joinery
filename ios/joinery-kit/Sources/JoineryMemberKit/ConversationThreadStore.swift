import Foundation
import JoineryKit

/// How a thread screen was opened: an existing conversation, or `to` a
/// recipient for compose-mode dedup (the server returns the existing 1:1
/// conversation if there is one, else an empty compose-mode payload).
public enum ThreadOrigin: Equatable, Sendable {
    case conversation(id: Int, otherDisplayName: String)
    case compose(to: Int, otherDisplayName: String)
}

/// State for one conversation: its messages, oldest first, and the compose
/// bar. It opens on the newest page; `loadOlder()` puts the page before it in
/// front (logic/conversation_thread_logic.php). All writes go through
/// ConversationAPI and reconcile against the server.
@MainActor
public final class ConversationThreadStore: ObservableObject {
    public enum Phase: Equatable {
        case loading
        case loaded
        case failed(String)
    }

    @Published public private(set) var phase: Phase = .loading
    @Published public private(set) var messages: [ThreadMessage] = []
    @Published public private(set) var conversationID: Int?
    @Published public private(set) var otherDisplayName: String
    @Published public private(set) var isMuted = false
    /// Whether the conversation has messages older than the ones loaded.
    @Published public private(set) var hasMore = false
    @Published public private(set) var isLoadingMore = false
    @Published public var composerText = ""
    @Published public private(set) var isSending = false
    @Published public private(set) var sendError: String?

    public let api: ConversationAPI
    private let origin: ThreadOrigin

    public init(api: ConversationAPI, origin: ThreadOrigin) {
        self.api = api
        self.origin = origin
        switch origin {
        case .conversation(let id, let name):
            conversationID = id
            otherDisplayName = name
        case .compose(_, let name):
            conversationID = nil
            otherDisplayName = name
        }
    }

    public var canSend: Bool {
        !composerText.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty && !isSending
    }

    public func load() async {
        phase = .loading
        do {
            let payload = try await fetch()
            apply(payload)
            phase = .loaded
        } catch {
            phase = .failed((error as? JoineryAPIError)?.displayMessage ?? error.localizedDescription)
        }
    }

    public func loadOlder() async {
        guard !isLoadingMore,
              let cursor = ThreadCursorMath.olderCursor(messages: messages, hasMore: hasMore) else { return }
        isLoadingMore = true
        defer { isLoadingMore = false }
        do {
            let payload = try await api.thread(conversationID: conversationID, to: nil, beforeMessageID: cursor)
            messages = ThreadCursorMath.withOlder(payload.messages, before: messages)
            hasMore = payload.hasMore
        } catch {
            // Paging failures are silent; the button is still there to retry.
        }
    }

    public func send() async {
        let text = composerText.trimmingCharacters(in: .whitespacesAndNewlines)
        guard !text.isEmpty, !isSending else { return }
        isSending = true
        composerText = ""
        sendError = nil
        defer { isSending = false }
        do {
            let recipientID: Int? = conversationID == nil ? composeRecipient : nil
            let sent = try await api.send(conversationID: conversationID, to: recipientID, body: text)
            if conversationID == nil {
                conversationID = sent.conversationID
            }
            messages.append(ThreadMessage(
                messageID: sent.messageID, senderID: 0, body: sent.body, time: sent.sentTime, isMine: true
            ))
        } catch {
            composerText = text
            sendError = (error as? JoineryAPIError)?.displayMessage ?? "Could not send your message."
        }
    }

    public func setMuted(_ muted: Bool) async {
        guard let conversationID else { return }
        isMuted = muted
        do {
            try await api.action(muted ? .mute : .unmute, conversationID: conversationID)
        } catch {
            isMuted = !muted
        }
    }

    /// Delete the conversation; the caller (thread screen) dismisses on
    /// success.
    public func delete() async throws {
        guard let conversationID else { return }
        try await api.action(.delete, conversationID: conversationID)
    }

    private var composeRecipient: Int? {
        if case .compose(let to, _) = origin { return to }
        return nil
    }

    private func fetch() async throws -> ThreadPayload {
        if let conversationID {
            return try await api.thread(conversationID: conversationID, to: nil, newest: true)
        }
        if case .compose(let to, _) = origin {
            return try await api.thread(conversationID: nil, to: to, newest: true)
        }
        throw JoineryAPIError.malformedResponse
    }

    private func apply(_ payload: ThreadPayload) {
        if let id = payload.conversationID {
            conversationID = id
        }
        if !payload.otherDisplayName.isEmpty { otherDisplayName = payload.otherDisplayName }
        isMuted = payload.isMuted
        messages = payload.messages
        hasMore = payload.hasMore
    }
}

/// Pure math for paging a message list back from the newest message
/// (unit-tested directly): the page before is asked for by the id of the first
/// loaded message, since two messages can share a second, and there is nothing
/// to page while the list is empty or the server reported no more.
public enum ThreadCursorMath {
    public static func olderCursor(messages: [ThreadMessage], hasMore: Bool) -> Int? {
        guard hasMore else { return nil }
        return messages.first?.messageID
    }

    /// The older page in front of what is loaded, each message once.
    public static func withOlder(_ older: [ThreadMessage], before messages: [ThreadMessage]) -> [ThreadMessage] {
        let known = Set(messages.map(\.messageID))
        return older.filter { !known.contains($0.messageID) } + messages
    }
}
