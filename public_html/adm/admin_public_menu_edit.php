<?php
/** @joinery-admin class=config */

	require_once(PathHelper::getIncludePath('/includes/AdminPage.php'));

	require_once(PathHelper::getIncludePath('/includes/LibraryFunctions.php'));

	require_once(PathHelper::getIncludePath('/data/public_menus_class.php'));

	$session = SessionControl::get_instance();

	// CRITICAL: Check edit_primary_key_value (form submission) first, fallback to GET
	if (isset($_POST['edit_primary_key_value'])) {
		$public_menu = new PublicMenu($_POST['edit_primary_key_value'], TRUE);
		$public_menu->assert_found();
	} elseif (isset($_GET['pmu_public_menu_id'])) {
		$public_menu = new PublicMenu($_GET['pmu_public_menu_id'], TRUE);
		$public_menu->assert_found();
	} else {
		$public_menu = new PublicMenu(NULL);
	}

	$error = '';
	if($_POST){
		$public_menu->set('pmu_name', trim($_POST['pmu_name'] ?? ''));
		$public_menu->set('pmu_parent_menu_id', (int)($_POST['pmu_parent_menu_id'] ?? 0));
		$public_menu->set('pmu_order', (int)($_POST['pmu_order'] ?? 0));

		// A refused link comes back in the form as it was typed.
		$public_menu->set('pmu_link', !empty($_POST['pmu_link_choose']) ? $_POST['pmu_link_choose'] : trim($_POST['pmu_link'] ?? ''));
		if($public_menu->get('pmu_name') === ''){
			$error = 'Enter a menu name.';
		}
		elseif($public_menu->get('pmu_link') === ''){
			$error = 'Choose a page from the list, or type in a link.';
		}
		else{
			// A chosen page is checked like a typed one: what is sent need not be on the list.
			try {
				$public_menu->set('pmu_link', PublicMenu::clean_link($public_menu->get('pmu_link')));
			}
			catch (PublicMenuException $e) {
				$error = $e->getMessage();
			}
		}

		if($error === ''){
			$public_menu->prepare();
			$public_menu->save();
			LibraryFunctions::redirect('/admin/admin_public_menu');
			return;
		}
	}

	$page = new AdminPage();
	$page->admin_header(
	array(
		'menu-id'=> NULL,
		'breadcrumbs' => array(
			'PublicMenus'=>'/admin/admin_public_menu',
			'New Public Menu' => '',
		),
		'session' => $session,
	)
	);

	$pageoptions['title'] = "New Public Menu";
	$page->begin_box($pageoptions);

	if ($error !== '') {
		echo '<div class="alert alert-danger" role="alert">' . htmlspecialchars($error) . '</div>';
	}

	// Editing an existing public menu
	$formwriter = $page->getFormWriter('form1', [
		'model' => $public_menu,
		'edit_primary_key_value' => $public_menu->key
	]);

	$formwriter->begin_form();

	$formwriter->textinput('pmu_name', 'Menu name', [
		'validation' => ['required' => true]
	]);

	// Pages the active plugins offer for linking (Joinery Pages: its pages).
	$link_choices = array();
	foreach (SiteLinkRegistry::links('menu_link') as $link) {
		$link_choices[$link['url']] = $link['label'];
	}
	if ($link_choices) {
		$optionvals = array('' => '-- None --') + $link_choices;
		$formwriter->dropinput("pmu_link_choose", "Link existing page", [
			'options' => $optionvals,
			'value' => $error !== '' ? ($_POST['pmu_link_choose'] ?? '') : '',
			'visibility_rules' => [
				'' => ['show' => ['pmu_link'], 'hide' => []],
				'default' => ['show' => [], 'hide' => ['pmu_link']]
			]
		]);
	}

	$formwriter->textinput('pmu_link', $link_choices ? 'Or type in a link' : 'Link', [
		'helptext' => 'A page on this site, such as /about, or a full address starting with https://.',
		'validation' => false  // Disable auto-validation - handled server-side since this field is conditionally shown
	]);

	$menulist = new MultiPublicMenu(
		array('has_no_parent_menu_id'=>true),
		NULL,		//SORT BY => DIRECTION
		NULL,  //NUM PER PAGE
		NULL);  //OFFSET
	$menulist->load();
	$optionvals = array('' => '-- None (Top Level) --') + $menulist->get_dropdown_array();
	$formwriter->dropinput("pmu_parent_menu_id", "Parent Menu", [
		'options' => $optionvals
	]);

	$formwriter->textinput('pmu_order', 'Order');

	$formwriter->submitbutton('btn_submit', 'Submit');
	$formwriter->end_form();

	$page->end_box();

	$page->admin_footer();

?>
