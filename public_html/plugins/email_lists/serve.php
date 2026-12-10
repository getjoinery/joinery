<?php
/**
 * Email Lists plugin request bootstrap.
 *
 * Core loads this on every request while the plugin is active (inside an
 * output buffer that is discarded; only the static registrations persist).
 * It wires mailing lists and campaigns into the platform's extension points.
 * It routes the list pages at the lists area's internal address
 * (plugin.json "areas"); visitors reach them at the area's word (/lists).
 *
 * @version 1.2.0 - the list pages route here, at the lists area; it offers the
 *   newsletter_signup link (SiteLinkRegistry) - the list pages route here, at the lists area
 * @version 1.1.0 - the SEO entity registers from includes/bootstrap.php
 * @version 1.0.0
 */

// ---- Checkout: "Keep me updated by email", when the store is active ----
if (class_exists('AbstractProductRequirement')) {
	AbstractProductRequirement::register('NewsletterSignupRequirement',
		PathHelper::getIncludePath('plugins/email_lists/includes/NewsletterSignupRequirement.php'));
}

// ---- Pages: the lists area ----
// confirm comes before {slug}; a list slug may not be 'confirm'
// (MailingList::RESERVED_SLUGS). One person's confirmation link names their
// lists, so it is never cached.
$routes = array(
	'dynamic' => array(
		'/email_lists/lists/confirm' => array('view' => 'views/confirm', 'static_cache' => false),
		'/email_lists/lists/{slug}'  => array('view' => 'views/list'),
		'/email_lists/lists'         => array('view' => 'views/lists'),
	),
);
