<?php
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/RecipeToolInterface.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/QueueableToolInterface.php'));

/**
 * joinery_site — Joinery help about this site, in one tool with an action
 * (specs/ai_chat_joinery_help.md). Offered in every chat beside
 * search_joinery_docs, so its description is paid by every chat and is kept
 * to one short line an action; what it says about answering Joinery
 * questions (RULES) rides on the first Joinery read of a turn instead.
 *
 *   read_doc     one section of the documentation (JoineryDocs::read)
 *   pages        this site's admin pages as the asker's sidebar shows them
 *   look         a page's outline (utils/page_probe.php --outline-only, a
 *                child process), administrators only, three a turn
 *   health       the facts the help desk gets (ProblemReportBundle), operator
 *                level and Data access only: they go to the model's provider
 *   ask_support  a question to this site's help desk (SupportChatClient)
 *   file_bug     a problem report (ProblemReport::submit)
 *
 * ask_support and file_bug send this site's details off the site, so they
 * are queued for the person's approval (RiskHeuristic::isMutating names them,
 * and a missing or unknown action); the four reads run at once.
 *
 * @version 1.1 - says ask_support's reply goes to the Help panel and approval is a card in the chat
 * @version 1.0
 */
class JoinerySiteTool implements RecipeToolInterface, QueueableToolInterface {

	const READ_ACTIONS = array('read_doc', 'pages', 'look', 'health');
	const SEND_ACTIONS = array('ask_support', 'file_bug');

	/** Looks one turn may make: each makes and deletes a user and renders a page. */
	const MAX_LOOKS = 3;

	/** The longest a look may take before it is given up. */
	const LOOK_SECONDS = 120;

	/** The longest question or summary sent off the site. */
	const MAX_SEND = 4000;

	/**
	 * How to answer a Joinery question. Sent at the top of the first Joinery
	 * read of a turn (search_joinery_docs or a read action here), never in a
	 * chat's standing instructions: a chat that never asks about Joinery never
	 * pays for it. Tool results do not carry into later turns, so it comes
	 * again on the next turn's first read.
	 */
	const RULES = "[How to answer about Joinery: search_joinery_docs before saying how Joinery works, and cite path > heading. "
		. "Give a page's address only from a document or joinery_site pages; never build one. "
		. "Name a button, field or setting only from a document or joinery_site look. "
		. "When the documentation is silent, say so and offer joinery_site ask_support. "
		. "If the person says something you named is not there, believe them and look again.]";

	public static function name(): string {
		return 'joinery_site';
	}

	public static function description(): string {
		return 'Joinery help about this site. Actions: read_doc (path, heading: a section search_joinery_docs found); '
			. 'pages (this site\'s admin pages and addresses; word narrows); look (page: its headings, buttons, links, labels); '
			. 'health (version, plugins, recent errors); ask_support (question, summary: to Joinery support; '
			. 'the reply comes to the person\'s Help panel, never to you); file_bug (summary: a defect in Joinery). '
			. 'The last two wait for the person to approve a card shown in this chat.';
	}

	public static function inputSchema(): array {
		return array(
			'type' => 'object',
			'properties' => array(
				'action'   => array('type' => 'string', 'enum' => array_merge(self::READ_ACTIONS, self::SEND_ACTIONS)),
				'path'     => array('type' => 'string'),
				'heading'  => array('type' => 'string'),
				'word'     => array('type' => 'string'),
				'page'     => array('type' => 'string', 'description' => 'A path, e.g. /admin/admin_themes'),
				'question' => array('type' => 'string'),
				'summary'  => array('type' => 'string'),
			),
			'required' => array('action'),
		);
	}

	/** Whether a call must wait for approval: a send, or an action that is not one of the reads. */
	public static function queues(array $input): bool {
		return !in_array((string)($input['action'] ?? ''), self::READ_ACTIONS, true);
	}

