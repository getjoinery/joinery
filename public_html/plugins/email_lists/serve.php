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

// ---- Entity photo: a mailing list's image ----
EntityPhotoRegistry::register('mailing_list', 'MailingList', 'plugins/email_lists/data/mailing_lists_class.php');

// ---- Audience: a mailing list's subscribers, for campaigns ----
RecipientGroupProviderRegistry::register(new MailingListRecipientProvider());

// ---- Checkout: "Keep me updated by email", when the store is active ----
if (class_exists('AbstractProductRequirement')) {
	AbstractProductRequirement::register('NewsletterSignupRequirement',
		PathHelper::getIncludePath('plugins/email_lists/includes/NewsletterSignupRequirement.php'));
}

// ---- Member email preferences: the mailing-list section (G6) ----
EmailListPreferences::register_preferences_section();

// ---- Account creation: "add me to the list" on registration and admin add-user (G5) ----
EmailListPreferences::register_signup_field();

// ---- Member dashboard: the lists the member is on (G1) ----
ProfileDashboardRegistry::register('mailing_lists', array('EmailListDashboard', 'section'));

// ---- Admin user page: the member's lists and the campaigns they got (G2, G3) ----
AdminUserPanelRegistry::register(new MailingListsUserPanel());

// ---- Group and event admin pages: the campaigns aimed at them (G4) ----
AdminEntityPanelRegistry::register('group', new CampaignsToAudiencePanel('group', 'Campaigns to this group'));
AdminEntityPanelRegistry::register('event', new CampaignsToAudiencePanel('event', 'Campaigns to registrants'));
AdminEntityPanelRegistry::register('event', new CampaignsToAudiencePanel('event_waiting_list', 'Campaigns to the waiting list'));

// ---- Where a theme's newsletter form posts: the lists page ----
SiteLinkRegistry::offer('newsletter_signup', 'email_lists', function () {
	if (!Globalvars::get_instance()->get_setting('mailing_lists_active')) {
		return null;
	}
	return array('label' => 'Newsletter', 'url' => PluginHelper::url('email_lists', 'lists', 'lists'));
});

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
