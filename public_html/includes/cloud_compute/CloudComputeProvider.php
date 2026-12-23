<?php
/**
 * CloudComputeProvider - Contract for creating compute instances on a
 * customer's own cloud account.
 *
 * A driver is constructed with a bearer access token scoped to the customer's
 * account (obtained via the platform OAuth2 flow), so every operation acts on
 * — and is billed to — that account. Drivers are pure API wrappers: no
 * Joinery models, no persistence, no install logic.
 *
 * Instance arrays returned by createInstance()/getInstance() are normalized:
 *   id     string  provider instance id
 *   status string  provider status ('provisioning', 'booting', 'running', ...)
 *   ip     string  first public IPv4, '' until assigned
 *   label  string  provider-side label
 *   disk_encryption  string|null  the provider's own disk encryption on the
 *                    instance, 'enabled' or 'disabled'; null when the provider
 *                    does not say (unknown, never read as on)
 *
 * @version 1.20 - CloudInstancesByLabel: the instances holding a label, so a create that was never answered is looked for
 * @version 1.19 - CloudAddressCarryOver: a server's addresses kept past its deletion and given to the server made in
 *                its place; createInstance() takes kept_addresses (specs/server_rollouts.md Q-WP5-1)
 * @version 1.18 - CloudAddressRelease: a moved address goes with its server (specs/server_rollouts.md D3a)
 * @version 1.17 - CloudFirstBootScript: how a server is handed its first-boot script; CloudRebuildFirstBoot: a rebuild
 *                runs a new one (specs/server_rollouts.md D3)
 * @version 1.16 - CloudComputeException::$provider_reason: the provider's own words for a refusal
 * @version 1.15 - deleteInstance() names Discard test site among its callers
 * @version 1.14 - CloudInstanceTypes takes a region: the plans and the default plan are those it sells (B31)
 * @version 1.13 - CloudSwapWhileStopped: a swap that needs both servers off
 * @version 1.12 - CloudInstanceTypes: a provider's plans and its default region and plan; CloudTokenScopes: what a
 *                credential may do, for a provider whose tokens carry scopes. A driver is chosen by its account's
 *                provider through ComputeDriverRegistry (specs/site_copy_anything_to_anything.md D2)
 * @version 1.11 - CloudKeyExpiry: when the credential itself stops working, where the provider says (B77)
 * @version 1.10 - CloudVolumeFacts: the provider's own encryption of a storage volume at a device path
 * @version 1.9 - CloudProviderEvents: an instance's activity log, and the instance an address belongs to
 *                (Tier 2 of specs/hosted_data_promise_disk_encryption.md D3)
 * @version 1.9 - an absent swap_size means no provider swap disk, not the provider's default
 * @version 1.8 - createInstance() takes disk_encryption and swap_size; the instance array reports disk_encryption;
 *                CloudRegionFacts: a region's site type and whether the provider's disk encryption is offered there
 *                (specs/hosted_data_promise_disk_encryption.md D1a)
 * @version 1.7 - CloudAccountCleanup: an account's own company name, its volumes, and deleting one; each
 *                listed instance carries its tags (specs/test_cloud_account_and_prod_management.md WP3)
 * @version 1.6 - CloudMachineTransfer: an account's instances and each one's transfer this month
 *                (specs/node_outbound_and_transfer.md WP1)
 * @version 1.5 - CloudAccountIdentity: the provider's own name for the account a token reaches
 * @version 1.4 - CloudAddressSwap: the optional capability to swap two instances' IPv4 addresses
 *                (specs/site_copy.md WP12)
 * @version 1.3 - CloudInstanceTransfers: the optional capability to hand an instance to another
 *                account of the same provider (specs/managed_to_self_hosted_transfer.md)
 * @version 1.2 - shutdownInstance()/bootInstance()/getTransfer(): the plane's only lever over a
 *                hosted instance is power, and the account's transfer pool is what it watches.
 * @version 1.1 - rebuildInstance(): replace an instance's contents in place.
 */

