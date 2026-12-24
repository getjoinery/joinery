<?php
/**
 * AiHostJob — one model request relayed to a paired computer (aij_ai_host_jobs).
 *
 * The site cannot reach a paired computer (AiHost), so a request waits here
 * until the computer asks for work:
 *
 *   1. PairedHostProvider writes the request (enqueue) and starts reading.
 *   2. The computer's poll takes it (claimFor): the row is marked running.
 *      The request text stays on the row until the first lines of the answer
 *      arrive (append), so a hand-over whose answer never reached the computer
 *      can be made again; the prompt sits in the database only until then.
 *   3. The computer sends the model's streamed answer back in whole lines
 *      (append), and the provider reads what is new (readFrom) a few times a
 *      second, feeding the same stream reader a direct call uses.
 *   4. The computer reports the end (finish); the provider reads the rest and
 *      deletes the row (release).
 *
 * A cancel (the person stopped the chat turn) marks the row; the computer
 * learns it from its next append and closes the model's request.
 *
 * The hot path runs several times a second per job, so it is prepared SQL on
 * this one table rather than model saves. Nothing here is shown to a person.
 * The sweep removes what a dead worker left behind (purgeStale).
 *
 * A request comes from this site itself, in the chat/completions form, or from
 * a program on a computer that uses this site's AI (AiUse), as that program
 * wrote it: then aij_path says which form it has, and the computer answers it
 * the way it answers a program at home, its status and content type included.
 *
 * @version 1.2.0 - a program's own request (enqueueForProgram, aij_path) with the answer's status and type; append() takes
 *                  a part once, by where it begins; openForPrograms()
 * @version 1.1.1 - a tool that takes no parameters reaches the computer with its {} intact (requestBody()): every
 *                  support question from a managed site was refused by the model (dev, 2026-12-22)
 * @version 1.1.0 - a job handed over and never received is handed over again (aij_handovers, the request kept until the first lines), and failed past MAX_HANDOVERS; readFrom gives the seconds since the claim; hostBusy()
 * @version 1.0.0
 */
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));

class AiHostJob extends SystemBase {
	public static $prefix = 'aij';
	public static $tablename = 'aij_ai_host_jobs';
	public static $access_class = 'config';
	public static $pkey_column = 'aij_ai_host_job_id';

	const STATUS_WAITING   = 'waiting';
	const STATUS_RUNNING   = 'running';
	const STATUS_DONE      = 'done';
	const STATUS_FAILED    = 'failed';
	const STATUS_CANCELLED = 'cancelled';

	const PRIORITY_INTERACTIVE = 'interactive';
	const PRIORITY_BACKGROUND  = 'background';

	/** Hours after which a row nobody released is removed, whatever its state. */
	const STALE_HOURS = 6;

	/** The most one append may carry. A model streams small pieces; this only bounds a broken client. */
	const MAX_APPEND_BYTES = 262144;

	/** A job is handed to a computer at most this many times. */
	const MAX_HANDOVERS = 2;

	/** A job that is answering is not failed by an ask for work this soon after its hand-over. */
	const STREAMING_GRACE_SECONDS = 60;

	public static $retention_policy = array(
		'label'          => 'Relayed AI requests left behind',
		'purge_method'   => 'purgeStale',
		'window_setting' => null,
	);

	protected static $foreign_key_actions = array(
		'aij_aih_ai_host_id' => array('action' => 'null'),
	);

	public static $field_specifications = array(
		'aij_ai_host_job_id'   => array('type' => 'int8', 'is_nullable' => false, 'serial' => true, 'is_primary_key' => true),
		'aij_model'            => array('type' => 'varchar(255)', 'is_nullable' => false, 'required' => true, 'index' => true),
		'aij_priority'         => array('type' => 'varchar(12)', 'is_nullable' => false, 'default' => 'background'),
		// The OpenAI-format request body, until a computer takes it.
		'aij_request'          => array('type' => 'text', 'is_nullable' => true),
		// The form of a program's own request ('/v1/responses'); null for one of this site's.
		'aij_path'             => array('type' => 'varchar(64)', 'is_nullable' => true),
		// How the computer's answer to a program begins.
		'aij_answer_code'      => array('type' => 'int4', 'is_nullable' => true),
		'aij_answer_type'      => array('type' => 'varchar(100)', 'is_nullable' => true),
		'aij_aih_ai_host_id'   => array('type' => 'int8', 'is_nullable' => true, 'index' => true),
		'aij_status'           => array('type' => 'varchar(12)', 'is_nullable' => false, 'default' => 'waiting', 'index' => true),
		// The model's streamed answer as received, whole lines only.
		'aij_stream'           => array('type' => 'text', 'is_nullable' => false, 'default' => ''),
		'aij_error'            => array('type' => 'varchar(500)', 'is_nullable' => true),
		'aij_create_time'      => array('type' => 'timestamp(6)', 'is_nullable' => false, 'default' => 'now()'),
		'aij_claim_time'       => array('type' => 'timestamp(6)', 'is_nullable' => true),
		// How many times a computer was handed this job (claimFor).
		'aij_handovers'        => array('type' => 'int4', 'is_nullable' => false, 'default' => 0),
		'aij_finish_time'      => array('type' => 'timestamp(6)', 'is_nullable' => true),
	);

