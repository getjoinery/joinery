<?php
/**
 * SsoIdentity — the name this site gives one of its own accounts when it
 * vouches for it to another site: random, made the first time the account is
 * sent anywhere, and never the account's row number.
 *
 * Other sites link their local account to this value. A row number would be
 * handed to a different person by a site rebuilt at the same address, or
 * restored from a backup older than its newest sign-ups; a random value such
 * a site cannot reproduce (specs/single_sign_on.md).
 *
 * @version 1.0
 */
class SsoIdentity extends SystemBase {
	public static $prefix = 'jsi';
	public static $tablename = 'jsi_sso_identities';
	public static $access_class = 'personal';
	public static $pkey_column = 'jsi_sso_identity_id';

	public static $field_specifications = array(
		'jsi_sso_identity_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true, 'is_primary_key'=>true),
		'jsi_usr_user_id'     => array('type'=>'int8', 'is_nullable'=>false, 'required'=>true, 'unique'=>true),
		'jsi_identifier'      => array('type'=>'varchar(64)', 'is_nullable'=>false, 'required'=>true, 'unique'=>true),
		'jsi_create_time'     => array('type'=>'timestamp(6)', 'default'=>'now()'),
	);

	protected static $foreign_key_actions = array(
		'jsi_usr_user_id' => array('action' => 'cascade'),
	);
}

class MultiSsoIdentity extends SystemMultiBase {
	protected static $model_class = 'SsoIdentity';
}