interface CloudComputeProvider {

	/**
	 * Create an instance on the customer's account.
	 *
	 * $opts:
	 *   label           string  instance label (required)
	 *   region          string  provider region id (required)
	 *   type            string  provider plan/type id (required)
	 *   image           string  provider image id (required)
	 *   root_pass       string  root password (generate, do not store; a driver
	 *                           mints one when absent and the provider insists)
	 *   authorized_keys array   SSH public keys to install for root
	 *   user_data       string  first-boot script (cloud-init user-data) the
	 *                           instance runs once, as root - how a relay is
	 *                           born configured (specs/relay_without_a_shell.md)
	 *   stackscript_id  string  provider-side first-boot script for a region
	 *                           whose metadata service cannot carry user_data
	 *   stackscript_data array  its named fields
	 *   disk_encryption string  'enabled' or 'disabled': the provider's own disk
	 *                           encryption on the new instance; absent = the
	 *                           provider's default. A data root we encrypt asks
	 *                           'disabled', so the machine has one layer, never
	 *                           two. A driver whose provider cannot turn its
	 *                           layer off (in that region, or at all) throws on
	 *                           'disabled' rather than stacking silently.
	 *   swap_size       int     the provider-made swap disk in MB; 0 = none.
	 *                           Absent = none: a driver never leaves the
	 *                           provider's own swap disk on by default (the
	 *                           host's swap is compressed memory, host_swap.sh).
	 *   kept_addresses  array   ids CloudAddressCarryOver::keepAddresses()
	 *                           returned: the new instance takes those
	 *                           addresses, which then go with it again.
	 *
	 * @return array Normalized instance array.
	 * @throws CloudComputeException on any API failure.
	 */
	public function createInstance(array $opts): array;

	/**
	 * Fetch current instance state.
	 * @return array Normalized instance array.
	 * @throws CloudComputeException on any API failure (including not-found).
	 */
	public function getInstance(string $instance_id): array;

	/**
	 * Replace an existing instance's contents in place: wipe every disk and
	 * redeploy the image, keeping the instance itself and — critically — its
	 * public IPv4.
	 *
	 * That address preservation is the whole reason this method exists rather
	 * than delete-then-create. A relay's address is what an MX record points at,
	 * so a rebuild is a few minutes of downtime while a recreate is a DNS change
	 * plus propagation on the record whose job is to be stable.
	 *
	 * A provider that cannot rebuild in place cannot host a relay: silently
	 * degrading to delete-and-create would move the address without saying so.
	 * Such a driver must throw rather than approximate.
	 *
	 * $opts:
	 *   image           string  provider image id (required)
	 *   root_pass       string  root password (as createInstance)
	 *   authorized_keys array   SSH public keys to install for root
	 *   user_data, stackscript_id, stackscript_data   as createInstance: a
	 *                           relay's update is a re-image with fresh user-data
	 *
	 * @return array Normalized instance array.
	 * @throws CloudComputeException on any API failure.
	 */
	public function rebuildInstance(string $instance_id, array $opts): array;

	/**
	 * Delete an instance. Used only for cleaning up a failed provision that
	 * this pipeline itself created, and by the test-account cleanup and
	 * Discard test site (TestSiteDiscard) on an account whose own name says
	 * it is disposable — never for customer-initiated teardown.
	 * @throws CloudComputeException on any API failure.
	 */
	public function deleteInstance(string $instance_id): void;

	/**
	 * Power an instance off, keeping it and its address.
	 *
	 * This is the strongest thing the platform does to a cloud instance on its
	 * own. Deletion is a person at the provider, always: an unpaid subscription
	 * or an abuse threshold is a billing fact, and no billing fact should be
	 * able to destroy somebody's data unattended. A shut-down instance still
	 * bills, and that is the price of the rule.
	 *
	 * @throws CloudComputeException on any API failure.
	 */
	public function shutdownInstance(string $instance_id): void;

