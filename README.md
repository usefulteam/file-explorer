## Development

`vendor/` is not committed. After cloning, run `composer install` (PHP ≥ 8.3) before loading the plugin; the exact dependency versions are pinned in `composer.lock`. Release builds must use `composer install --no-dev` so the test tooling isn't shipped.

### Running tests

```bash
composer test
```

The unit tests use PHPUnit and [Brain Monkey](https://giuseppe-mazzapica.gitbook.io/brain-monkey) and need no WordPress install or database:

- `tests/bootstrap.php` points `ABSPATH` at a per-run directory under the system temp dir (`fe-tests-<pid>/wp/`) and deletes it when the run ends.
- `tests/stubs/` holds small copies of the WordPress functions and classes the plugin uses (`wp_normalize_path`, `WP_Error`, a native-PHP `WP_Filesystem_Direct`, …).
- Functions that depend on the current user or site (e.g. `current_user_can`) are mocked per test with `Brain\Monkey\Functions\when()`.
- Extend `Usefulteam\FileExplorer\Tests\Unit\TestCase`, which wires up Brain Monkey, empties `ABSPATH` around every test and offers `makeTree()` for creating fixture files.

## Authentication

The plugin has no token (Bearer/JWT) authentication of its own. Every endpoint requires an authenticated WordPress user, using one of:

- **Cookie + nonce** (same-origin, e.g. a UI inside `wp-admin`): send the logged-in cookies plus an `X-WP-Nonce` header created with `wp_create_nonce( 'wp_rest' )`.
- **Application Passwords** (scripts, external or mobile clients): create one under *Users → Profile → Application Passwords* and send it with HTTP Basic auth, e.g. `curl -u "USERNAME:APPLICATION_PASSWORD"`. Only use this over HTTPS.

The plugin sends no CORS headers itself; cross-origin requests are handled by WordPress core's REST CORS behaviour.

## Permissions

The file explorer can read and write any file under the WordPress root, so it is restricted to administrators:

| Site type   | Required capability                       |
| ----------- | ----------------------------------------- |
| Single site | `manage_options` (Administrator)          |
| Multisite   | `manage_network_options` (Super Admin)    |

On multisite, sub-site administrators are refused because every site of the network shares the same files (core, `wp-config.php`, other sites' plugins and themes).

The check is done in one place (`Modules\Fs\Services\Capabilities`) and used twice: by every route's `permission_callback`, so users without the capability get WordPress's standard `rest_forbidden` response (401 when logged out, 403 otherwise) before any handler runs, and again inside `FileSystemService` as defence in depth.

Operations are grouped as `list`, `read`, `write` (rename, copy, move, upload, archive, extract), `delete` and `chmod`.

### `DISALLOW_FILE_MODS`

When `DISALLOW_FILE_MODS` is `true` in `wp-config.php`, only listing is allowed. Every write, delete and chmod request is refused with a 403 and the error code `file_mods_disallowed`. The constant is read through core's `wp_is_file_mod_allowed( 'file_explorer' )`, so core's `file_mod_allowed` filter applies too.

### Filters

- `file_explorer_capability` (`string $capability, string $operation`): change the required capability, per operation. Lowering it hands that role write access to the whole install, including `wp-config.php`.
- `file_explorer_respect_disallow_file_mods` (`bool $respect`, default `true`): return `false` to allow writes even when `DISALLOW_FILE_MODS` is set. This defeats the purpose of the constant: anyone with the required capability can write PHP code to the server again.

## Protected paths and blocked file types

Even an administrator can't use the file explorer to run code on the server or break the site with one request. Two lists are applied after the path sandbox (`Modules\Fs\Services\PathPolicy`). Listing is never affected.

### Protected paths (`403 protected_path`)

These can be listed but never written, overwritten, deleted, renamed, moved or chmodded:

- `wp-config.php` in the WordPress root and one level above it;
- `.htaccess`, `.user.ini` and `php.ini` anywhere;
- `wp-admin/`, `wp-includes/` and the root core files (`index.php`, `wp-*.php`);
- this plugin's own directory;
- the WordPress root itself.

Deleting, renaming or moving a directory that **contains** a protected path (e.g. `/wp-content/plugins`, which holds this plugin), or chmodding it recursively, is refused too.

`wp-config.php` (or a directory containing it, i.e. the root) also can't be **copied** or **archived**, so its secrets can't be exposed in e.g. `wp-content/uploads`.

### Blocked file types (`403 blocked_file_type`)

Upload, rename, copy (including every file inside a copied directory), move, archive (the zip's own name) and extract can't create files with these extensions:

`php`, `php3`, `php4`, `php5`, `php7`, `php8`, `phtml`, `phar`, `pht`, `phps`, `cgi`, `pl`, `py`, `asp`, `aspx`, `jsp`, `sh`, `htaccess`, `user.ini`

Every dot-segment counts, not only the last one: `shell.php.jpg` is refused because some Apache setups run it as PHP. `php.txt` is fine (the first segment is the name, not an extension).

**Archives:** if any entry of a zip has a blocked type or would land on a protected path, the **whole extraction is refused** and nothing is written. `data.entries` lists the offending entries.

**Uploads:** the name is checked before `wp_handle_upload()` runs, and the final file is checked again afterwards (WordPress or a filter may rename it); a refused file is removed.

Names are compared case-insensitively, and a trailing dot or space and any `:stream` suffix are ignored, so Windows aliases such as `WP-CONFIG.PHP`, `wp-config.php.` or `x.php::$DATA` are caught too.

### Filters

- `file_explorer_protected_paths` (`string[] $paths`): add protected entries. `/exact/path.php` (globs `*`, `?`, `[...]` allowed within one segment), `/directory/` (the directory and everything inside it), or `name` (a file or directory with that name anywhere).
- `file_explorer_blocked_extensions` (`string[] $extensions`): add blocked extensions, without the leading dot (e.g. `'svg'`).
- `file_explorer_god_mode` (`bool`, default `false`): **god mode.** Without it, the two filters above can only **add** entries; any default you remove is put back. Returning `true` lets them remove defaults, which allows uploading and running PHP or overwriting `wp-config.php` for anyone with the plugin's capability. God mode is always off while `DISALLOW_FILE_EDIT` is `true`.

## API Response Examples

Below are example requests demonstrating how to interact with each API endpoint.

### List Files

List files and directories in a specified path.

`GET /wp-json/file-explorer/v1/files`

| URL Query Params | Required | Value Example                                |
| ---------------- | -------- | -------------------------------------------- |
| `path`           | No       | `"/wp-content/images"`                       |
| `include_hidden` | No       | Either: `"0"`, `"1"`, `"true"`, or `"false"` |
| `recursive`      | No       | Either: `"0"`, `"1"`, `"true"`, or `"false"` |

**cURL example:**

```bash
# List files in root directory:
curl -X GET "https://your-domain.com/wp-json/file-explorer/v1/files" \
  -u "USERNAME:APPLICATION_PASSWORD" \
	-H "Content-Type: application/json"

# List files in a specific directory:
curl -X GET "https://your-domain.com/wp-json/file-explorer/v1/files?path=/wp-content/images" \
  -u "USERNAME:APPLICATION_PASSWORD" \
	-H "Content-Type: application/json"

# Using all optional URL query params:
curl -X GET "https://your-domain.com/wp-json/file-explorer/v1/files?path=/wp-content/images&include_hidden=true&recursive=true" \
  -u "USERNAME:APPLICATION_PASSWORD" \
	-H "Content-Type: application/json"

```

**Success response example (200):**
```json
{
  "success": true,
  "message": "Directory content retrieved successfully.",
  "data": [
		{
			"name": "image.jpg",
			"wppath": "/wp-content/images/image.jpg",
			"permsn": "0644",
			"size": 245760,
			"lastmodunix": 1703097600,
			"type": "image/jpeg",
			"files": null,
		}
		{
			"name": "some-dir",
			"wppath": "wp-content/images/some-dir",
			"permsn": "0755",
			"size": 4096,
			"lastmodunix": 1703097600,
			"type": "d",
			"files": null,
		}
  ]
}
```

**Error response example (400):**
```json
{
  "success": false,
  "message": "Provided path is not a directory.",
  "data": null
}
```

### Rename File or Directory

Rename a file or directory to a new name.

`PATCH /wp-json/file-explorer/v1/files/rename`

| Request Body Params | Required | Value Example                        |
| ------------------- | -------- | ------------------------------------ |
| `path`              | Yes      | `"/wp-content/images/old-image.jpg"` |
| `new_name`          | Yes      | `"new-image.jpg"`                    |

`new_name` must be a single name: one containing `/` or `\` is refused with `400 invalid_name`
(use [Move](#move-file-or-directory) to change directories). It then goes through WordPress's
`sanitize_file_name()`, so e.g. `"my  file.txt"` becomes `"my-file.txt"`; the response's `name` and
`wppath` show the final name. A name that sanitizes to nothing (e.g. `".."`) is refused with
`400 invalid_name`.

**cURL example:**

```bash
# Rename a file
curl -X PATCH \
  "https://your-wordpress-site.com/wp-json/file-explorer/v1/files/rename" \
  -u "USERNAME:APPLICATION_PASSWORD" \
  -H "Content-Type: application/json" \
  -d '{
		"path": "/wp-content/images/old-image.jpg",
    "new_name": "new-image.jpg"
  }'

# Rename a directory
curl -X PATCH \
  "https://your-wordpress-site.com/wp-json/file-explorer/v1/files/rename" \
  -u "USERNAME:APPLICATION_PASSWORD" \
  -H "Content-Type: application/json" \
  -d '{
    "path": "/wp-content/documents/old-dir",
    "new_name": "new-dir"
  }'
```

**Success response example (200):**
```json
{
  "success": true,
  "message": "File or directory renamed successfully.",
  "data": {
		"name": "new-image.jpg",
		"wppath": "/wp-content/images/new-image.jpg",
		"permsn": "0644",
		"size": 245760,
		"lastmodunix": 1703097600,
		"type": "f",
		"files": null,
		"mime": null
	}
}
```

**Error response example (409):**
```json
{
  "success": false,
  "message": "Target path already exists.",
  "data": null
}
```

### Delete File or Directory

Delete a file or directory from the server

`DELETE /wp-json/file-explorer/v1/files?path=path-to-item-to-delete`

| URL Query Params | Required | Value Example                             |
| ---------------- | -------- | ----------------------------------------- |
| `path`           | Yes      | `/wp-content/documents/some-document.pdf` |
| `recursive`      | No       | Either: `0`, `1`, `true`, or `false`      |

- Files and empty directories are deleted as is. A non-empty directory is only deleted with
  `recursive=true`; otherwise the response is `409 directory_not_empty`.
- Recursive deletion never follows symlinks: a symlink is removed, not what it points to.
- If a protected path (e.g. a `.htaccess`) is anywhere in the directory, nothing is deleted
  (`403 protected_path`). The WordPress root itself can never be deleted (`403 protected_path`).

**cURL example:**

```bash
# Delete a file
curl -X DELETE \
  "https://your-wordpress-site.com/wp-json/file-explorer/v1/files?path=/wp-content/documents/some-document.pdf" \
  -u "USERNAME:APPLICATION_PASSWORD"

# Delete an empty directory
curl -X DELETE \
  "https://your-wordpress-site.com/wp-json/file-explorer/v1/files?path=/wp-content/documents" \
  -u "USERNAME:APPLICATION_PASSWORD"

# Delete a directory with everything inside it
curl -X DELETE \
  "https://your-wordpress-site.com/wp-json/file-explorer/v1/files?path=/wp-content/documents&recursive=true" \
  -u "USERNAME:APPLICATION_PASSWORD"
```

**Success response example (200):**
```json
{
  "success": true,
  "message": "File or directory deleted successfully.",
}
```

**Error response example (404):**
```json
{
  "success": false,
  "message": "File or directory not found.",
}
```

### Copy File or Directory

Copy a file or directory.

`POST /wp-json/file-explorer/v1/files/copy`

| Request Body Params | Required | Value Example                         |
| ------------------- | -------- | ------------------------------------- |
| `path`              | Yes      | `"/wp-content/images/image.jpg"`      |
| `destination`       | Yes      | `"/wp-content/backups/new-image.jpg"` |
| `overwrite`         | No       | Either: `0`, `1`, `true`, or `false`  |

- Directories are copied with everything inside them. A directory that contains symlinks is
  refused (`422 contains_symlink`) instead of being copied through the links.
- The destination can't be the source, be inside it, or contain it (`400 invalid_destination`).
- An existing destination gives `409 target_exists`, unless `overwrite` is `true`. Then it's
  replaced (not merged), but only by an item of the same type: a file never replaces a
  directory or the other way round (`409 target_type_mismatch`). The old item is only removed
  once the copy succeeded.
- A failed copy is `500 copy_failed`, and a partial copy is removed.

**cURL example:**

```bash
# Copy a file
curl -X POST \
  "https://your-wordpress-site.com/wp-json/file-explorer/v1/files/copy" \
  -u "USERNAME:APPLICATION_PASSWORD" \
  -H "Content-Type: application/json" \
  -d '{
		"path": "/wp-content/images/image.jpg",
    "destination": "/wp-content/backups/new-image.jpg"
  }'

