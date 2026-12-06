<?php

function index_logic(array $input): LogicResult {
    require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
    require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
    require_once(PathHelper::getIncludePath('plugins/event_manager/data/events_class.php'));

    $page_vars = array();

    // Recent blog posts for the homepage (4), while the blog plugin is on.
    $page_vars['recent_posts'] = array();
    if (class_exists('MultiPost')) {
        $recent_posts = new MultiPost(
            array('published' => TRUE, 'deleted' => false),
            array('pst_published_time' => 'DESC'),
            4, 0
        );
        $recent_posts->load();
        $page_vars['recent_posts'] = $recent_posts;
    }

    // Get upcoming events with recurring series expanded into individual dates
    $page_vars['upcoming_events'] = MultiEvent::getWithRepeatingEvents(
        ['deleted' => false, 'upcoming' => true, 'visibility' => 1],
        null, 6
    );

    return LogicResult::render($page_vars);
}
?>
