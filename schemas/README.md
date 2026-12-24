# NRS invoice implementation profile

The v1.1 local JSON Schema and field mapping represent the adapter implementation reviewed on 2026-12-08, not a certified or exported NRS schema. Run `php tests/nrs_ubl_unit.php` and `python tests/nrs_ubl_jsonschema.py` to regenerate and validate all eight fixtures. The reference examples are a non-exhaustive public documentation sample; never import them as authenticated `synced` data. NRS sandbox access, complete nested field contracts and code lists remain outstanding. Business and Service IDs in fixtures are fictional.

Update 009 (2026-12-23): `nrs-ubl-v1.4.schema.json` is the active ERP schema; the old v1.2 filename is a strict compatibility copy. Customer party and its structured address are mandatory for every invoice kind. The local authorised publication workflow fills the schema examples and mapping from the pinned signed B2B specimen. Historical signed invoices are not regenerated.
