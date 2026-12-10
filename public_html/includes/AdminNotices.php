<?php
/**
 * AdminNotices — the site-wide notices every admin page shows above its content.
 *
 * A notice is one thing an operator must know wherever they are in the admin,
 * not only on the page that owns the fact: the hosting arrangement, a domain
 * about to lapse, mail that has stopped arriving. The admin header renders the
 * whole set through this one registry, so a subsystem that learns such a fact
 * registers a renderer here instead of asking the header to know about it.
 *
 * A renderer is a callable returning HTML, or '' when it has nothing to say —
 * silence is the normal state, which is what keeps a notice meaningful when it
 * appears. Renderers run on every admin page load, so they read STORED facts
 * (a settings row, a column a task stamped) and never probe anything.
 *
 * Core notices are fixed and render first. Plugins register from their
 * bootstrap (docs/plugin_developer_guide.md § Bootstrap); the registry pulls
 * the bootstraps in itself before rendering, so a bootstrap-side registration
 * is all a plugin needs. A renderer that throws is logged and skipped — an
 * admin page never fails to render because a notice could not decide.
 *
 * @version 1.13 - tracking joins the core notices (specs/issue_tracking.md WP1)
 * @version 1.12 - secret_replacement joins the core notices (specs/security_weak_spots_2026_11.md WP6)
 * @version 1.11 - vault_host joins the core notices (specs/security_weak_spots_2026_11.md WP3)
 * @version 1.10 - unseal_daemon joins the core notices (specs/unseal_daemon.md WP3)
 * @version 1.9 - outbound_transfer joins the core notices (specs/node_outbound_and_transfer.md WP1)
 * @version 1.8 - backup_objects joins the core notices (specs/implemented/backup_offloaded_files.md § Admin surfaces, offloaded files waiting for a backup)
 * @version 1.7 - agent_log_access joins the core notices (specs/agent_log_access.md §4.1, the one-time notice on an already-connected node)
 * @version 1.6 - recipe_case joins the core notices (specs/agent_tier1_recipes.md, the case on an unpaired node)
 * @version 1.5 - site_backup joins the core notices (specs/post_release_fleet_defects.md B3)
 * @version 1.4 - certificates joins the core notices (specs/implemented/tls_and_origin_trust.md WP11)
 * @version 1.3 - host_converger joins the core notices (specs/implemented/host_converger.md)
 * @version 1.2 - parser_jail joins the core notices (specs/parser_jail.md)
 * @version 1.1 - second_factor joins the core notices (security_inventory S4)
 */
class AdminNotices {
	/** @var array<string, callable> plugin renderers, by name */
	private static $renderers = array();

	/** Core notices, in render order. Each is a callable returning HTML or ''. */
	private static function coreRenderers(): array {
		return array(
			// A deployment whose domain was registered for it at checkout has one
			// thing its owner must eventually do: move the domain into their own
			// registrar account before it expires. Silent everywhere else.
			'managed_domain' => array('ManagedDomainNotice', 'render'),
			// A deployment somebody else hosts says so where its admins look:
			// what the arrangement is, when the next date falls, and where an
			// allowance is running out. Silent everywhere else.
			'hosted_plan'    => array('HostedPlanNotice', 'render'),
			// Admins with no second factor are the route a stolen session
			// takes. Named here, with the fix in place, never as a gate.
			'second_factor'  => array('AdminSecondFactorNotice', 'render'),
			// A node parsing strangers' bytes as the web user says so to the
			// one admin who can run the installer. Silent once it is installed.
			'parser_jail'    => array('ParserJailNotice', 'render'),
			// A node whose unseal daemon is missing, not answering, on its
			// previous build or held says which, to the admin who can act.
			// Silent while it answers on the current build.
			'unseal_daemon'  => array('UnsealDaemonNotice', 'render'),
			// A host that lets an open window's key reach the disk (a core
			// dump, swap in the clear) names the checks to the admin who can
			// fix the host. Silent while they hold.
			'vault_host'     => array('VaultHostNotice', 'render'),
			// An open replace-after-a-break-in list stays in view until every
			// stored secret on it is replaced and it is closed.
			'secret_replacement' => array('SecretReplacementList', 'notice'),
			// A box whose root timer stopped following its upgrades says so to
			// the one admin who can reinstall it. Silent while it runs.
			'host_converger' => array('HostConvergerNotice', 'render'),
			// A box whose own certificate has stopped renewing, or would fail a
			// Strict flip, says so to the admin who can run certbot. Silent
			// while renewal is on schedule.
			'certificates'   => array('CertificateNotice', 'render'),
			// A site whose own scheduled backup last failed says so to the
			// admin who can fix the target, from the first failure, with the
			// engine's last line. Silent while runs succeed, and silent on a
			// site that has never configured one.
			'site_backup'    => array('SiteBackupNotice', 'render'),
			// Offloaded files whose local copy is waiting for a backup that is
			// not taking them: over 2 GB of them, or anything waiting on a
			// backup that has not succeeded in a week. Silent while nothing waits.
			'backup_objects' => array('BackupObjectsNotice', 'render'),
			// A server that has sent more this month than the figure its owner
			// set says so, since most providers bill past an allowance. Silent
			// under the figure, and where the operator hosts the machine.
			'outbound_transfer' => array('OutboundTransferNotice', 'render'),
			// A box whose own agent's recipe gave up says so, from the case
			// the agent rendered outward, "as reported by the agent's ledger".
			// Silent while no case is open.
			'recipe_case'    => array('RecipeCaseNotice', 'render'),
			// A node that was already connected to a management node when log
			// access arrived says so once: the plane can read its redacted
			// log excerpts, and here is the switch. Silent once acknowledged,
			// and never shown on a node connected after the switch existed.
			'agent_log_access' => array('AgentLogAccessNotice', 'render'),
			// What waits for a person, from every source that has things to
			// follow (received faults, incidents): one line, however many
			// sources speak. Silent while nothing waits.
			'tracking'       => array('Tracking', 'notice'),
		);
	}

	/**
	 * Register a notice renderer. Registering the same name again replaces the
	 * earlier renderer, so a test can stand in for a plugin's.
	 */
	public static function register(string $name, callable $renderer): void {
		self::$renderers[$name] = $renderer;
	}

	/** Names of the registered plugin renderers, in registration order. */
	public static function registered(): array {
		return array_keys(self::$renderers);
	}

	/** Every notice with something to say, concatenated. '' when all are quiet. */
	public static function render(): string {
		// Plugin bootstraps are lazy; the registry pulls them in so a bootstrap-
		// side registration is live before the first admin page asks.
		if (class_exists('PluginBootstraps')) {
			try {
				PluginBootstraps::load();
			} catch (\Throwable $e) {
				error_log('[AdminNotices] plugin bootstraps failed to load: ' . $e->getMessage());
			}
		}

		$out = '';
		foreach (self::coreRenderers() + self::$renderers as $name => $renderer) {
			try {
				$out .= (string)call_user_func($renderer);
			} catch (\Throwable $e) {
				error_log('[AdminNotices] notice "' . $name . '" failed to render: ' . $e->getMessage());
			}
		}
		return $out;
	}

	/** Forget every plugin registration (tests only). */
	public static function resetForTests(): void {
		self::$renderers = array();
	}
}
?>
