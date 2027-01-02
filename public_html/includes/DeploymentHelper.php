<?php
/**
 * DeploymentHelper - Shared deployment utilities for upgrade.php and build_dev_from_source.sh
 *
 * Provides validation, rollback, and theme/plugin preservation functionality
 * used by both web-based (upgrade.php) and command-line (build_dev_from_source.sh) deployment systems.
 *
 * @version 1.34 - unpackArchive(): the one way root unpacks a release or a package; what comes out is this account's
 *                 own, files and folders alone. downloadPackage() takes exactly the one folder asked for, checked
 *                 before it is moved into place. restoreSelfUpdateFiles() removes the staging folder whole, and
 *                 copyPreservedToStaging() names everything it put in staging (kept)
 * @version 1.33 - copyPreservedToStaging(): the copy a release brings of a local fork is kept beside the fork as
 *                 .original/<name>.next instead of being thrown away, and the originals a site keeps for its forks
 *                 are carried, for forks only (carryOriginals(); specs/fork_combine_on_deploy.md D10)
 * @version 1.32 - setAsidePackage() and pruneReplacedCopies(): a replaced plugin or theme is kept in .replaced/,
 *                 where nothing that lists the packages meets it, and a deploy carries it (carryReplacedCopies())
 * @version 1.31 - republishes(): a site other sites upgrade from whose publish passes on the release it received
 *                 (specs/republish_checks_packages_first.md D1)
 * @version 1.30 - restoreSelfUpdateFiles() tries the upgrade lock five times within a second: a converger's tick that
 *                asked at that instant left the files a self-update had replaced where they were
 * @version 1.29 - a preserved failed deployment gets no .htaccess: Apache reads none, and serves nothing beside a
 *                 site's public_html (host_housekeeping.sh section 1d)
 * @version 1.28 - every php it starts is the CLI php (cliPhp()): under the web server PHP_BINARY is php-fpm, so the
 *                fast syntax pass never ran there and every file took the slow one
 * @version 1.27 - preserveReason() reads an Updates from Joinery mark root has not written yet (queuedUpdateMarks()):
 *                 an upgrade in the minute after Keep my changes replaced the edit it was pressed to keep
 * @version 1.26 - readCompatibility() and runCompatibilityTool(): before the swap, what each plugin names of the
 *                 plugins it is built on is read with the staged release's reader, and the running release's
 *                 utils/plugin_compatibility.php switches off what no longer fits; a rollback ends by putting that
 *                 back. copyPreservedToStaging() names the plugins it kept (plugins_kept)
 * @version 1.25 - publishes(): a site another management node manages never writes a new release number; it
 *                republishes what it received, or has nothing to publish (specs/release_from_one_page.md WP1)
 * @version 1.24 - deliveredVersion(), atOrBelowDelivered() and nextReleasePatch(): a number upstream delivered, and every one below it, is spent, with or without a release row here
 * @version 1.23 - asWebUser()'s command and the bootstrap test close descriptor 9 (NO_RUNNER_LOCK): a web-user child is
 *                never handed the runner lock a root caller's ancestor holds (specs/root_loads_no_plugin_class.md WP9)
 * @version 1.22 - swapLiveTree()'s settle may be a fraction of a second (a test's is)
 * @version 1.21 - asWebUser() starts the command with a clean environment (WEB_USER_ENV): root's is not the web user's to read
 * @version 1.20 - asWebUser(): a command that loads plugin code runs as the web user when this process is root,
 *                and is refused where the switch cannot be made; schemaAhead() runs its update_database
 *                through it, opening the staging directory to the web user's group for that one run
 *                (specs/no_plugin_root.md G8)
 * @version 1.19 - validatePHPSyntax() compiles the whole tree in one opcache child process and re-checks
 *                with php -l only the files that refused, as the deploy-tier syntax sweep does: seconds for a
 *                release, where a php -l process per file took over a minute.
 *                The child runs with display_errors off and opcache.file_cache empty, and only lines naming a
 *                listed file count as suspects (reviewer2 B1, B2).
 * @version 1.18 - fetchReleaseManifest(): the upgrade source's ?serve-upgrade manifest, asked again after a
 *                network error, a 5xx, a 429 or an answer that is not JSON (3 retries, 5/15/30 s apart), and
 *                naming the HTTP status or the network error when it gives up (install_bundle.php, B7 11-27)
 * @version 1.17 - servedVersion() takes a moment: the release served then, which a node that started its
 *                 upgrade then installs even when a newer one is published before it finishes
 * @version 1.16 - isUpgradeServer(): an active Server Manager makes a site an upgrade server only once it has
 *                 published a release; before that only the upgrade_server_active setting does
 * @version 1.15 - the dead sparse-fetch, preserve-across-deploy and createBackup functions are gone: no caller
 *                 in the tree, and createBackup handed two unescaped paths to cp (specs/shell_command_audit.md C1)
 * @version 1.14 - servedVersion(): the release this site's ?serve-upgrade offers, which is what its nodes
 *                install; it can be older than the release the site itself runs
 * @version 1.13 - swapLiveTree(): the staged tree moves in behind a holding serve.php that answers 503, and the
 *                 release's serve.php replaces it by rename(), so public_html is never without its entry script;
 *                 performRollback() refuses a backup with no real serve.php (backupIsRelease())
 * @version 1.12 - schemaAhead() sets the release's own config/ (it ships default_Globalvars_site.php) aside for
 *                 the run and puts it back; it refused to run beside it, so 0.8.523 added nothing ahead
 * @version 1.11 - schemaAhead(): the staged release's missing tables and columns are added before its
 *                 code goes live, by its own update_database.php --schema-ahead with the site's config/ and
 *                 vendor/ lent beside it
 * @version 1.10 - a rollback puts the whole previous release back: public_html from public_html_last, and the
 *                 maintenance_scripts and RELEASE_MANIFEST(.sig) the deploy replaced from public_html_last/.release_last,
 *                 which upgrade.php keeps there before it touches either (keepPreviousRelease / restorePreviousRelease)
 * @version 1.9 - testPluginLoading() is gone: it looked for a _class.php in each plugin folder, which no plugin has
 * @version 1.8 - preserveReason() asks SandboxPlugins only where the running core has it; on a core
 *                from before it, the self-updated copy of this file fataled mid-upgrade
 * @version 1.7 - servesReleases(): a site other sites upgrade from, which takes every package its source
 *                publishes (utils/upgrade.php 1.19)
 * @version 1.6 - preserveReason(): a sandboxed plugin folder is always kept (SandboxPlugins); no release ships one
 * @version 1.5 - keepSelfUpdateOriginals() / restoreSelfUpdateFiles(): the deployment files a self-update replaced
 *                are put back when the run ends without deploying (utils/upgrade.php 1.15)
 * @version 1.4 - deployRoot() names upgrades/ and upgrade_archives/, which utils/upgrade.php keeps there
 * @version 1.3 - performRollback() keeps only the newest failed deployment, removing older
 *                public_html_failed_* trees before preserving the current one.
 * @version 1.2 - performRollback() sets the restored tree's permissions through fix_permissions.sh.
 *                It ran chown -R www-data:user1 and chmod -R 775 over public_html: the pool
 *                owned every file it executes where user1 exists, and the chown failed
 *                outright on every server built without a user1 group.
 * @version 1.1 - preserveReason(): a live manifest saying receives_upgrades:
 *                false is a local fork and is preserved whatever the incoming
 *                archive says (specs/package_replace_on_upload.md WP3)
 */

class DeploymentHelper {

    // ============================================
    // DEPLOYMENT TOPOLOGY
    // ============================================

