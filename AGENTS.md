# File Explorer Project Rules for AI Agents

## Project Overview

**File Explorer** (`usefulteam/file-explorer`) is a WordPress plugin that lets administrators manage the files of a WordPress install from wp-admin or over a REST API, without FTP or SSH.

### Purpose
- List, read, edit, rename, copy, move, delete, chmod, upload and download files, and create or extract zip archives
- Expose everything under `/wp-json/file-explorer/v1/...`, sandboxed to the WordPress root (`ABSPATH`)
- An admin UI: a SolidJS SPA in `ui/`, served by `modules/Spa`. It's only a client of the REST API.

### Tech Stack
- **Language**: PHP **8.4+** (`declare( strict_types=1 );` everywhere). Feel free to use 8.4 features such as `array_any` / `array_all` / `array_find`.
- **Platform**: WordPress **6.8+** → [REST API Handbook](https://developer.wordpress.org/rest-api/), [WP_Filesystem](https://developer.wordpress.org/reference/classes/wp_filesystem_base/)
- **Package Manager**: Composer (PSR-4 autoload, `vendor/` is **not** committed)
- **Admin UI**: SolidJS **2** (its API differs from 1.x), TypeScript, Vite, Tailwind CSS 4, pnpm. Built into `build/` (**not** committed)
- **Tests**: PHPUnit 12 + [Brain Monkey](https://giuseppe-mazzapica.gitbook.io/brain-monkey)
- **Static analysis**: PHPStan level 6 + `szepeviktor/phpstan-wordpress`, **no baseline**

### Local Environment
- Windows + PowerShell. PHP CLI (8.4+), Composer, Node.js and pnpm are on `PATH`.
- **WordPress is NOT installed locally.** WP functions can only be exercised through the test harness (stubs in `tests/stubs/` and Brain Monkey mocks) or on a real WP site the user provides.
- The `zip` PHP extension is needed for archive features and tests.

### Constraints
- Must use the existing codebase and architecture
- Must comply with existing coding standards
- `README.md` is the public API contract (endpoints, statuses, filters). Behaviour changes must keep it accurate.

---

## Package Management

- **Package Manager**: Composer
- **Commands**:
  - Install: `composer install`
  - Add package: `composer require <package>`
  - Add dev package: `composer require --dev <package>`
  - Update: `composer update` (only when asked; versions are pinned in `composer.lock`)
  - Build the installable zip: `composer build` (packages the last commit into `dist/`; see `bin/build.php`)
- New development-only files in the repo root must be marked `export-ignore` in `.gitattributes`, so they don't ship.
- **Never edit `vendor/` by hand.**
- On Windows, Composer's `.bat` wrapper eats `^` in PowerShell. Write constraints as `~X.Y` on the command line, or edit `composer.json` directly.
- The admin UI has its own `package.json`. Run pnpm in `ui/`: `pnpm install`, `pnpm add <package>`, `pnpm build`. Commit `ui/pnpm-lock.yaml`, never `build/` or `node_modules/`.
- PHP runtime dependencies are a last resort: anything in `require` ships to every site that installs the plugin. Prefer WordPress core APIs and the PHP standard library.

---

## Security

Security is the **top priority**: this plugin gives write access to the whole WordPress install.

- Treat **every** path, file name, archive entry and request parameter from a client as hostile, even when it comes from an administrator.
- Never hardcode sensitive data (passwords, API keys, tokens)
- Validate all user inputs; reject rather than silently rewrite (paths are *validated, never rewritten*)
- Handle errors safely and explicitly
- Never expose absolute server paths in responses. Clients only ever see WP-relative paths (`/wp-content/...`).
- Follow the principle of least privilege

### Safety rails that must not be bypassed or weakened
- **Path sandbox**: every public `FileSystemService` method takes WP-relative paths and resolves them through `PathSandbox::resolve()`, the single sandbox check. Never touch the filesystem with a path that skipped it.
- **Capabilities**: authorisation lives only in `Modules\Fs\Services\Capabilities`. It runs in each route's `permission_callback` and again inside the service (defence in depth). Keep both.
- **`PathPolicy`**: protected paths (`wp-config.php`, `.htaccess`, core files, this plugin's directory, …) and blocked executable extensions. New write operations must go through it.
- **`DISALLOW_FILE_MODS`** makes the plugin read-only. Respect it for every non-listing operation.
- **Archives**: entries are checked all-or-nothing before anything is written (Zip Slip, zip bombs, limits).
- **Symlinks** are never followed during recursive operations.
- **File contents**: secret files (`PathPolicy::isSecretFile()`) are never readable or downloadable. The only exception is `WpConfigEditing`: the root's own `wp-config.php`, when the site owner set `FILE_EXPLORER_EDIT_WP_CONFIG`. Never turn that constant into a setting. `DownloadStreamer::INLINE_TYPES` lists the only types shown inline; never add one that can run script in the page (HTML, XML, PDF…).
- **The UI is not a safety rail.** Hiding a button is a convenience; the server must refuse the operation itself.

If a task seems to require relaxing any of these, stop and ask the user first.

---

## Code Quality Standards

### 1. Code Structure
- `declare( strict_types=1 );` at the top of every PHP file
- `defined( 'ABSPATH' ) || exit;` after the `use` statements of every shipped PHP file
- Use **tabs** for indentation, with WordPress-style spaces inside parentheses: `foo( $bar )`, `[ 'a' => 1 ]`
- Namespaces follow PSR-4: `Usefulteam\FileExplorer\` (root), `...\Api\` (`api/`), `...\Modules\` (`modules/`)
- Layers:
  - `api/ApiRoutes.php` registers routes and their `args` schemas.
  - `api/Controllers/*` type-check request params and pass raw WP-relative paths to the service. No filesystem logic here.
  - `modules/Fs/Services/*` hold all filesystem logic, the sandbox, policy and capability checks.
  - `modules/Fs/Dto/*`, `modules/*/Response/*` are `final readonly` DTOs and response envelopes.
- Services return `Result|WP_Error`; errors carry `data: [ 'status' => <http code> ]`.
- Every endpoint answers with the `{ success, message, data }` envelope. Keep HTTP statuses consistent with the table in `README.md`.
- Use named arguments where they clarify intent, and typed properties / return types everywhere.
- Go through `WP_Filesystem` (the `$wpfs` injected into `FileSystemService`), not raw PHP filesystem calls, unless the existing code deliberately does otherwise.
- New filters are prefixed `file_explorer_`, re-validate whatever they return (filter values are only typed by PHPDoc), and are documented in the README's **Filters** section.
- All user-facing strings are translatable with the `file-explorer` text domain.
- Maintain consistency with existing code patterns.
- **Admin UI (`ui/src/`)**:
  - `services/` (API client, file operations, i18n, theme, toasts), `primitives/` (state), `components/` (markup). Components never call `fetch`.
  - Wrap every user-facing text in `__( "literal" )` and add it to `modules/Spa/UiStrings.php` (`UiStringsTest` compares them).
  - Hide what the user may not do with `config.can`, and offer editing only when the API says `editable`.
  - Prettier formats the code: `pnpm format`.

### 2. File Size
- `FileSystemService.php` is already very large (about 1,900 lines). **Don't add new feature areas to it.** Put new, separable logic in its own class under `modules/Fs/Services/` (like `PathPolicy`, `ArchiveCreator` and `ArchiveExtractor`) and inject or call it from the service.
- Aim to keep other source files under ~600 lines.

### 3. Performance
- Avoid unbounded work: listings, archives and extraction all have limits (filters with sane defaults). Any new recursive operation needs a cap too.
- Stream large files instead of loading them into memory.
- Don't cache filesystem state between calls (it changes underneath you).
- Keep the plugin cheap on requests that don't hit its routes (the service is created lazily).

---

## Development Workflow

### 1. Implementation
- Write clean, maintainable code
- Follow existing code patterns in the project
- Carefully read and interpret all user instructions
- Ask for clarification when requirements are ambiguous or missing

### 2. Verification
**Always verify** before reporting a change as done. Both must pass with zero errors:

```powershell
composer test      # PHPUnit + Brain Monkey
composer analyse   # PHPStan level 6, no baseline
```

When `ui/` changed, also run these in `ui/`:

```powershell
pnpm check         # TypeScript and Prettier
pnpm build         # Into build/
```

- **Never** add a PHPStan baseline or `@phpstan-ignore` to make analysis pass, and never weaken, skip or delete a test to make it pass. Fix the code.
- Add or update tests for every behaviour change, especially anything security-related (traversal, protected paths, blocked types, limits).

### 3. Writing Tests
- Put tests in `tests/Unit/` and extend `Usefulteam\FileExplorer\Tests\Unit\TestCase`. It sets up Brain Monkey, gives an empty `ABSPATH` temp dir per test, and offers `makeTree()` for fixtures.
- Construct the service as `new FileSystemService( $GLOBALS['wp_filesystem'] )` and pass WP-relative paths (`'/wp-content'`), not `ABSPATH`-based ones.
- Mock user/site-dependent functions (`current_user_can`, `is_multisite`, `wp_is_file_mod_allowed`, …) with `Brain\Monkey\Functions\when()`.
- Endpoint tests drive `new FileSystemController( $service )` with the simplified `WP_REST_Request` stub, and **must** call `$this->assertNoAbsolutePath( $response )` on every response, errors included (see `tests/Unit/ResponsePathLeakTest.php`).
- `CapabilitiesTest::registeredRoutes()` shows how to capture route definitions and call their `permission_callback`.
- If the code needs a WP function the stubs don't cover, add a small, faithful stub to `tests/stubs/`.

### 4. Testing Loop

```
1. Implement changes
2. Run composer test and composer analyse
3. Examine results
4. If incorrect → fix → test again → examine again
5. Repeat until correct
```

### 5. Documentation
- When a change affects endpoints, parameters, statuses, limits, filters or safety rails, update `README.md` in the same change.

---

## Error Handling Protocol

### 1. Error Analysis
- Parse and analyze error messages
- Identify scope and isolate root cause

### 2. Solution Planning
- Consider multiple solutions
- Select the optimal fix based on risk and scope

### 3. Fix & Validate
- Implement the fix with minimal disruption
- Add a regression test that fails without the fix
- Run `composer test` and `composer analyse` to verify resolution and check for regressions

### 4. Documentation
- Log the issue, solution, and mitigation strategy
- Suggest future preventive measures
- Share relevant insights or learnings

---

## Git Workflow

> **IMPORTANT**: Do NOT commit or push unless the user explicitly asks you to.

### When Asked to Commit & Push

1. **Stage changes**: stage only the files that belong to the change (`git add <paths>`). Never stage `vendor/`, `build/`, `node_modules/`, `.phpunit.cache/` or `tests/tmp/`.

2. **Commit with proper format**:
   - **Subject line**: < 50 characters, imperative mood, no type prefix (matches the repo history, e.g. `Require PHP 8.4+`)
   - **Description**: Structured explanation (could be list), do not mention AI agent, do not co-author with AI agent.
   - Pass multi-line messages with a single-quoted here-string:

   ```powershell
   git commit -m @'
   Reject symlinked upload destinations

   - Resolve the destination before wp_handle_upload()
   - Add regression tests for symlinked directories
   '@
   ```

   - Work driven by a task file in `.agents/tasks/` uses `task NN: <title>` as its subject.

3. **Push to GitHub**: `git push`. Never force-push.

4. **Releases** (version bump + tag) follow the [`release` skill](.agents/skills/release/SKILL.md).

---

## Project Structure

```
file-explorer/
├── .agents/
│   ├── skills/               # Task-specific agent skills & workflows
│   └── tasks/                # Multi-session task plans (e.g. codebase-hardening)
├── api/
│   ├── ApiRoutes.php         # REST route registration + arg schemas
│   └── Controllers/          # Request → service calls, response envelopes
├── bin/build.php             # `composer build`: installable plugin zip
├── modules/
│   ├── Base/Response/        # Shared response envelope
│   ├── Fs/
│   │   ├── Dto/              # final readonly result DTOs
│   │   ├── Response/         # Fs response envelopes
│   │   ├── Services/         # FileSystemService (public API), PathSandbox, PathPolicy, Capabilities,
│   │   │                     #   ArchiveCreator, ExtractionPlanner, ArchiveExtractor, TreeScanner, MessageFormat,
│   │   │                     #   FileReader, FileWriter, DownloadStreamer, WpConfigEditing
│   │   └── FsSetup.php       # Module bootstrap (wires ApiRoutes)
│   └── Spa/                  # Admin page that serves the UI (AdminPage) + its translatable texts (UiStrings)
├── tests/
│   ├── bootstrap.php         # Temp ABSPATH per run, loads stubs
│   ├── stubs/                # Minimal WordPress function/class stubs
│   └── Unit/                 # PHPUnit tests (extend Tests\Unit\TestCase)
├── ui/                       # Admin UI source (SolidJS SPA, own package.json)
├── build/                    # Built admin UI (untracked, DO NOT EDIT)
├── vendor/                   # Composer deps (untracked, DO NOT EDIT)
├── App.php                   # Hooks modules on plugins_loaded
├── Config.php                # Plugin metadata (file path, version)
├── file-explorer.php         # Plugin header + bootstrap
├── composer.json
├── readme.txt                # Short description in the wordpress.org format (its stable tag = the version)
├── phpstan.neon.dist
├── phpunit.xml.dist
└── README.md                 # Public API documentation
```

---

## Available Tools

- Terminal commands (PowerShell 7): `php`, `composer`, `node`, `pnpm`, `git`, `gh` (authenticated)
- No local WordPress install or database

---

## Important

- Maintain clarity and request confirmation when needed
- Ensure high-quality, scoped, and standards-compliant implementations
- Regularly report progress during multi-step tasks
- Pause and confirm at critical decision points, **especially** anything that touches the sandbox, capabilities, `PathPolicy` or archive validation
- Clearly report errors or blockers, and propose practical resolutions

---

## Reference Documentation

**Do NOT read these files preemptively.** Only consult a specific file on demand when a task directly touches that area:

| Document | Path | Description |
| --- | --- | --- |
| **Public API & behaviour** | [`README.md`](README.md) | Endpoints, params, status codes, item object, safety rails, filters, dev setup. |
| **Codebase hardening plan** | [`.agents/tasks/codebase-hardening/README.md`](.agents/tasks/codebase-hardening/README.md) | Completed 16-task security/correctness overhaul: rationale behind the sandbox, capabilities, protected paths, chmod, uploads, archives. Read the matching task file when changing one of those areas. |
| **Release workflow** | [`.agents/skills/release/SKILL.md`](.agents/skills/release/SKILL.md) | Version bump in plugin header + `composer.json`, tag, push, GitHub release with installable zip. |
