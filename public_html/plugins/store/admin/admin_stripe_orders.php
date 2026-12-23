<?php
/** @joinery-admin class=personal */
	
	require_once(PathHelper::getIncludePath('/includes/AdminPage.php'));
	
	require_once(PathHelper::getIncludePath('/includes/LibraryFunctions.php'));
	require_once(PathHelper::getIncludePath('/plugins/store/includes/StripeHelper.php'));

	require_once(PathHelper::getIncludePath('/plugins/store/data/orders_class.php'));
	require_once(PathHelper::getIncludePath('/plugins/store/data/products_class.php'));
	require_once(PathHelper::getIncludePath('/data/users_class.php'));
	require_once(PathHelper::getIncludePath('/data/users_addrs_class.php'));

	$session = SessionControl::get_instance();
	
	$settings = Globalvars::get_instance();
	
	$stripe_helper = new StripeHelper();
	
	$numperpage = 100;
	$currpage = LibraryFunctions::fetch_variable('currpage', 1, 0, '');
	$nextpage = $currpage + 1;
	$offset = LibraryFunctions::fetch_variable('offset', 0, 0, '');
	$startdate = LibraryFunctions::fetch_variable('startdate', NULL, 0, '');	
	$enddate = LibraryFunctions::fetch_variable('enddate', NULL, 0, '');	
	
	if($startdate){
		$display_startdate = $startdate;	
		$startdate = strtotime($startdate . '00:00:01');
	}
	else{
		//DEFAULT
		$startdate = strtotime('-1 month',time());
		$display_startdate = gmdate("Y-m-d", $startdate);
	}

	if($enddate){
		$display_enddate = $enddate;
		$enddate = strtotime($enddate . '23:59:59');	
	}	
	else{
		//DEFAULT
		$enddate = time();
		$display_enddate = gmdate("Y-m-d", $enddate);
	}

	$created = array();
	$created['gte'] = $startdate;
	$created['lte'] = $enddate;
	
	// A site with no Stripe keys has no charges to list: say so instead of failing.
	$stripe_error = null;
	$charges = array();
	try {
		if($offset){
			$charges = $stripe_helper->get_charges(['limit' => $numperpage, 'starting_after' => $offset, 'created' => $created]);
		}
		else{
			$charges = $stripe_helper->get_charges(['limit' => $numperpage, 'created' => $created]);
		}
	} catch (StripeHelperException $e) {
		$stripe_error = $e->getMessage();
	}

	// The page object draws the form and the table in print format too.
	$page = new AdminPage();
	if(empty($_GET['print-format'])){
		$page->admin_header(
		array(
			'menu-id'=> 'stripe-payments',
			'page_title' => 'Stripe orders',
			'readable_title' => 'Stripe orders',
		'breadcrumbs' => array(
			'Orders'=>'/plugins/store/admin/admin_orders', 
			'Stripe Orders' => '',
		),
			'session' => $session,
		)
		);	

	}
	
	if ($stripe_error !== null) {
		echo '<div class="alert alert-warning">' . htmlspecialchars($stripe_error) . ' Add the keys on the Payments settings page.</div>';
		if (empty($_GET['print-format'])) {
			$page->admin_footer();
		}
		return;
	}

	$formwriter = $page->getFormWriter('form1', [
		'method' => 'GET',
		'action' => '/plugins/store/admin/admin_stripe_orders'
	]);
	$formwriter->begin_form();
	$formwriter->dateinput('startdate', 'Start Date', [
		'value' => $display_startdate
	]);
	$formwriter->dateinput('enddate', 'End Date', [
		'value' => $display_enddate
	]);
	$formwriter->hiddeninput('source', '', ['value' => 'form']);
	$formwriter->submitbutton('btn_submit', 'Submit');
	$formwriter->end_form();	
	
	//PAGINATION
	echo '<br /><br />';
	if($offset){
		echo '<a href="/plugins/store/admin/admin_stripe_orders?startdate='.$display_startdate.'&enddate='.$display_enddate.'"><< Back to page 1</a>';
		echo ' <strong>Page '.$currpage.'</strong> ';
	}
	
	if(count($charges['data'] ?? array()) == $numperpage){
		$last_charge_number = $numperpage - 1;
		$last_charge = $charges['data'][$last_charge_number];
		echo 'Multiple pages of results:  <a href="/plugins/store/admin/admin_stripe_orders?offset='.$last_charge->id.'&startdate='.$display_startdate.'&enddate='.$display_enddate.'&currpage='.$nextpage .'">Next page >></a> ';
	}

	$headers = array('Date', 'Order #', 'Total Amount', 'Billing User', 'Billing Email', 'Address');
	//$altlinks = array('Print format' => '/plugins/store/admin/admin_stripe_orders?print-format=true&startdate='.$display_startdate.'&enddate='.$display_enddate);
	$altlinks = array();
	$box_vars =	array(
		'altlinks' => $altlinks,
		'title' => "Stripe payments"
	);
	$page->tableheader($headers, $box_vars);

	$chargenum = 0;
	foreach($charges as $charge) {
		$chargenum++;
		if($charge->paid){
			$rowvalues = array();
			$conoffset = $charge->id;
			//array_push($rowvalues, $conoffset);
			
			$order_items = NULL;
			$order_user = NULL;
			if($charge->metadata['ord_order_id']){
				try{
					$order = new Order($charge->metadata['ord_order_id'], TRUE);
					$order_user = new User($order->get('ord_usr_user_id'), TRUE);
					$order_items = $order->get_order_items();
				}
				catch (exception $e){
					$order = new Order(NULL);
					$order_user = new User(NULL);
				}
			}
			
			array_push($rowvalues, '('.$chargenum . ') '.gmdate("Y-m-d", $charge->created));
			
			if(strpos((string)$charge->description, 'Integral Zen - Order') !== FALSE){
				//print_r($charge['metadata']);
				$description = 'Old Website Recurring Donation';
			}
			else if(strpos((string)$charge->description, 'Invoice') !== FALSE){
				$description =  $charge->description . ' - New Website Recurring Donation' ;
			}
			else if($charge->description){
				$description =  $charge->description;
			}
			else{
				$description = 'One time donation or event registration';
			}		
			
			if($order_items){
				foreach($order_items as $order_item) {
					$product_data = $order_item->get_data();
					if(!empty($product_data['comment'])){
						$description = Markup::format('%s<br /><b> (Note: %s)</b>', $description, (string)$product_data['comment']);
					}
					foreach($order_item->buyer_notes() as $note){
						$description = Markup::format('%s<br /><b> (Note: %s)</b>', $description, $note);
					}
				}
			}
			
			if($charge->metadata['ord_order_id']){
				array_push($rowvalues, Markup::format('<a href="/plugins/store/admin/admin_order?ord_order_id=%s">Order %s</a> - %s', urlencode((string)$charge->metadata['ord_order_id']), $charge->metadata['ord_order_id'], $description));
			}
			else if($charge->payment_intent){
				$order = Order::GetByStripePaymentIntent($charge->payment_intent); 
				if($order){
					array_push($rowvalues, Markup::format('<a href="/plugins/store/admin/admin_order?ord_order_id=%d">Order %d</a> - %s', $order->key, $order->key, $description));
				}
				else{
					array_push($rowvalues, Markup::format('%s <span class="text-muted">(No matching order — PI: %s...)</span>', $description, substr($charge->payment_intent, 0, 25)));
				}			
			}
			else{
				array_push($rowvalues, $description);
			}

			//array_push($rowvalues, $charge->payment_intent);
			// Stripe names each charge's currency; it need not be the site's.
			$currency = (string)$charge->currency;
			$amount = Markup::of(CurrencyHelper::money(CurrencyHelper::from_minor($charge->amount, $currency), $currency));
			if($charge->amount_refunded){
				$amount = Markup::format('%s (%s REFUNDED)', $amount, Markup::of(CurrencyHelper::money(CurrencyHelper::from_minor($charge->amount_refunded, $currency), $currency)));
			}
			array_push($rowvalues, $amount);

			if(strpos((string)$charge->description, 'Integral Zen - Order') !== FALSE){
				array_push($rowvalues, $charge['metadata']['customer_name']);
				array_push($rowvalues, $charge['metadata']['customer_email']);
				$user = User::GetByEmail(strtolower($charge['metadata']['customer_email']));
				if($user){
					$address_id = $user->get_default_address();
					$address = new Address($address_id, TRUE);
					array_push($rowvalues, $address->get_address_string());
				}
				else{
					array_push($rowvalues, '');
				}
			}
			else if($charge->metadata['ord_order_id']){
				array_push($rowvalues, $order_user->display_name());
				array_push($rowvalues,  $order_user->get('usr_email'));
				array_push($rowvalues, $charge->billing_details->address->line1. ' ' . $charge->billing_details->address->line2. ' ' . $charge->billing_details->address->city. ' ' . $charge->billing_details->address->state. ' ' . $charge->billing_details->address->postal_code. ' ' . $charge->billing_details->address->country);				
			}
			else{
				array_push($rowvalues, $charge->billing_details->name);
				array_push($rowvalues, $charge->billing_details->email);
				array_push($rowvalues, $charge->billing_details->address->line1. ' ' . $charge->billing_details->address->line2. ' ' . $charge->billing_details->address->city. ' ' . $charge->billing_details->address->state. ' ' . $charge->billing_details->address->postal_code. ' ' . $charge->billing_details->address->country);

			}				

			//array_push($rowvalues, $charge->created);

			$page->disprow($rowvalues);
		}
	}
	$page->endtable();	
	
	//echo '<a style="text-align:center" href="/plugins/store/admin/admin_stripe_orders?offset='.$offset .'">Next 100 >></a>';

	if(empty($_GET['print-format'])){
		$page->admin_footer();
	}
?>
