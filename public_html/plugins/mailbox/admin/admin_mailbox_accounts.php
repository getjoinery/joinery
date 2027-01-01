<?php
/** @joinery-admin class=config */
/**
 * Inbound Email - Accounts
 *
 * One consolidated tree of everything mail routing touches: each domain, the
 * mailboxes (aliases) under it, the forwarding destinations per mailbox, and
 * the IMAP feed bound to a mailbox (superadmin only). A domain is either
 * MX-hosted (mail pushed in) or an IMAP source (mail pulled in per mailbox) —
 * same nesting either way, so a polled Gmail is just the domain "gmail.com"
 * flagged as an IMAP source with its accounts as mailboxes beneath it.
 *
 * The page is an overview + entry point: + Domain / + Mailbox / + IMAP feed and
 * every Edit jump to the existing per-object editors with context pre-filled.
 * It is the plugin's landing tab; mail is read in the member reader, which the
 * page links at its top and on each mailbox that keeps its mail (Read).
 * DNS/host diagnostics live on the Setup tab.
 *
 * @version 1.14 - Read also on a mailbox that only forwards and holds mail it could not forward
 * @version 1.13 - Read mail link, and Read on each mailbox that keeps its mail (opens the member reader)
 * @version 1.12 - a feed's skipped messages (Retry) and paused folders (Resume)
 * @version 1.11 - the level badges carry the domain's add-ons in force
 * @version 1.10 - the To/Cc catch-up card is retired with the backfill
 * @version 1.9 - the To/Cc catch-up card (specs/mailbox_to_cc_lists.md § 6): one
 *   call, TEMPORARY, removed with the backfill
 * @version 1.8 - + IMAP feed routes into the connect wizard (rule 1)
 * @version 1.7
 * @changelog 1.7 - each mailbox shows its OWN protection level; a provider domain
 *   shows none, because it is not an identity this deployment holds
 * @version 1.6
 * @changelog 1.6 - An OAuth feed whose provider has no app credentials offers the
 *   setup step instead of a Connect button that cannot start.
 */

require_once(PathHelper::getIncludePath('includes/AdminPage.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/admin_tabs.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_aliases_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_imap_accounts_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/logic/admin_mailbox_accounts_logic.php'));

$page_vars = process_logic(admin_mailbox_accounts_logic(array_merge($_GET, $_POST, $params ?? [])));
extract($page_vars);

$page = new AdminPage();
$page->admin_header(array(
	'menu-id' => 'mailbox-reader',
	'breadcrumbs' => array(
		'Inbound Email' => '/plugins/mailbox/admin/admin_mailbox_accounts',
		'Accounts' => '',
	),
	'session' => $session,
));

echo AdminPage::tab_menu(mailbox_admin_tabs(), 'Accounts');

// Flash messages render in the AdminPage header (admin pages must not
// fetch or render session messages themselves).

// How mail reaches this server is a deployment fact, not a question every page
// has to have answered first: an undecided deployment receives directly and
// works. The choice lives in the Server tab's Relay section
// (specs/mailbox_relay_surface_simplification.md).
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/receive_mode.php'));

$domain_base  = '/plugins/mailbox/admin/admin_mailbox_domains';
$alias_base   = '/plugins/mailbox/admin/admin_mailbox_alias';
$alias_action = '/plugins/mailbox/admin/admin_mailbox';
$imap_edit    = '/plugins/mailbox/admin/admin_mailbox_imap_edit';
$imap_action  = '/plugins/mailbox/admin/admin_mailbox_imap';
$connect_wizard = '/plugins/mailbox/admin/admin_mailbox_connect';

