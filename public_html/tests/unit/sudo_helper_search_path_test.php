<?php
/** @joinery-test
 * name: sudo_helper_search_path
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [public_html/plugins/mail_apps/provisioning/**, public_html/plugins/office_editor/provisioning/**, public_html/plugins/mailbox/provisioning/**]
 */
/**
 * The web user holds no sudo rule, and every root helper the site may ask for
 * names its own interpreter and search path (shell_command_audit D8,
 * specs/php_service_sandbox.md D3).
 *
 * The site reaches a root helper through root's request queue
 * (RootRequest::helper, the host_helper kind): the runner holds the list of
 * helpers and the words each may be given. No installer writes a sudoers rule
 * for the web user, and each one that used to takes its old rule file away.
 * A new rule anywhere in the tree fails here.
 *
 * The helpers still begin `#!/bin/bash` and set PATH before any command: a
 * helper that started `#!/usr/bin/env bash`, or called a tool by name without
 * setting PATH, would run whatever sat first on the path of whoever ran it.
 * Each helper in RootRequest::HELPERS is mapped here to its source; a new one
 * fails until it is listed and checked.
 *
 * Run: php tests/run.php --only=tests/unit/sudo_helper_search_path_test.php
 *
 * @version 2.0 - no sudo rule is written; the helpers checked are RootRequest::HELPERS
 * @version 1.1 - joinery-dkim-add is listed
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$root = rtrim(PathHelper::getIncludePath(''), '/');
$repo = dirname($root);

// helper => [the installer that puts it in /usr/local/sbin, its source file,
// heredoc marker or '' for the whole file, the sudoers file that installer
// takes away].
$known = array(
	'joinery-mail-gateway'  => array('public_html/plugins/mail_apps/provisioning/install_mail_gateway.sh',
		'public_html/plugins/mail_apps/provisioning/install_mail_gateway.sh', 'HELPERSCRIPT', '/etc/sudoers.d/joinery-mail-gateway'),
	'office-editor-ctl'     => array('public_html/plugins/office_editor/provisioning/install_office_editor.sh',
		'public_html/plugins/office_editor/provisioning/office-editor-ctl', '', '/etc/sudoers.d/joinery-office-editor'),
	'joinery-mail-listener' => array('public_html/plugins/mailbox/provisioning/provision_relay_main.sh',
		'public_html/plugins/mailbox/provisioning/provision_relay_main.sh', 'LISTENERHELPER', '/etc/sudoers.d/joinery-relay'),
	'joinery-dkim-remove'   => array('public_html/plugins/mailbox/provisioning/provision_relay_main.sh',
		'public_html/plugins/mailbox/provisioning/provision_relay_main.sh', 'DKIMREMOVEHELPER', '/etc/sudoers.d/joinery-relay'),
	'joinery-dkim-add'      => array('public_html/plugins/mailbox/provisioning/provision_relay_main.sh',
		'public_html/plugins/mailbox/provisioning/provision_relay_main.sh', 'DKIMADDHELPER', '/etc/sudoers.d/joinery-dkim-add'),
);

/** Every file under the tree that writes a sudoers rule granting root. */
function sudo_rule_writers(string $repo): array {
	$found = array();
	foreach (array('public_html', 'maintenance_scripts') as $top) {
		$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$repo/$top", FilesystemIterator::SKIP_DOTS));
		foreach ($it as $f) {
			$path = $f->getPathname();
			$rel = substr($path, strlen($repo) + 1);
			if (!preg_match('/\.(sh|php|go)$/', $path) && strpos($rel, '/provisioning/') === false) continue;
			if (preg_match('#(^|/)(tests|specs|vendor|node_modules)/#', $rel)) continue;
			$text = @file_get_contents($path);
			if ($text !== false && preg_match('/ALL=\(root\)\s+NOPASSWD:/', $text)) $found[] = $rel;
		}
	}
	sort($found);
	return $found;
}

/** The helper's source text: one heredoc body, or the whole file. */
function helper_source(string $repo, string $file, string $marker): ?string {
	$text = @file_get_contents("$repo/$file");
	if ($text === false) return null;
	if ($marker === '') return $text;
	if (!preg_match("/<<'" . preg_quote($marker, '/') . "'\n(.*?)\n" . preg_quote($marker, '/') . "\n/s", $text, $m)) return null;
	return $m[1] . "\n";
}

/** Null when the source starts #!/bin/bash and sets PATH before any command; else why not. */
function search_path_refusal(string $src): ?string {
	$lines = explode("\n", $src);
	if ($lines[0] !== '#!/bin/bash') return 'its first line is ' . $lines[0] . ', not #!/bin/bash';
	foreach (array_slice($lines, 1) as $line) {
		$t = trim($line);
		if ($t === '' || $t[0] === '#') continue;
		if (preg_match('#^PATH=/[^\s;]*;\s*export PATH$#', $t)) return null;
		return 'its first command is ' . $t . ', not PATH=...; export PATH';
	}
	return 'it never sets PATH';
}

section('The check itself');
check(search_path_refusal("#!/bin/bash\n# x\nPATH=/usr/sbin:/usr/bin; export PATH\nsystemctl status x\n") === null,
	'a helper that sets PATH first passes');
check(search_path_refusal("#!/usr/bin/env bash\nPATH=/usr/bin; export PATH\n") !== null,
	'#!/usr/bin/env bash is refused: env finds bash on the caller\'s path');
check(search_path_refusal("#!/bin/bash\nset -euo pipefail\nPATH=/usr/bin; export PATH\n") !== null,
	'a command before PATH is refused');
check(search_path_refusal("#!/bin/bash\n# only comments\n") !== null,
	'a helper that never sets PATH is refused');

section('No sudoers rule is written');
$writers = sudo_rule_writers($repo);
check($writers === array(), 'no file in the tree writes a sudoers rule granting root', 'found: ' . implode(', ', $writers));

section('Every helper the site may ask for is known here');
$asked = array_keys(RootRequest::HELPERS);
$listed = array_keys($known);
sort($asked);
sort($listed);
check($asked === $listed, 'the helpers listed here are exactly RootRequest::HELPERS', 'RootRequest: ' . implode(', ', $asked));

section('Each helper sets its own interpreter and search path, and its installer takes the old sudo rule away');
foreach ($known as $name => $spec) {
	$installer = (string)@file_get_contents("$repo/" . $spec[0]);
	check(strpos($installer, $name) !== false, $spec[0] . " names $name");
	check(preg_match('/^\s*rm -f [^\n#]*' . preg_quote(basename($spec[3]), '/') . '/m', $installer) === 1
		|| (strpos($installer, '"' . $spec[3] . '"') !== false && preg_match('/^\s*rm -f "\$\{rule:\?\}"$/m', $installer) === 1),
		$spec[0] . ' removes ' . $spec[3]);
	$src = helper_source($repo, $spec[1], $spec[2]);
	if ($src === null) {
		check(false, "$name: its source is found", $spec[1] . ' ' . $spec[2]);
		continue;
	}
	$why = search_path_refusal($src);
	check($why === null, "$name starts #!/bin/bash and sets PATH before any command", (string)$why);
}

harness_finish();
