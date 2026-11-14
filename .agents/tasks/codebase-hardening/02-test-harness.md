# Task 02: Add a unit-test harness

- **Priority:** P0 enabler (the security fixes in 04, 05, 07 and 08 need regression tests)
- **Depends on:** 01
- **Files:** `composer.json`, a new `phpunit.xml.dist`, a new `tests/` directory, a new `.gitignore`

## Context

The repo has no tests, and the local machine has PHP 8.4 and Composer but **no WordPress install**. Later tasks need to test path canonicalisation, Zip Slip rejection, chmod parsing and similar logic without a full WP stack.

## Required changes

1. Add dev dependencies:
   - `phpunit/phpunit` (^11 or ^12, whichever supports PHP 8.3+).
   - `brain/monkey` (mocks WP functions such as `current_user_can`, `add_action`, `add_filter`).
   - Optionally `yoast/phpunit-polyfills`.
   - Do **not** add a full WordPress test suite. It needs a database and would be too heavy for this repo.
2. Add `autoload-dev`: `"Usefulteam\\FileExplorer\\Tests\\": "tests/"`.
3. Create `tests/bootstrap.php` that:
   - defines `ABSPATH` as a temporary directory created per test run (e.g. `sys_get_temp_dir() . '/fe-tests-' . getmypid() . '/wp/'`) with a trailing slash, as WordPress does;
   - defines `WP_PLUGIN_DIR`, `FS_CHMOD_DIR` (`0755`) and `FS_CHMOD_FILE` (`0644`);
   - includes **small, faithful stubs** of the WP functions the service needs. At minimum: `wp_normalize_path`, `trailingslashit`, `untrailingslashit`, `sanitize_file_name` (a simplified version is fine), `sanitize_text_field` (simplified), `rest_sanitize_boolean`, `wp_basename`, `absint`, and the `WP_Error` class.
     - Copy `wp_normalize_path`'s real behaviour exactly: backslash → slash, collapse duplicate slashes, uppercase the Windows drive letter, and **no** `..` resolution. Task 04's security fix depends on this detail.
   - Provides a minimal `WP_Filesystem_Base` and a `WP_Filesystem_Direct`-like class backed by native PHP (`is_dir`, `exists`, `is_file`, `dirlist`, `copy`, `move`, `delete`, `mkdir`, `put_contents`, `get_contents`, `chmod`), and assigns it to `global $wp_filesystem` so `FileSystemService::__construct()` uses it.
     - If `FileSystemService` makes this awkward, you may add an **optional** constructor parameter (`?WP_Filesystem_Base $wpfs = null, ?string $basePath = null`) with production defaults unchanged. That's the only production-code change allowed in this task.
4. Add `phpunit.xml.dist` with test suite `tests/Unit` and source `api/`, `modules/`, `App.php`, `Config.php` (exclude `vendor/`).
5. Add one **smoke test**, `tests/Unit/FileSystemServiceSmokeTest.php`, that creates a temp tree under `ABSPATH`, stubs `current_user_can` to return true, and asserts `list()` returns the expected entries.
6. Add a `composer test` script.
7. Create `.gitignore` with `/.phpunit.cache/`, `/.phpunit.result.cache`, `/tests/tmp/` and IDE folders. Keep `vendor/` **tracked** (WP plugins ship vendor). But because dev dependencies now live in `vendor/`, note in your summary that release builds must run `composer install --no-dev`. Also ask the user whether they'd rather untrack `vendor/` and build releases separately. **Don't untrack it without confirmation.**
8. Clean up the temp tree in `tearDown` or with a shutdown function.

## Out of scope

- Fixing any bug. If the smoke test exposes one, record it in the matching task's notes and use `markTestIncomplete` rather than fixing it here.

## Acceptance criteria

- [ ] `composer test` runs and the smoke test passes on Windows (this machine) and would on Linux. Use `wp_normalize_path` everywhere so paths compare correctly on both.
- [ ] The tests don't touch anything outside the system temp directory.
- [ ] A short "Running tests" section is added to the **project root `README.md`**.
- [ ] `README.md` in this tasks folder: set task 02 to `done` and add a line under the project-context heading saying tests exist and how to run them.

## Verification

- `composer test`

## Notes from previous sessions

- (Batch 2) Done. The user chose to **untrack `vendor/`**: `composer.lock` pins the versions, and releases are built by a separate script that runs `composer install --no-dev`. `vendor/` is now in `.gitignore`.
- (Batch 2) Installed PHPUnit 12.5 and Brain Monkey 2.7. `yoast/phpunit-polyfills` was skipped because it isn't needed with PHPUnit 12 and no WP test suite.
- (Batch 2) Brain Monkey already defines `trailingslashit`, `untrailingslashit`, `absint` and `is_wp_error` (guarded). Our stubs are guarded too, and the Composer autoloader loads first, so Brain Monkey's versions win. They match core.
