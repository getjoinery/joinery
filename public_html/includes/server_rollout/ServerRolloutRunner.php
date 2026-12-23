<?php
/**
 * ServerRolloutRunner - moves a ServerRollout from opened to done
 * (specs/server_rollouts.md D1-D3, D5).
 *
 * A made target: the server is created (or, for an update, re-imaged in
 * place) at the run's provider with the payload's first-boot script, and
 * nothing here logs in to it. The script fetches what it needs from this site
 * with the run's one-time token (ServerRolloutEndpoint) and posts a report;
 * the runner believes the report only when the token is live, it names an
 * address the provider gave and arrived from one, and the payload's own
 * checks pass. Then the payload writes what its feature keeps and the run is
 * done.
 *
 * Grant-per-act custody: the provider token, the run token, the one-time
 * secret and the bundle copy are erased at every end state. A failed create
 * deletes the server it made only when the payload allows it
 * (deleteOnFailure); an update deletes nothing, ever. Failure policy for a
 * provider call: a 4xx (but 429) is terminal. A 5xx or a network failure
 * before anything was asked of the provider is tried again on the next pass;
 * after a create or a re-image was asked, it does not prove nothing happened,
 * so the run waits in its claim and stops naming the server to look for.
 *
 * Every status move is conditional (ServerRollout::moveStatus, failIfLive),
 * and every advance starts from the row as it is now, so a worker holding an
 * old copy never undoes another's move or the server's own report.
 *
 * Moved by AdvanceServerRollouts every cron pass; advanceCheap() is safe to
 * call from a page load so a run moves while its owner watches.
 *
 * Test seam: $driver_factory.
 *
 * @version 1.10 - firstBootOptionsFor() asked again hands out the same token: a create that was not answered may have made its server
 * @version 1.9 - finish() calls a payload's afterDone() once the run is done
 * @version 1.8 -firstBootOptionsFor() and attachServer(): a feature that makes the server itself (a site's provision)
 *                hands it the run's first boot; the payload's own driver() is asked first (specs/server_rollouts.md D9);
 *                such a server, whose address the create gave, waits for its report when the provider refuses a boot poll
 * @version 1.7 - addresses are released before a server is deleted, also when a swap fails; a release that fails
 *                for a moment is tried again, and one refused is named on the run (review of 1.6)
 *                a swap stopped with addresses on no server puts each back on its own server first
 * @version 1.6 - after a swap, the address the new server took over goes with it again when it is deleted (live check)
 * @version 1.5 - a confirmed brought server's code lives for its report window from the confirm; a brought update's
 *                page text names the gap between the drain and the re-image (reviewer2 Y4, Y7)
 * @version 1.4 - a brought target (D4): openCommand(), confirmServer(), refuseServer(), broughtScript(), the waiting
 *                and confirming states, and an update that drains and then waits for the owner to re-image the
 *                server and run a new command
 * @version 1.3 - a swap that cannot go on boots the old server and deletes the new one, or names both once the
 *                addresses moved; the old server is drained again at its new address before it is deleted; a
 *                failed delete is retried or named; Hetzner's leftover address is released (reviewer2 X3, X4,
 *                X6, X7)
 * @version 1.2 - every provider gets a working update (D3a): re-image in place where the driver can, else a new server
 *                and a swap of the two addresses, else a new server and the payload's name moved to it
 * @version 1.1 - an update needs a driver whose rebuild carries a new first boot, asked before anything is touched;
 *                a create or re-image whose answer was lost waits in its claim; conditional status moves from a
 *                fresh read; a report is claimed before the payload completes; timeouts read sro_status_time; a
 *                held account must be usable (reviewer2 W1-W4, W10)
 * @version 1.0
 */

class ServerRolloutRunner {

	/** Create -> running with an address. */
	const BOOT_TIMEOUT_SECONDS = 1800;
	/** A run left in creating or reimaging this long was interrupted. */
	const CREATE_CLAIM_MINUTES = 15;
	/** A provider's cap on an instance label (Linode's). */
	const LABEL_MAX_LENGTH = 64;
	/** How long a swap's switch-over may take, drain to running again. */
	const SWITCH_TIMEOUT_SECONDS = 3600;
	/** A server state that counts as powered off. */
	const OFF_STATES = array('offline', 'off', 'stopped');
	/** Field names the runner writes; a payload may not use them. */
	const RUNNER_FIELDS = array('PLANE', 'RUN_ID', 'RUN_TOKEN', 'BUNDLE_SHA256', 'AGENT_SHA256');

	/** @var callable|null fn(ServerRollout): CloudComputeProvider - test seam */
	public static $driver_factory = null;

	/** Advance one run a single step, from the row as it is now. Returns a short status line. */
	public function advance(ServerRollout $run): string {
		if ($run->key) {
			$run->load();
		}
		if (!$run->isLive()) {
			return 'nothing to do';
		}
		try {
			$run->payload();
		} catch (RolloutRefused $e) {
			$run->failIfLive($e->getMessage() . ' This run cannot go on.'
				. ((string)$run->get('sro_instance_id') !== '' ? ' Its server ' . $this->labelFor($run) . ' is left at the provider.' : ''));
			return 'payload gone - failed';
		}
		switch ((string)$run->get('sro_status')) {
			case 'ready':
				return $run->isUpgrade() ? $this->startUpdate($run) : $this->handleReady($run);
			case 'creating':
				return $this->awaitClaim($run, 'Creating the server was interrupted. Look in the provider account for a server labelled '
					. $this->labelFor($run) . ' and delete it if it is there, then start again.', 'the server is being created');
			case 'draining':
				return $this->handleDraining($run);
			case 'rebuilding':
				return $this->handleRebuilding($run);
			case 'reimaging':
				return $this->awaitClaim($run, 'Re-imaging the server was interrupted. It may be half re-imaged: look at '
					. $this->labelFor($run) . ' in the provider account, then start the update again.', 'the server is being re-imaged');
			case 'booting':
				return $this->handleBooting($run);
			case 'provisioning':
				return $this->awaitReport($run);
			case 'waiting':
			case 'confirming':
				return $this->awaitServer($run);
			case 'switching':
				return $this->handleSwitching($run);
			case 'handing_over':
				return $this->handleHandingOver($run);
			default:
				return 'nothing to do';
		}
	}

	/**
	 * Advance only the steps that are one provider call (create, re-image,
	 * poll the boot): safe inside a page load. An update's first step asks the
	 * payload, which may be slow, and stays with the scheduled task.
	 */
	public function advanceCheap(ServerRollout $run): string {
		if ($run->key) {
			$run->load();
		}
		switch ((string)$run->get('sro_status')) {
			case 'ready':
				return ($run->isUpgrade() && !$run->replacesServer()) ? 'nothing cheap to do' : $this->advance($run);
			case 'rebuilding':
			case 'booting':
				return $this->advance($run);
			default:
				return 'nothing cheap to do';
		}
	}

