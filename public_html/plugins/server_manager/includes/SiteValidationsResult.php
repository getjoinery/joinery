<?php
/**
 * SiteValidationsResult — a site_validations job's answer, as this management
 * node keeps it and shows it (specs/site_validations_report.md WP4).
 *
 * The node holds every word to its release's declared lists before it sends
 * it (SiteValidations::run()). Here every word is held to a shape only: ids
 * and reasons are lower-case words with dots, colons, dashes and underscores,
 * detail words the same with capitals (a task class name), each at most 64
 * characters; at most 64 checks and 64 detail words a check; a status one of
 * four. A row off that shape is dropped, not repaired, and counted
 * (dropped), so the card says a check could not be read rather than losing
 * it. This node does not carry each release's word lists.
 *
 * @version 1.1 - rows dropped for their shape are counted and shown (reviewer2 R20)
 * @version 1.0
 */
class SiteValidationsResult {

	const ID_SHAPE = '/^[a-z0-9._:-]{1,64}$/';
	const DETAIL_SHAPE = '/^[A-Za-z0-9._:-]{1,64}$/';
	const STATUSES = array('pass', 'warn', 'fail', 'skip');
	const MAX_CHECKS = 64;
	const MAX_DETAIL = 64;

	/** The settings page that owns each check, by the id's first word. */
	const PAGES = array(
		'stripe'   => 'Payment Settings',
		'paypal'   => 'Payment Settings',
		'email'    => 'Email Settings',
		'composer' => 'General Settings',
		'hosting'  => 'Provisioning Setup',
	);

	/**
	 * The kept answer from a job's output text: read (false when no
	 * VALIDATIONS= line was found), version, and checks, failures first.
	 * Pure.
	 */
	public static function from_output(string $text): array {
		$answer = null;
		foreach (array_reverse(preg_split('/\r?\n/', $text)) as $line) {
			$line = trim($line);
			if (strpos($line, 'VALIDATIONS=') !== 0) {
				continue;
			}
			$decoded = json_decode(substr($line, strlen('VALIDATIONS=')), true);
			if (is_array($decoded)) {
				$answer = $decoded;
				break;
			}
		}
		return self::sanitise($answer);
	}

	/** The kept answer from a decoded one. Pure. */
	public static function sanitise($answer): array {
		if (!is_array($answer) || !is_array($answer['checks'] ?? null)) {
			return array('read' => false, 'version' => null, 'checks' => array(), 'dropped' => 0);
		}
		$checks = array();
		$all = array_values($answer['checks']);
		$dropped = max(0, count($all) - self::MAX_CHECKS);
		foreach (array_slice($all, 0, self::MAX_CHECKS) as $row) {
			if (!is_array($row)) {
				$dropped++;
				continue;
			}
			$id = $row['id'] ?? null;
			$status = $row['status'] ?? null;
			$reason = $row['reason'] ?? null;
			if (!is_string($id) || !preg_match(self::ID_SHAPE, $id)
					|| !is_string($status) || !in_array($status, self::STATUSES, true)
					|| !is_string($reason) || !preg_match(self::ID_SHAPE, $reason)) {
				$dropped++;
				continue;
			}
			$detail = array();
			foreach (array_slice(is_array($row['detail'] ?? null) ? array_values($row['detail']) : array(), 0, self::MAX_DETAIL) as $word) {
				if (is_string($word) && preg_match(self::DETAIL_SHAPE, $word)) {
					$detail[] = $word;
				}
			}
			$checks[] = array('id' => $id, 'status' => $status, 'reason' => $reason, 'detail' => $detail);
		}
		// Failures first, then warnings, then the rest in the node's order.
		$rank = array('fail' => 0, 'warn' => 1, 'pass' => 2, 'skip' => 2);
		$order = array_keys($checks);
		usort($order, function ($a, $b) use ($checks, $rank) {
			return array($rank[$checks[$a]['status']], $a) <=> array($rank[$checks[$b]['status']], $b);
		});
		$sorted = array();
		foreach ($order as $i) {
			$sorted[] = $checks[$i];
		}
		return array(
			'read' => true,
			'version' => is_int($answer['version'] ?? null) ? $answer['version'] : null,
			'checks' => $sorted,
			'dropped' => $dropped,
		);
	}

	/** The settings page a check's id belongs to, or '' when none is known. */
	public static function page_for(string $id): string {
		$first = explode('.', $id, 2)[0];
		return self::PAGES[$first] ?? '';
	}

	/** A one-line summary: "2 failing, 1 warning, 9 passing, 4 skipped". */
	public static function summary(array $result): string {
		if (empty($result['read'])) {
			return 'its answer could not be read';
		}
		$counts = array('fail' => 0, 'warn' => 0, 'pass' => 0, 'skip' => 0);
		foreach ($result['checks'] as $c) {
			$counts[$c['status']]++;
		}
		$words = array('fail' => 'failing', 'warn' => 'warning', 'pass' => 'passing', 'skip' => 'skipped');
		$parts = array();
		foreach ($counts as $status => $n) {
			if ($n > 0) {
				$parts[] = $n . ' ' . $words[$status];
			}
		}
		$dropped = (int)($result['dropped'] ?? 0);
		if ($dropped > 0) {
			$parts[] = $dropped . ($dropped === 1 ? ' check' : ' checks') . ' could not be read';
		}
		return $parts ? implode(', ', $parts) : 'no checks';
	}

	/** The card on the job page. Every word escaped. */
	public static function card_html(array $result): string {
		$h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES); };
		$out = '<div class="card mb-3"><div class="card-header"><strong>Settings checks</strong> <small class="text-muted">— '
			. 'a status and a reason word per check; the site\'s settings page shows the details</small></div><div class="card-body">';
		$out .= '<p class="mb-2"><strong>' . $h(ucfirst(self::summary($result))) . '.</strong></p>';
		if (!empty($result['checks'])) {
			$marks = array('pass' => array('✓', 'text-success'), 'warn' => array('⚠', 'text-warning'),
				'fail' => array('✗', 'text-danger'), 'skip' => array('•', 'text-muted'));
			$out .= '<table class="table table-sm mb-0"><thead><tr><th></th><th>Check</th><th>Reason</th><th>Detail</th><th>Where to fix it</th></tr></thead><tbody>';
			foreach ($result['checks'] as $c) {
				list($mark, $class) = $marks[$c['status']];
				$out .= '<tr><td class="' . $class . '">' . $mark . '</td><td><code>' . $h($c['id']) . '</code></td>'
					. '<td>' . $h(str_replace('_', ' ', $c['reason'])) . '</td>'
					. '<td class="small">' . $h(implode(', ', $c['detail'])) . '</td>'
					. '<td class="small text-muted">' . $h(self::page_for($c['id'])) . '</td></tr>';
			}
			$out .= '</tbody></table>';
		}
		return $out . '</div></div>';
	}
}
