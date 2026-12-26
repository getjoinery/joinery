<?php
/**
 * ComponentBase - Abstract base class for plugins and themes
 * Provides common functionality for manifest loading, path resolution, and lifecycle management
 */
abstract class ComponentBase {
    protected $name;
    protected $manifestData = [];
    protected $manifestPath;
    protected $componentType; // 'plugin' or 'theme'
    protected $basePath;
    
    /**
     * Load component manifest from JSON file
     */
    protected function loadManifest() {
        $data = ManifestCache::read((string)$this->manifestPath, $error);
        if ($data !== null) {
            $this->manifestData = $data;
            return true;
        }
        if ($error === ManifestCache::MISSING) {
            // Manifest is mandatory - throw exception
            throw new Exception("Required {$this->componentType} manifest not found at {$this->manifestPath}");
        }
        // Invalid JSON - throw exception for mandatory manifests
        throw new Exception("Invalid {$this->componentType} manifest at {$this->manifestPath}: " . $error);
    }
    
    /**
     * Get manifest field value
     */
    public function get($key, $default = null) {
        return $this->manifestData[$key] ?? $default;
    }
    
    /**
     * Get component name
     */
    public function getName() { 
        return $this->manifestData['name'] ?? $this->name; 
    }
    
    /**
     * Get display name
     */
    public function getDisplayName() { 
        return self::display_name_of($this->manifestData, (string)$this->name);
    }

    /**
     * The name a person reads for the component whose manifest this is:
     * display_name, else displayName, else name, else its folder.
     */
    public static function display_name_of(array $manifest, string $folder): string {
        foreach (['display_name', 'displayName', 'name'] as $key) {
            $value = $manifest[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }
        return $folder;
    }

    /** A version as `security_fixes` names one: three whole numbers. */
    const SECURITY_FIX_VERSION = '/^\d{1,9}\.\d{1,9}\.\d{1,9}$/D';
    /** The longest line a `security_fixes` entry may hold, in characters. */
    const SECURITY_FIX_LINE_MAX = 200;

    /**
     * Why one `security_fixes` entry is not well formed, or '' when it is:
     * the key is a version of three whole numbers, the value one line of
     * text of 1 to 200 characters (package_security_fixes.md D1).
     */
    public static function security_fix_fault($version, $line): string {
        if (!is_string($version) || preg_match(self::SECURITY_FIX_VERSION, $version) !== 1) {
            return 'its version is not three whole numbers';
        }
        if (!is_string($line)) {
            return 'its line is not text';
        }
        if (preg_match('//u', $line) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $line) === 1) {
            return 'its line is not one line of plain text';
        }
        if (trim($line) === '') {
            return 'its line is empty';
        }
        if (preg_match_all('/./su', $line) > self::SECURITY_FIX_LINE_MAX) {
            return 'its line is over ' . self::SECURITY_FIX_LINE_MAX . ' characters';
        }
        return '';
    }

    /**
     * The versions of a package that fixed a security problem, as its
     * manifest's `security_fixes` says: version => one line on what was
     * fixed. An entry that is not well formed is dropped.
     *
     * The order is by version and is for display only. Nothing is dropped
     * for being old or one of many: packages were renumbered once, so "the
     * newest" by number is not the newest.
     */
    public static function security_fixes_of(array $manifest): array {
        $raw = $manifest['security_fixes'] ?? null;
        if (!is_array($raw)) {
            return array();
        }
        $out = array();
        foreach ($raw as $version => $line) {
            if (self::security_fix_fault($version, $line) === '') {
                $out[$version] = $line;
            }
        }
        uksort($out, 'version_compare');
        return $out;
    }

    /**
     * The fixes a copy lacks: every entry its source lists whose version is
     * not a key in the copy's own list. Both are security_fixes_of() answers.
     *
     * No number is compared with another. Entries are never removed from a
     * manifest, so every release after a fix carries the fix's entry, and a
     * copy whose manifest does not list it was made before the fix.
     */
    public static function security_fixes_missing(array $source_entries, array $own_entries): array {
        return array_diff_key($source_entries, $own_entries);
    }

