<?php
/** @joinery-test
 * name: protect_optin
 * tier: safe
 * env: any
 * needs: []
 * covers: [public_html/plugins/mailbox/provisioning/rspamd_stateless.sh, public_html/plugins/mailbox/provisioning/provision_relay_main.sh]
 */
/**
 * Send protection is an opt-in, and the DNS shape follows the opt-in
 * (specs/mailbox_relay_surface_simplification.md).
 *
 * The defect this suite exists to hold shut:
 *
 *   The protected DNS shape tells the world to REJECT anything the sealed key
 *   did not sign. MailboxDkimSigner only signs with that key once
 *   ied_is_protected_identity is set. Branching the shape on anything else — the
 *   protection level, or the sending lock merely being asked for — hands a
 *   domain whose key signs nothing a record set that rejects its own outgoing
 *   mail.
 *
 * Also asserted, because each was a surface that told the operator something
 * untrue:
 *
 *   - The guided box offers NO send-protection step. Its three steps were the
 *     owner question, the activate button and the Standard-subdomain offer; all
 *     three exist only because of send protection, and a numbered list means
 *     these are things you have not done yet.
 *   - Relay rows and cards reach only mailboxes whose domain needs a relay.
 *   - The receive-mode choice no longer blocks any mailbox page.
 *   - Destroying the on-disk signing key refuses an unregistered domain, and is
 *     never wired to run on its own.
 *
 * Run: php plugins/mailbox/tests/protect_optin_test.php
 *
 * @version 1.9 - the Sending identity panel yields the top to open machine sender steps
 * @version 1.8 - the editor's link to the owner question is send_protection_setup_url()
 * @version 1.7 - the ceremony is one ordered table; its publish box is named for group 1
 * @version 1.6 - the strict records come from strictStageRecords(), shared with the one press
 * @version 1.5 - the strict DMARC value is built by foldDmarc(), read through its helper
 * @version 1.4 - the Step 1 box names its plan to the Apply handler
 * @version 1.3 - who owns the key is asked in the sending-identity panel, which leads Setup until answered
 * @version 1.2 - the sending-identity panel sits at the foot of Setup; no Advanced disclosure
 * @version 1.1 - the send-protection row and the finishing step follow the
 *   sending-lock add-on (asked for, then finished), not a level
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/InboundEmailSetupCheck.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/protect_identity.php'));

/**
 * A real InboundEmailDomain with the two facts under test overridden.
 *
 * A subclass rather than a duck-typed stub on purpose: the methods being
 * exercised type-hint InboundEmailDomain, and loosening a production signature
 * so a test can pass something else would be the test damaging the code it is
 * meant to protect. Constructed with NULL — an unsaved row, no database.
 */
class PoFakeDomain extends InboundEmailDomain {
	private $po_protected;
	private $po_level;
	public function __construct(bool $protected, string $level, bool $lock_requested = false) {
		parent::__construct(NULL);
		$this->po_protected = $protected;
		$this->po_level = $level;
		$this->set('ied_domain', 'example.com');
		$this->set('ied_send_lock_requested', $lock_requested);
	}
	public function is_protected_identity() { return $this->po_protected; }
	public function security_level() { return $this->po_level; }
}

class ProtectOptinTest {

	public function run() {
		$this->assertShapeFollowsTheFlag();
		$this->assertSendLockCompletionCard();
		$this->assertSigningStartsBeforeStrictRecords();
		$this->assertProviderCapabilityIsMeasured();
		$this->assertLiftingDoesNotStrandDns();
		$this->assertCeremonyCanStillPrescribe();
		$this->assertOnDiskKeyRow();
		$this->assertDestroyRefusesUnknownDomain();
		$this->assertGuidedBoxHasNoProtectionStep();
		$this->assertNoReceiveModeGate();
		$this->assertHelperIsProvisioned();
		$this->assertVocabulary();
	}

	// ------------------------------------------------------------------
	// THE DEFECT
	// ------------------------------------------------------------------

	private function assertShapeFollowsTheFlag() {
		section('The protected shape follows the enforcement flag, not the level');

		$applies = new ReflectionMethod('InboundEmailSetupCheck', 'protectedShapeApplies');
		$check = new InboundEmailSetupCheck();

		check($applies->invoke($check, new PoFakeDomain(true, 'private', true)) === true,
			'a domain with send protection ON gets the protected shape');

		// The one that matters: asking for the sending lock is not enforcing it.
		// Prescribing the shape on the request would tell the operator to publish
		// records that reject their own mail.
		check($applies->invoke($check, new PoFakeDomain(false, 'private', true)) === false,
			'a domain that asked for the sending lock but is not signing gets the ordinary shape');

		check($applies->invoke($check, new PoFakeDomain(false, 'private')) === false,
			'a Private domain gets the ordinary shape');
		check($applies->invoke($check, new PoFakeDomain(false, 'standard')) === false,
			'a Standard domain gets the ordinary shape');
		check($applies->invoke($check, null) === false,
			'an unregistered domain gets the ordinary shape rather than an error');
		// GetByDomain() returns FALSE, not null, for a domain this box does not
		// host — so this is the value production actually passes on a miss. A
		// !== null guard here would call a method on a boolean and fatal.
		check($applies->invoke($check, false) === false,
			'a GetByDomain miss (false, not null) is handled without fataling');

		// Belt and braces against the exact edit that caused it: reintroducing
		// `|| send_lock_requested()` or a level test into the shape rule would pass
		// the checks above only if it also kept the flag — which is precisely what
		// the broken version did.
		//
		// Scoped to the shape rule, not the whole file: the level IS legitimately
		// consulted elsewhere, to decide whether to emit the send-protection row
		// at all. Which shape to prescribe and whether the sending lock is
		// finished are different questions.
		$src = (string)file_get_contents(PathHelper::getIncludePath(
			'plugins/mailbox/includes/InboundEmailSetupCheck.php'));
		$rule = substr($src, strpos($src, 'private function protectedShapeApplies'));
		$rule = substr($rule, 0, strpos($rule, "\n\t}"));
		check(strpos($rule, 'send_lock') === false && strpos($rule, 'security_level') === false,
			'the shape rule consults the enforcement flag and nothing else');
		check(preg_match('/is_protected_identity\(\)\s*\|\|\s*\$model->security_level\(\)/', $src) === 0,
			'the old level-or-flag disjunction is gone from the whole engine');
	}

