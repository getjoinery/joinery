<?php
/**
 * DnsServerPublisher - compiles the DNS program into the dns_filtering plugin
 * at publish time.
 *
 * A DNS server has no compiler: dns_server_update.sh takes the program from
 * provisioning/dns-server-bin/scrolldaddy-dns-x86_64 in the released plugin.
 *
 * For x86_64 only: every DNS server is one. The folder it builds into holds
 * nothing else, because a build replaces the whole folder.
 *
 * Listed in GoBinaryPublisher::PLUGIN_PUBLISHERS, so publish builds it before
 * the plugin archives, the release statement records it as scrolldaddy-dns/x86_64,
 * and the verifier rebuilds it from the commit. The mechanics are
 * GoBinaryPublisher's; this class names the program.
 *
 * @version 1.0
 */

class DnsServerPublisher extends GoBinaryPublisher {

	const SOURCE_SUBDIR = 'public_html/plugins/dns_filtering/provisioning/dns-server';
	const BIN_SUBDIR    = 'public_html/plugins/dns_filtering/provisioning/dns-server-bin';
	const BINARY        = 'scrolldaddy-dns';
	const LABEL         = 'DNS server';
	const CACHE_ROOT    = 'joinery-dns-server-build';
	const ARCHES        = array('x86_64' => 'amd64');
}
?>
