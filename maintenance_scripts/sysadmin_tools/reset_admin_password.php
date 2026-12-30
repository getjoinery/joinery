<?php
/**
 * reset_admin_password.php — set a Joinery account's password from the server.
 *
 * The recovery path of last resort. Every other route back into an account goes
 * through email or a passkey, and a fresh install has neither: no mail provider
 * is configured yet, and on most VPS providers outbound port 25 is blocked at
 * the account level, so a local MTA cannot deliver either. Someone who sets a
 * password at the forced first-login change and then forgets it has, without
 * this tool, only hand-editing Postgres.
 *
 * It lives in sysadmin_tools/ rather than public_html/utils/ deliberately.
 * /utils/<name> is web-routable and the router applies no permission check of
 * its own — every script in there guards itself, and one forgotten guard on a
 * password reset is an internet-facing account takeover. This directory is
 * outside the web root entirely; the CLI SAPI check below is the second line.
 *
 * Usage:
 *   sudo php reset_admin_password.php [--user-id=N | --username=NAME | --email=ADDRESS]
 *                                     [--set-email=ADDRESS] [--password-file=PATH]
 *                                     [--clear-second-factor] [--chosen] [--yes]
 *
 *   --user-id=N             Account to reset, by its id (an installer names the
 *                           seeded admin, user 1, this way).
 *   --username=NAME         Account to reset, by its username.
 *   --email=ADDRESS         Account to reset, by its email. With none of the
 *                           three, the only permission-10 account when there is
 *                           exactly one.
 *   --set-email=ADDRESS     Also change the account's address, in the same save
 *                           as the password. An installer supplies the owner's
 *                           real address here so the account is recoverable by
 *                           email from the moment it has a working password —
 *                           there is no window in which a fresh credential sits
 *                           on an address nobody can receive mail at.
 *   --password-file=PATH    Read the new password from the first line of PATH.
 *                           Without it, the password is prompted for with echo
 *                           off. There is no positional password argument —
 *                           it would land in shell history and in `ps`.
 *   --clear-second-factor   Also remove every passkey, turn off the
 *                           authenticator app and rotate the trusted-device
 *                           key, so the new password signs in on its own.
 *                           Opt-in: losing a password often means losing the
 *                           factor with it (same phone, same laptop), but
 *                           wiping one should be a decision rather than a
 *                           side effect of a routine password change. With
 *                           fewer than 3 recovery codes left, every passkey
 *                           that opens the account's encrypted content is
 *                           kept: which one the person still has is not
 *                           known here. Sign-in then lets the password past
 *                           them for DnsRecovery::WAIVER_DAYS days, held to
 *                           setting up an authenticator app; confirming with
 *                           a kept passkey ends that.
 *   --chosen                The password was chosen by the account's owner (a
 *                           deploy form), so it is NOT marked for change at
 *                           first login. Without this the account is left with
 *                           usr_force_password_change set, because a password
 *                           nobody chose — generated, printed, or typed by an
 *                           operator on the owner's behalf — is a way in, not
 *                           a permanent credential.
 *   --yes                   Skip the confirmation prompt.
 *
 * Unless --chosen says otherwise, the account is left with
 * usr_force_password_change set, so the password typed here is a way in, not a
 * permanent credential. Changing the password also revokes every active API
 * session key for that user (User::save handles it) and signs every browser
 * out at its next request, which ends any vault it has open.
 *
 * Validate with `php -l` only — never the file validator, which executes the
 * file it is checking.
 *
 * @version 1.5 - --clear-second-factor removes passkeys too, and what is left on is said for them as for the app
 * @version 1.4.1 - the closing line promises a forced change only where one is set
 * @version 1.4 - the password file is read before the site loads: the file is the caller's
 *                (root's, mode 600), and once the site has loaded this process may no longer
 *                be the user who can read it (includes/RootEntry.php)
 * @version 1.3 - --user-id and --username pick the account: an account may have no email
 *                (spec optional_username), and the seeded admin is user 1, username admin
 * @version 1.2 - --chosen: a password the owner picked on a deploy form is not marked for
 *                change at first login; the forced change is for passwords nobody chose
 * @version 1.1
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

// The options and the password file come first, before any of the site is
// loaded: the file belongs to whoever started this (the installer writes it
// as root, mode 600), and loading the site may make this process the web
// user (includes/RootEntry.php), who cannot read it.
$opts = rap_opts($argv);
if (isset($opts['help'])) {
    rap_usage(0);
}
$password_from_file = null;
if (isset($opts['password-file'])) {
    $path = $opts['password-file'];
    if (!is_string($path) || $path === '') {
        fwrite(STDERR, "ERROR: --password-file needs a path.\n");
        exit(2);
    }
    if (!is_readable($path)) {
        fwrite(STDERR, "ERROR: cannot read password file: {$path}\n");
        exit(1);
    }
    $contents = file_get_contents($path);
    if ($contents === false) {
        fwrite(STDERR, "ERROR: failed to read password file: {$path}\n");
        exit(1);
    }
    $lines = preg_split('/\r\n|\r|\n/', $contents);
    $password_from_file = rtrim((string)$lines[0]);
    unset($contents, $lines);
}

require_once(__DIR__ . '/../../public_html/includes/PathHelper.php');
require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
require_once(PathHelper::getIncludePath('data/users_class.php'));

/** Print usage and exit. */
function rap_usage($code = 2) {
    $stream = ($code === 0) ? STDOUT : STDERR;
    fwrite($stream, "Usage: php reset_admin_password.php [options]\n\n");
    fwrite($stream, "  --user-id=N             account to reset, by id\n");
    fwrite($stream, "  --username=NAME         account to reset, by username\n");
    fwrite($stream, "  --email=ADDRESS         account to reset, by email (default: the sole permission-10 account)\n");
    fwrite($stream, "  --set-email=ADDRESS     also change the account's address, in the same save\n");
    fwrite($stream, "  --password-file=PATH    read the new password from the first line of PATH\n");
    fwrite($stream, "  --clear-second-factor   also remove passkeys, turn off the authenticator app, forget trusted devices\n");
    fwrite($stream, "  --chosen                the owner chose this password: no forced change at first login\n");
    fwrite($stream, "  --yes                   skip the confirmation prompt\n");
    fwrite($stream, "  --help                  show this message\n");
    exit($code);
}

