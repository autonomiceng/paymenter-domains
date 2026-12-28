<?php
// Staff edits on the domain page, one reset case each: refusals, then contact and setting edits.
// Record edits and replays keep their own files: a form's after-response start outlives the case reset.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/staff-domain-edits.php';
require_once __DIR__.'/Support/fixture-cases.php';
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer;
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementRequest;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\DomainEditActions;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementForms;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
// Each case starts from the same prepared fixture; rows, config, clock, container and fakes are restored after it.
$fixture=get_defined_vars();
$cases=[];
$cases['explicit-owner-blanks']=static function()use($fixture):void{extract($fixture);
$b=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$d->server_id)->sole());
$ns15=new \Paymenter\Extensions\Servers\Domains\Registrars\Enom\ObservationReader($b,$exchange);
$ctx=fn()=>requestContext($b, CallConsumer::Staff, $clock, stopOnReadFailure:true);
$request=new ManagementRequest($b,'ns15-enom',$d->domain,'discovery',[],$d->provider_domain_id,domainId:$d->id);
$state->contacts=array_fill_keys(['registrant','admin','tech','auxbilling'],['FirstName'=>'Synthetic','LastName'=>'Person','Address1'=>'1 Example Street','City'=>'Portland','StateProvince'=>'OR','PostalCode'=>'97201','Country'=>'US','EmailAddress'=>'synthetic@example.com','Phone'=>'+1.5035550123']);
$normal=$state->contacts;
$state->contacts['admin']['EmailAddress']='';
ObservationRecords::save($d->fresh(),$ns15->discover($request,$ctx()),$clock->now(),$ns15->observationCapabilities());
$row=strtolower((string)panelRowText($view()->html(),'Contacts'));
expect(str_contains($row,'admin') && str_contains($row,'email') && !str_contains($row,'phone'),'The Contacts row flags only the administrative email');
$state->contacts=$normal;
$state->contacts['registrant']=array_replace($normal['registrant'],['FirstName'=>'','LastName'=>'','EmailAddress'=>'','Phone'=>'','OrganizationName'=>'Synthetic Org']);
$blank=$ns15->discover($request,$ctx());
ObservationRecords::save($d->fresh(),$blank,$clock->now(),$ns15->observationCapabilities());
$row=strtolower((string)panelRowText($view()->assertDontSee('ObservationReader.php')->html(),'Contacts'));
foreach (['owner','first name','last name','email','phone'] as $field) { expect(str_contains($row,$field),'The Contacts row identifies '.$field); }
expect(!str_contains($row,'admin'),'A complete administrative contact has no warning');
$contacts=$open('Contacts','contacts')->assertFormSet(['organization_name'=>'Synthetic Org','address1'=>'1 Example Street','email_address'=>'']);
$state->contacts['registrant']['OrganizationName']='Changed Org';
$changed=$ns15->discover($request,$ctx());
ObservationRecords::save($d->fresh(),$changed,$clock->now(),$ns15->observationCapabilities());
$count=$d->operations()->where('action','contacts')->count();
submitStaffAction($contacts,$owners->present($d->fresh())->management['contacts']['saved']);
same($count,$d->operations()->where('action','contacts')->count(),'A new registrar answer makes the open edit stale');
// The same answer arriving after the form's own check is compared again under the domain lock.
$saved=$owners->present($d->fresh())->management['contacts']['saved'];
foreach (['Late Org'=>0,'Changed Org'=>1] as $organization=>$requests) {
    ObservationRecords::save($d->fresh(),$changed,$clock->now(),$ns15->observationCapabilities());
    $contacts=$open('Contacts','contacts')->assertFormSet(['organization_name'=>'Changed Org']);
    $state->contacts['registrant']['OrganizationName']=$organization;$late=$ns15->discover($request,$ctx());$answered=0;
    app()->bind(ManagementForms::class,function()use($d,$late,$clock,$ns15,$management,$ports,&$answered):ManagementForms {
        $answered++;ObservationRecords::save($d->fresh(),$late,$clock->now(),$ns15->observationCapabilities());return new ManagementForms($management,$ports);
    });
    submitStaffAction($contacts,$saved);
    same([1,$count+$requests],[$answered,$d->operations()->where('action','contacts')->count()],'Only a changed answer refuses the save: '.$organization);
}
};

