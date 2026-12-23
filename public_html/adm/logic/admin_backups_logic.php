<?php
/**
 * admin_backups_logic — the Backups page.
 *
 * Everything a site needs to back itself up lives here: where backups go, what
 * opens them, how many are kept, and what has actually happened. No fleet, no
 * agent — server_manager is a layer on top of this, not a prerequisite for it.
 *
 * @version 1.34 - safety is judged against the site's own backup schedule (BackupNightly::frequency())
 * @version 1.33 - 'cleanup': what clean-ups after either profile's backups have not finished for days (BackupCleanup)
 * @version 1.32 - the verify interval is BackupRunner::verify_every_days(), the one the verification task reads
 * @version 1.31 - a refused settings save draws the form again with what was typed
 * @version 1.30 - a retention box left blank stays blank (the shipped window), and one that is not a whole number is
 *                refused by its declared rule: neither is floored to a one-day window
 * @version 1.29 - an action is taken only from a posted form, and the settings save takes what the form posted, never
 *                a name the page address carried
 * @version 1.28 - an unentitled services_shelf_use says the operator's sentence as its own sentence
 * @version 1.27 - services_shelf_use: store backups in getjoinery's backup storage, enrolled over the site's
 *                getjoinery connection (specs/easy_signup_completion.md WP4)
 * @version 1.26 - verify_recovery_key records the proof as a recovery-key ceremony (BackupRecoveryKey::prove_for, B177)
 * @version 1.25 - download / download_offer: a whole-site backup built here to download (BackupDownload);
 *                ?download=backup sends it, after a fresh second factor
 * @version 1.24 - an approval passes on what the browser worked out for a backup's key box (approval_shared,
 *                approval_public_key)
 * @version 1.23 - data_root_encrypt takes tpm2 'off' from its second form (the key at every boot, never the TPM2
 *                chip), and data_root_tpm2_off stops the chip opening an encrypted data root (B43)
 * @version 1.22 - data_root_encrypt's answer says the services stop again for a few seconds when it finishes (B45)
 * @version 1.21 - data_root_encrypt and data_root_reseal: this server's data root encrypted, and its
 *                 break-glass copy sealed, to this site's recovery key, asked of root (WP4)
 * @version 1.20 - safety: what the site's own backups are missing (BackupSafety::site_warnings, no run off-site
 *                 for two nights, nothing verified for a day past the interval); the verify interval's
 *                 shipped default is BackupSafety's
 * @version 1.19 - a site's first enabled target becomes where its backups go when it is saved (the wizard
 *                 inferred it afterwards as the newest enabled target)
 * @version 1.18 - delete_target refuses with BackupTarget::delete_refusal(): not while new backups go there
 *                 or it still holds backups
 * @version 1.17 - save_target is BackupTargetForm::save(), the one save path every target form shares
 * @version 1.16 - save_target refuses a Linode endpoint that is not the cluster's bare https address, before the provider is asked
 * @version 1.15 - every scope's approve and decline actions reach the one handler through
 *                 ApprovalChallenge::for_action(), so a new scope needs no case label here
 * @version 1.14 - approval answers go through ApprovalChallenge, one handler for every scope
 * @version 1.13 - retention is backup_retention_days, floored at one day, and a managed site saves it with
 *                save_retention; the history lists only backups that still exist, so a run retention
 *                deleted leaves Recent backups
 * @version 1.12 - save_target reads the secret through FormWriterV2Base::process_secretinput() (a stored
 *                one is a locked field; Reset and blank removes it) and keeps the key ID, region and
 *                endpoint the form now shows
 * @version 1.11 - save_target proves an enabled target before saving it (TargetTester 4.0) and refuses
 *                 one that fails, saying why
 * @version 1.10 - objects_status (BackupObjectsStatus::compute()): what each backup holds of the offloaded
 *                 files, what waits on this server for a backup, what is still to copy from the file
 *                 store, and whether the file store and the site's target share an account
 * @version 1.9 - offloaded files (specs/implemented/backup_offloaded_files.md § Verification): the page reads the daily
 *                file-store check (inventory) and who brings a missing file back (objects_source); the
 *                bring_back_objects action starts this site's own Bring them back in the background
 * @version 1.8 - milestones['verify_attempt']: a verify that proved nothing either way (skipped or
 *                refused) and is about a backup no older than the last proof, so the Status box can
 *                say what became of a verify a person started
 * @version 1.7 - verified restorable: milestones['verified'] (the newest run proven restorable) and
 *                ['verify_failed'] (a failure newer than that); 'ceremony' (when the recovery key was
 *                last proven by a person); the verify_backup action starts a level 2 or 3 verify of
 *                the site's own newest backup in the background
 * @version 1.6 - milestones: the newest backup, the newest full backup and the oldest backup still
 *                held, for the Status box
 * @version 1.5 - save_target completes a Backblaze credential through BackupTarget::complete_credentials
 * @version 1.4 - save_target fills a Backblaze target's region and endpoint from Backblaze's own authorize answer
 *                (both forms hide the fields for B2, and S3 signing needs them)
 * @version 1.3 - the history keeps cleaned-up runs visible (include_pruned) so Recent backups can show
 *                whether each backup is still present or has been pruned by retention
 * @version 1.2 - one backup history for all profiles (site + management-node runs), newest first, so the
 *                page shows a single Recent backups list labelled by who initiated each run
 * @version 1.1 - reports whether a management node runs this site's backups (is_managed / manager_url),
 *                so the page can defer targets, schedule and retention to the management node
 * @version 1.0
 */

