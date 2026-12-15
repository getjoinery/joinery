<?php
/**
 * BackupTargetForm — the one form that adds or edits a backup target, and the
 * one save path behind it.
 *
 * Four places draw it: the Backups page, the setup wizard's Backups step, on a
 * management node the server_manager Backup Targets page, and the Cloud
 * Storage page for the file store (a target with bkt_purpose 'files'). All
 * write the same row (bkt_backup_targets), so they draw the same fields and
 * read them the same way. The provider list, which fields each provider asks for, and how
 * the rest is filled in come from StorageProvider's catalogue.
 *
 * A save reads the posted fields onto the target (apply()), checks the
 * provider's own fields before the provider is asked anything, fills what the
 * provider decides (BackupTarget::complete_credentials()), and proves an
 * enabled target with TargetTester before it is stored (save()). A disabled
 * target is stored untested; enabling it is a save, and that save tests it.
 *
 * Secrets are never drawn back into the form: a stored one is a locked field
 * with Reset (FormWriterV2Base::process_secretinput()). A stored secret belongs
 * to the provider it was saved under; changing the provider starts from none.
 *
 * Options:
 *   wizard            bool  the setup wizard's short form: no name, folder or
 *                           Enabled box; the target is named Backups and enabled
 *   files             bool  the file store's form: no Enabled box (the page's
 *                           Pause says whether files move), the folder defaults
 *                           to this site's name; saved by CloudStorageLifecycle,
 *                           whose check proves the bucket private
 *
 * @version 1.9 - a new target whose bucket or key cannot lock is saved without a lock, saying why, in place of a refusal;
 *                a form that asks no lock (the setup wizard) locks a new target for the suggested days where it can
 * @version 1.8 - the wizard's short form leaves the key's permissions to the step's own help popup
 * @version 1.7 - the lock days of a target in use can be raised, never lowered: they are no longer part of the fixed
 *                location, and the box stays editable with the stored figure as its floor
 * @version 1.6 - the bucket is marked required in every mode, as the target itself always required it
 * @version 1.5 - a new target's lock days start at the suggested figure (retention plus full-backup interval, 35 at the
 *                shipped settings) instead of 0; a provider that takes no lock still saves 0
 * @version 1.4 - lock days for a backup target on a provider that takes object lock, part of the location (F8)
 * @version 1.3 - one key per target: the node key and the per-run key switch are gone, since a Managed node
 *                writes through the management node's broker and is handed no key (specs/storage_targets.md WP5)
 * @version 1.2 - the files option: the file store is a target row drawn and read by this form
 *                (specs/storage_targets.md WP6)
 * @version 1.1 - WP2: the location is drawn read-only and refused once anything is stored there, and a
 *                target that is where new backups go, or that a node backs up to, is not switched off
 * @version 1.0 - specs/storage_targets.md WP1: one target form
 */

class BackupTargetForm {

