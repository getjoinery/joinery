<?php
/**
 * OfficeEditor — what the document editor can open, for whom, and how to reach
 * the editor service on this server.
 *
 * The editor (a LibreOffice-based online editor installed by
 * provisioning/install_office_editor.sh) listens on loopback only. The browser
 * reaches it through Apache at /browser and /cool; the editor reaches the site
 * through a loopback-only listener (WOPI_BASE) that only it can connect to
 * (OfficeEditorWopi).
 *
 * Three things decide whether a file opens in the editor:
 *   - the site: the installer finished here (installed()),
 *   - the member: their tier has not switched `office_editing` off (a member
 *     with no tier, or a tier that never set it, may),
 *   - the file: one of EXTENSIONS that the service's discovery lists, a Drive
 *     file at the Standard level. A Private
 *     or Fortress file would put its plaintext in the editor's memory and temp
 *     files, outside the promise those levels make.
 *
 * @version 0.6.2 - no sudo: the editor is started by writing a file root watches, and switched off through
 *   root's request queue (RootRequest::helper)
 * @version 0.6.1 - hostCommand() takes off only; removal is the host remover's
 * @version 0.6.0 - EXTENSIONS: every document, spreadsheet and presentation format Collabora edits (.doc, .xls, .ppt,
 *   .pptx, .odp, .rtf, templates and macro-enabled files), discovery having the last word
 * @version 0.5.0 - openerAvailable(): the opener's `available`, so a feature outside Drive can offer to open a copy
 * @version 0.4.0 - creatorAvailable(): greyed with the reason instead of hidden; refusedHere()
 * @version 0.3.0 - memberMay(): on unless the member's tier switches office_editing off
 * @version 0.2.0 - hostCommand(): the plugin's deactivate and uninstall hooks switch the editor off and remove it
 * @version 0.1.0
 */
class OfficeEditor {

	/**
	 * What the editor may open: the document, spreadsheet and presentation
	 * formats Collabora edits, old binary Office formats and templates
	 * included (a file saves back in its own format). The service's discovery
	 * has the last word: a type it does not list is refused at open
	 * (editorUrl() answers null). Plain text and CSV are left out on purpose:
	 * clicking one in Drive downloads it rather than opening a word processor.
	 */
	const EXTENSIONS = array(
		'docx', 'doc', 'docm', 'dotx', 'dot', 'dotm', 'odt', 'ott', 'rtf',
		'xlsx', 'xls', 'xlsm', 'xlsb', 'xltx', 'xlt', 'xltm', 'ods', 'ots',
		'pptx', 'ppt', 'pptm', 'potx', 'pot', 'potm', 'odp', 'otp',
	);

	/** The editor service, loopback only. */
	const COOL_URL = 'http://127.0.0.1:9980';

	/** Where the editor reaches the site: the loopback listener the installer adds. */
	const WOPI_BASE = 'http://127.0.0.1:9981';

	/** Written by the installer when it finished, read here to know the editor exists. */
	const INSTALLED_MARK = '/etc/joinery/office_editor/installed';

	/** The editor's control command, root's own. The site asks for `off` through root's request queue. */
	const CTL = '/usr/local/sbin/office-editor-ctl';

	/** A parsed discovery the suite stands in for the service with. */
	public static $discovery_override = null;

	/** Memo of per-member tier answers within a request. */
	private static $member_memo = array();

	/** Did the installer finish on this server? */
	public static function installed() {
		return is_file(self::INSTALLED_MARK) && is_file(self::CTL);
	}

	/** Where the installer says why it refused this server. */
	const REFUSED_MARK = '/etc/joinery/office_editor/refused';

	/** Can the editor never run here: a container site, or the installer refused this server? */
	public static function refusedHere() {
		if (Globalvars::get_instance()->get_setting('deployment_environment', true, true) === 'docker') {
			return true;
		}
		return is_file(self::REFUSED_MARK);
	}

	/** May $user_id use the editor (their tier)? */
	public static function memberMay($user_id) {
		$user_id = (int)$user_id;
		if ($user_id <= 0) {
			return false;
		}
		if (!isset(self::$member_memo[$user_id])) {
			self::$member_memo[$user_id] = (bool)SubscriptionTier::getUserFeature($user_id, 'office_editing', true);
		}
		return self::$member_memo[$user_id];
	}

	/** Forget memoized tier answers (tests that change a member's tier). */
	public static function forgetMembers() {
		self::$member_memo = array();
	}

