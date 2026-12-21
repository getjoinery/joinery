<?php
/** @joinery-test
 * name: outbound_callers
 * tier: safe
 * env: any
 * needs: []
 * timeout: 120
 */
/**
 * Every PHP file that opens a network connection by hand is on a list, with
 * who chooses the address it connects to (specs/php_service_sandbox.md, Q9
 * and WP8). The platform's answer to a request tricked into reaching an
 * internal address is in the app (UrlSafetyValidator, SafeHttpClient), not in
 * the network, so a new place that connects by hand has to be looked at by a
 * person. This test fails on:
 *
 *  - a file that opens a connection (curl_init, curl_multi_init, a Guzzle
 *    client, fsockopen, pfsockopen, stream_socket_client, get_headers,
 *    socket_connect, socket_create, ftp_connect, ssh2_connect, imap_open,
 *    SoapClient, or
 *    file_get_contents / fopen / copy on a literal http address) and is not
 *    listed;
 *  - a listed file that no longer does (the entry is removed with the code).
 *
 * The reasons:
 *  - fixed: the host is written in the code (a provider's API, a public
 *    resolver, loopback, a unix socket).
 *  - admin: an admin or operator chose the host (a setting, a config file, a
 *    row only an admin writes, a command-line argument).
 *  - guard: someone else can choose the host, and the named check stands
 *    before the connection.
 *  - open: someone else can choose the host and no check stands there yet.
 *    A known bug, listed so it is not lost; the set may only shrink. See the
 *    spec's "Bugs found", B7.
 *
 * Prefer SafeHttpClient for any new fetch of an address a person supplies:
 * it needs no entry beyond its own.
 *
 * Not read: vendor/, tests/, specs/, node_modules/, and a file_get_contents
 * on an address held in a variable.
 */
require_once(__DIR__ . '/../../includes/PathHelper.php');
require_once(PathHelper::getIncludePath('tests/lib/harness.php'));
harness_boot();

