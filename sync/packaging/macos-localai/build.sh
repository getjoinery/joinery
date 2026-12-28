#!/bin/bash
# Build "Joinery Local AI.app" and the installer it ships in. Runs on a Mac.
#
#   bash sync/packaging/macos-localai/build.sh   -> sync/target/packaging/macos-localai/
#
# Apple silicon only (arm64). The installer carries only the app. The app
# downloads the programs that run a model itself, Ollama and (for an M1 or M2
# Mac whose model it helps) Splash, each pinned by version, size and SHA-256 in
# sync/jla/src/dist.rs. This build names those files in local_ai_app.json too,
# so the publishing site keeps the spare copies the app falls back on.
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
MIN_MEMORY_GB=8
TARGET=aarch64-apple-darwin

# The programs the app downloads on a Mac, as it pins them: their versions, and
# the list for local_ai_app.json.
ENGINES="$(python3 - "$JD_SYNC_DIR/jla/src/dist.rs" <<'PY'
import json, re, sys
source = open(sys.argv[1]).read()
out = []
for name in ("OLLAMA_MACOS", "SPLASH"):
    block = re.search(r"pub static %s: Dist = Dist \{\n(.*?)\n\};" % name, source, re.S).group(1)
    text = lambda field: re.search(r'^    %s: "([^"]+)",$' % field, block, re.M).group(1)
    size = int(re.search(r"^    size: ([0-9_]+),$", block, re.M).group(1).replace("_", ""))
    out.append({"version": text("version"), "file": text("file"), "size": size, "sha256": text("sha256"), "from": text("url")})
print(json.dumps(out))
PY
)"
engine_version() { python3 -c 'import json, sys; print(json.loads(sys.argv[1])[int(sys.argv[2])]["version"])' "$ENGINES" "$1"; }
OLLAMA_VERSION="$(engine_version 0)"
SPLASH_VERSION="$(engine_version 1)"

TARGET_DIR="${CARGO_TARGET_DIR:-$JD_SYNC_DIR/target}"
OUT="${OUT_DIR:-$TARGET_DIR/packaging/macos-localai}"
STAGE="$OUT/stage"
ROOT="$STAGE/root"
APP="$ROOT/Applications/$APP_NAME.app"
PKG="$OUT/JoineryLocalAI-$JD_VERSION-macos-arm64.pkg"

if [ -n "${MACOS_NOTARY_PROFILE:-}" ] && [ -z "${MACOS_INSTALLER_IDENTITY:-}" ]; then
	echo "error: notarization needs a signed installer; set MACOS_INSTALLER_IDENTITY too" >&2
	exit 1
fi
echo "=== $APP_NAME $JD_VERSION for macOS (arm64), Ollama $OLLAMA_VERSION, Splash $SPLASH_VERSION ==="

if ! grep -qx "$TARGET" < <(rustup target list --installed); then
	echo "error: rustup target add $TARGET" >&2
	exit 1
fi
MACOSX_DEPLOYMENT_TARGET="$MIN_MACOS" cargo build --release --locked \
	--manifest-path "$JD_SYNC_DIR/Cargo.toml" --target-dir "$TARGET_DIR" --target "$TARGET" -p jla

rm -rf "$STAGE"
mkdir -p "$APP/Contents/MacOS" "$APP/Contents/Resources"
cp "$TARGET_DIR/$TARGET/release/joinery-local-ai" "$APP/Contents/MacOS/joinery-local-ai"
cp "$HERE/uninstall.sh" "$HERE/update.sh" "$APP/Contents/Resources/"
chmod 755 "$APP/Contents/MacOS/joinery-local-ai" "$APP/Contents/Resources/uninstall.sh" "$APP/Contents/Resources/update.sh"

# The app icon. sips draws an SVG at the size its first line gives, and only
# that line is changed.
echo "--- icon ---"
ICONSET="$STAGE/JoineryLocalAI.iconset"
mkdir -p "$ICONSET"
sed -E '1s/ width="[0-9]+" height="[0-9]+"/ width="1024" height="1024"/' "$HERE/../icons/joinery-local-ai.svg" >"$STAGE/icon.svg"
sips -s format png "$STAGE/icon.svg" --out "$STAGE/icon.png" >/dev/null
for size in 16 32 128 256 512; do
	double=$((size * 2))
	sips -z "$size" "$size" "$STAGE/icon.png" --out "$ICONSET/icon_${size}x${size}.png" >/dev/null
	sips -z "$double" "$double" "$STAGE/icon.png" --out "$ICONSET/icon_${size}x${size}@2x.png" >/dev/null
done
iconutil -c icns -o "$APP/Contents/Resources/JoineryLocalAI.icns" "$ICONSET"

sed -e "s/@BUNDLE_ID@/$BUNDLE_ID/" \
	-e "s/@VERSION_NUMERIC@/$JD_VERSION_NUMERIC/g" \
	-e "s/@VERSION@/$JD_VERSION/" \
	-e "s/@OLLAMA_VERSION@/$OLLAMA_VERSION/" \
	-e "s/@SPLASH_VERSION@/$SPLASH_VERSION/" \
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
# The .pkg is uploaded on the publishing site's Files page (LocalAiAppPublisher fetches it);
# the next publish checks it is there before it ships the pin.
PKG_SHA="$(shasum -a 256 "$PKG" | cut -d' ' -f1)" PKG_SIZE="$(stat -f %z "$PKG")" PKG_FILE="$(basename "$PKG")" \
VERSION="$JD_VERSION" MIN_MACOS="$MIN_MACOS" MIN_MEMORY_GB="$MIN_MEMORY_GB" ENGINES="$ENGINES" \
SIGNED="${MACOS_INSTALLER_IDENTITY:+yes}" python3 - >"$OUT/local_ai_app.json" <<'PY'
import json, os
e = os.environ
engines = json.loads(e["ENGINES"])
print(json.dumps({
    "version": e["VERSION"], "file": e["PKG_FILE"], "size": int(e["PKG_SIZE"]), "sha256": e["PKG_SHA"],
    "ollama_version": engines[0]["version"], "splash_version": engines[1]["version"],
    "min_macos": e["MIN_MACOS"], "min_memory_gb": int(e["MIN_MEMORY_GB"]), "signed": bool(e["SIGNED"]),
    "engines": engines,
}, indent=2))
PY
echo "built: $PKG"
echo "then: copy $OUT/local_ai_app.json to public_html/plugins/joinery_ai/ and commit it;"
echo "      upload $(basename "$PKG") on the publishing site's Files page, with its address as from (sync/packaging/README.md); publish."
