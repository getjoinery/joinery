<?php
/**
 * IncidentSourceParserJail — plane:parser_jail: the parser jail cannot run
 * where this node's site runs, as the node's last host report says.
 *
 * A site reads every uploaded file it has not made itself through the parser
 * jail (install_tools/joinery_jail): image sizes, the file-type check, the
 * text of a document, a PDF. Where the launcher refuses, each of those fails
 * on every upload, while the site itself answers normally. The report tries
 * one harmless run where the launcher is installed: on a site's own machine,
 * and inside a site container, where the site's own agent takes the report;
 * a site container host's own report says none, and each of its sites
 * carries its own reading. The usual reason is a kernel older than the jail
 * needs (its Landlock floor): docker-prod on Ubuntu 24.04, 2026-12-02.
 * Clears when a report says a run went through.
 *
 * @version 1.1 - the fix names the kernel (Linux 6.12) and the host of a container; it told a machine already on Ubuntu 26.04 to upgrade to it
 * @version 1.0
 */
class IncidentSourceParserJail implements IncidentSource {

	const NAME = 'plane:parser_jail';

	public function name(): string {
		return self::NAME;
	}

	/** The report's parser jail reading, or null where it has none. */
	public static function reading(ManagedNode $node): ?array {
		$report = $node->get('mgn_last_host_report');
		if (is_string($report)) {
			$report = json_decode($report, true);
		}
		if (!is_array($report)) {
			return null;
		}
		$j = JobResultProcessor::sanitise_host_report($report)['parser_jail'] ?? null;
		return is_array($j) ? $j : null;
	}

	public function evaluate(ManagedNode $node): ?array {
		$j = self::reading($node);
		if ($j === null || $j['state'] !== 'refused') {
			return null;
		}
		$reason = $j['reason'] !== '' ? $j['reason'] : 'the launcher gave none';
		$detail = array(
			'Reason' => $reason,
			'Effect' => 'Uploads are saved, but the work on them fails: image sizes are not made (a new picture does not show), a file\'s type is not checked, a document\'s text is not read and a PDF is not made. Pages still load, so nothing else shows it.',
		);
		if (stripos($reason, 'Landlock') !== false) {
			$detail['Fix'] = 'The kernel this site runs on is older than the jail needs: Linux 6.12 or later, which Ubuntu 26.04 ships. A machine that boots its own kernel is upgraded to Ubuntu 26.04. A machine that already runs Ubuntu 26.04 and still shows this is a container on another machine\'s kernel (a site container on its host, an LXC guest): upgrade that host, or move the site to a virtual machine. Then make the sizes of any image uploaded meanwhile (utils/regenerate_image_sizes.php).';
		}
		$detail['Look'] = 'on the machine, or in the site\'s container, as root: /usr/local/sbin/joinery-jail --timeout=5 -- /usr/bin/id -u (it prints the jail user\'s number when it works)';
		return array(
			'title'    => 'The parser jail cannot run: uploaded files are not processed',
			'severity' => IncidentRecord::SEVERITY_CRITICAL,
			'detail'   => $detail,
		);
	}

	public function cleared_text(ManagedNode $node): string {
		if (self::reading($node) === null) {
			return 'The latest host report does not try the parser jail here.';
		}
		return 'The latest host report says a run through the parser jail went through.';
	}
}
?>
