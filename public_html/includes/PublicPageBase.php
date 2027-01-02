<?php
require_once(__DIR__ . '/PathHelper.php');

require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
require_once(PathHelper::getIncludePath('includes/SessionControl.php'));
require_once(PathHelper::getIncludePath('includes/ThemeHelper.php'));
require_once(PathHelper::getIncludePath('includes/PluginHelper.php'));

require_once(PathHelper::getIncludePath('data/users_class.php'));
require_once(PathHelper::getIncludePath('data/public_menus_class.php'));

abstract class PublicPageBase {

	protected $rowcount;

	/** Positions of the current table's columns the reader may not see (tableheader() sets it). */
	protected $current_table_hidden = array();

	/** The signed-in viewer, loaded when the page is built; null for a visitor. */
	protected $user = null;

	/** The open table's options and column labels, from tableheader() until endtable(). */
	protected $current_table_options = array();
	protected $current_table_headers = array();

	/**
	 * Whether this render includes the vault lock chip (set during
	 * global_includes_top for signed-in users with any vault, or on a page that
	 * declared needs_vault_client()). Header renderers consult it via
	 * render_vault_lock_slot() so no slot markup is emitted for users who will
	 * never mount a chip.
	 */
	protected $vault_lock_enabled = false;

	/** Set by needs_vault_client(): this page opens or seals client-custody content. */
	protected $vault_client_needed = false;

	/**
	 * Declare that this page reads or writes browser-sealed content, before
	 * public_header() / admin_header(). The head then carries the client
	 * modules (passkeys.js, vault-crypto.js, vault-keyring.js,
	 * joinery-sealed.js; joinery-api.js is on every page), cache-busted, beside
	 * the lock chip, so the page's own script can call JoinerySealed and
	 * VaultKeyring with no script tags of its own.
	 */
	public function needs_vault_client(): void {
		$this->vault_client_needed = true;
	}

	/** Set by needs_vault_rotation(). */
	protected $vault_rotation_needed = false;

	/**
	 * Declare that this page can rotate a client-custody vault's key. Besides the
	 * client modules, the head then carries every consumer's re-seal hook
	 * (VaultUnlock::clientReseal() scripts), which register
	 * JoinerySealed.onReseal() for keys kept outside sealed models.
	 */
	public function needs_vault_rotation(): void {
		$this->vault_client_needed = true;
		$this->vault_rotation_needed = true;
	}

	/**
	 * Header-menu providers, keyed by the $menu_data key they populate (e.g.
	 * 'cart'), registered in code: a test's stand-in. A provider is
	 * `function(SessionControl $session): ?array`; returning null contributes
	 * nothing. A plugin declares its provider in plugin.json under
	 * contracts.header_menu_item (a key, a class and a public static method).
	 *
	 * @var array<string,callable>
	 */
	protected static $header_menu_providers = array();

	/** Register a header-menu provider in code (tests). A plugin declares its own in plugin.json. */
	public static function register_header_menu_provider(string $key, callable $provider): void {
		self::$header_menu_providers[$key] = $provider;
	}

	/**
	 * Emit the vault lock chip's mount point (docs/sealed_vault.md § The lock
	 * chip). Page classes call this from their header icon cluster;
	 * vault-lock.js mounts the padlock into it. Emits nothing when the user
	 * has no vault, so the slot never leaves an empty gap in the header.
	 */
	public function render_vault_lock_slot(string $tag = 'span', string $class = ''): void {
		if (!$this->vault_lock_enabled) { return; }
		$class_attr = $class !== '' ? ' class="' . htmlspecialchars($class, ENT_QUOTES, 'UTF-8') . '"' : '';
		echo '<' . $tag . $class_attr . ' data-vault-lock-slot></' . $tag . '>';
	}

	/** @var bool the Help panel's script is on this page already */
	private $support_assets_emitted = false;

	/** @var bool the Help panel's sheet is on this page already */
	private $support_css_emitted = false;

	/**
	 * The Help button (support_chatbot.md, Where it appears): opens the
	 * Help panel (assets/js/support_panel.js), which asks the support desk
	 * that support_url names; none when it is blank. Administrators only (permission 5 and up); the
	 * unread mark counts threads where a person at the desk replied. $route is
	 * the page or setup step (setup:{key}) the question is asked from; the
	 * current path when null.
	 */
	public function render_support_help_slot(string $tag = 'span', string $class = '', ?string $route = null, string $label = 'Help'): void {
		$session = SessionControl::get_instance();
		if (!$session->is_logged_in() || !Access::permits(Access::staffLevel(), $session) || !class_exists('SiteSupportThread')
				|| !SupportChatClient::enabled()) {
			return;
		}
		if ($route === null) {
			$route = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
		}
		$unread = SiteSupportThread::unreadCount();
		$check = SiteSupportThread::usedThisWeek() ? '1' : '0';
		$this->emit_support_assets(true);
		$class_attr = $class !== '' ? ' class="' . htmlspecialchars($class, ENT_QUOTES, 'UTF-8') . '"' : '';
		echo '<' . $tag . $class_attr . '>'
			. '<button type="button" class="jy-support-help" data-support-help data-support-check="' . $check . '"'
			. ' data-route="' . htmlspecialchars($route, ENT_QUOTES, 'UTF-8') . '">'
			. htmlspecialchars($label, ENT_QUOTES, 'UTF-8')
			. '<span class="jy-support-badge"' . ($unread > 0 ? '' : ' hidden') . '>' . ($unread > 0 ? (int)$unread : '') . '</span>'
			. '</button></' . $tag . '>';
	}

	/**
	 * The Help panel's sheet, and with $panel its script and the transcript it
	 * draws with; each once per page.
	 */
	private function emit_support_assets(bool $panel): void {
		if (!$this->support_css_emitted) {
			$this->support_css_emitted = true;
			echo '<link rel="stylesheet" href="/assets/css/support_panel.css?v=' . $this->asset_mtime('assets/css/support_panel.css') . '">';
		}
		if ($panel && !$this->support_assets_emitted) {
			$this->support_assets_emitted = true;
			echo ChatTranscript::assets()
				. '<script defer src="/assets/js/support_panel.js?v=' . $this->asset_mtime('assets/js/support_panel.js') . '"></script>';
		}
	}

	/**
	 * The admin header's Help menu: Ask for help (the support desk's panel,
	 * when support_url names one) and Report a problem (/admin/admin_report_problem,
	 * from this page). Administrators only (permission 5 and up), the people the
	 * header serves; members reach Report a problem from an error page. The
	 * unread mark sits on Help and on Ask for help.
	 */
	public function render_help_menu(string $tag = 'li', string $class = 'nav-item dropdown'): void {
		$session = SessionControl::get_instance();
		if (!$session->is_logged_in() || !Access::permits(Access::staffLevel(), $session)) {
			return;
		}
		$route = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
		$support = class_exists('SiteSupportThread') && SupportChatClient::enabled();
		$unread = $support ? SiteSupportThread::unreadCount() : 0;
		$this->emit_support_assets($support);
		$badge = '<span class="jy-support-badge"' . ($unread > 0 ? '' : ' hidden') . '>' . ($unread > 0 ? (int)$unread : '') . '</span>';
		echo '<' . $tag . ' class="' . htmlspecialchars($class, ENT_QUOTES, 'UTF-8') . '">'
			. '<button type="button" class="jy-support-help" data-toggle="dropdown" aria-haspopup="true">Help' . $badge . '</button>'
			. '<div class="dropdown-menu jy-help-menu">';
		if ($support) {
			echo '<button type="button" class="dropdown-item" data-support-help'
				. ' data-support-check="' . (SiteSupportThread::usedThisWeek() ? '1' : '0') . '"'
				. ' data-route="' . htmlspecialchars($route, ENT_QUOTES, 'UTF-8') . '">Ask for help' . $badge . '</button>';
		}
		echo '<a class="dropdown-item" href="/admin/admin_report_problem?from=' . htmlspecialchars(urlencode($route), ENT_QUOTES, 'UTF-8') . '">Report a problem</a>'
			. '</div></' . $tag . '>';
	}

	/**
	 * The "Finish setup — n of m" pill (specs/setup_wizard.md § Trigger and
	 * dismissal). Renders until every setup step in the viewer's scope is
	 * green, then disappears forever with no state write. Counts come from
	 * SetupSteps::pillCounts(), which session-caches them — the header never
	 * runs the step predicates on every page view.
	 */
	public function render_setup_pill(string $tag = 'span', string $class = ''): void {
		$session = SessionControl::get_instance();
		if (!$session->is_logged_in()) { return; }
		require_once(PathHelper::getIncludePath('includes/SetupSteps.php'));
		$counts = SetupSteps::pillCounts();
		if ($counts === null) { return; }
		$class_attr = $class !== '' ? ' class="' . htmlspecialchars($class, ENT_QUOTES, 'UTF-8') . '"' : '';
		echo '<' . $tag . $class_attr . '>'
			. '<a href="/setup" title="Finish setup" aria-label="Finish setup: ' . (int)$counts['done'] . ' of ' . (int)$counts['total']
			. ' done" style="display:inline-block;padding:2px 10px;border-radius:999px;'
			. 'background:#fef0c7;color:#93370d;font-size:0.85em;text-decoration:none;white-space:nowrap;">'
			// The words are their own span: the kit hides them on a phone, where
			// the header has room for the count only.
			. '<span class="jy-setup-pill-words">Finish setup &mdash; </span>' . (int)$counts['done'] . ' of ' . (int)$counts['total']
			. '</a></' . $tag . '>';
	}

	protected static $header_defaults = array(
		//'title' => '',
		'showheader' => TRUE,
		'noindex' => FALSE,
		'nofollow' => FALSE,
	);

	protected static $footer_defaults = array(
		'track' => TRUE,
	);
	
	
	//SECURE ARGUMENT HAS BEEN DEPRECATED
	public function __construct($secure=FALSE) {
		$this->rowcount = 0;

		$settings = Globalvars::get_instance();
		$session = SessionControl::get_instance();

		// This is for apache specific logging, so we have to check to make sure we are
		// serving off apache before we can set the userid.
		if (function_exists('apache_note') && $session->get_user_id(TRUE)) {
			apache_note('user_id', $session->get_user_id(TRUE));
		}

		$this->send_transport_headers($settings);
	}

	/**
	 * A FormWriter for this page. One class writes every form on the platform;
	 * the .jy-ui kit styles what it emits, whatever the active theme.
	 *
	 * @param string $form_id The form identifier (default: 'form1')
	 * @param array $options Configuration options for FormWriter
	 * @return FormWriterV2HTML5
	 */
	public function getFormWriter($form_id = 'form1', $options = []) {
        return new FormWriterV2HTML5($form_id, $options);
    }
	
	public static function get_public_menu(){
		require_once(PathHelper::getIncludePath('data/public_menus_class.php'));
		return MultiPublicMenu::get_sorted_array();
	}

	/**
	 * Whether to render the site chrome — header, navigation, and footer.
	 * False for app-context web sessions (started by the /app_bridge webview
	 * bridge): the native shell supplies titles and navigation, so pages show
	 * content only. Every theme wraps its chrome markup in this check:
	 *
	 *   <?php if ($this->show_site_chrome()): ?> …nav/footer… <?php endif; ?>
	 *
	 * Scripts, stylesheets, and content stay outside the check — only the
	 * visual chrome is conditional. See docs/mobile_apps.md.
	 */
	public function show_site_chrome() {
		return !SessionControl::get_instance()->is_app_session();
	}

	/**
	 * Whether a user-menu item belongs in the admin launcher (9-dots / nine-dots dropdown).
	 * Includes the home and profile shortcuts plus every core admin item.
	 */
	protected static function isAdminLauncherItem(array $item): bool {
		$slug = $item['slug'] ?? '';
		return $slug === 'core-home'
			|| $slug === 'core-profile'
			|| str_starts_with($slug, 'core-admin-');
	}

	/**
	 * Whether a user-menu item is a core admin item (Dashboard, Settings, etc.).
	 * Used by user-dropdown renderers to exclude admin items from the regular dropdown.
	 */
	protected static function isAdminMenuItem(array $item): bool {
		return str_starts_with($item['slug'] ?? '', 'core-admin-');
	}

	/**
	 * Path of the current request, without the query string.
	 */
	protected function request_path() {
		$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
		return $path ?: '/';
	}

	/**
	 * Whether the current request is inside the member area — the pages the
	 * member section nav moves between. Delegates to the shared boundary
	 * definition (RouteHelper::isMemberAreaPath()).
	 */
	protected function in_member_area() {
		require_once(PathHelper::getIncludePath('includes/RouteHelper.php'));
		return RouteHelper::isMemberAreaPath($this->request_path());
	}

	/**
	 * The member section links: the seeded profile menu minus Home, Sign out
	 * and the admin launcher items, which belong in the user dropdown instead.
	 *
	 * Returns an empty array whenever the nav should not appear at all (signed
	 * out, or outside the member area), so a renderer can treat "no items" as
	 * "emit nothing".
	 *
	 * @param array|null $menu_data Pre-fetched get_menu_data() payload. Header
	 *                              renderers already hold one — pass it so this
	 *                              does not repeat the menu queries.
	 * @return array List of user-menu items (label, link, icon, slug).
	 */
	public function member_subnav_items($menu_data = NULL) {
		if ($menu_data === NULL) {
			$menu_data = $this->get_menu_data();
		}
		if (empty($menu_data['user_menu']['is_logged_in']) || !$this->in_member_area()) {
			return array();
		}

		$items = array();
		foreach (($menu_data['user_menu']['member_nav'] ?? array()) as $item) {
			$slug = $item['slug'] ?? '';
			if ($slug === 'core-home' || $slug === 'core-signout' || self::isAdminMenuItem($item)) {
				continue;
			}
			// A parented row (AI Memory under AI, Devices under Filtering) lives
			// inside its section, not on the top-level nav.
			if (!empty($item['parent'])) {
				continue;
			}
			$items[] = $item;
		}
		return $items;
	}

