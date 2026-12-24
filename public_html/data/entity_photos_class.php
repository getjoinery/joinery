<?php
/**
 * EntityPhoto - Polymorphic photo association for any entity type
 *
 * Links fil_files records to entities (users, events, locations, etc.)
 * via entity_type + entity_id pattern. Supports ordering, primary flag,
 * and captions.
 *
 * @version 1.2.2 - delete_with(): a record deleted for good takes its photo links along; every model with photos deletes through it
 * @version 1.2.1 - a photo saved or removed drops the kept copies of its record's pages (kept_page_roots)
 * @version 1.2.0 - fileOfPhotoFor(): the one check every set_primary_photo() asks; a photo is the thing's own or refused
 * @version 1.1.0 - access_owner_is(): a user's own photo, and a photo of a file they uploaded, are theirs
 * @version 1.0.0
 * @see /specs/pictures_refactor_spec.md
 */

require_once(PathHelper::getIncludePath('includes/SystemBase.php'));
require_once(PathHelper::getIncludePath('data/files_class.php'));

class EntityPhoto extends SystemBase {
	public static $prefix = 'eph';
	public static $tablename = 'eph_entity_photos';
	public static $access_class = 'content';
	public static $pkey_column = 'eph_entity_photo_id';

	protected static $foreign_key_actions = array(
		'eph_fil_file_id' => array('action' => 'cascade'),
	);

	// AI auto-discovery (read)
	public static $ai_readable        = true;
	public static $ai_description     = 'Photos attached to events, locations, products, and other entities.';
	public static $ai_excluded_fields = [];
	public static $ai_untrusted_fields = ['eph_caption'];

	public static $field_specifications = array(
		'eph_entity_photo_id' => array('type'=>'int4', 'is_nullable'=>false, 'serial'=>true),
		'eph_entity_type' => array('type'=>'varchar(50)', 'is_nullable'=>false, 'required'=>true),
		'eph_entity_id' => array('type'=>'int4', 'is_nullable'=>false, 'required'=>true),
		'eph_fil_file_id' => array('type'=>'int4', 'is_nullable'=>false, 'required'=>true, 'unique_with'=>array('eph_entity_type', 'eph_entity_id')),
		'eph_sort_order' => array('type'=>'int2', 'default'=>0),
		'eph_caption' => array('type'=>'varchar(255)'),
		'eph_create_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
		'eph_delete_time' => array('type'=>'timestamp(6)'),
	);

	/**
	 * Whose photo row this is (the owner rule, docs/permissions.md § Models):
	 * a user's own photo is theirs, and so is a saved photo of a file they
	 * uploaded, the same two rights the photos endpoint grants a member. A saved
	 * row's stored values decide, not ones set() gave it in this request. Your
	 * own file does not make a NEW photo of someone else's thing yours: attaching
	 * to it is that thing's owner's or staff's to decide.
	 */
	public function access_owner_is($user_id): bool {
		$user_id = (int)$user_id;
		if ($user_id <= 0) {
			return false;
		}
		if ($this->access_stored('eph_entity_type') === 'user' && (int)$this->access_stored('eph_entity_id') === $user_id) {
			return true;
		}
		$file_id = (int)$this->access_stored('eph_fil_file_id');
		if ($this->key !== NULL && $file_id > 0) {
			$file = new File($file_id, TRUE);
			return $file->key && (int)$file->get('fil_usr_user_id') === $user_id;
		}
		return false;
	}

