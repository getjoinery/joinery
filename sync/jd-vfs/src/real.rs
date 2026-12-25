//! The actual filesystem.
//!
//! Everything interesting here is about the two moments where a mistake is
//! unrecoverable: making a file visible, and making one disappear.
//!
//! A file becomes visible by an atomic rename from a spool file, never by
//! writing into place. So there is no instant at which the user can open a
//! half-downloaded document, and a process killed mid-transfer leaves a stray
//! spool file rather than a corrupted one they will discover in six months.
//!
//! A file disappears into the OS trash, never by unlink. The engine is a
//! program that deletes files for a living, and programs that do that get it
//! wrong sometimes; the difference between an incident and a catastrophe is
//! whether the user can get the file back.

use std::fs::{self, File};
use std::io::{BufReader, Read, Seek, SeekFrom, Write};
use std::path::{Path, PathBuf};

use sha2::{Digest, Sha256};

use crate::{DirEntry, EntryKind, Fingerprint, Personality, SpoolFile, Vfs, VfsError, VfsResult};

/// Bytes read per chunk when hashing. Large enough that syscall overhead is
/// noise on a big file, small enough not to matter on a small one.
const HASH_CHUNK: usize = 256 * 1024;

pub struct OsVfs {
    /// The resolved spelling of the root — symlinks followed, and on Windows the
    /// extended-length form. Every filesystem call and every watcher event is
    /// compared against this one spelling, because two spellings of the same
    /// folder is how a watcher ends up silently discarding every event it gets.
    root: PathBuf,
    /// Where spool files live: alongside the state store, outside the synced
    /// tree, but on the same volume as the root wherever possible so a commit
    /// is a rename rather than a copy across filesystems.
    spool_dir: PathBuf,
    personality: Personality,
    /// Supplies the random part of a spool name. Injected so a simulated run
    /// reproduces from its seed.
    next_token: Box<dyn Fn() -> String + Send + Sync>,
}

impl OsVfs {
    /// Open a sync root, asking the volume what kind of filesystem it is.
    ///
    /// The probe is not decoration. Whether this volume can tell `Report.txt`
    /// from `report.txt`, and whether it hands names back in the form they were
    /// written, decide which files can be materialized at all — and neither is
    /// reliably predicted by which operating system is running. A developer's
    /// case-sensitive APFS volume and a stock one are the same OS and different
    /// answers.
    pub fn new(root: PathBuf, spool_dir: PathBuf) -> VfsResult<OsVfs> {
        let root = crate::paths::canonical_root(&root);
        let personality = Personality::probe(&root);
        Self::with_personality(root, spool_dir, personality)
    }

    pub fn with_personality(
        root: PathBuf,
        spool_dir: PathBuf,
        personality: Personality,
    ) -> VfsResult<OsVfs> {
        fs::create_dir_all(&spool_dir).map_err(|e| VfsError::Io {
            path: spool_dir.clone(),
            source: e,
        })?;
        let counter = std::sync::atomic::AtomicU64::new(0);
        Ok(OsVfs {
            root: crate::paths::canonical_root(&root),
            spool_dir,
            personality,
            next_token: Box::new(move || {
                let n = counter.fetch_add(1, std::sync::atomic::Ordering::Relaxed);
                format!("{}-{}", std::process::id(), n)
            }),
        })
    }

    /// The root as everything else must spell it.
    pub fn root_path(&self) -> &Path {
        &self.root
    }

    /// `path` is the sync folder or inside it by names alone (S46). Every path
    /// the engine hands this layer is built down from the root one name at a
    /// time, so one that is not is a name leading out of it, such as a server
    /// folder called `..`. Nothing is read or written there: a write would land
    /// outside the sync folder, and a read could send what it found to the
    /// server. Naming escapes such names first; this holds if one gets past.
    fn in_root(&self, path: &Path) -> VfsResult<()> {
        inside_root(&self.root, path, true)
    }

    /// [`Self::in_root`], and not the sync folder itself: what a rename, a
    /// trash or a landing may touch. None of them is ever right for the root.
    fn below_root(&self, path: &Path) -> VfsResult<()> {
        inside_root(&self.root, path, false)
    }

    /// Clear out spool files left behind by a previous run.
    ///
    /// These are always safe to remove: a spool file only ever becomes a real
    /// file through a rename, so anything still sitting here by definition
    /// never made it, and the transfer that produced it will be re-derived.
    pub fn sweep_spool(&self) -> VfsResult<usize> {
        let mut removed = 0;
        let entries = match fs::read_dir(&self.spool_dir) {
            Ok(e) => e,
            Err(_) => return Ok(0),
        };
        for entry in entries.flatten() {
            let name = entry.file_name().to_string_lossy().to_string();
            if crate::names::is_internal(&name) && fs::remove_file(entry.path()).is_ok() {
                removed += 1;
            }
        }
        Ok(removed)
    }
}

/// A fingerprint as the engine is shown it (`Personality::seen`): on a
/// volume whose ids are only positions, with no id and no birth, so nothing
/// reads one; on one whose births are names, with the index alone.
fn as_seen(fp: Fingerprint, personality: &Personality) -> Fingerprint {
    personality.seen(fp)
}

fn list_dir(
path: &Path,
personality: &Personality,
include_internal: bool,
) -> VfsResult<Vec<DirEntry>> {
    // A file standing at the path is no folder there, which is what the callers
    // ask: said as a failure, a folder swapped for a file reads as one that may
    // still hold what it held.
    let rd = fs::read_dir(path).map_err(|e| {
        if not_there(&e) {
            VfsError::NotFound(path.to_path_buf())
        } else {
            io_err(path, e)
        }
    })?;
    let mut out = Vec::new();
    for entry in rd {
        let entry = entry.map_err(|e| io_err(path, e))?;
        // A spelling invented for a name that is not text names nothing: asked
        // of, it reads as not there, and a folder listed under one ended every
        // pass. Said for what it is, and nothing is asked of it.
        let Some(raw) = entry.file_name().to_str().map(str::to_string) else {
            out.push(DirEntry {
                name: entry.file_name().to_string_lossy().to_string(),
                kind: EntryKind::NameNotText,
                tie_break_id: 0,
                fingerprint: None,
            });
            continue;
        };
        // macOS hands back what it stored, which is decomposed, whatever
        // spelling the file was created with. Left alone, every file with an
        // accent in its name reads as a rename on the very next scan — the
        // engine asks the server for `café.txt`, finds `café.txt` spelled
        // the other way, and pushes the "new" name back. Two devices then
        // rename it at each other forever.
        //
        // Lookups are unaffected: a volume that decomposes also accepts
        // either spelling when asked for a file, so the composed form we
        // hand back opens the same file.
        let name = if personality.decomposes_unicode {
            crate::names::nfc(&raw)
        } else {
            raw
        };
        // The engine's own spool and swap files are not part of the tree --
        // except to `read_dir_all`, whose whole job is to see what this
        // filter hides.
        if !include_internal && crate::names::is_internal(&name) {
            continue;
        }
        // symlink_metadata, not metadata: a symlink must be reported as a
        // symlink rather than silently followed to whatever it points at,
        // which could be outside the root or a loop back into it.
        let md = match entry.path().symlink_metadata() {
            Ok(md) => md,
            // Vanished between the listing and the stat: the rescan catches up.
            Err(e) if not_there(&e) => continue,
            // The name is there and what it is could not be asked: a folder
            // that lists but will not be entered (no execute bit), a path past
            // the system's limit. Left out, everything in such a folder read
            // as deleted and went from the server and every other device.
            Err(e) => return Err(io_err(&entry.path(), e)),
        };
        let kind = if md.file_type().is_symlink() {
            EntryKind::Symlink
        } else if md.is_dir() {
            EntryKind::Directory
        } else if md.is_file() {
            EntryKind::File
        } else {
            EntryKind::Other
        };
        // Beside the fingerprint, never in it: the raw id, only where this
        // volume's ids may break a tie (`Personality::id_tie_break`).
        let tie_break_id = if personality.id_tie_break == crate::personality::IdTieBreak::None {
            0
        } else {
            match kind {
                EntryKind::File => fingerprint_of(&entry.path(), &md).file_id,
                EntryKind::Directory => directory_id_of(&entry.path(), &md),
                _ => 0,
            }
        };
        out.push(DirEntry {
            name,
            kind,
            tie_break_id,
            fingerprint: match kind {
                EntryKind::File => Some(as_seen(fingerprint_of(&entry.path(), &md), personality)),
                EntryKind::Directory => {
                    Some(personality.seen_directory(Fingerprint::of_directory(directory_id_of(&entry.path(), &md), birth_of(&md))))
                }
                _ => None,
            },
        });
    }
    // A stable order so two scans of an unchanged directory produce
    // identical results; readdir order is not guaranteed.
    out.sort_by(|a, b| a.name.cmp(&b.name));
    Ok(out)
}

/// The guard's look at the target, and the one place a test can make it fail.
///
/// The state this seam exists for cannot be produced from outside: every stat
/// failure a test can force on a real filesystem -- an unsearchable parent, a
/// symlink loop, an over-long name -- fails the rename that follows too, so the
/// file survives whether the guard ran or not and the test proves nothing. The
/// dangerous case is the TRANSIENT one, where the stat fails and the rename
/// would then have succeeded, and nothing outside this process can stage it.
///
/// So it is staged from inside, in test builds only. The rest of this codebase
/// injects the filesystem, the network and the clock for exactly this reason;
/// this is the same move at the one layer that reaches the OS directly.
#[cfg(test)]
fn guard_stat(target: &Path) -> std::io::Result<fs::Metadata> {
    if let Some(kind) = tests::take_injected_stat_error() {
        return Err(std::io::Error::new(kind, "injected stat failure"));
    }
    target.symlink_metadata()
}

#[cfg(not(test))]
fn guard_stat(target: &Path) -> std::io::Result<fs::Metadata> {
    target.symlink_metadata()
}

/// Does this stat error mean "nothing is at that path"?
///
/// `NotFound` is the ordinary answer. `NotADirectory` is one too: a component
/// of the path is a file, so nothing can be at the path either, and the
/// create-the-parent step below turns that into an error that names the
/// blocker. Every other error means the question was not answered, which at a
/// gate is a refusal rather than a pass.
fn not_there(e: &std::io::Error) -> bool {
    matches!(
        e.kind(),
        std::io::ErrorKind::NotFound | std::io::ErrorKind::NotADirectory
    )
}

fn io_err(path: &Path, e: std::io::Error) -> VfsError {
    if let Some(refused) = VfsError::refused_by_disk(path, e.kind()) {
        return refused;
    }
    match e.kind() {
        std::io::ErrorKind::NotFound => VfsError::NotFound(path.to_path_buf()),
        std::io::ErrorKind::AlreadyExists => VfsError::AlreadyExists(path.to_path_buf()),
        // ENAMETOOLONG, and on Windows ERROR_INVALID_NAME and
        // ERROR_FILENAME_EXCED_RANGE. EINVAL is not read as one: it says many
        // other things too (a folder moved into itself).
        std::io::ErrorKind::InvalidFilename => VfsError::NameRefused(path.to_path_buf()),
        _ => VfsError::Io {
            path: path.to_path_buf(),
            source: e,
        },
    }
}

/// A spool's failure, as the person meets it. The disk refusing the bytes is
/// said of the file they are for: the spool is the engine's own scratch name,
/// in the engine's own folder, and a notice naming it names nothing the
/// person knows. Every other failure keeps the spool's name, where it is the
/// spool that failed.
fn spool_err(spool: &Path, target: &Path, e: std::io::Error) -> VfsError {
    VfsError::refused_by_disk(target, e.kind()).unwrap_or_else(|| io_err(spool, e))
}

/// Where the other volume of a rename that crossed one starts: of the two
/// folders, the one not on the root's own volume, walked up to the topmost
/// folder inside the root still on that volume -- the mount point, the folder
/// a person can find and act on. The destination folder where that cannot be
/// told.
#[cfg(unix)]
fn volume_boundary(root: &Path, from: &Path, to: &Path) -> PathBuf {
    use std::os::unix::fs::MetadataExt;
    let dev = |p: &Path| fs::metadata(p).ok().map(|m| m.dev());
    let home = dev(root);
    let to_dir = to.parent().unwrap_or(to);
    let from_dir = from.parent().unwrap_or(from);
    let away = [to_dir, from_dir]
        .into_iter()
        .find(|d| dev(d).is_some_and(|v| Some(v) != home))
        .unwrap_or(to_dir);
    let theirs = dev(away);
    let mut top = away.to_path_buf();
    while let Some(up) = top.parent() {
        if up == root || !up.starts_with(root) || dev(up) != theirs {
            break;
        }
        top = up.to_path_buf();
    }
    top
}

/// Does this `/proc/self/mountinfo` text name `path` as a mount point?
#[cfg(any(target_os = "linux", test))]
fn mount_table_names(table: &str, path: &Path) -> bool {
    mount_table_points(table).iter().any(|m| m == path)
}

/// The mount point this `/proc/self/mountinfo` text names at `path` or
/// under it, the one nearest the top.
#[cfg(any(target_os = "linux", test))]
fn mount_table_first_in(table: &str, path: &Path) -> Option<PathBuf> {
    mount_table_points(table).into_iter().filter(|m| m.starts_with(path)).min_by_key(|m| m.components().count())
}

/// The mount points among `points` strictly inside `real` (the path as the
/// mount table names it), spelled under `given` (the path as the caller
/// does), each once, in order.
#[cfg(any(target_os = "linux", target_os = "macos", test))]
fn points_inside(points: impl IntoIterator<Item = PathBuf>, real: &Path, given: &Path) -> Vec<PathBuf> {
    let mut inside: Vec<PathBuf> = points
        .into_iter()
        .filter_map(|m| m.strip_prefix(real).ok().filter(|u| !u.as_os_str().is_empty()).map(|u| given.join(u)))
        .collect();
    inside.sort();
    inside.dedup();
    inside
}

/// What is left of a Windows path `point` below the folder `real`, if it is
/// strictly inside it. Compared name by name and ignoring case: the system
/// keeps a mount point in the spelling it was mounted with, which need not be
/// the folder's own. `canonicalize` answers in the `\\\\?\\` form, which the
/// system's list of mount points does not use.
#[cfg(any(windows, test))]
fn under_folder_named(point: &str, real: &str) -> Option<String> {
    let names = |path: &'_ str| -> Vec<String> {
        let path = path.strip_prefix(r"\\?\").unwrap_or(path);
        path.split('\\').filter(|n| !n.is_empty()).map(str::to_string).collect()
    };
    let (point, real) = (names(point), names(real));
    let same = |a: &String, b: &String| a.to_lowercase() == b.to_lowercase();
    if point.len() <= real.len() || !real.iter().zip(&point).all(|(r, p)| same(r, p)) {
        return None;
    }
    Some(point[real.len()..].join("\\"))
}

/// The names in a Windows `MULTI_SZ`: strings of UTF-16, each ended by a NUL,
/// the list ended by another.
#[cfg(any(windows, test))]
fn multi_sz(wide: &[u16]) -> Vec<String> {
    wide.split(|c| *c == 0)
        .take_while(|name| !name.is_empty())
        .map(String::from_utf16_lossy)
        .collect()
}

/// Every folder and drive letter any volume on this computer is mounted at.
/// `None` where the list cannot be read; a volume that left while it was being
/// read is simply not on it.
#[cfg(windows)]
fn volume_mount_paths() -> Option<Vec<String>> {
    use windows_sys::Win32::Foundation::{
        GetLastError, ERROR_FILE_NOT_FOUND, ERROR_MORE_DATA, ERROR_NO_MORE_FILES, ERROR_PATH_NOT_FOUND,
        INVALID_HANDLE_VALUE,
    };
    use windows_sys::Win32::Storage::FileSystem::{
        FindFirstVolumeW, FindNextVolumeW, FindVolumeClose, GetVolumePathNamesForVolumeNameW,
    };
    const VOLUME_NAME_LEN: u32 = 64;
    let mut volume = [0u16; VOLUME_NAME_LEN as usize];
    // SAFETY: `volume` holds `VOLUME_NAME_LEN` characters, as said.
    let found = unsafe { FindFirstVolumeW(volume.as_mut_ptr(), VOLUME_NAME_LEN) };
    if found == INVALID_HANDLE_VALUE {
        return None;
    }
    let mut paths = Vec::new();
    let finished = loop {
        let mut names = vec![0u16; 1024];
        let read = loop {
            let mut needed = 0u32;
            // SAFETY: `volume` is NUL-terminated by the call that filled it;
            // `names` holds the length said; `needed` outlives the call.
            let ok = unsafe {
                GetVolumePathNamesForVolumeNameW(volume.as_ptr(), names.as_mut_ptr(), names.len() as u32, &mut needed)
            };
            if ok != 0 {
                break true;
            }
            // SAFETY: no precondition.
            match unsafe { GetLastError() } {
                ERROR_MORE_DATA => names = vec![0u16; (needed as usize).max(names.len() * 2)],
                ERROR_FILE_NOT_FOUND | ERROR_PATH_NOT_FOUND => {
                    names[0] = 0;
                    break true;
                }
                _ => break false,
            }
        };
        if !read {
            break false;
        }
        paths.extend(multi_sz(&names));
        // SAFETY: `found` is the open search; `volume` holds the length said.
        if unsafe { FindNextVolumeW(found, volume.as_mut_ptr(), VOLUME_NAME_LEN) } == 0 {
            // SAFETY: no precondition.
            break unsafe { GetLastError() } == ERROR_NO_MORE_FILES;
        }
    };
    // SAFETY: `found` is the open search, closed once.
    unsafe { FindVolumeClose(found) };
    finished.then_some(paths)
}

/// The path as the kernel's mount table names it: every symlink on the way
/// to it followed, as the table never shows one. The path as given where it
/// cannot be read.
#[cfg(target_os = "linux")]
fn real_path(path: &Path) -> PathBuf {
    fs::canonicalize(path).unwrap_or_else(|_| path.to_path_buf())
}

/// Every mount point a `/proc/self/mountinfo` text names: the fifth field of
/// each line, with the kernel's octal escapes (`\040` for a space) read
/// back.
#[cfg(any(target_os = "linux", test))]
fn mount_table_points(table: &str) -> Vec<PathBuf> {
    let unescape = |field: &str| -> String {
        let bytes = field.as_bytes();
        let mut out = Vec::with_capacity(bytes.len());
        let mut i = 0;
        while i < bytes.len() {
            let octal = bytes.get(i + 1..i + 4).filter(|d| bytes[i] == b'\\' && d.iter().all(|c| (b'0'..=b'7').contains(c)));
            match octal {
                Some(d) => {
                    out.push(d.iter().fold(0u8, |n, c| n.wrapping_mul(8).wrapping_add(c - b'0')));
                    i += 4;
                }
                None => {
                    out.push(bytes[i]);
                    i += 1;
                }
            }
        }
        String::from_utf8_lossy(&out).into_owned()
    };
    table.lines().filter_map(|l| l.split(' ').nth(4)).map(|m| PathBuf::from(unescape(m))).collect()
}

