<?php
/**
 * Setup wizard step: Secure connection. Included by views/setup.php with
 * $page, $page_vars, $viewer, $settings, $next_key in scope.
 *
 * Entirely server-rendered from $page_vars['https_diagnosis'] (setup_logic
 * runs setup_https_diagnose() whenever this panel is about to render). The
 * "Check again" button just reloads this page — every render re-runs the
 * checks fresh. No page JavaScript and no API call on purpose: this page is
 * only ever seen over plain HTTP, which the API face correctly refuses.
 *
 * Wording rule for this page: the reader may not know what HTTPS, DNS, or an
 * API is. Plain words only; the one term of art allowed is "A record", named
 * because that is the label they must find at their registrar.
 *
 * @version 1.7 - adding the record by hand names the host the domain is at, not a provider only chosen
 * @version 1.6
 * @changelog 1.6 - A name that also points at another server, and the last certificate attempt's own reason (a
 *                  firewall, a rate limit), are said when the name points here (setup_https_findings); a site
 *                  that belongs at another name is moved there with manage_domain.sh, named with this site's own
 * @changelog 1.5 - The add-it-yourself lines send the owner to where the domain's DNS is managed, not where it is
 *                  registered: the two differ when DNS is hosted elsewhere (a mail host's DNS, for one)
 * @changelog 1.4 - Once the connection is secure the step shows only the optional IPv6 record (AAAA), with
 *   the publish box where the domain's DNS host has a driver.
 * @version 1.3
 * @changelog 1.3 - The DNS publish box mounts here for the site's own address
 *   record, so a domain whose DNS host has a driver gets the record written
 *   by the wizard rather than typed; a name that already answers from
 *   another server is said plainly and the write is withheld.
 * @changelog 1.2 - Every render stamps "Checked just now, at {time}" so
 *   pressing "Check again" visibly registers even when nothing changed; the
 *   address-connected-but-not-armed state says what is actually missing (the
 *   server's own security setup) instead of a vague "finish this".
 * @changelog 1.1 - Server-rendered from the shared diagnosis instead of
 *   calling the API from the page (426 over plain HTTP); manual-command
 *   section removed; wording rewritten to be jargon-free.
 */

$d = $page_vars['https_diagnosis'] ?? null;

// Done: the connection is secure. What is left is optional — the IPv6
// record, when this server has an IPv6 address the name does not answer with.
if (LibraryFunctions::isSecure()) {
	if (is_array($d) && function_exists('setup_https_ipv6_plan') && setup_https_ipv6_plan($d) !== null) {
		$ipv6_box = $page_vars['https_ipv6_box'] ?? null;
		echo '<div class="jy-fieldset"><h4>Optional: reach your site over IPv6</h4>'
			. '<p>Your site works without this. This server also has an IPv6 address, '
			. '<strong>' . htmlspecialchars((string)$d['server_ip6']) . '</strong>, and '
			. htmlspecialchars((string)$d['domain']) . ' does not name it yet. Adding it lets visitors whose '
			. 'internet uses the newer IPv6 addresses reach your site directly.</p>';
		if (is_array($ipv6_box) && !empty($ipv6_box['provider_label'])) {
			require_once(PathHelper::getIncludePath('includes/dns/dns_publish_box.php'));
			dns_publish_box_render($page, $ipv6_box, 'Add the IPv6 record at ' . $ipv6_box['provider_label'] . ' for me');
			echo '<p><strong>Or add it yourself:</strong> ';
		} else {
			echo '<p>';
		}
		echo 'where your web address\'s DNS is managed, add an <strong>AAAA record</strong> for <strong>'
			. htmlspecialchars((string)$d['domain']) . '</strong> pointing at <strong>'
			. htmlspecialchars((string)$d['server_ip6']) . '</strong>.</p></div>';
	}
	return;
}
?>

	<div class="jy-fieldset">
		<h4>Where things stand</h4>
<?php if (!is_array($d)) { ?>
		<p class="jy-muted">The check couldn't run — reload the page to try again.</p>
<?php } elseif (empty($d['applicable'])) { ?>
		<p>This site doesn't have a real web address yet (it answers on
			<strong><?php echo htmlspecialchars($d['domain'] !== '' ? $d['domain'] : 'localhost'); ?></strong>),
			so a secure connection isn't possible. Point a web address at this server first.</p>
