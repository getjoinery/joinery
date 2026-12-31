<?php
/**
 * MailboxAccessChanges — the record of who was given a mailbox's mail, and the
 * question asked before a mailbox already in use is opened to somebody new.
 *
 * Two things hand a mailbox's mail to someone: a grant (a person can read it)
 * and a forwarding address (a copy of what arrives goes there), set on the
 * mailbox or by a filter. A third takes it from the people who have it: the
 * mailbox no longer gets the mail of its address (it or its domain is renamed,
 * switched off or deleted, or it moves to another), which leaves the address
 * free for another, or the outside account it imports from is pointed at another. Any admin of level 8 may do all three. So that
 * nobody's mail is opened or moved quietly:
 *
 * - EVERY SUCH CHANGE A PERSON MAKES IS WRITTEN DOWN, in the same transaction as
 *   the change: a change whose record cannot be written is not made. The writers
 *   are the models' own save() and permanent_delete(), so no page can forget it
 *   (InboundEmailMailboxGrant, InboundEmailAlias, InboundEmailDomain,
 *   InboundEmailFilter, InboundImapAccount).
 *   A change no signed-in person makes (an install script) is not recorded.
 * - THE PEOPLE WHO HOLD THE MAILBOX SEE IT on their Email settings page, and
 *   admins on the mailbox's editor (forMailbox()).
 * - Opening a mailbox IN USE (somebody holds it, or it has mail) asks first:
 *   confirmation() returns what to ask, unless the person changing it holds the
 *   mailbox themselves. The tick carries the key of the very change that was
 *   shown, so a tick for one person does not confirm another.
 * - An account recovered through DNS in the last 30 days opens no mailbox in
 *   use to anybody new, its own included, and takes no mail from one: it is not
 *   renamed, moved, switched off or deleted, which would leave its address free
 *   for a new mailbox or the domain's catch-all (recoveryRefusal()). Either
 *   would outlast its holder taking the account back.
 *
 * Rows land in the general event log (evl_event_logs) as `mail_access_change`,
 * the note `alias={id} domain={id} change={word}` and then `user={id}`,
 * `to={address}` or `address={address}`. alias=0 is a filter for every mailbox in the domain. Never
 * anything from the mail itself.
 *
 * @version 1.2 - recoveryRefusal()
 * @version 1.1 - a change made in a Log in as user session names the administrator (card 438)
 * @version 1.0
 */

class MailboxAccessChanges {

	const EVENT = 'mail_access_change';

	const GIVEN   = 'given';     // user= may now read the mailbox
	const REMOVED = 'removed';   // user= may no longer
	const FORWARD = 'forward';   // arriving mail is now forwarded to=
	const STOPPED = 'stopped';   // mail to address= no longer reaches the mailbox

	/** The field a form sends the confirmation in. */
	const FIELD = 'confirm_access_change';

	/** How many people a question names before it counts the rest. */
	const NAMES_SHOWN = 3;

	// ------------------------------------------------------------ the record

	public static function given(int $alias_id, int $domain_id, int $user_id): void {
		self::write($alias_id, $domain_id, self::GIVEN . ' user=' . $user_id);
	}

	public static function removed(int $alias_id, int $domain_id, int $user_id): void {
		self::write($alias_id, $domain_id, self::REMOVED . ' user=' . $user_id);
	}

	/** $alias_id 0: a filter for every mailbox in the domain. */
	public static function forwarding(int $alias_id, int $domain_id, string $address): void {
		self::write($alias_id, $domain_id, self::FORWARD . ' to=' . preg_replace('/\s+/', '', $address));
	}

	/** $address as the mailbox's rows held it before the change, never one typed now: the row is declared content-free. */
	public static function stopped(int $alias_id, int $domain_id, string $address): void {
		SealedEgressGuard::contentFree('mail_access_stopped', function () use ($alias_id, $domain_id, $address) {
			self::write($alias_id, $domain_id, self::STOPPED . ' address=' . preg_replace('/\s+/', '', $address));
		});
	}

	/**
	 * Run $work, a change and its record, as one transaction, and then what
	 * waits for the commit: the Fortress anchor settles (its notices, a renamed
	 * mailbox's old address) and the relay is told, once.
	 */
	public static function together(callable $work) {
		return RelayMapSync::once(function () use ($work) {
			$result = DbConnector::transaction($work);
			FortressAnchorRows::afterCommit();
			return $result;
		});
	}

	/** Throws when the row cannot be written, so the caller's transaction takes the change back. */
	private static function write(int $alias_id, int $domain_id, string $change): void {
		$actor_id = self::actor();
		if ($actor_id <= 0) {
			return;
		}
		SystemBase::rule_checked_write(function () use ($actor_id, $alias_id, $domain_id, $change) {
			$log = new EventLog(NULL);
			$log->set('evl_event', self::EVENT);
			$log->set('evl_usr_user_id', $actor_id);
			$log->set('evl_was_success', true);
			$log->set('evl_note', 'alias=' . max(0, $alias_id) . ' domain=' . max(0, $domain_id) . ' change=' . $change);
			$log->save();
		});
	}

