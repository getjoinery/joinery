import Foundation

/// Why an address cannot be used, in the words the person is shown.
public enum SiteProblem: LocalizedError, Equatable {
    case notAnAddress
    case noAnswer(String)
    case notSecure(String)
    case notASite(String)
    /// The site's own words: it wants a newer app.
    case refused(String)

    public var errorDescription: String? {
        switch self {
        case .notAnAddress:
            return "That is not a web address. Type it like joinery.example.com."
        case .noAnswer(let host):
            return "Could not reach \(host). Check the address and your connection."
        case .notSecure(let host):
            return "\(host) has no secure connection the app can trust, so it cannot sign in there."
        case .notASite(let host):
            return "There is no Joinery site at \(host)."
        case .refused(let words):
            return words
        }
    }
}

/// Is there a Joinery site at an address? Asked before the app offers sign-in,
/// with a form anyone may read, so it needs no account and counts as no failed
/// sign-in.
enum SiteCheck {
    static let path = "/api/v1/form/password_reset_1"
    static let mostRedirects = 3

    /// The address of the site that answers. A redirect is followed for this
    /// question only, one host at a time: the next host is asked the same
    /// question at the same path, so only a host that answers by itself is the
    /// site. `session` has no cookies and no cache: a remembered permanent
    /// redirect would outlive the site's change of mind.
    static func ask(_ address: SiteAddress, config: JoineryConfig,
                    session: URLSession = APIClient.plainSession) async throws -> SiteAddress {
        var site = address
        for _ in 0...mostRedirects {
            let (json, http) = try await question(site, config: config, session: session)
            if (300..<400).contains(http.statusCode) {
                guard let to = http.value(forHTTPHeaderField: "Location"),
                      let next = URL(string: to, relativeTo: http.url ?? site.url).flatMap({ SiteAddress(url: $0.absoluteURL) })
                else { throw SiteProblem.notASite(site.host) }
                site = next
                continue
            }
            guard let json, case .string? = json["api_version"] else { throw SiteProblem.notASite(site.host) }
            if http.statusCode == 426 {
                throw SiteProblem.refused(json["error"]?.stringValue ?? "This site needs a newer version of the app.")
            }
            return site
        }
        throw SiteProblem.notASite(address.host)
    }

    private static func question(_ site: SiteAddress, config: JoineryConfig,
                                 session: URLSession) async throws -> (JSONValue?, HTTPURLResponse) {
        var request = URLRequest(url: site.url.appendingPathComponent(path))
        request.timeoutInterval = 20
        request.setValue("application/json", forHTTPHeaderField: "Accept")
        request.setValue(config.clientApp, forHTTPHeaderField: "client-app")
        request.setValue(config.clientVersion, forHTTPHeaderField: "client-version")
        do {
            let (data, response) = try await session.data(for: request, delegate: NoRedirects.shared)
            guard let http = response as? HTTPURLResponse else { throw SiteProblem.noAnswer(site.host) }
            return (try? JSONValue.parse(data), http)
        } catch let problem as SiteProblem {
            throw problem
        } catch {
            throw noTrust(error) ? SiteProblem.notSecure(site.host) : SiteProblem.noAnswer(site.host)
        }
    }

    private static func noTrust(_ error: Error) -> Bool {
        guard let code = (error as? URLError)?.code else { return false }
        return [.secureConnectionFailed, .serverCertificateHasBadDate, .serverCertificateUntrusted,
                .serverCertificateHasUnknownRoot, .serverCertificateNotYetValid, .clientCertificateRejected,
                .clientCertificateRequired, .appTransportSecurityRequiresSecureConnection].contains(code)
    }
}
