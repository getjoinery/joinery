<?php
/**
 * NameMoveOnlyDriver - a real provider's driver that admits to neither way of
 * updating a server in place, so an update by name move can be run for real
 * (specs/server_rollouts.md D3a, path 3).
 *
 * The runner picks an update's path by what the driver can do: re-image in
 * place (CloudRebuildFirstBoot), else swap two servers' addresses
 * (CloudAddressSwap), else move the payload's public name. No provider the
 * platform drives today lacks both, so a test wraps one that has them and
 * passes on only what a provider without them would offer: creating, reading,
 * deleting and powering servers, and choosing where and at what size.
 *
 * The plan is the smallest the payload fits in, and never more than
 * MAX_MEMORY_MB: a test server stays a small one.
 *
 * Registered only inside a test's own process (ComputeDriverRegistry::$factories).
 *
 * @version 1.0
 */

class NameMoveOnlyDriver implements CloudComputeProvider, CloudInstanceTypes {

	/** The largest plan a test server may have, without the owner's say. */
	const MAX_MEMORY_MB = 1024;

	/** @var CloudComputeProvider&CloudInstanceTypes */
	private $inner;
	/** @var int */
	private $need_mb;

	public function __construct(CloudComputeProvider $inner, int $need_mb) {
		if (!($inner instanceof CloudInstanceTypes)) {
			throw new CloudComputeException('The wrapped driver does not say where or at what size to make a server.', 400);
		}
		$this->inner = $inner;
		$this->need_mb = $need_mb;
	}

	public function createInstance(array $opts): array {
		$memory = 0;
		foreach ($this->inner->instanceTypes() as $plan) {
			if ((string)$plan['id'] === (string)($opts['type'] ?? '')) {
				$memory = intval($plan['memory_mb']);
			}
		}
		if ($memory <= 0 || $memory > self::MAX_MEMORY_MB) {
			throw new CloudComputeException('A test server is at most ' . self::MAX_MEMORY_MB . ' MB; plan '
				. (string)($opts['type'] ?? '') . ' has ' . $memory . ' MB.', 400);
		}
		return $this->inner->createInstance($opts);
	}

	public function getInstance(string $instance_id): array {
		return $this->inner->getInstance($instance_id);
	}

	public function rebuildInstance(string $instance_id, array $opts): array {
		throw new CloudComputeException('This provider cannot re-image a server.', 400);
	}

	public function deleteInstance(string $instance_id): void {
		$this->inner->deleteInstance($instance_id);
	}

	public function shutdownInstance(string $instance_id): void {
		$this->inner->shutdownInstance($instance_id);
	}

	public function bootInstance(string $instance_id): void {
		$this->inner->bootInstance($instance_id);
	}

	public function getTransfer(): array {
		return $this->inner->getTransfer();
	}

	public function setReverseDns(string $instance_id, string $ip, string $hostname): array {
		return $this->inner->setReverseDns($instance_id, $ip, $hostname);
	}

	public function instanceTypes(string $region = ''): array {
		return $this->inner->instanceTypes($region);
	}

	public function defaultRegion(): string {
		return $this->inner->defaultRegion();
	}

	/** The smallest plan sold in the region that holds the payload, within the cap. */
	public function defaultInstanceType(string $region = ''): string {
		$best = null;
		foreach ($this->inner->instanceTypes($region) as $plan) {
			$memory = intval($plan['memory_mb']);
			if ($memory >= $this->need_mb && $memory <= self::MAX_MEMORY_MB
					&& ($best === null || $memory < $best[1])) {
				$best = array((string)$plan['id'], $memory);
			}
		}
		if ($best === null) {
			throw new CloudComputeException('No plan in ' . ($region ?: 'the default region') . ' has between '
				. $this->need_mb . ' and ' . self::MAX_MEMORY_MB . ' MB.', 400);
		}
		return $best[0];
	}

	public function defaultImage(): string {
		return $this->inner->defaultImage();
	}
}