	private function assertSendLockCompletionCard() {
		section('A requested sending lock is not finished until sending is locked');

		$m = new ReflectionMethod('InboundEmailSetupCheck', 'sendProtectionResult');

		// Four states, four fixes. Driven by stubbing the two facts the row reads,
		// so no DNS is touched: is it signing, and do the published records already
		// demand that signature.
		$row = function (bool $signing, bool $strict, bool $rejecting = false) use ($m) {
			$check = new class($strict) extends InboundEmailSetupCheck {
				private $strict;
				public function __construct($strict) { parent::__construct(); $this->strict = $strict; }
				public function strictRecordsPublished(InboundEmailDomain $model): bool { return $this->strict; }
			};
			$mm = new ReflectionMethod($check, 'sendProtectionResult');
			return $mm->invoke($check, 'example.com', new PoFakeDomain($signing, 'private', true), $rejecting);
		};

		$done = $row(true, true);
		check($done['status'] === InboundEmailSetupCheck::PASS,
			'signing with the strict records live is finished', $done['status']);

		$unfinished = $row(false, false);
		check($unfinished['status'] === InboundEmailSetupCheck::FAIL,
			'not signing is a REQUIRED failure — the requested lock is not finished');
		check($unfinished['severity'] === InboundEmailSetupCheck::REQUIRED,
			'so it turns the mailbox verdict to attention');

		$half = $row(true, false);
		check($half['status'] === InboundEmailSetupCheck::WARN,
			'signing without the strict records warns: forgeries are not rejected yet');

		// THE OUTAGE. Records demanding a signature nothing is producing — mail
		// accepted by the provider and silently discarded by recipients. This is
		// the state the whole change exists to catch, and it must not read as one
		// more amber row.
		$broken = $row(false, true, true);
		check($broken['status'] === InboundEmailSetupCheck::FAIL,
			'strict records without signing is a failure');
		check(stripos($broken['summary'], 'rejecting your own mail') !== false,
			'and says plainly that the domain is rejecting its own mail', $broken['summary']);
		check($broken['summary'] !== $unfinished['summary'],
			'the outage and the merely-unfinished state do not share wording');

		// POLARITY. Whether the published records already demand a signature is
		// what separates "unfinished" from "actively rejecting your own mail", and
		// getting it backwards reports every stranded domain as merely unfinished
		// — which is what a first cut of this did, on a real domain that was
		// dropping its own mail at the time.
		$spf = new ReflectionMethod('InboundEmailSetupCheck', 'spfAuthorizesNothing');
		$c = new InboundEmailSetupCheck();
		foreach (array('v=spf1 -all', 'V=SPF1 -ALL', 'v=spf1   -all  ') as $rec) {
			check($spf->invoke($c, $rec) === true, 'authorizes nothing: ' . trim($rec));
		}
		foreach (array('v=spf1 include:mailgun.org -all', 'v=spf1 ip4:1.2.3.4 -all',
			'v=spf1 ~all', 'v=spf1 a mx -all', '') as $rec) {
			check($spf->invoke($c, $rec) === false,
				'may authorize somebody, so never alarms: ' . ($rec ?: '(empty)'));
		}
		$engine = (string)file_get_contents(PathHelper::getIncludePath(
			'plugins/mailbox/includes/InboundEmailSetupCheck.php'));
		check(strpos($engine, '$spf_rejects = ($spf !== \'\' && $this->spfAuthorizesNothing($spf));') !== false,
			'the caller reads it un-negated');

		// The verdict consequence, asserted rather than assumed.
		require_once(PathHelper::getIncludePath('plugins/mailbox/includes/mailbox_setup_scope.php'));
		foreach (array($unfinished, $broken) as $r) {
			$verdict = mailbox_setup_verdict(array('receiving' => array($r), 'forwarding' => array()));
			check($verdict['status'] === 'attention',
				'an unfinished sending lock reads attention', $verdict['status']);
		}
	}

