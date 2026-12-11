<?php
function post_logic(array $input): LogicResult {

	$session = SessionControl::get_instance();
	$page_vars = [];
	$page_vars['session'] = $session;


	$settings = Globalvars::get_instance();
	$page_vars['settings'] = $settings;
	if(!$settings->get_setting('blog_active')){
		//TURNED OFF
		return LogicResult::error('This feature is turned off');
	}

	$post = null;
	if (!empty($input['slug'])) {
		$post = Post::get_by_link($input['slug']);
	}
	if (!$post || !$post->key) {
		require_once(LibraryFunctions::display_404_page());
	}
	$page_vars['post'] = $post;

	// A published post, or one this person may read anyway (unpublished or deleted).
	if (!PublicRows::mayView($post, $session)) {
		require_once(LibraryFunctions::display_404_page());
	}
	
	//GET AUTHOR
	$author = new User($post->get('pst_usr_user_id'), TRUE);
	$page_vars['author'] = $author;
	$tags = Group::get_groups_for_member($post->key, 'post_tag', false, 'names');
	$page_vars['tags'] = $tags;
		

	if (!empty($_POST)) {

		$new_comment = Comment::add_comment($post->key, $session, $_POST);

		//IF AUTHOR IS COMMENTER
		if($author->key == $new_comment->get('cmt_usr_user_id')){
			$new_comment->set('cmt_is_approved', TRUE);
			$new_comment->save();
		}

		// Dispatch the comment.posted signal (Notify alerts subscribed admins).
		SignalBus::dispatch('comment.posted', array(
			'comment_id'      => $new_comment->key,
			'post_id'         => $post->key,
			'post_title'      => $post->get('pst_title'),
			'post_url'        => $post->get_url(),
			'comment_excerpt' => mb_substr(strip_tags((string)$new_comment->get('cmt_body')), 0, 180),
			'author_name'     => $new_comment->get('cmt_author_name'),
			'source_user_id'  => $new_comment->get('cmt_usr_user_id'),
		));

		// Back to the post as it was asked for, when that is a path on this
		// site: an address is served at more than one spelling.
		$back = (string)($_SERVER['REQUEST_URI'] ?? '');
		return LogicResult::redirect(SessionControl::is_local_path($back) ? $back : $post->get_url());
	}
	
	// Load top-level comments
	$comments = new MultiComment(
		array('post_id'=>$post->key, 'approved'=>true, 'deleted'=>false, 'has_parent_id'=>false),
		array('comment_id'=>'DESC'),
		NULL,
		NULL);
	$comments->load();
	$page_vars['comments'] = $comments;
	$numcomments = $comments->count_all();

	// Load replies (comments with a parent) and group by parent ID
	$replies_by_parent = array();
	$all_replies = new MultiComment(
		array('post_id'=>$post->key, 'approved'=>true, 'deleted'=>false, 'has_parent_id'=>true),
		array('comment_id'=>'ASC'),
		NULL,
		NULL);
	if ($all_replies->count_all()) {
		$all_replies->load();
		foreach ($all_replies as $reply) {
			$parent_id = $reply->get('cmt_comment_id_parent');
			if (!isset($replies_by_parent[$parent_id])) {
				$replies_by_parent[$parent_id] = array();
			}
			$replies_by_parent[$parent_id][] = $reply;
		}
		$numcomments += $all_replies->count_all();
	}
	$page_vars['replies_by_parent'] = $replies_by_parent;
	$page_vars['numcomments'] = $numcomments;	
	
	
	return LogicResult::render($page_vars);
}
?>