<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/../includes/connection.php';
require_once __DIR__.'/../includes/erpSiSandboxWorker.php';
try {
    $docs=[];$out=null;foreach(array_slice($argv,1) as $arg){if(str_starts_with($arg,'--out='))$out=substr($arg,6);elseif(preg_match('/^--document=(invoice|credit_note):([1-9][0-9]*)$/D',$arg,$m))$docs[]=[$m[1],(int)$m[2]];elseif(preg_match('/^--document=erp:(si_[a-f0-9]{32})$/D',$arg,$m))$docs[]=['erp',$m[1]];else throw new InvalidArgumentException('Invalid argument.');}
    if(!$out||!$docs||file_exists($out))throw new InvalidArgumentException('Specify a new private output directory and at least one --document.');
    $env=nrsLifecycleEnv();$org=(int)$env['NRS_SANDBOX_ORGANIZATION_ID'];$settings=firsFetchPlatformSettings($conn,true)['settings'];nrsLifecycleGate($settings,$env,$org,$env['NRS_SANDBOX_BUSINESS_ID']);
    if(($env['NRS_SANDBOX_EVIDENCE_MODE']??'')!=='1')throw new DomainException('Dedicated sandbox evidence mode required.',403);
    $profile=firsOrganizationProfile($conn,$org);$files=[];$items=[];$resources=firsFetchResourceCatalogue($conn);$sets=nrsOfficialCatalogueSets($resources);
    foreach($docs as [$kind,$id]){
        $sign=[];$confirm=[];$downloadHash=null;$updates=[];
        if($kind==='erp'){
            $row=erpSiFind($conn,$org,$id);$rid=(int)$row['id'];if(!in_array($row['nrs_status'],['confirmed','downloaded'],true))throw new DomainException('ERP document is not confirmed.',422);
            $s=$conn->prepare("SELECT event_type,details_json FROM erp_si_events WHERE document_id=? AND outcome='accepted' ORDER BY id");$s->bind_param('i',$rid);$s->execute();$events=$s->get_result()->fetch_all(MYSQLI_ASSOC);$s->close();
            foreach($events as $event){$op=$event['event_type'];$cipher=json_decode($event['details_json'],true)['evidence_ciphertext']??null;if(!$cipher)continue;$proof=json_decode(decryptSensitiveSetting('erp-si-evidence:'.$rid.':'.$op,$cipher),true,512,JSON_THROW_ON_ERROR);if($op==='sign')$sign=$proof;elseif($op==='confirm')$confirm=$proof;elseif($op==='download')$downloadHash=$proof['download_sha256']??null;elseif($op==='payment')$updates[]=$proof;}
            if(($sign['qr']['payload']??null)!==$row['qr_payload'])throw new DomainException('Stored QR differs from the accepted signing event.',422);
        }else{
            $row=nrsLifecycleRow($conn,$org,$kind,$id);if(!$row||!in_array($row['state'],['confirmed','downloaded'],true))throw new DomainException('Native document is not confirmed.',422);
            foreach(nrsLifecycleEvidence($conn,$org,$kind,$id) as $event){if($event['outcome']!=='accepted')continue;$proof=$event['evidence'];if($event['operation']==='sign')$sign=$proof;elseif($event['operation']==='confirm')$confirm=$proof;elseif($event['operation']==='download'&&is_array($proof['downloaded_document']??null))$downloadHash=hash('sha256',nrsWireJson($proof['downloaded_document']));}
        }
        [$raw,$e]=nrsEvidenceExportRecord($sign,$confirm,$profile,$env,$settings);if($e['irn']!==$row['irn'])throw new DomainException('Stored IRN mismatch.',422);
        foreach($updates as $proof)$e['update_responses'][]=nrsEvidenceExportPayment($proof,$e['irn'],$e['confirmed_at']);
        if(nrsLifecycleRedact($e,nrsEvidenceSecrets($settings))!==$e)throw new DomainException('Evidence contains sensitive values.',422);
        if($downloadHash){$e['download_verified']=true;$e['download_sha256']=$downloadHash;}
        $irn=$e['irn'];if(!preg_match('/^[A-Za-z0-9]{1,60}-[A-Za-z0-9]{8}-[0-9]{8}$/D',$irn)||isset($files[$irn.'.signed-payload.json']))throw new DomainException('Invalid or duplicate IRN.',422);
        $p=json_decode($raw,true);$pf=$irn.'.signed-payload.json';$ef=$irn.'.evidence.json';$files[$pf]=$raw;$files[$ef]=nrsWireJson($e);$items[]=['irn'=>$irn,'payload_file'=>$pf,'evidence_file'=>$ef,'payload_sha256'=>hash('sha256',$raw),'evidence_sha256'=>hash('sha256',$files[$ef])];
    }
    // Public code-list labels only; no taxpayer resource records or credentials.
    $labels=[];foreach(array_keys($sets) as $key)$labels[]=['key'=>$key,'payload'=>array_values(array_map(fn($v)=>array_intersect_key($v,array_flip(['code','label','state_code','description'])),$sets[$key]??[]))];
    $files['resources.json']=nrsWireJson(['lists'=>$labels]);$files['manifest.json']=nrsWireJson(['environment'=>'sandbox','nrsIssued'=>false,'documents'=>$items,'resources_sha256'=>hash('sha256',$files['resources.json'])]);
    if(!mkdir($out,0700,true))throw new RuntimeException('Cannot create output folder.');foreach($files as $name=>$bytes){if(file_put_contents($out.DIRECTORY_SEPARATOR.$name,$bytes,LOCK_EX)!==strlen($bytes))throw new RuntimeException('Evidence write failed. Discard partial folder.');@chmod($out.DIRECTORY_SEPARATOR.$name,0600);}echo count($items)." confirmed sandbox documents exported.\n";
}catch(Throwable $e){fwrite(STDERR,($e instanceof DomainException||$e instanceof InvalidArgumentException?$e->getMessage():'Evidence export stopped; check saved sign/confirm evidence and output path.').PHP_EOL);exit(1);}