// Delivery-mode label for a mailbox row.
$mode_label = function ($alias) {
	$mode = $alias->get('iea_delivery_mode') ?: InboundEmailAlias::MODE_FORWARD;
	$dests = $alias->get_destinations_array();
	$dest_str = $dests ? htmlspecialchars(implode(', ', $dests)) : '<em>no destinations</em>';
	if ($mode === InboundEmailAlias::MODE_STORE) {
		return '<span class="iea-tag iea-tag-store">Mailbox</span>';
	}
	if ($mode === InboundEmailAlias::MODE_FORWARD_AND_STORE) {
		return '<span class="iea-tag iea-tag-store">Mailbox</span> '
			. '<span class="iea-tag iea-tag-fwd">Forward</span> &rarr; ' . $dest_str;
	}
	return '<span class="iea-tag iea-tag-fwd">Forward</span> &rarr; ' . $dest_str;
};

// Connect/Reconnect affordance for an OAuth feed: "Connect" when never connected,
// "Reconnect" only when the stored token is known-broken, and nothing at all when
// the connection is healthy.
//
// Connecting sends the operator to Google/Microsoft to approve this deployment's
// own registered app. Until those app credentials exist, consent cannot start at
// all — so the button becomes the step that is actually missing rather than one
// that can only come back with an error.
$connect_button = function ($imap) use ($imap_action, $oauth_providers) {
	if (!$imap || !$imap->isOAuth()) { return; }
	$provider_key = $imap->getOAuthProviderKey();
	$provider = $oauth_providers[$provider_key] ?? null;
	if ($provider && !$provider['configured']) {
		echo '<a class="btn btn-sm btn-warning"'
			. ' href="/admin/admin_oauth_providers?return='
			. htmlspecialchars(urlencode('/plugins/mailbox/admin/admin_mailbox_accounts'))
			. '#oauth-' . htmlspecialchars(urlencode($provider_key)) . '"'
			. ' title="' . htmlspecialchars($provider['label']) . ' has to know about this site before it will '
			. 'let anyone sign in to it. That is a one-time setup, done here.">Set up '
			. htmlspecialchars($provider['label']) . ' access</a>';
		return;
	}
	if (!$imap->hasOAuthToken()) {
		$label = 'Connect';
	} elseif ($imap->needsReauth()) {
		$label = 'Reconnect';
	} else {
		return;
	}
	echo PublicPageBase::action_button($label, $imap_action, array(
		'hidden' => array('action' => 'connect', 'iia_inbound_imap_account_id' => $imap->key),
		'class' => 'btn btn-sm btn-warning',
	));
};
?>

<div class="iea-acct">
<?php // This section sets mail up; reading it is the member reader. One plain way there. ?>
<p class="iea-read-mail"><a href="/profile/mailbox/mailbox">Read mail &rarr;</a></p>
<?php if (empty($tree)): ?>
	<div class="alert alert-info">No domains yet. Add one to start receiving mail &mdash; a domain you host (MX),
		or an IMAP source like <code>gmail.com</code> to pull mail from an existing mailbox.</div>
