<?php
/** @joinery-admin level=8 */
/**
 * Signatures - every document sent out to be signed, and the place a new one
 * starts.
 *
 * @version 1.1.0 - says a document can be signed alone
 */

require_once(PathHelper::getIncludePath('includes/AdminPage.php'));
require_once(PathHelper::getIncludePath('plugins/sign/admin/logic/admin_sign_logic.php'));

$page_vars = process_logic(admin_sign_logic(array_merge($_GET, $_POST)));
extract($page_vars);

$page = new AdminPage();
$page->admin_header(array(
	'menu-id' => 'sign-admin',
	'breadcrumbs' => array('Signatures' => ''),
	'session' => $session,
));

if (!$availability['ok']) {
	echo '<div class="alert alert-warning">' . htmlspecialchars($availability['problem']) . ' Documents cannot be signed or sent until that is fixed.</div>';
}
if ($mail_blocker !== null) {
	echo '<div class="alert alert-warning">This site cannot send email yet, so invitations would not go out: ' . htmlspecialchars($mail_blocker) . ' You can still sign a document yourself.</div>';
}

$js = '/plugins/sign/assets/js/sign-admin.js';
$css = '/plugins/sign/assets/css/sign-admin.css';
echo '<link rel="stylesheet" href="' . $css . '?v=' . (@filemtime(PathHelper::getIncludePath(ltrim($css, '/'))) ?: '1') . '">';

echo '<div class="jy-ui jy-sign-new" id="sign-new" data-max-bytes="' . (int)PdfWriter::MAX_SOURCE_BYTES . '" data-ready="' . ($availability['ok'] ? '1' : '0') . '">';
echo '<h2>Sign or send a document</h2>';
echo '<p>Choose a PDF. On the next page you place the boxes to be signed, then name the signers, or sign it yourself if you are the only one. Up to 15 MB and ' . (int)Sign::MAX_PAGES . ' pages.</p>';
echo '<noscript><p>This page needs JavaScript.</p></noscript>';
echo '</div>';
echo '<script src="' . $js . '?v=' . (@filemtime(PathHelper::getIncludePath(ltrim($js, '/'))) ?: '1') . '"></script>';

$labels = array('all' => 'All', SignRequest::DRAFT => 'Drafts', SignRequest::SENT => 'Out for signature', SignRequest::FINISHING => 'Finishing',
	SignRequest::COMPLETED => 'Completed', SignRequest::DECLINED => 'Declined', SignRequest::VOIDED => 'Cancelled', SignRequest::EXPIRED => 'Expired',
	'deleted' => 'Deleted');
echo '<p>';
foreach ($labels as $key => $label) {
	echo '<a class="btn btn-sm ' . ($show === $key ? 'btn-primary' : 'btn-secondary') . '" href="/plugins/sign/admin/admin_sign?show=' . $key . '">' . $label . '</a> ';
}
echo ' <a class="btn btn-sm btn-outline" href="/admin/admin_settings_plugins?plugin=sign">Settings</a>';
echo '</p>';

$headers = array('Document', 'Sent by', 'Status', 'Signed', 'Sent', 'Expires');
$pager = new Pager(array('numrecords' => $numrecords, 'numperpage' => $numperpage));
$page->tableheader($headers, array('title' => 'Requests'), $pager);

$tz = $session->get_timezone();
$when = function ($utc) use ($tz) {
	return $utc ? LibraryFunctions::convert_time($utc, 'UTC', $tz, 'M j, Y g:i A') : '—';
};
foreach ($requests as $row) {
	$id = (int)$row['snr_sign_request_id'];
	$status = (string)$row['snr_status'];
	$url = ($status === SignRequest::DRAFT && !$row['snr_delete_time'])
		? '/plugins/sign/admin/admin_sign_edit?id=' . $id
		: '/plugins/sign/admin/admin_sign_view?id=' . $id;
	$status_words = $labels[$status] ?? $status;
	if ($status === SignRequest::FINISHING && $row['snr_finish_error'] !== null && $row['snr_finish_error'] !== '') {
		$status_words = Markup::format('<strong>Everyone has signed, but the finished PDF could not be made</strong><br><small>%s</small>',
			(string)$row['snr_finish_error']);
	}

	$rowvalues = array();
	$rowvalues[] = Markup::format('<a href="%s">%s</a>', $url, (string)$row['snr_title']);
	$rowvalues[] = $senders[(int)$row['snr_usr_user_id']] ?? '';
	$rowvalues[] = $status_words;
	$rowvalues[] = (int)$row['signed_count'] . ' of ' . (int)$row['signer_count'];
	$rowvalues[] = $when($row['snr_sent_time']);
	$rowvalues[] = $when($row['snr_expires_time']);
	$page->disprow($rowvalues);
}

$page->endtable($pager);
$page->admin_footer();