/// The first folder at or under `path`, nearest the top, on another device
/// from the folder it is in: where a second disk is mounted. Not entered: a
/// disk mounted inside that one is the same answer.
#[cfg(unix)]
fn device_change_in(path: &Path) -> Option<PathBuf> {
    use std::os::unix::fs::MetadataExt;
    let dev = |p: &Path| fs::symlink_metadata(p).ok().map(|m| m.dev());
    let here = dev(path)?;
    if dev(path.parent()?)? != here {
        return Some(path.to_path_buf());
    }
    let mut todo = std::collections::VecDeque::from([path.to_path_buf()]);
    while let Some(dir) = todo.pop_front() {
        let Ok(children) = fs::read_dir(&dir) else { continue };
        for child in children.flatten() {
            if !child.file_type().is_ok_and(|t| t.is_dir()) {
                continue;
            }
            let at = child.path();
            match dev(&at) {
                Some(d) if d != here => return Some(at),
                Some(_) => todo.push_back(at),
                None => {}
            }
        }
    }
    None
}

/// Windows names no volume a folder is on without a call of its own; the
/// destination folder is named instead.
#[cfg(not(unix))]
fn volume_boundary(_root: &Path, _from: &Path, to: &Path) -> PathBuf {
    to.parent().unwrap_or(to).to_path_buf()
}

#[cfg(unix)]
fn fingerprint_of(_path: &Path, md: &fs::Metadata) -> Fingerprint {
    use std::os::unix::fs::MetadataExt;
    Fingerprint {
        size: md.len(),
        // Nanosecond resolution where the filesystem provides it. On one that
        // does not, the coarse value is what the fingerprint comparison is
        // told to tolerate via Personality::mtime_granularity_ns.
        mtime_ns: (md.mtime() as u64)
            .saturating_mul(1_000_000_000)
            .saturating_add(md.mtime_nsec() as u64),
        file_id: md.ino(),
        birth_ns: birth_of(md),
    }
}

/// The change time a file shows, in ns since the epoch: ctime on Unix, the
/// `ChangeTime` Windows keeps beside its other three. `None` where it cannot
/// be read. Never part of a fingerprint -- a rename or a chmod moves it, and
/// neither is an edit -- and read only beside one, from the same metadata
/// (`Vfs::fingerprint_and_change_time`).
#[cfg(unix)]
pub(crate) fn change_time_of(md: &fs::Metadata) -> Option<u64> {
    use std::os::unix::fs::MetadataExt;
    let secs = u64::try_from(md.ctime()).ok()?;
    let nanos = u64::try_from(md.ctime_nsec()).ok()?;
    Some(secs.saturating_mul(1_000_000_000).saturating_add(nanos))
}

#[cfg(windows)]
pub(crate) fn change_time_of_handle(file: &File) -> Option<u64> {
    use std::os::windows::io::AsRawHandle;
    use windows_sys::Win32::Storage::FileSystem::{FileBasicInfo, GetFileInformationByHandleEx, FILE_BASIC_INFO};
    let mut info: FILE_BASIC_INFO = unsafe { std::mem::zeroed() };
    let ok = unsafe {
        GetFileInformationByHandleEx(
            file.as_raw_handle() as _,
            FileBasicInfo,
            &mut info as *mut _ as *mut _,
            std::mem::size_of::<FILE_BASIC_INFO>() as u32,
        )
    };
    if ok == 0 {
        return None;
    }
    // 100 ns ticks since 1601.
    const EPOCH_DIFF_TICKS: i64 = 116_444_736_000_000_000;
    let ticks = info.ChangeTime.checked_sub(EPOCH_DIFF_TICKS)?;
    u64::try_from(ticks).ok().map(|t| t.saturating_mul(100))
}

/// The change time at a path, not following a link put there.
pub(crate) fn change_time_at(path: &Path) -> Option<u64> {
    #[cfg(unix)]
    {
        change_time_of(&fs::symlink_metadata(path).ok()?)
    }
    #[cfg(windows)]
    {
        let file = open_not_following(path).ok().flatten()?;
        change_time_of_handle(&file)
    }
    #[cfg(not(any(unix, windows)))]
    {
        let _ = path;
        None
    }
}

/// The identity of the file at `path`, read the way the scan reads it.
/// `None` when nothing can be read there.
pub(crate) fn identity_at(path: &Path) -> Option<crate::FileIdentity> {
    let md = fs::symlink_metadata(path).ok()?;
    Some(fingerprint_of(path, &md).identity())
}

/// Is this a volume whose 64-bit file index cannot be trusted to name one
/// file? ReFS (and so a Windows 11 Dev Drive) numbers files with 128 bits, and
/// the index `file_index` reads is not guaranteed to tell two of them apart.
/// And any remote volume: a share reports whatever filesystem name its server
/// chooses (Samba answers "NTFS" by default) and hands Windows whatever its
/// server numbers files by -- an inode that a deleted file frees for the next
/// one -- while a Windows server's share tunnels its births like local NTFS.
/// Neither the number nor the birth can be asked about from here, so a share
/// is weak (`specs/drive_file_identity.md` lists network shares among the
/// weak volumes).
#[cfg(windows)]
pub(crate) fn ids_not_unique_on_this_volume(dir: &Path) -> bool {
    // Unanswered is not an answer that trusts the ids.
    volume_is_remote(dir) || volume_filesystem_name(dir).is_none_or(|n| n.eq_ignore_ascii_case("ReFS"))
}

/// Is the volume holding `dir` anything but a local disk? Only a positive
/// local answer from `GetDriveTypeW` counts as local: fixed, removable or a
/// RAM disk. A share (`DRIVE_REMOTE`, for a mapped drive and a UNC path
/// alike), a CD, a root the call cannot name, or no answer at all reads as
/// remote, so a spelling the API cannot answer is weak rather than strong.
#[cfg(windows)]
fn volume_is_remote(dir: &Path) -> bool {
    // GetDriveTypeW's answers (Win32::System::WindowsProgramming, a feature
    // this crate does not otherwise need).
    const DRIVE_REMOVABLE: u32 = 2;
    const DRIVE_FIXED: u32 = 3;
    const DRIVE_RAMDISK: u32 = 6;
    !drive_type_of(dir).is_some_and(|t| matches!(t, DRIVE_REMOVABLE | DRIVE_FIXED | DRIVE_RAMDISK))
}

/// `GetDriveTypeW`'s raw answer for the volume holding `dir`, found with
/// `GetVolumePathNameW`; `None` when the volume path cannot be found.
#[cfg(windows)]
pub(crate) fn drive_type_of(dir: &Path) -> Option<u32> {
    use std::os::windows::ffi::OsStrExt;
    use windows_sys::Win32::Storage::FileSystem::{GetDriveTypeW, GetVolumePathNameW};
    let wide: Vec<u16> = dir.as_os_str().encode_wide().chain(std::iter::once(0)).collect();
    let mut root = [0u16; 1024];
    // SAFETY: both buffers are NUL-terminated or sized as passed.
    let ok = unsafe { GetVolumePathNameW(wide.as_ptr(), root.as_mut_ptr(), root.len() as u32) };
    if ok == 0 {
        return None;
    }
    // SAFETY: `root` holds the NUL-terminated volume path just written.
    Some(unsafe { GetDriveTypeW(root.as_ptr()) })
}

/// Is this a FAT or exFAT volume, whose file ids say where a file sits rather
/// than which file it is? Named by the filesystem type, because on Linux and
/// macOS the rename probe cannot see it (`specs/drive_weak_volume_identity.md`,
/// F1: Windows moves the id with the directory entry, macOS FAT32 with the
/// first data cluster, Linux and macOS exFAT with the mount).
#[cfg(windows)]
pub(crate) fn ids_are_positions_on_this_volume(dir: &Path) -> bool {
    volume_filesystem_name(dir).is_some_and(|n| {
        ["FAT", "FAT32", "exFAT"].iter().any(|fat| n.eq_ignore_ascii_case(fat))
    })
}

#[cfg(target_os = "linux")]
pub(crate) fn ids_are_positions_on_this_volume(dir: &Path) -> bool {
    use std::os::unix::ffi::OsStrExt;
    const MSDOS_SUPER_MAGIC: i64 = 0x4d44;
    const EXFAT_SUPER_MAGIC: i64 = 0x2011_bab0;
    let Ok(c) = std::ffi::CString::new(dir.as_os_str().as_bytes()) else {
        return false;
    };
    let mut st: libc::statfs = unsafe { std::mem::zeroed() };
    // SAFETY: a NUL-terminated path and a zeroed struct of the right type.
    if unsafe { libc::statfs(c.as_ptr(), &mut st) } != 0 {
        return false;
    }
    matches!(st.f_type as i64, MSDOS_SUPER_MAGIC | EXFAT_SUPER_MAGIC)
}

#[cfg(target_os = "macos")]
pub(crate) fn ids_are_positions_on_this_volume(dir: &Path) -> bool {
    use std::os::unix::ffi::OsStrExt;
    let Ok(c) = std::ffi::CString::new(dir.as_os_str().as_bytes()) else {
        return false;
    };
    let mut st: libc::statfs = unsafe { std::mem::zeroed() };
    // SAFETY: a NUL-terminated path and a zeroed struct of the right type.
    if unsafe { libc::statfs(c.as_ptr(), &mut st) } != 0 {
        return false;
    }
    // SAFETY: the kernel NUL-terminates the type name inside the array.
    let name = unsafe { std::ffi::CStr::from_ptr(st.f_fstypename.as_ptr()) };
    matches!(name.to_bytes(), b"msdos" | b"exfat")
}

#[cfg(all(unix, not(any(target_os = "linux", target_os = "macos"))))]
pub(crate) fn ids_are_positions_on_this_volume(_dir: &Path) -> bool {
    false
}

/// Is `dir` on a FAT or exFAT drive (a USB stick, a memory card, many external
/// drives)? Asked of `dir`, or of the nearest folder above it that exists, so a
/// sync folder about to be made is judged by the drive it will be made on.
/// Joinery Drive does not sync on these drives: their file ids say where a file
/// sits rather than which file it is, so a rename or a move cannot be told from
/// a delete and a new file.
pub fn on_fat_or_exfat(dir: &Path) -> bool {
    dir.ancestors()
        .find(|p| p.exists())
        .is_some_and(ids_are_positions_on_this_volume)
}

/// How far this FAT or exFAT volume's ids hold still (F1): Windows ids are a
/// directory entry's position and move on a rename; Linux FAT and exFAT ids
/// hold for one mount; macOS FAT32 ids are a file's first data cluster and
/// survive renames and remounts, while macOS exFAT ids hold for one mount.
#[cfg(windows)]
pub(crate) fn id_tie_break_on_this_volume(_dir: &Path) -> crate::personality::IdTieBreak {
    crate::personality::IdTieBreak::None
}

#[cfg(target_os = "linux")]
pub(crate) fn id_tie_break_on_this_volume(dir: &Path) -> crate::personality::IdTieBreak {
    if ids_are_positions_on_this_volume(dir) {
        crate::personality::IdTieBreak::MountSession
    } else {
        crate::personality::IdTieBreak::None
    }
}

#[cfg(target_os = "macos")]
pub(crate) fn id_tie_break_on_this_volume(dir: &Path) -> crate::personality::IdTieBreak {
    use std::os::unix::ffi::OsStrExt;
    let Ok(c) = std::ffi::CString::new(dir.as_os_str().as_bytes()) else {
        return crate::personality::IdTieBreak::None;
    };
    let mut st: libc::statfs = unsafe { std::mem::zeroed() };
    // SAFETY: a NUL-terminated path and a zeroed struct of the right type.
    if unsafe { libc::statfs(c.as_ptr(), &mut st) } != 0 {
        return crate::personality::IdTieBreak::None;
    }
    // SAFETY: the kernel NUL-terminates the type name inside the array.
    let name = unsafe { std::ffi::CStr::from_ptr(st.f_fstypename.as_ptr()) };
    match name.to_bytes() {
        b"msdos" => crate::personality::IdTieBreak::Durable,
        b"exfat" => crate::personality::IdTieBreak::MountSession,
        _ => crate::personality::IdTieBreak::None,
    }
}

#[cfg(all(unix, not(any(target_os = "linux", target_os = "macos"))))]
pub(crate) fn id_tie_break_on_this_volume(_dir: &Path) -> crate::personality::IdTieBreak {
    crate::personality::IdTieBreak::None
}

/// Do this FAT or exFAT volume's directories keep their ids (F5)? On macOS,
/// for FAT32 and exFAT alike: a directory's id is its first cluster, measured
/// on macOS 15 to survive a rename, a move, growth and a remount, while a new
/// directory at a name another left gets a new one. Linux renumbers every
/// directory at a mount, as it does every file, and Windows numbers one by its
/// entry's position.
#[cfg(target_os = "macos")]
pub(crate) fn fat_directories_hold_on_this_volume(dir: &Path) -> bool {
    ids_are_positions_on_this_volume(dir)
}

#[cfg(not(target_os = "macos"))]
pub(crate) fn fat_directories_hold_on_this_volume(_dir: &Path) -> bool {
    false
}

/// The filesystem's name for the volume holding `dir`, or None unanswered.
#[cfg(windows)]
fn volume_filesystem_name(dir: &Path) -> Option<String> {
    use std::os::windows::fs::OpenOptionsExt;
    use std::os::windows::io::AsRawHandle;
    use windows_sys::Win32::Storage::FileSystem::{
        GetVolumeInformationByHandleW, FILE_FLAG_BACKUP_SEMANTICS, FILE_READ_ATTRIBUTES,
        FILE_SHARE_DELETE, FILE_SHARE_READ, FILE_SHARE_WRITE,
    };
    let Ok(handle) = fs::OpenOptions::new()
        .access_mode(FILE_READ_ATTRIBUTES)
        .share_mode(FILE_SHARE_READ | FILE_SHARE_WRITE | FILE_SHARE_DELETE)
        .custom_flags(FILE_FLAG_BACKUP_SEMANTICS)
        .open(dir)
    else {
        return None;
    };
    let mut name = [0u16; 64];
    // SAFETY: the handle is live for the call and the buffer's length is the
    // one passed; every other out-parameter is optional and passed null.
    let ok = unsafe {
        GetVolumeInformationByHandleW(
            handle.as_raw_handle() as _,
            std::ptr::null_mut(),
            0,
            std::ptr::null_mut(),
            std::ptr::null_mut(),
            std::ptr::null_mut(),
            name.as_mut_ptr(),
            name.len() as u32,
        )
    };
    if ok == 0 {
        return None;
    }
    let end = name.iter().position(|c| *c == 0).unwrap_or(name.len());
    Some(String::from_utf16_lossy(&name[..end]))
}

/// Is a creation time on this volume a property of the name
/// (`Personality::births_are_names`)? NTFS under Windows tunnels it; named by
/// the filesystem's name. Unanswered reads as yes: the index alone is the
/// reading that a tunnelled birth cannot mislead (and an unanswered volume's
/// ids are not trusted anyway, `ids_not_unique_on_this_volume`).
#[cfg(windows)]
pub(crate) fn births_are_names_on_this_volume(dir: &Path) -> bool {
    volume_filesystem_name(dir).is_none_or(|n| n.eq_ignore_ascii_case("NTFS"))
}

/// Tunnelling is done by the Windows kernel, not stored on the disk: an NTFS
/// volume mounted elsewhere keeps births with their files.
#[cfg(not(windows))]
pub(crate) fn births_are_names_on_this_volume(_dir: &Path) -> bool {
    false
}

/// Unix volumes number files with an inode, unique on the volume.
#[cfg(unix)]
pub(crate) fn ids_not_unique_on_this_volume(_dir: &Path) -> bool {
    false
}

/// When the file came into existence, or 0 where the volume does not say.
///
/// `st_birthtime` on macOS, the creation time on Windows, `statx`'s btime on
/// Linux (ext4, btrfs, xfs v5; the standard library asks `statx` for it).
/// Unlike an mtime, no Linux call can set it; macOS and Windows can, and
/// their file ids do not recycle, so a copied birth never meets its old
/// number (`specs/drive_file_identity.md`, the platform table).
fn birth_of(md: &fs::Metadata) -> u64 {
    md.created()
        .ok()
        .and_then(|t| t.duration_since(std::time::UNIX_EPOCH).ok())
        .map(|d| u64::try_from(d.as_nanos()).unwrap_or(u64::MAX))
        .unwrap_or(0)
}

/// A directory's identity: its inode. The same thing a file's is, read the
/// same way; only the callers differ.
#[cfg(unix)]
fn directory_id_of(_path: &Path, md: &fs::Metadata) -> u64 {
    use std::os::unix::fs::MetadataExt;
    md.ino()
}

/// A directory's identity on Windows: its file index, through a handle opened
/// with `FILE_FLAG_BACKUP_SEMANTICS` (`file_index` already asks for it, since
/// without it a directory cannot be opened at all). 0 when the handle would
/// not open, which reads as "unknown" everywhere, never as a match.
#[cfg(windows)]
fn directory_id_of(path: &Path, _md: &fs::Metadata) -> u64 {
    file_index(path).unwrap_or(0)
}

/// The Windows equivalent of an inode: the volume's file index.
///
/// It has to come from an *opened handle* — `fs::metadata` will not report it —
/// so this opens one with `FILE_READ_ATTRIBUTES` and full sharing. Both details
/// matter: asking for read access would fail on a file another program holds
/// exclusively (which on Windows is most files most of the time), and a
/// stricter share mode would make the sync client itself the reason somebody's
/// save fails.
///
/// The alternative, standing in with the creation time, is wrong in the way that
/// costs data: Windows *preserves* creation time across a move, and worse,
/// copies it onto a file restored from a backup — so two unrelated files
/// routinely share one, and the pairing logic would call them the same file.
#[cfg(windows)]
fn file_index(path: &Path) -> Option<u64> {
    use std::os::windows::fs::OpenOptionsExt;
    use windows_sys::Win32::Storage::FileSystem::{
        FILE_FLAG_BACKUP_SEMANTICS, FILE_READ_ATTRIBUTES, FILE_SHARE_DELETE, FILE_SHARE_READ,
        FILE_SHARE_WRITE,
    };

    let file = fs::OpenOptions::new()
        .access_mode(FILE_READ_ATTRIBUTES)
        .share_mode(FILE_SHARE_READ | FILE_SHARE_WRITE | FILE_SHARE_DELETE)
        // Without this a directory cannot be opened at all.
        .custom_flags(FILE_FLAG_BACKUP_SEMANTICS)
        .open(path)
        .ok()?;
    index_of_handle(&file)
}