/** Minimal --flag / --flag=value parser. */
function rap_opts(array $argv) {
    $opts = [];
    for ($i = 1; $i < count($argv); $i++) {
        $arg = $argv[$i];
        if (strpos($arg, '--') !== 0) {
            fwrite(STDERR, "ERROR: unexpected argument '{$arg}'. The password is never passed on the command line.\n");
            rap_usage();
        }
        $body = substr($arg, 2);
        if (strpos($body, '=') !== false) {
            list($key, $value) = explode('=', $body, 2);
            $opts[$key] = $value;
        } else {
            $opts[$body] = true;
        }
    }
    return $opts;
}

/** Read a line from the terminal with echo off where the terminal supports it. */
function rap_prompt_hidden($label) {
    fwrite(STDOUT, $label);
    $stty = trim((string)shell_exec('command -v stty 2>/dev/null'));
    $restore = null;
    if ($stty !== '') {
        $restore = trim((string)shell_exec('stty -g 2>/dev/null'));
        shell_exec('stty -echo 2>/dev/null');
    }
    $value = fgets(STDIN);
    if ($restore !== null && $restore !== '') {
        shell_exec('stty ' . escapeshellarg($restore) . ' 2>/dev/null');
    }
    fwrite(STDOUT, "\n");
    return ($value === false) ? '' : rtrim($value, "\r\n");
}

// ---------------------------------------------------------------------------
// Pick the account
// ---------------------------------------------------------------------------

$email = isset($opts['email']) && is_string($opts['email']) ? trim($opts['email']) : '';
$username = isset($opts['username']) && is_string($opts['username']) ? trim($opts['username']) : '';
$user_id = isset($opts['user-id']) && is_string($opts['user-id']) ? trim($opts['user-id']) : '';