$callers = array(
	'adm/admin_static_cache.php' => array('fixed', 'diagnose_url fetches the site\'s own address only (get_absolute_url); a typed host is dropped, redirects are not followed'),
	'includes/AbstractExtensionManager.php' => array('admin', 'upgrade_source setting (MarketplaceClient::source); redirects followed'),
	'includes/B2Client.php' => array('fixed', 'api.backblazeb2.com'),
	'includes/BackupBroker.php' => array('admin', 'Broker address handed with the backup job by the management node; https only, no redirects'),
	'includes/BackupFetch.php' => array('admin', 'Signed download links handed with a job by the management node; https only, no redirects'),
	'includes/email_providers/SesProvider.php' => array('fixed', 'The two SNS fetches: host must be sns.<region>.amazonaws.com (isAwsSnsUrl), https only, no redirect'),
	'includes/BucketCheck.php' => array('admin', 'Endpoint and bucket of a storage target an admin set up (driver url)'),
	'includes/cloud_compute/HetznerComputeDriver.php' => array('fixed', 'api.hetzner.cloud'),
	'includes/cloud_compute/LinodeComputeDriver.php' => array('fixed', 'api.linode.com'),
	'includes/DeploymentHelper.php' => array('admin', 'upgrade_source setting; archive links come from that source\'s manifest; redirects followed'),
	'includes/dns/AuthoritativeDns.php' => array('guard', 'IpAddress::isPublic() on every nameserver address (nameserverIps); port 53 only'),
	'includes/dns/DnsDriverBase.php' => array('fixed', 'Each DNS provider\'s own API host (API_BASE constant in every driver)'),
	'includes/dns/drivers/NamecheapDnsDriver.php' => array('fixed', '8.8.8.8:53 (UDP connect to read own address, no packet sent)'),
	'includes/dns/PublicResolvers.php' => array('fixed', 'Public DNS-over-HTTPS resolvers in a RESOLVERS constant; https only, no redirects'),
	'includes/email_providers/SmtpProvider.php' => array('admin', 'smtp_host and port settings'),
	'includes/FormWriterV2Base.php' => array('fixed', 'hcaptcha.com and www.google.com'),
	'includes/IpAddress.php' => array('fixed', 'Google public DNS IPv6 address (UDP connect, no packet sent)'),
	'includes/LocalAiAppPublisher.php' => array('admin', 'upgrade_source setting, or the https address in the pin file shipped in the tree; redirects followed'),
	'includes/LogTileReader.php' => array('fixed', 'Transparency log origins from the key list in the tree; statement origin signature-checked first'),
	'includes/MarketplaceClient.php' => array('admin', 'upgrade_source setting; redirects followed'),
	'includes/oauth/OAuth2Client.php' => array('fixed', 'Each OAuth provider\'s token and identity host, literals in the provider classes'),
	'includes/PackageFixPublisher.php' => array('admin', 'upgrade_source setting (or CLI upstream option); redirects followed'),
	'includes/PluginProvisioning.php' => array('fixed', 'Host and port a plugin declares in its own manifest check'),
	'includes/ProviderHttp.php' => array('admin', 'Mail provider API hosts; region or data center from the admin\'s mail settings; no redirects'),
	'includes/ReleaseLogClient.php' => array('fixed', 'tuf-repo-cdn.sigstore.dev; log shard address is read from Sigstore\'s own config there; no redirects'),
	'includes/ReleaseProvenance.php' => array('open', 'Node site address can be a buyer\'s domain; a redirect is followed only on the same site (SameSiteFetch); no check of the address the name resolves to'),
	'includes/ReleaseVerifier.php' => array('admin', 'Release source given to the verify tool (upgrade source); redirects followed'),
	'includes/S3Signer.php' => array('admin', 'Endpoint of a storage target an admin set up; no redirects'),
	'includes/SafeHttpClient.php' => array('guard', 'UrlSafetyValidator::checkAndResolve, address pinned, redirects off'),
	'includes/SandboxRelay.php' => array('fixed', 'This site\'s own name pinned to 127.0.0.1; no redirects'),
	'includes/ServiceClient.php' => array('admin', 'Services URL setting named by the subclass (url_setting)'),
	'includes/SiteEnginePublisher.php' => array('admin', 'upgrade_source setting (or CLI upstream option); redirects followed'),
	'includes/UbuntuCveTracker.php' => array('fixed', 'ubuntu.com; https only, redirects followed'),
	'includes/UnsealClient.php' => array('fixed', 'Unix socket of the local unseal daemon'),
	'includes/WebPushDriver.php' => array('guard', 'WebPushDriver::is_push_service_url host allowlist at registration; redirects off'),
	'logic/setup_https_check_logic.php' => array('guard', 'UrlSafetyValidator::checkAndResolve() and pinned addresses for a visitor\'s name; the owner\'s webDir otherwise'),
	'plugins/dns_filtering/includes/ScrollDaddyApiClient.php' => array('admin', 'dns_filtering_dns_internal_url and secondary URL settings'),
	'plugins/dns_filtering/logic/purge_querylog_logic.php' => array('admin', 'dns_filtering_dns_internal_url setting'),
	'plugins/dns_filtering/logic/querylog_logic.php' => array('admin', 'dns_filtering_dns_internal_url setting'),
	'plugins/dns_filtering/logic/scan_url_logic.php' => array('guard', 'UrlSafetyValidator::checkAndResolve on every hop, address pinned; second call uses the DNS URL setting'),
	'plugins/dns_filtering/logic/test_domain_logic.php' => array('admin', 'dns_filtering_dns_internal_url setting'),
	'plugins/joinery_ai/includes/catalog/AiEndpointRegistry.php' => array('admin', 'AI endpoint base URL: a literal in the endpoint list or its base-URL setting'),
	'plugins/joinery_ai/includes/catalog/AiLocalDetect.php' => array('fixed', 'localhost on a fixed list of ports; redirects off'),
	'plugins/joinery_ai/includes/catalog/AiLocalModels.php' => array('admin', 'joinery_ai_local_base_url setting'),
	'plugins/joinery_ai/includes/llm/AnthropicProvider.php' => array('admin', 'Anthropic API address from the endpoint definition (default api.anthropic.com)'),
	'plugins/joinery_ai/includes/llm/OpenAiCompatibleProvider.php' => array('admin', 'Endpoint base URL from the AI endpoint registry (admin setting)'),
	'plugins/joinery_ai/includes/market_data/FinnhubProvider.php' => array('fixed', 'Finnhub API host'),
	'plugins/joinery_ai/recipe_tools/FetchUrlTool.php' => array('guard', 'UrlSafetyValidator::checkAndResolve on every hop, address pinned, redirects walked by hand'),
	'plugins/joinery_ai/recipe_tools/WebSearchTool.php' => array('fixed', 'Brave Search API (ENDPOINT constant)'),
	'plugins/joinery_markets/includes/sources/SchwabMarketSource.php' => array('fixed', 'api.schwabapi.com'),
	'plugins/mail_apps/includes/MailAppGateway.php' => array('admin', '127.0.0.1, or in a container the site\'s own mail name from settings'),
	'plugins/mailbox/includes/ImapIngestor.php' => array('guard', 'InboundImapAccount::resolveImapHost -> UrlSafetyValidator::checkAndResolve, address pinned'),
	'plugins/mailbox/includes/InboundEmailHealth.php' => array('fixed', '127.0.0.1:25'),
	'plugins/mailbox/includes/InboundEmailSetupCheck.php' => array('fixed', '127.0.0.1 (ports 25, 11332) and 8.8.8.8:53'),
	'plugins/mailbox/includes/listener_admin.php' => array('fixed', '127.0.0.1:25'),
	'plugins/mailbox/includes/MailboxSpamPolicy.php' => array('fixed', '127.0.0.1 milter port'),
	'plugins/mailbox/includes/RelayClient.php' => array('admin', 'Public address on the mail relay\'s record (mrl_public_ip), set at provisioning; no redirects'),
	'plugins/office_editor/includes/OfficeEditor.php' => array('fixed', '127.0.0.1:9980 (the local editor service)'),
	'plugins/persona_browser/includes/PersonaBrowserClient.php' => array('admin', 'persona_browser_endpoint setting'),
	'plugins/server_manager/data/managed_nodes_class.php' => array('open', 'Node site address can be a buyer\'s domain; a redirect is followed only on the same site (SameSiteFetch); no check of the address the name resolves to'),
	'plugins/server_manager/includes/domain_registrar/NamecheapRegistrar.php' => array('fixed', 'api.namecheap.com and its sandbox'),
	'plugins/server_manager/includes/EdgeOriginProbe.php' => array('open', 'Node site address can be a buyer\'s domain; no address check (redirects off)'),
	'plugins/server_manager/includes/GetJoineryApiClient.php' => array('admin', 'server_manager_getjoinery_api_url setting'),
	'plugins/server_manager/includes/JobCommandBuilder.php' => array('open', 'Node site address can be a buyer\'s domain; a redirect is followed only on the same site (SameSiteFetch); no check of the address the name resolves to'),
	'plugins/server_manager/includes/JobResultProcessor.php' => array('open', 'Node site address can be a buyer\'s domain; a redirect is followed only on the same site (SameSiteFetch); no check of the address the name resolves to'),
	'plugins/server_manager/includes/MovedSiteCheck.php' => array('open', 'Node site domain can be a buyer\'s domain; no address check (https only, redirects off)'),
	'plugins/server_manager/includes/NodeHealthProbe.php' => array('open', 'Node site address can be a buyer\'s domain; a redirect is followed only on the same site (SameSiteFetch); no check of the address the name resolves to'),
	'plugins/server_manager/includes/PackageFixChannel.php' => array('admin', 'upgrade_source setting; redirects followed, https only after a redirect'),
	'plugins/server_manager/includes/provisioning/ProvisionPendingSsl.php' => array('open', 'Node site address can be a buyer\'s domain; a redirect is followed only on the same site (SameSiteFetch); no check of the address the name resolves to'),
	'plugins/server_manager/includes/ProxiedOriginMove.php' => array('open', 'Node site domain can be a buyer\'s domain; no address check (https, redirects off)'),
	'plugins/server_manager/includes/ReleaseNotesDrafter.php' => array('admin', 'This site\'s own address or the upgrade_source setting; redirects followed'),
	'plugins/server_manager/includes/SiteCopyLiveRun.php' => array('admin', 'api.cloudflare.com, and the test zone name of the live copy test (run by the operator); redirects off'),
	'plugins/server_manager/includes/SiteRolloutPayload.php' => array('admin', 'Release source: this site or the upgrade_source setting; https only, redirects followed to https'),
	'plugins/server_manager/includes/Smtp2GoClient.php' => array('fixed', 'SMTP2GO API (API_BASE constant)'),
	'plugins/server_manager/includes/TrustedRouterClient.php' => array('fixed', 'trustedrouter.com'),
	'plugins/server_manager/logic/refresh_node_status_logic.php' => array('open', 'Node site address can be a buyer\'s domain; a redirect is followed only on the same site (SameSiteFetch); no check of the address the name resolves to'),
	'plugins/server_manager/tasks/RunNodeUptimeChecks.php' => array('admin', 'Machine address on the node record (mgn_host, must be an IP), port 443'),
	'plugins/store/includes/AppStoreHelper.php' => array('fixed', 'Apple App Store Server API (production or sandbox host constants)'),
	'plugins/store/includes/GooglePlayHelper.php' => array('admin', 'Google APIs; the token address comes from the service account file an admin saved'),
	'plugins/store/includes/PaypalHelper.php' => array('fixed', 'api-m.paypal.com or api-m.sandbox.paypal.com'),
	'utils/page_probe.php' => array('fixed', 'This site\'s own name pinned to its own vhost address or 127.0.0.1; redirects off'),
	'utils/upgrade.php' => array('admin', 'upgrade_source setting; archive links come from that source\'s answer'),
);

