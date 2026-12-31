<?php
/**
 * The one path that writes a setting.
 *
 * Every settings page posts through here, so the rules a value is held to no
 * longer depend on which page it arrived from. What may be written comes from
 * the declarations (SettingsDeclarations), not from the rows that happen to
 * exist and not from the fields the page happened to draw.
 *
 * What it enforces:
 *
 *   - Scope. Only declared, non-`managed` names inside the caller's scope. An
 *     undeclared name is a manifest bug and is reported as one.
 *   - Validation. The declared `validation` rule array, run through
 *     FormWriterV2Base::validate() — the platform's validator, unchanged.
 *   - Credentials. A `secret` never carries its stored value into the page.
 *     A stored one is drawn locked and is not submitted until Reset unlocks
 *     it; one that arrives blank removes the value, one with text replaces it
 *     (FormWriterV2Base::process_secretinput()).
 *   - The level. A setting that says where a stored credential, or the site's
 *     mail, is sent declares `access_class`, and changes at that class's write
 *     level whatever the page asks for.
 *   - The vault gate. A change to a `vault_gated` name needs an open unlock
 *     window; everything else on the page still saves, and the caller is told
 *     what was held back.
 *   - No no-op writes. The settings forms post every field on the page, so
 *     writing unchanged values would re-stamp stg_update_time on a hundred-odd
 *     rows and destroy the only record of when a value actually changed.
 *
 * ── Shadow mode ────────────────────────────────────────────────────────────
 *
 * With ENFORCE_SCOPE off, the writer behaves exactly like the loops it
 * replaces — including creating a row for a submitted name that has none — and
 * logs what it *would* have refused. That log is the evidence for turning
 * enforcement on: the set of names a settings page can submit is not literal in
 * its source (the Email tab builds its fields from each provider's
 * getSettingsFields(), mailbox from the active inbound provider), so no static
 * sweep can answer the question. Exercising the pages can.
 *
 * Enforcement is a constant rather than a setting: a setting that governs
 * settings writes is a circularity nobody wants to debug at 2am. Rollback is
 * reverting the constant.
 *
 * @version 1.14 - a setting declared step_up is saved only with a fresh second-factor confirmation
 * @version 1.13 - mayChange(): a setting's declared access_class holds here, and a test's signed-in person is asked like a visitor
 * @version 1.12 - numberError() is public: the field says so under a stored value that is no number (B544)
 * @version 1.11 - a number setting takes a number only, whatever rules it declares: '3 months' was saved, and read as 3
 * @version 1.10 - a refused save is kept for the page that answers it (keepTyped(), typed()): it drew the stored values
 *   again, and everything typed was gone
 * @version 1.9 - a name carried only in the page's address is not part of a save (fromAddressOnly()): Save on a page
 *                opened at ?name=value wrote that value, or reported the name as a refused field. posted() is for a
 *                page that changes a value before it saves (reviewer2 B5)
 * @version 1.8 - heldForUnlock(): whether a change to a name waits on the acting user's vault, the one rule the
 *   writer and the settings page both read; the page draws such a field locked
 * @version 1.7 - a refused or vault-blocked setting is named by its label
 * @version 1.6 - a user setting saves only an existing user's id, or nothing
 * @version 1.5 - a credential (a `secret` setting) changes only at SECRET_WRITE_PERMISSION; a web save
 *   below it is refused, naming the field
 * @version 1.4 - a secret is compared by what it holds (stored sealed; Setting::openStored()); an active
 *   sandboxed plugin's settings are writable like an active native plugin's
 * @version 1.3 - a setting's declared clearsPages leave the static page cache when it changes
 * @changelog 1.2 - secrets go through FormWriterV2Base::process_secretinput(): absent keeps, blank
 *   removes, text replaces; the Clear checkbox and kept_secrets are gone
 * @changelog 1.1
 */
class SettingsWriter {

