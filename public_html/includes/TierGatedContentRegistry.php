<?php
/**
 * TierGatedContentRegistry
 *
 * The subscription-tier admin shows, per tier, how many pieces of each content
 * type are gated to require at least that tier. Which content types exist is not
 * fixed: core ships files and videos, and a plugin declares each of its types
 * in plugin.json under contracts.tier_gated_content
 * ({ "label": "Posts", "class": "Post" }), read by PluginContracts.
 *
 * A type is a label and a model class. The table and the two columns the
 * count reads come from the model itself, never from the registration: the
 * model's $tablename, and {prefix}_tier_min_level and {prefix}_delete_time,
 * each of which the model must declare in $field_specifications. A class that
 * does not resolve, is not a model, or lacks either column is left out and
 * logged; nothing errors on a missing table.
 *
 * @version 1.1.0 - a type is a label and a model class, and the model names its own table and columns;
 *   a plugin's types are declared in plugin.json (contracts.tier_gated_content); countAt() runs the count,
 *   so no caller builds SQL from registered strings (specs/declared_registration.md WP2, B2)
 * @version 1.0.2 - pages register from the Joinery Pages plugin
 * @version 1.0.1 - posts register from the Joinery Blog plugin
 * @version 1.0.0
 */
class TierGatedContentRegistry {

    /** A table or column name the count may be built from. */
    const IDENTIFIER = '/^[a-z][a-z0-9_]{0,62}$/';

    /** @var array<string,string> label => model class, registered in code */
    private static $types = [];

    /** @var array<string,true> classes already reported as unusable, once per process */
    private static $reported = [];

    /**
     * Register a gated content type in code: core's own, and a test's
     * stand-in. A plugin declares its types in plugin.json and never calls
     * this. Idempotent (last-wins by label).
     */
    public static function register(string $label, string $class): void {
        if (func_num_args() > 2) {
            throw new LogicException("TierGatedContentRegistry::register('{$label}'): a plugin declares its gated content in plugin.json "
                . "under contracts.tier_gated_content, as a label and a model class, and does not call this; remove the call and add the entry.");
        }
        self::$types[$label] = $class;
    }

    /**
     * Every usable content type: those registered in code, then those the
     * active plugins declare, each with the table and columns its model names.
     *
     * @return array<int,array{label:string,class:string,table:string,level_column:string,delete_column:string}>
     */
    public static function all(): array {
        $types = self::$types;
        foreach (PluginContracts::entries('tier_gated_content') as $entry) {
            if (!isset($types[$entry['label']])) {
                $types[$entry['label']] = $entry['class'];
            }
        }
        $out = [];
        foreach ($types as $label => $class) {
            $columns = self::columnsOf($class);
            if ($columns === null) {
                if (!isset(self::$reported[$class])) {
                    self::$reported[$class] = true;
                    error_log("[TierGatedContentRegistry] '{$label}': class '{$class}' is not a model with "
                        . '{prefix}_tier_min_level and {prefix}_delete_time columns; left out.');
                }
                continue;
            }
            $out[] = ['label' => (string)$label, 'class' => $class] + $columns;
        }
        return $out;
    }

    /**
     * How many live rows of each content type are gated at exactly this tier
     * level: label => count, types with none left out.
     *
     * @return array<string,int>
     */
    public static function countAt(int $level): array {
        $dblink = DbConnector::get_instance()->get_db_link();
        $counts = [];
        foreach (self::all() as $info) {
            // Each name is the model's own declaration and matched IDENTIFIER in columnsOf().
            $q = $dblink->prepare('SELECT count(1) AS cnt FROM "' . $info['table'] . '" WHERE "' . $info['level_column']
                . '" = ? AND "' . $info['delete_column'] . '" IS NULL');
            $q->execute([$level]);
            $count = (int)$q->fetchColumn();
            if ($count > 0) {
                $counts[$info['label']] = $count;
            }
        }
        return $counts;
    }

    /**
     * The table and the two columns a model names for itself, or null when
     * the class is not a model that has them.
     *
     * @return array{table:string,level_column:string,delete_column:string}|null
     */
    private static function columnsOf(string $class): ?array {
        if (!class_exists($class) || !is_subclass_of($class, 'SystemBase')) {
            return null;
        }
        $table  = (string)($class::$tablename ?? '');
        $prefix = (string)($class::$prefix ?? '');
        $fields = (array)($class::$field_specifications ?? []);
        $level  = $prefix . '_tier_min_level';
        $delete = $prefix . '_delete_time';
        foreach ([$table, $level, $delete] as $name) {
            if (!preg_match(self::IDENTIFIER, $name)) {
                return null;
            }
        }
        if (!isset($fields[$level]) || !isset($fields[$delete])) {
            return null;
        }
        return ['table' => $table, 'level_column' => $level, 'delete_column' => $delete];
    }

    /** Register the core-owned gated content types. */
    public static function registerCoreDefaults(): void {
        self::register('Files', 'File');
        self::register('Videos', 'Video');
    }

    /** Clear what was registered in code (tests only). */
    public static function resetCache(): void {
        self::$types = [];
    }
}

// Register core-owned content types when this file is loaded.
TierGatedContentRegistry::registerCoreDefaults();
