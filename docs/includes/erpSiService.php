<?php
declare(strict_types=1);
require_once __DIR__.'/erpOAuthService.php';
require_once __DIR__.'/invoiceService.php';
require_once __DIR__.'/creditNoteService.php';
require_once __DIR__.'/firsUblAdapter.php';
require_once __DIR__.'/nrsCompliancePreflight.php';
require_once __DIR__.'/nrsLifecycle.php';

/** SI gateway records preserve the originating ERP's exact wire document; they do not post to the native ledger. */
final class ErpSiValidationException extends DomainException {
    public function __construct(public array $errors) { parent::__construct('Invoice validation failed.',422); }
}
function erpSiError(string $field,string $message,string $code='invalid'): never {
    throw new ErpSiValidationException([compact('field','message','code')]);
}
function erpSiJson(mixed $value): string {return json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION);}
function erpSiCanonical(mixed $value): mixed {
    if (!is_array($value)) return $value;
    if (!array_is_list($value)) ksort($value,SORT_STRING);
    foreach ($value as &$entry) $entry=erpSiCanonical($entry);
    return $value;
}
function erpSiIdempotency(string $key): string {
    if (!preg_match('/^[A-Za-z0-9._:-]{1,128}$/D',$key)) erpSiError('Idempotency-Key','Provide a nonempty idempotency key of at most 128 safe characters.','required');
    return hash('sha256',$key);
}
/** Structural checks before calling the existing typed adapter validator. Conditional rules remain in that validator. */
function erpSiShape(mixed $value,array $schema,string $path=''): void {
    $type=$schema['type']??null;
    $ok=match($type){'object'=>is_array($value)&&(!array_is_list($value)||$value===[]),'array'=>is_array($value)&&array_is_list($value),'string'=>is_string($value),'number'=>is_int($value)||is_float($value),'integer'=>is_int($value),'boolean'=>is_bool($value),default=>true};
    if (!$ok || $value===null) erpSiError($path?:'body','Invalid JSON value type.','type');
    if (isset($schema['enum'])&&!in_array($value,$schema['enum'],true)) erpSiError($path,'Unsupported code.','enum');
    if ($type==='object') {
        foreach ($schema['required']??[] as $field) if (!array_key_exists($field,$value)) erpSiError(ltrim($path.'.'.$field,'.'),'Required field is missing.','required');
        foreach ($value as $key=>$entry) {
            if (!isset($schema['properties'][$key])) {if (($schema['additionalProperties']??true)===false) erpSiError(ltrim($path.'.'.$key,'.'),'Unexpected field.');continue;}
            erpSiShape($entry,$schema['properties'][$key],ltrim($path.'.'.$key,'.'));
        }
    } elseif ($type==='array') {
        if (count($value)<($schema['minItems']??0)||count($value)>min(200,$schema['maxItems']??200)) erpSiError($path,'Invalid array length.');
        foreach ($value as $i=>$entry) if (isset($schema['items'])) erpSiShape($entry,$schema['items'],$path.'.'.$i);
    } elseif ($type==='string') {
        if (trim($value)===''||strlen($value)>($schema['maxLength']??4096)) erpSiError($path,'Text is empty or too long.');
        if (($schema['format']??'')==='date') { $d=DateTimeImmutable::createFromFormat('!Y-m-d',$value);if(!$d||$d->format('Y-m-d')!==$value)erpSiError($path,'Use a valid YYYY-MM-DD date.'); }
        if (($schema['format']??'')==='email'&&!filter_var($value,FILTER_VALIDATE_EMAIL))erpSiError($path,'Use a valid email.');
        if (isset($schema['pattern'])&&!preg_match('~'.$schema['pattern'].'~uD',$value)) erpSiError($path,'Value does not match the prescribed format.');
    } elseif (in_array($type,['integer','number'],true)) {
        if (!is_finite((float)$value)||abs($value)>1000000000000||$value<($schema['minimum']??-INF)||$value>($schema['maximum']??INF)||(isset($schema['exclusiveMinimum'])&&$value<=$schema['exclusiveMinimum'])) erpSiError($path,'Numeric value is outside supported range.');
    }
}
function erpSiResourceNames(): array {return ['invoice-types'=>'invoice_types','tax-categories'=>'tax_categories','payment-means'=>'payment_means','currencies'=>'currencies','invoice-quantity-codes'=>'quantity_codes','states'=>'states','lgas'=>'lgas','hs-codes'=>'hs_codes','services-codes'=>'service_codes','vat-exemptions'=>'vat_exemptions','countries'=>'countries'];}
/** Never promote documentation rows to authenticated resource data. */
function erpSiResources(array $cache): array {
    $doc=json_decode(file_get_contents(__DIR__.'/../schemas/nrs-reference-doc-examples-v1.1.json'),true,512,JSON_THROW_ON_ERROR);
    $result=[]; foreach($doc['lists'] as $row) $result[$row['key']]=$row+['synced_at'=>null];
    foreach($cache as $row) if (($row['status']??'')==='synced'&&!empty($row['synced_at'])&&is_array($row['payload']??null)) $result[$row['key']]=$row;
    return array_values($result);
}
function erpSiPrepare(array $input,array $profile,array $resources,string $kind): array {
    if (array_is_list($input)) erpSiError('body','Expected an invoice object.');
    $number=$input['invoice_number']??null;
    if (!is_string($number)||!preg_match('/^[A-Za-z0-9]{1,60}$/D',$number)) erpSiError('invoice_number','Use an alphanumeric invoice number (1–60 characters).');
    if (array_key_exists('business_id',$input)||array_key_exists('irn',$input)) erpSiError('business_id','Business ID and IRN are assigned by the server; omit both.');
    if (!is_string($input['issue_date']??null)) erpSiError('issue_date','Issue date is required.');
    $business=(string)($profile['nrs_business_id']??''); $service=(string)($profile['nrs_service_id']??'');
    if (!preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/iD',$business)||!preg_match('/^[A-Za-z0-9]{8}$/D',$service)) erpSiError('business_id','Configure the organisation’s NRS business and service IDs first.');
    try {$irn=nrsIrnFromIssuedInvoice($number,$service,$input['issue_date']);} catch(InvalidArgumentException $e){erpSiError('issue_date',$e->getMessage());}
    unset($input['invoice_number']); $ubl=['business_id'=>$business,'irn'=>$irn]+$input;
    $schema=json_decode(file_get_contents(__DIR__.'/../schemas/nrs-ubl-v1.2.schema.json'),true,512,JSON_THROW_ON_ERROR);
    erpSiShape($ubl,$schema);
    if (($kind==='credit_note'&&$ubl['invoice_type_code']!=='380')||($kind==='invoice'&&$ubl['invoice_type_code']==='380')) erpSiError('invoice_type_code','Use the correct invoice or credit-note endpoint.');
    $expectedTin=trim((string)($profile['tax_identification_number']??''));
    if ($expectedTin===''&&!empty($profile['cac_registration_number'])) $expectedTin='RN-'.$profile['cac_registration_number'];
    if ($expectedTin===''||strcasecmp($expectedTin,$ubl['accounting_supplier_party']['tin']??'')!==0) erpSiError('accounting_supplier_party.tin','Supplier tax identifier must match the authenticated organisation.');
    $checked=firsUblValidate($ubl); if (!$checked['schema_valid']) throw new ErpSiValidationException($checked['errors']);
    // The original validator checks sums; for wire input also check each tax rate against its taxable base.
    foreach($ubl['tax_total'] as $i=>$group) foreach($group['tax_subtotal'] as $j=>$tax) {
        if (firsUblMinor($tax['tax_amount'])!==(int)round(firsUblMinor($tax['taxable_amount'])*$tax['tax_category']['percent']/100)) erpSiError("tax_total.$i.tax_subtotal.$j.tax_amount",'Tax amount does not match taxable amount and tax rate.','reconciliation');
    }
    $codes=nrsOfficialCodePreflight($ubl,$resources,[],true);
    if (!$codes['passed']) throw new ErpSiValidationException(array_map(static fn($e)=>['field'=>$e['field'],'message'=>$e['reason'],'code'=>'resource'],$codes['issues']));
    $official=nrsOfficialCodePreflight($ubl,$resources);
    return ['invoice_number'=>$number,'payload'=>$ubl,'validation'=>['schema_valid'=>true,'code_lists_valid'=>true,'authenticated_resource_check'=>$official['passed'],'nrs_validated'=>false]];
}
/** Only an explicitly rejected first IRN-validation attempt may be requeued once. */
function erpSiRejectedIrnCanRequeue(array $row,array $events): bool {
    if (($row['nrs_status']??null)!=='irn_validate_review') return false;
    foreach (['signed_at','confirmed_at','qr_payload','downloaded_json'] as $field) if (!empty($row[$field])) return false;
    $attempts=[];
    foreach ($events as $event) {
        if (in_array($event['event_type'],['created','submit'],true)) continue;
        if ($event['event_type']!=='irn_validate') return false;
        $attempts[]=$event;
    }
    if (count($attempts)!==2 || $attempts[0]['outcome']!=='running' || $attempts[1]['outcome']!=='needs_review') return false;
    $details=json_decode($attempts[1]['details_json']??'',true);
    return is_array($details) && ($details['http_status']??null)===400 && ($details['provider_code']??null)===400 && empty($details['evidence_ciphertext']);
}
/** A single read-only confirmation recovery after a recorded successful sign and HTTP 200 confirmation review. */
function erpSiConfirmRecoveryCipher(array $row,array $events): ?string {
    if (($row['nrs_status']??null)!=='confirm_review' || empty($row['signed_at']) || empty($row['qr_payload']) || !empty($row['confirmed_at']) || !empty($row['downloaded_json'])) return null;
    $signs=array_values(array_filter($events,fn($e)=>($e['event_type']??null)==='sign'));
    $confirms=array_values(array_filter($events,fn($e)=>($e['event_type']??null)==='confirm'));
    if (count($signs)!==2 || $signs[0]['outcome']!=='running' || $signs[1]['outcome']!=='accepted' || count($confirms)!==2 || $confirms[0]['outcome']!=='running' || $confirms[1]['outcome']!=='needs_review') return null;
    if (array_slice($events,-2)!==$confirms || !empty(array_filter($events,fn($e)=>in_array($e['event_type']??'', ['confirm_recovery','payment','download'],true)))) return null;
    $sign=json_decode($signs[1]['details_json']??'',true);
    $confirm=json_decode($confirms[1]['details_json']??'',true);
    $cipher=$sign['evidence_ciphertext']??null;
    if (($sign['http_status']??null)!==201 || ($sign['provider_code']??null)!==201 || ($confirm['http_status']??null)!==200 || ($confirm['provider_code']??null)!==200 || !empty($confirm['evidence_ciphertext']) || !is_string($cipher) || $cipher==='') return null;
    return $cipher;
}
function erpSiFind(mysqli $db,int $org,string $id,bool $lock=false): array {
    $stmt=$db->prepare('SELECT * FROM erp_si_documents WHERE organization_id=? AND public_id=?'.($lock?' FOR UPDATE':''));
    $stmt->bind_param('is',$org,$id);$stmt->execute();$row=$stmt->get_result()->fetch_assoc();$stmt->close();
    if (!$row) throw new DomainException('Invoice was not found.',404); return $row;
}
function erpSiEvent(mysqli $db,int $id,string $event,string $outcome,array $details=[]): void {
    $json=erpSiJson($details);$s=$db->prepare('INSERT INTO erp_si_events(document_id,event_type,outcome,details_json) VALUES(?,?,?,?)');$s->bind_param('isss',$id,$event,$outcome,$json);$s->execute();$s->close();
}
function erpSiStatus(array $row): array {
    return ['id'=>$row['public_id'],'invoice_number'=>$row['invoice_number'],'irn'=>$row['irn'],'status'=>'prepared','nrs_status'=>$row['nrs_status'],'payment_status'=>$row['payment_status'],'csid'=>null,'qr_code'=>$row['confirmed_at']?$row['qr_payload']:null,'signed_at'=>$row['signed_at'],'confirmed_at'=>$row['confirmed_at'],'nrs_issued'=>false];
}
function erpSiCreate(mysqli $db,array $client,array $input,string $key,string $kind): array {
    $org=(int)$client['organization_id'];$cid=(int)$client['client_id'];$keyHash=erpSiIdempotency($key);$digest=hash('sha256',erpSiJson(erpSiCanonical($input)));
    $db->begin_transaction();try {
        // Serialize all creates per organisation, including concurrent requests by different clients.
        $s=$db->prepare('SELECT id FROM organizations WHERE id=? FOR UPDATE');$s->bind_param('i',$org);$s->execute();$s->get_result()->fetch_assoc();$s->close();
        $s=$db->prepare('SELECT request_digest,original_response_json FROM erp_si_documents WHERE organization_id=? AND client_id=? AND document_kind=? AND idempotency_digest=?');$s->bind_param('iiss',$org,$cid,$kind,$keyHash);$s->execute();$existing=$s->get_result()->fetch_assoc();$s->close();
        if ($existing) {if(!hash_equals($existing['request_digest'],$digest)) throw new DomainException('Idempotency key was already used with a different request.',409);$db->commit();return json_decode($existing['original_response_json'],true,512,JSON_THROW_ON_ERROR);}
        $prepared=erpSiPrepare($input,firsOrganizationProfile($db,$org),erpSiResources(firsFetchResourceCatalogue($db)),$kind);$p=$prepared['payload'];
        if (in_array($p['invoice_type_code'],['380','384'],true)) foreach($p['billing_reference'] as $ref) {
            $s=$db->prepare("SELECT id FROM erp_si_documents WHERE organization_id=? AND irn=? AND issue_date=? AND document_kind='invoice' FOR UPDATE");$s->bind_param('iss',$org,$ref['irn'],$ref['issue_date']);$s->execute();$source=$s->get_result()->fetch_assoc();$s->close();if(!$source) erpSiError('billing_reference','Original invoice IRN and date must exist in the same organisation.');
        }
        $id='si_'.bin2hex(random_bytes(16));$number=$prepared['invoice_number'];$irn=$p['irn'];$day=$p['issue_date'];$json=erpSiJson($p);$validation=erpSiJson($prepared['validation']);$pay=$p['payment_status']??'PENDING';if($pay==='PARTIAL')erpSiError('payment_status','Create the invoice as PENDING then record a PARTIAL payment with an amount.');$paid=$pay==='PAID'?invoiceMoneyString(firsUblMinor($p['legal_monetary_total']['payable_amount'])):'0.00';
        $s=$db->prepare('INSERT INTO erp_si_documents(public_id,organization_id,client_id,document_kind,invoice_number,irn,issue_date,idempotency_digest,request_digest,payload_json,validation_json,payment_status,paid_amount) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $s->bind_param('siissssssssss',$id,$org,$cid,$kind,$number,$irn,$day,$keyHash,$digest,$json,$validation,$pay,$paid);$s->execute();$dbId=(int)$s->insert_id;$s->close();
        $path='/integrations/v1/invoices/'.$id;$result=['id'=>$id,'invoice_number'=>$number,'irn'=>$irn,'status'=>'prepared','nrs_status'=>'prepared','validation'=>$prepared['validation'],'links'=>['status'=>$path.'/nrs','submit'=>$path.'/submit','download'=>$path.'/download']];
        $response=erpSiJson($result);$s=$db->prepare('UPDATE erp_si_documents SET original_response_json=? WHERE id=?');$s->bind_param('si',$response,$dbId);$s->execute();$s->close();
        erpSiEvent($db,$dbId,'created','prepared');auditLog($db,null,$kind==='credit_note'?'erp_si.credit_created':'erp_si.document_created','ERP SI document prepared.',$org,erpSiJson(['si_document_id'=>$id,'si_internal_id'=>$dbId,'client_id'=>$cid]));$db->commit();return $result;
    }catch(Throwable $e){$db->rollback();if($e instanceof mysqli_sql_exception&&$e->getCode()===1062)throw new DomainException('Invoice number or IRN already exists.',409);throw $e;}
}
function erpSiPaymentBody(array $input): array {
    if (array_diff(array_keys($input),['payment_status','amount','reference'])) erpSiError('body','Unexpected payment field.');
    if (!is_string($input['payment_status']??null)) erpSiError('payment_status','Payment status is required.');
    if (isset($input['amount'])&&!is_int($input['amount'])&&!is_float($input['amount'])) erpSiError('amount','Amount must be numeric.');
    if (isset($input['reference'])&&(!is_string($input['reference'])||strlen($input['reference'])>120)) erpSiError('reference','Use a reference of at most 120 characters.');
    try {return nrsLifecyclePaymentBody($input['payment_status'],isset($input['amount'])?(float)$input['amount']:null,$input['reference']??null);}catch(InvalidArgumentException $e){erpSiError($input['payment_status']==='PARTIAL'?'amount':'payment_status',$e->getMessage());}
}
function erpSiMutate(mysqli $db,array $client,string $id,string $action,array $input=[],string $idempotencyKey=''): array {
    $org=(int)$client['organization_id'];$db->begin_transaction();try {
        $row=erpSiFind($db,$org,$id,true);$dbId=(int)$row['id'];$p=json_decode($row['payload_json'],true,512,JSON_THROW_ON_ERROR);
        if ($action==='submit') {
            if (in_array($row['nrs_status'],['prepared','awaiting_nrs_enablement'],true)) {
                // Only explicit, operator-reviewed sandbox runs may transmit; no production transport is introduced.
                $status='awaiting_nrs_enablement';
                try {nrsLifecycleGate(firsFetchPlatformSettings($db,true)['settings'],nrsLifecycleEnv(),$org,$p['business_id']); if(nrsOfficialCodePreflight($p,firsFetchResourceCatalogue($db))['passed']) $status='queued_sandbox';} catch(DomainException) {}
                if ($row['nrs_status']!==$status) {$s=$db->prepare('UPDATE erp_si_documents SET nrs_status=? WHERE id=?');$s->bind_param('si',$status,$dbId);$s->execute();$s->close();erpSiEvent($db,$dbId,'submit',$status);auditLog($db,null,'erp_si.status_changed','ERP SI submission queued or awaiting enablement.',$org,erpSiJson(['si_document_id'=>$id,'si_internal_id'=>$dbId,'nrs_status'=>$status]));}
                $row['nrs_status']=$status;
            }
        } else {
            if ($row['document_kind']!=='invoice') erpSiError('id','Payment updates apply to invoices only.');
            $body=erpSiPaymentBody($input);
            $paymentKey=erpSiIdempotency($idempotencyKey);$paymentDigest=hash('sha256',erpSiJson(erpSiCanonical($body)));$cid=(int)$client['client_id'];
            $s=$db->prepare('SELECT request_digest,response_json FROM erp_si_payment_requests WHERE document_id=? AND client_id=? AND key_digest=?');$s->bind_param('iis',$dbId,$cid,$paymentKey);$s->execute();$replay=$s->get_result()->fetch_assoc();$s->close();
            if($replay){if(!hash_equals($replay['request_digest'],$paymentDigest))throw new DomainException('Payment idempotency key was already used with a different request.',409);$db->commit();return json_decode($replay['response_json'],true,512,JSON_THROW_ON_ERROR);}
            $status=$body['payment_status'];$total=firsUblMinor($p['legal_monetary_total']['payable_amount']);$paid=firsUblMinor($row['paid_amount']);
            if ($status==='PARTIAL') {$paid+=firsUblMinor($body['amount']);if($paid>=$total)erpSiError('amount','Partial payment must be less than the remaining payable balance.');}
            if ($status==='PAID') $paid=$total;
            if (in_array($status,['PENDING','REJECTED'],true)&&$paid>0) erpSiError('payment_status','Cannot reset a recorded payment; use the originating ERP reversal process.');
            $amount=invoiceMoneyString($paid);$s=$db->prepare('UPDATE erp_si_documents SET payment_status=?,paid_amount=? WHERE id=?');$s->bind_param('ssi',$status,$amount,$dbId);$s->execute();$s->close();
            erpSiEvent($db,$dbId,'payment','recorded_local',$body);auditLog($db,null,'erp_si.payment_recorded','ERP SI payment status recorded; no native ledger posting.',$org,erpSiJson(['si_document_id'=>$id,'si_internal_id'=>$dbId,'payment_status'=>$status]));$row['payment_status']=$status;
            $response=erpSiStatus($row)+['nrs_update_payload'=>$body,'paid_amount'=>$amount];$responseJson=erpSiJson($response);
            $s=$db->prepare('INSERT INTO erp_si_payment_requests(document_id,client_id,key_digest,request_digest,response_json) VALUES(?,?,?,?,?)');$s->bind_param('iisss',$dbId,$cid,$paymentKey,$paymentDigest,$responseJson);$s->execute();$s->close();
        }
        $db->commit();return $response??erpSiStatus($row);
    }catch(Throwable $e){$db->rollback();throw $e;}
}
