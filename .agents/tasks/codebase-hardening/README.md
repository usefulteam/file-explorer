# Codebase hardening: task index

Source: full code review of the plugin at commit `fcc7638` (2026-11-14).
Each task file in this directory is **self-contained** and sized for **one agent chat session**.

## How to work on a task (read this first)

1. Pick the **lowest-numbered task whose status is `todo` and whose dependencies are all `done`**.
2. Read the task file fully, then read every file it lists under **Files** before you edit anything. Line numbers are from commit `fcc7638` and may have shifted, so find code by function or class name.
3. Stay inside the task's scope. If you spot something that belongs to another task, leave it and add a note under that task's **Notes from previous sessions** section.
4. Meet every item under **Acceptance criteria**, then run the **Verification** steps.
5. Update the status table below (`todo` → `done`, or `blocked` with a one-line reason) and commit with the message `task NN: <title>`.

## Project context (shared by all tasks)

- **What it is:** a WordPress plugin (`file-explorer.php`, PHP ≥ 8.3, WP ≥ 6.8) that exposes a REST API (`/wp-json/file-explorer/v1/...`) for managing files under the WordPress root (`ABSPATH`) without FTP. There is no UI yet (`modules/Spa` is a stub).
- **Layout:**
  - `file-explorer.php`: the plugin header and bootstrap.
  - `App.php`, `Config.php`: app wiring and plugin metadata (namespace `Usefulteam\FileExplorer`).
  - `api/ApiRoutes.php`: REST route registration.
  - `api/Controllers/FileSystemController.php`: type-checks request params and passes the raw WP-relative paths to the service.
  - `modules/Fs/Services/FileSystemService.php`: all filesystem logic and the path sandbox. Public methods take WP-relative paths and resolve them with `resolve()` (task 04), the only sandbox check.
  - `modules/Fs/Dto/*`, `modules/Fs/Response/*`, `modules/Base/*`: readonly DTOs and response envelopes.
  - `vendor/`: Composer dependencies (untracked since task 02; run `composer install`). **Never edit this by hand.**