	public function renderProposedAction(array $input): array {
		$action = (string)($input['action'] ?? '');
		if ($action === 'ask_support') {
			$lines = array('Send a question to Joinery support (the reply appears in the Help panel)');
			$lines = array_merge($lines, ProposedActionFacts::verbatim('question', $input['question'] ?? ''));
			$lines = array_merge($lines, ProposedActionFacts::verbatim('summary', $input['summary'] ?? ''));
		} elseif ($action === 'file_bug') {
			$lines = array('File a bug report about Joinery');
			$lines = array_merge($lines, ProposedActionFacts::verbatim('summary', $input['summary'] ?? ''));
		} else {
			return array('joinery_site with an action it does not have: ' . ProposedActionFacts::scalar($action));
		}
		$lines[] = 'This site\'s details go with it, as the Help panel sends them: version, theme, plugins, settings and recent errors for an administrator.';
		return $lines;
	}

	public function execute(array $input, ToolContext $ctx) {
		$action = (string)($input['action'] ?? '');
		switch ($action) {
			case 'read_doc':    return self::withRules($ctx, self::readDoc($input));
			case 'pages':       return self::withRules($ctx, self::pages($input, $ctx));
			case 'look':        return self::withRules($ctx, self::look($input, $ctx));
			case 'health':      return self::withRules($ctx, self::health($ctx));
			case 'ask_support': return self::askSupport($input, $ctx);
			case 'file_bug':    return self::fileBug($input, $ctx);
		}
		return self::error('no action "' . $action . '". Use one of: ' . implode(', ', array_merge(self::READ_ACTIONS, self::SEND_ACTIONS)) . '.');
	}

	/**
	 * A read's result with RULES in front when it is the turn's first Joinery
	 * read. Only a chat turn counts (ChatTurnContext); an error carries none.
	 */
	public static function withRules(ToolContext $ctx, $result) {
		if (is_array($result) || !($ctx instanceof ChatTurnContext) || !$ctx->takeJoineryRules()) {
			return $result;
		}
		return self::RULES . "\n\n" . $result;
	}

	// ------------------------------------------------------------- reads

	private static function readDoc(array $input) {
		$path = trim((string)($input['path'] ?? ''));
		if ($path === '') {
			return self::error('read_doc needs the path search_joinery_docs gave.');
		}
		$r = JoineryDocs::read($path, trim((string)($input['heading'] ?? '')));
		if ($r === null) {
			return self::error('no document "' . $path . '" here. Use a path search_joinery_docs returned.');
		}
		$note = ($r['plugin'] !== '' && !$r['active']) ? ' (plugin ' . $r['plugin'] . ', not active on this site)' : '';
		if (($r['text'] ?? null) === null) {
			return ($r['found'] ? 'Headings in ' : 'No such heading. Headings in ') . $path . $note . ":\n- " . implode("\n- ", $r['headings']);
		}
		return '## ' . $path . ' > ' . $r['heading'] . $note . "\n" . $r['text'];
	}

	/** The asker's admin sidebar: section, entry, address; a word keeps the entries and sections that hold it. */
	private static function pages(array $input, ToolContext $ctx) {
		$permission = self::permissionOf($ctx);
		$menu = MultiAdminMenu::getadminmenu($permission, '');
		$word = mb_strtolower(trim((string)($input['word'] ?? '')));
		$sections = array();
		foreach ($menu as $id => $item) {
			if (!$item['parent']) {
				$sections[$id] = array('name' => (string)$item['display'], 'page' => (string)$item['defaultpage'], 'entries' => array());
			}
		}
		foreach ($menu as $item) {
			if ($item['parent'] && isset($sections[$item['parent']])) {
				$sections[$item['parent']]['entries'][] = (string)$item['display'] . ' -> ' . $item['defaultpage'];
			}
		}
		$lines = array();
		foreach ($sections as $s) {
			$entries = $s['entries'];
			if ($word !== '' && mb_strpos(mb_strtolower($s['name']), $word) === false) {
				$entries = array_values(array_filter($entries, function ($e) use ($word) { return mb_strpos(mb_strtolower($e), $word) !== false; }));
				if (!$entries) {
					continue;
				}
			}
			$lines[] = $entries ? $s['name'] . ': ' . implode('; ', $entries) : $s['name'] . ' -> ' . $s['page'];
		}
		if (!$lines) {
			return $word !== '' ? 'No admin page of this site has "' . $word . '" in its menu name. Try another word, or no word.'
				: 'This person sees no admin pages on this site.';
		}
		return "This site's admin menu as this person sees it (section: entry -> address):\n" . implode("\n", $lines);
	}