<?php else: ?>
	<?php foreach ($tree as $node):
		$domain = $node['domain'];
		$is_imap_src = (bool)$domain->get('ied_is_imap_source');
		$enabled = (bool)$domain->get('ied_is_enabled');
	?>
	<div class="iea-domain">
		<div class="iea-domain-head">
			<span class="iea-domain-name"><?php echo htmlspecialchars($domain->get('ied_domain')); ?></span>
			<?php if ($is_imap_src): ?>
				<span class="iea-badge iea-badge-imapsrc" title="Mail is pulled in by IMAP poll; no MX needed">IMAP source</span>
			<?php else: ?>
				<span class="iea-badge <?php echo $enabled ? 'iea-badge-on' : 'iea-badge-off'; ?>">
					<?php echo $enabled ? 'Enabled' : 'Disabled'; ?></span>
			<?php endif; ?>
			<?php
			// Protection level (specs/mailbox_protection_ceremony.md): a hosted
			// domain shows its level, and the badge IS the path to raising it —
			// click through to the domain editor's ceremony. A provider domain like
			// gmail.com carries none: it is somebody else's domain, and protection
			// there belongs to each mailbox under it (specs/mailbox_connect_flow.md
			// § D), which is where those badges are.
			if (!$is_imap_src) {
				$level = $domain->security_level();
				// "Private+" when an add-on is on; hover names them.
				$addon_labels = $domain->addon_labels();
				$addon_title = ProtectionLevelPicker::chipTitle($addon_labels);
				echo ' <a class="iea-badge iea-badge-level iea-badge-level-' . htmlspecialchars($level)
					. '" href="' . $domain_base . '?ied_inbound_email_domain_id=' . (int)$domain->key . '"'
					. ' title="' . htmlspecialchars('Mail protection level — click to change' . ($addon_title !== '' ? '. ' . $addon_title : '')) . '">'
					. htmlspecialchars(ucfirst($level) . ($addon_labels ? '+' : '')) . '</a>';
			}
			?>
			<span class="iea-spacer"></span>
			<a class="btn btn-sm btn-outline-secondary"
			   href="<?php echo $domain_base . '?ied_inbound_email_domain_id=' . $domain->key; ?>">Edit domain</a>
			<?php
			// A pulled-in mailbox is CREATED by the connect wizard and nowhere else
			// (specs/mailbox_connect_flow.md § A) — it asks in the order the answers
			// exist, and it is the only path that can create one. A hosted domain
			// just needs the alias.
			$add_mailbox_url = $is_imap_src
				? ($connect_wizard . '?provider='
					. rawurlencode(InboundImapAccount::providerForEmailDomain($domain->get('ied_domain')) ?: 'imap_generic'))
				: ($alias_base . '?domain_id=' . $domain->key);
			?>
			<a class="btn btn-sm btn-outline-primary"
			   href="<?php echo $add_mailbox_url; ?>">+ Mailbox</a>
			<?php
			echo PublicPageBase::action_button('Delete', $domain_base, array(
				'hidden' => array('action' => 'delete', 'ied_inbound_email_domain_id' => $domain->key),
				'model' => $domain,
				'verb' => 'soft_delete',
				'confirm' => 'Delete this domain and all its mailboxes?',
				'class' => 'btn btn-sm btn-outline-danger',
			));
			?>
		</div>

		<?php if (empty($node['mailboxes'])): ?>
			<div class="iea-empty-mb">No mailboxes under this domain yet.</div>
		<?php else: ?>
		<ul class="iea-mailboxes">
			<?php foreach ($node['mailboxes'] as $mb):
				$alias = $mb['alias'];
				$imap = $mb['imap'];
			?>
			<li class="iea-mailbox">
				<div class="iea-mb-main">
					<div class="iea-mb-addr"><?php echo htmlspecialchars($alias->get_full_address()); ?>
						<?php if (!$alias->get('iea_is_enabled')): ?>
							<span class="iea-badge iea-badge-off">disabled</span>
						<?php endif; ?>
						<?php // A hint, not a verdict: it says go and look, and the Setup
						      // tab is what actually checks. See specs/mailbox_setup_verdicts.md.
						      $hint = $setup_hints[(int)$alias->key] ?? null;
						      if ($hint): ?>
							<a class="iea-badge iea-badge-warn"
							   href="<?php echo htmlspecialchars($hint['url']); ?>"
							   title="<?php echo htmlspecialchars($hint['title']); ?>"><?php echo htmlspecialchars($hint['text']); ?></a>
						<?php endif; ?>
						<?php
						// A pulled-in mailbox owns its level and links to its own editor;
						// a hosted mailbox inherits the domain's and links there
						// (specs/mailbox_connect_flow.md § D).
						$mb_level = $alias->security_level();
						$mb_level_url = $is_imap_src
							? ($imap_edit . '?domain_id=' . (int)$domain->key . '&alias_id=' . (int)$alias->key)
							: ($domain_base . '?ied_inbound_email_domain_id=' . (int)$domain->key);
						$mb_level_title = $is_imap_src
							? 'Mail protection level — set on this mailbox'
							: 'Mail protection level — set on the domain';
						if ($mb_level !== InboundEmailDomain::LEVEL_STANDARD):
							$mb_addons = $is_imap_src ? array() : $domain->addon_labels();
							$mb_addon_title = ProtectionLevelPicker::chipTitle($mb_addons); ?>
							<a class="iea-badge iea-badge-level iea-badge-level-<?php echo htmlspecialchars($mb_level); ?>"
							   href="<?php echo $mb_level_url; ?>"
							   title="<?php echo htmlspecialchars($mb_level_title . ($mb_addon_title !== '' ? '. ' . $mb_addon_title : '')); ?>"><?php echo htmlspecialchars(ucfirst($mb_level) . ($mb_addons ? '+' : '')); ?></a>
						<?php endif; ?>
					</div>
					<div class="iea-mb-route"><?php echo $mode_label($alias); ?></div>
					<?php if ($can_imap && $imap):
						$plabel = $presets[$imap->get('iia_provider_key')]['label'] ?? $imap->get('iia_provider_key');
						$conn_badge = '';
						if ($imap->isOAuth()) {
							$conn_badge = $imap->hasOAuthToken()
								? ' <span class="iea-badge iea-badge-conn">Connected</span>'
								: ' <span class="iea-badge iea-badge-noconn">Not connected</span>';
						}
					?>
						<div class="iea-mb-imap">
							&#8623; IMAP feed: <strong><?php echo htmlspecialchars($plabel); ?></strong><?php echo $conn_badge; ?>
							<?php if (!empty($fetch_task_warning)): ?>
								<a class="iea-badge iea-badge-warn" href="/admin/admin_scheduled_tasks"
								   title="<?php echo htmlspecialchars($fetch_task_warning); ?>">&#9888; Auto-fetch</a>
							<?php endif; ?>
							<?php if ($imap->get('iia_last_status')): ?>
								<span class="iem-imap-status">&middot; <?php echo htmlspecialchars($imap->get('iia_last_status')); ?></span>
							<?php endif; ?>
						</div>
						<?php
						// What the feed has had to set aside: messages that failed to
						// import too many times, and folders paused because the server
						// keeps resetting their message numbers
						// (specs/implemented/imap_client_hardening.md F3, F9). Each with its way back.
						$skipped_count = InboundImapIngestFailure::skippedCountForAccount(intval($imap->key));
						$paused_folders = new MultiInboundImapFolder(array('account_id' => intval($imap->key), 'paused' => true));
						if ($skipped_count > 0): ?>
							<div class="iea-mb-imap iea-mb-imap-attention">
								&#9888; <?php echo $skipped_count; ?> message<?php echo $skipped_count === 1 ? '' : 's'; ?>
								could not be imported after <?php echo InboundImapIngestFailure::MAX_ATTEMPTS; ?> tries and
								<?php echo $skipped_count === 1 ? 'was' : 'were'; ?> skipped.
								<?php echo PublicPageBase::action_button('Retry', $imap_action, array(
									'hidden' => array('action' => 'retry_skipped', 'iia_inbound_imap_account_id' => $imap->key),
									'class' => 'btn btn-sm btn-outline-secondary',
								)); ?>
							</div>
						<?php endif;
						foreach ($paused_folders as $paused): ?>
							<div class="iea-mb-imap iea-mb-imap-attention">
								&#9888; Folder <strong><?php echo htmlspecialchars((string)$paused->get('iif_name')); ?></strong>
								is paused: the server reset its message numbers <?php echo intval($paused->get('iif_uidvalidity_changes')); ?>
								times in a day, so reading it would re-import it over and over.
								<?php echo PublicPageBase::action_button('Resume', $imap_action, array(
									'hidden' => array('action' => 'resume_folder', 'iia_inbound_imap_account_id' => $imap->key,
										'iif_inbound_imap_folder_id' => $paused->key),
									'class' => 'btn btn-sm btn-outline-secondary',
								)); ?>
							</div>
						<?php endforeach; ?>
					<?php endif; ?>
				</div>

				<div class="iea-mb-actions">
					<?php // A mailbox that keeps its mail opens in the reader; a forward-only one when it holds any.
					if (($alias->get('iea_delivery_mode') ?: InboundEmailAlias::MODE_FORWARD) !== InboundEmailAlias::MODE_FORWARD
							|| isset($holds_mail[intval($alias->key)])): ?>
						<a class="btn btn-sm btn-outline-primary"
						   href="/profile/mailbox/mailbox?mailbox=<?php echo intval($alias->key); ?>">Read</a>
					<?php endif; ?>
					<?php if ($is_imap_src): ?>
						<?php // IMAP-source mailbox: one Edit manages the mailbox AND its feed
						      // (and creates the feed if this mailbox doesn't have one yet).
						if ($can_imap): ?>
							<a class="btn btn-sm btn-outline-secondary"
							   href="<?php echo $imap_edit . '?domain_id=' . $domain->key . '&alias_id=' . $alias->key; ?>">Edit</a>
							<?php if ($imap):
								$connect_button($imap);
								echo PublicPageBase::action_button('Test', $imap_action, array(
									'hidden' => array('action' => 'test', 'iia_inbound_imap_account_id' => $imap->key),
									'class' => 'btn btn-sm btn-outline-secondary',
								));
								echo PublicPageBase::action_button('Fetch now', $imap_action, array(
									'hidden' => array('action' => 'poll_now', 'iia_inbound_imap_account_id' => $imap->key),
									'class' => 'btn btn-sm btn-outline-secondary',
								));
							endif; ?>
						<?php endif; ?>
					<?php else: ?>
						<a class="btn btn-sm btn-outline-secondary"
						   href="<?php echo $alias_base . '?iea_inbound_email_alias_id=' . $alias->key; ?>">Edit</a>

						<?php if ($can_imap): ?>
							<?php if ($imap): ?>
								<a class="btn btn-sm btn-outline-secondary"
								   href="<?php echo $imap_edit . '?iia_inbound_imap_account_id=' . $imap->key; ?>">Edit feed</a>
								<?php
								$connect_button($imap);
								echo PublicPageBase::action_button('Test', $imap_action, array(
									'hidden' => array('action' => 'test', 'iia_inbound_imap_account_id' => $imap->key),
									'class' => 'btn btn-sm btn-outline-secondary',
								));
								echo PublicPageBase::action_button('Fetch now', $imap_action, array(
									'hidden' => array('action' => 'poll_now', 'iia_inbound_imap_account_id' => $imap->key),
									'class' => 'btn btn-sm btn-outline-secondary',
								));
								echo PublicPageBase::action_button('Remove feed', $imap_action, array(
									'hidden' => array('action' => 'delete', 'iia_inbound_imap_account_id' => $imap->key),
									'model' => $imap,
									'verb' => 'soft_delete',
									'confirm' => 'Remove this IMAP feed? Already-ingested mail is kept.',
									'class' => 'btn btn-sm btn-outline-danger',
								));
								?>
							<?php else: ?>
								<?php // Creation goes through the wizard, here as everywhere
								      // (specs/mailbox_connect_flow.md rule 1): it asks which
								      // provider the mail is pulled FROM — the one fact this
								      // hosted mailbox cannot tell us — and its provisioner
								      // reuses this domain and mailbox, adding only the feed. ?>
								<a class="btn btn-sm btn-outline-primary"
								   href="<?php echo $connect_wizard; ?>">+ IMAP feed</a>
							<?php endif; ?>
						<?php endif; ?>
					<?php endif; ?>

					<?php // The other way in: a feed pulls from a live account, an import reads a dead export. ?>
					<a class="btn btn-sm btn-outline-secondary"
					   href="/plugins/mailbox/admin/admin_mailbox_import?alias_id=<?php echo intval($alias->key); ?>">Import archive</a>

					<?php
					echo PublicPageBase::action_button('Delete', $alias_action, array(
						'hidden' => array('action' => 'delete', 'iea_inbound_email_alias_id' => $alias->key),
						'model' => $alias,
						'verb' => 'soft_delete',
						'confirm' => 'Delete this mailbox? Stored mail for it is removed from the reader.',
						'class' => 'btn btn-sm btn-outline-danger',
					));
					?>
				</div>
			</li>
			<?php endforeach; ?>
		</ul>
		<?php endif; ?>

		<?php if (!empty($node['deleted_mailboxes'])): ?>
		<details class="iea-trash">
			<summary>Deleted mailboxes (<?php echo count($node['deleted_mailboxes']); ?>)</summary>
			<ul class="iea-mailboxes">
				<?php foreach ($node['deleted_mailboxes'] as $dmb): ?>
				<li class="iea-mailbox">
					<div class="iea-mb-main">
						<div class="iea-mb-addr"><?php echo htmlspecialchars($dmb->get_full_address()); ?>
							<span class="iea-badge iea-badge-off">deleted</span></div>
					</div>
					<div class="iea-mb-actions">
						<?php
						echo PublicPageBase::action_button('Restore', $alias_action, array(
							'hidden' => array('action' => 'undelete', 'iea_inbound_email_alias_id' => $dmb->key),
							'model' => $dmb,
							'verb' => 'soft_delete',
							'confirm' => 'Restore this mailbox? Its stored mail comes back in the reader.',
							'class' => 'btn btn-sm btn-outline-success',
						));
						echo PublicPageBase::action_button('Permanent delete', $alias_action, array(
							'hidden' => array('action' => 'permanent_delete', 'iea_inbound_email_alias_id' => $dmb->key),
							'model' => $dmb,
							'verb' => 'permanent_delete',
							'confirm' => 'PERMANENTLY delete this mailbox and its stored mail? This cannot be undone.',
							'confirm_typed' => 'delete ' . $dmb->get_full_address(),
							'class' => 'btn btn-sm btn-outline-danger',
						));
						?>
					</div>
				</li>
				<?php endforeach; ?>
			</ul>
		</details>
		<?php endif; ?>
	</div>
	<?php endforeach; ?>
