<?php
/** @joinery-admin class=personal */
	require_once(PathHelper::getIncludePath('includes/RecipientGroupProviderRegistry.php'));

	require_once(PathHelper::getIncludePath('includes/AdminPage.php'));
	require_once(PathHelper::getIncludePath('plugins/email_lists/admin/logic/admin_email_logic.php'));

	$page_vars = process_logic(admin_email_logic(array_merge($_GET, $_POST)));
	extract($page_vars);

	$page = new AdminPage();
	$page->admin_header(
	array(
		'menu-id'=> 'emails-list',
		'breadcrumbs' => array(
			'Emails'=>'/plugins/email_lists/admin/admin_emails',
			$email->get('eml_subject') => '',
		),
		'session' => $session,
	)
	);

	if($email->get('eml_status') != Email::EMAIL_SENT && $email->get('eml_status') != Email::EMAIL_QUEUED){

		$pageoptions['title'] = 'Email: '.$email->get('eml_subject');
		$altlinks = array(
		'Edit'=>'/plugins/email_lists/admin/admin_email_edit?eml_email_id='.$email->key,
		'Send test'=> array('post' => '/plugins/email_lists/admin/admin_emails_send', 'requires' => 'page:/plugins/email_lists/admin/admin_emails_send', 'hidden' => array('send_test' => 1, 'eml_email_id' => $email->key)));

		if($email->get('eml_status') >= 3){
			$altlinks['Add to Send Queue'] = array('post' => '/plugins/email_lists/admin/admin_emails_queue', 'hidden' => array('eml_email_id' => $email->key),
				'confirm' => 'Queue this email to every recipient?');
		}

		if(!$email->get('eml_delete_time') && $email->can_delete($session)) {
			$altlinks['Soft Delete'] = array('post' => '/plugins/email_lists/admin/admin_email', 'hidden' => array('action' => 'delete', 'eml_email_id' => $email->key));
		}
		$pageoptions['altlinks'] = $altlinks;
		$page->begin_box($pageoptions);
		echo CampaignRules::banner();
		echo '<b>'.$email->get_status_text().'</b><br /><br />';
		echo '<iframe src="/plugins/email_lists/admin/admin_email_preview?eml_email_id='.$email->key.'" width="100%" height="300" style="border:1px solid gray;"></iframe>';
		$page->end_box();

		$headers = array("Recipients", "Count", "Action");

		if($email->get('eml_mlt_mailing_list_id')){
			//IF IT IS A MAILING LIST EMAIL.  DO NOT ALLOW CHANGING OF RECIPIENTS (BECAUSE OF UNSUBSCRIBE)
			$mailing_list = new MailingList($email->get('eml_mlt_mailing_list_id'), TRUE);

			$altlinks = array();
			 $box_vars =	array(
				'altlinks' => $altlinks,
				'title' => 'Recipients for "'. $email->get('eml_description'). '"'
			);
			$page->tableheader($headers, $box_vars);

			$rowvalues=array();
			array_push($rowvalues, $mailing_list->get('mlt_name'));
			array_push($rowvalues, $mailing_list->count_subscribed_users(). ' users');
			array_push($rowvalues, '');
			$page->disprow($rowvalues);

			$page->endtable();

		}
		else{
			$altlinks = array('Add Groups'=>'/plugins/email_lists/admin/admin_email_recipients_modify?eml_email_id='.$email->key,
			'Exclude Groups'=>'/plugins/email_lists/admin/admin_email_recipients_modify?op=remove&eml_email_id='.$email->key);
			 $box_vars =	array(
				'altlinks' => $altlinks,
				'title' => 'Recipients for "'. $email->get('eml_description'). '"'
			);
			$page->tableheader($headers, $box_vars);
			$recipient_groups = $email->get_recipient_groups();
			$total = 0;
			$total_unsubscribed = 0;
			$total_duplicates = 0;
			$recipient_list = array();
			foreach($recipient_groups as $recipient_group){

				$group_total = 0;
				$group_unsubscribed = 0;
				$rowvalues=array();

				$add_user_list = array();
				$label = '(none)';
				$provider = RecipientGroupProviderRegistry::get($recipient_group->get('erg_provider'));
				if($provider){
					$ref_id = (int)$recipient_group->get('erg_reference_id');
					$add_user_list = $provider->resolve($ref_id);
					$label = $provider->reference_label($ref_id);
				}

				$num_total = 0;
				foreach($add_user_list as $user_id){
					$user= new User($user_id, TRUE);
					if(!Email::may_receive($user)){
						continue;
					}
					if(!$user->is_unsubscribed_to_contact_type($email->get('eml_ctt_contact_type_id'))){
						$group_total++;
						$recipient_list[] = $user->key;
					}
					else{
						$group_unsubscribed++;
					}
					$num_total++;
				}

				if($recipient_group->get('erg_operation') == 'add'){
					array_push($rowvalues, 'Add: '. $label);
					//array_push($rowvalues, 'Users subscribed: '.$group_total . ', unsubscribed: '.$group_unsubscribed);
					array_push($rowvalues, 'Users: '.$num_total);
				}
				else{
					array_push($rowvalues, 'Excluded: '. $label);
					array_push($rowvalues, 'Users to exclude: '. $num_total);
				}

				$delform = Markup::of(AdminPage::action_button('Delete', '/plugins/email_lists/admin/admin_email', [
					'hidden'  => ['action' => 'remove', 'erg_email_recipient_group_id' => $recipient_group->key, 'eml_email_id' => $email->key],
					'model'   => $email,
					'verb'    => 'write',
					'confirm' => 'Remove this recipient group?',
				]));
				array_push($rowvalues, $delform);

				$page->disprow($rowvalues);

			}
			$page->endtable();
		}

	}
	else{
		if($email->get('eml_status') == Email::EMAIL_QUEUED){
			$pageoptions['altlinks'] = array(
				'Remove From Queue'=>array('post' => '/plugins/email_lists/admin/admin_email', 'hidden' => array('action' => 'unqueue', 'eml_email_id' => $email->key)));
		}

		$pageoptions['title'] = 'Email: '.$email->get('eml_subject');
		$page->begin_box($pageoptions);
		if ($email->get('eml_status') == Email::EMAIL_QUEUED && $email->get('eml_held_reason')) {
			echo '<div class="alert alert-warning">' . htmlspecialchars((string)$email->get('eml_held_reason'))
				. ' <a href="' . HostedPlanNotice::OWN_EMAIL_PROVIDER_URL . '">' . HostedPlanNotice::OWN_EMAIL_PROVIDER_LABEL . '</a></div>';
		}
		$time= '';
		if($email->get('eml_delete_time')){
			echo 'Status: Deleted at '.$email->get_local('eml_delete_time').'<br />';
		}
		if($email->get('eml_status') == 10){
			$time = 'Sent: '. LibraryFunctions::convert_time($email->get('eml_sent_time'), "UTC", $session->get_timezone());
		}
		else if($email->get('eml_status') == 5){
			$time = 'Scheduled: '. LibraryFunctions::convert_time($email->get('eml_scheduled_time'), "UTC", $session->get_timezone());
		}
		echo '<b>'.$time.'</b><br /><br />';
		echo '<iframe src="/plugins/email_lists/admin/admin_email_preview?eml_email_id='.$email->key.'" width="100%" height="300" style="border:1px solid gray;"></iframe>';
		$page->end_box();

		$headers = array("Recipient", "Recipient Email", "Status");

		$altlinks = array();

		$pager = new Pager(array('numrecords'=>$numrecords, 'numperpage'=> $numperpage));
		$table_options = array(
			//'sortoptions'=>array("User ID"=>"user_id", "Last Name"=>"last_name", "First Name"=>"first_name"),
			'altlinks' => $altlinks,
			'title' => 'Email recipients',
			//'search_on' => TRUE
		);
		$page->tableheader($headers, $table_options, $pager);

		foreach($recipients as $recipient){
			$recipient_user = new User($recipient->get('erc_usr_user_id'), TRUE);

			$rowvalues=array();
			array_push($rowvalues, Markup::format('<a href="/admin/admin_user?usr_user_id=%s">%s</a>', (string)$recipient_user->key, (string)$recipient->get('erc_name')));
			array_push($rowvalues, $recipient->get('erc_email'));
			$status = 'Queued';
			if($recipient->get('erc_status') == EmailRecipient::EMAIL_SENT){
				$status = 'Sent';
			}
			else if($recipient->get('erc_status') == EmailRecipient::SEND_FAILURE){
				$status = 'Send Failed';
			}
			array_push($rowvalues, $status);
			$page->disprow($rowvalues);
		}

		$page->endtable($pager);

	}

	$page->admin_footer();

?>
