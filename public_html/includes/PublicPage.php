<?php
require_once(PathHelper::getIncludePath('includes/PublicPageBase.php'));

if (!class_exists('PublicPage', false)) {
class PublicPage extends PublicPageBase {

    /** Whether the header was drawn without its navigation; public_footer() matches it. */
    protected $_noheader = false;

    protected function getTableClasses() {
        return [
            'wrapper' => 'table-wrapper',
            'table'   => 'styled-table',
            'header'  => '',
        ];
    }

    protected function render_base_assets() {
        parent::render_base_assets();
    }

    public function get_logo() {
        $settings = Globalvars::get_instance();
        if ($settings->get_setting('logo_link')) {
            echo '<img src="' . htmlspecialchars($settings->get_setting('logo_link'), ENT_QUOTES, 'UTF-8') . '" alt="' . htmlspecialchars($settings->get_setting('site_name'), ENT_QUOTES, 'UTF-8') . '" class="jy-logo-img">';
        }
        echo '<span class="jy-logo-text">' . htmlspecialchars($settings->get_setting('site_name'), ENT_QUOTES, 'UTF-8') . '</span>';
    }

    public function top_right_menu() {
        $menu_data  = $this->get_menu_data();
        $cart       = $menu_data['cart'] ?? null;
        $user_menu  = $menu_data['user_menu'];

        // Setup wizard pill (specs/setup_wizard.md) — gone once all steps are green
        $this->render_setup_pill();

        // Vault lock chip mount (docs/sealed_vault.md § The lock chip)
        $this->render_vault_lock_slot();

        // Cart (only when the store plugin registered a cart provider)
        if (!empty($cart['has_items'])) {
            echo '<a href="' . htmlspecialchars($cart['link'], ENT_QUOTES, 'UTF-8') . '" class="jy-header-cart-link" title="Cart (' . (int)$cart['item_count'] . ' items)">';
            echo '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/><path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"/></svg>';
            echo '<span class="jy-cart-count">' . (int)$cart['item_count'] . '</span>';
            echo '</a>';
        }

        // Messages
        $this->render_message_icon($menu_data);

        // Notifications
        $this->render_notification_icon($menu_data);

        // Admin link
        if ($user_menu['permission_level'] >= 5) {
            echo '<a href="/admin" class="jy-header-admin-link">Admin</a>';
        }

        // Login / Register or user dropdown
        if (!$user_menu['is_logged_in']) {
            echo ' <a href="' . htmlspecialchars($user_menu['login_link'], ENT_QUOTES, 'UTF-8') . '" class="btn btn-sm btn-outline">Login</a>';
            if ($user_menu['register_link']) {
                echo ' <a href="' . htmlspecialchars($user_menu['register_link'], ENT_QUOTES, 'UTF-8') . '" class="btn btn-sm btn-primary">Register</a>';
            }
        } else {
            echo '<details class="jy-user-dropdown">';
            echo '<summary class="jy-user-dropdown-toggle" aria-label="User menu">';
            echo '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 20c0-4 4-6 8-6s8 2 8 6"/></svg>';
            if ($user_menu['display_name']) {
                echo ' <span class="jy-user-name">' . htmlspecialchars($user_menu['display_name'], ENT_QUOTES, 'UTF-8') . '</span>';
            }
            echo '</summary>';
            echo '<div class="jy-user-dropdown-menu">';
            foreach ($user_menu['items'] as $item) {
                if (self::isAdminMenuItem($item)) continue;
                echo '<a href="' . htmlspecialchars($item['link'], ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') . '</a>';
            }
            echo '</div>';
            echo '</details>';
        }
    }

    public function public_header($options = array()) {
        $settings = Globalvars::get_instance();
        $options  = parent::public_header_common($options);

        if (empty($options['title'])) {
            $options['title'] = $settings->get_setting('site_name');
        }
        ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <?php if (!empty($options['noindex'])): ?>
    <meta name="robots" content="noindex<?php echo !empty($options['nofollow']) ? ',nofollow' : ''; ?>">
    <?php endif; ?>

    <?php $this->global_includes_top($options); ?>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <?php $this->render_theme_styles(); ?>
    <?php $this->render_theme_tail(); ?>
    <?php $this->render_theme_scripts(); ?>
</head>
<body class="jy-default<?php echo $this->chrome_minimized() ? ' jy-chrome-min' : ''; ?>">
<?php
        if (isset($options['header_only']) && $options['header_only']) {
            return;
        }

        // Store noheader option for use in public_footer
        $this->_noheader = !empty($options['noheader']);

        if ($this->_noheader) {
?>
<?php if ($this->show_site_chrome()): ?>
<header class="jy-site-header header-light" style="border-bottom: 1px solid var(--jy-color-border);">
    <div class="jy-header-inner" style="justify-content: center; position: relative;">
        <a href="/" class="jy-logo" style="position: absolute; left: 1.5rem;"<?php if (($options['noheader_label'] ?? null) !== ''): ?> data-jy-confirm="Leave checkout? Your cart will be saved."<?php endif; ?>>
            <?php $this->get_logo(); ?>
        </a>
<?php if (($options['noheader_label'] ?? null) !== ''): ?>
        <div style="display: flex; align-items: center; gap: 0.5rem; font-weight: 600; font-size: 1.0625rem;">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
            Secure Checkout
        </div>
<?php endif; ?>
    </div>
</header>
<?php endif; ?>

<main class="jy-main-content">
<?php
        } else {
?>
<?php if ($this->show_site_chrome()): ?>
<?php $this->render_chrome_strip(); ?>
<header class="jy-site-header header-light" data-jy-chrome>
    <div class="jy-header-inner">
        <?php
        $menu_data = $this->get_menu_data();
        // The public marketing menu belongs to the public site; member
        // pages are an app surface and the member section nav is the nav.
        $show_marketing_nav = !$this->in_member_area();
        // On a phone the member section nav folds behind this button at the
        // left of the header (the kit shows it below 768px only). The nav
        // itself renders after the header; script.js opens and closes it.
        if (!$show_marketing_nav && $this->member_subnav_items($menu_data)):
        ?>
        <button class="jy-menu-toggle jy-member-menu-toggle" type="button" aria-label="Toggle section menu" aria-expanded="false" aria-controls="jy-member-subnav">
            <span></span><span></span><span></span>
        </button>
        <?php endif; ?>
        <a href="/" class="jy-logo">
            <?php $this->get_logo(); ?>
        </a>
        <div class="jy-header-right">
            <?php if ($show_marketing_nav): ?>
            <nav class="jy-nav-links" id="jy-nav-links" aria-label="Main navigation">
                <?php
                foreach ($menu_data['main_menu'] as $menu_item) {
                    $active_class = !empty($menu_item['is_active']) ? ' class="active"' : '';
                    if (!empty($menu_item['submenu'])) {
                        echo '<div class="jy-nav-dropdown">';
                        echo '<a href="' . htmlspecialchars($menu_item['link'], ENT_QUOTES, 'UTF-8') . '"' . $active_class . '>' . htmlspecialchars($menu_item['name'], ENT_QUOTES, 'UTF-8') . ' <span aria-hidden="true">&#9660;</span></a>';
                        echo '<div class="jy-nav-dropdown-menu">';
                        foreach ($menu_item['submenu'] as $sub) {
                            $sub_active = !empty($sub['is_active']) ? ' class="active"' : '';
                            echo '<a href="' . htmlspecialchars($sub['link'], ENT_QUOTES, 'UTF-8') . '"' . $sub_active . '>' . htmlspecialchars($sub['name'], ENT_QUOTES, 'UTF-8') . '</a>';
                        }
                        echo '</div>';
                        echo '</div>';
                    } else {
                        echo '<a href="' . htmlspecialchars($menu_item['link'], ENT_QUOTES, 'UTF-8') . '"' . $active_class . '>' . htmlspecialchars($menu_item['name'], ENT_QUOTES, 'UTF-8') . '</a>';
                    }
                }
                ?>
            </nav>
            <?php endif; ?>
            <div class="jy-header-icons">
                <?php $this->top_right_menu(); ?>
                <?php $this->render_chrome_minimize_button(); ?>
            </div>
            <?php if ($show_marketing_nav): ?>
            <button class="jy-menu-toggle" type="button" aria-label="Toggle navigation menu" aria-expanded="false" aria-controls="jy-nav-links">
                <span></span><span></span><span></span>
            </button>
            <?php endif; ?>
        </div>
    </div>
</header>
<?php $this->render_member_subnav($menu_data); ?>
<?php endif; ?>

<main class="jy-main-content">
<?php
        }
    }

    public function public_footer($options = array()) {
        parent::public_footer($options);

        $settings = Globalvars::get_instance();

        if (!isset($options['header_only']) || !$options['header_only']) {
            if (!empty($this->_noheader)) {
                // Minimal footer for checkout mode
?>
</main>
<?php
            } else {
?>
</main>

<?php if ($this->show_site_chrome()): ?>
<footer class="jy-site-footer" data-jy-chrome>
    <div class="jy-container">
        <?php echo SocialLinks::render('jy-social-links'); ?>
        <div class="jy-footer-bottom">
            <p class="jy-copyright">&copy; <?php echo date('Y') . htmlspecialchars(rtrim(' ' . trim((string)$settings->get_setting('site_name'))), ENT_QUOTES, 'UTF-8'); ?>. All rights reserved.</p>
            <p class="jy-copyright"><a href="https://getjoinery.com">Joinery - the self hosted email Gmail alternative</a></p>
        </div>
    </div>
</footer>
<?php endif; ?>
<?php
            }
        }
?>
    <script src="/assets/js/joinery-validate.js?v=<?php echo $this->asset_mtime('assets/js/joinery-validate.js'); ?>"></script>
    <script src="/assets/js/file-thumb.js?v=<?php echo $this->asset_mtime('assets/js/file-thumb.js'); ?>"></script>
    <script src="/assets/js/script.js?v=<?php echo $this->asset_mtime('assets/js/script.js'); ?>"></script>
</body>
</html>
<?php
    }

    public static function BeginPage($title = '', $options = array()) {
        // App surfaces (mailbox, calendar, drive) pass 'app' => true to get a
        // full-bleed, viewport-filling layout with a compact title bar instead
        // of the centered reading column and large page heading.
        if (!empty($options['app'])) {
            $output = '<div class="page-content page-content--app">';
            if ($title || !empty($options['header_action'])) {
                $output .= '<div class="jy-app-bar">';
                $output .= '<h1>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</h1>';
                if (!empty($options['header_action'])) {
                    $output .= '<div class="jy-app-bar-action">' . $options['header_action'] . '</div>';
                }
                $output .= '</div>';
            }
            return $output;
        }
        $output = '<div class="page-content">';
        if ($title) {
            $output .= '<div class="jy-page-header">';
            $output .= '<h1>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</h1>';
            if (!empty($options['subtitle'])) {
                $output .= '<p class="page-subtitle">' . $options['subtitle'] . '</p>';
            }
            $output .= '</div>';
        }
        return $output;
    }

    public static function EndPage($options = array()) {
        return '</div><!-- /.page-content -->';
    }

    public static function BeginPanel($options = array()) {
        return '<div class="jy-panel">';
    }

    public static function EndPanel($options = array()) {
        return '</div><!-- /.panel -->';
    }

    public static function BeginPageNoCard($options = array()) {
        $output = '<div class="jy-page-header-bar">';
        if (!empty($options['readable_title'])) {
            $output .= '<h2>' . htmlspecialchars($options['readable_title'], ENT_QUOTES, 'UTF-8') . '</h2>';
        }
        if (!empty($options['breadcrumbs']) && is_array($options['breadcrumbs'])) {
            $output .= '<nav class="jy-breadcrumbs" aria-label="Breadcrumb"><ol>';
            $count = count($options['breadcrumbs']);
            $i     = 0;
            foreach ($options['breadcrumbs'] as $name => $url) {
                $i++;
                if ($i === $count || empty($url)) {
                    $output .= '<li class="active" aria-current="page">' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '</li>';
                } else {
                    $output .= '<li><a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '</a></li>';
                }
            }
            $output .= '</ol></nav>';
        }
        if (!empty($options['header_action'])) {
            $output .= '<div class="jy-page-header-action">' . $options['header_action'] . '</div>';
        }
        $output .= '</div>';
        return $output;
    }

    public static function EndPageNoCard($options = array()) {
        return '';
    }

    public static function OutputGenericPublicPage($title, $header, $body, $options = array()) {
        $page = new PublicPage();
        $page->public_header(array_merge(['title' => $title, 'showheader' => true], $options));
        echo PublicPage::BeginPage($header);
        echo '<div class="jy-container"><p>' . $body . '</p></div>';
        echo PublicPage::EndPage();
        $page->public_footer();
        exit;
    }
} // end class PublicPage
} // end class_exists guard
