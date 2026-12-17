# DigitalInvoice: SI-only sandbox onboarding evidence

**16 December 2026 · Windows/XAMPP + PowerShell**

This workflow is for Teecoms signing its own test invoices in the taxpayer dashboard. It is not a third-party integrator authorisation, production clearance, or MBS360 verification. Use an isolated local database with an active, onboarded Teecoms test workspace, not a copy containing customer records. Keep all key material local; do not paste it into chat, email, source code, support tickets or screenshots. Use the approved portal test host only. Stop on any failed operation.

## 1. Prepare the local environment

Arrange the project folders as siblings `backend`, `admin`, `frontend` (rename `website` to `frontend` if necessary). Merge the patch; apply `REMOVE-FILES.txt` to local and deployed public files before any new publication. Back up the database and apply `backend/migrations/20261216_nrs_evidence_profile.sql` in phpMyAdmin on the isolated test database; the earlier lifecycle and ERP SI ingress migrations must already exist. Test the new migration twice on a disposable database. Keep existing field-encryption key configured and backed up securely; changing it makes stored evidence unreadable.

Open PowerShell at the common project parent. Ensure XAMPP PHP supports mysqli, curl, openssl, mbstring and the existing Composer dependencies. Install existing dependencies with `composer install` in backend and `npm ci` in admin and frontend. Install Python packages locally (WeasyPrint also requires its Windows runtime libraries; verify `python -m weasyprint --info` before publication):

```powershell
python -m pip install pymupdf opencv-python numpy reportlab pillow mistune weasyprint
$php = 'C:\xampp\php\php.exe'
& $php -v
```

Edit the existing private backend `.env` (do not replace other settings). These are names and placeholders, not credential values:

```dotenv
APP_ENV=local
NRS_SANDBOX_HTTP_ENABLED=1
NRS_SANDBOX_BASE_URL=<Base URL from TEST MODE>
NRS_SECRET_HEADER=x-api-secret
NRS_SANDBOX_LIFECYCLE_ENABLED=1
NRS_SANDBOX_CONTRACT_REVIEWED=1
NRS_SANDBOX_ORGANIZATION_ID=<numeric local test organisation ID>
NRS_SANDBOX_BUSINESS_ID=<Business ID from TEST MODE>
NRS_SANDBOX_EVIDENCE_MODE=1
ERP_INTEGRATIONS_ENABLED=1
NRS_ERP_SANDBOX_WORKER_ENABLED=1
```

Only set contract reviewed after the authorised operator has confirmed the applicable NRS contracts. Keep production/live settings off. The HTTP gate requires the saved and environment base URLs to match, HTTPS port 443, sandbox status and credentials; lifecycle gate additionally restricts the environment, organisation, Business ID and reviewed contract. Evidence mode restricts the supplier and crypto key; the ERP gate requires an active, onboarded subscription and authorised scoped client. All gates must pass independently.

## 2. Copy portal settings — TEST MODE first

On the NRS taxpayer dashboard, **turn TEST MODE on before copying any value**. Navigate to **My Account → API Integration**. In DigitalInvoice **Platform → FIRS/MBS** select Sandbox, internal status Sandbox ready, and enable sandbox testing. Enter Base URL, API Key, Client secret, Entity ID and the exact IRN Template. The parsed Service ID is the middle eight alphanumeric characters. Copy Business ID into the organisation and QR bundle fields. Report Base URL and ERP Name are not needed. Leave merchant/integrator ID blank unless actually issued.

In the taxpayer account, use **My Account → System Integrators → Generate cryptographic key** (if necessary) or **My Account → API Integration → Manage Cryptographic Keys**, with TEST MODE on. Do not authorise an external integrator via the System Integrators or Access Points tabs. Download the taxpayer's own crypto file locally. Paste its JSON into the masked sandbox key-file field; enter its Business ID separately. Save and confirm the masked public-key and certificate fingerprints and Business ID. The production key fields are not needed. Both known documentation certificate digests are refused. The public encryption key may match the documentation only for a distinct certificate in the sandbox bound to the configured NRS_SANDBOX_BUSINESS_ID. A distinct certificate is not proof of ownership; use only the downloaded portal bundle and verify the QR with NRS before submission. Production retains the public-key restriction. Do not reuse live keys. Verify the saved settings with **Test sandbox connection** before proceeding. Clear clipboard and store/delete the downloaded key according to internal policy. No key-file content is needed by the renderer.

## 3. Synchronise official resources

In Platform → FIRS/MBS → Local NRS resource catalogues, use **Sync NRS** for invoice types, payment means, currencies, tax categories, quantity codes, countries, states, LGAs, service codes, HS codes and VAT exemptions. Require authenticated sync status, not a manual catalogue or documentation example. Find a suitable IT service code and its exact official label and a suitable unit code in the synced lists. Do not guess them. The seed command verifies membership and IT classification before creating records.

