<?php
/**
 * ScrollDaddy theme page renderer. The mobile menu and the desktop Account
 * dropdown render the seeded profile menu store via get_menu_data() —
 * themes style the markup but do not own the list
 * (docs/plugin_developer_guide.md § Plugin Menus).
 *
 * @version 1.2.8 - sign_up_link(): someone new starts at the plans, from the platform's own sign-in page
 * @version 1.2.7 - the cart links read the link the cart's plugin supplies ($menu_data['cart']['link'])
 * @version 1.2.6 -the newsletter form and link come from the newsletter_signup link a plugin offers (SiteLinkRegistry)
 * @version 1.2.5 - the footer newsletter form and link show only with the email_lists plugin active
 * @version 1.2.4 - links scrolldaddy-kit.css, ScrollDaddy's look for the shared .jy-ui pages
 * @version 1.2.3 - its stylesheet and joinery-validate.js carry their file times, so a change reaches visitors past a cache at once
 * @version 1.2.2 - BeginPage escapes the title, as every theme does
 * @changelog 1.2.1 - the theme tail (the applied look's stylesheets) after the theme stylesheet (specs/style_themes.md WP3)
 * @version 1.2.0
 */
require_once(PathHelper::getIncludePath('includes/PublicPageBase.php'));

class PublicPage extends PublicPageBase {

	// Implement abstract method from PublicPageBase
	protected function getTableClasses() {
		return [
			'wrapper' => 'table-wrapper scrollbar',
			'table' => 'table',
			'header' => 'table-header'
		];
	}

	/** Someone new picks a plan first; the account is made on the way through. */
	public function sign_up_link(): ?string {
		return '/pricing';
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
		echo PublicPage::BeginPanel();
		echo '<div class="text-lg max-w-prose mx-auto">';
		echo '<div>'.$body.'</div>';
		echo '</div>';
		
		echo PublicPage::EndPanel();
		echo PublicPage::EndPage();
		$page->public_footer();
		exit;
	}
	
	

	
	static function tab_menu($tab_menus, $current=NULL){
	
		
		$output = '';
		

		$output .= '<div class="container"><div class="filter-menu filter-menu-active">

								';
									foreach($tab_menus as $name => $link){
										if($name == 'Edit Address' || $name == 'Edit Phone Number'){
											continue;
										}
										if($name == $current){
											$output .= '
											<button data-filter="*" class="tab-btn active" type="button">'.$name.'</button>
											
											';
										}
										else{
											$output .= '
											<a href="'.$link.'"><button data-filter=".cat5" class="tab-btn" type="button">'.$name.'</button></a>
											
											';
										}
									}
                             $output .= '       
                                
                        </div></div>';
		

		
		return $output;
		
	}
	
	public static function BeginPage($title='', $options=array()) {
		
		$output = '';
		
		//if($title){
			
		$output .= '
    <div class="breadcumb-wrapper " data-bg-src="/theme/scrolldaddy/assets/img/bg/breadcumb-bg.jpg">
        <div class="container">
           <div class="breadcumb-content">
                <h1 class="breadcumb-title">'.htmlspecialchars($title, ENT_QUOTES, 'UTF-8').'</h1>
               <!--  <ul class="breadcumb-menu">
                    <li><a href="home-hr-management.html">Home</a></li>
                    <li>Contact Us</li>
                </ul>-->
            </div>
        </div>
    </div>
	
	
	<!--==============================
Career Area
==============================-->
   <div class="space overflow-hidden ">
        <div class="container">
            <!--<div class="title-area text-center">
                <span class="sub-title sub-title3">Job Post</span>
                <h2 class="sec-title">Feature Job Offers</h2>
            </div>-->
            <div class="row gy-30">
				
			';
		//}
		
			/*
			
			$output .= '<div class="space overflow-hidden ">
        <div class="container">
            <div class="title-area text-center">
                <!--<span class="sub-title sub-title3">Job Post</span>-->
                <h2 class="sec-title">'.$title.'</h2>
            </div>
            <div class="row gy-30">';	
		}
		else{
			$output .= '<div class="space overflow-hidden ">
        <div class="container">
            <div class="title-area text-center">
                <!--<span class="sub-title sub-title3">Job Post</span>-->
                <h2 class="sec-title"></h2>
            </div>
            <div class="row gy-30">';			
		}
		*/
		
		/*
		if($options['subtitle']){
			$output .= '<p class="mt-4 text-lg text-gray-500">'.$options['subtitle'].'</p>';
		}
		*/

		//$output .= '</div></div>';
		
				
						
		return $output;
	}	

