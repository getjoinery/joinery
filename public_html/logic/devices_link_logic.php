<?php

/**
 * The device-approval page's server side.
 *
 * Deliberately thin. The page renders a form and everything that matters
 * happens over the API from the browser — because the decisive steps (unlock
 * the vault, seal the key to the device, prove it is really you) can only
 * happen client-side, and splitting them across a form POST and a fetch would
 * mean two ways to approve a device instead of one.
 *
 * So this only settles what the page needs before it can draw itself: is the
 * user signed in, which vaults could they hand to a device (Drive's encrypted
 * folders, and any other client-custody vault they have set up), and what code
 * (if any) did they arrive with.
 *
 * The page is open when there is something to hand a device: Drive is on (a
 * linked computer is a Drive sync client), or the user holds a client-custody
 * content vault (a phone reading Fortress mail).
 *
 * @version 1.6 - refused to an administrator who is in the account through Log in as user, before a code is typed
 * @version 1.5 - the form is built from the person, as every API form is: its own address was handed the User where
 *                 it read the page's data, and failed
 * @version 1.4 - with Drive off the encrypted-folders checkbox is not offered, whatever vault is left over
 * @version 1.3 - open to anyone holding a content vault, not only with Drive on
 * @version 1.2 - content vaults only: the root vault is never handed to a device
 * @version 1.1 - lists every set-up client-custody vault beside Drive's
 */

function devices_link_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));

	$session = SessionControl::get_instance();
	$session->check_permission(0);
	$user_id = (int)$session->get_user_id();

	$refusal = ApiKey::visitorRefusal($user_id);
	if ($refusal !== null) {
		return LogicResult::error($refusal);
	}
	if (!DeviceLink::linking_available($user_id)) {
		return LogicResult::error('There is nothing to hand a device: turn on Drive or set up an end-to-end vault first.');
	}

	return LogicResult::render(array('code' => trim((string)($input['code'] ?? ''))) + devices_link_offers($user_id));
}

/**
 * What this person can hand a device: Drive's encrypted folders, and each
 * other client-custody vault they have set up.
 *
 * @return array{has_vault: bool, drive_on: bool, client_scopes: array}
 */
function devices_link_offers(int $user_id): array {
	require_once(PathHelper::getIncludePath('includes/VaultClientCustody.php'));

	// Whether to offer the encrypted-folders checkbox at all. Offering it to
	// someone with no vault would be offering to share a key that does not
	// exist.
	$drive_on = (bool)Globalvars::get_instance()->get_setting('drive_active');
	$has_vault = false;
	if ($drive_on) {
		try {
			$vault = VaultClientCustody::loadVault($user_id, 'drive');
			$has_vault = ($vault !== null);
		} catch (Exception $e) {
			$has_vault = false;
		}
	}

	// Every other content vault the user has set up can ride along, each with
	// its own checkbox. The root vault never leaves the browser: a device gets
	// the content keys it syncs, not the key that opens them all.
	$client_scopes = array();
	foreach (VaultScopes::contentScopes() as $scope) {
		if ($scope === 'drive') {
			continue;
		}
		try {
			if (VaultClientCustody::loadVault($user_id, $scope)) {
				$client_scopes[] = array('scope' => $scope, 'label' => VaultScopes::labelFor($scope));
			}
		} catch (Exception $e) {
			// an unregistered scope has no vault to offer
		}
	}

	return array(
		'has_vault'     => $has_vault,
		'drive_on'      => $drive_on,
		'client_scopes' => $client_scopes,
	);
}

/**
 * The approval form, for the page and for GET /api/v1/form/devices_link: the
 * same fields in both, by what $user can hand a device.
 */
function devices_link_logic_form($formwriter, $user = null, $input = array()) {
	$offers = $user && $user->key ? devices_link_offers((int)$user->key) : array();
	$formwriter->textinput('code', 'Code from the device', array(
		'required' => true,
		'value'    => trim((string)($input['code'] ?? '')),
		'helptext' => 'Eight characters, shown on the computer or phone you are linking.',
	));

	if (!empty($offers['has_vault'])) {
		$formwriter->checkboxinput('enable_vault', 'Let this device open my encrypted folders', array(
			'helptext' => 'You will be asked to unlock your vault. Your key is sealed to this device in your browser — the server never sees it. Leave this off and the device syncs everything except encrypted folders.',
		));
	}

	// One per other vault, named vault_scope_{scope}; each is its own unlock.
	foreach (($offers['client_scopes'] ?? array()) as $cs) {
		$formwriter->checkboxinput('vault_scope_' . $cs['scope'], 'Let this device open my ' . lcfirst($cs['label']), array(
			'helptext' => 'You will be asked to unlock this vault too. Its key is sealed to this device in your browser, the same way.',
		));
	}

	$formwriter->submitbutton('btn_approve', 'Link this device');
}

function devices_link_logic_descriptor(): array {
	return array(
		'description'      => 'The device-approval page: resolves whether to offer the encrypted-folders handoff and carries the arriving link code.',
		'requires_session' => true,
		'mutates'          => false,
		'auth'             => array('min_user_permission' => 0, 'requires_browser_session' => true),
		'input'            => array(
			'code' => array('type' => 'string', 'required' => false, 'max_length' => 32, 'label' => 'Link code'),
		),
	);
}
?>
