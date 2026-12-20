<?php
/**
 * PhpCli — the command-line PHP to start a child process with.
 *
 * PHP_BINARY is the binary running this process: under the web server that is
 * php-fpm, which runs no script, so a child started with it fails. This finds
 * the CLI php beside it (PHP_BINDIR), then in the usual places, then leaves it
 * to PATH.
 *
 * @version 1.0
 */
class PhpCli {
	/** The CLI php's path, unquoted ('php' when none is found where it is looked for). */
	public static function path(): string {
		foreach (array(PHP_BINDIR . '/php', '/usr/bin/php', '/usr/local/bin/php') as $candidate) {
			if (@is_executable($candidate)) {
				return $candidate;
			}
		}
		return 'php';
	}

	/** The same, quoted for a shell command. */
	public static function command(): string {
		return escapeshellarg(self::path());
	}
}
