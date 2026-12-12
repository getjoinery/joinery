<?php
/**
 * The registration-confirmation link in event purchase receipts.
 *
 * Receipts (the stored event and purchase receipt templates, and every
 * receipt already in someone's inbox) link here with the buyer's account code
 * (act_code). Registering needs nothing further after the purchase: what a
 * product asks of the buyer is asked at checkout (product requirements). What
 * is left of "confirm" is confirming the account's email address, so the
 * code goes to the dashboard, which sends it to /verify-email and then back.
 * Without a code, the dashboard.
 *
 * @version 1.0
 */
$act_code = trim((string)($_GET['act_code'] ?? ''));
process_logic(LogicResult::redirect('/profile/profile'
	. ($act_code !== '' ? '?act_code=' . rawurlencode($act_code) : '')));
