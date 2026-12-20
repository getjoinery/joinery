<?php
/**
 * DnsRecoveryNotice - who is shown that a DNS account recovery is waiting,
 * each with a Cancel button (DnsRecovery; docs/account_security.md).
 *
 *   render()         the admin header's notice (AdminNotices). A top
 *                    administrator sees every three-day wait on the site;
 *                    any admin sees a wait on their own account.
 *   accountBanner()  the banner the account's own signed-in sessions see on
 *                    every page of the site. A wait the account did not ask
 *                    for is someone else holding its domain's DNS.
 *   pendingFor()     the same fact for the API: an account's keys are told
 *                    'recovery_pending' on every answer.
 *
 * Reads stored rows only. Silent when nothing waits, which is nearly always.
 * Cancel is a POST to /password-reset-dns-cancel, in the viewer's session.
 *
 * @version 1.2 - the banner says any authenticator app, since the account may have had none
 * @version 1.1 - the review banner for the person who held a recovered account before its recovery
 * @version 1.0
 */
class DnsRecoveryNotice {

	const CANCEL_URL = '/password-reset-dns-cancel';
	const REVIEW_URL = '/profile/recovery_review';

	/** The admin header's notice: the site's three-day waits for a top administrator, and the viewer's own. */
	public static function render(): string {
		$session = SessionControl::get_instance();
		$viewer = (int)$session->get_user_id();
		if ($viewer <= 0) {
			return '';
		}
		$rows = array();
		$own = DnsRecovery::waitingFor($viewer);
		if ($own) {
			$rows[(int)$own->key] = $own;
		}
		if (Access::permits(10, $session)) {
			foreach (new MultiDnsRecoveryWait(array('state' => DnsRecoveryWait::STATE_WAITING, 'waives_factor' => true)) as $wait) {
				$rows[(int)$wait->key] = $wait;
			}
		}
		$html = '';
		foreach ($rows as $wait) {
			$html .= self::forWait($wait, (int)$wait->get('drw_usr_user_id') === $viewer);
		}
		// The earlier holder of the viewer's own recovered account: the way to the review.
		$html .= self::reviewBanner($session->get_user());
		return $html === '' ? '' : self::css() . $html;
	}

	/** The banner for the signed-in account's own wait, or ''. */
	public static function accountBanner(): string {
		$session = SessionControl::get_instance();
		$viewer = (int)$session->get_user_id();
		$wait = $viewer > 0 ? DnsRecovery::waitingFor($viewer) : null;
		if ($wait) {
			return self::css() . self::forWait($wait, true);
		}
		return $viewer > 0 ? self::reviewBanner($session->get_user()) : '';
	}

	/**
	 * The banner for the person who held a recovered account before its
	 * recovery (DnsRecovery::holderPresent()): what happened, and the way to
	 * the review. '' for every other session.
	 */
	public static function reviewBanner(?User $user): string {
		if (!DnsRecovery::holderPresent($user)) {
			return '';
		}
		$h = function ($text) { return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8'); };
		return self::css() . '<div class="jy-recovery-notice" role="alert">'
			. '<div class="jy-recovery-notice__text"><strong>This account was recovered through DNS on '
			. $h(gmdate('j F Y', DnsRecovery::recoveredAt($user))) . '.</strong> '
			. 'A new password was set and any authenticator app it had was removed. Say whether that was you.</div>'
			. '<a href="' . self::REVIEW_URL . '" class="jy-recovery-notice__action">Review the recovery</a>'
			. '</div>';
	}

	/** What an account's API answers carry while a wait runs: wait_id, until, removes_authenticator_app; or null. */
	public static function pendingFor(int $user_id): ?array {
		$wait = DnsRecovery::waitingFor($user_id);
		if (!$wait) {
			return null;
		}
		return array(
			'wait_id' => (int)$wait->key,
			'until'   => gmdate('c', $wait->time_of('drw_wait_until')),
			'removes_authenticator_app' => (bool)$wait->get('drw_waives_factor'),
		);
	}

	/**
	 * One wait's notice. Public so the wording can be tested from a row.
	 *
	 * @param bool $own the viewer is the account being recovered
	 */
	public static function forWait(DnsRecoveryWait $wait, bool $own): string {
		$h = function ($text) { return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8'); };
		$when = gmdate('j F Y, H:i', $wait->time_of('drw_wait_until')) . ' UTC';
		$waives = (bool)$wait->get('drw_waives_factor');
		if ($own) {
			$lead = 'A recovery of your account through DNS is waiting.';
			$body = 'Someone published a DNS record on your email address\'s domain. After ' . $when
				. ' they can set a new password' . ($waives ? ' and your authenticator app is removed' : '')
				. '. If that was not you, stop it.';
		} else {
			$account = '';
			try {
				$account = (string)(new User((int)$wait->get('drw_usr_user_id'), TRUE))->get('usr_email');
			} catch (Throwable $e) {
				$account = 'user ' . (int)$wait->get('drw_usr_user_id');
			}
			$lead = 'An account recovery through DNS is waiting: ' . $account . '.';
			$body = 'Whoever controls that address\'s domain can set a new password after ' . $when
				. ', and the account\'s authenticator app is removed. Your signing in stopped any that were waiting before; '
				. 'stop this one too if the account holder did not ask for it, and help them back in by hand.';
		}
		return '<div class="jy-recovery-notice" role="alert">'
			. '<div class="jy-recovery-notice__text"><strong>' . $h($lead) . '</strong> ' . $h($body) . '</div>'
			. '<form method="POST" action="' . self::CANCEL_URL . '" class="jy-recovery-notice__form">'
			. '<input type="hidden" name="wait_id" value="' . (int)$wait->key . '">'
			. '<button type="submit" class="jy-recovery-notice__action">Stop this recovery</button>'
			. '</form></div>';
	}

	private static function css(): string {
		static $sent = false;
		if ($sent) return '';
		$sent = true;
		return '<style id="jy-recovery-notice-css">'   /* jy-allow-style */
			. '.jy-recovery-notice{display:flex;align-items:center;gap:.75rem;flex-wrap:wrap;margin:0 0 1rem;padding:.75rem 1rem;border:1px solid #fca5a5;border-radius:6px;background:#fef2f2;color:#7f1d1d;font-size:.95rem}'
			. '.jy-recovery-notice__text{flex:1 1 20rem}'
			. '.jy-recovery-notice__form{display:inline;margin:0}'
			. '.jy-recovery-notice__action{display:inline-block;padding:.35rem .9rem;border:0;border-radius:4px;background:#b91c1c;color:#fff;font:inherit;font-weight:600;cursor:pointer;text-decoration:none}'
			. '</style>';
	}
}
