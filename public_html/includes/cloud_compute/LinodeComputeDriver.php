<?php
/**
 * LinodeComputeDriver - Linode API v4 implementation of CloudComputeProvider.
 *
 * Acts on the account that issued the bearer token (the customer's), so
 * instances it creates are billed by Linode to the customer. Requires the
 * 'linodes:read_write' OAuth scope.
 *
 * @version 1.29 - CloudInstancesByLabel: the instances holding a label
 * @version 1.28 - the transfer check reads an instance's locks from v4beta, the only version that answers them; locks it
 *                cannot read are a blocker, not a pass
 * @version 1.27 - regionSupportsMetadata() reads the region answer regionInfo() keeps: one request per region, not two per create
 * @version 1.26 - CloudFirstBootScript: the Metadata service where the region has it, else a private StackScript per
 *                template; CloudRebuildFirstBoot, since a rebuild takes both (specs/server_rollouts.md D3)
 * @version 1.25 - createInstance() asks TestCloudCleanup::refuse_oversized_server() first: a test account makes nothing bigger than its size limit
 * @version 1.24 - a refused call carries Linode's own words (CloudComputeException::$provider_reason)
 * @version 1.23 - every new instance is created with swap_size 0 unless the caller names one: Linode's default
 *                512 MB swap disk is plain disk swap, which keeps memory a vault key reached on a disk; the
 *                host's swap is compressed memory (host_swap.sh)
 * @version 1.22 - a new instance asks for configuration-profile interfaces (interface_generation legacy_config), and
 *                addressReport says which generation an instance is on: an address a Linode-generation interface
 *                holds cannot be swapped (fleet_security_patching B8)
 * @version 1.21 - listInstances carries each instance's image, for the list of every machine we pay for
 *                (fleet_security_patching WP8)
 * @version 1.20 - instanceTypes and defaultInstanceType take a region, which changes nothing here (B31)
 * @version 1.19 - CloudInstanceTypes (its plans; us-east, g6-nanode-1 and Ubuntu 26.04 as the defaults) and CloudTokenScopes
 *                (specs/site_copy_anything_to_anything.md D2)
 * @version 1.18 - CloudKeyExpiry: the key's own expiry from profile/tokens, matched by its first 16 characters,
 *                which any scoped key may read (B77)
 * @version 1.17 - CloudVolumeFacts: a Block Storage volume's own encryption, by the path Linode gives it on the
 *                  instance (/dev/disk/by-id/scsi-0Linode_Volume_<label>)
 * @version 1.16 - CloudProviderEvents: account/events for one instance (its disks' and backups' too), and the
 *                instance an address belongs to
 * @version 1.15 - createInstance() sends disk_encryption only where the region offers Linode's "Disk Encryption"
 *                (refusing 'disabled' in a distributed region, where it cannot be turned off) and swap_size when
 *                given; normalize() reports the instance's disk_encryption; CloudRegionFacts: regions() and
 *                regionInfo() carry each region's site_type and the disk-encryption capability
 *                (specs/hosted_data_promise_disk_encryption.md D1a, D10)
 * @version 1.14 - CloudAccountCleanup: accountCompany() (the account's company field alone), listVolumes(),
 *                deleteVolume(); listInstances() carries each instance's tags
 *                (specs/test_cloud_account_and_prod_management.md WP3)
 * @version 1.13 - CloudMachineTransfer: listInstances() (every page) and getInstanceTransfer(); Linode's
 *                figure leaves out same-data-center IPv6 in both directions (measured 2026-10-06)
 * @version 1.12 - tokenScopes() (the scopes Linode reports for the token, from X-OAuth-Scopes) and
 *                missingScopes(): a token short of a scope is named when it is saved, not at its first refusal
 * @version 1.11 - instanceTypes(): the shared-CPU plans with their memory and disk
 * @version 1.10 - CloudAccountIdentity: accountName() from the account's company, else the token's user
 * @version 1.9 - CloudAddressSwap: addressReport (public IPv4s, IPv6, Network Helper by the instance's
 *                interface generation), ipAddress, assignIpv4 (POST networking/ips/assign), instanceFirewalls,
 *                rebootInstance (specs/site_copy.md WP12). The swap needs ips:read_write.
 * @version 1.8 - a transport failure (timeout, DNS, refused connection) is a CloudComputeException too, so a
 *                path carrying the transfer code is redacted on every failure, not only an HTTP error
 * @version 1.7 - CloudInstanceTransfers: the provider-side eligibility check, create, status and cancel of a
 *                Service Transfer (specs/managed_to_self_hosted_transfer.md §2, §3). Creating one needs
 *                account:read_write; the check also reads firewalls and volumes. The transfer token never
 *                appears in an exception message.
 * @version 1.6 - the instance report carries its region; regionSupportsMetadata() refuses a blank region
 * @version 1.5 - the instance report carries ipv6 (Linode's addr/128, prefix stripped) beside the first public IPv4
 * @version 1.4 - shutdownInstance()/bootInstance() (POST …/shutdown, …/boot) and getTransfer()
 *                (GET account/transfer): the hosted tier's only automatic lever is power, and
 *                the transfer figure it watches is the account pool's, not an instance's.
 * @version 1.3 - user_data (the Metadata service; cloud-init, base64) and a StackScript
 *                fallback; regions() (the token step called it and no driver had it, so a
 *                bad token was never caught)
 *                on createInstance/rebuildInstance, regionSupportsMetadata(),
 *                ensureStackScript() - how a relay is born configured
 *                (specs/relay_without_a_shell.md). No root password when user-data
 *                is the whole mechanism: the driver mints one the platform never
 *                sees, because the API insists on one.
 * @version 1.2 - rebuildInstance().
 */

require_once(PathHelper::getComposerAutoloadPath());
require_once(PathHelper::getIncludePath('includes/cloud_compute/CloudComputeProvider.php'));

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;

