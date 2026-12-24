//! Draws the app's pictures from the SVGs in `sync/packaging/icons`, the way
//! `jd-shell/build.rs` does for Drive: no binary file in the repository.
//!
//! - macOS: the picture for the menu bar, black on nothing, as 36×36 RGBA; the
//!   system colours it. The app icon is made by `packaging/macos-localai/build.sh`.
//! - Windows: the app icon in the colour of each state for the notification
//!   area, as 32×32 RGBA; and an `.ico` with a resource file, for the program
//!   and its installer. In the resource file is the manifest too.

use std::path::{Path, PathBuf};

use resvg::{tiny_skia, usvg};

#[path = "../packaging/windows/resource.rs"]
mod resource;

const APP_SIZES: [u32; 9] = [16, 20, 24, 32, 40, 48, 64, 128, 256];
/// The colour of the app icon, and what stands in for it in each state.
const BLUE: &str = "#1d4ed8";
const STATES: [(&str, &str); 4] = [("ready", "#1d4ed8"), ("busy", "#b45309"), ("trouble", "#d23232"), ("idle", "#6b7280")];

fn main() {
    let icons = PathBuf::from(env("CARGO_MANIFEST_DIR")).join("../packaging/icons");
    let out = PathBuf::from(env("OUT_DIR"));
    let (app, bar) = (icons.join("joinery-local-ai.svg"), icons.join("joinery-local-ai-menu.svg"));
    for path in [&app, &bar] {
        println!("cargo:rerun-if-changed={}", path.display());
    }
    println!("cargo:rerun-if-changed=../packaging/windows/resource.rs");
    match env("CARGO_CFG_TARGET_OS").as_str() {
        "macos" => write(&out.join("menu.rgba"), &straight(&render(&read(&bar), 36))),
        "windows" => {
            let svg = read(&app);
            assert!(svg.contains(BLUE), "the app icon is not {BLUE}");
            for (state, colour) in STATES {
                write(&out.join(format!("{state}.rgba")), &straight(&render(&svg.replace(BLUE, colour), 32)));
            }
            let images: Vec<(u32, Vec<u8>)> =
                APP_SIZES.iter().map(|&size| (size, render(&svg, size).encode_png().unwrap_or_else(|e| panic!("encoding the {size}px icon: {e}")))).collect();
            write(&out.join("joinery-local-ai.ico"), &resource::ico(&images));
            let res = out.join("joinery-local-ai.res");
            let mut resources = resource::resource_file(&images, &resource::version_info("Joinery Local AI", "joinery-local-ai"));
            resources.extend(manifest());
            write(&res, &resources);
            if env("CARGO_CFG_TARGET_ENV") == "msvc" {
                println!("cargo:rustc-link-arg-bin=joinery-local-ai={}", res.display());
            }
        }
        _ => {}
    }
}

/// What the program tells Windows about itself, as an entry of a resource file:
/// the buttons of today's Windows (common controls 6), sharp letters on a
/// screen that enlarges, and that it asks for no administrator.
fn manifest() -> Vec<u8> {
    let text = r#"<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<assembly xmlns="urn:schemas-microsoft-com:asm.v1" manifestVersion="1.0">
<dependency><dependentAssembly><assemblyIdentity type="win32" name="Microsoft.Windows.Common-Controls" version="6.0.0.0" processorArchitecture="*" publicKeyToken="6595b64144ccf1df" language="*"/></dependentAssembly></dependency>
<trustInfo xmlns="urn:schemas-microsoft-com:asm.v3"><security><requestedPrivileges><requestedExecutionLevel level="asInvoker" uiAccess="false"/></requestedPrivileges></security></trustInfo>
<compatibility xmlns="urn:schemas-microsoft-com:compatibility.v1"><application><supportedOS Id="{8e0f7a12-bfb3-4fe8-b9a5-48fd50a15a9a}"/></application></compatibility>
<application xmlns="urn:schemas-microsoft-com:asm.v3"><windowsSettings>
<dpiAware xmlns="http://schemas.microsoft.com/SMI/2005/WindowsSettings">true/pm</dpiAware>
<dpiAwareness xmlns="http://schemas.microsoft.com/SMI/2016/WindowsSettings">PerMonitorV2</dpiAwareness>
</windowsSettings></application>
</assembly>
"#;
    const RT_MANIFEST: u16 = 24;
    let mut out = Vec::new();
    // The sizes of the data and of this header, then type, name and the rest.
    out.extend((text.len() as u32).to_le_bytes());
    out.extend(32u32.to_le_bytes());
    for word in [0xFFFF, RT_MANIFEST, 0xFFFF, 1, 0, 0, 0x0030, 0x0409, 0, 0, 0, 0] {
        out.extend(word.to_le_bytes());
    }
    out.extend(text.as_bytes());
    out.resize(out.len().next_multiple_of(4), 0);
    out
}

fn env(name: &str) -> String {
    std::env::var(name).unwrap_or_else(|_| panic!("cargo sets {name} for build scripts"))
}

fn read(path: &Path) -> String {
    std::fs::read_to_string(path).unwrap_or_else(|e| panic!("reading {}: {e}", path.display()))
}

fn write(path: &Path, bytes: &[u8]) {
    std::fs::write(path, bytes).unwrap_or_else(|e| panic!("writing {}: {e}", path.display()));
}

fn render(svg: &str, size: u32) -> tiny_skia::Pixmap {
    let tree = usvg::Tree::from_str(svg, &usvg::Options::default()).unwrap_or_else(|e| panic!("parsing an icon: {e}"));
    let mut pixmap = tiny_skia::Pixmap::new(size, size).expect("a non-empty square");
    let scale = size as f32 / tree.size().width().max(tree.size().height());
    resvg::render(&tree, tiny_skia::Transform::from_scale(scale, scale), &mut pixmap.as_mut());
    pixmap
}

fn straight(pixmap: &tiny_skia::Pixmap) -> Vec<u8> {
    pixmap
        .pixels()
        .iter()
        .flat_map(|p| {
            let c = p.demultiply();
            [c.red(), c.green(), c.blue(), c.alpha()]
        })
        .collect()
}