if ($user_id !== '') {
    $user = ctype_digit($user_id) ? new User((int)$user_id, TRUE) : NULL;
    if (!$user || !$user->key || $user->get('usr_delete_time')) {
        fwrite(STDERR, "ERROR: no live account with id '{$user_id}'.\n");
        exit(1);
    }
} elseif ($username !== '') {
    $user = User::GetByUsername($username);
    if ($user === NULL) {
        fwrite(STDERR, "ERROR: no account found for username '{$username}'.\n");
        exit(1);
    }
} elseif ($email === '') {
    $superadmins = new MultiUser(
        ['permission_range' => [10, 10], 'deleted' => false],
        ['usr_user_id' => 'ASC']
    );
    $superadmins->load();

    $candidates = [];
    foreach ($superadmins as $candidate) {
        $candidates[] = $candidate;
    }

    if (count($candidates) === 1) {
        $user = $candidates[0];
        fwrite(STDOUT, "No account named; using the only permission-10 account: " . $user->login_label() . "\n");
    } elseif (count($candidates) === 0) {
        fwrite(STDERR, "ERROR: no permission-10 account exists. Pass --user-id, --username or --email.\n");
        exit(1);
    } else {
        fwrite(STDERR, "ERROR: this site has " . count($candidates) . " permission-10 accounts. Pass --user-id to choose one:\n");
        foreach ($candidates as $candidate) {
            fwrite(STDERR, '  ' . $candidate->key . '  ' . $candidate->login_label() . "\n");
        }
        exit(1);
    }
} else {
    $user = User::GetByEmail($email);
    if ($user === NULL) {
        fwrite(STDERR, "ERROR: no account found for '{$email}'.\n");
        exit(1);
    }
}
// Who the account is, in every message below: its email, else @username.
$email = $user->login_label();

// ---------------------------------------------------------------------------
// Validate the replacement address, if one was given
// ---------------------------------------------------------------------------

$new_email = isset($opts['set-email']) && is_string($opts['set-email']) ? trim($opts['set-email']) : '';

if ($new_email !== '') {
    if (!filter_var($new_email, FILTER_VALIDATE_EMAIL)) {
        fwrite(STDERR, "ERROR: --set-email is not a valid address: '{$new_email}'\n");
        exit(1);
    }
    // Checked before anything is written. An installer that mistypes should
    // leave the account exactly as it found it, not half-changed.
    if (strcasecmp($new_email, (string)$user->get('usr_email')) === 0) {
        $new_email = '';
    } else {
        $existing = User::GetByEmail($new_email);
        if ($existing !== NULL) {
            fwrite(STDERR, "ERROR: another account already uses '{$new_email}' (user "
                . $existing->get('usr_user_id') . "). Nothing has been changed.\n");
            exit(1);
        }
    }
}

// ---------------------------------------------------------------------------
// Collect the new password
// ---------------------------------------------------------------------------

if ($password_from_file !== null) {
    $password = $password_from_file;
} else {
    $password = rap_prompt_hidden('New password: ');
    $confirm  = rap_prompt_hidden('Confirm password: ');
    if ($password !== $confirm) {
        fwrite(STDERR, "ERROR: passwords do not match.\n");
        exit(1);
    }
}

if (trim($password) === '') {
    fwrite(STDERR, "ERROR: empty password.\n");
    exit(1);
}

// ---------------------------------------------------------------------------
// Confirm and apply
// ---------------------------------------------------------------------------

$clear_second_factor = isset($opts['clear-second-factor']);
$chosen = isset($opts['chosen']);
$totp_on = $user->has_totp_enabled();
// Those made on another domain too: they are removed with the rest.
$passkey_count = (new MultiPasskey(['user_id' => $user->key, 'any_domain' => true]))->count_all();

if (!isset($opts['yes'])) {
    fwrite(STDOUT, "\nAbout to reset the password for {$email} (user " . $user->get('usr_user_id') . ").\n");
    if ($new_email !== '') {
        fwrite(STDOUT, "The account's address will change to {$new_email} at the same time.\n");
    }
    fwrite(STDOUT, "They will be required to choose a new password at their next sign-in.\n");
    if ($clear_second_factor) {
        fwrite(STDOUT, "Their authenticator app will also be turned off, every passkey removed ({$passkey_count} now) and every trusted device forgotten.\n");
        if ($passkey_count > 0 && (new MultiUserEncryptionVault(['user_id' => $user->key]))->count_all() > 0) {
            fwrite(STDOUT, VaultUnlock::passkeysToKeep((int)$user->key)
                ? "Fewer than 3 recovery codes are left, so the passkeys that open their encrypted content are kept.\n"
                : "Their encrypted content then opens with a recovery code, not with those passkeys.\n");
        }
    } elseif ($totp_on || $passkey_count > 0) {
        fwrite(STDOUT, "Their second factor stays on — sign-in still asks for their authenticator code or passkey.\n");
        fwrite(STDOUT, "Re-run with --clear-second-factor if that is gone too.\n");
    }
    fwrite(STDOUT, 'Proceed? [y/N] ');
    $answer = strtolower(trim((string)fgets(STDIN)));
    if ($answer !== 'y' && $answer !== 'yes') {
        fwrite(STDOUT, "Aborted.\n");
        exit(0);
    }
}