## 4. Configure Teecoms supplier profile

In the authorised local test organisation settings, enter the exact registered name `Teecoms Integrated Solutions Limited`, real supplier TIN, business email, international telephone, registered address, country, postal zone, official state and LGA codes, and portal Business ID and Service ID. Complete organisation onboarding. Create an ERP client in the same test workspace with `invoices.write` and `credit_notes.write`; no client secret is needed by the seed. From local phpMyAdmin identify its numeric ID (read-only query against `erp_oauth_clients`, selecting `id`, `organization_id`, `allowed_scopes`, `is_active`, not secret columns). Then from parent folder:

```powershell
& $php backend/scripts/nrs-configure-evidence-profile.php --apply
if ($LASTEXITCODE) { throw 'Profile setup failed' }
```

The command copies the non-secret Entity ID from the platform console to the dedicated organisation profile, marks that specific authorised test workspace sandbox, and refuses an existing production profile. It performs no network request.

## 5. Seed the six scenarios (dry run first)

Prepare a local buyer JSON file outside the repository (never include credentials). It contains `b2b` and `b2g` objects with `party_name`, `tin`, `email`, optional `telephone`, and `postal_address` containing `street_name`, `city_name`, `postal_zone`, `state`, `lga`, `country`. Use distinct fictional test buyers or NRS-approved test buyer records. Do not copy real third-party data without authorisation. B2C is anonymous. If the sandbox rejects a buyer, stop; obtain an approved test identity instead of guessing another TIN.

```powershell
$clientId = Read-Host 'Numeric local ERP client ID'
$serviceCode = Read-Host 'Synced IT service code'
$unitCode = Read-Host 'Synced quantity code'
$buyerFile = Read-Host 'Absolute private buyer JSON path'
$date = Get-Date -Format yyyy-MM-dd
$seedArgs = @("--client=$clientId", "--date=$date", "--service-code=$serviceCode", "--unit-code=$unitCode", "--buyer-file=$buyerFile")
& $php backend/scripts/nrs-seed-sandbox-evidence.php @seedArgs
if ($LASTEXITCODE) { throw 'Dry run failed' }
& $php backend/scripts/nrs-seed-sandbox-evidence.php @seedArgs --apply
if ($LASTEXITCODE) { throw 'Seed failed' }
```

Keep the same date and input on retry. The six records are B2B service, B2B multi-line discount, B2C, B2G, credit note, debit note in this order. Their alphanumeric numbers are `TIS` + date digits + sequence 001–006. The notes reference the first B2B invoice. They use the separate ERP SI registry, not the native ledger. The command prints the local `si_...` IDs and IRNs. Save the six IDs locally; they are not credentials. Re-running the same seed preserves IDs; changed inputs with the same key are rejected.

## 6. Sign and confirm in sandbox

```powershell
$ids = 1..6 | ForEach-Object { Read-Host "Local si_ ID for scenario $_ (seed order)" }
$docs = @($ids | ForEach-Object { "--document=erp:$_" })
& $php backend/scripts/nrs-sandbox-walkthrough.php --run @docs
if ($LASTEXITCODE) { throw 'Stop: reconcile sandbox operation before retry' }
```

Each document advances IRN validation → invoice validation → sign → confirm. The sign claim is durable before transmission; no automatic resending on ambiguity. The encrypted evidence stores exactly the JSON bytes sent, digest, NRS sign/confirm response, QR generated after documented sign success from the same IRN and taxpayer bundle, and public-key and certificate fingerprints. Confirmed documents are skipped on rerun. For an optional download, run `& $php backend/scripts/erpSiSandboxWorker.php advance <numeric-organisation-id> $ids[0]` after confirmation; verify the resulting downloaded state and decrypted identity. Payment update testing is optional and not part of these six required documents. If testing payments, grant `payments.write` to the originating ERP client and use only the confirmed first commercial invoice. Do not edit signed payloads. Run these optional commands in order, stopping on any nonzero exit or review state. The record command is idempotent per status; do not replay ambiguous outbound calls. The export includes accepted response history only.

```powershell
$orgId = Read-Host "Numeric local test organisation ID"
& $php backend/scripts/erpSiSandboxWorker.php record-payment $orgId $ids[0] PARTIAL 5000
if ($LASTEXITCODE) { throw "Stop: payment record failed" }
& $php backend/scripts/erpSiSandboxWorker.php payment $orgId $ids[0]
if ($LASTEXITCODE) { throw "Stop: reconcile payment update" }
& $php backend/scripts/erpSiSandboxWorker.php record-payment $orgId $ids[0] PAID
if ($LASTEXITCODE) { throw "Stop: payment record failed" }
& $php backend/scripts/erpSiSandboxWorker.php payment $orgId $ids[0]
if ($LASTEXITCODE) { throw "Stop: reconcile payment update" }
```