	/**
	 * Power an instance back on. The other half of shutdownInstance — a
	 * customer who pays after a suspension gets their machine back without a
	 * person at the provider.
	 *
	 * @throws CloudComputeException on any API failure.
	 */
	public function bootInstance(string $instance_id): void;

	/**
	 * The ACCOUNT's outbound transfer for the current billing period.
	 *
	 * Account-wide rather than per-instance because that is how the pool is
	 * actually billed: instances contribute to one allowance and overage is
	 * charged against the pool, so a per-customer figure would be a number with
	 * no bill behind it.
	 *
	 * @return array {used_gb: float, quota_gb: float, billable_gb: float}
	 * @throws CloudComputeException on any API failure.
	 */
	public function getTransfer(): array;

	/**
	 * Set the reverse-DNS (PTR) hostname on one of the instance's IPs.
	 * Providers typically require the hostname's forward A record to already
	 * resolve to the address, and reject the update otherwise.
	 *
	 * @return array {ip: string, rdns: string} as stored by the provider.
	 * @throws CloudComputeException on any API failure.
	 */
	public function setReverseDns(string $instance_id, string $ip, string $hostname): array;
}

/**
 * The optional capability to hand an instance, running and with its addresses,
 * to another account of the same provider.
 *
 * A separate contract rather than four more methods on CloudComputeProvider:
 * most providers have no such thing, and a driver that cannot answers by not
 * implementing it — the caller asks `instanceof CloudInstanceTransfers` and
 * says "not supported" instead of a driver throwing from a stub.
 *
 * The transfer token a create returns is a bearer secret: whoever redeems it
 * gets the instance and every byte on it. Implementations never put it in an
 * exception message.
 */
interface CloudInstanceTransfers {

	/**
	 * Everything on the provider's side that stops this instance being handed
	 * over, or is worth saying first. Each entry:
	 *   key     string  stable name of the check
	 *   label   string  what was checked, in plain words
	 *   result  string  'pass' | 'blocker' | 'warning'
	 *   detail  string  what was found (empty on a pass)
	 *   fix     string  what to do about it (empty on a pass)
	 *
	 * @throws CloudComputeException when the provider cannot be asked at all.
	 */
	public function transferEligibility(string $instance_id): array;

	/**
	 * Start a transfer of one instance. Returns
	 *   token   string  the code the receiving account redeems
	 *   status  string  provider status ('pending')
	 *   expiry  string  UTC 'Y-m-d H:i:s' the code stops working
	 *
	 * @throws CloudComputeException carrying the provider's own reason on refusal.
	 */
	public function createTransfer(string $instance_id): array;

	/**
	 * Where a transfer stands:
	 *   status  string  pending | accepted | completed | failed | canceled | stale
	 *   expiry  string  UTC 'Y-m-d H:i:s', or ''
	 *
	 * @throws CloudComputeException on any API failure.
	 */
	public function getTransferStatus(string $token): array;

	/**
	 * Withdraw a transfer. Only a pending one can be withdrawn.
	 *
	 * @throws CloudComputeException on any API failure.
	 */
	public function cancelTransfer(string $token): void;
}

/**
 * Marker capability: a CloudAddressSwap whose provider moves an address only
 * between stopped servers, so a swap powers both servers off first and the
 * copy on again after. Without it only the site's server is powered off.
 */
interface CloudSwapWhileStopped {
}

/**
 * Optional capability: swap the public IPv4 addresses of two instances of one
 * account in one region (a site copy's switch-over by IP swap,
 * specs/site_copy.md WP12). The address moves, with its reverse DNS, and every
 * fact bound to it (allow-lists, SPF, the A records) stays true. A driver that
 * cannot answers by not implementing it; the caller asks
 * `instanceof CloudAddressSwap`.
 */
interface CloudAddressSwap {

	/**
	 * The instance as the provider reports it, with what a swap needs:
	 *   id, status, region, label
	 *   ipv4_public    string[]  the public IPv4 addresses
	 *   ipv6           string    the instance's own IPv6 address, or ''
	 *   network_helper bool|null whether the provider configures the
	 *                            address at boot (null: could not be read)
	 *
	 * @throws CloudComputeException
	 */
	public function addressReport(string $instance_id): array;

