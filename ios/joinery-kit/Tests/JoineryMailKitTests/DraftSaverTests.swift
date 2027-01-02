import XCTest
@testable import JoineryMailKit

/// What a compose still has to save, whatever happens while a save runs.
@MainActor
final class DraftSaverTests: XCTestCase {
    /// A save that waits for the test to let it end.
    private final class SlowSite {
        var kept: [[String]] = []
        private var waiting: CheckedContinuation<Void, Never>?
        private(set) var asked = false

        func store(_ files: [String]) async {
            kept.append(files)
            asked = true
            await withCheckedContinuation { waiting = $0 }
        }

        func answer() { waiting?.resume(); waiting = nil }
    }

    private var files: [String] = []

    func testAFilePickedDuringASaveGoesWithTheNextOne() async throws {
        let saver = DraftSaver(), site = SlowSite()
        saver.edited()
        let first = Task { try await saver.saveOnce { await site.store(self.files) } }
        while !site.asked { await Task.yield() }
        XCTAssertTrue(saver.running)
        files.append("report.pdf")
        saver.edited()
        site.answer()
        try await first.value
        XCTAssertFalse(saver.running)
        XCTAssertTrue(saver.unsaved, "the file is on no draft yet")

        try await saver.saveAll { site.kept.append(self.files) }
        XCTAssertEqual(site.kept, [[], ["report.pdf"]])
        XCTAssertFalse(saver.unsaved)
    }

    /// Closing while a save carries a file must not send that file again.
    func testClosingWaitsForTheSaveThatRuns() async throws {
        let saver = DraftSaver(), site = SlowSite()
        files = ["report.pdf"]
        saver.edited()
        let first = Task {
            try await saver.saveOnce {
                await site.store(self.files)
                self.files = []
            }
        }
        while !site.asked { await Task.yield() }
        saver.edited()
        let closing = Task { try await saver.saveAll { site.kept.append(self.files) } }
        for _ in 0..<20 { await Task.yield() }
        XCTAssertEqual(site.kept.count, 1, "one save at a time")
        site.answer()
        try await first.value
        try await closing.value
        XCTAssertEqual(site.kept, [["report.pdf"], []])
        XCTAssertFalse(saver.unsaved)
    }

    func testASaveThatFailsLeavesItUnsaved() async throws {
        let saver = DraftSaver()
        saver.edited()
        do {
            try await saver.saveAll { throw FortressError.message("no connection") }
            XCTFail("the failure must reach the compose")
        } catch {
            XCTAssertEqual(error as? FortressError, .message("no connection"))
        }
        XCTAssertTrue(saver.unsaved)
        XCTAssertFalse(saver.running)
        var saves = 0
        try await saver.saveAll { saves += 1 }
        XCTAssertEqual(saves, 1)
    }

    func testNothingChangedIsNotSavedAgain() async throws {
        let saver = DraftSaver()
        var saves = 0
        try await saver.saveAll { saves += 1 }
        saver.edited()
        try await saver.saveOnce { saves += 1 }
        try await saver.saveOnce { saves += 1 }
        XCTAssertEqual(saves, 1)
    }
}
