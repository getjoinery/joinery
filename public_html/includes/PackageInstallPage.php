<?php
/**
 * PackageInstallPage — the upload-to-install flow the Plugins and Themes
 * pages share (specs/package_signing.md WP6).
 *
 * An uploaded package is unpacked and checked by the web user
 * (AbstractExtensionManager::stage()), then handed to root as an
 * install_package request. Root verifies it against the release key: a
 * package we built installs with no ceremony, and the operator watches the
 * request panel say Done. Anything else fails the request with exit 3
 * (RootRequest::EXIT_UNVERIFIED) and the page shows THE WARNING — the
 * owner's words: extremely dangerous, everything on the site including all
 * mail — with the package's name, version, author and file count, the
 * verdict root reached, and one button, Install anyway.
 *
 * That button is a POST behind the second-factor step-up
 * (SessionControl::require_recent_second_factor). Once confirmed, the page
 * mints the acknowledgement (PackageAcknowledgement::mint) and submits
 * install_package again with it; root checks the acknowledgement and installs
 * under the unsigned restrictions. The page never touches the tree, never
 * decides the verdict, and never says installed: the request panel does.
 *
 * REPLACING AN INSTALLED PACKAGE (specs/package_replace_on_upload.md). When
 * the uploaded name is already on disk, nothing is queued: the staged
 * directory stays where it is and the page shows the REPLACE PANEL, the
 * installed copy and the uploaded one side by side, with Replace and
 * Discard. Replace queues the request with `replace: true`, which the
 * dispatcher turns into the installer's --replace: the installed copy is set
 * aside (kept in .replaced/) only after the verdict and, for an
 * unsigned page theme or plugin, the acknowledgement — the warning path is
 * exactly as long as for a fresh install. A system extension is refused
 * here: every deploy replaces it with the shipped version, so a replacement
 * would last until the next one.
 *
 * Everything the warning page and the replace panel show about the package
 * is read from the request or the staged directory it names — never from
 * the URL, which carries only a request id or a staged directory name that
 * is checked against staging.
 *
 * FROM YOUR BACKUP. A restore keeps the plugins and themes of a backup that
 * are not Joinery's own (RestoredPackages). restored_html() lists them with the
 * three answers: put the backup's copy back, which goes the way of an upload
 * from there on (putBack()); use Joinery's version; discard the copy.
 *
 * @version 1.14 - the plugins and themes a restore kept: restored(), restored_html(), putBack()
 * @version 1.13 - serverPart(): an upload that is not the release's own copy says that its server part will not run
 * @version 1.12 - whatStops(): the warning says what an unsigned copy of a Joinery plugin cannot do
 * @version 1.11 - upload() refuses where a local fork may not be made (AbstractExtensionManager::forkRefusal)
 * @version 1.10 - fork_security_html(): the security fixes a local fork lacks, or that this is not known
 * @version 1.9 - fork_record_html(): what a local fork started from and which files differ, for the Plugins and
 *                Themes pages (fork_record.md D7)
 * @version 1.8 - folder deletes go through PathHelper::deleteTree(), which removes a link and never what it points to
 * @version 1.7 - upload() takes the name the upload was started for and refuses a ZIP that holds another
 * @version 1.6 - the publishing box refuses an unsigned package as a restricted host does: its sentence, no button
 *                (specs/shell_command_audit_wp2_results.md D6)
 * @version 1.5 - the replace panel reads a sandboxed plugin's manifest.json, never calls one a fork, and
 *                refuses a replacement that would change a plugin's kind
 * @version 1.4 - on a host that refuses unsigned packages the warning says so and offers no button,
 *                and acknowledge() refuses (specs/host_restrictions.md D3)
 * @version 1.3 - the warning is the verdict's: an unlogged package gets the unlogged words
 * @version 1.2 - "This plugin is active" reads plg_active (Plugin::is_active()), not plg_status
 * @version 1.1 - the replace panel: upload() returns a pending outcome for an
 *                installed name, pending()/replace_html()/confirmReplace()/
 *                discard(), the acknowledgement carries `replace` through,
 *                a system extension is refused, and staging directories
 *                older than a day are swept on upload
 *                (specs/package_replace_on_upload.md WP2)
 * @version 1.0
 */
class PackageInstallPage {

	/** The form whose token the Install anyway button carries. */
	const FORM_ID = 'package_install_anyway';

	/** The form whose token the Replace and Discard buttons carry. */
	const REPLACE_FORM_ID = 'package_replace';

	/** The form whose token the answers about a backup's copy carry. */
	const RESTORED_FORM_ID = 'package_restored';

	/** A staged upload nobody confirmed or discarded is removed after this long. */
	const STAGING_MAX_AGE = 86400;

	/**
	 * Stage an upload and either ask root for its verdict or, when the name is
	 * already installed, hold it for the replace panel.
	 *
	 * @param string $type     'plugin' | 'theme'
	 * @param string $tmp_file The uploaded ZIP ($_FILES[...]['tmp_name'])
	 * @param int    $user_id  Who asked
	 * @return array{outcome:string, name:string, request_id?:string, staged_dir?:string}
	 *         outcome 'queued' carries request_id; 'pending_replace' carries staged_dir
	 * @throws Exception when the archive is not one we will stage, or names a system extension
	 */
	public static function upload(string $type, string $tmp_file, int $user_id, string $expect_name = ''): array {
		self::sweepStaging();
		$manager = $type === 'theme' ? new ThemeManager() : new PluginManager();
		$staged = $manager->stage($tmp_file);
		$name = (string)$staged['name'];
		$staged_dir = self::stagedRelative($staged['dir']);

		// Uploaded from one package's own row: anything else is the wrong file.
		if ($expect_name !== '' && $name !== $expect_name) {
			self::discard($type, $staged_dir);
			throw new Exception("That ZIP holds '$name', not '$expect_name'. Nothing was changed.");
		}
		return self::take($type, $name, $staged_dir, $manager, $user_id);
	}

