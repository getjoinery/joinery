import Foundation

/// Who a message is from: one address or none. The phone's copy of
/// MailAddressList::oneSender() on the server and MailAddresses.oneSender() in
/// the browser; `one_sender_cases.json` is the list all of them must read alike.
///
/// It works on Unicode scalars, not Characters: a mark that joins itself to a
/// bracket or a quote must not hide that bracket or quote.
public enum MailSender {
    public struct One: Equatable, Sendable {
        public let name: String
        public let email: String
    }

    public static let unreadable = "(unreadable sender)"

    /// The longest text `senderText` writes; the name is what gives way, never the
    /// address. iem_sender holds 500, so a longer stored text was cut to fit.
    private static let senderBytes = 496

    private typealias Scalars = [Unicode.Scalar]

    /// Characters with no shape of their own, or that turn the text around them.
    private static func isMark(_ s: Unicode.Scalar) -> Bool {
        switch s.value {
        case 0x202A...0x202E, 0x2066...0x2069, 0x200E, 0x200F, 0x061C, 0x180E, 0x200B, 0x2060...0x2064,
             0x206A...0x206F, 0xFEFF, 0x00AD, 0xE0000...0xE007F: return true
        default: return false
        }
    }

    private static func isSeparator(_ s: Unicode.Scalar) -> Bool {
        switch s.properties.generalCategory {
        case .spaceSeparator, .lineSeparator, .paragraphSeparator: return true
        default: return false
        }
    }

    private static func isHidden(_ s: Unicode.Scalar) -> Bool {
        let c = s.properties.generalCategory
        return c == .control || c == .format
    }

    /// Letters and signs that draw nothing: a name may hold them, an address may not.
    private static func isGap(_ s: Unicode.Scalar) -> Bool {
        switch s.value {
        case 0x034F, 0x115F, 0x1160, 0x17B4, 0x17B5, 0x180B...0x180F, 0x2800, 0x3164,
             0xFE00...0xFE0F, 0xFFA0, 0x1D159, 0xE0100...0xE01EF: return true
        default: return false
        }
    }

    /// One side of an address: no space, no mark, nothing that belongs to a list.
    private static func isAtom(_ s: some Collection<Unicode.Scalar>) -> Bool {
        let refused = "<>\"@,;:()\\".unicodeScalars
        return !s.isEmpty && s.allSatisfy { !isSeparator($0) && !isHidden($0) && !isGap($0) && !refused.contains($0) }
    }

    private static func isBlank(_ s: Unicode.Scalar) -> Bool { [0x20, 0x09, 0x0A, 0x0B, 0x0C, 0x0D].contains(s.value) }

    private static func string(_ s: some Sequence<Unicode.Scalar>) -> String {
        var v = String.UnicodeScalarView()
        v.append(contentsOf: s)
        return String(v)
    }

    private static func trim(_ s: some BidirectionalCollection<Unicode.Scalar>) -> Scalars {
        let blanks: Set<UInt32> = [0x20, 0x09, 0x0D, 0x0A, 0x00, 0x0B]
        var out = Scalars(s.drop { blanks.contains($0.value) })
        while let last = out.last, blanks.contains(last.value) { out.removeLast() }
        return out
    }

    /// The line with quoted strings and comments turned into spaces, same length; nil when one never ends.
    /// What stands directly before an @ is part of an address: a quoted front ("ab..c"@x.example) stays,
    /// and one that holds more than an address may becomes quote marks, which no address holds.
    private static func blank(_ s: Scalars) -> Scalars? {
        var out = Scalars()
        out.reserveCapacity(s.count)
        var inQuote = false, depth = 0, start = 0, i = 0
        while i < s.count {
            let c = s[i]
            if !inQuote && depth == 0 && c != "\"" && c != "(" {
                out.append(c)
            } else {
                if !inQuote && depth == 0 { start = i }
                out.append(" ")
                if inQuote || depth > 0 {
                    if c == "\\" && i + 1 < s.count { out.append(" "); i += 1 }
                    else if inQuote { inQuote = c != "\"" }
                    else if c == "(" { depth += 1 }
                    else if c == ")" { depth -= 1 }
                    if !inQuote && depth == 0 && i + 1 < s.count && s[i + 1] == "@" {
                        let clean = s[start] == "\"" && isAtom(s[(start + 1)..<i])
                        for k in start...i { out[k] = clean ? s[k] : "\"" }
                    }
                } else if c == "\"" {
                    inQuote = true
                } else {
                    depth = 1
                }
            }
            i += 1
        }
        return inQuote || depth > 0 ? nil : out
    }

    /// An address: one @ between two atoms, the first perhaps in quotes, and no
    /// coded word; or the plain word some machines write, MAILER-DAEMON.
    private static func isAddress(_ s: Scalars) -> Bool {
        guard !s.isEmpty, s.reduce(0, { $0 + $1.utf8.count }) <= 320 else { return false }
        let halves = s.split(separator: "@", omittingEmptySubsequences: false)
        if halves.count == 1 {
            return s.allSatisfy { $0.isASCII && ($0.properties.isAlphabetic || $0.properties.numericType != nil || "._+-".unicodeScalars.contains($0)) }
        }
        guard halves.count == 2, !zip(s, s.dropFirst()).contains(where: { $0 == "=" && $1 == "?" }) else { return false }
        let quoted = halves[0].count > 2 && halves[0].first == "\"" && halves[0].last == "\""
        return isAtom(quoted ? halves[0].dropFirst().dropLast() : halves[0]) && isAtom(halves[1])
    }

