<?php
/**
 * AbstractProductRequirement
 *
 * Base class for all product requirements. Subclasses override the methods they need.
 * Also serves as the registry — maintains a static map of class_name => file_path.
 *
 * The store's own classes are registered at the bottom of this file and of
 * their own files. Another plugin offers a requirement by declaring its class
 * in its plugin.json, under the contract the store owns:
 *
 *   "contracts": { "store.checkout_requirement": [ { "class": "NewsletterSignupRequirement" } ] }
 *
 * @version 2.4 - another plugin's requirement class is declared in plugin.json (contract store.checkout_requirement)
 * @version 2.3 - get_script_files() names the files a requirement's fields need; get_javascript() (inline) is gone
 * @version 2.2 - purchase_path_heading(): a requirement may put a heading above the cart and checkout
 * @version 2.1 - extra_cart_lines(): a requirement may contribute a server-priced companion line
 */
abstract class AbstractProductRequirement {

    /** @var array Configuration from pri_config JSON */
    protected $config;

    /** @var string Human-readable label — override via const LABEL in subclasses */
    const LABEL = 'Requirement';

    // ─── Registry ────────────────────────────────────────────────────

    /** @var array Map of class_name => file_path */
    private static $registry = [];

    const CONTRACT = 'store.checkout_requirement';

    /** @var array<string,bool> declared class => whether it can stand as a requirement, asked once per process */
    private static $usable = [];

    /**
     * The requirement classes other plugins declare: class_name => null (the
     * class resolves by name). One that does not extend this class is left out.
     */
    private static function declared(): array {
        $out = [];
        try {
            foreach (PluginContracts::entries(self::CONTRACT) as $entry) {
                $class = $entry['class'];
                if (!isset(self::$usable[$class])) {
                    // Asked once per class: a subclass of this one that can be made.
                    self::$usable[$class] = class_exists($class) && is_subclass_of($class, __CLASS__)
                        && (new \ReflectionClass($class))->isInstantiable();
                    if (!self::$usable[$class]) {
                        error_log("[AbstractProductRequirement] plugin '{$entry['_plugin']}': '{$class}' is not a requirement class that can be made; left out.");
                    }
                }
                if (self::$usable[$class]) {
                    $out[$class] = null;
                }
            }
        } catch (\Throwable $e) {
            // A checkout page reads this: it goes on with the store's own.
            error_log('[AbstractProductRequirement] declared requirements could not be read: ' . $e->getMessage());
        }
        return $out;
    }

    /**
     * Register a requirement class in code.
     * Called at the bottom of this file and of the store's own requirement files.
     *
     * @param string $class_name
     * @param string $file_path Absolute path to the class file
     */
    public static function register($class_name, $file_path) {
        self::$registry[$class_name] = $file_path;
    }

    /**
     * Check if a requirement class is registered.
     */
    public static function has($class_name) {
        return isset(self::$registry[$class_name]) || array_key_exists($class_name, self::declared());
    }

    /**
     * Get all requirement class names: those registered in code, then the declared ones.
     * @return array Map of class_name => file_path (null for a declared class, which resolves by name)
     */
    public static function getAll() {
        return self::$registry + self::declared();
    }

    /**
     * Create an instance of a requirement class with the given config.
     *
     * @param string $class_name
     * @param array $config Config from pri_config JSON
     * @return AbstractProductRequirement
     */
    public static function createInstance($class_name, array $config = []) {
        if (!self::has($class_name)) {
            throw new Exception("Requirement class '$class_name' not found in registry.");
        }

        if (isset(self::$registry[$class_name]) && !class_exists($class_name, false)) {
            require_once(self::$registry[$class_name]);
        }

        return new $class_name($config);
    }

    /**
     * Get all requirement instances for a product, ordered by pri_order.
     *
     * @param int $product_id
     * @return AbstractProductRequirement[]
     */
    public static function getProductRequirements($product_id) {
        require_once(PathHelper::getIncludePath('plugins/store/data/product_requirement_instances_class.php'));

        $requirements = [];

        $instances = new MultiProductRequirementInstance(
            ['product_id' => $product_id, 'deleted' => false],
            ['pri_order' => 'ASC']
        );
        $instances->load();

        foreach ($instances as $pri) {
            $class_name = $pri->get('pri_class_name');
            $config = json_decode((string)$pri->get('pri_config'), true) ?: [];

            if (self::has($class_name)) {
                $requirements[] = self::createInstance($class_name, $config);
            } else {
                error_log("AbstractProductRequirement: Unknown requirement class '$class_name' for product $product_id");
            }
        }

        return $requirements;
    }

