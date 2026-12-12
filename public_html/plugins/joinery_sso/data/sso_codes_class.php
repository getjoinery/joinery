<?php
/**
 * SsoCode — a one-time code this site issued to send one of its people to a
 * site on its vouch list. Only the code's hash is kept. It is good once, for
 * JoinerySso::CODE_SECONDS, at that site, and only together with the proof
 * whose hash is stored beside it (specs/single_sign_on.md, The handoff).
 *
 * @version 1.0
 */
class SsoCode extends SystemBase {
	public static $prefix = 'jsc';
	public static $tablename = 'jsc_sso_codes';
	public static $access_class = 'personal';
	public static $pkey_column = 'jsc_sso_code_id';

	public static $field_specifications = array(
		'jsc_sso_code_id'     => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true, 'is_primary_key'=>true),
		'jsc_jss_sso_site_id' => array('type'=>'int8', 'is_nullable'=>false, 'required'=>true),
		'jsc_usr_user_id'     => array('type'=>'int8', 'is_nullable'=>false, 'required'=>true),
		'jsc_code_hash'       => array('type'=>'varchar(64)', 'is_nullable'=>false, 'required'=>true, 'unique'=>true),
		// base64url(sha256(proof)), as the arriving site sent it.
		'jsc_challenge'       => array('type'=>'varchar(64)', 'is_nullable'=>false, 'required'=>true),
		'jsc_expires_time'    => array('type'=>'timestamp(6)', 'is_nullable'=>false, 'required'=>true),
		'jsc_used_time'       => array('type'=>'timestamp(6)', 'is_nullable'=>true),
		'jsc_create_time'     => array('type'=>'timestamp(6)', 'default'=>'now()'),
	);

	protected static $foreign_key_actions = array(
		'jsc_jss_sso_site_id' => array('action' => 'cascade'),
		'jsc_usr_user_id'     => array('action' => 'cascade'),
	);
}

class MultiSsoCode extends SystemMultiBase {
	protected static $model_class = 'SsoCode';
}
