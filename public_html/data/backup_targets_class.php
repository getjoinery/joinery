<?php
/**
 * BackupTarget - A configured storage target for backups, at any provider in
 * StorageProvider's catalogue.
 *
 * Credentials are stored as JSON in bkt_credentials with a unified shape for
 * every provider:
 *   {"access_key": "...", "secret_key": "...", "region": "...", "endpoint": "..."}
 *
 * All providers authenticate via SigV4 against their S3-compatible endpoint.
 * The endpoint is stored in one form, https://host (StorageProvider::normalise_endpoint()).
 * For B2, the endpoint and region are taken from b2_authorize_account at save time;
 * a provider that names its endpoint from the region gets it from the catalogue.
 *
 * Credentials are encrypted at rest with SecretBox: the plaintext credential
 * JSON is sealed and stored as {"enc": "<blob>"} in the jsonb column. save()
 * seals; get_credentials() unseals. A legacy plaintext credential object reads
 * back unchanged, so existing rows migrate the next time they are saved.
 *
 * @version 3.14.1 - a name is judged among live targets only: one in the trash whose name a newer one took can still be saved
 * @version 3.14 - suggested_lock_days() reads a blank full interval as BackupRunner does, 7 days, not 1
 * @version 3.13 - suggested_lock_days() reads a blank retention as BackupRunner does, 28 days, not 1
 * @version 3.12 - location_refusal() no longer names the lock: the lock days of a target in use can be raised
 * @version 3.11 - bkt_bucket is declared required, so the test generator fills it
 * @version 3.10 - credential_problem() refuses a Linode region that is not a cluster: Linode shows its regions as
 *                 us-ord, but a bucket lives in a numbered cluster (us-ord-10), and us-ord.linodeobjects.com
 *                 does not exist (specs/easy_signup_completion.md WP6)
 * @version 3.9 - complete_credentials() lowercases a catalogue provider's region (every one names its
 *   regions in lower case, and the region signs every request); a generic bucket's is kept as typed
 * @version 3.8 - a `managed` target is getjoinery's backup storage (specs/easy_signup_completion.md WP4): it holds
 *                no credential, and get_credentials() / write_credentials() answer its ServicesShelfBroker
 * @version 3.7 - bkt_lock_days, lock_days(), write_credentials(), lock_refusal(): a backup target can hold what is
 *                written to it under COMPLIANCE object lock; the lock is part of the location (F8)
 * @version 3.6 - bkt_hidden_sweep: what HiddenVersionSweep last found in each folder this machine sweeps
 *                (specs/storage_targets.md S28)
 * @version 3.5 - one credential, the main one, which never leaves the machine that owns the target: the node
 *                credential (bkt_node_credentials) and per-run key minting (bkt_mint_run_keys) are gone, since a
 *                Managed node writes through the management node's backup broker (specs/storage_targets.md WP5)
 * @version 3.4 - overlaps(): two targets in one bucket whose folders are the same or nested hold one set of
 *                objects; file_store_overlap() names the file store a file store would share a place with
 * @version 3.3 - bkt_purpose: a target holds backups or is a file store (specs/storage_targets.md WP6); a file
 *                store's holdings are the offloaded files recorded on it, and file_store_target_id names one;
 *                collections list backup targets unless asked for a purpose
 * @version 3.2 - a draining space's refusal says its backups age out or are deleted from Stored Backups
 * @version 3.1 - no two targets share a name (a node's chain follows its target's name); holdings() reads the management node's storage spaces (active and draining owners); the folder
 *                is stored in one form (normalise_prefix(), prefix()) (specs/storage_targets.md WP4, S11)
 * @version 3.0 - holdings(), location_refusal(), disable_refusal(), delete_refusal(): a target's location is
 *                fixed once anything is stored in it, and it is not switched off or deleted while it is where
 *                new backups go or still holds or serves anything (specs/storage_targets.md WP2)
 * @version 2.9 - the allowed providers are StorageProvider's catalogue; complete_credentials() fills any
 *                provider's endpoint and region from the catalogue (one Backblaze region rule, and a
 *                Backblaze address the rule does not recognise is said); endpoints are normalised on save
 * @version 2.8 - credential_problem(): a Linode endpoint is checked before either save form asks the provider anything
 * @version 2.7 - a Backblaze credential is completed on READ as well as on save: a target saved
 *                before the save-time completion existed kept an empty region for good and every
 *                run signed with nothing (specs/post_release_fleet_defects.md B3). The completed
 *                credential is written back once, a server-initiated reconciliation.
 * @version 2.6 - complete_credentials(): a Backblaze credential's region and endpoint filled from
 *                Backblaze's own authorize answer, shared by the Backups page, the setup wizard and
 *                utils/install_backup_target.php
 * @version 2.5 - b2_s3_location(): region and endpoint from the S3 address Backblaze reports
 * @version 2.4 - bkt_mint_run_keys / can_mint_run_keys(): where the provider allows it, a node-bound
 *                run is handed a key minted for that run and pinned to that node's own prefix
 *                instead of the one write-only credential the whole fleet shares
 * @version 2.3 - bkt_node_credentials: a second, write-only credential handed to nodes during
 *                a backup run in place of the main (delete-capable) key. Optional — when empty,
 *                node-bound jobs carry the main credential as before. Sealed the same way.
 * @version 2.2 - sealed credentials that cannot be decrypted FAIL LOUD (a rotated/missing
 *                secret_box_key must not read as "no credentials"); seal_credentials only
 *                tolerates the no-key zero-config case, never an encryption failure
 * @version 2.1
 */