# Copy a directory
curl -X POST \
  "https://your-wordpress-site.com/wp-json/file-explorer/v1/files/copy" \
  -u "USERNAME:APPLICATION_PASSWORD" \
  -H "Content-Type: application/json" \
  -d '{
		"path": "/wp-content/source-folder",
    "destination": "/wp-content/copied-folder",
		"overwrite": true
  }'
```

**Success response example (200):**
```json
{
  "success": true,
  "message": "File or directory copied successfully.",
  "data": {
		"name": "new-image.jpg",
		"wppath": "/wp-content/backups/new-image.jpg",
		"permsn": "0644",
		"size": 245760,
		"lastmodunix": 1703097600,
		"type": "f",
		"files": null,
		"mime": null
	}
}
```

**Error response example (409):**
```json
{
  "success": false,
  "message": "File or directory already exists at destination.",
  "data": null
}
```

### Move File or Directory

Move a file or directory to another location.

The `destination` param in body request should contain the new path,
including the new name.

`PATCH /wp-json/file-explorer/v1/files/move`

| Request Body Params | Required | Value Example                        |
| ------------------- | -------- | ------------------------------------ |
| `path`              | Yes      | `"/wp-content/images/image.jpg"`     |
| `destination`       | Yes      | `"/wp-content/backups/image.jpg"`    |
| `overwrite`         | No       | Either: `0`, `1`, `true`, or `false` |

- The destination can't be the source, be inside it, or contain it (`400 invalid_destination`).
- `overwrite` works as for [Copy](#copy-file-or-directory): it replaces an existing item of the
  same type (`409 target_exists` without it, `409 target_type_mismatch` for a file over a
  directory or the other way round). The old item is only removed once the move succeeded.
- A failed move is `500 move_failed`.

**cURL example:**

```bash
# Move a file
curl -X PATCH \
  "https://your-wordpress-site.com/wp-json/file-explorer/v1/files/move" \
  -u "USERNAME:APPLICATION_PASSWORD" \
  -H "Content-Type: application/json" \
  -d '{
		"path": "/wp-content/images/image.jpg",
    "destination": "/wp-content/backups/image.jpg"
  }'