require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
require_once(PathHelper::getIncludePath('includes/BackupRecoveryKey.php'));
require_once(PathHelper::getIncludePath('includes/BackupRunner.php'));
require_once(PathHelper::getIncludePath('includes/TargetTester.php'));
require_once(PathHelper::getIncludePath('data/backup_targets_class.php'));
require_once(PathHelper::getIncludePath('data/backup_history_class.php'));
require_once(PathHelper::getIncludePath('includes/BackupVerifyLauncher.php'));
require_once(PathHelper::getIncludePath('data/recovery_verifications_class.php'));
require_once(PathHelper::getIncludePath('includes/cloud_storage/CloudStoreInventory.php'));
require_once(PathHelper::getIncludePath('includes/cloud_storage/CloudStoreInventoryPanel.php'));
require_once(PathHelper::getIncludePath('includes/BackupObjectsStatus.php'));
require_once(PathHelper::getIncludePath('includes/BackupObjectRestoreLauncher.php'));

function admin_backups_logic($input = array()) {
	$session = SessionControl::get_instance();

	// The backup built for download, sent as a file. The whole site in one
	// file asks for a fresh second factor, as building it did; the ceremony
	// returns here, and the button is pressed again.
	if ((string)($input['download'] ?? '') === 'backup') {
		$stepup = $session->require_recent_second_factor('/admin/admin_backups#download');
		if ($stepup !== null) {
			return $stepup;
		}
		try {
			BackupDownload::send();
		} catch (BackupDownloadException $e) {
			$session->save_message(new DisplayMessage($e->getMessage(), 'Error', '/admin\/admin_backups/',
				DisplayMessage::MESSAGE_ERROR, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE));
			return LogicResult::redirect('/admin/admin_backups#download');
		}
	}

	$action = (string)($input['action'] ?? '');

	// Every action here changes something, so each is a posted form: a link
	// that names an action does nothing.
	if ($action !== '' && LibraryFunctions::isFormSubmission()) {
		$outcome = _admin_backups_handle($action, $input, $session);
		if ($outcome !== null) {
			return LogicResult::redirect($outcome);
		}
	}

	$targets = new MultiBackupTarget(array('deleted' => false), array('bkt_name' => 'ASC'));
	$targets->load();

	// Everything that has run, whoever initiated it. A site's own runs and a
	// management node's copies of it both seal to this site's recovery key, so they
	// are one history — each row labelled with who ran it. Only backups that
	// still exist: one retention deleted, or one the admin hid, leaves the list.
	// Omitting the profile filter loads every profile.
	$history = new MultiBackupHistory(array('deleted' => false),
		array('bkh_start_time' => 'DESC'), 30, 0);
	$history->load();

	// A plan that cannot be made is the most useful thing this page can say, so
	// the reason is surfaced rather than swallowed.
	$plan = null;
	$plan_problem = '';
	try {
		$plan = BackupRunner::plan();
	} catch (Exception $e) {
		$plan_problem = $e->getMessage();
	}

	// Whether a management node is responsible for this machine. When it is, the
	// backup targets, schedule and retention are configured on the management
	// node, not here — so this page stops offering to set them and stops warning
	// that they are unset.
	require_once(PathHelper::getIncludePath('includes/ManagementNodeStatus.php'));

	return LogicResult::render(array(
		'session'       => $session,
		'settings'      => Globalvars::get_instance(),
		'targets'       => $targets,
		'history'       => $history,
		'milestones'    => _admin_backups_milestones(),
		'ceremony'      => _admin_backups_ceremony_time(),
		'verify_every'  => BackupRunner::verify_every_days(),
		'safety'        => _admin_backups_safety(),
		'cleanup'       => array_filter(array(
			BackupProfile::SITE    => BackupCleanup::for_profile(BackupProfile::SITE),
			BackupProfile::MANAGER => BackupCleanup::for_profile(BackupProfile::MANAGER),
		)),
		'recovery'      => BackupRecoveryKey::setup_state(),
		'plan'          => $plan,
		'plan_problem'  => $plan_problem,
		'default_slug'  => basename(PathHelper::getSiteRoot()),
		'task'          => _admin_backups_task_state(),
		'is_managed'    => ManagementNodeStatus::backs_up_this_site(),
		'manager_url'   => ManagementNodeStatus::manager_url(),
		// Every act an agent is holding open, waiting for a person here to
		// authorize it (a restore by this machine's agent, a removal by the
		// host's). Read on every render rather than cached: the agent stages
		// and clears it underneath a running process, and a stale copy would be
		// an approval screen for an act that is no longer waiting.
		'approvals'     => ApprovalChallenge::all_pending(),
		// The daily file-store check: which offloaded files the file bucket
		// cannot serve, and who brings them back on this site.
		'inventory'      => CloudStoreInventory::current(),
		'objects_source' => CloudStoreInventoryPanel::source(ManagementNodeStatus::is_managed()),
		// Offloaded files and backup storage: held, waiting, still to copy, same account.
		'objects_status' => BackupObjectsStatus::compute(),
		// A whole-site backup built here to download: its state, and what the
		// button's confirmation says before one is built.
		'download'       => BackupDownload::state(),
		'download_offer' => _admin_backups_download_offer(),
	));
}

