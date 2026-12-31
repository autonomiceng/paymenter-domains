<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/management-namesilo.php';
// Real native DB facade is required by the public management port's outside-lock guard.
(static function (): void { require __DIR__.'/Support/demo-c-ds-management.php'; })();
require __DIR__.'/Support/owner-pages.php';
require __DIR__.'/Support/staff-panel.php';
use Paymenter\Extensions\Servers\Domains\Data\{Capabilities,Capability,NameserverEvidence};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{ObservationRecords,ObservationProjection};
use Paymenter\Extensions\Servers\Domains\Holding\Customer\DnsFacts;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\{Management,Dns,Profile};
use App\Models\Invoice;
use Illuminate\Support\Facades\{Auth,Cache};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;
use Paymenter\Extensions\Servers\Domains\Data\{PrivacyMode, Support};
[$d,$driver,$original]=$holding('earlier-admin');
same(PrivacyMode::Free,$driver->capabilities()->privacy,'Free privacy declared');
foreach (['dns','ds'] as $cap) { same(Support::Supported,$driver->capabilities()->get($cap)->support,'NameSilo takes record changes: '.$cap); }
same(Support::Unsupported,$driver->capabilities()->get('auth_code_display')->support,'Showing the code is unsupported');
// The owner still matches, but the admin contact changed after the customer asked.
$ms->privacy=true;
$pending=$submit($d,$driver,'auth_code_email');
$ms->ids=['administrative'=>'725','registrant'=>'726'];
$ms->profiles['725']=['email'=>'previous@example.org'];
$ms->profiles['726']=['email'=>$owners->operation($d)->payload['contacts']['registrant']['email_address']];
$management->run($pending->id,$driver);
same([],$writes(),'An earlier admin never receives the code');
same('rejected',$pending->fresh()->state,'The request ends without a send');
// A later sync can fail to read the admin email even after the wait has ended.
$clock->instant=$clock->now()->modify('+11 minutes');
Carbon\Carbon::setTestNow($clock->instant); Carbon\CarbonImmutable::setTestNow($clock->instant);
$sync=static function(array $contacts)use($d,$driver,$clock,$owners):array {
    ObservationRecords::save($d->fresh(),['settings'=>['contacts'=>$contacts]],$clock->now(),$driver->observationCapabilities());
    return $owners->present($d->fresh())->management['auth_code_email'];
};
$unknown=$sync(['state'=>'unknown','facts'=>[]]);
same([true,false],[$unknown['progress']['emailChanged']??false,isset($unknown['digest'])],'A failed sync cannot restore the rejected admin address');
$blank=$sync(['state'=>'partial','facts'=>['contacts'=>['admin'=>['email_address'=>'']]]]);
same(true,$blank['missingEmail']??false,'A confirmed blank address replaces the warning');
[$d,$driver,$original]=$holding('baseline');
staffPanel(); $viewer=staffUser([Staff::VIEW]); Auth::setUser($viewer);
$ms->ids=['administrative'=>'725'];
$ms->profiles['725']['email']=$owners->operation($d)->payload['contacts']['admin']['email_address'];
foreach ([['nameservers',['nameservers'=>['NS3.EXAMPLE.NET.','ns4.example.net']],'changeNameServers'],['lock',['locked'=>false],'domainUnlock'],
    ['lock',['locked'=>true],'domainLock'],['privacy_enable',[],'addPrivacy'],['privacy_disable',[],'removePrivacy'],['auto_renew_off',[],'removeAutoRenewal'],['auth_code_email',[],'retrieveAuthCode']] as [$action,$payload,$cmd]) {
    Cache::flush(); $ms->calls=[]; $op=$submit($d,$driver,$action,$payload);
    same('succeeded',$management->run($op->id,$driver)->state,'Readback confirms '.$action);
    same([$cmd],array_column($writes(),0),'Exactly one mapped write');
    same(null,$op->invoice_id,'Free baseline has no invoice');
    if (in_array($action,['privacy_enable','privacy_disable'],true)) {
        same($action==='privacy_enable',$owners->present($d->fresh())->management['privacy']['state'],'Customer reads confirmed NameSilo privacy');
        same($action==='privacy_enable'?'On':'Off',DomainDecisions::for($d->fresh())['WHOIS privacy']['value'],'Staff reads confirmed NameSilo privacy');
    }
    $nativeBeforeReplay = nativeFinancialSnapshot($op);
    $before=$ms->calls; $management->run($op->id,$driver); same($before,$ms->calls,'Completed operation never replays');
    same($nativeBeforeReplay, nativeFinancialSnapshot($op), 'Replay preserves native/financial state');
}
// The lock, privacy and auto-renew are already as asked: the registrar says so and changes nothing, and the read after it confirms them.
foreach ([['lock',['locked'=>true]],['privacy_disable',[]],['auto_renew_off',[]]] as [$action,$payload]) {
    Cache::flush(); same('succeeded',$management->run($submit($d,$driver,$action,$payload)->id,$driver)->state,'Already as asked confirms '.$action);
}
same(['email_accepted'=>true],$op->fresh()->managementAttempt()?->ack,'Email acceptance only');
try { $submit($d,$driver,'auth_code_email'); throw new LogicException('Missing cooldown'); } catch (DomainException) {}
$before=Invoice::count(); $calls=$ms->calls;
foreach (['privacy_purchase','privacy_renew','ds_add','glue_add','auth_code_display'] as $action) {
    try { $submit($d,$driver,$action); throw new LogicException('Unsupported request admitted'); } catch (DomainException) {}
}
foreach (['glue_add','glue_update'] as $action) {
    try { $submit($d,$driver,$action,['host'=>'ns1.'.$d->domain,'ip'=>'2606:4700:4700::1111']); throw new LogicException('IPv6 glue admitted'); } catch (DomainException) {}
}
same($before,Invoice::count(),'Unsupported paid actions never invoice'); same($calls,$ms->calls,'Unsupported actions never perform I/O');
foreach (['127.0.0.1','ns1.123','-bad.example.net'] as $host) {
    try { $driver->validate('nameservers',['nameservers'=>[$host,'ns2.example.net']],$d->domain); throw new LogicException('Bad host accepted'); } catch (DomainException) {}
}
[$d,$driver]=$holding('privacy');$before=Invoice::count();
foreach (['privacy_enable'=>true,'privacy_disable'=>false] as $action=>$choice) {
    Cache::flush();
    if (!$choice) {
        $form=new \Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementForms($management,$ports);
        try { $form->submit($user,$d->fresh(),$action,[],$key()); throw new LogicException('A disable requires confirmation'); }
        catch (\Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerConfirmRequired) {}
    }
    $op=$management->run($submit($d,$driver,$action)->id,$driver);
    same(['succeeded',$choice,$choice,null,$before],[$op->state,$ms->privacy,$d->fresh()->renewal_policy['privacy'],$op->invoice_id,Invoice::count()],'Free protection and policy agree');
}
foreach ([255,210] as $code) {
    Cache::flush();
    $refusal=new \Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Management($binding,static function($o,$cmd,$p,$timeout)use($managementExchange,$code) {
        return $cmd==='addPrivacy'?json_encode(['request'=>['operation'=>$cmd],'reply'=>['code'=>$code,'detail'=>'Synthetic refusal']]):$managementExchange($o,$cmd,$p,$timeout);
    });
    $op=$management->run($submit($d,$refusal,'privacy_enable')->id,$refusal);
    $section=$owners->present($d->fresh())->management['privacy'];
    same([true,false],[$section['progress']['refused']??null,$section['state']],'The refused row keeps its confirmed value');
    same(['rejected','management_provider_refused',false],[$op->state,$op->safe_code,$d->fresh()->renewal_policy['privacy']],'Unchanged readback ends refusal');
}
$ms->ids=['administrative'=>'725'];
$ms->profiles['725']=['email'=>$owners->operation($d)->payload['contacts']['admin']['email_address']];
Cache::flush();$ms->apply=false;
same('uncertain',$management->run($submit($d,$driver,'privacy_enable')->id,$driver)->state,'An unconfirmed send stays unknown');
$section=$owners->present($d->fresh())->management['privacy'];
same([true,[]],[$section['progress']['unknown']??null,$section['actions']],'No second toggle before a confirmed read');
$ms->apply=true;
foreach (['lock'=>['locked'=>false],'auth_code_email'=>[]] as $action=>$input) {
    Cache::flush();
    same('succeeded',$management->run($submit($d,$driver,$action,$input)->id,$driver)->state,'Unconfirmed protection does not prevent transfer out');
}
$ms->profiles=[];
// Use the sealed transfer and registrar read path, with the included privacy requested at checkout.
foreach ([true,false] as $paid) {
    $clock->instant=$now;Carbon\Carbon::setTestNow($now);Carbon\CarbonImmutable::setTestNow($now);Cache::flush();
    \Illuminate\Support\Facades\DB::table('domains_read_budgets')->delete();
    if (!$paid) {
        $staff=staffUser([Staff::VIEW,'admin.domains.manage','admin.domains.fund','admin.domains.costs']);
        \Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryAccounts::set($user->id,$staff,true,'Complimentary transfer',$clock);
    }
    $ms->privacy=false;
    $op=$newTransfer(placeholderComFixtureName('ns-transfer-protected-'.(int)$paid.'-placeholder.com'),1,$paid);
    same($paid?'paid_invoice':'complimentary',$op->funding_basis,'Correction uses the original acquisition receipt');
    $op->update(['payload'=>[...$op->payload,'privacy'=>true]]);
    $standard=$exchange;
    $exchange=static function($origin,$command,$params,$timeout)use($standard) {
        if ($command!=='transferDomain') { return $standard($origin,$command,$params,$timeout); }
        same(1,$params['private'],'Included protection goes to the registrar with the transfer');
        return json_encode(['request'=>['operation'=>$command],'reply'=>['code'=>300,'detail'=>'synthetic','domain'=>$params['domain'],'order_amount'=>'7.00']]);
    };
    $makeTransfer(1);$op=$engine->execute($op->id);$exchange=$standard;
    same(true,$op->acquisitionAttempt()?->transferAdmission()['privacy']??null,'Privacy frozen at send');
    $observe->name=$op->domain->domain;$observe->fault='';$clock->instant=$now->modify('+6 minutes');
    $done=$reconcile->run($op->id);Carbon\Carbon::setTestNow($clock->now());Carbon\CarbonImmutable::setTestNow($clock->now());
    same(['succeeded','active',['privacy']],[$done->state,$done->domain->status,$done->policy['reconciliation']['observed_corrections']??null],'Transfer finishes before correction');
    Cache::flush();
    $correction=\Paymenter\Extensions\Servers\Domains\Management\Changes\CorrectionWork::produce($done->domain,$management,$driver);
    same(['privacy_enable',null],[$correction?->action,$correction?->invoice_id],'The only correction adds protection for free');
    same('succeeded',$management->run($correction->id,$driver)->state,'Free correction confirmed');
    same(null,\Paymenter\Extensions\Servers\Domains\Management\Changes\CorrectionWork::produce($done->domain,$management,$driver),'No replay after correction');
}
// A real encrypted ledger and engine grant are required to prove unknown DS sends never replay.
require __DIR__.'/Support/demo-c-ds-durable.php';

