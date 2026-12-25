<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementProgress;
use Paymenter\Extensions\Servers\Domains\Presentation\Reader;
// Native management completion and customer Blade share durable operation evidence.
require __DIR__.'/Support/management.php';

[$d,$driver]=$holding(placeholderComFixtureName('customer-refused-placeholder.com'));
require __DIR__.'/Support/owner-pages.php';
app()->forgetInstance(\Paymenter\Extensions\Servers\Domains\Storefront\Storefront::class);
$op=$submit($d,$driver,'nameservers',['nameservers'=>['ns1.example.net','ns2.example.net']]);
$state->fault='refused'; same('rejected',$management->run($op->id,$driver)->state,'Registrar refusal is terminal');
$told=domainHistory($d,Reader::Customer,'nameservers');same(['refused',['ns1.example.net','ns2.example.net'],2],[$told[0]['outcome'],$told[0]['facts']['to'],count($told[0]['lines'])],'History has the refused pair and what to do about it');
foreach ([true,false] as $forms) {
    $dto=$owners->present($d->fresh(),$forms);
    if ($forms) {
        // The row names what the registrar refused, in red, with a support link.
        $row=$dto->management['nameservers']['progress'];
        same('Not changed: the registrar did not take the change to ns1.example.net, ns2.example.net. Check that each one is a working nameserver, then try again.',$row['text'],'Settings name the refused change and the next step');
        same(['err',true],[$row['tone']??null,$row['support']??null],'The refused row is red and offers support');
    }
}
$request=Illuminate\Http\Request::create('/domains/'.$d->id); $request->setUserResolver(fn()=>$user); $request->setLaravelSession(app('request')->session());
$html=(new Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedDomainController($owners))->show($request,$d->id)->render();
expect(str_contains(storefrontDom($html)->query('//*[@id="history"]')->item(0)->textContent,$told[0]['lines'][1]),'The page shows it');
$row=storefrontDom($html)->query('//*[@id="nameservers"]')->item(0);
expect(str_contains($row->textContent,'Contact support'),'Rendered row shows the refusal with Contact support');
// Older and equal observations do not clear a refused request.
$saved=$d->fresh()->observation??[];
foreach(['-1 minute','+0 seconds'] as $offset){
    $at=$op->fresh()->updated_at->modify($offset)->format(DATE_ATOM);
    $d->forceFill(['observation'=>array_replace_recursive($saved,['sections'=>['nameservers'=>\Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationProjection::section($d,
        ['operation_key'=>'observation','at'=>$at,'facts'=>['nameservers'=>['dns1.registrar.example','dns2.registrar.example']]])]])])->save();
    $dto=$owners->present($d->fresh(),true);$row=$dto->management['nameservers']['progress'];
    same(['err',true,false],[$row['tone'],$row['support'],$row['settled']],'Only a strictly newer read clears refusal: '.$offset);
    $dom=storefrontDom((new Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedDomainController($owners))->show($request,$d->id)->render());
    $row=$dom->query('//*[@id="nameservers"]')->item(0);
    expect(str_contains($row->textContent,'Contact support'),'Older/equal read keeps the refusal and support');
}
// A projection exception also keeps the refusal. The same stored operation supplies the History above.
$unreadable=new class extends Paymenter\Extensions\Servers\Domains\Models\Domain {
    public function getForeignKey(){return 'domain_id';}
    public function getAttribute($key){if($key==='observation'){throw new RuntimeException('Synthetic projection failure');}return parent::getAttribute($key);}
};
$unreadable->setRawAttributes($d->fresh()->getAttributes(),true);
$row=ManagementProgress::for($unreadable)['nameservers'];
same(['err',true,false],[$row['tone'],$row['support'],$row['settled']],'Projection failure retains red refusal and support');
expect(str_contains($row['text'],'Not changed:')&&str_contains($row['text'],'try again.'),'Projection failure retains retry guidance');

// A later registrar read of the nameservers ends the row's notice. History keeps the refusal.
$at=$op->fresh()->updated_at->modify('+1 minute')->format(DATE_ATOM);
$d->forceFill(['observation'=>array_replace_recursive($d->fresh()->observation??[],['sections'=>['nameservers'=>\Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationProjection::section($d->fresh(),
    ['operation_key'=>'observation','at'=>$at,'facts'=>['nameservers'=>['dns1.registrar.example','dns2.registrar.example']]])]])])->save();
$dto=$owners->present($d->fresh(),true);
same(null,$dto->management['nameservers']['progress']??null,'A read after the refusal clears the row');
same([$told[0]['outcome'],$told[0]['facts']],[($again=domainHistory($d,Reader::Customer,'nameservers')[0])['outcome'],$again['facts']],'History still gives the refusal');
$nativeSuccessful=true; echo "Customer nameserver refusal passed.\n";