	/**
	 * The provider-side label: the run's subject for people, its id on the end
	 * because labels are unique within an account and a replacement is
	 * created while the server it replaces still runs.
	 */
	public static function instanceLabel(string $subject, int $run_id, string $payload = ''): string {
		$suffix = '-' . $run_id;
		$slug = trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower(trim($subject))), '-');
		if ($slug === '') {
			$slug = 'joinery-' . trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($payload)), '-');
		}
		$max = self::LABEL_MAX_LENGTH - strlen($suffix);
		if (strlen($slug) > $max) {
			$slug = rtrim(substr($slug, 0, $max), '-');
		}
		return $slug . $suffix;
	}

	private function labelFor(ServerRollout $run): string {
		return self::instanceLabel((string)$run->get('sro_subject'), intval($run->key), (string)$run->get('sro_payload'));
	}

	// ------------------------------------------------------------ transitions

	/** ready -> creating -> booting: create the server with the first-boot script. No key installed, no password kept. */
	private function handleReady(ServerRollout $run): string {
		if (!$run->claimForCreate()) {
			return 'another worker is creating the server';
		}
		try {
			$driver = $this->driverFor($run);
			$this->choosePlace($run, $driver);
			$first_boot = $this->prepareFirstBoot($run);
			$region = (string)$run->get('sro_region');
			$opts = array(
				'label'  => $this->labelFor($run),
				'region' => $region,
				'type'   => (string)$run->get('sro_instance_type'),
				'image'  => $this->imageFor($driver),
			);
			$opts += $this->firstBootOptions($driver, $region, $first_boot);
		} catch (CloudComputeException $e) {
			// Nothing has been asked of the provider: a transient failure may try again.
			$run->eraseBundle();
			return $this->handleComputeFailure($run, $e, 'create', 'creating', 'ready');
		} catch (\Throwable $e) {
			$run->failIfLive('Could not prepare the server\'s first boot: ' . $e->getMessage());
			return 'first boot not prepared - failed';
		}

		try {
			$instance = $driver->createInstance($opts);
		} catch (CloudComputeException $e) {
			// A lost answer does not prove nothing was made: the run stays in
			// its claim, and stops naming the label if nothing comes of it.
			return $this->handleComputeFailure($run, $e, 'create');
		}

		$run->set('sro_instance_id', (string)$instance['id']);
		$run->set('sro_instance_ip', (string)($instance['ip'] ?? ''));
		$run->set('sro_instance_ipv6', (string)($instance['ipv6'] ?? ''));
		$run->set('sro_error', null);
		$run->save();
		if (!$run->moveStatus('creating', 'booting')) {
			error_log('ServerRolloutRunner: run ' . intval($run->key) . ' created server ' . (string)$instance['id']
				. ' but had already moved to ' . (string)$run->get('sro_status'));
			return 'server created, but the run had moved on';
		}
		return 'server created with its first-boot script, booting';
	}

	/**
	 * Stage everything the boot needs on the run, and render the script: the
	 * bundle and kit copies when the payload asks for them, a fresh run token,
	 * the payload's script with its fields. Saves.
	 *
	 * @return array{template:string, rendered:string, fields:array}
	 */
	private function prepareFirstBoot(ServerRollout $run): array {
		return $this->renderFirstBoot($run, $this->stage($run, self::firstBootSeconds($run)));
	}

	/** How long a first boot's token lives: the boot, the wait for the report, and some. */
	private static function firstBootSeconds(ServerRollout $run): int {
		return self::BOOT_TIMEOUT_SECONDS + $run->payload()->reportTimeoutSeconds() + 600;
	}

	/** Copy what the payload asks for onto the run and issue a fresh token for $ttl seconds. Saves; returns the token. */
	private function stage(ServerRollout $run, int $ttl): string {
		$boot = $run->payload()->firstBoot($run);
		if (!empty($boot['bundle'])) {
			$run->copyBundle();
			$run->copyAgentKit();
		} else {
			$run->set('sro_bundle_sha256', null);
			$run->set('sro_agent_sha256', null);
		}
		$token = $run->issueRunToken($ttl);
		$run->save();
		return $token;
	}

	/**
	 * The payload's script with every field written in: its own fields, this
	 * site's address, the run's id and $token, and the hashes of the copies
	 * stage() made.
	 *
	 * @return array{template:string, rendered:string, fields:array}
	 */
	private function renderFirstBoot(ServerRollout $run, string $token): array {
		$plane = rtrim((string)LibraryFunctions::get_absolute_url(), '/');
		if ($plane === '' || stripos($plane, 'https://') !== 0) {
			throw new RuntimeException('this site has no https address for the new server to call back to');
		}
		$boot = $run->payload()->firstBoot($run);
		$template = (string)($boot['template'] ?? '');
		$fields = FirstBootScript::normalise((array)($boot['fields'] ?? array()));
		foreach (self::RUNNER_FIELDS as $reserved) {
			if (array_key_exists($reserved, $fields)) {
				throw new RuntimeException('the payload sets ' . $reserved . ', which the run writes itself');
			}
		}
		if (!empty($boot['bundle'])) {
			$fields['BUNDLE_SHA256'] = (string)$run->get('sro_bundle_sha256');
			$fields['AGENT_SHA256'] = (string)$run->get('sro_agent_sha256');
		}
		$fields['PLANE'] = $plane;
		$fields['RUN_ID'] = (string)$run->key;
		$fields['RUN_TOKEN'] = $token;
		return array(
			'template' => $template,
			'rendered' => FirstBootScript::render($template, $fields),
			'fields'   => $fields,
		);
	}

	// ------------------------------------- a server the feature makes itself

	/**
	 * A feature that creates (or re-images) the server itself, in an account
	 * only it can reach (a site's provision), asks here for what carries the
	 * run's first boot: the run is staged with a fresh token, its script
	 * rendered, and the options for $driver's create or rebuild call returned.
	 * The run must be awaiting_grant; it stays there until attachServer().
	 * Asked again while its token lives, it hands out what was staged the first
	 * time, the token and the run's copies: a create that was never answered
	 * may have made its server all the same, and that is what it carries.
	 *
	 * @throws RuntimeException|InvalidArgumentException when the first boot cannot be prepared
	 * @throws CloudComputeException from the driver
	 */
	public function firstBootOptionsFor(ServerRollout $run, CloudComputeProvider $driver, string $region): array {
		if ((string)$run->get('sro_status') !== 'awaiting_grant') {
			throw new RuntimeException('the run is ' . (string)$run->get('sro_status') . ', not waiting for its server');
		}
		$run->set('sro_region', substr($region, 0, 50));
		$token = $run->unsealRunToken();
		if ($token !== '' && $run->runTokenMatches($token)) {
			$run->extendRunToken(self::firstBootSeconds($run));
			$run->save();
			$first_boot = $this->renderFirstBoot($run, $token);
		} else {
			$first_boot = $this->prepareFirstBoot($run);
		}
		return $this->firstBootOptions($driver, $region, $first_boot);
	}

	/**
	 * The feature's create or rebuild call came back with $instance: the run
	 * records the server and waits for it to boot and report, as a run that
	 * made its own server does. False when the run had already moved on.
	 */
	public function attachServer(ServerRollout $run, array $instance): bool {
		$run->set('sro_instance_id', (string)($instance['id'] ?? ''));
		$run->set('sro_instance_ip', (string)($instance['ip'] ?? ''));
		$run->set('sro_instance_ipv6', (string)($instance['ipv6'] ?? ''));
		$run->set('sro_error', null);
		$run->save();
		return $run->moveStatus('awaiting_grant', 'booting');
	}

	// ------------------------------------------------------ a brought server

	/**
	 * BROUGHT (D4): show a new command. A fresh code (the run's token, live
	 * BROUGHT_CODE_SECONDS) ends any earlier one; the servers seen and any
	 * confirmed address are forgotten; the run waits for a server to call.
	 * Returns the code the owner pastes at the script's prompt.
	 */
	public function openCommand(ServerRollout $run): string {
		$this->stage($run, ServerRollout::BROUGHT_CODE_SECONDS);
		$run->set('sro_seen_addresses', null);
		$run->set('sro_link_value', null);
		$run->set('sro_instance_ip', null);
		$run->set('sro_instance_ipv6', null);
		$run->set('sro_error', null);
		$run->save();
		if ($run->key && (string)$run->get('sro_status') !== 'waiting') {
			$run->moveStatus(array('awaiting_grant', 'ready', 'waiting', 'confirming', 'draining', 'provisioning'), 'waiting');
		}
		return $run->code();
	}

	/**
	 * BROUGHT: the owner says the server at $ip, which showed $match, is theirs.
	 * Its address becomes the one every later call must come from, a value is
	 * kept for linking its other address family, and the run waits for its
	 * report. False when no server at $ip has called with the code.
	 */
	public function confirmServer(ServerRollout $run, string $ip): bool {
		if (!in_array((string)$run->get('sro_status'), array('waiting', 'confirming'), true)) {
			return false;
		}
		foreach ($run->seen() as $entry) {
			if (IpAddress::same((string)$entry['ip'], $ip)) {
				$v6 = strpos((string)$entry['ip'], ':') !== false;
				$run->set($v6 ? 'sro_instance_ipv6' : 'sro_instance_ip', (string)$entry['ip']);
				$run->set('sro_link_value', bin2hex(random_bytes(16)));
				// The server now builds itself: the code lives as long as its
				// report may take, from now, whenever in its two hours it came.
				$run->extendRunToken($run->payload()->reportTimeoutSeconds() + 600);
				$run->set('sro_error', null);
				$run->save();
				return $run->moveStatus(array('waiting', 'confirming'), 'provisioning');
			}
		}
		return false;
	}

	/**
	 * BROUGHT: a server that called with the code is not the owner's. The code
	 * is out of their hands, so it ends at once and the run fails.
	 */
	public function refuseServer(ServerRollout $run, string $ip): void {
		$run->failIfLive('A server at ' . $ip . ' that is not yours called with this command\'s code, so the code was '
			. 'ended. Start again with a new command, and keep the code to yourself.');
	}

	/**
	 * BROUGHT: what the confirmed server is handed to run: the payload's script
	 * rendered with the run's own token.
	 */
	public function broughtScript(ServerRollout $run): string {
		return $this->renderFirstBoot($run, $run->unsealRunToken())['rendered'];
	}

	/** BROUGHT: a command nobody ran within its code's life ends. */
	private function awaitServer(ServerRollout $run): string {
		$expires = (string)$run->get('sro_run_token_expires');
		if ($expires !== '' && strtotime($expires . ' UTC') < time()) {
			$run->failIfLive('The command was not run within ' . intval(ServerRollout::BROUGHT_CODE_SECONDS / 3600)
				. ' hours, so its code has ended.' . ($run->isUpgrade()
					? ' The update did not happen: the server carries on as it was. Start the update again when you can '
						. 're-image it at once.'
					: ' Show a new command to try again.'));
			return 'code expired - failed';
		}
		return (string)$run->get('sro_status') === 'confirming' ? 'waiting for the owner to confirm the server' : 'waiting for the server';
	}

	/**
	 * Where and at what size the server is made, when the run does not say:
	 * the provider's default region, and its default plan there unless the
	 * payload needs more memory, when it is the smallest plan that has enough.
	 * Saves what it chose.
	 */
	private function choosePlace(ServerRollout $run, CloudComputeProvider $driver): void {
		if (trim((string)$run->get('sro_region')) !== '' && trim((string)$run->get('sro_instance_type')) !== '') {
			return;
		}
		if (!($driver instanceof CloudInstanceTypes)) {
			throw new CloudComputeException('This provider\'s driver does not say where or at what size to make a server; '
				. 'name the region and plan.', 400);
		}
		$region = trim((string)$run->get('sro_region'));
		if ($region === '') {
			$region = $driver->defaultRegion();
			$run->set('sro_region', substr($region, 0, 50));
		}
		if (trim((string)$run->get('sro_instance_type')) === '') {
			$type = $driver->defaultInstanceType($region);
			$need = $run->payload()->minimumMemoryMb();
			$plans = $driver->instanceTypes($region);
			$memory = array();
			foreach ($plans as $plan) {
				$memory[(string)$plan['id']] = intval($plan['memory_mb']);
			}
			if (($memory[$type] ?? $need) < $need) {
				$type = '';
				foreach ($plans as $plan) {
					if (intval($plan['memory_mb']) >= $need) {
						$type = (string)$plan['id'];
						break;
					}
				}
				if ($type === '') {
					throw new CloudComputeException('No plan in ' . $region . ' has the ' . $need . ' MB this server needs.', 400);
				}
			}
			$run->set('sro_instance_type', substr($type, 0, 50));
		}
		$run->save();
	}

	/** The create or rebuild options that carry the first boot. */
	private function firstBootOptions(CloudComputeProvider $driver, string $region, array $first_boot): array {
		if ($driver instanceof CloudFirstBootScript) {
			return $driver->firstBootOptions($region, $first_boot['rendered'], $first_boot['template'], $first_boot['fields']);
		}
		return array('user_data' => $first_boot['rendered']);
	}

	/** The image a server is installed from: the provider's Ubuntu, by its id. */
	private function imageFor(CloudComputeProvider $driver): string {
		if (!($driver instanceof CloudInstanceTypes)) {
			throw new CloudComputeException('This provider\'s driver does not say which image a server is installed from.', 400);
		}
		return $driver->defaultImage();
	}

	/**
	 * UPGRADE. Choose how the server is updated, once (D3a): re-image in
	 * place where the driver's rebuild carries a new first boot; else a new
	 * server and a swap of the two addresses where the driver swaps them;
	 * else a new server and the payload's public name moved to it; else
	 * refused, with nothing touched. A swap or rename moves the old server
	 * aside (sro_replaces_*) and creates the new one in its region, as a
	 * create does.
	 */
	private function startUpdate(ServerRollout $run): string {
		$path = (string)$run->get('sro_update_path');
		if ($path === '' && (string)$run->get('sro_target') === 'brought') {
			// A brought server: no provider to ask. Drain, then a new command
			// for the owner to run after re-imaging it at their provider.
			$run->set('sro_update_path', 'rerun');
			$run->save();
			$path = 'rerun';
		}
		if ($path === '') {
			try {
				$driver = $this->driverFor($run);
			} catch (CloudComputeException $e) {
				return $this->handleComputeFailure($run, $e, 'update');
			}
			if ($driver instanceof CloudRebuildFirstBoot) {
				$path = 'reimage';
			} elseif ($driver instanceof CloudAddressSwap) {
				$path = 'swap';
			} elseif ($run->payload()->addressName($run) !== '') {
				$path = 'rename';
			} else {
				$run->failIfLive(ComputeDriverRegistry::label((string)$run->get('sro_provider'))
					. ' can neither re-image a server with a new first-boot script nor swap two servers\' addresses, '
					. 'and this server has no public name to move, so it cannot be updated. Nothing on it was touched.');
				return 'no way to update - failed';
			}
			if ($path !== 'reimage') {
				$old_id = (string)$run->get('sro_instance_id');
				if ($old_id === '') {
					$run->failIfLive('This update has no server to replace.');
					return 'no server - failed';
				}
				try {
					$old = $driver->getInstance($old_id);
				} catch (CloudComputeException $e) {
					return $this->handleComputeFailure($run, $e, 'update');
				}
				$run->set('sro_replaces_instance_id', $old_id);
				$run->set('sro_replaces_ip', (string)($old['ip'] ?? '') ?: (string)$run->get('sro_instance_ip'));
				$run->set('sro_replaces_ipv6', (string)($old['ipv6'] ?? ''));
				if (trim((string)$run->get('sro_region')) === '' && (string)($old['region'] ?? '') !== '') {
					$run->set('sro_region', substr((string)$old['region'], 0, 50));
				}
				$run->set('sro_instance_id', null);
				$run->set('sro_instance_ip', null);
				$run->set('sro_instance_ipv6', null);
			}
			$run->set('sro_update_path', $path);
			$run->save();
		}
		return in_array($path, array('reimage', 'rerun'), true) ? $this->handleDraining($run) : $this->handleReady($run);
	}

	/**
	 * UPGRADE. ready|draining -> rebuilding once the payload allows the
	 * re-image: '' goes ahead, a reason waits for the next pass, a refusal
	 * fails the run with nothing on the server touched. A provider whose
	 * rebuild cannot carry a new first boot is refused first of all, before
	 * the payload empties anything.
	 */
	private function handleDraining(ServerRollout $run): string {
		if ((string)$run->get('sro_status') === 'ready' && !$run->moveStatus('ready', 'draining')) {
			return 'another worker moved the run';
		}
		$brought = (string)$run->get('sro_target') === 'brought';
		try {
			$driver = $brought ? null : $this->driverFor($run);
		} catch (CloudComputeException $e) {
			return $this->handleComputeFailure($run, $e, 'update');
		}
		if (!$brought && !($driver instanceof CloudRebuildFirstBoot)) {
			$run->failIfLive(ComputeDriverRegistry::label((string)$run->get('sro_provider'))
				. ' cannot re-image a server with a new first-boot script, so this server cannot be updated in place. '
				. 'Nothing on it was touched.');
			return 'provider cannot update in place - failed';
		}
		try {
			$wait = $run->payload()->beforeRebuild($run);
		} catch (RolloutRefused $e) {
			$run->failIfLive($e->getMessage());
			return 'refused before the re-image - failed';
		}
		if ($wait !== '') {
			$run->set('sro_error', mb_substr($wait, 0, 4000));
			$run->save();
			return 'waiting before the re-image: ' . $wait;
		}
		$run->set('sro_error', null);
		$run->save();
		if ($brought) {
			// The owner re-images the server at their provider and runs the
			// new command; the confirmed address is asked for again.
			$this->openCommand($run);
			$run->set('sro_error', 'Its stored mail was collected at ' . gmdate('H:i') . ' UTC. Re-image the server at your '
				. 'provider now, then run the command below on it: it keeps accepting mail until it is re-imaged, and '
				. 'mail that arrives in between is lost with the re-image (senders whose delivery is refused retry).');
			$run->save();
			return 'drained - waiting for the owner to re-image the server and run the command';
		}
		if (!$run->moveStatus('draining', 'rebuilding')) {
			return 'another worker moved the run';
		}
		return 'cleared for the re-image - rebuilding';
	}

	/**
	 * UPGRADE. rebuilding -> reimaging -> booting: one worker claims the
	 * re-image, then asks the provider to re-image the same server with a
	 * fresh first-boot script and run token. The server and its address
	 * survive.
	 */
	private function handleRebuilding(ServerRollout $run): string {
		if (!$run->moveStatus('rebuilding', 'reimaging')) {
			return 'another worker is re-imaging the server';
		}
		$instance_id = (string)$run->get('sro_instance_id');
		if ($instance_id === '') {
			$run->failIfLive('This update has no server to re-image.');
			return 'no server - failed';
		}
		try {
			$driver = $this->driverFor($run);
			// The region decides how the script is handed over; an update opened
			// from a feature's own row may not know it, so the provider is asked.
			if (trim((string)$run->get('sro_region')) === '') {
				$found = $driver->getInstance($instance_id);
				if ((string)($found['region'] ?? '') !== '') {
					$run->set('sro_region', substr((string)$found['region'], 0, 50));
				}
				if (!empty($found['ip'])) {
					$run->set('sro_instance_ip', (string)$found['ip']);
				}
				if (!empty($found['ipv6'])) {
					$run->set('sro_instance_ipv6', (string)$found['ipv6']);
				}
				$run->save();
			}
			$first_boot = $this->prepareFirstBoot($run);
			$opts = array('image' => $this->imageFor($driver))
				+ $this->firstBootOptions($driver, (string)$run->get('sro_region'), $first_boot);
		} catch (CloudComputeException $e) {
			$run->eraseBundle();
			return $this->handleComputeFailure($run, $e, 'rebuild', 'reimaging', 'rebuilding');
		} catch (\Throwable $e) {
			$run->failIfLive('Could not prepare the server\'s first boot: ' . $e->getMessage());
			return 'first boot not prepared - failed';
		}
		try {
			$instance = $driver->rebuildInstance($instance_id, $opts);
		} catch (CloudComputeException $e) {
			// As a create: a lost answer leaves the run in its claim.
			return $this->handleComputeFailure($run, $e, 'rebuild');
		}
		if (!empty($instance['ip'])) {
			$run->set('sro_instance_ip', (string)$instance['ip']);
		}
		if (!empty($instance['ipv6'])) {
			$run->set('sro_instance_ipv6', (string)$instance['ipv6']);
		}
		$run->set('sro_error', null);
		$run->save();
		if (!$run->moveStatus('reimaging', 'booting')) {
			return 'server re-imaging, but the run had moved on';
		}
		return 'server re-imaging with a fresh first-boot script, booting';
	}

	/** booting -> provisioning once the server runs with an address. */
	private function handleBooting(ServerRollout $run): string {
		try {
			$instance = $this->driverFor($run)->getInstance((string)$run->get('sro_instance_id'));
		} catch (CloudComputeException $e) {
			// A server the feature made in its own account (the payload names
			// the driver) already has its address from the create, and the
			// feature answers for that account: a poll the provider refuses
			// (a grant revoked while it boots) does not stop a server that
			// installs itself. Its report, or the report window, decides.
			if (method_exists($run->payload(), 'driver') && (string)$run->get('sro_instance_ip') !== '') {
				$run->set('sro_error', mb_substr('The provider could not be asked about the server (' . $e->getMessage()
					. '); waiting for its report.', 0, 4000));
				$run->save();
				return $run->moveStatus('booting', 'provisioning')
					? 'boot poll refused - waiting for the server to report in'
					: 'the run moved on while booting';
			}
			if ($this->ageSeconds($run) > self::BOOT_TIMEOUT_SECONDS) {
				$this->failWithCleanup($run, 'The server did not reach running within ' . intval(self::BOOT_TIMEOUT_SECONDS / 60)
					. ' minutes, and the provider could not be asked about it: ' . $e->getMessage());
				return 'boot timeout - failed';
			}
			return $this->handleComputeFailure($run, $e, 'boot-poll');
		}
		if ($instance['status'] !== 'running' || (string)$instance['ip'] === '') {
			if ($this->ageSeconds($run) > self::BOOT_TIMEOUT_SECONDS) {
				$this->failWithCleanup($run, 'The server did not reach running with a public address within '
					. intval(self::BOOT_TIMEOUT_SECONDS / 60) . ' minutes (status: ' . $instance['status'] . ').');
				return 'boot timeout - failed';
			}
			return 'still booting';
		}
		$run->set('sro_instance_ip', (string)$instance['ip']);
		if (!empty($instance['ipv6'])) {
			$run->set('sro_instance_ipv6', (string)$instance['ipv6']);
		}
		$run->save();
		if (!$run->moveStatus('booting', 'provisioning')) {
			return 'the run moved on while booting';
		}
		return 'boot complete - waiting for the server to build itself and report in';
	}

	/**
	 * creating or reimaging: a worker is asking the provider, or stopped
	 * part-way, or its answer was lost. After CREATE_CLAIM_MINUTES the run
	 * fails with $message, naming the server to look for: what the provider
	 * did is known only to the provider, and asking again could make a second
	 * server.
	 */
	private function awaitClaim(ServerRollout $run, string $message, string $waiting): string {
		if ($this->ageSeconds($run) < self::CREATE_CLAIM_MINUTES * 60) {
			return $waiting;
		}
		$run->failIfLive($message);
		return 'interrupted - failed';
	}

	/** provisioning: keep time. A server silent past the payload's window is failed. */
	private function awaitReport(ServerRollout $run): string {
		$limit = $run->payload()->reportTimeoutSeconds();
		if ($this->ageSeconds($run) > $limit) {
			$this->failWithCleanup($run, 'The server did not report in within ' . intval($limit / 60)
				. ((string)$run->get('sro_target') === 'brought'
					? ' minutes of being confirmed. It may be half built: re-image it at your provider before trying again; '
						. 'its log is /var/log/joinery-first-boot.log.'
					: ' minutes of booting. Its console log at the provider says what stopped it.'));
			return (string)$run->get('sro_status') === 'failed' ? 'report timeout - failed' : 'a report is being completed';
		}
		return 'waiting for the report';
	}

	// ----------------------------------------------------------- the report

	/**
	 * A report the endpoint has already matched to this run's live token and
	 * to one of its server's addresses. The payload checks the rest; the
	 * report then claims the token, so of two at once only one goes on, and
	 * the payload writes what its feature keeps. Then the run is done and its
	 * credentials erased.
	 *
	 * @throws RolloutRefused with a plain reason; the run stays where it was,
	 *         so the server's next report gets another go
	 */
	public function complete(ServerRollout $run, array $report, string $signature): void {
		$payload = $run->payload();
		$payload->verifyReport($run, $report, $signature);
		if (!$run->claimReport()) {
			throw new RolloutRefused('This run\'s report is already being taken.');
		}
		$path = $run->isUpgrade() ? (string)$run->get('sro_update_path') : '';
		if ($path === 'swap') {
			// The new server is believed; the feature moves to it once it holds
			// the old server's address (handleSwitching).
			$run->set('sro_report', json_encode($report, JSON_UNESCAPED_SLASHES));
			$run->set('sro_switch_step', 'drain');
			$run->set('sro_error', null);
			$run->save();
			$run->moveStatus(ServerRollout::REPORTING, 'switching');
			return;
		}
		try {
			$payload->complete($run, $report);
		} catch (\Throwable $e) {
			$run->releaseReport();
			throw $e;
		}
		if ($path === 'rename') {
			// The feature runs on the new server; the old one goes once the
			// payload's handOver() says so (handleHandingOver).
			$run->set('sro_error', null);
			$run->save();
			$run->moveStatus(ServerRollout::REPORTING, 'handing_over');
			return;
		}
		$this->finish($run, ServerRollout::REPORTING);
	}

	/** The run is done: done time, no error, every credential erased. */
	private function finish(ServerRollout $run, $from): void {
		if (!$run->moveStatus($from, 'done')) {
			error_log('ServerRolloutRunner: run ' . intval($run->key) . ' completed but was '
				. (string)$run->get('sro_status') . ' when it was to be marked done');
		}
		$run->set('sro_done_time', gmdate('Y-m-d H:i:s'));
		$run->set('sro_error', null);
		$run->eraseCredentials();
		// A payload that checks its feature once the run is done says so with
		// afterDone() (RolloutPayload). The run is done whatever the check finds.
		$payload = $run->payload();
		if (method_exists($payload, 'afterDone')) {
			try {
				$payload->afterDone($run);
			} catch (\Throwable $e) {
				error_log('ServerRolloutRunner: run ' . intval($run->key) . ' after-done check failed: ' . $e->getMessage());
			}
		}
	}

	// ------------------------------------------------- a replacing update

	/**
	 * UPGRADE by swap, one step a pass (sro_switch_step):
	 *
	 *   drain         the payload's beforeRebuild() on the old server (a relay
	 *                 refuses a shared one, and drains); a refusal deletes the
	 *                 new server and leaves the old one as it was
	 *   power_off     both off, where the provider swaps only stopped servers
	 *   swap          the two IPv4 addresses swapped
	 *   power_on      both on again (or rebooted, to take the address they hold)
	 *   wait_running  once both run, the new one at the old address: the run
	 *                 records which server holds which address now
	 *   complete      the payload's complete() with the old address, asked
	 *                 again next pass while it refuses
	 *   hand_over     the payload's handOver() with the old server at its new
	 *                 address, until it lets it go (a relay collects what the old
	 *                 server took after its drain)
	 *   retire_old    the old server deleted, its leftover address released
	 *
	 * A failure before the swap takes effect boots the old server again and
	 * deletes the new one; after it, both are kept, powered on, and named.
	 */
	private function handleSwitching(ServerRollout $run): string {
		$step = (string)$run->get('sro_switch_step') ?: 'drain';
		$old = $run->replaced();
		$new_id = (string)$run->get('sro_instance_id');
		try {
			$driver = $this->driverFor($run);
		} catch (CloudComputeException $e) {
			if ($this->ageSeconds($run) > self::SWITCH_TIMEOUT_SECONDS) {
				$run->failIfLive('The switch-over did not finish, and the provider can no longer be reached: '
					. $e->getMessage() . ' Look at servers ' . $new_id . ' and ' . $old['instance_id']
					. ' at the provider: either may be powered off.');
				return 'switch-over timeout - failed';
			}
			return $this->handleComputeFailure($run, $e, 'switch-over');
		}
		if ($this->ageSeconds($run) > self::SWITCH_TIMEOUT_SECONDS) {
			$this->failSwitch($run, $driver, $step, 'The switch-over did not finish within '
				. intval(self::SWITCH_TIMEOUT_SECONDS / 60) . ' minutes, at the ' . $step . ' step.');
			return 'switch-over timeout - failed';
		}
		try {
			switch ($step) {
				case 'drain':
					try {
						$wait = $run->payload()->beforeRebuild($run);
					} catch (RolloutRefused $e) {
						$this->failSwitch($run, $driver, $step, $e->getMessage());
						return 'refused before the switch-over - failed';
					}
					if ($wait !== '') {
						return $this->note($run, 'waiting before the switch-over: ' . $wait, $wait);
					}
					return $this->nextStep($run, $driver instanceof CloudSwapWhileStopped ? 'power_off' : 'swap');
				case 'power_off':
					$off = 0;
					foreach (array($old['instance_id'], $new_id) as $id) {
						$status = (string)$driver->getInstance($id)['status'];
						if (in_array($status, self::OFF_STATES, true)) {
							$off++;
						} elseif ($status === 'running') {
							$driver->shutdownInstance($id);
						}
					}
					return $off === 2 ? $this->nextStep($run, 'swap') : 'powering both servers off';
				case 'swap':
					if (!($driver instanceof CloudAddressSwap)) {
						throw new CloudComputeException('This provider\'s driver no longer swaps addresses.', 400);
					}
					// Every time: the driver skips an address already in place,
					// so a swap stopped half-way is finished, not skipped.
					$driver->assignIpv4((string)$run->get('sro_region'),
						array($old['ip'] => $new_id, (string)$run->get('sro_instance_ip') => $old['instance_id']));
					return $this->nextStep($run, 'power_on');
				case 'power_on':
					foreach (array($old['instance_id'], $new_id) as $id) {
						$status = (string)$driver->getInstance($id)['status'];
						if (in_array($status, self::OFF_STATES, true)) {
							$driver->bootInstance($id);
						} elseif ($status === 'running' && !($driver instanceof CloudSwapWhileStopped)) {
							$driver->rebootInstance($id);
						}
					}
					return $this->nextStep($run, 'wait_running');
				case 'wait_running':
					$now = $driver->getInstance($new_id);
					$then = $driver->getInstance($old['instance_id']);
					if ($now['status'] !== 'running' || (string)$now['ip'] !== $old['ip'] || $then['status'] !== 'running') {
						return 'waiting for both servers to run, the new one at ' . $old['ip'];
					}
					// The addresses have changed hands: the run names each server
					// by the address it holds now.
					if ((string)$run->get('sro_replaces_ip') === $old['ip']) {
						$run->set('sro_replaces_ip', (string)$then['ip']);
						$run->set('sro_replaces_ipv6', (string)($then['ipv6'] ?? ''));
						$run->set('sro_instance_ip', $old['ip']);
						$run->set('sro_instance_ipv6', (string)($now['ipv6'] ?? ''));
						$run->save();
					}
					return $this->nextStep($run, 'complete');
				case 'complete':
					// Its own step: the addresses are already recorded as moved,
					// so a refusal here is simply asked again next pass.
					$report = json_decode((string)$run->get('sro_report'), true);
					$report = is_array($report) ? $report : array();
					$report['public_ip'] = (string)$run->get('sro_instance_ip');
					try {
						$run->payload()->complete($run, $report);
					} catch (RolloutRefused $e) {
						return $this->note($run, 'the new server is not ready yet: ' . $e->getMessage(), $e->getMessage());
					}
					return $this->nextStep($run, 'hand_over');
				case 'hand_over':
					try {
						$wait = $run->payload()->handOver($run, $run->replaced());
					} catch (RolloutRefused $e) {
						$this->failSwitch($run, $driver, $step, $e->getMessage());
						return 'refused during the hand-over - failed';
					}
					if ($wait !== '') {
						return $this->note($run, 'handing over: ' . $wait, $wait);
					}
					return $this->nextStep($run, 'retire_old');
				case 'retire_old':
					return $this->retireOld($run, $driver, 'switching');
			}
		} catch (CloudComputeException $e) {
			$code = (int)$e->getCode();
			if ($code >= 400 && $code < 500 && $code !== 429) {
				$this->failSwitch($run, $driver, $step, 'The provider refused the switch-over at the ' . $step . ' step: '
					. $e->getMessage());
				return 'switch-over refused - failed';
			}
			return $this->note($run, 'switch-over transient error - will retry', 'Transient (switch-over): ' . $e->getMessage());
		}
		return 'nothing to do';
	}

	/**
	 * A swap that cannot go on. Before the addresses have changed hands the old
	 * server is booted again if it was powered off and the new one is deleted
	 * (when the payload allows), so the feature is as it was. After, both are
	 * booted and kept, and the run says which holds which address.
	 */
	private function failSwitch(ServerRollout $run, CloudComputeProvider $driver, string $step, string $why): void {
		$old = $run->replaced();
		$new_id = (string)$run->get('sro_instance_id');
		$swapped = false;
		try {
			$swapped = (string)$driver->getInstance($new_id)['ip'] === (string)$run->get('sro_replaces_ip')
				|| in_array($step, array('power_on', 'wait_running', 'complete', 'hand_over', 'retire_old'), true);
		} catch (\Throwable $e) {
			$swapped = !in_array($step, array('drain', 'power_off'), true);
		}
		// A swap stopped half-way may have taken either address off its server
		// (every address is unassigned before any is assigned): each is put
		// back before the old server is booted, so the new server's goes with
		// it when it is deleted instead of staying billed on no server.
		$unattached = false;
		$new_unattached = false;
		if (!$swapped && $step === 'swap' && $driver instanceof CloudAddressSwap) {
			$home = array($old['ip'] => $old['instance_id']);
			if ((string)$run->get('sro_instance_ip') !== '' && $new_id !== '') {
				$home[(string)$run->get('sro_instance_ip')] = $new_id;
			}
			foreach ($home as $address => $server) {
				try {
					if (!in_array((string)$address, (array)($driver->addressReport($server)['ipv4_public'] ?? array()), true)) {
						$driver->assignIpv4((string)$run->get('sro_region'), array((string)$address => $server));
					}
				} catch (\Throwable $e) {
					if ($server === $old['instance_id']) {
						$unattached = true;
					} else {
						$new_unattached = true;
					}
					error_log('ServerRolloutRunner: run ' . intval($run->key) . ' could not put ' . $address . ' back on '
						. $server . ': ' . $e->getMessage());
				}
			}
		}
		$booted = array();
		foreach ($swapped ? array($old['instance_id'], $new_id) : array($old['instance_id']) as $id) {
			try {
				if (in_array((string)$driver->getInstance($id)['status'], self::OFF_STATES, true)) {
					$driver->bootInstance($id);
					$booted[] = $id;
				}
			} catch (\Throwable $e) {
				error_log('ServerRolloutRunner: run ' . intval($run->key) . ' could not boot server ' . $id . ': ' . $e->getMessage());
			}
		}
		if (!$swapped) {
			$delete = $run->payload()->deleteOnFailure();
			// A swap stopped half-way may have marked either address kept: each
			// goes with its server again, before the new server is deleted. An
			// old address not back on its server stays kept, for the owner.
			$released = array('retry' => array(), 'kept' => array());
			if ($step === 'swap') {
				$released = $this->releaseAddresses($run, $driver,
					$unattached ? array((string)$run->get('sro_instance_ip')) : array($old['ip'], (string)$run->get('sro_instance_ip')));
			}
			$state = $unattached
				? ' The old server ' . $old['instance_id'] . ' may have lost its address ' . $old['ip']
					. ': put it back on that server at the provider.'
				: ' The old server ' . $old['instance_id'] . ' (' . $old['ip'] . ') carries on' . ($booted ? ', powered on again' : '') . '.';
			$state .= $new_unattached ? ' The new server\'s address ' . (string)$run->get('sro_instance_ip')
				. ' may be on no server: delete it at the provider if so, or it stays billed.' : '';
			if ($run->failIfLive($why . $state . ($delete ? ' The new one was deleted.' : ' The new one, ' . $new_id
					. ', was kept.') . $this->keptWords($released)) && $delete && $new_id !== '') {
				$this->deleteServer($driver, $new_id);
			}
			return;
		}
		// Both servers are kept for the owner to sort out; each address goes
		// with whichever server holds it when that server is deleted.
		$released = $this->releaseAddresses($run, $driver,
			array((string)$run->get('sro_instance_ip'), (string)$run->get('sro_replaces_ip')));
		$run->failIfLive($why . ' The addresses had already changed hands: the new server ' . $new_id . ' holds '
			. (string)$run->get('sro_instance_ip') . ' and the old one ' . $old['instance_id'] . ' holds '
			. (string)$run->get('sro_replaces_ip') . '. Both were kept'
			. ($booted ? ' and powered on again (' . implode(', ', $booted) . ')' : '') . '.' . $this->keptWords($released));
	}

	/**
	 * UPGRADE by rename: the feature runs on the new server. Each pass asks
	 * the payload's handOver() until it lets the old server go, then deletes
	 * the old server and the run is done. A refusal fails the run and deletes
	 * neither.
	 */
	private function handleHandingOver(ServerRollout $run): string {
		$old = $run->replaced();
		try {
			$wait = $run->payload()->handOver($run, $old);
		} catch (RolloutRefused $e) {
			$run->failIfLive($e->getMessage() . ' The new server is ' . (string)$run->get('sro_instance_id')
				. ', the old one ' . $old['instance_id'] . '; neither was deleted.');
			return 'refused during the hand-over - failed';
		}
		if ($wait !== '') {
			return $this->note($run, 'handing over: ' . $wait, $wait);
		}
		if ($old['instance_id'] === '' || (string)$run->get('sro_target') !== 'made') {
			$this->finish($run, 'handing_over');
			return 'handed over';
		}
		try {
			$driver = $this->driverFor($run);
		} catch (CloudComputeException $e) {
			return $this->handleComputeFailure($run, $e, 'hand-over');
		}
		return $this->retireOld($run, $driver, 'handing_over');
	}

	/**
	 * Delete the server an update replaced, releasing an address the provider
	 * would otherwise keep. A transient failure is tried again next pass; a
	 * refusal ends the run done, naming the server still to delete.
	 */
	private function retireOld(ServerRollout $run, CloudComputeProvider $driver, string $from): string {
		$old = $run->replaced();
		// Both addresses a swap moved go with their servers again, as a new
		// server's do: the old server's final one now, and the one the new
		// server took over whenever it is deleted. Released before the delete,
		// so an address is never left behind kept on a server that is gone.
		$addresses = array($old['ip']);
		if ((string)$run->get('sro_update_path') === 'swap') {
			$addresses[] = (string)$run->get('sro_instance_ip');
		}
		$released = $this->releaseAddresses($run, $driver, $addresses);
		if ($released['retry']) {
			return $this->note($run, 'releasing addresses - will retry', 'Letting ' . implode(' and ', $released['retry'])
				. ' go with its server did not go through; trying again.');
		}
		$outcome = $this->deleteServer($driver, $old['instance_id']);
		if ($outcome === 'retry') {
			return $this->note($run, 'deleting the old server - will retry', 'Deleting the old server ' . $old['instance_id']
				. ' did not go through; trying again.');
		}
		$this->finish($run, $from);
		$left = array();
		if ($outcome !== '') {
			$left[] = 'the old server ' . $old['instance_id'] . ' (' . $old['ip'] . ') could not be deleted: ' . $outcome
				. ' Delete it at the provider.';
		}
		foreach ($released['kept'] as $address => $why) {
			$left[] = 'the address ' . $address . ' is still kept at the provider after its server is deleted: ' . $why
				. ' Release it there.';
		}
		if ($left) {
			$run->set('sro_error', mb_substr('Done, but ' . implode(' And ', $left), 0, 4000));
			$run->save();
			return 'done; something was left at the provider';
		}
		return 'done; the old server is deleted';
	}

	/**
	 * Let each address go with the server holding it (CloudAddressRelease),
	 * undoing the keep a swap put on it. Returns the addresses whose release
	 * failed for a moment ('retry') and those the provider refused ('kept',
	 * address => why). An address the provider no longer has is gone already.
	 */
	private function releaseAddresses(ServerRollout $run, CloudComputeProvider $driver, array $addresses): array {
		$out = array('retry' => array(), 'kept' => array());
		if (!($driver instanceof CloudAddressRelease)) {
			return $out;
		}
		foreach (array_unique(array_filter(array_map('strval', $addresses), 'strlen')) as $address) {
			try {
				$driver->releaseAddressWithServer($address);
			} catch (CloudComputeException $e) {
				$code = (int)$e->getCode();
				if ($code === 404) {
					continue;
				}
				error_log('ServerRolloutRunner: run ' . intval($run->key) . ' could not release ' . $address . ': ' . $e->getMessage());
				if ($code >= 400 && $code < 500 && $code !== 429) {
					$out['kept'][$address] = $e->getMessage();
				} else {
					$out['retry'][] = $address;
				}
			} catch (\Throwable $e) {
				error_log('ServerRolloutRunner: run ' . intval($run->key) . ' could not release ' . $address . ': ' . $e->getMessage());
				$out['retry'][] = $address;
			}
		}
		return $out;
	}

	/** Words for addresses a failed run could not release: '' when there are none. */
	private function keptWords(array $released): string {
		$kept = array_merge($released['retry'], array_keys($released['kept']));
		return $kept ? ' ' . implode(' and ', $kept) . (count($kept) === 1 ? ' is' : ' are')
			. ' still kept at the provider after its server is deleted: release '
			. (count($kept) === 1 ? 'it' : 'them') . ' there when the servers go.' : '';
	}

	/** Move a swap to its next step. The switch-over's clock runs from when it began. */
	private function nextStep(ServerRollout $run, string $step): string {
		$run->set('sro_switch_step', $step);
		$run->set('sro_error', null);
		$run->save();
		return 'switch-over: ' . $step;
	}

	/** Record what the run waits on (shown on the page) and say it. */
	private function note(ServerRollout $run, string $said, string $shown): string {
		$run->set('sro_error', mb_substr($shown, 0, 4000));
		$run->save();
		return $said;
	}

	/**
	 * Delete a server an update is done with (or the new one of a swap that
	 * could not go on): '' when it is gone (or was already), 'retry' for a
	 * transient failure, else the provider's refusal.
	 */
	private function deleteServer(CloudComputeProvider $driver, string $instance_id): string {
		if ($instance_id === '') {
			return '';
		}
		try {
			$driver->deleteInstance($instance_id);
			return '';
		} catch (CloudComputeException $e) {
			$code = (int)$e->getCode();
			if ($code === 404) {
				return '';
			}
			return ($code >= 400 && $code < 500 && $code !== 429) ? $e->getMessage() : 'retry';
		} catch (\Throwable $e) {
			return 'retry';
		}
	}

	/**
	 * The first-boot script stopped and said so: keep the end of its log and
	 * fail the run, deleting the server when the payload allows it.
	 */
	public function reportFailed(ServerRollout $run, string $log): void {
		$log = trim(str_replace("\r", '', $log));
		$tail = mb_substr($log, -ServerRolloutEndpoint::FAILED_LOG_MAX);
		$lines = array_values(array_filter(explode("\n", $tail), 'strlen'));
		$run->set('sro_failed_log', $tail !== '' ? $tail : null);
		$run->save();
		$this->failWithCleanup($run, 'The server\'s first boot stopped'
			. ($lines ? ': ' . mb_substr((string)end($lines), 0, 300) : '.'));
	}

	// --------------------------------------------------------------- plumbing

	/**
	 * A provider call failed. 4xx (but 429) is terminal. Anything else is
	 * recorded and tried on the next pass; when $from and $back are given
	 * (nothing was asked of the provider yet) the run moves back from its
	 * claim to $back first.
	 */
	private function handleComputeFailure(ServerRollout $run, CloudComputeException $e, string $phase,
			string $from = '', string $back = ''): string {
		$code = (int)$e->getCode();
		if ($code >= 400 && $code < 500 && $code !== 429) {
			$this->failWithCleanup($run, 'The provider refused the ' . $phase . ': ' . $e->getMessage());
			return $phase . ' failed';
		}
		$run->set('sro_error', mb_substr('Transient (' . $phase . '): ' . $e->getMessage(), 0, 4000));
		$run->save();
		if ($from !== '' && $back !== '') {
			$run->moveStatus($from, $back);
		}
		return $phase . ' transient error - will retry';
	}

	/**
	 * Terminal failure: fail the run, and when this call is the one that
	 * failed it, delete the server it created if the payload allows it. The
	 * driver is taken first: failing the run erases the credential it needs.
	 */
	private function failWithCleanup(ServerRollout $run, string $message): void {
		$driver = null;
		$instance_id = (string)$run->get('sro_instance_id');
		if ($this->mayDelete($run)) {
			try {
				$driver = $this->driverFor($run);
			} catch (\Throwable $e) {
				error_log('ServerRolloutRunner: cleanup of run ' . intval($run->key) . ' has no driver: ' . $e->getMessage());
			}
		}
		if (!$run->failIfLive($message) || $driver === null) {
			return;
		}
		try {
			$driver->deleteInstance($instance_id);
		} catch (\Throwable $e) {
			error_log('ServerRolloutRunner: cleanup of run ' . intval($run->key) . ' could not delete server '
				. $instance_id . ': ' . $e->getMessage() . ' - it may still exist at the provider.');
		}
	}

	/**
	 * May a failure delete this run's server: only one it created (never an
	 * update's, never a brought one), and only for a payload that allows it.
	 */
	private function mayDelete(ServerRollout $run): bool {
		if ((string)$run->get('sro_target') !== 'made' || (string)$run->get('sro_instance_id') === '') {
			return false;
		}
		// An update deletes only the new server a replacing update made, and
		// only before the switch-over begins.
		if ($run->isUpgrade() && (!$run->replacesServer()
				|| in_array((string)$run->get('sro_status'), array('switching', 'handing_over'), true))) {
			return false;
		}
		try {
			return $run->payload()->deleteOnFailure();
		} catch (\Throwable $e) {
			return false;
		}
	}

	/** Seconds since the run's status last moved. */
	private function ageSeconds(ServerRollout $run): int {
		$since = (string)($run->get('sro_status_time') ?: $run->get('sro_create_time'));
		$at = $since !== '' ? strtotime($since . ' UTC') : false;
		return $at === false ? 0 : time() - $at;
	}

	/**
	 * The driver acting for this run: a held account's, when the run names one
	 * (and Server Manager, which keeps the accounts, is active), else the
	 * provider's driver with the token pasted for this act.
	 *
	 * @throws CloudComputeException when there is no credential or no driver
	 */
	public function driverFor(ServerRollout $run): CloudComputeProvider {
		if (self::$driver_factory !== null) {
			return call_user_func(self::$driver_factory, $run);
		}
		// A feature that makes the server itself holds its credential (RolloutPayload).
		$payload = $run->payload();
		if (method_exists($payload, 'driver')) {
			return $payload->driver($run);
		}
		$account_id = intval($run->get('sro_cloud_account_id'));
		if ($account_id > 0) {
			if (!class_exists('OperatorCloudAccount')) {
				throw new CloudComputeException('This run uses a cloud account Server Manager keeps, and Server Manager is not active.', 400);
			}
			$account = new OperatorCloudAccount($account_id, TRUE);
			if (!$account->usable()) {
				$reason = $account->key ? $account->unusable_reason() : '';
				throw new CloudComputeException($reason !== '' ? $reason : 'The cloud account this run uses cannot be used.', 400);
			}
			return $account->driver();
		}
		$token = $run->unsealToken();
		if ($token === '') {
			throw new CloudComputeException('The run holds no provider credential; start it again to give one.', 400);
		}
		return ComputeDriverRegistry::driver((string)$run->get('sro_provider'), $token);
	}
}