	/** The person really there: the administrator, in an account they came into with Log in as user. */
	private static function actor(): int {
		return intval(SessionControl::get_instance()->get_user_id(TRUE));
	}

	/**
	 * The changes to mailbox $alias_id in the last $days days, newest first,
	 * those of its domain's filters for every mailbox included: when (UTC, as
	 * stored), who made it, and what, in words.
	 *
	 * @return array<int, array{time:string, who:string, what:string}>
	 */
	public static function forMailbox(int $alias_id, int $domain_id, int $days = MailboxReadAudit::HOLDER_VIEW_DAYS): array {
		if ($alias_id <= 0) {
			return array();
		}
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			"SELECT evl_usr_user_id, evl_create_time, evl_note FROM evl_event_logs
			 WHERE evl_event = ? AND evl_create_time > now() - make_interval(days => ?)
			   AND (evl_note LIKE ? OR evl_note LIKE ?)
			 ORDER BY evl_create_time DESC, evl_event_log_id DESC");
		$q->execute(array(self::EVENT, max(1, $days), 'alias=' . $alias_id . ' %', 'alias=0 domain=' . $domain_id . ' %'));
		$out = array();
		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
			$what = self::inWords((string)$r['evl_note']);
			if ($what !== null) {
				$out[] = array(
					'time' => (string)$r['evl_create_time'],
					'who'  => self::name(intval($r['evl_usr_user_id'])),
					'what' => $what,
				);
			}
		}
		return $out;
	}

	/** A note this class wrote, as a sentence; null for anything else. */
	private static function inWords(string $note): ?string {
		if (!preg_match('/^alias=([0-9]+) domain=[0-9]+ change=([a-z]+) (user|to|address)=(\S+)$/', $note, $m)) {
			return null;
		}
		if ($m[2] === self::FORWARD && $m[3] === 'to') {
			return ($m[1] === '0' ? 'Set a filter that forwards mail of every mailbox in the domain to ' : 'Set mail to be forwarded to ') . $m[4];
		}
		if ($m[2] === self::STOPPED && $m[3] === 'address') {
			return 'Stopped mail to ' . $m[4] . ' from reaching this mailbox';
		}
		if ($m[3] !== 'user') {
			return null;
		}
		if ($m[2] === self::GIVEN) {
			return 'Gave access to ' . self::name(intval($m[4]));
		}
		return $m[2] === self::REMOVED ? 'Took access away from ' . self::name(intval($m[4])) : null;
	}

	private static function name(int $user_id): string {
		$user = $user_id > 0 ? new User($user_id, TRUE) : null;
		if (!$user || !$user->key) {
			return 'A removed account';
		}
		return trim((string)$user->display_name()) ?: $user->login_label();
	}

	/**
	 * Why the person here may not give the mailbox, or a copy of its mail, to
	 * anybody new, nor stop its mail from reaching it, or null: their account is
	 * in the 30 days after a recovery through DNS and the mailbox has a holder or
	 * mail. The models ask it before they write (InboundEmailMailboxGrant,
	 * InboundEmailAlias, InboundEmailDomain, InboundEmailFilter, InboundImapAccount).
	 *
	 * @param int $alias_id the mailbox, 0 for every mailbox in $domain_id
	 */
	public static function recoveryRefusal(int $alias_id, int $domain_id): ?string {
		$actor_id = self::actor();
		$refusal = $actor_id > 0 ? DnsRecovery::brakeMessage(new User($actor_id, TRUE)) : null;
		if ($refusal === null) {
			return null;
		}
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			'SELECT EXISTS (SELECT 1 FROM iea_inbound_email_aliases a WHERE '
			. ($alias_id > 0 ? 'a.iea_inbound_email_alias_id' : 'a.iea_ied_inbound_email_domain_id') . ' = ?
			   AND (EXISTS (SELECT 1 FROM ieg_inbound_email_mailbox_grants g WHERE g.ieg_iea_inbound_email_alias_id = a.iea_inbound_email_alias_id)
			     OR EXISTS (SELECT 1 FROM iem_inbound_email_messages m WHERE m.iem_iea_inbound_email_alias_id = a.iea_inbound_email_alias_id)))');
		$q->execute(array($alias_id > 0 ? $alias_id : $domain_id));
		return $q->fetchColumn() ? $refusal : null;
	}

	// ---------------------------------------------------------- the question

	/**
	 * What the signed-in person must confirm before these people are given the
	 * mailbox, or its mail is forwarded to these addresses; null when there is
	 * nothing to ask: nothing new, a mailbox not in use, or their own.
	 *
	 * @param int      $alias_id   the mailbox, 0 for every mailbox in $domain_id
	 * @param int[]    $user_ids   the people it does not have yet
	 * @param string[] $addresses  the forwarding addresses it does not have yet
	 * @return array{key:string, text:string}|null
	 */
	public static function confirmation(int $alias_id, int $domain_id, array $user_ids, array $addresses): ?array {
		$user_ids = array_values(array_unique(array_filter(array_map('intval', $user_ids), function ($id) { return $id > 0; })));
		$addresses = array_values(array_unique($addresses));
		if (!$user_ids && !$addresses) {
			return null;
		}
		$in_use = $alias_id > 0 ? self::mailboxInUse($alias_id) : self::domainInUse($domain_id);
		if ($in_use === null) {
			return null;
		}
		sort($user_ids);
		sort($addresses);
		$does = array();
		if ($user_ids) {
			$actor_id = self::actor();
			$names = array_map(function ($id) use ($actor_id) { return $id === $actor_id ? 'you' : self::name($id); }, $user_ids);
			$does[] = 'lets ' . self::listed($names) . ' read all its mail';
		}
		if ($addresses) {
			$does[] = 'forwards mail that arrives to ' . self::listed($addresses);
		}
		return array(
			'key'  => substr(hash('sha256', json_encode(array($alias_id, $domain_id, $user_ids, $addresses))), 0, 24),
			'text' => $in_use . ' This change ' . implode(' and ', $does) . '. It is written down, and everyone with access to '
				. ($alias_id > 0 ? 'the mailbox' : 'one of the mailboxes') . ' can see it in their Email settings.',
		);
	}

	/** Did this form confirm exactly $ask? */
	public static function confirmed(array $input, array $ask): bool {
		return is_string($input[self::FIELD] ?? null) && hash_equals($ask['key'], $input[self::FIELD]);
	}

	/** The message over a form that came back for its confirmation. */
	public static function notSavedYet(): string {
		return 'Nothing is saved yet: this mailbox is in use. Read what the change does at the end of the form, tick the box and save again.';
	}

	/** The question and its tick box, just above the form's save button. */
	public static function renderQuestion($formwriter, ?array $ask): void {
		if ($ask === null) {
			return;
		}
		echo '<div class="jy-callout"><p>' . htmlspecialchars($ask['text']) . '</p></div>';
		$formwriter->checkboxinput(self::FIELD, 'Yes, make this change', array('checked_value' => $ask['key'], 'checked' => false));
	}

	/** How a mailbox is in use by others, as a sentence; null when it is not, or when the signed-in person holds it. */
	private static function mailboxInUse(int $alias_id): ?string {
		$holders = InboundEmailMailboxGrant::user_ids_for_alias($alias_id);
		if (in_array(self::actor(), $holders, true)) {
			return null;
		}
		if ($holders) {
			return self::listed(array_map(function ($id) { return self::name($id); }, $holders)) . ' already '
				. (count($holders) === 1 ? 'uses' : 'use') . ' this mailbox.';
		}
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			'SELECT EXISTS (SELECT 1 FROM iem_inbound_email_messages WHERE iem_iea_inbound_email_alias_id = ?)');
		$q->execute(array($alias_id));
		return $q->fetchColumn() ? 'This mailbox already has mail.' : null;
	}

	/** The same for a domain: does a mailbox in it that the signed-in person does not hold have a holder or mail? */
	private static function domainInUse(int $domain_id): ?string {
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			'SELECT COUNT(*) FROM iea_inbound_email_aliases a
			 WHERE a.iea_ied_inbound_email_domain_id = ? AND a.iea_delete_time IS NULL
			   AND NOT EXISTS (SELECT 1 FROM ieg_inbound_email_mailbox_grants g
			       WHERE g.ieg_iea_inbound_email_alias_id = a.iea_inbound_email_alias_id AND g.ieg_usr_user_id = ?)
			   AND (EXISTS (SELECT 1 FROM ieg_inbound_email_mailbox_grants g WHERE g.ieg_iea_inbound_email_alias_id = a.iea_inbound_email_alias_id)
			     OR EXISTS (SELECT 1 FROM iem_inbound_email_messages m WHERE m.iem_iea_inbound_email_alias_id = a.iea_inbound_email_alias_id))');
		$q->execute(array($domain_id, self::actor()));
		$count = intval($q->fetchColumn());
		if ($count === 0) {
			return null;
		}
		return $count === 1 ? 'One mailbox in this domain that is not yours is in use.'
			: $count . ' mailboxes in this domain that are not yours are in use.';
	}

	private static function listed(array $names): string {
		$more = count($names) - self::NAMES_SHOWN;
		if ($more > 0) {
			$names = array_slice($names, 0, self::NAMES_SHOWN);
			$names[] = $more . ' more';
		}
		$last = array_pop($names);
		return $names ? implode(', ', $names) . ' and ' . $last : (string)$last;
	}
}
?>
