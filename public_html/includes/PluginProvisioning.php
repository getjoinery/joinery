<?php
/**
 * PluginProvisioning - detects whether the external runtime resources a
 * plugin depends on are working, and reports which are not.
 *
 * It complements update_database: where update_database handles the database
 * side of plugin setup, this handles mail servers, relays, services and
 * other resources a plugin needs at runtime. It only ever DETECTS and
 * REPORTS — it never executes a fix.
 *
 * A plugin lists its dependencies under `contracts.provisioner` in plugin.json.
 * Each provisioner carries a `check` object whose `type` is either:
 *   - `code`  — invoke the plugin's own resource-acquisition routine and catch
 *               its failure (the most accurate check; sees what PHP reaches out
 *               to acquire).
 *   - `probe` — open a TCP connection to a host/port (sees push-style
 *               dependencies PHP never connects to, e.g. an inbound mail server).
 *
 * See specs/implemented/plugin_provisioning_checks.md and the
 * "Declaring host provisioners" section of docs/plugin_developer_guide.md.
 *
 * A provisioner declared `"fleet_report": true` is also run on a schedule
 * (tasks/PluginHealthReport.php) and its result recorded, so a management
 * node reads it with the rest of the node's status. See recordFleetReport().
 *
 * @version 1.13 - the Composer check names a library that is not as composer.lock has it, not only those composer.json names
 * @version 1.12 - a report whose reasons would take it past what the agent carries has the longest cut (fitChecks(), card 375)
 * @version 1.11 - the recorded report carries what the site's local forks lack (ForkSecurity)
 * @version 1.10 - a probe of an IPv6 address connects
 * @version 1.9 - provisioners are contracts.provisioner entries; errorsFor() checks each check at activation; one written wrong shows as a failed check
 * @version 1.8 - the fleet report carries core's Composer check (composerCheck: the composerAutoLoad setting
 *                accepted, and ComposerValidator finding the loaded vendor tree whole), so a node carrying a
 *                refused path or a broken vendor tree says so to its management node without a shell
 * @version 1.7 - an unmet check names the plugin's own installer (`fixed_by_installer`), never a script
 *                path to run by hand; a declaration still carrying `script`, or naming the installer on a
 *                plugin that has none, is an error (plugin_installer_from_the_browser.md D3)
 * @version 1.6 - no fix command for a check that cannot be met on this site (ProvisioningCheckRefused)
 * @version 1.5 - the mail check passes when either the mail service or its fallback works, as the sender
 *                tries both; a failure names each
 * @version 1.4 - the fleet report carries core's own check that the site can send mail (outboundMailCheck: a mail
 *                service set, and its provider's settings complete), so a site that cannot fails its node's health
 *                (fleet_security_patching WP10)
 * @version 1.3 - host-gateway in a container with no default route is unmet, not Docker's default
 *                bridge gateway: a site runs on a network of its own (node_outbound_and_transfer WP2)
 * @version 1.2 - fleet reporting: recordFleetReport() / recordedFleetReport()
 * @version 1.1
 */

require_once(__DIR__ . '/PathHelper.php');
require_once(__DIR__ . '/ProvisioningCheckFailed.php');
require_once(__DIR__ . '/PluginHelper.php');

class PluginProvisioning {

    /** Wall-clock bound, in seconds, the system enforces on a probe socket. */
    const PROBE_TIMEOUT = 5;

    /**
     * Read the `contracts.provisioner` entries of every ACTIVE plugin.
     * Plugins that declare none are omitted.
     *
     * @return array [pluginName => [provisioner declaration, ...], ...]
     */
    public static function getProvisioners() {
        $result = [];
        foreach (PluginHelper::getActivePlugins() as $name => $helper) {
            $declared = self::listed((string)$name);
            if (!empty($declared)) {
                $result[$name] = $declared;
            }
        }
        return $result;
    }

    /**
     * What a plugin lists under contracts.provisioner, as written. Read from
     * the manifest itself, not through PluginContracts::entries(), which
     * leaves out an entry it cannot use: a dependency check that is written
     * wrong must show as a failed check, never as no check. Something listed
     * that is not a list reads as one unusable entry.
     *
     * @return array
     */
    private static function listed(string $plugin): array {
        $manifest = PluginContracts::manifestFor($plugin);
        $block = is_array($manifest) && is_array($manifest['contracts'] ?? null) ? $manifest['contracts'] : array();
        if (!array_key_exists('provisioner', $block)) {
            return array();
        }
        $listed = $block['provisioner'];
        return (is_array($listed) && array_is_list($listed)) ? $listed : array($listed);
    }

