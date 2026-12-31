<?php
/**
 * DocumentText — the platform's one answer to "what does this file say?".
 *
 * Two faces, and the split between them is the whole security design:
 *
 *   PARENT SIDE (any web request): normalizeMime(), categoryForMime(),
 *   isExtractable(), mimeForExtension(), extractPath(), extractBytes(),
 *   parseWith(), parseWithMany(). These decide whether a file COULD be read
 *   and spawn the reader. They never open the bytes — not with finfo, not with
 *   ZipArchive, not with DOMDocument.
 *
 *   SANDBOX SIDE (utils/extract_document_text.php only): sandboxExtract() and
 *   everything under it, plus every SandboxParserInterface class. This is
 *   where attacker-supplied bytes are sniffed, unpacked and parsed, inside a
 *   short-lived `php -d memory_limit=…` subprocess that runs under the parser
 *   jail (specs/parser_jail.md): as the joinery-jail user, with no network, no
 *   forking, a kernel address-space ceiling and a seccomp deny-list, holding
 *   no config, no database and no key. A bomb, a hang or a runaway allocation
 *   kills only that child; a parser bug corrupts a process that can read the
 *   bytes it was given and nothing else. The parent reads the exit code and
 *   reports the file unreadable.
 *
 * Never call sandboxExtract() from a web request. The isolation is not a
 * nicety — an in-process memory fatal is uncatchable, and the parser retains
 * per-document state that accumulates across files in a long-lived process.
 *
 * A node without the launcher (JAIL_LAUNCHER) runs the same subprocess as the
 * web user and says so: once per process in the error log, in VaultHealth, and
 * in the admin notice ParserJailNotice. JAIL_REQUIRED turns that into a
 * refusal to parse, in the release after the fleet carries the launcher.
 *
 * Extracted text is ALWAYS valid UTF-8: it crosses a JSON boundary, and
 * json_encode() fails outright on a malformed sequence, so one Latin-1 .txt
 * would otherwise take down the whole response.
 *
 * See specs/safe_attachment_preview.md and docs/document_text.md.
 *
 * @version 1.9.4 - code and settings files (css, py, php, ts, .env, Makefile and their kind) are known by name
 * @version 1.9.3 - a read whose class map was removed between the look and the launch (a plugin switched, an upgrade)
 *                runs once more instead of failing (classMapWentAway())
 * @version 1.9.2 - jailRuns() keeps one answer per entrance to the launcher (jailEntrance(): run directly, or through
 *   its daemon's socket from a PHP service that may not gain privileges), so neither answers for the other
 * @version 1.9.1 - scrub() copies a text only when it has something to mend
 * @version 1.9.0 - jailRuns(): one harmless run through the installed launcher, kept; a launcher that is
 *   installed and refuses every run (a kernel below its floor) read as a working jail. jailProbe(),
 *   jailRefusalAdvice()
 * @version 1.8.0 - a handler class may name folders its subprocess reads (sandboxReads(), an allowlist);
 *   runTool() can hand a program its input as a file (the launcher's --stdin-file, or a file of the caller's own
 *   where there is no launcher); jailFeatures() is the one reader of the launcher's features line
 * @version 1.7.3 - runTool() takes the data files a program may read besides its binary (MimeSniffer's magic database)
 * @version 1.7.2 - a subprocess's answer has a ceiling (MAX_ANSWER_BYTES, runTool()'s $max_out): one that ran past
 *   what the caller's memory holds was a fatal no caller could catch
 * @version 1.7.1 - the subprocess starts with enable_dl=0: it could load any extension on the machine by name
 * @version 1.7.0 - runTool(): one program on outside bytes, fenced like the extractor (djpeg for ImageDecoder);
 *   the fenced PHP loads gd and exif for ImageCutter
 * @version 1.6.0 - Word 97-2003 (.doc): a compound file read with byte arithmetic, the piece table's text with
 *   fields shown as their results, tables as tabs and lines; an encrypted one is secured, Word 95 and older fail
 * @version 1.5.2 - jailFenced() caches through ApcuStore
 * @version 1.5.1 - inside the fence a staged container is emptied, not unlinked (the run
 *   has no unlink: reviewer2 D1); stage(), stagedIsOpen() and unstage() are public, the one
 *   staging door for a SandboxParserInterface class
 * @version 1.5.0 - the parser runs on the allowlist fence (specs/sandboxed_php_plugins.md
 *   WP1): `php -n` with named extensions, read grants for the tree's .php files, the
 *   vendor directory and the class map, and a capped per-run staging folder the
 *   launcher owns; a launcher from before the fence keeps the old call until the
 *   root step replaces it
 * @version 1.4.0 - clip(): UTF-8-safe truncation for byte-limited columns
 * @version 1.3.0
 * @changelog 1.3.0 - the parser jail: the subprocess runs under joinery-jail
 *   where installed (fallback + finding where not); the vendor path travels on
 *   argv so the child never reads settings; extractPath() streams the file so
 *   the jail never opens a caller's path; the stale-staging sweep runs in the
 *   child; parseWith()/parseWithMany() run a SandboxParserInterface class in
 *   the same subprocess; xmlDoc() is public as the one XML door for parsers
 * @changelog 1.2.0 - emlText() parses through MimeParse (a body quoting its own
 *   MIME boundary hangs the Horde parser); toUtf8() is now the platform-wide
 *   charset ladder, delegated to by the mailbox ingest paths
 * @changelog 1.1.0 - review fixes: staged /dev/shm cleanup survives a killed child; RTF skip-group and \uN fallback correctness; unknown declared charsets fall back to detection; sandbox stdout pinned clean of PHP diagnostics; single hardened XML parse; canPreview() as the one eligibility rule; multi-attendee .ics
 */

/**
 * A parse that could not produce text. `kind` is a DocumentText status;
 * `category` is what the file turned out to be, when that was established
 * before the failure — a scanned PDF and an unreadable spreadsheet deserve
 * different wording, so the category survives the failure.
 */
class DocumentTextException extends Exception {
	public $kind;
	public $category;
	public function __construct(string $message, string $kind = 'failed', ?string $category = null) {
		parent::__construct($message);
		$this->kind = $kind;
		$this->category = $category;
	}
}

class DocumentText {

	/** Hard ceiling on the extraction subprocess wall-clock (seconds). */
	const TIMEOUT_SECONDS = 20;
	/** Hard memory ceiling handed to the extraction subprocess (PHP's own). */
	const MEMORY_LIMIT = '256M';

	/**
	 * The parser jail's launcher, installed setuid root by
	 * maintenance_scripts/install_tools/install_parser_jail.sh at the
	 * platform's root moments. Outside the tree on purpose: the web user
	 * cannot replace it.
	 */
	const JAIL_LAUNCHER = '/usr/local/sbin/joinery-jail';
	/**
	 * Whether a missing launcher refuses to parse. False: the subprocess runs
	 * unjailed as the web user and the fact is reported (once in the log, in
	 * VaultHealth, in the admin header). It stays false by decision: a
	 * self-hosted box whose owner never runs the installer keeps the previous
	 * posture rather than losing previews, reports and fetched pages. Managed
	 * nodes are always jailed because the agent-run upgrade installs it.
	 */
	const JAIL_REQUIRED = false;
	/**
	 * Address space the kernel allows the jailed child, in bytes. PHP's
	 * MEMORY_LIMIT bounds what PHP allocates; what libzip, libxml2 and the
	 * interpreter itself map sits outside that count, and this is the backstop
	 * for it. The interpreter alone maps ~140 MB before reading a byte.
	 */
	const JAIL_ADDRESS_SPACE_BYTES = 671088640;
	/**
	 * The per-run folder the launcher gives the parser for staging a
	 * container (stage()), summed by the launcher every 50 ms and killed over
	 * this. Also the per-file limit inside it.
	 */
	const JAIL_SCRATCH_BYTES = 67108864;
	/**
	 * The launcher's usage line carries this from the allowlist fence on
	 * (joinery_jail/main.go interfaceMark). A launcher without it is the
	 * deny-list one, which refuses the fence's options; until the root step
	 * replaces it, that launcher is called the old way.
	 */
	const JAIL_INTERFACE_MARK = 'JOINERY_JAIL_INTERFACE=2';
	/**
	 * The launcher's usage line names what it can do beyond the fence after
	 * this (joinery_jail/main.go featuresMark): `watch-fd`, `stdin-file`.
	 * jailFeatures() is the one reader.
	 */
	const JAIL_FEATURES_MARK = 'JOINERY_JAIL_FEATURES=';
	/**
	 * In runTool()'s argv with $stdin_as_file: the argument that becomes the
	 * path of the file holding the input (joinery_jail/main.go stdinFileToken).
	 */
	const STDIN_FILE_TOKEN = '{stdin-file}';
	/** The caller's own input file where no launcher stages one (runTool()). */
	const TOOL_INPUT_PREFIX = 'joinery_tool_input_';
	/**
	 * Shared extensions the parser and its handler classes use, loaded by name
	 * under `php -n`: the fence grants no ini file. One compiled into PHP needs
	 * no line and gets none. Never ffi.
	 */
	const PARSER_EXTENSIONS = array('ctype', 'dom', 'exif', 'fileinfo', 'gd', 'iconv', 'mbstring', 'posix',
		'simplexml', 'tokenizer', 'xml', 'xmlreader', 'xmlwriter', 'zip');
	/** Where the launcher puts a run's own folder (joinery_jail/main.go scratchPrefix). */
	const JAIL_RUN_FOLDER_PREFIX = '/dev/shm/joinery-jail-run.';
	/**
	 * The most a subprocess may answer. Its answer is held in the caller's
	 * memory (a web worker's memory_limit is 128 MB), so one that runs past
	 * this is stopped and reported, never collected.
	 */
	const MAX_ANSWER_BYTES = 33554432;
	/** Cap on returned text, in characters. */
	const DEFAULT_MAX_CHARS = 50000;

	/** Marker appended when text is cut at the character ceiling. */
	const TRUNCATION_MARKER = "\n\n[... attachment text truncated ...]";

	// Outcome markers. joinery_ai persists these in aia_extract_status, so the
	// first four VALUES are fixed — renaming one rewrites history.
	const OK        = 'ok';         // text present
	const EMPTY     = 'empty';      // parsed cleanly, no text layer (scanned)
	const FAILED    = 'failed';     // parser error, timeout, or OOM
	const SKIPPED   = 'skipped';    // not an extractable type
	const SECURED   = 'secured';    // encrypted / permission-restricted document
	const TOO_LARGE = 'too_large';  // over the byte ceiling, never parsed

	/**
	 * Detected MIME -> routing category. Keyed on the exact MIME; the one
	 * pattern rule is that any other `text/…` falls through to 'text', because a
	 * .log or .yml is exactly as safe to show as a .txt when it is shown AS
	 * text. Anything not resolvable here is not extractable, full stop.
	 */
	const CATEGORY = array(
		'application/pdf'          => 'pdf',
		'text/html'                => 'html',
		'application/xhtml+xml'    => 'html',
		'text/plain'               => 'text',
		'text/markdown'            => 'text',
		'text/x-markdown'          => 'text',
		'text/csv'                 => 'text',
		'application/csv'          => 'text',
		'application/json'         => 'text',
		'application/x-yaml'       => 'text',
		'application/yaml'         => 'text',
		'application/toml'         => 'text',
		'application/x-sh'         => 'text',
		'application/sql'          => 'text',
		'application/javascript'   => 'text',
		'application/x-httpd-php'  => 'text',
		'text/rtf'                 => 'rtf',
		'application/rtf'          => 'rtf',
		'text/xml'                 => 'xml',
		'application/xml'          => 'xml',
		'image/svg+xml'            => 'xml',
		'message/rfc822'           => 'eml',
		'text/calendar'            => 'ics',
		'application/ics'          => 'ics',
		'text/x-vcalendar'         => 'ics',
		'application/zip'          => 'archive',
		'application/x-zip-compressed' => 'archive',
		'application/vnd.openxmlformats-officedocument.wordprocessingml.document'   => 'docx',
		'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'         => 'xlsx',
		'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
		'application/vnd.oasis.opendocument.text'         => 'odf',
		'application/vnd.oasis.opendocument.spreadsheet'  => 'odf',
		'application/vnd.oasis.opendocument.presentation' => 'odf',
		'application/epub+zip'     => 'epub',
		'application/msword'       => 'doc',
	);

