<?php
/**
 * Where the dashboard's Try again button posts. It shows nothing of its own:
 * the logic sends everyone back to the dashboard.
 *
 * @version 1.0
 */
require_once(PathHelper::getThemeFilePath('email_try_again_logic.php', 'logic'));

process_logic(email_try_again_logic($_POST));