# Move "documents" directory from "wp-content" to "wp-content/themes".
curl -X PATCH \
  "https://your-wordpress-site.com/wp-json/file-explorer/v1/files/move" \
  -u "USERNAME:APPLICATION_PASSWORD" \
  -H "Content-Type: application/json" \
  -d '{
		"path": "/wp-content/documents",
    "destination": "/wp-content/themes/documents",
		"overwrite": true
  }'

# Move "documents" directory from "wp-content" to "wp-content/themes" and rename it to "new-documents".
curl -X PATCH \
  "https://your-wordpress-site.com/wp-json/file-explorer/v1/files/move" \
  -u "USERNAME:APPLICATION_PASSWORD" \
  -H "Content-Type: application/json" \
  -d '{
		"path": "/wp-content/documents",
    "destination": "/wp-content/themes/new-documents",
		"overwrite": true
  }'
```

**Success response example (200):**
```json
{
  "success": true,
  "message": "File or directory moved successfully.",
  "data": {
		"name": "image.jpg",
		"wppath": "/wp-content/backups/image.jpg",
		"permsn": "0644",
		"size": 245760,
		"lastmodunix": 1703097600,
		"type": "f",
		"files": null,
		"mime": null
	}
}
```

**Error response example (404):**
```json
{
  "success": false,
  "message": "Source does not exist.",
  "data": null
}
```

### Upload Single File

Upload a single file to the server

`POST /wp-json/file-explorer/v1/files/upload`

Send it as `multipart/form-data`.

| Request Body Params | Required | Value Example              |
| ------------------- | -------- | -------------------------- |
| `file`              | Yes      | The file (one file field)  |
| `destination`       | No       | `"/wp-content/assets-dir"` |

`destination` must be an **existing directory** (404 if it's missing, 400 if it's a file; it is never created). Without it, the file goes to WordPress's default upload directory (e.g. `/wp-content/uploads/2025/01`). WordPress's allowed file types apply (users with the `unfiltered_upload` capability bypass them), and the plugin's blocked types apply to everyone (see [Protected paths and blocked file types](#protected-paths-and-blocked-file-types)). A file with the same name gets a unique name (`file-1.jpg`).

**cURL example:**

```bash
# Upload a file to WordPress's default upload directory
curl -X POST "https://your-wordpress-site.com/wp-json/file-explorer/v1/files/upload" \
  -u "USERNAME:APPLICATION_PASSWORD" \
  -F "file=@/path/to/your/file.jpg"

