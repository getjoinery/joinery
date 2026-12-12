<?php
/** @joinery-admin class=config */
/**
 * Single sign-on: the sites this site accepts people from, and the sites it
 * signs its own people in to. An entry is the other site's address; neither
 * site holds a password or a key for the other.
 *
 * @version 1.0
 */
require_once(PathHelper::getIncludePath('plugins/joinery_sso/logic/admin_sso_sites_logic.php'));
require_once(PathHelper::getIncludePath('includes/AdminPage.php'));

$page_vars = process_logic(admin_sso_sites_logic(array_merge($_GET, $_POST)));
$session = $page_vars['session'];
$here = '/plugins/joinery_sso/admin/admin_sso_sites';

$page = new AdminPage();
$page->admin_header(array(
	'menu-id' => 'joinery-sso-sites',
	'page_title' => 'Single Sign-On',
	'readable_title' => 'Single Sign-On',
	'breadcrumbs' => array('Single Sign-On' => ''),
	'session' => $session,
));

$own = $page_vars['own_address'];
echo '<p>One account can sign a person in on several Joinery sites. Every account has one home site, where its password, passkeys and second factor live. Other sites accept people who signed in there. Nothing secret is shared between the sites: each side enters only the other\'s address.</p>';
if ($own === null) {
	echo '<p><strong>This site is not on https</strong>, so single sign-on is off in both directions until it is.</p>';
} else {
	echo '<p>This site\'s address, to enter on the other site: <code>' . htmlspecialchars($own, ENT_QUOTES, 'UTF-8') . '</code></p>';
}
echo '<p>Admin accounts never arrive from another site: an admin of this site signs in here with their own password.</p>';

$lists = array(
	SsoSite::ROLE_ACCEPT => array(
		'title' => 'Sites this site accepts people from',
		'about' => 'Each gets a button on this site\'s sign-in page. Someone who signs in there arrives here as a member: a new account is made, or the account here with the same confirmed email is used. The other site must list this site under "Sites this site signs its people in to".',
		'rows'  => $page_vars['accept'],
	),
	SsoSite::ROLE_VOUCH => array(
		'title' => 'Sites this site signs its people in to',
		'about' => 'People with an account whose home is here can sign in on each of these. The site is told their name and email, after they agree once. The other site must list this site under "Sites this site accepts people from".',
		'rows'  => $page_vars['vouch'],
	),
);

foreach ($lists as $role => $list) {
	echo '<p>' . htmlspecialchars($list['about'], ENT_QUOTES, 'UTF-8') . '</p>';
	$headers = $role === SsoSite::ROLE_ACCEPT ? array('Site', 'Accounts here that came from it', '') : array('Site', '');
	$page->tableheader($headers, array('title' => $list['title']));
	foreach ($list['rows'] as $site) {
		$row = array((string)$site->get('jss_address'));
		if ($role === SsoSite::ROLE_ACCEPT) {
			$row[] = (string)(int)($page_vars['arrived'][(string)$site->get('jss_address')] ?? 0);
		}
		$row[] = Markup::of(AdminPage::action_button('Remove', $here, array(
			'hidden'  => array('action' => 'remove', 'jss_sso_site_id' => (int)$site->key),
			'confirm' => $role === SsoSite::ROLE_ACCEPT
				? 'Stop accepting people from ' . $site->host() . '? Accounts that came from it stay, and can no longer sign in that way.'
				: 'Stop signing people in to ' . $site->host() . '?',
		)));
		$page->disprow($row);
	}
	$page->endtable();

	$page->begin_box(array('title' => 'Add a site'));
	$formwriter = $page->getFormWriter('sso_add_' . $role, array('action' => $here, 'method' => 'POST'));
	$formwriter->begin_form();
	$formwriter->hiddeninput('action', '', array('value' => 'add'));
	$formwriter->hiddeninput('jss_role', '', array('value' => $role));
	// One field name per form: two forms on a page must not share a field id.
	$formwriter->textinput('address_' . $role, 'The other site\'s address', array('maxlength' => 255, 'placeholder' => 'https://other.example'));
	$formwriter->submitbutton('btn_submit', 'Add');
	$formwriter->end_form();
	$page->end_box();
}

$page->admin_footer();
