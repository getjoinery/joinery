<?php
/** @joinery-admin level=10 */
/**
 * Server Manager - Install New Node
 * URL: /admin/server_manager/install_node_form
 *
 * One-click node provisioning of a NEW cloud instance: creates an admin-origin
 * CustomerCloudProvision at 'ready'; the Provision Customer Cloud task births
 * the instance in the connected cloud account and dispatches the one-session
 * bootstrap from there (specs/ssh_single_bootstrap.md). An existing server is
 * not installed from here: the plane never opens SSH to a machine it did not
 * create. It is enrolled from its own Admin → System → Management Node page
 * and added on the Connect Site page.
 *
 * @version 1.24 - a Starter host on a plan under 4 GB is refused, naming the plan (ManagedHost::starter_plan_refusal)
 * @version 1.23 - the intro and the beta help say the server installs itself and its root password is console-only
 * @version 1.22 - a Starter host holds 7 sites (hosting_paid_launch B3)
 * @version 1.21 - Install Type shows and hides the site fields by visibility_rules (no inline script)
 * @version 1.20 - Install Type 'Starter host': a bare instance made a multi-tenant host for Starter sites
 *                 (specs/starter_tier.md); a Linode 4 GB holds eight
 * @version 1.19 - the Keep root SSH login help says a fresh install keeps an emergency root password during the beta
 * @version 1.18 - a server in one of our accounts is born with its data root encrypted where data_root_encryption_offered
 *                 is on, and the form says so (specs/hosted_data_promise_disk_encryption.md D1a)
 * @version 1.17 - the Cloud Account list is every account held, ours first with the default chosen; a server in one
 *                 of ours names that account (cloud_accounts_list)
 * @version 1.16 - the operator's own cloud account (its operator token) is offered beside connected ones, as the
 *                 Copy tab offers it; a provision on it is hosting mode operator, owned by the admin asking
 * @version 1.15 -'Keep root SSH login (not recommended)' with the public keys to put on root; unticked, root login is off
 *                 (specs/site_copy.md WP15)
 * @version 1.14 - a site name is 2 to 50 characters (install.sh refuses one letter); a one-character slug
 *                 (a bare install's site name) becomes node-<slug>; a long display name's slug is cut to fit
 *                 the 50-character slug column with its collision suffix
 * @version 1.13 - connected accounts named as the provider names them; an expired connection is not offered (B47)
 * @version 1.12 - the Clone install type is gone (site_copy.md WP9): a site on a new server is a copy, made
 *                 from the source node's Copy tab
 * @version 1.11 - the region falls back to us-east
 * @version 1.10 - the Clone option names what it carries (database, uploads, static files) and what it does not
 * @version 1.9 - the instance-type fallback and hint name the 1 GB nanode, the size every instance should be
 * @version 1.8 - a bare instance is encoded as docker_mode 'docker' (it is a Docker host with no site); the
 *                builder refused the bare-metal encoding this form used, so every bare provision failed
 * @version 1.7 - cloud instances only: the existing-server target (an SSH key on a machine the plane
 *                did not create) is gone with the SSH surface it needed
 * @version 1.6 - From-backup is a clone over HTTPS from the source site (specs/ssh_single_bootstrap.md):
 *                no backup-file choice, and the domain given is the new site's own
 * @version 1.5 - Bare install mode: cloud instance with no site (infrastructure nodes)
 * @version 1.4 - Cloud-instance target (admin-origin provisions)
 */
require_once(PathHelper::getIncludePath('includes/AdminPage.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/data/managed_nodes_class.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/data/management_jobs_class.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/data/customer_cloud_accounts_class.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/data/customer_cloud_provisions_class.php'));
require_once(PathHelper::getIncludePath('data/users_class.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/includes/JobCommandBuilder.php'));

$session = SessionControl::get_instance();
$session->set_return();

$error = null;
$field_errors = [];