	/**
	 * Refuse to write undeclared names, instead of writing them and logging.
	 *
	 * On since 2026-07-26. Shadow mode ran clean across all six settings pages
	 * — General, Email, Plugin Settings, Payment Settings, the mailbox settings
	 * tab and Cloud Storage — with every stored row declared. Rollback is
	 * setting this back to false; nothing else changes with it.
	 */
	const ENFORCE_SCOPE = true;

	/**
	 * The level that may set, replace or remove a credential: keys are 10 to read
	 * and change (spec declared_permissions 3.1). A gateway secret replaced by
	 * someone below it would send the site's payments or mail elsewhere.
	 */
	const SECRET_WRITE_PERMISSION = 10;

	/** Whether this request may change a credential. */
	public static function maySetSecrets(): bool {
		return self::isServersOwn() || Access::permits(self::SECRET_WRITE_PERMISSION);
	}

	/** Whether this request may change this setting (SettingsDeclarations::writeLevel()). */
	public static function mayChange(string $name): bool {
		$level = SettingsDeclarations::writeLevel($name);
		return $level === 0 || self::isServersOwn() || Access::permits($level);
	}

	/**
	 * CLI, cron and scheduled tasks have no session and are the server's own.
	 * A test that signs a person in asks for that person.
	 */
	private static function isServersOwn(): bool {
		return PHP_SAPI === 'cli' && !(Access::$check_cli_persons && SessionControl::get_instance()->get_user_id());
	}

	/** @var array<string,string> setting name => what a save refused in this request was given */
	private static $typed = array();

	/**
	 * Keep what a refused save was given, so the page that answers the request
	 * draws that in place of the stored values (SettingsFieldRenderer).
	 * write() does this when it refuses; a page that refuses before it calls
	 * write() does it itself. A credential is never kept.
	 */
	public static function keepTyped(array $input): void {
		foreach ($input as $name => $value) {
			if (!is_string($name) || !is_scalar($value) || self::fromAddressOnly($name, $value, $_GET, $_POST)) continue;
			$declaration = SettingsDeclarations::get($name);
			if ($declaration === null || !empty($declaration['managed']) || SettingsDeclarations::isSecret($name)
				|| ($declaration['type'] ?? '') === 'password') continue;
			self::$typed[$name] = (string)$value;
		}
	}

	/** What the save refused in this request was given for a setting, or null. */
	public static function typed(string $name): ?string {
		return self::$typed[$name] ?? null;
	}

