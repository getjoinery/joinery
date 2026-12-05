<?php
/**
 * ScrollDaddy's plans page (/pricing): core's pricing_logic(), in the
 * theme's own cards and monthly/yearly switch.
 *
 * @version 2.0.0 - core's page variables (offers from TierOfferRegistry), not the store's products
 */
require_once(PathHelper::getThemeFilePath('pricing_logic.php', 'logic'));
require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));

$page_vars = process_logic(pricing_logic(array_merge($_GET, $params ?? [])));
$period = $page_vars['period'];

$page = new PublicPage(TRUE);
$page->public_header(array(
	'is_valid_page' => $is_valid_page,
	'title' => 'Pricing',
));
echo PublicPage::BeginPage('Pricing');

// A notice from the plans' seller (a campaign coupon that just applied).
if ($page_vars['notice']) {
	echo '<div class="container" style="margin-top:1rem;"><div style="background:#d4edda;color:#155724;padding:0.875rem 1.25rem;border-radius:8px;border:1px solid #c3e6cb;" role="status">' . $page_vars['notice'] . '</div></div>';
}
?>
    <section class="space">
        <div class="container">
            <div class="title-area text-center">
                <h2 class="sec-title">Plans</h2>
                <div class="pricing-tabs">
                    <div class="switch-area">
                        <label class="toggler toggler--is-active ms-0" id="filt-monthly">Monthly</label>
                        <div class="toggle">
                            <input type="checkbox" id="switcher" class="check"<?php echo $period === 'year' ? ' checked' : ''; ?>>
                            <b class="b switch"></b>
                        </div>
                        <label class="toggler" id="filt-yearly">Yearly</label>
                    </div>
                    <?php echo PageScript::src('theme/scrolldaddy/assets/js/pricing-toggle.js'); ?>
                    <div class="discount-tag">
                        <svg width="54" height="41" viewBox="0 0 54 41" fill="none" xmlns="http://www.w3.org/2000/svg">
                            <path fill-rule="evenodd" clip-rule="evenodd" d="M15.5389 7.99353C15.4629 8.44111 15.3952 8.82627 15.3583 9.02966C15.1309 10.2666 14.942 13.4078 14.062 15.5433C13.3911 17.1727 12.3173 18.2233 10.6818 17.8427C9.19525 17.4967 8.26854 16.0251 7.82099 13.9916C6.85783 9.61512 8.00529 2.6265 8.90147 0.605294C8.99943 0.384693 9.25826 0.284942 9.48075 0.382666C9.70224 0.479891 9.80333 0.737018 9.70537 0.957619C8.84585 2.89745 7.75459 9.6061 8.67913 13.8076C9.04074 15.4498 9.68015 16.7144 10.881 16.9937C12.0661 17.2698 12.7622 16.3933 13.2485 15.2121C14.1054 13.134 14.273 10.0757 14.4938 8.87118C14.6325 8.11613 15.0798 5.22149 15.1784 4.9827C15.3016 4.68358 15.5573 4.69204 15.641 4.70108C15.7059 4.708 16.0273 4.76322 16.0423 5.15938C16.2599 10.808 20.5327 19.3354 26.8096 25.0475C33.0314 30.7095 41.2522 33.603 49.4783 28.0026C49.6784 27.8669 49.9521 27.9178 50.0898 28.1157C50.2269 28.3146 50.1762 28.5863 49.9762 28.7219C41.3569 34.5897 32.7351 31.6217 26.217 25.6902C20.7234 20.6913 16.7462 13.5852 15.5389 7.99353Z" fill="var(--theme-color)" />
                            <path fill-rule="evenodd" clip-rule="evenodd" d="M49.2606 28.5952C48.2281 28.5096 47.1974 28.4571 46.1708 28.2919C43.4358 27.8522 40.6863 26.8206 38.4665 25.1551C38.2726 25.0089 38.2345 24.7355 38.3799 24.5438C38.5267 24.3517 38.8021 24.3145 38.9955 24.4592C41.1013 26.0411 43.7143 27.0136 46.3092 27.4305C47.4844 27.6191 48.6664 27.6581 49.8489 27.7714C49.9078 27.7778 50.4232 27.8114 50.53 27.8482C50.7793 27.9324 50.8288 28.1252 50.8402 28.2172C50.8506 28.2941 50.8446 28.3885 50.7944 28.4939C50.7528 28.5801 50.6349 28.7253 50.4357 28.886C49.7992 29.4029 48.1397 30.3966 47.8848 30.5884C44.9622 32.7862 42.6161 35.3187 40.0788 37.9235C39.9097 38.0958 39.6311 38.1004 39.4566 37.9332C39.2821 37.766 39.2778 37.49 39.4459 37.3172C42.0151 34.6792 44.3946 32.1179 47.353 29.8939C47.5278 29.7615 48.5366 29.0813 49.2606 28.5952Z" fill="var(--theme-color)" />
                        </svg>
                        Save 17%
                    </div>
                </div>
            </div>
            <div id="monthly" class="wrapper-full">
                <div class="row justify-content-center">
					<?php foreach ($page_vars['plans'] as $plan) { ?>
                    <div class="col-xl-4 col-md-6">
                        <div class="price-box th-ani<?php echo $plan['action'] === 'current' ? ' active' : ''; ?>">
                            <div class="price-title-wrap">
                                <h3 class="box-title"><?php echo htmlspecialchars($plan['name'], ENT_QUOTES, 'UTF-8'); ?></h3>
                            </div>
							<?php echo $plan['summary']; ?>
                            <h4 class="box-price"><?php echo $plan['price']; ?><span class="duration"><?php echo htmlspecialchars($plan['period_suffix'], ENT_QUOTES, 'UTF-8'); ?></span></h4>
                            <div class="box-content">
                                <div class="available-list">
									<?php echo $plan['description']; ?>
                                </div>
								<?php if ($plan['action'] === 'current') { ?>
                                <span class="th-btn btn-fw style-radius" aria-disabled="true">Your current plan</span>
								<?php } else { ?>
                                <a href="<?php echo htmlspecialchars($plan['url'], ENT_QUOTES, 'UTF-8'); ?>" class="th-btn btn-fw style-radius"><?php echo $plan['action'] === 'switch' ? 'Switch to this plan' : 'Get Started'; ?></a>
								<?php } ?>
                            </div>
                        </div>
                    </div>
					<?php } ?>
                </div>
            </div>

            <div class="row justify-content-center">
                <div class="col-lg-9">
                    <div class="sd-business-promo">
                        <h3 class="sd-business-promo__title">Buying for a team, school, or nonprofit?</h3>
                        <p class="sd-business-promo__text">We offer volume discounts for businesses and organizations. Drop us a line and we'll put together a plan that fits.</p>
                        <a href="mailto:info@scrolldaddy.app?subject=Business%20Discount%20Inquiry" class="th-btn style-radius">Email info@scrolldaddy.app</a>
                    </div>
                </div>
            </div>
        </div>
    </section>
<?php
echo PublicPage::EndPage();
$page->public_footer(array('track' => TRUE));