	private function assertSigningStartsBeforeStrictRecords() {
		section('No step of the ceremony causes silent rejection');

		// Gating activation on the finished shape forced the operator to publish
		// reject-anything-unsigned while nothing was signing — a guaranteed window
		// of mail accepted by the provider and discarded downstream. Signing now
		// starts first, needing only records that ask nothing of anyone.
		check(method_exists('InboundEmailSetupCheck', 'signingReadinessChecks'),
			'there is a readiness set distinct from the finished shape');

		$src = (string)file_get_contents(PathHelper::getIncludePath(
			'plugins/mailbox/includes/protect_identity.php'));
		$activate = substr($src, strpos($src, "\$action === 'protect_activate'"));
		$activate = substr($activate, 0, strpos($activate, 'protect_rotate'));

		$blockers_fn = substr($src, strpos($src, 'function mailbox_protect_signing_blockers'));
		$blockers_fn = substr($blockers_fn, 0, strpos($blockers_fn, "\n}"));
		check(strpos($activate, 'mailbox_protect_signing_blockers') !== false
				&& strpos($blockers_fn, 'signingReadinessChecks') !== false,
			'activation gates on signing readiness');
		check(strpos($activate, 'protectedDomainChecks') === false,
			'and no longer demands the strict records first');
		check(strpos($activate, 'VaultUnlock::isOpen') !== false,
			'the unlock gate is untouched — this still decides what the world accepts');

		// The readiness set must not contain the two records that do the rejecting.
		$readiness = substr($src, 0, 0);   // read from the engine, not this file
		$engine = (string)file_get_contents(PathHelper::getIncludePath(
			'plugins/mailbox/includes/InboundEmailSetupCheck.php'));
		$fn = substr($engine, strpos($engine, 'public function signingReadinessChecks'));
		$fn = substr($fn, 0, strpos($fn, "\n\t}"));
		check(strpos($fn, 'protectedSpfResult') === false && strpos($fn, 'protectedDmarcResult') === false,
			'readiness excludes the strict SPF and DMARC — those are the last step, not the first');
		check(strpos($fn, 'protectedDkimResult') !== false,
			'and includes the sealed key record, which asks nobody to reject anything');

		// THE PAGE HAS TO AGREE WITH THE BUTTON. Guarding activation correctly
		// while the ceremony still rendered the finished shape produced the worst
		// of both: a red card telling the operator to strip the provider from SPF
		// and publish `v=spf1 -all` — by hand or by one click of the publish box —
		// while the sealed key was signing nothing. The button would have passed;
		// following the page would have taken the domain's mail down.
		check(method_exists('InboundEmailSetupCheck', 'signingReadinessPlan'),
			'there is a publish plan matching the readiness set, not just checks');

		$plan_fn = substr($engine, strpos($engine, 'private function signingStageRecords'));
		$plan_fn = substr($plan_fn, 0, strpos($plan_fn, "\n\t}"));
		check(strpos($plan_fn, 'v=spf1 -all') === false,
			'the signing-stage records carry no reject-everything SPF');
		check(strpos($plan_fn, 'p=reject') === false,
			'and no rejecting DMARC — nothing here asks anyone to reject anything');
		check(strpos($plan_fn, '_domainkey') !== false,
			'they do carry the sealed key record, which is what starts signing');
		check(substr_count($plan_fn, 'forwarding_subdomain') === 1,
			'and the forwarding subdomain, so bounces have somewhere to land');

		// The finished shape still has to contain everything the ceremony
		// published, or the next reconcile would revert step one's records.
		$engine_plan = substr($engine, strpos($engine, 'public function dnsPlan'));
		$engine_plan = substr($engine_plan, 0, strpos($engine_plan, "\n\t}"));
		check(strpos($engine_plan, 'signingStageRecords') !== false,
			'the finished shape is built from the same records, so the two cannot drift');
		check(strpos($engine_plan, 'strictStageRecords') !== false
				&& strpos($engine, "'v=spf1 -all'") !== false && strpos($engine, 'dmarcPlanValue($domain, true)') !== false
				&& strpos(InboundEmailSetupCheck::foldDmarc('example.test', true, ''), 'p=reject') !== false,
			'and it is still the shape that carries the rejection instruction');

		// The ceremony wiring itself.
		$setup_logic = (string)file_get_contents(PathHelper::getIncludePath(
			'plugins/mailbox/logic/admin_mailbox_setup_logic.php'));
		check(strpos($setup_logic, '$protect_preflight = $checker->signingReadinessChecks(') !== false,
			'the ceremony shows the checks the button actually gates on');
		check(strpos($setup_logic, 'protectedDomainChecks($focus_domain_model)') === false,
			'and no longer shows the finished shape as though it blocked the press');
		check(strpos($setup_logic, '$checker->signingReadinessPlan($focus_domain)') !== false,
			'the ceremony publish box offers the signing-stage records');
		check(strpos($setup_logic, 'dnsPlan($focus_domain, true)') === false,
			'and never offers Apply on the strict shape before the key is signing');

		// APPLY RESOLVES THE PLAN AGAIN rather than trusting the POST, so the
		// handler and the box have to agree. A box showing three harmless records
		// over a handler that wrote the rejection instruction would be a one-click
		// outage with nothing on screen naming it.
		$resolver = substr($setup_logic, strpos($setup_logic, 'function _setup_dns_plan_for_domain'));
		$resolver = substr($resolver, 0, strpos($resolver, "\n}"));
		check(strpos($resolver, 'signingReadinessPlan($name)') !== false,
			'the ceremony Apply handler resolves the same signing-stage plan the box showed');
		check(strpos($resolver, 'dnsPlan($name, $protected)') === false
				&& strpos($resolver, 'dnsPlan($name, true)') === false,
			'and can no longer resolve the strict shape for a domain that is not signing');

		// The handler knows which box was pressed from the box's own post URL,
		// not from the page's focus: keyed on protect_setup plus a focused domain,
		// a mailbox-focused page published the ordinary plan instead.
		check(strpos($setup_logic, "array('dns_plan' => 'signing')") !== false,
			'the Step 1 box posts dns_plan=signing');
		check(strpos($setup_logic, "(\$posted['dns_plan'] ?? '') === 'signing'") !== false,
			'and the Apply handler picks the signing plan from it');

		// Every domain-level task links here by domain_id, mailboxes or not.
		check(strpos($setup_logic, "if (\$machine_setup && \$selected_domain_id > 0)") === false,
			'a domain_id focus is kept for any registered domain, not only the machine sender');

		// The heading has to say which step it is, or two publish boxes across
		// the ceremony read as the same offer repeated.
		$view = (string)file_get_contents(PathHelper::getIncludePath(
			'plugins/mailbox/admin/admin_mailbox_setup.php'));
		check(strpos($view, 'Or publish group 1 through your DNS host') !== false,
			'the ceremony publish box says which group of records it is for');

		// NOTHING TO CONFIGURE MEANS NO CONFIGURE BOX. The publish box does not
		// read live DNS until its button is pressed, so on a domain whose records
		// are already live it renders a promise above an empty space and the only
		// way to learn there is nothing to do is to press it. The readiness rows
		// beside it already answer that, so they decide whether it renders.
		check(strpos($setup_logic, '$protect_signing_ready = _setup_rows_all_pass($protect_preflight)') !== false,
			'the ceremony asks whether step one has any work left');
		check(strpos($setup_logic, "if (!\$protect_signing_ready && \$protect_press_box === null) {\n\t\t\t\$protect_dns_box = DnsPublishBox::build(") !== false,
			'and builds the publish box only when it does (and the one press is not offered)');
		check(strpos($view, 'data-protect-required-ready><strong>Confirmed') !== false,
			'a group with nothing left to do says so rather than rendering an empty gap');

		// UNKNOWN is not PASS: a row whose lookup failed is an open question, and
		// counting it as settled would hide the control that could close it.
		$all_pass = substr($setup_logic, strpos($setup_logic, 'function _setup_rows_all_pass'));
		$all_pass = substr($all_pass, 0, strpos($all_pass, "\n}"));
		check(strpos($all_pass, 'InboundEmailSetupCheck::PASS') !== false
				&& strpos($all_pass, '!==') !== false,
			'readiness is measured against PASS itself, so UNKNOWN keeps the box on screen');
	}