    /**
     * True on an instance that PUBLISHES upgrades, false on one that consumes them.
     *
     * The distinction matters wherever a control edits a file the upgrade replaces
     * wholesale: on a consuming install the edit is discarded at the next upgrade,
     * so the control has no business being there.
     *
     * A publishing instance says so with the upgrade_server_active setting. A
     * site running Server Manager that has already published a release is one
     * too, setting or not: its nodes and the sites that upgrade from it depend on
     * what it serves. A Server Manager site that has never published is a
     * management node for its own sites and nothing more; it serves no releases
     * and offers no Publish until the setting is turned on.
     *
     * It lives HERE, and not in a general core helper, because upgrade.php is one
     * of its callers. The four deployment files self-update as a unit ahead of the
     * rest of a release, so during that window the new upgrade.php is running
     * against the OLD core — and a predicate defined anywhere else would be an
     * undefined method that aborts the upgrade before it can deliver its own fix.
     * Anything upgrade.php calls must travel in that same set.
     */
    public static function isUpgradeServer() {
        try {
            $settings = Globalvars::get_instance();
            if ($settings->get_setting('upgrade_server_active')) return true;
        } catch (Throwable $e) {
            // Settings unavailable (very early boot) — fall through to the plugin check.
        }

        if (!class_exists('PluginHelper')) {
            require_once(PathHelper::getIncludePath('includes/PluginHelper.php'));
        }
        if (!PluginHelper::isPluginActive('server_manager')) return false;
        try {
            $q = DbConnector::get_instance()->get_db_link()->query('SELECT 1 FROM upg_upgrades LIMIT 1');
            return $q !== false && $q->fetchColumn() !== false;
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * Whether this deployment is the origin the estate is published from.
     *
     * Lives here rather than on MarketplaceClient because upgrade.php asks it,
     * and upgrade.php self-updates AHEAD of the rest of a release: on that pass
     * a new upgrade.php runs against the site's OLD core, where anything added
     * to a core class in the same release does not exist yet. Only the four
     * deployment files travel together, so only they can be called. The
     * is_root() helper on MarketplaceClient defers here, so there is one rule.
     * A test asserts these four files never name that class at all.
     */
    public static function isOriginNode() {
        try {
            $settings = Globalvars::get_instance();
            $root = self::normalizeDeploymentHost((string)$settings->get_setting('root_node'));
            if ($root === '') return false;   // no origin named — nobody is it
            return self::normalizeDeploymentHost((string)$settings->get_setting('webDir')) === $root;
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * True on a site other sites upgrade from: it is an upgrade server and has
     * published a release, which is when its ?serve-upgrade answers.
     *
     * Such a site republishes what is on its own disk (publish_upgrade.php
     * walks plugins/ and theme/), so its upgrade takes every package its
     * source publishes, installed here or not. A package missing from its disk
     * is missing from every release it serves, and each site downstream that
     * runs one keeps its old copy against the new core.
     *
     * Lives here for the reason isOriginNode() does: upgrade.php asks it.
     */
    public static function servesReleases() {
        if (!self::isUpgradeServer()) return false;
        try {
            $q = DbConnector::get_instance()->get_db_link()->query('SELECT 1 FROM upg_upgrades LIMIT 1');
            return $q !== false && $q->fetchColumn() !== false;
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * True on a site that passes on the release it received: other sites
     * upgrade from it (isUpgradeServer()) and a publish from it is not a new
     * release. dev and getjoinery are such sites, and so is anyone's
     * management node that another node upgrades.
     *
     * It serves exactly what it received, so it holds no local fork of a
     * package its release holds (AbstractExtensionManager::forkRefusal()).
     * Asked with isUpgradeServer() and not servesReleases(), so that a site
     * set up to pass releases on is covered before its first publish: a fork
     * made then would stop that publish.
     *
     * publishes() answers "new" when settings cannot be read, so such a site
     * is not taken for one of these. Its publish then refuses the fork
     * itself, before it writes anything (TreeManifestPublisher::republish_packages()).
     */
    public static function republishes() {
        return self::isUpgradeServer() && self::publishes() !== self::PUBLISHES_NEW;
    }

    /**
     * The release this site offers the sites that upgrade from it: the newest
     * row in upg_upgrades, the one its ?serve-upgrade answers with. '' when it
     * serves none.
     *
     * A release is applied here and published from here as two separate steps,
     * so this can be older than the version the site itself runs. A node that
     * upgrades from here installs THIS, not the running version.
     *
     * $at (a UTC time as stored) asks what was served then: the newest release
     * published at or before it. A node that began upgrading then fetched that
     * one, whatever was published while it ran.
     */
    public static function servedVersion(?string $at = null): string {
        if (!self::isUpgradeServer()) return '';
        try {
            $db = DbConnector::get_instance()->get_db_link();
            if ($at !== null && $at !== '') {
                $q = $db->prepare('SELECT upg_major_version, upg_minor_version, upg_patch_version FROM upg_upgrades '
                    . 'WHERE upg_create_time <= ? ORDER BY upg_upgrade_id DESC LIMIT 1');
                $q->execute([$at]);
            } else {
                $q = $db->query(
                    'SELECT upg_major_version, upg_minor_version, upg_patch_version FROM upg_upgrades ORDER BY upg_upgrade_id DESC LIMIT 1');
            }
            $row = $q ? $q->fetch(PDO::FETCH_NUM) : false;
            return $row ? implode('.', array_map('strval', $row)) : '';
        } catch (Throwable $e) {
            return '';
        }
    }

    /** Reduce a host to the form these comparisons use: no scheme, port, path or www. */
    public static function normalizeDeploymentHost($host) {
        $host = strtolower(trim((string)$host));
        $host = preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $host);
        $host = explode('/', $host)[0];
        $host = preg_replace('/:\d+$/', '', $host);
        return preg_replace('/^www\./', '', $host);
    }

    /**
     * Whether this deployment may mint a NEW release number.
     *
     * Only the site where the code was written may. Everywhere else a publish
     * is a *re*publish of what arrived from upstream, and minting a number
     * there produces two different trees carrying one version — which nothing
     * downstream can tell apart, and which neither site detects, because the
     * duplicate check reads the local upgrades table and neither has seen the
     * other's row.
     *
     * The question is local and needs no configuration: is the code running
     * here exactly the code upstream handed me? `upgrade_received_version` is
     * stamped by upgrade.php with each version it applies, so a site whose
     * VERSION still matches it has authored nothing since. A site that has
     * never received anything, or whose tree has moved past what it received,
     * is authoring and mints freely — which is every independent deployment,
     * configured with nothing.
     *
     * Deliberately NOT read from `upgrade_source`: that records where a site
     * was installed from, not who authors its code. Deliberately not read from
     * estate topology either — knowing which site is the origin would mean
     * every node had to be told, and being told is a thing that can be missed.
     *
     * The origin itself is the one exception. Its ability to mint should not
     * hang on never having received an upgrade — a restore or a single
     * accidental upgrade.php run would stamp a received version and silently
     * refuse it forever. `root_node` is already set there (and only there),
     * so the escape costs the rest of the estate nothing: everywhere else it
     * is empty, isOriginNode() is false, and the local rule decides.
     */
    public static function mayMintReleaseVersion() {
        return self::publishes() === self::PUBLISHES_NEW;
    }

    /** A publish here writes a new release number. */
    const PUBLISHES_NEW = 'new';
    /** A publish here republishes the release this site received, under its number. */
    const PUBLISHES_RECEIVED = 'received';
    /** This site has nothing it may publish. */
    const PUBLISHES_NOTHING = 'nothing';

    /**
     * What a publish from this site is: a new release, the release it
     * received, or nothing.
     *
     * One rule is added to the local one above. A site whose agent answers to
     * ANOTHER management node never writes a new number: that node upgrades
     * it, so the code it runs is that node's to hand it, and a number written
     * here would be a second tree under a number its source will write later.
     * Such a site republishes while it runs exactly what it received, and
     * publishes nothing while it does not (its tree was edited, or an upgrade
     * stopped half way): there is no signed release to pass on.
     *
     * Read from `agent_join_state`, which this site's own agent writes when
     * it connects: nothing to configure, and a clone or a restore carries it.
     * It is this site's own setting, so this is a guard against an accident.
     * What stops a site publishing what it should not is that it holds no
     * signing key.
     */
    public static function publishes() {
        try {
            $settings = Globalvars::get_instance();
            return self::publishAnswer(self::isOriginNode(), self::managerHost(),
                (string)$settings->get_setting('upgrade_received_version'), self::runningVersion());
        } catch (Throwable $e) {
            return self::PUBLISHES_NEW;   // settings unavailable — never block a publish over this
        }
    }

    /**
     * publishes(), with its facts passed in. Pure.
     *
     * @param bool   $origin       this site is the origin (isOriginNode())
     * @param string $manager_host the other management node this site's agent answers to, '' when none
     */
    public static function publishAnswer($origin, $manager_host, $received_version, $running_version) {
        if ($origin) return self::PUBLISHES_NEW;
        $received = trim((string)$received_version);
        $running  = trim((string)$running_version);
        if (trim((string)$manager_host) !== '') {
            return ($received !== '' && $received === $running) ? self::PUBLISHES_RECEIVED : self::PUBLISHES_NOTHING;
        }
        return self::mintingAllowed($received, $running) ? self::PUBLISHES_NEW : self::PUBLISHES_RECEIVED;
    }

    /**
     * The host of the management node this site's agent is connected to,
     * when that is another site; '' when it is managed by nobody or by
     * itself. The agent's join state, read here and not through the Server
     * Manager plugin's model: this file travels with the deployment set.
     */
    public static function managerHost() {
        try {
            $settings = Globalvars::get_instance();
            $state = json_decode((string)$settings->get_setting('agent_join_state'), true);
            if (!is_array($state) || ($state['status'] ?? '') !== 'connected') return '';
            $manager = self::normalizeDeploymentHost((string)($state['url'] ?? ''));
            $own = self::normalizeDeploymentHost((string)$settings->get_setting('webDir'));
            return ($manager !== '' && $manager !== $own) ? $manager : '';
        } catch (Throwable $e) {
            return '';
        }
    }

    /** Why this site has nothing to publish, for the publisher, the page and the root request; '' when it has. */
    public static function nothingToPublishText() {
        if (self::publishes() !== self::PUBLISHES_NOTHING) return '';
        $received = '';
        try {
            $received = trim((string)Globalvars::get_instance()->get_setting('upgrade_received_version'));
        } catch (Throwable $e) {
        }
        $running = self::runningVersion();
        return 'This site is managed by ' . self::managerHost() . ', which upgrades it, and it does not run the release it '
            . 'received (it runs ' . ($running !== '' ? $running : 'an unreadable version') . ' and received '
            . ($received !== '' ? $received : 'none') . '), so it has nothing to publish. Upgrade it from '
            . self::managerHost() . ' first.';
    }

    /**
     * The VERSION file, read directly so this stays inside the self-updating
     * deployment set. Sites upgraded from tarballs that predate VERSION have
     * no file; for them the `system_version` setting is the same fact.
     */
    public static function runningVersion() {
        $file = PathHelper::getIncludePath('VERSION');
        if (is_file($file)) {
            $v = trim((string)file_get_contents($file));
            if ($v !== '') return $v;
        }
        try {
            return trim((string)Globalvars::get_instance()->get_setting('system_version'));
        } catch (Throwable $e) {
            return '';
        }
    }

    /**
     * The decision above, with both versions passed in.
     *
     * Split out so the rule can be tested exhaustively: the site that runs the
     * tests authors its own code, so the interesting answer — the refusal —
     * never occurs there and would otherwise go unexercised.
     *
     * @param string $received_version Version upstream last delivered; empty if never
     * @param string $running_version  Version in this tree's VERSION file
     */
    public static function mintingAllowed($received_version, $running_version) {
        $received = trim((string)$received_version);
        $running  = trim((string)$running_version);
        if ($received === '') return true;   // nothing was ever handed here
        if ($running === '') return false;   // received something, running version unreadable —
                                             // cannot show authorship, and minting is the
                                             // unrecoverable direction
        return $received !== $running;       // the tree has moved past it
    }

    /**
     * Is $version the number upstream last delivered here? Such a number is
     * spent: its release exists upstream, whatever release rows this site
     * holds. A box that becomes the origin was installed from the one before
     * it, and may hold no row for the release it runs.
     */
    public static function deliveredVersion($received_version, $version) {
        $received = trim((string)$received_version);
        return $received !== '' && $received === trim((string)$version);
    }

    /**
     * Is $version at or below the number upstream last delivered here? Every
     * number up to that one was minted by the box this site took its code
     * from, so none of them is this site's to give a release.
     */
    public static function atOrBelowDelivered($received_version, $version) {
        $received = trim((string)$received_version);
        $version  = trim((string)$version);
        if ($received === '' || $version === '') return false;
        return version_compare($version, $received, '<=');
    }

    /**
     * The patch number a publish with no version given uses on a site that
     * may mint, from the VERSION it runs: the same number when it names a
     * release prepared and never published (no row, not delivered from
     * upstream), the next one otherwise.
     *
     * @param int    $patch            VERSION's patch number
     * @param bool   $has_row          a release row for VERSION exists here
     * @param string $received_version what upstream last delivered; empty if never
     * @param string $running_version  VERSION
     */
    public static function nextReleasePatch($patch, $has_row, $received_version, $running_version) {
        $spent = $has_row || self::deliveredVersion($received_version, $running_version);
        return $spent ? (int)$patch + 1 : (int)$patch;
    }

    // ============================================
    // VALIDATION METHODS
    // ============================================

    /**
     * Validate PHP syntax on all files in directory
     * @param string $directory Directory to validate
     * @return array ['success' => bool, 'errors' => array, 'files_checked' => int]
     *               Each error: ['file' => string, 'line' => int, 'message' => string, 'type' => 'syntax']
     */
    public static function validatePHPSyntax($directory) {
        $result = [
            'success' => true,
            'errors' => [],
            'files_checked' => 0
        ];

        if (!is_dir($directory)) {
            $result['success'] = false;
            $result['errors'][] = [
                'file' => $directory,
                'line' => 0,
                'message' => 'Directory does not exist',
                'type' => 'syntax'
            ];
            return $result;
        }

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS)
        );

        $paths = [];
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') continue;
            $paths[] = $file->getPathname();
        }
        $result['files_checked'] = count($paths);

        // Two passes, as tests/deploy/syntax_sweep_test.php does. Pass 1 compiles
        // every file in one child process with opcache forced on: a couple of
        // seconds for the whole release, against about a minute and a half for a
        // php -l process per file on a small node. Compiling is not running — no
        // statement executes. Pass 2 re-checks each file pass 1 refused with
        // php -l on its own, because one process shares one symbol table and two
        // files that declare the same function (a plugin's profile_logic.php and
        // core's, never loaded together) collide there without being broken.
        // When pass 1 cannot run (no opcache, or the child died), every file
        // takes pass 2. The child's own php.ini is overruled where it would
        // change the answer: display_errors off, so a compile message is not
        // printed among the paths; opcache.file_cache empty, so a cached compile
        // of an earlier file at the same staging path is never the answer.
        $suspect = $paths;
        $list_file = tempnam(sys_get_temp_dir(), 'jy_syntax_');
        if ($list_file !== false && file_put_contents($list_file, implode("\n", $paths)) !== false) {
            $compiler = '$list = file(getenv("JY_SYNTAX_LIST"), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);'
                . 'if (!function_exists("opcache_compile_file") || !ini_get("opcache.enable_cli")) { echo "UNAVAILABLE\n"; exit(0); }'
                . 'set_error_handler(function () { return true; });'
                . 'foreach ($list as $p) { try { if (@opcache_compile_file($p) === false) echo $p, "\n"; } catch (\Throwable $e) { echo $p, "\n"; } }'
                . 'echo "DONE\n"; exit(0);';
            $compile_out = [];
            $compile_exit = 0;
            exec('JY_SYNTAX_LIST=' . escapeshellarg($list_file) . ' ' . self::cliPhp()
                . ' -d opcache.enable=1 -d opcache.enable_cli=1 -d opcache.file_cache= -d display_errors=0 -d log_errors=0'
                . ' -r ' . escapeshellarg($compiler) . ' 2>/dev/null',
                $compile_out, $compile_exit);
            @unlink($list_file);
            $compile_out = array_values(array_filter(array_map('trim', $compile_out), 'strlen'));
            // DONE as the last line is the proof the child walked the whole list;
            // without it pass 1 proves nothing and every file is re-checked.
            // Only a line that names a file on the list is a suspect: whatever
            // else the child printed (a message a php.ini sent to stdout) is not
            // a path, and php -l on it would read as a syntax error.
            if ($compile_exit === 0 && end($compile_out) === 'DONE' && !in_array('UNAVAILABLE', $compile_out, true)) {
                $suspect = array_values(array_intersect($compile_out, $paths));
            }
        }

        foreach ($suspect as $filepath) {
            $output = [];
            $return_var = 0;
            exec(self::cliPhp() . " -l " . escapeshellarg($filepath) . " 2>&1", $output, $return_var);

            if ($return_var !== 0) {
                // Parse error message for line number
                $line = 0;
                $message = implode(' ', $output);
                if (preg_match('/on line (\d+)/', $message, $matches)) {
                    $line = (int)$matches[1];
                }

                $result['errors'][] = [
                    'file' => $filepath,
                    'line' => $line,
                    'message' => $message,
                    'type' => 'syntax'
                ];
                $result['success'] = false;
            }
        }

        return $result;
    }

    /**
     * Test application bootstrap (PathHelper, Globalvars, DbConnector)
     * @param string $stage_dir Staging directory
     * @return array ['success' => bool, 'error' => string|null, 'components_loaded' => array]
     */
    public static function testBootstrap($stage_dir) {
        $result = [
            'success' => false,
            'error' => null,
            'components_loaded' => []
        ];

        // Create a test script to bootstrap the application
        $test_script = tempnam(sys_get_temp_dir(), 'bootstrap_test_');
        file_put_contents($test_script, "<?php
            error_reporting(E_ALL);
            \$components = [];

            try {
                // Try to load PathHelper
                if (file_exists('$stage_dir/includes/PathHelper.php')) {
                    require_once('$stage_dir/includes/PathHelper.php');
                    \$components[] = 'PathHelper';
                } else {
                    echo 'ERROR: PathHelper.php not found';
                    exit(1);
                }

                // Try to load Globalvars
                if (file_exists('$stage_dir/includes/Globalvars.php')) {
                    require_once('$stage_dir/includes/Globalvars.php');
                    \$components[] = 'Globalvars';
                } else {
                    echo 'ERROR: Globalvars.php not found';
                    exit(1);
                }

                // Try to load DbConnector
                if (file_exists('$stage_dir/includes/DbConnector.php')) {
                    require_once('$stage_dir/includes/DbConnector.php');
                    \$components[] = 'DbConnector';
                } else {
                    echo 'ERROR: DbConnector.php not found';
                    exit(1);
                }

                echo 'SUCCESS:' . implode(',', \$components);

            } catch (Error \$e) {
                echo 'ERROR: ' . \$e->getMessage();
                exit(1);
            } catch (Exception \$e) {
                echo 'EXCEPTION: ' . \$e->getMessage();
                exit(1);
            }
        ");

        $output = [];
        // The script loads the staged site, so a root process's copy goes on as
        // the web user (RootEntry): it is not handed the runner lock either.
        exec(self::cliPhp() . " " . escapeshellarg($test_script) . " 2>&1" . self::NO_RUNNER_LOCK, $output, $return_var);
        unlink($test_script);

        $output_text = implode("\n", $output);

        if (strpos($output_text, 'SUCCESS:') !== false) {
            $result['success'] = true;
            $components = str_replace('SUCCESS:', '', $output_text);
            $result['components_loaded'] = explode(',', trim($components));
        } else {
            $result['error'] = $output_text;
        }

        return $result;
    }

    /**
     * Validate extracted tarball has expected Joinery structure
     *
     * Performs heuristic checks to catch obvious issues:
     * - Required files/directories exist
     * - No suspicious files (binaries, symlinks)
     * - Critical files contain expected content
     *
     * Note: This cannot stop a sophisticated attacker who knows the codebase,
     * but catches wrong files, basic malware, and misconfigurations.
     *
     * @param string $stage_dir Staging directory containing extracted public_html
     * @return array ['success' => bool, 'errors' => array, 'warnings' => array]
     */
    public static function validateTarballStructure($stage_dir) {
        $result = [
            'success' => true,
            'errors' => [],
            'warnings' => []
        ];

        $public_html = $stage_dir;
        if (!is_dir($public_html)) {
            $result['success'] = false;
            $result['errors'][] = "Staging directory does not exist: $stage_dir";
            return $result;
        }

        // Required files that must exist
        $required_files = [
            'serve.php' => 'Front controller',
            'includes/PathHelper.php' => 'Core path helper',
            'includes/Globalvars.php' => 'Global settings',
            'includes/DbConnector.php' => 'Database connector',
            'includes/SessionControl.php' => 'Session management',
        ];

        // Required directories
        $required_dirs = [
            'includes' => 'Core includes',
            'data' => 'Data models',
            'views' => 'View templates',
            'adm' => 'Admin interface',
        ];

        // Check required directories
        foreach ($required_dirs as $dir => $description) {
            $path = $public_html . '/' . $dir;
            if (!is_dir($path)) {
                $result['success'] = false;
                $result['errors'][] = "Missing required directory: $dir ($description)";
            }
        }

        // Check required files
        foreach ($required_files as $file => $description) {
            $path = $public_html . '/' . $file;
            if (!file_exists($path)) {
                $result['success'] = false;
                $result['errors'][] = "Missing required file: $file ($description)";
            }
        }

        // If basic structure is missing, don't continue with deeper checks
        if (!$result['success']) {
            return $result;
        }

        // Sanity check critical files contain expected content
        $content_checks = [
            'includes/PathHelper.php' => 'class PathHelper',
            'includes/Globalvars.php' => 'class Globalvars',
            'serve.php' => 'RouteHelper',
        ];

        foreach ($content_checks as $file => $expected) {
            $path = $public_html . '/' . $file;
            $content = @file_get_contents($path, false, null, 0, 8192); // Read first 8KB
            if ($content === false) {
                $result['warnings'][] = "Could not read $file for validation";
            } elseif (strpos($content, $expected) === false) {
                $result['success'] = false;
                $result['errors'][] = "File $file does not contain expected content (looking for '$expected')";
            }
        }

        // Check for suspicious files (limit scan depth for performance)
        $suspicious_count = 0;
        $max_suspicious_report = 5;

        try {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($public_html, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST
            );
            $iterator->setMaxDepth(10); // Limit depth for performance

            foreach ($iterator as $file) {
                // Check for symlinks (can point outside archive)
                if (is_link($file->getPathname())) {
                    $suspicious_count++;
                    if ($suspicious_count <= $max_suspicious_report) {
                        $result['warnings'][] = "Symlink found: " . $file->getPathname();
                    }
                }

                // Check for ELF binaries (Linux executables)
                if ($file->isFile() && $file->isReadable()) {
                    $handle = @fopen($file->getPathname(), 'rb');
                    if ($handle) {
                        $magic = fread($handle, 4);
                        fclose($handle);
                        // ELF magic bytes: 0x7F 'E' 'L' 'F'
                        if ($magic === "\x7FELF") {
                            $suspicious_count++;
                            if ($suspicious_count <= $max_suspicious_report) {
                                $relative = str_replace($public_html . '/', '', $file->getPathname());
                                $result['warnings'][] = "Binary executable found: $relative";
                            }
                        }
                    }
                }
            }
        } catch (Exception $e) {
            $result['warnings'][] = "Could not complete file scan: " . $e->getMessage();
        }

        if ($suspicious_count > $max_suspicious_report) {
            $result['warnings'][] = "... and " . ($suspicious_count - $max_suspicious_report) . " more suspicious files";
        }

        // Warnings never fail the check. They are returned for the caller to show.
        return $result;
    }

    /**
     * Where an upgrade keeps its staging (upgrades/), its downloaded archives
     * (upgrade_archives/), the previous code (public_html_last) and a failed
     * deployment's code: a container's deploy volume, mounted at
     * SITE_DIR/deploy, where there is one; the site directory otherwise. The
     * volume is outside the site's disk allowance, so a site at its limit can
     * still be upgraded, and the previous code stays off the container's
     * capped writable layer (specs/multi_tenant_docker_hosts.md WP4 S11).
     * utils/upgrade.php applies the same rule inline, since it updates itself
     * ahead of this class.
     */
    public static function deployRoot($site_dir) {
        $site_dir = rtrim((string)$site_dir, '/');
        $deploy = $site_dir . '/deploy';
        return (is_dir($deploy) && is_writable($deploy)) ? $deploy : $site_dir;
    }

    /** What a staged tree is lent from its site for schemaAhead(): its settings and its packages. */
    const SCHEMA_AHEAD_LENT = array('config', 'vendor');

    /** The account every site's PHP pool runs as. */
    const WEB_USER = 'www-data';

    /**
     * What a command run as the web user starts with: nothing of root's
     * environment, which can carry keys and passwords the web user has no
     * business reading. The install scripts spell the same line.
     */
    const WEB_USER_ENV = '/usr/bin/env -i PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin HOME=/var/www LANG=C.UTF-8';

    /**
     * What closes the runner lock for a command's child. Root's shell scripts
     * hold their locks on descriptor 9 and every child inherits it: the
     * converger holds the host runner lock there while it carries out a root
     * request, an upgrade among them. A process that runs as the web user is
     * never handed it, or it could hold the lock after the run or let it go
     * during it. Closing a descriptor that is not open is no error.
     */
    const NO_RUNNER_LOCK = ' 9>&-';

    /**
     * A command that loads plugin code, as the web user.
     *
     * A plugin's data classes, migrations and hooks are the plugin's own code,
     * and a root process that loads them has handed root to whoever wrote
     * them, signed or not. A process that is not root is returned its command
     * unchanged: it is already not root. A root process gets the command run
     * as WEB_USER from $cwd, a directory that account can stand in.
     *
     * Where the switch cannot be made the command is refused, never run as
     * root: that would be the rule quietly not applying.
     *
     * $command is one program and its arguments, each already shell-escaped,
     * with no redirection; the caller appends its own. The command a root
     * process gets ends with NO_RUNNER_LOCK.
     *
     * Returns ['command' => string, 'refused' => why, or '' when it may run].
     */
    public static function asWebUser($command, $cwd) {
        $is_root = function_exists('posix_geteuid') ? (posix_geteuid() === 0) : (trim((string)shell_exec('id -u')) === '0');
        if (!$is_root) {
            return array('command' => $command, 'refused' => '');
        }
        $why = ', so this step was not run: it loads plugin code, which root does not run';
        if (!function_exists('posix_getpwnam') || posix_getpwnam(self::WEB_USER) === false) {
            return array('command' => '', 'refused' => "there is no '" . self::WEB_USER . "' account to run it as" . $why);
        }
        $in = 'cd ' . escapeshellarg((string)$cwd) . ' && ';
        if (is_executable('/usr/sbin/runuser')) {
            return array('command' => $in . '/usr/sbin/runuser -u ' . self::WEB_USER . ' -- ' . self::WEB_USER_ENV . ' ' . $command . self::NO_RUNNER_LOCK, 'refused' => '');
        }
        foreach (array('/usr/bin/su', '/bin/su') as $su) {
            if (is_executable($su)) {
                return array('command' => $in . $su . ' -s /bin/sh ' . self::WEB_USER . ' -c ' . escapeshellarg(self::WEB_USER_ENV . ' ' . $command) . self::NO_RUNNER_LOCK, 'refused' => '');
            }
        }
        return array('command' => '', 'refused' => 'neither runuser nor su is here to run it as ' . self::WEB_USER . $why);
    }

    /**
     * Add the staged release's missing tables and columns while the old code
     * still serves: the staged tree's own update_database.php --schema-ahead,
     * run against this site's database.
     *
     * A tree finds its site's settings and Composer packages beside it, in
     * SITE/config and SITE/vendor. Staged, beside it is the staging directory,
     * so the site's are lent there as links for this one run and taken back
     * after it (the packages are the running release's: the new release's
     * arrive after the swap, and schema code needs only what its classes
     * load). The staged tree's own cache/ and logs/ do not exist and are not
     * lent: nothing it builds (its class map names staged paths) can reach the
     * live site.
     *
     * The run loads every plugin data class, so it goes through asWebUser().
     * Where root's staging directory is closed to the web user, for this one run
     * its group is the web user's, read and enter only, and it is put back after.
     *
     * Returns ['ran' => bool, 'ok' => bool, 'changes' => [schema change lines],
     * 'output' => [transcript lines], 'reason' => why it did not run or failed].
     * Not running, or not succeeding, costs only the head start: the full run
     * after the swap adds whatever this did not, as it always has.
     */
    public static function schemaAhead($stage_location, $site_dir) {
        $stage_location = rtrim((string)$stage_location, '/');
        $site_dir = rtrim((string)$site_dir, '/');
        $result = array('ran' => false, 'ok' => false, 'changes' => array(), 'output' => array(), 'reason' => '');
        $script = $stage_location . '/public_html/utils/update_database.php';
        if (!is_file($script)) {
            $result['reason'] = 'the staged release has no utils/update_database.php';
            return $result;
        }
        // An update_database that does not know the flag ignores it and runs in
        // full: migrations and all, against the old code. Never before the swap.
        if (strpos((string)@file_get_contents($script), "'--schema-ahead'") === false) {
            $result['reason'] = 'the staged update_database.php has no --schema-ahead';
            return $result;
        }
        // What the release ships under a lent name (the core archive carries
        // config/default_Globalvars_site.php, for install.sh) is set aside for
        // the run and put back after it; upgrade.php itself never reads it.
        $lent = array();
        $aside = array();
        $give_back = function () use (&$lent, &$aside) {
            foreach ($lent as $link) {
                @unlink($link);
            }
            foreach ($aside as $path => $kept) {
                if (!file_exists($path) && !is_link($path)) {
                    @rename($kept, $path);
                }
            }
        };
        foreach (self::SCHEMA_AHEAD_LENT as $name) {
            $link = $stage_location . '/' . $name;
            $kept = $stage_location . '/.' . $name . '.staged';
            if (is_link($link)) {
                @unlink($link);
            }
            // A run killed before it gave back left the release's copy aside.
            if (!file_exists($link) && is_dir($kept) && !is_link($kept)) {
                @rename($kept, $link);
            }
            if (!is_dir($site_dir . '/' . $name)) {
                continue;
            }
            if (file_exists($link)) {
                if (!is_dir($link) || file_exists($kept) || is_link($kept) || !@rename($link, $kept)) {
                    $give_back();
                    $result['reason'] = 'could not set the release\'s own ' . $name . '/ aside at ' . $kept;
                    return $result;
                }
                $aside[$link] = $kept;
            }
            if (!@symlink($site_dir . '/' . $name, $link)) {
                $give_back();
                $result['reason'] = 'could not lend the site\'s ' . $name . ' to the staged tree at ' . $link;
                return $result;
            }
            $lent[] = $link;
        }
        $as_web = self::asWebUser('/usr/bin/php ' . escapeshellarg($script) . ' --schema-ahead', $stage_location . '/public_html');
        if ($as_web['refused'] !== '') {
            $give_back();
            $result['reason'] = $as_web['refused'];
            return $result;
        }
        // Only a root run switched accounts, and only then is the staging
        // directory one the web user cannot enter.
        $opened = null;
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $stat = @stat($stage_location);
            $web = posix_getpwnam(self::WEB_USER);
            if ($stat !== false && is_array($web)) {
                $opened = array('gid' => $stat['gid'], 'mode' => $stat['mode'] & 07777);
                @chgrp($stage_location, (int)$web['gid']);
                @chmod($stage_location, ($opened['mode'] | 0050) & ~0020);
            }
        }
        $output = array();
        $exit = 0;
        try {
            exec($as_web['command'] . ' 2>&1', $output, $exit);
        } finally {
            if ($opened !== null) {
                @chmod($stage_location, $opened['mode']);
                @chgrp($stage_location, $opened['gid']);
            }
            $give_back();
        }
        $result['ran'] = true;
        $result['ok'] = ($exit === 0);
        foreach ($output as $line) {
            if (strpos($line, 'UPDATE_DATABASE_RESULT: ') === 0) {
                $facts = json_decode(substr($line, strlen('UPDATE_DATABASE_RESULT: ')), true);
                $result['changes'] = is_array($facts) ? array_values((array)($facts['schema_changes'] ?? array())) : array();
                continue;
            }
            $result['output'][] = $line;
        }
        if (!$result['ok']) {
            $result['reason'] = 'update_database --schema-ahead exited ' . $exit;
        }
        return $result;
    }

    /** The live tree's one entry point: the vhost rewrites every request to it. */
    const ENTRY_SCRIPT = 'serve.php';

    /** Where swapLiveTree() keeps the live entry script while the holding one answers. */
    const HELD_ENTRY_SCRIPT = '.serve.php.held';

    /** A line only the holding script carries. */
    const HOLDING_MARKER = 'joinery-holding-script';

    /**
     * Swap the staged tree into public_html with the site answering throughout.
     *
     * The contents move, not the directory (public_html is commonly a Docker
     * bind mount): live to $backup_dir, then staged to live. Moved one by one,
     * those left public_html with no serve.php for a moment, and a request
     * landing then was a PHP fatal, a 500 (two of ten sites in the 0.8.523
     * rollout). So the entry script is never moved out: a holding script
     * takes its place by rename() first and answers 503 with Retry-After while
     * the rest moves, and the release's own serve.php replaces it by rename()
     * last. Every request reaches serve.php, so nothing reaches a half-moved
     * tree.
     *
     * php-fpm's opcache looks at a changed file again only after
     * opcache.revalidate_freq seconds, so the swap waits that long after the
     * holding script is in, before the old code starts leaving, and again
     * after the new entry script is in, before anything (the deploy tier)
     * asks the site to serve the new code.
     *
     * A run killed while holding leaves the holding script in place and the
     * real one beside it; the next run keeps that real one, never the holding
     * script, as the previous release's. Killed after the old code had left,
     * and run again, there is no previous release left to keep (the run
     * clears the backup first): the backup then holds only the holding
     * script, and performRollback() refuses it (backupIsRelease()).
     *
     * Returns ['swapped' => bool, 'step' => 'hold'|'backup'|'deploy'|null,
     *          'restored' => bool (live put back after a failed deploy step),
     *          'error' => string|null].
     */
    public static function swapLiveTree($live_dir, $stage_dir, $backup_dir, $settle_seconds = null) {
        $live = rtrim((string)$live_dir, '/');
        $stage = rtrim((string)$stage_dir, '/');
        $backup = rtrim((string)$backup_dir, '/');
        $settle = ($settle_seconds === null) ? self::opcacheSettleSeconds() : (float)$settle_seconds;
        $entry = $live . '/' . self::ENTRY_SCRIPT;
        $held = $live . '/' . self::HELD_ENTRY_SCRIPT;
        $result = array('swapped' => false, 'step' => null, 'restored' => false, 'error' => null);

        if (!is_file($stage . '/' . self::ENTRY_SCRIPT)) {
            $result['step'] = 'hold';
            $result['error'] = 'The staged tree has no ' . self::ENTRY_SCRIPT;
            return $result;
        }

        // Hold. A run killed while holding left the real script aside: that
        // one is kept, never the holding script now in its place.
        if (!(self::isHoldingScript($entry) && is_file($held))) {
            @unlink($held);
            if (is_file($entry) && !@link($entry, $held) && !@copy($entry, $held)) {
                $result['step'] = 'hold';
                $result['error'] = 'Could not keep ' . $entry . ' aside';
                return $result;
            }
        }
        // opcache tells a replaced file by its modification time, to the
        // second: the holding script is dated a second before both real
        // scripts, so neither is ever taken for it (written in the same second
        // as the release's serve.php, it went on answering after the swap).
        $holding_tmp = $live . '/.serve.php.holding';
        $holding_time = min(is_file($entry) ? (int)filemtime($entry) : time(), (int)filemtime($stage . '/' . self::ENTRY_SCRIPT)) - 1;
        if (@file_put_contents($holding_tmp, self::holdingScript()) === false
            || !@chmod($holding_tmp, 0644) || !@touch($holding_tmp, $holding_time) || !@rename($holding_tmp, $entry)) {
            @unlink($holding_tmp);
            if (!self::isHoldingScript($entry)) {
                @unlink($held);
            }
            $result['step'] = 'hold';
            $result['error'] = 'Could not put the holding script in place at ' . $entry;
            return $result;
        }
        if ($settle > 0) {
            usleep((int)round($settle * 1000000));
        }

        // Live to backup, all but the holding script; the kept entry script
        // goes with it under its own name.
        $out = array();
        $exit = 0;
        exec(sprintf('find %s -mindepth 1 -maxdepth 1 ! -name %s -exec mv -t %s {} + 2>&1',
            escapeshellarg($live), escapeshellarg(self::ENTRY_SCRIPT), escapeshellarg($backup)), $out, $exit);
        if ($exit === 0 && file_exists($backup . '/' . self::HELD_ENTRY_SCRIPT)) {
            if (!@rename($backup . '/' . self::HELD_ENTRY_SCRIPT, $backup . '/' . self::ENTRY_SCRIPT)) {
                $exit = 1;
                $out[] = 'could not name the kept entry script ' . self::ENTRY_SCRIPT . ' in ' . $backup;
            }
        }
        if ($exit !== 0) {
            // Whatever did move goes back, and the real entry script with it.
            exec(sprintf('find %s -mindepth 1 -maxdepth 1 -exec mv -t %s {} + 2>&1',
                escapeshellarg($backup), escapeshellarg($live)));
            if (is_file($held)) {
                @rename($held, $entry);
            }
            $result['step'] = 'backup';
            $result['error'] = implode(' ', $out);
            return $result;
        }

        // Staged to live, the entry script last and by rename(): it is moved
        // in beside the holding script first (staging may be another
        // filesystem), then over it.
        $out = array();
        $exit = 0;
        exec(sprintf('find %s -mindepth 1 -maxdepth 1 ! -name %s -exec mv -t %s {} + 2>&1',
            escapeshellarg($stage), escapeshellarg(self::ENTRY_SCRIPT), escapeshellarg($live)), $out, $exit);
        $incoming = $live . '/.serve.php.incoming';
        if ($exit === 0) {
            exec(sprintf('mv %s %s 2>&1', escapeshellarg($stage . '/' . self::ENTRY_SCRIPT), escapeshellarg($incoming)), $out, $exit);
        }
        if ($exit === 0 && !@rename($incoming, $entry)) {
            $exit = 1;
            $out[] = 'could not put the release\'s ' . self::ENTRY_SCRIPT . ' in place';
        }
        if ($exit !== 0) {
            // What arrived goes back to staging (a directory cannot be moved
            // onto one of the same name), then the previous release comes
            // back the way the release went in: its serve.php last, by
            // rename() over the holding script, so the old entry script never
            // answers in front of a tree that is not all back.
            if (is_file($incoming)) {
                @rename($incoming, $stage . '/' . self::ENTRY_SCRIPT) || @unlink($incoming);
            }
            $restore_out = array();
            $restore_exit = 0;
            exec(sprintf('find %s -mindepth 1 -maxdepth 1 ! -name %s -exec mv -t %s {} + 2>&1',
                escapeshellarg($live), escapeshellarg(self::ENTRY_SCRIPT), escapeshellarg($stage)), $restore_out, $restore_exit);
            if ($restore_exit === 0) {
                exec(sprintf('find %s -mindepth 1 -maxdepth 1 ! -name %s -exec mv -t %s {} + 2>&1',
                    escapeshellarg($backup), escapeshellarg(self::ENTRY_SCRIPT), escapeshellarg($live)), $restore_out, $restore_exit);
            }
            if ($restore_exit === 0 && is_file($backup . '/' . self::ENTRY_SCRIPT)) {
                exec(sprintf('mv %s %s 2>&1', escapeshellarg($backup . '/' . self::ENTRY_SCRIPT), escapeshellarg($incoming)), $restore_out, $restore_exit);
                if ($restore_exit === 0 && !@rename($incoming, $entry)) {
                    $restore_exit = 1;
                }
            }
            $result['restored'] = ($restore_exit === 0 && !self::isHoldingScript($entry));
            $result['step'] = 'deploy';
            $result['error'] = implode(' ', $out);
            return $result;
        }
        if ($settle > 0) {
            usleep((int)round($settle * 1000000));
        }
        $result['swapped'] = true;
        return $result;
    }

    /** True when $backup_dir holds a release a rollback can put back: a real serve.php, not the holding script. */
    public static function backupIsRelease($backup_dir) {
        $entry = rtrim((string)$backup_dir, '/') . '/' . self::ENTRY_SCRIPT;
        return is_file($entry) && !self::isHoldingScript($entry);
    }

    /** True when $path is the holding script swapLiveTree() puts in front of a site. */
    public static function isHoldingScript($path) {
        if (!is_file($path)) {
            return false;
        }
        $head = @file_get_contents($path, false, null, 0, 200);
        return is_string($head) && strpos($head, self::HOLDING_MARKER) !== false;
    }

    /**
     * What a site answers while its code is swapped: 503 with Retry-After, a
     * page that reloads itself, and nothing it has to include.
     */
    public static function holdingScript() {
        return "<?php\n"
            . '// ' . self::HOLDING_MARKER . ": an upgrade put this in front of the site while it swaps the code\n"
            . "// (DeploymentHelper::swapLiveTree), and replaces it with the release's serve.php within seconds.\n"
            . "// Still here long after an upgrade means the run stopped mid-swap: run the upgrade again.\n"
            . "http_response_code(503);\n"
            . "header('Retry-After: 5');\n"
            . "header('Cache-Control: no-store');\n"
            . "header('Content-Type: text/html; charset=utf-8');\n"
            . "echo '<!doctype html><html><head><meta charset=\"utf-8\"><meta http-equiv=\"refresh\" content=\"5\">'\n"
            . "\t. '<title>Updating</title></head><body><p>This site is being updated. It will be back in a few seconds.</p></body></html>';\n";
    }

    /** How long php-fpm may keep serving a replaced file from opcache, plus one second. */
    public static function opcacheSettleSeconds() {
        return max(2, (int)ini_get('opcache.revalidate_freq')) + 1;
    }

    /**
     * Where a deploy keeps the parts of the previous release that live outside
     * public_html, inside the rollback backup so they share its lifecycle:
     * cleared before a deploy, removed after a completed one, never archived
     * by a backup, and restored by the same rollback.
     */
    const PREVIOUS_RELEASE_DIR = '.release_last';

    /** The site-root paths a deploy replaces besides public_html. */
    const PREVIOUS_RELEASE_PATHS = array('maintenance_scripts', 'RELEASE_MANIFEST', 'RELEASE_MANIFEST.sig');

    /**
     * Keep the previous release's maintenance_scripts and RELEASE_MANIFEST(.sig)
     * under $backup_dir/.release_last, before the deploy replaces them.
     *
     * A rollback that put back public_html alone left the site root holding
     * the new release's manifest and scripts over the old code. The agent
     * verifies every script it runs as root against that manifest, so the
     * restored upgrade.php no longer matched it and no later apply could run:
     * a node that failed its deploy tier could not be upgraded forward without
     * a hand on the box. The previous release goes back as one unit.
     *
     * Returns ['kept' => [paths kept], 'failed' => [paths that could not be kept]].
     * A path the site does not have (a site with no manifest yet) is neither.
     */
    public static function keepPreviousRelease($site_dir, $backup_dir) {
        $site_dir = rtrim((string)$site_dir, '/');
        $keep_dir = rtrim((string)$backup_dir, '/') . '/' . self::PREVIOUS_RELEASE_DIR;
        $prefix = self::rootPrefixFor(dirname($keep_dir));
        $result = array('kept' => array(), 'failed' => array());
        exec($prefix . 'rm -rf ' . escapeshellarg($keep_dir) . ' 2>&1');
        exec($prefix . 'mkdir -p ' . escapeshellarg($keep_dir) . ' 2>&1', $mk_out, $mk_exit);
        if ($mk_exit !== 0) {
            $result['failed'] = self::PREVIOUS_RELEASE_PATHS;
            return $result;
        }
        foreach (self::PREVIOUS_RELEASE_PATHS as $rel) {
            $src = $site_dir . '/' . $rel;
            if (!file_exists($src)) {
                continue;
            }
            $cp_out = array(); $cp_exit = 0;
            exec($prefix . 'cp -a ' . escapeshellarg($src) . ' ' . escapeshellarg($keep_dir . '/' . $rel) . ' 2>&1', $cp_out, $cp_exit);
            if ($cp_exit === 0) {
                $result['kept'][] = $rel;
            } else {
                $result['failed'][] = $rel;
            }
        }
        return $result;
    }

    /**
     * Put back what keepPreviousRelease() kept: maintenance_scripts by content
     * (no deletion, as the deploy syncs them, so a node's own scripts stay and
     * a file the failed release added is left inert), and the manifest pair as
     * it was. Nothing kept is a no-op.
     *
     * Returns ['restored' => [paths put back], 'failed' => [paths that could not be]].
     */
    public static function restorePreviousRelease($site_dir, $backup_dir, $verbose = false) {
        $site_dir = rtrim((string)$site_dir, '/');
        $keep_dir = rtrim((string)$backup_dir, '/') . '/' . self::PREVIOUS_RELEASE_DIR;
        $prefix = self::rootPrefixFor($site_dir);
        $result = array('restored' => array(), 'failed' => array());
        if (!is_dir($keep_dir)) {
            return $result;
        }
        foreach (self::PREVIOUS_RELEASE_PATHS as $rel) {
            $kept = $keep_dir . '/' . $rel;
            if (!file_exists($kept)) {
                continue;
            }
            $out = array(); $exit = 0;
            if (is_dir($kept)) {
                exec($prefix . 'rsync -a --checksum ' . escapeshellarg($kept . '/') . ' '
                    . escapeshellarg($site_dir . '/' . $rel . '/') . ' 2>&1', $out, $exit);
            } else {
                exec($prefix . 'cp -a ' . escapeshellarg($kept) . ' ' . escapeshellarg($site_dir . '/' . $rel) . ' 2>&1', $out, $exit);
            }
            if ($exit === 0) {
                $result['restored'][] = $rel;
                if ($verbose) {
                    echo "  Previous release's $rel put back\n";
                }
            } else {
                $result['failed'][] = $rel;
                if ($verbose) {
                    echo "  WARNING: could not put back the previous release's $rel: " . implode(' ', array_slice($out, -2)) . "\n";
                }
            }
        }
        return $result;
    }

    /**
     * 'sudo -n ' when this process could not write $path itself. The site
     * root and maintenance_scripts belong to the tree owner: in a container
     * this process is root, on bare metal it may be the agent user. A path it
     * can write (its own backup directory, a test's tree) needs no root.
     */
    private static function rootPrefixFor($path) {
        if (is_writable($path)) {
            return '';
        }
        $is_root = function_exists('posix_geteuid') ? (posix_geteuid() === 0) : (trim((string)shell_exec('id -u')) === '0');
        return $is_root ? '' : 'sudo -n ';
    }

    /**
     * Rollback to previous deployment
     * @param string $target_site Site name (e.g., 'joinerytest')
     * @param bool $preserve_failed Save failed deployment for debugging
     * @param bool $verbose Echo progress to screen
     * @return array ['success' => bool,
     *                'failed_dir' => string|null,
     *                'backup_restored' => bool,
     *                'release_restored' => string[] (maintenance_scripts, RELEASE_MANIFEST, RELEASE_MANIFEST.sig put back),
     *                'permissions_fixed' => bool,
     *                'error' => string|null]
     */
    public static function performRollback($target_site, $preserve_failed = true, $verbose = false) {
        $result = [
            'success' => false,
            'failed_dir' => null,
            'backup_restored' => false,
            'release_restored' => array(),
            'permissions_fixed' => false,
            'error' => null,
            'warnings' => [],
        ];

        if ($verbose) {
            echo "Performing rollback for site: $target_site\n";
        }

        $public_html = "/var/www/html/$target_site/public_html";
        $deploy_root = self::deployRoot("/var/www/html/$target_site");
        $backup_dir = "$deploy_root/public_html_last";

        // Hard requirement: backup must exist. Without it nothing meaningful
        // can be rolled back to.
        if (!is_dir($backup_dir)) {
            $result['error'] = "Backup directory does not exist: $backup_dir";
            if ($verbose) {
                echo "  ERROR: " . $result['error'] . "\n";
            }
            return $result;
        }

        // A backup with no real entry script is not a release: a run killed
        // mid-swap and run again cleared the previous code and kept only the
        // holding script. Restored with --delete it would leave the site
        // answering 'being updated', or with nothing at all; the new release
        // stays live instead.
        if (!self::backupIsRelease($backup_dir)) {
            $result['error'] = "$backup_dir holds no previous release (no serve.php, or only the upgrade's holding script): the code now live is kept";
            if ($verbose) {
                echo "  ERROR: " . $result['error'] . "\n";
            }
            return $result;
        }

        // Step 1 — best-effort preserve the failed contents for diagnosis.
        // NEVER let this step block the critical restore step below: a broken
        // deployment left in place is worse than losing diagnostic info.
        // Note we operate on CONTENTS (via cp -a), not on the public_html
        // directory itself, because public_html is commonly a Docker bind
        // mount and rename()/mv across filesystems would fail.
        if ($preserve_failed && is_dir($public_html)) {
            // Only the newest failure is kept: each preserved tree is a full
            // copy of the code, and a run of failed upgrades with no success
            // between them (which is what removes these) would otherwise park
            // one per attempt.
            foreach (array_unique(array_merge(
                glob("/var/www/html/$target_site/public_html_failed_*", GLOB_ONLYDIR) ?: [],
                glob("$deploy_root/public_html_failed_*", GLOB_ONLYDIR) ?: []
            )) as $older_failed_dir) {
                exec('rm -rf ' . escapeshellarg($older_failed_dir) . ' 2>&1');
                if ($verbose) {
                    echo "  Removed older failed deployment: " . basename($older_failed_dir) . "\n";
                }
            }
            $failed_dir = "$deploy_root/public_html_failed_" . date('Ymd_His');
            if ($verbose) {
                echo "  Preserving failed deployment to: $failed_dir\n";
            }
            if (@mkdir($failed_dir, 0770, true)) {
                // cp -a preserves perms, ownership, symlinks, and dotfiles.
                // The trailing /. on the source means "contents of, including
                // dotfiles". Cross-device safe.
                $cp_cmd = sprintf(
                    'cp -a %s/. %s/ 2>&1',
                    escapeshellarg($public_html),
                    escapeshellarg($failed_dir)
                );
                $cp_out = [];
                $cp_exit = 0;
                exec($cp_cmd, $cp_out, $cp_exit);
                if ($cp_exit === 0) {
                    $result['failed_dir'] = $failed_dir;
                    if ($verbose) {
                        echo "  Failed deployment preserved\n";
                    }
                } else {
                    $msg = "Could not copy failed deployment to $failed_dir (exit $cp_exit): " . implode(' ', $cp_out);
                    $result['warnings'][] = $msg;
                    if ($verbose) echo "  WARNING: $msg — proceeding with restore\n";
                    @rmdir($failed_dir);
                }
            } else {
                $msg = "Could not create $failed_dir; failed deployment will not be preserved";
                $result['warnings'][] = $msg;
                if ($verbose) echo "  WARNING: $msg — proceeding with restore\n";
            }
        }

        // Step 2 — critical restore. rsync -a --delete makes public_html
        // contents EXACTLY match the backup, regardless of leftover files
        // from the failed deployment. Works across filesystems and leaves
        // the public_html directory itself in place (preserving any Docker
        // bind-mount).
        if ($verbose) {
            echo "  Restoring from backup: $backup_dir\n";
        }

        if (!is_dir($public_html)) {
            @mkdir($public_html, 0770, true);
        }

        // The kept previous release (.release_last) is the backup's, never the
        // live tree's: it is restored to the site root below, not into public_html.
        $rsync_cmd = sprintf(
            'rsync -a --delete --exclude=/%s %s/ %s/ 2>&1',
            self::PREVIOUS_RELEASE_DIR,
            escapeshellarg($backup_dir),
            escapeshellarg($public_html)
        );
        $rsync_out = [];
        $rsync_exit = 0;
        exec($rsync_cmd, $rsync_out, $rsync_exit);

        if ($rsync_exit !== 0) {
            $result['error'] = "Failed to restore backup via rsync (exit $rsync_exit): " . implode(' ', $rsync_out);
            if ($verbose) {
                echo "  ERROR: " . $result['error'] . "\n";
            }
            return $result;
        }

        $result['backup_restored'] = true;
        if ($verbose) {
            echo "  Backup restored to $public_html\n";
        }

        // The rest of the previous release: its maintenance_scripts and its
        // signed manifest pair, kept beside the code before the deploy replaced
        // them. Without this the site root would hold the failed release's
        // manifest over the restored code, and the agent would refuse the
        // deployment files it verifies against it, upgrade.php first.
        $release = self::restorePreviousRelease("/var/www/html/$target_site", $backup_dir, $verbose);
        $result['release_restored'] = $release['restored'];
        foreach ($release['failed'] as $rel) {
            $result['warnings'][] = "Could not put back the previous release's $rel";
        }

        // Fix permissions
        $perm_result = self::fixPermissions($target_site);
        $result['permissions_fixed'] = $perm_result['success'];

        if ($verbose) {
            if ($result['permissions_fixed']) {
                echo "  Permissions fixed successfully\n";
            } else {
                echo "  WARNING: Some permission fixes failed\n";
                foreach ($perm_result['warnings'] as $warning) {
                    echo "    " . $warning . "\n";
                }
            }
        }

        // Re-align the stored system_version with the tree just restored.
        // update_database stamps system_version BEFORE its final error
        // accounting, so a failed upgrade can leave the database claiming the
        // new version while the restored files are the old one — which makes
        // the next upgrade attempt refuse with "same version". The restored
        // tree's VERSION file is the truth.
        $restored_version_file = $public_html . '/VERSION';
        if (file_exists($restored_version_file)) {
            $restored_version = trim((string)@file_get_contents($restored_version_file));
            if ($restored_version !== '' && preg_match('/^\d+\.\d+\.\d+$/', $restored_version)) {
                try {
                    $dblink = DbConnector::get_instance()->get_db_link();
                    $stmt = $dblink->prepare(
                        "UPDATE stg_settings SET stg_value = ? WHERE stg_name = 'system_version' AND stg_value <> ?");
                    $stmt->execute([$restored_version, $restored_version]);
                    if ($stmt->rowCount() > 0 && $verbose) {
                        echo "  system_version reset to restored tree's $restored_version\n";
                    }
                } catch (Exception $e) {
                    $result['warnings'][] = 'Could not re-align system_version: ' . $e->getMessage();
                    if ($verbose) {
                        echo "  WARNING: could not re-align system_version: " . $e->getMessage() . "\n";
                    }
                }
            }
        }

        // What the upgrade's compatibility check switched off for the release
        // that did not land is put back, by the restored release's own tool.
        $back_on = self::runCompatibilityTool($public_html, '--back-on');
        foreach ($back_on['lines'] as $line) {
            echo "  $line\n";
            if (isset($GLOBALS['APPLY_RESULT']['warnings']) && is_array($GLOBALS['APPLY_RESULT']['warnings'])) {
                $GLOBALS['APPLY_RESULT']['warnings'][] = mb_substr($line, 0, 300);
            }
        }
        if ($back_on['reason'] !== '' && $back_on['tool']) {
            $result['warnings'][] = 'Plugins the compatibility check switched off were not all put back: ' . $back_on['reason'];
            if ($verbose) {
                echo "  WARNING: " . end($result['warnings']) . "\n";
            }
        }

        $result['success'] = true;

        if ($verbose) {
            echo "Rollback completed successfully\n";
        }

        return $result;
    }

    // ============================================
    // UTILITY HELPERS
    // ============================================

    /**
     * Give a restored tree its ownership and modes (private helper).
     *
     * fix_permissions.sh is the one place that knows the code the PHP pool runs
     * (tree owner, read-only to the pool) from the data it writes
     * (specs/read_only_tree.md), and the site's config/tree_owner record says
     * whose tree it is, so --production here never hands a developer's checkout
     * to root. The script is the site root's: public_html_last restores only
     * public_html.
     * @param string $target_site Site name
     * @return array ['success' => bool, 'warnings' => array]
     */
    private static function fixPermissions($target_site) {
        $result = [
            'success' => true,
            'warnings' => []
        ];

        $script = "/var/www/html/$target_site/maintenance_scripts/install_tools/fix_permissions.sh";
        if (!file_exists($script)) {
            $result['warnings'][] = "fix_permissions.sh is not present at $script";
            $result['success'] = false;
            return $result;
        }

        // Setting ownership requires root. In docker this process is root; on
        // bare metal it is the agent user, so prefix sudo -n (passwordless,
        // non-interactive — fails cleanly into the warnings if unavailable).
        $is_root = function_exists('posix_geteuid') ? (posix_geteuid() === 0) : (trim((string)shell_exec('id -u')) === '0');
        $root_prefix = $is_root ? '' : 'sudo -n ';

        $output = [];
        $exit = 0;
        exec($root_prefix . escapeshellarg($script) . ' ' . escapeshellarg($target_site) . ' --production 2>&1', $output, $exit);
        if ($exit !== 0) {
            $result['warnings'][] = 'fix_permissions.sh did not complete: ' . implode(' ', array_slice($output, -2));
            $result['success'] = false;
        }

        return $result;
    }

    // ============================================
    // STAGING PREPARATION
    // ============================================

    /**
     * Copy preserved-on-deploy extensions from live to staging before deployment.
     *
     * This ensures preserved themes/plugins are carried into staging before the swap.
     * A theme/plugin is considered "preserved" if:
     * - It has receives_upgrades=false in its manifest (theme.json/plugin.json)
     * - It exists in live but not in staging (uploaded directly, not from repo)
     *
     * A LOCAL FORK'S INCOMING COPY IS KEPT, NOT THROWN AWAY: it is Joinery's
     * copy of the release being deployed, which the upgrade verified as signed
     * before this step, and it goes to .original/<name>.next beside the
     * packages. The originals a site already keeps there (ForkOriginal) are
     * carried for the packages that are forks in staging and dropped for the
     * rest (carryOriginals()). ForkOriginal is core's and may be older than
     * this file, so none of this asks it for anything.
     *
     * @param string $live_dir Current live public_html directory
     * @param string $stage_dir Staging directory with new code from tarball
     * @param bool $verbose Echo progress to screen
     * @return array ['success' => bool,
     *                'themes_copied' => int, 'themes_skipped' => int,
     *                'plugins_copied' => int, 'plugins_skipped' => int,
     *                'plugins_kept' => names,
     *                'kept' => everything this step put in staging, as paths under public_html
     *                          ('theme/mine', 'plugins/.original/mine.next'),
     *                'errors' => array]
     */
    public static function copyPreservedToStaging($live_dir, $stage_dir, $verbose = false) {
        $result = [
            'success' => true,
            'themes_copied' => 0,
            'themes_skipped' => 0,
            'plugins_copied' => 0,
            'plugins_skipped' => 0,
            'plugins_kept' => [],
            'kept' => [],
            'errors' => []
        ];
        // The packages kept because they are local forks, and those whose
        // incoming copy this run kept as <name>.next: 'theme'|'plugins' => [name => true].
        $forks = ['theme' => [], 'plugins' => []];
        $next_kept = ['theme' => [], 'plugins' => []];

        if ($verbose) {
            echo "Copying preserved themes/plugins from live to staging...\n";
        }

        // Process themes
        $live_themes_dir = $live_dir . '/theme';
        $stage_themes_dir = $stage_dir . '/theme';

        // Ensure staging theme directory exists
        if (!is_dir($stage_themes_dir)) {
            mkdir($stage_themes_dir, 0770, true);
        }

        if (is_dir($live_themes_dir)) {
            foreach (scandir($live_themes_dir) as $theme_name) {
                if ($theme_name === '.' || $theme_name === '..' || self::isReplacedCopy($theme_name)) continue;

                $live_path = $live_themes_dir . '/' . $theme_name;
                $stage_path = $stage_themes_dir . '/' . $theme_name;

                if (!is_dir($live_path)) continue;

                $reason = self::preserveReason($live_path, $stage_path, 'theme.json');
                $should_copy = ($reason !== '');

                if ($should_copy) {
                    if (self::isForkReason($reason)) {
                        $forks['theme'][$theme_name] = true;
                        $kept_next = self::keepIncomingCopy($stage_themes_dir, $theme_name);
                        if ($kept_next === true) {
                            $next_kept['theme'][$theme_name] = true;
                            $result['kept'][] = 'theme/' . PackageSignature::ORIGINAL_DIR . '/' . $theme_name . '.' . self::ORIGINAL_NEXT;
                            if ($verbose) echo "  Kept Joinery's copy of theme: $theme_name (" . PackageSignature::ORIGINAL_DIR . "/$theme_name." . self::ORIGINAL_NEXT . ")\n";
                        } elseif ($kept_next === false) {
                            $result['errors'][] = "Failed to keep Joinery's copy of theme: $theme_name";
                            $result['success'] = false;
                            if ($verbose) echo "  ERROR: Failed to keep Joinery's copy of theme: $theme_name\n";
                        }
                    }
                    // Remove staged version if exists, then copy live version
                    if (is_dir($stage_path)) {
                        exec("rm -rf " . escapeshellarg($stage_path));
                    }

                    $copy_result = 0;
                    exec("cp -r " . escapeshellarg($live_path) . " " . escapeshellarg($stage_themes_dir . '/'), $output, $copy_result);

                    if ($copy_result !== 0) {
                        $result['errors'][] = "Failed to copy theme: $theme_name";
                        $result['success'] = false;
                        if ($verbose) echo "  ERROR: Failed to copy theme: $theme_name\n";
                    } else {
                        $result['themes_copied']++;
                        $result['kept'][] = 'theme/' . $theme_name;
                        if ($verbose) echo "  Copied preserved theme: $theme_name ($reason)\n";
                    }
                } else {
                    $result['themes_skipped']++;
                    if ($verbose) echo "  Skipped theme: $theme_name (will be updated from staging)\n";
                }
            }
        }

        // Process plugins
        $live_plugins_dir = $live_dir . '/plugins';
        $stage_plugins_dir = $stage_dir . '/plugins';

        // Ensure staging plugins directory exists
        if (!is_dir($stage_plugins_dir)) {
            mkdir($stage_plugins_dir, 0770, true);
        }

        if (is_dir($live_plugins_dir)) {
            foreach (scandir($live_plugins_dir) as $plugin_name) {
                if ($plugin_name === '.' || $plugin_name === '..' || self::isReplacedCopy($plugin_name)) continue;

                $live_path = $live_plugins_dir . '/' . $plugin_name;
                $stage_path = $stage_plugins_dir . '/' . $plugin_name;

                if (!is_dir($live_path)) continue;

                $reason = self::preserveReason($live_path, $stage_path, 'plugin.json');
                $should_copy = ($reason !== '');

                if ($should_copy) {
                    if (self::isForkReason($reason)) {
                        $forks['plugins'][$plugin_name] = true;
                        $kept_next = self::keepIncomingCopy($stage_plugins_dir, $plugin_name);
                        if ($kept_next === true) {
                            $next_kept['plugins'][$plugin_name] = true;
                            $result['kept'][] = 'plugins/' . PackageSignature::ORIGINAL_DIR . '/' . $plugin_name . '.' . self::ORIGINAL_NEXT;
                            if ($verbose) echo "  Kept Joinery's copy of plugin: $plugin_name (" . PackageSignature::ORIGINAL_DIR . "/$plugin_name." . self::ORIGINAL_NEXT . ")\n";
                        } elseif ($kept_next === false) {
                            $result['errors'][] = "Failed to keep Joinery's copy of plugin: $plugin_name";
                            $result['success'] = false;
                            if ($verbose) echo "  ERROR: Failed to keep Joinery's copy of plugin: $plugin_name\n";
                        }
                    }
                    // Remove staged version if exists, then copy live version
                    if (is_dir($stage_path)) {
                        exec("rm -rf " . escapeshellarg($stage_path));
                    }

                    $copy_result = 0;
                    exec("cp -r " . escapeshellarg($live_path) . " " . escapeshellarg($stage_plugins_dir . '/'), $output, $copy_result);

                    if ($copy_result !== 0) {
                        $result['errors'][] = "Failed to copy plugin: $plugin_name";
                        $result['success'] = false;
                        if ($verbose) echo "  ERROR: Failed to copy plugin: $plugin_name\n";
                    } else {
                        $result['plugins_copied']++;
                        $result['plugins_kept'][] = $plugin_name;
                        $result['kept'][] = 'plugins/' . $plugin_name;
                        if ($verbose) echo "  Copied preserved plugin: $plugin_name ($reason)\n";
                    }
                } else {
                    $result['plugins_skipped']++;
                    if ($verbose) echo "  Skipped plugin: $plugin_name (will be updated from staging)\n";
                }
            }
        }

        foreach (self::carryReplacedCopies($live_dir, $stage_dir) as $carried => $done) {
            $result['kept'][] = $carried;
            if (!$done) {
                $result['errors'][] = "Failed to copy replaced copy: $carried";
                $result['success'] = false;
            }
            if ($verbose) echo ($done ? "  Copied replaced copy: $carried\n" : "  ERROR: Failed to copy replaced copy: $carried\n");
        }

        foreach (self::carryOriginals($live_dir, $stage_dir, $forks, $next_kept) as $carried => $done) {
            $result['kept'][] = $carried;
            if (!$done) {
                $result['errors'][] = "Failed to copy kept original: $carried";
                $result['success'] = false;
            }
            if ($verbose) echo ($done ? "  Copied kept original: $carried\n" : "  ERROR: Failed to copy kept original: $carried\n");
        }

        if ($verbose) {
            echo "Preserved themes/plugins copy complete:\n";
            echo "  Themes: {$result['themes_copied']} copied, {$result['themes_skipped']} skipped\n";
            echo "  Plugins: {$result['plugins_copied']} copied, {$result['plugins_skipped']} skipped\n";
        }

        return $result;
    }

    /**
     * Set the installed copy of a plugin or theme aside before a replacement
     * goes in its place: <parent>/.replaced/<name>.<UTC time>. In the same
     * folder as the packages, so it is one rename, and one level below them,
     * so nothing that lists plugins/ or theme/ takes it for a package. Its
     * classes, tables and tasks carry the live copy's names, and a list that
     * held both would load one of them twice.
     *
     * @param string $parent The plugins/ or theme/ folder
     * @param string $name   The package's folder name
     * @return string Its path under $parent, or '' when it could not be moved
     */
    public static function setAsidePackage(string $parent, string $name): string {
        $kept_dir = $parent . '/' . PackageSignature::REPLACED_DIR;
        if (!self::makeReplacedDir($kept_dir, $parent)) {
            return '';
        }
        $kept = PackageSignature::REPLACED_DIR . '/' . $name . '.' . gmdate('YmdHis');
        if (file_exists($parent . '/' . $kept) || !@rename($parent . '/' . $name, $parent . '/' . $kept)) {
            return '';
        }
        return $kept;
    }

    /**
     * Keep the newest replaced copy of a package and remove the rest, any
     * left beside the packages as <name>.replaced.<time> among them: each is
     * a folder of PHP nothing runs.
     *
     * @return string[] What was removed, as paths under $parent
     */
    public static function pruneReplacedCopies(string $parent, string $name): array {
        $removed = array();
        foreach (array_slice(self::replacedCopies($parent, $name), 0, -1) as $old) {
            if (PathHelper::deleteTree($old)) {
                $removed[] = substr($old, strlen($parent) + 1);
            }
        }
        return $removed;
    }

    /**
     * Every replaced copy of a package, oldest first; one lying beside the
     * packages is older than any that is kept where they belong.
     *
     * @return string[] Full paths
     */
    public static function replacedCopies(string $parent, string $name): array {
        $beside = glob($parent . '/' . $name . '.replaced.*') ?: array();
        $kept = self::keptCopies($parent, $name . '.*');
        sort($beside);
        sort($kept);
        return array_merge($beside, $kept);
    }

    /**
     * What .replaced/ holds that matches $pattern. A link in its place holds
     * nothing: root deletes these and copies them to where the web user reads.
     */
    private static function keptCopies(string $parent, string $pattern): array {
        $kept_dir = $parent . '/' . PackageSignature::REPLACED_DIR;
        return is_link($kept_dir) ? array() : (glob($kept_dir . '/' . $pattern) ?: array());
    }

    /**
     * Whether an entry of plugins/ or theme/ is a replaced copy, the folder
     * that holds them, or the folder that holds the forks' kept originals:
     * none is a package, and each is carried by a rule of its own.
     */
    private static function isReplacedCopy(string $entry): bool {
        return $entry === PackageSignature::REPLACED_DIR || $entry === PackageSignature::ORIGINAL_DIR
            || strpos($entry, '.replaced.') !== false;
    }

    /**
     * The folder replaced copies, or the forks' kept originals, are kept in: a
     * real one, the parent's owner's, 755 whatever the umask.
     */
    private static function makeReplacedDir(string $kept_dir, string $parent): bool {
        if (is_link($kept_dir)) {
            return false;
        }
        if (is_dir($kept_dir)) {
            return true;
        }
        if (!@mkdir($kept_dir, 0755)) {
            return false;
        }
        @chmod($kept_dir, 0755);
        @chown($kept_dir, (int)fileowner($parent));
        @chgrp($kept_dir, (int)filegroup($parent));
        return true;
    }

    /**
     * Bring every replaced copy into staging: no release holds one, so the
     * swap would lose it. One that lies beside the packages as
     * <name>.replaced.<time> goes where setAsidePackage() keeps them.
     *
     * @return array<string,bool> plugins|theme/.replaced/<name>.<time> => whether it was copied
     */
    private static function carryReplacedCopies(string $live_dir, string $stage_dir): array {
        $done = array();
        foreach (array('theme', 'plugins') as $type_dir) {
            $live = $live_dir . '/' . $type_dir;
            $stage = $stage_dir . '/' . $type_dir;
            $copies = array();
            foreach (glob($live . '/*.replaced.*', GLOB_ONLYDIR) ?: array() as $dir) {
                $copies[str_replace('.replaced.', '.', basename($dir))] = $dir;
            }
            foreach (array_filter(self::keptCopies($live, '*'), 'is_dir') as $dir) {
                $copies[basename($dir)] = $dir;
            }
            foreach ($copies as $name => $dir) {
                $to = PackageSignature::REPLACED_DIR . '/' . $name;
                $rc = 1;
                if (self::makeReplacedDir($stage . '/' . PackageSignature::REPLACED_DIR, $stage)) {
                    PathHelper::deleteTree($stage . '/' . $to);
                    $output = array();
                    exec('cp -r ' . escapeshellarg($dir) . ' ' . escapeshellarg($stage . '/' . $to) . ' 2>&1', $output, $rc);
                }
                $done[$type_dir . '/' . $to] = ($rc === 0);
            }
        }
        return $done;
    }

    /**
     * The two names a fork's kept originals go by under ORIGINAL_DIR, as
     * <name>.start and <name>.next. They are ForkOriginal::START and ::NEXT,
     * written out here because this file reaches a site ahead of that class.
     */
    const ORIGINAL_START = 'start';
    const ORIGINAL_NEXT = 'next';

    /** Whether preserveReason()'s answer is that the live copy is a local fork. */
    private static function isForkReason(string $reason): bool {
        return strncmp($reason, 'local fork', 10) === 0;
    }

    /**
     * Keep the incoming copy of a local fork: move <stage parent>/<name>, the
     * copy the release brought, to ORIGINAL_DIR/<name>.next in the same
     * folder. One rename. The fork's live copy then takes its place, as it
     * always has.
     *
     * @param string $stage_parent The staged plugins/ or theme/ folder
     * @param string $name         The package's folder name
     * @return bool|null True when it was kept, false when it could not be, null when there was nothing
     *                   to keep: no incoming copy, or a name that is not a package's (it is removed as before)
     */
    private static function keepIncomingCopy(string $stage_parent, string $name) {
        $incoming = $stage_parent . '/' . $name;
        if (preg_match('/^[a-zA-Z][a-zA-Z0-9_-]*\z/', $name) !== 1 || is_link($incoming) || !is_dir($incoming)) {
            return null;
        }
        $kept_dir = $stage_parent . '/' . PackageSignature::ORIGINAL_DIR;
        $to = $kept_dir . '/' . $name . '.' . self::ORIGINAL_NEXT;
        if (!self::makeReplacedDir($kept_dir, $stage_parent)) {
            return false;
        }
        // rm, not PathHelper::deleteTree(): this file runs ahead of the rest
        // of a release, and a core before 0.8.746 has no such method.
        exec('rm -rf -- ' . escapeshellarg($to));
        clearstatcache();
        return !file_exists($to) && !is_link($to) && @rename($incoming, $to);
    }

    /**
     * Bring the originals a site keeps for its local forks into staging: no
     * release holds one, so the swap would lose it. Only for a package that
     * is a fork in staging: one this run kept as a fork, or one whose staged
     * manifest says receives_upgrades: false (a fork no release carries). A
     * kept original of anything else is not carried, and so is dropped. A
     * <name>.next is not carried where this run kept the incoming copy under
     * that name: that copy is the newer one.
     *
     * @param array $forks     'theme'|'plugins' => [name => true]: kept as local forks by this run
     * @param array $next_kept 'theme'|'plugins' => [name => true]: whose incoming copy this run kept
     * @return array<string,bool> plugins|theme/.original/<name>.<start|next> => whether it was copied
     */
    private static function carryOriginals(string $live_dir, string $stage_dir, array $forks, array $next_kept): array {
        $done = array();
        foreach (array('theme' => 'theme.json', 'plugins' => 'plugin.json') as $type_dir => $manifest_filename) {
            $live_kept = $live_dir . '/' . $type_dir . '/' . PackageSignature::ORIGINAL_DIR;
            $stage = $stage_dir . '/' . $type_dir;
            // A link in its place holds nothing: root copies these to where the web user reads.
            if (is_link($live_kept) || !is_dir($live_kept)) {
                continue;
            }
            foreach (@scandir($live_kept) ?: array() as $entry) {
                if (preg_match('/^([a-zA-Z][a-zA-Z0-9_-]*)\.(' . self::ORIGINAL_START . '|' . self::ORIGINAL_NEXT . ')\z/', $entry, $m) !== 1) {
                    continue;
                }
                $from = $live_kept . '/' . $entry;
                if (is_link($from) || !is_dir($from)) {
                    continue;
                }
                $name = $m[1];
                if (!isset($forks[$type_dir][$name])) {
                    $staged = json_decode((string)@file_get_contents($stage . '/' . $name . '/' . $manifest_filename), true);
                    if (!is_array($staged) || !array_key_exists('receives_upgrades', $staged) || $staged['receives_upgrades'] !== false) {
                        continue;
                    }
                }
                if ($m[2] === self::ORIGINAL_NEXT && isset($next_kept[$type_dir][$name])) {
                    continue;
                }
                $to = PackageSignature::ORIGINAL_DIR . '/' . $entry;
                $rc = 1;
                if (self::makeReplacedDir($stage . '/' . PackageSignature::ORIGINAL_DIR, $stage)) {
                    PathHelper::deleteTree($stage . '/' . $to);
                    $output = array();
                    exec('cp -r ' . escapeshellarg($from) . ' ' . escapeshellarg($stage . '/' . $to) . ' 2>&1', $output, $rc);
                }
                $done[$type_dir . '/' . $to] = ($rc === 0);
            }
        }
        return $done;
    }

    /**
     * Why a live extension is carried into staging over the incoming copy, or
     * '' when the incoming copy is what the deploy should leave in place.
     *
     * Three reasons, asked in this order (specs/package_replace_on_upload.md):
     *
     *   1. not in staging — the archive does not carry this name (installed
     *      here by upload, or no longer published), so nothing replaces it;
     *   2. local fork — the LIVE manifest says receives_upgrades: false. That
     *      is the operator's word, written by an upload or by turning Updates from Joinery off,
     *      and the archive cannot override it. What ends it is turning it back on,
     *      which writes true; the next deploy then replaces the directory.
     *      (A live false that could never be flipped by a publish was once
     *      treated as a deadlock to avoid; under the fork model it is the
     *      point: nothing Joinery ships carries a false, and a site's false is
     *      the site's to end.)
     *   3. the incoming manifest says receives_upgrades: false — a package
     *      published as preserved-on-deploy.
     *
     * The operator's word may still be on its way: the page queues the write
     * for root, which takes a minute or two. A queued mark is read as if the
     * live manifest already said it (queuedUpdateMarks()).
     *
     * A manifest that is missing or not JSON is read as saying nothing.
     *
     * @param string $live_path         The installed directory
     * @param string $stage_path        Where the incoming copy is, if there is one
     * @param string $manifest_filename 'theme.json' or 'plugin.json'
     * @param array|null $queued        queuedUpdateMarks(), read here when not given
     * @return string
     */
    public static function preserveReason($live_path, $stage_path, $manifest_filename, $queued = null) {
        if (!is_dir($stage_path)) {
            return 'not in staging';
        }
        // A sandboxed plugin is never shipped in a release; one of the same
        // name in a release is someone else's, and does not replace it.
        // SandboxPlugins is core and does not self-update with this file: a
        // site whose core predates it has no such class and no sandboxed
        // plugin either.
        if (class_exists('SandboxPlugins') && SandboxPlugins::isSandboxedDir($live_path)) {
            return 'sandboxed plugin (never shipped by a release)';
        }
        $flag = function ($dir) use ($manifest_filename) {
            $path = $dir . '/' . $manifest_filename;
            if (!is_file($path)) {
                return null;
            }
            $manifest = json_decode((string)@file_get_contents($path), true);
            if (!is_array($manifest) || !array_key_exists('receives_upgrades', $manifest)) {
                return null;
            }
            return $manifest['receives_upgrades'];
        };
        $queued = $queued ?? self::queuedUpdateMarks();
        $mark = ($manifest_filename === 'theme.json' ? 'theme' : 'plugin') . '/' . basename($live_path);
        if (array_key_exists($mark, $queued)) {
            if ($queued[$mark] === false) {
                return 'local fork (Updates from Joinery was just turned off)';
            }
        } elseif ($flag($live_path) === false) {
            return 'local fork (live manifest says receives_upgrades=false)';
        }
        if ($flag($stage_path) === false) {
            return 'published as preserved (incoming manifest says receives_upgrades=false)';
        }
        return '';
    }

    /**
     * The Updates from Joinery marks the operator has set that root has not
     * written into a manifest yet: 'plugin/name' or 'theme/name' => bool, the
     * newest request for a name winning. Waiting and running requests both
     * count. RootState is core and does not self-update with this file, so a
     * site whose core predates it has nothing queued to read.
     *
     * @param string|null $queue_dir   The request queue (a test's own)
     * @param string|null $running_dir Where a request is while root works on it
     * @return array<string,bool>
     */
    public static function queuedUpdateMarks($queue_dir = null, $running_dir = null) {
        if ($queue_dir === null) {
            if (!class_exists('RootState')) {
                return array();
            }
            $queue_dir = RootState::queueDir();
            $running_dir = RootState::outcomeDir() . '/running';
        }
        $found = array();
        foreach (array($queue_dir, $running_dir) as $dir) {
            foreach ($dir === null ? array() : (glob($dir . '/*.json') ?: array()) as $path) {
                $body = json_decode((string)@file_get_contents($path), true);
                $args = is_array($body) ? ($body['args'] ?? null) : null;
                if (($body['kind'] ?? null) !== 'set_receives_upgrades' || !is_array($args)
                        || !is_string($args['name'] ?? null) || !array_key_exists('value', $args)) {
                    continue;
                }
                $type = ($args['type'] ?? 'theme') === 'plugin' ? 'plugin' : 'theme';
                // The name opens with the second it was asked in.
                $found[basename($path, '.json')] = array($type . '/' . $args['name'], !empty($args['value']));
            }
        }
        ksort($found, SORT_STRING);
        $marks = array();
        foreach ($found as $mark) {
            $marks[$mark[0]] = $mark[1];
        }
        return $marks;
    }

    // ============================================
    // COMPATIBILITY CHECK (spec plugin_compatibility_check §3.1)
    // ============================================

    /** How long the compatibility tool may run: it runs plugins' deactivate.php, and must never hang an upgrade. */
    const COMPATIBILITY_TOOL_SECONDS = 120;

    /**
     * Before the swap: what each plugin in staging names of the plugins it is
     * built on, against those plugins as they will be. Nothing is loaded but
     * the reader, and the reader is the staged release's own
     * (includes/PluginCompatibility.php, a core file whose signature the
     * upgrade has verified), so a fix to it works in the upgrade that brings
     * it. The class is never named before that file is required: named
     * earlier it would load the live copy, and the require would then stop
     * the upgrade with a class declared twice.
     *
     * A pair is read only where exactly one side is kept ($kept: the plugin
     * folders copyPreservedToStaging() carried over): a kept plugin against a
     * replaced one with the live copy as the before, a replaced plugin
     * against a kept one with no before. Two plugins of one release are that
     * release's own test's business, and two kept ones have not changed.
     *
     * Never throws: a failed reading is said in 'error' and the upgrade goes on.
     *
     * @return array ['findings' => plugin name => list of items, 'lines' => one per item, 'error' => string]
     */
    public static function readCompatibility($live_dir, $stage_dir, array $kept) {
        $out = array('findings' => array(), 'lines' => array(), 'error' => '');
        $live_dir = rtrim((string)$live_dir, '/');
        $stage_dir = rtrim((string)$stage_dir, '/');
        try {
            $reader = $stage_dir . '/includes/PluginCompatibility.php';
            if (!is_file($reader)) {
                $out['error'] = 'the staged release has no includes/PluginCompatibility.php';
                return $out;
            }
            if (!class_exists('PluginRelations')) {
                $out['error'] = 'the running release cannot say which plugin is built on which';
                return $out;
            }
            if (!class_exists('PluginCompatibility', false)) {
                require $reader;
            }
            $manifest_of = function ($name) use ($stage_dir) {
                $manifest = json_decode((string)@file_get_contents($stage_dir . '/plugins/' . $name . '/plugin.json'), true);
                return is_array($manifest) ? $manifest : null;
            };
            $targets_of = function ($manifest) {
                $targets = PluginRelations::uses($manifest);
                $parent = PluginRelations::parent($manifest);
                if ($parent !== null) {
                    $targets[] = $parent;
                }
                return array_values(array_unique(array_map('strval', $targets)));
            };
            $surfaces = array();
            $surface = function ($dir) use (&$surfaces) {
                if (!isset($surfaces[$dir])) {
                    $surfaces[$dir] = PluginCompatibility::surface($dir);
                }
                return $surfaces[$dir];
            };
            $is_kept = array_fill_keys(array_map('strval', $kept), true);
            $staged_plugins = array_map('basename', glob($stage_dir . '/plugins/*', GLOB_ONLYDIR) ?: array());
            foreach (glob($stage_dir . '/plugins/*/plugin.json') ?: array() as $manifest_path) {
                $plugin = basename(dirname($manifest_path));
                $manifest = $manifest_of($plugin);
                if ($manifest === null) {
                    continue;
                }
                $uses = null;
                foreach ($targets_of($manifest) as $target) {
                    $staged_target = $stage_dir . '/plugins/' . $target;
                    if ($target === $plugin || !is_dir($staged_target)) {
                        continue;
                    }
                    $plugin_kept = isset($is_kept[$plugin]);
                    $target_kept = isset($is_kept[$target]);
                    if ($plugin_kept === $target_kept) {
                        continue;
                    }
                    // Core and every plugin as it will be, the plugin's own
                    // included: a method called on an object is lost only
                    // when no class anywhere still has one of that name.
                    $others = array($surface($stage_dir . '/includes'), $surface($stage_dir . '/data'));
                    foreach ($staged_plugins as $name) {
                        if ($name !== $target) {
                            $others[] = $surface($stage_dir . '/plugins/' . $name);
                        }
                    }
                    $before = null;
                    if ($plugin_kept && is_dir($live_dir . '/plugins/' . $target)) {
                        $before = PluginCompatibility::surface($live_dir . '/plugins/' . $target);
                    }
                    if ($uses === null) {
                        $uses = PluginCompatibility::uses($stage_dir . '/plugins/' . $plugin);
                    }
                    foreach (PluginCompatibility::conflicts($uses, $before, $surface($staged_target), $others) as $item) {
                        $out['findings'][$plugin][] = $item;
                        $out['lines'][] = $plugin . ': ' . PluginCompatibility::describe($item);
                    }
                }
            }
        } catch (Throwable $e) {
            $out['error'] = 'the reading failed: ' . $e->getMessage();
        }
        return $out;
    }

    /**
     * Run the running release's compatibility tool, as the web user: '--off'
     * with the findings of readCompatibility() on its standard input, or
     * '--back-on' after an upgrade that did not land. The tool, the
     * PluginManager it calls and the reader it uses are all the running
     * release's; what crosses from the incoming release is $payload alone, in
     * a fixed format.
     *
     * The time limit is inside the command, so the tool itself is what is
     * stopped. Never throws, and a tool that fails or is stopped never stops
     * an upgrade.
     * $seconds is how long the output is waited for (a test's is short);
     * by default a little over the tool's own limit.
     *
     * @return array ['tool' => bool, the live tree has the tool,
     *                'ran' => bool, it ran to its end,
     *                'lines' => what it did, for the transcript,
     *                'done' => plugin name => outcome, each finding it handled,
     *                'reason' => why it did not run or did not end, or '']
     */
    public static function runCompatibilityTool($live_dir, $mode, $payload = null, $seconds = null) {
        $out = array('tool' => false, 'ran' => false, 'lines' => array(), 'done' => array(), 'reason' => '');
        try {
            $live_dir = rtrim((string)$live_dir, '/');
            $tool = $live_dir . '/utils/plugin_compatibility.php';
            if (!in_array($mode, array('--off', '--back-on'), true)) {
                $out['reason'] = 'unknown mode';
                return $out;
            }
            if (!file_exists($tool)) {
                $out['reason'] = 'the running release has no utils/plugin_compatibility.php';
                return $out;
            }
            $out['tool'] = true;
            $cmd = self::asWebUser('/usr/bin/timeout ' . intval(self::COMPATIBILITY_TOOL_SECONDS) . ' /usr/bin/php '
                . escapeshellarg($tool) . ' ' . escapeshellarg($mode), $live_dir);
            if ($cmd['refused'] !== '') {
                $out['reason'] = $cmd['refused'];
                return $out;
            }
            $pipes = array();
            $proc = @proc_open($cmd['command'] . ' 2>&1', array(0 => array('pipe', 'r'), 1 => array('pipe', 'w')), $pipes);
            if (!is_resource($proc)) {
                $out['reason'] = 'the tool could not be started';
                return $out;
            }
            @fwrite($pipes[0], $payload === null ? '' : (string)json_encode($payload));
            fclose($pipes[0]);
            // The read has its own deadline: a process a plugin's
            // deactivate.php started and detached keeps this pipe open after
            // timeout has stopped the tool, and nothing here waits on it.
            $deadline = microtime(true) + ($seconds === null ? intval(self::COMPATIBILITY_TOOL_SECONDS) + 15 : $seconds);
            $raw = '';
            $abandoned = false;
            stream_set_blocking($pipes[1], false);
            while (!feof($pipes[1]) && strlen($raw) < 1048576) {
                $left = $deadline - microtime(true);
                if ($left <= 0) {
                    $abandoned = true;
                    break;
                }
                $read = array($pipes[1]);
                $write = null;
                $except = null;
                if (@stream_select($read, $write, $except, (int)floor($left), (int)(($left - floor($left)) * 1000000)) > 0) {
                    $raw .= (string)fread($pipes[1], 65536);
                }
            }
            fclose($pipes[1]);
            if ($abandoned) {
                // proc_close() would wait for it: stop what was started, and go on.
                @proc_terminate($proc, 9);
                $exit = -1;
            } else {
                $exit = proc_close($proc);
            }
            $output = preg_split('/\R/', trim($raw));
            $ended = false;
            foreach ($output as $line) {
                if (strpos($line, 'COMPAT_LINE: ') === 0) {
                    $out['lines'][] = substr($line, strlen('COMPAT_LINE: '));
                } elseif (preg_match('/^COMPAT_DONE: ([a-z0-9_\-]+) ([a-z_]+)$/', $line, $m)) {
                    $out['done'][$m[1]] = $m[2];
                } elseif ($line === 'COMPAT_END') {
                    $ended = true;
                }
            }
            if ($ended && ($exit === 0 || $abandoned)) {
                // Reached its end; something it started may still hold the pipe.
                $out['ran'] = true;
            } elseif ($abandoned) {
                $out['reason'] = 'its output was still open after the time it has, and it was left';
            } elseif ($exit === 124) {
                $out['reason'] = 'it was stopped after ' . intval(self::COMPATIBILITY_TOOL_SECONDS) . ' seconds';
            } else {
                $tail = array_slice(array_values(array_filter($output, function ($l) {
                    return $l !== '' && strpos($l, 'COMPAT_') !== 0;
                })), -2);
                $out['reason'] = 'it ended with exit ' . $exit . ($tail ? ': ' . implode(' ', $tail) : '');
            }
        } catch (Throwable $e) {
            $out['reason'] = $e->getMessage();
        }
        return $out;
    }

    // ============================================
    // SELF-UPDATE UNDO
    // ============================================

    /**
     * The bytes of the live deployment files a self-update is about to replace,
     * with the live VERSION they belong to. A null entry is a file that did not
     * exist. Pass the result to restoreSelfUpdateFiles().
     */
    public static function keepSelfUpdateOriginals(string $live_dir, string $lock_path, array $rel_paths): array {
        $files = [];
        foreach ($rel_paths as $rel_path) {
            $live_file = $live_dir . '/' . $rel_path;
            $files[$rel_path] = is_file($live_file) ? file_get_contents($live_file) : null;
        }
        return ['live' => $live_dir, 'lock' => $lock_path, 'version' => self::readVersion($live_dir . '/VERSION'), 'files' => $files];
    }

    /**
     * Put back what keepSelfUpdateOriginals() kept, when the run ended without
     * deploying.
     *
     * A self-update copies the release's deployment files over the live ones
     * before anything else is checked. If the run then stops short of a deploy,
     * the tree is the old release with new deployment files in it, which no
     * longer match the old release's signed manifest: the agent refuses to run
     * them and every later apply on the node fails the same way. So whenever
     * the live VERSION is still the one recorded, whatever the exit code, the
     * files go back; a run can stop without deploying and still exit 0.
     *
     * The staging folder is removed too, whole: the restored (old) upgrade.php
     * would read a staged VERSION as "the deployment files are already updated"
     * and deploy the release with old deployment code.
     *
     * $in_process is the run that made the copy, still running: it holds the
     * lock and its staging is still in use, so neither is touched. Otherwise
     * the lock is taken again, because the run that held it has exited and
     * another could have started; if it is held, nothing is written.
     *
     * Returns ['status' => 'restored'|'deployed'|'locked'|'unknown_version'|'version_unreadable'|'nothing_kept',
     *          'failed' => [files that could not be put back]].
     */
    public static function restoreSelfUpdateFiles(array $kept, bool $in_process, string $stage_location = ''): array {
        if (empty($kept['files'])) {
            return ['status' => 'nothing_kept', 'failed' => []];
        }
        if ($kept['version'] === null) {
            return ['status' => 'unknown_version', 'failed' => []];
        }

        $lock = null;
        if (!$in_process) {
            $lock = @fopen($kept['lock'], 'c');
            // Five tries within a second: a converger's tick asks whether an
            // upgrade is running by taking the lock for an instant.
            for ($try = 1; $lock === false || !flock($lock, LOCK_EX | LOCK_NB); $try++) {
                if ($lock === false || $try >= 5) {
                    if ($lock) fclose($lock);
                    return ['status' => 'locked', 'failed' => []];
                }
                usleep(200000);
            }
        }
        $release = function () use (&$lock) {
            if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
        };

        $now = self::readVersion($kept['live'] . '/VERSION');
        if ($now !== $kept['version']) {
            $release();
            // No VERSION at all is a tree caught mid-move: nothing is written into it.
            return ['status' => $now === null ? 'version_unreadable' : 'deployed', 'failed' => []];
        }

        $failed = [];
        foreach ($kept['files'] as $rel_path => $bytes) {
            $live_file = $kept['live'] . '/' . $rel_path;
            if ($bytes === null) {
                if (is_file($live_file) && !@unlink($live_file)) $failed[] = $rel_path;
                continue;
            }
            // Written beside and renamed over, so a kill mid-write leaves a whole file.
            $tmp = $live_file . '.restore' . getmypid();
            $ok = (@file_put_contents($tmp, $bytes) === strlen($bytes));
            if ($ok && is_file($live_file)) {
                @chmod($tmp, fileperms($live_file) & 07777);
                if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
                    @chown($tmp, fileowner($live_file));
                    @chgrp($tmp, filegroup($live_file));
                }
            }
            if (!$ok || !@rename($tmp, $live_file)) {
                @unlink($tmp);
                $failed[] = $rel_path;
                continue;
            }
            if (function_exists('opcache_invalidate')) {
                opcache_invalidate($live_file, true);
            }
        }

        if (!$in_process && $stage_location !== '' && is_dir($stage_location)) {
            exec('rm -rf -- ' . escapeshellarg(rtrim($stage_location, '/')));
        }
        $release();
        return ['status' => 'restored', 'failed' => $failed];
    }

    /** A VERSION file's release number, or null when it is missing or malformed. */
    private static function readVersion(string $path): ?string {
        $v = is_readable($path) ? trim((string)@file_get_contents($path)) : '';
        return preg_match('/^\d+\.\d+\.\d+$/', $v) ? $v : null;
    }

    // ============================================
    // COMPONENT ARCHIVE FETCH
    // ============================================

    /**
     * The upgrade source's published-archives manifest (?serve-upgrade=1).
     *
     * A failure that can pass is asked again: no connection, a timeout, a 5xx
     * (a site mid-upgrade answers 503 behind its holding script), a 429, or an
     * answer that is not a JSON object. Any other answer is final. The waits
     * between tries default to 5, 15 and 30 seconds.
     *
     * @param string        $source  The upgrade source, e.g. https://getjoinery.com.
     * @param int[]         $waits   Seconds before each retry; its length is the retry count.
     * @param callable|null $get     fn(string $url): array{0: int, 1: string, 2: string}
     *                               (HTTP status, body, network error) - for tests.
     * @param callable|null $sleep   fn(int $seconds) - for tests.
     * @return array{manifest: ?array, error: string, url: string, tries: int}
     */
    public static function fetchReleaseManifest($source, array $waits = array(5, 15, 30), $get = null, $sleep = null) {
        $url = rtrim((string)$source, '/') . '/utils/upgrade?serve-upgrade=1';
        $get = $get ?: function ($u) {
            $ch = curl_init($u);
            curl_setopt_array($ch, array(
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS      => 5,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT        => 30,
            ));
            $body = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = $body === false ? curl_error($ch) : '';
            return array($status, $body === false ? '' : (string)$body, $err);
        };
        $sleep = $sleep ?: function ($s) { sleep($s); };

        $tries = 0;
        $error = '';
        while (true) {
            $tries++;
            list($status, $body, $net_error) = $get($url);
            if ($net_error !== '') {
                $error = 'could not connect: ' . $net_error;
                $retry = true;
            } elseif ($status === 200) {
                $manifest = json_decode($body, true);
                if (is_array($manifest)) {
                    return array('manifest' => $manifest, 'error' => '', 'url' => $url, 'tries' => $tries);
                }
                $error = 'the answer was not the manifest (not JSON)';
                $retry = true;
            } else {
                $error = 'HTTP ' . $status;
                $retry = $status >= 500 || $status === 429 || $status === 0;
            }
            if (!$retry || $tries > count($waits)) {
                break;
            }
            $sleep((int)$waits[$tries - 1]);
        }
        return array(
            'manifest' => null,
            'error'    => $error . ($tries > 1 ? " (after {$tries} tries)" : ''),
            'url'      => $url,
            'tries'    => $tries,
        );
    }

    /**
     * Unpack a .tar.gz into the folder $dir: '' when it is done, else why not.
     *
     * The one way this platform's PHP unpacks a release or a package, for root
     * above all. What comes out belongs to this process and nobody else can
     * write it, whatever owner or mode the archive names, $dir itself keeps
     * the mode it has, and it is files and folders alone: anything else ends
     * it. It says nothing about whose archive it is: PackageSignature does.
     *
     * $dir is the caller's own and new; on a failure what came out is still in
     * it, and the caller removes the folder.
     */
    public static function unpackArchive(string $archive, string $dir): string {
        $out = array();
        $exit = 0;
        exec('umask 022; tar -xzf ' . escapeshellarg($archive) . ' -C ' . escapeshellarg($dir)
            . ' --no-same-owner --no-same-permissions --no-overwrite-dir 2>&1', $out, $exit);
        if ($exit !== 0) {
            return self::plainNames(array_slice($out, 0, 5), ' ');
        }
        $odd = array();
        exec('find ' . escapeshellarg($dir) . ' -mindepth 1 ! -type f ! -type d -printf "%P\n" 2>&1', $odd, $exit);
        return ($exit !== 0 || $odd)
            ? 'it holds something that is neither a file nor a folder: ' . self::plainNames(array_slice($odd, 0, 3)) : '';
    }

    /** Names and messages that came out of an archive, as text a terminal shows and does not obey. */
    private static function plainNames(array $names, string $glue = ', '): string {
        return mb_substr((string)preg_replace('/[^\x20-\x7e]/', '?', implode($glue, $names)), 0, 500);
    }

    /**
     * Download the archive of one plugin or theme and put its folder, and
     * nothing else, into $target_dir.
     *
     * It is unpacked in a folder of its own under $work_parent, which nobody
     * else can enter. The archive must hold exactly the one folder asked for,
     * $check looks at it there, and only then does it move to its place, where
     * nothing may be yet. However this returns, the folder it worked in is
     * gone. A $check that ends the process leaves it for whoever clears
     * $work_parent.
     *
     * upgrade.php is the caller, into staging. To put a package into the live
     * tree, use PluginManager::refreshFromUpstream().
     *
     * @param string   $url         Absolute URL of the archive
     * @param string   $target_dir  The plugins/ or theme/ folder being filled; made if absent
     * @param string   $name        The package's folder name
     * @param string   $work_parent A folder of this process's own, on the same disk as $target_dir
     * @param callable $check       function(string $dir): string, '' to go on, or why it is left out
     * @return array{success: bool, error?: string}
     */
    public static function downloadPackage(string $url, string $target_dir, string $name, string $work_parent, callable $check): array {
        $no = function (string $why) { return array('success' => false, 'error' => $why); };
        if (preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]*\z/', $name) !== 1) {
            return $no('that is not a package name');
        }
        $target = rtrim($target_dir, '/') . '/' . $name;
        $work = rtrim($work_parent, '/') . '/.package-' . bin2hex(random_bytes(8));
        if (!@mkdir($work, 0700)) {
            return $no("There is no folder to unpack {$name} in");
        }
        try {
            $archive = $work . '/archive.tar.gz';
            $out = $work . '/out';
            $why = @mkdir($out, 0700) ? self::fetchArchive($url, $archive, $name) : "There is no folder to unpack {$name} in";
            if ($why !== '') {
                return $no($why);
            }
            $why = self::unpackArchive($archive, $out);
            @unlink($archive);
            if ($why !== '') {
                return $no("Extract of {$name} failed: {$why}");
            }
            $found = array_values(array_diff(@scandir($out) ?: array(), array('.', '..')));
            if ($found !== array($name) || !is_dir($out . '/' . $name)) {
                return $no('The archive does not hold the folder ' . $name . ' alone; it holds: ' . self::plainNames(array_slice($found, 0, 5)));
            }
            $why = (string)$check($out . '/' . $name);
            if ($why !== '') {
                return $no($why);
            }
            if (!is_dir($target_dir) && !@mkdir($target_dir, 0755, true)) {
                return $no("The folder {$target_dir} could not be made");
            }
            clearstatcache();
            if (file_exists($target) || is_link($target)) {
                return $no("There is a {$name} in its place already");
            }
            return @rename($out . '/' . $name, $target) ? array('success' => true) : $no("{$name} could not be moved into its place");
        } finally {
            exec('rm -rf -- ' . escapeshellarg($work));
        }
    }