	public static function EndPage($options=array()) {
		$output = '</div>
	</div>
  </div>'; 
		return $output;
	}	

	public function public_header($options=array()) {
		$settings = Globalvars::get_instance();
		$session = SessionControl::get_instance();
		ob_start();
		$options = parent::public_header_common($options);
		$_head_inject = ob_get_clean();


		$menu_data = $this->get_menu_data();
		$user_menu_items = $menu_data['user_menu']['items'];

		// The cart link comes from the plugin that supplies the cart (the
		// header menu provider), never written here.
		$numitems = $menu_data['cart']['count'] ?? 0;
		$cart_link = (string)($menu_data['cart']['link'] ?? '');
		if($numitems && $cart_link !== ''){
			$cart_menu = array('Cart' => $cart_link);

		}
		else{
			$cart_menu = NULL;
		}
		
		$notification_menu = NULL;

		$menus = PublicPage::get_public_menu();
		
		
		
?>

<!doctype html>
<html class="no-js" lang="zxx">

<head>
    <meta charset="utf-8">
    <meta http-equiv="x-ua-compatible" content="ie=edge">
	
	
		<meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
        <meta name="keywords" content="adblocker, social media blocker, adult content filter, malware blocker">

				<?php echo $_head_inject; ?>
				<?php $this->global_includes_top($options); ?>
				
				
    <!--<meta name="author" content="Themeholy">-->
    <meta name="robots" content="INDEX,FOLLOW">

    <!-- Favicons - Place favicon.ico in the root directory -->
	<!--
    <link rel="apple-touch-icon" sizes="57x57" href="/theme/scrolldaddy/assets/img/favicons/apple-icon-57x57.png">
    <link rel="apple-touch-icon" sizes="60x60" href="/theme/scrolldaddy/assets/img/favicons/apple-icon-60x60.png">
    <link rel="apple-touch-icon" sizes="72x72" href="/theme/scrolldaddy/assets/img/favicons/apple-icon-72x72.png">
    <link rel="apple-touch-icon" sizes="76x76" href="/theme/scrolldaddy/assets/img/favicons/apple-icon-76x76.png">
    <link rel="apple-touch-icon" sizes="114x114" href="/theme/scrolldaddy/assets/img/favicons/apple-icon-114x114.png">
    <link rel="apple-touch-icon" sizes="120x120" href="/theme/scrolldaddy/assets/img/favicons/apple-icon-120x120.png">
    <link rel="apple-touch-icon" sizes="144x144" href="/theme/scrolldaddy/assets/img/favicons/apple-icon-144x144.png">
    <link rel="apple-touch-icon" sizes="152x152" href="/theme/scrolldaddy/assets/img/favicons/apple-icon-152x152.png">
    <link rel="apple-touch-icon" sizes="180x180" href="/theme/scrolldaddy/assets/img/favicons/apple-icon-180x180.png">
    <link rel="icon" type="image/png" sizes="192x192" href="/theme/scrolldaddy/assets/img/favicons/android-icon-192x192.png">
    <link rel="icon" type="image/png" sizes="32x32" href="/theme/scrolldaddy/assets/img/favicons/favicon-32x32.png">
    <link rel="icon" type="image/png" sizes="96x96" href="/theme/scrolldaddy/assets/img/favicons/favicon-96x96.png">
    <link rel="icon" type="image/png" sizes="16x16" href="/theme/scrolldaddy/assets/img/favicons/favicon-16x16.png">
    <link rel="manifest" href="/theme/scrolldaddy/assets/img/favicons/manifest.json">
    <meta name="msapplication-TileColor" content="#ffffff">
    <meta name="msapplication-TileImage" content="/theme/scrolldaddy/assets/img/favicons/ms-icon-144x144.png">
    <meta name="theme-color" content="#ffffff">
	-->

    <!--==============================
	  Google Fonts
	============================== -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:ital,opsz,wght@0,9..40,100..1000;1,9..40,100..1000&family=Poppins:ital,wght@0,100;0,200;0,300;0,400;0,500;0,600;0,700;0,800;0,900;1,100;1,200;1,300;1,400;1,500;1,600;1,700;1,800;1,900&display=swap" rel="stylesheet">

    <!--==============================
	    All CSS File
	============================== -->
    <!-- Responsive utilities (replaces Bootstrap grid/display classes) -->
    <link rel="stylesheet" href="/theme/scrolldaddy/assets/css/responsive-utils.css?v=5">
    <!-- Theme Custom CSS -->
    <link rel="stylesheet" href="/theme/scrolldaddy/assets/css/style.css?v=<?php echo $this->asset_mtime('theme/scrolldaddy/assets/css/style.css'); ?>">
    <!-- ScrollDaddy Plugin CSS -->
    <link rel="stylesheet" href="/theme/scrolldaddy/assets/css/scrolldaddy-plugin.css?v=18">
    <!-- ScrollDaddy's look for the shared .jy-ui pages (profile, account, change tier) -->
    <link rel="stylesheet" href="/theme/scrolldaddy/assets/css/scrolldaddy-kit.css?v=<?php echo $this->asset_mtime('theme/scrolldaddy/assets/css/scrolldaddy-kit.css'); ?>">
    <?php $this->render_theme_tail(); ?>
</head>

<body>

    <!--[if lte IE 9]>
    	<p class="browserupgrade">You are using an <strong>outdated</strong> browser. Please <a href="https://browsehappy.com/">upgrade your browser</a> to improve your experience and security.</p>
  <![endif]-->

    <!--********************************
   		Code Start From Here 
	******************************** -->

    <!--==============================
     Preloader
  ==============================-->
  <!--
    <div id="preloader" class="preloader ">
        <button class="th-btn th-radius preloaderCls">Cancel Preloader </button>
        <div class="preloader">
            <div class="loading-container">
                <div class="loading"></div>
                <div class="preloader-logo">
                    <a class="icon-masking" href="/"><span data-mask-src="/theme/scrolldaddy/assets/img/preloader.svg" class="mask-icon"></span><img src="/theme/scrolldaddy/assets/img/preloader.svg" alt="Sassa"></a>
                </div>
            </div>
        </div>
    </div>
	-->
	
	
	
	<!--==============================
    Sidemenu
============================== -->
	
	<!--==============================
    Mobile Menu
  ============================== -->
    <?php if ($this->show_site_chrome()): ?>
    <div class="th-menu-wrapper">
        <div class="th-menu-area text-center">
            <button class="th-menu-toggle"><svg xmlns="http://www.w3.org/2000/svg" width="1em" height="1em" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="vertical-align:-0.125em"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg></button>
            <div class="mobile-logo">
			<a class="icon-masking" href="/"><span data-mask-src="/static_files/scrolldaddylogonopadding.svg" class="mask-icon"></span><img src="/static_files/scrolldaddylogonopadding.svg" alt="ScrollDaddy" width="200"></a>
               <!-- <a href="/"><img src="/theme/scrolldaddy/assets/img/logo.svg" alt="Sassa"></a>-->
            </div>

            <div class="th-mobile-menu">
			<ul>
 		<?php
		
			foreach($user_menu_items as $item){
				echo '<li><a href="' . htmlspecialchars($item['link']) . '">' . htmlspecialchars($item['label']) . '</a></li>';
			}
			if(!empty($menu_data['cart']['count']) && $cart_link !== ''){
				echo '<li><a href="' . htmlspecialchars($cart_link) . '">Cart</a></li>';
			}
		
			foreach ($menus as $menu){
				if($menu['parent'] == true){
					$submenus = $menu['submenu'];
					
					if(empty($submenus)){	
						echo '<li><a href="'.htmlspecialchars((string)$menu['link'], ENT_QUOTES, 'UTF-8').'" class="text-base font-medium text-gray-500 hover:text-gray-900">'.htmlspecialchars((string)$menu['name'], ENT_QUOTES, 'UTF-8').'</a></li>';
					}
					else{
						echo '
						<li class="menu-item-has-children">
							<a href="'.htmlspecialchars((string)$menu['link'], ENT_QUOTES, 'UTF-8').'">'.htmlspecialchars((string)$menu['name'], ENT_QUOTES, 'UTF-8').'</a>
							<ul class="sub-menu">';
							foreach ($submenus as $submenu){ 
								echo '<li><a href="'.htmlspecialchars((string)$submenu['link'], ENT_QUOTES, 'UTF-8').'">'.htmlspecialchars((string)$submenu['name'], ENT_QUOTES, 'UTF-8').'</a></li>';
							 }
							echo '</ul>
						</li>';
						
						
					}
				}
			}		
			?>

                </ul>
            </div>
        </div>
    </div>
	
	
	<!--==============================
	Header Area
==============================-->
    <header class="th-header default-header">
        <div class="sticky-wrapper">
            <!-- Main Menu Area -->
            <div class="menu-area">
                <div class="container">
                    <div class="row align-items-center justify-content-between">
                        <div class="col-auto">
                            <div class="header-logo">
							<!--<h2 class="hero-title">ScrollDaddy</h2>-->
							
                                <a class="icon-masking" href="/"><span data-mask-src="/static_files/scrolldaddylogonopadding.svg" class="mask-icon"></span><img src="/static_files/scrolldaddylogonopadding.svg" alt="ScrollDaddy" width="300"></a>
                            </div>
                        </div>
                        <div class="col-auto">
                            <nav class="main-menu style2 d-none d-lg-inline-block">
							 <ul>
                                    
									<?php
										
										foreach ($menus as $menu){
											if($menu['parent'] == true){
												$submenus = $menu['submenu'];

												if(empty($submenus)){
													echo '          <li><a href="'.htmlspecialchars((string)$menu['link'], ENT_QUOTES, 'UTF-8').'" class="text-base font-medium text-gray-500 hover:text-gray-900">'.htmlspecialchars((string)$menu['name'], ENT_QUOTES, 'UTF-8').'</a></li>';
												}
												else{
													echo '
													<li class="menu-item-has-children">
														<a href="'.htmlspecialchars((string)$menu['link'], ENT_QUOTES, 'UTF-8').'">'.htmlspecialchars((string)$menu['name'], ENT_QUOTES, 'UTF-8').'</a>
														<ul class="sub-menu">';
														foreach ($submenus as $submenu){
															echo '<li><a href="'.htmlspecialchars((string)$submenu['link'], ENT_QUOTES, 'UTF-8').'">'.htmlspecialchars((string)$submenu['name'], ENT_QUOTES, 'UTF-8').'</a></li>';
														 }
														echo '</ul>
													</li>';


												}
											}
										}
										if($session->get_user_id()){
											echo '<li class="menu-item-has-children"><a href="/profile">Account</a><ul class="sub-menu">';
											foreach($user_menu_items as $item){
												echo '<li><a href="' . htmlspecialchars($item['link']) . '">' . htmlspecialchars($item['label']) . '</a></li>';
											}
											echo '</ul></li>';
										}
										?>
                                   
                                </ul>
								
                            </nav>
                            <div class="header-button">
                                <button type="button" class="th-menu-toggle d-inline-block d-lg-none"><svg xmlns="http://www.w3.org/2000/svg" width="1em" height="1em" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="vertical-align:-0.125em"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg></button>
                            </div>
                        </div>
                        <div class="col-auto d-none d-lg-block">
                            <div class="header-button">
								<?php
								if($session->get_user_id()){
									echo '<a href="/profile" class="icon-btn"><svg xmlns="http://www.w3.org/2000/svg" width="1em" height="1em" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="vertical-align:-0.125em"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.68 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.68a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg></a>';
									echo '<a href="/logout" class="th-btn">Log out</a>';
								}
								else{
									//echo '<a href="/register" class="th-btn">Sign up</a>';
									echo '<a href="/login" class="th-btn">Log in</a>';
								}
								if(!empty($menu_data['cart']['count']) && $cart_link !== ''){
									echo '<a href="' . htmlspecialchars($cart_link) . '" class="icon-btn"><svg xmlns="http://www.w3.org/2000/svg" width="1em" height="1em" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="vertical-align:-0.125em"><circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/><path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"/></svg></a>';
								}
								?>
                                
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </header>

    <?php $this->render_member_subnav(); ?>
    <?php endif; ?>
<?php




		/*
		?>

	
	<!--==============================
	Header Area
==============================-->
    <header class="th-header header-layout1 header-absolute">

            
                        
	
*/
		

	}