$cases['refusals']=static function()use($fixture):void{extract($fixture);
expect(isset(domainPage($view()->html())['auth_code_email']),'The page has the auth code row');
// Same refusals as the owner, and the page says what to do.
$viewer=staffUser([Staff::VIEW]);Auth::setUser($viewer);same([],DomainEditActions::for($d->fresh())['rows'],'View-only staff get no edits');Auth::setUser($actor);
$processing=static fn(bool $on)=>DB::table('domains_accounts')->where('server_id',$d->server_id)->update(['processing_enabled'=>$on]);$processing(false);
$off=DomainEditActions::for($d->fresh());same([],$off['rows'],'Processing off hides edits, as it does for the owner');expect(str_contains((string)$off['held'],rtrim(\Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts::ORDERS_OFF,'.')),'Processing off says what to do');
same(null,$off['request'],'An active domain has no held request');
same(null,$off['note'],'Orders off disables edit controls without inventing a current hold');
// Email auth code names where the code goes, and is blocked with the reason while changes are on hold.
$blockedRow=$view();$row=domainPage($blockedRow->html())['auth_code_email'];
expect($row['blocked']&&$row['opens']===null&&str_contains($row['text'],OwnedDomains::authCodeRoute(OwnedDomains::authCodeRecipient($d)))&&str_contains($blockedRow->html(),e($off['held'])),'The blocked row names the way and the reason');
$processing(true);
same(['auth_code_email',false],[($row=domainPage($view()->html())['auth_code_email'])['opens'],$row['blocked']],'The live row offers its action');
$d->update(['renewal_policy'=>[...($d->renewal_policy??[]),'automatic_spend_paused'=>true]]);
expect(str_contains((string)DomainEditActions::for($d->fresh())['held'],'orders are paused'),'Paused orders say what to do');
echo "Staff domain edit permissions and holds passed.\n";$nativeSuccessful=true;
};
$cases['edits']=static function()use($fixture):void{extract($fixture);
require __DIR__.'/Support/staff-site-nameservers.php';
// Nameservers: the owner's validation and messages, then one credited request.
$before=Operation::count();$edit('Nameservers','nameservers',['nameservers'=>'ns1.example.com.'])->assertNotified("Couldn't save this change");
same($before,Operation::count(),'Rejected nameservers queue nothing');
$edit('Nameservers','nameservers',['nameservers'=>"NS5.example.com.\nns6.example.com"])->assertNotified(ManagementForms::REQUESTED);
$op=$last('nameservers');same('succeeded',$op->state,'staff.nameservers: Staff response termination starts and confirms the saved edit');same((int)$actor->id,(int)$op->authorized_by,'Credited to the staff member');
same(['ns5.example.com','ns6.example.com'],$op->payload['nameservers'],'Same normalization as the owner form');
// Real queued free changes must not offer purchase controls or an inapplicable status read.
// Native Filament visibility is the boundary; a pure predicate test would miss permission/action wiring.
// The saved edit already completed after the response; build separate unsent work for these checks.
$op=$management->request($actor,$d->id,'nameservers',$op->payload,bin2hex(random_bytes(32)),$driver);
$permissions=$actor->role->permissions;
$actor->role->update(['permissions'=>[...$permissions,'admin.invoices.update',...array_map(
    \Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview::permission(...),
    array_keys(\Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview::ACTIONS))]]);
commerceReject(fn()=>\Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationWrites::hold($op,[]));
foreach(['queued','held','rejected'] as $stateName){
    $op->update(['state'=>$stateName]);
    $request=Livewire::actingAs($actor)->test(\Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ViewOperation::class,['record'=>$op->id]);
    foreach(['hold','release','refund','credit','replacement','recheck','resume_reads'] as $action){$request->assertActionHidden($action);}
    if($stateName==='queued'){$request->assertDontSee('More');}
}
$op->update(['state'=>'queued']);$actor->role->update(['permissions'=>$permissions]);
// A sent request with no answer yet blocks the next edit, as it does for the owner, and the page says so.
$op->update(['state'=>'uncertain']);$busy=DomainEditActions::for($d->fresh());same([],$busy['rows'],'An unresolved request blocks the next edit');$view()->assertSee(ManagementForms::REQUESTED)->assertSee('wire:poll.2s',false);$op->update(['state'=>'queued']);
$finish($op);
// A renewal with an unconfirmed result holds changes on the domain. The capture shows the page says so once.
$renewal=$op->replicate();$renewal->fill(['operation_key'=>'held-renewal-one-notice','action'=>'renew','state'=>'uncertain','funding_basis'=>'paid_invoice'])->save();
same($renewal->id,DomainEditActions::for($d->fresh())['request'],'The unconfirmed renewal holds changes on the domain');
DB::table('domains_operations')->where('id',$renewal->id)->delete();


// Lock: the owner's warning and the same request.
$lock = $open('Transfer lock','lock')->assertMountedActionModalSee(ManagementForms::lockRisk($d->domain));
submitStaffAction($lock, ['locked'=>'0'])->assertNotified(ManagementForms::REQUESTED);
$op=$last('lock');same(false,$op->payload['locked'],'staff.lock: Staff lock change reaches the request');$finish($op);
// WHOIS privacy the customer bought and last read on: staff turn it off with the customer's own change.
$state->privacy=$state->enabled=true;$d->update(['observation'=>[...$d->observation,'sections'=>[...$d->observation['sections']??[],'privacy'=>\Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationProjection::section($d,['operation_key'=>'bought-privacy','at'=>$clock->now()->format(DATE_ATOM),'facts'=>['exists'=>true,'enabled'=>true]])]]]);
$edit('WHOIS privacy','privacy_disable')->assertNotified(ManagementForms::REQUESTED);$finish($last('privacy_disable'));
same(false,$state->enabled,"Turn a customer's WHOIS privacy on and off.");

// Contacts: one contact for every role, with the owner's warning and messages.
$contacts=$open('Contacts','contacts')->assertSee(ManagementForms::CONTACTS_RISK);
$saved=$owners->present($d->fresh())->management['contacts']['saved'];
// The editor shows the saved phone as people write it, as the customer form does.
$readablePhone=\Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactDetails::readablePhone($saved['phone'],$saved['country']);
expect(preg_match('/^\+[0-9]{1,3}\.[0-9]+$/D',$saved['phone'])===1&&preg_match('/^\+[0-9]{1,3} /',$readablePhone)===1,'The saved phone is in registry form and reads with a space: '.$readablePhone);
$contacts->assertFormSet(['phone'=>$readablePhone]);
$count=$d->operations()->where('action','contacts')->count();
submitStaffAction($contacts, [...$saved,'email_address'=>'not-an-email'])->assertNotified("Couldn't save this change");
same($count,$d->operations()->where('action','contacts')->count(),'Rejected contact queues nothing');
// A modal opened before a completed contact change must not restore the old owner email.
$staleContacts=$open('Contacts','contacts');
$newContact=[...$saved,'first_name'=>'Changed','email_address'=>'new-owner@example.com'];
$freshContacts=$open('Contacts','contacts')->fillForm($newContact);$contactReplay=clone $freshContacts;
$freshContacts->call('save')->assertNotified(ManagementForms::REQUESTED);
$op=$last('contacts');same(['all',$newContact],[$op->payload['role'],$op->payload['contact']],'staff.contacts: Only editable contact fields reach the request');$finish($op);
$before=Operation::count();$contactReplay->call('save')->assertNotified(ManagementForms::REQUESTED);
same($before,Operation::count(),'A finished contact save stays idempotent after saved contacts change');
$staleContacts->call('save');same($before,Operation::count(),'An old contact modal cannot queue the former owner email');
$staleContacts->assertNotified(Filament\Notifications\Notification::make()->danger()->title("Couldn't save this change")->body('This changed after you opened it. Reload the page and try again.'));

// ICANN's transfer policy: a payment dispute, or a failed read of disputes, never withholds the unlock or the auth code.
require_once __DIR__.'/Support/money-receipt.php';
class ManagementDisputeGateway extends MoneyReceiptGateway {
    public static ?array $accountRows=[];
    public function accountDisputes(App\Models\User $user):array {return self::$accountRows??throw new RuntimeException('Synthetic dispute read failure');}
}
class_alias(ManagementDisputeGateway::class,'Paymenter\Extensions\Gateways\AeStripe\AeStripe');
App\Models\Gateway::create(['extension'=>'AeStripe','name'=>'Synthetic Stripe','type'=>'gateway','enabled'=>true]);
$originalInvoice=(int)$d->operations()->where('action','register')->firstOrFail()->invoice_id;
$dispute=['invoice_id'=>$originalInvoice,'dispute'=>'stripe:dispute:synthetic_management','amount_minor'=>100,'state'=>'open','bill_invoice_id'=>null];
$finish($management->request($user,$d->id,'lock',['locked'=>true],hash('sha256','lock-before-dispute'),$driver));
foreach(['open'=>[$dispute],'lost'=>[[...$dispute,'state'=>'lost']],'unread'=>null] as $state=>$disputes){
    ManagementDisputeGateway::$accountRows=$disputes;
    foreach([$user,$actor] as $who){
        same(['lock','auth_code_email'],$management->available($who,$d->fresh(),$driver,['lock','auth_code_email']),'Unlock and auth code stay available with a dispute '.$state);
    }
    $shown=$owners->present($d->fresh())->management;
    foreach(['lock','auth_code_email'] as $setting){expect(isset($shown[$setting]['actions'][$setting]),'The customer page offers '.$setting.' with a dispute '.$state);}
}
ManagementDisputeGateway::$accountRows=[$dispute];
foreach(['lock'=>['locked'=>false],'auth_code_email'=>[]] as $action=>$payload){
    $finish($management->request($user,$d->id,$action,$payload,hash('sha256','disputed-'.$action),$driver));
}

echo "Staff nameserver, lock and contact edits passed.\n";$nativeSuccessful=true;
};
nativeFixtureCases($cases,array_intersect_key($fixture,array_flip(['clock','staff','user'])));
$nativeSuccessful=true;
