# Task 16: Dead code, docblocks, Composer and README cleanup

- **Priority:** P3 hygiene
- **Depends on:** all other tasks (run last; earlier tasks may already have removed or used some items). Before deleting anything, `grep` to confirm it's still unused.
- **Files:** the whole non-vendor tree, plus the project root `README.md`

## Items

### Broken or dead code

1. **`modules/Base/Utils/TypeUtil.php` is broken and unused.**
   - `public static function toBool( $c ) { return self::instance()->toBool( $c ); }` calls **itself** (the static method), not `_toBool`, so it recurses forever. The same goes for `toBoolOrNull`.
   - `private static self $_instance;` is an uninitialised typed static, so `!self::$_instance` throws "must not be accessed before initialization".
   - `rest_sanitize_boolean` already covers its purpose. **Delete the class.**
2. Unused methods in `FileSystemService`: `ensureDirectory()`, `getFileNameWithoutExt()`, and `wpPathToFsPath()` (if task 04 replaced it). Unused in the controller: `none()` (task 03 may have removed it).
3. Unused classes (confirm each with grep): `ArchiveResponse`, `ChmodResponse`, `UploadResponse`, `FsResultData`, `WpUploadMultipleResponse` (task 12 may have merged it).
4. Empty hooks in `App` (`handleActivationHook`, `handleOnInit`): keep them only if they'll be used soon; otherwise remove them and their `add_action` calls. Don't remove the activation hook registration if task 01 gave it a purpose.
5. `ApiRoutes` is `final readonly class` and also marks promoted properties `private readonly`. That's redundant (legal, but noisy), so drop the inner `readonly`.

### Docblocks that are wrong

6. `FileSystemService::copy()` says `@return FsResultData|WP_Error`; it returns `FsItemData`.
7. `FileSystemService::list()` says "`$includeHidden` … Default true". Check this against the route default and make them consistent.
8. `ChmodResponse` uses `@param string? $data`, which is invalid syntax (`?string`).
9. `FsItemData` docblock: the `$type` description must match the vocabulary decided in task 10.
10. The `@see /wp-content/plugins/file-explorer/...` references in DTO docblocks are absolute install paths. Make them repo-relative.
11. Typos: "suppot" (ApiRoutes), "loeading" and "pf path" (service), "for to manage" (plugin header description), "my-arcive" (README).

### Composer and repo

12. If task 01 didn't already: `"type": "wordpress-plugin"`, stable dependencies, `composer validate` passes.
13. Add a `.gitattributes` `export-ignore` for `/tests`, `/.agents`, `phpunit.xml.dist` and the like, so release zips (`git archive`) stay clean.
14. Consider PHPStan (level 6+) with `szepeviktor/phpstan-wordpress`, plus PHPCS with WPCS tuned to the existing style. **Ask the user before adding them.** If approved, add them as dev dependencies and fix what they report, or add a baseline.

### README (project root)

15. JSON examples contain trailing commas and a missing comma between objects (the List Files example). Make every example valid JSON.
16. Examples must match the final API: routes (task 03), auth (task 09: Application Passwords, not Bearer), `type` vocabulary (task 10), upload error shape (task 12), delete `recursive` (task 11), chmod params (task 08), list depth and truncation (task 15), permissions and `DISALLOW_FILE_MODS` (task 06), protected paths (task 07), extract limits and overwrite (task 05).
17. The batch-upload "Failed response example (500)" shows `"success": true`; fix it to match task 12.
18. The upload cURL examples mix `-F` with `-d '{json}'`, which doesn't work (multipart and JSON bodies can't be combined). Use `-F "destination=/wp-content/assets-dir"`.
19. Add a short intro section: what the plugin does, requirements (PHP 8.3, WP 6.8, direct filesystem; see task 14), install, a security warning, and how to run tests.

## Acceptance criteria

