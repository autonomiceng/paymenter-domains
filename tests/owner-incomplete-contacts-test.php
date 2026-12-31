<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. A domain whose owner has blank fields at the registrar: what its customer sees, and whose details the form starts with.
declare(strict_types=1);
require __DIR__.'/Support/management.php';
require __DIR__.'/Support/owner-management-ready.php';
require_once __DIR__.'/Support/staff-panel.php';
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache, Crypt, DB};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;
use Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedDomainController;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{ManagementProgress, ManagementRequest};
use Paymenter\Extensions\Servers\Domains\Management\Contacts\AuthCodeRecipient;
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

// The registrar emails the auth code to the owner. An earlier owner must never receive it.
$code=static fn(DOMXPath $dom)=>$dom->evaluate('string(//*[@id="auth_code_email"])');
$canSend=static fn(DOMXPath $dom)=>$dom->query('//*[@id="auth_code_email"]//input[@name="recipient_digest"]')->length===1;
$confirm=static fn(DOMXPath $dom)=>$dom->query('//*[@id="auth_code_email"]//input[@name="contact_email" and not(@value)]')->length;
$lastCode=static fn()=>$d->operations()->where('action','auth_code_email')->latest('id')->firstOrFail();
$before=Operation::count();
$controller->manage($post('auth_code_email'),$d->id,'auth_code_email');
same($before,Operation::count(),'A direct request cannot send to the earlier owner');
same(1,$confirm($dom),'An unfamiliar owner needs an exact address before a code can be requested');
$session->forget(['errors','_old_input','domains_failed_form']);
$controller->manage($post('auth_code_email',['contact_email'=>'another@example.org']),$d->id,'auth_code_email');
$wrong=$lastCode(); $state->calls=[];
same('rejected',$management->run($wrong->id,$driver)->state,'An incorrect address closes unsent');
$failure=$owners->present($d->fresh())->management['auth_code_email'];
same(['No code was sent. That isn’t the domain owner’s email.',true],[$failure['progress']['text']??null,isset($failure['progress']['again'])],'The page explains the stop and wait');
$waiting=storefrontDom($page());
same(1,$waiting->query('//*[@id="auth_code_email"]//time[@data-domains-time]')->length,'The retry time is localized');
same(1,$waiting->query('//*[@id="auth_code_email"]//a[contains(@href,"edit=contacts")]')->length,'Contacts can be corrected during the wait');
same(['GetDomainInfo','GetContacts'],array_column($state->calls,0),'Only the ownership and contact reads run');
expect(!str_contains(json_encode($wrong->payload),'another@example.org'),'No typed address is retained');
$controller->manage($post('auth_code_email',['contact_email'=>$earlier['EmailAddress']]),$d->id,'auth_code_email');
same($wrong->id,$lastCode()->id,'Even a correct entry must wait after a wrong one');
$session->forget(['errors','_old_input','domains_failed_form']);
$clock->instant=$clock->now()->modify('+11 minutes');
Carbon\Carbon::setTestNow($clock->instant); Carbon\CarbonImmutable::setTestNow($clock->instant);
Cache::flush();
$state->contacts['registrant']['EmailAddress']='';$read();
$blank=storefrontDom($page());
same(0,$blank->query('//*[@id="auth_code_email"]//form')->length,'No email there, no code to send');

// A shared or reassigned mailbox proves nothing: the customer's own confirmed email at the registrar opens nothing either.
$state->contacts['registrant']['EmailAddress']=(string)$user->email;$read();
DB::table('users')->where('id',$user->id)->update(['email_verified_at'=>null]);
expect(!$canSend(storefrontDom($page())),'The account address must be verified');
DB::table('users')->where('id',$user->id)->update(['email_verified_at'=>now()]);$dom=storefrontDom($html=$page('?edit=contacts'));
expect($canSend($dom)&&str_contains($code($dom),$user->email),'A verified account match shows its address and needs no contact change');
expect(!str_contains($html,'Former Company')&&$field($dom,'address1')->getAttribute('value')!=='77 Private Road','The form never starts with the registrar’s details');
expect(str_contains($html,'Saving replaces all contacts for this domain at the registrar.'),'The form says what a save does');