class LinodeComputeDriver implements CloudComputeProvider, CloudInstanceTransfers, CloudAddressSwap, CloudAccountIdentity, CloudInstancesByLabel, CloudAccountCleanup, CloudRegionFacts, CloudProviderEvents, CloudVolumeFacts, CloudKeyExpiry, CloudInstanceTypes, CloudTokenScopes, CloudFirstBootScript, CloudRebuildFirstBoot {

	const API_BASE = 'https://api.linode.com/v4/';

	/** Where and at what size a form starts. */
	const DEFAULT_REGION = 'us-east';
	const DEFAULT_TYPE = 'g6-nanode-1';
	const DEFAULT_IMAGE = 'linode/ubuntu26.04';

	/** The region capability under which Linode offers (and can turn off) its own disk encryption. */
	const DISK_ENCRYPTION_CAPABILITY = 'Disk Encryption';

	/** @var Client */
	private $http;
	/** @var string */
	private $access_token;
	/** @var array regionInfo() answers already read, by region id */
	private $region_facts = array();

	public function __construct(string $access_token, ?Client $http = null) {
		$this->access_token = $access_token;
		$this->http = $http ?: new Client([
			'base_uri'        => self::API_BASE,
			'timeout'         => 30,
			'connect_timeout' => 10,
		]);
	}

	public function createInstance(array $opts): array {
		foreach (array('label', 'region', 'type', 'image') as $required) {
			if (empty($opts[$required])) {
				throw new CloudComputeException('createInstance missing required option: ' . $required);
			}
		}
		// The test account's size limit, before anything is made.
		if (class_exists('TestCloudCleanup')) {
			TestCloudCleanup::refuse_oversized_server($this, (string)$opts['type']);
		}
		$body = array(
			'label'     => $opts['label'],
			'region'    => $opts['region'],
			'type'      => $opts['type'],
			'image'     => $opts['image'],
			'root_pass' => self::rootPassword($opts),
			'booted'    => true,
			// Configuration-profile interfaces, never the account's default: an
			// address held by a Linode-generation interface cannot be swapped
			// (Linode: "IP Address X is used by an interface"), and a site copy
			// keeps its address by a swap (fleet_security_patching B8). The
			// upgrade to Linode interfaces is one-way, so a machine made on them
			// could never be swapped.
			'interface_generation' => 'legacy_config',
		);
		if (!empty($opts['authorized_keys'])) {
			$body['authorized_keys'] = array_values($opts['authorized_keys']);
		}
		$this->applyFirstBoot($body, $opts);
		$this->applyDiskEncryption($body, $opts);
		// No swap disk unless asked: Linode's default is a plain disk, and the
		// host's swap is compressed memory (host_swap.sh), so no create path
		// can leave a box swapping to a disk by forgetting to say so.
		$body['swap_size'] = isset($opts['swap_size']) ? max(0, (int)$opts['swap_size']) : 0;
		return $this->normalize($this->request('POST', 'linode/instances', $body));
	}

	/**
	 * Linode's own disk encryption is a region capability, on by default where
	 * the region offers it, and fixed at create. The field is sent only where
	 * the region lists the capability: elsewhere there is no layer to turn
	 * off. A distributed (edge) region keeps it on always and refuses
	 * 'disabled', so that is refused here, before anything is created, rather
	 * than stacked silently (CloudComputeProvider::createInstance).
	 */
	private function applyDiskEncryption(array &$body, array $opts): void {
		$layer = (string)($opts['disk_encryption'] ?? '');
		if ($layer === '') {
			return;
		}
		if (!in_array($layer, array('enabled', 'disabled'), true)) {
			throw new CloudComputeException("createInstance: disk_encryption is 'enabled' or 'disabled', not '{$layer}'.", 400);
		}
		$region = $this->regionInfo((string)$opts['region']);
		if ($layer === 'disabled' && $region['site_type'] === 'distributed') {
			throw new CloudComputeException("Region {$region['id']} is a distributed region: Linode's disk encryption is always "
				. 'on there and cannot be turned off.', 400);
		}
		if ($region['disk_encryption']) {
			$body['disk_encryption'] = $layer;
		} elseif ($layer === 'enabled') {
			throw new CloudComputeException("Region {$region['id']} does not offer Linode's disk encryption.", 400);
		}
	}

	public function getInstance(string $instance_id): array {
		return $this->normalize($this->request('GET', 'linode/instances/' . rawurlencode($instance_id)));
	}

	public function rebuildInstance(string $instance_id, array $opts): array {
		if (empty($opts['image'])) {
			throw new CloudComputeException('rebuildInstance missing required option: image');
		}
		$body = array(
			'image'     => $opts['image'],
			'root_pass' => self::rootPassword($opts),
			'booted'    => true,
		);
		if (!empty($opts['authorized_keys'])) {
			$body['authorized_keys'] = array_values($opts['authorized_keys']);
		}
		$this->applyFirstBoot($body, $opts);
		// Linode keeps the Linode object and its IPv4 across a rebuild; only the
		// disks and configuration profiles are replaced.
		return $this->normalize($this->request('POST',
			'linode/instances/' . rawurlencode($instance_id) . '/rebuild', $body));
	}

	/**
	 * The regions this account may create in, keyed by id, each as
	 * regionInfo() shapes it. Also the cheapest live check that a token works,
	 * which is what the relay setup's token step uses it for.
	 */
	public function regions(): array {
		$listing = $this->request('GET', 'regions');
		$out = array();
		foreach ((array)($listing['data'] ?? array()) as $region) {
			$facts = self::regionFacts((array)$region);
			if ($facts['id'] !== '') {
				$out[$facts['id']] = $facts;
			}
		}
		return $out;
	}

