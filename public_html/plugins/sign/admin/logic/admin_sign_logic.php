<?php
/**
 * Admin Signatures page logic: every request on the site.
 *
 * Requests belong to the site, so every admin at level 8 sees them all.
 * Requests whose finished PDF could not be made come first, since they need
 * someone to look.
 *
 * @version 1.0.0
 */

function admin_sign_logic(array $input): LogicResult {
	$session = SessionControl::get_instance();

	$per_page = 30;
	$offset = max(0, (int)($input['offset'] ?? 0));
	$show = in_array($input['show'] ?? '', array_merge(array('all', 'deleted'), SignRequest::STATUSES), true) ? (string)$input['show'] : 'all';

	$where = 'snr.snr_delete_time IS NULL';
	$params = array();
	if ($show === 'deleted') {
		$where = 'snr.snr_delete_time IS NOT NULL';
	} elseif ($show !== 'all') {
		$where .= ' AND snr.snr_status = ?';
		$params[] = $show;
	}

	$db = DbConnector::get_instance()->get_db_link();
	$count = $db->prepare("SELECT COUNT(*) FROM snr_sign_requests snr WHERE $where");
	$count->execute($params);
	$numrecords = (int)$count->fetchColumn();

	$q = $db->prepare("
		SELECT snr.*,
			(SELECT COUNT(*) FROM sns_sign_signers s WHERE s.sns_snr_sign_request_id = snr.snr_sign_request_id AND s.sns_role = 'signer') AS signer_count,
			(SELECT COUNT(*) FROM sns_sign_signers s WHERE s.sns_snr_sign_request_id = snr.snr_sign_request_id AND s.sns_role = 'signer' AND s.sns_status = 'signed') AS signed_count
		FROM snr_sign_requests snr
		WHERE $where
		ORDER BY (snr.snr_status = 'finishing' AND snr.snr_finish_error IS NOT NULL) DESC, snr.snr_sign_request_id DESC
		LIMIT " . (int)$per_page . " OFFSET " . (int)$offset);
	$q->execute($params);
	$requests = $q->fetchAll(PDO::FETCH_ASSOC);

	$senders = array();
	foreach ($requests as $row) {
		$uid = (int)$row['snr_usr_user_id'];
		if (!isset($senders[$uid])) $senders[$uid] = SignPeople::name($uid);
	}

	return LogicResult::render(array(
		'session'      => $session,
		'show'         => $show,
		'requests'     => $requests,
		'senders'      => $senders,
		'numrecords'   => $numrecords,
		'numperpage'   => $per_page,
		'availability' => Sign::availability(),
		'mail_blocker' => EmailSender::transactionalSendBlocker(),
	));
}
