<?php
/**
 * HostedTrialSignals — the store's subscription facts, applied to hosting.
 *
 * A hosted site's compute, mail and backups are all real things that cost
 * money, and whether they keep running is decided by one fact the store owns:
 * is the subscription paying? The store broadcasts that fact on the signal bus
 * and this listens (specs/hosted_trial_provisioning.md E5).
 *
 * Three signals, and each does exactly one thing to the clock:
 *
 *   subscription.payment_failed     start the grace period, if one is not
 *                                   already running. Not restart it: a second
 *                                   failed retry inside the same grace must not
 *                                   push the deadline out, or a card that never
 *                                   works buys unlimited hosting.
 *   subscription.payment_recovered  clear it. The customer paid; nothing is
 *                                   owed and nothing is pending.
 *   subscription.cancelled          end hosting at the same deadline a failed
 *                                   payment would. A cancellation is a decision,
 *                                   not a fault, so it gets the same wind-down
 *                                   rather than an immediate shutdown.
 *
 * The last one is said once, by the save that ended the line, and can be lost.
 * So the watch also reads the line of every running site (start_if_ended()):
 * the signal is the quick way, the line is the record.
 *
 * WHAT IT NEVER DOES IS ACT. It moves dates on a row. The shutdown, the
 * operator's deletion task and backup storage prune are HostedTrialWatch's, on its
 * own schedule — because a webhook arrives inside somebody's HTTP request, and
 * powering off a customer's machine from inside a webhook is how a retry, a
 * duplicate delivery or a provider outage becomes an outage of ours.
 *
 * A TRANSFERRED ROW IS NEVER MOVED. Handing a site to its customer's own
 * cloud account cancels its hosting subscription, and the store announces
 * that cancel like any other; acting on it would put a site we no longer
 * host into a grace period minutes after it left
 * (specs/managed_to_self_hosted_transfer.md §5 step 3).
 *
 * @version 1.10 - follow_plan_change(): a row follows its buyer to the line a plan change put in place of the one it
 *                names, so that line's failed payments and its end reach the site
 * @version 1.9 - start_if_ended(): the watch reads each running site's paying line, so an ending whose announcement was
 *                lost still starts the wind-down; a new row whose line is set to end on a later day is paid until then
 * @version 1.8 - only digits are a number of days: "3.9" is the shipped number, not 3
 * @version 1.7 - days of grace and of kept backups that are not a number are the shipped ones: "3 months" read as 3 days
 * @version 1.6 - moves the row whoever the request belongs to: a buyer's own cancel announces the end from their request
 * @version 1.5 - clear_if_paid(): the paying line is asked again before a grace period ends in a shutdown or a prune
 * @version 1.4 - a signal or a catch-up acts only when the row's line is one this site's store sold
 *                (hosting_after_purchase B14)
 * @version 1.3 - a late payment on a shut-down row clears its ready-to-remove mark (hosting_paid_launch B1)
 * @version 1.2 - catch_up(): a row opened after a cancel or a failed payment starts its wind-down then
 * @version 1.1 - a transferred row is left alone by every signal
 * @version 1.0
 */

class HostedTrialSignals {

	public static function handle_signal($signal, array $payload): void {
		$order_item_id = (int)($payload['order_item_id'] ?? 0);
		if (!$order_item_id) {
			return;
		}
		require_once(PathHelper::getIncludePath('plugins/server_manager/data/hosted_trials_class.php'));
		$trial = HostedTrial::for_order_item($order_item_id);
		if ($trial === null) {
			// Not a hosted subscription. Every other subscription on the
			// platform passes through here and this is where they stop.
			return;
		}
		$line = self::paying_line($trial);
		if ($line === null || (int)$line->key !== $order_item_id) {
			// The row names another store's line that happens to share this
			// number: the event is about somebody else's purchase.
			return;
		}

		if ((string)$trial->get('htr_state') === HostedTrial::STATE_TRANSFERRED) {
			return;
		}

		// The store announces a cancel from the request that made it, which can
		// be the buyer's own. They may cancel their line; the row is not
		// theirs to write, so what follows from the line is written here as
		// the site's own rule.
		SystemBase::rule_checked_write(function () use ($signal, $trial) {
			switch ($signal) {
				case 'subscription.payment_failed':  self::start_grace($trial, 'a payment failed'); break;
				case 'subscription.cancelled':       self::start_grace($trial, 'the subscription was cancelled'); break;
				case 'subscription.payment_recovered': self::clear_grace($trial); break;
			}
		});
	}

