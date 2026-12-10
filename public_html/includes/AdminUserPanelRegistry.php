<?php
/**
 * AdminUserPanelRegistry + AdminUserPanel
 *
 * The admin user-detail page shows panels of related records — orders,
 * subscriptions, event registrations — each of which belongs to a plugin. A
 * provider contributes one panel: it renders its section for a given user and
 * handles its own POST actions. Core keeps the identity/tier/groups panels
 * inline; a plugin declares the rest in plugin.json under
 * contracts.admin_user_panel ({ "class": "OrdersPanel" }).
 *
 * The user page is the 'user' case of AdminEntityPanelRegistry, which holds
 * the panels.
 *
 * @version 1.2.0 - a plugin's panels are declared in plugin.json; register() is for tests
 * @version 1.1.0 - panels are held by AdminEntityPanelRegistry under 'user'
 * @version 1.0.0
 */

interface AdminUserPanel {
    /** Stable id for this panel. */
    public function id(): string;
    /**
     * Render the panel HTML for a user. Build via output buffering if using
     * the AdminPage table API. $context carries the page-level list state the
     * hosting page derived once (admin_user_logic): `show_all` (bool),
     * `list_limit` (int|null — null means unlimited), `show_all_url`
     * (?string). Panels read these instead of the request superglobals so all
     * panels paginate consistently.
     */
    public function render(User $user, AdminPage $page, array $context = []): string;
    /** POST action names this panel handles. */
    public function actions(): array;
    /** Handle one of this panel's POST actions; returns a LogicResult (typically a redirect). */
    public function handle(string $action, User $user, array $input): LogicResult;
}

class AdminUserPanelRegistry {

    /** Register a panel in code: a test's stand-in. Idempotent (last-wins by id). */
    public static function register(AdminUserPanel $panel): void {
        AdminEntityPanelRegistry::register('user', $panel);
    }

    /** All user panels: those registered in code, then the declared ones. */
    public static function panels(): array {
        return AdminEntityPanelRegistry::panels('user');
    }

    /**
     * Dispatch a POST to whichever panel owns $input['action'].
     * Returns the panel's LogicResult, or null if no panel claims the action.
     */
    public static function handlePost(User $user, array $input): ?LogicResult {
        return AdminEntityPanelRegistry::handlePost('user', $user, $input);
    }

    /** Clear the registry (tests only). */
    public static function resetCache(): void {
        AdminEntityPanelRegistry::resetCache('user');
    }
}
