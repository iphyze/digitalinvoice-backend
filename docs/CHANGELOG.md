# Backend changelog

### 2026-12-08 — NRS resubmission, Batch 3 (offline candidate)
- Add NRS v1.1 QR RSA encryption, business-bound encrypted sandbox and production key settings, capacity check, masked readback and key rotation support.
- Attach generated QR data only to accepted, encrypted sandbox sign events; expose only after matching-IRN confirmation in an approved test workspace. Existing production guard remains unchanged. No new production transport or signature claim.
- Add 29 offline assertions. No new migration; relies on Batch 2 tables and platform_settings capacity. Database and sandbox integration pending.


### 2026-12-08 — NRS resubmission, Batch 2 (offline candidate)
- Add separately gated sandbox lifecycle, durable sign claim, stale-step protection, encrypted evidence and CLI walkthrough.
- Retry only safe reads on transient failures; retain production and tenant gates. Add candidate payment-body helper; automatic payment updates, APP/reporting and real provider verification remain pending.
- Add two additive tables; extend key rotation. Mock tests pass; database concurrency, actual NRS calls and integration are not verified.


### 2026-12-08 — NRS resubmission, Batch 1
- Omit absent optional wire fields; retain invoice_kind; validate nested data, dates, amounts, credit-note references and frozen tax buckets.
- Use dated authenticated reference data for code/category checks; extend sandbox sync for country and VAT exemption resources; correct payment-means endpoint spelling.
- Update local schema and field mapping; generate eight illustrative fixtures and separate non-authoritative documentation examples. No licence or sandbox acceptance claimed.
- Existing production gate remains unchanged. No database migration required. Complete current nested NRS schema and actual resource responses remain pending.


## 2026-11-08 — Fix: users signed out while actively using the app (production)

Two independent causes, both reproduced against the real code and fixed:

1. **PHP/MySQL timezone mismatch (backend).** PHP is pinned to `Africa/Lagos` (UTC+1) but the MySQL connection used the database server's timezone (UTC on many cPanel hosts). Session times were written by PHP, while activity updates used MySQL `NOW()` (an hour behind), so within a minute of activity the session looked 60 minutes idle and the next token refresh failed with `idle_timeout`. Local XAMPP shares one clock, so it never happened locally. **Fix:** `includes/connection.php` sets the MySQL session `time_zone` to PHP's current offset on every connection; `touchRefreshSessionActivity()` now compares times in SQL.
2. **Overlapping refreshes wiped valid cookies (backend + frontend).** Two refreshes presenting the same refresh token (two tabs whose access tokens expire together, or a slow network) ended with the late one returning 401 and **clearing the cookies the winning refresh had just set**. **Fix:** `routes/auth/refresh.php` answers a token rotated within `SESSION_REFRESH_GRACE_SECONDS` (default 60, max 300) with `409 refresh_superseded` and clears nothing (no new session is issued for the old token). `src/services/api.js` serialises refreshes across tabs (Web Locks API), reuses a refresh another tab made within 15 seconds, and treats `refresh_superseded` as success.

**Verified:** timezone repro (database in UTC) now reports the session active; the late refresh now returns 409 with no cookie deletion; tokens revoked by sign-out, or rotated more than 60 seconds earlier, are still rejected; a two-tab browser test (simultaneous expiry, 4 cycles) stays signed in where the original logged a tab out; all backend test suites pass; the frontend builds. `tests/invoice_finance_integrity_unit.php` now recognises the portable (MySQL + MariaDB) migration format.

## 2026-11-08 — Fix: password reset hung for a minute, returned 500 and never sent the email

