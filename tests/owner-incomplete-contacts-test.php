<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. A domain whose owner has blank fields at the registrar: what its customer sees, and whose details the form starts with.
declare(strict_types=1);
require __DIR__.'/Support/management.php';
require __DIR__.'/Support/owner-management-ready.php';
require_once __DIR__.'/Support/staff-panel.php';
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Crypt, DB};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;
use Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedDomainController;
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementRequest;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Operation};
use Paymenter\Extensions\Servers\Domains\Presentation\{RecordFamilies, State};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\ObservationReader;
use Paymenter\Extensions\Servers\Domains\Staff\{Access\Staff, Holdings\DomainDecisions};
$binding=AccountBindings::binding(Account::where('server_id',$d->server_id)->sole());$reader=new ObservationReader($binding,$exchange);
$request=new ManagementRequest($binding,'owner-details',$d->domain,'discovery',[],$d->provider_domain_id,domainId:$d->id);
$read=static function()use($d,$reader,$binding,$clock,$request):void {
    $clock->instant=$clock->now()->modify('+1 minute');
    ObservationRecords::save($d->fresh(),$reader->discover($request,requestContext($binding,CallConsumer::Staff,$clock,stopOnReadFailure:true)),$clock->now(),$reader->observationCapabilities());
};
$pages=new OwnedDomainController($owners);
$get=static function(string $path)use($user,$session):Request { $r=Request::create($path);$r->setUserResolver(fn()=>$user->fresh());$r->setLaravelSession($session);return $r; };
$page=static fn(string $query='')=>$pages->show($get('/domains/'.$d->id.$query),$d->id)->render();
$field=static fn(DOMXPath $dom,string $name)=>$dom->query('//form[contains(@action,"/manage/contacts")]//*[@name="contact['.$name.']"]')->item(0);
$asks=static fn(DOMXPath $dom)=>$dom->query('//*[@data-domains-key="edit_contacts"]')->length;
$list=static fn()=>storefrontDom($pages->index($get('/domains'))->render())->evaluate('string(//tbody/tr/td[@data-label="Status"])');
$staff=static fn()=>DomainDecisions::status($d->fresh());

// An imported domain has no details here, and the registrar still names its earlier owner.
$registration=$owners->operation($d);DB::table('domains_operations')->where('id',$registration->id)->update(['payload'=>Crypt::encryptString(json_encode(array_diff_key($registration->payload,['contacts'=>1])))]);
$earlier=['FirstName'=>'Earlier','LastName'=>'Holder','OrganizationName'=>'Former Company','Address1'=>'77 Private Road','City'=>'Salem','StateProvince'=>'OR','PostalCode'=>'97301','Country'=>'US','EmailAddress'=>'earlier@former.example','Phone'=>'+1.5035550177'];
$state->contacts=array_fill_keys(['registrant','admin','tech','auxbilling'],$earlier);$read();
same([0,true],[$asks(storefrontDom($page())),$list()!==''&&!str_contains($list(),State::ActionRequired->label())],'Complete details ask for nothing');
$member=staffUser([Staff::VIEW]);Illuminate\Support\Facades\Auth::setUser($member);
same(['Earlier Holder','earlier@former.example'],array_values(array_intersect_key(DomainDecisions::for($d->fresh(),families:RecordFamilies::read($d->fresh(),$clock->now()))['Contacts'],['value'=>1,'sub'=>1])),'Staff read the owner the registrar has');
Illuminate\Support\Facades\Auth::setUser($user);
$state->contacts['registrant']=[...$earlier,'Phone'=>'','PostalCode'=>' '];$read();
$html=$page('?edit=contacts');$dom=storefrontDom($html);
foreach (['Earlier','Former Company','77 Private Road','97301','Salem','earlier@former.example','5550177','555-0177'] as $value) { expect(!str_contains($html,$value),'The page never shows an earlier owner: '.$value); }
same(1,$asks($dom),'One notice asks for the missing details');
$row=$dom->evaluate('string(//*[@id="contacts"])');
expect(str_contains($row,'phone')&&str_contains($row,'postal code')&&!str_contains($row,'city'),'The row names exactly the blank fields');
expect(str_contains($list(),State::ActionRequired->label()),'The list has the same status');
same(['action_required',false],[$staff()['key'],$staff()['act']],'Staff read the same status, without a task of their own');
same([(string)$user->email,(string)$user->first_name],[$field($dom,'email_address')->getAttribute('value'),$field($dom,'first_name')->getAttribute('value')],'The form starts with the customer’s own account');

// The registrar emails the auth code to the owner. Without an email there, the row says what to add. An address the customer can't see changes nothing.
$code=static fn(DOMXPath $dom)=>$dom->evaluate('string(//*[@id="auth_code_email"])');
expect(str_contains($code($dom),'Email code'),'A hidden address still gets the code');
$state->contacts['registrant']['EmailAddress']='';$read();
expect(str_contains($text=$code(storefrontDom($page())),'Add the domain owner’s email first.')&&!str_contains($text,'Email code'),'No email there, no code to send');

// A shared or reassigned mailbox proves nothing: the customer's own confirmed email at the registrar opens nothing either.
$state->contacts['registrant']['EmailAddress']=(string)$user->email;$read();
DB::table('users')->where('id',$user->id)->update(['email_verified_at'=>now()]);$dom=storefrontDom($html=$page('?edit=contacts'));
expect(!str_contains($html,'Former Company')&&$field($dom,'address1')->getAttribute('value')!=='77 Private Road','The form never starts with the registrar’s details');
expect(str_contains($html,'Saving replaces all contacts for this domain at the registrar.'),'The form says what a save does');

// Reading is lenient, saving is not.
$before=Operation::count();$typed=[...$registrant,'phone'=>''];
$controller->manage($post('contacts',['role'=>'all','contact'=>$typed]),$d->id,'contacts');
same([$before,true],[Operation::count(),$session->get('errors')->has('contact.phone')],'A save still needs every required detail');$session->forget(['errors','_old_input','domains_failed_form']);

// The customer's save ends the question, and the older read doesn't bring it back.
$controller->manage($post('contacts',['role'=>'all','contact'=>$registrant]),$d->id,'contacts');$op=$d->operations()->where('action','contacts')->latest('id')->firstOrFail();
same([0,false],[$asks(storefrontDom($page())),str_contains($list(),State::ActionRequired->label())],'A save on its way asks for nothing');
$clock->instant=$clock->now()->modify('+1 minute');same('succeeded',$management->run($op->id,$driver)->state,'The registrar confirms the details');
$html=$page('?edit=contacts');
same([0,$registrant['address1'],false],[$asks(storefrontDom($html)),$field(storefrontDom($html),'address1')->getAttribute('value'),str_contains($html,'Former Company')],'A confirmed change is newer than the read');
same('active',$staff()['key'],'Staff read Active again');
echo "Incomplete owner details: customer page, list, staff status and form start passed.\n";$nativeSuccessful=true;
