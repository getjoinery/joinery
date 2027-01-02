<?php
/**
 * Renderer for the DNS relocation flow (specs/wizard_dns_relocation.md Part 3).
 *
 * Mounted wherever a gated DNS host leaves an operator with no automatic path:
 * the setup wizard's sending step and the shared publish box. The caller says
 * where the POST goes ('form_action' + 'hidden'); everything else — the target
 * choice, the credential fields with their guides, the seeded handover with
 * the nameserver list, the copied-records honesty table — renders the same on
 * every surface.
 *
 * Faces, chosen by what the caller hands in as 'result' (a DnsRelocation::seed
 * outcome stashed for one render, per the wizard's session-notice pattern):
 *   none    the offer: pick a destination, paste its credential, press go.
 *   error   what went wrong, with the form open to try again.
 *   success the handover: the zone is seeded and waiting; here are the
 *           nameservers to enter at the registrar, here is exactly what was
 *           copied, and here is why a subdomain we could not guess is not in
 *           that list.
 *
 * @version 1.6 - dns_relocation_stop_render(): a move begun for a name that is part of a domain
 * @version 1.5 - the host picker's script is assets/js/dns-boxes.js (no inline script)
 * @version 1.4 - the could-not-copy caveat is an always-visible amber notice on
 *                the handover, no longer folded inside the copied-records
 *                details; the reassurance line claims only what was copied
 * @version 1.3 - the handover no longer claims the nameserver change happens
 *                at the source DNS host; the per-registrar help line says where
 * @version 1.2 - a single destination asks nothing: no dropdown (hidden
 *                target field), notes folded into the credential guide's
 *                caution, no footer paragraph, and the button names the host
 * @version 1.1 - 'only' narrows the destination offer for a mount that has
 *                already named it; a single target renders preselected
 * @version 1.0
 */

require_once(PathHelper::getIncludePath('includes/dns/DnsRelocation.php'));

/**
 * @param object $page Anything with getFormWriter() — PublicPage or AdminPage.
 * @param array  $vars 'domain', 'source_key', 'source_label', 'form_action',
 *                     'hidden' (name => value routing fields),
 *                     'result' (seed outcome + target/target_label, or null),
 *                     'recheck_hint' (how this surface re-checks delegation).
 */
