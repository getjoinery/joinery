<?php
/**
 * ProfileDashboardRegistry + value objects
 *
 * The member profile page and the native-app dashboard summary show sections
 * like recent orders, active subscriptions, upcoming events, and pending
 * surveys. Which sections exist depends on which plugins are active, so each
 * contributor names a provider that, given the user, returns a section (or
 * null to contribute nothing this request). A plugin declares each provider in
 * plugin.json under contracts.profile_dashboard_section
 * ({ "id": "recent_orders", "class": "StoreDashboard", "method": "recentOrders" }):
 * a public static method taking the User. The web profile view and the
 * dashboard API both iterate the registry; core keeps building the user card,
 * conversations, mailing lists and notifications directly.
 *
 * @version 1.2.0 - a plugin's providers are declared in plugin.json (PluginContracts); register() is for tests
 * @version 1.0.0
 * @version 1.1.0 - an item's native payload may be a plain string
 */

/** A stat card: a single headline number for a section. */
class ProfileDashboardStat {
    public string $key;
    public string $label;
    public int $count;
    public ?string $link;

    public function __construct(string $key, string $label, int $count, ?string $link = null) {
        $this->key   = $key;
        $this->label = $label;
        $this->count = $count;
        $this->link  = $link;
    }
}

/**
 * One row within a section. `data` is the raw native-app payload for this
 * item: an object, or a plain string where the apps read a list of strings.
 */
class ProfileDashboardItem {
    public array|string $data;
    public string $title;
    public ?string $subtitle;
    public ?string $meta;   // may contain safe HTML
    public ?string $badge;
    public ?string $url;

    public function __construct(array|string $data, string $title, ?string $subtitle = null, ?string $meta = null, ?string $badge = null, ?string $url = null) {
        $this->data     = $data;
        $this->title    = $title;
        $this->subtitle = $subtitle;
        $this->meta     = $meta;
        $this->badge    = $badge;
        $this->url      = $url;
    }
}

/** A dashboard section: a titled group of items with an optional stat + "view all" link. */
class ProfileDashboardSection {
    public string $id;
    public string $title;
    public ?string $view_all_url;
    public ?ProfileDashboardStat $stat;
    /** @var ProfileDashboardItem[] */
    public array $items;
    /**
     * Web-only: what the card shows when it has no items. When null (default),
     * an empty section renders NO card at all (the section's stat still feeds the
     * stat grid). When a string, the card renders with that message. The native
     * dashboard ignores this — it always serializes items + stat.
     */
    public ?string $empty_message;

    public function __construct(string $id, string $title, ?string $view_all_url = null, ?ProfileDashboardStat $stat = null, array $items = [], ?string $empty_message = null) {
        $this->id            = $id;
        $this->title         = $title;
        $this->view_all_url  = $view_all_url;
        $this->stat          = $stat;
        $this->items         = $items;
        $this->empty_message = $empty_message;
    }
}

class ProfileDashboardRegistry {

    /** @var array<string,callable> id => function(User $user): ?ProfileDashboardSection, registered in code */
    private static $providers = [];

    /** @var array<string,true> declared providers already reported as not callable, once per process */
    private static $reported = [];

    /**
     * Register a section provider in code: a test's stand-in. A plugin
     * declares its providers in plugin.json and never calls this.
     * Idempotent (last-wins by id).
     */
    public static function register(string $id, callable $provider): void {
        self::$providers[$id] = $provider;
    }

    /**
     * Every provider by id: those registered in code, then those the active
     * plugins declare, in active-plugin order and each plugin's listed order.
     *
     * @return array<string,callable>
     */
    public static function providers(): array {
        $providers = self::$providers;
        foreach (PluginContracts::entries('profile_dashboard_section') as $entry) {
            if (isset($providers[$entry['id']])) {
                continue;
            }
            $callable = [$entry['class'], $entry['method']];
            if (!is_callable($callable)) {
                $key = $entry['class'] . '::' . $entry['method'];
                if (!isset(self::$reported[$key])) {
                    self::$reported[$key] = true;
                    error_log("[ProfileDashboardRegistry] section '{$entry['id']}' of plugin '{$entry['_plugin']}': {$key} is not a public static method; left out.");
                }
                continue;
            }
            $providers[$entry['id']] = $callable;
        }
        return $providers;
    }

    /**
     * All non-null sections for a user, in provider order.
     *
     * @return ProfileDashboardSection[]
     */
    public static function sections(User $user): array {
        $out = [];
        foreach (self::providers() as $provider) {
            $section = $provider($user);
            if ($section !== null) {
                $out[] = $section;
            }
        }
        return $out;
    }

    /** Clear what was registered in code (tests only). */
    public static function resetCache(): void {
        self::$providers = [];
    }
}
