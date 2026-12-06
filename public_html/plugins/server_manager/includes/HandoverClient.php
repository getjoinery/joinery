<?php
/**
 * HandoverClient — the giver's calls to the receiving management node
 * (specs/management_handover.md). The receiver's handover actions under
 * /api/v1/action/server_manager/, with the handover code's key pair as the
 * identity on the wire. The address and pair come from the code itself, not
 * from settings: a giver may hand machines to more than one place in its life.
 * A refusal of the code itself is its own exception, so the giver can end a
 * handover whose code the receiver withdrew instead of retrying it for ever.
 *
 * @version 1.1
 */

/** The receiver refused the code itself (withdrawn, or past its time): it will not work again. */
class HandoverCodeRefusedException extends ServiceClientException {}

class HandoverClient extends ServiceClient {

	/** @var callable|null fn(string $action, array $payload): array — stands in for the receiver (tests). */
	public static $stand_in = null;

	private $url;
	private $public;
	private $secret;

	public function __construct(string $url, string $public, string $secret) {
		parent::__construct('', '', '', 'server_manager');
		$this->url = rtrim($url, '/');
		$this->public = $public;
		$this->secret = $secret;
	}

	public function serviceUrl(): string {
		return $this->url;
	}

	public function publicKey(): string {
		return $this->public;
	}

	protected function secretKey(): string {
		return $this->secret;
	}

	protected function label(): string {
		return 'The receiving management node';
	}

	protected function notConfiguredMessage(): string {
		return 'The handover code is missing or has ended; paste a new one from the receiving management node.';
	}

	public function call(string $action, array $payload): array {
		if (self::$stand_in !== null) {
			return (self::$stand_in)($action, $payload);
		}
		return parent::call($action, $payload);
	}

	protected function transport(string $url, array $headers, string $body): array {
		$response = parent::transport($url, $headers, $body);
		if ((int)$response['http'] === 401) {
			$decoded = json_decode((string)$response['body'], true);
			if (is_array($decoded) && ($decoded['errortype'] ?? '') === 'AuthenticationError') {
				throw new HandoverCodeRefusedException('The receiving management node no longer accepts this handover code ('
					. ($decoded['error'] ?? 'refused') . ').');
			}
		}
		return $response;
	}
}
