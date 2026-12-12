#!/usr/bin/env bash
#
# build.sh - build the site container engine from the pinned sources in
# versions.env (specs/site_container_engine.md D1).
#
# Version: 1.1 - root installs Ubuntu's packages and nothing else: the toolchain fetch, the checkouts,
#               every compile and the checks run as an account of the build's own (joinery-enginebuild),
#               and root copies the one archive it left
# Version: 1.0
#
# Runs inside Ubuntu 26.04, the hosts' release, as root: the toolchain and the
# libraries the engine links against come from Ubuntu's archive, so the build
# matches what a host has. On dev the publish pipeline runs it in a resolute
# build root; by hand, on any 26.04 machine:
#
#     sudo bash build.sh OUT_DIR
#
# Root installs the packages, then starts this script again as the account
# joinery-enginebuild (build.sh --compile), which fetches the Go toolchain and
# the three sources and compiles them: upstream's Makefile and every Rust build
# script are other people's code, and none of it runs as root. That account's
# number is JOINERY_BUILD_UID when build_root.sh gives one (a build root shares
# the publishing machine's account numbers, so it names one no account there
# has); by hand it is the next free system number of the machine. When the
# compile ends root stops whatever it left running, and copies out the one
# archive it made: a plain file of that account's, named as an engine archive.
# Root writes the .sha256 itself.
#
# Leaves in OUT_DIR, and nothing else:
#   joinery-site-engine-<podman version>-<arch>.tar.xz
#       joinery-site-engine-<version>-<arch>/
#           bin/podman
#           helpers/netavark, helpers/aardvark-dns
#           systemd/podman-restart.service
#           BUILDINFO          versions, commits, build tags, toolchain
#   joinery-site-engine-<podman version>-<arch>.tar.xz.sha256
#
# Refuses (exit 1, OUT_DIR left as it was) when a checkout is not its pinned
# commit, a part does not build, or the built Podman does not carry the build
# tags versions.env asks for. Without apparmor it refuses every
# AppArmor-confined container; without seccomp it would run them unfiltered.
# The tags and the commit are read back from the binary itself (go version -m),
# not taken on trust from the command line that built it.

set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
OUT="${1:-}"
BUILDER="joinery-enginebuild"
ARCHIVE_NAME='^joinery-site-engine-[0-9]+\.[0-9]+\.[0-9]+-[a-z0-9]+\.tar\.xz$'

die() { echo "site engine build: $*" >&2; exit 1; }

[[ -n "$OUT" ]] || die "usage: build.sh OUT_DIR"
. /etc/os-release
[[ "${VERSION_CODENAME:-}" == "resolute" ]] || die "builds on Ubuntu 26.04 only, the hosts' release (this is ${PRETTY_NAME:-unknown})"

