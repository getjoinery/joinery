<?php
/**
 * Joinery Sign bootstrap - the plugin's declared load point (the `bootstrap`
 * key in plugin.json), loaded once per request by PluginBootstraps whenever a
 * registry needs the plugin's callbacks.
 *
 * It registers the upload purpose a sender's PDF arrives under, over the
 * platform's resumable chunked upload. The upload lands as a File only level
 * 8 can open; sign/request_create then reads it, stores the normalized copy,
 * and puts the upload in the trash.
 *
 * @version 1.0.0
 */

UploadPurposeRegistry::register(Sign::UPLOAD_PURPOSE, array(
	'source' => Sign::FILE_SOURCE,
	'label'  => 'document to be signed',

	'max_bytes' => PdfWriter::MAX_SOURCE_BYTES,

	// Not the platform's private flag: a private file opens for its owner at
	// any level and for staff from 6. With a minimum level and no private
	// flag, the only test is the session's level.
	'restrictions' => array('fil_private' => false, 'fil_min_permission' => Sign::SENDER_LEVEL),

	// The hook is handed a user id only. The level asked is the session's: a
	// lowered or log-in-as session answers for what it is now.
	'authorize' => function (int $user_id, array $input): ?string {
		try {
			Sign::requireSender();
		} catch (SignRefusal $e) {
			return $e->getMessage();
		}
		if (strtolower(pathinfo((string)($input['name'] ?? ''), PATHINFO_EXTENSION)) !== 'pdf') {
			return 'Only a PDF can be sent for signature.';
		}
		return null;
	},
));
