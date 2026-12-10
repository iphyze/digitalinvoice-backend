<?php
declare(strict_types=1);
if (!defined('DI_FRONT_CONTROLLER')||DI_FRONT_CONTROLLER!==true){http_response_code(404);exit;}
require_once __DIR__.'/../../includes/nrsAppWebhook.php';
try {
    $token=substr($relativePath,strlen('/nrs/webhook/'));
    $allow=array_filter(array_map('trim',explode(',',(string)config('NRS_APP_WEBHOOK_IP_ALLOWLIST',''))));
    if(!configBool('NRS_APP_WEBHOOK_ENABLED',false)||!nrsAppWebhookAuthorised($token,clientIp(),(string)config('NRS_APP_WEBHOOK_PATH_TOKEN',''),$allow))jsonError('Route not found.',404);
    $event=nrsAppWebhookEvent(readJsonBody());$new=nrsAppWebhookStore($conn,$event);
    jsonSuccess(['data'=>['received'=>true,'duplicate'=>!$new]],200);
}catch(Throwable $e){$code=(int)$e->getCode();if($code<400||$code>599)$code=500;jsonError($code>=500?'Unable to store notification.':$e->getMessage(),$code);}
