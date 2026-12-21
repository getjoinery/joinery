<?php
/**
 * StripeKeptId - an id a Stripe account gave us, set aside while the site's
 * keys belong to another account.
 *
 * A product, a price, a customer and a billing portal configuration each have
 * an id that only the Stripe account that made it knows. The ids in use sit on
 * the product, version and customer rows and in the portal settings. When a
 * mode's keys change to another account, StripeAccountIds moves the ids in use
 * here under the account they belong to, and puts back the ones kept for the
 * account the keys now name, so going back to an account finds its own
 * products and customers again.
 *
 * @version 1.0.0
 */
class StripeKeptIdException extends SystemBaseException {}

class StripeKeptId extends SystemBase {
	public static $prefix = 'ski';
	public static $tablename = 'ski_stripe_kept_ids';
	public static $access_class = 'money';
	public static $owner_column = false;
	public static $pkey_column = 'ski_stripe_kept_id_id';

	public static $field_specifications = array(
		'ski_stripe_kept_id_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true, 'is_primary_key'=>true),
		'ski_account_id'        => array('type'=>'varchar(64)', 'is_nullable'=>false, 'required'=>true),
		'ski_is_test'           => array('type'=>'bool', 'is_nullable'=>false, 'default'=>'false'),
		// customer, product, price or portal: a key of StripeAccountIds::PLACES.
		'ski_kind'              => array('type'=>'varchar(16)', 'is_nullable'=>false, 'required'=>true),
		// The key of the row it was on; 0 for the portal configuration, a setting.
		'ski_row_key'           => array('type'=>'int8', 'is_nullable'=>false, 'default'=>0,
			'unique_with'=>array('ski_account_id', 'ski_is_test', 'ski_kind')),
		'ski_stripe_id'         => array('type'=>'varchar(64)', 'is_nullable'=>false, 'required'=>true),
		'ski_create_time'       => array('type'=>'timestamp(6)', 'is_nullable'=>false, 'default'=>'now()'),
	);
}

class MultiStripeKeptId extends SystemMultiBase {
	protected static $model_class = 'StripeKeptId';
}
