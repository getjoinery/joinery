<?php

	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
	require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));
	require_once(PathHelper::getThemeFilePath('event_sessions_course_logic.php', 'logic', 'system', null, 'event_manager', false));

	$page_vars = process_logic(event_sessions_course_logic(array_merge($_GET, $_POST, $params ?? [])));

	if(!empty($page_vars['error_message'])){
		$error_title = $page_vars['error_title'] ?? 'Not Registered';
		PublicPage::OutputGenericPublicPage($error_title, $error_title, $page_vars['error_message']);
		exit();
	}

	$page = new PublicPage();
	$page->public_header([
		'is_valid_page' => $is_valid_page ?? false,
		'title' => 'Sessions',
	]);

	$session_name = 'Session ' . $page_vars['event_session']->get('evs_session_number') . ' — ' . $page_vars['event_session']->get('evs_title');
?>
<div class="jy-ui">
<section class="jy-content-section">
    <div class="jy-container">

        <div class="jy-page-header">
            <div class="jy-page-header-bar">
                <div>
                    <h1><?php echo htmlspecialchars($page_vars['event']->get('evt_name')); ?></h1>
                    <span class="muted"><?php echo $page_vars['event']->get_time_string($page_vars['session']->get_timezone()); ?></span>
                </div>
                <nav class="jy-breadcrumbs" aria-label="breadcrumb">
                    <ol>
                        <li><a href="/">Home</a></li>
                        <li><a href="/profile">My Profile</a></li>
                        <li class="active">Sessions</li>
                    </ol>
                </nav>
            </div>
        </div>

        <div class="jy-esc-layout">

            <!-- Main content -->
            <div class="jy-esc-main">

                <?php
                $calendar_text = '';
                if($page_vars['event']->get('evt_status') != 2 && $page_vars['event']->get('evt_status') != 3){
                    $calendar_links = $page_vars['event']->get_add_to_calendar_links();
                    if($calendar_links){
                        $calendar_text .= 'Add to calendar: <a href="'.$calendar_links['google'].'">Google</a> | ';
                        $calendar_text .= '<a href="'.$calendar_links['yahoo'].'">Yahoo</a> | ';
                        $calendar_text .= '<a href="'.$calendar_links['outlook'].'">Outlook</a> | ';
                        $calendar_text .= '<a href="'.$calendar_links['ics'].'">iCal</a>';
                    }
                }
                if($calendar_text):
                ?>
                <div class="jy-panel text-sm">
                    <?php echo $calendar_text; ?>
                </div>
                <?php endif; ?>

                <?php if($page_vars['event']->get('evt_end_time') > date('Y-m-d H:i:s')): ?>
                <div class="jy-mb-5">
                    <a href="<?php echo htmlspecialchars(PluginHelper::url('event_manager', 'my_events', 'withdraw', array('evr_event_registrant_id' => $page_vars['event_registrant']->key)), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline btn-sm">Withdraw from Course</a>
                </div>
                <?php endif; ?>

                <?php if($page_vars['event']->get('evt_short_description')): ?>
                <div class="jy-panel">
                    <?php echo htmlspecialchars((string)$page_vars['event']->get('evt_short_description'), ENT_QUOTES, 'UTF-8'); ?>
                </div>
                <?php endif; ?>

                <div class="card">
                    <div class="card-header jy-cardhead-primary">
                        <h5 class="jy-tight jy-white"><?php echo htmlspecialchars($session_name); ?></h5>
                    </div>
                    <div class="card-body">
                        <?php if(isset($time_string) && $time_string): ?>
                        <p class="muted text-sm jy-esc-time">&#128197; <?php echo htmlspecialchars($time_string); ?></p>
                        <?php endif; ?>

                        <?php
                        if($page_vars['video']->key && !$page_vars['video']->get('vid_delete_time')){
                            echo $page_vars['video']->get_embed(784, 441);
                        } else if($page_vars['event_session']->get('evs_picture_link')){
                            echo '<img src="' . htmlspecialchars($page_vars['event_session']->get('evs_picture_link')) . '" class="jy-esc-img" alt="">';
                        }
                        ?>

                        <?php if($page_vars['event_session']->get('evs_content')): ?>
                        <div class="jy-mt-4"><?php echo $page_vars['event_session']->get('evs_content'); ?></div>
                        <?php endif; ?>

                        <?php
                        $session_files = $page_vars['event_session']->get_files();
                        $file_list = [];
                        foreach($session_files as $sf){ $file_list[] = $sf; }
                        if(!empty($file_list)):
                        ?>
                        <div class="jy-mt-4">
                            <h6 class="text-sm jy-esc-materials-h">Materials:</h6>
                            <ul class="jy-esc-filelist">
                                <?php foreach($file_list as $sf): ?>
                                <li><a href="<?php echo $sf->get_url(); ?>"><?php echo htmlspecialchars($sf->get_name()); ?></a></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                        <?php endif; ?>

                        <?php
                        $next_session = $page_vars['session_number'] + 1;
                        $exists = 0;
                        foreach($page_vars['event_sessions'] as $check_session){
                            if($check_session->get('evs_session_number') == $next_session){
                                $exists = 1;
                            }
                        }
                        if($exists):
                        ?>
                        <div class="jy-esc-next">
                            <a href="<?php echo htmlspecialchars(PluginHelper::url('event_manager', 'my_events', 'sessions_course', array('session_number' => $next_session, 'event_id' => $page_vars['event']->key)), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-primary">Next Session &rarr;</a>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>

            </div>

            <!-- Sidebar -->
            <div class="jy-esc-sidebar">

                <div class="card">
                    <div class="card-header">
                        <h6 class="jy-tight">All Sessions</h6>
                    </div>
                    <div class="card-body">
                        <?php foreach($page_vars['event_sessions'] as $aevent_session): ?>
                        <div class="jy-mb-2">
                            <a href="<?php echo htmlspecialchars(PluginHelper::url('event_manager', 'my_events', 'sessions_course', array('session_number' => $aevent_session->get('evs_session_number'), 'event_id' => $page_vars['event']->key)), ENT_QUOTES, 'UTF-8'); ?>"
                               class="text-sm jy-esc-navlink<?php echo $aevent_session->get('evs_session_number') == $page_vars['session_number'] ? ' is-active' : ''; ?>">
                                Session <?php echo $aevent_session->get('evs_session_number'); ?> &mdash; <?php echo htmlspecialchars($aevent_session->get('evs_title')); ?>
                            </a>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <?php if($page_vars['event']->get('evt_private_info')): ?>
                <div class="card">
                    <div class="card-header">
                        <h6 class="jy-tight">Registrant Info</h6>
                    </div>
                    <div class="card-body">
                        <?php echo $page_vars['event']->get('evt_private_info'); ?>
                    </div>
                </div>
                <?php endif; ?>

            </div>

        </div>
    </div>
</section>
</div>
<?php
$page->public_footer(['track' => TRUE, 'show_survey' => TRUE]);
?>