if ($_POST && isset($_POST['mgn_name'])) {
	try {
		$mode        = $_POST['install_mode'] ?? 'fresh';
		// A starter host is a bare instance, installed as a multi-tenant host.
		$is_starter_host = ($mode === 'starter_host');
		if ($is_starter_host) {
			$mode = 'bare';
		}
		$sitename    = trim($_POST['sitename'] ?? '');
		$docker_mode = $_POST['docker_mode'] ?? '';

		$is_cloud_target = true; // the only target this form has
		$is_bare         = ($mode === 'bare');

		if (!in_array($mode, ['fresh', 'bare'], true)) {
			$field_errors['install_mode'] = 'Choose an install type.';
		}

		if (!$is_bare) {
			if (!$sitename) {
				$field_errors['sitename'] = 'Site name is required.';
			} elseif (!preg_match('/^[a-z0-9_]{2,50}$/', $sitename)) {
				$field_errors['sitename'] = 'Lowercase letters, numbers, and underscores only, 2 to 50 of them.';
			}
			if ($docker_mode !== 'docker' && $docker_mode !== 'bare-metal') {
				$field_errors['docker_mode'] = 'Choose Docker or Bare-metal.';
			}
		}

		// Root SSH login is off unless asked for; asked for, it takes the keys given here.
		$root_ssh_keys = '';
		if (!empty($_POST['keep_root_login'])) {
			$typed = trim((string)($_POST['root_ssh_keys'] ?? ''));
			$kept = JobCommandBuilder::root_key_lines($typed);
			$wanted = count(array_filter(array_map('trim', preg_split('/\R/', $typed)), function ($l) { return $l !== ''; }));
			if (!$kept) {
				$field_errors['root_ssh_keys'] = 'Paste at least one public key (ssh-ed25519 AAAA… name) to keep root login.';
			} elseif (count($kept) !== $wanted) {
				$field_errors['root_ssh_keys'] = 'Every line must be a plain public key (type, key, optional name). Lines with options such as command= or from= are not accepted.';
			} else {
				$root_ssh_keys = implode("\n", $kept);
			}
		}

		$domain = rtrim(preg_replace('#^https?://#i', '', trim($_POST['domain'] ?? '')), '/');
		if (!$domain) {
			$field_errors['domain'] = 'Domain is required.';
		}

		$target = null;
		if ($is_cloud_target) {
			// A Linode grant lasts two hours and cannot be refreshed. Saying
			// so here beats a provision that parks for re-connect on its
			// first tick and emails the buyer about it.
			try {
				$target = HeldCloudAccounts::resolve((string)($_POST['cloud_account'] ?? ''));
			} catch (DisplayableUserException $e) {
				$field_errors['cloud_account'] = $e->getMessage();
			}
			if (trim($_POST['cloud_region'] ?? '') === '') {
				$field_errors['cloud_region'] = 'Region is required.';
			}
			if (trim($_POST['cloud_instance_type'] ?? '') === '') {
				$field_errors['cloud_instance_type'] = 'Instance type is required.';
			} elseif ($is_starter_host && $target) {
				// Its places are counted for a 4 GB server: a smaller one would
				// be offered sites it cannot run.
				$plan_driver = $target['oca'] ? $target['oca']->driver()
					: (ProvisionCustomerCloud::account_driver($target['cca'], false)['driver'] ?? null);
				$too_small = ManagedHost::starter_plan_refusal($plan_driver, trim($_POST['cloud_region'] ?? ''), trim($_POST['cloud_instance_type']));
				if ($too_small !== '') {
					$field_errors['cloud_instance_type'] = $too_small;
				}
			}
		}

		if (empty($field_errors)) {
			// Generate slug from display name; append counter if collision
			$base_slug = strtolower(trim($_POST['mgn_name']));
			$base_slug = preg_replace('/[^a-z0-9]+/', '-', $base_slug);
			// The slug columns (mgn_slug, cvp_slug) are 50 characters; room is
			// left for the collision suffix below.
			$base_slug = trim(substr(trim($base_slug, '-'), 0, 45), '-') ?: 'node';
			// A bare install's site name is this slug, and the install refuses
			// a one-letter one (Docker takes no such container name).
			if (strlen($base_slug) < 2) {
				$base_slug = 'node-' . $base_slug;
			}
			$slug      = $base_slug;
			$counter   = 2;
			$existing_check = new MultiManagedNode(['slug' => $slug, 'deleted' => false]);
			while ($existing_check->count_all() > 0) {
				$slug = $base_slug . '-' . $counter++;
				$existing_check = new MultiManagedNode(['slug' => $slug, 'deleted' => false]);
			}

			if ($is_cloud_target) {
				// No server exists yet — record what to build and let the
				// Provision Customer Cloud task birth the instance and
				// dispatch the install from there. On a connected account the
				// provision belongs to the grant owner: if the grant goes
				// stale, they are the one who can re-connect and resume it. In
				// one of our accounts it is our server, recorded against the
				// admin asking.
				$owner = new User($target['oca'] ? $session->get_user_id() : $target['owner_id'], TRUE);

				$provision = new CustomerCloudProvision(NULL);
				$provision->set('cvp_origin',         'admin');
				$provision->set('cvp_usr_user_id',    $owner->key);
				$provision->set('cvp_domain',         $domain);
				$provision->set('cvp_slug',           $slug);
				$provision->set('cvp_sitename',       $is_bare ? $slug : $sitename);
				$provision->set('cvp_buyer_email',    $owner->key ? $owner->get('usr_email') : '');
				$provision->set('cvp_buyer_name',     $owner->key ? trim($owner->get('usr_first_name') . ' ' . $owner->get('usr_last_name')) : '');
				$provision->set('cvp_status',         'ready');
				$provision->set('cvp_hosting_mode',   $target['hosting_mode']);
				$provision->set('cvp_provider',       $target['provider']);
				if ($target['oca']) {
					$provision->set('cvp_oca_operator_cloud_account_id', (int)$target['oca']->key);
				} else {
					$provision->set('cvp_cca_customer_cloud_account_id', (int)$target['cca']->key);
				}
				$provision->set('cvp_region',         trim($_POST['cloud_region']));
				$provision->set('cvp_instance_type',  trim($_POST['cloud_instance_type']));
				$provision->set('cvp_docker_mode',    $is_bare ? 'docker' : $docker_mode); // a bare instance IS a Docker host; the builder refuses any other shape for it
				$provision->set('cvp_install_mode',   $mode);
				$provision->set('cvp_starter_host',   $is_starter_host);
				// A server in one of our accounts is born with its data root
				// encrypted by us, where this management node offers it.
				if (CustomerCloudProvision::born_encrypted_by_default($target['hosting_mode'])) {
					$provision->set('cvp_data_root_encrypted', true);
				}
				if ($root_ssh_keys !== '') {
					$provision->set('cvp_root_ssh_keys', $root_ssh_keys);
				}
				$provision->prepare();
				$provision->save();

				header('Location: /admin/server_manager/install_node_form?provision_created=' . $provision->key);
				exit;
			}

		}
	} catch (Exception $e) {
		$error = $e->getMessage();
	}
}

