<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$usage="Usage: php scripts/nrs-sandbox-walkthrough.php --run --document=invoice:123 [--document=credit_note:45 ...] OR --run --document=erp:si_ID OR --run --queued\nRecovery (no NRS call): --requeue-rejected-irn --document=erp:si_ID (only after checking the explicit missing invoice_reference error and absence in Signed Invoices).\nConfirmation recovery (read-only): --retry-confirm --document=erp:si_ID (only after accepted sign and reviewed HTTP 200 confirm).\nOnly approved onboarding test documents in the server-authorised sandbox workspace. No connection is made without --run or --retry-confirm.\n";
$requeue=in_array('--requeue-rejected-irn',$argv,true);
$retryConfirm=in_array('--retry-confirm',$argv,true);
$run=in_array('--run',$argv,true);
if (!$run && !$requeue && !$retryConfirm) { echo $usage; exit(0); }
if ((int)$run+(int)$requeue+(int)$retryConfirm!==1) { fwrite(STDERR,$usage); exit(2); }
$docs=[]; $queued=false;
foreach (array_slice($argv,1) as $arg) {
    if ($arg==='--run' || $arg==='--requeue-rejected-irn' || $arg==='--retry-confirm') continue;
    if ($arg==='--queued') { $queued=true; continue; }
    if (preg_match('/^--document=erp:(si_[a-f0-9]{32})$/D',$arg,$m)) { $docs[]=['erp',$m[1]]; continue; }
    if (!preg_match('/^--document=(invoice|credit_note):([1-9][0-9]{0,9})$/D',$arg,$m)) { fwrite(STDERR,$usage); exit(2); }
    $docs[]=[$m[1],(int)$m[2]];
}
if ((!$docs && !$queued) || ($docs && $queued)) { fwrite(STDERR,$usage); exit(2); }
if (($requeue || $retryConfirm) && ($queued || count($docs)!==1 || $docs[0][0]!=='erp')) { fwrite(STDERR,$usage); exit(2); }
require_once __DIR__.'/../includes/connection.php';
require_once __DIR__.'/../includes/firsIntegrationService.php';
require_once __DIR__.'/../includes/nrsLifecycle.php';
require_once __DIR__.'/../includes/erpSiSandboxWorker.php';
try {
    $settings=firsFetchPlatformSettings($conn,true)['settings']; $env=nrsLifecycleEnv();
    $org=(int)$env['NRS_SANDBOX_ORGANIZATION_ID'];
    nrsLifecycleGate($settings,$env,$org,$env['NRS_SANDBOX_BUSINESS_ID']);
    if ($requeue) { erpSiRequeueRejectedIrn($conn,$org,$docs[0][1]); echo $docs[0][1].' queued_sandbox — no NRS call made.'.PHP_EOL; exit(0); }
    if ($retryConfirm) {
        $view=erpSiSandboxAdvance($conn,$org,$docs[0][1],true);
        if(isset($view['nrs_error'])){fwrite(STDERR,nrsWireJson($view['nrs_error']).PHP_EOL);exit(1);}
        echo $docs[0][1].' '.$view['nrs_status'].PHP_EOL;
        exit($view['nrs_status']==='confirmed'?0:1);
    }
    if ($queued) {
        // Only the approved sandbox workspace; deadline order, no change to real reporting queue.
        $stmt=$conn->prepare("SELECT q.invoice_id FROM nrs_submission_queue q JOIN invoices i ON i.id=q.invoice_id AND i.organization_id=q.organization_id LEFT JOIN nrs_sandbox_lifecycle l ON l.organization_id=q.organization_id AND l.document_kind='invoice' AND l.document_id=q.invoice_id WHERE q.organization_id=? AND q.status IN ('pending','failed') AND i.status='approved' AND i.archived_at IS NULL AND (l.id IS NULL OR l.state IN ('pending','irn_validated','validated','signed','confirmed')) ORDER BY COALESCE(q.due_at,'9999-12-31 00:00:00'),q.id LIMIT 10");
        $stmt->bind_param('i',$org); $stmt->execute(); $rows=$stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
        foreach ($rows as $row) $docs[]=['invoice',(int)$row['invoice_id']];
    }
    $dir=__DIR__.'/../docs/nrs-sandbox-evidence';
    if (!is_dir($dir) && !mkdir($dir,0700,true)) throw new RuntimeException('Evidence directory unavailable.');
    $failed=false;
    foreach ($docs as [$kind,$id]) {
        if($kind==='erp') {
            for($i=0;$i<4;$i++) {
                $row=erpSiFind($conn,$org,$id);
                if(in_array($row['nrs_status'],['confirmed','downloaded'],true))break;
                $view=erpSiSandboxAdvance($conn,$org,$id);
                if(isset($view['nrs_error'])) {fwrite(STDERR,nrsWireJson($view['nrs_error']).PHP_EOL);exit(1);}
            }
            $row=erpSiFind($conn,$org,$id);echo $id.' '.$row['nrs_status'].PHP_EOL;
            if(!in_array($row['nrs_status'],['confirmed','downloaded'],true))exit(1);
            continue;
        }
        $view=null;
        // At most five outbound lifecycle operations per document. No retry of a failed step.
        for ($i=0;$i<5;$i++) {
            $before=nrsLifecycleView($conn,$org,$kind,$id,true);
            if ($before['next_operation']===null || ($env['NRS_SANDBOX_EVIDENCE_MODE']??'')==='1' && $before['state']==='confirmed') { $view=$before; break; }
            $view=nrsLifecycleAdvance($conn,$org,$kind,$id,$settings,$env,$before['next_operation']);
            if ($view['state']===$before['state'] || $view['next_operation']===null) break;
        }
        $events=nrsLifecycleEvidence($conn,$org,$kind,$id);
        $data=['environment'=>'sandbox','generated_at'=>gmdate('c'),'document_kind'=>$kind,'state'=>$view['state'] ?? 'unknown','production_evidence'=>false,'events'=>nrsLifecycleShareable($events)];
        $file=$dir.'/'.gmdate('Ymd-His').'-'.$kind.'-'.$id.'-'.bin2hex(random_bytes(4)).'.json';
        if (file_put_contents($file,json_encode($data,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES),LOCK_EX)===false) throw new RuntimeException('Evidence write failed.');
        @chmod($file,0600);
        echo $kind.' '.$id.': '.$data['state'].' — redacted evidence: '.basename($file).PHP_EOL;
        if (!in_array($data['state'],['confirmed','downloaded'],true)) { $failed=true; break; }
    }
    exit($failed?1:0);
} catch (Throwable $e) { if ($requeue) { fwrite(STDERR, "Recovery stopped. Check sandbox gates and first-stage rejection history; no NRS call made.\n"); exit(1); } if ($retryConfirm) { fwrite(STDERR,"Confirmation-only recovery stopped. Check the authorised workspace, stored signing evidence and confirmation review history. Do not re-sign.\n"); exit(1); } fwrite(STDERR,"Sandbox walkthrough stopped. Check authorised workspace, migration, official resource sync and contract gates. No automatic sign replay.\n"); exit(1); }
