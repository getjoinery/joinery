<?php
/**
 * site_validations.php — run every settings check (SiteValidations) and print
 * one line: VALIDATIONS= and a JSON object, {"version":1,"checks":[...]},
 * each check an id, a status (pass, warn, fail, skip), a reason word and
 * detail words. Nothing else: no message, no key, account, domain or error
 * text. The site_validations agent word runs it (specs/site_validations_report.md
 * WP2), as the site's web user:
 *
 *   sudo -u www-data php maintenance_scripts/sysadmin_tools/site_validations.php
 *
 * What the line holds is held by SiteValidations::run(), which rebuilds every
 * row from the checking classes' declared words. This script keeps everything
 * else off stdout and stderr:
 *   - every byte the site's code prints goes into an output buffer that
 *     discards it, even when PHP flushes the buffers at shutdown after a fatal
 *     error or an exit() in site code, and that site code cannot remove;
 *   - the site's own error handler (ErrorManager) is never registered: its
 *     shutdown handler writes a fatal error's text, file and trace straight
 *     to stderr and saves an error row (SKIP_DEFAULT_EXCEPTION_HANDLER);
 *   - PHP's errors are not displayed, and error_log() lines (which on the
 *     command line go to stderr, and the agent sends stderr with stdout) go
 *     nowhere. A check that fails is read on its settings page, which runs
 *     the same check and says why;
 *   - the answer is written straight to stdout, past the buffer;
 *   - a run that does not finish (a throw, a fatal, an exit) prints the one
 *     line run / fail / error, from a shutdown function. A run the agent
 *     kills at its two-minute limit prints nothing, and the management node
 *     says its answer could not be read.
 *
 * The buffer cannot be removed, so site code that empties every buffer with
 * `while (ob_get_level() > 0) { ob_end_clean(); }` (downloads and exports do)
 * would loop forever here. No check reaches such code; keep it that way.
 *
 * Reads only; the provider calls are each a read (SiteValidations). Exit 0
 * with the line, 1 when the run did not finish.
 *
 * Validate with `php -l` only — never the file validator, which executes the
 * file it is checking.
 *
 * @version 1.1 - the site's error handler is never registered: its fatal report went to stderr (reviewer2 R18)
 * @version 1.0
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

if (count($argv) > 1) {
    fwrite(STDERR, "Usage: php site_validations.php (it takes no arguments)\n");
    exit(2);
}

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', '/dev/null');
ini_set('html_errors', '0');
define('SKIP_DEFAULT_EXCEPTION_HANDLER', true);

$GLOBALS['site_validations_answered'] = false;
$GLOBALS['site_validations_stdout'] = fopen('php://stdout', 'w');

// Discard what the site prints, flushed or not. The buffer cannot be
// removed: site code that ends every buffer before printing still prints
// into this one.
ob_start(function ($buffer) {
    return '';
}, 0, PHP_OUTPUT_HANDLER_STDFLAGS & ~PHP_OUTPUT_HANDLER_REMOVABLE);

register_shutdown_function(function () {
    if (!$GLOBALS['site_validations_answered']) {
        // Written past the buffer; the class may never have loaded.
        fwrite($GLOBALS['site_validations_stdout'],
            'VALIDATIONS={"version":1,"checks":[{"id":"run","status":"fail","reason":"error","detail":[]}]}' . "\n");
    }
});

try {
    require_once(__DIR__ . '/../../public_html/includes/PathHelper.php');
    $line = SiteValidations::format_output(SiteValidations::run());
} catch (\Throwable $e) {
    // The shutdown function prints the failed run's line; the reason stays here.
    exit(1);
}

fwrite($GLOBALS['site_validations_stdout'], $line);
$GLOBALS['site_validations_answered'] = true;
exit(0);