	/**
	 * One region: id, label, site_type ('core' / 'distributed'), and whether it
	 * offers the provider's disk encryption. Remembered for this driver's
	 * life, so a caller's check before a create and the create itself ask once.
	 */
	public function regionInfo(string $region): array {
		// A blank region would ask GET regions/, the list of every region.
		if (trim($region) === '') {
			throw new CloudComputeException('regionInfo needs a region');
		}
		if (!isset($this->region_facts[$region])) {
			$facts = self::regionFacts($this->request('GET', 'regions/' . rawurlencode($region)));
			if ($facts['id'] === '') {
				$facts['id'] = $region;
			}
			$this->region_facts[$region] = $facts;
		}
		return $this->region_facts[$region];
	}

	private static function regionFacts(array $region): array {
		$capabilities = isset($region['capabilities']) && is_array($region['capabilities']) ? $region['capabilities'] : array();
		$id = (string)($region['id'] ?? '');
		return array(
			'id'              => $id,
			'label'           => (string)($region['label'] ?? $id),
			'site_type'       => strtolower((string)($region['site_type'] ?? '')),
			'disk_encryption' => in_array(self::DISK_ENCRYPTION_CAPABILITY, $capabilities, true),
			'metadata'        => in_array('Metadata', $capabilities, true),
		);
	}

	/**
	 * Does a region offer the Metadata service, which is what carries cloud-init
	 * user-data? Regions without it take the StackScript fallback.
	 */
	public function regionSupportsMetadata(string $region): bool {
		// A blank region would ask GET regions/ — the list of every region, with
		// no capabilities at its top — and read as "no Metadata here".
		if (trim($region) === '') {
			throw new CloudComputeException('regionSupportsMetadata needs a region');
		}
		return !empty($this->regionInfo($region)['metadata']);
	}

	/**
	 * Find this account's private StackScript by label, or create it. Returns
	 * its id. The script's content is compared and updated when it drifted, so
	 * a release that changes the first-boot template reaches the next run.
	 *
	 * @param string[] $images the image ids the script may run on
	 */
	public function ensureStackScript(string $label, string $script, array $images): string {
		$filter = json_encode(array('label' => $label, 'mine' => true));
		$listing = $this->request('GET', 'linode/stackscripts', null, array('X-Filter' => $filter));
		foreach ((array)($listing['data'] ?? array()) as $existing) {
			if ((string)($existing['label'] ?? '') !== $label) {
				continue;
			}
			$id = (string)($existing['id'] ?? '');
			if ($id !== '' && ((string)($existing['script'] ?? '') !== $script
					|| array_values((array)($existing['images'] ?? array())) !== array_values($images))) {
				$this->request('PUT', 'linode/stackscripts/' . rawurlencode($id),
					array('script' => $script, 'images' => array_values($images)));
			}
			if ($id !== '') {
				return $id;
			}
		}
		$created = $this->request('POST', 'linode/stackscripts', array(
			'label'       => $label,
			'description' => 'Joinery first boot (' . $label . '); kept in step by the site that creates its servers.',
			'images'      => array_values($images),
			'is_public'   => false,
			'script'      => $script,
		));
		return (string)($created['id'] ?? '');
	}

