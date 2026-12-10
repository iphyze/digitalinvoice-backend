<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
if(count($argv)!==2||!ctype_digit($argv[1])||(int)$argv[1]<1){fwrite(STDERR,"Usage: php scripts/processNrsAppWebhook.php EVENT_ID\n");exit(2);}
require_once __DIR__.'/../vendor/autoload.php';require_once __DIR__.'/../includes/connection.php';require_once __DIR__.'/../includes/firsIntegrationService.php';require_once __DIR__.'/../includes/nrsLifecycle.php';
try {
    if(!configBool('NRS_APP_WEBHOOK_ENABLED',false)||!configBool('NRS_APP_WEBHOOK_SANDBOX_WORKER_ENABLED',false))throw new DomainException('APP sandbox worker disabled.',403);
    $env=nrsLifecycleEnv();$org=(int)$env['NRS_SANDBOX_ORGANIZATION_ID'];$business=$env['NRS_SANDBOX_BUSINESS_ID'];$settings=firsFetchPlatformSettings($conn,true)['settings'];nrsLifecycleGate($settings,$env,$org,$business);
    $id=(int)$argv[1];encryptSensitiveSetting('nrs-app-pull:'.$id,'probe');
    $conn->begin_transaction();try{$s=$conn->prepare('SELECT * FROM nrs_app_webhook_events WHERE id=? FOR UPDATE');$s->bind_param('i',$id);$s->execute();$event=$s->get_result()->fetch_assoc();$s->close();if(!$event||!in_array($event['state'],['pending','acknowledged'],true))throw new DomainException('Event already processed or requires review.',409);
        // ACK only the transmitting notification. Other messages are stored as informational events, not echoed.
        if($event['message']!=='TRANSMITTING'){$s=$conn->prepare("UPDATE nrs_app_webhook_events SET state='recorded',processed_at=NOW() WHERE id=?");$s->bind_param('i',$id);$s->execute();$s->close();$conn->commit();echo "Recorded informational event.\n";exit;}
        $previous=$event['state'];$running=$previous==='pending'?'ack_running':'pull_running';$s=$conn->prepare('UPDATE nrs_app_webhook_events SET state=?,attempt_count=attempt_count+1 WHERE id=?');$s->bind_param('si',$running,$id);$s->execute();$s->close();$conn->commit();
    }catch(Throwable $e){$conn->rollback();throw $e;}
    $state=$running.'_review';$evidence=null;$error='Provider outcome unverified; reconcile before any retry.';
    try{
        $op=$previous==='pending'?'transmit_ack':'transmit_pull';$r=nrsSandboxRequest($settings,$env,$op,$op==='transmit_ack'?['irn'=>$event['irn']]:[]);
        $body=$r['data']??[];$code=$body['code']??null;$data=$body['data']??null;
        if((int)($r['status']??0)===200&&(string)$code==='200'&&!isset($body['error'])&&empty($body['errors'])&&is_array($data)&&($data['ok']??true)!==false){
            if($op==='transmit_ack'&&($data['ok']??null)===true){$state='acknowledged';$error=null;}
            elseif($op==='transmit_pull'){$state='pulled';$error=null;$evidence=encryptSensitiveSetting('nrs-app-pull:'.$id,json_encode(nrsLifecycleRedact($r,[$settings['firs_api_key'],$settings['firs_secret_key']]),JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));}
        }
    }catch(Throwable $e){}
    $conn->begin_transaction();try{$s=$conn->prepare('UPDATE nrs_app_webhook_events SET state=?,last_error=?,pull_evidence_ciphertext=COALESCE(?,pull_evidence_ciphertext),processed_at=NOW() WHERE id=? AND state=?');$s->bind_param('sssis',$state,$error,$evidence,$id,$running);$s->execute();if($s->affected_rows!==1)throw new RuntimeException('APP event claim lost.');$s->close();auditLog($conn,null,'nrs.app_webhook_processed','NRS APP sandbox event processed or requires review.',null,json_encode(['event_id'=>$id,'state'=>$state]));$conn->commit();}catch(Throwable $e){$conn->rollback();throw $e;}
    echo $state.PHP_EOL;if(str_ends_with($state,'_review'))exit(1);
}catch(Throwable $e){fwrite(STDERR,'APP event blocked: '.($e instanceof DomainException?$e->getMessage():get_class($e)).PHP_EOL);exit(1);}
