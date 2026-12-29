<?php
/**
 * Check a document (/sign/check): anyone holding a PDF learns whether this
 * site sealed it and whether it has changed since.
 *
 * The file stays in the browser; assets/js/sign-check.js reads it and asks
 * sign/document_check. The page also publishes the fingerprint of every
 * certificate this site has sealed with, for comparing by hand.
 *
 * @version 1.0.0
 */

require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));

$host = SignPasskey::host();
$page = new PublicPage();
$page->public_header(array(
	'title'            => 'Check a document',
	'meta_description' => 'Find out whether ' . $host . ' sealed a PDF, and whether it has changed since. The file stays on your device.',
));

$asset = function (string $path): string {
	return $path . '?v=' . (@filemtime(PathHelper::getIncludePath(ltrim($path, '/'))) ?: '1');
};
$e = function ($text): string { return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8'); };
$day = function (string $utc) use ($e): string { return $e(LibraryFunctions::convert_time($utc, 'UTC', 'UTC', 'M j, Y')); };
$certificates = PdfSeal::certificates();
?>
<link rel="stylesheet" href="<?php echo $asset('/plugins/sign/assets/css/sign-check.css'); ?>">
<div class="jy-ui jy-sign-check">
	<h1>Check a document</h1>
	<p>Choose a PDF, and this page says whether <?php echo $e($host); ?> sealed it and whether it has changed since.</p>
	<div id="sign-check"><noscript><p>Checking a document needs JavaScript, because your browser reads the file itself.</p></noscript></div>
	<p class="jy-sign-check-quiet">The file stays on your device. Only its fingerprint and the seal inside it are sent here.</p>
<?php if ($certificates) { ?>
	<h2>This site's seal</h2>
	<p>Every document finished on <?php echo $e($host); ?> is sealed with the site's own certificate. A PDF reader can show you a seal's certificate. Its SHA-256 fingerprint is one of these:</p>
	<ul class="jy-sign-check-certs">
<?php foreach ($certificates as $certificate) { ?>
		<li><code><?php echo $e($certificate['fingerprint']); ?></code><br>
			<span class="jy-sign-check-quiet"><?php echo ($certificate['live'] ? 'In use' : 'No longer used') . ', valid ' . $day($certificate['from']) . ' to ' . $day($certificate['to']); ?></span></li>
<?php } ?>
	</ul>
<?php } ?>
</div>
<script src="<?php echo $asset('/plugins/sign/assets/js/sign-check.js'); ?>"></script>
<?php
$page->public_footer();