	/**
	 * One address as the provider records it: address, instance_id, rdns.
	 *
	 * @throws CloudComputeException
	 */
	public function ipAddress(string $address): array;

	/**
	 * Move the addresses at once: [address => instance id, ...], every
	 * instance keeping at least one public IPv4.
	 *
	 * @throws CloudComputeException carrying the provider's reason
	 */
	public function assignIpv4(string $region, array $assignments): void;

	/** The provider firewalls attached to an instance, as [id => label]. @throws CloudComputeException */
	public function instanceFirewalls(string $instance_id): array;

	/** Reboot a running instance; a stopped one is booted with bootInstance(). @throws CloudComputeException */
	public function rebootInstance(string $instance_id): void;
}

class CloudComputeException extends Exception {
	/**
	 * The provider's own words for a refusal, without our framing of the
	 * call ('' when it gave none): what a person who owns the account can
	 * be shown and act on.
	 */
	public $provider_reason = '';
}

/**
 * Optional capability: what happened to a machine at the provider, from its
 * activity log, and which machine an address belongs to now
 * (specs/hosted_data_promise_disk_encryption.md D3, Tier 2: an escrow holder
 * refuses a boot after a rescue boot or a root-password reset). The caller
 * asks `instanceof CloudProviderEvents`.
 */
interface CloudProviderEvents {

	/**
	 * The instance's events since $since_utc ('Y-m-d H:i:s', UTC), oldest
	 * first, each:
	 *   action   string  the provider's own name for it
	 *   time     string  'Y-m-d H:i:s' UTC
	 *   status   string  the provider's (started, finished, failed, ...)
	 *   message  string
	 *   entity   string  what it happened to: 'linode', 'disk', 'backups', ...
	 *   via      string  its secondary entity, 'type:label', or ''
	 *
	 * @throws CloudComputeException
	 */
	public function instanceEvents(string $instance_id, string $since_utc): array;

	/**
	 * The instance an address is assigned to now; '' when it is assigned to
	 * none in this account.
	 *
	 * @throws CloudComputeException
	 */
	public function instanceForAddress(string $address): string;
}

/**
 * Optional capability: what a region offers, read before a create that depends
 * on it (specs/hosted_data_promise_disk_encryption.md D1a). The caller asks
 * `instanceof CloudRegionFacts`.
 */
interface CloudRegionFacts {

	/**
	 * One region as the provider describes it:
	 *   id               string
	 *   label            string
	 *   site_type        string  'core', 'distributed' (an edge site), or '' when not reported
	 *   disk_encryption  bool    the provider offers its own disk encryption there,
	 *                            and so can be asked to turn it off
	 *
	 * @throws CloudComputeException
	 */
	public function regionInfo(string $region): array;

	/**
	 * Every region the account may create in, keyed by id, each shaped as
	 * regionInfo() returns it.
	 *
	 * @throws CloudComputeException
	 */
	public function regions(): array;
}

/**
 * Optional capability: what the provider says of a storage volume attached to
 * an instance (specs/hosted_data_promise_disk_encryption.md D1a). A data root
 * on a volume sits under the volume's encryption, not the server's disk's.
 * The caller asks `instanceof CloudVolumeFacts`.
 */
interface CloudVolumeFacts {

	/**
	 * The provider's own encryption of the storage volume at this device path
	 * on the instance: 'enabled' or 'disabled', 'unknown' when it does not
	 * say, and '' when the path is not one of the provider's volumes (a disk
	 * of the instance itself, under the instance's own encryption).
	 *
	 * @throws CloudComputeException when the path names a volume this instance does not have, or it cannot be read
	 */
	public function volumeEncryption(string $instance_id, string $device): string;
}

/**
 * Optional capability: each machine's outbound transfer this billing month
 * (specs/node_outbound_and_transfer.md WP1). An account's allowance is pooled,
 * so the pool alone hides one machine running far past its own share; this
 * reads the share. The caller asks `instanceof CloudMachineTransfer`.
 */