<?php endif; ?>

	<div class="iea-page-actions">
		<a class="btn btn-primary" href="<?php echo $connect_wizard; ?>">+ Connect a mailbox</a>
		<a class="btn btn-outline-primary" href="<?php echo $domain_base . '?action=add'; ?>">+ Add Domain</a>
	</div>

<?php if (!empty($deleted_domains)): ?>
	<details class="iea-trash">
		<summary>Deleted domains (<?php echo count($deleted_domains); ?>)</summary>
		<ul class="iea-mailboxes">
			<?php foreach ($deleted_domains as $d): ?>
			<li class="iea-mailbox">
				<div class="iea-mb-main">
					<div class="iea-mb-addr"><?php echo htmlspecialchars($d->get('ied_domain')); ?>
						<span class="iea-badge iea-badge-off">deleted</span></div>
				</div>
				<div class="iea-mb-actions">
					<?php
					echo PublicPageBase::action_button('Restore', $domain_base, array(
						'hidden' => array('action' => 'undelete', 'ied_inbound_email_domain_id' => $d->key),
						'model' => $d,
						'verb' => 'soft_delete',
						'confirm' => 'Restore this domain and its aliases?',
						'class' => 'btn btn-sm btn-outline-success',
					));
					echo PublicPageBase::action_button('Permanent delete', $domain_base, array(
						'hidden' => array('action' => 'permanent_delete', 'ied_inbound_email_domain_id' => $d->key),
						'model' => $d,
						'verb' => 'permanent_delete',
						'confirm' => 'PERMANENTLY delete this domain and all its mailboxes? This cannot be undone.',
						'confirm_typed' => 'delete ' . $d->get('ied_domain'),
						'class' => 'btn btn-sm btn-outline-danger',
					));
					?>
				</div>
			</li>
			<?php endforeach; ?>
		</ul>
	</details>
<?php endif; ?>
</div>
<?php
$page->admin_footer();
?>
