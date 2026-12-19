#!/bin/bash
# Build "Joinery Local AI.app" and the installer it ships in. Runs on a Mac.
#
#   bash sync/packaging/macos-localai/build.sh   -> sync/target/packaging/macos-localai/
#
# Apple silicon only (arm64). The app carries its own Ollama: the standalone
# build Ollama publishes (ollama-darwin.tgz, MIT), pinned below by version and
# SHA-256, unpacked into Contents/Resources/ollama. The app runs it on
# 127.0.0.1:11439 with its own models folder (sync/jla/src/ollama.rs).
#
# The .pkg asks for the administrator password once, because it does what a
# dragged-in app cannot: a boot-time service raising the graphics memory limit,
# and a login item for every account (scripts/postinstall). Its checks refuse an
# Intel Mac and one with less memory than the smallest profile before anything
# is written (Distribution.xml.in).
#
# Signing follows the Drive client's script: ad hoc unless MACOS_SIGN_IDENTITY
# ("Developer ID Application: …") is set; MACOS_INSTALLER_IDENTITY
# ("Developer ID Installer: …") signs the .pkg; MACOS_NOTARY_PROFILE notarizes
# and staples it. Without them the .pkg opens only after the person approves it
# in System Settings.
#
# Optional: OUT_DIR, CARGO_TARGET_DIR.
set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
JD_SYNC_DIR="$(cd "$HERE/../.." && pwd)"
export PATH="$HOME/.cargo/bin:$PATH"
# The app's own version (sync/jla/Cargo.toml), not the Drive client's workspace version.
JD_VERSION="$(cargo metadata --no-deps --format-version 1 --manifest-path "$JD_SYNC_DIR/Cargo.toml" |
	python3 -c 'import json, sys; print(next(p["version"] for p in json.load(sys.stdin)["packages"] if p["name"] == "jla"))')"
