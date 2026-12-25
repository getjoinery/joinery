//! jd-vfs — the filesystem the sync engine is allowed to see.
//!
//! `jd-core` never touches `std::fs`. It goes through the [`Vfs`] trait here,
//! which exists for two reasons. The first is that filesystems disagree with
//! each other in ways that change what "the same file" means (see
//! [`personality`]), and the engine should not have to care. The second is that
//! the simulator needs to be able to lie: to report an mtime that goes
//! backwards, to reuse an inode, to drop a watcher event, to fail a rename
//! halfway. A trait boundary is what lets those be ordinary test cases instead
//! of stories we tell ourselves about code we cannot run.
//!
//! The contract the engine relies on:
//!
//! - **Atomic materialization.** New content is written to a spool file and
//!   renamed into place, so a visible file is always complete. A partial
//!   download is never something the user can open.
//! - **Fingerprints filter, hashes decide.** [`Fingerprint`] is cheap and
//!   answers "might this have changed"; it is never taken as proof that it did
//!   not, because mtimes lie.
//! - **Deletes go to the trash.** The engine never unlinks a user's file. What
//!   it removes is recoverable, because the whole product promise is that
//!   losing files is not a thing that happens.

pub mod dirty;
pub mod names;
pub mod paths;
pub mod personality;
pub mod real;
pub mod watch;

use std::path::{Path, PathBuf};

pub use dirty::{DirtyPath, DirtySet, Hint};
pub use names::{
    comparison_key, conflict_copy_name, is_internal, is_system_file, is_system_folder, is_system_path, nfc, numbered_name, path_fits,
    resolve_siblings, to_local_name, EscapeReason, LocalName, Resolved, UnsyncableReason,
    land_name, landing_op, LAND_PREFIX,
};
pub use paths::{canonical_root, is_inside, is_verbatim, relative_to, strip_verbatim};
pub use personality::{birth_as_seen, IdTieBreak, Personality, INDEX_ONLY_BIRTH};
pub use real::{on_fat_or_exfat, OsVfs};
pub use watch::{watch_root, Watcher};

#[derive(Debug, thiserror::Error)]
pub enum VfsError {
    #[error("not found: {0}")]
    NotFound(PathBuf),
    #[error("{0} is not a directory")]
    NotADirectory(PathBuf),
    #[error("{0} already exists")]
    AlreadyExists(PathBuf),
    #[error("the folder {0} was moved or replaced while a file was landing in it")]
    FolderMoved(PathBuf),
    #[error("the folder {0} it goes into is not on this disk")]
    NoFolder(PathBuf),
    #[error("permission denied: {0}")]
    PermissionDenied(PathBuf),
    #[error("the sync root {0} is not available")]
    RootUnavailable(PathBuf),
    #[error("no space left for {0}")]
    OutOfSpace(PathBuf),
    /// The volume refused the NAME: too long for it, or holding something it
    /// cannot store (ENAMETOOLONG; ERROR_INVALID_NAME,
    /// ERROR_FILENAME_EXCED_RANGE). The personality is a guess about the
    /// volume; this is its answer, and no retry changes it.
    #[error("this disk cannot hold the name {0}")]
    NameRefused(PathBuf),
    /// A path that is not inside the sync folder by names alone: a `..` part,
    /// or a start somewhere else (S46). Nothing is read or written there. A
    /// write would land outside the sync folder, and a read could send what
    /// it found up to the server. No retry changes the path.
    #[error("{0} is not inside the sync folder")]
    OutsideSyncFolder(PathBuf),
    /// A rename between two volumes: a second disk mounted inside the sync
    /// root, and a move onto it or off it. `mount` is the folder where that
    /// disk starts. A rename never crosses, and no retry changes that; a copy
    /// would be a new file, not this one moved.
    #[error("{from} cannot be moved to {to}: {mount} is a separate disk inside the sync folder")]
    OtherVolume { from: PathBuf, to: PathBuf, mount: PathBuf },
    /// A rename of the folder a second disk is mounted at, on a system that
    /// refuses one while the disk is mounted (Linux, `EBUSY`). Nothing about
    /// the folder changes until the disk is unmounted, so no retry does.
    #[error("{from} cannot be moved to {to}: a separate disk is mounted at it")]
    MountPoint { from: PathBuf, to: PathBuf },
    /// A trash of a folder a second disk is mounted at, or of one that holds
    /// such a folder: `mount`, where the disk starts. No system takes the
    /// folder a disk is mounted at to the trash (macOS refuses it, Linux
    /// cannot move it), and a folder above one goes there with the disk still
    /// mounted inside it and everything on it. Nothing changes that until the
    /// disk is unmounted, so no retry does.
    #[error("{folder} cannot go to the trash: a separate disk is mounted at {mount}")]
    DiskInside { folder: PathBuf, mount: PathBuf },
    #[error("io error on {path}: {source}")]
    Io {
        path: PathBuf,
        #[source]
        source: std::io::Error,
    },
}