    /**
     * What is wrong with what a plugin lists under contracts.provisioner,
     * beyond the entry's shape (PluginContracts::errorsFor() reads that):
     * the inside of each `check`. Run when a plugin is validated and on
     * every sync.
     *
     * @return string[]
     */
    public static function errorsFor(string $plugin): array {
        $errors = array();
        foreach (self::listed($plugin) as $i => $declaration) {
            $problem = self::declarationProblem($plugin, $declaration);
            if ($problem !== null) {
                $name = (is_array($declaration) && is_string($declaration['key'] ?? null)) ? "'{$declaration['key']}'" : 'entry ' . ($i + 1);
                $errors[] = "contracts 'provisioner' {$name}: {$problem}";
            }
        }
        return $errors;
    }

    /** Why a listed provisioner cannot be run as written, or null. No check is run. */
    private static function declarationProblem(string $plugin, $declaration): ?string {
        if (!is_array($declaration) || !is_string($declaration['key'] ?? null) || trim($declaration['key']) === '') {
            return 'an entry is an object with a key';
        }
        if (array_key_exists('script', $declaration)) {
            return "'script' is not read; declare \"fixed_by_installer\": true when the plugin's host_installer fixes this check";
        }
        $manifest = PluginContracts::manifestFor($plugin);
        $installer = is_array($manifest) ? ($manifest['host_installer'] ?? '') : '';
        if (!empty($declaration['fixed_by_installer']) && !(is_string($installer) && $installer !== '')) {
            return 'fixed_by_installer is set, but the plugin declares no host_installer to run';
        }
        $check = $declaration['check'] ?? null;
        if (!is_array($check) || !is_string($check['type'] ?? null)) {
            return "'check' needs a type";
        }
        if ($check['type'] === 'code') {
            if (!is_string($check['call'] ?? null) || substr_count($check['call'], '::') !== 1) {
                return "a code check's 'call' must be in Class::method form";
            }
            return null;
        }
        if ($check['type'] === 'probe') {
            if (($check['probe'] ?? 'tcp') !== 'tcp') {
                return "unsupported probe kind '" . (string)$check['probe'] . "'";
            }
            if (!is_string($check['host'] ?? null) || $check['host'] === '') {
                return 'a probe needs a host';
            }
            return null;
        }
        return "unknown check type '{$check['type']}'";
    }

    /**
     * Run every active plugin's provisioning checks, live. Nothing is persisted.
     *
     * @return array [pluginName => [provisionerKey => resultArray, ...], ...]
     *               resultArray = [key, label, details, state, reason,
     *                              fixed_by_installer?]
     *               state ∈ {verified, reachable, unmet, error}
     */
    public static function runChecks() {
        $output = [];
        foreach (self::getProvisioners() as $plugin => $provisioners) {
            $output[$plugin] = [];
            foreach ($provisioners as $i => $declaration) {
                if (!is_array($declaration) || !is_string($declaration['key'] ?? null) || trim($declaration['key']) === '') {
                    // Written wrong: a failed check, never a missing one.
                    $key = 'entry_' . ($i + 1);
                    $output[$plugin][$key] = [
                        'key' => $key, 'label' => 'Dependency check ' . ($i + 1), 'details' => '',
                        'state' => 'error', 'reason' => 'This dependency check is not written as an object with a key, so it cannot be run.',
                    ];
                    continue;
                }
                $output[$plugin][$declaration['key']] = self::runOne($plugin, $declaration);
            }
        }
        return $output;
    }

    /** The setting the recorded fleet report lives in (settings.json). */
    const FLEET_REPORT_SETTING = 'plugin_fleet_report';

    /** Bounds on one recorded report: a reason is prose for a person, and the
     *  whole report rides every status report a management node receives. */
    const FLEET_REASON_MAX = 500;
    const FLEET_CHECKS_MAX = 50;
    /** The most a recorded report may be, as JSON. The agent that carries it
     *  drops a whole record above 64 KiB, checks and all. */
    const FLEET_REPORT_BYTES_MAX = 61440;

