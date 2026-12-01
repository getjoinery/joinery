<?php
/**
 * NoReadsProbeParser - ReadsProbeParser's twin that declares nothing: the
 * same read, attempted by a handler the fence was given no folder for.
 * Test fixture only (tests/unit/document_text_test.php).
 *
 * @version 1.0
 */
class NoReadsProbeParser implements SandboxParserInterface {

	public static function sandboxParse(string $bytes, array $options): string {
		$path = (string)($options['path'] ?? '');
		$read = @file_get_contents($path);
		return (string)json_encode(array('readable' => $read !== false, 'bytes' => $read === false ? 0 : strlen($read)));
	}
}
