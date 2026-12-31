<?php
/**
 * IncidentSourceDnsServer - plane:dns_server: a DNS server (the dns_filtering
 * plugin's) says its updates went wrong or stopped, that it blocks from an old
 * list, or that a site it filters for does not answer it
 * (specs/dns_servers_update_themselves.md WP4).
 *
 * A DNS server keeps its two programs at the released version by itself, so
 * nobody here starts an update and nobody would see one fail. Its /health says
 * how the last look went; the uptime check keeps the answer on the node's row
 * (NodeHealthProbe), and this reads it there.
 *
 * WHO IS HOSTILE: the server. The answer is its own words, held to their
 * shapes as they are read (NodeHealthProbe::SERVICE_WORDS), and a reason this
 * class has no words for is shown as "no reason given".
 *
 * Every age is measured to the answer, not to now: a server that has not
 * answered for days is plane:site_down's, and says nothing new here.
 *
 * Not raised:
 *   - for a held server: somebody chose it, and the node's page shows it;
 *   - for one that waits because the other server put the package back, once or
 *     for good: the other server's incident says it, and one fault is told once;
 *   - for a server that says none of this: an older program, or no DNS server.
 *
 * Each trouble is a part of the condition (IncidentSource), so a new one is
 * news while an older one is still open.
 *
 * @version 1.1
 */
class IncidentSourceDnsServer implements IncidentSource {

	const NAME = 'plane:dns_server';

	/** An update may wait, not be ready or find nobody to ask for this long, and the updater may not look for this long. */
	const BEHIND_SECONDS = 259200;
	/** A site may leave the server unanswered for this long. */
	const SOURCE_SECONDS = 3600;

	const UPDATER = '/opt/joinery-agent/tree/public_html/plugins/dns_filtering/provisioning/dns_server_update.sh';

	/** The updater's reasons, by state, in words. */
	const REASONS = array(
		'rolled_back' => array(
			'dns_once'   => 'the new DNS program did not serve; the previous one is back and serving, and the new one is tried once more on a later night',
			'caddy_once' => 'the new Caddy did not serve; the previous one is back and serving, and the new one is tried once more on a later night',
			'dns'        => 'the new DNS program did not serve, on two nights; the previous one is back and serving, and the new one is not tried again',
			'caddy'      => 'the new Caddy did not serve, on two nights; the previous one is back and serving, and the new one is not tried again',
			'dns_down'   => 'the new DNS program did not serve, and the previous one could not be put back or does not serve either; the server tries again every 15 minutes, unless its updates are held',
			'caddy_down' => 'the new Caddy did not serve, and the previous one could not be put back or does not serve either; the server tries again every 15 minutes, unless its updates are held',
		),
		'refused' => array(
			'signature'  => 'its signature, its entry in the public log or its contents are not right',
			'older'      => 'it is older than the package the server runs',
			'no_program' => 'it holds no program for this machine',
			'size'       => 'it unpacks to far more than a package of ours holds',
		),
		'waiting' => array(
			'peer_down'     => 'the other DNS server does not answer, or answers without filtering',
			'peer_first'    => 'the other DNS server goes first and has not had the package for an hour yet',
			'peer_put_back' => 'the other DNS server had to put the package back',
			'peer_swapping' => 'the other DNS server was changing a program at that moment',
			'peer_url'      => 'SCD_PEER_URL in its settings is not an https:// address, so the other DNS server cannot be asked',
			'address'       => 'which of the two DNS servers goes first cannot be told from their addresses',
			'stopped'       => 'its DNS service is switched off',
			'window'        => 'its quiet hours have not come yet',
		),
		'not_ready' => array(
			'prime'        => 'the new DNS program could not fill its cache, or failed its own check of blocking and answering',
			'dns'          => 'the DNS program does not answer',
			'caddy_config' => "the new Caddy does not accept this server's configuration",
			'caddy_name'   => 'the Caddyfile names no address to check Caddy by',
			'caddy_before' => 'the Caddy running there does not serve its address, so a new one could not be judged',
			'install'      => 'the files could not be written',
		),
		'cannot_look' => array(
			'server'   => 'the upgrade source did not say which package is released',
			'download' => 'the package could not be downloaded',
		),
	);

