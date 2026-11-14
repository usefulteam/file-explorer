# Task 14: Make filesystem access consistent (WP_Filesystem vs direct PHP)

- **Priority:** P2 robustness
- **Depends on:** 05, 11, 12, 13 (they reshape most of the calls this task audits)
- **Files:** `modules/Fs/Services/FileSystemService.php` (`__construct` and every native filesystem call), `modules/Fs/Dto/FsItemData.php` (`fromWpUploadResultData` uses `fileperms`/`filesize`/`filemtime`)

## Context

The service gets `$wp_filesystem` (a `WP_Filesystem_Base`), which may be the **direct**, **ftpext**, **ftpsockets** or **ssh2** implementation depending on server ownership and the `FS_METHOD` constant. But it also calls native PHP directly: `realpath`, `file_exists`, `fileperms`, `filesize`, `filemtime`, `file_put_contents`, `unlink`, and `ZipArchive` on real paths.

## Problems

1. **Mixed layers.** On a non-direct method, `wpfs` operations act as the FTP/SSH user through the FTP root path (which may differ from ABSPATH; see `$wp_filesystem->abspath()`), while native calls act as the PHP user on local paths. Ownership, permissions and paths can all disagree.
2. **Unchecked initialisation.** In the constructor:

   ```php
   global $wp_filesystem;
   if ( ! $wp_filesystem ) { WP_Filesystem(); }
   $this->wpfs = $wp_filesystem;   // typed WP_Filesystem_Base
   ```

   `WP_Filesystem()` returns `false` and leaves `$wp_filesystem` null when credentials are required (non-direct with no stored credentials). Assigning null to the typed readonly property throws a TypeError, so every REST request (see task 15) fatals.
3. **`$wp_filesystem->errors`** (a `WP_Error`) is never checked after initialisation.

## Required changes

1. Decide the supported mode. **Recommended:** support only the **direct** method, because ZipArchive, `wp_handle_upload` and realpath-based sandboxing all need it anyway.
   - Check `get_filesystem_method() === 'direct'` and that `WP_Filesystem()` returns `true`.
   - Otherwise, make every endpoint return 503 `filesystem_unavailable` with a clear message ("This plugin requires direct filesystem access (FS_METHOD=direct)").
   - Do this lazily (when the service is first used), not in a constructor that runs on every request.
2. If direct-only is accepted, keep using `wpfs` for its convenience methods but document the assumption on the class. Native calls are then acceptable. Remove any comments that suggest FTP support.
3. If the user prefers supporting non-direct methods (ask; don't assume), every native call must be replaced by its `wpfs` equivalent (`exists`, `is_dir`, `size`, `mtime`, `getchmod`, `put_contents`), paths must be translated with `$wpfs->find_folder()` / `abspath()`, and ZipArchive needs a temp-copy workflow. This is a much bigger task; split it out if chosen.
4. `FsItemData::fromWpUploadResultData` shouldn't construct a new `FileSystemService` or call `fileperms` on its own. Move the stat logic into the service's `buildItemData()` (from task 11) and have the controller or service pass a finished `FsItemData`. DTOs should be dumb.

## Acceptance criteria

- [ ] With `get_filesystem_method()` mocked to `'ftpext'`, every endpoint returns 503 `filesystem_unavailable`, and nothing fatals.
- [ ] With `WP_Filesystem()` mocked to return `false`, the same thing happens.
- [ ] No DTO class touches the filesystem or constructs a service (`grep -n "fileperms\|filesize\|filemtime\|new FileSystemService" modules/Fs/Dto` returns nothing).
- [ ] The class docblock of `FileSystemService` states the direct-filesystem requirement.

## Verification

- `composer test`

## Notes from previous sessions

- (Batch 4, task 05) `extractArchive()` branches on `$this->wpfs->method === 'direct'`: direct opens the zip in place and streams entries with native `fopen()` + `stream_copy_to_stream()` (`writeZipEntry()`). Other transports copy the zip to a `wp_tempnam()` file (removed in a `finally`) and write with `getFromIndex()` + `$wpfs->put_contents()`. Conflict and size checks use `$wpfs`, and the symlink containment check uses native `realpath()` (`realAncestor()`). Directories are created with the new private `makeDirectory()` (recursive `$wpfs->mkdir`), which could replace the unused `ensureDirectory()`/`wp_mkdir_p`.
- (Batch 6, tasks 08/11) New helpers mix layers on purpose: `scanTree()` lists with `$wpfs->dirlist()` but detects symlinks with native `is_link()`; `deleteLink()` uses native `unlink()`/`rmdir()`; `buildItemData()` reads native `fileperms()`/`filesize()`/`filemtime()`; `delete()`, `checkReplace()` and `writeReplacing()` call `is_link()`. Everything else (chmod, mkdir, copy, move, delete of files/dirs) goes through `$wpfs`. On FTP/SSH transports `is_link()` sees nothing (no local path), so symlink safety there depends on the transport. `copyTree()` replaces WP core `copy_dir()` (which follows symlinks); keep it on `$wpfs`.
- (Batch 7, task 13) `archive()` now lists with `scanTree()` (WP_Filesystem `dirlist`) but writes with `ZipArchive::addFile()` on the resolved absolute paths, which needs direct local filesystem access whatever `$wpfs->method` is (same as extraction). It also uses `is_link()`, `filesize()` and `is_file()`/`unlink()` (partial-zip cleanup) directly. `scanTree()` now also reports Windows junctions as `'l'` (PHP's `is_link()` is false for them; detected with `realpath()`, Windows only), so recursive delete/copy/chmod no longer descend into junctions either. `FileSystemService` has a new optional 3rd constructor arg `zipFactory` (`@internal` test seam). Uploads (task 12) still go through `wp_handle_upload()`; the policy re-check deletes refused files with `$wpfs->delete()`.
- (Batch 8, task 14, done) The user chose **direct-only**. `FileSystemService::fromWordPress()` (static factory) loads `file.php`, requires `get_filesystem_method() === 'direct'`, runs `WP_Filesystem()` only if the global isn't set, and refuses a global of another method or with `errors`. It returns 503 `filesystem_unavailable` (`FileSystemService::unavailableError()`) otherwise. The constructor now **requires** a `WP_Filesystem_Base` and throws `InvalidArgumentException` for a non-direct one. The controller builds the service lazily in `fs()` (memoised, error too) and returns the 503 from every endpoint. The FTP temp-copy branch of `extractArchive()` and the `put_contents` branch of `writeZipEntry()` are gone; the old `testTempFileIsRemovedForNonDirectFilesystems` was replaced by `testNonDirectFilesystemIsRefused`. Upload/archive item data now comes from the new public `FileSystemService::resultItemData()` (uses `buildItemData()`, which gained a `$mime` param); `FsItemData::fromWpUploadResultData()` / `fromArchiveResultData()` were removed and `UploadItemResultData::fromResult()` takes `FsItemData|WP_Error`. `ensureDirectory()` / `getFileNameWithoutExt()` are still unused (left for task 16).