function dns_relocation_render($page, array $vars): void {
	$domain  = (string)($vars['domain'] ?? '');
	$targets = DnsRelocation::targets();
	// A mount that has already named the destination ("move to Linode")
	// narrows the offer to it; a single target is preselected by the form.
	$only = (array)($vars['only'] ?? array());
	if ($only) {
		$targets = array_intersect_key($targets, array_flip($only));
	}
	if ($domain === '' || !$targets) {
		return;
	}
	$source_label = (string)($vars['source_label'] ?? 'your current DNS host');
	$result = is_array($vars['result'] ?? null) ? $vars['result'] : null;
	$moved  = ($result !== null && ($result['error'] ?? '') === '');

	echo '<div class="jy-ui">';

	if ($result !== null && !$moved) {
		echo '<div class="jy-alert jy-alert-error">' . htmlspecialchars((string)$result['error']) . '</div>';
	}

	if ($moved) {
		$target_label = (string)($result['target_label'] ?? 'the new host');
		echo '<div class="jy-callout jy-callout-info">';
		echo '<div class="jy-callout-title">Your DNS is set up and waiting at ' . htmlspecialchars($target_label) . '</div>';
		if (($result['summary'] ?? '') !== '') {
			echo '<p>' . htmlspecialchars((string)$result['summary']) . '</p>';
		}
		echo '<p>One step remains: change the domain\'s nameservers to these.</p>';
		echo '<p style="margin:8px 0">';
		foreach ((array)$result['nameservers'] as $ns) {
			echo '<code style="display:inline-block; margin:2px 6px 2px 0; padding:2px 8px">'
				. htmlspecialchars((string)$ns) . '</code>';
		}
		echo '</p>';
		echo '<p>' . htmlspecialchars(DnsRelocation::registrarNameserverHelp((string)($vars['source_key'] ?? ''))) . '</p>';
		echo '<p class="jy-muted">Everything the domain publicly answers today was copied to '
			. htmlspecialchars($target_label) . ' first, so what it already does keeps working through '
			. 'the change. The switch usually reaches the internet within an hour, sometimes a day; '
			. htmlspecialchars((string)($vars['recheck_hint'] ?? 'check back here'))
			. ' and this page will pick it up.</p>';
		echo '</div>';

		// The one thing the copy cannot promise, said in the open — not folded
		// away — because the fix has to happen before the nameserver change.
		echo '<div style="background:#fffaeb; border:1px solid #fec84b; border-radius:8px; '
			. 'padding:10px 14px; margin:8px 0">'
			. '<strong>One check before you switch:</strong> DNS does not let anyone list a domain\'s '
			. 'records from outside, so only well-known names could be copied. A name we could not guess '
			. '— a subdomain like <code>shop.' . htmlspecialchars($domain) . '</code>, or an SRV record — '
			. 'did <strong>not</strong> carry over. If this domain has any, add them at '
			. htmlspecialchars($target_label) . ' before changing the nameservers.</div>';

		// Exactly what carried over.
		echo '<details class="jy-mt-2"><summary>What was copied to ' . htmlspecialchars($target_label) . '</summary>';
		if (!empty($result['copied'])) {
			echo '<div style="overflow-x:auto"><table class="jy-table">'
				. '<tr><th>Type</th><th>Name</th><th>Value</th></tr>';
			foreach ((array)$result['copied'] as $row) {
				echo '<tr><td>' . htmlspecialchars((string)$row['type']) . '</td>'
					. '<td><code>' . htmlspecialchars((string)$row['name']) . '</code></td>'
					. '<td><code style="word-break:break-all">' . htmlspecialchars((string)$row['value']) . '</code></td></tr>';
			}
			echo '</table></div>';
		} else {
			echo '<p class="jy-muted">Nothing was visible to copy — the records this site needs were '
				. 'still created.</p>';
		}
		echo '<p class="jy-muted">This is everything the domain answers publicly at the names we could '
			. 'guess, plus the records this site needs.</p>';
		echo '</details>';

		echo '<details class="jy-mt-2"><summary>Run the setup again</summary>';
	}

	dns_relocation_form($page, $vars, $targets, $domain);

	if ($moved) {
		echo '</details>';
	}
	echo '</div>';
}

/**
 * A move that was begun for a name that is part of a domain: whatever state it
 * is in, the nameservers of that domain must stay as they are, or go back. It
 * shows until the operator says it is settled.
 *
 * @param string $domain The name the move was begun for.
 * @param array  $vars   'target_label', 'form_action', 'hidden' (what the button posts).
 */
function dns_relocation_stop_render(string $domain, array $vars): void {
	$parent = DnsRelocation::parentDomain($domain);
	if ($parent === '') {
		return;
	}
	$parent_html = htmlspecialchars($parent);
	echo '<div class="jy-ui"><div class="jy-alert jy-alert-error" data-dns-move-stop="1">'
		. '<p><strong>Do not change the nameservers of ' . $parent_html . '.</strong> '
		. 'A DNS move was begun here for ' . htmlspecialchars($domain) . ', which is part of ' . $parent_html . '. '
		. htmlspecialchars((string)($vars['target_label'] ?? 'The new host')) . ' holds no records for '
		. $parent_html . ' itself, so its website and mail would stop.</p>'
		. '<p>If you already changed them, set them back to the ones you had: your registrar\'s own, '
		. 'unless you used another DNS host (at Namecheap: Domain List, Manage, Nameservers, Namecheap BasicDNS). '
		. 'Then add this site\'s records by hand where the DNS of ' . $parent_html . ' lives.</p>'
		. '<form method="POST" action="' . htmlspecialchars((string)($vars['form_action'] ?? '')) . '">';
	foreach ((array)($vars['hidden'] ?? array()) as $name => $value) {
		echo '<input type="hidden" name="' . htmlspecialchars((string)$name) . '" value="'
			. htmlspecialchars((string)$value) . '">';
	}
	echo '<button type="submit" class="btn btn-secondary">The nameservers of ' . $parent_html
		. ' are as they were</button></form></div></div>';
}

