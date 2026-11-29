<?php
require_once('PathHelper.php');
require_once('SystemBase.php');
require_once('ThemeHelper.php');
require_once('PluginHelper.php');
require_once('DnsResolver.php');
require_once('CurrencyHelper.php');

class LibraryFunctions {

	/**
	 * True only on an actual form POST. Use this — never `if($input)` — to guard
	 * a logic function's save/mutate/redirect handler.
	 *
	 * `$input` (array_merge($_GET, $_POST)) is never empty on a GET: the Apache
	 * rewrite leaves `__route` in $_GET, and edit pages also carry the record id,
	 * so `if($input)` fires the save path on mere page-open. The correct "was the
	 * form submitted" signal is the HTTP method.
	 */
	public static function isFormSubmission(): bool {
		return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
	}

	/** A byte count people read: '193 bytes', '24 KB', '2.4 MB', '1.2 GB'. */
	public static function format_bytes($bytes): string {
		$bytes = max(0, (int)$bytes);
		if ($bytes >= 1073741824) {
			return round($bytes / 1073741824, 1) . ' GB';
		}
		if ($bytes >= 1048576) {
			return round($bytes / 1048576, 1) . ' MB';
		}
		if ($bytes >= 1024) {
			return round($bytes / 1024) . ' KB';
		}
		return $bytes . ' bytes';
	}