interface CloudMachineTransfer {

	/**
	 * Every instance on the account, for matching the plane's nodes to them:
	 *   id, status, label, region   as the normalized instance array
	 *   ipv4_public  string[]  every public IPv4
	 *   ipv6         string    the instance's own IPv6, or ''
	 *   created      string    UTC 'Y-m-d H:i:s'
	 *   tags         string[]  the provider-side tags
	 *
	 * @throws CloudComputeException
	 */
	public function listInstances(): array;

	/**
	 * The instance's transfer this billing month:
	 *   used_bytes   int    counted this month (the provider's figure, not the interface's)
	 *   quota_gb     float  the allowance it adds to the pool this month (prorated
	 *                       for an instance created during the month)
	 *   billable_gb  float  past the allowance
	 *
	 * @throws CloudComputeException
	 */
	public function getInstanceTransfer(string $instance_id): array;
}

/**
 * Optional capability: the account's instances that hold a label, asked before
 * a create is sent again whose answer was lost. The driver compares, since a
 * provider may store a label in a form of its own (Hetzner's server names).
 * The caller asks `instanceof CloudInstancesByLabel`.
 */
interface CloudInstancesByLabel extends CloudMachineTransfer {

	/**
	 * The instances an ask of createInstance() with this label would have
	 * made, as listInstances() lists them, whoever made them.
	 *
	 * @throws CloudComputeException
	 */
	public function instancesLabelled(string $label): array;
}

/**
 * Optional capability: the provider's own name for the account a token
 * reaches, so a page offering accounts names each as the provider does rather
 * than by who connected it. The caller asks `instanceof CloudAccountIdentity`.
 */
interface CloudAccountIdentity {

	/**
	 * A short name the account's owner recognizes at the provider.
	 *
	 * @throws CloudComputeException when the token cannot read it
	 */
	public function accountName(): string;
}

/**
 * Optional capability: when the credential the driver holds stops working.
 * An API key can be made to expire, and nothing else says so until it is
 * refused, which for a management node opening encrypted machines is a boot
 * that cannot be checked (B77). The caller asks `instanceof CloudKeyExpiry`.
 */
interface CloudKeyExpiry {

	/**
	 * 'Y-m-d H:i:s' UTC when this credential stops working, or null when it
	 * never does, or the provider does not list it.
	 *
	 * @throws CloudComputeException when the token cannot read it
	 */
	public function keyExpiry(): ?string;
}

/**
 * Optional capability: what the test-account cleanup needs beyond listing and
 * deleting instances (specs/test_cloud_account_and_prod_management.md WP3).
 * The caller asks `instanceof CloudAccountCleanup`.
 */
interface CloudAccountCleanup {

	/**
	 * The account's own company (organization) name exactly as its owner set
	 * it at the provider, '' when none is set. The cleanup's safety catch
	 * compares it to a fixed name, so this never falls back to anything else.
	 *
	 * @throws CloudComputeException when the token cannot read the account
	 */
	public function accountCompany(): string;

	/**
	 * Every storage volume on the account:
	 *   id, label    string
	 *   created      string    UTC 'Y-m-d H:i:s'
	 *   attached_to  string    the instance id it is attached to, or ''
	 *   tags         string[]
	 *
	 * @throws CloudComputeException
	 */
	public function listVolumes(): array;

	/** Delete a volume that is attached to nothing. @throws CloudComputeException */
	public function deleteVolume(string $volume_id): void;
}

/**
 * Optional capability: the plans a server can be created with, and where and
 * at what size the provider's smallest sensible server is, for a form that
 * offers them (specs/site_copy_anything_to_anything.md D2). The caller asks
 * `instanceof CloudInstanceTypes`, and says "not offered here" when a driver
 * does not.
 */
interface CloudInstanceTypes {