/**
 * The destination and its credential, posted to wherever the mount says.
 *
 * A mount that already named the destination (the wizard's "move to Linode"
 * radio) renders no question at all: the target rides as a hidden field and
 * the form is one credential and one button. Notes and instructions live in
 * the field's "How do I do this?" modal, never as paragraphs over the form.
 */
function dns_relocation_form($page, array $vars, array $targets, string $domain): void {
	$single = count($targets) === 1 ? (string)array_key_first($targets) : '';

	$form = $page->getFormWriter('dns-relocation', array(
		'action' => (string)($vars['form_action'] ?? ''), 'method' => 'POST'));
	$form->begin_form();
	foreach ((array)($vars['hidden'] ?? array()) as $name => $value) {
		$form->hiddeninput($name, '', array('value' => (string)$value));
	}
	if ($single !== '') {
		$form->hiddeninput('dns_move_target', '', array('value' => $single));
	} else {
		$options = array();
		foreach ($targets as $key => $class) {
			$precondition = ($key === 'linode') ? 'free with any active Linode service'
				: (($key === 'cloudflare') ? 'free for anyone' : '');
			$options[$key] = $class::getLabel() . ($precondition !== '' ? ' — ' . $precondition : '');
		}
		$form->dropinput('dns_move_target', 'Where should your DNS live?', array(
			'options' => $options,
			'empty_option' => 'Choose…',
			'value' => '',
		));
	}
	foreach ($targets as $key => $class) {
		echo '<div class="dns-move-cred' . ($single === $key ? '' : ' d-none')
			. '" data-move-target="' . htmlspecialchars($key) . '">';
		// What must be true at this vendor rides as the guide's caution: the
		// Cloudflare zone that has to exist first, or Linode's active-service
		// requirement.
		$note = ($key === 'cloudflare')
			? 'First add ' . $domain . ' as a site in your Cloudflare account — the free plan is fine; '
				. 'that creates the zone this fills and shows your two nameservers.'
			: $class::prerequisiteNote();
		$guide = $class::credentialGuide();
		if ($note !== '' && is_array($guide)) {
			$guide['caution'] = trim($note . ' ' . (string)($guide['caution'] ?? ''));
		}
		foreach ($class::credentialFields() as $field => $spec) {
			if ($field === 'session_token' || $field === 'client_ip') { continue; }
			$opts = array(
				'autocomplete' => 'off',
				'help_modal' => $guide,
			);
			$guide = null;
			if (!empty($spec['secret'])) {
				$form->passwordinput('move_cred_' . $field, $spec['label'] ?? $field, $opts);
			} else {
				$form->textinput('move_cred_' . $field, $spec['label'] ?? $field, $opts);
			}
		}
		echo '</div>';
	}
	echo '<div class="jy-mt-2">';
	$form->submitbutton('btn_dns_move', 'Set up my DNS at '
		. ($single !== '' ? $targets[$single]::getLabel() : 'the new host'),
		array('class' => 'btn btn-primary'));
	echo '</div>';
	$form->end_form();
	// assets/js/dns-boxes.js shows the chosen host's credential fields
	if (!defined('JY_DNS_BOXES_JS')) {   // one tag, whichever box asks first
		define('JY_DNS_BOXES_JS', true);
		echo '<script defer src="/assets/js/dns-boxes.js?v='
			. (@filemtime(PathHelper::getIncludePath('assets/js/dns-boxes.js')) ?: '1') . '"></script>';
	}
}