/** The connection-opening calls found in one file's code, comments and inline HTML left out. */
function outbound_calls_in(string $file): array {
	static $patterns = array(
		'curl_init'            => '/\bcurl_init\s*\(/',
		'curl_multi_init'      => '/\bcurl_multi_init\s*\(/',
		'Guzzle client'        => '/new\s+\\\\?(GuzzleHttp\\\\)?Client\s*\(/',
		'fsockopen'            => '/\bp?fsockopen\s*\(/',
		'stream_socket_client' => '/\bstream_socket_client\s*\(/',
		'get_headers'          => '/\bget_headers\s*\(/',
		'socket_connect'       => '/\bsocket_(connect|create)\s*\(/',
		'ftp, ssh or imap'     => '/\b(ftp_connect|ftp_ssl_connect|ssh2_connect|imap_open)\s*\(/',
		'SoapClient'           => '/new\s+\\\\?SoapClient\s*\(/',
		'read of an http address' => '/\b(file_get_contents|fopen|copy)\s*\(\s*[\'"]https?:/',
	);
	$code = '';
	foreach (token_get_all((string)file_get_contents($file)) as $t) {
		if (is_array($t) && in_array($t[0], array(T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML), true)) {
			continue;
		}
		$code .= is_array($t) ? $t[1] : $t;
	}
	$found = array();
	foreach ($patterns as $name => $re) {
		if (preg_match($re, $code)) {
			$found[] = $name;
		}
	}
	return $found;
}