/// The file index of the file an open handle reads.
#[cfg(windows)]
fn index_of_handle(file: &File) -> Option<u64> {
    use std::os::windows::io::AsRawHandle;
    use windows_sys::Win32::Storage::FileSystem::{GetFileInformationByHandle, BY_HANDLE_FILE_INFORMATION};

    // SAFETY: the handle is live for the duration of the call, and the struct is
    // plain old data the API fills in.
    unsafe {
        let mut info: BY_HANDLE_FILE_INFORMATION = std::mem::zeroed();
        if GetFileInformationByHandle(file.as_raw_handle() as _, &mut info) == 0 {
            return None;
        }
        Some(((info.nFileIndexHigh as u64) << 32) | info.nFileIndexLow as u64)
    }
}

/// A file's modification time in nanoseconds since the Unix epoch, as every
/// platform's fingerprint carries it. Windows keeps 100-nanosecond ticks since
/// 1601; read raw, that number is not a date anywhere else, and it does not fit
/// the signed 64 bits the hash cache stores it in, where it wrapped negative
/// and the cache's same-tick guard (`Store::cached_hash`) always passed. As
/// seconds since 1970 it is the date the file carries to other devices
/// (`jd_proto::mtime`). 0 for a time before 1970, which reads as unknown.
#[cfg(windows)]
fn modified_ns(md: &fs::Metadata) -> u64 {
    md.modified()
        .ok()
        .and_then(|t| t.duration_since(std::time::UNIX_EPOCH).ok())
        .map(|d| u64::try_from(d.as_nanos()).unwrap_or(u64::MAX))
        .unwrap_or(0)
}

#[cfg(windows)]
fn fingerprint_of(path: &Path, md: &fs::Metadata) -> Fingerprint {
    Fingerprint {
        size: md.len(),
        mtime_ns: modified_ns(md),
        // Zero when the handle could not be opened. That reads as "identity
        // unknown", which the fingerprint comparison treats as changed — the
        // safe direction: it costs a hash, where a wrong identity costs a file.
        file_id: file_index(path).unwrap_or(0),
        birth_ns: birth_of(md),
    }
}

/// Open the file at `path` for reading without following a link: `None` when
/// a symlink stands there. Whatever is put at the path between a check and
/// this open, the handle is never the target of a link the user did not
/// sync (reset B12). Non-blocking as well, so that a FIFO put there is
/// opened and turned away rather than waited on for a writer; a regular
/// file reads the same either way.
#[cfg(unix)]
fn open_not_following(path: &Path) -> std::io::Result<Option<File>> {
    use std::os::unix::fs::OpenOptionsExt;
    match fs::OpenOptions::new()
        .read(true)
        .custom_flags(libc::O_NOFOLLOW | libc::O_NONBLOCK)
        .open(path)
    {
        Ok(f) => Ok(Some(f)),
        Err(e) if e.raw_os_error() == Some(libc::ELOOP) => Ok(None),
        Err(e) => Err(e),
    }
}

/// The same on Windows: opened as the reparse point itself, a link is seen
/// for what it is and refused. Any other reparse point (a deduplicated file,
/// a cloud placeholder) keeps its bytes behind the filter that owns it, and
/// read as the reparse point it would give the wrong ones: that file is
/// opened the ordinary way and kept only if it is the same file.
#[cfg(windows)]
fn open_not_following(path: &Path) -> std::io::Result<Option<File>> {
    use std::os::windows::fs::{MetadataExt, OpenOptionsExt};
    use windows_sys::Win32::Storage::FileSystem::{FILE_ATTRIBUTE_REPARSE_POINT, FILE_FLAG_OPEN_REPARSE_POINT};
    let itself = fs::OpenOptions::new()
        .read(true)
        .custom_flags(FILE_FLAG_OPEN_REPARSE_POINT)
        .open(path)?;
    let md = itself.metadata()?;
    if md.file_type().is_symlink() || !md.is_file() {
        return Ok(None);
    }
    if md.file_attributes() & FILE_ATTRIBUTE_REPARSE_POINT == 0 {
        return Ok(Some(itself));
    }
    let file = File::open(path)?;
    match (index_of_handle(&itself), index_of_handle(&file)) {
        (Some(a), Some(b)) if a == b => Ok(Some(file)),
        _ => Ok(None),
    }
}

/// The fingerprint of the file an open handle reads, whatever its path names
/// by now: the same fields `fingerprint_of` reads, taken from the handle.
#[cfg(unix)]
fn fingerprint_of_handle(_file: &File, md: &fs::Metadata) -> Fingerprint {
    fingerprint_of(Path::new(""), md)
}

#[cfg(windows)]
fn fingerprint_of_handle(file: &File, md: &fs::Metadata) -> Fingerprint {
    Fingerprint {
        size: md.len(),
        mtime_ns: modified_ns(md),
        file_id: index_of_handle(file).unwrap_or(0),
        birth_ns: birth_of(md),
    }
}

impl Vfs for OsVfs {
    fn personality(&self) -> Personality {
        self.personality
    }

    fn root(&self) -> Option<PathBuf> {
        // An unmounted volume or a folder the user moved: the engine must read
        // this as "pause", never as "every file was deleted". Returning None is
        // what stops an unplugged drive from propagating as a mass delete.
        if self.root.is_dir() {
            Some(self.root.clone())
        } else {
            None
        }
    }

    fn read_dir(&self, path: &Path) -> VfsResult<Vec<DirEntry>> {
        self.in_root(path)?;
        list_dir(path, &self.personality, false)
    }

    fn read_dir_all(&self, path: &Path) -> VfsResult<Vec<DirEntry>> {
        self.in_root(path)?;
        list_dir(path, &self.personality, true)
    }

    fn fingerprint(&self, path: &Path) -> VfsResult<Option<Fingerprint>> {
        self.in_root(path)?;
        match path.symlink_metadata() {
            Ok(md) if md.is_file() => Ok(Some(as_seen(fingerprint_of(path, &md), &self.personality))),
            Ok(_) => Ok(None),
            Err(e) if e.kind() == std::io::ErrorKind::NotFound => Ok(None),
            Err(e) => Err(io_err(path, e)),
        }
    }

    fn fingerprint_and_change_time(&self, path: &Path) -> VfsResult<Option<(Fingerprint, u64)>> {
        self.in_root(path)?;
        match path.symlink_metadata() {
            Ok(md) if md.is_file() => {
                // Read only where it decides something, and from the metadata
                // the fingerprint is read from. Never on Windows: births are
                // names on every volume there, which tells nothing by it.
                #[cfg(unix)]
                let change_ns = if self.personality.tells_saves_from_swaps() { change_time_of(&md).unwrap_or(0) } else { 0 };
                #[cfg(not(unix))]
                let change_ns = 0;
                Ok(Some((as_seen(fingerprint_of(path, &md), &self.personality), change_ns)))
            }
            Ok(_) => Ok(None),
            Err(e) if e.kind() == std::io::ErrorKind::NotFound => Ok(None),
            Err(e) => Err(io_err(path, e)),
        }
    }

    fn directory_id(&self, path: &Path) -> VfsResult<Option<u64>> {
        self.in_root(path)?;
        match path.symlink_metadata() {
            // symlink_metadata, so a symlink to a directory is not a directory
            // here, exactly as it is not one in a listing.
            Ok(md) if md.is_dir() && !md.file_type().is_symlink() => {
                Ok(Some(if self.personality.positional_file_ids { 0 } else { directory_id_of(path, &md) }))
            }
            Ok(_) => Ok(None),
            Err(e) if not_there(&e) => Ok(None),
            Err(e) => Err(io_err(path, e)),
        }
    }

    fn directory_identity(&self, path: &Path) -> VfsResult<Option<crate::FileIdentity>> {
        self.in_root(path)?;
        directory_identity_at(path, &self.personality)
    }

    fn tie_break_id(&self, path: &Path) -> VfsResult<u64> {
        self.in_root(path)?;
        if self.personality.id_tie_break == crate::personality::IdTieBreak::None {
            return Ok(0);
        }
        match path.symlink_metadata() {
            Ok(md) if md.file_type().is_symlink() => Ok(0),
            Ok(md) if md.is_dir() => Ok(directory_id_of(path, &md)),
            Ok(md) if md.is_file() => Ok(fingerprint_of(path, &md).file_id),
            Ok(_) => Ok(0),
            Err(e) if not_there(&e) => Ok(0),
            Err(e) => Err(io_err(path, e)),
        }
    }

    fn hash(&self, path: &Path) -> VfsResult<String> {
        self.in_root(path)?;
        let file = File::open(path).map_err(|e| io_err(path, e))?;
        let mut reader = BufReader::new(file);
        let mut hasher = Sha256::new();
        let mut buf = vec![0u8; HASH_CHUNK];
        loop {
            let n = reader.read(&mut buf).map_err(|e| io_err(path, e))?;
            if n == 0 {
                break;
            }
            hasher.update(&buf[..n]);
        }
        Ok(format!("{:x}", hasher.finalize()))
    }

    fn create_dir(&self, path: &Path) -> VfsResult<()> {
        self.below_root(path)?;
        folder_on_disk(path)?;
        match fs::create_dir(as_written(path, &self.personality)) {
            Ok(()) => Ok(()),
            Err(e) if e.kind() == std::io::ErrorKind::AlreadyExists && path.is_dir() => Ok(()),
            Err(e) => Err(io_err(path, e)),
        }
    }

    #[cfg(unix)]
    fn crosses_a_disk(&self, from: &Path, to: &Path) -> Option<PathBuf> {
        use std::os::unix::fs::MetadataExt;
        let dev = |p: &Path| fs::metadata(p.parent()?).ok().map(|m| m.dev());
        match (dev(from), dev(to)) {
            (Some(here), Some(there)) if here != there => Some(volume_boundary(&self.root, from, to)),
            _ => None,
        }
    }

    /// A mount point is a folder the kernel's mount table names. Not a folder
    /// on another device from its parent: a btrfs subvolume is that and
    /// renames like any folder, and a bind mount of the same filesystem is a
    /// mount point and is not that. Without the table, the device is asked.
    #[cfg(target_os = "linux")]
    fn is_a_fixed_mount_point(&self, path: &Path) -> bool {
        use std::os::unix::fs::MetadataExt;
        if !fs::symlink_metadata(path).is_ok_and(|m| m.is_dir()) {
            return false;
        }
        if let Ok(table) = fs::read_to_string("/proc/self/mountinfo") {
            return mount_table_names(&table, &real_path(path));
        }
        let dev = |p: &Path| fs::symlink_metadata(p).ok().map(|m| m.dev());
        match (dev(path), path.parent().and_then(dev)) {
            (Some(here), Some(above)) => here != above,
            _ => false,
        }
    }

    /// Linux: the kernel's mount table, as for a fixed mount point. Elsewhere
    /// on unix, and without the table: a folder on another device from the
    /// one it is in, found walking down.
    #[cfg(unix)]
    fn disk_mounted_in(&self, path: &Path) -> Option<PathBuf> {
        if !fs::symlink_metadata(path).is_ok_and(|m| m.is_dir()) {
            return None;
        }
        #[cfg(target_os = "linux")]
        if let Ok(table) = fs::read_to_string("/proc/self/mountinfo") {
            let real = real_path(path);
            return mount_table_first_in(&table, &real).map(|m| match m.strip_prefix(&real) {
                Ok(under) if !under.as_os_str().is_empty() => path.join(under),
                _ => path.to_path_buf(),
            });
        }
        device_change_in(path)
    }

    /// The kernel's mount table, read once.
    #[cfg(target_os = "linux")]
    fn disks_mounted_inside(&self, path: &Path) -> Option<Vec<PathBuf>> {
        let table = fs::read_to_string("/proc/self/mountinfo").ok()?;
        Some(points_inside(mount_table_points(&table), &real_path(path), path))
    }

    /// The system's list of mounted file systems (`getmntinfo`), read once.
    /// A folder in the Data volume is named in it by its path there as well
    /// as by the path the user sees, so both are asked.
    #[cfg(target_os = "macos")]
    fn disks_mounted_inside(&self, path: &Path) -> Option<Vec<PathBuf>> {
        use std::os::unix::ffi::OsStrExt;
        let mut list: *mut libc::statfs = std::ptr::null_mut();
        // SAFETY: getmntinfo points `list` at its own buffer of `n` entries,
        // which stays valid until the next call on this thread; it is read
        // before anything else runs here.
        let n = unsafe { libc::getmntinfo(&mut list, libc::MNT_NOWAIT) };
        if n <= 0 || list.is_null() {
            return None;
        }
        // SAFETY: `n` entries at `list`, as getmntinfo said.
        let entries = unsafe { std::slice::from_raw_parts(list, n as usize) };
        let points: Vec<PathBuf> = entries
            .iter()
            .map(|e| {
                // SAFETY: the kernel NUL-terminates the name inside the array.
                let name = unsafe { std::ffi::CStr::from_ptr(e.f_mntonname.as_ptr()) };
                PathBuf::from(std::ffi::OsStr::from_bytes(name.to_bytes()))
            })
            .collect();
        let real = fs::canonicalize(path).unwrap_or_else(|_| path.to_path_buf());
        let mut inside = points_inside(points.iter().cloned(), &real, path);
        inside.extend(points_inside(points, &Path::new("/System/Volumes/Data").join(real.strip_prefix("/").unwrap_or(&real)), path));
        inside.sort();
        inside.dedup();
        Some(inside)
    }

    /// The system's list of volumes and the folders each is mounted at, read
    /// once. A drive letter is one of those names, and never inside a folder.
    #[cfg(windows)]
    fn disks_mounted_inside(&self, path: &Path) -> Option<Vec<PathBuf>> {
        let real = fs::canonicalize(path).unwrap_or_else(|_| path.to_path_buf());
        let real = real.to_string_lossy();
        let mut inside: Vec<PathBuf> = volume_mount_paths()?
            .iter()
            .filter_map(|m| under_folder_named(m, &real))
            .map(|under| path.join(under))
            .collect();
        inside.sort();
        inside.dedup();
        Some(inside)
    }

    fn rename(&self, from: &Path, to: &Path) -> VfsResult<()> {
        self.below_root(from)?;
        self.below_root(to)?;
        folder_on_disk(to)?;
        let to = as_written(to, &self.personality);
        rename_as_stored(from, &to, &self.personality, |from, to| fs::rename(from, to)).map_err(|e| {
            if e.kind() == std::io::ErrorKind::CrossesDevices {
                return VfsError::OtherVolume {
                    from: from.to_path_buf(),
                    to: to.clone(),
                    mount: volume_boundary(&self.root, from, &to),
                };
            }
            // A rename refuses a folder a disk is mounted at, there or in
            // the way at the destination, with `EBUSY` and nothing else.
            #[cfg(unix)]
            if e.kind() == std::io::ErrorKind::ResourceBusy {
                return VfsError::MountPoint { from: from.to_path_buf(), to: to.clone() };
            }
            io_err(from, e)
        })
    }

    fn trash(&self, path: &Path) -> VfsResult<()> {
        self.below_root(path)?;
        if !path.exists() {
            // Already gone. The desired state holds, so this is success — a
            // retry after a crash must not fail on its own prior success.
            return Ok(());
        }
        // The recycle bin is a shell API, and the shell does not understand
        // extended-length paths — handed one it reports a path that does not
        // exist. Everywhere else this is a no-op.
        let shell_path = crate::paths::strip_verbatim(path);
        let trashed = trash_context().delete(&shell_path);
        // macOS's file manager asks the disk for the item by its decomposed
        // spelling, and a FAT disk there moves an item, which is what a trash
        // is, only by the spelling its name was made with. A file made with
        // a composed name, as every file this engine downloads there is, was
        // never trashed, and the folder it stood in never left (the FAT soak
        // line's first run). Where the disk lists every name decomposed
        // anyway, the spelling it keeps is seen by nothing but a rename, so
        // the name is respelled decomposed and the trash asked once more.
        #[cfg(target_os = "macos")]
        let trashed = match (trashed, decomposed(path)) {
            (Err(_), Some(respelled)) if self.personality.decomposes_unicode && path.exists() => {
                rename_as_stored(path, &respelled, &self.personality, |from, to| fs::rename(from, to))
                    .map_err(|e| io_err(path, e))?;
                trash_context().delete(crate::paths::strip_verbatim(&respelled))
            }
            (trashed, _) => trashed,
        };
        trashed.map_err(|e| VfsError::Io {
            path: path.to_path_buf(),
            source: std::io::Error::other(e.to_string()),
        })
    }

    fn spool(&self, target: &Path, op: i64) -> VfsResult<Box<dyn SpoolFile>> {
        self.below_root(target)?;
        // The op in the name ties a spool a crash left behind to the download
        // that opened it.
        let name = format!(".jd-tmp-op{op}-{}", (self.next_token)());
        let path = self.spool_dir.join(name);
        let folder = target
            .parent()
            .ok_or_else(|| io_err(target, std::io::Error::other("a download target with no folder")))?;
        folder_on_disk(target)?;
        let Some(folder_at_open) = directory_identity_at(folder, &self.personality)? else {
            return Err(VfsError::NoFolder(folder.to_path_buf()));
        };
        // A full disk is said of the file: it is the same disk, and the file
        // is what the person waits for. A permission refused here is the
        // state folder's, where the spool is made, and is said of it: named
        // as the file, it sent the person to the wrong folder.
        let file = File::create(&path).map_err(|e| match e.kind() {
            std::io::ErrorKind::PermissionDenied | std::io::ErrorKind::ReadOnlyFilesystem => io_err(&path, e),
            _ => spool_err(&path, target, e),
        })?;
        Ok(Box::new(OsSpoolFile {
            file: Some(file),
            path,
            root: self.root.clone(),
            personality: self.personality,
            target: target.to_path_buf(),
            folder_at_open,
            op,
            modified: None,
            rename: |from, to| fs::rename(from, to),
            after_copy: |_| {},
        }))
    }

    fn open_read(&self, path: &Path) -> VfsResult<Box<dyn crate::ReadSeek>> {
        self.in_root(path)?;
        let f = File::open(path).map_err(|e| io_err(path, e))?;
        Ok(Box::new(BufReader::new(f)))
    }

    fn open_file(&self, path: &Path) -> VfsResult<Option<(Box<dyn crate::ReadSeek>, Fingerprint)>> {
        self.in_root(path)?;
        // A symlink is not a file here, exactly as `fingerprint` says. Asked
        // of the path first, so that nothing else is opened at all; the open
        // itself then refuses a link put there since (`open_not_following`).
        match path.symlink_metadata() {
            Ok(md) if md.is_file() => {}
            Ok(_) => return Ok(None),
            Err(e) if e.kind() == std::io::ErrorKind::NotFound => return Ok(None),
            Err(e) => return Err(io_err(path, e)),
        }
        let file = match open_not_following(path) {
            Ok(Some(f)) => f,
            Ok(None) => return Ok(None),
            Err(e) if e.kind() == std::io::ErrorKind::NotFound => return Ok(None),
            Err(e) => return Err(io_err(path, e)),
        };
        // Of the handle: whatever has taken the path since it opened, this
        // is the file it reads.
        let md = file.metadata().map_err(|e| io_err(path, e))?;
        if !md.is_file() {
            return Ok(None);
        }
        let fingerprint = as_seen(fingerprint_of_handle(&file, &md), &self.personality);
        Ok(Some((Box::new(BufReader::new(file)), fingerprint)))
    }

