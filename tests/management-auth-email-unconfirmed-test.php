<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
use Paymenter\Extensions\Servers\Domains\Management\Contacts\SavedContacts;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{ManagementProgress, OwnerPorts};
// An auth code email whose send reply was lost stays unconfirmed: never resent and never marked sent. It no longer holds
// nameserver changes, the customer gets a step instead of an endless wait, and Check status says what the read showed.
$fixtureTransferRegistrars=['namesilo'];
require __DIR__.'/Support/management-namesilo.php';
require __DIR__.'/Support/staff-panel.php';
require_once __DIR__.'/Support/operation-row.php';
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{ManagementCheck, StaffOperationReview, StaffReviewHistory};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations;
use Paymenter\Extensions\Servers\Domains\Management\Changes\DomainManagement;
use Paymenter\Extensions\Servers\Domains\Presentation\RequestStatus;
use Paymenter\Extensions\Servers\Domains\Presentation\Reader;
[$d,$driver]=$holding('email-unconfirmed'); $ms->fault='lost'; $op=$submit($d,$driver,'auth_code_email');
same('uncertain',$management->run($op->id,$driver)->state,'Fixture: the email acknowledgement is lost');
$ms->fault=''; $ms->route='apibatch'; same('uncertain',$management->reconcile($op->id,$driver)->state,'Fixture: a read cannot confirm the email');
// Nameservers do not wait for it. The lock, contacts and another email still do.
$refused=null;
same(['nameservers'],$management->available($user,$d->fresh(),$driver,['nameservers','lock','contacts','auth_code_email'],$refused),'Only a change the email cannot affect opens');
same((int)$op->id,$refused,'The rest still say they wait for the email');
same((int)$op->id,(int)$submit($d->fresh(),$driver,'auth_code_email')->id,'Asking again returns the same unconfirmed email, not a new one');
try{$submit($d->fresh(),$driver,'lock',['locked'=>false]);throw new LogicException('lock admitted');}
catch(DomainException $e){same('Prior operation unresolved.',$e->getMessage(),'The lock still waits for the email');}
$ms->route='api'; $ns=$submit($d->fresh(),$driver,'nameservers',['nameservers'=>['ns3.example.net','ns4.example.net']]);
Illuminate\Support\Facades\Cache::forget('domains-write-slot:'.$ns->account_fingerprint);
same('succeeded',$management->run($ns->id,$driver)->state,'A nameserver change goes ahead');
same(['retrieveAuthCode','changeNameServers'],array_column($writes(),0),'The email was sent once and never again');
same(['uncertain','management_unconfirmed'],[$op->fresh()->state,$op->fresh()->safe_code],'The email stays unconfirmed');
// The customer is told what we know and what to do, not that we will keep trying.
Carbon\Carbon::setTestNow(now()->addMinutes(10));Carbon\CarbonImmutable::setTestNow(now());
$row=ManagementProgress::for($d->fresh())['auth_code_email'];
same([true,'warning',true],[str_contains($row['text'],'contact support'),$row['tone']??null,$row['pending']],'The customer gets a step for the unconfirmed email');
// The email goes to the admin contact at NameSilo and to the owner at Enom. An address we have not saved is never guessed.
$at=static function(string $registrar,int $generation=0)use($d):array {
    $copy=$d->fresh();$copy->registrar_key=$registrar;$copy->authority_generation+=$generation;$route=OwnedDomains::authCodeRoute(OwnedDomains::authCodeRecipient($copy));
    return [OwnedDomains::authCodeSender($copy),preg_match('/\S+@[^\s,]+/',$route,$email)?rtrim($email[0],'.'):null];};
$admin=Paymenter\Extensions\Servers\Domains\Models\Operation::create(operationRow(['domain_id'=>$d->id,'service_id'=>$d->service_id,'server_id'=>$d->server_id,'registrar_key'=>$d->registrar_key,'account_fingerprint'=>$d->account_fingerprint,
    'authority_generation'=>$d->authority_generation,'authorized_by'=>(int)$user->id,'operation_key'=>hash('sha256','admin-contact-change'),'action'=>'contacts','term'=>1,'funding_basis'=>'non_billable_management','state'=>'succeeded',
    'payload'=>['role'=>'admin','contact'=>['email_address'=>'admin@example.com']],'policy'=>[]]));
$owner=SavedContacts::contacts($d->fresh())['registrant']['email_address'];
same([['NameSilo','admin@example.com'],['Enom',$owner]],[$at('namesilo'),$at('enom')],'The sender is the registrar and the address is the contact it writes to');
same([['NameSilo',null],['Enom',null]],[$at('namesilo',1),$at('enom',1)],'With no saved contact the line names no address');
Illuminate\Support\Facades\DB::table('domains_operations')->where('id',$admin->id)->delete();
// Staff Check status reads again, and the toast, notice and History say what it showed.
$staff=staffUser(['admin.domains.view','admin.domains.operations.recheck','admin.domains.manage',StaffOperationReview::permission('mark_failed')]);Illuminate\Support\Facades\Auth::setUser($staff);
app()->instance(DomainManagement::class,$management);app()->instance(OwnerPorts::class,new OwnerPorts(static fn()=>$driver));
$clock->instant=$clock->now()->modify('+20 minutes');$ms->route='apibatch';
(new StaffOperations($clock))->run($staff,$op->domain_id,$op->id,'recheck',StaffOperationReview::ticket($staff->id,$op->domain_id,$op->id,'recheck',StaffOperationReview::stamp($op->fresh(),$op->domain->fresh()),$clock),'Check status');
same('uncertain',$op->fresh()->state,'Check status never marks the email sent');
same(['retrieveAuthCode','changeNameServers'],array_column($writes(),0),'Check status never resends the email');
$words=ManagementCheck::words($op->fresh());
same([ManagementCheck::UNCONFIRMED,false,ManagementCheck::EMAIL],[$words['title'],$words['confirmed'],$words['detail']],'The check result names why it stays unconfirmed');
expect(str_starts_with($words['body'],'Checked '),'The result says when it was checked: '.$words['body']);
same('Status check: still unconfirmed',collect(StaffReviewHistory::rows($op->fresh()))->last()['event'],'History keeps the check result');
// Staff close it. The customer checks the inbox, not a setting, and staff read the closed result.
(new StaffOperations($clock))->run($staff,$op->domain_id,$op->id,'mark_failed',StaffOperationReview::ticket($staff->id,$op->domain_id,$op->id,'mark_failed',StaffOperationReview::stamp($op->fresh(),$op->domain->fresh()),$clock),'The registrar found no email');
$row=ManagementProgress::for($d->fresh())['auth_code_email'];
same([RequestStatus::EMAIL_NOT_CONFIRMED,RequestStatus::NOT_CONFIRMED],[$row['text'],$row['outcome']],'A closed email request sends the customer to the inbox');
require dirname(__DIR__).'/Domains/routes/web.php';require dirname(__DIR__).'/Domains/routes/owned.php';Illuminate\Support\Facades\Route::getRoutes()->refreshNameLookups();
same(['unconfirmed'],array_column(domainHistory($d,Reader::Customer,'auth_code_email'),'outcome'),'History does not say that the email failed');
$nativeSuccessful=true;echo "Unconfirmed auth code email passed.\n";