	/** A page's outline, through the page check script, as the administrator who asks. */
	private static function look(array $input, ToolContext $ctx) {
		if (self::permissionOf($ctx) < 10) {
			return 'Looking at a page is for this site\'s administrators only. Answer from the documentation, or offer ask_support.';
		}
		if ($ctx instanceof ChatTurnContext && $ctx->countLook() > self::MAX_LOOKS) {
			return self::error('three looks a turn at most. Answer from what you have.');
		}
		$page = trim((string)($input['page'] ?? ''));
		$path = (string)parse_url($page, PHP_URL_PATH);
		$path = $path !== '/' ? rtrim($path, '/') : $path;
		if ($path === '' || !preg_match(PageProbe::PAGE_PATTERN, $path)) {
			return self::error('give the page as a path from joinery_site pages, e.g. /admin/admin_themes.');
		}
		if (PageProbe::refused($path) || !in_array($path, PageProbe::node_pages(), true)) {
			return self::error($path . ' is not a page a look can open. Use an address from joinery_site pages.');
		}
		$r = self::runProbe($path);
		if ($r === null) {
			return self::error('the page check did not answer.');
		}
		if (!empty($r['error'])) {
			return self::error('the page check could not run: ' . $r['error']);
		}
		$status = (int)($r['status'] ?? 0);
		$o = is_array($r['outline'] ?? null) ? $r['outline'] : array();
		$out = array('The page ' . $path . ' as an administrator sees it now (HTTP ' . $status . '). '
			. 'Only words the site\'s code writes are listed; what people wrote is left out'
			. (!empty($o['held_back']) ? ' (' . (int)$o['held_back'] . ' texts)' : '')
			. '; controls drawn by JavaScript after the page loads are not seen.');
		if ($status >= 300 && $status < 400) {
			$out[] = 'The page sent the viewer elsewhere instead of showing itself.';
		}
		if (!empty($o['items'])) {
			$out[] = "On the page:\n" . implode("\n", $o['items']);
		}
		if (!empty($o['more'])) {
			$out[] = '(' . (int)$o['more'] . ' more not listed)';
		}
		return implode("\n\n", $out);
	}