if ! [[ "$JD_VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-(alpha|beta|rc)\.[0-9]+)?$ ]]; then
	echo "error: jla version '$JD_VERSION' is not MAJOR.MINOR.PATCH[-alpha|beta|rc.N]" >&2
	exit 1
fi
JD_VERSION_NUMERIC="${JD_VERSION%%-*}"

APP_NAME="Joinery Local AI"
BUNDLE_ID="com.getjoinery.localai"
MIN_MACOS="13.0"
# The smallest memory a profile takes (plugins/joinery_ai/ai_host_profiles.json).
MIN_MEMORY_GB=16
TARGET=aarch64-apple-darwin

OLLAMA_VERSION="0.40.21"
OLLAMA_URL="https://github.com/ollama/ollama/releases/download/v$OLLAMA_VERSION/ollama-darwin.tgz"
OLLAMA_SHA256="f6eb3742fafa6ed9bfe337ddcb8047a4fc369bb75f4eb4097761624e19c012ac"

TARGET_DIR="${CARGO_TARGET_DIR:-$JD_SYNC_DIR/target}"
OUT="${OUT_DIR:-$TARGET_DIR/packaging/macos-localai}"
STAGE="$OUT/stage"
ROOT="$STAGE/root"
APP="$ROOT/Applications/$APP_NAME.app"
PKG="$OUT/JoineryLocalAI-$JD_VERSION-macos-arm64.pkg"
CACHE="$OUT/cache"

if [ -n "${MACOS_NOTARY_PROFILE:-}" ] && [ -z "${MACOS_INSTALLER_IDENTITY:-}" ]; then
	echo "error: notarization needs a signed installer; set MACOS_INSTALLER_IDENTITY too" >&2
	exit 1
fi
echo "=== $APP_NAME $JD_VERSION for macOS (arm64), Ollama $OLLAMA_VERSION ==="

if ! rustup target list --installed | grep -qx "$TARGET"; then
	echo "error: rustup target add $TARGET" >&2
	exit 1
fi
MACOSX_DEPLOYMENT_TARGET="$MIN_MACOS" cargo build --release --locked \
	--manifest-path "$JD_SYNC_DIR/Cargo.toml" --target-dir "$TARGET_DIR" --target "$TARGET" -p jla

echo "--- Ollama $OLLAMA_VERSION ---"
mkdir -p "$CACHE"
TGZ="$CACHE/ollama-darwin-$OLLAMA_VERSION.tgz"
if [ ! -f "$TGZ" ] || [ "$(shasum -a 256 "$TGZ" | cut -d' ' -f1)" != "$OLLAMA_SHA256" ]; then
	curl -fsSL -o "$TGZ.part" "$OLLAMA_URL"
	mv "$TGZ.part" "$TGZ"
fi
got="$(shasum -a 256 "$TGZ" | cut -d' ' -f1)"
if [ "$got" != "$OLLAMA_SHA256" ]; then
	echo "error: ollama-darwin.tgz is $got, not the pinned $OLLAMA_SHA256" >&2
	rm -f "$TGZ"
	exit 1
fi

rm -rf "$STAGE"
mkdir -p "$APP/Contents/MacOS" "$APP/Contents/Resources/ollama"
cp "$TARGET_DIR/$TARGET/release/joinery-local-ai" "$APP/Contents/MacOS/joinery-local-ai"
tar xzf "$TGZ" -C "$APP/Contents/Resources/ollama"
test -x "$APP/Contents/Resources/ollama/ollama"
cp "$HERE/uninstall.sh" "$APP/Contents/Resources/uninstall.sh"
chmod 755 "$APP/Contents/MacOS/joinery-local-ai" "$APP/Contents/Resources/uninstall.sh"

sed -e "s/@BUNDLE_ID@/$BUNDLE_ID/" \
	-e "s/@VERSION_NUMERIC@/$JD_VERSION_NUMERIC/g" \
	-e "s/@VERSION@/$JD_VERSION/" \
	-e "s/@OLLAMA_VERSION@/$OLLAMA_VERSION/" \
	-e "s/@MIN_MACOS@/$MIN_MACOS/" \
	"$HERE/Info.plist.in" >"$APP/Contents/Info.plist"
plutil -lint "$APP/Contents/Info.plist" >/dev/null
printf 'APPL????' >"$APP/Contents/PkgInfo"

echo "--- codesign ---"
if [ -n "${MACOS_SIGN_IDENTITY:-}" ]; then
	sign=(codesign --force --options runtime --timestamp --sign "$MACOS_SIGN_IDENTITY")
else
	sign=(codesign --force --sign -)
fi
# Inside out. Ollama's own files carry Ollama's signature; under a Developer ID
# they are signed again as ours, so the bundle's hardened runtime admits them.
if [ -n "${MACOS_SIGN_IDENTITY:-}" ]; then
	find "$APP/Contents/Resources/ollama" -type f \( -perm -u+x -o -name '*.dylib' -o -name '*.so' \) -print0 |
		xargs -0 -n1 "${sign[@]}"
fi
"${sign[@]}" "$APP"
codesign --verify --strict --verbose=1 "$APP"

echo "--- pkg ---"
SCRIPTS="$STAGE/scripts"
mkdir -p "$SCRIPTS"
cp "$HERE/scripts/preinstall" "$HERE/scripts/postinstall" "$SCRIPTS/"
chmod 755 "$SCRIPTS/preinstall" "$SCRIPTS/postinstall"
# Always into /Applications. By default the installer looks for another copy of
# the app on the Mac and puts the new version there instead, while the login
# item goes on starting the one in /Applications.
COMPONENTS="$STAGE/components.plist"
pkgbuild --analyze --root "$ROOT" "$COMPONENTS" >/dev/null
plutil -replace 0.BundleIsRelocatable -bool NO "$COMPONENTS"
pkgbuild --root "$ROOT" --component-plist "$COMPONENTS" --identifier "$BUNDLE_ID" --version "$JD_VERSION_NUMERIC" \
	--scripts "$SCRIPTS" --install-location / "$STAGE/component.pkg" >/dev/null
sed -e "s/@BUNDLE_ID@/$BUNDLE_ID/g" -e "s/@VERSION_NUMERIC@/$JD_VERSION_NUMERIC/" \
	-e "s/@MIN_MEMORY_GB@/$MIN_MEMORY_GB/g" "$HERE/Distribution.xml.in" >"$STAGE/Distribution.xml"
productbuild_args=(--distribution "$STAGE/Distribution.xml" --package-path "$STAGE")
if [ -n "${MACOS_INSTALLER_IDENTITY:-}" ]; then
	productbuild_args+=(--sign "$MACOS_INSTALLER_IDENTITY" --timestamp)
fi
rm -f "$PKG"
productbuild "${productbuild_args[@]}" "$PKG" >/dev/null
if [ -n "${MACOS_NOTARY_PROFILE:-}" ]; then
	xcrun notarytool submit "$PKG" --keychain-profile "$MACOS_NOTARY_PROFILE" --wait
	xcrun stapler staple "$PKG"
fi

(cd "$OUT" && shasum -a 256 "$(basename "$PKG")" >SHA256SUMS)

# What sites link to: committed as public_html/plugins/joinery_ai/local_ai_app.json.
# The .pkg goes into the publishing site's static_files/local_ai/ (LocalAiAppPublisher);
# the next publish checks it is there before it ships the pin.
pkg_sha="$(shasum -a 256 "$PKG" | cut -d' ' -f1)"
pkg_size="$(stat -f %z "$PKG")"
cat >"$OUT/local_ai_app.json" <<JSON
{
  "version": "$JD_VERSION",
  "file": "$(basename "$PKG")",
  "size": $pkg_size,
  "sha256": "$pkg_sha",
  "ollama_version": "$OLLAMA_VERSION",
  "min_macos": "$MIN_MACOS",
  "min_memory_gb": $MIN_MEMORY_GB,
  "signed": $([ -n "${MACOS_INSTALLER_IDENTITY:-}" ] && echo true || echo false)
}
JSON
echo "built: $PKG"
echo "then: copy $OUT/local_ai_app.json to public_html/plugins/joinery_ai/ and commit it;"
echo "      copy $(basename "$PKG") into static_files/local_ai/ on the publishing site; publish."
