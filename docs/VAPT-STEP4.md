# VAPT Step 4 — API abuse protection (VAPT-05, VAPT-06)

## Before deployment

1. Back up the database and API files outside the web root. Apply Step 3 first, including the API `.htaccess`, guarded routes and `.user.ini`.
2. Create an isolated staging database. Import the NEW migration `migrations/20261201_vapt_rate_limit_buckets.sql` in phpMyAdmin (select the DigitalInvoice database, SQL tab). It creates one new table and two indexes; it does not modify existing tables or data. `CREATE TABLE IF NOT EXISTS` is portable on MySQL 5.7+/8 and MariaDB; there is no ALTER or old migration edit. Confirm:
   ```sql
   SHOW CREATE TABLE rate_limit_buckets;
   SHOW INDEX FROM rate_limit_buckets;
   ```
   Expect InnoDB, utf8mb4_unicode_ci, primary key `(bucket_key, window_start)` and index `idx_rate_limit_window_start`. If a table with this name already exists but its schema differs, stop and inspect before deploying; `IF NOT EXISTS` does not correct an unrelated table.
3. Run the optional real database test below in a disposable schema, NOT production. After staging verification, import the same migration into the production database before deploying the PHP changes. Ensure the runtime DB account has SELECT, INSERT, UPDATE, DELETE privileges on the new table.
4. Deploy the complete Step 4 patch together (particularly controller, security/requestProtection/rateLimiter and changed routes). Keep your existing connection.php, .env, Composer vendor and Step 3 `.htaccess`. Do not deploy partially. Build and deploy the companion app update using its usual `npm run build` and `dist/` workflow; preserve Step 2 hidden files.

## Limits and request order

| Bucket | Limit per fixed UTC epoch minute | Identity |
|---|---:|---|
| Auth (login, register, forgot/reset, MFA verify, Google, refresh, verify/resend email) | 20 | Trusted client IP, shared across these endpoints |
| Public (plans, portal, welcome, CSRF/config, demo, public invitation validation/acceptance) | 60 | Trusted client IP, shared |
| Other routes (including logout) before authentication | 3000 by default | Trusted client IP, shared |
| Verified authenticated browser API requests, including refresh | 300 | User ID, shared across routes; one charge per request |
| ERP token/resource requests before authentication | 3000 by default | Trusted client IP, shared |
| Verified ERP token issuance + resource requests | 300 by default | Client ID, shared |
| ERP token issuance only | 60 | Verified client ID, additional atomic quota; original rolling issued-token count retained |
| Paystack webhook | 1200 by default | Trusted client IP, separate signed-webhook bucket |

The high pre-auth IP ceiling is deliberate: it also limits invalid credential requests while reducing shared-office/NAT impact. Users on the same NAT share the IP limits; the 20/minute auth and 60/minute public limits are as requested, and can affect busy shared networks. Logout uses the high pre-auth ceiling to avoid blocking sign-out simply because the public/auth quota is exhausted. A fixed window permits bursts around minute boundaries; this is not a rolling-window or volumetric DoS defence.

1. Existing transport/CORS rejection and OPTIONS response, then existing method + path allow-list (unsupported methods retain the existing JSON 404).
2. For every registered route except the multipart organisation logo upload, check `Content-Length` and read at most 1,048,577 bytes; above 1,048,576 (1 MiB) return 413. The same exact bytes are cached for JSON parsing and HMAC. The existing logo file type/2 MiB limit is unchanged. PHP/web server may buffer network bytes or parse multipart/forms before PHP code runs; configure upstream size/time limits as a separate hosting task.
3. Paystack: verify the HMAC against those bytes before connecting to the database; unsigned/invalid requests cannot consume the signed-webhook quota. The route repeats the existing signature check. Payment transaction verification, reconciliation, idempotency and money calculation remain unchanged.
4. Open DB, charge IP bucket, dispatch existing route. DB-backed rate limiting necessarily needs a connection; cannot perform it before connecting. Verified user/client quota applied after existing authentication and before business work. Preflight and unknown routes do not open DB. Valid routes including welcome/config/CSRF now require the bucket table; this is intentional to prevent a fail-open bypass.