require_once(PathHelper::getIncludePath('includes/SystemBase.php'));
require_once(PathHelper::getIncludePath('includes/SecretBox.php'));

class BackupTargetException extends SystemBaseException {}

class BackupTarget extends SystemBase {
	public static $prefix = 'bkt';
	public static $tablename = 'bkt_backup_targets';
	public static $access_class = 'config';
	public static $pkey_column = 'bkt_backup_target_id';

	public static $json_vars = array('bkt_credentials', 'bkt_hidden_sweep');

	// A collection lists the backup targets unless asked for another purpose,
	// so the generated rows are backup targets for the filters to find.
	public static $test_fixture = array(
		'values' => array('bkt_purpose' => 'backups'),
	);

	public static $field_specifications = array(
		'bkt_backup_target_id'              => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
		'bkt_name'            => array('type'=>'varchar(100)', 'required'=>true, 'is_nullable'=>false),
		// What the target is for: backups, or the file store that offloaded
		// private files live in. A file store is chosen by file_store_target_id.
		'bkt_purpose'         => array('type'=>'varchar(10)', 'is_nullable'=>false, 'default'=>'backups', 'allowed_values'=>array('backups', 'files')),
		// allowed_values is StorageProvider::slugs(), set below the class: one provider list.
		'bkt_provider'        => array('type'=>'varchar(30)', 'required'=>true, 'is_nullable'=>false, 'allowed_values'=>array()),
		'bkt_bucket'          => array('type'=>'varchar(255)', 'required'=>true),
		'bkt_path_prefix'     => array('type'=>'varchar(255)', 'default'=>'joinery-backups'),
		// The target's one credential. It never leaves the machine that owns
		// the target: a site uses it directly, and a management node signs
		// links with it for its Managed nodes and customers (R4).
		'bkt_credentials'      => array('type'=>'jsonb'),
		'bkt_enabled'         => array('type'=>'bool', 'default'=>true, 'is_nullable'=>false),
		// Days every object written here is held under object lock in
		// COMPLIANCE mode: nobody can delete or overwrite it before then, the
		// key's owner included (specs/storage_targets.md F8). 0 is off. Part of
		// the location: fixed once anything is stored here. A backup target on
		// a provider that takes object lock only; never a file store.
		'bkt_lock_days'       => array('type'=>'int4', 'default'=>0, 'is_nullable'=>false),
		// What HiddenVersionSweep last found in each folder of this target that
		// this machine sweeps: prefix => {time, keys, left, refused, problem}.
		'bkt_hidden_sweep'    => array('type'=>'jsonb'),
		'bkt_create_time'     => array('type'=>'timestamp(6)', 'default'=>'now()'),
		'bkt_update_time'     => array('type'=>'timestamp(6)', 'stamp_on_save'=>true),
		'bkt_delete_time'     => array('type'=>'timestamp(6)'),
	);

	const PURPOSE_BACKUPS = 'backups';
	const PURPOSE_FILES = 'files';

	/** True for a file store target: it holds offloaded files, not backups. */
	public function is_file_store(): bool {
		return (string)$this->get('bkt_purpose') === self::PURPOSE_FILES;
	}

	function prepare() {
		if (empty($this->get('bkt_name'))) {
			throw new BackupTargetException('Target name is required.');
		}

		$provider = $this->get('bkt_provider');
		if (!StorageProvider::known($provider)) {
			throw new BackupTargetException('Invalid provider. Must be one of: ' . implode(', ', StorageProvider::slugs()));
		}

		if (empty($this->get('bkt_bucket'))) {
			throw new BackupTargetException('Bucket name is required.');
		}
		$this->assert_own_name();

	}

