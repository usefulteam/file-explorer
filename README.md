# File Explorer

A WordPress plugin that exposes a REST API (`/wp-json/file-explorer/v1/...`) for managing the files of a WordPress install without FTP: list, rename, copy, move, delete, chmod, upload, and create or extract zip archives. Every path is sandboxed to the WordPress root.

There is no admin UI yet; the plugin is API-only.

> **Security warning.** This plugin gives write access to the whole WordPress install, including plugins and themes, to the users allowed to use it (administrators by default; super admins on multisite). Anyone who takes over such an account can change your site's files. Built-in safeguards refuse executable file types and protected paths such as `wp-config.php` (see [Protected paths and blocked file types](#protected-paths-and-blocked-file-types)), but keep the number of administrators low, use strong passwords and two-factor authentication, and only call the API over HTTPS. Setting `DISALLOW_FILE_MODS` makes the plugin read-only.

## Requirements

- PHP 8.3 or later, with the `zip` extension (for archives).
- WordPress 6.8 or later.
- **Direct filesystem access:** WordPress's filesystem method must be `direct`, i.e. the PHP process can write the files itself (`get_filesystem_method()` returns `direct`, or `define( 'FS_METHOD', 'direct' );` is set in `wp-config.php`). FTP and SSH transports aren't supported. Without direct access, every endpoint returns `503` with the message `This plugin requires direct filesystem access (FS_METHOD=direct).`

## Installation

1. Get the plugin into `wp-content/plugins/file-explorer/`: clone the repository or unzip a release there.
2. When installing from a clone, run `composer install --no-dev` in the plugin directory. `vendor/` isn't committed, and the plugin won't load without it.
3. Activate **File Manager | File Explorer** under *Plugins*.
4. Create an Application Password for the user who'll call the API (see [Authentication](#authentication)).

## Paths

Every path sent to the API is **relative to the WordPress root** (`ABSPATH`), e.g. `/wp-content/uploads/a.txt`. The leading slash is optional, and `''` or `/` means the root. Every path in responses (`wppath`, `dir`) has the same WP-relative form, with a leading slash. Absolute server paths are never sent to clients.

Paths are validated, never rewritten (names such as `100% done.txt` are kept as sent):

