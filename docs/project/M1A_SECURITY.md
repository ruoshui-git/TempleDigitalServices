# M1a security integration

## Staff sessions and browser requests

Service Desk uses `__Host-tds_sd` and Check Collect uses `__Host-tds_cc`. Each cookie is host-only, scoped to `/`, Secure, HttpOnly and SameSite=Lax. Laravel expires an inactive session after 120 minutes. Fortify discards the remember option on login, and the user model disables token-based recaller authentication.

The installed Inertia 3 XHR client defaults to reading `XSRF-TOKEN` and sending `X-XSRF-TOKEN`. Its same-origin `http.onRequest` interceptor now sends `X-CSRF-TOKEN` from the Blade meta tag on mutations. `http.onResponse` consumes Laravel's current session token from the response header after redirects, including login and logout. The Laravel response middleware disables the default XSRF cookie and requires a valid token even when Chromium sends `Sec-Fetch-Site: same-origin`. Staff responses with a token use `Cache-Control: private, no-store`.

Inertia search prefetches use GET and need no token. Inertia 3's Precognition field validation dispatches through the separate `laravel-precognition` fetch client. It bypasses Inertia's `http.onRequest` callback. When adding Precognition, provide `:headers="csrfHeaders()"` to the Inertia `Form` or `{ headers: csrfHeaders() }` to `form.validate()`. The installed `Form` passes its headers to the Precognition validation config. Import `csrfHeaders` from `@/lib/csrf` for same-origin custom staff or kiosk fetch requests. If custom fetch rotates the session, consume the same-origin response's token before making another mutation. A 419 should let the user reload and resubmit with a fresh session token.

Use built Vite assets for security smoke tests. The request nonce is shared by Vite, the Blade scripts/styles, and Inertia's dynamic progress and dialog styles. CSP permits same-origin requests and PDF.js blob workers. Only the Service Desk `/kiosk` document can frame external sites, using comma-separated origins from `TDS_KIOSK_FRAME_ORIGINS`.

Check Collect `GET /s/` returns a sessionless smoke response. Future member mutations should be placed in `routes/member.php`, where the `member` middleware checks the exact `TDS_MEMBER_ORIGINS` allowlist, `X-TDS-Client: 1`, and JSON or multipart content types. Member-grant issuance and authorization belong to the feature slice. Caddy serves built assets directly over HTTP. For requests that reach Laravel over HTTP, the transport middleware allows only routes matched in the `member` group. Caddy and Laravel send other GET and HEAD requests to the configured HTTPS origin with 308 and return 404 for other methods. Set `TDS_HTTPS_ORIGIN` and `APP_URL` to the same HTTPS origin. Keep host-wide HSTS off on the mixed-transport demo host because browsers apply it across ports.

## Diagnostics and demo provisioning

`GET /up` is sessionless and returns only `{"status":"ok"}`. Verified admins can read `GET /admin/diagnostics`. Set `TDS_BUILD_VERSION` from `git describe --always --dirty` while packaging, and set `TDS_FRANKENPHP_VERSION` from the packaged binary. Point `LARAVEL_PDF_CHROME_BINARY` to the runtime Chrome binary. The renderer and diagnostics share the locked font paths by default and honor `TDS_FONT_REGULAR_PATH` and `TDS_FONT_BOLD_PATH` overrides. Diagnostics report whether the files are present without returning their paths. The ZIP AES field reports capability only (§12.6).

The default seeder creates no accounts. In `APP_ENV=local` or `demo`, set `APP_DEMO=true` and inject `TDS_DEMO_PASSWORD` locally, then run `php artisan db:seed --class=DemoSeeder` in each app. Running the demo seeder again updates the same verified accounts.

| App | Accounts |
| --- | --- |
| Service Desk | `employee@sd.example.test`, `admin@sd.example.test` |
| Check Collect | `collector@cc.example.test`, `secretary@cc.example.test`, `admin@cc.example.test` |

Inertia DevTools request recording is disabled in every environment. Each app writes `storage/logs/security.jsonl`. The JSON processor drops arbitrary messages, context and extras. The exception reporter retains an opaque ULID, exception class, and controlled error code. Laravel's ordinary validation failures are handled without logging their input. The diagnostics endpoint reads at most ten sanitized errors from the tail of the file.

## Mutation API

Use `App\Support\Tx::write(fn () => ...)` for domain mutations. The outer SQLite transaction starts with `BEGIN IMMEDIATE`. SQLite configures foreign keys, recursive triggers, WAL and a 5000 ms busy timeout per connection. The helper retries `SQLITE_BUSY` from BEGIN or the mutation closure at most three times once PDO confirms the transaction has ended. Keep the closure database-only because it can rerun. Nested calls use Laravel savepoints. The helper rolls back an open transaction after a COMMIT failure and propagates the error. COMMIT and after-commit errors always propagate without retry.

1. Call `Idempotency::reserve($scope, $key, $body, $authorize)` outside the mutation transaction. The scope array contains `principal_type`, `principal_id`, `action`, and `resource_public_id`. The authorization callback receives whether this is a completed replay. It must check current privileges and record access, including same-lineage receipt authorization on the member path.
2. A reservation carrying a response is a replay. Return that authorized result. A matching pending request receives HTTP 409 with `Retry-After: 1`. A fingerprint mismatch receives 422 after authorization. Keys use 16–64 ASCII letters, digits, underscores or hyphens. The canonical JSON encoder sorts object keys bytewise, preserves list order, emits UTF-8 without insignificant whitespace, and accepts numbers only as integers in ±(2^53−1). Pass objects when an empty object must be distinct from an empty list.
3. Only the new reservation owner may render or perform other expensive work. Publish using the artifact protocol in Architecture §12.1. In one `Tx::write()`, apply the domain mutation, append `AuditLogger::record($event, $changes, $reason, $requestId)`, and persist `Idempotency::complete($reservation, $response)`.
4. After a confirmed rollback and final-file cleanup, call `Idempotency::release($reservation)` if the operation may be retried. The 24-hour TTL starts at reservation. After a crash, a pending reservation blocks matching requests until that TTL expires. An expired key is replaced on subsequent use, and the previous owner cannot complete the replacement. The domain purge routine owns removal of expired rows.

Audit metadata takes allowlisted codes and internal identifiers. Extend the code lists with the domain slice that introduces each event. Use structural state, revision or flag fields in the changes map. When the architecture requires a human reason, store bounded text in the domain record with its own access policy and use a fixed reason code in the audit event. SQLite rejects updates, deletes and replacement of existing audit rows.
