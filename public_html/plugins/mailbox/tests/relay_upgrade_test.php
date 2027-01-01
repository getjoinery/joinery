<?php
/** @joinery-test
 * name: relay_upgrade
 * tier: safe
 * env: any
 * needs: []
 * covers: [public_html/plugins/mailbox/provisioning/provision_relay.sh, public_html/plugins/mailbox/provisioning/relay-sealer/**, public_html/plugins/mailbox/provisioning/bin/**, public_html/plugins/mailbox/includes/relay_section.php, public_html/plugins/mailbox/includes/relay_admin.php]
 */
/**
 * Upgrading a relay nobody can log in to.
 *
 * A cloud-provisioned relay has no shell credential in existence: the root
 * password is random and discarded, sshd is key-only, and the platform's per-run
 * key is erased at the run's terminal state. So new code reaches a relay by
 * replacing the machine's contents — drain the spool, rebuild the instance in
 * place, run the provisioning script again
 * (specs/mailbox_relay_upgrade_without_server_manager.md).
 *
 * The assertions that matter most, and why:
 *
 *   - The DRAIN GATE. A wipe destroys whatever the platform has not pulled, so a
 *     held blob or a stalled drain must stop the run. This is the only thing
 *     standing between an elective upgrade and destroyed mail.
 *   - A failed upgrade must never DELETE the instance. Every cleanup path in the
 *     server rollout runner funnels through failWithCleanup(), which deletes only
 *     what ServerRolloutRunner::mayDelete() allows: a provision run's own server,
 *     never an upgrade's, which is the customer's working relay.
 *
 * The relay's run is a server rollout (specs/server_rollouts.md WP2): the drain,
 * the relay row and the dashboard card are RelayRolloutPayload's; the states,
 * the order and the cleanup are ServerRolloutRunner's.
 *   - version_compare(), never string comparison. '2.10' < '2.9' is true as text,
 *     which would silently stop offering upgrades one minor bump after the tenth.
 *   - Queue depth is emitted at one tenant and withheld at two — on a shard the
 *     Postfix queue is shared, so its depth reads out other tenants' volume.
 *
 *   - A relay that answers /health is watched there, never by dialling port 25:
 *     no machine of ours dials 25, so a plane that did would call every relay down.
 *
 * Run: php plugins/mailbox/tests/relay_upgrade_test.php
 *
 * @version 1.8
 * @version 1.7 - on both routes, a relay that cannot say whether others share it is said to be one that cannot
 * @version 1.6 - an update says how many queued messages it would lose, on the owner's own server too
 * @version 1.5 - what a run under way says: an update that keeps its server never reads as making one
 * @version 1.4 - the Relay section's short status: Working, or only what is wrong or under way; an old test says nothing
 * @version 1.3 - the relay's run is a server rollout: the checks read RelayRolloutPayload and ServerRolloutRunner
 * @version 1.2 - every column uptimeCheckFor sets takes its value: no null into a NOT NULL column
 * @version 1.1 - how the plane watches a relay (uptimeCheckFor, ANSWERS_HEALTH)
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
require_once(PathHelper::getIncludePath('plugins/mailbox/data/mailbox_relays_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/RelayVersion.php'));

/** The relay's payload (drain, row, dashboard card) and the core run that drives it (specs/server_rollouts.md WP2). */
function ru_payload_source(): string {
	return (string)@file_get_contents(PathHelper::getIncludePath('plugins/mailbox/includes/RelayRolloutPayload.php'));
}
function ru_runner_source(): string {
	return (string)@file_get_contents(PathHelper::getIncludePath('includes/server_rollout/ServerRolloutRunner.php'));
}

class RelayUpgradeTest {
	/** The sealer's go.mod as the shipped RELAY_VERSION builds it. */
	const SEALER_GO_MOD = '163debcacbdbd101c03f61e0d039703a814036bd6caba9bfb941203b21c7a67f';


	function run() {
		section('Shipped version');
		$this->assertShippedVersion();

		section('Version comparison');
		$this->assertComparison();

		section('Which control is offered');
		$this->assertOffers();

		section('How the plane watches a relay');
		$this->assertUptimeCheck();

		section('Queue depth is gated on a fleet-of-one');
		$this->assertQueueGate();

		section('The shared-relay wipe guard');
		$this->assertSoleGuard();

		section('An update says what it would lose, whoever re-images the server');
		$this->assertQueueWarning();

		section('Queue depth: absent is not zero');
		$this->assertAbsentIsNotZero();

		section('A failed upgrade destroys nothing');
		$this->assertUpgradeNeverDestroys();

		section('The drain gate');
		$this->assertDrainGate();

		section('An upgrade updates its relay rather than minting a second');
		$this->assertNoSecondRelayRow();

		section('The re-imaged machine is a new identity on the same row');
		$this->assertHostKeyForgotten();

		section('The shard version comes from its birth report');
		$this->assertShardMarker();

		section('A run under way: an update that keeps its server never reads as making one');
		$this->assertRunWords();

		section('The status: Working, or only what is wrong or under way');
		$this->assertStatus();
	}

