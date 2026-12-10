<?php

declare(strict_types=1);

/**
 * NRS MBS UBL-style JSON *offline* adapter; never makes a network request.
 * Fields are based on the NRS invoice schema v1.1 (2026) and the supplied
 * Technical Description. Codes are NOT invented if authoritative resource
 * catalogue values have not been provisioned.
 */
function firsUblMinor(mixed $amount): int
{
    $text = trim((string) ($amount ?? '0'));
    if (!preg_match('/^-?\d{1,15}(?:\.\d{1,2})?$/', $text)) {
        throw new InvalidArgumentException('Amount must be decimal with no more than two fractional digits.');
    }
    $negative = str_starts_with($text, '-');
    $parts = explode('.', ltrim($text, '-'), 2);
    $minor = (int) $parts[0] * 100 + (int) str_pad($parts[1] ?? '', 2, '0');
    return $negative ? -$minor : $minor;
}

function firsUblNumber(int $minor): float
{
    return (float) number_format($minor / 100, 2, '.', '');
}

function firsUblOptional(mixed $text): ?string
{
    $value = trim((string) ($text ?? ''));
    return $value === '' ? null : $value;
}

/** Omit unavailable data; zero, false and numeric values remain intact. */
function firsUblPrune(array $value): array
{
    $list = array_is_list($value);
    foreach ($value as $key => $entry) {
        if (is_array($entry)) $entry = firsUblPrune($entry);
        if ($entry === null || $entry === '' || $entry === []) unset($value[$key]);
        else $value[$key] = $entry;
    }
    return $list ? array_values($value) : $value;
}

function firsUblPhone(mixed $phone, string $country): ?string
{
    $value = firsUblOptional($phone);
    if ($value === null) return null;
    $value = preg_replace('/[\s().-]+/', '', $value);
    if (str_starts_with($value, '00')) $value = '+' . substr($value, 2);
    if ($country === 'NG' && preg_match('/^0[0-9]{10}$/D', $value)) $value = '+234' . substr($value, 1);
    if ($country === 'NG' && preg_match('/^234[0-9]{10}$/D', $value)) $value = '+' . $value;
    return $value; // invalid supplied data is rejected in preflight, never hidden
}

function firsUblParty(array $party): array
{
    $address = $party['postal_address'] ?? [];
    $country = strtoupper(trim((string) ($address['country'] ?? $party['country_code'] ?? '')));
    return [
        'party_name' => firsUblOptional($party['name'] ?? null),
        'tin' => firsUblOptional($party['tin'] ?? null),
        'email' => firsUblOptional($party['email'] ?? null),
        'telephone' => firsUblPhone($party['phone'] ?? null, $country),
        'business_description' => firsUblOptional($party['business_description'] ?? null),
        'postal_address' => [
            'street_name' => firsUblOptional($address['street_name'] ?? $party['address'] ?? null),
            'city_name' => firsUblOptional($address['city_name'] ?? null),
            'postal_zone' => firsUblOptional($address['postal_zone'] ?? null),
            'lga' => firsUblOptional($address['lga'] ?? null),
            'state' => firsUblOptional($address['state'] ?? null),
            'country' => firsUblOptional($country),
        ],
    ];
}

function firsUblInvoiceType(string $local, bool $creditNote): ?string
{
    if ($creditNote) return '380'; // NRS v1.1 resource code, not generic UBL code
    if (preg_match('/^\d{3}$/D', $local)) return $local; // Explicit NRS resource code
    return [
        'commercial_invoice' => '381', // NRS v1.1 Commercial Invoice
        'credit_invoice' => '380',
        'debit_note' => '384',
    ][$local] ?? null;
}

function firsUblPaymentCode(string $local): ?string
{
    if (preg_match('/^(?:[0-9]{1,3}|ZZZ)$/D', $local)) return $local;
    return [
        'cash' => '10', 'cheque' => '20', 'card' => '48', 'credit_transfer' => '30',
        'direct_transfer' => '30', 'bank_transfer' => '30',
    ][$local] ?? null; // other codes must be populated from official resources
}