    fn scratch(&self) -> VfsResult<Box<dyn crate::ScratchFile>> {
        // Same directory and the same name prefix as spool files, so the
        // startup sweep that clears interrupted spools clears these too. A
        // scratch file left behind by a killed process is exactly the same
        // problem and deserves exactly the same broom.
        let name = format!(".jd-tmp-{}", (self.next_token)());
        let path = self.spool_dir.join(name);
        // Readable as well as writable: `finish` hands this same handle back
        // to be read from the start, and a handle opened only to write
        // refuses every read (EBADF on Unix, access denied on Windows).
        let file = File::options()
            .read(true)
            .write(true)
            .create_new(true)
            .open(&path)
            .map_err(|e| io_err(&path, e))?;
        Ok(Box::new(OsScratchFile {
            file: Some(file),
            path,
        }))
    }
}

struct OsScratchFile {
    file: Option<File>,
    path: PathBuf,
}

/// Owns the scratch file for as long as anyone is reading it, and removes it on
/// drop. Deleting at `finish()` instead would work on Unix and leave the file
/// behind on Windows, where an open file cannot be unlinked.
struct OsScratchReader {
    file: File,
    path: PathBuf,
}

impl Write for OsScratchFile {
    fn write(&mut self, buf: &[u8]) -> std::io::Result<usize> {
        match self.file.as_mut() {
            Some(f) => f.write(buf),
            None => Err(std::io::Error::other("scratch file already finished")),
        }
    }
    fn flush(&mut self) -> std::io::Result<()> {
        match self.file.as_mut() {
            Some(f) => f.flush(),
            None => Ok(()),
        }
    }
}

impl Drop for OsScratchFile {
    fn drop(&mut self) {
        // Only fires when the writer is dropped without finishing — an error
        // path. The reader owns the file afterwards.
        if self.file.is_some() {
            let _ = fs::remove_file(&self.path);
        }
    }
}

impl crate::ScratchFile for OsScratchFile {
    fn finish(mut self: Box<Self>) -> VfsResult<Box<dyn crate::ReadSeek>> {
        let mut file = self.file.take().ok_or_else(|| {
            io_err(
                &self.path,
                std::io::Error::other("scratch already finished"),
            )
        })?;
        file.flush().map_err(|e| io_err(&self.path, e))?;
        // No fsync: these bytes are never adopted as anybody's file. If the
        // machine dies mid-upload the whole transfer starts again, so paying
        // for durability here would buy nothing.
        file.seek(SeekFrom::Start(0))
            .map_err(|e| io_err(&self.path, e))?;
        Ok(Box::new(OsScratchReader {
            file,
            path: self.path.clone(),
        }))
    }
}

impl Read for OsScratchReader {
    fn read(&mut self, buf: &mut [u8]) -> std::io::Result<usize> {
        self.file.read(buf)
    }
}

impl Seek for OsScratchReader {
    fn seek(&mut self, pos: SeekFrom) -> std::io::Result<u64> {
        self.file.seek(pos)
    }
}

impl Drop for OsScratchReader {
    fn drop(&mut self) {
        let _ = fs::remove_file(&self.path);
    }
}

/// The rule under [`OsVfs::in_root`]: `path` is `root` followed by names
/// alone, and is `root` itself only when `root_itself` allows it.
fn inside_root(root: &Path, path: &Path, root_itself: bool) -> VfsResult<()> {
    match path.strip_prefix(root) {
        Ok(rel)
            if (root_itself || !rel.as_os_str().is_empty())
                && rel
                    .components()
                    .all(|c| matches!(c, std::path::Component::Normal(_))) =>
        {
            Ok(())
        }
        _ => Err(VfsError::OutsideSyncFolder(path.to_path_buf())),
    }
}

struct OsSpoolFile {
    file: Option<File>,
    path: PathBuf,
    /// The sync folder, which the file lands below and nowhere else.
    root: PathBuf,
    personality: Personality,
    #[allow(dead_code)]
    target: PathBuf,
    /// The directory standing where the target lands when the spool was
    /// opened (see `SpoolFile::commit`). A spool never opens without one.
    folder_at_open: crate::FileIdentity,
    /// The download op this spool lands for; carried in a landing name.
    op: i64,
    /// The modification time the file carries once visible
    /// (`SpoolFile::set_modified`), or none: the time it landed.
    modified: Option<std::time::SystemTime>,
    /// `fs::rename`. A seam so a test can make the spool's rename cross a
    /// volume, which one machine's temp directory cannot be relied on to do.
    rename: fn(&Path, &Path) -> std::io::Result<()>,
    /// Runs between the copy onto another volume and the gates asked again
    /// after it. Nothing, outside the test that changes the target there.
    after_copy: fn(&Path),
}

/// Renamed by the spelling the disk keeps the name under, where the disk takes
/// the other spelling of a name for the same file. macOS's FAT driver finds a
/// file by either spelling of an accented name, lists it decomposed whatever
/// it was made with, and renames it only by the spelling it was made with: a
/// file made decomposed, as most Mac apps make one, could not be renamed by
/// the composed name the engine knows it by. The move was refused as "no
/// longer there" every pass, and the folder it was leaving never went to the
/// trash (the FAT soak line's first run). Tried in the other spellings only
/// on a disk that ignores the difference: elsewhere the other spelling is
/// another file.
fn rename_as_stored(
    from: &Path,
    to: &Path,
    personality: &Personality,
    rename: impl Fn(&Path, &Path) -> std::io::Result<()>,
) -> std::io::Result<()> {
    let asked = rename(from, to);
    match &asked {
        Err(e) if e.kind() == std::io::ErrorKind::NotFound && personality.normalization_insensitive => {}
        _ => return asked,
    }
    for spelled in other_spellings(from) {
        match rename(&spelled, to) {
            Err(e) if e.kind() == std::io::ErrorKind::NotFound => continue,
            other => return other,
        }
    }
    asked
}

/// The spelling a name is written under. Where the disk lists every name
/// decomposed and finds a name by either spelling (HFS+, and macOS's FAT
/// driver), it is written decomposed, as every Mac app writes one. A disk that
/// lists names decomposed but finds them only as written keeps the composed
/// spelling the engine opens them by. A FAT disk on a Mac keeps the spelling a
/// name was written with and renames a file, which a trash also is, only by
/// that one, and the Mac's file manager, Finder's with it, always asks by the
/// decomposed spelling: a file written composed could be neither renamed nor
/// put in the Trash there, except by this engine. HFS+ decomposes every name
/// anyway.
fn as_written(path: &Path, personality: &Personality) -> PathBuf {
    match path.file_name().and_then(|n| n.to_str()) {
        Some(name) if personality.decomposes_unicode && personality.normalization_insensitive && !name.is_ascii() => {
            path.with_file_name(crate::names::nfd(name))
        }
        _ => path.to_path_buf(),
    }
}

/// The path with its last name composed and decomposed, each where it differs
/// from the name as given. Only an accented name has more than one spelling.
fn other_spellings(path: &Path) -> Vec<PathBuf> {
    let Some(name) = path.file_name().and_then(|n| n.to_str()).filter(|n| !n.is_ascii()) else {
        return Vec::new();
    };
    let mut out: Vec<PathBuf> = Vec::new();
    for spelled in [crate::names::nfc(name), crate::names::nfd(name)] {
        let p = path.with_file_name(&spelled);
        if spelled != name && !out.contains(&p) {
            out.push(p);
        }
    }
    out
}

/// The path with its last name decomposed, for an accented name.
#[cfg(target_os = "macos")]
fn decomposed(path: &Path) -> Option<PathBuf> {
    let name = path.file_name().and_then(|n| n.to_str()).filter(|n| !n.is_ascii())?;
    Some(path.with_file_name(crate::names::nfd(name)))
}

/// How this platform moves a file to its trash.
///
/// On macOS the `trash` crate's default asks Finder to do it through an
/// AppleEvent, which a background daemon may not send without the user
/// granting it control of Finder: until they answer the prompt every trash
/// waits two minutes and fails (-1712), and if they decline, every trash
/// fails for good. `NSFileManager` needs no permission. Its one cost is a
/// macOS bug that can leave "Put Back" off the file's menu in the Trash; the
/// file is still there and still dragged out by hand.
fn trash_context() -> trash::TrashContext {
    #[allow(unused_mut)]
    let mut ctx = trash::TrashContext::default();
    #[cfg(target_os = "macos")]
    {
        use trash::macos::{DeleteMethod, TrashContextExtMacos};
        ctx.set_delete_method(DeleteMethod::NsFileManager);
    }
    ctx
}

/// The identity of the directory at `path`, `None` where none stands there.
/// The folder `path` goes into stands on this disk, as a directory. Asked
/// before a write that would otherwise fail on a missing parent with an error
/// that cannot say which side was missing: `rename(2)` answers ENOENT alike
/// for a source that has gone and a destination folder that has.
///
/// A file standing where the folder, or one above it, should be is a
/// different answer and keeps its own: `AlreadyExists` naming that file, the
/// refusal the engine waits out until somebody moves it. A folder simply not
/// there is `NoFolder`.
fn folder_on_disk(path: &Path) -> VfsResult<()> {
    let Some(folder) = path.parent() else { return Ok(()) };
    let mut at = folder;
    loop {
        match at.symlink_metadata() {
            Ok(md) if md.is_dir() && !md.file_type().is_symlink() => {
                return if at == folder { Ok(()) } else { Err(VfsError::NoFolder(folder.to_path_buf())) };
            }
            Ok(_) => return Err(VfsError::AlreadyExists(at.to_path_buf())),
            Err(e) if not_there(&e) => match at.parent() {
                Some(up) => at = up,
                None => return Err(VfsError::NoFolder(folder.to_path_buf())),
            },
            Err(e) => return Err(io_err(at, e)),
        }
    }
}

fn directory_identity_at(path: &Path, personality: &Personality) -> VfsResult<Option<crate::FileIdentity>> {
    match path.symlink_metadata() {
        Ok(md) if md.is_dir() && !md.file_type().is_symlink() => Ok(Some(
            personality.seen_directory_identity(crate::FileIdentity { file_id: directory_id_of(path, &md), birth_ns: birth_of(&md) }),
        )),
        Ok(_) => Ok(None),
        Err(e) if not_there(&e) => Ok(None),
        Err(e) => Err(io_err(path, e)),
    }
}

/// Put a modification time on a file through its open handle: `futimens` on
/// Unix, `SetFileTime` on Windows, on the file the handle holds, whatever its
/// path names by now.
///
/// Best effort, on purpose. A volume that refuses times (some network
/// shares, some FUSE mounts) still takes the content, and refusing a download
/// over its date would leave the user without the file. The caller reads the
/// fingerprint off the disk afterwards, so what is recorded is whatever the
/// volume kept, never what was asked for.
fn stamp(file: &File, modified: Option<std::time::SystemTime>) {
    if let Some(when) = modified {
        let _ = file.set_modified(when);
    }
}

impl OsSpoolFile {
    /// The commit proper. Split out so every way it can fail runs through one
    /// cleanup path rather than each needing to remember.
    fn try_commit(&mut self, target: &Path, expect: Option<Fingerprint>) -> VfsResult<Fingerprint> {
        // Durable before visible. Without the fsync, a power cut just after the
        // rename can leave a file that exists, has the right name and length,
        // and contains zeroes — the worst possible outcome, because everything
        // downstream would treat it as real content.
        //
        // The modification time goes on after the last byte, which would
        // otherwise move it again, and before the sync, so the time is as
        // durable as the bytes it describes.
        if let Some(mut f) = self.file.take() {
            f.flush().map_err(|e| spool_err(&self.path, &self.target, e))?;
            stamp(&f, self.modified);
            f.sync_all().map_err(|e| spool_err(&self.path, &self.target, e))?;
        }

        self.guard_target(target, expect)?;

        if let Some(parent) = target.parent() {
            if directory_identity_at(parent, &self.personality)? != Some(self.folder_at_open) {
                return Err(VfsError::FolderMoved(parent.to_path_buf()));
            }
        }
        // The file this commit lands, read off the spool before it moves: a
        // rename on one volume keeps a file's id, birth, size and time, so
        // this is the file at the target once it lands. Read at the target
        // afterwards, it was whatever stood there by then -- the user's other
        // file, swapped onto the name the moment the download landed -- and
        // the record took that file as its own (soak run 2456, device-a). The
        // spool's own folder is the engine's; nothing else renames in it.
        let spooled = fs::symlink_metadata(&self.path).map_err(|e| io_err(&self.path, e))?;
        let landed = fingerprint_of(&self.path, &spooled);
        let landed = match (self.rename)(&self.path, &as_written(target, &self.personality)) {
            Ok(()) => landed,
            // The spool is on the state store's volume and the sync root is
            // not: an external disk, a second partition, a mount point inside
            // the root. A rename cannot cross; the bytes are copied over and
            // then renamed into place on the target's own volume.
            Err(e) if e.kind() == std::io::ErrorKind::CrossesDevices => {
                self.land_across(target, expect)?
            }
            // What refused is the folder it lands in, or that folder's disk.
            // The spool is the engine's own and means nothing to the person
            // reading this.
            Err(e) => return Err(io_err(target, e)),
        };
        Ok(as_seen(landed, &self.personality))
    }

    /// The commit onto another volume: copy the spool beside the target under
    /// a [`LAND_PREFIX`](crate::names::LAND_PREFIX) name, make it durable, ask
    /// every gate again, and rename it into place.
    ///
    /// The gates are asked twice because the copy widens the window between
    /// asking and acting from a few instructions to as long as the copy takes,
    /// and a user editing the target or moving its folder in that time is the
    /// very thing they exist for. Any failure leaves neither copy behind.
    fn land_across(&mut self, target: &Path, expect: Option<Fingerprint>) -> VfsResult<Fingerprint> {
        let dir = target
            .parent()
            .ok_or_else(|| io_err(target, std::io::Error::other("a download target with no folder")))?;
        // The folder the gates above just passed: whatever stands there
        // after the copy must be this one.
        let folder = directory_identity_at(dir, &self.personality)?;
        let token = self
            .path
            .file_name()
            .map(|n| {
                // The spool name already carries the op (`.jd-tmp-op<op>-<token>`);
                // the landing name says it once, so only the token goes on.
                let rest = n.to_string_lossy().trim_start_matches(".jd-tmp-").to_string();
                rest.strip_prefix(&format!("op{}-", self.op)).map(str::to_string).unwrap_or(rest)
            })
            .unwrap_or_default();
        let land = dir.join(crate::names::land_name(self.op, &token));

        // Never over a file already standing at the name: whatever is there
        // is not this commit's, so it is not this commit's to replace.
        //
        // Every refusal of the landing name is said of the target: it is the
        // file the person is waiting for, and the landing name is the
        // engine's own, a new one on every try. All but a file already at the
        // landing name, which names what stands in the way (`download`).
        let refused = |e: std::io::Error| {
            if e.kind() == std::io::ErrorKind::AlreadyExists {
                io_err(&land, e)
            } else {
                io_err(target, e)
            }
        };
        let out = File::create_new(&land).map_err(refused)?;
        let landed = (|| {
            let copied = {
                let mut out = out;
                let mut from = File::open(&self.path).map_err(|e| io_err(&self.path, e))?;
                std::io::copy(&mut from, &mut out).map_err(refused)?;
                // A copy is a new file with the copy's time: the spool's is
                // put on it again.
                stamp(&out, self.modified);
                out.sync_all().map_err(refused)?;
                // The copy is the file that lands, read off its own handle:
                // the target's name may hold another file by the time the
                // rename below is done (`try_commit`).
                let md = out.metadata().map_err(refused)?;
                fingerprint_of_handle(&out, &md)
            }; // Closed before anything renames or removes it: Windows refuses both on an open file.
            (self.after_copy)(target);
            self.guard_target(target, expect)?;
            if directory_identity_at(dir, &self.personality)? != folder {
                return Err(VfsError::FolderMoved(dir.to_path_buf()));
            }
            fs::rename(&land, as_written(target, &self.personality)).map_err(refused)?;
            // The rename is durable when the directory entry is. Unix only:
            // Windows has no directory handle to flush, and its rename is
            // journaled by the volume.
            #[cfg(unix)]
            {
                let _ = File::open(dir).and_then(|d| d.sync_all());
            }
            Ok(copied)
        })();
        if landed.is_err() {
            let _ = fs::remove_file(&land);
        }
        let copied = landed?;
        let _ = fs::remove_file(&self.path);
        Ok(copied)
    }

    /// The gates on the file at the target, asked before it is replaced.
    fn guard_target(&self, target: &Path, expect: Option<Fingerprint>) -> VfsResult<()> {
        // The guard against overwriting work done while we were downloading. If
        // the file at the target is no longer what the engine decided against,
        // somebody changed it in the meantime and this download is stale.
        //
        // An unanswerable question at a gate is a NO. This used to read the
        // stat with `if let Ok(..)`, so an lstat that FAILED for any reason
        // other than the file being absent skipped the check entirely and let
        // the rename go ahead -- the last gate before the one irreversible act
        // in this program, silently absent for exactly the commit that could
        // not be checked. The conditions that produce a transient stat error
        // are the conditions two busy devices produce, and no in-memory
        // simulator can generate one, so nothing above would ever have caught
        // it. Absent is the only error that means "nothing is in the way".
        if let Some(expected) = expect {
            match guard_stat(target) {
                Ok(md) => {
                    if md.is_file() {
                        let actual = fingerprint_of(target, &md);
                        // Without ids the guard is size and time: the caller
                        // hashed the standing file a moment before, and that
                        // gate is the one about content (execute.rs,
                        // `download`).
                        let unchanged = if self.personality.positional_file_ids {
                            actual.size == expected.size
                                && actual.mtime_ns.abs_diff(expected.mtime_ns)
                                    < self.personality.mtime_granularity_ns.max(1)
                        } else {
                            actual.unchanged_from(&expected, &Personality::native())
                        };
                        if !unchanged {
                            return Err(VfsError::AlreadyExists(target.to_path_buf()));
                        }
                    }
                }
                // Absent, or a path component that is a file rather than a
                // directory: both are answers, and the second has its own
                // handling below that names the blocker. Anything else is the
                // stat failing to answer at all.
                Err(e) if not_there(&e) => {}
                Err(e) => return Err(io_err(target, e)),
            }
        }

        // No agreement means the engine has never seen whatever is at this
        // path: it is the user's, and this is the only copy of it. The caller
        // moves such a file aside before getting here, but "the caller checked"
        // is not a guarantee, and the cost of being wrong is the one thing this
        // program may not do. Refuse and let the caller decide again.
        //
        // Still a check followed by a rename rather than one atomic step. On
        // Linux `renameat2(RENAME_NOREPLACE)` would close the remaining
        // instruction-width window; it is not in `std` and has no portable
        // equivalent, so it is deliberately left as the next thing to do here
        // rather than reached for with a dependency.
        //
        // Fails closed for the same reason as the branch above: `.is_ok()` read
        // a stat error as an empty path, which is the most dangerous possible
        // reading of "I could not look".
        if expect.is_none() {
            match guard_stat(target) {
                Ok(_) => return Err(VfsError::AlreadyExists(target.to_path_buf())),
                // Absent, or a path component that is a file rather than a
                // directory: both are answers, and the second has its own
                // handling below that names the blocker. Anything else is the
                // stat failing to answer at all.
                Err(e) if not_there(&e) => {}
                Err(e) => return Err(io_err(target, e)),
            }
        }
        Ok(())
    }
}

