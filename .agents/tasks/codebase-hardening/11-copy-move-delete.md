# Task 11: Fix copy / move / delete correctness

- **Priority:** P1 bug
- **Depends on:** 04 (resolver; don't reintroduce `pathAllowed`)
- **Files:** `modules/Fs/Services/FileSystemService.php` (`copy`, `move`, `delete`, `rename`), `api/ApiRoutes.php` (delete args, if a `recursive` param is added), project root `README.md` (copy/move/delete sections)

## Problems

1. **Failures are reported as success.** In `copy()` and `move()`:

   ```php
   if ( ! $success ) {
       new WP_Error( code: 'copy_failed', ... );   // missing `return`
   }
   ```

   Execution continues, `fileperms()`, `filesize()` and `filemtime()` run on a path that doesn't exist (PHP warnings), and the API returns 200 "copied successfully" with null fields.
2. **`overwrite` does nothing.** Both methods return 409 `target_exists` when the destination exists, **before** passing `$overwrite` to `wpfs->copy` / `wpfs->move`. So `overwrite=true` never has any effect, although the route and README advertise it.
3. **Copying a directory always fails.** `WP_Filesystem_Direct::copy()` uses PHP `copy()`, which only handles files. The README documents directory copy. Use WP core `copy_dir( $from, $to )` from `wp-admin/includes/file.php` for directories (it creates `$to` first if needed, recurses, and works through `$wp_filesystem`).
4. **Copying or moving a directory into itself.** `/a` → `/a/b` must be rejected with a 400 before attempting it; for copy it would recurse forever.
5. **`move()` handles input inconsistently.** It never calls `wp_normalize_path`, and it runs `pathAllowed` before the empty checks. Task 04 should already route this through the resolver; make sure the order is validate → resolve → authorise → exists → act.
6. **`delete()` can't delete non-empty directories** because it hard-codes `recursive: false`, but the README says "Delete a directory". Decide and document:
   - **Recommended:** add a `recursive` boolean param (default `false`). With `false` on a non-empty directory, return 409 `directory_not_empty`, not a generic 500.
   - Refuse to delete the sandbox root itself (`/` or `''`) with a 400, regardless of `recursive`.
7. **Duplicated response building.** `rename`, `copy` and `move` (and `chmod`, task 08) all repeat the same 10-line `fileperms`/`filesize`/`filemtime` → `FsItemData` block. Extract `private function buildItemData( string $absPath ): FsItemData` that calls `clearstatcache( true, $absPath )`, uses the `type` vocabulary chosen in task 10, and reports size only for files (`null` for directories). If task 08 already added it, reuse it.
8. **`rename()` and the `new_name` value.** `sanitize_file_name()` can return an empty or changed name (e.g. `'..'` → `''`). After sanitising, if the result is empty, return a 400. If it differs from the input, either reject it or proceed and make sure the response shows the final name. Pick one and document it. Also reject names containing `/` or `\` before sanitising.

## Out of scope

- Protected paths and blocked extensions (task 07).
- Making non-direct filesystems consistent (task 14).

## Acceptance criteria (unit tests)

- [ ] A forced copy or move failure (e.g. a read-only destination directory, or a mocked `wpfs`) returns 500 `copy_failed` / `move_failed`.
- [ ] `overwrite=false` with an existing destination → 409. `overwrite=true` replaces it, both for a file and for a directory.
- [ ] Copying a directory tree works, and the contents match.
- [ ] Copying or moving `/a` into `/a/sub` → 400.
- [ ] Deleting a non-empty directory without `recursive` → 409. With `recursive=true` it's deleted. Deleting `/` → 400.
- [ ] Renaming to `..` → 400.
- [ ] There's no duplicated stat block. `buildItemData` is used by rename, copy and move (and chmod if task 08 is done).

## Verification

- `composer test`

## Notes from previous sessions

- (Batch 3, task 04) All four methods now run validate (`=== ''`) → authorise → `resolve()` → exists → act, so item 5 is done apart from the unreturned `new WP_Error` in `copy()`/`move()`. `delete( '/' )` still resolves to the root and is not refused yet (item 6). `rename()` already refuses the root (403 `unsafe_path`), because `dirname()` of the root is outside the sandbox.
- (Batch 5, tasks 06/07) Capability checks are now `Capabilities::check( Capabilities::WRITE|DELETE )`. Policy: `delete` and `move` source call `$this->policy->checkModify( ..., includeContents: true )`; `copy` calls `checkReadInto( $source )` (refuses `wp-config.php` and the root) and `checkCreate( $destination )`, plus `checkTreeCreate()` for directory sources (scans `dirlist()` names for blocked types / protected targets). `delete( '/' )` is now refused as 403 `protected_path` (root counts as protected for modifications). **If delete becomes recursive:** `containsProtected()` only knows path entries, not names-anywhere entries (`.htaccess`, `php.ini`, `.user.ini`), so scan the tree before deleting. **Symlinks inside a copied directory** are not checked: `checkTreeCreate()` looks at names only, so a directory holding a symlink to `wp-config.php` would be copied with its contents; decide whether copy should skip/refuse symlinks. Policy checks run after `resolve()` and before the exists/409 checks; keep that order so `unsafe_path` keeps priority.
- (Batch 6, task 08) `FileSystemService` now has `buildItemData( $absPath )` (reuse it), `scanTree( $dir )` (flat `rel => 'd'|'f'|'l'` map, parents first, symlinks reported as `'l'` and never descended) and `checkTreeModify( $dir, ?$tree )` (runs `checkModify` on every item, so names-anywhere entries like `.htaccess` are caught).
- (Batch 6, task 11, decisions) Delete of `/` stays **403 `protected_path`** (task 07's test pins that and the root counts as protected); `''` is 400 `path_required`. Directory copy uses our own `copyTree()` rather than WP's `copy_dir()`, because `copy_dir()` follows symlinks (reads outside the tree); a source directory containing any symlink is refused with 422 `contains_symlink`. `overwrite` replaces same-type items only (409 `target_type_mismatch`), via move-aside-then-write so a failed write restores the original. Recursive delete uses `deleteTree()` (never follows symlinks; `WP_Filesystem_Direct::delete( recursive )` does). Rename: `/` or `\` → 400 `invalid_name`; otherwise the sanitized name is used and shown in the response. `PathSandboxTest::testRenameCannotEscapeThroughTheNewName` now expects that 400.
