<?php
/**
 * HostedPlanNotice — what a hosted site's admins are told about its hosting.
 *
 * A deployment somebody else runs and pays for carries five settings the
 * management node writes and nothing local edits: where the hosting stands,
 * the date the current state runs to, a sentence the operator wants read, how
 * much of each allowance is used, and where the owner manages it. This renders
 * them.
 *
 * It says two kinds of thing and never a third:
 *
 *   WHERE THE HOSTING STANDS. A free trial with a date on it, a paid
 *   subscription, a failed charge with a deadline, a suspension. The dates
 *   matter: the machine is shut down thirty days after a charge fails, and the
 *   only reason to say that early and plainly is so nobody is surprised.
 *
 *   WHERE AN ALLOWANCE IS RUNNING OUT, and the ONE action for that service —
 *   which is always "open your own account", never a bigger plan. There is no
 *   bigger plan. A customer who outgrows the hosting is better served by their
 *   own mail provider or their own bucket, and this notice says so rather than
 *   selling them something.
 *
 *   A self-hosted site renting services (the services state) has one more row
 *   inside the notice window before its paid-through date: that date, and two
 *   doors in this order — its own accounts, then paying getjoinery again at
 *   the price on sale. A date that renews on its own gets no row.
 *
 * ADMINS ONLY. Everything here is about the operator's arrangement with the
 * site's owner; a member reading the site has no part in it and no way to act
 * on it. Callers render it behind a permission check.
 *
 * Every deployment carries this class and almost every deployment renders
 * nothing: with no hosted_plan_state there is no notice, which is what keeps a
 * self-hosted install silent.
 *
 * @version 1.10 - a site that only rents backup storage is told, as a hosted one is, that its backups are off until its
 *                recovery key exists (an allowance row marked backs_up)
 * @version 1.9 - a services site told its email is pending (a pending allowance row) counts as included and being set up
 * @version 1.8 - includedMailPending() and includedMailPendingLine(): a hosted site whose included email is still being
 *                set up says that, wherever it would otherwise ask for a mail provider
 * @version 1.7 - HOSTED_STATES and hostedHere(): a site the operator hosts, which may not leave its management node
 * @version 1.6 - a site with a disk allowance shows its own figure in the disk row, read here and now
 *               (DiskAllowance), not the management node's copy from its last status check; a site whose
 *               node sent no disk row still gets one (hosting_paid_launch B6)
 * @version 1.5 - an email allowance at 95% or over leads with "Connect your own email provider", linking the
 *               site's own email settings (spec email_lists_plugin §5); emailAllowance()
 * @version 1.4 - a services site's rows may be due (the paid period, from the notice window out) and urgent
 *               (past the date), and carry a second door after the first: the offer on sale
 *               (specs/services_phase3_selling_nudge.md §2.1)
 * @version 1.3 - a hosted site with no proven backup recovery key is told, urgently and on every admin
 *                page, that its backups are off until the key exists; the trial no longer says
 *                there is nothing to do while that is untrue (specs/easy_signup_completion.md WP3)
 * @version 1.2 - an allowance at 95% is urgent, not only one past 100%: a site that reaches its disk
 *                allowance stops taking uploads and stored mail (DiskAllowance), so the notice
 *                urges before that (specs/multi_tenant_docker_hosts.md WP4)
 * @version 1.1 - the services state: a self-hosted site renting mail and backup storage
 *                (specs/services_phase2_platform.md §9)
 * @version 1.0
 */

class HostedPlanNotice {

	/**
	 * The hosting states this renders. Anything else renders nothing.
	 *
	 * These are BILLING states and only billing states. Anything else the
	 * operator has done to the site — stopped its sending, paused its backups —
	 * arrives as the notice sentence instead, because those are independent of
	 * whether the customer is paying and folding them in here would lose one
	 * fact to say the other.
	 */
	const STATES = array('trial', 'subscribed', 'grace', 'shutdown', self::STATE_SERVICES);

	/**
	 * A self-hosted site renting services from the operator — outbound mail,
	 * the backup storage — against a paid-through date, with the site itself in
	 * the owner's own hands. The site writes the five settings itself from
	 * the hourly status poll (ServicesStatusPoll); no billing sentence.
	 */
	const STATE_SERVICES = 'services';