| Rejected                                                                                         | Status |
| ------------------------------------------------------------------------------------------------ | ------ |
| NUL bytes or other control characters                                                            | 400    |
| A segment that URL-decodes to `/`, `\`, `.`, `..` or a control character (e.g. `..%2F..`)        | 400    |
| A `..` that climbs above the WordPress root                                                      | 403    |
| A path that goes through a symlink pointing outside the WordPress root                           | 403    |

Backslashes count as separators, and `..` inside the root is resolved (`/wp-content/a/../b` is `/wp-content/b`).

If your host makes e.g. `wp-content/uploads` a symlink to another disk, the symlink check refuses it. The `file_explorer_allow_symlink_escape` filter (`bool`, default `false`) turns that check off. Only enable it if you trust every symlink under the WordPress root.

## Authentication

The plugin has no token (Bearer/JWT) authentication of its own. Every endpoint requires an authenticated WordPress user, using one of:

- **Cookie + nonce** (same-origin, e.g. a UI inside `wp-admin`): send the logged-in cookies plus an `X-WP-Nonce` header created with `wp_create_nonce( 'wp_rest' )`.
- **Application Passwords** (scripts, external or mobile clients): create one under *Users → Profile → Application Passwords* and send it with HTTP Basic auth, e.g. `curl -u "USERNAME:APPLICATION_PASSWORD"`. Only use this over HTTPS.

The plugin sends no CORS headers itself. Cross-origin requests are handled by WordPress core's REST CORS behaviour.

## Permissions

The file explorer can read and write any file under the WordPress root, so it is restricted to administrators:

| Site type   | Required capability                       |
| ----------- | ----------------------------------------- |
| Single site | `manage_options` (Administrator)          |
| Multisite   | `manage_network_options` (Super Admin)    |

On multisite, sub-site administrators are refused because every site of the network shares the same files (core, `wp-config.php`, other sites' plugins and themes).

The check lives in one place (`Modules\Fs\Services\Capabilities`) and runs twice. First, every route's `permission_callback` uses it, so users without the capability get WordPress's standard `rest_forbidden` response (401 when logged out, 403 otherwise) before any handler runs. Second, `FileSystemService` runs it again as defence in depth.

Operations are grouped as `list`, `read`, `write` (rename, copy, move, upload, archive, extract), `delete` and `chmod`.

### `DISALLOW_FILE_MODS`

When `DISALLOW_FILE_MODS` is `true` in `wp-config.php`, only listing is allowed, and every write, delete or chmod request is refused with a 403. The constant is read through core's `wp_is_file_mod_allowed( 'file_explorer' )`, so core's `file_mod_allowed` filter applies too.

## Protected paths and blocked file types

Even an administrator can't use the file explorer to run code on the server or break the site with one request. Two lists are applied after the path sandbox (`Modules\Fs\Services\PathPolicy`). Listing is never affected.

### Protected paths (403)

These can be listed but never written, overwritten, deleted, renamed, moved or chmodded:

- `wp-config.php` in the WordPress root and one level above it;
- `.htaccess`, `.user.ini` and `php.ini` anywhere;
- `wp-admin/`, `wp-includes/` and the root core files (`index.php`, `wp-*.php`);
- this plugin's own directory;
- the WordPress root itself.

Deleting, renaming or moving a directory that **contains** a protected path (e.g. `/wp-content/plugins`, which holds this plugin) is refused too, and so is chmodding it recursively.

`wp-config.php` (or a directory containing it, i.e. the root) also can't be **copied** or **archived**, so its secrets can't end up somewhere readable such as `wp-content/uploads`.

### Blocked file types (403)

Upload, rename, copy (including every file inside a copied directory), move, archive (the zip's own name) and extract can't create files with these extensions:

`php`, `php3`, `php4`, `php5`, `php7`, `php8`, `phtml`, `phar`, `pht`, `phps`, `cgi`, `pl`, `py`, `asp`, `aspx`, `jsp`, `sh`, `htaccess`, `user.ini`

Every dot-segment counts, not only the last one. `shell.php.jpg` is refused because some Apache setups run it as PHP. `php.txt` is fine, because the first segment is the name, not an extension.

**Archives:** if any entry of a zip has a blocked type or would land on a protected path, the **whole extraction is refused** and nothing is written. The message names the offending entries.

**Uploads:** the name is checked before `wp_handle_upload()` runs, and the final file is checked again afterwards (WordPress or a filter may rename it). A refused file is removed.

Names are compared case-insensitively, and a trailing dot or space and any `:stream` suffix are ignored, so Windows aliases such as `WP-CONFIG.PHP`, `wp-config.php.` or `x.php::$DATA` are caught too.

## Responses and errors

Every endpoint answers with the same envelope:

```json
{
  "success": true,
  "message": "Human-readable outcome.",
  "data": null
}
```

- `data` holds the endpoint's result (see each endpoint) and is `null` on errors.
- The HTTP status tells you what went wrong: `400` invalid input, `403` refused (sandbox, protected path, blocked type, `DISALLOW_FILE_MODS`), `404` not found, `409` conflict (target exists), `413` limits exceeded, `422` unusable input (e.g. symlinks in a directory to copy, a corrupt zip), `500` filesystem failure, `503` no direct filesystem access, `507` not enough disk space.
- `message` explains the error and names the offending paths or archive entries where relevant. Error **codes** (e.g. `target_exists`) are only in the `WP_Error`s returned to PHP callers of `FileSystemService`; REST clients get the status and message. Batch upload results are the exception: each failed file carries its `code` (see [Upload Multiple Files](#upload-multiple-files)).
- Requests that fail WordPress's own checks before reaching the plugin, i.e. authentication (`rest_forbidden`) and parameter validation (`rest_invalid_param`, `rest_missing_callback_param`), use WordPress's standard error shape instead:

```json
{
  "code": "rest_invalid_param",
  "message": "Invalid parameter(s): mode",
  "data": {
    "status": 400,
    "params": {
      "mode": "mode does not match pattern ^0?[0-7]{3}$."
    },
    "details": {
      "mode": {
        "code": "rest_invalid_pattern",
        "message": "mode does not match pattern ^0?[0-7]{3}$.",
        "data": null
      }
    }
  }
}
```

Items (files and directories) are always described the same way:

| Field         | Type                | Description                                                                                         |
| ------------- | ------------------- | --------------------------------------------------------------------------------------------------- |
| `name`        | string              | File or directory name.                                                                             |
| `wppath`      | string \| null      | WP-relative path with a leading slash, e.g. `/wp-content/a.txt`.                                    |
| `permsn`      | string              | Octal permissions, e.g. `"0644"`.                                                                   |
| `size`        | int \| null         | Size in bytes. `null` if unknown (and for directories, except in listings).                         |
| `lastmodunix` | int \| null         | Last modification time (Unix timestamp).                                                            |
| `type`        | `"f"` \| `"d"`      | File or directory.                                                                                  |
| `files`       | item[] \| null      | Children of a directory the listing descended into; `null` otherwise.                               |
| `mime`        | string \| null      | Mime type when known (uploads, archives); `null` otherwise.                                         |

## Endpoints

Every example uses Application Password auth (`-u "USERNAME:APPLICATION_PASSWORD"`).

### List Files

List files and directories in a specified path.

`GET /wp-json/file-explorer/v1/files`

| URL Query Params | Required | Value Example                                | Default |
| ---------------- | -------- | -------------------------------------------- | ------- |
| `path`           | No       | `"/wp-content/images"`                       | `/`     |
| `include_hidden` | No       | Either: `"0"`, `"1"`, `"true"`, or `"false"` | `false` |
| `recursive`      | No       | Either: `"0"`, `"1"`, `"true"`, or `"false"` | `false` |
| `depth`          | No       | `2`                                          | `0`     |

- `include_hidden`: whether to include hidden (`.`-prefixed) entries such as `.htaccess`.
- `depth`: how many levels of nested directories to include (`0` = only the directory's own children). It's clamped to the maximum depth (`file_explorer_max_list_depth`, default `3`). `recursive=true` without `depth` means that maximum, and `depth` wins when both are sent.
- A directory that wasn't descended into (too deep, a symlink, unreadable, or cut by the entry cap) has `"files": null`. Symlinks are never followed.
- Each level is sorted: directories first, then files, each by name (case-insensitive).
- At most `file_explorer_max_list_entries` entries (default `5000`, all levels together) are returned. Shallow entries win. When the cap is hit, the top-level `truncated` flag is `true`.
- `data` is an array, in that order.

**cURL example:**

```bash
# List files in the root directory:
curl -X GET "https://your-wordpress-site.com/wp-json/file-explorer/v1/files" \
  -u "USERNAME:APPLICATION_PASSWORD"

