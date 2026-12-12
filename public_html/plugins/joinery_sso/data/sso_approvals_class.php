<?php
/**
 * SsoApproval — a person pressed Continue once for a site on the vouch list,
 * agreeing that it is told their name and email. Later arrivals at that site
 * pass straight through (specs/single_sign_on.md).
 *
 * @version 1.0
 */
class SsoApproval extends SystemBase {
	public static $prefix = 'jsa';
	public static $tablename = 'jsa_sso_approvals';
	public static $access_class = 'personal';
	public static $pkey_column = 'jsa_sso_approval_id';

	public static $field_specifications = array(
		'jsa_sso_approval_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true, 'is_primary_key'=>true),
		'jsa_usr_user_id'     => array('type'=>'int8', 'is_nullable'=>false, 'required'=>true, 'unique_with'=>array('jsa_jss_sso_site_id')),
		'jsa_jss_sso_site_id' => array('type'=>'int8', 'is_nullable'=>false, 'required'=>true),
		'jsa_create_time'     => array('type'=>'timestamp(6)', 'default'=>'now()'),
	);

	protected static $foreign_key_actions = array(
		'jsa_usr_user_id'     => array('action' => 'cascade'),
		'jsa_jss_sso_site_id' => array('action' => 'cascade'),
	);
}

class MultiSsoApproval extends SystemMultiBase {
	protected static $model_class = 'SsoApproval';
}
