<?php
/**
 * ServerManagerValidations — whether this management node can fulfil a
 * hosting order: the cloud account and SMTP2GO key hosted sites need, the
 * provisioning tasks, and the order API the pipeline reads. The same answers
 * Provisioning Setup shows (ProvisioningSetup::hostedStatus(), its task list,
 * probeApiProblem()). See SiteValidations for the row and the gate; CHECKS is
 * literal strings and ProvisioningSetup::TASK_CLASSES' keys only
 * (site_validations_gate).
 *
 * The provider calls, all reads: SMTP2GO's own permissions for its key, and
 * one GET of one row from the order API. A management node that sells no
 * hosting answers skip.
 *
 * @version 1.1 - hosting.api_probe reads the client's HTTP status, not its error text (R25)
 * @version 1.0 (specs/site_validations_report.md WP1)
 */
class ServerManagerValidations {

	const CHECKS = array(
		'hosting.fulfil' => array(
			'reasons' => array('not_configured', 'cloud_account_unusable', 'cloud_account_cannot_create',
				'smtp2go_missing', 'smtp2go_unreadable', 'smtp2go_permissions'),
			'detail'  => array(),
		),
		'hosting.tasks' => array(
			'reasons' => array('not_configured', 'task_inactive'),
			'detail_keys' => ProvisioningSetup::TASK_CLASSES,
		),
		'hosting.api_probe' => array(
			'reasons' => array('not_configured', 'key_refused', 'unreachable', 'probe_failed'),
			'detail'  => array(),
		),
	);

	public static function run_check(string $id): array {
		switch ($id) {
			case 'hosting.fulfil':    return self::fulfil();
			case 'hosting.tasks':     return self::tasks();
			case 'hosting.api_probe': return self::api_probe();
		}
		throw new Exception('ServerManagerValidations has no check ' . $id);
	}

	private static function fulfil(): array {
		$id = 'hosting.fulfil';
		$account = OperatorCloudAccount::default_account();
		$smtp2go = trim(ProvisioningSetup::readSecret('server_manager_smtp2go_api_key')) !== '';
		if ($account === null && !$smtp2go) {
			return SiteValidations::row($id, 'skip', 'not_configured', 'This management node has no hosting cloud account and no SMTP2GO key: it sells no hosting.');
		}
		$hosted = ProvisioningSetup::hostedStatus();
		if (!$hosted['account_usable']) {
			return SiteValidations::row($id, 'fail', 'cloud_account_unusable',
				$hosted['account_problem'] !== '' ? $hosted['account_problem'] : 'No default cloud account is set for hosted orders.');
		}
		$missing_scopes = $hosted['account_missing_scopes'];
		if (!is_array($missing_scopes) || isset($missing_scopes[OperatorCloudAccount::CREATE_SCOPE])) {
			return SiteValidations::row($id, 'fail', 'cloud_account_cannot_create',
				'The cloud account ' . $hosted['account_label'] . ' may not create servers, or its permissions have not been checked.');
		}
		if (!$hosted['smtp2go_present']) {
			return SiteValidations::row($id, 'fail', 'smtp2go_missing', 'No SMTP2GO key: hosted sites would have no mail.');
		}
		if ($hosted['smtp2go_check_error'] !== '') {
			return SiteValidations::row($id, 'fail', 'smtp2go_unreadable', 'SMTP2GO did not say what its key may do: ' . $hosted['smtp2go_check_error']);
		}
		if (!empty($hosted['smtp2go_missing'])) {
			return SiteValidations::row($id, 'fail', 'smtp2go_permissions',
				'The SMTP2GO key lacks: ' . implode(', ', array_keys($hosted['smtp2go_missing'])) . '.');
		}
		if (!$hosted['ready']) {
			return SiteValidations::row($id, 'fail', 'error', 'Provisioning Setup does not count hosting as ready.');
		}
		return SiteValidations::row($id, 'pass', 'ok', 'A hosted order can be fulfilled: the cloud account ' . $hosted['account_label'] . ' and the SMTP2GO key are ready.');
	}

	private static function tasks(): array {
		$id = 'hosting.tasks';
		$states = array();
		foreach (array_keys(ProvisioningSetup::TASK_CLASSES) as $class) {
			$state = 'missing';
			foreach (new MultiScheduledTask(array('task_class' => $class, 'deleted' => false)) as $row) {
				$state = $row->get('sct_is_active') ? 'active' : 'paused';
				break;
			}
			$states[$class] = $state;
		}
		// The pipeline's own task never set up: this node does not provision.
		if ($states['ServerManagerAdvanceProvisioning'] === 'missing') {
			return SiteValidations::row($id, 'skip', 'not_configured', 'Provisioning has not been set up here.');
		}
		$inactive = array_keys(array_filter($states, function ($s) { return $s !== 'active'; }));
		if ($inactive) {
			return SiteValidations::row($id, 'fail', 'task_inactive', 'Not running: ' . implode(', ', $inactive) . '.', $inactive);
		}
		return SiteValidations::row($id, 'pass', 'ok', 'Every provisioning task is active.');
	}

	private static function api_probe(): array {
		$id = 'hosting.api_probe';
		$url = ProvisioningSetup::readSetting('server_manager_getjoinery_api_url');
		$pub = ProvisioningSetup::readSetting('server_manager_getjoinery_api_public_key');
		$sec = ProvisioningSetup::readApiSecret();
		if ($url === '' || $pub === '' || $sec === '') {
			return SiteValidations::row($id, 'skip', 'not_configured', 'The order API is not configured.');
		}
		// The same one-row read Provisioning Setup's probe makes.
		$client = new GetJoineryApiClient($url, $pub, $sec);
		$problem = ProvisioningSetup::probeClientProblem($client);
		if ($problem === '') {
			return SiteValidations::row($id, 'pass', 'ok', 'The order API answers.');
		}
		$reason = $client->last_status === 0 ? 'unreachable'
			: (in_array($client->last_status, array(401, 403), true) ? 'key_refused' : 'probe_failed');
		return SiteValidations::row($id, 'fail', $reason, 'The order API: ' . $problem . '.');
	}
}
