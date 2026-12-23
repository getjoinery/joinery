<?php
/**
 * Payment Settings: saves the form, and runs the payment checks when asked.
 *
 * @version 1.1 - a refused save draws the form again with what was typed
 * @version 1.0
 */
function admin_settings_payments_logic(array $input): LogicResult {
	if (LibraryFunctions::isFormSubmission()) {
		// One save path for every settings page — scope, validation and
		// credential handling all come from the store's declarations in
		// plugin.json. See includes/SettingsWriter.php.
		$write = SettingsWriter::write($_POST, array(
			'page'   => 'admin_settings_payments',
			'source' => 'store',
		));
		SettingsWriter::reportTo($write, '~/admin/admin_settings_payments~');

		// What was not saved is told on this page, so that is where the admin
		// goes while there is anything to tell. A refused save is answered
		// here and now: only this request still holds what was typed.
		if (empty($write['errors'])) {
			return LogicResult::redirect(!empty($write['vault_blocked']) || !empty($write['refused'])
				? '/plugins/store/admin/admin_settings_payments' : '/admin/admin_settings');
		}
	}

	// Run All Validations: every payment check, asked once (each provider
	// call is a read; StoreValidations lists them). null until it is pressed.
	$validation_rows = null;
	if (isset($input['run_validation']) && $input['run_validation'] == '1') {
		$validation_rows = array();
		foreach (SiteValidations::check_rows(array_keys(StoreValidations::CHECKS)) as $row) {
			$validation_rows[$row['id']] = $row;
		}
	}

	return LogicResult::render(array(
		'session'         => SessionControl::get_instance(),
		'validation_rows' => $validation_rows,
	));
}
