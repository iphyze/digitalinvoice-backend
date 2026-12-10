<?php

declare(strict_types=1);

/** Authenticated, dated sandbox snapshots only. Documentation examples/manual lists never qualify. */
function nrsOfficialCatalogueSets(array $resources, bool $allowDocumentation = false): array
{
    $sets = [];
    foreach ($resources as $resource) {
        if (!is_array($resource['payload'] ?? null)) continue;
        if (!(($resource['status'] ?? '') === 'synced' && !empty($resource['synced_at'])) && !($allowDocumentation && ($resource['status'] ?? '') === 'documentation_example')) continue;
        $key = (string) ($resource['key'] ?? '');
        foreach ($resource['payload'] as $item) {
            $code = strtoupper(trim((string) ($item['code'] ?? '')));
            if ($code !== '' && ($item['active'] ?? true)) $sets[$key][$code] = $item;
        }
    }
    return $sets;
}

/** Use the authoritative code label rather than guessing a category from an item name. */
function nrsEnrichLocalUbl(array $local, array $resources): array
{
    $sets = nrsOfficialCatalogueSets($resources);
    foreach ($local['items'] ?? [] as $i => $item) {
        $kind = $item['item_type'] ?? '';
        $list = $kind === 'goods' ? 'hs_codes' : ($kind === 'service' ? 'service_codes' : '');
        $entry = $sets[$list][strtoupper((string) ($item['classification_code'] ?? ''))] ?? null;
        if ($entry) {
            $local['items'][$i]['classification_code'] = $entry['code'];
            $label = trim((string) ($entry['label'] ?? $entry['description'] ?? ''));
            if ($label !== '' && $label !== $entry['code']) $local['items'][$i][$kind === 'goods' ? 'product_category' : 'service_category'] = $label;
        }
        $code = function_exists('firsUblTaxCode') ? firsUblTaxCode($item) : ($item['tax_code'] ?? '');
        $tax = $sets['tax_categories'][strtoupper((string) $code)] ?? null;
        if ($tax) $local['items'][$i]['tax_code'] = $tax['code'];
    }
    return $local;
}

function nrsOfficialCodePreflight(array $ubl, array $resources, array $local = [], bool $allowDocumentation = false): array
{
    $sets = nrsOfficialCatalogueSets($resources, $allowDocumentation);
    $issues = [];
    $issue = static function (string $field, string $reason) use (&$issues): void { $issues[] = compact('field','reason'); };
    $check = static function (string $list, mixed $code, string $field) use ($sets, $issue): ?array {
        $text = strtoupper(trim((string) ($code ?? '')));
        if (!isset($sets[$list])) { $issue($field, "Synchronise the official {$list} list in Platform → FIRS/MBS."); return null; }
        if ($text === '' || !isset($sets[$list][$text])) { $issue($field, "Select a value present in the authenticated {$list} catalogue."); return null; }
        return $sets[$list][$text];
    };
    $check('invoice_types', $ubl['invoice_type_code'] ?? null, 'invoice_type_code');
    foreach (['document_currency_code','tax_currency_code'] as $key) $check('currencies', $ubl[$key] ?? null, $key);
    foreach ($ubl['payment_means'] ?? [] as $i => $row) $check('payment_means', $row['payment_means_code'] ?? null, "payment_means.$i.payment_means_code");
    if ($local && !empty($local['firs_metadata']['payment_means_code']) && empty($ubl['payment_means'])) $issue('payment_means', 'Selected local payment means has no official mapping. Correct it in invoice payment details.');
    foreach (['accounting_supplier_party','accounting_customer_party','payee_party','bill_party','ship_party','tax_representative_party'] as $partyName) {
        if (!isset($ubl[$partyName]) && $partyName === 'accounting_customer_party' && ($ubl['invoice_kind'] ?? '') === 'B2C') continue;
        if (!isset($ubl[$partyName]) && !in_array($partyName,['accounting_supplier_party','accounting_customer_party'],true)) continue;
        $address = $ubl[$partyName]['postal_address'] ?? [];
        $path = "$partyName.postal_address";
        $check('countries', $address['country'] ?? null, "$path.country");
        $check('states', $address['state'] ?? null, "$path.state");
        $lga = $check('lgas', $address['lga'] ?? null, "$path.lga");
        if ($lga && (!isset($lga['state_code']) || strcasecmp($lga['state_code'], (string) ($address['state'] ?? '')) !== 0)) $issue("$path.lga", 'LGA must belong to the selected state; re-sync older LGA snapshots if state metadata is absent.');
    }
    foreach ($ubl['invoice_line'] ?? [] as $i => $line) {
        $path = "invoice_line.$i";
        $check('quantity_codes', $line['price']['price_unit'] ?? null, "$path.price.price_unit");
        if (isset($line['hsn_code'])) { $entry = $check('hs_codes', $line['hsn_code'], "$path.hsn_code"); $field = 'product_category'; }
        elseif (isset($line['isic_code'])) { $entry = $check('service_codes', $line['isic_code'], "$path.isic_code"); $field = 'service_category'; }
        else { $issue("$path.classification", 'Select an official goods or services code in Catalogue.'); $entry = null; $field = ''; }
        if ($entry && ($line[$field] ?? '') !== ($entry['label'] ?? $entry['description'] ?? '')) $issue("$path.$field", 'Classification category must match the authenticated resource label.');
        $source = $local['items'][$i] ?? [];
        if (($source['tax_treatment'] ?? '') === 'exempt' || strcasecmp((string) ($source['tax_code'] ?? ''), 'EXEMPTED') === 0) {
            $exemption = $source['vat_exemption_code'] ?? $local['firs_metadata']['tax_exemption_code'] ?? null;
            $check('vat_exemptions', $exemption, "$path.vat_exemption_code");
            if (isset($line['hsn_code']) && (string) $exemption !== (string) $line['hsn_code']) $issue("$path.vat_exemption_code", 'VAT-exemption HS code must match the goods classification.');
        }
    }
    foreach ($ubl['tax_total'] ?? [] as $i => $group) foreach ($group['tax_subtotal'] ?? [] as $j => $tax) {
        $path = "tax_total.$i.tax_subtotal.$j.tax_category.id";
        $check('tax_categories', $tax['tax_category']['id'] ?? null, $path);
    }
    return ['passed' => !$issues, 'official_catalogues_checked' => $allowDocumentation ? array_keys(nrsOfficialCatalogueSets($resources)) : array_keys($sets), 'issues' => $issues, 'scope' => 'Local code-list comparison only; NRS remote validation remains authoritative.'];
}
