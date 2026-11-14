# Task 08: Validate and fix `chmod`

- **Priority:** P1 security / bug
- **Depends on:** 04
- **Files:** `modules/Fs/Services/FileSystemService.php` (`chmod`), `api/Controllers/FileSystemController.php` (`chmod`), `api/ApiRoutes.php` (chmod `mode` arg), `modules/Fs/Response/ChmodResponse.php` (unused; see task 16), project root `README.md` (chmod section)

## Context

`FileSystemService::chmod( string $path, int|string $mode, bool $recursive = false )` normalises the mode like this:

```php
if ( is_string( $mode ) ) {
    $mode = octdec( $mode );                 // ignores invalid characters silently
} elseif ( is_int( $mode ) ) {
    if ( $mode <= 777 && $mode < 512 ) {     // confusing; also wrong for ints like 644 (>= 512)
        $mode = octdec( (string) $mode );
    }
}
if ( $mode < 0 || $mode > 0o7777 ) { ...400... }
```

## Problems

1. **`octdec()` drops invalid digits without complaint.** `'9'` → `0`, `'08'` → `0`, `'7a5'` → `075`. A typo can set mode `0000` and lock the site out.
2. **Special bits are allowed:** setuid (04000), setgid (02000) and sticky (01000) all pass, because the range check goes up to `07777`.
3. **Integer branch is wrong.** `644` (decimal int) is `>= 512`, so it isn't converted, and `chmod(644)` applies decimal 644 = `01204` octal.
4. **Recursive chmod applies one mode to files *and* directories** (`WP_Filesystem::chmod` recursive behaviour). Running `0644` recursively on a directory removes the execute bit from every subdirectory and breaks the site.
5. **Response is fabricated.** It always returns `type: 'f'`, `size: null`, `lastmodunix: null`, and `permsn` echoes the requested mode instead of reading back the real permissions. On Windows, `chmod` is mostly a no-op, so the echo is actively misleading.
6. **The error message builds a string from the converted int** (`"Invalid permission value: $mode"`), so the user sees a decimal number unrelated to what they sent.

## Required changes

1. Accept **strings only** at the API layer, matching `/^0?[0-7]{3}$/`. Remove the `int` branch from the service signature, or make it accept only already-valid ints in `0..0777`. Reject special bits with a 400 `invalid_permission` whose message echoes the original input.
2. Recursive mode: replace the single `mode` with explicit `file_mode` and `dir_mode` when `recursive` is true (both required in that case), or default to `FS_CHMOD_FILE` / `FS_CHMOD_DIR` for whichever is missing. Implement the walk yourself (`dirlist` recursion) so files and directories get different modes. Don't follow symlinks.
3. Optionally add a safety floor: refuse modes that remove the owner's read permission (`mode & 0400 === 0`) unless `force=true`. Make this choice explicit in your summary.
4. After a successful chmod, `clearstatcache()` and build the response from the real filesystem: actual `fileperms`, `is_dir` → type `d` / `f`, size and mtime. Build it with the same helper that task 11 introduces (if task 11 is already done, reuse `buildItemData()`; otherwise create it here, and task 11 will reuse it).
5. Update the route schema and README to describe `mode`, `recursive`, `file_mode` and `dir_mode`.

## Out of scope

- Protected-path checks (task 07).

## Acceptance criteria (unit tests; skip the permission-readback assertions on Windows)

- [ ] `'755'` and `'0755'` are accepted, and `'9'`, `'0888'`, `'7a5'`, `'4755'`, `''` and `'abc'` return 400 echoing the input.
- [ ] Recursive chmod with `file_mode=0644, dir_mode=0755` on a tree sets each correctly.
- [ ] The response `type` is `d` for directories and `permsn` reflects the real permissions after the change.

## Verification

- `composer test`

## Notes from previous sessions
- (Batch 5, task 07) `chmod()` now calls `$this->policy->checkModify( $path, includeContents: $recursive )` after the mode is normalized and before `wpfs->chmod()`: protected paths (incl. `/` itself) are refused with 403 `protected_path`, and a recursive chmod of any directory that contains a protected path is too. Keep that call (and keep it before any write) when reworking mode validation. Authorisation is `Capabilities::check( Capabilities::CHMOD )` (task 06); `DISALLOW_FILE_MODS` makes it 403 `file_mods_disallowed`.