# List files in a specific directory:
curl -X GET "https://your-wordpress-site.com/wp-json/file-explorer/v1/files?path=/wp-content/images" \
  -u "USERNAME:APPLICATION_PASSWORD"

# Include hidden files and two levels of subdirectories:
curl -X GET "https://your-wordpress-site.com/wp-json/file-explorer/v1/files?path=/wp-content/images&include_hidden=true&depth=2" \
  -u "USERNAME:APPLICATION_PASSWORD"
```

**Success response example (200)** for `?path=/wp-content/images&depth=1`:
```json
{
  "success": true,
  "message": "Directory content retrieved successfully.",
  "data": [
    {
      "name": "some-dir",
      "wppath": "/wp-content/images/some-dir",
      "permsn": "0755",
      "size": 4096,
      "lastmodunix": 1703097600,
      "type": "d",
      "files": [
        {
          "name": "nested.png",
          "wppath": "/wp-content/images/some-dir/nested.png",
          "permsn": "0644",
          "size": 1024,
          "lastmodunix": 1703097600,
          "type": "f",
          "files": null,
          "mime": null
        }
      ],
      "mime": null
    },
    {
      "name": "image.jpg",
      "wppath": "/wp-content/images/image.jpg",
      "permsn": "0644",
      "size": 245760,
      "lastmodunix": 1703097600,
      "type": "f",
      "files": null,
      "mime": null
    }
  ],
  "truncated": false
}
```

**Error response example (400):**
```json
{
  "success": false,
  "message": "Provided path is not a directory.",
  "data": null,
  "truncated": false
}
```

### Rename File or Directory

Rename a file or directory to a new name.

`PATCH /wp-json/file-explorer/v1/files/rename`

| Request Body Params | Required | Value Example                        |
| ------------------- | -------- | ------------------------------------ |
| `path`              | Yes      | `"/wp-content/images/old-image.jpg"` |
| `new_name`          | Yes      | `"new-image.jpg"`                    |

`new_name` must be a single name. One containing `/` or `\` is refused with a 400 (use [Move](#move-file-or-directory) to change directories). It then goes through WordPress's `sanitize_file_name()`, so e.g. `"my  file.txt"` becomes `"my-file.txt"`, and the response's `name` and `wppath` show the final name. A name that sanitizes to nothing (e.g. `".."`) is refused with a 400. An existing target gives a 409.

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

Delete a file or directory from the server.

`DELETE /wp-json/file-explorer/v1/files?path=path-to-item-to-delete`

| URL Query Params | Required | Value Example                             | Default |
| ---------------- | -------- | ----------------------------------------- | ------- |
| `path`           | Yes      | `/wp-content/documents/some-document.pdf` |         |
| `recursive`      | No       | Either: `0`, `1`, `true`, or `false`      | `false` |

- Files and empty directories are deleted as is. A non-empty directory is only deleted with `recursive=true`. Without it, the response is a 409.
- Recursive deletion never follows symlinks: a symlink is removed, not what it points to.
- If a protected path (e.g. a `.htaccess`) is anywhere in the directory, nothing is deleted (403). The WordPress root itself can never be deleted (403).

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
  "data": null
}
```

