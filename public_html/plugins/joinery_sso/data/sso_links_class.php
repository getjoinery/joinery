<?php
/**
 * SsoLink — a local account whose home is another site: the person signs in
 * there and arrives here. The link is the home site's address and the random
 * name that site gives the account (SsoIdentity there), so a changed email on
 * either side does not break it, and a home site rebuilt or restored from an
 * old backup cannot hand the link to someone else.
 *
 * An account has one home, so it holds at most one link, and an account that
 * holds one is never vouched for onward (specs/single_sign_on.md).
 *
 * The link names the home site by address, not by its SsoSite row: taking a
 * site off the accept list stops arrivals and keeps who came from where.
 *
 * @version 1.0
 */
class SsoLink extends SystemBase {
	public static $prefix = 'jsl';
	public static $tablename = 'jsl_sso_links';
	public static $access_class = 'personal';
	public static $pkey_column = 'jsl_sso_link_id';

	public static $field_specifications = array(
		'jsl_sso_link_id'       => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true, 'is_primary_key'=>true),
		'jsl_usr_user_id'       => array('type'=>'int8', 'is_nullable'=>false, 'required'=>true, 'unique'=>true),
		'jsl_home_address'      => array('type'=>'varchar(255)', 'is_nullable'=>false, 'required'=>true, 'unique_with'=>array('jsl_home_identifier')),
		// The name the home site gives the account: never its row number there.
		'jsl_home_identifier'   => array('type'=>'varchar(64)', 'is_nullable'=>false, 'required'=>true),
		'jsl_last_arrival_time' => array('type'=>'timestamp(6)', 'is_nullable'=>true),
		'jsl_create_time'       => array('type'=>'timestamp(6)', 'default'=>'now()'),
	);

	protected static $foreign_key_actions = array(
		'jsl_usr_user_id' => array('action' => 'cascade'),
	);
}

class MultiSsoLink extends SystemMultiBase {
	protected static $model_class = 'SsoLink';
}