	/**
	 * Extension -> canonical MIME. Needed because senders lie: 71% of the real
	 * PDFs in the mailbox corpus arrive declared application/octet-stream, and
	 * eligibility decided from the declared type alone would hide the button on
	 * most of them. This is a UI hint ONLY — the sandbox re-sniffs the bytes and
	 * that detected type is the only one a parser ever sees.
	 */
	const EXTENSION_MIME = array(
		'pdf'  => 'application/pdf',
		'htm'  => 'text/html',        'html' => 'text/html',
		'xhtml'=> 'application/xhtml+xml',
		'txt'  => 'text/plain',       'text' => 'text/plain',
		'log'  => 'text/plain',       'ini'  => 'text/plain',
		'conf' => 'text/plain',       'cfg'  => 'text/plain',
		'srt'  => 'text/plain',       'vtt'  => 'text/plain',
		'vcf'  => 'text/plain',       'tsv'  => 'text/plain',
		'md'   => 'text/markdown',    'markdown' => 'text/markdown',
		'csv'  => 'text/csv',
		'json' => 'application/json',
		'yml'  => 'application/x-yaml', 'yaml' => 'application/x-yaml',
		'toml' => 'application/toml',
		'sh'   => 'application/x-sh',
		'sql'  => 'application/sql',
		'js'   => 'application/javascript',
		'rtf'  => 'application/rtf',
		'xml'  => 'application/xml',  'svg'  => 'image/svg+xml',
		'eml'  => 'message/rfc822',
		'ics'  => 'text/calendar',    'ical' => 'text/calendar',
		'zip'  => 'application/zip',
		'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
		'doc'  => 'application/msword',
		'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
		'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
		'odt'  => 'application/vnd.oasis.opendocument.text',
		'ods'  => 'application/vnd.oasis.opendocument.spreadsheet',
		'odp'  => 'application/vnd.oasis.opendocument.presentation',
		'epub' => 'application/epub+zip',
		// Code and settings files, read as plain text. A name with no dot
		// (Makefile, README) and one that starts with it (.env) are looked up whole.
		'css'  => 'text/plain', 'scss' => 'text/plain', 'sass' => 'text/plain', 'less' => 'text/plain',
		'mjs'  => 'text/plain', 'cjs'  => 'text/plain', 'ts'   => 'text/plain', 'tsx'  => 'text/plain',
		'jsx'  => 'text/plain', 'vue'  => 'text/plain', 'svelte' => 'text/plain',
		'php'  => 'text/plain', 'phtml' => 'text/plain', 'twig' => 'text/plain', 'py'   => 'text/plain',
		'rb'   => 'text/plain', 'pl'   => 'text/plain', 'pm'   => 'text/plain', 'lua'  => 'text/plain',
		'r'    => 'text/plain', 'c'    => 'text/plain', 'h'    => 'text/plain', 'cc'   => 'text/plain',
		'cpp'  => 'text/plain', 'hpp'  => 'text/plain', 'cs'   => 'text/plain', 'java' => 'text/plain',
		'kt'   => 'text/plain', 'scala' => 'text/plain', 'groovy' => 'text/plain', 'gradle' => 'text/plain',
		'go'   => 'text/plain', 'rs'   => 'text/plain', 'swift' => 'text/plain', 'dart' => 'text/plain',
		'bash' => 'text/plain', 'zsh'  => 'text/plain', 'fish' => 'text/plain', 'bat'  => 'text/plain',
		'cmd'  => 'text/plain', 'ps1'  => 'text/plain', 'psm1' => 'text/plain', 'awk'  => 'text/plain',
		'env'  => 'text/plain', 'properties' => 'text/plain', 'editorconfig' => 'text/plain',
		'gitignore' => 'text/plain', 'gitattributes' => 'text/plain', 'dockerignore' => 'text/plain',
		'htaccess' => 'text/plain', 'dockerfile' => 'text/plain', 'makefile' => 'text/plain',
		'mk'   => 'text/plain', 'cmake' => 'text/plain', 'tf'  => 'text/plain', 'proto' => 'text/plain',
		'graphql' => 'text/plain', 'jsonl' => 'text/plain', 'ndjson' => 'text/plain', 'json5' => 'text/plain',
		'jsonc' => 'text/plain', 'geojson' => 'text/plain', 'diff' => 'text/plain', 'patch' => 'text/plain',
		'tex'  => 'text/plain', 'bib'  => 'text/plain', 'rst'  => 'text/plain', 'adoc' => 'text/plain',
		'org'  => 'text/plain', 'readme' => 'text/plain', 'license' => 'text/plain', 'changelog' => 'text/plain',
	);

	// Zip-container bounds, enforced before any member is read. These sit INSIDE
	// the subprocess, so they are a second line behind timeout + memory_limit,
	// never a replacement for them.
	const ZIP_MAX_ENTRY_BYTES = 12582912;   // 12MB per member, uncompressed
	const ZIP_MAX_TOTAL_BYTES = 41943040;   // 40MB summed, uncompressed
	const ZIP_MAX_RATIO       = 200;        // uncompressed:compressed, above 1MB
	const ZIP_MAX_PARTS       = 400;        // slides / chapters read
	const ZIP_MAX_SHEETS      = 50;         // worksheets read
	const ARCHIVE_MAX_LISTED  = 500;        // entries named in a manifest

	// ---- Classification (parent side; opens nothing) -----------------------

	/** Bare MIME (strip any ;charset= parameter), lowercased. */
	public static function normalizeMime($mime): string {
		$mime = strtolower(trim((string)$mime));
		$semi = strpos($mime, ';');
		if ($semi !== false) $mime = trim(substr($mime, 0, $semi));
		return $mime;
	}

	/** Routing category for a MIME, or null when nothing here can read it. */
	public static function categoryForMime($mime): ?string {
		$mime = self::normalizeMime($mime);
		if ($mime === '') return null;
		if (isset(self::CATEGORY[$mime])) return self::CATEGORY[$mime];
		// Any other text/* is text. Deliberately last, so text/html, text/rtf,
		// text/xml and text/calendar keep their own parsers.
		if (strpos($mime, 'text/') === 0) return 'text';
		return null;
	}

	/** True when this MIME names something we can turn into readable text. */
	public static function isExtractable($mime): bool {
		return self::categoryForMime($mime) !== null;
	}

	/**
	 * Should this file be OFFERED a text preview? The one eligibility rule:
	 * whoever draws the button, whoever answers the endpoint, and whatever
	 * tests either, all call this — so they cannot drift apart. A UI hint
	 * only: the sandbox re-sniffs the bytes, and that detected type is the
	 * only one a parser ever sees.
	 */
	public static function canPreview($declared, ?string $filename): bool {
		return self::isExtractable(self::bestMimeGuess($declared, $filename));
	}

	/** Canonical MIME for a filename extension, or null. Case-insensitive; a
	 *  full filename works as well as a bare extension. */
	public static function mimeForExtension(?string $ext): ?string {
		if ($ext === null) return null;
		$ext = strtolower(trim($ext));
		if ($ext === '') return null;
		$dot = strrpos($ext, '.');
		if ($dot !== false) $ext = substr($ext, $dot + 1);
		return self::EXTENSION_MIME[$ext] ?? null;
	}

	/** The MIME to treat a file as, preferring a declared type we understand and
	 *  falling back to what its name claims. Hint only — see EXTENSION_MIME. */
	public static function bestMimeGuess($declared, ?string $filename): string {
		$declared = self::normalizeMime($declared);
		if (self::isExtractable($declared)) return $declared;
		$byExt = self::mimeForExtension($filename);
		return $byExt !== null ? $byExt : $declared;
	}

	// ---- Extraction (parent side; spawns the sandbox) ----------------------

	/**
	 * Extract text from a file on local disk.
	 *
	 * @return array{status:string, category:?string, text:string, detail:?string}
	 *         Never throws. text is always valid UTF-8.
	 */
	public static function extractPath(string $path, $mime = '', int $maxChars = self::DEFAULT_MAX_CHARS): array {
		if (!is_file($path) || !is_readable($path)) {
			return self::result(self::FAILED, null, '', 'unreadable path');
		}
		// The bytes go down stdin like everything else: the jail user cannot
		// read an uploaded temp file or a private upload, and it should not
		// be able to. The caller can read it, so the caller reads it.
		$bytes = @file_get_contents($path);
		if ($bytes === false) {
			return self::result(self::FAILED, null, '', 'unreadable path');
		}
		if ($bytes === '') {
			return self::result(self::EMPTY, null, '', 'no bytes');
		}
		return self::run($bytes, array('document', '-', self::normalizeMime($mime) ?: 'application/octet-stream', max(1, $maxChars)),
			$path . ', hint ' . ($mime !== '' ? self::normalizeMime($mime) : 'none'));
	}

	/**
	 * Extract text from bytes already in memory. The bytes go to the subprocess
	 * over stdin and never touch disk-backed storage — which is the point on a
	 * protected mailbox, where the plaintext is sealed content and /tmp is
	 * exactly where it must not land.
	 *
	 * @return array{status:string, category:?string, text:string, detail:?string}
	 */
	public static function extractBytes(string $bytes, $mime = '', int $maxChars = self::DEFAULT_MAX_CHARS): array {
		if ($bytes === '') {
			return self::result(self::EMPTY, null, '', 'no bytes');
		}
		$mime = self::normalizeMime($mime);
		return self::run($bytes, array('document', '-', $mime !== '' ? $mime : 'application/octet-stream', max(1, $maxChars)),
			strlen($bytes) . ' stdin bytes, hint ' . ($mime !== '' ? $mime : 'none'));
	}

	/**
	 * Run a SandboxParserInterface class over one input, in the same jailed
	 * subprocess the documents use. The class's file is resolved here (the
	 * parent has the class map; the child is handed a path) and its
	 * sandboxParse() runs there with the bytes on stdin. The result's `text`
	 * is whatever the class returned — text, a fragment, or JSON.
	 *
	 * @param string $class   a class implementing SandboxParserInterface
	 * @param string $bytes   the input
	 * @param array  $options JSON-safe options for the class
	 * @return array{status:string, category:?string, text:string, detail:?string}
	 *         Never throws. `category` is the class name.
	 */
	public static function parseWith(string $class, string $bytes, array $options = array(), int $max_answer = self::MAX_ANSWER_BYTES): array {
		return self::parseWithConsuming($class, $bytes, $options, $max_answer);
	}

	/**
	 * parseWith() for a large input: $bytes is emptied as soon as the
	 * subprocess has all of it, so a large input and the answer are never both
	 * held in the caller's memory (one of 64 KB or less goes when the run
	 * ends). Treat $bytes as gone after the call: it
	 * is emptied on every ordinary path, and left as it was only when the
	 * run was cut short (a stalled pipe, an answer over the ceiling).
	 */
	public static function parseWithConsuming(string $class, string &$bytes, array $options = array(), int $max_answer = self::MAX_ANSWER_BYTES): array {
		$file = self::handlerFile($class);
		if ($file === null) {
			return self::result(self::FAILED, null, '', $class . ' is not a SandboxParserInterface class');
		}
		$reads = self::sandboxReadFolders($class);
		if ($reads['refused'] !== null) {
			error_log('DocumentText: ' . $reads['refused']);
			return self::result(self::FAILED, null, '', $reads['refused']);
		}
		$label = $class . ', ' . strlen($bytes) . ' bytes';
		return self::run($bytes, array('parser', $file, $class, self::encodeOptions($options)), $label, $max_answer);
	}

