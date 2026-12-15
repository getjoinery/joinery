<?php
/** @joinery-admin class=config */
	
	require_once(PathHelper::getIncludePath('includes/AdminPage.php'));
	require_once(PathHelper::getIncludePath('includes/SettingsFieldRenderer.php'));
	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));

	require_once(PathHelper::getIncludePath('data/settings_class.php'));
	require_once(PathHelper::getIncludePath('data/email_templates_class.php'));

	$session = SessionControl::get_instance();

	$settings = Globalvars::get_instance();

	/**
	 * One validation row as Run All Validations shows it: the status's mark
	 * and colour, and the check's sentence (SiteValidations).
	 */
	function payment_validation_line($row) {
		if (!$row) {
			return;
		}
		$marks = array(
			'pass' => array('✓', 'green'),
			'warn' => array('⚠', '#856404'),
			'fail' => array('✗', 'red'),
			'skip' => array('•', '#666'),
		);
		list($mark, $colour) = $marks[$row['status']] ?? $marks['fail'];
		echo '<p style="color: ' . $colour . ';"><strong>' . $mark . '</strong> ' . htmlspecialchars($row['message']) . '</p>';
	}

	/**
	 * A status box's contents: the rows of these checks once Run All
	 * Validations was pressed, else the button.
	 */
	function payment_validation_status($validation_rows, array $ids) {
		if ($validation_rows === null) {
			echo '<div style="text-align: center; padding: 40px;">';
			echo '<p style="color: #666; margin-bottom: 15px;">API validation not run yet</p>';
			echo '<a href="?run_validation=1" class="btn btn-primary btn-sm">Run All Validations</a>';
			echo '</div>';
			return;
		}
		foreach ($ids as $id) {
			payment_validation_line($validation_rows[$id] ?? null);
		}
	}

	// Run All Validations: every payment check, asked once (each provider
	// call is a read; StoreValidations lists them). null until it is pressed.
	$validation_rows = null;
	if (isset($_GET['run_validation']) && $_GET['run_validation'] == '1') {
		$validation_rows = array();
		foreach (SiteValidations::check_rows(array_keys(StoreValidations::CHECKS)) as $row) {
			$validation_rows[$row['id']] = $row;
		}
	}

	if($_POST){
		// One save path for every settings page — scope, validation and
		// credential handling all come from the store's declarations in
		// plugin.json. See includes/SettingsWriter.php.
		require_once(PathHelper::getIncludePath('includes/SettingsWriter.php'));
		$write = SettingsWriter::write($_POST, array(
			'page'   => 'admin_settings_payments',
			'source' => 'store',
		));
		SettingsWriter::reportTo($write, '~/admin/admin_settings_payments~');

		LibraryFunctions::redirect('/admin/admin_settings');
	}

	$page = new AdminPage();
	$page->admin_header(	
	array(
		'menu-id'=> NULL,
		'page_title' => 'Settings',
		'readable_title' => 'Settings',
		'breadcrumbs' => array(
			'Settings'=>'', 
		),
		'session' => $session,
	)
	);	

	$pageoptions['altlinks'] = array('Public Menu'=>'/admin/admin_public_menu');
	$pageoptions['altlinks'] += array('Admin Menu'=>'/admin/admin_admin_menu'); 
	$pageoptions['altlinks'] += array('API Keys'=>'/admin/admin_api_keys'); 
	$pageoptions['altlinks'] += array('Updates'=>'/admin/admin_updates');

	$pageoptions['title'] = "Settings";
	$page->begin_box($pageoptions);

	echo AdminPage::settings_tab_menu('Payment Settings');

	$formwriter = $page->getFormWriter('form1');

		// The PayPal keys and Venmo show only while PayPal is on: show_when in
		// plugin.json, drawn as FormWriter visibility_rules.

	// Note: Validation rules moved to individual field definitions in V2

	// Note: Validation rules are now specified directly in field options (FormWriter V2)

	$formwriter->begin_form();

		if(StripeHelper::isTestMode()){
			echo '<div style="border: 3px solid red; padding: 10px; margin: 10px;">Test or debug mode is on.</div>';
		}		

		// `debug` is a core, site-wide switch — component render tracing,
		// FormWriter debug output, and the Stripe / Google Play helpers all
		// read it. This page long labelled it "Payment Debug Mode", which reads
		// as payments-only. Rendering the declared field says what it is, and
		// says it the same way wherever it appears.
		SettingsFieldRenderer::renderGroup($formwriter, 'debug', array('source' => 'core'));

		// Stripe Configuration Section
		echo '<h4>Stripe Configuration</h4>';
		
		// Stripe Live API section with two-column layout and API validation
		echo '<div class="row">';
		echo '<div class="col-md-6">';
		echo '<h5>Stripe Live API Settings</h5>';
		SettingsFieldRenderer::renderGroup($formwriter, 'stripe', array(
			'source' => 'store',
			'only'   => array('stripe_api_key', 'stripe_api_pkey'),
		));
		echo '</div>';
		echo '<div class="col-md-6">';
		echo '<h5>Live API Status</h5>';
		echo '<div style="min-height: 150px; padding: 20px; background-color: #f5f5f5; border: 1px solid #ddd; border-radius: 5px; overflow-y: auto;">';
		
		payment_validation_status($validation_rows, array('stripe.live.key', 'stripe.live.webhook'));
		
		echo '</div>';
		echo '</div>';
		echo '</div>';
		echo '<div style="margin: 50px 0;"></div>';

		// Stripe Test API section with two-column layout and API validation
		echo '<div class="row">';
		echo '<div class="col-md-6">';
		echo '<h5>Stripe Test API Settings</h5>';
		SettingsFieldRenderer::renderGroup($formwriter, 'stripe', array(
			'source' => 'store',
			'only'   => array('stripe_api_key_test', 'stripe_api_pkey_test'),
		));
		echo '</div>';
		echo '<div class="col-md-6">';
		echo '<h5>Test API Status</h5>';
		echo '<div style="min-height: 150px; padding: 20px; background-color: #f5f5f5; border: 1px solid #ddd; border-radius: 5px; overflow-y: auto;">';
		
		payment_validation_status($validation_rows, array('stripe.test.key', 'stripe.test.webhook', 'stripe.same_account'));
		
		echo '</div>';
		echo '</div>';
		echo '</div>';
		echo '<div style="margin: 50px 0;"></div>';

		// Stripe Webhook section with validation
		echo '<div class="row">';
		echo '<div class="col-md-6">';
		echo '<h5>Stripe Webhook Settings</h5>';
		SettingsFieldRenderer::renderGroup($formwriter, 'stripe', array(
			'source' => 'store',
			'only'   => array('stripe_endpoint_secret', 'store_stripe_endpoint_secret_test'),
		));
		echo '</div>';
		echo '<div class="col-md-6">';
		echo '<h5>Webhook Configuration</h5>';
		echo '<div style="min-height: 150px; padding: 20px; background-color: #f5f5f5; border: 1px solid #ddd; border-radius: 5px; overflow-y: auto;">';
		
		// Each mode has its own endpoint in Stripe, and its own signing secret
		// here; a site whose Stripe is all test mode has one endpoint, whose
		// secret is in the first field. The check needs no call to Stripe.
		payment_validation_line(SiteValidations::check_row('stripe.webhook_secrets'));
		echo '<div style="margin-top: 10px; font-size: 11px; color: #666;">';
		echo 'In the Stripe dashboard (Developers → Webhooks), make an endpoint for ' . htmlspecialchars(LibraryFunctions::get_absolute_url('/ajax/stripe_webhook'));
		echo TestMode::site_wide()
			? ' in test mode on API version 2020-08-27 with snapshot payloads, and paste its signing secret here. '
			: ' in live mode and another in test mode, each on API version 2020-08-27 with snapshot payloads, and paste each one\'s signing secret here. ';
		echo 'Events: ' . htmlspecialchars(implode(', ', StripeHelper::WEBHOOK_EVENTS)) . ' (checkout.session.completed only for the hosted checkout page). ';
		echo 'Run All Validations checks each endpoint under its key\'s status.';
		echo '</div>';
		
		echo '</div>';
		echo '</div>';
		echo '</div>';
		echo '<div style="margin: 50px 0;"></div>';
		
		// Checkout Configuration Section
		echo '<h4>Checkout Configuration</h4>';
		SettingsFieldRenderer::renderGroup($formwriter, 'storefront', array(
			'source' => 'store',
			'only'   => array('cart_intermediate_page', 'checkout_type'),
		));
		echo '<div style="margin: 50px 0;"></div>';
		
		// PayPal Configuration Section
		echo '<h4>PayPal Configuration</h4>';
		SettingsFieldRenderer::renderGroup($formwriter, 'paypal', array(
			'source' => 'store',
			'only'   => array('use_paypal_checkout', 'use_venmo_checkout'),
		));

		// PayPal Live API section with two-column layout and API validation
		echo '<div class="row">';
		echo '<div class="col-md-6">';
		echo '<h5>PayPal Live API Settings</h5>';
		SettingsFieldRenderer::renderGroup($formwriter, 'paypal', array(
			'source' => 'store',
			'only'   => array('paypal_api_key', 'paypal_api_secret'),
		));
		echo '</div>';
		echo '<div class="col-md-6">';
		echo '<h5>Live API Status</h5>';
		echo '<div style="min-height: 150px; padding: 20px; background-color: #f5f5f5; border: 1px solid #ddd; border-radius: 5px; overflow-y: auto;">';
		
		payment_validation_status($validation_rows, array('paypal.live.key'));
		
		echo '</div>';
		echo '</div>';
		echo '</div>';
		echo '<div style="margin: 50px 0;"></div>';

		// PayPal Test API section with two-column layout and API validation
		echo '<div class="row">';
		echo '<div class="col-md-6">';
		echo '<h5>PayPal Test API Settings</h5>';
		SettingsFieldRenderer::renderGroup($formwriter, 'paypal', array(
			'source' => 'store',
			'only'   => array('paypal_api_key_test', 'paypal_api_secret_test'),
		));
		echo '</div>';
		echo '<div class="col-md-6">';
		echo '<h5>Test API Status</h5>';
		echo '<div style="min-height: 150px; padding: 20px; background-color: #f5f5f5; border: 1px solid #ddd; border-radius: 5px; overflow-y: auto;">';
		
		payment_validation_status($validation_rows, array('paypal.test.key'));
		
		echo '</div>';
		echo '</div>';
		echo '</div>';
		echo '<div style="margin: 50px 0;"></div>';

	SettingsFieldRenderer::renderGroup($formwriter, 'storefront', array(
		'source' => 'store',
		'only'   => array('site_currency'),
	));

	$formwriter->submitbutton('submit_button', 'Submit');
	$formwriter->end_form();

	$page->end_box();

	$page->admin_footer();

?>