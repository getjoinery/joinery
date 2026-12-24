<?php
/**
 * The blog listing ({blog area}), a tag's listing ({blog area}/tag/{tag},
 * input 'tag') and the feed's posts.
 *
 * @version 2.1.0 - a tag's listing follows the blog's listing rule, and is not found when it has no post
 * @version 2.0.0 - in the Joinery Blog plugin; the tag comes from the route
 */

	function blog_logic(array $input): LogicResult {
		$page_vars = array();
		
		
		$settings = Globalvars::get_instance();
		$page_vars['settings'] = $settings;
		if(!$settings->get_setting('blog_active')){
			//TURNED OFF
			return LogicResult::error('This feature is turned off');			
		}

		$session = SessionControl::get_instance();
		$page_vars['session'] = $session;
		$session->set_return();
		
		
		$numperpage = 10;
		$page_offset = LibraryFunctions::fetch_variable_local($input, 'offset', 0, 'notrequired', '', 'safemode', 'int');
		$page_sort = LibraryFunctions::fetch_variable_local($input, 'sort', 'post_id', 0, 'notrequired', 'safemode', 'int');	
		$page_direction = LibraryFunctions::fetch_variable_local($input, 'sdirection', 'DESC', 'notrequired', '', 'safemode', 'string');
		

		
		// Published, listed, and within the visitor's tier where the site
		// hides the rest from listings: the post's own listing rule. A tag
		// listing ({blog area}/tag/{tag}) gets the tag from its route.
		$tag = isset($input['tag']) ? (string)$input['tag'] : '';
		$search_criteria = Post::public_list_options();
		if ($tag !== '') {
			$search_criteria['tag'] = $tag;
		}

		$posts = new MultiPost(
			$search_criteria,
			array($page_sort=>$page_direction),
			$numperpage,
			$page_offset);
		$numrecords = $posts->count_all();
		if ($tag !== '' && !$numrecords) {
			return LogicResult::not_found('No blog posts found for this tag.');
		}
		$posts->load();
		$page_vars['posts'] = $posts;
		$page_vars['title'] = $tag !== '' ? 'Blog Posts with tag '.$tag : 'Blog';
		
		$search_criteria = array('pinned'=>TRUE) + Post::public_list_options();
		$pinned_posts = new MultiPost(
			$search_criteria,
			array($page_sort=>$page_direction),
			$numperpage,
			$page_offset,
			'AND');	
		$page_vars['num_pinned_posts'] = $pinned_posts->count_all();	
		$pinned_posts->load();	
		$page_vars['pinned_posts'] = $pinned_posts;		
		
		
		$page_vars['tags'] = Post::tagsWithPosts(Group::get_groups_in_category('post_tag', false, 'names'));

		$page_vars['pager'] = new Pager(array('numrecords'=>$numrecords, 'numperpage'=> $numperpage));
		
		return LogicResult::render($page_vars);
	}
	
?>