- **Cause:** in `utils/mailer.php` the SMTP encryption setting was commented out, so PHPMailer connected to port 465 (which requires TLS from the first byte) in plain text. Client and server waited on each other until the 30-second timeout, twice (~60s); on cPanel the web server cut the request off first, returning a 500 without CORS headers (the browser then reported a CORS error). No email was delivered. Every transactional email was affected.
- **Fix:** encryption restored and inferred from the port when `SMTP_ENCRYPTION` is not set (465 → SSL/TLS, 587 → STARTTLS, other → STARTTLS if offered; override with `smtps|starttls|none`). Default `SMTP_TIMEOUT` lowered from 30s to 10s (max 60s). `POST /auth/forgot-password` now replies immediately and delivers the email afterwards when the server supports it (PHP-FPM `fastcgi_finish_request` / LiteSpeed `litespeed_finish_request`), so the response is fast and identical for registered and unknown addresses. New `scripts/test-smtp.php` sends a test email with the live settings and prints the SMTP conversation.
- **Verified** against a local implicit-TLS (port 465) SMTP server: before, 60.2s and no delivery ("Could not connect to SMTP host"); after, 0.1s and the reset email delivered (`email_delivery_logs.status = sent`); all backend test suites pass.

## 2026-11-10 — Fix: emails sent to domains we don't own (bounce to billing@digitalinvoice.com)

- **Cause:** default platform addresses were hard-coded to `admin@`, `support@`, `billing@` and `compliance@digitalinvoice.com`, a third-party domain (Microsoft 365) not owned by Teecoms, and the sender/support defaults to `@digitalinvoiceng.com`. Premium-request notifications went to `billing@digitalinvoice.com` (bounced with `550 5.4.1`, and exposed request details to another domain).
- **Fix:** new `firstConfiguredEmail()` / `defaultSupportEmail()` helpers (`includes/security.php`). All defaults now come from configuration: sender `MAIL_FROM_ADDRESS` → `SMTP_USERNAME` (error if neither is an email); support `MAIL_SUPPORT_EMAIL` → `MAIL_REPLY_TO_ADDRESS` → `MAIL_FROM_ADDRESS`; billing/compliance `PLATFORM_BILLING_EMAIL` / `PLATFORM_COMPLIANCE_EMAIL` → support; owner and public plan contact → configured admin/owner emails → support. Updated: `includes/platformService.php`, `routes/plans/listPlans.php`, `utils/emailTemplates.php`, `utils/mailer.php`.
- **Note:** values already saved in Platform → Settings (`platform_settings`) still take precedence and must be corrected there.
- **Verified:** with `MAIL_FROM_ADDRESS=info@teecomsintegratedsolutions.ng`, every default (owner, support, billing, compliance, premium-request recipient) resolves to it; no foreign-domain address remains in the code; all backend test suites pass.

## 2026-11-13 — Fix: public plans route fails with missing platform helper

- **Cause:** `GET /plans` called `configuredPlatformAdminEmails()` inside `routes/plans/listPlans.php`, but that helper belongs to `includes/platformService.php`, which the public route does not load. A Premium contact plan therefore triggered an undefined-function error and an HTTP 500.
- **Fix:** resolve `PLATFORM_ADMIN_EMAILS` directly from configuration on the public route, selecting the first valid address and falling back to `defaultSupportEmail()` in the already-loaded `includes/security.php`. Existing Premium contact email and platform owner precedence are preserved.
- **Dependency audit:** checked `includes/platformService.php`, `utils/emailTemplates.php`, `utils/mailer.php`, and `includes/premiumRequestService.php` against their imports and the API router bootstrap. No other missing function dependency was identified; no changes were necessary in those files.
- **Verification:** PHP syntax check and isolated contact-email resolution tests passed. End-to-end `GET /plans` was not run because the supplied archive excludes Composer vendor dependencies and live database configuration. Frontend changes require the frontend source archive, which was not supplied.

## 2026-11-13 — NRS v1.1 Phase 5: authenticated sandbox reference synchronisation and preflight

- Added authenticated, allowlisted, fail-closed NRS sandbox resource synchronisation, authorised admin route and React admin Sync NRS controls. Officially synced and manually seeded local code lists are distinguished.
- Added official-code preflight to invoice readiness and a separate approved-invoice, permission-checked sandbox `/validate` endpoint. Neither path signs, submits, clears or stores official document evidence.
- Added ECDSA X.509 certificate inspection / signing readiness and advisory production activation controls; production HTTP remains disabled.
- Reduced stored integration logs to request digest and aggregate validation counts rather than full invoice/customer payloads.
- Recorded blockers for alphanumeric-only IRNs, B2G/G2B workflow, missing frozen classifications, PARTIAL payment updates, JAdES/HSM certificate lifecycle and licensed production queue.
- Offline regression tests: see `docs/NRS-PHASE5-INTEGRATION.md`. No database migration, invoice totals, approval rules or payment arithmetic changed.

