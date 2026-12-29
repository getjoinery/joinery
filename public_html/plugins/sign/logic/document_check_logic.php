<?php
/**
 * API action: sign/document_check - Whether this site sealed a PDF, and whether it has changed since.
 *
 * Open to anyone: the page is /sign/check. The PDF is not sent. `seals` lists
 * the signatures the browser found in it, each with the SHA-256 of the bytes
 * it covers. Answers `result` (genuine, added, changed, other or none), a
 * `title` and `message` in plain words, and `facts` (SignCheck). Limited per
 * network address.
 *
 * @version 1.0.0
 */

function document_check_logic(array $input): LogicResult {
	try {
		return LogicResult::render(SignCheck::answer(strtolower((string)($input['file_sha256'] ?? '')), (array)($input['seals'] ?? array())));
	} catch (SignRefusal $e) {
		return LogicResult::error($e->getMessage());
	}
}

function document_check_logic_descriptor(): array {
	return array(
		'description'      => 'Say whether this site sealed a PDF and whether it has changed since, from the PDF\'s signatures and fingerprints. The PDF itself is not sent.',
		'requires_session' => false,
		'requires_setting' => 'sign_active',
		'auth'             => array('min_user_permission' => 0),
		'mutates'          => false,
		'input'            => array(
			'file_sha256' => array('type' => 'string', 'required' => true, 'max_length' => 64, 'label' => 'The whole file\'s SHA-256'),
			'seals'       => array('type' => 'array', 'required' => false, 'label' => 'The signatures in the file', 'max_items' => SignCheck::MAX_SEALS,
				'items' => array(
					'cms'    => array('type' => 'string', 'required' => false, 'label' => 'The signature data, base64'),
					'sha256' => array('type' => 'string', 'required' => false, 'label' => 'SHA-256 of the bytes it covers'),
					'whole'  => array('type' => 'bool', 'required' => false, 'label' => 'Whether it covers the whole file but itself'),
				)),
		),
	);
}
