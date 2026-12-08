<?php
/**
 * Jeremy Tunnell theme page renderer. The sidebar account menu renders the
 * seeded profile menu store via get_menu_data() — themes style the markup
 * but do not own the list (docs/plugin_developer_guide.md § Plugin Menus).
 *
 * @version 1.2.3 - the sidebar's script is assets/js/sidebar.js (no inline script)
 * @version 1.2.2 - the theme tail (the applied look's stylesheets) after the theme stylesheet; Custom CSS gone (specs/style_themes.md WP3)
 * @version 1.2.1 - the footer loads joinery-validate.js, which every FormWriter form's
 *   inline script expects; without it each form page logged a ReferenceError and
 *   validated nothing client-side
 */
require_once(PathHelper::getIncludePath('includes/PublicPageBase.php'));
require_once(PathHelper::getIncludePath('includes/Pager.php'));

class PublicPage extends PublicPageBase {

	protected function getTableClasses() {
		return [
			'wrapper' => 'table-wrapper',
			'table' => 'table',
			'header' => 'table-header'
		];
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
		?>
		<p><?php echo $body; ?></p>
		<?php
		echo PublicPage::EndPage();
		$page->public_footer();
		exit;
	}

	public static function BeginPage($title='', $options=array()) {
		$output = '<div class="section-content">
		<article style="position: relative;">';

		if($title) {
			$first_letter = mb_substr($title, 0, 1);
			$output .= '<div class="post-dropcap">' . htmlspecialchars($first_letter) . '</div>
			<div class="post-entry-inner">
				<div class="page-header">
					<h1 class="page-title">' . htmlspecialchars($title) . '</h1>
				</div>';
		} else {
			$output .= '<div class="post-entry-inner">';
		}

		$output .= '<div class="entry-content">';

		return $output;
	}

	public static function EndPage($options=array()) {
		$output = '</div><!-- .entry-content -->
			</div><!-- .post-entry-inner -->
		</article>
	</div><!-- .section-content -->';
		return $output;
	}

	public function public_header($options=array()) {
		$GLOBALS['page_header_loaded'] = true;
		$settings = Globalvars::get_instance();
		$site_name = $settings->get_setting('site_name', true, true) ?: 'Jeremy Tunnell';
		$session = SessionControl::get_instance();
		ob_start();
		$options = parent::public_header_common($options);
		$_head_inject = ob_get_clean();

		$menu_data = $this->get_menu_data();

		?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <?php echo $_head_inject; ?>
    <?php $this->global_includes_top($options); ?>

    <link rel="stylesheet" href="/theme/jeremytunnell-html5/assets/css/style.css?v=1.0.3">
    <?php $this->render_theme_tail(); ?>
</head>
<body>

    <!-- Header -->
    <?php if ($this->show_site_chrome()): ?>
    <header class="site-header">
        <div class="header-inner">
            <div class="site-branding">
                <a href="/" class="site-logo-icon">J</a>
                <div class="site-title">
                    <a href="/"><?php echo htmlspecialchars($site_name); ?></a>
                </div>
            </div>
            <div class="header-actions">
                <button class="sidebar-toggle" id="sidebarToggle" aria-label="Open menu">
                    <span></span>
                    <span></span>
                    <span></span>
                </button>
            </div>
        </div>
    </header>

    <!-- Cover -->
    <div class="site-cover"></div>

    <?php $this->render_member_subnav($menu_data); ?>
    <?php endif; ?>

    <!-- Main content -->
    <div class="typology-wrap">
        <div class="typology-fake-bg">
            <div class="typology-section">

	<?php
	}

	public function public_footer($options=array()) {
		$settings = Globalvars::get_instance();
		$session = SessionControl::get_instance();
		$session->clear_clearable_messages();

		$menu_data = $this->get_menu_data();
		$site_name = $settings->get_setting('site_name', true, true) ?: 'Jeremy Tunnell';
	?>

            </div><!-- .typology-section -->
        </div><!-- .typology-fake-bg -->
    </div><!-- .typology-wrap -->

    <!-- Footer -->
    <?php if ($this->show_site_chrome()): ?>
    <footer class="site-footer">
        <div class="footer-inner">
            <div class="footer-bottom">
                <p>Copyright <?php echo htmlspecialchars($site_name); ?></p>
                <p>All rights reserved</p>
                <p><a href="/sitemap">Sitemap</a></p>
            </div>
        </div>
    </footer>

    <!-- Sidebar overlay -->
    <div class="sidebar-overlay" id="sidebarOverlay"></div>
    <div class="sidebar-panel" id="sidebarPanel">
        <button class="sidebar-close" id="sidebarClose">&times;</button>
        <div class="sidebar-branding">
            <a href="/" class="site-logo-icon">J</a>
            <div class="site-title"><a href="/"><?php echo htmlspecialchars($site_name); ?></a></div>
        </div>
        <nav class="sidebar-nav">
            <h3>Menu</h3>
            <ul>
<?php
	foreach($menu_data['main_menu'] as $menu_item) {
		echo '<li><a href="' . htmlspecialchars($menu_item['link']) . '">' . htmlspecialchars($menu_item['name']) . '</a>';
		if (!empty($menu_item['submenu'])) {
			echo '<ul>';
			foreach($menu_item['submenu'] as $submenu_item) {
				echo '<li><a href="' . htmlspecialchars($submenu_item['link']) . '">' . htmlspecialchars($submenu_item['name']) . '</a></li>';
			}
			echo '</ul>';
		}
		echo '</li>';
	}
?>
            </ul>
        </nav>

        <!-- User menu -->
        <div class="sidebar-contact">
            <h4><?php echo $session->is_logged_in() ? htmlspecialchars($menu_data['user_menu']['display_name'] ?? 'Account') : 'Account'; ?></h4>
            <ul style="list-style: none; padding: 0;">
<?php
	foreach($menu_data['user_menu']['items'] as $item) {
		echo '                <li><a href="' . htmlspecialchars($item['link']) . '">' . htmlspecialchars($item['label']) . '</a></li>' . "\n";
	}
?>
            </ul>
        </div>

        <div class="sidebar-contact">
            <h4>Get in touch</h4>
            <p>You can reach Jeremy at <?php echo htmlspecialchars($settings->get_setting('defaultemail', true, true) ?: 'jeremy.tunnell@gmail.com'); ?></p>
        </div>
    </div>
    <?php endif; ?>

    <?php echo PageScript::src('theme/jeremytunnell-html5/assets/js/sidebar.js'); ?>
    <script src="/assets/js/joinery-validate.js?v=<?php echo $this->asset_mtime('assets/js/joinery-validate.js'); ?>"></script>

</body>
</html>

<?php
	}

}

?>
