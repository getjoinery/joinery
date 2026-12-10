<?php
/**
 * Bug Reports plugin bootstrap — loaded once per request while the plugin is
 * active. Registers received reports with core's Tracking (docs/tracking.md):
 * how many wait for a person (the admin header's one line), the inbox's rows,
 * and what following a fault to done does to it.
 *
 * @version 1.1.0 - registers with Tracking; the plugin's own header notice is gone
 * @version 1.0.0
 */
BugReportTracking::register();