	private function assertProviderCapabilityIsMeasured() {
		section('No relay provider authorized means no provider CAN send, not no include');

		// THE HOLE THIS CLOSES. A protected domain publishes `v=spf1 -all`, so SPF
		// authorizes nobody and fails for everybody — and DMARC passes on DKIM
		// alignment alone. Inspecting only the SPF include therefore measured the
		// harmless half: an operator who removed the include got a green row while
		// the provider's DKIM key stayed published and its API key kept sending
		// mail that aligned strictly and passed DMARC. The row asserted the exact
		// capability it had stopped looking for.
		$m = new ReflectionMethod('InboundEmailSetupCheck', 'providerVerificationResult');
		check($m->getNumberOfParameters() === 4,
			'the check is given the domain model, so it knows which key is legitimately ours',
			'got ' . $m->getNumberOfParameters() . ' parameters');

		check(method_exists('InboundEmailSetupCheck', 'foreignDkimSigner'),
			'a published key that is not ours is something the engine can find');

		$engine = (string)file_get_contents(PathHelper::getIncludePath(
			'plugins/mailbox/includes/InboundEmailSetupCheck.php'));
		$fn = substr($engine, strpos($engine, 'private function findForeignDkimSigner'));
		$fn = substr($fn, 0, strpos($fn, "\n\t}"));

		check(strpos($fn, 'ied_dkim_selector') !== false
				&& strpos($fn, 'ied_dkim_pending_selector') !== false,
			'the sealed key and its staged rotation are excluded — those belong there');
		check(strpos($fn, 'providerDkimStatus') !== false,
			'the configured provider is asked which records it issues, rather than guessed at');

		// The probe is sixteen selectors of two lookups each, and both the check row
		// and the DNS plan ask for it on one page render.
		$memo = substr($engine, strpos($engine, 'private function foreignDkimSigner'));
		$memo = substr($memo, 0, strpos($memo, "\n\t}"));
		check(strpos($memo, 'foreign_dkim_cache') !== false,
			'the probe is memoized, so asking twice on one page costs one lookup set');

		// A revoked key (empty p=) is not a capability, and neither is a name that
		// does not answer. Both would be false alarms on a domain that is fine.
		$res = substr($engine, strpos($engine, 'private function dkimSelectorType'));
		$res = substr($res, 0, strpos($res, "\n\t}"));
		check(strpos($res, 'p\s*=\s*[A-Za-z0-9+\/]') !== false,
			'a key is identified by a non-empty public key, so a revoked one reads as gone');
		check(strpos($res, 'getCname') !== false,
			'a delegated selector counts too — handing the key out is still handing out the capability');
		check(strpos($res, 'if (!$txtOk) {') !== false && strpos($res, "return '';") !== false,
			'a failed lookup is not evidence of a key');
		// WHICH record type answers is part of the answer, because the plan has to
		// name it to remove it. Asking for both a TXT and a CNAME removal at one
		// name would leave a permanently-satisfied row on the page.
		check(strpos($res, "return 'CNAME';") !== false && strpos($res, "return 'TXT';") !== false,
			'and the type that answers is reported, not just that something did');

		// The fix has to name the record to delete. "De-verify at your provider"
		// is not something an operator can check they have done.
		$check_fn = substr($engine, strpos($engine, 'private function providerVerificationResult'));
		$check_fn = substr($check_fn, 0, strpos($check_fn, "\n\t}"));
		check(strpos($check_fn, "'dns_record' => array('type' => \$signer['type']") !== false,
			'the fix names the exact record to delete, at the type it is published as');
		check(strpos($check_fn, 'foreignDkimSigner') !== false
				&& strpos($check_fn, 'foreignDkimSigner') < strpos($check_fn, 'provider_hosts'),
			'and the DKIM half is reported first, being the half that still passes DMARC');

		// The PASS wording must claim what was actually established.
		check(strpos($check_fn, 'no signing key ') !== false,
			'a passing row says no key but yours is published, not merely that SPF is clean');

		// THE PAGE HAS TO BE ABLE TO FINISH THE JOB IT NAMES. The publish box could
		// only add and change, so a Cloudflare run wrote every record it was asked
		// for, reported nothing left to change, and left the foreign key published
		// under a red card saying it had to go. The plan carries the removal now, so
		// the same button that closes the domain closes all of it.
		$engine_plan = substr($engine, strpos($engine, 'public function dnsPlan'));
		$engine_plan = substr($engine_plan, 0, strpos($engine_plan, "\n\t}"));
		check(strpos($engine_plan, 'planRemove(') !== false
				&& strpos($engine_plan, 'foreignDkimSigner') !== false,
			'the protected plan requires the foreign signing key to be absent');

		$plan_fn = substr($engine, strpos($engine, 'private function signingStageRecords'));
		$plan_fn = substr($plan_fn, 0, strpos($plan_fn, "\n\t}"));
		check(strpos($plan_fn, 'planRemove') === false,
			'and step one of the ceremony deletes nothing — starting to sign asks nothing of anyone');

		// A removal aimed outside the domain's own zone would ask a credential to
		// delete somebody else's record.
		$remove_fn = substr($engine, strpos($engine, 'private function planRemove'));
		$remove_fn = substr($remove_fn, 0, strpos($remove_fn, "\n\t}"));
		check(strpos($remove_fn, 'inZone') !== false,
			'a removal outside the domain zone is refused, not trimmed');

		// The ambient shape has no removals, and the stranded-DNS message lists what
		// to publish — a removal in that list would be an instruction to delete the
		// records it is asking for.
		$protect = (string)file_get_contents(PathHelper::getIncludePath(
			'plugins/mailbox/includes/protect_identity.php'));
		check(strpos($protect, 'if ($rec->absent) { continue; }') !== false,
			'the records-to-publish list never quotes a removal as something to set');
	}