Atomic `INSERT ... ON DUPLICATE KEY UPDATE` uses `LAST_INSERT_ID(expr)` and connection-local `SELECT LAST_INSERT_ID()` to return the exact increment count (no read-then-write race). Reference: https://dev.mysql.com/doc/refman/8.0/en/information-functions.html and https://mariadb.com/docs/server/reference/sql-functions/secondary-functions/information-functions/last_insert_id . Counters are keyed by SHA-256 of a scope and normalized IP or verified ID, not raw identifiers. These deterministic hashes are pseudonymous, not guaranteed anonymous. Counts saturate at limit+1; indexed cleanup removes up to 500 rows older than one hour on approximately 1/1000 quota operations. This is opportunistic, not a guaranteed retention deadline; if old rows accumulate, schedule a bounded cleanup using the existing hosting tools:

```sql
DELETE FROM rate_limit_buckets
WHERE window_start < UNIX_TIMESTAMP() - 3600
ORDER BY window_start LIMIT 5000;
```

Only bucket class is logged on throttling. Limiter storage errors return 503 with Retry-After 60 and `rate_limit_unavailable`; missing migration is not silently ignored. Existing database connection failures retain their previous 500 handling. All normal security/no-store headers remain in place. No payment requests or authenticated writes are automatically replayed by the companion app change. Active session recovery does not treat 429 or explicit limiter 503 as an expired session. Initial load can still fall back to login if throttled; wait for the indicated interval and reload to restore the session, as no authentication is bypassed.

## Optional API environment settings

Defaults require no .env changes. Append only the settings relevant to your deployment; never replace the existing .env.

```dotenv
# Default: no forwarded-IP trust. Leave blank unless you operate the proxy.
TRUSTED_PROXY_CIDRS=
TRUSTED_PROXY_CLIENT_HEADER=x-forwarded-for
RATE_LIMIT_PROTECTED_IP_PER_MINUTE=3000
RATE_LIMIT_ERP_IP_PER_MINUTE=3000
RATE_LIMIT_ERP_CLIENT_PER_MINUTE=300
RATE_LIMIT_PAYSTACK_PER_MINUTE=1200
```

ERP client quota is a server-wide configurable number applied independently to each verified client, not a new per-client database field. IP ceiling settings are bounded 300–100000; client quota 1–100000; invalid nonnumeric input uses the default. Mandatory auth/public/user rates are fixed. Only change optional ceilings after reviewing observed traffic.

### Cloudflare or another trusted proxy

- Without a proxy, leave `TRUSTED_PROXY_CIDRS` empty. Direct requests use `REMOTE_ADDR`, regardless of spoofed headers.
- When Cloudflare is the immediate trusted peer, copy its current IPv4 and IPv6 CIDR ranges from https://www.cloudflare.com/ips/ into a comma-separated `TRUSTED_PROXY_CIDRS` value and set `TRUSTED_PROXY_CLIENT_HEADER=cf-connecting-ip`. Ensure Cloudflare overwrites this header, and no other untrusted service can reach your origin pretending to be a trusted proxy. Keep the ranges maintained; do not use 0.0.0.0/0 or ::/0.
- For a different trusted reverse proxy, configure only its actual source CIDRs, use `x-forwarded-for`, and ensure it sanitizes/appends the actual peer address; the helper walks the chain right-to-left to the first untrusted hop. It will not accept arbitrary leftmost values. Do not trust CF headers from a generic proxy unless it explicitly sanitizes them. Invalid/missing headers fall back to the immediate peer. IPv4-mapped IPv6 is canonicalized; enter IPv4 ranges in normal IPv4 CIDR form.
- If cPanel/mod_remoteip already rewrites REMOTE_ADDR to the true client IP, leave app-level proxy trust blank unless the hosting provider confirms otherwise. `TRUSTED_PROXY_IPS` is the pre-existing exact-address HTTPS transport setting, not the new IP-attribution allow-list. Do not broaden HTTPS trust or use Cloudflare Flexible TLS; use validated HTTPS to origin.
- Enabling proxy IP resolution changes audit attribution and existing MFA challenge IP matching. Complete active MFA sign-ins before changing proxy settings; old IP records are not rewritten. Verify login and MFA via the actual proxy.