**Error response example (404):**
```json
{
  "success": false,
  "message": "File or directory not found.",
  "data": null
}
```

### Copy File or Directory

Copy a file or directory.

`POST /wp-json/file-explorer/v1/files/copy`

| Request Body Params | Required | Value Example                         | Default |
| ------------------- | -------- | ------------------------------------- | ------- |
| `path`              | Yes      | `"/wp-content/images/image.jpg"`      |         |
| `destination`       | Yes      | `"/wp-content/backups/new-image.jpg"` |         |
| `overwrite`         | No       | Either: `0`, `1`, `true`, or `false`  | `false` |

- Directories are copied with everything inside them. A directory that contains symlinks is refused with a 422 instead of being copied through the links.
- The destination can't be the source, be inside it, or contain it (400).
- An existing destination gives a 409, unless `overwrite` is `true`. Then it's replaced (not merged), but only by an item of the same type: a file never replaces a directory, and a directory never replaces a file (409). The old item is only removed once the copy succeeded.
- A failed copy gives a 500, and any partial copy is removed.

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

# Copy a directory, replacing an existing copy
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

The `destination` param must contain the new path, including the name.

`PATCH /wp-json/file-explorer/v1/files/move`

| Request Body Params | Required | Value Example                        | Default |
| ------------------- | -------- | ------------------------------------ | ------- |
| `path`              | Yes      | `"/wp-content/images/image.jpg"`     |         |
| `destination`       | Yes      | `"/wp-content/backups/image.jpg"`    |         |
| `overwrite`         | No       | Either: `0`, `1`, `true`, or `false` | `false` |

- The destination can't be the source, be inside it, or contain it (400).
- `overwrite` works as for [Copy](#copy-file-or-directory): it replaces an existing item of the same type (409 without it, and 409 for a file over a directory or the other way round). The old item is only removed once the move succeeded.
- A failed move gives a 500.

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

# Move "documents" from "wp-content" to "wp-content/themes", replacing an existing one.
curl -X PATCH \
  "https://your-wordpress-site.com/wp-json/file-explorer/v1/files/move" \
  -u "USERNAME:APPLICATION_PASSWORD" \
  -H "Content-Type: application/json" \
  -d '{
    "path": "/wp-content/documents",
    "destination": "/wp-content/themes/documents",
    "overwrite": true
  }'

# Move "documents" from "wp-content" to "wp-content/themes" and rename it to "new-documents".
curl -X PATCH \
  "https://your-wordpress-site.com/wp-json/file-explorer/v1/files/move" \
  -u "USERNAME:APPLICATION_PASSWORD" \
  -H "Content-Type: application/json" \
  -d '{
    "path": "/wp-content/documents",
    "destination": "/wp-content/themes/new-documents"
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

