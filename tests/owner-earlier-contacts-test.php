<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. An imported domain whose registrar still names an earlier owner: no customer page shows those details. Staff read them.
declare(strict_types=1);
require __DIR__.'/Support/management.php';
require __DIR__.'/Support/owner-management-ready.php';
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Crypt, DB, Log};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{ObservationProjection, ObservationRecords};
use Paymenter\Extensions\Servers\Domains\Holding\Retention\DepartureChecks;
use Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedDomainController;
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementRequest;
use Paymenter\Extensions\Servers\Domains\Management\Contacts\SavedContacts;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain};
use Paymenter\Extensions\Servers\Domains\Presentation\{DomainPage, Missing, OwnedDomain, RecordFamilies};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Data\DomainSnapshot;
use Paymenter\Extensions\Servers\Domains\Data\TransferStatus;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\ObservationReader;
$binding=AccountBindings::binding(Account::where('server_id',$d->server_id)->sole());$reader=new ObservationReader($binding,$exchange);
$request=new ManagementRequest($binding,'earlier-owner',$d->domain,'discovery',[],$d->provider_domain_id,domainId:$d->id);
$read=static function()use($d,$reader,$binding,$clock,$request):void {
    $clock->instant=$clock->now()->modify('+1 minute');
    ObservationRecords::save($d->fresh(),$reader->discover($request,requestContext($binding,CallConsumer::Staff,$clock,stopOnReadFailure:true)),$clock->now(),$reader->observationCapabilities());
};
$pages=new OwnedDomainController($owners);
$get=static function(string $path)use($user,$session):Request { $r=Request::create($path);$r->setUserResolver(fn()=>$user->fresh());$r->setLaravelSession($session);return $r; };
$earlier=['FirstName'=>'Earlier','LastName'=>'Holder','OrganizationName'=>'Former Company','Address1'=>'77 Private Road','City'=>'Salem','StateProvince'=>'OR','PostalCode'=>'97301','Country'=>'US','EmailAddress'=>(string)$user->email,'Phone'=>'+1.5035550177'];
$private=['Earlier','Holder','Former Company','77 Private Road','97301','Salem','5550177','555-0177','earlier@former.example'];
$page=static function(string $case,string $query='')use($pages,$get,$d,$private):DOMXPath {
    $html=$pages->show($get('/domains/'.$d->id.$query),$d->id)->render();
    foreach ($private as $value) { expect(!str_contains($html,$value),$case.' never shows an earlier owner: '.$value); }
    return storefrontDom($html);
};
$row=static fn(DOMXPath $dom)=>preg_replace('/\s+/',' ',$dom->evaluate('string(//*[@id="contacts"])'));
$staffRow=static fn()=>array_column(RecordFamilies::read($d->fresh(),$clock->now())['rows'],null,'kind')['contacts'];

$registration=$owners->operation($d);$payload=$registration->payload;
$store=static fn(array $payload)=>DB::table('domains_operations')->where('id',$registration->id)->update(['payload'=>Crypt::encryptString(json_encode($payload))]);
$store(array_diff_key($payload,['contacts'=>1]));

// A shared or reassigned mailbox proves nothing, so even the customer's own confirmed email opens nothing.
DB::table('users')->where('id',$user->id)->update(['email_verified_at'=>now()]);
$state->contacts=array_fill_keys(['registrant','admin','tech','auxbilling'],$earlier);$read();
expect(str_contains($text=$row($page('The Contacts row and its form','?edit=contacts')),RecordFamilies::ON_FILE)&&str_contains($text,'Edit'),'The row says the registrar has an owner and offers the form');
same('Earlier Holder',$staffRow()['owner']['name'],'Staff read the registrar’s owner');

$state->contacts=array_fill_keys(['registrant','admin','tech','auxbilling'],['EmailAddress'=>'earlier@former.example']+$earlier);$read();
$dom=$page('A domain list');foreach ($private as $value) { expect(!str_contains($pages->index($get('/domains'))->render(),$value),'The list never shows '.$value); }

