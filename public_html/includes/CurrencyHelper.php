<?php
/**
 * CurrencyHelper
 *
 * The platform currency-symbol map. Given a currency code (the value stored in
 * the `site_currency` setting, an ISO code such as `usd`/`eur`), it returns the
 * display symbol used throughout price rendering.
 *
 * This is a core helper: core analytics (attribution revenue) and the store both
 * consume it. It carries no dependency on any model or setting, and degrades to
 * the dollar sign when the code is unknown or unset — so a store-less install,
 * which has no `site_currency` setting at all, still renders sensibly.
 *
 * @version 1.1.0 - money() and money_text(): an amount with its currency, as HTML and as plain text; from_minor() and
 *                  has_no_minor_unit(): a payment provider's amounts, whole units in a currency without cents
 * @version 1.0.0
 */
class CurrencyHelper {

    /** @var array<string,string> lowercase ISO code => HTML symbol */
    private static $symbols = array(
        'usd' => '$',
        'eur' => '&euro;',
    );

    /**
     * Return the display symbol for a currency code. Case-insensitive; unknown or
     * empty codes fall back to '$'.
     */
    public static function symbol($code): string {
        $key = strtolower((string)$code);
        return self::$symbols[$key] ?? '$';
    }

    /**
     * An amount with its currency, as HTML: '$1,025.50', '&euro;25.50'. A
     * currency with no symbol here is named ('GBP 25.50'), never shown as
     * dollars, and one without cents has none ('JPY 2,500'). An empty code is
     * the dollar's, as in symbol().
     */
    public static function money($amount, $code): string {
        $key = strtolower(trim((string)$code));
        $prefix = ($key === '' || isset(self::$symbols[$key])) ? self::symbol($key) : htmlspecialchars(strtoupper($key)) . ' ';
        return $prefix . number_format((float)$amount, self::has_no_minor_unit($key) ? 0 : 2);
    }

    /** money() as plain text, for a form label, an email subject or anything its reader escapes. */
    public static function money_text($amount, $code): string {
        return html_entity_decode(self::money($amount, $code), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** symbol() as plain text. */
    public static function symbol_text($code): string {
        return html_entity_decode(self::symbol($code), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** A payment provider's amount, in the currency's smallest unit, as the main unit: 2550 is 25.50 dollars and 2550 yen. */
    public static function from_minor($minor, $code): float {
        return self::has_no_minor_unit($code) ? (float)$minor : (int)$minor / 100;
    }

    /** Whether a currency has no cents, so Stripe gives and takes its amounts in whole units. */
    public static function has_no_minor_unit($code): bool {
        return in_array(strtolower(trim((string)$code)), array('bif', 'clp', 'djf', 'gnf', 'jpy', 'kmf', 'krw', 'mga', 'pyg',
            'rwf', 'ugx', 'vnd', 'vuv', 'xaf', 'xof', 'xpf'), true);
    }

    /**
     * The full code => symbol map (lowercase keys).
     *
     * @return array<string,string>
     */
    public static function all(): array {
        return self::$symbols;
    }
}
