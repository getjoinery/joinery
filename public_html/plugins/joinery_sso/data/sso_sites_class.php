<?php
/**
 * SsoSite — another Joinery site this site has a single sign-on relationship
 * with, on one of two lists (specs/single_sign_on.md):
 *
 *   vouch:  this site signs its own people in to that site;
 *   accept: this site accepts people who signed in at that site.
 *
 * A row is an address and nothing else: neither site holds a secret for the
 * other. A site may be on both lists, as two rows.
 *
 * @version 1.0
 */
class SsoSite extends SystemBase {
	public static $prefix = 'jss';
	public static $tablename = 'jss_sso_sites';
	public static $access_class = 'config';
	public static $pkey_column = 'jss_sso_site_id';

	const ROLE_VOUCH  = 'vouch';
	const ROLE_ACCEPT = 'accept';

	public static $field_specifications = array(
		'jss_sso_site_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true, 'is_primary_key'=>true),
		// https://host or https://host:port, lower case, no path (JoinerySso::normalizeAddress()).
		'jss_address'     => array('type'=>'varchar(255)', 'is_nullable'=>false, 'required'=>true, 'unique_with'=>array('jss_role')),
		'jss_role'        => array('type'=>'varchar(16)', 'is_nullable'=>false, 'required'=>true),
		'jss_create_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
	);

	/** The address without its scheme, for a button or a sentence. */
	public function host(): string {
		return (string)preg_replace('#^https://#', '', (string)$this->get('jss_address'));
	}
}

class MultiSsoSite extends SystemMultiBase {
	protected static $model_class = 'SsoSite';
}
