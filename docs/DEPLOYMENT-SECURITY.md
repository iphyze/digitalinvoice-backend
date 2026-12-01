# VAPT Step 3 — API deployment security (2026-12-01)

Scope: VAPT-08 (response headers), VAPT-12 (application cache controls), VAPT-15 (RFC 9116 disclosure file) and T2 (API web-root exposure). This is the API-only batch; Step 2 website/app packages are unchanged. No SQL migration, new Composer dependency or configuration secret is required.

## What changed

- `.htaccess` serves only the exact `index.php` and `.well-known/security.txt` physical files. The API directory and extensionless logical routes are internally dispatched to `index.php`, preserving the query string, method and Authorization header. Every private directory, other file, dotfile, backup extension and filename with extra path information is rejected with 404. This includes the nested logo storage, which still remains readable by PHP via the existing authorized `/organization/logo` route. Normal unknown logical routes still use the standard JSON 404; Apache-blocked private paths use a generic Apache 404 instead.
- All 135 route PHP files require the controller marker before executing. All 10 PHP scripts and 24 PHP tests (including the new test) require CLI SAPI. Existing compliant CLI guards were kept. `scripts/qaStep10.php` now checks the new dotfile rule instead of the old `.env`-only rule.
- Public PHP startup/runtime error display is disabled, private error logging is enabled, and selected catch blocks that previously returned raw unexpected server exception messages now use their existing generic failure text for 5xx. Explicit business validation and payment recovery responses are retained. This is not a complete audit of every application-generated error message.
- Apache and PHP set the same security headers; the baseline PHP headers are emitted before HTTPS/CORS rejection. No changes to the CORS allow-list, MFA, CSRF, payment signature validation, cookies, invoice calculations or registered route mappings. The Apache layer also replaces any PHP cache policy with `no-store, no-cache, must-revalidate, max-age=0` on all responses it handles, including downloads and errors. The original MIME types are preserved.

## Deploy safely to cPanel

1. Back up the current API files and configuration **outside** the web root. Record the existing Apache/LiteSpeed and PHP handler settings. Use a maintenance window; if possible restrict the API during upload so a partially updated set is not exposed.
2. Confirm HTTPS is valid across the relevant domains. HSTS uses one year and `includeSubDomains` (no preload). Confirm `mod_rewrite`, `mod_headers`, `mod_setenvif` and the necessary AllowOverride permissions (FileInfo, Options, Limit/AuthConfig and PHP flags where mod_php is used). Apache 2.4 or a compatible LiteSpeed configuration is required; no change to the existing PHP HTTPS/proxy enforcement is made. If rewrite is unavailable, the authz fallback denies access (normally 403 rather than 404); do not release in that state. If headers are unavailable, ask the hosting provider to enable them before acceptance.
3. Enable **Show Hidden Files (dotfiles)** in cPanel File Manager. Merge/extract the changed files into the existing `digitalinvoice-server/api/` directory, preserving relative paths. Update the root API `.htaccess` and the nested `storage/organization-logos/.htaccess`; preserve existing host-specific handler directives. Do not overwrite `.env`, `includes/connection.php`, Composer vendor files, data, uploaded logos or migrations. If a production `.user.ini` already exists, merge only the three error settings into it rather than replacing other settings. Review any additional production-only nested `.htaccess` files (including in vendor/storage) for incompatible rewrites or authorization overrides. Never configure aliases to these private directories.
4. In cPanel **Domains**, locate the actual document root for `api.teecomsintegratedsolutions.ng` (it is not necessarily the API application directory). Copy the provided `.well-known/security.txt` to **that document root's** `.well-known/security.txt`. Preserve existing ACME challenge files and other `.well-known` files outside the API application. The nested copy is not a substitute for the hostname-root file. The canonical URL is `https://api.teecomsintegratedsolutions.ng/.well-known/security.txt`; renew the file before 2027-12-01T00:00:00Z and create/monitor the security mailbox.
5. Merge the supplied `deploy/api-host-root.htaccess.example` header fragment into the **dedicated API hostname's** document-root `.htaccess` (not the corporate/app roots). It sets consistent headers for ordinary host-root responses and the root security.txt MIME type, without adding a front-controller rewrite. Keep any existing root-level rewrite exception for `/.well-known/security.txt`, or add one if a catch-all rewrite currently intercepts it. Do not replace existing cPanel-managed configuration. The application `.htaccess` remains required. If the root is shared by other sites, ask the host to scope this fragment to the API virtual host instead.
6. For PHP-FPM/CGI, `.user.ini` may be cached for several minutes and may be disabled by hosting configuration. For mod_php, the Apache PHP flags and controller `ini_set` calls apply. Confirm display_errors=Off, display_startup_errors=Off, log_errors=On with the host's PHP settings; never leave a public phpinfo diagnostic. Ensure error logs are outside the public web root or access-controlled.
7. Run CLI tests and verify live HTTP responses below before re-opening access. Normal API base paths and cron command paths remain unchanged in this batch.