Upload a single file to the server.

`POST /wp-json/file-explorer/v1/files/upload`

Send it as `multipart/form-data`.

| Request Body Params | Required | Value Example              |
| ------------------- | -------- | -------------------------- |
| `file`              | Yes      | The file (one file field)  |
| `destination`       | No       | `"/wp-content/assets-dir"` |

`destination` must be an **existing directory**: 404 if it's missing, 400 if it's a file (it's never created). Without it, the file goes to WordPress's default upload directory (e.g. `/wp-content/uploads/2025/01`). WordPress's allowed file types apply, though users with the `unfiltered_upload` capability bypass them. The plugin's blocked types apply to everyone (see [Protected paths and blocked file types](#protected-paths-and-blocked-file-types)). If a file with the same name exists, the upload gets a unique name (`file-1.jpg`).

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

Error statuses:

- 400: a missing or malformed file, a partial upload, or a file type WordPress refuses.
- 403: a blocked type or a protected destination.
- 404 or 400: a bad `destination` (missing, or not a directory).
- 413: the file exceeds PHP's `upload_max_filesize`.
- 500: the server can't store the file.

### Upload Multiple Files

Upload multiple files to the server in a single request.

`POST /wp-json/file-explorer/v1/files/batch-upload`

Send it as `multipart/form-data`.

| Request Body Params | Required | Value Example                                |
| ------------------- | -------- | -------------------------------------------- |
| `files[]`           | Yes      | One field per file (all named `files[]`)     |
| `destination`       | No       | `"/wp-content/assets-dir"`                   |

Each file is handled like a single upload (same `destination` and type rules), and one file failing doesn't stop the others. A request can hold at most 50 files (413 otherwise). The `file_explorer_upload_max_files` filter changes the limit.

`data` has one entry per file, **in the order sent**. Each entry's `name` is always the name the client sent, so results can be matched to inputs. The stored file, whose name may differ (e.g. `file-1.jpg`), is in the entry's `data`. A failed file has `success: false`, with its error `code` and `message`.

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

Create a zip archive from selected files and directories.

`POST /wp-json/file-explorer/v1/archives`

| Request Body Params | Required | Value Example                                                          |
| ------------------- | -------- | ---------------------------------------------------------------------- |
| `paths`             | Yes      | `["/wp-content/documents/file1.jpg", "/wp-content/documents/folder1"]` |
| `destination`       | Yes      | `"/wp-content/documents/my-archive.zip"`                               |

- Each path is stored under its base name. When two paths share a base name, the later ones get `name (2).ext`, `name (3).ext` and so on.
- Directories are archived with everything inside them, except **symbolic links** (never followed) and the archive itself.
- The whole request fails, and nothing is written, if any path doesn't exist (400), is a symbolic link (422), or is outside the sandbox or protected (403).
- `destination` must end in `.zip` (400). Its parent directory must exist (404; it's never created), and the archive itself must not exist yet (409).
- Limits (413): 10,000 entries and 512 MiB of files by default. The `file_explorer_archive_limits` filter changes them (`max_entries`, `max_total_bytes`).
- Files are streamed from disk, so large files don't need a large `memory_limit`. If writing fails (500), the partial archive is removed.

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

Extract a zip archive to a destination directory.

`POST /wp-json/file-explorer/v1/archives/extract`

| Request Body Params | Required | Value Example                            | Default |
| ------------------- | -------- | ---------------------------------------- | ------- |
| `path`              | Yes      | `"/wp-content/documents/my-archive.zip"` |         |
| `destination`       | Yes      | `"/wp-content/uploads/extracted"`        |         |
| `overwrite`         | No       | Either: `0`, `1`, `true`, or `false`     | `false` |

The whole archive is checked before anything is written:

- Every entry name must be a safe relative path: no absolute paths, `..` segments, control characters or encoded traversal. Otherwise the response is a 422 naming the unsafe entries.
- No entry may have a blocked file type or land on a protected path (403, nothing is written).
- Limits (413): at most 10,000 entries and 512 MiB uncompressed, and a compression ratio of at most 100:1 for archives over 1 MiB uncompressed (zip-bomb protection). The `file_explorer_extract_limits` filter changes them (`max_entries`, `max_total_bytes`, `max_ratio`, `ratio_threshold_bytes`).
- Without `overwrite`, an entry that would land on an existing file is a conflict (409; the message names the conflicting top-level items). A file and a directory never replace each other, even with `overwrite`.
- Not enough free disk space for the uncompressed size gives a 507.

The destination directory (and any missing parents) is created. Writing through a symlink inside the destination that points elsewhere is refused (403). An unreadable or corrupt zip gives a 422, and a missing zip a 404. If some entries can't be written, the response is a 500 naming them; entries written before the failure are kept.

`data.dir` is the WP-relative destination. `data.items` lists the top-level extracted items.

**cURL example:**

```bash
curl -X POST \
  "https://your-wordpress-site.com/wp-json/file-explorer/v1/archives/extract" \
  -u "USERNAME:APPLICATION_PASSWORD" \
  -H "Content-Type: application/json" \
  -d '{
    "path": "/wp-content/documents/my-archive.zip",
    "destination": "/wp-content/uploads/extracted"
  }'
```

**Success response example (200):**
```json
{
  "success": true,
  "message": "Archive extracted successfully.",
  "data": {
    "dir": "/wp-content/uploads/extracted",
    "items": [
      {
        "name": "file1.jpg",
        "wppath": "/wp-content/uploads/extracted/file1.jpg",
        "permsn": "0644",
        "size": 245760,
        "lastmodunix": 1703097600,
        "type": "f",
        "files": null,
        "mime": null
      },
      {
        "name": "folder1",
        "wppath": "/wp-content/uploads/extracted/folder1",
        "permsn": "0755",
        "size": 4096,
        "lastmodunix": 1703097600,
        "type": "d",
        "files": null,
        "mime": null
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

| Request Body Params | Required  | Value Example                                | Default                      |
| ------------------- | --------- | -------------------------------------------- | ---------------------------- |
| `path`              | Yes       | `"/wp-content/custom-dir"`                   |                              |
| `mode`              | See below | `"0755"`                                     |                              |
| `recursive`         | No        | Either: `"0"`, `"1"`, `"true"`, or `"false"` | `false`                      |
| `file_mode`         | No        | `"0644"`                                     | `FS_CHMOD_FILE`              |
| `dir_mode`          | No        | `"0755"`                                     | `mode`, then `FS_CHMOD_DIR`  |
| `force`             | No        | Either: `"0"`, `"1"`, `"true"`, or `"false"` | `false`                      |

- **Modes** are strings of three octal digits with an optional leading `0` (`"755"`, `"0644"`). Anything else, including setuid/setgid/sticky bits such as `"4755"`, is refused by WordPress's parameter validation with a 400 `rest_invalid_param` (see [Responses and errors](#responses-and-errors)).
- **Not recursive** (or recursive on a file): the item gets `mode`. It's required, unless `dir_mode` (for a directory) or `file_mode` (for a file) is sent instead (400 otherwise).
- **Recursive on a directory:** the directory and every directory inside it get `dir_mode` (default: `mode`, then WordPress's `FS_CHMOD_DIR`, usually `0755`). Every file gets `file_mode` (default: `FS_CHMOD_FILE`, usually `0644`). Files never get `mode`, so a directory mode such as `0755` can't make every file executable. Symlinks are skipped, never followed. If a protected path (e.g. a `.htaccess`) is anywhere in the tree, nothing is changed (403). If some items fail, the response is a 500 naming them, and the other items keep their new modes.
- **Safety floor:** a mode that removes the owner's read permission from a file, or the owner's read or execute permission from a directory, can lock the site out. It's refused with a 400 unless `force` is `true`.
- The response is read back from the filesystem after the change. On Windows, `chmod` only toggles the read-only flag, so `permsn` may differ from what you asked for.

**cURL example:**

```bash
# Update permissions for a file.
curl -X PATCH \
  "https://your-wordpress-site.com/wp-json/file-explorer/v1/files/chmod" \
  -u "USERNAME:APPLICATION_PASSWORD" \
  -H "Content-Type: application/json" \
  -d '{
    "path": "/wp-content/images/image.jpg",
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
  "message": "0044 would remove the owner's read permission from files, which can lock the site out. Send force=true to apply it anyway.",
  "data": null
}
```

## Filters

| Filter                                     | Value                                    | Default                                                                                 | Purpose                                                                                                                                                                       |
| ------------------------------------------ | ---------------------------------------- | --------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `file_explorer_capability`                 | `string $capability, string $operation`  | `manage_options` / `manage_network_options`                                             | Change the required capability per operation. Lowering it hands that role write access to the whole install, including `wp-config.php`.                                       |
| `file_explorer_respect_disallow_file_mods` | `bool`                                   | `true`                                                                                  | Return `false` to allow writes even when `DISALLOW_FILE_MODS` is set. This defeats the constant: anyone with the capability can write PHP code to the server again.           |
| `file_explorer_allow_symlink_escape`       | `bool`                                   | `false`                                                                                 | Allow paths through symlinks that point outside the WordPress root (see [Paths](#paths)).                                                                                     |
| `file_explorer_protected_paths`            | `string[]`                               | See [Protected paths](#protected-paths-403)                                             | Add protected entries: `/exact/path.php` (globs `*`, `?`, `[...]` within one segment), `/directory/` (it and everything inside), or `name` (that name anywhere).               |
| `file_explorer_blocked_extensions`         | `string[]`                               | See [Blocked file types](#blocked-file-types-403)                                       | Add blocked extensions, without the leading dot (e.g. `'svg'`).                                                                                                               |
| `file_explorer_god_mode`                   | `bool`                                   | `false`                                                                                 | Without it, the two filters above can only **add** entries; removed defaults are put back. `true` lets them remove defaults. Always off while `DISALLOW_FILE_EDIT` is `true`. |
| `file_explorer_max_list_depth`             | `int`                                    | `3`                                                                                     | Maximum nesting depth of a listing (`0` disables nesting).                                                                                                                    |
| `file_explorer_max_list_entries`           | `int`                                    | `5000`                                                                                  | Maximum entries (all levels) returned by one listing.                                                                                                                         |
| `file_explorer_upload_max_files`           | `int`                                    | `50`                                                                                    | Maximum files per batch upload.                                                                                                                                               |
| `file_explorer_archive_limits`             | `array`                                  | `max_entries` 10000, `max_total_bytes` 512 MiB                                          | Limits checked before creating an archive.                                                                                                                                    |
| `file_explorer_extract_limits`             | `array`                                  | `max_entries` 10000, `max_total_bytes` 512 MiB, `max_ratio` 100, `ratio_threshold_bytes` 1 MiB | Limits checked before extracting an archive.                                                                                                                           |

Returning `true` from `file_explorer_god_mode` allows uploading and running PHP, or overwriting `wp-config.php`, for anyone with the plugin's capability.

## Development

`vendor/` is not committed. After cloning, run `composer install` (PHP ≥ 8.3); the exact dependency versions are pinned in `composer.lock`. Release builds must use `composer install --no-dev` so the dev tooling isn't shipped, and `git archive` leaves out tests and dev config (see `.gitattributes`).

### Running tests

```bash
composer test
```

The unit tests use PHPUnit and [Brain Monkey](https://giuseppe-mazzapica.gitbook.io/brain-monkey) and need no WordPress install or database:

- `tests/bootstrap.php` points `ABSPATH` at a per-run directory under the system temp dir (`fe-tests-<pid>/wp/`) and deletes it when the run ends.
- `tests/stubs/` holds small copies of the WordPress functions and classes the plugin uses (`wp_normalize_path`, `WP_Error`, a native-PHP `WP_Filesystem_Direct`, …).
- Functions that depend on the current user or site (e.g. `current_user_can`) are mocked per test with `Brain\Monkey\Functions\when()`.
- Extend `Usefulteam\FileExplorer\Tests\Unit\TestCase`, which wires up Brain Monkey, empties `ABSPATH` around every test and offers `makeTree()` for creating fixture files.

### Static analysis

```bash
composer analyse
```

This runs [PHPStan](https://phpstan.org/) at level 6 with [`szepeviktor/phpstan-wordpress`](https://github.com/szepeviktor/phpstan-wordpress) (configuration in `phpstan.neon.dist`). The codebase passes with no baseline; keep it that way.
