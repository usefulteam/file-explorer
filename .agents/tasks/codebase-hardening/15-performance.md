# Task 15: Performance: lazy service, list limits

- **Priority:** P2 performance
- **Depends on:** 03 (route helpers)
- **Files:** `api/ApiRoutes.php` (`registerRoutes`), `api/Controllers/FileSystemController.php` (constructor), `modules/Fs/Services/FileSystemService.php` (`list`), `modules/Fs/Dto/FsItemData.php` (`fromWpUploadResultData`)

## Problems

1. **The service is built on every REST request, site-wide.** `ApiRoutes::registerRoutes()` runs on `rest_api_init`, which fires for **every** REST request (block editor autosaves, WooCommerce, `/wp/v2/*`). It does `new FileSystemController()`, whose constructor does `new FileSystemService()`, which in turn:
   - `require_once ABSPATH . 'wp-admin/includes/file.php'` (a large file);
   - runs `WP_Filesystem()` (filesystem method detection, possible credential lookups, writing temp probe files).

   That cost lands on every unrelated REST call.
2. **Unbounded recursive listing.** `list( recursive: true )` on `/` walks the whole WordPress install (core, all plugins, `node_modules`, uploads) in one request. That can time out, exhaust memory, and return megabytes of JSON. `WP_Filesystem_Direct::dirlist()` accepts `$recursive` as **bool or int (depth)**, but only a bool is passed.
3. **No pagination or sorting.** Large directories such as `uploads/2024/05` with thousands of files are returned all at once, in filesystem order.
4. **`FsItemData::fromWpUploadResultData` does `new FileSystemService()` for every uploaded file** (repeating #1 per file). Task 14 also covers this; whichever task runs first should fix it and note it in the other task's notes.

## Required changes

1. Make the controller and service lazy. The controller should hold `?FileSystemService` and create it on first use (`private function fs(): FileSystemService`). Route registration should only reference callables. Nothing heavy may run in `rest_api_init`.
2. In `list`:
   - Accept `recursive` as a boolean **or** a `depth` integer param. Clamp depth to a filterable maximum (`file_explorer_max_list_depth`, default 3), with `true` meaning the maximum.
   - Add a filterable cap on total entries returned (default e.g. 5,000). If the cap is hit, stop walking and set a `truncated: true` flag in the response.
   - Optional (state it in your summary): `page` and `per_page` for the top level, with `X-WP-Total` / `X-WP-TotalPages` headers, following WP REST conventions. Sort by type (directories first), then name, case-insensitively.
3. Make sure `include_hidden` still works. Note that it may have been broken by the duplicate-key bug fixed in task 03.

## Acceptance criteria

- [ ] With the plugin active, a request to `/wp-json/wp/v2/types` doesn't load `wp-admin/includes/file.php` because of this plugin. Unit test: registering routes doesn't construct `FileSystemService` (use a static counter or a mock).
- [ ] `list` with `recursive=true` on a test tree 6 levels deep returns at most the configured depth.
- [ ] Hitting the entry cap returns `truncated: true`.
- [ ] Directories are listed before files, then sorted by name.

## Verification

- `composer test`

## Notes from previous sessions

- (Batch 8, task 14) Already done there: problem #4 (`FsItemData` no longer builds a service; uploads use `FileSystemService::resultItemData()`), and the controller is lazy (`fs()` builds the service with `FileSystemService::fromWordPress()` on first endpoint call; the constructor stores nothing heavy). Task 15 still has to add the "registering routes doesn't build the service" test and the list limits.
- (Batch 8, task 15, done) `list()` now returns `DirListResultData` (`items`, `truncated`) and takes `?int $depth`. It walks breadth-first with non-recursive `dirlist()` calls (`walkList()` / `listLevel()` / `assembleList()`), sorts each level, never descends into symlinks, and stops at the cap (so shallow entries win). `DirListResponse` has `truncated`; the `/files` GET route has a `depth` integer arg. Optional pagination was **not** done. Tests: `tests/Unit/ListPerformanceTest.php`.
