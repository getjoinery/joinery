<?php
	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
	// PathHelper is already loaded
require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));
	require_once(PathHelper::getThemeFilePath('cart_logic.php', 'logic', 'system', null, 'store', false));

	$page_vars = process_logic(cart_logic(array_merge($_GET, $_POST)));
	$cart = $page_vars['cart'];
	$currency_symbol = $page_vars['currency_symbol'];
	$currency_code = $page_vars['currency_code'];
	$session = $page_vars['session'];

	$page = new PublicPage(TRUE);
	$page->public_header(array(
		'is_valid_page' => $is_valid_page,
		'title' => 'Checkout'
	));

	echo PublicPage::BeginPage('Checkout');

	?>
<!--==============================
Contact Area
==============================-->

<div class="space">
        <div class="container">
<?php // Removing a line or a coupon is a POST: one empty form, and each Remove is a button that sends through it (no nested forms). ?>
<form id="jy-cart-act" method="post" action="<?php echo htmlspecialchars($page_vars['store_urls']['cart'], ENT_QUOTES, 'UTF-8'); ?>"></form>

            <div class="row gy-4 flex-row-reverse">
                <div class="col-lg-6 col-xl-7">
					<div class="contact-item-wrap">
                        <div class="title-area mt-n2 mb-25">
                            <h3 class="sec-title">Cart</h3>
                        </div>

							<?php			
							foreach($cart->items as $key => $cart_item) {
								list($quantity, $product, $data, $price, $discount) = $cart_item;
								$product_version = $product->get_product_versions(TRUE, $data['product_version']);

								$coupon_discount_words = '';
								//HANDLE COUPONS
								if($discount){
									$coupon_discount_words = ' ('.$currency_symbol.number_format($discount, 2, '.', ','). ' coupon)'; 
								}
								
								?>
                        <div class="contact-item">
                            <div class="contact-item_icon"><i class=""><img src="assets/img/icon/message.svg" alt=""></i>
                            </div>
                            <div class="media-body">
                                <span class="contact-item_title"><?php echo htmlspecialchars($product->get('pro_name').' '. $product_version->get('prv_version_name'), ENT_QUOTES, 'UTF-8');?></span>
								<span class="contact-item_text"><?php echo $product->get_readable_price($product_version->key). $coupon_discount_words; ?></span>
                                <span class="contact-item_text"><button type="submit" form="jy-cart-act" name="r" value="<?php echo (int)$key; ?>" class="btn btn-link p-0 align-baseline">Remove</button></span>
								<p class=""><?php echo htmlspecialchars((string)$product->get('pro_short_description'), ENT_QUOTES, 'UTF-8'); ?></p>
                            </div>
                        </div>
				  
									  
								<?php
							}	

							
							?>

                            
                            
                     

                        <div class="contact-item">

                            <div class="media-body">
                                <span class="contact-item_text">Total
                                    <?php echo $currency_symbol; ?><?php echo  number_format($cart->get_total(), 2, '.', ','); ?></span>
                            </div>
                        </div>
					</div>
						
						



					<!-- Coupons Section -->
					<?php
					$settings = Globalvars::get_instance();
					if($settings->get_setting('coupons_active')){
					?>
					<div class="contact-item-wrap mt-40">
                        <div class="title-area mt-n2 mb-25">
                            <h3 class="sec-title">Coupons</h3>
                        </div>

						<?php
						//DEBUG LIST ALL COUPONS
						if(Access::permits(CouponCode::access_level('read'), $session) && TestMode::active()){
							echo '<div style="border: 3px solid blue; padding: 10px; margin: 10px;">Test mode:';
							foreach(($page_vars['all_coupons'] ?? array()) as $coupon){
								$formwriter = $page->getFormWriter('form_test_coupon', ['action' => $page_vars['store_urls']['cart'], 'method' => 'GET']);
								$formwriter->begin_form();
								echo $formwriter->hiddeninput('coupon_code', $coupon->get('ccd_code'));
								echo $formwriter->submitbutton('btn_submit', 'Add '.$coupon->get('ccd_code'), ['class' => 'btn btn-secondary']);
								echo $formwriter->end_form();
							}
							echo '</div>';
						}


						$formwriter = $page->getFormWriter('form_coupon', ['action' => $page_vars['store_urls']['cart'], 'method' => 'GET']);
						$formwriter->begin_form();
						echo '<div style="display: flex; align-items: center;">';
						echo $formwriter->textinput('coupon_code', 'Coupon Code', ['maxlength' => 255]);

						if(!empty($page_vars['coupon_error'])){
							echo '<p>'.htmlspecialchars($page_vars['coupon_error'], ENT_QUOTES, 'UTF-8').'</p>';
						}
						echo $formwriter->submitbutton('btn_submit', 'Add', ['class' => 'btn btn-primary']);
						echo $formwriter->end_form();
						echo '</div>';

						foreach($cart->coupon_codes as $coupon_code){
							$coupon_code_obj = CouponCode::GetByColumn('ccd_code', $coupon_code);
							// A code deleted since it went into the cart is not shown as applied.
							if(!$coupon_code_obj){
								continue;
							}
						?>
						<div class="media-body">
							<span class="contact-item_text">Coupon applied: <?php echo htmlspecialchars((string)$coupon_code, ENT_QUOTES, 'UTF-8') . ' ('.$coupon_code_obj->get_readable_discount(). ' discount ) <button type="submit" form="jy-cart-act" name="rc" value="'.htmlspecialchars($coupon_code, ENT_QUOTES).'" class="btn btn-link p-0 align-baseline">remove</button>'; ?></span>
						</div>
						<?php
						}
						?>
					</div>
					<?php
					}
					?>
					
					
                    
                </div>
                <div class="col-lg-6 col-xl-5">
					<?php // The billing details and the payment are taken on the checkout page. ?>
					<?php if(!empty($cart->items)){ ?>
                    <div class="contact-item-wrap">
                        <div class="title-area mt-n2 mb-40">
                            <h3 class="sec-title">Checkout</h3>
                        </div>
						<a href="<?php echo htmlspecialchars($page_vars['store_urls']['checkout'], ENT_QUOTES, 'UTF-8'); ?>" class="th-btn">Continue to checkout</a>
                    </div>
					<?php } ?>
                    
					
					
                </div>
            </div>
        </div>
    </div>










           

					
	<?php
	echo PublicPage::EndPage();
	$page->public_footer($foptions=array('track'=>TRUE));
?>