	/**
	 * Seal credentials before persisting. Encryption is mandatory data
	 * transformation, so it lives in save(), which a row going to the trash
	 * passes through too (prepare() is skipped for one).
	 */
	function save($debug = false) {
		$this->assert_own_name();
		$lock = $this->lock_refusal();
		if ($lock !== '') {
			throw new BackupTargetException($lock);
		}
		if ((string)$this->get('bkt_purpose') === '') {
			$this->set('bkt_purpose', self::PURPOSE_BACKUPS);
		}
		$this->set('bkt_path_prefix', self::normalise_prefix((string)$this->get('bkt_path_prefix'),
			$this->is_file_store() ? CloudFileStore::default_prefix() : self::DEFAULT_PREFIX));
		$this->normalise_endpoint('bkt_credentials');
		$this->seal_credentials('bkt_credentials');
		return parent::save($debug);
	}

	/**
	 * A name says which target a backup went to: a management node sends it
	 * with every run, and a node's chain starts again when it changes. Two
	 * targets of one name would read as one, so two live ones never share it.
	 */
	private function assert_own_name(): void {
		if ($this->get('bkt_delete_time')) {
			return;
		}
		$name = trim((string)$this->get('bkt_name'));
		$q = DbConnector::get_instance()->get_db_link()->prepare("SELECT 1 FROM bkt_backup_targets
			WHERE lower(bkt_name) = lower(?) AND bkt_delete_time IS NULL AND bkt_backup_target_id <> ? LIMIT 1");
		$q->execute(array($name, (int)$this->key));
		if ($q->fetchColumn()) {
			throw new BackupTargetException('Another backup target is already called "' . $name . '". Give this one its own name.');
		}
	}

	/**
	 * Store an unsealed credential's endpoint in the one form every reader
	 * expects. A sealed value was normalised when it was set.
	 */
	private function normalise_endpoint($column) {
		$arr = self::creds_to_array($this->get($column));
		if (empty($arr) || self::looks_sealed($arr) || !isset($arr['endpoint'])) {
			return;
		}
		$normal = StorageProvider::normalise_endpoint($arr['endpoint']);
		if ($normal !== $arr['endpoint']) {
			$arr['endpoint'] = $normal;
			$this->set($column, $arr);
		}
	}

	/** The folder used when a backup target names none. */
	const DEFAULT_PREFIX = 'joinery-backups';

	/** @var ServicesShelfBroker|null one per row, so a run's writes and its finish share one open run */
	private $service_broker = null;

	/**
	 * Is this getjoinery's backup storage rather than a bucket of this site's
	 * own? Such a row is written by enrolling, never by a form, and holds no
	 * credential: getjoinery signs every request (ServicesShelfBroker).
	 */
	public function is_service(): bool {
		return (string)$this->get('bkt_provider') === StorageProvider::SERVICE;
	}

	/** What a `managed` target signs with, in place of a credential. */
	public function service_broker(): ServicesShelfBroker {
		if ($this->service_broker === null) {
			$this->service_broker = new ServicesShelfBroker($this);
		}
		return $this->service_broker;
	}

	/**
	 * A folder inside a bucket in its one form: no leading or trailing slash,
	 * no empty segment, the default when blank. Every key composed from a
	 * target starts with this, so a folder entered as '/backups/' and one
	 * entered as 'backups' are the same place.
	 */
	public static function normalise_prefix(string $prefix, string $default = self::DEFAULT_PREFIX): string {
		$segments = array_filter(explode('/', trim($prefix)), function ($s) { return trim($s) !== ''; });
		$normal = implode('/', array_map('trim', $segments));
		return $normal !== '' ? $normal : $default;
	}

	/** This target's folder inside its bucket, normalised (no trailing slash). */
	public function prefix(): string {
		return self::normalise_prefix((string)$this->get('bkt_path_prefix'),
			$this->is_file_store() ? CloudFileStore::default_prefix() : self::DEFAULT_PREFIX);
	}

	/**
	 * The settings that name the target new backups go to, on this deployment,
	 * and the one that names the file store new offloads go to.
	 */
	const DEFAULT_SETTINGS = array('backup_target_id', 'server_manager_backup_target_id');
	const FILE_STORE_SETTING = 'file_store_target_id';

	/** True when a declared setting names this target as where new backups, or new offloaded files, go. */
	public function is_default(): bool {
		if (!$this->key) {
			return false;
		}
		$settings = Globalvars::get_instance();
		$names = $this->is_file_store() ? array(self::FILE_STORE_SETTING) : self::DEFAULT_SETTINGS;
		foreach ($names as $name) {
			if ((int)$settings->get_setting($name, false, true) === (int)$this->key) {
				return true;
			}
		}
		return false;
	}

	/** What a default target is for, in the refusals' words. */
	private function default_words(): string {
		return $this->is_file_store()
			? 'it is the file store new offloaded files go to; set up another file store first'
			: 'it is where new backups go; choose another target for them first';
	}

	/**
	 * What this target holds or serves, read from the records that point at it
	 * (specs/storage_targets.md §5). A site's own runs are its history rows; on
	 * a management node, the storage spaces on it: the owners whose new backups
	 * go there (active) and the owners whose older backups are still kept there
	 * while they age out (draining). Counted with the target disabled or not.
	 *
	 * A file store holds the offloaded files whose records name it.
	 *
	 * @return array{stored: int, ever: int, active: string[], draining: string[], files: int}
	 *   stored: runs whose objects are still there; ever: runs ever uploaded there;
	 *   active / draining: the owners of its spaces in that state, by name;
	 *   files: offloaded files whose records say they are there
	 */
	public function holdings(): array {
		$out = array('stored' => 0, 'ever' => 0, 'active' => array(), 'draining' => array(), 'files' => 0);
		if (!$this->key) {
			return $out;
		}
		if ($this->is_file_store()) {
			$out['files'] = CloudStorageLifecycle::cloudRowCount((int)$this->key);
			return $out;
		}
		$db = DbConnector::get_instance()->get_db_link();
		$q = $db->prepare("SELECT count(*) AS ever,
				count(*) FILTER (WHERE bkh_delete_time IS NULL AND bkh_pruned_time IS NULL) AS stored
			FROM bkh_backup_history WHERE bkh_bkt_backup_target_id = ? AND bkh_upload_time IS NOT NULL");
		$q->execute(array((int)$this->key));
		$row = $q->fetch(PDO::FETCH_ASSOC) ?: array();
		$out['ever'] = (int)($row['ever'] ?? 0);
		$out['stored'] = (int)($row['stored'] ?? 0);
		if (class_exists('StorageSpace')) {
			$out = array_merge($out, StorageSpace::holdings_of((int)$this->key));
		}
		return $out;
	}

	/**
	 * The lock that covers every object of a backup for as long as its set can
	 * be restored from: this site's retention plus its full-backup interval.
	 */
	public static function suggested_lock_days(): int {
		return BackupRunner::keep_days() + max(1, BackupRunner::full_interval_days());
	}

	/** Days what is written here is locked for; 0 when nothing is. */
	public function lock_days(): int {
		return $this->is_file_store() ? 0 : max(0, (int)$this->get('bkt_lock_days'));
	}

	/**
	 * When what was written here at $written (a timestamp) can be deleted:
	 * 0 when this target does not lock, else the lock's end with a margin for
	 * the clock difference between this machine and the provider — fifteen
	 * minutes, the most a signed request tolerates. A pruner
	 * leaves a backup whose newest object is still held, whole, for a later
	 * pass, so it never deletes half of one (F8).
	 */
	public function held_until(int $written): int {
		$days = $this->lock_days();
		return $days > 0 ? $written + $days * 86400 + 900 : 0;
	}

	/**
	 * The credential to WRITE with: get_credentials(), locking every object it
	 * puts for lock_days() (S3Signer::with_lock()). Reads, lists and deletes
	 * use get_credentials(). A `managed` target's writes are getjoinery's to
	 * lock: it answers its broker.
	 *
	 * @return array|ServicesShelfBroker
	 */
	public function write_credentials() {
		if ($this->is_service()) {
			return $this->service_broker();
		}
		return S3Signer::with_lock($this->get_credentials() ?: array(), $this->lock_days());
	}

	/**
	 * Why these lock days cannot be saved, or '' when they can: a file store
	 * is never locked (deleting a member's file has to delete it), and only a
	 * provider that takes object lock may lock (StorageProvider::object_lock()).
	 */
	public function lock_refusal(): string {
		$days = (int)$this->get('bkt_lock_days');
		if ($days < 0 || $days > 3650) {
			return 'Lock days are between 0 and 3650.';
		}
		if ($days === 0) {
			return '';
		}
		if ($this->is_file_store()) {
			return 'A file store is never locked: deleting a member\'s file has to delete it.';
		}
		if (!StorageProvider::object_lock((string)$this->get('bkt_provider'))) {
			return StorageProvider::label((string)$this->get('bkt_provider')) . ' is not checked for object lock, so backups there cannot be locked.';
		}
		return '';
	}

	/**
	 * Why the location (provider, endpoint, region, bucket, folder) may not
	 * change, or '' when it may: once anything is stored there, records point
	 * at objects in that place (R1). A new place is a new target. The lock
	 * days of such a target can be raised, never lowered (BackupTargetForm).
	 */
	public function location_refusal(): string {
		$h = $this->holdings();
		$why = array();
		if ($h['files'] > 0) {
			$why[] = self::files_words($h['files']) . ' stored in it';
		}
		if ($h['ever'] > 0) {
			$why[] = $h['ever'] . ' backup' . ($h['ever'] === 1 ? ' was' : 's were') . ' stored in it';
		}
		if ($h['active']) {
			$why[] = self::backs_up($h['active']);
		}
		if ($h['draining']) {
			$why[] = 'it still holds older backups of ' . self::name_list($h['draining']);
		}
		if (!$why) {
			return '';
		}
		return 'The provider, endpoint, region, bucket and folder cannot change: ' . implode('; ', $why)
			. '. The key and the name can' . ($this->is_file_store() ? '' : ', and the lock can be made longer') . '. ' . ($this->is_file_store()
				? 'To use another bucket, set up another file store and move the files to it.'
				: 'To use another bucket, add a target.');
	}

	/**
	 * Why this target may not be switched off, or '' when it may. Disabled
	 * means no new backups; reads, restores and pruning carry on. So what is
	 * refused is switching off a place new backups are sent.
	 */
	public function disable_refusal(): string {
		$why = array();
		if ($this->is_default()) {
			$why[] = $this->default_words();
		}
		$active = $this->holdings()['active'];
		if ($active) {
			$why[] = self::backs_up($active) . '; move ' . (count($active) === 1 ? 'it' : 'them') . ' to another target first';
		}
		return $why ? 'It cannot be switched off: ' . implode('; ', $why) . '.' : '';
	}

	/** Why this target may not be deleted, or '' when nothing uses it. */
	public function delete_refusal(): string {
		$why = array();
		if ($this->is_default()) {
			$why[] = $this->default_words();
		}
		$h = $this->holdings();
		if ($h['files'] > 0) {
			$why[] = self::files_words($h['files']) . ' still stored in it'
				. ($this->is_default() ? '' : '; Move files carries them to the current file store');
		}
		if ($h['active']) {
			$why[] = self::backs_up($h['active']);
		}
		if ($h['draining']) {
			$why[] = 'it still holds older backups of ' . self::name_list($h['draining'])
				. ' (they age out, or are deleted from its Stored Backups)';
		}
		if ($h['stored'] > 0) {
			$why[] = $h['stored'] . ' backup' . ($h['stored'] === 1 ? ' is' : 's are') . ' still stored in it, and retention prunes them there';
		}
		return $why ? 'It cannot be deleted: ' . implode('; ', $why) . '.' : '';
	}

	/**
	 * Do this target and $other hold objects in one place? The same bucket on
	 * the same host (BucketCheck::same_bucket()) with folders that are the
	 * same or one inside the other: every key one composes, the other could.
	 */
	public function overlaps(BackupTarget $other): bool {
		$endpoint = function (BackupTarget $t) {
			try {
				$creds = $t->get_credentials();
				return is_array($creds) ? (string)($creds['endpoint'] ?? '') : '';
			} catch (BackupTargetException $e) {
				return '';
			}
		};
		if (!BucketCheck::same_bucket((string)$this->get('bkt_bucket'), $endpoint($this), (string)$other->get('bkt_bucket'), $endpoint($other))) {
			return false;
		}
		$a = $this->prefix() . '/';
		$b = $other->prefix() . '/';
		return strpos($a, $b) === 0 || strpos($b, $a) === 0;
	}

	/**
	 * Why this file store may not be saved where it is, or '' when it may:
	 * another file store already holds that bucket and folder (or a folder
	 * inside it, or around it). Two stores in one place are one set of
	 * objects under two names, and moving files from one to the other would
	 * delete each file it copied onto itself.
	 */
	public function file_store_overlap(): string {
		foreach (new MultiBackupTarget(array('deleted' => false, 'purpose' => self::PURPOSE_FILES)) as $other) {
			if ($this->key && (int)$other->key === (int)$this->key) {
				continue;
			}
			if ($this->overlaps($other)) {
				return 'The file store "' . $other->get('bkt_name') . '" already uses the bucket "' . $other->get('bkt_bucket')
					. '" with the folder "' . $other->prefix() . '". A new file store needs a bucket, or a folder in it, of its own.';
			}
		}
		return '';
	}

	/** "1 offloaded file is", "12 offloaded files are". */
	private static function files_words(int $n): string {
		return number_format($n) . ' offloaded file' . ($n === 1 ? ' is' : 's are');
	}

	/** "acme backs up to it", "acme and t5 back up to it". */
	private static function backs_up(array $names): string {
		return self::name_list($names) . ' back' . (count($names) === 1 ? 's' : '') . ' up to it';
	}

	/** "a", "a and b", "a, b and 2 more". */
	private static function name_list(array $names): string {
		$names = array_values($names);
		if (count($names) > 3) {
			return $names[0] . ', ' . $names[1] . ' and ' . (count($names) - 2) . ' more';
		}
		if (count($names) === 1) {
			return $names[0];
		}
		return implode(', ', array_slice($names, 0, -1)) . ' and ' . end($names);
	}

	/**
	 * Get credentials as an associative array. Transparently unseals an
	 * encrypted value; a legacy plaintext credential object is returned as-is.
	 *
	 * A sealed value that cannot be decrypted throws instead of returning [] —
	 * silence here would surface later as a baffling "missing access_key" job
	 * failure while the real cause (rotated/missing secret_box_key, or a DB
	 * restored to a machine without it) stays invisible.
	 *
	 * A `managed` target has no credential: it answers its ServicesShelfBroker,
	 * which S3Signer takes in a credential's place.
	 *
	 * @return array|ServicesShelfBroker
	 */
	function get_credentials() {
		if ($this->is_service()) {
			return $this->service_broker();
		}
		return $this->heal_b2_location('bkt_credentials', $this->unseal_column('bkt_credentials'));
	}

	/**
	 * A Backblaze credential with no region or endpoint cannot sign a request.
	 * The forms hide both and complete_credentials() fills them at save time,
	 * so a target saved before that existed carries an empty region for good
	 * and every run that reads it fails at the signer. Completed here, on read,
	 * from Backblaze's own answer, and written back once so the next read finds
	 * it. The write is a reconciliation the server makes on its own (the row
	 * brought into line with a fact just fetched), never something a user
	 * asked for, which is what server_initiated_write() is for. A failure to
	 * ask Backblaze leaves the credential as it was; the caller's signer then
	 * says what is missing, as before.
	 *
	 * @param string $column bkt_credentials
	 * @param array  $creds  what the column unsealed to
	 * @return array the credential, completed where it could be
	 */
	private function heal_b2_location($column, array $creds) {
		if ($this->get('bkt_provider') !== 'b2' || $this->key === null
				|| (string)($creds['access_key'] ?? '') === '' || (string)($creds['secret_key'] ?? '') === ''
				|| (trim((string)($creds['region'] ?? '')) !== '' && trim((string)($creds['endpoint'] ?? '')) !== '')) {
			return $creds;
		}
		$completed = self::complete_credentials('b2', $creds);
		$healed = $completed['creds'];
		if ($healed['region'] === '' || $healed['endpoint'] === '') {
			return $creds;
		}
		// Keep any extra keys the stored credential carried.
		$healed = array_merge($creds, $healed);
		$this->set($column, $healed);
		try {
			SystemBase::server_initiated_write(function () {
				$this->save();
			});
		} catch (\Throwable $e) {
			error_log('BackupTarget: could not write back the completed Backblaze credential for "'
				. $this->get('bkt_name') . '": ' . $e->getMessage());
		}
		return $healed;
	}

	private function unseal_column($column) {
		$arr = self::creds_to_array($this->get($column));
		if (self::looks_sealed($arr)) {
			// Read through the shared open() contract. This target's deliberate
			// fail-loud surface is preserved: a dead credential still throws rather
			// than reading as "no credentials", it just reads the same way every
			// other sealed value does now.
			$result = (new SecretBox())->open($arr['enc']);
			// looks_sealed() guarantees a blob reached here, so a non-OK result is a
			// genuine failure — fail loud rather than reading as "no credentials".
			if ($result['state'] !== SecretBox::OPEN_OK) {
				throw new BackupTargetException(
					'Backup target "' . $this->get('bkt_name') . '" credentials cannot be decrypted. '
					. 'The stored value is sealed with secret_box_key; if that key '
					. 'was rotated or this database was moved to a machine without it, restore the '
					. 'original key or re-enter the credentials on the target.');
			}
			$inner = json_decode((string)$result['value'], true);
			return is_array($inner) ? $inner : [];
		}
		return $arr;
	}

	/**
	 * Encrypt a stored credential column in place as {"enc": "<blob>"}.
	 * Idempotent (an already-sealed value is left alone) and a no-op when there
	 * are no credentials or no SecretBox key is configured — the latter keeps a
	 * zero-config install writing readable plaintext rather than failing.
	 */
	private function seal_credentials($column) {
		$arr = self::creds_to_array($this->get($column));
		if (empty($arr) || self::looks_sealed($arr)) {
			return;
		}
		try {
			$box = new SecretBox();
		} catch (\Throwable $e) {
			// No secret_box_key configured — the zero-config install writes
			// readable plaintext by design. Only THIS case is tolerated.
			return;
		}
		// An actual encryption failure propagates: silently persisting plaintext
		// when encryption was expected would defeat at-rest protection unnoticed.
		$this->set($column, array('enc' => $box->seal(self::$tablename . '.' . $column, json_encode($arr))));
	}

	/**
	 * How Backblaze is asked for the account's S3 address: a callable taking
	 * (access_key, secret_key) and returning the authorize answer's s3_endpoint.
	 * NULL means the real B2Client; a test sets a stand-in so completion runs
	 * without the network.
	 * @var callable|null
	 */
	public static $b2_locator = null;

	/**
	 * Fill what a form did not ask for, from the provider's catalogue entry.
	 * Backblaze is asked: its authorize answer names the account's S3 address,
	 * and the region is a label inside it (StorageProvider::b2_location()). A
	 * provider that names its endpoint from the region gets it from there, and
	 * one with a fixed region gets that. What was typed is never overwritten.
	 * The endpoint comes back in the stored form.
	 *
	 * @param array $creds {access_key, secret_key, region, endpoint}
	 * @return array{creds: array, note: string} note is non-empty when
	 *   Backblaze could not be asked or named an address this site does not
	 *   recognise; the connection test then says so.
	 */
	public static function complete_credentials(string $provider, array $creds): array {
		$creds = array(
			'access_key' => (string)($creds['access_key'] ?? ''),
			'secret_key' => (string)($creds['secret_key'] ?? ''),
			'region'     => trim((string)($creds['region'] ?? '')),
			'endpoint'   => trim((string)($creds['endpoint'] ?? '')),
		);
		$note = '';
		if ($provider === 'b2') {
			if (($creds['region'] === '' || $creds['endpoint'] === '')
					&& $creds['access_key'] !== '' && $creds['secret_key'] !== '') {
				try {
					if (self::$b2_locator !== null) {
						$s3_endpoint = (string)call_user_func(self::$b2_locator, $creds['access_key'], $creds['secret_key']);
					} else {
						$auth = (new B2Client($creds['access_key'], $creds['secret_key']))->authorize();
						$s3_endpoint = (string)($auth['s3_endpoint'] ?? '');
					}
					$loc = StorageProvider::b2_location($s3_endpoint);
					if ($loc['endpoint'] !== '') {
						$creds['region'] = $creds['region'] !== '' ? $creds['region'] : $loc['region'];
						$creds['endpoint'] = $creds['endpoint'] !== '' ? $creds['endpoint'] : $loc['endpoint'];
					} else {
						$note = 'Backblaze named the S3 address "' . $s3_endpoint . '", which this site does not recognise, so the region is unknown.';
					}
				} catch (\Throwable $e) {
					$note = 'Backblaze could not be asked for the bucket\'s S3 address (' . $e->getMessage() . ').';
				}
			}
		} elseif (StorageProvider::known($provider)) {
			if ($provider !== StorageProvider::GENERIC) {
				$creds['region'] = strtolower($creds['region']);
			}
			$fixed_region = (string)(StorageProvider::catalogue()[$provider]['region'] ?? '');
			if ($creds['region'] === '' && $fixed_region !== '') {
				$creds['region'] = $fixed_region;
			}
			if ($creds['endpoint'] === '') {
				$creds['endpoint'] = StorageProvider::endpoint_for($provider, $creds['region']);
			}
		}
		$creds['endpoint'] = StorageProvider::normalise_endpoint($creds['endpoint']);
		return array('creds' => $creds, 'note' => $note);
	}

	/**
	 * What is wrong with a provider's own fields, as one sentence, or '' when they will do.
	 * Both save forms run this before the provider is asked anything, so a mistyped
	 * endpoint is named as a mistake rather than surfacing as a failed connection test.
	 *
	 * A provider that asks for the region (StorageProvider::asks()) needs one,
	 * and a region is a short name such as us-east-1, never an address.
	 *
	 * Linode addresses a cluster by its host alone, {cluster}.linodeobjects.com, over
	 * https. A bucket name in the host, a path after it and a plain-http scheme are refused.
	 */
	public static function credential_problem(string $provider, array $creds): string {
		$region = trim((string)($creds['region'] ?? ''));
		$endpoint = trim((string)($creds['endpoint'] ?? ''));
		if ($region !== '' && !preg_match('/^[a-z0-9-]+$/i', $region)) {
			return 'The region is a short name such as us-east-1, not an address.';
		}
		if ($provider !== 'linode') {
			if ($region === '' && $provider !== StorageProvider::GENERIC && in_array('region', StorageProvider::asks($provider), true)) {
				return StorageProvider::label($provider) . ' needs the region the bucket is in.';
			}
			return '';
		}
		if ($region === '') {
			return 'Linode needs the region the bucket is in, such as us-east-1.';
		}
		// Every Linode storage cluster is numbered (us-east-1, us-ord-10). The
		// region names Linode shows elsewhere (us-ord) are not clusters and have
		// no storage address, so the bucket could never be reached.
		if (!preg_match('/-[0-9]+$/', $region)) {
			return 'Linode names the bucket\'s cluster in its address: for mybucket.us-ord-10.linodeobjects.com the region is us-ord-10, not us-ord.';
		}
		if ($endpoint === '') {
			return 'Linode needs the endpoint, such as us-east-1.linodeobjects.com.';
		}
		$url = strpos($endpoint, '://') === false ? 'https://' . $endpoint : $endpoint;
		$parts = parse_url($url) ?: array();
		$host = strtolower((string)($parts['host'] ?? ''));
		$scheme = strtolower((string)($parts['scheme'] ?? ''));
		if ($scheme !== 'https' || !preg_match('/^[a-z0-9-]+\.linodeobjects\.com$/', $host) || trim((string)($parts['path'] ?? ''), '/') !== '') {
			return 'The Linode endpoint is the cluster\'s address alone over https, such as us-east-1.linodeobjects.com. '
				. 'Leave out the bucket name and any path.';
		}
		return '';
	}

	/**
	 * Every stored credential blob, for the sealed-secret reconciler. Its column
	 * is a jsonb {"enc":"<blob>"} envelope, so the reconciler cannot reach the
	 * blob from the code-free locator alone — this enumerator unwraps it.
	 *
	 * @return array<array{ref:string, blob:?string}>
	 */
	public static function eachCredentialBlob(): array {
		return self::each_column_blob('bkt_credentials');
	}

	private static function each_column_blob(string $column): array {
		$out = array();
		$targets = new MultiBackupTarget(array('deleted' => false, 'purpose' => MultiBackupTarget::ANY_PURPOSE));
		$targets->load();
		foreach ($targets as $target) {
			$arr = self::creds_to_array($target->get($column));
			$out[] = array(
				'ref'  => (string)$target->get('bkt_name'),
				'blob' => self::looks_sealed($arr) ? (string)$arr['enc'] : null,
			);
		}
		return $out;
	}

	/** Normalise the stored credential value (array or JSON string) to an array. */
	private static function creds_to_array($creds) {
		if (is_string($creds)) {
			return json_decode($creds, true) ?: array();
		}
		return is_array($creds) ? $creds : array();
	}

	/** True when the credential array is the sealed {"enc": "<SecretBox blob>"} shape. */
	private static function looks_sealed($arr) {
		return isset($arr['enc']) && is_string($arr['enc']) && SecretBox::looksEncrypted($arr['enc']);
	}

}

BackupTarget::$field_specifications['bkt_provider']['allowed_values'] = StorageProvider::slugs();

class MultiBackupTarget extends SystemMultiBase {
	protected static $model_class = 'BackupTarget';

	/** 'purpose' => ANY_PURPOSE lists every target; without it, a collection is the backup targets. */
	const ANY_PURPOSE = 'any';

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = [];

		// A file store is never a place backups go, so every list of targets
		// is the backup targets unless it asks for another purpose.
		$purpose = $this->options['purpose'] ?? BackupTarget::PURPOSE_BACKUPS;
		if ($purpose !== self::ANY_PURPOSE) {
			$filters['bkt_purpose'] = [(string)$purpose, PDO::PARAM_STR];
		}

		if (isset($this->options['provider'])) {
			$filters['bkt_provider'] = [$this->options['provider'], PDO::PARAM_STR];
		}

		if (isset($this->options['enabled'])) {
			$filters['bkt_enabled'] = $this->options['enabled'] ? "= true" : "= false";
		}


		return $this->_get_resultsv2('bkt_backup_targets', $filters, $this->order_by, $only_count, $debug);
	}
}
?>