	/**
	 * Write the declared settings found in a submitted request.
	 *
	 * @param array $input   The submitted values (POST).
	 * @param array $options {
	 *   @type string      $page   Page identifier, for the refusal log and message. Required.
	 *   @type string|null $source Restrict to 'core' or one plugin name. Null allows both.
	 *   @type array|null  $names  Restrict to this explicit name list. Null means "anything in scope".
	 * }
	 * @return array {
	 *   @type string[] $written       Names whose stored value changed.
	 *   @type string[] $refused       Submitted names that are not writable settings.
	 *   @type string[] $vault_blocked Names held back for want of an unlock window.
	 *   @type array    $errors        name => list of validation messages.
	 *   @type bool     $step_up_required The errors are for want of a confirmation
	 *                                 (step_up settings); absent otherwise.
	 *   @type string[] $cleared_secrets Secrets removed: the field was unlocked and came back blank.
	 * }
	 */
	public static function write(array $input, array $options = array()): array {
		require_once(PathHelper::getIncludePath('data/settings_class.php'));
		require_once(PathHelper::getIncludePath('includes/SettingsDeclarations.php'));
		require_once(PathHelper::getIncludePath('includes/VaultGatedSettings.php'));
		require_once(PathHelper::getIncludePath('includes/VaultUnlock.php'));
		require_once(PathHelper::getIncludePath('data/user_encryption_vaults_class.php'));

		self::$typed = array();
		$page   = (string)($options['page'] ?? 'unknown');
		$source = $options['source'] ?? null;
		$names  = isset($options['names']) && is_array($options['names'])
			? array_flip($options['names'])
			: null;

		$result = array(
			'written'         => array(),
			'refused'         => array(),
			'vault_blocked'   => array(),
			'errors'          => array(),
			'cleared_secrets' => array(),
		);

		// ── 1. Decide what this request is allowed to write ──────────────────
		//
		// Two different refusals, with two different histories.
		//
		// *Out of scope* — a name belonging to core or to another plugin when
		// the caller named one source. The Plugin Settings tab has always
		// enforced this, and it is what stops a crafted post reaching a
		// sibling's rows. It is enforced unconditionally.
		//
		// *Undeclared* — a name no manifest describes, or one marked `managed`.
		// This is the new rule, and it is the one shadow mode measures before
		// it bites: the set of names a settings page can submit is not literal
		// in its source, so the log is the only honest inventory.
		$candidates  = array();   // name => submitted value
		$undeclared  = array();   // relaxed while ENFORCE_SCOPE is off
		foreach ($input as $name => $value) {
			if (!is_string($name)) continue;

			// Form and request plumbing shares this POST and is never a setting.
			if (Setting::isReservedName($name)) continue;

			// A form saves what it posted, never what is in the page's address.
			// The pages hand over the address and the body merged, and a form
			// posts back to the address it was opened at, so a name carried
			// only there (a link someone was sent, a page's own filter) would
			// be saved, or reported as a refused field, by pressing Save.
			if (self::fromAddressOnly($name, $value, $_GET, $_POST)) continue;

			$declaration = SettingsDeclarations::get($name);

			// A machine-written value is never editable from a form, however
			// the request got here.
			if ($declaration === null || !empty($declaration['managed'])) {
				$result['refused'][] = $name;
				$undeclared[$name] = $value;
				continue;
			}
			// A deactivated plugin's rows persist but are not writable.
			if ($declaration['_source'] !== 'core' && !PluginHelper::isActiveOfEitherKind($declaration['_source'])) {
				$result['refused'][] = $name;
				continue;
			}
			// A source may mirror a group declared elsewhere, so a name outside
			// the source is in scope when it belongs to a mirrored group. It is
			// the same field shown in a second place, and a field that renders
			// but cannot save is worse than one that never rendered.
			if ($source !== null && $declaration['_source'] !== $source
					&& !in_array($declaration['_group'], self::mirroredGroups($source), true)) {
				$result['refused'][] = $name;
				continue;
			}
			if ($names !== null && !isset($names[$name])) {
				$result['refused'][] = $name;
				continue;
			}

			// Whitespace at either end of a single-line value is a paste
			// artifact, never intent: a username saved with a leading space
			// reads fine on the page and then fails authentication at send
			// time. Multi-line types keep their shape.
			if (is_string($value) && !in_array($declaration['type'] ?? '', array('textarea', 'code'), true)) {
				$value = trim($value);
			}

			$candidates[$name] = $value;
		}

		if (!empty($result['refused'])) {
			self::reportRefusals($page, $result['refused']);
		}

		// Shadow mode: an undeclared name is logged but still written, so
		// landing the writer cannot change what a save does before the log says
		// it is safe.
		//
		// Only for an unscoped save, though. A caller that names a source — the
		// Plugin Settings tab, the two plugin pages — already wrote nothing but
		// its own declarations, so relaxing here would not preserve behaviour,
		// it would undo a boundary that was already holding. Shadow mode
		// measures the pages that auto-created; it does not loosen the ones
		// that never did.
		if (!self::ENFORCE_SCOPE && $source === null && $names === null) {
			foreach ($undeclared as $name => $value) {
				$candidates[$name] = $value;
			}
		}

		if (empty($candidates)) {
			return $result;
		}

		// ── 2. Narrow to what actually changed ───────────────────────────────
		// A settings form posts every field on the page, so most of a save is
		// values re-submitted unchanged. Those are neither written nor
		// validated: validating them would let one stored value that predates
		// its rule veto every save on the page, and the admin would have no way
		// to tell which field was blocking — that failure is invisible and has
		// happened here before.
		$existing = new MultiSetting(array(), NULL, NULL, NULL, NULL);
		$existing->load();

		$stored = array();
		foreach ($existing as $row) {
			$stored[$row->get('stg_name')] = $row;
		}

		$changes = array();
		$key_refusals = array();
		foreach ($candidates as $name => $value) {
			$current = isset($stored[$name]) ? (string)$stored[$name]->get('stg_value') : null;
			// A secret is stored sealed: what counts is what it holds, the
			// value the page was drawn from (Globalvars::get_setting()). One
			// that can no longer be opened holds nothing.
			if ($current !== null && SettingsDeclarations::isSecret($name)) {
				$current = Setting::openStored($name, $current) ?? '';
			}

			// A credential with something stored is drawn locked, and a locked
			// field is not submitted, so one that arrives was unlocked on purpose
			// (FormWriterV2Base::process_secretinput()): blank removes, text
			// replaces. A blank one with nothing stored writes nothing.
			if (SettingsDeclarations::isSecret($name)) {
				list($action, $secret) = FormWriterV2Base::process_secretinput(
					array($name => $value), $name, $current !== null && $current !== '');
				if ($action === FormWriterV2Base::SECRET_KEEP) continue;
				if (!self::maySetSecrets()) {
					$key_refusals[$name] = array('Only a level ' . self::SECRET_WRITE_PERMISSION
						. ' admin may change this credential. Nothing was saved.');
					continue;
				}
				if ($action === FormWriterV2Base::SECRET_CLEAR) {
					$result['cleared_secrets'][] = $name;
					$changes[$name] = '';
					continue;
				}
				$value = $secret;
			}

			if ($current !== null && (string)$value === $current) continue;

			if (!self::mayChange($name)) {
				$key_refusals[$name] = array('Only a level ' . SettingsDeclarations::writeLevel($name)
					. ' admin may change this. Nothing was saved.');
				continue;
			}

			$changes[$name] = $value;
		}

		// A field above this person's level refuses the whole save: dropping just it
		// would report the rest as saved and hide the field that was posted.
		if (!empty($key_refusals)) {
			$result['errors'] = $key_refusals;
			self::keepTyped($input);
			return $result;
		}

		if (empty($changes)) {
			return $result;
		}

		// A setting the sign-in protections hang on (step_up) is confirmed first,
		// and asked before anything is stored: with passkeys switched off, an
		// account that has nothing else would owe no confirmation at all.
		$confirm = array_filter(array_keys($changes), array('SettingsDeclarations', 'needsStepUp'));
		if ($confirm && !self::isServersOwn() && SessionControl::get_instance()->step_up_outstanding(null, 300)) {
			foreach ($confirm as $name) {
				$result['errors'][$name] = array('Confirm it is you, then save again. Nothing was saved.');
			}
			$result['step_up_required'] = true;
			self::keepTyped($input);
			return $result;
		}

		// ── 3. Validate the changes against the declared rules ───────────────
		// The rules come from the manifest, not from whatever the page drew, so
		// a page that never registered a field still cannot write past its rule.
		$result['errors'] = self::validate($changes);
		if (!empty($result['errors'])) {
			self::keepTyped($input);
			return $result;
		}

		// ── 4. Write ─────────────────────────────────────────────────────────
		$session    = SessionControl::get_instance();
		$acting_uid = (int)$session->get_user_id();

		foreach ($changes as $name => $value) {
			// Every entry here is a genuine change, which is exactly what the
			// vault gate covers — re-submitting the same value must not demand
			// an unlock.
			if (self::heldForUnlock($name)) {
				$result['vault_blocked'][] = $name;
				continue;
			}

			if (isset($stored[$name])) {
				$row = $stored[$name];
				$row->set('stg_value', $value);
				$row->set('stg_update_time', 'NOW()');
				$row->set('stg_usr_user_id', $acting_uid);
				$row->prepare();
				$row->save();
				$result['written'][] = $name;
				continue;
			}

			// A declared setting whose row is missing — seeded before the
			// declaration existed, or a fresh install that has not seeded yet.
			$new = new Setting(NULL);
			$new->set('stg_name', $name);
			$new->set('stg_value', $value);
			$new->set('stg_usr_user_id', $acting_uid);
			$new->set('stg_group_name', 'general');
			try {
				$new->prepare();
				$new->save();
				$result['written'][] = $name;
			} catch (Exception $e) {
				error_log("SettingsWriter[{$page}]: failed to create '{$name}': " . $e->getMessage());
			}
		}

		SettingsDeclarations::clearPagesFor($result['written']);
		return $result;
	}

