#!/usr/bin/env bash
# _kept_manifest.sh - the signed release manifest a site container keeps in its
# config volume (config/release_manifest), sourced; or run: put SITE_ROOT.
#
# VERSION: 1.0
#
# RELEASE_MANIFEST and its signature sit at the site root, in the container's
# own layer, while the code they describe is on volumes: a container recreated
# from its image gets an older release's back. The copy in config/ puts the
# right one back (site_housekeeping.sh), and root both writes and reads it. So
# the folder is root's, made by root: one the web user owned could hold a link
# where root is about to write or read. It is never repaired in place, for what
# is in it may still be open somewhere: root makes a new one beside it and puts
# that in its place.
#
#   kept_manifest_put SITE_ROOT        keep the site root's pair, in a new folder
#   kept_manifest_own SITE_ROOT        a folder that is not root's alone becomes
#                                      one that is, with what it held copied (no
#                                      link followed). Nothing there: nothing done
#   kept_manifest_matches FILE SITE_ROOT
#                                      does the site's code match the RELEASE_MANIFEST
#                                      FILE, beside its .sig?

KEPT_MANIFEST_MAX=16384   # KiB; a release's list is about one MiB

_kept_manifest_new() {  # SITE_ROOT -> the new folder's path
    find "$1/config" -maxdepth 1 -type d -name '.release_manifest.??????' -mmin +60 -exec rm -rf {} + 2>/dev/null
    mktemp -d "$1/config/.release_manifest.XXXXXX"
}
_kept_manifest_place() {  # SITE_ROOT NEW
    chmod 755 "$2" && rm -rf "${1:?}/config/release_manifest" && mv -T "$2" "$1/config/release_manifest"
}

kept_manifest_put() {
    local root="$1" new
    new="$(_kept_manifest_new "$root")" || return 1
    if install -m 644 "$root/RELEASE_MANIFEST" "$root/RELEASE_MANIFEST.sig" "$new/" && _kept_manifest_place "$root" "$new"; then
        return 0
    fi
    rm -rf "${new:?}"
    return 1
}

kept_manifest_own() {
    local root="$1" held="$1/config/release_manifest" new name me
    [[ -e "$held" || -L "$held" ]] || return 0
    me="$(id -u)"
    if [[ ! -L "$held" && -n "$(find "$held" -maxdepth 0 -type d -uid "$me" -not -perm /022 2>/dev/null)" ]] \
            && [[ -z "$(find "$held" -mindepth 1 \( -not -type f -o -not -uid "$me" -o -perm /022 \) -print -quit 2>&1)" ]]; then
        return 0
    fi
    new="$(_kept_manifest_new "$root")" || return 1
    if [[ ! -L "$held" ]]; then
        for name in RELEASE_MANIFEST RELEASE_MANIFEST.sig; do
            # Looked at, then copied as it is then: a link is copied as a link, and dropped.
            [[ -n "$(find "$held" -maxdepth 1 -name "$name" -type f -size "-$((KEPT_MANIFEST_MAX + 1))k" 2>/dev/null)" ]] || continue
            timeout 60 cp -RP --no-preserve=all "$held/$name" "$new/$name" 2>/dev/null
            [[ -f "$new/$name" && ! -L "$new/$name" ]] && chmod 644 "$new/$name" || rm -rf "${new:?}/$name"
        done
    fi
    if _kept_manifest_place "$root" "$new"; then return 0; fi
    rm -rf "${new:?}"
    return 1
}

kept_manifest_matches() {
    [[ -f "$1" && ! -L "$1" && -f "$1.sig" && ! -L "$1.sig" ]] || return 1
    # Only files of the site's own, by a path below its root.
    grep -qE '^[0-9a-f]{64} [ *][^/]' "$1" && ! grep -qvE '^(#.*|[0-9a-f]{64} [ *][^/].*)?$' "$1" && ! grep -qE '(/|[ *])\.\.(/|$)' "$1" || return 1
    (cd "$2" && timeout 300 sha256sum -c --status "$1") 2>/dev/null
}

if [[ "${BASH_SOURCE[0]}" == "$0" ]]; then
    if [[ "${1:-}" != put || $# -ne 2 || ! -d "${2:-}/config" ]]; then
        echo "usage: _kept_manifest.sh put SITE_ROOT" >&2
        exit 2
    fi
    kept_manifest_put "$2"
fi