/**
 * What the Download a backup confirmation says: the archive's expected size,
 * free disk, the refusal when the disk cannot hold it, and how many offloaded
 * files have no copy here to put in it. Null without a proven recovery key:
 * nothing could seal the archive.
 */
function _admin_backups_download_offer() {
	if (!BackupRecoveryKey::is_ready()) {
		return null;
	}
	return array(
		'estimate'   => BackupDownload::estimate(),
		'free'       => BackupDownload::free_bytes(),
		'refusal'    => BackupDownload::disk_refusal(),
		'cloud_only' => BackupDownload::cloud_only_count(),
	);
}

/** Handle a POST. Returns a redirect URL, or null to fall through to render. */
function _admin_backups_handle($action, array $input, $session) {
	$url = '/admin/admin_backups';
	$page_regex = '/admin\/admin_backups/';

	// The setup wizard submits these same actions and bounces back to its own
	// step instead of this tab (specs/setup_wizard.md § New backend work 6).
	// Allow-listed: only /setup is ever accepted.
	if ((string)($input['return_to'] ?? '') === '/setup') {
		$url = '/setup?step=backups';
		$page_regex = '/\/setup/';
	}

	// DisplayMessage lives in the pre-loaded SessionControl.php — never required.
	$say = function ($message, $ok) use ($session, $page_regex) {
		$session->save_message(new DisplayMessage(
			$message,
			$ok ? 'Success' : 'Error',
			$page_regex,
			$ok ? DisplayMessage::MESSAGE_ANNOUNCEMENT : DisplayMessage::MESSAGE_ERROR,
			DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
		));
	};

	// Every ApprovalChallenge scope's approve and decline actions, whatever
	// the scope: the scope table names them, and one handler answers them all.
	$approval = ApprovalChallenge::for_action((string)$action);

	try {
		switch ($approval !== null ? 'approval_challenge' : $action) {

			case 'save_recovery_key':
				BackupRecoveryKey::set_public_key((string)($input['backup_recovery_public_key'] ?? ''));
				$say('Recovery key saved. Now prove you hold the matching private key.', true);
				return $url . '#recovery-key';

			case 'clear_recovery_key':
				BackupRecoveryKey::clear_public_key();
				$say('Recovery key cleared. Paste a different one to start again.', true);
				return $url . '#recovery-key';

			case 'verify_recovery_key':
				BackupRecoveryKey::prove_for((string)($input['recovery_proof'] ?? ''), (int)$session->get_user_id());
				$say('Verified — the key you hold opens what this site seals.', true);
				return $url . '#recovery-key';

			// ── Approving a restore this machine's own agent is holding ──
			//
			// Nothing is decided here. The answer is a one-time secret that only
			// the recovery key could have produced, and the agent compares it in
			// constant time against what it sealed. This handler moves a string;
			// a compromised web tier gains nothing by reaching it, because it
			// still could not produce the string.
			//
			// BOTH ACTIONS VERIFY THEIR TOKEN, and DECLINE is the one that needs
			// it. Approving is self-protecting — an attacker cannot produce the
			// sealed answer — but declining takes nothing but a job id that is
			// printed on the page. This handler runs on any request carrying an
			// `action`, GET included, so without a token check a superadmin
			// lured to a crafted link would refuse a restore that was mid-flight
			// on a machine somebody is trying to recover. It fails safe (nothing
			// is destroyed) and it fails at the worst moment, which is why these
			// two are checked where the rest of this file's actions are not.
			// ── Approving this site's own permanent removal ──
			//
			// An answer to an approval an agent staged: the challenge was sealed
			// by the agent, the answer is a one-time secret only this site's
			// recovery key could produce, and the agent compares it in constant
			// time. Token-checked all the same: DECLINE takes nothing but a
			// printed job id, and a lured superadmin must not be able to refuse
			// (or be tricked into answering) a restore or a removal via a
			// crafted link.
			case 'approval_challenge': {
				$which = $approval;
				$scope = ApprovalChallenge::scope($which['scope']);
				$fw = new FormWriterV2HTML5($which['approve'] ? $scope['approve_form'] : $scope['decline_form']);
				if (!$fw->validateCSRF($input)) {
					$say('That request could not be verified — reload the Backups page and try again.', false);
					return $url;
				}
				$job_id = (int)($input['approval_job_id'] ?? 0);
				if ($which['approve']) {
					ApprovalChallenge::answer($which['scope'], $job_id, (string)($input['approval_answer'] ?? ''),
						(string)($input['approval_shared'] ?? ''), (string)($input['approval_public_key'] ?? ''));
					$say($scope['approved_notice'], true);
				} else {
					ApprovalChallenge::decline($which['scope'], $job_id);
					$say($scope['declined_notice'], true);
				}
				return $url;
			}

			// ── This server's data root (specs/hosted_data_promise_disk_encryption.md WP4) ──
			//
			// Asked of root through RootRequest; root checks every condition
			// again itself (utils/root_request.php). Token-checked: encrypting
			// stops the server's services for seconds and runs for hours.
			case 'data_root_encrypt':
			case 'data_root_reseal':
			case 'data_root_rekey':
			case 'data_root_tpm2_off': {
				// Encrypting with the key at every boot is its own form (B43).
				$keyed = $action === 'data_root_encrypt' && ($input['tpm2'] ?? '') === 'off';
				$fw = new FormWriterV2HTML5($action . ($keyed ? '_keyed' : '') . '_form');
				if (!$fw->validateCSRF($input)) {
					$say('That request could not be verified — reload the Backups page and try again.', false);
					return $url . '#data-root';
				}
				$st = DataRootStatus::read();
				if ($action === 'data_root_encrypt') {
					$offer = DataRootStatus::encrypt_offer($st);
					if (!$offer['ready']) {
						$say('Not encrypted: ' . ($offer['offered'] ? implode(' ', $offer['reasons'])
							: 'this site does not offer it, or the data root is encrypted already.'), false);
						return $url . '#data-root';
					}
				} elseif ($action === 'data_root_tpm2_off') {
					if (!DataRootStatus::encrypted($st) || !DataRootStatus::tpm2_chip($st) || DataRootStatus::tpm2_off($st)) {
						$say('Nothing to change: the data root is not encrypted, the server has no TPM2 chip, or the chip is kept from opening it already.', false);
						return $url . '#data-root';
					}
				} elseif ($action === 'data_root_rekey') {
					$fpr = BackupRecoveryKey::is_ready() ? (string)BackupRecoveryKey::key_report()['fingerprint'] : '';
					if (DataRootStatus::sealed_to($st, $fpr) !== 'this_site' || ($st['reencrypt'] ?? '') !== '') {
						$say('Not started: the data root is not encrypted and sealed to this site\'s recovery key, or a run is going already.', false);
						return $url . '#data-root';
					}
				} elseif (!BackupRecoveryKey::is_ready() || !DataRootStatus::encrypted($st)) {
					$say('Nothing to seal: the data root is not encrypted, or this site\'s recovery key is not proven.', false);
					return $url . '#data-root';
				}
				RootRequest::submit($action, $keyed ? array('tpm2' => 'off') : array(), (int)$session->get_user_id());
				$say(array(
					'data_root_encrypt' => 'Asked. Within a minute the server stops its services for a few seconds, then encrypts its data root in the background, which takes hours; when it finishes they stop again for a few seconds, as its logs move onto it. Its break-glass copy is sealed to this site\'s recovery key.'
						. ($keyed ? ' Its TPM2 chip is never used: each boot waits for the recovery key.' : ''),
					'data_root_tpm2_off' => 'Asked. Within a minute the server stops its TPM2 chip opening its data root; from the next boot it waits for the recovery key.',
					'data_root_reseal'  => 'Asked. Within two minutes the server seals its break-glass copy to this site\'s recovery key.',
					'data_root_rekey'   => 'Asked. Within a minute the server starts re-encrypting its data root under a new volume key, in the background, for hours. From then on the old recovery key opens no copy of its disk.',
				)[$action], true);
				return $url . '#data-root';
			}

			case 'save_target': {
				$id = (int)($input['bkt_backup_target_id'] ?? 0);
				$target = $id ? new BackupTarget($id, TRUE) : new BackupTarget(NULL);
				if ($id) {
					$target->assert_found();
				}
				// getjoinery's backup storage is written by enrolling, never by
				// the form: it has no bucket or key here to edit.
				if ($target->is_service() || (string)($input['bkt_provider'] ?? '') === StorageProvider::SERVICE) {
					$say('getjoinery backup storage is chosen with its own button, not edited here.', false);
					return $url;
				}
				$saved = BackupTargetForm::save($target, $input);
				// A site's first target is where its backups go, named here by
				// the save that made it, never inferred later from the list.
				if ($saved['ok'] && $target->get('bkt_enabled')
						&& (int)Globalvars::get_instance()->get_setting('backup_target_id') === 0) {
					Setting::put('backup_target_id', (string)(int)$target->key);
					// The target may have been the last missing half (the key
					// already proven); nightly runs need no button of their own.
					BackupNightly::maybe_activate();
				}
				$say($saved['message'], $saved['ok']);
				return $url;
			}

			case 'use_target': {
				// Backups move to another target of this site's: the next run
				// starts a full chain there, and what the old one holds stays
				// and ages out. getjoinery's storage has its own button.
				$target = new BackupTarget((int)($input['bkt_backup_target_id'] ?? 0), TRUE);
				$target->assert_found();
				if ($target->is_service() || !$target->get('bkt_enabled')) {
					$say($target->is_service() ? 'getjoinery backup storage is chosen with its own button.'
						: 'That target is switched off. Edit it and switch it on first.', false);
					return $url;
				}
				$test = TargetTester::test($target);
				if (!$test['success']) {
					$say('Backups still go where they did. "' . $target->get('bkt_name') . '" could not be used: ' . $test['message'], false);
					return $url;
				}
				Setting::put('backup_target_id', (string)(int)$target->key);
				BackupNightly::maybe_activate();
				$say('New backups go to "' . $target->get('bkt_name') . '", starting with a full one. Backups already stored elsewhere stay there until they age out.', true);
				return $url;
			}

			case 'test_target': {
				$target = new BackupTarget((int)($input['bkt_backup_target_id'] ?? 0), TRUE);
				$test = TargetTester::test($target);
				$say(($test['success'] ? 'Connection OK: ' : 'Connection failed: ') . $test['message'], $test['success']);
				return $url;
			}

			case 'delete_target': {
				$target = new BackupTarget((int)($input['bkt_backup_target_id'] ?? 0), TRUE);
				// Not while new backups go there, and not while it holds any:
				// the history points at those objects, and retention prunes
				// them there.
				$refusal = $target->delete_refusal();
				if ($refusal !== '') {
					$say('Not deleted. ' . $refusal, false);
					return $url;
				}
				$target->soft_delete();
				$say('Target deleted.', true);
				return $url;
			}

			case 'save_schedule': {
				// Declared settings are written through SettingsWriter, not by
				// this page: it is what applies the declared validation, honours
				// the vault gate, and refuses names outside the scope it was
				// given. A page writing its own SQL bypasses all three.
				require_once(PathHelper::getIncludePath('includes/SettingsWriter.php'));
				require_once(PathHelper::getIncludePath('includes/SettingsFieldRenderer.php'));

				$slug = trim((string)($input['backup_path_slug'] ?? ''));
				if ($slug !== '' && !preg_match('/^[A-Za-z0-9_-]+$/', $slug)) {
					$say('The backup folder name may only contain letters, numbers, hyphens and underscores.', false);
					SettingsWriter::keepTyped($input);
					return null;
				}

				$names = SettingsFieldRenderer::namesFor('backups', 'core');
				$names = array_values(array_diff($names,
					array('backup_recovery_public_key', 'backup_recovery_public_key_proven_fpr')));

				// Every value goes to the writer as posted. A blank window is the
				// shipped one (BackupRunner::keep_days()), and settings.json's rule
				// refuses one that is not a whole number: a value corrected here
				// would delete backups by a window nobody typed.
				$write = SettingsWriter::write($input, array(
					'page'   => 'admin_backups',
					'source' => 'core',
					'names'  => $names,
				));
				if (!empty($write['errors'])) {
					$say(_admin_backups_refused_words($write['errors']), false);
					return null;   // drawn again with what was typed
				}
				$say('Backup settings saved.', true);
				return $url;
			}

			case 'save_retention': {
				// The one backup setting a managed site keeps for itself: how
				// long its backups are kept, which the management node prunes by.
				require_once(PathHelper::getIncludePath('includes/SettingsWriter.php'));
				$write = SettingsWriter::write($input, array(
					'page'   => 'admin_backups',
					'source' => 'core',
					'names'  => array('backup_retention_days'),
				));
				if (!empty($write['errors'])) {
					$say(_admin_backups_refused_words($write['errors']), false);
					return null;   // drawn again with what was typed
				}
				$say('Saved. The management node applies it at the next backup.', true);
				return $url;
			}

			case 'run_backup': {
				// Refuse the obvious no-op loudly: with no viable plan, a run
				// would only record a skip nobody asked for. plan() throws with
				// the exact reason, which the catch below shows the operator.
				BackupRunner::plan();

				// The run outlives any sensible web request — a first full can
				// take hours — so it happens in its own process. Progress and
				// outcome land in Recent backups, where scheduled runs report.
				$runner = PathHelper::getIncludePath('utils/run_backup.php');
				exec('nohup php ' . escapeshellarg($runner) . ' > /dev/null 2>&1 &');
				$say('Backup started in the background. Watch it under Recent backups.', true);
				return $url;
			}

			case 'verify_backup': {
				// Prove the newest backup restorable without restoring it. Level
				// 2 opens and reads every archive it depends on; level 3 also
				// replays it into scratch and a throwaway database. Nothing on
				// the site is touched either way. Runs in its own process like a
				// backup does; the result lands on the run's row under Recent
				// backups and on the Status box.
				$level = (int)($input['level'] ?? 0);
				if (!BackupVerifier::is_runnable_level($level)) {
					throw new Exception('A verify is either "open and read" or "rehearse a restore".');
				}
				$run = BackupVerifyLauncher::newest_run();
				if ($run === null) {
					throw new Exception('This site has no backup of its own to verify yet.');
				}
				BackupVerifyLauncher::start($run, $level);
				$say(($level === BackupVerifier::LEVEL_REHEARSE ? 'Rehearsing a restore of' : 'Opening and reading')
					. ' the backup of ' . BackupVerifier::when_words((string)$run->get('bkh_start_time'))
					. ' in the background. The result appears here when it is done.', true);
				return $url;
			}

			case CloudStoreInventoryPanel::ACTION: {
				// Bring the offloaded files the file store has lost back from
				// this site's own newest backup, in the background. Only what
				// the file store cannot serve is touched; the result lands on
				// the inventory record the Offloaded files box reads.
				$say(BackupObjectRestoreLauncher::start_newest(BackupObjectRestore::MODE_MISSING), true);
				return $url;
			}

			// getjoinery's backup storage: enrol over this site's connection, and
			// the answer is the target backups go to. Nothing is typed; getjoinery
			// says where, and signs every request from then on.
			case 'services_shelf_use': {
				if (!ServicesClient::connected()) {
					$say('Connect this site to your getjoinery account first.', false);
					return $url;
				}
				$answer = (new ServicesClient())->enrolShelf();
				if (empty($answer['entitled'])) {
					$where = (string)($answer['manage_url'] ?? '');
					$say('getjoinery is not providing backup storage for this site.'
						. ((string)($answer['notice'] ?? '') !== '' ? ' ' . $answer['notice'] : '')
						. (preg_match('#^https://#', $where) ? ' See ' . $where . '.' : ''), false);
					return $url;
				}
				ServicesClient::applyShelfEnrolment($answer);
				$say('Backups now go to getjoinery backup storage. They are encrypted here with your recovery key before they leave.', true);
				return $url;
			}

			case 'delete_history': {
				$row = new BackupHistory((int)($input['bkh_backup_history_id'] ?? 0), TRUE);
				$row->set('bkh_delete_time', gmdate('Y-m-d H:i:s'));
				$row->save();
				$say('Removed from the list. The stored backup itself was not deleted.', true);
				return $url;
			}
		}
	} catch (Exception $e) {
		$say($e->getMessage(), false);
		return $url;
	}

	return null;
}

