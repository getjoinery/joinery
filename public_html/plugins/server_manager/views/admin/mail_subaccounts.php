<?php
/** @joinery-admin class=config */
/**
 * Server Manager - Mail Subaccounts
 * URL: /admin/server_manager/mail_subaccounts
 *
 * Every subaccount at the mail provider beside the record here that owns it,
 * with a Close for a test's leftover.
 *
 * @version 1.1 - this site's own mail is named, and one not known here says what it sends for
 * @version 1.0
 */
require_once(PathHelper::getIncludePath('includes/AdminPage.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/logic/admin_mail_subaccounts_logic.php'));

// Only a management node that sells hosting has anything here (SmHosting).
if (!SmHosting::enabled()) {
	SmHosting::render_off_page(SessionControl::get_instance(), 'Mail Subaccounts');
	return;
}

$page_vars = process_logic(admin_mail_subaccounts_logic(array_merge($_GET, $_POST, $params ?? [])));
extract($page_vars);

$page = new AdminPage();
$page->admin_header(array(
	'menu-id'        => 'server-manager',
	'page_title'     => 'Mail Subaccounts',
	'readable_title' => 'Mail Subaccounts',
	'breadcrumbs'    => array(
		'Server Manager'   => '/admin/server_manager',
		'Mail Subaccounts' => '',
	),
	'session'        => $session,
));

$page->begin_box(array());
?>

<p>Every subaccount SMTP2GO holds for this site's account, read from SMTP2GO just now, beside the site here that
uses it. SMTP2GO cannot delete a subaccount, only close it, so a closed one stays in this list; ask their support to
remove them. A test's subaccount is named <code>test-</code> in front.</p>
<p>A <strong>leftover</strong> is open, and the site here that used it is gone, or a test made it and no site here uses
it. One named <code>test-</code> can be closed here, any other at SMTP2GO.</p>
<p>One <strong>not known here</strong> is open and has no site here, but it may be in use: another management node that
shares this SMTP2GO account sends its own mail or its customers' mail through it. The domains it sends for are shown.
Do not close it at SMTP2GO before you know whose it is.</p>

<?php if ($problem !== ''): ?>
	<div class="alert alert-warning"><?php echo htmlspecialchars($problem); ?></div>
<?php elseif (count($rows) === 0): ?>
	<p class="text-muted">SMTP2GO lists no subaccount.</p>
<?php else: ?>
<p><?php echo count($rows); ?> subaccounts<?php echo $leftovers
	? ', <strong>' . (int)$leftovers . ' left over</strong>'
	: ', none left over'; ?><?php echo $unknown ? ', ' . (int)$unknown . ' not known here' : ''; ?>.</p>
<table class="table table-sm">
	<thead><tr><th>Name at SMTP2GO</th><th>State</th><th>Sent this month</th><th>Used by</th><th></th></tr></thead>
	<tbody>
	<?php foreach ($rows as $r): ?>
		<tr>
			<td><strong><?php echo htmlspecialchars($r['name']); ?></strong><br>
				<small class="text-muted"><?php echo htmlspecialchars($r['id']); ?></small></td>
			<td><?php echo $r['open'] ? 'Open' : '<span class="text-muted">Closed</span>'; ?>
				<?php if ($r['leftover']): ?><br><small class="text-warning">Leftover</small><?php endif; ?>
				<?php if ($r['unknown']): ?><br><small class="text-muted">Not known here</small><?php endif; ?></td>
			<td><?php echo (int)$r['used']; ?><?php echo $r['limit'] ? ' of ' . (int)$r['limit'] : ''; ?></td>
			<td><?php if ($r['record'] === ''): ?>
					<span class="text-muted">No site here<?php if ($r['unknown']): ?><br><small><?php
						echo $r['sends_for'] === null ? 'SMTP2GO did not say what it sends for'
							: ($r['sends_for'] ? 'Sends for ' . htmlspecialchars(implode(', ', $r['sends_for'])) : 'Has no sending domain'); ?></small><?php endif; ?></span>
				<?php elseif ($r['record_url'] !== ''): ?>
					<a href="<?php echo htmlspecialchars($r['record_url']); ?>"><?php echo htmlspecialchars($r['record']); ?></a>
				<?php else: ?>
					<?php echo htmlspecialchars($r['record']); ?>
				<?php endif; ?></td>
			<td><?php if ($r['closable']): ?>
				<?php echo AdminPage::action_button('Close', $page_url, array(
					'hidden'  => array('action' => 'close', 'subaccount_id' => $r['id']),
					'confirm' => 'Close ' . $r['name'] . ' at SMTP2GO? It stops sending now.')); ?>
			<?php endif; ?></td>
		</tr>
	<?php endforeach; ?>
	</tbody>
</table>
<?php endif; ?>

<?php
$page->end_box();
$page->admin_footer();
?>
