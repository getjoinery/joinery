<?php
/**
 * ReleaseLogExplanation: why one entry in the public log, signed with our key
 * and absent from the release ledger, is nevertheless ours.
 *
 * ReleaseLogTail raises every such entry as a critical incident, because one
 * nobody here can explain means the statement key is compromised. An entry
 * that IS explained (a statement logged while its record could not be written,
 * a box that signed before its ledger was in place) stays in the log for good,
 * and would keep the alarm lit for good, hiding the next one. A master admin
 * who has just confirmed a second factor writes the explanation
 * (release_log_explain_logic); the tail then stops counting that entry.
 *
 * An explanation names the entry by log, index and the hash of its bytes: a
 * different entry found at the same index is not explained. A row is never
 * edited or removed, and the public releases page lists every one.
 *
 * @version 1.1 - an explanation outlives the account that wrote it (rlx_usr_user_id is nulled)
 * @version 1.0
 */

require_once(PathHelper::getIncludePath('includes/SystemBase.php'));

class ReleaseLogExplanationException extends SystemBaseException {}

class ReleaseLogExplanation extends SystemBase {
	public static $prefix = 'rlx';
	public static $tablename = 'rlx_release_log_explanations';
	public static $access_class = 'keys';
	public static $pkey_column = 'rlx_release_log_explanation_id';

	/** The shortest note that can say anything. */
	const NOTE_MIN = 20;

	public static $test_fixture = array(
		'values'       => array('rlx_log_origin' => 'log.example.test', 'rlx_log_index' => 1,
			'rlx_leaf_sha256' => '0000000000000000000000000000000000000000000000000000000000000000',
			'rlx_note' => 'A fixture explanation of one entry.'),
		'update_field' => 'rlx_note',
	);

	public static $field_specifications = array(
		'rlx_release_log_explanation_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
		// The entry: the log's origin, its index there, and the SHA-256 of its bytes.
		'rlx_log_origin'  => array('type'=>'varchar(255)', 'is_nullable'=>false, 'unique_with'=>array('rlx_log_index')),
		'rlx_log_index'   => array('type'=>'int8', 'is_nullable'=>false),
		'rlx_leaf_sha256' => array('type'=>'varchar(64)', 'is_nullable'=>false),
		// Why it is ours, in the admin's words. Shown on the public releases page.
		'rlx_note'        => array('type'=>'text', 'is_nullable'=>false),
		// Who wrote it.
		'rlx_usr_user_id' => array('type'=>'int4'),
		'rlx_create_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
	);

	// An explanation is part of the public record of our releases: it outlives the account that wrote it.
	protected static $foreign_key_actions = [
		'rlx_usr_user_id' => ['action' => 'null', 'source_table' => 'usr_users'],
	];

	/**
	 * Record why one entry the tail holds as unaccounted for is ours. The
	 * caller has settled who is asking (release_log_explain_logic); the save
	 * is still checked against this class's own level.
	 *
	 * @param array $unaccounted ReleaseLogTail::unaccounted(): the entries that may be explained
	 * @throws ReleaseLogExplanationException with a sentence for the admin
	 */
	public static function explain(array $unaccounted, string $origin, int $index, string $note, int $user_id): ReleaseLogExplanation {
		$note = trim($note);
		if (mb_strlen($note) < self::NOTE_MIN) {
			throw new ReleaseLogExplanationException('Say how this entry came to be written, in at least ' . self::NOTE_MIN . ' characters.');
		}
		$entry = null;
		foreach ($unaccounted as $u) {
			if ((string)$u['origin'] === $origin && (int)$u['index'] === $index) {
				$entry = $u;
			}
		}
		if ($entry === null) {
			throw new ReleaseLogExplanationException('That entry is not one the log reader holds as unaccounted for.');
		}
		$row = new ReleaseLogExplanation(NULL);
		$row->set('rlx_log_origin', $origin);
		$row->set('rlx_log_index', $index);
		$row->set('rlx_leaf_sha256', (string)$entry['leaf_sha256']);
		$row->set('rlx_note', mb_substr($note, 0, 2000));
		$row->set('rlx_usr_user_id', $user_id);
		try {
			$row->save();
		} catch (SystemAuthenticationError $e) {
			throw $e;
		} catch (Throwable $e) {
			// Two saves for one entry: the second meets the unique constraint.
			if (isset(self::all()[$origin . '#' . $index])) {
				throw new ReleaseLogExplanationException('That entry is already explained.');
			}
			throw $e;
		}
		return $row;
	}

	/**
	 * Every explanation, keyed 'origin#index'.
	 *
	 * @return array<string, array{leaf_sha256:string, note:string, user_id:int, at:string}>
	 */
	public static function all(): array {
		$out = array();
		foreach (new MultiReleaseLogExplanation(array(), array('rlx_release_log_explanation_id' => 'ASC')) as $row) {
			$out[$row->get('rlx_log_origin') . '#' . (int)$row->get('rlx_log_index')] = array(
				'leaf_sha256' => (string)$row->get('rlx_leaf_sha256'),
				'note'        => (string)$row->get('rlx_note'),
				'user_id'     => (int)$row->get('rlx_usr_user_id'),
				'at'          => (string)$row->get('rlx_create_time'),
			);
		}
		return $out;
	}
}

class MultiReleaseLogExplanation extends SystemMultiBase {
	protected static $model_class = 'ReleaseLogExplanation';
}
