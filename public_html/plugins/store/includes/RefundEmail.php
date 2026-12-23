<?php
/**
 * RefundEmail - what the store tells a buyer when a refund is made here
 * (OrderItem::refund_payment()): the amount, what it was for, and what ends
 * with it, in one email. A plan that ends with the refund is in this one
 * (TierBilling::inRefundOf()), and the payment provider's own event about the
 * same refund finds it recorded and sends nothing.
 *
 * A refund made at the payment provider is told there. A plan it ends is told
 * by TierBilling.
 *
 * @version 1.0
 */
class RefundEmail {

	/**
	 * Tell the buyer of $line's order. Never throws: the refund stands whether
	 * the email goes or not.
	 *
	 * @param string $refund_id the provider's id of the refund, for the send-once key
	 * @param array  $result    what refund_payment() answers
	 * @param array  $tiers     each tier of the buyer's that ended or dropped with it, as TierBilling::settleTier() returns it
	 * @return string 'sent', or why nothing went
	 */
	public static function send(OrderItem $line, string $refund_id, array $result, array $tiers): string {
		try {
			$buyer = new User((int)$line->get_order()->get('ord_usr_user_id'), TRUE);
			if (!$buyer->key || trim((string)$buyer->get('usr_email')) === '') {
				return 'the order has no account to write to';
			}
			// A template does not escape, and a buyer's own answer is in a label.
			$text = function (string $words): string { return htmlspecialchars($words, ENT_NOQUOTES, 'UTF-8'); };
			return EmailSender::sendTemplateOnce($line, 'refund:' . ($refund_id !== '' ? $refund_id : gmdate('YmdHis')), 'order_refunded',
				(string)$buyer->get('usr_email'), array(
					'recipient'    => $buyer->export_as_array(),
					'amount'       => CurrencyHelper::money($result['refunded'], (string)Globalvars::get_instance()->get_setting('site_currency')),
					'product_name' => $text($line->buyer_label()),
					'order_id'     => (int)$line->get('odi_ord_order_id'),
					'what_ends'    => $text(ucfirst(implode(', ', self::ends($line, $result, $tiers)))),
				)) ? 'sent' : 'already sent for this refund';
		} catch (Throwable $e) {
			error_log('RefundEmail: order line #' . (int)$line->key . ': ' . $e->getMessage());
			return 'the email could not be sent';
		}
	}

	/** What ends with the refund, each as the buyer names it. */
	private static function ends(OrderItem $line, array $result, array $tiers): array {
		$ends = array();
		if ($result['cancelled']) {
			// A cancel ends every line its subscription pays for.
			foreach (SubscriptionEmails::with_siblings($line) as $one) {
				$ends[] = 'subscription to ' . $one->buyer_label();
			}
		}
		$ends = array_merge($ends, $result['ended']);
		foreach ($tiers as $change) {
			if ($change['to']) {
				$ends[] = $change['from']->get('sbt_display_name') . ' plan (you have ' . $change['to']->get('sbt_display_name') . ' instead)';
			} elseif (!$result['cancelled']) {
				$ends[] = $change['from']->get('sbt_display_name') . ' plan';
			}
		}
		return array_values(array_unique($ends));
	}
}