	/**
	 * A merged request (address and body) without the names only the address
	 * carries, when a form was posted. For a page that changes a value before
	 * it calls write(): write() tells an address's name by its value, which a
	 * trim or a floor has by then changed. By name alone, so nothing of the
	 * address survives.
	 */
	public static function posted(array $input): array {
		if ($_POST === array()) {
			return $input;
		}
		return array_diff_key($input, array_diff_key($_GET, $_POST));
	}

	/**
	 * Whether a submitted name came from the page's address and not from the
	 * form: the request posted a form, the body does not carry the name, and
	 * the value handed in is the address's. Pure, so the rule can be asserted.
	 *
	 * @param mixed $value The value write() was handed for the name.
	 */
	public static function fromAddressOnly(string $name, $value, array $query, array $body): bool {
		return $body !== array() && !array_key_exists($name, $body)
			&& array_key_exists($name, $query) && $query[$name] === $value;
	}

	/**
	 * Run the declared rules for these names through FormWriter's validator.
	 *
	 * @param array $values name => submitted value
	 * @return array name => list of messages (empty when everything passes)
	 */
	public static function validate(array $values): array {
		// A user setting holds an existing user's id, or nothing; a number
		// setting a number, or nothing (its default).
		$type_errors = array();
		foreach ($values as $name => $value) {
			$declaration = SettingsDeclarations::get($name);
			if (($declaration['type'] ?? '') === 'number' && ($wrong = self::numberError($declaration, $value)) !== null) {
				$type_errors[$name][] = $wrong;
				continue;
			}
			if (($declaration['type'] ?? '') !== 'user' || (string)$value === '' || (string)$value === '0') continue;
			$user = ctype_digit((string)$value) ? new User((int)$value, TRUE) : null;
			if (!$user || !$user->key || $user->get('usr_delete_time')) {
				$type_errors[$name][] = 'Choose a user from the list.';
			}
		}

		$rules = array();
		foreach ($values as $name => $unused) {
			if (isset($type_errors[$name])) continue; // said already
			$declaration = SettingsDeclarations::get($name);
			if ($declaration === null || empty($declaration['validation'])) continue;
			if (!is_array($declaration['validation'])) continue;
			$rules[$name] = array(
				'rules' => $declaration['validation'],
				'label' => $declaration['label'] ?? $name,
			);
		}
		if (empty($rules)) return $type_errors;

		require_once(PathHelper::getIncludePath('includes/FormWriterV2HTML5.php'));
		$validator = new FormWriterV2HTML5('settings_writer', array('csrf' => false));
		foreach ($rules as $name => $spec) {
			$validator->registerValidationField($name, $spec['rules'], $spec['label']);
		}
		$validator->validate($values);
		return array_merge_recursive($type_errors, $validator->getErrors());
	}

