<?php
/**
 * EntityPhotoRegistry
 *
 * Entity photos attach to many kinds of records (a user, a post, a product, an
 * event). When the first photo is uploaded for a record the uploader marks it
 * as that record's primary photo, which means naming the record's model class.
 * Core registers its own types here; a plugin declares each of its types in
 * plugin.json under contracts.entity_photo ({ "type": "post", "class": "Post" }),
 * read by PluginContracts, so the map is the same in a web request, a
 * scheduled task and on the command line. The photo endpoint refuses a type
 * nobody registered.
 *
 * @version 1.1.0 - a plugin's types are declared in plugin.json (contracts.entity_photo); the file fact is gone, classes resolve by name
 * @version 1.0.3 - comment: an unregistered type is refused by ajax/entity_photos_ajax.php
 * @version 1.0.2 - page registers from the Joinery Pages plugin
 * @version 1.0.1 - post registers from the Joinery Blog plugin
 * @version 1.0.0
 */
class EntityPhotoRegistry {

    /** @var array<string,array{class:string}> type => model class, registered in code */
    private static $entities = [];

    /**
     * Register a type's model class in code: core's own types, and a test's
     * stand-in. A plugin declares its types in plugin.json and never calls
     * this. Idempotent (last-wins by type).
     */
    public static function register(string $type, string $class): void {
        if (func_num_args() > 2) {
            throw new LogicException("EntityPhotoRegistry::register('{$type}'): a plugin declares its photo types in plugin.json "
                . "under contracts.entity_photo and does not call this; remove the call and add the entry.");
        }
        self::$entities[$type] = ['class' => $class];
    }

    /**
     * Return ['class' => ...] for a type, or null if nobody registered it.
     */
    public static function get(string $type): ?array {
        return self::all()[$type] ?? null;
    }

    /** Whether a type is registered. */
    public static function has(string $type): bool {
        return isset(self::all()[$type]);
    }

    /**
     * Every type: those registered in code, then those the active plugins
     * declare. A type registered in code keeps its name.
     *
     * @return array<string,array{class:string}>
     */
    public static function all(): array {
        $types = self::$entities;
        foreach (PluginContracts::entries('entity_photo') as $entry) {
            if (!isset($types[$entry['type']])) {
                $types[$entry['type']] = ['class' => $entry['class']];
            }
        }
        return $types;
    }

    /** Register the core-owned entity types. */
    public static function registerCoreDefaults(): void {
        self::register('user', 'User');
    }

    /** Clear what was registered in code (tests only). */
    public static function resetCache(): void {
        self::$entities = [];
    }
}

// Register core-owned entity types when this file is loaded.
EntityPhotoRegistry::registerCoreDefaults();
