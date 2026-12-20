#!/usr/bin/env bash
#
# build.sh - build one package fix: Ubuntu's own source for one source package,
# plus upstream's security patches, as every binary package that source makes
# (specs/package_fixes_ahead_of_ubuntu.md WP1).
#
# Version: 1.11 - test_skip may name a single test file below a tests folder, not only a whole folder:
#                two of php's tests build a 2 GiB string, and the kernel ended each on a 2 GiB box
# Version: 1.10 - the changelog check follows a changelog, or a doc directory, that links to a sibling
#                package's, as the hand-back on a machine does: a recipe may name any binary whose
#                changelog reaches the one that holds it (php8.5's all link to php8.5-common's);
#                changelog_from is checked against debian/control before the build starts
# Version: 1.9 - the build is not started under nice: the package's own tests run in it, and glibc's
#                posix/tst-nice fails when it starts above nice 9. The runner's service yields the
#                processor by weight (CPUWeight in security_check.sh)
# Version: 1.8 - once the build account has run, root reads and writes nothing under its folder: the test
#                logs, the staged repository and the archive are in a folder of root's own, the account's
#                processes are stopped (all at once, then checked) before anything it left is read, and
#                each .deb is taken only as a plain file of the account's with one name. A link planted
#                at the stage folder sent root's Packages file wherever it pointed, the host included
#                (reviewer2 B3). The build account's number is JOINERY_BUILD_UID when build_root.sh gives one: a build root
#                shares the publishing machine's account numbers, and the next free system number
#                inside it was an account's outside it
# Version: 1.7 - Ubuntu's base source is read as plain source: a line starting '-' (an SQL comment) is
#                kept, not dropped as a removed patch line, so it counts as already in Ubuntu's build
# Version: 1.6 - Ubuntu's series may name a patch in a subfolder of debian/patches/ (openssl's
#                fips/...); only an absolute name, a .. part or a dot-name is refused
# Version: 1.5 - a detached signature may also be named .gpg2 (Postfix's own name for one)
# Version: 1.4 - made_by= (who wrote the recipe, into FIXINFO) and upstream_release= (a fix built on
#                upstream's signed point release under Ubuntu's debian/; specs/package_fixes_automatic.md
#                WP3, WP4)
# Version: 1.3 - test_skip: a recipe may leave out test folders of a part no node uses (php's
#                MySQL tests each wait out a 60-second timeout: about 50 minutes a build)
# Version: 1.2 - each patch's fingerprint (owner Q6, reviewer2 H1): a few of its added code lines found
#                nowhere in Ubuntu's base source, written into FIXINFO; a machine hands a fix back only
#                when Ubuntu's newer source carries every one
# Version: 1.1 - reviewer2's build review: the package builds and its tests run as an unprivileged
#                user under fakeroot, as on Ubuntu's builders (G3: PostgreSQL's initdb refuses root,
#                and upstream test code never runs as root on the publishing box); build
#                dependencies are still installed as root. Best-effort I/O priority, not idle (G11).
# Version: 1.0
#
# Runs inside Ubuntu 26.04, as root: the build dependencies come from Ubuntu's
# archive, so the packages are built against what every node has. On dev the
# publish pipeline runs it in the build root (build_root.sh build); by hand, on
# any 26.04 machine with deb-src lines:
#
#     sudo bash build.sh RECIPE_DIR OUT_DIR
#
# RECIPE_DIR is fixes/<source>/, holding:
#
#   RECIPE      one key=value per line:
#                 state=active|none       none: nothing is built or shipped
#                 ubuntu_source=<source> <version>
#                                         the Ubuntu build the patches go on
#                 dsc_sha256=<hex>        that build's .dsc, as apt fetched it
#                 revision=<N>            the +joinery<N> in the version
#                 cves=<CVE ...>          what the patches fix, space-separated
#                 changelog_from=<binary> a binary whose .deb carries the
#                                         changelog, or links to the sibling's
#                                         that does (machines read it to see
#                                         whether a newer Ubuntu build has the
#                                         same fixes)
#                 date=<YYYY-MM-DD>       the day the recipe was written; it
#                                         dates the changelog entry, so two
#                                         builds of one recipe carry one date
#                 test=default|<command>  default: the package's own suite, as
#                                         dpkg-buildpackage runs it; a command
#                                         instead runs in the built source tree
#                                         and must exit 0
#                 test_skip=<path ...>    optional: test folders of the source
#                                         (paths ending in /tests), or single
#                                         test files below one, removed before
#                                         the build, so the package's own suite
#                                         leaves them out: tests of a part no
#                                         node uses that hang without a server
#                                         (php's MySQL tests), and a test that
#                                         needs more memory than the box has
#                                         (two of php's build a 2 GiB string)
#                 made_by=automatic|person
#                                         optional, person when left out: who
#                                         wrote the recipe; FIXINFO carries it
#                                         when the recipe says it
#                 upstream_release=<version> <tarball URL> <signature URL>
#                                         optional: build on upstream's point
#                                         release <version> instead of Ubuntu's
#                                         upstream source (below)
#   patches/    NNNN-CVE-YYYY-N.patch, one per fix, each applying with -p1.
#               Each carries, above the diff, a line
#                 Origin: <upstream fix commit URL>
#               and may carry
#                 Joinery-Test: <command>
#               run in the built source tree after the build; it must exit 0, and
#                 Joinery-Fingerprint: <one added line of the patch>
#               (repeatable) naming the patch's fingerprint by hand, where the
#               automatic pick (below) is poor.
#
# A patch's fingerprint is up to three pieces of its code, from files that are
# not tests or docs, with runs of white space made one space, that appear
# nowhere in Ubuntu's base source: its longest added lines, or only where none
# is distinctive (a short fix of common lines), three lines in a row of the
# patched code holding an added one. A machine hands the fix back to
# a newer Ubuntu build only when that build's source carries every fingerprint
# line of every patch: a changelog that names a CVE is Ubuntu's claim, its
# source is what it ships.
#
# upstream_release: the fix is upstream's own release, where no single commit
# applies. After Ubuntu's source is fetched and checked as always, build.sh
# fetches upstream's tarball and its detached signature (https only; the
# tarball's file name carries <version> and ends .tar.gz, .tar.xz or .tar.bz2;
# the signature's ends .asc, .sig or Postfix's .gpg2) and checks the signature with gpgv against
# the project's key, upstream_keys/<source>.asc beside this script, committed
# by a person once per project: with no key there, the build stops. Upstream's
# files then take the place of Ubuntu's upstream files, Ubuntu's debian/ is
# kept, and the tarball, as fetched, is the orig tarball. Each patch of
# Ubuntu's debian/patches/series, in order: one that applies in reverse is
# already upstream and leaves the series; one that applies is kept; one that
# does neither stops the build, named. The recipe's own patches/ then apply
# on top as always, and may be none.
#
# The version is then <epoch:><version>-<Ubuntu's debian revision>+joinery<N>
# (openssl 3.5.5-1ubuntu3.7 on upstream 3.5.6: 3.5.6-1ubuntu3.7+joinery1).
# The changelog's upstream part is the orig tarball's, as dpkg-source needs;
# <version> must sort above Ubuntu's upstream part, so the whole sorts above
# Ubuntu's base, and the +joinery<N> tail is the one every fix carries.
# Ubuntu's next security build of the same upstream (3.5.5-1ubuntu3.8) sorts
# below it. Its FIXINFO carries upstream_release=<version> <tarball SHA-256>,
# and a fingerprint only for a patch of the recipe's own.
#
# Leaves in OUT_DIR, and nothing else:
#   joinery-fix-<source>-<version>-<arch>.tar.xz
#       joinery-fix-<source>-<version>-<arch>/
#           *.deb      every binary package of the source, the version tagged
#                      <ubuntu version>+joinery<N> (debug symbol packages left out)
#           Packages   the flat repository index
#           Release    Origin and Label Joinery-Fixes, Suite resolute-joinery,
#                      and the SHA256 of Packages
#           FIXINFO    source, version, ubuntu_base, cves, changelog_from, binaries,
#                      and per patch, one line per fingerprint line:
#                        fingerprint=<patch file name> <the line or lines, base64>
#   joinery-fix-<source>-<version>-<arch>.tar.xz.sha256
#
# <version> drops any epoch, as .deb file names do.
#
# Refuses (exit 1, OUT_DIR left as it was) when the recipe is not whole, the
# fetched .dsc is not the recipe's, the source is not 3.0 (quilt), an
# upstream_release's signature does not verify or its key is not committed, an
# Ubuntu patch neither applies to it nor is in it, a patch does
# not apply cleanly or names no Origin, a patch has no fingerprint, the build or a test fails, a binary does
# not carry the new version, the new version does not sort above Ubuntu's, or
# changelog_from's .deb, or the sibling its changelog links to, lacks the new entry.
#
# For the safe-tier gate only: FIX_BUILD_TEST=1 with FIX_BUILD_SOURCE_DIR set to
# a directory holding the .dsc and its files builds as any user on any release,
# from that directory instead of apt, and installs no build dependencies;
# FIX_BUILD_UPSTREAM_DIR holds an upstream_release's tarball and signature,
# named as their URLs end, in place of the download.
#
# Sourced (". build.sh"), it defines its functions and runs nothing, for the gate.

