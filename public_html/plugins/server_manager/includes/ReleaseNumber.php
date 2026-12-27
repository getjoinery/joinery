<?php
/**
 * ReleaseNumber - the number the next release published here takes.
 *
 * Asked by the publisher when it is given no version, and by the Upgrades
 * page for the number its form offers, so the two never disagree.
 *
 * VERSION is the source of truth. A VERSION with no release row names a
 * release that was prepared and never published (a publish wrote it and then
 * stopped): that number is used again, or every retry would use one up. A
 * number upstream delivered, and one whose statement reached the public log,
 * is spent whatever the rows here say.
 *
 * For a site that may mint a number (DeploymentHelper::mayMintReleaseVersion()).
 * Any other republishes the version it runs, which the caller settles first.
 *
 * @version 1.0
 */
class ReleaseNumber {

	/**
	 * @param int|null $major a part the caller was given stands
	 * @param int|null $minor
	 * @param int|null $patch
	 * @param string|null $current the version run here; VERSION's when null
	 * @return array{major:int,minor:int,patch:int,notes:string[]} notes: why it is not simply the next number, a sentence each
	 */
	public static function next(?int $major = null, ?int $minor = null, ?int $patch = null, ?string $current = null): array {
		$current = $current ?? (string)LibraryFunctions::get_joinery_version();
		$notes = array();
		$unpublished = false;
		if (preg_match('/^(\d+)\.(\d+)\.(\d+)$/', $current, $m)) {
			$has_row = count(new MultiUpgrade(array('major_version' => $m[1], 'minor_version' => $m[2], 'patch_version' => $m[3]))) > 0;
			$next = DeploymentHelper::nextReleasePatch((int)$m[3], $has_row,
				(string)Globalvars::get_instance()->get_setting('upgrade_received_version'), $current);
			$unpublished = $next === (int)$m[3];
			$major = $major ?? (int)$m[1];
			$minor = $minor ?? (int)$m[2];
			$patch = $patch ?? $next;
		} else {
			$last = (new MultiUpgrade(array(), array('upgrade_id' => 'DESC')))->first();
			$major = $major ?? ($last ? (int)$last->get('upg_major_version') : 0);
			$minor = $minor ?? ($last ? (int)$last->get('upg_minor_version') : 8);
			$patch = $patch ?? ($last ? (int)$last->get('upg_patch_version') + 1 : 1);
		}
		while (ReleaseLogEntry::versionLogged("{$major}.{$minor}.{$patch}")) {
			$notes[] = "{$major}.{$minor}.{$patch} was logged publicly by a publish that did not finish, so it is not used again.";
			$patch++;
		}
		if ($unpublished && "{$major}.{$minor}.{$patch}" === $current) {
			$notes[] = "VERSION names {$current}, which has no release yet, so that number is used and not the next one.";
		}
		return array('major' => $major, 'minor' => $minor, 'patch' => $patch, 'notes' => $notes);
	}
}
