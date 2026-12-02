<?php
/**
 * SignPeople - the admin who sent a request, as the plugin needs them.
 *
 * A request outlives its sender's standing: the admin may since have been
 * demoted, disabled or deleted. So "the sender" is asked for each time it is
 * needed, never remembered.
 *
 * @version 1.0.0
 */
class SignPeople {

	/** A user's name for a list, or a plain word when the account is gone. */
	public static function name(int $user_id): string {
		if ($user_id <= 0 || User::is_placeholder($user_id) || !User::check_if_exists($user_id)) return 'A former admin';
		$user = new User($user_id, true);
		$name = trim((string)$user->display_name());
		return $name !== '' ? $name : (string)$user->get('usr_email');
	}

	/**
	 * The request's sender when mail may still go to them and replies may
	 * still reach them: the account is live (not deleted, not disabled, not a
	 * placeholder) and still at the sender's level. Otherwise null, and both
	 * the mail "to the sender" and the Reply-To are left off.
	 */
	public static function liveSender(SignRequest $request): ?User {
		$user_id = (int)$request->get('snr_usr_user_id');
		if ($user_id <= 0 || User::is_placeholder($user_id) || !User::check_if_exists($user_id)) return null;
		$user = new User($user_id, true);
		if ($user->get('usr_delete_time') || $user->get('usr_is_disabled')) return null;
		if (!Access::allows(Sign::SENDER_LEVEL, (int)$user->get('usr_permission'))) return null;
		if (trim((string)$user->get('usr_email')) === '') return null;
		return $user;
	}
}
