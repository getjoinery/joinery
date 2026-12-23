<?php
/** @joinery-test
 * name: persona_hidden_post
 * tier: test-db
 * env: dev-only
 * needs: [test-db]
 */
/**
 * A post the owner hid stays hidden.
 *
 * The service's key for a post can change shape between two reads, and the
 * fetch then knows the post by its author and words, or by an image. It has to
 * know a hidden post the same way, or the post comes back as a new one.
 *
 * Run: php plugins/persona_browser/tests/hidden_post_test.php
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();
require_once(PathHelper::getIncludePath('plugins/persona_browser/tasks/FetchFeedTask.php'));

$persona = 'harness-' . substr(bin2hex(random_bytes(4)), 0, 8);
$words = 'The bakery on the corner opens again on Monday, with the old ovens and new owners.';

function php_post(string $persona, string $key, string $author, string $message, array $media, bool $hidden): PersonaFeedItem {
	$row = new PersonaFeedItem(NULL);
	$row->set('pfi_owner_user_id', PersonaFeedItem::OWNER_INSTANCE);
	$row->set('pfi_persona', $persona);
	$row->set('pfi_dedup_key', $key);
	$row->set('pfi_author', $author);
	$row->set('pfi_message', $message);
	$row->set('pfi_media', json_encode($media));
	$row->set('pfi_first_seen_time', gmdate('Y-m-d H:i:s'));
	$row->save();
	harness_register_row('pfi_persona_feed_items', 'pfi_persona_feed_item_id', (int)$row->key);
	if ($hidden) $row->soft_delete();
	return $row;
}

$find = function (string $key, string $author, string $message, array $media) use ($persona): ?int {
	$row = (new ReflectionMethod('FetchFeedTask', 'findStored'))->invoke(null, $persona,
		array('dedup_key' => $key, 'author' => $author, 'message' => $message, 'media' => $media));
	return $row === null ? null : (int)$row->key;
};

$hidden = php_post($persona, 'hash:1', 'Ann Baker', $words, array(), true);
$photo  = php_post($persona, 'photo:1', 'Bo Lens', '', array('abc123.jpg'), true);

section('The same post under another key');
check($find('hash:1', 'Ann Baker', $words, array()) === (int)$hidden->key, 'its own key finds the hidden post');
check($find('post:9', 'Ann Baker', $words, array()) === (int)$hidden->key, 'so do its author and words when the key changed');
check($find('post:10', 'Bo Lens', '', array('abc123.jpg')) === (int)$photo->key, 'and its author and image');

section('What is not that post');
check($find('post:11', 'Cy Other', $words, array()) === null, 'someone else\'s post with the same words is new');
check($find('post:12', 'Ann Baker', 'Something else entirely, written on another day about another matter.', array()) === null,
	'and so is the author\'s next one');

section('A post both hidden once and showing');
$showing = php_post($persona, 'post:9', 'Ann Baker', $words, array(), false);
check($find('post:13', 'Ann Baker', $words, array()) === (int)$showing->key, 'the one showing is the one brought up to date');

harness_finish();