# Upload a file to a specific directory
curl -X POST "https://your-wordpress-site.com/wp-json/file-explorer/v1/files/upload" \
  -u "USERNAME:APPLICATION_PASSWORD" \
  -F "file=@/path/to/your/file.jpg" \
  -F "destination=/wp-content/assets-dir"

```

**Success response example (200):**
```json
{
  "success": true,
  "message": "File uploaded successfully.",
  "data": {
    "name": "file.jpg",
    "wppath": "/wp-content/uploads/2025/01/file.jpg",
    "permsn": "0644",
    "size": 245760,
    "lastmodunix": 1703097600,
    "type": "f",
    "files": null,
    "mime": "image/jpeg"
  }
}
```

**Error response example (400):**
```json
{
  "success": false,
  "message": "No file uploaded.",
  "data": null
}
```

Error statuses: 400 for a missing or malformed file, a partial upload or a file type WordPress refuses; 403 for a blocked type or protected destination; 404 / 400 for a bad `destination`; 413 when the file exceeds PHP's `upload_max_filesize`; 500 when the server can't store the file.

### Upload Multiple Files

Upload multiple files to the server in a single request.

`POST /wp-json/file-explorer/v1/files/batch-upload`

Send it as `multipart/form-data`.

| Request Body Params | Required | Value Example                                |
| ------------------- | -------- | -------------------------------------------- |
| `files[]`           | Yes      | One field per file (all named `files[]`)     |
| `destination`       | No       | `"/wp-content/assets-dir"`                   |

Each file is handled like a single upload (same `destination` and type rules), and one file failing doesn't stop the others. At most 50 files per request (413 otherwise; change it with the `file_explorer_upload_max_files` filter).

`data` has one entry per file, **in the order sent**. `name` is always the name the client sent, so results can be matched to inputs; the stored file (whose name may differ, e.g. `file-1.jpg`) is in `data`. A failed file has `success: false` with `code` and `message`.

| Outcome                    | Status                                                      | `success` |
| -------------------------- | ----------------------------------------------------------- | --------- |
| Every file uploaded        | 200                                                         | `true`    |
| Some files uploaded        | 207                                                         | `true`    |
| No file uploaded           | The files' common status, else 400 (client errors) or 500   | `false`   |
| No / malformed `files[]`   | 400 (`data: null`)                                          | `false`   |

**cURL example:**

```bash
# Upload multiple files to WordPress's default upload directory
curl -X POST \
  "https://your-wordpress-site.com/wp-json/file-explorer/v1/files/batch-upload" \
  -u "USERNAME:APPLICATION_PASSWORD" \
  -F "files[]=@/path/to/file1.jpg" \
  -F "files[]=@/path/to/file2.png"

