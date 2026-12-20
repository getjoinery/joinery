<?php
/**
 * RecoveryKeySetupPanel — the one rendering of backup recovery key setup.
 *
 * Setup is a four-state machine (nothing set / a value that cannot be read /
 * set but unproven / proven), and each state has exactly one thing the operator
 * should do next. Every surface that offers the setup renders it from here, so
 * a second copy of the box cannot grow a different explanation, a different
 * button, or — the one that matters — a weaker gate.
 *
 * The default path is one screen: the keypair is made in the browser (the
 * private half never touches the server or the network), the operator puts it
 * in their password manager, and then pastes it back to prove the saved copy
 * works. One button saves and verifies: the page calls backup_recovery_save,
 * opens the challenge the server sealed to what it actually STORED, and
 * records the proof with backup_recovery_prove. Pasting the key back from
 * storage is the confirmation — proving it with the copy still on screen would
 * pass for someone who closed the tab without saving anything, and every
 * backup afterwards would be sealed to a key that exists nowhere.
 *
 * The unproven state remains as the fallback screen: a session that died
 * between save and proof lands there and finishes the same ceremony.
 *
 * @version 2.10 - while a change waits, the verified line and the rotation text name the key backups still seal to
 * @version 2.9 - pending_change_notice() is public, so the Backups page's recovery key line shows it too (that page
 *   draws no panel for a verified key)
 * @version 2.8 - a verified key root has not recorded yet says backups still seal to the previous key until
 *   the change is confirmed with it (BackupRecoveryKey::public_key() is root's record)
 * @version 2.7 - its config is the JSON block #rr-panel-config, not an inline script
 * @version 2.6 - the rotation box says restores wait for the change to be confirmed with the current key
 * @version 2.5 - loads vault-crypto.js, whose X-Wing the ceremony runs on (post_quantum_sealing WP2)
 * @version 2.4 - the command-line proof command comes from BackupRecoveryKey::cli_unseal_command()
 * @version 2.3 - Rotate key asks whether the current key could have been seen, where an encrypted data
 *                root is sealed to it (here, or on the servers a management node hosts), and says what to
 *                re-encrypt and what the old key still opens (D8)
 * @version 2.2 - the proven state carries an Actions menu, and Rotate key walks the
 *                same generate-and-verify ceremony with the save marked as a rotation;
 *                the next backup run then starts a fresh chain sealed to the new key
 * @version 2.1 - the by-hand fold is gone: generate-in-browser is the one
 *                setup path, with a plain line for a browser that cannot
 * @version 2.0 - one-screen setup: paste-back replaces the confirm checkbox and
 *                the separate verify visit; the public key is never shown on the
 *                generate path (it rides the API call)
 * @version 1.0
 */

require_once(PathHelper::getIncludePath('includes/BackupRecoveryKey.php'));

class RecoveryKeySetupPanel {

	/**
	 * Render the outstanding step for the current state.
	 *
	 * @param object $page    Anything with getFormWriter() — AdminPage or PublicPage.
	 * @param array  $options {
	 *   @type array $state  Pre-read setup_state(), when the page already has it.
	 * }
	 */
	public static function render($page, array $options = array()): void {
		$state = $options['state'] ?? BackupRecoveryKey::setup_state();

		switch ($state['state']) {
			case 'unconfigured':
			case 'invalid':
				self::renderSetup($page, $state);
				return;
			case 'unproven':
				self::renderProve($page, $state);
				return;
			default:
				if (!empty($_GET['rotate_recovery'])) {
					self::renderRotate($page, $state);
					return;
				}
				self::renderReady($state);
		}
	}