	// ---------------------------------------------------------------- versions

	/**
	 * The shipped version is parsed from the script that already declares it, so a
	 * bump has one place to happen. If the declaration's SHAPE changes, this fails
	 * here rather than silently reading '' — which would read as unknown and offer
	 * an upgrade on every healthy relay.
	 */
	private function assertShippedVersion() {
		$shipped = RelayVersion::shipped();
		check($shipped !== '', 'a shipped relay version is found in provision_relay.sh',
			'got: ' . var_export($shipped, true));
		check(preg_match('/^\d+(\.\d+)*$/', $shipped) === 1,
			'the shipped version is dotted-numeric', 'got: ' . $shipped);

		// Asserted against the file so the parser and the declaration cannot drift.
		$source = (string)@file_get_contents(
			PathHelper::getIncludePath('plugins/mailbox/provisioning/provision_relay.sh'));
		check(strpos($source, 'RELAY_VERSION="' . $shipped . '"') !== false,
			'the parsed version is the one the script declares');

		// A relay is told to rebuild by RELAY_VERSION alone. The sealer's Go release
		// and modules are pinned here, so that raising them comes with a new version;
		// without one no running relay ever gets them.
		$go_mod = PathHelper::getIncludePath('plugins/mailbox/provisioning/relay-sealer/go.mod');
		check(hash_file('sha256', $go_mod) === self::SEALER_GO_MOD,
			"the sealer's go.mod is the one RELAY_VERSION " . $shipped . ' stands for (a change needs a RELAY_VERSION bump, then this hash)',
			(string)hash_file('sha256', $go_mod));

		// The version HISTORY comments above the declaration ("# Version: 2.2 - ...")
		// must never be mistaken for it — hence the line anchor in the pattern.
		check(strpos($source, '# Version: ') !== false,
			'the script carries version history comments the parser must skip');
	}

	private function assertComparison() {
		$this->eq(RelayVersion::CURRENT, RelayVersion::compare('2.3', '2.3'), 'same version reads current');
		$this->eq(RelayVersion::BEHIND,  RelayVersion::compare('2.2', '2.3'), 'older reads behind');
		$this->eq(RelayVersion::AHEAD,   RelayVersion::compare('2.4', '2.3'), 'newer reads ahead');
		$this->eq(RelayVersion::UNKNOWN, RelayVersion::compare('',    '2.3'), 'no answer reads unknown');

		// The off-by-one-decade bug a string comparison ships silently: '2.10' is
		// LESS than '2.9' as text, so a relay would report itself current forever
		// after the tenth minor release.
		$this->eq(RelayVersion::AHEAD, RelayVersion::compare('2.10', '2.9'),
			'2.10 is ahead of 2.9, not behind (version_compare, not strcmp)');
		$this->eq(RelayVersion::BEHIND, RelayVersion::compare('2.9', '2.10'),
			'2.9 is behind 2.10');
		check('2.10' < '2.9', 'string comparison really would get this wrong — hence the guard above');

		// Garbage in reads as unknown, which offers the upgrade: a relay that
		// cannot say what it runs is a relay nobody can vouch for.
		$this->eq(RelayVersion::UNKNOWN, RelayVersion::compare('PONG main', '2.3'),
			'a legacy PONG answer reads unknown');
		// '' is a real empty shipped version, NOT "go look it up" — a deployment
		// that cannot read provision_relay.sh must not report every relay current.
		$this->eq(RelayVersion::UNKNOWN, RelayVersion::compare('2.3', ''),
			'an empty shipped version reads unknown rather than matching anything');
		$this->eq(RelayVersion::CURRENT, RelayVersion::compare(RelayVersion::shipped()),
			'omitting the shipped version looks it up');
	}

	private function assertOffers() {
		check(RelayVersion::offersUpgrade(RelayVersion::BEHIND),  'behind offers the upgrade');
		check(RelayVersion::offersUpgrade(RelayVersion::UNKNOWN), 'unknown offers the upgrade');
		check(!RelayVersion::offersUpgrade(RelayVersion::CURRENT), 'current offers nothing');
		// Replacing newer code with older code is a downgrade wearing an upgrade's
		// label; the honest reading is that the DEPLOYMENT is behind.
		check(!RelayVersion::offersUpgrade(RelayVersion::AHEAD),
			'ahead offers nothing — the site is the thing that is behind');
	}

