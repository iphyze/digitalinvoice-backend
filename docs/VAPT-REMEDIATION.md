# VAPT remediation / retest evidence — DigitalInvoice API

2026-12-01 — Steps 1–5 source implementation. Deployment, acceptance testing and independent Cybergon retest pending. This is not a security certification.

| Finding | Change | Files | Verification and expected result |
|---|---|---|---|
| VAPT-08 | Complete Apache/PHP headers, production HTTPS redirects | `.htaccess`, `includes/security.php`, `deploy/api-host-root.htaccess.example` | `curl -I http://api.teecomsintegratedsolutions.ng/digitalinvoice-server/api/` → 308 same HTTPS path; `curl -I https://api.teecomsintegratedsolutions.ng/digitalinvoice-server/api/nonexistent-vapt-route` → 404 + API headers. `curl -i https://api.teecomsintegratedsolutions.ng/digitalinvoice-server/api/` → 200 welcome when DB/limiter healthy. |
| T2 extra critical gap | Physical files private, route/CLI guards, error logging | `.htaccess`, `.user.ini`, `index.php`, `routes/`, `scripts/`, `tests/web_exposure_unit.php` | `curl -I https://api.teecomsintegratedsolutions.ng/digitalinvoice-server/api/composer.json`, `curl -I https://api.teecomsintegratedsolutions.ng/digitalinvoice-server/api/tests/nrs_ubl_unit.php`, `curl -I https://api.teecomsintegratedsolutions.ng/digitalinvoice-server/api/migrations/` → all 404. `curl -i https://api.teecomsintegratedsolutions.ng/digitalinvoice-server/api/nonexistent-vapt-route` → JSON 404; no public stack trace. |
| VAPT-12 | All responses no-store | `.htaccess`, `includes/security.php` | `curl -i 'https://api.teecomsintegratedsolutions.ng/digitalinvoice-server/api/public/customer-portal?track=0'` → JSON 404 (no token), no-store. `curl -I https://api.teecomsintegratedsolutions.ng/digitalinvoice-server/api/composer.json` → 404 no-store. Successful portal/document response needs authorised staging test. |
| VAPT-15 | Host-root disclosure file and plain MIME | `.well-known/security.txt`, `deploy/api-host-root.htaccess.example` | `curl -I https://api.teecomsintegratedsolutions.ng/.well-known/security.txt` → 200 text/plain, no-store. GET to verify canonical and expiry. |
| VAPT-05/06 | DB rate limiter, proxy trust, size cap | `includes/rateLimiter.php`, `includes/requestProtection.php`, `includes/security.php`, `index.php`, `migrations/20261201_vapt_rate_limit_buckets.sql` | Offline `php tests/rate_limit_unit.php`, isolated DB integration, authorised staging 429 + Retry-After and 413 checks. Do not flood production. |
| VAPT-10 | Local/debug startup guard and private stage guidance | `includes/security.php`, `deploy/nonprod.htaccess.example`, `docs/ENVIRONMENTS.md` | Offline `php tests/environment_guard_unit.php`; local-only isolated test with a non-local host must return 503 on GET and OPTIONS before DB access. `curl -I https://STAGING_HOST/digitalinvoice-server/api/` must be denied from unauthorised network. |

## Expected HTTPS headers (no duplicate values)

| Header | Website | App | API |
|---|---|---|---|
| Strict-Transport-Security | `max-age=31536000; includeSubDomains` | same | same |
| X-Content-Type-Options | `nosniff` | same | same |
| X-Frame-Options | `DENY` | same | same |
| Referrer-Policy | `strict-origin-when-cross-origin` | same | `no-referrer` |
| Permissions-Policy | `camera=(), microphone=(), geolocation=(), payment=(), usb=(), interest-cohort=()` | same | `camera=(), microphone=(), geolocation=()` |
| Cross-Origin-Opener-Policy | `same-origin` | `same-origin-allow-popups` | `same-origin` |
| Cross-Origin-Resource-Policy | `same-origin` | `same-origin` | `same-site` |
| X-Permitted-Cross-Domain-Policies | `none` | same | same |
| Content-Security-Policy | strict self + exact inline SHA-256 hashes + Turnstile; inline styles only | original integration-compatible CSP, including WASM/data/blob, Google and Paystack | `default-src 'none'; frame-ancestors 'none'; base-uri 'none'` |
| X-Powered-By | absent | absent | absent |
| Server | absent where host permits; otherwise record residual | same | same |

