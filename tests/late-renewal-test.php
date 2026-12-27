<?php
// Native late-renewal admission and collection; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/late-renewal.php';
require __DIR__.'/Support/registration-refusal-reply.php';
require_once __DIR__.'/Support/attempt-phase.php';
use Illuminate\Support\Facades\Cache;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Environment};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\{EnomLateRenewal,EnomTestRegistration};
[$d,$b]=$holder('quote');
expect(!EnomLateRenewal::accepted($b),'Late renewal starts Off');$coldAcceptance=EnomTestRegistration::renewalAcceptance($b);$state->calls=[];
commerceReject(fn()=>$lateBilling->invoice($d->id,$user,1));same([],$state->calls,'Off refuses before provider reads');
$lateAction=siteAction('late_renewal_switch');
$page=\Livewire\Livewire::actingAs($actor)->test(\Paymenter\Extensions\Servers\Domains\Admin\Pages\DomainSettings::class)->mountAction($lateAction)->assertActionMounted($lateAction);
$page->callMountedAction()->assertHasNoActionErrors();expect(EnomLateRenewal::accepted($b),'The site switch enables TEST late renewal');
// Retain the same admission object across the switch, as a queue worker's factory does.
$coldAdmission=new \Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAdmission($authority,$renewBindings,$coldAcceptance,$clock);
$lateRequest=new \Paymenter\Extensions\Servers\Domains\Renewal\RenewalRequest($d->id,$d->authority_generation,$d->confirmed_revision,$d->provider_expires_at->format('Y-m-d'),$d->provider_domain_id,manual:true);
Cache::flush();expect($coldAdmission->check($lateRequest)->allowed(),'Retained worker observes late renewal switched On');
$toggle(false);Cache::flush();expect(!$coldAdmission->check($lateRequest)->allowed(),'setting.late-renewal: Retained worker observes late renewal switched Off');$toggle(true);
same([],$cycles->complimentaryOptions($d->id,staffUser(['admin.domains.manage','admin.domains.fund']))['terms'],'Late renewals need a quote on an invoice, so staff get no free one after the last day');
$live=new AccountBinding($b->registrarKey,$b->serverId,Environment::Live,$b->fingerprint);expect(!EnomLateRenewal::available($live),'Missing Live evidence refuses even with TEST switch on');
$state->price='12.00';
foreach([['deleteDay',''],['reactivate','False'],['lateTld','net'],['expiredDay','10/19/2027'],['expired','RGP']] as [$key,$bad]){
    $saved=$state->$key??null;$state->$key=$bad;Cache::flush();commerceReject(fn()=>$lateBilling->invoice($d->id,$user,1));
    if($saved===null){unset($state->$key);}else{$state->$key=$saved;}
    same(1,Operation::where('domain_id',$d->id)->where('action','renew')->count(),'Missing or conflicting fresh lifecycle creates no invoice');
}
$state->graceDays='1'; // Cancellation/refund grace must not set a post-expiry renewal deadline.
Cache::flush();$i=$lateBilling->invoice($d->id,$user,1);$op=Operation::where('invoice_id',$i->id)->sole();
same(120000,PricingRule::units($op->policy['renewal']['cost_cap']['amount']),'Fresh total provider cost becomes immutable ceiling');
same(['expiry'=>'2027-10-18T12:00:00+00:00','deadline'=>'2027-11-12T12:00:00+00:00'],$op->policy['renewal']['late'],'Precise authenticated expiry and fresh deletion bound are frozen');
$regular=$d->operations()->where('action','renew')->whereKeyNot($op->id)->firstOrFail();
// $10.40 over $8.00 keeps $1.7984 after the default 2.9% + $0.30 card fee; the $12.00 late cost keeps it at $14.52.
same(['10.40','14.52'],[$regular->policy['price']['annual_net'],$op->policy['price']['annual_net']],'Invoice keeps the regular dollar profit after the card fee over current registrar cost');
commerceReject(fn()=>$i->items()->firstOrFail()->update(['price'=>'1.00']));commerceReject(fn()=>operationWrite($op->fresh(),['policy'=>[]]));
$cycles->expireUnpaid($d->id);same('pending',$i->fresh()->status,'Late invoice stays open before its own deadline');
$state->price='99.00';$state->calls=[];same($i->id,$lateBilling->invoice($d->id,$user,1)->id,'Repeated request returns frozen debt');same([],$state->calls,'Frozen invoice is not requoted');
\App\Helpers\ExtensionHelper::addPayment($i,null,$op->amount);Cache::flush();[$engine,$writer]=$compose($b);$before=$state->writes;
$state->fail=\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ReadCommand::Info;$engine->run($op->id,$writer);$state->fail=null;Cache::flush();
same(['queued','renewal_reads_unavailable'],[$op->fresh()->state,$op->fresh()->safe_code],'An unread late renewal keeps trying until its own deadline');
same('held',$engine->run($op->id,$writer)->state,'Cost over ceiling holds paid renewal');same('renewal_cost_overrun',$op->fresh()->safe_code,'Cost hold explains why');same($before,$state->writes,'Cost increase sends nothing');
// One lost grace write stays uncertain and never replays.
[$lost,$lb]=$holder('lost');$state->price='12.00';Cache::flush();$li=$lateBilling->invoice($lost->id,$user,1);$lo=Operation::where('invoice_id',$li->id)->sole();
\App\Helpers\ExtensionHelper::addPayment($li,null,$lo->amount);$state->lost=true;Cache::flush();[$le,$lw]=$compose($lb);$before=$state->writes;
same('uncertain',$le->run($lo->id,$lw)->state,'Lost grace response retains uncertainty');same('UpdateExpiredDomains',$state->lastWrite[0],'Existing grace writer used');$le->run($lo->id,$lw);same($before+1,$state->writes,'Uncertain overdue renewal is sent once');
// Enom's sign-in refusal beside its own renewal answer proves nothing, so the renewal waits for confirmation and is not sent again.
[$mixed,$mb]=$holder('mixed');Cache::flush();$mi=$lateBilling->invoice($mixed->id,$user,1);$mo=Operation::where('invoice_id',$mi->id)->sole();
\App\Helpers\ExtensionHelper::addPayment($mi,null,$mo->amount);Cache::flush();[$me,$mw]=$compose($mb);$before=$state->writes;
$state->writeReply=str_replace('<Done>','<ReactivateDomainName><Status>true</Status></ReactivateDomainName><Done>',$accountRefusal('UpdateExpiredDomains'));
$me->run($mo->id,$mw);$me->run($mo->id,$mw);same(['uncertain','renewal_confirmation_required',1],[$mo->fresh()->state,$mo->fresh()->safe_code,$state->writes-$before],'A refusal beside an accepted renewal stays unconfirmed');
$state->writeReply=null;
// A same-day timestamp change cannot reuse the invoice's precise expiry.
[$drift,$db]=$holder('expiry');Cache::flush();$di=$lateBilling->invoice($drift->id,$user,1);$do=Operation::where('invoice_id',$di->id)->sole();
\App\Helpers\ExtensionHelper::addPayment($di,null,$do->amount);$state->expiry='10/18/2027 6:00:00 AM';Cache::flush();[$de,$dw]=$compose($db);$before=$state->writes;same('held',$de->run($do->id,$dw)->state,'Precise expiry drift holds the paid invoice');same($before,$state->writes,'Same calendar day does not authorize a changed expiry');
// A paid late renewal that never reached Enom is sent by the worker's own retry until its frozen cutoff.
$state->price='12.00';$state->expiry='10/18/2027 5:00:00 AM';
$deliver=static fn(Operation $op)=>(new \Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeDispatch($clock))->route($op->fresh(),true);
$orders=static fn(bool $on)=>\Illuminate\Support\Facades\DB::table('domains_accounts')->where('server_id',$server->id)->update(['processing_enabled'=>$on]);
foreach(['connection','orders'] as $cause){
    [$ud,$ub]=$holder('unsent-'.$cause);Cache::flush();
    $ui=$lateBilling->invoice($ud->id,$user,1);$uo=Operation::where('invoice_id',$ui->id)->sole();\App\Helpers\ExtensionHelper::addPayment($ui,null,$uo->amount);[$ue,$uw]=$compose($ub);
    $sent=$state->writes;$stop=null;Cache::flush();
    // The exchange fails before it hands the request over, or staff switch Orders off once the renewal is sealed.
    if($cause==='connection'){$state->afterWrite=static function()use($state):void{$state->writes--;throw new RuntimeException('Synthetic connection failure');};}
    else{$stop=AttemptPhase::arm((int)$uo->id,\Paymenter\Extensions\Servers\Domains\Operations\Authority\StepKey::renew(),'seal',static fn()=>$orders(false));}
    $ue->run($uo->id,$uw);same(['held','renewal_definitely_unsent',0],[$uo->fresh()->state,$uo->fresh()->safe_code,$state->writes-$sent],'Stopped before it was sent: '.$cause);$stop?->fired('Orders go off after the seal');
    $state->afterWrite=$stop=null;$stoppedAt=$clock->instant;$clock->instant=$stoppedAt->modify('+16 minutes');
    if($cause==='orders'){same([null,'held'],[$deliver($uo),$uo->fresh()->state],'Nothing is retried while Orders are off');$orders(true);}
    $clock->instant=new DateTimeImmutable($uo->policy['renewal']['late']['deadline']);$deliver($uo);
    same(['held','renewal_definitely_unsent'],[$uo->fresh()->state,$uo->fresh()->safe_code],'No retry from the cutoff on: '.$cause);
    $clock->instant=$stoppedAt->modify('+16 minutes');Cache::flush();
    $deliver($uo);$ue->run($uo->id,$uw);$ue->run($uo->id,$uw);same(['pending',1],[$uo->fresh()->state,$state->writes-$sent],'domain.late-renewal: The worker sends it once by itself: '.$cause);
}
echo "Late renewal admission and frozen quote passed\n";$nativeSuccessful=true;
