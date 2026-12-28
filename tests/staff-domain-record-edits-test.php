<?php
// Staff record edits on the domain page: auth code, lock, nameservers with and without DS records, DNS and SRV.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/staff-domain-edits.php';
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Cache;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\DomainEditActions;
use Paymenter\Extensions\Servers\Domains\Data\NameserverEvidence;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\DomainObservation;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationProjection;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationSchema;
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementForms;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
$edit('Email auth code','auth_code_email');$finish($op=$last('auth_code_email'));same((int)$actor->id,(int)$op->authorized_by,'staff.auth-code-email: Staff have the auth code emailed');
$edit('Transfer lock','lock',['locked'=>'0'])->assertNotified(ManagementForms::REQUESTED);$finish($last('lock'));
// The registrar's own nameservers don't sign, so staff can't move the domain there while nobody has read its DS records.
$registrarDns=static fn()=>$edit('Nameservers','nameservers',['nameservers'=>"dns1.name-services.com\ndns2.name-services.com"]);
$registrarDns();same(null,$last('nameservers'),'Nothing is sent');
$state->ns=$observation->nameservers=['dns1.name-services.com','dns2.name-services.com'];
$d->update(['observation'=>ObservationProjection::recordNameservers($d->fresh(),NameserverEvidence::observed($state->ns,'enom_getdns',$clock->now()))]);
// DNS and SRV: the owner's replacement list, and a row keeps its place in it.
expect(!isset(DomainEditActions::for($d->fresh())['rows']['DNS records']),'Unread records offer no replacement form');
$edit('Nameservers','nameservers',['nameservers'=>"ns1.other.example\nns2.other.example"]);$finish($last('nameservers'));
$state->ns=$observation->nameservers=['dns1.name-services.com','dns2.name-services.com'];
ObservationSchema::install();
// With a DS record staff can't move the domain to any other nameservers either.
$state->ds=[['key_tag'=>'27578','algorithm'=>'13','digest_type'=>'2','digest'=>str_repeat('A',64)]];
same('refreshed',(new DomainObservation($readBindings,$clock,new AccountReadBudget($clock),$ports))->run($d->id),'The DS record is read');
$before=$d->operations()->count();$edit('Nameservers','nameservers',['nameservers'=>"ns1.third.example\nns2.third.example"]);same($before,$d->operations()->count(),'A signed domain is not moved');
$state->ds=[];$clock->instant=$clock->now()->modify('+61 seconds');Cache::flush();
same('refreshed',(new DomainObservation($readBindings,$clock,new AccountReadBudget($clock),$ports))->run($d->id),'Complete empty records');
$edit('Nameservers','nameservers',['nameservers'=>"ns1.third.example\nns2.third.example"])->assertNotified(ManagementForms::REQUESTED);$finish($last('nameservers'));
$registrarDns()->assertNotified(ManagementForms::REQUESTED);$finish($last('nameservers'));
$view()->callAction(TestAction::make('edit_lock')->schemaComponent('sheet','content'))->assertNotified(ManagementForms::REQUESTED);$op=$last('lock');same(true,$op->payload['locked'],'Turn on asks for the lock');$finish($op);
$add=['name'=>'www','type'=>'A','value'=>'8.8.4.4'];
$before=$d->operations()->count();$edit('DNS records','dns',['records'=>[['name'=>'www','type'=>'A','value'=>'not-an-ip']]]);same($before,$d->operations()->count(),'A record with a mistake makes no request');
$edit('DNS records','dns',['records'=>[$add]])->assertNotified(ManagementForms::REQUESTED);
$op=$last('dns');same(['www','A','8.8.4.4'],[$op->payload['records'][0]['name'],$op->payload['records'][0]['type'],$op->payload['records'][0]['address']],'staff.dns: Staff DNS row reaches the request');same((int)$actor->id,(int)$op->authorized_by,'DNS credited to staff');$finish($op);
$edit('DNS records','srv',['records'=>[['type'=>'SRV','service'=>'sip','protocol'=>'tcp','name'=>'','priority'=>'1','weight'=>'2','port'=>'5060','value'=>'sip.example.com']]])->assertNotified(ManagementForms::REQUESTED);
$op=$last('srv');same('sip',$op->payload['records'][0]['service'],'staff.srv: Staff SRV row reaches the request');$finish($op);
// staff.dns-prepare: opening reads the registrar lists even with no prior saved list.
$theirs=$state->ns=$observation->nameservers=['ns1.other.example','ns2.other.example'];
$observer=new DomainObservation($readBindings,$clock,new AccountReadBudget($clock),$ports);
app()->instance(DomainObservation::class,$observer);
Cache::flush();$observer->run($d->id,scheduled:true);Cache::flush();
$state->fault='GetDomainSRVHosts';$state->calls=[];$form=$open('DNS records','dns');
same(['GetDomainInfo','GetHosts','GetDomainSRVHosts'],array_column($state->calls,0),'Staff open the two saved lists with one ownership check');
submitStaffAction($form,['records'=>[['type'=>'A','name'=>'www','value'=>'192.0.2.12']]])->assertNotified(ManagementForms::REQUESTED);
$finish($last('dns'));
same([$theirs,'192.0.2.12',1],[$state->ns,$state->dns[0]['address'],count($state->srv)],'staff.dns-prepare: Staff prepare records without switching nameservers or losing SRV');
$state->fault='';$state->dns[]=['name'=>'mail','type'=>'MX','address'=>'legacy','mx_pref'=>20];Cache::flush();
$remove=$open('DNS records','dns');
submitStaffAction($remove,['remove_unsupported'=>true])->assertNotified(ManagementForms::REQUESTED);
$finish($last('dns'));
same(['A'],array_column($state->dns,'type'),'Staff can remove the unsupported host without losing the prepared address');
$state->calls=[];$open('DNS records','dns');$open('DNS records','srv');
same([],array_column($state->calls,0),'Staff can reopen both editors on the lists just confirmed');
$clock->instant=$clock->now()->modify('+5 minutes');
$state->fault='GetHosts';Cache::flush();
$edit('DNS records','srv',['records'=>[['type'=>'SRV','service'=>'sip','protocol'=>'tcp','name'=>'','priority'=>'1','weight'=>'2','port'=>'5061','value'=>'sip.example.com']]])->assertNotified(ManagementForms::REQUESTED);
$finish($last('srv'));same(5061,(int)$state->srv[0]['port'],'Staff can edit SRV while the hosts list is unreadable');
$before=$d->operations()->count();$state->fault='GetDomainInfo';Cache::flush();
$open('DNS records','dns')->assertNotified()->assertRedirect();
same($before,$d->operations()->count(),'A failed editor read closes without a request');
echo "Staff native DNS and SRV record edits passed.\n";$nativeSuccessful=true;