impl Write for OsSpoolFile {
    fn write(&mut self, buf: &[u8]) -> std::io::Result<usize> {
        match self.file.as_mut() {
            Some(f) => f.write(buf),
            None => Err(std::io::Error::other("spool file already committed")),
        }
    }
    fn flush(&mut self) -> std::io::Result<()> {
        match self.file.as_mut() {
            Some(f) => f.flush(),
            None => Ok(()),
        }
    }
}

impl SpoolFile for OsSpoolFile {
    fn set_modified(&mut self, mtime_ns: u64) {
        self.modified = Some(std::time::UNIX_EPOCH + std::time::Duration::from_nanos(mtime_ns));
    }

    fn commit(
        mut self: Box<Self>,
        target: &Path,
        expect: Option<Fingerprint>,
    ) -> VfsResult<Fingerprint> {
        if let Err(e) = inside_root(&self.root, target, false) {
            let _ = fs::remove_file(&self.path);
            return Err(e);
        }
        let spool = self.path.clone();
        let result = self.try_commit(target, expect);
        if result.is_err() {
            // The handle is gone once this returns, so the caller cannot tidy up
            // after us. Anything left here is invisible to the user and stays
            // until the disk is full.
            let _ = fs::remove_file(&spool);
        }
        result
    }

    fn discard(self: Box<Self>) {
        // Dropping the handle removes the file (`Drop`).
    }
}