	/**
	 * The file of one of a thing's own photos, for making that photo its
	 * primary one: every set_primary_photo() asks here, so a photo id names
	 * a live photo of that very thing (a user, an event, a product) or is
	 * refused. Without it any photo id would do, and one thing's picture
	 * could be pointed at another's file.
	 *
	 * @throws SystemDisplayablePermanentError when the photo is not that thing's
	 */
	public static function fileOfPhotoFor($photo_id, string $entity_type, $entity_id): int {
		$refusal = 'That photo is not one of this ' . str_replace('_', ' ', $entity_type) . '\'s photos.';
		try {
			$photo = new EntityPhoto((int)$photo_id, TRUE);
		} catch (Exception $e) {
			throw new SystemDisplayablePermanentError($refusal);
		}
		if (!$photo->key || (int)$entity_id <= 0 || $photo->get('eph_delete_time')
				|| $photo->get('eph_entity_type') !== $entity_type
				|| (int)$photo->get('eph_entity_id') !== (int)$entity_id) {
			throw new SystemDisplayablePermanentError($refusal);
		}
		return (int)$photo->get('eph_fil_file_id');
	}

	/**
	 * Delete a record for good ($delete, which asks the record's own rule) and
	 * its photo links with it, as one write. Each model that holds photos
	 * deletes through this. The pictures stay in the file library.
	 *
	 * @return mixed what $delete returned
	 */
	public static function delete_with(string $entity_type, $entity_id, callable $delete, $debug = false) {
		if (!$entity_id || $debug) {
			return $delete();
		}
		return DbConnector::transaction(function () use ($entity_type, $entity_id, $delete) {
			$done = $delete();
			self::rule_checked_write(function () use ($entity_type, $entity_id) {
				foreach (new MultiEntityPhoto(array('entity_type' => $entity_type, 'entity_id' => (int)$entity_id)) as $photo) {
					$photo->permanent_delete();
				}
			});
			return $done;
		});
	}

	/** A photo has no page of its own: it stands on its record's. */
	public function kept_page_roots(): array {
		$map = EntityPhotoRegistry::get((string)$this->get('eph_entity_type'));
		return $map ? (new $map['class'](NULL))->kept_page_roots() : array();
	}

	/**
	 * Override save to enforce per-entity-type photo limits and validate file exists
	 */
	function save($debug = false) {
		// Validate file exists
		$file_id = $this->get('eph_fil_file_id');
		if ($file_id && !$this->key) {
			// Only check on insert
			if (!File::check_if_exists($file_id)) {
				throw new DisplayableUserException('The specified file does not exist.');
			}
		}

		// Enforce photo limit on insert
		if (!$this->key) {
			$entity_type = $this->get('eph_entity_type');
			$entity_id = $this->get('eph_entity_id');

			$settings = Globalvars::get_instance();
			$limits_json = $settings->get_setting('max_entity_photos', true, true);
			if ($limits_json) {
				$limits = json_decode($limits_json, true);
				if (is_array($limits) && $entity_type !== null && isset($limits[$entity_type])) {
					$max = (int) $limits[$entity_type];

					// Check current count
					$existing = new MultiEntityPhoto(
						['entity_type' => $entity_type, 'entity_id' => $entity_id, 'deleted' => false]
					);
					$count = $existing->count_all();

					if ($count >= $max) {
						// Allow admins to bypass
						$session = SessionControl::get_instance();
						if (!$session->is_logged_in() || !Access::permits(Access::staffLevel(), $session)) {
							throw new DisplayableUserException("Maximum of {$max} photos allowed for this item.");
						}
					}
				}
			}
		}

		return parent::save($debug);
	}
}

class MultiEntityPhoto extends SystemMultiBase {
	protected static $model_class = 'EntityPhoto';

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = [];

		if (isset($this->options['entity_type'])) {
			$filters['eph_entity_type'] = [$this->options['entity_type'], PDO::PARAM_STR];
		}

		if (isset($this->options['entity_id'])) {
			$filters['eph_entity_id'] = [$this->options['entity_id'], PDO::PARAM_INT];
		}

		if (isset($this->options['file_id'])) {
			$filters['eph_fil_file_id'] = [$this->options['file_id'], PDO::PARAM_INT];
		}


		$sorts = [];
		if (!empty($this->order_by)) {
			$sorts = $this->order_by;
		}

		return $this->_get_resultsv2('eph_entity_photos', $filters, $sorts, $only_count, $debug);
	}
}
