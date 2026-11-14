# Task 05: Harden archive extraction (Zip Slip, zip bombs, wrong metadata)

- **Priority:** P0 security
- **Depends on:** 04 (use its resolver and containment check)
- **Files:** `modules/Fs/Services/FileSystemService.php` (`extractArchive`), `modules/Fs/Dto/ExtractResultData.php`

## Context

`FileSystemService::extractArchive( string $zipPath, string $destination )`:
1. reads the whole zip into memory with `$this->wpfs->get_contents()` and writes it to a `wp_tempnam()` file;
2. opens that file with `ZipArchive`;
3. for each entry, builds `$fullPath = trailingslashit( $destination ) . $entry` and either `mkdir`s it or `put_contents` the entry body;
4. collects "top-level" items for the response.

## Problems

1. **Zip Slip (critical).** `$entry` comes from the archive and is never validated. Entries like `../../../../var/www/other/shell.php`, or an absolute `/etc/x` (or `C:/x` on Windows), are written outside `$destination`, and even outside `ABSPATH`, wherever the web server user can write.
2. **No resource limits.** There's no cap on total uncompressed size, entry count or compression ratio (zip bomb), and each entry is fully loaded into memory with `getFromIndex()`.
3. **Wrong metadata in the response.** `fileperms( $entry )`, `filesize( $entry )` and `filemtime( $entry )` run on the **entry name**, which is a relative path resolved against the PHP process's working directory. They should use the extracted `$fullPath`, and only after writing it. Likewise `wppath: $this->fsPathToWpPath( $entry )` should use `$fullPath`. Today this produces PHP warnings and null or garbage values.
4. **Missing parent directories.** Many zips have no explicit directory entries (`a/b/c.txt` with no `a/` or `a/b/`). `put_contents` then fails, and its return value is ignored, so files are silently dropped while the response says success.
5. **Top-level detection misses implicit directories.** If the zip contains only `dir/file.txt`, `dir` never appears in `items`.
6. **Temp file leak.** If `$zip->open( $tmp )` fails, the function returns without `unlink( $tmp )`.
7. **Unneeded memory copy.** The zip is already a local file inside the sandbox, so copying it through memory into a temp file isn't needed for the direct filesystem.
8. **Existing files are silently overwritten.** Extracting over an existing tree overwrites files without any option or report.
9. **Inconsistent `type` values.** `type` is `'d'` / `'f'` here, but `'dir'` / `'file'` in rename, copy and move. Pick one convention for the whole API (`'d'` / `'f'` matches `dirlist` and the README) and note it for task 16 if other methods need changing.

## Required changes

Pick one approach and explain the choice in your summary.

**Option A (preferred): use WordPress core `unzip_file( $file, $to )`.**
- It goes through `WP_Filesystem`, creates the needed directories, and skips entries that fail `validate_file()` (which blocks `../`), and it checks free disk space.
- You still need: a size and entry-count pre-scan (iterate `ZipArchive::statIndex()` and sum `size` before extracting), the top-level item listing (compute it from entry names), and the overwrite policy.
- Verify that `validate_file()` also rejects absolute paths and Windows drive paths. If it doesn't, pre-scan and reject them yourself.

**Option B: keep the custom loop, but make it safe.**
- For every entry: reject NUL bytes, absolute paths (`/x`, `C:/x`, `\\x`) and any `..` segment. Then resolve `$destination . '/' . $entry` with the task-04 resolver and require containment in `$destination`, not just in ABSPATH.
- Create parent directories (`wp_mkdir_p` or `$wpfs->mkdir` recursively).
- Stream large entries with `$zip->getStream()` instead of `getFromIndex()`.
- Check every write result. Collect per-entry failures and return a WP_Error (or partial result) if any fail.

**Either way:**
- Add limits through a filter with sane defaults, e.g. `file_explorer_extract_limits` → `['max_entries' => 10000, 'max_total_bytes' => 512 MiB, 'max_ratio' => 100]`. Reject with a 413 or 422 before writing anything.
- Overwrite policy: default **don't overwrite**. Fail with a 409 listing the conflicting top-level names. Optionally add an `overwrite` boolean param (the route arg is in `api/ApiRoutes.php`).
- Fix the metadata: stat the real extracted path and return WP-relative `wppath`.
- Include implicit top-level directories in `items`.
- Always clean up any temp file (`try/finally`).
- Decide what to do with `.php` (and other executable) entries together with task 07. If task 07 isn't done yet, add a `// TODO(task-07)` hook point and say so in your summary.

## Out of scope

- Archive **creation** (task 13).
- General protected-path policy (task 07).

## Acceptance criteria (each needs a unit test; build the zips in-test with `ZipArchive`)

- [ ] An entry named `../evil.txt` → nothing is written outside the destination, and the request fails (or that entry is reported as rejected).
- [ ] Entries `/abs.txt` and `C:/abs.txt` are rejected.
- [ ] A zip with only `a/b/c.txt` extracts correctly and `items` contains `a` (type `d`).
- [ ] A zip over the configured size or entry limit is rejected before any file is written.
- [ ] The extracted file's `size`, `permsn` and `lastmodunix` in the response match the real file, and `wppath` is WP-relative.
- [ ] Extracting onto an existing file without overwrite → 409, and the existing file is unchanged.
- [ ] No temp file remains after either success or failure.

## Verification

- `composer test`

## Notes from previous sessions

- (Batch 3, task 04) Resolver API: `FileSystemService::resolve( string $wpPath ): string|WP_Error` takes a **WP-relative** path and returns an absolute path built on `$basePath` (no trailing slash). To resolve an entry, use `$this->resolve( $this->fsPathToWpPath( $destination ) . '/' . $entry )`. Note that `resolve()` only rejects `..` that climbs above the **root**: `dest/../x` is still accepted, so the per-entry "contained in `$destination`" check must be added with the private `isInside( $path, $root )` helper (boundary-aware, case-insensitive on Windows). `resolve()` already rejects NUL/control chars and segments that URL-decode to `/`, `\`, `.` or `..`. The symlink check runs per call (`realpath()` of the longest existing ancestor), so resolve each entry right before writing it.
- (Batch 3, task 04) `extractArchive()` now resolves `$zipPath` and `$destination` first; the per-entry code is unchanged.
