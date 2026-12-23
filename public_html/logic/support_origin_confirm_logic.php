<?php
/**
 * API action: support_origin_confirm — a site this one wrote to asks whether
 * what arrived came from here: a new support thread's first question, or a
 * problem report.
 *
 * POST { nonce } from the receiving server. Sessionless: it has no account
 * here. Answers {confirmed, destination, version}: confirmed only for a code
 * this site's Help panel or a problem report issued in the last five minutes
 * and has not used (used here, so a code confirms once), with the host it was
 * issued for; the receiver refuses a code issued for another. Says nothing
 * else about the site.
 *
 * No rate limit of its own: a code is 192 random bits, so there
 * is nothing to guess, and a miss is two indexed UPDATEs. A limit keyed to the
 * caller would be keyed to the receiver, and anyone who asks it to call back
 * with made-up codes could spend it and lock the real one out.
 * See SupportChatClient, ProblemReport::issueNonce() and support_chatbot.md,
 * Trust posture.
 *
 * @version 1.2.0 - a problem report's code is answered too
 */
function support_origin_confirm_logic(array $input): LogicResult {
	$nonce = (string)($input['nonce'] ?? '');
	$destination = SiteSupportThread::consumeNonce($nonce) ?? ProblemReport::consumeNonce($nonce);
	return LogicResult::render(array(
		'confirmed'   => $destination !== null,
		'destination' => (string)$destination,
		'version'     => $destination !== null ? (string)LibraryFunctions::get_joinery_version() : '',
	));
}

function support_origin_confirm_logic_descriptor(): array {
	return array(
		'auth' => array('min_user_permission' => 0),
		'description'      => 'Confirm to a support desk, or to the site problem reports go to, that what it received came from this site.',
		'requires_session' => false,
		'mutates'          => true,
		'input'            => array(
			'nonce' => array('type' => 'text', 'required' => true, 'max_length' => 128, 'label' => 'The one-time code'),
		),
	);
}
