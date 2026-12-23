<?php
// PathHelper is already loaded by the time this file is included

require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/SingleRowAccessor.php'));
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));
require_once(PathHelper::getIncludePath('includes/Validator.php'));

class SdScheduledBlockRuleException extends SystemBaseException {}

class SdScheduledBlockRule extends SystemBase {

	public static $prefix = 'sbr';
	public static $tablename = 'sbr_scheduled_block_rules';
	public static $access_class = 'config';
	public static $pkey_column = 'sbr_scheduled_block_rule_id';

	protected static $foreign_key_actions = array(
		'sbr_sdb_scheduled_block_id' => array('action' => 'cascade'),
	);

	public static $field_specifications = array(
	    'sbr_scheduled_block_rule_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
	    'sbr_sdb_scheduled_block_id' => array('type'=>'int4'),
	    'sbr_hostname' => array('type'=>'varchar(128)'),
	    'sbr_is_active' => array('type'=>'int2'),
	    'sbr_action' => array('type'=>'int2'),
	    // Connection-level enforcement flag for client tunnel/VPN layers.
	    // The DNS resolver ignores this column.
	    'sbr_hard_block' => array('type'=>'int2', 'default'=>0),
	);

	/**
	 * The hostname in what a member typed or pasted, as the resolver compares it:
	 * lower case, with no address around it and no trailing dot. '' when it holds
	 * no usable one.
	 */
	public static function clean_hostname($text): string {
		$url = 'http://' . preg_replace('/^https?:\/\//i', '', trim((string)$text));
		if (!filter_var($url, FILTER_VALIDATE_URL)) {
			return '';
		}
		$host = strtolower(rtrim((string)parse_url($url, PHP_URL_HOST), '.'));
		return preg_match('/^([a-z0-9-]+\.)+[a-z]{2,}$/', $host) === 1 ? $host : '';
	}

	/** A rule of a block is the block's device owner's (SdScheduledBlock::ownerOfBlock()). */
	public function access_owner_is($user_id): bool {
		return (int)$user_id > 0
			&& SdScheduledBlock::ownerOfBlock((int)$this->access_stored('sbr_sdb_scheduled_block_id')) === (int)$user_id;
	}

}

class MultiSdScheduledBlockRule extends SystemMultiBase {
	protected static $model_class = 'SdScheduledBlockRule';

	protected function getMultiResults($only_count = false, $debug = false) {
        $filters = [];

        if (isset($this->options['block_id'])) {
            $filters['sbr_sdb_scheduled_block_id'] = [$this->options['block_id'], PDO::PARAM_INT];
        }

        if (isset($this->options['active'])) {
            $filters['sbr_is_active'] = $this->options['active'] ? "= 1" : "= 0";
        }

        if (isset($this->options['action'])) {
            $filters['sbr_action'] = [$this->options['action'], PDO::PARAM_INT];
        }

        if (isset($this->options['hard_block'])) {
            $filters['sbr_hard_block'] = $this->options['hard_block'] ? "= 1" : "= 0";
        }

        return $this->_get_resultsv2('sbr_scheduled_block_rules', $filters, $this->order_by, $only_count, $debug);
    }

}

?>
