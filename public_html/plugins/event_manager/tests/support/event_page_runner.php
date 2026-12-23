<?php
/**
 * Prints an event_manager page as a visitor who is not signed in gets it. A view
 * may exit(), so a test renders it in a subprocess.
 *
 * Usage: php event_page_runner.php <view under views/, without .php> <slug>
 */

if (php_sapi_name() !== 'cli') { exit(1); }

require_once(dirname(__DIR__, 4) . '/includes/PathHelper.php');

$_SERVER['REQUEST_URI'] = $_SERVER['REQUEST_URI'] ?? '/';
$_SERVER['REQUEST_METHOD'] = $_SERVER['REQUEST_METHOD'] ?? 'GET';

$params = array('slug' => $argv[2] ?? '');
$is_valid_page = true; // the router's, for a page it found
require(PathHelper::getIncludePath('plugins/event_manager/views/' . basename($argv[1] ?? '') . '.php'));
