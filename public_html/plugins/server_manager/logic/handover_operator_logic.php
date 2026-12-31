<?php
/**
 * server_manager/handover_operator — an administrator's side of a management
 * handover (specs/management_handover.md), from the Handover page.
 *
 * Input: do, and what each needs.
 *   issue_code     receiver: make a handover code (returned once, as `code`)
 *   withdraw_code  receiver: end a code before its day is up (key_id)
 *   check          giver: every node, with what stops it here and what the receiver says (code)
 *   start          giver: hand over the named nodes (code, node_ids)
 *   cancel         either: stop one row that has not got too far (row_id)
 *
 * Superadmin only (floor 10), from the signed-in page only.
 *
 * @version 1.2 - no code is made in an account entered through Log in as user: it is a key of that account
 * @version 1.1 - the check names a machine whose agent left, and one with no agent, as such
 * @version 1.0
 */

function handover_operator_logic(array $input): LogicResult {
	if (!LibraryFunctions::isFormSubmission()) {
		return LogicResult::error('This is a POST.');
	}
	$session = SessionControl::get_instance();
	if (!Access::decide(10, $session)) {
		return LogicResult::error('Only a superadmin can hand machines between management nodes.');
	}
	$do = trim((string)($input['do'] ?? ''));
	try {
		switch ($do) {
			case 'issue_code':
				$user = new User((int)$session->get_user_id(), TRUE);
				$refusal = ApiKey::visitorRefusal((int)$user->key);
				if ($refusal !== null) {
					return LogicResult::error($refusal);
				}
				return LogicResult::render(array('code' => ManagementHandover::issue_code($user),
					'message' => 'Copy this code now; it is shown once and works for ' . ManagementHandover::CODE_HOURS . ' hours.'));

			case 'withdraw_code':
				$ended = ManagementHandover::withdraw_code((int)($input['key_id'] ?? 0));
				return LogicResult::render(array('message' => 'Withdrawn.' . ($ended ? ' ' . $ended . ' arrival'
					. ($ended === 1 ? '' : 's') . ' it sent ended with it.' : '')));

			case 'check':
				$rows = array();
				foreach (ManagementHandover::check((string)($input['code'] ?? '')) as $r) {
					$node = $r['node'];
					$rows[] = array(
						'node_id'  => (int)$node->key,
						'name'     => (string)$node->get('mgn_name'),
						'slug'     => (string)$node->get('mgn_slug'),
						'kind'     => ManagementHandover::kind_label($node),
						'refusals' => $r['refusals'],
						'warnings' => $r['warnings'],
						'plan'     => $r['plan'],
						'under_way' => $r['open'] ? (string)$r['open']->get('nho_state') : '',
					);
				}
				return LogicResult::render(array('nodes' => $rows));

			case 'start':
				$done = ManagementHandover::start((string)($input['code'] ?? ''), (array)($input['node_ids'] ?? array()),
					(int)$session->get_user_id());
				$message = $done['started'] ? 'Handing over: ' . implode(', ', $done['started']) . '.' : 'Nothing was started.';
				foreach ($done['left'] as $name => $why) {
					$message .= ' Left out ' . $name . ': ' . $why;
				}
				return LogicResult::render(array('message' => $message));

			case 'cancel':
				$row = new NodeHandover((int)($input['row_id'] ?? 0), TRUE);
				if (!$row->key) {
					return LogicResult::error('There is no such handover.');
				}
				if ($row->is_out()) {
					ManagementHandover::cancel_out($row);
				} else {
					ManagementHandover::cancel_in($row);
				}
				return LogicResult::render(array('message' => 'Cancelled.'));
		}
	} catch (ManagementHandoverException $e) {
		return LogicResult::error($e->getMessage());
	} catch (ServiceClientException $e) {
		return LogicResult::error($e->getMessage());
	}
	return LogicResult::error('Unknown action.');
}

function handover_operator_logic_descriptor(): array {
	return array(
		'description'      => 'An administrator\'s side of handing machines between management nodes: make or withdraw a handover code, check the nodes against a code, start, cancel.',
		'mutates'          => true,
		'requires_session' => true,
		'auth'             => array('min_user_permission' => 10, 'requires_browser_session' => true),
		'input'            => array(
			'do'       => array('type' => 'string', 'required' => true,
				'enum' => array('issue_code', 'withdraw_code', 'check', 'start', 'cancel'), 'label' => 'Action'),
			'code'     => array('type' => 'string', 'required' => false, 'label' => 'Handover code'),
			'key_id'   => array('type' => 'int', 'required' => false, 'label' => 'Handover code to withdraw'),
			'node_ids' => array('type' => 'array', 'required' => false, 'label' => 'Nodes', 'max_items' => 500,
				'items' => array('type' => 'int')),
			'row_id'   => array('type' => 'int', 'required' => false, 'label' => 'Handover row'),
		),
	);
}
?>
