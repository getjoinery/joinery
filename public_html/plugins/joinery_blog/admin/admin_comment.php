<?php
/** @joinery-admin class=personal */




	$session = SessionControl::get_instance();

	$comment = new Comment($_REQUEST['cmt_comment_id'] ?? null, TRUE);
	$comment->assert_found();

	// Actions are buttons (POST): a link is a GET any other site can make the browser follow.
	$action = LibraryFunctions::isFormSubmission() ? (string)($_REQUEST['action'] ?? '') : '';
	if($action == 'approve'){
		$comment->set('cmt_is_approved', true);
		$comment->assert_can_write($session);
		$comment->save();

		header("Location: /plugins/joinery_blog/admin/admin_comments");
		exit();
	}
	else if($action == 'unapprove'){

		$comment->set('cmt_is_approved', false);
		$comment->assert_can_write($session);
		$comment->save();

		header("Location: /plugins/joinery_blog/admin/admin_comments");
		exit();
	}
	else if($action == 'delete'){
		$comment->assert_can_write($session);
		$comment->soft_delete();

		header("Location: /plugins/joinery_blog/admin/admin_comments");
		exit();
	}
	else if($action == 'undelete'){
		$comment->assert_can_write($session);
		$comment->undelete();

		header("Location: /plugins/joinery_blog/admin/admin_comments");
		exit();
	}

	// Only load post if we're displaying the page (not processing an action)
	// Check if post_id exists before trying to load
	$post_id = $comment->get('cmt_pst_post_id');
	if ($post_id) {
		$post = new Post($post_id, TRUE);
	} else {
		$post = null;
	}

	$session->set_return();

	$page = new AdminPage();
	$page->admin_header(
	array(
		'menu-id'=> 'comments',
		'page_title' => 'Comment',
		'readable_title' => 'Comment',
		'breadcrumbs' => array(
			'Posts'=>'/plugins/joinery_blog/admin/admin_posts',
			$post->get('pst_title') => '/plugins/joinery_blog/admin/admin_post?pst_post_id='.$post->key,
			'Comment'=>'',
		),
		'session' => $session,
	)
	);

	$options['title'] = mb_substr($comment->get('cmt_body'), 0, 40). '...';
	$options['altlinks'] = array();
	if(!$comment->get('cmt_delete_time')) {
		$options['altlinks'] += array('Edit Comment' => '/plugins/joinery_blog/admin/admin_comment_edit?cmt_comment_id='.$comment->key);
	}

	if(!$comment->get('cmt_delete_time') && $comment->can_delete($session)) {
		$options['altlinks']['Soft Delete'] = array('post' => '/plugins/joinery_blog/admin/admin_comment', 'hidden' => array('action' => 'delete', 'cmt_comment_id' => $comment->key));
	}

	$page->begin_box($options);

	echo '<p>By: '.htmlspecialchars($comment->get('cmt_author_name')).' at '.$comment->get_local('cmt_create_time').'<br>';
	echo 'On: <a href="'.$post->get_url().'">'.$post->get('pst_title').'</a><br>';
	if($comment->get('cmt_delete_time')){
		echo 'Status: Deleted at '.$comment->get_local('cmt_delete_time').'<br />';
	}
	else if($comment->get('cmt_is_approved')){
		echo 'Status: Approved';
	}
	else{
		echo 'Status: Unapproved';
	}
	echo '<br><br>';
	?><p><?php echo nl2br(htmlspecialchars($comment->get('cmt_body'))); ?></p>

<?php
	$page->end_box();

	$page->admin_footer();
?>
