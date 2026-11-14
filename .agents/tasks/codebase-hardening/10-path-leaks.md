# Task 10: Stop leaking absolute server paths in responses

- **Priority:** P1 security (information disclosure) and API correctness
- **Depends on:** 04 (the boundary-aware `fsPathToWpPath`)
- **Files:** `modules/Fs/Dto/FsItemData.php` (`fromWpDirListItemData`, `fromWpUploadResultData`), `modules/Fs/Dto/WpUploadResultData.php` (`fromArray`), `modules/Fs/Dto/ExtractResultData.php`, `modules/Fs/Services/FileSystemService.php` (`extractArchive` return, `archive` return), `api/Controllers/FileSystemController.php` (`list`)

## Context

The code clearly intends never to expose absolute server paths. There are comments such as "Prevent exposing full path of the uploaded file", and the README shows WP-relative `wppath` values like `/wp-content/images/image.jpg`. Several paths still leak.

## Problems

1. **`list` leaks.** `FileSystemController::list()` calls `FsItemData::fromWpDirListItemData( $file, $path )` with `$path` = the **absolute** sanitised path. Inside:

   ```php
   $wp_dir_path = null;
   if ( ! is_null( $contained_path ) ) {
       $wp_dir_path = $data->type === 'd' ? "$contained_path/$data->name" : $contained_path;
   }
   return new self(
       name: $data->name,
       wppath: "$contained_path/$data->name",   // absolute path → leaked
       ...
       files: ... self::fromWpDirListItemData( $child_item, $wp_dir_path ) ...
   ```

   `$wp_dir_path` is computed but only used for children. Every item's `wppath` is an absolute FS path such as `/var/www/html/wp-content/x.jpg`.
2. **Upload leaks through `type`.** A copy-paste bug in `WpUploadResultData::fromArray`:

   ```php
   url:  isset( $data['url'] )  && is_string( $data['file'] ) ? $data['file'] : '',
   type: isset( $data['type'] ) && is_string( $data['file'] ) ? $data['file'] : '',
   ```

   Both `url` and `type` are set to `$data['file']` (the absolute path). `FsItemData::fromWpUploadResultData` copies `$data->type` into the response, so every upload response's `type` field is the absolute server path.
3. **Extract leaks.** `ExtractResultData::$dir` is set to the absolute `$destination`.
4. **Error messages:** check that no `WP_Error` message includes an absolute path. For example, the chmod "Failed to change permissions" message is fine, but audit them all.
5. **Inconsistent `type` vocabulary.** `type` is `'d'` / `'f'` in list and extract, `'dir'` / `'file'` in rename, copy and move (via `FsItemData` constructor calls), always `'f'` in chmod, a mime type in upload (intended, though currently broken by bug 2), and `'application/zip'` in archive. The README says `type` "can also be the file's mime type". Settle on one meaning:
   - **Recommended:** `type` is `'d'` / `'f'`, plus a separate nullable `mime` field.
   - Apply it in every factory and constructor call, and tell task 16 to update the README examples if you don't do it here.

## Required changes

1. `FsItemData::fromWpDirListItemData()` takes the **WP-relative** parent path (`/wp-content/images`) and builds `wppath` as `rtrim( $parent, '/' ) . '/' . $name`. Recurse for children with the child directory's WP-relative path. Remove the misleading `$wp_dir_path` logic.
2. The controller converts the listed directory to WP-relative before calling the factory (`fsPathToWpPath`), or the service returns WP-relative data directly. Choose whichever fits task 04's design.
3. Fix `WpUploadResultData::fromArray` to read `url` from `$data['url']` and `type` from `$data['type']`.
4. `ExtractResultData::$dir` holds a WP-relative path.
5. Unify `type` as described above (add a `mime` property to `FsItemData` if you go with the recommendation).
6. Add a single guard for tests: a helper `assertNoAbsolutePath( mixed $response )` that JSON-encodes the response and asserts it doesn't contain `wp_normalize_path( ABSPATH )`. Use it in every endpoint test, including those in later tasks.

## Acceptance criteria (unit tests)

- [ ] List of `/wp-content` → every `wppath` starts with `/wp-content/`, including nested `files` when `recursive=true`, and no response contains ABSPATH.
- [ ] Upload response: `type` is `f` (or a mime type in `mime`), never a path.
- [ ] Extract response: `dir` is WP-relative.
- [ ] `type` uses one vocabulary everywhere (grep the `FsItemData(` constructor calls).

## Verification

- `composer test`

## Notes from previous sessions

- (Batch 3, task 04) Service methods now take **WP-relative** paths. `FileSystemController::list()` re-resolves the listed directory (`$listed_dir = $this->fsService->resolve( $path )`) only to keep passing an **absolute** path to `FsItemData::fromWpDirListItemData()`; switch it to `$this->fsService->fsPathToWpPath( $listed_dir )` here.
- (Batch 3, task 04) `fsPathToWpPath()` now strips only a leading root (as given or canonical, boundary-aware), returns `/` for the root itself (it used to return `''`), and returns paths **outside** the root unchanged apart from a leading slash, i.e. it still leaks them. Decide whether outside paths should become `null`/an error.