# Upload multiple files to a specific directory
curl -X POST \
  "https://your-wordpress-site.com/wp-json/file-explorer/v1/files/batch-upload" \
  -u "USERNAME:APPLICATION_PASSWORD" \
  -F "files[]=@/path/to/file1.jpg" \
  -F "files[]=@/path/to/file2.png" \
  -F "destination=/wp-content/assets-dir"
```

**Success response example (200):**
```json
{
  "success": true,
  "message": "All files uploaded successfully.",
  "data": [
    {
      "name": "file1.jpg",
      "success": true,
      "data": {
        "name": "file1.jpg",
        "wppath": "/wp-content/uploads/2025/01/file1.jpg",
        "permsn": "0644",
        "size": 245760,
        "lastmodunix": 1703097600,
        "type": "f",
        "files": null,
        "mime": "image/jpeg"
      },
      "code": null,
      "message": null
    },
    {
      "name": "file2.png",
      "success": true,
      "data": {
        "name": "file2.png",
        "wppath": "/wp-content/uploads/2025/01/file2.png",
        "permsn": "0644",
        "size": 102400,
        "lastmodunix": 1703097600,
        "type": "f",
        "files": null,
        "mime": "image/png"
      },
      "code": null,
      "message": null
    }
  ]
}
```

**Partial success response example (207):**
```json
{
  "success": true,
  "message": "Some files were uploaded successfully.",
  "data": [
    {
      "name": "file1.jpg",
      "success": true,
      "data": {
        "name": "file1.jpg",
        "wppath": "/wp-content/uploads/2025/01/file1.jpg",
        "permsn": "0644",
        "size": 245760,
        "lastmodunix": 1703097600,
        "type": "f",
        "files": null,
        "mime": "image/jpeg"
      },
      "code": null,
      "message": null
    },
    {
      "name": "tool.exe",
      "success": false,
      "data": null,
      "code": "upload_error",
      "message": "Sorry, you are not allowed to upload this file type."
    }
  ]
}
```

**Failed response example (400):**
```json
{
  "success": false,
  "message": "No files were uploaded.",
  "data": [
    {
      "name": "tool.exe",
      "success": false,
      "data": null,
      "code": "upload_error",
      "message": "Sorry, you are not allowed to upload this file type."
    },
    {
      "name": "notes.exe",
      "success": false,
      "data": null,
      "code": "upload_error",
      "message": "Sorry, you are not allowed to upload this file type."
    }
  ]
}
```

### Create Archive

Create a zip archive from selected files and directories

`POST /wp-json/file-explorer/v1/archives`

| Request Body Params | Required | Value Example                                                          |
| ------------------- | -------- | ---------------------------------------------------------------------- |
| `paths`             | Yes      | `["/wp-content/documents/file1.jpg", "/wp-content/documents/folder1"]` |
| `destination`       | Yes      | `"/wp-content/documents/my-archive.zip"`                               |

- Each path is stored under its base name; when two share one, the later ones get `name (2).ext`, `name (3).ext`...
- Directories are archived with everything inside them, except **symbolic links** (never followed) and the archive itself.
- The whole request fails, and nothing is written, if any path doesn't exist (400, `data.missing`), is a symbolic link (422) or is outside the sandbox or protected (403).
- `destination` must end in `.zip` (400), its parent directory must exist (404; it's never created), and it must not exist yet (409).
- Limits (413): 10,000 entries and 512 MiB of files by default; change them with the `file_explorer_archive_limits` filter (`max_entries`, `max_total_bytes`).
- Files are streamed from disk, so large files don't need `memory_limit`. If writing fails (500), the partial archive is removed.

**cURL example:**

```bash
curl -X POST \
  "https://your-wordpress-site.com/wp-json/file-explorer/v1/archives" \
  -u "USERNAME:APPLICATION_PASSWORD" \
  -H "Content-Type: application/json" \
  -d '{
    "paths": [
      "/wp-content/documents/file1.jpg",
      "/wp-content/documents/file2.pdf",
      "/wp-content/documents/folder1",
      "/wp-content/documents/folder2"
    ],
    "destination": "/wp-content/documents/my-archive.zip"
  }'