	/**
	 * Emit the member section nav — the menu a signed-in member uses to move
	 * between the account pages (Profile, Email, Calendar, Drive, AI, ...).
	 *
	 * Every header renderer calls this immediately after its site header, so
	 * the nav is present on every theme without each theme owning the list or
	 * its permission/setting gates. A theme that wants different markup or a
	 * different position overrides this method; one that wants it suppressed
	 * overrides it to return early. Styling for the default markup ships in the
	 * shared kit stylesheet (`.jy-member-subnav` in joinery-styles.css), which
	 * every theme loads.
	 *
	 * @param array|null $menu_data Pre-fetched get_menu_data() payload.
	 */
	public function render_member_subnav($menu_data = NULL) {
		$items = $this->member_subnav_items($menu_data);
		if (empty($items)) {
			return;
		}

		$request_path = $this->request_path();
		// The id is what the header's phone hamburger (aria-controls) opens.
		echo '<div class="jy-member-subnav" id="jy-member-subnav" data-jy-chrome><nav class="jy-member-subnav-inner" aria-label="Profile sections">';
		foreach ($items as $item) {
			$active = ($item['link'] === $request_path) ? ' active' : '';
			echo '<a href="' . htmlspecialchars($item['link'], ENT_QUOTES, 'UTF-8') . '" class="jy-member-subnav-link' . $active . '">' . htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') . '</a>';
		}
		echo '</nav></div>';
	}

	/**
	 * Whether the member page chrome is folded to a strip. In the member area
	 * the header, the member section nav and the footer carry data-jy-chrome;
	 * one click on the header's minimize button hides them all and shows the
	 * strip (render_chrome_strip()), and one click on the strip brings them
	 * back. The choice is a cookie (jy_chrome_min=1) that script.js writes, so
	 * the page is drawn folded from the start, with no flash of the header.
	 */
	public function chrome_minimized(): bool {
		return $this->in_member_area() && ($_COOKIE['jy_chrome_min'] ?? '') === '1';
	}

	/**
	 * The strip the folded chrome becomes: the site name and a button that
	 * unfolds it. Emitted on every member page, shown only while folded (the
	 * kit's .jy-chrome-strip rules). A theme calls it before its header.
	 */
	public function render_chrome_strip(): void {
		if (!$this->in_member_area()) {
			return;
		}
		$name = (string)Globalvars::get_instance()->get_setting('site_name');
		$folded = $this->chrome_minimized();
		echo '<div class="jy-chrome-strip">'
			. '<a href="/" class="jy-chrome-strip-name">' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '</a>'
			. '<button type="button" class="jy-chrome-strip-show" data-jy-chrome-toggle aria-expanded="' . ($folded ? 'false' : 'true') . '">'
			. 'Show menu <span aria-hidden="true">&#9662;</span></button>'
			. '</div>';
	}

	/** The header button that folds the chrome to the strip. A theme calls it inside its header. */
	public function render_chrome_minimize_button(): void {
		if (!$this->in_member_area()) {
			return;
		}
		echo '<button type="button" class="jy-chrome-minimize" data-jy-chrome-toggle aria-expanded="' . ($this->chrome_minimized() ? 'false' : 'true') . '"'
			. ' aria-label="Minimize the menu" title="Minimize the menu">'
			. '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="18 15 12 9 6 15"/></svg>'
			. '</button>';
	}

	/**
	 * The member settings rail: seeded 'member_settings' menu rows — the core
	 * account pages plus plugin-contributed sections (declared as settingsMenu
	 * in plugin.json), permission- and setting-gated like every menu location.
	 *
	 * @return array List of items (label, link, icon, slug).
	 */
	public static function member_settings_items() {
		$session = SessionControl::get_instance();
		if (!$session->is_logged_in()) {
			return array();
		}
		require_once(PathHelper::getIncludePath('data/admin_menus_class.php'));
		try {
			$rows = MultiAdminMenu::get_user_dropdown_items(true, $session->get_permission(), 'member_settings');
		} catch (PDOException $e) {
			// Location not yet seeded (before update_database has run).
			return array();
		}
		$items = array();
		foreach ($rows as $row) {
			// An area link resolves to the area's word; hidden while its plugin is off.
			$link = PluginAreas::resolveLink($row->get('amu_defaultpage'));
			if ($link === null) {
				continue;
			}
			$items[] = array(
				'label' => $row->get('amu_menudisplay'),
				'link'  => $link,
				'icon'  => $row->get('amu_icon'),
				'slug'  => $row->get('amu_slug'),
			);
		}
		return $items;
	}

	/**
	 * Open the settings hub layout: the left rail listing every member
	 * settings section, plus the content column the caller's page body
	 * renders into. Close with settings_layout_end().
	 *
	 * @param string|null $active_link Rail link to mark active; defaults to
	 *                                 the current request path (pass one when
	 *                                 the page is a sub-page of a section,
	 *                                 e.g. the authenticator test under
	 *                                 /profile/security).
	 */
	public static function settings_layout_start($active_link = NULL) {
		if ($active_link === NULL) {
			$active_link = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
		}
		$output = '<div class="jy-settings-layout">';
		$output .= '<nav class="jy-settings-nav" aria-label="Settings sections">';
		foreach (self::member_settings_items() as $item) {
			$active = ($item['link'] === $active_link) ? ' active' : '';
			$output .= '<a href="' . htmlspecialchars($item['link'], ENT_QUOTES, 'UTF-8') . '" class="jy-settings-nav-link' . $active . '">'
				. htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') . '</a>';
		}
		$output .= '</nav>';
		$output .= '<div class="jy-settings-content">';
		return $output;
	}

	public static function settings_layout_end() {
		return '</div></div><!-- /.jy-settings-layout -->';
	}

	/**
	 * Get comprehensive menu data for all menu types
	 * Consolidates menu logic from various theme implementations
	 *
	 * A header asks for this more than once (the header itself, the top-right
	 * menu, the message and notification icons), so the page builds it once and
	 * hands the same answer back. The answer is kept per signed-in user, so a
	 * page that signs someone in or out before drawing builds it afresh.
	 *
	 * @return array Complete menu data structure
	 */
	public function get_menu_data() {
		$session = SessionControl::get_instance();
		$who = $session->is_logged_in() ? 'user:' . $session->get_user_id() : 'guest';
		if (!isset($this->menu_data_built[$who])) {
			$this->menu_data_built = [$who => $this->build_menu_data()];
		}
		return $this->menu_data_built[$who];
	}

	/** get_menu_data()'s answer, keyed by who it was built for. */
	private $menu_data_built = [];

	private function build_menu_data() {
		$session = SessionControl::get_instance();
		$settings = Globalvars::get_instance();

		// Initialize return array
		$menu_data = [
			'main_menu' => [],
			'user_menu' => [],
			'cart' => [],
			'notifications' => [],
			'site_info' => [],
			'mobile_menu' => []
		];

		// 1. Process main navigation menu from database
		try {
			$menus = self::get_public_menu();

			// Filter out invalid menu items - only show parent menu items that are properly configured
			$filtered_menus = [];
			foreach ($menus as $menu_item) {
				if (isset($menu_item['parent']) && $menu_item['parent'] === true) {
					$filtered_menus[] = $menu_item;
				}
			}

			$menu_data['main_menu'] = $filtered_menus;

			// Add current page detection
			$current_path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
			foreach ($menu_data['main_menu'] as &$menu_item) {
				$menu_item['is_active'] = ($menu_item['link'] === $current_path);
				if (!empty($menu_item['submenu'])) {
					foreach ($menu_item['submenu'] as &$submenu_item) {
						$submenu_item['is_active'] = ($submenu_item['link'] === $current_path);
						if ($submenu_item['is_active']) {
							$menu_item['is_active'] = true; // Parent is active if child is
						}
					}
				}
			}
		} catch (Exception $e) {
			$menu_data['main_menu'] = [];
		}

		// 2. Build user menu based on login state
		$is_logged_in = $session->is_logged_in();
		$menu_data['user_menu'] = [
			'is_logged_in' => $is_logged_in,
			'user_id' => $is_logged_in ? $session->get_user_id() : null,
			'user_name' => null,
			'display_name' => null,
			'permission_level' => $session->get_permission(),
			'avatar_url' => null,
			'login_link' => '/login',
			'register_link' => $this->sign_up_link(),
			'items' => []
		];

		if ($is_logged_in && $session->get_user_id()) {
			try {
				$user = $session->get_user();
				$menu_data['user_menu']['user_name'] = $user->get('usr_email');
				$menu_data['user_menu']['display_name'] = $user->display_name();
			} catch (Exception $e) {
				$menu_data['user_menu']['display_name'] = 'User';
			}
			// Optional avatar asset — a theme without an avatar.png must not
			// discard the real display name resolved above, so keep this out of
			// that try and let a missing file return null instead of throwing.
			$menu_data['user_menu']['avatar_url'] = PathHelper::getThemeFilePath('avatar.png', 'assets/images', 'web', NULL, NULL, false, false);
		}

		require_once(PathHelper::getIncludePath('data/admin_menus_class.php'));
		$user_permission = $is_logged_in ? $session->get_permission() : 0;
		try {
			$rows = MultiAdminMenu::get_user_dropdown_items($is_logged_in, $user_permission);
			$nav_items = array();
			foreach ($rows as $row) {
				// An area link resolves to the area's word; hidden while its plugin is off.
				// The sign-up entry goes where the site's other sign-up links go.
				$link = $row->get('amu_slug') === 'core-signup'
					? $this->sign_up_link()
					: PluginAreas::resolveLink($row->get('amu_defaultpage'));
				if ($link === null) {
					continue;
				}
				$nav_items[] = [
					'label'  => $row->get('amu_menudisplay'),
					'link'   => $link,
					'icon'   => $row->get('amu_icon'),
					'slug'   => $row->get('amu_slug'),
					'parent' => $row->get('amu_parent_menu_id'),
				];
			}
		} catch (PDOException $e) {
			// Columns missing during initial deploy / before update_database has run.
			$nav_items = array();
		}

		// The seeded profile-menu rows drive two surfaces: the member section
		// nav (member_nav) and the admin launcher (launcher_items). The user
		// dropdown itself is identity-only — account, settings, sign out — so
		// it stops mirroring the section nav.
		$menu_data['user_menu']['member_nav'] = $nav_items;
		$menu_data['user_menu']['launcher_items'] = array_values(array_filter($nav_items, function ($item) {
			return self::isAdminLauncherItem($item);
		}));
		if ($is_logged_in) {
			$menu_data['user_menu']['items'] = [
				['label' => 'Dashboard', 'link' => '/profile', 'icon' => 'user', 'slug' => 'core-profile'],
				['label' => 'Settings', 'link' => '/profile/settings', 'icon' => 'cog', 'slug' => 'core-settings'],
				['label' => 'Sign out', 'link' => '/logout', 'icon' => 'sign-out', 'slug' => 'core-signout'],
			];
		} else {
			$menu_data['user_menu']['items'] = $nav_items;
		}

		// 3. Header menu providers (cart, etc.)
		// Plugins contribute header menu payloads (the store contributes the
		// cart) by declaring a provider in plugin.json (contracts.header_menu_item).
		// With none declared — e.g. store inactive — the key simply isn't set,
		// and themes fall back via isset($menu_data['cart']).
		$header_menu_providers = self::$header_menu_providers;
		try {
			foreach (PluginContracts::entries('header_menu_item') as $entry) {
				if (!isset($header_menu_providers[$entry['key']]) && ($callable = PluginContracts::callableOf($entry)) !== null) {
					$header_menu_providers[$entry['key']] = $callable;
				}
			}
		} catch (Throwable $e) {
			// A declaration that cannot be read costs the header its extras, never the page.
			error_log('[PublicPageBase] header menu items not read: ' . $e->getMessage());
		}
		foreach ($header_menu_providers as $key => $provider) {
			try {
				$data = $provider($session);
				if ($data !== null) {
					$menu_data[$key] = $data;
				}
			} catch (Throwable $e) {
				// A misbehaving provider must not take down the page header.
			}
		}

		// 4. Notifications
		$menu_data['notifications'] = [
			'enabled' => false,
			'unread_count' => 0,
			'view_all_link' => '/notifications',
		];

		if ($is_logged_in) {
			try {
				$unread_count = isset($_SESSION['notification_unread_count']) ? $_SESSION['notification_unread_count'] : null;
				if ($unread_count === null) {
					// Cache miss — single COUNT query, no object loading
					require_once(PathHelper::getIncludePath('data/notifications_class.php'));
					$unread_count = Notification::get_unread_count($session->get_user_id());
					$_SESSION['notification_unread_count'] = $unread_count;
				}

				$menu_data['notifications'] = [
					'enabled' => true,
					'unread_count' => (int)$unread_count,
					'view_all_link' => '/notifications',
				];
			} catch (Exception $e) {
				// Notification system not yet installed or query failed — keep disabled
			}
		}

		// 5. Messages
		// The envelope points at whichever messaging surface this deployment
		// runs — the messenger when its plugin is active, the legacy thread view
		// otherwise. Conversation::url_for() owns that choice for every link.
		$messages_link = '/profile/conversations';
		if (PluginHelper::isPluginActive('messenger')
				&& Globalvars::get_instance()->get_setting('messenger_active', true, true)) {
			$messages_link = '/profile/messenger';
		}
		$menu_data['messages'] = [
			'enabled' => false,
			'unread_count' => 0,
			'view_all_link' => $messages_link,
		];

		if ($is_logged_in) {
			try {
				$msg_unread = isset($_SESSION['message_unread_count']) ? $_SESSION['message_unread_count'] : null;
				if ($msg_unread === null) {
					require_once(PathHelper::getIncludePath('data/conversations_class.php'));
					$msg_unread = Conversation::get_unread_count($session->get_user_id());
					$_SESSION['message_unread_count'] = $msg_unread;
				}
				$menu_data['messages'] = [
					'enabled' => true,
					'unread_count' => (int)$msg_unread,
					'view_all_link' => $messages_link,
				];
			} catch (Exception $e) {
				// Conversation system not yet installed — keep disabled
			}
		}

		// 6. Site information
		$menu_data['site_info'] = [
			// get_setting()'s second argument is not a default: a blank or
			// missing setting answers empty, and the fallback is applied here.
			'site_name' => $settings->get_setting('site_name', true, true) ?: 'Joinery',
			'site_description' => (string)$settings->get_setting('site_description', true, true),
			'logo_link' => $settings->get_setting('logo_link', true, true) ?: null,
			'theme' => $settings->get_setting('theme_template', true, true) ?: 'falcon',
			'register_enabled' => $settings->get_setting('register_active', false, true)
		];

		// 6. Mobile menu configuration
		$menu_data['mobile_menu'] = [
			'enabled' => true // Always enabled by default
		];

		return $menu_data;
	}

	public static function OutputGenericPublicPage($title, $header, $body, $options=array()) {
		$page = new PublicPage();
		$page->public_header(
			array_merge(
				array(
					'title' => $title,
					'showheader' => TRUE
				),
				$options));
		echo PublicPage::BeginPage($header);
	
		echo '<p>'.$body.'</p>';
		
		echo PublicPage::EndPage();
		$page->public_footer();
		exit;
	}
	