The website HTML and contact API must have no-cache / no-store respectively; API always no-store; hashed assets immutable. Verify browser integration flows manually in addition to headers. The checker treats a visible Server header as a hosting warning, not a code-level pass for suppression.


## Combined public checker

Run from the **website source directory** using Node.js 20+ (no external dependencies), after deploying Steps 2–5 and the Step 4 migration:

```bash
node scripts/check-security-headers.mjs https://teecomsintegratedsolutions.ng https://app.teecomsintegratedsolutions.ng https://api.teecomsintegratedsolutions.ng/digitalinvoice-server/api
```

Pass/fail rows, exit code 1 for any failure, no credentials, no real payment, no load generation. API checks use HEAD for blocked private paths, read-only GET for welcome, unknown route, disclosure and missing-token portal (track=0), and verify HTTP redirects. Server header is reported as a hosting warning. Protected paths are not downloaded. The checker verifies the exact approved production hosts only; it does not test staging access, legitimate portal data, browser integration or live rate-limit exhaustion. `curl -I` sends HEAD; the PHP router registers GET, not HEAD, for most logical endpoints, so use `curl -i` for their JSON/status checks. STAGING_HOST is a placeholder for your actual private host. Stage Basic Auth is TLS-only; the host must redirect HTTP before auth, otherwise the template rejects HTTP without a challenge.

## Manual acceptance

Apply Step 4 migration first and test atomic DB counter on isolated MySQL/MariaDB. Exercise Google sign-in, login/MFA/CSRF, Paystack sandbox checkout/signed webhook, PDF/document and authorised logo downloads, valid customer portal link, ERP OAuth and bearer, NRS sandbox and scheduled CLI jobs. Verify successful, 401/403/404/413/429/503 and preflight responses; check no-store and no public diagnostics.

Keep the disclosure mailbox monitored and renew each security.txt before expiry (2027-12-01); confirm safe-harbour wording and scope with management. Record actual response headers and screenshots without credentials, private data or tokens. See `docs/ENVIRONMENTS.md` and the earlier step-specific guides.

## Infrastructure findings outside these codebases

| Finding | Owner / pending verification |
|---|---|
| VAPT-01 Exim; VAPT-02 MySQL port 3306; VAPT-03 OpenSSH; VAPT-04 Node.js port 3000; VAPT-07 open ports | Hosting provider: patch or restrict exposed services; request evidence and retest. |
| VAPT-05 DDoS and VAPT-06 WAF (infrastructure portion) | Cloudflare / hosting provider: edge filtering, DDoS and WAF; app limits are not a substitute. |
| VAPT-09 DMARC; VAPT-13 DNSSEC; VAPT-14 CAA | DNS / domain administrators; verify published records and signing. |
| VAPT-10 public non-production hosts | Hosting owner: deploy access gate or retire staging DNS/vhost; production app and API are intentional. |
| VAPT-11 multi-tenancy | Hosting provider: isolation assurance. |
| VAPT-12 TLS versions / OCSP | Hosting provider: TLS policy, certificate chain, OCSP configuration. |
| Server header and early server errors | Hosting provider: virtual-host/edge control; `.htaccess` cannot guarantee suppression or headers on pre-routing malformed requests. |
| app. → app.digitalinvoiceng.com redirect | Hosting/DNS owner: investigate actual live destination and remove unintended redirects. |

The original Cybergon screenshots/report archive was not supplied; the mapping is based on the user's remediation brief (CYB/SRV/TCMS/VAPT/ROE/01, 30 Nov 2026). Source implementation does not establish a passing external retest. Record actual deployed evidence, dates, residual issues and reviewer sign-off. Do not run destructive/load tests against production; use isolated staging and authorised testers.