	private function assertLiftingDoesNotStrandDns() {
		section('Lifting protection does not strand the DNS');

		$src = (string)file_get_contents(PathHelper::getIncludePath(
			'plugins/mailbox/includes/protect_identity.php'));
		$disable = substr($src, strpos($src, "\$action === 'protect_disable'"));

		check(function_exists('mailbox_protect_restore_ambient_dns'),
			'lifting computes what the DNS must become');
		check(strpos($disable, 'mailbox_protect_restore_ambient_dns') !== false,
			'and the disable path calls it');
		check(strpos($disable, "'dns_show' => '1'") !== false,
			'landing the operator on the records that would otherwise reject their mail');

		// The confirm has to state the consequence, not just ask.
		$view = (string)file_get_contents(PathHelper::getIncludePath(
			'plugins/mailbox/admin/admin_mailbox_setup.php'));
		$confirm = substr($view, strpos($view, "'action' => 'protect_disable'"));
		$confirm = substr($confirm, 0, 1400);
		check(stripos($confirm, 'anyone who breaks into it') !== false,
			'the confirm names who else gains the ability to send');
		check(stripos($confirm, 'send nothing') !== false || stripos($confirm, 'have to come down') !== false,
			'and warns that the records must come down too');
		check(stripos($confirm, 'arriving mail stays sealed') !== false,
			'and says what is NOT affected, so nobody is scared off a change they are entitled to make');
	}

	private function assertCeremonyCanStillPrescribe() {
		section('The ceremony can still ask for the shape');

		// Publishing has to happen BEFORE activation — publish, verify, activate —
		// so the ceremony needs a way to ask for a shape the flag does not yet
		// justify. That is the only caller allowed to.
		$plan = new ReflectionMethod('InboundEmailSetupCheck', 'dnsPlan');
		$params = $plan->getParameters();
		// Third parameter: the machine sender ceremony's stage flag
		// (specs/mailbox_machine_sender_card.md) — same explicit-opt-in shape.
		check(count($params) === 3, 'dnsPlan takes the domain plus two explicit opt-ins',
			'got ' . count($params) . ' parameters');
		check($params[1]->getName() === 'force_protected',
			'the second parameter names what it does');
		check($params[1]->isDefaultValueAvailable() && $params[1]->getDefaultValue() === false,
			'and it defaults to OFF, so every existing caller keeps the ordinary shape');
		check($params[2]->getName() === 'machine_stage'
				&& $params[2]->isDefaultValueAvailable() && $params[2]->getDefaultValue() === false,
			'the machine-stage flag also defaults OFF, so an untouched domain pays no provider call');

		// protectedDomainChecks() is the pre-flight the ceremony verifies against.
		// It must not consult the flag either, or it could never run before it.
		check(method_exists('InboundEmailSetupCheck', 'protectedDomainChecks'),
			'the pre-flight verification is still reachable independently of the flag');
	}

	// ------------------------------------------------------------------
	// The old on-disk key
	// ------------------------------------------------------------------