### Expected response headers (HTTPS)

```
Strict-Transport-Security: max-age=31536000; includeSubDomains
Content-Security-Policy: default-src 'none'; frame-ancestors 'none'; base-uri 'none'
X-Content-Type-Options: nosniff
X-Frame-Options: DENY
Referrer-Policy: no-referrer
Permissions-Policy: camera=(), microphone=(), geolocation=()
Cross-Origin-Opener-Policy: same-origin
Cross-Origin-Resource-Policy: same-site
X-Permitted-Cross-Domain-Policies: none
Cache-Control: no-store, no-cache, must-revalidate, max-age=0
Pragma: no-cache
```

`X-Powered-By` must be absent. `Server` is removed on a best-effort basis; core Apache can still emit it. Ask the host for `ServerTokens Prod` and proxy/server banner suppression where supported. HSTS is intentionally set only on HTTPS by Apache, with PHP retaining the existing trusted-proxy HTTPS handling. For TLS termination upstream, ask the host to apply HSTS at the public TLS edge as needed. Errors rejected **before** directory configuration (malformed request targets, encoded slashes, virtual-host errors, upstream errors) cannot reliably be decorated by `.htaccess`; require virtual-host/edge-level header and cache policy from the hosting provider. Do not enable encoded slashes to work around this. HTTP/HTTPS redirect enforcement at the API hostname edge remains a hosting setting; do not redirect sensitive API requests after sending credentials over cleartext HTTP. Existing PHP HTTPS enforcement is retained.

## Verification commands

Run locally from the API source directory:

```sh
php tests/web_exposure_unit.php
php tests/migration_format_unit.php
php tests/qaStep10_unit.php
for f in tests/*_unit.php; do php "$f" || exit 1; done
```

After deployment, use **GET** for working API routes (the current router has no HEAD mappings), and HEAD for physical-file blocking checks so no private content is downloaded:

```sh
curl -sS -D - -o /dev/null https://api.teecomsintegratedsolutions.ng/digitalinvoice-server/api/
curl -sS -D - -o /dev/null https://api.teecomsintegratedsolutions.ng/digitalinvoice-server/api/auth/config
curl -sS -D - https://api.teecomsintegratedsolutions.ng/digitalinvoice-server/api/nonexistent-vapt-route
curl -I https://api.teecomsintegratedsolutions.ng/digitalinvoice-server/api/composer.json
curl -I https://api.teecomsintegratedsolutions.ng/digitalinvoice-server/api/tests/nrs_ubl_unit.php
curl -I https://api.teecomsintegratedsolutions.ng/digitalinvoice-server/api/migrations/
curl -I https://api.teecomsintegratedsolutions.ng/digitalinvoice-server/api/storage/
curl -I https://api.teecomsintegratedsolutions.ng/digitalinvoice-server/api/.env
curl -I https://api.teecomsintegratedsolutions.ng/.well-known/security.txt
curl -sS https://api.teecomsintegratedsolutions.ng/.well-known/security.txt
curl -sS -D - -o /dev/null https://api.teecomsintegratedsolutions.ng/digitalinvoice-server/api/public/customer-portal
curl -sS -D - -o /dev/null -X OPTIONS \
  -H 'Origin: https://app.teecomsintegratedsolutions.ng' \
  -H 'Access-Control-Request-Method: POST' \
  -H 'Access-Control-Request-Headers: content-type,authorization,x-csrf-token' \
  https://api.teecomsintegratedsolutions.ng/digitalinvoice-server/api/auth/login
```