if [[ "$OUT" != "--compile" ]]; then
    # --- Root: Ubuntu's packages, the build's account, and the archive it leaves ---
    [[ "$(id -u)" -eq 0 ]] || die "run as root (it installs the toolchain from Ubuntu's archive)"
    mkdir -p "$OUT"
    OUT="$(cd "$OUT" && pwd)"

    export DEBIAN_FRONTEND=noninteractive
    apt-get update -qq
    apt-get install -y -qq --no-install-recommends \
        ca-certificates git make gcc pkg-config golang-go cargo rustc protobuf-compiler \
        libgpgme-dev libseccomp-dev libsystemd-dev libapparmor-dev > /dev/null

    want="${JOINERY_BUILD_UID:-}"
    [[ -z "$want" || "$want" =~ ^[1-9][0-9]{3,8}$ ]] || die "JOINERY_BUILD_UID '${want}' is not an account number"
    have="$(id -u "$BUILDER" 2>/dev/null || true)"
    if [[ -n "$have" && -n "$want" && "$have" != "$want" ]]; then
        userdel "$BUILDER" || die "could not remove the old ${BUILDER} account"
        have=""
    fi
    if [[ -z "$have" ]]; then
        if [[ -n "$want" ]]; then
            ! getent group "$BUILDER" > /dev/null || groupdel "$BUILDER"
            groupadd --gid "$want" "$BUILDER" || die "could not make the group ${BUILDER} with number ${want}"
            useradd --system --uid "$want" --gid "$want" -K SYS_UID_MAX="$want" --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin "$BUILDER" \
                || die "could not make the account ${BUILDER} with number ${want}"
        else
            useradd --system --no-create-home --shell /usr/sbin/nologin "$BUILDER" || die "could not make the account ${BUILDER}"
        fi
    fi
    BUILDER_UID="$(id -u "$BUILDER")"
    [[ "$BUILDER_UID" -ne 0 ]] || die "${BUILDER} is root"
    # Everything running as the build's account is stopped before root reads
    # what it left. The account signals all of its own at once (kill -1: the
    # kernel takes every process it may signal in one pass, so none forks out
    # from under it, a setuid child included); the number is the build's alone,
    # so nothing else dies. Then root looks, and says so when one is still there.
    stop_builder() {
        local p n left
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

    # On disk, not /tmp: 26.04 mounts /tmp in memory (half the RAM), and the Go and
    # Rust builds want several GB.
    WORK="$(mktemp -d /var/tmp/site-engine-build.XXXXXX)"
    trap 'stop_builder || true; rm -rf "$WORK"' EXIT
    # Root's copy of the script and the pins, which the account reads and cannot
    # change; the account's own folder beside it.
    chmod 711 "$WORK"
    mkdir "$WORK/src" "$WORK/build"
    cp "$HERE/build.sh" "$HERE/versions.env" "$WORK/src/"
    chmod 755 "$WORK/src"
    chmod 644 "$WORK/src/build.sh" "$WORK/src/versions.env"
    chown "$BUILDER:" "$WORK/build"
    chmod 700 "$WORK/build"

    echo "site engine build: compiling as ${BUILDER}"
    (cd "$WORK/build" && runuser -u "$BUILDER" -- /usr/bin/env -i PATH=/usr/sbin:/usr/bin:/sbin:/bin HOME="$WORK/build/home" LANG=C.UTF-8 \
        bash "$WORK/src/build.sh" --compile "$WORK/build" < /dev/null) || die "the build as ${BUILDER} failed"
    stop_builder || die "processes of ${BUILDER} would not stop; nothing it left is read"

    # What the account left: one archive, a plain file of its own with one name.
    [[ -d "$WORK/build/out" && ! -L "$WORK/build/out" ]] || die "the build left no out folder"
    found=()
    shopt -s dotglob
    for f in "$WORK/build/out"/*; do
        [[ -e "$f" || -L "$f" ]] && found+=("$f")
    done
    shopt -u dotglob
    [[ ${#found[@]} -eq 1 ]] || die "the build left ${#found[@]} files in its out folder, not one archive"
    built="${found[0]}"
    NAME="$(basename "$built")"
    [[ "$NAME" =~ $ARCHIVE_NAME ]] || die "the build left ${NAME}, which is not named as an engine archive"
    [[ -f "$built" && ! -L "$built" && "$(stat -c '%u %h' "$built")" == "$BUILDER_UID 1" ]] \
        || die "${NAME} is not a plain file of ${BUILDER}'s with one name"
    install -m 644 -o root -g root "$built" "$OUT/.$NAME.new"
    mv -f "$OUT/.$NAME.new" "$OUT/$NAME"
    (cd "$OUT" && sha256sum "$NAME") > "$OUT/$NAME.sha256"
    echo "site engine build: $OUT/$NAME ($(du -h "$OUT/$NAME" | cut -f1))"
    exit 0
fi

# --- The build's account: fetch, compile, check, and leave the archive in out/ ---
[[ "$(id -u)" -ne 0 ]] || die "--compile is the part that never runs as root"
WORK="${2:-}"
[[ -n "$WORK" && -d "$WORK" && -O "$WORK" ]] || die "--compile needs the build folder, this account's own"
# shellcheck source=versions.env
. "$HERE/versions.env"
mkdir -p "$WORK/home" "$WORK/out"
export CARGO_HOME="$WORK/cargo" GOCACHE="$WORK/gocache" GOPATH="$WORK/gopath"
# The official toolchain versions.env pins, fetched and verified by Go itself;
# the checksum database is named, not inherited.
export GOTOOLCHAIN="$GO_TOOLCHAIN" GOPROXY="https://proxy.golang.org" GOSUMDB="sum.golang.org" \
    GONOSUMDB="" GOPRIVATE="" GONOPROXY="" GOINSECURE="" GOFLAGS="-modcacherw"
[[ "$(go env GOVERSION)" == "$GO_TOOLCHAIN" ]] || die "could not fetch the official ${GO_TOOLCHAIN} (go reports $(go env GOVERSION 2>&1))"

fetch() {  # NAME REPO TAG COMMIT
    git -c advice.detachedHead=false clone -q --depth 1 --branch "$3" "$2" "$WORK/$1"
    local head
    head="$(git -C "$WORK/$1" rev-parse HEAD)"
    [[ "$head" == "$4" ]] || die "$1 $3 is commit $head, not the pinned $4"
}
fetch podman "$PODMAN_REPO" "$PODMAN_TAG" "$PODMAN_COMMIT"
fetch netavark "$NETAVARK_REPO" "$NETAVARK_TAG" "$NETAVARK_COMMIT"
fetch aardvark-dns "$AARDVARK_REPO" "$AARDVARK_TAG" "$AARDVARK_COMMIT"

echo "site engine build: podman $PODMAN_TAG"
make -C "$WORK/podman" BUILDTAGS="$PODMAN_BUILDTAGS" bin/podman > "$WORK/podman.log" 2>&1 \
    || { tail -n 30 "$WORK/podman.log" >&2; die "podman did not build"; }
echo "site engine build: netavark $NETAVARK_TAG"
(cd "$WORK/netavark" && cargo build -q --release --locked) > "$WORK/netavark.log" 2>&1 \
    || { tail -n 30 "$WORK/netavark.log" >&2; die "netavark did not build"; }
echo "site engine build: aardvark-dns $AARDVARK_TAG"
(cd "$WORK/aardvark-dns" && cargo build -q --release --locked) > "$WORK/aardvark.log" 2>&1 \
    || { tail -n 30 "$WORK/aardvark.log" >&2; die "aardvark-dns did not build"; }

PODMAN_BIN="$WORK/podman/bin/podman"
built_info="$(go version -m "$PODMAN_BIN")"
built_tags="$(awk '$1 == "build" && $2 ~ /^-tags=/ {sub(/^-tags=/, "", $2); print $2}' <<< "$built_info")"
built_rev="$(awk '$1 == "build" && $2 ~ /^vcs.revision=/ {sub(/^vcs.revision=/, "", $2); print $2}' <<< "$built_info")"
for tag in $PODMAN_BUILDTAGS; do
    [[ ",${built_tags}," == *",${tag},"* ]] || die "the built podman does not carry the build tag '${tag}' (it carries: ${built_tags:-none})"
done
[[ "$built_rev" == "$PODMAN_COMMIT" ]] || die "the built podman says it is commit ${built_rev:-unknown}, not ${PODMAN_COMMIT}"
built_go="$(awk -F': ' 'NR == 1 {print $2}' <<< "$built_info")"
[[ "$built_go" == "$GO_TOOLCHAIN" ]] || die "the built podman was compiled by ${built_go:-unknown}, not ${GO_TOOLCHAIN}"

VERSION="$("$PODMAN_BIN" --version | awk '{print $3}')"
[[ "v${VERSION}" == "$PODMAN_TAG" ]] || die "the built podman reports ${VERSION}, not ${PODMAN_TAG#v}"
ARCH="$(dpkg --print-architecture)"
NAME="joinery-site-engine-${VERSION}-${ARCH}"
STAGE="$WORK/stage/$NAME"
mkdir -p "$STAGE/bin" "$STAGE/helpers" "$STAGE/systemd"
install -m 755 "$PODMAN_BIN" "$STAGE/bin/podman"
install -m 755 "$WORK/netavark/target/release/netavark" "$STAGE/helpers/netavark"
install -m 755 "$WORK/aardvark-dns/target/release/aardvark-dns" "$STAGE/helpers/aardvark-dns"
strip "$STAGE/bin/podman" "$STAGE/helpers/netavark" "$STAGE/helpers/aardvark-dns"
# The unit as upstream ships it, pointed at where the host installer puts podman.
sed 's;@@PODMAN@@;/usr/local/bin/podman;g' "$WORK/podman/contrib/systemd/system/podman-restart.service.in" \
    > "$STAGE/systemd/podman-restart.service"
{
    echo "engine=${NAME}"
    echo "podman=${PODMAN_TAG} ${PODMAN_COMMIT}"
    echo "netavark=${NETAVARK_TAG} ${NETAVARK_COMMIT}"
    echo "aardvark-dns=${AARDVARK_TAG} ${AARDVARK_COMMIT}"
    echo "podman_build_tags=${built_tags}"
    echo "go=$(go env GOVERSION)"
    echo "rustc=$(rustc --version | awk '{print $2}')"
    echo "built_on=${PRETTY_NAME}"
} > "$STAGE/BUILDINFO"

# A deterministic archive: names sorted, owner root, one timestamp.
tar -C "$WORK/stage" --sort=name --owner=0 --group=0 --numeric-owner --mtime='@0' -cf - "$NAME" \
    | xz -9 > "$WORK/$NAME.tar.xz"
mv -f "$WORK/$NAME.tar.xz" "$WORK/out/"