	/**
	 * The states in which the management node backs this site up. Every one of
	 * those backups seals to the site's own proven recovery key and none runs
	 * without it, so in these states a missing key means no backups at all.
	 * A site renting services is backed up only while backup storage is one of
	 * them: backupKeyMissing() reads that off its allowance rows.
	 */
	const BACKED_UP_STATES = array('trial', 'subscribed', 'grace');

	/** Where the owner creates the recovery key. */
	const RECOVERY_KEY_URL = '/admin/admin_backups';

	/** Percentage of an allowance at which its line turns into a warning. */
	const ALLOWANCE_WARN_PERCENT = 80;
	/** Percentage at which the notice urges: near enough that the next upload may be refused. */
	const ALLOWANCE_URGE_PERCENT = 95;

	/** Where a site connects its own email provider, and what the door says. */
	const OWN_EMAIL_PROVIDER_URL = '/admin/admin_settings_email';
	const OWN_EMAIL_PROVIDER_LABEL = 'Connect your own email provider';

	/** Days left in a trial or grace period before the notice sharpens. */
	const URGENT_DAYS = 7;
	const SOON_DAYS   = 21;

	/**
	 * The states of a site the operator hosts (Managed or Starter): its
	 * management node is how its hosting is delivered. Not 'services', a
	 * self-hosted site that only rents our mail and backup storage.
	 */
	const HOSTED_STATES = array('trial', 'subscribed', 'grace', 'shutdown');

	/**
	 * Is this site one the operator hosts? Then it may not disconnect from its
	 * management node: its mail settings, backups and updates all come through
	 * that connection, and a hosted site that left would keep being billed for
	 * hosting it no longer gets.
	 */
	public static function hostedHere(): bool {
		return in_array(self::state(), self::HOSTED_STATES, true);
	}

	/**
	 * Is this a hosted site whose included email is not working yet? Hosting
	 * brings the email with it, set up from the management node, and for a
	 * domain the owner brought it waits on records only they can add. Until
	 * it arrives the site has no provider, and every page that would ask for
	 * one says this instead: the owner has nothing to choose.
	 */
	public static function includedMailPending(): bool {
		if (!self::hostedHere() && !self::servicePending('mail')) {
			return false;
		}
		require_once(PathHelper::getIncludePath('includes/EmailSender.php'));
		return EmailSender::transactionalSendBlocker() !== null || EmailSender::detectServiceType() === 'none';
	}

	/**
	 * Is a service this site rents (email and backups bought with it) paid
	 * for and still being set up? The management node says so with a pending
	 * row, before the service's own rows exist.
	 */
	public static function servicePending(string $service): bool {
		if (self::state() !== 'services') {
			return false;
		}
		foreach (self::allowances() as $row) {
			if (!empty($row['pending']) && (string)$row['service'] === $service) {
				return true;
			}
		}
		return false;
	}

	/** What an owner is told while includedMailPending(): HTML, with the sites page linked when known. */
	public static function includedMailPendingLine(): string {
		$url = trim((string)Globalvars::get_instance()->get_setting('hosted_plan_manage_url', false, true));
		$page = $url !== ''
			? '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">your sites page</a>'
			: 'your sites page';
		$with = self::hostedHere() ? 'included with your hosting' : 'part of the email and backups you bought';
		return 'Email is ' . $with . ' and is being set up for you; there is no provider to choose. '
			. 'If you brought your own domain, it starts working once the email records listed on ' . $page
			. ' are added where your domain is registered. If we registered the domain, there is nothing to do.';
	}

	/** Does this deployment have hosting somebody else runs? */
	public static function applies(): bool {
		return in_array(self::state(), self::STATES, true);
	}

	/** The stored hosting state, or '' on a deployment nobody hosts. */
	public static function state(): string {
		return trim((string)Globalvars::get_instance()->get_setting('hosted_plan_state', false, true));
	}

	/**
	 * Is this a site whose hosting or services include backups, and which
	 * holds no proven recovery key — so those backups are not happening?
	 */
	public static function backupKeyMissing(): bool {
		if (!in_array(self::state(), self::BACKED_UP_STATES, true) && !self::rentsBackups()) {
			return false;
		}
		require_once(PathHelper::getIncludePath('includes/BackupRecoveryKey.php'));
		return !BackupRecoveryKey::is_ready();
	}