set -euo pipefail

die() { echo "package fix build: $*" >&2; exit 1; }
say() { echo "package fix build: $*"; }

# Ubuntu's debian/patches/series on upstream's release, in TREE (upstream's
# files and Ubuntu's debian/, no patch applied): a patch that applies in
# reverse is upstream's already and leaves the series; one that applies is
# applied, so the next one sees it, and kept; one that does neither stops the
# build, named. Fuzz 0 both ways, as dpkg-source applies them. Comments and
# blank lines stay. Walk a copy: the kept patches are left applied in TREE.
series_walk() {  # TREE UPSTREAM_VERSION
    local tree="$1" uver="$2" series="$1/debian/patches/series" line name opts strip
    [[ -f "$series" ]] || return 0
    : > "$series.walked"
    while IFS= read -r line || [[ -n "$line" ]]; do
        read -r name opts <<< "${line%%#*}" || true
        if [[ -z "${name:-}" ]]; then
            printf '%s\n' "$line" >> "$series.walked"
            continue
        fi
        case "${opts:-}" in
            "")        strip=1 ;;
            -p[0-9])   strip="${opts#-p}" ;;
            *)         die "Ubuntu's series gives ${name} the option '${opts}', which build.sh does not read" ;;
        esac
        # A subfolder is quilt's own (openssl keeps fips/*.patch); nothing may leave debian/patches/.
        [[ "$name" != /* && "/$name/" != */../* && "/$name/" != */.* && -f "$tree/debian/patches/$name" ]] \
            || die "Ubuntu's series names ${name}, which is not a file in debian/patches/"
        if (cd "$tree" && patch -p"$strip" -R -f -F 0 --dry-run -s < "debian/patches/$name") > /dev/null 2>&1; then
            say "left out Ubuntu's ${name}: upstream's ${uver} has it already"
        elif (cd "$tree" && patch -p"$strip" -N -f -F 0 --dry-run -s < "debian/patches/$name") > /dev/null 2>&1; then
            (cd "$tree" && patch -p"$strip" -N -f -F 0 -E -s --no-backup-if-mismatch < "debian/patches/$name") > /dev/null 2>&1 \
                || die "Ubuntu's ${name} would not apply to upstream's ${uver}"
            printf '%s\n' "$line" >> "$series.walked"
        else
            die "Ubuntu's ${name} neither applies to upstream's ${uver} nor is in it already; a person reworks it for ${uver}"
        fi
    done < "$series"
    mv "$series.walked" "$series"
}

[[ "${BASH_SOURCE[0]}" == "$0" ]] || return 0

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

RECIPE_DIR="${1:-}"
OUT="${2:-}"

[[ -n "$RECIPE_DIR" && -n "$OUT" ]] || die "usage: build.sh RECIPE_DIR OUT_DIR"
[[ -f "$RECIPE_DIR/RECIPE" ]] || die "no RECIPE in ${RECIPE_DIR}"
RECIPE_DIR="$(cd "$RECIPE_DIR" && pwd)"
TEST_MODE="${FIX_BUILD_TEST:-0}"
if [[ "$TEST_MODE" != "1" ]]; then
    [[ "$(id -u)" -eq 0 ]] || die "run as root (it installs the build dependencies from Ubuntu's archive)"
    . /etc/os-release
    [[ "${VERSION_CODENAME:-}" == "resolute" ]] || die "builds on Ubuntu 26.04 only, the nodes' release (this is ${PRETTY_NAME:-unknown})"
fi

