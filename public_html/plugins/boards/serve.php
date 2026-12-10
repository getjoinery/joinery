<?php
/**
 * Boards plugin request bootstrap.
 *
 * Core loads this on every request while the plugin is active (inside a
 * discarded output buffer — only the static registrations persist). The pages
 * come from view auto-discovery under /profile/boards, so this file declares no
 * routes; it wires the platform extension points Boards uses.
 *
 * @version 1.0.0
 */

$routes = array();
