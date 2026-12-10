<?php
declare(strict_types=1);
if (!defined('DI_FRONT_CONTROLLER') || DI_FRONT_CONTROLLER !== true) { http_response_code(404); exit; }
require_once __DIR__.'/../../includes/connection.php';
require_once __DIR__.'/../../includes/permissions.php';
require_once __DIR__.'/../../includes/firsIntegrationService.php';
require_once __DIR__.'/../../includes/nrsLifecycle.php';
try {
    $write=($_SERVER['REQUEST_METHOD'] ?? '')==='POST';
    $download=isset($_GET['download']) && $_GET['download']==='1' && !$write;
    $body=$write?readJsonBody():$_GET;
    $kind=(string)($body['document_kind'] ?? ''); $id=(int)($body['document_id'] ?? 0);
    if (!in_array($kind,['invoice','credit_note'],true)) throw new DomainException('Invalid document kind.',422);
    $permission=($kind==='invoice'?'invoices':'credit_notes').($write?'.approve':'.view');
    $user=requirePermission($permission,true); $org=(int)$user['organization_id'];
    $local=nrsLifecycleLocal($conn,$org,$kind,$id);
    $env=nrsLifecycleEnv(); $enabled=false;
    if (($env['NRS_SANDBOX_LIFECYCLE_ENABLED'] ?? '')==='1' && (string)$org===($env['NRS_SANDBOX_ORGANIZATION_ID'] ?? '')) {
        $settings=firsFetchPlatformSettings($conn,true)['settings'];
        try { nrsLifecycleGate($settings,$env,$org,(string)($local['nrs_business_id'] ?? '')); $enabled=true; } catch (DomainException $e) {}
    }
    if ($download) {
        if (!$enabled) throw new DomainException('Sandbox download is disabled.',403);
        $row=nrsLifecycleRow($conn,$org,$kind,$id);
        if (!$row || $row['state']!=='downloaded') throw new DomainException('Sandbox download has not been verified.',409);
        foreach (array_reverse(nrsLifecycleEvidence($conn,$org,$kind,$id)) as $event) {
            if ($event['operation']==='download' && $event['outcome']==='accepted' && is_array($event['evidence']['downloaded_document'] ?? null)) {
                jsonSuccess(['data'=>['environment'=>'sandbox','production_evidence'=>false,'document'=>$event['evidence']['downloaded_document']]]);
            }
        }
        throw new DomainException('Sandbox download evidence is unavailable.',409);
    }
    if ($write) {
        if (!$enabled) throw new DomainException('Sandbox lifecycle is disabled for this workspace.',403);
        jsonSuccess(['data'=>nrsLifecycleAdvance($conn,$org,$kind,$id,$settings,$env,(string)($body['expected_operation'] ?? ''))]);
    }
    // No table dependency when the feature is disabled, so normal detail pages stay usable before migration.
    if (!$enabled) jsonSuccess(['data'=>['environment'=>'sandbox','enabled'=>false,'state'=>'pending','next_operation'=>null,'events'=>[],'production_evidence'=>false,'download_available'=>false]]);
    jsonSuccess(['data'=>nrsLifecycleView($conn,$org,$kind,$id,true)]);
} catch (Throwable $e) {
    $status=(int)$e->getCode();
    jsonError($status>=400&&$status<500?$e->getMessage():'Sandbox lifecycle unavailable. Check migration and configuration.', $status>=400&&$status<500?$status:503);
}
