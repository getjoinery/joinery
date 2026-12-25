//! Turning a server name into a name this filesystem will actually hold — and
//! knowing when it cannot.
//!
//! The server's namespace is more permissive than any local one: it will
//! cheerfully store `Q3: final.xlsx` and, alongside it, `q3: final.xlsx`. A
//! Windows machine can hold neither the colon nor both files. The rule
//! throughout is that the engine never quietly does something the user did not
//! ask for: a name that needs adjusting gets a recorded, reversible mapping,
//! and a name that genuinely cannot coexist with a sibling is refused *and
//! surfaced* rather than silently mangled into something that would sync back
//! as a rename.

use unicode_normalization::UnicodeNormalization;

use crate::personality::Personality;

/// Names the engine creates for its own purposes. They are never synced,
/// never reported as local files, and never collide with a user's file,
/// because a real name starting with this prefix is itself refused.
pub const INTERNAL_PREFIX: &str = ".jd-";

/// The name a download stands under, beside its target, while it is copied
/// onto a sync root that is on another volume from the spool. Renamed onto the
/// target the moment the copy is durable. It carries the id of the op landing
/// it ([`land_name`]), so a pass can tell a landing whose op is still open
/// from the remains of one that never finished.
pub const LAND_PREFIX: &str = ".jd-land-";

/// The landing name for op `op`'s download: `.jd-land-<op>-<token>`.
pub fn land_name(op: i64, token: &str) -> String {
    format!("{LAND_PREFIX}{op}-{token}")
}

/// The op a landing name was made for; `None` for any other name, including
/// a user's file that only starts like one.
pub fn landing_op(name: &str) -> Option<i64> {
    let (op, _) = name.strip_prefix(LAND_PREFIX)?.split_once('-')?;
    op.parse().ok()
}

