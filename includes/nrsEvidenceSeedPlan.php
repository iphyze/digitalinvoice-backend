<?php
declare(strict_types=1);
/** Local seed input helpers only. No database or outbound operations. */
function nrsEvidenceSeedBuyerPlan(array $buyers): array {
    $b2b=$buyers['b2b']??null;
    $b2g=$buyers['b2g']??null;
    if(!is_array($b2b)||!is_array($b2g))throw new DomainException('Provide B2B and B2G buyer data.',422);
    $multiple=array_is_list($b2b);
    if($multiple&&count($b2b)!==2)throw new DomainException('Provide exactly two B2B buyers, or a single legacy B2B object.',422);
    [$first,$second]=$multiple?$b2b:[$b2b,$b2b];
    $tins=[];
    foreach([$first,$second,$b2g] as $buyer){
        if(!is_array($buyer)||array_is_list($buyer))throw new DomainException('Each buyer must be an object.',422);
        foreach(['party_name','tin','email'] as $key){
            $value=$buyer[$key]??null;
            if(!is_string($value)||trim($value)===''||preg_match('/REPLACE_WITH|PLACEHOLDER/i',$value))throw new DomainException('Complete all buyer identity fields with authorised test data.',422);
        }
        $tin=trim($buyer['tin']);
        if(!preg_match('/^[0-9]+(?:-[0-9]+)?$/D',$tin))throw new DomainException('Provide the verified numeric buyer TIN or Tax ID, not a placeholder.',422);
        $address=$buyer['postal_address']??null;
        if(!is_array($address))throw new DomainException('Provide each buyer postal address.',422);
        foreach(['street_name','city_name','postal_zone','state','lga','country'] as $key){
            $value=$address[$key]??null;
            if(!is_string($value)||trim($value)===''||preg_match('/REPLACE_WITH|PLACEHOLDER/i',$value))throw new DomainException('Complete all buyer address fields.',422);
        }
        // Require corrected Nigerian postal codes for the new two-buyer format.
        if($multiple&&$address['country']==='NG'&&!preg_match('/^[0-9]{6}$/D',$address['postal_zone']))throw new DomainException('Nigerian buyer postal codes must contain six digits.',422);
        $tins[]=$tin;
    }
    if($tins[2]===$tins[0]||$tins[2]===$tins[1]||($multiple&&$tins[0]===$tins[1]))throw new DomainException('Provide distinct buyer identities for the requested scenarios.',422);
    // Credit and debit notes stay with the original first B2B invoice.
    return [$first,$second,null,$b2g,$first,$first];
}
function nrsEvidenceSeedNumbers(string $date,string $start='1'): array {
    if(!preg_match('/^[0-9]{1,3}$/D',$start)||(int)$start<1||(int)$start>994)throw new InvalidArgumentException('Start sequence must be 1 through 994 (six consecutive numbers).');
    $parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
    if(!$parsed||$parsed->format('Y-m-d')!==$date)throw new InvalidArgumentException('Use a valid YYYY-MM-DD issue date.');
    $prefix='TIS'.str_replace('-','',$date);
    return array_map(static fn($i)=>$prefix.str_pad((string)$i,3,'0',STR_PAD_LEFT),range((int)$start,(int)$start+5));
}