	/**
	 * The same, over many inputs in one subprocess: a page of fifty list rows
	 * is one spawn, not fifty. Returns the outputs keyed exactly as $inputs
	 * was, null where an input failed to parse; the whole call yields nulls
	 * when the subprocess itself failed (its reason is logged).
	 *
	 * @param string   $class   a class implementing SandboxParserInterface
	 * @param string[] $inputs  the inputs, any keys
	 * @param array    $options JSON-safe options for the class
	 * @return array<mixed, ?string>
	 */
	public static function parseWithMany(string $class, array $inputs, array $options = array()): array {
		$nulls = array_fill_keys(array_keys($inputs), null);
		if (!count($inputs)) return $nulls;
		$file = self::handlerFile($class);
		if ($file === null) {
			error_log('DocumentText: ' . $class . ' is not a SandboxParserInterface class');
			return $nulls;
		}
		$reads = self::sandboxReadFolders($class);
		if ($reads['refused'] !== null) {
			error_log('DocumentText: ' . $reads['refused']);
			return $nulls;
		}
		// Keys travel as a list so a numeric key never becomes a string one on
		// the way back; the answer is re-keyed here.
		$keys = array_keys($inputs);
		$list = array();
		foreach ($keys as $k) $list[] = is_string($inputs[$k]) ? $inputs[$k] : '';
		$payload = json_encode($list, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
		if ($payload === false) {
			error_log('DocumentText: parseWithMany could not encode the inputs for ' . $class);
			return $nulls;
		}
		$r = self::run($payload, array('parser', $file, $class, self::encodeOptions($options), 'many'),
			$class . ', ' . count($inputs) . ' inputs');
		if ($r['status'] !== self::OK && $r['status'] !== self::EMPTY) {
			error_log('DocumentText: parseWithMany ' . $class . ' failed: ' . (string)$r['detail']);
			return $nulls;
		}
		$decoded = json_decode($r['text'], true);
		if (!is_array($decoded)) return $nulls;
		$out = array();
		foreach ($keys as $i => $k) {
			$v = $decoded[$i] ?? null;
			$out[$k] = is_string($v) ? $v : null;
		}
		return $out;
	}

	/** The file declaring a SandboxParserInterface class, or null when it is not one. */
	private static function handlerFile(string $class): ?string {
		if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $class) || !class_exists($class)) return null;
		if (!is_subclass_of($class, 'SandboxParserInterface', true)) return null;
		try {
			$file = (new ReflectionClass($class))->getFileName();
		} catch (Throwable $e) {
			return null;
		}
		return is_string($file) && $file !== '' ? $file : null;
	}

	/**
	 * The folders a handler class asks its subprocess to read, checked. A
	 * class may declare `public static function sandboxReads(): array` of
	 * folders holding data its library reads (font definitions). A grant on a
	 * folder is every file beneath it, so this is an allowlist: each entry is
	 * a real directory with no link on the way to it, under core's includes/
	 * or under the handler's own plugin folder, and is neither the folder the
	 * handler file sits in nor any folder above it. One bad entry refuses the
	 * whole declaration: the parse does not run.
	 *
	 * @return array{folders:string[], refused:?string} real paths; `refused` says why not
	 */
	public static function sandboxReadFolders(string $class): array {
		$file = self::handlerFile($class);
		if ($file === null || !method_exists($class, 'sandboxReads')) {
			return array('folders' => array(), 'refused' => null);
		}
		$refuse = function (string $why) use ($class): array {
			return array('folders' => array(), 'refused' => $class . '::sandboxReads() ' . $why);
		};
		try {
			$declared = $class::sandboxReads();
		} catch (Throwable $e) {
			return $refuse('threw');
		}
		if (!is_array($declared)) return $refuse('did not return a list');
		$tree = realpath(PathHelper::getRootDir());
		$handler = realpath($file);
		if ($tree === false || $handler === false) return $refuse('cannot be checked: the tree or the handler file has no real path');
		$allowed = array($tree . '/includes/');
		if (preg_match('#^' . preg_quote($tree, '#') . '/plugins/([^/]+)/#', $handler, $m)) {
			$allowed[] = $tree . '/plugins/' . $m[1] . '/';
		}
		$folders = array();
		foreach ($declared as $entry) {
			if (!is_string($entry) || $entry === '' || $entry[0] !== '/') return $refuse('names something that is not an absolute path');
			$entry = rtrim($entry, '/');
			$real = realpath($entry);
			if ($real === false || !is_dir($real)) return $refuse('names ' . $entry . ', which is not a folder');
			// No link anywhere on the way: the name given is the real name,
			// once the tree's own root is read as its real path.
			$root = PathHelper::getRootDir();
			$given = strpos($entry . '/', $root . '/') === 0 ? $tree . substr($entry, strlen($root)) : $entry;
			if ($given !== $real) return $refuse('names ' . $entry . ', which is not the folder\'s real name (a link, or a name with .. or // in it)');
			$inside = false;
			foreach ($allowed as $base) {
				if (strpos($real . '/', $base) === 0 && $real . '/' !== $base) $inside = true;
			}
			if (!$inside) return $refuse('names ' . $entry . ', which is outside includes/ and the handler\'s own plugin');
			if (strpos($handler, $real . '/') === 0) return $refuse('names ' . $entry . ', which holds the handler itself');
			$folders[] = $real;
		}
		return array('folders' => array_values(array_unique($folders)), 'refused' => null);
	}

	private static function encodeOptions(array $options): string {
		$json = json_encode($options, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
		return $json === false ? '{}' : $json;
	}

	/**
	 * True when the parser jail's launcher is installed the way the installer
	 * leaves it: present, owned by root, setuid. A file that is any less than
	 * that is not a jail, and is not used as one.
	 */
	public static function jailAvailable(): bool {
		static $known = null;
		if ($known !== null) return $known;
		$p = self::JAIL_LAUNCHER;
		$known = is_file($p) && is_executable($p)
			&& (int)@fileowner($p) === 0
			&& ((int)@fileperms($p) & 04000) === 04000;
		return $known;
	}

	/**
	 * Whether the installed launcher can run anything here: one harmless run
	 * through it, the proof its installer and the host report make. A
	 * launcher that is installed can still refuse every run, and then every
	 * parse on this node fails while pages load; the usual reason is a kernel
	 * below the fence's Landlock floor (Linux 6.12), which a container gets
	 * from its host whatever release the container itself runs.
	 *
	 * Asked once per launcher, kernel and entrance and kept (APCu, and a file
	 * in the site's cache folder for where APCu is off): a pass for a day, a
	 * refusal for ten minutes, so a repaired machine reads right soon after.
	 * The entrance is part of the question because the launcher has two: a
	 * caller that may become root runs it directly, and a caller that may not
	 * (a fenced PHP service) reaches it through its daemon's socket. One can
	 * work while the other does not, so neither answers for the other.
	 * With no launcher there is nothing to run, and the answer is a pass:
	 * jailAvailable() is the reader of that fact.
	 *
	 * @return array{ok:bool,reason:string} reason is the launcher's own last line
	 */
	public static function jailRuns(): array {
		static $known = array();
		if (!self::jailAvailable()) return array('ok' => true, 'reason' => '');
		$st = @stat(self::JAIL_LAUNCHER);
		$entrance = self::jailEntrance();
		$key = ($st === false ? '' : $st['ino'] . ':' . $st['size'] . ':' . $st['mtime']) . ':' . php_uname('r') . ':' . $entrance;
		if (isset($known[$key])) return $known[$key];
		$apcu = 'joinery_jail_runs_' . md5($key);
		if (ApcuStore::enabled()) {
			$hit = ApcuStore::fetch($apcu, $ok);
			if ($ok && is_array($hit) && isset($hit['ok'], $hit['reason'])) return $known[$key] = $hit;
		}
		// Where APCu is off (nothing in the installer puts it in), the answer
		// is kept in a small file in the site's cache folder, or every admin
		// page view would pay for the run.
		$file = PathHelper::getSiteRoot() . '/cache/parser_jail_runs_' . $entrance . '.json';
		$kept = self::jailRunsRecall($file, $key, time());
		if ($kept !== null) return $known[$key] = $kept;
		// `timeout` bounds a launcher that hangs before its own --timeout starts.
		$answer = self::jailProbe(array('timeout', '15', self::JAIL_LAUNCHER, '--timeout=5', '--', '/usr/bin/id', '-u'));
		ApcuStore::store($apcu, $answer, $answer['ok'] ? self::JAIL_RUNS_PASS_SECONDS : self::JAIL_RUNS_REFUSAL_SECONDS);
		self::jailRunsRemember($file, $key, $answer, time());
		return $known[$key] = $answer;
	}

	/**
	 * Which of the launcher's two entrances this process uses: 'socket' when
	 * the process may not gain privileges, so the launcher hands the run to
	 * its daemon, and 'direct' otherwise.
	 */
	public static function jailEntrance(): string {
		return PhpSandbox::fenced() ? 'socket' : 'direct';
	}

	/** How long jailRuns() keeps a pass, and a refusal. */
	const JAIL_RUNS_PASS_SECONDS = 86400;
	const JAIL_RUNS_REFUSAL_SECONDS = 600;

	/**
	 * The kept answer in $file, when it is for this launcher and kernel
	 * ($key) and still fresh; null otherwise. Public for its test.
	 *
	 * @return array{ok:bool,reason:string}|null
	 */
	public static function jailRunsRecall(string $file, string $key, int $now): ?array {
		$data = json_decode((string)@file_get_contents($file), true);
		if (!is_array($data) || ($data['key'] ?? null) !== $key || !is_bool($data['ok'] ?? null)
				|| !is_string($data['reason'] ?? null) || !is_int($data['at'] ?? null)) {
			return null;
		}
		$age = $now - $data['at'];
		if ($age < 0 || $age >= ($data['ok'] ? self::JAIL_RUNS_PASS_SECONDS : self::JAIL_RUNS_REFUSAL_SECONDS)) {
			return null;
		}
		return array('ok' => $data['ok'], 'reason' => $data['reason']);
	}

	/** Keep an answer for jailRunsRecall(). A cache folder that cannot be written keeps nothing; nor does root. */
	public static function jailRunsRemember(string $file, string $key, array $answer, int $now): void {
		// Root keeps nothing: the cache folder is the web user's, and root
		// does not write by name into a folder another user controls (a link
		// left at the name would be written through). A root run pays the run.
		if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
			return;
		}
		$tmp = $file . '.' . getmypid() . '.tmp';
		$json = json_encode(array('key' => $key, 'ok' => !empty($answer['ok']), 'reason' => (string)($answer['reason'] ?? ''), 'at' => $now));
		if (@file_put_contents($tmp, $json) === false || !@rename($tmp, $file)) {
			@unlink($tmp);
		}
	}

	/**
	 * One proof run, read: a pass is another user's number (the jail user's)
	 * and nothing else.
	 * Public so the reading can be tested against a stand-in command.
	 *
	 * @return array{ok:bool,reason:string}
	 */
	public static function jailProbe(array $argv): array {
		$spec = array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w'));
		$proc = @proc_open($argv, $spec, $pipes);
		if (!is_resource($proc)) {
			return array('ok' => false, 'reason' => 'the launcher could not be started');
		}
		$out = (string)stream_get_contents($pipes[1]);
		$err = (string)stream_get_contents($pipes[2]);
		fclose($pipes[1]); fclose($pipes[2]);
		proc_close($proc);
		if (preg_match('/^[1-9][0-9]*$/', trim($out)) === 1) {
			// The jail user's number: never root's, and never this process's
			// own, which is a launcher that ran the command unjailed.
			if (function_exists('posix_getuid') && (int)trim($out) === posix_getuid()) {
				return array('ok' => false, 'reason' => 'the command ran as this user, not the jail user');
			}
			return array('ok' => true, 'reason' => '');
		}
		$lines = array_values(array_filter(array_map('trim', explode("\n", $err . "\n" . $out)), 'strlen'));
		$last = $lines ? (string)end($lines) : 'the launcher gave no reason';
		$last = (string)preg_replace('/[^A-Za-z0-9 .,:;()\/_-]/', '', $last);
		return array('ok' => false, 'reason' => substr($last, 0, 160));
	}

	/**
	 * What to do about a launcher that refuses, for the reason it gave. One
	 * wording for the admin notice and the health check.
	 */
	public static function jailRefusalAdvice(string $reason): string {
		if (stripos($reason, 'Landlock') !== false) {
			return 'This machine\'s kernel is older than the jail needs (Linux 6.12 or later; Ubuntu 26.04 ships one). '
				. 'Where this machine is a container, the kernel is its host\'s, whatever release the container runs: '
				. 'upgrade the host, or move the site to a virtual machine. Afterwards, make the sizes of images '
				. 'uploaded meanwhile: php utils/regenerate_image_sizes.php';
		}
		return 'On the host, as root, this shows the reason: ' . self::JAIL_LAUNCHER . ' --timeout=5 -- /usr/bin/id -u '
			. '(it prints the jail user\'s number when it works).';
	}

	/**
	 * True when the installed launcher is the allowlist fence (it names
	 * JAIL_INTERFACE_MARK). Read from the binary itself, once per binary.
	 */
	public static function jailFenced(): bool {
		static $known = array();
		$st = @stat(self::JAIL_LAUNCHER);
		if ($st === false) return false;
		$key = $st['ino'] . ':' . $st['size'] . ':' . $st['mtime'];
		if (isset($known[$key])) return $known[$key];
		$apcu = 'joinery_jail_fenced_' . $key;
		if (ApcuStore::enabled()) {
			$hit = ApcuStore::fetch($apcu, $ok);
			if ($ok) return $known[$key] = (bool)$hit;
		}
		$bin = @file_get_contents(self::JAIL_LAUNCHER);
		$fenced = is_string($bin) && strpos($bin, self::JAIL_INTERFACE_MARK) !== false;
		ApcuStore::store($apcu, $fenced, 86400);
		return $known[$key] = $fenced;
	}

	/**
	 * What the installed launcher says it can do beyond the fence: the names
	 * after JAIL_FEATURES_MARK in its usage line (`watch-fd`, `stdin-file`).
	 * Read from the binary itself, once per binary. Empty with no launcher.
	 *
	 * @return string[]
	 */
	public static function jailFeatures(): array {
		static $known = array();
		$st = @stat(self::JAIL_LAUNCHER);
		if ($st === false) return array();
		$key = $st['ino'] . ':' . $st['size'] . ':' . $st['mtime'];
		if (isset($known[$key])) return $known[$key];
		$apcu = 'joinery_jail_feature_list_' . $key;
		if (ApcuStore::enabled()) {
			$hit = ApcuStore::fetch($apcu, $ok);
			if ($ok && is_array($hit)) return $known[$key] = $hit;
		}
		$bin = @file_get_contents(self::JAIL_LAUNCHER);
		// Unreadable is not "no features": nothing is remembered, since a
		// fixed permission changes neither the size nor the time.
		if (!is_string($bin)) return array();
		$features = self::featuresIn($bin);
		ApcuStore::store($apcu, $features, 86400);
		return $known[$key] = $features;
	}

	/** The feature names in a launcher's bytes. */
	public static function featuresIn(string $bin): array {
		// The list ends at a space: the launcher's usage line. Without that
		// the next string in the binary could join the last name.
		if (!preg_match('/' . preg_quote(self::JAIL_FEATURES_MARK, '/') . '([a-z0-9,-]+)(?=[ \n])/', $bin, $m)) return array();
		return array_values(array_filter(explode(',', $m[1]), 'strlen'));
	}

	/**
	 * What the fenced parser may read, as launcher options: the extractor
	 * script, the .php files of core's includes/ and data/ (it resolves core
	 * classes only, ClassAutoloader::restrictToCore()), the one handler file a
	 * `parser` call names, the vendor directory whole (libraries read data
	 * files beside their code), and the class map. Real paths: the launcher
	 * refuses a grant through a link.
	 *
	 * @return string[]
	 */
	private static function jailGrants(string $script, array $args): array {
		$grants = array();
		$tree = realpath(PathHelper::getRootDir());
		if ($tree !== false) {
			$grants[] = '--read-php=' . $tree . '/includes';
			$grants[] = '--read-php=' . $tree . '/data';
		}
		$real = realpath($script);
		if ($real !== false) $grants[] = '--read=' . $real;
		if (($args[0] ?? '') === 'parser' && isset($args[1])) {
			$handler = realpath((string)$args[1]);
			if ($handler !== false && is_file($handler)) $grants[] = '--read=' . $handler;
			// Folders the handler class declared (sandboxReadFolders() checked
			// them before this run was started, and checks them again here).
			if (isset($args[2])) {
				foreach (self::sandboxReadFolders((string)$args[2])['folders'] as $folder) {
					$grants[] = '--read=' . $folder;
				}
			}
		}
		$vendor = realpath(PathHelper::getComposerVendorPath());
		if ($vendor !== false) $grants[] = '--read=' . $vendor;
		$map = realpath(self::classMapFile());
		if ($map !== false && is_file($map)) $grants[] = '--read=' . $map;
		return $grants;
	}

	private static function classMapFile(): string {
		return PathHelper::getSiteRoot() . '/cache/class_map.json';
	}

	/**
	 * Did the launcher refuse because the class map it was told to grant is
	 * gone? ClassAutoloader::flush() removes the map whenever a plugin is
	 * switched or the site is upgraded, and that can fall between the look for
	 * it and the launch. Nothing has been parsed then, so the call can simply
	 * be made again. Public so the launcher's own words can be tested.
	 */
	public static function classMapWentAway(int $exit, string $stderr): bool {
		return $exit === 125 && preg_match('~grant \S*/class_map\.json: no such file~', $stderr) === 1;
	}

	/** `-d extension=` for each shared extension the parser needs that this PHP has. */
	private static function extensionArgs(): array {
		$dir = (string)ini_get('extension_dir');
		$args = array();
		foreach (self::PARSER_EXTENSIONS as $ext) {
			if ($dir !== '' && is_file($dir . '/' . $ext . '.so')) {
				$args[] = '-d';
				$args[] = 'extension=' . $ext;
			}
		}
		return $args;
	}

	/**
	 * The command line for one subprocess: the launcher's fence where the
	 * jail is installed, `timeout` where it is not. The PHP half is the same
	 * either way. display_errors is pinned to stderr: interpret() requires
	 * stdout to begin exactly with `category=`, and on a php.ini with
	 * display_errors=On the CLI default sink is stdout — one deprecation notice
	 * from a parser library would corrupt the header protocol and render as
	 * document text.
	 *
	 * @return string[]|null null when the jail is required and absent
	 */
	private static function command(string $script, array $args): ?array {
		$php = array_merge(array(
			self::phpBinary(),
			'-d', 'memory_limit=' . self::MEMORY_LIMIT,
			'-d', 'display_errors=stderr',
			// The extensions named are the extensions it has: no dl() adds one.
			'-d', 'enable_dl=0',
			$script,
			PathHelper::getComposerVendorPath(),
		), array_map('strval', $args));

		if (self::jailAvailable() && self::jailFenced()) {
			// No ini file inside the fence: -n, and the extensions by name.
			$fenced = array_merge(array(self::phpBinary(), '-n'), self::extensionArgs(), array_slice($php, 1));
			return array_merge(array(
				self::JAIL_LAUNCHER,
				'--timeout=' . (int)self::TIMEOUT_SECONDS,
				'--rlimit-as=' . (int)self::JAIL_ADDRESS_SPACE_BYTES,
				'--scratch=' . (int)self::JAIL_SCRATCH_BYTES,
			), self::jailGrants($script, $args), array('--'), $fenced);
		}
		if (self::jailAvailable()) {
			// The deny-list launcher, until the root step installs the fence.
			return array_merge(array(
				self::JAIL_LAUNCHER,
				'--timeout=' . (int)self::TIMEOUT_SECONDS,
				'--rlimit-as=' . (int)self::JAIL_ADDRESS_SPACE_BYTES,
				'--',
			), $php);
		}
		if (self::JAIL_REQUIRED) {
			return null;
		}
		self::noteUnjailed();
		return array_merge(array('timeout', (string)(int)self::TIMEOUT_SECONDS), $php);
	}

	/** Once per process: this node parses strangers' bytes as the web user. */
	private static function noteUnjailed(): void {
		static $said = false;
		if ($said) return;
		$said = true;
		error_log('DocumentText: parser jail not installed at ' . self::JAIL_LAUNCHER
			. '; parsing as the web user. Run install_parser_jail.sh as root (specs/parser_jail.md).');
	}

	/**
	 * Spawn the extraction subprocess with $args after the vendor path, feed
	 * it $stdin, and interpret what comes back.
	 *
	 * The parent PUMPS rather than write-then-read. Up to 15MB can go down
	 * stdin; if the child rejects the input early, stops reading and writes to
	 * stdout, a naive write-everything-first parent blocks on a full pipe
	 * opposite a child blocked the same way — a deadlock `timeout` converts into
	 * a guaranteed 20-second stall on every bad file.
	 */
	private static function run(string &$stdin, array $args, string $label, int $max_answer = self::MAX_ANSWER_BYTES, bool $again = true): array {
		$max_answer = max(4096, min(self::MAX_ANSWER_BYTES, $max_answer));
		$script = PathHelper::getIncludePath('utils/extract_document_text.php');
		if (!is_file($script)) {
			error_log('DocumentText: extractor script missing at ' . $script);
			return self::result(self::FAILED, null, '', 'extractor missing');
		}
		$cmd = self::command($script, $args);
		if ($cmd === null) {
			error_log('DocumentText: parser jail required and not installed (' . $label . ')');
			return self::result(self::FAILED, null, '', 'parser jail not installed');
		}

		$pipes = array();
		$proc = @proc_open($cmd, array(
			0 => array('pipe', 'r'),
			1 => array('pipe', 'w'),
			2 => array('pipe', 'w'),
		), $pipes);
		if (!is_resource($proc)) {
			return self::result(self::FAILED, null, '', 'could not spawn extractor');
		}

		$out = self::pump($pipes, $stdin, $max_answer);
		if ($out['overflow']) {
			@proc_terminate($proc, 9);
			proc_close($proc);
			error_log('DocumentText: the subprocess answered more than ' . $max_answer . ' bytes and was stopped (' . $label . ')');
			return self::result(self::FAILED, null, '', 'answer too large');
		}
		$exit = proc_close($proc);
		if ($again && self::classMapWentAway($exit, $out['stderr'])) {
			// PHP remembers real paths between requests; look at the disk again.
			clearstatcache(true, self::classMapFile());
			return self::run($stdin, $args, $label, $max_answer, false);
		}
		$stdin = '';

		return self::interpret($exit, $out['stdout'], $out['stderr'], $label);
	}

	/**
	 * Run one program on outside bytes: $stdin down its standard input, its
	 * standard output back. For a parser that is a program and not PHP (djpeg,
	 * for ImageDecoder). Fenced, it runs under the launcher exactly as the
	 * extractor does, granted its own binary and nothing else of the site;
	 * without the jail, or when the caller says not fenced, under `timeout`
	 * and an address-space limit as the calling user.
	 *
	 * A program that cannot read standard input (qpdf) gets the bytes as a
	 * file: pass $stdin_as_file and put STDIN_FILE_TOKEN in $argv where the
	 * path belongs. Fenced, the launcher writes the file in the run's own
	 * folder (--stdin-file). A launcher that cannot do that starts nothing:
	 * the answer has `unavailable` true, and the program is never run outside
	 * the fence on a box that has one. With no launcher, or not fenced, the
	 * file is the caller's own, 0600, in the temporary directory, removed
	 * when the program ends. That directory may be disk, and a worker killed
	 * mid-run leaves the file until the next such call sweeps it: a box with
	 * no launcher is a development box or one whose owner never ran the
	 * installer, and this is its posture. $stdin_as_file may be an extension for that file
	 * ("pdf") in place of true: a distribution's AppArmor profile can limit
	 * the program to files of its own type in a few places (Ubuntu's does for
	 * qpdf), and the temporary directory with the right extension is one.
	 *
	 * Exit codes are the launcher's and `timeout`'s: 124 timed out, 125 the
	 * launcher refused, over 128 killed by a signal.
	 *
	 * @param string[] $argv        the program (absolute path) and its arguments
	 * @param string   $stdin       the bytes to hand it
	 * @param int      $timeout     wall-clock seconds
	 * @param int      $limit_bytes address-space cap
	 * @param bool     $fenced      false to skip the launcher (a test's stand-in script)
	 * @param int      $max_out     the most it may answer; past it the program is killed and `overflow` is true
	 * @param string[] $reads       files the program may read besides its own binary (its data: a magic database)
	 * @param bool|string $stdin_as_file hand the bytes over as a file named where STDIN_FILE_TOKEN stands;
	 *                              a string is the extension the caller's own file carries
	 * @return array{exit:int,stdout:string,stderr:string,fenced:bool,overflow:bool,unavailable:bool}
	 */
	public static function runTool(array $argv, string $stdin, int $timeout, int $limit_bytes, bool $fenced = true, int $max_out = self::MAX_ANSWER_BYTES, array $reads = array(), $stdin_as_file = false): array {
		$extension = is_string($stdin_as_file) ? $stdin_as_file : '';
		$stdin_as_file = $stdin_as_file === true || $extension !== '';
		$argv = array_map('strval', array_values($argv));
		$timeout = max(1, $timeout);
		$limit_bytes = max(16777216, $limit_bytes);
		$plan = self::toolCommand($argv, $timeout, $limit_bytes, $reads, $stdin_as_file,
			$fenced && self::jailAvailable(), self::jailFenced(), self::jailFeatures());
		$in_fence = $plan['mode'] === 'fence';
		$none = array('stdout' => '', 'fenced' => $in_fence, 'overflow' => false, 'unavailable' => false);
		if ($plan['mode'] === 'refused') {
			return array('exit' => 127, 'stderr' => $plan['why']) + $none;
		}
		if ($plan['mode'] === 'unavailable') {
			return array('exit' => 125, 'stderr' => $plan['why'], 'unavailable' => true) + $none;
		}
		if ($plan['mode'] === 'plain' && $fenced) self::noteUnjailed();
		$cmd = $plan['cmd'];
		$own_file = null;
		if ($plan['own_file']) {
			// The caller's own file: this user reading what this user wrote.
			$own_file = self::toolInputFile($stdin, $timeout, $extension);
			if ($own_file === null) {
				return array('exit' => 127, 'stderr' => 'could not write the input file') + $none;
			}
			foreach ($cmd as $i => $arg) {
				if ($arg === self::STDIN_FILE_TOKEN) $cmd[$i] = $own_file;
			}
			$stdin = '';
		}
		try {
			$r = self::runCommand($cmd, $stdin, $timeout, $max_out, basename($argv[0]));
		} finally {
			if ($own_file !== null) @unlink($own_file);
		}
		return $r + array('fenced' => $in_fence, 'unavailable' => false);
	}

	/**
	 * The command line runTool() runs, decided from what is installed and
	 * nothing else, so every branch can be read (and tested) without a
	 * launcher of each age on the box.
	 *
	 * @param bool     $jail     the launcher is installed and the caller wants it
	 * @param bool     $allowlist the launcher is the allowlist fence
	 * @param string[] $features what jailFeatures() said
	 * @return array{mode:string, cmd:string[], own_file:bool, why:string}
	 *         mode: fence, old (the deny-list launcher), plain, unavailable, refused
	 */
	public static function toolCommand(array $argv, int $timeout, int $limit_bytes, array $reads, bool $stdin_as_file, bool $jail, bool $allowlist, array $features): array {
		$plan = array('mode' => 'plain', 'cmd' => array(), 'own_file' => false, 'why' => '');
		if ($stdin_as_file && count(array_keys(array_slice($argv, 1), self::STDIN_FILE_TOKEN, true)) < 1) {
			return array('mode' => 'refused', 'why' => 'no ' . self::STDIN_FILE_TOKEN . ' argument to put the input file at') + $plan;
		}
		if ($jail && $stdin_as_file && !($allowlist && in_array('stdin-file', $features, true))) {
			return array('mode' => 'unavailable',
				'why' => 'the installed joinery-jail launcher cannot hand a program a file; the next root step installs one that can') + $plan;
		}
		if ($jail && $allowlist) {
			$real = realpath($argv[0]);
			$grants = array('--read=' . ($real !== false ? $real : $argv[0]));
			// Real paths only: the launcher refuses a grant through a link.
			foreach ($reads as $read) {
				$real_read = realpath((string)$read);
				if ($real_read !== false) $grants[] = '--read=' . $real_read;
			}
			$plan['mode'] = 'fence';
			$plan['cmd'] = array_merge(array(
				self::JAIL_LAUNCHER,
				'--timeout=' . $timeout,
				'--rlimit-as=' . $limit_bytes,
				'--scratch=' . (int)self::JAIL_SCRATCH_BYTES,
			), $stdin_as_file ? array('--stdin-file=1') : array(), $grants, array('--'), $argv);
			return $plan;
		}
		if ($jail) {
			$plan['mode'] = 'old';
			$plan['cmd'] = array_merge(array(self::JAIL_LAUNCHER, '--timeout=' . $timeout, '--rlimit-as=' . $limit_bytes, '--'), $argv);
			return $plan;
		}
		$plan['own_file'] = $stdin_as_file;
		$plan['cmd'] = array_merge(array('timeout', '-k', '5', (string)$timeout, '/bin/sh', '-c',
			'ulimit -v ' . (int)floor($limit_bytes / 1024) . ' 2>/dev/null; exec "$0" "$@"'), $argv);
		return $plan;
	}

	/**
	 * Write $bytes to a new 0600 file of this user's own in the temporary
	 * directory and return its path, for a program run with no launcher to
	 * stage its input. First removes this user's files of the same prefix
	 * older than a run could still be using: what a killed worker left behind.
	 *
	 * @param string $extension letters and digits the name ends in after a dot, or none
	 */
	public static function toolInputFile(string $bytes, int $timeout, string $extension = ''): ?string {
		$dir = rtrim((string)sys_get_temp_dir(), '/');
		if ($dir === '' || !is_dir($dir) || !is_writable($dir)) return null;
		$extension = preg_match('/^[A-Za-z0-9]{1,8}$/', $extension) ? '.' . $extension : '';
		$uid = function_exists('posix_geteuid') ? posix_geteuid() : null;
		$cutoff = time() - ($timeout + 60);
		foreach ((array)@glob($dir . '/' . self::TOOL_INPUT_PREFIX . '*') as $old) {
			$st = @lstat($old);
			if ($st === false || ($st['mode'] & 0170000) !== 0100000) continue;
			if ($uid !== null && (int)$st['uid'] !== (int)$uid) continue;
			if ((int)$st['mtime'] < $cutoff) @unlink($old);
		}
		try {
			$path = $dir . '/' . self::TOOL_INPUT_PREFIX . bin2hex(random_bytes(12)) . $extension;
		} catch (Throwable $e) {
			return null;
		}
		// 'x': a new file or nothing; never a name somebody else put there.
		$old_mask = umask(0077);
		$fh = @fopen($path, 'xb');
		umask($old_mask);
		if ($fh === false) return null;
		$ok = strlen($bytes) === 0 || @fwrite($fh, $bytes) === strlen($bytes);
		fclose($fh);
		if (!$ok) {
			@unlink($path);
			return null;
		}
		return $path;
	}

	/** Start one command, pump $stdin through it, and read how it ended. */
	private static function runCommand(array $cmd, string &$stdin, int $timeout, int $max_out, string $name): array {
		$pipes = array();
		$proc = @proc_open($cmd, array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
		if (!is_resource($proc)) {
			return array('exit' => 127, 'stdout' => '', 'stderr' => 'could not start ' . $name, 'overflow' => false);
		}
		$out = self::pump($pipes, $stdin, $max_out);
		if ($out['overflow']) {
			@proc_terminate($proc, 9);
			proc_close($proc);
			return array('exit' => 126, 'stdout' => '', 'stderr' => 'answered more than ' . $max_out . ' bytes', 'overflow' => true);
		}
		// Read the end from the status, not proc_close(): a command killed by a
		// signal must not read as one that exited with that number.
		$deadline = microtime(true) + $timeout + 10;
		$status = proc_get_status($proc);
		while ($status['running'] && microtime(true) < $deadline) {
			usleep(5000);
			$status = proc_get_status($proc);
		}
		if ($status['running']) {
			proc_terminate($proc, 9);
			$exit = 124;
		} else {
			$exit = !empty($status['signaled']) ? 128 + (int)$status['termsig'] : (int)$status['exitcode'];
		}
		proc_close($proc);
		return array('exit' => $exit, 'stdout' => $out['stdout'], 'stderr' => $out['stderr'], 'overflow' => false);
	}

	/**
	 * Remove staged container files a killed child left behind. The sandbox
	 * unlinks its own staging as soon as the container is open, but a SIGKILL
	 * between stage() and that unlink skips every in-process cleanup — so the
	 * next child, at startup, sweeps anything older than a live child could
	 * still be holding. It runs in the child rather than the parent because
	 * /dev/shm is sticky: only the user that staged a file may unlink it, and
	 * under the jail that is the jail user. Decrypted sealed bytes must not
	 * outlive the extraction that staged them.
	 */
	public static function sweepStaleStaged(): void {
		// Under the fence the run's folder is the launcher's, removed by it;
		// /dev/shm itself is not even listable from here.
		if (self::runFolder() !== null) return;
		$stale = time() - (self::TIMEOUT_SECONDS + 10);
		foreach ((array)@glob('/dev/shm/joinery_doctext_*') as $f) {
			$mtime = @filemtime($f);
			if ($mtime !== false && $mtime < $stale) @unlink($f);
		}
	}

	/**
	 * Write $stdin (if any) while draining stdout/stderr, so neither side can
	 * fill a pipe and block the other. A $stdin over 64 KB is emptied once it is
	 * written: where the caller handed over its only copy
	 * (parseWithConsuming()), the input is out of memory before the answer has
	 * finished arriving. It is left whole when the child closed its end first,
	 * and when it is small enough to sit in the pipe unread, so a child that
	 * ended without reading can be run again with it (run()).
	 */
	private static function pump(array $pipes, ?string &$stdin, int $max_out = 0): array {
		stream_set_blocking($pipes[0], false);
		stream_set_blocking($pipes[1], false);
		stream_set_blocking($pipes[2], false);

		// Written from an advancing offset: rewriting a multi-MB buffer's tail
		// after every 64KB write would be quadratic in the input size.
		$to_write = ($stdin === null) ? '' : $stdin;
		$w_off = 0;
		$w_len = strlen($to_write);
		if ($stdin === null) {
			fclose($pipes[0]);
			$pipes[0] = null;
		}
		$held = $stdin !== null;
		$refused = false;

		$stdout = '';
		$stderr = '';
		$overflow = false;
		while (true) {
			$read = array();
			if (is_resource($pipes[1])) $read[] = $pipes[1];
			if (is_resource($pipes[2])) $read[] = $pipes[2];
			$write = (is_resource($pipes[0])) ? array($pipes[0]) : array();
			if (!count($read) && !count($write)) break;

			$except = null;
			$ready = @stream_select($read, $write, $except, 30);
			if ($ready === false) break;
			if ($ready === 0) break;   // the child is under `timeout`; it will die

			foreach ($write as $w) {
				$n = @fwrite($w, substr($to_write, $w_off, 65536));
				if ($n === false || $n === 0) {
					// The child closed stdin (it has all it needs, or it refused
					// the input). Not an error — stop writing and keep reading.
					fclose($pipes[0]);
					$pipes[0] = null;
					$refused = true;
					break;
				}
				$w_off += $n;
				if ($w_off >= $w_len) {
					fclose($pipes[0]);
					$pipes[0] = null;
				}
			}
			if ($held && !is_resource($pipes[0])) {
				// All written, or the child wants no more of it.
				$held = false;
				$to_write = '';
				// A pipe holds 64 KB: more than that all written was read from.
				if (!$refused && $w_len > 65536) $stdin = '';
			}
			foreach ($read as $r) {
				$chunk = fread($r, 65536);
				if ($chunk === '' || $chunk === false) {
					if (feof($r)) {
						if ($r === $pipes[1]) { fclose($pipes[1]); $pipes[1] = null; }
						else { fclose($pipes[2]); $pipes[2] = null; }
					}
					continue;
				}
				if ($r === $pipes[1]) $stdout .= $chunk; elseif (strlen($stderr) < 65536) $stderr .= $chunk;
			}
			// What comes back is collected in this process's memory, and a
			// fatal for memory cannot be caught. Past the ceiling the reading
			// stops here and the caller ends the child.
			if ($max_out > 0 && strlen($stdout) > $max_out) {
				$overflow = true;
				$stdout = '';
				break;
			}
		}

		foreach ($pipes as $p) { if (is_resource($p)) fclose($p); }
		return array('stdout' => $stdout, 'stderr' => $stderr, 'overflow' => $overflow);
	}

	/** Exit code + stdout -> the caller's result array. */
	private static function interpret(int $exit, string $stdout, string $stderr, string $label = ''): array {
		if ($exit === 124) {
			error_log('DocumentText: extraction timed out (' . $label . ')');
			return self::result(self::FAILED, null, '', 'timed out');
		}
		if ($exit === 137) {
			error_log('DocumentText: extraction OOM-killed (' . $label . ')');
			return self::result(self::FAILED, null, '', 'ran out of memory');
		}
		if ($exit === 125) {
			// The launcher itself refused: no jail user, a broken install.
			error_log('DocumentText: the parser jail launcher refused to run (' . $label . '): ' . trim($stderr));
			return self::result(self::FAILED, null, '', 'parser jail launcher refused: ' . trim($stderr));
		}

		// Stdout is `category=<cat>` + blank line + text. The header is written
		// by the sandbox because the parent no longer detects the type itself.
		$category = null;
		$text = $stdout;
		if (strpos($stdout, 'category=') === 0) {
			$brk = strpos($stdout, "\n\n");
			if ($brk !== false) {
				$category = trim(substr($stdout, 9, $brk - 9));
				$text = substr($stdout, $brk + 2);
			}
		}
		if ($category === '') $category = null;

		$detail = trim($stderr);
		if ($detail === '') $detail = null;
		if ($detail !== null && strlen($detail) > 300) $detail = substr($detail, 0, 300);

		if ($exit === 5) return self::result(self::SECURED, $category, '', $detail);
		if ($exit === 4) return self::result(self::SKIPPED, $category, '', $detail);
		if ($exit !== 0) return self::result(self::FAILED, $category, '', $detail);

		$text = trim($text);
		if ($text === '') return self::result(self::EMPTY, $category, '', $detail);
		return self::result(self::OK, $category, $text, null);
	}

	private static function result(string $status, ?string $category, string $text, ?string $detail): array {
		return array('status' => $status, 'category' => $category, 'text' => $text, 'detail' => $detail);
	}

	/** Absolute CLI php path (matches ChatWorkerSpawner's resolution). */
	private static function phpBinary(): string {
		foreach (array(PHP_BINDIR . '/php', '/usr/bin/php', '/usr/local/bin/php') as $c) {
			if (@is_executable($c)) return $c;
		}
		return 'php';
	}

	// =====================================================================
	// SANDBOX SIDE — everything below runs only inside the extraction
	// subprocess (utils/extract_document_text.php). Never call it from a
	// web request: these methods open attacker-supplied bytes.
	// =====================================================================

	/**
	 * Detect, route and parse. $mimeHint is advisory only — consulted when
	 * finfo cannot tell (a .csv and a .txt are the same bytes), never trusted
	 * over what the bytes say.
	 *
	 * @return array{status:string, category:?string, text:string, detail:?string}
	 * @throws DocumentTextException on a parse the caller must report as failed.
	 */
	public static function sandboxExtract(string $bytes, string $mimeHint, int $maxChars): array {
		// The comment above is a promise; this makes it a fact. A web request
		// reaching this line would parse hostile bytes with no timeout, no
		// memory ceiling, and an uncatchable fatal on the table.
		if (PHP_SAPI !== 'cli') {
			throw new DocumentTextException('sandboxExtract runs only in the extraction subprocess');
		}
		$detected = self::sniff($bytes);
		$mimeHint = self::normalizeMime($mimeHint);

		// A zip container's real identity is its members, not its magic bytes:
		// docx, xlsx, pptx, odt and epub can all sniff as application/zip.
		$staged = null;
		if (self::isZipContainer($detected)) {
			$staged = self::stage($bytes);
			$detected = self::refineContainerMime($staged, $detected);
		}

		$category = self::categoryForMime($detected);
		if ($category === null) {
			// finfo says octet-stream on plenty of perfectly readable files.
			// Fall back to what the caller claimed only when detection gave up.
			$category = self::categoryForMime($mimeHint);
			if ($category !== null) $detected = $mimeHint;
		}
		if ($category === null) {
			if ($staged !== null) self::unstage($staged);
			throw new DocumentTextException('unsupported type: ' . $detected, self::SKIPPED);
		}

		try {
			$text = self::parse($category, $detected, $bytes, $staged, $mimeHint);
		} catch (DocumentTextException $e) {
			// Carry what the file turned out to be through the failure, so the
			// caller can say "this PDF is encrypted" rather than "unreadable".
			if ($e->category === null) $e->category = $category;
			throw $e;
		} finally {
			if ($staged !== null) self::unstage($staged);
		}

		return self::result(self::OK, $category, self::finish($text, $maxChars), null);
	}

	/** Route one category to its parser. */
	private static function parse(string $category, string $mime, string $bytes,
			?string $staged, string $hint): string {
		switch ($category) {
			case 'pdf':     return self::pdfText($bytes);
			case 'html':    return self::htmlText(self::toUtf8($bytes));
			case 'xml':     return self::xmlText(self::toUtf8($bytes), array(), true);
			case 'rtf':     return self::rtfText($bytes);
			case 'eml':     return self::emlText($bytes);
			case 'ics':     return self::icsText(self::toUtf8($bytes));
			case 'docx':    return self::docxText(self::requireStaged($staged));
			case 'xlsx':    return self::xlsxText(self::requireStaged($staged));
			case 'pptx':    return self::pptxText(self::requireStaged($staged));
			case 'odf':     return self::odfText(self::requireStaged($staged));
			case 'doc':     return self::docText($bytes);
			case 'epub':    return self::epubText(self::requireStaged($staged));
			case 'archive': return self::archiveText(self::requireStaged($staged));
			case 'text':
			default:        return self::toUtf8($bytes);
		}
	}

	private static function requireStaged(?string $staged): string {
		if ($staged === null || !is_file($staged)) {
			throw new DocumentTextException('container could not be staged for reading');
		}
		return $staged;
	}

	/** What the BYTES are, per libmagic. The authoritative type. */
	public static function sniff(string $bytes): string {
		if (!function_exists('finfo_open')) return '';
		$fi = @finfo_open(FILEINFO_MIME_TYPE);
		if ($fi === false) return '';
		$mime = @finfo_buffer($fi, $bytes);
		return self::normalizeMime($mime === false ? '' : $mime);
	}

	private static function isZipContainer(string $mime): bool {
		return $mime === 'application/zip'
			|| $mime === 'application/x-zip-compressed'
			|| $mime === 'application/epub+zip'
			|| strpos($mime, 'opendocument') !== false
			|| strpos($mime, 'openxmlformats') !== false;
	}

	/**
	 * Resolve a zip container to the format it actually is by looking at which
	 * members it holds. Takes a PATH because ZipArchive can only open a file.
	 */
	public static function refineContainerMime(string $path, string $mime): string {
		$zip = new ZipArchive();
		if ($zip->open($path) !== true) return $mime;
		try {
			$has = function ($name) use ($zip) { return $zip->locateName($name) !== false; };
			if ($has('word/document.xml')) {
				return 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
			}
			if ($has('xl/workbook.xml') || $has('xl/worksheets/sheet1.xml')) {
				return 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
			}
			if ($has('ppt/presentation.xml') || $has('ppt/slides/slide1.xml')) {
				return 'application/vnd.openxmlformats-officedocument.presentationml.presentation';
			}
			$declared = $zip->getFromName('mimetype');
			if (is_string($declared) && $declared !== '') {
				$declared = self::normalizeMime($declared);
				if (isset(self::CATEGORY[$declared])) return $declared;
			}
			if ($has('content.xml')) return 'application/vnd.oasis.opendocument.text';
			if ($has('META-INF/container.xml')) return 'application/epub+zip';
			return 'application/zip';
		} finally {
			$zip->close();
		}
	}

	/**
	 * Write container bytes somewhere ZipArchive can open them. openZip()
	 * unlinks the path the moment the parser has it open — the handle keeps
	 * working — so a timeout/OOM kill mid-parse (the phase where kills happen)
	 * leaves nothing behind; the parent's sweepStaleStaged() catches a kill in
	 * the brief window before that.
	 *
	 * /dev/shm is memory-backed tmpfs: its contents live in RAM and can reach
	 * persistent storage only if the host swaps, which is the same exposure the
	 * plaintext already has sitting in this process's own memory. Falling back
	 * to the system temp dir would put sealed content on disk, so a missing or
	 * unwritable /dev/shm is a refusal, not a downgrade.
	 */
	public static function stage(string $bytes): string {
		$dir = self::runFolder() ?? '/dev/shm';
		if (!is_dir($dir) || !is_writable($dir)) {
			throw new DocumentTextException('no memory-backed temp available for container staging');
		}
		$path = $dir . '/joinery_doctext_' . getmypid() . '_' . bin2hex(random_bytes(6));
		if (@file_put_contents($path, $bytes) === false) {
			throw new DocumentTextException('could not stage container bytes');
		}
		@chmod($path, 0600);
		return $path;
	}

	/**
	 * A staged file is open in the parser: outside the fence its name goes
	 * now, and the open handle keeps reading; inside, it stays until
	 * unstage() (the run has no unlink).
	 */
	public static function stagedIsOpen(string $path): void {
		if (self::runFolder() === null) @unlink($path);
	}

	/**
	 * Done with a staged container: unlinked outside the fence, emptied inside
	 * it (the run has no unlink; truncation is granted, and the launcher
	 * removes the emptied file with its folder).
	 */
	public static function unstage(string $path): void {
		if (self::runFolder() === null) {
			@unlink($path);
			return;
		}
		// An open with O_TRUNC, not ftruncate(2): the fence's call list has
		// no ftruncate, and the open's truncation is Landlock's to grant.
		$h = @fopen($path, 'w');
		if ($h !== false) fclose($h);
	}

	/**
	 * The fenced run's own staging folder, which the launcher hands over as
	 * TMPDIR, or null outside the fence.
	 */
	private static function runFolder(): ?string {
		$t = getenv('TMPDIR');
		return (is_string($t) && strpos($t, self::JAIL_RUN_FOLDER_PREFIX) === 0 && strpos($t, '/', strlen('/dev/shm/')) === false) ? $t : null;
	}

	// ---- parsers: PDF ------------------------------------------------------

	private static function pdfText(string $bytes): string {
		require_once(PathHelper::getComposerAutoloadPath());
		try {
			$parser = new \Smalot\PdfParser\Parser();
			$pdf = $parser->parseContent($bytes);
			return (string)$pdf->getText();
		} catch (Throwable $e) {
			$msg = $e->getMessage();
			if (stripos($msg, 'secured') !== false || stripos($msg, 'encrypt') !== false) {
				throw new DocumentTextException('secured pdf', self::SECURED);
			}
			throw new DocumentTextException('pdf: ' . $msg);
		}
	}

	// ---- parsers: the one XML door ----------------------------------------

	/**
	 * XML -> visible text. EVERY xml-touching branch comes through here.
	 *
	 * The flags are the whole story. LIBXML_NONET is passed affirmatively.
	 * LIBXML_NOENT is never passed — with it, an entity declaring
	 * SYSTEM "file:///etc/passwd" puts that file's contents straight into the
	 * output; without it the same document is inert. LIBXML_DTDLOAD (fetches an
	 * external DTD) and LIBXML_PARSEHUGE (disables libxml's own
	 * entity-expansion limit, the billion-laughs guard) are never passed
	 * either. A branch that calls loadXML() itself is a defect, and
	 * tests/unit/document_text_test.php fails on one.
	 *
	 * $breakAfter names tags whose close should become a line break, so
	 * paragraphs and rows do not run together in the flattened text. For a
	 * format with no known paragraph tag (arbitrary XML, SVG), $splitNodes puts
	 * each text node on its own line instead — otherwise every value in the
	 * document arrives as one unreadable run.
	 */
	private static function xmlText(string $xml, array $breakAfter = array(),
			bool $splitNodes = false): string {
		foreach ($breakAfter as $tag) {
			$xml = str_replace('</' . $tag . '>', '</' . $tag . ">\n", $xml);
		}
		// The hardened parse lives in xmlDoc() and ONLY there — a second copy of
		// the flag set is a second place a future hardening can miss.
		$doc = self::xmlDoc($xml);
		if ($doc === null) return '';
		if (!$splitNodes) return (string)$doc->textContent;

		$lines = array();
		$xp = new DOMXPath($doc);
		foreach ($xp->query('//text()') as $node) {
			$value = trim((string)$node->nodeValue);
			if ($value !== '') $lines[] = $value;
		}
		return implode("\n", $lines);
	}

	/**
	 * HTML -> visible text. Block-level elements become line boundaries first:
	 * textContent alone runs a heading straight into the paragraph after it
	 * ("Chapter OneIt was a dark and stormy night."). script/style/head/noscript
	 * are removed rather than strip_tags()'d, which would keep CSS and JS
	 * bodies as noise.
	 */
	private static function htmlText(string $html): string {
		$prev = libxml_use_internal_errors(true);
		$doc = new DOMDocument();
		$ok = $doc->loadHTML('<?xml encoding="UTF-8">' . $html,
			LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
		libxml_clear_errors();
		libxml_use_internal_errors($prev);
		if (!$ok) return '';

		foreach (array('script', 'style', 'head', 'noscript', 'template') as $tag) {
			$nodes = $doc->getElementsByTagName($tag);
			// Back-to-front: the live NodeList shrinks as we detach.
			for ($i = $nodes->length - 1; $i >= 0; $i--) {
				$n = $nodes->item($i);
				if ($n && $n->parentNode) $n->parentNode->removeChild($n);
			}
		}

		$blocks = array('p', 'div', 'br', 'tr', 'li', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
			'section', 'article', 'header', 'footer', 'blockquote', 'pre', 'table',
			'ul', 'ol', 'dt', 'dd', 'hr');
		$xp = new DOMXPath($doc);
		foreach ($xp->query('//' . implode('|//', $blocks)) as $node) {
			if (!$node->parentNode) continue;
			$node->parentNode->insertBefore($doc->createTextNode("\n"), $node->nextSibling);
			$node->parentNode->insertBefore($doc->createTextNode("\n"), $node);
		}
		// Cells get a tab so columns stay legible.
		foreach ($xp->query('//td|//th') as $node) {
			if (!$node->parentNode) continue;
			$node->parentNode->insertBefore($doc->createTextNode("\t"), $node->nextSibling);
		}

		$body = $doc->getElementsByTagName('body')->item(0);
		$text = $body ? $body->textContent : $doc->textContent;
		return (string)preg_replace('/[ \t]+\n/', "\n", $text);
	}

	// ---- parsers: OOXML / ODF / EPUB / archive ------------------------------

	private static function docxText(string $path): string {
		list($zip, $names) = self::openZip($path);
		try {
			$parts = self::zipMembers($zip, $names,
				'#^word/(document|header\d*|footer\d*|footnotes|endnotes)\.xml$#');
			if (!count($parts)) throw new DocumentTextException('docx: no word/document.xml');
			$out = array();
			foreach ($parts as $xml) {
				$out[] = self::xmlText($xml, array('w:p', 'w:tr'));
			}
			return implode("\n", $out);
		} finally {
			$zip->close();
		}
	}

	private static function xlsxText(string $path): string {
		list($zip, $names) = self::openZip($path);
		try {
			// A cell's text is an INDEX into sharedStrings.xml, not the text
			// itself. Skip this and a spreadsheet reads as a column of numbers.
			$shared = array();
			$ss = $zip->getFromName('xl/sharedStrings.xml');
			if (is_string($ss) && $ss !== '') {
				$doc = self::xmlDoc($ss);
				if ($doc !== null) {
					foreach ($doc->getElementsByTagName('si') as $si) {
						$shared[] = $si->textContent;
					}
				}
			}
			$titles = self::xlsxSheetNames($zip);
			$sheets = self::zipMembers($zip, $names, '#^xl/worksheets/sheet\d+\.xml$#', self::ZIP_MAX_SHEETS);
			if (!count($sheets)) throw new DocumentTextException('xlsx: no worksheets');

			$out = array();
			$n = 0;
			foreach ($sheets as $name => $xml) {
				$doc = self::xmlDoc($xml);
				if ($doc === null) { $n++; continue; }
				$out[] = '[' . ($titles[$n] ?? basename($name, '.xml')) . ']';
				$n++;
				foreach ($doc->getElementsByTagName('row') as $row) {
					$cells = array();
					foreach ($row->getElementsByTagName('c') as $c) {
						$t = $c->getAttribute('t');
						$vNode = $c->getElementsByTagName('v')->item(0);
						$v = $vNode ? $vNode->textContent : '';
						if ($t === 's') {
							$v = $shared[(int)$v] ?? '';
						} elseif ($t === 'inlineStr') {
							$v = $c->textContent;
						}
						$cells[] = $v;
					}
					if (trim(implode('', $cells)) !== '') $out[] = implode("\t", $cells);
				}
			}
			return implode("\n", $out);
		} finally {
			$zip->close();
		}
	}

	/** Sheet names in workbook order, so a tab is labelled what the user called it. */
	private static function xlsxSheetNames(ZipArchive $zip): array {
		$wb = $zip->getFromName('xl/workbook.xml');
		if (!is_string($wb) || $wb === '') return array();
		$doc = self::xmlDoc($wb);
		if ($doc === null) return array();
		$names = array();
		foreach ($doc->getElementsByTagName('sheet') as $sheet) {
			$names[] = $sheet->getAttribute('name');
		}
		return $names;
	}

	private static function pptxText(string $path): string {
		list($zip, $names) = self::openZip($path);
		try {
			$slides = self::zipMembers($zip, $names, '#^ppt/slides/slide\d+\.xml$#');
			$notes  = self::zipMembers($zip, $names, '#^ppt/notesSlides/notesSlide\d+\.xml$#');
			if (!count($slides)) throw new DocumentTextException('pptx: no slides');
			$out = array();
			$i = 1;
			foreach ($slides as $name => $xml) {
				$out[] = '[Slide ' . $i . ']';
				$out[] = self::xmlText($xml, array('a:p'));
				$noteName = 'ppt/notesSlides/notesSlide' . $i . '.xml';
				if (isset($notes[$noteName])) {
					$note = trim(self::xmlText($notes[$noteName], array('a:p')));
					// A notes part echoes the slide number as its own text run;
					// a note that is only that is not a note.
					if ($note !== '' && $note !== (string)$i) {
						$out[] = '[Speaker notes]';
						$out[] = $note;
					}
				}
				$i++;
			}
			return implode("\n", $out);
		} finally {
			$zip->close();
		}
	}

	private static function odfText(string $path): string {
		list($zip, $names) = self::openZip($path);
		try {
			$content = $zip->getFromName('content.xml');
			if (!is_string($content) || $content === '') {
				throw new DocumentTextException('odf: no content.xml');
			}
			return self::xmlText($content,
				array('text:p', 'text:h', 'table:table-row', 'table:table-cell'));
		} finally {
			$zip->close();
		}
	}

	private static function epubText(string $path): string {
		list($zip, $names) = self::openZip($path);
		try {
			$chapters = self::zipMembers($zip, $names, '#\.(xhtml|html|htm)$#i');
			if (!count($chapters)) throw new DocumentTextException('epub: no chapters');
			$out = array();
			foreach ($chapters as $html) {
				$t = trim(self::htmlText(self::toUtf8($html)));
				if ($t !== '') $out[] = $t;
			}
			return implode("\n\n", $out);
		} finally {
			$zip->close();
		}
	}

	/**
	 * An archive gets a MANIFEST, not text: entry names, sizes and dates.
	 * Nothing inside is decompressed or parsed — "what is in this zip" is a real
	 * question, answerable without opening anything.
	 */
	private static function archiveText(string $path): string {
		list($zip, $names) = self::openZip($path);
		try {
			$total = $zip->numFiles;
			$out = array($total . ($total === 1 ? ' item' : ' items') . ' in this archive:');
			$listed = 0;
			for ($i = 0; $i < $total; $i++) {
				$s = $zip->statIndex($i);
				if ($s === false) continue;
				if ($listed >= self::ARCHIVE_MAX_LISTED) {
					$out[] = '… and ' . ($total - $listed) . ' more.';
					break;
				}
				$out[] = "\t" . $s['name'] . "\t" . self::humanBytes((int)$s['size'])
					. "\t" . gmdate('Y-m-d', (int)$s['mtime']);
				$listed++;
			}
			return implode("\n", $out);
		} finally {
			$zip->close();
		}
	}

	// ---- parsers: RTF ------------------------------------------------------

	/**
	 * RTF -> body text, via a brace-depth state machine.
	 *
	 * Not a regex. RTF destination groups NEST, and a regex pass leaves the font
	 * table, the colour table and \info behind — which means the document's
	 * title and author land in the preview even though neither is body text.
	 * Tracking the depth at which a skipped destination opened is the only way
	 * to know where it ends.
	 */
	private static function rtfText(string $rtf): string {
		static $skip = array('fonttbl', 'colortbl', 'stylesheet', 'info', 'pict', 'object',
			'themedata', 'datastore', 'latentstyles', 'listtable', 'rsidtbl', 'generator',
			'filetbl', 'xmlnstbl', 'revtbl', 'upr', 'panose', 'falt', 'objdata', 'nonshppict');

		$out = '';
		$len = strlen($rtf);
		$depth = 0;
		$skipDepth = null;   // brace depth at which the skipped group opened
		$ucSkip = 1;         // \ucN: characters following a \u to discard
		$i = 0;

		while ($i < $len) {
			$c = $rtf[$i];
			if ($c === '{') { $depth++; $i++; continue; }
			if ($c === '}') {
				if ($skipDepth !== null && $depth === $skipDepth) $skipDepth = null;
				$depth--; $i++; continue;
			}
			if ($c === '\\') {
				// Control symbol (a non-letter follows the backslash).
				if ($i + 1 < $len && !ctype_alpha($rtf[$i + 1])) {
					$sym = $rtf[$i + 1];
					if ($sym === "'" && $i + 3 < $len) {          // \'hh hex byte
						if ($skipDepth === null) {
							$out .= self::cp1252(chr(hexdec(substr($rtf, $i + 2, 2))));
						}
						$i += 4; continue;
					}
					if ($sym === '*') {                           // ignorable destination
						if ($skipDepth === null) $skipDepth = $depth;
						$i += 2; continue;
					}
					if ($sym === '\\' || $sym === '{' || $sym === '}') {
						if ($skipDepth === null) $out .= $sym;
						$i += 2; continue;
					}
					if ($sym === '~') { if ($skipDepth === null) $out .= ' '; $i += 2; continue; }
					if ($sym === "\n" || $sym === "\r") { if ($skipDepth === null) $out .= "\n"; $i += 2; continue; }
					$i += 2; continue;
				}
				// \word[-][digits][delimiter space]
				$j = $i + 1;
				while ($j < $len && ctype_alpha($rtf[$j])) $j++;
				$word = substr($rtf, $i + 1, $j - $i - 1);
				$num = '';
				if ($j < $len && ($rtf[$j] === '-' || ctype_digit($rtf[$j]))) {
					$k = $j;
					if ($rtf[$k] === '-') $k++;
					while ($k < $len && ctype_digit($rtf[$k])) $k++;
					$num = substr($rtf, $j, $k - $j);
					$j = $k;
				}
				if ($j < $len && $rtf[$j] === ' ') $j++;   // the delimiter space is not text

				// Only start a skip when not already inside one: a \pict nested in
				// the font table must not shrink the skip to its own depth, or the
				// rest of the font table leaks into the output as body text.
				if (in_array($word, $skip, true)) {
					if ($skipDepth === null) $skipDepth = $depth;
					$i = $j; continue;
				}
				if ($skipDepth === null) {
					if ($word === 'par' || $word === 'line' || $word === 'sect' || $word === 'page') {
						$out .= "\n";
					} elseif ($word === 'cell' || $word === 'tab') {
						$out .= "\t";
					} elseif ($word === 'row') {
						$out .= "\n";
					} elseif ($word === 'uc') {
						$ucSkip = max(0, (int)$num);
					} elseif ($word === 'u') {
						$cp = (int)$num;
						if ($cp < 0) $cp += 65536;
						$ch = function_exists('mb_chr') ? mb_chr($cp, 'UTF-8') : false;
						$out .= ($ch === false || $ch === null) ? '' : $ch;
						// Discard the ucSkip replacement characters that follow.
						// A fallback may be a literal character OR a \'hh hex
						// escape (what Word emits); each \'hh is ONE fallback
						// character and is consumed as a unit — treating it as a
						// stopper would render every \u character twice.
						$skipped = 0;
						while ($skipped < $ucSkip && $j < $len) {
							if ($rtf[$j] === '\\' && $j + 3 < $len && $rtf[$j + 1] === "'") {
								$j += 4; $skipped++; continue;
							}
							if ($rtf[$j] === '\\' || $rtf[$j] === '{' || $rtf[$j] === '}') break;
							$j++; $skipped++;
						}
					}
				}
				$i = $j; continue;
			}
			if ($skipDepth === null && $c !== "\r" && $c !== "\n") $out .= $c;
			$i++;
		}
		return $out;
	}

	// ---- parsers: forwarded mail and calendar invites ------------------------

	/**
	 * A forwarded .eml: the headers a reader cares about, then the text body.
	 * Parsed with the same Horde MIME parser the mailbox itself uses, so a
	 * forwarded message reads the way it would if it had arrived directly.
	 */
	private static function emlText(string $bytes): string {
		require_once(PathHelper::getComposerAutoloadPath());
		try {
			$split = preg_split("/\r?\n\r?\n/", $bytes, 2);
			$headerText = $split[0] ?? '';
			$out = array();
			$headers = Horde_Mime_Headers::parseHeaders($headerText);
			foreach (array('From', 'To', 'Cc', 'Date', 'Subject') as $name) {
				$value = self::emlHeader($headers, $name);
				if ($value !== '') $out[] = $name . ': ' . $value;
			}
			if (count($out)) $out[] = '';

			$message = MimeParse::parseMessage($bytes);
			$body = '';
			foreach ($message->contentTypeMap() as $section => $type) {
				$type = self::normalizeMime($type);
				if ($type !== 'text/plain' && $type !== 'text/html') continue;
				$part = $message->getPart($section);
				if ($part === null) continue;
				$disposition = strtolower((string)$part->getDisposition());
				if ($disposition === 'attachment') continue;
				$content = (string)$part->getContents();
				if (trim($content) === '') continue;
				$content = self::toUtf8($content, (string)$part->getCharset());
				$body = ($type === 'text/html') ? self::htmlText($content) : $content;
				if (trim($body) !== '') break;
			}
			$out[] = $body;
			return implode("\n", $out);
		} catch (DocumentTextException $e) {
			throw $e;
		} catch (Throwable $e) {
			throw new DocumentTextException('eml: ' . $e->getMessage());
		}
	}

	/** One header value as a plain decoded string, or ''. */
	private static function emlHeader($headers, string $name): string {
		if (!$headers) return '';
		try {
			$element = $headers->getHeader($name);
			if ($element === null) return '';
			$value = $element->value;
			if (is_array($value)) $value = count($value) ? implode(', ', $value) : '';
			$value = (string)$value;
			if ($value !== '' && class_exists('Horde_Mime')) {
				$value = (string)Horde_Mime::decode($value);
			}
			return self::toUtf8(trim($value));
		} catch (Throwable $e) {
			return '';
		}
	}

	/**
	 * A calendar invite as the readable summary of its events — what, when,
	 * where, who — rather than raw iCalendar property lines. Reuses the
	 * platform's own .ics reader so a preview and an import agree on what the
	 * file says.
	 */
	private static function icsText(string $ics): string {
		$parsed = IcsImporter::parse($ics);
		$events = $parsed['events'] ?? array();
		if (!count($events)) {
			$name = $parsed['calendar']['X-WR-CALNAME'] ?? '';
			return trim('Calendar file with no events.' . ($name !== '' ? "\nCalendar: " . $name : ''));
		}

		$out = array();
		$labels = array('SUMMARY' => 'Event', 'DTSTART' => 'Starts', 'DTEND' => 'Ends',
			'LOCATION' => 'Location', 'ORGANIZER' => 'Organizer', 'STATUS' => 'Status',
			'RRULE' => 'Repeats', 'DESCRIPTION' => 'Description');
		foreach ($events as $event) {
			$props = $event['props'] ?? array();
			foreach ($labels as $key => $label) {
				if (!isset($props[$key])) continue;
				$value = trim((string)$props[$key]['value']);
				if ($value === '') continue;
				if ($key === 'ORGANIZER') $value = preg_replace('/^mailto:/i', '', $value);
				$out[] = $label . ': ' . $value;
			}
			// ATTENDEE repeats per person, so the parser hands them over as a
			// list — a props slot would keep only the last name on the invite.
			foreach (($event['attendees'] ?? array()) as $attendee) {
				$out[] = 'Attendee: ' . preg_replace('/^mailto:/i', '', trim((string)$attendee['value']));
			}
			$out[] = '';
		}
		if (!empty($parsed['truncated'])) {
			$out[] = 'This calendar file ends mid-event; the last entry is incomplete.';
		}
		return implode("\n", $out);
	}

	// ---- parsers: Word 97-2003 (.doc) ---------------------------------------
	//
	// A .doc is a compound file (a small FAT file system inside one file). Its
	// text is in the WordDocument stream, placed by the piece table (the Clx)
	// in the 0Table or 1Table stream; each piece is cp1252 bytes or UTF-16
	// code units. Pure byte arithmetic, no extension. The browser's reader
	// (assets/js/document-text.js) follows this function for function, and
	// tests/unit/document_text_browser.mjs holds the two to the same text.

	/** windows-1252 bytes 0x80-0x9F as the WHATWG index maps them (a browser's table). */
	const CP1252_HIGH = array(0x20AC, 0x0081, 0x201A, 0x0192, 0x201E, 0x2026, 0x2020, 0x2021,
		0x02C6, 0x2030, 0x0160, 0x2039, 0x0152, 0x008D, 0x017D, 0x008F, 0x0090, 0x2018, 0x2019,
		0x201C, 0x201D, 0x2022, 0x2013, 0x2014, 0x02DC, 0x2122, 0x0161, 0x203A, 0x0153, 0x009D,
		0x017E, 0x0178);

	private static function cfbU16(string $b, int $o): int {
		if ($o < 0 || $o + 2 > strlen($b)) throw new DocumentTextException('compound file: read past the end');
		return unpack('v', $b, $o)[1];
	}

	private static function cfbU32(string $b, int $o): int {
		if ($o < 0 || $o + 4 > strlen($b)) throw new DocumentTextException('compound file: read past the end');
		return unpack('V', $b, $o)[1];
	}

	/**
	 * The root storage's streams of a compound file, by lowercased name:
	 * [name => [start, size]], plus the sector geometry. Nothing is read
	 * beyond the file; every chain is bounded by the sector count and stops
	 * on a revisit.
	 */
	private static function cfbOpen(string $b): array {
		$len = strlen($b);
		if ($len < 512 || substr($b, 0, 8) !== "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1") {
			throw new DocumentTextException('not a compound file');
		}
		$shift = self::cfbU16($b, 0x1E);
		if ($shift !== 9 && $shift !== 12) throw new DocumentTextException('compound file: bad sector size');
		if (self::cfbU16($b, 0x20) !== 6) throw new DocumentTextException('compound file: bad mini sector size');
		$ss = 1 << $shift;
		$nsec = intdiv(max(0, $len - $ss) + $ss - 1, $ss);
		$cfb = array('b' => $b, 'ss' => $ss, 'nsec' => $nsec, 'fat' => array(), 'minifat' => array(),
			'mini' => null, 'cutoff' => self::cfbU32($b, 0x38));

		// The FAT's own sectors: 109 in the header, the rest in the DIFAT chain.
		$numFat = min(self::cfbU32($b, 0x2C), $nsec);
		$fat = array();
		for ($i = 0; $i < 109 && count($fat) < $numFat; $i++) {
			$fat[] = self::cfbU32($b, 0x4C + 4 * $i);
		}
		$next = self::cfbU32($b, 0x44);
		$seen = array();
		$per = intdiv($ss, 4) - 1;
		while (count($fat) < $numFat && $next < $nsec && !isset($seen[$next])) {
			$seen[$next] = true;
			$base = ($next + 1) * $ss;
			for ($i = 0; $i < $per && count($fat) < $numFat; $i++) {
				$fat[] = self::cfbU32($b, $base + 4 * $i);
			}
			$next = self::cfbU32($b, $base + 4 * $per);
		}
		$cfb['fat'] = $fat;

		$dir = self::cfbRead($cfb, self::cfbU32($b, 0x30), PHP_INT_MAX, false);
		$cfb['minifat'] = self::cfbChain($cfb, self::cfbU32($b, 0x3C), false);
		$count = intdiv(strlen($dir), 128);
		$entry = function ($i) use ($dir, $count) {
			if ($i < 0 || $i >= $count) return null;
			$o = $i * 128;
			$nameLen = min(64, self::cfbU16($dir, $o + 0x40));
			$name = $nameLen >= 2 ? (string)@mb_convert_encoding(substr($dir, $o, $nameLen - 2), 'UTF-8', 'UTF-16LE') : '';
			return array('name' => strtolower($name), 'type' => ord($dir[$o + 0x42]),
				'left' => self::cfbU32($dir, $o + 0x44), 'right' => self::cfbU32($dir, $o + 0x48),
				'child' => self::cfbU32($dir, $o + 0x4C), 'start' => self::cfbU32($dir, $o + 0x74),
				'size' => self::cfbU32($dir, $o + 0x78));
		};
		$root = $entry(0);
		if ($root === null || $root['type'] !== 5) throw new DocumentTextException('compound file: no root');
		$cfb['root'] = array($root['start'], $root['size']);

		// The root's children: the tree under its child pointer, walked
		// without recursion. An embedded object's streams sit deeper and are
		// not among them.
		$streams = array();
		$stack = array($root['child']);
		$visited = array();
		while ($stack) {
			$i = array_pop($stack);
			if ($i >= $count || isset($visited[$i])) continue;
			$visited[$i] = true;
			$e = $entry($i);
			if ($e === null) continue;
			if (($e['type'] === 2 || $e['type'] === 1) && !isset($streams[$e['name']])) {
				$streams[$e['name']] = array($e['type'], $e['start'], $e['size']);
			}
			$stack[] = $e['left'];
			$stack[] = $e['right'];
		}
		$cfb['streams'] = $streams;
		return $cfb;
	}

	/** A sector chain from the FAT (or the mini FAT), bounded and loop-free. */
	private static function cfbChain(array $cfb, int $start, bool $mini): array {
		$out = array();
		$seen = array();
		$per = intdiv($cfb['ss'], 4);
		$limit = $mini ? count($cfb['minifat']) * $per : $cfb['nsec'];
		$s = $start;
		while ($s >= 0 && $s < $limit && !isset($seen[$s])) {
			$seen[$s] = true;
			$out[] = $s;
			$table = $mini ? $cfb['minifat'] : $cfb['fat'];
			$fs = intdiv($s, $per);
			if (!isset($table[$fs]) || $table[$fs] >= $cfb['nsec']) break;
			$s = self::cfbU32($cfb['b'], ($table[$fs] + 1) * $cfb['ss'] + 4 * ($s % $per));
		}
		return $out;
	}

	/** A stream's bytes, cut to $size. */
	private static function cfbRead(array $cfb, int $start, int $size, bool $mini): string {
		$parts = array();
		$have = 0;
		if ($mini) {
			$ms = $cfb['mini'];
			foreach (self::cfbChain($cfb, $start, true) as $s) {
				if ($have >= $size) break;
				$parts[] = substr($ms, $s * 64, 64);
				$have += 64;
			}
		} else {
			foreach (self::cfbChain($cfb, $start, false) as $s) {
				if ($have >= $size) break;
				$parts[] = substr($cfb['b'], ($s + 1) * $cfb['ss'], $cfb['ss']);
				$have += $cfb['ss'];
			}
		}
		$data = implode('', $parts);
		return $size === PHP_INT_MAX ? $data : substr($data, 0, $size);
	}

	/** A root stream by name, or null. Small streams live in the mini stream. */
	private static function cfbStream(array &$cfb, string $name): ?string {
		$e = $cfb['streams'][strtolower($name)] ?? null;
		if ($e === null || $e[0] !== 2) return null;
		if ($e[2] < $cfb['cutoff']) {
			if ($cfb['mini'] === null) {
				$cfb['mini'] = self::cfbRead($cfb, $cfb['root'][0], $cfb['root'][1], false);
			}
			return self::cfbRead($cfb, $e[1], $e[2], true);
		}
		return self::cfbRead($cfb, $e[1], $e[2], false);
	}

	private static function docText(string $bytes): string {
		$cfb = self::cfbOpen($bytes);
		if (isset($cfb['streams']['encryptedpackage']) || isset($cfb['streams']['encryptioninfo'])) {
			throw new DocumentTextException('encrypted document', self::SECURED);
		}
		$wd = self::cfbStream($cfb, 'WordDocument');
		if ($wd === null) throw new DocumentTextException('doc: no WordDocument stream');
		$ident = self::cfbU16($wd, 0);
		if ($ident === 0xA5DC) throw new DocumentTextException('doc: a Word 95 or older file');
		if ($ident !== 0xA5EC) throw new DocumentTextException('doc: not a Word document');
		if (self::cfbU16($wd, 2) < 0x00C0) throw new DocumentTextException('doc: a Word 95 or older file');
		$flags = self::cfbU16($wd, 0x0A);
		if ($flags & 0x0100 || $flags & 0x8000) throw new DocumentTextException('doc: encrypted', self::SECURED);
		$table = self::cfbStream($cfb, ($flags & 0x0200) ? '1Table' : '0Table');
		if ($table === null) throw new DocumentTextException('doc: no table stream');

		// FibRgLw97: the story lengths. FibRgFcLcb97: the Clx's place.
		$csw = self::cfbU16($wd, 32);
		$lw = 34 + 2 * $csw + 2;
		$cslw = self::cfbU16($wd, 34 + 2 * $csw);
		if ($cslw < 11) throw new DocumentTextException('doc: short FIB');
		$ccp = array();
		for ($i = 3; $i <= 10; $i++) $ccp[$i] = self::cfbU32($wd, $lw + 4 * $i);
		$fcl = $lw + 4 * $cslw;
		if (self::cfbU16($wd, $fcl) <= 33) throw new DocumentTextException('doc: short FIB');
		$fcClx = self::cfbU32($wd, $fcl + 2 + 33 * 8);
		$lcbClx = self::cfbU32($wd, $fcl + 2 + 33 * 8 + 4);
		if ($fcClx + $lcbClx > strlen($table) || $lcbClx < 5) throw new DocumentTextException('doc: no piece table');
		$clx = substr($table, $fcClx, $lcbClx);

		$i = 0;
		while ($i < strlen($clx) && ord($clx[$i]) === 1) {
			$cb = self::cfbU16($clx, $i + 1);
			if ($cb >= 0x8000) throw new DocumentTextException('doc: bad piece table');
			$i += 3 + $cb;
		}
		if ($i >= strlen($clx) || ord($clx[$i]) !== 2) throw new DocumentTextException('doc: bad piece table');
		$lcb = self::cfbU32($clx, $i + 1);
		$plc = substr($clx, $i + 5, $lcb);
		if (strlen($plc) !== $lcb || $lcb < 16 || ($lcb - 4) % 12 !== 0) throw new DocumentTextException('doc: bad piece table');
		$n = intdiv($lcb - 4, 12);
		$cps = array();
		for ($k = 0; $k <= $n; $k++) {
			$cps[$k] = self::cfbU32($plc, 4 * $k);
			if ($k > 0 && $cps[$k] <= $cps[$k - 1]) throw new DocumentTextException('doc: bad piece table');
		}
		// No more characters than the text stream has bytes: a piece table
		// that claims more is forged, and would cost memory, not text.
		if ($cps[0] !== 0 || $cps[$n] > min(self::ZIP_MAX_TOTAL_BYTES, strlen($wd))) throw new DocumentTextException('doc: bad piece table');

		// The whole document as UTF-16LE code units, one per character position.
		$low = array();
		for ($c = 0; $c < 256; $c++) {
			$cp = ($c >= 0x80 && $c <= 0x9F) ? self::CP1252_HIGH[$c - 0x80] : $c;
			$low[chr($c)] = pack('v', $cp);
		}
		$u = '';
		for ($k = 0; $k < $n; $k++) {
			$fc = self::cfbU32($plc, 4 * ($n + 1) + 8 * $k + 2);
			$count = $cps[$k + 1] - $cps[$k];
			if ($fc & 0x40000000) {
				$piece = strtr(substr($wd, intdiv($fc & 0x3FFFFFFF, 2), $count), $low);
			} else {
				$piece = substr($wd, $fc, 2 * $count);
			}
			// A piece that runs past its stream keeps its length: the
			// positions after it still mean what the story lengths say.
			$u .= str_pad($piece, 2 * $count, "\0");
		}

		// Stories in character-position order: text, footnotes, headers,
		// (macros), comments, endnotes. Shown: text, footnotes, endnotes, headers.
		$start = array('text' => 0);
		$start['ftn'] = $ccp[3];
		$start['hdd'] = $start['ftn'] + $ccp[4];
		$start['atn'] = $start['hdd'] + $ccp[5] + $ccp[6];
		$start['edn'] = $start['atn'] + $ccp[7];
		$stories = array(array(0, $ccp[3]), array($start['ftn'], $ccp[4]), array($start['edn'], $ccp[8]), array($start['hdd'], $ccp[5]));
		$out = array();
		$prev = mb_substitute_character();
		mb_substitute_character(0xFFFD);
		foreach ($stories as $st) {
			if ($st[1] <= 0) continue;
			$units = substr($u, 2 * $st[0], 2 * $st[1]);
			if ($units === '') continue;
			$out[] = self::docClean((string)mb_convert_encoding($units, 'UTF-8', 'UTF-16LE'));
		}
		mb_substitute_character($prev);
		return implode("\n", $out);
	}

	/**
	 * Word's marks to text: a field shows its result, not its code; a
	 * paragraph, line or page break is a line; a cell is a tab and the mark
	 * that ends a row a line; a non-breaking hyphen is a hyphen; every other
	 * control character goes. Byte by byte: every mark is ASCII, and no byte
	 * of a multibyte UTF-8 character is.
	 */
	private static function docClean(string $s): string {
		$out = '';
		$fields = array();   // per open field: true once its result begins
		$inCode = 0;         // open fields still in their code
		$prev = '';
		$len = strlen($s);
		for ($i = 0; $i < $len; $i++) {
			$ch = $s[$i];
			if ($ch === "\x13") {
				$fields[] = false;
				$inCode++;
			} elseif ($ch === "\x14") {
				if ($fields && !end($fields)) { $fields[count($fields) - 1] = true; $inCode--; }
			} elseif ($ch === "\x15") {
				if ($fields) { if (!array_pop($fields)) $inCode--; }
			} elseif ($inCode > 0) {
				// inside a field's code
			} elseif ($ch === "\r" || $ch === "\x0B" || $ch === "\x0C") {
				$out .= "\n";
			} elseif ($ch === "\x07") {
				if ($prev === "\x07" && substr($out, -1) === "\t") {
					$out = substr($out, 0, -1) . "\n";
				} else {
					$out .= "\t";
				}
			} elseif ($ch === "\x1E") {
				$out .= '-';
			} elseif (ord($ch) < 0x20 && $ch !== "\t") {
				// an anchor, a note reference, a separator: no text
			} else {
				$out .= $ch;
			}
			$prev = $ch;
		}
		return $out;
	}

	// ---- zip plumbing -------------------------------------------------------

	/**
	 * Open a container and bound it BEFORE anything is read: per-member size,
	 * summed size, and compression ratio. A 61KB docx expanding to 60MB in one
	 * member is refused here, not discovered by the memory limit.
	 *
	 * @return array{0:ZipArchive, 1:array}
	 */
	private static function openZip(string $path): array {
		$zip = new ZipArchive();
		if ($zip->open($path, ZipArchive::CHECKCONS) !== true) {
			// CHECKCONS rejects containers plenty of real writers produce; retry
			// plainly rather than refusing a file the user can open elsewhere.
			if ($zip->open($path) !== true) {
				throw new DocumentTextException('not a readable zip container');
			}
		}
		// Outside the fence the staged file's directory entry goes away here;
		// the open handle keeps reading, so from this point a timeout or OOM
		// kill cannot leave decrypted container bytes behind in /dev/shm — and
		// parsing, below, is exactly where those kills happen. Inside the fence
		// the run cannot unlink (an unlinked file would grow where the
		// launcher's sum of the run folder cannot see it); the file stays
		// named, and the launcher removes the folder when the run ends, killed
		// or not.
		self::stagedIsOpen($path);
		$total = 0;
		$names = array();
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$s = $zip->statIndex($i);
			if ($s === false) continue;
			$size = (int)$s['size'];
			$comp = (int)$s['comp_size'];
			if ($size > self::ZIP_MAX_ENTRY_BYTES) {
				$zip->close();
				throw new DocumentTextException('zip member too large: ' . $s['name']);
			}
			if ($comp > 0 && $size > 1048576 && ($size / $comp) > self::ZIP_MAX_RATIO) {
				$zip->close();
				throw new DocumentTextException('zip member compression ratio too high: ' . $s['name']);
			}
			$total += $size;
			if ($total > self::ZIP_MAX_TOTAL_BYTES) {
				$zip->close();
				throw new DocumentTextException('zip total uncompressed size too large');
			}
			$names[] = $s['name'];
		}
		return array($zip, $names);
	}

	/** Members matching a pattern, in natural order, capped. */
	private static function zipMembers(ZipArchive $zip, array $names, string $pattern,
			int $cap = self::ZIP_MAX_PARTS): array {
		$hit = array_values(array_filter($names, function ($n) use ($pattern) {
			return (bool)preg_match($pattern, $n);
		}));
		natsort($hit);
		$hit = array_slice(array_values($hit), 0, $cap);

		$out = array();
		foreach ($hit as $name) {
			$content = $zip->getFromName($name);
			if (is_string($content) && $content !== '') $out[$name] = $content;
		}
		return $out;
	}

	/**
	 * THE hardened XML parse — the only loadXML() call in the class, and the
	 * one XML door for every SandboxParserInterface class too. The flags are
	 * the whole story (see xmlText()); behind them, a document that declares
	 * internal entities at all is refused rather than flattened. Sandbox side
	 * only: it opens the bytes.
	 *
	 * @return DOMDocument|null null when the bytes are not well-formed XML
	 * @throws DocumentTextException when the document declares entities
	 */
	public static function xmlDoc(string $xml): ?DOMDocument {
		$prev = libxml_use_internal_errors(true);
		$doc = new DOMDocument();
		$ok = $doc->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
		libxml_clear_errors();
		libxml_use_internal_errors($prev);
		if (!$ok) return null;
		if ($doc->doctype && $doc->doctype->internalSubset
				&& stripos($doc->doctype->internalSubset, '<!ENTITY') !== false) {
			throw new DocumentTextException('xml declares internal entities');
		}
		return $doc;
	}

	// ---- text hygiene -------------------------------------------------------

	/**
	 * Anything -> valid UTF-8. Unconditional: the result crosses a JSON
	 * boundary and json_encode() fails outright on a malformed sequence.
	 */
	public static function toUtf8(string $bytes, string $charset = ''): string {
		$charset = trim($charset);
		if ($charset !== '' && strtolower($charset) !== 'us-ascii') {
			// The declared charset is sender-authored, and senders declare
			// nonsense ('unknown-8bit' is what bounces and plenty of spam say).
			// In PHP 8 an unknown charset makes mb_convert_encoding THROW —
			// @ silences warnings, not ValueError — so both converters are
			// caught, and a useless declaration falls through to detection
			// instead of failing the whole extraction.
			$converted = false;
			try { $converted = @mb_convert_encoding($bytes, 'UTF-8', $charset); } catch (Throwable $e) {}
			if (!is_string($converted) || $converted === '') {
				try { $converted = @iconv($charset, 'UTF-8//IGNORE', $bytes); } catch (Throwable $e) {}
			}
			if (is_string($converted) && $converted !== '') return self::scrub($converted);
		}
		if (mb_check_encoding($bytes, 'UTF-8')) return self::scrub($bytes);
		$charset = mb_detect_encoding($bytes, array('UTF-8', 'Windows-1252', 'ISO-8859-1'), true);
		if ($charset === false) $charset = 'Windows-1252';
		$converted = @mb_convert_encoding($bytes, 'UTF-8', $charset);
		if (!is_string($converted) || $converted === '') {
			$converted = @iconv($charset, 'UTF-8//IGNORE', $bytes);
		}
		return self::scrub(is_string($converted) ? $converted : $bytes);
	}

	/**
	 * Text headed for a byte-limited database column: valid UTF-8, cut to at most
	 * $bytes without splitting a character. A plain substr() at a byte offset can
	 * land inside a multi-byte character, and a UTF-8 database refuses the whole
	 * row over it. Input that is not valid UTF-8 goes through toUtf8()'s
	 * detection first.
	 */
	public static function clip(string $text, int $bytes): string {
		if ($text === '') return $text;
		$text = mb_check_encoding($text, 'UTF-8') ? self::scrub($text) : self::toUtf8($text);
		return strlen($text) <= $bytes ? $text : mb_strcut($text, 0, max(0, $bytes), 'UTF-8');
	}

	/** Drop anything still not valid UTF-8, plus control bytes that are not
	 *  whitespace (a binary run inside a "text" file). */
	private static function scrub(string $text): string {
		$out = $text;
		// Valid text needs no conversion, which would hold a second copy of it.
		if (!mb_check_encoding($text, 'UTF-8')) {
			$prev = mb_substitute_character();
			mb_substitute_character(0xFFFD);
			$out = @mb_convert_encoding($text, 'UTF-8', 'UTF-8');
			mb_substitute_character($prev);
			if (!is_string($out)) $out = $text;
		}
		return (string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $out);
	}

	private static function cp1252(string $byte): string {
		$out = @mb_convert_encoding($byte, 'UTF-8', 'Windows-1252');
		return is_string($out) ? $out : '';
	}

	/**
	 * Normalize and cap. Truncation is multibyte-safe — cutting mid-sequence
	 * would produce exactly the malformed UTF-8 the contract forbids.
	 */
	public static function finish(string $text, int $maxChars): string {
		$text = str_replace("\r\n", "\n", $text);
		$text = str_replace("\r", "\n", $text);
		$text = self::scrub($text);
		$text = preg_replace("/\n{3,}/", "\n\n", $text);
		$text = trim($text);
		if ($maxChars > 0 && mb_strlen($text, 'UTF-8') > $maxChars) {
			$text = mb_substr($text, 0, $maxChars, 'UTF-8') . self::TRUNCATION_MARKER;
		}
		return $text;
	}

	/** True when this text carries the truncation marker. */
	public static function wasTruncated(string $text): bool {
		return substr($text, -strlen(self::TRUNCATION_MARKER)) === self::TRUNCATION_MARKER;
	}

	private static function humanBytes(int $n): string {
		if ($n >= 1048576) return round($n / 1048576, 1) . ' MB';
		if ($n >= 1024) return round($n / 1024) . ' KB';
		return $n . ' B';
	}
}
