<?php
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));

class BookingException extends SystemBaseException {}

/**
 * Booking — one confirmed (or held) appointment against a booking type.
 *
 * `bkn_usr_user_id_booked` is the host (whose schedule the slot came from);
 * `bkn_usr_user_id_client` is the invitee. Invitee self-service (cancel /
 * reschedule) is authorized by the random `bkn_action_token`, not a login.
 * External-provider bookings carry their provider id in `bkn_external_uri`.
 *
 * @version 1.6 - an invitee time zone nobody knows is refused
 * @version 1.5 - the campaign words of a booking's link are marked for the AI as a visitor's
 * @version 1.4 - can_cancel(): only a booking that is still booked can be cancelled
 * @version 1.3 - manage_url(): the invitee's manage page, /book/manage, at the book area's word
 * @version 1.2 - a filter that carries a value binds it (SqlCondition); no value is joined into a condition
 * @version 1.1 - the type key is bkn_bty_booking_type_id (BookingType is bty), which
 *   the convention resolves on its own — no source_class override
 */
class Booking extends SystemBase {

	public static $prefix = 'bkn';
	public static $tablename = 'bkn_bookings';
	public static $access_class = 'personal';
	// The host owns a booking; the invitee acts through the action token, not auth.
	public static $owner_column = 'bkn_usr_user_id_booked';
	public static $pkey_column = 'bkn_booking_id';

	protected static $foreign_key_actions = [
		'bkn_bty_booking_type_id' => ['action' => 'prevent', 'message' => 'bookings of this type exist'],
		'bkn_usr_user_id_booked' => ['action' => 'set_value', 'value' => User::USER_DELETED],
		'bkn_usr_user_id_client' => ['action' => 'set_value', 'value' => User::USER_DELETED],
		'bkn_pro_product_id' => ['action' => 'null'],
	];

	public static $ai_readable        = true;
	public static $ai_owner_field     = ['bkn_usr_user_id_booked', 'bkn_usr_user_id_client']; // a member sees bookings where they are host or client
	public static $ai_description     = 'Time-slot bookings: appointments booked against a booking type.';
	public static $ai_excluded_fields = ['bkn_action_token'];
	public static $ai_untrusted_fields = ['bkn_notes', 'bkn_cancel_reason', 'bkn_external_uri',
		'bkn_utm_source', 'bkn_utm_medium', 'bkn_utm_campaign', 'bkn_utm_content', 'bkn_utm_term'];

	const BOOKING_STATUS_CREATED = 0;          // pending hold (paid flow) — slot reserved, not confirmed
	const BOOKING_STATUS_BOOKED = 1;
	const BOOKING_STATUS_COMPLETED = 2;
	const BOOKING_STATUS_CANCELED = 3;
	const BOOKING_STATUS_NEEDS_ATTENTION = 4;  // paid booking whose slot was lost during checkout

	public static $field_specifications = array(
	    'bkn_booking_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
	    'bkn_provider' => array('type'=>'varchar(32)', 'default'=>'native'),
	    'bkn_external_uri' => array('type'=>'varchar(255)'),
	    'bkn_bty_booking_type_id' => array('type'=>'int8'),
	    'bkn_usr_user_id_booked' => array('type'=>'int8'),   // host
	    'bkn_usr_user_id_client' => array('type'=>'int8'),   // invitee
	    'bkn_pro_product_id' => array('type'=>'int4'),
	    'bkn_notes' => array('type'=>'text'),
	    'bkn_start_time' => array('type'=>'timestamp(6)'),
	    'bkn_end_time' => array('type'=>'timestamp(6)'),
	    'bkn_start_time_local' => array('type'=>'timestamp(6)', 'is_nullable'=>true),
	    'bkn_end_time_local' => array('type'=>'timestamp(6)', 'is_nullable'=>true),
	    'bkn_tzdata_version' => array('type'=>'varchar(10)', 'is_nullable'=>true),
	    'bkn_status' => array('type'=>'int4', 'zero_on_create'=>true),
	    'bkn_location' => array('type'=>'text'),
	    'bkn_invitee_timezone' => array('type'=>'varchar(64)', 'validation'=>array('time_zone'=>true)),
	    'bkn_action_token' => array('access_class' => 'restricted', 'type'=>'varchar(64)'),
	    'bkn_hold_expires_time' => array('type'=>'timestamp(6)'),
	    'bkn_canceled_by' => array('type'=>'varchar(16)'),   // invitee | host | admin | system
	    'bkn_cancel_reason' => array('type'=>'text'),
	    'bkn_is_no_show' => array('type'=>'bool', 'default'=>false),
	    'bkn_utm_source' => array('type'=>'varchar(255)'),
	    'bkn_utm_medium' => array('type'=>'varchar(255)'),
	    'bkn_utm_campaign' => array('type'=>'varchar(255)'),
	    'bkn_utm_content' => array('type'=>'varchar(255)'),
	    'bkn_utm_term' => array('type'=>'varchar(255)'),
	    'bkn_create_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
	    'bkn_delete_time' => array('type'=>'timestamp(6)'),
	    'bkn_update_time' => array('type'=>'timestamp(6)'),
	);

