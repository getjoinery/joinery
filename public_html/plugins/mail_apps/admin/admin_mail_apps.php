<?php
/** @joinery-admin class=restricted */
/**
 * Admin: Mail Apps — let members use Thunderbird and other mail programs.
 *
 * The Allow mail apps switch turns the mail gateway on for this site (ports
 * 993 and 465, TLS only) through the narrow root helper, and records the
 * setting members' Mail apps page reads. Health: whether the gateway answers
 * on both ports, whether its certificate covers this site's name, and — on
 * request — a round trip with a throwaway app password (sign in, open INBOX,
 * sign out, revoke).
 *
 * @version 1.8.0 - says when mail apps are to be turned on again after the compatibility check, with Leave them off
 * @version 1.7.0 - the switch is MailAppGateway::startChain(): the change runs in a background worker and this page
 *                  shows the step it is on; settle() holds what the page says to what the host does
 * @version 1.6.1 - status rows are text, or Markup built with format() and join()
 * @version 1.6.0 - in a container: the Mail name form (a name of its own under the web name, for a web name behind
 *                  Cloudflare); it takes effect at Allow, or Switch while mail apps are on
 * @version 1.5.0 - through a relay: the relay's own view (whether this server answers it on each port, what it last
 *                  refused and why), from the report the site already keeps
 * @version 1.4.0 - a site in a container uses the same switch (a request to its Docker host) and shows the host's answer
 * @version 1.3.0 - the switch is MailAppGateway::allow()/disallow(), recording the route; a Switch offer when the rule
 *                picks another name or route, a warning while a relay hides an address programs still reach directly,
 *                and the notice of a change KeepMailAppsReachable made without the admin
 * @version 1.2.0 - through a relay: allow obtains the certificate through the relay and sends the relay this
 *                server's address (a fragment push); disallow takes the address back
 * @version 1.1.0 - names the mail host name programs connect to; says why mail apps cannot be turned on
 * @version 1.0.0
 */
$session = SessionControl::get_instance();
$session->set_return();
$self = '/plugins/mail_apps/admin/admin_mail_apps';

$flash = function (string $text, string $title) use ($session) {
	$session->save_message(new DisplayMessage($text, $title, '/.*/', DisplayMessage::MESSAGE_ANNOUNCEMENT,
		DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, 'mailappsbox', TRUE));
};

$round_trip = null;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
	// Every action changes the host's mail gateway (root's helper, the relay, settings) or
	// mints an app password: restricted work.
	Access::demand('restricted:write', $session);
	$action = $_POST['action'] ?? '';
	if ($action === 'allow' || $action === 'disallow' || $action === 'switch') {
		// Switch is Allow again: on by the route and name the rule picks now,
		// recorded over the old ones (the helper replaces the site's entry; in a
		// container, the request to the host does).
		// The change runs in a background worker: its calls to the host can
		// wait behind whatever the server is doing.
		$run = MailAppGateway::startChain($action === 'disallow' ? 'disallow' : 'allow');
		$flash($run['message'], !$run['ok'] ? 'Nothing changed' : (!$run['done'] ? 'Under way'
			: ($action === 'disallow' ? 'Mail apps off' : ($action === 'switch' ? 'Switched' : 'Mail apps on'))));
		header('Location: ' . $self);
		exit;
	}
	if ($action === 'set_container_name' && MailAppGateway::inContainer()) {
		$set = MailAppGateway::setContainerMailName((string)($_POST['container_mail_name'] ?? ''));
		$flash($set['message'], $set['ok'] ? 'Mail name saved' : 'Nothing changed');
		header('Location: ' . $self);
		exit;
	}
	if ($action === 'dismiss_route_notice') {
		MailAppGateway::dismissRouteNotice();
		header('Location: ' . $self);
		exit;
	}
	if ($action === 'round_trip') {
		$round_trip = MailAppGateway::roundTrip((int)$session->get_user_id());
	}
}

