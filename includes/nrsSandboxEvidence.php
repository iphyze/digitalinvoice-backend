<?php
declare(strict_types=1);
require_once __DIR__.'/nrsQr.php';
require_once __DIR__.'/nrsClient.php';

/** Only onboarding mode is restricted to the supplier's own taxpayer account. */
function nrsEvidenceSupplier(array $p,array $profile,array $env,array $settings): void {
    $supplier=$p['accounting_supplier_party']??[];
    $name='Teecoms Integrated Solutions Limited';
    $tin=(string)($profile['tax_identification_number']??'');
    $business=(string)($profile['nrs_business_id']??'');
    $service=(string)($profile['nrs_service_id']??'');
    if (($profile['name']??'')!==$name || ($supplier['party_name']??'')!==$name || $tin==='' || ($supplier['tin']??'')!==$tin || $business==='' || ($p['business_id']??'')!==$business || ($env['NRS_SANDBOX_BUSINESS_ID']??'')!==$business || ($profile['integration_environment']??'')!=='sandbox' || $service!== (explode('-', (string)($p['irn']??''))[1]??'') || nrsParseIrnTemplate((string)($settings['firs_irn_template']??''))!==$service) {
        throw new DomainException('Sandbox evidence supplier, taxpayer IDs, IRN template and test workspace must match the configured Teecoms profile.',422);
    }
}
function nrsEvidenceSecrets(array $settings): array {
    $secrets=[$settings['firs_api_key']??'', $settings['firs_secret_key']??''];
    $bundle=json_decode((string)($settings['firs_sandbox_qr_keys']??''),true);
    if (is_array($bundle)) foreach (['public_key','certificate'] as $field) $secrets[]=$bundle[$field]??'';
    return $secrets;
}
function nrsEvidenceExactBytes(array $p,array $settings): string {
    $reject=function(array $value) use (&$reject): void { foreach($value as $k=>$v){if(preg_match('/^(?:headers?|iv_hex|pub)$/i',(string)$k))throw new DomainException('Transport fields are forbidden in signed payload exports.',422);if(is_array($v))$reject($v);} };
    $reject($p);
    $raw=nrsWireJson($p);
    if(nrsLifecycleRedact($p,nrsEvidenceSecrets($settings))!==$p) throw new DomainException('Sensitive fields are not permitted in public evidence payloads.',422);
    return $raw;
}
function nrsEvidenceQrBundle(array $settings,string $business,string $irn): array {
    $bundle=nrsQrPortalBundle(json_decode((string)($settings['firs_sandbox_qr_keys']??''),true)??[],'sandbox',$business);
    if($bundle['business_id']!==$business) throw new DomainException('QR key Business ID does not match the supplier.',422);
    // Exercise encryption before the durable sign claim (including RSA capacity).
    nrsQrGenerate($irn,time(),$bundle);
    return $bundle;
}
function nrsEvidenceSignRecord(array $p,array $result,array $bundle,string $raw): array {
    if (($result['status']??null)!==201 || (string)($result['data']['code']??'')!=='201' || ($result['data']['data']['ok']??null)!==true) throw new DomainException('Onboarding evidence requires the documented NRS sign success.',422);
    if (nrsWireJson($p)!==$raw || ($bundle['business_id']??null)!==($p['business_id']??null)) throw new DomainException('Signing request or supplier key identity mismatch.',422);
    $bundle=nrsQrPortalBundle($bundle,'sandbox',$p['business_id']);
    $ts=time();
    return ['signed_payload_bytes'=>$raw,'payload_sha256'=>hash('sha256',$raw),'signed_at'=>gmdate('c',$ts),'sign_response'=>['code'=>201,'data'=>['ok'=>true]],'qr'=>['irn'=>$p['irn'],'timestamp'=>$ts,'source'=>'nrs-v1.1-rsa','payload'=>nrsQrGenerate($p['irn'],$ts,$bundle),'key_fingerprint'=>nrsQrFingerprint($bundle),'cert_fingerprint'=>nrsQrCertFingerprint($bundle)]];
}
function nrsEvidenceConfirmRecord(array $result,string $irn): array {
    if (!nrsLifecycleAccepted('confirm',$result,$irn)) throw new DomainException('NRS confirmation is not accepted.',422);
    return ['confirm_response'=>['code'=>200,'data'=>array_intersect_key($result['data']['data'],array_flip(['issue_date','due_date','sync_date','payment_status','transmitted','delivered']))],'confirmed_at'=>gmdate('c')];
}
/** Only explicit allowlisted evidence metadata leaves the encrypted database. */
function nrsEvidenceExportRecord(array $sign,array $confirm,array $profile,array $env,array $settings): array {
    $raw=$sign['signed_payload_bytes']??'';
    $p=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
    nrsEvidenceSupplier($p,$profile,$env,$settings);
    if(nrsEvidenceExactBytes($p,$settings)!==$raw || !hash_equals(hash('sha256',$raw),(string)($sign['payload_sha256']??''))) throw new DomainException('Signed payload digest or encoding mismatch.',422);
    $qr=$sign['qr']??[];$fingerprint=$qr['key_fingerprint']??'';$certFingerprint=$qr['cert_fingerprint']??'';
    $bundle=nrsEvidenceQrBundle($settings,$p['business_id'],$p['irn']);
    if(!is_string($fingerprint)||!hash_equals(nrsQrFingerprint($bundle),$fingerprint)||!is_string($certFingerprint)||!hash_equals(nrsQrCertFingerprint($bundle),$certFingerprint)||($qr['irn']??null)!==$p['irn']||!preg_match('/^[A-Za-z0-9+\/]{342}==$/D',$qr['payload']??'')||($qr['timestamp']??0)<=0||strtotime($sign['signed_at']??'')!==$qr['timestamp']) throw new DomainException('QR provenance mismatch; reconcile with the original supplier key.',422);
    if(($sign['sign_response']??[])!==['code'=>201,'data'=>['ok'=>true]]||!nrsLifecycleAccepted('confirm',['status'=>200,'data'=>$confirm['confirm_response']??[]],$p['irn'])||!strtotime($confirm['confirmed_at']??'')||strtotime($confirm['confirmed_at'])<$qr['timestamp']) throw new DomainException('Successful sign and confirm are required.',422);
    $e=['irn'=>$p['irn'],'invoice_type_code'=>$p['invoice_type_code'],'supplier_tin'=>$p['accounting_supplier_party']['tin'],'business_id'=>$p['business_id'],'environment'=>'sandbox','signed_at'=>$sign['signed_at'],'sign_response'=>$sign['sign_response'],'confirmed_at'=>$confirm['confirmed_at'],'confirm_response'=>nrsEvidenceConfirmRecord(['status'=>200,'data'=>$confirm['confirm_response']],$p['irn'])['confirm_response'],'update_responses'=>[],'download_verified'=>false,'qr_payload'=>$qr['payload'],'qr_timestamp'=>$qr['timestamp'],'qr_key_fingerprint'=>$fingerprint,'qr_cert_fingerprint'=>$certFingerprint,'payload_sha256'=>$sign['payload_sha256']];
    // Refuse accidental export of any configured secret, even in free-text fields.
    if(nrsLifecycleRedact($e,nrsEvidenceSecrets($settings))!==$e) throw new DomainException('Evidence contains sensitive values.',422);
    return [$raw,$e];
}

/** Allowlisted accepted update evidence; no arbitrary provider fields or headers. */
function nrsEvidencePaymentRecord(array $body,array $result,string $irn): array {
    if(!nrsLifecycleAccepted('update',$result,$irn)||($result['data']['data']['ok']??null)!==true) throw new DomainException('Documented NRS payment update success is required.',422);
    $request=nrsLifecyclePaymentBody($body['payment_status'],isset($body['amount'])?(float)$body['amount']:null);
    // References may contain private payment details; intentionally omit them from public proof.
    return ['request'=>$request,'response'=>['code'=>200,'data'=>['ok'=>true]],'updated_at'=>gmdate('c')];
}
function nrsEvidenceExportPayment(array $proof,string $irn,string $confirmedAt): array {
    $request=$proof['request']??[];
    $record=nrsEvidencePaymentRecord($request,['status'=>200,'data'=>$proof['response']??[]],$irn);
    $at=$proof['updated_at']??'';
    if(!is_string($at)||!strtotime($at)||strtotime($at)<strtotime($confirmedAt)) throw new DomainException('Payment evidence predates confirmation.',422);
    $record['updated_at']=$at;
    return $record;
}