    /**
     * What is wrong with a manifest's `security_fixes`, one line a problem
     * (package_security_fixes.md D5):
     *
     *   1. each entry is well formed;
     *   2. each entry the last release had is still there, with the same line;
     *   3. each other entry names a version above the last released one and
     *      not above this manifest's version. For a package whose version is
     *      below the last released one (it was renumbered) the first half is
     *      left out.
     *
     * @param array|null $released_manifest The package's manifest in the last
     *        release: null when no last release is known (rule 1 only), an
     *        empty array for a package that release did not hold.
     * @return string[]
     */
    public static function security_fixes_problems(array $manifest, ?array $released_manifest): array {
        if (array_key_exists('security_fixes', $manifest) && !is_array($manifest['security_fixes'])) {
            return array('security_fixes is not a list of version: line');
        }
        $raw = $manifest['security_fixes'] ?? array();
        $problems = array();
        foreach ($raw as $version => $line) {
            $fault = self::security_fix_fault($version, $line);
            if ($fault !== '') {
                $problems[] = 'security_fixes ' . json_encode((string)$version) . ': ' . $fault;
            }
        }
        if ($released_manifest === null) {
            return $problems;
        }

        $released = self::security_fixes_of($released_manifest);
        foreach ($released as $version => $line) {
            if (!array_key_exists($version, $raw)) {
                $problems[] = 'security_fixes ' . json_encode($version) . ' was released and is gone: entries stay';
            } elseif ($raw[$version] !== $line) {
                $problems[] = 'security_fixes ' . json_encode($version) . ' was released with another line: a released line is not reworded';
            }
        }

        $three = function ($v) {
            return is_string($v) && preg_match(self::SECURITY_FIX_VERSION, $v) === 1;
        };
        $version_now = $manifest['version'] ?? null;
        $version_released = $released_manifest['version'] ?? null;
        $renumbered = $three($version_now) && $three($version_released) && version_compare($version_now, $version_released, '<');
        foreach (self::security_fixes_of($manifest) as $version => $line) {
            if (array_key_exists($version, $released)) {
                continue;
            }
            if ($three($version_now) && version_compare($version, $version_now, '>')) {
                $problems[] = 'security_fixes ' . json_encode($version) . " is above this manifest's version {$version_now}: raise the version to it";
            } elseif (!$renumbered && $three($version_released) && version_compare($version, $version_released, '<=')) {
                $problems[] = 'security_fixes ' . json_encode($version) . " is new, and {$version_released} is already released without it: "
                    . 'raise the version and name that one';
            }
        }
        return $problems;
    }
    
    /**
     * Get requirements
     */
    protected function getRequirements() {
        return $this->manifestData['requires'] ?? [];
    }
    
    /**
     * Check if component meets system requirements
     */
    public function checkRequirements() {
        $requirements = $this->getRequirements();
        $errors = [];
        
        // Check PHP version
        if (isset($requirements['php'])) {
            // Parse version requirement (e.g., ">=7.4")
            $operator = '>=';
            $version = $requirements['php'];
            
            if (preg_match('/^([><=]+)(.+)$/', $requirements['php'], $matches)) {
                $operator = $matches[1];
                $version = $matches[2];
            }
            
            if (!version_compare(PHP_VERSION, $version, $operator)) {
                $errors[] = "PHP {$requirements['php']} required, currently " . PHP_VERSION;
            }
        }
        
        // Check Joinery version against the canonical VERSION file.
        // Fail-closed: empty version means the check fails (rather than silently passing
        // against a hardcoded default, which is what the previous implementation did).
        if (isset($requirements['joinery'])) {
            require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
            $joineryVersion = LibraryFunctions::get_joinery_version();

            $operator = '>=';
            $version = $requirements['joinery'];

            if (preg_match('/^([><=]+)(.+)$/', $requirements['joinery'], $matches)) {
                $operator = $matches[1];
                $version = $matches[2];
            }

            if ($joineryVersion === '') {
                $errors[] = "Joinery {$requirements['joinery']} required, but installed Joinery version could not be determined (VERSION file missing and system_version unset)";
            } elseif (!version_compare($joineryVersion, $version, $operator)) {
                $errors[] = "Joinery {$requirements['joinery']} required, currently {$joineryVersion}";
            }
        }

        // Check required PHP extensions (requires.extensions) so themes get
        // the same activation gate plugins have via PluginManager::validatePlugin.
        if (isset($requirements['extensions']) && is_array($requirements['extensions'])) {
            foreach ($requirements['extensions'] as $extension) {
                if (!is_string($extension) || $extension === '') {
                    continue;
                }
                // An extension the platform does not run is refused whether or
                // not this machine happens to have it (RefusedDependencies).
                $refused = RefusedDependencies::extension($extension);
                if ($refused !== null) {
                    $errors[] = "PHP extension '{$extension}' cannot be required: {$refused}";
                } elseif (!extension_loaded($extension)) {
                    $errors[] = "PHP extension '{$extension}' is required but not loaded";
                }
            }
        }

        foreach ((array)($requirements['packages'] ?? array()) as $package) {
            $refused = is_string($package) ? RefusedDependencies::package($package) : null;
            if ($refused !== null) {
                $errors[] = "System package '{$package}' cannot be required: {$refused}";
            }
        }

        return empty($errors) ? true : $errors;
    }
    
    /**
     * Get full filesystem path for component file
     */
    public function getIncludePath($path) {
        // Remove leading slash if present
        $path = ltrim($path, '/');
        return PathHelper::getIncludePath($this->basePath . '/' . $path);
    }
    
    /**
     * Include file from component with optional fallback
     */
    public function includeFile($path, $fallbackPath = null) {
        $fullPath = $this->getIncludePath($path);
        
        if (file_exists($fullPath)) {
            require_once($fullPath);
            return true;
        }
        
        if ($fallbackPath) {
            $fallbackFull = PathHelper::getIncludePath($fallbackPath);
            if (file_exists($fallbackFull)) {
                require_once($fallbackFull);
                return true;
            }
        }
        
        return false;
    }
    
    /**
     * Get component type
     */
    public function getType() {
        return $this->componentType;
    }
    
    /**
     * Get base path
     */
    public function getBasePath() {
        return $this->basePath;
    }
    
    // Abstract methods that subclasses must implement
    abstract public function validate();
}