// What this page says is what the host does: a change the server carried
// out after its page stopped waiting is recorded here.
MailAppGateway::settle();
$chain = MailAppGateway::chainRecord();
$enabled = (bool)Globalvars::get_instance()->get_setting('mail_apps_enabled');
$imap = MailAppGateway::listening(MailAppGateway::IMAP_PORT);
$smtp = MailAppGateway::listening(MailAppGateway::SUBMISSION_PORT);
$cert = $imap ? MailAppGateway::certificate(MailAppGateway::IMAP_PORT) : null;
$tz = $session->get_timezone();
$esc = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_HTML5); };

$page = new AdminPage();
$page->admin_header(array(
	'menu-id'        => 'mail-apps',
	'page_title'     => 'Mail Apps',
	'readable_title' => 'Mail Apps',
	'breadcrumbs'    => array('Mail Apps' => ''),
	'session'        => $session,
));

echo '<p>Members can read and send their mail from Thunderbird, Apple Mail or any IMAP and SMTP program, signing in '
	. 'with an app password they make on their <a href="/profile/mail_apps">Mail apps</a> page. A small program on this '
	. 'server, the mail gateway, holds those programs\' connections on ports 993 and 465 (TLS only) and reaches mail only '
	. 'through this site, as the member. Private mailboxes work while the member\'s vault is unlocked on the website; '
	. 'Fortress mailboxes are not offered.</p>';

$why_not = MailAppGateway::cannotTurnOn();
$state = array(
	'Allowed'          => $enabled ? 'Yes' : 'No',
	'Programs connect to' => ($enabled || MailAppGateway::mailHostname() !== null)
		? Markup::format('<code>%s</code>', MailAppGateway::servedName())
		: 'No mail host name is set',
	'IMAP (993)'       => $imap ? 'Answering' : 'Not answering',
	'Submission (465)' => $smtp ? 'Answering' : 'Not answering',
);
if ($cert !== null) {
	$state['Certificate'] = ($cert['error'] !== null && !$cert['covers']) ? $cert['error']
		: Markup::join(array(
			$cert['covers'] ? 'Covers this name' : Markup::of('<strong>Does not cover this name</strong>'),
			$cert['error'] !== null ? Markup::format(' — <strong>%s</strong>', $cert['error']) : '',
			$cert['expires'] ? ', valid until ' . LibraryFunctions::convert_time(gmdate('Y-m-d H:i:s', $cert['expires']), 'UTC', $tz, 'M j, Y') : '',
		));
}
$relay_report = MailAppGateway::relayReport();
if ($relay_report !== null) {
	$at = function ($t) use ($tz) {
		return LibraryFunctions::convert_time(gmdate('Y-m-d H:i:s', $t), 'UTC', $tz, 'M j, g:i a');
	};
	$labels = array('993' => 'IMAP (993)', '465' => 'Submission (465)');
	if ($relay_report['reaches'] === null) {
		$state['The relay reaches this server'] = 'Not checked yet: the relay checks each minute while mail apps are on'
			. ' (relay 3.12 and later)';
	} else {
		$lines = array();
		$blocked = false;
		foreach ($labels as $role => $label) {
			if (!isset($relay_report['reaches'][$role])) {
				continue;
			}
			$r = $relay_report['reaches'][$role];
			if ($r['answers']) {
				$lines[] = $label . ': yes, on port ' . $r['port'];
			} else {
				$blocked = true;
				$lines[] = Markup::format('<strong>%s: no answer on port %d</strong>', $label, $r['port']);
			}
		}
		$state['The relay reaches this server'] = Markup::join(array(
			Markup::join($lines, Markup::of('<br>')),
			$relay_report['checked'] !== null ? Markup::format('<br><small>Checked by the relay %s</small>', $at($relay_report['checked'])) : '',
			$blocked ? Markup::format('<br>%s', 'Programs cannot use that port through the relay. The mail gateway here is not listening on '
				. 'the port the relay dials, or this server\'s firewall does not let the relay in. Stopping and allowing mail '
				. 'apps again sets both.') : '',
		));
	}
	$passed = array($relay_report['passed_1h'] . ' passed through, ' . $relay_report['refused_1h'] . ' refused in the last hour');
	if ($relay_report['last_refusal'] !== null) {
		$passed[] = Markup::format('<br>Last refused: %s%s', $relay_report['last_refusal'],
			$relay_report['last_refusal_time'] !== null ? ' (' . $at($relay_report['last_refusal_time']) . ')' : '');
	}
	if ($relay_report['report_time'] !== null) {
		$passed[] = Markup::format('<br><small>As the relay reported it %s</small>', $at($relay_report['report_time']));
	}
	$state['Connections at the relay'] = Markup::join($passed);
}
if (MailAppGateway::inContainer()) {
	$state['Where it runs'] = 'On this site\'s server (its Docker host), which applies a change within a minute';
	$answer = MailAppGateway::hostAnswer();
	$when = ($answer !== null && $answer['time'] !== null)
		? ' (' . LibraryFunctions::convert_time(gmdate('Y-m-d H:i:s', $answer['time']), 'UTC', $tz, 'M j, g:i a') . ')' : '';
	$state['The server\'s answer'] = $answer === null ? ($enabled ? 'None yet' : 'None')
		: ($answer['state'] === 'on' ? Markup::format('Serving <code>%s</code>%s', (string)$answer['name'], $when)
			: ($answer['state'] === 'off' ? 'Not serving this site' . $when
				: Markup::format('<strong>Could not serve it:</strong> %s%s', (string)$answer['error'], $when)));
} elseif (!MailAppGateway::helperInstalled()) {
	$state['Gateway installed'] = 'Not yet — the host installer puts it in place within minutes of the plugin being switched on';
}