	/**
	 * What is wrong with $value for a number setting, or null. Code reads these
	 * with a cast, which makes 3 of "3 months", and a retention window of 3 days
	 * deletes what three months should have kept. A setting takes decimals when
	 * its declared default has them.
	 */
	public static function numberError(array $declaration, $value): ?string {
		$value = is_scalar($value) || $value === null ? trim((string)$value) : 'x';
		$decimals = strpos((string)($declaration['default'] ?? ''), '.') !== false;
		if ($value === '' || preg_match($decimals ? '/^\d+(\.\d+)?$/D' : '/^\d+$/D', $value)) {
			return null;
		}
		return $declaration['validation']['messages']['number'] ?? $declaration['validation']['messages']['pattern']
			?? ($decimals ? 'Enter a number, in digits only.' : 'Enter a whole number, in digits only.');
	}

	/**
	 * Turn a write result into the messages an admin sees.
	 *
	 * A refused name is a manifest bug, not admin error, and saying nothing is
	 * how two years of junk rows went unnoticed. Under shadow mode the refusals
	 * were still written, so they are not reported to the admin — only logged.
	 *
	 * @param array  $result     Return value of write().
	 * @param string $page_regex DisplayMessage page pattern, e.g. '~/admin/admin_settings~'.
	 */
	public static function reportTo(array $result, string $page_regex): void {
		$session = SessionControl::get_instance();

		if (!empty($result['vault_blocked'])) {
			$session->save_message(new DisplayMessage(
				'Unlock your vault to change these protected settings, then save again: '
					. htmlspecialchars(implode(', ', array_map(fn($n) => self::labelOf($n), $result['vault_blocked']))) . '. '
					. 'Other settings were saved.',
				'Unlock required',
				$page_regex,
				DisplayMessage::MESSAGE_WARNING,
				DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
			));
		}

		if (self::ENFORCE_SCOPE && !empty($result['refused'])) {
			$session->save_message(new DisplayMessage(
				'These fields were not saved because no manifest declares them: '
					. htmlspecialchars(implode(', ', $result['refused'])) . '. '
					. 'Declare them in settings.json or the owning plugin.json. '
					. 'Everything else on the page was saved.',
				'Undeclared settings',
				$page_regex,
				DisplayMessage::MESSAGE_WARNING,
				DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
			));
		}

		if (!empty($result['errors'])) {
			$lines = array();
			foreach ($result['errors'] as $name => $messages) {
				$lines[] = self::labelOf($name) . ': ' . implode(' ', (array)$messages);
			}
			$session->save_message(new DisplayMessage(
				htmlspecialchars(implode(' | ', $lines))
					. (!empty($result['step_up_required']) ? ' Confirm at /profile/verify-stepup in another tab, then press Save here.' : ''),
				'Nothing saved',
				$page_regex,
				DisplayMessage::MESSAGE_ERROR,
				DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
			));
		}
	}

