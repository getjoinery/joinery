<?php
/**
 * SchwabOAuthProvider - Charles Schwab's Trader API sign-in.
 *
 * Shipped by this plugin, so a site without it never lists a brokerage on its
 * OAuth Providers page. The token endpoint takes the app's credentials as an
 * HTTP Basic header (OAuth2TokenBasicAuth).
 *
 * An access token lasts 30 minutes. The refresh token lasts 7 days from the
 * sign-in and refreshing does not extend it: after that the member signs in
 * again, and OAuth2Client::ensureFresh() throws OAuth2Exception with code 400
 * or 401.
 *
 * The sign-in takes no scope. What a token may do is fixed by the products the
 * app was registered for at Schwab: register it for market data only and no
 * token issued through it can place a trade.
 *
 * The settings carry the plugin's name, as a plugin's settings must. They are
 * entered on Admin, System, OAuth Providers and nowhere else.
 *
 * @version 1.0
 */

class SchwabOAuthProvider implements OAuth2Provider, OAuth2TokenBasicAuth {

    use DeclaresOAuthConfigFields;
    use DeclaresNoOAuthIdentity;

    const SETTING_CLIENT_ID     = 'joinery_markets_schwab_client_id';
    const SETTING_CLIENT_SECRET = 'joinery_markets_schwab_client_secret';

    public static function getKey(): string { return 'schwab'; }
    public static function getLabel(): string { return 'Charles Schwab'; }

    public static function configFields(): array {
        return [
            self::SETTING_CLIENT_ID => [
                'label'  => 'Charles Schwab app key',
                'secret' => false,
            ],
            self::SETTING_CLIENT_SECRET => [
                'label'  => 'Charles Schwab app secret',
                'secret' => true,
            ],
        ];
    }

    public static function configGuide(): ?array {
        return [
            'title'     => 'Register a Charles Schwab developer app',
            'url'       => 'https://developer.schwab.com/',
            'url_label' => 'Open the Schwab developer portal',
            'steps'     => [
                'Sign in to the Schwab developer portal and open Dashboard, then Create App.',
                'Choose the market data product only. An app without the trading product cannot place orders, whoever signs in through it.',
                'Paste the callback URL below, exactly.',
                'Submit the app. Schwab approves it within a few days; until then it shows as pending.',
                'Once approved, open the app and copy its app key and secret here.',
            ],
            'copy'      => [self::callbackCopyRow()],
        ];
    }

    public static function getAuthorizeEndpoint(): string {
        return 'https://api.schwabapi.com/v1/oauth/authorize';
    }

    public static function getTokenEndpoint(): string {
        return 'https://api.schwabapi.com/v1/oauth/token';
    }

    public static function getClientId(): string {
        return trim((string)Globalvars::get_instance()->get_setting(self::SETTING_CLIENT_ID, false, true));
    }

    public static function getClientSecret(): string {
        $stored = (string)Globalvars::get_instance()->get_setting(self::SETTING_CLIENT_SECRET, false, true);
        if ($stored === '') {
            return '';
        }
        return (string)((new SecretBox())->open($stored)['value'] ?? '');
    }

    public static function isConfigured(): bool {
        return self::getClientId() !== '' && self::getClientSecret() !== '';
    }

    public static function extraAuthorizeParams(array $scopes): array {
        return [];
    }
}
