<?php
/** @joinery-admin level=10 */
/**
 * Persona Browser — media streamer
 * URL: /plugins/persona_browser/admin/admin_persona_media?f=<file>
 *
 * Streams a locally-cached feed image to the feed page. The bytes live in
 * {site}/cache/persona_browser (downloaded by FetchFeedTask); served through PHP
 * (not statically) so they open for whoever may open the feed, and nobody else.
 */
$f = basename((string)($_GET['f'] ?? ''));
if ($f === '' || strpos($f, '..') !== false) { http_response_code(400); exit; }

$path = PersonaFeedItem::media_cache_dir() . '/' . $f;
if (!is_file($path)) { http_response_code(404); exit; }

$ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
$type = $ext === 'png' ? 'image/png' : ($ext === 'gif' ? 'image/gif' : ($ext === 'webp' ? 'image/webp' : 'image/jpeg'));

header('Content-Type: ' . $type);
header('Content-Length: ' . filesize($path));
header('Cache-Control: private, max-age=86400');
readfile($path);
exit;
