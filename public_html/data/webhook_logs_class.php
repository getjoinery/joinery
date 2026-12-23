<?php
require_once(__DIR__ . '/../includes/PathHelper.php');

require_once(PathHelper::getIncludePath('includes/SystemBase.php'));

class WebhookLogException extends SystemBaseException {}

class WebhookLog extends SystemBase {
	public static $prefix = 'wbh';
	public static $tablename = 'wbh_webhook_logs';
	public static $access_class = 'restricted';
	public static $pkey_column = 'wbh_webhook_log_id';

	public static $field_specifications = array(
		'wbh_webhook_log_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
		'wbh_provider' => array('type'=>'varchar(50)', 'is_nullable'=>false),
		'wbh_event_type' => array('type'=>'varchar(100)', 'is_nullable'=>false),
		'wbh_event_id' => array('type'=>'varchar(255)', 'is_nullable'=>true, 'index'=>true),
		'wbh_payload' => array('type'=>'jsonb', 'is_nullable'=>true),
		'wbh_processed' => array('type'=>'bool', 'is_nullable'=>false, 'default'=>true),
		'wbh_error_message' => array('type'=>'text', 'is_nullable'=>true),
		'wbh_create_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
	);

	/**
	 * Has this event been handled already (idempotency check)? One whose
	 * handling failed has not: its endpoint answered 500, so the provider
	 * sends it again, and that run handles it.
	 * @param string $event_id The provider's event ID
	 * @return bool True if already processed
	 */
	public static function isDuplicate($event_id) {
		if (!$event_id) return false;
		return (new MultiWebhookLog(array('wbh_event_id' => $event_id, 'wbh_processed' => true)))->count_all() > 0;
	}

	/** The row of an earlier try at this event that failed, or null when there was none. */
	public static function failedTry($event_id): ?WebhookLog {
		if (!$event_id) return null;
		return (new MultiWebhookLog(array('wbh_event_id' => $event_id, 'wbh_processed' => false),
			array('wbh_webhook_log_id' => 'ASC')))->first();
	}

	/**
	 * Events come in no fixed order: one can be handled hours after it was
	 * made, late the first time or sent again after its handling failed. Has a
	 * newer event of $types about the same thing been handled already? Then
	 * what this one says is out of date, and acting on it would undo the newer
	 * one (a paid invoice unpaid again).
	 *
	 * Newer is by the provider's own times ($when, and the 'event_time' each
	 * endpoint keeps in the payload it logs). Where one of the two is not known
	 * or both are the same second, an event sent again is older than whatever
	 * arrived after its first try, and nothing more can be said.
	 *
	 * @param string   $event_id the provider's id of the event being handled
	 * @param string   $about    the id of what it is about: a Stripe object's,
	 *                           a PayPal resource's, an App Store original transaction's
	 * @param string[] $types    the event types that overtake it, with any subtype
	 * @param int|null $when     when the provider made this event (Unix seconds), null when it does not say
	 */
	public static function overtaken($event_id, string $about, array $types, ?int $when = null): bool {
		if ($about === '' || !$types) {
			return false;
		}
		$first = self::failedTry($event_id);
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			"SELECT COUNT(*) FROM wbh_webhook_logs
			  WHERE wbh_processed = TRUE
			    AND (" . implode(' OR ', array_fill(0, count($types), "wbh_event_type = ? OR wbh_event_type LIKE ? || '.%'")) . ")
			    AND ? IN (wbh_payload->>'id', wbh_payload#>>'{resource,id}', wbh_payload->>'originalTransactionId')
			    AND CASE WHEN (wbh_payload->>'event_time')::bigint <> ?::bigint
			             THEN (wbh_payload->>'event_time')::bigint > ?::bigint
			             ELSE wbh_webhook_log_id > ?::bigint END");
		$values = array();
		foreach ($types as $type) {
			array_push($values, $type, $type);
		}
		array_push($values, $about, $when, $when, $first ? (int)$first->key : null);
		$q->execute($values);
		return (int)$q->fetchColumn() > 0;
	}

	/**
	 * Log a webhook event. One row an event: a second try at one that failed
	 * writes its outcome on the row the first try left.
	 * @param string $provider 'stripe' or 'paypal'
	 * @param string $event_type The event type string
	 * @param string|null $event_id The provider's unique event ID
	 * @param mixed $payload The raw webhook payload (will be json_encoded if not string), with the provider's own time
	 *                       for the event under 'event_time' (Unix seconds) where it gives one: overtaken() reads it
	 * @param bool $processed Whether the event was successfully processed
	 * @param string|null $error_message Error message if processing failed
	 * @return WebhookLog The created log entry
	 */
	public static function logEvent($provider, $event_type, $event_id = null, $payload = null, $processed = true, $error_message = null) {
		$log = self::failedTry($event_id) ?: new WebhookLog(NULL);
		$log->set('wbh_provider', $provider);
		$log->set('wbh_event_type', $event_type);
		$log->set('wbh_event_id', $event_id);
		if ($payload !== null) {
			$log->set('wbh_payload', is_string($payload) ? $payload : json_encode($payload));
		}
		$log->set('wbh_processed', $processed);
		$log->set('wbh_error_message', $error_message);
		$log->save();
		return $log;
	}
}

class MultiWebhookLog extends SystemMultiBase {
	protected static $model_class = 'WebhookLog';

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = [];

		if (isset($this->options['wbh_provider'])) {
			$filters['wbh_provider'] = [$this->options['wbh_provider'], PDO::PARAM_STR];
		}

		if (isset($this->options['wbh_event_type'])) {
			$filters['wbh_event_type'] = [$this->options['wbh_event_type'], PDO::PARAM_STR];
		}

		if (isset($this->options['wbh_event_id'])) {
			$filters['wbh_event_id'] = [$this->options['wbh_event_id'], PDO::PARAM_STR];
		}

		if (isset($this->options['wbh_processed'])) {
			if ($this->options['wbh_processed'] === true) {
				$filters['wbh_processed'] = '= TRUE';
			} elseif ($this->options['wbh_processed'] === false) {
				$filters['wbh_processed'] = '= FALSE';
			}
		}

		$sorts = [];
		if (!empty($this->order_by)) {
			$sorts = $this->order_by;
		}

		return $this->_get_resultsv2('wbh_webhook_logs', $filters, $sorts, $only_count, $debug);
	}
}
?>