if ($chain !== null && $chain['state'] !== 'done') {
	$what = $chain['action'] === 'allow' ? 'Turning mail apps on' : 'Turning mail apps off';
	$since = ' (' . LibraryFunctions::convert_time(gmdate('Y-m-d H:i:s', (int)$chain['time']), 'UTC', $tz, 'M j, g:i a') . ')';
	if ($chain['state'] === 'running') {
		$state['A change is under way'] = Markup::format('%s: %s%s. Reload this page to see it move on.', $what, lcfirst((string)$chain['step']), $since);
	} elseif ($chain['state'] === 'failed') {
		$state['The last change'] = Markup::format('<strong>%s did not finish</strong>%s: %s', $what, $since, (string)$chain['message']);
	} elseif (($chain['action'] === 'allow') !== $enabled) {
		// Stopped, and the server did not end up where the change was going.
		$state['The last change'] = Markup::format('<strong>%s was cut short</strong> at "%s"%s, by a restart of the web server\'s PHP. '
			. 'If the server had already been asked, it finishes the step by itself and this page will show it; otherwise press the button again.',
			$what, lcfirst((string)$chain['step']), $since);
	}
}

$page->tableheader(array('', ''), array('title' => 'Status'));
foreach ($state as $label => $value) {
	$page->disprow(array($label, $value));
}
$page->endtable();