	/**
	 * Draw the fields into a form the caller has opened. The caller adds its
	 * own hidden routing fields, the submit button and end_form().
	 *
	 * @param object            $fw     a FormWriter
	 * @param BackupTarget|null $target the target being edited (its posted values, after a refused save), or null
	 */
	public static function render($fw, ?BackupTarget $target, array $opts = array()): void {
		$wizard = !empty($opts['wizard']);
		$files = !empty($opts['files']);
		$editing = $target !== null && $target->key;

		try {
			$creds = $target ? ($target->get_credentials() ?: array()) : array();
		} catch (BackupTargetException $e) {
			$creds = array();
			echo '<div class="alert alert-danger">' . htmlspecialchars($e->getMessage())
				. ' Re-enter the access key and the secret to replace them.</div>';
		}
		$provider = $target ? StorageProvider::normalise($target->get('bkt_provider') ?: 'b2') : 'b2';

		// Whether a secret is stored is read from the saved row, never from this
		// request's copy: a refused save must not draw a typed key as saved.
		$saved = $editing ? new BackupTarget($target->key, TRUE) : null;
		$main_stored = false;
		if ($saved) {
			try {
				$main_stored = (string)(($saved->get_credentials())['secret_key'] ?? '') !== '';
			} catch (BackupTargetException $e) {
				$main_stored = false;
			}
		}
		$saved_provider = $saved ? (string)$saved->get('bkt_provider') : null;

		if ($wizard) {
			$fw->hiddeninput('bkt_name', '', array('value' => 'Backups'));
			$fw->hiddeninput('bkt_enabled', '', array('value' => '1'));
		} else {
			$fw->textinput('bkt_name', 'Name', array('required' => true,
				'value' => $target ? (string)$target->get('bkt_name') : ($files ? self::free_name('File store') : ''),
				'placeholder' => $files ? 'e.g. Backblaze files' : 'e.g. Backblaze backups'));
		}

		// Once anything is stored, the location is fixed (R1): drawn read-only,
		// with the reason. The key and the name stay editable.
		$locked = $saved ? $saved->location_refusal() : '';
		if ($locked !== '') {
			echo '<p class="text-muted small">' . htmlspecialchars($locked) . '</p>';
			$fw->hiddeninput('bkt_provider', '', array('value' => $provider));
		}
		$fw->dropinput($locked !== '' ? 'bkt_provider_shown' : 'bkt_provider', 'Provider', array(
			'options' => StorageProvider::options(),
			'value' => $provider,
			'disabled' => $locked !== '',
			'visibility_rules' => self::visibility_rules($files || $wizard),
		));
		$fw->textinput('bkt_bucket', 'Bucket', array('required' => true, 'readonly' => $locked !== '',
			'value' => $target ? (string)$target->get('bkt_bucket') : '',
			'helptext' => $files
				? 'A private bucket used for nothing else; not a backup bucket. Save refuses a bucket anyone can read.'
				: 'A private bucket used for nothing else.'));
		if (!$wizard) {
			$default_folder = $files ? CloudFileStore::default_prefix() : BackupTarget::DEFAULT_PREFIX;
			$fw->textinput('bkt_path_prefix', 'Folder inside the bucket', array('readonly' => $locked !== '',
				'value' => $target ? ((string)$target->get('bkt_path_prefix') ?: $default_folder) : $default_folder,
				'helptext' => $files ? 'Offloaded files are stored under this folder.' : 'Backups are stored under this folder.'));
		}

		$fw->textinput('access_key', 'Access key ID', array('required' => $wizard || $files, 'autocomplete' => 'off',
			'value' => (string)($creds['access_key'] ?? ''),
			// The wizard says this in its Help me set up storage popup.
			'helptext' => $wizard ? '' : 'A key for this bucket only, that can list, read, write and delete. '
				. 'Backblaze: listFiles, readFiles, writeFiles, deleteFiles'
				. '. Amazon: s3:ListBucket, s3:GetObject, s3:PutObject, s3:DeleteObject.'));
		$fw->passwordinput('secret_key', 'Secret key', array('required' => ($wizard || $files) && !$main_stored,
			'autocomplete' => 'new-password',
			'stored' => $main_stored && $saved_provider === $provider));
		$fw->textinput('region', 'Region', array('value' => (string)($creds['region'] ?? ''), 'readonly' => $locked !== '',
			'helptext' => 'The bucket\'s region, cluster or datacenter, such as us-east-1.'));
		$fw->textinput('endpoint', 'Endpoint', array('value' => (string)($creds['endpoint'] ?? ''), 'readonly' => $locked !== '',
			'helptext' => 'The service\'s S3 address, such as s3.example.com.'));

		if (!$wizard && !$files) {
			$suggest = BackupTarget::suggested_lock_days();
			$fw->numberinput('bkt_lock_days', 'Lock each backup for (days)', array(
				'value' => $target ? (int)$target->get('bkt_lock_days') : $suggest,
				'min' => $locked !== '' ? (int)$saved->get('bkt_lock_days') : 0, 'max' => 3650,
				'helptext' => ($locked !== '' ? 'This target is in use, so the lock can be made longer and not shorter; '
					. 'what is stored already keeps the date it was written with. ' : '') . 'A new target on a bucket without object lock is saved without a lock, and says so. Every object written here is locked in compliance mode for this many days: '
					. 'nobody can delete or replace it before then, the key\'s owner included, so a break-in on this '
					. 'machine cannot erase backups. The bucket must have object lock turned on (it can only be turned on '
					. 'when the bucket is created). Storage for a locked object is paid until its date even if it is '
					. 'pruned sooner, and nothing can shorten that. ' . $suggest . ' days covers each of this site\'s own '
					. 'backups for as long as its set can be restored from (its retention plus its full-backup interval); '
					. 'backups kept longer than that are held for the lock days only.'));
			$fw->checkboxinput('bkt_enabled', 'Enabled', array('checked' => $target ? (bool)$target->get('bkt_enabled') : true));
		}
	}

