<?php
/**
 * CustomerCloudProvision - One cloud-instance provision, request to running site.
 *
 * Three origins (cvp_origin):
 *   order - created by PollHostingOrders when a paid order's product declares
 *           pro_fulfillment_provider = 'customer_cloud'; carries the order
 *           item linkage that drives the buyer welcome email.
 *   admin - created by the Install New Node form's cloud-instance target;
 *           no order item, no welcome email.
 *   buyer - created by the buyer on the configure page BEFORE they pay
 *           (specs/managed_hosting_phase1_purchase.md). It starts as a draft
 *           and holds nothing — no instance, no domain, no slug — until the
 *           store's fulfilment activates it with the paid order item, at which
 *           point it is an order-shaped row and the pipeline takes it.
 *
 * Install parameters travel on the row (cvp_docker_mode, cvp_install_mode,
 * cvp_source_node_id, cvp_release, cvp_port) and are honored by the
 * ProvisionCustomerCloud scheduled task, which advances every provision.
 *
 * Status flow:
 *   draft           - a buyer's unfinished site setup; editable, expires
 *   pending_payment - the setup is complete and frozen; its cart line was built
 *                     from it, so it must not move under the line. Edit returns
 *                     it to draft (and the cart line, if any, goes stale).
 *   pending_connect - waiting for the buyer's OAuth grant (Connect page)
 *   ready           - grant available; instance not yet created
 *   booting         - instance created on the customer's account; waiting for
 *                     it to reach running + have an IP
 *   installing      - managed node created; the server is installing itself
 *                     from its first boot (cvp_sro_server_rollout_id)
 *   done            - install succeeded (SSL + welcome email flow from there
 *                     is the standard pipeline)
 *   failed          - terminal; cvp_error says why. Admin alert sent.
 *
 * Alongside the status, cvp_install_password tracks the root password the
 * server is made with (specs/server_rollouts.md D9): only the provider's
 * console takes it, and it is held while the install may need it, then
 * retired. During the beta a fresh install's password may instead be kept
 * (specs/implemented/beta_break_glass_root_access.md): sealed to one named
 * operator's vault (the holder) in cvp_root_pass_vault_sealed, until the
 * holder's Retire puts it back under SecretBox, at held.
 *
 * @version 1.51 - order_item() and order_item_is_test(): the one reading of an order's test flag, shared with service rows
 * @version 1.50 - cvp_sro_server_rollout_id: the run whose first boot installs the server (specs/server_rollouts.md D9);
 *                fail() ends that run while it is live; deleting the run clears the link;
 *                cvp_kept_address_ids: a retried server's addresses, kept for the server made in its place
 * @version 1.49 - cvp_buyer_notices is gone: what a buyer was told is on the outbox (specs/email_outbox.md)
 * @version 1.48 - bundle_order_item_id(): the email and backups line bought with the site or later for its address
 * @version 1.47 - a filter that carries a value binds it (SqlCondition); no value is joined into a condition
 * @version 1.46 - PROVIDER_REFUSED, provider_refusal(): a site waiting because its buyer's own account refused the server
 * @version 1.45 - cvp_site_dns_records, cvp_site_dns_time: the buyer's DNS list is held until it is whole (walkthrough Q16)
 * @version 1.44 - cvp_no_mail_server: a bare-metal site built with no mail server, receiving through the relay fleet
 * @version 1.43 - cvp_mail_retry_time: Retry email setup gives the settings push a fresh allowance (hosting_after_purchase B19);
 *                cvp_license_choice and cvp_own_ownership_id: the business licence a site was bought under (WP7)
 * @version 1.42 - cvp_freeze_token: the freeze a cart line names, apart from the row's update time (hosting_after_purchase B13)
 * @version 1.41 - order_closed(): a row whose order was cancelled or fully refunded may be dismissed;
 *                retry_setup() for a paid site failed before its node, retry_mail() from the step after the last
 *                that left something at the provider (hosting_after_purchase O1, E2)
 * @version 1.40 - cvp_buyer_notices: what HostingBuyerNotices has told the buyer (hosting_after_purchase WP2)
 * @version 1.39 - local_order_item(): the paying line only when this site's store sold it (hosting_after_purchase B11)
 * @version 1.38 - cvp_domain_renew_quote: the name's yearly renewal, shown to the buyer
 * @version 1.37 - cvp_plan, cvp_services_order_item_id, cvp_services_wanted and cvp_grant_released_time; own_linode_sites_held() and own_linode_site_limit()
 *                (specs/own_linode_we_install.md)
 * @version 1.36 - cvp_disputed_time and cvp_disputes: a payment for this site was disputed (HostedSuspensions, hosting_launch S6)
 * @version 1.35 - cvp_fleet_apk_api_key_id, cvp_inbound_dns_state: a site's own relay slot and its records (hosting_launch S5)
 * @version 1.34 - hosted_sites_held() counts only sold sites: a starter host an admin made counted toward their limit (B11)
 * @version 1.33 - option has_site: leaves out bare installs (a machine with no site)
 * @version 1.32 - cvp_starter_host: a bare instance installed as a multi-tenant starter host
 * @version 1.31 - stamp_unstamped_default() leaves container rows alone: no server of a cloud account is made for them
 * @version 1.30 - cvp_install_job_id: a container site's site_create job on its host
 * @version 1.29 - cvp_landing (instance or container) and cvp_mgh_managed_host_id: a starter site lands in a container
 *                on a shared host and its row never holds an instance id (starter_tier.md, Launch scope step 1)
 * @version 1.28 - cvp_card_fingerprint and status 'held': a paid hosted order over the per-buyer limit waits for a
 *                 person (hosted_sites_held(), hosted_site_limit(); specs/hosted_abuse_response.md section 1)
 * @version 1.27 - cvp_recovery_public_key is text: an X-Wing recovery key is 1624 base64 characters
 * @version 1.26 - install password state 'kept': the root password sealed to the holder's vault
 *                (cvp_root_pass_vault_sealed and the four sealing columns), cvp_root_access_offered;
 *                the write path never seals to the buyer (spec beta_break_glass_root_access 3.3)
 * @version 1.25 - the instance's addresses are stored canonical, so a join from an IPv6 the provider
 *                reported with leading zeros finds its provision (normalize_addresses)
 * @version 1.24 - cvp_recovery_public_key: an encrypted data root in its owner's account is sealed to its site's own
 *                proven recovery key (specs/site_copy_final_test.md E1)
 * @version 1.23 - an operator-mode row that names no account is stamped with the default until its server exists,
 *                not only when the row is new: a Managed draft becomes operator-mode at payment, on a row saved
 *                long before, and was never stamped, so every Managed order stalled before create (T-P1, 2026-10-17);
 *                stamp_unstamped_default() gives such rows the default (server_manager migration sm_021)
 * @version 1.22 - data_root_line() takes what the machine reports now: a data root encrypted in place (or
 *                 decrypted) after its provision read as it was born (B44)
 * @version 1.21 - cvp_data_root_encrypted and cvp_provider_disk_encryption: one layer of encryption, never two
 *                 (specs/hosted_data_promise_disk_encryption.md D1a); data_root_encryption_offered(),
 *                 born_encrypted_by_default(), provider_layer_reported(), two_layers_reason(), data_root_line()
 * @version 1.20 - cvp_oca_operator_cloud_account_id: which account of ours an operator-mode server is in
 *                 (the cloud_accounts_list spec); a new one with none names the default account
 * @version 1.19 - a node removed for good takes its provisioning record (permanent_delete, was null);
 *                 cvp_source_node_id is registered for deletion
 * @version 1.18 - cvp_expected_site_key / cvp_expected_host_key / cvp_keys_captured_time and site_agent_name():
 *                 the keys the install showed, for automatic join approval (the auto_approve_provisioned_joins spec)
 * @version 1.17 - host_agent_name(): the site name and -host, the name install.sh's host agent joins as
 * @version 1.16 - install mode 'adopted': a running server this plane did not create, recorded by Adopt cloud
 *                 server so reverse DNS and an IP-swap switch-over reach it (test_cloud_account_and_prod_management WP9)
 * @version 1.15 - cvp_root_ssh_keys: the public keys put on the machine's root account when its install password
 *                 retires (a copy that carries its source's keys, or an install that keeps root login); empty = no
 *                 root login (specs/site_copy.md WP15)
 * @version 1.14 - install mode from_backup, cvp_clone_key_sealed and cvp_backup_source are gone with the
 *                 retired Clone (site_copy.md WP9)
 * @version 1.13 - is_sold(): a site somebody bought (order or buyer origin, not bare), the one rule for
 *                 what the billing watch, the move to a customer's account and Your sites treat as sold
 * @version 1.12 - hosting mode 'transferred': a Managed site whose instance was handed to its customer's own
 *                 Linode account (specs/managed_to_self_hosted_transfer.md §5) — neither ours to host nor a
 *                 bring-your-own-cloud row with an account grant
 * @version 1.11 - install mode 'copy' (specs/site_copy.md WP8): a dormant copy of cvp_source_node_id, bare metal,
 *                 installed at cvp_release, admin origin only
 * @version 1.10 - is_test_purchase() / external_name_prefix(): a site bought with a test-mode payment names
 *                 everything the pipeline creates for it outside the platform with test_ in front
 * @version 1.9 - the buyer origin and the pre-payment states (draft, pending_payment); the draft's
 *                domain source, frozen domain-year quote and sealed registrant block; held_by_live()
 *                for the slug/domain rule at activation; sweep filters on the collection
 * @version 1.8 - cvp_instance_ipv6 + normalize_address()/machine_addresses(): a provision is found by either of its instance's addresses
 * @version 1.7 - dismiss_blockers()/can_dismiss(): a provision holding nothing — no instance, no node,
 *                no mail subaccount, no live install password, no paid order — can be cleared off the
 *                dashboard, and one holding something says what
 * @version 1.6 - hosted tier (specs/hosted_trial_provisioning.md): cvp_hosting_mode chooses whose cloud
 *                account the instance is born on, cvp_admin_pass_sealed carries the buyer's first
 *                admin password until they reveal it once, and the mail leg's SMTP2GO identifiers
 *                and state ride the row beside the compute ones
 * @version 1.5 - cvp_install_password: the install password's lifecycle, held → retiring → retired,
 *                and the 'open' filter that keeps a done provision on the dashboard until it is retired
 * @version 1.4 - cvp_clone_key_sealed (the key a from_backup provision armed its source with) and
 *                cvp_fleet_seed_state (fleet seeding waits for the node's agent to pair)
 * @version 1.3
 */