- [x] `grep -rn "TypeUtil\|ensureDirectory\|getFileNameWithoutExt" --include=*.php . --exclude-dir=vendor` returns nothing.
- [x] Every JSON block in the README parses. Check with a short script that extracts the ```json fences and runs `json_decode` on each.
- [x] `composer validate` and `composer test` pass.
- [x] `php -l` passes for every non-vendor PHP file.

## Verification

- `composer test`
- `Get-ChildItem -Recurse -Filter *.php -Exclude vendor | % { php -l $_ }` (exclude `vendor/` properly).

## Notes from previous sessions

- (Batch 1) `composer.json` has an empty `require`. Consider adding `"php": ">=8.3"` so Composer's platform check matches the plugin header. Removing Dotenv also removed the generated `vendor/composer/platform_check.php`.
- (Batch 1) README: the third chmod cURL example says "recursively" but its body has no `"recursive": true`. The JSON examples also contain trailing commas, which makes them invalid JSON.
- (Batch 1) `FileSystemController::none()` was already removed in task 03.
- (Batch 3, task 04) `wpPathToFsPath()`, `pathAllowed()`, `ensureHasLeadingSlash()` and `$allowedPath` are gone; `ensureDirectory()` and `getFileNameWithoutExt()` are still unused. The project README should document that all paths are WP-relative, what `resolve()` rejects (400 vs 403), and the `file_explorer_allow_symlink_escape` filter (default `false`).
- (Batch 4, task 05) README should document the extract endpoint's new `overwrite` param (default `false`), the `file_explorer_extract_limits` filter (`max_entries` 10000, `max_total_bytes` 512 MiB, `max_ratio` 100, `ratio_threshold_bytes` 1 MiB), and its error codes: 422 `unsafe_archive_entry` (`data.entries`), 413 `archive_too_many_entries` / `archive_too_large` / `archive_ratio_exceeded`, 409 `target_exists` (`data.conflicts` = top-level names), 403 `unsafe_path` (symlink in the destination), 422 `zip_open_failed`, 507 `insufficient_storage`, 500 `extract_failed` (`data.failed`).
- (Batch 4, task 10) README examples need updating. `type` is now always `"f"` or `"d"` (rename, copy, move and chmod used to send `"dir"`/`"file"`), and a new nullable `mime` field carries the mime type (upload: from `wp_handle_upload()`; archive: `application/zip`). `wppath` is always WP-relative with a leading slash, so fix examples like `"wp-content/images/some-dir"`. The extract `dir` is WP-relative. Also: the list endpoint's `data` is serialized as a JSON **object** keyed by file name (the service keeps `dirlist()`'s keys), but the README shows an array; pick one (probably `array_values()` in `FileSystemService::list()`). `UploadResponse` and `ArchiveResponse` are unused and would leak the absolute `file` of `WpUploadResultData` if used; delete them. Also: `FileSystemController` now accepts an optional `FileSystemService` in its constructor (tests inject it).
- (Batch 6, tasks 08/11) `ChmodResponse` is still unused (chmod returns `FsItemResponse`); delete it. `extractOpenedZip()` still builds its `FsItemData` by hand; it could use `buildItemData()` (its `size` would then be null for directories). `copy()` still takes an `int|string|null $mode` that no caller passes; drop it or validate it like chmod's `parseMode()`. README: the List, Upload and Archive success examples still show `"type": "image/jpeg"` (the API sends `"f"` + `mime`); the chmod/copy/move/rename examples were fixed. The chmod 400 example shows the service message, but over REST an invalid `mode` is rejected earlier by the route `pattern` with WP's `rest_invalid_param`.
- (Batch 6) Follow-up for `PathPolicy`: `move()` and `rename()` of a directory only use `checkModify( includeContents: true )`, which doesn't scan for names-anywhere entries, so a directory holding a `.htaccess` can still be moved or renamed (delete, recursive chmod and overwrite now scan with `checkTreeModify()`). Decide whether moving a protected name counts as changing it.
- (Batch 7, task 12) `WpUploadMultipleResponse` is gone; batch upload items are the new `Dto\UploadItemResultData` (`name` = client name, `success`, `data` = `FsItemData`, `code`, `message`). The Upload single/multiple README sections are up to date (`type: "f"` + `mime`). `UploadResponse` is still unused (delete it). New filter to document in the Filters section: `file_explorer_upload_max_files` (default 50). `FileSystemService::upload()` now takes `?array`; `normalizeUploadedFile()` / `normalizeUploadedFiles()` are public static (the controller uses the latter to pair names with results).
- (Batch 7, task 13) README Create Archive section is up to date. `ArchiveResultData::url` is now `site_url()`-based via `pathToUrl()` (empty string when outside the root); it's still not sent to clients. New filter to list in the README Filters section: `file_explorer_archive_limits` (`max_entries` 10000, `max_total_bytes` 512 MiB). `ArchiveResponse` is still unused (delete it).
- (Batch 8, task 14) README must state the **direct filesystem requirement** (`FS_METHOD=direct`; otherwise every endpoint returns 503 `filesystem_unavailable`). `FsItemData::fromWpUploadResultData()` / `fromArchiveResultData()` are gone (use `FileSystemService::resultItemData()`). The comment above `request_filesystem_credentials` in `CapabilitiesTest::registeredRoutes()` is stale (the controller no longer builds a service on construction); that mock can go.
- (Batch 8, task 15) README list section: new `depth` param (integer, clamped), `recursive` now means "down to the max depth", response has a top-level `truncated` flag, entries are sorted (directories first, then name, case-insensitive), and a directory that wasn't listed has `files: null` (non-recursive listings used to give `[]`). New filters for the Filters section: `file_explorer_max_list_depth` (default 3) and `file_explorer_max_list_entries` (default 5000). A missing `include_hidden` means `false` at the endpoint (the service default is `true`); decide whether that's intended and document it. Pagination (`page` / `per_page`) was not implemented.
- (Batch 9, task 16, done) Decisions: `include_hidden` defaults to `false` in both the route (explicit `default`) and `FileSystemService::list()`. The user chose **PHPStan only** (no PHPCS, no Psalm): level 6 with `szepeviktor/phpstan-wordpress`, `composer analyse`, **no baseline**. The config sets `treatPhpDocTypesAsCertain: false` (filter results are re-checked on purpose) and `rememberPossiblyImpureFunctionValues: false` (filesystem state changes between calls). `copy()` lost its unused `$mode` param. Empty `App` hooks (activation, `init`) and the no-op `new SpaSetup()` were removed; the `SpaSetup` stub class stays. The controller has a new `boolParam()` helper wrapping `rest_sanitize_boolean()`.
- (Batch 9) Open follow-ups, not done (out of scope for a cleanup task):
  - REST error responses only carry `success`, `message`, `data: null`. The `WP_Error` code and extra data (`entries`, `failed`, `missing`, `conflicts`) never reach REST clients; the README now says so. Consider adding a `code` field (and maybe the extra data) to the envelope.
  - `move()` / `rename()` of a directory holding a names-anywhere protected entry (e.g. `.htaccess`) is still allowed (see the Batch 6 note); decide whether moving counts as modifying.
  - `extractOpenedZip()` still builds its `FsItemData` by hand (directory `size` is the raw `filesize()`, not null as with `buildItemData()`).
  - `composer validate` warns that the `version` field should be dropped if the package is ever published on Packagist.
