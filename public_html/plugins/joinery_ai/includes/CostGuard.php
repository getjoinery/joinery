<?php
require_once(PathHelper::getIncludePath('plugins/joinery_ai/data/recipes_class.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/data/recipe_runs_class.php'));

class CapExceededException extends Exception {
    /** @var string  Which cap fired: 'recipe_monthly' or 'global_monthly'. */
    public $which;
    public function __construct(string $which, string $message) {
        $this->which = $which;
        parent::__construct($message);
    }
}

/**
 * Token-budget enforcement for the recipe runner.
 *
 * Two caps are checked, both per calendar month (UTC):
 *   - per-recipe via rcp_monthly_token_cap
 *   - plugin-wide via joinery_ai_global_monthly_token_cap setting
 *
 * Both are deliberately coarse — token count, not dollars; calendar-month
 * buckets, not rolling windows. The point is a hard ceiling that prevents
 * runaway spend, not precise reporting.
 *
 * 80% soft alert: when usage on either cap crosses 80% during a check, send
 * a one-shot email to the recipe owner. Tracked via a stg_settings row
 * keyed to the calendar month (e.g. joinery_ai_alert_2026_04_recipe_42).
 *
 * The plugin-wide ceiling is the one cost concern shared across surfaces, so
 * it is also exposed standalone via enforceGlobalCap() — no Recipe, no owner
 * email — for the interactive chat to call before each turn. Its month total
 * (globalUsedThisMonth) unions recipe-run and chat-message token usage, and
 * whatever registered usage counters report (registerUsageCounter), so the
 * cap is meaningful regardless of which surface spent the tokens. The
 * per-recipe caps and the 80% soft-alert emails stay recipe-only and live in
 * check($recipe).
 */
class CostGuard {

    /**
     * Token spend outside joinery_ai's own tables that counts toward the
     * plugin-wide monthly ceiling: name => fn(string $month_start_utc): int,
     * returning the cost-bearing tokens spent since then. Another plugin that
     * calls a model through the resolver (Server Manager's incident analysis)
     * declares one in its plugin.json, so the ceiling holds whichever surface
     * spent the tokens:
     *
     *   "contracts": { "joinery_ai.usage_counter": [
     *       { "name": "incident_analysis", "class": "IncidentAnalyst", "method": "usage_since" } ] }
     *
     * registerUsageCounter() names one in code (a test's stand-in; it holds
     * its name over a declared counter).
     *
     * @var array<string, callable>
     */
    private static $usage_counters = [];

    public static function registerUsageCounter(string $name, callable $counter): void {
        self::$usage_counters[$name] = $counter;
    }

    /**
     * Enforce only the plugin-wide monthly ceiling, without a Recipe. Throws
     * CapExceededException('global_monthly', …) when this month's combined
     * recipe + chat token usage is at or above the cap; returns silently
     * otherwise (and when the cap is unset/zero). No soft-alert email — the
     * interactive caller surfaces the throw to the admin inline.
     */
    public static function enforceGlobalCap(): void {
        $cap = (int)Globalvars::get_instance()->get_setting('joinery_ai_global_monthly_token_cap');
        if ($cap <= 0) return;
        $used = self::globalUsedThisMonth();
        if ($used >= $cap) {
            throw new CapExceededException(
                'global_monthly',
                "monthly_token_cap reached: $used >= $cap. "
                    . 'Joinery AI plugin total for this month (' . self::pct($used, $cap) . '%).'
            );
        }
    }