    /**
     * Run every active plugin's provisioners declared `fleet_report`, live.
     *
     * @return array ['checked' => UTC 'Y-m-d H:i:s', 'checks' => [
     *                 ['plugin', 'key', 'label', 'state', 'reason'], ...]]
     */
    public static function runFleetReport() {
        // Core's own first: the site can send mail, and its Composer libraries
        // load. Not a plugin's, so they are listed under the name core, and
        // first so the cap never drops them.
        $checks = [self::outboundMailCheck(), self::composerCheck()];
        foreach (self::getProvisioners() as $plugin => $provisioners) {
            foreach ($provisioners as $declaration) {
                if (!is_array($declaration) || empty($declaration['key'])
                        || empty($declaration['fleet_report'])) {
                    continue;
                }
                if (count($checks) >= self::FLEET_CHECKS_MAX) {
                    break 2;
                }
                $one = self::runOne($plugin, $declaration);
                $checks[] = [
                    'plugin' => (string)$plugin,
                    'key'    => (string)$one['key'],
                    'label'  => (string)$one['label'],
                    'state'  => (string)$one['state'],
                    'reason' => mb_substr((string)$one['reason'], 0, self::FLEET_REASON_MAX),
                ];
            }
        }
        return ['checked' => gmdate('Y-m-d H:i:s'), 'checks' => $checks];
    }

    /**
     * Whether this site can send mail: its mail service (email_service), or
     * else its fallback (email_fallback_service), is one this release carries
     * and that provider says its own settings are complete
     * (validateConfiguration). EmailSender sends with the fallback when the
     * service is not named, and tries it when the service fails, so either one
     * working is mail leaving. A site with neither sends nothing at all: no
     * password reset, no notice, no receipt (xandyliberato.com after its
     * conversion, 2026-10-21; fleet_security_patching WP10). Reported to a
     * management node with the plugin checks, where a failure fails the node's
     * health.
     *
     * $service and $fallback name the services instead of the site's settings
     * (a test).
     */
    public static function outboundMailCheck(?string $service = null, ?string $fallback = null): array {
        $out = ['plugin' => 'core', 'key' => 'outbound_mail', 'label' => 'This site can send mail', 'state' => 'verified', 'reason' => ''];
        $settings = Globalvars::get_instance();
        $named = array_values(array_unique(array_filter(array(
            trim((string)($service ?? EmailSender::activeServiceKey())),
            trim((string)($fallback ?? $settings->get_setting('email_fallback_service'))),
        ), 'strlen')));
        if (!$named) {
            $out['state'] = 'error';
            $out['reason'] = 'No mail service is set (email_service), so nothing this site sends leaves it: password resets, notices, receipts. Choose one in the email settings.';
            return $out;
        }
        $why = array();
        foreach ($named as $i => $key) {
            $provider = EmailSender::providerFor($key);
            if (!$provider) {
                $what = "the mail service '{$key}'";
                $problem = 'is not one this release carries';
            } else {
                $class = get_class($provider);
                $v = $class::validateConfiguration();
                if (!empty($v['valid'])) {
                    return $out;
                }
                $what = $class::getLabel();
                $problem = 'is not set up: ' . implode('; ', array_map('strval', (array)($v['errors'] ?? array())));
            }
            $why[] = ($i === 0 ? $what : 'its fallback, ' . $what . ',') . ' ' . $problem;
        }
        $out['state'] = 'error';
        $out['reason'] = mb_substr(ucfirst(implode('; and ', $why)) . '. Nothing this site sends leaves it. Set one up in the email settings.', 0, self::FLEET_REASON_MAX);
        return $out;
    }

