<?php
/**
 * Shared fact-line rendering for QueueableToolInterface implementations: the
 * literal argument values, each shown whole with its hidden characters made
 * visible. What the owner approves is what the card says: a value cut short, or
 * one that reads differently from what it holds, would run something they never
 * saw. Lives once so every tool's card states its arguments the same way.
 *
 * scalar() alone is cut, with a count of what is missing: it is for a headline,
 * and for a fact the platform looked up itself.
 *
 * Beside the lines, a tool may also state its card as labelled fields
 * (ProposalFieldsInterface): field() and text() build those values.
 *
 * @version 1.4 - fieldLines() shows every value whole; scalar() and text() show hidden characters
 *   and say how much they cut; titled() and wrapped()
 * @version 1.3 - revealed() split out of verbatim(); field() and text() for
 *   labelled card fields
 */
class ProposedActionFacts {

    const VALUE_MAX = 160;

    /** Longest field name a card prints before its value. */
    const NAME_MAX = 80;

    /** verbatim() wraps at this width — under ActionQueue::FACT_LINE_MAX so a
     *  chunk is never itself truncated by the card renderer. */
    const VERBATIM_WIDTH = 180;

    /** Longest free-text field value (text()) — a note shown in full on request. */
    const TEXT_MAX = 4000;

    /** How a card field's value is laid out: as written, on one line the owner
     *  can expand (a link), or its first three lines with a 'more'. */
    const DISPLAY_TEXT  = 'text';
    const DISPLAY_LINE  = 'line';
    const DISPLAY_CLAMP = 'clamp';

    /** One labelled card field. */
    public static function field(string $label, string $value, string $display = self::DISPLAY_TEXT): array {
        return ['label' => $label, 'value' => $value, 'display' => $display];
    }

    /**
     * Free text shown whole: its line breaks kept (a note is often a list),
     * runs of spaces and blank lines closed up, hidden characters shown,
     * bounded at TEXT_MAX with a count of the rest.
     */
    public static function text($value): string {
        $value = str_replace(["\r\n", "\r"], "\n", trim((string)$value));
        $value = preg_replace('/[^\S\n]+/u', ' ', $value);
        $value = preg_replace('/ *\n */', "\n", $value);
        $value = preg_replace('/\n{3,}/', "\n\n", $value);
        if ($value === '') return '(empty)';
        $value = implode("\n", array_map([self::class, 'revealed'], explode("\n", $value)));
        return self::cut($value, self::TEXT_MAX);
    }

    /**
     * "name: value" for each entry of a field => value map, each value whole
     * (verbatim()). A long name is cut with a count, so it cannot push its
     * value off the card.
     */
    public static function fieldLines(array $fields): array {
        $lines = [];
        foreach ($fields as $name => $value) {
            if (is_bool($value)) $value = $value ? 'true' : 'false';
            $label = self::cut(self::revealed((string)$name), self::NAME_MAX);
            foreach (self::verbatim($label, $value) as $line) $lines[] = $line;
        }
        return $lines;
    }

    /**
     * A headline that names what it is about, as one short line; when that name
     * does not fit, it follows whole on lines of its own.
     */
    public static function titled(string $headline, string $label, $value): array {
        $short = self::scalar($value);
        $whole = self::revealed(trim((string)$value));
        return $whole === '' || $short === $whole
            ? [$headline . $short] : array_merge([$headline . $short], self::verbatim($label, $value));
    }

    /** $text in at most $max characters, the last of them saying how many are missing. */
    private static function cut(string $text, int $max): string {
        $length = mb_strlen($text);
        if ($length <= $max) return $text;
        $room = $max - mb_strlen('… (' . $length . ' more characters)');
        return mb_substr($text, 0, $room) . '… (' . ($length - $room) . ' more characters)';
    }

    /** A literal value as one bounded line: a headline, or a fact looked up here. */
    public static function scalar($value): string {
        if (is_bool($value)) return $value ? 'true' : 'false';
        if ($value === null) return '(empty)';
        if (is_array($value)) {
            $value = json_encode($value, JSON_UNESCAPED_SLASHES);
        }
        $value = trim((string)$value);
        if ($value === '') return '(empty)';
        $value = preg_replace('/\s+/', ' ', $value);
        return self::cut(self::revealed($value), self::VALUE_MAX);
    }

    /**
     * A literal value rendered COMPLETELY — wrapped across continuation lines,
     * never truncated: a cut would hide the tail, exactly where smuggled data
     * would sit.
     */
    public static function verbatim(string $label, $value): array {
        if (is_array($value)) $value = json_encode($value, JSON_UNESCAPED_SLASHES);
        $value = trim((string)$value);
        if ($value === '') return [$label . ': (empty)'];

        return self::wrapped($label . ': ' . self::revealed($value));
    }

    /**
     * One line of any length as lines of VERBATIM_WIDTH, each after the first
     * marked as a continuation. Nothing is dropped.
     */
    public static function wrapped(string $line): array {
        $lines = [];
        $prefix = '';
        while ($line !== '') {
            $room = self::VERBATIM_WIDTH - mb_strlen($prefix);
            $lines[] = $prefix . mb_substr($line, 0, $room);
            $line = mb_substr($line, $room);
            $prefix = '↳ ';
        }
        return $lines;
    }

    /**
     * A value with every whitespace difference made visible — the reveal
     * verbatim() applies, without its wrapping. For a value shown whole on
     * one expandable line (a link on a card).
     */
    public static function revealed(string $value): string {
        // Reveal whitespace instead of collapsing it. This card is the literal
        // record of what will leave the box, so two payloads that differ only in
        // their spacing — data smuggled in single-vs-double spaces, tabs,
        // newlines, or an invisible character — MUST render differently.
        // Merely preserving the bytes is not enough: the browser renders each
        // fact in a <p> whose default white-space collapses runs, so only
        // visible glyphs survive that layer. Single ASCII spaces (a normal word
        // gap) are left readable; any run of two or more is dotted, and every
        // other whitespace / control / format character is shown explicitly.
        $value = preg_replace_callback('/ {2,}/', function ($m) {
            return str_repeat('·', strlen($m[0]));
        }, $value);
        $value = preg_replace_callback('/[\p{Cc}\p{Cf}\p{Zs}\p{Zl}\p{Zp}]/u', function ($m) {
            switch ($m[0]) {
                case ' ':  return ' ';   // lone space — runs already dotted above
                case "\t": return '⇥';
                case "\n": return '⏎';
                case "\r": return '␍';
                default:   return '⟨U+' . sprintf('%04X', mb_ord($m[0], 'UTF-8')) . '⟩';
            }
        }, $value);
        return $value;
    }

}