/** Every PHP file under $root that opens a connection: path relative to $root => the calls. */
function outbound_callers_under(string $root): array {
	$root = rtrim($root, '/');
	$skip = '#^(vendor|tests|specs|node_modules|\.git)(/|$)|/(vendor|tests|node_modules)(/|$)#';
	$it = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
		new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
		function ($f) use ($root, $skip) {
			return !preg_match($skip, substr($f->getPathname(), strlen($root) + 1));
		}
	));
	$out = array();
	foreach ($it as $f) {
		if (substr($f->getFilename(), -4) !== '.php') {
			continue;
		}
		$calls = outbound_calls_in($f->getPathname());
		if ($calls) {
			$out[substr($f->getPathname(), strlen($root) + 1)] = $calls;
		}
	}
	ksort($out);
	return $out;
}

section('the search finds what it should');
$scratch = sys_get_temp_dir() . '/outbound_callers_' . bin2hex(random_bytes(4));
mkdir($scratch . '/tests', 0700, true);
file_put_contents($scratch . '/a.php', "<?php\n\$ch = curl_init(\$url);\n");
file_put_contents($scratch . '/b.php', "<?php\n// curl_init(\$url) in a comment\n/* fsockopen( */\n\$x = 'no call here';\n");
file_put_contents($scratch . '/c.php', "<?php\n\$c = new \\GuzzleHttp\\Client();\n\$s = stream_socket_client('tcp://x:1');\n\$t = file_get_contents('https://example.com/x');\n");
file_put_contents($scratch . '/tests/d.php', "<?php\ncurl_init();\n");
$found = outbound_callers_under($scratch);
check(array_keys($found) === array('a.php', 'c.php'), 'a file that calls curl_init is found; a comment and a file under tests/ are not', implode(' ', array_keys($found)));
check(($found['c.php'] ?? array()) === array('Guzzle client', 'stream_socket_client', 'read of an http address'), 'each kind of call is named', implode(', ', $found['c.php'] ?? array()));
foreach (array('a.php', 'b.php', 'c.php', 'tests/d.php') as $f) { unlink($scratch . '/' . $f); }
rmdir($scratch . '/tests');
rmdir($scratch);