    /**
     * Throws CapExceededException if either cap is at or above 100%. Returns
     * silently otherwise. Side effect: may queue a soft-alert email if usage
     * just crossed 80% of either cap.
     */
    public static function check(Recipe $recipe): void {
        $month = gmdate('Y_m');
        $month_start = gmdate('Y-m-01 00:00:00');

        // Per-recipe cap.
        $recipe_cap = (int)$recipe->get('rcp_monthly_token_cap');
        if ($recipe_cap > 0) {
            $recipe_used = self::tokensUsedSince($month_start, (int)$recipe->key);
            self::evaluateCap(
                $recipe, $recipe_used, $recipe_cap, $month,
                'recipe_monthly',
                "joinery_ai_alert_{$month}_recipe_" . (int)$recipe->key,
                "Recipe '" . $recipe->get('rcp_name') . "' has used "
                    . $recipe_used . ' of ' . $recipe_cap . ' tokens this month '
                    . '(' . self::pct($recipe_used, $recipe_cap) . '%).'
            );
        }

        // Global cap across the whole plugin (recipes + chat).
        $settings = Globalvars::get_instance();
        $global_cap = (int)$settings->get_setting('joinery_ai_global_monthly_token_cap');
        if ($global_cap > 0) {
            $global_used = self::globalUsedThisMonth();
            self::evaluateCap(
                $recipe, $global_used, $global_cap, $month,
                'global_monthly',
                "joinery_ai_alert_{$month}_global",
                'Joinery AI plugin total: '
                    . $global_used . ' of ' . $global_cap . ' tokens used this month '
                    . '(' . self::pct($global_used, $global_cap) . '%).'
            );
        }
    }

    /**
     * Throw if usage >= cap; soft-alert if usage >= 80% and no alert sent
     * yet this month for this cap.
     */
    private static function evaluateCap(
        Recipe $recipe, int $used, int $cap, string $month,
        string $which, string $alert_setting_key, string $context_msg
    ): void {
        if ($used >= $cap) {
            throw new CapExceededException(
                $which,
                "monthly_token_cap reached: $used >= $cap. $context_msg"
            );
        }

        if ($used >= (int)($cap * 0.8) && !self::alertAlreadySent($alert_setting_key)) {
            self::sendSoftAlert($recipe, $context_msg, $alert_setting_key);
        }
    }