    /**
     * Whether this site's Composer libraries load from the path its settings
     * name: the composerAutoLoad setting is one PathHelper accepts, and the
     * vendor tree the site loads (ComposerValidator: autoload.php, every
     * required package at composer.lock's version, every active plugin's
     * declared packages) is whole. A refused setting alone is `unmet`: the
     * site runs, since PathHelper loads ../vendor/ in its place, but the
     * setting says something else and someone should set it right. So is a
     * library that is not as composer.lock has it while every one
     * composer.json names is (ComposerValidator::behindTheList()): the site
     * runs on an older one, which may lack a security fix, until an upgrade's
     * install works. A broken vendor tree is `error`, in the validator's own
     * words. Reported to a management node with the plugin checks, where
     * either fails the node's health; it is how a node that still carries an
     * old vendor path, or a tree an upgrade left short, says so without a shell.
     *
     * A path is configuration, not a secret, so the refused value is named.
     * The validator reads composer.json, composer.lock and the vendor tree's
     * installed.json and runs no command, which is why this can run hourly.
     *
     * $problem is PathHelper::composerSettingProblem()'s answer (a string, or
     * null for none) and $validator the validator to read, in place of the
     * site's own (a test).
     */
    public static function composerCheck($problem = false, ?ComposerValidator $validator = null): array {
        $out = ['plugin' => 'core', 'key' => 'composer', 'label' => 'The Composer path and libraries are right', 'state' => 'verified', 'reason' => ''];
        if ($problem === false) {
            $problem = PathHelper::composerSettingProblem();
        }
        $problem = $problem === null ? null : (string)$problem;
        $errors = array();
        $behind = array();
        try {
            $validator = $validator ?? new ComposerValidator();
            if ($validator->validate()) {
                $behind = $validator->behindTheList();
            } else {
                $errors = array_values(array_filter(array_map('strval', (array)$validator->getErrors()), 'strlen'));
                if (!$errors) {
                    $errors = array('the Composer libraries did not validate, and the validator gave no reason');
                }
            }
        } catch (Throwable $e) {
            $errors = array('the Composer check itself failed: ' . $e->getMessage());
        }
        if ($errors) {
            $out['state'] = 'error';
            $why = ($problem !== null ? $problem . '. ' : '') . 'Composer libraries: ' . implode('; ', $errors);
            $out['reason'] = mb_substr($why, 0, self::FLEET_REASON_MAX);
            return $out;
        }
        $unmet = array();
        if ($problem !== null) {
            $unmet[] = $problem . '. The site runs on ../vendor/; set the Composer path to ../vendor/ in the settings so the setting says what loads.';
        }
        if ($behind) {
            $unmet[] = 'Libraries not as this release has them: ' . implode('; ', $behind) . '. The next upgrade installs them; its output says why if it cannot.';
        }
        if ($unmet) {
            $out['state'] = 'unmet';
            $out['reason'] = mb_substr(implode(' ', $unmet), 0, self::FLEET_REASON_MAX);
        }
        return $out;
    }

    /**
     * Run the fleet-reported provisioners and record the result.
     *
     * Recorded rather than run on request because the node's status reaches a
     * management node two ways, and one of them (the agent's check_status)
     * reads the database and runs no PHP. Both read this one record, so the
     * two transports report the same answer.
     *
     * The record also carries `fork_security`: which local forks in use lack
     * a security fix their original has (ForkSecurity::section()). It is
     * worked out here and not in runFleetReport(), because it builds on the
     * section recorded last.
     *
     * @return array the report recorded
     */
    public static function recordFleetReport() {
        $previous = self::recordedFleetReport();
        $report = self::fitChecks(self::runFleetReport());
        $report = self::withForkSecurity($report, ForkSecurity::for_report(
            is_array($previous) && is_array($previous['fork_security'] ?? null) ? $previous['fork_security'] : null,
            (string)$report['checked']));
        Setting::put(self::FLEET_REPORT_SETTING, self::reportJson($report));
        return $report;
    }

