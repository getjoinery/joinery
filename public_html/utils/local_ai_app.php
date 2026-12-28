<?php
/**
 * Download address for the Joinery Local AI installers (the app that runs a
 * site's AI on the owner's own Mac or Windows PC; plugins/joinery_ai/docs/overview.md).
 *
 * The installers this site's code names are plugins/joinery_ai/local_ai_app.json
 * (Mac) and plugins/joinery_ai/local_ai_app_windows.json (Windows).
 * A site that publishes releases serves it from its own static_files/local_ai/
 * (LocalAiAppPublisher); any other site sends the visitor to the site it
 * receives its upgrades from (upgrade_source), which does the same, so the
 * Download button on Your Computers works on every site. The root node has no
 * upstream to send anyone to and says the installer is not available.
 *
 * ?file= asks for one installer by name (what a downstream site's own code
 * names); without it, this site's own Mac installer. A file not here is asked
 * for upstream by the same name; only where the chain ends (the origin, no
 * upstream, or LocalAiAppPublisher::MAX_HOPS forwards) is this site's own
 * installer for the same platform offered instead. Every installer published stays in static_files/local_ai/, so a
 * site on an older release still gets the one its page describes.
 *
 * ?proof=macos or ?proof=windows is asked by an app that is installed, once a
 * day, to learn of a newer one: what LocalAiAppPublisher::proof() says, as JSON.
 *
 * @version 1.2 - ?proof=: the newest installer and what vouches for it, for an installed app
 * @version 1.1 - a Windows installer beside the Mac's (one pin file each)
 * @version 1.0
 */

// PathHelper, Globalvars, SessionControl are pre-loaded via serve.php

if (isset($_GET['proof'])) {
	$platform = is_string($_GET['proof']) ? $_GET['proof'] : '';
	$proof = LocalAiAppPublisher::proof(PathHelper::getSiteRoot(), $platform);
	http_response_code(isset(LocalAiAppPublisher::PIN_FILES[$platform]) ? ($proof === null ? 404 : 200) : 400);
	header('Content-Type: application/json');
	header('Cache-Control: no-store');
	echo json_encode($proof ?? array('error' => 'This site has no signed installer for that kind of computer.'), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	exit;
}

$static_dir = PathHelper::getSiteRoot() . '/' . LocalAiAppPublisher::STATIC_SUBDIR . '/';
$wanted = isset($_GET['file']) ? trim((string)$_GET['file']) : '';
if ($wanted !== '' && !preg_match(LocalAiAppPublisher::INSTALLER_PATTERN, $wanted)) {
	http_response_code(400);
	header('Content-Type: text/plain');
	echo 'Not an installer name';
	exit;
}

// This site's own installer for the platform asked for (the Mac's when no file is named).
$platform = $wanted !== '' ? LocalAiAppPublisher::platformOf($wanted) : 'macos';
$pin = LocalAiAppPublisher::readPin(rtrim(PathHelper::getBasePath(), '/') . '/'
	. preg_replace('#^public_html/#', '', LocalAiAppPublisher::PIN_FILES[$platform]));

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