pub type VfsResult<T> = Result<T, VfsError>;

impl VfsError {
    /// The disk's own refusal to take bytes, naming `path`: no room, or no
    /// permission (a read-only disk refuses as surely as a folder's
    /// permissions do, and the person puts it right the same way). `None`
    /// for any other failure. Asked by the real filesystem of every error it
    /// meets, and by the executor of a download's writes, which reach it as
    /// bare io errors through the transport.
    pub fn refused_by_disk(path: &std::path::Path, kind: std::io::ErrorKind) -> Option<VfsError> {
        if !Self::disk_refuses(kind) {
            return None;
        }
        use std::io::ErrorKind as K;
        match kind {
            K::PermissionDenied | K::ReadOnlyFilesystem => Some(VfsError::PermissionDenied(path.to_path_buf())),
            K::StorageFull | K::QuotaExceeded => Some(VfsError::OutOfSpace(path.to_path_buf())),
            _ => None,
        }
    }

    /// Is a failure of this kind the disk refusing bytes (`refused_by_disk`)?
    pub fn disk_refuses(kind: std::io::ErrorKind) -> bool {
        use std::io::ErrorKind as K;
        matches!(kind, K::PermissionDenied | K::ReadOnlyFilesystem | K::StorageFull | K::QuotaExceeded)
    }
}

/// The cheap "has this changed?" filter.
///
/// Every field can lie on its own — an mtime can go backwards across a clock
/// change, a size can match by coincidence, an inode can be reused by a
/// different file — so drift here only ever triggers a hash, and a match here
/// only ever *skips* one. Nothing is deleted or uploaded on a fingerprint's
/// word alone.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct Fingerprint {
    pub size: u64,
    pub mtime_ns: u64,
    /// inode on Unix, file id on Windows. Identifies the file across renames,
    /// which is how a 4 GB move stays a move instead of a delete plus an
    /// upload.
    pub file_id: u64,
    /// When the file came into existence, in nanoseconds since the Unix
    /// epoch; 0 where the volume does not say. Kept by a rename, new for a
    /// safe-save, a copy or a new file. See [`FileIdentity`].
    pub birth_ns: u64,
}

impl Fingerprint {
    /// Which file this is, as opposed to what is in it.
    pub fn identity(&self) -> FileIdentity {
        FileIdentity {
            file_id: self.file_id,
            birth_ns: self.birth_ns,
        }
    }
}

/// Which file on the disk this is: its file id and its birth.
///
/// A file id alone is not an identity. A disk hands a deleted file's number
/// to the next file that wants one, so a bare id can only ever say "look
/// here first". The birth is what makes the pair one: a recycled number
/// arrives with a new birth, so the pair of a file that died never matches
/// the file that inherited its number. A pair with either half zero is no
/// identity at all (`is_strong` is false), and neither is one read on a
/// volume whose personality does not trust its ids
/// (`Personality::stable_file_identity`).
#[derive(Debug, Clone, Copy, PartialEq, Eq, Hash)]
pub struct FileIdentity {
    pub file_id: u64,
    pub birth_ns: u64,
}

impl FileIdentity {
    /// Both halves read. Says nothing about whether the volume's ids can be
    /// trusted; the personality says that.
    pub fn is_strong(&self) -> bool {
        self.file_id != 0 && self.birth_ns != 0
    }
}