// Reading is lenient, saving is not.
$before=Operation::count();$typed=[...$registrant,'phone'=>''];
$controller->manage($post('contacts',['role'=>'all','contact'=>$typed]),$d->id,'contacts');
same([$before,true],[Operation::count(),$session->get('errors')->has('contact.phone')],'A save still needs every required detail');$session->forget(['errors','_old_input','domains_failed_form']);

// The customer's save ends the question, and the older read doesn't bring it back.
$beforeContactSave = $post('auth_code_email');
$registrant['email_address'] = 'new-saved-contact@example.com';
$controller->manage($post('contacts',['role'=>'all','contact'=>$registrant]),$d->id,'contacts');$op=$d->operations()->where('action','contacts')->latest('id')->firstOrFail();
same([0,false],[$asks(storefrontDom($page())),str_contains($list(),State::ActionRequired->label())],'A save on its way asks for nothing');
$clock->instant=$clock->now()->modify('+1 minute');same('succeeded',$management->run($op->id,$driver)->state,'The registrar confirms the details');
$html=$page('?edit=contacts');
same([0,$registrant['address1'],false],[$asks(storefrontDom($html)),$field(storefrontDom($html),'address1')->getAttribute('value'),str_contains($html,'Former Company')],'A confirmed change is newer than the read');
expect($canSend(storefrontDom($html))&&str_contains($code(storefrontDom($html)),$registrant['email_address']),'Confirmed contacts replace the earlier recipient');

$controller->manage($beforeContactSave, $d->id, 'auth_code_email');
same(AuthCodeRecipient::changed($d).' Try again.', $session->get('errors')->first('owner_action'),
    'A new saved contact shown on the page can explain why an earlier confirmation stopped');
$session->forget(['errors','_old_input','domains_failed_form']);

// Requests queued before recipient checks have no address to compare.
$controller->manage($post('auth_code_email'),$d->id,'auth_code_email');
$legacy=$lastCode(); $policy=$legacy->policy; $policy['management']['input']=[];
DB::table('domains_operations')->where('id',$legacy->id)->update(['payload'=>Crypt::encryptString('[]'),'policy'=>Crypt::encryptString(json_encode($policy))]);
$state->calls=[]; Cache::flush();
same('rejected',$management->run($legacy->id,$driver)->state,'An older request closes unsent');
$section=$owners->present($d->fresh())->management['auth_code_email'];
same(['No code was sent. Try again.',false,false],[$section['progress']['text'],isset($section['progress']['again']),isset($section['progress']['emailChanged'])],'No comparison means no mismatch and no wait');
same([],$state->calls,'No registrar call for an older request');
expect($canSend(storefrontDom($page())),'The current contact can ask again without a sync');

$controller->manage($post('auth_code_email'),$d->id,'auth_code_email');
expect($lastCode()->id!==$legacy->id,'An immediate request for the same address can proceed');
$state->fault='GetContacts'; $state->calls=[]; Cache::flush();
same('rejected',$management->run($lastCode()->id,$driver)->state,'An unreadable reply closes unsent');
same(AuthCodeRecipient::CHECK,ManagementProgress::for($d->fresh())['auth_code_email']['text'],'The customer knows the check failed');
expect(!in_array('SynchAuthInfo',array_column($state->calls,0),true),'A failed check never sends');
$state->fault = '';
$refusals = [];
$before = Operation::count();
$confirmation = ['recipient_digest' => AuthCodeRecipient::digest($earlier['EmailAddress'])];
foreach ([$earlier['EmailAddress'], 'alternate@example.com'] as $hidden) {
    $state->contacts['registrant']['EmailAddress'] = $hidden;
    $read();
    $html = $page();
    expect(!$canSend(storefrontDom($html)) && !str_contains($html, $hidden), 'The current email is withheld');
    $state->calls = [];
    $controller->manage($post('auth_code_email', $confirmation), $d->id, 'auth_code_email');
    same([$before, []], [Operation::count(), $state->calls], 'A hidden recipient cannot be confirmed by a stale form');
    $refusals[] = $session->get('errors')->first('owner_action');
}
same([AuthCodeRecipient::RETRY, AuthCodeRecipient::RETRY], $refusals,
    'The same confirmation gets the same neutral refusal for different hidden addresses');
