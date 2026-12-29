<?php
/** @joinery-admin level=8 */
/**
 * Signatures status page - where one request stands: who has signed, the
 * log, the documents, and what can be done next.
 *
 * Every action is a button that calls an API action
 * (plugins/sign/assets/js/sign-view.js) and reloads the page.
 *
 * @version 1.3.0 - the seal's timestamp, and where anyone can check the PDF
 */

require_once(PathHelper::getIncludePath('includes/AdminPage.php'));
require_once(PathHelper::getIncludePath('plugins/sign/admin/logic/admin_sign_view_logic.php'));

$page_vars = process_logic(admin_sign_view_logic(array_merge($_GET, $_POST)));
extract($page_vars);

$page = new AdminPage();
$page->admin_header(array(
	'menu-id' => 'sign-admin',
	'breadcrumbs' => array('Signatures' => '/plugins/sign/admin/admin_sign', (string)$request->get('snr_title') => ''),
	'session' => $session,
));

$asset = function (string $path): string {
	return $path . '?v=' . (@filemtime(PathHelper::getIncludePath(ltrim($path, '/'))) ?: '1');
};
$e = function ($text): string { return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8'); };
$tz = $session->get_timezone();
$when = function ($utc) use ($tz, $e) {
	return $utc ? $e(LibraryFunctions::convert_time($utc, 'UTC', $tz, 'M j, Y g:i A')) : '&mdash;';
};
$id = (int)$request->key;
$status = $request->status();
$deleted = (bool)$request->get('snr_delete_time');
$button = function (string $label, string $action, array $more = array(), string $class = 'btn btn-secondary btn-sm') use ($e, $id) {
	$attrs = ' data-sign-action="' . $e($action) . '" data-request="' . $id . '"';
	foreach ($more as $name => $value) $attrs .= ' data-' . $e($name) . '="' . $e($value) . '"';
	return '<button type="button" class="' . $e($class) . '"' . $attrs . '>' . $e($label) . '</button>';
};

echo '<link rel="stylesheet" href="' . $asset('/plugins/sign/assets/css/sign-admin.css') . '">';
echo '<div class="jy-ui jy-sign-view" id="sign-view">';

if ($deleted) {
	echo '<div class="alert alert-warning">This request is in the trash.</div>';
}
$stuck = $status === SignRequest::FINISHING && (int)$request->get('snr_finish_attempts') >= SignFinisher::MAX_ATTEMPTS;
if ($stuck) {
	echo '<div class="alert alert-danger"><strong>Everyone has signed, but the finished PDF could not be made.</strong> '
		. $e((string)$request->get('snr_finish_error')) . ' Nothing a signer did is lost. '
		. $button('Try again', 'request_retry', array(), 'btn btn-primary btn-sm') . '</div>';
} elseif ($status === SignRequest::FINISHING && (string)$request->get('snr_finish_error') !== '') {
	echo '<div class="alert alert-warning">The finished PDF has not been made yet (' . $e((string)$request->get('snr_finish_error')) . '). It is tried again on its own.</div>';
}

echo '<h2>' . $e($request->get('snr_title')) . '</h2>';
echo '<p><strong>' . $e(SignWords::requestStatus($status)) . '</strong>. '
	. ($request->onlySigner() ? 'Signed by ' . $e($sender) . ', the only signer. It was not sent to anyone.'
		: 'Sent by ' . $e($sender) . ' on ' . $when($request->get('snr_sent_time')) . '.');
if ($status === SignRequest::SENT) {
	echo ' Can be signed until ' . $when($request->get('snr_expires_time')) . '.';
}
if ($status === SignRequest::COMPLETED) {
	echo ' Completed ' . $when($request->get('snr_completed_time')) . '.';
}
echo '</p>';
if ($status === SignRequest::COMPLETED) {
	echo '<p>' . ($request->get('snr_timestamp_time')
			? 'Timestamped ' . $when($request->get('snr_timestamp_time')) . ' by ' . $e($request->get('snr_timestamp_by')) . ', a clock this site does not run. ' : '')
		. 'Anyone with the finished PDF can check it at <a href="/sign/check">' . $e(SignCheck::address()) . '</a>.</p>';
}

echo '<p class="jy-sign-add">';
if (isset($files['final'])) {
	echo '<a class="btn btn-primary btn-sm" href="' . $e($files['final']) . '">Download the finished PDF</a> ';
}
if (isset($files['source'])) {
	echo '<a class="btn btn-outline btn-sm" href="' . $e($files['source']) . '">' . ($request->onlySigner() ? 'Download the unsigned document' : 'Download the document as sent') . '</a> ';
}
if (!$deleted) {
	if ($status === SignRequest::SENT) {
		if ($my_signer !== null) {
			echo $button('Sign it myself', 'request_sign_myself', array('signer' => (int)$my_signer->key), 'btn btn-primary btn-sm') . ' ';
		}
		echo $button('Send a reminder', 'request_remind') . ' ';
		echo $button('Cancel this request', 'request_void', array('ask' => 'Why is it being cancelled? Everyone who was invited is told.', 'ask-name' => 'reason'), 'btn btn-danger-soft btn-sm') . ' ';
	}
	echo $button('Copy as new draft', 'request_copy') . ' ';
	echo $button('Check the log', 'request_verify') . ' ';
	echo $button('Delete', 'request_delete', array('confirm' => 'Move this request to the trash? Signers\' links stop working.'), 'btn btn-danger-soft btn-sm');
} else {
	echo $button('Undelete', 'request_delete', array('undo' => '1')) . ' ';
	if ($can_purge) {
		echo $button('Remove for good', 'request_delete', array('purge' => '1',
			'confirm' => 'Remove this request, its log and its documents for good? This cannot be undone.'), 'btn btn-danger btn-sm');
	}
}
echo '</p>';
echo '<p class="jy-sign-status" id="sign-view-status" role="status"></p>';

$page->tableheader(array('Person', 'Email', 'Role', 'Where it stands', 'Opened', 'Signed', ''), array('title' => 'People'));
foreach ($people as $person) {
	$pid = (int)$person->key;
	$stands = SignWords::signerStatus((string)$person->get('sns_status'));
	if (!$person->isSigner()) {
		$stands = 'Receives the finished PDF';
	} elseif (isset($due[$pid]) && $person->get('sns_status') !== SignSigner::SIGNED) {
		$stands .= ' (their turn)';
	}
	$actions = '';
	if (!$deleted && $status === SignRequest::SENT && $person->isSigner() && $person->get('sns_status') !== SignSigner::SIGNED) {
		$actions = Markup::of($button('Correct the email', 'request_email', array('signer' => $pid,
			'ask' => 'The right email address for ' . $person->get('sns_name') . '. Their earlier links stop working.', 'ask-name' => 'email')));
	}
	$page->disprow(array(
		$person->get('sns_name'),
		$person->get('sns_email'),
		$person->isSigner() ? 'Signer' . ($request->get('snr_in_order') ? ', group ' . (int)$person->get('sns_order') : '')
			. ($person->needsPasskey() ? ', with a passkey' : '') : 'Copy',
		Markup::format('%s%s', $stands, $person->get('sns_decline_reason') ? Markup::format('<br><small>%s</small>', $person->get('sns_decline_reason')) : ''),
		Markup::of($when($person->get('sns_viewed_time'))),
		Markup::of($when($person->get('sns_signed_time'))),
		$actions,
	));
}
$page->endtable();

$page->tableheader(array('When', 'What happened', 'From'), array('title' => 'Log'));
foreach ($events as $event) {
	$signer_id = (int)$event->get('sne_sns_sign_signer_id');
	$from = (string)$event->get('sne_ip');
	$page->disprow(array(
		Markup::of($when($event->get('sne_time'))),
		SignWords::event((string)$event->get('sne_kind'), $event->detail(), $signer_id ? ($names[$signer_id] ?? '') : ''),
		$from !== '' ? Markup::format('%s<br><small>%s</small>', $from, mb_substr((string)$event->get('sne_agent'), 0, 90)) : '—',
	));
}
$page->endtable();

echo '</div>';
echo '<script src="' . $asset('/plugins/sign/assets/js/sign-view.js') . '"></script>';
$page->admin_footer();
