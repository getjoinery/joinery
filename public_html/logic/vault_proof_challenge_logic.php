<?php
/**
 * A challenge that proves the owner's vault is open, for one change that makes
 * a Fortress fact weaker (FortressProof; specs/fortress_new_material_anchors.md § 2).
 *
 * The client names the change (the action, its rows, its new values) and gets
 * back 32 bytes sealed to the key that proves it, under the proof's own scope,
 * and the change as the server wrote it. It answers HMAC-SHA256 of that change
 * keyed by the bytes, sent as `proof` {id, mac} with the change itself.
 *
 * Open to a browser session and to an API credential (the Drive desktop
 * client and the phone apps have no session): a browser's record is kept in
 * its PHP session, a credential's in the anchor store under that credential.
 * It keeps its session (auth.session_write): the API lets a browser's session
 * go before an action runs unless the action keeps it, and the record goes
 * there. So does every action that spends a proof.
 *
 * @version 1.0
 */
function vault_proof_challenge_logic(array $input): LogicResult {
	$session = SessionControl::get_instance();
	$session->check_permission(0);
	$user_id = (int)$session->get_user_id();

	$rows = array();
	foreach ((isset($input['rows']) && is_array($input['rows']) ? $input['rows'] : array()) as $r) {
		$rows[] = array((string)($r['fact'] ?? ''), (int)($r['id'] ?? 0));
	}
	$values = isset($input['values']) && is_array($input['values']) ? $input['values'] : array();
	try {
		return LogicResult::render(FortressProof::challenge($user_id, (string)($input['action'] ?? ''), $rows, $values));
	} catch (FortressProofException $e) {
		return LogicResult::error($e->getMessage());
	} catch (FortressAnchorRefused $e) {
		return LogicResult::error($e->getMessage());
	}
}

function vault_proof_challenge_logic_descriptor() {
	return [
		'requires_session' => true,
		'auth' => array('min_user_permission' => 0, 'session_write' => true),
		'mutates' => true,
		'description' => 'A one-use challenge sealed to the vault key that proves a change weakening a Fortress fact; the client answers HMAC-SHA256 of the returned change keyed by the opened bytes, as the change\'s proof',
		'input' => [
			'action' => ['type' => 'string', 'required' => true, 'label' => 'The change (vault.begin, vault.commit, vault.create)'],
			'rows'   => ['type' => 'array', 'required' => false, 'max_items' => 500,
				'items' => ['fact' => ['type' => 'string', 'required' => true, 'label' => 'Fact'], 'id' => ['type' => 'int', 'required' => true, 'label' => 'Row id']],
				'label' => 'The rows it covers'],
			'values' => ['type' => 'object', 'required' => false, 'label' => 'The new values, by name'],
		],
	];
}
?>