	/**
	 * The plans, smallest first, each:
	 *   id         string  the provider's plan id
	 *   memory_mb  int
	 *   disk_mb    int
	 *
	 * With a region, only the plans it sells new servers on: a provider can
	 * withdraw a plan from one region and still sell it in another.
	 *
	 * @throws CloudComputeException
	 */
	public function instanceTypes(string $region = ''): array;

	/** The region a form offers first. */
	public function defaultRegion(): string;

	/**
	 * The plan a form offers first at $region (the default region when ''):
	 * the provider's smallest a site runs on there.
	 */
	public function defaultInstanceType(string $region = ''): string;

	/** The Ubuntu image a Joinery server is installed on, by the provider's id. */
	public function defaultImage(): string;
}

/**
 * Optional capability: how a server created here is handed its first-boot
 * script, where the provider has more than one way
 * (specs/server_rollouts.md D3). A driver without it is given the rendered
 * script as user_data, which every driver takes. The caller asks
 * `instanceof CloudFirstBootScript`.
 */
interface CloudFirstBootScript {

	/**
	 * The createInstance()/rebuildInstance() options that carry the first boot
	 * at $region.
	 *
	 * @param string $region   where the server is
	 * @param string $rendered the script with every field written in
	 * @param string $template the template's path, its fields written as
	 *                         NAME="${NAME:-__NAME__}" (FirstBootScript)
	 * @param array  $fields   NAME => value, for a form that hands the fields
	 *                         to the script separately
	 * @return array user_data, or the provider's own fields
	 * @throws CloudComputeException when the provider cannot be asked
	 */
	public function firstBootOptions(string $region, string $rendered, string $template, array $fields): array;
}

/**
 * Optional capability: an address a swap left kept in the account even when
 * its server is deleted (Hetzner keeps a moved primary IP), let go with its
 * server instead, so deleting the server a swap replaced leaves no billed
 * address behind. The caller asks `instanceof CloudAddressRelease`.
 */
interface CloudAddressRelease {

	/** Let $address be deleted with the server that holds it. @throws CloudComputeException */
	public function releaseAddressWithServer(string $address): void;
}

/**
 * Optional capability: a server's addresses kept in the account when it is
 * deleted, and given to the server made in its place (createInstance's
 * kept_addresses), so replacing a server leaves its address, and every DNS
 * record naming it, as they were (Hetzner's primary IPs). The caller asks
 * `instanceof CloudAddressCarryOver`.
 */
interface CloudAddressCarryOver {

	/**
	 * Keep $instance_id's addresses past its deletion. Returns their ids, for
	 * createInstance's kept_addresses and letGoOfAddresses().
	 *
	 * @return string[]
	 * @throws CloudComputeException
	 */
	public function keepAddresses(string $instance_id): array;

	/**
	 * Undo a keep: an address still on a server goes with it again, and one
	 * on none (its server deleted, nothing made in its place) is deleted, so
	 * nothing is left billed. An id already gone is skipped.
	 *
	 * @throws CloudComputeException
	 */
	public function letGoOfAddresses(array $ids): void;
}

/**
 * Marker capability: rebuildInstance() runs the first-boot options it is given
 * (user_data, or the provider's own script fields) on the re-imaged server, as
 * createInstance() does. Without it a rebuild installs the image alone, so a
 * server built from a first-boot script cannot be updated in place: the update
 * is refused before anything on the server is touched
 * (specs/server_rollouts.md D3). A driver without it throws when a rebuild is
 * handed first-boot options rather than dropping them.
 */
interface CloudRebuildFirstBoot {
}

/**
 * Optional capability: what a credential may do, for a provider whose tokens
 * carry scopes. A provider whose tokens carry none does not implement it, and
 * every scope is then held (specs/site_copy_anything_to_anything.md D2).
 */
interface CloudTokenScopes {

	/**
	 * The scopes the credential holds, as the provider names them.
	 *
	 * @throws CloudComputeException when the token cannot be read
	 */
	public function tokenScopes(): array;

	/** The scopes of $needed that $granted does not cover. */
	public static function missingScopes(array $granted, array $needed): array;
}
