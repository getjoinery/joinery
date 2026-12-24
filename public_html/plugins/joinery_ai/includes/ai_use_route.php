<?php
/**
 * Route handler for /joinery_ai/use/* (AiUse).
 *
 * @version 1.0.0
 */
// The answer goes out as it is made, and may take minutes: none of the page's
// buffering applies, and no session is held meanwhile.
while (ob_get_level() > 0) {
	ob_end_clean();
}
if (session_status() === PHP_SESSION_ACTIVE) {
	session_write_close();
}
AiUse::handle();
