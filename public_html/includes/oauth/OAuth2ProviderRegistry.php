<?php
/**
 * OAuth2ProviderRegistry - Discovers OAuth2 provider classes by interface.
 *
 * Mirrors InboundProviderRegistry: require_once every file in core
 * includes/oauth/providers/ and in each active plugin's
 * includes/oauth_providers/, then walk get_declared_classes() for anything
 * implementing OAuth2Provider, keyed by getKey(). Because discovery is
 * interface-based, a test fixture provider already required by a test bootstrap
 * is discovered too (call reset() to force a re-scan).
 *
 * A plugin ships a provider when the service belongs to that plugin's feature
 * alone, so a site without the plugin never lists it. The plugin paths are
 * scanned the way OAuth2ConsumerRegistry scans includes/oauth_consumers/.
 *
 * @version 1.1 - an active plugin's includes/oauth_providers/ is scanned too
 * @version 1.0
 */

require_once(PathHelper::getIncludePath('includes/oauth/OAuth2Provider.php'));
require_once(PathHelper::getIncludePath('includes/SecretBox.php'));

class OAuth2ProviderRegistry {

    /** @var array<string,string>|null Cached key => class map. */
    private static $providers = null;

    /** All discovered providers as [key => class]. */
    public static function all(): array {
        if (self::$providers !== null) {
            return self::$providers;
        }

        $dirs = [PathHelper::getIncludePath('includes/oauth/providers/')];

        try {
            foreach (PluginHelper::getActivePlugins() as $name => $plugin) {
                $dirs[] = PathHelper::getIncludePath('plugins/' . $name . '/includes/oauth_providers/');
            }
        } catch (Throwable $e) {
            error_log('OAuth2ProviderRegistry: error enumerating active plugins: ' . $e->getMessage());
        }

        foreach ($dirs as $dir) {
            if (is_dir($dir)) {
                foreach (glob($dir . '*.php') as $file) {
                    require_once($file);
                }
            }
        }

        self::$providers = [];
        foreach (get_declared_classes() as $class) {
            if (in_array('OAuth2Provider', class_implements($class) ?: [], true)) {
                $key = $class::getKey();
                if ($key !== '') {
                    self::$providers[$key] = $class;
                }
            }
        }

        return self::$providers;
    }

    /** Provider class-string for a key, or null. */
    public static function get(string $key): ?string {
        $providers = self::all();
        return $providers[$key] ?? null;
    }

    /** Only providers whose client id + secret are present. */
    public static function configured(): array {
        $out = [];
        foreach (self::all() as $key => $class) {
            if ($class::isConfigured()) {
                $out[$key] = $class;
            }
        }
        return $out;
    }

    /** Test/dev helper: forget cached discovery so a re-scan picks up new classes. */
    public static function reset(): void {
        self::$providers = null;
    }
}
