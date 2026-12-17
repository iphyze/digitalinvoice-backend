<?php
declare(strict_types=1);
require_once __DIR__.'/erpSiService.php';
require_once __DIR__.'/firsIntegrationService.php';
/** Explicit CLI only. All outbound calls reuse the unchanged sandbox lifecycle and transport gates. */
function erpSiSandboxSettings(mysqli $db,int $org,string $business): array {
    if(!configBool('ERP_INTEGRATIONS_ENABLED',false)||!configBool('NRS_ERP_SANDBOX_WORKER_ENABLED',false))throw new DomainException('ERP sandbox worker is disabled.',403);
    if(!erpOrganizationEnabled($db,$org))throw new DomainException('ERP workspace access is disabled.',403);
    $settings=firsFetchPlatformSettings($db,true)['settings'];$env=nrsLifecycleEnv();nrsLifecycleGate($settings,$env,$org,$business);
    encryptSensitiveSetting('erp-si:probe','probe');return [$settings,$env];
}
function erpSiRequeueRejectedIrn(mysqli $db,int $org,string $id): void {
    if (PHP_SAPI!=='cli') throw new DomainException('CLI only.',403);
    $db->begin_transaction();try {
        $row=erpSiFind($db,$org,$id,true);$dbId=(int)$row['id'];
        $p=json_decode($row['payload_json'],true,512,JSON_THROW_ON_ERROR);
        [$settings,$env]=erpSiSandboxSettings($db,$org,$p['business_id']);
        if (($env['NRS_SANDBOX_EVIDENCE_MODE']??'')!=='1') throw new DomainException('Onboarding evidence mode required.',403);
        nrsEvidenceSupplier($p,firsOrganizationProfile($db,$org),$env,$settings);
        $s=$db->prepare('SELECT event_type,outcome,details_json FROM erp_si_events WHERE document_id=? ORDER BY id FOR UPDATE');$s->bind_param('i',$dbId);$s->execute();$events=$s->get_result()->fetch_all(MYSQLI_ASSOC);$s->close();
        if (!erpSiRejectedIrnCanRequeue($row,$events)) throw new DomainException('Recovery refused: not a single explicit first-stage HTTP 400 rejection or already retried. Reconcile with NRS.',409);
        $s=$db->prepare("UPDATE erp_si_documents SET nrs_status='queued_sandbox' WHERE id=? AND nrs_status='irn_validate_review'");$s->bind_param('i',$dbId);$s->execute();if($s->affected_rows!==1)throw new RuntimeException('Recovery claim lost.');$s->close();
        erpSiEvent($db,$dbId,'irn_validate_recovery','operator_requeued',['reason'=>'operator confirmed missing invoice_reference rejection and absence of signed invoice']);
        auditLog($db,null,'erp_si.status_changed','Operator requeued explicit first-stage IRN validation rejection. No NRS call made.',$org,erpSiJson(['si_document_id'=>$id,'si_internal_id'=>$dbId,'nrs_status'=>'queued_sandbox']));
        $db->commit();
    }catch(Throwable $e){$db->rollback();throw $e;}
}
function erpSiSandboxAdvance(mysqli $db,int $org,string $id,bool $recoverConfirm=false): array {
    if($recoverConfirm && PHP_SAPI!=='cli') throw new DomainException('CLI only.',403);
    $recoveredSign=null;
    $db->begin_transaction();try {
        $row=erpSiFind($db,$org,$id,true);$dbId=(int)$row['id'];$p=json_decode($row['payload_json'],true,512,JSON_THROW_ON_ERROR);$irn=$p['irn'];
        [$settings,$env]=erpSiSandboxSettings($db,$org,$p['business_id']);
        $current=firsOrganizationProfile($db,$org);if(!hash_equals((string)$current['nrs_business_id'],$p['business_id'])||!hash_equals((string)$current['nrs_service_id'],explode('-',$irn)[1]))throw new DomainException('Organisation identity changed; reconcile this document before sending.',409);
        if(!nrsOfficialCodePreflight($p,firsFetchResourceCatalogue($db))['passed'])throw new DomainException('Authenticated NRS resource checks are required before sending.',422);
        $scope=$row['document_kind']==='credit_note'?'credit_notes.write':'invoices.write';$cid=(int)$row['client_id'];
        $s=$db->prepare('SELECT allowed_scopes FROM erp_oauth_clients WHERE id=? AND organization_id=? AND is_active=1 AND revoked_at IS NULL');$s->bind_param('ii',$cid,$org);$s->execute();$c=$s->get_result()->fetch_assoc();$s->close();if(!$c||!in_array($scope,explode(' ',$c['allowed_scopes']),true))throw new DomainException('Originating ERP client is no longer authorised.',403);
        $state=$row['nrs_status'];$op=['queued_sandbox'=>'irn_validate','irn_validated'=>'validate','validated'=>'sign','signed'=>'confirm','confirmed'=>'download'][$state]??null;
        if($recoverConfirm){
            if(($env['NRS_SANDBOX_EVIDENCE_MODE']??'')!=='1')throw new DomainException('Onboarding evidence mode required.',403);
            $s=$db->prepare('SELECT event_type,outcome,details_json FROM erp_si_events WHERE document_id=? ORDER BY id FOR UPDATE');$s->bind_param('i',$dbId);$s->execute();$events=$s->get_result()->fetch_all(MYSQLI_ASSOC);$s->close();
            $cipher=erpSiConfirmRecoveryCipher($row,$events);
            if($cipher===null)throw new DomainException('Confirmation recovery refused; reconcile original sign and confirm history.',409);
            $recoveredSign=json_decode(decryptSensitiveSetting('erp-si-evidence:'.$dbId.':sign',$cipher),true,512,JSON_THROW_ON_ERROR);
            if(($recoveredSign['signed_payload_bytes']??null)!==nrsEvidenceExactBytes($p,$settings)||($recoveredSign['qr']['payload']??null)!==$row['qr_payload'])throw new DomainException('Original signed payload or QR differs; reconcile before confirmation.',409);
            $op='confirm';
        }
        if(!$op)throw new DomainException('No safe next sandbox operation. A running/review state requires operator reconciliation.',409);
        // Native accounting and SI gateway both use the same NRS IRN namespace.
        $s=$db->prepare('SELECT id FROM nrs_sandbox_lifecycle WHERE irn=?');$s->bind_param('s',$irn);$s->execute();$native=$s->get_result()->fetch_assoc();$s->close();if($native)throw new DomainException('IRN already exists in the native lifecycle; reconcile before sending.',409);
        if(in_array($p['invoice_type_code'],['380','384'],true))foreach($p['billing_reference'] as $ref){$s=$db->prepare("SELECT id FROM erp_si_documents WHERE organization_id=? AND irn=? AND nrs_status IN ('confirmed','downloaded')");$s->bind_param('is',$org,$ref['irn']);$s->execute();$source=$s->get_result()->fetch_assoc();$s->close();if(!$source)throw new DomainException('Complete the referenced invoice sandbox lifecycle first.',422);}
        $evidenceMode=($env['NRS_SANDBOX_EVIDENCE_MODE']??'')==='1';
        if($evidenceMode) nrsEvidenceSupplier($p,$current,$env,$settings);
        $raw=$op==='sign'?nrsEvidenceExactBytes($p,$settings):null;
        $bundle=$op==='sign'?nrsEvidenceQrBundle($settings,$p['business_id'],$irn):null;
        $qr=$op==='sign'?nrsQrForSandboxSign($settings,$p['business_id'],$irn,time()):null;
        $running=$op.'_running';$s=$db->prepare('UPDATE erp_si_documents SET nrs_status=? WHERE id=?');$s->bind_param('si',$running,$dbId);$s->execute();$s->close();if($recoverConfirm)erpSiEvent($db,$dbId,'confirm_recovery','operator_requested',['reason'=>'read-only confirmation retry after HTTP 200 response shape review']);erpSiEvent($db,$dbId,$op,'running');$db->commit();
    }catch(Throwable $e){$db->rollback();throw $e;}
    // Durable claim precedes the HTTP call. Ambiguous POST/PATCH results are never retried automatically.
    $result=[];$download=null;$next=$op.'_review';$accepted=false;$proof=[];
    try {
        $result=nrsSandboxRequest($settings,$env,$op,in_array($op,['confirm','download'],true)?['irn'=>$irn]:[],nrsLifecycleBody($op,$p));
        if(nrsLifecycleAccepted($op,$result,$irn)) {
            if($op==='sign'&&$evidenceMode){$proof=nrsEvidenceSignRecord($p,$result,$bundle,$raw);$qr=$proof['qr']['payload'];}
            if($op==='confirm'&&$evidenceMode){$proof=nrsEvidenceConfirmRecord($result,$irn);if($recoverConfirm)nrsEvidenceExportRecord($recoveredSign,$proof,$current,$env,$settings);}
            if($op==='download')$download=nrsLifecycleDecryptDownload($result,$settings['firs_api_key'],$irn);
            $next=['irn_validate'=>'irn_validated','validate'=>'validated','sign'=>'signed','confirm'=>'confirmed','download'=>'downloaded'][$op];$accepted=true;
        }
    }catch(Throwable $e){/* leave review state, never infer acceptance */}
    if($op==='download'&&$accepted)$proof=['download_sha256'=>hash('sha256',nrsWireJson($download))];
    $db->begin_transaction();try {
        $newQr=$op==='sign'&&$accepted?$qr:$row['qr_payload'];$signed=$op==='sign'&&$accepted?date('Y-m-d H:i:s'):$row['signed_at'];$confirmed=$op==='confirm'&&$accepted?date('Y-m-d H:i:s'):$row['confirmed_at'];
        $downloaded=$download===null?$row['downloaded_json']:encryptSensitiveSetting('erp-si-download:'.$dbId,erpSiJson($download));
        $s=$db->prepare('UPDATE erp_si_documents SET nrs_status=?,signed_at=?,confirmed_at=?,qr_payload=?,downloaded_json=? WHERE id=? AND nrs_status=?');$s->bind_param('sssssis',$next,$signed,$confirmed,$newQr,$downloaded,$dbId,$running);$s->execute();if($s->affected_rows!==1)throw new RuntimeException('Sandbox claim lost.');$s->close();
        erpSiEvent($db,$dbId,$op,$accepted?'accepted':'needs_review',['http_status'=>(int)($result['status']??0),'provider_code'=>(is_int($result['data']['code']??null)?$result['data']['code']:null),'evidence_ciphertext'=>$accepted&&$proof?encryptSensitiveSetting('erp-si-evidence:'.$dbId.':'.$op,nrsWireJson($proof)):null]);
        auditLog($db,null,'erp_si.status_changed','ERP sandbox operation completed or requires review.',$org,erpSiJson(['si_document_id'=>$id,'si_internal_id'=>$dbId,'nrs_status'=>$next]));$db->commit();$view=erpSiStatus(erpSiFind($db,$org,$id)); if(!$accepted)$view['nrs_error']=nrsLifecycleRedact($result['data']??['message'=>'Transport failed; reconcile before retry.'],nrsEvidenceSecrets($settings)); return $view;
    }catch(Throwable $e){$db->rollback();throw $e;}
}
function erpSiSandboxPayment(mysqli $db,int $org,string $id): array {
    $db->begin_transaction();try {
        $row=erpSiFind($db,$org,$id,true);$dbId=(int)$row['id'];$p=json_decode($row['payload_json'],true,512,JSON_THROW_ON_ERROR);[$settings,$env]=erpSiSandboxSettings($db,$org,$p['business_id']);
        if(!in_array($row['nrs_status'],['confirmed','downloaded'],true))throw new DomainException('Confirm the sandbox invoice before payment updates.',409);
        $evidenceMode=($env['NRS_SANDBOX_EVIDENCE_MODE']??'')==='1';
        if($evidenceMode)nrsEvidenceSupplier($p,firsOrganizationProfile($db,$org),$env,$settings);
        $cid=(int)$row['client_id'];$s=$db->prepare('SELECT allowed_scopes FROM erp_oauth_clients WHERE id=? AND organization_id=? AND is_active=1 AND revoked_at IS NULL');$s->bind_param('ii',$cid,$org);$s->execute();$c=$s->get_result()->fetch_assoc();$s->close();if(!$c||!in_array('payments.write',explode(' ',$c['allowed_scopes']),true))throw new DomainException('Originating ERP client is not authorised for payment updates.',403);
        $s=$db->prepare("SELECT * FROM erp_si_events WHERE document_id=? AND event_type='payment' AND outcome IN ('recorded_local','running','needs_review') ORDER BY id LIMIT 1 FOR UPDATE");$s->bind_param('i',$dbId);$s->execute();$event=$s->get_result()->fetch_assoc();$s->close();if(!$event||$event['outcome']!=='recorded_local')throw new DomainException('No safe payment update; reconcile any ambiguous earlier update first.',409);
        $eventId=(int)$event['id'];$body=erpSiPaymentBody(json_decode($event['details_json'],true,512,JSON_THROW_ON_ERROR));if($evidenceMode)nrsEvidenceExactBytes($body,$settings);$s=$db->prepare("UPDATE erp_si_events SET outcome='running' WHERE id=?");$s->bind_param('i',$eventId);$s->execute();$s->close();$db->commit();
    }catch(Throwable $e){$db->rollback();throw $e;}
    $outcome='needs_review';$proof=null;try{$r=nrsSandboxRequest($settings,$env,'update',['irn'=>$row['irn']],$body);if(nrsLifecycleAccepted('update',$r,$row['irn'])){if($evidenceMode)$proof=nrsEvidencePaymentRecord($body,$r,$row['irn']);$outcome='accepted';}}catch(Throwable $e){}
    $db->begin_transaction();try{$s=$db->prepare("UPDATE erp_si_events SET outcome=?,details_json=? WHERE id=? AND outcome='running'");$details=$body;if($proof!==null)$details['evidence_ciphertext']=encryptSensitiveSetting('erp-si-evidence:'.$dbId.':payment',nrsWireJson($proof));$json=erpSiJson($details);$s->bind_param('ssi',$outcome,$json,$eventId);$s->execute();if($s->affected_rows!==1)throw new RuntimeException('Payment claim lost.');$s->close();auditLog($db,null,'erp_si.status_changed','ERP sandbox payment update completed or requires review.',$org,erpSiJson(['si_document_id'=>$id,'si_internal_id'=>$dbId,'outcome'=>$outcome]));$db->commit();return ['id'=>$id,'payment_event_id'=>$eventId,'outcome'=>$outcome];}catch(Throwable $e){$db->rollback();throw $e;}
}
