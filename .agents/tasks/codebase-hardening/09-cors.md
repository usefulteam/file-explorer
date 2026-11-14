# Task 09: Remove global CORS headers

- **Priority:** P1 security
- **Depends on:** 03
- **Files:** `api/ApiRoutes.php` (`handleRestApiInit`, `addCorsSupport`)

## Context

```php
public function handleRestApiInit(): void {
    $this->addCorsSupport();   // runs on EVERY REST request, for every namespace
    $this->registerRoutes();
}
public function addCorsSupport(): void {
    header( 'Access-Control-Allow-Headers: X-Requested-With, X-WP-Nonce, Content-Type, Content-Disposition, Accept, Origin, Authorization, Cookie' );
    header( 'Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS' );
    header( 'Access-Control-Allow-Credentials: true' );
    header( 'Access-Control-Expose-Headers: X-WP-Total, X-WP-TotalPages, Link, Content-Disposition' );
    header( 'Access-Control-Allow-Origin: ' . site_url() );
}
```

## Problems

1. **It's global.** `rest_api_init` fires for every REST request (`/wp/v2/*`, WooCommerce, everything), so this plugin rewrites CORS for the whole site and overrides core's `rest_send_cors_headers()` (which runs later on `rest_pre_serve_request` and may conflict with or duplicate headers).
2. **Wrong origin.** `site_url()` is the WP core URL. The front end (`home_url()`) can be a different origin, and an admin SPA served from `wp-admin` is **same-origin**, so it doesn't need CORS at all.
3. **`PATCH` isn't in `Allow-Methods`**, although rename, move and chmod use PATCH. So a cross-origin client would fail preflight anyway.
4. **`Cookie` isn't a header that can be allowed** (it's forbidden for scripts), so listing it does nothing.
5. **Credentialed CORS on a file manager** is a risky default. If someone later changes the origin to something dynamic, it becomes CSRF-equivalent.

## Required changes

1. Remove `addCorsSupport()` and its call. The planned SPA (`modules/Spa`) runs inside `wp-admin` and uses cookie + `X-WP-Nonce` auth on the same origin. WordPress core already handles CORS for REST.
2. If cross-origin access is truly needed (ask the user; don't assume), add an **opt-in** filter `file_explorer_cors_allowed_origins` (default `[]`) and emit headers only:
   - for requests whose route starts with `/file-explorer/v1`;
   - when the request's `Origin` exactly matches an allowed origin (echo it back plus `Vary: Origin`);
   - from the `rest_pre_serve_request` filter, not `rest_api_init`;
   - with `PATCH` included and `Cookie` removed.

   If the user hasn't asked for cross-origin support, implement step 1 only and mention step 2 in your summary as a possible follow-up.
3. README: remove the implication that Bearer/JWT works out of the box. The cURL examples use `Authorization: Bearer`, but the plugin implements no token auth. State that the API needs a WordPress-authenticated session (cookie + nonce) or an Application Password (`-u user:app-password`), and update the cURL examples to use Application Passwords.

## Acceptance criteria

- [ ] A request to `/wp-json/wp/v2/posts` gets no CORS headers from this plugin.
- [ ] No `header(` call remains in `api/` (unless the opt-in from step 2 was explicitly requested).
- [ ] README examples use Application Passwords.

## Verification

- `php -l api/ApiRoutes.php`
- `grep -rn "header(" api modules` returns nothing (or only the opt-in code).

## Notes from previous sessions

- (Batch 1, done) The user may later add clients on the front end (same site) and a mobile app. Only step 1 was implemented. The opt-in filter (step 2) was not added because WP core's `rest_send_cors_headers()` (on `rest_pre_serve_request`) already reflects any `Origin` with credentials, allows PATCH and sends `Vary: Origin`. Native mobile apps aren't subject to CORS at all and should use Application Passwords. A plugin-level filter would only duplicate core's headers.
- Possible follow-up: if the user wants to *restrict* which origins can call `/file-explorer/v1/*`, that means overriding core's behaviour for this namespace on `rest_pre_serve_request`, for example with a `file_explorer_cors_allowed_origins` allow-list. Ask first.