## 2026-11-13 — Subscription payment verification: diagnosis and recovery tooling

- **Investigation (production `POST /subscriptions/verify` returned 500 after a successful Paystack payment):** the verification flow was replayed end to end against the supplied database with a Paystack-shaped success response (ISO `paid_at`, customer, metadata) and passes under MariaDB defaults and MySQL 8 strict mode (`ONLY_FULL_GROUP_BY`, `STRICT_TRANS_TABLES`, ...), for new subscriptions and renewals, and with each recent migration's tables/columns absent. The cause is therefore specific to production (real Paystack payload, data or server setup) and must be read from the server.
- **`routes/subscriptions/verify.php`:** unexpected failures now log `Verify Subscription Error [ID] reference=... <ExceptionClass>: <message> @ file:line` and return the same error ID to the user (`error_id` in the JSON), so a customer report can be matched to the exact log line.
- **New `scripts/verify-subscription-payment.php <reference> [--dry-run] [--replay=file.json]`:** runs the same verification from the server (real Paystack call), prints each step and the full exception (class, message, file:line, trace) on failure, and activates the paid subscription when it succeeds (`--dry-run` rolls back).
- **Note:** the supplied (local) database is missing `migrations/20261113_platform_mfa_recovery.sql` (`users.mfa_reenroll_required_at`); without it every authenticated request fails with "session invalid". Apply it on every environment.

## 2026-11-14 — Fix: live subscription verification failed with "Illegal mix of collations" (MySQL 8)

- **Root cause (from the live error log, error ID 27F433A1):** `mysqli_sql_exception: Illegal mix of collations (utf8mb4_0900_ai_ci,COERCIBLE) and (latin1_swedish_ci,IMPLICIT) for operation 'coalesce'` at `includes/subscriptionService.php:390` (`UPDATE subscriptions ... COALESCE(NULLIF(?, ''), provider_customer_code)`). 36 core tables (users, organizations, subscriptions, invoices, ...) were `latin1`, the newer ones `utf8mb4`; MySQL 8 sends connection values as `utf8mb4_0900_ai_ci` and refuses to mix them with `latin1` columns. MariaDB (local XAMPP) converts silently, so it only failed in production. Any query mixing old and new text could fail the same way.
- **Fix:** `migrations/20261114_unify_utf8mb4_collation.sql` converts every table to `utf8mb4` / `utf8mb4_unicode_ci` (only where needed) and keeps the 17 JSON columns in `utf8mb4_bin`; portable (MySQL + MariaDB), no stored procedures, idempotent. `includes/connection.php` now sets `SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci` on every connection.
- **Verified on real MySQL 8.0.46 (stock defaults) with the supplied data:** before, verification failed with the exact production error; after, new-subscription and renewal verification return 200. Migration: 66 tables unified, 17 JSON columns kept `utf8mb4_bin`, all 17 JSON CHECK constraints kept, table contents byte-identical before/after (checksums), second run changes nothing (1.2s first run). Same results on MariaDB. All backend test suites pass.
- **Rule for future migrations:** every `CREATE TABLE` must declare `DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci` (MySQL 8 would otherwise default to `utf8mb4_0900_ai_ci`).

## 2026-11-14 — Payments/onboarding brief · Task 1: subscription verification and webhook idempotency

