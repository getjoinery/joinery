import Foundation

/// Which changes of one compose are not on its draft yet. Saves run one at a
/// time, each of what the compose holds when it begins. A file picked or a word
/// typed while one runs is not on that one, so it stays unsaved for the next.
/// After a save that fails, everything it was to keep is still unsaved.
@MainActor
final class DraftSaver: ObservableObject {
    @Published private var edits = 0
    @Published private var saved = 0
    /// A save is running: what it carries may not be taken off the message now.
    @Published private(set) var running = false
    private var last: Task<Void, Error>?

    var unsaved: Bool { edits != saved }

    func edited() { edits += 1 }

    /// Save once, when something is unsaved. What `save` throws, this throws.
    /// The save is a task of its own: cancelling who asked does not cut it short.
    func saveOnce(_ save: @escaping @MainActor () async throws -> Void) async throws {
        let before = last
        let task = Task { @MainActor in
            _ = try? await before?.value
            guard self.unsaved else { return }
            let at = self.edits
            self.running = true
            defer { self.running = false }
            try await save()
            self.saved = at
        }
        last = task
        try await task.value
    }

    /// For closing: also what changed while the last save ran.
    func saveAll(_ save: @escaping @MainActor () async throws -> Void) async throws {
        while unsaved { try await saveOnce(save) }
    }

    /// Wait for the saves asked for so far.
    func settled() async {
        _ = try? await last?.value
    }
}