require_once(PathHelper::getIncludePath('includes/SystemBase.php'));

class CustomerCloudProvisionException extends SystemBaseException {}

class CustomerCloudProvision extends SystemBase {
	public static $prefix = 'cvp';
	public static $tablename = 'cvp_customer_cloud_provisions';
	public static $access_class = 'config';
	public static $pkey_column = 'cvp_customer_cloud_provision_id';

	public static $json_vars = array('cvp_mail_records', 'cvp_site_dns_records');

	// A kept install password (beta_break_glass_root_access 3.3), sealed to the
	// holder's vault. Nothing reads provisions field by field through
	// export_as_array(), which would throw VaultLockedException on a kept row
	// with no vault open; the model is not API-exposed, and must not become so
	// without handling that.
	public static $sealed_fields = array('cvp_root_pass_vault_sealed');

	protected static $foreign_key_actions = array(
		'cvp_usr_user_id'    => array('action' => 'prevent', 'message' => 'this user has cloud provisions - deprovision them first'),
		'cvp_cca_customer_cloud_account_id' => array('action' => 'null'),
		'cvp_oca_operator_cloud_account_id' => array('action' => 'null'),
		// A node removed for good takes its provisioning record, and the record
		// its trial and transfers; it holds sealed passwords nothing else needs.
		'cvp_mgn_managed_node_id'    => array('action' => 'permanent_delete'),
		// A copy's provision outlives the node it copied; it just stops naming it.
		'cvp_source_node_id'         => array('action' => 'null', 'source_table' => 'mgn_managed_nodes'),
		// A shared host is not deleted out from under a site that lives on it.
		'cvp_mgh_managed_host_id'    => array('action' => 'prevent', 'source_table' => 'mgh_managed_hosts',
			'message' => 'a hosted site lives in a container on this host - move or remove it first'),
		// A licence ownership removed (a refund) leaves the site uncovered, not undeletable.
		'cvp_own_ownership_id'       => array('action' => 'null', 'source_table' => 'own_ownerships'),
		// The run that installed the server is a record of how; the site does
		// not need it to stay.
		'cvp_sro_server_rollout_id'  => array('action' => 'null', 'source_table' => 'sro_server_rollouts'),
	);

	// Admin origin needs no order item, so spec-generated test rows validate;
	// the update test must mutate a free-form field, not a code-enforced enum.
	public static $test_fixture = array(
		'values'       => array('cvp_origin' => 'admin'),
		'update_field' => 'cvp_domain',
	);