// The registrar's verification notice names an address only when the owner saved here has it.
$verify=static fn(string $email)=>ObservationProjection::save($d->fresh(),new DomainSnapshot($binding,$d->domain,true,providerAutoRenew:false),TransferStatus::Unknown,$clock->now(),['required'=>true,'suspension'=>null,'email'=>$email]);
$notice=static fn(DOMXPath $dom)=>$dom->evaluate('string(//*[contains(.,"verification email") and not(*[contains(.,"verification email")])])');
$verify('earlier@former.example');
$dom=$page('The verification notice');
expect(str_contains($notice($dom),'update the contacts')&&$dom->query('//a[@data-domains-key="edit_contacts"][@data-dialog-open]')->length===1,'Without the address, the notice opens the contacts form');
// With no form to open, it names the way to reach support that this site has, or none.
$paused=new OwnedDomain(...['departureSuspected'=>true]+get_object_vars($owners->present($d->fresh())));$sheet=DomainPage::sheet($paused,null);
$step=static function() use ($paused,$sheet):array { $support=Missing::ticket(Missing::supportUrl());$shown=DomainPage::verificationNotice($paused,$sheet,$support);return [$shown['text'],$shown['action']['url']??null,$support['label']??null]; };
config(['settings.tickets_disabled'=>true,'domains.support_url'=>null]);[$plain,$url]=$step();same(null,$url,'No way to reach support, no button');
config(['domains.support_url'=>'mailto:help@shop.example']);[$text,$url,$label]=$step();
same(['mailto:help@shop.example',true],[$url,$text!==$plain&&str_starts_with($text,$plain)&&str_contains($text,lcfirst($label))],'An email link is named as its button is');
config(['settings.tickets_disabled'=>false]);[$text,$url,$other]=$step();
same([Missing::ticketUrl(),true],[$url,$other!==$label&&str_contains($text,lcfirst($other))],'The ticket form is named as its button is');
config(['domains.support_url'=>null]);
$held = new OwnedDomain(...['changesUnavailable'=>true, 'management'=>[]] + get_object_vars($owners->present($d->fresh())));
$heldPage = $pages->show($get('/domains/'.$d->id), $d->id)->with('domain', $held)->render();
$notices = storefrontDom($heldPage)->query('//*[@data-piece="notice"]//a[@href="'.Missing::ticketUrl().'"]');
same(1, $notices->length, 'Verification and a hold on changes share one support action');

// Whatever keeps the saved owner from being read, the address stays out. Only a failure nobody expects is logged, without its message.
$logged=[];Log::listen(static function($event)use(&$logged):void{$logged[]=[$event->level,$event->context];});
DB::table('domains_operations')->where('id',$registration->id)->update(['payload'=>'unreadable']);
same([null,[]],[SavedContacts::customerVerification($d->fresh())['email'],$logged],'Unreadable details name no address');
$broken=new class extends Domain { protected $table='domains_domains';public function operations():\Illuminate\Database\Eloquent\Relations\HasMany { throw new RuntimeException('earlier@former.example'); } };
same(null,SavedContacts::customerVerification($broken->newQuery()->findOrFail($d->id))['email'],'A failed read names no address');
same([1,'warning',$d->id,false],[count($logged),$logged[0][0]??null,$logged[0][1]['record']??null,str_contains(json_encode($logged),'@')],'The failure is logged without the address');
$store($payload);$own=$payload['contacts']['registrant']['email_address'];$verify($own);
expect(str_contains($notice($page('The verification notice for the saved owner')),$own),'The address saved here is named');
$store(array_diff_key($payload,['contacts'=>1]));$read();

// A failed read shows what was last confirmed, and a possible departure pauses every change.
ObservationRecords::failPrimary($d->fresh(),$clock->now());
$dom=$page('A failed read');expect(str_contains($row($dom),RecordFamilies::ON_FILE),'A failed read keeps the row useful');
same('Earlier Holder',$staffRow()['confirmed']['value']['name'],'Staff read the last confirmed owner');
ObservationRecords::failPrimary($d->fresh(),$clock->now(),'domain_not_in_account');
expect(DepartureChecks::suspected($d->fresh()),'The domain may have left');
$page('A paused domain');
echo "An earlier owner's details: contacts row and form, list, verification notice, failed read and paused domain passed.\n";$nativeSuccessful=true;