$notice = MailAppGateway::routeNotice();
if ($notice !== null) {
	echo '<p><strong>Changed without you on '
		. $esc(LibraryFunctions::convert_time($notice['time'], 'UTC', $tz, 'M j, Y g:i a')) . ':</strong> '
		. $esc($notice['text']) . ' '
		. AdminPage::action_button('Got it', $self, array('hidden' => array('action' => 'dismiss_route_notice'))) . '</p>';
}
$route_state = MailAppGateway::routeState();
if ($route_state !== null && $route_state['state'] === 'offer') {
	$to = $route_state['name'];
	$why = $route_state['preferred'] !== $route_state['route']
		? ($route_state['preferred'] === MailAppGateway::ROUTE_RELAY
			? 'Mail now arrives through a relay of this site\'s own, which can pass mail programs through and keep this '
				. 'server\'s address hidden. Until you switch, <code>' . $esc($route_state['served']) . '</code> keeps the '
				. 'address public (the Mailbox setup page\'s hidden-address check fails on it too).'
			: 'Mail no longer arrives through the relay programs connect through.')
		: 'The mail host name has changed.';
	echo '<p><strong>Mail programs could connect a better way.</strong> ' . $why . ' Programs connect to <code>'
		. $esc($route_state['served']) . '</code> now; after a switch they connect to <code>' . $esc((string)$to)
		. '</code>. Each member must then change the server name in their mail program. Nothing changes until you switch. '
		. AdminPage::action_button('Switch to ' . $to, $self, array('hidden' => array('action' => 'switch'),
			'confirm' => 'Switch mail programs to ' . $to . '? Every member\'s mail program stops connecting until they '
				. 'change its server name to ' . $to . '.')) . '</p>';
} elseif ($route_state !== null && $route_state['state'] === 'exposed') {
	echo '<p><strong>This server\'s address is public.</strong> Mail now arrives through a relay, but programs still '
		. 'connect straight to <code>' . $esc($route_state['served']) . '</code>, which points at this server. The relay '
		. 'cannot pass them through: ' . $esc((string)$route_state['reason'])
		. ' Stop allowing mail apps to keep the address hidden.</p>';
} elseif ($route_state !== null && $route_state['state'] === 'gone') {
	echo '<p><strong>The relay programs connect through is gone.</strong> Within the hour mail apps are turned on by '
		. 'the way that works now, or off when nothing can carry them, and this page will say which.</p>';
}
if (!$enabled && ($chain === null || $chain['state'] !== 'running') && MailAppGateway::toPutBack() !== null) {
	echo '<p><strong>Mail apps are being turned on again.</strong> They were on when this site switched the plugin off for a while. '
		. 'It tries now and once an hour. '
		. AdminPage::action_button('Leave them off', $self, array('hidden' => array('action' => 'disallow'))) . '</p>';
}
if ($why_not !== null && !$enabled) {
	echo '<p><strong>Not available here yet:</strong> ' . $esc($why_not) . '</p>';
}
if ($chain !== null && $chain['state'] === 'running') {
	echo '<p>The buttons return when the change under way has finished.</p>';
} elseif ($enabled || $why_not === null) {
	echo '<p>';
	echo $enabled
		? AdminPage::action_button('Stop allowing mail apps', $self, array('hidden' => array('action' => 'disallow'),
			'confirm' => 'Stop allowing mail apps? Every member\'s mail program stops getting mail at once.'))
		: AdminPage::action_button('Allow mail apps', $self, array('hidden' => array('action' => 'allow')));
	if ($enabled && $imap) {
		echo ' ' . AdminPage::action_button('Run a round trip', $self, array('hidden' => array('action' => 'round_trip')));
	}
	echo '</p>';
}

if (MailAppGateway::inContainer()) {
	$base = MailAppGateway::containerNameBase();
	echo '<h3>Mail name</h3><p>Mail programs connect to this site\'s web name, <code>' . $esc(MailAppGateway::hostname())
		. '</code>, unless you give them a name of their own here. Do that when the web name goes through Cloudflare, which '
		. 'carries web pages only: use a name under it, such as <code>mail.' . $esc($base) . '</code>, pointing straight at '
		. 'this site\'s server (DNS only). The server gets its certificate when mail apps are allowed. A change takes '
		. 'effect at Allow, or with Switch while mail apps are on.</p>';
	$formwriter = $page->getFormWriter('mail_name_form', array('action' => $self));
	echo $formwriter->begin_form();
	$formwriter->hiddeninput('action', '', array('value' => 'set_container_name'));
	$formwriter->textinput('container_mail_name', 'Mail name', array(
		'value'       => (string)MailAppGateway::containerMailName(),
		'placeholder' => 'mail.' . $base,
		'helptext'    => 'Empty: the web name.',
	));
	$formwriter->submitbutton('save_mail_name', 'Save mail name');
	echo $formwriter->end_form();
}

if ($round_trip !== null) {
	echo '<h3>Round trip</h3><ul>';
	foreach ($round_trip['steps'] as $step) {
		echo '<li>' . $esc($step) . '</li>';
	}
	echo '</ul>';
	echo $round_trip['ok'] ? '<p><strong>Passed.</strong></p>' : '<p><strong>Failed:</strong> ' . $esc($round_trip['error']) . '</p>';
}

$page->admin_footer();
?>
