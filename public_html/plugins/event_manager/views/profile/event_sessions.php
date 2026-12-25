<?php

	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
	require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));
	require_once(PathHelper::getThemeFilePath('event_sessions_logic.php', 'logic', 'system', null, 'event_manager', false));

	$page_vars = process_logic(event_sessions_logic(array_merge($_GET, $_POST, $params ?? [])));
	$pager = $page_vars['pager'];

	if(!empty($page_vars['error_message'])){
		PublicPage::OutputGenericPublicPage('Not Registered', 'Not Registered', $page_vars['error_message']);
		exit();
	}

	$page = new PublicPage();
	$page->public_header([
		'is_valid_page' => $is_valid_page ?? false,
		'title' => 'Sessions',
	]);
?>
<div class="jy-ui">
<section class="jy-content-section">
    <div class="jy-container">

        <div class="jy-page-header">
            <div class="jy-page-header-bar">
                <div>
                    <h1><?php echo htmlspecialchars($page_vars['event']->get('evt_name')); ?></h1>
                    <span class="muted"><?php echo $page_vars['event']->get_time_string($page_vars['session']->get_timezone()); ?></span>
                    <?php if($page_vars['location_string']): ?>
                    <span class="muted"><?php echo htmlspecialchars($page_vars['location_string']); ?></span>
                    <?php endif; ?>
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

        <div class="jy-esess-layout">

            <!-- Main content -->
            <div class="jy-esess-main">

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

                <?php if(!$page_vars['event']->get('evt_end_time') || $page_vars['event']->get('evt_end_time') > date('Y-m-d H:i:s')): ?>
                <div class="jy-mb-5">
                    <a href="<?php echo htmlspecialchars(PluginHelper::url('event_manager', 'my_events', 'withdraw', array('evr_event_registrant_id' => $page_vars['event_registrant']->key)), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline btn-sm">Withdraw from Course</a>
                </div>
                <?php endif; ?>

                <?php if($page_vars['event']->get('evt_short_description')): ?>
                <div class="jy-panel">
                    <?php echo htmlspecialchars((string)$page_vars['event']->get('evt_short_description'), ENT_QUOTES, 'UTF-8'); ?>
                </div>
                <?php endif; ?>

                <?php if($page_vars['location_object']): ?>
                <div class="jy-panel">
                    <h5 class="jy-esess-loc-title">Location: <?php echo htmlspecialchars($page_vars['location_object']->get('loc_name')); ?></h5>
                    <?php if($page_vars['location_object']->get('loc_address')): ?>
                    <p class="muted jy-esess-mb2">Address: <?php echo htmlspecialchars($page_vars['location_object']->get('loc_address')); ?></p>
                    <?php endif; ?>
                    <?php if($page_vars['location_object']->get('loc_website')): ?>
                    <p class="jy-esess-mb3"><a href="<?php echo htmlspecialchars($page_vars['location_object']->get('loc_website')); ?>"><?php echo htmlspecialchars($page_vars['location_object']->get('loc_website')); ?></a></p>
                    <?php endif; ?>
                    <?php if($page_vars['location_picture']): ?>
                    <img src="<?php echo htmlspecialchars($page_vars['location_picture']); ?>" class="jy-esess-loc-img" alt="">
                    <?php endif; ?>
                    <?php echo $page_vars['location_object']->get('loc_description'); ?>
                </div>
                <?php endif; ?>

                <?php if($page_vars['next_session']): ?>
                <?php
                if($page_vars['next_session']->get('evs_title')){
                    $next_name = $page_vars['next_session']->get('evs_title');
                } else {
                    $next_name = 'Session ' . $page_vars['next_session']->get('evs_session_number');
                }
                $next_time = $page_vars['next_session']->get_time_string($page_vars['session']->get_timezone());
                $next_cal = '';
                $next_cal_links = $page_vars['next_session']->get_add_to_calendar_links();
                if($next_cal_links){
                    $next_cal .= 'Add to calendar: <a href="'.$next_cal_links['google'].'">Google</a> | ';
                    $next_cal .= '<a href="'.$next_cal_links['yahoo'].'">Yahoo</a> | ';
                    $next_cal .= '<a href="'.$next_cal_links['outlook'].'">Outlook</a> | ';
                    $next_cal .= '<a href="'.$next_cal_links['ics'].'">iCal</a>';
                }
                ?>
                <div class="card">
                    <div class="card-header">
                        <h6 class="jy-tight">Next Session: <?php echo htmlspecialchars($next_name); ?></h6>
                    </div>
                    <div class="card-body">
                        <p class="muted text-sm jy-esess-mb2">&#128197; <?php echo htmlspecialchars($next_time); ?></p>
                        <?php if($next_cal): ?><p class="text-sm jy-esess-mb3"><?php echo $next_cal; ?></p><?php endif; ?>
                        <p><?php echo $page_vars['next_session']->get('evs_content'); ?></p>
                    </div>
                </div>
                <?php endif; ?>

                <div class="card">
                    <div class="card-header jy-cardhead-primary">
                        <h5 class="jy-tight jy-white">Sessions</h5>
                    </div>
                    <?php
                    foreach($page_vars['event_sessions'] as $event_session){
                        if($event_session->get('evs_vid_video_id')){
                            $video = new Video($event_session->get('evs_vid_video_id'), TRUE);
                        } else {
                            $video = new Video(NULL);
                        }

                        $session_name = '';
                        if($event_session->get('evs_session_number')){
                            $session_name .= 'Session ' . $event_session->get('evs_session_number') . ' — ';
                        }
                        if($event_session->get('evs_title')){
                            $session_name .= $event_session->get('evs_title');
                        } else {
                            $session_name .= 'Session ' . $event_session->get('evs_session_number');
                        }

                        if($page_vars['event']->get('evt_timezone') == $page_vars['session']->get_timezone()){
                            $time_string = $event_session->get_time_string($page_vars['event']->get('evt_timezone'));
                        } else {
                            $time_string = $event_session->get_time_string($page_vars['event']->get('evt_timezone')) . ' (Your time: ' . $event_session->get_time_string($page_vars['session']->get_timezone()) . ')';
                        }
                    ?>
                    <div class="jy-esess-session">
                        <h6 class="jy-esess-session-title"><?php echo htmlspecialchars($session_name); ?></h6>
                        <p class="muted text-sm jy-esess-session-time">&#128197; <?php echo htmlspecialchars($time_string); ?></p>
                        <?php echo $video->get_embed(); ?>
                        <?php if($event_session->get('evs_content')): ?>
                        <div class="jy-mt-3"><?php echo $event_session->get('evs_content'); ?></div>
                        <?php endif; ?>
                        <?php
                        $session_files = $event_session->get_files();
                        $file_list = [];
                        foreach($session_files as $sf){ $file_list[] = $sf; }
                        if(!empty($file_list)):
                        ?>
                        <div class="jy-mt-4">
                            <h6 class="text-sm jy-esess-materials-h">Materials:</h6>
                            <ul class="jy-esess-filelist">
                                <?php foreach($file_list as $sf): ?>
                                <li><a href="<?php echo $sf->get_url(); ?>"><?php echo htmlspecialchars($sf->get_name()); ?></a></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                        <?php endif; ?>
                    </div>
                    <?php } ?>

                    <?php if($pager->num_records() > 5): ?>
                    <div class="muted text-sm jy-esess-pager">
                        <?php
                        if($page_number = $pager->is_valid_page('+1')){
                            echo '<a href="' . $pager->get_url($page_number) . '">Show next ' . $pager->num_per_page() . ' of ' . $pager->num_records() . ' sessions</a>';
                        } else {
                            echo 'Showing final ' . $pager->num_per_page() . ' of ' . $pager->num_records() . ' sessions';
                        }
                        ?>
                    </div>
                    <?php endif; ?>
                </div>

            </div>

            <!-- Sidebar -->
            <div class="jy-esess-sidebar">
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