# --- The recipe ---------------------------------------------------------------
recipe_value() {  # KEY
    sed -n "s/^$1=//p" "$RECIPE_DIR/RECIPE" | tail -n 1
}
recipe_has() {  # KEY
    grep -q "^$1=" "$RECIPE_DIR/RECIPE"
}
STATE="$(recipe_value state)"
[[ "$STATE" == "active" ]] || die "the recipe's state is '${STATE:-missing}', not active; nothing to build"
read -r SOURCE BASE_VERSION EXTRA <<< "$(recipe_value ubuntu_source)" || true
DSC_SHA="$(recipe_value dsc_sha256)"
REVISION="$(recipe_value revision)"
CVES="$(recipe_value cves)"
CHANGELOG_FROM="$(recipe_value changelog_from)"
RECIPE_DATE="$(recipe_value date)"
TEST_CMD="$(recipe_value test)"
TEST_SKIP="$(recipe_value test_skip)"
[[ -n "${SOURCE:-}" && -n "${BASE_VERSION:-}" && -z "${EXTRA:-}" ]] || die "ubuntu_source must be '<source> <version>'"
[[ "$SOURCE" =~ ^[a-z0-9][a-z0-9.+-]+$ ]] || die "'${SOURCE}' is not a source package name"
[[ "$(basename "$RECIPE_DIR")" == "$SOURCE" ]] || die "the recipe for ${SOURCE} sits in $(basename "$RECIPE_DIR")/, not ${SOURCE}/"
[[ "$BASE_VERSION" =~ ^([0-9]+:)?[0-9][A-Za-z0-9.+~-]*$ ]] || die "'${BASE_VERSION}' is not a package version"
[[ "$DSC_SHA" =~ ^[0-9a-f]{64}$ ]] || die "dsc_sha256 must be the .dsc's SHA-256"
[[ "$REVISION" =~ ^[1-9][0-9]*$ ]] || die "revision must be a whole number from 1"
[[ -n "$CVES" ]] || die "the recipe names no CVE"
for cve in $CVES; do
    [[ "$cve" =~ ^CVE-[0-9]{4}-[0-9]{4,}$ ]] || die "'${cve}' is not a CVE id"
done
[[ "$CHANGELOG_FROM" =~ ^[a-z0-9][a-z0-9.+-]+$ ]] || die "changelog_from must name a binary package"
[[ "$RECIPE_DATE" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}$ ]] && date -u -d "$RECIPE_DATE" > /dev/null 2>&1 \
    || die "date must be YYYY-MM-DD"