impl Fingerprint {
    /// Whether two fingerprints are close enough to count as unchanged on a
    /// filesystem of this personality.
    ///
    /// FAT stores modification times in two-second steps, so a file written
    /// twice inside one step reports the same mtime. The size and the file id
    /// still have to match, and any doubt sends us to the hash — this only
    /// decides whether a rescan bothers to read the bytes. The birth is not
    /// compared: this is a question about content, not identity.
    ///
    /// Without an id on either side it answers no, so the caller reads the
    /// bytes: size and a two-second time alone cannot tell two files apart,
    /// and on a FAT or exFAT volume every id is 0 (`positional_file_ids`).
    pub fn unchanged_from(&self, other: &Fingerprint, p: &Personality) -> bool {
        if self.size != other.size || self.file_id != other.file_id || self.file_id == 0 {
            return false;
        }
        let delta = self.mtime_ns.abs_diff(other.mtime_ns);
        delta < p.mtime_granularity_ns.max(1)
    }
}

/// What a directory entry is. Symlinks are called out rather than followed:
/// following one can escape the sync root or loop forever, so the engine marks
/// them unsyncable and says so.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum EntryKind {
    File,
    Directory,
    Symlink,
    Other,
    /// A name that is not text (`to_str` refuses it: bytes that are not UTF-8,
    /// an unpaired surrogate on Windows). The server cannot hold it and no two
    /// systems would read it alike, so it is never synced. The entry's `name`
    /// is a spelling for saying so, and no path built from it reaches the file.
    NameNotText,
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct DirEntry {
    /// The name exactly as the filesystem reported it (which on macOS may be
    /// decomposed). Comparison goes through [`comparison_key`], never this.
    pub name: String,
    pub kind: EntryKind,
    /// For a file, the whole fingerprint. For a directory, its identity and
    /// nothing else: `file_id` is the directory's inode (or file index) and
    /// `birth_ns` its birth, exactly as a file's, and `size` and `mtime_ns`
    /// are 0 and mean nothing -- a directory's mtime moves whenever a child
    /// is made, and nothing here may read it. A symlink or anything else
    /// carries `None`.
    pub fingerprint: Option<Fingerprint>,
    /// The volume's own id for the entry, where its ids may break a tie
    /// (`Personality::id_tie_break`), and 0 everywhere else. Never identity:
    /// nothing that reads a fingerprint's id reads this.
    pub tie_break_id: u64,
}

impl Fingerprint {
    /// A directory's fingerprint: its identity, with the fields that mean
    /// nothing for a directory pinned to zero so nobody compares them.
    pub fn of_directory(file_id: u64, birth_ns: u64) -> Fingerprint {
        Fingerprint {
            size: 0,
            mtime_ns: 0,
            file_id,
            birth_ns,
        }
    }
}

/// A handle to a spool file being filled before it becomes visible.
pub trait SpoolFile: std::io::Write {
    /// The modification time the file is to carry once it is visible, in
    /// nanoseconds since the Unix epoch: when its content was last changed,
    /// as the device that wrote it said. Without one the file carries the
    /// moment it landed, and every computer shows a different date for the
    /// same file.
    ///
    /// Put on the spool by `commit`, after the last byte and before the
    /// rename, never on the path once it is visible. Set on the path, it
    /// would land on whatever stands there by then -- a save the user made in
    /// the instant after the rename -- and the fingerprint read after it would
    /// describe that save, wearing the server's date, as the bytes that
    /// arrived: an edit recorded as already synced. Set on the spool, the
    /// time is part of the file from the moment anyone can see it, and the
    /// fingerprint `commit` returns, read after the rename, carries it: what
    /// the engine records as agreed is the file as it now stands, so the next
    /// scan does not read a downloaded file as edited.
    ///
    /// The volume stores what it can of it -- two-second steps on FAT, a
    /// second on HFS+ -- and the fingerprint says what it kept. A volume that
    /// will not take a time at all leaves the file with the time it landed:
    /// a date is not worth refusing the content over.
    fn set_modified(&mut self, mtime_ns: u64);

    /// Flush to durable storage and rename onto `target`, replacing whatever is
    /// there. The rename is the moment the file becomes visible, and it is
    /// atomic — there is no instant at which a reader sees half of it.
    ///
    /// `expect` guards the replace: if the file at `target` no longer matches
    /// the fingerprint the engine decided against, the swap is refused so a
    /// change made while the download was in flight is not overwritten.
    ///
    /// The folder `target` lands in is the directory that stood there when
    /// the spool was opened. If that directory has gone, or another stands in
    /// its place, the commit is refused (`FolderMoved`) rather than making the
    /// folder again: the user moved it while the bytes were in flight, and a
    /// folder made again at its old name takes the file out of the folder the
    /// user has (soak run 1536).
    ///
    /// **A commit that fails leaves nothing behind.** It consumes the handle,
    /// so after it returns the caller has no way to clean up; a temporary file
    /// abandoned here is one the user can neither see nor delete, and enough of
    /// them is a disk that fills up for no visible reason.
    fn commit(
        self: Box<Self>,
        target: &Path,
        expect: Option<Fingerprint>,
    ) -> VfsResult<Fingerprint>;

