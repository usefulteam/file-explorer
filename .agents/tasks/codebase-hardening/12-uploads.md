# Task 12: Fix single and multiple upload

- **Priority:** P1 bug
- **Depends on:** 04 (resolver), 10 (`WpUploadResultData` copy-paste fix and the `type` vocabulary)
- **Files:** `modules/Fs/Services/FileSystemService.php` (`upload`, `uploadMultiple`, `customUploadDir`, `pathToUrl`), `api/Controllers/FileSystemController.php` (`upload`, `uploadMultiple`), `modules/Fs/Response/UploadMultipleResponse.php`, `modules/Fs/Response/WpUploadMultipleResponse.php`, `modules/Fs/Dto/FsItemData.php` (`fromWpUploadResultData`), project root `README.md` (upload sections)

## Problems

### Single upload: `FileSystemService::upload( array $file, ?string $destination = null )`

1. **Type mismatch causes a fatal.** The controller passes `$file = isset( $files['file'] ) && is_array(...) ? $files['file'] : null;`. Under `strict_types=1`, passing `null` to `array $file` throws a TypeError, giving an HTML/500 response instead of the intended 400 `no_file`.
2. **The argument is ignored.** The method then does `$file = $_FILES['file'];`, so the argument is ignored and an `Undefined array key` warning appears when it's absent. The service shouldn't touch superglobals.
3. **The PHP upload error code isn't checked** (`UPLOAD_ERR_INI_SIZE` etc.) before calling `wp_handle_upload`. WP does check it, but its messages are generic. Fine to leave as is, but confirm it.
4. **Every upload error becomes a 500.** Most are client errors (bad type, too large) and should be 400 or 413.
5. **Filter cleanup isn't guaranteed.** `add_filter( 'upload_dir', ... )` / `remove_filter` aren't in `try/finally`. If `wp_handle_upload` throws, the filter stays attached for the rest of the request.
6. **Destination must be a directory.** If the custom destination exists but is a file, the result is undefined. Require that it's a directory, or allow creating it (`wp_mkdir_p`) if it doesn't exist; decide and document.

### Multiple upload: `uploadMultiple( array $files, ?string $destination )`

7. **Wrong array key (it never works).** The controller passes `$request->get_file_params()`, i.e. the whole `$_FILES` array, keyed by field name: `['files' => ['name' => [...], 'type' => [...], ...]]`. The service loops over `$files['name']`, which doesn't exist, so it uploads nothing and returns `[]`. It needs `$files['files']`. Validate that each sub-array exists and has matching lengths.
8. **Wrong status logic in the controller:**

   ```php
   if ( count( $all_errors ) === count( $result ) ) { 500 "Files upload failed." }
   else { 207 "Some files were uploaded successfully." }
   ```

   - All succeeded → 207 "Some files…" (should be 200 "All files uploaded successfully").
   - Empty result → `0 === 0` → 500.
   - Fix: all ok → 200, mixed → 207, all failed → 400 or 500 depending on the errors, empty → 400.
9. **`success` is always true unless the whole result is a `WP_Error`**, even when every file failed. Set `success` to match the outcome (`true` only if at least one file succeeded, or only if all did; pick one and document it).
10. **Per-file errors serialise badly.** They're raw `WP_Error` objects, which `json_encode` as `{"errors":{...},"error_data":{...}}`, not the `{code, message, data}` the README shows. Map each to `['name' => <original filename>, 'code' => ..., 'message' => ...]`, and include the original filename in successful items too, so clients can match results to inputs.
11. **Two nearly identical response classes.** `WpUploadMultipleResponse` exists only to be converted to `UploadMultipleResponse`. Simplify to one response type built directly in the controller.
12. **Duplicated logic.** `upload()` and `uploadMultiple()` duplicate the capability, destination and filter code. `uploadMultiple` should normalise the array into single-file arrays and call one shared private routine (with the filter attached once, inside `try/finally`).
13. **No limit on the number of files.** Add a filterable maximum per request (e.g. 50).

### Shared

14. **`customUploadDir()` returns `'subdir' => ''`** and relies on `pathToUrl()`. Check that the uploaded file URL is correct when WordPress lives in a subdirectory (`site_url()` vs ABSPATH). `pathToUrl` has a fallback branch that treats a non-ABSPATH path as relative; after task 04 that should be impossible, so remove it.
15. **Unrestricted mime types (note only).** `wp_handle_upload` with `test_form => false` still applies `test_type`, so the WordPress mime allow-list applies. Users with `unfiltered_upload` bypass it; task 07's extension block still has to apply after the upload, on the final filename. Mention this in a code comment.

## Acceptance criteria (unit tests; mock `wp_handle_upload` with Brain Monkey)

- [ ] Single upload with no file → 400 `no_file` (no TypeError).
- [ ] The service doesn't read `$_FILES` (grep).
- [ ] Batch of 2 valid files → 200, `success:true`, 2 items with WP-relative `wppath`.
- [ ] Batch with 1 valid and 1 invalid → 207, each item identifies its original filename, and the error is `{code, message}`.
- [ ] Batch with all invalid → 4xx, `success:false`.
- [ ] The `upload_dir` filter is removed even when `wp_handle_upload` throws.
- [ ] The README upload examples match the field names (`file`, `files[]`, `destination`) and responses.

## Verification

- `composer test`

## Notes from previous sessions

- (Batch 3, task 04) `upload()` and `uploadMultiple()` now take a **WP-relative** `$destination` (null = default upload dir; the controller maps `''` to null), resolve it, and store the resolved absolute path in `$this->uploadDir`. `pathToUrl()` now goes through `fsPathToWpPath()` (prefix-only strip) instead of `str_replace()`.
- (Batch 4, task 10) `WpUploadResultData::fromArray` now reads `url`/`type` from their own keys. Upload responses have `type: 'f'` plus `mime` (from `wp_handle_upload()`'s `type`), and `FsItemData::fromWpUploadResultData()` / `UploadMultipleResponse::fromWpUploadMultipleResponse()` take an optional `FileSystemService` (the controller passes its own). `fsPathToWpPath()` now returns **null** for paths outside the root, so an upload that lands outside `ABSPATH` (e.g. `WP_CONTENT_DIR` moved outside it) gets `wppath: null` and `pathToUrl()` returns null. Upload error messages pass through the private `scrubPaths()`. Bugs seen while testing: the controller passes `null` to `upload( array $file )` when the request has no `file` param, which is a TypeError (should be a 400); `upload()` ignores `$file` and reads `$_FILES['file']`; and `uploadMultiple()` iterates `$files['name']` on the whole file-params array. `tests/Unit/ResponsePathLeakTest.php` shows how to fake `wp_handle_upload()`, and the new `tests/stubs/class-wp-rest.php` has `WP_REST_Request::set_file_params()`.
- (Batch 5, task 07) Both upload methods call `checkUploadName( $name, $destination )` before `wp_handle_upload()` (blocked extension on the sanitized name; protected target when a destination is given) and `checkUploadedFile( $result['file'] )` afterwards (re-checks the final name/path and deletes a refused file). In `uploadMultiple()` a refused file becomes a per-file 403 WP_Error in the results. They currently check `$_FILES['file']['name']` / `$files['name'][$i]`; when you fix which array is read, keep both checks on the array that is actually uploaded. Tests: `tests/Unit/PathPolicyTest.php` (`testUpload*`).
