<?php
declare(strict_types=1);

require_once __DIR__ . '/nrsSandboxValidation.php';
require_once __DIR__ . '/fieldEncryption.php';
require_once __DIR__ . '/nrsQr.php';
require_once __DIR__ . '/nrsSandboxEvidence.php';

// Separate sandbox evidence. Never update production evidence, accounting status or reporting queue.
function nrsLifecycleEnv(): array
{
    $keys = ['NRS_SANDBOX_HTTP_ENABLED','NRS_SANDBOX_BASE_URL','NRS_SECRET_HEADER','NRS_SANDBOX_LIFECYCLE_ENABLED','NRS_SANDBOX_CONTRACT_REVIEWED','NRS_SANDBOX_ORGANIZATION_ID','NRS_SANDBOX_BUSINESS_ID','NRS_SANDBOX_ALLOW_ALIAS','NRS_SANDBOX_EVIDENCE_MODE','APP_ENV'];
    $env = [];
    foreach ($keys as $key) $env[$key] = (string) config($key, $key === 'NRS_SECRET_HEADER' ? 'x-api-secret' : '');
    return $env;
}
function nrsLifecycleGate(array $settings, array $env, int $org, string $business): void
{
    nrsSandboxGate($settings, $env);
    if (!in_array(strtolower(trim($env['APP_ENV'] ?? '')), ['local','dev','development','staging','test'], true)
        || ($env['NRS_SANDBOX_LIFECYCLE_ENABLED'] ?? '') !== '1' || ($env['NRS_SANDBOX_CONTRACT_REVIEWED'] ?? '') !== '1'
        || $org < 1 || (string)$org !== ($env['NRS_SANDBOX_ORGANIZATION_ID'] ?? '')
        || $business === '' || !hash_equals((string)($env['NRS_SANDBOX_BUSINESS_ID'] ?? ''), $business)) {
        throw new DomainException('Sandbox lifecycle is locked pending contract review and an authorised test workspace.', 403);
    }
}
/** Explicitly reviewed sandbox alias; never change the accounting invoice number. */
function nrsLifecycleNumber(string $issued, int $org, string $kind, int $id, bool $allowAlias): string
{
    if (preg_match('/^[A-Za-z0-9]{1,60}$/D',$issued)) return $issued;
    if (!$allowAlias || $issued === '' || $org < 1 || $id < 1 || !in_array($kind,['invoice','credit_note'],true)) throw new DomainException('Issued number contains punctuation. NRS sandbox alias approval is required.',422);
    // Fixed widths make the tuple injective; unique IRN DB constraint covers collision with an existing native number.
    return 'DI'.($kind==='invoice'?'I':'C').strtoupper(str_pad(dechex($org),16,'0',STR_PAD_LEFT).str_pad(dechex($id),16,'0',STR_PAD_LEFT));
}
function nrsLifecycleNext(string $state): ?string
{
    return ['pending'=>'irn_validate','irn_validated'=>'validate','validated'=>'sign','signed'=>'confirm','confirmed'=>'download'][$state] ?? null;
}
function nrsLifecycleBody(string $op, array $ubl): array
{
    if ($op === 'irn_validate') return ['business_id'=>$ubl['business_id'], 'irn'=>$ubl['irn'], 'invoice_reference'=>explode('-', $ubl['irn'])[0]];
    return in_array($op, ['validate','sign'], true) ? $ubl : [];
}
function nrsLifecycleAccepted(string $op, array $result, string $irn): bool
{
    $http = (int)($result['status'] ?? 0);
    $body = $result['data'] ?? [];
    if (!is_array($body) || !in_array($http, in_array($op, ['validate','sign'], true) ? [200,201] : [200], true)
        || !is_scalar($body['code'] ?? null) || !in_array((string)($body['code'] ?? ''), in_array($op, ['validate','sign'], true) ? ['200','201'] : ['200'], true)
        || !empty($body['errors']) || ($body['success'] ?? true) === false || !empty($body['error'])) return false;
    $data = $body['data'] ?? [];
    if (!is_array($data) || !empty($data['errors']) || !empty($data['error']) || ($data['ok'] ?? true) === false || ($data['valid'] ?? true) === false || ($data['success'] ?? true) === false) return false;
    $reported = $data['irn'] ?? $data['IRN'] ?? null;
    if ($reported !== null && (!is_string($reported) || !hash_equals($irn, $reported))) return false;
    if ($op === 'confirm') {
        if (($data['confirmed'] ?? true) === false) return false;
        foreach (['issue_date','sync_date'] as $field) {
            if (!is_string($data[$field] ?? null) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $data[$field])) return false;
            [$y,$m,$d] = array_map('intval', explode('-', $data[$field]));
            if (!checkdate($m,$d,$y)) return false;
        }
        // NRS sandbox returns an empty string when the optional due date is absent.
        if (isset($data['due_date']) && $data['due_date'] !== '') {
            if (!is_string($data['due_date']) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $data['due_date'])) return false;
            [$y,$m,$d] = array_map('intval', explode('-', $data['due_date']));
            if (!checkdate($m,$d,$y)) return false;
        }
        return str_replace('-', '', $data['issue_date']) === substr($irn,-8)
            && in_array($data['payment_status'] ?? null, ['PENDING','PARTIAL','PAID','REJECTED'], true)
            && is_bool($data['transmitted'] ?? null) && is_bool($data['delivered'] ?? null);
    }
    if ($op === 'download') return nrsLifecycleDownloadIv($data['iv_hex'] ?? null) !== null && is_string($data['pub'] ?? null) && $data['pub'] !== '' && is_string($data['data'] ?? null) && $data['data'] !== '';
    return ($data['ok'] ?? null) === true || ($data['valid'] ?? null) === true || $reported === $irn;
}
/** Decode the documented hex field; AES-CFB requires a 16-byte IV. */
function nrsLifecycleDownloadIv(mixed $value): ?string
{
    if (!is_string($value) || $value === '' || strlen($value) % 2 !== 0 || !ctype_xdigit($value)) return null;
    $iv = hex2bin($value);
    return $iv !== false && strlen($iv) === 16 ? $iv : null;
}
function nrsLifecycleDecryptDownload(array $result, string $apiKey, string $irn): array
{
    $data = $result['data']['data'];
    $key = $data['pub'] . explode('-', $apiKey)[0];
    $encoded = $data['data'];
    $raw = base64_decode(strtr($encoded, '-_', '+/'), true);
    if (strlen($key) !== 32 || $raw === false) throw new RuntimeException('Unrecognised NRS download encryption format.');
    $iv = nrsLifecycleDownloadIv($data['iv_hex'] ?? null);
    if ($iv === null) throw new RuntimeException('NRS download IV must be valid hex decoding to exactly 16 bytes.');
    $plain = openssl_decrypt($raw, 'aes-256-cfb', $key, OPENSSL_RAW_DATA, $iv);
    $json = $plain === false ? null : json_decode($plain, true);
    // Do not infer identity from a successful decryption alone.
    if (!is_array($json) || ($json['irn'] ?? null) !== $irn) throw new RuntimeException('Downloaded NRS document identity could not be verified.');
    return $json;
}
function nrsLifecycleRedact(mixed $value, array $secrets): mixed
{
    if (is_array($value)) {
        foreach ($value as $key => $entry) {
            $value[$key] = preg_match('/secret|password|token|api[_-]?key|authorization|certificate|public[_-]?key|private[_-]?key|cookie|crypto[_-]?keys/i', (string)$key)
                ? '[REDACTED]' : nrsLifecycleRedact($entry, $secrets);
        }
        return $value;
    }
    if (is_string($value)) foreach ($secrets as $secret) if (is_string($secret) && $secret !== '') $value = str_replace($secret, '[REDACTED]', $value);
    return $value;
}
function nrsLifecyclePaymentBody(string $status, ?float $amount = null, ?string $reference = null): array
{
    if (!in_array($status, ['PENDING','PAID','REJECTED','PARTIAL'], true)) throw new InvalidArgumentException('Invalid NRS payment status.');
    if ($status === 'PARTIAL' && ($amount === null || !is_finite($amount) || $amount <= 0 || round($amount, 2) !== $amount)) throw new InvalidArgumentException('Partial payment needs a positive two-decimal installment amount.');
    if ($status !== 'PARTIAL' && $amount !== null) throw new InvalidArgumentException('Amount is only sent for PARTIAL.');
    $body = ['payment_status'=>$status];
    if ($amount !== null) $body['amount'] = $amount;
    if ($reference !== null && trim($reference) !== '') $body['reference'] = trim($reference);
    return $body;
}
function nrsLifecycleLocal(mysqli $conn, int $org, string $kind, int $id): array
{
    if ($id < 1 || !in_array($kind, ['invoice','credit_note'], true)) throw new DomainException('Invalid document identity.', 422);
    return $kind === 'invoice' ? firsLocalInvoicePayload($conn,$org,$id) : firsLocalCreditNotePayload($conn,$org,$id);
}
function nrsLifecycleRow(mysqli $conn, int $org, string $kind, int $id): ?array
{
    $stmt = $conn->prepare('SELECT * FROM nrs_sandbox_lifecycle WHERE organization_id=? AND document_kind=? AND document_id=?');
    $stmt->bind_param('isi',$org,$kind,$id); $stmt->execute(); $row=$stmt->get_result()->fetch_assoc(); $stmt->close(); return $row ?: null;
}
function nrsLifecycleView(mysqli $conn, int $org, string $kind, int $id, bool $enabled): array
{
    $row = nrsLifecycleRow($conn,$org,$kind,$id);
    $events = [];
    if ($row) {
        $stmt=$conn->prepare('SELECT operation, outcome, http_status, provider_code, created_at FROM nrs_sandbox_lifecycle_events WHERE lifecycle_id=? ORDER BY id');
        $rid=(int)$row['id']; $stmt->bind_param('i',$rid); $stmt->execute(); $events=$stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
    }
    $state=$row['state'] ?? 'pending';
    return ['environment'=>'sandbox','enabled'=>$enabled,'state'=>$state,'next_operation'=>nrsLifecycleNext($state),'irn'=>$row['irn'] ?? null,'issued_number'=>$row['issued_number'] ?? null,'events'=>$events,'production_evidence'=>false,'download_available'=>$state==='downloaded'];
}
function nrsLifecycleAdvance(mysqli $conn, int $org, string $kind, int $id, array $settings, array $env, string $expectedOperation): array
{
    $local = nrsLifecycleLocal($conn,$org,$kind,$id);
    nrsLifecycleGate($settings,$env,$org,(string)($local['nrs_business_id'] ?? ''));
    if (($local['status'] ?? '') !== 'approved') throw new DomainException('Only approved test documents may be used.',422);
    $row = nrsLifecycleRow($conn,$org,$kind,$id);
    if (!$row || in_array($row['state'], ['pending','irn_validated','validated'],true)) {
        if ($kind === 'credit_note') {
            // Use only the original invoice's completed sandbox record, never a guessed IRN.
            $credit=creditNoteFullDetail($conn,$org,$id);
            $source=nrsLifecycleRow($conn,$org,'invoice',(int)$credit['invoice_id']);
            if (!$source || $source['state']!=='downloaded') throw new DomainException('Complete the original invoice sandbox lifecycle first.',422);
            $local['source_irn']=$source['irn'];
        }
        $issued=(string)($local['invoice_number'] ?? '');
        $local['invoice_number']=nrsLifecycleNumber($issued,$org,$kind,$id,($env['NRS_SANDBOX_ALLOW_ALIAS'] ?? '')==='1');
        $prepared=nrsPrepareSandboxValidation($local,firsFetchResourceCatalogue($conn));
        $ubl=$prepared['ubl']; $irn=$prepared['irn'];
        $digest=hash('sha256',json_encode($ubl,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
        if (!$row) {
            // Unique IRN + unique document: different organizations cannot claim the same IRN.
            $stmt=$conn->prepare("INSERT INTO nrs_sandbox_lifecycle (organization_id,document_kind,document_id,issued_number,irn,payload_digest,state) VALUES (?,?,?,?,?,?,'pending') ON DUPLICATE KEY UPDATE id=id");
            $stmt->bind_param('isisss',$org,$kind,$id,$issued,$irn,$digest); $stmt->execute(); $stmt->close();
            $row=nrsLifecycleRow($conn,$org,$kind,$id);
        }
        if (!$row || !hash_equals($row['issued_number'],$issued) || !hash_equals($row['payload_digest'],$digest) || !hash_equals($row['irn'],$irn)) throw new DomainException('IRN collision or payload changed after lifecycle creation. Stop for reconciliation.',409);
    } else { $irn=$row['irn']; $ubl=[]; }
    $state=$row['state']; $op=nrsLifecycleNext($state);
    if ($op === null || $op !== $expectedOperation) throw new DomainException('Sandbox step changed. Refresh status before continuing.',409);
    // Prepare before the durable sign claim, but persist only for an accepted NRS sign.
    $qr=null; $signRecord=[]; $confirmRecord=[]; $bundle=null; $raw=null;
    $evidenceMode=($env['NRS_SANDBOX_EVIDENCE_MODE']??'')==='1';
    if ($op==='sign') {
        if ($evidenceMode) nrsEvidenceSupplier($ubl,firsOrganizationProfile($conn,$org),$env,$settings);
        $raw=nrsEvidenceExactBytes($ubl,$settings);
        $bundle=nrsEvidenceQrBundle($settings,(string)$ubl['business_id'],$irn);
        $timestamp=time();
        $qr=['irn'=>$irn,'timestamp'=>$timestamp,'source'=>'nrs-v1.1-rsa','payload'=>nrsQrForSandboxSign($settings,(string)$ubl['business_id'],$irn,$timestamp)];
    }
    $rid=(int)$row['id']; $running=$op.'_running';
    // Verify encryption configuration before claiming or making a remote call.
    encryptSensitiveSetting('nrs-lifecycle:probe','probe');
    // Durable claim commits before the outbound call. Never replay an uncertain sign.
    $stmt=$conn->prepare('UPDATE nrs_sandbox_lifecycle SET state=? WHERE id=? AND state=?');
    $stmt->bind_param('sis',$running,$rid,$state); $stmt->execute(); $claimed=$stmt->affected_rows===1; $stmt->close();
    if (!$claimed) throw new DomainException('Another sandbox operation is already in progress.',409);
    $request=nrsLifecycleBody($op,$ubl); $result=[]; $downloaded=null; $outcome='failed'; $next=$op==='sign'?'sign_review':$state;
    $secrets=[$settings['firs_api_key'],$settings['firs_secret_key']];
    foreach (['firs_sandbox_qr_keys','firs_production_qr_keys'] as $keyName) {
        $redactionBundle=json_decode((string)($settings[$keyName]??''),true);
        if (is_array($redactionBundle)) foreach (['public_key','certificate'] as $part) $secrets[]=$redactionBundle[$part]??'';
    }
    try {
        $result=nrsSandboxRequest($settings,$env,$op,in_array($op,['confirm','download'],true)?['irn'=>$irn]:[],$request);
        if (nrsLifecycleAccepted($op,$result,$irn)) {
            if ($op==='sign' && $evidenceMode) { $signRecord=nrsEvidenceSignRecord($ubl,$result,$bundle,$raw); $qr=$signRecord['qr']; }
            if ($op==='confirm') $confirmRecord=nrsEvidenceConfirmRecord($result,$irn);
            if ($op==='download') $downloaded=nrsLifecycleDecryptDownload($result,$settings['firs_api_key'],$irn);
            $next=['irn_validate'=>'irn_validated','validate'=>'validated','sign'=>'signed','confirm'=>'confirmed','download'=>'downloaded'][$op];
            $outcome='accepted';
        }
    } catch (Throwable $e) { $outcome='unverified'; }
    $http=(int)($result['status'] ?? 0); $provider=$result['data']['code'] ?? '';
    $provider=is_scalar($provider)&&preg_match('/^[0-9]{3}$/D',(string)$provider)?(string)$provider:'';
    // Encrypted evidence, not the general API audit log. Metadata only is returned to ordinary views.
    $evidence=encryptSensitiveSetting('nrs-lifecycle:'.$rid.':'.$op,json_encode(nrsLifecycleRedact(['request'=>$request,'response'=>$result,'downloaded_document'=>$downloaded],$secrets) + ($op==='sign' && $outcome==='accepted' ? ['qr'=>$qr]+$signRecord : []) + $confirmRecord,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
    $conn->begin_transaction();
    try {
        $stmt=$conn->prepare('INSERT INTO nrs_sandbox_lifecycle_events (lifecycle_id,operation,outcome,http_status,provider_code,evidence_ciphertext) VALUES (?,?,?,?,?,?)');
        $stmt->bind_param('ississ',$rid,$op,$outcome,$http,$provider,$evidence); $stmt->execute(); $stmt->close();
        $stmt=$conn->prepare('UPDATE nrs_sandbox_lifecycle SET state=? WHERE id=? AND state=?');
        $stmt->bind_param('sis',$next,$rid,$running); $stmt->execute(); if ($stmt->affected_rows!==1) throw new RuntimeException('Lifecycle claim lost.'); $stmt->close();
        $conn->commit();
    } catch (Throwable $e) { $conn->rollback(); throw $e; }
    return nrsLifecycleView($conn,$org,$kind,$id,true);
}

/** Read saved evidence only; no network and no production document mutation. */
function nrsLifecycleEvidence(mysqli $conn, int $org, string $kind, int $id): array
{
    $row=nrsLifecycleRow($conn,$org,$kind,$id);
    if (!$row) return [];
    $rid=(int)$row['id'];
    $stmt=$conn->prepare('SELECT operation,outcome,http_status,provider_code,evidence_ciphertext,created_at FROM nrs_sandbox_lifecycle_events WHERE lifecycle_id=? ORDER BY id');
    $stmt->bind_param('i',$rid); $stmt->execute(); $rows=$stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
    foreach ($rows as &$event) {
        $event['evidence']=json_decode(decryptSensitiveSetting('nrs-lifecycle:'.$rid.':'.$event['operation'],$event['evidence_ciphertext']),true,512,JSON_THROW_ON_ERROR);
        unset($event['evidence_ciphertext']);
    }
    unset($event);
    return $rows;
}
/** Safe structural export for support. Unknown string values and free text are withheld. */
function nrsLifecycleShareable(mixed $value, string $field=''): mixed
{
    if (preg_match('/party|address|message|note|reference|description|(^|_)tin$|tax_id|business_id|irn|invoice_number|certificate|qr|csid|encrypted|iv_hex|^pub$|downloaded_document|secret|password|key|token/i',$field)) return '[REDACTED]';
    if (is_array($value)) {
        $out=[];
        foreach ($value as $key=>$entry) $out[$key]=nrsLifecycleShareable($entry,is_int($key)?$field:(string)$key);
        return $out;
    }
    if (is_string($value) && !in_array($field,['operation','outcome','provider_code','created_at','code','invoice_kind','invoice_type_code','document_currency_code','tax_currency_code','payment_status','payment_means_code','hsn_code','isic_code','price_unit'],true)) return '[REDACTED]';
    return $value;
}