	/** What both routes that wipe the server say first: what is in the Postfix queue, and whether others may be on it. */
	private function assertQueueWarning() {
		require_once(PathHelper::getIncludePath('plugins/mailbox/includes/relay_section.php'));
		$page = new AdminPage();
		foreach (array('cloud' => 'the platform re-images', 'brought' => 'the owner re-images') as $route => $who) {
			$render = function ($queue) use ($page, $route): string {
				return html_entity_decode(mailbox_relay_upgrade_control($page, 7,
					array('route' => $route, 'sole' => true, 'queue' => $queue), false, 'linode'), ENT_QUOTES);
			};
			$html = $render(3);
			$said = substr_count($html, '3 message(s) are still queued on the relay and would be lost.');
			check($said === 2, $who . ': a queue of three is named beside the button and in the confirmation', $said . ' time(s)');
			check(strpos($render(0), 'queued on the relay') === false, $who . ': an empty queue is not mentioned');
			check(strpos($render(null), 'queued on the relay') === false, $who . ': nor is one the relay does not report');

			// The answer to this question is what sends shared_ack, so it has to be asked.
			$asked = function ($sole) use ($page, $route): array {
				$html = html_entity_decode(mailbox_relay_upgrade_control($page, 7,
					array('route' => $route, 'sole' => $sole, 'queue' => 0), false, 'linode'), ENT_QUOTES);
				return array('confirmation' => strpos($html, 'too old to report whether other deployments share it') !== false,
					'beside' => strpos($html, 'confirm it serves only this site') !== false,
					'sent' => strpos($html, 'shared_ack') !== false);
			};
			check($asked(null) === array('confirmation' => true, 'beside' => true, 'sent' => true),
				$who . ': a relay that cannot say whether others share it is named so in the confirmation and beside the button',
				json_encode($asked(null)));
			check($asked(true) === array('confirmation' => false, 'beside' => false, 'sent' => false),
				$who . ': one that says it is alone is not', json_encode($asked(true)));
		}
	}

	/**
	 * A relay from 3.7 dials its own Postfix and answers GET /health; the plane
	 * asks there over HTTPS. Only a relay too old to answer keeps the port 25
	 * check, until its update re-attaches it.
	 */
	private function assertUptimeCheck() {
		$new = RelayRolloutPayload::uptimeCheckFor('mx.example.test', '3.7');
		$this->eq('http_status', $new['mgn_uptime_check_type'] ?? null, 'a 3.7 relay is checked over HTTP');
		$this->eq('https://mx.example.test/health', $new['mgn_health_check_url'] ?? null,
			'at /health under its mail hostname');
		check(array_key_exists('mgn_uptime_tcp_port', $new) && $new['mgn_uptime_tcp_port'] === 0,
			'and its port 25 setting is cleared to 0, no port');

		$this->eq('http_status', RelayRolloutPayload::uptimeCheckFor('mx.example.test', '3.10')['mgn_uptime_check_type'],
			'3.10 answers /health too (version_compare, not text)');

		$old = RelayRolloutPayload::uptimeCheckFor('mx.example.test', '3.6');
		$this->eq('tcp_port', $old['mgn_uptime_check_type'], 'a 3.6 relay has no /health, so it keeps the TCP check');
		$this->eq(25, $old['mgn_uptime_tcp_port'], 'on port 25');
		check(array_key_exists('mgn_health_check_url', $old) && $old['mgn_health_check_url'] === null,
			'with no health URL left over');

		$this->eq('tcp_port', RelayRolloutPayload::uptimeCheckFor('mx.example.test', '')['mgn_uptime_check_type'],
			'an unknown version is not assumed to answer /health');
		$this->eq('tcp_port', RelayRolloutPayload::uptimeCheckFor('', '3.7')['mgn_uptime_check_type'],
			'no mail hostname leaves nothing to ask over HTTPS');

		// A null into a NOT NULL column fails the node save, which attachNode
		// catches and logs: the relay would stay on the old check, silently.
		// ManagedNode is server_manager's, which a site without it does not load.
		$specs = class_exists('ManagedNode') ? ManagedNode::$field_specifications : array();
		foreach ($specs ? array($new, $old) : array() as $columns) {
			foreach ($columns as $column => $value) {
				check(isset($specs[$column]), $column . ' is a ManagedNode column');
				check($value !== null || ($specs[$column]['is_nullable'] ?? true) !== false,
					$column . ' is never set to null when the column refuses null',
					'set to null on a ' . $columns['mgn_uptime_check_type'] . ' check');
			}
		}

		check(RelayVersion::answersHealth(RelayVersion::shipped()),
			'the relay this release builds answers /health, so none is born watched on port 25');

		// The attach path takes its columns from uptimeCheckFor and nowhere else.
		$source = ru_payload_source();
		check(strpos($source, 'self::uptimeCheckFor($hostname, $d[\'relay_version\'])') !== false,
			'attachNode sets the check from uptimeCheckFor');
		check(preg_match('/->set\(\s*\'mgn_uptime_tcp_port\'/', $source) === 0,
			'nothing in the relay payload sets port 25 directly');
	}