	public static function BeginPage($title='', $options=array()) {
		$output = '<div style="max-width: 1140px; margin: 0 auto; padding: 2rem 1rem;">';
		if($title){
			$output .= '<h2>'.htmlspecialchars($title, ENT_QUOTES, 'UTF-8').'</h2>';
			if(isset($options['subtitle']) && $options['subtitle']){
				$output .= '<p>'.$options['subtitle'].'</p>';
			}
		}
		return $output;
	}

	public static function EndPage($options=array()) {
		return '</div>';
	}	

	public static function BeginPanel($options=array()) {
		$output = ''; 
		return $output;
	}



	public static function EndPanel($options=array()) {
		$output = '
		'; 
		return $output;
	}
	
	static function tab_menu($tab_menus, $current=NULL){
		return static::renderTabMenu($tab_menus, $current);
	}

	/**
	 * Render tab navigation menu
	 * Override in subclasses for framework-specific markup
	 *
	 * @param array $tab_menus Associative array of tab_name => url
	 * @param string|null $current Currently active tab name
	 * @return string HTML output
	 */
	protected static function renderTabMenu($tab_menus, $current=NULL){
		$output = '<nav class="tabs" aria-label="Tabs">';
		foreach($tab_menus as $name => $link){
			if($name == 'Edit Address' || $name == 'Edit Phone Number'){
				continue;
			}
			if($name == $current){
				$output .= '<span class="tab active" aria-current="page">' . htmlspecialchars($name) . '</span>';
			} else {
				$output .= '<a href="' . htmlspecialchars($link) . '" class="tab">' . htmlspecialchars($name) . '</a>';
			}
		}
		$output .= '</nav>';
		return $output;
	}
	
	/**
	 * Generate canonical URL for SEO
	 * Strips the query string and uses configured domain
	 *
	 * @param array $options 'canonical_url' is the page's address where that is
	 *                       not its path here: a view that serves many pages by
	 *                       a parameter, or a copy of a page published elsewhere
	 * @return string Canonical URL
	 */
	private function get_canonical_url($options = array()) {
		if (!empty($options['canonical_url'])) {
			return $options['canonical_url'];
		}

		$settings = Globalvars::get_instance();

		// A page is its path. What follows the ? is one visit's state (a coupon,
		// a campaign tag, a sign-in token, an address), and none of it belongs in
		// the address a search engine indexes or a shared link carries.
		$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

		// The page the homepage shows is at '/', whichever way it was reached.
		if (SeoPageMetadata::is_homepage_copy((string)$path)) {
			$path = '/';
		}

		// Get domain from webDir setting (contains domain only, e.g. 'example.com')
		$webDir = $settings->get_setting('webDir');

		return 'https://' . $webDir . $path;
	}

	public function global_includes_top($options=array()){
		$settings = Globalvars::get_instance();
		$webDir = $settings->get_setting('webDir');
		$site_url = 'https://' . $webDir;
		$site_name = $settings->get_setting('site_name');
		$og_site_name = $site_name;

		require_once(PathHelper::getIncludePath('data/seo_page_metadata_class.php'));

		// Canonical URL (absolute; no query string unless the page declares its address)
		$canonical_url = $this->get_canonical_url($options);
		$canonical_url = SeoPageMetadata::absolutize_url($canonical_url, $site_url);
		echo '<link rel="canonical" href="' . htmlspecialchars($canonical_url, ENT_QUOTES, 'UTF-8') . '">' . "\n";

		// Layer 2b — resolve SEO via DB override → $options → inferred → site setting
		$request_path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
		$canonical_path = SeoPageMetadata::canonicalize_path($request_path);
		$override = SeoPageMetadata::find_for_path($canonical_path);
		$inferred = SeoPageMetadata::infer_for_request($canonical_path, $options);

		// Accept 'description' as an alias for 'meta_description' (legacy views)
		if (empty($options['meta_description']) && !empty($options['description'])) {
			$options['meta_description'] = $options['description'];
		}

		$page_title = ($override && $override->get('spm_title'))
			? $override->get('spm_title')
			: (!empty($options['title']) ? $options['title']
				: ($inferred['title'] ?? $site_name));

		$meta_description = ($override && $override->get('spm_meta_description'))
			? $override->get('spm_meta_description')
			: (!empty($options['meta_description']) ? $options['meta_description']
				: ($inferred['meta_description'] ?? $settings->get_setting('site_description')));

		$og_title = ($override && $override->get('spm_og_title'))
			? $override->get('spm_og_title')
			: (!empty($options['og_title']) ? $options['og_title'] : $page_title);

		$og_description = ($override && $override->get('spm_og_description'))
			? $override->get('spm_og_description')
			: (!empty($options['og_description']) ? $options['og_description'] : $meta_description);

		$preview_image = ($override && $override->get('spm_preview_image_url'))
			? $override->get('spm_preview_image_url')
			: (!empty($options['preview_image_url']) ? $options['preview_image_url']
				: ($inferred['preview_image'] ?? $settings->get_setting('preview_image')));

		$og_type = ($override && $override->get('spm_og_type'))
			? $override->get('spm_og_type')
			: (!empty($options['og_type']) ? $options['og_type']
				: ($inferred['og_type'] ?? 'website'));

		$noindex = (isset($options['is_valid_page']) && $options['is_valid_page'] === false)
			|| !empty($options['noindex'])
			|| ($override && $override->get('spm_noindex'));

		// Apply site-wide title format (skipped when title already equals site_name)
		$page_title = SeoPageMetadata::apply_title_format($page_title, $site_name);

		// Strip HTML / multi-byte safe truncate for descriptions
		if ($meta_description) {
			$meta_description = strip_tags($meta_description);
			if (mb_strlen($meta_description) > 200) {
				$meta_description = mb_substr($meta_description, 0, 197) . '...';
			}
		}
		if ($og_description) {
			$og_description = strip_tags($og_description);
			if (mb_strlen($og_description) > 200) {
				$og_description = mb_substr($og_description, 0, 197) . '...';
			}
		}

		// Single emission point for <title>, <meta name="description">, og:*, twitter:*
		echo '<title>' . htmlspecialchars($page_title, ENT_QUOTES, 'UTF-8') . '</title>' . "\n";

		if ($meta_description) {
			echo '<meta name="description" content="' . htmlspecialchars($meta_description, ENT_QUOTES, 'UTF-8') . '" />' . "\n";
		}

		if ($noindex) {
			echo '<meta name="robots" content="noindex" />' . "\n";
		}

		echo '<meta property="og:title" content="' . htmlspecialchars($og_title, ENT_QUOTES, 'UTF-8') . '" />' . "\n";
		if ($og_description) {
			echo '<meta property="og:description" content="' . htmlspecialchars($og_description, ENT_QUOTES, 'UTF-8') . '" />' . "\n";
		}
		echo '<meta property="og:url" content="' . htmlspecialchars($canonical_url, ENT_QUOTES, 'UTF-8') . '" />' . "\n";
		echo '<meta property="og:type" content="' . htmlspecialchars($og_type, ENT_QUOTES, 'UTF-8') . '" />' . "\n";
		if ($og_site_name) {
			echo '<meta property="og:site_name" content="' . htmlspecialchars($og_site_name, ENT_QUOTES, 'UTF-8') . '" />' . "\n";
		}
		echo '<meta property="og:locale" content="en_US" />' . "\n";

		$emitted_og_image = null;
		if ($preview_image) {
			$og_image = SeoPageMetadata::absolutize_url($preview_image, $site_url);
			$increment = $options['preview_image_increment']
				?? $settings->get_setting('preview_image_increment', false, true)
				?? 1;
			$emitted_og_image = $og_image . (strpos($og_image, '?') === false ? '?' : '&') . $increment;
			echo '<meta property="og:image" content="' . htmlspecialchars($emitted_og_image, ENT_QUOTES, 'UTF-8') . '" />' . "\n";
		}

		// Twitter Card type auto-selected by image presence
		$twitter_card = $emitted_og_image ? 'summary_large_image' : 'summary';
		echo '<meta name="twitter:card" content="' . $twitter_card . '" />' . "\n";
		echo '<meta name="twitter:title" content="' . htmlspecialchars($og_title, ENT_QUOTES, 'UTF-8') . '" />' . "\n";
		if ($og_description) {
			echo '<meta name="twitter:description" content="' . htmlspecialchars($og_description, ENT_QUOTES, 'UTF-8') . '" />' . "\n";
		}
		if ($emitted_og_image) {
			echo '<meta name="twitter:image" content="' . htmlspecialchars($emitted_og_image, ENT_QUOTES, 'UTF-8') . '" />' . "\n";
		}

		// The web app manifest: an iPhone or iPad opens the site from the Home
		// Screen as its own app (and lets it receive push) only with one.
		echo '<link rel="manifest" href="/manifest.webmanifest">' . "\n";

		// API CSRF token for signed-in users: page JS reads this meta tag and
		// sends it as the X-Joinery-Csrf header to authenticate /api/v1 calls
		// with the browser session (see ApiAuth). Session-wide token, distinct
		// from FormWriter's per-form tokens.
		//
		// joinery-api.js (window.joineryApi) is the single transport for those
		// calls — emitted on every page, before any inline page script, and
		// outside render_base_assets() so themes that override that method
		// still get it.
		echo '<script src="/assets/js/joinery-api.js?v='
			. $this->asset_mtime('assets/js/joinery-api.js') . '"></script>' . "\n";
		$session = SessionControl::get_instance();
		if ($session->is_logged_in()) {
			echo '<meta name="joinery-api-csrf" content="'
				. htmlspecialchars($session->get_api_csrf_token(), ENT_QUOTES, 'UTF-8') . '" />' . "\n";

			// Vault presence (specs/mailbox_security_levels.md § The Unlock Window):
			// while an unlock window is open, every page beats vault_heartbeat so
			// presence means "on Joinery", not "on the mail page". The meta flag
			// tells the beacon a window was open at render time (a cheap
			// RamStore check); the script itself is inert without the flag or a
			// 'joinery:vault-unlocked' event from an in-page unlock ceremony.
			require_once(PathHelper::getIncludePath('includes/VaultUnlock.php'));
			$vault_window_open = VaultUnlock::isOpen((int)$session->get_user_id());
			if ($vault_window_open) {
				echo '<meta name="joinery-vault-window" content="open" />' . "\n";
			}
			echo '<script src="/assets/js/vault-presence.js?v='
				. $this->asset_mtime('assets/js/vault-presence.js') . '"></script>' . "\n";

			// Vault lock chip (docs/sealed_vault.md § The lock chip): a user
			// with any vault gets the padlock on every page — a fixed place to
			// see what is unlocked and to lock it, whether that is the server
			// window or a vault this browser holds. A page that can open a
			// browser-held vault carries it too, so a vault set up there shows
			// at once. data-server-vault says whether a server window exists
			// at all: without one, the chip shows only while a browser-held
			// vault is open. Everyone else never loads any of it.
			require_once(PathHelper::getIncludePath('data/user_encryption_vaults_class.php'));
			$user_id = (int)$session->get_user_id();
			// One query answers both questions: a member holds a handful of
			// vault rows at most, one per scope.
			$has_any_vault = false;
			$has_server_vault = false;
			$has_root_vault = false;
			foreach (new MultiUserEncryptionVault(array('user_id' => $user_id)) as $vault_row) {
				$has_any_vault = true;
				if ($vault_row->get('uev_scope') === UserEncryptionVault::SCOPE_USER) {
					$has_server_vault = true;
				}
				if ($vault_row->get('uev_scope') === VaultScopes::ROOT_SCOPE) {
					$has_root_vault = true;
				}
			}
			if ($has_any_vault || $this->vault_client_needed) {
				$this->vault_lock_enabled = true;
				$idle_minutes = (int)$settings->get_setting('vault_unlock_idle_minutes');
				if ($idle_minutes <= 0) { $idle_minutes = 30; }
				$client_idle_minutes = (int)$settings->get_setting('vault_client_autolock_minutes');
				if ($client_idle_minutes <= 0) { $client_idle_minutes = 15; }
				echo '<meta name="joinery-vault" content="' . ($vault_window_open ? 'open' : 'locked')
					. '" data-idle-minutes="' . $idle_minutes . '"'
					. ' data-client-idle-minutes="' . $client_idle_minutes . '"'
					. ' data-server-vault="' . ($has_server_vault ? '1' : '0') . '"'
					. ' data-root-vault="' . ($has_root_vault ? '1' : '0') . '"'
					// Locked here, open in a mail program or on a phone: the chip
					// then offers Lock now without an unlock first.
					. ' data-borrowed="' . (!$vault_window_open && $has_server_vault && VaultUnlock::openElsewhere($user_id) ? '1' : '0') . '"'
					. ' data-server-label="' . htmlspecialchars(VaultScopes::labelFor(UserEncryptionVault::SCOPE_USER), ENT_QUOTES, 'UTF-8') . '" />' . "\n";
				echo '<link rel="stylesheet" href="/assets/css/vault-lock.css?v='
					. $this->asset_mtime('assets/css/vault-lock.css') . '">' . "\n";
				$this->render_vault_script('assets/js/passkeys.js', false);
				$this->render_vault_script('assets/js/vault-lock.js', false);
				// One touch opens every vault (specs/one_vault_experience.md
				// § R3): the padlock's ceremony opens the browser-held ones too,
				// so it brings the modules that hold them, and a reload reopens
				// what was open on any page, not only the ones that read sealed
				// content.
				$this->render_vault_client_scripts();
			}
		}
		// The client modules answer to the page, not the viewer: a signed-out
		// visitor to a Fortress share link decrypts in the browser too.
		if ($this->vault_client_needed) {
			$this->render_vault_client_scripts();
		}

		$this->render_base_assets();
		// Active plugins' declared stylesheets — after the kit, before the theme
		// stylesheet (which loads once this method returns), so plugin rules sit
		// on the kit tokens and the theme can still override.
		echo PluginHelper::renderActivePluginStyleLinks();
		$this->render_brand_token_overrides();

		// Render tracking code (wrapped for consent if enabled). A page whose
		// address carries a credential leaves it out ('credential_in_address',
		// which sets 'tracking_code' => false):
		// an analytics script reports the address it runs on, and no
		// Referrer-Policy covers a script reading it.
		if (($options['tracking_code'] ?? true) !== false) {
			echo $this->renderTrackingCode();
		}

		// Render cookie consent banner (if enabled) - JS waits for DOMContentLoaded.
		// A page may leave it out ('consent_banner' => false): the setup wizard,
		// where it sat over the steps the site's owner is working through.
		if (($options['consent_banner'] ?? true) !== false) {
			echo $this->renderConsentBanner();
		}

		// A session in test mode says so on every page, with the way out.
		echo TestMode::banner_html();
	}

