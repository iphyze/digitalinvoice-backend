<?php
declare(strict_types=1);
require_once __DIR__.'/security.php';
function nrsAppWebhookAuthorised(string $token,string $ip,string $expected,array $allow): bool {
    if(!preg_match('/^[A-Za-z0-9_-]{43,128}$/D',$expected)||!hash_equals($expected,$token)||!$allow)return false;
    foreach($allow as $cidr){$cidr=trim($cidr);if($cidr===$ip||clientIpInCidr($ip,$cidr))return true;}return false;
}
function nrsAppWebhookEvent(array $data): array {
    $irn=$data['irn']??null;$message=$data['message']??null;
    if(!is_string($irn)||!preg_match('/^[A-Za-z0-9]{1,60}-[A-Za-z0-9]{8}-[0-9]{8}$/D',$irn)||!in_array($message,['TRANSMITTING','TRANSMITTED','ACKNOWLEDGED','FAILED'],true))throw new DomainException('Invalid NRS webhook event.',422);
    $date=DateTimeImmutable::createFromFormat('!Ymd',substr($irn,-8));if(!$date||$date->format('Ymd')!==substr($irn,-8))throw new DomainException('Invalid NRS webhook IRN date.',422);
    return ['irn'=>$irn,'message'=>$message,'digest'=>hash('sha256',$irn."\0".$message)];
}
function nrsAppWebhookUrl(): ?string {
    $base=rtrim((string)config('NRS_APP_WEBHOOK_PUBLIC_BASE_URL',''),'/');$token=(string)config('NRS_APP_WEBHOOK_PATH_TOKEN','');
    $parts=parse_url($base);if(!is_array($parts)||($parts['scheme']??'')!=='https'||empty($parts['host'])||isset($parts['user'])||isset($parts['pass'])||isset($parts['query'])||isset($parts['fragment'])||!preg_match('/^[A-Za-z0-9_-]{43,128}$/D',$token))return null;
    return $base.'/nrs/webhook/'.$token;
}
function nrsAppWebhookStore(mysqli $db,array $event): bool {
    $db->begin_transaction();try {
        $s=$db->prepare('INSERT INTO nrs_app_webhook_events(irn,message,event_digest) VALUES(?,?,?) ON DUPLICATE KEY UPDATE id=id');$s->bind_param('sss',$event['irn'],$event['message'],$event['digest']);$s->execute();$new=$s->affected_rows===1;$s->close();
        if($new)auditLog($db,null,'nrs.app_webhook_received','NRS APP transmission event received.',null,json_encode(['irn'=>$event['irn'],'message'=>$event['message']],JSON_THROW_ON_ERROR));
        $db->commit();return $new;
    }catch(Throwable $e){$db->rollback();throw $e;}
}
