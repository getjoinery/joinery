<?php
/** @joinery-test
 * name: class_map_settled_tree
 * tier: safe
 * env: any
 * needs: []
 */
/**
 * The class map is cached with a fingerprint of the tree's file times, which
 * have one-second grain. A map built while a file is still being written in
 * the same second would miss that file's class and still match every later
 * check, so a map built from a tree written to in the last two seconds is
 * never cached (ClassAutoloader::stampIsSettled(), seen 2026-12-10 on
 * localdev: a new class did not resolve until the map was flushed).
 *
 * Run: php tests/unit/class_map_settled_tree_test.php
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

section('A fingerprint is trusted only when no file was written while the tree was scanned');

$start = 2000000000;
$st = function (int $newest) { return '812:' . $newest . ':99'; };
check(ClassAutoloader::stampIsSettled($st($start - 2), $start, $start), 'newest write two seconds before the scan: settled');
check(!ClassAutoloader::stampIsSettled($st($start - 1), $start, $start), 'newest write a second before the scan: not settled');
check(!ClassAutoloader::stampIsSettled($st($start), $start, $start), 'newest write as the scan began: not settled');
check(!ClassAutoloader::stampIsSettled($st($start - 1), $start, $start + 5), 'a scan that took five seconds still counts from its start');
check(!ClassAutoloader::stampIsSettled($st($start + 4), $start, $start + 5), 'a write during a long scan: not settled');
check(ClassAutoloader::stampIsSettled($st($start + 3600), $start, $start), 'a file dated an hour ahead is no write in progress: settled');
check(!ClassAutoloader::stampIsSettled('', $start, $start) && !ClassAutoloader::stampIsSettled('1:2', $start, $start), 'a stamp of another shape is never settled');

section('rebuild() writes the cache only for a settled tree');

$src = (string)file_get_contents(PathHelper::getIncludePath('includes/ClassAutoloader.php'));
$start = strpos($src, 'public static function rebuild()');
$body = $start === false ? '' : substr($src, $start, (int)strpos($src, "\n\t}\n", $start) - $start);
$guard = strpos($body, 'if (!self::stampIsSettled(self::$stamp, $started))');
$write = strpos($body, 'self::cache_write(self::payload())');
check($guard !== false && $write !== false && $guard < $write, 'the settled check comes before the cache write');

section('A map built now still answers this process');

check(is_array(ClassAutoloader::rebuild()) && class_exists('PathHelper') && class_exists('Product'), 'classes resolve after a rebuild');

harness_finish();
