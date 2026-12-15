<?php
/**
 * CoreValidations — the core settings checks: Composer (General Settings) and
 * outgoing mail (Email Settings). See SiteValidations for the row and the
 * gate; CHECKS is literal strings only (site_validations_gate).
 *
 * Reads only. email.provider_api asks each chosen service its own read call
 * (validateApiConnection), and email.domain_auth looks up the From domain's
 * SPF, DKIM and DMARC records, asking the service its DKIM key names.
 *
 * @version 1.1 - email.domain_auth grades each record as Email Settings colours it, DMARC alignment included (R24)
 * @version 1.0 (specs/site_validations_report.md WP1)
 */
class CoreValidations {

	const CHECKS = array(
		'composer.autoload' => array(
			'reasons' => array('path_problem', 'autoload_missing'),
			'detail'  => array(),
		),
		'email.primary' => array(
			'reasons' => array('not_configured', 'invalid'),
			'detail'  => array(),
		),
		'email.fallback' => array(
			'reasons' => array('not_configured', 'invalid'),
			'detail'  => array(),
		),
		'email.provider_api' => array(
			'reasons' => array('not_configured', 'key_refused', 'unreachable', 'failed'),
			'detail'  => array('primary', 'fallback'),
		),
		'email.domain_auth' => array(
			'reasons' => array('not_configured', 'records_weak', 'records_failing'),
			'detail'  => array('spf', 'dkim', 'dmarc', 'alignment'),
		),
	);

	/**
	 * validateApiConnection() labels that mean the service refused the
	 * credential, and those that mean it could not be reached. Any other
	 * failure is 'failed': never key_refused for a network fault.
	 */
	const REFUSED_LABELS = array('API Key Rejected', 'Credentials Rejected', 'Access Denied');
	const UNREACHABLE_LABELS = array('API Connection Failed', 'Endpoint Unreachable');

	public static function run_check(string $id): array {
		switch ($id) {
			case 'composer.autoload':  return self::composer_autoload();
			case 'email.primary':      return self::email_service('email.primary', 'email_service', true);
			case 'email.fallback':     return self::email_service('email.fallback', 'email_fallback_service', false);
			case 'email.provider_api': return self::email_provider_api();
			case 'email.domain_auth':  return self::email_domain_auth();
		}
		throw new Exception('CoreValidations has no check ' . $id);
	}

	private static function composer_autoload(): array {
		$id = 'composer.autoload';
		$problem = PathHelper::composerSettingProblem();
		if ($problem !== null) {
			return SiteValidations::row($id, 'fail', 'path_problem', $problem);
		}
		$autoload = PathHelper::getComposerAutoloadPath();
		if (!file_exists($autoload)) {
			return SiteValidations::row($id, 'fail', 'autoload_missing', 'Could not find ' . $autoload . '.');
		}
		return SiteValidations::row($id, 'pass', 'ok', 'Valid Composer installation.');
	}

	/** The service a setting names, or '' for none. */
	private static function service(string $setting): string {
		$service = (string)Globalvars::get_instance()->get_setting($setting);
		return $service === 'none' ? '' : $service;
	}

	private static function email_service(string $id, string $setting, bool $primary): array {
		$service = self::service($setting);
		if ($service === '') {
			return $primary
				? SiteValidations::row($id, 'fail', 'not_configured', 'No sending service is chosen: the site sends no mail.')
				: SiteValidations::row($id, 'skip', 'not_configured', 'No fallback service is chosen.');
		}
		$labels = EmailSender::getAvailableServices();
		$label = (string)($labels[$service] ?? $service);
		$validation = EmailSender::validateService($service);
		if (!empty($validation['valid'])) {
			return SiteValidations::row($id, 'pass', 'ok', $label . ' is configured.');
		}
		return SiteValidations::row($id, $primary ? 'fail' : 'warn', 'invalid',
			$label . ': ' . implode(', ', (array)($validation['errors'] ?? array())));
	}