	private function assertOnDiskKeyRow() {
		section('The old on-disk signing key has a state');

		check(InboundEmailSetupCheck::localSigningKeyPath('Example.COM')
				=== MailboxDkimSigner::LOCAL_KEY_ROOT . '/example.com/mail.txt',
			'the key path is derived from the domain, lowercased');
		check(MailboxDkimSigner::LOCAL_KEY_ROOT === '/etc/rspamd/dkim'
				&& MailboxDkimSigner::localKeyFile('Example.COM', 'mail.private') === '/etc/rspamd/dkim/example.com/mail.private',
			'the private key sits beside it, in the directory rspamd signs from');
		// One directory, named in three places that cannot include each other:
		// the app, the shell that writes keys, and the installed root helper.
		$prov = PathHelper::getIncludePath('plugins/mailbox/provisioning/');
		check(strpos((string)file_get_contents($prov . 'rspamd_stateless.sh'),
				'RSPAMD_DKIM_DIR="${RSPAMD_DKIM_DIR:-' . MailboxDkimSigner::LOCAL_KEY_ROOT . '}"') !== false,
			'the provisioning scripts write keys to the directory the app reads');
		check(strpos((string)file_get_contents($prov . 'provision_relay_main.sh'),
				'KEY_ROOT="' . MailboxDkimSigner::LOCAL_KEY_ROOT . '"') !== false,
			'the removal helper deletes from that same directory');
		check(InboundEmailSetupCheck::localSigningKeyHelper() === '/usr/local/sbin/joinery-dkim-remove',
			'the removal helper has one fixed, allowlisted path');
		// Each installed helper carries the version of the script that wrote
		// it, on its second line, where a host report reads it (mail_helpers).
		$relay_src = (string)file_get_contents($prov . 'provision_relay_main.sh');
		preg_match('/^# Version: ([0-9]+\.[0-9]+) - /m', $relay_src, $relay_v);
		preg_match_all("/<<'[A-Z]+HELPER'\n#!\/bin\/bash\n# Version: ([0-9]+\.[0-9]+)\n/", $relay_src, $helper_v);
		check(isset($relay_v[1]) && $helper_v[1] === array($relay_v[1], $relay_v[1], $relay_v[1]),
			'the three helpers carry the version of the script that writes them: raise them together',
			($relay_v[1] ?? '?') . ' vs ' . implode(',', $helper_v[1]));

		$src = (string)file_get_contents(PathHelper::getIncludePath(
			'plugins/mailbox/includes/InboundEmailSetupCheck.php'));

		// Emitted inside the protected branch only. Before send protection is on,
		// this key is what signs the domain's mail — reporting it as a problem
		// then would be advising the operator to break their own sending.
		check(strpos($src, '$out[] = $this->localSigningKeyResult($domain);') !== false,
			'the row is emitted from the protected branch of checkDomain');
		check(strpos($src, 'domain.local_signing_key') !== false,
			'the row has a stable id so it can be found and acted on');

		// It is a warning, not a failure: mail is correct either way. The risk is a
		// second usable signing path, not a broken one.
		check(preg_match('/localSigningKeyResult.*?self::RECOMMENDED, self::WARN/s', $src) === 1,
			'a surviving key is RECOMMENDED/WARN, not a REQUIRED failure');
	}

	private function assertDestroyRefusesUnknownDomain() {
		section('Destroying a key refuses what it cannot verify');

		$result = mailbox_destroy_local_signing_key('not-a-domain-on-this-box.invalid');
		check($result['ok'] === false, 'an unregistered domain is refused');
		check(stripos($result['message'], 'no such domain') !== false,
			'and the refusal says why', $result['message']);

		$result = mailbox_destroy_local_signing_key('');
		check($result['ok'] === false, 'an empty domain is refused');

		// NEVER AUTOMATIC. This deletes key material and cannot be undone from a
		// browser, so nothing may call it except the operator's own press.
		$callers = array();
		foreach (array('plugins/mailbox/includes', 'plugins/mailbox/logic', 'plugins/mailbox/admin',
			'plugins/mailbox/tasks') as $dir) {
			$path = PathHelper::getIncludePath($dir);
			if (!is_dir($path)) { continue; }
			foreach (glob($path . '/*.php') ?: array() as $file) {
				$body = (string)file_get_contents($file);
				if (strpos($body, 'mailbox_destroy_local_signing_key(') !== false
						&& basename($file) !== 'protect_identity.php') {
					$callers[] = basename($file);
				}
			}
		}
		check($callers === array('setup_fix_actions.php'),
			'the only caller is the one-click fix a human presses',
			'callers: ' . implode(', ', $callers));

		// And that caller gates it on the two facts that make it safe.
		$fixes = (string)file_get_contents(PathHelper::getIncludePath(
			'plugins/mailbox/includes/setup_fix_actions.php'));
		check(strpos($fixes, '!$model->is_protected_identity()') !== false,
			'the action refuses while send protection is off');
		check(strpos($fixes, 'protectedDomainChecks($model)') !== false,
			'the action refuses until the protected DNS shape verifies');
		// Both pages merge the query string into their input: a link carrying
		// action=destroy_local_key must reach no action handler. Each hands the
		// fix only the POST.
		foreach (array('setup', 'server') as $tab) {
			$logic = (string)file_get_contents(PathHelper::getIncludePath(
				'plugins/mailbox/logic/admin_mailbox_' . $tab . '_logic.php'));
			check(strpos($logic, '$posted = LibraryFunctions::isFormSubmission() ? $input : array();') !== false
					&& strpos($logic, 'mailbox_setup_fix_action($posted,') !== false
					&& strpos($logic, "\$input['action']") === false,
				'every ' . ucfirst($tab) . ' tab action runs only on a POST');
		}
	}

	// ------------------------------------------------------------------
	// The surfaces
	// ------------------------------------------------------------------

