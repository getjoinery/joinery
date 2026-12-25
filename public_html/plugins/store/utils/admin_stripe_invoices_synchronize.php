<?php
	error_reporting(E_ERROR | E_PARSE);
	if (!class_exists('PathHelper')) {
		require_once(dirname(__DIR__, 3) . '/includes/PathHelper.php');
	}
	require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
	require_once(PathHelper::getIncludePath('includes/AdminPage.php'));
	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
	require_once(PathHelper::getIncludePath('plugins/store/includes/StripeHelper.php'));

	require_once(PathHelper::getIncludePath('plugins/store/data/stripe_invoices_class.php'));
	require_once(PathHelper::getIncludePath('plugins/store/data/orders_class.php'));
	require_once(PathHelper::getIncludePath('data/users_class.php'));
	require_once(PathHelper::getIncludePath('data/event_logs_class.php'));
	
	$session = SessionControl::get_instance();
	// Every row this writes (orders, addresses, people, invoices) is personal.
	$session->check_permission('personal:write');
	// A button on the Orders page (POST), never a link: a link is a GET any
	// other site can make the browser follow.
	if (PHP_SAPI !== 'cli' && !LibraryFunctions::isFormSubmission()) {
		throw new SystemDisplayableError('Run this with the Sync Invoices button on the Orders page.');
	}

	$event_log = new EventLog(NULL);
	$event_log->set('evl_event', 'stripe_invoice_synchronize');
	$event_log->set('evl_usr_user_id', User::USER_SYSTEM);
	// The run's own log row is the site's record, not the person's edit.
	SystemBase::server_initiated_write(function () use ($event_log) { $event_log->save(); });
	$event_log->load();
	
	$settings = Globalvars::get_instance();

	$stripe_helper = new StripeHelper();
	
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
		$stripe_invoices = $stripe_helper->get_invoices(['limit' => $numperpage, 'starting_after' => $offset, 'created' => $created, 'status' => 'paid']);
	}
	else{
		$stripe_invoices = $stripe_helper->get_invoices(['limit' => $numperpage, 'created' => $created, 'status' => 'paid']);
	}


	
	$page = NULL;   // an AdminPage only for the html-format view
	if(!empty($_REQUEST['html-format'])){
		$session = SessionControl::get_instance();
		$page = new AdminPage();
		$page->admin_header(
		array(
			'menu-id'=> 'stripe-payments',
			'page_title' => 'Stripe invoices',
			'readable_title' => 'Stripe invoices',
		'breadcrumbs' => array(
			'Orders'=>'/plugins/store/admin/admin_orders',
			'Stripe Invoices' => '',
		),
			'session' => $session,
		)
		);	
				
		

	
		$formwriter = $page->getFormWriter('form1', ['action' => '/utils/admin_stripe_invoices_synchronize']);
		$formwriter->begin_form();
		$formwriter->hiddeninput('html-format', '', ['value' => 1]);
		$formwriter->dateinput("startdate", "Start Date", ['value' => $display_startdate]);
		$formwriter->dateinput("enddate", "End Date", ['value' => $display_enddate]);
		$formwriter->hiddeninput('source', 'form');
		$formwriter->submitbutton('btn_submit', 'Submit');
		$formwriter->end_form();

		if($verbose){
			$headers = array('ID', 'Customer', 'Amount', 'Subscription', 'Time', 'Description', 'Sync');
			//$altlinks = array('Print format' => '/admin/admin_stripe_orders?print-format=true&startdate='.$display_startdate.'&enddate='.$display_enddate);
			$altlinks = array();
			$box_vars =	array(
				'altlinks' => $altlinks,
				'title' => "Stripe invoices"
			);
			$page->tableheader($headers, $box_vars);
		}
		else{
			$pageoptions['title'] = 'Stripe invoices synchronize';
			$page->begin_box($pageoptions);
		}
	}

	$num_processed = 0;
	$pagenum = 1;
	$stripe_invoicenum = 0;
	//SAFEGUARD, ONLY RUN 50 PAGES
	while($pagenum <= 50){
		echo '<b>Page '.$pagenum.', Count: '.count($stripe_invoices['data']).'</b><br>';
		$pagenum++;
			
		foreach($stripe_invoices as $stripe_invoice) {
			$stripe_invoicenum++;
			$rowvalues = array();
			if($verbose){
				array_push($rowvalues, '('.$stripe_invoicenum . ') '.$stripe_invoice->id);
				array_push($rowvalues, $stripe_invoice->customer_email);	
				array_push($rowvalues, $stripe_invoice->amount_paid/100);
				array_push($rowvalues, $stripe_invoice->subscription);
				array_push($rowvalues, gmdate("c", $stripe_invoice->created));  //or "Y-m-d"
				array_push($rowvalues, $stripe_invoice->description);
			}
			else{
				echo "Processing invoice ". $stripe_invoicenum."...<br>\n";
			}

			
			$existing_invoice = new MultiStripeInvoice(array('stripe_foreign_invoice_id' => $stripe_invoice->id));
			if(!$existing_invoice->count_all()){
					
				$invoice = new StripeInvoice(NULL);
				$invoice->set('siv_stripe_foreign_invoice_id', $stripe_invoice->id);
				$invoice->set('siv_amount_paid', $stripe_invoice->amount_paid/100);
				$invoice->set('siv_stripe_subscription_id', $stripe_invoice->subscription);
				$invoice->set('siv_timestamp', gmdate("c", $stripe_invoice->created));
				$invoice->set('siv_description', $stripe_invoice->description);
				$invoice->set('siv_stripe_charge_id', $stripe_invoice->charge);
				$invoice->set('siv_stripe_payment_intent_id', $stripe_invoice->payment_intent);

				// Flag refunded invoices in the description
				if ($stripe_invoice->status === 'void' || $stripe_invoice->status === 'uncollectible') {
					$invoice->set('siv_description', ($stripe_invoice->description ?: '') . ' [' . strtoupper($stripe_invoice->status) . ']');
				} else if ($stripe_invoice->amount_paid == 0 && $stripe_invoice->total > 0) {
					$invoice->set('siv_description', ($stripe_invoice->description ?: '') . ' [REFUNDED]');
				}

				//FIND THE USER.  TRY SUBSCRIPTION ID FIRST, THEN TRY EMAIL
				$found=0;
				if($stripe_invoice->subscription){
					$order_items = new MultiOrderItem(array('stripe_subscription_id' => $stripe_invoice->subscription));
					$order_items->load();
					$count = $order_items->count_all();
					if($count){
						$order_item = $order_items->get(0);
						$found=1;
						$invoice->set('siv_usr_user_id', $order_item->get('odi_usr_user_id'));
					}
					
				}
				
				if($found == 0){
					$user = User::GetByEmail($stripe_invoice->customer_email);
					if($user){
						$found = 1;
						$invoice->set('siv_usr_user_id', $user->key);
					}
				}
				
				if($found == 0){
					//COULD NOT FIND THE USER FOR THE INVOICE.  JUST STORE IT WITHOUT A USER
				}
				
				$invoice->prepare();
				$invoice->save();
				if($verbose){
					array_push($rowvalues, 'saved');
				}
			}
			else{
				if($verbose){
					array_push($rowvalues, 'skipped');
				}
			}
			if($verbose && $page){
				$page->disprow($rowvalues);
			}
			elseif($verbose){
				print_r($rowvalues);
			}
			$offset = $stripe_invoice->id;
			$num_processed++;
		}
		
		if($stripe_invoices->has_more){
			$created = array();
			$created['gte'] = $startdate;
			$created['lte'] = $enddate;
			$stripe_invoices = $stripe_helper->get_invoices(['limit' => $numperpage, 'starting_after' => $offset, 'created' => $created]);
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
			echo "<p>Invoices updated.  <a href=\"/plugins/store/admin/admin_orders\">Return to orders</a></p>\n";
			$page->end_box();
		}

		$page->admin_footer();
	}
	else{
		echo "Invoices updated.\n";
	}
	
	$event_log->set('evl_was_success', 1);
	$event_log->set('evl_note', 'Invoices processed: '.$num_processed);
	SystemBase::server_initiated_write(function () use ($event_log) { $event_log->save(); });
?>