	/**
	 * CloudFirstBootScript: the Metadata service carries the rendered script as
	 * user_data where the region has it. Where it does not, a private
	 * StackScript of this account's, one per template and kept in step with it,
	 * runs the template with the fields as its UDF values. A region whose
	 * capabilities cannot be read is tried with user_data, which most regions
	 * take; one that ignores it shows why in the server's console.
	 */
	public function firstBootOptions(string $region, string $rendered, string $template, array $fields): array {
		$metadata = true;
		try {
			$metadata = $this->regionSupportsMetadata($region);
		} catch (\Throwable $e) {
			$metadata = true;
		}
		if ($metadata) {
			return array('user_data' => $rendered);
		}
		$values = FirstBootScript::normalise($fields);
		// One StackScript per template: named by the file for people, and by
		// a hash of its path within the tree so two templates sharing a file
		// name (first_boot.sh in two plugins) never share one.
		$in_tree = preg_replace('#^.*/public_html/#', '', $template);
		$label = 'joinery-' . trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower(basename($template, '.sh'))), '-')
			. '-' . substr(sha1((string)$in_tree), 0, 8);
		$id = $this->ensureStackScript(substr($label, 0, 128),FirstBootScript::withFieldsHeader($template, array_keys($values)),
			array($this->defaultImage()));
		return array('stackscript_id' => $id, 'stackscript_data' => $values);
	}

	/**
	 * user_data goes to the Metadata service base64-encoded; a StackScript rides
	 * as its id plus the UDF values. Both are fields of the same create/rebuild
	 * call, so neither is a provider process of its own.
	 */
	private function applyFirstBoot(array &$body, array $opts): void {
		if (!empty($opts['user_data'])) {
			$body['metadata'] = array('user_data' => base64_encode((string)$opts['user_data']));
		}
		if (!empty($opts['stackscript_id'])) {
			$body['stackscript_id'] = (int)$opts['stackscript_id'];
			$body['stackscript_data'] = (array)($opts['stackscript_data'] ?? array());
		}
	}

	/**
	 * The API requires a root password on create and rebuild. When the caller
	 * has none to give - a relay is reached only through its own API and the
	 * platform records no root password - one is minted here and forgotten.
	 */
	private static function rootPassword(array $opts): string {
		if (!empty($opts['root_pass'])) {
			return (string)$opts['root_pass'];
		}
		return 'Aa1!' . bin2hex(random_bytes(20));
	}

	public function deleteInstance(string $instance_id): void {
		$this->request('DELETE', 'linode/instances/' . rawurlencode($instance_id));
	}

	public function shutdownInstance(string $instance_id): void {
		$this->request('POST', 'linode/instances/' . rawurlencode($instance_id) . '/shutdown');
	}

	public function bootInstance(string $instance_id): void {
		$this->request('POST', 'linode/instances/' . rawurlencode($instance_id) . '/boot');
	}

	/**
	 * The account's transfer pool for the current billing period. Linode
	 * reports it in GB as used / quota / billable.
	 */
	public function getTransfer(): array {
		$t = $this->request('GET', 'account/transfer');
		return array(
			'used_gb'     => (float)($t['used'] ?? 0),
			'quota_gb'    => (float)($t['quota'] ?? 0),
			'billable_gb' => (float)($t['billable'] ?? 0),
		);
	}

	// ── Each machine's transfer (CloudMachineTransfer) ───────────────────────

	public function listInstances(): array {
		$out = array();
		$page = 1;
		do {
			$result = $this->request('GET', 'linode/instances?page_size=500&page=' . $page);
			foreach ((array)($result['data'] ?? array()) as $instance) {
				$row = $this->normalize($instance);
				$row['ipv4_public'] = array();
				foreach ((array)($instance['ipv4'] ?? array()) as $candidate) {
					if (!preg_match('/^(10\.|172\.(1[6-9]|2[0-9]|3[01])\.|192\.168\.)/', (string)$candidate)) {
						$row['ipv4_public'][] = (string)$candidate;
					}
				}
				$row['created'] = self::utc((string)($instance['created'] ?? ''));
				// The image it was made from (linode/ubuntu24.04): the machine
				// list reads its release from it where no report says better.
				$row['image'] = (string)($instance['image'] ?? '');
				$row['tags'] = array_values(array_map('strval', (array)($instance['tags'] ?? array())));
				unset($row['ip']);
				$out[] = $row;
			}
			$pages = (int)($result['pages'] ?? 1);
			$page++;
		} while ($page <= $pages);
		return $out;
	}

	public function instancesLabelled(string $label): array {
		return array_values(array_filter($this->listInstances(), function ($i) use ($label) { return $i['label'] === $label; }));
	}

	/**
	 * Linode's own figure: `used` in bytes, `quota` and `billable` in GB.
	 * Traffic to another machine in the same data center over IPv6 is not in
	 * it, either way.
	 */
	public function getInstanceTransfer(string $instance_id): array {
		$t = $this->request('GET', 'linode/instances/' . rawurlencode($instance_id) . '/transfer');
		return array(
			'used_bytes'  => (int)($t['used'] ?? 0),
			'quota_gb'    => (float)($t['quota'] ?? 0),
			'billable_gb' => (float)($t['billable'] ?? 0),
		);
	}

	public function setReverseDns(string $instance_id, string $ip, string $hostname): array {
		$result = $this->request('PUT',
			'linode/instances/' . rawurlencode($instance_id) . '/ips/' . rawurlencode($ip),
			array('rdns' => $hostname));
		return array(
			'ip'   => (string)($result['address'] ?? $ip),
			'rdns' => (string)($result['rdns'] ?? ''),
		);
	}

	// ── IP swap (CloudAddressSwap) ────────────────────────────────────────────

	public function addressReport(string $instance_id): array {
		$base = 'linode/instances/' . rawurlencode($instance_id);
		$instance = $this->request('GET', $base);
		$out = $this->normalize($instance);
		$public = array();
		$ips = $this->request('GET', $base . '/ips');
		foreach ((array)($ips['ipv4']['public'] ?? array()) as $ip) {
			if (!empty($ip['address'])) {
				$public[] = (string)$ip['address'];
			}
		}
		$out['ipv4_public'] = $public;
		// legacy_config or linode: a swap refuses the second (B8).
		$out['interface_generation'] = (string)($instance['interface_generation'] ?? '');
		if (!empty($ips['ipv6']['slaac']['address'])) {
			$out['ipv6'] = strtolower((string)$ips['ipv6']['slaac']['address']);
		}
		// Network Helper writes the address into the machine's network config
		// at boot. Where it is set depends on the instance's generation: the
		// Linode-interfaces generation has one setting for the instance, the
		// legacy one a helper flag on each configuration profile.
		$out['network_helper'] = null;
		try {
			if ((string)($instance['interface_generation'] ?? '') === 'linode') {
				$settings = $this->request('GET', $base . '/interfaces/settings');
				if (array_key_exists('network_helper', $settings)) {
					$out['network_helper'] = (bool)$settings['network_helper'];
				}
			} else {
				$configs = (array)($this->request('GET', $base . '/configs')['data'] ?? array());
				if ($configs) {
					$on = true;
					foreach ($configs as $config) {
						$on = $on && !empty($config['helpers']['network']);
					}
					$out['network_helper'] = $on;
				}
			}
		} catch (CloudComputeException $e) {
			$out['network_helper'] = null;
		}
		return $out;
	}

	public function ipAddress(string $address): array {
		$ip = $this->request('GET', 'networking/ips/' . rawurlencode($address));
		return array(
			'address'     => (string)($ip['address'] ?? $address),
			'instance_id' => isset($ip['linode_id']) ? (string)$ip['linode_id'] : '',
			'rdns'        => (string)($ip['rdns'] ?? ''),
		);
	}

	// ── The activity log (CloudProviderEvents) ──────────────────────────────

	/**
	 * account/events for one instance: its own, its disks' and its backups'
	 * (Linode files those under the instance's id, each with its own entity
	 * type, and refuses an id filter without a type, so one query a type).
	 */
	public function instanceEvents(string $instance_id, string $since_utc): array {
		$out = array();
		foreach (array('linode', 'disks', 'backups') as $type) {
			foreach ($this->instanceEventsOfType($instance_id, $type, $since_utc) as $e) {
				$out[] = $e;
			}
		}
		usort($out, function ($a, $b) { return strcmp($a['time'], $b['time']); });
		return $out;
	}

	private function instanceEventsOfType(string $instance_id, string $type, string $since_utc): array {
		$filter = json_encode(array('entity.id' => (int)$instance_id, 'entity.type' => $type,
			'created' => array('+gte' => str_replace(' ', 'T', $since_utc)),
			'+order_by' => 'created', '+order' => 'asc'));
		$out = array();
		$page = 1;
		do {
			$result = $this->request('GET', 'account/events?page_size=100&page=' . $page, null, array('X-Filter' => $filter));
			foreach ((array)($result['data'] ?? array()) as $e) {
				$via = is_array($e['secondary_entity'] ?? null)
					? (string)($e['secondary_entity']['type'] ?? '') . ':' . (string)($e['secondary_entity']['label'] ?? '') : '';
				$out[] = array(
					'action'  => (string)($e['action'] ?? ''),
					'time'    => self::utc((string)($e['created'] ?? '')),
					'status'  => (string)($e['status'] ?? ''),
					'message' => (string)($e['message'] ?? ''),
					'entity'  => (string)($e['entity']['type'] ?? $type),
					'via'     => $via,
				);
			}
			$pages = (int)($result['pages'] ?? 1);
			$page++;
		} while ($page <= $pages && $page <= 10);
		return $out;
	}

	public function instanceForAddress(string $address): string {
		try {
			return $this->ipAddress($address)['instance_id'];
		} catch (CloudComputeException $e) {
			if ($e->getCode() === 404) {
				return '';
			}
			throw $e;
		}
	}

	public function assignIpv4(string $region, array $assignments): void {
		$list = array();
		foreach ($assignments as $address => $instance_id) {
			$list[] = array('address' => (string)$address, 'linode_id' => (int)$instance_id);
		}
		$this->request('POST', 'networking/ips/assign', array('region' => $region, 'assignments' => $list));
	}

	public function instanceFirewalls(string $instance_id): array {
		$out = array();
		$listing = $this->request('GET', 'linode/instances/' . rawurlencode($instance_id) . '/firewalls');
		foreach ((array)($listing['data'] ?? array()) as $fw) {
			if (isset($fw['id'])) {
				$out[(string)$fw['id']] = (string)($fw['label'] ?? $fw['id']);
			}
		}
		return $out;
	}

	public function rebootInstance(string $instance_id): void {
		$this->request('POST', 'linode/instances/' . rawurlencode($instance_id) . '/reboot');
	}

	// ── Service Transfer (CloudInstanceTransfers) ─────────────────────────────

	/**
	 * Linode refuses a transfer of an instance with any of these attached, at
	 * create and again at accept. Checking first is for a clear page; the
	 * create call's own reason is still the last word, since something can be
	 * attached between the check and the create.
	 *
	 * A check that cannot be asked (a token missing the scope, an outage) is a
	 * blocker that says so: "could not look" must never read as "nothing there".
	 */
	public function transferEligibility(string $instance_id): array {
		$base = 'linode/instances/' . rawurlencode($instance_id);
		$out = array();
		$add = function (string $key, string $label, string $result, string $detail = '', string $fix = '') use (&$out) {
			$out[] = array('key' => $key, 'label' => $label, 'result' => $result, 'detail' => $detail, 'fix' => $fix);
		};

		try {
			$instance = $this->request('GET', $base);
		} catch (CloudComputeException $e) {
			if ((int)$e->getCode() === 404) {
				$add('instance', 'The instance is on this account', 'blocker',
					'Instance ' . $instance_id . ' is not on the operator\'s Linode account.',
					'Nothing to hand over from here: the instance was deleted or has already moved.');
				return $out;
			}
			throw $e;
		}
		$add('instance', 'The instance is on this account', 'pass');

		$this->transferLockCheck($add, $base);

		$this->transferListCheck($add, 'firewalls', 'No Cloud Firewall attached', $base . '/firewalls',
			'Cloud Firewall', 'Detach the firewall from the instance in Cloud Manager.');
		$this->transferListCheck($add, 'volumes', 'No Block Storage volume attached', $base . '/volumes',
			'Volume', 'Detach the volume. Data on it does not move with the instance.');
		$this->transferListCheck($add, 'nodebalancers', 'Not behind a NodeBalancer', $base . '/nodebalancers',
			'NodeBalancer', 'Remove the instance from the NodeBalancer.');

		try {
			$ips = $this->request('GET', $base . '/ips');
			$ipv4 = (array)($ips['ipv4'] ?? array());
			$shared = array();
			foreach ((array)($ipv4['shared'] ?? array()) as $ip) {
				$shared[] = (string)($ip['address'] ?? '');
			}
			$shared
				? $add('shared_ipv4', 'No shared IPv4', 'blocker', 'Shared: ' . implode(', ', $shared) . '.',
					'Stop sharing the address with this instance.')
				: $add('shared_ipv4', 'No shared IPv4', 'pass');
			$reserved = array();
			foreach (array('public', 'shared') as $kind) {
				foreach ((array)($ipv4[$kind] ?? array()) as $ip) {
					if (!empty($ip['reserved'])) {
						$reserved[] = (string)($ip['address'] ?? '');
					}
				}
			}
			$reserved
				? $add('reserved_ipv4', 'No reserved IPv4', 'blocker', 'Reserved: ' . implode(', ', $reserved) . '.',
					'Convert the address to ephemeral in Cloud Manager; the address itself is kept.')
				: $add('reserved_ipv4', 'No reserved IPv4', 'pass');
			$ranges = array();
			foreach ((array)($ips['ipv6']['global'] ?? array()) as $range) {
				$ranges[] = (string)($range['range'] ?? '') . '/' . (string)($range['prefix'] ?? '');
			}
			$ranges
				? $add('ipv6_ranges', 'No IPv6 range', 'blocker', 'Ranges: ' . implode(', ', $ranges) . '.',
					'Remove the IPv6 range from the instance.')
				: $add('ipv6_ranges', 'No IPv6 range', 'pass');
		} catch (CloudComputeException $e) {
			$add('ips', 'The instance\'s addresses', 'blocker', 'Could not be read: ' . $e->getMessage(),
				'Check the operator token\'s scopes, then re-check.');
		}

		try {
			$private = array();
			if ((string)($instance['interface_generation'] ?? '') === 'linode') {
				$listing = $this->request('GET', $base . '/interfaces');
				foreach ((array)($listing['interfaces'] ?? $listing['data'] ?? array()) as $iface) {
					if (!empty($iface['vpc'])) { $private[] = 'VPC'; }
					if (!empty($iface['vlan'])) { $private[] = 'VLAN'; }
				}
			} else {
				$configs = $this->request('GET', $base . '/configs');
				foreach ((array)($configs['data'] ?? array()) as $config) {
					foreach ((array)($config['interfaces'] ?? array()) as $iface) {
						$purpose = strtolower((string)($iface['purpose'] ?? ''));
						if ($purpose === 'vpc' || $purpose === 'vlan') {
							$private[] = strtoupper($purpose);
						}
					}
				}
			}
			$private
				? $add('private_networks', 'No VLAN or VPC interface', 'blocker',
					'Attached: ' . implode(', ', array_unique($private)) . '.',
					'Remove the VLAN or VPC interface from the instance\'s configuration.')
				: $add('private_networks', 'No VLAN or VPC interface', 'pass');
		} catch (CloudComputeException $e) {
			$add('private_networks', 'No VLAN or VPC interface', 'blocker', 'Could not be read: ' . $e->getMessage(),
				'Check the operator token\'s scopes, then re-check.');
		}

		try {
			$account = $this->request('GET', 'account/settings');
			!empty($account['managed'])
				? $add('linode_managed', 'Linode Managed is off on this account', 'blocker',
					'The operator account has Linode Managed enabled.', 'Linode does not transfer from a Managed account.')
				: $add('linode_managed', 'Linode Managed is off on this account', 'pass');
			if (!empty($account['backups_enabled'])) {
				$add('account_backups', 'Account does not auto-enrol Linode Backups', 'warning',
					'Every new instance on the operator account is enrolled in Linode Backups.',
					'Turn off "Backup auto-enrollment" on the operator account, then disable Backups on instances that do not need it.');
			}
		} catch (CloudComputeException $e) {
			$add('linode_managed', 'Linode Managed is off on this account', 'blocker',
				'Could not be read: ' . $e->getMessage(), 'Give the operator token account access, then re-check.');
		}

		if (!empty($instance['backups']['enabled'])) {
			$add('instance_backups', 'Linode Backups', 'warning',
				'Linode Backups are on for this instance; they move with it and the customer is billed for them.',
				'Leave it, or turn Backups off before the code is issued.');
		}

		try {
			$pending = $this->request('GET', 'account/service-transfers', null,
				array('X-Filter' => json_encode(array('status' => 'pending'))));
			$found = false;
			foreach ((array)($pending['data'] ?? array()) as $transfer) {
				$ids = array_map('strval', (array)($transfer['entities']['linodes'] ?? array()));
				if (!empty($transfer['is_sender']) && (string)($transfer['status'] ?? '') === 'pending'
						&& in_array((string)$instance_id, $ids, true)) {
					$found = true;
				}
			}
			$found
				? $add('pending_transfer', 'Not already in a pending transfer', 'blocker',
					'A transfer code for this instance is already out.',
					'Cancel it (Cloud Manager → Account → Service Transfers), or wait for it to expire.')
				: $add('pending_transfer', 'Not already in a pending transfer', 'pass');
		} catch (CloudComputeException $e) {
			$add('pending_transfer', 'Not already in a pending transfer', 'blocker',
				'Could not be read: ' . $e->getMessage(), 'Give the operator token account access, then re-check.');
		}

		return $out;
	}

	/** An instance's locks. v4 leaves them out of its answer; v4beta names them. */
	private function transferLockCheck(callable $add, string $base): void {
		$could_not = '';
		$locks = null;
		try {
			$locks = $this->request('GET', '/v4beta/' . $base)['locks'] ?? null;
			if (!is_array($locks)) {
				$could_not = 'the answer names no locks';
			}
		} catch (CloudComputeException $e) {
			$could_not = $e->getMessage();
		}
		if ($could_not !== '') {
			$add('locks', 'No resource lock', 'blocker', 'Could not be read: ' . $could_not . '.',
				'Check the operator token\'s scopes, then re-check.');
			return;
		}
		$locks
			? $add('locks', 'No resource lock', 'blocker', 'Locked: ' . implode(', ', array_map('strval', $locks)) . '.',
				'Remove the lock in Cloud Manager (the instance\'s Settings).')
			: $add('locks', 'No resource lock', 'pass');
	}

	/** One "nothing of this kind is attached" check over a paginated listing. */
	private function transferListCheck(callable $add, string $key, string $label, string $path, string $noun, string $fix): void {
		try {
			$listing = $this->request('GET', $path);
		} catch (CloudComputeException $e) {
			$add($key, $label, 'blocker', 'Could not be read: ' . $e->getMessage(),
				'Check the operator token\'s scopes, then re-check.');
			return;
		}
		$names = array();
		foreach ((array)($listing['data'] ?? array()) as $item) {
			$names[] = (string)($item['label'] ?? $item['id'] ?? '?');
		}
		$names
			? $add($key, $label, 'blocker', $noun . ($names ? ': ' . implode(', ', $names) : '') . '.', $fix)
			: $add($key, $label, 'pass');
	}

	/**
	 * The shared-CPU plans (Nanode and Standard), smallest first, each as
	 * [id, memory_mb, disk_mb]. Every core region sells them, so a region
	 * changes nothing.
	 */
	public function instanceTypes(string $region = ''): array {
		$out = array();
		foreach ((array)($this->request('GET', 'linode/types?page_size=500')['data'] ?? array()) as $t) {
			if (!in_array($t['class'] ?? '', array('nanode', 'standard'), true)) {
				continue;
			}
			$out[] = array('id' => (string)$t['id'], 'memory_mb' => (int)($t['memory'] ?? 0), 'disk_mb' => (int)($t['disk'] ?? 0));
		}
		usort($out, function ($a, $b) { return $a['memory_mb'] <=> $b['memory_mb'] ?: $a['disk_mb'] <=> $b['disk_mb']; });
		return $out;
	}

	public function defaultRegion(): string {
		return self::DEFAULT_REGION;
	}

	public function defaultInstanceType(string $region = ''): string {
		return self::DEFAULT_TYPE;
	}

	public function defaultImage(): string {
		return self::DEFAULT_IMAGE;
	}

	/** An instance type's list price a month, in US dollars, or null when Linode does not say. */
	public function typeMonthlyPrice(string $type): ?float {
		$info = $this->request('GET', 'linode/types/' . rawurlencode($type));
		$monthly = $info['price']['monthly'] ?? null;
		return is_numeric($monthly) ? (float)$monthly : null;
	}

	public function createTransfer(string $instance_id): array {
		$created = $this->request('POST', 'account/service-transfers',
			array('entities' => array('linodes' => array((int)$instance_id))));
		$token = (string)($created['token'] ?? '');
		if ($token === '') {
			throw new CloudComputeException('Linode created a transfer but returned no code.');
		}
		return array(
			'token'  => $token,
			'status' => (string)($created['status'] ?? 'pending'),
			'expiry' => self::utc((string)($created['expiry'] ?? '')),
		);
	}

	public function getTransferStatus(string $token): array {
		$found = $this->transferRequest('GET', $token);
		return array(
			'status' => (string)($found['status'] ?? ''),
			'expiry' => self::utc((string)($found['expiry'] ?? '')),
		);
	}

	public function cancelTransfer(string $token): void {
		$this->transferRequest('DELETE', $token);
	}

	/**
	 * A call whose path carries the transfer token. Any failure is re-thrown
	 * with the token taken out: the message ends up in error logs and on a
	 * stored row, and the token is a bearer secret for the whole machine.
	 */
	private function transferRequest(string $method, string $token): array {
		try {
			return $this->request($method, 'account/service-transfers/' . rawurlencode($token));
		} catch (Throwable $e) {
			// Any failure at all, transport included: the message is redacted
			// and the original (whose message and URL carry the code) is not
			// chained, so nothing downstream can print it.
			$message = str_replace(array($token, rawurlencode($token)), '[code]', $e->getMessage());
			throw new CloudComputeException($message, (int)$e->getCode());
		}
	}

	/** Linode's "2026-10-03T14:05:00" (UTC, no zone) as 'Y-m-d H:i:s', or ''. */
	private static function utc(string $when): string {
		$when = trim($when);
		if ($when === '') {
			return '';
		}
		$stamp = strtotime(rtrim($when, 'Z') . ' UTC');
		return $stamp === false ? '' : gmdate('Y-m-d H:i:s', $stamp);
	}

	/**
	 * Normalize a Linode instance object to the CloudComputeProvider shape.
	 */
	private function normalize(array $instance): array {
		$ip = '';
		if (!empty($instance['ipv4']) && is_array($instance['ipv4'])) {
			foreach ($instance['ipv4'] as $candidate) {
				// Skip private RFC1918 addresses; Linode lists public first, but be explicit.
				if (!preg_match('/^(10\.|172\.(1[6-9]|2[0-9]|3[01])\.|192\.168\.)/', $candidate)) {
					$ip = $candidate;
					break;
				}
			}
		}
		// Linode reports the instance's public IPv6 as "addr/128". A dual-stack
		// box reaches a plane with AAAA records over IPv6, so a join can arrive
		// from this address and the plane must know it belongs to the instance.
		$ipv6 = '';
		if (!empty($instance['ipv6']) && is_string($instance['ipv6'])) {
			$ipv6 = strtolower(trim(explode('/', $instance['ipv6'], 2)[0]));
		}
		// The provider's own disk encryption on the instance. Absent or anything
		// else is null: unknown, which is never read as on.
		$layer = isset($instance['disk_encryption']) ? (string)$instance['disk_encryption'] : '';
		return array(
			'id'     => isset($instance['id']) ? (string)$instance['id'] : '',
			'status' => isset($instance['status']) ? (string)$instance['status'] : '',
			'ip'     => $ip,
			'ipv6'   => $ipv6,
			'label'  => isset($instance['label']) ? (string)$instance['label'] : '',
			'region' => isset($instance['region']) ? (string)$instance['region'] : '',
			'disk_encryption' => in_array($layer, array('enabled', 'disabled'), true) ? $layer : null,
		);
	}

	/**
	 * The account's company name when the token may read the account, and
	 * the token's own user either way: "Joinery (user getjoinery)". A token
	 * without the account scope still reads its own profile.
	 */
	public function accountName(): string {
		$user = trim((string)($this->request('GET', 'profile')['username'] ?? ''));
		$company = '';
		try {
			$company = trim((string)($this->request('GET', 'account')['company'] ?? ''));
		} catch (CloudComputeException $e) {
			// No account scope: the user names it alone.
		}
		if ($user === '') {
			return $company;
		}
		return $company !== '' ? $company . ' (user ' . $user . ')' : 'user ' . $user;
	}

	/**
	 * The account's company field as set in Account Settings, '' when empty.
	 * Needs account:read_only; a token without it throws rather than answer.
	 */
	public function accountCompany(): string {
		return trim((string)($this->request('GET', 'account')['company'] ?? ''));
	}

	/** Linode names an attached volume's device by its label. */
	const VOLUME_DEVICE_PREFIX = '/dev/disk/by-id/scsi-0Linode_Volume_';

	public function volumeEncryption(string $instance_id, string $device): string {
		if (strpos($device, self::VOLUME_DEVICE_PREFIX) !== 0) {
			return '';
		}
		$label = substr($device, strlen(self::VOLUME_DEVICE_PREFIX));
		$result = $this->request('GET', 'linode/instances/' . rawurlencode($instance_id) . '/volumes?page_size=100');
		foreach ((array)($result['data'] ?? array()) as $volume) {
			if ((string)($volume['label'] ?? '') === $label) {
				$v = (string)($volume['encryption'] ?? '');
				return in_array($v, array('enabled', 'disabled'), true) ? $v : 'unknown';
			}
		}
		throw new CloudComputeException("Instance {$instance_id} has no volume labelled '{$label}' attached.");
	}

	public function listVolumes(): array {
		$out = array();
		$page = 1;
		do {
			$result = $this->request('GET', 'volumes?page_size=500&page=' . $page);
			foreach ((array)($result['data'] ?? array()) as $volume) {
				$out[] = array(
					'id'          => (string)($volume['id'] ?? ''),
					'label'       => (string)($volume['label'] ?? ''),
					'created'     => self::utc((string)($volume['created'] ?? '')),
					'attached_to' => isset($volume['linode_id']) && $volume['linode_id'] !== null ? (string)$volume['linode_id'] : '',
					'tags'        => array_values(array_map('strval', (array)($volume['tags'] ?? array()))),
				);
			}
			$pages = (int)($result['pages'] ?? 1);
			$page++;
		} while ($page <= $pages);
		return $out;
	}

	public function deleteVolume(string $volume_id): void {
		$this->request('DELETE', 'volumes/' . rawurlencode($volume_id));
	}

	/**
	 * When this key stops working. profile/tokens lists the profile's
	 * personal access tokens with their expiry and their first 16 characters,
	 * and a key with any scope may read it. A key that never expires, or one
	 * not listed there (an OAuth grant), is null.
	 */
	public function keyExpiry(): ?string {
		$prefix = substr($this->access_token, 0, 16);
		if (strlen($prefix) < 16) {
			return null;
		}
		for ($page = 1; $page <= 20; $page++) {
			$result = $this->request('GET', 'profile/tokens?page_size=500&page=' . $page);
			foreach ((array)($result['data'] ?? array()) as $t) {
				if (substr((string)($t['token'] ?? ''), 0, 16) !== $prefix) {
					continue;
				}
				// A key that never expires is listed with no expiry, or one centuries off.
				$raw = trim((string)($t['expiry'] ?? ''));
				$at = $raw === '' ? false : strtotime($raw . ' UTC');
				return ($at === false || (int)gmdate('Y', $at) >= 2900) ? null : gmdate('Y-m-d H:i:s', $at);
			}
			if ($page >= (int)($result['pages'] ?? 1)) {
				break;
			}
		}
		return null;
	}

	/**
	 * The scopes the token holds, as Linode reports them on every response
	 * (`X-OAuth-Scopes`): "linodes:read_write account:read_only", or "*" for
	 * a token with every scope. Read from the token's own profile, which any
	 * token may read.
	 */
	public function tokenScopes(): array {
		$header = $this->send('GET', 'profile')->getHeaderLine('X-OAuth-Scopes');
		return array_values(array_filter(preg_split('/[\s,]+/', trim($header)), 'strlen'));
	}

	/**
	 * The scopes in $needed that $granted does not cover. "*" covers all of
	 * them, and a read_write grant covers the same area's read_only.
	 */
	public static function missingScopes(array $granted, array $needed): array {
		if (in_array('*', $granted, true)) {
			return array();
		}
		$missing = array();
		foreach ($needed as $scope) {
			list($area, $level) = array_pad(explode(':', $scope, 2), 2, '');
			if (in_array($scope, $granted, true)
				|| ($level === 'read_only' && in_array($area . ':read_write', $granted, true))) {
				continue;
			}
			$missing[] = $scope;
		}
		return $missing;
	}

	/**
	 * Issue an API request; decode the JSON body. Throws CloudComputeException
	 * with the Linode error reason on failure. A 401 is surfaced with a
	 * distinguishable message so callers can mark the grant revoked.
	 */
	private function request(string $method, string $path, ?array $body = null, array $extra_headers = array()): array {
		$decoded = json_decode((string)$this->send($method, $path, $body, $extra_headers)->getBody(), true);
		return is_array($decoded) ? $decoded : array();
	}

	/** request()'s transport: the raw response, for a caller that needs its headers. */
	private function send(string $method, string $path, ?array $body = null, array $extra_headers = array()) {
		$options = array(
			'headers' => array_merge(array(
				'Authorization' => 'Bearer ' . $this->access_token,
				'Accept'        => 'application/json',
			), $extra_headers),
		);
		if ($body !== null) {
			$options['json'] = $body;
		}
		try {
			$response = $this->http->request($method, $path, $options);
		} catch (RequestException $e) {
			$status = $e->getResponse() ? $e->getResponse()->getStatusCode() : 0;
			$reason = $this->extractError($e);
			if ($status === 401) {
				throw new CloudComputeException('unauthorized: ' . $reason, 401, $e);
			}
			$refusal = new CloudComputeException('Linode API ' . $method . ' ' . $path . ' failed (' . $status . '): ' . $reason, $status, $e);
			$refusal->provider_reason = (string)$reason;
			throw $refusal;
		} catch (GuzzleException $e) {
			// A timeout, a DNS failure, a refused connection: not a
			// RequestException, and its message carries the full URL. Wrapped
			// so every caller sees one exception type, and a path carrying a
			// secret is redacted by the caller that knows it.
			throw new CloudComputeException('Linode API ' . $method . ' ' . $path . ' failed (0): ' . $e->getMessage(), 0, $e);
		}
		return $response;
	}

	/**
	 * Pull the human reason out of a Linode error envelope ({"errors":[{"reason":...}]}).
	 */
	private function extractError(RequestException $e): string {
		if (!$e->getResponse()) {
			return $e->getMessage();
		}
		$decoded = json_decode((string)$e->getResponse()->getBody(), true);
		if (isset($decoded['errors'][0]['reason'])) {
			$parts = array();
			foreach ($decoded['errors'] as $err) {
				$field = isset($err['field']) ? $err['field'] . ': ' : '';
				$parts[] = $field . ($err['reason'] ?? '');
			}
			return implode('; ', $parts);
		}
		return $e->getMessage();
	}
}