// Exercise the normal one-use grant with the future capability enabled only on this synthetic account.
[$d,$driver]=$holding('web-forward');
Auth::setUser(staffUser([Staff::VIEW,'admin.domains.manage']));
app()->instance(\Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains::class,$owners);
same(Support::Unsupported,$driver->capabilities()->get('forwarding')->support,'Disabled until destination readback is proven');
$ms->ns=Dns::DEFAULT_NAMESERVERS;
$ms->info=['traffic_type'=>'Custom DNS'];
$d->update(['observation'=>ObservationProjection::recordNameservers($d,NameserverEvidence::observed($ms->ns,'namesilo_domain_info',$clock->now()))]);
ObservationRecords::save($d,['dns'=>['state'=>'complete','records'=>[]]],$clock->now(),$driver->observationCapabilities());
$default=['record_id'=>'c1','type'=>'TXT','host'=>'_domainconnect','value'=>'www.namesilo.com/domainconnect','ttl'=>3600,'distance'=>0];
$other=['name'=>'mail','type'=>'TXT','address'=>'keep'];
same(false,Profile::facts()->spare([$other]),'An existing record rules out setup');
$wire=static function($o,$cmd,$p,$t)use($ms,$managementExchange,$default) {
    if ($cmd==='dnsListRecords') { return json_encode(['request'=>['operation'=>$cmd],'reply'=>['code'=>300,'detail'=>'synthetic','resource_record'=>[$default]]]); }
    if (!in_array($cmd,['domainForward','changeNameServers'],true)) { return $managementExchange($o,$cmd,$p,$t); }
    $ms->calls[]=[$cmd,$p];
    if ($ms->fault==='refused') { return json_encode(['request'=>['operation'=>$cmd],'reply'=>['code'=>210,'detail'=>'synthetic']]); }
    $ms->info=$cmd==='changeNameServers'?['traffic_type'=>'Custom DNS','forward_url'=>'https://stale.example.org']:
        ['traffic_type'=>'Forwarded','forward_url'=>$ms->fault?'N/A':$p['protocol'].'://'.$p['address'],'forward_type'=>'Permanent Forward (301)'];
    return '{}';
};
$enabled=new class($binding,$wire) extends Management {
    public function capabilities(): Capabilities { return new Capabilities($this->binding,['forwarding'=>new Capability(Support::Supported)]); }
};
$first='https://example.org';$next='http://example.org/shop?q=1';
// The key of a nameserver form opened while forwarding was off.
$open=$key();
foreach ([[false,$first,'','succeeded'],[$first,$next,'refused','rejected'],[$first,$next,'','succeeded'],[$next,false,'','succeeded'],[false,$first,'missing','uncertain']] as [$before,$target,$fault,$expected]) {
    $ms->calls=[];$ms->fault=$fault;Cache::flush();
    $op=$submit($d,$enabled,'forwarding',compact('before','target'));
    if ($open) {
        try { $management->request($user,$d->id,'nameservers',['nameservers'=>['ns1.example.net','ns2.example.net']],$open,$driver); throw new LogicException('A queued forward admitted a nameserver change'); }
        catch (\Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementDeferred) { same(0,$d->operations()->where('action','nameservers')->count(),'A queued forward refuses a nameserver form opened before it'); }
        $open=null;
    }
    same($expected,$management->run($op->id,$enabled)->state,'Only an exact readback confirms the forward');
    $management->run($op->id,$enabled);
    $sent=array_values(array_filter($ms->calls,fn($call)=>in_array($call[0],['domainForward','changeNameServers'],true)));
    same([$target?'domainForward':'changeNameServers'],array_column($sent,0),'Only one send, even with no destination on readback');
    same($target?'301':$ms->ns[0],$sent[0][1][$target?'method':'ns1'],'Permanent redirect or stop on the same servers');
    same(match($fault){'missing'=>true,'refused'=>$before,default=>$target},ObservationRecords::current($d->fresh())['settings']['flags']['facts']['forwarding'],'A stale destination never survives stop');
    if ($expected==='succeeded') {
        same(!$target,DnsFacts::page($owners,$d->fresh())?->editable,'DNS records can only be edited while off');
        $edits=\Paymenter\Extensions\Servers\Domains\Admin\Actions\DomainEditActions::for($d->fresh());
        same(!$target,isset($edits['rows']['DNS records']),'Staff editors follow the same guard');
        if ($target) {
            same(false,isset(DomainDecisions::for($d->fresh())['Forwarding']),'The profile also gates staff display');
            try { $submit($d,$driver,'dns',['records'=>[]]); throw new LogicException('Forwarded domain admitted DNS changes'); }
            catch (DomainException) { same('getDomainInfo',end($ms->calls)[0],'Forwarding blocks writes before reading any records'); }
        }
    }
}
// The contactAdd reply is lost. Only a complete account list decides: a match goes on with the change, proven absence lets
// the owner save again, and a contact another customer already holds is never taken. Each case starts from one holding.
require_once __DIR__.'/Support/fixture-cases.php';
$prepared=$holding('contacts');
$lost=static function(string $fault='lost')use($prepared,$submit,$management,$ms,$clock):array {
    [$d,$driver,$original]=[$prepared[0]->fresh(),$prepared[1],$prepared[2]->fresh()]; $contact=[...$original->payload['contacts']['registrant'],'email_address'=>'moved@example.com'];
    $ms->profiles['700001']=array_combine(['first_name','last_name','company','address','address2','city','state','zip','country','email','phone'],array_values($original->payload['contacts']['registrant']));
    $ms->fault=$fault; $parent=$submit($d,$driver,'contacts',['role'=>'tech','contact'=>$contact]); $management->run($parent->id,$driver);
    $step=Paymenter\Extensions\Servers\Domains\Models\Operation::where('operation_key',$parent->operation_key.':prerequisite')->sole();
    same(['queued','uncertain'],[$parent->fresh()->state,$step->state],'A lost reply leaves the contact unconfirmed and the change waiting');
    $ms->fault=''; $ms->route='apibatch'; Cache::flush(); $clock->instant=$clock->now()->modify('+10 minutes');
    return [$d,$driver,$parent,$step,['role'=>'tech','contact'=>$contact]];
};
$cases['lost-created']=static function()use($lost,$management,$ms,$writes):void {
    [$d,$driver,$parent,$step]=$lost();
    same('succeeded',$management->reconcile($step->id,$driver)->state,'The contact in the account list settles the lost reply');
    same('900001',$step->fresh()->managementAttempt()->ack['profile_id'],'The exact match is adopted, not the older contact');
    $ms->route='api'; Cache::flush();
    same('succeeded',$management->run($parent->id,$driver)->state,'The change goes on with the adopted contact');
    same([['contactAdd'],['contactDomainAssociate',['domain'=>$d->domain,'technical'=>'900001']]],[[$writes()[0][0]],$writes()[1]],'One contact was made and this domain got it');
};
$cases['lost-not-created']=static function()use($lost,$submit,$management,$ms,$writes):void {
    [$d,$driver,$parent,$step,$input]=$lost('contactAdd');
    $management->reconcile($step->id,$driver);
    same(array_fill(0,2,['rejected','management_provider_refused']),array_map(static fn($op)=>[$op->fresh()->state,$op->fresh()->safe_code],[$step,$parent]),'Nothing was made, so the step and its change end as failed');
    $ms->route='api'; Cache::flush(); $again=$submit($d,$driver,'contacts',$input);
    expect($again->id!==$parent->id,'The owner can save the same details again');
    $management->run($again->id,$driver); Cache::flush();
    same('succeeded',$management->run($again->id,$driver)->state,'The second save goes through');
    same(['contactAdd','contactAdd','contactDomainAssociate'],array_column($writes(),0),'Only the new save sends another contactAdd');
};
$cases['lost-unproven']=static function()use($lost,$management,$ms,$writes,$clock):void {
    [$d,$driver,$parent,$step]=$lost('contactAdd');
    foreach ([['','1 to 1 of 2 contacts'],['contactList',null]] as [$fault,$note]) {
        $ms->fault=$fault; $ms->note=$note;
        same('uncertain',$management->reconcile($step->id,$driver)->state,'An incomplete or failed list proves nothing');
        same('queued',$parent->fresh()->state,'The change keeps waiting'); Cache::flush(); $clock->instant=$clock->now()->modify('+10 minutes');
    }
    same(['contactAdd'],array_column($writes(),0),'No second contact is made');
};
$cases['lost-other-owner']=static function()use($lost,$holding,$management,&$binding):void {
    [$theirs,,$order]=$holding('other-owner'); // Another customer's domain already holds the matching contact.
    [$d,$driver,$parent,$step]=$lost();
    $stranger=App\Models\User::create(['first_name'=>'Synthetic','last_name'=>'Stranger','email'=>'stranger@example.test','password'=>'synthetic-password']);
    Illuminate\Support\Facades\DB::table('domains_domains')->where('id',$theirs->id)->update(['user_id'=>$stranger->id]);
    Illuminate\Support\Facades\DB::table('domains_operations')->where('id',$order->id)->update(['profile_fingerprint'=>Paymenter\Extensions\Servers\Domains\Registration\Execution\ProfileContactOperations::fingerprint($binding,'900001')]);
    same('rejected',$management->reconcile($step->id,$driver)->state,"Another owner's contact is never adopted");
    same(null,$step->fresh()->profile_fingerprint,'It stays theirs');
};
// A suspended domain still takes the contact correction that lifts the suspension, and no other write.
$cases['suspended']=static function()use($prepared,$submit,$management,$ms,$writes):void {
    [$d,$driver,$original]=[$prepared[0]->fresh(),$prepared[1],$prepared[2]->fresh()];
    $ms->info=['status'=>'Suspended (default contact values)'];
    $projection=$d->observation;
    $projection['facts']['verification']=['required'=>true,'email'=>'old@example.com','suspension'=>'contacts'];
    $d->update(['observation'=>$projection]);
    $op=$submit($d,$driver,'contacts',['role'=>'all','contact'=>$original->payload['contacts']['registrant']]);
    same('queued',$management->run($op->id,$driver)->state,'A suspension still permits contact creation');
    Cache::flush();
    same('succeeded',$management->run($op->id,$driver)->state,'Suspended owner can replace the contact');
    $saved=$d->fresh()->observation['facts']['verification'];
    $shown=\Paymenter\Extensions\Servers\Domains\Holding\Observation\ContactCheck::visible($saved);
    same([null,null,'contacts'],[$shown['checked_at'],$shown['email'],$shown['suspension']],'The old address expires before the suspension');
    Cache::flush();
    $lock=$submit($d,$driver,'lock',['locked'=>false]);$management->run($lock->id,$driver);
    same(['contactAdd','contactDomainAssociate'],array_column($writes(),0),'No unrelated write is admitted while suspended');
};
nativeFixtureCases($cases,compact('clock','ms','observe','state','rdap','management','user','engine','claims'));
$nativeSuccessful=true; echo "NameSilo management baseline passed\n";