	private function assertGuidedBoxHasNoProtectionStep() {
		section('The guided box carries the finishing step, and only that');

		$view = (string)file_get_contents(PathHelper::getIncludePath(
			'plugins/mailbox/admin/admin_mailbox_setup.php'));

		// SCOPED BY STRUCTURE, NOT BY POSITION IN THE FILE. An earlier version of
		// this split the source at a section heading and asserted the ceremony
		// markup fell below it — which broke the moment the panel was made to
		// render at the top of the page while it is open, even though the rule it
		// was protecting had not changed at all.
		$guided = substr($view, strpos($view, '$steps = array();'));
		$guided = substr($guided, 0, strpos($guided, 'if (!empty($steps))'));
		check($guided !== '' && $guided !== false, 'the guided box steps were located');

		check(strpos($guided, 'protect_activate') === false,
			'no turn-it-on button among the guided steps — the ceremony is its own panel');
		check(strpos($guided, 'protect_generate') === false,
			'no owner question among the guided steps');
		check(strpos($guided, 'prefill_domain') === false,
			'no Standard-subdomain offer among the guided steps');

		// A requested sending lock is a promise the member asked for, and the
		// guided box says it is unfinished — with a link, not a control. Gated on
		// mail arriving where it should first (the relay, when relay sealing is on).
		check(strpos($guided, 'Finish Only send while I') !== false,
			'the guided box names the requested sending lock as unfinished while sending is unlocked');
		check(strpos($guided, '$setup_url') !== false,
			'and links to the ceremony rather than reimplementing it');
		check(preg_match('/\$send_requested\s*&&\s*!\$is_protected\s*&&\s*\(!\$relay_addon_on \|\| \$active_relay !== null\)\s*&&\s*_setup_domain_mx_is_cut_over/', $guided) === 1,
			'rendering only when asked for and unprotected, with the relay live if relay sealing is on, and the MX cut over');
		check(strpos($view, 'function _setup_domain_mx_is_cut_over') !== false,
			'the cutover test reads the domain.mx row the page already computed');

		// The whole ceremony lives in one closure, defined once.
		$panel = substr($view, strpos($view, '$render_sending_identity = function ()'));
		$panel = substr($panel, 0, strpos($panel, "\n};"));
		foreach (array('protect_activate', 'protect_rotate', 'protect_disable') as $act) {
			check(strpos($panel, $act) !== false, $act . ' lives in the sending-identity panel');
		}

		// WHO OWNS THE KEY IS ASKED WHERE THE TASK IS. The Sending identity panel
		// asks it by name, beside the steps it unblocks; the domain editor only
		// states the answer and links there. Asking in one place and finishing in
		// another sent people back and forth between the two pages. It was also
		// once the one control that never asked: the old Start-over button posted
		// no owner, so it silently resealed the domain to whoever pressed it.
		check(strpos($panel, '$render_owner_form(') !== false,
			'the owner question lives in the sending-identity panel');
		$owner_form = substr($view, strpos($view, '$render_owner_form = function'));
		$owner_form = substr($owner_form, 0, strpos($owner_form, "\n};"));
		check(strpos($owner_form, "'value' => 'protect_generate'") !== false
			&& strpos($owner_form, "'owner_user_id'") !== false,
			'and it always asks who, rather than defaulting to the person clicking');
		check(strpos($owner_form, "hiddeninput('protect_setup'") !== false,
			'making the key lands on the next step, opened');
		// The comment where it used to be still names it, deliberately — a future
		// reader should find out why it went rather than reinvent it. So assert on
		// the control, not the words.
		check(strpos($view, "action_button('Start over") === false,
			'and the button that reassigned the owner without asking is gone');
		$domains = (string)file_get_contents(PathHelper::getIncludePath(
			'plugins/mailbox/admin/admin_mailbox_domains.php'));
		check(strpos($domains, 'protect_generate') === false,
			'the domain editor hosts no key-ownership control: one place for the task');
		check(strpos($domains, 'The signing key belongs to') !== false,
			'the owner is stated there — it was written by the raise and shown on no screen');
		$model_src = (string)file_get_contents(PathHelper::getIncludePath(
			'plugins/mailbox/data/inbound_email_domains_class.php'));
		check(strpos($domains, 'send_protection_setup_url()') !== false
				&& strpos($model_src, "'#sending-identity'") !== false,
			'and an unanswered owner links straight to the question (send_protection_setup_url)');
		$dlogic = (string)file_get_contents(PathHelper::getIncludePath(
			'plugins/mailbox/logic/admin_mailbox_domains_logic.php'));
		check(strpos($dlogic, "=== 'protect_generate'") === false,
			'nor does its logic route the action');
		check(strpos($panel, 'Your vault is locked') !== false,
			'the unlock gate is rendered before the press, not discovered by pressing');
		check(substr_count($view, '$render_sending_identity = function ()') === 1,
			'the panel is written once, not duplicated per position');

		// WHATEVER IS BEING WORKED ON GOES TO THE TOP. The panel renders in one of
		// two places and never both: at the top while the ceremony is open or the
		// key's owner is still to be chosen, at the foot of the domain's setup
		// otherwise. A reload that dumps the operator at the top of a long
		// page, with the thing they just pressed still buried, is the jank this
		// exists to remove.
		check(substr_count($view, '$render_sending_identity();') === 2,
			'the panel is called from exactly two places');
		// The machine sender steps, while open, take the top instead.
		check(strpos($view, "\$si_at_top   = !\$machine_open\n\t&& (\$setup_open || \$owner_needed || (!empty(\$protect['is_protected']) && !empty(\$protect_record_list)));") !== false,
			'the top is for the open ceremony, the unanswered owner, and group 2 still to publish after the flag, unless the machine sender steps are open');
		check(strpos($view, "if (\$si_at_top) {\n\techo '<div id=\"sending-identity\">';\n\t\$render_sending_identity();") !== false,
			'rendered at the top of the page while it is the task');
		check(strpos($view, "if (!\$si_at_top) {\n\techo '<div id=\"sending-identity\">';\n\t\$render_sending_identity();") !== false,
			'and at the foot of the domain\'s setup when it is not');

		// ONE PUBLISH BOX AT A TIME. The ceremony renders its own, for the
		// signing-stage records; the page's own renders the shape for whatever
		// state the domain is actually in. Both on screen meant two panels with
		// the same heading showing contradictory records — the failure the
		// provider-supplied table was removed for, reintroduced by another route.
		check(substr_count($view, 'if (!$setup_open && ') >= 2,
			'the page suppresses its own publish box while the ceremony is open');
		check(strpos($view, "'Or publish group 1 through your DNS host'") !== false,
			'and the ceremony box names its step rather than repeating a generic heading');
		$box = (string)file_get_contents(PathHelper::getIncludePath('includes/dns/dns_publish_box.php'));
		check(strpos($box, 'string $title = \'\'') !== false,
			'the renderer takes a heading override so two boxes can never read alike');

		// Server-wide work is the Server tab: nothing on Setup hides behind a
		// disclosure that has to be opened first.
		check(strpos($view, "'protect_setup=1';") !== false
			&& strpos($view, 'advanced=1') === false,
			'opening the ceremony is a link of its own, and Setup has no Advanced disclosure');
	}

