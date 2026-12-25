<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Registrar and payment transports are synthetic.
declare(strict_types=1);
require __DIR__.'/departure-confirm.php';
require_once __DIR__.'/Support/storefront.php';
use Paymenter\Extensions\Servers\Domains\Presentation\Reader;

$nativeSuccessful=false;
// Staff confirmed the departure above, which cancelled the unpaid renewal and closed its request unsent.
$held=$d->fresh();$closed=(int)$renewal->id;
same([['operation_id'=>$closed,'invoice_id'=>(int)$invoice->id,'outcome'=>'cancelled_unpaid']],$held->renewal_policy['departure']['invoices'],'The departure saved the closed renewal');
// Both readers' History leads with the departure. The customer also has the invoice it cancelled; staff have that in Departure.
same([['departed',[]],['departed',[['cancelled',(int)$invoice->id]]]],array_map(static fn($reader)=>[domainHistory($held,$reader)[0]['kind'],array_map(static fn($e)=>[$e['outcome'],$e['invoice']?->id],domainHistory($held,$reader,'renew'))],[Reader::Staff,Reader::Customer]),'History has the cancelled invoice for the customer alone');
$customerPage=static function(Paymenter\Extensions\Servers\Domains\Models\Domain $d):array{
    $owner=App\Models\User::findOrFail($d->user_id);$request=Illuminate\Http\Request::create('/domains/'.$d->id);$request->setUserResolver(static fn()=>$owner);$request->setLaravelSession(app('session')->driver('array'));
    app('view')->share('errors',new Illuminate\Support\ViewErrorBag);$html=app(Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedDomainController::class)->show($request,(int)$d->id)->render();
    return array_map(static fn($a)=>$a->getAttribute('href'),iterator_to_array(storefrontDom($html)->query('//section[@id="history"]//li//a')));
};
same(true,in_array(route('invoices.show',$invoice->fresh()),$customerPage($held),true),'The customer’s page links the cancelled invoice');
// Cancellation brings the invoice to zero. The page still identifies the issued renewal amount.
$billing=staffUser([Paymenter\Extensions\Servers\Domains\Staff\Access\Staff::VIEW,'admin.invoices.update']);
$amount='$'.number_format((float)$price,2);
$overview=storefrontDom($page($billing)->html())->query('//*[@data-piece="row"][.//a[@href="'.Paymenter\Extensions\Servers\Domains\Admin\Support\Facts::invoiceUrl((int)$invoice->id).'"]]')->item(0)?->textContent;
expect(str_contains((string)$overview,$amount),'Overview shows the original renewal amount');
// The departed page says who confirmed it once, in Departure, links the cancelled service once, and has no Billing section while no account hold is open.
$sheet=storefrontDom($page(staffUser(array_keys(Paymenter\Extensions\Servers\Domains\Staff\Access\Staff::permissions())))->html());
same([['sec-departure','sec-registration'],1,0],[array_map(fn($s)=>substr((string)strrchr($s->getAttribute('id'),'.'),1),iterator_to_array($sheet->query('//*[@data-piece="sheet"]//*[@data-piece="section"]'))),
    $sheet->query('//*[@data-piece="sheet"]//a[contains(@href,"/services/'.(int)$held->service_id.'/edit")]')->length,$sheet->query('//*[@data-piece="head-detail"]')->length],'The departed page has Departure and Registration, one link to the service and no line under the slots');
echo "A confirmed departure leads History and links the customer to the invoice it cancelled.\n";
$nativeSuccessful=true;
