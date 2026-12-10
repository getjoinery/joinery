<?php
/**
 * Support Desk bootstrap — loaded once per request while the plugin is active.
 *
 * The ask page is quiet for the setup wizard: a person looking for help is
 * not sent to finish setting up their account first. The count of threads
 * waiting on a person is declared in plugin.json (contracts.admin_menu_count).
 *
 * @version 0.3.0 - the menu count is declared in plugin.json
 * @version 0.2.0 - /support_desk/ask is quiet for the setup wizard (walkthrough re-run B1)
 * @version 0.1.0
 */
SetupSteps::quietOn('/support_desk/ask');
