<?php
/**
 * A string that is HTML on purpose.
 *
 * Output helpers that escape what they are handed (an admin table's cells,
 * PublicPageBase::disprow()) print a Markup value as it is and escape every
 * other value. A page builds HTML with format(), which escapes each value put
 * into it, so no page escapes by hand:
 *
 *   $row[] = $user->get('usr_email');                      // text, escaped by the table
 *   $row[] = Markup::format('<a href="/admin/admin_user?usr_user_id=%d">%s</a>',
 *                $user->key, $user->display_name());       // HTML, values escaped here
 *   $row[] = Markup::of(AdminPage::action_button(...));    // a helper's finished HTML
 *
 * @version 1.0
 */
final class Markup {
	private $html;

	private function __construct($html) {
		$this->html = $html;
	}

	/**
	 * Mark finished HTML as HTML: a literal, or what an HTML helper returned.
	 * Never HTML joined to a value here; that is format(). A Markup value is
	 * handed back unchanged.
	 */
	public static function of($html) {
		return ($html instanceof self) ? $html : new self((string)$html);
	}

	/**
	 * HTML from a sprintf pattern. The pattern is HTML the page wrote; every
	 * argument is escaped for text or a quoted attribute, except a number
	 * (so %d and %.2f work) and a Markup value, which goes in as it is.
	 * A literal percent sign in the pattern is written %%.
	 */
	public static function format($pattern, ...$args) {
		foreach ($args as $i => $arg) {
			$args[$i] = self::piece($arg);
		}
		return new self(vsprintf((string)$pattern, $args));
	}

	/**
	 * Pieces joined into one HTML value. Each piece, and the separator, is
	 * escaped unless it is a Markup value.
	 */
	public static function join(array $pieces, $separator = '') {
		$html = array();
		foreach ($pieces as $piece) {
			$html[] = (string)self::piece($piece, true);
		}
		return new self(implode((string)self::piece($separator, true), $html));
	}

	/** One value as it goes into HTML. */
	private static function piece($value, $as_text = false) {
		if ($value instanceof self) {
			return $value->html;
		}
		if (!$as_text && (is_int($value) || is_float($value))) {
			return $value;
		}
		return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
	}

	public function __toString() {
		return $this->html;
	}
}