// Every account held, ours first — target options for cloud-instance birth
$cloud_targets = HeldCloudAccounts::targets();
$cloud_account_options = ['' => '-- Select a cloud account --'] + $cloud_targets['options'];
$has_cloud_accounts = count($cloud_account_options) > 1;

$page = new AdminPage();
$page->admin_header([
	'menu-id'        => 'server-manager',
	'page_title'     => 'Remote Install',
	'readable_title' => 'Remote Install',
	'breadcrumbs'    => [
		'Server Manager' => '/admin/server_manager',
		'Remote Install' => '',
	],
	'session' => $session,
]);

if ($error) {
	echo '<div class="alert alert-danger">' . htmlspecialchars($error) . '</div>';
}
if (!empty($_GET['provision_created'])) {
	echo '<div class="alert alert-success">Cloud provision #' . intval($_GET['provision_created'])
		. ' created. The provisioning task creates the instance within a couple of minutes; the node and its install job then appear on the '
		. '<a href="/admin/server_manager" class="alert-link">Server Manager dashboard</a>. Failures alert the ops email.</div>';
}

$page->begin_box(['title' => 'New Node']);

$formwriter = $page->getFormWriter('install_form', [
	'values' => [
		'mgn_name'       => $_POST['mgn_name'] ?? '',
		'sitename'       => $_POST['sitename'] ?? '',
		'docker_mode'    => $_POST['docker_mode'] ?? '',
		'install_mode'   => $_POST['install_mode'] ?? 'fresh',
		'domain'         => $_POST['domain'] ?? '',
		'cloud_account'  => $_POST['cloud_account'] ?? $cloud_targets['default'],
		'cloud_region'   => $_POST['cloud_region'] ?? (Globalvars::get_instance()->get_setting('server_manager_customer_cloud_region') ?: 'us-east'),
		'cloud_instance_type' => $_POST['cloud_instance_type'] ?? (Globalvars::get_instance()->get_setting('server_manager_customer_cloud_type') ?: 'g6-nanode-1'),
	],
]);

// Propagate server-side field errors to FormWriter
foreach ($field_errors as $field => $msg) {
	$formwriter->addError($field, $msg);
}

$formwriter->begin_form();

$formwriter->textinput('mgn_name', 'Display Name', [
	'required'    => true,
	'placeholder' => 'e.g., Getjoinery Orgs',
]);

echo '<p class="text-muted small mb-3">A new instance is created in one of this management node\'s cloud accounts or a customer\'s connected one, and installs itself from its first boot and reports back when it is ready. Its root password, sealed by this '
	. 'management node, works only at the provider\'s console, never over SSH; the machine is reached through its agent. '
	. 'To manage a server that already exists, add it on <a href="/admin/server_manager/node_add">Connect Site</a> and have it ask to join from its own Management Node page.</p>';

