# Task 13: Fix archive creation

- **Priority:** P2 bug / performance
- **Depends on:** 04
- **Files:** `modules/Fs/Services/FileSystemService.php` (`archive`, `addDirToZip`), `modules/Fs/Dto/ArchiveResultData.php`, `modules/Fs/Dto/FsItemData.php` (`fromArchiveResultData`), `api/Controllers/FileSystemController.php` (`archive`)

## Problems

1. **Every file is loaded into memory.** Both `archive()` and `addDirToZip()` do `$content = $this->wpfs->get_contents( $path ); $zip->addFromString( $name, $content );`. Archiving a 2 GB backup or video exhausts `memory_limit`. `ZipArchive::addFile( $absPath, $entryName )` streams from disk when `close()` is called.
2. **The `close()` result is ignored.** `ZipArchive::close()` is where the actual write happens, and it can fail (disk full, permissions). The method returns success regardless.
3. **Wrong URL.** It's built as `wp_upload_dir()['baseurl'] . '/' . basename( $destination )`, which is only correct if the zip sits directly in the uploads root. The controller discards it today (`FsItemData::fromArchiveResultData` uses `file` and `type` only), so either compute it correctly with the same path → URL helper used for uploads, or drop it from `ArchiveResultData`.
4. **Order of checks leaks information.** `file_exists( $destination )` runs before the sandbox check, so a caller can probe for files outside the sandbox (409 vs 403). Order should be: validate → resolve/authorise → exists → act.
5. **Symlink loops.** `addDirToZip` recurses with no depth or visited-set guard, so symlink loops recurse forever. Don't follow directory symlinks, or track visited real paths.
6. **Self-inclusion.** If the destination zip lies inside a directory being archived, the partially written zip can be included in itself. Skip the destination path while walking.
7. **Silent drops.** Paths that are missing or outside the sandbox are skipped without being reported. If **all** paths are skipped, an empty zip is created and reported as success. Return 400 when nothing valid remains. Otherwise either reject the whole request on the first invalid path (recommended: simpler and safer) or report skipped paths in the response.
8. **Name collisions.** Two input paths with the same basename (`/a/readme.txt`, `/b/readme.txt`) silently overwrite each other inside the zip. Detect this and either rename (`readme (2).txt`) or reject.
9. **Destination isn't validated.** Require a `.zip` extension, and require that the parent directory exists (or create it; decide).
10. **No size limit.** Add a filterable limit on total input size and file count, mirroring task 05's extract limits.
11. **Uses `ZipArchive::CREATE` only.** It works because existence is checked first, but `ZipArchive::CREATE | ZipArchive::EXCL` makes the "must not exist" rule atomic.

## Required changes

Fix all of the above. Keep the walk going through the `WP_Filesystem` `dirlist` for listing, but use the resolved absolute paths with `addFile`. Note for task 14: `ZipArchive` needs direct filesystem access anyway.

## Acceptance criteria (unit tests)

- [ ] Archiving a directory tree with nested folders produces a zip whose entry list matches the tree.
- [ ] A file larger than `memory_limit` is not loaded into memory. At minimum, assert `addFile` is used (no `get_contents` call remains in `archive`/`addDirToZip`).
- [ ] A symlink loop terminates (skip on Windows if needed).
- [ ] Destination inside an archived directory → the zip doesn't contain itself.
- [ ] All paths invalid → 400, and no zip file is left behind.
- [ ] Destination without `.zip` → 400. Destination exists → 409.
- [ ] A forced `close()` failure → 500, and the partial file is removed.

## Verification

- `composer test`

## Notes from previous sessions

- (Batch 3, task 04) Item 4 (order of checks) is done: `archive()` now resolves the destination and **every** path before `file_exists( $destination )`. Behaviour change: a non-string, empty or out-of-sandbox entry in `paths` now fails the whole request (400 / 403) instead of being skipped silently. Paths that don't exist are still skipped.
- (Batch 5, task 07) `archive()` now refuses (403) a destination that is protected or has a blocked type (`checkCreate`, so `a.php` is refused; `.zip` is fine) and any source for which `checkReadInto()` fails (`wp-config.php`, or the root, which contains it). **Not covered:** `addDirToZip()` follows symlinks inside archived directories, so a directory holding a symlink to `wp-config.php` (or to the root) would still put it in the zip; consider skipping symlinks (or checking `realpath()` of each entry with `PathPolicy::checkReadInto()`).
