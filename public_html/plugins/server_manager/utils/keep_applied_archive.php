<?php
/**
 * keep_applied_archive.php — a management node keeps the release archive it just applied.
 *
 * Usage: php keep_applied_archive.php VERSION SHA256 < joinery-core-VERSION.tar.gz
 *
 * The upgrade (utils/upgrade.php) runs as root and loads core's code only. A
 * management node keeps the core archive of each release it applies, for
 * copies of its sites onto a host, and which archives stay is decided by this
 * plugin (UpgradeRetention). So the upgrade starts this file as the site's web
 * user, with the archive it downloaded on standard input: root opens its own
 * file, this run writes its own folder (static_files/), and neither reads the
 * other's.
 *
 * SHA256 is the archive's as the upgrade read it: what arrives is kept only
 * when it is that, whole.
 *
 * Where server_manager is not active nothing is read and nothing is kept.
 *
 * Prints one line: KEPT=<file name> when the archive was kept, KEPT= when it
 * was not (not a management node, already kept, or the input was not an
 * archive). Exit 0 either way; 2 on bad usage; 1 on an error.
 *
 * @version 1.0
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit(1);
}
if (!function_exists('posix_geteuid') || posix_geteuid() === 0) {
	// This run loads the site and its plugins: never as root.
	fwrite(STDERR, "keep_applied_archive: runs as the site's web user, not root\n");
	exit(2);
}
$version = (string)($argv[1] ?? '');
$sha256 = (string)($argv[2] ?? '');
if (count($argv) !== 3 || !preg_match('/^\d+\.\d+\.\d+$/', $version) || !preg_match('/^[0-9a-f]{64}$/', $sha256)) {
	fwrite(STDERR, "Usage: php keep_applied_archive.php VERSION SHA256 < archive\n");
	exit(2);
}

require_once(__DIR__ . '/../../../includes/PathHelper.php');

try {
	// The class resolves only where server_manager is active.
	if (!class_exists('UpgradeRetention') || !UpgradeRetention::wants_applied_archive($version)) {
		echo "KEPT=\n";
		exit(0);
	}
	$kept = UpgradeRetention::keep_applied_stream(STDIN, $version, $sha256);
	if ($kept !== '') {
		UpgradeRetention::prune_kept();
	}
	echo 'KEPT=' . ($kept !== '' ? basename($kept) : '') . "\n";
} catch (\Throwable $e) {
	echo 'ERROR: the release archive could not be kept: ' . get_class($e) . "\n";
	exit(1);
}
exit(0);
