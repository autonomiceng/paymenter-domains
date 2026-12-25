<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Native owner renewal preference scenarios.
declare(strict_types=1);
require __DIR__.'/Support/owner-auto-renew.php';
use App\Helpers\ExtensionHelper;
use App\Models\{Invoice,ServiceCancellation};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth,Cache,DB};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Http\Controllers\{OwnedDomainController,OwnerAutoRenewController};
use Paymenter\Extensions\Servers\Domains\Http\FormKeys;
use Paymenter\Extensions\Servers\Domains\Models\{Operation};
use Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainSummaries;
use Paymenter\Extensions\Servers\Domains\Operations\Work\{RuntimeIneligible, RuntimeReason};
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\{OwnerAutoRenew, RenewalStop};
// Hard stops retain their current authority and hide the switch, including when owner Off is also set.
foreach(['staff','cancellation'] as $stop){
    [$held]=$holder(placeholderComFixtureName('owner-hard-'.$stop.'-placeholder.com'));$policy=$held->renewal_policy;
    $held->update(['renewal_policy'=>[...$policy,'owner_auto_renew'=>false,...($stop==='staff'?['renewals_stopped'=>true]:[])]]);
    $cancel=$stop==='cancellation'?ServiceCancellation::create(['service_id'=>$held->service_id,'type'=>'end_of_period','reason'=>'Synthetic']):null;
    $held=$held->fresh();$l=RenewalStop::read($held);
    expect(RenewalStop::blocked($l),'Hard stop blocks manual authority: '.$stop);
    same($stop,RenewalStop::offReason($l),'Hard stop takes precedence over owner: '.$stop);
    $dto=$owners->present($held);same([$stop,[],[]],[$dto->renewalOff,$dto->autoRenew,$dto->renewNow],'Hard stop hides switch and manual form: '.$stop);
    commerceReject(fn()=>$preference->set($user,$held->id,true));
    commerceReject(fn()=>$billing->invoice($held->id,$user));
    $session->forget('errors');$controller->save($req($held,['enabled'=>'1']),$held->id);
    expect($session->get('errors')?->has('auto-renew')===true,'Hard stop returns safe HTTP error');
    same(false,$held->fresh()->renewal_policy['owner_auto_renew'],'Refused HTTP toggle changes nothing');
    $html=$page($held);expect(!str_contains($html,'form-auto-renew')&&!str_contains($html,'Turn off auto-renew'),'Hard stop hides switch HTML: '.$stop);
    expect(!str_contains($html,'form="form-auto-renew"'),'Hard stop offers no customer renewal toggle: '.$stop);
    same($cancel?route('domains.domains.keep',$held->id):null,$dto->actions['keep']??null,'Only a cancellation at term end can be withdrawn: '.$stop);
    if($cancel){DB::table('domains_domains')->where('id',$held->id)->update(['provenance'=>'adopted']);expect(!isset($owners->present($held->fresh())->actions['keep']),'A stop kept from the import offers no way back');
        DB::table('domains_domains')->where('id',$held->id)->update(['provenance'=>$held->provenance]);$cancel->update(['type'=>'immediate']);expect(!isset($owners->present($held->fresh())->actions['keep']),'An immediate cancellation offers no way back');}
    $cancel?->delete();
}
// A scheduled cancellation masks, but never overwrites, the customer's prior choice.
$today=$clock->instant;
foreach([false,true] as $on){
    [$ending]=$holder($on?'last-day-keep-placeholder.com':'early-keep-placeholder.com');
    if(!$on){$preference->set($user,$ending->id,false);}
    $cancel=ServiceCancellation::create(['service_id'=>$ending->service_id,'type'=>'end_of_period','reason'=>'Synthetic']);
    if($on){
        $stale=$req($ending,[],intent:'keep');
        foreach(['2027-10-11','2027-10-18'] as $day){
            $clock->instant=new DateTimeImmutable($day.'T00:00:00Z');
            $past=domainPage($page($ending));
            same(['ending',false,null,[],[\Paymenter\Extensions\Servers\Domains\Presentation\Missing::supportUrl()]],[$past['status']['state'],isset($past['renew_by']),$past['auto_renew']['opens'],$past['auto_renew']['links'],$past['keep_support']['links']],'After the billing window only support can help');
        }
        $clock->instant=new DateTimeImmutable('2027-10-11T00:00:00Z');
        $controller->keep($stale,$ending->id);
        expect($session->get('errors')?->has('keep')&&$cancel->fresh()!==null,'A stale form cannot withdraw the stop on the due date');
        $clock->instant=new DateTimeImmutable('2027-10-10T23:59:00Z');
    }
    $before=domainPage($page($ending));
    same(['ending','off','keep'],[$before['status']['state'],$before['auto_renew']['state'],$before['auto_renew']['opens']],'The end-of-period stop is reversible while billing can still issue');
    commerceReject(fn()=>$preference->keep($other,$ending->id));
    expect($cancel->fresh()!==null,'A different owner cannot withdraw the stop');
    $post=$req($ending,[],intent:'keep');$session->forget('errors');
    $controller->keep($post,$ending->id);
    same([null,null,$on],[$session->get('errors'),$cancel->fresh(),$owners->present($ending->fresh())->autoRenew['enabled']??null],'domain.keep: Keeping restores the previous choice');
    try{$controller->keep($post,$ending->id);expect(false,'Duplicate keep submission must be consumed');}catch(Symfony\Component\HttpKernel\Exception\HttpException $e){same(419,$e->getStatusCode(),'Keep key is single use');}
    if($on){same('pending',$billing->invoice($ending->id)?->status,'The next scheduled run issues the kept renewal before the cutoff');}
    $clock->instant=$today;
}
// All switch lifecycle refusals are checked at the write, independently of presentation.
[$held]=$holder('owner-lifecycle-placeholder.com');$policy=$held->renewal_policy;
foreach(['status','service','expiry','managed','pending'] as $case){
    DB::table('domains_domains')->where('id',$held->id)->update(['provenance'=>$case==='pending'?'adoption_pending':'purchased','status'=>$case==='status'?'redemption':'active','provider_expires_at'=>$case==='expiry'?null:'2027-10-18','billing_managed'=>$case!=='managed']);
    $held->service->update(['status'=>$case==='service'?'cancelled':'active']);
    expect(!OwnerAutoRenew::available(RenewalStop::read($held->fresh())),'Unavailable switch: '.$case);
    commerceReject(fn()=>$preference->set($user,$held->id,false));
}
DB::table('domains_domains')->where('id',$held->id)->update(['provenance'=>'purchased','billing_managed'=>true,'provider_expires_at'=>'2027-10-18']);$held->service->update(['status'=>'active']);
[$second]=$holder('owner-other-key-placeholder.com');
// Staff can add a hard stop while the owner's reversible switch is Off.
$staffActor=staffUser([Staff::VIEW,'admin.domains.manage','admin.domains.holdings.stop','admin.domains.holdings.resume']);Auth::login($staffActor);
$preference->set($user,$second->id,false);
$actions=\Paymenter\Extensions\Servers\Domains\Admin\Actions\HoldingActions::make($second->fresh());
$byName=[];foreach($actions as $action){$byName[$action->getName()]=$action;}
expect($byName['stop']->isVisible()&&!$byName['resume']->isVisible(),'Staff can hard-stop an owner-Off holding');
$l=DB::transaction(fn()=>\Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks::take($second));
$ticket=\Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffHoldingReview::ticket($staffActor->id,$second->id,'stop',\Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffHoldingReview::stamp($l),$clock);
(new \Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffHoldingReview($clock))->run($staffActor,$second->id,'stop',$ticket,'Stop renewal after ownership review');
same('staff',$owners->present($second->fresh())->renewalOff,'Staff stop overrides owner Off');
commerceReject(fn()=>$preference->set($user,$second->id,true));commerceReject(fn()=>$billing->invoice($second->id,$user));
$l=DB::transaction(fn()=>\Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks::take($second));
$ticket=\Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffHoldingReview::ticket($staffActor->id,$second->id,'resume',\Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffHoldingReview::stamp($l),$clock);
(new \Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffHoldingReview($clock))->run($staffActor,$second->id,'resume',$ticket,'Resume after ownership review');
same('owner',$owners->present($second->fresh())->renewalOff,'Staff resume retains owner Off');
// A rejected domain save never creates a false audit entry.
[$saveDomain]=$holder('owner-save-failure-placeholder.com');$saveVeto=true;
\Paymenter\Extensions\Servers\Domains\Models\Domain::updating(static function($row)use(&$saveVeto,$saveDomain){if($row->id===$saveDomain->id&&$saveVeto){return false;}});
$beforeAudit=DB::table('domains_events')->where('kind','owner_auto_renew')->count();
commerceReject(fn()=>$preference->set($user,$saveDomain->id,false));
same(null,$saveDomain->fresh()->renewal_policy['owner_auto_renew']??null,'Domain veto leaves preference unchanged');
same($beforeAudit,DB::table('domains_events')->where('kind','owner_auto_renew')->count(),'Rejected save creates no audit');$saveVeto=false;
$preference->set($user,$saveDomain->id,false);
// Audit failure rolls back the preference. Repeated attempts need no permanent marker.
[$auditDomain]=$holder('owner-audit-failure-placeholder.com');$auditThrows=true;
DB::listen(static function($query)use(&$auditThrows){if($auditThrows&&str_starts_with($query->sql,'insert into')&&str_contains($query->sql,'domains_events')){throw new DomainException('Synthetic audit storage unavailable');}});
commerceReject(fn()=>$preference->set($user,$auditDomain->id,false));
same(null,$auditDomain->fresh()->renewal_policy['owner_auto_renew']??null,'Audit refusal rolls back preference');
$auditThrows=true;$session->forget('errors');$controller->save($req($auditDomain,['enabled'=>'0','confirmed'=>'1']),$auditDomain->id);
expect($session->get('errors')?->has('auto-renew')===true,'Audit exception returns safe HTTP error');
same(null,$auditDomain->fresh()->renewal_policy['owner_auto_renew']??null,'Audit exception rolls back preference');$auditThrows=false;
$preference->set($user,$auditDomain->id,false);same(false,$auditDomain->fresh()->renewal_policy['owner_auto_renew'],'Retry succeeds after audit storage recovers');
$raw=DB::table('domains_events')->where('kind','owner_auto_renew')->first()->details;expect(!str_contains($raw,'enabled'),'Audit details encrypted');
echo "Owner renewal hard stops and save rollback passed.\n";$nativeSuccessful=true;
