<?php
/**
 * SetupProgressView — the Setup line on a node's Overview Status list: how far
 * the site's setup wizard has got, as its agent last reported it
 * (mgn_setup_progress, agent 1.138.0; specs/wizard_help_from_getjoinery.md,
 * section 3). It carries step keys and closed-set words only, so it shows
 * whatever the owner's log switch says.
 *
 *   ok    every step done or skipped, and nothing failed at install
 *   warn  steps still open or partly done, or an install line left partial, named
 *   bad   an install line failed
 *   info  nothing reported yet
 *
 * Step titles come from this site's own registry of setup steps (the same
 * core steps every site has); a step this site does not know is named by its
 * key.
 *
 * @version 1.2 - names an install whose theme did not install (themes=)
 * @version 1.1 - shown for a node that reported its setup or has a web root, not only one with a site address: a
 *                just-joined server has none until its first status check (live check B11)
 * @version 1.0 - with an install line left partial shown amber (reviewer2 B6)
 */
class SetupProgressView {

	/** The install record's keys, in the owner's words (InstallReport::KEYS on the site). */
	const INSTALL_WORDS = array(
		'plugins'        => 'Plugins did not install',
		'mail'           => 'Email was not set up at install',
		'backup'         => 'Backups were not set up at install',
		'dns_credential' => 'The DNS credential did not work at install',
		'themes'         => 'Its theme did not install',
	);

	/** An install line left partly done, by its key. */
	const PARTIAL_WORDS = array(
		'plugins'        => 'Plugins',
		'mail'           => 'Email',
		'backup'         => 'Backups',
		'dns_credential' => 'DNS credential',
		'themes'         => 'Themes',
	);

	/**
	 * The Status row for $node, or null for a node with no site.
	 *
	 * @return array{title:string, tone:string, summary:string, body:string}|null
	 */
	public static function row($node): ?array {
		$report = json_decode((string)$node->get('mgn_setup_progress'), true);
		// A node with a site: one that reported its setup, or whose site is
		// known by address, container or web root. A just-joined server has
		// only its web root until its first status check fills its address,
		// and that is when its setup most needs watching.
		$has_site = is_array($report)
			|| trim((string)$node->get('mgn_site_url')) !== ''
			|| trim((string)$node->get('mgn_container_name')) !== ''
			|| trim((string)$node->get('mgn_web_root')) !== '';
		if (!$has_site) {
			return null;
		}
		if (!is_array($report) || !isset($report['steps']) || !is_array($report['steps'])) {
			return array('title' => 'Setup', 'tone' => 'info',
				'summary' => 'Not reported (the site\'s agent sends it from 1.138.0)', 'body' => '');
		}

		$open = array();
		$counted = 0;
		$rows = '';
		foreach ($report['steps'] as $step) {
			$key = (string)($step['key'] ?? '');
			$state = (string)($step['state'] ?? '');
			if ($key === '') {
				continue;
			}
			$counted++;
			$title = self::title($key);
			if ($state === 'open' || $state === 'partly') {
				$open[] = $title;
			}
			$rows .= '<tr><td>' . htmlspecialchars($title) . '</td><td class="text-end">'
				. htmlspecialchars(array('done' => 'Done', 'partly' => 'Partly done', 'skipped' => 'Skipped', 'open' => 'Not done')[$state] ?? $state)
				. '</td></tr>';
		}
		$failed = array();
		$partial = array();
		foreach ((array)($report['install'] ?? array()) as $line) {
			$key = (string)($line['key'] ?? '');
			$outcome = (string)($line['outcome'] ?? '');
			if ($outcome === 'failed') {
				$failed[] = self::INSTALL_WORDS[$key] ?? ('Install step ' . $key . ' failed');
			} elseif ($outcome === 'partial') {
				// Partly done at install: worth a look, like an open step.
				$partial[] = (self::PARTIAL_WORDS[$key] ?? ('Install step ' . $key)) . ' partly set up at install';
			}
		}

		$open_words = $open ? count($open) . ' of ' . $counted . ' steps open: ' . implode(', ', $open) : '';
		if ($failed) {
			$tone = 'bad';
			$summary = implode('; ', array_merge($failed, $partial, $open ? array(count($open) . ' of ' . $counted . ' steps open') : array()));
		} elseif ($open || $partial) {
			$tone = 'warn';
			$summary = implode('; ', array_filter(array_merge(array($open_words), $partial)));
		} else {
			$tone = 'ok';
			$summary = 'All steps done or skipped';
		}
		$checked = (string)($report['checked'] ?? '');
		$body = '<table class="table table-sm mb-1"><tbody>' . $rows . '</tbody></table>'
			. ($checked !== '' ? '<div class="small text-muted">Recorded by the site at ' . htmlspecialchars($checked) . ' UTC.</div>' : '');
		return array('title' => 'Setup', 'tone' => $tone, 'summary' => htmlspecialchars($summary), 'body' => $body);
	}

	/** A step's title from this site's registry, or its key in words. */
	public static function title(string $key): string {
		$step = class_exists('SetupSteps') ? SetupSteps::get($key) : null;
		if (is_array($step) && trim((string)($step['title'] ?? '')) !== '') {
			return (string)$step['title'];
		}
		return ucfirst(str_replace('_', ' ', $key));
	}
}