	/**
	 * Run utils/page_probe.php PAGE admin --outline-only in its own process,
	 * from an argv array (no shell reads it), held to LOOK_SECONDS by
	 * timeout(1); its one JSON line, or null.
	 */
	public static function runProbe(string $path): ?array {
		if (!function_exists('proc_open')) {
			return null;
		}
		$proc = proc_open(array('timeout', (string)self::LOOK_SECONDS, ChatWorkerSpawner::phpBinary(),
			PathHelper::getIncludePath('utils/page_probe.php'), $path, 'admin', '--outline-only'), array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('file', '/dev/null', 'w')), $pipes);
		if (!is_resource($proc)) {
			return null;
		}
		$out = (string)stream_get_contents($pipes[1]);
		fclose($pipes[1]);
		proc_close($proc);
		$lines = preg_split('/\R/', trim($out));
		$r = json_decode((string)end($lines), true);
		return is_array($r) ? $r : null;
	}

	private static function health(ToolContext $ctx) {
		$permission = self::permissionOf($ctx);
		if (!Access::allows(ProblemReportBundle::OPERATOR_PERMISSION, $permission)) {
			return 'This site\'s health is for its operators only.';
		}
		if (!($ctx instanceof ChatTurnContext) || !$ctx->dataAccessOn()) {
			return 'Reading this site\'s health needs Data access on in this chat: it sends recent errors and settings to the AI model. '
				. 'Ask the person to turn on Data access, or answer from the documentation.';
		}
		$bundle = ProblemReportBundle::build($ctx->actingUserId(), $permission, false, null, '', '');
		unset($bundle['format'], $bundle['created'], $bundle['request'], $bundle['who'], $bundle['error']);
		$text = (string)json_encode($bundle, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
		return "This site's health, as the help desk would get it:\n"
			. UntrustedEnvelope::wrapBlock(mb_substr($text, 0, 12000), $ctx->untrustedNonce());
	}

	// ------------------------------------------------------------- sends (run on approval)

	private static function askSupport(array $input, ToolContext $ctx) {
		$question = trim((string)($input['question'] ?? ''));
		$summary = trim((string)($input['summary'] ?? ''));
		if ($question === '') {
			return self::error('ask_support needs the question.');
		}
		$reporter = self::reporter($ctx);
		if (!Access::allows(SupportChatClient::ASK_PERMISSION, $reporter['permission'])) {
			return self::error('asking Joinery support is for this site\'s administrators.');
		}
		if (!SupportChatClient::enabled()) {
			return self::error('this site has no support desk set (support_url, on Admin Settings).');
		}
		$message = mb_substr($question, 0, self::MAX_SEND) . ($summary !== '' ? "\n\nWhat we tried in this site's AI chat:\n" . mb_substr($summary, 0, self::MAX_SEND) : '');
		try {
			$data = SupportChatClient::askAs($reporter, 0, $message, '/admin/joinery_ai/chat');
		} catch (SupportChatException $e) {
			if ($e->reason === 'consent') {
				return self::error('this site has not yet said what the Help panel may send. Open the Help button at the top of an admin page and answer that once, then ask again.');
			}
			return self::error($e->getMessage());
		}
		return 'Sent to Joinery support at ' . SupportChatClient::destinationHost() . ' (Help panel thread #' . (int)($data['thread_id'] ?? 0) . '). '
			. 'The reply appears in the Help panel: the Help button at the top of an admin page.';
	}

	private static function fileBug(array $input, ToolContext $ctx) {
		$summary = trim((string)($input['summary'] ?? ''));
		if ($summary === '') {
			return self::error('file_bug needs a summary of what is wrong.');
		}
		$reporter = self::reporter($ctx);
		try {
			$report = ProblemReport::submit($reporter, ProblemReport::inputs(array('from' => '/admin/joinery_ai/chat')),
				mb_substr($summary, 0, self::MAX_SEND), null);
		} catch (ProblemReportException $e) {
			return self::error($e->getMessage());
		}
		return 'Filed as problem report #' . (int)$report->key . ' (' . $report->status_label() . ').';
	}

	// ------------------------------------------------------------- helpers

	/** The acting person's permission, from their user row. */
	private static function permissionOf(ToolContext $ctx): int {
		$user = new User($ctx->actingUserId(), TRUE);
		return $user->key ? (int)$user->get('usr_permission') : 0;
	}

	/**
	 * The reporter a send goes out as. Whether an admin is acting as this
	 * person comes from the approver's own session, which the approval
	 * request has; anywhere else it is false.
	 */
	private static function reporter(ToolContext $ctx): array {
		$logged_in_as = false;
		if (PHP_SAPI !== 'cli') {
			$session = SessionControl::get_instance();
			if ((int)$session->get_user_id() === $ctx->actingUserId()) {
				$logged_in_as = (bool)ProblemReport::reporter($session)['logged_in_as'];
			}
		}
		return array('user_id' => $ctx->actingUserId(), 'permission' => self::permissionOf($ctx), 'logged_in_as' => $logged_in_as);
	}

	private static function error(string $message): array {
		return array('content' => 'joinery_site: ' . $message, 'is_error' => true);
	}
}
