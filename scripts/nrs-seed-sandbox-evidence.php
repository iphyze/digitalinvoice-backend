<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/../includes/connection.php';
require_once __DIR__.'/../includes/erpSiSandboxWorker.php';
require_once __DIR__.'/../includes/nrsEvidenceSeedPlan.php';
try {
    $args=[];foreach(array_slice($argv,1) as $arg) {if($arg==='--apply'||$arg==='--dry-run'){$args[$arg]=true;continue;}if(!preg_match('/^--(client|date|service-code|unit-code|buyer-file|start-sequence)=(.+)$/D',$arg,$m))throw new InvalidArgumentException('Unknown argument.');$args[$m[1]]=$m[2];}
    $env=nrsLifecycleEnv();$org=(int)$env['NRS_SANDBOX_ORGANIZATION_ID'];
    if(($env['NRS_SANDBOX_EVIDENCE_MODE']??'')!=='1')throw new DomainException('Enable the dedicated evidence mode in the local test workspace.',403);
    [$settings,$env]=erpSiSandboxSettings($conn,$org,$env['NRS_SANDBOX_BUSINESS_ID']);
    $profile=firsOrganizationProfile($conn,$org);$cid=(int)($args['client']??0);$date=$args['date']??gmdate('Y-m-d');
    $s=$conn->prepare('SELECT allowed_scopes FROM erp_oauth_clients WHERE id=? AND organization_id=? AND is_active=1 AND revoked_at IS NULL');$s->bind_param('ii',$cid,$org);$s->execute();$client=$s->get_result()->fetch_assoc();$s->close();
    if(!$client||array_diff(['invoices.write','credit_notes.write'],explode(' ',$client['allowed_scopes'])))throw new DomainException('Select an active ERP client in the test organisation with both write scopes.',403);
    $catalogue=firsFetchResourceCatalogue($conn);$sets=nrsOfficialCatalogueSets($catalogue);
    $service=$sets['service_codes'][$args['service-code']??'']??null;$unit=$sets['quantity_codes'][$args['unit-code']??'']??null;
    if(!$service||!$unit||!preg_match('/computer programming|computer consultancy|information technology|computer facilities/i',$service['label']??''))throw new DomainException('Choose a synced IT service code and suitable synced unit code; see Platform → FIRS/MBS resources.',422);
    $address=['street_name'=>$profile['address_line_1'],'city_name'=>$profile['city'],'postal_zone'=>$profile['nrs_postal_zone'],'state'=>$profile['nrs_state_code'],'lga'=>$profile['nrs_lga_code'],'country'=>'NG'];
    $supplier=['party_name'=>$profile['name'],'tin'=>$profile['tax_identification_number'],'email'=>$profile['business_email'],'telephone'=>$profile['phone'],'postal_address'=>$address];
    // Buyer data is deliberately operator-supplied; no guessed registration numbers are sent.
    if(empty($args['buyer-file']))throw new DomainException('Provide --buyer-file with locally prepared B2B buyer object or two-buyer array, and B2G buyer object (see runbook).',422);
    $buyers=json_decode(file_get_contents($args['buyer-file']),true,512,JSON_THROW_ON_ERROR);
    if(!is_array($buyers))throw new DomainException('Provide a buyer JSON object.',422);
    $buyerPlan=nrsEvidenceSeedBuyerPlan($buyers);
    $numbers=nrsEvidenceSeedNumbers($date,$args['start-sequence']??'1');
    $original=nrsIrnFromIssuedInvoice($numbers[0],$profile['nrs_service_id'],$date);
    $scenarios=[['B2B','381',[20000],0,'DigitalInvoice subscription'],['B2B','381',[40000,20000],5000,'Implementation service'],['B2C','381',[10000],0,'Subscription service'],['B2G','381',[80000],0,'Integration service'],['B2B','380',[5000],0,'Subscription adjustment'],['B2B','384',[2500],0,'Additional subscription charge']];
    $plans=[];
    foreach($scenarios as $i=>[$kind,$type,$prices,$discount,$label]){
        $gross=array_sum($prices);$net=$gross-$discount;$vat=round($net*0.075,2);$lines=[];
        foreach($prices as $j=>$price)$lines[]=['isic_code'=>$service['code'],'service_category'=>$service['label'],'invoiced_quantity'=>1,'line_extension_amount'=>$price,'item'=>['name'=>$label.($j?' – configuration':'') ,'description'=>$label],'price'=>['price_amount'=>$price,'base_quantity'=>1,'price_unit'=>$unit['code']]];
        $input=['invoice_number'=>$numbers[$i],'issue_date'=>$date,'invoice_kind'=>$kind,'invoice_type_code'=>$type,'document_currency_code'=>'NGN','tax_currency_code'=>'NGN','accounting_supplier_party'=>$supplier,'tax_total'=>[['tax_amount'=>$vat,'tax_subtotal'=>[['taxable_amount'=>$net,'tax_amount'=>$vat,'tax_category'=>['id'=>'STANDARD_VAT','percent'=>7.5]]]]],'legal_monetary_total'=>['line_extension_amount'=>$gross,'tax_exclusive_amount'=>$net,'tax_inclusive_amount'=>$net+$vat,'payable_amount'=>$net+$vat],'invoice_line'=>$lines];
        if($kind!=='B2C')$input['accounting_customer_party']=$buyerPlan[$i];
        if($discount)$input['allowance_charge']=[['charge_indicator'=>false,'amount'=>$discount]];
        if($type!=='381')$input['billing_reference']=[['irn'=>$original,'issue_date'=>$date]];
        $docKind=$type==='380'?'credit_note':'invoice';
        $prepared=erpSiPrepare($input,$profile,$catalogue,$docKind);$p=$prepared['payload'];nrsEvidenceSupplier($p,$profile,$env,$settings);nrsEvidenceQrBundle($settings,$p['business_id'],$p['irn']);
        if(!nrsOfficialCodePreflight($p,$catalogue)['passed'])throw new DomainException('An authenticated resource check failed; sync all required lists.',422);
        $plans[]=[$input,$docKind,$p['irn']];
    }
    if(isset($args['--apply'])&&!isset($args['--dry-run']))foreach($plans as [$input,$kind,$irn]){
        $client=['organization_id'=>$org,'client_id'=>$cid];$record=erpSiCreate($conn,$client,$input,'nrs-evidence-'.$input['invoice_number'],$kind);$status=erpSiMutate($conn,$client,$record['id'],'submit');echo $record['id'].' '.$irn.' '.$status['nrs_status'].PHP_EOL;
    }else foreach($plans as [$input,$kind,$irn])echo 'DRY RUN '.$irn.' '.$kind.PHP_EOL;
}catch(ErpSiValidationException $e){fwrite(STDERR,nrsWireJson($e->errors).PHP_EOL);exit(1);}
catch(Throwable $e){fwrite(STDERR,($e instanceof DomainException||$e instanceof InvalidArgumentException?$e->getMessage():'Evidence seed stopped; check local configuration and database.').PHP_EOL);exit(1);}
