<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$action=$argv[1]??'';$org=$argv[2]??'';$id=$argv[3]??'';
$record=$action==='record-payment';
$validRecord=(count($argv)===6&&($argv[4]??'')==='PARTIAL'&&preg_match('/^[0-9]+(?:\.[0-9]{1,2})?$/D',$argv[5]))||(count($argv)===5&&($argv[4]??'')==='PAID');
if(!in_array($action,['advance','payment','record-payment'],true)||!ctype_digit($org)||!preg_match('/^si_[a-f0-9]{32}$/D',$id)||($record?!$validRecord:count($argv)!==4)){fwrite(STDERR,"Usage: php scripts/erpSiSandboxWorker.php advance|payment ORGANIZATION_ID SI_ID OR record-payment ORGANIZATION_ID SI_ID PARTIAL AMOUNT|PAID\n");exit(2);}
require_once __DIR__.'/../vendor/autoload.php';require_once __DIR__.'/../includes/connection.php';require_once __DIR__.'/../includes/erpSiSandboxWorker.php';
try{
    if($record){
        $row=erpSiFind($conn,(int)$org,$id);$p=json_decode($row['payload_json'],true,512,JSON_THROW_ON_ERROR);[$settings,$env]=erpSiSandboxSettings($conn,(int)$org,$p['business_id']);
        if(($env['NRS_SANDBOX_EVIDENCE_MODE']??'')!=='1'||!in_array($row['nrs_status'],['confirmed','downloaded'],true)||$p['invoice_type_code']!=='381')throw new DomainException('Only confirmed commercial invoices in evidence mode are eligible.',403);
        nrsEvidenceSupplier($p,firsOrganizationProfile($conn,(int)$org),$env,$settings);
        $cid=(int)$row['client_id'];$o=(int)$org;$s=$conn->prepare('SELECT allowed_scopes FROM erp_oauth_clients WHERE id=? AND organization_id=? AND is_active=1 AND revoked_at IS NULL');$s->bind_param('ii',$cid,$o);$s->execute();$c=$s->get_result()->fetch_assoc();$s->close();if(!$c||!in_array('payments.write',explode(' ',$c['allowed_scopes']),true))throw new DomainException('Originating client requires payments.write.',403);
        $body=['payment_status'=>$argv[4]];if($argv[4]==='PARTIAL')$body['amount']=(float)$argv[5];
        $result=erpSiMutate($conn,['organization_id'=>$o,'client_id'=>$cid],$id,'payment',$body,'nrs-evidence-payment-'.$argv[4]);
    }else $result=$action==='advance'?erpSiSandboxAdvance($conn,(int)$org,$id):erpSiSandboxPayment($conn,(int)$org,$id);
    echo erpSiJson($result).PHP_EOL;if(isset($result['nrs_error'])||($result['outcome']??'')==='needs_review')exit(1);
}catch(Throwable $e){fwrite(STDERR,'Sandbox step blocked or requires review. '.($e instanceof DomainException?$e->getMessage():get_class($e)).PHP_EOL);exit(1);}
