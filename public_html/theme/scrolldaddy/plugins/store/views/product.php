<?php
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
// PathHelper is already loaded
require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));
require_once(PathHelper::getThemeFilePath('product_logic.php', 'logic', 'system', null, 'store', false));

	// Always call product_logic - it contains essential business logic
	$page_vars = process_logic(product_logic(array_merge($_GET, $_POST, $params ?? [])));
	$product = $page_vars['product'];
	$product_version = $page_vars['product_version'];
	$cart = $page_vars['cart'];

	// Set product_id for the form
	$product_id = $product ? $product->key : null;

	$page = new PublicPage();
	$page->public_header(array(
	'is_valid_page' => $is_valid_page,
	'title' => $product->get('pro_name')
	));
	

	if(!$product->get('pro_is_active')){
		PublicPage::OutputGenericPublicPage('Product not available', 'Product not available', '<p>Sorry, this item is currently not available for purchase/registration.</p>');	
	}
	
	echo PublicPage::BeginPage('Add to Cart');
	
	?>
	<!--==============================
Career Area
==============================-->
    <section class="overflow-hidden space">
        <div class="container">
            <div class="row">
                <div class="col-xxl-8 col-lg-7">
                    <div class="job-single mb-0">
                        <div class="job-author-wrapp">
                            <!--<div class="job-author">
                                <img src="assets/img/normal/career-logo7.png" alt="Image">
                            </div>-->
                            <div class="author-info">
                                <h2 class="sec-title page-title mb-10"><?php echo htmlspecialchars((string)$product->get('pro_name'), ENT_QUOTES, 'UTF-8'); ?></h2>
                            </div>
                        </div>
                        <div class="job-description mb-40">
                            <?php
                            $tier_access = $page_vars['tier_access'];
                            if ($tier_access['allowed']) {
                                echo $product->get('pro_description');
                            } else {
                                require_once(PathHelper::getIncludePath('includes/tier_gate_prompt.php'));
                                render_tier_gate_prompt($tier_access, ['preview_html' => get_tier_gate_preview_html($product->get('pro_description'))]);
                            }
                            ?>

                        </div>
                       
                    </div>
                </div>
                <div class="col-xxl-4 col-lg-5">
                    <aside class="sidebar-area">
                        <div class="widget widget_info  ">
                            <h3 class="widget_title">			<?php
			if($product->is_sold_out()){
				echo '<p>Sorry, this item is currently sold out.</p>';		
			}
			else if($product->get_readable_price()){
				echo 'Your Info'; //echo $product->get_readable_price();
			} 
			?></h3>
							<?php
						
					// A refused add comes back here with the reason (product_logic).
				if (!empty($page_vars['form_error'])) {
					echo '<div class="alert alert-danger" role="alert">' . implode('<br>', array_map(function ($line) {
						return htmlspecialchars(trim($line), ENT_QUOTES, 'UTF-8');
					}, preg_split('#<br\s*/?>#i', (string)$page_vars['form_error']))) . '</div>';
				}
					//AN OWNER OF AN OWN-ONCE PRODUCT GETS A NOTICE, NOT A BUY BUTTON
				if(!empty($page_vars['already_owned'])){
					echo '<p><strong>You already own this.</strong> It is listed with your '
						. '<a href="/profile#orders">purchases</a>.</p>';
				}
					//DO NOT DISPLAY THE PRODUCT IF IT IS SOLD OUT 
				else if(!$product->is_sold_out() && $tier_access['allowed']){
					$product_url = $product->get_url();
					$formwriter = $page->getFormWriter('product_form', ['action' => $product_url, 'method' => 'POST']);
					echo $formwriter->begin_form();
					$formwriter->hiddeninput('product_id', '', ['value' => $product_id]);

					if ($product->output_product_form($formwriter, $page_vars['user'], null, $product_version->key)) {


						echo $formwriter->submitbutton('btn_submit', 'Add to Cart', ['class' => 'btn btn-primary']);
					}
					echo $formwriter->end_form();
					$product->output_javascript($formwriter, array());
				}
				?>
							
							
							
							
                            <!--<div class="info-list">
                                <ul>
                                    <li>
                                        <strong>Position: </strong>
                                        <span>Senior UI/UX Designer </span>
                                    </li>
                                    <li>
                                        <strong>Vacancy: </strong>
                                        <span>02 </span>
                                    </li>
                                    <li>
                                        <strong>Location: </strong>
                                        <span>Fully Remotely Based</span>
                                    </li>
                                    <li>
                                        <strong>Salary Range: </strong>
                                        <span>$800 - $1000 (Based on your experience)</span>
                                    </li>
                                    <li>
                                        <strong>Deadline: </strong>
                                        <span>3rd June, 2024</span>
                                    </li>
                                </ul>
                            </div>-->
                           <!-- <a class="th-btn btn-fw" href="job-details.html">Apply Now</a>-->
                        </div>
                        
                    </aside>
                </div>
            </div>
        </div>
    </section>

	

		<?php
	echo PublicPage::EndPage();
$page->public_footer($foptions=array('track'=>TRUE));
?>