	/** @var array<string,bool> vault scripts already emitted on this page */
	protected $vault_scripts_emitted = array();

	/** Emit one vault script tag once per page, cache-busted by mtime. */
	protected function render_vault_script(string $relative_path, bool $defer = true): void {
		if (isset($this->vault_scripts_emitted[$relative_path])) { return; }
		$this->vault_scripts_emitted[$relative_path] = true;
		echo '<script' . ($defer ? ' defer' : '') . ' src="/' . $relative_path . '?v='
			. $this->asset_mtime($relative_path) . '"></script>' . "\n";
	}

	/**
	 * The client-custody modules, in dependency order (deferred scripts run in
	 * document order, before DOMContentLoaded and before any page script at the
	 * foot). The one emitter behind needs_vault_client() on every page class.
	 */
	protected function render_vault_client_scripts(): void {
		$this->render_vault_script('assets/js/passkeys.js');
		$this->render_vault_script('assets/js/vault-crypto.js');
		$this->render_vault_script('assets/js/vault-keyring.js');
		$this->render_vault_script('assets/js/joinery-sealed.js');
		if ($this->vault_rotation_needed) {
			foreach (VaultScopes::clientScopes() as $scope) {
				foreach (VaultUnlock::clientResealsFor($scope)['scripts'] as $script) {
					$this->render_vault_script(ltrim($script, '/'));
				}
			}
		}
	}

	/**
	 * Render base CSS/JS assets. Loaded before theme-specific assets so themes
	 * can override via the cascade.
	 *
	 * Themes that provide their own complete CSS (e.g. PublicPageJoinerySystem)
	 * should override this method with an empty body to prevent conflicts.
	 */
	protected function render_base_assets() {
		echo '<link rel="stylesheet" href="/assets/css/base.css?v=' . $this->asset_mtime('assets/css/base.css') . '">' . "\n";
		echo '<link rel="stylesheet" href="/assets/css/joinery-styles.css?v=' . $this->asset_mtime('assets/css/joinery-styles.css') . '">' . "\n";
		// Not deferred: its confirm listeners are delegated from document, so
		// loaded here they ask before any form on the page can post, even a
		// press made while the page is still loading. Nothing in it needs
		// <body> before DOMContentLoaded.
		echo '<script src="/assets/js/base.js?v=' . $this->asset_mtime('assets/js/base.js') . '"></script>' . "\n";
	}

	/**
	 * Cache-bust token for a global asset: the file's modification time, so the
	 * edge CDN (which keys on the query string) re-fetches whenever the file
	 * changes. Falls back to '1' if the path can't be resolved.
	 */
	protected function asset_mtime($relative_path) {
		$full = PathHelper::getIncludePath($relative_path);
		return (is_string($full) && is_file($full)) ? filemtime($full) : '1';
	}

	/**
	 * The theme whose stylesheet renders THIS page. Defaults to the configured
	 * public theme (theme_template). A page class that renders with a fixed theme
	 * regardless of theme_template (e.g. the admin theme) overrides this so its
	 * brand tokens resolve against the theme actually on screen.
	 */
	protected function get_render_theme() {
		$settings = Globalvars::get_instance();
		return $settings->get_setting('theme_template', true, true);
	}