    private static func cleanName(_ name: Scalars) -> String {
        var out = Scalars()
        for s in name where !isMark(s) {
            let space = isSeparator(s) || s.properties.generalCategory == .control || "\"<>\\".unicodeScalars.contains(s)
            if space { if out.last != " " { out.append(" ") } } else { out.append(s) }
        }
        return string(trim(out))
    }

    private static func unquote(_ raw: some BidirectionalCollection<Unicode.Scalar>) -> Scalars {
        var name = trim(raw)
        if name.count >= 2 && name.first == "\"" && name.last == "\"" {
            var open = Scalars(), i = 1
            while i < name.count - 1 {
                if name[i] == "\\" && i + 1 < name.count - 1 { i += 1 }
                open.append(name[i])
                i += 1
            }
            name = open
        }
        return name
    }

    /// Two senders beside each other: a comma, and an address on either side of it.
    /// An @ that stands alone or begins a word belongs to a name: "Smith, J @ Acme".
    private static func namesSecond(_ s: Scalars) -> Bool {
        func solid(_ c: Unicode.Scalar) -> Bool { !isBlank(c) && c != "," && c != ";" }
        return s.contains { $0 == "," || $0 == ";" } && s.indices.contains { i in
            s[i] == "@" && i > 0 && i + 1 < s.count && solid(s[i - 1]) && solid(s[i + 1])
        }
    }

    /// The one address a From line names; nil when it does not name exactly one. `decode` reads its encoded words.
    public static func oneSender(_ rawLine: String, decode: (String) -> String = { $0 }) -> One? {
        let line = Scalars(rawLine.unicodeScalars.filter { $0.value != 0 })
        guard let visible = blank(line) else { return nil }
        let opens = visible.indices.filter { visible[$0] == "<" }
        let closes = visible.indices.filter { visible[$0] == ">" }
        var name: ArraySlice<Unicode.Scalar> = []
        let email: Scalars
        if opens.isEmpty && closes.isEmpty {
            email = trim(visible)
            let tail = trim(line)
            if let open = tail.firstIndex(of: "("), tail.last == ")", !tail[..<open].contains(")") {
                name = tail[(open + 1)..<(tail.count - 1)]
            }
        } else {
            guard opens.count == 1, closes.count == 1, opens[0] < closes[0] else { return nil }
            email = trim(visible[(opens[0] + 1)..<closes[0]])
            if namesSecond(Scalars(visible[..<opens[0]] + [" "] + visible[(closes[0] + 1)...])) { return nil }
            name = line[..<opens[0]]
        }
        guard isAddress(email) else { return nil }
        return One(name: cleanName(Scalars(decode(string(unquote(name))).unicodeScalars.filter { $0.value != 0 })), email: string(email))
    }

    /// What iem_sender holds for it.
    public static func senderText(_ one: One?) -> String {
        guard let one else { return unreadable }
        var left = senderBytes - one.email.utf8.count - 5
        var kept = Scalars()
        for s in cleanName(Scalars(one.name.unicodeScalars)).unicodeScalars {
            left -= s.utf8.count
            if left < 0 { break }
            kept.append(s)
        }
        let name = string(trim(kept))
        return name.isEmpty || name.lowercased() == one.email.lowercased() ? one.email : "\"\(name)\" <\(one.email)>"
    }

    /// A stored sender read back, or nil when it holds no address to show as one.
    /// Stricter than `oneSender`, for a stored text may also be a decoded line,
    /// where a quote or a bracket out of somebody's name looks like one of the
    /// line's own. It is what `senderText` writes, or a plain name before one
    /// bracket with no other address in front of it, or a bare address, with a
    /// comment behind it that holds no address either.
    public static func storedSender(_ stored: String) -> One? {
        guard stored.utf8.count <= senderBytes else { return nil }
        let text = trim(Scalars(stored.unicodeScalars))
        var name = Scalars(), email = text
        let opens = text.indices.filter { text[$0] == "<" }, closes = text.indices.filter { text[$0] == ">" }
        if opens.count == 1 && closes.count == 1 && text.last == ">" {
            name = trim(text[..<opens[0]])
            email = trim(text[(opens[0] + 1)..<closes[0]])
            if name.contains("@") {
                let inner = name.dropFirst().dropLast()
                let quoted = name.count >= 2 && name.first == "\"" && name.last == "\"" && !inner.contains("\"") && !inner.contains("\\")
                let bare = string(name).trimmingCharacters(in: CharacterSet(charactersIn: " \"'"))
                if !quoted && bare.lowercased() != string(email).lowercased() { return nil }
            }
        } else if opens.isEmpty && closes.isEmpty && text.last == ")", let open = text.firstIndex(of: "(") {
            let comment = text[(open + 1)..<(text.count - 1)]
            if text[..<open].contains(")") || comment.contains(where: { "\"()@".unicodeScalars.contains($0) }) { return nil }
            name = Scalars(comment)
            email = trim(text[..<open])
        }
        return isAddress(email) ? One(name: cleanName(unquote(name)), email: string(email)) : nil
    }

    /// Stored text that holds no address: words without an @ claim none and stand as they are.
    static func plainWords(_ stored: String) -> String {
        let t = stored.trimmingCharacters(in: .whitespaces)
        return t.unicodeScalars.contains("@") ? "(unreadable address)" : t
    }
}