```

**Success response example (200):**
```json
{
  "success": true,
  "message": "Files archived successfully.",
  "data": {
    "name": "my-archive.zip",
    "wppath": "/wp-content/documents/my-archive.zip",
    "permsn": "0644",
    "size": 245760,
    "lastmodunix": 1703097600,
    "type": "f",
    "files": null,
    "mime": "application/zip"
  }
}
```

**Error response example (409):**
```json
{
  "success": false,
  "message": "Archive already exists.",
  "data": null
}
```

### Extract Archive

Extract a zip archive to a specified destination directory

`POST /wp-json/file-explorer/v1/archives/extract`

| Request Body Params | Required | Value Example                           |
| ------------------- | -------- | --------------------------------------- |
| `path`              | Yes      | `"/wp-content/documents/my-arcive.zip"` |
| `destination`       | Yes      | `"/wp-content/uploads/extracted"`       |

**cURL example:**

```bash
curl -X POST \
  "https://your-wordpress-site.com/wp-json/file-explorer/v1/archives/extract" \
  -u "USERNAME:APPLICATION_PASSWORD" \
  -H "Content-Type: application/json" \
	-d '{
		"path": "/wp-content/documents/my-arcive.zip",
    "destination": "/wp-content/uploads/extracted"
  }'
```

**Success response example (200):**
```json
{
  "success": true,
  "message": "Archive extracted successfully.",
  "data": {
    "dir": "/wp-content/uploads/extracted/2024",
    "items": [
			{
				"name": "file1.jpg",
				"wppath": "/wp-content/uploads/extracted/file1.jpg",
				"permsn": "0644",
				"size": 245760,
				"lastmodunix": 1703097600,
				"type": "image/jpeg",
				"files": null,
			},
			{
				"name": "file2.pdf",
				"wppath": "/wp-content/uploads/extracted/file2.pdf",
				"permsn": "0644",
				"size": 245760,
				"lastmodunix": 1703097600,
				"type": "application/pdf",
				"files": null,
			},
			{
				"name": "folder1",
				"wppath": "/wp-content/uploads/extracted/folder1",
				"permsn": "0755",
				"size": 245760,
				"lastmodunix": 1703097600,
				"type": "d",
				"files": null,
			},
			{
				"name": "folder2",
				"wppath": "/wp-content/uploads/extracted/folder2",
				"permsn": "0755",
				"size": 245760,
				"lastmodunix": 1703097600,
				"type": "d",
				"files": null,
			}
    ]
  }
}
```

**Error response example (404):**
```json
{
  "success": false,
  "message": "ZIP file does not exist.",
  "data": null
}
```

### Change File Permissions

Change permissions of a file or directory.

`PATCH /wp-json/file-explorer/v1/files/chmod`

| Request Body Params | Required | Value Example                                |
| ------------------- | -------- | -------------------------------------------- |
| `path`              | Yes      | `"/wp-content/custom-dir"`                   |
| `mode`              | See below | `"0755"`                                    |
| `recursive`         | No       | Either: `"0"`, `"1"`, `"true"`, or `"false"` |
| `file_mode`         | No       | `"0644"`                                     |
| `dir_mode`          | No       | `"0755"`                                     |
| `force`             | No       | Either: `"0"`, `"1"`, `"true"`, or `"false"` |

- **Modes** are strings of three octal digits with an optional leading `0` (`"755"`, `"0644"`).
  Anything else, including setuid/setgid/sticky bits such as `"4755"`, is refused with
  `400 invalid_permission`, and the message echoes what you sent.
- **Not recursive** (or recursive on a file): the item gets `mode`. It's required, unless the
  item's type has `dir_mode` / `file_mode` instead (`400 mode_required`).
- **Recursive on a directory:** the directory and every directory inside it get `dir_mode`
  (default: `mode`, then WordPress's `FS_CHMOD_DIR`, usually `0755`); every file gets `file_mode`
  (default: `FS_CHMOD_FILE`, usually `0644`). Files never get `mode`, so a directory mode such as
  `0755` can't make every file executable. Symlinks are skipped, never followed. If a protected
  path (e.g. a `.htaccess`) is anywhere in the tree, nothing is changed (`403 protected_path`).
  If some items fail, the response is `500 chmod_failed` with their paths in `data.failed`;
  the other items keep their new modes.
- **Safety floor:** a mode that removes the owner's read permission from a file, or the
  owner's read or execute permission from a directory, can lock the site out, so it's refused
  with `400 unsafe_permission` unless `force` is `true`.
- The response is read back from the filesystem after the change (`permsn`, `type`, `size`,
  `lastmodunix`). On Windows, `chmod` only toggles the read-only flag, so `permsn` may differ
  from what you asked for.

**cURL example:**

```bash
# Update permissions for a file.
curl -X PATCH \
  "https://your-wordpress-site.com/wp-json/file-explorer/v1/files/chmod" \
  -u "USERNAME:APPLICATION_PASSWORD" \
  -H "Content-Type: application/json" \
  -d '{
		"path": "/public/images/image.jpg",
    "mode": "0644"
  }'