/// What happened when a server name met this filesystem.
#[derive(Debug, Clone, PartialEq, Eq)]
pub enum LocalName {
    /// Usable as-is.
    AsIs(String),
    /// Usable after escaping; the mapping is recorded in the state store, which
    /// is authoritative — the escape is not relied upon to be reversible, so a
    /// user's genuine `%3A` is not a trap.
    Escaped { local: String, reason: EscapeReason },
    /// Cannot be materialized here at all. Surfaced to the user with this
    /// reason; never silently dropped.
    Unsyncable(UnsyncableReason),
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum EscapeReason {
    IllegalCharacter,
    ReservedStem,
    TrailingDotOrSpace,
    /// `.` or `..`, which every disk reads as the folder itself and the
    /// folder above it, never as a name of their own.
    DotName,
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub enum UnsyncableReason {
    /// Differs from a sibling only by case, on a filesystem that cannot tell
    /// them apart. Materializing a mangled sibling would leak the mangling back
    /// as a rename the next time the user touched it, so the second one waits.
    CaseClash { with: String },
    /// Normalizes to the same NFC form as a sibling. Different bytes, one name
    /// as far as the disk is concerned — `café` typed two ways.
    UnicodeClash { with: String },
    /// Byte-for-byte the same name as a sibling. Nothing about the filesystem
    /// or the spelling is at fault: the server is holding two live items in one
    /// folder with one name, which it should not be.
    ///
    /// Told apart from the two clashes above because it is a different problem
    /// with a different fix, and calling it a unicode clash sent three separate
    /// investigations looking at NFC and NFD for a name like `app.db-wal` that
    /// has nothing but ASCII in it. The user cannot resolve this one either —
    /// they cannot see the second item to rename it.
    DuplicateName { with: String },
    /// Too long for this filesystem once encoded.
    NameTooLong { bytes: usize, limit: usize },
    /// The name is fine; the folder it sits in is too deep for this
    /// filesystem's total path budget. A different failure with a different
    /// fix — the user moves the folder up, they do not rename the file.
    PathTooLong { bytes: usize, limit: usize },
    /// Nothing survived escaping (a name made entirely of illegal characters).
    Empty,
    /// Collides with the engine's own reserved prefix.
    ReservedPrefix,
    /// The server holds this file encrypted and this build cannot open it.
    ///
    /// Unlike every reason above, the name is fine and the filesystem is
    /// willing — what is missing is the ability to turn ciphertext into the
    /// file's real bytes and real name. Recorded rather than ignored because
    /// the alternative is worse than waiting: treated as an ordinary file, the
    /// server's placeholder name and ciphertext hash read as plaintext facts,
    /// and raw ciphertext lands on disk under a name the user never chose.
    ///
    /// Transitional. This variant disappears when the encrypted engine path
    /// lands, and its removal is a compile error at every site that names it.
    EncryptedUnsupported,
}

/// The comparison key for a name: NFC, and case-folded when the filesystem
/// cannot tell case apart. Two names sharing a key cannot coexist as siblings.
///
/// `remote_name` always keeps the server's exact bytes; this is only ever the
/// key used to compare, never what gets written or uploaded.
pub fn comparison_key(name: &str, p: &Personality) -> String {
    // Only where the filesystem itself ignores the spelling. Folding on a
    // volume that does not is how a name a disk can hold perfectly well ends up
    // parked as one it cannot.
    let folded: String = if p.normalization_insensitive {
        name.nfc().collect()
    } else {
        name.to_string()
    };
    if p.case_insensitive {
        folded.to_lowercase()
    } else {
        folded
    }
}

/// The NFC form, for comparing names across filesystems that disagree about
/// decomposition. macOS hands back `e` + combining-acute where the server
/// stored `é`; those are the same name and a rename of neither.
pub fn nfc(name: &str) -> String {
    name.nfc().collect()
}

/// The NFD form, for asking a volume whether it can tell two spellings apart.
pub fn nfd(name: &str) -> String {
    name.nfd().collect()
}

/// True for names the engine owns: download spools, swap temporaries.
pub fn is_internal(name: &str) -> bool {
    name.starts_with(INTERNAL_PREFIX)
}

/// A file an operating system or an application makes beside the user's
/// files for its own use: Finder's view settings, Explorer's thumbnail cache
/// and folder settings, a custom folder icon, a resource fork on a disk that
/// has no place for one, an office suite's lock file, a temporary file.
///
/// One that comes into being here is never sent, and one the server holds
/// that this device never had is never brought here (`LocalStatus::Ignored`).
/// Each device makes its own, so sending one only puts one computer's
/// settings onto every other, and makes a conflict of every pair.
pub fn is_system_file(name: &str) -> bool {
    let lower = name.to_lowercase();
    matches!(lower.as_str(), ".ds_store" | "thumbs.db" | "desktop.ini" | "icon\r")
        || name.starts_with("~$")
        || name.starts_with(".~lock")
        || name.starts_with("._")
        || lower.ends_with(".tmp")
}

/// A folder a volume keeps for itself at its root: the macOS event log,
/// search index, trash and versions store, the Windows recycle bin and
/// restore data, a freedesktop trash, an ext4 lost+found. Seen wherever a disk is the sync root
/// or is mounted inside it. Kept like [`is_system_file`], with everything in
/// it.
pub fn is_system_folder(name: &str) -> bool {
    let lower = name.to_lowercase();
    matches!(
        lower.as_str(),
        ".fseventsd"
            | ".spotlight-v100"
            | ".trashes"
            | ".temporaryitems"
            | ".documentrevisions-v100"
            | "$recycle.bin"
            | "system volume information"
            | ".trash"
            | "lost+found"
    ) || lower.starts_with(".trash-")
}

/// A path, relative to the sync root, that is a system file or folder or
/// lies inside a system folder: one a device keeps for itself.
pub fn is_system_path(path: &str, is_folder: bool) -> bool {
    let mut parts = path.split('/').filter(|p| !p.is_empty()).peekable();
    while let Some(part) = parts.next() {
        let last = parts.peek().is_none();
        if (!last || is_folder) && is_system_folder(part) {
            return true;
        }
        if last && !is_folder && is_system_file(part) {
            return true;
        }
    }
    false
}

/// Resolve a server name to what this filesystem should hold, ignoring
/// siblings (clash detection needs the sibling set — see [`resolve_siblings`]).
pub fn to_local_name(remote_name: &str, p: &Personality) -> LocalName {
    if remote_name.is_empty() {
        return LocalName::Unsyncable(UnsyncableReason::Empty);
    }
    if is_internal(remote_name) {
        // A real file named `.jd-tmp-x` would be indistinguishable from the
        // engine's own spool files, and the engine skips those. Refusing is the
        // honest answer; silently syncing it would mean silently losing it.
        return LocalName::Unsyncable(UnsyncableReason::ReservedPrefix);
    }

    // Composing is for a disk that decomposes anyway: there, the composed form
    // is what `read_dir` hands back, so recording it keeps the engine's idea of
    // the name and the disk's in step.
    //
    // On a disk that keeps the bytes it is given, composing invents a rename
    // nobody performs. The server holds `cafe` + combining-acute; this says the
    // local name should be the composed spelling; nothing renames the file,
    // because renaming a user's file to respell it is not something the engine
    // does. Every scan then finds the file missing from where it was recorded,
    // pairs it by content at the decomposed path, and reads that as the user
    // moving it — so the client asks the server to rename the file to the name
    // the server already has. The server answers `name_taken`, against the file
    // itself, and the client waits for a sibling that does not exist. The soak
    // rig held nineteen files that way, one op per accented name, forever.
    let normalized = if p.decomposes_unicode {
        nfc(remote_name)
    } else {
        remote_name.to_string()
    };
    let mut escaped = String::with_capacity(normalized.len());
    let mut reason: Option<EscapeReason> = None;

    for ch in normalized.chars() {
        if p.illegal_chars.contains(&ch) || (ch as u32) < 0x20 {
            escaped.push_str(&format!("%{:02X}", ch as u32));
            reason.get_or_insert(EscapeReason::IllegalCharacter);
        } else {
            escaped.push(ch);
        }
    }

    // A reserved DOS stem is reserved whatever follows it: `CON.txt` is still
    // the console. Escaping the first character is enough to break the match
    // while staying recognizable.
    if !p.reserved_stems.is_empty() {
        let stem = escaped.split('.').next().unwrap_or("").to_ascii_uppercase();
        if p.reserved_stems.contains(&stem.as_str()) {
            let mut chars = escaped.chars();
            let first = chars.next().unwrap_or('_');
            escaped = format!("%{:02X}{}", first as u32, chars.as_str());
            reason.get_or_insert(EscapeReason::ReservedStem);
        }
    }

    // Windows strips these on the way in, which would turn the file into a
    // different name than the server has and read as a rename on the next scan.
    if p.strips_trailing_dots_and_spaces {
        let trimmed = escaped.trim_end_matches(['.', ' ']);
        if trimmed.len() != escaped.len() {
            let stripped_count = escaped.len() - trimmed.len();
            let tail: String = escaped[trimmed.len()..]
                .chars()
                .map(|c| format!("%{:02X}", c as u32))
                .collect();
            escaped = format!("{}{}", trimmed, tail);
            let _ = stripped_count;
            reason.get_or_insert(EscapeReason::TrailingDotOrSpace);
        }
    }

    // `.` and `..` name this folder and the one above it on every disk, so an
    // item wearing one would be written somewhere other than its own place:
    // a `..` in another member's share, outside the sync folder (S46). Windows
    // has already escaped them as trailing dots; every other disk gets the
    // same spelling.
    if escaped == "." || escaped == ".." {
        escaped = escaped
            .chars()
            .map(|c| format!("%{:02X}", c as u32))
            .collect();
        reason.get_or_insert(EscapeReason::DotName);
    }

    if escaped.is_empty() {
        return LocalName::Unsyncable(UnsyncableReason::Empty);
    }
    if escaped.len() > p.max_name_bytes {
        return LocalName::Unsyncable(UnsyncableReason::NameTooLong {
            bytes: escaped.len(),
            limit: p.max_name_bytes,
        });
    }

    match reason {
        None => LocalName::AsIs(escaped),
        Some(r) => LocalName::Escaped {
            local: escaped,
            reason: r,
        },
    }
}

/// Whether a path relative to the sync root fits this filesystem's budget.
///
/// The root's own prefix is included by the caller — the same tree under
/// `C:\Users\a\Joinery Drive` and under `D:\jd` has different headroom, and the
/// user's answer to "it does not fit" depends on which one they are looking at.
pub fn path_fits(relative_path_bytes: usize, root_prefix_bytes: usize, p: &Personality) -> bool {
    // The `<` rather than `<=` accounts for the separator between the root and
    // the first component, which is one byte nobody counted.
    relative_path_bytes + root_prefix_bytes < p.max_path_bytes
}

/// One sibling's resolution within a folder, in server order.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct Resolved {
    pub remote_name: String,
    pub outcome: LocalName,
}

/// Resolve a folder's children together, so clashes can be detected.
///
/// Order matters and is the caller's: the first name to claim a key
/// materializes and every later claimant is refused. Feeding these in a stable
/// order (server id) means the same file wins on every device and after every
/// state rebuild — an unstable order would make two machines disagree about
/// which sibling is real.
pub fn resolve_siblings(remote_names: &[String], p: &Personality) -> Vec<Resolved> {
    // (key, winner's local name, winner's name as the server gave it). The
    // server's name is kept as well as the local one because the two answer
    // different questions: the local name says what the disk would have called
    // it, and the server's says whether these are genuinely the same name or
    // two spellings that a normalizing disk brought together.
    let mut claimed: Vec<(String, String, String)> = Vec::new();
    let mut out = Vec::with_capacity(remote_names.len());

    for name in remote_names {
        let outcome = to_local_name(name, p);
        let local = match &outcome {
            LocalName::AsIs(s) => s.clone(),
            LocalName::Escaped { local, .. } => local.clone(),
            LocalName::Unsyncable(_) => {
                out.push(Resolved {
                    remote_name: name.clone(),
                    outcome,
                });
                continue;
            }
        };

        let key = comparison_key(&local, p);
        if let Some((_, winner, winner_remote)) = claimed.iter().find(|(k, _, _)| *k == key) {
            // Distinguish "same letters, different case" from "different bytes,
            // same normalized form" — the user needs to know which, because the
            // fixes are different (rename one, or pick one spelling).
            let case_only = comparison_key(
                &local,
                &Personality {
                    case_insensitive: false,
                    ..*p
                },
            ) != comparison_key(
                winner,
                &Personality {
                    case_insensitive: false,
                    ..*p
                },
            );
            let reason = if name == winner_remote {
                // The SERVER's two names are byte-identical, so neither the
                // filesystem nor the spelling is involved and neither clash
                // describes it. Compared here rather than on the local names,
                // which is not the same question: a disk that normalizes turns
                // two spellings of `café` into one local name, and calling that
                // a duplicate would hide the only thing the user can act on.
                UnsyncableReason::DuplicateName {
                    with: winner.clone(),
                }
            } else if p.case_insensitive && case_only {
                UnsyncableReason::CaseClash {
                    with: winner.clone(),
                }
            } else {
                UnsyncableReason::UnicodeClash {
                    with: winner.clone(),
                }
            };
            out.push(Resolved {
                remote_name: name.clone(),
                outcome: LocalName::Unsyncable(reason),
            });
            continue;
        }

        claimed.push((key, local, name.clone()));
        out.push(Resolved {
            remote_name: name.clone(),
            outcome,
        });
    }

    out
}

/// The name a losing local version is preserved under.
///
/// Nothing is ever overwritten to resolve a conflict: the remote head keeps the
/// path the user knows, and the local version lands beside it under a name that
/// says what it is, when it happened, and which machine it came from. `suffix`
/// disambiguates repeats within the same day.
///
/// The result is legal on every filesystem the engine supports, and that is
/// load-bearing rather than tidy. A conflict copy is written to this disk and
/// then deliberately left for the scanner to adopt as a new file -- that is how
/// it reaches the server. The scanner reads it under the name the DISK holds,
/// and `to_local_name` has no inverse: the mapping on an entry is authoritative
/// precisely because an escape cannot be reliably undone, and a user is entitled
/// to a file genuinely called `%43ON.txt`. So a conflict copy that needed
/// escaping would be adopted under its escaped spelling and uploaded as that,
/// putting the escape on the server as a real name for ever.
///
/// The engine chooses these names, so it chooses ones that never need escaping.
/// A name inheriting a reserved DOS stem or a forbidden character from the file
/// it copies is normalized here, once, rather than being escaped differently on
/// every disk that holds it. Ordinary names are untouched.
pub fn conflict_copy_name(name: &str, date: &str, device: &str, suffix: u32) -> String {
    let (stem, ext) = split_extension(name);
    let stem = strip_conflict_markers(stem);
    let n = if suffix <= 1 {
        String::new()
    } else {
        format!(" {}", suffix)
    };
    let assembled = match ext {
        Some(e) => format!(
            "{} (conflicted copy {} from {}){}.{}",
            stem, date, device, n, e
        ),
        None => format!("{} (conflicted copy {} from {}){}", stem, date, device, n),
    };
    // Windows is the strictest of the supported personalities on name SHAPE --
    // its illegal set covers POSIX's, it is the only one with reserved stems,
    // and the only one that strips trailing dots and spaces. A name it accepts
    // as-is is accepted as-is everywhere.
    match to_local_name(&assembled, &crate::Personality::windows()) {
        LocalName::AsIs(_) => assembled,
        LocalName::Escaped { local, .. } => local,
        // Nothing here can make it materializable, and inventing a different
        // name would hide that. The caller's existing unsyncable path is the
        // honest answer and it already exists.
        LocalName::Unsyncable(_) => assembled,
    }
}

/// The same name under a number: `report.txt` at 2 is `report (2).txt`.
///
/// For the one case where two files really do hold one name and neither is a
/// conflicted version of the other. Inside a vault the server stores an opaque
/// per-file title and enforces uniqueness on that, which is unique by
/// construction -- so it cannot refuse a duplicate real name, and two files can
/// end up called the same thing in one folder. Whichever loses is renamed like
/// this, and the number is the plainest thing a person could be shown: it is
/// what a filesystem does when you copy a file next to itself.
///
/// Deliberately not `conflict_copy_name`. A conflict copy says two people
/// edited one file at once, which is not what happened and would send the user
/// looking for a disagreement that does not exist.
///
/// Any existing ` (n)` is replaced rather than appended to, so renaming twice
/// cannot produce `report (2) (3).txt`.
///
/// Normalized to a spelling every supported filesystem accepts, for the same
/// reason `conflict_copy_name` is: a name the engine mints for a file that then
/// lands on a disk which has to escape it is adopted back under the escaped
/// spelling, and the escape becomes a real name on the server. `a:b.txt` at 2
/// is otherwise `a:b (2).txt`, which no Windows volume will hold.
pub fn numbered_name(name: &str, n: u32) -> String {
    let (stem, ext) = split_extension(name);
    let stem = strip_number(stem);
    let assembled = match ext {
        Some(e) => format!("{stem} ({n}).{e}"),
        None => format!("{stem} ({n})"),
    };
    match to_local_name(&assembled, &crate::Personality::windows()) {
        LocalName::AsIs(_) => assembled,
        LocalName::Escaped { local, .. } => local,
        LocalName::Unsyncable(_) => assembled,
    }
}

/// The stem with a trailing ` (n)` removed, if it has one.
fn strip_number(stem: &str) -> &str {
    let Some(open) = stem.rfind(" (") else {
        return stem;
    };
    let inner = &stem[open + 2..];
    let Some(digits) = inner.strip_suffix(')') else {
        return stem;
    };
    if digits.is_empty() || !digits.bytes().all(|b| b.is_ascii_digit()) {
        return stem;
    }
    &stem[..open]
}

/// The stem with any conflict-copy marker chain removed.
///
/// A conflict copy can itself lose a conflict, and naming the result by
/// appending again has no fixed point: three devices each preserving the
/// other's copy produce a name nobody has seen before on every single pass, so
/// the plan is different every time and the fleet never settles. A long
/// hostile sweep found one at six markers deep and still growing —
/// `slot-3 (conflicted copy … from c) (conflicted copy … from b) … .dat` —
/// with every device replanning an upload for a name it had just invented.
///
/// Cutting at the FIRST marker is what makes it stable: however deep the chain
/// goes, every device reduces it to the same base, so the name a conflict
/// produces depends only on the file, the day and the device — and repeats
/// within a day are what the numeric suffix is for. The lost history is no
/// loss: the marker that matters is the one for the conflict happening now,
/// and the copies it replaced are still sitting beside it under their own
/// names.
fn strip_conflict_markers(stem: &str) -> &str {
    const MARK: &str = " (conflicted copy ";
    match stem.find(MARK) {
        // Only when the marker actually closes. A file a person named
        // `notes (conflicted copy of the minutes.txt` is their name, not ours.
        Some(at) if stem[at..].contains(')') => &stem[..at],
        _ => stem,
    }
}

/// Split a filename into stem and extension, treating a leading dot as part of
/// the stem (`.bashrc` has no extension, `archive.tar.gz` extends with `gz`).
pub fn split_extension(name: &str) -> (&str, Option<&str>) {
    match name.rfind('.') {
        Some(idx) if idx > 0 && idx + 1 < name.len() => (&name[..idx], Some(&name[idx + 1..])),
        _ => (name, None),
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn plain_names_pass_through() {
        for p in [
            Personality::linux(),
            Personality::macos(),
            Personality::windows(),
        ] {
            assert_eq!(
                to_local_name("Report.txt", &p),
                LocalName::AsIs("Report.txt".into())
            );
        }
    }

    #[test]
    fn a_decomposed_server_name_is_left_alone_where_the_disk_will_keep_it() {
        // The engine may only ask for a spelling the disk will still be holding
        // when it looks again. ext4, APFS and NTFS keep what they are given, so
        // the server's spelling is the local name and there is nothing to map.
        //
        // Composing here is not cosmetic. Nothing renames the file to match, so
        // the next scan finds it missing from the composed path, pairs it by
        // content at the decomposed one, and calls that a move by the user — and
        // the client asks the server to rename the file to the name it already
        // has. That comes back `name_taken`, against the file itself, and is
        // retried until somebody looks.
        for p in [
            Personality::linux(),
            Personality::macos(),
            Personality::windows(),
        ] {
            assert_eq!(
                to_local_name("cafe\u{301} notes.txt", &p),
                LocalName::AsIs("cafe\u{301} notes.txt".into()),
                "a preserving volume gets the server's spelling"
            );
        }
    }

    #[test]
    fn a_decomposing_volume_is_told_the_composed_name() {
        // The other half: HFS+ will decompose whatever it is handed and hand
        // back the decomposed form, which `OsVfs` composes on the way in. The
        // composed spelling is therefore the one that matches what the engine
        // will see, and recording it is what stops the round trip reading as a
        // rename.
        assert_eq!(
            to_local_name("cafe\u{301} notes.txt", &Personality::hfs_plus()),
            LocalName::AsIs("caf\u{e9} notes.txt".into())
        );
    }

    #[test]
    fn windows_escapes_illegal_characters_linux_does_not() {
        assert_eq!(
            to_local_name("Q3: final.xlsx", &Personality::windows()),
            LocalName::Escaped {
                local: "Q3%3A final.xlsx".into(),
                reason: EscapeReason::IllegalCharacter,
            }
        );
        assert_eq!(
            to_local_name("Q3: final.xlsx", &Personality::linux()),
            LocalName::AsIs("Q3: final.xlsx".into())
        );
    }

    #[test]
    fn reserved_stems_are_escaped_with_any_extension() {
        let p = Personality::windows();
        assert!(matches!(
            to_local_name("CON", &p),
            LocalName::Escaped {
                reason: EscapeReason::ReservedStem,
                ..
            }
        ));
        assert!(matches!(
            to_local_name("con.txt", &p),
            LocalName::Escaped {
                reason: EscapeReason::ReservedStem,
                ..
            }
        ));
        // Not reserved: a longer stem that merely starts with one.
        assert_eq!(
            to_local_name("CONTRACT.txt", &p),
            LocalName::AsIs("CONTRACT.txt".into())
        );
    }

    #[test]
    fn trailing_dots_and_spaces_are_escaped_on_windows_only() {
        assert!(matches!(
            to_local_name("report.", &Personality::windows()),
            LocalName::Escaped {
                reason: EscapeReason::TrailingDotOrSpace,
                ..
            }
        ));
        assert_eq!(
            to_local_name("report.", &Personality::linux()),
            LocalName::AsIs("report.".into())
        );
    }

    /// `.` and `..` are never a name a disk holds as one: on every platform
    /// they come out escaped, the same spelling Windows gives them, so a
    /// folder called `..` stays inside the sync folder (S46).
    #[test]
    fn a_name_of_only_dots_is_escaped_on_every_disk() {
        for p in [
            Personality::linux(),
            Personality::macos(),
            Personality::hfs_plus(),
            Personality::windows(),
        ] {
            for (name, local) in [(".", "%2E"), ("..", "%2E%2E")] {
                match to_local_name(name, &p) {
                    LocalName::Escaped { local: got, .. } => assert_eq!(got, local, "{name:?}"),
                    other => panic!("{name:?} must be escaped, got {other:?}"),
                }
            }
        }
        // More dots than two is an ordinary name everywhere but Windows.
        assert_eq!(
            to_local_name("...", &Personality::linux()),
            LocalName::AsIs("...".into())
        );
        assert_eq!(
            to_local_name(".hidden", &Personality::linux()),
            LocalName::AsIs(".hidden".into())
        );
    }

    #[test]
    fn the_engines_own_prefix_is_refused() {
        assert_eq!(
            to_local_name(".jd-tmp-abc", &Personality::linux()),
            LocalName::Unsyncable(UnsyncableReason::ReservedPrefix)
        );
    }

    #[test]
    fn overlong_names_are_unsyncable_not_truncated() {
        let long = "a".repeat(300);
        assert!(matches!(
            to_local_name(&long, &Personality::linux()),
            LocalName::Unsyncable(UnsyncableReason::NameTooLong { .. })
        ));
    }

    #[test]
    fn nfc_and_nfd_spellings_share_a_comparison_key() {
        let composed = "caf\u{e9}.txt";
        let decomposed = "cafe\u{301}.txt";
        assert_ne!(composed, decomposed);
        let p = Personality::macos();
        assert_eq!(comparison_key(composed, &p), comparison_key(decomposed, &p));
    }

    #[test]
    fn case_clash_refuses_the_second_sibling_only_where_case_is_ignored() {
        let names = vec!["Report.txt".to_string(), "report.txt".to_string()];

        let mac = resolve_siblings(&names, &Personality::macos());
        assert_eq!(mac[0].outcome, LocalName::AsIs("Report.txt".into()));
        assert!(matches!(
            &mac[1].outcome,
            LocalName::Unsyncable(UnsyncableReason::CaseClash { with }) if with == "Report.txt"
        ));

        // On Linux both are real, distinct files.
        let linux = resolve_siblings(&names, &Personality::linux());
        assert!(matches!(linux[0].outcome, LocalName::AsIs(_)));
        assert!(matches!(linux[1].outcome, LocalName::AsIs(_)));
    }

    #[test]
    fn unicode_clash_is_reported_as_such_not_as_a_case_clash() {
        // On a volume that ignores the spelling, the two are one slot, and the
        // loser has to say WHICH kind of clash it lost -- the user renames a
        // file over this, and renaming the case of a name that clashed on its
        // accents fixes nothing.
        let names = vec!["caf\u{e9}.txt".to_string(), "cafe\u{301}.txt".to_string()];
        let out = resolve_siblings(&names, &Personality::macos());
        assert!(matches!(out[0].outcome, LocalName::AsIs(_)));
        assert!(matches!(
            &out[1].outcome,
            LocalName::Unsyncable(UnsyncableReason::UnicodeClash { .. })
        ));
    }

    #[test]
    fn two_spellings_of_one_word_are_two_files_where_the_volume_says_they_are() {
        // ext4 compares bytes, so a user may quite reasonably have both -- and
        // NTFS compares UTF-16 code units, so may a Windows user. Parking one
        // of them `UnicodeClash` tells them it cannot exist here, which is
        // untrue, and it never appears. The platform sweep found this on Linux,
        // the filesystem with no naming restrictions at all.
        let names = vec!["caf\u{e9}.txt".to_string(), "cafe\u{301}.txt".to_string()];
        for p in [Personality::linux(), Personality::windows()] {
            let out = resolve_siblings(&names, &p);
            assert!(
                matches!(out[0].outcome, LocalName::AsIs(_))
                    && matches!(out[1].outcome, LocalName::AsIs(_)),
                "both spellings should be held as they are: {:?}",
                out.iter().map(|r| &r.outcome).collect::<Vec<_>>()
            );
        }
    }

    #[test]
    fn two_identical_names_are_a_duplicate_and_not_a_unicode_clash() {
        // What the server hands over when it has taken two live files with one
        // name in one folder. Reported as a unicode clash for most of this
        // engine's life, which sent every investigation looking at NFC and NFD
        // for names like `app.db-wal` that hold nothing but ASCII.
        let names = vec!["app.db-wal".to_string(), "app.db-wal".to_string()];
        let out = resolve_siblings(&names, &Personality::linux());
        assert!(matches!(out[0].outcome, LocalName::AsIs(_)));
        assert!(matches!(
            &out[1].outcome,
            LocalName::Unsyncable(UnsyncableReason::DuplicateName { with }) if with == "app.db-wal"
        ));
    }

    #[test]
    fn sibling_resolution_is_order_stable() {
        // The same input order must always produce the same winner, on every
        // device — otherwise two machines disagree about which file is real.
        let names = vec![
            "A.txt".to_string(),
            "a.txt".to_string(),
            "a.TXT".to_string(),
        ];
        let first = resolve_siblings(&names, &Personality::windows());
        let second = resolve_siblings(&names, &Personality::windows());
        assert_eq!(first, second);
        assert!(matches!(first[0].outcome, LocalName::AsIs(_)));
        assert!(matches!(first[1].outcome, LocalName::Unsyncable(_)));
        assert!(matches!(first[2].outcome, LocalName::Unsyncable(_)));
    }

    #[test]
    fn a_deep_tree_from_a_mac_does_not_fit_a_windows_path_budget() {
        // Every name in it is legal; the problem is only where it sits. The two
        // are reported separately because the fixes are different.
        let deep = 400;
        let win = Personality {
            max_path_bytes: 260,
            ..Personality::windows()
        };
        assert!(!path_fits(deep, 24, &win));
        assert!(path_fits(deep, 24, &Personality::linux()));
    }

    #[test]
    fn the_root_prefix_counts_against_the_budget() {
        let p = Personality {
            max_path_bytes: 100,
            ..Personality::windows()
        };
        assert!(path_fits(50, 40, &p));
        // Same file, root moved somewhere with a longer name: no longer fits.
        assert!(!path_fits(50, 60, &p));
    }

    #[test]
    fn a_duplicate_is_numbered_the_way_a_filesystem_would() {
        assert_eq!(numbered_name("report.txt", 2), "report (2).txt");
        assert_eq!(numbered_name("Makefile", 2), "Makefile (2)");
        assert_eq!(numbered_name("a.b.c", 3), "a.b (3).c");
    }

    #[test]
    fn numbering_a_numbered_name_replaces_the_number() {
        // Otherwise a file that loses the same clash twice becomes
        // `report (2) (3).txt`, and a third time is worse. Every device has to
        // arrive at the same name from the same starting point, and a name that
        // grows each time it is computed never settles.
        assert_eq!(numbered_name("report (2).txt", 3), "report (3).txt");
        assert_eq!(numbered_name("report (2).txt", 2), "report (2).txt");
    }

    #[test]
    fn a_name_that_merely_ends_in_brackets_is_left_alone() {
        // `notes (draft).txt` is what the user called it, not a number this
        // code put there.
        assert_eq!(numbered_name("notes (draft).txt", 2), "notes (draft) (2).txt");
        assert_eq!(numbered_name("notes ().txt", 2), "notes () (2).txt");
    }

    #[test]
    fn conflict_copies_are_named_for_when_and_where() {
        assert_eq!(
            conflict_copy_name("Report.xlsx", "2026-07-16", "MacBook", 1),
            "Report (conflicted copy 2026-07-16 from MacBook).xlsx"
        );
        assert_eq!(
            conflict_copy_name("Report.xlsx", "2026-07-16", "MacBook", 2),
            "Report (conflicted copy 2026-07-16 from MacBook) 2.xlsx"
        );
        assert_eq!(
            conflict_copy_name("Makefile", "2026-07-16", "PC", 1),
            "Makefile (conflicted copy 2026-07-16 from PC)"
        );
    }

    #[test]
    fn a_conflict_copy_never_needs_escaping_anywhere() {
        // A conflict copy is written to this disk and then left for the scanner
        // to adopt as a new file -- that is how it reaches the server. The
        // scanner reads it under the name the DISK holds, and an escape has no
        // inverse, so a conflict copy that needed escaping would go up under its
        // escaped spelling and become a real server name for ever. Three sweep
        // seeds were exactly that: servers holding %43ON.12.txt and a%3Ab-37.txt
        // as genuine names.
        for hostile in [
            "CON.12.txt",          // a reserved DOS stem, reserved whatever follows
            "a:b-37.txt",          // a character Windows refuses outright
            "notes-30.",           // a trailing dot Windows strips behind your back
            "memo-47 ",            // a trailing space, the same trap
        ] {
            let copy = conflict_copy_name(hostile, "2026-07-31", "pc", 1);
            let numbered = numbered_name(hostile, 2);
            for p in [
                Personality::windows(),
                Personality::fat32(),
                Personality::linux(),
                Personality::macos(),
                Personality::hfs_plus(),
            ] {
                assert!(
                    matches!(to_local_name(&copy, &p), LocalName::AsIs(_)),
                    "the conflict copy of {hostile:?} is {copy:?}, which this \
                     filesystem would have to escape -- and the escape is what \
                     ends up on the server"
                );
                assert!(
                    matches!(to_local_name(&numbered, &p), LocalName::AsIs(_)),
                    "the numbered name of {hostile:?} is {numbered:?}, which \
                     this filesystem would have to escape -- same leak, and \
                     numbered names reach the disk the same way"
                );
            }
        }
    }

    #[test]
    fn making_conflict_names_safe_leaves_ordinary_ones_alone() {
        // The normalization is for names that inherit hostility, not a tax on
        // every conflict copy the user ever sees.
        assert_eq!(
            conflict_copy_name("Quarterly Report (final).xlsx", "2026-07-16", "MacBook", 1),
            "Quarterly Report (final) (conflicted copy 2026-07-16 from MacBook).xlsx"
        );
        assert_eq!(
            conflict_copy_name("caf\u{e9}-9.txt", "2026-07-16", "pc", 1),
            "caf\u{e9}-9 (conflicted copy 2026-07-16 from pc).txt"
        );
    }

    #[test]
    fn a_conflict_copy_of_a_conflict_copy_does_not_stack_markers() {
        // The name a third device produces from a chain two deep is the name
        // any device produces from the original. Without that there is no fixed
        // point: each pass invents a name nobody has seen, replans an upload
        // for it, and the fleet never goes quiet.
        let once = conflict_copy_name("slot-3.dat", "2026-07-31", "a", 1);
        let twice = conflict_copy_name(&once, "2026-07-31", "b", 1);
        let thrice = conflict_copy_name(&twice, "2026-07-31", "c", 1);
        assert_eq!(twice, "slot-3 (conflicted copy 2026-07-31 from b).dat");
        assert_eq!(thrice, "slot-3 (conflicted copy 2026-07-31 from c).dat");
        assert_eq!(
            thrice,
            conflict_copy_name("slot-3.dat", "2026-07-31", "c", 1),
            "however deep the chain, every device reduces it to the same base"
        );

        // The numeric suffix still disambiguates repeats within a day, and is
        // not mistaken for part of the chain.
        assert_eq!(
            conflict_copy_name(&thrice, "2026-07-31", "c", 2),
            "slot-3 (conflicted copy 2026-07-31 from c) 2.dat"
        );

        // A name of the user's own that merely starts like a marker is theirs.
        assert_eq!(
            conflict_copy_name("notes (conflicted copy of the minutes.txt", "2026-07-31", "a", 1),
            "notes (conflicted copy of the minutes (conflicted copy 2026-07-31 from a).txt"
        );
    }

    #[test]
    fn extension_splitting_handles_dotfiles_and_multi_dots() {
        assert_eq!(
            split_extension("archive.tar.gz"),
            ("archive.tar", Some("gz"))
        );
        assert_eq!(split_extension(".bashrc"), (".bashrc", None));
        assert_eq!(split_extension("Makefile"), ("Makefile", None));
        assert_eq!(split_extension("trailing."), ("trailing.", None));
    }
    #[test]
    fn system_files_and_folders_are_told_from_the_users() {
        for name in [".DS_Store", "Thumbs.db", "thumbs.db", "desktop.ini", "Desktop.ini", "Icon\r",
            "~$port 1.docx", ".~lock.sheet.ods#", "._photo.jpg", "a.tmp", "tmp0001.TMP"]
        {
            assert!(is_system_file(name), "{name:?}");
        }
        for name in ["Report.docx", "DS_Store", "Icon", "notes.tmp.txt", "shot.psd.tmp1453", "~doc.txt", "a.ds_store"] {
            assert!(!is_system_file(name), "{name:?}");
        }
        for name in [".fseventsd", ".Spotlight-V100", ".Trashes", "$RECYCLE.BIN", "$Recycle.Bin", ".Trash-1000"] {
            assert!(is_system_folder(name), "{name:?}");
        }
        for name in ["Trash", "fseventsd", "Docs.tmp", "Recycle"] {
            assert!(!is_system_folder(name), "{name:?}");
        }
        assert!(is_system_path("Disk/.fseventsd/fseventsd-uuid", false));
        assert!(is_system_path("Docs/.DS_Store", false));
        assert!(!is_system_path("Docs.tmp/a.txt", false));
        assert!(!is_system_path("Docs.tmp", true));
        assert!(!is_system_path("Thumbs.db", true));
    }
}
