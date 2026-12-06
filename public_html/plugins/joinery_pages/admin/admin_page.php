<?php
/** @joinery-admin class=content */

	require_once(PathHelper::getIncludePath('/includes/AdminPage.php'));

	require_once(PathHelper::getIncludePath('/includes/LibraryFunctions.php'));

	require_once(PathHelper::getIncludePath('/data/users_class.php'));
	require_once(PathHelper::getIncludePath('/data/components_class.php'));
	require_once(PathHelper::getIncludePath('/includes/PhotoHelper.php'));

	$session = SessionControl::get_instance();
	$session->set_return();

	// Require page ID - redirect to list if not provided. The Actions menu's
	// buttons post it in the body; opening the page carries it in the URL.
	if (empty($_REQUEST['pag_page_id'])) {
		header("Location: /plugins/joinery_pages/admin/admin_pages");
		exit();
	}

	$page = new Page($_REQUEST['pag_page_id'], TRUE);
	$page->assert_found();

	// Every action is a POST button on this page; opening it is a GET.
	$action = LibraryFunctions::isFormSubmission() ? ($_POST['action'] ?? '') : '';

	// Handle layout save from the drag-reorder picker
	if ($action === 'save_layout') {
		$page->assert_can_write($session);
		$ids = isset($_POST['layout']) && is_array($_POST['layout'])
			? array_values(array_map('intval', $_POST['layout']))
			: [];
		$page->set('pag_component_layout', $ids);
		$page->save();
		header("Location: /plugins/joinery_pages/admin/admin_page?pag_page_id=" . $page->key);
		exit();
	}

	if($action == 'delete'){
		$page->assert_can_write($session);
		$page->soft_delete();

		header("Location: /plugins/joinery_pages/admin/admin_pages");
		exit();
	}
	else if($action == 'undelete'){
		$page->assert_can_write($session);
		$page->undelete();

		header("Location: /plugins/joinery_pages/admin/admin_pages");
		exit();
	}
	else if($action == 'remove_component'){
		// Remove a component from this page's layout (keeps the component itself)
		$page->assert_can_write($session);
		$remove_id = intval($_POST['pac_page_content_id'] ?? 0);
		$layout = $page->get_component_layout();
		$layout = array_values(array_filter($layout, function($id) use ($remove_id) {
			return (int)$id !== $remove_id;
		}));
		$page->set('pag_component_layout', $layout);
		$page->save();
		header("Location: /plugins/joinery_pages/admin/admin_page?pag_page_id=" . $page->key);
		exit();
	}
	else if($action == 'add_component'){
		// Append an existing component to this page's layout
		$page->assert_can_write($session);
		$add_id = intval($_POST['pac_page_content_id'] ?? 0);
		if ($add_id) {
			$layout = $page->get_component_layout();
			if (!in_array($add_id, array_map('intval', $layout), true)) {
				$layout[] = $add_id;
				$page->set('pag_component_layout', $layout);
				$page->save();
			}
		}
		header("Location: /plugins/joinery_pages/admin/admin_page?pag_page_id=" . $page->key);
		exit();
	}
	else if($action == 'set_primary_photo'){
		$page->assert_can_write($session);
		$page->set_primary_photo((int)$_POST['photo_id']);

		header("Location: /plugins/joinery_pages/admin/admin_page?pag_page_id=" . $page->key);
		exit();
	}
	else if($action == 'clear_primary_photo'){
		$page->assert_can_write($session);
		$page->clear_primary_photo();

		header("Location: /plugins/joinery_pages/admin/admin_page?pag_page_id=" . $page->key);
		exit();
	}

	// Build dropdown actions
	$options['altlinks'] = array('Edit Page' => '/plugins/joinery_pages/admin/admin_page_edit?pag_page_id='.$page->key);
	if(!$page->get('pag_delete_time') && $page->can_delete(SessionControl::get_instance())) {
		$options['altlinks']['Soft Delete'] = array('post' => '/plugins/joinery_pages/admin/admin_page', 'hidden' => array('action' => 'delete', 'pag_page_id' => $page->key), 'model' => $page, 'verb' => 'soft_delete');
	}
	else if($page->get('pag_delete_time') && $page->can_delete(SessionControl::get_instance())){
		$options['altlinks']['Undelete'] = array('post' => '/plugins/joinery_pages/admin/admin_page', 'hidden' => array('action' => 'undelete', 'pag_page_id' => $page->key), 'model' => $page, 'verb' => 'soft_delete');
	}
	if ($page->can_delete(SessionControl::get_instance(), true) && PublicPageBase::may_open('/plugins/joinery_pages/admin/admin_page_permanent_delete')) {
		$options['altlinks'] += array('Permanent Delete' => '/plugins/joinery_pages/admin/admin_page_permanent_delete?pag_page_id='.$page->key);
	}

	// Build dropdown button from altlinks
	$dropdown_button = '';
	if (!empty($options['altlinks'])) {
		$dropdown_button = '<div class="dropdown">';
		$dropdown_button .= '<button class="btn btn-soft-default btn-sm dropdown-toggle" type="button" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">Actions</button>';
		$dropdown_button .= '<div class="dropdown-menu dropdown-menu-end py-0">';
		foreach ($options['altlinks'] as $label => $entry) {
			$is_danger = strpos($label, 'Delete') !== false;
			$dropdown_button .= AdminPage::renderActionEntry($label, $entry, 'dropdown-item' . ($is_danger ? ' text-danger' : ''));
		}
		$dropdown_button .= '</div>';
		$dropdown_button .= '</div>';
	}

	// Load the layout and its components for the picker
	$layout = $page->get_component_layout();
	$layout_components = [];
	if (!empty($layout)) {
		$dblink = DbConnector::get_instance()->get_db_link();
		$placeholders = implode(',', array_fill(0, count($layout), '?'));
		$sql = 'SELECT * FROM pac_page_contents
				WHERE pac_page_content_id IN (' . $placeholders . ')
				  AND pac_delete_time IS NULL';
		$q = $dblink->prepare($sql);
		$q->execute(array_map('intval', $layout));
		$rows = $q->fetchAll(PDO::FETCH_ASSOC);
		$fields = array_keys(PageContent::$field_specifications);
		$by_id = [];
		foreach ($rows as $row) {
			$component = new PageContent($row['pac_page_content_id']);
			$component->load_from_data($row, $fields);
			$by_id[(int)$row['pac_page_content_id']] = $component;
		}
		foreach ($layout as $pac_id) {
			$pac_id = (int)$pac_id;
			if (isset($by_id[$pac_id])) {
				$layout_components[] = $by_id[$pac_id];
			}
		}
	}

	// What in this page's content the site's browser policy will stop (a
	// pasted script, or a form sending to an address the site does not allow).
	$content_problems = [];
	foreach ($layout_components as $component) {
		$problems = ContentScriptCheck::problems($component->script_check_html());
		if ($problems) {
			$content_problems[] = array('component' => $component, 'problems' => $problems);
		}
	}

	// Components available to add (not already in this page's layout)
	$available_components_ms = new MultiPageContent(
		['components_only' => true, 'deleted' => false],
		['pac_title' => 'ASC']
	);
	$available_components_ms->load();
	$layout_ids = array_map('intval', $layout);
	$available_components = [];
	foreach ($available_components_ms as $comp) {
		if (!in_array((int)$comp->key, $layout_ids, true)) {
			$loc = $comp->get('pac_location_name');
			$available_components[(int)$comp->key] = $comp->get('pac_title') ?: ($loc ? '(' . $loc . ')' : '#' . $comp->key);
		}
	}

	// Component types for the primary "add" dropdown
	$component_types_ms = new MultiComponent(['deleted' => false, 'active' => true], ['com_title' => 'ASC']);
	$component_types_ms->load();

	$paget = new AdminPage();
	$paget->admin_header(
	array(
		'menu-id'=> 'pages',
		'page_title' => 'Page',
		'readable_title' => $page->get('pag_title'),
		'breadcrumbs' => array(
			'Pages'=>'/plugins/joinery_pages/admin/admin_pages',
			$page->get('pag_title')=>'',
		),
		'session' => $session,
		'no_page_card' => true,
		'header_action' => $dropdown_button,
	)
	);
	?>

	<!-- Page Information Card -->
	<div class="card mb-3">
		<div class="card-header bg-body-tertiary">
			<h5 class="mb-0">Page Information</h5>
		</div>
		<div class="card-body">
			<table class="table table-borderless mb-0" style="font-size: 0.875rem;">
				<tbody>
					<tr>
						<td class="p-1 text-800 fw-semi-bold" style="width: 180px;">Title</td>
						<td class="p-1 text-600"><?php echo htmlspecialchars($page->get('pag_title')); ?></td>
					</tr>
					<tr>
						<td class="p-1 text-800 fw-semi-bold">Link</td>
						<td class="p-1 text-600"><a href="<?php echo htmlspecialchars($page->get_url()); ?>" target="_blank"><?php echo htmlspecialchars(LibraryFunctions::get_absolute_url($page->get_url())); ?></a></td>
					</tr>
					<tr>
						<td class="p-1 text-800 fw-semi-bold">Created</td>
						<td class="p-1 text-600"><?php echo $page->get_local('pag_create_time', 'M j, Y g:i A T'); ?></td>
					</tr>
					<tr>
						<td class="p-1 text-800 fw-semi-bold">Status</td>
						<td class="p-1">
							<?php if($page->get('pag_delete_time')): ?>
								<span class="badge badge-danger">Deleted at <?php echo $page->get_local('pag_delete_time'); ?></span>
							<?php elseif($page->get('pag_published_time')): ?>
								<span class="badge badge-subtle-success">Published</span>
							<?php else: ?>
								<span class="badge badge-subtle-secondary">Unpublished</span>
							<?php endif; ?>
						</td>
					</tr>
					<?php if($page->get('pag_published_time')): ?>
					<tr>
						<td class="p-1 text-800 fw-semi-bold">Published</td>
						<td class="p-1 text-600"><?php echo $page->get_local('pag_published_time', 'M j, Y g:i A T'); ?></td>
					</tr>
					<?php endif; ?>
					<?php if($page->get('pag_last_edit_time')): ?>
					<tr>
						<td class="p-1 text-800 fw-semi-bold">Last Edited</td>
						<td class="p-1 text-600"><?php echo $page->get_local('pag_last_edit_time', 'M j, Y g:i A T'); ?></td>
					</tr>
					<?php endif; ?>
				</tbody>
			</table>
		</div>
	</div>

	<?php if (!empty($content_problems)): ?>
	<div class="alert alert-warning">
		<strong>Part of this page will not work for visitors.</strong>
		<?php foreach ($content_problems as $cp):
			$c = $cp['component'];
			$name = $c->get('pac_title') ?: ($c->get('pac_location_name') ?: '#' . $c->key); ?>
		<div class="mt-2">In <a href="/plugins/joinery_pages/admin/admin_component_edit?pac_page_content_id=<?php echo (int)$c->key; ?>&amp;pag_page_id=<?php echo (int)$page->key; ?>"><?php echo htmlspecialchars($name); ?></a>:
			<ul class="mb-0">
			<?php foreach ($cp['problems'] as $problem): ?>
				<li><?php echo htmlspecialchars($problem); ?></li>
			<?php endforeach; ?>
			</ul>
		</div>
		<?php endforeach; ?>
	</div>
	<?php endif; ?>

	<!-- Page Layout: drag-reorder picker over pag_component_layout -->
	<div class="card mb-3">
		<div class="card-header bg-body-tertiary d-flex justify-content-between align-items-center">
			<h5 class="mb-0">Page Layout</h5>
			<a href="/plugins/joinery_pages/admin/admin_component_edit?pag_page_id=<?php echo (int)$page->key; ?>" class="btn btn-sm btn-outline-primary">New Component</a>
		</div>
		<div class="card-body">
			<?php // The order inputs join this form by its id (form="layoutForm"), so each
			      // row's Remove button can be a form of its own: a form inside a form is
			      // dropped by the browser, and Remove then posted the whole layout. ?>
			<form method="post" id="layoutForm">
				<input type="hidden" name="action" value="save_layout">
			</form>
				<ul id="layoutList" class="list-group mb-3">
					<?php if (empty($layout_components)): ?>
						<li class="list-group-item text-muted text-center py-3" id="layoutEmpty">
							No components in the layout. Add one below.
						</li>
					<?php else: foreach ($layout_components as $component): ?>
						<li class="list-group-item d-flex justify-content-between align-items-center" data-id="<?php echo (int)$component->key; ?>">
							<span>
								<span class="drag-handle me-2" style="cursor:move;">&#x2630;</span>
								<?php
								$comp_type = $component->get_component_type();
								$type_label = $comp_type ? $comp_type->get('com_title') : 'Unknown';
								$title = $component->get('pac_title') ?: '(untitled)';
								?>
								<a href="/plugins/joinery_pages/admin/admin_component_edit?pac_page_content_id=<?php echo (int)$component->key; ?>&pag_page_id=<?php echo (int)$page->key; ?>"><?php echo htmlspecialchars($title); ?></a>
								<small class="text-muted ms-2">&middot; <?php echo htmlspecialchars($type_label); ?></small>
							</span>
							<span>
								<input type="hidden" name="layout[]" form="layoutForm" value="<?php echo (int)$component->key; ?>">
								<?php
								echo AdminPage::action_button('Remove', '', [
									'hidden' => ['action' => 'remove_component', 'pac_page_content_id' => $component->key, 'pag_page_id' => $page->key],
									'model'  => $page,
									'verb'   => 'write',
									'confirm' => 'Remove this component from the page layout? (The component itself is not deleted.)',
									'class'  => 'btn btn-sm btn-outline-danger',
								]);
								?>
							</span>
						</li>
					<?php endforeach; endif; ?>
				</ul>
				<?php if (!empty($layout_components)): ?>
					<button type="submit" form="layoutForm" class="btn btn-primary btn-sm">Save Order</button>
				<?php endif; ?>

			<?php if (empty($layout_components)): ?>
			<hr>

			<!-- Primary: create a new component instance of a chosen type -->
			<?php
			$type_options = ['' => '-- Select component type --'];
			foreach ($component_types_ms as $type) {
				$type_options[(int)$type->key] = $type->get('com_title');
			}
			$add_type_fw = $paget->getFormWriter('form_add_component_type', [
				'method' => 'GET',
				'action' => '/plugins/joinery_pages/admin/admin_component_edit',
			]);
			echo '<div class="d-flex justify-content-center"><div style="max-width:480px;width:100%;">';
			$add_type_fw->begin_form();
			$add_type_fw->hiddeninput('pag_page_id', '', ['value' => (int)$page->key]);
			$add_type_fw->dropinput('component_type', 'Component Type', [
				'options'  => $type_options,
				'required' => true,
			]);
			$add_type_fw->submitbutton('btn_add_type', 'Add Component');
			$add_type_fw->end_form();
			echo '</div></div>';
			?>

			<!-- Secondary: add an existing component instance -->
			<?php if (!empty($available_components)): ?>
			<div class="mt-2 text-center">
				<a href="#" class="small text-muted" id="toggleAddExisting">Add existing component</a>
				<div id="addExistingSection" style="display:none;" class="mt-2">
					<form method="post">
						<input type="hidden" name="action" value="add_component">
						<div class="row g-2">
							<div class="col-md-8">
								<select name="pac_page_content_id" class="form-select form-select-sm" required>
									<option value="">-- Select existing component --</option>
									<?php foreach ($available_components as $id => $label): ?>
										<option value="<?php echo (int)$id; ?>"><?php echo htmlspecialchars($label); ?></option>
									<?php endforeach; ?>
								</select>
							</div>
							<div class="col-md-4">
								<button type="submit" class="btn btn-sm btn-outline-secondary w-100">Add to Layout</button>
							</div>
						</div>
					</form>
				</div>
			</div>
			<?php endif; ?>

			<?php endif; // empty($layout_components) ?>
		</div>
	</div>

	<?php
	// Page Photos Card
	$page_photos = $page->get_photos();
	$photo_editable = !$page->get('pag_delete_time') && $page->can_write(SessionControl::get_instance());
	PhotoHelper::render_photo_card('grid', 'page', $page->key, $page_photos, [
		'set_primary_url' => '/plugins/joinery_pages/admin/admin_page?pag_page_id=' . $page->key,
		'card_title' => 'Page Photos',
		'editable' => $photo_editable,
		'primary_file_id' => $page->get('pag_fil_file_id'),
	]);
	?>

	<?php if($photo_editable): ?>
	<?php PhotoHelper::render_photo_scripts('grid', 'page', $page->key, [
		'set_primary_url' => '/plugins/joinery_pages/admin/admin_page?pag_page_id=' . $page->key,
		'confirm_delete_msg' => 'Remove this photo from this page?',
	]); ?>
	<?php endif; ?>

	<?php
	// A/B Testing Panel — only renders if Page has opted into the framework
	if (!empty(Page::$ab_testable)) {
		AbTestVersionsPanel::render('Page', $page->key);
	}
	?>

	<!-- Page Preview Card (Full Width) -->
	<div class="card mt-3">
		<div class="card-header bg-body-tertiary">
			<h5 class="mb-0">Page Preview</h5>
		</div>
		<div class="card-body p-0">
			<iframe src="<?php echo htmlspecialchars($page->get_url()); ?>" width="100%" height="650" style="border:none;"></iframe>
		</div>
	</div>

	<?php echo PageScript::src('plugins/joinery_pages/assets/js/admin-page-edit.js'); ?>

	<?php

	$paget->admin_footer();
?>
