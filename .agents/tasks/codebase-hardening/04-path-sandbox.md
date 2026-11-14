# Task 04: Canonical path resolver and sandbox (path traversal)

- **Priority:** P0 security
- **Depends on:** 02 (tests are mandatory for this task; if 02 is `blocked`, write the tests as a standalone `php` script under `tests/manual/` instead)
- **Files:** `modules/Fs/Services/FileSystemService.php` (`pathAllowed`, `wpPathToFsPath`, `fsPathToWpPath`, `ensureHasLeadingSlash`, plus every public method's path handling), `api/Controllers/FileSystemController.php` (`sanitize_wp_relative_path` and every caller)

## Context

All client paths are meant to be "WP-relative" and sandboxed inside `ABSPATH`. The sandbox is broken in three independent ways.

### Bug A: `..` is never resolved, so non-existent paths escape

The controller's `sanitize_wp_relative_path()` docblock claims that `/../../../../etc/passwd` resolves to `ABSPATH/etc/passwd`. **That's false.** `wp_normalize_path()` only converts backslashes, collapses duplicate slashes and uppercases drive letters. It never processes `.` or `..`. So the controller produces `"{ABSPATH}/../../../../etc/passwd"` unchanged.

The service then checks it with:

```php
private function pathAllowed( string $path ): bool {
    $real_path = realpath( $path ) ?: $path;      // realpath() === false when the path doesn't exist
    $real_path = wp_normalize_path( $real_path );
    return str_starts_with( $real_path, $this->allowedPath );
}
```

For an **existing** target, `realpath` resolves `..` and the check works. For a **non-existent** target, which covers every destination of copy, move, rename, archive, extract and upload, the raw string is used. It starts with `ABSPATH`, so it **passes**.

Exploit example: `copy path=/wp-config.php destination=/../../public_html/leak.txt` copies the DB credentials into another web root.

### Bug B: prefix check without a separator boundary

`str_starts_with( '/var/www/wp-staging/wp-config.php', '/var/www/wp' )` is `true`. If a sibling directory shares the prefix (`wp` vs `wp-staging`, `html` vs `html_old`), existing files there pass the check after `realpath()` resolves `/../wp-staging/...`.

### Bug C: symlink inconsistency

`realpath()` follows symlinks for paths that exist, but non-existent paths are compared raw. On hosts where `wp-content/uploads` is a symlink to `/mnt/...`:
- existing files inside it are **rejected**, because their real path is outside ABSPATH;
- new files inside it are **accepted**.

Behaviour has to be consistent and documented.

### Related problems in the same code

- `sanitize_wp_relative_path()` runs `sanitize_text_field()` on paths. That strips `%xx` octets, `<…>` and line breaks, and collapses whitespace. As a result, legitimate names like `100% done.txt` or `a  b.txt` can't be reached, and the path that gets operated on silently differs from the one the client sent. Paths should be **validated, not rewritten**. The route args also use `'sanitize_callback' => 'sanitize_text_field'` for every path param.
- `empty( $path )` treats the string `"0"` as empty, so a directory literally named `0` maps to the root.
- `fsPathToWpPath()` uses `str_ireplace( $this->basePath, '', $fsPath )`, which replaces the base path **anywhere** in the string and ignores case. It should strip only a leading prefix.
- `wpPathToFsPath()` already exists and uses `realpath` with a prefix check, but nothing calls it, and it shares Bug B.
- `move()` never calls `wp_normalize_path()`. Other methods normalise in different places.

## Required changes

1. Implement **one** resolver in `FileSystemService`, e.g.:

   ```php
   /**
    * Resolve a client-supplied WP-relative path to a canonical absolute path inside the sandbox.
    * @return string|WP_Error Absolute normalized path without trailing slash, or WP_Error (403) if outside.
    */
   public function resolve( string $wpPath ): string|WP_Error
   ```

   Algorithm:
   1. Reject NUL bytes and control characters with a 400.
   2. `wp_normalize_path`, then split on `/`.
   3. Resolve segments **lexically**: skip `''` and `.`, and pop on `..`. If a `..` would go above the root, return a 403 rather than clamping, so attempts are visible.
   4. Join the result onto `$this->basePath`.
   5. **Symlink check:** find the longest existing ancestor of the result, `realpath()` it, normalise it, and require it to be inside the allowed root. Add a single documented policy switch, e.g. a filter `file_explorer_allow_symlink_escape` (default `false`), so hosts with symlinked uploads can opt in.
   6. Containment test, used everywhere: `$p === $root || str_starts_with( $p, $root . '/' )`. On Windows, compare case-insensitively.
2. Replace `pathAllowed()`, `wpPathToFsPath()` and `ensureHasLeadingSlash()` with the resolver. No public service method should accept a path that hasn't gone through it. Preferred: service methods take **WP-relative** paths and resolve them internally. Then the controller only type-checks, and the sandbox lives in exactly one class.
3. Controller: `sanitize_wp_relative_path()` becomes a thin pass-through or is deleted. Route arg `sanitize_callback`s for paths: replace `sanitize_text_field` with a validator that rejects non-strings and NUL/control characters, and keep the raw value.
4. Rewrite `fsPathToWpPath()` to strip only a leading `$basePath` (boundary-aware) and always return a value with a leading `/`.
5. Use `$path === '' ` / `null` checks instead of `empty()` for paths.
6. Correct the misleading docblocks in the controller and service so they describe the real behaviour.

## Out of scope

- Zip entry names (task 05). It will reuse this resolver.
- Protected-file deny-lists (task 07).

## Acceptance criteria (each needs a unit test)

- [x] `/../../etc/passwd`, `/wp-content/../../x`, `..`, `/./../x`, `wp-content/..%2F..` (literal) and paths with a NUL byte are all rejected, **both for existing and non-existent targets**.
- [x] `/wp-content/uploads/../uploads/a.txt` resolves to `{ABSPATH}wp-content/uploads/a.txt`.
- [x] A sibling directory `{dirname(ABSPATH)}/{basename(ABSPATH)}-staging/x` is rejected.
- [x] A symlink inside ABSPATH that points outside is rejected by default, for both existing and new children. Skip this test on Windows if symlinks need admin rights.
- [x] `/` and `''` resolve to the root itself.
- [x] `100% done.txt` and `a  b.txt` round-trip unchanged.
- [x] `fsPathToWpPath( base . '/foo' . base . '/bar' )` returns `/foo{base}/bar`.
- [x] Copy, move, rename, archive, extract, upload, chmod, delete and list all go through the resolver (grep: no remaining `pathAllowed` or `realpath( $path ) ?:`).

## Verification

- `composer test`
- `grep -n "sanitize_text_field" api/` returns only non-path params.

## Notes from previous sessions

- (Batch 2, task 02) **The allowed root itself is never `realpath()`ed.** `__construct()` builds `basePath` from `wp_normalize_path( ABSPATH )`, but `pathAllowed()` and `wpPathToFsPath()` compare against `realpath()` results. If `ABSPATH` contains a symlink (common on managed hosts, e.g. `/var/www/current -> releases/123`) or, on Windows, an 8.3 short name (`C:\Users\BAGUSJ~1\...`, which PHP's `realpath()` expands), every existing path is wrongly rejected. The test harness avoids this by `realpath()`ing the temp dir before defining `ABSPATH`. When you canonicalise, canonicalise the root the same way you canonicalise candidates. To reproduce it in a test, pass a non-canonical `$basePath` to the constructor.
- (Batch 2, task 02) `FileSystemService::__construct()` now takes optional `?WP_Filesystem_Base $wpfs = null, ?string $basePath = null` (production defaults unchanged). Use `$basePath` to test the sandbox against a root other than `ABSPATH`, e.g. a sibling-prefix directory (`/wp` vs `/wp-evil`).
- (Batch 2, task 02) The `wp_normalize_path` stub in `tests/stubs/wp-functions.php` is a verbatim copy of core: it does **not** resolve `..`. Don't change the stub to make a sandbox test pass.
- (Batch 3, task 04, done) Design: service methods take **WP-relative** paths and call `resolve()` themselves; the controller only type-checks (`pathParam()`), and route path args use a pass-through `sanitize_callback` plus `ApiRoutes::isValidPathParam()`. Tests: `tests/Unit/PathSandboxTest.php`; the smoke test now passes WP-relative paths (`'/'`, `'/wp-content'`) instead of `ABSPATH`.
- (Batch 3, task 04, done) Decisions: segments that URL-decode (repeatedly) to `/`, `\`, `.`, `..` or a control char are rejected with 400, so a literal file name containing `%2F` is unreachable. A dangling symlink is rejected (its target can't be verified). The filter is only consulted when the realpath check fails, never for `..` traversal. Resolved paths are built on the root as given (`ABSPATH` form); `$realBasePath` (canonical root) is used only for the symlink check and in `fsPathToWpPath()`.
- (Batch 3, task 04, done) Windows: PHP `symlink()` needs admin rights even with Developer Mode on, so the symlink tests fall back to directory junctions (`mklink /J`), which `realpath()` resolves the same way. The two file-symlink tests (file target outside, dangling link) are skipped on such machines; they run on Linux/CI.
