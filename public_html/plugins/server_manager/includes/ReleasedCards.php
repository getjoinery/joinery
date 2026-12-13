<?php
/**
 * ReleasedCards - telling the cards a release shipped.
 *
 * Every logged release carries its signed statement in the tree
 * (ReleaseProvenance): its version and published_at, the moment its publish
 * fixed the commits it was built from. Every commit public by then is in the
 * release. So on any site, whether it published the release, passed it on or
 * only installed it, the release it now runs shipped whatever was finished
 * by that moment.
 *
 * deliver() looks at the running release. When its version is newer than the
 * last one told, it asks where cards are followed to release everything
 * finished by published_at (Tracking::release_finished()): the card moves,
 * and whatever it follows hears the version. Which cards those are is the
 * tracker's own answer. A release records none, and no commit names one.
 *
 * The first release a site sees is only remembered, so nothing finished long
 * ago is told a version it did not ship in. A site that skips releases tells
 * the version it lands on.
 *
 * The tracker told is the setting server_manager_release_tracker
 * ('boards.card'). The last version told is kept in
 * server_manager_release_told_version.
 *
 * @version 1.0
 */
class ReleasedCards {

	const TOLD_SETTING    = 'server_manager_release_told_version';
	const TRACKER_SETTING = 'server_manager_release_tracker';

	/**
	 * Tell the tracker about the release this site runs, once.
	 *
	 * $tracker stands in for the setting, and $running for
	 * ReleaseProvenance::running() (a test's made-up tracker and release).
	 *
	 * @return array{version:string, cards:int, tickets:int, note:string}
	 */
	public static function deliver(?string $tracker = null, ?array $running = null): array {
		$settings = Globalvars::get_instance();
		$tracker = trim($tracker ?? (string)$settings->get_setting(self::TRACKER_SETTING));
		$done = array('version' => '', 'cards' => 0, 'tickets' => 0, 'note' => '');
		if ($tracker === '') {
			$done['note'] = 'No tracker is set, so nobody is told.';
			return $done;
		}
		$running = $running ?? ReleaseProvenance::running();
		$version = trim((string)($running['version'] ?? ''));
		$at = strtotime((string)($running['published_at'] ?? ''));
		if (!preg_match('/^\d+\.\d+\.\d+$/', $version) || $at === false) {
			$done['note'] = 'This site runs no release that says when it was published.';
			return $done;
		}
		$told = trim((string)$settings->get_setting(self::TOLD_SETTING));
		if ($told !== '' && version_compare($version, $told, '<=')) {
			$done['note'] = 'No new release.';
			return $done;
		}
		if ($told !== '') {
			$shipped = Tracking::release_finished($tracker, $version, gmdate('Y-m-d H:i:s', $at));
			$done['cards'] = $shipped['things'];
			$done['tickets'] = $shipped['tickets'];
			$done['note'] = 'Release ' . $version . ' told ' . $done['cards'] . ' card(s); ' . $done['tickets'] . ' followed item(s) heard the version.';
		} else {
			$done['note'] = 'Release ' . $version . ' is the first this site has seen: remembered, nothing told.';
		}
		$done['version'] = $version;
		Setting::put(self::TOLD_SETTING, $version);
		return $done;
	}
}