/**
 * The three facts an operator asks of a backup history — the newest backup,
 * the newest FULL backup, and the oldest backup still held — each as the run's
 * history row, or null. Read from runs that are still present offsite: a run
 * retention cleaned up is soft-deleted, and a hidden one is too, so the
 * collection's defaults leave both out.
 */
function _admin_backups_milestones() {
	$base = array('outcome' => 'success', 'offsite' => true, 'deleted' => false);
	$one = function (array $extra, $direction) use ($base) {
		$rows = new MultiBackupHistory(array_merge($base, $extra), array('bkh_start_time' => $direction), 1, 0);
		foreach ($rows as $r) { return $r; }
		return null;
	};
	// A full backup is the first run of a chain or a standalone archive; the
	// newer of the two is the answer.
	$full = $one(array('bkh_chain_seq' => 0), 'DESC');
	$alone = $one(array('chained' => false), 'DESC');
	if ($alone && (!$full || (string)$alone->get('bkh_start_time') > (string)$full->get('bkh_start_time'))) {
		$full = $alone;
	}
	// Verified restorable: the newest run proven so, and a failure newer than
	// that proof (a failed verify of a later backup is worth more than an old
	// pass, and is shown beside it rather than hiding it). Either profile
	// counts — a management node's copy this machine proved is a proof.
	$verified = $one(array('bkh_verify_outcome' => 'pass'), 'DESC');
	$verify_failed = null;
	$failed = new MultiBackupHistory(
		array_merge($base, array('bkh_verify_outcome' => 'fail')), array('bkh_verify_time' => 'DESC'), 1, 0);
	foreach ($failed as $r) {
		if ($verified === null || (string)$r->get('bkh_verify_time') > (string)$verified->get('bkh_verify_time')) {
			$verify_failed = $r;
		}
	}
	// A verify that proved nothing either way — skipped for disk or a busy
	// machine, or refused before it read anything — leaves its reason as the
	// run's message with no outcome. Shown when it is about a backup newer
	// than the last proof, so a person who pressed the button sees what
	// became of it.
	$verify_attempt = null;
	$attempts = new MultiBackupHistory(
		array_merge($base, array('verify_attempted' => true)), array('bkh_start_time' => 'DESC'), 1, 0);
	foreach ($attempts as $r) {
		if (!BackupVerifier::is_attempt_message((string)$r->get('bkh_verify_message'))) { continue; }
		if ($verified === null || (string)$r->get('bkh_start_time') >= (string)$verified->get('bkh_start_time')) {
			$verify_attempt = $r;
		}
	}
	return array(
		'newest'         => $one(array(), 'DESC'),
		'full'           => $full,
		'oldest'         => $one(array(), 'ASC'),
		'verified'       => $verified,
		'verify_failed'  => $verify_failed,
		'verify_attempt' => $verify_attempt,
	);
}

