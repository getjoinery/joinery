<?php
/**
 * Download address for the Joinery Local AI installer (the Mac app that runs a
 * site's AI on the owner's own Mac; plugins/joinery_ai/docs/overview.md).
 *
 * The installer this site's code names is plugins/joinery_ai/local_ai_app.json.
 * A site that publishes releases serves it from its own static_files/local_ai/
 * (LocalAiAppPublisher); any other site sends the visitor to the site it
 * receives its upgrades from (upgrade_source), which does the same, so the
 * Download button on Your Computers works on every site. The root node has no
 * upstream to send anyone to and says the installer is not available.
 *
 * ?file= asks for one installer by name (what a downstream site's own code
 * names); without it, this site's own. A file not here is asked for upstream
 * by the same name; only where the chain ends (the origin, no upstream, or
 * LocalAiAppPublisher::MAX_HOPS forwards) is this site's own installer offered
 * instead. Every installer published stays in static_files/local_ai/, so a
 * site on an older release still gets the one its page describes.
 *
 * @version 1.0
 */

// PathHelper, Globalvars, SessionControl are pre-loaded via serve.php

$static_dir = PathHelper::getSiteRoot() . '/' . LocalAiAppPublisher::STATIC_SUBDIR . '/';
$pin = LocalAiAppPublisher::readPin(rtrim(PathHelper::getBasePath(), '/') . '/plugins/joinery_ai/local_ai_app.json');

$wanted = isset($_GET['file']) ? trim((string)$_GET['file']) : '';
if ($wanted !== '' && !preg_match(LocalAiAppPublisher::PKG_PATTERN, $wanted)) {
	http_response_code(400);
	header('Content-Type: text/plain');
	echo 'Not an installer name';
	exit;
}

$ask = $wanted !== '' ? $wanted : ($pin['file'] ?? '');
if ($ask !== '' && is_file($static_dir . $ask)) {
	header('Location: /' . LocalAiAppPublisher::STATIC_SUBDIR . '/' . rawurlencode($ask));
	exit;
}

// Not here: ask the site this one takes upgrades from for the same file. Never
// this site itself, never past MAX_HOPS (two sites naming each other would
// otherwise bounce the browser until it gives up), never from the origin.
$hop = max(0, (int)($_GET['hop'] ?? 0));
$upgrade_source = rtrim((string)Globalvars::get_instance()->get_setting('upgrade_source'), '/');
$own_host = strtolower((string)parse_url('https://' . preg_replace('#^https?://#', '', (string)Globalvars::get_instance()->get_setting('webDir')), PHP_URL_HOST));
$source_host = strtolower((string)parse_url($upgrade_source, PHP_URL_HOST));
if ($upgrade_source !== '' && $source_host !== '' && $source_host !== $own_host
		&& $hop < LocalAiAppPublisher::MAX_HOPS && !MarketplaceClient::is_root()) {
	header('Location: ' . $upgrade_source . '/utils/local_ai_app?'
		. http_build_query(array_filter(array('file' => $ask, 'hop' => $hop + 1))));
	exit;
}

// The end of the chain: this site's own installer rather than nothing.
if ($pin !== null && is_file($static_dir . $pin['file'])) {
	header('Location: /' . LocalAiAppPublisher::STATIC_SUBDIR . '/' . rawurlencode($pin['file']));
	exit;
}

http_response_code(404);
header('Content-Type: text/plain');
echo 'The Joinery Local AI installer is not available from this site yet.';
