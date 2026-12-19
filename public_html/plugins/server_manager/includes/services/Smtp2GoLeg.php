<?php
/**
 * Smtp2GoLeg — the three provider acts that give one customer outbound mail,
 * whoever the customer is.
 *
 * A Managed site (ProvisionHostedMail, one step per tick against a provision
 * row) and a self-hosted services tenant (JoineryServices, all at once in the
 * enrol call) build the same thing at SMTP2GO: a subaccount capped at the
 * allowance, a sender domain inside it, and one SMTP user inside that. What
 * differs is only where the credential goes afterwards — over the agent
 * channel, or back in the enrol response. So the provider calls live here
 * once, with their rules (specs/services_phase2_platform.md §2, §14):
 *
 *   - the subaccount id must be saved by the caller BEFORE the limit is set,
 *     which is why creation and the limit are two functions: a crash between
 *     them must never orphan a subaccount this plane never names again;
 *   - zero DNS records from the provider is a failure, not a note — a sender
 *     domain with nothing to publish never verifies;
 *   - the SMTP username carries the customer's slug and the test_ prefix of a
 *     test purchase; the user is minted in the provider's sandbox status when
 *     this plane says so (server_manager_smtp2go_sandbox_users).
 *
 * Nothing here ever puts the master key on a box.
 *
 * @version 1.6 - says an unverified sending domain has its mail refused, not sent unsigned
 * @version 1.5 - ensureWebhook(): every subaccount reports its sends to this site's webhook
 * @version 1.4 - the sending identity is the customer's own domain, not mail.<domain>: the
 *   provider refuses an envelope sender whose domain has no MX or address record (B165)
 * @version 1.3 - customers send on port 2525: Linode blocks 587 (B163)
 * @version 1.2 - a blank allowance reads as 2,000, the default
 * @version 1.1 - createSubaccount() takes the allowance, not an email: the provider would invite
 *   the email into its console
 * @version 1.0 - lifted from ProvisionHostedMail
 */
class Smtp2GoLeg {

	/**
	 * Where every customer sends through. Port 2525, not 587: Linode blocks
	 * outbound 25, 465 and 587 on its accounts (dev's own cannot reach
	 * mail.smtp2go.com:587, live 2026-10-27), and the provider takes the same
	 * STARTTLS submission on 2525, which no cloud we use blocks.
	 */
	const SMTP_HOST = 'mail.smtp2go.com';
	const SMTP_PORT = 2525;

	/**
	 * The sending identity is the customer's own domain.
	 *
	 * Hosted mail is an onboarding convenience for the owner's everyday email
	 * (hello@theirdomain.com), with a small allowance; bulk or automated mail
	 * on a split identity is for a customer's own provider account. So the
	 * domain verified at the provider is the one the owner's From address is
	 * on, which is what the setup wizard suggests ({first name}@{domain}).
	 *
	 * It is also the domain that can be routed. The provider refuses an
	 * envelope sender whose domain has neither an MX nor an address record, and
	 * a site's own domain always has the address record the site answers on.
	 * The records it asks for are uniquely named CNAMEs (s<id>._domainkey,
	 * em<id>), so they sit beside the domain's own SPF and DKIM, not over them.
	 */
	public static function sendingDomain(string $domain): string {
		return strtolower(trim($domain));
	}

	/**
	 * Create the customer's subaccount. Returns the id; the CALLER SAVES IT
	 * BEFORE calling setLimit() — a crash between the two would otherwise
	 * leave a subaccount at the provider that nothing here names again.
	 */
	public static function createSubaccount(Smtp2GoClient $client, string $label, int $allowance): string {
		return $client->addSubaccount($label, $allowance);
	}

	/** Cap the subaccount at the allowance. Convergent; safe to repeat. */
	public static function setLimit(Smtp2GoClient $client, string $subaccount_id, int $allowance): void {
		$client->setSubaccountLimit($subaccount_id, $allowance);
	}

