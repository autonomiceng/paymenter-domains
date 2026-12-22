<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Synthetic shared DNS editor coverage.
declare(strict_types=1);
require __DIR__.'/Support/namesilo-dns-form.php';
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth,Cache};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Http\Controllers\{OwnedDomainController,OwnerActionController};
use Paymenter\Extensions\Servers\Domains\Http\FormKeys;
use Paymenter\Extensions\Servers\Domains\Data\NameserverEvidence;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationProjection;
use Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\OwnerSetup;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{DomainManagement, OwnerPorts};
// The NameSilo glue form takes IPv4 addresses only.
$setup('dns-form-glue',[$a]);storefrontViews();
$glue = Request::create('/domains/'.$d->id.'/manage/glue_add', 'POST', ['host'=>'ns1.'.$d->domain, 'ip'=>'2606:4700:4700::1111']);
$glue->setUserResolver(fn()=>$user);
$glue->setLaravelSession($session);
$glue->request->set('_request_key', FormKeys::issue($glue, 'owner:'.$d->id.':glue_add'));
$rejected = $controller->manage($glue, $d->id, 'glue_add');
$glueError = $rejected->getOriginalContent()->getData()['errors']->first('glue.ip');
expect($rejected->getStatusCode() === 422 && str_contains($glueError,'IPv4') && !str_contains($glueError,'or IPv6'),
    'The owner refusal must direct NameSilo glue edits to IPv4 addresses.');
// The opt-in editor needs observed default delegation, even with a complete saved inventory.
$setup('dns-form-external',[],['ns1.provider.example.net','ns2.provider.example.net']);
$seed=$submit($d,$driver,'dns',['records'=>[array_diff_key($a,['record_id'=>true])]]);Cache::flush();same('succeeded',$management->run($seed->id,$driver)->state,'Synthetic external-delegation inventory is saved');
same(null,$section(),'External nameservers hide the NameSilo DNS editor');
same(0,$page()->query('//li[@id="dns"]//form')->length,'External nameservers offer no DNS form');
foreach(['mixed'=>NameserverEvidence::observed(['ns1.dnsowl.com','ns2.provider.example.net'],'namesilo_domain_info',$clock->now()),
    'unconfirmed'=>NameserverEvidence::requested(['ns1.dnsowl.com','ns2.dnsowl.com','ns3.dnsowl.com'],'registration_request',$clock->now())] as $delegation=>$proof){
    $d->observation=ObservationProjection::recordNameservers($d,$proof);$d->save();
    same(null,$section(),'NameSilo DNS stays hidden on '.$delegation.' delegation');
}
$nativeSuccessful=true;echo "namesilo-dns-form-test.php passed\n";