    /// Abandon the spool file and remove it. A handle dropped without a
    /// commit does the same: the handle owns its spool file, so no way out of
    /// a download can leave one behind (soak run 1721).
    fn discard(self: Box<Self>);
}

/// A temporary file that is written once, read back, and never made visible.
///
/// Distinct from a [`SpoolFile`], which exists to become a file the user has;
/// this exists to hold bytes the user will never see. The case it is for:
/// uploading an encrypted file means sending ciphertext, and a resumed chunk
/// upload has to re-send the *same* ciphertext it sent before. Encryption
/// cannot be repeated to produce it — every IV is fresh, so re-encrypting the
/// same plaintext yields different bytes — so the ciphertext has to exist
/// somewhere seekable for the length of the transfer.
///
/// It costs one file's worth of transient disk, and it is removed whether the
/// upload succeeds, fails, or the process dies (the spool sweep at startup).
pub trait ScratchFile: std::io::Write {
    /// Stop writing and hand back a reader positioned at the start.
    ///
    /// The returned reader owns the file and removes it when dropped, so a
    /// caller cannot leak one by returning early.
    fn finish(self: Box<Self>) -> VfsResult<Box<dyn ReadSeek>>;
}

/// A byte source that can be rewound. `?Sized` on the blanket implementation so
/// that a `dyn ReadSeek` handed back by [`Vfs::open_read`] still satisfies it,
/// and can therefore be passed straight to the upload protocol.
pub trait ReadSeek: std::io::Read + std::io::Seek {}
impl<T: std::io::Read + std::io::Seek + ?Sized> ReadSeek for T {}

/// Everything the engine may do to a filesystem.
pub trait Vfs: Send + Sync {
    fn personality(&self) -> Personality;

    /// The sync root. `None` when the root is not currently available — an
    /// unmounted volume, a disconnected network share. The engine treats that
    /// as "pause", never as "every file was deleted", which is the difference
    /// between an inconvenience and a catastrophe.
    fn root(&self) -> Option<PathBuf>;

    /// List a directory.
    ///
    /// **Names come back composed (NFC).** A volume that stores decomposed
    /// names hands back a different sequence of code points than the one
    /// written to it, and an engine comparing raw bytes reads that as a rename
    /// of every file with an accent in its name — then pushes the "new" name to
    /// the server, and the other device renames it back. Composing here, at the
    /// one boundary where the operating system's spelling enters the program, is
    /// what stops that from being a rule every caller has to remember.
    ///
    /// Lookups are unaffected: a volume that decomposes also accepts either
    /// spelling when asked for a file by name.
    ///
    /// A path with no directory at it, a file standing there included, is
    /// [`VfsError::NotFound`].
    fn read_dir(&self, path: &Path) -> VfsResult<Vec<DirEntry>>;