- **Conventions:** follow the existing style. That means `declare( strict_types=1 );`, tabs, WordPress-style spaces inside parentheses, named arguments, `final readonly` DTOs, and services returning `Result|WP_Error` with `data: ['status' => <http code>]`.
- **Environment:** PHP 8.4 CLI and Composer are installed locally. WordPress is **not**, so WP functions can only be exercised through the test harness from task 02 (Brain Monkey or stubs) or a real WP site provided by the user.
- **Static analysis:** `composer analyse` runs PHPStan level 6 (task 16) with no baseline; keep it at zero errors.
- **Tests:** a PHPUnit + Brain Monkey harness exists (task 02). Run `composer test`. Put tests in `tests/Unit/`, extend `Usefulteam\FileExplorer\Tests\Unit\TestCase` (gives an empty `ABSPATH` temp dir per test plus `makeTree()`), mock `current_user_can` etc. with `Brain\Monkey\Functions\when()`, and construct the service as `new FileSystemService( $GLOBALS['wp_filesystem'] )` and pass it WP-relative paths (`'/wp-content'`), not `ABSPATH`-based ones. WP stubs live in `tests/stubs/`. Endpoint tests drive `new FileSystemController( $service )` with the simplified `WP_REST_Request` stub (`new WP_REST_Request( 'POST', '/route', $params )`; see `tests/Unit/ResponsePathLeakTest.php`) and **must** call `$this->assertNoAbsolutePath( $response )` (task 10) on every response, errors included. Authorisation goes through `Modules\Fs\Services\Capabilities` (task 06): tests mock `current_user_can` (and `is_multisite`, `wp_is_file_mod_allowed`, which have faithful stubs that `when()` can override). `CapabilitiesTest::registeredRoutes()` shows how to capture route definitions and call their `permission_callback`.
- **Dependencies:** `vendor/` is **not** committed (it's in `.gitignore`). Run `composer install` after cloning. On Windows, Composer's `.bat` wrapper eats `^` in PowerShell, so write constraints as `~X.Y` on the command line (or edit `composer.json` directly).
- **Security stance:** this plugin gives write access to the whole WP install. Treat every path, file name and archive entry from a client as hostile, even when it comes from an administrator.

## Tasks

| ID | Task | Priority | Depends on | Status |
|----|------|----------|------------|--------|
| 01 | [Bootstrap the plugin so it actually loads](01-bootstrap-plugin.md) | P0 blocker | none | done |
| 02 | [Add a unit-test harness](02-test-harness.md) | P0 enabler | 01 | done |
| 03 | [Fix REST route registration (`?action=` routes are unreachable)](03-fix-rest-routes.md) | P0 blocker | 01 | done |
| 04 | [Canonical path resolver and sandbox (path traversal)](04-path-sandbox.md) | P0 security | 02 | done |
| 05 | [Harden archive extraction (Zip Slip, zip bombs, wrong metadata)](05-zip-extraction.md) | P0 security | 04 | done |
| 06 | [Capability checks, multisite and `DISALLOW_FILE_*`](06-capabilities.md) | P1 security | 03 | done |
| 07 | [Protected paths and executable file types](07-protected-paths.md) | P1 security | 04, 06 | done |
| 08 | [Validate and fix `chmod`](08-chmod.md) | P1 security | 04 | done |
| 09 | [Remove global CORS headers](09-cors.md) | P1 security | 03 | done |
| 10 | [Stop leaking absolute server paths in responses](10-path-leaks.md) | P1 security | 04 | done |
| 11 | [Fix copy / move / delete correctness](11-copy-move-delete.md) | P1 bug | 04 | done |
| 12 | [Fix single and multiple upload](12-uploads.md) | P1 bug | 04, 10 | done |
| 13 | [Fix archive creation](13-archive-create.md) | P2 bug/perf | 04 | done |
| 14 | [Make filesystem access consistent (WP_Filesystem vs direct PHP)](14-filesystem-layer.md) | P2 robustness | 05, 11, 12, 13 | done |
| 15 | [Performance: lazy service, list limits](15-performance.md) | P2 perf | 03 | done |
| 16 | [Dead code, docblocks, Composer and README cleanup](16-cleanup-and-docs.md) | P3 hygiene | all others | done |

### Batches (one agent session per batch)

Tasks are grouped so each session stays focused and fits in one context window. Run the batches in order. Within a batch, do the tasks in the order listed. The prompt that drives a session is in [PROMPT.md](PROMPT.md).

| Batch | Tasks | Theme | Status |
|-------|-------|-------|--------|
| 1 | 01, 03, 09 | Plugin loads, routes reachable, no global CORS | done |
| 2 | 02 | Test harness | done |
| 3 | 04 | Path sandbox (critical; on its own on purpose) | done |
| 4 | 05, 10 | Zip extraction, path leaks | done |
| 5 | 06, 07 | Capabilities, protected paths | done |
| 6 | 08, 11 | chmod; copy, move and delete | done |
| 7 | 12, 13 | Uploads, archive creation | done |
| 8 | 14, 15 | Filesystem layer, performance | done |
| 9 | 16 | Cleanup and docs | done |

A batch is `done` when all its tasks are `done`, or `partial` if any task ended up `blocked`.

### Ordering and parallelism

- **Critical path:** 01 → 02 → 04 → (05, 08, 10, 11, 13 in any order) → 12 → 14 → 16.
- Tasks 03, 06, 09 and 15 mostly touch `api/` and can run alongside the service-layer tasks.
- Tasks 04, 05, 07, 08, 11, 12, 13 and 14 all edit `modules/Fs/Services/FileSystemService.php`. **Do not run them in parallel** in separate branches unless you're ready to resolve merge conflicts.
- If task 02 turns out to be infeasible, mark it `blocked`. Later tasks then fall back to `php -l` plus the manual checks listed in each file.

## Severity legend

- **P0:** the plugin doesn't work, or there is an exploitable vulnerability.
- **P1:** a security weakness or a user-visible bug.
- **P2:** robustness or performance.
- **P3:** hygiene and documentation.
