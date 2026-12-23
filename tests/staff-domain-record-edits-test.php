<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Native staff domain page and action boundaries.
declare(strict_types=1);
require __DIR__.'/Support/staff-domain-edits.php';
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\{Auth,Cache,DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ViewOperation;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\RelationManagers\RequestsRelationManager;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\DomainEditActions;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{DomainObservation, ObservationProjection, ObservationSchema};
use Paymenter\Extensions\Servers\Domains\Data\NameserverEvidence;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationSchema, OperationWriter, Transition};
use Paymenter\Extensions\Servers\Domains\Presentation\State;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{DomainManagement, OwnerPorts};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{ManagementForms, ManagementProgress};
$view()->assertSee('Email auth code');
$edit('Transfer lock','lock',['locked'=>'0'])->assertNotified(ManagementForms::REQUESTED);$finish($last('lock'));
// The registrar's own nameservers don't sign, so staff can't move the domain there while nobody has read its DS records.
$registrarDns=static fn()=>$edit('Nameservers','nameservers',['nameservers'=>"dns1.name-services.com\ndns2.name-services.com"]);
$registrarDns();same(null,$last('nameservers'),'Nothing is sent');
$edit('Nameservers','nameservers',['nameservers'=>"ns1.other.example\nns2.other.example"]);$finish($last('nameservers'));
$state->ns=$observation->nameservers=['dns1.name-services.com','dns2.name-services.com'];
$d->update(['observation'=>ObservationProjection::recordNameservers($d->fresh(),NameserverEvidence::observed($state->ns,'enom_getdns',$clock->now()))]);
// DNS and SRV: the owner's replacement list, and a row keeps its place in it.
expect(!isset(DomainDecisions::for($d->fresh())['DNS records']),'No DNS row while DNS tools are off');
App\Models\Server::findOrFail($d->server_id)->settings()->updateOrCreate(['key'=>'domains_dns_tools'],['value'=>'1']);
expect(!isset(DomainEditActions::for($d->fresh())['rows']['DNS records']),'Unread records offer no replacement form');
same('Not read',DomainDecisions::for($d->fresh())['DNS records']['value'],'Unread records are normal, not Missing');
ObservationSchema::install();
// With a DS record staff can't move the domain to any other nameservers either.
$state->ds=[['key_tag'=>'27578','algorithm'=>'13','digest_type'=>'2','digest'=>str_repeat('A',64)]];
same('refreshed',(new DomainObservation($readBindings,$clock,new AccountReadBudget($clock),$ports))->run($d->id),'The DS record is read');
$before=$d->operations()->count();$edit('Nameservers','nameservers',['nameservers'=>"ns1.third.example\nns2.third.example"]);same($before,$d->operations()->count(),'A signed domain is not moved');
$state->ds=[];$clock->instant=$clock->now()->modify('+61 seconds');Cache::flush();
same('refreshed',(new DomainObservation($readBindings,$clock,new AccountReadBudget($clock),$ports))->run($d->id),'Complete empty records');
$edit('Nameservers','nameservers',['nameservers'=>"ns1.third.example\nns2.third.example"])->assertNotified(ManagementForms::REQUESTED);$finish($last('nameservers'));
$registrarDns()->assertNotified(ManagementForms::REQUESTED);$finish($last('nameservers'));
same('0 records',DomainDecisions::for($d->fresh())['DNS records']['value'],'Registration card counts DNS records');
same('Turn on',DomainEditActions::for($d->fresh())['rows']['Transfer lock'][0]->getLabel(),'A known lock state offers its one next step');
$view()->callAction(TestAction::make('edit_lock')->schemaComponent('relationManagerTabs.sheet','content'))->assertNotified(ManagementForms::REQUESTED);$op=$last('lock');same(true,$op->payload['locked'],'Turn on asks for the lock');$finish($op);
$add=['name'=>'www','type'=>'A','value'=>'8.8.4.4'];
$before=$d->operations()->count();$edit('DNS records','dns',['records'=>[['name'=>'www','type'=>'A','value'=>'not-an-ip']]]);same($before,$d->operations()->count(),'A record with a mistake makes no request');
$edit('DNS records','dns',['records'=>[$add]])->assertNotified(ManagementForms::REQUESTED);
$op=$last('dns');same(['www','A','8.8.4.4'],[$op->payload['records'][0]['name'],$op->payload['records'][0]['type'],$op->payload['records'][0]['address']],'Staff DNS row reaches the request');same((int)$actor->id,(int)$op->authorized_by,'DNS credited to staff');$finish($op);
$edit('DNS records','srv',['records'=>[['type'=>'SRV','service'=>'sip','protocol'=>'tcp','name'=>'','priority'=>'1','weight'=>'2','port'=>'5060','value'=>'sip.example.com']]])->assertNotified(ManagementForms::REQUESTED);
$op=$last('srv');same('sip',$op->payload['records'][0]['service'],'Staff SRV row reaches the request');$finish($op);
// DNS and SRV share one zone write and one row, which shows the newest change to either.
$row=static fn(string $html,string $label):string=>(string)panelRowText($html,$label);
same([(int)$op->id,false],[ManagementProgress::for($d->fresh())['dns']['id'],ManagementProgress::for($d->fresh())['dns']['pending']],'The finished SRV change is the latest on the shared DNS setting');
expect(str_contains($row($view()->html(),'DNS records'),'Saved.'),'A finished SRV change shows on the DNS row');
DB::table('domains_operations')->where('id',$op->id)->update(['state'=>'queued']);
try {
    $waiting=ManagementProgress::for($d->fresh())['dns'];same([true,(int)$op->id],[$waiting['pending'],$waiting['id']],'The SRV change waits on the shared DNS setting');
    expect(str_contains($row($view()->html(),'DNS records'),$waiting['text']),'A waiting SRV change shows on the DNS row');
    expect(!isset(DomainEditActions::for($d->fresh())['rows']['DNS records']),'A waiting SRV change holds DNS and SRV edits');
} finally { DB::table('domains_operations')->where('id',$op->id)->update(['state'=>'succeeded']); }
// A stopped SRV change reads as failed, never as done.
DB::transaction(static function () use ($op, $actor, $clock): void {
    $locked = Operation::whereKey($op->id)->lockForUpdate()->firstOrFail();
    $at = $clock->now();
    same(Transition::Applied, OperationWriter::at($at)->recordTerminal((int) $locked->id, 'management_retired',
        ['approval'=>['actor_id'=>(int) $actor->id, 'at'=>$at->format(DATE_ATOM)]]), 'Fixture records a stopped SRV disposition');
    DB::table('domains_operations')->where('id', $locked->id)->update(['state'=>'rejected']);
});
try {
    $srvRow=$row($view()->html(),'DNS records');
    expect(str_contains($srvRow,State::Failed->label())&&!str_contains($srvRow,State::Completed->label()),'A stopped SRV change reads Failed, not Completed: '.$srvRow);
} finally {
    DB::table(OperationSchema::EVIDENCE)->where('operation_id', $op->id)->where('kind', 'terminal')->delete();
    DB::table('domains_operations')->where('id', $op->id)->update(['state'=>'succeeded']);
}
same(['Edit','Edit SRV'],array_map(fn($action)=>$action->getLabel(),DomainEditActions::for($d->fresh())['rows']['DNS records']),'Both record edits return after the change finishes');

echo "Staff native DNS and SRV record edits passed.\n";$nativeSuccessful=true;