	/**
	 * Normalize a timestamp for an API payload: UTC, 'Y-m-d H:i:s', seconds
	 * precision (the API contract format — see docs/api.md § Contract).
	 * Accepts a DateTime, a raw DB string (with or without fractional
	 * seconds), or null/''. Returns the contract string, or null for empty
	 * and unparseable input (never a fabricated date).
	 */
	public static function api_timestamp($value) {
		if ($value instanceof DateTime) {
			return $value->format('Y-m-d H:i:s');
		}
		if ($value === null || $value === '') {
			return null;
		}
		// Raw DB values are already UTC 'Y-m-d H:i:s[.uuuuuu]' — trim, don't parse.
		if (is_string($value) && preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})(\.\d+)?$/', $value, $m)) {
			return $m[1];
		}
		return null;
	}

	/**
	 * Returns the installed Joinery release version in major.minor.patch form.
	 *
	 * Authoritative source is `public_html/VERSION` (baked into the release tarball by
	 * publish_upgrade). Falls back to `stg_settings.system_version` during the transition
	 * period before sites have a VERSION file. Cached per-request.
	 *
	 * Returns empty string if neither source is available — callers enforcing requirements
	 * should treat that as fail-closed.
	 */
	public static function get_joinery_version() {
		static $cached = null;
		if ($cached !== null) return $cached;

		$version_file = PathHelper::getIncludePath('VERSION');
		if (is_file($version_file)) {
			$v = trim(file_get_contents($version_file));
			if ($v !== '') {
				$cached = $v;
				return $cached;
			}
		}

		// Transition fallback: read the DB setting. Remove once all sites ship VERSION.
		try {
			$settings = Globalvars::get_instance();
			$v = trim($settings->get_setting('system_version', true, true) ?? '');
			$cached = $v;
		} catch (Throwable $e) {
			$cached = '';
		}
		return $cached;
	}

	// Function translate_data_types() has been moved to DatabaseUpdater class.
	// It was database-specific and only used by DatabaseUpdater.
	
	// Function extract_length_from_spec() has been removed.
	// It was only used once and has been inlined in ModelTester.php

	/**
	 * splits single name string into salutation, first, last, suffix
	 * 
	 * @param string $name
	 * @return array
	 */
	public static function doSplitName($name)
	{
		$results = array();

		$r = explode(' ', $name);
		$size = count($r);

		//check first for period, assume salutation if so
		if (mb_strpos($r[0], '.') === false)
		{
			$results['salutation'] = '';
			$results['first'] = $r[0];
		}
		else
		{
			$results['salutation'] = $r[0];
			$results['first'] = $r[1];
		}

		//check last for period, assume suffix if so
		if (mb_strpos($r[$size - 1], '.') === false)
		{
			$results['suffix'] = '';
		}
		else
		{
			$results['suffix'] = $r[$size - 1];
		}

		//combine remains into last
		$start = ($results['salutation']) ? 2 : 1;
		$end = ($results['suffix']) ? $size - 2 : $size - 1;

		$last = '';
		for ($i = $start; $i <= $end; $i++)
		{
			$last .= ' '.$r[$i];
		}
		$results['last'] = trim($last);

		return $results;
	}

	static function SentenceCase($string) { 
		$sentences = preg_split('/([.?!]+)/', $string, -1, PREG_SPLIT_NO_EMPTY|PREG_SPLIT_DELIM_CAPTURE); 
		$new_string = ''; 
		foreach ($sentences as $key => $sentence) { 
			$new_string .= ($key & 1) == 0? 
				ucfirst(strtolower(trim($sentence))) : 
				$sentence.' '; 
		} 
		return trim($new_string); 
	}

	static function Pluralize($amount, $word) {
		if ($amount == 1) {
			return $amount . ' ' . $word;
		} else {
			return $amount . ' ' . $word . 's';
		}
	}

	static function bool_to_english($input, $truevalue, $falsevalue){
		if($input == TRUE){
			return $truevalue;
		}
		else{
			return $falsevalue;
		}
	}

	static function display_404_page(): never {
		$settings = Globalvars::get_instance();

		$theme_template = $settings->get_setting('theme_template');
		
		// Only check directory themes
		$theme_file = null;
		if (ThemeHelper::themeExists($theme_template)) {
			$theme_file = PathHelper::getBasePath() . '/theme/'.$theme_template.'/404.php';
		}

		$base_file = PathHelper::getBasePath() . '/views/404.php';

		http_response_code(404);
		if($theme_file && file_exists($theme_file)){
			//WE WANT A FILE PATH
			require_once($theme_file);
			exit();
		}
		elseif(file_exists($base_file)){
			//WE WANT A FILE PATH
			require_once($base_file);
			exit();
		}
		else{
			echo 'Could not find Error 404 template file.';	
			exit();
		}

	}		
	
	//RETURNS A LIST OF FULL PATHS FOR ALL FILES IN A DIRECTORY
	//PATH FORMAT IS EITHER FULL OR FILENAME
	static function list_files_in_directory($directory, $path_format='full'){
		$files_list = array();

		if(!is_dir($directory)){
			echo 'ERROR: This directory does not exist: '. $directory;
			exit;
		}		
		
		if ($handle = opendir($directory)) {
			while (false !== ($file = readdir($handle))) {
				if ('.' === $file) continue;
				if ('..' === $file) continue;
				if($path_format == 'full'){
					$files_list[] = $directory.'/'.$file;
				}
				else{
					$files_list[] = $file;
				}
			}
			closedir($handle);
		}	
		return $files_list;		
	}
	
	//RETURNS A LIST OF FULL PATHS FOR ALL DIRECTORIES IN A DIRECTORY
	//PATH FORMAT IS EITHER FULL OR FILENAME
	static function list_directories_in_directory($directory, $path_format='full'){	
		
		if(!is_dir($directory)){
			echo 'ERROR: This directory does not exist: '. $directory;
			exit;
		}
		
		$directories = array();
		$files = LibraryFunctions::list_files_in_directory($directory, 'full');
		foreach($files as $file){
			if(is_dir($file)){
				$directories[] = basename($file);
			}
		}
		return $directories;	
	}
	
	static function list_plugins($plugin_dir = NULL){
		if(!$plugin_dir){
			$plugin_dir = PathHelper::getBasePath()."/plugins";
		}

		return LibraryFunctions::list_directories_in_directory($plugin_dir, 'filename');
	}
	
	
	
	
	// Function get_plugin_file_path() has been removed.
	// Use PathHelper::getIncludePath('plugins/plugin_name/path/to/file.php') instead.
	// Example: PathHelper::getIncludePath('plugins/bookings/data/bookings_class.php')
	
	
	
	// Function get_logic_file_path() has been removed.
	// Use require_once(PathHelper::getThemeFilePath('filename.php', 'logic')) instead.
	// This provides proper theme and plugin override support.
	
	/**
	 * Whether the request arrived over https. What the server itself knows
	 * (HTTPS, port 443, REQUEST_SCHEME) is always believed; a proxy's word for
	 * it (X-Forwarded-Proto, -Ssl, -Port, Forwarded proto=) only when
	 * forwarded_headers_trusted() says the connection came from a proxy we know.
	 */
	static function isSecure()
	{
		if (( ! empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
			|| (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443)
			|| (isset($_SERVER['REQUEST_SCHEME']) && $_SERVER['REQUEST_SCHEME'] == 'https')) {
			return true;
		}
		if (!self::forwarded_headers_trusted()) {
			return false;
		}
		return ( ! empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https')
			|| ( ! empty($_SERVER['HTTP_X_FORWARDED_SSL']) && $_SERVER['HTTP_X_FORWARDED_SSL'] == 'on')
			|| (isset($_SERVER['HTTP_X_FORWARDED_PORT']) && $_SERVER['HTTP_X_FORWARDED_PORT'] == 443)
			|| ( ! empty($_SERVER['HTTP_FORWARDED']) && preg_match('/proto=https/i', $_SERVER['HTTP_FORWARDED']));
	}

	/**
	 * May this request's forwarding headers be believed? Only when the
	 * connection they came on is from a proxy we know. Any client can send
	 * X-Forwarded-Proto; believing it from anyone let one curl teach a plain
	 * http site that it serves https.
	 *
	 * Behind Cloudflare or a host's proxy, mod_remoteip has already put the
	 * visitor in REMOTE_ADDR, so PHP cannot see the peer itself. Apache can:
	 * joinery-remoteip.conf (host_housekeeping.sh) sets JOINERY_FORWARDER_KNOWN
	 * on every request and JOINERY_FORWARDER_TRUSTED when the connection's
	 * address differs from the client's, which happens only when mod_remoteip
	 * walked X-Forwarded-For from a proxy it trusts (Cloudflare's edge ranges,
	 * a container's gateway, a trust_forwarder address). Those are environment
	 * variables, which a client cannot send. Where REMOTE_ADDR is still the
	 * peer, a loopback peer (a gateway on this machine) or a Cloudflare edge
	 * (mod_remoteip not loaded) is trusted too. After an internal redirect
	 * Apache prefixes them REDIRECT_.
	 *
	 * An Apache configuration written before these variables existed sets
	 * neither; the headers are believed there as they always were, until host
	 * housekeeping rewrites the file (every converge, every container start).
	 */
	static function forwarded_headers_trusted() {
		$env = function ($name) {
			return !empty($_SERVER[$name]) || !empty($_SERVER['REDIRECT_' . $name]);
		};
		if (!$env('JOINERY_FORWARDER_KNOWN')) {
			return true;
		}
		if ($env('JOINERY_FORWARDER_TRUSTED')) {
			return true;
		}
		$peer = (string)($_SERVER['REMOTE_ADDR'] ?? '');
		return IpAddress::inPrefix($peer, '127.0.0.0/8')
			|| IpAddress::inPrefix($peer, '::1/128')
			|| SessionControl::ip_is_cloudflare_edge($peer);
	}
	
	/**
	 * The protocol to build a URL with when protocol_mode is 'auto'.
	 *
	 * 'auto' means "work it out from the request" — which is fine in a browser and
	 * useless everywhere else. A scheduled task, a CLI script or a queued email has
	 * no request to inspect, so the naive answer is a guess, and it guessed http:
	 * every link the platform mailed out from cron pointed at plain HTTP, on sites
	 * that only serve HTTPS.
	 *
	 * The site knows the answer, though — it just was not writing it down. So
	 * rather than guessing, take the first thing that is actually evidence:
	 *
	 *   1. The live request, when there is one. Ground truth.
	 *   2. What live requests were seen to arrive on last time, recorded by (1).
	 *      This is what makes the result correct for an HTTP-ONLY site as well as
	 *      a TLS one: neither is assumed, both are observed. An http-only
	 *      deployment observes http and keeps getting http.
	 *   3. http, only on a deployment that has never served a web request at all.
	 *      Conservative on purpose — an http link to a TLS site redirects, whereas
	 *      an https link to a site with no TLS simply fails.
	 *
	 * An operator who wants to state the answer outright already can: setting
	 * protocol_mode to 'http' or 'https' bypasses all of this. Observation exists
	 * only to make 'auto' mean something outside a browser.
	 *
	 * @return string 'http' or 'https'
	 */
	static function detect_protocol() {
		if (self::has_request_context()) {
			$observed = self::isSecure() ? 'https' : 'http';
			self::remember_protocol($observed);
			return $observed;
		}

		return self::resolve_scheme('auto', (string)Globalvars::get_instance()
			->get_setting('protocol_observed_scheme', true, true), null);
	}

	/**
	 * The scheme a link is built on, from the two settings and the request.
	 *
	 * Pure: everything it needs is handed in, so it can be asked what it would
	 * do for any combination without touching the settings table. get_absolute_url()
	 * and detect_protocol() feed it the live values.
	 *
	 * @param string      $protocol_mode    'http' | 'https' | 'https_redirect' | 'auto' ('' = auto)
	 * @param string      $observed_scheme  protocol_observed_scheme — what the last real
	 *                                      request arrived on, or '' if never served one
	 * @param string|null $request_scheme   the scheme of the request being served, or
	 *                                      null when running headless (cron, CLI)
	 * @return string 'http' or 'https'
	 */
	static function resolve_scheme($protocol_mode, $observed_scheme, $request_scheme) {
		switch ((string)$protocol_mode ?: 'auto') {
			case 'http':
				return 'http';
			case 'https':
			case 'https_redirect':
				return 'https';
		}
		// auto: the request being served knows its own scheme. Headless code
		// uses what a real request recorded; a site that has never served one
		// gets http, which redirects to https where that is on, rather than an
		// https link nobody could reach on an http-only site.
		if ($request_scheme === 'http' || $request_scheme === 'https') {
			return $request_scheme;
		}
		$remembered = strtolower(trim((string)$observed_scheme));
		if ($remembered === 'http' || $remembered === 'https') {
			return $remembered;
		}
		return 'http';
	}

	/** True when this process is serving a web request rather than running headless. */
	static function has_request_context() {
		return php_sapi_name() !== 'cli' && !empty($_SERVER['REQUEST_METHOD']);
	}

	/**
	 * Called once per dynamic request by the front controller: note the protocol
	 * this request arrived on so headless code can build correct links later.
	 *
	 * Only meaningful while protocol_mode is 'auto' — every other mode states the
	 * answer outright and needs no observation. Costs nothing in the steady state:
	 * the value is compared against the already-loaded settings cache and only
	 * written when it has actually changed.
	 */
	static function observe_protocol() {
		try {
			$settings = Globalvars::get_instance();
			if (($settings->get_setting('protocol_mode') ?: 'auto') !== 'auto') {
				return;
			}
			if (!self::has_request_context()) {
				return;
			}
			self::remember_protocol(self::isSecure() ? 'https' : 'http');
		} catch (Throwable $e) {
			// Observing is a convenience for other processes; never let it affect
			// the request that happened to be doing the observing.
		}
	}

	/**
	 * Record the scheme a real request arrived on, so headless code can use it.
	 *
	 * Compares against the cached settings value first and only writes when it has
	 * genuinely changed, so the steady state costs no query at all. The write is a
	 * single conditional UPDATE, making a concurrent write harmless, and is
	 * best-effort — failing to remember must never break the page that observed it.
	 */
	private static function remember_protocol($observed) {
		$settings = Globalvars::get_instance();
		$known = strtolower(trim((string)$settings->get_setting('protocol_observed_scheme', true, true)));
		if (self::next_observed_scheme($known, $observed) === $known) {
			return; // already recorded — the common case, and it costs nothing
		}
		try {
			// Raw rather than Setting::put(): this runs on every dynamic request
			// and the IS DISTINCT FROM clause is what makes it a no-op once the
			// answer has settled. put() would write a row every time.
			$db = DbConnector::get_instance()->get_db_link();
			$stmt = $db->prepare(
				"UPDATE stg_settings SET stg_value = ?
				 WHERE stg_name = 'protocol_observed_scheme' AND stg_value IS DISTINCT FROM ?");
			// Observation, on whatever request saw it, page views included.
			SystemBase::server_initiated_write(function () use ($stmt, $observed) { $stmt->execute(array($observed, $observed)); });
		} catch (Throwable $e) {
			error_log('LibraryFunctions: could not record the observed protocol — ' . $e->getMessage());
		}
	}

	/**
	 * What protocol_observed_scheme should hold after a request on $observed,
	 * given it holds $known. Pure.
	 *
	 * https is written whenever a request arrives on it; http only while
	 * nothing better is known. Once a site has served https, one request that
	 * reaches PHP over plain http (a health check or probe on the origin) does
	 * not teach headless code to build http links: it did, and the management
	 * node then failed to find its own row by URL for a minute and cleared its
	 * own incidents, which came back and mailed every superadmin again. A site
	 * moved from https back to http states it with protocol_mode.
	 */
	public static function next_observed_scheme($known, $observed) {
		$known = strtolower(trim((string)$known));
		if ($observed === 'https') {
			return 'https';
		}
		if ($observed === 'http' && $known !== 'https') {
			return 'http';
		}
		return $known;
	}

	//GENERATES ABSOLUTE URLS USING PROTOCOL_MODE SETTING
	static function get_absolute_url($path = '') {
		$settings = Globalvars::get_instance();
		$protocol_mode = $settings->get_setting('protocol_mode') ?: 'auto';

		// detect_protocol() also records the scheme a real request arrived on;
		// resolve_scheme() is the rule both paths share.
		$protocol = ($protocol_mode === 'http' || $protocol_mode === 'https' || $protocol_mode === 'https_redirect')
			? self::resolve_scheme($protocol_mode, '', null)
			: self::detect_protocol();

		// Get host from webDir, stripping any protocol, otherwise use current host
		$webDir = $settings->get_setting('webDir');
		if ($webDir) {
			// Strip protocol if present, otherwise use as-is
			$host = preg_replace('#^https?://#', '', $webDir);
			// Remove trailing slash if present
			$host = rtrim($host, '/');
		} else {
			$host = $_SERVER['HTTP_HOST'];
		}
		
		// A path is relative to the site root whether or not the caller wrote
		// its leading slash: 'recovery-verify' must not run into the host.
		$path = (string)$path;
		if ($path !== '' && strpos('/?#', $path[0]) === false) {
			$path = '/' . $path;
		}
		return $protocol . '://' . $host . $path;
	}
	
	static function get_tables_and_columns($table_name = null){
		$dbhelper = DbConnector::get_instance();
		$dblink = $dbhelper->get_db_link();

		if ($table_name !== null) {
			// Optimized query for single table
			$sql = "SELECT 
				t.table_name,
				array_agg(c.column_name::text) as columns
			FROM
				information_schema.tables t
			INNER JOIN information_schema.columns c ON
				t.table_name = c.table_name
			WHERE
				t.table_schema = 'public'
				AND c.table_schema = 'public'
				AND t.table_name = :table_name
			GROUP BY t.table_name";
			
			try {
				$q = $dblink->prepare($sql);
				$q->bindParam(':table_name', $table_name, PDO::PARAM_STR);
				$q->execute();
				$q->setFetchMode(PDO::FETCH_OBJ);
			} catch(PDOException $e) {
				$dbhelper->handle_query_error($e);
			}
		} else {
			// Existing query for all tables (unchanged)
			$sql = '		select
				t.table_name,
				array_agg(c.column_name::text) as columns
			from
				information_schema.tables t
			inner join information_schema.columns c on
				t.table_name = c.table_name
			where
				t.table_schema = \'public\'
				--and t.table_type= \'BASE TABLE\'
				and c.table_schema = \'public\'
			group by t.table_name;	';
			
			try {
				$q = $dblink->prepare($sql);
				$q->execute();
				$q->setFetchMode(PDO::FETCH_OBJ);
			} catch(PDOException $e) {
				$dbhelper->handle_query_error($e);
			}
		}
		
		$tables_and_columns = array();
		while ($row = $q->fetch()) {
			$table_name = $row->table_name;
			$columns = $row->columns;
			$columns_array = explode(',', trim($columns, '{}'));
			
			foreach($columns_array as $column){
				$tables_and_columns[$table_name][] = $column;
			}
		}	
			
		return $tables_and_columns;
		
	}

	static function titleUrlSafe($title){
		// Transforms a title to be used in url
		$title = preg_replace('/[^0-9a-zA-Z-]+/', '-', $title);
		$title = preg_replace('/-+/', '-', $title);
		// Make sure the string can't start or end with a dash
		$title = preg_replace('/(^-)|(-$)/', '', $title);
		return $title;
	}

	static function Redirect($new_page) {
		//header('HTTP/1.1 301 Moved Permanently');
		header('Location: ' . $new_page);
		return true;
	}

	// Renders implicit-consent copy adapted to which Terms/Privacy URLs are
	// configured. Returns '' when neither is set so callers can omit the
	// surrounding markup.
	static function consent_copy($action_verb = 'continuing') {
		$settings = Globalvars::get_instance();
		$terms = trim((string)$settings->get_setting('terms_url'));
		$privacy = trim((string)$settings->get_setting('privacy_url'));
		$verb = htmlspecialchars($action_verb, ENT_QUOTES, 'UTF-8');
		$terms_link = $terms !== '' ? '<a href="' . htmlspecialchars($terms, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener">Terms of Use</a>' : null;
		$privacy_link = $privacy !== '' ? '<a href="' . htmlspecialchars($privacy, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener">Privacy Policy</a>' : null;
		if ($terms_link && $privacy_link) {
			return "By {$verb}, you agree to our {$terms_link} and {$privacy_link}.";
		}
		if ($terms_link) {
			return "By {$verb}, you agree to our {$terms_link}.";
		}
		if ($privacy_link) {
			return "By {$verb}, you agree to our {$privacy_link}.";
		}
		return '';
	}

	static function IsValidEmail($email) {
		if (preg_match('/^[A-Z0-9._%+\\-\\#!$%&\'*\/=?^_`{}|~]+@[A-Z0-9.-]+\.[A-Z]{2,10}$/i', $email) === 0) {
			return false;
		}
		// DNS MX-with-A-fallback check (fail-open), when it applies.
		if (!self::emailDomainCheckApplies()) {
			return true;
		}
		$domain = substr($email, strrpos($email, '@') + 1);
		return DnsResolver::domainAcceptsMail($domain);
	}

	/**
	 * Whether an address's domain must be shown to accept mail: the DNS half of
	 * email validation, which catches a person mistyping their domain. Off when
	 * the site turns email_validation_mx_check off. The syntax half always
	 * applies. An account the server makes for itself (page_probe's viewer, the
	 * provisioning and support-desk accounts) has a username and no email, so
	 * there is no address to check.
	 */
	public static function emailDomainCheckApplies(): bool {
		return (string)Globalvars::get_instance()->get_setting('email_validation_mx_check') !== '0';
	}

	
	//CONVERT NESTED OBJECT TO PHP ARRAY
	static function objToArray($obj, &$arr){ 

		if(!is_object($obj) && !is_array($obj)){
			$arr = $obj;
			return $arr;
		}

		foreach ($obj as $key => $value)
		{
			if (!empty($value))
			{
				$arr[$key] = array();
				LibraryFunctions::objToArray($value, $arr[$key]);
			}
			else
			{
				$arr[$key] = $value;
			}
		}
		return $arr;
	}

	static function VariableLengthHash($str, $len, $salt=NULL) {
		if (!$salt) {
			return substr(sha1($str . 'p5TrupraCrust3me9ac5atH3veTus2fravA9ruvekupRATre9Huc24rekanAtre5'), 0, $len);
		}
		return substr(sha1($str . $salt), 0, $len);
	}

	static function encode($id, $salt=NULL) {
		if (!is_numeric($id) or $id < 1) {return FALSE;}
		$id = (int)$id;
		if ($id > pow(2,31)) {return FALSE;}
		$segment1 = self::VariableLengthHash($id,10,$salt);
		$segment2 = self::VariableLengthHash($segment1,8,$salt);
		$dec      = (int)base_convert($segment2,16,10);
		$dec      = ($dec>$id)?$dec-$id:$dec+$id;
		$segment2 = base_convert($dec,10,16);
		$segment2 = str_pad($segment2,8,'0',STR_PAD_LEFT);
		$segment3 = self::VariableLengthHash($segment1.$segment2,2,$salt);
		$hex      = $segment1.$segment2.$segment3;
		$bin      = pack('H*',$hex);
		$oid      = base64_encode($bin);
		$oid      = str_replace(array('+','/','='),array('$',':',''),$oid);
		return $oid;
	} 

	static function decode($oid, $salt=NULL) {
		if (!is_string($oid) || !preg_match('/^[A-Z0-9\:\$]{12,15}$/i',$oid)) {return 0;}
		$oid      = str_replace(array('$',':'),array('+','/'),$oid);
		$bin      = base64_decode($oid);
		$hex      = unpack('H*',$bin); $hex = $hex[1];
		if (!preg_match('/^[0-9a-f]{20}$/',$hex)) {return 0;}
		$segment1 = substr($hex,0,10);
		$segment2 = substr($hex,10,8);
		$segment3 = substr($hex,18,2);
		$exp2     = self::VariableLengthHash($segment1,8,$salt);
		$exp3     = self::VariableLengthHash($segment1.$segment2,2,$salt);
		if ($segment3 != $exp3) {return 0;}
		$v1       = (int)base_convert($segment2,16,10);
		$v2       = (int)base_convert($exp2,16,10);
		$id       = abs($v1-$v2);
		return $id;
	}

	static function EncodeWithChecksum($key) {
		$key |= $key << 20;
		$checksum = $key % 1024;
		$key |= $checksum << 52;
		return $key;
	}

	static function DecodeWithChecksum($code) {
   		$checksum = $code >> 52;
		if ((($code & 0xFFFFFFFFFFFF) % 1024) != $checksum) {
			return NULL;
		}
		return ($code & 0xFFFFFFFF00000) >> 20;
	}

	static function write_to_log($type, $entry){

		$dbhelper = DbConnector::get_instance();
		$dblink = $dbhelper->get_db_link();

		$sql = "INSERT INTO slg_system_logs (slg_type, slg_log_entry) VALUES (:slg_type, :slg_log_entry)";
		try{

			$q = $dblink->prepare($sql);
			$q->bindValue(':slg_type', $type, PDO::PARAM_STR);
			$q->bindValue(':slg_log_entry', $entry, PDO::PARAM_STR);
			$q->execute();
		}
		catch(PDOException $e){
			$dbhelper->handle_query_error($e);
		}

		return TRUE;
	}

	static function GetLocationData($zip_code=NULL, $city=NULL, $state=NULL) {
		return FALSE;
		/*
		$sql = NULL;
		if ($zip_code) {
			$sql = "SELECT x(zip_code_proj_m), y(zip_code_proj_m), zip_longitude, zip_latitude, zip_timezone
				FROM zips.zip_codes
				WHERE zip_code_id = ? LIMIT 1";
			$bind_params[] = array($zip_code, PDO::PARAM_INT);
			$display_address = $zip_code;
		} else if ($city && $state) {
			$sql = "SELECT x(zip_code_proj_m), y(zip_code_proj_m), zip_longitude, zip_latitude, zip_timezone
				FROM zips.zip_codes
				WHERE zip_city = ? AND zip_state = ? LIMIT 1";
			$bind_params[] = array($city, PDO::PARAM_STR);
			$bind_params[] = array($state, PDO::PARAM_STR);
			$display_address = $city . ', ' . $state;
		}

		if ($sql === NULL) {
			return FALSE;
		}

		$dbhelper = DbConnector::get_instance();
		$dblink = $dbhelper->get_db_link();

		try {
			$q = $dblink->prepare($sql);
			for($i=1;$i<=count($bind_params);$i++) {
				$q->bindValue($i, $bind_params[$i-1][0], $bind_params[$i-1][1]);
			}
			$q->execute();
			$q->setFetchMode(PDO::FETCH_OBJ);
		} catch(PDOException $e){
			$dbhelper->handle_query_error($e);
		}
		$user_coords = $q->fetch();

		if ($user_coords) {
			return array(
				'x_coord' => $user_coords->x,
				'y_coord' => $user_coords->y,
				'lat_coord' => $user_coords->zip_latitude,
				'lon_coord' => $user_coords->zip_longitude,
				'disp_addr' => $display_address,
				'timezone' => $user_coords->zip_timezone
			);
		}
		return FALSE;
		*/
	}

	static function str_rand($length=8) {
		return substr(bin2hex(random_bytes(ceil($length / 2))), 0, $length);
	}

	static function random_string($length=16) {
		$chars = 'abcdefghijklmnopqrstuvwxyz0123456789';
		$max = strlen($chars) - 1;
		$string = '';
		for ($i = 0; $i < $length; $i++) {
			$string .= $chars[random_int(0, $max)];
		}
		return $string;
	}

	static function any_state_to_abbr($state) {
		if (strlen($state) == 2) {
			return strtoupper($state);
		}

		return self::state_to_abbr(ucwords(strtolower($state)));
	}

	static function state_to_abbr($fullstate) {
		require_once(PathHelper::getIncludePath('data/users_addrs_class.php'));
		$abbrev = array_search($fullstate, Address::$states);
		return $abbrev;
	}

	static function getCityStateFromIP($ip){
		/*
		$ipnum = ip2long($ip);

		$dbhelper = DbConnector::get_instance();
		$dblink = $dbhelper->get_db_link();
		$sql = "
			SELECT region,city FROM geoip.locations
			WHERE id =
				(SELECT location_id FROM geoip.blocks
				WHERE start_ip <= :ip AND :ip <= end_ip LIMIT 1)
				AND city != ''";
		try {
			$q = $dblink->prepare($sql);
			$q->bindValue(':ip', $ipnum, PDO::PARAM_INT);
			$q->execute();
		}
		catch(PDOException $e){
			$dbhelper->handle_query_error($e);
		}
		$q->setFetchMode(PDO::FETCH_OBJ);

		$ipinfo = $q->fetch();

		if ($ipinfo)	{
			return array(ucwords(strtolower($ipinfo->city)), LibraryFunctions::any_state_to_abbr($ipinfo->region));
		}
		*/

		return FALSE;
	}

	static function array_to_object($array = array()) {
		if (!empty($array)) {
			$data = false;

			foreach ($array as $akey => $aval) {
				$data -> {$akey} = $aval;
			}

			return $data;
		}

		return false;
	}

	static function htmlToText($temphtml) {

		$tempplain = $temphtml;
		$search = "/<style>.*<\/style>/smU";
		$tempplain = preg_replace($search, "", $tempplain);
		$tempplain = str_replace("<br>", "\n", "$tempplain");
		$tempplain = str_replace("<br />", "\n", "$tempplain");
		$tempplain = str_replace("</p>", "\n", "$tempplain");
		$tempplain = str_replace("<BR>", "\n", "$tempplain");
		$tempplain = str_replace("<BR />", "\n", "$tempplain");
		$tempplain = str_replace("</P>", "\n", "$tempplain");
		$tempplain = str_replace("&nbsp;", " ", "$tempplain");
		$tempplain = strip_tags($tempplain);

		return($tempplain);

	}

	static function texttoHTML($temptext){

		return( str_replace( "\n","<br />", $temptext));

	}

	/**
	 * Get all files in a directory that contain a specific substring.
	 *
	 * @param string $directory The directory to search in.
	 * @param string $substring The substring to match in file names.
	 * @return array An array of matching file names.
	 * @throws Exception If the directory cannot be read.
	 */
	static function getFilesWithSubstring($directory, $substring) {
		if (!is_dir($directory)) {
			throw new Exception("Invalid directory: $directory");
		}

		$matchingFiles = [];
		$files = scandir($directory); // Get all files and directories

		foreach ($files as $file) {
			if (is_file($directory . DIRECTORY_SEPARATOR . $file) && strpos($file, $substring) !== false) {
				$matchingFiles[] = $file; // Add matching file to the array
			}
		}

		return $matchingFiles;
	}
	
	static function convertToAmPmManual($militaryTime) {
		// Split the time into hours and minutes
		list($hours, $minutes) = explode(":", $militaryTime);

		// Validate input
		if (!is_numeric($hours) || !is_numeric($minutes) || $hours < 0 || $hours > 23 || $minutes < 0 || $minutes > 59) {
			return "Invalid time format";
		}

		// Determine AM or PM
		$period = $hours >= 12 ? "PM" : "AM";

		// Convert hours to 12-hour format
		$hours = $hours % 12;
		$hours = $hours == 0 ? 12 : $hours; // Handle midnight and noon

		// Format the time
		return sprintf("%d:%02d %s", $hours, $minutes, $period);
	}

	static function TransformLatLonToProjected($lat, $lon) {
		$sql = 'SELECT
		x(ST_Transform(ST_SetSRID(ST_MakePoint(?, ?),4269),2163)),
		y(ST_Transform(ST_SetSRID(ST_MakePoint(?, ?),4269),2163))';

		$dbhelper = DbConnector::get_instance();
		$dblink = $dbhelper->get_db_link();
		try{
			$q = $dblink->prepare($sql);
			$q->bindValue(1, $lon, PDO::PARAM_STR);
			$q->bindValue(2, $lat, PDO::PARAM_STR);
			$q->bindValue(3, $lon, PDO::PARAM_STR);
			$q->bindValue(4, $lat, PDO::PARAM_STR);
			$q->execute();
		}
		catch(PDOException $e){
			$dbhelper->handle_query_error($e);
		}

		$result = $q->fetch();
		if ($result) {
			return array($result['x'], $result['y']);
		}
		return FALSE;
	}

	static function GetTimezoneFromZipCode($zip_code) {
		$sql = "SELECT zip_timezone FROM zips.zip_codes WHERE zip_code_id = ? LIMIT 1";

		$dbhelper = DbConnector::get_instance();
		$dblink = $dbhelper->get_db_link();
		try {
			$q = $dblink->prepare($sql);
			$q->bindValue(1, $zip_code, PDO::PARAM_INT);
			$q->execute();
		} catch(PDOException $e){
			$dbhelper->handle_query_error($e);
		}

		$result = $q->fetch();
		if ($result) {
			return $result['zip_timezone'];
		}
		return FALSE;
	}

	//CONVERT TIME FROM ONE TIMEZONE TO ANOTHER
	static function convert_time($starttime, $fromtz, $totz, $format='M j, Y g:i a T'){
		// An empty string is "no time", the same as NULL, and must not be
		// converted. DateTime reads '' as "now", so without this a blank field
		// renders as the current moment — a plausible-looking timestamp that
		// says an optional event just happened, rather than an empty cell.
		if(is_null($starttime) || $starttime === ''){
			return FALSE;
		}

		// Auto-detect if we received a DateTime object or a string
		if ($starttime instanceof DateTime) {
			$dt = clone $starttime; // Clone to avoid modifying the original
			// If the DateTime object has a timezone, only update if it's different
			if ($dt->getTimezone()->getName() !== $fromtz) {
				$dt->setTimezone(new DateTimeZone($fromtz));
			}
		} else {
			// String input - create new DateTime object
			$dt = new DateTime($starttime, new DateTimeZone($fromtz));
		}

		$dt->setTimezone(new DateTimeZone($totz));

		return $dt->format($format) ;
	}
	
	/**
	 * Return "N minutes ago" / "just now" if the UTC timestamp is within the
	 * last hour, otherwise the formatted absolute time in the user's timezone.
	 * Mirrors convert_time's signature so the two are interchangeable.
	 */
	static function time_ago_or_time($starttime, $fromtz, $totz, $format='M j, g:i A'){
		if (empty($starttime)) return '';
		$age = time() - strtotime($starttime . ' UTC');
		if ($age < 0) $age = 0;
		if ($age < 60)   return 'just now';
		if ($age < 3600) {
			$m = intval(floor($age / 60));
			return $m . ' minute' . ($m === 1 ? '' : 's') . ' ago';
		}
		return self::convert_time($starttime, $fromtz, $totz, $format);
	}

	/**
	 * A past UTC time as a person reads it at a glance: "just now" under a
	 * minute, "N minutes ago" under an hour, "N hours ago" under a day,
	 * "N days ago, 3:15 PM" (the time of day in $totz) under a week, and the
	 * date and time in $format beyond that. A time in the future is the date
	 * and time too: "ago" would be wrong, and "in N hours" is not asked for.
	 */
	static function time_ago($starttime, $totz, $format = 'M j, g:i A') {
		if (empty($starttime)) return '';
		$ts = strtotime($starttime . ' UTC');
		if ($ts === false) return '';
		$age = time() - $ts;
		if ($age < -60) return self::convert_time($starttime, 'UTC', $totz, $format);
		if ($age < 60) return 'just now';
		if ($age < 3600) {
			$m = intdiv($age, 60);
			return $m . ' minute' . ($m === 1 ? '' : 's') . ' ago';
		}
		if ($age < 86400) {
			$h = intdiv($age, 3600);
			return $h . ' hour' . ($h === 1 ? '' : 's') . ' ago';
		}
		if ($age < 7 * 86400) {
			$d = intdiv($age, 86400);
			return $d . ' day' . ($d === 1 ? '' : 's') . ' ago, ' . self::convert_time($starttime, 'UTC', $totz, 'g:i A');
		}
		return self::convert_time($starttime, 'UTC', $totz, $format);
	}

	//RETURN NEW TIME SHIFTED BY INTERVAL FROM INPUT TIME
	static function time_shift($starttime, $interval='7 days', $format='M j, Y g:i a T'){
		// Same reasoning as convert_time: '' is not a time. Shifting it by the
		// default interval would report a deadline a week from today for a
		// record that has no start at all.
		if(is_null($starttime) || $starttime === ''){
			return FALSE;
		}

		$dt = new DateTime($starttime);
		$dt->modify($interval);

		return $dt->format($format);
	}

	/**
	 * Parse a UTC date range from request input (the calendar/scheduling feed
	 * contract): `start`/`end` accept 'Y-m-d' (midnight-extended) or
	 * 'Y-m-d H:i:s'; a missing bound defaults to today UTC shifted by the given
	 * DateTime::modify string. Returns [$start, $end] as 'Y-m-d H:i:s' strings,
	 * or NULL when a bound is malformed or the range is empty/reversed — the
	 * caller chooses its own failure shape (hard error vs fail-soft).
	 */
	public static function parse_utc_range(array $input, $default_start_shift = '-7 days', $default_end_shift = '+45 days') {
		$today = gmdate('Y-m-d');
		$start = isset($input['start']) ? (string) $input['start'] : gmdate('Y-m-d 00:00:00', strtotime($today . ' ' . $default_start_shift));
		$end   = isset($input['end'])   ? (string) $input['end']   : gmdate('Y-m-d 00:00:00', strtotime($today . ' ' . $default_end_shift));

		if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $start)) { $start .= ' 00:00:00'; }
		if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $end))   { $end   .= ' 00:00:00'; }

		if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $start)
			|| !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $end)
			|| $end <= $start) {
			return NULL;
		}

		return array($start, $end);
	}


	//RETURN LAT/LONG FOR CURRENT USER
	static function get_current_lat_lon(){
		$session = SessionControl::get_instance();

		$location_data = $session->get_location_data();
		if ($location_data) {
			$userll->lat = $location_data['lat_coord'];
			$userll->lon = $location_data['lon_coord'];
			return $userll;
		}

		return FALSE;
	}

	// Get center and bounds lat/lon for an array of lats and lons
	static function get_bounds_from_array($x_y_array) {
		$bounds['center']['lat'] = NULL;
		$bounds['center']['lon'] = NULL;
		$bounds['lat']['min'] = NULL;
		$bounds['lat']['max'] = NULL;
		$bounds['lon']['min'] = NULL;
		$bounds['lon']['max'] = NULL;

		$latsum = 0;
		$lonsum = 0;
		$pointcount = 0;

		foreach($x_y_array as $lat_lon) {
			list($x, $y) = $lat_lon;
			$latsum += $y;
			$lonsum += $x;
			++$pointcount;

			if(is_null($bounds['lat']['min']) || $bounds['lat']['min'] > $y) {
				$bounds['lat']['min'] = $y;
			}
			if(is_null($bounds['lat']['max']) || $bounds['lat']['max'] < $y) {
				$bounds['lat']['max'] = $y;
			}
			if(is_null($bounds['lon']['min']) || $bounds['lon']['min'] > $x) {
				$bounds['lon']['min'] = $x;
			}
			if(is_null($bounds['lon']['max']) || $bounds['lon']['max'] < $x) {
				$bounds['lon']['max'] = $x;
			}
		}

		$bounds['numpoints'] = $pointcount;
		$bounds['center']['lat'] = $latsum / $pointcount;
		$bounds['center']['lon'] = $lonsum / $pointcount;

		$lat_fudge = ($bounds['lat']['max'] - $bounds['lat']['min']) * .1;
		$lon_fudge = ($bounds['lon']['max'] - $bounds['lon']['min']) * .1;
		// Fudge all of the edges by 5% or so
		$bounds['lat']['min'] -= $lat_fudge;
		$bounds['lat']['max'] += $lat_fudge;
		$bounds['lon']['min'] -= $lon_fudge;
		$bounds['lon']['max'] += $lon_fudge;

		return $bounds;
	}

	//RETURN CENTER AND BOUNDS LAT/LONG FOR RESULTS AND CURRENT USER
	static function get_bounds_lat_lon($results, $userll){
		if(!$userll && count($results) == 0){
			return FALSE;
		}

		//GET THE MAP BOUNDS
		$bounds = array();
		if($userll){
			$bounds['center']['lat'] = $userll->lat;
			$bounds['center']['lon'] = $userll->lon;
			$bounds['lat']['min'] = $userll->lat;
			$bounds['lat']['max'] = $userll->lat;
			$bounds['lon']['min'] = $userll->lon;
			$bounds['lon']['max'] = $userll->lon;
		}
		else{
			$bounds['center']['lat'] = NULL;
			$bounds['center']['lon'] = NULL;
			$bounds['lat']['min'] = NULL;
			$bounds['lat']['max'] = NULL;
			$bounds['lon']['min'] = NULL;
			$bounds['lon']['max'] = NULL;
		}

		$latsum=0;
		$lonsum=0;
		$pointcount=0;
		foreach($results as $result) {
			if($result->usa_privacy > 1){
				$x = $result->x_priv;
				$y = $result->y_priv;
			}
			else {
				$x = $result->x;
				$y = $result->y;
			}

			$latsum += $y;
			$lonsum += $x;
			++$pointcount;

			if(is_null($bounds['lat']['min']) || $bounds['lat']['min'] > $y) {
				$bounds['lat']['min'] = $y;
			}
			if(is_null($bounds['lat']['max']) || $bounds['lat']['max'] < $y) {
				$bounds['lat']['max'] = $y;
			}
			if(is_null($bounds['lon']['min']) || $bounds['lon']['min'] > $x) {
				$bounds['lon']['min'] = $x;
			}
			if(is_null($bounds['lon']['max']) || $bounds['lon']['max'] < $x) {
				$bounds['lon']['max'] = $x;
			}
		}

		if (!$pointcount) {
			return $bounds;
		}

		$bounds['numpoints'] = $pointcount;
		$bounds['center']['lat'] = $latsum / $pointcount;
		$bounds['center']['lon'] = $lonsum / $pointcount;

		$lat_fudge = ($bounds['lat']['max'] - $bounds['lat']['min']) * .1;
		$lon_fudge = ($bounds['lon']['max'] - $bounds['lon']['min']) * .1;
		// Fudge all of the edges by 5% or so
		$bounds['lat']['min'] -= $lat_fudge;
		$bounds['lat']['max'] += $lat_fudge;
		$bounds['lon']['min'] -= $lon_fudge;
		$bounds['lon']['max'] += $lon_fudge;

		return $bounds;
	}

	/*********************************************************************
	//FETCH A VARIABLE FROM $_GET, $_POST, OR REQUEST
	$varname - Name of var to fetch.
	$defaultvalue - If not found, will be returned as variable value.
	$required - 1 or 0.  If 1, error will be thrown if variable not found.
	$errortext - Text of error if $required.
	$require_type - Require that the input be a certain type.  Error if not.
	$safemode - Returns the variable with stripped tags
	$require_type - if 'int', will validate the variable as an integer

	*********************************************************************/
	// A request value asked for as text: an array (name[]=...) is not one, and
	// answers as bad input, not a crash in strip_tags.
	private static function single_value($value, $varname) {
		if (is_array($value)) {
			throw new SystemDisplayableErrorNoLog('The variable '.$varname.' must be a single value.');
		}
		return $value;
	}

	static function fetch_variable($varname, $defaultvalue, $required=FALSE, $errortext='Some information needed for this page is not present.', $safemode=TRUE, $require_type=FALSE){
		
		if(!$errortext){
			$errortext='Some information needed for this page is not present.';
		}

		if(isset($GLOBALS[$varname])){
			if($require_type == 'int'){
				$var = $GLOBALS[$varname];	
				if(!is_numeric($var)){
					throw new SystemDisplayableErrorNoLog('The variable '.$varname.' is not an integer.');
				}

				$var = $var + 0;
				if(!is_int($var)){
					throw new SystemDisplayableErrorNoLog('The variable '.$varname.' is not an integer.');
				}
			}
			
			if($safemode){
				return strip_tags(self::single_value($GLOBALS[$varname], $varname));
			}
			else{
				return $GLOBALS[$varname];
			}
		}
		else if(isset($_REQUEST[$varname])){

			if($require_type == 'int'){
				$var = $_REQUEST[$varname];	
				if(!is_numeric($var)){
					throw new SystemDisplayableErrorNoLog('The variable '.$varname.' is not an integer.');
				}

				$var = $var + 0;
				if(!is_int($var)){
					throw new SystemDisplayableErrorNoLog('The variable '.$varname.' is not an integer.');
				}
			}

			if($safemode){
				return strip_tags(self::single_value($_REQUEST[$varname], $varname));
			}
			else{
				return $_REQUEST[$varname];
			}
			
		}
		else if ($required===1 || $required === 'required' || $required === TRUE){
			throw new SystemDisplayableErrorNoLog($errortext . ' Var: '. $varname);
		}

		return $defaultvalue;

	}

	/*********************************************************************
	//FETCH A VARIABLE FROM ARRAY PASSED INTO A FUNCTION
	$source - Name of source array
	$varname - Name of var to fetch.
	$defaultvalue - If not found, will be returned as variable value.
	$required - 1 or 0.  If 1, error will be thrown if variable not found.
	$errortext - Text of error if $required.
	$safemode - Returns the variable with stripped tags
	$require_type - if 'int', will validate the variable as an integer

	*********************************************************************/
	static function fetch_variable_local($source, $varname, $defaultvalue, $required=FALSE, $errortext='This variable is required', $safemode=TRUE, $require_type=FALSE){
		
		$foundvar = NULL;
		if(is_array($source)){
			if(isset($source[$varname])){
				$foundvar = $source[$varname];

				if($require_type == 'int'){
					if(!is_numeric($foundvar)){
						throw new SystemDisplayableErrorNoLog('The variable '.$varname.' is not an integer.');
					}

					$foundvar = $foundvar + 0;
					if(!is_int($foundvar)){
						throw new SystemDisplayableErrorNoLog('The variable '.$varname.' is not an integer.');
					}
				}

				if($safemode){
					return strip_tags(self::single_value($foundvar, $varname));
				}
				else{
					return $foundvar;
				}			
			}
		}
		else{
			$foundvar = $source;

			if($require_type == 'int'){
				if(!is_numeric($foundvar)){
					throw new SystemDisplayableErrorNoLog('The variable '.$varname.' is not an integer.');
				}

				$foundvar = $foundvar + 0;
				if(!is_int($foundvar)){
					throw new SystemDisplayableErrorNoLog('The variable '.$varname.' is not an integer.');
				}
			}

			if($safemode){
				return strip_tags(self::single_value($foundvar, $varname));
			}
			else{
				return $foundvar;
			}			
		}
		
		if ($required===1 || $required === 'required' || $required === TRUE){
			throw new SystemDisplayableError($errortext . ' Var: '. $varname);
		}

		return $defaultvalue;

	}

	/*
		Paul's Simple Diff Algorithm v 0.1
		(C) Paul Butler 2007 <http://www.paulbutler.org/>
		May be used and distributed under the zlib/libpng license.

		Given two arrays, the function diff will return an array of the changes.
		I won't describe the format of the array, but it will be obvious
		if you use print_r() on the result of a diff on some test data.

		htmlDiff is a wrapper for the diff command, it takes two strings and
		returns the differences in HTML. The tags used are <ins> and <del>,
		which can easily be styled with CSS.
	*/

	static function diff($old, $new){
		$maxlen=0;
		foreach($old as $oindex => $ovalue){
			$nkeys = array_keys($new, $ovalue);
			foreach($nkeys as $nindex){
				$matrix[$oindex][$nindex] = isset($matrix[$oindex - 1][$nindex - 1]) ?
					$matrix[$oindex - 1][$nindex - 1] + 1 : 1;
				if($matrix[$oindex][$nindex] > $maxlen){
					$maxlen = $matrix[$oindex][$nindex];
					$omax = $oindex + 1 - $maxlen;
					$nmax = $nindex + 1 - $maxlen;
				}
			}
		}
		if($maxlen == 0) return array(array('d'=>$old, 'i'=>$new));
		return array_merge(
			LibraryFunctions::diff(array_slice($old, 0, $omax), array_slice($new, 0, $nmax)),
			array_slice($new, $nmax, $maxlen),
			LibraryFunctions::diff(array_slice($old, $omax + $maxlen), array_slice($new, $nmax + $maxlen)));
	}

	static function htmlDiff($old, $new){
		$ret='';
		$diff = LibraryFunctions::diff(explode(' ', $old), explode(' ', $new));
		foreach($diff as $k){
			if(is_array($k))
				$ret .= (!empty($k['d'])?"<del>".implode(' ',$k['d'])."</del> ":'').
					(!empty($k['i'])?"<ins>".implode(' ',$k['i'])."</ins> ":'');
			else $ret .= $k . ' ';
		}
		return $ret;
	}
	
	/**
	 * Discover all model classes in the system
	 * 
	 * @param array $options Options for discovery:
	 *   - 'require_tablename' (bool): Only include classes with $tablename property (default: false)
	 *   - 'require_field_specifications' (bool): Only include classes with $field_specifications (default: false)
	 *   - 'base_class' (string): Only include classes extending this base (default: 'SystemBase')
	 *   - 'include_plugins' (bool): Include plugin directories (default: false)
	 *   - 'verbose' (bool): Output debug information (default: false)
	 * @return array Array of discovered class names
	 */
	static function discover_model_classes($options = array()) {
		$defaults = array(
			'require_tablename' => false,
			'require_field_specifications' => false,
			'base_class' => 'SystemBase',
			'include_plugins' => false,
			// A plugin name here narrows discovery to THAT plugin's classes
			// only — core classes are excluded (see below).
			'plugin_filter' => null,
			// 'all'    → every plugin dir on disk (maintenance/schema/deletion callers
			//            that must see inactive-plugin tables too — the default).
			// 'active' → only currently-active plugins (the REST API, so deactivating
			//            a plugin removes its endpoints).
			'plugin_status' => 'all',
			'verbose' => false
		);
		$options = array_merge($defaults, $options);

		$classes = array();

		// Core classes are part of the answer except when the caller filtered
		// to one plugin: every plugin_filter caller means "this plugin's own
		// classes" (per-plugin constraint/FK sync, deletion-rule registration),
		// and including core there makes each per-plugin pass redo the whole
		// platform's schema work.
		if (!$options['plugin_filter']) {
			$data_path = PathHelper::getBasePath() . '/data';
			if ($options['verbose']) {
				echo "Discovering models in: $data_path<br>\n";
			}
			LibraryFunctions::load_models_from_directory($data_path, $classes, $options);
		}
		
		// Load from plugin directories if requested
		if ($options['include_plugins']) {
			$plugin_dir = PathHelper::getBasePath() . '/plugins';
			
			// If plugin_filter is specified, only load that plugin
			if ($options['plugin_filter']) {
				// The name becomes a directory whose files are required, and
				// callers pass names read from plg_plugins rows (unseal_daemon.md C3).
				if (PluginHelper::isPluginName($options['plugin_filter'])) {
					$plugins = array($options['plugin_filter']);
				} else {
					error_log('discover_model_classes: refused plugin_filter ' . json_encode($options['plugin_filter']) . ': not a plugin name');
					$plugins = array();
				}
			} else {
				$plugins = LibraryFunctions::list_plugins($plugin_dir);
			}

			// Active-only callers (the REST API) drop inactive plugins so a
			// deactivated plugin no longer exposes its models.
			if ($options['plugin_status'] === 'active') {
				require_once(PathHelper::getIncludePath('includes/PluginHelper.php'));
				$plugins = array_values(array_filter($plugins, function ($plugin) {
					return PluginHelper::isActiveOfEitherKind($plugin);
				}));
			}

			foreach ($plugins as $plugin) {
				$plugin_data_dir = $plugin_dir . '/' . $plugin . '/data';
				if ($options['verbose']) {
					echo "Discovering models in plugin: $plugin<br>\n";
				}
				if (is_dir($plugin_data_dir)) {
					LibraryFunctions::load_models_from_directory($plugin_data_dir, $classes, $options);
				}
			}

			// A sandboxed plugin's models come from the declarations stored on
			// its row (SandboxModels), never its folder: a plugin whose files
			// are gone or gone bad still declares its tables and delete rules.
			// They meet every option above. One plugin asked for by name is
			// answered whatever its row says (its own install makes its tables
			// before the row is saved); a sweep takes the installed ones.
			if ($options['plugin_filter']) {
				// $plugins is the filter, or nothing when it is not active and only active ones were asked for.
				$sandbox_classes = in_array((string)$options['plugin_filter'], $plugins, true)
					? SandboxModels::classesFor((string)$options['plugin_filter']) : array();
			} else {
				$sandbox_plugins = SandboxModels::installedWithModels();
				if ($options['plugin_status'] === 'active') {
					$sandbox_plugins = array_values(array_filter($sandbox_plugins, function ($plugin) {
						return PluginHelper::isActiveOfEitherKind($plugin);
					}));
				}
				$sandbox_classes = SandboxModels::classesForPlugins($sandbox_plugins);
			}
			foreach ($sandbox_classes as $sandbox_class) {
				if (!in_array($sandbox_class, $classes, true)) {
					$classes[] = $sandbox_class;
				}
			}
		}
		
		return $classes;
	}
	
	/**
	 * The one model the REST API is asked for, by name: $name itself when it is
	 * a class discover_model_classes(['include_plugins' => true,
	 * 'plugin_status' => 'active']) would return, null otherwise. Same rules,
	 * without reading every model file: a SystemBase subclass whose file is a
	 * *_class.php (not hidden) directly in core data/ or in data/ of a plugin
	 * active of either kind (the plugin's folder may be a link), or a model of an active sandboxed plugin. The name must be
	 * the class's own spelling, as in_array() over the discovered list
	 * required (class names resolve without case; endpoints do not).
	 * tests/unit/api_model_class_test.php holds it to discovery's answer for
	 * every class.
	 *
	 * @return string|null
	 */
	static function api_model_class($name) {
		$name = (string)$name;
		if (!preg_match('/^[A-Z][A-Za-z0-9_]*$/D', $name)) {
			return null;
		}
		try {
			if (!class_exists($name)) {
				return null;
			}
			$reflection = new ReflectionClass($name);
		} catch (\Throwable $e) {
			// A model file that cannot load is skipped by discovery too.
			return null;
		}
		if ($reflection->getName() !== $name || !$reflection->isSubclassOf('SystemBase')) {
			return null;
		}

		$base = PathHelper::getBasePath();
		$file = $reflection->getFileName();
		if ($file === false || strpos($file, "eval()'d code") !== false) {
			// No file: only a sandboxed plugin's model, declared from its
			// stored declarations (SandboxModels), is one.
			if (!preg_match(SandboxModels::CLASS_PATTERN, $name)) {
				return null;
			}
			$plugin = substr($name, 4, strrpos($name, '_') - 4);
			if (!PluginHelper::isPluginName($plugin) || !is_dir($base . '/plugins/' . $plugin)
				|| !PluginHelper::isActiveOfEitherKind($plugin)) {
				return null;
			}
			return in_array($name, SandboxModels::classesForPlugins(array($plugin)), true) ? $name : null;
		}

		// discovery's glob('*_class.php') skips a hidden file; so does this.
		$filename = basename($file);
		if ($filename[0] === '.' || !preg_match('/_class\.php$/D', $filename)) {
			return null;
		}
		$directory = realpath(dirname($file));
		if ($directory === false) {
			return null;
		}
		if ($directory === realpath($base . '/data')) {
			return $name;
		}
		// The plugin whose data/ holds it. PHP reports the resolved path, so a
		// plugin folder that is a link names its target; compare each plugin's
		// data/ resolved, the folder the path names first.
		$owner = function ($plugin) use ($base, $directory) {
			return PluginHelper::isPluginName($plugin) && is_dir($base . '/plugins/' . $plugin . '/data')
				&& realpath($base . '/plugins/' . $plugin . '/data') === $directory;
		};
		// Any active folder holding it will do, as in discovery, which walks them all.
		$named = basename(dirname($directory));
		if ($owner($named) && PluginHelper::isActiveOfEitherKind($named)) {
			return $name;
		}
		foreach (LibraryFunctions::list_plugins() as $listed) {
			if ($listed !== $named && $owner($listed) && PluginHelper::isActiveOfEitherKind($listed)) {
				return $name;
			}
		}
		return null;
	}

	/**
	 * Load model classes from a specific directory
	 * 
	 * @param string $directory Directory path to scan
	 * @param array &$classes Reference to array where class names will be added
	 * @param array $options Discovery options (see discover_model_classes)
	 */
	private static function load_models_from_directory($directory, &$classes, $options) {
		if (!is_dir($directory)) {
			return;
		}
		
		// Use glob for simplicity
		$files = glob($directory . '/*_class.php');
		
		// First pass: Parse files to find class names WITHOUT requiring them
		$class_files = [];
		foreach ($files as $filepath) {
			if ($options['verbose']) {
				echo "  Parsing: $filepath<br>\n";
			}
			
			try {
				// Parse file to find class names without requiring
				$fileContent = file_get_contents($filepath);
				$tokens = token_get_all($fileContent);
				
				for ($i = 0; $i < count($tokens); $i++) {
					if ($tokens[$i][0] === T_CLASS && isset($tokens[$i + 2]) && $tokens[$i + 2][0] === T_STRING) {
						$class_name = $tokens[$i + 2][1];
						$class_files[$class_name] = $filepath;
						if ($options['verbose']) {
							echo "    Found class: $class_name<br>\n";
						}
					}
				}
			} catch (Exception $e) {
				if ($options['verbose']) {
					echo "    Error parsing $filepath: " . $e->getMessage() . "<br>\n";
				}
			}
		}
		
		// Second pass: Require files and check class requirements
		foreach ($class_files as $class_name => $filepath) {
			if ($options['verbose']) {
				echo "  Loading: $filepath for $class_name<br>\n";
			}
			
			try {
				require_once($filepath);
				
				// Check if class exists and meets requirements
				if (class_exists($class_name)) {
					// Check base class requirement
					if ($options['base_class'] && !is_subclass_of($class_name, $options['base_class'])) {
						continue;
					}
					
					// Check additional requirements
					$include_class = true;
					
					if ($options['require_tablename'] && !isset($class_name::$tablename)) {
						$include_class = false;
					}
					
					if ($options['require_field_specifications'] && !isset($class_name::$field_specifications)) {
						$include_class = false;
					}
					
					if ($include_class && !in_array($class_name, $classes)) {
						$classes[] = $class_name;
						if ($options['verbose']) {
							echo "    Added: $class_name<br>\n";
						}
					}
				}
			} catch (\Throwable $e) {
				// A plugin model that can't load standalone (missing parent
				// class, dependency require) throws a fatal Error, not an
				// Exception. Catch Throwable so one bad file skips itself
				// instead of killing the whole discovery pass (and the API).
				if ($options['verbose']) {
					echo "    Error loading $filepath: " . $e->getMessage() . "<br>\n";
				}
			}
		}
	}

	/**
	 * Check if a directory can be deleted (all files/subdirs are writable)
	 * Used for pre-flight checks before permanent deletion operations.
	 * @param string $dir Directory path
	 * @return array ['can_delete' => bool, 'errors' => array of problem paths]
	 */
	public static function check_directory_deletable($dir) {
		$result = array('can_delete' => true, 'errors' => array());

		if (!is_dir($dir)) {
			return $result; // Doesn't exist = can "delete"
		}

		if (!is_writable($dir)) {
			$result['can_delete'] = false;
			$result['errors'][] = $dir;
			return $result;
		}

		$files = array_diff(scandir($dir), array('.', '..'));
		foreach ($files as $file) {
			$path = $dir . '/' . $file;
			if (is_dir($path)) {
				$sub_result = self::check_directory_deletable($path);
				if (!$sub_result['can_delete']) {
					$result['can_delete'] = false;
					$result['errors'] = array_merge($result['errors'], $sub_result['errors']);
				}
			} else {
				if (!is_writable($path)) {
					$result['can_delete'] = false;
					$result['errors'][] = $path;
				}
			}
		}

		return $result;
	}

	/**
	 * Recursively delete a directory and all contents
	 * @param string $dir Directory path
	 * @return bool Success
	 */
	public static function delete_directory($dir) {
		if (!is_dir($dir)) {
			return false;
		}

		$files = array_diff(scandir($dir), array('.', '..'));
		foreach ($files as $file) {
			$path = $dir . '/' . $file;
			if (is_dir($path)) {
				self::delete_directory($path);
			} else {
				unlink($path);
			}
		}

		return rmdir($dir);
	}

	/**
	 * Extracts function names from a given PHP file.
	 *
	 * @param string $filePath The path to the PHP file.
	 * @return array An array of function names found in the file.
	 * @throws Exception If the file cannot be read.
	 */
	static function getFunctionNamesFromFile($filePath) {
		if (!file_exists($filePath)) {
			return array(); // Return empty array instead of throwing exception
		}

		$fileContent = file_get_contents($filePath);
		if ($fileContent === false) {
			throw new Exception("Failed to read the file: $filePath");
		}

		$tokens = token_get_all($fileContent);
		$functions = [];
		$isFunction = false;

		foreach ($tokens as $token) {
			if (is_array($token)) {
				if ($token[0] === T_FUNCTION) {
					$isFunction = true; // Next string token will be the function name
				} elseif ($isFunction && $token[0] === T_STRING) {
					$functions[] = $token[1]; // Add function name to the list
					$isFunction = false;
				}
			}
		}

		return $functions;
	}

	// Rewrite YouTube embed URLs to use youtube-nocookie.com so iframes play
	// without third-party cookies — required for Safari and other privacy browsers.
	public static function rewrite_youtube_embeds($html) {
		return str_replace(
			'https://www.youtube.com/embed/',
			'https://www.youtube-nocookie.com/embed/',
			$html
		);
	}
}

/**
 * Global helper function to process logic function results
 * Handles LogicResult objects by processing redirects, errors, and extracting data
 *
 * Usage in views:
 *   $page_vars = process_logic(devices_logic($_GET, $_POST));
 *   // Now $page_vars contains the data array directly, with redirects and errors handled
 *
 * @param mixed $result The result from a logic function (LogicResult object or array for backward compatibility)
 * @return array The data array from the LogicResult, or the original value if not a LogicResult
 * @throws Exception If the LogicResult contains an error
 */
function process_logic($result) {
    if (!($result instanceof LogicResult)) {
        return $result;
    }

    if ($result->redirect) {
        LibraryFunctions::redirect($result->redirect);
        exit();
    }

    if ($result->error) {
        if (empty($result->data) && empty($result->validation_errors)) {
            throw new LogicRefusal($result->error);
        }
        $session = SessionControl::get_instance();
        $session->save_message(new DisplayMessage($result->error, 'Error', NULL, DisplayMessage::MESSAGE_ERROR));
    }

    $page_vars = $result->data;
    $page_vars['validation_errors'] = $result->validation_errors;
    return $page_vars;
}
?>