// Cloud-instance fields
echo '<div id="cloud_fields">';
if ($has_cloud_accounts) {
	$formwriter->dropinput('cloud_account', 'Cloud Account', [
		'options'      => $cloud_account_options,
		'empty_option' => false,
		'helptext'     => 'The instance is created in — and billed to — this account. A connected account\'s Linode grant expires after two hours: re-connect shortly before submitting if the connection is old.',
	]);
} else {
	echo '<div class="alert alert-info mb-3">No cloud account is available. Add one on the Hosting tab of '
		. '<a href="/admin/server_manager/provisioning_setup?tab=hosting" class="alert-link">Provisioning Setup</a>, then return here.</div>';
}
foreach ($cloud_targets['unusable'] as $why) {
	echo '<p class="small text-muted">Not offered: ' . htmlspecialchars($why) . '</p>';
}
if (CustomerCloudProvision::data_root_encryption_offered()) {
	echo '<p class="small text-muted">A server in one of our accounts is born with its data root encrypted by us, and the provider\'s own '
		. 'disk encryption off, so it has one layer. A server in a customer\'s account is born unencrypted.</p>';
}
$formwriter->textinput('cloud_region', 'Region', [
	'placeholder' => 'e.g., us-east',
]);
$formwriter->textinput('cloud_instance_type', 'Instance Type', [
	'placeholder' => 'e.g., g6-nanode-1',
	'helptext'    => 'g6-nanode-1 (1 GB) is the choice; g6-standard-1 = 2 GB, g6-standard-2 = 4 GB exist for a site that has outgrown it.',
]);
echo '</div>';

// Site-defining fields — hidden for a bare instance (no site is installed)
echo '<div id="site_fields">';
$formwriter->textinput('sitename', 'Site Name', [
	'required'    => true,
	'placeholder' => 'e.g., mysite',
	'helptext'    => 'Becomes the DB name and /var/www/html/SITENAME/. Lowercase letters, numbers, underscores.',
]);
$formwriter->radioinput('docker_mode', 'Deployment Mode', [
	'required' => true,
	'options'  => [
		'docker'     => 'Docker — each site in its own container',
		'bare-metal' => 'Bare-metal — Apache + PostgreSQL + PHP directly on host',
	],
]);
echo '</div>';

$formwriter->radioinput('install_mode', 'Install Type', [
	'required' => true,
	'options'  => [
		'fresh'       => 'Fresh install — empty Joinery site with default schema and admin user',
		'bare'        => 'Bare instance — no site install (infrastructure node, e.g. mail relay shard); cloud target only',
		'starter_host' => 'Starter host — a bare instance made a shared host for $4.99 Starter sites (Ubuntu 26.04, g6-standard-2 = 4 GB, holds 7); its host record is made when the install finishes, with provisioning off until you turn it on',
	],
	// The site-defining fields belong to a fresh install only.
	'visibility_rules' => [
		'fresh'   => ['show' => ['site_fields']],
		'default' => ['hide' => ['site_fields']],
	],
]);

$formwriter->textinput('domain', 'Domain', [
	'required'    => true,
	'placeholder' => 'e.g., orgs.getjoinery.com',
	'helptext'    => 'Domain only — no http:// or https://. The new site\'s own domain. A certificate is issued during the install when DNS already points here, otherwise on its own once it does.',
	'pattern'     => '^(?!https?://).+',
]);

$keep_root_help = 'Off by default: the new server is reached through its agent and root cannot log in over SSH.';
if (BreakGlassRootAccess::beta_on()) {
	$holder = BreakGlassRootAccess::holder_id();
	$unfit = BreakGlassRootAccess::holder_unfit_reason($holder);
	$keep_root_help = $unfit === null
		? 'Off by default: the new server is reached through its agent. During the beta, a fresh install with no keys here'
			. ' keeps one emergency root password for the provider\'s console, sealed to ' . BreakGlassRootAccess::holder_name($holder)
			. ', until the site\'s owner turns it off or the holder retires it.'
		: $keep_root_help . ' During the beta a fresh install would keep an emergency root password, but '
			. $unfit . ', so it is retired when the install finishes.';
}
$formwriter->checkboxinput('keep_root_login', 'Keep root SSH login (not recommended)', [
	'helptext' => $keep_root_help,
]);
$formwriter->textbox('root_ssh_keys', 'Public keys for root', [
	'rows'     => 3,
	'helptext' => 'One per line. Used only when "Keep root SSH login" is ticked.',
]);

echo '<p class="text-muted">To put an existing site on a new server, use <strong>Copy</strong> on that site\'s node page.</p>';

$formwriter->submitbutton('btn_submit', 'Install');

$formwriter->end_form();

echo '<a href="/admin/server_manager" class="btn btn-link">Cancel</a>';

$page->end_box();
?>
<?php $page->admin_footer(); ?>