# Update permissions for a directory.
curl -X PATCH \
  "https://your-wordpress-site.com/wp-json/file-explorer/v1/files/chmod" \
  -u "USERNAME:APPLICATION_PASSWORD" \
  -H "Content-Type: application/json" \
  -d '{
		"path": "/wp-content/custom-dir",
    "mode": "0755"
  }'

# Update permissions for a directory and everything inside it:
# directories get dir_mode, files get file_mode.
curl -X PATCH \
  "https://your-wordpress-site.com/wp-json/file-explorer/v1/files/chmod" \
  -u "USERNAME:APPLICATION_PASSWORD" \
  -H "Content-Type: application/json" \
  -d '{
    "path": "/wp-content/custom-dir",
    "recursive": true,
    "dir_mode": "0755",
    "file_mode": "0644"
  }'
```

**Success response example (200):**
```json
{
  "success": true,
  "message": "Permissions updated successfully.",
  "data": {
    "name": "custom-dir",
    "wppath": "/wp-content/custom-dir",
    "permsn": "0755",
    "size": null,
    "lastmodunix": 1703097600,
    "type": "d",
    "files": null,
    "mime": null
  }
}
```

**Error response example (400):**
```json
{
  "success": false,
  "message": "Invalid permission value for mode: \"0123abcde755\". Use three octal digits with an optional leading 0 (e.g. \"755\" or \"0644\"). Setuid, setgid and sticky bits are not allowed.",
  "data": null
}
```
