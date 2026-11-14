# Task 06: Capability checks, multisite and `DISALLOW_FILE_*`

- **Priority:** P1 security
- **Depends on:** 03 (route helpers exist)
- **Files:** `api/ApiRoutes.php`, `modules/Fs/Services/FileSystemService.php` (`__construct`, `capabilityAllowed`, and every `capabilityAllowed(...)` call)

## Context

There are two layers of authorisation, and they disagree:

- **Route layer** (`ApiRoutes`): every route uses `'permission_callback' => fn() => current_user_can( 'upload_files' )`. Authors and Editors have `upload_files`.
- **Service layer** (`FileSystemService::capabilityAllowed()`): ignores its `$feature` argument (`$feature = 'all';` on the first line) and always checks `manage_options`.

The result is effectively admin-only, but:
1. **Non-admins get a confusing response.** The route accepts the request, so they get a 403 from inside the controller with `success:false`, instead of WordPress's standard `rest_forbidden` (401/403) from the permission callback.
2. **Multisite.** On a network, `manage_options` belongs to each **sub-site admin**, but ABSPATH is shared by the entire network. Any sub-site admin could read `wp-config.php` and modify other sites' files and core. On multisite the required capability should be `manage_network_options` (super admin).
3. **Hardening constants are ignored.** Site owners set `DISALLOW_FILE_MODS` (no plugin or theme installs) and `DISALLOW_FILE_EDIT` (no code editor) specifically to stop admins from changing code. This plugin bypasses both.
4. **Dead flexibility.** The `$allowedCapabilities` map and per-feature names (`list_dir`, `rename_file`, `delete_file`, ...) suggest a per-operation design that's never used.

## Required changes

1. Create **one** source of truth, e.g. a small `Capabilities` class or a private method in `FileSystemService`:
   - `requiredCapability(): string` returns `is_multisite() ? 'manage_network_options' : 'manage_options'`, passed through `apply_filters( 'file_explorer_capability', $cap, $operation )`.
   - `can( string $operation ): bool`.
   - Define operations as constants or an enum: `list`, `read`, `write` (rename, copy, move, upload, archive, extract), `delete`, `chmod`.
2. Make the route `permission_callback`s use the **same** check, so unauthorised users get WordPress's standard `rest_forbidden` response before the controller runs.
3. Keep a service-level check as defence in depth, since the service may be called from non-REST code later, using the same function.
4. If `DISALLOW_FILE_MODS` is `true`, every **write**, delete and chmod operation is refused with a 403 `file_mods_disallowed`. Listing stays allowed. Document this in the README. Make it filterable (`file_explorer_respect_disallow_file_mods`, default `true`) and explain the security trade-off in the docblock.
5. Remove the dead `$allowedCapabilities` map, or replace it with the new mechanism. No line should immediately overwrite a parameter.

## Out of scope

- Path deny-lists (task 07).

## Acceptance criteria (with unit tests, using Brain Monkey to stub `current_user_can`, `is_multisite`, `apply_filters`)

- [ ] On a single site, a user with only `upload_files` is refused by `permission_callback` (the controller isn't reached).
- [ ] On multisite, a user with `manage_options` but not `manage_network_options` is refused.
- [ ] With `DISALLOW_FILE_MODS` true: list works, while rename, copy, move, delete, upload, archive, extract and chmod all return 403.
- [ ] Only one place in the code names the capability string.
- [ ] The README has a "Permissions" section describing all of the above.

## Verification

- `composer test`
- `grep -rn "current_user_can" api modules` shows only the central helper.

## Notes from previous sessions

_(none yet)_
