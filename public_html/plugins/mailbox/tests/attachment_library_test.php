<?php
/** @joinery-test
 * name: mailbox_attachment_library
 * tier: db
 * env: dev-only
 * needs: []
 *
 * A mail attachment is a private file, and a person's uploaded mail archive is
 * their whole old mail. The site's file library opens a private file for staff
 * at level 6; these two are their owner's alone there, at every level, and the
 * library does not name them. The mailbox's own page gives an attachment to
 * whoever may read its message.
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/http.php');
harness_boot();
harness_http_boot($argv);

$run = bin2hex(random_bytes(3));
$holder = make_user('AtHold' . $run, 0);
$staff = array(6 => make_user('AtSix' . $run, 6), 8 => make_user('AtEight' . $run, 8), 10 => make_user('AtTen' . $run, 10));

$store = function (string $name, ?string $source, bool $private = true) use ($holder, $run): File {
	$file = File::createFromBytes('kept ' . $name . ' ' . $run, $name . '-' . $run . '.txt', 'text/plain', (int)$holder->key,
		array('fil_private' => $private, 'fil_source' => $source));
	harness_register_model('File', (int)$file->key);
	return new File((int)$file->key, TRUE);
};
$files = array(
	'a mail attachment' => $store('diagnosis', AttachmentByteCustody::FILE_SOURCE),
	'a mail archive'    => $store('oldmail', MailImportService::FILE_SOURCE),
);
$upload = $store('leaflet', File::SOURCE_USER_UPLOAD, false);
$own = $store('scan', File::SOURCE_USER_UPLOAD);

/** The session a check runs as. */
$as = function (User $user) {
	SessionControl::get_instance()->set_api_user((int)$user->key);
	return SessionControl::get_instance();
};

section('By its own address');
foreach ($files as $what => $file) {
	check($file->is_viewable($as($holder)) === true && $file->can_read($as($holder)) && $file->can_write($as($holder)), $what . ' opens for its owner');
	foreach ($staff as $level => $user) {
		check($file->is_viewable($as($user)) === false && !$file->can_read($as($user)), $what . ' does not open at level ' . $level);
		check(!$file->can_write($as($user)), 'nor may level ' . $level . ' change it, its owner or its restrictions');
	}
	check($file->can_delete($as($staff[10]), true), $what . ' can still be deleted at the level that deletes files');
	$file->set('fil_source', File::SOURCE_USER_UPLOAD);
	check(!$file->can_write($as($staff[8])), 'giving it another source in the same save changes nothing');
	$file->set('fil_source', $what === 'a mail archive' ? MailImportService::FILE_SOURCE : AttachmentByteCustody::FILE_SOURCE);
}
check($own->is_viewable($as($staff[6])) === true && $own->can_write($as($staff[8])), 'any other private file opens for staff as it did');
SessionControl::get_instance()->clear_api_user();

section('In the admin pages');
$jar = harness_jar_new('attlib');
harness_web_login($jar, $staff[6]->get('usr_email'), 'TestPassword_AtSix' . $run);
$page = function (string $url) use ($jar): array {
	$r = harness_request('GET', $url, array('jar' => $jar, 'accept' => 'text/html'));
	return array((int)$r['status'], (string)$r['body']);
};
$names = function (string $body) use ($run): array {
	return array_values(array_filter(array('diagnosis', 'oldmail', 'leaflet', 'scan'), function ($name) use ($body, $run) {
		return strpos($body, $name . '-' . $run) !== false;
	}));
};
list($status, $body) = $page('/admin/admin_files?filter=all');
check($status === 200 && $names($body) === array('leaflet', 'scan'), 'the list of all files names neither', $status . ' ' . implode(', ', $names($body)));
foreach (array(AttachmentByteCustody::FILE_SOURCE, MailImportService::FILE_SOURCE) as $source) {
	list($status, $body) = $page('/admin/admin_files?filter=src_' . $source);
	check($status === 200 && !array_intersect($names($body), array('diagnosis', 'oldmail')) && !preg_match('/(<option value="|admin_files\?filter=)src_' . $source . '"/', $body),
		'nor does asking for ' . $source . ', which is no choice there', $status . ' ' . implode(', ', $names($body)));
}
foreach ($files as $what => $file) {
	foreach (array('admin_file', 'admin_file_edit') as $address) {
		list($status, $body) = $page('/admin/' . $address . '?fil_file_id=' . $file->key);
		check(!$names($body), $address . ' does not show ' . $what, $status . ' ' . implode(', ', $names($body)));
	}
	$r = harness_request('GET', '/uploads/' . $file->get('fil_name'), array('jar' => $jar));
	check((int)$r['status'] !== 200 && strpos((string)$r['body'], 'kept ') === false, 'its address answers level 6 with nothing', (string)$r['status']);
}
$offered = MultiFile::files_to_pick()->get_file_dropdown_array();
check(isset($offered[(int)$upload->key]) && !isset($offered[(int)$own->key]) && !isset($offered[(int)$files['a mail attachment']->key]),
	'a list to add a file from offers the site\'s own files and no private one');