	/** Does this site rent backup storage that is switched on? Its row says so (backs_up). */
	private static function rentsBackups(): bool {
		if (self::state() !== self::STATE_SERVICES) {
			return false;
		}
		foreach (self::allowances() as $row) {
			if (!empty($row['backs_up'])) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The notice, or '' when there is nothing to say.
	 *
	 * Renders even for a healthy subscription with every allowance quiet: a
	 * site whose hosting is somebody else's arrangement should say so where its
	 * admins look, not only when something is wrong. That line is calm and one
	 * sentence long.
	 */
	public static function render(): string {
		if (!self::applies()) {
			return '';
		}
		$settings = Globalvars::get_instance();
		$state  = self::state();
		$until  = trim((string)$settings->get_setting('hosted_plan_until_time', false, true));
		$notice = trim((string)$settings->get_setting('hosted_plan_notice', false, true));
		$url    = trim((string)$settings->get_setting('hosted_plan_manage_url', false, true));

		$days = self::daysUntil($until);
		$when = self::whenPhrase($until);
		$key_missing = self::backupKeyMissing();
		list($headline, $body) = self::wording($state, $when, $key_missing);

		$allowances = self::allowances();
		$level = self::level($state, $days, $allowances, $notice, $key_missing);

		$out = '<div class="jy-hosted-plan jy-hosted-plan--' . $level . '" role="status">'
			. '<div class="jy-hosted-plan__text">'
			. '<strong>' . htmlspecialchars($headline, ENT_QUOTES, 'UTF-8') . '</strong> '
			. htmlspecialchars($body, ENT_QUOTES, 'UTF-8');
		if ($notice !== '') {
			$out .= ' ' . htmlspecialchars($notice, ENT_QUOTES, 'UTF-8');
		}
		$out .= '</div>';

		if ($key_missing) {
			$out .= '<div class="jy-hosted-plan__key">'
				. '<strong>Your backups are off until you create your recovery key.</strong> '
				. 'The key encrypts them so that only you can open them, and nothing is backed up until it exists. '
				. '<a href="' . self::RECOVERY_KEY_URL . '">Create your recovery key</a>'
				. '</div>';
		}

		if ($url !== '' && preg_match('#^https://#i', $url)) {
			$out .= '<a class="jy-hosted-plan__action" href="'
				. htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">'
				. ($state === self::STATE_SERVICES ? 'Your sites on getjoinery' : 'Manage hosting') . '</a>';
		}

		$rows = self::renderAllowances($allowances);
		if ($rows !== '') {
			$out .= '<div class="jy-hosted-plan__allowances">' . $rows . '</div>';
		}

		return self::css() . $out . '</div>';
	}

	/**
	 * The allowance list, as stored: a list of
	 * {label, used, allowance, percent, action_label, action_url}.
	 *
	 * Anything malformed is dropped rather than rendered. This value is written
	 * by the management node, and the one thing that must never happen is a
	 * broken usage line hiding the state sentence above it.
	 */
	public static function allowances(): array {
		$raw = trim((string)Globalvars::get_instance()->get_setting('hosted_plan_allowances', false, true));
		$decoded = $raw === '' ? array() : json_decode($raw, true);
		if (!is_array($decoded)) {
			$decoded = array();
		}
		$out = array();
		foreach ($decoded as $entry) {
			if (!is_array($entry) || trim((string)($entry['label'] ?? '')) === '') {
				continue;
			}
			$out[] = array(
				'label'        => (string)$entry['label'],
				'used'         => (string)($entry['used'] ?? ''),
				'allowance'    => (string)($entry['allowance'] ?? ''),
				'percent'      => max(0, min(999, (int)($entry['percent'] ?? 0))),
				// A row about a date rather than a figure: its doors show
				// whatever the percent, and an urgent one sharpens the notice.
				'due'          => !empty($entry['due']),
				'urgent'       => !empty($entry['urgent']),
				'service'      => (string)($entry['service'] ?? ''),
				// Paid for and still being set up by the management node.
				'pending'      => !empty($entry['pending']),
				// Backup storage this site rents, switched on.
				'backs_up'     => !empty($entry['backs_up']),
				'action_label' => (string)($entry['action_label'] ?? ''),
				'action_url'   => (string)($entry['action_url'] ?? ''),
				'second_label' => (string)($entry['second_label'] ?? ''),
				'second_url'   => (string)($entry['second_url'] ?? ''),
			);
		}
		return self::withOwnDisk($out);
	}

	/** The label the management node gives the disk row. */
	const DISK_ALLOWANCE_LABEL = 'Disk used';

	/**
	 * A site on a shared host knows its own disk better than the management
	 * node does: its allowance and use, read now, against the allowance it
	 * stops taking uploads and stored mail at (DiskAllowance). The node's
	 * row keeps its door; a site whose node sent no disk row gets one.
	 */
	private static function withOwnDisk(array $rows): array {
		$own = DiskAllowance::state();
		if ($own === null || $own['percent'] === null) {
			return $rows;
		}
		$figures = array(
			'used'      => self::bytesPhrase((int)$own['used']),
			'allowance' => self::bytesPhrase((int)$own['allowance']),
			'percent'   => max(0, min(999, (int)$own['percent'])),
		);
		foreach ($rows as $i => $row) {
			if (($row['service'] ?? '') === 'disk' || trim((string)$row['label']) === self::DISK_ALLOWANCE_LABEL) {
				$rows[$i] = array_merge($row, $figures);
				return $rows;
			}
		}
		$rows[] = array_merge(array(
			'label' => self::DISK_ALLOWANCE_LABEL, 'due' => false, 'urgent' => false, 'service' => 'disk',
			'action_label' => '', 'action_url' => '', 'second_label' => '', 'second_url' => '',
		), $figures);
		return $rows;
	}

	/** A byte count the way a person reads it: 3.2 GB, 640 MB. */
	private static function bytesPhrase(int $bytes): string {
		if ($bytes >= 1073741824) {
			return round($bytes / 1073741824, 1) . ' GB';
		}
		return max(0, (int)round($bytes / 1048576)) . ' MB';
	}

	/**
	 * Is this allowance row the outbound email one? The management node and
	 * the services poll both send it labelled exactly "Email sent this month";
	 * a row that names its service as mail counts too.
	 */
	public static function isEmailAllowance(array $a): bool {
		return ($a['service'] ?? '') === 'mail' || trim((string)($a['label'] ?? '')) === self::EMAIL_ALLOWANCE_LABEL;
	}

	/** The label both writers give the outbound email allowance row. */
	const EMAIL_ALLOWANCE_LABEL = 'Email sent this month';

	/** The outbound email allowance row, or null when the site has none. */
	public static function emailAllowance(): ?array {
		if (!self::applies()) {
			return null;
		}
		foreach (self::allowances() as $a) {
			if (self::isEmailAllowance($a)) {
				return $a;
			}
		}
		return null;
	}

	/**
	 * For the pages that send to many people at once (the direct message):
	 * how much of the month's included email is used, and from 95% the
	 * prompt to connect the site's own provider. '' on a site whose mail is
	 * not the included allowance.
	 */
	public static function emailUsePrompt(): string {
		$a = self::emailAllowance();
		if ($a === null || !EmailSender::usesIncludedMail()) {
			return '';
		}
		$usage = trim($a['used'] . ($a['allowance'] !== '' ? ' of ' . $a['allowance'] : ''));
		$line = 'Included email this month: ' . htmlspecialchars($usage, ENT_QUOTES, 'UTF-8') . ' sent.';
		if ($a['percent'] < self::ALLOWANCE_URGE_PERCENT) {
			return '<p class="text-muted">' . $line . '</p>';
		}
		return '<div class="alert alert-danger"><strong>' . $line . '</strong> '
			. 'When the allowance runs out, the provider refuses every email this site sends, password resets included, '
			. 'until the month rolls over. A message to many people can use the rest of it. '
			. '<a href="' . self::OWN_EMAIL_PROVIDER_URL . '">' . self::OWN_EMAIL_PROVIDER_LABEL . '</a> to send without that limit.</div>';
	}

	/** Whole days until a stored UTC timestamp, or null when unreadable. */
	public static function daysUntil(string $when): ?int {
		$when = trim($when);
		if ($when === '') {
			return null;
		}
		$stamp = strtotime($when . ' UTC');
		return $stamp === false ? null : (int)floor(($stamp - time()) / 86400);
	}

	/**
	 * 'calm' | 'soon' | 'urgent'. A failed charge or a shutdown is urgent
	 * whatever the dates say, and an operator notice is never calm; otherwise
	 * the nearer of the deadline and the fullest allowance decides.
	 */
	public static function level(string $state, ?int $days, array $allowances, string $notice = '', bool $key_missing = false): string {
		// No backups at all is as urgent as a lapsing payment: the day the site
		// is lost is the day it turns out nothing was kept.
		if ($state === 'shutdown' || $key_missing) {
			return 'urgent';
		}
		if ($state === 'grace') {
			return ($days !== null && $days <= self::URGENT_DAYS) ? 'urgent' : 'soon';
		}
		// A sentence from the operator means something has actually been done to
		// this site — sending stopped, backups paused — and a calm-looking banner
		// is the wrong frame for it whatever the billing state says.
		if ($notice !== '') {
			return 'soon';
		}
		foreach ($allowances as $a) {
			if ($a['percent'] >= self::ALLOWANCE_URGE_PERCENT || !empty($a['urgent'])) { return 'urgent'; }
		}
		foreach ($allowances as $a) {
			if (!empty($a['due'])) { return 'soon'; }
		}
		if ($days !== null && $days <= self::URGENT_DAYS) {
			return 'soon';
		}
		foreach ($allowances as $a) {
			if ($a['percent'] >= self::ALLOWANCE_WARN_PERCENT) { return 'soon'; }
		}
		return ($days !== null && $days <= self::SOON_DAYS) ? 'soon' : 'calm';
	}

	/**
	 * The headline and body for one state. $key_missing: the backups the plan
	 * includes are not running yet, so nothing may say there is nothing to do,
	 * or promise that a backup is there.
	 */
	private static function wording(string $state, string $when, bool $key_missing = false): array {
		switch ($state) {
			case 'trial':
				return array(
					'This site is on a free trial.',
					'Hosting, email and backups are included' . ($when !== '' ? ' until ' . $when : '')
						. '. Your card is already on file, and the subscription starts on its own when the '
						. 'trial ends' . ($key_missing ? '.' : ' — there is nothing to do.'));
			case 'grace':
				// No arithmetic on periods this deployment does not know. Both
				// the grace and backup storage are operator settings, and a sentence
				// here that hardcoded the difference between them would go quietly
				// wrong the day either changed — while still reading as a promise.
				return array(
					'A hosting payment did not go through.',
					'Everything keeps running' . ($when !== '' ? ' until ' . $when : ' for now')
						. '. After that this site is shut down' . ($key_missing ? '' : ', and its backups are kept for a while '
						. 'longer so it can be brought back') . '. Updating the card on file is all it takes.');
			case self::STATE_SERVICES:
				return array(
					'This site uses getjoinery\'s email service and backup storage.',
					($when !== '' ? 'They are paid for until ' . $when . '.' : 'They run against a paid-through date.')
						. ' The site itself is yours; only what is listed below is looked after for you.');
			case 'shutdown':
				return array(
					'This site has been shut down.',
					'Hosting ended after an unpaid subscription.' . ($key_missing ? '' : ' The backups are still in backup storage and '
						. 'the site can be brought back — with your own recovery key — until they are pruned.'));
			default:
				return array(
					'Hosting for this site is looked after for you.',
					'The server, outbound email and offsite backups are all included'
						. ($when !== '' ? ', and the subscription renews ' . $when : '') . '.');
		}
	}

	/** "on March 4, 2027" / "in 6 days" / "tomorrow" / "". */
	private static function whenPhrase(string $when): string {
		$days = self::daysUntil($when);
		if ($days === null) {
			return '';
		}
		if ($days < 0) {
			// A date that has passed says nothing rather than something wrong.
			// The caller composes "until <phrase>", and "until already" is the
			// sentence a site gets when a clock somewhere stopped being wound.
			return '';
		}
		if ($days <= 1) {
			return $days === 0 ? 'today' : 'tomorrow';
		}
		if ($days <= self::SOON_DAYS) {
			return 'in ' . $days . ' days';
		}
		$local = LibraryFunctions::convert_time($when, 'UTC',
			SessionControl::get_instance()->get_timezone(), 'F j, Y');
		return $local ? 'on ' . $local : '';
	}

	/** One row per allowance, with its own action where there is one. */
	private static function renderAllowances(array $allowances): string {
		$rows = '';
		foreach ($allowances as $a) {
			$near = $a['percent'] >= self::ALLOWANCE_WARN_PERCENT || !empty($a['due']);
			$usage = trim($a['used'] . ($a['allowance'] !== '' ? ' of ' . $a['allowance'] : ''));
			$rows .= '<div class="jy-hosted-plan__allowance' . ($near ? ' is-near' : '') . '">'
				. '<span class="jy-hosted-plan__allowance-label">'
				. htmlspecialchars($a['label'], ENT_QUOTES, 'UTF-8') . '</span>'
				. '<span class="jy-hosted-plan__allowance-usage">'
				. htmlspecialchars($usage, ENT_QUOTES, 'UTF-8') . '</span>';
			// The first door is always "open your own account"; a second, where
			// one is sent, is paying getjoinery again at what is on sale. Both
			// only when needed — a quiet allowance is not a sales opportunity.
			if ($near) {
				$doors = array();
				// Mail out of allowance stops everything the site sends, password
				// resets included, until the month rolls. The fix is the site's own
				// provider, on its own settings page, so that door comes first and
				// does not depend on the operator having sent a link.
				if (self::isEmailAllowance($a) && $a['percent'] >= self::ALLOWANCE_URGE_PERCENT) {
					$doors[] = '<a class="jy-hosted-plan__allowance-action" href="' . self::OWN_EMAIL_PROVIDER_URL . '">'
						. self::OWN_EMAIL_PROVIDER_LABEL . '</a>';
				}
				foreach (array('action', 'second') as $door) {
					if ($a[$door . '_label'] !== '' && preg_match('#^https://#i', $a[$door . '_url'])) {
						$doors[] = '<a class="jy-hosted-plan__allowance-action" href="'
							. htmlspecialchars($a[$door . '_url'], ENT_QUOTES, 'UTF-8') . '" rel="noopener">'
							. htmlspecialchars($a[$door . '_label'], ENT_QUOTES, 'UTF-8') . '</a>';
					}
				}
				$rows .= implode(' <span class="jy-hosted-plan__or">or</span> ', $doors);
			}
			$rows .= '</div>';
		}
		return $rows;
	}

	/**
	 * Vanilla CSS, emitted once per page.
	 *
	 * Inline for the same reason ManagedDomainNotice is: this renders under
	 * whatever theme the hosted box happens to run, and a shutdown warning that
	 * renders unstyled because a theme lacked a rule is a warning nobody reads.
	 */
	private static function css(): string {
		static $emitted = false;
		if ($emitted) {
			return '';
		}
		$emitted = true;
		return '<style id="jy-hosted-plan-css">'   /* jy-allow-style */ . '
.jy-hosted-plan{display:flex;flex-wrap:wrap;align-items:center;gap:.75rem 1rem;
 padding:.85rem 1.1rem;margin:0 0 1rem;border:1px solid;border-radius:.5rem;font-size:.9rem;line-height:1.45}
.jy-hosted-plan__text{flex:1 1 22rem;min-width:0}
.jy-hosted-plan__action{flex:0 0 auto;display:inline-block;padding:.45rem .95rem;
 border-radius:.35rem;font-weight:600;text-decoration:none;background:#1f2937;color:#fff}
.jy-hosted-plan__action:hover{background:#111827;color:#fff}
.jy-hosted-plan__key{flex:1 1 100%;margin:0;padding:.55rem 0 0;border-top:1px solid rgba(0,0,0,.12)}
.jy-hosted-plan__key a{font-weight:600;text-decoration:underline;color:inherit}
.jy-hosted-plan__allowances{flex:1 1 100%;display:flex;flex-wrap:wrap;gap:.35rem .9rem;
 margin:.25rem 0 0;padding:.55rem 0 0;border-top:1px solid rgba(0,0,0,.12);font-size:.85rem}
.jy-hosted-plan__allowance{display:flex;align-items:baseline;gap:.4rem}
.jy-hosted-plan__allowance-label{font-weight:600}
.jy-hosted-plan__allowance.is-near .jy-hosted-plan__allowance-usage{font-weight:700}
.jy-hosted-plan__allowance-action{text-decoration:underline}
.jy-hosted-plan--calm{background:#eff6ff;border-color:#bfdbfe;color:#1e3a5f}
.jy-hosted-plan--soon{background:#fffbeb;border-color:#fcd34d;color:#78350f}
.jy-hosted-plan--urgent{background:#fef2f2;border-color:#fca5a5;color:#7f1d1d}
.jy-hosted-plan--urgent .jy-hosted-plan__action{background:#b91c1c}
.jy-hosted-plan--urgent .jy-hosted-plan__action:hover{background:#991b1b}
@media (prefers-color-scheme:dark){
 .jy-hosted-plan__allowances,.jy-hosted-plan__key{border-top-color:rgba(255,255,255,.18)}
 .jy-hosted-plan--calm{background:#16243a;border-color:#2c4a72;color:#dbeafe}
 .jy-hosted-plan--soon{background:#3a2c10;border-color:#78561a;color:#fef3c7}
 .jy-hosted-plan--urgent{background:#3a1717;border-color:#7f2a2a;color:#fee2e2}
}
</style>';
	}
}
