<?php
/** @joinery-admin class=personal */
/**
 * Inbound Email - Aliases List
 *
 * @version 1.3 - text cells go to the row helper unescaped, HTML cells as Markup
 * @version 1.2 - Download: a superadmin's link to the mailbox download page
 * @version 1.1
 */

require_once(PathHelper::getIncludePath('includes/AdminPage.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/admin_tabs.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_aliases_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_domains_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/logic/admin_mailbox_logic.php'));

$page_vars = process_logic(admin_mailbox_logic(array_merge($_GET, $_POST, $params ?? [])));
extract($page_vars);

$numperpage = 30;
$offset = LibraryFunctions::fetch_variable('offset', 0, 0, '');
$sort = LibraryFunctions::fetch_variable('sort', 'iea_inbound_email_alias_id', 0, '');
$sdirection = LibraryFunctions::fetch_variable('sdirection', 'DESC', 0, '');
$filter_domain = LibraryFunctions::fetch_variable('domain_id', '', 0, '');

$page = new AdminPage();
$page->admin_header(
	array(
		'menu-id' => 'mailbox-reader',
		'breadcrumbs' => array(
			'Inbound Email' => '',
		),
		'session' => $session,
	)
);

echo AdminPage::tab_menu(mailbox_admin_tabs(), 'Accounts');

// Flash messages render in the AdminPage header (admin pages must not
// fetch or render session messages themselves).

// Build search criteria
$search_criteria = array('deleted' => false);
if ($filter_domain) {
	$search_criteria['domain_id'] = $filter_domain;
}

$aliases = new MultiInboundEmailAlias(
	$search_criteria,
	array($sort => $sdirection),
	$numperpage,
	$offset
);
$numrecords = $aliases->count_all();
$aliases->load();

// Preload domains for display
$domain_cache = array();
foreach ($domains as $d) {
	$domain_cache[$d->key] = $d->get('ied_domain');
}

$headers = array('Alias', 'Mode', 'Destinations', 'Description', 'Enabled', 'Forwards', 'Last Forward', 'Actions');
$altlinks = array('New Alias' => '/plugins/mailbox/admin/admin_mailbox_alias');
$pager = new Pager(array('numrecords' => $numrecords, 'numperpage' => $numperpage));
$table_options = array(
	'altlinks' => $altlinks,
	'title' => 'Forwarding Aliases',
);
$page->tableheader($headers, $table_options, $pager);

foreach ($aliases as $alias) {
	$domain_name = $domain_cache[$alias->get('iea_ied_inbound_email_domain_id')] ?? '?';
	$full_address = $alias->get('iea_alias') . '@' . $domain_name;

	$mode = $alias->get('iea_delivery_mode') ?: 'forward';
	$mode_label = $mode;
	$mode_class = 'bg-secondary';
	if ($mode === 'forward') { $mode_label = 'Forward'; $mode_class = 'bg-primary'; }
	elseif ($mode === 'store') { $mode_label = 'Store'; $mode_class = 'bg-info text-dark'; }
	elseif ($mode === 'forward_and_store') { $mode_label = 'Forward + Store'; $mode_class = 'bg-success'; }

	$rowvalues = array();
	array_push($rowvalues, Markup::format('<a href="/plugins/mailbox/admin/admin_mailbox_alias?iea_inbound_email_alias_id=%d">%s</a>', $alias->key, $full_address));
	array_push($rowvalues, Markup::format('<span class="badge %s">%s</span>', $mode_class, $mode_label));
	array_push($rowvalues, $alias->get('iea_destinations') ?: '-');
	array_push($rowvalues, $alias->get('iea_description'));
	array_push($rowvalues, $alias->get('iea_is_enabled') ? Markup::of('<span class="badge bg-success">Yes</span>') : Markup::of('<span class="badge bg-secondary">No</span>'));
	array_push($rowvalues, intval($alias->get('iea_forward_count')));

	$last_forward = $alias->get('iea_last_forward_time');
	array_push($rowvalues, $last_forward ? LibraryFunctions::convert_time($last_forward, 'UTC', $session->get_timezone(), 'M j, Y g:i A') : '-');

	$actions = Markup::format('<form method="post" class="iem-inline-form">'
		. '<input type="hidden" name="action" value="toggle_enabled">'
		. '<input type="hidden" name="iea_inbound_email_alias_id" value="%d">'
		. '<button type="submit" class="btn btn-sm btn-outline-secondary">%s</button>'
		. '</form> '
		. '<form method="post" class="iem-inline-form" data-jy-confirm="Delete this alias?">'
		. '<input type="hidden" name="action" value="delete">'
		. '<input type="hidden" name="iea_inbound_email_alias_id" value="%d">'
		. '<button type="submit" class="btn btn-sm btn-outline-danger">Delete</button>'
		. '</form>', $alias->key, $alias->get('iea_is_enabled') ? 'Disable' : 'Enable', $alias->key);
	// A superadmin reads every mailbox, so can download any it may read (the
	// export page and its API decide what that is: a protected mailbox only
	// by its owner).
	if (Access::permits(10, $session)) {
		$actions = Markup::format('%s <a class="btn btn-sm btn-outline-secondary" href="/profile/mailbox/export?mailbox=%d">Download</a>', $actions, intval($alias->key));
	}
	array_push($rowvalues, $actions);

	$page->disprow($rowvalues);
}

$page->endtable($pager);
$page->admin_footer();
?>
