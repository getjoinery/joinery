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
		return LogicResult::not_found();
	}
	$page_vars['post'] = $post;

	// A published post, or one this person may read anyway (unpublished or deleted).
	if (!PublicRows::mayView($post, $session)) {
		return LogicResult::not_found();
	}
	
	//GET AUTHOR
	$author = new User($post->get('pst_usr_user_id'), TRUE);
	$page_vars['author'] = $author;
	$tags = Post::tagsWithPosts(Group::get_groups_for_member($post->key, 'post_tag', false, 'names'));
	$page_vars['tags'] = $tags;
		

	// A refused comment, by the comment it replies to (0: the post itself): the
	// view shows its message at that form, and the form as it was filled in.
	$page_vars['comment_refused'] = array();
	$new_comment = null;
	if (!empty($_POST)) {
		try {
			$new_comment = Comment::add_comment($post->key, $session, $_POST);
		} catch (CommentRefused $e) {
			$typed = array();
			foreach (array('name', 'cmt') as $field) {
				$typed[$field] = is_string($_POST[$field] ?? null) ? $_POST[$field] : '';
			}
			$parent = $_POST['cmt_comment_id_parent'] ?? 0;
			$page_vars['comment_refused'][is_string($parent) ? (int)$parent : 0] = array(
				'message' => $e->getMessage(),
				'values'  => $typed,
			);
		}
	}
	if ($new_comment) {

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
			'comment_excerpt' => mb_substr((string)$new_comment->get('cmt_body'), 0, 180),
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
	// The comment it replies to may be gone by now, and its form with it: then
	// it comes back in the form for the post itself.
	if ($page_vars['comment_refused']) {
		$with_form = array();
		foreach ($comments as $comment) {
			$with_form[(int)$comment->key] = true;
		}
		if (!isset($with_form[key($page_vars['comment_refused'])])) {
			$page_vars['comment_refused'] = array(0 => reset($page_vars['comment_refused']));
		}
	}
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