[[ -n "$TEST_CMD" ]] || TEST_CMD=default
for d in $TEST_SKIP; do
    [[ "$d" =~ ^[A-Za-z0-9_][A-Za-z0-9_./+-]*/tests(/[A-Za-z0-9_][A-Za-z0-9_./+-]*)?$ && "$d" != *..* && "$d" != */ && "$d" != *//* ]] \
        || die "test_skip: '${d}' is not a source path ending in /tests, nor a file below one"
done

MADE_BY=""
if recipe_has made_by; then
    MADE_BY="$(recipe_value made_by)"
    [[ "$MADE_BY" == "automatic" || "$MADE_BY" == "person" ]] || die "made_by must be automatic or person, not '${MADE_BY}'"
fi
UVER=""
if recipe_has upstream_release; then
    read -r UVER UTAR_URL USIG_URL UEXTRA <<< "$(recipe_value upstream_release)" || true
    [[ -n "${UVER:-}" && -n "${UTAR_URL:-}" && -n "${USIG_URL:-}" && -z "${UEXTRA:-}" ]] \
        || die "upstream_release must be '<version> <tarball URL> <signature URL>'"
    [[ "$UVER" =~ ^[0-9][A-Za-z0-9.+~]*$ ]] || die "upstream_release: '${UVER}' is not an upstream version (no epoch, no '-')"
    for u in "$UTAR_URL" "$USIG_URL"; do
        [[ "$u" =~ ^https://[A-Za-z0-9.-]+(:[0-9]+)?/[A-Za-z0-9._~%/+=-]+$ ]] || die "upstream_release: '${u}' is not an https URL to a file"
    done
    UTAR="$(basename "$UTAR_URL")"
    USIG="$(basename "$USIG_URL")"
    [[ "$UTAR" =~ \.tar\.(gz|xz|bz2)$ ]] || die "upstream_release: ${UTAR} is not a .tar.gz, .tar.xz or .tar.bz2"
    UTAR_EXT="${BASH_REMATCH[1]}"
    [[ "$UTAR" == *"$UVER"* ]] || die "upstream_release: ${UTAR} does not carry the version ${UVER} in its name"
    [[ "$USIG" =~ \.(asc|sig|gpg2)$ ]] || die "upstream_release: ${USIG} is not a detached signature (.asc, .sig, or Postfix's .gpg2)"
    [[ "$USIG" != "$UTAR" ]] || die "upstream_release: the tarball and its signature are one file"
    BASE_NOEPOCH="${BASE_VERSION#*:}"
    [[ "$BASE_NOEPOCH" == *-* ]] || die "upstream_release: ${SOURCE} ${BASE_VERSION} is a native package, with no upstream part to replace"
    BASE_UPSTREAM="${BASE_NOEPOCH%-*}"
    dpkg --compare-versions "$UVER" gt "$BASE_UPSTREAM" || die "upstream_release: ${UVER} does not sort above Ubuntu's upstream ${BASE_UPSTREAM}"
    UKEY="$HERE/upstream_keys/${SOURCE}.asc"
    [[ -f "$UKEY" ]] || die "upstream_release: no signing key for ${SOURCE}; a person checks upstream's release key and commits it as maintenance_scripts/install_tools/fixes/upstream_keys/${SOURCE}.asc"
    grep -q '^-----BEGIN PGP PUBLIC KEY BLOCK-----' "$UKEY" || die "upstream_release: upstream_keys/${SOURCE}.asc is not an armored public key"
    EPOCH=""
    [[ "$BASE_VERSION" == *:* ]] && EPOCH="${BASE_VERSION%%:*}:"
    VERSION="${EPOCH}${UVER}-${BASE_NOEPOCH##*-}+joinery${REVISION}"
else
    VERSION="${BASE_VERSION}+joinery${REVISION}"
fi
dpkg --compare-versions "$VERSION" gt "$BASE_VERSION" || die "${VERSION} does not sort above ${BASE_VERSION}"
FILE_VERSION="${VERSION#*:}"
ARCH="$(dpkg --print-architecture)"
NAME="joinery-fix-${SOURCE}-${FILE_VERSION}-${ARCH}"

PATCHES=()
if [[ -d "$RECIPE_DIR/patches" ]]; then
    while IFS= read -r p; do PATCHES+=("$p"); done < <(find "$RECIPE_DIR/patches" -maxdepth 1 -type f -name '*.patch' | sort)
fi
[[ ${#PATCHES[@]} -gt 0 || -n "$UVER" ]] || die "the recipe has no patches/*.patch"
for p in "${PATCHES[@]}"; do
    [[ "$(basename "$p")" =~ ^[0-9]{4}-[A-Za-z0-9._+-]+\.patch$ ]] || die "$(basename "$p") is not named NNNN-<name>.patch"
    # The header is everything above the first diff line.
    header="$(awk '/^(--- |diff |Index: )/ {exit} {print}' "$p")"
    grep -qE '^Origin: +[^ ]+' <<< "$header" || die "$(basename "$p") names no 'Origin:' upstream commit above its diff"
done

mkdir -p "$OUT"
OUT="$(cd "$OUT" && pwd)"
# On disk, not /tmp: 26.04 mounts /tmp in memory, and a PHP or PostgreSQL build
# wants several GB.
WORK="$(mktemp -d "${FIX_BUILD_WORK_BASE:-/var/tmp}/package-fix-build.XXXXXX")"
trap 'rm -rf "$WORK"' EXIT
export DEBIAN_FRONTEND=noninteractive LC_ALL=C.UTF-8

# --- 1. Ubuntu's source, as the recipe pins it --------------------------------
mkdir "$WORK/fetch"
# apt fetches as _apt: a folder only root can enter makes it fall back to root, with a warning.
chmod 755 "$WORK" "$WORK/fetch"
if [[ "$TEST_MODE" == "1" ]]; then
    [[ -d "${FIX_BUILD_SOURCE_DIR:-}" ]] || die "FIX_BUILD_TEST needs FIX_BUILD_SOURCE_DIR"
    cp -a "$FIX_BUILD_SOURCE_DIR"/. "$WORK/fetch/"
else
    # apt checks every file it fetches against the Sources index, whose Release
    # is signed with Ubuntu's archive key; the recipe's hash then pins the .dsc.
    say "fetching ${SOURCE} ${BASE_VERSION} from Ubuntu's archive"
    apt-get update -qq
    (cd "$WORK/fetch" && apt-get source -qq --download-only "${SOURCE}=${BASE_VERSION}") \
        || die "apt could not fetch ${SOURCE} ${BASE_VERSION} (is there a deb-src line for resolute?)"
    if [[ -n "$UVER" ]] && ! { command -v curl && command -v gpg && command -v gpgv; } > /dev/null; then
        apt-get install -y -qq --no-install-recommends curl gpg gpgv > "$WORK/tools.log" 2>&1 \
            || { tail -n 20 "$WORK/tools.log" >&2; die "could not install curl, gpg and gpgv for upstream_release"; }
    fi
fi
DSC="$WORK/fetch/${SOURCE}_${BASE_VERSION#*:}.dsc"
[[ -f "$DSC" ]] || die "no ${SOURCE}_${BASE_VERSION#*:}.dsc was fetched"
got="$(sha256sum "$DSC" | awk '{print $1}')"
[[ "$got" == "$DSC_SHA" ]] || die "the fetched .dsc is ${got}, not the recipe's ${DSC_SHA}"
grep -qx 'Format: 3.0 (quilt)' "$DSC" || die "${SOURCE} ${BASE_VERSION} is not a 3.0 (quilt) source; its patches cannot be added the same way"
# dpkg-source checks each file against the checksums the .dsc lists.
(cd "$WORK" && dpkg-source -q -x "$DSC" src > "$WORK/extract.log" 2>&1) \
    || { cat "$WORK/extract.log" >&2; die "the source would not unpack"; }
SRC="$WORK/src"
[[ "$(dpkg-parsechangelog -l "$SRC/debian/changelog" -S Version)" == "$BASE_VERSION" ]] \
    || die "the unpacked source's changelog is not at ${BASE_VERSION}"
# changelog_from must be a binary this source makes on this architecture: asked
# here, before hours of building, and again of the built packages at the end.
# A stanza's fields come in any order and their names in any case, so the
# answer is given at the stanza's end.
cl_arch="$(awk -v want="$CHANGELOG_FROM" '
    function done_stanza() { if (pkg == want && !hit) { print arch; hit = 1 } pkg = ""; arch = "" }
    /^[ \t]*$/ { done_stanza(); next }
    tolower($1) == "package:" { pkg = $2 }
    tolower($1) == "architecture:" { arch = $0; sub(/^[^:]*:[ \t]*/, "", arch) }
    END { done_stanza() }' "$SRC/debian/control" 2>/dev/null || true)"
[[ -n "$cl_arch" ]] || die "${SOURCE}'s debian/control names no ${CHANGELOG_FROM} package (changelog_from)"
cl_made=0
for cl_word in $cl_arch; do
    if [[ "$cl_word" == "all" || "$cl_word" == "any" ]] || dpkg-architecture -i "$cl_word" 2>/dev/null; then cl_made=1; fi
done
[[ "$cl_made" -eq 1 ]] || die "${CHANGELOG_FROM} is not built on $(dpkg --print-architecture) (its Architecture: ${cl_arch}) (changelog_from)"

# --- 2. Each patch's fingerprint ----------------------------------------------
# The same normal form and units as install_package_fixes.sh reads Ubuntu's
# newer source with (the gate checks the two definitions match): a removed
# patch line is dropped, a kept or added one loses its leading '+' or ' ', and
# white space becomes one space; a unit is one line, or three in a row joined
# by \036. Three in a row tell a short fix apart whose every line is common.
normal_form() { sed -E '/^-/d; s/^[+ ]//; s/[[:space:]]+/ /g; s/^ //; s/ $//'; }
units() { awk '{ print; if (NR > 2) print a "\036" b "\036" $0; a = b; b = $0 }'; }
# Every unit of Ubuntu's base source, as unpacked (its own patches applied).
# An upstream_release's own patches are told apart from it too: a machine
# hands a fix back to Ubuntu's newer source, not to upstream's.
declare -A FINGERPRINT=()
if [[ ${#PATCHES[@]} -gt 0 ]]; then
    # Plain source, no patch: each line is a kept one (a leading space), so
    # one starting '-' (an SQL comment) is not dropped as a removed line.
    find "$SRC" -type f -size -8M -not -path '*/.pc/*' -print0 | xargs -0 -r grep -hIs '' \
        | sed 's/^/ /' | normal_form | units > "$WORK/base.units"
fi
for p in "${PATCHES[@]}"; do
    pb="$(basename "$p")"
    # The patch's candidates, outside tests and docs: each added line of 20
    # characters or more, and each run of three lines of the patched code
    # holding an added one; code before comments, the longest first.
    awk '
        function norm(x) { sub(/^[+ ]/, "", x); gsub(/[[:space:]]+/, " ", x); sub(/^ /, "", x); sub(/ $/, "", x); return x }
        # A comment ranks after code: a backport may word it differently.
        # Ranks: 1 a code line, 2 three code lines, 3 a comment, 4 three lines with a comment.
        function cmt(x) { return x ~ /^(\/\/|\/\*|\*|#)/ }
        function flush() { for (i = 1; i <= n; i++) { if (add[i] && length(line[i]) >= 20) print (cmt(line[i]) ? 3 : 1) "\t" length(line[i]) "\t" line[i] }
                           for (i = 3; i <= n; i++) if (add[i] || add[i-1] || add[i-2]) { w = line[i-2] "\036" line[i-1] "\036" line[i]
                               print ((cmt(line[i-2]) || cmt(line[i-1]) || cmt(line[i])) ? 4 : 2) "\t" length(w) "\t" w }
                           n = 0 }
        /^\+\+\+ / { flush(); f = $2; sub(/^[ab]\//, "", f); skip = (f ~ /(^|\/)(tests?|testsuite|t)\/|\.phpt$|(^|\/)(NEWS|ChangeLog|CHANGES|README)[^\/]*$|\.(md|txt|rst|po|pot)$|^debian\//); next }
        /^(--- |diff |index |@@)/ { flush(); next }
        skip { next }
        /^-/ { next }
        /^[+ ]/ || /^$/ { n++; line[n] = norm($0); add[n] = ($0 ~ /^\+/); next }
        { flush() }
        END { flush() }
    ' "$p" | LC_ALL=C sort -t "$(printf '\t')" -k1,1n -k2,2nr -k3 | cut -f3- | awk '!seen[$0]++' > "$WORK/candidates"
    manual="$(awk '/^(--- |diff |Index: )/ {exit} /^Joinery-Fingerprint: / {sub(/^Joinery-Fingerprint: +/, ""); print}' "$p" | normal_form)"
    if [[ -n "$manual" ]]; then
        picked="$manual"
        while IFS= read -r line; do
            # A line named by hand must be one the patch adds, and one Ubuntu's base does not have.
            grep -qxF -- "$line" <(grep '^+' "$p" | grep -v '^+++ ' | normal_form) \
                || die "${pb}: its Joinery-Fingerprint '${line}' is not a line the patch adds"
            ! grep -qxF -- "$line" "$WORK/base.units" || die "${pb}: its Joinery-Fingerprint '${line}' is already in Ubuntu's ${BASE_VERSION}"
        done <<< "$manual"
    else
        # The patch's few candidates are the patterns, Ubuntu's base the text:
        # those found there are not distinctive. (Not comm: 26.04's uutils comm
        # ignores LC_ALL=C and calls C-sorted input unsorted.)
        { [[ -s "$WORK/candidates" ]] && grep -xFf "$WORK/candidates" "$WORK/base.units" || true; } > "$WORK/common"
        # Lines alone where there are any: a run of three holds context lines a
        # backport may differ in.
        picked="$({ grep -vxFf "$WORK/common" "$WORK/candidates" || true; } | head -n 3 \
            | awk 'NR == 1 { runs = index($0, "\036") > 0 } runs || index($0, "\036") == 0')"
    fi
    [[ -n "$picked" ]] || die "${pb} adds no code found nowhere in Ubuntu's ${BASE_VERSION}, alone or three lines in a row; name a line with a Joinery-Fingerprint: line above its diff"
    FINGERPRINT[$pb]="$picked"
done
rm -f "$WORK/base.units" "$WORK/candidates" "$WORK/common"

# --- 2b. Upstream's release, when the recipe builds on one ---------------------
if [[ -n "$UVER" ]]; then
    UP="$WORK/upstream"
    mkdir -p "$UP/dl" "$UP/x" "$UP/gnupg"
    chmod 700 "$UP/gnupg"
    if [[ "$TEST_MODE" == "1" ]]; then
        [[ -d "${FIX_BUILD_UPSTREAM_DIR:-}" ]] || die "FIX_BUILD_TEST with upstream_release needs FIX_BUILD_UPSTREAM_DIR"
        cp "$FIX_BUILD_UPSTREAM_DIR/$UTAR" "$FIX_BUILD_UPSTREAM_DIR/$USIG" "$UP/dl/" 2> /dev/null \
            || die "FIX_BUILD_UPSTREAM_DIR holds no ${UTAR} and ${USIG}"
    else
        say "fetching upstream's ${SOURCE} ${UVER}"
        for u in "$UTAR_URL" "$USIG_URL"; do
            curl -fsSL --proto '=https' --proto-redir '=https' --max-time 1800 -o "$UP/dl/$(basename "$u")" "$u" \
                || die "could not fetch ${u}"
        done
    fi
    GNUPGHOME="$UP/gnupg" gpg --batch --quiet --dearmor < "$UKEY" > "$UP/keyring.gpg" 2> "$UP/gpg.log" \
        || { cat "$UP/gpg.log" >&2; die "upstream_keys/${SOURCE}.asc would not read as a key"; }
    GNUPGHOME="$UP/gnupg" gpgv --keyring "$UP/keyring.gpg" "$UP/dl/$USIG" "$UP/dl/$UTAR" > "$UP/gpgv.log" 2>&1 \
        || { cat "$UP/gpgv.log" >&2; die "${UTAR}'s signature does not verify against upstream_keys/${SOURCE}.asc"; }
    say "${UTAR}'s signature verifies against upstream_keys/${SOURCE}.asc"
    # A second orig tarball of Ubuntu's (orig-<part>) has no counterpart upstream.
    ! grep -qE ' [^ ]+\.orig-[^ ]+\.tar\.[a-z0-9]+$' "$DSC" || die "upstream_release: ${SOURCE} ${BASE_VERSION} has more than one orig tarball; build.sh replaces only one"
    tar -C "$UP/x" --no-same-owner --no-same-permissions -xf "$UP/dl/$UTAR" || die "${UTAR} would not unpack"
    tops=("$UP/x"/* "$UP/x"/.[!.]*)
    top=""
    for t in "${tops[@]}"; do [[ -e "$t" ]] && { [[ -z "$top" ]] || die "${UTAR} holds more than one top folder"; top="$t"; }; done
    [[ -n "$top" && -d "$top" && ! -L "$top" ]] || die "${UTAR} holds no single top folder"
    # Upstream's files, Ubuntu's debian/: a debian/ of upstream's own is not used.
    rm -rf "${top:?}/debian"
    cp -a "$SRC/debian" "$top/debian"
    rm -rf "${SRC:?}"
    mv "$top" "$SRC"
    cp "$UP/dl/$UTAR" "$WORK/${SOURCE}_${UVER}.orig.tar.${UTAR_EXT}"
    UTAR_SHA="$(sha256sum "$UP/dl/$UTAR" | awk '{print $1}')"
    # The walk on a copy; its series on the tree, where dpkg-source applies it.
    cp -a "$SRC" "$UP/walk"
    ( series_walk "$UP/walk" "$UVER" ) > "$UP/walk.log" 2>&1 \
        || { cat "$UP/walk.log" >&2; die "Ubuntu's patches would not go on upstream's ${UVER}"; }
    cat "$UP/walk.log"
    if [[ -f "$SRC/debian/patches/series" ]]; then
        cp "$UP/walk/debian/patches/series" "$SRC/debian/patches/series"
    fi
    DROPPED="$(sed -n "s/^package fix build: left out Ubuntu's \([^:]*\): .*/\1/p" "$UP/walk.log")"
    rm -rf "${UP:?}/walk" "$UP/x"
    (cd "$SRC" && dpkg-source --before-build . > "$WORK/patch.log" 2>&1) \
        || { tail -n 20 "$WORK/patch.log" >&2; die "dpkg-source would not apply Ubuntu's patches on upstream's ${UVER}"; }
fi

# --- 3. The patches -----------------------------------------------------------
ON_UPSTREAM=""
[[ -z "$UVER" ]] || ON_UPSTREAM=" on upstream's ${UVER}"
mkdir -p "$SRC/debian/patches"
touch "$SRC/debian/patches/series"
[[ -z "$(tail -c 1 "$SRC/debian/patches/series")" ]] || echo >> "$SRC/debian/patches/series"
# One at a time, each with fuzz 0, as dpkg-source applies them. dpkg-source
# alone is not enough: when the next patch in the series does not apply, it
# takes the tree to be patched already and says nothing.
for p in "${PATCHES[@]}"; do
    pname="joinery-$(basename "$p")"
    [[ ! -e "$SRC/debian/patches/$pname" ]] || die "debian/patches/${pname} already exists in Ubuntu's source"
    cp "$p" "$SRC/debian/patches/$pname"
    (cd "$SRC" && patch -p1 -F 0 -N --dry-run -s < "debian/patches/$pname" > "$WORK/patch.log" 2>&1) \
        || { tail -n 20 "$WORK/patch.log" >&2; die "$(basename "$p") does not apply cleanly to ${SOURCE} ${BASE_VERSION}${ON_UPSTREAM}"; }
    echo "$pname" >> "$SRC/debian/patches/series"
    (cd "$SRC" && dpkg-source --before-build . > "$WORK/patch.log" 2>&1) \
        || { tail -n 20 "$WORK/patch.log" >&2; die "dpkg-source would not apply $(basename "$p")"; }
    grep -qx "$pname" "$SRC/.pc/applied-patches" 2>/dev/null || die "$(basename "$p") was not applied"
done
# dpkg-source unapplies after the build what it applied before it; the patched
# tree is what the tests below read, so the patches stay applied.
rm -f "$SRC/.pc/.dpkg-source-unapply"
# The recipe's test_skip folders and single test files go, after the patches so
# none is left half patched; the package's own suite then has nothing of theirs
# to run.
for d in $TEST_SKIP; do
    if [[ "$d" == */tests ]]; then
        [[ -d "$SRC/$d" ]] || die "test_skip: ${SOURCE} ${BASE_VERSION} has no ${d}/"
        rm -rf "${SRC:?}/$d"
        say "left out the tests in ${d}/ (test_skip)"
    else
        [[ -f "$SRC/$d" && ! -L "$SRC/$d" ]] || die "test_skip: ${SOURCE} ${BASE_VERSION} has no test file ${d}"
        rm -f "${SRC:?}/$d"
        say "left out the test ${d} (test_skip)"
    fi
done

# --- 4. The changelog entry ---------------------------------------------------
{
    echo "${SOURCE} (${VERSION}) resolute-joinery; urgency=high"
    echo
    echo "  * SECURITY UPDATE built by Joinery ahead of Ubuntu, on Ubuntu's ${BASE_VERSION}"
    if [[ -n "$UVER" ]]; then
        echo "    - upstream's release ${UVER}, its signature checked: ${UTAR_URL}"
        for d in $DROPPED; do echo "    - debian/patches/${d}: left out, in upstream's ${UVER}"; done
    fi
    for p in "${PATCHES[@]}"; do
        origin="$(awk '/^(--- |diff |Index: )/ {exit} /^Origin: / {print $2; exit}' "$p")"
        echo "    - debian/patches/joinery-$(basename "$p"): ${origin}"
    done
    for cve in $CVES; do echo "    - ${cve}"; done
    echo
    echo " -- Joinery package fixes <noreply@getjoinery.com>  $(date -u -R -d "${RECIPE_DATE} 00:00:00")"
    echo
    cat "$SRC/debian/changelog"
} > "$WORK/changelog.new"
mv "$WORK/changelog.new" "$SRC/debian/changelog"
[[ "$(dpkg-parsechangelog -l "$SRC/debian/changelog" -S Version)" == "$VERSION" ]] || die "the changelog entry did not parse"

# --- 5. Build -----------------------------------------------------------------
if [[ "$TEST_MODE" != "1" ]]; then
    say "installing ${SOURCE}'s build dependencies"
    apt-get build-dep -y -qq "$SRC" > "$WORK/build-dep.log" 2>&1 \
        || { tail -n 20 "$WORK/build-dep.log" >&2; die "the build dependencies would not install"; }
fi
# The build and every test run as an unprivileged user, never root: a test
# suite run as root passes or skips differently (PostgreSQL's initdb refuses
# root), and upstream's test code has no business running as root here.
# fakeroot gives the packages root-owned files, as on Ubuntu's builders.
BUILDER="${FIX_BUILD_USER:-joinery-pkgbuild}"
as_builder() {  # COMMAND... (run in $SRC)
    if [[ "$TEST_MODE" == "1" ]]; then
        (cd "$SRC" && "$@")
    else
        (cd "$SRC" && runuser -u "$BUILDER" -- env -i PATH=/usr/sbin:/usr/bin:/sbin:/bin HOME="$WORK/home" LANG=C.UTF-8 LC_ALL=C.UTF-8 \
            DEB_BUILD_OPTIONS="${DEB_BUILD_OPTIONS:-}" "$@")
    fi
}
if [[ "$TEST_MODE" != "1" ]]; then
    # In a build root the number is the one build_root.sh found free on the
    # machine around it; by hand, the machine's own next free system number.
    want="${JOINERY_BUILD_UID:-}"
    [[ -z "$want" || "$want" =~ ^[1-9][0-9]{3,8}$ ]] || die "JOINERY_BUILD_UID '${want}' is not an account number"
    have="$(id -u "$BUILDER" 2>/dev/null || true)"
    if [[ -n "$have" && -n "$want" && "$have" != "$want" ]]; then
        userdel "$BUILDER" || die "could not remove the old ${BUILDER} account"
        have=""
    fi
    if [[ -z "$have" && -n "$want" ]]; then
        ! getent group "$BUILDER" > /dev/null || groupdel "$BUILDER"
        groupadd --gid "$want" "$BUILDER" || die "could not make the group ${BUILDER} with number ${want}"
        useradd --system --uid "$want" --gid "$want" -K SYS_UID_MAX="$want" --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin "$BUILDER" \
            || die "could not make the account ${BUILDER} with number ${want}"
    elif [[ -z "$have" ]]; then
        useradd --system --no-create-home --shell /usr/sbin/nologin "$BUILDER"
    fi
    [[ "$(id -u "$BUILDER")" -ne 0 ]] || die "${BUILDER} is root"
    mkdir -p "$WORK/home"
    chown -R "$BUILDER:" "$WORK"
    BUILDER_UID="$(id -u "$BUILDER")"
else
    BUILDER_UID="$(id -u)"
fi
# From here WORK is the build account's. Root keeps its own folder for what it
# writes after the account has run (the test logs, the staged repository, the
# archive): a name root opened under WORK could be a link the build left.
OWN="$(mktemp -d "${FIX_BUILD_WORK_BASE:-/var/tmp}/package-fix-own.XXXXXX")"
trap 'stop_builder || true; rm -rf "$WORK" "$OWN"' EXIT
# Everything running as the build account is stopped before root reads what it
# left. The account signals all of its own at once (kill -1: one pass in the
# kernel, so none forks out from under it, a setuid child included); the number
# is the build's alone. Then root looks, and stops when one is still there.
stop_builder() {
    local p n left
    [[ "$TEST_MODE" != "1" ]] || return 0
    for n in 1 2 3 4 5; do
        runuser -u "$BUILDER" -- /bin/bash -c 'kill -KILL -- -1' > /dev/null 2>&1 || true
        left=0
        for p in /proc/[0-9]*; do
            [[ "$(stat -c %u "$p" 2>/dev/null)" == "$BUILDER_UID" ]] || continue
            left=1
            # Root's own kill too: it frees a slot when the account is at its process limit.
            kill -KILL "${p#/proc/}" 2>/dev/null || true
        done
        [[ "$left" -eq 1 ]] || return 0
        sleep 1
    done
    return 1
}
opts="parallel=$(nproc)"
[[ "$TEST_CMD" == "default" ]] || opts="$opts nocheck"
say "building ${SOURCE} ${VERSION} as ${BUILDER} (the package's own tests: ${TEST_CMD})"
# No nice here: the package's own tests run inside this, and one that tests nice itself (glibc's
# posix/tst-nice) fails when it starts above nice 9. The runner's service yields by CPUWeight.
DEB_BUILD_OPTIONS="$opts" as_builder ionice -c 2 -n 7 dpkg-buildpackage -b -us -uc -rfakeroot > "$OWN/build.log" 2>&1 \
    || { tail -n 40 "$OWN/build.log" >&2; die "${SOURCE} did not build"; }
if [[ "$TEST_CMD" != "default" ]]; then
    as_builder bash -c "$TEST_CMD" > "$OWN/test.log" 2>&1 \
        || { tail -n 40 "$OWN/test.log" >&2; die "the recipe's test failed: ${TEST_CMD}"; }
fi
for p in "${PATCHES[@]}"; do
    ptest="$(awk '/^(--- |diff |Index: )/ {exit} /^Joinery-Test: / {sub(/^Joinery-Test: +/, ""); print; exit}' "$p")"
    [[ -n "$ptest" ]] || continue
    as_builder bash -c "$ptest" > "$OWN/ptest.log" 2>&1 \
        || { tail -n 40 "$OWN/ptest.log" >&2; die "$(basename "$p")'s test failed: ${ptest}"; }
done
stop_builder || die "processes of ${BUILDER} would not stop; nothing it left is read"

# --- 6. Check what was built --------------------------------------------------
STAGE="$OWN/stage/$NAME"
mkdir -p "$STAGE" "$OWN/debs"
# Each .deb the account left, taken as root's own copy before it is read: a
# plain file of the account's with one name, named as a package file.
shopt -s dotglob nullglob
for left in "$WORK"/*.deb; do
    lname="$(basename "$left")"
    [[ "$lname" =~ ^[a-z0-9][a-z0-9.+-]*_[A-Za-z0-9.+~-]+_[a-z0-9]+\.deb$ ]] || die "the build left ${lname}, which is not named as a package file"
    [[ -f "$left" && ! -L "$left" && "$(stat -c '%u %h' "$left")" == "$BUILDER_UID 1" ]] \
        || die "${lname} is not a plain file of the build account's with one name"
    install -m 644 "$left" "$OWN/debs/$lname"
done
shopt -u dotglob nullglob
BINARIES=()
while IFS= read -r deb; do
    b="$(dpkg-deb -f "$deb" Package)"
    [[ "$b" == *-dbgsym ]] && continue
    v="$(dpkg-deb -f "$deb" Version)"
    [[ "$v" == "$VERSION" ]] || die "$(basename "$deb") is version ${v}, not ${VERSION}"
    s="$(dpkg-deb -f "$deb" Source)"
    s="${s%% *}"
    [[ "${s:-$b}" == "$SOURCE" ]] || die "$(basename "$deb") is from source ${s:-$b}, not ${SOURCE}"
    cp "$deb" "$STAGE/"
    BINARIES+=("$b")
done < <(find "$OWN/debs" -maxdepth 1 -name '*.deb' | sort)
[[ ${#BINARIES[@]} -gt 0 ]] || die "the build made no .deb"
cl_deb="$(find "$STAGE" -maxdepth 1 -name "${CHANGELOG_FROM}_*.deb" | head -n 1)"
[[ -n "$cl_deb" ]] || die "the build made no ${CHANGELOG_FROM} package (changelog_from)"
# Debian lets a binary's changelog, or its whole doc directory, be a link to a
# sibling binary's (php8.5's every binary links to php8.5-common's), and that
# one may link on. Each link is followed, up to four, to the sibling this build
# made, as a machine's hand-back follows them (install_package_fixes.sh,
# deb_changelog). Every .deb in STAGE is of this source and version (above).
cl_bin="$CHANGELOG_FROM"; cl_seen=" ${cl_bin} "; cl_hops=0
while :; do
    cl_link="$(dpkg-deb --fsys-tarfile "$cl_deb" 2>/dev/null | tar -tvf - 2>/dev/null \
        | awk -v f="./usr/share/doc/${cl_bin}/changelog.Debian.gz" -v d="./usr/share/doc/${cl_bin}" \
            '$1 ~ /^l/ && ($6 == f || $6 == d) && $7 == "->" { print ($6 == d ? "dir" : "file"), $8; exit }' || true)"
    [[ -z "$cl_link" ]] && break
    cl_hops=$((cl_hops + 1))
    [[ "$cl_hops" -le 4 ]] || die "${CHANGELOG_FROM}'s changelog is a link that goes on past four packages"
    case "$cl_link" in
        "file ../"*/changelog.Debian.gz) cl_other="${cl_link#file ../}"; cl_other="${cl_other%/changelog.Debian.gz}" ;;
        "dir "*) cl_other="${cl_link#dir }"; cl_other="${cl_other#../}"; cl_other="${cl_other%/}" ;;
        *) die "${cl_bin}'s changelog is a link this build cannot follow (${cl_link#* })" ;;
    esac
    [[ "$cl_other" =~ ^[a-z0-9][a-z0-9+.-]+$ && "$cl_seen" != *" ${cl_other} "* ]] \
        || die "${cl_bin}'s changelog is a link this build cannot follow (${cl_link#* })"
    cl_seen+="${cl_other} "
    cl_deb="$(find "$STAGE" -maxdepth 1 -name "${cl_other}_*.deb" | head -n 1)"
    [[ -n "$cl_deb" ]] || die "${cl_bin}'s changelog links to ${cl_other}'s, a package this build did not make"
    cl_bin="$cl_other"
done
top="$(dpkg-deb --fsys-tarfile "$cl_deb" | tar -xOf - "./usr/share/doc/${cl_bin}/changelog.Debian.gz" 2>/dev/null | gzip -dc 2>/dev/null | head -n 1 || true)"
[[ "$top" == "${SOURCE} (${VERSION})"* ]] || die "${cl_bin}'s .deb does not carry the ${VERSION} changelog entry (its newest entry: ${top:-none})"

# --- 7. The flat repository ---------------------------------------------------
(cd "$STAGE" && dpkg-scanpackages -m . /dev/null 2>/dev/null) > "$STAGE/Packages"
[[ -s "$STAGE/Packages" ]] || die "the Packages index is empty"
{
    echo "Origin: Joinery-Fixes"
    echo "Label: Joinery-Fixes"
    echo "Suite: resolute-joinery"
    echo "Codename: resolute-joinery"
    echo "Date: $(date -u -R -d "${RECIPE_DATE} 00:00:00")"
    echo "Architectures: ${ARCH} all"
    echo "Description: Joinery's build of ${SOURCE} ${VERSION}, ahead of Ubuntu"
    echo "SHA256:"
    printf ' %s %s Packages\n' "$(sha256sum "$STAGE/Packages" | awk '{print $1}')" "$(stat -c %s "$STAGE/Packages")"
} > "$STAGE/Release"
# apt fails every command on the box over an empty Release, and only warns over
# one with no hash for Packages; refuse either here.
for field in 'Origin: Joinery-Fixes' 'Label: Joinery-Fixes' 'Suite: resolute-joinery'; do
    grep -qx "$field" "$STAGE/Release" || die "the Release lacks '${field}'"
done
grep -qE '^ [0-9a-f]{64} [0-9]+ Packages$' "$STAGE/Release" || die "the Release has no SHA256 line for Packages"
{
    echo "source=${SOURCE}"
    echo "version=${VERSION}"
    echo "ubuntu_base=${BASE_VERSION}"
    echo "cves=${CVES}"
    echo "changelog_from=${CHANGELOG_FROM}"
    echo "binaries=$(printf '%s\n' "${BINARIES[@]}" | sort -u | paste -sd ' ')"
    [[ -z "$MADE_BY" ]] || echo "made_by=${MADE_BY}"
    [[ -z "$UVER" ]] || echo "upstream_release=${UVER} ${UTAR_SHA}"
    for p in "${PATCHES[@]}"; do
        while IFS= read -r line; do
            printf 'fingerprint=%s %s\n' "$(basename "$p")" "$(printf '%s' "$line" | base64 -w0)"
        done <<< "${FINGERPRINT[$(basename "$p")]}"
    done
} > "$STAGE/FIXINFO"

# A deterministic archive: names sorted, owner root, one timestamp.
tar -C "$OWN/stage" --sort=name --owner=0 --group=0 --numeric-owner --mtime='@0' -cf - "$NAME" \
    | xz -6 -T1 > "$OWN/$NAME.tar.xz"
(cd "$OWN" && sha256sum "$NAME.tar.xz") > "$OWN/$NAME.tar.xz.sha256"
mv -f "$OWN/$NAME.tar.xz" "$OWN/$NAME.tar.xz.sha256" "$OUT/"
say "$OUT/$NAME.tar.xz ($(du -h "$OUT/$NAME.tar.xz" | cut -f1); ${#BINARIES[@]} packages)"
