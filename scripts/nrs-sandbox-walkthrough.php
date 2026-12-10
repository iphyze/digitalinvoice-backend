<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$usage="Usage: php scripts/nrs-sandbox-walkthrough.php --run --document=invoice:123 [--document=credit_note:45 ...] OR --run --queued\nOnly approved synthetic test documents in the server-authorised sandbox workspace. Without --run, no connection is made.\n";
if (!in_array('--run',$argv,true)) { echo $usage; exit(0); }
$docs=[]; $queued=false;
foreach (array_slice($argv,1) as $arg) {
    if ($arg==='--run') continue;
    if ($arg==='--queued') { $queued=true; continue; }
    if (!preg_match('/^--document=(invoice|credit_note):([1-9][0-9]{0,9})$/D',$arg,$m)) { fwrite(STDERR,$usage); exit(2); }
    $docs[]=[$m[1],(int)$m[2]];
}
if ((!$docs && !$queued) || ($docs && $queued)) { fwrite(STDERR,$usage); exit(2); }
require_once __DIR__.'/../includes/connection.php';
require_once __DIR__.'/../includes/firsIntegrationService.php';
require_once __DIR__.'/../includes/nrsLifecycle.php';
try {
    $settings=firsFetchPlatformSettings($conn,true)['settings']; $env=nrsLifecycleEnv();
    $org=(int)$env['NRS_SANDBOX_ORGANIZATION_ID'];
    nrsLifecycleGate($settings,$env,$org,$env['NRS_SANDBOX_BUSINESS_ID']);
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
        $view=null;
        // At most five outbound lifecycle operations per document. No retry of a failed step.
        for ($i=0;$i<5;$i++) {
            $before=nrsLifecycleView($conn,$org,$kind,$id,true);
            if ($before['next_operation']===null) { $view=$before; break; }
            $view=nrsLifecycleAdvance($conn,$org,$kind,$id,$settings,$env,$before['next_operation']);
            if ($view['state']===$before['state'] || $view['next_operation']===null) break;
        }
        $events=nrsLifecycleEvidence($conn,$org,$kind,$id);
        $data=['environment'=>'sandbox','generated_at'=>gmdate('c'),'document_kind'=>$kind,'state'=>$view['state'] ?? 'unknown','production_evidence'=>false,'events'=>nrsLifecycleShareable($events)];
        $file=$dir.'/'.gmdate('Ymd-His').'-'.$kind.'-'.$id.'-'.bin2hex(random_bytes(4)).'.json';
        if (file_put_contents($file,json_encode($data,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES),LOCK_EX)===false) throw new RuntimeException('Evidence write failed.');
        @chmod($file,0600);
        echo $kind.' '.$id.': '.$data['state'].' — redacted evidence: '.basename($file).PHP_EOL;
        if ($data['state']!=='downloaded') $failed=true;
    }
    exit($failed?1:0);
} catch (Throwable $e) { fwrite(STDERR,"Sandbox walkthrough stopped. Check authorised workspace, migration, official resource sync and contract gates. No automatic sign replay.\n"); exit(1); }
