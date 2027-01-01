<?php
/** @joinery-test
 * name: outside_text_marks
 * tier: safe
 * env: any
 * needs: []
 */
/**
 * Every column of text the AI can read is either marked as written by somebody
 * outside (a model's $ai_untrusted_fields) or listed here as written by staff,
 * by the site, or as one of a fixed set of words.
 *
 * Three rules read that mark: query_model puts the text between the untrusted
 * markers, a recipe that reads such a model and writes queues its writes
 * (TaintGate), and a chat that holds such text beside content of the site asks
 * before a web tool sends anything out (HeldContent). A column nobody marked
 * passes under all three, so a new one has to be put on one side or the other.
 *
 * A column of twenty characters or fewer is left out: no instruction fits.
 *
 * To answer a failure here: can anybody but staff put words of their own in the
 * column, directly, over the API, or through mail, an import, an order or another site? Then it
 * goes in the model's $ai_untrusted_fields. Otherwise it goes in the list below.
 *
 * Run: php tests/run.php safe --only=plugins/joinery_ai/tests/outside_text_marks_test.php
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

/** Written by staff, by the site, or chosen from a fixed set of words. */
const WRITTEN_HERE = [
	'User' => ['usr_setup_seen_steps'],
	'Group' => ['grp_name', 'grp_category'],
	'AgentFile' => ['agf_name', 'agf_target_filenames', 'agf_content'],
	'Message' => ['msg_context_type'],
	'EntityPhoto' => ['eph_entity_type'],
	// Ciphertext and ids the site makes.
	'File' => ['fil_access_provider', 'fil_source', 'fil_install_id', 'fil_fortress_readers', 'fil_anchor_seal',
		'fil_encrypted_metadata'],
	'Calendar' => ['cln_subject_type'],
	'CalendarEntry' => ['cal_subject_type', 'cal_timezone', 'cal_source'],
	'Notification' => ['ntf_type', 'ntf_link'],
	'QuestionOption' => ['qop_question_option_label', 'qop_question_option_value'],
	'Question' => ['qst_question', 'qst_options', 'qst_validate', 'qst_config'],
	'Reaction' => ['rct_entity_type'],
	'Schedule' => ['sch_subject_type', 'sch_timezone'],
	'SeoPageMetadata' => ['spm_path', 'spm_entity_type', 'spm_title', 'spm_meta_description', 'spm_og_title',
		'spm_og_description', 'spm_preview_image_url', 'spm_og_type'],
	'SubscriptionTier' => ['sbt_name', 'sbt_display_name', 'sbt_description', 'sbt_features'],
	'Survey' => ['svy_name'],
	'Video' => ['vid_title', 'vid_link', 'vid_description', 'vid_video_number', 'vid_video_text', 'vid_access_provider'],
	// The place is the booking type's; the zone is checked against the known ones.
	'Booking' => ['bkn_provider', 'bkn_location', 'bkn_invitee_timezone'],
	'MailingListRegistrant' => ['mlr_confirm_source'],
	'MailingList' => ['mlt_name', 'mlt_description', 'mlt_link'],
	'Event' => ['evt_name', 'evt_description', 'evt_short_description', 'evt_location', 'evt_external_register_link',
		'evt_timezone', 'evt_picture_link', 'evt_link', 'evt_survey_display', 'evt_custom_registration_message'],
	'EventSession' => ['evs_title', 'evs_content', 'evs_links', 'evs_picture_link'],
	'Location' => ['loc_name', 'loc_link', 'loc_address', 'loc_website', 'loc_description', 'loc_short_description'],
	'EventType' => ['ety_name'],
	'ItemRelationType' => ['itt_name'],
	'ItemRelation' => ['itr_external_link'],
	'Item' => ['itm_name', 'itm_description', 'itm_link', 'itm_body'],
	// A note the AI wrote after reading outside text was approved by its owner first.
	'RecipeNote' => ['rcn_title', 'rcn_content', 'rcn_tags'],
	'Recipe' => ['rcp_name', 'rcp_prompt', 'rcp_prompt_baseline', 'rcp_mode', 'rcp_pipeline_job', 'rcp_source_config',
		'rcp_schedule_frequency', 'rcp_allowed_tools', 'rcp_allowed_models', 'rcp_allowed_actions', 'rcp_min_tier',
		'rcp_trust_floor', 'rcp_model', 'rcp_thinking_level', 'rcp_delivery_email'],
	'Post' => ['pst_link'],
	'PageContent' => ['pac_location_name', 'pac_title', 'pac_body', 'pac_config', 'pac_max_width', 'pac_max_height',
		'pac_vertical_margin'],
	'Page' => ['pag_title', 'pag_link', 'pag_component_layout', 'pag_template'],
	// The owner's own draft and folders, the site's ids, ciphertext and storage notes.
	'InboundEmailMessage' => ['iem_draft_state', 'iem_relay_sealed_raw', 'iem_relay_spool_id', 'iem_raw_sync_last_error',
		'iem_sender_fingerprint', 'iem_imap_folder'],
	'CouponCode' => ['ccd_code'],
	'Product' => ['pro_name', 'pro_short_description', 'pro_description', 'pro_after_purchase_message',
		'pro_fulfillment_provider', 'pro_digital_link', 'pro_link', 'pro_ownership_tag'],
	// The payment providers' ids and states.
	'OrderItem' => ['odi_stripe_subscription_id', 'odi_refund_note', 'odi_stripe_foreign_invoice_id',
		'odi_subscription_status', 'odi_paypal_subscription_id', 'odi_app_store_original_transaction_id'],
	'Order' => ['ord_refund_note', 'ord_payment_method'],
	'ProductRequirement' => ['prq_title', 'prq_link'],
	'ProductRequirementInstance' => ['pri_class_name', 'pri_config'],
	'ProductGroup' => ['prg_error', 'prg_name', 'prg_description'],
];