	private function assertNoReceiveModeGate() {
		section('The receive-mode choice does not gate the mailbox pages');

		foreach (array('alias', 'reader', 'accounts', 'domains', 'setup') as $page) {
			$src = (string)file_get_contents(PathHelper::getIncludePath(
				'plugins/mailbox/admin/admin_mailbox_' . $page . '.php'));
			check(strpos($src, "mailbox_receive_mode() === ''") === false,
				'admin_mailbox_' . $page . ' renders without demanding the receive mode first');
		}

		// The resolver itself is unchanged — three honest states, and '' means
		// undecided rather than broken.
		require_once(PathHelper::getIncludePath('plugins/mailbox/includes/receive_mode.php'));
		check(mailbox_receive_mode_resolve(false, '', false) === '',
			'an untouched deployment is still reported as undecided');
		check(mailbox_receive_mode_resolve(false, 'relay', false) === 'relay',
			'a stored choice still wins');
	}

	private function assertHelperIsProvisioned() {
		section('The removal helper is installed and allowlisted');

		$sh = (string)file_get_contents(PathHelper::getIncludePath(
			'plugins/mailbox/provisioning/provision_relay_main.sh'));
		check(strpos($sh, 'DKIM_REMOVE_HELPER="/usr/local/sbin/joinery-dkim-remove"') !== false,
			'provision_relay_main.sh installs the helper');
		check(strpos($sh, 'NOPASSWD') === false && isset(RootRequest::HELPERS['joinery-dkim-remove'])
				&& RootRequest::HELPERS['joinery-dkim-remove'] === '-',
			'writes no sudo rule for it: the site asks root for it by name, with one word, a domain');
		check(strpos($sh, 'DKIM_REMOVED') !== false,
			'the helper emits a success marker the caller can demand');
		check(strpos($sh, 'refusing malformed domain') !== false,
			'the helper validates its own argument rather than trusting the caller');
	}

	private function assertVocabulary() {
		section('One word, one meaning');

		// "Relay" meant two unrelated things one row apart: the ingest VPS and the
		// outbound provider credential. The latter is the sending route and has
		// nothing to do with a relay.
		$src = (string)file_get_contents(PathHelper::getIncludePath(
			'plugins/mailbox/includes/InboundEmailSetupCheck.php'));
		check(strpos($src, 'Outbound forwarding relay') === false,
			'the outbound provider check is no longer called a relay');
		check(preg_match('/\'plugin\.relay\'.*?\'Sending route\'/s', $src) === 1,
			'it is called the sending route');

		// "Protection" meant both arrival sealing and the sending identity. A
		// Private domain already has the first, so the bare word read as an
		// instruction to redo what was done.
		foreach (array('plugins/mailbox/includes/protect_identity.php',
			'plugins/mailbox/admin/admin_mailbox_domains.php') as $file) {
			$body = (string)file_get_contents(PathHelper::getIncludePath($file));
			check(preg_match('/(?<!Send )(?<!send )[Pp]rotection is (on|off|already on|not on)/', $body) === 0,
				basename($file) . ' always says WHICH protection');
		}

		// "Smarthost" is Postfix's word for the plumbing, and the relay no longer
		// has one (specs/relay_without_a_shell.md Q1: the relay is inbound only).
		// No reader-facing string may say it, and no setting may carry it. The
		// options, helptexts and check descriptions live in plugin.json, which is
		// the file most likely to reintroduce it.
		$manifest = (string)file_get_contents(PathHelper::getIncludePath('plugins/mailbox/plugin.json'));
		$decoded = json_decode($manifest, true);
		check(is_array($decoded), 'plugin.json parses');

		$reader_text = array();
		foreach (($decoded['contracts']['provisioner'] ?? array()) as $prov) {
			$reader_text[] = (string)($prov['label'] ?? '');
			$reader_text[] = (string)($prov['details'] ?? '');
		}
		foreach (($decoded['settings'] ?? array()) as $setting) {
			$reader_text[] = (string)($setting['label'] ?? '');
			$reader_text[] = (string)($setting['helptext'] ?? '');
			foreach ((array)($setting['options'] ?? array()) as $opt) {
				$reader_text[] = (string)$opt;
			}
		}
		$leaks = array_values(array_filter($reader_text, function ($t) {
			return stripos($t, 'smarthost') !== false;
		}));
		check($leaks === array(),
			'no reader-facing string in plugin.json says smarthost',
			implode(' | ', $leaks));

		// The outbound-mode setting itself is gone with the smarthost.
		$mode = null;
		foreach (($decoded['settings'] ?? array()) as $setting) {
			if (($setting['name'] ?? '') === 'mailbox_relay_outbound_mode') { $mode = $setting; }
		}
		check($mode === null, 'there is no outbound-mode setting: sent mail leaves through the provider, never the relay');
	}
}

(new ProtectOptinTest())->run();
section('An unfinished checklist holds back Save, not its own fixes');
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/protection_ceremony.php'));
$editor_js = (string)file_get_contents(PathHelper::getIncludePath('plugins/mailbox/assets/admin_domains.js'));
check(strpos($editor_js, "find.call(form.elements, function (el) { return el.type === 'submit'; })") !== false
	&& preg_match('/form\\.querySelector\\([^)]*submit/', $editor_js) === 0,
	'Save is read from form.elements, which leaves out buttons that belong to another form');
check(strpos(mailbox_protection_fix_button('Fix', '/x', array('a' => 1), 'btn-primary'), 'form="' . MAILBOX_PROTECTION_FIX_FORM . '"') !== false,
	'and a fix button belongs to the fix form');

harness_finish();
?>
