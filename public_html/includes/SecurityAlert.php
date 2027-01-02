<?php
/**
 * The email an account gets when what signs it in, or what opens its vault,
 * was changed: the one channel that reaches the person wherever they are when
 * somebody else did it.
 *
 * Best effort: a mail that fails is logged and never undoes the change. An
 * account with no email address gets none.
 *
 * Always plain text: the sentence may carry a name somebody typed, and a <...>
 * in one would make the whole mail a page and hide the words after it.
 *
 * @version 1.1 - plain text whatever a name holds
 */
class SecurityAlert {

	/** $what_happened is one or two whole sentences, e.g. 'The passkey "Phone" was just added to your account.' */
	public static function changed(User $user, string $what_happened): void {
		try {
			$to = trim((string)$user->get('usr_email'));
			if ($to === '') {
				return;
			}
			EmailSender::sendText(
				$to,
				trim((string)Globalvars::get_instance()->get_setting('site_name') . ' security alert'),
				$what_happened . ' If this was you, no action is needed. If this was NOT you, change your password '
				. 'immediately from a device you trust, then check the passkeys on your Security page.'
			);
		} catch (Throwable $e) {
			error_log('SecurityAlert: alert email failed for user ' . (int)$user->key . ': ' . $e->getMessage());
		}
	}
}
?>
