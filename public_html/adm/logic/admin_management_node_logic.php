<?php
require_once(__DIR__ . '/../../includes/PathHelper.php');

/**
 * Management Node page logic — connect this machine's agent to a management
 * node (specs/agent_on_node_architecture.md Phase 1.5, decision A6).
 *
 * The web tier's entire role here is a handoff: it records WHICH management
 * node the admin asked to join (a URL — not a secret) in the managed setting
 * agent_join_request. The root agent on this machine notices that request,
 * generates its own keypair, sends the join, and reports progress back in
 * agent_join_state, which this page renders. No credential ever exists in the
 * web tier, and nothing this page stores could enroll anyone.
 *
 * @version 2.5 - the domain and email are checked before a provider is asked; two deploys at once keep the older; a
 *                brought install can be cancelled; a failure to start is said, not a server error (reviewer2 Z5, Z7)
 * @version 2.4 - deploy a management node: a server rollout at a provider or on a server the owner already
 *                has (specs/server_rollouts.md D7); the first admin password shown once
 * @version 2.3 - connect records its request through BetaPermissions::ask_to_join(), which the setup
 *                wizard's Help from getjoinery step uses too; the URL refusal lives there
 * @version 2.2 - Disconnect keeps the management node address the admin was sent with (connect_to)
 * @version 2.1 - a site the operator hosts (HostedPlanNotice::hostedHere) cannot disconnect from its management node
 * @version 2.0 - the agent's on/off switch is gone: the agent runs on every machine, and joining a
 *                management node is the owner's decision here
 * @version 1.9 - root_access_off: the owner turns emergency root access off, one-way (specs/implemented/beta_break_glass_root_access.md 4.2)
 * @version 1.8 - support_facts_on/off and support_reads_on/off: the Help panel's consent (support_chatbot.md)
 * @version 1.7 - the switch takes effect at the host converger's next tick, which counts it as a change (B24)
 * @version 1.6 - disable_agent needs the typed words "disable agent" (the page dialog asks; this refuses without)
 * @version 1.5 - admin_management_node_cli_join_request(): a CLI join naming the URL of a request not yet
 *                answered keeps that request, so the agent keeps its staged key; the page's Connect
 *                stays a fresh ask
 * @version 1.4 - disconnecting also removes the manager backup profile's object-store marker, so
 *                offloaded files stop waiting for a management node's backup that will not come
 * @version 1.3 - the log-access switch (agent_log_access, specs/agent_log_access.md): whether a connected
 *                management node may read this site's redacted log excerpts; on by default, and the
 *                one-time notice about it is acknowledged here (a POST, never a write on a page view)
 * @version 1.2 - the agent's own on/off switch (agent_enabled) lives here too: nothing on this page
 *                can happen on a machine that runs no agent, so it is the first thing decided
 * @version 1.1 - disconnect action: the node ends the connection from its own side by recording a
 *                leave request the agent honours (one signed goodbye, then it deletes its identity)
 * @version 1.0
 */