	public static $field_constraints = array();

	/** A high-entropy, URL-safe token for invitee cancel/reschedule links. */
	static function make_action_token() {
		return bin2hex(random_bytes(20));
	}

	/** Resolve a booking by its invitee action token. */
	/**
	 * The invitee's manage page for this booking (/book/manage?token=...), at
	 * the word the site gave the book area.
	 *
	 * @param array $extra More query values (canceled, rescheduled)
	 */
	function manage_url(bool $absolute = false, array $extra = array()): string {
		return (string)PluginHelper::url('bookings', 'book', 'manage',
			array('token' => $this->get('bkn_action_token')) + $extra, $absolute);
	}

	static function GetByToken($token) {
		if (!$token) { return false; }
		$results = new MultiBooking(array('action_token' => $token, 'deleted' => false));
		$results->load();
		return count($results) ? $results->get(0) : false;
	}

	/** Resolve a booking by an external provider's URI (idempotent webhook ingestion). */
	static function GetByExternalUri($uri) {
		if (!$uri) { return false; }
		$results = new MultiBooking(array('external_uri' => $uri, 'deleted' => false));
		$results->load();
		return count($results) ? $results->get(0) : false;
	}

	function is_active_booking() {
		$s = (int)$this->get('bkn_status');
		return $s === self::BOOKING_STATUS_BOOKED || $s === self::BOOKING_STATUS_CREATED;
	}

	/** Whether the host or an admin may cancel this: one still booked, not one cancelled, held or completed. */
	function can_cancel(): bool {
		return (int)$this->get('bkn_status') === self::BOOKING_STATUS_BOOKED;
	}

	/**
	 * Whether this row occupies the host's time right now: a confirmed booking,
	 * or a paid hold whose expiry is still in the future. Slot availability and
	 * the per-day/per-week caps both answer through this one predicate, so they
	 * cannot drift into disagreeing about what a hold is.
	 */
	function occupies_host_time() {
		$s = (int)$this->get('bkn_status');
		if ($s === self::BOOKING_STATUS_BOOKED) { return true; }
		if ($s === self::BOOKING_STATUS_CREATED) {
			$exp = $this->get('bkn_hold_expires_time');
			return $exp && $exp > gmdate('Y-m-d H:i:s');
		}
		return false;
	}

}

class MultiBooking extends SystemMultiBase {
	protected static $model_class = 'Booking';

	protected function getMultiResults($only_count = false, $debug = false) {
        $filters = [];

        if (isset($this->options['user_id_client'])) {
            $filters['bkn_usr_user_id_client'] = [$this->options['user_id_client'], PDO::PARAM_INT];
        }

        if (isset($this->options['user_id_booked'])) {
            $filters['bkn_usr_user_id_booked'] = [$this->options['user_id_booked'], PDO::PARAM_INT];
        }

        if (isset($this->options['booking_type_id'])) {
            $filters['bkn_bty_booking_type_id'] = [$this->options['booking_type_id'], PDO::PARAM_INT];
        }

        if (isset($this->options['product_id'])) {
            $filters['bkn_pro_product_id'] = [$this->options['product_id'], PDO::PARAM_INT];
        }

        if (isset($this->options['status'])) {
            $filters['bkn_status'] = [$this->options['status'], PDO::PARAM_INT];
        }

        if (isset($this->options['action_token'])) {
            $filters['bkn_action_token'] = [$this->options['action_token'], PDO::PARAM_STR];
        }

        if (isset($this->options['external_uri'])) {
            $filters['bkn_external_uri'] = [$this->options['external_uri'], PDO::PARAM_STR];
        }

        if (isset($this->options['start_after'])) {
            $filters['bkn_start_time'] = SqlCondition::bind('>= ?', (string)$this->options['start_after']);
        }


        return $this->_get_resultsv2('bkn_bookings', $filters, $this->order_by, $only_count, $debug);
    }

}