/**
 * What this site's own backups are missing (BackupSafety::site_warnings), read
 * from its site-profile runs. A management node's copies are watched by that
 * management node.
 */
function _admin_backups_safety() {
	$time = function (array $filters, $order, $field) {
		$rows = new MultiBackupHistory(array_merge(array('profile' => BackupProfile::SITE), $filters), $order, 1, 0);
		foreach ($rows as $r) {
			$t = strtotime((string)$r->get($field) . ' UTC');
			return $t === false ? null : (int)$t;
		}
		return null;
	};
	return BackupSafety::site_warnings(
		$time(array(), array('bkh_start_time' => 'ASC'), 'bkh_start_time'),
		$time(array('outcome' => 'success', 'offsite' => true, 'deleted' => false), array('bkh_upload_time' => 'DESC'), 'bkh_upload_time'),
		$time(array('bkh_verify_outcome' => 'pass', 'deleted' => false), array('bkh_verify_time' => 'DESC'), 'bkh_verify_time'),
		BackupRunner::verify_every_days(), time(), BackupNightly::frequency());
}

/**
 * What a settings save that was refused says: which box, and what it takes. One
 * refused value saves nothing (SettingsWriter::write()), and the page says so.
 */
function _admin_backups_refused_words(array $errors) {
	$words = array();
	foreach ($errors as $name => $messages) {
		$declared = SettingsDeclarations::get((string)$name);
		$words[] = (string)($declared['label'] ?? $name) . ': ' . implode(' ', (array)$messages);
	}
	return 'Nothing was saved. ' . implode(' ', $words);
}

