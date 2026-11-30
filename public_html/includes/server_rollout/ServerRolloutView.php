<?php
/**
 * ServerRolloutView - what a page shows for a brought server's run, before a
 * server is confirmed (specs/server_rollouts.md D4): the command, the code to
 * paste at its prompt, the copy for a provider's startup box, and each server
 * that has called with the code, with the short code it shows, to confirm or
 * refuse. Shared by every page that starts a rollout onto a brought server
 * (the mailbox Relay section, the Management Node page); the page names the
 * actions its own handler takes.
 *
 * @version 1.0
 */

class ServerRolloutView {

	/**
	 * @param ServerRollout $run    a brought run in waiting or confirming
	 * @param array         $actions confirm, refuse, new_command, cancel: the
	 *                               action names the page handles; the server's
	 *                               address is posted as brought_ip
	 * @param string        $what   what the confirmed server is handed, for the
	 *                               confirmation ("the relay setup")
	 */
	public static function broughtBox(ServerRollout $run, array $actions, string $what): string {
		$payload = (string)$run->get('sro_payload');
		$plane = rtrim((string)LibraryFunctions::get_absolute_url(), '/');
		$command = 'bash -c "$(curl -fsS \'' . $plane . '/api/v1/rollout/script?payload=' . $payload . '\')"';
		$code = $run->code();
		$out = '';
		if ((string)$run->get('sro_error') !== '') {
			$out .= '<p><strong>' . htmlspecialchars((string)$run->get('sro_error')) . '</strong></p>';
		}
		$out .= '<p>Run this as root on the server (a fresh Ubuntu 26.04 server with a public address of its own):</p>'
			. '<p>' . PublicPageBase::copy_field($command) . '</p>'
			. '<p class="text-muted small">If it prints nothing at all, this site was busy: wait a minute and run it again.</p>'
			. '<p>When it asks, paste this code. It works for two hours, once; keep it to yourself.</p>'
			. '<p>' . PublicPageBase::copy_field($code) . '</p>';
		$startup = ServerRolloutEndpoint::broughtScript($payload, $code);
		if ($startup !== '') {
			$out .= '<details style="margin-bottom:.75rem;"><summary class="small">Creating the server now? Paste this into your '
				. 'provider\'s "user data" or "startup script" box instead</summary>'
				. '<p class="small">It carries the code, so only you and the server should see it. It prints its short code to the '
				. 'server\'s console.</p><textarea readonly rows="8" style="width:100%;font-family:monospace;font-size:.8rem;">'
				. htmlspecialchars($startup) . '</textarea></details>';
		}
		$button = function (string $action, string $label, string $cls, string $confirm = '', string $confirm_label = '',
				array $hidden = array()) {
			$options = array('hidden' => array_merge(array('action' => $action), $hidden), 'class' => 'btn btn-sm ' . $cls);
			if ($confirm !== '') {
				$options['confirm'] = $confirm;
				$options['confirm_label'] = $confirm_label !== '' ? $confirm_label : $label;
				$options['confirm_style'] = 'primary';
			}
			return PublicPageBase::action_button($label, '', $options) . ' ';
		};
		$seen = array_reverse($run->seen());
		if (!$seen) {
			$out .= '<p>⏳ Waiting for the server to call with the code. <a href="">Refresh</a></p>';
		} else {
			$out .= '<p>These servers have called with the code. Confirm yours: it prints its short code where you ran the '
				. 'command (or on its console, when started from the startup box). <a href="">Refresh</a></p>'
				. '<table class="table" style="max-width:640px;"><thead><tr><th>Address</th><th>Shows the code</th><th></th></tr></thead><tbody>';
			foreach ($seen as $entry) {
				$ip = (string)($entry['ip'] ?? '');
				$match = (string)($entry['match'] ?? '');
				$out .= '<tr><td>' . htmlspecialchars($ip) . '</td><td><strong>' . htmlspecialchars($match !== '' ? $match : '—')
					. '</strong></td><td>'
					. $button($actions['confirm'], 'This is mine', 'btn-primary', 'Confirm the server at ' . $ip . ' showing '
						. ($match !== '' ? $match : 'no code') . '? It is handed ' . $what . '.', 'Confirm', array('brought_ip' => $ip))
					. $button($actions['refuse'], 'Not mine', 'btn-outline-danger',
						'This ends the code at once; you start again with a new command.', 'Not mine', array('brought_ip' => $ip))
					. '</td></tr>';
			}
			$out .= '</tbody></table>';
		}
		$out .= '<div style="display:flex;gap:.5rem;flex-wrap:wrap;">'
			. $button($actions['new_command'], 'Show a new command', 'btn-secondary',
				'A new code replaces this one, which stops working.', 'Show a new command')
			. $button($actions['cancel'], 'Cancel', 'btn-secondary') . '</div>';
		return $out;
	}
}
