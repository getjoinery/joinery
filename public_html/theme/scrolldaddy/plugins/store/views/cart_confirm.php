<?php
	require_once(PathHelper::getIncludePath('plugins/store/includes/ShoppingCart.php'));
	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
	// PathHelper is already loaded
require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));

	$settings = Globalvars::get_instance();

	$cart = ShoppingCart::current();
	$receipts = $cart->last_receipt;

	// A payment taken but not made into an order is shown in place of any
	// receipt, as on the platform's own page: the buyer has paid and must not
	// be told that it did not go through.
	$session = SessionControl::get_instance();
	$not_completed = $session->get_messages(StoreAddress::get('cart', 'confirm'), DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, ShoppingCart::PAYMENT_NOT_COMPLETED);
	$session->mark_shown($not_completed);
	
	$page = new PublicPage(TRUE);
	$page->public_header(array(
		'is_valid_page' => $is_valid_page,
		'title' => "Checkout confirmation"
	));
	echo PublicPage::BeginPage('Checkout confirmation');
	//echo PublicPage::BeginPanel();	

	$settings = Globalvars::get_instance();
	$defaultemail = $settings->get_setting('defaultemail');

	if($not_completed){
		?>
		<section class="space">
			<div class="container">
				<div class="error-content">
					<h2 class="error-title">Payment Received</h2>
					<?php foreach ($not_completed as $msg): ?>
					<p class="error-text"><?php echo htmlspecialchars($msg->message, ENT_QUOTES, 'UTF-8'); ?></p>
					<?php endforeach; ?>
				</div>
			</div>
		</section>
		<?php
	}
	elseif($receipts){
		//IN SCROLLDADDY WE ONLY HAVE ONE ITEM PURCHASED
		$receipt = $receipts[1];
		
		?>
		<section class="space">
			<div class="container">
				<div class="error-content">
					<h2 class="error-title">Welcome to ScrollDaddy!</h2>
					<p class="error-text">You purchased the <?php echo htmlspecialchars((string)$receipt['pname'], ENT_QUOTES, 'UTF-8'); ?> . We sent your password to the email you provided. </p>
					<a href="/profile/dns_filtering/devices" class="th-btn"><svg xmlns="http://www.w3.org/2000/svg" width="1em" height="1em" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="vertical-align:-0.125em;margin-right:0.5rem"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9,22 9,12 15,12 15,22"/></svg>Log in and set up your devices</a>
				</div>
			</div>
		</section>		
		
		
		<?php		
	}
	else{
		?>
		<p>Your recent purchase is not available.  It could be that it didn't go through, or perhaps it's been too much time since it was processed.</p>
		<p>If you think something is wrong, please contact us at <a href="mailto:<?php echo htmlspecialchars((string)$defaultemail, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars((string)$defaultemail, ENT_QUOTES, 'UTF-8'); ?></a>.</p>	

		<?php
	}
	

	//echo PublicPage::EndPanel();
	echo PublicPage::EndPage();
	$page->public_footer($foptions=array('track'=>TRUE));
?>