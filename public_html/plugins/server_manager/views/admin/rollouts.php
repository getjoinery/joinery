<?php
/** @joinery-admin class=config */
/**
 * The Staged rollout page is part of the Upgrades page: a rollout under way,
 * the hand-ordered rollout (under Options) and recent rollouts are there.
 *
 * @version 2.0 - sends to /admin/server_manager/publish_upgrade
 */
header('Location: /admin/server_manager/publish_upgrade');
exit;
