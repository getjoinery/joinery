<?php
require_once(__DIR__ . '/../includes/PathHelper.php');

require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/SingleRowAccessor.php'));
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));
require_once(PathHelper::getIncludePath('includes/Validator.php'));
require_once(PathHelper::getIncludePath('data/users_class.php'));

/**
 * @version 1.1 - err_context is stored as text, not escaped inside <pre>; context_text() reads either form
 */
class GeneralErrorException extends SystemBaseException {}

class GeneralError extends SystemBase {	public static $prefix = 'err';

	public static $tablename = 'err_general_errors';
	public static $access_class = 'restricted';
	public static $owner_column = false;
	public static $pkey_column = 'err_general_error_id';

	/** err_level of a PHP warning or notice: the code went on, but something in it is wrong. */
	const LEVEL_WARNING = 'Warning';

	/** err_level of a PHP deprecation: code a later PHP will refuse. */
	const LEVEL_DEPRECATED = 'Deprecated';

	/**
	 * The stored context as text. Rows written before it was stored as text
	 * hold it escaped inside <pre>; those are unwrapped here, so a reader
	 * never needs to know which form a row has.
	 */
	public static function context_text(string $stored): string {
		if (preg_match('#^<pre>(.*)</pre>$#s', $stored, $m)) {
			return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML401, 'UTF-8');
		}
		return $stored;
	}

	/** The err_level a warning-shaped ErrorException records as, or NULL for anything else. */
	public static function levelOf(\Throwable $e): ?string {
		if (!($e instanceof \ErrorException)) {
			return null;
		}
		$severity = $e->getSeverity();
		if (in_array($severity, array(E_WARNING, E_USER_WARNING, E_NOTICE, E_USER_NOTICE), true)) {
			return self::LEVEL_WARNING;
		}
		if (in_array($severity, array(E_DEPRECATED, E_USER_DEPRECATED), true)) {
			return self::LEVEL_DEPRECATED;
		}
		return null;
	}

	protected static $foreign_key_actions = [
		'err_usr_user_id' => ['action' => 'set_value', 'value' => User::USER_DELETED]
	];

	// The warning recorder asks whether the same place warned within the hour
	// (ErrorReference::logWarning()), and the retention sweep reads by age.
	public static $index_specifications = array(
		array('columns' => array('err_create_time')),
	);

	// Retention: the daily sweep deletes rows older than the window.
	// 0 in the setting means never purge. See docs/scheduled_tasks.md.
	public static $retention_policy = array(
		'label'          => 'Error log',
		'age_column'     => 'err_create_time',
		'age_unit'       => 'days',
		'window_setting' => 'error_log_retention_days',
	);

		/**
	 * Field specifications define database column properties and validation rules
	 * 
	 * Database schema properties (used by update_database):
	 *   'type' => 'varchar(255)' | 'int4' | 'int8' | 'text' | 'timestamp' | 'bool' | etc.
	 *   'is_nullable' => true/false - Whether NULL values are allowed
	 *   'serial' => true/false - Auto-incrementing field
	 * 
	 * Validation and behavior properties (used by SystemBase):
	 *   'required' => true/false - Field must have non-empty value on save
	 *   'default' => mixed - Default value for new records (applied on INSERT only)
	 *   'zero_on_create' => true/false - Set to 0 when creating if NULL (INSERT only)
	 * 
	 * Note: Timestamp fields are auto-detected based on type for smart_get() and export_as_array()
	 */
	public static $field_specifications = array(
	    // The free-text columns are `text`, not varchar(255). They receive raw
	    // exception and database messages, and the ones that overflow 255 are
	    // exactly the ones worth keeping: a constraint violation naming the table,
	    // the column and the failing row runs well past it, while a short message
	    // ("permission denied") fits. A too-long value does not truncate — the
	    // insert recording the error fails on its own length limit and the error
	    // is lost entirely. Postgres stores varchar(n) and text identically, so
	    // there is no cost to the width.
	    'err_general_error_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
	    'err_error' => array('type'=>'text'),
	    'err_code' => array('type'=>'varchar(32)'),
	    'err_usr_user_id' => array('type'=>'int4'),
	    'err_description' => array('type'=>'text'),
	    'err_file' => array('type'=>'text'),
	    'err_line' => array('type'=>'varchar(32)'),
	    'err_context' => array('type'=>'text'),
	    'err_path' => array('type'=>'text'),
	    'err_message' => array('type'=>'text'),
	    'err_level' => array('type'=>'varchar(255)'),
	    'err_create_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
	);

