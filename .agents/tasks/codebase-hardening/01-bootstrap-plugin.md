# Task 01: Bootstrap the plugin so it actually loads

- **Priority:** P0 blocker
- **Depends on:** none
- **Files:** `file-explorer.php`, `App.php`, `Config.php`, `modules/Fs/FsSetup.php`, `modules/Spa/SpaSetup.php`, `api/ApiRoutes.php` (constructor only), `composer.json`

## Context

As committed, the plugin can't run. Activating it fatals, and even if that were fixed, no class would ever be instantiated, so no REST route would be registered.

## Problems

1. **`file-explorer.php` uses Dotenv without loading the autoloader.** `Dotenv::createImmutable( ABSPATH )->load()` runs before anything `require`s `vendor/autoload.php`, so PHP fatals with "Class Dotenv\Dotenv not found".
2. **Even with the autoloader, `->load()` throws `InvalidPathException`** when `ABSPATH/.env` is missing, which is the normal case on WordPress sites. Because this runs for every request, that would take down the **whole site**, not just the plugin.
3. **Nothing reads environment variables** anywhere in the codebase (`grep -r "getenv\|\$_ENV" --exclude-dir=vendor` finds nothing), so Dotenv has no purpose here. Reading `.env` from the WordPress root also isn't something a plugin should own.
4. **There is no direct-access guard:** `defined( 'ABSPATH' ) || exit;` is missing.
5. **Nothing is instantiated.** `App` is never constructed. `App::setupModules()` creates `FsSetup` and `SpaSetup`, but both are empty classes. `ApiRoutes` is never constructed anywhere, so `rest_api_init` is never hooked.
6. **`Config::PLUGIN_FILE` is copied from another project:** `'legacyhome/legacyhome.php'`. It's used in two places:
   - `register_activation_hook( Config::pluginFile(), ... )`, which needs the **absolute path of this plugin's main file**.
   - `get_plugin_data( WP_PLUGIN_DIR . '/' . PLUGIN_FILE )`, which reads the version.
7. **`composer.json` problems:**
   - `"type": "library"` should be `"wordpress-plugin"`.
   - `"minimum-stability": "dev"` together with `"vlucas/phpdotenv": "^5.6@dev"` pulls development builds.
   - If Dotenv is removed (recommended), drop the dependency and regenerate `vendor/` and `composer.lock`.

## Required changes

- `file-explorer.php`:
  - Add the ABSPATH guard.
  - Define a constant for the plugin's main file, e.g. `define( 'FILE_EXPLORER_PLUGIN_FILE', __FILE__ );`.
  - `require_once __DIR__ . '/vendor/autoload.php';`
  - Instantiate `new \Usefulteam\FileExplorer\App();`
  - Remove Dotenv. If the user wants to keep it, use `safeLoad()` and load from the plugin directory, not `ABSPATH`, and say so in your summary.
- `Config.php`: derive the plugin file from that constant (or `__DIR__ . '/file-explorer.php'`). `pluginFile()` must return an absolute path, and `get_plugin_data()` must read this plugin's file. Keep the singleton, but don't `require` `wp-admin/includes/plugin.php` until the version is actually requested (it already happens lazily through `instance()`, so check that nothing calls it eagerly).
- `FsSetup`: make it construct `new ApiRoutes()` so the routes get registered. `ApiRoutes` hooks `rest_api_init` itself, so constructing it is enough. Leave `SpaSetup` as an empty placeholder with a short `// TODO: admin SPA` comment.
- `composer.json`: set `"type": "wordpress-plugin"`, remove `minimum-stability: dev` (or set it to `stable`), and remove Dotenv. Then run `composer update` so `composer.lock` and `vendor/` match. Make sure `vendor/autoload.php` still exists and covers the PSR-4 map.

## Out of scope

- Fixing the routes themselves (task 03).
- CORS (task 09).
- Making service construction lazy (task 15).

## Acceptance criteria

- [ ] Activating the plugin with no `.env` file anywhere doesn't fatal.
- [ ] The `register_activation_hook` call receives this plugin's absolute main-file path.
- [ ] `Config::pluginVersion()` returns `0.1.0` (the header version).
- [ ] `ApiRoutes` is constructed exactly once per request through `App` → `plugins_loaded` → `FsSetup`.
- [ ] Opening `file-explorer.php` directly over HTTP exits immediately.
- [ ] No reference to `legacyhome` remains (`grep -ri legacyhome --exclude-dir=vendor`).
- [ ] `composer validate` passes, and `vendor/` is regenerated rather than hand-edited.

## Verification

- `php -l` on every changed file.
- `composer validate && composer dump-autoload`.
- `php -r "require 'vendor/autoload.php'; var_dump(class_exists('Usefulteam\\FileExplorer\\App'), class_exists('Usefulteam\\FileExplorer\\Api\\ApiRoutes'));"` must print `true` twice.
- If a WP site is available, activate the plugin and check that `GET /wp-json/file-explorer/v1` lists the namespace.

## Notes from previous sessions

_(none yet)_
