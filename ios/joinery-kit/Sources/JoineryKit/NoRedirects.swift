import Foundation

/// For a request that carries a key, or a mail the person opened: a redirect is
/// handed back as the answer, never followed, so neither goes to an address
/// nobody chose.
public final class NoRedirects: NSObject, URLSessionTaskDelegate, Sendable {
    public static let shared = NoRedirects()

    public func urlSession(_ session: URLSession, task: URLSessionTask,
                           willPerformHTTPRedirection response: HTTPURLResponse,
                           newRequest request: URLRequest,
                           completionHandler: @escaping @Sendable (URLRequest?) -> Void) {
        completionHandler(nil)
    }
}
