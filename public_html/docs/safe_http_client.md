# SafeHttpClient — the safe outbound HTTP path

Any server-side fetch whose destination is chosen by someone below the trusted
operator — a request parameter, a remote party's DNS/SRV record, or a row a
low-privilege user can write — goes through `includes/SafeHttpClient.php`. It is
the default so that safety is not a per-callsite discipline nobody keeps.

## What it guarantees, on every request

- **Validation before a socket opens.** The URL, and every redirect hop, passes
  through `UrlSafetyValidator` (scheme allowlist, port policy, hostname-literal
  rejection, DNS resolution of every A/AAAA record against private / loopback /
  link-local / reserved ranges). An IPv6 address is judged by its bytes, not
  how it is written, and one carrying an IPv4 address (IPv4-mapped, NAT64,
  6to4) is judged as that address; IPv4-compatible, IPv4-translated, Teredo
  and site-local addresses are refused outright. The addresses it must refuse
  and the public ones it must allow are listed once in
  `tests/fixtures/outbound_address_cases.json`; the Go guard in the mail relay
  is tested against the same list, so a range one learns cannot stay open in
  the other.
- **Only plain host names.** A host is an address or an ASCII name (letters,
  digits, hyphens, underscores) whose last label is not a number. curl decodes
  `%6c`, folds `ⓛ` to `l` and reads `127.1` as an address, so a host spelled
  that way could be fetched from somewhere other than the address checked. An
  international name is written in its `xn--` form.
- **Connection pinned to the validated IPs** via `CURLOPT_RESOLVE` — the real
  hostname is still used for SNI, Host and certificate verification, but the
  socket cannot be re-resolved to a rebinding target between the check and the
  connect.
- **Redirects are never handed to curl.** Following is a manual loop that
  re-validates and re-pins every hop; `CURLOPT_FOLLOWLOCATION` is always off.
- **TLS verification is always on** — there is no per-call insecure escape hatch.
- **Response body and headers are both capped** so attacker-controlled content
  cannot be buffered without bound. The body is counted as it arrives and the
  transfer stops at the limit.

## Using it

```php
require_once(PathHelper::getIncludePath('includes/SafeHttpClient.php'));

$client = new SafeHttpClient([
    'allowed_ports'   => [80, 443],   // default; a list, or ['allow' => [443], 'min' => 1024]
    'allow_redirects' => false,       // default; set true only when a redirect is expected
    'timeout'         => 15,
    'max_response_bytes' => 5000000,  // default; a longer answer throws
    'keep_partial'    => false,       // true: keep the first max_response_bytes and set $response->truncated
    'unpack'          => false,       // true: ask for a compressed answer; the limit counts unpacked bytes
]);
$response = $client->get($url, ['Header-Name' => 'value']);
// $response->status, ->body, ->headers (lowercased map), ->header('Content-Type'), ->json()
```

Headers are given by name; a plain list of `'Name: value'` lines is refused.

An unsafe URL (or redirect hop) throws `UnsafeUrlException`; a transport failure
throws `SafeHttpException`. Catch both at the callsite and treat a refusal as a
failed fetch, never as a reason to fall back to a bare request.

`SafeHttpClient::directPortPolicy()` returns the port policy Joinery Direct uses
(443, or any port ≥ 1024), because its destination is a remote party's SRV record.

## When NOT to use it

A fetch whose host is a compile-time constant no user or admin can move — a
vendor API base (`Stripe`, `PayPal`, `Mailgun`, the DNS driver `API_BASE`
constants) — is not an SSRF surface and does not need the client. A callsite that
legitimately needs a policy the client forbids (following redirects uncapped, or
skipping TLS verification for a self-signed node cert) keeps its own transport and
documents why at the callsite.