/**
 * When a person last proved the recovery private key opens a challenge — the
 * ceremony on the Recovery Readiness page. Shown beside the last verify,
 * because the two together are the proof: the ceremony shows the key opens an
 * envelope, the verify shows the envelope's contents are sound. Null when
 * never. Whoever ran it; the key is the site's, not a user's.
 */
function _admin_backups_ceremony_time() {
	try {
		$latest = RecoveryVerification::latest_passed(array('backup_recovery_key'));
		return isset($latest['backup_recovery_key']) ? (string)$latest['backup_recovery_key'] : null;
	} catch (\Throwable $e) {
		return null;
	}
}

/**
 * Whether the scheduled task is switched on, and when it last ran. A page that
 * shows a schedule while the task is inactive is describing something that will
 * never happen.
 */
function _admin_backups_task_state() {
	try {
		$db = DbConnector::get_instance()->get_db_link();
		$q = $db->prepare(
			'SELECT sct_is_active, sct_last_run_time, sct_last_run_status, sct_last_run_message,
			        sct_frequency, sct_schedule_time
			   FROM sct_scheduled_tasks
			  WHERE sct_task_class = ? AND sct_delete_time IS NULL LIMIT 1');
		$q->execute(array('BackupRun'));
		$row = $q->fetch(PDO::FETCH_ASSOC);
		return $row ?: array();
	} catch (\Throwable $e) {
		return array();
	}
}
