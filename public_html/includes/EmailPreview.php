<?php
/**
 * EmailPreview - shows the HTML of an email in the admin area without letting
 * it act there.
 *
 * What a template or a campaign holds was written by somebody, often with less
 * access than the admin looking at it. Two pages answer with nothing but that
 * HTML, for the frames on the template and campaign pages (send()), and both
 * can be opened by themselves, so the answer itself carries the rule: the
 * browser gives it an origin of its own and runs no script, loads no frame and
 * sends no form. Pictures, styles and fonts load, so the email looks as it will.
 *
 * @version 1.0
 */
final class EmailPreview {

	const POLICY = "sandbox; default-src 'none'; img-src https: http: data:; style-src 'unsafe-inline' https:; font-src https: data:";

	/** Answer the request with $html as a document of its own. */
	public static function send(string $html): void {
		header('Content-Type: text/html; charset=UTF-8');
		header('Content-Security-Policy: ' . self::POLICY);
		header('X-Content-Type-Options: nosniff');
		header('Referrer-Policy: no-referrer');
		echo $html;
	}

	/** The frame that shows the preview page at $src. */
	public static function frame(string $src, int $height): string {
		return '<iframe sandbox="" referrerpolicy="no-referrer" title="Email preview" src="' . htmlspecialchars($src, ENT_QUOTES)
			. '" width="100%" height="' . $height . '" style="border:1px solid gray;"></iframe>';
	}

	/** The frame that shows $html itself, for a page that has it at hand. */
	public static function frameOf(string $html, int $height): string {
		return '<iframe sandbox="" referrerpolicy="no-referrer" title="Email preview" srcdoc="' . htmlspecialchars($html, ENT_QUOTES)
			. '" width="100%" height="' . $height . '" style="border:1px solid gray;"></iframe>';
	}
}