function admin_management_node_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
	require_once(PathHelper::getIncludePath('data/settings_class.php'));

	$session = SessionControl::get_instance();
	$session->set_return();

	$settings = Globalvars::get_instance();

	// Whether a connected management node may read this site's logs. The
	// agent reads the same setting before every log word and refuses when it
	// is off; the switch is the owner's, not the plane's. Either way it is
	// flipped counts as having seen the notice about it.
	if (isset($input['action']) && $input['action'] === 'log_access_on') {
		Setting::put('agent_log_access', '1');
		Setting::put('agent_log_access_notice_seen', '1');
		return LogicResult::redirect('/admin/admin_management_node?logs=on');
	}

	if (isset($input['action']) && $input['action'] === 'log_access_off') {
		Setting::put('agent_log_access', '');
		Setting::put('agent_log_access_notice_seen', '1');
		return LogicResult::redirect('/admin/admin_management_node?logs=off');
	}

	// Emergency root access, while Joinery is in beta: shown only where the
	// install offered it, and one-way. There is no action that turns it on.
	if (isset($input['action']) && $input['action'] === 'root_access_off') {
		BetaPermissions::set_root_access(false);
		return LogicResult::redirect('/admin/admin_management_node?root=off');
	}

	// What the Help panel may send to the support desk, and whether a
	// management node this site is joined to may read it during a support
	// thread (support_chatbot.md, Consent). Live reads need the facts.
	if (isset($input['action']) && in_array($input['action'], array('support_facts_on', 'support_facts_off', 'support_reads_on', 'support_reads_off'), true)) {
		$a = $input['action'];
		if ($a === 'support_facts_on') {
			Setting::put('support_chat_consent', 'yes');
		} elseif ($a === 'support_facts_off') {
			Setting::put('support_chat_consent', 'no');
			Setting::put('support_chat_live_reads', 'no');
		} elseif ($a === 'support_reads_on') {
			Setting::put('support_chat_consent', 'yes');
			Setting::put('support_chat_live_reads', 'yes');
		} else {
			Setting::put('support_chat_live_reads', 'no');
		}
		return LogicResult::redirect('/admin/admin_management_node?support=saved');
	}

	// The one-time notice's acknowledgement: a POST from the notice itself or
	// from this page, never a write made because somebody viewed a page.
	if (isset($input['action']) && $input['action'] === 'log_access_notice_seen') {
		Setting::put('agent_log_access_notice_seen', '1');
		return LogicResult::redirect('/admin/admin_management_node');
	}

	if (isset($input['action']) && $input['action'] === 'connect') {
		$refusal = BetaPermissions::ask_to_join((string)($input['management_node_url'] ?? ''));
		if ($refusal !== null) {
			return LogicResult::redirect('/admin/admin_management_node?error=' . urlencode($refusal));
		}
		return LogicResult::redirect('/admin/admin_management_node?requested=1');
	}

	if (isset($input['action']) && $input['action'] === 'cancel') {
		Setting::put('agent_join_request', '');
		Setting::put('agent_join_state', '');
		return LogicResult::redirect('/admin/admin_management_node?cancelled=1');
	}

	// Ending the connection is the same credential-free handoff as starting
	// it: the web tier records only that the admin asked. The agent finishes
	// any job it is running, sends one signed goodbye so the management node
	// forgets this machine's key immediately, then deletes its own identity —
	// and does all of that whether or not the management node is reachable.
	if (isset($input['action']) && $input['action'] === 'disconnect') {
		// A site we host stays connected: its hosting runs through it.
		if (HostedPlanNotice::hostedHere()) {
			return LogicResult::redirect('/admin/admin_management_node?error=' . urlencode(
				'This site is hosted by its management node, so it stays connected: its email, backups and updates run through it.'));
		}
		Setting::put('agent_leave_request', json_encode([
			'requested_time' => gmdate('Y-m-d H:i:s'),
		]));
		// The management node's backups stop with the connection, so its
		// profile must stop holding this site's offloaded files on disk.
		try {
			BackupObjects::clear_enabled(BackupRunner::output_dir());
		} catch (\Throwable $e) {
			error_log('admin_management_node: could not clear the manager object-store marker: ' . $e->getMessage());
		}
		// Sent here by a management node to connect to it: its address rides
		// along, so the connect form is filled in once the agent has left.
		$connect_to = trim((string)($input['connect_to'] ?? ''));
		return LogicResult::redirect('/admin/admin_management_node'
			. (preg_match('#^https://[a-z0-9.-]+(:\d+)?$#i', $connect_to) ? '?connect_to=' . rawurlencode($connect_to) : ''));
	}

	if (isset($input['action']) && $input['action'] === 'cancel_disconnect') {
		Setting::put('agent_leave_request', '');
		return LogicResult::redirect('/admin/admin_management_node');
	}

	// Deploy a management node (specs/server_rollouts.md D7): a server rollout
	// of the management_node payload, at a provider or on a server the owner
	// already has.
	$deploy = admin_management_node_deploy_actions($input, $session);
	if ($deploy !== null) {
		return $deploy;
	}

	$request = json_decode((string)$settings->get_setting('agent_join_request'), true);
	$state   = json_decode((string)$settings->get_setting('agent_join_state'), true);
	$leave   = json_decode((string)$settings->get_setting('agent_leave_request'), true);

	return LogicResult::render([
		'session'         => $session,
		'request'         => is_array($request) ? $request : null,
		'state'           => is_array($state) ? $state : null,
		'leave_request'   => is_array($leave) ? $leave : null,
		'log_access'      => admin_management_node_log_access($settings),
		'log_access_switched' => isset($input['logs']) ? (string)$input['logs'] : '',
		'root_access_offered' => BetaPermissions::root_access_offered(),
		'root_access'     => BetaPermissions::root_access_on(),
		'root_access_switched' => isset($input['root']) ? (string)$input['root'] : '',
		'agent_installed' => file_exists(ADMIN_MANAGEMENT_NODE_AGENT_BINARY),
		'installer_hint'  => admin_management_node_installer_hint(),
		'error'           => isset($input['error']) ? (string)$input['error'] : '',
		'hosted_here'     => HostedPlanNotice::hostedHere(),
		'requested'       => !empty($input['requested']),
		'cancelled'       => !empty($input['cancelled']),
	] + admin_management_node_deploy_vars($session));
}

/**
 * The deploy actions. Null when the input was none of them.
 *
 *   mn_deploy           open a run: at a provider with a token pasted for this
 *                       one act (checked live), or on a server the owner
 *                       already has (the notice ticked); the first admin
 *                       password is shown once, on the next page
 *   mn_brought_*        the owner's answer about a server that called with the
 *                       code: confirm, refuse (Not mine), or a new command
 *   mn_rollout_cancel   stop a run nothing has been made for yet
 *   mn_rollout_dismiss  clear a finished run from the page
 */