	/** Is $file one the editor opens, by its name? */
	public static function opensExtension($title) {
		return in_array(strtolower(pathinfo((string)$title, PATHINFO_EXTENSION)), self::EXTENSIONS, true);
	}

	/** Is $file at the Standard level, counting the folder it stands in? */
	public static function isStandard($file) {
		return DriveHelper::effective_file_level($file) === ProtectionLevel::STANDARD;
	}

	/** The editor page for $file. */
	public static function pageUrl($file_id) {
		return '/profile/office_editor/edit?file=' . (int)$file_id;
	}

	// ------------------------------------------------------------------
	// The Drive hook (declared in plugin.json, contracts)
	// ------------------------------------------------------------------

	/** DriveHelper opener `url`: the editor page, or null when it cannot open now. */
	public static function openerUrl($file, $user_id) {
		if (!self::installed() || !self::memberMay($user_id) || !self::isStandard($file)) {
			return null;
		}
		return self::pageUrl($file->key);
	}

	/** DriveHelper opener `explain`: why it cannot, when the member should know. */
	public static function openerExplain($file, $user_id) {
		if (!self::installed()) {
			return null;
		}
		if (!self::isStandard($file)) {
			return 'Private and Fortress files can\'t be opened on the server. Download to edit.';
		}
		if (!self::memberMay($user_id)) {
			return 'Editing documents in Drive isn\'t part of your plan. Download to edit.';
		}
		return null;
	}

	/**
	 * DriveHelper opener `available`: may $user_id open a file in the editor
	 * once it is in their Drive? Asked before any file exists (the mail
	 * reader's "Open in editor" on an attachment). Null where the editor is
	 * not installed: a mailbox is not the place to advertise an editor the
	 * site lacks, and Drive's New menu already says so.
	 */
	public static function openerAvailable($user_id) {
		if (!self::installed()) {
			return null;
		}
		if (!self::memberMay($user_id)) {
			return 'Editing documents isn\'t part of your plan.';
		}
		return true;
	}

	/**
	 * DriveHelper creator `available`: true, or why not here. A member who
	 * cannot make one sees the item greyed with the reason, so the menu never
	 * leaves them wondering where it went. Hidden only where the editor can
	 * never run on this server (a refused or container site), which the
	 * Plugins page explains to the admin.
	 */
	public static function creatorAvailable($folder, $user_id) {
		if (!self::installed()) {
			if (self::refusedHere()) {
				return null;
			}
			return 'The document editor isn\'t set up on this site yet.';
		}
		if (!self::memberMay($user_id)) {
			return 'Making documents in Drive isn\'t part of your plan.';
		}
		if ($folder !== null && DriveHelper::folder_level($folder) !== ProtectionLevel::STANDARD) {
			return 'New documents can be made in Standard folders only.';
		}
		if ($folder !== null && !DriveHelper::can_write(DriveHelper::ENTITY_FOLDER, $folder, $user_id)) {
			return 'You can view this folder but not add to it.';
		}
		return true;
	}

	// ------------------------------------------------------------------
	// The editor service
	// ------------------------------------------------------------------

	/**
	 * The editor's discovery document, or null when the service does not answer
	 * (stopped, or still starting). Read straight from the loopback listener.
	 */
	public static function fetchDiscovery($timeout = 2) {
		$ch = curl_init(self::COOL_URL . '/hosting/discovery');
		curl_setopt_array($ch, array(
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_CONNECTTIMEOUT => $timeout,
			CURLOPT_TIMEOUT        => $timeout + 2,
			CURLOPT_FOLLOWLOCATION => false,
		));
		$body = curl_exec($ch);
		$code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
		if ($code !== 200 || !is_string($body) || strpos($body, '<wopi-discovery') === false) {
			return null;
		}
		return $body;
	}