	// ------------------------------------------------------------- queue depth

	/**
	 * The shard case is a cross-tenant leak, not a cosmetic difference: several
	 * deployments share a shard's Postfix queue, so its depth is a readout of every
	 * other tenant's mail volume. Asserted by running the real relay listener at
	 * both tenant counts, with a collector file that claims a queue.
	 */
	private function assertQueueGate() {
		require_once(__DIR__ . '/lib/relay_ping_probe.php');
		$binary = RelayPingProbe::binary();
		if ($binary === null) {
			harness_skip('queue depth is gated on a fleet-of-one',
				'no prebuilt relay-sealer for this machine and no go toolchain');
			return;
		}
		$probe = new RelayPingProbe($binary);
		check($probe->addTenant('main'), 'tenant main registers');
		// What root's collector would have written: a queue of three.
		$probe->writePrivileged(array(
			'collected_utc' => gmdate('c'),
			'services' => array('rspamd' => array('active' => 'active')),
			'milters' => array('rspamd' => true),
			'contract_ok' => true,
			'postfix' => array('connections_1h' => 0, 'queue_depth' => 3, 'accepted' => 1, 'rejected' => 0, 'deferred' => 0, 'bounced' => 0),
			'tenant_count' => 1,
		));
		if (!$probe->start()) {
			check(false, 'the relay listener starts', (string)@file_get_contents($probe->home . '/serve.log'));
			$probe->stop();
			return;
		}
		try {
			$one = $probe->ping('main');
			check(is_array($one), 'the ping answers JSON with one tenant');
			if (is_array($one)) {
				check(array_key_exists('queue', $one),
					'a fleet-of-one reports its queue depth — an upgrade destroys it, so it must be visible');
				check(is_int($one['queue'] ?? null) || is_numeric($one['queue'] ?? null),
					'the queue depth is a number');
				check(($one['sole'] ?? null) === true, 'a fleet-of-one reports sole = true');
				check(array_key_exists('spool', $one), 'a fleet-of-one reports its spool group');
			}

			check($probe->addTenant('other', 'other.test'), 'a second tenant registers');
			$two = $probe->ping('main');
			check(is_array($two), 'the ping still answers JSON with two tenants');
			if (is_array($two)) {
				check(!array_key_exists('queue', $two),
					'a SHARED shard reports no queue depth — one tenant\'s volume is not another\'s to read');
				check(!array_key_exists('spool', $two), 'a SHARED shard reports no spool group');
				// The wipe guard, asserted against a real second tenant on disk. This
				// is the answer that stops one tenant destroying another's mail.
				check(($two['sole'] ?? null) === false, 'a SHARED shard reports sole = false');
				// The gate must not cost the rest of the answer.
				check(array_key_exists('services', $two) && array_key_exists('milters', $two),
					'withholding the queue leaves the service liveness intact');
			}

			// No registry at all: the tenant's key is gone with it, so the relay
			// cannot even authenticate the asker. "Cannot tell" is not an answer
			// that authorises a wipe — it is no answer, and readHealth reads it as
			// unreachable, which offers nothing.
			$probe->dropRegistry();
			list($code, $raw) = $probe->pingRaw('main');
			check($code === 401, 'a relay with no tenant registry refuses the ping outright', 'code ' . $code);
			$none = MailboxRelay::readHealth($raw, 1);
			check($none['sole'] === null, 'an unanswered ping leaves sole null, never true');
		} finally {
			$probe->stop();
		}
	}