function admin_management_node_deploy_actions(array $input, $session): ?LogicResult {
	$action = (string)($input['action'] ?? '');
	$back = '/admin/admin_management_node#deploy';
	$fail = function (string $why) {
		return LogicResult::redirect('/admin/admin_management_node?error=' . urlencode($why) . '#deploy');
	};
	if ($action === 'mn_deploy') {
		if (ServerRollout::liveFor('management_node') !== null) {
			return $fail('A management node is already being deployed from here.');
		}
		$target = ((string)($input['mn_target'] ?? 'made')) === 'brought' ? 'brought' : 'made';
		$provider = (string)($input['mn_provider'] ?? '');
		$token = trim((string)($input['mn_token'] ?? ''));
		if ($target === 'brought' && empty($input['mn_ack'])) {
			return $fail('Tick the box to say you have read what happens to the server.');
		}
		// The brought form's fields carry their own names (one page, two forms).
		// Checked before a provider is asked anything.
		$prefix = $target === 'brought' ? 'mn_b_' : 'mn_';
		try {
			list($domain, $admin_email) = ManagementNodeRolloutPayload::cleanInput((string)($input[$prefix . 'domain'] ?? ''),
				(string)($input[$prefix . 'admin_email'] ?? ''));
		} catch (InvalidArgumentException $e) {
			return $fail($e->getMessage());
		}
		if ($target === 'made') {
			if (!ComputeDriverRegistry::known($provider)) {
				return $fail('Pick a provider.');
			}
			if ($token === '') {
				return $fail('Paste an API token for ' . ComputeDriverRegistry::label($provider) . '.');
			}
			try {
				$driver = ComputeDriverRegistry::driver($provider, $token);
				if ($driver instanceof CloudRegionFacts) {
					$driver->regions();
				}
			} catch (CloudComputeException $e) {
				if (in_array((int)$e->getCode(), array(401, 403), true)) {
					return $fail(ComputeDriverRegistry::label($provider) . ' rejected that token, so nothing started.');
				}
			}
		}
		try {
			list($run, $password) = ManagementNodeRolloutPayload::openRun($domain, $admin_email, $target,
				intval($session->get_user_id()));
			// Two deploys pressed at once: the older one goes on, this one stops
			// before any server is made for it.
			foreach (new MultiServerRollout(array('payload' => 'management_node', 'live' => true, 'deleted' => false)) as $other) {
				if (intval($other->key) < intval($run->key)) {
					$run->failIfLive('Another deployment started at the same moment; this one was stopped.');
					return $fail('A management node is already being deployed from here.');
				}
			}
			if ($target === 'made') {
				$region = trim((string)($input['mn_region_' . $provider] ?? ''));
				$run->set('sro_provider', $provider);
				$run->set('sro_region', isset(ComputeDriverRegistry::regionChoices($provider)[$region]) ? $region : '');
				$run->sealToken($token);
				$run->save();
				$run->moveStatus('awaiting_grant', 'ready');
			} else {
				(new ServerRolloutRunner())->openCommand($run);
			}
		} catch (\Throwable $e) {
			if (isset($run) && $run instanceof ServerRollout && $run->key) {
				$run->failIfLive('Could not start: ' . $e->getMessage());
			}
			return $fail('Could not start the deployment: ' . $e->getMessage());
		}
		// Shown once, on the page this lands on, and kept nowhere else here.
		$_SESSION['mn_rollout_password'] = array('run' => intval($run->key), 'password' => $password);
		return LogicResult::redirect($back);
	}
	if (in_array($action, array('mn_brought_confirm', 'mn_brought_refuse', 'mn_brought_new_command'), true)) {
		$run = ServerRollout::liveFor('management_node');
		if ($run !== null && (string)$run->get('sro_target') === 'brought'
				&& in_array((string)$run->get('sro_status'), array('waiting', 'confirming'), true)) {
			$runner = new ServerRolloutRunner();
			$ip = trim((string)($input['brought_ip'] ?? ''));
			if ($action === 'mn_brought_confirm') {
				if (!$runner->confirmServer($run, $ip)) {
					return $fail('No server at that address has called with this code.');
				}
			} elseif ($action === 'mn_brought_refuse') {
				$runner->refuseServer($run, $ip);
			} else {
				$runner->openCommand($run);
			}
		}
		return LogicResult::redirect($back);
	}
	if ($action === 'mn_rollout_cancel') {
		$run = ServerRollout::liveFor('management_node');
		$status = $run !== null ? (string)$run->get('sro_status') : '';
		if (in_array($status, array('awaiting_grant', 'waiting', 'confirming'), true)) {
			$run->failIfLive('Cancelled before a server was set up.');
		} elseif ($status === 'provisioning' && (string)$run->get('sro_target') === 'brought') {
			// A server the owner brought is never touched from here: this only
			// stops waiting for it.
			$run->failIfLive('Cancelled while the server was installing. Re-image it before trying again.');
		}
		return LogicResult::redirect($back);
	}
	if ($action === 'mn_rollout_dismiss') {
		$run = ServerRollout::latestFor('management_node');
		if ($run !== null && !$run->isLive()) {
			$run->eraseCredentials();
			$run->soft_delete();
		}
		return LogicResult::redirect($back);
	}
	return null;
}

