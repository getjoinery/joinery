<?php
	require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));
	require_once(PathHelper::getThemeFilePath('blog_logic.php', 'logic', 'system', null, 'joinery_blog', false));

	$page_vars = process_logic(blog_logic(array_merge($_GET, $_POST, $params ?? [])));
	$pager = $page_vars['pager'];
	$tag = (string)($params['tag'] ?? '');

	$page = new PublicPage();
	$hoptions = array(
		'is_valid_page' => $is_valid_page ?? true,
		'title' => $tag !== '' ? $page_vars['title'] : 'Jeremy Tunnell Blog',
		'description' => 'Jeremy Tunnell blog.',
	);
	$page->public_header($hoptions);
?>

	<h3 class="section-title"><?php echo $tag !== '' ? htmlspecialchars($page_vars['title']) : 'Latest Stories'; ?></h3>
	<div class="section-divider"></div>

	<ul class="post-list">

		<?php foreach ($page_vars['posts'] as $post) {
			$author = new User($post->get('pst_usr_user_id'), TRUE);
			$first_letter = mb_substr($post->get('pst_title'), 0, 1);
		?>

		<li class="post-entry">
			<div class="post-dropcap"><?php echo htmlspecialchars($first_letter); ?></div>
			<div class="post-entry-inner">
				<h2 class="post-title">
					<a href="<?php echo $post->get_url(); ?>"><?php echo htmlspecialchars($post->get('pst_title')); ?></a>
				</h2>
				<div class="post-meta">
					<span>By</span>
					<?php $about_page = class_exists('Page') ? Page::get_by_link('about') : null; $about_url = $about_page ? $about_page->get_url() : null; ?><?php if ($about_url) { ?><a href="<?php echo htmlspecialchars($about_url); ?>"><?php echo htmlspecialchars($author->display_name()); ?></a><?php } else { ?><?php echo htmlspecialchars($author->display_name()); ?><?php } ?>
					<span class="sep">/</span>
					<span>on <?php echo LibraryFunctions::convert_time($post->get('pst_published_time'), 'UTC', 'America/New_York'); ?></span>
				</div>
				<p class="post-excerpt"><?php
					if($post->get('pst_short_description')){
						echo htmlspecialchars($post->get('pst_short_description'));
					} else {
						echo htmlspecialchars($post->bodyExcerpt(300));
					}
				?></p>
				<a href="<?php echo $post->get_url(); ?>" class="btn-read-on">Read on</a>
			</div>
		</li>

		<li class="post-entry-divider"></li>

		<?php } ?>

	</ul>

	<!-- Pagination -->
	<nav class="pagination">
		<?php
		if($pager->is_valid_page('+1')){
			echo '<a href="' . htmlspecialchars($pager->get_url('+1', '')) . '">Next Page &rarr;</a>';
		}
		?>
	</nav>

<?php
	$page->public_footer(array('track'=>TRUE));
?>
