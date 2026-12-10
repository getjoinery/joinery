<?php
/**
 * RolloutPayload - what a server rollout puts on a server
 * (specs/server_rollouts.md D5).
 *
 * A rollout joins a target (where it goes: a server this site creates at a
 * provider, or one the owner brings) with a payload (what goes on it). The
 * runner (ServerRolloutRunner) owns the run token, the address check, the
 * bundle and agent kit copies, the states, the timeouts and the cleanup. A
 * payload owns only what is particular to it: its first-boot script and the
 * fields it takes, what its report must prove beyond the token and the
 * address, and what the feature keeps once the server is ready.
 *
 * A payload never asks which kind of target it is on. One that can go on a
 * server its owner brings says so with a method of its own,
 * acceptsBroughtServer(): bool; without it, or false, no brought command is
 * offered for it (ServerRolloutEndpoint::broughtScript).
 *
 * A payload whose feature makes the server itself (a site: its provision
 * creates the server in the buyer's account or one of ours, with the run's
 * first boot from ServerRolloutRunner::firstBootOptionsFor) holds the
 * credential the runner then polls and fails it with. It says so with a
 * method of its own, driver(ServerRollout $run): CloudComputeProvider,
 * which throws CloudComputeException when there is none; the runner asks it
 * before the run's own account or token.
 *
 * A payload that checks its feature once the run is done (a relay runs its
 * health test, so the owner never sees a done run beside a stale fault) says
 * so with a method of its own, afterDone(ServerRollout $run): void. The run
 * is done before it is called, and stays done whatever it finds or throws.
 *
 * A payload is registered by key in RolloutPayloadRegistry: core's in its
 * CORE list, a plugin's in its plugin.json under contracts `rollout_payload`, which
 * resolves only while that plugin is active.
 *
 * @version 1.3 - a payload's own afterDone(): its check once the run is done
 * @version 1.2 -a payload's own driver(): the feature that makes the server holds its credential
 * @version 1.1 - addressName(), handOver(): an update that replaces the server (specs/server_rollouts.md D3a)
 * @version 1.0
 */

/** A report, a completion or a rebuild a payload will not act on. The message is safe to show and to answer with. */
class RolloutRefused extends Exception {}

interface RolloutPayload {

	/** The payload's registry key: 'relay'. */
	public static function key(): string;

	/** What the owner calls it: 'Mail relay'. */
	public static function label(): string;

	/**
	 * The first-boot script and the fields it takes:
	 *
	 *   template  string  path of the script template. Each field NAME is
	 *                     written in it as `NAME="${NAME:-__NAME__}"`, so the
	 *                     same template serves rendered user-data and a
	 *                     provider's script-with-fields fallback (FirstBootScript)
	 *   fields    array   NAME => value, the payload's own. Every value must be
	 *                     shell-safe (no quote, dollar, backtick, backslash,
	 *                     newline or closing brace); a value that is not is
	 *                     refused, never escaped. A field with no value is
	 *                     empty in both forms of the script
	 *   bundle    bool    optional, default false: the run copies this release's
	 *                     support bundle and agent kit, pins both by hash, and
	 *                     serves them at /api/v1/rollout/bundle and /agent
	 *
	 * The runner adds PLANE, RUN_ID and RUN_TOKEN (and BUNDLE_SHA256 and
	 * AGENT_SHA256 when bundle is true); a payload field may not use those names.
	 *
	 * @throws RolloutRefused when the run cannot be prepared (nothing is created)
	 */
	public function firstBoot(ServerRollout $run): array;

	/**
	 * Is this report to be believed, beyond the token and the address the
	 * runner has already checked? Throws RolloutRefused with a plain reason.
	 */
	public function verifyReport(ServerRollout $run, array $report, string $signature): void;

	/**
	 * The server is ready: write what the feature keeps. Throws RolloutRefused
	 * to leave the run where it is, so the server's next report gets another go.
	 */
	public function complete(ServerRollout $run, array $report): void;

	/**
	 * Before a re-image destroys the server's contents (an update run). Returns
	 * '' when it may go ahead; a reason when not yet, and the run stays where
	 * it is and asks again on the next pass. Throws RolloutRefused when the
	 * update must stop: the run fails and nothing on the server is touched.
	 */
	public function beforeRebuild(ServerRollout $run): string;

	/** The smallest machine this payload runs on, in MB of memory. */
	public function minimumMemoryMb(): int;

	/** May a run that fails delete the server it created? A relay's half-built server goes; a site's stays. */
	public function deleteOnFailure(): bool;

	/** How long the server has from boot to its report, in seconds. */
	public function reportTimeoutSeconds(): int;

	/** What the owner must be told, and tick, before a brought server's command is shown; '' for none. */
	public function beforeCommandNotice(): string;

	/**
	 * The public name that must point at the server ('' for none). An update
	 * at a provider that can neither re-image with a new first boot nor swap
	 * addresses replaces the server and moves this name to it; with no name it
	 * is refused (specs/server_rollouts.md D3a).
	 */
	public function addressName(ServerRollout $run): string;

	/**
	 * An update that replaced the server and moves the name: complete() has
	 * moved the feature to the new server. Called each pass with the old
	 * server ($old: instance_id, ip, ipv6) until it returns '': the old server
	 * may then be deleted. Otherwise returns what it is waiting for. Throws
	 * RolloutRefused to stop: the run fails and neither server is deleted.
	 */
	public function handOver(ServerRollout $run, array $old): string;
}
