# Task 07: Protected paths and executable file types

- **Priority:** P1 security
- **Depends on:** 04 (resolver), 06 (capability helper and the `DISALLOW_FILE_MODS` stance)
- **Files:** `modules/Fs/Services/FileSystemService.php`, possibly a new `modules/Fs/Services/PathPolicy.php`, `api/ApiRoutes.php` (param docs only), project root `README.md`

## Context

Even with a correct sandbox (task 04), the sandbox is **all of ABSPATH**, which lets an admin:

- **Get code execution with no code editor.** Upload `x.jpg` (it passes the mime check), then `rename` it to `x.php`. `sanitize_file_name()` doesn't block `.php`. Extracting a zip writes `.php` files directly (task 05 has a TODO hook for this), and copy or move can create `.php` files too.
- **Damage the site with one request.** They can delete, overwrite, move or chmod `wp-config.php`, `.htaccess`, `wp-includes/*` or `wp-admin/*`, or `chmod` the root recursively.
- **Read secrets.** They can copy `wp-config.php` somewhere public, e.g. into `wp-content/uploads/`.

## Required changes

1. Add a `PathPolicy` (a class or private methods) with two concepts.
   - **Protected paths** (no write, delete, rename, move-from, chmod or overwrite):
     - `wp-config.php`, both at ABSPATH and one level up, since WP supports that;
     - `.htaccess` and `.user.ini` / `php.ini` anywhere;
     - `wp-admin/`, `wp-includes/` and the root core files (`index.php`, `wp-*.php` at root);
     - this plugin's own directory.

     Make the list filterable (`file_explorer_protected_paths`). Listing stays allowed.
   - **Executable / server-config extensions:** block creating them by any route (upload, rename, copy, move, extract, archive destination). Default list: `php, php3, php4, php5, php7, php8, phtml, phar, pht, phps, cgi, pl, py, asp, aspx, jsp, sh, htaccess, user.ini`. Check **every** dot-segment, not just the last one: `x.php.jpg` can execute on misconfigured Apache. Make it filterable (`file_explorer_blocked_extensions`).
   - Policy override: allow both lists to be relaxed only when `DISALLOW_FILE_EDIT` is **not** set **and** a filter explicitly opts in. Document that this is "god mode".
2. Apply the policy in rename, copy (destination; and source too if it's `wp-config.php`, to stop secret exfiltration), move (source and destination), delete, chmod, upload (final filename), archive (destination) and extract (per entry, replacing task 05's TODO).
3. Return 403 with distinct codes: `protected_path`, `blocked_file_type`.
4. Document the policy and filters in the README.

## Out of scope

- Making paths canonical (task 04). Assume `resolve()` exists.
- chmod mode validation (task 08).

## Acceptance criteria (unit tests)

- [ ] Renaming `a.jpg` → `a.php` returns 403 `blocked_file_type`. Renaming to `a.php.jpg` is also blocked.
- [ ] Deleting, moving, chmodding or overwriting `/wp-config.php`, `/wp-includes/version.php` or `/wp-content/.htaccess` returns 403 `protected_path`.
- [ ] Copying `/wp-config.php` anywhere returns 403.
- [ ] Extracting a zip that contains `evil.php` writes nothing for that entry and reports it as rejected (or fails the whole request; document which).
- [ ] Listing `/wp-includes` still works.
- [ ] A filter can add a protected path, and a test proves it.

## Verification

- `composer test`

## Notes from previous sessions

- (Batch 3, task 04) Match deny-lists against the path returned by `FileSystemService::resolve()` (absolute, normalized, `..` already resolved), or against `fsPathToWpPath()` of it, never the raw client string. Windows aliases that `resolve()` does **not** normalise: case (`WP-CONFIG.PHP`), trailing dots/spaces (`wp-config.php.`, `wp-config.php `), alternate data streams (`wp-config.php::$DATA`, any `:` in a segment) and 8.3 short names (`WP-CON~1.PHP`). On Windows, compare case-insensitively and consider rejecting segments with `:` or a trailing `.`/space outright.
- (Batch 4, task 05) Archive extraction has a hook point: `FileSystemService::planExtraction()` has a `// TODO(task-07)` where each normalized entry path (`$rel`, relative to the destination) is known, before anything is written. Apply the executable/protected policy there (e.g. append the entry to `$unsafe` for a 422, or return a 403), and decide whether `.php` in archives is rejected or needs an opt-in. `safeArchiveEntryPath()` already rejects any `:` in entry names on Windows; trailing dots/spaces aren't handled yet.
- (Batch 5, task 07, done) Decisions: archives with a blocked or protected entry fail **as a whole** (403, `data['entries']`), nothing written; policy runs after `resolve()` so `unsafe_path` keeps priority; filters can only add entries unless `file_explorer_god_mode` is true and `DISALLOW_FILE_EDIT` isn't; the root itself counts as protected for modifications; rename/move only check the new name (moving a directory that holds PHP is allowed, copying it is not); `wp-config.php` and the root can't be copied or archived (`checkReadInto`). Known gaps are noted in tasks 11 and 13 (symlinks inside copied/archived directories, names-anywhere entries inside a recursively deleted tree).
