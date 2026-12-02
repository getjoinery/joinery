<?php
/**
 * SignAction - the wrapper the plugin's API actions run inside.
 *
 * sender(): an admin's action. It finds out who is asking, does its work, and
 * returns the array the page needs. A SignRefusal, or a model's own refusal,
 * becomes an error result with those words; anything else is a fault and
 * reaches the API's own error handling.
 *
 * @version 1.0.0
 */
class SignAction {

	/**
	 * @param callable $work function (int $user_id): array
	 */
	public static function sender(callable $work): LogicResult {
		try {
			$user_id = Sign::requireSender();
			return LogicResult::render($work($user_id));
		} catch (SignRefusal $e) {
			return LogicResult::error($e->getMessage());
		} catch (DisplayableUserException $e) {
			return LogicResult::error($e->getMessage());
		}
	}

	/**
	 * A signer's action. There is no session: the token in the body is the
	 * credential, checked before anything else. $work's writes run inside
	 * SystemBase::rule_checked_write(), the rule being the link just checked.
	 * The answer is always the link's new state, plus whatever $work returns.
	 *
	 * @param callable $work function (array $ctx): ?array  ($ctx: link, signer, request)
	 */
	public static function signer(array $input, callable $work): LogicResult {
		try {
			if (!Sign::active()) throw new SignRefusal('Signing is turned off on this site.');
			$token = (string)($input['token'] ?? '');
			$ctx = SignSigning::resolve($token);
			$extra = SystemBase::rule_checked_write(function () use ($work, $ctx) {
				return $work($ctx);
			});
			$state = SignSigning::state(SignSigning::resolve($token));
			return LogicResult::render(array('state' => $state) + (is_array($extra) ? $extra : array()));
		} catch (SignRefusal $e) {
			return LogicResult::error($e->getMessage());
		} catch (DisplayableUserException $e) {
			return LogicResult::error($e->getMessage());
		}
	}
}
