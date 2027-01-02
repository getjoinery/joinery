<?php
require_once(__DIR__ . '/../includes/PathHelper.php');
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
require_once(PathHelper::getIncludePath('includes/Globalvars.php'));

/**
 * Abstract base class for managing extensions (themes and plugins)
 * Provides shared functionality for installation, validation, and management
 *
 * NOTHING HERE WRITES THE TREE FROM A WEB REQUEST. The tree belongs to root
 * (specs/implemented/read_only_tree.md): a page stages an upload and submits a
 * root request; root fetches, verifies and installs through
 * utils/install_extension.php. refreshFromUpstream() refuses at the door when
 * called under the web server.
 *
 * @version 1.20 - refreshFromUpstream() unpacks with DeploymentHelper::unpackArchive(), and the archive must hold the one
 *                folder asked for and nothing else
 * @version 1.19 - writeManifestReceivesUpgrades() keeps the original a new fork starts from, before the mark is written,
 *                and removes a fork's kept originals when updates come back on (ForkOriginal,
 *                specs/fork_combine_on_deploy.md D10)
 * @version 1.18 - a row marked unsigned or unlogged loses the mark when the signed copy is back on disk, as a found one does
 * @version 1.17 - refreshFromUpstream() refuses a verified package from a newer release than this site (PackageTooNewException)
 * @version 1.16 - the unsigned-package alert is plain text whatever the package calls itself (sendText())
 * @version 1.15 - a fetched extension is extracted under umask 022, whatever the caller's; the status a cleared row
 *                takes is the subclass's own (statusWhenNotStaleSql()), so a theme goes back to active or installed
 * @version 1.14 - a sync clears the stale flag of an extension the source advertises again (clearStaleAdvertised())
 * @version 1.13 - folder deletes go through PathHelper::deleteTree(), which removes a link and never what it points to
 * @version 1.12 - installFromZip() and installFromTarGz() removed: nothing called them, and
 *                utils/install_extension.php is the one install path
 * @version 1.11 - isShipped(): whether the upgrade source publishes an installed package
 * @version 1.10 - exportZip() and sendZip(): the installed copy as a ZIP the upload box takes back
 * @version 1.9 - a package found on disk is recorded TRUST_FOUND, never 'unsigned': 'unsigned' is the owner's
 *                acknowledgement, which the from-disk install reads as leave to install. sync() judges only
 *                when asked ('judge_found'), so the sync inside an install does not; a directory whose
 *                signing record is another directory's (a renamed copy of a signed theme) is found too;
 *                a found package that verifies as signed loses the mark
 * @version 1.10 - forkRefusal(): the site releases come from, and a site that passes on the release it received,
 *                 make no local fork of a package their release holds (specs/republish_checks_packages_first.md D5)
 * @version 1.9 - writeManifestReceivesUpgrades() keeps the fork's record when it writes false and removes it
 *                when it writes true (ForkRecord, fork_record.md D5); exportZip() leaves the record out
 * @version 1.8 - sync() records a verdict on a package that is on disk and has none yet: a theme or plugin
 *                put in the tree by hand, which no install path judged (diskVerdict(), recordDiskVerdict());
 *                never on the publishing box, whose tree is its source
 * @version 1.7 - refreshFromUpstream() writes the trusted set a package's release leaves once the package is in
 *                place, the log keys before (specs/release_key_rotation.md R1)
 * @version 1.6 - writeManifestReceivesUpgrades() changes the one value in place, so writing back the
 *                shipped value restores the signed bytes (specs/local_edits_detected.md, reviewer2 F1)
 * @version 1.5 - keys a package proves that cannot be recorded stop the refresh before the live copy is replaced
 * @version 1.4 - a downloaded package is verified as a fresh archive, with the release log where the
 *                node requires it; a key its chain proves is persisted when root runs this
 * @version 1.3 - the fork model (specs/package_replace_on_upload.md WP3):
 *                isLocalFork() reads the live manifest, refreshFromUpstream()
 *                refuses to put the catalog copy over a fork and says the way
 *                out, and writeManifestReceivesUpgrades() is shared by both
 *                managers so a plugin's fork mark lasts like a theme's
 * @version 1.2 - markStaleAgainstManifest() never touches an `uninstalled`
 *                row: it is a record, not an installed extension
 *                (specs/post_release_fleet_defects.md B1)
 * @version 1.1 - refreshFromUpstream() (fetch into a root-owned working
 *                directory, verify with PackageSignature, then replace) and
 *                refuse_from_web() are shared by both managers, so a theme is
 *                fetched and verified exactly as a plugin is; installFromZip()
 *                and installFromTarGz() refuse from the web
 *                (specs/package_signing.md WP4)
 */
abstract class AbstractExtensionManager {

    /**
     * The most an uploaded archive may unpack to, in bytes.
     *
     * A zip is a compression format, so a small upload can be an enormous
     * extraction: a few hundred kilobytes of zeros unpacks to gigabytes and
     * fills the volume the site's uploads, database WAL and logs share. The
     * sizes come out of the archive's own directory, so nothing is written
     * before the total is known.
     *
     * 256 MB is far above any real plugin or theme (the largest we ship is
     * under 5 MB) and far below anything that hurts a small node.
     */
    const MAX_UNPACKED_BYTES = 268435456;

    // Configuration that subclasses must define
    protected $extension_type;      // 'theme' or 'plugin'
    protected $extension_dir;        // 'theme' or 'plugins'
    protected $manifest_filename;    // 'theme.json' or 'plugin.json'
    protected $table_prefix;         // 'thm' or 'plg'
    protected $model_class;          // 'Theme' or 'Plugin'
    protected $multi_model_class;    // 'MultiTheme' or 'MultiPlugin'

    // Shared properties
    protected $base_path;
    protected $reserved_names = array(
        'admin', 'api', 'includes', 'data', 'ajax', 'assets',
        'utils', 'adm', 'logic', 'views', 'migrations', 'specs'
    );

    /**
     * Constructor - verify required PHP extensions
     */
    public function __construct() {
        // Verify required PHP extensions
        if (!extension_loaded('json')) {
            throw new Exception("PHP json extension is required");
        }
        if (!extension_loaded('pdo')) {
            throw new Exception("PHP PDO extension is required");
        }
    }