/**
 * What the page shows of a management node deployment: the latest run (whose
 * one-call steps advance here, so it moves while the owner watches), the
 * password to show once, and the form's choices.
 */
function admin_management_node_deploy_vars($session): array {
	$run = ServerRollout::latestFor('management_node');
	if ($run !== null && $run->isLive() && (string)$run->get('sro_target') === 'made'
			&& in_array((string)$run->get('sro_status'), array('ready', 'booting'), true)) {
		try {
			SystemBase::server_initiated_write(function () use ($run) {
				(new ServerRolloutRunner())->advanceCheap($run);
			});
		} catch (\Throwable $e) {
			error_log('admin_management_node: rollout page-advance failed for run ' . intval($run->key) . ': ' . $e->getMessage());
		}
	}
	$password = '';
	$flash = $_SESSION['mn_rollout_password'] ?? null;
	if (is_array($flash) && $run !== null && intval($flash['run'] ?? 0) === intval($run->key)) {
		$password = (string)($flash['password'] ?? '');
		unset($_SESSION['mn_rollout_password']);
	}
	$user = new User(intval($session->get_user_id()), TRUE);
	return array(
		'mn_run'       => $run,
		'mn_password'  => $password,
		'mn_providers' => ComputeDriverRegistry::providers(),
		'mn_email'     => $user->key ? (string)$user->get('usr_email') : '',
	);
}

/**
 * Where the agent lands on every platform that runs one. The page reports
 * whether it has been installed yet, and this file is the only thing that
 * knows the path.
 */
define('ADMIN_MANAGEMENT_NODE_AGENT_BINARY', '/usr/local/bin/joinery-agent');

/**
 * May a connected management node read this site's logs? Read with the same
 * spellings the agent reads it with (primitives.SettingOn), because one
 * setting read two ways is how a page and a machine come to disagree.
 */
function admin_management_node_log_access($settings): bool {
	return admin_management_node_agent_switch_on((string)$settings->get_setting('agent_log_access'));
}

/**
 * Does a stored value of one of the agent's switches (agent_log_access) mean
 * on? Split from the reader above so a caller holding the raw string asks the
 * same question the page does. The accepted spellings match the agent's.
 */
function admin_management_node_agent_switch_on(string $value): bool {
	return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
}

/**
 * The command that installs the agent on this machine, for an admin whose
 * agent has not appeared after the host converger's next run.
 *
 * A web request cannot run it — that is the whole reason the installer is a
 * root-moment script — so the page prints it rather than offering a button
 * that could not work.
 */
function admin_management_node_installer_hint(): string {
	$public_html = rtrim(PathHelper::getIncludePath(''), '/');
	$site_root   = dirname($public_html);
	$sitename    = basename($site_root);

	return 'sudo bash ' . $site_root . '/maintenance_scripts/install_tools/install_agent.sh ' . $sitename;
}

/**
 * Why a management-node URL is unacceptable, or null when it is fine.
 * Pure so the boundary is testable without a session.
 */
/**
 * The join request `utils/agent_control.php --join` records, or null to keep
 * the one already there.
 *
 * The agent treats a newer requested_time as a new ask: it withdraws, drops
 * the keypair it staged and asks again with a new one, orphaning the request
 * waiting on the management node. `install.sh site` passes --join on every run,
 * so rebuilding a site before its join was approved changed its key. A request
 * for the same URL that is still recorded has not been answered (the agent
 * clears it on approval and on rejection), and the same ask again is that
 * request. A different URL, or no request, is a fresh ask.
 *
 * The page's own Connect does not use this: an operator asking again means it.
 */
function admin_management_node_cli_join_request(string $current, string $url, string $now): ?string {
	$url = rtrim(trim($url), '/');
	$existing = json_decode($current, true);
	if (is_array($existing)
		&& rtrim(trim((string)($existing['url'] ?? '')), '/') === $url
		&& trim((string)($existing['requested_time'] ?? '')) !== '') {
		return null;
	}
	return json_encode([
		'url'            => $url,
		'requested_time' => $now,
	]);
}

function admin_management_node_url_refusal(string $url): ?string {
	return BetaPermissions::join_url_refusal($url);
}
