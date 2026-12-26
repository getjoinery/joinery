<?php
/**
 * CampaignSender — sends queued campaign emails, one recipient at a time.
 *
 * The SendCampaigns task calls send_due() every run; the "Send queued emails"
 * and "Send test" buttons on the campaign admin pages call send_due() and
 * send_test(). Each recipient is checked again at send time (spec
 * email_lists_plugin B6): someone who left the campaign's list, opted out of
 * announcements (a campaign to no list, unless it is a service notice), or
 * whose account was closed or disabled since it was queued is not sent to.
 * A recipient is marked sent only after the provider took the message, and a
 * second pass skips anyone already sent, so a pass that stops part way
 * resumes where it stopped. On the included email nothing is queued or sent
 * (CampaignRules); a test send to yourself still is.
 *
 * @version 1.7 - a campaign that cannot be sent (its template was deleted or renamed) stays queued with the reason on
 *   it, and the campaigns after it still go out
 * @version 1.6 - a campaign to no list can be stopped too (CampaignOptOut): the headers, a footer link, and the check at
 *   send time; preview() is the message as it would go out
 * @version 1.5 - a campaign to a list carries the one-click unsubscribe headers (CampaignUnsubscribe)
 * @version 1.4 - nor is an account that is disabled
 * @version 1.3 - an account closed since the campaign was queued is not sent to
 * @version 1.2 - campaign mail is unrecorded: each send has its own erc_email_recipients row
 * @version 1.1 - campaigns go out with the mailing_list_footer footer
 * @version 1.0 - from the adm/admin_emails_send.php page
 */
class CampaignSender {

	/**
	 * Send every queued campaign whose scheduled time has passed. One that
	 * cannot be sent keeps its place in the queue and says why
	 * (eml_held_reason); the others still go out.
	 *
	 * @return array{emails:int, sent:int, failed:int, skipped:int, held:int, stopped:string[]} stopped: what
	 *   stopped a campaign, a line for each
	 */
	public static function send_due(): array {
		$totals = array('emails' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0, 'held' => 0, 'stopped' => array());
		$emails = new MultiEmail(array('scheduleddate' => MultiEmail::SCHEDULED_PAST, 'status' => Email::EMAIL_QUEUED));
		// Queued before the site moved back to included email: held, not sent,
		// and its page says why (spec email_lists_plugin §5).
		if (CampaignRules::refusal() !== null) {
			foreach ($emails as $email) {
				if ($email->get('eml_held_reason') !== CampaignRules::HELD) {
					$email->set('eml_held_reason', CampaignRules::HELD);
					$email->save();
				}
				$totals['held']++;
			}
			return $totals;
		}
		foreach ($emails as $email) {
			$totals['emails']++;
			$said = $email->get('eml_held_reason');
			try {
				$result = self::send_email($email);
			} catch (\Throwable $e) {
				$totals['stopped'][] = 'campaign "' . $email->get('eml_subject') . '": ' . $e->getMessage();
				$why = mb_substr('This campaign could not be sent, and is tried again on every run: ' . $e->getMessage(), 0, 255);
				if ($why !== $said) {
					$email->set('eml_held_reason', $why);
					$email->save();
				}
				continue;
			}
			foreach (array('sent', 'failed', 'skipped') as $k) {
				$totals[$k] += $result[$k];
			}
		}
		return $totals;
	}

	/**
	 * Send one campaign to its recipients not yet sent, then mark it sent.
	 *
	 * @return array{sent:int, failed:int, skipped:int}
	 */
	public static function send_email(Email $email): array {
		$refusal = CampaignRules::refusal();
		if ($refusal !== null) {
			throw new CampaignRefusedException($refusal);
		}
		if ($email->get('eml_held_reason')) {
			$email->set('eml_held_reason', null);
		}
		list($list, $list_name) = self::list_of($email);
		$out = array('sent' => 0, 'failed' => 0, 'skipped' => 0);

		$footer = self::footer();
		foreach (new MultiEmailRecipient(array('email_id' => $email->key, 'sent' => FALSE)) as $recipient) {
			// Another pass may have sent this one since the list was read.
			$fresh = new EmailRecipient($recipient->key, TRUE);
			if ($fresh->is_sent() || (int)$fresh->get('erc_status') === EmailRecipient::UNSUBSCRIBED) {
				continue;
			}

			$user_id = $recipient->get('erc_usr_user_id');
			$user = $user_id ? new User($user_id, TRUE) : null;

			// Still wanted, now? (B6)
			// Consented, not only on the list: an address changed without proof since
			// queueing has not confirmed, and the send would go to it.
			$left_list = $list && $user && !$list->is_consented($user->key);
			$opted_out = $user && $email->is_refused_by($user);
			$left_site = $user && !Email::may_receive($user);
			if ($left_list || $opted_out || $left_site) {
				$recipient->set('erc_status', EmailRecipient::UNSUBSCRIBED);
				$recipient->save();
				$out['skipped']++;
				continue;
			}

			$address = $user ? $user->get('usr_email') : $recipient->get('erc_email');
			// The email service would drop it without a word.
			if (RefusedAddress::of($address) !== null) {
				$recipient->set('erc_email', $address);
				$recipient->set('erc_status', EmailRecipient::REFUSED);
				$recipient->save();
				$out['skipped']++;
				continue;
			}
			$name = $user ? $user->display_name() : $recipient->get('erc_name');
			$data = $user ? $user->export_as_array() : array(
				'usr_email' => $recipient->get('erc_email'),
				'usr_first_name' => $recipient->get('erc_name'),
			);

			$sender = new EmailSender();
			// One per subscriber, recorded in erc_email_recipients, not the outbox.
			$ok = (bool)$sender->send(self::build_message($email, $data, $address, $name, $user, $list, $list_name, $footer)
				->unrecorded('campaign recipient'));
			if ($ok) {
				$recipient->set('erc_sent_time', 'now()');
				$recipient->set('erc_status', EmailRecipient::EMAIL_SENT);
				$out['sent']++;
			} else {
				$recipient->set('erc_status', EmailRecipient::SEND_FAILURE);
				$out['failed']++;
			}
			$recipient->save();
		}

		$email->set('eml_sent_time', 'now()');
		$email->set('eml_status', Email::EMAIL_SENT);
		$email->save();
		return $out;
	}