	/**
	 * Apply what the store already knows to a plan row that has just opened.
	 *
	 * The row opens only once the site is built, and a signal that arrived
	 * before then found no row and was dropped (handle_signal() above). The
	 * store keeps the outcome on the order line whether or not anyone was
	 * listening, so the new row reads it there: a cancelled subscription, or
	 * one whose payment is failing, starts the wind-down it would have started.
	 */
	public static function catch_up($trial): void {
		$item = self::row_line($trial);
		if ($item === null) {
			return;
		}
		if ($item->recorded_as_ended()) {
			self::start_grace($trial, 'the subscription was cancelled before the site was ready');
		}
		else if (in_array((string)$item->get('odi_subscription_status'),
				array('past_due', 'unpaid', 'incomplete', 'incomplete_expired'), true)) {
			self::start_grace($trial, 'a payment failed before the site was ready');
		}
	}

	/**
	 * Start the wind-down of a running site whose subscription the store has
	 * recorded as over, when nothing started it: the store announces an ending
	 * once, and a process that dies there, or a listener that fails, loses it.
	 * For the watch, on each pass. Only an ending counts, one the line's state
	 * says: a failed charge is tried again by the payment provider, which then
	 * says it was paid or that the subscription is over; an end date still to
	 * come is a cancel the buyer may take back, and one just passed waits for
	 * the provider's word. True when it started.
	 */
	public static function start_if_ended($trial): bool {
		if (!in_array((string)$trial->get('htr_state'), array(HostedTrial::STATE_TRIAL, HostedTrial::STATE_SUBSCRIBED), true)) {
			return false;
		}
		$line = self::row_line($trial);
		if ($line === null || !$line->recorded_as_ended()) {
			return false;
		}
		self::start_grace($trial, 'the subscription was found to have ended');
		return true;
	}

	/**
	 * Name the newer line on a row whose buyer changed plan. The change puts a
	 * new line on the same subscription and marks the old one ended; from then
	 * on every signal, and the end, is the new line's. For the watch, before
	 * anything else reads the row. True when it moved.
	 */
	public static function follow_plan_change($trial): bool {
		$named = CustomerCloudProvision::order_item((int)$trial->get('htr_external_order_item_id'));
		$line = self::paying_line($trial);
		if ($named === null || $line === null || (int)$line->key === (int)$named->key) {
			return false;
		}
		$newer = StripeHelper::replacing_line($named);
		if ($newer === null || (int)$newer->key !== (int)$line->key) {
			return false;
		}
		$trial->set('htr_external_order_item_id', (int)$line->key);
		$trial->save();
		error_log('HostedTrialSignals: hosting for provision #' . $trial->get('htr_cvp_customer_cloud_provision_id')
			. ' is paid by order line #' . (int)$line->key . ' since a plan change, not #' . (int)$named->key . '.');
		return true;
	}

	/**
	 * Begin the wind-down, once. A row already in grace, or already shut down,
	 * keeps the deadline it has.
	 */
	private static function start_grace($trial, string $because): void {
		if (in_array((string)$trial->get('htr_state'),
				array(HostedTrial::STATE_GRACE, HostedTrial::STATE_SHUTDOWN, HostedTrial::STATE_TRANSFERRED), true)) {
			return;
		}
		$now = gmdate('Y-m-d H:i:s');
		$trial->set('htr_state', HostedTrial::STATE_GRACE);
		$trial->set('htr_payment_failed_time', $now);
		$trial->set('htr_grace_ends_time', self::plus_days($now, self::grace_days()));
		// Counted from the failed payment, not from the shutdown: "your backups
		// are kept ninety days" is a promise a customer can check against the
		// day they stopped paying, and it should not move because a shutdown
		// ran late.
		$trial->set('htr_shelf_ends_time', self::plus_days($now, self::shelf_days()));
		$trial->set('htr_note', ucfirst($because) . ' on ' . $now . ' UTC.');
		$trial->save();
		error_log('HostedTrialSignals: hosting for provision #' . $trial->get('htr_cvp_customer_cloud_provision_id')
			. ' entered its grace period (' . $because . '); it ends '
			. $trial->get('htr_grace_ends_time') . ' UTC.');
	}