	/**
	 * A relay can serve deployments this one has never heard of. A rebuild wipes
	 * every byte on the machine — their accounts, allowlists, WireGuard peers and
	 * un-pulled mail — and the drain empties only THIS tenant's spool, so nothing
	 * else is preserved even in passing.
	 *
	 * The asking deployment can see only its own tenancy, so the relay answers.
	 * The three states must stay distinct, and NULL must never read as yes.
	 */
	private function assertSoleGuard() {
		$base = '{"status":"ok","services":{"rspamd":"active"},"milters":{"rspamd":true},'
			. '"contract":true,"provisioned":"2.4","slug":"main"';

		$sole   = MailboxRelay::readHealth($base . ',"sole":true}');
		$shared = MailboxRelay::readHealth($base . ',"sole":false}');
		$silent = MailboxRelay::readHealth($base . '}');

		check($sole['sole']   === true,  'a sole-tenant relay says so');
		check($shared['sole'] === false, 'a shared relay says so');
		check($silent['sole'] === null,  'a relay too old to answer reads NULL, not true');
		check($silent['sole'] !== true,  'silence is never consent to a wipe');

		// A legacy PONG relay is the real-world case: it predates the field
		// entirely, and must land on NULL rather than defaulting anywhere.
		$legacy = MailboxRelay::readHealth('PONG main');
		check(array_key_exists('sole', $legacy) && $legacy['sole'] === null,
			'a legacy PONG relay reads NULL for sole');

		// Junk must not become a boolean by accident — "false" as a STRING is
		// truthy in PHP, so a sloppy cast would turn a shared relay into a sole one.
		$junk = MailboxRelay::readHealth($base . ',"sole":"false"}');
		check($junk['sole'] === null, 'a non-boolean sole reads NULL rather than being cast');

		// The refusal has to exist in the drain, before anything is wiped, and it
		// has to key on an explicit false — not on falsiness, which NULL satisfies.
		$source = ru_payload_source();
		check(preg_match('/function beforeRebuild.*?sole.*?===\s*false.*?throw new RolloutRefused\(/s', $source) === 1,
			'the drain refuses a relay that reports itself shared');
		// Asked LIVE: a tenant may have been added since the relay last spoke.
		check(preg_match('/function beforeRebuild.*?pollHealth\(\).*?sole/s', $source) === 1,
			'the guard re-asks the relay rather than trusting the cached answer');

		// And the button must not offer it in the first place.
		$section = (string)@file_get_contents(
			PathHelper::getIncludePath('plugins/mailbox/includes/relay_section.php'));
		check(preg_match('/\$sole\s*===\s*false.*?return/s', $section) === 1,
			'a shared relay is offered no upgrade control at all');
		$admin = (string)@file_get_contents(
			PathHelper::getIncludePath('plugins/mailbox/includes/relay_admin.php'));
		check(preg_match('/\$sole\s*===\s*false.*?Cannot update a shared relay/s', $admin) === 1,
			'a hand-posted upgrade of a shared relay is refused server-side');
		check(preg_match('/\$sole\s*===\s*null\s*&&\s*empty\(\$input\[.shared_ack.\]\)/', $admin) === 1,
			'a relay that cannot answer needs an explicit acknowledgement, not a default');
	}

	/**
	 * NULL and 0 must not collapse. A relay whose postqueue is missing knows
	 * nothing about its queue; rendering that as "nothing queued" would tell the
	 * customer an upgrade costs nothing when it might cost every queued message.
	 */
	private function assertAbsentIsNotZero() {
		$base = '{"status":"ok","services":{"rspamd":"active"},"milters":{"rspamd":true},'
			. '"contract":true,"provisioned":"2.3","slug":"main"';

		$absent = MailboxRelay::readHealth($base . '}');
		check(array_key_exists('queue', $absent), 'readHealth always carries a queue key');
		check($absent['queue'] === null, 'an absent queue reads NULL, not 0');

		$zero = MailboxRelay::readHealth($base . ',"queue":0}');
		check($zero['queue'] === 0, 'a reported empty queue reads 0');
		check($zero['queue'] !== $absent['queue'], 'empty and unknown are distinguishable');

		$some = MailboxRelay::readHealth($base . ',"queue":7}');
		$this->eq(7, $some['queue'], 'a reported queue depth survives the parse');

		// Junk must not become a number by accident.
		$junk = MailboxRelay::readHealth($base . ',"queue":"lots"}');
		check($junk['queue'] === null, 'a non-numeric queue reads unknown rather than being cast');

		// The legacy and unreachable shapes carry the key too, so no caller has to
		// guard for its absence before comparing.
		$legacy = MailboxRelay::readHealth('PONG main');
		check(array_key_exists('queue', $legacy) && $legacy['queue'] === null,
			'a legacy PONG answer carries queue = NULL');
	}

	// ------------------------------------------------------- destruction guard