	public function name(): string {
		return self::NAME;
	}

	/** The updater's reason in words. */
	private static function reason(array $said): string {
		return self::REASONS[$said['update_state'] ?? ''][$said['update_reason'] ?? ''] ?? 'no reason given';
	}

	/** Seconds from a time the server named to its answer; null when it named none. */
	private static function age(array $said, string $key): ?int {
		if (!isset($said[$key])) {
			return null;
		}
		return strtotime($said['said_at'] . ' UTC') - strtotime($said[$key]);
	}

	/** A time as the server said it, readable: 2027-01-10 06:15 UTC. */
	private static function at(string $time): string {
		return substr($time, 0, 10) . ' ' . substr($time, 11, 5) . ' UTC';
	}

	/**
	 * The lines the node's page shows under Service, none for a machine that is
	 * no DNS server or runs an older program.
	 *
	 * @param array|null $said NodeHealthProbe::last_said()
	 * @return string[]
	 */
	public static function page_lines(?array $said): array {
		if ($said === null || !isset($said['blocklists_stale'])) {
			return array();
		}
		$lines = array(implode(' · ', array_filter(array(
			isset($said['service_version']) ? 'DNS program ' . $said['service_version'] : '',
			isset($said['caddy_version']) ? 'Caddy ' . $said['caddy_version'] : '',
			isset($said['update_package']) ? 'from package ' . $said['update_package'] : '',
		))));
		$looked = isset($said['update_checked']) ? ' Last looked ' . self::at($said['update_checked']) . '.' : '';
		switch ($said['update_state'] ?? '') {
			case '':
				$lines[] = 'Its updater has not looked yet.';
				break;
			case 'current':
				$lines[] = 'Up to date.' . $looked;
				break;
			case 'swapping':
				$lines[] = 'An update is being put in.' . $looked;
				break;
			case 'held':
				$lines[] = 'Updates are held on the server (/etc/scrolldaddy/hold_updates).' . $looked;
				break;
			case 'rolled_back':
				$lines[] = 'Package ' . ($said['update_tried'] ?? '') . ' was put back: ' . self::reason($said) . '.' . $looked;
				break;
			case 'refused':
				$lines[] = 'The released package was refused: ' . self::reason($said) . '.' . $looked;
				break;
			default:
				$lines[] = 'An update waits' . (isset($said['update_since']) ? ' since ' . self::at($said['update_since']) : '')
					. ': ' . self::reason($said) . '.' . $looked;
		}
		if ((int)$said['blocklists_stale'] > 0) {
			$lines[] = 'Blocks from an old list: ' . ($said['blocklists_stale_names'] ?? $said['blocklists_stale'] . ' categories') . '.';
		}
		return array_values(array_filter($lines));
	}