$stale = $post('auth_code_email', ['recipient_digest' => AuthCodeRecipient::digest($registrant['email_address'])]);
$state->contacts['registrant']=$earlier;$read();
$before=Operation::count();
$controller->manage($stale,$d->id,'auth_code_email');
same($before,Operation::count(),'A form opened before the sync cannot send to a different address');
same(AuthCodeRecipient::RETRY, $session->get('errors')->first('owner_action'), 'A stale form is refused without disclosing an unfamiliar recipient');
$dom=storefrontDom($html=$page());
expect(!$canSend($dom)&&!str_contains($html,$earlier['EmailAddress']),'A later sync overrides the saved address without disclosing the new one');
same(1,$dom->query('//dialog[@id="confirm-auth_code_email"]//a[contains(@href,"edit=contacts")]')->length,'An unfamiliar recipient offers contact editing inside the dialog');
expect(!str_contains($dom->evaluate('string(//*[@id="contacts"])'),$registrant['email_address']),'The Contacts row no longer offers the outdated address');
$controller->manage($post('auth_code_email',['contact_email'=>' '.strtoupper($registrant['email_address']).' ']),$d->id,'auth_code_email');
same([$before,AuthCodeRecipient::RETRY],[Operation::count(),$session->get('errors')->first('owner_action')],'The known outdated address is refused locally without starting a wait');
$session->forget(['errors','_old_input','domains_failed_form']);
Illuminate\Support\Facades\Cache::flush();
$state->contacts['registrant']['EmailAddress']='alternate@example.com';$read();
$controller->manage($post('auth_code_email',['contact_email'=>' ALTERNATE@example.com ']),$d->id,'auth_code_email');
$op=$lastCode();
same(true,$owners->present($d->fresh())->management['auth_code_email']['progress']['entered'],'An alternate email is recognized while the request is pending');
$state->calls=[];
same('succeeded',$management->run($op->id,$driver)->state,'A matching alternate address works without a contact change');
same(['GetDomainInfo','GetContacts','SynchAuthInfo','GetDomainInfo'],array_column($state->calls,0),'One recipient read and no contact write');
same(true,ManagementProgress::for($d->fresh())['auth_code_email']['entered'],'The accepted request remembers the entry without storing it');
expect(!str_contains($page(),'alternate@example.com'),'The email is not disclosed in the result');
same('active',$staff()['key'],'Staff read Active again');
// A form opened before recipient confirmation was added still has a valid request key.
$clock->instant = $clock->now()->modify('+11 minutes');
Carbon\Carbon::setTestNow($clock->instant); Carbon\CarbonImmutable::setTestNow($clock->instant);
Cache::flush();
$state->contacts['registrant']['EmailAddress'] = $registrant['email_address'];
$read();
$oldTab = $post('auth_code_email');
$oldTab->request->remove('recipient_digest');
$before = Operation::count();
$state->calls = [];
$controller->manage($oldTab, $d->id, 'auth_code_email');
same([$before, [], AuthCodeRecipient::RETRY], [Operation::count(), $state->calls, $session->get('errors')->first('owner_action')],
    'A valid old confirmation without a recipient refuses without checking, sending or claiming an address change');
$session->forget(['errors','_old_input','domains_failed_form']);
$controller->manage($post('auth_code_email'), $d->id, 'auth_code_email');
$fresh = $lastCode();
same('succeeded', $management->run($fresh->id, $driver)->state, 'A fresh confirmation works immediately for the same address');
same(1, array_count_values(array_column($state->calls, 0))['SynchAuthInfo'] ?? 0, 'Only the fresh confirmation sends a code');

echo "Incomplete owner details: customer page, list, staff status and form start passed.\n";$nativeSuccessful=true;