function display_time($session) {
		return $this->get_local('err_log_time', 'D, d M Y H:i:s');
	}	

	/**
	 * Instance method for logging errors following standard SystemBase patterns
	 * 
	 * @param \Throwable $exception The exception to log
	 * @param array $session Session data (optional)
	 * @param array $request Request data (optional)
	 * @return int|null The saved row's id, which an error page or envelope
	 *                  carries as its error reference (ErrorReference)
	 */
	public function logError(\Throwable $exception, $session = [], $request = []) {
		$session_obj = SessionControl::get_instance();
		$dbhelper = DbConnector::get_instance();
		
		// Sanitize data
		$safe_session = self::sanitizeSessionData($session);
		$safe_request = self::sanitizeSessionData($request);
		
		$error_context = $exception->getTraceAsString() . "\r\n \r\n REQUEST_URI: " .
		                 ($_SERVER['REQUEST_URI'] ?? '(cli)') . "\r\n \r\n \$_SESSION: " .
		                 print_r($safe_session, true) . ' $_REQUEST: ' . 
		                 print_r($safe_request, true);
		
		// Set fields using standard model methods
		if ($exception instanceof PDOException) {
			$this->set('err_level', 'Database Error');
			$error_context .= 'POSTGRES DEBUG INFO:';
			if(count($dbhelper->query_history)){
				$error_context .= print_r($dbhelper->query_history, true);
			}
			if(count($dbhelper->last_query_params)){
				$error_context .= print_r($dbhelper->last_query_params, true);
			}
		} else if (self::levelOf($exception) !== null) {
			$this->set('err_level', self::levelOf($exception));
		} else {
			$this->set('err_level', 'Exception');
		}
		
		// Stored as text; whoever shows it escapes it (context_text()).
		
		$message = $exception->getMessage();

		// An exception thrown while this process holds sealed plaintext can quote
		// it — a validation failure naming the offending value, a driver error
		// echoing a bound parameter, a stack frame carrying a truncated argument.
		// This table is readable by anyone with database access and has no unlock
		// window, so on a hot process the row keeps the reference and drops the
		// prose: exception type, file and line are what make an error findable in
		// the file log, and none of them came out of the vault. The full message
		// and trace still reach logs/error.log, which is where a developer reads
		// them anyway. See specs/implemented/sealed_content_egress.md § Layer 3.
		require_once(PathHelper::getIncludePath('includes/SealedEgressGuard.php'));
		$file = $exception->getFile();
		if (SealedEgressGuard::isHot()) {
			$message = self::withheldReference($exception);
			$error_context = '(withheld — thrown while holding sealed content)';
			// Even a path can exceed the threshold. The tail is the part that
			// identifies the file, so that is what survives the cap.
			$file = substr($file, -SealedEgressGuard::THRESHOLD);
		}

		$this->set('err_code', $exception->getCode());
		$this->set('err_file', $file);
		$this->set('err_line', $exception->getLine());
		$this->set('err_context', $error_context);
		$this->set('err_message', $message);

		if($session_obj->get_user_id()){
			$this->set('err_usr_user_id', $session_obj->get_user_id());
		}
		
		// Recording an error is something the server does on its own, on
		// whatever request happened to fail — including a GET. Without the
		// opt-in, every error on a GET logs a second entry complaining that
		// the first one persisted data.
		SystemBase::server_initiated_write(function () { $this->save(); });
		return $this->key ? intval($this->key) : null;
	}

	/**
	 * A findable pointer to an error whose text cannot be stored: type, file and
	 * line, kept short enough that the hot-turn rule reads it as a reference
	 * rather than a copy. Bounded by the guard's own threshold so the two can
	 * never drift apart.
	 */
	private static function withheldReference(\Throwable $exception): string {
		$reference = get_class($exception) . '@' . basename($exception->getFile())
		           . ':' . $exception->getLine();
		return substr($reference, 0, SealedEgressGuard::THRESHOLD);
	}

	private static function sanitizeSessionData($data) {
		if (!is_array($data)) {
			return $data;
		}
		
		$safe_data = $data;
		
		// Remove sensitive keys
		$sensitive_keys = ['password', 'token', 'csrf', 'api_key', 'secret', 'credit_card', 'cvv', 'pin'];
		
		foreach ($sensitive_keys as $key) {
			if (isset($safe_data[$key])) {
				$safe_data[$key] = '[REDACTED]';
			}
			// Also check with different cases and patterns
			foreach ($safe_data as $k => $v) {
				if (stripos($k, $key) !== false) {
					$safe_data[$k] = '[REDACTED]';
				}
			}
		}
		
		// Handle nested arrays recursively
		array_walk_recursive($safe_data, function(&$value, $k) use ($sensitive_keys) {
			foreach ($sensitive_keys as $key) {
				if (stripos($k, $key) !== false) {
					$value = '[REDACTED]';
				}
			}
		});
		
		return $safe_data;
	}
		
}

class MultiGeneralError extends SystemMultiBase {
	protected static $model_class = 'GeneralError';

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = [];

		if (isset($this->options['user_id'])) {
			$filters['err_usr_user_id'] = [$this->options['user_id'], PDO::PARAM_INT];
		}

		return $this->_get_resultsv2('err_general_errors', $filters, $this->order_by, $only_count, $debug);
	}

}

?>
