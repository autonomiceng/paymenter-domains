<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Registrar and payment transports are synthetic.
declare(strict_types=1);
require __DIR__.'/departure-confirm.php';
require_once __DIR__.'/Support/storefront.php';
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainHistory;

$nativeSuccessful=false;
// Staff confirmed the departure above, which cancelled the unpaid renewal and closed its request unsent.
$held=$d->fresh();$closed=(int)$renewal->id;
same([['operation_id'=>$closed,'invoice_id'=>(int)$invoice->id,'outcome'=>'cancelled_unpaid']],$held->renewal_policy['departure']['invoices'],'The departure saved the closed renewal');
// Staff History and Activity lead with the departure; the closed request has no separate ended row.
$entries=DomainHistory::entries($held);
same('departed-0',is_array($entries[0])?($entries[0]['__key']??null):null,'History leads with the departure confirmation');
same([],array_values(array_filter($entries,fn($e)=>is_array($e)&&($e['__key']??null)==='ended-'.$closed)),'The closed renewal adds no separate ended row');
same(1,count(array_filter($entries,fn($e)=>$e instanceof Paymenter\Extensions\Servers\Domains\Models\Operation&&(int)$e->id===$closed)),'The renewal request itself stays in History');
// Cancellation brings the invoice to zero. Both staff views still identify the issued renewal amount.
$billing=staffUser([Paymenter\Extensions\Servers\Domains\Staff\Access\Staff::VIEW,'admin.invoices.update']);
$amount='$'.number_format((float)$price,2);
$overview=storefrontDom($page($billing)->html())->query('//*[@data-piece="row"][.//a[@href="'.Paymenter\Extensions\Servers\Domains\Admin\Support\Facts::invoiceUrl((int)$invoice->id).'"]]')->item(0)?->textContent;
$history=collect($entries)->first(fn($row)=>is_array($row)&&($row['__key']??null)==='departed-1');
same([true,true],[str_contains((string)$overview,$amount),str_contains((string)$history['sub'],$amount)],'Overview and History show the original renewal amount');
// The departed page says who confirmed it once, in Departure, links the cancelled service once, and has no Billing section while no account hold is open.
$sheet=storefrontDom($page(staffUser(array_keys(Paymenter\Extensions\Servers\Domains\Staff\Access\Staff::permissions())))->html());
same([['sec-departure','sec-registration'],1,0],[array_map(fn($s)=>substr((string)strrchr($s->getAttribute('id'),'.'),1),iterator_to_array($sheet->query('//*[@data-piece="sheet"]//*[@data-piece="section"]'))),
    $sheet->query('//*[@data-piece="sheet"]//a[contains(@href,"/services/'.(int)$held->service_id.'/edit")]')->length,$sheet->query('//*[@data-piece="head-detail"]')->length],'The departed page has Departure and Registration, one link to the service and no line under the slots');
// Customer History: the departure's own rows tell what happened to the renewal, so the request adds no row.
$progress=$owners->present($held)->progress;
same([],array_values(array_filter($progress,fn($row)=>($row['label']??null)==='Renewal')),'The closed renewal adds no customer History row');
echo "A confirmed departure leads History with its own rows and adds no generic row for the request it closed.\n";
$nativeSuccessful=true;
