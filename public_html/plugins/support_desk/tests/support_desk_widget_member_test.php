<?php
/** @joinery-test
 * name: support_desk_widget_member
 * tier: db
 * env: any
 * needs: []
 * covers: [plugins/support_desk/includes/SupportWidget.php, plugins/support_desk/includes/SupportIntake.php, plugins/support_desk/logic/widget_escalate_logic.php, plugins/support_desk/includes/SupportAdmin.php, plugins/support_desk/includes/SupportNotify.php, plugins/support_desk/admin/admin_support_thread.php]
 */
/**
 * A signed-in member's widget conversation is theirs
 * (specs/hosting_after_purchase.md H1): it opens wherever they are signed in,
 * it is listed for them, and they can hand it to a person; another member
 * cannot open it, and a guest is told where to write instead.
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/logic.php'); // harness_page_view()
harness_boot();

if (!class_exists('SupportWidget') || SupportDesk::systemUserId() <= 0) {
	section('Support desk widget for members');
	check(true, 'skipped: the support desk is not active or not set up on this site');
	harness_finish();
	return;
}

$member = make_user('WidgetMember');
$other = make_user('WidgetOther');
harness_set_setting_mem('support_desk_notify_email', '');
harness_set_setting_mem('support_desk_contact_email', 'help@example.com');

list($thread) = SupportIntake::createThread(SupportThread::SURFACE_WIDGET, array(
	'ip' => '198.51.100.9', 'title' => 'How do I add my domain?', 'visitor' => 'test', 'account_user_id' => (int)$member->key,
));
harness_defer(function () use ($thread) {
	$t = new SupportThread((int)$thread->key, TRUE);
	if ($t->key) { $t->permanent_delete(); }
});
$_SESSION[SupportWidget::SESSION_KEY] = array();

section('The member\'s thread is theirs');
check((int)$thread->get('sth_account_user_id') === (int)$member->key, 'the thread names the member who asked');
$_SESSION['usr_user_id'] = (int)$member->key;
$_SESSION['loggedin'] = true;
check(SupportWidget::member() === (int)$member->key, 'the signed-in member is read from the session');
check((int)SupportWidget::open((int)$thread->key)->key === (int)$thread->key, 'it opens with no token in this browser');
$listed = array_map(function ($t) { return (int)$t->key; }, SupportWidget::mine());
check(in_array((int)$thread->key, $listed, true), 'and is listed among their conversations');
SupportThread::updateColumns((int)$thread->key, array('sth_unread_reply' => true));
harness_page_view(function () use ($thread) { SupportWidget::mark_read(SupportWidget::open((int)$thread->key)); });
check(!(new SupportThread((int)$thread->key, TRUE))->get('sth_unread_reply'), 'and opening the page that shows an answer marks it read');

section('What this node records about the member reaches the assistant');
$known = (int)$member->key;
UserFacts::offer('widget_member_test', array('self'), function (int $user_id, string $audience, array $context) use ($known) {
	return $user_id === $known
		? array('title' => 'Hosted sites', 'rows' => array(array(
			'text'   => 'widget-member.example' . (($context['route'] ?? '') === '/profile/server_manager/site/7' ? ' (THE SITE THEY ASKED FROM)' : ''),
			'detail' => 'Managed; provisioning status "done"')))
		: null;
});
UserFacts::offer('widget_member_test_staff', array('staff'), function (int $user_id, string $audience, array $context) {
	return array('title' => 'Staff only', 'rows' => array(array('text' => 'for-staff-eyes')));
});
check(strpos(implode(' ', SupportWidget::memberFacts($known)), 'for-staff-eyes') === false,
	'a fact its plugin answers for staff only never reaches the assistant');
check(SupportWidget::memberFacts(0) === array(), 'a guest has nothing on record');
check(count(array_filter(SupportWidget::memberFacts((int)$other->key), function ($l) { return strpos($l, 'widget-member.example') !== false; })) === 0,
	'another member is not told this member\'s sites');
$facts_text = SupportPrompt::threadFacts($thread, '0.0.0', true, array());
check(strpos($facts_text, 'widget-member.example: Managed') !== false && strpos($facts_text, 'A signed-in member') !== false
	&& strpos($facts_text, 'you cannot see any site of theirs') === false,
	'the assistant is told the member\'s sites, inside the untrusted envelope', $facts_text);
SupportThread::updateColumns((int)$thread->key, array('sth_route' => '/profile/server_manager/site/7'));
$routed = new SupportThread((int)$thread->key, TRUE);
check(strpos(SupportPrompt::threadFacts($routed, '0.0.0', true, array()), 'THE SITE THEY ASKED FROM') !== false,
	'and which site they asked from');
check(SupportTurn::route('/profile/server_manager/site/7') !== '' && SupportTurn::route('javascript:alert(1)') === '',
	'only a plain local path is taken as the page asked from');

section('They can hand it to a person');
$mailed = array();
EmailSender::$capture = function ($template, $to, $vars, $message) use (&$mailed) { $mailed[] = $message; return true; };
harness_set_setting_mem('support_desk_notify_email', 'operator@example.com');
$out = SupportWidget::escalate((int)$thread->key);
$fresh = new SupportThread((int)$thread->key, TRUE);
check($out['state'] === SupportThread::STATE_WAITING && (string)$fresh->get('sth_state') === SupportThread::STATE_WAITING,
	'the thread waits for a person');
check(count($mailed) === 1 && !$mailed[0]->getHtmlBody() && strpos($mailed[0]->getTextBody(), '<' . $member->get('usr_email') . '>') !== false,
	'the operator\'s email is plain text and holds the member\'s address', $mailed ? $mailed[0]->getTextBody() : 'none sent');

section('A person can answer them');
check($fresh->canBeAnswered() && (int)$fresh->member()->key === (int)$member->key, 'a reply reaches the member who asked');
$admin = make_user('WidgetAdmin', 10);
$_SESSION['usr_user_id'] = (int)$admin->key;
$_SESSION['permission'] = 10;
$mailed = array();
SupportAdmin::reply($fresh, (int)$admin->key, 'Use the Accounts tab.');
check(count($mailed) === 1 && strpos($mailed[0]->getTextBody(), '/support_desk/ask?thread=' . (int)$thread->key) !== false,
	'the reply mails the member a link to their conversation', $mailed ? $mailed[0]->getTextBody() : 'none sent');
unset($_SESSION['permission']);
EmailSender::$capture = null;
harness_set_setting_mem('support_desk_notify_email', '');
$page_source = (string)file_get_contents(PathHelper::getIncludePath('plugins/support_desk/admin/admin_support_thread.php'));
check(strpos($page_source, 'if (!$thread->canBeAnswered())') !== false, 'the thread page offers its reply form by the same rule');
$faq_source = (string)file_get_contents(PathHelper::getIncludePath('plugins/support_desk/admin/admin_support_faq_edit.php'));
check(substr_count($faq_source, '$thread->canBeAnswered()') === 3 && strpos($faq_source, 'SURFACE_SITE') === false,
	'and Answer once says it answers the thread by it too');

section('Nobody else can');
$_SESSION['usr_user_id'] = (int)$other->key;
$refused = null;
try { SupportWidget::open((int)$thread->key); } catch (SupportRefusal $e) { $refused = $e; }
check($refused !== null, 'another member cannot open it');
unset($_SESSION['usr_user_id'], $_SESSION['loggedin']);
$refused = null;
try { SupportWidget::escalate((int)$thread->key); } catch (SupportRefusal $e) { $refused = $e; }
check($refused !== null && strpos($refused->getMessage(), 'help@example.com') !== false,
	'a guest is told where to write instead', $refused ? $refused->getMessage() : '');

section('A question asked before signing in can be handed on once signed in (B36)');
list($guest_thread, $guest_token) = SupportIntake::createThread(SupportThread::SURFACE_WIDGET, array(
	'ip' => '198.51.100.9', 'title' => 'Asked as a guest', 'visitor' => 'test',
));
harness_defer(function () use ($guest_thread) {
	$t = new SupportThread((int)$guest_thread->key, TRUE);
	if ($t->key) { $t->permanent_delete(); }
});
check(!$guest_thread->canBeAnswered() && $guest_thread->member() === null, 'a guest\'s cannot be replied to');
$_SESSION[SupportWidget::SESSION_KEY] = array((int)$guest_thread->key => $guest_token);
$_SESSION['usr_user_id'] = (int)$member->key;
$_SESSION['loggedin'] = true;
SupportWidget::escalate((int)$guest_thread->key);
$g = new SupportThread((int)$guest_thread->key, TRUE);
check((int)$g->get('sth_account_user_id') === (int)$member->key && (string)$g->get('sth_state') === SupportThread::STATE_WAITING,
	'the browser\'s own conversation becomes the member\'s and waits for a person');

section('What one visitor may spend is counted by their network');
harness_set_setting_mem('support_desk_widget_daily_tokens_per_address', '60000');
harness_set_setting_mem('support_desk_daily_tokens_total', '0');
$network = '2001:db8:' . dechex(random_int(1, 65535)) . ':' . dechex(random_int(1, 65535));
$spend = function (string $ip, int $tokens): void {
	list($t) = SupportIntake::createThread(SupportThread::SURFACE_WIDGET, array('ip' => $ip, 'title' => 'budget', 'visitor' => 'test'));
	harness_defer(function () use ($t) {
		$t = new SupportThread((int)$t->key, TRUE);
		if ($t->key) { $t->permanent_delete(); }
	});
	$m = new AiConversationMessage(NULL);
	foreach (array('aim_aic_conversation_id' => (int)$t->get('sth_aic_conversation_id'), 'aim_role' => 'assistant', 'aim_content' => 'Yes.', 'aim_input_tokens' => $tokens) as $k => $v) { $m->set($k, $v); }
	SystemBase::rule_checked_write(function () use ($m) { $m->save(); });
};
$spend("$network::1", 30000);
$spend("$network::2", 30000);
$may = function (string $ip): bool { return SupportBudget::refusalFor(SupportThread::SURFACE_WIDGET, null, $ip) === null; };
check(!$may("$network::1") && !$may("$network:1:2:3:4"), 'spent from two addresses of one IPv6 network, the day\'s tokens are spent for all of it');
check($may('2001:db8:cccc:' . dechex(random_int(1, 65535)) . '::1'), 'another network still has its own');
$v4 = '198.51.100.' . random_int(10, 250);
$spend($v4, 60000);
check(!$may($v4) && $may('203.0.113.' . random_int(10, 250)), 'an IPv4 visitor is one address');

section('A report the desk files is not one of the strangers\'');
if (!class_exists('BugReportIntake')) {
	check(true, 'skipped: this site takes no bug reports');
} else {
	harness_set_setting_mem('bug_reports_notify_email', '');
	$site = 'desk-files-' . bin2hex(random_bytes(4)) . '.example.org';
	list($asked) = SupportIntake::createThread(SupportThread::SURFACE_SITE, array('host' => $site, 'version' => '0.8.435', 'verdict' => 'verified', 'ip' => "$network::9", 'title' => 'Saving fails',
		'bundle' => array('format' => 1, 'site' => array('host' => $site, 'version' => '0.8.435'))));
	harness_defer(function () use ($asked, $site) {
		foreach (new MultiReceivedBugReport(array('host' => $site)) as $r) { $r->permanent_delete(); }
		$t = new SupportThread((int)$asked->key, TRUE);
		if ($t->key) { $t->permanent_delete(); }
	});
	RecipeToolRegistry::all();   // loads the tools' files
	$ctx = new SupportTurnContext($asked, 0, '0.8.435', true);
	$said = array();
	for ($i = 0; $i < 5; $i++) { $answer = (new SupportFileBugReportTool())->execute(array('summary' => 'Saving a page fails.'), $ctx); $said[] = is_array($answer) ? $answer['content'] : 'filed'; }
	check($said === array_fill(0, 5, 'filed'), 'five for one customer in an hour are all filed', json_encode($said));
	check(BugReportIntake::unverifiedFrom("$network::1") === 0, 'and leave that network its own three');
}

section('Opening a reply clears its mark (B35)');
SupportThread::updateColumns((int)$thread->key, array('sth_unread_reply' => true));
SupportWidget::mark_read(new SupportThread((int)$thread->key, TRUE));
check(!(new SupportThread((int)$thread->key, TRUE))->get('sth_unread_reply'), 'the member reading it clears new reply');
unset($_SESSION['usr_user_id'], $_SESSION['loggedin']);

harness_finish();