    /** A report as it is recorded. A byte that is no text (a program's output in a reason) costs that byte, not the report. */
    private static function reportJson(array $report): string {
        return (string)json_encode($report, JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * A report whose checks fit FLEET_REPORT_BYTES_MAX. The longest reasons are
     * cut, all to one length and no shorter than it takes, and after them the
     * labels: every check stays, with its state. JSON writes a letter outside
     * ASCII as six bytes, so fifty full reasons in such letters are 150 KiB. Pure.
     */
    public static function fitChecks(array $report): array {
        $fits = function (array $r) { return strlen(self::reportJson($r)) <= self::FLEET_REPORT_BYTES_MAX; };
        foreach (array('reason', 'label') as $field) {
            if ($fits($report)) {
                return $report;
            }
            $cut = function (int $length) use ($report, $field) {
                foreach ($report['checks'] as $i => $check) {
                    if (mb_strlen((string)$check[$field]) > $length) {
                        $report['checks'][$i][$field] = mb_substr((string)$check[$field], 0, $length) . '…';
                    }
                }
                return $report;
            };
            $low = 0;
            $high = max(array_map('mb_strlen', array_column($report['checks'], $field)));
            while ($low < $high) {
                $middle = intdiv($low + $high + 1, 2);
                if ($fits($cut($middle))) { $low = $middle; } else { $high = $middle - 1; }
            }
            $report = $cut($low);
        }
        return $report;
    }

    /**
     * A report with its fork_security section. Null adds nothing: the site
     * then does not say. The checks come first: a report that would pass
     * FLEET_REPORT_BYTES_MAX with the section carries the section emptied,
     * its `more` counting the forks it had, and every check as it was. Pure.
     */
    public static function withForkSecurity(array $report, ?array $section): array {
        if ($section === null) {
            return $report;
        }
        $report['fork_security'] = $section;
        if (strlen(self::reportJson($report)) > self::FLEET_REPORT_BYTES_MAX) {
            $report['fork_security'] = array('lacking' => array(), 'more' => min(ForkSecurity::MORE_MAX,
                count((array)($section['lacking'] ?? array())) + (int)($section['more'] ?? 0)));
        }
        return $report;
    }

    /**
     * The last recorded fleet report, or null when none has been recorded.
     */
    public static function recordedFleetReport() {
        $raw = (string)Globalvars::get_instance()->get_setting(self::FLEET_REPORT_SETTING, true, true);
        if ($raw === '') {
            return null;
        }
        $report = json_decode($raw, true);
        return (is_array($report) && isset($report['checks']) && is_array($report['checks'])) ? $report : null;
    }

    /**
     * Evaluate a single provisioner declaration.
     */
    private static function runOne($plugin, array $declaration) {
        $result = [
            'key'     => $declaration['key'],
            'label'   => $declaration['label'] ?? $declaration['key'],
            'details' => $declaration['details'] ?? '',
            'state'   => 'error',
            'reason'  => '',
        ];

        // Root only ever runs a plugin's declared host_installer, so a check
        // names that, never a script of its own: a second path per check
        // would be a second list of files that could run as root.
        if (array_key_exists('script', $declaration)) {
            $result['reason'] = "Provisioner declares 'script', which is no longer read. "
                . "Declare \"fixed_by_installer\": true when the plugin's host_installer fixes this check.";
            return $result;
        }
        $fixed_by_installer = !empty($declaration['fixed_by_installer']);
        if ($fixed_by_installer && !self::hasHostInstaller($plugin)) {
            $result['reason'] = "Provisioner declares fixed_by_installer, but the plugin declares no host_installer to run.";
            return $result;
        }

        $check = $declaration['check'] ?? null;
        if (!is_array($check) || empty($check['type'])) {
            $result['reason'] = 'Provisioner declaration is missing a valid check.';
            return $result;
        }

        // v1 has two check types; a plain match is all that is warranted.
        $outcome = match ($check['type']) {
            'code'  => self::runCodeCheck($plugin, $check),
            'probe' => self::runProbeCheck($check),
            default => ['state' => 'error', 'reason' => "Unknown check type '{$check['type']}'."],
        };
        $result['state']  = $outcome['state'];
        $result['reason'] = $outcome['reason'];

        // The page offers Run setup again only for an unmet check the
        // plugin's installer could fix, and not one refused on this site.
        if ($result['state'] === 'unmet' && empty($outcome['refused']) && $fixed_by_installer) {
            $result['fixed_by_installer'] = true;
        }

        return $result;
    }

    /** Whether the plugin's manifest declares a non-empty host_installer. */
    public static function hasHostInstaller($plugin) {
        $helper = PluginHelper::getInstance($plugin);
        $declared = $helper ? $helper->get('host_installer', '') : '';
        return is_string($declared) && $declared !== '';
    }

    /**
     * Code check: invoke the plugin's acquisition routine and catch the result.
     *
     * Returns normally               → verified
     * Throws ProvisioningCheckFailed  → unmet (the expected dependency failure;
 *                                   ProvisioningCheckRefused: no fix command)
     * Throws anything else / unloadable → error (the check itself is faulty)
     */
    private static function runCodeCheck($plugin, array $check) {
        $call = $check['call'] ?? '';
        if (substr_count($call, '::') !== 1) {
            return ['state' => 'error', 'reason' => "Code check 'call' must be in Class::method form."];
        }
        [$class, $method] = explode('::', $call, 2);

        // Convention: the check class lives in the plugin's includes/ directory.
        if (!class_exists($class)) {
            $file = PathHelper::getIncludePath('plugins/' . $plugin . '/includes/' . $class . '.php');
            if (is_file($file)) {
                require_once($file);
            }
        }
        if (!class_exists($class) || !method_exists($class, $method)) {
            return ['state' => 'error', 'reason' => "Check method {$call} could not be loaded."];
        }

        try {
            call_user_func([$class, $method]);
            return ['state' => 'verified', 'reason' => ''];
        } catch (ProvisioningCheckFailed $e) {
            return ['state' => 'unmet', 'reason' => $e->getMessage(), 'refused' => $e instanceof ProvisioningCheckRefused];
        } catch (\Throwable $e) {
            return ['state' => 'error', 'reason' => 'Check method raised an unexpected error: ' . $e->getMessage()];
        }
    }

    /**
     * Probe check: open a TCP connection within a system-enforced timeout.
     *
     * Connects   → reachable (something is listening; correctness unconfirmed)
     * Refused/timeout → unmet
     * Bad declaration → error
     */
    private static function runProbeCheck(array $check) {
        $kind = $check['probe'] ?? 'tcp';
        if ($kind !== 'tcp') {
            return ['state' => 'error', 'reason' => "Unsupported probe kind '{$kind}'."];
        }

        $host = $check['host'] ?? '';
        $port = $check['port'] ?? null;
        if (!is_string($host) || $host === '') {
            return ['state' => 'error', 'reason' => 'Probe declaration is missing a host.'];
        }
        if (!is_int($port) || $port < 1 || $port > 65535) {
            return ['state' => 'error', 'reason' => 'Probe declaration has an invalid port.'];
        }

        $resolved = self::resolveHost($host);
        if ($resolved === null) {
            return ['state' => 'unmet', 'reason' => 'this container has no default route, so the host cannot be reached'];
        }

        $errno  = 0;
        $errstr = '';
        $conn = @fsockopen(IpAddress::inUrl($resolved), $port, $errno, $errstr, self::PROBE_TIMEOUT);
        if ($conn) {
            fclose($conn);
            return ['state' => 'reachable', 'reason' => ''];
        }

        $why = trim($errstr) !== '' ? trim($errstr) : 'connection refused';
        return ['state' => 'unmet', 'reason' => $why . ' (' . IpAddress::inUrl($resolved) . ":{$port})"];
    }

    /**
     * Resolve a probe host. A literal IP/hostname passes through unchanged;
     * the `host-gateway` token resolves to whatever reaches services on the
     * host from where this code runs, or null in a container with no default
     * route, from which nothing reaches the host.
     */
    public static function resolveHost($host) {
        if ($host !== 'host-gateway') {
            return $host;
        }

        // Bare metal: services on the host are simply localhost. The deployment
        // environment is recorded once at install time (spec
        // deployment_environment_flag) — no runtime container detection.
        if (Globalvars::get_instance()->get_setting('deployment_environment', true, true) !== 'docker') {
            return '127.0.0.1';
        }

        // In a container: the host is the container's default-route gateway.
        $route = @file_get_contents('/proc/net/route');
        if ($route !== false) {
            foreach (explode("\n", $route) as $line) {
                $fields = preg_split('/\s+/', trim($line));
                // Fields: Iface Destination Gateway Flags ...
                if (count($fields) < 3 || $fields[1] !== '00000000') {
                    continue;
                }
                $gatewayHex = $fields[2];
                if (strlen($gatewayHex) === 8 && ctype_xdigit($gatewayHex)) {
                    // /proc stores the address little-endian.
                    $octets = array_reverse(str_split($gatewayHex, 2));
                    return implode('.', array_map('hexdec', $octets));
                }
            }
        }

        // No default route: nothing reaches the host from here. A site runs on
        // a network of its own, so no fixed address would be the host either.
        return null;
    }
}