    /// The same listing INCLUDING the engine's own reserved names.
    ///
    /// `read_dir` hides anything starting with [`INTERNAL_PREFIX`], which is
    /// right for every caller building a picture of the user's tree. It is
    /// wrong for the one caller whose job is to find what that filter hides: a
    /// scratch name left on the disk by an operation that never came back is
    /// invisible to a walk that skips scratch names, so the recovery for it can
    /// never fire.
    ///
    /// Kept as a separate method rather than by relaxing `read_dir`, so the
    /// safety stays a property of the default listing instead of a convention
    /// every future caller has to remember.
    fn read_dir_all(&self, path: &Path) -> VfsResult<Vec<DirEntry>>;
    /// The fingerprint of the FILE at this path. `None` for a directory as
    /// well as for nothing at all: a dozen callers read `Some` as "a file
    /// stands here" and `None` as "the way is clear or a directory is in it",
    /// and that reading is load-bearing (`make_room`). A directory's identity
    /// is asked through [`Vfs::directory_id`] or read off its [`DirEntry`].
    fn fingerprint(&self, path: &Path) -> VfsResult<Option<Fingerprint>>;
    /// The file's fingerprint (`Vfs::fingerprint`) and its change time, in ns
    /// since the epoch, from one read of it: both are that one file's, which
    /// a change time read in a listing and an identity read after it are
    /// not once a rename lands between the two. The change time is 0 where
    /// the volume does not tell a save from a swap by it
    /// (`Personality::tells_saves_from_swaps`). Beside the fingerprint, never
    /// in it: a rename or a change of permissions moves it, and neither is an
    /// edit.
    fn fingerprint_and_change_time(&self, path: &Path) -> VfsResult<Option<(Fingerprint, u64)>>;
    /// The identity of the DIRECTORY at this path -- its inode, or file index
    /// on Windows -- stable across renames and moves within a volume, exactly
    /// as a file's is. `None` for a file, a symlink, or nothing. `Some(0)`
    /// where a directory stands but its identity could not be read (a handle
    /// that would not open), which every reader treats as "unknown", never as
    /// a match.
    fn directory_id(&self, path: &Path) -> VfsResult<Option<u64>>;
    /// The directory's id and birth ([`FileIdentity`]), read as a file's are:
    /// a recycled id arrives with a new birth, so the pair names one
    /// directory for as long as it exists. `None` exactly where
    /// [`Vfs::directory_id`] is; a birth of 0 where the volume does not say.
    fn directory_identity(&self, path: &Path) -> VfsResult<Option<FileIdentity>> {
        Ok(self.directory_id(path)?.map(|file_id| FileIdentity { file_id, birth_ns: 0 }))
    }
    /// The tie-break id of the file or directory at `path`
    /// (`DirEntry::tie_break_id`): 0 where the volume's ids may not break a
    /// tie, or nothing stands there.
    fn tie_break_id(&self, _path: &Path) -> VfsResult<u64> {
        Ok(0)
    }
    fn hash(&self, path: &Path) -> VfsResult<String>;

    /// Make one directory, in a folder that is already on this disk. A
    /// directory already standing at `path` is success. A missing parent is
    /// refused (`NoFolder`), never made.
    ///
    /// No engine write makes a directory it was not asked to make. A folder
    /// missing where the engine expects it is one the user moved or deleted
    /// since the engine last looked, and a directory made again at its old
    /// name is one no user made: the next scan reads it as theirs, and files
    /// landed in it as their moves, and every device carries them out of the
    /// folder they belong to (soak run 1571).
    fn create_dir(&self, path: &Path) -> VfsResult<()>;
    /// Would a rename from `from` to `to` cross from one disk to another (a
    /// second disk mounted inside the root)? The folder where the other disk
    /// starts, or `None`. Asked before anything is moved out of the way for a
    /// move, so nothing is set aside for one no rename can make. `None` where
    /// the volume cannot tell; the rename still refuses
    /// ([`VfsError::OtherVolume`]).
    fn crosses_a_disk(&self, _from: &Path, _to: &Path) -> Option<PathBuf> {
        None
    }
    /// Is a second disk mounted at this folder, on a system that will not
    /// rename or move a folder while one is (Linux)? Asked before anything is
    /// moved out of the way for a move of it, as [`Vfs::crosses_a_disk`] is.
    /// `false` where the volume cannot tell; the rename still refuses
    /// ([`VfsError::MountPoint`]).
    fn is_a_fixed_mount_point(&self, _path: &Path) -> bool {
        false
    }
    /// The folder a second disk is mounted at, at `path` or anywhere inside
    /// it, or `None`. Asked before a folder goes to the trash, and before
    /// anything is carried out of it first, so no disk goes to the trash and
    /// nothing is moved for a trash that will not happen
    /// ([`VfsError::DiskInside`]). `None` where the volume cannot tell.
    fn disk_mounted_in(&self, _path: &Path) -> Option<PathBuf> {
        None
    }
    /// Every folder strictly inside `path` a second disk is mounted at now,
    /// from the system's mount table, or `None` where the system cannot tell.
    /// Asked once a pass, so a disk that was mounted inside the root and is
    /// not now is known for one that is not there, rather than read as every
    /// file on it deleted.
    fn disks_mounted_inside(&self, _path: &Path) -> Option<Vec<PathBuf>> {
        None
    }
    /// Rename within the sync root. The folder `to` goes into must already be
    /// on this disk; a missing one is refused (`NoFolder`), never made, for
    /// the reason [`Vfs::create_dir`] gives.
    fn rename(&self, from: &Path, to: &Path) -> VfsResult<()>;