    /**
     * Validate extension name
     * @param string $name Extension name to validate
     * @return bool True if valid
     */
    public function validateName($name) {
        if (empty($name)) return false;

        // Length check
        if (strlen($name) > 50 || strlen($name) < 3) {
            return false;
        }

        // Must start with letter, then alphanumeric, underscore, dash
        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_-]*$/', $name)) {
            return false;
        }

        // Reserved names check (merge with extension-specific reserved names)
        $all_reserved = array_merge($this->reserved_names, $this->getAdditionalReservedNames());
        if (in_array(strtolower($name), $all_reserved)) {
            return false;
        }

        // Path traversal check
        if (strpos($name, '..') !== false || strpos($name, '/') !== false
            || strpos($name, '\\') !== false) {
            return false;
        }

        return true;
    }

    // ========== Lifecycle: Activate / Deactivate ==========

    /**
     * Activate an extension — transaction-wrapped.
     * Calls onActivate() (subclass hook) then saves model with status='active'.
     * Runs afterActivate() post-commit (non-fatal).
     *
     * @param string $name Extension name
     * @throws Exception on failure (transaction rolled back)
     */
    public function activate($name) {
        $model = DbConnector::transaction(function ($dblink) use ($name) {
            $model = $this->getExistingByName($name);
            if (!$model) {
                throw new Exception(ucfirst($this->extension_type) . " '$name' not found in database.");
            }

            $this->onActivate($name, $model, $dblink);

            $model->set($this->table_prefix . '_status', 'active');
            $model->save();
            return $model;
        });

        // Post-commit hook (non-transactional, non-fatal)
        try {
            $this->afterActivate($name, $model);
        } catch (Exception $e) {
            error_log(ucfirst($this->extension_type) . " post-activation task failed for '$name': " . $e->getMessage());
        }

        // Cached anonymous pages were rendered under the old active set —
        // stale until dropped (the cache has no TTL, only random sampling).
        $this->clearStaticPageCache();

        // The class map covers active plugins, so the active set changing
        // changes the map.
        ClassAutoloader::flush();
    }

    /**
     * Deactivate an extension — transaction-wrapped.
     * Calls onDeactivate() (subclass hook) then saves model with status='inactive'.
     *
     * @param string $name Extension name
     * @throws Exception on failure (transaction rolled back)
     */
    public function deactivate($name) {
        DbConnector::transaction(function ($dblink) use ($name) {
            $model = $this->getExistingByName($name);
            if (!$model) {
                throw new Exception(ucfirst($this->extension_type) . " '$name' not found in database.");
            }

            $this->onDeactivate($name, $model, $dblink);

            $model->set($this->table_prefix . '_status', 'inactive');
            $model->save();
        });

        // A deactivated extension's cached pages would keep serving from the
        // static cache instead of 404ing — the route gate runs after the cache.
        $this->clearStaticPageCache();

        // The class map covers active plugins, so the active set changing
        // changes the map.
        ClassAutoloader::flush();
    }

    /**
     * Drop the static page cache after an activation-state change. Cached
     * anonymous pages bypass route matching entirely (StaticPageCache is
     * checked before the plugin-inactive gate in RouteHelper), so any change
     * to the active extension set invalidates every cached page. Non-fatal.
     */
    protected function clearStaticPageCache() {
        try {
            require_once(PathHelper::getIncludePath('includes/StaticPageCache.php'));
            StaticPageCache::clearAll();
        } catch (Exception $e) {
            error_log(ucfirst($this->extension_type) . " static-cache clear failed: " . $e->getMessage());
        }
    }

    /**
     * Post-commit hook for activation. Default is no-op; override in subclasses.
     * Runs after the transaction commits. Exceptions are caught and logged — not fatal.
     *
     * @param string $name Extension name
     * @param object $model Extension model (may be null if model unavailable)
     */
    protected function afterActivate($name, $model) {
        // Default no-op
    }

    // ========== Abstract lifecycle hooks ==========

    /**
     * Called inside the activate() transaction after the model is loaded.
     * Subclass implements all type-specific activation logic here.
     *
     * @param string $name Extension name
     * @param object $model Extension model object
     * @param PDO $dblink Database connection
     * @throws Exception to roll back the transaction
     */
    abstract protected function onActivate($name, $model, $dblink);

    /**
     * Called inside the deactivate() transaction after the model is loaded.
     * Subclass implements all type-specific deactivation logic here.
     *
     * @param string $name Extension name
     * @param object $model Extension model object
     * @param PDO $dblink Database connection
     * @throws Exception to roll back the transaction
     */
    abstract protected function onDeactivate($name, $model, $dblink);

    /**
     * Return the Multi class filter options that query for active extensions.
     * Used by sync() ghost detection.
     *
     * @return array Filter array compatible with this extension's Multi class
     */
    abstract protected function getActiveFilterOptions();

    // ========== Fetch from the upgrade source ==========

    /**
     * Fetch a fresh archive for this extension type from the upgrade endpoint, verify it, and
     * put it in place as {extension_dir}/{name}/. The upgrade endpoint is the
     * authoritative source of truth for published extension files; this runs at
     * install time so stale on-disk code (e.g. after an uninstall/reinstall
     * cycle) gets replaced with upstream.
     *
     * Does not read the on-disk manifest to decide — the endpoint's response
     * is what determines whether this plugin is upstream-published. A 404 means
     * the plugin is not in the publisher's catalog (included_in_publish=false);
     * any other failure means the endpoint is unreachable or the transfer failed.
     *
     * NOTHING IS PLACED UNVERIFIED. The archive is extracted into a working
     * directory only root can write, verified there against the node's release
     * keys, and only a `signed` package replaces the live directory. Any other
     * verdict throws PackageUnverifiedException with the verdict in it, and
     * the live directory is exactly as it was (specs/package_signing.md WP2).
     *
     * NOTHING FROM A NEWER RELEASE IS PLACED. The upgrade source offers the
     * packages of its own release, which may need what this site's core does
     * not have yet. A verified one that names a newer release than the site's
     * throws PackageTooNewException, with the live directory as it was.
     *
     * Fetch failures stay non-fatal: false, and the live directory is as it was.
     * Files that were on disk before stay, unchecked by this function; a caller
     * with none on disk has nothing to install.
     *
     * @param string $name Extension directory name
     * @return bool True when a verified package was placed; false when nothing
     *              was fetched (origin, no source, not in the catalog, transfer failed)
     * @throws PackageUnverifiedException when the fetched package is not ours
     * @throws PackageTooNewException when it is from a newer release than this site
     */
    public function refreshFromUpstream($name) {
        self::refuse_from_web('refreshFromUpstream');

        // The origin has no upstream — these files are what it publishes. A
        // self-download would tar this tree and extract it back over itself,
        // and the publisher caches archives per version, so an edit made
        // without a version bump would be overwritten by the cached copy of
        // the code it replaced. On-disk is authoritative here.
        if (MarketplaceClient::is_root()) {
            return false;
        }

        // A local fork is the operator's copy under the shipped name. The
        // catalog copy over it would be their edits gone, so the refusal
        // comes before a byte is fetched, and says the one way past it.
        if ($this->isLocalFork($name)) {
            throw new Exception($this->localForkRefusal($name));
        }

        $upgrade_source = MarketplaceClient::source();

        if (empty($upgrade_source)) {
            error_log("refreshFromUpstream: no source configured; skipping refresh for '$name'");
            return false;
        }

        $url = rtrim($upgrade_source, '/') . '/admin/server_manager/publish_theme'
             . '?download=' . urlencode($name) . ($this->extension_type === 'plugin' ? '&type=plugin' : '');

        $temp_file = tempnam(sys_get_temp_dir(), 'joinery_' . $this->extension_type . '_');
        $fp = fopen($temp_file, 'w');
        if (!$fp) {
            @unlink($temp_file);
            error_log("refreshFromUpstream: could not open temp file for '$name'");
            return false;
        }

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_FILE => $fp,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_CONNECTTIMEOUT => 30,
            CURLOPT_FOLLOWLOCATION => true,
        ]);
        $ok = curl_exec($ch);
        $curl_error = curl_error($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        fclose($fp);

        if ($http_code === 404) {
            // Not in the catalog — upstream doesn't know about it. On-disk files are source of truth.
            @unlink($temp_file);
            return false;
        }

        if (!$ok || $http_code !== 200 || filesize($temp_file) < 100) {
            @unlink($temp_file);
            error_log("refreshFromUpstream: fetch failed for '$name' (HTTP $http_code" .
                      ($curl_error ? ", curl: $curl_error" : '') . "); falling back to on-disk files");
            return false;
        }

        $plugins_root = PathHelper::getAbsolutePath($this->extension_dir);
        if (!is_dir($plugins_root)) {
            @unlink($temp_file);
            error_log("refreshFromUpstream: {$this->extension_dir} root directory not found; skipping refresh for '$name'");
            return false;
        }

        // A run killed between setting the old copy aside and removing it
        // leaves {extension_dir}/.refresh-<name>-<pid>. Dot-prefixed so no
        // filesystem sync registers it as an extension; swept here so it does
        // not outlive the crash that made it.
        foreach (glob($plugins_root . '/.refresh-*') ?: array() as $stale) {
            PathHelper::deleteTree($stale);
        }

        // Into a working directory of our own, never over the live tree. The
        // archive holds the extension directory (e.g. bookings/data/...) and
        // nothing else, so it lands at $work/{name}. mktemp -d creates it 0700
        // in one step.
        $work = trim((string)shell_exec('mktemp -d 2>/dev/null'));
        if ($work === '' || !is_dir($work)) {
            @unlink($temp_file);
            throw new Exception("refreshFromUpstream: could not make a working directory for '$name'");
        }
        // It sets the modes the code tree has, 644 and 755, whatever umask the
        // caller runs under: the web-user step that installs it has to read it.
        $why = DeploymentHelper::unpackArchive($temp_file, $work);
        @unlink($temp_file);
        if ($why !== '') {
            PathHelper::deleteTree($work);
            error_log("refreshFromUpstream: extract failed for '$name': " . $why);
            return false;
        }

        $fetched = $work . '/' . $name;
        if (array_values(array_diff(@scandir($work) ?: array(), array('.', '..'))) !== array((string)$name) || !is_dir($fetched)) {
            PathHelper::deleteTree($work);
            throw new PackageUnverifiedException(new PackageVerdict(PackageSignature::UNREADABLE,
                "the archive for '$name' does not hold the directory '$name' alone"));
        }

        // Who built it. Only `signed`, describing this very directory, goes on.
        $expected_root = 'public_html/' . $this->extension_dir . '/' . $name;
        $verdict = PackageSignature::verify($fetched, null, array('fresh' => true));
        if ($verdict->signed() && $verdict->root !== $expected_root) {
            $verdict = new PackageVerdict(PackageSignature::UNREADABLE,
                'the manifest describes ' . $verdict->root . ', not ' . $expected_root,
                $verdict->root, $verdict->key);
        }
        if (!$verdict->signed()) {
            PathHelper::deleteTree($work);
            throw new PackageUnverifiedException($verdict);
        }
        // Which release built it: read from the directory just verified.
        $too_new = ReleaseProvenance::newerThanSite($fetched, $this->extension_type);
        if ($too_new !== null) {
            PathHelper::deleteTree($work);
            throw new PackageTooNewException($too_new);
        }
        // Keys its release-log chain proved go to the node's key files - by
        // root only: the verifier never writes them (B9). The log keys now,
        // the trusted set once the package is in place (persistProvenKeys()).
        $writes_keys = $verdict->keys_proven && function_exists('posix_geteuid') && posix_geteuid() === 0;
        if ($writes_keys) {
            try {
                PackageSignature::persistProvenKeys(PackageSignature::withoutTrust($verdict->keys_proven));
            } catch (Throwable $e) {
                // The keys first, or nothing: a refresh whose keys were not
                // kept lowers the bar the next release is checked against.
                PathHelper::deleteTree($work);
                throw new Exception('Not refreshed: the release-log keys this package proved could not be recorded: ' . $e->getMessage());
            }
        }

        // Verified: replace the live directory with the verified copy. Copy,
        // not rename — the working directory and the tree can be different
        // filesystems in a container. The previous copy is set aside first and
        // removed only once the new one is fully in place.
        $target = $plugins_root . '/' . $name;
        $aside = null;
        if (is_dir($target)) {
            $aside = $plugins_root . '/.refresh-' . $name . '-' . getmypid();
            if (!@rename($target, $aside)) {
                PathHelper::deleteTree($work);
                throw new Exception("refreshFromUpstream: could not move the existing '$name' aside");
            }
        }
        $copy_out = array();
        $copy_rc = 0;
        exec('cp -a --no-dereference ' . escapeshellarg($fetched) . ' ' . escapeshellarg($target) . ' 2>&1', $copy_out, $copy_rc);
        if ($copy_rc !== 0 || !is_dir($target)) {
            PathHelper::deleteTree($target);
            if ($aside !== null) { @rename($aside, $target); }
            PathHelper::deleteTree($work);
            throw new Exception("refreshFromUpstream: could not place the verified '$name' (" . implode(' ', array_slice($copy_out, -2)) . ')');
        }
        if ($aside !== null) {
            PathHelper::deleteTree($aside);
        }
        PathHelper::deleteTree($work);
        if ($writes_keys && PackageSignature::trustOf($verdict->keys_proven)) {
            try {
                PackageSignature::persistProvenKeys(PackageSignature::trustOf($verdict->keys_proven));
            } catch (Throwable $e) {
                // In place either way: root's next verify of the live tree
                // records the same set (the code check on a host that refuses
                // unsigned code, else the plugin installers' run, at least daily).
                error_log('refreshFromUpstream: the release keys ' . $name . ' sets could not be recorded: ' . $e->getMessage());
            }
        }
        return true;
    }

    /**
     * Refuse to write the tree from inside a web request.
     *
     * The tree belongs to root and the PHP pool cannot write it
     * (specs/implemented/read_only_tree.md), so these would fail anyway — as a
     * permission error somewhere in the middle of an extraction, with half an
     * extension on disk. Refusing at the door instead means the failure names
     * the cause and the remedy, and it keeps a future caller from quietly
     * reintroducing a tree write from a page.
     *
     * The CLI callers (utils/install_extension.php, run by the root actor) go
     * straight through.
     */
    protected static function refuse_from_web($method) {
        if (php_sapi_name() === 'cli') {
            return;
        }
        throw new Exception(
            static::class . '::' . $method . '() writes the code tree, which a web request cannot do. '
            . 'Submit a root request instead (RootRequest::submit) and let the host converger carry it out.');
    }

    // ========== Staging an uploaded archive ==========

    /**
     * Unpack an uploaded archive somewhere it can do no harm, and check it.
     *
     * The web user unpacks; root installs. A stranger's archive is opened here,
     * as www-data, under uploads/staging — outside the tree, where nothing is
     * ever executed — and everything that can go wrong with one goes wrong at
     * this point: a path that escapes its directory, a symlink pointing into
     * the tree, a missing manifest, a name that is not a name. Root is handed a
     * directory that has already survived all of that, and moves it.
     *
     * Returns the staging directory and what was found in it. The caller
     * submits a root request naming the directory; it never touches the tree.
     *
     * @param string $archive_path An uploaded .zip
     * @return array{dir:string, name:string, manifest:array}
     * @throws Exception when the archive is not one we will install
     */
    public function stage($archive_path) {
        if (!extension_loaded('zip')) {
            throw new Exception("PHP zip extension is required but not installed");
        }
        if (!is_file($archive_path)) {
            throw new Exception("Archive not found: $archive_path");
        }

        $staging_root = PathHelper::getSiteRoot() . '/uploads/staging';
        if (!is_dir($staging_root) && !@mkdir($staging_root, 0770, true) && !is_dir($staging_root)) {
            throw new Exception("Could not create the staging area at $staging_root");
        }

        // <id>/ holds the unpacked archive; the extension ends up at
        // <id>/<name>/, so the directory root moves into place is named after
        // the manifest. Staging straight into <id>/ meant an archive with its
        // manifest at the top level installed as `plugin_3f9a1c…`, which
        // validateName happily accepts and is not what the page told the
        // operator it was installing.
        $dir = $staging_root . '/' . $this->extension_type . '_' . bin2hex(random_bytes(6));
        if (!@mkdir($dir, 0770, true)) {
            throw new Exception("Could not create a staging directory at $dir");
        }

        try {
            $zip = new ZipArchive();
            if ($zip->open($archive_path) !== TRUE) {
                throw new Exception("Failed to open ZIP file");
            }
            // Refuse before extracting, not after: an entry that escapes has
            // already escaped by the time it is on disk.
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = (string)$zip->getNameIndex($i);
                if ($entry === '' || $entry[0] === '/' || strpos($entry, '..') !== false
                    || preg_match('~(^|/)\.\.($|/)~', $entry)) {
                    $zip->close();
                    throw new Exception("Archive entry escapes its directory: $entry");
                }
            }
            // A zip bomb is refused on the archive's own numbers, before a byte
            // of it is written. Nothing here trusts the figures to be honest —
            // they are the archive author's — but an archive that understates
            // its size still gets no further than the cap, because a liar who
            // declares 1 KB and carries 4 GB has declared something we would
            // have allowed and written something we have to survive. The cap is
            // the first of two defences; the second is that staging is the web
            // user's volume, and root never extracts anything.
            $unpacked_total = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $unpacked_total += (int)($stat['size'] ?? 0);
            }
            if ($unpacked_total > self::MAX_UNPACKED_BYTES) {
                $zip->close();
                throw new Exception(sprintf(
                    'Archive unpacks to %d MB, over the %d MB limit for a %s',
                    (int)round($unpacked_total / 1048576),
                    (int)(self::MAX_UNPACKED_BYTES / 1048576),
                    $this->extension_type
                ));
            }

            // Into a holding directory, never straight into $dir: the
            // extension ends up at $dir/<name>, and an archive whose manifest
            // is at its top level would otherwise have to be renamed into
            // itself.
            $unpacked = $dir . '/_unpacked';
            if (!@mkdir($unpacked, 0770, true)) {
                throw new Exception("Could not create a staging directory at $unpacked");
            }
            $zip->extractTo($unpacked);
            $zip->close();

            // A symlink in the staging tree is a symlink root would move into
            // the tree, pointing wherever the archive's author chose.
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($unpacked, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($iterator as $path) {
                if ($path->isLink()) {
                    throw new Exception('Archive contains a symlink: ' . $path->getPathname());
                }
            }

            $manifest_data = $this->findAndValidateManifest($unpacked);
            $name = $manifest_data['name'];
            if (!$this->validateName($name)) {
                throw new Exception("Invalid {$this->extension_type} name: " . $name);
            }

            // Give the directory the extension's own name, so what is moved
            // into the tree is addressed the way the tree addresses it. Both
            // paths are inside $dir and on one filesystem, so this rename is
            // the cheap kind.
            $named = $dir . '/' . $name;
            if (file_exists($named)) {
                throw new Exception("Archive already contains a directory called '$name' beside its manifest");
            }
            if (!@rename($manifest_data['root'], $named)) {
                throw new Exception("Could not name the staged {$this->extension_type} directory '$name'");
            }
            @rmdir($unpacked);      // empty when the manifest was at the top level

            return array(
                'dir'      => $named,
                'name'     => $name,
                'manifest' => $manifest_data['manifest'],
            );
        } catch (Exception $e) {
            PathHelper::deleteTree($dir);
            throw $e;
        }
    }

    /**
     * Sync filesystem extensions with database registry.
     * Creates DB records for new filesystem extensions, updates metadata for existing ones.
     * Auto-deactivates ghost extensions (active in DB but directory missing).
     *
     * Optional $options:
     *   'source_manifest' => string[]   Names of extensions advertised by the upgrade
     *                                   source. Any DB row marked receives_upgrades=true
     *                                   whose name is NOT in this list is flagged 'stale'.
     *                                   Used by upgrade.php; the admin "Sync with
     *                                   Filesystem" button calls sync() without it.
     *   'judge_found' => bool           Record a verdict on every package no install
     *                                   path has judged (recordDiskVerdict()). Passed
     *                                   where a directory can have arrived by hand: the
     *                                   Sync buttons, an upgrade's sync, Activate. Never
     *                                   by the sync inside an install, whose verdict is
     *                                   root's to write once the install is done.
     *
     * @param array $options
     * @return array Result with counts: ['added' => array, 'updated' => array,
     *                                    'total' => int, 'stale_marked' => int]
     */
    public function sync(array $options = array()) {
        $extension_dir = PathHelper::getAbsolutePath($this->extension_dir);
        if (!is_dir($extension_dir)) {
            mkdir($extension_dir, 0775, true);
            return array('added' => array(), 'updated' => array(), 'total' => 0, 'stale_marked' => 0);
        }

        $added = array();
        $updated = array();
        $dirs = scandir($extension_dir);
        $judge_found = !empty($options['judge_found']);

        foreach ($dirs as $dir) {
            if ($dir == '.' || $dir == '..') continue;

            $path = "$extension_dir/$dir";
            if (!is_dir($path)) continue;

            // Skip invalid names
            if (!$this->validateName($dir)) continue;

            // Check if exists in database using the getByNameMethod
            $existing = $this->getExistingByName($dir);

            if (!$existing) {
                // New extension, add to database
                $model_class = $this->model_class;
                $extension = new $model_class(null);
                $extension->set($this->table_prefix . '_name', $dir);
                $extension->set($this->table_prefix . '_status', $this->getDefaultStatus());

                // Load metadata from manifest
                $this->loadMetadataIntoModel($extension, $dir);
                $extension->save();

                $added[] = $dir;
                if ($judge_found) {
                    $this->recordDiskVerdict($extension, $dir, true, PackageSignature::publisherBox());
                }
            } else {
                // Update metadata for existing extension
                $was_updated = $this->updateExistingMetadata($existing, $dir);
                if ($was_updated) {
                    $updated[] = $dir;
                }
                if ($judge_found) {
                    $this->recordDiskVerdict($existing, $dir, false, PackageSignature::publisherBox());
                }
            }
        }

        // Ghost detection: find active extensions whose directory no longer exists
        $multi_model_class = $this->multi_model_class;
        $active_extensions = new $multi_model_class($this->getActiveFilterOptions());
        $active_extensions->load();

        foreach ($active_extensions as $ext) {
            $name = $ext->get($this->table_prefix . '_name');
            $path = $this->getExtensionPath($name);
            if (!is_dir($path)) {
                error_log("WARNING: Active {$this->extension_type} '$name' directory missing. Auto-deactivating.");
                try {
                    $this->deactivate($name);
                } catch (Exception $e) {
                    error_log("Could not auto-deactivate ghost {$this->extension_type} '$name': " . $e->getMessage());
                }
            }
        }

        $stale_marked = 0;
        if (isset($options['source_manifest']) && is_array($options['source_manifest'])) {
            $stale_marked = $this->markStaleAgainstManifest($options['source_manifest']);
            $this->clearStaleAdvertised($options['source_manifest']);
        }

        return array(
            'added' => $added,
            'updated' => $updated,
            'total' => count($added) + count($updated),
            'stale_marked' => $stale_marked,
        );
    }

    /**
     * The trust value of a package found in the site's files that nothing
     * shows to be Joinery's and nobody acknowledged. Listed and badged as
     * unsigned code. Deliberately not 'unsigned': that value is the owner's
     * answer to the warning, and the from-disk install
     * (utils/install_extension.php) reads it as leave to install again.
     */
    const TRUST_FOUND = 'found';

    /**
     * What a package directory is, judged from its files: TRUST_FOUND when
     * it is not a package Joinery built, 'signed' when it verifies as one,
     * null when that is not this method's to say.
     *
     * Found: a directory with no signing record, since nothing Joinery built
     * is without one; and a directory whose record is not its own (a copy of
     * a signed package under another name, which the verifier answers
     * `unreadable`: the manifest describes some other directory) or cannot
     * be read.
     *
     * Null: the publishing box, whose tree is the source the records are
     * made from; and every other verdict on a directory that carries its own
     * record. A file changed, added or missing in a package Joinery shipped
     * is a local edit, which the Themes and Plugins pages already show
     * (specs/local_edits_detected.md); a key this machine does not trust or
     * has retired, no keys at all, and a package not shown to be in the
     * public log are the install paths' to answer. The verifier answers
     * "no keys" before it reads the manifest, so on a machine holding no
     * release keys a renamed copy is not marked either; every node holds them.
     *
     * @param callable|null $verify fn(string $dir): PackageVerdict; PackageSignature::verify() when null
     */
    public static function diskVerdict(string $path, bool $publisher_box, ?callable $verify = null): ?string {
        if ($publisher_box || !is_dir($path)) {
            return null;
        }
        if (!is_file($path . '/' . PackageSignature::MANIFEST_NAME)) {
            return self::TRUST_FOUND;
        }
        $verdict = $verify !== null ? $verify($path) : PackageSignature::verify($path);
        if ($verdict->verdict === PackageSignature::SIGNED) {
            return PackageSignature::SIGNED;
        }
        if (in_array($verdict->verdict, array(PackageSignature::UNSIGNED, PackageSignature::UNREADABLE), true)) {
            return self::TRUST_FOUND;
        }
        return null;
    }

    /**
     * Record diskVerdict() on a row, where the files say something the row
     * does not. Every install (upload, marketplace, by name) writes its own
     * verdict; a directory put in the tree by hand reaches the registry only
     * through sync(), and without this it would carry no Unsigned badge and
     * no health row.
     *
     * A row with no verdict that is found is marked TRUST_FOUND: the event
     * log gets a row, and the superadmins are told when the package is new
     * to the registry and can run code (a style theme cannot).
     *
     * A row marked as not Joinery's (PluginContracts::NOT_OURS) whose files
     * verify as signed loses the mark: a release, or a person, put the signed
     * copy back, and the mark was about the files that are gone. Kept, it
     * would leave Joinery's own plugin without its internal contracts, the
     * vault hooks among them. Any other verdict of an install is left alone.
     *
     * @return string|null what was recorded: TRUST_FOUND, 'cleared', or null when nothing changed
     */
    protected function recordDiskVerdict($model, string $name, bool $is_new, bool $publisher_box, ?callable $verify = null): ?string {
        $column = $this->table_prefix . '_trust';
        $held = (string)$model->get($column);
        $not_ours = in_array($held, PluginContracts::NOT_OURS, true);
        if ($held !== '' && !$not_ours) {
            return null;
        }
        $verdict = self::diskVerdict($this->getExtensionPath($name), $publisher_box, $verify);
        if ($verdict === PackageSignature::SIGNED && $not_ours) {
            $model->set($column, null);
            $model->save();
            PluginContracts::forgetActiveSet();
            return 'cleared';
        }
        if ($verdict !== self::TRUST_FOUND || $not_ours) {
            return null;
        }
        $model->set($column, self::TRUST_FOUND);
        $model->save();

        $type = $this->extension_type;
        $kind = (method_exists($model, 'is_style') && $model->is_style()) ? 'style' : 'page';
        $version = (string)$model->get($this->table_prefix . '_version');
        try {
            $log = new EventLog(NULL);
            $log->set('evl_event', 'unsigned_package_installed');
            $log->set('evl_was_success', true);
            $log->set('evl_note', "type=$type kind=$kind name=$name version=$version trust=" . self::TRUST_FOUND
                . ' found_on_disk=yes new=' . ($is_new ? 'yes' : 'no'));
            $log->save();
        } catch (Throwable $e) {
            error_log("Could not log the unsigned $type '$name' found on disk: " . $e->getMessage());
        }
        if (!$is_new || $kind === 'style') {
            return self::TRUST_FOUND;
        }

        $site = (string)Globalvars::get_instance()->get_setting('webDir');
        $subject = "An unsigned $type was found on $site: $name $version";
        $body = "A $type that Joinery did not sign was found in this site's files and registered on $site.\n\n"
            . "$type: $name\nversion: $version\nhow: placed in the site's files, not installed through the admin pages\n"
            . 'when: ' . gmdate('Y-m-d H:i:s') . " UTC\n\n"
            . "A $type that is not built by Joinery has access to everything on this site once it is active, "
            . "including all mail, every user's data and every setting, and it can change any of them.\n\n"
            . 'It is listed with an Unsigned badge on the admin ' . ($type === 'plugin' ? 'Plugins' : 'Themes')
            . " page. If nobody you know put it there, delete it and change every superadmin's password.\n";
        foreach (new MultiUser(array('permission_range' => array(10, 10), 'deleted' => FALSE)) as $admin) {
            $to = trim((string)$admin->get('usr_email'));
            if ($to === '' || $admin->get('usr_is_disabled')) {
                continue;
            }
            try {
                EmailSender::sendText($to, $subject, $body);
            } catch (Throwable $e) {
                error_log("Could not tell $to about the unsigned $type '$name': " . $e->getMessage());
            }
        }
        return self::TRUST_FOUND;
    }

    /**
     * Flag DB rows as 'stale' when receives_upgrades=true but the extension is
     * no longer advertised by the upgrade source's published-archive manifest.
     * Rows already marked stale are left alone.
     *
     * @param string[] $source_names Extension names present in the source manifest
     * @return int Number of rows newly marked stale
     */
    protected function markStaleAgainstManifest(array $source_names) {
        $model_class = $this->model_class;
        $table = $model_class::$tablename;
        $prefix = $this->table_prefix;
        // An uninstalled row is a record, not an installed extension: its
        // status is never changed by a sync (specs/post_release_fleet_defects.md B1).
        $sql = "UPDATE {$table}
                   SET {$prefix}_status = 'stale'
                 WHERE {$prefix}_receives_upgrades = true
                   AND {$prefix}_name <> ALL(?)
                   AND {$prefix}_status <> 'stale'
                   AND {$prefix}_status <> 'uninstalled'";

        // Pass a Postgres array literal ({a,b,c}) so the <> ALL filter works,
        // including when the manifest is empty (the literal becomes '{}' and
        // every receives_upgrades=true row becomes stale, which is correct —
        // the source is shipping nothing).
        $literal = '{' . implode(',', array_map(function ($n) {
            return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], (string)$n) . '"';
        }, $source_names)) . '}';

        $dblink = DbConnector::get_instance()->get_db_link();
        $q = $dblink->prepare($sql);
        $q->execute([$literal]);
        return $q->rowCount();
    }

    /**
     * The status a row takes when it stops being stale, as a SQL expression
     * over the subclass's own columns and in its own words (a plugin is
     * 'active' or 'inactive', a theme 'active' or 'installed'). NULL (the
     * default) means the manager clears no stale flag.
     *
     * @return string|null
     */
    protected function statusWhenNotStaleSql() {
        return null;
    }

    /**
     * A row flagged 'stale' whose name the source advertises again is not
     * stale: it goes back to the status its own switch says
     * (statusWhenNotStaleSql()). An empty
     * manifest clears nothing.
     *
     * @param string[] $source_names Extension names present in the source manifest
     * @return int Number of rows cleared
     */
    protected function clearStaleAdvertised(array $source_names) {
        $status_sql = $this->statusWhenNotStaleSql();
        if ($source_names === array() || $status_sql === null) {
            return 0;
        }
        $model_class = $this->model_class;
        $table = $model_class::$tablename;
        $prefix = $this->table_prefix;
        $sql = "UPDATE {$table}
                   SET {$prefix}_status = {$status_sql}
                 WHERE {$prefix}_status = 'stale'
                   AND {$prefix}_name = ANY(?)";
        $literal = '{' . implode(',', array_map(function ($n) {
            return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], (string)$n) . '"';
        }, $source_names)) . '}';
        $q = DbConnector::get_instance()->get_db_link()->prepare($sql);
        $q->execute([$literal]);
        return $q->rowCount();
    }

    /**
     * Get path for extension
     * @param string $name Extension name
     * @return string Full path to extension directory
     */
    protected function getExtensionPath($name) {
        return PathHelper::getAbsolutePath($this->extension_dir . '/' . $name);
    }

    /**
     * The installed copy as a ZIP the upload box takes back: one top-level
     * folder named after the extension, holding every file a package ships
     * (PackageSignature::excluded() decides) plus the signed listing where
     * there is one, so an unchanged copy still verifies as signed elsewhere.
     *
     * @param string $name Extension directory name
     * @return string Path of a temporary .zip; the caller removes it
     * @throws Exception when there is nothing to pack
     */
    public function exportZip($name) {
        if (!extension_loaded('zip')) {
            throw new Exception("PHP zip extension is required but not installed");
        }
        $name = (string)$name;
        if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,63}$/', $name)) {
            throw new Exception("Invalid {$this->extension_type} name");
        }
        $dir = $this->getExtensionPath($name);
        if (!is_dir($dir) || is_link($dir)) {
            throw new Exception("The files of {$this->extension_type} '$name' are not on this site");
        }

        $tmp = tempnam(sys_get_temp_dir(), 'jyexport_');
        if ($tmp === false) {
            throw new Exception('Could not create a temporary file for the download');
        }
        $zip = new ZipArchive();
        if ($zip->open($tmp, ZipArchive::OVERWRITE) !== TRUE) {
            @unlink($tmp);
            throw new Exception('Could not start the ZIP file');
        }
        $signed_pair = array(PackageSignature::MANIFEST_NAME, PackageSignature::SIGNATURE_NAME);
        $prefix = 'public_html/' . $this->extension_dir . '/' . $name . '/';
        $count = 0;
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            // A link is never packed, and the iterator does not descend into a
            // linked folder: either could name a file outside this one.
            if ($file->isLink() || !$file->isFile()) {
                continue;
            }
            $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($dir) + 1));
            $top_level_pair = in_array($rel, $signed_pair, true);
            if (!$top_level_pair && PackageSignature::excluded($prefix . $rel)) {
                continue;
            }
            // The fork's record is this site's own word and never travels: one
            // that came in with an upload would say whatever its author liked.
            if ($rel === ForkRecord::FILE_NAME) {
                continue;
            }
            $zip->addFile($file->getPathname(), $name . '/' . $rel);
            $count++;
        }
        if ($count === 0 || !$zip->close()) {
            @unlink($tmp);
            throw new Exception("Could not pack {$this->extension_type} '$name'");
        }
        return $tmp;
    }

    /**
     * Send exportZip() to the browser as <name>-<version>.zip and stop.
     *
     * @param string $name Extension directory name
     * @throws Exception when there is nothing to pack (nothing has been sent)
     */
    public function sendZip($name) {
        $tmp = $this->exportZip($name);
        $manifest = $this->liveManifest($name);
        $version = is_array($manifest) ? preg_replace('/[^0-9A-Za-z._-]/', '', (string)($manifest['version'] ?? '')) : '';
        $filename = $name . ($version !== '' ? '-' . $version : '') . '.zip';

        while (ob_get_level() > 0) { ob_end_clean(); }
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . filesize($tmp));
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        readfile($tmp);
        @unlink($tmp);
        exit;
    }

    /**
     * The live manifest, decoded, or null when there is none or it is not JSON.
     *
     * @param string $name Extension directory name
     * @return array|null
     */
    public function liveManifest($name) {
        $path = $this->getExtensionPath($name) . '/' . $this->manifest_filename;
        if (!is_file($path)) {
            return null;
        }
        $manifest = json_decode((string)@file_get_contents($path), true);
        return is_array($manifest) ? $manifest : null;
    }

    /**
     * Whether the installed copy is a local fork: its live manifest says
     * receives_upgrades: false. That is the one mark the deploy reads
     * (DeploymentHelper::copyPreservedToStaging), the one an upload writes,
     * and the one the pages' Updates from Joinery switch flips.
     * The row mirrors it (the sync copies the manifest's value onto the
     * row), so the manifest is asked, not the row.
     *
     * @param string $name Extension directory name
     * @return bool
     */
    public function isLocalFork($name) {
        $manifest = $this->liveManifest($name);
        return is_array($manifest)
            && array_key_exists('receives_upgrades', $manifest)
            && $manifest['receives_upgrades'] === false;
    }

    /**
     * Whether the installed copy is a system extension the deploy always pulls
     * fresh (is_system in the live manifest). It cannot be a fork: whatever its
     * flag says, the next deploy replaces it.
     *
     * @param string $name Extension directory name
     * @return bool
     */
    public function isSystemExtension($name) {
        $manifest = $this->liveManifest($name);
        return is_array($manifest) && !empty($manifest['is_system']);
    }

    /**
     * Whether the upgrade source publishes this installed package, so a deploy
     * has a version of it to put in place. A third party's upload, or a
     * package written on the site, is not: nothing replaces it, whatever its
     * receives_upgrades says.
     *
     * Answered from the package itself where it carries a listing a trusted
     * key signed, and otherwise from the day-old copy of the source's catalog.
     * Where neither says, the answer is yes: unknown is not a reason to take
     * a control away. The root node is the source of everything in its tree.
     *
     * @param string $name Extension directory name
     * @return bool
     */
    public function isShipped($name) {
        if (MarketplaceClient::is_root()) {
            return true;
        }
        if (PackageSignature::carriesTrustedListing($this->getExtensionPath($name))) {
            return true;
        }
        try {
            $published = MarketplaceClient::published_names($this->extension_type . 's');
        } catch (Throwable $e) {
            error_log('isShipped: catalog lookup failed: ' . $e->getMessage());
            return true;
        }
        return $published === null || in_array((string)$name, $published, true);
    }

    /**
     * Why a local fork of this package may not be made on this site, as the
     * sentence for the operator; '' when it may
     * (specs/republish_checks_packages_first.md D5).
     *
     * Two kinds of site hold every package exactly as their release has it.
     * The site releases come from: its tree is the release, no deploy lands
     * there to leave a fork alone, and the mark would be an uncommitted change
     * in the tree that follows the public repository. And a site that passes
     * on the release it received (DeploymentHelper::republishes()): a fork
     * there is not what it received, and its publish refuses to pass it on.
     *
     * Asked wherever a fork is made: the Updates from Joinery switch and Keep
     * my changes (the page's POST, and the root request it queues), and an
     * upload (the page, and the installer). Turning updates back on is never
     * asked: it is the way out of a fork that is already there.
     *
     * What a republishing site's release holds is what its statement names
     * (ReleaseProvenance); where the release carries no statement, a folder
     * whose listing a trusted key signed. Both are files on this machine, so
     * root, which asks this too, never asks the network.
     *
     * @param string $name Extension directory name
     * @return string
     */
    public function forkRefusal($name) {
        $name = (string)$name;
        $origin = DeploymentHelper::isOriginNode();
        $republishes = !$origin && DeploymentHelper::republishes();
        if (!$origin && !$republishes) {
            return '';
        }
        $dir = $this->getExtensionPath($name);
        // No release ships a sandboxed plugin, and none carries the mark.
        if ($this->extension_type === 'plugin' && class_exists('SandboxPlugins') && SandboxPlugins::isSandboxedDir($dir)) {
            return '';
        }
        $held = $republishes && self::releaseHolds($this->extension_type, $name, ReleaseProvenance::running(),
            DeploymentHelper::runningVersion(), $dir);
        return self::forkRefusalAnswer($this->extension_type, $name, $origin, $republishes, is_dir($dir), $held);
    }

    /**
     * Whether the release a site runs holds this package.
     *
     * The release's statement names every plugin and theme it holds
     * (ReleaseProvenance::read()'s `packages`), and it is the statement of
     * the running release only when its version is the running one. Where
     * the release carries no statement, the package's own folder answers: a
     * listing a trusted key signed is one of ours, changed here since or not.
     *
     * @param string      $type            'plugin' or 'theme'
     * @param string      $name
     * @param array|null  $running         ReleaseProvenance::running()
     * @param string      $running_version DeploymentHelper::runningVersion()
     * @param string      $dir             the package's folder on this site
     * @param string|null $keys_file       the key file; the node's own when null (a test's own)
     * @return bool
     */
    public static function releaseHolds($type, $name, $running, $running_version, $dir, $keys_file = null) {
        if (is_array($running) && is_array($running['packages'] ?? null)
                && (string)($running['version'] ?? '') !== '' && (string)$running['version'] === (string)$running_version) {
            return array_key_exists((string)$name, (array)($running['packages'][$type] ?? array()));
        }
        return is_dir($dir) && PackageSignature::carriesTrustedListing($dir, $keys_file);
    }

    /**
     * forkRefusal(), with its facts passed in. Pure.
     *
     * @param string $type        'plugin' or 'theme'
     * @param string $name
     * @param bool   $origin      this is the site releases come from
     * @param bool   $republishes this site passes on the release it received
     * @param bool   $on_disk     the package's folder is on this site
     * @param bool   $held        the release this site runs holds the package
     * @return string
     */
    public static function forkRefusalAnswer($type, $name, $origin, $republishes, $on_disk, $held) {
        if ($origin) {
            return $on_disk
                ? "This is the site releases come from. Its copy of $type '$name' is the one every site receives, "
                    . "so it cannot be a local fork. Nothing was changed."
                : '';
        }
        if ($republishes && $held) {
            return "This site passes each release on to the sites that upgrade from it, exactly as it received it. "
                . "A local fork of $type '$name' here would stop that. Make the fork on a site no other site upgrades from. "
                . "Nothing was changed.";
        }
        return '';
    }

    /**
     * The sentence for a caller that would put another copy over a local
     * fork, with the one way past it.
     *
     * @param string $name Extension directory name
     * @return string
     */
    public function localForkRefusal($name) {
        $page = $this->extension_type === 'theme' ? 'Themes' : 'Plugins';
        return "Cannot replace {$this->extension_type} '$name': it is a local fork "
            . "(its manifest says receives_upgrades: false, so deploys leave it alone). "
            . "To take the shipped version instead, turn on Updates from Joinery on the $page page first.";
    }

    /**
     * Write receives_upgrades into the live manifest. This is the fork mark:
     * false means the deploy preserves this directory whatever the incoming
     * archive says, true means the next deploy replaces it. The row follows
     * on the next sync. The manifest is in the code tree, so from the web
     * this is reached through the set_receives_upgrades root request; the
     * installer calls it directly, as root, for an uploaded package.
     *
     * A directory with no manifest gets a stub naming itself, so an on-disk
     * extension the operator chose to keep is kept.
     *
     * The fork's record follows the mark (ForkRecord, fork_record.md
     * D5): written when the mark is, removed when updates come back on.
     *
     * So do the originals the site keeps for the fork (ForkOriginal,
     * fork_combine_on_deploy.md D10). A package that becomes a fork here has
     * the original it starts from kept before the mark is written, so its
     * manifest is kept as shipped even where the mark cannot be set in
     * place; they go when updates come back on.
     *
     * @param string $name Extension directory name
     * @param bool $receives_upgrades
     * @param string|null $keys_file The key file the record is checked against; the node's own when null
     * @return int|false Bytes written, or false when the manifest cannot be read or written
     */
    public function writeManifestReceivesUpgrades($name, $receives_upgrades, $keys_file = null) {
        $manifest_path = $this->getExtensionPath($name) . '/' . $this->manifest_filename;
        $was_fork = false;

        if (!file_exists($manifest_path)) {
            $manifest = array(
                'name' => $name,
                'version' => '1.0.0',
                'receives_upgrades' => (bool)$receives_upgrades,
                'included_in_publish' => true
            );
            $this->keepOriginal($name, (bool)$receives_upgrades, $was_fork);
        } else {
            $contents = (string)file_get_contents($manifest_path);
            $manifest = json_decode($contents, true);
            if (!is_array($manifest)) {
                return false;
            }
            $was_fork = array_key_exists('receives_upgrades', $manifest) && $manifest['receives_upgrades'] === false;
            $this->keepOriginal($name, (bool)$receives_upgrades, $was_fork);
            // The one value changed in place, every other byte kept: the
            // manifest is a signed file, so writing back the value it shipped
            // with must give back the bytes that were signed, or the package
            // reads as edited (specs/local_edits_detected.md). Re-encoded
            // only when the member is missing or the in-place edit did not
            // land on the top-level member.
            $in_place = self::manifestWithMark($contents, (bool)$receives_upgrades);
            $check = $in_place !== null ? json_decode($in_place, true) : null;
            if (is_array($check) && ($check['receives_upgrades'] ?? null) === (bool)$receives_upgrades
                && array_diff_key($check, array('receives_upgrades' => 1)) == array_diff_key($manifest, array('receives_upgrades' => 1))) {
                $written = file_put_contents($manifest_path, $in_place);
                $this->recordFork($name, (bool)$receives_upgrades, $was_fork, $written !== false, $keys_file);
                return $written;
            }
            $manifest['receives_upgrades'] = (bool)$receives_upgrades;
        }

        $written = file_put_contents($manifest_path, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        $this->recordFork($name, (bool)$receives_upgrades, $was_fork, $written !== false, $keys_file);
        return $written;
    }

    /**
     * A manifest's text with the fork mark set to $value and every other byte
     * kept, or null when the text holds no mark to set. The one place that
     * knows how the mark is written: the writer above sets it with this, and
     * ForkRecord asks whether a manifest is the signed one but for its mark.
     *
     * @param string $contents A plugin.json or theme.json, as text
     * @param bool $value
     * @return string|null
     */
    public static function manifestWithMark($contents, $value) {
        $out = preg_replace('/("receives_upgrades"\s*:\s*)(true|false)/', '${1}' . ($value ? 'true' : 'false'), (string)$contents, 1, $count);
        return $count === 1 && is_string($out) ? $out : null;
    }

    /**
     * The original a fork starts from, kept before its mark is written
     * (ForkOriginal::started()): for a package that is not a fork yet and is
     * about to be marked one. A package that already is a fork keeps what it
     * has, and writing true keeps nothing.
     *
     * @param string $name Extension directory name
     * @param bool $receives_upgrades What the mark is about to say
     * @param bool $was_fork Whether the manifest says false now
     */
    protected function keepOriginal($name, $receives_upgrades, $was_fork) {
        if (!$receives_upgrades && !$was_fork) {
            ForkOriginal::started(dirname($this->getExtensionPath($name)), (string)$name);
        }
    }

    /**
     * The fork's record, after the mark is written. Updates on: the record
     * goes, so a package nothing else changed reads as shipped again, and so
     * do the originals kept for the fork. A fork
     * just made: whatever lies under the record's name is not this site's
     * word about this fork (a restore, a site copy or a failed removal left
     * it), so it goes first, and the signed list is asked about with
     * today's keys. A fork that already was one keeps a record that stands.
     * A mark that could not be written on a package that was no fork leaves
     * no fork, so the originals kept for one a moment ago go.
     *
     * @param string $name Extension directory name
     * @param bool $receives_upgrades What the mark now says
     * @param bool $was_fork Whether the manifest said false before this write
     * @param bool $written Whether the mark's write succeeded
     * @param string|null $keys_file The key file; the node's own when null
     */
    protected function recordFork($name, $receives_upgrades, $was_fork, $written, $keys_file = null) {
        $dir = $this->getExtensionPath($name);
        if (!$written) {
            if (!$receives_upgrades && !$was_fork) {
                ForkOriginal::forget(dirname($dir), (string)$name);
            }
            return;
        }
        if ($receives_upgrades) {
            ForkRecord::forget($dir);
            ForkOriginal::forget(dirname($dir), (string)$name);
            return;
        }
        if (!$was_fork) {
            ForkRecord::forget($dir);
        }
        ForkRecord::keep($dir, $keys_file);
    }

    /**
     * Get existing extension by name
     * @param string $name Extension name
     * @return object|null Extension model or null if not found
     */
    protected function getExistingByName($name) {
        $model_class = $this->model_class;
        $method_name = 'get_by_' . $this->extension_type . '_name';

        // Use the specific static method if it exists
        if (method_exists($model_class, $method_name)) {
            return call_user_func(array($model_class, $method_name), $name);
        }

        // Fallback to GetByColumn
        return call_user_func(array($model_class, 'GetByColumn'), $this->table_prefix . '_name', $name);
    }

    /**
     * Load metadata from the extension manifest into the model.
     * Reads and validates the manifest file; sets the install_error field on failure.
     *
     * Returns the parsed metadata array on success, or false on failure.
     * Subclasses should call parent::loadMetadataIntoModel() first and check the return value.
     *
     * @param object $model Extension model
     * @param string $name Extension name
     * @return array|false Parsed metadata array on success, false on failure
     */
    protected function loadMetadataIntoModel($model, $name) {
        $manifest_path = $this->getExtensionPath($name) . '/' . $this->manifest_filename;
        $error_field = $this->table_prefix . '_install_error';

        if (!file_exists($manifest_path)) {
            $model->set($error_field, "Missing {$this->manifest_filename}");
            error_log("{$this->extension_type} '$name': missing {$this->manifest_filename}");
            return false;
        }

        $metadata = json_decode(file_get_contents($manifest_path), true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $error = "Invalid {$this->manifest_filename}: " . json_last_error_msg();
            $model->set($error_field, $error);
            error_log("{$this->extension_type} '$name': $error");
            return false;
        }

        if (!$metadata || !is_array($metadata)) {
            $error = "Empty or invalid {$this->manifest_filename}";
            $model->set($error_field, $error);
            error_log("{$this->extension_type} '$name': $error");
            return false;
        }

        // Clear any prior install error
        $model->set($error_field, null);
        return $metadata;
    }

    // Abstract methods that subclasses must implement
    abstract protected function getAdditionalReservedNames();
    abstract protected function findAndValidateManifest($temp_dir);
    abstract protected function getDefaultStatus();
    abstract protected function updateExistingMetadata($model, $name);
}
?>