	/** The provider select's rules: each provider's region and endpoint, and the lock for those that take one. */
	private static function visibility_rules(bool $no_lock): array {
		$rules = StorageProvider::visibility_rules();
		if ($no_lock) {
			return $rules;
		}
		foreach ($rules as $slug => $rule) {
			$rule[StorageProvider::object_lock($slug) ? 'show' : 'hide'][] = 'bkt_lock_days';
			$rules[$slug] = $rule;
		}
		return $rules;
	}

	/** $base, or "$base 2", "$base 3"… — the first no live target is called. Names are never shared. */
	private static function free_name(string $base): string {
		$taken = DbConnector::get_instance()->get_db_link()->prepare(
			'SELECT 1 FROM bkt_backup_targets WHERE lower(bkt_name) = lower(?) AND bkt_delete_time IS NULL');
		for ($n = 1; ; $n++) {
			$name = $n === 1 ? $base : $base . ' ' . $n;
			$taken->execute(array($name));
			if (!$taken->fetchColumn()) {
				return $name;
			}
		}
	}

	/**
	 * Read posted fields onto a target. Nothing is stored.
	 *
	 * @return array{ok: bool, message: string, note: string} message says what
	 *   is wrong when not ok; note is a remark the save message should carry
	 */
	public static function apply(BackupTarget $target, array $input, array $opts = array()): array {
		$refuse = function ($message) {
			return array('ok' => false, 'message' => $message, 'note' => '');
		};

		$old_provider = $target->key ? (string)$target->get('bkt_provider') : null;
		$was_enabled = $target->key ? (bool)$target->get('bkt_enabled') : false;
		$location_before = $target->key ? self::location($target) : null;
		$lock_before = $target->key ? (int)$target->get('bkt_lock_days') : null;
		// A locked location is drawn read-only and its select disabled, so the
		// provider may be absent from the post; it is then the stored one.
		$provider = trim((string)($input['bkt_provider'] ?? ($old_provider ?? '')));
		if (!StorageProvider::known($provider)) {
			return $refuse('Choose a provider.');
		}
		$same_provider = $old_provider === $provider;

		if (isset($input['bkt_name'])) {
			$target->set('bkt_name', trim((string)$input['bkt_name']));
		}
		$target->set('bkt_provider', $provider);
		$target->set('bkt_bucket', trim((string)($input['bkt_bucket'] ?? '')));
		if (array_key_exists('bkt_path_prefix', $input) || !$target->key) {
			$target->set('bkt_path_prefix', trim((string)($input['bkt_path_prefix'] ?? ''))
				?: ($target->is_file_store() ? CloudFileStore::default_prefix() : BackupTarget::DEFAULT_PREFIX));
		}
		$target->set('bkt_enabled', !empty($input['bkt_enabled']));
		if (array_key_exists('bkt_lock_days', $input)) {
			// A provider that takes no lock keeps none, whatever the box held.
			$target->set('bkt_lock_days', StorageProvider::object_lock($provider) && !$target->is_file_store()
				? max(0, (int)$input['bkt_lock_days']) : 0);
		} elseif (!$target->key && !$target->is_file_store()) {
			// A form that asks no lock (the setup wizard's): a new target locks
			// for as long as this site's backups can be restored from wherever
			// the provider takes a lock. prove_and_store() saves it without one,
			// saying why, when the bucket or the key cannot lock.
			$target->set('bkt_lock_days', StorageProvider::object_lock($provider) ? BackupTarget::suggested_lock_days() : 0);
		}

		// What is stored now. A credential that cannot be decrypted has nothing
		// to keep, so the key and secret must both be entered again.
		$existing = array();
		if ($target->key) {
			try {
				$existing = $target->get_credentials() ?: array();
			} catch (BackupTargetException $e) {
				if (trim((string)($input['access_key'] ?? '')) === '' || (string)($input['secret_key'] ?? '') === '') {
					return $refuse('Not saved. ' . $e->getMessage() . ' Re-enter the access key and the secret to replace them.');
				}
			}
		}
		if (!$same_provider) {
			$existing = array();
		}

		$stored_secret = (string)($existing['secret_key'] ?? '');
		list($secret_what, $typed_secret) = FormWriterV2Base::process_secretinput($input, 'secret_key', $stored_secret !== '');
		$secret = ($secret_what === FormWriterV2Base::SECRET_SET) ? $typed_secret
			: (($secret_what === FormWriterV2Base::SECRET_CLEAR) ? '' : $stored_secret);
		$access = trim((string)($input['access_key'] ?? ($existing['access_key'] ?? '')));

		// Only what the provider asks for is read from the form; a hidden field
		// still posts whatever it last held. The rest is the provider's to decide.
		$asks = StorageProvider::asks($provider);
		$region = in_array('region', $asks, true) ? trim((string)($input['region'] ?? ($existing['region'] ?? ''))) : '';
		$endpoint = in_array('endpoint', $asks, true) ? trim((string)($input['endpoint'] ?? ($existing['endpoint'] ?? ''))) : '';
		$key_changed = $secret_what !== FormWriterV2Base::SECRET_KEEP || $access !== (string)($existing['access_key'] ?? '');
		if ($provider === 'b2' && !$key_changed) {
			// Backblaze's region and endpoint belong to the key: the same key keeps
			// the ones it was given, and a new key is asked for its own.
			$region = (string)($existing['region'] ?? '');
			$endpoint = (string)($existing['endpoint'] ?? '');
		}

		$note = '';
		$creds = $existing;
		$changed = !$target->key || !$same_provider || $key_changed
			|| $region !== (string)($existing['region'] ?? '')
			|| $endpoint !== (string)($existing['endpoint'] ?? '');
		if ($changed) {
			$completed = BackupTarget::complete_credentials($provider, array(
				'access_key' => $access,
				'secret_key' => $secret,
				'region'     => $region,
				'endpoint'   => $endpoint,
			));
			$note = $completed['note'];
			$creds = $completed['creds'];
		}
		// The provider's own fields are checked before anything is asked of the provider.
		$problem = BackupTarget::credential_problem($provider, $creds);
		if ($problem !== '') {
			return $refuse('Not saved. ' . $problem);
		}
		$target->set('bkt_credentials', $creds);

		if ($location_before !== null && self::location($target) !== $location_before) {
			$refusal = $target->location_refusal();
			if ($refusal !== '') {
				return $refuse('Not saved. ' . $refusal);
			}
		}
		// A target in use may lock for longer, never for less: what is stored
		// keeps the date it was written with, and whoever prunes it waits for
		// the stored setting at least.
		if ($lock_before !== null && (int)$target->get('bkt_lock_days') < $lock_before && $target->location_refusal() !== '') {
			return $refuse('Not saved. The lock cannot be made shorter than ' . $lock_before . ' days while this target is in use: '
				. 'what is stored there is held for that long. It can be made longer.');
		}
		$lock = $target->lock_refusal();
		if ($lock !== '') {
			return $refuse('Not saved. ' . $lock);
		}
		if ($was_enabled && !$target->get('bkt_enabled')) {
			$refusal = $target->disable_refusal();
			if ($refusal !== '') {
				return $refuse('Not saved. ' . $refusal);
			}
		}

		return array('ok' => true, 'message' => '', 'note' => $note);
	}

