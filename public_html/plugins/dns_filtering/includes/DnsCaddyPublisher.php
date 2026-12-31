<?php
/**
 * DnsCaddyPublisher - compiles the DNS servers' web server into the
 * dns_filtering plugin at publish time.
 *
 * It is Caddy with the Cloudflare DNS module, which the wildcard certificate
 * needs and no Ubuntu package carries. dns_server_update.sh takes it from
 * provisioning/caddy-bin/scrolldaddy-caddy-x86_64 in the released plugin.
 *
 * For x86_64 only: every DNS server is one. The folder it builds into holds
 * nothing else, because a build replaces the whole folder.
 *
 * Listed in GoBinaryPublisher::PLUGIN_PUBLISHERS, so publish builds it before
 * the plugin archives, the release statement records it as scrolldaddy-caddy/x86_64,
 * and the verifier rebuilds it from the commit. The mechanics are
 * GoBinaryPublisher's; this class names the program.
 *
 * @version 1.0
 */

class DnsCaddyPublisher extends GoBinaryPublisher {

	const SOURCE_SUBDIR = 'public_html/plugins/dns_filtering/provisioning/caddy';
	const BIN_SUBDIR    = 'public_html/plugins/dns_filtering/provisioning/caddy-bin';
	const BINARY        = 'scrolldaddy-caddy';
	const LABEL         = 'DNS servers\' Caddy';
	const CACHE_ROOT    = 'joinery-dns-caddy-build';
	const ARCHES        = array('x86_64' => 'amd64');
}
?>