function firsUblTaxCode(array $line): ?string
{
    $explicit = trim((string) ($line['tax_code'] ?? ''));
    // Local placeholder enum names are not automatically NRS codes.
    if ($explicit !== '' && !in_array(strtoupper($explicit), ['VAT_STANDARD', 'VAT_ZERO', 'VAT_EXEMPT', 'NON_TAXABLE'], true)) {
        return strtoupper($explicit);
    }
    return ($line['tax_treatment'] ?? '') === 'standard' ? 'STANDARD_VAT' : null;
}

/** Build the invoice/credit-note NRS JSON from an immutable local snapshot. */
function firsUblPayload(array $local, array $context = []): array
{
    $credit = ($context['document_kind'] ?? 'invoice') === 'credit_note';
    $metadata = $local['firs_metadata'] ?? [];
    $total = $local['amounts'] ?? [];
    $kind = strtoupper((string) ($metadata['transaction_type'] ?? '')); 
    $invoiceLines = [];
    $taxBuckets = [];
    $lineExtensionMinor = 0;
    $invoiceDiscountMinor = firsUblMinor($total['invoice_discount_amount'] ?? '0');

    foreach (($local['items'] ?? []) as $index => $line) {
        $gross = firsUblMinor($line['gross_amount'] ?? '0');
        $discount = firsUblMinor($line['discount_amount'] ?? '0');
        $extension = $gross - $discount; // invoice-level discount is separate allowance_charge
        $lineExtensionMinor += $extension;
        $taxable = firsUblMinor($line['taxable_amount'] ?? '0');
        $tax = firsUblMinor($line['tax_amount'] ?? '0');
        $percent = number_format((float) ($line['tax_rate_percent'] ?? '0'), 4, '.', '');
        $taxCode = firsUblTaxCode($line);
        $key = ($taxCode ?? '') . ':' . $percent;
        if (!array_key_exists($key, $taxBuckets)) {
            $taxBuckets[$key] = ['taxable' => 0, 'tax' => 0, 'code' => $taxCode, 'percent' => (float) $percent];
        }
        $taxBuckets[$key]['taxable'] += $taxable;
        $taxBuckets[$key]['tax'] += $tax;

        $itemType = (string) ($line['item_type'] ?? '');
        $code = firsUblOptional($line['classification_code'] ?? null);
        $lineData = [
            'invoiced_quantity' => (float) ($line['quantity'] ?? '0'),
            'line_extension_amount' => firsUblNumber($extension),
            'discount_amount' => firsUblNumber($discount),
            'discount_rate' => $gross > 0 ? round($discount * 100 / $gross, 2) : 0.0,
            'fee_rate' => 0.0,
            'fee_amount' => 0.0,
            'item' => [
                'name' => firsUblOptional($line['name'] ?? null),
                'description' => firsUblOptional($line['description'] ?? null),
                'sellers_item_identification' => firsUblOptional($line['item_code'] ?? null),
            ],
            'price' => [
                'price_amount' => firsUblNumber(firsUblMinor($line['unit_price'] ?? '0')),
                'base_quantity' => 1,
                'price_unit' => firsUblOptional($line['unit_code'] ?? null),
            ],
        ];
        // Classification is deliberately absent if its official source/type is unknown.
        if ($itemType === 'goods') {
            $lineData['hsn_code'] = $code;
            $lineData['product_category'] = firsUblOptional($line['product_category'] ?? null);
        } elseif ($itemType === 'service') {
            $lineData['isic_code'] = $code;
            $lineData['service_category'] = firsUblOptional($line['service_category'] ?? null);
        }
        $invoiceLines[] = $lineData;
    }
    $taxSubtotals = [];
    foreach ($taxBuckets as $bucket) {
        $taxSubtotals[] = [
            'taxable_amount' => firsUblNumber($bucket['taxable']),
            'tax_amount' => firsUblNumber($bucket['tax']),
            'tax_category' => ['id' => $bucket['code'], 'percent' => $bucket['percent']],
        ];
    }
    $taxMinor = firsUblMinor($total['tax_amount'] ?? '0');
    $netMinor = firsUblMinor($total['net_amount'] ?? '0');
    $grossTotal = firsUblMinor($total['total_amount'] ?? '0');
    $payment = firsUblPaymentCode((string) ($metadata['payment_means_code'] ?? ''));
    $result = [
        'business_id' => firsUblOptional($context['business_id'] ?? null),
        'irn' => firsUblOptional($context['irn'] ?? null),
        'issue_date' => firsUblOptional($local['issue_date'] ?? null),
        'due_date' => firsUblOptional($local['due_date'] ?? null),
        'issue_time' => firsUblOptional($local['issue_time'] ?? null),
        'tax_point_date' => firsUblOptional($local['tax_point_date'] ?? null),
        'actual_delivery_date' => firsUblOptional($local['actual_delivery_date'] ?? null),
        'payment_terms_note' => firsUblOptional($local['payment_terms_note'] ?? null),
        'invoice_type_code' => firsUblInvoiceType((string) ($metadata['invoice_type_code'] ?? ''), $credit),
        'invoice_kind' => $kind,
        'payment_status' => match ((string) ($local['payment']['payment_status'] ?? 'unpaid')) {
            'paid' => 'PAID', 'partially_paid' => 'PARTIAL', default => 'PENDING',
        },
        'note' => firsUblOptional($local['note'] ?? null),
        'document_currency_code' => strtoupper((string) ($local['currency_code'] ?? '')),
        'tax_currency_code' => strtoupper((string) ($local['tax_currency_code'] ?? $local['currency_code'] ?? '')),
        'buyer_reference' => firsUblOptional($local['buyer_reference'] ?? null),
        'order_reference' => firsUblOptional($local['order_reference'] ?? null),
        'accounting_supplier_party' => firsUblParty($local['supplier'] ?? []),
        'accounting_customer_party' => firsUblParty($local['buyer'] ?? []),
        'payment_means' => $payment === null ? [] : [[
            'payment_means_code' => $payment,
            'payment_due_date' => firsUblOptional($local['due_date'] ?? null),
        ]],
        'allowance_charge' => $invoiceDiscountMinor > 0 ? [[
            'charge_indicator' => false,
            'amount' => firsUblNumber($invoiceDiscountMinor),
        ]] : [],
        'tax_total' => [[
            'tax_amount' => firsUblNumber($taxMinor),
            'tax_subtotal' => $taxSubtotals,
        ]],
        'legal_monetary_total' => [
            'line_extension_amount' => firsUblNumber($lineExtensionMinor),
            'tax_exclusive_amount' => firsUblNumber($netMinor),
            'tax_inclusive_amount' => firsUblNumber($grossTotal),
            'payable_amount' => firsUblNumber($grossTotal),
        ],
        'invoice_line' => $invoiceLines,
    ];
    if ($credit && !isset($local['payment']['payment_status'])) unset($result['payment_status']);
    if ($credit || ($result['invoice_type_code'] ?? '') === '384') {
        // A credit/debit note should reference the original *NRS* IRN, never fabricate one.
        $reference = firsUblOptional($context['source_irn'] ?? null);
        $result['billing_reference'] = $reference === null ? [] : [[
            'irn' => $reference,
            'issue_date' => firsUblOptional($context['source_issue_date'] ?? null),
        ]];
    }
    foreach (['payee_party','bill_party','ship_party','tax_representative_party'] as $party) {
        if (isset($local[$party]) && is_array($local[$party])) $result[$party] = firsUblParty($local[$party]);
    }
    foreach (['accounting_cost','invoice_delivery_period','dispatch_document_reference','receipt_document_reference','originator_document_reference','contract_document_reference','additional_document_reference'] as $field) {
        if (isset($local[$field])) $result[$field] = $local[$field];
    }
    if (!$credit && isset($local['billing_reference'])) $result['billing_reference'] = $local['billing_reference'];
    // For simplified invoices a buyer is optional only if no buyer object is supplied.
    if ($kind === 'B2C' && empty($local['buyer'])) unset($result['accounting_customer_party']);
    return firsUblPrune($result);
}