    /**
     * Plugin-wide token usage for the current UTC calendar month, summing
     * BOTH surfaces: recipe runs (rcr_recipe_runs) and chat assistant turns
     * (aim_conversation_messages). Either table may not exist yet on a fresh
     * install, so each SUM is guarded independently — a missing table
     * contributes zero rather than fataling the cap check.
     */
    private static function globalUsedThisMonth(): int {
        $month_start = gmdate('Y-m-01 00:00:00');
        $db = DbConnector::get_instance()->get_db_link();

        $recipe_used = self::tokensUsedSince($month_start, null);

        $chat_used = 0;
        try {
            $q = $db->prepare(
                // Every token a turn processed, cached ones included; like the
                // recipe sum, a turn on a model that costs nothing does not
                // count (rows from before the cost was recorded still do).
                "SELECT COALESCE(SUM(aim_input_tokens + aim_output_tokens
                                     + aim_cache_read_tokens + aim_cache_write_tokens), 0)
                 FROM aim_conversation_messages
                 WHERE aim_create_time >= ?
                   AND COALESCE(aim_cost_estimate, 1) > 0
                   AND aim_delete_time IS NULL"
            );
            $q->execute([$month_start]);
            $chat_used = (int)$q->fetchColumn();
        } catch (Throwable $e) {
            error_log('[joinery_ai CostGuard] chat token sum skipped: ' . $e->getMessage());
        }

        $other_used = 0;
        foreach (self::usageCounters() as $name => $counter) {
            try {
                $other_used += (int)call_user_func($counter, $month_start);
            } catch (Throwable $e) {
                error_log('[joinery_ai CostGuard] usage counter ' . $name . ' skipped: ' . $e->getMessage());
            }
        }

        return $recipe_used + $chat_used + $other_used;
    }

    /**
     * Every usage counter by name: those registered in code, then those the
     * active plugins declare. A declared counter that cannot be called is
     * logged and left out, and with the active plugins unreadable there are
     * none, so the total can run low; only a contract that is not declared
     * throws.
     *
     * @return array<string, callable>
     */
    private static function usageCounters(): array {
        $counters = self::$usage_counters;
        foreach (PluginContracts::entries('joinery_ai.usage_counter') as $entry) {
            if (isset($counters[$entry['name']])) continue;
            $counter = PluginContracts::callableOf($entry);
            if ($counter !== null) {
                $counters[$entry['name']] = $counter;
            }
        }
        return $counters;
    }

    private static function tokensUsedSince(string $since_utc, ?int $recipe_id): int {
        $db = DbConnector::get_instance()->get_db_link();
        // Only usage that COST something counts. These caps exist to stop
        // runaway spending, and a model running on the operator's own hardware
        // spends nothing — a local model declares no cost in the catalog, so
        // its runs record rcr_cost_estimate = 0 and are excluded here
        // (specs/in_window_deferred_work.md § Token caps have to stop counting
        // free work). Cost is the right signal rather than the trust class,
        // which is about where content may travel: Fireworks is trusted AND
        // paid, and must keep counting.
        $sql = "SELECT COALESCE(SUM(rcr_input_tokens + rcr_output_tokens
                                    + rcr_cache_read_tokens + rcr_cache_write_tokens), 0)
                FROM rcr_recipe_runs
                WHERE rcr_started_time >= ?
                  AND rcr_status IN (?, ?, ?, ?)
                  AND COALESCE(rcr_cost_estimate, 0) > 0
                  AND rcr_delete_time IS NULL";
        $params = [$since_utc, RecipeRun::STATUS_SUCCESS, RecipeRun::STATUS_FAILED,
                   RecipeRun::STATUS_TIMEOUT, RecipeRun::STATUS_RUNNING];
        if ($recipe_id !== null) {
            $sql .= ' AND rcr_rcp_recipe_id = ?';
            $params[] = $recipe_id;
        }
        $q = $db->prepare($sql);
        $q->execute($params);
        return (int)$q->fetchColumn();
    }

    private static function alertAlreadySent(string $setting_key): bool {
        $settings = Globalvars::get_instance();
        return (bool)$settings->get_setting($setting_key);
    }

    /**
     * Insert a stg_settings row to mark the alert as sent for this month, then
     * dispatch the email. The flag is per-month so the alert recurs on the
     * first crossing each calendar month rather than once forever.
     */
    private static function sendSoftAlert(Recipe $recipe, string $msg, string $setting_key): void {
        try {
            $db = DbConnector::get_instance()->get_db_link();
            $q = $db->prepare(
                "INSERT INTO stg_settings (stg_name, stg_value, stg_create_time)
                 VALUES (?, '1', NOW() AT TIME ZONE 'UTC')
                 ON CONFLICT (stg_name) DO UPDATE SET stg_value = '1'"
            );
            $q->execute([$setting_key]);
        } catch (Exception $e) {
            error_log('[joinery_ai CostGuard] Failed to set alert flag: ' . $e->getMessage());
        }

        try {
            self::deliverEmail($recipe, 'Joinery AI: 80% of monthly token cap reached', $msg);
        } catch (Exception $e) {
            error_log('[joinery_ai CostGuard] Failed to send 80% alert email: ' . $e->getMessage());
        }
    }

    private static function deliverEmail(Recipe $recipe, string $subject, string $body): void {
        $owner_id = (int)$recipe->get('rcp_owner_user_id');
        if ($owner_id <= 0) return;

        require_once(PathHelper::getIncludePath('data/users_class.php'));
        require_once(PathHelper::getIncludePath('includes/EmailMessage.php'));
        require_once(PathHelper::getIncludePath('includes/EmailSender.php'));

        $user = new User($owner_id, true);
        $to = $recipe->get('rcp_delivery_email') ?: $user->get('usr_email');
        if (!$to) return;

        // Content-free: every caller builds the body from token counts, caps and
        // fixed prose. Nothing here is derived from what a run read, so a cost
        // alert still goes out from a run that touched protected mail.
        (new EmailSender())->send(EmailMessage::create($to, $subject, $body), true, null,
            EmailSender::EGRESS_CONTENT_FREE);
    }

    private static function pct(int $used, int $cap): int {
        if ($cap <= 0) return 0;
        return (int)round($used / $cap * 100);
    }

}