	/**
	 * The applied look: a style theme layered over the page theme, named by
	 * the theme_look setting, or null when there is none or the setting names
	 * something that is no longer a style theme on disk (specs/style_themes.md).
	 */
	protected function get_look() {
		if ($this->look_resolved) { return $this->look; }
		$this->look_resolved = true;
		$this->look = null;
		$name = trim((string)Globalvars::get_instance()->get_setting('theme_look', true, true));
		if ($name === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $name)) { return null; }
		try {
			$theme = ThemeHelper::getInstance($name);
			$row = Theme::get_by_theme_name($name);
			if ($row && $row->is_style()) { $this->look = $theme; }
		} catch (Exception $e) {
			// No such theme or an unreadable manifest: no look.
		}
		return $this->look;
	}
	/** @var ThemeHelper|null */
	protected $look = null;
	protected $look_resolved = false;

	/**
	 * The theme tail: the applied look's stylesheets, each cache-busted by
	 * file mtime, at /theme/<look>/<rel>. Every page class calls this right
	 * after its own stylesheet link, so the look's rules load after the page
	 * theme's and nothing is emitted after them. The one place that writes
	 * the look into a page, and it writes it once.
	 */
	/**
	 * The page theme's own stylesheets, the "styles" its theme.json declares,
	 * each cache-busted by file mtime. A theme that styles the core page class
	 * needs nothing more than this declaration; it loads after the kit and the
	 * plugins' stylesheets and before the applied look.
	 */
	protected function render_theme_styles() {
		if ($this->theme_styles_emitted) { return; }
		$this->theme_styles_emitted = true;
		$name = trim((string)$this->get_render_theme());
		if ($name === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $name)) { return; }
		try {
			$theme = ThemeHelper::getInstance($name);
		} catch (Exception $e) {
			return;
		}
		foreach ($theme->styleSheets() as $rel) {
			$url = '/theme/' . $name . '/' . $rel . '?v=' . $this->asset_mtime('theme/' . $name . '/' . $rel);
			echo '<link rel="stylesheet" href="' . htmlspecialchars($url, ENT_QUOTES) . '">' . "\n";
		}
	}
	protected $theme_styles_emitted = false;

	/**
	 * The page theme's own scripts, the "scripts" its theme.json declares,
	 * each cache-busted by file mtime. For a registered page theme only: a
	 * style theme carries nothing that runs, so a theme whose row is missing
	 * or reads Styling emits none. Called by the core page class, so a theme
	 * with no page class of its own needs only the declaration; the admin
	 * pages have their own page class and never load these.
	 */
	protected function render_theme_scripts() {
		if ($this->theme_scripts_emitted) { return; }
		$this->theme_scripts_emitted = true;
		$name = trim((string)$this->get_render_theme());
		if ($name === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $name)) { return; }
		try {
			$theme = ThemeHelper::getInstance($name);
			$scripts = $theme->scripts();
			if (!$scripts) { return; }
			$row = Theme::get_by_theme_name($name);
			if (!$row || $row->is_style()) { return; }
		} catch (Exception $e) {
			return;
		}
		foreach ($scripts as $rel) {
			$url = '/theme/' . $name . '/' . $rel . '?v=' . $this->asset_mtime('theme/' . $name . '/' . $rel);
			echo '<script src="' . htmlspecialchars($url, ENT_QUOTES) . '"></script>' . "\n";
		}
	}
	protected $theme_scripts_emitted = false;

	protected function render_theme_tail() {
		if ($this->theme_tail_emitted) { return; }
		$this->theme_tail_emitted = true;
		$look = $this->get_look();
		if ($look === null) { return; }
		$name = $look->getName();
		foreach ($look->styleSheets() as $rel) {
			$url = '/theme/' . $name . '/' . $rel . '?v=' . $this->asset_mtime('theme/' . $name . '/' . $rel);
			echo '<link rel="stylesheet" href="' . htmlspecialchars($url, ENT_QUOTES) . '" data-look="'
				. htmlspecialchars($name, ENT_QUOTES) . '">' . "\n";
		}
	}
	protected $theme_tail_emitted = false;

	/**
	 * Emit brand-token overrides for the kit's :root custom properties.
	 *
	 * Resolution per token, lowest to highest precedence:
	 *   1. kit default (joinery-styles.css :root) — left untouched if nothing overrides it here
	 *   2. the rendering theme's theme.json "brand_tokens" (developer-declared default)
	 *   3. the applied look's theme.json "brand_tokens"
	 *   4. a matching stg_settings value, if an admin set one (admin override wins)
	 *
	 * Nothing is copied into the database: an empty setting simply defers to the
	 * theme's declared brand, so switching themes picks up the new brand with no
	 * stale rows to reconcile. Token keys use the setting-style name
	 * (jy_color_primary) and map to the CSS property by --{name-with-dashes}.
	 */
	protected function render_brand_token_overrides() {
		$settings = Globalvars::get_instance();

		// Layer 2: brand tokens declared by the rendering theme.
		$resolved = [];
		try {
			$theme = ThemeHelper::getInstance($this->get_render_theme());
			$resolved = $theme->brandTokens();
		} catch (Exception $e) {
			// No resolvable theme/manifest — fall through to settings only.
		}

		// Layer 3: the look's tokens, one step above the page theme's.
		$look = $this->get_look();
		if ($look !== null) {
			foreach ($look->brandTokens() as $name => $val) { $resolved[$name] = $val; }
		}

		// Layer 4: admin overrides. Only the settings-backed colour tokens have
		// stg_settings rows; a non-empty value wins over the theme's declaration.
		$setting_backed = [
			'jy_color_primary', 'jy_color_primary_hover', 'jy_color_primary_text',
			'jy_color_surface', 'jy_color_bg',
		];
		foreach ($setting_backed as $name) {
			$val = $settings->get_setting($name, false, true);
			if (is_string($val) && $val !== '') { $resolved[$name] = $val; }
		}

		// Emit, validating each name and value for the CSS context.
		$overrides = [];
		foreach ($resolved as $name => $val) {
			if (!is_string($name) || !preg_match('/^jy_[a-z0-9_]+$/', $name)) { continue; }
			if (!self::is_safe_css_token_value($val)) { continue; }
			$prop = '--' . str_replace('_', '-', $name);
			$overrides[] = '  ' . $prop . ': ' . trim($val) . ';';
		}

		if (empty($overrides)) { return; }
		echo '<style id="jy-brand-tokens">:root {' . "\n" . implode("\n", $overrides) . "\n" . '}</style>' . "\n"; // jy-allow-style: server-computed brand tokens, validated above
	}

	/**
	 * Transport-level response headers, sent once per page from the constructor
	 * and again from public_header_common() for pages that build their own
	 * response: the HTTPS redirect and HSTS under protocol_mode, the always-on
	 * MIME and cross-domain headers, the toggleable X-Frame-Options and
	 * Referrer-Policy, and the Content-Security-Policy (csp_header()).
	 */
	protected function send_transport_headers($settings) {
		// A page built on the command line (a test, a task rendering a view)
		// has no HTTP response to put headers on.
		if (PHP_SAPI === 'cli') {
			return;
		}
		//https://blog.vnaik.com/posts/web-attacks.html
		// Check protocol_mode for HTTPS redirect
		$protocol_mode = $settings->get_setting('protocol_mode', false, true); // fail_silently = true
		if($protocol_mode === 'https_redirect'){
			require_once(__DIR__ . '/LibraryFunctions.php');
			if(!LibraryFunctions::isSecure()){
				$location = 'https://' . $_SERVER['HTTP_HOST'] . $_SERVER['REQUEST_URI'];
				header('HTTP/1.1 301 Moved Permanently');
				header('Location: ' . $location);
				exit;
			}
		}
		// HSTS on every page reached over HTTPS, whatever the mode, unless the
		// site is HTTP only (LibraryFunctions::hsts_policy()). A page the cache
		// answers is sent the same line by StaticPageCache::serve().
		$hsts = LibraryFunctions::hsts_policy($settings);
		if ($hsts !== '' && LibraryFunctions::isSecure()) {
			header('Strict-Transport-Security: ' . $hsts);
		}
		// X-Content-Type-Options is always sent (prevents MIME sniffing)
		header('X-Content-Type-Options: nosniff');
		// X-Permitted-Cross-Domain-Policies is always sent (prevents Flash/PDF cross-domain requests)
		header('X-Permitted-Cross-Domain-Policies: none');

		// X-Frame-Options only if enabled in settings (prevents clickjacking)
		if ($settings->get_setting('enable_x_frame_options', false, true)) {
			header('X-Frame-Options: SAMEORIGIN');
		}

		// Referrer-Policy only if enabled in settings (controls URL leakage).
		// A page that has already set one keeps it: a page whose address
		// carries a token sends no-referrer, which this must not loosen.
		if ($settings->get_setting('enable_referrer_policy', false, true)) {
			$has_policy = false;
			foreach (headers_list() as $sent_header) {
				if (stripos($sent_header, 'Referrer-Policy:') === 0) { $has_policy = true; break; }
			}
			if (!$has_policy) {
				header('Referrer-Policy: strict-origin-when-cross-origin');
			}
		}

		// Content-Security-Policy, and with csp_strict_scripts the strict one
		// beside it or in its place. See csp_headers().
		$csp_headers = self::csp_headers(
			(bool)$settings->get_setting('enable_csp', false, true),
			(bool)$settings->get_setting('csp_report_only', false, true),
			(string)$settings->get_setting('csp_strict_scripts', false, true),
			$this->csp_connect_origins,
			array_merge($this->csp_form_origins,
				self::site_form_origins((string)$settings->get_setting('csp_form_hosts', false, true))),
			self::uses_google_captcha($settings)
		);
		// This runs twice for some pages, so whatever an earlier call sent
		// goes first. Then each is added without replacing: two Report-Only
		// headers (csp_report_only with the strict one in report mode) are two
		// policies, and both are kept.
		header_remove('Content-Security-Policy');
		header_remove('Content-Security-Policy-Report-Only');
		foreach (self::csp_headers_with_frame_only($csp_headers, $this->csp_frame_only) as $csp) {
			header($csp[0] . ': ' . $csp[1], false);
		}
	}

	/**
	 * The Content-Security-Policy this site sends, as directive => sources.
	 *
	 * Tells the browser where scripts, styles, frames and the rest may come
	 * from, so an injected script or an exfiltration to an unlisted host is
	 * stopped by the browser itself. 'unsafe-inline' stays for scripts and
	 * styles because FormWriter output, the views and the plugins rely on
	 * inline handlers and style blocks throughout. The strict policy, which
	 * drops it for scripts, is this one called with $strict (csp_headers(),
	 * csp_strict_scripts). What the standard policy does close: scripts, styles, fonts, frames and fetches
	 * from any host not listed here, plugins and objects entirely, and framing
	 * by other sites.
	 *
	 * Every host here is a single-purpose vendor the platform itself embeds:
	 * the payment providers (script, checkout frames, their API calls, the
	 * redirect form), hCaptcha, YouTube and Vimeo players, and
	 * Google Fonts (stylesheet + font files) — plus, in frame-src only, the
	 * embeddable products operators paste into content. There is deliberately no
	 * general-purpose script CDN (cdnjs, jsdelivr, unpkg, code.jquery.com,
	 * cdn.tailwindcss.com): allowing one lets an injected tag load any library
	 * that CDN hosts, including the ones written to defeat a CSP, so the
	 * allowlist would be worth nothing. Every library the platform uses ships
	 * under assets/vendor or the theme; plugins load every asset locally.
	 * Google's reCAPTCHA is named only on a site that uses it, and by its own
	 * files, never by its hosts: www.google.com and www.gstatic.com serve many
	 * other scripts, some of which run whatever their address tells them to.
	 * Images and media stay open to any https host — operator content and
	 * the mail reader load them from everywhere (security_inventory.md S8).
	 *
	 * A page that calls one more host from its own script names it with
	 * allow_connect_origin(), and $extra_connect carries it into connect-src for
	 * that render only. Nothing else in the policy moves.
	 *
	 * tests/security/csp_header_test.php pins the shape, including the
	 * absence of a script CDN and of a bare https: in connect-src.
	 *
	 * A page whose form's POST answers with a redirect to one more host names
	 * it with allow_form_action_origin(): form-action governs that redirect
	 * too, so without it the browser blocks the hop (the services Connect
	 * approval, which hands the linking site its key at the site's own address).
	 *
	 * With $strict, the strict policy (specs/strict_script_policy.md):
	 * script-src loses 'unsafe-inline' and names no nonce, so the browser runs
	 * no inline script and no inline handler at all, only files from the site
	 * and the vendor hosts. Every script the site sends lives in a file.
	 *
	 * @param string[] $extra_connect origins (scheme://host[:port]) this render adds to connect-src
	 * @param string[] $extra_form    origins this render adds to form-action
	 * @param bool     $strict        the strict policy: no inline script at all
	 * @param bool     $google_captcha this site shows Google's reCAPTCHA (uses_google_captcha()):
	 *                                script-src names the files that box loads (GOOGLE_CAPTCHA_SCRIPTS)
	 */
	public static function csp_policy(array $extra_connect = array(), array $extra_form = array(), bool $strict = false,
			bool $google_captcha = false) {
		$policy = array(
			'default-src'     => array("'self'"),
			'script-src'      => array("'self'", "'unsafe-inline'",
				// Compiling WebAssembly, and nothing else: JS eval() stays
				// blocked. The vendored Argon2id (assets/vendor/argon2) is WASM,
				// and a client-custody vault's passphrase runs through it.
				"'wasm-unsafe-eval'",
				'https://js.stripe.com',
				'https://www.paypal.com', 'https://www.paypalobjects.com',
				'https://hcaptcha.com', 'https://*.hcaptcha.com',
				// Cloudflare injects its Web Analytics beacon at the edge on a
				// zone that has it on; the proxy already carries every byte of
				// the site, so its own beacon host adds no trust. Turn the
				// beacon itself off in the Cloudflare zone, not here.
				'https://static.cloudflareinsights.com'),
			'style-src'       => array("'self'", "'unsafe-inline'",
				'https://fonts.googleapis.com',
				'https://hcaptcha.com', 'https://*.hcaptcha.com'),
			'img-src'         => array("'self'", 'data:', 'blob:', 'https:'),
			'font-src'        => array("'self'", 'data:', 'https://fonts.gstatic.com'),
			'media-src'       => array("'self'", 'blob:', 'https:'),
			'connect-src'     => array("'self'",
				'https://api.stripe.com', 'https://r.stripe.com', 'https://m.stripe.network',
				'https://www.paypal.com', 'https://www.sandbox.paypal.com', 'https://*.paypal.com',
				'https://hcaptcha.com', 'https://*.hcaptcha.com',
				// The path, not the host: it is what Google's reCAPTCHA
				// instructions ask for, and a script gets no fetch to the
				// rest of www.google.com.
				'https://www.google.com/recaptcha/',
				'https://cloudflareinsights.com'),
			'frame-src'       => array("'self'",
				'https://js.stripe.com', 'https://hooks.stripe.com', 'https://checkout.stripe.com',
				'https://m.stripe.network',
				'https://www.paypal.com', 'https://www.sandbox.paypal.com',
				'https://hcaptcha.com', 'https://*.hcaptcha.com',
				'https://www.google.com', 'https://recaptcha.google.com',
				'https://www.youtube.com', 'https://www.youtube-nocookie.com',
				'https://player.vimeo.com',
				// Embeddable products an operator pastes into content. A frame
				// is walled off from the page, so a single-product frame host
				// is safe to list even if that vendor is compromised; the same
				// is not true of a script host, so this block is frames only.
				'https://fast.wistia.net', 'https://fast.wistia.com', 'https://www.loom.com',
				'https://player.twitch.tv', 'https://clips.twitch.tv',
				'https://open.spotify.com', 'https://w.soundcloud.com',
				'https://calendly.com', 'https://*.typeform.com',
				'https://docs.google.com', 'https://calendar.google.com', 'https://www.eventbrite.com',
				'https://www.openstreetmap.org', 'https://codepen.io'),
			'worker-src'      => array("'self'", 'blob:'),
			'object-src'      => array("'none'"),
			'base-uri'        => array("'self'"),
			// form-action also governs where a POST may be redirected to in
			// Chrome, so the OAuth consent hops (a POST mints the state, then
			// redirects to the provider) are listed alongside the payment redirects.
			'form-action'     => array("'self'", 'https://www.paypal.com', 'https://www.sandbox.paypal.com',
				'https://checkout.stripe.com',
				'https://accounts.google.com', 'https://login.linode.com',
				'https://cloud.digitalocean.com', 'https://dnsimple.com'),
			'frame-ancestors' => array("'self'"),
		);
		if ($google_captcha) {
			array_push($policy['script-src'], ...self::GOOGLE_CAPTCHA_SCRIPTS);
		}
		if ($strict) {
			$policy['script-src'] = array_values(array_diff($policy['script-src'], array("'unsafe-inline'")));
			// The first 40 characters of a refused script or handler come with
			// its report, so the report says which one it was.
			$policy['script-src'][] = "'report-sample'";
		}
		foreach ($extra_connect as $origin) {
			$origin = self::normalize_connect_origin((string)$origin);
			if ($origin !== null && !in_array($origin, $policy['connect-src'], true)) {
				$policy['connect-src'][] = $origin;
			}
		}
		foreach ($extra_form as $origin) {
			$origin = self::normalize_connect_origin((string)$origin);
			if ($origin !== null && !in_array($origin, $policy['form-action'], true)) {
				$policy['form-action'][] = $origin;
			}
		}
		return $policy;
	}

	/**
	 * What Google's reCAPTCHA box loads, for script-src: api.js, and the release
	 * files api.js itself asks for.
	 */
	const GOOGLE_CAPTCHA_SCRIPTS = array(
		'https://www.google.com/recaptcha/api.js',
		'https://www.gstatic.com/recaptcha/releases/',
	);

	/**
	 * Whether this site shows Google's reCAPTCHA: both of its keys are set. The
	 * settings page previews the box from then on, beside hCaptcha too, which is
	 * the one a form shows when both are set up.
	 */
	public static function uses_google_captcha($settings): bool {
		return (string)$settings->get_setting('captcha_public', false, true) !== ''
			&& (string)$settings->get_setting('captcha_private', false, true) !== '';
	}

	/**
	 * $origin in the one shape a connect-src source may take here —
	 * scheme://host[:port], lower-case, http or https — or null for anything
	 * else. A path, a query, a wildcard, a quote, whitespace or a semicolon
	 * never reaches the header, so a stored value cannot widen the policy or
	 * break out of it.
	 */
	public static function normalize_connect_origin(string $origin): ?string {
		$origin = strtolower(trim($origin));
		if (!preg_match('#^https?://([a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*|\[[0-9a-f:.]+\])(:[0-9]{1,5})?$#', $origin)) {
			return null;
		}
		return $origin;
	}

	/**
	 * The addresses the operator lets this site's forms post to (setting
	 * csp_form_hosts, one per line), for a form pasted into content such as a
	 * Mailchimp sign-up. Only an exact https origin counts: anything else,
	 * a wildcard or http included, is dropped. A trailing slash is ignored.
	 *
	 * @return string[]
	 */
	public static function site_form_origins(string $value): array {
		$origins = array();
		foreach (preg_split('/[\s,]+/', $value, -1, PREG_SPLIT_NO_EMPTY) as $line) {
			$origin = self::normalize_connect_origin(rtrim($line, '/'));
			if ($origin !== null && strpos($origin, 'https://') === 0 && !in_array($origin, $origins, true)) {
				$origins[] = $origin;
			}
		}
		return $origins;
	}

	/** Origins this render adds to connect-src (allow_connect_origin()). */
	protected $csp_connect_origins = array();

	/** The one frame source this render allows, in place of the site's list (restrict_frames_to()). */
	protected $csp_frame_only = null;

	/**
	 * The CSP headers of a render that holds frames from $source alone: each
	 * policy's frame-src narrowed to it, and one more policy of its own,
	 * enforced whatever the site's settings say (enable_csp off, report-only
	 * on): frame-src $source. A second policy can only narrow, so a site with
	 * no policy still keeps the frame on its route.
	 *
	 * @param array<int, array{0:string, 1:string}> $headers as csp_headers() returns them
	 * @return array<int, array{0:string, 1:string}>
	 */
	public static function csp_headers_with_frame_only(array $headers, ?string $source): array {
		if ($source === null) {
			return $headers;
		}
		foreach ($headers as $i => $csp) {
			$headers[$i][1] = self::with_frame_only($csp[1], $source);
		}
		$headers[] = array('Content-Security-Policy', 'frame-src ' . $source);
		return $headers;
	}

	/** A policy value with its frame-src naming $source alone (restrict_frames_to()). */
	public static function with_frame_only(string $policy, string $source): string {
		return (string)preg_replace('~(^|;\s*)frame-src [^;]*~', '$1frame-src ' . $source, $policy);
	}

	/**
	 * Let this page hold frames from $source alone (a full https URL with a
	 * path, e.g. the framed route of a sandboxed plugin's page), before the
	 * headers are sent: frame-src names only it, so a frame on the page can
	 * be navigated nowhere else (specs/sandboxed_php_plugins.md design 9). Any
	 * other shape is ignored.
	 */
	public function restrict_frames_to(string $source): void {
		if (preg_match('~^https://[A-Za-z0-9.\-]+(:[0-9]{1,5})?/[A-Za-z0-9_/\-]*$~D', $source)) {
			$this->csp_frame_only = $source;
		}
	}

	/** Origins this render adds to form-action (allow_form_action_origin()). */
	protected $csp_form_origins = array();

	/**
	 * Let this page's form POST be answered with a redirect to $origin
	 * (scheme://host[:port]), before the headers are sent. For one page and
	 * one destination it has already checked: the services Connect approval
	 * names the linking site's own address. Any other shape is ignored.
	 */
	public function allow_form_action_origin(string $origin): void {
		$origin = self::normalize_connect_origin($origin);
		if ($origin !== null && !in_array($origin, $this->csp_form_origins, true)) {
			$this->csp_form_origins[] = $origin;
		}
	}

	/**
	 * Let this page's own script call $origin (scheme://host[:port]), before
	 * public_header() / admin_header() sends the headers. For one page and one
	 * person: the mailbox reader names the model host its owner registered. An
	 * origin in any other shape is ignored (normalize_connect_origin()).
	 */
	public function allow_connect_origin(string $origin): void {
		$origin = self::normalize_connect_origin($origin);
		if ($origin !== null && !in_array($origin, $this->csp_connect_origins, true)) {
			$this->csp_connect_origins[] = $origin;
		}
	}

	/**
	 * The CSP header to send for a pair of settings, or null for none.
	 *
	 * @param bool $enabled     enable_csp
	 * @param bool $report_only csp_report_only — Content-Security-Policy-Report-Only,
	 *                          which logs violations to the browser console and
	 *                          blocks nothing, so a policy can be watched before
	 *                          it is enforced
	 * @param string[] $extra_connect origins this render adds to connect-src
	 * @param string[] $extra_form    origins this render adds to form-action
	 * @param bool     $google_captcha as csp_policy()
	 * @return array|null [header name, header value]
	 */
	public static function csp_header($enabled, $report_only, array $extra_connect = array(), array $extra_form = array(),
			bool $google_captcha = false) {
		if (!$enabled) {
			return null;
		}
		return array(
			$report_only ? 'Content-Security-Policy-Report-Only' : 'Content-Security-Policy',
			self::csp_value(self::csp_policy($extra_connect, $extra_form, false, $google_captcha), $report_only),
		);
	}

	/**
	 * A policy as a header value. A report-only policy leaves out
	 * frame-ancestors: browsers ignore it there (Safari says so on every page),
	 * and X-Frame-Options still stops other sites framing the page.
	 *
	 * @param array<string, string[]> $policy directive => sources, as csp_policy() returns
	 * @param bool $report_only whether it goes out as Content-Security-Policy-Report-Only
	 * @param string[] $extra whole directives appended as written
	 */
	private static function csp_value(array $policy, bool $report_only, array $extra = array()): string {
		$parts = array();
		foreach ($policy as $directive => $sources) {
			if ($report_only && $directive === 'frame-ancestors') {
				continue;
			}
			$parts[] = $directive . ' ' . implode(' ', $sources);
		}
		return implode('; ', array_merge($parts, $extra));
	}

	/** Where a browser sends what the strict policy refused (CspReport::dispatchPreAuth()). */
	const CSP_REPORT_PATH = '/api/v1/csp-report';

	/**
	 * Every CSP header to send, as [name, value] pairs.
	 *
	 * csp_strict_scripts says what becomes of the strict policy
	 * (csp_policy() with $strict):
	 *   off     - not sent; the standard policy alone, as csp_header() says.
	 *   report  - the standard policy stays as it is, and the strict one goes
	 *             beside it as Content-Security-Policy-Report-Only: nothing
	 *             more is blocked, and the browser reports every inline script
	 *             and handler the strict one would refuse.
	 *   enforce - the strict policy in place of the standard one, still
	 *             report-only while csp_report_only is on.
	 * The strict policy names CSP_REPORT_PATH, so its refusals reach the
	 * site in both modes. Nothing is sent while enable_csp is off.
	 *
	 * @param string $strict csp_strict_scripts: off, report or enforce (anything else is off)
	 * @param bool $google_captcha as csp_policy()
	 * @return array<int, array{0: string, 1: string}>
	 */
	public static function csp_headers($enabled, $report_only, string $strict, array $extra_connect = array(), array $extra_form = array(),
			bool $google_captcha = false) {
		if (!$enabled) {
			return array();
		}
		if ($strict !== 'report' && $strict !== 'enforce') {
			return array(self::csp_header(true, $report_only, $extra_connect, $extra_form, $google_captcha));
		}
		$strict_policy = self::csp_policy($extra_connect, $extra_form, true, $google_captcha);
		$report_uri = array('report-uri ' . self::CSP_REPORT_PATH);
		if ($strict === 'report') {
			return array(
				self::csp_header(true, $report_only, $extra_connect, $extra_form, $google_captcha),
				array('Content-Security-Policy-Report-Only', self::csp_value($strict_policy, true, $report_uri)),
			);
		}
		return array(array(
			$report_only ? 'Content-Security-Policy-Report-Only' : 'Content-Security-Policy',
			self::csp_value($strict_policy, (bool)$report_only, $report_uri),
		));
	}

	/**
	 * Whether a brand-token value is safe to emit inside a <style> declaration.
	 * Allows only the conservative CSS value charset used by colours, lengths,
	 * numbers, keywords, var() references, and font stacks — which excludes the
	 * characters ( ; { } < > \ @ and control chars) that could break out of the
	 * declaration or inject markup.
	 */
	private static function is_safe_css_token_value($val): bool {
		if (!is_string($val)) { return false; }
		$val = trim($val);
		if ($val === '' || strlen($val) > 200) { return false; }
		return (bool) preg_match('~^[#A-Za-z0-9 ,.\'"()%/-]+$~', $val);
	}

	public function public_header_common($options=array()) {
		
		if(!isset($options['is_404'])){
			$options['is_404'] = 0;
		}		
		$session = SessionControl::get_instance();
		$settings = Globalvars::get_instance();
		
		// SECURITY HEADERS — must run before ANY output below (the admin-bar
		// style or script tags echoed for admins), or header() warns "headers already sent".
		// Check protocol_mode for HTTPS redirect (duplicate check for safety)
		$this->send_transport_headers($settings);

		// A page whose address carries a credential (a share token, a one-time
		// code from an email) says so ('credential_in_address' => true). The
		// address then goes nowhere: no Referer carries it to the next site, no
		// analytics script reads it, no page-view row records it, and no search
		// engine is invited to index it. Nor is it kept in the page cache.
		if (!empty($options['credential_in_address'])) {
			if (PHP_SAPI !== 'cli' && !headers_sent()) {
				header('Referrer-Policy: no-referrer');
			}
			$options['tracking_code'] = false;
			$options['is_valid_page'] = false;
			// And the page is built for each visitor, never kept in the page
			// cache: a kept copy outlives the link (one taken back, one whose
			// password was typed), and the cache's index names every address it
			// holds.
			StaticPageCache::skipThisRequest();
		}

		// App display mode: tag the body so page CSS can adapt to chrome-less
		// rendering (the jy-app-mode hook). Themes omit the chrome server-side
		// via show_site_chrome(); this class is the styling hook.
		if (!$this->show_site_chrome()) {
			echo '<meta name="joinery-body-class" content="jy-app-mode">' . "\n";   // base.js adds it
		}

		// Floating Admin chip: gives a permission-5+ user browsing the public
		// site a one-click path into the admin area. Member pages already carry
		// an Admin header button and admin pages are the destination, so
		// neither shows the chip (see should_show_admin_chip()).
		if ($this->should_show_admin_chip()) {
			$this->render_admin_chip_css();
			// base.js moves it to the end of <body>
			echo '<template data-jy-body-insert="beforeend">' . $this->get_admin_chip_html() . '</template>';
		}

		// Managed-domain take-ownership notice: a deployment whose domain was
		// registered for it at checkout has to move that domain into its
		// owner's registrar account before it expires, or the name lapses and
		// takes the site and its email with it. Shown to the people who run
		// the site (permission 5+) and never to its visitors — a customer's
		// readers have no business seeing their host's renewal chore. Injected
		// the same way the admin chip is, so one call site serves every theme.
		if (Access::permits(Access::staffLevel(), $session) && !$session->is_app_session()
				&& ManagedDomainNotice::applies() && !$this->on_admin_path()) {
			$notice = ManagedDomainNotice::render();
			if ($notice !== '') {
				// base.js moves it to the top of <body>
				echo '<template data-jy-body-insert="afterbegin">' . $notice . '</template>';
			}
		}

		// A DNS account recovery waiting on the signed-in account: its own
		// sessions see it on every page, with the button that stops it. Admin
		// pages show the same through AdminNotices.
		if ($session->is_logged_in() && !$this->on_admin_path()) {
			try {
				$recovery_banner = DnsRecoveryNotice::accountBanner();
			} catch (Throwable $e) {
				$recovery_banner = '';
				error_log('DnsRecoveryNotice::accountBanner: ' . $e->getMessage());
			}
			if ($recovery_banner !== '') {
				// base.js moves it to the top of <body>
				echo '<template data-jy-body-insert="afterbegin">' . $recovery_banner . '</template>';
			}
		}

		// NOTE: Do not default $options['title'] / $options['meta_description'] here.
		// global_includes_top() runs the full precedence chain (override → options →
		// inferred → site setting). Pre-populating $options would short-circuit inference.

		if(empty($options['noheader']) && !$options['is_404'] && ($options['is_valid_page'] ?? false) ){
			//TRACKING
			if(!Access::permits(Access::staffLevel(), $session)){
				$session->save_visitor_event(1, $options['is_404']);
			}
		}
		
		return $options;
	}
	
	static function alert($title, $content, $type){
		return static::renderAlert($title, $content, $type);
	}

	/**
	 * Render the pending messages addressed to one named slot on this page.
	 *
	 * A message says which box it belongs to through its `identifier`
	 * ('loginbox', 'userbox', 'addressbox', …), and a page renders the slots it
	 * owns:
	 *
	 *   echo $page->render_messages('userbox');
	 *
	 * Showing a message is what spends it — this marks what it emitted, and the
	 * footer clears those. Reading messages without rendering them leaves them
	 * pending for the next page that does show them, which is why nothing else
	 * needs to be careful about fetching.
	 *
	 * Markup comes from static::alert(), so a theme's own alert styling applies
	 * unchanged.
	 *
	 * @param string|null $identifier The slot to render; NULL renders every
	 *                                message matching this page.
	 * @param int|null $display_location Location filter; NULL for all.
	 * @return string HTML, empty when nothing is pending.
	 */
	public function render_messages($identifier = NULL, $display_location = DisplayMessage::MESSAGE_DISPLAY_IN_PAGE) {
		$session = SessionControl::get_instance();
		$messages = $session->get_messages(
			$_SERVER['REQUEST_URI'] ?? '',
			$display_location,
			$identifier
		);

		$out = '';
		foreach ($messages as $message) {
			// An error message ends with a "Report a problem" link.
			$report = $message->report_link_html();
			$out .= static::alert(
				$message->message_title,
				$message->message . ($report !== '' ? ' ' . $report : ''),
				$message->get_message_class()
			);
		}

		$session->mark_shown($messages);
		return $out;
	}

	/**
	 * Render the site logo (image + text fallback)
	 * Override in theme-specific PublicPage subclasses for custom markup
	 */
	public function get_logo() {
		$settings = Globalvars::get_instance();
		if ($settings->get_setting('logo_link')) {
			echo '<img src="' . htmlspecialchars($settings->get_setting('logo_link'), ENT_QUOTES, 'UTF-8') . '" alt="' . htmlspecialchars($settings->get_setting('site_name'), ENT_QUOTES, 'UTF-8') . '" class="logo-img">';
		}
		echo '<span class="logo-text">' . htmlspecialchars($settings->get_setting('site_name'), ENT_QUOTES, 'UTF-8') . '</span>';
	}

	/**
	 * Where someone without an account is sent to get one: the sign-up form, or
	 * null while the site takes no sign-ups. The sign-in page, the welcome page
	 * and the header read it. Override in a theme's PublicPage where people
	 * start somewhere else, such as a page of plans.
	 */
	public function sign_up_link(): ?string {
		return Globalvars::get_instance()->get_setting('register_active', false, true) ? '/register' : null;
	}

	/**
	 * Render an alert/notification message
	 * Override in subclasses for framework-specific markup
	 *
	 * @param string $title Alert title
	 * @param string $content Alert body content
	 * @param string $type Alert type: 'error', 'warn', 'success'
	 * @return string HTML output
	 */
	protected static function renderAlert($title, $content, $type){
		$type_class = $type;
		if ($type === 'warn') $type_class = 'warning';

		$output = '<div class="alert alert-' . $type_class . '" role="alert">';
		if ($title) {
			$output .= '<h4>' . htmlspecialchars($title) . '</h4>';
		}
		$output .= '<p>' . $content . '</p>';
		$output .= '</div>';

		return $output;
	}

	/**
	 * Render a small styled action button (POST form submit) for use inside table rows.
	 *
	 * @param string $label   Button text
	 * @param string $url     Form action URL (may include query params)
	 * @param array  $options Optional:
	 *   'hidden'  => array of name=>value hidden fields to include
	 *   'confirm' => string JS confirm message before submitting
	 *   'class'   => additional CSS classes for the button
	 * @return string HTML
	 */
	/**
	 * A pasteable value with a Copy button: a readonly input (click selects
	 * all, so manual copy still works) beside a button wired to the base.js
	 * data-jy-copy handler. Use wherever the user is expected to carry a value
	 * into another system (DNS records, keys, URLs).
	 *
	 * @return string HTML
	 */
	static function copy_field($value) {
		$esc = htmlspecialchars($value);
		return '<span class="jy-copyfield">'
			. '<input type="text" class="form-control form-control-sm" readonly value="' . $esc . '" data-jy-select-all>'
			. '<button type="button" class="btn btn-sm btn-outline-secondary" data-jy-copy="' . $esc . '">Copy</button>'
			. '</span>';
	}

	/**
	 * Why the session may not use a control, or null when it may (spec
	 * declared_permissions 3.7). A control names what it acts on, so the page
	 * offers what the server allows and nothing else:
	 *
	 *   'requires' => 8 | 'personal:write' | 'api:{action}' | 'page:{path}'
	 *                 a level, a class and verb, an API action (its declared
	 *                 level), or the admin page a POST goes to (its level)
	 *   'model' => $row, 'verb' => 'write' | 'soft_delete' | 'permanent_delete'
	 *                 the row's own rule (can_write(), can_delete())
	 */
	public static function action_refusal(array $options): ?string {
		$session = SessionControl::get_instance();
		if (isset($options['model']) && $options['model'] instanceof SystemBase) {
			$row = $options['model'];
			$verb = (string)($options['verb'] ?? 'write');
			$allowed = $verb === 'write' ? $row->can_write($session) : $row->can_delete($session, $verb === 'permanent_delete');
			if ($allowed) return null;
			$needed = $row::access_level($verb === 'write' ? 'write' : $verb);
			// At the level, it is the row's own rule that said no (a user's target rule, a room's members).
			return Access::allows($needed, (int)$session->get_permission()) ? 'Not allowed for this row.' : self::needs_level_note($needed);
		}
		if (array_key_exists('requires', $options)) {
			$requirement = $options['requires'];
			if (is_string($requirement) && strpos($requirement, 'api:') === 0) {
				$requirement = self::api_action_level(substr($requirement, 4));
				if ($requirement === null) return 'This action is not available.';
			} elseif (is_string($requirement) && strpos($requirement, 'page:') === 0) {
				$requirement = AdminPageAccess::levelForPath(substr($requirement, 5)) ?? AdminPageAccess::UNDECLARED_LEVEL;
			}
			$needed = Access::level($requirement);
			return Access::allows($needed, (int)$session->get_permission()) ? null : self::needs_level_note($needed);
		}
		return null;
	}

	/**
	 * Whether the session may open an admin page (its level,
	 * AdminPageAccess::levelForPath()): for a link a page offers to another.
	 */
	public static function may_open(string $path): bool {
		$level = AdminPageAccess::levelForPath($path) ?? AdminPageAccess::UNDECLARED_LEVEL;
		return Access::allows($level, (int)SessionControl::get_instance()->get_permission());
	}

	/**
	 * A user's name for an admin page: a link to their user page when the
	 * session may open it, else the name alone. $user is a User or a user id;
	 * $label is plain text (escaped here), the user's display name when null.
	 */
	public static function admin_user_link($user, ?string $label = null): string {
		$id = is_object($user) ? (int)$user->key : (int)$user;
		if ($label === null) {
			$label = is_object($user) ? $user->display_name() : 'User #' . $id;
		}
		$text = htmlspecialchars($label, ENT_QUOTES, 'UTF-8');
		if (!$id || !self::may_open('/admin/admin_user')) return $text;
		return '<a href="/admin/admin_user?usr_user_id=' . $id . '">' . $text . '</a>';
	}

	/** "Needs level 8 (Admin)." */
	private static function needs_level_note(int $level): string {
		return 'Needs level ' . $level . ' (' . Access::levelName($level) . ').';
	}

	/** A control the session may not use: drawn disabled, saying why. */
	private static function refused_button(string $label, string $why, string $class): string {
		return '<button type="button" class="' . htmlspecialchars($class) . '" disabled title="' . htmlspecialchars($why) . '">'
			. htmlspecialchars($label) . '</button> <small class="jy-needs-level">' . htmlspecialchars($why) . '</small>';
	}

	/**
	 * The level an API action ('{action}' or '{plugin}/{action}') declares,
	 * read from its descriptor, or null when there is no such action.
	 */
	public static function api_action_level(string $action) {
		static $levels = array();
		if (array_key_exists($action, $levels)) return $levels[$action];
		if (!preg_match('#^(?:([a-z0-9_]+)/)?([a-z0-9_]+)$#', $action, $m)) return $levels[$action] = null;
		$rel = ($m[1] !== '' ? "plugins/{$m[1]}/logic/" : 'logic/') . $m[2] . '_logic.php';
		$file = PathHelper::getIncludePath($rel);
		$fn = $m[2] . '_logic_descriptor';
		if (!is_file($file) || !preg_match('/function\s+' . $fn . '\s*\(/', (string)file_get_contents($file))) {
			return $levels[$action] = null;
		}
		ob_start();
		try { require_once($file); } finally { ob_end_clean(); }
		$meta = function_exists($fn) ? $fn() : array();
		return $levels[$action] = $meta['auth']['min_user_permission'] ?? 0;
	}

	/**
	 * A button for JavaScript to wire to an API action (data-jy-api-action):
	 * drawn disabled, saying why, when the session is below the action's
	 * declared level. $attrs are more attributes for the button.
	 */
	public static function api_action_button(string $label, string $action, array $attrs = array()): string {
		$class = (string)($attrs['class'] ?? 'btn btn-soft-default btn-sm');
		$refused = self::action_refusal(array('requires' => 'api:' . $action));
		if ($refused !== null) {
			return self::refused_button($label, $refused, $class);
		}
		$html = '<button type="button" data-jy-api-action="' . htmlspecialchars($action) . '"';
		foreach ($attrs as $name => $value) {
			$html .= ' ' . htmlspecialchars((string)$name) . '="' . htmlspecialchars((string)$value) . '"';
		}
		return $html . '>' . htmlspecialchars($label) . '</button>';
	}

	/**
	 * A single-button POST form. Options: hidden (name => value), class,
	 * confirm (a message the system modal, JoineryModal, asks before posting),
	 * confirm_typed (a phrase the modal makes the person type first),
	 * confirm_label and confirm_style (the modal's confirm button: its words,
	 * and its style, e.g. 'danger' or 'primary'), and requires, or model and
	 * verb (action_refusal(): below them the button is drawn disabled).
	 * disabled draws it disabled for a page script to enable once it may be
	 * pressed; the handler still decides. switch (true or false) draws the
	 * button as an on/off switch in that state, with the label beside it:
	 * pressing it posts the action that flips it.
	 *
	 * @return string HTML
	 */
	static function action_button($label, $url, $options = []) {
		$refused = self::action_refusal($options);
		if ($refused !== null) {
			return self::refused_button($label, $refused, isset($options['class']) ? (string)$options['class'] : 'btn btn-soft-default btn-sm');
		}
		$hidden_fields = isset($options['hidden']) ? $options['hidden'] : [];
		$confirm_msg   = isset($options['confirm']) ? $options['confirm'] : '';
		$typed_phrase  = isset($options['confirm_typed']) ? $options['confirm_typed'] : '';
		$extra_class   = isset($options['class'])   ? ' ' . $options['class'] : '';

		// The kit's confirm (base.js, data-jy-confirm): no inline handler, so
		// the strict script policy runs it. The button submits its own form
		// (an empty data-jy-submit) once the person confirms.
		$btn_confirm = '';
		if ($confirm_msg) {
			$btn_confirm = ' data-jy-confirm="' . htmlspecialchars($confirm_msg, ENT_QUOTES) . '" data-jy-submit=""';
			if ($typed_phrase) {
				$btn_confirm .= ' data-jy-confirm-typed="' . htmlspecialchars($typed_phrase, ENT_QUOTES) . '"';
			}
			if (!empty($options['confirm_label'])) {
				$btn_confirm .= ' data-jy-confirm-label="' . htmlspecialchars((string)$options['confirm_label'], ENT_QUOTES) . '"';
			}
			if (!empty($options['confirm_style'])) {
				$btn_confirm .= ' data-jy-confirm-style="' . htmlspecialchars((string)$options['confirm_style'], ENT_QUOTES) . '"';
			}
		}

		$html = '<form method="POST" action="' . htmlspecialchars($url) . '" style="display:inline;">';
		foreach ($hidden_fields as $name => $value) {
			$html .= '<input type="hidden" name="' . htmlspecialchars((string)$name) . '" value="' . htmlspecialchars((string)$value) . '">';
		}
		$btn_class = ($extra_class !== '') ? ltrim($extra_class) : 'btn btn-soft-default btn-sm';
		$btn_type  = $confirm_msg ? 'button' : 'submit';
		$btn_switch = '';
		$btn_inner  = htmlspecialchars($label);
		if (array_key_exists('switch', $options)) {
			$btn_class  = 'jy-switch-button' . $extra_class;
			$btn_switch = ' role="switch" aria-checked="' . ($options['switch'] ? 'true' : 'false') . '"';
			$btn_inner  = '<span class="jy-switch-track" aria-hidden="true"></span><span class="jy-switch-label">' . $btn_inner . '</span>';
		}
		$html .= '<button type="' . $btn_type . '" class="' . htmlspecialchars($btn_class) . '"' . $btn_switch . $btn_confirm
			. (!empty($options['disabled']) ? ' disabled' : '') . '>' . $btn_inner . '</button>';
		$html .= '</form>';

		return $html;
	}

	public function public_footer($options=array()) {
		$session = SessionControl::get_instance();
		$session->clear_clearable_messages();
	}

	/**
	 * Render tracking code with consent wrapping
	 * Should be called in the footer before closing </body> tag
	 *
	 * @return string Tracking code wrapped for consent compliance
	 */
	public function renderTrackingCode() {
		$settings = Globalvars::get_instance();
		$tracking_code = $settings->get_setting('tracking_code');

		if (empty($tracking_code)) return '';
		// A phone app's pages show no consent banner, so there is no way to
		// refuse a tracker there: none runs.
		if (SessionControl::get_instance()->is_app_session()) return '';

		require_once(PathHelper::getIncludePath('includes/ConsentHelper.php'));
		$consent = ConsentHelper::get_instance();
		return $consent->wrapTrackingCode($tracking_code, 'analytics');
	}

	/**
	 * Render cookie consent banner
	 * Should be called at the end of the page, before closing </body> tag
	 *
	 * @return string Consent banner HTML/CSS/JS
	 */
	public function renderConsentBanner() {
		require_once(PathHelper::getIncludePath('includes/ConsentHelper.php'));
		$consent = ConsentHelper::get_instance();
		return $consent->renderConsentBanner();
	}

	/**
	 * Get the admin chip HTML as a string for JavaScript injection.
	 */
	private function get_admin_chip_html() {
		if (!$this->should_show_admin_chip()) {
			return '';
		}
		ob_start();
		$this->render_admin_chip();
		return ob_get_clean();
	}


	function tableheader($headers, $options=array(), $pager=NULL){
		// A column of a model stricter than its model (docs/permissions.md):
		// 'columns' => array(position => 'Class.column') names which header
		// shows which column, and a column the reader may not read is left
		// out, header and every row's cell.
		$this->current_table_hidden = array();
		if (!empty($options['columns']) && is_array($options['columns'])) {
			$permission = (int)SessionControl::get_instance()->get_permission();
			foreach ($options['columns'] as $position => $locator) {
				[$class, $column] = array_pad(explode('.', (string)$locator, 2), 2, '');
				if (is_subclass_of($class, 'SystemBase') && $class::column_access_class($column) !== null
						&& !Access::allows($class::column_access_level($column, 'read'), $permission)) {
					$this->current_table_hidden[(int)$position] = true;
				}
			}
			$headers = array_values(array_diff_key(array_values($headers), $this->current_table_hidden));
			unset($options['columns']);
		}
		// Store options for use in endtable
		$this->current_table_options = $options;
		// Store headers so disprow() can stamp each cell with its column label,
		// which the stacked-card mobile layout renders as "Header: value" pairs.
		$this->current_table_headers = array_values($headers);

		// Signal to renderBoxOpen that this box contains a table (affects card-body padding)
		if (property_exists($this, '_is_table_box')) {
			$this->_is_table_box = true;
		}
		$this->begin_box($options);
		if (property_exists($this, '_is_table_box')) {
			$this->_is_table_box = false;
		}

		if(!$pager){
			$pager = new Pager();
		}

		$sort_data = isset($options['sortoptions']) ? $options['sortoptions'] : null;
		$filter_data = isset($options['filteroptions']) ? $options['filteroptions'] : null;
		$search_on = isset($options['search_on']) ? $options['search_on'] : null;

		$this->renderToolbar($sort_data, $filter_data, $search_on, $pager);

		// Get theme-specific CSS classes
		$css = $this->getTableClasses();
		$wrapperClass = isset($css['wrapper']) ? $css['wrapper'] : 'table-wrapper';
		$tableClass = isset($css['table']) ? $css['table'] : 'styled-table';
		$headerClass = isset($css['header']) ? $css['header'] : '';

		echo '<div class="' . $wrapperClass . '">';
		echo '<table class="' . $tableClass . '">';
		if ($headerClass !== '') {
			echo '<thead class="' . $headerClass . '"><tr>';
		} else {
			echo '<thead><tr>';
		}

		foreach ($headers as $value) {
			echo '<th>'.$value.'</th>';
		}

		echo '</tr></thead><tbody>';
	}

	/**
	 * Render sort/filter/search toolbar above a table
	 * Override in subclasses for framework-specific markup
	 *
	 * @param array|null $sort_data Sort options (display_name => column)
	 * @param array|null $filter_data Filter options (display_name => value); a value
	 *        that is itself an array becomes an <optgroup> — see renderFilterOptions
	 * @param bool|null $search_on Whether to show search
	 * @param Pager $pager Pager instance
	 */

	/**
	 * Emit the <option> list for a filter select.
	 *
	 * A filter map is display_name => value. When a value is an ARRAY, the key
	 * labels an <optgroup> and the array is its options — which is how a listing
	 * that filters on two unrelated questions (where a file came from, and what
	 * kind of file it is) keeps them from reading as one flat list of alternatives.
	 * Nesting stops there, because that is where <select> stops.
	 *
	 * @param array $filter_data display_name => value, or display_name => array
	 * @param mixed $selected The currently applied filter value
	 */
	protected function renderFilterOptions($filter_data, $selected) {
		foreach ($filter_data as $label => $value) {
			if (is_array($value)) {
				echo '<optgroup label="' . htmlspecialchars($label) . '">';
				$this->renderFilterOptions($value, $selected);
				echo '</optgroup>';
				continue;
			}
			$is_selected = ((string)$selected === (string)$value) ? ' selected' : '';
			echo '<option value="' . htmlspecialchars($value) . '"' . $is_selected . '>'
				. htmlspecialchars($label) . '</option>';
		}
	}

	protected function renderToolbar($sort_data, $filter_data, $search_on, $pager) {
		if (!$sort_data && !$filter_data && !$search_on) return;

		echo '<div class="table-toolbar">';

		if($sort_data){
			printf('<form method="get" action="%s" class="toolbar-form">', htmlspecialchars($pager->base_url()));
			echo $pager->url_vars_as_hidden_input(array('sort', 'sdirection'));
			echo '<label for="'.$pager->prefix().'sort">Sort: </label>';
			echo '<select name="'.$pager->prefix().'sort">';
			foreach ($sort_data as $key => $value) {
				$selected = ($pager->get_sort() == $value) ? ' selected' : '';
				echo '<option value="' . htmlspecialchars($value) . '"' . $selected . '>' . htmlspecialchars($key) . '</option>';
			}
			echo '</select>';

			echo ' <select name="'.$pager->prefix().'sdirection">';
			$diroptions = array('Descending'=>'DESC', 'Ascending'=>'ASC');
			foreach ($diroptions as $key => $value) {
				$selected = ($pager->sort_direction() == $value) ? ' selected' : '';
				echo '<option value="' . htmlspecialchars($value) . '"' . $selected . '>' . htmlspecialchars($key) . '</option>';
			}
			echo '</select>';

			echo ' <button type="submit">Sort</button></form>';
		}

		if($filter_data){
			printf('<form method="get" action="%s" class="toolbar-form">', htmlspecialchars($pager->base_url()));
			echo $pager->url_vars_as_hidden_input(array('filter'));
			echo '<label for="'.$pager->prefix().'filter">Show: </label>';
			echo '<select name="'.$pager->prefix().'filter">';
			$this->renderFilterOptions($filter_data, $pager->get_filter());
			echo '</select>';

			echo ' <button type="submit">Filter</button></form>';
		}

		if($search_on){
			printf('<form method="get" action="%s" class="toolbar-form">', htmlspecialchars($pager->base_url()));
			echo $pager->url_vars_as_hidden_input(array('searchterm'));
			echo '<label for="'.$pager->prefix().'searchterm">Search: </label>';
			echo '<input name="'.$pager->prefix().'searchterm" id="'.$pager->prefix().'searchterm" value="'.htmlspecialchars($pager->search_term()).'" size="20" type="text" maxlength="">';

			echo ' <button type="submit">Search</button></form>';
		}

		echo '</div>';
	}

	function disprow($dataarray){
		echo '<tr>';

		// Column headers captured in tableheader(), used as per-cell labels for the
		// stacked-card mobile layout. The data-label attribute and cell-primary class
		// are inert at desktop width (no CSS consumes them there) and on themes that
		// lack the mobile card styles — they only take effect below 767px.
		$headers = isset($this->current_table_headers) ? $this->current_table_headers : array();
		if (!empty($this->current_table_hidden)) {
			$dataarray = array_values(array_diff_key(array_values($dataarray), $this->current_table_hidden));
		}
		$i = 0;
		foreach ($dataarray as $value) {
			// A cell is text, escaped here, unless the page built it as Markup
			// (Markup::format(), Markup::of()), which is printed as built.
			if (!($value instanceof Markup)) {
				$value = htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
			}
			$value = (string)$value;
			if ($value === '') {
				$value = "&nbsp";
			}
			// The header is HTML; the label is its text, escaped once.
			$label = isset($headers[$i]) ? trim(html_entity_decode(strip_tags((string)$headers[$i]), ENT_QUOTES | ENT_HTML5, 'UTF-8')) : '';
			$attr  = $label !== '' ? ' data-label="' . htmlspecialchars($label, ENT_QUOTES) . '"' : '';
			$cls   = $i === 0 ? ' class="cell-primary"' : '';
			printf('<td%s%s>%s</td>', $cls, $attr, $value);
			$i++;
		}
		echo "</tr>\n";
	}

	function endtable($pager=NULL){
		if(!$pager){
			$pager = new Pager();
		}
		echo '</tbody></table></div>';

		// Build pagination data structure
		$options = isset($this->current_table_options) ? $this->current_table_options : array();

		if($pager->num_records()){
			// `in_card` tells the renderer whether the surrounding container
			// has no horizontal padding and the pager must supply its own.
			// `endtable()` is always invoked for a table box, whose card-body
			// uses `p-0` so the table can run edge-to-edge — so the pager
			// always needs padding here, regardless of the caller's `card`
			// option.
			$pagination_data = [
				'num_records'   => $pager->num_records(),
				'current_page'  => $pager->current_page(),
				'total_pages'   => $pager->total_pages(),
				'show_controls' => ($pager->num_records() > $pager->num_per_page()),
				'in_card'       => true,
				'prev_10_url'   => null,
				'next_10_url'   => null,
				'pages'         => [],
			];

			if ($pagination_data['show_controls']) {
				// Previous 10 pages
				$p = $pager->is_valid_page('-10');
				if ($p) $pagination_data['prev_10_url'] = $pager->get_url($p);

				// Next 10 pages
				$p = $pager->is_valid_page('+10');
				if ($p) $pagination_data['next_10_url'] = $pager->get_url($p);

				// Surrounding pages (4 before, current, 4 after)
				for($x=4; $x>=1; $x--){
					$p = $pager->is_valid_page('-'.$x);
					if($p){
						$pagination_data['pages'][] = ['number' => $p, 'url' => $pager->get_url($p), 'is_current' => false];
					}
				}
				$pagination_data['pages'][] = ['number' => $pager->current_page(), 'url' => null, 'is_current' => true];
				for($x=1; $x<=4; $x++){
					$p = $pager->is_valid_page('+'.$x);
					if($p){
						$pagination_data['pages'][] = ['number' => $p, 'url' => $pager->get_url($p), 'is_current' => false];
					}
				}
			}

			$this->renderPagination($pagination_data);
		}

		$this->end_box($options);
	}

	/**
	 * Render pagination controls
	 * Override in subclasses for framework-specific markup
	 *
	 * @param array $data Pagination data structure with keys:
	 *   num_records, current_page, total_pages, show_controls, in_card,
	 *   prev_10_url, next_10_url, pages (array of [number, url, is_current])
	 */
	protected function renderPagination($data) {
		echo '<nav class="pagination-wrapper" aria-label="Pagination">';
		echo '<span class="pagination-info">' . $data['num_records'] . ' records, Page ' . $data['current_page'] . ' of ' . $data['total_pages'] . '</span>';

		if ($data['show_controls']) {
			echo '<ul class="pagination">';

			if ($data['prev_10_url']) {
				echo '<li><a href="' . htmlspecialchars($data['prev_10_url']) . '" title="Previous 10">&laquo;</a></li>';
			} else {
				echo '<li class="disabled"><span>&laquo;</span></li>';
			}

			foreach ($data['pages'] as $page) {
				if ($page['is_current']) {
					echo '<li class="active" aria-current="page"><span>' . $page['number'] . '</span></li>';
				} else {
					echo '<li><a href="' . htmlspecialchars($page['url']) . '">' . $page['number'] . '</a></li>';
				}
			}

			if ($data['next_10_url']) {
				echo '<li><a href="' . htmlspecialchars($data['next_10_url']) . '" title="Next 10">&raquo;</a></li>';
			} else {
				echo '<li class="disabled"><span>&raquo;</span></li>';
			}

			echo '</ul>';
		}

		echo '</nav>';
	}

	function begin_box($options=NULL){
		if(!is_array($options)){
			$options = array();
		}
		$this->renderBoxOpen($options);
		$this->dropdown_or_buttons($options);
	}

	function end_box($options=NULL){
		if(!is_array($options)){
			$options = array();
		}
		$this->renderBoxClose($options);
	}

	function dropdown_or_buttons($options=array()){
		if(!is_array($options)){
			$options = array();
		}

		if(!isset($options['altlinks']) || !is_array($options['altlinks']) || count($options['altlinks']) == 0){
			return;
		}

		$label = isset($options['options_label']) ? $options['options_label'] : 'Options';
		$links = $options['altlinks'];

		if(count($links) > 2){
			$this->renderDropdown($label, $links);
		} else {
			$this->renderButtonGroup($links);
		}
	}

	// =====================================================================
	// Box variants — saying what a panel IS
	// =====================================================================
	// A box rendered inside another box is, by default, indistinguishable from
	// its siblings: same header bar, same width, same flat surface. Nothing in
	// the markup says "this one belongs to the panel above" or "this one is the
	// thing you are doing". Pass 'variant' to begin_box() to say so:
	//
	//   'nested' — a panel that belongs to the one containing it. Indented and
	//              tied to its parent by a spine down its left edge.
	//   'focus'  — the task at hand, lifted off the page onto its own surface
	//              on a recessed stage. A modal that stayed in the flow of the
	//              page, so what surrounds it is still readable.
	//
	// Presentation lives in the shared kit stylesheet (assets/css/joinery-styles.css),
	// so every theme that links it gets the same two shapes for free.

	/** The boxes currently open, innermost last. */
	protected $_box_open_stack = array();

	/**
	 * Note a box being opened, and hand back its variant for rendering.
	 *
	 * A STACK, NOT A FIELD, because end_box() is called with no arguments almost
	 * everywhere: what a box was opened as cannot be read back from what closes
	 * it, and boxes nest — which is the entire point of the variant option.
	 */
	protected function pushBoxVariant($options) {
		$variant = isset($options['variant']) ? (string)$options['variant'] : '';
		if ($variant !== 'nested' && $variant !== 'focus') {
			$variant = '';
		}
		$this->_box_open_stack[] = array(
			'variant' => $variant,
			'card'    => (isset($options['card']) && $options['card'] === true),
		);
		return $variant;
	}

	/** The variant of the innermost open box, removing it from the stack. */
	protected function popBoxVariant() {
		if (empty($this->_box_open_stack)) {
			return '';
		}
		$open = array_pop($this->_box_open_stack);
		return (string)$open['variant'];
	}

	/**
	 * Whether the box being closed opened a card, WITHOUT popping it.
	 *
	 * A caller that hands end_box() the options it opened with decides for
	 * itself — that is how every table box works, and it must keep working
	 * exactly as it did. The stack answers for the rest: `card` opens three
	 * elements and closes one, so a bare end_box() reading only its own empty
	 * arguments would leave the card element open and swallow the remainder of
	 * the page into it.
	 */
	protected function boxClosesCard($options) {
		if (array_key_exists('card', $options)) {
			return ($options['card'] === true);
		}
		$open = end($this->_box_open_stack);
		return (is_array($open) && !empty($open['card']));
	}

	/** Opening wrapper for a variant box. A 'focus' box also gets its stage. */
	protected function renderBoxVariantOpen($variant) {
		if ($variant === 'focus') {
			echo '<div class="jy-box-stage"><div class="jy-box jy-box-focus">';
		} elseif ($variant === 'nested') {
			echo '<div class="jy-box jy-box-nested">';
		}
	}

	/** Closing wrapper, matching renderBoxVariantOpen. */
	protected function renderBoxVariantClose($variant) {
		if ($variant === 'focus') {
			echo '</div></div>';
		} elseif ($variant === 'nested') {
			echo '</div>';
		}
	}

	/**
	 * Render the opening markup for a content box/card
	 * Override in subclasses for framework-specific markup
	 */
	protected function renderBoxOpen($options) {
		$use_card = isset($options['card']) && $options['card'] === true;
		$this->renderBoxVariantOpen($this->pushBoxVariant($options));

		if ($use_card) {
			echo '<div class="content-box">';
			if (!empty($options['title'])) {
				echo '<div class="content-box-header"><h6>' . htmlspecialchars($options['title']) . '</h6></div>';
			}
			echo '<div class="content-box-body">';
		} else {
			echo '<div>';
		}
	}

	/**
	 * Render the closing markup for a content box/card
	 * Override in subclasses for framework-specific markup
	 */
	protected function renderBoxClose($options) {
		$use_card = $this->boxClosesCard($options);

		if ($use_card) {
			echo '</div>';
			echo '</div>';
		} else {
			echo '</div>';
		}

		$this->renderBoxVariantClose($this->popBoxVariant());
	}

	/**
	 * One entry in an `altlinks` list.
	 *
	 * A plain string is a URL and renders as a link — that is what most entries
	 * are: "Edit", "View", somewhere to go.
	 *
	 * An entry that CHANGES something is described instead of linked, and
	 * renders as a submit button in its own POST form:
	 *
	 *   $options['altlinks']['Soft Delete'] = array(
	 *       'post'    => '/admin/admin_video',
	 *       'hidden'  => array('action' => 'delete', 'vid_video_id' => $video->key),
	 *       'confirm' => 'Delete this video?',      // optional
	 *   );
	 *
	 * The distinction is not decoration. A link is a GET, and a browser makes a
	 * GET whenever it is told to — by another site, by a prefetcher, by a bot
	 * following hrefs — carrying the session cookie with it. A POST form is not
	 * something another site can make the browser submit, because the session
	 * cookie is SameSite=Lax and simply is not sent.
	 *
	 * @param string $label
	 * @param string|array $entry
	 * @param string $class CSS classes for the rendered control.
	 * @return string
	 */
	public static function renderActionEntry($label, $entry, $class) {
		if (!is_array($entry)) {
			return '<a href="' . htmlspecialchars($entry) . '" class="' . htmlspecialchars($class) . '">'
				. htmlspecialchars($label) . '</a>';
		}

		$refused = self::action_refusal($entry);
		if ($refused !== null) {
			return self::refused_button($label, $refused, $class);
		}
		$action  = isset($entry['post']) ? $entry['post'] : '';
		$hidden  = isset($entry['hidden']) && is_array($entry['hidden']) ? $entry['hidden'] : array();
		$confirm = isset($entry['confirm']) ? (string)$entry['confirm'] : '';

		// The kit's confirm (base.js, data-jy-confirm): no inline handler,
		// which the strict script policy would refuse. A button that asks is
		// type="button", so it posts nothing before base.js has asked.
		$onclick = $confirm !== '' ? ' data-jy-confirm="' . htmlspecialchars($confirm, ENT_QUOTES) . '" data-jy-submit=""' : '';

		$html = '<form method="POST" action="' . htmlspecialchars($action) . '" style="display:inline;">';
		foreach ($hidden as $name => $value) {
			$html .= '<input type="hidden" name="' . htmlspecialchars($name)
				. '" value="' . htmlspecialchars((string)$value) . '">';
		}
		$html .= '<button type="' . ($confirm !== '' ? 'button' : 'submit') . '" class="' . htmlspecialchars($class) . '"' . $onclick . '>'
			. htmlspecialchars($label) . '</button>';
		$html .= '</form>';
		return $html;
	}

	/**
	 * Render a dropdown menu for action links (>2 links)
	 * Override in subclasses for framework-specific markup
	 */
	protected function renderDropdown($label, $links) {
		echo '<div class="action-buttons">';
		echo '<details class="dropdown">';
		echo '<summary>' . htmlspecialchars($label) . '</summary>';
		echo '<ul class="dropdown-menu">';
		foreach($links as $link_label => $entry){
			echo '<li>' . static::renderActionEntry($link_label, $entry, 'dropdown-item') . '</li>';
		}
		echo '</ul>';
		echo '</details>';
		echo '</div>';
	}

	/**
	 * Render inline buttons for action links (1-2 links)
	 * Override in subclasses for framework-specific markup
	 */
	protected function renderButtonGroup($links) {
		echo '<div class="action-buttons">';
		foreach($links as $label => $entry){
			echo static::renderActionEntry($label, $entry, 'btn btn-outline') . ' ';
		}
		echo '</div>';
	}

	/**
	 * Get theme-specific CSS classes for table styling
	 * @return array Array of CSS class mappings
	 */
	abstract protected function getTableClasses();

	/**
	 * Whether the floating Admin chip should render on this page.
	 * Requires permission 5+ and the show_admin_bar setting (default: on).
	 * Suppressed in app webviews, in the member area (its header already has an
	 * Admin button), and on admin pages (the chip's destination).
	 */
	protected function should_show_admin_chip() {
		$session = SessionControl::get_instance();
		// The chip is site chrome — never shown inside app webviews.
		if ($session->is_app_session()) {
			return false;
		}
		if (!Access::permits(Access::staffLevel(), $session)) {
			return false;
		}
		if ($this->in_member_area()) {
			return false;
		}
		$path = $this->request_path();
		if (str_starts_with($path, '/admin') || preg_match('#^/plugins/[^/]+/admin(/|$)#', $path)) {
			return false;
		}
		$settings = Globalvars::get_instance();
		$setting = $settings->get_setting('show_admin_bar', false, true);
		// Default to enabled if setting doesn't exist
		return ($setting === null || $setting === '' || $setting);
	}

	/**
	 * Is this request an admin page? Admin pages render their notices from
	 * AdminPage::admin_header() directly, so anything injected here would show
	 * up twice on them.
	 */
	protected function on_admin_path() {
		$path = $this->request_path();
		return str_starts_with($path, '/admin')
			|| (bool)preg_match('#^/plugins/[^/]+/admin(/|$)#', $path);
	}

	/**
	 * Render the floating Admin chip CSS.
	 */
	protected function render_admin_chip_css() {
		if (!$this->should_show_admin_chip()) {
			return;
		}
		?>
		<style id="joinery-admin-chip-css">
			#joinery-admin-chip {
				position: fixed;
				bottom: 16px;
				left: 16px;
				z-index: 9999;
				display: inline-flex;
				align-items: center;
				gap: 6px;
				background: #23282d;
				color: #eee;
				font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
				font-size: 13px;
				font-weight: 500;
				line-height: 1;
				padding: 8px 14px;
				border-radius: 999px;
				text-decoration: none;
				box-shadow: 0 2px 8px rgba(0,0,0,.25);
				opacity: .85;
			}
			#joinery-admin-chip:hover {
				opacity: 1;
				color: #fff;
			}
		</style>
		<?php
	}

	/**
	 * Render the notification bell icon for the header.
	 * Called from each theme's top_right_menu(). Themes can override for custom markup.
	 */
	public function render_message_icon($menu_data = null) {
		if ($menu_data === null) {
			$menu_data = $this->get_menu_data();
		}
		$messages = $menu_data['messages'];
		if (!$messages['enabled']) {
			return;
		}
		$unread = (int)$messages['unread_count'];
		echo '<a href="' . htmlspecialchars($messages['view_all_link'], ENT_QUOTES, 'UTF-8') . '" class="header-messages-link" title="Messages">';
		echo '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="M22 4l-10 8L2 4"/></svg>';
		if ($unread > 0) {
			echo '<span class="messages-count">' . $unread . '</span>';
		}
		echo '</a>';
	}

	public function render_notification_icon($menu_data = null) {
		if ($menu_data === null) {
			$menu_data = $this->get_menu_data();
		}
		$notifications = $menu_data['notifications'];
		if (!$notifications['enabled']) {
			return;
		}
		$unread = (int)$notifications['unread_count'];
		echo '<a href="' . htmlspecialchars($notifications['view_all_link'], ENT_QUOTES, 'UTF-8') . '" class="header-notifications-link" title="Notifications">';
		echo '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>';
		if ($unread > 0) {
			echo '<span class="notifications-count">' . $unread . '</span>';
		}
		echo '</a>';
	}

	/**
	 * Render the floating Admin chip — a single link into the admin area.
	 */
	public function render_admin_chip() {
		if (!$this->should_show_admin_chip()) {
			return;
		}
		?>
		<a id="joinery-admin-chip" href="/admin" title="Admin area">
			<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
			Admin
		</a>
		<?php
	}
}

?>
