#!/bin/bash
#VERSION 2.6 - The oldest release a new server installs is 0.8.832
#VERSION 2.5 - The release is checked against our public key, kept here, before anything in it runs, and
#              one older than OLDEST_RELEASE is refused
#VERSION 2.4 - A release download that is cut part way is tried again, up to five times
#VERSION 2.3 - The sending key field names the providers a key sets up, and says a blank field leaves the choice
#              for later or for SMTP
#VERSION 2.2 - Blank email and backup fields say the setup wizard offers getjoinery's
#              email service and backup storage, now that they can be bought.
#VERSION 2.1 - The bucket is any provider that needs at most a region: a provider
#              list (Backblaze preselected) and a region field join the form, and
#              the key fields name no provider. Blank email and backup fields
#              say the setup wizard asks for them.
#VERSION 2.0 - The handoff honours no SSH key: JOINERY_SSH_KEY is gone from every path.
#VERSION 1.9 - The sending key field names no provider: the installer tells
#              which provider issued the key (SMTP2GO, Mailgun and the other
#              single-key providers) and asks it.
#VERSION 1.8 - The SSH key field is gone from the form (the handoff still honours
#              JOINERY_SSH_KEY from the environment for a hand-run install), and
#              the domain field is labelled 'Your domain'. Region, plan and
#              firewall are the deployer's Create-form choices; a StackScript
#              cannot preset or hide them, and every field it declares renders.
#VERSION 1.7 - Four optional fields name two services the install sets up on
#              the deployer's behalf: a sending key (email) and a backup bucket
#              with its key pair (backups). Secrets are password-named so
#              Linode masks them; the handoff script knows them by their real
#              names, the same rename the API token already crosses through.
#VERSION 1.6 - The deployment log keeps its tail. Output went through a process
#              substitution, which nothing waits for, so the console session's
#              teardown killed tee with the closing summary still unread in the
#              pipe and every successful install looked like it stopped mid-step.
#
# THIS FILE IS NOT RUN FROM THE REPOSITORY.
#
# It is the body of the StackScript hosted at Linode - paste it into the
# StackScript editor, or, for the Marketplace listing, into the pull request
# against akamai-compute-marketplace/marketplace-apps. The copy here is the
# source of truth for what was pasted, so a change is reviewable and a
# deployment that misbehaves can be compared against what it should be.
#
# It does one thing itself: it checks that the release is one we signed, which
# nothing inside the release can do for it. Everything else it delegates to
# linode_stackscript.sh inside the release archive, which ships with every
# publish and therefore improves without anyone touching Linode. Once this is a
# Marketplace listing, editing this file means a pull request and a review
# cycle - so the only things that belong here are the field declarations, the
# check and the handoff, and the only changes that should ever be needed are a
# new field and a new signing key.
#
# The field declarations below are a Linode platform feature: they render as a
# form on the Create page and arrive as environment variables. Three
# constraints shape them. Fields work only in bash scripts. A field is masked
# in the UI - and kept out of the deployment log - only if its name contains
# "password", which is why the API token is named the way it is. And the
# platform parses every occurrence of the opening tag anywhere in the file,
# including inside a comment like this one, so prose here must never spell it
# out - a mention with no name and label attached is rejected as a malformed
# field.
#
# A field is required when it declares no default, and optional when it
# declares one. The domain is required on purpose. A site with no domain runs
# on a bare IP: no certificate is possible, every canonical URL and link points
# at an address rather than a name, and moving to a real domain later means
# reconfiguring rather than deploying. That state is worth passing through
# during setup and not worth living in, so the form does not offer it -- and
# a deployer who reads "Your domain" with an empty box next to it cannot tell
# whether leaving it blank is allowed, which is how a placeholder that never
# resolves ends up naming somebody's site.
#
# Target Images: linode/ubuntu26.04 only (declared in the StackScript settings,
# not here). At least one is required and the deploy form offers only what is
# listed, so an incompatible image cannot be selected. install.sh hard-fails on
# anything else regardless.
#
# 24.04 was listed and then removed 2026-08-11: it is a supported install target
# but it had never been deployed through this path, and both failures found
# while gating this script were properties of the image rather than the code - a
# debconf answer corrupted at image build time, and a phased package update that
# lands on some machines and not others. Offering an image nobody has deployed
# means the first person to pick it does the testing. 26.04 is what the platform
# is built against (PHP 8.5, PostgreSQL 18) and what every gate ran on. A
# deployer who needs 24.04 can still install by hand, where they are at a
# terminal and can see what happens.