	/**
	 * What the site needs from discovery: the editor page path for each
	 * extension, and the proof key. Read with patterns, not an XML parser: the
	 * document is the local service's, and the few attributes wanted are plain.
	 *
	 * @return array{actions: array<string,string>, proof: array{modulus:string,exponent:string}|null}
	 */
	public static function parseDiscovery($xml) {
		$actions = array();
		if (preg_match_all('/<action\b[^>]*>/i', (string)$xml, $m)) {
			foreach ($m[0] as $tag) {
				$a = self::attrs($tag);
				$ext = strtolower($a['ext'] ?? '');
				$name = $a['name'] ?? '';
				if ($ext === '' || !in_array($ext, self::EXTENSIONS, true) || empty($a['urlsrc'])) {
					continue;
				}
				// 'edit' wins over 'view' for the same extension.
				if ($name === 'edit' || !isset($actions[$ext])) {
					$actions[$ext] = html_entity_decode($a['urlsrc'], ENT_QUOTES | ENT_XML1);
				}
			}
		}
		$proof = null;
		if (preg_match('/<proof-key\b[^>]*>/i', (string)$xml, $pm)) {
			$a = self::attrs($pm[0]);
			if (!empty($a['modulus']) && !empty($a['exponent'])) {
				$proof = array('modulus' => $a['modulus'], 'exponent' => $a['exponent']);
				if (!empty($a['oldmodulus']) && !empty($a['oldexponent'])) {
					$proof['oldmodulus'] = $a['oldmodulus'];
					$proof['oldexponent'] = $a['oldexponent'];
				}
			}
		}
		return array('actions' => $actions, 'proof' => $proof);
	}

	private static function attrs($tag) {
		$out = array();
		if (preg_match_all('/([A-Za-z_:-]+)="([^"]*)"/', $tag, $m, PREG_SET_ORDER)) {
			foreach ($m as $pair) {
				$out[$pair[1]] = $pair[2];
			}
		}
		return $out;
	}

	/** Where the parsed discovery is kept between requests. */
	private static function cachePath() {
		return PathHelper::getSiteRoot() . '/cache/office_editor/discovery.json';
	}

	/**
	 * Discovery, from the cache when it is fresh, else from the service (and
	 * cached). $refresh skips the cache: the proof check asks again once when a
	 * signature fails, in case the service was reinstalled with a new key.
	 */
	public static function discovery($refresh = false) {
		if (self::$discovery_override !== null) {
			return self::$discovery_override;
		}
		$path = self::cachePath();
		if (!$refresh && is_file($path) && (time() - (int)@filemtime($path)) < 3600) {
			$cached = json_decode((string)@file_get_contents($path), true);
			if (is_array($cached) && !empty($cached['actions'])) {
				return $cached;
			}
		}
		$xml = self::fetchDiscovery();
		if ($xml === null) {
			return null;
		}
		$parsed = self::parseDiscovery($xml);
		if (!empty($parsed['actions'])) {
			$dir = dirname($path);
			if (!is_dir($dir)) {
				@mkdir($dir, 0775, true);
			}
			$tmp = $path . '.' . getmypid();
			if (@file_put_contents($tmp, json_encode($parsed)) !== false) {
				@rename($tmp, $path);
			}
		}
		return $parsed;
	}

	/**
	 * The browser's editor URL for $file: the service's page path, served
	 * through this site's own origin, with WOPISrc pointing the service back at
	 * the loopback listener.
	 */
	public static function editorUrl(array $discovery, $file) {
		$ext = strtolower(pathinfo((string)$file->get('fil_title'), PATHINFO_EXTENSION));
		$src = $discovery['actions'][$ext] ?? null;
		if ($src === null) {
			return null;
		}
		$parts = parse_url($src);
		$path = $parts['path'] ?? '';
		if ($path === '' || strpos($path, '/browser/') !== 0) {
			return null;
		}
		$query = isset($parts['query']) ? rtrim($parts['query'], '&') : '';
		// The urlsrc may carry <placeholder> option pairs; none are used here.
		$query = preg_replace('/<[^>]*>/', '', $query);
		$query = trim($query, '&');
		$wopi = self::WOPI_BASE . '/office_editor/wopi/files/' . (int)$file->key;
		$query = ($query !== '' ? $query . '&' : '') . 'WOPISrc=' . rawurlencode($wopi);
		return $path . '?' . $query;
	}

	/**
	 * Most documents open at once, and connections at once. The free edition's
	 * home mode counts these too, but does not refuse past them: it puts an
	 * "unsupported version" banner in front of everyone using it once more than
	 * 10 documents are open or 20 connections are (spec § 6.5). So the site
	 * holds the line itself, one short of the banner, and says the editor is
	 * busy.
	 */
	const MAX_DOCUMENTS = 10;
	const MAX_CONNECTIONS = 20;