	private static function db(): PDO {
		return DbConnector::get_instance()->get_db_link();
	}

	/** Queue a request for whichever computer serving $model asks first. Returns the job id. */
	public static function enqueue(string $model, string $request_json, string $priority = self::PRIORITY_BACKGROUND): int {
		if ($priority !== self::PRIORITY_INTERACTIVE) {
			$priority = self::PRIORITY_BACKGROUND;
		}
		$q = self::db()->prepare("INSERT INTO aij_ai_host_jobs (aij_model, aij_priority, aij_request, aij_status)
			VALUES (?, ?, ?, 'waiting') RETURNING aij_ai_host_job_id");
		$q->execute(array($model, $priority, $request_json));
		return (int)$q->fetchColumn();
	}

	/**
	 * Queue a program's own request, a person waiting for it. Returns the job
	 * id, or null with $most of them open already. They are counted and added
	 * one at a time, so requests that arrive together do not all find room.
	 */
	public static function enqueueForProgram(string $model, string $path, string $body, int $most = PHP_INT_MAX): ?int {
		$db = self::db();
		$own = !$db->inTransaction();
		if ($own) $db->beginTransaction();
		try {
			$db->query("SELECT pg_advisory_xact_lock(hashtext('ai_host_jobs_for_programs'))");
			$id = null;
			if (self::openForPrograms() < $most) {
				$q = $db->prepare("INSERT INTO aij_ai_host_jobs (aij_model, aij_priority, aij_path, aij_request, aij_status)
					VALUES (?, ?, ?, ?, 'waiting') RETURNING aij_ai_host_job_id");
				$q->execute(array($model, self::PRIORITY_INTERACTIVE, $path, $body));
				$id = (int)$q->fetchColumn();
			}
			if ($own) $db->commit();
			return $id;
		} catch (Throwable $e) {
			if ($own && $db->inTransaction()) $db->rollBack();
			throw $e;
		}
	}

	/** How many requests of programs wait or are being answered. */
	public static function openForPrograms(): int {
		return (int)self::db()->query("SELECT count(*) FROM aij_ai_host_jobs
			WHERE aij_path IS NOT NULL AND aij_status IN ('waiting', 'running')")->fetchColumn();
	}

	/**
	 * Hand the oldest waiting job for one of $models to $host_id, chat before
	 * background work. One model, one job at a time.
	 *
	 * A computer asks for work only when it holds none of this site's. So a
	 * running job of its own found here was never received, or its end was
	 * never heard: one with nothing streamed (the request text is still on the
	 * row) is handed over again with a new claim time, up to MAX_HANDOVERS in
	 * all; any other is failed, and the computer goes on to the next job.
	 *
	 * A program's own request goes only to a computer that answers those
	 * ($programs).
	 *
	 * @param string[] $models
	 * @return array{id:int,model:string,request?:array,path?:string,body?:string}|null
	 */
	public static function claimFor(int $host_id, array $models, bool $programs = false): ?array {
		$models = array_values(array_filter(array_map('strval', $models), 'strlen'));
		if (!$models) {
			return null;
		}
		$db = self::db();
		$held = $db->prepare("SELECT aij_ai_host_job_id, aij_model, aij_request, aij_handovers,
				(aij_claim_time > now() - interval '" . self::STREAMING_GRACE_SECONDS . " seconds'), aij_path FROM aij_ai_host_jobs
			WHERE aij_aih_ai_host_id = ? AND aij_status = 'running' ORDER BY aij_ai_host_job_id");
		$held->execute(array($host_id));
		foreach ($held->fetchAll(PDO::FETCH_NUM) as $row) {
			if ($row[2] !== null && (int)$row[3] < self::MAX_HANDOVERS) {
				$again = $db->prepare("UPDATE aij_ai_host_jobs SET aij_handovers = aij_handovers + 1, aij_claim_time = now()
					WHERE aij_ai_host_job_id = ? AND aij_aih_ai_host_id = ? AND aij_status = 'running' AND aij_request IS NOT NULL");
				$again->execute(array((int)$row[0], $host_id));
				if ($again->rowCount() > 0) {
					return self::handedOver((int)$row[0], (string)$row[1], (string)$row[2], $row[5]);
				}
				continue;
			}
			if ($row[2] === null && $row[4]) {
				// Answering, and handed over just now: this ask is an old one the
				// site was slow to reach, sent before the computer took the job.
				return null;
			}
			self::finish((int)$row[0], $host_id, false, $row[2] !== null
				? 'The computer was handed this request ' . self::MAX_HANDOVERS . ' times and never began to answer it.'
				: 'The computer stopped part way through the answer and did not say why.');
		}
		$in = implode(',', array_fill(0, count($models), '?'));
		// Inside a caller's transaction the row lock lasts until its commit; on
		// its own the claim is one short transaction.
		$own = !$db->inTransaction();
		if ($own) $db->beginTransaction();
		try {
			$pick = $db->prepare("SELECT aij_ai_host_job_id, aij_model, aij_request, aij_path FROM aij_ai_host_jobs
				 WHERE aij_status = 'waiting' AND aij_model IN ($in)" . ($programs ? '' : ' AND aij_path IS NULL') . "
				 ORDER BY (aij_priority = 'interactive') DESC, aij_ai_host_job_id
				 LIMIT 1 FOR UPDATE SKIP LOCKED");
			$pick->execute($models);
			$row = $pick->fetch(PDO::FETCH_NUM);
			if (!$row) {
				if ($own) $db->commit();
				return null;
			}
			$take = $db->prepare("UPDATE aij_ai_host_jobs
				SET aij_status = 'running', aij_aih_ai_host_id = ?, aij_claim_time = now(), aij_handovers = 1
				WHERE aij_ai_host_job_id = ?");
			$take->execute(array($host_id, (int)$row[0]));
			if ($own) $db->commit();
		} catch (Throwable $e) {
			if ($own) $db->rollBack();
			throw $e;
		}
		return self::handedOver((int)$row[0], (string)$row[1], (string)$row[2], $row[3]);
	}

	/** A job as the computer receives it: this site's own as `request`, a program's as the `body` it sent and its `path`. */
	private static function handedOver(int $id, string $model, string $request, ?string $path): array {
		$job = array('id' => $id, 'model' => $model);
		return $path === null
			? $job + array('request' => self::requestBody($request))
			: $job + array('path' => $path, 'body' => $request);
	}

	/**
	 * A stored request as the computer is to receive it. What was an object
	 * stays one: read into arrays, the {} of a tool that takes no parameters
	 * goes out as [], and the model refuses the whole request.
	 */
	private static function requestBody(string $json): array {
		$request = json_decode($json);
		return is_object($request) ? get_object_vars($request) : array();
	}

	/**
	 * Add streamed lines to a running job of $host_id; the request text goes
	 * from the row with the first of them. Returns the job's status
	 * after the append ('running' when it was added; 'cancelled' tells the
	 * computer to stop), or null when the job is not this host's.
	 *
	 * $at is where the part begins, in characters of the whole answer: one that
	 * came before, and whose reply the computer never heard, is not added twice.
	 */
	public static function append(int $job_id, int $host_id, string $lines, ?int $at = null): ?string {
		$db = self::db();
		if ($at !== null) {
			$q = $db->prepare("UPDATE aij_ai_host_jobs SET aij_stream = aij_stream || ?, aij_request = NULL
				WHERE aij_ai_host_job_id = ? AND aij_aih_ai_host_id = ? AND aij_status = 'running' AND char_length(aij_stream) = ?
				RETURNING aij_status");
			$q->execute(array($lines, $job_id, $host_id, $at));
			$status = $q->fetchColumn();
			return $status !== false ? (string)$status : self::statusFor($job_id, $host_id);
		}
		$q = $db->prepare("UPDATE aij_ai_host_jobs SET aij_stream = aij_stream || ?, aij_request = NULL
			WHERE aij_ai_host_job_id = ? AND aij_aih_ai_host_id = ? AND aij_status = 'running'
			RETURNING aij_status");
		$q->execute(array($lines, $job_id, $host_id));
		$status = $q->fetchColumn();
		if ($status !== false) {
			return (string)$status;
		}
		return self::statusFor($job_id, $host_id);
	}

	/** How the computer's answer to a program begins: its status and content type, said once. */
	public static function begin(int $job_id, int $host_id, int $code, string $type): void {
		$q = self::db()->prepare("UPDATE aij_ai_host_jobs SET aij_answer_code = ?, aij_answer_type = ?
			WHERE aij_ai_host_job_id = ? AND aij_aih_ai_host_id = ? AND aij_status = 'running' AND aij_answer_code IS NULL");
		$q->execute(array($code, mb_substr($type, 0, 100), $job_id, $host_id));
	}

	/** A job's status as its host sees it, or null when it is not that host's. */
	public static function statusFor(int $job_id, int $host_id): ?string {
		$q = self::db()->prepare("SELECT aij_status FROM aij_ai_host_jobs WHERE aij_ai_host_job_id = ? AND aij_aih_ai_host_id = ?");
		$q->execute(array($job_id, $host_id));
		$status = $q->fetchColumn();
		return $status === false ? null : (string)$status;
	}

	/** The host reports the end. Only a running job of its own moves; returns whether it did. */
	public static function finish(int $job_id, int $host_id, bool $ok, string $error = ''): bool {
		$q = self::db()->prepare("UPDATE aij_ai_host_jobs SET aij_status = ?, aij_error = ?, aij_request = NULL, aij_finish_time = now()
			WHERE aij_ai_host_job_id = ? AND aij_aih_ai_host_id = ? AND aij_status = 'running'");
		$q->execute(array($ok ? self::STATUS_DONE : self::STATUS_FAILED,
			$ok ? null : mb_substr($error !== '' ? $error : 'The computer did not say why.', 0, 500),
			$job_id, $host_id));
		return $q->rowCount() > 0;
	}

	/**
	 * What the reading side sees: the status, the error, the stream from
	 * character $offset on with the new offset, and how long ago the computer
	 * that has it was handed it. Null when the row is gone.
	 *
	 * @return array{status:string,error:?string,host_id:?int,text:string,offset:int,claimed_seconds:?float,code:?int,type:?string}|null
	 */
	public static function readFrom(int $job_id, int $offset): ?array {
		$q = self::db()->prepare("SELECT aij_status, aij_error, aij_aih_ai_host_id, char_length(aij_stream), substr(aij_stream, ?),
				EXTRACT(EPOCH FROM (now() - aij_claim_time)), aij_answer_code, aij_answer_type
			FROM aij_ai_host_jobs WHERE aij_ai_host_job_id = ?");
		$q->execute(array($offset + 1, $job_id));
		$row = $q->fetch(PDO::FETCH_NUM);
		if (!$row) {
			return null;
		}
		return array(
			'status'  => (string)$row[0],
			'error'   => $row[1] === null ? null : (string)$row[1],
			'host_id' => $row[2] === null ? null : (int)$row[2],
			'text'    => (string)$row[4],
			'offset'  => (int)$row[3],
			'claimed_seconds' => $row[5] === null ? null : max(0.0, (float)$row[5]),
			'code'    => $row[6] === null ? null : (int)$row[6],
			'type'    => $row[7] === null ? null : (string)$row[7],
		);
	}

	/** The reading side gives up or the person stopped: a waiting or running job is cancelled. */
	public static function cancel(int $job_id): void {
		$q = self::db()->prepare("UPDATE aij_ai_host_jobs SET aij_status = 'cancelled', aij_request = NULL, aij_finish_time = now()
			WHERE aij_ai_host_job_id = ? AND aij_status IN ('waiting', 'running')");
		$q->execute(array($job_id));
	}

	/** The reading side is finished with a job: the row, and the answer in it, go. */
	public static function release(int $job_id): void {
		$q = self::db()->prepare("DELETE FROM aij_ai_host_jobs WHERE aij_ai_host_job_id = ?");
		$q->execute(array($job_id));
	}

	/** Is $host_id working a job of this site's right now? */
	public static function hostBusy(int $host_id): bool {
		$q = self::db()->prepare("SELECT 1 FROM aij_ai_host_jobs WHERE aij_aih_ai_host_id = ? AND aij_status = 'running' LIMIT 1");
		$q->execute(array($host_id));
		return (bool)$q->fetchColumn();
	}

	/** A removed computer's running jobs fail, so nothing waits on it. */
	public static function failWaitingFor(int $host_id, string $error): void {
		$q = self::db()->prepare("UPDATE aij_ai_host_jobs SET aij_status = 'failed', aij_error = ?, aij_request = NULL, aij_finish_time = now()
			WHERE aij_aih_ai_host_id = ? AND aij_status = 'running'");
		$q->execute(array(mb_substr($error, 0, 500), $host_id));
	}

	/** Remove what a worker that died never released. */
	public static function purgeStale($window = 0): array {
		$q = self::db()->prepare("DELETE FROM aij_ai_host_jobs WHERE aij_create_time < now() - (INTERVAL '1 hour' * ?)");
		$q->execute(array(self::STALE_HOURS));
		$removed = $q->rowCount();
		return array(
			'removed' => $removed,
			'message' => $removed === 0 ? 'no relayed AI requests left behind' : $removed . ' relayed AI request(s) left behind',
		);
	}
}

/** Filters on the model's own columns only; the built-in query does them. */
class MultiAiHostJob extends SystemMultiBase {
	protected static $model_class = 'AiHostJob';
}
?>