	/**
	 * Nothing usable is configured: make a keypair, save the private half, and
	 * paste it back to prove the saved copy works — all on this screen.
	 */
	private static function renderSetup($page, array $state, bool $rotate = false): void {
		if (!$rotate && $state['state'] === 'invalid') {
			echo '<div class="alert alert-danger">' . htmlspecialchars($state['error']) . '</div>';
		}

		if (!$rotate) {
			echo '<p>Backups are encrypted, and this one key opens them.</p>';
		}

		// Generation happens in the page. The button starts hidden and the
		// script reveals it once it has confirmed this browser can actually do
		// X25519 — an enabled button that fails on click is worse than one that
		// was never offered, on the page whose whole job is recovery.
		echo '<div id="rk-gen-box" hidden>';
		echo '<button type="button" id="rk-generate" class="btn btn-primary">Generate a recovery key</button>';
		echo '<p class="text-muted small mt-2 mb-0">Made in this browser. It is never sent anywhere '
		   . '— not to this site, not to Joinery.</p>';
		echo '</div>';

		echo '<div id="rk-gen-result" hidden>';
		echo '<div class="alert alert-warning mt-2"><strong>Save this now — it is shown once.</strong> '
		   . 'This is the only copy; without it these backups cannot be opened.</div>';
		echo '<label for="rk-generated-private" class="form-label"><strong>Your recovery key</strong></label>';
		echo '<textarea id="rk-generated-private" class="form-control" rows="2" readonly '
		   . 'spellcheck="false" autocomplete="off"></textarea>';
		echo '<div class="mt-2">';
		echo '<button type="button" id="rk-copy" class="btn btn-sm btn-primary">Copy</button> ';
		echo '<a id="rk-download" class="btn btn-sm btn-outline-secondary" download="recovery.key" href="#">'
		   . 'Download recovery.key</a>';
		echo ' <span id="rk-gen-status" class="small"></span>';
		echo '</div>';

		// The possession ceremony, inline. The script refuses a paste that does
		// not match the key above, then proves the pasted copy against the
		// challenge the server seals to what it stored.
		echo '<hr class="mt-3">';
		echo '<label for="rk-paste-back" class="form-label"><strong>Now paste it back</strong></label>';
		echo '<p class="text-muted small mb-1">From your password manager — that is the copy that has to '
		   . 'work in a disaster.</p>';
		echo '<input type="password" id="rk-paste-back" class="form-control" autocomplete="off" spellcheck="false">';
		echo '<div class="mt-2">';
		echo '<button type="button" id="rk-save" class="btn btn-primary">Save and verify</button>';
		echo ' <span id="rk-save-status" class="small"></span>';
		echo '</div>';
		echo '</div>';

		// Revealed by the script only when the probe fails, so a browser that
		// cannot make the key says so instead of showing a heading over nothing.
		echo '<p id="rk-no-crypto" class="text-muted small" hidden>This browser cannot generate the key '
		   . '— open this page in a current browser (Chrome, Firefox, Safari, Edge).</p>';

		self::emitScript(array('generator' => array(
			'buttonId'     => 'rk-generate',
			'boxId'        => 'rk-gen-box',
			'resultId'     => 'rk-gen-result',
			'privateOutId' => 'rk-generated-private',
			'copyButtonId' => 'rk-copy',
			'downloadId'   => 'rk-download',
			'statusId'     => 'rk-gen-status',
			'pasteId'      => 'rk-paste-back',
			'saveId'       => 'rk-save',
			'saveStatusId' => 'rk-save-status',
			'noCryptoId'   => 'rk-no-crypto',
			'rotate'       => $rotate,
			'cancelId'     => $rotate ? 'rk-keep-current' : null,
		)));
	}