- Kept the already-deployed `migrations/20261114_unify_utf8mb4_collation.sql`, `includes/connection.php`, and `scripts/verify-subscription-payment.php` unchanged. Added backend migration rules in `AGENTS.md` and `docs/BUILD-GUIDE.md`; `tests/migration_format_unit.php` checks every existing migration for explicit InnoDB/`utf8mb4_unicode_ci` table declarations and nonportable `IF [NOT] EXISTS` DDL. All nine supplied migrations passed; no historical migration was edited.
- `POST /subscriptions/verify` now returns the existing subscription access and onboarding state immediately when the owned payment is already `paid` (including after webhook activation), without calling Paystack again or recording a duplicate verification audit entry.
- Pending-payment verification still requires Paystack success and the exact amount/currency. `activateInitialSubscriptionPayment()` serialises concurrent webhook/browser activations with `SELECT ... FOR UPDATE` inside its existing transaction. A Paystack outage returns HTTP 502 with a retry-oriented customer message; unexpected failures retain their logged error IDs.
- `charge.success` reconciliation now skips an already-paid reference rather than entering renewal handling. Only confirmed exact-plan successful recurring payments may enter the unknown-reference reconciliation path. Signed webhook delivery hashes are row-locked so already-processed duplicates are acknowledged and failed events can be retried safely; previously successful events cannot be marked failed on a racing retry.
- Added `tests/subscription_payment_task1_unit.php` (amount, currency, gateway-status and idempotency safeguards) and `docs/PAYMENT-VERIFY-TASK1.md` for test and live-verification instructions.
- Offline unit and source-check suites passed. Real Paystack webhook delivery, MySQL transaction concurrency, and SMTP notifications require staging/production verification; nothing here claims live tests were run.

## 2026-11-14 — Payments/onboarding brief · Task 2: Server-owned onboarding resume
- `includes/organizationOnboardingService.php`: reused the existing `onboarding_progress` fields and added an explicit `furthest_completed_step` and `next_step` to the onboarding state. The first incomplete required step is selected from saved server markers; the optional bank account does not block final review. Completed workspaces have no resume step. Subscription-locked sessions do not bypass the existing access guard.
- `tests/onboarding_resume_unit.php`: offline tests for new, partially completed, completed, and out-of-order progress. No schema changes, sessions, permissions, money calculations, or previous migrations were modified.


## 2026-11-14 — Task 3: pending/failed checkout management

- Added portable idempotent migration storing Paystack authorization URL, access code, checkout expiry, verification attempts, closure reason and actor-scoped rate-limit attempts.
- Added per-organisation mutex, provider-first re-verification, safe resumable checkout, cancellation, status endpoints and scheduled pending-payment reconciliation.
- Added platform billing payment review and verification routes; harden delayed failed webhook behaviour for previously paid subscriptions.
- Corrected the access-state query so pending subscriptions are not represented as current. Existing activation, strict amount/currency verification and signed-webhook guards remain.
- Offline tests/documentation in `tests/subscription_pending_checkout_task3_unit.php` and `docs/SUBSCRIPTION-PAYMENTS-TASK3.md`.

### 2026-11-14 — Checkout recovery and late-charge review (follow-up)

- Recognise Paystack's definitive verify 400/404 `Transaction reference not found` as `not_created`; keep 5xx/timeouts and ambiguous errors pending. All retry/check/cancel, platform reverify and cron paths share this classification.
- Prevent reactivation of cancelled superseded checkouts when another subscription is active. Preserve the paid transaction and provider evidence, create an audited `needs_review` case, and send a deduplicated platform billing alert.
- Add portable idempotent `20261114_subscription_duplicate_payment_review.sql` and platform billing actions for expired staff-reviewed closures, refunds recorded after Paystack processing, pro-rata credits and documented dismissals.
- Isolate subscription checkout service with a stub-capable internal gateway seam; add a CLI database-backed integration harness and offline regression tests. No production credentials or behaviour toggles introduced.

## 2026-12-01 — VAPT Step 3: API web-root lockdown and cache security

