<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/../includes/connection.php';
require_once __DIR__.'/../includes/erpSiSandboxWorker.php';
try {
    if (array_slice($argv,1)!==['--apply']) throw new InvalidArgumentException('Use --apply only after saving the Teecoms supplier profile and test-mode portal settings.');
    $env=nrsLifecycleEnv();$org=(int)$env['NRS_SANDBOX_ORGANIZATION_ID'];
    if(($env['NRS_SANDBOX_EVIDENCE_MODE']??'')!=='1'||!in_array($env['APP_ENV'],['local','dev','development','test'],true))throw new DomainException('Use the isolated local test database only.',403);
    [$settings,$env]=erpSiSandboxSettings($conn,$org,$env['NRS_SANDBOX_BUSINESS_ID']);
    $p=firsOrganizationProfile($conn,$org);$entity=trim($settings['firs_entity_id']);
    if($p['name']!=='Teecoms Integrated Solutions Limited'||empty($p['tax_identification_number'])||$p['nrs_business_id']!==$env['NRS_SANDBOX_BUSINESS_ID']||$p['nrs_service_id']!==nrsParseIrnTemplate($settings['firs_irn_template'])||$entity===''||strlen($entity)>128||$p['integration_environment']==='production')throw new DomainException('Check the Teecoms profile, taxpayer identifiers and portal Entity ID.',422);
    nrsEvidenceQrBundle($settings,$p['nrs_business_id'],nrsIrnFromIssuedInvoice('LOCALPREFLIGHT',$p['nrs_service_id'],gmdate('Y-m-d')));
    $s=$conn->prepare("UPDATE organization_compliance_profiles SET integration_environment='sandbox', nrs_entity_id=? WHERE organization_id=?");$s->bind_param('si',$entity,$org);$s->execute();$s->close();echo "Local authorised test profile configured. No NRS call made.\n";
}catch(Throwable $e){fwrite(STDERR,($e instanceof DomainException||$e instanceof InvalidArgumentException?$e->getMessage():'Profile setup failed. Check local configuration and migration.').PHP_EOL);exit(1);}