# <UDF name="JOINERY_ADMIN_EMAIL" label="Admin email address" example="you@example.com" />
# <UDF name="JOINERY_ADMIN_PASSWORD" label="Admin password" example="Choose a strong password" />
# <UDF name="JOINERY_DOMAIN" label="Your domain" example="example.com" />
# <UDF name="JOINERY_LINODE_TOKEN_PASSWORD" label="Linode API token with the Domains Read/Write scope (only if your DNS is at Linode)" default="" optional="true" />
# <UDF name="JOINERY_MAIL_API_KEY_PASSWORD" label="Email sending API key from SMTP2GO, Mailgun, SendGrid, Resend, Brevo or Postmark (optional: leave blank to choose later or to use SMTP)" default="" optional="true" />
# <UDF name="JOINERY_BACKUP_BUCKET" label="Bucket for backups (optional: blank means the setup wizard asks, and offers getjoinery backup storage)" default="" optional="true" />
# <UDF name="JOINERY_BACKUP_PROVIDER" label="Where that bucket is: b2 = Backblaze B2, linode = Linode Object Storage, s3 = Amazon S3, wasabi, digitalocean = Spaces, hetzner" oneOf="b2,linode,s3,wasabi,digitalocean,hetzner" default="b2" optional="true" />
# <UDF name="JOINERY_BACKUP_REGION" label="The bucket's region, e.g. us-east-1 (not needed for Backblaze)" default="" optional="true" />
# <UDF name="JOINERY_BACKUP_KEY_ID" label="Access key ID for that bucket (Backblaze: keyID)" default="" optional="true" />
# <UDF name="JOINERY_BACKUP_KEY_PASSWORD" label="Secret key for that bucket (Backblaze: applicationKey)" default="" optional="true" />

set -euo pipefail

# The public keys our releases are signed with, one or more, separated by
# spaces: the same keys as in release_keys/release/ (a publish refuses while
# the two differ). They are kept here because this text is at Linode, where
# somebody who breaks into the download server cannot change it. When the
# signing key changes, paste this file at Linode with the new key in it before
# the first release that key signs, or new installs stop at the check below.
RELEASE_KEYS="b1y6ZnAH/rX9fChR14Q9d4qNycoVlI8ekZ+fNiiHULI="

# The oldest release a new server installs. An older one is ours too, and its
# signature is good, so whoever holds the download server could hand it out
# for what has been fixed since: until 0.8.808 the installer did not check the
# plugins it fetched from that same server, and the checks a new site makes of
# its packages are whole from 0.8.832 (the agent's OldestNewSiteRelease, for a
# new site on a host, is the same number). Raise this and paste the file at
# Linode again when something in the installer is fixed that must not come
# back, and never above the newest release that is out: every install would
# stop.
OLDEST_RELEASE="0.8.832"