    /// Move to the OS trash. Never an unlink: a delete the engine got wrong has
    /// to be recoverable by the person it happened to.
    fn trash(&self, path: &Path) -> VfsResult<()>;

    /// Open a spool file to receive content destined for `target`, for the
    /// download op `op`. Placed on the same volume as the root where possible,
    /// so the commit is a rename rather than a copy; where it is not, the
    /// commit copies the bytes beside the target under [`land_name`] for `op`
    /// first.
    ///
    /// The folder `target` goes into must be on this disk when the spool
    /// opens; a missing one is refused (`NoFolder`), never made, for the
    /// reason [`Vfs::create_dir`] gives.
    fn spool(&self, target: &Path, op: i64) -> VfsResult<Box<dyn SpoolFile>>;

    /// Open a scratch file: written, read back, never visible. See
    /// [`ScratchFile`] for what it is for.
    fn scratch(&self) -> VfsResult<Box<dyn ScratchFile>>;

    /// Open a file for reading.
    ///
    /// Seekable, not merely readable: a chunked upload told to resume at an
    /// earlier offset has to go back and read from there, and a source that
    /// cannot rewind turns every resync into starting the whole file again.
    fn open_read(&self, path: &Path) -> VfsResult<Box<dyn ReadSeek>>;

    /// Open the FILE at this path for reading, with the fingerprint of the
    /// file the handle reads. The fingerprint is taken from the open handle,
    /// never from a second lookup of the path, so the identity checked, the
    /// bytes hashed and the bytes sent are one file's whatever the path holds
    /// by then (`specs/drive_file_identity.md`, T1-D). `None` for a directory,
    /// for a symlink (never followed, even one put at the path while it
    /// opens) or for nothing.
    fn open_file(&self, path: &Path) -> VfsResult<Option<(Box<dyn ReadSeek>, Fingerprint)>>;
}

#[cfg(test)]
mod tests {
    use super::*;

    fn fp(size: u64, mtime_ns: u64, file_id: u64) -> Fingerprint {
        Fingerprint {
            size,
            mtime_ns,
            file_id,
            birth_ns: 0,
        }
    }

    #[test]
    fn identical_fingerprints_are_unchanged() {
        let p = Personality::linux();
        assert!(fp(10, 1000, 7).unchanged_from(&fp(10, 1000, 7), &p));
    }

    #[test]
    fn a_different_size_is_always_a_change() {
        let p = Personality::linux();
        assert!(!fp(11, 1000, 7).unchanged_from(&fp(10, 1000, 7), &p));
    }

    #[test]
    fn a_new_inode_at_the_same_size_is_a_change() {
        // The safe-save dance: the editor wrote a temp file and renamed it over
        // the original. Same size, same mtime, different file — and definitely
        // different content.
        let p = Personality::linux();
        assert!(!fp(10, 1000, 8).unchanged_from(&fp(10, 1000, 7), &p));
    }

    #[test]
    fn coarse_mtime_filesystems_tolerate_their_own_granularity() {
        let fat = Personality::fat32();
        // Two writes inside one FAT time step report mtimes a hair apart; the
        // filter must not call that a change on its own...
        assert!(fp(10, 1_500_000_000, 7).unchanged_from(&fp(10, 1_000_000_000, 7), &fat));
        // ...but a full step apart is real drift worth hashing.
        assert!(!fp(10, 3_000_000_000, 7).unchanged_from(&fp(10, 1_000_000_000, 7), &fat));
        // The same pair on ext4, which has real precision, is drift.
        assert!(!fp(10, 1_500_000_000, 7)
            .unchanged_from(&fp(10, 1_000_000_000, 7), &Personality::linux()));
    }

    #[test]
    fn a_backwards_clock_still_reads_as_drift() {
        let p = Personality::linux();
        assert!(!fp(10, 500, 7).unchanged_from(&fp(10, 1000, 7), &p));
        assert!(
            !fp(10, 1000, 0).unchanged_from(&fp(10, 1000, 0), &p),
            "no id on either side is no answer: read the bytes"
        );
    }
}