/** Can a value of this column hold a sentence? */
function otm_free_text(string $type): bool {
	$type = strtolower(trim($type));
	if (preg_match('/^(?:varchar|character varying|char|character)\s*\((\d+)\)/', $type, $m)) return (int)$m[1] > 20;
	return !preg_match('/^(?:int|bigint|smallint|serial|bigserial|bool|numeric|decimal|float|double|real|date|time|inet|cidr|uuid|bytea|interval)/', $type);
}

/** May a person below the model's write level put a value in this column with their own API key (apiv1.php)? */
function otm_owner_writes(string $class, string $field): bool {
	return $class::$api_writable && array_intersect(array('create', 'update'), $class::$api_owner_writes)
		&& !$class::is_unwritable_field($field)
		&& ($class::$api_owner_writable_fields === null || in_array($field, $class::$api_owner_writable_fields, true));
}

section('A column is free text by its type');
check(otm_free_text('text') && otm_free_text('varchar(255)') && otm_free_text('jsonb') && otm_free_text('varchar'),
	'text, a long varchar, one with no length and json hold a sentence');
check(!otm_free_text('varchar(20)') && !otm_free_text('int8') && !otm_free_text('timestamp(6)') && !otm_free_text('bool'),
	'a short varchar, a number, a time and a yes/no do not');

section('A column its owner may write over the API is told from one they may not');
check(otm_owner_writes('User', 'usr_bio') && otm_owner_writes('Address', 'usa_timezone'), 'a bio, and any column of an address');
check(!otm_owner_writes('User', 'usr_email') && !otm_owner_writes('Notification', 'ntf_link') && otm_owner_writes('Notification', 'ntf_is_read'),
	'not a sign-in address, nor a notification\'s words: only its read mark');
check(!otm_owner_writes('Group', 'grp_name'), 'nor anything of a model its owner does not write');

section('Every column of text the AI reads is on one side');
$models = ModelRegistry::all();
check(count($models) > 20, 'the registry lists the models the AI reads', (string)count($models));
foreach ($models as $name => $info) {
	$marked = (array)$info['untrusted_fields'];
	$here = WRITTEN_HERE[$name] ?? [];
	$readable = ModelSchemaBuilder::visibleFields($name);
	$undecided = [];
	foreach ($readable as $field) {
		if (!otm_free_text((string)($name::$field_specifications[$field]['type'] ?? ''))) continue;
		if (!in_array($field, $marked, true) && !in_array($field, $here, true)) $undecided[] = $field;
	}
	check(!$undecided, "$name: every column of text is marked or listed",
		'neither marked in $ai_untrusted_fields nor listed in this test: ' . implode(', ', $undecided));
	$both = array_intersect($marked, $here);
	check(!$both, "$name: none is on both sides", implode(', ', $both));
	$theirs = array_filter($here, function (string $field) use ($name) { return otm_owner_writes($name, $field); });
	check(!$theirs, "$name: none listed as written here is one its owner may write over the API", implode(', ', $theirs));
	$gone = array_diff(array_merge($marked, $here), array_keys($name::$field_specifications));
	check(!$gone, "$name: every column named is one the model has", implode(', ', $gone));
}

harness_finish();