	/** The charge went through. Everything pending is cancelled. */
	private static function clear_grace($trial): void {
		if ((string)$trial->get('htr_state') === HostedTrial::STATE_TRANSFERRED) {
			return;
		}
		if ((string)$trial->get('htr_state') === HostedTrial::STATE_SHUTDOWN) {
			// Already off. Bringing it back is a deliberate act with a person
			// behind it — the machine may have been deleted at the provider by
			// now, and a signal cannot know that.
			// Nor is it removed while that is decided: the Remove button and
			// its alert go with the mark.
			$note = 'A payment arrived after this site was shut down; bringing it back is a manual step.';
			if ($trial->get('htr_remove_ready_time') || (string)$trial->get('htr_note') !== $note) {
				$trial->set('htr_remove_ready_time', null);
				$trial->set('htr_note', $note);
				$trial->save();
			}
			return;
		}
		$trial->set('htr_state', HostedTrial::STATE_SUBSCRIBED);
		$trial->set('htr_payment_failed_time', null);
		$trial->set('htr_grace_ends_time', null);
		$trial->set('htr_shelf_ends_time', null);
		$trial->set('htr_note', null);
		$trial->save();
	}

	/**
	 * Ask the store's record itself, before the end of a grace period costs a
	 * site anything, and clear the grace when the subscription pays. The
	 * recovery signal is the ordinary way; one that never came must not stop
	 * a site whose buyer is paying. True when it pays.
	 */
	public static function clear_if_paid($trial): bool {
		if (!self::is_paid($trial)) {
			return false;
		}
		self::clear_grace($trial);
		return true;
	}

	/**
	 * Is the subscription behind this row paying? Only a line this site's
	 * store sold, read now, whose subscription runs and is not behind on a
	 * payment. One set to end on a day still to come is paid until then, and
	 * its end starts a grace period of its own. A line that cannot be read, a
	 * status the payment provider has not given, and a price given back whole
	 * since the payment failed are not paying.
	 */
	private static function is_paid($trial): bool {
		$line = self::paying_line($trial);
		if ($line === null || !$line->get('odi_is_subscription') || $line->subscription_has_ended()
				|| !in_array((string)$line->get('odi_subscription_status'), array('active', 'trialing'), true)) {
			return false;
		}
		$back = round((float)$line->get('odi_refund_amount'), 2);
		if ($back <= 0 || $back < round((float)$line->get('odi_price'), 2)) {
			return true;
		}
		// Given back whole. An earlier month's refund says nothing of the
		// payment that failed; without both dates it counts as this one's.
		$refunded = trim((string)$line->get('odi_refund_time'));
		$failed = trim((string)$trial->get('htr_payment_failed_time'));
		return $refunded !== '' && $failed !== '' && strtotime($refunded . ' UTC') < strtotime($failed . ' UTC');
	}

	/**
	 * paying_line(), when it is the line the row names. The store lives on
	 * another site in some deployments; a line id from there is never read as
	 * one of ours.
	 */
	private static function row_line($trial): ?OrderItem {
		$line = self::paying_line($trial);
		return $line !== null && (int)$line->key === (int)$trial->get('htr_external_order_item_id') ? $line : null;
	}

	/**
	 * The line this row's site is paid by, when this site's store sold it
	 * (CustomerCloudProvision::paying_line); null otherwise.
	 */
	private static function paying_line($trial): ?OrderItem {
		$provision = new CustomerCloudProvision((int)$trial->get('htr_cvp_customer_cloud_provision_id'), TRUE);
		return $provision->key ? $provision->paying_line() : null;
	}

	private static function plus_days(string $from, int $days): string {
		return gmdate('Y-m-d H:i:s', strtotime($from . ' UTC') + ($days * 86400));
	}

	public static function grace_days(): int {
		return self::days('server_manager_hosted_grace_days', 30);
	}

	public static function shelf_days(): int {
		return self::days('server_manager_hosted_shelf_days', 90);
	}

	/** A setting's whole number of days, or the shipped one when it is blank, 0 or not a number: a site stops, or its backups go, at the end of them. */
	private static function days(string $name, int $shipped): int {
		return LibraryFunctions::whole_number(Globalvars::get_instance()->get_setting($name, true, true), $shipped, 1);
	}
}
