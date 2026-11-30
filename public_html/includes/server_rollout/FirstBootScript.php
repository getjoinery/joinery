<?php
/**
 * FirstBootScript - fill a first-boot script template from a rollout's fields
 * (specs/server_rollouts.md D3, D5).
 *
 * A template writes each field NAME as
 *
 *   NAME="${NAME:-__NAME__}"
 *
 * so one template serves two forms:
 *
 *   render()        the values written in: what a provider's cloud-init
 *                   user-data carries
 *   withFieldsHeader()  the placeholders left in place under a header that
 *                   declares each field: what a provider runs as a script
 *                   with fields of its own (a Linode StackScript), the same
 *                   values arriving as environment variables
 *
 * Every value lands inside double quotes, inside ${...}, in a shell script.
 * None may carry a quote, a dollar, a backtick, a backslash, a newline or a
 * closing brace: one that does is refused, never escaped. A field with no
 * value is empty in both forms.
 *
 * @version 1.1 - a closing brace is refused; an empty field stays empty in the fields form; one-pass render
 *                (reviewer2 W5, W6, W9)
 * @version 1.0
 */

class FirstBootScript {

	/** A field name: upper case, as the template writes it. */
	const NAME_PATTERN = '/^[A-Z][A-Z0-9_]{0,39}$/';

	/**
	 * The template with every field written in.
	 *
	 * @param string $template_path the template
	 * @param array  $fields        NAME => value; a name the template does not
	 *                              carry is left out, and every value is checked
	 */
	public static function render(string $template_path, array $fields): string {
		// One pass: a value that happens to contain another field's
		// placeholder is never itself replaced.
		$map = array();
		foreach (self::normalise($fields) as $name => $value) {
			$map['__' . $name . '__'] = $value;
		}
		return strtr(self::template($template_path), $map);
	}

	/**
	 * The template with its placeholders kept, under a header declaring each
	 * field as a Linode UDF (a field a provider asks for and hands the script
	 * as an environment variable). The template's own first line gives way to
	 * the header's.
	 *
	 * @param string[] $names the fields the run supplies
	 */
	public static function withFieldsHeader(string $template_path, array $names): string {
		$head = "#!/usr/bin/env bash\n";
		foreach ($names as $name) {
			$name = strtoupper((string)$name);
			if (!preg_match(self::NAME_PATTERN, $name)) {
				throw new InvalidArgumentException('FirstBootScript: ' . $name . ' is not a field name.');
			}
			$head .= '# <UDF name="' . $name . '" label="' . $name . '" default="" />' . "\n";
		}
		$body = preg_replace('/^#!.*\n/', '', self::template($template_path), 1);
		// Every field arrives set, empty when it has no value. ${NAME-...}
		// keeps an empty value empty, as the rendered form does; ${NAME:-...}
		// would read it as unset and hand the script the placeholder.
		$body = preg_replace('/\$\{([A-Z][A-Z0-9_]{0,39}):-__\1__\}/', '${$1-__$1__}', (string)$body);
		return $head . $body;
	}

	/**
	 * The fields, names upper-cased and every value checked.
	 *
	 * @return array<string,string>
	 * @throws InvalidArgumentException naming the field whose value is not shell-safe
	 */
	public static function normalise(array $fields): array {
		$out = array();
		foreach ($fields as $name => $value) {
			$name = strtoupper((string)$name);
			if (!preg_match(self::NAME_PATTERN, $name)) {
				throw new InvalidArgumentException('FirstBootScript: ' . $name . ' is not a field name.');
			}
			$value = trim((string)$value);
			// A closing brace would end the ${NAME:-...} it is written into.
			if (preg_match('/["$`\\\\\r\n}]/', $value)) {
				throw new InvalidArgumentException('FirstBootScript: the value of ' . $name . ' carries a shell metacharacter.');
			}
			$out[$name] = $value;
		}
		return $out;
	}

	private static function template(string $path): string {
		$raw = is_file($path) ? @file_get_contents($path) : false;
		if ($raw === false || $raw === '') {
			throw new RuntimeException('FirstBootScript: no first-boot template at ' . $path);
		}
		return $raw;
	}
}