	/**
	 * Deliberate rotation of a proven key: the same generate-and-verify ceremony,
	 * entered from the Actions menu, with the save marked as a rotation so
	 * set_public_key() accepts it. What makes rotation safe to offer this way:
	 * the old chains stay openable with the old private key (each chain's data
	 * key was sealed at chain start and never changes), nothing seals to the new
	 * key until it is proven, and the next run starts a fresh chain
	 * (BackupChain::should_start_new, recovery_rotated).
	 */
	private static function renderRotate($page, array $state): void {
		// The key in use is root's record while an earlier change still waits.
		$current_full = (string)BackupRecoveryKey::key_report()['fingerprint'];
		$current = substr($current_full, 0, 16);
		echo '<div class="alert alert-warning">';
		echo '<strong>Rotating the recovery key.</strong> Backups already made stay openable only with the '
		   . 'current key (' . htmlspecialchars($current) . '…) — keep that private key until '
		   . 'every chain sealed to it has been retired. Once the new key is verified and the change is '
		   . 'confirmed with the current key, every backup from then on seals to it, starting with a fresh '
		   . 'chain on the next run.';
		// Restores and copies are approved with the key this machine's agent
		// recorded as root, so the change has to be confirmed with the current
		// key (agent 1.116.0, the rekey approval scope).
		echo '<p class="mt-2 mb-0"><strong>Backups, restores and copies wait for the change to be confirmed.</strong> This machine\'s '
		   . 'agent approves restores only with the key it recorded, and backups are sealed to that key too, so a key written '
		   . 'into this site\'s database by anyone else is never one a backup is sealed to. Once the new key is verified, this page asks you to confirm '
		   . 'the change with the current key; keep it to hand. If the current key is lost, restores and copies of this site '
		   . 'need root at this machine (<code>joinery-agent recovery-key accept</code>) until the new key is accepted there.</p>';
		// An encrypted data root sealed to this key (D8): its break-glass copy
		// is sealed again to the new key on its own; the question is whether
		// the old key could have been seen.
		$data_root = DataRootStatus::read();
		$hosted = class_exists('DataRootEscrowSync') ? DataRootEscrowSync::sealing_counts() : array('sealed' => array(), 'behind' => array());
		$hosted_n = count($hosted['sealed']) + count($hosted['behind']);
		if (DataRootStatus::sealed_to($data_root, $current_full) === 'this_site' || $hosted_n > 0) {
			echo '<p class="mt-2 mb-0"><strong>Could someone else have seen the current key?</strong> '
			   . ($hosted_n > 0 ? 'The ' . $hosted_n . ' encrypted server' . ($hosted_n === 1 ? '' : 's') . ' this management node hosts '
				   . ($hosted_n === 1 ? 'is' : 'are') : 'This server\'s encrypted data root is')
			   . ' sealed to it, and each seals its break-glass copy to the new key on its own, within minutes. If the key '
			   . 'could have been seen, also re-encrypt ' . ($hosted_n > 0 ? 'each one under a new key, from its node page, one at a time'
				   : 'the data root under a new key, from its line above, once the new key is verified')
			   . ': otherwise an old copy of the break-glass box, in a backup of the root disk, still opens it. Even then the '
			   . 'old key still opens backups made before this rotation, and the provider\'s own disk backups taken before '
			   . 'the re-encryption, until they age out.</p>';
		}
		echo '</div>';
		self::renderSetup($page, $state, true);
		// True only until Save and verify is clicked — the script hides this the
		// moment the save starts, because from then on the old key is replaced
		// and the honest exit is finishing (or redoing) the ceremony.
		echo '<p class="mt-2 mb-0" id="rk-keep-current"><a class="small" href="'
		   . htmlspecialchars(strtok($_SERVER['REQUEST_URI'] ?? '', '?'))
		   . '">Keep the current key</a></p>';
	}

	/**
	 * A key is saved but unproven: open the challenge with the copy that was
	 * saved. Nothing is sealed to the key until this succeeds.
	 */
	private static function renderProve($page, array $state): void {
		echo '<p>Key ' . htmlspecialchars($state['fingerprint']) . '… is saved but not yet verified. '
		   . 'Nothing is sealed to it until it is: a mistyped key would seal happily and produce backups '
		   . 'nobody could ever open.</p>';

		echo '<label for="rk-privkey" class="form-label"><strong>Paste your recovery key</strong></label>';
		echo '<p class="text-muted small mb-1">It is used in your browser and never sent anywhere.</p>';
		echo '<input type="password" id="rk-privkey" class="form-control" autocomplete="off" spellcheck="false">';
		echo '<button type="button" id="rk-open" class="btn btn-primary btn-sm mt-2">Verify</button>';
		echo '<div id="rk-status" class="small mt-2"></div>';

		// The ceremony's form: the script fills the recovered proof and submits.
		$fw = $page->getFormWriter('recovery_proof_form');
		$fw->begin_form();
		$fw->hiddeninput('action', '', array('value' => 'verify_recovery_key'));
		$fw->hiddeninput('recovery_proof', '', array('value' => '', 'id' => 'rk-proof'));
		$fw->end_form();

		echo '<details class="mt-2"><summary class="small">Or verify at the command line</summary>';
		echo '<pre class="border rounded p-2 small mt-2">'
		   . htmlspecialchars(BackupRecoveryKey::cli_unseal_command('~/recovery.key')) . '</pre>';
		$fw3 = $page->getFormWriter('recovery_cli_proof_form');
		$fw3->begin_form();
		$fw3->hiddeninput('action', '', array('value' => 'verify_recovery_key', 'id' => 'rk-cli-action'));
		$fw3->textinput('recovery_proof', 'The sentence it prints',
			array('autocomplete' => 'off', 'id' => 'rk-cli-proof'));
		$fw3->submitbutton('btn_verify_recovery', 'Verify');
		$fw3->end_form();
		echo '</details>';

		self::emitScript(array('ceremony' => array(
			'keyInputId' => 'rk-privkey',
			'buttonId'   => 'rk-open',
			'statusId'   => 'rk-status',
			'proofId'    => 'rk-proof',
			'challenge'  => BackupRecoveryKey::browser_challenge(),
			'publicKey'  => base64_encode(BackupRecoveryKey::parse_public_key()),
			'infoPrefix' => BackupRecoveryKey::BROWSER_INFO,
		)));

		$fw2 = $page->getFormWriter('recovery_clear_form');
		$fw2->begin_form();
		$fw2->hiddeninput('action', '', array('value' => 'clear_recovery_key'));
		$fw2->submitbutton('btn_clear_recovery', 'Use a different key',
			array('class' => 'btn btn-sm btn-outline-secondary mt-2'));
		$fw2->end_form();
	}

