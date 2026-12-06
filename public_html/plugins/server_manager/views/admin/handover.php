<?php
/** @joinery-admin level=10 */
/**
 * Server Manager - Handover
 * URL: /admin/server_manager/handover
 *
 * Handing machines between management nodes (specs/management_handover.md).
 * Two halves, since one management node may be either side:
 *   Receive  make a handover code; the machines arriving, and anything still owed
 *   Give     paste a code from the other side; check every node; hand them over
 * The buttons call the handover_operator API action (assets/js/handover.js).
 *
 * @version 1.0
 */
require_once(PathHelper::getIncludePath('includes/AdminPage.php'));

$session = SessionControl::get_instance();
$tz = $session->get_timezone();
$when = function ($utc) use ($tz) {
	$utc = trim((string)$utc);
	return $utc === '' ? '' : LibraryFunctions::convert_time($utc, 'UTC', $tz, 'M j, H:i');
};
$node_link = function ($id, $label) {
	return (int)$id > 0
		? '<a href="/admin/server_manager/node_detail?mgn_managed_node_id=' . (int)$id . '">' . htmlspecialchars($label) . '</a>'
		: htmlspecialchars($label);
};

$codes = ManagementHandover::codes();
$arriving = new MultiNodeHandover(array('direction' => NodeHandover::IN), array('nho_node_handover_id' => 'DESC'), 100);
$leaving = new MultiNodeHandover(array('direction' => NodeHandover::OUT), array('nho_node_handover_id' => 'DESC'), 100);

$page = new AdminPage();
$page->admin_header(array(
	'menu-id'        => 'server-manager',
	'page_title'     => 'Handover',
	'readable_title' => 'Handover',
	'breadcrumbs'    => array('Server Manager' => '/admin/server_manager', 'Handover' => ''),
	'session'        => $session,
));
?>
<p id="handoverNotice" class="alert" role="status" aria-live="polite" hidden></p>

<?php $page->begin_box(array('title' => 'Hand machines to another management node')); ?>
<p>Moves machines this management node manages to another one, with their settings, backup folders and cloud server
record. Each machine's agent moves itself, and this management node vouches for its new key, so the other side
approves it without anyone comparing fingerprints. Afterwards the machine is disabled here and its history stays
readable here. Make a handover code on the other management node's Handover page and paste it below.</p>
<?php
$fw = $page->getFormWriter('handover_give', array('action' => '#'));
echo $fw->begin_form();
echo $fw->textinput('handover_code', 'Handover code', array('placeholder' => 'https://…|public_…|secret_…',
	'autocomplete' => 'off'));
echo $fw->end_form();
?>
<p><button type="button" class="btn btn-primary" id="handoverCheck">Check every node</button></p>
<div id="handoverChecked" hidden>
	<table class="table table-sm">
		<thead><tr><th></th><th>Node</th><th>Kind</th><th>On the other side</th><th>What stops it / what will be missing</th></tr></thead>
		<tbody id="handoverRows"></tbody>
	</table>
	<p><button type="button" class="btn btn-danger" id="handoverStart"
		data-confirm="Hand the ticked machines over? Each moves to the other management node and is disabled here once it has left.">Hand over the ticked machines</button></p>
</div>

<?php if (count($leaving)): ?>
<h3 class="h5">Leaving</h3>
<table class="table table-sm">
	<thead><tr><th>Node</th><th>To</th><th>State</th><th>Started</th><th></th></tr></thead>
	<tbody>
	<?php foreach ($leaving as $row): ?>
		<tr>
			<td><?php echo $node_link($row->get('nho_mgn_managed_node_id'), (string)$row->get('nho_slug')); ?></td>
			<td><?php echo htmlspecialchars((string)$row->get('nho_peer_url')); ?>
				<?php if ($row->get('nho_peer_node_id')): ?><br><small class="text-muted">node #<?php echo (int)$row->get('nho_peer_node_id'); ?> there</small><?php endif; ?></td>
			<td><?php echo htmlspecialchars((string)$row->get('nho_state')); ?>
				<?php if ($row->get('nho_message')): ?><br><small class="<?php echo $row->get('nho_state') === NodeHandover::STATE_FAILED ? 'text-danger' : 'text-muted'; ?>"><?php echo htmlspecialchars((string)$row->get('nho_message')); ?></small><?php endif; ?></td>
			<td><?php echo htmlspecialchars($when($row->get('nho_create_time'))); ?></td>
			<td><?php if ($row->is_open()): ?>
				<button type="button" class="btn btn-sm btn-outline-danger" data-handover-do="cancel" data-row="<?php echo (int)$row->key; ?>"
					data-confirm="Stop handing this machine over? The receiver is told and refuses its join; the machine stays here. One that already joined there is not taken back.">Cancel</button>
			<?php endif; ?></td>
		</tr>
	<?php endforeach; ?>
	</tbody>