	/**
	 * Would a change to this setting, saved now, wait for the acting user to
	 * unlock their vault? True for a vault-gated name when the user has a
	 * vault and no open unlock window. A user with no vault is not held.
	 */
	public static function heldForUnlock(string $name): bool {
		if (!self::isVaultGated($name)) {
			return false;
		}
		$uid = (int)SessionControl::get_instance()->get_user_id();
		if ($uid <= 0 || UserEncryptionVault::loadForUser($uid) === null) {
			return false;
		}
		return !VaultUnlock::isOpen($uid);
	}

	// ── internals ────────────────────────────────────────────────────────────

	/** What an admin sees a setting called: its declared label, else its name. */
	private static function labelOf(string $name): string {
		$declaration = SettingsDeclarations::get($name);
		return (string)($declaration['label'] ?? $name);
	}

	/**
	 * A setting is vault-gated when its declaration says so, or when the owning
	 * plugin lists it in vaultGatedSettings. Both are read until the manifest
	 * flag is the only source.
	 */
	public static function isVaultGated(string $name): bool {
		return SettingsDeclarations::isVaultGated($name) || VaultGatedSettings::isGated($name);
	}

	/** @var array source => group names it mirrors */
	private static $mirrored = array();

	private static function mirroredGroups(string $source): array {
		if (!isset(self::$mirrored[$source])) {
			self::$mirrored[$source] = SettingsDeclarations::mirrorGroupsFor($source);
		}
		return self::$mirrored[$source];
	}

	private static function reportRefusals(string $page, array $names): void {
		$mode = self::ENFORCE_SCOPE ? 'REFUSED' : 'shadow';
		error_log("SettingsWriter[{$page}] {$mode}: undeclared or unwritable setting name(s) submitted: "
			. implode(', ', $names));
	}
}
