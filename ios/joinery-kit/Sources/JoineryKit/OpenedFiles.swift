import Foundation

/// Where a file is written for the share sheet, a mail part or a download from
/// a web page: the app's caches, under file protection, one directory per file
/// so it keeps its name, and gone when the sheet closes, at launch and at
/// sign-out. No plaintext copy lingers at rest.
public enum OpenedFiles {
    static var root: URL {
        FileManager.default.urls(for: .cachesDirectory, in: .userDomainMask)[0]
            .appendingPathComponent("opened-parts", isDirectory: true)
    }

    /// A place for a file called `name`, in a directory of its own. `protection`
    /// is `.complete` (unreadable while the phone is locked) for bytes in hand,
    /// and `.completeUnlessOpen` for a download, which goes on when it locks.
    public static func place(for name: String, protection: FileProtectionType = .complete) throws -> URL {
        let dir = root.appendingPathComponent(UUID().uuidString, isDirectory: true)
        try FileManager.default.createDirectory(at: dir, withIntermediateDirectories: true,
                                                attributes: [.protectionKey: protection])
        let clean = name.replacingOccurrences(of: "/", with: "_").replacingOccurrences(of: ":", with: "_")
        return dir.appendingPathComponent(["", ".", ".."].contains(clean) ? "attachment" : clean)
    }

    public static func write(_ data: Data, name: String) throws -> URL {
        let file = try place(for: name)
        try data.write(to: file, options: [.atomic, .completeFileProtection])
        return file
    }

    /// The one file, with its directory: its sheet closed. Another may be open.
    public static func remove(_ file: URL) {
        let dir = file.deletingLastPathComponent()
        guard dir.deletingLastPathComponent().standardizedFileURL == root.standardizedFileURL else { return }
        try? FileManager.default.removeItem(at: dir)
    }

    /// A share sheet closed: the files it was opened with go, except the one a
    /// next sheet is `showing` already.
    public static func sheetClosed(_ files: inout [URL], showing: URL?) {
        files.filter { $0 != showing }.forEach(remove)
        files.removeAll { $0 != showing }
    }

    public static func removeAll() {
        try? FileManager.default.removeItem(at: root)
        // Where earlier versions of the app wrote them, and left them.
        let tmp = FileManager.default.temporaryDirectory
        for name in (try? FileManager.default.contentsOfDirectory(atPath: tmp.path)) ?? []
        where name == "mail-attachments" || name.hasPrefix("JoineryDownloads-") {
            try? FileManager.default.removeItem(at: tmp.appendingPathComponent(name))
        }
    }
}
