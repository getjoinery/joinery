<?php
/** @joinery-test
 * name: path_helper_delete_tree
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 */
/**
 * PathHelper::deleteTree() removes a folder and everything in it, and a
 * symbolic link only ever as a link.
 *
 * A folder delete that asks is_dir() of each entry walks into a link to a
 * directory and empties what it points to: deleting a theme whose folder held
 * a link to the uploads folder would have taken the uploads. Every folder
 * delete in core goes through this one function, so this is the one place the
 * rule is pinned.
 *
 * Runs offline, no DB: it works in a scratch directory.
 * Run: php tests/unit/path_helper_delete_tree_test.php
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$scratch = harness_scratch_dir('delete_tree');
$outside = $scratch . '/outside';
$tree    = $scratch . '/tree';

mkdir($outside . '/kept_dir', 0755, true);
file_put_contents($outside . '/kept.txt', 'kept');
file_put_contents($outside . '/kept_dir/inner.txt', 'kept');

mkdir($tree . '/a/b/c', 0755, true);
file_put_contents($tree . '/top.txt', 'x');
file_put_contents($tree . '/a/b/c/deep.txt', 'x');
file_put_contents($tree . '/a/.hidden', 'x');
symlink($outside, $tree . '/link_to_dir');
symlink($outside . '/kept.txt', $tree . '/a/link_to_file');
symlink($scratch . '/nowhere', $tree . '/a/b/dangling');

section('A folder with links inside it');

check(PathHelper::deleteTree($tree) === true, 'it says nothing is left');
check(!file_exists($tree) && !is_link($tree), 'the folder is gone');
check(is_file($outside . '/kept.txt') && file_get_contents($outside . '/kept.txt') === 'kept',
	'a file a link pointed to is untouched');
check(is_file($outside . '/kept_dir/inner.txt'), 'a directory a link pointed to keeps its contents');

section('A path that is itself a link');

$link = $scratch . '/top_link';
symlink($outside, $link);
check(PathHelper::deleteTree($link) === true, 'it says nothing is left');
check(!is_link($link), 'the link is gone');
check(is_file($outside . '/kept_dir/inner.txt'), 'what it pointed to keeps its contents');

$slashed = $scratch . '/slashed_link';
symlink($outside, $slashed);
check(PathHelper::deleteTree($slashed . '/') === true && !is_link($slashed), 'a link named with a trailing slash is removed as a link');
check(is_file($outside . '/kept.txt') && is_file($outside . '/kept_dir/inner.txt'), 'and what it pointed to keeps its contents');

section('Other paths');

$file = $scratch . '/one.txt';
file_put_contents($file, 'x');
check(PathHelper::deleteTree($file) === true && !file_exists($file), 'a single file is removed');
check(PathHelper::deleteTree($scratch . '/never_was') === true, 'a path that does not exist is already gone');
check(PathHelper::deleteTree('') === false, 'an empty path is refused');
check(PathHelper::deleteTree('/') === false && PathHelper::deleteTree('//') === false, 'the filesystem root is refused');

$empty = $scratch . '/empty';
mkdir($empty);
check(PathHelper::deleteTree($empty) === true && !is_dir($empty), 'an empty folder is removed');

harness_finish();
