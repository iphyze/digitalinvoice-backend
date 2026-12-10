<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
if(count($argv)!==4||!in_array($argv[1],['advance','payment'],true)||!ctype_digit($argv[2])||!preg_match('/^si_[a-f0-9]{32}$/D',$argv[3])){fwrite(STDERR,"Usage: php scripts/erpSiSandboxWorker.php advance|payment ORGANIZATION_ID SI_ID\n");exit(2);}
require_once __DIR__.'/../vendor/autoload.php';require_once __DIR__.'/../includes/connection.php';require_once __DIR__.'/../includes/erpSiSandboxWorker.php';
try{$result=$argv[1]==='advance'?erpSiSandboxAdvance($conn,(int)$argv[2],$argv[3]):erpSiSandboxPayment($conn,(int)$argv[2],$argv[3]);echo erpSiJson($result).PHP_EOL;}catch(Throwable $e){fwrite(STDERR,'Sandbox step blocked or requires review. '.($e instanceof DomainException?$e->getMessage():get_class($e)).PHP_EOL);exit(1);}
