<?php
declare(strict_types=1);

/** NRS v1.1 QR guide: RSA PKCS#1 v1.5 (openssl pkeyutl default), JSON, Base64. */
function nrsQrKeyBundle(array $bundle): array
{
    $business = $bundle['business_id'] ?? null;
    $public = $bundle['public_key'] ?? null;
    $certificate = $bundle['certificate'] ?? null;
    if (!is_string($business) || !preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/iD',$business)
        || !is_string($public) || strlen($public)>8192 || !is_string($certificate) || strlen($certificate)>4096
        || $certificate==='' || base64_decode($certificate,true)===false || preg_match('/\s/',$certificate)) {
        throw new DomainException('Provide the issued Business ID and both values from the NRS cryptographic keys file.',422);
    }
    $pem=base64_decode($public,true);
    $key=$pem===false?false:openssl_pkey_get_public($pem);
    $details=$key===false?false:openssl_pkey_get_details($key);
    if (!$details || $details['type']!==OPENSSL_KEYTYPE_RSA || $details['bits']!==2048
        || !str_starts_with($pem,'-----BEGIN PUBLIC KEY-----')) {
        throw new DomainException('NRS public key must be the Base64-encoded RSA public key from the portal.',422);
    }
    return ['business_id'=>$business,'public_key'=>$public,'certificate'=>$certificate];
}
function nrsQrGenerate(string $irn, int $timestamp, array $bundle): string
{
    $bundle=nrsQrKeyBundle($bundle);
    if (!preg_match('/^[A-Za-z0-9]{1,60}-[A-Za-z0-9]{8}-[0-9]{8}$/D',$irn) || $timestamp<=0) throw new DomainException('Invalid NRS QR IRN or timestamp.',422);
    $key=openssl_pkey_get_public(base64_decode($bundle['public_key'],true));
    $json=json_encode(['irn'=>$irn.'.'.$timestamp,'certificate'=>$bundle['certificate']],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    $details=openssl_pkey_get_details($key);
    if (strlen($json)>intdiv($details['bits']+7,8)-11) throw new DomainException('NRS QR data exceeds the RSA key capacity. Check the issued cryptographic keys.',422);
    if (!openssl_public_encrypt($json,$encrypted,$key,OPENSSL_PKCS1_PADDING)) throw new RuntimeException('NRS QR encryption failed.');
    return base64_encode($encrypted);
}
function nrsQrForSandboxSign(array $settings, string $business, string $irn, int $timestamp): string
{
    $raw=$settings['firs_sandbox_qr_keys']??'';
    if (!is_string($raw)||$raw==='') throw new DomainException('Configure sandbox cryptographic keys in Platform → FIRS/MBS before signing.',422);
    $bundle=json_decode($raw,true);
    if (!is_array($bundle) || !hash_equals($business,(string)($bundle['business_id']??''))) throw new DomainException('Sandbox cryptographic keys do not belong to this Business ID.',422);
    return nrsQrGenerate($irn,$timestamp,nrsQrPortalBundle($bundle,'sandbox',$business));
}
/** QR is an encrypted verification reference, not a JAdES signature or clearance proof. */
function nrsQrSandboxView(array $row,array $event): ?array
{
    if (!in_array($row['state']??'',['confirmed','download_running','downloaded'],true) || ($event['operation']??'')!=='sign' || ($event['outcome']??'')!=='accepted') return null;
    $data=$event['evidence']??[];
    $qr=$data['qr']??[];
    $irn=$row['irn']??'';
    if (!is_string($irn)||$irn===''||($qr['irn']??null)!==$irn||($data['request']['irn']??null)!==$irn||($qr['source']??'')!=='nrs-v1.1-rsa' || !is_int($qr['timestamp']??null)||$qr['timestamp']<=0) return null;
    $payload=$qr['payload']??null;
    if (!is_string($payload)||!preg_match('/^[A-Za-z0-9+\/]+={0,2}$/D',$payload)) return null;
    $decoded=base64_decode($payload,true);
    if ($decoded===false||strlen($decoded)<256||strlen($decoded)>512||base64_encode($decoded)!==$payload) return null;
    $at=$event['created_at']??'';
    if (!is_string($at)||trim($at)==='') return null;
    $csid=$data['response']['data']['data']['csid']??$data['response']['data']['data']['CSID']??null;
    return ['verified'=>false,'sandbox_signed'=>true,'environment'=>'sandbox','irn'=>$irn,'csid'=>is_string($csid)&&$csid!==''&&strlen($csid)<=512&&$csid!=='[REDACTED]'?$csid:null,'qr_payload'=>$payload,'signed_at'=>$at];
}

const NRS_FORBIDDEN_QR_FINGERPRINT = '962f9ec0581a96560486e8bd53ee9adfb070ffd20c56af6336bd70761990aa29';
function nrsQrFingerprint(array $bundle): string {
    $bundle=nrsQrKeyBundle($bundle);
    $details=openssl_pkey_get_details(openssl_pkey_get_public(base64_decode($bundle['public_key'],true)));
    return hash('sha256',$details['key']);
}
// SHA-256 of decoded certificate bytes from both examples in the NRS v1.1 QR guide.
const NRS_FORBIDDEN_QR_CERT_FINGERPRINTS = [
    '1e040fe0d356ec4e4f65279d3051acd2853217dd5e4c3e5c30561bbcff3c4e71',
    '8200be253bf40a520554e389b69bb03b2be443a1ebf1fa603c9a798b9f596ac0',
];
function nrsQrCertFingerprint(array $bundle): string {
    $bundle=nrsQrKeyBundle($bundle);
    return hash('sha256',base64_decode($bundle['certificate'],true));
}
function nrsQrPortalBundle(array $bundle, string $environment='production', ?string $expectedBusiness=null): array {
    $bundle=nrsQrKeyBundle($bundle);
    if (in_array(nrsQrCertFingerprint($bundle),NRS_FORBIDDEN_QR_CERT_FINGERPRINTS,true)) {
        throw new DomainException('The certificate matches an example in the NRS documentation. Use the certificate downloaded from the supplier’s TEST MODE account. If it still matches, contact NRS to verify the taxpayer certificate.',422);
    }
    if ($environment==='sandbox' && $expectedBusiness!==null && $expectedBusiness!=='' && !hash_equals($expectedBusiness,$bundle['business_id'])) {
        throw new DomainException('Sandbox QR Business ID must match NRS_SANDBOX_BUSINESS_ID.',422);
    }
    // Public encryption keys can be reused by an authority. A matching public key alone
    // is not proof that the enclosed taxpayer certificate belongs to Test Business.
    // Permit this case only in the explicitly bound sandbox; production remains blocked.
    if (hash_equals(NRS_FORBIDDEN_QR_FINGERPRINT,nrsQrFingerprint($bundle)) &&
        ($environment!=='sandbox' || !$expectedBusiness || !hash_equals($expectedBusiness,$bundle['business_id']))) {
        throw new DomainException('This public key also appears in the NRS documentation. It requires a distinct portal certificate and the matching configured sandbox Business ID; production use is blocked.',422);
    }
    return $bundle;
}
function nrsParseIrnTemplate(string $template): string {
    if (!preg_match('/^\{\{invoice_id(?:\([^{}]*\))?\}\}-([A-Za-z0-9]{8})-\{\{YYYYMMDD(?:\(e\.g:\s*[0-9]{8}\))?\}\}$/D',trim($template),$m)) throw new DomainException('Paste the IRN Template from My Account → API Integration.',422);
    return $m[1];
}
