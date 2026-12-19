<?php
/**
 * DnsRecoveryWait - one row per DNS account recovery whose record was seen.
 *
 * A person who has lost their password, and perhaps their second factor,
 * publishes a TXT record on the domain of their account's email address
 * (DnsRecovery). The request itself is a one-time code row
 * (act_activation_codes, purpose Activation::DNS_RECOVERY). This row begins
 * when the record is first seen and holds what the wait must remember: when
 * it ends, when the record was last seen, why it stopped, and which reset
 * code finishes it.
 *
 * drw_waives_factor says which wait it is: false for the one-hour hold of an
 * account with no second factor to get past, true for the three-day wait
 * that ends with the authenticator app removed.
 *
 * Written only by DnsRecovery. See docs/account_security.md, DNS account
 * recovery.
 *
 * @version 1.0
 */
class DnsRecoveryWaitException extends SystemBaseException {}

class DnsRecoveryWait extends SystemBase {
	public static $prefix = 'drw';
	public static $tablename = 'drw_dns_recovery_waits';
	public static $access_class = 'restricted';
	public static $pkey_column = 'drw_dns_recovery_wait_id';

	const STATE_WAITING   = 'waiting';
	const STATE_COMPLETED = 'completed';
	const STATE_CANCELLED = 'cancelled';

	protected static $foreign_key_actions = array(
		'drw_usr_user_id' => array('action' => 'cascade'),
		// A request row removed by itself (an old code cleared away) leaves the
		// wait's history standing; with its account, the wait goes too.
		'drw_act_activation_code_id' => array('action' => 'null'),
	);

	public static $field_specifications = array(
		'drw_dns_recovery_wait_id'   => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true, 'is_primary_key'=>true),
		'drw_usr_user_id'            => array('type'=>'int4', 'is_nullable'=>false, 'index'=>true),
		'drw_act_activation_code_id' => array('type'=>'int8', 'is_nullable'=>true, 'index'=>true),
		'drw_waives_factor'          => array('type'=>'bool', 'is_nullable'=>false, 'default'=>false),
		'drw_state'                  => array('type'=>'varchar(16)', 'is_nullable'=>false, 'default'=>'waiting'),
		'drw_cancel_reason'          => array('type'=>'varchar(32)', 'is_nullable'=>true),
		'drw_wait_until'             => array('type'=>'timestamp(6)', 'is_nullable'=>false),
		'drw_last_confirmed_time'    => array('type'=>'timestamp(6)', 'is_nullable'=>true),
		'drw_reset_code_id'          => array('type'=>'int8', 'is_nullable'=>true),
		// The value the record carries (public: it is in DNS), kept so the hourly
		// watch can look for it. The request's stored code is derived apart.
		'drw_record_value'           => array('type'=>'varchar(96)', 'is_nullable'=>true),
		'drw_create_time'            => array('type'=>'timestamp(6)', 'default'=>'now()'),
		'drw_complete_time'          => array('type'=>'timestamp(6)', 'is_nullable'=>true),
	);

	/** Seconds since the epoch for a stored UTC time column, or 0 when it is empty. */
	public function time_of(string $column): int {
		$value = $this->get($column);
		return $value ? (int)strtotime($value . ' UTC') : 0;
	}
}

class MultiDnsRecoveryWait extends SystemMultiBase {
	protected static $model_class = 'DnsRecoveryWait';

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = [];
		if (isset($this->options['user_id'])) {
			$filters['drw_usr_user_id'] = [$this->options['user_id'], PDO::PARAM_INT];
		}
		if (isset($this->options['state'])) {
			$filters['drw_state'] = [$this->options['state'], PDO::PARAM_STR];
		}
		if (isset($this->options['activation_code_id'])) {
			$filters['drw_act_activation_code_id'] = [$this->options['activation_code_id'], PDO::PARAM_INT];
		}
		if (isset($this->options['reset_code_id'])) {
			$filters['drw_reset_code_id'] = [$this->options['reset_code_id'], PDO::PARAM_INT];
		}
		if (isset($this->options['waives_factor'])) {
			$filters['drw_waives_factor'] = $this->options['waives_factor'] ? "= TRUE" : "= FALSE";
		}
		return $this->_get_resultsv2('drw_dns_recovery_waits', $filters, $this->order_by, $only_count, $debug);
	}
}