	/**
	 * THE guard. destroyInstanceQuietly() is the single choke point every cleanup
	 * path funnels through, and for an upgrade the instance is the customer's
	 * existing, working relay — deleting it would turn a failed upgrade into a
	 * destroyed mail server.
	 */
	private function assertUpgradeNeverDestroys() {
		// The run is never saved: mayDelete() reads only the row and its payload.
		$method = new ReflectionMethod('ServerRolloutRunner', 'mayDelete');
		$runner = new ServerRolloutRunner();

		$upgrade = new ServerRollout(NULL);
		$upgrade->set('sro_payload', 'relay');
		$upgrade->set('sro_target', 'made');
		$upgrade->set('sro_kind', 'upgrade');
		$upgrade->set('sro_instance_id', 'inst-live-relay');
		check($method->invoke($runner, $upgrade) === false,
			'an upgrade never deletes its server — it is the customer\'s working relay');

		// The same question for a PROVISION run must still allow the cleanup, or
		// a failed provision would leave the customer paying for a half-built box.
		$provision = new ServerRollout(NULL);
		$provision->set('sro_payload', 'relay');
		$provision->set('sro_target', 'made');
		$provision->set('sro_kind', 'provision');
		$provision->set('sro_instance_id', 'inst-half-built');
		check($method->invoke($runner, $provision) === true,
			'a failed provision still cleans up the server it created');
		check((new RelayRolloutPayload())->deleteOnFailure() === true, 'the relay payload allows that cleanup');

		// An update that replaces its server (D3a) may delete the NEW server it
		// made, before its switch-over begins, and never once it has.
		$replacing = new ServerRollout(NULL);
		$replacing->set('sro_payload', 'relay');
		$replacing->set('sro_target', 'made');
		$replacing->set('sro_kind', 'upgrade');
		$replacing->set('sro_update_path', 'swap');
		$replacing->set('sro_status', 'provisioning');
		$replacing->set('sro_instance_id', 'inst-new-relay');
		check($method->invoke($runner, $replacing) === true,
			'a replacing update may delete the new server it made, before the switch-over');
		$replacing->set('sro_status', 'switching');
		check($method->invoke($runner, $replacing) === false, '  and never once the switch-over has begun');

		// Deletes live at two choke points, not at each call site: a failed run's
		// cleanup (mayDelete) and the one helper an update uses for the servers
		// it is done with.
		$source = ru_runner_source();
		check(preg_match('/function mayDelete.*?isUpgrade\(\)/s', $source) === 1
			&& preg_match('/function failWithCleanup.*?mayDelete\(\$run\)/s', $source) === 1
			&& preg_match('/function deleteServer/', $source) === 1
			&& substr_count($source, '->deleteInstance(') === 2,
			'a server is deleted only by failWithCleanup (asking mayDelete) or deleteServer');
	}

	// ------------------------------------------------------------- drain gate

	/**
	 * A held blob is mail the platform deliberately left on the relay because its
	 * owner is not yet resolvable. A wipe destroys it. So held > 0 must FAIL the
	 * run, not warn — and a drain that stops making progress must fail too, rather
	 * than looping or proceeding.
	 */
	private function assertDrainGate() {
		$source = ru_payload_source();
		$runner = ru_runner_source();
		if ($source === '' || $runner === '') {
			check(false, 'RelayRolloutPayload and ServerRolloutRunner are readable');
			return;
		}

		check(preg_match('/function beforeRebuild/', $source) === 1 && preg_match('/function handleDraining/', $runner) === 1,
			'the draining state exists, and asks the relay payload');
		check(preg_match('/\$left\[.held.\]\s*>\s*0.*?throw new RolloutRefused\(/s', $source) === 1,
			'a held blob FAILS the run rather than warning — the wipe would destroy it');
		check(preg_match('/\$left\[.stuck.\]\s*>\s*0.*?throw new RolloutRefused\(/s', $source) === 1,
			'one that can be neither stored nor kept here fails it rather than looping or proceeding (drainOnce(): relay_steps_aside_test)');
		check(strpos($source, 'DRAIN_MAX_PASSES') !== false,
			'the drain loop is bounded, so one cron tick cannot be held open indefinitely');
		$source = $runner;

		// The order is the whole design: drain, THEN rebuild. A rebuild reachable
		// before the drain would be a wipe with mail still on the machine.
		$drain_at   = strpos($source, "case 'draining':");
		$rebuild_at = strpos($source, "case 'rebuilding':");
		check($drain_at !== false && $rebuild_at !== false && $drain_at < $rebuild_at,
			'draining is reached before rebuilding');
		check(preg_match('/function handleDraining.*?beforeRebuild\(\$run\).*?moveStatus\(.draining., .rebuilding.\)/s', $source) === 1,
			'only a completed drain advances the run to rebuilding');

		// An upgrade must never take the CREATE path: that would leave the customer
		// paying for a second machine while their relay carried on untouched.
		check(preg_match('/isUpgrade\(\)\s*\?\s*\$this->startUpdate/', $source) === 1
			&& preg_match('/function startUpdate.*?in_array\(\$path, array\(.reimage., .rerun.\), true\) \? \$this->handleDraining\(\$run\) : \$this->handleReady\(\$run\)/s', $source) === 1
			&& preg_match('/function startUpdate.*?CloudRebuildFirstBoot.*?.reimage./s', $source) === 1,
			'an upgrade in ready goes to the drain when the server is re-imaged (by the provider, or by its owner for a brought one), and creates a server only for a replacing path');
		check(preg_match('/function advanceCheap.*?case .ready.:.*?isUpgrade\(\).*?nothing cheap to do/s', $source) === 1,
			'advanceCheap refuses an upgrade in ready — handleReady() would CREATE an instance');
	}

