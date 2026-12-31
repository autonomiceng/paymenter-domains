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
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementRequest;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer;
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
// Privacy is on. Only the admin email changed, and the customer confirms that address to staff.
$ms->ids=array_fill_keys(['registrant','administrative','technical','billing'],'701');
$ms->ids['administrative']='702';
$ms->profiles['701']=array_combine(['first_name','last_name','company','address','address2','city','state','zip','country','email','phone'],array_values(app(OwnedDomains::class)->operation($d)->payload['contacts']['registrant']));
$ms->profiles['702']=['email'=>'alternate@example.org']+$ms->profiles['701'];
$request=new ManagementRequest($binding,'staff-recipient',$d->domain,'discovery',[],$d->provider_domain_id,domainId:$d->id);
$read=$driver->discover($request,requestContext($binding,CallConsumer::Staff,$clock,origin:\Paymenter\Extensions\Servers\Domains\Data\RequestOrigin::Interactive,stopOnReadFailure:true));
ObservationRecords::save($d->fresh(),$read,$clock->now(),$driver->observationCapabilities());
$page=static fn()=>Livewire::actingAs($staff)->test(ViewDomain::class,['record'=>$d->id]);
$action=TestAction::make('edit_auth_code_email')->schemaComponent('sheet','content');
$dialog=$page()->assertSee('alternate@example.org')->mountAction([$action]);
$words=(string)$dialog->instance()->getMountedAction()->getModalDescription();
expect(str_contains($words,'NameSilo emails it to alternate@example.org.') && str_contains($words,'ask them first'),'The dialog asks for confirmation of the address staff see');
$dialog->setActionData(['recipient_digest'=>hash('sha256','different@example.org')])->callMountedAction();
same(0,$d->operations()->where('action','auth_code_email')->count(),'Staff must confirm an unfamiliar admin email too');
Cache::put('domains-write-slot:'.$d->account_fingerprint,true,25);
$page()->callAction($action)->assertNotified(ManagementForms::REQUESTED);
$code=$d->operations()->where('action','auth_code_email')->sole();
same([$staff->id,false],[$code->authorized_by,$code->payload['entered']??false],'Staff confirmed the displayed address on the customer’s behalf');
$ms->calls=[]; Cache::flush();
same('succeeded',$management->run($code->id,$driver)->state,'The confirmed admin address works with privacy on');
same(['getDomainInfo','contactList','retrieveAuthCode','getDomainInfo'],array_column($ms->calls,0),'The code goes to the confirmed admin without changing a contact');
same(['contact_id'=>'702'],$ms->calls[1][1],'The live check uses the current admin profile');
Auth::setUser(staffUser([Staff::VIEW]));same([],$rows(),'Staff without the right to manage domains get no change');
echo "Staff NameSilo privacy passed.\n";$nativeSuccessful=true;
