<?php
/**
 * SendPostEventSurveys
 *
 * Scheduled task that sends survey emails to registrants of events
 * with evt_survey_display = 'after_event' once the event has ended.
 * Only sends to registrants where evr_survey_completed is false.
 *
 * @version 1.3 - a cancelled event asks nobody, nor does a closed account; the email goes once per
 *                registration (sendTemplateOnce), so one that waits for its retry is not sent again
 * @version 1.2 - each registrant is sent the survey once (evr_survey_sent_time), only for
 *                an event that ended in the last SURVEY_WINDOW_DAYS days, and the
 *                greeting has the member's first name (usr_fname is no column)
 * @version 1.1 - the survey link is absolute. It was built from a setting
 *                nothing declares, so it resolved to '' and every survey email
 *                carried a bare '/survey?...' with no scheme or host.
 * @version 1.0
 */
require_once(PathHelper::getIncludePath('includes/ScheduledTaskInterface.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));

class SendPostEventSurveys implements ScheduledTaskInterface {

    // An event that ended longer ago than this gets no survey: the invitation
    // is for people who were just there.
    const SURVEY_WINDOW_DAYS = 7;

    public function run(array $config) {
        require_once(PathHelper::getIncludePath('plugins/event_manager/data/events_class.php'));
        require_once(PathHelper::getIncludePath('plugins/event_manager/data/event_registrants_class.php'));
        require_once(PathHelper::getIncludePath('data/users_class.php'));
        require_once(PathHelper::getIncludePath('data/surveys_class.php'));
        require_once(PathHelper::getIncludePath('includes/EmailSender.php'));

        $settings = Globalvars::get_instance();
        $now_utc = gmdate('Y-m-d H:i:s');
        $emails_sent = 0;
        $events_checked = 0;

        // Find events with after_event surveys
        $dbconnector = DbConnector::get_instance();
        $dblink = $dbconnector->get_db_link();

        $sql = "SELECT evt_event_id, evt_name, evt_svy_survey_id, evt_end_time, evt_start_time, evt_link
                FROM evt_events
                WHERE evt_survey_display = 'after_event'
                AND evt_svy_survey_id IS NOT NULL
                AND evt_delete_time IS NULL
                AND evt_status IS DISTINCT FROM 3 -- Event::STATUS_CANCELED: nobody was there
                AND COALESCE(evt_end_time, evt_start_time) < :now
                AND COALESCE(evt_end_time, evt_start_time) >= :window_start";

        $q = $dblink->prepare($sql);
        $q->execute([
            ':now' => $now_utc,
            ':window_start' => gmdate('Y-m-d H:i:s', time() - self::SURVEY_WINDOW_DAYS * 86400),
        ]);
        $events = $q->fetchAll(PDO::FETCH_ASSOC);

        foreach ($events as $event_row) {
            $events_checked++;
            $event_id = $event_row['evt_event_id'];
            $survey_id = $event_row['evt_svy_survey_id'];

            // Find registrants who haven't completed the survey
            $registrants = new MultiEventRegistrant(
                array('event_id' => $event_id, 'deleted' => false),
                array('evr_create_time' => 'ASC')
            );
            $registrants->load();

            foreach ($registrants as $registrant) {
                if ($registrant->get('evr_survey_completed')) continue;
                if ($registrant->get('evr_survey_sent_time')) continue;

                $user = new User($registrant->get('evr_usr_user_id'), TRUE);
                if (!$user || !$user->get('usr_email') || $user->get('usr_delete_time')) continue;

                // Send survey email
                $survey_url = LibraryFunctions::get_absolute_url(
                    '/survey?survey_id=' . $survey_id . '&event_id=' . $event_id);
                $email_fill = array(
                    'event_name' => $event_row['evt_name'],
                    'survey_url' => $survey_url,
                    'first_name' => $user->get('usr_first_name'),
                    'site_name' => $settings->get_setting('site_name'),
                    'recipient' => $user->export_as_array(),
                );

                // True: it went, or the outbox holds it for its retry. False:
                // an earlier run sent it and did not get to mark it below.
                if (EmailSender::sendTemplateOnce($registrant, 'post_event_survey', 'post_event_survey',
                        $user->get('usr_email'), $email_fill)) {
                    $emails_sent++;
                }
                $registrant->set('evr_survey_sent_time', gmdate('Y-m-d H:i:s'));
                $registrant->save();
            }
        }

        if ($emails_sent === 0 && $events_checked === 0) {
            return array('status' => 'skipped', 'message' => 'No events with post-event surveys found');
        }

        return array(
            'status' => 'success',
            'message' => "Checked $events_checked event(s), sent $emails_sent survey email(s)"
        );
    }
}
