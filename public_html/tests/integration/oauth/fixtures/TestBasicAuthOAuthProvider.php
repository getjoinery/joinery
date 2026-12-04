<?php
/**
 * TestBasicAuthOAuthProvider - the stub provider, declaring that its token
 * endpoint takes the app credentials as an HTTP Basic header (key: 'test_basic').
 *
 * Everything else is TestOAuthProvider's. Loaded only by the test bootstrap.
 *
 * @version 1.0
 */

require_once(__DIR__ . '/TestOAuthProvider.php');

class TestBasicAuthOAuthProvider extends TestOAuthProvider implements OAuth2TokenBasicAuth {
    public static function getKey(): string { return 'test_basic'; }
    public static function getLabel(): string { return 'Test (mock, Basic header)'; }
}
