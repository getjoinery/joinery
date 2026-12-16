<?php
/**
 * API action: support_desk/desk_close — the asker says the question is done.
 *
 * POST { site, thread_id, token }. The thread is closed and leaves the
 * operator's waiting list; a later question in it opens it again.
 *
 * @version 0.1.0
 */
function desk_close_logic(array $input): LogicResult {
	if ($limited = SupportApi::limit('desk_close')) {
		return $limited;
	}
	try {
		$thread = SupportApi::thread($input);
		if ((string)$thread->get('sth_state') !== SupportThread::STATE_CLOSED) {
			// The thread's token is proven by SupportApi::thread() above.
			SystemBase::rule_checked_write(function () use ($thread) {
				SupportAdmin::close($thread);
			});
		}
		return SupportApi::ok('desk_close', array('state' => SupportThread::STATE_CLOSED));
	} catch (SupportRefusal $e) {
		return SupportApi::fail('desk_close', $e);
	}
}

function desk_close_logic_descriptor(): array {
	return array(
		'auth' => array('min_user_permission' => 0),
		'description'      => 'Close a support thread the asker is done with.',
		'requires_session' => false,
		'mutates'          => true,
		'input'            => SupportApi::siteInput(),
	);
}
