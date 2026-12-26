<?php
// Staff turn NameSilo WHOIS privacy off and on with the customer's own change.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/management-namesilo.php';
require __DIR__.'/Support/owner-pages.php';
require __DIR__.'/Support/staff-panel.php';
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\{Auth,Cache};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{DomainManagement, ManagementForms, OwnerPorts};
staffPanel();storefrontViews();
$staff=staffUser([Staff::VIEW,'admin.domains.manage']);
// While it is queued the row shows it and offers no second one.
[$d,$driver]=$holding('staff-privacy');Cache::flush();same('succeeded',$management->run($submit($d,$driver,'privacy_enable')->id,$driver)->state,'The customer turned privacy on, so its state is read');
$ports=new OwnerPorts(fn($b)=>$driver);
app()->instance(OwnerPorts::class,$ports);app()->instance(OwnedDomains::class,new OwnedDomains($clock,$ports,$management));app()->instance(DomainManagement::class,$management);Auth::setUser($staff);
$rows=static fn()=>array_keys(\Paymenter\Extensions\Servers\Domains\Admin\Actions\DomainEditActions::for($d->fresh())['rows']);
$queued=static fn()=>\Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions::withProgress(['WHOIS privacy'=>['value'=>'Off']],\Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementProgress::for($d->fresh()))['WHOIS privacy']['progress']['state']??null;
foreach(['privacy_disable'=>false,'privacy_enable'=>true] as $action=>$private){
    expect(in_array('WHOIS privacy',$rows(),true),'Staff can start '.$action);
    Cache::put('domains-write-slot:'.$d->account_fingerprint,true,25); // Another write has the account, so the change waits where the row can show it.
    Livewire::actingAs($staff)->test(ViewDomain::class,['record'=>$d->id])->callAction(TestAction::make('edit_'.$action)->schemaComponent('sheet','content'))->assertNotified(ManagementForms::REQUESTED);$op=$d->operations()->where('action',$action)->orderByDesc('id')->first();
    same([(int)$staff->id,\Paymenter\Extensions\Servers\Domains\Presentation\State::Queued,false],[(int)$op->authorized_by,$queued(),in_array('WHOIS privacy',$rows(),true)],'The queued '.$action.' shows on the row and takes its button');
    Cache::flush();same(['succeeded',$private,null],[$management->run($op->id,$driver)->state,$ms->privacy,$queued()],'staff.privacy: The registrar has '.$action.' and the row is no longer queued');
}
Auth::setUser(staffUser([Staff::VIEW]));same([],$rows(),'Staff without the right to manage domains get no change');
echo "Staff NameSilo privacy passed.\n";$nativeSuccessful=true;
