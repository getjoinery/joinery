<?php
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getThemeFilePath('events_logic.php', 'logic', 'system', null, 'event_manager', false));
require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));

$page_vars = process_logic(events_logic(array_merge($_GET, $_POST, $params ?? [])));
$page = new PublicPage();
// A listing shows each event's date in the event's own timezone: that is the
// date the organiser wrote down, and the right one whoever is looking. Written
// here so the intent is on record (specs/post_release_fleet_defects.md B4.7).
$tz = 'event';
$page->public_header([
    'is_valid_page' => $is_valid_page,
]);
?>
<div class="jy-ui">

<!-- Page Title -->
<section class="page-title bg-transparent">
    <div class="jy-container">
        <div class="page-title-row">
            <div class="page-title-content">
                <h1><?php echo htmlspecialchars((string)$page_vars['events_label'], ENT_QUOTES, 'UTF-8'); ?></h1>
                <span>Browse our upcoming events and register today</span>
            </div>
            <nav aria-label="breadcrumb">
                <ol class="breadcrumb">
                    <li class="breadcrumb-item"><a href="/">Home</a></li>
                    <li class="breadcrumb-item active" aria-current="page">Events</li>
                </ol>
            </nav>
        </div>
    </div>
</section>

<!-- Content -->
<section id="content">
    <div class="content-wrap">
        <div class="jy-container">

            <div class="grid-filter-wrap">
                <ul class="grid-filter grid-filter-links position-relative">
                    <?php
                    foreach ($page_vars['tab_menus'] as $id => $name) {
                        $name = htmlspecialchars((string)$name, ENT_QUOTES, 'UTF-8');
                        $tab_url = htmlspecialchars($page_vars['tab_urls'][$id], ENT_QUOTES, 'UTF-8');
                        if ($id == ($_REQUEST['type'] ?? '')) {
                            echo '<li class="activeFilter"><a href="' . $tab_url . '">' . $name . '</a></li>';
                        } else {
                            echo '<li><a href="' . $tab_url . '">' . $name . '</a></li>';
                        }
                    }
                    ?>
                </ul>
            </div>

            <div class="jy-events-ics-row">
                <a href="<?php echo htmlspecialchars($page_vars['calendar_url'], ENT_QUOTES, 'UTF-8'); ?>" class="jy-events-ics-link">&#128197; Subscribe to Calendar</a>
            </div>

            <!-- Mobile Dropdown for Categories -->
            <div class="mobile-category-select">
                <select class="form-select jy-events-mobile-select" data-jy-navigate>
                    <?php
                    foreach ($page_vars['tab_menus'] as $id => $name) {
                        $name = htmlspecialchars((string)$name, ENT_QUOTES, 'UTF-8');
                        $selected = ($id == ($_REQUEST['type'] ?? '')) ? 'selected' : '';
                        echo '<option value="' . htmlspecialchars($page_vars['tab_urls'][$id], ENT_QUOTES, 'UTF-8') . '" ' . $selected . '>' . $name . '</option>';
                    }
                    ?>
                </select>
            </div>

            <!-- Event Items Grid -->
            <div id="portfolio" class="portfolio row grid-container gutter-30" data-layout="fitRows">

                <?php
                foreach ($page_vars['events'] as $event) {
                    $now_utc    = gmdate('Y-m-d H:i:s');
                    $is_virtual = (is_object($event) && isset($event->is_virtual) && $event->is_virtual);
                    $is_cancelled = (!$is_virtual && $event instanceof Event && $event->get('evt_status') == Event::STATUS_CANCELED);

                    $evt_name       = $is_virtual ? $event->evt_name       : $event->get('evt_name');
                    $evt_start_time = $is_virtual ? $event->evt_start_time : $event->get('evt_start_time');
                    $evt_link       = $is_virtual ? $event->evt_link       : $event->get('evt_link');
                    $evt_leader_id  = $is_virtual ? $event->evt_usr_user_id_leader : $event->get('evt_usr_user_id_leader');

                    if ($is_virtual) {
                        $event_url = Event::page_url($event);
                        $pic = null;
                        if ($event->evt_fil_file_id) {
                            $pic_file = new File($event->evt_fil_file_id, TRUE);
                            $pic = $pic_file->get_url('profile_card', 'full');
                        } elseif ($event->evt_picture_link) {
                            $pic = $event->evt_picture_link;
                        }
                    } else {
                        $event_url = $event->get_url();
                        $pic = $event->get_picture_link('profile_card');
                    }
                    ?>
                    <article class="portfolio-item col-md-4 col-sm-6 col-12">
                        <div class="grid-inner">
                            <div class="portfolio-image">
                                <?php if ($pic): ?>
                                    <a href="<?php echo $event_url; ?>">
                                        <img src="<?php echo $pic; ?>" alt="<?php echo htmlspecialchars($evt_name); ?>">
                                    </a>
                                <?php else: ?>
                                    <a href="<?php echo $event_url; ?>">
                                        <div class="jy-events-placeholder">
                                            &#128197;
                                        </div>
                                    </a>
                                <?php endif; ?>
                                <div class="bg-overlay">
                                    <div class="bg-overlay-content dark" data-hover-animate="fadeIn">
                                        <a href="<?php echo $event_url; ?>" class="overlay-trigger-icon bg-light text-dark" data-hover-animate="fadeInDownSmall" data-hover-animate-out="fadeOutUpSmall" data-hover-speed="350">+</a>
                                        <a href="<?php echo $event_url; ?>" class="overlay-trigger-icon bg-light text-dark" data-hover-animate="fadeInDownSmall" data-hover-animate-out="fadeOutUpSmall" data-hover-speed="350">&#8942;</a>
                                    </div>
                                    <div class="bg-overlay-bg dark" data-hover-animate="fadeIn"></div>
                                </div>
                            </div>
                            <div class="portfolio-desc">
                                <h3><a href="<?php echo $event_url; ?>"><?php echo htmlspecialchars($evt_name); ?></a></h3>
                                <?php if ($is_cancelled): ?>
                                <span class="badge bg-danger mb-2">Cancelled</span><br>
                                <?php endif; ?>
                                <span>
                                    <?php
                                    $date_str       = '';
                                    $instructor_str = '';

                                    if ($evt_start_time && $evt_start_time > $now_utc) {
                                        if ($is_virtual) {
                                            $date_str = LibraryFunctions::convert_time($evt_start_time, 'UTC', $event->evt_timezone ?: 'America/New_York', 'M j, Y');
                                        } else {
                                            $date_str = $event->get_event_start_time($tz, 'M j, Y');
                                        }
                                    } elseif (!$is_virtual && ($next_session = $event->get_next_session())) {
                                        $date_str = $next_session->get_start_time($tz, 'M j, Y');
                                    }

                                    if ($evt_leader_id) {
                                        $leader = new User($evt_leader_id, TRUE);
                                        $instructor_str = $leader->display_name();
                                    } else {
                                        $instructor_str = 'Various instructors';
                                    }

                                    if ($date_str) {
                                        echo '<a href="#">' . $date_str . '</a>';
                                    }
                                    if ($instructor_str) {
                                        if ($date_str) echo ', ';
                                        echo '<a href="#">' . htmlspecialchars((string)$instructor_str, ENT_QUOTES, 'UTF-8') . '</a>';
                                    }
                                    ?>
                                </span>
                            </div>
                        </div>
                    </article>
                    <?php
                }
                ?>

            </div><!-- #portfolio end -->

        </div>
    </div>
</section>

</div>
<?php
$page->public_footer(['track' => true]);
?>