Return to **Signed Invoices** in the NRS taxpayer dashboard, still with **TEST MODE on**. Check all six IRNs, supplier and dates. Take a screenshot of the signed list as independent evidence, avoiding any API Integration screen, secrets or unrelated records.

## 7. Export evidence locally

```powershell
$evidence = Join-Path $env:USERPROFILE ('DigitalInvoice-NRS-evidence-' + (Get-Date -Format yyyyMMdd-HHmmss))
& $php backend/scripts/nrs-export-sandbox-evidence.php "--out=$evidence" @docs
if ($LASTEXITCODE) { throw 'Export failed' }
```

Use a new directory. The exporter refuses unconfirmed documents, mismatched suppliers, invalid digests, retired keys or wrong QR identity. It exports exact signed bytes, allowlisted response data, public QR payload, fingerprint, hashes, a manifest and synced public resource labels. It does not export keys, certificate plaintext or request headers. Review that only intended test buyer and supplier data are present. A screenshot of Signed Invoices may be added to a **separate reviewer copy**; keep the machine-readable evidence folder unchanged.

## 8. Render using the existing app PDF renderer

```powershell
Push-Location admin
npm ci
node scripts/render-nrs-specimens.mjs "--evidence=$evidence"
if ($LASTEXITCODE) { throw 'Renderer failed' }
node --test tests/*.test.mjs
npm run build
Pop-Location
```

The renderer uses the signed bytes and QR data only. PyMuPDF provides 200 dpi PNGs without Poppler; `--no-png` is supported. Inspect all six PDFs for supplier, IRN, amounts, date, QR and sandbox footer. Never add a CSID or production clearance statement.

## 9. Publish, build and verify

```powershell
Push-Location frontend
npm ci
node scripts/publish-nrs-sandbox-evidence.mjs "--evidence=$evidence"
if ($LASTEXITCODE) { throw 'Publication failed' }
python scripts/verify-nrs-qr-specimens.py
if ($LASTEXITCODE) { throw 'QR verification failed' }
node scripts/verify-nrs-payloads.mjs
if ($LASTEXITCODE) { throw 'Payload verification failed' }
node --test tests/*.test.mjs
if ($LASTEXITCODE) { throw 'Website tests failed' }
node scripts/verify-nrs-resubmission.mjs --nrs
if ($LASTEXITCODE) { throw 'Source release gate failed' }
npm run build
if ($LASTEXITCODE) { throw 'Build failed' }
node scripts/verify-docs-release.mjs local --nrs
if ($LASTEXITCODE) { throw 'Built release gate failed' }
Pop-Location
```

Publication writes version 1.3 exact signed JSON, evidence, schema and mapping examples, gallery and API PDF v1.4. It rejects replacing an existing evidence publication; use a clean release checkout for another batch. The strict gate checks IRNs in public text/PDFs, payload equality and supplier, asset hashes and QR decoding. Local checks cannot independently verify NRS responses or decrypt NRS-owned keys; Signed Invoices and regulator checks provide external confirmation.

## 10. Deploy and reviewer package

Only after all checks pass, deploy the verified frontend build, including retired-file removal and redirects. Do not deploy the local backend `.env`, database, raw private buyer file, or the key file. Keep production disabled. Run `node scripts/verify-docs-release.mjs live https://teecomsintegratedsolutions.ng --nrs` and verify the public downloads. Upload the schema v1.3, populated signed JSON, rendered PDFs, API guide v1.4, architecture v1.2, timeline v1.2 and project review v1.2 to the appropriate NRS fields. For additional reviewer evidence send only the reviewed redacted evidence bundle and the separate signed-list screenshot if requested; never send credentials, headers or certificate plaintext.

| Issue | Safe next action |
| --- | --- |
| 401 or 403 | Check TEST MODE, exact base URL and secret header, credential configuration and gates; never try live credentials. |
| Validation error | Read redacted NRS error in the walkthrough. Correct authorised test data or resource mapping; stop until resolved. |
| Duplicate IRN or uncertain sign | Check Signed Invoices and persisted state. Do not replay signing; reconcile with NRS. A new test invoice requires explicit approval and new number. |
| Key rejected | Confirm the key belongs to Teecoms in TEST MODE and Business ID matches; if the certificate itself matches the documentation, stop and ask NRS to verify or reissue the taxpayer bundle. Never substitute a made-up certificate. |
| QR does not decode | Check manifest and rendering. Regenerate only from stored accepted evidence; never replace the QR with a generated placeholder. |
| Gate fails because evidence is absent | Expected before actual sign/confirm. Do not bypass the gate or publish incomplete files. |
