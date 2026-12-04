<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Synthetic shared DNS editor coverage.
declare(strict_types=1);
require __DIR__.'/Support/namesilo-dns-form.php';
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth,Cache};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Staff;
use Paymenter\Extensions\Servers\Domains\Http\Controllers\{OwnedDomainController,OwnerActionController};
use Paymenter\Extensions\Servers\Domains\Http\FormKeys;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\DnsManagement;
use Paymenter\Extensions\Servers\Domains\Data\NameserverEvidence;
use Paymenter\Extensions\Servers\Domains\Services\{ObservationProjection, OwnedDomains, OwnerPorts, OwnerSetup, Refunds, TransferInputs};
use Paymenter\Extensions\Servers\Domains\Management\Changes\DomainManagement;
// The installed adapter keeps DNS closed, and the page says so instead of hiding the row.
$setup('dns-form-off',[$a],false);
same([],$section()['actions']??null,'Dormant NameSilo DNS offers no change');
$support='https://example.test/dns-support';
config(['settings.tickets_disabled'=>true,'domains.support_url'=>$support]);
$dom=$page();
$row=$dom->query('//li[@id="dns"]')->item(0);
expect(str_contains($text($row),'Not supported'),'Customer sees the unsupported DNS capability');
same(1,$dom->query('.//a[@href="'.$support.'"]',$row)->length,'Customer can reach support for a DNS change');
same(0,$page()->query('//li[@id="dns"]//form')->length,'No records form while the capability is off');
expect(str_contains(html_entity_decode($staffPage()->html(),ENT_QUOTES|ENT_HTML5),$off),'Staff sees the same reason and next step');
$glue = Request::create('/domains/'.$d->id.'/manage/glue_add', 'POST', ['host'=>'ns1.'.$d->domain, 'ip'=>'2606:4700:4700::1111']);
$glue->setUserResolver(fn()=>$user);
$glue->setLaravelSession($session);
$glue->request->set('_request_key', FormKeys::issue($glue, 'owner:'.$d->id.':glue_add'));
$rejected = $controller->manage($glue, $d->id, 'glue_add');
$glueError = $rejected->getOriginalContent()->getData()['errors']->first('glue.ip');
expect($rejected->getStatusCode() === 422 && str_contains($glueError,'IPv4') && !str_contains($glueError,'or IPv6'),
    'The owner refusal must direct NameSilo glue edits to IPv4 addresses.');
// The opt-in editor needs observed default delegation, even with a complete saved inventory.
$setup('dns-form-external',[],true,['ns1.provider.example.net','ns2.provider.example.net']);
$seed=$submit($d,$driver,'dns',['records'=>[array_diff_key($a,['record_id'=>true])]]);Cache::flush();same('succeeded',$management->run($seed->id,$driver)->state,'Synthetic external-delegation inventory is saved');
same(null,$section(),'External nameservers hide the NameSilo DNS editor');
same(0,$page()->query('//li[@id="dns"]//form')->length,'External nameservers offer no DNS form');
foreach(['mixed'=>NameserverEvidence::observed(['ns1.dnsowl.com','ns2.provider.example.net'],'namesilo_domain_info',$clock->now()),
    'unconfirmed'=>NameserverEvidence::requested(['ns1.dnsowl.com','ns2.dnsowl.com','ns3.dnsowl.com'],'registration_request',$clock->now())] as $delegation=>$proof){
    $d->observation=ObservationProjection::recordNameservers($d,$proof);$d->save();
    same(null,$section(),'NameSilo DNS stays hidden on '.$delegation.' delegation');
}
$nativeSuccessful=true;echo "namesilo-dns-form-test.php passed\n";