	/**
	 * Make sure the subaccount reports its sends to this site's webhook, which
	 * moves the customer's sent count. Convergent: a subaccount already
	 * pointing here is left alone, so a retried step never adds a second one.
	 * A webhook on the master account does not see a subaccount's sends, which
	 * is why every subaccount needs its own.
	 *
	 * Returns '' when the webhook is in place, or why it could not be: a
	 * missing webhook secret is a setup gap on this site, not a reason to hold
	 * up the customer's mail, so the caller notes it and carries on.
	 */
	public static function ensureWebhook(Smtp2GoClient $client, string $subaccount_id): string {
		$secret = trim(ProvisioningSetup::readSecret('server_manager_smtp2go_webhook_secret'));
		if ($secret === '') {
			return 'No SMTP2GO webhook secret is set on this site (Provisioning Setup, Hosted tier), so this '
				. 'customer\'s sends are not reported here. Their mail works; the sent count stays at zero.';
		}
		$url = self::webhookUrl();
		foreach ($client->listWebhooks($subaccount_id) as $hook) {
			if (rtrim($hook['url'], '/') === $url) {
				return '';
			}
		}
		$client->addWebhook($subaccount_id, $url, $secret);
		return '';
	}

	/** Where a subaccount's webhook points: this site's /ajax/smtp2go_webhook. */
	public static function webhookUrl(): string {
		return rtrim(LibraryFunctions::get_absolute_url('/ajax/smtp2go_webhook'), '/');
	}

	/**
	 * Register the sender domain inside the subaccount and return the provider's
	 * id and the DNS records to publish.
	 *
	 * @throws Smtp2GoLegException when the provider answered with no records.
	 * @return array{id:string, records:array}
	 */
	public static function addSenderDomain(Smtp2GoClient $client, string $subaccount_id, string $sender_domain): array {
		$result = $client->addDomain($subaccount_id, $sender_domain);
		// NO RECORDS IS A FAILURE, not a note. A sending domain with nothing to
		// publish never verifies, so the provider would refuse this site's mail
		// for ever — while the subaccount, the domain and the SMTP user all looked
		// set up and every dashboard read green. The likeliest cause is the
		// client not recognising the shape the provider answered in, which is
		// exactly the kind of thing that must stop the line rather than pass
		// quietly through it.
		if (!$result['records']) {
			throw new Smtp2GoLegException(
				'The provider registered the sending domain but this platform could not read any DNS '
				. 'records out of its answer. Nothing was published, so mail from this site would be '
				. 'unsigned. Capture the domain/add response and check Smtp2GoProvider::recordsOf '
				. 'against it before retrying.');
		}
		return $result;
	}

	/**
	 * Mint the one credential that reaches the customer's box: an SMTP user
	 * inside their own subaccount, named for their slug.
	 *
	 * @return array{username:string, password:string, id:string}
	 */
	public static function mintSmtpUser(Smtp2GoClient $client, string $subaccount_id, string $slug, string $prefix): array {
		$username = Smtp2GoClient::mintUsername($slug, $prefix);
		$password = Smtp2GoClient::mintPassword();
		return $client->addSmtpUser($subaccount_id, $username, $password, self::sandboxUsers());
	}

	/**
	 * The values a site sends through this credential with. VALUES ONLY: which
	 * settings they land in is decided on the site (utils/hosted_mail_settings.php
	 * for a Managed node, the Email step's enrol handler for a services tenant),
	 * and this end cannot name a setting.
	 *
	 * The envelope sender and the HELO name are the SENDING identity, which is
	 * the subdomain the provider verified — not the apex the site answers on.
	 * Getting this wrong is the difference between mail that authenticates and
	 * mail that lands in spam.
	 */
	public static function sendValues(string $username, string $password, string $sender_domain): array {
		return array(
			'service'  => 'smtp',
			'host'     => self::SMTP_HOST,
			'port'     => self::SMTP_PORT,
			'username' => $username,
			'password' => $password,
			'sender'   => 'bounces@' . $sender_domain,
			'helo'     => $sender_domain,
			'hostname' => $sender_domain,
		);
	}

	/**
	 * Does this plane mint its customers' SMTP users in the provider's sandbox
	 * status (accepted, counted, never delivered)? On for a rehearsal plane, so
	 * a site built to prove the pipeline can email nobody; off for real.
	 */
	public static function sandboxUsers(): bool {
		$value = trim((string)Globalvars::get_instance()->get_setting('server_manager_smtp2go_sandbox_users', false, true));
		return $value !== '' && $value !== '0';
	}

	/** The monthly send allowance every customer subaccount is capped at. */
	public static function sendAllowance(): int {
		$value = (int)Globalvars::get_instance()->get_setting('server_manager_hosted_send_allowance', true, true);
		return $value > 0 ? $value : 2000;
	}
}

class Smtp2GoLegException extends Exception {}
