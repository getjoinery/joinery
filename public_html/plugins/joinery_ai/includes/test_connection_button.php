<?php
/**
 * "Test it" button for the AI assistant — proves the endpoint this install
 * would actually reach for answers a one-token message, via the
 * joinery_ai/test_connection API action. Shared by the setup wizard's AI step
 * and the Plugin Settings page fragment (settings_actions.php).
 *
 * The action is owner-only and reads only saved settings, so the button
 * renders only at permission 10 and only once some endpoint is configured —
 * before that there is nothing to test.
 *
 * @version 1.4 - own machine counts as configured once it has an address: Test asks the server first
 * @version 1.3 - configured means any catalog endpoint has its key (or model names) set
 * @version 1.2 - a site with hosted AI credit can test it too
 * @version 1.1 - the button's script is assets/js/test-connection.js (no inline script)
 * @version 1.0
 */

// Configured: some endpoint in the catalog has its key filled in, or own
// machine has an address (Test asks that server for its models first).
// Read from the settings alone - no probe on page view.
$ai_test_settings = Globalvars::get_instance();
$ai_test_configured = AiLocalModels::baseUrl() !== '';
try {
	foreach (AiEndpointRegistry::endpoints() as $ai_test_endpoint) {
		$ai_test_name = (string)($ai_test_endpoint['api_key_setting'] ?? '');
		if ($ai_test_name !== '' && (string)$ai_test_settings->get_setting($ai_test_name) !== '') {
			$ai_test_configured = true;
		}
	}
} catch (AiCatalogException $e) {
	$ai_test_configured = false;
}

if ($ai_test_configured && Access::permits(10)) { ?>
	<button type="button" class="btn btn-secondary" id="joinery-ai-test">Test it</button>
	<span class="jy-muted" id="joinery-ai-test-result"></span>
	<?php echo PageScript::src('plugins/joinery_ai/assets/js/test-connection.js'); ?>
<?php } ?>
