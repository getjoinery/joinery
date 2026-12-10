<?php
/**
 * API action: bug_reports/report_status - a site asks how the reports it
 * sent stand.
 *
 * POST /api/v1/action/bug_reports/report_status with `reports`: a JSON list
 * of up to 50 {"id": N, "token": "..."} pairs, each the report_id and
 * status_token report_submit answered. Sessionless, like report_submit, and
 * counted in the same rate bucket. Answers {reports: [{id, state, fixed_in}]}
 * for the pairs whose token is right, where state is open, tracked, fixed or
 * closed and fixed_in is the version a release carried the fix in, or null.
 * A wrong token is answered exactly as an unknown id: left out.
 *
 * See plugins/bug_reports/docs/overview.md.
 *
 * @version 1.0.0
 */

function report_status_logic(array $input): LogicResult {
	$limit = max(1, (int)Globalvars::get_instance()->get_setting('bug_reports_rate_limit_requests', true, true) ?: 20);
	$state = RequestLogger::attempt_limit_state('bug_reports', $limit, 3600);
	if (!$state['allowed']) {
		if (function_exists('api_rate_limited')) {
			api_rate_limited($state, RequestLogger::attempt_unit_label(), $limit, 3600, 'problem reports');
		}
		return LogicResult::error('Too many requests about problem reports from ' . lcfirst(RequestLogger::attempt_unit_label()) . '. Try again later.');
	}

	$pairs = $input['reports'] ?? null;
	if (is_string($pairs)) {
		$pairs = json_decode($pairs, true);
	}
	if (!is_array($pairs)) {
		RequestLogger::log('bug_reports', 'report_status', false, array('status_code' => 422, 'note' => 'not a list'));
		return LogicResult::error('reports must be a JSON list of {id, token} pairs.');
	}

	$found = ReceivedBugReport::statuses($pairs);
	RequestLogger::log('bug_reports', 'report_status', true, array('status_code' => 200,
		'note' => count($found) . ' of ' . min(count($pairs), ReceivedBugReport::STATUS_ASK_MAX) . ' answered'));
	return LogicResult::render(array('reports' => $found));
}

function report_status_logic_descriptor(): array {
	return array(
		'auth' => array('min_user_permission' => 0),
		'description'      => 'Answer how reports a site sent stand: for each {id, token} pair with the right token, its state (open, tracked, fixed, closed) and the version the fix shipped in. Sessionless and rate-limited per address.',
		'requires_session' => false,
		'mutates'          => false,
		'input'            => array(
			'reports' => array('type' => 'text', 'required' => true, 'label' => 'Reports', 'max_length' => 8192),
		),
	);
}