section('every caller is listed, with who chooses the address');
$actual = outbound_callers_under(PathHelper::getIncludePath(''));
$unlisted = array_diff(array_keys($actual), array_keys($callers));
foreach ($unlisted as $path) {
	check(false, $path . ' opens a connection (' . implode(', ', $actual[$path]) . ') and is not listed',
		'use SafeHttpClient, or add the file to $callers in this test with who chooses the address');
}
check(count($unlisted) === 0, 'no file opens a connection without being listed');
$stale = array_diff(array_keys($callers), array_keys($actual));
check(count($stale) === 0, 'no listed file has stopped opening connections', implode(' ', $stale));

section('each entry says why');
$by = array('fixed' => 0, 'admin' => 0, 'guard' => 0, 'open' => 0);
$bad = array();
foreach ($callers as $path => $entry) {
	if (!is_array($entry) || count($entry) !== 2 || !isset($by[$entry[0]]) || strlen(trim((string)$entry[1])) < 10) {
		$bad[] = $path;
		continue;
	}
	$by[$entry[0]]++;
}
check(count($bad) === 0, 'every entry has one of the four reasons and says what it rests on', implode(' ', $bad));
$guards_named = true;
foreach ($callers as $path => $entry) {
	if ($entry[0] === 'guard' && !preg_match('/[A-Za-z]+::[A-Za-z_]+/', $entry[1])) {
		$guards_named = false;
	}
}
check($guards_named, 'every guard is named as a class and a method');

section('the files with no check yet are the known ones, and no more');
$open = array();
foreach ($callers as $path => $entry) {
	if ($entry[0] === 'open') {
		$open[] = $path;
	}
}
sort($open);
$known_open = array(
	'includes/ReleaseProvenance.php',
	'plugins/server_manager/data/managed_nodes_class.php',
	'plugins/server_manager/includes/EdgeOriginProbe.php',
	'plugins/server_manager/includes/JobCommandBuilder.php',
	'plugins/server_manager/includes/JobResultProcessor.php',
	'plugins/server_manager/includes/MovedSiteCheck.php',
	'plugins/server_manager/includes/NodeHealthProbe.php',
	'plugins/server_manager/includes/ProxiedOriginMove.php',
	'plugins/server_manager/includes/provisioning/ProvisionPendingSsl.php',
	'plugins/server_manager/logic/refresh_node_status_logic.php',
);
check($open === $known_open, 'the open set is exactly the known bug\'s files (it may only shrink)', implode(' ', array_diff($open, $known_open)));
check(true, count($callers) . ' callers: ' . $by['fixed'] . ' fixed, ' . $by['admin'] . ' admin, ' . $by['guard'] . ' guard, ' . $by['open'] . ' open');

harness_finish();