	// ------------------------------------------------------------- relay rows

	/**
	 * Two relay rows for one machine would split the alias map and the spool pull
	 * between two identities — the relay would half-work in a way that reads as a
	 * network fault. An upgrade names its relay outright for exactly this reason.
	 */
	private function assertNoSecondRelayRow() {
		$source = ru_payload_source();
		check(preg_match('/function existingRowFor.*?isUpgrade\(\)\s*\?\s*\$this->relayOf\(\$run\)/s', $source) === 1,
			'an upgrade resolves its relay from the run, not by scanning instance ids');

		// The run has to be able to name it: its own values carry relay_id.
		check(preg_match('/function relayOf.*?field\(.relay_id.\)/s', $source) === 1,
			'the run carries the relay an upgrade targets');
		$kind = ServerRollout::$field_specifications['sro_kind'];
		check(in_array('upgrade', (array)($kind['allowed_values'] ?? array()), true),
			'the run row allows the upgrade kind');
		check(in_array('provision', (array)($kind['allowed_values'] ?? array()), true),
			'the run row still allows the provision kind');
	}

	/**
	 * A re-imaged machine keeps its address and arrives with a brand-new
	 * identity. The birth writes the new pin on the SAME row, so no stale pin is
	 * trusted; there is no host key anywhere to forget.
	 */
	private function assertHostKeyForgotten() {
		$source = ru_payload_source();
		check(preg_match('/function registerBornRelay.*?mrl_identity_fingerprint.*?\$fingerprint/s', $source) === 1,
			'the birth writes the reported identity pin on the row');
		check(strpos($source, 'RelaySsh') === false && strpos(ru_runner_source(), 'RelaySsh') === false
			&& !file_exists(PathHelper::getIncludePath('plugins/mailbox/includes/RelaySsh.php')),
			'nothing in the payload or the runner speaks ssh, and RelaySsh is gone');
	}

	// ----------------------------------------------------------- shard version

	/**
	 * The operator is not a tenant of their own shards, so no tenant key pings
	 * them. The version arrives in the shard's own birth report and is stamped on
	 * the shard row - and a shard that has not reported in must read as unknown,
	 * never as up to date.
	 */
	/**
	 * The Relay section's status says "Working." and nothing more when nothing
	 * is wrong, and otherwise names only what is wrong (red) or under way
	 * (amber). An old Test Relay Health says nothing: its leak test's message
	 * is looked for only within the probe's freshness window, and past it the
	 * old line read, in red, as a message that never came back (seen on
	 * jeremytunnell after a relay update, 12-03).
	 */
	private function assertStatus() {
		require_once(PathHelper::getIncludePath('plugins/mailbox/includes/relay_section.php'));
		require_once(PathHelper::getIncludePath('plugins/mailbox/includes/InboundEmailHealth.php'));
		$key = base64_encode(str_repeat("\x07", 32));
		$code = MailboxRelayPin::fingerprint($key);
		$relay = new MailboxRelay(NULL);
		$relay->set('mrl_identity_fingerprint', 'pin');
		$relay->set('mrl_identity_public_key', $key);
		$ok = array('checkRelayReachable' => array('label' => 'Relay reachable', 'ok' => true, 'pending' => false, 'message' => ''));
		$up = array('running' => '3.21', 'standing' => '3.21');

		$days = InboundEmailHealth::ORIGIN_PROBE_FRESH_DAYS;
		$relay->set('mrl_last_test_time', gmdate('Y-m-d H:i:s', time() - ($days + 11) * 86400));
		check(mailbox_relay_leak_test_state($relay)['state'] === 'none', 'a test older than the window has nothing to say');
		$h = mailbox_relay_status_html($ok, $relay, $up, false);
		check(strpos($h, 'Working.') !== false && strpos($h, '<li>') === false && strpos($h, 'Relay reachable') === false,
			'all well (an old test included): "Working." and no list of what works', $h);
		check(strpos($h, 'relay 3.21') !== false && strpos($h, substr($code, -4)) !== false,
			'then the version and the end of the identity code', $h);
		check(strpos($h, 'Mail last picked up never') !== false, 'and when mail was last picked up: never, for a relay never pulled', $h);
		$relay->set('mrl_last_pull_time', gmdate('Y-m-d H:i:s', time() - 120));
		$h = mailbox_relay_status_html($ok, $relay, $up, false);
		check(strpos($h, 'Mail last picked up ' . gmdate('H:i', time() - 120) . ' UTC') !== false, 'today\'s pickup as a time', $h);
		$relay->set('mrl_last_pull_time', null);

		$relay->set('mrl_last_test_time', gmdate('Y-m-d H:i:s', time() - 60));
		$waiting = mailbox_relay_leak_test_state($relay)['state'];
		$h = mailbox_relay_status_html($ok, $relay, $up, false);
		check(in_array($waiting, array('waiting', 'passed', 'failed'), true), 'a test a minute old is waiting or answered', $waiting);
		if ($waiting === 'waiting') {
			check(strpos($h, 'Checking') !== false && strpos($h, '#ffc107') !== false && strpos($h, '#dc3545') === false,
				'a test under way is amber, never red', $h);
		}
		$relay->set('mrl_last_test_time', null);

		$bad = $ok;
		$bad['checkRelaySpoolDraining'] = array('label' => 'Mail pickup', 'ok' => false, 'pending' => false, 'message' => 'Not pulled since 16:02.');
		$h = mailbox_relay_status_html($bad, $relay, $up, false);
		check(strpos($h, 'Mail pickup') !== false && strpos($h, 'Working.') === false && strpos($h, 'Relay reachable') === false
			&& strpos($h, '#dc3545') !== false, 'a fault: only it is named, in red', $h);

		$h = mailbox_relay_status_html($bad, $relay, $up, true);
		check(strpos($h, 'Being updated') !== false && strpos($h, 'Mail pickup') === false, 'an update under way says so, not the faults it causes', $h);

		$h = mailbox_relay_status_html(null, $relay, $up, false);
		check(strpos($h, 'Working.') === false && strpos($h, 'relay 3.21') !== false, 'a relay not in use: facts only, no status', $h);

		$old = new MailboxRelay(NULL);
		$h = mailbox_relay_status_html($ok, $old, $up, false);
		check(strpos($h, 'Cannot be reached') !== false, 'a row with no identity pin says it cannot be reached', $h);
	}

