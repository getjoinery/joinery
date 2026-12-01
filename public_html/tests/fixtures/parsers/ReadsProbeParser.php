<?php
/**
 * ReadsProbeParser - a SandboxParserInterface class that declares folders for
 * its subprocess to read (sandboxReads()) and reports whether a path can be
 * read from inside. Test fixture only: tests/unit/document_text_test.php sets
 * $declare to each shape of declaration and reads DocumentText's verdict, and
 * runs it to prove a declared folder is readable inside the fence.
 *
 * @version 1.0
 */
class ReadsProbeParser implements SandboxParserInterface {

	/** @var array what sandboxReads() answers; the test sets it */
	public static $declare = array();

	public static function sandboxReads(): array {
		return self::$declare;
	}

	public static function sandboxParse(string $bytes, array $options): string {
		$path = (string)($options['path'] ?? '');
		$read = @file_get_contents($path);
		return (string)json_encode(array('readable' => $read !== false, 'bytes' => $read === false ? 0 : strlen($read)));
	}
}
