<?php
/**
 * Entity Photos AJAX Endpoint
 *
 * Manages entity photo associations (upload, delete, reorder, update_caption).
 * Does not load or know about entity models — only manages eph_entity_photos rows.
 *
 * @version 1.3.0 - a record type nobody registered (EntityPhotoRegistry) is refused, for every action
 * @version 1.2.2 - the warning also covers sizes not made just then (the image decoder could not start): File::resize_for_upload()
 * @version 1.2.1 - the photo is named for its detected type (photo.jpg), never the browser's name: a picture named
 *                  x.pdf was kept public as a PDF
 * @version 1.2.0 - an upload that is not a plain image is refused: it makes a public file
 * @version 1.1.0 - the response carries `warning` when the photo was saved but its sizes refused
 * @version 1.0.0
 * @see /specs/pictures_refactor_spec.md
 */

header('Content-Type: application/json');

require_once(PathHelper::getIncludePath('data/files_class.php'));
require_once(PathHelper::getIncludePath('data/entity_photos_class.php'));

$session = SessionControl::get_instance();

// Require login
if (!$session->is_logged_in()) {
	http_response_code(403);
	echo json_encode(['error' => 'Permission denied']);
	exit;
}

$action = isset($_POST['action']) ? trim($_POST['action']) : '';
$entity_type = isset($_POST['entity_type']) ? trim($_POST['entity_type']) : '';
$entity_id = isset($_POST['entity_id']) ? intval($_POST['entity_id']) : 0;

if (!$entity_type || !$entity_id) {
	http_response_code(400);
	echo json_encode(['error' => 'entity_type and entity_id are required']);
	exit;
}

// Photos attach only to a record type core or an active plugin registered.
if (!EntityPhotoRegistry::has($entity_type)) {
	http_response_code(400);
	echo json_encode(['error' => 'Unknown entity_type']);
	exit;
}

/**
 * Check if current user has permission to manage this photo
 * Admin (perm >= 5), file owner, or self-service entity owner
 */
function check_photo_permission($session, $file_id = null, $entity_type = null, $entity_id = null) {
	// Admin always allowed
	if (Access::permits(Access::staffLevel(), $session)) {
		return true;
	}
	// File owner check (for delete, update_caption)
	if ($file_id) {
		$file = new File($file_id, TRUE);
		if ($file->get('fil_usr_user_id') == $session->get_user_id()) {
			return true;
		}
	}
	// Self-service: user can manage photos on their own entity
	if ($entity_type === 'user' && $entity_id == $session->get_user_id()) {
		return true;
	}
	return false;
}