	public static $field_specifications = array(
		'cvp_customer_cloud_provision_id'                     => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
		'cvp_origin'                 => array('type'=>'varchar(10)', 'is_nullable'=>false, 'default'=>'order', 'allowed_values'=>array('order', 'admin', 'buyer')),
		'cvp_external_order_item_id' => array('type'=>'int8', 'unique'=>true),
		'cvp_usr_user_id'            => array('type'=>'int8', 'required'=>true, 'is_nullable'=>false),
		'cvp_domain'                 => array('type'=>'varchar(255)', 'required'=>true, 'is_nullable'=>false),
		'cvp_slug'                   => array('type'=>'varchar(50)', 'required'=>true, 'is_nullable'=>false),
		'cvp_sitename'               => array('type'=>'varchar(50)'),
		'cvp_buyer_email'            => array('type'=>'varchar(255)'),
		'cvp_buyer_name'             => array('type'=>'varchar(255)'),
		// The freeze a cart line was made from: a token set each time the
		// buyer saves the setup (ManagedSiteDraft::save_and_freeze) and cleared
		// when it is reopened or swept back to draft. Any other save leaves it,
		// so the bundle recorded on the row at payment does not make the line
		// look stale (hosting_after_purchase B13).
		'cvp_freeze_token'           => array('type'=>'varchar(32)'),
		// When an operator last pressed Retry email setup: the settings push
		// counts its attempts from here, so a retry after the cause is fixed
		// gets its full allowance (ProvisionHostedMail::push_attempts, B19).
		'cvp_mail_retry_time'        => array('type'=>'timestamp(6)'),
		// Who the site is for, asked at setup (hosting_after_purchase WP7):
		// '' not asked yet, free, founder, standard, or held:<ownership id>.
		'cvp_license_choice'         => array('type'=>'varchar(32)'),
		// The business licence (own_ownerships row) that covers this site, set
		// at activation. A licence no live site names here is unused.
		'cvp_own_ownership_id'       => array('type'=>'int8'),
		'cvp_status'                 => array('type'=>'varchar(20)', 'is_nullable'=>false, 'default'=>'pending_connect'),
		'cvp_cca_customer_cloud_account_id'         => array('type'=>'int8'),
		// Which account of ours an operator-mode server is in
		// (OperatorCloudAccount); everything done to the server later uses
		// that account's credential. Kept when the server is handed to its
		// customer (transferred): it is where the server was.
		'cvp_oca_operator_cloud_account_id'         => array('type'=>'int8'),
		'cvp_provider'               => array('type'=>'varchar(32)', 'is_nullable'=>false, 'default'=>'linode'),
		'cvp_instance_id'            => array('type'=>'varchar(50)'),
		'cvp_instance_ip'            => array('type'=>'varchar(64)'),
		'cvp_instance_ipv6'          => array('type'=>'varchar(64)'),
		'cvp_region'                 => array('type'=>'varchar(50)'),
		'cvp_instance_type'          => array('type'=>'varchar(50)'),
		'cvp_mgn_managed_node_id'            => array('type'=>'int8'),
		// Where the site lands: its own cloud instance (cvp_instance_id), or a
		// container on one of our shared hosts (cvp_mgh_managed_host_id). A
		// container site's row never holds an instance id: the only instance in
		// sight is its host's, and acting on that would reach every site on it.
		'cvp_landing'                => array('type'=>'varchar(12)', 'is_nullable'=>false, 'default'=>'instance', 'allowed_values'=>array('instance', 'container')),
		// The plan a buyer's draft was frozen for (ManagedSiteDraft::PLANS). Empty on rows from before it,
		// whose plan is read from the landing (specs/own_linode_we_install.md W1).
		'cvp_plan'                   => array('type'=>'varchar(12)', 'allowed_values'=>array('starter', 'managed', 'own_linode')),
		// The getjoinery services line paid with an own-Linode site, in the same order (W4).
		'cvp_services_order_item_id' => array('type'=>'int8'),
		// The buyer ticked the email and backups bundle on an own-Linode setup (W4).
		'cvp_services_wanted'        => array('type'=>'bool', 'is_nullable'=>false, 'default'=>'false'),
		// When the build-only Linode grant was let go after this own-Linode site was built: once per site (W3).
		'cvp_grant_released_time'    => array('type'=>'timestamp(6)'),
		'cvp_mgh_managed_host_id'    => array('type'=>'int8'),
		// A container site's site_create job on its host (ProvisionStarterSites).
		'cvp_install_job_id'         => array('type'=>'int8'),
		// A bare instance made a multi-tenant starter host (install.sh docker
		// --site-engine --multi-tenant); its host record is made starter when
		// the install finishes (ProvisionCustomerCloud).
		'cvp_starter_host'           => array('type'=>'bool', 'is_nullable'=>false, 'default'=>false),
		'cvp_docker_mode'            => array('type'=>'varchar(12)', 'is_nullable'=>false, 'default'=>'docker', 'allowed_values'=>array('docker', 'bare-metal')),
		'cvp_install_mode'           => array('type'=>'varchar(12)', 'is_nullable'=>false, 'default'=>'fresh', 'allowed_values'=>array('fresh', 'bare', 'copy', 'adopted')),
		// A bare-metal site built with no mail server of its own (install.sh
		// --no-mail-server): it receives through the relay fleet, as a
		// container site does. No plan on sale asks for it.
		'cvp_no_mail_server'         => array('type'=>'bool', 'is_nullable'=>false, 'default'=>false),
		'cvp_source_node_id'         => array('type'=>'int8'),
		// A copy's install: the release it is installed at, its source's exact
		// release (vendor/ never travels in a backup). Empty for every other mode.
		'cvp_release'                => array('type'=>'varchar(20)'),
		'cvp_port'                   => array('type'=>'int4', 'is_nullable'=>false, 'default'=>8080),
		// The instance's root password, sealed (SecretBox). The server is made
		// with it and only the provider's console takes it: its first boot turns
		// SSH password login off before it reports. Kept while the install has
		// failed, for the console; erased once the install is done and every
		// agent on the machine is admitted, or kept for the beta. NULL: a
		// provision whose password was retired or never existed, or one whose
		// password is kept (it is then in cvp_root_pass_vault_sealed).
		'cvp_root_pass_sealed'       => array('type'=>'text'),
		// Public keys (one authorized_keys line each) the first boot puts on root, which keeps SSH login by them.
		// Empty: root SSH login is off.
		'cvp_root_ssh_keys'          => array('access_class' => 'keys', 'type'=>'text'),
		// The install password's lifecycle. held: this row holds it (from the
		// moment it is sealed, through the install, until every agent the
		// install put on the machine has been admitted). retired: this row no
		// longer holds it. On a server installed over SSH by an earlier release,
		// root SSH login may still take it: retiring while the machine's own
		// agent turns root login off (disable_root_login), and retire_failed when
		// that did not finish (the password is kept, cvp_error says why;
		// re-running the job from its detail page retries). NULL: a provision
		// that never had an instance to hold a password for.
		// kept: during the beta, a fresh install's password is kept as a way
		// back in, sealed to the holder's vault (cvp_root_pass_vault_sealed)
		// and not under SecretBox; the holder's Retire returns it to held.
		'cvp_install_password'       => array('type'=>'varchar(16)', 'allowed_values'=>array('held', 'kept', 'retiring', 'retired', 'retire_failed')),
		// The kept password, sealed to the holder's vault. No default,
		// required, allowed_values or validation: save() reads only fields
		// that declare one, so the sweep's saves of a kept row, with nobody's
		// vault open, never try to open it.
		'cvp_root_pass_vault_sealed' => array('type'=>'text'),
		// The run that installs this provision's server (ServerRollout, payload
		// site). Set when the server's first boot is prepared; a Retry Install
		// opens a new one. NULL: never installed, or installed over SSH by an
		// earlier release, whose root SSH login may still take the password.
		'cvp_sro_server_rollout_id'  => array('type'=>'int8'),
		// The ids of the addresses a deleted server left kept for the server
		// made in its place (CloudAddressCarryOver), comma-separated; NULL once
		// that server has them, or when nothing is kept.
		'cvp_kept_address_ids'       => array('type'=>'varchar(64)'),
		// Sealed Vault convention columns (docs/sealed_vault.md). The owner
		// is the holder, set before the seal; never the buyer.
		'cvp_content_sealed'         => array('type'=>'bool', 'is_nullable'=>false, 'default'=>false),
		'cvp_sealed_key'             => array('type'=>'text', 'is_nullable'=>true),
		'cvp_sealed_owner_user_id'   => array('type'=>'int8', 'is_nullable'=>true),
		'cvp_key_generation'         => array('type'=>'int4', 'is_nullable'=>false, 'default'=>0),
		// The install told the site to offer its owner the emergency root
		// access checkbox (--beta-root-access): only a fresh install that may
		// be kept. The keep requires it, and Retire clears it, so a box
		// retired by its holder is never kept again.
		'cvp_root_access_offered'    => array('type'=>'bool', 'is_nullable'=>false, 'default'=>false),
		// Fleet enrollment seeding (mailbox plugin) travels over the agent
		// channel, so it waits for the node's agent to pair: pending →
		// dispatched → done | failed. NULL means no seeding applies.
		'cvp_fleet_seed_state'       => array('type'=>'varchar(12)', 'allowed_values'=>array('pending', 'dispatched', 'done', 'failed')),
		// The API key minted for this site's relay slot (mailbox plugin), when
		// its plan grants one: the fleet finds the site's slot by the key it
		// signs with, and a re-mint retires only this key.
		'cvp_fleet_apk_api_key_id'   => array('type'=>'int8'),
		// The inbound records (MX, ownership TXT) a site whose plan grants a
		// relay slot needs on its own domain: published by us on a name we
		// registered, or left for the buyer to add (listed on their sites
		// page). NULL until the site has enrolled and they are known.
		'cvp_inbound_dns_state'      => array('type'=>'varchar(12)', 'allowed_values'=>array('published', 'buyer')),
		// Whose cloud account the instance is created on, decided by the
		// PRODUCT and never by the buyer (specs/hosted_trial_provisioning.md
		// §4.1). customer: the buyer granted us access to their own account
		// and the provider bills them. operator: it is created on one of our
		// accounts (cvp_oca_operator_cloud_account_id) with that account's
		// credential, there is no Connect wait, and the hosted legs — mail,
		// trial, banners — apply to a sold one. transferred: it was operator, and the
		// instance has since been handed to the customer's own account through
		// the provider's transfer (specs/managed_to_self_hosted_transfer.md).
		// Not customer: there is no account grant behind it, and nothing that
		// reconnects a grant may ever pick it up.
		'cvp_hosting_mode'           => array('type'=>'varchar(12)', 'is_nullable'=>false, 'default'=>'customer', 'allowed_values'=>array('customer', 'operator', 'transferred')),
		// The site admin account's first password, sealed. Generated on the
		// plane, handed to the install over the bootstrap session's stdin (it
		// never appears in the job's stored steps or its output), and shown to
		// the buyer ONCE on their own sites page — which erases it in the same
		// request and stamps cvp_admin_pass_revealed_time. The site forces a
		// password change at first login, and once the mail leg is done the
		// site's own forgot-password covers a lost reveal.
		'cvp_admin_pass_sealed'      => array('type'=>'text'),
		'cvp_admin_pass_revealed_time' => array('type'=>'timestamp(6)'),
		// The hosted mail leg's provider-side identifiers (SMTP2GO), and where
		// the leg stands. NULL state means the leg does not apply (a
		// customer-cloud provision, or one whose mail is not ours to set up).
		'cvp_smtp2go_subaccount_id'  => array('type'=>'varchar(64)'),
		'cvp_smtp2go_domain_id'      => array('type'=>'varchar(64)'),
		'cvp_smtp2go_user_id'        => array('type'=>'varchar(64)'),
		'cvp_mail_state'             => array('type'=>'varchar(24)', 'allowed_values'=>array(
			'pending', 'subaccount_created', 'domain_added', 'records_published',
			'domain_verified', 'smtp_user_created', 'done', 'failed')),
		// The DNS records the sending domain needs, as the provider described
		// them. Kept on the row because they outlive the call that produced
		// them: where the plane does not hold the zone, these are what the
		// customer (or the operator) has to publish, and the leg says so
		// instead of pretending the domain is set up.
		'cvp_mail_records'           => array('type'=>'jsonb'),
		'cvp_mail_error'             => array('type'=>'text'),
		// What the built site said its buyer's own domain needs (Joinery Direct
		// among it), and when the buyer's whole DNS list could first be shown
		// (ProvisionBuyerDns). Null on a name we registered: we publish those.
		'cvp_site_dns_records'       => array('type'=>'jsonb'),
		'cvp_site_dns_time'          => array('type'=>'timestamp(6)'),
		// The buyer-origin draft (specs/managed_hosting_phase1_purchase.md §5.1).
		// own: the buyer brings a name they hold; the welcome email carries the
		// A-record instruction. register: this plane buys the name for them
		// after payment, from the quote frozen here at configure time and the
		// registrant block sealed here. NULL on rows from the other origins.
		'cvp_domain_source'          => array('type'=>'varchar(10)', 'allowed_values'=>array('own', 'register')),
		'cvp_domain_quote'           => array('type'=>'numeric(10,2)'),
		// The registrar's yearly renewal price for the name, quoted with it: what the buyer pays once it is theirs.
		'cvp_domain_renew_quote'     => array('type'=>'numeric(10,2)'),
		'cvp_domain_quote_time'      => array('type'=>'timestamp(6)'),
		'cvp_registrant_sealed'      => array('type'=>'text'),
		'cvp_error'                  => array('type'=>'text'),
		// The paying card's Stripe fingerprint (the same card on two accounts
		// reads the same), recorded at activation for the per-card limit of a
		// hosted site. Empty when the payment carried no card (PayPal).
		'cvp_card_fingerprint'       => array('type'=>'varchar(64)'),
		// Set while any dispute on this site's payments is not won (cvp_disputes): the buyer's
		// next hosted order, by account or card, is held for a person (HostedSuspensions).
		'cvp_disputed_time'          => array('type'=>'timestamp(6)'),
		// Each dispute on this site's payments by Stripe id: open, won, lost or warning_closed.
		'cvp_disputes'               => array('type'=>'jsonb'),
		// The agents' keys as this plane watched the install produce them (16 hex): what a join is matched
		// against for automatic approval, and consumed when it is approved (JoinAutoApproval).
		// One layer of encryption, never two (specs/hosted_data_promise_disk_encryption.md D1a).
		// Set when the provision is created, and only while this management node
		// offers it (data_root_encryption_offered): the server's data root is
		// encrypted by us, so the provider's own disk encryption is asked off at
		// create and the install makes the encrypted volume. Never set on an
		// adopted server, which was born elsewhere.
		'cvp_data_root_encrypted'    => array('type'=>'bool', 'is_nullable'=>false, 'default'=>false),
		// Whose recovery key an encrypted data root is sealed to, when not this
		// management node's own (base64 public key): a server in its owner's
		// account is sealed to its site's proven key (D2).
		'cvp_recovery_public_key'    => array('type'=>'text'),
		// What the provider says about its own disk encryption on the instance:
		// enabled, disabled, or unknown when it did not say. NULL: never read.
		'cvp_provider_disk_encryption' => array('type'=>'varchar(20)', 'allowed_values'=>array('enabled', 'disabled', 'unknown')),
		'cvp_expected_site_key'      => array('type'=>'varchar(16)'),
		'cvp_expected_host_key'      => array('type'=>'varchar(16)'),
		'cvp_keys_captured_time'     => array('type'=>'timestamp(6)'),
		'cvp_create_time'            => array('type'=>'timestamp(6)', 'default'=>'now()'),
		'cvp_update_time'            => array('type'=>'timestamp(6)', 'stamp_on_save'=>true),
		'cvp_delete_time'            => array('type'=>'timestamp(6)'),
	);

