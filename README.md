# 🗂️ File Explorer

**Manage your WordPress files from wp-admin or over a REST API: no FTP, no SSH.**

Browse, preview, edit, rename, copy, move, delete, chmod, upload and download files, and create or extract zip archives, in a full-screen [admin UI](#%EF%B8%8F-admin-ui) or through `/wp-json/file-explorer/v1/...`. Every path is sandboxed to the WordPress root.

> [!WARNING]
> This plugin gives the users allowed to use it (administrators by default, super admins on multisite) **write access to the whole install**, plugins and themes included. If one of those accounts is compromised, the attacker can change your site's files.
>
> Built-in [safety rails](#-safety-rails) refuse executable file types and protected paths such as `wp-config.php`. Still, keep the number of admins low, use strong passwords and 2FA, and only call the API over HTTPS. Setting `DISALLOW_FILE_MODS` makes the plugin read-only.

---

**Contents:** [Quick start](#-quick-start) · [Admin UI](#%EF%B8%8F-admin-ui) · [Endpoints](#-endpoints-at-a-glance) · [The basics](#-the-basics) · [Safety rails](#-safety-rails) · [Endpoint reference](#-endpoint-reference) · [Filters](#-filters) · [Development](#-development)

---

## 🚀 Quick start

### Requirements

- **PHP 8.4+** with the `zip` extension (for archives)
- **WordPress 6.8+**
- **Direct filesystem access.** The PHP process must be able to write the files itself, meaning `get_filesystem_method()` returns `direct` or `wp-config.php` has `define( 'FS_METHOD', 'direct' );`. FTP and SSH transports aren't supported. Without direct access, every endpoint returns `503` with `This plugin requires direct filesystem access (FS_METHOD=direct).`

### Install

1. Put the plugin in `wp-content/plugins/file-explorer/` by unzipping a release or cloning the repo.
2. If you cloned it, run `composer install --no-dev` in that directory, then `pnpm install` and `pnpm build` in its `ui/` directory. `vendor/` and `build/` aren't committed: the plugin won't load without the first, and has no admin UI without the second.
3. Activate **File Manager | File Explorer** under *Plugins*. On multisite, do it in the *network* admin: it can only be activated for the whole network, because all sites share the same files.
4. Open **File Explorer** in the admin menu. To call the API from outside, create an [Application Password](#authentication) for that user.

### Make your first call

```bash
curl "https://your-site.com/wp-json/file-explorer/v1/files?path=/wp-content" \
  -u "USERNAME:APPLICATION_PASSWORD"
```

Every example below uses the same `-u "USERNAME:APPLICATION_PASSWORD"` auth.

---

## 🖥️ Admin UI

**File Explorer** in the admin menu (in the *network* admin on multisite) opens a full-screen file manager. It's a client of the REST API below, so the same [permissions](#permissions) and [safety rails](#-safety-rails) apply to everything it does.

- **Views:** grid, list and details, with sorting, a filter for the current folder, a folder tree and light and dark themes. It works on phones too.
- **Files:** drag and drop to move or upload, multi-select, cut, copy and paste, zip and unzip, and permissions in the details pane.
- **Preview and edit:** images, audio, video and text. Text files open in a code editor, except files you can't save, such as PHP files.
- **Keyboard:** arrow keys, `Enter`, `F2`, `Delete`, and `Ctrl`/`Cmd` + `A`, `C`, `X`, `V` (and `S` in the editor).

Good to know:

- **Deleting is permanent.** There's no trash, so the UI always asks first.
- **Quick Access pins and Recent** are kept in your browser, per site and user.
- With [`DISALLOW_FILE_MODS`](#read-only-mode-with-disallow_file_mods), only browsing, previews and downloads are offered.

---

## 🧭 Endpoints at a glance

All routes live under `/wp-json/file-explorer/v1`.

| What                                      | Method   | Route                    |
| ----------------------------------------- | -------- | ------------------------ |
| [List files](#list-files)                 | `GET`    | `/files`                 |
| [Create directory](#create-directory)     | `POST`   | `/files/mkdir`           |
| [Read text file](#read-text-file)         | `GET`    | `/files/content`         |
| [Create text file](#create-text-file)     | `POST`   | `/files/content`         |
| [Save text file](#save-text-file)         | `PUT`    | `/files/content`         |
| [Download](#download)                     | `GET`    | `/files/download`        |
| [Rename](#rename)                         | `PATCH`  | `/files/rename`          |
| [Delete](#delete)                         | `DELETE` | `/files`                 |
| [Copy](#copy)                             | `POST`   | `/files/copy`            |
| [Move](#move)                             | `PATCH`  | `/files/move`            |
| [Upload one file](#upload-one-file)       | `POST`   | `/files/upload`          |
| [Upload many files](#upload-many-files)   | `POST`   | `/files/batch-upload`    |
| [Create archive](#create-archive)         | `POST`   | `/archives`              |
| [Extract archive](#extract-archive)       | `POST`   | `/archives/extract`      |
| [Change permissions](#change-permissions) | `PATCH`  | `/files/chmod`           |

---

## 📐 The basics

### Paths

Every path you send is **relative to the WordPress root** (`ABSPATH`), e.g. `/wp-content/uploads/a.txt`.

- The leading slash is optional, and `''` or `/` means the root.
- Paths in responses (`wppath`, `dir`) use the same form, always with a leading slash. Absolute server paths are never sent to clients.
- Backslashes count as separators, and `..` inside the root is resolved (`/wp-content/a/../b` → `/wp-content/b`).
- Paths are **validated, never rewritten**, so a name like `100% done.txt` is kept exactly as sent.

These are rejected:

| Rejected                                                                                    | Status |
| ------------------------------------------------------------------------------------------- | :----: |
| NUL bytes or other control characters                                                       | 400    |
| A segment that URL-decodes to `/`, `\`, `.`, `..` or a control character (e.g. `..%2F..`)   | 400    |
| A `..` that climbs above the WordPress root                                                 | 403    |
| A path through a symlink pointing outside the WordPress root                                | 403    |

> [!TIP]
> Does your host symlink `wp-content/uploads` to another disk? The symlink check will refuse it. The `file_explorer_allow_symlink_escape` filter (`bool`, default `false`) turns that check off. Only enable it if you trust every symlink under the WordPress root.

### Booleans

Boolean parameters (`recursive`, `overwrite`, `include_hidden`, `force`, `inline`) accept `true`, `false`, `1` or `0`. They all default to `false`.

### Authentication

The plugin has no token (Bearer/JWT) auth of its own. Every endpoint requires a logged-in WordPress user, authenticated in one of two ways:

- **Application Passwords** (scripts, external or mobile clients): create one under *Users → Profile → Application Passwords* and send it as HTTP Basic auth (`curl -u "USERNAME:APPLICATION_PASSWORD"`). Only use this over HTTPS.
- **Cookie + nonce** (same-origin, like the admin UI): send the logged-in cookies plus an `X-WP-Nonce` header from `wp_create_nonce( 'wp_rest' )`.

The plugin sends no CORS headers of its own. WordPress core's REST CORS behaviour applies.

### Permissions

The plugin can touch any file under the WordPress root, so only admins get in:

| Site type   | Required capability                    |
| ----------- | -------------------------------------- |
| Single site | `manage_options` (Administrator)       |
| Multisite   | `manage_network_options` (Super Admin) |

Sub-site admins on multisite are refused because every site in the network shares the same files: core, `wp-config.php`, and the other sites' plugins and themes.

<details>
<summary>How the check works</summary>

The check lives in one place (`Modules\Fs\Services\Capabilities`) and runs twice:

1. Every route's `permission_callback` uses it, so users without the capability get WordPress's standard `rest_forbidden` response (401 when logged out, 403 otherwise) before any handler runs.
2. `FileSystemService` runs it again as defence in depth.

Replacing an existing item (`overwrite=true` on copy, move or extract, or saving a text file) destroys the old one, so it needs the `delete` capability as well as `write`.

Operations are grouped as `list`, `read` (read text, download), `write` (create, save, rename, copy, move, upload, archive, extract), `delete` and `chmod`. The [`file_explorer_capability`](#-filters) filter receives that group.

</details>

#### Read-only mode with `DISALLOW_FILE_MODS`

When `DISALLOW_FILE_MODS` is `true` in `wp-config.php`, only listing, reading and downloading are allowed. Every write, delete or chmod request gets a 403. The constant is read through `wp_is_file_mod_allowed( 'file_explorer' )`, so core's `file_mod_allowed` filter applies too.

### Responses

Every endpoint answers with the same envelope (except a successful [download](#download), which is the file itself):

```json
{ "success": true, "message": "Human-readable outcome.", "data": null }
```

- `data` holds the result and is `null` on errors.
- `message` explains what happened and names the offending paths or archive entries where relevant.
- The **HTTP status** tells you what went wrong:

| Status | Meaning                                                                                    |
| :----: | ------------------------------------------------------------------------------------------ |
| 400    | Invalid input                                                                              |
| 403    | Refused: sandbox, protected path, blocked type, or `DISALLOW_FILE_MODS`                    |
| 404    | Not found                                                                                  |
| 409    | Conflict (e.g. the target exists, or a file changed since you read it)                     |
| 413    | A limit was exceeded                                                                       |
| 416    | Download range outside the file                                                            |
| 422    | Unusable input (e.g. symlinks in a directory to copy, a corrupt zip, a binary file as text, a broken `wp-config.php`) |
| 500    | Filesystem failure                                                                         |
| 503    | No direct filesystem access                                                                |
| 507    | Not enough disk space                                                                      |

Error **codes** (e.g. `target_exists`) only appear in the `WP_Error`s returned to PHP callers of `FileSystemService`. REST clients get the status and message. The one exception is batch uploads, where each failed file carries its `code` (see [Upload many files](#upload-many-files)).

<details>
<summary>Errors raised by WordPress itself use a different shape</summary>

Requests that fail WordPress's own checks before reaching the plugin get WordPress's standard error shape instead. That covers authentication (`rest_forbidden`) and parameter validation (`rest_invalid_param`, `rest_missing_callback_param`):

```json
{
  "code": "rest_invalid_param",
  "message": "Invalid parameter(s): mode",
  "data": {
    "status": 400,
    "params": { "mode": "mode does not match pattern ^0?[0-7]{3}$." },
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

</details>

### The item object

Files and directories are always described the same way. Endpoints that "return the item" return one of these in `data`.

| Field         | Type             | Description                                                              |
| ------------- | ---------------- | ------------------------------------------------------------------------ |
| `name`        | string           | File or directory name                                                   |
| `wppath`      | string \| null   | WP-relative path, e.g. `/wp-content/a.txt`                               |
| `permsn`      | string           | Octal permissions, e.g. `"0644"`                                         |
| `size`        | int \| null      | Bytes. `null` if unknown (and for directories, except in listings)       |
| `lastmodunix` | int \| null      | Last modified (Unix timestamp)                                           |
| `type`        | `"f"` \| `"d"`   | File or directory                                                        |
| `files`       | item[] \| null   | Children, if a listing descended into it; otherwise `null`               |
| `mime`        | string \| null   | Mime type when known (uploads, archives); otherwise `null`               |

```json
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
```

---

## 🛡️ Safety rails

Even an administrator can't use the plugin to run code on the server or break the site with a single request. Two lists (`Modules\Fs\Services\PathPolicy`) are applied after the path sandbox. **Listing is never affected.**

### Protected paths (403)

These can be listed and (unless they hold secrets) read, but never written, overwritten, deleted, renamed, moved or chmodded:

- `wp-config.php` in the WordPress root and one level above it
- `.htaccess`, `.user.ini`, `php.ini` and `web.config`, anywhere
- `wp-admin/`, `wp-includes/` and the root core files (`index.php`, `wp-*.php`)
- this plugin's own directory
- the WordPress root itself

Deleting, renaming or moving a directory that **contains** a protected path is refused too, and so is chmodding it recursively. For example, `/wp-content/plugins` holds this plugin.

A symlink to a protected directory doesn't help: new items inside it are refused too.

**Files that usually hold secrets** can't be **read, downloaded, copied, moved, renamed or archived**, nor created or saved, so they can't end up somewhere readable like `wp-content/uploads`. That covers `wp-config.php` and `.env` in any directory, including variants such as `wp-config-old.php`, `wp-config.bak` and `.env.local`, but not templates like `wp-config-sample.php` and `.env.example`. Copying or archiving a directory that contains one is refused as a whole, and so is copying or archiving the root. Outside the root's own `wp-config.php`, these files can still be deleted.

### Editing `wp-config.php`

`wp-config.php` can't be opened or edited by default: it holds the database password, and a mistake in it takes the whole site down. If you want to edit it here, add this line to the file yourself first (over FTP, SSH or your hosting panel):

```php
define( 'FILE_EXPLORER_EDIT_WP_CONFIG', true );
```

It's a constant instead of a setting, so someone who gets into an administrator account can't switch it on. **While it's on, whoever has such an account can read the database password and run code through this file.** Remove the line when you're done.

- Only the `wp-config.php` in the WordPress root can then be read, downloaded and saved, and only if it isn't a symlink. Copies of it stay blocked, and it still can't be deleted, renamed, moved, copied, archived or chmodded.
- The user also needs WordPress's `edit_plugins` capability (administrators, or super admins on multisite). `DISALLOW_FILE_EDIT` and `DISALLOW_FILE_MODS` still keep it locked.
- Saving is refused (422) if the file has a PHP syntax error, doesn't start with `<?php` or no longer loads `wp-settings.php`. Wrong values, such as a bad database password, aren't noticed.
- PHP's `tokenizer` extension is needed for that check. Without it, the file stays locked.

### Blocked file types (403)

Creating or saving text files, creating directories, upload, rename, copy (including every file inside a copied directory), move, archive (the zip's own name) and extract can't create files with these extensions:

> `php` `php3` `php4` `php5` `php6` `php7` `php8` `phtml` `phtm` `phar` `pht` `phps` `cgi` `fcgi` `pl` `py` `rb` `sh` `shtml` `shtm` `stm` `asp` `aspx` `asa` `asax` `ascx` `ashx` `asmx` `cdx` `cer` `cshtml` `vbhtml` `jsp` `jspx` `cfm` `cfc` `htaccess` `user.ini`

- **Every dot-segment counts**, not only the last one. `shell.php.jpg` is refused because some Apache setups run it as PHP. `php.txt` is fine, because the first segment is the name, not an extension.
- **Archives are all-or-nothing.** If any entry has a blocked type or would land on a protected path, the whole extraction is refused and nothing is written. The message names the offending entries.
- **Uploads are checked twice:** the name before `wp_handle_upload()` runs, and the final file afterwards (WordPress or a filter may rename it). A refused file is removed.
- **Windows tricks are caught.** Names are compared case-insensitively, a trailing dot or space is ignored, and so is any `:stream` suffix. `WP-CONFIG.PHP`, `wp-config.php.` and `x.php::$DATA` are all refused.

### Size of recursive operations (413)

A recursive copy, delete or chmod, or replacing a directory, handles at most **50,000 items** per request. Above that, nothing is changed and you get a 413: process the subdirectories separately, or raise `file_explorer_max_tree_items`. Archives have [their own limits](#limits).

---

## 📖 Endpoint reference

### List files

```http
GET /wp-json/file-explorer/v1/files
```

| Query param      | Required | Example                | Default |
| ---------------- | :------: | ---------------------- | ------- |
| `path`           |          | `/wp-content/images`   | `/`     |
| `include_hidden` |          | `true`                 | `false` |
| `recursive`      |          | `true`                 | `false` |
| `depth`          |          | `2`                    | `0`     |

- `include_hidden` includes `.`-prefixed entries such as `.htaccess`.
- `depth` is how many levels of nested directories to include (`0` = only the directory's own children). It's capped at `file_explorer_max_list_depth` (default `3`). `recursive=true` without `depth` means that cap, and `depth` wins when both are sent.
- A directory that wasn't descended into (too deep, a symlink, unreadable, or cut off by the entry cap) has `"files": null`. Symlinks are never followed.
- Each level is sorted directories first, then files, each by name (case-insensitive). `data` is an array of items in that order.
- At most `file_explorer_max_list_entries` entries (default `5000`, all levels combined) are returned, shallow entries first. When the cap is hit, the top-level `truncated` flag is `true`.

```bash
curl "https://your-site.com/wp-json/file-explorer/v1/files?path=/wp-content/images&include_hidden=true&depth=2" \
  -u "USERNAME:APPLICATION_PASSWORD"
```

<details>
<summary>Example response for <code>?path=/wp-content/images&amp;depth=1</code></summary>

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

On error, `truncated` is still present:

```json
{ "success": false, "message": "Provided path is not a directory.", "data": null, "truncated": false }
```

</details>

### Create directory

```http
POST /wp-json/file-explorer/v1/files/mkdir
```

| Body param | Required | Example                  |
| ---------- | :------: | ------------------------ |
| `path`     | ✅       | `/wp-content/new-folder` |

- The parent directory must exist (404, never created), and the path itself must not (409).
- **Returns** the new directory.

### Read text file

```http
GET /wp-json/file-explorer/v1/files/content?path=...
```

| Query param | Required | Example                 |
| ----------- | :------: | ----------------------- |
| `path`      | ✅       | `/wp-content/notes.txt` |

- Only UTF-8 text without NUL characters (422 otherwise), up to 2 MiB (413). Change the limit with `file_explorer_max_text_bytes`. [Download](#download) has neither restriction.
- [Files that usually hold secrets](#protected-paths-403) get a 403 (`wp-config.php` can be [unlocked](#editing-wp-configphp)).
- **Returns** `name`, `wppath`, `size`, `lastmodunix`, `content` and `editable`. `editable` tells whether you may [save](#save-text-file) the file: it's `false` for protected paths, blocked types such as PHP, read-only files or directories, and users who can't write.

```json
{
  "success": true,
  "message": "File read successfully.",
  "data": {
    "name": "notes.txt",
    "wppath": "/wp-content/notes.txt",
    "size": 5,
    "lastmodunix": 1703097600,
    "content": "Hello",
    "editable": true
  }
}
```

### Create text file

```http
POST /wp-json/file-explorer/v1/files/content
```

| Body param | Required | Example                 | Default |
| ---------- | :------: | ----------------------- | ------- |
| `path`     | ✅       | `/wp-content/notes.txt` |         |
| `content`  |          | `Hello`                 | `""`    |

- The parent directory must exist (404), and the file must not (409).
- `content` must be UTF-8 text without NUL characters (400), within the limit for [reading](#read-text-file) (413).
- **Returns** the new file's item.

### Save text file

```http
PUT /wp-json/file-explorer/v1/files/content
```

| Body param    | Required | Example                 |
| ------------- | :------: | ----------------------- |
| `path`        | ✅       | `/wp-content/notes.txt` |
| `content`     | ✅       | `Hello again`           |
| `lastmodunix` |          | `1703097600`            |

- Send the `lastmodunix` you got when [reading](#read-text-file) to protect changes made by others: if the file was modified since, nothing is saved and you get a 409. Without it, the file is always replaced.
- Replaces the whole contents of an existing file (404 if there is none). `content` has the same rules as when [creating](#create-text-file).
- The old contents are only replaced once the new ones were written completely, and the permissions are kept.
- Needs the `delete` capability as well as `write`. A file that isn't writable gets a 500.
- **Returns** the file's item.

### Download

```http
GET /wp-json/file-explorer/v1/files/download?path=...
```

| Query param | Required | Example                      | Default |
| ----------- | :------: | ---------------------------- | ------- |
| `path`      | ✅       | `/wp-content/uploads/a.mp4`  |         |
| `inline`    |          | `true`                       | `false` |

- **Returns** the file itself, streamed, so big files don't need a big `memory_limit`. Errors use the usual envelope.
- Files are sent as `application/octet-stream` attachments. With `inline=true`, images, audio and video get their real content type and can be shown in a page. Other types, such as HTML, are never shown inline, because they'd run with the visitor's wp-admin session.
- A single `Range` is supported (206, or 416 if it's outside the file), with `If-Range`.
- [Files that usually hold secrets](#protected-paths-403) get a 403 (`wp-config.php` can be [unlocked](#editing-wp-configphp)).

```bash
curl "https://your-site.com/wp-json/file-explorer/v1/files/download?path=/wp-content/uploads/a.mp4" \
  -u "USERNAME:APPLICATION_PASSWORD" -o a.mp4
```

### Rename

```http
PATCH /wp-json/file-explorer/v1/files/rename
```

| Body param | Required | Example                            |
| ---------- | :------: | ---------------------------------- |
| `path`     | ✅       | `/wp-content/images/old-image.jpg` |
| `new_name` | ✅       | `new-image.jpg`                    |

- `new_name` must be a single name. A name containing `/` or `\` gets a 400 (use [Move](#move) to change directories).
- The name goes through WordPress's `sanitize_file_name()`, so `"my  file.txt"` becomes `"my-file.txt"`. The response shows the final name. A name that sanitizes to nothing (e.g. `".."`) gets a 400.
- An existing target gets a 409.
- **Returns** the renamed item.

```bash
curl -X PATCH "https://your-site.com/wp-json/file-explorer/v1/files/rename" \
  -u "USERNAME:APPLICATION_PASSWORD" \
  -H "Content-Type: application/json" \
  -d '{ "path": "/wp-content/images/old-image.jpg", "new_name": "new-image.jpg" }'
```

### Delete

```http
DELETE /wp-json/file-explorer/v1/files?path=...
```

| Query param | Required | Example                                   | Default |
| ----------- | :------: | ----------------------------------------- | ------- |
| `path`      | ✅       | `/wp-content/documents/some-document.pdf` |         |
| `recursive` |          | `true`                                    | `false` |

- Files and empty directories are deleted as they are. A non-empty directory needs `recursive=true`, otherwise you get a 409.
- Recursive deletion never follows symlinks: the link is removed, not what it points to.
- If a protected path (e.g. a `.htaccess`) is anywhere inside, nothing is deleted (403). The WordPress root can never be deleted.
- **Returns** `data: null`.

```bash
# A file
curl -X DELETE "https://your-site.com/wp-json/file-explorer/v1/files?path=/wp-content/documents/some-document.pdf" \
  -u "USERNAME:APPLICATION_PASSWORD"

# A directory and everything in it
curl -X DELETE "https://your-site.com/wp-json/file-explorer/v1/files?path=/wp-content/documents&recursive=true" \
  -u "USERNAME:APPLICATION_PASSWORD"
```

### Copy

```http
POST /wp-json/file-explorer/v1/files/copy
```

| Body param    | Required | Example                             | Default |
| ------------- | :------: | ----------------------------------- | ------- |
| `path`        | ✅       | `/wp-content/images/image.jpg`      |         |
| `destination` | ✅       | `/wp-content/backups/new-image.jpg` |         |
| `overwrite`   |          | `true`                              | `false` |

- Directories are copied with everything in them. A directory that contains symlinks gets a 422 instead of being copied through the links.
- The destination can't be the source, be inside it, or contain it (400).
- An existing destination gets a 409 unless `overwrite` is `true`. With it, the destination is **replaced, not merged**, but only by an item of the same type. A file never replaces a directory, and a directory never replaces a file (409). The old item is removed only after the copy succeeds.
- A failed copy gets a 500, and any partial copy is cleaned up.
- **Returns** the new item.

```bash
curl -X POST "https://your-site.com/wp-json/file-explorer/v1/files/copy" \
  -u "USERNAME:APPLICATION_PASSWORD" \
  -H "Content-Type: application/json" \
  -d '{ "path": "/wp-content/source-folder", "destination": "/wp-content/copied-folder", "overwrite": true }'
```

### Move

```http
PATCH /wp-json/file-explorer/v1/files/move
```

| Body param    | Required | Example                         | Default |
| ------------- | :------: | ------------------------------- | ------- |
| `path`        | ✅       | `/wp-content/images/image.jpg`  |         |
| `destination` | ✅       | `/wp-content/backups/image.jpg` |         |
| `overwrite`   |          | `true`                          | `false` |

- `destination` is the full new path, **including the name**, so you can move and rename in one go.
- The destination can't be the source, be inside it, or contain it (400).
- `overwrite` works [like Copy's](#copy): it replaces an existing item of the same type (409 without it, and 409 for a file over a directory or the other way round). The old item is removed only after the move succeeds.
- A failed move gets a 500.
- **Returns** the moved item.

```bash
# Move wp-content/documents into wp-content/themes and rename it
curl -X PATCH "https://your-site.com/wp-json/file-explorer/v1/files/move" \
  -u "USERNAME:APPLICATION_PASSWORD" \
  -H "Content-Type: application/json" \
  -d '{ "path": "/wp-content/documents", "destination": "/wp-content/themes/new-documents" }'
```

### Upload one file

```http
POST /wp-json/file-explorer/v1/files/upload      (multipart/form-data)
```

| Form field    | Required | Example                   |
| ------------- | :------: | ------------------------- |
| `file`        | ✅       | the file                  |
| `destination` |          | `/wp-content/assets-dir`  |

- `destination` must be an **existing directory**: a missing one gets a 404 and a file gets a 400. It's never created. Without it, the file goes to WordPress's default upload directory (e.g. `/wp-content/uploads/2025/01`).
- WordPress's allowed file types apply, though users with `unfiltered_upload` bypass them. The plugin's [blocked types](#blocked-file-types-403) apply to everyone.
- If the name is taken, the upload gets a unique one (`file-1.jpg`).
- **Returns** the stored item, with its `mime`.

| Status     | When                                                                  |
| :--------: | --------------------------------------------------------------------- |
| 400        | A missing or malformed file, a partial upload, or a type WordPress refuses |
| 403        | A blocked type or a protected destination                             |
| 404 / 400  | A bad `destination` (missing / not a directory)                       |
| 413        | The file exceeds PHP's `upload_max_filesize`                          |
| 500        | The server couldn't store the file                                    |

```bash
curl -X POST "https://your-site.com/wp-json/file-explorer/v1/files/upload" \
  -u "USERNAME:APPLICATION_PASSWORD" \
  -F "file=@/path/to/your/file.jpg" \
  -F "destination=/wp-content/assets-dir"
```

### Upload many files

```http
POST /wp-json/file-explorer/v1/files/batch-upload      (multipart/form-data)
```

| Form field    | Required | Example                                  |
| ------------- | :------: | ---------------------------------------- |
| `files[]`     | ✅       | one field per file, all named `files[]`  |
| `destination` |          | `/wp-content/assets-dir`                 |

- Each file is handled [like a single upload](#upload-one-file), and one failure doesn't stop the others.
- A request can hold at most **50 files** (413 otherwise). Change the limit with `file_explorer_upload_max_files`.
- `data` has one entry per file, **in the order sent**. Each entry's `name` is the name the client sent, so you can match results to inputs. The stored file, whose name may differ (e.g. `file-1.jpg`), is in the entry's `data`. A failed file has `success: false` with an error `code` and `message`.

| Outcome                  | Status                                                    | `success` |
| ------------------------ | --------------------------------------------------------- | :-------: |
| Every file uploaded      | 200                                                       | `true`    |
| Some files uploaded      | 207                                                       | `true`    |
| No file uploaded         | The files' common status, else 400 (client errors) or 500 | `false`   |
| No / malformed `files[]` | 400 (`data: null`)                                        | `false`   |

```bash
curl -X POST "https://your-site.com/wp-json/file-explorer/v1/files/batch-upload" \
  -u "USERNAME:APPLICATION_PASSWORD" \
  -F "files[]=@/path/to/file1.jpg" \
  -F "files[]=@/path/to/file2.png" \
  -F "destination=/wp-content/assets-dir"
```

<details>
<summary>Example partial-success response (207)</summary>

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

When every file succeeds, the message is `"All files uploaded successfully."` (200). When none does, it's `"No files were uploaded."` with `success: false`.

</details>

### Create archive

```http
POST /wp-json/file-explorer/v1/archives
```

| Body param    | Required | Example                                                              |
| ------------- | :------: | -------------------------------------------------------------------- |
| `paths`       | ✅       | `["/wp-content/documents/file1.jpg", "/wp-content/documents/folder1"]` |
| `destination` | ✅       | `/wp-content/documents/my-archive.zip`                               |

- Each path is stored under its base name. Duplicate base names become `name (2).ext`, `name (3).ext` and so on.
- Directories go in with everything inside them, except **symlinks** (never followed) and the archive itself.
- **All or nothing.** The request fails and nothing is written if any path doesn't exist (400), is a symlink (422), or is outside the sandbox or protected (403).
- `destination` must end in `.zip` (400), its parent directory must exist (404, never created), and the archive itself must not exist yet (409).
- **Limits (413):** 10,000 entries and 512 MiB of files by default. Change them with `file_explorer_archive_limits`.
- Files are streamed from disk, so big files don't need a big `memory_limit`. If writing fails (500), the partial archive is removed.
- **Returns** the archive item (`mime: "application/zip"`).

```bash
curl -X POST "https://your-site.com/wp-json/file-explorer/v1/archives" \
  -u "USERNAME:APPLICATION_PASSWORD" \
  -H "Content-Type: application/json" \
  -d '{
    "paths": ["/wp-content/documents/file1.jpg", "/wp-content/documents/folder1"],
    "destination": "/wp-content/documents/my-archive.zip"
  }'
```

### Extract archive

```http
POST /wp-json/file-explorer/v1/archives/extract
```

| Body param    | Required | Example                                | Default |
| ------------- | :------: | -------------------------------------- | ------- |
| `path`        | ✅       | `/wp-content/documents/my-archive.zip` |         |
| `destination` | ✅       | `/wp-content/uploads/extracted`        |         |
| `overwrite`   |          | `true`                                 | `false` |

The whole archive is **checked before anything is written**:

- 🔒 Every entry name must be a safe relative path: no absolute paths, `..` segments, control characters or encoded traversal. Otherwise you get a 422 naming the unsafe entries.
- 🚫 No entry may have a blocked type or land on a protected path (403).
- 💣 **Limits (413):** at most 10,000 entries and 512 MiB uncompressed, plus a compression ratio of at most 100:1 for archives over 1 MiB uncompressed (zip-bomb protection). Change them with `file_explorer_extract_limits`.
- ⚔️ Without `overwrite`, an entry landing on an existing file is a conflict (409, naming the conflicting top-level items). A file and a directory never replace each other, even with `overwrite`.
- 🧾 An archive with unreadable or impossible entry data (e.g. a negative size) gets a 422.
- 💾 Not enough free disk space for the uncompressed size gets a 507.

Then:

- The destination directory, and any missing parents, is created.
- Writing through a symlink inside the destination that points elsewhere is refused (403).
- A missing zip gets a 404, and an unreadable or corrupt one gets a 422.
- If some entries can't be written, you get a 500 naming them. Entries written before the failure are kept. With `overwrite`, an existing file is only replaced once its new version was written completely, so a corrupt archive never destroys it.
- **Returns** `data.dir` (the destination) and `data.items` (the top-level extracted items).

```bash
curl -X POST "https://your-site.com/wp-json/file-explorer/v1/archives/extract" \
  -u "USERNAME:APPLICATION_PASSWORD" \
  -H "Content-Type: application/json" \
  -d '{ "path": "/wp-content/documents/my-archive.zip", "destination": "/wp-content/uploads/extracted" }'
```

<details>
<summary>Example response</summary>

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

</details>

### Change permissions

```http
PATCH /wp-json/file-explorer/v1/files/chmod
```

| Body param  | Required  | Example                   | Default                     |
| ----------- | :-------: | ------------------------- | --------------------------- |
| `path`      | ✅        | `/wp-content/custom-dir`  |                             |
| `mode`      | see below | `"0755"`                  |                             |
| `recursive` |           | `true`                    | `false`                     |
| `file_mode` |           | `"0644"`                  | `FS_CHMOD_FILE`             |
| `dir_mode`  |           | `"0755"`                  | `mode`, then `FS_CHMOD_DIR` |
| `force`     |           | `true`                    | `false`                     |

- **Modes** are three octal digits with an optional leading `0` (`"755"`, `"0644"`). Anything else, including setuid/setgid/sticky bits like `"4755"`, gets a 400 `rest_invalid_param` from WordPress's [parameter validation](#responses).
- **Single item** (not recursive, or recursive on a file): the item gets `mode`. `mode` is required unless you send `dir_mode` for a directory or `file_mode` for a file instead (400 otherwise).
- **Recursive on a directory:**
  - Directories get `dir_mode` (default: `mode`, then WordPress's `FS_CHMOD_DIR`, usually `0755`).
  - Files get `file_mode` (default: `FS_CHMOD_FILE`, usually `0644`). Files **never** get `mode`, so a directory mode like `0755` can't make every file executable.
  - Symlinks are skipped, never followed.
  - If a protected path (e.g. a `.htaccess`) is anywhere in the tree, nothing changes (403).
  - If some items fail, you get a 500 naming them. The other items keep their new modes.
- **Safety floor:** a mode that removes the owner's read permission from a file, or the owner's read or execute permission from a directory, could lock the site out. It gets a 400 unless `force` is `true`.
- **Returns** the item, with its permissions read back from disk. On Windows, `chmod` only toggles the read-only flag, so `permsn` may differ from what you asked for.

```bash
# Directories get 0755, files get 0644, all the way down
curl -X PATCH "https://your-site.com/wp-json/file-explorer/v1/files/chmod" \
  -u "USERNAME:APPLICATION_PASSWORD" \
  -H "Content-Type: application/json" \
  -d '{ "path": "/wp-content/custom-dir", "recursive": true, "dir_mode": "0755", "file_mode": "0644" }'
```

---

## 🎛️ Filters

### Access and safety

> [!CAUTION]
> These filters can weaken the plugin's protections. Read the descriptions before using them.

| Filter                                     | Value                                   | Default                                     | Purpose |
| ------------------------------------------ | --------------------------------------- | ------------------------------------------- | ------- |
| `file_explorer_capability`                 | `string $capability, string $operation` | `manage_options` / `manage_network_options` | Change the required capability per operation. Lowering it gives that role write access to the whole install, `wp-config.php` included. |
| `file_explorer_respect_disallow_file_mods` | `bool`                                  | `true`                                      | Return `false` to allow writes even when `DISALLOW_FILE_MODS` is set. This defeats the constant: anyone with the capability can write PHP to the server again. |
| `file_explorer_allow_symlink_escape`       | `bool`                                  | `false`                                     | Allow paths through symlinks that point outside the WordPress root (see [Paths](#paths)). |
| `file_explorer_protected_paths`            | `string[]`                              | [Protected paths](#protected-paths-403)     | Add entries: `/exact/path.php` (globs `*`, `?`, `[...]` within one segment), `/directory/` (it and everything inside), or `name` (that name anywhere). |
| `file_explorer_blocked_extensions`         | `string[]`                              | [Blocked types](#blocked-file-types-403)    | Add extensions, without the leading dot (e.g. `'svg'`). |
| `file_explorer_god_mode`                   | `bool`                                  | `false`                                     | Without it, the two filters above can only **add** entries, and removed defaults are put back. `true` lets them remove defaults. Always off while `DISALLOW_FILE_EDIT` is `true`. |

Returning `true` from `file_explorer_god_mode` lets anyone with the plugin's capability upload and run PHP, or overwrite `wp-config.php`.

### Limits

| Filter                           | Value   | Default                                                                                          |
| -------------------------------- | ------- | ------------------------------------------------------------------------------------------------ |
| `file_explorer_max_list_depth`   | `int`   | `3` (maximum listing depth; `0` disables nesting)                                                |
| `file_explorer_max_list_entries` | `int`   | `5000` (maximum entries per listing, all levels combined)                                        |
| `file_explorer_max_text_bytes`   | `int`   | 2 MiB (maximum size of a text file to read, create or save as text)                              |
| `file_explorer_upload_max_files` | `int`   | `50` (maximum files per batch upload)                                                            |
| `file_explorer_max_tree_items`   | `int`   | `50000` (maximum items per recursive copy, delete, chmod or overwrite)                           |
| `file_explorer_archive_limits`   | `array` | `max_entries` 10000, `max_total_bytes` 512 MiB                                                   |
| `file_explorer_extract_limits`   | `array` | `max_entries` 10000, `max_total_bytes` 512 MiB, `max_ratio` 100, `ratio_threshold_bytes` 1 MiB   |

---

## 🧑‍💻 Development

```bash
composer install     # PHP ≥ 8.4; versions pinned in composer.lock
composer test        # PHPUnit + Brain Monkey
composer analyse     # PHPStan level 6
composer build       # Installable zip in dist/
```

`vendor/` and `build/` (the built admin UI) aren't committed, so a plain copy of the repo isn't installable.

### Admin UI

The UI in `ui/` is a [SolidJS](https://www.solidjs.com/) 2 single-page app, built with Vite and Tailwind CSS. It needs [Node.js](https://nodejs.org/) 24+ and [pnpm](https://pnpm.io/). In `ui/`:

```bash
pnpm install
pnpm dev             # Rebuild into build/ on every change
pnpm build           # Production build into build/
pnpm check           # Type check and formatting
pnpm format          # Fix the formatting
```

- `Modules\Spa\AdminPage` prints the page and loads the files named in `build/manifest.json`. There's no dev server: with the repo as the plugin's directory, run `pnpm dev` and reload the page.
- `src/services/file-service.ts` holds all file operations, and `src/services/api.ts` the requests.
- Wrap every text in `__()` and add it to `Modules\Spa\UiStrings`, where WordPress translates it. A unit test compares the two.

### Build the plugin zip

`composer build` packages the latest commit as `dist/file-explorer-<version>.zip`, ready for **Plugins → Add New → Upload Plugin**. Use `composer build -- v1.2.3` to package a tag or another commit. Uncommitted changes are never included.

The build needs Node.js and pnpm as well, because it builds the admin UI from the same commit. The zip has the built UI but not `ui/`, and production dependencies only, with an optimized autoloader. Tests, dev config and other files marked `export-ignore` in `.gitattributes` are left out, and the build fails if a development file still gets in. Your own `vendor/` and `build/` aren't touched.

### Tests

The unit tests use PHPUnit and [Brain Monkey](https://giuseppe-mazzapica.gitbook.io/brain-monkey). They need **no WordPress install or database**:

- `tests/bootstrap.php` points `ABSPATH` at a per-run temp directory (`fe-tests-<pid>/wp/`) and deletes it when the run ends.
- `tests/stubs/` holds small copies of the WordPress functions and classes the plugin uses (`wp_normalize_path`, `WP_Error`, a native-PHP `WP_Filesystem_Direct`, …).
- Functions that depend on the current user or site (e.g. `current_user_can`) are mocked per test with `Brain\Monkey\Functions\when()`.
- Extend `Usefulteam\FileExplorer\Tests\Unit\TestCase`. It wires up Brain Monkey, empties `ABSPATH` around every test, and offers `makeTree()` for creating fixture files.

### Static analysis

[PHPStan](https://phpstan.org/) runs at level 6 with [`szepeviktor/phpstan-wordpress`](https://github.com/szepeviktor/phpstan-wordpress) (config in `phpstan.neon.dist`). The codebase passes with **no baseline**. Let's keep it that way. ✨
