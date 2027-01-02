import Foundation

/// A Joinery site's address: https and a plain host name, nothing else
/// (docs/mobile_apps.md § The site a member app opens).
///
/// The app's web pages are told apart from other sites by their host alone, so
/// an address with a port is refused: two ports on one host would count as one
/// site. A name without a dot is not one a person can reach from anywhere.
public struct SiteAddress: Equatable, Sendable {
    /// Lower case, no dot at the end, other letters in their `xn--` form. This
    /// is also what the person is shown.
    public let host: String

    public var url: URL { URL(string: "https://\(host)")! }

    /// What a person typed: `example.com`, `https://example.com/`, a page's
    /// whole address. A path, a name and password and an `http://` are dropped.
    public init?(_ typed: String) {
        let text = typed.trimmingCharacters(in: .whitespacesAndNewlines)
        let whole: String
        if let end = text.range(of: "://") {
            guard ["http", "https"].contains(text[..<end.lowerBound].lowercased()) else { return nil }
            whole = text
        } else {
            whole = "https://" + text
        }
        guard let parts = URLComponents(string: whole), parts.port == nil, let found = parts.encodedHost else { return nil }
        var host = found.lowercased()
        if host.hasSuffix(".") { host.removeLast() }
        guard Self.isName(host) else { return nil }
        self.host = host
    }

    public init?(url: URL) {
        self.init(url.absoluteString)
    }

    /// A name of two parts or more, in the letters a name on the network has.
    private static func isName(_ host: String) -> Bool {
        let parts = host.split(separator: ".", omittingEmptySubsequences: false)
        guard parts.count >= 2, host.utf8.count <= 253 else { return false }
        let allowed = Set("abcdefghijklmnopqrstuvwxyz0123456789-")
        return parts.allSatisfy { part in
            (1...63).contains(part.utf8.count) && part.allSatisfy(allowed.contains)
                && part.first != "-" && part.last != "-"
        }
    }
}

extension URL {
    /// The site an address is on: scheme, host and port, to compare two by.
    var siteOrigin: String {
        let port = self.port.map { ":\($0)" } ?? ""
        return "\(scheme?.lowercased() ?? "")://\(host?.lowercased() ?? "")\(port)"
    }
}
