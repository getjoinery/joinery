<?php
	error_reporting(E_ERROR | E_PARSE);
	if (!class_exists('PathHelper')) {
		require_once(dirname(__DIR__, 3) . '/includes/PathHelper.php');
	}
	require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
	require_once(PathHelper::getIncludePath('includes/AdminPage.php'));
	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
	require_once(PathHelper::getIncludePath('plugins/store/includes/StripeHelper.php'));

	require_once(PathHelper::getIncludePath('plugins/store/data/orders_class.php'));
	require_once(PathHelper::getIncludePath('plugins/store/data/products_class.php'));
	require_once(PathHelper::getIncludePath('plugins/store/data/stripe_customers_class.php'));
	require_once(PathHelper::getIncludePath('data/users_class.php'));
	require_once(PathHelper::getIncludePath('data/users_addrs_class.php'));
	require_once(PathHelper::getIncludePath('plugins/store/data/stripe_invoices_class.php'));

	require_once(PathHelper::getIncludePath('data/event_logs_class.php'));
	
	$session = SessionControl::get_instance();
	// Every row this writes (orders, addresses, people, invoices) is personal.
	$session->check_permission('personal:write');
	// A button on the Orders page (POST), never a link: a link is a GET any
	// other site can make the browser follow.
	if (PHP_SAPI !== 'cli' && !LibraryFunctions::isFormSubmission()) {
		throw new SystemDisplayableError('Run this with the Sync Orders button on the Orders page.');
	}

	$stripe_helper = new StripeHelper();

	$event_log = new EventLog(NULL);
	$event_log->set('evl_event', 'stripe_charges_synchronize');
	$event_log->set('evl_usr_user_id', User::USER_SYSTEM);
	// The run's own log row is the site's record, not the person's edit.
	SystemBase::server_initiated_write(function () use ($event_log) { $event_log->save(); });
	$event_log->load();
	
	$settings = Globalvars::get_instance();

	
	$numperpage = 100;
	$currpage = LibraryFunctions::fetch_variable('currpage', 1, 0, '');
	$nextpage = $currpage + 1;
	$offset = LibraryFunctions::fetch_variable('offset', 0, 0, '');
	$startdate = LibraryFunctions::fetch_variable('startdate', NULL, 0, '');	
	$enddate = LibraryFunctions::fetch_variable('enddate', NULL, 0, '');	
	$verbose = LibraryFunctions::fetch_variable('verbose', NULL, 0, '');
	
	if($startdate){
		$display_startdate = $startdate;	
		$startdate = strtotime($startdate . '00:00:01');
	}
	else{
		//DEFAULT
		if(!empty($_REQUEST['html-format'])){
			$startdate = strtotime('-1 month',time());
		}
		else{
			$startdate = strtotime('-1 year',time());
		}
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
	
	if($offset){
		$charges = $stripe_helper->get_charges(['limit' => $numperpage, 'starting_after' => $offset, 'created' => $created]);
	}
	else{
		$charges = $stripe_helper->get_charges(['limit' => $numperpage, 'created' => $created]);
	}


	

	$page = NULL;   // an AdminPage only for the html-format view
	if(!empty($_REQUEST['html-format'])){
		$page = new AdminPage();
		$page->admin_header(
		array(
			'menu-id'=> 'stripe-payments',
			'page_title' => 'Stripe charges synchronize',
			'readable_title' => 'Stripe charges synchronize',
		'breadcrumbs' => array(
			'Orders'=>'/plugins/store/admin/admin_orders',
			'Stripe charges synchronize' => '',
		),
			'session' => $session,
		)
		);	
				
		

	
		$formwriter = $page->getFormWriter('form1', ['action' => '/utils/stripe_charges_synchronize']);
		$formwriter->begin_form();
		$formwriter->hiddeninput('html-format', '', ['value' => 1]);
		$formwriter->dateinput("startdate", "Start Date", ['value' => $display_startdate]);
		$formwriter->dateinput("enddate", "End Date", ['value' => $display_enddate]);
		$formwriter->hiddeninput('source', 'form');
		$formwriter->submitbutton('btn_submit', 'Submit');
		$formwriter->end_form();
		
		
		if($verbose){
			$headers = array('Date', 'Order #', 'Total Amount', 'Billing User', 'Billing Email', 'Address');
			//$altlinks = array('Print format' => '/admin/stripe_charges_synchronize?print-format=true&startdate='.$display_startdate.'&enddate='.$display_enddate);
			$altlinks = array();
			$box_vars =	array(
				'altlinks' => $altlinks,
				'title' => "Stripe charges synchronize"
			);
			$page->tableheader($headers, $box_vars);
		}
		else{
			$pageoptions['title'] = 'Stripe charges synchronize';
			$page->begin_box($pageoptions);
		}
	}
	
	$num_processed = 0;
	$pagenum = 1;
	$chargenum = 0;
	
	//SAFEGUARD, ONLY RUN 50 PAGES
	while($pagenum <= 50){
		echo '<b>Page '.$pagenum.', Count: '.count($charges['data']).'</b><br>';
		$pagenum++;
			
		foreach($charges as $charge) {
			$chargenum++;
			if(!$verbose){
				echo "Processing charge ". $chargenum."...<br>\n";
			}
			$error = '';
			if($charge->paid){
				$rowvalues = array();
				//print_r($charge);
				//echo 'Order count: '.$chargenum.'<br>';
				
				$found_order = FALSE;
				$order = NULL;
				if($charge->metadata['ord_order_id']){
					try{
						$order = new Order($charge->metadata['ord_order_id'], TRUE);
						$found_order = TRUE;
						if($verbose){
							echo 'Found order from metadata<br>';
						}
					}
					catch (exception $e){
						$found_order = FALSE;
					}	
				}
				
				if(!$found_order && $charge->payment_intent){
					$order = Order::GetByStripePaymentIntent($charge->payment_intent);
					if($order && $order->key){
						if($verbose){
							echo 'Found order from payment intent<br>';
						}
						$found_order = TRUE;
					}
				}
				
				if(!$found_order && $charge->id){
					$order = Order::GetByStripeCharge($charge->id);
					if($order && $order->key){
						if($verbose){
							echo 'Found order from charge id<br>';
						}
						$found_order = TRUE;
					}
					else{
						//IT MAY BE AN INITIAL SUBSCRIPTION
						//CHECK TO SEE IF THE CHARGE IS IN THE INVOICES TABLE
						$existing_invoices = new MultiStripeInvoice(array('stripe_charge_id' => $charge->id));
						$existing_invoices->load();
						foreach ($existing_invoices as $existing_invoice){
							//GET THE SUBSCRIPTION AND CHECK THE ORDER ITEMS FOR THE SUBSCRIPTION
							if($existing_invoice->get('siv_stripe_subscription_id')){
								$order_items = new MultiOrderItem(array('stripe_subscription_id' => $existing_invoice->get('siv_stripe_subscription_id')));
								$found_order_items = $order_items->count_all();
								if($found_order_items){
									$order_items->load();
									$order_item = $order_items->get(0);
									$order = new Order($order_item->get('odi_ord_order_id'), TRUE);
									$found_order = TRUE;
									if($verbose){
										echo 'Found order from charge id by using subscription<br>';
									}
								}
							} 
						}
					}
				}		

				if(!$found_order || $order === NULL){
					$order = new Order(NULL);
					if(StripeHelper::isTestMode()){
						$order->set('ord_test_mode', true);
					}
					echo '<b>NEW ORDER</b><br>';
					if($verbose){
						echo 'Time: '.$order->get('ord_timestamp').'<br>';
					}
					$order->set('ord_timestamp', gmdate("c", $charge->created));
					$order->set('ord_status', Order::STATUS_PAID);
					$order->save();
					$order->load();
				}


				//HANDLE THE ORDER USER
				$found_user = FALSE;
				$order_user = NULL;
				if($order->get('ord_usr_user_id')){
					$order_user = new User($order->get('ord_usr_user_id'), TRUE);
					if($order_user->key){
						$found_user = TRUE;
					}
				}

				if(!$found_user && $charge->customer){
					$sync_uid = StripeCustomer::GetUserIdByCustomerId($charge->customer, false);
					$order_user = $sync_uid ? new User($sync_uid, TRUE) : NULL;
					if($order_user && $order_user->key){
						$found_user = TRUE;
					}
				}
				
				if(!$found_user && $charge['metadata']['customer_email']){
					$order_user = User::GetByEmail($charge['metadata']['customer_email']);
					if($order_user && $order_user->key){
						$found_user = TRUE;
					}
				}
				
				if(!$found_user && $charge->billing_details->email){
					$order_user = User::GetByEmail($charge->billing_details->email);
					if($order_user && $order_user->key){
						$found_user = TRUE;
					}
				}			

				if(!$found_user && $order->get('ord_stripe_invoice_id')){
					$existing_invoices = new MultiStripeInvoice(array('stripe_foreign_invoice_id' => $order->get('ord_stripe_invoice_id')));
					$existing_invoices->load();
					foreach ($existing_invoices as $existing_invoice){
						if(!$found_user){
							if($existing_invoice->get('siv_usr_user_id')){
								$order_user = new User($existing_invoice->get('siv_usr_user_id'), TRUE);
								if($order_user->key){
									$found_user = TRUE; 
								}
							}
						}
					}
				}
		
				
				if(!$found_order){
					$order_item = new OrderItem(NULL);
					$order_item->set('odi_ord_order_id', $order->key);
					$order_item->set('odi_pro_product_id', 5); //THIS IS THE PRODUCT ID FOR SUBSCRIPTION PAYMENTS
					$order_item->set('odi_usr_user_id', $order_user ? $order_user->key : NULL);
					$order_item->set('odi_price', $charge->amount/100);
					$order_item->set('odi_stripe_foreign_invoice_id', $charge->invoice);

					// Look up subscription ID from the invoice
					if ($charge->invoice) {
						$sync_invoices = new MultiStripeInvoice(array('stripe_foreign_invoice_id' => $charge->invoice));
						if ($sync_invoices->count_all()) {
							$sync_invoices->load();
							$sync_invoice = $sync_invoices->get(0);
							if ($sync_invoice->get('siv_stripe_subscription_id')) {
								$order_item->set('odi_is_subscription', true);
								$order_item->set('odi_stripe_subscription_id', $sync_invoice->get('siv_stripe_subscription_id'));
							}
						}
					}
					$order_item->set('odi_status', OrderItem::STATUS_PAID);
					//SET THE CREATE TIME TO THE ONE IN STRIPE
					$created_time = date("Y-m-d H:i:s", $charge->created);
					$order_item->set('odi_status_change_time', $created_time);
					$order_item->save();			
				}
				
				if(!$order->get('ord_total_cost')){
					$order->set('ord_total_cost', $charge->amount/100);
				}
				if($verbose){
					echo 'Amount: '.$order->get('ord_total_cost').'<br>';
				} 
				
				if(!$order->get('ord_refund_amount')){
					$order->set('ord_refund_amount', $stripe_helper->amount_gone_back($charge)/100);
				}
				if($verbose){
					echo 'Refund: '.$order->get('ord_refund_amount').'<br>';		
				}
				
				if(!$order->get('ord_stripe_charge_id')){
					$order->set('ord_stripe_charge_id', $charge->id);			
				}
				if($verbose){
					echo 'Charge: '.htmlspecialchars((string)$order->get('ord_stripe_charge_id'), ENT_QUOTES, 'UTF-8').'<br>';	
				}
				
				if(!$order->get('ord_stripe_payment_intent_id')){
					$order->set('ord_stripe_payment_intent_id', $charge->payment_intent);					
				}
				if($verbose){
					echo 'PI: '.htmlspecialchars((string)$order->get('ord_stripe_payment_intent_id'), ENT_QUOTES, 'UTF-8').'<br>';
				}
				
				if(!$order->get('ord_stripe_invoice_id')){
					$order->set('ord_stripe_invoice_id', $charge->invoice);					
				}
				if($verbose){
					echo 'Invoice: '.htmlspecialchars((string)$order->get('ord_stripe_invoice_id'), ENT_QUOTES, 'UTF-8').'<br>';
				}
				
				if(!$order->get('ord_usr_user_id') && $order_user){
					$order->set('ord_usr_user_id', $order_user->key);			
				}	
				if($verbose){				
					echo 'User: '.htmlspecialchars($order_user ? $order_user->display_name() : '(none)', ENT_QUOTES, 'UTF-8').'<br>';
				}

				
				if($order_user && $order_user->key){
					//HANDLE Address
					$address_id = $order_user->get_default_address();
					if($address_id){
						$address = new Address($address_id, TRUE);

						if(!$address->get('usa_zip_code_id')){
							$address->set('usa_zip_code_id', $charge->billing_details->address->postal_code);
							$address->save();
						}
						
						if(!$address->get('usa_city')){
							$address->set('usa_city', $charge->billing_details->address->city);
							$address->save();
						}	
						if($verbose){						
							echo 'Default address: '.htmlspecialchars((string)$address->get_address_string(), ENT_QUOTES, 'UTF-8').'<br>';		
						}							
					}
					else{
						$address = new Address(NULL);
						$address->set('usa_is_bad', FALSE);
						$address->set('usa_address1', $charge->billing_details->address->line1);
						$address->set('usa_city', $charge->billing_details->address->city);
						$address->set('usa_state', $charge->billing_details->address->state);
						$address->set('usa_zip_code_id', $charge->billing_details->address->postal_code);
						//print_r( $charge->billing_details->address->country).'<br>';
						$address->set('usa_cco_country_code_id', Address::GetCountryCodeFromCountryAbbr($charge->billing_details->address->country));
						$address->set('usa_usr_user_id', $order_user->key);
						$address->set('usa_is_default', TRUE);
						$address->set('usa_privacy', 2);
						if($verbose){
							echo '<pre>'.htmlspecialchars(print_r($address, true), ENT_QUOTES, 'UTF-8').'</pre>';
						}
						$address->save();
						//$address->update_coordinates();
								
					}
				}
				else{
					$user_name = LibraryFunctions::doSplitName($charge->billing_details->name);
					if($charge['metadata']['customer_email']){
						echo '<b>NEW USER: '.htmlspecialchars((string)$charge['metadata']['customer_email'], ENT_QUOTES, 'UTF-8').'</b><br>';
						$data = array(
							'usr_first_name' => $user_name['first'],
							'usr_last_name' => $user_name['last'],
							'usr_email' => $charge['metadata']['customer_email'],
							'password' => NULL,
							'send_emails' => false
						);
						$order_user = User::CreateNew($data);	
						//echo '<b>'.$print_r($order_user).'</b><br>'; 					
					}
					else if($charge->billing_details->email){
						echo '<b>NEW USER: '.htmlspecialchars((string)$charge->billing_details->email, ENT_QUOTES, 'UTF-8').'</b><br>';
						$data = array(
							'usr_first_name' => $user_name['first'],
							'usr_last_name' => $user_name['last'],
							'usr_email' => $charge->billing_details->email,
							'password' => NULL,
							'send_emails' => false
						);
						$order_user = User::CreateNew($data);	
						//echo '<b>'.$print_r($order_user).'</b><br>'; 					
					}
					else{
						echo '<b>UNKNOWN USER, NO EMAIL</b><br>';
					}

				}
						

				if(!empty($_REQUEST['html-format'])){
					$page->disprow($rowvalues);
					if($verbose){
						echo '<br><br>';
					}
				}
				$offset = $charge->id;
				$order->save();
			}
			else{
				echo 'Skipping unpaid charge: '.$charge->id.'<br><br>';
			}
			
			$num_processed++;
		}
		

		if($charges->has_more){
			$created = array();
			$created['gte'] = $startdate;
			$created['lte'] = $enddate;
			$charges = $stripe_helper->get_charges(['limit' => $numperpage, 'starting_after' => $offset, 'created' => $created]);
		}
		else{
			break;
		}	
	}
	
	if(!empty($_REQUEST['html-format'])){
		if($verbose){
			$page->endtable();	
		}
		else{
			echo '<p>Charges updated.  <a href="/plugins/store/admin/admin_orders">Return to orders</a></p>';
			$page->end_box();
		}

		$page->admin_footer();
	}
	else{
		echo "Stripe charges synchronized.\n";
		
	}
	
	$event_log->set('evl_was_success', 1);
	$event_log->set('evl_note', 'Charges processed: '.$num_processed);
	SystemBase::server_initiated_write(function () use ($event_log) { $event_log->save(); });
?>
