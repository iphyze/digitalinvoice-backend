<?php
declare(strict_types=1);
/** Portable, dependency-free prepared PDF. For actual sandbox QR output use an explicitly configured qrencode binary. */
function erpSiPdfEscape(string $text): string {
    $text=preg_replace('/[\x00-\x1F\x7F]/u',' ', $text)??'';
    $converted=function_exists('iconv')?iconv('UTF-8','Windows-1252//TRANSLIT//IGNORE',$text):false;
    return strtr($converted===false?preg_replace('/[^\x20-\x7E]/','?',$text):$converted,['\\'=>'\\\\','('=>'\\(',')'=>'\\)']);
}
function erpSiQrModules(string $payload): array {
    $binary=config('ERP_SI_QRENCODE_BIN','');
    if (!$binary||!str_starts_with($binary,'/')||!is_executable($binary)||!function_exists('proc_open')) throw new DomainException('QR PDF rendering requires the configured server QR encoder.',503);
    // Fixed executable and arguments; only the ciphertext is written to stdin, never interpreted as a command.
    $proc=proc_open([$binary,'-t','XPM','-l','M','-m','4','-s','1','-o','-'],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes);
    if (!is_resource($proc)) throw new DomainException('QR encoder unavailable.',503);
    fwrite($pipes[0],$payload);fclose($pipes[0]);$xpm=stream_get_contents($pipes[1],65536);fclose($pipes[1]);fclose($pipes[2]);$code=proc_close($proc);
    if ($code!==0||!preg_match('/"(\d+) (\d+) (\d+) (\d+)"/',$xpm,$m)||$m[1]!==$m[2]||$m[4]!=='1'||(int)$m[1]>185) throw new DomainException('QR encoder returned invalid geometry.',503);
    $n=(int)$m[1];$dark=null;foreach(explode("\n",$xpm) as $line) if(preg_match('/^\s*"(.)\s+c\s+(?:#000000|black)"/i',$line,$match))$dark=$match[1];
    if($dark===null)throw new DomainException('QR encoder did not return black modules.',503);
    preg_match_all('/^\s*"([^"\r\n]{'.$n.'})"\s*(?:,|};)?\s*$/m',$xpm,$rows);if(count($rows[1])!==$n)throw new DomainException('QR geometry is incomplete.',503);
    return array_map(fn($row)=>array_map(fn($cell)=>$cell===$dark,str_split($row)),$rows[1]);
}
function erpSiPdf(array $p,array $row): string {
    $lines=[];$add=function(string $line)use(&$lines){foreach(explode("\n",wordwrap($line,88,"\n",true)) as $part)$lines[]=$part;};
    $number=$row['invoice_number'];$cur=$p['document_currency_code'];$money=fn($v)=>$cur.' '.number_format((float)$v,2,'.',',');
    $add(($p['invoice_type_code']==='380'?'CREDIT NOTE':($p['invoice_type_code']==='384'?'DEBIT NOTE':'INVOICE')).' | '.$number);
    $add('IRN: '.$p['irn']);$add('Issue date: '.$p['issue_date'].(isset($p['due_date'])?'  |  Due: '.$p['due_date']:''));
    $add($row['confirmed_at']?'NRS sandbox document — NOT VALID FOR TAX PURPOSES':'Prepared invoice — NOT ISSUED OR CLEARED BY NRS');
    foreach(['accounting_supplier_party'=>'Supplier','accounting_customer_party'=>'Buyer'] as $key=>$label){if(!isset($p[$key]))continue;$party=$p[$key];$a=$party['postal_address'];$add('');$add($label.': '.$party['party_name'].' | TIN '.$party['tin']);$add(implode(', ',array_filter([$a['street_name']??null,$a['city_name']??null,$a['postal_zone']??null,$a['state']??null,$a['country']??null])));$add($party['email'].(isset($party['telephone'])?' | '.$party['telephone']:''));}
    foreach($p['billing_reference']??[] as $ref)$add('Original invoice: '.$ref['irn'].' | '.$ref['issue_date']);
    $add('');$add('ITEM / QUANTITY / UNIT PRICE / LINE TOTAL');
    foreach($p['invoice_line'] as $l){$add($l['item']['name'].' ('.($l['hsn_code']??$l['isic_code']).')');$add($l['item']['description']);$add($l['invoiced_quantity'].' '.$l['price']['price_unit'].' x '.$money($l['price']['price_amount']).' per '.$l['price']['base_quantity'].' | '.$money($l['line_extension_amount']));if(!empty($l['discount_amount']))$add('Discount: '.$money($l['discount_amount']));if(!empty($l['fee_amount']))$add('Fee: '.$money($l['fee_amount']));}
    $add('');foreach($p['allowance_charge']??[] as $a)$add(($a['charge_indicator']?'Charge: ':'Allowance: ').$money($a['amount']));
    foreach($p['tax_total'] as $g)foreach($g['tax_subtotal'] as $t)$add($t['tax_category']['id'].' '.$t['tax_category']['percent'].'%: '.$money($t['tax_amount']));
    foreach(['line_extension_amount'=>'Line total','tax_exclusive_amount'=>'Tax exclusive','tax_inclusive_amount'=>'Tax inclusive','payable_amount'=>'Payable'] as $k=>$label)$add($label.': '.$money($p['legal_monetary_total'][$k]));
    $add('Payment status: '.$row['payment_status']);if(!empty($p['note']))$add($p['note']);
    $qr=!empty($row['qr_payload'])&&$row['confirmed_at']?erpSiQrModules($row['qr_payload']):[];
    if($qr){$add('Scan with the NRS MBS360 app to verify (sandbox only).');}
    // Minimal PDF 1.4 writer, escaped WinAnsi text and vector modules; multipage rows avoid clipping.
    $pages=array_chunk($lines,43);if($qr&&count(end($pages))>29)$pages[]=[];
    $objects=[1=>'<< /Type /Catalog /Pages 2 0 R >>',2=>'',3=>'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>'];$kids=[];
    foreach($pages as $index=>$page){$content="0.04 0.12 0.27 rg\nBT /F1 10 Tf 44 790 Td 16 TL\n";foreach($page as $line)$content.='('.erpSiPdfEscape($line).") Tj T*\n";$content.="ET\n";
        if($qr&&$index===count($pages)-1){$size=144/count($qr);$content.="0 0 0 rg\n";foreach($qr as $y=>$r)foreach($r as $x=>$dark)if($dark)$content.=sprintf("%.4F %.4F %.4F %.4F re f\n",44+$x*$size,82+(count($qr)-1-$y)*$size,$size,$size);}
        $pageId=count($objects)+1;$streamId=$pageId+1;$kids[]=$pageId.' 0 R';$objects[$pageId]='<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R >> >> /Contents '.$streamId.' 0 R >>';$objects[$streamId]='<< /Length '.strlen($content)." >>\nstream\n".$content."endstream";
    }
    $objects[2]='<< /Type /Pages /Kids ['.implode(' ',$kids).'] /Count '.count($kids).' >>';$pdf="%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";$offsets=[0];foreach($objects as $id=>$object){$offsets[$id]=strlen($pdf);$pdf.="$id 0 obj\n$object\nendobj\n";}$xref=strlen($pdf);$pdf.="xref\n0 ".count($offsets)."\n0000000000 65535 f \n";foreach(array_slice($offsets,1) as $offset)$pdf.=sprintf("%010d 00000 n \n",$offset);return $pdf."trailer\n<< /Size ".count($offsets)." /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
}