/**
 * Local JSON Schema equivalence checks and financial reconciliation (integer kobo).
 * This is NOT the NRS validation endpoint and doesn't prove NRS acceptance.
 */
function firsUblValidate(array $ubl, array $local = []): array
{
    $errors = [];
    $warnings = [];
    $add = static function (string $field, string $message, string $code = 'required') use (&$errors): void {
        $errors[] = compact('field', 'message', 'code');
    };
    $required = static function (array $row, array $fields, string $path, string $screen) use ($add): void {
        foreach ($fields as $field) {
            if (!array_key_exists($field, $row) || $row[$field] === null || $row[$field] === '' || $row[$field] === [])
                $add($path . $field, "Provide {$field} in {$screen}.");
        }
    };
    $noNull = static function (array $row, string $path = '') use (&$noNull, $add): void {
        foreach ($row as $key => $value) {
            if ($value === null) $add($path . $key, 'Null is not allowed; omit unavailable optional fields.', 'type');
            elseif (is_array($value)) $noNull($value, $path . $key . '.');
        }
    };
    $noNull($ubl);
    $required($ubl, ['business_id','irn','issue_date','invoice_type_code','invoice_kind','document_currency_code','tax_currency_code','accounting_supplier_party','tax_total','legal_monetary_total','invoice_line'], '', 'invoice and organisation NRS settings');
    if (!empty($ubl['business_id']) && !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', (string) $ubl['business_id'])) $add('business_id', 'Configure the NRS-issued Business ID in organisation compliance settings.', 'format');
    if (!empty($ubl['irn']) && (!preg_match('/^[A-Za-z0-9]{1,60}-[A-Za-z0-9]{8}-[0-9]{8}$/D', (string) $ubl['irn']) || substr((string) $ubl['irn'], -8) !== str_replace('-', '', (string) ($ubl['issue_date'] ?? '')))) $add('irn', 'Use the issued invoice number, NRS service ID and matching issue date.', 'format');
    $checkDate = static function (mixed $value, string $field) use ($add): void {
        $date = is_string($value) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
        if (!$date || $date->format('Y-m-d') !== $value) $add($field, 'Use a valid YYYY-MM-DD date.', 'format');
    };
    foreach (['issue_date','due_date','tax_point_date','actual_delivery_date'] as $field) if (isset($ubl[$field])) $checkDate($ubl[$field], $field);
    if (isset($ubl['issue_time']) && !preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9]$/D', (string) $ubl['issue_time'])) $add('issue_time', 'Use HH:MM:SS.', 'format');
    if (!in_array($ubl['invoice_kind'] ?? null, ['B2B','B2C','B2G','G2B'], true)) $add('invoice_kind', 'Select a supported transaction kind in invoice compliance details.', 'enum');
    if (!empty($ubl['invoice_type_code']) && !preg_match('/^\d{3}$/D', (string) $ubl['invoice_type_code'])) $add('invoice_type_code', 'Select an official three-digit invoice type.', 'format');
    if (isset($ubl['payment_status']) && !in_array($ubl['payment_status'], ['PENDING','PAID','PARTIAL','REJECTED'], true)) $add('payment_status', 'Unrecognised payment status.', 'enum');
    foreach (['document_currency_code','tax_currency_code'] as $field) if (!preg_match('/^[A-Z]{3}$/D', (string) ($ubl[$field] ?? ''))) $add($field, 'Select a three-letter currency code.', 'format');
    foreach (['accounting_supplier_party','accounting_customer_party','payee_party','bill_party','ship_party','tax_representative_party'] as $key) {
        $screen = $key === 'accounting_supplier_party' ? 'Organisation settings → NRS/compliance and business profile' : 'Customers → NRS/compliance (original invoice snapshot)';
        if ($key === 'accounting_customer_party' && !isset($ubl[$key]) && ($ubl['invoice_kind'] ?? '') === 'B2C') continue;
        if (!in_array($key, ['accounting_supplier_party','accounting_customer_party'], true) && !isset($ubl[$key])) continue;
        $party = $ubl[$key] ?? [];
        if (!is_array($party)) { $add($key, 'Party must be an object.', 'type'); continue; }
        $required($party, ['party_name','tin','email','postal_address'], "$key.", $screen);
        if (isset($party['tin']) && (!is_string($party['tin']) || !preg_match('/^[A-Za-z0-9-]{4,50}$/D', $party['tin']))) $add("$key.tin", 'Enter the NRS-recognised Tax ID (TIN wire field); exact identifier validity is checked remotely.', 'format');
        if (isset($party['email']) && !filter_var($party['email'], FILTER_VALIDATE_EMAIL)) $add("$key.email", "Enter a valid email in {$screen}.", 'format');
        if (isset($party['telephone']) && !preg_match('/^\+[1-9][0-9]{6,14}$/D', (string) $party['telephone'])) $add("$key.telephone", "Enter an international telephone number in {$screen}.", 'format');
        $address = $party['postal_address'] ?? [];
        if (!is_array($address)) { $add("$key.postal_address", 'Address must be an object.', 'type'); continue; }
        $required($address, ['street_name','city_name','postal_zone','lga','state','country'], "$key.postal_address.", $screen);
        if (isset($address['state'],$address['lga']) && (!is_string($address['state']) || !is_string($address['lga']) || !str_starts_with($address['lga'], $address['state'].'-'))) $add("$key.postal_address.lga", 'LGA must belong to the selected state.', 'format');
        if (isset($address['country']) && !preg_match('/^[A-Z]{2}$/D', (string) $address['country'])) $add("$key.postal_address.country", 'Use an ISO alpha-2 country code.', 'format');
    }
    if (!empty($ubl['accounting_supplier_party']['tin']) && isset($ubl['accounting_customer_party']['tin']) && strcasecmp($ubl['accounting_supplier_party']['tin'], $ubl['accounting_customer_party']['tin']) === 0) $add('accounting_customer_party.tin', 'Supplier and buyer identifiers must be distinct for the supported invoice flows.', 'identity');
    foreach ($ubl['payment_means'] ?? [] as $i => $means) {
        $required($means, ['payment_means_code'], "payment_means.$i.", 'invoice payment details');
        if (isset($means['payment_due_date'])) $checkDate($means['payment_due_date'], "payment_means.$i.payment_due_date");
    }
    $money = static function (mixed $value, string $field) use ($add): int {
        if (!is_int($value) && !is_float($value)) { $add($field, 'Provide a numeric monetary value.', 'type'); return 0; }
        try { $minor = firsUblMinor($value); }
        catch (Throwable $e) { $add($field, 'Use at most two decimal places.', 'format'); return 0; }
        if ($minor < 0) $add($field, 'Use a non-negative monetary value.', 'format');
        return $minor;
    };
    $lines = $ubl['invoice_line'] ?? [];
    if (!is_array($lines) || !array_is_list($lines) || !$lines) { $add('invoice_line', 'Add at least one invoice line.', 'type'); $lines = []; }
    $lineSum = 0;
    foreach ($lines as $i => $line) {
        $path = "invoice_line.$i";
        $required($line, ['invoiced_quantity','line_extension_amount','item','price'], "$path.", 'invoice lines');
        $item = $line['item'] ?? [];
        $price = $line['price'] ?? [];
        $required($item, ['name','description'], "$path.item.", 'Catalogue item details');
        $required($price, ['price_amount','base_quantity','price_unit'], "$path.price.", 'Catalogue item unit and invoice price');
        $goods = isset($line['hsn_code']) || isset($line['product_category']);
        $service = isset($line['isic_code']) || isset($line['service_category']);
        if ($goods === $service) $add("$path.classification", 'Select exactly one goods or services classification in Catalogue.');
        elseif ($goods) $required($line, ['hsn_code','product_category'], "$path.", 'Catalogue classification and synced HS resource');
        else $required($line, ['isic_code','service_category'], "$path.", 'Catalogue classification and synced services resource');
        $q = $line['invoiced_quantity'] ?? 0;
        $base = $price['base_quantity'] ?? 0;
        if ((!is_int($q) && !is_float($q)) || $q <= 0) $add("$path.invoiced_quantity", 'Quantity must be positive.', 'type');
        if ((!is_int($base) && !is_float($base)) || $base <= 0) $add("$path.price.base_quantity", 'Base quantity must be positive.', 'type');
        $unit = $money($price['price_amount'] ?? null, "$path.price.price_amount");
        $ext = $money($line['line_extension_amount'] ?? null, "$path.line_extension_amount");
        $disc = $money($line['discount_amount'] ?? 0, "$path.discount_amount");
        $fee = $money($line['fee_amount'] ?? 0, "$path.fee_amount");
        if (is_numeric($q) && is_numeric($base) && $base > 0 && (int) round($unit * $q / $base) - $disc + $fee !== $ext) $add("$path.line_extension_amount", 'Quantity × unit price less discount plus fee does not reconcile.', 'reconciliation');
        $lineSum += $ext;
    }
    $discount = 0;
    foreach ($ubl['allowance_charge'] ?? [] as $i => $allowance) {
        $required($allowance, ['charge_indicator','amount'], "allowance_charge.$i.", 'invoice discounts/charges');
        if (!is_bool($allowance['charge_indicator'] ?? null)) $add("allowance_charge.$i.charge_indicator", 'Use a boolean charge indicator.', 'type');
        $value = $money($allowance['amount'] ?? null, "allowance_charge.$i.amount");
        $discount += !empty($allowance['charge_indicator']) ? -$value : $value;
    }
    $tax = 0; $taxable = 0; $buckets = [];
    foreach ($ubl['tax_total'] ?? [] as $i => $group) {
        $required($group, ['tax_amount','tax_subtotal'], "tax_total.$i.", 'invoice tax settings');
        $groupTax = $money($group['tax_amount'] ?? null, "tax_total.$i.tax_amount");
        $subtotalTax = 0;
        foreach ($group['tax_subtotal'] ?? [] as $j => $row) {
            $path = "tax_total.$i.tax_subtotal.$j";
            $required($row, ['taxable_amount','tax_amount','tax_category'], "$path.", 'invoice tax settings');
            $category = $row['tax_category'] ?? [];
            $required($category, ['id','percent'], "$path.tax_category.", 'Catalogue tax category / rate');
            $percent = $category['percent'] ?? null;
            if ((!is_int($percent) && !is_float($percent)) || $percent < 0 || $percent > 100) $add("$path.tax_category.percent", 'Use a numeric tax percentage from 0 to 100.', 'type');
            $t = $money($row['tax_amount'] ?? null, "$path.tax_amount");
            $net = $money($row['taxable_amount'] ?? null, "$path.taxable_amount");
            $subtotalTax += $t; $taxable += $net;
            $bucketKey = strtoupper((string) ($category['id'] ?? '')) . ':' . number_format((float) $percent, 4, '.', '');
            $buckets[$bucketKey] = [($buckets[$bucketKey][0] ?? 0) + $net, ($buckets[$bucketKey][1] ?? 0) + $t];
        }
        if ($groupTax !== $subtotalTax) $add("tax_total.$i.tax_amount", 'Tax subtotals must sum to header tax.', 'reconciliation');
        $tax += $groupTax;
    }
    $m = $ubl['legal_monetary_total'] ?? [];
    $required($m, ['line_extension_amount','tax_exclusive_amount','tax_inclusive_amount','payable_amount'], 'legal_monetary_total.', 'invoice totals');
    $extension = $money($m['line_extension_amount'] ?? null, 'legal_monetary_total.line_extension_amount');
    $exclusive = $money($m['tax_exclusive_amount'] ?? null, 'legal_monetary_total.tax_exclusive_amount');
    $inclusive = $money($m['tax_inclusive_amount'] ?? null, 'legal_monetary_total.tax_inclusive_amount');
    $payable = $money($m['payable_amount'] ?? null, 'legal_monetary_total.payable_amount');
    if ($extension !== $lineSum || $exclusive !== $extension - $discount || $taxable !== $exclusive || $inclusive !== $exclusive + $tax || $payable !== $inclusive) $add('legal_monetary_total', 'Line extensions, allowances, taxable totals, VAT and payable amount must reconcile.', 'reconciliation');
    if ($local) {
        try {
            $expected = [];
            foreach ($local['items'] ?? [] as $i => $line) {
                $required($line, ['quantity','unit_price','gross_amount','discount_amount','taxable_amount','tax_amount','tax_rate_percent'], "invoice_line.$i.", 'persisted invoice line');
                $key = strtoupper((string) firsUblTaxCode($line)) . ':' . number_format((float) ($line['tax_rate_percent'] ?? 0), 4, '.', '');
                $expected[$key] = [($expected[$key][0] ?? 0) + firsUblMinor($line['taxable_amount'] ?? 0), ($expected[$key][1] ?? 0) + firsUblMinor($line['tax_amount'] ?? 0)];
            }
            ksort($expected); ksort($buckets);
            if ($expected !== $buckets) $add('tax_total', 'Tax buckets differ from frozen line tax data.', 'reconciliation');
            $amounts = $local['amounts'] ?? [];
            $required($amounts, ['subtotal_amount','line_discount_amount','invoice_discount_amount','net_amount','tax_amount','total_amount'], 'legal_monetary_total.', 'persisted invoice totals');
            if (firsUblMinor($amounts['subtotal_amount'] ?? 0) - firsUblMinor($amounts['line_discount_amount'] ?? 0) !== $extension || firsUblMinor($amounts['invoice_discount_amount'] ?? 0) !== $discount || firsUblMinor($amounts['net_amount'] ?? 0) !== $exclusive || firsUblMinor($amounts['tax_amount'] ?? 0) !== $tax || firsUblMinor($amounts['total_amount'] ?? 0) !== $payable) $add('legal_monetary_total', 'Totals differ from the persisted invoice.', 'reconciliation');
        } catch (Throwable $e) { $add('legal_monetary_total', 'Invalid persisted amount.', 'format'); }
    }
    if (in_array(($ubl['invoice_type_code'] ?? ''), ['380','384'], true) && empty($ubl['billing_reference'])) $add('billing_reference', 'Credit/debit note requires the original invoice NRS IRN and issue date.');
    foreach ($ubl['billing_reference'] ?? [] as $i => $reference) {
        $required($reference, ['irn','issue_date'], "billing_reference.$i.", 'original signed invoice');
        if (isset($reference['issue_date'])) $checkDate($reference['issue_date'], "billing_reference.$i.issue_date");
        if (isset($reference['irn']) && (!preg_match('/^[A-Za-z0-9]+-[A-Za-z0-9]{8}-[0-9]{8}$/D', $reference['irn']) || substr($reference['irn'], -8) !== str_replace('-', '', $reference['issue_date'] ?? ''))) $add("billing_reference.$i.irn", 'Original NRS IRN must match its issue date.', 'format');
    }
    return ['schema_version' => 'nrs-ubl-json-v1.1-local-2026-12', 'schema_valid' => !$errors, 'errors' => $errors, 'warnings' => $warnings, 'note' => 'Offline checks only; not an NRS validation or clearance response.'];
}