- VAPT-08 / VAPT-12 / T2: Apache exact public-file allow-list, private path 404s, no directory indexing/MultiViews, Authorization forwarding, fail-closed authz fallback, security headers on ordinary/error responses and no-store for all API responses. Nested logo files remain private; authenticated logo delivery remains intact.
- VAPT T2: guarded all route PHP files with the controller marker, completed/normalised CLI guards in scripts and tests, suppressed public PHP diagnostics at startup/runtime, and redacted selected unexpected 5xx exception messages. Updated read-only QA gate for the dotfile denial rule. Existing route mappings and financial/authentication logic retained.
- VAPT-15: API security.txt with hostname-root canonical URL and expiry 2027-12-01; added dedicated host-root header fragment and deployment/relocation instructions in `docs/DEPLOYMENT-SECURITY.md`.
- Verification: 23 PHP unit suites (223 new exposure assertions), two JavaScript unit suites, PHP lint, 169 Apache and 169 independent PHP guard HTTP checks, plus 42 supplemental local HTTP checks. One early Apache rejection had no per-directory headers; Server banner removal needs host support. Full Composer/DB/Paystack/Google/NRS and live cPanel testing were not possible. No migration or dependency change.

## 2026-12-01 — VAPT Step 4 (VAPT-05 / VAPT-06): application resilience

- Added `includes/rateLimiter.php` and `migrations/20261201_vapt_rate_limit_buckets.sql`: shared, atomic fixed-minute counters, capped counts, indexed bounded cleanup, hashed bucket identifiers, 429 with Retry-After, and explicit 503 on limiter storage failure. Apply migration BEFORE code deployment. Existing login-attempt and OAuth issuance throttles remain.
- `index.php`, `includes/requestProtection.php`, `includes/security.php`: CORS/transport and known-method routing first, 1 MiB length/stream guard, verified Paystack signature before database connection, per-IP ceilings before dispatch; exact original raw request bytes reused by webhook and platform JSON readers. Existing multipart logo file limit remains 2 MiB. Retry-After is exposed to permitted CORS clients.
- Verified session/user and ERP client IDs are charged in their existing middleware/token flows; IP resolution now trusts only configured CIDRs and the selected sanitized proxy header. Existing MFA IP binding, login throttling, session and activity audit logging all use the same resolution. Default direct-IP operation is safe without new environment configuration.
- Added offline rate-limit/request/proxy tests and optional disposable-database integration test; all existing PHP unit and JS unit suites passed locally. Database engine/concurrency and real service integrations remain untested in this runtime (no mysqli or database server). See `docs/VAPT-STEP4.md` for configuration, migration, staged deployment and rollback. Infrastructure VAPT-05/06 remain separately tracked; this is not a DDoS/WAF replacement.


## 2026-12-01 — VAPT Step 5: private environments and retest verification (VAPT-10, T7)

- VAPT-10: reject local/dev/development HTTP requests unless direct loopback peer, loopback listener when provided, local Host and no forwarded headers. Generic JSON 503 before OPTIONS, DB and route dispatch; add noindex/no-follow for non-production responses; existing transport/CORS, rate limiting, session, MFA/CSRF and webhook protections retained. CLI jobs unchanged. Bind local server to loopback; no reverse proxy/tunnel in dev mode.
- VAPT-08: add production-only 308 HTTPS redirects at API application directory and dedicated hostname-root example; preserve local HTTP and private file 404 rules. Merge updated host-root fragment after confirming origin TLS, avoiding duplicates. VAPT-10 staging TLS-only Basic Auth/noindex overlay and environment guide include ERP/CORS incompatibility and private network alternative. VAPT T7 evidence and manual checks in `docs/VAPT-REMEDIATION.md`.
- Validation: 25 PHP unit suites (38 new environment assertions), 220 PHP files linted, two existing JS suites passed. Local Apache status/header fixtures (91 assertions across batch) exercised redirects, guards before preflight and staging access. No new migrations, dependencies or business changes. Real DB/concurrency, production PHP-FPM/LiteSpeed, providers and live retest not verified.

## 2026-12-10 — NRS v1.1 contract remediation (partial)
- Corrected NRS wire invoice types and tax categories; expanded optional reference/party mapping and published schema/fixtures.
- Fixed documented confirmation shape and validation success statuses; tightened decoded-IV handling and reference data key normalization.
- Removed CSID as a production evidence display prerequisite. Existing NRS transport and activation gates remain in force. New ERP write endpoints and inbound webhook are outstanding.

## 2026-12-10 — Technical Capabilities part 2

