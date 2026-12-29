<?php
/**
 * SignField - a box on a page that one signer fills (snf_sign_fields).
 *
 * Position and size are points from the page's top-left corner as displayed:
 * the same space PdfWriter's marks use (docs/pdf_writer.md), so a box becomes
 * a mark with no arithmetic.
 *
 * A box comes off a draft with a permanent delete, which this model puts at
 * level 8 and refuses once the request has been sent.
 *
 * @version 1.1.0 - the date and time box
 */
class SignField extends SystemBase {

	const SIGNATURE = 'signature';
	const INITIALS  = 'initials';
	const DATE      = 'date';
	const DATETIME  = 'datetime';
	const NAME      = 'name';
	const TEXT      = 'text';
	const CHECKBOX  = 'checkbox';
	const KINDS     = array(self::SIGNATURE, self::INITIALS, self::DATE, self::DATETIME, self::NAME, self::TEXT, self::CHECKBOX);

	const SIZE_MIN = 8;
	const SIZE_MAX = 14;
	const SIZE_DEFAULT = 10;

	public static $prefix = 'snf';
	public static $tablename = 'snf_sign_fields';
	public static $pkey_column = 'snf_sign_field_id';
	public static $access_class = 'personal';
	public static $read_permission = 8;
	public static $permanent_delete_permission = 8;
	public static $owner_column = false;

	public static $field_specifications = array(
		'snf_sign_field_id'       => array('type' => 'int8', 'is_nullable' => false, 'serial' => true, 'is_primary_key' => true),
		'snf_snr_sign_request_id' => array('type' => 'int8', 'is_nullable' => false, 'required' => true, 'index' => true),
		'snf_sns_sign_signer_id'  => array('type' => 'int8', 'is_nullable' => false, 'required' => true, 'index' => true),
		'snf_kind'                => array('type' => 'varchar(10)', 'is_nullable' => false, 'default' => self::SIGNATURE,
			'allowed_values' => self::KINDS),
		'snf_page'                => array('type' => 'int4', 'is_nullable' => false, 'default' => 1),
		'snf_x'                   => array('type' => 'numeric(9,2)', 'is_nullable' => false, 'default' => 0),
		'snf_y'                   => array('type' => 'numeric(9,2)', 'is_nullable' => false, 'default' => 0),
		'snf_w'                   => array('type' => 'numeric(9,2)', 'is_nullable' => false, 'default' => 0),
		'snf_h'                   => array('type' => 'numeric(9,2)', 'is_nullable' => false, 'default' => 0),
		'snf_required'            => array('type' => 'bool', 'is_nullable' => false, 'default' => true),
		'snf_label'               => array('type' => 'varchar(80)', 'is_nullable' => true),
		'snf_size'                => array('type' => 'int4', 'is_nullable' => false, 'default' => self::SIZE_DEFAULT),
		// What the signer entered. Empty for signature and initials: the image is on the signer.
		'snf_value'               => array('type' => 'text', 'is_nullable' => true),
	);

	protected static $foreign_key_actions = array(
		'snf_snr_sign_request_id' => array('action' => 'cascade'),
		'snf_sns_sign_signer_id'  => array('action' => 'cascade'),
	);

	/** Whether the box is filled with an image the signer adopted, not a typed value. */
	public function isImage(): bool {
		return in_array((string)$this->get('snf_kind'), array(self::SIGNATURE, self::INITIALS), true);
	}

	/**
	 * The most characters a typed value may have: a text mark is one line and
	 * the writer cannot measure text, so the box's width and the text size
	 * decide.
	 */
	public function maxLength(): int {
		$size = max(self::SIZE_MIN, min(self::SIZE_MAX, (int)$this->get('snf_size')));
		return max(1, (int)floor((float)$this->get('snf_w') / (0.5 * $size)));
	}

	/** Taking a box off a request: only while it is a draft. */
	public function permanent_delete($debug = false) {
		if (!$debug) SignRequest::assertDraft((int)$this->get('snf_snr_sign_request_id'), 'A box cannot be removed once the request has been sent.');
		return parent::permanent_delete($debug);
	}
}

class MultiSignField extends SystemMultiBase {
	protected static $model_class = 'SignField';
}
