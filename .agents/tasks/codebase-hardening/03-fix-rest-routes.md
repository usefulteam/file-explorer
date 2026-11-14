# Task 03: Fix REST route registration (`?action=` routes are unreachable)

- **Priority:** P0 blocker
- **Depends on:** 01
- **Files:** `api/ApiRoutes.php`, `api/Controllers/FileSystemController.php` (remove `none()` only if unused after the change), the project root `README.md` (API docs)

## Context

`register_rest_route()` treats the route string as a **regular expression** and WordPress matches it as `'@^' . $route . '$@i'` against the request **path only**. The query string is never part of route matching.

These registrations therefore never match a real request:

| Registered route | Effective regex meaning |
|---|---|
| `/files?action=rename` (PATCH) | `/file` + optional `s` + `action=rename`, i.e. matches `/fileaction=rename` or `/filesaction=rename` |
| `/files?action=copy` (POST) | same pattern |
| `/files?action=move` (PATCH) | same |
| `/files?action=upload` (POST) | same |
| `/files?action=batch-upload` (POST) | same |
| `/files?action=chmod` (PATCH) | same |
| `/archives?action=create` (POST) | `/archive` + optional `s` + `action=create` |
| `/archives?action=extract` (POST) | same |

A request such as `PATCH /wp-json/file-explorer/v1/files?action=rename` matches the plain `/files` route, which only has GET and DELETE, so WordPress returns 404 `rest_no_route`. **Today only list and delete work.**

There's also a second bug: in the `GET /files` args array the key `include_hidden` is declared twice. The second entry, described as "Whether to recursively include…", is meant to be `recursive`. Because PHP keeps only the last duplicate key, the real `include_hidden` definition is lost and `recursive` is never declared.

## Required changes

1. Pick **one** routing design and apply it consistently. Recommended: action sub-paths, because they're explicit and easy to document.
   - `GET    /files` → list
   - `DELETE /files` → delete
   - `PATCH  /files/rename`
   - `POST   /files/copy`
   - `PATCH  /files/move`
   - `PATCH  /files/chmod`
   - `POST   /files/upload`
   - `POST   /files/batch-upload`
   - `POST   /archives` → create (or `/archives/create`)
   - `POST   /archives/extract`

   Alternative: one route per resource that dispatches on a required `action` arg (enum-validated). If you choose this, explain why in your summary.
2. Fix the duplicate `include_hidden` key: declare both `include_hidden` and `recursive`.
3. Reduce the duplication. Every route repeats the same `permission_callback` and near-identical arg definitions (`path`, `destination`, `overwrite`, boolean validators). Extract private helpers such as `pathArg( string $description, bool $required )`, `boolArg( ... )` and `permission()`. Keep the `permission_callback` behaviour **as is**; task 06 changes the capability.
4. Use `WP_REST_Server::CREATABLE` / `EDITABLE` / `DELETABLE` / `READABLE` constants instead of raw strings where they fit. Note that `EDITABLE` = `POST, PUT, PATCH`.
5. Add `'type' => 'string', 'enum' => [...]`, or a `pattern`, where it makes the schema clearer. For example, `mode` for chmod can get `'pattern' => '^0?[0-7]{3}$'`. Task 08 does the full chmod validation, so only add the pattern here.
6. Update the project root `README.md` so every endpoint shows its new method and path. **Also fix:** the rename table says `new-name` but the code expects `new_name`.
7. Remove `FileSystemController::none()` if nothing references it.

## Out of scope

- Changing the capability (task 06), CORS (task 09), or service behaviour.

## Acceptance criteria

- [ ] No route string contains `?`.
- [ ] Every controller method (`list`, `rename`, `delete`, `copy`, `move`, `upload`, `uploadMultiple`, `archive`, `extractArchive`, `chmod`) is reachable by exactly one documented method and path.
- [ ] `include_hidden` and `recursive` are both declared for list.
- [ ] The README matches the code (method, path, parameter names).

## Verification

- `php -l api/ApiRoutes.php`
- If the task-02 harness exists, add a test that collects every `register_rest_route` call (Brain Monkey `Functions\expect('register_rest_route')`) and asserts that the route set equals the documented list and no route contains `?`.
- If a WP site is available, `GET /wp-json/file-explorer/v1` lists all routes, and `PATCH /files/rename` returns something other than 404 `rest_no_route` for an authenticated admin.

## Notes from previous sessions

_(none yet)_
