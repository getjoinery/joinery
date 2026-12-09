<?php
/** @joinery-admin class=personal */

	require_once(PathHelper::getIncludePath('includes/AdminPage.php'));

	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));

	require_once(PathHelper::getIncludePath('data/files_class.php'));

	$session = SessionControl::get_instance();

	// CRITICAL: Check edit_primary_key_value (form submission) first, fallback to GET
	if (isset($_POST['edit_primary_key_value'])) {
		$file = new File($_POST['edit_primary_key_value'], TRUE);
		$file->assert_found();
	} elseif (isset($_GET['fil_file_id'])) {
		$file = new File($_GET['fil_file_id'], TRUE);
		$file->assert_found();
	} else {
		echo 'Must pass a file';
		exit();
	}

	if($_POST){

		AccessFields::apply($file, 'fil', $_POST);

		$editable_fields = array('fil_description', 'fil_title');

		foreach($editable_fields as $field) {
			$file->set($field, $_POST[$field]);
		}

		$file->prepare();
		$file->save();
		$file->load();
		// Uploaded here with its restrictions to come: announced once it is
		// saved public (File::announce_upload() sends it once).
		$file->announce_upload();

		LibraryFunctions::redirect('/admin/admin_file?fil_file_id='.$file->key);
		return;
	}

	$page = new AdminPage();
	$page->admin_header(
	array(
		'menu-id'=> 'files-parent',
		'page_title' => 'File Edit',
		'readable_title' => 'File Edit',
		'breadcrumbs' => NULL,
		'session' => $session,
	)
	);

	$pageoptions['title'] = 'File Edit: '.$file->get('fil_title');
	$page->begin_box($pageoptions);

	// Editing an existing file
	$formwriter = $page->getFormWriter('form1', [
		'model' => $file,
		'edit_primary_key_value' => $file->key
	]);
	$formwriter->begin_form();

	$formwriter->textinput('fil_title', 'File title');

	$formwriter->textbox('fil_description', 'File Description', [
		'htmlmode' => 'no'
	]);

	AccessFields::draw($formwriter, $file, 'fil', 'file');

	if($file->is_image()){
	/*
		echo $formwriter->checkboxinput("Include this image in the gallery", "fil_gal_gallery_id", "checkbox", "left", $file->get('fil_gal_gallery_id'), 1, "");
		*/
	}

	$formwriter->submitbutton('btn_submit', 'Submit');
	$formwriter->end_form();

$page->end_box();
	$page->admin_footer();

?>