	public function public_footer($options=array()) {
		$session = SessionControl::get_instance();
		$session->clear_clearable_messages();
		$settings = Globalvars::get_instance();


	?>
	<?php if ($this->show_site_chrome()): ?>
	   <footer class="footer-wrapper footer-layout1">
        <div class="container">
			<?php
			// The newsletter form posts where a plugin's newsletter_signup link
			// points (email_lists offers its lists page); none offered, no form.
			$newsletter = SiteLinkRegistry::link('newsletter_signup');
			if(!$session->get_user_id() && $newsletter && $settings->get_setting('emails_active')){
			?>
            <div class="footer-top">
                <div class="row gx-0 align-items-center">
                    <div class="col-xl-6">
                        <div class="footer-newsletter-content">
                            <h3 class="mb-15 mt-n1">Subscribe our Newsletter</h3>
                            <p class="footer-text2">Keep updated about deals, new features, and useful info.</p>
                        </div>
                    </div>
                    <div class="col-xl-6">
                        <div class="footer-newsletter">
                            <form class="newsletter-form style2" method="GET" action="<?php echo htmlspecialchars($newsletter['url'], ENT_QUOTES, 'UTF-8'); ?>">
                                <div class="form-group">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="1em" height="1em" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="vertical-align:-0.125em"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>
                                    <input class="form-control" name="email" type="email" placeholder="Email Address" required="">
                                </div>
                                <button type="submit" class="th-btn">Subscribe Now</button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
			<?php
			}
			?>
            <div class="widget-area">
                <div class="row justify-content-between">
                    <div class="col-md-6 col-xxl-3 col-xl-4">
                        <div class="widget footer-widget">
                            <div class="th-widget-about">
                                <div class="about-logo">
								<h3 class="hero-title">ScrollDaddy</h3>
                                    <!--<a class="icon-masking" href="index.html"><span data-mask-src="/theme/scrolldaddy/assets/img/logo.svg" class="mask-icon"></span><img src="/theme/scrolldaddy/assets/img/logo.svg" alt="Sassa"></a>-->
                                </div>
                                <p class="about-text">Manage your screentime and protect against internet threats.</p>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-6 col-xl-auto">
                        <div class="widget widget_nav_menu footer-widget">
                            <h3 class="widget_title">Product</h3>
                            <div class="menu-all-pages-container">
                                <ul class="menu">
                                    <li><a href="https://scrolldaddy.app/pricing">Pricing</a></li>     
                                </ul>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-6 col-xl-auto">
                        <div class="widget widget_nav_menu footer-widget">
                            <h3 class="widget_title">Resources</h3>
                            <div class="menu-all-pages-container">
                                <ul class="menu">
                                    <!--<li><a href="https://scrolldaddy.app/blog">Blog</a></li>-->
                                    <li><a href="https://scrolldaddy.app/page/privacy">Privacy Policy</a></li>
									<li><a href="https://scrolldaddy.app/page/terms">Terms of Service</a></li>
                                    <li><a href="https://scrolldaddy.app/page/faq">FAQ</a></li>
                                    <?php $newsletter_link = SiteLinkRegistry::link('newsletter_signup'); if ($newsletter_link): ?><li><a href="<?php echo htmlspecialchars($newsletter_link['url'], ENT_QUOTES, 'UTF-8'); ?>">Newsletter</a></li><?php endif; ?>
                                </ul>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-6 col-xl-auto">
                        <div class="widget widget_nav_menu footer-widget">
                            <h3 class="widget_title">Use Cases</h3>
                            <div class="menu-all-pages-container">
                                <ul class="menu">
                                    <li><a href="https://scrolldaddy.app/page/social-media-addiction">Block Social Media </a></li>
                                    <li><a href="https://scrolldaddy.app/page/news-doomscrolling">News Doomscrolling </a></li>
                                    <li><a href="https://scrolldaddy.app/page/online-gambling-addiction">Online Gambling Addiction </a></li>
                                    <li><a href="https://scrolldaddy.app/page/porn-addiction">Porn Addiction</a></li>
									<li><a href="https://scrolldaddy.app/page/children-web-filtering">Web Filtering for Children</a></li>
									<li><a href="https://scrolldaddy.app/page/online-safety-seniors">Online Safety for Seniors</a></li>
                                </ul>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-6 col-xl-auto">
                        <div class="widget widget_nav_menu footer-widget">
                            <h3 class="widget_title">Company</h3>
                            <div class="menu-all-pages-container">
                                <ul class="menu">
                                    <li><a href="https://scrolldaddy.app/page/about">About Us</a></li>
                                    <li><a href="https://scrolldaddy.app/page/contact">Contact Us</a></li>
                                
                                </ul>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="copyright-wrap text-center">
            <div class="container">
                <p class="copyright-text">Copyright &copy; 2025 ScrollDaddy. All Rights Reserved.</p>
            </div>
        </div>
    </footer>

    <!--********************************
			Code End  Here 
	******************************** -->

    <!-- Scroll To Top -->
    <div class="scroll-top">
        <svg class="progress-circle svg-content" width="100%" height="100%" viewBox="-1 -1 102 102">
            <path d="M50,1 a49,49 0 0,1 0,98 a49,49 0 0,1 0,-98" style="transition: stroke-dashoffset 10ms linear 0s; stroke-dasharray: 307.919, 307.919; stroke-dashoffset: 307.919;">
            </path>
        </svg>
    </div>
    <?php endif; ?>

    <!--==============================
    All Js File
============================== -->

	<!-- Joinery Validation (Pure JS, no jQuery dependency) -->
	<script src="/assets/js/joinery-validate.js?v=<?php echo $this->asset_mtime('assets/js/joinery-validate.js'); ?>"></script>
    <!-- Main Js File -->
    <script src="/theme/scrolldaddy/assets/js/main.js?v=4"></script>
    <!-- ScrollDaddy Plugin JS -->
    <script src="/theme/scrolldaddy/assets/js/scrolldaddy-plugin.js?v=2"></script>

</body>

</html>
	
	<?php
	
	}

}

?>
