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