	/**
	 * Where a target's objects are: provider, endpoint, region, bucket and
	 * folder, in their stored forms. Fixed once anything is stored there.
	 */
	private static function location(BackupTarget $target): array {
		try {
			$creds = $target->get_credentials() ?: array();
		} catch (BackupTargetException $e) {
			$creds = array();
		}
		return array(
			(string)$target->get('bkt_provider'),
			StorageProvider::normalise_endpoint($creds['endpoint'] ?? ''),
			strtolower(trim((string)($creds['region'] ?? ''))),
			(string)$target->get('bkt_bucket'),
			trim((string)$target->get('bkt_path_prefix'), '/'),
		);
	}

	/**
	 * Prove an enabled target with TargetTester and store it when it passes.
	 * $note is a remark a refusal carries.
	 *
	 * @return array{ok: bool, message: string}
	 */
	public static function prove_and_store(BackupTarget $target, string $note = ''): array {
		$test = TargetTester::test($target);
		// A new target whose only fault is that its backups cannot be
		// locked there (the bucket has no object lock, or the key may not
		// set one) is saved without a lock, and says so: the same test,
		// asked again with no lock, is what proves the lock was the only
		// fault. A saved target's lock is somebody's decision and is never
		// dropped this way.
		if (!$test['success'] && !$target->key && $target->lock_days() > 0) {
			$asked = (int)$target->get('bkt_lock_days');
			$target->set('bkt_lock_days', 0);
			$again = TargetTester::test($target);
			if ($again['success']) {
				$target->save();
				return array('ok' => true, 'message' => 'Target saved without a lock: ' . self::unlocked_reason($test['steps'])
					. '. Whoever holds this key can delete the backups stored here. ' . $again['message']);
			}
			$target->set('bkt_lock_days', $asked);
		}
		if (!$test['success']) {
			return array('ok' => false, 'message' => 'Not saved. ' . $test['message'] . $note);
		}
		$target->save();
		return array('ok' => true, 'message' => 'Target saved. ' . $test['message']);
	}

