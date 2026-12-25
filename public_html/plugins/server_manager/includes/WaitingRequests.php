<?php
/**
 * WaitingRequests: how many requests may wait for a person's answer here, for
 * the two doors anybody can knock on: a server asking to be managed (join) and
 * one asking this management node to hold its disk key (escrow enrolment).
 *
 * Neither door can ask who is there, so what waits is counted by where it came
 * from. One network may have PER_NETWORK waiting, so nobody shuts the door on
 * everybody else, and all strangers together STRANGERS, so the list a person
 * reads stays one a person can read. A machine this management node knows (one
 * it set up, or one with a host record) is held by neither: only by its own
 * PER_KNOWN_ADDRESS, counted at its exact address, because a provider can put
 * its customers' IPv6 addresses side by side in one network. A shared host's
 * sites all ask from one address, which is why that number is the larger.
 *
 * @version 1.0
 */
class WaitingRequests {

	const PER_NETWORK       = 5;
	const STRANGERS         = 100;
	const PER_KNOWN_ADDRESS = 20;

	/** The asking server shows it to its owner. */
	const REFUSAL = 'This management node has too many requests waiting. Your server asks again by itself.';

	/**
	 * Whether one more from $ip may wait.
	 *
	 * @param string[] $waiting where each request that waits now came from, the asker's own left out
	 */
	public static function has_room(string $ip, array $waiting): bool {
		if (self::is_known($ip)) {
			return count(array_filter($waiting, function ($a) use ($ip) { return IpAddress::same((string)$a, $ip); })) < self::PER_KNOWN_ADDRESS;
		}
		$network = IpAddress::network($ip);
		$here = count(array_filter($waiting, function ($a) use ($network) { return IpAddress::network((string)$a) === $network; }));
		if ($here >= self::PER_NETWORK) {
			return false;
		}
		if (count($waiting) < self::STRANGERS) {
			return true;
		}
		$strangers = 0;
		foreach (array_count_values(array_map('strval', $waiting)) as $address => $count) {
			$strangers += self::is_known((string)$address) ? 0 : $count;
		}
		return $strangers < self::STRANGERS;
	}

	/** An address of a machine this management node set up, holds a host record of, or is itself. */
	public static function is_known(string $ip): bool {
		if (IpAddress::binary($ip) === null) {
			return false;
		}
		return AgentChannelEndpoint::isThisMachine($ip)
			|| AgentChannelEndpoint::provisionForAddress($ip) !== null
			|| ManagedHost::placement_for_addresses(array($ip)) !== null;
	}
}