	/**
	 * What the editor has open, from its own metrics (loopback only; the
	 * installer turns them on and Apache refuses them from outside): the
	 * documents, as Drive file ids, and how many people are connected. Null
	 * when the service does not answer.
	 *
	 * @return array{documents:int, file_ids:int[], connections:int}|null
	 */
	public static function load($timeout = 2) {
		$ch = curl_init(self::COOL_URL . '/cool/getMetrics');
		curl_setopt_array($ch, array(
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_CONNECTTIMEOUT => $timeout,
			CURLOPT_TIMEOUT        => $timeout + 2,
		));
		$body = curl_exec($ch);
		$code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
		if ($code !== 200 || !is_string($body)) {
			return null;
		}
		return self::parseMetrics($body);
	}

	/** @return array{documents:int, file_ids:int[], connections:int} */
	public static function parseMetrics($text) {
		$out = array('documents' => 0, 'file_ids' => array(), 'connections' => 0);
		if (preg_match('/^kit_assigned_count (\d+)$/m', $text, $m)) {
			$out['documents'] = (int)$m[1];
		}
		if (preg_match('/^document_active_views_all_count_total (\d+)$/m', $text, $m)) {
			$out['connections'] = (int)$m[1];
		}
		if (preg_match_all('/^doc_info\{[^}]*key="([^"]*)"/m', $text, $mm)) {
			foreach ($mm[1] as $key) {
				if (preg_match('#/office_editor/wopi/files/(\d+)#', rawurldecode($key), $fm)) {
					$out['file_ids'][] = (int)$fm[1];
				}
			}
		}
		return $out;
	}

	/**
	 * Would opening $file_id now take the editor past its limits? Joining a
	 * document already open adds a connection, not a document.
	 */
	public static function wouldOverload(array $load, $file_id) {
		if ($load['connections'] + 1 >= self::MAX_CONNECTIONS) {
			return true;
		}
		$already = in_array((int)$file_id, $load['file_ids'], true);
		return !$already && $load['documents'] + 1 > self::MAX_DOCUMENTS;
	}

	/** The file, under the site's cache folder, whose writing starts the editor. */
	const START_FILE = 'office_editor_start';

	/**
	 * Start the editor. The site writes a file; a watch root keeps on that
	 * file (joinery-office-editor-start.path, the installer's) starts the
	 * editor's service. The web user is handed no way to manage a service:
	 * all it can do is ask for this one start, and asking while the editor
	 * runs does nothing. So a document opens at once whatever root is busy
	 * with. It returns at once; the caller polls discovery.
	 */
	public static function requestStart() {
		if (!self::installed()) {
			return false;
		}
		$file = rtrim(PathHelper::getSiteRoot(), '/') . '/cache/' . self::START_FILE;
		$ok = @file_put_contents($file, gmdate('Y-m-d H:i:s') . "\n") !== false;
		if (!$ok) {
			error_log('[office_editor] the start could not be asked for: ' . $file . ' is not writable');
		}
		return $ok;
	}

	/**
	 * Have root run `office-editor-ctl off` (the plugin is switched off),
	 * through root's request queue; a caller that is root runs it itself. A server
	 * the editor was never put on has nothing to do. Never throws. Taking the
	 * editor off the server is the host remover's work, not this class's.
	 *
	 * @return array ['ok' => bool, 'message' => string]
	 */
	public static function hostCommand($verb) {
		if ($verb !== 'off') {
			return array('ok' => false, 'message' => 'unknown verb ' . $verb);
		}
		if (!is_file(self::CTL)) {
			return array('ok' => true, 'message' => 'the editor is not on this server');
		}
		if (!method_exists('RootRequest', 'helper')) {
			// This plugin on a core from before helper requests: nothing to ask with.
			return array('ok' => false, 'message' => 'This needs a newer version of Joinery itself (one whose server carries out helper requests). Upgrade the site, then try again.');
		}
		$run = RootRequest::helper(basename(self::CTL), array($verb));
		if ($run['state'] === 'queued') {
			// Root is busy and will switch it off when it is free. Until then
			// the editor's pages answer nobody: the plugin is off.
			return array('ok' => true, 'message' => 'the server has been asked to switch the editor off');
		}
		$rc = $run['code'] === null ? 1 : (int)$run['code'];
		$said = trim(str_replace("\n", ' ', $run['output']));
		if ($rc !== 0) {
			return array('ok' => false, 'message' => 'office-editor-ctl ' . $verb . ' failed (' . $rc . '): ' . $said
				. ' Run as root: sudo ' . self::CTL . ' ' . $verb);
		}
		return array('ok' => true, 'message' => $said);
	}
}