- Added tenant-scoped ERP SI source registry, idempotent writes, prepared downloads, scopes and gated sandbox workers; protected inbound APP event storage.
- Updated sample fixtures and corrected historical test paths. Database integration and migration repeatability require local verification.

## 2026-12-10 — Technical Capabilities Part 3

- Corrected CLI-only guards in ERP SI test runners; refreshed 12 source fixtures and documentation-only HS codes; optional credit-note payment status omitted when unavailable.

## 2026-12-16 — SI-only sandbox onboarding evidence

- Retired the NRS exchange/APP integration role and inbound receiver; existing `nrs_app_webhook_events` table and historical migration remain unused, not dropped.
- Added supplier-bound sandbox evidence capture, export, publication and release checks; production remains disabled. Public fictional samples retired; actual confirmed sandbox documents must be generated locally.

## 2026-12-16 — Update 007 consolidated review
- Fixed native signing QR bundle preservation; added accepted ERP sandbox payment history, preflight and worker exit safeguards.
- Hardened evidence reader, renderer pre-publication QR check, live document scan and platform form validation.
- Published the current SI-only implementation timeline v1.2; retired stale flow diagrams. Actual sandbox verification remains pending.

### 2026-12-16 — Update 007: reference-data sync recovery
- Accept documented decimal VAT exemption codes, preserve multiple exemption provisions under the same code and accept documented tariff spelling variants. Keep strict validation and atomic replacement.
- Keep the documented payment_means endpoint first; try the fixed payment-means GET only after HTTP 404/405. No authentication fallback or production changes.
- Report safe catalogue-specific HTTP/validation diagnostics without exposing response bodies, credentials or database errors. No migration. Actual sandbox re-sync pending.

### 2026-12-16 — Update 007: HS product catalogue import recovery
- Keep the documented `GET /api/v1/invoice/resources/hs-codes` path, `hscode` mapping and string code formatting. Accept identical repeated HS entries without inventing descriptions; reject conflicting entries.
- Permit up to 8 MiB for the fixed HS GET only; enforce bounded response streaming including chunked transfers. All other response limits remain 2 MiB; existing credentials, approved origin, TLS, redirect restrictions, request body cap and sandbox gates unchanged.
- Check database packet capacity before cache writes; report redacted storage/audit errors and distinguish an unsuccessful overview refresh from an unsuccessful import. Atomic catalogue replacement remains in place. No migration. Actual NRS and database testing pending locally.

### 2026-12-16 — Sandbox IRN validation correction
- Map the invoice-number segment of the existing IRN to `invoice_reference` for NRS IRN validation; do not send `invoice_number` to that endpoint. The full validate/sign payloads remain unchanged.
- Add explicit one-time CLI requeue for a rejected first-stage HTTP 400, after operator reconciliation; preserve the original payload, IRN and event history. No sign retries, production transport or migration.

### 2026-12-16 — NRS sandbox optional due-date confirmation
- Accept the observed NRS HTTP 200 confirm response with an empty optional `due_date`; continue rejecting invalid nonempty dates and missing mandatory confirmation fields.
- Add explicit one-time CLI-only `--retry-confirm` for ERP documents in `confirm_review` with original accepted signing evidence and an HTTP 200 confirmation review. Preserve signed bytes, QR, signing timestamp and audit history; never replay sign. Existing sandbox gates remain in force.

### 2026-12-16 — Corrected sandbox specimen seed planning
- Accept two distinct B2B buyers while retaining the legacy single-buyer input; assign both adjustment notes to the first B2B buyer and the first new invoice IRN.
- Add optional `--start-sequence` for a fresh six-document range; default numbering stays unchanged. Reject incomplete buyer identities and malformed Nigerian postal codes in two-buyer mode. No existing signed record is edited or deleted, no new transport or migration.
- Offline seed-planning tests and PHP syntax checks only; actual local database dry run, buyer approval and any subsequent sandbox submissions require operator verification.


## 2026-12-23 — DigitalInvoice Update 009

- Require customer party for every invoice kind in UBL adapter and ERP SI v1.4 schema; reject missing mandatory fields with 422, strengthen B2C readiness checks, preserve historic signed bytes and database. No migration.