    /** Fetch $url into the new file $to: '' when it is there, else why not. */
    private static function fetchArchive(string $url, string $to, string $label): string {
        $fp = @fopen($to, 'x');
        if ($fp === false) {
            return "There is no file to download {$label} into";
        }
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_FILE => $fp,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_CONNECTTIMEOUT => 30,
            CURLOPT_FOLLOWLOCATION => true,
        ]);
        $success = curl_exec($ch);
        $error = curl_error($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        fclose($fp);
        if (!$success || $http_code !== 200) {
            return "Download of {$label} failed: {$error} (HTTP {$http_code})";
        }
        // A redirect to an HTML error page is still a 200. Anything this small
        // is not an archive, and tar's complaint about it is unreadable.
        return filesize($to) < 100 ? "Downloaded {$label} is too small to be an archive" : '';
    }

    /**
     * The CLI php, quoted for a shell. Under the web server PHP_BINARY is
     * php-fpm, which runs no script. PhpCli holds the same lookup, but this
     * file runs before the swap against the previous release's classes, where
     * PhpCli may not exist yet, so it keeps its own copy.
     */
    private static function cliPhp(): string {
        foreach (array(PHP_BINDIR . '/php', '/usr/bin/php', '/usr/local/bin/php') as $candidate) {
            if (@is_executable($candidate)) {
                return escapeshellarg($candidate);
            }
        }
        return 'php';
    }
}

?>