	/** Why a target that asked for a lock was saved without one, from the failed test's steps. */
	private static function unlocked_reason(array $steps): string {
		$key = '';
		foreach ($steps as $step) {
			if (($step['status'] ?? '') !== 'fail') {
				continue;
			}
			if (isset($step['unlocked'])) {
				return (string)$step['unlocked'];
			}
			if (substr((string)($step['label'] ?? ''), -12) === 'capabilities') {
				$key = 'its key may not set a lock (on Backblaze it needs ' . implode(', ', TargetTester::B2_LOCK_NEEDS) . ')';
			}
		}
		return $key !== '' ? $key : 'backups there could not be locked';
	}

	/**
	 * apply(), then prove an enabled target and store it.
	 *
	 * @return array{ok: bool, message: string} the sentence to show either way
	 */
	public static function save(BackupTarget $target, array $input, array $opts = array()): array {
		if ($target->is_file_store()) {
			// A file store is proved private before it is stored, by its own page.
			return array('ok' => false, 'message' => 'Not saved. This is a file store; it is changed on the Cloud Storage page.');
		}
		$applied = self::apply($target, $input, $opts);
		if (!$applied['ok']) {
			return array('ok' => false, 'message' => $applied['message']);
		}
		$note = $applied['note'] !== '' ? ' ' . $applied['note'] : '';
		try {
			$target->prepare();
		} catch (BackupTargetException $e) {
			return array('ok' => false, 'message' => 'Not saved. ' . $e->getMessage());
		}
		if ($target->get('bkt_enabled')) {
			return self::prove_and_store($target, $note);
		}
		$target->save();
		return array('ok' => true, 'message' => 'Target saved. It is disabled, so it was not tested; enabling it tests it.' . $note);
	}
}
