<?php
/** @joinery-test
 * name: upload_fast_path_gone_file
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [includes/RouteHelper.php]
 */
/**
 * A public upload that has just gone is answered by the normal route.
 *
 * RouteHelper::processRoutes() sends a public upload straight from
 * static_files/uploads/, before anything else loads. It finds the file with
 * realpath(), whose answer PHP remembers for realpath_cache_ttl in each web
 * server process. A file deleted or made private in that time still looks
 * present there, though there is nothing to send. The request must then go on
 * to the /uploads/* route, which says 'not found' or serves the file to the
 * people who may see it; stopping there answers with an empty page.
 *
 * Each case runs in a process of its own, on a copy of the router in a scratch
 * site. The scratch site's PathHelper.php, the first file normal routing loads,
 * says that it was reached.
 *
 * Run: php tests/unit/upload_fast_path_gone_file_test.php
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$site = harness_scratch_dir('upload_fast_path');
$uploads = $site . '/static_files/uploads';
mkdir($site . '/public_html/includes', 0755, true);
mkdir($uploads . '/thumb', 0755, true);
foreach (array('RouteHelper.php', 'ByteRange.php') as $file) {
	copy(PathHelper::getIncludePath('includes/' . $file), $site . '/public_html/includes/' . $file);
}
file_put_contents($site . '/public_html/includes/PathHelper.php', "<?php echo 'NORMAL ROUTING'; exit();\n");

// $argv: the site, the address asked for, and the file to take away after PHP
// has resolved its path ('' for none). Another process takes it away, as in
// life: PHP forgets what it remembers about a file it deletes itself.
file_put_contents($site . '/ask.php', <<<'PHP'
<?php
list(, $site, $address, $taken) = $argv;
if ($taken !== '') {
	realpath($taken);
	exec('rm -f -- ' . escapeshellarg($taken));
	fwrite(STDERR, realpath($taken) === false ? 'forgotten' : 'remembered');
}
$_SERVER['REQUEST_URI'] = $address;
$_SERVER['REQUEST_METHOD'] = 'GET';
require($site . '/public_html/includes/RouteHelper.php');
RouteHelper::processRoutes(array());
PHP
);

$ask = function ($address, $taken = '') use ($site) {
	$process = proc_open(array(PHP_BINARY, '-d', 'realpath_cache_size=4096K', '-d', 'realpath_cache_ttl=120', '-d', 'open_basedir=',
		$site . '/ask.php', $site, $address, $taken), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	$answer = array('body' => stream_get_contents($pipes[1]), 'note' => stream_get_contents($pipes[2]));
	proc_close($process);
	return $answer;
};

section('A public upload that is there is sent at once');

file_put_contents($uploads . '/here.bin', 'the bytes');
$r = $ask('/uploads/here.bin');
check($r['body'] === 'the bytes', 'the file, and nothing after it', $r['body'] . $r['note']);

section('One that has just gone is left to the normal route');

file_put_contents($uploads . '/gone.bin', 'the bytes');
$r = $ask('/uploads/gone.bin', $uploads . '/gone.bin');
check($r['note'] === 'remembered', 'PHP still remembers the path of the file that is gone', $r['note']);
check($r['body'] === 'NORMAL ROUTING', 'the request goes on, and is not answered with an empty page', $r['body']);

section('So is an address with no file behind it');

$r = $ask('/uploads/never.bin');
check($r['body'] === 'NORMAL ROUTING', 'a name that never was', $r['body'] . $r['note']);
$r = $ask('/uploads/thumb');
check($r['body'] === 'NORMAL ROUTING', 'a folder of the uploads', $r['body'] . $r['note']);

harness_finish();