switch ($action) {

	case 'upload':
		// Handle file upload and create EntityPhoto record
		if (empty($_FILES['file'])) {
			http_response_code(400);
			echo json_encode(['error' => 'No file uploaded']);
			exit;
		}

		// Check permission - admin, file owner, or self-service entity owner
		if (!check_photo_permission($session, null, $entity_type, $entity_id)) {
			http_response_code(403);
			echo json_encode(['error' => 'Permission denied']);
			exit;
		}

		$uploaded_file = $_FILES['file'];
		if (empty($uploaded_file['tmp_name']) || !is_uploaded_file($uploaded_file['tmp_name'])) {
			http_response_code(400);
			echo json_encode(['error' => 'No valid uploaded file']);
			exit;
		}

		// A photo is a picture. This upload makes a public file, so anything
		// that is not one of the plain image types is refused before it is kept:
		// judged by its bytes, never by the name or type the browser sent.
		$photo_type = File::detect_mime_file($uploaded_file['tmp_name']);
		$photo_extensions = array('image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp', 'image/avif' => 'avif');
		if (!File::is_inline_safe_type((string)$photo_type) || !isset($photo_extensions[strtolower((string)$photo_type)])) {
			http_response_code(400);
			echo json_encode(['error' => 'Please upload a JPEG, PNG, GIF, WebP or AVIF image.']);
			exit;
		}

		// Create the File through the one blob-backed ingestion path: it stages
		// the uploaded temp, dedups on content, and detects the honest MIME type
		// from the bytes (the client type is only a fallback).
		try {
			$file = File::createFromUpload(
				$uploaded_file['tmp_name'],
				// Named for what it is, not for what the browser called it: the
				// stored name's extension decides how a public file is served, and
				// a picture that calls itself x.pdf would be shown as a document.
				'photo.' . $photo_extensions[strtolower((string)$photo_type)],
				(string)$photo_type,
				$session->get_user_id(),
				// The title keeps the name the person gave it: a title names a
				// file to a reader and never decides how it is served.
				['fil_source' => File::SOURCE_ENTITY_PHOTO,
				 'fil_title' => substr(trim(str_replace(array("\r", "\n", "\0"), '', basename((string)$uploaded_file['name']))), 0, 255) ?: 'photo']
			);
		} catch (Exception $e) {
			http_response_code(500);
			echo json_encode(['error' => 'Failed to save uploaded file']);
			exit;
		}

		// Generate resized versions. A photo kept without sizes (too large to
		// decode within image_decode_max_mb, or the decoder could not run just
		// then) is still saved, and the response says so.
		$warning = $file->resize_for_upload();

		// Get next sort order
		$existing = new MultiEntityPhoto(
			['entity_type' => $entity_type, 'entity_id' => $entity_id, 'deleted' => false],
			['eph_sort_order' => 'DESC'],
			1
		);
		$existing->load();
		$next_order = 0;
		if ($existing->count() > 0) {
			$next_order = (int) $existing->get(0)->get('eph_sort_order') + 1;
		}

		// Auto-set as primary if this is the first photo for the entity
		$is_first_photo = ($existing->count() == 0);

		// Create EntityPhoto record
		try {
			$photo = new EntityPhoto(NULL);
			$photo->set('eph_entity_type', $entity_type);
			$photo->set('eph_entity_id', $entity_id);
			$photo->set('eph_fil_file_id', $file->key);
			$photo->set('eph_sort_order', $next_order);
			$photo->save();

			// If first photo, set as primary via entity model (syncs primary-photo FK).
			// Which entity types map to which model is contributed by the active
			// plugins: core registers user/mailing_list/post/page, store registers
			// product, event_manager registers event/location. The type is
			// registered: an unregistered one was refused above.
			if ($is_first_photo) {
				$map = EntityPhotoRegistry::get($entity_type);
				if ($map) {
					require_once(PathHelper::getIncludePath($map['file']));
					$entity = new $map['class']($entity_id, TRUE);
					if (method_exists($entity, 'set_primary_photo')) {
						$entity->set_primary_photo($photo->key);
					}
				}
			}

			echo json_encode([
				'success' => true,
				'warning' => $warning,
				'photo' => [
					'photo_id' => $photo->key,
					'file_id' => $file->key,
					'url' => $file->get_url('original'),
					'avatar' => $file->get_url('avatar'),
					'sort_order' => $next_order,
					'caption' => null
				]
			]);
		} catch (DisplayableUserException $e) {
			// Photo limit exceeded or duplicate
			http_response_code(400);
			echo json_encode(['error' => $e->getMessage()]);
		}
		break;

	case 'delete':
		$photo_id = isset($_POST['photo_id']) ? intval($_POST['photo_id']) : 0;
		if (!$photo_id) {
			http_response_code(400);
			echo json_encode(['error' => 'photo_id is required']);
			exit;
		}

		$photo = new EntityPhoto($photo_id, TRUE);
		if (!$photo->get('eph_entity_photo_id')) {
			http_response_code(404);
			echo json_encode(['error' => 'Photo not found']);
			exit;
		}

		// Verify it belongs to the specified entity
		if ($photo->get('eph_entity_type') !== $entity_type || $photo->get('eph_entity_id') != $entity_id) {
			http_response_code(400);
			echo json_encode(['error' => 'Photo does not belong to this entity']);
			exit;
		}

		if (!check_photo_permission($session, $photo->get('eph_fil_file_id'), $entity_type, $entity_id)) {
			http_response_code(403);
			echo json_encode(['error' => 'Permission denied']);
			exit;
		}

		$photo->soft_delete();
		echo json_encode(['success' => true]);
		break;

	case 'reorder':
		$photo_ids = isset($_POST['photo_ids']) ? $_POST['photo_ids'] : [];
		if (!is_array($photo_ids) || empty($photo_ids)) {
			http_response_code(400);
			echo json_encode(['error' => 'photo_ids array is required']);
			exit;
		}

		if (!check_photo_permission($session, null, $entity_type, $entity_id)) {
			http_response_code(403);
			echo json_encode(['error' => 'Permission denied']);
			exit;
		}

		foreach ($photo_ids as $order => $photo_id) {
			$photo = new EntityPhoto(intval($photo_id), TRUE);
			if ($photo->get('eph_entity_type') === $entity_type && $photo->get('eph_entity_id') == $entity_id) {
				$photo->set('eph_sort_order', (int) $order);
				$photo->save();
			}
		}

		echo json_encode(['success' => true]);
		break;

	case 'update_caption':
		$photo_id = isset($_POST['photo_id']) ? intval($_POST['photo_id']) : 0;
		$caption = isset($_POST['caption']) ? trim($_POST['caption']) : '';

		if (!$photo_id) {
			http_response_code(400);
			echo json_encode(['error' => 'photo_id is required']);
			exit;
		}

		$photo = new EntityPhoto($photo_id, TRUE);
		if (!$photo->get('eph_entity_photo_id')) {
			http_response_code(404);
			echo json_encode(['error' => 'Photo not found']);
			exit;
		}

		if ($photo->get('eph_entity_type') !== $entity_type || $photo->get('eph_entity_id') != $entity_id) {
			http_response_code(400);
			echo json_encode(['error' => 'Photo does not belong to this entity']);
			exit;
		}

		if (!check_photo_permission($session, $photo->get('eph_fil_file_id'), $entity_type, $entity_id)) {
			http_response_code(403);
			echo json_encode(['error' => 'Permission denied']);
			exit;
		}

		$photo->set('eph_caption', $caption);
		$photo->save();

		echo json_encode(['success' => true, 'caption' => $caption]);
		break;

	default:
		http_response_code(400);
		echo json_encode(['error' => 'Invalid action. Supported: upload, delete, reorder, update_caption']);
		break;
}