	/**
	 * Queue a campaign to a mailing list's subscribers, for a task or a plugin
	 * that writes one (the event_manager weekly digest). Every campaign rule
	 * applies, as for one composed on the admin pages. Returns the Email, or
	 * null when nobody on the list has an address (nothing is kept). Throws
	 * CampaignRefusedException on the included email, before writing anything.
	 */
	public static function queue_to_list(int $mailing_list_id, string $subject, string $html, string $inner_template): ?Email {
		$refusal = CampaignRules::refusal();
		if ($refusal !== null) {
			throw new CampaignRefusedException($refusal);
		}
		$email = new Email(NULL);
		$email->set('eml_subject', mb_substr($subject, 0, 255));
		$email->set('eml_message_html', $html);
		$email->set('eml_message_plain', LibraryFunctions::htmlToText($html));
		$email->set('eml_message_template_html', $inner_template);
		$email->set('eml_status', Email::EMAIL_CREATED);
		$email->set('eml_type', Email::TYPE_MARKETING);
		$email->set('eml_mlt_mailing_list_id', $mailing_list_id);
		$email->save();
		$email->load();
		if ($email->queue() === 0) {
			$email->permanent_delete();
			return null;
		}
		return $email;
	}

	/** Send the campaign to $to alone, as a test. True when the provider took it. */
	public static function send_test(Email $email, User $to): bool {
		list($list, $list_name) = self::list_of($email);
		$message = self::build_message($email, $to->export_as_array(), $to->get('usr_email'), $to->display_name(), $to, $list, $list_name, self::footer());
		$message->unrecorded('campaign test');
		$sender = new EmailSender();
		return (bool)$sender->send($message);
	}

	/** The campaign's HTML as $as would get it, for the preview on its page. */
	public static function preview(Email $email, User $as): string {
		list($list, $list_name) = self::list_of($email);
		return (string)self::build_message($email, $as->export_as_array(), $as->get('usr_email'), $as->display_name(), $as, $list, $list_name, self::footer())->getHtmlBody();
	}

	/** The campaign's mailing list and its name, or [null, null]. */
	private static function list_of(Email $email): array {
		if (!$email->get('eml_mlt_mailing_list_id')) {
			return array(null, null);
		}
		$list = new MailingList($email->get('eml_mlt_mailing_list_id'), TRUE);
		return $list->key ? array($list, $list->get('mlt_name')) : array(null, null);
	}

	/**
	 * The footer campaigns go out with: the site's mailing_list_footer, or the
	 * plugin's own text of it where a site has deleted that row, so a campaign
	 * to a list always carries its unsubscribe link.
	 *
	 * @return string|array a template name, or ['body' => text]
	 */
	public static function footer() {
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			"SELECT 1 FROM emt_email_templates WHERE emt_name = 'mailing_list_footer' AND emt_delete_time IS NULL LIMIT 1");
		$q->execute();
		if ($q->fetchColumn()) {
			return 'mailing_list_footer';
		}
		return array('body' => rtrim((string)file_get_contents(PathHelper::getIncludePath('plugins/email_lists/email_templates/mailing_list_footer.html')), "\n"));
	}

	/** @param string|array $footer from footer(), worked out once per send */
	private static function build_message(Email $email, array $recipient_data, $address, $name, ?User $user, ?MailingList $list, ?string $list_name, $footer): EmailMessage {
		// What this campaign's unsubscribe stops, or null: a service notice, or
		// a recipient with no account to remember the choice for.
		$stops = !$user || $email->is_service_notice() ? null : ($list ? (int)$list->key : CampaignUnsubscribe::ANNOUNCEMENTS);
		$message = EmailMessage::fromTemplate($email->get('eml_message_template_html'), array(
			'subject' => $email->get('eml_subject'),
			'preview_text' => $email->get('eml_preview_text'),
			'body' => $email->get('eml_message_html'),
			'utm_medium' => 'email',
			'utm_campaign' => $list_name,
			'utm_content' => urlencode((string)$email->get('eml_subject')),
			'mailing_list_id' => $list ? $list->key : null,
			'mailing_list_string' => $list_name,
			// A site with no key to sign a link with sends the person to the
			// preferences page, which asks them to sign in.
			'announcements_opt_out_url' => $stops === CampaignUnsubscribe::ANNOUNCEMENTS
				? (CampaignUnsubscribe::link((int)$user->key, $stops) ?? LibraryFunctions::get_absolute_url('/profile/contact_preferences')) : null,
			'recipient' => $recipient_data,
		), $footer);
		$message->subject($email->get('eml_subject'))->to($address, $name);
		$settings = Globalvars::get_instance();
		if ($email->get('eml_from_address') && $email->get('eml_from_address') != $settings->get_setting('defaultemail')) {
			$message->from($email->get('eml_from_address'), $email->get('eml_from_name'));
		}
		if ($stops !== null) {
			CampaignUnsubscribe::add_headers($message, (int)$user->key, $stops);
		}
		return $message;
	}
}
