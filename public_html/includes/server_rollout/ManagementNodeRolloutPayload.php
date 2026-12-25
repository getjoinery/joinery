<?php
/**
 * ManagementNodeRolloutPayload - a management node as a server rollout
 * payload (specs/server_rollouts.md D7): a Joinery site with Server Manager,
 * on its own server, deployed from a site's Management Node page.
 *
 *   firstBoot()     management_node_first_boot.sh with the node's domain and
 *                   its admin's address; the release it installs is pinned by
 *                   hash, checked here first (ReleasePin), so no bundle is copied
 *   the password    generated when the run is opened (openRun()), shown once
 *                   to the person who opened it, sealed on the run and
 *                   fetched once by the server through the secret call; the
 *                   node asks for a new one at first sign-in
 *   verifyReport()  nothing beyond the token and the address: the site that
 *                   started the rollout trusts the new node with nothing yet
 *   complete()      records the node's address on the run; the page then
 *                   offers to join this site to it (the join keeps its own
 *                   fingerprint approval)
 *
 * A management node upgrades itself; it is not updated by a rollout.
 *
 * A run's own values (sro_fields): domain, admin_email, release_url and
 * release_sha256; node_url and node_ip once it has reported.
 *
 * @version 1.2 - the release is pinned by hash
 * @version 1.1 - cleanInput(): a leading www. is dropped, as the installer drops it (reviewer2 Z4)
 * @version 1.0
 */

class ManagementNodeRolloutPayload implements RolloutPayload {

	/** A whole site installs, server packages and all. */
	const REPORT_TIMEOUT_SECONDS = 3600;
	/** Where its release comes from. */
	const RELEASE_ENTRY = 'https://getjoinery.com/utils/latest_release';

	public static function key(): string {
		return 'management_node';
	}

	public static function label(): string {
		return 'Management node';
	}

	public static function templatePath(): string {
		return PathHelper::getIncludePath('includes/server_rollout/management_node_first_boot.sh');
	}

	/**
	 * Open a management node run (not yet started: a made run still needs its
	 * credential, a brought one its command). Generates the first admin
	 * password and seals it on the run. Returns [run, password]: the password
	 * is shown once to the person who opened it and kept nowhere else here.
	 *
	 * @throws InvalidArgumentException naming what is wrong with the input
	 * @throws RuntimeException when the release cannot be fetched, or is not one this site trusts
	 */
	public static function openRun(string $domain, string $admin_email, string $target, int $user_id): array {
		list($domain, $admin_email) = self::cleanInput($domain, $admin_email);
		list($release_url, $release_sha) = ReleasePin::ofAddress(self::RELEASE_ENTRY);
		$password = self::password();
		$run = new ServerRollout(NULL);
		$run->set('sro_payload', self::key());
		$run->set('sro_target', $target === 'brought' ? 'brought' : 'made');
		$run->set('sro_kind', 'provision');
		$run->set('sro_status', $target === 'brought' ? 'waiting' : 'awaiting_grant');
		$run->set('sro_usr_user_id_started', $user_id > 0 ? $user_id : null);
		$run->set('sro_subject', substr($domain, 0, 255));
		$run->setFields(array('domain' => $domain, 'admin_email' => $admin_email,
			'release_url' => $release_url, 'release_sha256' => $release_sha));
		$run->sealSecret($password);
		$run->save();
		return array($run, $password);
	}

	/**
	 * The domain and the admin's address as the node is installed with them:
	 * the domain lower-cased, without a trailing dot or a leading www. (as the
	 * installer installs it). Checked before anything is asked of a provider.
	 *
	 * @return array{0:string, 1:string}
	 * @throws InvalidArgumentException naming what is wrong
	 */
	public static function cleanInput(string $domain, string $admin_email): array {
		$domain = strtolower(trim(rtrim(trim($domain), '.')));
		if (strpos($domain, 'www.') === 0) {
			$domain = substr($domain, 4);
		}
		$admin_email = trim($admin_email);
		if (!preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $domain)) {
			throw new InvalidArgumentException('Give the management node a domain name, such as manage.example.com.');
		}
		if (!filter_var($admin_email, FILTER_VALIDATE_EMAIL) || preg_match('/["$`\\\\\s}]/', $admin_email)) {
			throw new InvalidArgumentException('Give an email address for its first administrator.');
		}
		return array($domain, $admin_email);
	}

	/** 24 letters and digits, from the same alphabet the installer uses. */
	private static function password(): string {
		$alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789';
		$out = '';
		for ($i = 0; $i < 24; $i++) {
			$out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
		}
		return $out;
	}

	public function firstBoot(ServerRollout $run): array {
		return array(
			'template' => self::templatePath(),
			'bundle'   => false,
			'fields'   => array(
				'DOMAIN'         => $run->field('domain'),
				'ADMIN_EMAIL'    => $run->field('admin_email'),
				'RELEASE_URL'    => $run->field('release_url'),
				'RELEASE_SHA256' => $run->field('release_sha256'),
			),
		);
	}

	/** Nothing beyond the token and the address: the new node is trusted with nothing yet. */
	public function verifyReport(ServerRollout $run, array $report, string $signature): void {
	}

	/** The node is installed: its address is kept on the run, for the page to offer the join. */
	public function complete(ServerRollout $run, array $report): void {
		$fields = $run->fields();
		$fields['node_url'] = 'https://' . $run->field('domain');
		$fields['node_ip'] = trim((string)($report['public_ip'] ?? ''));
		$run->setFields($fields);
		$run->save();
	}

	public function beforeRebuild(ServerRollout $run): string {
		throw new RolloutRefused('A management node upgrades itself; it is not updated from here.');
	}

	public function minimumMemoryMb(): int {
		return 1024;
	}

	/** A failed install is a server with nothing on it worth keeping; its log comes back through /failed. */
	public function deleteOnFailure(): bool {
		return true;
	}

	public function reportTimeoutSeconds(): int {
		return self::REPORT_TIMEOUT_SECONDS;
	}

	public function beforeCommandNotice(): string {
		return 'This server becomes a Joinery management node: a web server, a database, the Joinery agent and Server '
			. 'Manager are installed on it, and root SSH login is turned off (other accounts keep theirs). Use a server '
			. 'that runs nothing else.';
	}

	/** A management node can go on a server its owner brings. */
	public function acceptsBroughtServer(): bool {
		return true;
	}

	public function addressName(ServerRollout $run): string {
		return $run->field('domain');
	}

	public function handOver(ServerRollout $run, array $old): string {
		throw new RolloutRefused('A management node is not updated from here.');
	}
}