	function prepare() {
		$this->normalize_addresses();
		$this->stamp_account();
		$this->validate_row();
	}

	// Validation lives in save(): prepare() is not guaranteed to run first.
	function save($debug = false) {
		$this->normalize_addresses();
		$this->stamp_account();
		$this->validate_row();
		return parent::save($debug);
	}

	/**
	 * A new server in one of our accounts that names none goes to the
	 * default account: a hosted order, and anything else this node creates
	 * without asking. A form that asks sets the account first.
	 *
	 * New means its server is not created yet, not that the row is new: a
	 * Managed draft is saved while the buyer configures it, and becomes a
	 * server of ours only when payment sets the operator mode.
	 */
	private function stamp_account(): void {
		if ((!$this->key || !$this->get('cvp_instance_id'))
				&& !$this->is_container()
				&& ($this->get('cvp_hosting_mode') ?: 'customer') === 'operator'
				&& !(int)$this->get('cvp_oca_operator_cloud_account_id')) {
			$default = OperatorCloudAccount::default_id();
			if ($default > 0) {
				$this->set('cvp_oca_operator_cloud_account_id', $default);
			}
		}
	}

	/**
	 * Every server of ours not yet created that names no account goes to the
	 * default, as stamp_account() does for one row as it saves. For rows saved
	 * before that rule covered a draft made ours at payment. Returns how many;
	 * none while no default is held.
	 */
	public static function stamp_unstamped_default(): int {
		$default = OperatorCloudAccount::default_account();
		if ($default === null) {
			return 0;
		}
		$q = DbConnector::get_instance()->get_db_link()->prepare("UPDATE cvp_customer_cloud_provisions
			SET cvp_oca_operator_cloud_account_id = ?
			WHERE cvp_hosting_mode = 'operator' AND cvp_oca_operator_cloud_account_id IS NULL
			AND COALESCE(cvp_instance_id, '') = '' AND cvp_delete_time IS NULL
			AND cvp_landing = 'instance'");
		$q->execute(array((int)$default->key));
		return $q->rowCount();
	}

	/** Does this site live in a container on a shared host, rather than on an instance of its own? */
	public function is_container(): bool {
		return (string)$this->get('cvp_landing') === 'container';
	}

	private function validate_row() {
		$origin = $this->get('cvp_origin') ?: 'order';
		if (!in_array($origin, array('order', 'admin', 'buyer'), true)) {
			throw new CustomerCloudProvisionException("Unknown origin '{$origin}'.");
		}
		if ($origin === 'order' && empty($this->get('cvp_external_order_item_id'))) {
			throw new CustomerCloudProvisionException('Order item id is required for order-origin provisions.');
		}
		$status = (string)($this->get('cvp_status') ?: 'pending_connect');
		if ($origin === 'buyer' && !$this->is_pre_payment() && empty($this->get('cvp_external_order_item_id'))) {
			// A buyer's row leaves the pre-payment states only by activation,
			// and activation is what stamps the paid order item. A buyer row at
			// ready with no order item is a site about to be built for free.
			throw new CustomerCloudProvisionException(
				"A buyer-origin provision at '{$status}' must carry the paid order item.");
		}
		if ($origin !== 'buyer' && $this->is_pre_payment()) {
			throw new CustomerCloudProvisionException("Only a buyer-origin provision may be at '{$status}'.");
		}
		if ($this->get('cvp_starter_host') && (string)($this->get('cvp_install_mode') ?: 'fresh') !== 'bare') {
			throw new CustomerCloudProvisionException('A starter host is a bare instance: no site of its own.');
		}
		$landing = (string)($this->get('cvp_landing') ?: 'instance');
		if (!in_array($landing, array('instance', 'container'), true)) {
			throw new CustomerCloudProvisionException("Unknown landing '{$landing}'.");
		}
		if ($landing === 'container') {
			if (trim((string)$this->get('cvp_instance_id')) !== '') {
				throw new CustomerCloudProvisionException(
					'A site in a container holds no instance id: the instance it runs on is its host, shared with other sites.');
			}
			// A buyer's draft is not ours yet: payment sets the operator mode.
			if (!$this->is_pre_payment() && ($this->get('cvp_hosting_mode') ?: 'customer') !== 'operator') {
				throw new CustomerCloudProvisionException('A site in a container is on one of our hosts, so its hosting mode is operator.');
			}
		} elseif ((int)$this->get('cvp_mgh_managed_host_id')) {
			throw new CustomerCloudProvisionException('A site on its own instance names no shared host.');
		}
		$domain_source = (string)$this->get('cvp_domain_source');
		if ($domain_source !== '' && !in_array($domain_source, array('own', 'register'), true)) {
			throw new CustomerCloudProvisionException("Unknown domain source '{$domain_source}'.");
		}
		$docker_mode = $this->get('cvp_docker_mode') ?: 'docker';
		if (!in_array($docker_mode, array('docker', 'bare-metal'), true)) {
			throw new CustomerCloudProvisionException("Unknown docker mode '{$docker_mode}'.");
		}
		$install_mode = $this->get('cvp_install_mode') ?: 'fresh';
		if (!in_array($install_mode, array('fresh', 'bare', 'copy', 'adopted'), true)) {
			throw new CustomerCloudProvisionException("Unknown install mode '{$install_mode}'.");
		}
		// A dormant copy: of a node, on bare metal, at a release, made by an admin.
		if ($install_mode === 'copy') {
			if (empty($this->get('cvp_source_node_id'))) {
				throw new CustomerCloudProvisionException('A copy names the node it copies.');
			}
			if ($docker_mode !== 'bare-metal') {
				throw new CustomerCloudProvisionException('A copy is installed on bare metal only.');
			}
			if (!preg_match('/^\d+\.\d+\.\d+$/', (string)$this->get('cvp_release'))) {
				throw new CustomerCloudProvisionException('A copy names the release it is installed at.');
			}
			if ($origin !== 'admin') {
				throw new CustomerCloudProvisionException('Copy provisions must be admin-origin.');
			}
		}
		// An adopted server was running before this plane knew it: an admin
		// recorded it against a node, and nothing installs on it.
		if ($install_mode === 'adopted') {
			if ($origin !== 'admin') {
				throw new CustomerCloudProvisionException('Adopted provisions must be admin-origin.');
			}
			if ($docker_mode !== 'bare-metal') {
				throw new CustomerCloudProvisionException('An adopted server is a whole machine, so bare metal.');
			}
		}
		// A bare instance (no site install) has no order to fulfill — it exists
		// for infrastructure roles like relay shards, which only admins create.
		if ($install_mode === 'bare' && $origin !== 'admin') {
			throw new CustomerCloudProvisionException('Bare provisions must be admin-origin.');
		}
		$hosting_mode = $this->get('cvp_hosting_mode') ?: 'customer';
		if (!in_array($hosting_mode, array('customer', 'operator', 'transferred'), true)) {
			throw new CustomerCloudProvisionException("Unknown hosting mode '{$hosting_mode}'.");
		}
		// A server is in one account: ours or a customer's, never both.
		if ((int)$this->get('cvp_oca_operator_cloud_account_id') && (int)$this->get('cvp_cca_customer_cloud_account_id')) {
			throw new CustomerCloudProvisionException('A server is in one cloud account: ours or the customer\'s, not both.');
		}
		if (empty($this->get('cvp_usr_user_id'))) {
			throw new CustomerCloudProvisionException('User is required.');
		}
		if (empty($this->get('cvp_domain'))) {
			throw new CustomerCloudProvisionException('Domain is required.');
		}
	}

	/** The provision statuses still working toward a running site, or stuck. */
	const OPEN_STATUSES = array('pending_connect', 'ready', 'booting', 'installing', 'failed', 'held');

	/**
	 * The states a buyer's row passes through before any money moves. A row in
	 * one of these holds nothing — no instance, no domain, no slug — and is the
	 * buyer's to edit or delete; nothing in the pipeline can see it.
	 */
	const PRE_PAYMENT_STATUSES = array('draft', 'pending_payment');

	/**
	 * How cvp_error begins on a site waiting for its buyer because their own
	 * cloud account would not make the server; the provider's words follow.
	 */
	const PROVIDER_REFUSED = 'Provider refused the server: ';

	/** The provider's words when this site waits on a refusal by its buyer's own account, else ''. */
	public function provider_refusal(): string {
		$error = (string)$this->get('cvp_error');
		if ((string)$this->get('cvp_status') !== 'pending_connect' || strpos($error, self::PROVIDER_REFUSED) !== 0) {
			return '';
		}
		return trim(substr($error, strlen(self::PROVIDER_REFUSED)));
	}

	/** Is this row still before payment (draft or frozen for the cart)? */
	public function is_pre_payment(): bool {
		return in_array((string)$this->get('cvp_status'), self::PRE_PAYMENT_STATUSES, true);
	}

	/**
	 * Is this domain or slug already held by a provision that is past payment?
	 *
	 * Any status from ready on counts, failed included: a failed provision may
	 * still hold an instance under that slug, and only a person can say
	 * otherwise. Drafts never hold anything, so two buyers may draft the same
	 * name and the second to pay is the one refused here — at activation, where
	 * the paid order gets an alert and a person, never silently.
	 */
	public static function held_by_live(string $domain, string $slug, int $except_id = 0): ?CustomerCloudProvision {
		$domain = strtolower(trim($domain));
		$slug = strtolower(trim($slug));
		foreach (array('domain' => $domain, 'slug' => $slug) as $option => $value) {
			if ($value === '') {
				continue;
			}
			$rows = new MultiCustomerCloudProvision(array(
				$option => $value, 'past_payment' => true, 'deleted' => false,
			), array('cvp_customer_cloud_provision_id' => 'DESC'));
			foreach ($rows as $row) {
				if ((int)$row->key !== $except_id) {
					return $row;
				}
			}
		}
		return null;
	}

	/** Hosted sites one buyer, or one card, may have at once (server_manager_hosted_sites_per_buyer). */
	public static function hosted_site_limit(): int {
		$n = (int)Globalvars::get_instance()->get_setting('server_manager_hosted_sites_per_buyer');
		return $n > 0 ? $n : 3;
	}

	/** Whether this account is let past the per-buyer limit (server_manager_hosted_sites_limit_exempt). */
	public static function hosted_limit_exempt(int $user_id): bool {
		$list = (string)Globalvars::get_instance()->get_setting('server_manager_hosted_sites_limit_exempt');
		return $user_id > 0 && in_array((string)$user_id, preg_split('/[\s,]+/', trim($list), -1, PREG_SPLIT_NO_EMPTY), true);
	}

	/** The most own-Linode sites one account may have (server_manager_own_linode_sites_per_buyer). */
	public static function own_linode_site_limit(): int {
		$n = (int)Globalvars::get_instance()->get_setting('server_manager_own_linode_sites_per_buyer');
		return $n > 0 ? $n : 3;
	}

	/**
	 * How many own-Linode sites this buyer holds past payment, not deleted.
	 * Each is a node this plane manages for good, so the free plan is capped
	 * per account (specs/own_linode_we_install.md W2). $except_id leaves out
	 * the row being decided.
	 */
	public static function own_linode_sites_held(int $user_id, int $except_id = 0): int {
		$db = DbConnector::get_instance()->get_db_link();
		$pre = "'" . implode("','", self::PRE_PAYMENT_STATUSES) . "'";
		$q = $db->prepare("SELECT COUNT(*) FROM cvp_customer_cloud_provisions
		          WHERE cvp_delete_time IS NULL AND cvp_plan = 'own_linode' AND cvp_usr_user_id = ?
		            AND cvp_status NOT IN ($pre) AND cvp_customer_cloud_provision_id <> ?");
		$q->execute(array($user_id, $except_id));
		return (int)$q->fetchColumn();
	}

	/**
	 * How many hosted sites (on the operator's account) this buyer, and this
	 * card, already hold: every row past payment that is not deleted, held
	 * and failed ones included, since each is a site paid for. $except_id
	 * leaves out the row being decided.
	 *
	 * @return array{account: int, card: int}
	 */
	public static function hosted_sites_held(int $user_id, string $fingerprint = '', int $except_id = 0): array {
		$db = DbConnector::get_instance()->get_db_link();
		$pre = "'" . implode("','", self::PRE_PAYMENT_STATUSES) . "'";
		// Sites a buyer bought (is_sold): a machine an admin made in our account
		// (a starter host, a relay shard, a test install) is nobody's purchase.
		$base = "SELECT COUNT(*) FROM cvp_customer_cloud_provisions
		          WHERE cvp_delete_time IS NULL AND cvp_hosting_mode = 'operator'
		            AND cvp_origin IN ('order', 'buyer') AND cvp_install_mode <> 'bare'
		            AND cvp_status NOT IN ($pre) AND cvp_customer_cloud_provision_id <> ?";
		$q = $db->prepare($base . ' AND cvp_usr_user_id = ?');
		$q->execute(array($except_id, $user_id));
		$account = (int)$q->fetchColumn();
		$card = 0;
		if ($fingerprint !== '') {
			$q = $db->prepare($base . ' AND cvp_card_fingerprint = ?');
			$q->execute(array($except_id, $fingerprint));
			$card = (int)$q->fetchColumn();
		}
		return array('account' => $account, 'card' => $card);
	}

	// ------------------------------------------------------------------
	// The draft's registrant snapshot (register source only)
	// ------------------------------------------------------------------

	/**
	 * Hold the contact block the domain will be registered with, sealed. It is
	 * a home address and phone number, kept only until activation copies it to
	 * the registration row. Same zero-config tolerance as RegisteredDomain:
	 * readable JSON where no secret_box_key exists.
	 */
	public function seal_registrant(array $contact): void {
		$json = json_encode($contact);
		try {
			$box = new SecretBox();
		} catch (\Throwable $e) {
			$this->set('cvp_registrant_sealed', $json);
			return;
		}
		$this->set('cvp_registrant_sealed',
			json_encode(array('enc' => $box->seal('cvp_customer_cloud_provisions.cvp_registrant_sealed', $json))));
	}

	/** The stored contact block, or null when there is none / it cannot be read. */
	public function open_registrant(): ?array {
		$stored = trim((string)$this->get('cvp_registrant_sealed'));
		if ($stored === '') {
			return null;
		}
		$decoded = json_decode($stored, true);
		if (!is_array($decoded)) {
			return null;
		}
		if (isset($decoded['enc']) && is_string($decoded['enc']) && SecretBox::looksEncrypted($decoded['enc'])) {
			$opened = (new SecretBox())->open($decoded['enc']);
			if ($opened['value'] === null) {
				return null;
			}
			$inner = json_decode($opened['value'], true);
			return is_array($inner) ? $inner : null;
		}
		return $decoded;
	}

	/**
	 * Every stored registrant blob, for the sealed-secret reconciler — the
	 * column is a JSON {"enc":"<blob>"} envelope, which this unwraps.
	 *
	 * @return array<array{ref:string, blob:?string}>
	 */
	public static function eachRegistrantBlob(): array {
		$out = array();
		$rows = new MultiCustomerCloudProvision(array('deleted' => false, 'has_registrant' => true));
		foreach ($rows as $row) {
			$decoded = json_decode((string)$row->get('cvp_registrant_sealed'), true);
			$blob = (is_array($decoded) && isset($decoded['enc']) && is_string($decoded['enc'])
				&& SecretBox::looksEncrypted($decoded['enc'])) ? $decoded['enc'] : null;
			$out[] = array('ref' => 'provision #' . $row->key . ' ' . $row->get('cvp_domain'), 'blob' => $blob);
		}
		return $out;
	}

	// ------------------------------------------------------------------
	// Test purchases name what they create
	// ------------------------------------------------------------------

	/** What every external thing a test purchase creates is named with, in front. */
	const TEST_NAME_PREFIX = 'test_';

	/**
	 * The paid line of this site's email and backups bundle: the one bought
	 * with the site, or one its buyer bought later for the site's address from
	 * their connected sites (that purchase is recorded on the service rows,
	 * not here). 0 when the site has none.
	 */
	public function bundle_order_item_id(): int {
		$with_site = (int)$this->get('cvp_services_order_item_id');
		if ($with_site > 0) {
			return $with_site;
		}
		$user_id = (int)$this->get('cvp_usr_user_id');
		$domain = trim((string)$this->get('cvp_domain'));
		if ($user_id <= 0 || $domain === '' || $this->is_operator_hosted() || !class_exists('ServiceTenant')) {
			return 0;
		}
		foreach (ServiceTenant::forHost($user_id, $domain) as $row) {
			if ((int)$row->get('svt_odi_order_item_id') > 0 && !$row->get('svt_revoked_time')) {
				return (int)$row->get('svt_odi_order_item_id');
			}
		}
		return 0;
	}

	/**
	 * The order line that paid for this site, when the store that sold it is
	 * THIS site's store; null otherwise. A setup-page purchase (origin buyer)
	 * is. An order polled from a store (origin order) names that store's line
	 * id, which is a line here only when the polled store is this site; any
	 * other local line with the same number is somebody else's, and acting on
	 * it (its subscription, its period end) would touch the wrong purchase.
	 */
	public function local_order_item(): ?OrderItem {
		return self::order_item($this->local_order_item_id());
	}

	/**
	 * One of this site's own store's order lines by id, or null (no such
	 * line, or no store here). The one place this plugin loads a line by id.
	 *
	 * @return OrderItem|null
	 */
	public static function order_item(int $item_id) {
		if ($item_id <= 0 || !class_exists('OrderItem')) {
			return null;
		}
		try {
			$item = new OrderItem($item_id, TRUE);
			return $item->key ? $item : null;
		} catch (\Throwable $e) {
			return null;
		}
	}

	/**
	 * Was this order line paid for with a test-mode payment? The one reading
	 * of the order's test flag, for a provision (is_test_purchase) and for a
	 * connected site's service row (JoineryServices::externalNamePrefix).
	 * $what names the asker in the log when the order cannot be read.
	 */
	public static function order_item_is_test($item, string $what): bool {
		if ($item === null) {
			return false;
		}
		try {
			$order_id = (int)$item->get('odi_ord_order_id');
			if ($order_id > 0) {
				$order = new Order($order_id, TRUE);
				return $order->key && (bool)$order->get('ord_test_mode');
			}
		} catch (\Throwable $e) {
			error_log('CustomerCloudProvision: could not read the order behind ' . $what . ' for its test flag: ' . $e->getMessage());
		}
		return false;
	}

	/**
	 * The paying line's id when this site's store sold it, else 0, without
	 * loading the line: for a reader that only looks the id up in its own
	 * rows (a domain filed against it).
	 */
	public function local_order_item_id(): int {
		$item_id = (int)$this->get('cvp_external_order_item_id');
		$origin = (string)$this->get('cvp_origin');
		if ($item_id <= 0 || ($origin !== 'buyer' && !($origin === 'order' && self::polls_own_store()))) {
			return 0;
		}
		return $item_id;
	}

	/**
	 * Whether the store PollHostingOrders reads is this site's own: no store
	 * named (the plane sells from itself, as the welcome email reads it), or
	 * one at this site's own address.
	 */
	public static function polls_own_store(): bool {
		$api = trim((string)Globalvars::get_instance()->get_setting('server_manager_getjoinery_api_url', false, true));
		if ($api === '' || rtrim($api, '/') === ProvisioningSetup::selfApiUrl()) {
			return true;
		}
		$theirs = strtolower((string)parse_url($api, PHP_URL_HOST));
		$ours = strtolower((string)parse_url(LibraryFunctions::get_absolute_url(''), PHP_URL_HOST));
		return $theirs !== '' && $theirs === $ours;
	}

	/** @var ?bool memo of is_test_purchase() for this row */
	private $test_purchase = null;

	/**
	 * Was this site bought with a test-mode payment? Then everything the
	 * pipeline creates for it outside this platform — the cloud instance, the
	 * mail subaccount and its SMTP user, the node's own name — is named with
	 * TEST_NAME_PREFIX in front, so a rehearsal's leftovers can be told from a
	 * customer's at a glance in every provider's console and never mistaken
	 * for something to keep. Decided by the paid order's own test flag; a row
	 * with no order (an admin's install) is not a test purchase.
	 */
	public function is_test_purchase(): bool {
		if ($this->test_purchase !== null) {
			return $this->test_purchase;
		}
		$this->test_purchase = self::order_item_is_test($this->local_order_item(), 'provision #' . $this->key);
		return $this->test_purchase;
	}

	/** TEST_NAME_PREFIX for a test purchase, '' otherwise: put it in front of every external name. */
	public function external_name_prefix(): string {
		return $this->is_test_purchase() ? self::TEST_NAME_PREFIX : '';
	}

	/** The install-password states in which the plane still holds a password. */
	const PASSWORD_HELD_STATES = array('held', 'kept', 'retiring', 'retire_failed');

	/**
	 * Whose vault the kept password seals to: the owner column, which the keep
	 * sets to the holder first. The default falls back to cvp_usr_user_id,
	 * which on a provision is the buyer, and the root password must never seal
	 * to the customer, so an unset owner refuses the write.
	 */
	protected static function sealOwnerForWrite(array $row): ?int {
		$owner = static::sealedOwnerUserIdFor($row);
		// Nothing to seal (the column written empty): nothing to refuse.
		if ($owner === null && (string)($row['cvp_root_pass_vault_sealed'] ?? '') === '') {
			return null;
		}
		if ($owner === null) {
			throw new CustomerCloudProvisionException('A kept install password seals to its holder, and none is set on this row.');
		}
		return $owner;
	}

	/**
	 * The provision whose instance lives at this address, or null. Used when a
	 * join request arrives: a request from a provision's own instance address
	 * is that machine asking to be managed, and approval can check the claim
	 * against the provider. Newest first, so a re-provision of the same
	 * address names the current row.
	 */
	/**
	 * One spelling for an address: IPv6 in its compressed lowercase form so a
	 * source address and a provider report compare as strings; IPv4 as given.
	 */
	public static function normalize_address(string $ip): string {
		$ip = trim($ip);
		if ($ip === '') {
			return '';
		}
		$packed = @inet_pton($ip);
		return $packed === false ? $ip : (string)inet_ntop($packed);
	}

	/**
	 * The instance's addresses are stored in their one canonical spelling, as
	 * for_machine_address() looks them up: a provider may report an IPv6 with
	 * leading zeros (Linode: 2600:...:00ff:...), which no machine joining from
	 * it ever spells that way.
	 */
	private function normalize_addresses(): void {
		foreach (['cvp_instance_ip', 'cvp_instance_ipv6'] as $col) {
			$v = (string)$this->get($col);
			if ($v !== '' && self::normalize_address($v) !== $v) {
				$this->set($col, self::normalize_address($v));
			}
		}
	}

	/** Every address the provider has reported for this instance, normalized. */
	public function machine_addresses(): array {
		$out = [];
		foreach (['cvp_instance_ip', 'cvp_instance_ipv6'] as $col) {
			$a = self::normalize_address((string)$this->get($col));
			if ($a !== '') {
				$out[] = $a;
			}
		}
		return $out;
	}

	public static function for_machine_address(string $ip) {
		$ip = self::normalize_address($ip);
		if ($ip === '') {
			return null;
		}
		// A dual-stack machine reaches the plane over whichever family routes;
		// the instance is known by both its IPv4 and its IPv6.
		$filter = (strpos($ip, ':') !== false)
			? ['cvp_instance_ipv6' => $ip, 'deleted' => false]
			: ['instance_ip' => $ip, 'deleted' => false];
		$rows = new MultiCustomerCloudProvision($filter, ['cvp_customer_cloud_provision_id' => 'DESC']);
		foreach ($rows as $row) {
			if (trim((string)$row->get('cvp_instance_id')) !== '') {
				return $row;
			}
		}
		return null;
	}

	/** Is this provision's instance created on the operator's own account? */
	/**
	 * The name a docker provision's host agent asks to join as: the site name
	 * and "-host", as SiteRolloutPayload gives it to install.sh. The site name, not the slug: the install form takes them
	 * separately, and they often differ (slug wp7-scratch, site wp7scratch).
	 * Null for a bare instance, whose one agent takes the site name and is
	 * approved from the provision's node.
	 */
	public function host_agent_name(): ?string {
		if (($this->get('cvp_install_mode') ?: 'fresh') === 'bare') {
			return null;
		}
		$site = trim((string)$this->get('cvp_sitename')) ?: trim((string)$this->get('cvp_slug'));
		return $site !== '' ? $site . '-host' : null;
	}

	/** The name the site agent asks to join as: the site name, else the slug (install.sh's --node-name). */
	public function site_agent_name(): string {
		return trim((string)$this->get('cvp_sitename')) ?: trim((string)$this->get('cvp_slug'));
	}

	public function is_operator_hosted(): bool {
		return ($this->get('cvp_hosting_mode') ?: 'customer') === 'operator';
	}

	/** Was this Managed site's instance handed to its customer's own account? */
	public function is_transferred(): bool {
		return (string)$this->get('cvp_hosting_mode') === 'transferred';
	}

	// ── One layer of encryption, never two (specs/hosted_data_promise_disk_encryption.md D1a) ──

	/**
	 * Whether this management node makes encrypted data roots at all: the core
	 * setting data_root_encryption_offered, off until the launch release. While
	 * it is off, no path that creates a provision sets cvp_data_root_encrypted.
	 */
	public static function data_root_encryption_offered(): bool {
		return (string)Globalvars::get_instance()->get_setting('data_root_encryption_offered', true, true) === '1';
	}

	/**
	 * Whether a new server is born with its data root encrypted when nobody
	 * chose otherwise: encryption is offered here, and the server is in one of
	 * our accounts (a hosted birth). A server in a customer's own account is a
	 * self-hosted machine, born unencrypted until its owner's recovery key is
	 * proven (D2).
	 */
	public static function born_encrypted_by_default(string $hosting_mode): bool {
		return self::data_root_encryption_offered() && $hosting_mode === 'operator';
	}

	/**
	 * The provider's answer about its own disk encryption, from a normalized
	 * instance array: enabled, disabled, or unknown when it gave none.
	 */
	public static function provider_layer_reported(array $instance): string {
		$layer = (string)($instance['disk_encryption'] ?? '');
		return in_array($layer, array('enabled', 'disabled'), true) ? $layer : 'unknown';
	}

	/** Why an encrypted provision whose instance reports the provider's layer on is failed. */
	public static function two_layers_reason(string $instance_id): string {
		return "The provider's own disk encryption is on for instance {$instance_id}, and a data root encrypted by us "
			. 'must be the only layer, so nothing was installed. The instance is left in place: delete it at the provider, '
			. 'then provision again.';
	}

	/**
	 * One line for the node page: whose encryption the server's data sits
	 * under. Empty when nothing is known (a provision that was never asked).
	 * What the machine reports now wins over how it was born: its host
	 * report's data_root_encryption ('none', or the encrypted volume's facts)
	 * and the provider's layer under the data root as the node page reads it
	 * (DataRootEncryptionOffer::provider_layer()). A data root encrypted in
	 * place after its provision read 'not encrypted by us' (B44).
	 */
	public function data_root_line($reported = null, ?string $provider_layer = null): string {
		$encrypted = (bool)$this->get('cvp_data_root_encrypted');
		if ($reported === 'none') {
			$encrypted = false;
		} elseif (is_array($reported) && isset($reported['backing'])) {
			$encrypted = strpos((string)$reported['backing'], 'luks-') === 0;
		}
		$layer = $provider_layer ?? (string)$this->get('cvp_provider_disk_encryption');
		if (!$encrypted && $layer === '') {
			return '';
		}
		$said = array('enabled' => 'on', 'disabled' => 'off')[$layer] ?? 'unknown';
		return 'Data root: ' . ($encrypted ? 'encrypted by us' : 'not encrypted by us')
			. ' · provider\'s disk encryption: ' . $said;
	}

	/**
	 * Did somebody buy this site? An order or a buyer's checkout made it, and it
	 * is a whole site, not a bare machine. A relay shard and a site copy are
	 * on the operator's account too, made by the operator: they are never
	 * billed, never put on a trial and never handed to a customer.
	 */
	public function is_sold(): bool {
		return in_array((string)$this->get('cvp_origin'), array('order', 'buyer'), true)
			&& (string)$this->get('cvp_install_mode') !== 'bare';
	}

	/**
	 * Where the buyer's first admin password stands:
	 *   none      never minted (a bare instance, or a provision that predates it)
	 *   sealed    minted and still readable — the buyer can reveal it once
	 *   revealed  shown once and erased; the site's forgot-password is the way back
	 */
	public function admin_password_state(): string {
		if (trim((string)$this->get('cvp_admin_pass_sealed')) !== '') {
			return 'sealed';
		}
		return $this->get('cvp_admin_pass_revealed_time') ? 'revealed' : 'none';
	}

	/**
	 * The newest live provision for a node, or null. The install password, the
	 * admin password and the hosting mode all live on the provision rather than
	 * the node, so anything working on a node's install has to find its row.
	 */
	public static function latest_for_node($node_id) {
		$node_id = (int)$node_id;
		if (!$node_id) {
			return null;
		}
		$rows = new MultiCustomerCloudProvision(['node_id' => $node_id, 'deleted' => false], ['cvp_customer_cloud_provision_id' => 'DESC']);
		foreach ($rows as $row) {
			return $row;
		}
		return null;
	}

	/**
	 * Does this node's provision still seal an admin password the install can
	 * be handed? A retry after the buyer revealed it installs without one.
	 */
	public static function holds_admin_password($node_id): bool {
		$provision = self::latest_for_node($node_id);
		return $provision !== null && $provision->admin_password_state() === 'sealed';
	}

	/** The statuses a provision can be cleared off the board in. */
	const DISMISSIBLE_STATUSES = array('failed', 'pending_connect');

	/**
	 * Why this provision cannot be cleared off the board, or an empty array if
	 * it can be.
	 *
	 * This row is the only record the plane keeps of anything the provision
	 * brought into existence: an instance running on someone's cloud account,
	 * a node, a mail subaccount, a password a machine still accepts. Hiding
	 * the row would leave that thing real, still billed, and on no page — so
	 * a provision is dismissible exactly when it holds none of them. What is
	 * left then is a note about something that did not happen, and clearing it
	 * should not take hand-written SQL.
	 *
	 * The reasons are the message. A caller shows them instead of a bare
	 * refusal, so an operator can see what has to be dealt with first.
	 */
	public function dismiss_blockers(): array {
		$blockers = array();

		$status = (string)$this->get('cvp_status');
		if (!in_array($status, self::DISMISSIBLE_STATUSES, true)) {
			$blockers[] = ($status === 'done')
				? 'it succeeded, and a provision that built a site keeps its record'
				: "it is still working (status '{$status}') — wait for it to finish or fail";
		}
		if (trim((string)$this->get('cvp_instance_id')) !== '') {
			$blockers[] = 'an instance was created on a cloud account and is still billed — deprovision it first';
		}
		if ((int)$this->get('cvp_mgn_managed_node_id')) {
			$blockers[] = 'it has a managed node — remove the node instead';
		}
		if (trim((string)$this->get('cvp_kept_address_ids')) !== '') {
			$blockers[] = 'addresses are kept in the cloud account for its next server, and are billed until it is made or its node is removed';
		}
		if (trim((string)$this->get('cvp_smtp2go_subaccount_id')) !== '') {
			$blockers[] = 'it created a mail subaccount that is still live';
		}
		if (in_array((string)$this->get('cvp_install_password'), self::PASSWORD_HELD_STATES, true)) {
			$blockers[] = 'this plane still holds an install password the machine accepts';
		}
		if ((int)$this->get('cvp_external_order_item_id') && !$this->order_closed()) {
			$blockers[] = 'a paid order is waiting on it: refund it, or cancel its subscription, first';
		}

		return $blockers;
	}

	/**
	 * Has the order behind this row been dealt with, so the row may leave the
	 * board: its subscription cancelled, or what was paid refunded in full.
	 * Only a line this site's store sold can be read; another store's never is.
	 */
	public function order_closed(): bool {
		$item = $this->local_order_item();
		if ($item === null) {
			return false;
		}
		if ($item->get('odi_is_subscription')) {
			return trim((string)$item->get('odi_subscription_cancelled_time')) !== '';
		}
		// A line that cost nothing (the free own-Linode install) has nothing
		// to refund or cancel (hosting_after_purchase B21).
		$price = (float)$item->get('odi_price');
		return $price <= 0 || (float)$item->get('odi_refund_amount') >= $price;
	}

	/** Can this provision be cleared off the board? See dismiss_blockers(). */
	public function can_dismiss(): bool {
		return count($this->dismiss_blockers()) === 0;
	}

	/**
	 * Why Retry setup is not offered for this row, or '' when it is: a paid
	 * site that failed before it had a node (the node's own Retry install
	 * covers one that has). (hosting_after_purchase O1)
	 */
	public function retry_setup_refusal(): string {
		if ((string)$this->get('cvp_status') !== 'failed') {
			return 'it has not failed';
		}
		if ((int)$this->get('cvp_mgn_managed_node_id') > 0) {
			return 'it has a node: use Retry install on the node';
		}
		return '';
	}

	/**
	 * Send a failed site back to be built. A server it already has is found
	 * again rather than made twice (ProvisionCustomerCloud::handle_ready).
	 * Whatever failed it must be put right first, or it fails the same way.
	 * Saves.
	 */
	public function retry_setup(): void {
		$why = $this->retry_setup_refusal();
		if ($why !== '') {
			throw new CustomerCloudProvisionException('Retry setup is not possible: ' . $why . '.');
		}
		// No server yet: it may have failed before its activation finished,
		// so activation runs again (CustomerCloudFulfillment::rerun_activation).
		// A server already made means it was activated and failed while
		// starting: it goes back to be built, and finds that server again.
		// Only a site bought on the setup page was ever a draft activation can
		// take; a polled order's row goes straight back to be built (B31).
		if (trim((string)$this->get('cvp_instance_id')) === '' && (string)$this->get('cvp_origin') === 'buyer'
				&& $this->local_order_item() !== null) {
			require_once(PathHelper::getIncludePath('plugins/server_manager/includes/fulfillment_providers/CustomerCloudFulfillment.php'));
			try {
				CustomerCloudFulfillment::rerun_activation($this);
			} catch (Throwable $e) {
				throw new CustomerCloudProvisionException('Retry setup ran its activation again and it stopped: ' . $e->getMessage());
			}
			$this->load();
			return;
		}
		$this->set('cvp_status', 'ready');
		$this->set('cvp_error', null);
		$this->save();
	}

	/**
	 * Start a failed email setup again, from the step after the last one that
	 * left something at the provider, so nothing is made there twice.
	 * (hosting_after_purchase E2, B7) Saves.
	 */
	public function retry_mail(): string {
		if ((string)$this->get('cvp_mail_state') !== 'failed') {
			throw new CustomerCloudProvisionException('Its email setup has not failed.');
		}
		if (trim((string)$this->get('cvp_smtp2go_subaccount_id')) === '') {
			$from = 'pending';
		} elseif (trim((string)$this->get('cvp_smtp2go_domain_id')) === '') {
			$from = 'subaccount_created';
		} elseif (trim((string)$this->get('cvp_smtp2go_user_id')) === '') {
			$from = 'domain_added';
		} else {
			$from = 'smtp_user_created';
		}
		$this->set('cvp_mail_state', $from);
		$this->set('cvp_mail_error', null);
		$this->set('cvp_mail_retry_time', gmdate('Y-m-d H:i:s'));
		$this->save();
		return $from;
	}

	/**
	 * Record a terminal failure. Saves.
	 */
	public function fail($message) {
		$this->set('cvp_status', 'failed');
		$this->set('cvp_error', mb_substr((string)$message, 0, 4000));
		$this->save();
		// The run installing its server ends with it, its one-time password
		// and token erased: nothing waits on a server for a failed site.
		$run_id = intval($this->get('cvp_sro_server_rollout_id'));
		if ($run_id > 0) {
			$run = new ServerRollout($run_id, TRUE);
			if ($run->key && $run->isLive()) {
				$run->failIfLive('The site\'s provision failed: ' . mb_substr((string)$message, 0, 3000));
			}
		}
	}
}

class MultiCustomerCloudProvision extends SystemMultiBase {
	protected static $model_class = 'CustomerCloudProvision';

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = [];

		if (isset($this->options['user_id'])) {
			$filters['cvp_usr_user_id'] = [$this->options['user_id'], PDO::PARAM_INT];
		}

		if (isset($this->options['status'])) {
			$filters['cvp_status'] = [$this->options['status'], PDO::PARAM_STR];
		}

		if (isset($this->options['statuses']) && is_array($this->options['statuses']) && count($this->options['statuses'])) {
			$wanted = array_map(function ($s) {
				return preg_replace('/[^a-z_]/', '', (string)$s);
			}, $this->options['statuses']);
			$filters['cvp_status'] = SqlCondition::bind('IN (?)', $wanted);
		}

		if (isset($this->options['external_order_item_id'])) {
			$filters['cvp_external_order_item_id'] = [$this->options['external_order_item_id'], PDO::PARAM_INT];
		}

		if (isset($this->options['account_id'])) {
			$filters['cvp_cca_customer_cloud_account_id'] = [$this->options['account_id'], PDO::PARAM_INT];
		}

		if (isset($this->options['node_id'])) {
			$filters['cvp_mgn_managed_node_id'] = [$this->options['node_id'], PDO::PARAM_INT];
		}

		if (isset($this->options['fleet_seed_states']) && is_array($this->options['fleet_seed_states']) && count($this->options['fleet_seed_states'])) {
			$wanted = array_map(function ($s) {
				return preg_replace('/[^a-z_]/', '', (string)$s);
			}, $this->options['fleet_seed_states']);
			$filters['cvp_fleet_seed_state'] = SqlCondition::bind('IN (?)', $wanted);
		}

		if (isset($this->options['install_password_states']) && is_array($this->options['install_password_states']) && count($this->options['install_password_states'])) {
			$wanted = array_map(function ($s) {
				return preg_replace('/[^a-z_]/', '', (string)$s);
			}, $this->options['install_password_states']);
			$filters['cvp_install_password'] = SqlCondition::bind('IN (?)', $wanted);
		}

		if (isset($this->options['hosting_mode'])) {
			$filters['cvp_hosting_mode'] = [$this->options['hosting_mode'], PDO::PARAM_STR];
		}

		if (isset($this->options['mail_states']) && is_array($this->options['mail_states']) && count($this->options['mail_states'])) {
			$wanted = array_map(function ($s) {
				return preg_replace('/[^a-z_]/', '', (string)$s);
			}, $this->options['mail_states']);
			$filters['cvp_mail_state'] = SqlCondition::bind('IN (?)', $wanted);
		}

		if (isset($this->options['instance_ip'])) {
			$filters['cvp_instance_ip'] = [$this->options['instance_ip'], PDO::PARAM_STR];
		}

		if (isset($this->options['origin'])) {
			$filters['cvp_origin'] = [$this->options['origin'], PDO::PARAM_STR];
		}

		// Rows that hold a site: a bare install is a machine with none (a
		// starter host, a relay shard), never one of anybody's sites.
		// Sites paid with the email and backups bundle (specs/own_linode_we_install.md W4).
		if (!empty($this->options['has_services_order'])) {
			$filters['cvp_services_order_item_id'] = "IS NOT NULL";
		}

		if (isset($this->options['plan'])) {
			$filters['cvp_plan'] = [(string)$this->options['plan'], PDO::PARAM_STR];
		}

		if (!empty($this->options['has_site'])) {
			$filters['cvp_install_mode'] = "<> 'bare'";
		}

		if (isset($this->options['domain'])) {
			$filters['cvp_domain'] = [strtolower(trim((string)$this->options['domain'])), PDO::PARAM_STR];
		}

		if (isset($this->options['slug'])) {
			$filters['cvp_slug'] = [strtolower(trim((string)$this->options['slug'])), PDO::PARAM_STR];
		}

		// Rows that are past payment: everything but the buyer's pre-payment
		// states. The complement of the draft sweep's view of the table.
		if (!empty($this->options['past_payment'])) {
			$filters['cvp_status'] = SqlCondition::bind('NOT IN (?)', CustomerCloudProvision::PRE_PAYMENT_STATUSES);
		}

		if (!empty($this->options['has_registrant'])) {
			$filters['cvp_registrant_sealed'] = "IS NOT NULL";
		}

		// The draft sweep: rows whose last change is older than a UTC timestamp
		// (gmdate('Y-m-d H:i:s')). The value is validated to that shape here, so
		// the literal condition below can never carry anything else.
		if (isset($this->options['updated_before'])) {
			$before = (string)$this->options['updated_before'];
			if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $before)) {
				throw new CustomerCloudProvisionException('updated_before must be a Y-m-d H:i:s UTC timestamp.');
			}
			$filters['cvp_update_time'] = SqlCondition::bind('< ?', $before);
		}

		// Everything an operator still has a reason to watch: a provision working
		// toward a site (or stuck), and a finished one whose install password
		// this plane still holds.
		if (!empty($this->options['open'])) {
			$filters['(cvp_status'] = SqlCondition::bind('IN (?) OR cvp_install_password IN (?))',
				CustomerCloudProvision::OPEN_STATUSES, CustomerCloudProvision::PASSWORD_HELD_STATES);
		}


		return $this->_get_resultsv2('cvp_customer_cloud_provisions', $filters, $this->order_by, $only_count, $debug);
	}
}
?>