	private static function email_provider_api(): array {
		$id = 'email.provider_api';
		$providers = EmailSender::getDiscoveredProviders();
		$asked = array();
		$status = 'pass';
		$reason = 'ok';
		$detail = array();
		$messages = array();
		foreach (array('primary' => 'email_service', 'fallback' => 'email_fallback_service') as $role => $setting) {
			$service = self::service($setting);
			$class = $providers[$service] ?? null;
			if ($service === '' || !$class || !method_exists($class, 'validateApiConnection') || isset($asked[$service])) {
				continue;
			}
			if (empty($class::validateConfiguration()['valid'])) {
				continue;
			}
			$asked[$service] = true;
			$result = $class::validateApiConnection();
			$said = $class::getLabel() . ': ' . (string)($result['label'] ?? '');
			if (!empty($result['success'])) {
				$messages[] = $said . '.';
				continue;
			}
			$label = (string)($result['label'] ?? '');
			$this_reason = in_array($label, self::REFUSED_LABELS, true) ? 'key_refused'
				: (in_array($label, self::UNREACHABLE_LABELS, true) ? 'unreachable' : 'failed');
			// The primary failing matters more than the fallback.
			$this_status = $role === 'primary' ? 'fail' : 'warn';
			if ($status !== SiteValidations::worse($status, $this_status) || $reason === 'ok') {
				$reason = $this_reason;
			}
			$status = SiteValidations::worse($status, $this_status);
			$detail[] = $role;
			$messages[] = $said . (!empty($result['error']) ? ' (' . $result['error'] . ')' : '') . '.';
		}
		if (!$asked) {
			return SiteValidations::row($id, 'skip', 'not_configured', 'No chosen service with saved credentials has an API to ask.');
		}
		return SiteValidations::row($id, $status, $reason, implode(' ', $messages), $detail);
	}

	private static function email_domain_auth(): array {
		$id = 'email.domain_auth';
		$domain = self::from_domain();
		if ($domain === '') {
			return SiteValidations::row($id, 'skip', 'not_configured', 'No From address is set, so there is no domain to check.');
		}
		$assessment = DnsAuthChecker::assess($domain, self::service('email_service'));
		// Graded as Email Settings colours each row (DnsAuthChecker::explain):
		// a missing DKIM key where no service was asked, and a missing SPF
		// record on hosted mail, are amber there and a warning here.
		$words = array('SPF' => 'spf', 'DKIM' => 'dkim', 'DMARC' => 'dmarc', 'DMARC alignment' => 'alignment');
		$grade = array('success' => 'pass', 'warning' => 'warn', 'danger' => 'fail');
		$rows = (array)($assessment['explanation']['rows'] ?? array());
		if (!$rows) {
			return SiteValidations::row($id, 'fail', 'error', 'The records for ' . $domain . ' could not be assessed.');
		}
		$status = 'pass';
		$detail = array();
		foreach ($rows as $row) {
			$said = $grade[$row['tone'] ?? ''] ?? 'fail';
			$word = $words[$row['tech'] ?? ''] ?? null;
			if ($said === 'pass' || $word === null) {
				continue;
			}
			$detail[] = $word;
			$status = SiteValidations::worse($status, $said);
		}
		$reason = $status === 'pass' ? 'ok' : ($status === 'warn' ? 'records_weak' : 'records_failing');
		$message = $status === 'pass'
			? 'SPF, DKIM and DMARC pass for ' . $domain . '.'
			: 'For ' . $domain . ', these need attention: ' . strtoupper(implode(', ', $detail)) . '. Email Settings\' Check now says why.';
		return SiteValidations::row($id, $status, $reason, $message, $detail);
	}

	/**
	 * The domain DMARC judges: the From address's, as Email Settings' Check
	 * now uses; Mailgun's sending domain when no From address is set.
	 */
	public static function from_domain(): string {
		$settings = Globalvars::get_instance();
		$from = (string)$settings->get_setting('defaultemail');
		$at = strpos($from, '@');
		if ($at !== false) {
			return strtolower(substr($from, $at + 1));
		}
		if (self::service('email_service') === 'mailgun') {
			return (string)$settings->get_setting('mailgun_domain');
		}
		return '';
	}
}