	/**
	 * The warning shown while a verified key waits for root to record it: root's
	 * record is still the previous key, and backups seal to it
	 * (BackupRecoveryKey::public_key()) until the change is confirmed. Empty
	 * when no change is waiting. Every surface that calls the key verified
	 * shows it, so none reads as backups having moved to the new key.
	 *
	 * @param string $new_fpr Short fingerprint of the key in the site's settings.
	 */
	public static function pending_change_notice(string $new_fpr): string {
		if (!BackupRecoveryKey::pending_change()) {
			return '';
		}
		$record = BackupRecoveryKey::root_record();
		return '<div class="alert alert-warning"><strong>Backups still seal to your previous key</strong> ('
		   . htmlspecialchars(substr((string)$record['fingerprint'], 0, 16)) . '…) until you confirm the change to key '
		   . htmlspecialchars($new_fpr) . '… with that previous key, where this page asks for it. If you no '
		   . 'longer have the previous key, the change needs root at this machine '
		   . '(<code>joinery-agent recovery-key accept</code>).</div>';
	}

	/** Proven — say so, with the deliberate actions in a menu. */
	private static function renderReady(array $state): void {
		echo self::pending_change_notice($state['fingerprint']);
		echo '<div class="d-flex align-items-start justify-content-between">';
		echo '<div>';
		echo '<p class="mb-1"><strong>Verified.</strong> Key ' . htmlspecialchars($state['fingerprint'])
		   . (BackupRecoveryKey::pending_change()
			   ? '… opens the backups made after the change to it is confirmed.</p>'
			   : '… opens every backup this site makes.</p>');
		echo '<p class="text-muted small mb-0">Re-check it any time from '
		   . '<a href="/admin/admin_recovery_readiness">Recovery Readiness</a>.</p>';
		echo '</div>';
		echo '<div class="dropdown">';
		echo '<button class="btn btn-soft-default btn-sm dropdown-toggle" type="button" data-toggle="dropdown" '
		   . 'aria-haspopup="true" aria-expanded="false">Actions</button>';
		echo '<div class="dropdown-menu dropdown-menu-end py-0">';
		echo '<a href="?rotate_recovery=1" class="dropdown-item">Rotate key&hellip;</a>';
		echo '<a href="/admin/admin_recovery_readiness" class="dropdown-item">Verify it again</a>';
		echo '</div></div></div>';
	}

	/**
	 * Load the shared script and hand it this panel's element ids, as the
	 * JSON block #rr-panel-config (no inline script); recovery-readiness.js
	 * attaches whichever config it holds on DOMContentLoaded.
	 */
	private static function emitScript(array $config): void {
		echo VaultCrypto::browserScriptTag();
		echo '<script defer src="/assets/js/recovery-readiness.js?v='
		   . (@filemtime(PathHelper::getIncludePath('assets/js/recovery-readiness.js')) ?: '1') . '"></script>';
		echo '<script type="application/json" id="rr-panel-config">' . json_encode($config,
			JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) . '</script>';
	}
}