	/**
	 * The Put back answer: the copy a restore kept is staged as an upload is,
	 * and goes the same way from here on, the warning and its confirmation
	 * included. What is kept stays until it is installed (RestoredPackages::settle()).
	 *
	 * @return array as upload()'s
	 * @throws Exception with the sentence for the operator
	 */
	public static function putBack(string $type, string $name, int $user_id): array {
		self::sweepStaging();
		if (RestoredPackages::find($type, $name) === null) {
			throw new Exception("There is no $type '$name' from a backup here. Nothing was changed.");
		}
		$from = RestoredPackages::path($type, $name);
		$staged = PathHelper::getSiteRoot() . '/uploads/staging/' . $type . '_' . bin2hex(random_bytes(6)) . '/' . $name;
		$staged_dir = self::stagedRelative($staged);
		try {
			if (!mkdir($staged, 0770, true)) {
				throw new Exception("The copy of '$name' could not be made ready. Nothing was changed.");
			}
			foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
					RecursiveIteratorIterator::SELF_FIRST) as $file) {
				$to = $staged . substr($file->getPathname(), strlen($from));
				if ($file->isLink() || (!$file->isDir() && !$file->isFile())) {
					throw new Exception("The copy of '$name' from the backup holds a link (" . substr($to, strlen($staged) + 1)
						. '), which no package may. It is in ' . RestoredPackages::DIR . "/$type/$name. Nothing was changed.");
				}
				if (!($file->isDir() ? mkdir($to, 0770) : copy($file->getPathname(), $to))) {
					throw new Exception("The copy of '$name' could not be made ready. Nothing was changed.");
				}
			}
		} catch (Throwable $e) {
			PathHelper::deleteTree(dirname($staged));
			throw $e;
		}
		return self::take($type, $name, $staged_dir, $type === 'theme' ? new ThemeManager() : new PluginManager(), $user_id);
	}

	/** A staged package of the owner's, to root or to the replace panel. */
	private static function take(string $type, string $name, string $staged_dir, $manager, int $user_id): array {
		// An upload is a local fork, and the site releases come from, and a
		// site that passes releases on, make none of a package their release
		// holds (AbstractExtensionManager::forkRefusal()). Asked whether or
		// not the folder is there: a package of the release whose folder is
		// missing is still the release's.
		$fork_refusal = $manager->forkRefusal($name);
		if ($fork_refusal !== '') {
			self::discard($type, $staged_dir);
			throw new Exception($fork_refusal);
		}

		if (is_dir(self::livePath($type, $name))) {
			if ($manager->isSystemExtension($name)) {
				self::discard($type, $staged_dir);
				throw new Exception("'$name' is a system $type. Every deploy replaces it with the version Joinery ships, "
					. 'so it cannot be replaced or forked here. Nothing was changed.');
			}
			return array('outcome' => 'pending_replace', 'name' => $name, 'staged_dir' => $staged_dir);
		}

		$request_id = RootRequest::submit(RootRequest::PACKAGE_KIND, array(
			'type'       => $type,
			'staged_dir' => $staged_dir,
		), $user_id);
		return array('outcome' => 'queued', 'request_id' => $request_id, 'name' => $name);
	}

	/**
	 * What the replace panel shows for a staged upload whose name is
	 * installed, or null with the reason in $why: the staged directory is
	 * gone, is not a package of this type, or nothing is installed under its
	 * name any more (then it is a plain install: upload it again).
	 *
	 * @return array{type:string, name:string, staged_dir:string, installed:array, uploaded:array,
	 *               older:bool, in_use:string, becomes_fork:bool, server_part:string}|null
	 */
	public static function pending(string $type, string $staged_dir, string &$why = ''): ?array {
		$why = '';
		$dir = self::stagedAbsolute($staged_dir);
		if ($dir === null) {
			$why = 'The staged package is no longer there; upload it again.';
			return null;
		}
		// A sandboxed plugin's manifest is manifest.json (SandboxPlugins).
		$manifest_for = function (string $from) use ($type): string {
			if ($type === 'theme') {
				return 'theme.json';
			}
			return SandboxPlugins::isSandboxedDir($from) ? SandboxManifest::FILE : 'plugin.json';
		};
		$manifest_name = $manifest_for($dir);
		$uploaded_manifest = self::manifest($dir . '/' . $manifest_name);
		if ($uploaded_manifest === null) {
			$why = 'The staged directory holds no ' . $manifest_name . '; upload the package again.';
			return null;
		}
		$name = basename($dir);
		$live = self::livePath($type, $name);
		if (!is_dir($live)) {
			$why = "Nothing is installed under the name '$name' now; upload the package again to install it.";
			return null;
		}
		if ($type === 'plugin' && SandboxPlugins::isSandboxedDir($live) !== SandboxPlugins::isSandboxedDir($dir)) {
			$why = "'$name' is installed as a " . (SandboxPlugins::isSandboxedDir($live) ? 'sandboxed' : 'native')
				. ' plugin and the upload is a ' . (SandboxPlugins::isSandboxedDir($dir) ? 'sandboxed' : 'native')
				. ' one. A plugin cannot change kind in place: uninstall it first, then upload this.';
			return null;
		}
		$installed_manifest = self::manifest($live . '/' . $manifest_for($live)) ?? array();

		$facts = function (string $from, array $manifest) use ($type): array {
			$f = array(
				'version' => (string)($manifest['version'] ?? ''),
				'author'  => (string)($manifest['author'] ?? ''),
				'files'   => self::countFiles($from),
			);
			if ($type === 'theme') {
				$f['kind'] = ThemeHelper::styleThemeRefusal($from) === null ? 'Styling' : 'Pages';
			}
			return $f;
		};
		$installed = $facts($live, $installed_manifest);
		$uploaded = $facts($dir, $uploaded_manifest);

		$older = $installed['version'] !== '' && $uploaded['version'] !== ''
			&& version_compare($uploaded['version'], $installed['version'], '<');

		// Whether the site is using the installed copy right now.
		$in_use = '';
		if ($type === 'theme') {
			$settings = Globalvars::get_instance();
			if ((string)$settings->get_setting('theme_template', true, true) === $name) {
				$in_use = 'This is the active page theme.';
			} elseif ((string)$settings->get_setting('theme_look', true, true) === $name) {
				$in_use = 'This is the applied look.';
			}
		} else {
			$row = Plugin::get_by_plugin_name($name);
			if ($row && $row->is_active()) {
				$in_use = 'This plugin is active.';
			}
		}

		$manager = $type === 'theme' ? new ThemeManager() : new PluginManager();
		return array(
			'type'         => $type,
			'name'         => $name,
			'staged_dir'   => $staged_dir,
			'installed'    => $installed,
			'uploaded'     => $uploaded,
			'older'        => $older,
			'in_use'       => $in_use,
			'server_part'  => $type === 'plugin' ? self::serverPart($dir, $uploaded_manifest) : '',
			// An uploaded package is a local fork; this says whether that is new.
			// A sandboxed plugin is never shipped, so never a fork.
			'becomes_fork' => !SandboxPlugins::isSandboxedDir($dir) && !$manager->isLocalFork($name),
		);
	}

	/**
	 * The Replace POST: queue the request with `replace: true`. The verdict
	 * and the acknowledgement are still root's and the warning page's.
	 *
	 * @return string The request id
	 * @throws Exception with the sentence for the operator when the staged package cannot be replaced
	 */
	public static function confirmReplace(string $type, string $staged_dir, int $user_id): string {
		$why = '';
		if (self::pending($type, $staged_dir, $why) === null) {
			throw new Exception($why);
		}
		return RootRequest::submit(RootRequest::PACKAGE_KIND, self::replaceArgs($type, $staged_dir), $user_id);
	}

	/** The install_package arguments a confirmed replacement carries. */
	public static function replaceArgs(string $type, string $staged_dir): array {
		return array(
			'type'       => $type,
			'staged_dir' => $staged_dir,
			'replace'    => true,
		);
	}

	/**
	 * The Discard POST: remove the staged upload, wrapper directory and all.
	 *
	 * @return string The package name that was discarded
	 * @throws Exception when the staged directory is not a live one under staging
	 */
	public static function discard(string $type, string $staged_dir): string {
		$dir = self::stagedAbsolute($staged_dir);
		if ($dir === null) {
			throw new Exception('The staged package is no longer there.');
		}
		$name = basename($dir);
		// <staging id>/<name>: the wrapper the stage() made goes with it.
		PathHelper::deleteTree(dirname($dir));
		return $name;
	}

	/**
	 * Remove staged uploads older than STAGING_MAX_AGE. Staging belongs to
	 * the web user, so this needs no root request. Returns how many went.
	 */
	public static function sweepStaging(): int {
		$root = PathHelper::getSiteRoot() . '/uploads/staging';
		if (!is_dir($root)) {
			return 0;
		}
		$swept = 0;
		foreach (scandir($root) ?: array() as $entry) {
			if ($entry === '.' || $entry === '..') {
				continue;
			}
			$path = $root . '/' . $entry;
			if (!is_dir($path) || is_link($path)) {
				continue;
			}
			if (time() - (int)@filemtime($path) < self::STAGING_MAX_AGE) {
				continue;
			}
			PathHelper::deleteTree($path);
			$swept++;
		}
		return $swept;
	}

	/**
	 * What the warning page shows for a refused request, or null with the
	 * reason in $why when the request is not one this operator can answer:
	 * not an install_package of this type, not refused as unverified, not
	 * theirs, or its staged directory is gone.
	 *
	 * @return array{request_id:string, type:string, name:string, version:string, author:string,
	 *               file_count:int, verdict:string, staged_dir:string, replace:bool, warning:string}|null
	 */
	public static function refused(string $type, string $request_id, SessionControl $session, string &$why = ''): ?array {
		$why = '';
		$status = RootRequest::status($request_id);
		$request = RootRequest::request($request_id);
		if ($status['state'] !== 'failed' || $request === null || ($request['kind'] ?? '') !== RootRequest::PACKAGE_KIND) {
			$why = 'That request is not a refused package install.';
			return null;
		}
		if ((int)$status['exit_code'] !== RootRequest::EXIT_UNVERIFIED) {
			$why = 'That install failed for a reason other than verification; see its transcript.';
			return null;
		}
		$args = is_array($request['args'] ?? null) ? $request['args'] : array();
		if (($args['type'] ?? '') !== $type) {
			$why = 'That request is not a ' . $type . ' install.';
			return null;
		}
		if ((int)($request['requested_by'] ?? 0) !== (int)$session->get_user_id()) {
			$why = 'Only the superadmin who uploaded a package can answer the warning for it.';
			return null;
		}
		if (isset($args['unsigned_ack'])) {
			$why = 'That request already carried an acknowledgement; upload the package again.';
			return null;
		}
		$staged_dir = (string)($args['staged_dir'] ?? '');
		$dir = self::stagedAbsolute($staged_dir);
		if ($dir === null) {
			$why = 'The staged package is no longer there; upload it again.';
			return null;
		}

		$manifest = self::manifest($dir . '/' . ($type === 'theme' ? 'theme.json' : 'plugin.json')) ?? array();
		$verdict = '';
		foreach (preg_split('/\r\n|\r|\n/', RootRequest::transcript($request_id)) as $line) {
			if (strpos($line, 'verdict: ') === 0) {
				$verdict = substr($line, strlen('verdict: '));
			}
		}
		return array(
			'request_id' => $request_id,
			'type'       => $type,
			'name'       => basename($dir),
			'version'    => (string)($manifest['version'] ?? ''),
			'author'     => (string)($manifest['author'] ?? ''),
			'file_count' => self::countFiles($dir),
			'verdict'    => $verdict,
			'staged_dir' => $staged_dir,
			// A refused replacement is still a replacement once acknowledged.
			'replace'    => (($args['replace'] ?? false) === true),
			'stops'      => $type === 'plugin' ? trim(self::whatStops($manifest) . ' ' . self::serverPart($dir, $manifest)) : '',
			'warning'    => PackageAcknowledgement::warning($verdict),
			// The machine refuses it outright: the page says why and offers no button.
			'refusal'    => PackageAcknowledgement::refusal(),
			'restricted' => PackageAcknowledgement::refusal() !== '',
		);
	}

	/**
	 * The Install anyway POST. Returns a LogicResult redirect when the
	 * second factor has to be confirmed first (the button is pressed again
	 * on return), or the new request's id once the acknowledged request is
	 * queued. A request that was a replacement stays one.
	 *
	 * @param string $return_url Where the step-up ceremony returns to — this page, with the warning showing
	 * @return LogicResult|string
	 * @throws Exception with the sentence for the operator when the acknowledgement cannot be minted
	 */
	public static function acknowledge(string $type, string $request_id, SessionControl $session, string $return_url) {
		$why = '';
		$refused = self::refused($type, $request_id, $session, $why);
		if ($refused === null) {
			throw new Exception($why);
		}
		if ($refused['restricted']) {
			throw new Exception($refused['refusal']);
		}
		$stepup = $session->require_recent_second_factor($return_url, PackageAcknowledgement::STEP_UP_TTL);
		if ($stepup) {
			return $stepup;
		}
		$ack = PackageAcknowledgement::mint($session);
		$args = array(
			'type'         => $type,
			'staged_dir'   => $refused['staged_dir'],
			'unsigned_ack' => $ack,
		);
		if ($refused['replace']) {
			$args['replace'] = true;
		}
		return RootRequest::submit(RootRequest::PACKAGE_KIND, $args, (int)$session->get_user_id());
	}

	/** The staged directory as the request names it: <staging id>/<name>, relative to uploads/staging. */
	public static function stagedRelative(string $dir): string {
		$root = PathHelper::getSiteRoot() . '/uploads/staging/';
		if (strpos($dir, $root) !== 0) {
			throw new Exception('The staged directory is not under uploads/staging');
		}
		return substr($dir, strlen($root));
	}

	/** The absolute staged directory for a request's staged_dir, or null when it is not a live one under staging. */
	public static function stagedAbsolute(string $staged_dir): ?string {
		if (preg_match('~^[A-Za-z0-9_][A-Za-z0-9_.-]*/[A-Za-z0-9_][A-Za-z0-9_-]*$~', $staged_dir) !== 1) {
			return null;
		}
		$root = realpath(PathHelper::getSiteRoot() . '/uploads/staging');
		$dir = realpath(PathHelper::getSiteRoot() . '/uploads/staging/' . $staged_dir);
		if ($root === false || $dir === false || strpos($dir, $root . '/') !== 0 || !is_dir($dir)) {
			return null;
		}
		return $dir;
	}

	/** Where an installed extension of this type and name lives in the tree. */
	private static function livePath(string $type, string $name): string {
		return PathHelper::getAbsolutePath(($type === 'theme' ? 'theme/' : 'plugins/') . $name);
	}

	/** A manifest file decoded, or null when it is missing or not JSON. */
	private static function manifest(string $path): ?array {
		if (!is_file($path)) {
			return null;
		}
		$decoded = json_decode((string)@file_get_contents($path), true);
		return is_array($decoded) ? $decoded : null;
	}

	private static function countFiles(string $dir): int {
		$n = 0;
		$it = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
			RecursiveIteratorIterator::LEAVES_ONLY);
		foreach ($it as $f) {
			if ($f->isFile()) {
				$n++;
			}
		}
		return $n;
	}

	/**
	 * What does not work in a plugin Joinery did not build, or '' when its
	 * manifest lists nothing under a contract that is for Joinery's own plugins
	 * (PluginContracts::NOT_OURS). An edited copy of a Joinery plugin does.
	 */
	public static function whatStops(array $manifest): string {
		$block = is_array($manifest['contracts'] ?? null) ? $manifest['contracts'] : array();
		$internal = array();
		foreach (array_keys(array_filter($block)) as $contract) {
			if (PluginContracts::isInternal((string)$contract)) {
				$internal[] = (string)$contract;
			}
		}
		if ($internal === array()) {
			return '';
		}
		$named = array();
		foreach (array(
			'encrypted files it keeps cannot be opened'                     => array('file_decrypt', 'file_decrypt_stream'),
			'nobody on this site can change their encryption keys'          => array('vault_reseal', 'vault_reseal_model'),
			'what it has opened is not cleared when a person locks their vault' => array('vault_wipe'),
		) as $what => $contracts) {
			if (array_intersect($internal, $contracts) !== array()) {
				$named[] = $what;
			}
		}
		$last = array_pop($named);
		return 'It connects to parts of the site that only Joinery\'s own copy of a plugin may use. Those connections stop while this copy is installed'
			. ($last === null ? '' : ': ' . ($named === array() ? '' : implode(', ', $named) . ', and ') . $last) . '.';
	}

	/**
	 * What root will not run out of this copy of a plugin, or '' when it has
	 * no part that root runs (a host installer, or a tool of RootEntry's
	 * PLUGIN_PAIRS) or is the copy this site's release holds, the only one
	 * root runs a file of (_plugin_installers_start.sh, plugin_package_verified).
	 */
	public static function serverPart(string $dir, array $manifest): string {
		if (empty($manifest['host_installer']) && !in_array(basename($dir), RootEntry::PLUGIN_PAIRS, true)) {
			return '';
		}
		if (PackageSignature::publisherBox() || ReleaseProvenance::notInRelease($dir, 'plugin', PathHelper::getRootDir()) === '') {
			return '';
		}
		return 'This plugin has a part that runs with full rights on the server. It will not run from this copy: the server runs only the copy '
			. 'that came with the Joinery release this site runs. What is set up on the server now stays as it is.';
	}

	/**
	 * The warning block, for a page's view: the owner's words, the package's
	 * facts, the verdict, and the one button. FormWriter mints the token;
	 * the button is the single-button action form that carries it.
	 *
	 * @param array  $refused From refused()
	 * @param string $post_url Where the button posts (this page)
	 * @param object $page     The AdminPage, for its FormWriter
	 */
	public static function warning_html(array $refused, string $post_url, $page): string {
		$formwriter = $page->getFormWriter(self::FORM_ID);
		$token = (string)$formwriter->getCSRFToken();
		$e = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
		$facts = array(
			'Name'    => $refused['name'],
			'Version' => $refused['version'] !== '' ? $refused['version'] : 'not stated',
			'Author'  => $refused['author'] !== '' ? $refused['author'] : 'not stated',
			'Files'   => (string)$refused['file_count'],
			'Verdict' => $refused['verdict'] !== '' ? $refused['verdict'] : 'did not verify',
		);
		$rows = '';
		foreach ($facts as $label => $value) {
			$rows .= '<tr><th>' . $e($label) . '</th><td>' . $e($value) . '</td></tr>';
		}
		$replacing = !empty($refused['replace']);
		if (!empty($refused['restricted'])) {
			return '<div class="jy-unsigned-warning" role="alert">'
				. '<style>'
				. '.jy-unsigned-warning{margin:1rem 0;padding:1rem 1.2rem;border:2px solid #dc2626;border-radius:6px;background:#fef2f2;color:#7f1d1d}'
				. '.jy-unsigned-warning h4{margin:0 0 .5rem;color:#991b1b}'
				. '.jy-unsigned-warning table{margin:.75rem 0;border-collapse:collapse}'
				. '.jy-unsigned-warning th{text-align:left;padding:.15rem .8rem .15rem 0;font-weight:600}'
				. '.jy-unsigned-warning td{padding:.15rem 0}'
				. '</style>'
				. '<h4>This ' . $e($refused['type']) . ' was not built by Joinery</h4>'
				. '<p>' . $e((string)($refused['refusal'] ?? HostRestrictions::UNSIGNED_SENTENCE)) . ' It cannot be installed here.</p>'
				. '<table>' . $rows . '</table>'
				. '</div>';
		}
		$button = AdminPage::action_button($replacing ? 'Replace anyway' : 'Install anyway', $post_url, array(
			'hidden' => array(
				'action'      => 'install_anyway',
				'_csrf_token' => $token,
				'request'     => $refused['request_id'],
			),
			'confirm' => ($replacing ? 'Replace the installed ' . $refused['type'] . ' with this unsigned one?'
				: 'Install this unsigned ' . $refused['type'] . '?') . ' It will have access to everything on this site.',
			'class'   => 'btn btn-danger',
		));
		return '<div class="jy-unsigned-warning" role="alert">'
			. '<style>'
			. '.jy-unsigned-warning{margin:1rem 0;padding:1rem 1.2rem;border:2px solid #dc2626;border-radius:6px;background:#fef2f2;color:#7f1d1d}'
			. '.jy-unsigned-warning h4{margin:0 0 .5rem;color:#991b1b}'
			. '.jy-unsigned-warning table{margin:.75rem 0;border-collapse:collapse}'
			. '.jy-unsigned-warning th{text-align:left;padding:.15rem .8rem .15rem 0;font-weight:600}'
			. '.jy-unsigned-warning td{padding:.15rem 0}'
			. '.jy-unsigned-warning__second{font-size:.9rem;color:#7f1d1d;margin:.5rem 0 .75rem}'
			. '</style>'
			. '<h4>This ' . $e($refused['type']) . ' was not built by Joinery</h4>'
			. '<p>' . $e($refused['warning']) . '</p>'
			. '<table>' . $rows . '</table>'
			. ($replacing ? '<p class="jy-unsigned-warning__second">It replaces the installed copy of '
				. $e($refused['name']) . '; the previous copy is kept.</p>' : '')
			. (($refused['stops'] ?? '') !== '' ? '<p class="jy-unsigned-warning__second">' . $e($refused['stops']) . '</p>' : '')
			. '<p class="jy-unsigned-warning__second">Installing it needs your second-factor confirmation. '
			. 'Its database migrations run as the web server user rather than root, every superadmin is emailed, '
			. 'and it is marked Unsigned on this page for as long as it is installed.</p>'
			. $button
			. '</div>';
	}

	/**
	 * The replace panel, for a page's view: the installed copy and the
	 * uploaded one side by side, what is in use, and Replace and Discard.
	 * FormWriter mints the token; both buttons are single-button action forms
	 * that carry it and the staged directory.
	 *
	 * @param array  $pending  From pending()
	 * @param string $post_url Where the buttons post (this page)
	 * @param object $page     The AdminPage, for its FormWriter
	 */
	public static function replace_html(array $pending, string $post_url, $page): string {
		$formwriter = $page->getFormWriter(self::REPLACE_FORM_ID);
		$token = (string)$formwriter->getCSRFToken();
		$e = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
		$said = function ($v) { return $v !== '' ? $v : 'not stated'; };
		$type = $pending['type'];
		$name = $pending['name'];

		$rows = '<tr><th></th><th>Installed</th><th>Uploaded</th></tr>'
			. '<tr><th>Version</th><td>' . $e($said($pending['installed']['version'])) . '</td><td>' . $e($said($pending['uploaded']['version'])) . '</td></tr>'
			. '<tr><th>Author</th><td>' . $e($said($pending['installed']['author'])) . '</td><td>' . $e($said($pending['uploaded']['author'])) . '</td></tr>'
			. '<tr><th>Files</th><td>' . (int)$pending['installed']['files'] . '</td><td>' . (int)$pending['uploaded']['files'] . '</td></tr>';
		if ($type === 'theme') {
			$rows .= '<tr><th>Kind</th><td>' . $e($pending['installed']['kind']) . '</td><td>' . $e($pending['uploaded']['kind']) . '</td></tr>';
		}

		$notes = '';
		if ($pending['older']) {
			$notes .= '<p class="jy-replace-panel__note">This is older than what is installed.</p>';
		}
		if ($pending['in_use'] !== '') {
			$notes .= '<p class="jy-replace-panel__note">' . $e($pending['in_use'])
				. ' The site shows the new files as soon as they are in place.</p>';
		}
		if (($pending['server_part'] ?? '') !== '') {
			$notes .= '<p class="jy-replace-panel__note">' . $e($pending['server_part']) . '</p>';
		}
		if ($pending['becomes_fork']) {
			$notes .= '<p class="jy-replace-panel__note">After this, ' . $e($name) . ' is a local fork: deploys leave it alone, '
				. 'so it gets no updates from Joinery, including security fixes, until Updates from Joinery is turned on.</p>';
		}

		$hidden = array(
			'_csrf_token' => $token,
			'staged_dir'  => $pending['staged_dir'],
		);
		$replace = AdminPage::action_button('Replace', $post_url, array(
			'hidden'  => array('action' => 'replace_staged') + $hidden,
			'confirm' => 'Replace the installed ' . $type . ' ' . $name . ' with the uploaded one? The previous copy is kept.',
			'confirm_label' => 'Replace',
			'class'   => 'btn btn-primary',
		));
		$discard = AdminPage::action_button('Discard', $post_url, array(
			'hidden' => array('action' => 'discard_staged') + $hidden,
			'class'  => 'btn btn-soft-default',
		));

		return '<div class="jy-replace-panel" role="status">'
			. '<style>'
			. '.jy-replace-panel{margin:1rem 0;padding:1rem 1.2rem;border:2px solid #2563eb;border-radius:6px;background:#eff6ff;color:#1e3a8a}'
			. '.jy-replace-panel h4{margin:0 0 .5rem;color:#1e40af}'
			. '.jy-replace-panel table{margin:.75rem 0;border-collapse:collapse}'
			. '.jy-replace-panel th{text-align:left;padding:.15rem 1.2rem .15rem 0;font-weight:600}'
			. '.jy-replace-panel td{padding:.15rem 1.2rem .15rem 0}'
			. '.jy-replace-panel__note{font-size:.9rem;margin:.4rem 0}'
			. '.jy-replace-panel__buttons form{margin-right:.5rem}'
			. '</style>'
			. '<h4>' . $e(ucfirst($type)) . ' ' . $e($name) . ' is already installed</h4>'
			. '<p>Replace it with the uploaded one, or discard the upload. Nothing has been changed yet; '
			. 'root still verifies the package before it goes in, exactly as for a new install.</p>'
			. '<table>' . $rows . '</table>'
			. $notes
			. '<div class="jy-replace-panel__buttons">' . $replace . ' ' . $discard . '</div>'
			. '</div>';
	}

	/**
	 * What a restore kept of this kind and waits for an answer, for the
	 * panel: each of RestoredPackages::waiting() with whether it is as
	 * Joinery shipped it, whether it carries a list of its files and what
	 * differs from that, whether Joinery's version can be had here, and why
	 * the copy cannot be put back here, if it cannot.
	 *
	 * @return array<int, array>
	 */
	public static function restored(string $type): array {
		$out = array();
		$published = false;   // not asked yet; null when the source's list is not known, and the button is offered
		foreach (RestoredPackages::waiting($type) as $w) {
			$at_hand = ForkOriginal::standing(dirname(self::livePath($type, $w['name'])), $w['name'], ForkOriginal::NEXT) !== null;
			if (!$w['here'] && !$at_hand && $published === false) {
				try {
					$published = MarketplaceClient::published_names($type === 'theme' ? 'themes' : 'plugins');
				} catch (Throwable $e) {
					$published = null;
				}
			}
			$at = RestoredPackages::path($type, $w['name']);
			$listed = ForkRecord::hasList($at);
			$shipped = $listed && RestoredPackages::isShipped($type, $w['name']);
			$refusal = $shipped ? '' : PackageAcknowledgement::refusal();
			$manager = $type === 'theme' ? new ThemeManager() : new PluginManager();
			$out[] = $w + array(
				'shipped'   => $shipped,
				'record'    => $listed && !$shipped ? ForkRecord::of($at) : null,
				'available' => !$w['here'] && ($at_hand || (is_array($published) ? in_array($w['name'], $published, true) : $listed)),
				'refusal'   => $refusal !== '' ? $refusal . ' It cannot be put back here.' : str_replace(' Nothing was changed.', '', $manager->forkRefusal($w['name'])),
			);
		}
		return $out;
	}

	/**
	 * The panel of what a restore kept, for a page's view, or '' when nothing
	 * waits. Every button is a single-button action form with the panel's token.
	 *
	 * @param array  $waiting  From restored()
	 * @param string $post_url Where the buttons post (this page)
	 * @param object $page     The AdminPage, for its FormWriter
	 */
	public static function restored_html(array $waiting, string $post_url, $page): string {
		if ($waiting === array()) {
			return '';
		}
		$token = (string)$page->getFormWriter(self::RESTORED_FORM_ID)->getCSRFToken();
		$e = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
		$type = $waiting[0]['type'];
		$rows = '';
		foreach ($waiting as $w) {
			$name = $w['name'];
			if ($w['chosen']) {
				$state = "You chose Joinery's version, and it is not installed yet. This copy goes once it is.";
			} elseif ($w['here']) {
				$state = 'The copy on this server goes on running.';
			} else {
				$state = $type === 'plugin' ? 'It is off until you answer, and its data is kept. Do not uninstall it: that deletes the data.'
					: 'It is on no page until you answer.';
			}
			if ($w['shipped']) {
				$what = 'As Joinery shipped it. It is kept because this server has none, and the upgrade source has sent none.';
			} elseif ($w['record'] === null) {
				$what = 'Not made by Joinery, so there is nothing to compare it with.';
			} elseif ($w['fork']) {
				$what = '<strong>A local fork of Joinery\'s ' . $e($type) . '.</strong>' . self::fork_record_html($w['record']);
			} else {
				$what = '<strong>Not as Joinery shipped it, and not marked as a local fork.</strong> Files changed by hand look like this, and so do files changed in a break-in.'
					. self::fork_record_html($w['record']);
			}
			$button = function (string $label, string $action, array $more = array()) use ($post_url, $token, $name): string {
				return AdminPage::action_button($label, $post_url, $more + array(
					'hidden' => array('action' => $action, '_csrf_token' => $token, 'package' => $name),
					'class'  => 'btn btn-soft-default',
				));
			};
			$buttons = array();
			if ($w['refusal'] === '') {
				$buttons[] = $button($w['fork'] ? 'Put back my version' : "Put back the backup's copy", 'restored_put_back', array('class' => 'btn btn-primary'));
			}
			if ($w['available']) {
				$buttons[] = $button("Use Joinery's version", 'restored_use_shipped', array(
					'confirm' => "Install Joinery's version of $name and delete the backup's copy? " . ($type === 'plugin' ? 'The records stay. ' : '')
						. 'What was changed in the files of the copy stops working.',
					'confirm_label' => "Use Joinery's version",
				));
			}
			$buttons[] = $button('Discard', 'restored_discard', array(
				'confirm' => "Delete the copy of $name that the restore kept? After that it is only in the backup itself."
					. ($w['here'] ? '' : " The next upgrade installs Joinery's version, where there is one."),
				'confirm_label' => 'Discard',
			));
			$rows .= '<div class="jy-restored-panel__one"><h5>' . $e($name . ($w['version'] !== '' ? ' ' . $w['version'] : '')) . '</h5>'
				. '<div>' . $what . '</div><p>' . $e($state) . ' <span class="jy-restored-panel__when">Restored '
				. $e(LibraryFunctions::convert_time(gmdate('Y-m-d H:i:s', $w['since']), 'UTC', SessionControl::get_instance()->get_timezone(), 'M j, Y g:i A')) . '</span></p>'
				. ($w['refusal'] !== '' ? '<p>' . $e($w['refusal']) . '</p>' : '')
				. '<div class="jy-restored-panel__buttons">' . implode(' ', $buttons) . '</div></div>';
		}
		return '<div class="jy-restored-panel" role="status">'
			. '<style>'
			. '.jy-restored-panel{margin:1rem 0;padding:1rem 1.2rem;border:2px solid #2563eb;border-radius:6px;background:#eff6ff;color:#1e3a8a}'
			. '.jy-restored-panel h4{margin:0 0 .5rem;color:#1e40af}'
			. '.jy-restored-panel h5{margin:0 0 .25rem;font-size:1rem;color:#1e40af}'
			. '.jy-restored-panel p{margin:.25rem 0}'
			. '.jy-restored-panel__one{margin-top:.9rem;padding-top:.9rem;border-top:1px solid #bfdbfe}'
			. '.jy-restored-panel__when{white-space:nowrap}'
			. '.jy-restored-panel__buttons{margin-top:.5rem;display:flex;flex-wrap:wrap;gap:.5rem}'
			. '</style>'
			. '<h4>From your backup</h4>'
			. '<p>A restore brings back your data and keeps this server\'s own code. It kept ' . ($type === 'theme' ? 'these themes' : 'these plugins')
			. ' from the backup for you to decide about. Nothing in them runs until you put one back.</p>'
			. '<p>Nobody can tell from a backup whether files in it are as you left them. If you are restoring after a break-in, '
			. 'put back only what you have looked at, or install it again from your own copy.</p>'
			. $rows . '</div>';
	}

	/**
	 * The three answers, for the pages' logic.
	 *
	 * @param array $input The POST: action, package, _csrf_token
	 * @return array{message:string, request_id:string, replace_panel:?array}
	 * @throws Exception with the sentence for the operator
	 */
	public static function answerRestored(string $type, array $input, int $user_id): array {
		if (!(new FormWriterV2HTML5(self::RESTORED_FORM_ID))->validateCSRF($input)) {
			throw new Exception('Invalid or expired request token. Please try again.');
		}
		$name = (string)($input['package'] ?? '');
		$out = array('message' => '', 'request_id' => '', 'replace_panel' => null);
		switch ((string)($input['action'] ?? '')) {
			case 'restored_put_back':
				$put = self::putBack($type, $name, $user_id);
				if ($put['outcome'] === 'pending_replace') {
					$why = '';
					$out['replace_panel'] = self::pending($type, $put['staged_dir'], $why);
					if ($out['replace_panel'] === null) {
						throw new Exception($why);
					}
				} else {
					$out['request_id'] = $put['request_id'];
					$out['message'] = "Root is asked to check the copy of '$name' from your backup and install it.";
				}
				return $out;
			case 'restored_use_shipped':
				RestoredPackages::choose($type, $name);
				$out['request_id'] = RootRequest::submit($type === 'theme' ? 'install_theme' : 'install_plugin', array('name' => $name), $user_id);
				$out['message'] = "Joinery's version of '$name' is queued for installation. The backup's copy goes once it is in place.";
				return $out;
			case 'restored_discard':
				RestoredPackages::discard($type, $name);
				$out['message'] = "The copy of '$name' that the restore kept is deleted.";
				return $out;
		}
		throw new Exception('Invalid action.');
	}

	/**
	 * What a local fork started from, for the line under its badge: the
	 * sentence, then how many files differ, opening to their names. Every
	 * value is escaped here; the result is HTML.
	 *
	 * @param array $record ForkRecord::of()'s answer, with the differences
	 */
	public static function fork_record_html(array $record): string {
		$e = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
		$why = empty($record['known']) ? (string)($record['reason'] ?? '') : '';
		$html = '<br><small class="text-muted"' . ($why !== '' ? ' title="' . $e($why) . '"' : '') . '>'
			. $e(ForkRecord::sentence($record)) . '</small>';
		$counts = ForkRecord::counts($record);
		if ($counts === '') {
			return $html;
		}
		$lists = '';
		foreach (array('changed' => 'Changed', 'added' => 'Added', 'removed' => 'Removed', 'not_read' => 'Not read') as $key => $label) {
			$paths = (array)($record[$key] ?? array());
			if ($paths !== array()) {
				$lists .= '<div><strong>' . $label . '</strong><br>' . implode('<br>', array_map($e, $paths)) . '</div>';
			}
		}
		if ($lists === '') {
			return $html . '<br><small class="text-muted">' . $e($counts) . '</small>';
		}
		return $html . '<details><summary><small class="text-muted">' . $e($counts) . '</small></summary>'
			. '<small style="display:block;max-height:14rem;overflow:auto;">' . $lists . '</small></details>';
	}

	/**
	 * The security fixes a local fork lacks, for the line under its badge:
	 * each fix its source lists that its own manifest does not, nothing when
	 * there is none, and "not known" (the reason on hover) when the site
	 * cannot tell. Every value is escaped here; the result is HTML.
	 *
	 * @param array  $lacks ForkRecord::lacks()'s answer
	 * @param string $type  'plugin' or 'theme'
	 */
	public static function fork_security_html(array $lacks, string $type): string {
		$e = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
		if (empty($lacks['known'])) {
			$why = (string)($lacks['reason'] ?? '');
			return '<br><small class="text-muted"' . ($why !== '' ? ' title="' . $e($why) . '"' : '') . '>'
				. 'Security fixes this copy does not list: not known</small>';
		}
		$missing = (array)($lacks['missing'] ?? array());
		if ($missing === array()) {
			return '';
		}
		$html = '<br><small><strong>Security fixes published for this ' . ($type === 'theme' ? 'theme' : 'plugin')
			. ' that this copy does not list:</strong>';
		foreach ($missing as $version => $line) {
			$html .= '<br>' . $e($version . ', ' . $line);
		}
		return $html . '</small>';
	}
}