# Whether the release unpacked in $1 is exactly one we signed: the signature
# on its file list is by one of our keys, every file is in the list with the
# same sha256, none is missing and none is extra. The rule is that of
# PackageSignature::verify() for a fresh archive, its one unlisted file (a
# config template that must equal its listed copy) included. On top of that,
# the release is not older than OLDEST_RELEASE. It answers with
# the reason on standard output, and runs nothing from the release. Every step
# that writes a list says so when it cannot: on a full disk two lists that were
# never written would otherwise be the same.
release_is_signed() {
    local dir="$1" work odd key signed="" release
    work="$(mktemp -d)" || return 1
    cd "$dir" || return 1
    odd="$(find . ! -type f ! -type d -print -quit)" || return 1
    if [ -n "$odd" ]; then
        echo "it holds something that is neither a file nor a folder"; return 1
    fi
    if [ ! -f RELEASE_MANIFEST ] || ! base64 -d RELEASE_MANIFEST.sig > "$work/signature" 2>/dev/null; then
        echo "it carries no signature"; return 1
    fi
    for key in $RELEASE_KEYS; do
        # openssl reads an Ed25519 public key with these twelve bytes before it.
        { printf '\x30\x2a\x30\x05\x06\x03\x2b\x65\x70\x03\x21\x00'; printf '%s' "$key" | base64 -d; } > "$work/key"
        if openssl pkeyutl -verify -pubin -keyform DER -inkey "$work/key" -rawin \
                -in RELEASE_MANIFEST -sigfile "$work/signature" > /dev/null 2>&1; then
            signed="yes"
            break
        fi
    done
    if [ -z "$signed" ]; then
        echo "its signature is not by a key of ours"; return 1
    fi
    grep -v '^#' RELEASE_MANIFEST > "$work/list" || return 1
    if ! sha256sum -c --quiet --strict "$work/list" > /dev/null 2>&1; then
        echo "a file was changed or is missing"; return 1
    fi
    sed 's/^[0-9a-f]*  //' "$work/list" | LC_ALL=C sort > "$work/listed" || return 1
    find . -type f ! -path ./RELEASE_MANIFEST ! -path ./RELEASE_MANIFEST.sig \
        ! -path ./config/default_Globalvars_site.php -printf '%P\n' | LC_ALL=C sort > "$work/present" || return 1
    if [ ! -s "$work/listed" ] || ! cmp -s "$work/listed" "$work/present"; then
        echo "it holds a file that is not in the signed list"; return 1
    fi
    if [ -e config/default_Globalvars_site.php ] && ! cmp -s config/default_Globalvars_site.php \
            maintenance_scripts/install_tools/default_Globalvars_site.php; then
        echo "its config template is not the signed one"; return 1
    fi
    release="$(cat public_html/VERSION 2>/dev/null)" || release=""
    if ! [[ "$release" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
        echo "it does not say which release it is"; return 1
    fi
    if ! printf '%s\n' "$OLDEST_RELEASE" "$release" | LC_ALL=C sort -V -C; then
        echo "it is release $release, and this script installs none older than $OLDEST_RELEASE"; return 1
    fi
    rm -rf "${work:?}"
}

# The whole deploy prints through one real pipeline into the log, never through
# a process substitution. `exec > >(tee ...)` is not waited for: the script ends,
# the console session is stopped, getty hangs up its whole cgroup, and tee is
# killed with the last writes still sitting unread in the pipe. What dies there
# is the tail - the "Joinery is installed / sign in here" block, the one thing
# the deployer most needs - so a completed install reads in the log as one that
# stopped mid-step with no error. A pipeline IS waited for, so tee always drains
# before exit. Nothing here suspends errexit: pipefail makes the pipeline carry
# the handoff status, and errexit then exits this script with it.
run_install() {
    RELEASE_URL="https://getjoinery.com/utils/latest_release"
    WORKDIR="/opt/joinery-install"

    echo "=== Joinery first-boot install: $(date -u) ==="

    export DEBIAN_FRONTEND=noninteractive
    apt-get update -qq
    apt-get install -y -qq curl ca-certificates tar openssl

    rm -rf "${WORKDIR:?}"
    mkdir -p "$WORKDIR"

    echo "Fetching the current release..."
    # A server's connections can be cut in its first minutes, so a download
    # that stops part way is started again, also one that goes silent without
    # an end (under 1 KB a second for 30 seconds).
    if ! curl -sfL --retry 5 --retry-delay 10 --retry-all-errors --speed-limit 1024 --speed-time 30 --max-time 900 -o "$WORKDIR/release.tar.gz" "$RELEASE_URL" \
        || ! tar xzf "$WORKDIR/release.tar.gz" --no-same-owner --no-same-permissions -C "$WORKDIR"; then
        echo "ERROR: could not fetch the release archive from $RELEASE_URL" >&2
        exit 1
    fi
    rm -f "$WORKDIR/release.tar.gz"

    echo "Checking that the release is one we signed..."
    if ! WHY="$(release_is_signed "$WORKDIR")"; then
        echo "ERROR: this release did not pass the signature check: ${WHY:-the check could not run}." >&2
        echo "Nothing in it was run and nothing was installed. Either the download is not our release, or this" >&2
        echo "StackScript is older than our signing key. Delete this Linode and tell us, at an address that is" >&2
        echo "not the download server's: https://github.com/getjoinery/joinery/issues" >&2
        exit 1
    fi

    HANDOFF="$WORKDIR/maintenance_scripts/install_tools/linode_stackscript.sh"
    if [ ! -f "$HANDOFF" ]; then
        echo "ERROR: the release archive does not contain linode_stackscript.sh" >&2
        exit 1
    fi

    # The UDF is named ..._PASSWORD so Linode masks it; the handoff script knows
    # it by its real name. This rename is the one translation the wrapper does.
    export JOINERY_LINODE_TOKEN="${JOINERY_LINODE_TOKEN_PASSWORD:-}"
    unset JOINERY_LINODE_TOKEN_PASSWORD
    export JOINERY_MAIL_API_KEY="${JOINERY_MAIL_API_KEY_PASSWORD:-}"
    unset JOINERY_MAIL_API_KEY_PASSWORD
    export JOINERY_BACKUP_KEY="${JOINERY_BACKUP_KEY_PASSWORD:-}"
    unset JOINERY_BACKUP_KEY_PASSWORD
    export JOINERY_BACKUP_BUCKET="${JOINERY_BACKUP_BUCKET:-}"
    export JOINERY_BACKUP_KEY_ID="${JOINERY_BACKUP_KEY_ID:-}"
    export JOINERY_BACKUP_PROVIDER="${JOINERY_BACKUP_PROVIDER:-b2}"
    export JOINERY_BACKUP_REGION="${JOINERY_BACKUP_REGION:-}"

    chmod +x "$HANDOFF"
    # Replaces this subshell, so the pipeline - and tee - outlive the handoff
    # and drain it to the end.
    exec bash "$HANDOFF"
}

run_install 2>&1 | tee -a /var/log/stackscript.log