try {
    $user->set('usr_password', User::GeneratePassword($password));
    $user->set('usr_force_password_change', !$chosen);
    if ($new_email !== '') {
        $user->set('usr_email', $new_email);
    }
    // All of it or none: an install told the reset failed shows no password and
    // tries again only while the account is still locked.
    DbConnector::transaction(function () use ($user) {
        $user->save();
    });
    // A query that fails under the save and is caught there leaves nothing to
    // commit, and the commit does not say so: what is stored does.
    if (!(new User($user->key, TRUE))->check_password($password)) {
        throw new Exception('the database did not keep the new password. Nothing has been changed; see the site\'s error log.');
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'ERROR: ' . $e->getMessage() . "\n");
    exit(1);
}

$by = ' for ' . $email . ' (user ' . $user->get('usr_user_id') . ') by uid '
    . (function_exists('posix_geteuid') ? posix_geteuid() : 'unknown');
error_log('reset_admin_password.php: password reset' . $by
    . ($chosen ? ' (owner-chosen, no forced change)' : '')
    . ($new_email !== '' ? ' (address changed to ' . $new_email . ')' : ''));

$removed = 0;
$kept = [];
if ($clear_second_factor) {
    try {
        // Through the service, so a passkey's vault wrapping goes with it.
        // What encrypted content still needs is settled before the first one
        // goes: removing until the vault refuses would keep whichever came last.
        VaultUnlock::registerRevocationHooks();
        $service = new PasskeyService();
        $keep = VaultUnlock::passkeysToKeep((int)$user->key);
        foreach ($service->listCredentials($user) as $passkey) {
            if (in_array((int)$passkey->key, $keep, true)) {
                $kept[] = '"' . $passkey->get('pkc_label') . '"';
                continue;
            }
            try {
                $service->adminRevoke((int)$passkey->key, $user);
                $removed++;
            } catch (PasskeyRevocationVetoException $e) {
                $kept[] = '"' . $passkey->get('pkc_label') . '"';
            }
        }
        // clear_totp() also rotates the trusted-device HMAC key, which signs
        // every outstanding "remember this device" grant out at once.
        $user->clear_totp();
        if ($kept) {
            DnsRecovery::waiveFactor($user);
        } else {
            // Nothing left to sign in past, so an earlier waiver holds nobody.
            $user->set('usr_factor_recovery_until', null);
        }
        $user->save();
        error_log('reset_admin_password.php: second factor cleared' . $by . ': '
            . $removed . ' passkey(s) removed, ' . count($kept) . ' kept');
    } catch (Throwable $e) {
        fwrite(STDERR, 'ERROR: password was reset but clearing the second factor failed: ' . $e->getMessage() . "\n");
        exit(1);
    }
}

fwrite(STDOUT, "\nPassword reset for {$email}.\n");
if ($new_email !== '') {
    fwrite(STDOUT, "Account address changed to {$new_email} — sign in with that from now on.\n");
}
if (!$chosen) {
    fwrite(STDOUT, "They will be asked to choose a new password at their next sign-in.\n");
}
if ($clear_second_factor) {
    fwrite(STDOUT, "Authenticator app off, {$removed} passkey(s) removed, all trusted devices forgotten.\n");
    if ($kept) {
        fwrite(STDOUT, 'Kept: ' . implode(', ', $kept) . ". Their encrypted content still needs this: fewer than 3 recovery codes are left.\n");
        fwrite(STDOUT, 'For ' . DnsRecovery::WAIVER_DAYS . " days the password signs in without a passkey, and has them set up an authenticator app first.\n");
    }
} elseif ($totp_on || $passkey_count > 0) {
    fwrite(STDOUT, "Second factor left on — sign-in still asks for their authenticator code or passkey.\n");
}
exit(0);
