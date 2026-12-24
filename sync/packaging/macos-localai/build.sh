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
# It carries Splash too, pinned the same way and unpacked into
# Contents/Resources/splash: the program that answers instead of Ollama on an M1
# or M2 Mac with macOS 26.4 or later (sync/jla/src/splash.rs, whose settings were
# measured with this version: change the two together). Other Macs never start it.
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

SPLASH_VERSION="1.9.1-m1"
SPLASH_URL="https://github.com/paperniuk/splash/releases/download/$SPLASH_VERSION/splash-$SPLASH_VERSION-arm64-macos26.tar.gz"
SPLASH_SHA256="9d12028bcb455cd5c3fda364be2c904c10576499db23e9bd368026b5da3b1289"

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
echo "=== $APP_NAME $JD_VERSION for macOS (arm64), Ollama $OLLAMA_VERSION, Splash $SPLASH_VERSION ==="

if ! grep -qx "$TARGET" < <(rustup target list --installed); then
	echo "error: rustup target add $TARGET" >&2
	exit 1
fi
MACOSX_DEPLOYMENT_TARGET="$MIN_MACOS" cargo build --release --locked \
	--manifest-path "$JD_SYNC_DIR/Cargo.toml" --target-dir "$TARGET_DIR" --target "$TARGET" -p jla

# Have the file at $1 be the download from $2 with the SHA-256 $3, or stop.
pinned() {
	local file="$1" url="$2" want="$3" got
	if [ ! -f "$file" ] || [ "$(shasum -a 256 "$file" | cut -d' ' -f1)" != "$want" ]; then
		curl -fsSL -o "$file.part" "$url"
		mv "$file.part" "$file"
	fi
	got="$(shasum -a 256 "$file" | cut -d' ' -f1)"
	if [ "$got" != "$want" ]; then
		echo "error: $(basename "$file") is $got, not the pinned $want" >&2
		rm -f "$file"
		exit 1
	fi
}
echo "--- Ollama $OLLAMA_VERSION and Splash $SPLASH_VERSION ---"
mkdir -p "$CACHE"
TGZ="$CACHE/ollama-darwin-$OLLAMA_VERSION.tgz"
pinned "$TGZ" "$OLLAMA_URL" "$OLLAMA_SHA256"
SPLASH_TGZ="$CACHE/splash-$SPLASH_VERSION.tgz"
pinned "$SPLASH_TGZ" "$SPLASH_URL" "$SPLASH_SHA256"

rm -rf "$STAGE"
mkdir -p "$APP/Contents/MacOS" "$APP/Contents/Resources/ollama" "$APP/Contents/Resources/splash"
cp "$TARGET_DIR/$TARGET/release/joinery-local-ai" "$APP/Contents/MacOS/joinery-local-ai"
tar xzf "$TGZ" -C "$APP/Contents/Resources/ollama"
test -x "$APP/Contents/Resources/ollama/ollama"
tar xzf "$SPLASH_TGZ" -C "$APP/Contents/Resources/splash" --strip-components 1
# What the app starts, the version it reports, and the notices its licences ask for.
for f in python/bin/python3 install/launcher.py engine/splash release.json LICENSE THIRD_PARTY_NOTICES; do
	test -e "$APP/Contents/Resources/splash/$f" || { echo "error: Splash's download holds no $f" >&2; exit 1; }
done
cp "$HERE/uninstall.sh" "$APP/Contents/Resources/uninstall.sh"
chmod 755 "$APP/Contents/MacOS/joinery-local-ai" "$APP/Contents/Resources/uninstall.sh"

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
# Inside out. Ollama's own files carry Ollama's signature, Splash's none; under a
# Developer ID they are signed again as ours, so the bundle's hardened runtime
# admits them.
if [ -n "${MACOS_SIGN_IDENTITY:-}" ]; then
	find "$APP/Contents/Resources/ollama" "$APP/Contents/Resources/splash" -type f \( -perm -u+x -o -name '*.dylib' -o -name '*.so' \) -print0 |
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
  "splash_version": "$SPLASH_VERSION",
  "min_macos": "$MIN_MACOS",
  "min_memory_gb": $MIN_MEMORY_GB,
  "signed": $([ -n "${MACOS_INSTALLER_IDENTITY:-}" ] && echo true || echo false)
}
JSON
echo "built: $PKG"
echo "then: copy $OUT/local_ai_app.json to public_html/plugins/joinery_ai/ and commit it;"
echo "      copy $(basename "$PKG") into static_files/local_ai/ on the publishing site; publish."