Expect 200 for root/auth config/security.txt; 404 for private files and unknown routes (the unknown logical route body is `{"status":"failed","message":"Route not found."}`); 204 for an allowed CORS preflight; the tokenless customer portal must reject access, never disclose customer data, and always carry no-store. Test a valid portal token privately on a disposable test organisation (do not paste it into shell history or logs). For security.txt verify plain text, contact, policy, canonical URL and future expiry. All normal responses should have the headers above exactly once. Any 200 for a private path is a release blocker; stop testing without downloading its contents and restrict access immediately. A 403 also needs investigation because the normal policy is 404.

Manual acceptance checks: Google Sign-In (popup and callback), MFA and CSRF, Paystack test-mode popup/redirect and signed webhook, login/refresh/logout, PDF/document downloads, authorized organisation logo upload/read/delete, customer portal with a valid and expired link, ERP Basic/Bearer authorization, and existing cron execution. Website Turnstile contact and website/app theme switching belong to Step 2 and should still be smoke-tested. No actual Google, Paystack, NRS or mail traffic was sent by the Step 3 tests.

## Stronger deployment: move private files outside the web root

The current batch protects the existing deployment layout; `.htaccess` is not a substitute for filesystem separation. When the hosting plan permits it:

1. In cPanel File Manager create a private directory under the account home, e.g. `/home/CPANEL_USER/digitalinvoice-private/api/`, **outside every domain's document root**. Replace the example username with the real one.
2. Copy the entire API project into that private directory, including `index.php`, `includes/`, `routes/`, `vendor/`, `storage/`, `.env` and the other internal folders. Restrict permissions to the PHP/cron account. Preserve the relative directory tree so existing `__DIR__` references, Composer autoloading, storage paths and dotenv lookup continue to work. Do not create a public symlink to it.
3. Keep the hardened public `.htaccess`, public `.user.ini` (merged settings) and security.txt. Replace the public `digitalinvoice-server/api/index.php` with a thin bootstrap, after confirming the real private path and PHP open_basedir permissions:

```php
<?php
declare(strict_types=1);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
require '/home/CPANEL_USER/digitalinvoice-private/api/index.php';
```

The original controller (now private) defines `DI_FRONT_CONTROLLER`, loads its own dependencies and applies headers. Keep the existing public `API_BASE_PATH=/digitalinvoice-server/api` and cookie paths unchanged. This relocation is a recommendation, not a change included in this batch. Repoint cron commands to the private `scripts/` paths, confirm write permissions and backup handling, and test in a protected staging environment first. Only after successful verification, remove the old public private-files copies, including backups, retaining the small public entry point and configuration. Do not delete actual production data before verifying a secure backup and new private storage.

## Tests and limitations

- 23 PHP unit suites (including 223 new source assertions) and two existing JavaScript unit suites passed on PHP 8.4 / Node. All PHP source files were linted. The DB integration test was intentionally not run.
- Local Apache 2.4 HTTPS/mod_php checks: 169 guarded PHP URLs returned 404 with security headers; the same 169 direct URLs returned 404 with empty bodies using the PHP development server (to test the PHP guard independent of Apache). 42 additional HTTP checks passed for known private paths, unknown routes, root and auth config, CORS, Authorization forwarding, a PDF MIME/cache fixture, security.txt and errors. One of those was a server-level encoded-slash rejection with status 404 but without the directory headers. A test-only empty Composer autoloader was used for dependency-free routing; authorization and PDF probes were temporary fixtures, not delivered endpoints. A real customer portal request could only exercise its error path without a DB. PHP warnings/stack traces were logged server-side and not sent in the response. No production system was probed.
- Composer vendor dependencies, mysqli/curl extensions, database and real provider credentials are absent in the test environment. Production cPanel/LiteSpeed, PHP-FPM and TLS edge behavior remain unverified. The Apache Server banner was still present. These are deployment acceptance items, not claims of a Cybergon retest pass.

## Rollback

If deployment causes a regression, place the API behind maintenance access controls first. Restore the compatible backed-up PHP files as a set (controller and route guards must match), preserve or reapply the private-path denial and no-store rules, and re-test before reopening. Never revert to public directory/file exposure to restore availability. No database rollback is required.

Infrastructure findings (mail/SSH/MySQL ports, DNS, TLS/OCSP, WAF/DDoS, shared hosting and unrelated subdomain redirects) remain with the hosting/DNS owners. API rate limiting and trusted client IP handling are Step 4; final cross-host verification and non-production protection are Step 5.