</table>
<?php endif; ?>
<?php $page->end_box(); ?>

<?php $page->begin_box(array('title' => 'Receive machines from another management node')); ?>
<p>A handover code lets one other management node send machines here for <?php echo ManagementHandover::CODE_HOURS; ?> hours.
It reaches only the handover steps, and stays good while a machine it sent is still arriving. Give it to that management node's administrator, who pastes it on their
Handover page. A machine whose name matches a row here that has no agent (hidden, or watched only from outside) comes
back into that row, with its history.</p>
<p><button type="button" class="btn btn-primary" data-handover-do="issue_code">Make a handover code</button></p>
<p id="handoverCode" hidden><code id="handoverCodeText"></code>
	<button type="button" class="btn btn-sm btn-outline-secondary" id="handoverCopy">Copy</button></p>
<?php if ($codes): ?>
<table class="table table-sm">
	<thead><tr><th>Code</th><th>Made</th><th>Ends</th><th>Last used</th><th></th></tr></thead>
	<tbody>
	<?php foreach ($codes as $key): ?>
		<tr>
			<td><code><?php echo htmlspecialchars((string)$key->get('apk_public_key')); ?></code></td>
			<td><?php echo htmlspecialchars($when($key->get('apk_create_time'))); ?></td>
			<td><?php echo htmlspecialchars($when($key->get('apk_expires_time'))); ?></td>
			<td><?php echo htmlspecialchars($when($key->get('apk_last_used_time')) ?: 'never'); ?></td>
			<td><button type="button" class="btn btn-sm btn-outline-danger" data-handover-do="withdraw_code" data-key="<?php echo (int)$key->key; ?>"
				data-confirm="Withdraw this code? Nothing more can be sent with it, and machines it sent that have not joined yet stop arriving and stay where they are; the other management node starts them again with a new code.">Withdraw</button></td>
		</tr>
	<?php endforeach; ?>
	</tbody>
</table>
<?php endif; ?>

<?php if (count($arriving)): ?>
<h3 class="h5">Arriving</h3>
<table class="table table-sm">
	<thead><tr><th>Node</th><th>State</th><th>Still owed</th><th>Arrived</th><th></th></tr></thead>
	<tbody>
	<?php foreach ($arriving as $row):
		$owed = $row->get('nho_state') === NodeHandover::STATE_DONE ? ManagementHandover::owed($row) : array(); ?>
		<tr>
			<td><?php echo $node_link($row->get('nho_mgn_managed_node_id'), (string)$row->get('nho_slug')); ?>
				<?php if ($row->get('nho_reused')): ?><br><small class="text-muted">takes back its earlier row</small><?php elseif ($row->is_open()): ?><br><small class="text-muted">lands in a new row when it joins</small><?php endif; ?></td>
			<td><?php echo htmlspecialchars((string)$row->get('nho_state')); ?>
				<?php if ($row->get('nho_message')): ?><br><small class="<?php echo $row->get('nho_state') === NodeHandover::STATE_FAILED ? 'text-danger' : 'text-muted'; ?>"><?php echo htmlspecialchars((string)$row->get('nho_message')); ?></small><?php endif; ?></td>
			<td><?php if ($owed): ?><ul class="mb-0"><?php foreach ($owed as $line): ?><li><?php echo htmlspecialchars($line); ?></li><?php endforeach; ?></ul>
				<?php elseif ($row->get('nho_state') === NodeHandover::STATE_DONE): ?>Nothing<?php endif; ?></td>
			<td><?php echo htmlspecialchars($when($row->get('nho_done_time') ?: $row->get('nho_create_time'))); ?></td>
			<td><?php if (in_array($row->get('nho_state'), array(NodeHandover::STATE_RECEIVED, NodeHandover::STATE_VOUCHED), true)): ?>
				<button type="button" class="btn btn-sm btn-outline-danger" data-handover-do="cancel" data-row="<?php echo (int)$row->key; ?>"
					data-confirm="Stop this arrival? Its join is refused here and the machine stays with the management node it was leaving.">Cancel</button>
			<?php endif; ?></td>
		</tr>
	<?php endforeach; ?>
	</tbody>
</table>
<?php endif; ?>
<?php $page->end_box(); ?>

<?php echo PageScript::src('plugins/server_manager/assets/js/handover.js'); ?>
<?php $page->admin_footer(); ?>