/// The handle owns its file. Every way out of a download that does not
/// commit -- a stand-down when the user saved over the target meanwhile, an
/// error in making room, a link the server no longer serves -- drops the
/// handle, and the file goes with it. Left to each caller to discard, the
/// exits that forgot left one file behind per stand-down, reclaimed only by
/// the sweep at the next start (soak run 1721: eleven on a device never
/// restarted). After a commit the file has been renamed onto its target, so
/// there is nothing here to remove.
impl Drop for OsSpoolFile {
    fn drop(&mut self) {
        self.file.take();
        let _ = fs::remove_file(&self.path);
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    /// The mount table, not the device number, says what is a mount point:
    /// a btrfs subvolume has a device of its own and is not one, and a name
    /// with a space in it is written with an octal escape.
    #[test]
    fn the_mount_table_names_mount_points() {
        let table = "22 1 0:21 / / rw,relatime shared:1 - btrfs /dev/sda2 rw\n\
                     88 22 7:4 / /home/u/Joinery/My\\040Disk rw,relatime shared:40 - ext4 /dev/loop4 rw\n\
                     89 22 0:21 /bound /home/u/Joinery/Bound rw shared:1 - btrfs /dev/sda2 rw\n";
        assert!(mount_table_names(table, Path::new("/home/u/Joinery/My Disk")));
        assert!(mount_table_names(table, Path::new("/home/u/Joinery/Bound")), "a bind mount is a mount point");
        assert!(!mount_table_names(table, Path::new("/home/u/Joinery/Big")), "a subvolume is not");
        assert!(!mount_table_names(table, Path::new("/home/u/Joinery/My\\040Disk")));
        assert_eq!(mount_table_first_in(table, Path::new("/home/u/Joinery")), Some(PathBuf::from("/home/u/Joinery/My Disk")));
        assert_eq!(mount_table_first_in(table, Path::new("/home/u/Joinery/My Disk")), Some(PathBuf::from("/home/u/Joinery/My Disk")));
        assert_eq!(mount_table_first_in(table, Path::new("/home/u/Joinery/My")), None, "a name it starts with is not a folder above it");
        assert_eq!(mount_table_first_in(table, Path::new("/home/u/Joinery/Big")), None);
    }

    /// The disks mounted inside a folder are the mount points strictly
    /// under it, named as the caller names the folder, each once: not the
    /// folder's own mount, nor one a name it starts with, nor one above it.
    #[test]
    fn a_windows_mount_point_is_found_under_the_folder_whatever_its_spelling() {
        let real = r"\\?\C:\Users\Me\Joinery Drive";
        let under = |p: &str| under_folder_named(p, real);
        assert_eq!(under(r"C:\Users\Me\Joinery Drive\Disk\").as_deref(), Some("Disk"));
        assert_eq!(under(r"c:\users\me\JOINERY DRIVE\A\Disk\").as_deref(), Some(r"A\Disk"));
        assert_eq!(under(r"C:\Users\Me\Joinery Drive\"), None, "the folder itself is not inside it");
        assert_eq!(under(r"C:\"), None);
        assert_eq!(under(r"D:\Users\Me\Joinery Drive\Disk\"), None);
        assert_eq!(under(r"C:\Users\Me\Joinery Drive 2\Disk\"), None, "a name beginning the same is another folder");
    }

    #[test]
    fn a_windows_list_of_names_ends_at_its_empty_string() {
        let wide: Vec<u16> = "C:\\\0D:\\Mnt\\\0\0left over\0".encode_utf16().collect();
        assert_eq!(multi_sz(&wide), vec![r"C:\".to_string(), r"D:\Mnt\".to_string()]);
        assert!(multi_sz(&[0, 0]).is_empty());
    }

    #[test]
    fn the_disks_inside_a_folder_are_the_mount_points_under_it() {
        let table = "22 1 0:21 / / rw,relatime shared:1 - btrfs /dev/sda2 rw\n\
                     87 22 7:3 / /real/Joinery rw shared:39 - ext4 /dev/loop3 rw\n\
                     88 87 7:4 / /real/Joinery/My\\040Disk rw shared:40 - ext4 /dev/loop4 rw\n\
                     89 87 7:4 / /real/Joinery/My\\040Disk rw shared:40 - ext4 /dev/loop4 rw\n\
                     90 88 7:5 / /real/Joinery/My\\040Disk/Inner rw shared:41 - ext4 /dev/loop5 rw\n\
                     91 22 7:6 / /real/JoineryOld/X rw shared:42 - ext4 /dev/loop6 rw\n";
        let inside = points_inside(mount_table_points(table), Path::new("/real/Joinery"), Path::new("/home/u/Joinery"));
        assert_eq!(inside, vec![PathBuf::from("/home/u/Joinery/My Disk"), PathBuf::from("/home/u/Joinery/My Disk/Inner")]);
        assert!(points_inside(mount_table_points(table), Path::new("/real/Joinery/My Disk/Inner"), Path::new("/x")).is_empty());
    }

    /// The mount table names no symlink, so a folder reached through one is
    /// asked about by where it really is.
    #[cfg(target_os = "linux")]
    #[test]
    fn the_mount_table_is_asked_by_the_real_path() {
        let dir = TempDir::new("realpath");
        fs::create_dir_all(dir.path().join("real/A")).unwrap();
        std::os::unix::fs::symlink(dir.path().join("real"), dir.path().join("link")).unwrap();
        assert_eq!(real_path(&dir.path().join("link/A")), fs::canonicalize(dir.path().join("real/A")).unwrap());
        assert_eq!(real_path(&dir.path().join("link/gone")), dir.path().join("link/gone"), "unreadable: as given");
    }

    /// One disk all the way down: nothing to find, at the folder or under it.
    #[cfg(unix)]
    #[test]
    fn one_disk_has_no_device_change_in_it() {
        let dir = TempDir::new("devchange");
        let v = vfs(&dir);
        let root = dir.path().join("root");
        fs::create_dir_all(root.join("A/B/C")).unwrap();
        fs::write(root.join("A/B/f.txt"), b"x").unwrap();
        assert_eq!(device_change_in(&root.join("A")), None);
        assert_eq!(v.disk_mounted_in(&root.join("A")), None);
        assert_eq!(v.disk_mounted_in(&root.join("A/B/f.txt")), None, "a file is no folder");
    }

    struct TempDir(PathBuf);
    impl TempDir {
        fn new(tag: &str) -> TempDir {
            let p = std::env::temp_dir().join(format!(
                "jd-vfs-{}-{}-{:?}",
                tag,
                std::process::id(),
                std::thread::current().id()
            ));
            let _ = fs::remove_dir_all(&p);
            fs::create_dir_all(&p).unwrap();
            TempDir(p)
        }
        fn path(&self) -> &Path {
            &self.0
        }
    }
    impl Drop for TempDir {
        fn drop(&mut self) {
            let _ = fs::remove_dir_all(&self.0);
        }
    }

    fn vfs(dir: &TempDir) -> OsVfs {
        let root = dir.path().join("root");
        fs::create_dir_all(&root).unwrap();
        OsVfs::new(root, dir.path().join("spool")).unwrap()
    }

    /// Nothing is read or written outside the sync folder, whichever call is
    /// asked (S46): a `..` below the root, a path that starts elsewhere, and,
    /// for what moves, trashes or lands a thing, the root itself.
    #[test]
    fn every_call_refuses_a_path_outside_the_sync_folder() {
        let dir = TempDir::new("outside");
        let v = vfs(&dir);
        let root = v.root_path().to_path_buf();
        fs::write(dir.path().join("beside.txt"), "the member's own file").unwrap();
        fs::write(root.join("inside.txt"), "a synced file").unwrap();
        let out = |r: VfsResult<()>| matches!(r, Err(VfsError::OutsideSyncFolder(_)));
        for p in [
            root.join("../beside.txt"),
            root.join("sub/../../beside.txt"),
            dir.path().join("beside.txt"),
        ] {
            assert!(out(v.read_dir(&p).map(drop)), "read_dir {p:?}");
            assert!(out(v.read_dir_all(&p).map(drop)), "read_dir_all {p:?}");
            assert!(out(v.fingerprint(&p).map(drop)), "fingerprint {p:?}");
            assert!(
                out(v.fingerprint_and_change_time(&p).map(drop)),
                "fingerprint_and_change_time {p:?}"
            );
            assert!(out(v.directory_id(&p).map(drop)), "directory_id {p:?}");
            assert!(
                out(v.directory_identity(&p).map(drop)),
                "directory_identity {p:?}"
            );
            assert!(out(v.tie_break_id(&p).map(drop)), "tie_break_id {p:?}");
            assert!(out(v.hash(&p).map(drop)), "hash {p:?}");
            assert!(out(v.open_read(&p).map(drop)), "open_read {p:?}");
            assert!(out(v.open_file(&p).map(drop)), "open_file {p:?}");
            assert!(
                out(v.create_dir(&p.with_extension("d"))),
                "create_dir {p:?}"
            );
            assert!(
                out(v.rename(&root.join("inside.txt"), &p)),
                "rename onto {p:?}"
            );
            assert!(
                out(v.rename(&p, &root.join("taken.txt"))),
                "rename from {p:?}"
            );
            assert!(out(v.trash(&p)), "trash {p:?}");
            assert!(out(v.spool(&p, 1).map(drop)), "spool {p:?}");
        }
        let mut landing = v.spool(&root.join("landed.txt"), 2).unwrap();
        landing.write_all(b"from the server").unwrap();
        assert!(
            out(landing.commit(&root.join("../landed.txt"), None).map(drop)),
            "a landing outside"
        );
        for (what, r) in [
            ("trash the root", v.trash(&root)),
            ("rename the root", v.rename(&root, &root.join("elsewhere"))),
            (
                "rename onto the root",
                v.rename(&root.join("inside.txt"), &root),
            ),
            ("create the root", v.create_dir(&root)),
        ] {
            assert!(out(r), "{what}");
        }
        assert_eq!(
            fs::read_to_string(dir.path().join("beside.txt")).unwrap(),
            "the member's own file"
        );
        assert!(
            !dir.path().join("landed.txt").exists() && root.join("inside.txt").exists(),
            "nothing moved"
        );
        // Inside, everything still works.
        v.create_dir(&root.join("a")).unwrap();
        v.rename(&root.join("inside.txt"), &root.join("a/inside.txt"))
            .unwrap();
        assert!(v.read_dir(&root).is_ok() && v.hash(&root.join("a/inside.txt")).is_ok());
    }

    /// A finished scratch file reads back what was written to it, from its
    /// start, and is gone once the reader is dropped. An encrypted upload
    /// sends its ciphertext this way; a write-only handle failed every one.
    /// B6: listed, and nothing in it can be asked about. Left out, its files
    /// read as deleted. Not run as root, which no permission stops.
    #[cfg(unix)]
    #[test]
    fn a_folder_that_lists_but_will_not_be_entered_fails_the_listing() {
        use std::os::unix::fs::PermissionsExt;
        let dir = TempDir::new("no_execute");
        let sub = vfs(&dir).root_path().join("nox");
        fs::create_dir(&sub).unwrap();
        fs::write(sub.join("a.txt"), b"a").unwrap();
        fs::set_permissions(&sub, fs::Permissions::from_mode(0o444)).unwrap();
        let entered = sub.join("a.txt").symlink_metadata().is_ok();
        let listed = vfs(&dir).read_dir_all(&sub);
        fs::set_permissions(&sub, fs::Permissions::from_mode(0o755)).unwrap();
        if entered {
            return; // running as root
        }
        assert!(matches!(listed, Err(VfsError::PermissionDenied(_))), "{listed:?}");
    }

    /// B-W1: a file at the path is no folder there. RED with the listing failing
    /// as an I/O error, which holds a vault placeholder's tie for ever.
    #[test]
    fn a_file_listed_as_a_folder_is_not_found() {
        let dir = TempDir::new("file_as_folder");
        let f = vfs(&dir).root_path().join("f");
        fs::write(&f, b"f").unwrap();
        let listed = vfs(&dir).read_dir(&f);
        assert!(matches!(listed, Err(VfsError::NotFound(_))), "{listed:?}");
    }

    /// B8 R1: the disk refusing a spool's bytes is said of the file they are
    /// for, never of the spool, the engine's own scratch name a person has
    /// never seen; any other spool failure keeps the spool's name.
    #[test]
    fn a_spool_the_disk_refuses_names_the_file_it_is_for() {
        let spool = Path::new("/state/.jd-tmp-op7-abc");
        let target = Path::new("/sync/report.txt");
        let kind = |k| spool_err(spool, target, std::io::Error::from(k));
        use std::io::ErrorKind as K;
        assert!(matches!(kind(K::StorageFull), VfsError::OutOfSpace(p) if p == target));
        assert!(matches!(kind(K::QuotaExceeded), VfsError::OutOfSpace(p) if p == target));
        assert!(matches!(kind(K::PermissionDenied), VfsError::PermissionDenied(p) if p == target));
        assert!(matches!(kind(K::ReadOnlyFilesystem), VfsError::PermissionDenied(p) if p == target));
        assert!(matches!(kind(K::Other), VfsError::Io { path, .. } if path == spool));
    }

    /// B8: a read-only disk is a refused permission, which is said at once,
    /// not a bare I/O error, which is said only once its retries reach the cap.
    #[test]
    fn a_read_only_disk_is_a_refused_permission() {
        let e = io_err(Path::new("/x/a.txt"), std::io::Error::from(std::io::ErrorKind::ReadOnlyFilesystem));
        assert!(matches!(e, VfsError::PermissionDenied(_)), "{e:?}");
    }

    /// B8: a full disk or a used-up quota is called that, not a bare I/O error.
    #[test]
    fn a_full_disk_is_called_out_of_space() {
        for kind in [std::io::ErrorKind::StorageFull, std::io::ErrorKind::QuotaExceeded] {
            let e = io_err(Path::new("/x/a.txt"), std::io::Error::from(kind));
            assert!(matches!(e, VfsError::OutOfSpace(_)), "{e:?}");
        }
    }

    /// B8: a landing the folder refuses names the file it was for. RED with the
    /// error naming the spool file, which is all the person was told. Not run
    /// as root, which no permission stops.
    #[cfg(unix)]
    #[test]
    fn a_landing_the_folder_refuses_names_the_file_not_the_spool() {
        use std::os::unix::fs::PermissionsExt;
        let dir = TempDir::new("no_landing");
        let v = vfs(&dir);
        let sub = v.root_path().join("ro");
        fs::create_dir(&sub).unwrap();
        let target = sub.join("new.txt");
        let mut w = v.spool(&target, 0).unwrap();
        w.write_all(b"new").unwrap();
        fs::set_permissions(&sub, fs::Permissions::from_mode(0o555)).unwrap();
        let writable = fs::write(sub.join("probe"), b"p").is_ok();
        let landed = w.commit(&target, None);
        fs::set_permissions(&sub, fs::Permissions::from_mode(0o755)).unwrap();
        if writable {
            return; // running as root
        }
        match landed {
            Err(VfsError::PermissionDenied(p)) => assert_eq!(p, target),
            other => panic!("{other:?}"),
        }
    }

    /// B8 N3: a spool the state folder will not let Sync make is said of that
    /// folder, where the spool is made, not of the file it was for: named as
    /// the file, the person was sent to check the wrong folder. Not run as
    /// root, which no permission stops.
    #[cfg(unix)]
    #[test]
    fn a_spool_the_state_folder_refuses_names_the_spool() {
        use std::os::unix::fs::PermissionsExt;
        let dir = TempDir::new("no_spool");
        let v = vfs(&dir);
        let spool = dir.path().join("spool");
        let target = dir.path().join("root").join("new.txt");
        fs::set_permissions(&spool, fs::Permissions::from_mode(0o555)).unwrap();
        let writable = fs::write(spool.join("probe"), b"p").is_ok();
        let opened = v.spool(&target, 0).map(|_| ());
        fs::set_permissions(&spool, fs::Permissions::from_mode(0o755)).unwrap();
        if writable {
            return; // running as root
        }
        match opened {
            Err(VfsError::PermissionDenied(p)) => assert!(p.starts_with(&spool), "{p:?}"),
            other => panic!("{other:?}"),
        }
    }

    /// B8: the same across a volume, where the bytes are copied beside the
    /// target under a landing name first. RED with the error naming that
    /// landing name: a new one each try, so the issue saying it was raised
    /// again on every retry, and never named the file. Not run as root.
    #[cfg(unix)]
    #[test]
    fn a_landing_across_a_volume_names_the_file_not_the_landing() {
        use std::os::unix::fs::PermissionsExt;
        let dir = TempDir::new("no_landing_across");
        let v = vfs(&dir);
        let sub = v.root_path().join("ro");
        fs::create_dir(&sub).unwrap();
        let target = sub.join("big.bin");
        let mut spool = spool_across(&v, &target, |_| {});
        spool.write_all(b"big").unwrap();
        fs::set_permissions(&sub, fs::Permissions::from_mode(0o555)).unwrap();
        let writable = fs::write(sub.join("probe"), b"p").is_ok();
        let landed = spool.commit(&target, None);
        fs::set_permissions(&sub, fs::Permissions::from_mode(0o755)).unwrap();
        if writable {
            return; // running as root
        }
        match landed {
            Err(VfsError::PermissionDenied(p)) => assert_eq!(p, target),
            other => panic!("{other:?}"),
        }
    }

    /// B2, B3: a name that is not text is listed for what it is, never under a
    /// spelling no path reaches. APFS refuses such a name; ext4 keeps it.
    #[cfg(target_os = "linux")]
    #[test]
    fn a_name_that_is_not_text_is_listed_for_what_it_is() {
        use std::os::unix::ffi::OsStrExt;
        let dir = TempDir::new("not_text");
        let v = vfs(&dir);
        let root = v.root_path();
        let name = std::ffi::OsStr::from_bytes(b"dir\xff");
        fs::create_dir(root.join(name)).unwrap();
        fs::write(root.join("ok.txt"), b"a").unwrap();
        let listed = v.read_dir_all(root).unwrap();
        let odd: Vec<_> = listed.iter().filter(|e| e.kind == EntryKind::NameNotText).collect();
        assert_eq!(odd.len(), 1, "{listed:?}");
        assert!(listed.iter().any(|e| e.name == "ok.txt" && e.kind == EntryKind::File), "{listed:?}");
    }

    #[test]
    fn a_finished_scratch_file_reads_back_what_was_written() {
        let d = TempDir::new("scratch");
        let v = vfs(&d);
        let mut w = v.scratch().unwrap();
        w.write_all(b"the ciphertext an upload sends").unwrap();
        let mut r = w.finish().unwrap();
        let mut read = Vec::new();
        r.read_to_end(&mut read).unwrap();
        assert_eq!(read, b"the ciphertext an upload sends");
        r.seek(SeekFrom::Start(4)).unwrap();
        read.clear();
        r.read_to_end(&mut read).unwrap();
        assert_eq!(read, b"ciphertext an upload sends", "a resumed upload seeks within it");
        drop(r);
        let left: Vec<_> = fs::read_dir(d.path().join("spool")).unwrap().collect();
        assert!(left.is_empty(), "the scratch file outlived its reader");
    }

    /// An opened file is the file it opened: its fingerprint is read from
    /// the handle, and what it reads stays that file's after another file is
    /// renamed over its path (`specs/drive_file_identity.md`, T1-D).
    #[cfg(unix)]
    #[test]
    fn an_opened_file_stays_the_file_it_opened() {
        use std::os::unix::fs::MetadataExt;
        let d = TempDir::new("open-file");
        let v = vfs(&d);
        let root = v.root().unwrap();
        let (a, b) = (root.join("a.txt"), root.join("b.txt"));
        fs::write(&a, b"the file that was opened").unwrap();
        fs::write(&b, b"the file renamed over it").unwrap();
        let inode = fs::metadata(&a).unwrap().ino();
        let (mut reader, fingerprint) = v.open_file(&a).unwrap().expect("a file stands there");
        fs::rename(&b, &a).unwrap();
        let mut read = Vec::new();
        reader.read_to_end(&mut read).unwrap();
        assert_eq!(read, b"the file that was opened");
        assert_eq!(fingerprint.file_id, inode);
        assert_eq!(fingerprint.size, b"the file that was opened".len() as u64);
        assert_ne!(v.fingerprint(&a).unwrap().unwrap().file_id, inode, "the path now names the other file");
        assert!(v.open_file(&root.join("missing.txt")).unwrap().is_none());
        fs::create_dir_all(root.join("dir")).unwrap();
        assert!(v.open_file(&root.join("dir")).unwrap().is_none(), "a directory is not a file here");
    }

    /// The open itself refuses a link, whatever the check before it saw: the
    /// window between the two is where one can be put (reset B12).
    #[cfg(unix)]
    #[test]
    fn the_open_never_follows_a_link_put_at_the_path() {
        let d = TempDir::new("open-link");
        let v = vfs(&d);
        let root = v.root().unwrap();
        let (target, link) = (root.join("target.txt"), root.join("a.txt"));
        fs::write(&target, b"a file the link points at").unwrap();
        std::os::unix::fs::symlink(&target, &link).unwrap();
        assert!(open_not_following(&link).unwrap().is_none(), "the handle read the link's target");
        assert!(v.open_file(&link).unwrap().is_none());
        assert!(open_not_following(&target).unwrap().is_some());
    }

    /// The same on Windows: opened as the reparse point itself, a file link
    /// is refused and its target is not read (reset B12). Making a link needs
    /// the privilege to; without it there is nothing to test.
    #[cfg(windows)]
    #[test]
    fn the_open_never_follows_a_link_put_at_the_path() {
        let d = TempDir::new("open-link");
        let v = vfs(&d);
        let root = v.root().unwrap();
        let (target, link) = (root.join("target.txt"), root.join("a.txt"));
        fs::write(&target, b"a file the link points at").unwrap();
        if std::os::windows::fs::symlink_file(&target, &link).is_err() {
            eprintln!("no privilege to make a link here; skipped");
            return;
        }
        assert!(open_not_following(&link).unwrap().is_none(), "the handle read the link's target");
        assert!(v.open_file(&link).unwrap().is_none());
        let mut read = Vec::new();
        open_not_following(&target).unwrap().expect("a plain file opens").read_to_end(&mut read).unwrap();
        assert_eq!(read, b"a file the link points at");
    }

    /// A FIFO put at the path is opened and turned away, not waited on for a
    /// writer that never comes (reset B12).
    #[cfg(unix)]
    #[test]
    fn the_open_does_not_wait_on_a_fifo_put_at_the_path() {
        let d = TempDir::new("open-fifo");
        let v = vfs(&d);
        let fifo = v.root().unwrap().join("a.txt");
        let c = std::ffi::CString::new(fifo.as_os_str().as_encoded_bytes()).unwrap();
        // SAFETY: a valid NUL-terminated path; mkfifo reads nothing else.
        assert_eq!(unsafe { libc::mkfifo(c.as_ptr(), 0o600) }, 0);
        let (tx, rx) = std::sync::mpsc::channel();
        std::thread::spawn(move || {
            let opened = open_not_following(&fifo).map(|f| f.map(|f| f.metadata().unwrap().is_file()));
            let _ = tx.send(opened.ok().flatten());
        });
        let opened = rx
            .recv_timeout(std::time::Duration::from_secs(5))
            .expect("the open is still waiting for a writer");
        assert_eq!(opened, Some(false), "opened, and not a file");
    }

    #[test]
    fn hashing_matches_a_known_sha256() {
        let d = TempDir::new("hash");
        let v = vfs(&d);
        let p = v.root().unwrap().join("a.txt");
        fs::write(&p, b"hello").unwrap();
        assert_eq!(
            v.hash(&p).unwrap(),
            "2cf24dba5fb0a30e26e83b2ac5b9e29e1b161e5c1fa7425e73043362938b9824"
        );
    }

    #[test]
    fn hashing_is_chunk_boundary_safe() {
        // A file larger than the read buffer must hash the same as one hashed
        // in a single pass, or every large file would sync forever.
        let d = TempDir::new("bighash");
        let v = vfs(&d);
        let p = v.root().unwrap().join("big.bin");
        let bytes: Vec<u8> = (0..(HASH_CHUNK * 2 + 12345))
            .map(|i| (i % 251) as u8)
            .collect();
        fs::write(&p, &bytes).unwrap();

        let mut expect = Sha256::new();
        expect.update(&bytes);
        assert_eq!(v.hash(&p).unwrap(), format!("{:x}", expect.finalize()));
    }

    #[test]
    fn a_spool_file_only_becomes_visible_on_commit() {
        let d = TempDir::new("spool");
        let v = vfs(&d);
        let target = v.root().unwrap().join("downloaded.txt");

        let mut spool = v.spool(&target, 0).unwrap();
        spool.write_all(b"partial").unwrap();
        // Mid-transfer: nothing at the destination yet.
        assert!(!target.exists());

        spool.commit(&target, None).unwrap();
        assert_eq!(fs::read(&target).unwrap(), b"partial");
    }

    #[test]
    fn a_spool_never_makes_again_a_folder_moved_while_it_was_filled() {
        let d = TempDir::new("moved");
        let v = vfs(&d);
        let root = v.root().unwrap();
        fs::create_dir(root.join("P")).unwrap();
        let target = root.join("P").join("plans.txt");

        let mut spool = v.spool(&target, 0).unwrap();
        spool.write_all(b"in flight").unwrap();
        fs::rename(root.join("P"), root.join("P2")).unwrap();
        let err = spool.commit(&target, None).unwrap_err();
        assert!(matches!(&err, VfsError::FolderMoved(p) if p == &root.join("P")), "got {err:?}");
        assert!(!root.join("P").exists(), "the folder's old name was made again");
        assert!(!root.join("P2").join("plans.txt").exists());

        // Nor one missing when the spool opens: renamed in the moment before,
        // its old name made again would be a folder no user made (soak run
        // 1571).
        let err = v.spool(&target, 0).err().expect("a spool into a missing folder opened");
        assert!(matches!(&err, VfsError::NoFolder(p) if p == &root.join("P")), "got {err:?}");
        assert!(!root.join("P").exists(), "the folder's old name was made again");
        assert_eq!(fs::read_dir(&v.spool_dir).unwrap().count(), 0, "a refused spool left a file behind");
    }

    #[test]
    fn no_write_makes_a_folder_that_is_not_on_the_disk() {
        let d = TempDir::new("nofolder");
        let v = vfs(&d);
        let root = v.root().unwrap();
        fs::write(root.join("a.txt"), b"a").unwrap();

        // A move into a folder the user renamed away a moment ago.
        let err = v.rename(&root.join("a.txt"), &root.join("P").join("a.txt")).unwrap_err();
        assert!(matches!(&err, VfsError::NoFolder(p) if p == &root.join("P")), "got {err:?}");
        assert!(!root.join("P").exists(), "a move made its destination folder");
        assert!(root.join("a.txt").exists());

        // A folder whose parent was renamed away a moment ago: no ancestor is
        // made by its old name.
        let err = v.create_dir(&root.join("P").join("Sub")).unwrap_err();
        assert!(matches!(&err, VfsError::NoFolder(p) if p == &root.join("P")), "got {err:?}");
        assert!(!root.join("P").exists(), "a folder create made its parent");

        // One level, in a folder that is there; already there is success; a
        // file in the way is not.
        v.create_dir(&root.join("Q")).unwrap();
        v.create_dir(&root.join("Q")).unwrap();
        assert!(root.join("Q").is_dir());
        assert!(matches!(v.create_dir(&root.join("a.txt")), Err(VfsError::AlreadyExists(_))));
        v.rename(&root.join("a.txt"), &root.join("Q").join("a.txt")).unwrap();
        assert!(root.join("Q").join("a.txt").exists());
    }

    #[test]
    fn a_discarded_spool_file_leaves_nothing_behind() {
        let d = TempDir::new("discard");
        let v = vfs(&d);
        let target = v.root().unwrap().join("never.txt");

        let mut spool = v.spool(&target, 0).unwrap();
        spool.write_all(b"abandoned").unwrap();
        spool.discard();

        assert!(!target.exists());
        assert_eq!(fs::read_dir(d.path().join("spool")).unwrap().count(), 0);
    }

    thread_local! {
        static INJECTED_STAT_ERROR: std::cell::Cell<Option<std::io::ErrorKind>> =
            const { std::cell::Cell::new(None) };
    }

    /// Make the guard's next look at the target fail, once.
    pub(super) fn fail_the_next_guard_stat(kind: std::io::ErrorKind) {
        INJECTED_STAT_ERROR.with(|c| c.set(Some(kind)));
    }

    pub(super) fn take_injected_stat_error() -> Option<std::io::ErrorKind> {
        INJECTED_STAT_ERROR.with(|c| c.take())
    }

    /// A stat that cannot answer must not be read as permission to proceed.
    ///
    /// This is the last gate before the one irreversible act in this program,
    /// and it used to be skipped entirely whenever the stat errored: the
    /// comparison was written `if let Ok(..)`, so a transient failure -- memory
    /// pressure, exhausted descriptors, anything two busy devices produce --
    /// removed the guard for exactly the commit that could not be checked, and
    /// the rename went ahead over whatever was standing there.
    ///
    /// Nothing outside this process can stage that: every stat failure a real
    /// filesystem can be provoked into fails the rename too, so the file
    /// survives either way and the test cannot tell the fix from its absence.
    /// Hence the injection.
    #[test]
    fn a_stat_that_cannot_answer_refuses_the_commit() {
        let d = TempDir::new("guard-blind");
        let v = vfs(&d);
        let target = v.root().unwrap().join("precious.txt");
        fs::write(&target, b"the only copy").unwrap();
        let seen = v.fingerprint(&target).unwrap().unwrap();

        // The file is UNCHANGED, so the guard would say yes if it could look.
        // The only thing wrong is that it cannot look.
        fail_the_next_guard_stat(std::io::ErrorKind::Other);
        let mut spool = v.spool(&target, 0).unwrap();
        spool.write_all(b"the download").unwrap();
        let err = spool.commit(&target, Some(seen)).unwrap_err();

        assert!(
            matches!(err, VfsError::Io { .. }),
            "an unanswerable stat must refuse, not proceed; got {err:?}"
        );
        assert_eq!(
            fs::read(&target).unwrap(),
            b"the only copy",
            "the commit went ahead over a file it had not been able to check"
        );

        // And the refusal is the transient thing it says it is: the next
        // attempt, with the stat answering again, lands.
        let mut spool = v.spool(&target, 0).unwrap();
        spool.write_all(b"the download").unwrap();
        spool.commit(&target, Some(seen)).unwrap();
        assert_eq!(fs::read(&target).unwrap(), b"the download");
    }

    /// The same, for a commit with no agreement to compare against.
    #[test]
    fn a_stat_that_cannot_answer_refuses_a_commit_with_no_agreement() {
        let d = TempDir::new("guard-blind-none");
        let v = vfs(&d);
        let target = v.root().unwrap().join("theirs.txt");
        fs::write(&target, b"a file the engine has never seen").unwrap();

        fail_the_next_guard_stat(std::io::ErrorKind::Other);
        let mut spool = v.spool(&target, 0).unwrap();
        spool.write_all(b"the download").unwrap();
        let err = spool.commit(&target, None).unwrap_err();

        assert!(
            matches!(err, VfsError::Io { .. }),
            "a stat error must not read as an empty path; got {err:?}"
        );
        assert_eq!(
            fs::read(&target).unwrap(),
            b"a file the engine has never seen"
        );
    }

    #[test]
    fn committing_refuses_to_overwrite_a_file_that_changed_underneath() {
        // The download started against a known state; while it ran, the user
        // saved over the file. Landing the download would destroy their edit.
        let d = TempDir::new("guard");
        let v = vfs(&d);
        let target = v.root().unwrap().join("contested.txt");
        fs::write(&target, b"original").unwrap();
        let seen = v.fingerprint(&target).unwrap().unwrap();

        std::thread::sleep(std::time::Duration::from_millis(10));
        fs::write(&target, b"the user's newer edit").unwrap();

        let mut spool = v.spool(&target, 0).unwrap();
        spool.write_all(b"stale download").unwrap();
        let err = spool.commit(&target, Some(seen)).unwrap_err();

        assert!(matches!(err, VfsError::AlreadyExists(_)));
        assert_eq!(fs::read(&target).unwrap(), b"the user's newer edit");
    }

    #[test]
    fn committing_proceeds_when_the_target_is_untouched() {
        let d = TempDir::new("guard-ok");
        let v = vfs(&d);
        let target = v.root().unwrap().join("quiet.txt");
        fs::write(&target, b"original").unwrap();
        let seen = v.fingerprint(&target).unwrap().unwrap();

        let mut spool = v.spool(&target, 0).unwrap();
        spool.write_all(b"new content").unwrap();
        spool.commit(&target, Some(seen)).unwrap();

        assert_eq!(fs::read(&target).unwrap(), b"new content");
    }

    /// What the scan reads of each file in a folder: its birth and change
    /// time, from one look at it, by name.
    fn stamps_listed(v: &OsVfs, dir: &Path) -> std::collections::HashMap<String, (u64, u64)> {
        v.read_dir(dir)
            .unwrap()
            .into_iter()
            .filter_map(|e| {
                let (fp, change) = v.fingerprint_and_change_time(&dir.join(&e.name)).unwrap()?;
                Some((e.name, (fp.birth_ns, change)))
            })
            .collect()
    }

    /// On a volume that tells a save from a swap (`tells_saves_from_swaps`,
    /// probed here), a save that renames the original aside and writes the
    /// new file at its name shows the new file born no earlier than the
    /// original's change time, and a swap with a file made before shows the
    /// newcomer born earlier -- every time, as the listing hands both to the
    /// scan. Where the probe says no, the listing shows no change time at all.
    /// `JD_STAMPS_N` pairs of each (default 2 000).
    #[test]
    fn a_listing_tells_a_backup_save_from_a_swap_where_the_volume_can() {
        let n: usize = std::env::var("JD_STAMPS_N").ok().and_then(|v| v.parse().ok()).unwrap_or(2_000);
        let d = TempDir::new("stamps-pin");
        let v = vfs(&d);
        let root = v.root().unwrap();
        let tells = v.personality().tells_saves_from_swaps();
        for i in 0..n {
            fs::write(root.join(format!("save-{i}.txt")), b"the original").unwrap();
            fs::write(root.join(format!("slot-a-{i}.dat")), b"the synced file").unwrap();
            fs::write(root.join(format!("slot-b-{i}.dat")), b"a newcomer").unwrap();
        }
        std::thread::sleep(std::time::Duration::from_millis(50));
        for i in 0..n {
            let (own, aside) = (root.join(format!("save-{i}.txt")), root.join(format!("save-{i}.txt~")));
            fs::rename(&own, &aside).unwrap();
            fs::write(&own, b"the save").unwrap();
            let (a, b) = (root.join(format!("slot-a-{i}.dat")), root.join(format!("slot-b-{i}.dat")));
            let tmp = root.join(format!("swap-{i}.tmp"));
            fs::rename(&a, &tmp).unwrap();
            fs::rename(&b, &a).unwrap();
            fs::rename(&tmp, &b).unwrap();
        }
        let listed = stamps_listed(&v, &root);
        let at = |name: String| listed.get(&name).copied().expect("listed");
        println!("tells_saves_from_swaps={tells} ({:?})", v.personality());
        let (mut saves_as_saves, mut swaps_as_swaps) = (0, 0);
        for i in 0..n {
            let (born, _) = at(format!("save-{i}.txt"));
            let (_, moved) = at(format!("save-{i}.txt~"));
            if !tells {
                assert_eq!(moved, 0, "a change time shown where the volume cannot use it");
                continue;
            }
            saves_as_saves += usize::from(born >= moved);
            let (born, _) = at(format!("slot-a-{i}.dat"));
            let (_, moved) = at(format!("slot-b-{i}.dat"));
            swaps_as_swaps += usize::from(born < moved);
        }
        if tells {
            assert_eq!(saves_as_saves, n, "a backup save showed a newcomer older than the rename");
            assert_eq!(swaps_as_swaps, n, "a swap showed a newcomer no older than the rename");
        }
    }

    /// A download that replaces a file leaves its spool's file at the name:
    /// the rename puts the spool's inode there, so the name holds a new file
    /// -- a new id and the spool's birth -- and the commit hands back that
    /// file. The simulator's twin is
    /// `a_download_that_replaces_a_file_leaves_its_own_file_at_the_name` in
    /// jd-sim; kept apart, the simulator never saw a download change the
    /// file at a name (B3).
    #[test]
    fn a_download_that_replaces_a_file_leaves_its_own_file_at_the_name() {
        let d = TempDir::new("replace-id");
        let v = vfs(&d);
        let target = v.root().unwrap().join("doc.txt");
        fs::write(&target, b"original").unwrap();
        let before = v.fingerprint(&target).unwrap().unwrap();
        let mut spool = v.spool(&target, 0).unwrap();
        spool.write_all(b"from the server").unwrap();
        let landed = spool.commit(&target, Some(before)).unwrap();
        if v.personality().stable_file_identity {
            assert_ne!(landed.file_id, before.file_id, "the old file's id stayed at the name");
        }
        assert_eq!(Some(landed), v.fingerprint(&target).unwrap(), "the commit handed back another file");
    }

    /// The rename a commit makes, and then the user's swap of the name it
    /// landed on with `slot-3.dat` beside it, before the commit has asked
    /// what stands there.
    fn rename_then_swap(from: &Path, to: &Path) -> std::io::Result<()> {
        fs::rename(from, to)?;
        let other = to.with_file_name("slot-3.dat");
        let aside = to.with_file_name(".swap-tmp");
        fs::rename(to, &aside)?;
        fs::rename(&other, to)?;
        fs::rename(&aside, &other)
    }

    /// The file a commit hands back is the one it wrote, whatever stands at
    /// its name by the time it asks. Read by the name, a swap the user made
    /// in that moment handed back their other file: the record took it as
    /// its own, the next scan read it at home with other bytes, and those
    /// went up as a version of a file they were never part of (soak run
    /// 2456, device-a, swaps-apart).
    #[test]
    fn a_commit_hands_back_its_own_file_when_its_name_is_swapped_at_once() {
        let d = TempDir::new("commit-swap");
        let v = vfs(&d);
        let target = v.root().unwrap().join("slot-1.dat");
        let other = v.root().unwrap().join("slot-3.dat");
        fs::write(&other, b"the user's other file").unwrap();
        let theirs = identity_at(&other).unwrap();

        let path = v.spool_dir.join(format!(".jd-tmp-{}", (v.next_token)()));
        let mut spool = Box::new(OsSpoolFile {
            file: Some(File::create(&path).unwrap()),
            path,
            root: v.root.clone(),
            personality: v.personality,
            target: target.clone(),
            folder_at_open: directory_identity_at(target.parent().unwrap(), &v.personality).unwrap().unwrap(),
            op: 9,
            modified: None,
            rename: rename_then_swap,
            after_copy: |_| {},
        });
        spool.write_all(b"what the server sent").unwrap();
        let fp = spool.commit(&target, None).unwrap();

        assert_eq!(fs::read(&other).unwrap(), b"what the server sent", "the swap put the download beside");
        assert_ne!(fp.identity(), theirs, "the commit handed back the user's other file");
        assert_eq!(Some(fp), v.fingerprint(&other).unwrap(), "the commit's file is the one it wrote, in full");
    }

    /// 2020-09-13T12:26:40.1234567Z: a whole number of 100 ns ticks, which
    /// every volume these run on keeps exactly (ext4, APFS, NTFS).
    const DATED: u64 = 1_600_000_000_123_456_700;

    /// A download carries the date its content was last changed, not the
    /// moment it landed, and the fingerprint the commit hands back -- the one
    /// the engine records as agreed -- is the file with that date on it, read
    /// off the disk. One taken before the date went on describes a file that
    /// is no longer there, and the next scan reads every download as an edit.
    #[test]
    fn a_download_carries_the_date_it_was_given() {
        use std::time::{Duration, SystemTime, UNIX_EPOCH};
        let d = TempDir::new("dated");
        let v = vfs(&d);
        let target = v.root().unwrap().join("dated.txt");

        let mut spool = v.spool(&target, 1).unwrap();
        spool.write_all(b"the server's bytes").unwrap();
        spool.set_modified(DATED);
        let fp = spool.commit(&target, None).unwrap();
        assert_eq!(fp.mtime_ns, DATED, "the date it was given, not the moment it landed");
        assert_eq!(Some(fp), v.fingerprint(&target).unwrap(), "what the commit hands back is the file as it stands");
        assert_eq!(
            fs::metadata(&target).unwrap().modified().unwrap(),
            UNIX_EPOCH + Duration::from_nanos(DATED),
            "every other program reads the same date"
        );

        // A new version over it carries its own.
        let later = DATED + 86_400 * 1_000_000_000;
        let mut spool = v.spool(&target, 2).unwrap();
        spool.write_all(b"a newer version").unwrap();
        spool.set_modified(later);
        let fp = spool.commit(&target, Some(fp)).unwrap();
        assert_eq!(fp.mtime_ns, later);
        assert_eq!(Some(fp), v.fingerprint(&target).unwrap());

        // Given none, it lands with the time it landed.
        let before = SystemTime::now() - Duration::from_secs(60);
        let mut spool = v.spool(&target, 3).unwrap();
        spool.write_all(b"nobody said when").unwrap();
        let fp = spool.commit(&target, Some(fp)).unwrap();
        assert!(UNIX_EPOCH + Duration::from_nanos(fp.mtime_ns) > before, "{}", fp.mtime_ns);
    }

    /// Landed on another volume the bytes are copied, and a copy is a new
    /// file with the copy's time: the date is put on it again.
    #[test]
    fn a_download_copied_onto_another_volume_carries_its_date() {
        let d = TempDir::new("dated-across");
        let v = vfs(&d);
        let root = v.root().unwrap();
        let target = root.join("far.txt");
        let mut spool = spool_across(&v, &target, |_| {});
        spool.write_all(b"copied, not renamed").unwrap();
        spool.set_modified(DATED);
        let fp = spool.commit(&target, None).unwrap();
        assert_eq!(fs::read(&target).unwrap(), b"copied, not renamed");
        assert_eq!(fp.mtime_ns, DATED);
        assert_eq!(Some(fp), v.fingerprint(&target).unwrap());
        no_litter(&v, &root);
    }

    /// The date a fingerprint carries is the one every other program reads,
    /// in nanoseconds since 1970 on every platform: it is what an upload
    /// tells the other devices. Windows keeps its own count since 1601, and
    /// read raw that was what went into a fingerprint.
    #[test]
    fn a_fingerprint_carries_the_date_other_programs_read() {
        use std::time::UNIX_EPOCH;
        let d = TempDir::new("epoch");
        let v = vfs(&d);
        let path = v.root().unwrap().join("written.txt");
        fs::write(&path, b"written by someone").unwrap();
        let file = File::options().write(true).open(&path).unwrap();
        file.set_modified(UNIX_EPOCH + std::time::Duration::from_nanos(DATED)).unwrap();
        drop(file);
        assert_eq!(v.fingerprint(&path).unwrap().unwrap().mtime_ns, DATED);
        let (_, by_handle) = v.open_file(&path).unwrap().unwrap();
        assert_eq!(by_handle.mtime_ns, DATED, "read off an open handle, the same");
    }

    #[test]
    fn a_spool_dropped_without_a_commit_leaves_nothing_behind() {
        let dir = TempDir::new("spool-drop");
        let v = OsVfs::new(dir.0.join("root"), dir.0.join("spool")).unwrap();
        fs::create_dir_all(dir.0.join("root")).unwrap();
        let target = dir.0.join("root").join("f.txt");
        let mut spool = v.spool(&target, 41).unwrap();
        spool.write_all(b"half a download").unwrap();
        let named: Vec<String> = fs::read_dir(&v.spool_dir).unwrap().flatten().map(|e| e.file_name().to_string_lossy().to_string()).collect();
        assert!(named.len() == 1 && named[0].starts_with(".jd-tmp-op41-"), "the spool names its op: {named:?}");
        drop(spool);
        assert_eq!(fs::read_dir(&v.spool_dir).unwrap().count(), 0, "a dropped spool left its file");
        assert!(!target.exists());
        let mut spool = v.spool(&target, 42).unwrap();
        spool.write_all(b"whole").unwrap();
        spool.commit(&target, None).unwrap();
        assert_eq!(fs::read_dir(&v.spool_dir).unwrap().count(), 0, "a committed spool left its file");
        assert_eq!(fs::read(&target).unwrap(), b"whole");
    }

    /// A spool whose rename onto the root always crosses a volume, as it does
    /// when the sync root is on another disk from the state store.
    fn spool_across(v: &OsVfs, target: &Path, after_copy: fn(&Path)) -> Box<OsSpoolFile> {
        let path = v.spool_dir.join(format!(".jd-tmp-{}", (v.next_token)()));
        Box::new(OsSpoolFile {
            file: Some(File::create(&path).unwrap()),
            path,
            root: v.root.clone(),
            personality: v.personality,
            target: target.to_path_buf(),
            folder_at_open: directory_identity_at(target.parent().unwrap(), &v.personality).unwrap().unwrap(),
            op: 7,
            modified: None,
            rename: |_, _| Err(std::io::Error::from(std::io::ErrorKind::CrossesDevices)),
            after_copy,
        })
    }

    /// Nothing of a commit left behind: no spool, and no landing name beside
    /// the target.
    fn no_litter(v: &OsVfs, dir: &Path) {
        let spools = fs::read_dir(&v.spool_dir).unwrap().count();
        assert_eq!(spools, 0, "a spool file outlived its commit");
        let lands: Vec<String> = fs::read_dir(dir)
            .unwrap()
            .flatten()
            .map(|e| e.file_name().to_string_lossy().to_string())
            .filter(|n| n.starts_with(crate::names::LAND_PREFIX))
            .collect();
        assert!(lands.is_empty(), "landing copies left standing: {lands:?}");
    }

    #[test]
    #[cfg(target_os = "linux")]
    fn a_download_lands_on_a_root_on_another_volume() {
        // B1: the spool lives with the state store, and a sync root on an
        // external disk is on another volume. A rename cannot cross; before
        // this the commit failed, deleted the spool, and nothing from the
        // server ever arrived. Real volumes, no seam: the state under the temp
        // directory, the root on /dev/shm (tmpfs).
        let state = TempDir::new("across");
        let shm = TempDir(PathBuf::from("/dev/shm").join(format!(
            "jd-vfs-across-{}-{:?}",
            std::process::id(),
            std::thread::current().id()
        )));
        let _ = fs::remove_dir_all(shm.path());
        let root = shm.path().join("root");
        fs::create_dir_all(&root).unwrap();
        // The premise, checked rather than assumed: a pin that ran on one
        // volume would prove nothing and pass.
        let probe = state.path().join("probe");
        fs::write(&probe, b"x").unwrap();
        let crossing = fs::rename(&probe, root.join("probe")).unwrap_err();
        assert_eq!(crossing.kind(), std::io::ErrorKind::CrossesDevices, "the two volumes must really differ");
        let v = OsVfs::new(root.clone(), state.path().join("spool")).unwrap();

        let edited = root.join("known.txt");
        fs::write(&edited, b"original").unwrap();
        let seen = v.fingerprint(&edited).unwrap().unwrap();
        let mut spool = v.spool(&edited, 7).unwrap();
        spool.write_all(b"the server's newer version").unwrap();
        let fp = spool.commit(&edited, Some(seen)).unwrap();
        assert_eq!(fs::read(&edited).unwrap(), b"the server's newer version");
        assert_eq!(Some(fp), v.fingerprint(&edited).unwrap(), "the fingerprint is the landed file's own");

        fs::create_dir(root.join("Inbox")).unwrap();
        let fresh = root.join("Inbox").join("fresh.txt");
        let mut spool = v.spool(&fresh, 8).unwrap();
        spool.write_all(b"new from the server").unwrap();
        spool.commit(&fresh, None).unwrap();
        assert_eq!(fs::read(&fresh).unwrap(), b"new from the server");

        no_litter(&v, &root);
        no_litter(&v, &root.join("Inbox"));
    }

    #[test]
    fn a_landing_never_replaces_a_file_already_at_its_name() {
        // The landing name is the engine's, but a file can stand there that
        // the engine did not put there. It is not this commit's to replace.
        let d = TempDir::new("across-taken");
        let v = vfs(&d);
        let root = v.root().unwrap();
        let target = root.join("t.txt");
        let mut spool = spool_across(&v, &target, |_| {});
        let token = spool.path.file_name().unwrap().to_string_lossy().trim_start_matches(".jd-tmp-").to_string();
        let squatter = root.join(crate::names::land_name(7, &token));
        fs::write(&squatter, b"not the engine's").unwrap();
        spool.write_all(b"bytes").unwrap();
        assert!(spool.commit(&target, None).is_err());
        assert_eq!(fs::read(&squatter).unwrap(), b"not the engine's");
        assert!(!target.exists());
    }

    #[test]
    fn a_file_edited_while_a_download_is_copied_across_volumes_is_kept() {
        // The copy is the widest window this commit has. The user's save in
        // it is the edit the guard exists for, so the gates are asked again
        // after the copy, not only before.
        let d = TempDir::new("across-edit");
        let v = vfs(&d);
        let root = v.root().unwrap();
        let target = root.join("contested.txt");
        fs::write(&target, b"original").unwrap();
        let seen = v.fingerprint(&target).unwrap().unwrap();

        let mut spool = spool_across(&v, &target, |t| fs::write(t, b"the user's edit, made mid-copy").unwrap());
        spool.write_all(b"stale download").unwrap();
        let err = spool.commit(&target, Some(seen)).unwrap_err();

        assert!(matches!(err, VfsError::AlreadyExists(_)), "got {err:?}");
        assert_eq!(fs::read(&target).unwrap(), b"the user's edit, made mid-copy");
        no_litter(&v, &root);
    }

    #[test]
    fn a_folder_replaced_while_a_download_is_copied_across_volumes_gets_nothing() {
        let d = TempDir::new("across-folder");
        let v = vfs(&d);
        let root = v.root().unwrap();
        fs::create_dir(root.join("P")).unwrap();
        let target = root.join("P").join("x.txt");

        let mut spool = spool_across(&v, &target, |t| {
            let folder = t.parent().unwrap();
            fs::rename(folder, folder.with_file_name("P2")).unwrap();
            fs::create_dir(folder).unwrap();
        });
        spool.write_all(b"bytes").unwrap();
        let err = spool.commit(&target, None).unwrap_err();

        assert!(matches!(&err, VfsError::FolderMoved(p) if p == &root.join("P")), "got {err:?}");
        assert!(!target.exists(), "nothing lands in a folder the user put in its place");
        assert_eq!(fs::read_dir(&v.spool_dir).unwrap().count(), 0);
    }

    #[test]
    fn committing_with_no_agreement_refuses_a_file_that_is_already_there() {
        // No agreement means the engine has never seen whatever is at this
        // path, so it belongs to the user and nothing else knows about it. The
        // caller checks first and moves it aside, but between that check and
        // this rename the user can save a file — and under a storm they do.
        // Landing on top of it would destroy the only copy in existence.
        let d = TempDir::new("guard-none");
        let v = vfs(&d);
        let target = v.root().unwrap().join("theirs.txt");

        let mut spool = v.spool(&target, 0).unwrap();
        spool.write_all(b"the download").unwrap();
        fs::write(&target, b"something the user just saved").unwrap();
        let err = spool.commit(&target, None).unwrap_err();

        assert!(matches!(err, VfsError::AlreadyExists(_)));
        assert_eq!(fs::read(&target).unwrap(), b"something the user just saved");
    }

    #[test]
    fn a_files_identity_survives_a_rename_and_a_new_file_has_its_own() {
        let d = TempDir::new("identity");
        let a = d.path().join("a.txt");
        fs::write(&a, b"x").unwrap();
        let first = identity_at(&a).unwrap();
        let b = d.path().join("b.txt");
        fs::rename(&a, &b).unwrap();
        assert_eq!(identity_at(&b).unwrap(), first, "a rename keeps the file");
        // A new file under the old name -- the safe-save's second half -- is
        // another file, while the first still exists.
        fs::write(&a, b"y").unwrap();
        assert_ne!(identity_at(&a).unwrap(), first);
        // The probe trusts this volume exactly when it reports a birth and
        // keeps the id across a rename, which the lines above just did.
        assert_eq!(Personality::probe(d.path()).stable_file_identity, first.is_strong());
    }

    /// NTFS, on a real Windows volume: tunnelling gives a file arriving at a
    /// name another file left within 15 seconds that file's creation time,
    /// so in a trade the births swap with the names. The probe still reads
    /// the volume strong (it renames to a name nothing left, and reads raw
    /// births), names it a volume whose births are names, and the engine is
    /// shown each file's index alone -- the same identity before and after
    /// a trade.
    #[cfg(windows)]
    #[test]
    fn on_ntfs_a_trade_keeps_each_files_identity_as_the_engine_sees_it() {
        let d = TempDir::new("ntfs-trade");
        if volume_filesystem_name(d.path()).is_none_or(|n| !n.eq_ignore_ascii_case("NTFS")) {
            return;
        }
        let p = Personality::probe(d.path());
        assert!(p.stable_file_identity && p.births_are_names, "{p:?}");
        let v = vfs(&d);
        let root = v.root().unwrap();
        let (x, y, t) = (root.join("x.txt"), root.join("y.txt"), root.join("t.tmp"));
        fs::write(&x, b"x").unwrap();
        // Two births inside one tick of the system clock are equal, and a
        // tunnel that swaps equal births changes nothing anyone could see.
        std::thread::sleep(std::time::Duration::from_millis(50));
        fs::write(&y, b"y").unwrap();
        assert_ne!(identity_at(&x).unwrap().birth_ns, identity_at(&y).unwrap().birth_ns, "two files, two births");
        let (fx, fy) = (v.fingerprint(&x).unwrap().unwrap(), v.fingerprint(&y).unwrap().unwrap());
        assert_eq!(fx.birth_ns, crate::INDEX_ONLY_BIRTH);
        let raw_x = identity_at(&x).unwrap();
        fs::rename(&x, &t).unwrap();
        fs::rename(&y, &x).unwrap();
        fs::rename(&t, &y).unwrap();
        // What the disk did: x's file, now at y.txt, wears y's old birth.
        assert_ne!(identity_at(&y).unwrap(), raw_x, "this volume did not tunnel");
        assert_eq!(v.fingerprint(&y).unwrap().unwrap().identity(), fx.identity());
        assert_eq!(v.fingerprint(&x).unwrap().unwrap().identity(), fy.identity());
    }

    /// A network share is weak whatever filesystem it names: the same local
    /// NTFS folder, reached through this machine's own administrative share,
    /// is a remote volume, and its numbers and births are the server's to give
    /// (a Samba share answers "NTFS" and numbers files by inodes that recycle).
    #[cfg(windows)]
    #[test]
    fn on_windows_a_share_is_weak_even_when_it_says_ntfs() {
        let d = TempDir::new("share");
        let local = d.path().to_string_lossy().to_string();
        let Some(rest) = local.strip_prefix("C:\\") else { return };
        let unc = std::path::PathBuf::from(format!("\\\\localhost\\C$\\{rest}"));
        if fs::metadata(&unc).is_err() {
            eprintln!("no administrative share reachable here; not judged");
            return;
        }
        // The spelling the shipped client probes is the canonical one
        // (`OsVfs::new`): \\?\C:\... locally, \\?\UNC\localhost\C$\... for the share.
        let (canon_local, canon_unc) = (crate::paths::canonical_root(d.path()), crate::paths::canonical_root(&unc));
        for p in [d.path(), unc.as_path(), canon_local.as_path(), canon_unc.as_path()] {
            eprintln!("drive type {:?} for {}", drive_type_of(p), p.display());
        }
        assert!(Personality::probe(&canon_local).stable_file_identity, "local NTFS, canonical, reads strong");
        assert!(!Personality::probe(&canon_unc).stable_file_identity, "the share, canonical, reads weak");
        assert!(Personality::probe(d.path()).stable_file_identity, "local NTFS reads strong");
        assert!(!Personality::probe(&unc).stable_file_identity, "the same folder as a share reads weak");
    }

    #[test]
    fn a_spool_makes_no_missing_folder_at_any_depth() {
        let d = TempDir::new("mkparent");
        let v = vfs(&d);
        let root = v.root().unwrap();
        let target = root.join("deep/nested/file.txt");

        let err = v.spool(&target, 0).err().expect("a spool into a missing folder opened");
        assert!(matches!(&err, VfsError::NoFolder(p) if p == &root.join("deep/nested")), "got {err:?}");
        assert!(!root.join("deep").exists());
    }

    #[test]
    fn nothing_can_be_created_beneath_a_file() {
        // A path is a file or a directory, never both, so a file standing where
        // a folder should be does not quietly step aside. Creating the folder
        // is refused, and so is every child that would land inside it. The
        // engine has to be told this, because a simulator whose tree is a flat
        // map will happily hold a file with children and report both as done.
        let d = TempDir::new("beneath-a-file");
        let v = vfs(&d);
        let root = v.root().unwrap();
        let occupied = root.join("Report");
        fs::write(&occupied, b"the user's own notes").unwrap();

        let refused = v.create_dir(&occupied).unwrap_err();
        assert!(
            matches!(refused, VfsError::AlreadyExists(_)),
            "a file in the folder's place, got {refused:?}"
        );

        // The refusal names the FILE IN THE WAY, not the child being written.
        // That distinction is the whole trap: the caller sees AlreadyExists and
        // reasonably reads it as the target having changed underneath it, when
        // the target does not exist at all and never will while this stands.
        let child = occupied.join("notes.txt");
        let err = v.spool(&child, 0).err().expect("a spool beneath a file opened");
        assert!(
            matches!(&err, VfsError::AlreadyExists(p) if p == &occupied),
            "refused, naming the file in the way; got {err:?}"
        );
        assert!(!child.exists(), "and the child was not written anywhere");
        // Deeper, the same file is named; so for a move and a folder create.
        let deeper = occupied.join("Sub").join("notes.txt");
        assert!(matches!(v.spool(&deeper, 0).err(), Some(VfsError::AlreadyExists(p)) if p == occupied));
        fs::write(root.join("loose.txt"), b"x").unwrap();
        let moved = v.rename(&root.join("loose.txt"), &deeper).unwrap_err();
        assert!(matches!(&moved, VfsError::AlreadyExists(p) if p == &occupied), "got {moved:?}");
        let made = v.create_dir(&occupied.join("Sub")).unwrap_err();
        assert!(matches!(&made, VfsError::AlreadyExists(p) if p == &occupied), "got {made:?}");

        assert_eq!(
            fs::read(&occupied).unwrap(),
            b"the user's own notes",
            "the file that was in the way is still the user's"
        );
    }

    #[test]
    fn listing_hides_the_engines_own_files_and_flags_symlinks() {
        let d = TempDir::new("list");
        let v = vfs(&d);
        let root = v.root().unwrap();
        fs::write(root.join("real.txt"), b"x").unwrap();
        fs::write(root.join(".jd-tmp-leftover"), b"x").unwrap();
        fs::create_dir(root.join("folder")).unwrap();
        #[cfg(unix)]
        std::os::unix::fs::symlink(root.join("real.txt"), root.join("link.txt")).unwrap();

        let listed = v.read_dir(&root).unwrap();
        let names: Vec<&str> = listed.iter().map(|e| e.name.as_str()).collect();

        assert!(
            !names.contains(&".jd-tmp-leftover"),
            "spool files are not tree content"
        );
        assert!(names.contains(&"real.txt"));
        assert!(names.contains(&"folder"));

        #[cfg(unix)]
        {
            // Never followed: a symlink can escape the root or loop back into
            // it, so it is reported as what it is and handled as unsyncable.
            let link = listed.iter().find(|e| e.name == "link.txt").unwrap();
            assert_eq!(link.kind, EntryKind::Symlink);
        }
    }

    #[test]
    fn listing_is_ordered_so_two_scans_agree() {
        let d = TempDir::new("order");
        let v = vfs(&d);
        let root = v.root().unwrap();
        for n in ["c.txt", "a.txt", "b.txt"] {
            fs::write(root.join(n), b"x").unwrap();
        }
        let names: Vec<String> = v
            .read_dir(&root)
            .unwrap()
            .into_iter()
            .map(|e| e.name)
            .collect();
        assert_eq!(names, vec!["a.txt", "b.txt", "c.txt"]);
    }

    #[test]
    fn a_rewritten_file_gets_a_different_fingerprint() {
        let d = TempDir::new("fp");
        let v = vfs(&d);
        let p = v.root().unwrap().join("f.txt");
        fs::write(&p, b"one").unwrap();
        let before = v.fingerprint(&p).unwrap().unwrap();

        std::thread::sleep(std::time::Duration::from_millis(10));
        fs::write(&p, b"two but longer").unwrap();
        let after = v.fingerprint(&p).unwrap().unwrap();

        assert!(!after.unchanged_from(&before, &Personality::native()));
    }

    #[test]
    fn a_directory_keeps_its_identity_across_a_rename_and_two_directories_differ() {
        // What directory identity rests on (`specs/drive_directory_identity.md`):
        // the id is stable across a rename within the volume, two directories
        // never share one, and `fingerprint` still answers None for a
        // directory because a dozen callers read its Some as "a file is here".
        let d = TempDir::new("dirid");
        let v = vfs(&d);
        let root = v.root().unwrap();
        fs::create_dir(root.join("one")).unwrap();
        fs::create_dir(root.join("two")).unwrap();
        let one = v.directory_id(&root.join("one")).unwrap().unwrap();
        let two = v.directory_id(&root.join("two")).unwrap().unwrap();
        assert_ne!(one, two, "two directories share one id");
        assert_ne!(one, 0, "an id of 0 means unknown, and this one is known");
        fs::rename(root.join("one"), root.join("uno")).unwrap();
        assert_eq!(v.directory_id(&root.join("uno")).unwrap(), Some(one), "a rename changed the id");
        assert_eq!(v.directory_id(&root.join("one")).unwrap(), None);
        assert_eq!(v.fingerprint(&root.join("uno")).unwrap(), None, "fingerprint must stay None for a directory");
        fs::write(root.join("f.txt"), b"x").unwrap();
        assert_eq!(v.directory_id(&root.join("f.txt")).unwrap(), None, "a file has no directory id");
        // And the listing carries the same id and birth, with the fields
        // that mean nothing for a directory pinned to zero.
        let listed = v.read_dir(&root).unwrap();
        let uno = listed.iter().find(|e| e.name == "uno").unwrap();
        let born = v.directory_identity(&root.join("uno")).unwrap().unwrap();
        assert_eq!(born.file_id, one);
        assert_eq!(uno.fingerprint, Some(Fingerprint::of_directory(one, born.birth_ns)));
    }

    #[test]
    fn fingerprinting_something_absent_is_not_an_error() {
        // A file that vanished between being listed and being examined is an
        // ordinary race, not a failure — the next scan settles it.
        let d = TempDir::new("absent");
        let v = vfs(&d);
        assert_eq!(
            v.fingerprint(&v.root().unwrap().join("nope.txt")).unwrap(),
            None
        );
    }

    #[test]
    fn an_unavailable_root_reads_as_unavailable_not_as_an_empty_tree() {
        // The distinction that stops an unmounted drive propagating as a mass
        // delete of everything on the server.
        let d = TempDir::new("unmounted");
        let v = vfs(&d);
        assert!(v.root().is_some());
        fs::remove_dir_all(v.root().unwrap()).unwrap();
        assert!(v.root().is_none());
    }

    #[test]
    #[cfg(target_os = "macos")]
    fn trashing_on_macos_needs_no_permission_to_control_finder() {
        // A daemon has no permission to script Finder, and asking Finder to
        // trash waited two minutes and failed (-1712) on every trash. Run
        // from an SSH session, which holds no such permission either, this
        // is exactly the daemon's position.
        let d = TempDir::new("mac-trash");
        let v = vfs(&d);
        let doomed = v.root().unwrap().join("jd-vfs-trash-test.txt");
        fs::write(&doomed, b"bound for the Trash").unwrap();
        let started = std::time::Instant::now();
        v.trash(&doomed).unwrap();
        assert!(!doomed.exists(), "the file left the tree");
        assert!(
            started.elapsed() < std::time::Duration::from_secs(30),
            "a trash took {:?}: something is waiting on a permission",
            started.elapsed()
        );
    }

    /// A disk that finds a name by either spelling but renames it only by the
    /// one it was made with, as macOS's FAT driver does: `kept` is that
    /// spelling, and every rename by another is "not found".
    fn renames_only_as_stored<'a>(
        kept: &'a std::cell::RefCell<String>,
        calls: &'a std::cell::Cell<usize>,
    ) -> impl Fn(&Path, &Path) -> std::io::Result<()> + 'a {
        move |from: &Path, to: &Path| {
            calls.set(calls.get() + 1);
            if from.file_name().unwrap().to_str().unwrap() != kept.borrow().as_str() {
                return Err(std::io::Error::from(std::io::ErrorKind::NotFound));
            }
            *kept.borrow_mut() = to.file_name().unwrap().to_str().unwrap().to_string();
            Ok(())
        }
    }

    /// On a disk that takes either spelling for one file, a rename by the
    /// spelling the engine knows reaches a file made with the other.
    #[test]
    fn a_file_made_decomposed_is_renamed_by_its_composed_name() {
        let composed = "5-caf\u{e9} notes.txt";
        let made = "5-cafe\u{301} notes.txt";
        for (label, from, kept) in [("made decomposed", composed, made), ("made composed", made, composed)] {
            let kept = std::cell::RefCell::new(kept.to_string());
            let calls = std::cell::Cell::new(0);
            // As the probe reads macOS's FAT driver: names come back
            // decomposed, and either spelling finds the file.
            let p = Personality::hfs_plus();
            rename_as_stored(
                &Path::new("/stick/Projects").join(from),
                Path::new("/stick/Other/moved.txt"),
                &p,
                renames_only_as_stored(&kept, &calls),
            )
            .unwrap_or_else(|e| panic!("{label}: {e}"));
            assert_eq!(kept.borrow().as_str(), "moved.txt", "{label}");
        }
    }

    /// A name is written decomposed where the disk lists names decomposed and
    /// finds them by either spelling, and as given everywhere else.
    #[test]
    fn a_name_is_written_decomposed_only_where_the_disk_lists_it_so() {
        let composed = Path::new("/d/Caf\u{e9}/5-caf\u{e9} notes.txt");
        let decomposed = Path::new("/d/Caf\u{e9}/5-cafe\u{301} notes.txt");
        assert_eq!(as_written(composed, &Personality::hfs_plus()), decomposed);
        let mut spelling_sensitive = Personality::hfs_plus();
        spelling_sensitive.normalization_insensitive = false;
        assert_eq!(as_written(composed, &spelling_sensitive), composed);
        for p in [Personality::macos(), Personality::linux(), Personality::windows(), Personality::fat32()] {
            assert_eq!(as_written(composed, &p), composed);
            assert_eq!(as_written(decomposed, &p), decomposed);
        }
        assert_eq!(as_written(Path::new("/d/plain.txt"), &Personality::hfs_plus()), Path::new("/d/plain.txt"));
    }

    /// Where the two spellings are two files, the other spelling is never
    /// tried: renaming it would move a different file.
    #[test]
    fn where_spellings_are_two_files_the_other_is_never_renamed() {
        let kept = std::cell::RefCell::new("5-cafe\u{301} notes.txt".to_string());
        let calls = std::cell::Cell::new(0);
        let refused = rename_as_stored(
            Path::new("/disk/5-caf\u{e9} notes.txt"),
            Path::new("/disk/moved.txt"),
            &Personality::linux(),
            renames_only_as_stored(&kept, &calls),
        );
        assert_eq!(refused.unwrap_err().kind(), std::io::ErrorKind::NotFound);
        assert_eq!(calls.get(), 1, "the other spelling was tried");
        assert_eq!(kept.borrow().as_str(), "5-cafe\u{301} notes.txt");
    }

    /// The same, on macOS's own FAT driver: a disk image formatted FAT32,
    /// files made under each spelling of an accented name, each renamed and
    /// trashed by the name the engine knows it by.
    #[test]
    #[cfg(target_os = "macos")]
    fn on_a_mac_fat_disk_a_file_is_renamed_and_trashed_whichever_spelling_made_it() {
        struct Mounted(PathBuf);
        impl Drop for Mounted {
            fn drop(&mut self) {
                let _ = std::process::Command::new("hdiutil").args(["detach", "-force"]).arg(&self.0).output();
            }
        }
        let d = TempDir::new("mac-fat");
        let image = d.path().join("stick.dmg");
        let made = std::process::Command::new("hdiutil")
            .args(["create", "-size", "40m", "-fs", "MS-DOS FAT32", "-volname", "JDTEST"])
            .arg(&image)
            .output()
            .unwrap();
        assert!(made.status.success(), "{}", String::from_utf8_lossy(&made.stderr));
        let mount = d.path().join("mnt");
        fs::create_dir_all(&mount).unwrap();
        let attached = std::process::Command::new("hdiutil")
            .args(["attach", "-nobrowse", "-mountpoint"])
            .arg(&mount)
            .arg(&image)
            .output()
            .unwrap();
        assert!(attached.status.success(), "{}", String::from_utf8_lossy(&attached.stderr));
        let _mounted = Mounted(mount.clone());
        let root = mount.join("root");
        fs::create_dir_all(&root).unwrap();
        let v = OsVfs::new(root.clone(), d.path().join("spool")).unwrap();
        assert!(v.personality().decomposes_unicode && v.personality().normalization_insensitive);
        // The engine's name on a disk that decomposes: composed.
        let known = "5-caf\u{e9} notes.txt";
        for (label, made_as) in [("made decomposed", "5-cafe\u{301} notes.txt"), ("made composed", known)] {
            let folder = root.join(label);
            fs::create_dir_all(folder.join("away")).unwrap();
            fs::write(folder.join(made_as), b"a").unwrap();
            fs::write(folder.join(format!("x-{made_as}")), b"b").unwrap();
            v.rename(&folder.join(known), &folder.join("away").join("moved.txt"))
                .unwrap_or_else(|e| panic!("{label}: the rename failed: {e}"));
            assert!(folder.join("away/moved.txt").exists(), "{label}");
            let doomed = folder.join(format!("x-{known}"));
            v.trash(&doomed).unwrap_or_else(|e| panic!("{label}: the trash failed: {e}"));
            assert!(!doomed.exists(), "{label}: the file is still there");
        }
        // What the engine writes there -- a folder, a download, a rename --
        // is stored decomposed, the spelling the Mac's file manager renames
        // and trashes by: a plain rename by that spelling finds each one.
        let decomposed = |p: &Path| p.with_file_name(crate::names::nfd(p.file_name().unwrap().to_str().unwrap()));
        let made = root.join("Caf\u{e9}");
        v.create_dir(&made).unwrap();
        let landed = made.join(known);
        let mut spool = v.spool(&landed, 1).unwrap();
        spool.write_all(b"downloaded").unwrap();
        spool.commit(&landed, None).unwrap();
        let renamed = made.join("r\u{e9}sum\u{e9}.txt");
        fs::write(made.join("plain.txt"), b"c").unwrap();
        v.rename(&made.join("plain.txt"), &renamed).unwrap();
        for (what, written) in [("the download", &landed), ("the rename", &renamed), ("the folder", &made)] {
            let away = root.join(format!("away-{}", what.len()));
            fs::rename(decomposed(written), &away)
                .unwrap_or_else(|e| panic!("{what} was not stored decomposed: {e}"));
            fs::rename(&away, decomposed(written)).unwrap();
        }
    }

    #[test]
    fn trashing_something_already_gone_succeeds() {
        // Retry after a crash must not fail on its own prior success.
        let d = TempDir::new("trash-absent");
        let v = vfs(&d);
        assert!(v.trash(&v.root().unwrap().join("ghost.txt")).is_ok());
    }

    #[test]
    fn sweeping_removes_leftover_spool_files() {
        let d = TempDir::new("sweep");
        let v = vfs(&d);
        let mut spool = v.spool(&v.root().unwrap().join("t.txt"), 0).unwrap();
        spool.write_all(b"interrupted").unwrap();
        // The process died here: no destructor runs, so the spool file is
        // orphaned. (A dropped handle in a live process removes its own file.)
        std::mem::forget(spool);

        assert_eq!(v.sweep_spool().unwrap(), 1);
        assert_eq!(fs::read_dir(d.path().join("spool")).unwrap().count(), 0);
    }

    #[test]
    fn renaming_makes_no_destination_folder() {
        let d = TempDir::new("rename");
        let v = vfs(&d);
        let root = v.root().unwrap();
        let from = root.join("here.txt");
        fs::write(&from, b"x").unwrap();
        let to = root.join("new/place/here.txt");

        let err = v.rename(&from, &to).unwrap_err();
        assert!(matches!(&err, VfsError::NoFolder(p) if p == &root.join("new/place")), "got {err:?}");
        assert!(from.exists() && !root.join("new").exists());
    }
}