check(isset(MultiFile::files_to_pick((int)$own->key)->get_file_dropdown_array()[(int)$own->key]), 'and the one a record already has');

section('On the mailbox\'s own page, whoever reads the message');
$jar = harness_jar_new('attlib8');
harness_web_login($jar, $staff[8]->get('usr_email'), 'TestPassword_AtEight' . $run);
$db = DbConnector::get_instance()->get_db_link();
$domain = new InboundEmailDomain(NULL);
$domain->set('ied_domain', 'attlib-' . $run . '.example');
$domain->set('ied_is_enabled', true);
$domain->save();
harness_register_model('InboundEmailDomain', (int)$domain->key);
$alias = new InboundEmailAlias(NULL);
$alias->set('iea_ied_inbound_email_domain_id', (int)$domain->key);
$alias->set('iea_alias', 'box' . $run);
$alias->set('iea_delivery_mode', InboundEmailAlias::MODE_STORE);
$alias->set('iea_is_enabled', true);
$alias->prepare();
$alias->save();
harness_register_model('InboundEmailAlias', (int)$alias->key);
$insert = $db->prepare("INSERT INTO iem_inbound_email_messages (iem_ied_inbound_email_domain_id, iem_iea_inbound_email_alias_id,
	iem_sender, iem_recipient, iem_subject, iem_message_id_header, iem_received_time)
	VALUES (?, ?, 'from@x.example', ?, 'subj', ?, NOW()) RETURNING iem_inbound_email_message_id");
$insert->execute(array((int)$domain->key, (int)$alias->key, 'box' . $run . '@attlib-' . $run . '.example', '<attlib-' . $run . '@x>'));
$message_id = (int)$insert->fetchColumn();
harness_register_model('InboundEmailMessage', $message_id);
$att = InboundMessageAttachment::CreateEntry(array('ima_iem_inbound_email_message_id' => $message_id, 'ima_filename' => 'diagnosis.txt',
	'ima_content_type' => 'text/plain', 'ima_size_bytes' => 10, 'ima_mime_part' => '2', 'ima_encoding' => 'binary', 'ima_is_inline' => false,
	'ima_fil_file_id' => (int)$files['a mail attachment']->key));
$take = function () use ($jar, $att): array {
	$r = harness_request('GET', '/plugins/mailbox/admin/admin_mailbox_attachment?ima_inbound_message_attachment_id=' . (int)$att->key, array('jar' => $jar));
	return array((int)$r['status'], (string)$r['body']);
};
list($status, $body) = $take();
check(strpos($body, 'kept diagnosis') === false, 'staff with no part in the mailbox is refused there', (string)$status);
InboundEmailMailboxGrant::sync_for_alias((int)$alias->key, array((int)$holder->key, (int)$staff[8]->key));
list($status, $body) = $take();
check($status === 200 && $body === 'kept diagnosis ' . $run, 'staff who shares the mailbox takes it, whoever owns the file', $status . ' ' . substr($body, 0, 120));

harness_finish();