## Offline and database validation

```sh
php tests/rate_limit_unit.php
php tests/migration_format_unit.php
php tests/web_exposure_unit.php
php tests/rate_limit_db_integration.php
```

The DB test skips by default. To exercise it, create a disposable empty database ending in `_vapt_test`, provision test-only credentials, then set process environment variables `VAPT_TEST_DB_RUN=1`, `VAPT_TEST_DB_NAME`, `VAPT_TEST_DB_USER`, `VAPT_TEST_DB_PASSWORD`, optional `VAPT_TEST_DB_HOST` (default 127.0.0.1) and `VAPT_TEST_DB_PORT` (3306). Run `php tests/rate_limit_db_integration.php`. It applies the migration twice, checks counters from two independent connections, roll-over, saturation and, on pcntl-capable systems, four concurrent writers. It removes only its randomly generated test key; the test table remains. Never point it at production. No production secrets are required. For app: `node --test tests/vapt-step4-rate-limit.test.mjs`.

Local verification during development used an isolated fake counter adapter for HTTP requests, not a real SQL engine. PHP mysqli/MySQL/MariaDB were unavailable, so migration execution, DB-backed concurrent writes, production rate behavior and real integration flows are not claimed as verified. Full app build requires installed Vite dependencies.

## Deployment acceptance (isolated staging only)

Set `$BASE` to the staging API base, and use a staging browser origin permitted by the environment. Do NOT generate rate-limit bursts against production or real payment providers. Use a staging source IP with a fresh window and a test account.

```sh
curl -i "$BASE/unknown-vapt-route" # 404 standard JSON, no-store
curl -i -X OPTIONS -H 'Origin: https://staging.example' -H 'Access-Control-Request-Method: POST' "$BASE/auth/login" # 204 when permitted
curl -i -X POST -H 'Content-Type: application/json' --data-binary @oversized-test.json "$BASE/auth/login" # 413 for a local dummy file > 1 MiB
curl -i "$BASE/auth/config" # 200 normally; 429 when public IP quota exhausted
```

Check 21 harmless auth calls in a fresh minute against a staging test account (avoid actual emails/password lockout); 61 public GETs against staging; independent user quotas using verified test sessions; ERP client quota with staging clients; signed vs invalid Paystack test webhook. Validate 429 JSON `status: failed`, `code: rate_limited`, numeric `retry_after`, `Retry-After` matching the body, CORS headers, and no-store. Confirm the next minute permits new requests. Test legitimate logo uploads (under 2 MiB) and the existing rejection of larger files. Test Google Sign-In, MFA, CSRF, login/session refresh, Paystack test checkout and signed webhooks, PDF downloads, customer portal, ERP scopes, and audit IP attribution. Verify Turnstile/contact and both themes (website untouched). Keep genuine 401 behavior and test app recovery when a staging 429 is returned; no automatic write retry.

## Rollback and out-of-scope

If the new table is absent or permissions are wrong, correct migration/permissions before use. If rollback is required, restore the whole pre-Step-4 API set together (Step 3 remains) and companion app client if needed; leave the additive bucket table in place unless intentionally dropping after rollback. Never drop it while Step 4 is running. Existing data is unaffected. Do not disable authentication, HMAC, CSRF or transport/CORS to troubleshoot.

VAPT-05/06 upstream WAF/CDN/DDoS protections, TLS/OCSP, open ports, mail/MySQL/SSH/Node server exposure, multi-tenancy, DMARC/DNSSEC/CAA remain hosting/DNS tasks. The final T6/T7 verification pack is a later batch. No claim of a passed Cybergon retest is made.
