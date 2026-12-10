<?php
declare(strict_types=1);
if (!defined('DI_FRONT_CONTROLLER') || DI_FRONT_CONTROLLER !== true) {http_response_code(404);exit;}
require_once __DIR__.'/../../includes/connection.php';
require_once __DIR__.'/../../includes/erpSiService.php';
require_once __DIR__.'/../../includes/firsIntegrationService.php';
require_once __DIR__.'/../../includes/erpSiPdf.php';
try {
    if(!configBool('ERP_INTEGRATIONS_ENABLED',false))throw new DomainException('ERP API access is not enabled.',503);
    $path=$relativePath; $method=strtoupper($_SERVER['REQUEST_METHOD']??'GET');
    if($method==='POST'&&in_array($path,['/integrations/v1/invoices','/integrations/v1/credit-notes'],true)){
        $kind=$path==='/integrations/v1/credit-notes'?'credit_note':'invoice';$client=erpAuthoriseScope($conn,$kind==='credit_note'?'credit_notes.write':'invoices.write');
        jsonSuccess(['data'=>erpSiCreate($conn,$client,readJsonBody(),requestHeader('Idempotency-Key')??'',$kind)],201);
    }
    if($method==='GET'&&preg_match('~^/integrations/v1/resources/([a-z-]+)$~D',$path,$m)){
        erpAuthoriseScope($conn,'resources.read');$key=erpSiResourceNames()[$m[1]]??null;if(!$key)throw new DomainException('Resource not found.',404);
        foreach(erpSiResources(firsFetchResourceCatalogue($conn)) as $r)if($r['key']===$key){jsonSuccess(['data'=>['name'=>$m[1],'source'=>$r['status']==='synced'?'nrs_sandbox_cache':'nrs_documentation_excerpt','retrieved_at'=>$r['synced_at']??null,'entries'=>$r['payload']]]);}
        throw new DomainException('Reference data unavailable.',503);
    }
    if(!preg_match('~^/integrations/v1/invoices/(si_[a-f0-9]{32})/(submit|nrs|download|payment)$~D',$path,$m))throw new DomainException('ERP SI route not found.',404);
    [$all,$id,$action]=$m;
    if($method==='POST'&&$action==='submit'){
        // A credit-note submit uses its own write scope; never reveal another tenant's record.
        // The separate nrs:read scope is not needed to submit a document already created by this client.
        $client=erpAuthoriseScope($conn,'invoices.write');
        $row=erpSiFind($conn,(int)$client['organization_id'],$id);
        if($row['document_kind']==='credit_note')erpAuthoriseScope($conn,'credit_notes.write');
        jsonSuccess(['data'=>erpSiMutate($conn,$client,$id,'submit')],202);
    }
    if($method==='PATCH'&&$action==='payment'){
        $client=erpAuthoriseScope($conn,'payments.write');
        jsonSuccess(['data'=>erpSiMutate($conn,$client,$id,'payment',readJsonBody(),requestHeader('Idempotency-Key')??'')]);
    }
    if($method==='GET'&&in_array($action,['nrs','download'],true)){
        $client=erpAuthoriseScope($conn,$action==='nrs'?'nrs:read':'invoices:read');$org=(int)$client['organization_id'];$row=erpSiFind($conn,$org,$id);
        if($action==='nrs'){$s=$conn->prepare('SELECT event_type,outcome,created_at FROM erp_si_events WHERE document_id=? ORDER BY id');$dbId=(int)$row['id'];$s->bind_param('i',$dbId);$s->execute();$events=$s->get_result()->fetch_all(MYSQLI_ASSOC);$s->close();jsonSuccess(['data'=>erpSiStatus($row)+['timeline'=>$events]]);}
        $format=$_GET['format']??'json';if(!in_array($format,['json','pdf'],true))erpSiError('format','Use json or pdf.');
        if($row['document_kind']==='credit_note')erpAuthoriseScope($conn,'credit_notes:read');
        $raw=$row['downloaded_json']!==null?decryptSensitiveSetting('erp-si-download:'.(int)$row['id'],$row['downloaded_json']):$row['payload_json'];
        $p=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
        if($format==='json')jsonSuccess(['data'=>['invoice'=>$p,'nrs_status'=>$row['nrs_status'],'environment'=>$row['confirmed_at']?'sandbox':null,'nrs_issued'=>false]]);
        $pdf=erpSiPdf($p,$row);header('Content-Type: application/pdf');header('Content-Disposition: attachment; filename="'.$row['invoice_number'].'.pdf"');header('Content-Length: '.strlen($pdf));echo $pdf;exit;
    }
    throw new DomainException('Method not supported.',405);
}catch(ErpSiValidationException $e){jsonError($e->getMessage(),422,['error'=>'validation_failed','errors'=>$e->errors]);}
catch(Throwable $e){$code=(int)$e->getCode();if($code<400||$code>599)$code=500;if($code>=500)error_log('ERP SI route failure: '.get_class($e));jsonError($code===500?'Unable to process ERP SI request.':$e->getMessage(),$code,['error'=>match($code){403=>'insufficient_scope',409=>'conflict',404=>'not_found',503=>'unavailable',default=>'request_failed'}]);}