	private function assertShardMarker() {
		$source = ru_payload_source();
		check(preg_match('/class RelayShardRolloutPayload.*?function complete.*?mfs_provisioned_version/s', $source) === 1,
			'a shard birth stamps the reported relay version on the shard row');
		require_once(PathHelper::getIncludePath('plugins/mailbox/includes/RelayVersion.php'));
		check(RelayVersion::compare('', RelayVersion::shipped()) === RelayVersion::UNKNOWN,
			'a shard that has not reported reads as unknown, never current');
	}

	// ----------------------------------------------------------------- helpers

	private function rmTree(string $dir): void {
		if (!is_dir($dir)) {
			return;
		}
		foreach (array_diff(scandir($dir) ?: array(), array('.', '..')) as $entry) {
			$path = $dir . '/' . $entry;
			is_dir($path) ? $this->rmTree($path) : @unlink($path);
		}
		@rmdir($dir);
	}

	private function assertRunWords() {
		require_once(PathHelper::getIncludePath('plugins/mailbox/includes/relay_section.php'));
		$say = function (string $kind, ?string $path, string $status): string {
			$run = new ServerRollout(NULL);
			$run->set('sro_kind', $kind);
			$run->set('sro_update_path', $path);
			$run->set('sro_status', $status);
			return mailbox_relay_run_words($run);
		};
		// The path is recorded a moment after the run starts, so none yet counts as keeping the server.
		foreach (array(null, 'reimage', 'rerun') as $path) {
			foreach (ServerRollout::STATUSES as $status) {
				// 'creating' is a create's, 'switching' and 'handing_over' a replacement's.
				if (in_array($status, array('creating', 'switching', 'handing_over'), true)) continue;
				$words = $say('upgrade', $path, $status);
				check(stripos($words, 'creat') === false && stripos($words, 'new server') === false,
					'update (' . ($path ?? 'path not recorded yet') . "), $status: no server is said to be made", $words);
			}
		}
		check(strpos($say('provision', null, 'ready'), 'Creating the server') === 0
			&& strpos($say('provision', null, 'booting'), 'Server created in your account') === 0, 'a new relay does say its server is created');
		check(strpos($say('upgrade', 'swap', 'booting'), 'Server created in your account') === 0
			&& strpos($say('upgrade', 'rename', 'provisioning'), 'The new server is building itself') === 0,
			'an update that replaces the server says the new one is created');
	}

	private function eq($expected, $actual, string $label) {
		check($expected === $actual, $label,
			'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
	}
}

(new RelayUpgradeTest())->run();
harness_finish();
?>