    /**
     * Get all available requirements grouped for the admin UI.
     *
     * @return array ['system' => [class_name => label, ...], 'questions' => [question_id => title, ...]]
     */
    public static function getGrouped() {
        $system = [];
        $questions = [];

        foreach (self::getAll() as $class_name => $file_path) {
            if ($class_name === 'QuestionRequirement') {
                continue;
            }

            // A declared class has no path: it resolves by name.
            if ($file_path !== null && !class_exists($class_name, false)) {
                require_once($file_path);
            }
            $system[$class_name] = defined("$class_name::LABEL") ? $class_name::LABEL : $class_name;
        }

        // Questions come from the database
        require_once(PathHelper::getIncludePath('data/questions_class.php'));
        $all_questions = new MultiQuestion(['deleted' => false, 'published' => true]);
        $all_questions->load();

        foreach ($all_questions as $question) {
            $questions[$question->key] = $question->get('qst_question');
        }

        return [
            'system' => $system,
            'questions' => $questions,
        ];
    }

    // ─── Instance methods (defaults — subclasses override as needed) ─

    public function __construct(array $config = []) {
        $this->config = $config;
    }

    public function get_label() {
        return static::LABEL;
    }

    /** Return form group for card-based layout: 'info', 'address', or 'questions'. */
    public function getFormGroup() { return 'info'; }

    /** Render form fields for this requirement. */
    public function render_fields($formwriter, $product, $existing_data = []) {}

    /** Validate submitted data. Return array of error strings (empty = valid). */
    public function validate($post_data, $product) { return []; }

    /** Process submitted data. Return [data_array, display_array]. */
    public function process($post_data, $product, $order_detail, $user) { return [[], []]; }

    /** Return data for admin/report display. */
    public function get_display_data($order_detail, $user) { return []; }

    /**
     * Extra cart lines this requirement contributes, from the buyer's own
     * validated answers. Called after validate_form() succeeds, with the
     * merged form data process() produced.
     *
     * The scope is deliberately narrow: a requirement may add a companion
     * product line whose price it derives SERVER-SIDE from those answers. It
     * is not a way to discount or surcharge the product it is attached to,
     * not a fees engine (every contributed line is a real product with a real
     * version, visible in orders, reports and refunds), and never buyer-priced
     * — the line's form data is constructed here, never taken from the POST.
     *
     * A separate line rather than a price fold-in because a line carries its
     * own product version and therefore its own recurrence: a one-time charge
     * folded into a subscription line would bill again every cycle.
     *
     * MUST be deterministic for identical form data: editing a cart item
     * finds the lines it previously contributed by recomputing them from the
     * old answers, so a requirement that varied its output for the same input
     * would strand its own stale line in the cart.
     *
     * @return array of ['product_id' => int, 'form_data' => array]
     */
    public function extra_cart_lines($form_data, $product) { return []; }

    /**
     * HTML this line puts above the cart and checkout pages while it is in the
     * cart, from the buyer's own answers: a step strip for a product bought at
     * the end of a longer path, say. The same string from two lines shows once.
     * Built server-side and already escaped; '' for none.
     */
    public function purchase_path_heading($form_data, $product): string { return ''; }

    /** Does this requirement affect pricing? */
    public function affects_pricing(): bool { return false; }

    /** Get modified price (only called if affects_pricing() is true). */
    public function get_modified_price($post_data, $product, $base_price) { return $base_price; }

    /** Client-side validation rules for JoineryValidation. */
    public function get_validation_info() { return null; }

    /**
     * Script files the requirement's fields need, as paths from the site root
     * (e.g. 'plugins/store/assets/js/address-requirement.js'). Loaded once per
     * page by src: a page runs no inline script.
     *
     * @return string[]
     */
    public function get_script_files(): array { return array(); }

    /** Post-purchase hook — called after successful payment. */
    public function post_purchase($data, $order_item, $user, $order) {}
}

// ─── Core requirement class registration ─────────────────────────────
$req_dir = __DIR__ . '/';
AbstractProductRequirement::register('FullNameRequirement', $req_dir . 'FullNameRequirement.php');
AbstractProductRequirement::register('EmailRequirement', $req_dir . 'EmailRequirement.php');
AbstractProductRequirement::register('PhoneNumberRequirement', $req_dir . 'PhoneNumberRequirement.php');
AbstractProductRequirement::register('DOBRequirement', $req_dir . 'DOBRequirement.php');
AbstractProductRequirement::register('AddressRequirement', $req_dir . 'AddressRequirement.php');
AbstractProductRequirement::register('UserPriceRequirement', $req_dir . 'UserPriceRequirement.php');
AbstractProductRequirement::register('QuestionRequirement', $req_dir . 'QuestionRequirement.php');
