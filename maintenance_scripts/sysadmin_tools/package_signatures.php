<?php
/**
 * package_signatures.php — what this site's signature check says of its own
 * code, as one line: SIGNATURES= and a JSON object,
 * {"version":1,"core":WORD,"packages":[{"kind","name","verdict"}],"more":N,"unnamed":{kind:{verdict:n}}}.
 * The package_signatures agent word runs it, as the site's web user:
 *
 *   sudo -u www-data php maintenance_scripts/sysadmin_tools/package_signatures.php
 *
 * What the line holds is held by PackageSignatureReport::run(): a verdict is a
 * word from a closed list, a folder is named only when the site knows it as a
 * package and its name has a package's shape, and no key, path or file name is
 * in it. This script keeps everything else off stdout and stderr, as
 * site_validations.php does:
 *   - every byte the site's code prints goes into an output buffer that
 *     discards it and that site code cannot remove;
 *   - the site's own error handler is never registered: its shutdown handler
 *     writes a fatal error's text, file and trace to stderr;
 *   - PHP's errors are not displayed, and error_log() lines go nowhere;
 *   - the answer is written straight to stdout, past the buffer;
 *   - a run that does not finish prints the one line with "error":"run", from
 *     a shutdown function.
 *
 * Reads only: it hashes the site's code and reads the two registries. Exit 0
 * with the line, 1 when the run did not finish.
 *
 * Validate with `php -l` only — never the file validator, which executes the
 * file it is checking.
 *
 * @version 1.0
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

if (count($argv) > 1) {
    fwrite(STDERR, "Usage: php package_signatures.php (it takes no arguments)\n");
    exit(2);
}

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', '/dev/null');
ini_set('html_errors', '0');
define('SKIP_DEFAULT_EXCEPTION_HANDLER', true);

$GLOBALS['package_signatures_answered'] = false;
$GLOBALS['package_signatures_stdout'] = fopen('php://stdout', 'w');

// Discard what the site prints, flushed or not. The buffer cannot be removed.
ob_start(function ($buffer) {
    return '';
}, 0, PHP_OUTPUT_HANDLER_STDFLAGS & ~PHP_OUTPUT_HANDLER_REMOVABLE);

register_shutdown_function(function () {
    if (!$GLOBALS['package_signatures_answered']) {
        // Written past the buffer; the class may never have loaded.
        fwrite($GLOBALS['package_signatures_stdout'], 'SIGNATURES={"version":1,"error":"run"}' . "\n");
    }
});

try {
    require_once(__DIR__ . '/../../public_html/includes/PathHelper.php');
    $line = PackageSignatureReport::format_output(PackageSignatureReport::run());
} catch (\Throwable $e) {
    // The shutdown function prints the failed run's line; the reason stays here.
    exit(1);
}

fwrite($GLOBALS['package_signatures_stdout'], $line);
$GLOBALS['package_signatures_answered'] = true;
exit(0);
