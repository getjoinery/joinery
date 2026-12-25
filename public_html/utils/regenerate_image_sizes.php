<?php
/**
 * Regenerate Image Sizes Utility
 *
 * Iterates all image files and generates resized versions for all
 * registered sizes from ImageSizeRegistry. Safe to run multiple times.
 *
 * Usage: php utils/regenerate_image_sizes.php
 * Or with the button on the admin Utilities page, for a site with few pictures:
 * a web request ends at PHP's time limit, and each run starts from the first one.
 *
 * @version 1.2.0 - from the web it needs the Utilities page's level and its button (a POST)
 * @version 1.1.0 - clears a blob's recorded refusal before trying, and counts the ones refused again
 * @version 1.0.0
 */

// Bootstrap the application
require_once(__DIR__ . '/../includes/PathHelper.php');

require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
$settings = Globalvars::get_instance();

require_once(PathHelper::getIncludePath('includes/ImageSizeRegistry.php'));
require_once(PathHelper::getIncludePath('data/files_class.php'));

// Check if running from CLI or web
$is_cli = (php_sapi_name() === 'cli');

if (!$is_cli) {
	// Web mode - require admin login
	$session = SessionControl::get_instance();
	if (!$session->is_logged_in() || !Access::decide(8, $session)) {
		http_response_code(403);
		echo "Permission denied. Admin access required.";
		exit;
	}
	// A button on the Utilities page (POST), never a link: a link is a GET any
	// other site can make the browser follow.
	if (!LibraryFunctions::isFormSubmission()) {
		http_response_code(405);
		echo "<p>Run this with its button on the <a href='/admin/admin_utilities'>Utilities</a> page.</p>";
		exit;
	}
	echo "<pre>";
}

function output($message, $is_cli = false) {
	echo $message . ($is_cli ? "\n" : "<br>\n");
	if (!$is_cli) {
		ob_flush();
		flush();
	}
}

output("=== Image Size Regeneration Utility ===", $is_cli);
output("", $is_cli);

// Show registered sizes
$sizes = ImageSizeRegistry::get_sizes();
output("Registered sizes:", $is_cli);
foreach ($sizes as $key => $config) {
	$crop_text = $config['crop'] ? 'crop' : 'fit';
	output("  - {$key}: {$config['width']}x{$config['height']} ({$crop_text}, quality: {$config['quality']})", $is_cli);
}
output("", $is_cli);

// Note: resize subdirectories are created automatically by File::resize()
// based on where each file actually lives (uploads/ or static_files/uploads/)

// Get all image files
$files = new MultiFile(
	['picture' => true, 'deleted' => false],
	['fil_file_id' => 'ASC']
);
$total = $files->count_all();
output("Found {$total} image files to process.", $is_cli);
output("", $is_cli);

if ($total == 0) {
	output("No images to process. Done.", $is_cli);
	exit;
}

$processed = 0;
$errors = 0;
$refused = 0;

// Process in batches to avoid memory issues
$batch_size = 50;
$offset = 0;

while ($offset < $total) {
	$batch = new MultiFile(
		['picture' => true, 'deleted' => false],
		['fil_file_id' => 'ASC'],
		$batch_size,
		$offset
	);
	$batch->load();

	foreach ($batch as $file) {
		$processed++;
		$file_name = $file->get('fil_name');

		output("[{$processed}/{$total}] Processing: {$file_name}", $is_cli);

		// resize() is driver-aware — it handles both local and cloud-stored
		// rows internally. No path probing needed; if bytes are missing or
		// undecodable, the driver / GD surfaces an exception we count. A blob
		// whose last decode the ceiling refused is tried again here — this is
		// the retry after a raised image_decode_max_mb — and counted when it
		// is refused again.
		try {
			$blob = $file->_blob();
			if ($blob && $blob->key) {
				$blob->clear_variant_refusal();
			}
			$file->resize('all');
			if ($blob && $blob->key && $blob->is_variant_refused()) {
				output("  REFUSED: " . $blob->variant_refusal(), $is_cli);
				$refused++;
			}
		} catch (Exception $e) {
			output("  ERROR: " . $e->getMessage(), $is_cli);
			$errors++;
		}
	}

	$offset += $batch_size;
}

output("", $is_cli);
output("=== Complete ===", $is_cli);
output("Processed: {$processed} files", $is_cli);
output("Errors: {$errors}", $is_cli);
output("Refused (over image_decode_max_mb): {$refused}", $is_cli);

if (!$is_cli) {
	echo "</pre>";
}