<?php } else {
		$points_at = implode(', ', array_merge((array)$d['dns_a'], (array)$d['dns_aaaa']));
		$server_ip = $d['server_ip4'] !== '' ? $d['server_ip4'] : $d['server_ip6'];
?>
<?php if (!empty($d['https_ready'])) { ?>
		<p><strong>Good news — the secure version of your site is ready.</strong>
			You're just not on it yet. Use the button below to switch over; you'll see a
			padlock in your browser's address bar, and everything you type from then on is
			protected. The site takes care of renewing its own security from here — you
			won't need to think about this again.</p>
		<div class="jy-mt-2">
			<a class="btn btn-primary" href="https://<?php echo htmlspecialchars($d['domain']); ?>/setup?step=https">Switch to the secure site &rarr;</a>
		</div>
<?php } else { ?>
		<ul>
			<li>Your web address: <strong><?php echo htmlspecialchars($d['domain']); ?></strong></li>
			<li>This server: <strong><?php echo htmlspecialchars($server_ip !== '' ? $server_ip : 'could not be determined'); ?></strong></li>
			<li>Your web address currently points to: <strong><?php echo htmlspecialchars($points_at !== '' ? $points_at : 'nothing yet'); ?></strong></li>
		</ul>
<?php if (empty($d['dns_match'])) { ?>
<?php if ($server_ip !== '' && !empty($d['points_elsewhere'])) { ?>
		<p><strong><?php echo htmlspecialchars($d['domain']); ?> already points somewhere else</strong> —
			at <?php echo htmlspecialchars($points_at); ?>. Something is being served there today, and
			pointing the name at this server (<?php echo htmlspecialchars($server_ip); ?>) would replace it.
			If that is a website you are keeping, this server wants a name of its own, such as
			<strong>home.<?php echo htmlspecialchars($d['domain']); ?></strong>: add an <strong>A record</strong>
			for that name pointing at <?php echo htmlspecialchars($server_ip); ?>, then whoever manages the
			server moves the site to it in the server's console:
			<code>sudo <?php echo htmlspecialchars(dirname(PathHelper::getBasePath())); ?>/maintenance_scripts/sysadmin_tools/manage_domain.sh set <?php echo htmlspecialchars(basename(dirname(PathHelper::getBasePath()))); ?> home.<?php echo htmlspecialchars($d['domain']); ?></code>.
			If it is something you are done with, sign in wherever the
			name's DNS is managed and change its <strong>A record</strong> to
			<strong><?php echo htmlspecialchars($server_ip); ?></strong>.</p>
<?php } elseif ($server_ip !== '') { ?>
		<p><strong>Your web address isn't connected to this server yet.</strong>
			<?php echo htmlspecialchars($d['domain']); ?> needs to point at
			<strong><?php echo htmlspecialchars($server_ip); ?></strong> — the setting is called the
			<strong>A record</strong>.</p>
<?php
		$https_box = $page_vars['https_dns_box'] ?? null;
		if (is_array($https_box) && !empty($https_box['provider_label'])) {
			// The domain's DNS host has a driver: the wizard can add the record
			// itself. What it would write is shown first; the credential is
			// asked for only at the write and lives for that one request.
			require_once(PathHelper::getIncludePath('includes/dns/dns_publish_box.php'));
			dns_publish_box_render($page, $https_box, 'Add the record at ' . $https_box['provider_label'] . ' for me');
			echo '<p><strong>Or add it yourself:</strong> sign in '
				. ($https_box['detected_label'] !== '' ? 'at ' . htmlspecialchars($https_box['detected_label'])
					: 'where your web address\'s DNS is managed')
				. ', open ' . htmlspecialchars($d['domain']) . ', and add an <strong>A record</strong> pointing at <strong>'
				. htmlspecialchars($server_ip) . '</strong>.</p>';
		} else {
			echo '<p>Sign in where your web address\'s DNS is managed (usually where you bought it: GoDaddy, Namecheap, '
				. 'Cloudflare, and so on), find its DNS settings, and add an <strong>A record</strong> for <strong>' . htmlspecialchars($d['domain'])
				. '</strong> pointing at <strong>' . htmlspecialchars($server_ip) . '</strong>.</p>';
		}
?>
		<p>That change can take anywhere from a few minutes to a few hours to take effect.
<?php if (!empty($d['retry_armed'])) { ?>
			Once it does, this server switches the secure connection on all by itself —
			press "Check again" whenever you like to see where things are.</p>
<?php } else { ?>
			Once it does, whoever manages this server needs to switch the secure
			connection on — then press "Check again" here.</p>
<?php } ?>
<?php } else { ?>
		<p><strong>This server couldn't work out its own public address</strong> —
			it may not be able to reach the internet right now. Try "Check again" in a
			few minutes; if this keeps happening, whoever manages the server should
			take a look.</p>
<?php } ?>
<?php } elseif (array_filter(setup_https_findings($d), function ($x) { return $x['kind'] === 'problem'; })) { ?>
		<p><strong>Your web address points at this server, but something is in the way:</strong></p>
		<ul>
<?php foreach (setup_https_findings($d) as $x) { if ($x['kind'] !== 'problem') { continue; } ?>
			<li><?php echo htmlspecialchars($x['text']); ?></li>
<?php } ?>
		</ul>
		<p>The server tries again every five minutes; press "Check again" once it is fixed.</p>
<?php } elseif (!empty($d['retry_armed'])) { ?>
		<p><strong>Almost there — your web address points at this server.</strong>
			The server is switching the secure connection on by itself; that usually takes
			about five minutes. Give it a little while, then press "Check again".</p>
<?php } else { ?>
		<p><strong>Your web address is connected — that part is done.</strong>
			What's missing is the server's own security setup, which it would normally
			run by itself; on this server the automatic setup isn't turned on. Whoever
			set up the server can run it in one step — the <code>setup_ssl</code> script
			that came with the server — and this page will show the change.</p>
<?php } ?>
<?php } ?>
		<p class="jy-muted">Checked just now, at
			<?php echo htmlspecialchars(LibraryFunctions::convert_time(gmdate('Y-m-d H:i:s'), 'UTC', SessionControl::get_instance()->get_timezone(), 'g:i:s a')); ?>.
			Pressing "Check again" runs a fresh check.</p>
<?php } ?>
		<form method="GET" action="/setup" class="jy-mt-2">
			<input type="hidden" name="step" value="https">
			<button type="submit" class="btn btn-secondary">Check again</button>
		</form>
	</div>

	<form method="POST" action="/setup" class="jy-mt-3">
		<input type="hidden" name="action" value="decline_step">
		<input type="hidden" name="step_key" value="https">
		<button type="submit" class="btn btn-link jy-muted">Keep going without a secure connection</button>
	</form>