	/** The verdict for one answer, or null when nothing in it is wrong. Pure. */
	public static function verdict_of(?array $said): ?array {
		if ($said === null) {
			return null;
		}
		$titles = array();
		$detail = array();
		$parts  = array();
		$severity = IncidentRecord::SEVERITY_WARNING;
		$state  = $said['update_state'] ?? '';
		$reason = $said['update_reason'] ?? '';
		$since  = self::age($said, 'update_since');
		$looked = self::age($said, 'update_checked');

		if ($state === 'rolled_back') {
			$tried = $said['update_tried'] ?? 'unknown';
			$titles[] = 'A DNS server put an update back: package ' . $tried;
			$twice = in_array($reason, array('dns', 'caddy'), true);
			$detail['Put back'] = 'package ' . $tried . ': ' . self::reason($said) . '. The other DNS server '
				. ($twice ? 'does not try the package either.' : 'waits meanwhile.');
			$detail['Possible cause'] = 'the new program, or a server too busy to answer in the first half minute after the change: '
				. 'an attack, many queries or little memory.'
				. ($twice ? ' To have it tried again, delete /var/lib/scrolldaddy-update/put_back on the server.' : '');
			// The second time is news: from then on nothing happens by itself.
			$parts[] = ($twice ? 'put back twice ' : 'put back ') . $tried;
			if (substr($reason, -5) === '_down') {
				$severity = IncidentRecord::SEVERITY_CRITICAL;
				// News of its own: the second try can end so, and the first may have been ignored by then.
				$parts[] = 'does not serve since ' . $tried;
			}
		} elseif ($state === 'refused') {
			$titles[] = 'A DNS server refused the released package';
			$detail['Refused'] = 'the package was not installed: ' . self::reason($said) . '.';
			$parts[] = 'refused ' . ($reason !== '' ? $reason : 'package');
		} elseif (in_array($state, array('waiting', 'not_ready', 'cannot_look'), true) && $reason !== 'peer_put_back'
				&& $since !== null && $since > self::BEHIND_SECONDS) {
			$titles[] = 'A DNS server has not been able to update for ' . intdiv($since, 86400) . ' days';
			$detail['Not updated'] = 'since ' . self::at($said['update_since']) . ': ' . self::reason($said) . '.';
			$parts[] = 'behind';
		}

		// A program that says how old its lists are is one that is kept current
		// by an updater: one with no record after days up has none running.
		$never = $looked === null && isset($said['blocklists_stale']) && (int)($said['service_uptime_seconds'] ?? 0) > self::BEHIND_SECONDS;
		if ($state !== 'held' && ($never || ($looked !== null && $looked > self::BEHIND_SECONDS))) {
			$titles[] = 'A DNS server no longer looks for updates';
			$detail['Not looking'] = ($looked === null ? 'its updater has never looked' : 'its updater last looked ' . self::at($said['update_checked']))
				. '. It should every night: its timer joinery-dns-update.timer is not running, or not installed.';
			$parts[] = 'not looking';
		}
		if ((int)($said['blocklists_stale'] ?? 0) > 0) {
			$titles[] = 'A DNS server blocks from an old list';
			$detail['Old lists'] = ($said['blocklists_stale_names'] ?? $said['blocklists_stale'] . ' categories')
				. ': not downloaded for three days or more. The server blocks by the last copy it has. Its log says which address fails; '
				. "the addresses are in the dns_filtering plugin's blocklist_sources.json.";
			$parts[] = 'old lists';
		}
		$down = self::age($said, 'source_down_since');
		if ($down !== null && $down > self::SOURCE_SECONDS) {
			$titles[] = 'A DNS server gets no answer from a site it filters for';
			$detail['No answer from a site'] = 'since ' . self::at($said['source_down_since'])
				. ". The server filters by the site's last answer; what members change there does not take effect.";
			$parts[] = 'site';
		}
		if ($parts === array()) {
			return null;
		}
		if (count($titles) > 1) {
			$titles[0] .= ', and ' . (count($titles) - 1) . ' more';
		}
		$runs = implode(', ', array_filter(array(
			isset($said['service_version']) ? 'DNS program ' . $said['service_version'] : '',
			isset($said['caddy_version']) ? 'Caddy ' . $said['caddy_version'] : '',
			isset($said['update_package']) ? 'package ' . $said['update_package'] : '',
		)));
		if ($runs !== '') {
			$detail['Runs'] = $runs;
		}
		$detail['Reported'] = substr($said['said_at'], 0, 16) . ' UTC';
		$detail['Look on the server'] = 'journalctl -u joinery-dns-update for what the updater did; bash ' . self::UPDATER . ' now looks again at once.';
		return array('title' => $titles[0], 'severity' => $severity, 'detail' => $detail, 'parts' => $parts);
	}

	public function evaluate(ManagedNode $node): ?array {
		return self::verdict_of(NodeHealthProbe::last_said($node->get('mgn_last_status_data')));
	}

	public function cleared_text(ManagedNode $node): string {
		$said = NodeHealthProbe::last_said($node->get('mgn_last_status_data'));
		if ($said === null || !isset($said['blocklists_stale'])) {
			return 'The server no longer says how its updates, its lists and its sites are.';
		}
		return ($said['update_state'] ?? '') === 'held'
			? 'The server reports nothing wrong; its updates are held.'
			: 'The server reports its updates, its lists and its sites are in order.';
	}
}
