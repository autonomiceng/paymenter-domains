<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
$useFundedRegistration = true;
ini_set('memory_limit','256M');
require_once __DIR__.'/Support/reserved-fixtures.php';
$reuseRenewalHolding = true;
require __DIR__.'/Support/renewal-execution.php';
require __DIR__.'/Support/staff-panel.php';
require_once __DIR__.'/Support/money-receipt.php';
use App\Models\ServiceCancellation;
use Illuminate\Support\Facades\{Auth,DB,View};
use Paymenter\Extensions\Servers\Domains\Admin\Actions\HoldingActions;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\{HoldingLocks, NativeCancellation, NativeIntentSchema};
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffHoldingReview;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeIdentity;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;
app()->instance(\Paymenter\Extensions\Servers\Domains\Registration\Checkout\InvoiceBinding::class,$invoiceBinding);
NativeIntentSchema::install();NativeIdentity::boot();NativeCancellation::boot();
View::addNamespace('domains',dirname(__DIR__).'/Domains/resources/views');
app()->instance(Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard::class,$guard);
app()->instance(Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,$clock);
$review=new StaffHoldingReview($clock);app()->instance(StaffHoldingReview::class,$review);
$permissions=['admin.domains.view','admin.domains.manage','admin.domains.fund',...array_map(StaffHoldingReview::permission(...),array_keys(StaffHoldingReview::ACTIONS))];
$staff=staffUser($permissions);Auth::login($staff);
$ticket=static fn($d,$action,$actor=null)=>StaffHoldingReview::ticket((int)($actor??$staff)->id,(int)$d->id,$action,StaffHoldingReview::stamp(HoldingLocks::take($d->fresh(),advisory:true)),$clock);
[$original]=$prepare(fundedRegistrationFixtureName());same('succeeded',$reconcile->run($original->id)->state,'Holding has original proof');$d=$original->domain->fresh();$s=$d->service;
DB::table('services')->where('id',$s->id)->update(['price'=>'9.00']);$money=$nativeMoney();
commerceReject(fn()=>DB::transaction(fn()=>$s->fresh()->update(['price'=>'1.23'])));
// Stale modal, wrong action/actor, expired key and revoked role all fail before writes.
$key=$ticket($d,'stop');$s->fresh()->forceFill(['label'=>'Concurrent native label'])->save();
commerceReject(fn()=>$review->run($staff,$d->id,'stop',$key,'Stale review refused'));
$key=$ticket($d,'stop');commerceReject(fn()=>$review->run($staff,$d->id,'resume',$key,'Wrong action refused'));
$other=staffUser($permissions);commerceReject(fn()=>$review->run($other,$d->id,'stop',$key,'Wrong actor refused'));
$clock->instant=$clock->now()->modify('+901 seconds');commerceReject(fn()=>$review->run($staff,$d->id,'stop',$key,'Expired review refused'));
$key=$ticket($d,'stop');$staff->role->update(['permissions'=>['admin.domains.view']]);commerceReject(fn()=>$review->run($staff,$d->id,'stop',$key,'Revoked role refused'));
$staff->role->update(['permissions'=>$permissions]);
$key=$ticket($d,'stop');commerceReject(fn()=>$review->run($staff,$d->id,'stop',$key,"Bad\nreason"));
foreach([str_repeat('é',4),str_repeat('é',501),"valid\xff"] as $bad){commerceReject(fn()=>$review->run($staff,$d->id,'stop',$ticket($d,'stop'),$bad));}
$key=$ticket($d,'stop');$review->run($staff,$d->id,'stop',$key,str_repeat('🦦',500));$a=$d->fresh()->renewal_policy['staff_holdings'][0];same(str_repeat('🦦',500),$a['reason'],'Multibyte reason uses characters consistently');
same([$staff->id,'9.00','9.00'],[$a['actor_id'],$a['before']['annual_gross'],$a['after']['annual_gross']],'Audit keeps the actor and leaves the price alone');commerceReject(fn()=>$review->run($staff,$d->id,'stop',$key,'Replay old review key'));
// The page skips a free change that ended, so the save has to skip it too.
$ended=[...$original->fresh()->getRawOriginal(),'operation_key'=>hash('sha256','ended-free-change'),'action'=>'lock','funding_basis'=>'non_billable_management','state'=>'rejected','invoice_id'=>null,'invoice_item_id'=>null];unset($ended['id']);
DB::table('domains_operations')->insert($ended);
$review->run($staff,$d->id,'stop',$ticket($d,'stop'),'Customer stops future invoices');same(true,$d->fresh()->renewal_policy['renewals_stopped'],'Stop records future billing policy');
same(null,$billing->invoice($d->id),'Scheduled stop skips quietly');commerceReject(fn()=>$billing->invoice($d->id,$user));
commerceReject(fn()=>$cycles->complimentary($d->id,$staff,1,new Paymenter\Extensions\Servers\Domains\Data\Money('8.95','USD'),'stopped_cycle'));
same($money,$nativeMoney(),'Stop creates no invoice or financial mutation');
$review->run($staff,$d->id,'resume',$ticket($d,'resume'),'Customer resumes future invoices');same(false,$d->fresh()->renewal_policy['renewals_stopped'],'Resume records future billing policy');same('active',$s->fresh()->status,'Stop/resume never cancel registrar or native holding');
$cancel=ServiceCancellation::create(['service_id'=>$s->id,'type'=>'end_of_period','reason'=>'Native future cancellation']);
$review->run($staff,$d->id,'resume',$ticket($d,'resume'),'Resume native end-period cancellation');expect(!$cancel->fresh(),'Owned resume clears only reviewed end-period row');
// A changed cancellation after review invalidates the resume snapshot.
$key=$ticket($d,'resume');$cancel=ServiceCancellation::create(['service_id'=>$s->id,'type'=>'end_of_period','reason'=>'Concurrent stop']);
commerceReject(fn()=>$review->run($staff,$d->id,'resume',$key,'Stale cancellation snapshot'));expect($cancel->fresh()!==null,'Stale review retains cancellation');
$review->run($staff,$d->id,'resume',$ticket($d,'resume'),'Resume reviewed native cancellation');
// A retained initial intent cannot be acknowledged away, even when no native row exists.
$pending=$new(placeholderComFixtureName('holding-intent-placeholder.com'),paid:false);ServiceCancellation::create(['service_id'=>$pending->service_id,'type'=>'end_of_period','reason'=>'Unpaid native cancellation']);
commerceReject(fn()=>$review->run($staff,$pending->domain_id,'resume',$ticket($pending->domain,'resume'),'Cannot erase retained intent'));
same(1,DB::table('domains_native_intents')->where('service_id',$pending->service_id)->count(),'Initial intent remains retained');
// Converter-sealed current anchors support both directions.
// Stop preserves already issued complimentary spend authority, as the modal states explicitly.
[$unpaidComp,$compDomain,$compBinding]=$makeRenewal(placeholderComFixtureName('holding-issued-complimentary-placeholder.com'),paid:false);$cycles->retireUnpaid($unpaidComp->id);
$send=$clock->instant;$clock->instant=$send->modify('-1 day'); // The last day staff can give one.
$comp=$cycles->complimentary($compDomain->id,$staff,1,new Paymenter\Extensions\Servers\Domains\Data\Money('8.95','USD'),'reviewed_gift');$clock->instant=$send;
$review->run($staff,$compDomain->id,'stop',$ticket($compDomain,'stop'),'Stop future cycles after issued gift');
[$compEngine,$compWriter,$compCompletion]=$compose($compBinding);$compWrites=$state->writes;
same('pending',$compEngine->run($comp->id,$compWriter)->state,'Previously issued complimentary renewal still spends under stop');same($compWrites+1,$state->writes,'Exactly one synthetic complimentary write');
$state->expiry='2028-10-18';same('succeeded',$compCompletion->run($comp->id)->state,'Issued complimentary outcome completes under stop');
// Issued unpaid debt and later paid execution survive owned stop and native end-period cancellation.
[$renew,$debtDomain,$binding,$invoice]=$makeRenewal(placeholderComFixtureName('holding-existing-debt-placeholder.com'),paid:false);
$issued=$nativeMoney();$review->run($staff,$debtDomain->id,'stop',$ticket($debtDomain,'stop'),'Stop only future obligations');
ServiceCancellation::create(['service_id'=>$debtDomain->service_id,'type'=>'end_of_period','reason'=>'Native end-period stop']);
// Owner requests end at the confirmed expiry, so make the manual request inside the request window.
$atExpiry=$clock->instant;$clock->instant=new DateTimeImmutable('2027-09-27T12:00:00Z');same($invoice->id,$billing->invoice($debtDomain->id,$user)->id,'Manual request returns existing debt while stopped');$clock->instant=$atExpiry;same($issued,$nativeMoney(),'Stop leaves issued debt byte-identical');
App\Helpers\ExtensionHelper::addPayment($invoice,null,$renew->amount);[$renewEngine,$renewWriter,$completion]=$compose($binding);
$debtWrites=$state->writes;same('pending',$renewEngine->run($renew->id,$renewWriter)->state,'Paid issued obligation still executes while future renewals stopped');same($debtWrites+1,$state->writes,'Exactly one fake renewal write');
$state->expiry='2028-10-18';same('succeeded',$completion->run($renew->id)->state,'Paid renewal completes while stopped');same(true,$debtDomain->fresh()->renewal_policy['renewals_stopped'],'Completion preserves stop flag');
$review->run($staff,$debtDomain->id,'resume',$ticket($debtDomain,'resume'),'Resume after completed renewal');same(false,$debtDomain->fresh()->renewal_policy['renewals_stopped'],'Historical acquisition proof remains usable after anchor advances');
// Original sent renewal reconciliation survives native immediate cancellation and suspension.
foreach(['immediate','suspended']as$mutation){
    [$sent,$sentDomain,$sentBinding]=$makeRenewal(placeholderComFixtureName('holding-sent-'.$mutation.'-placeholder.com'));[$sentEngine,$sentWriter,$sentCompletion]=$compose($sentBinding);
    same('pending',$sentEngine->run($sent->id,$sentWriter)->state,'Original renewal sent once before native lifecycle change');$sentWrites=$state->writes;$state->expiry='2028-10-18';
    if($mutation==='immediate'){$row=ServiceCancellation::create(['service_id'=>$sentDomain->service_id,'type'=>'immediate','reason'=>'Native cancellation after send']);(new App\Listeners\CancellationCreatedListener)->handle(new App\Events\ServiceCancellation\Created($row));}
    else{$sentDomain->service->update(['status'=>'suspended']);}
    if($mutation==='immediate'){$tx=App\Models\InvoiceTransaction::where('invoice_id',$sent->invoice_id)->sole();MoneyReceiptGateway::observe(['invoice_id'=>$sent->invoice_id,'payment_intent_id'=>$tx->transaction_id,'allocation_key'=>'stripe:refund:synthetic','state'=>'refunded','amount_minor'=>\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::minor($tx->amount)]);}
    $sentDomain->fresh()->update(['status'=>'redemption']);same('pending',$sentCompletion->run($sent->id)->state,'Sent reconciliation retains registrar status eligibility');$sentDomain->fresh()->update(['status'=>'active']);
    $state->expiry='2028-10-18';same('succeeded',$sentCompletion->run($sent->id)->state,'Post-send original proof reconciles despite cancellation or suspension');
    if($mutation==='immediate'){same([$tx->amount,$tx->amount],[$tx->fresh()->amount,$tx->fresh()->refunded_amount],'Sent completion preserves original payment and subsequent refund');}
    same($sentWrites,$state->writes,'Reconciliation sends nothing');same($mutation==='immediate'?'cancelled':'suspended',$sentDomain->service->fresh()->status,'Registrar completion never rewrites native billing status');
}
// Customer renewal labels use the same stop policy, including native end-of-period rows.
require_once __DIR__.'/Support/storefront.php';require dirname(__DIR__).'/Domains/routes/owned.php';app('router')->getRoutes()->refreshNameLookups();
$ownerPresenter=new \Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains($clock,new \Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerPorts);
same('Off',$ownerPresenter->present($compDomain->fresh(),false)->renewal,'Owned stop is Off on customer page');
Auth::login($staff);\Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationSchema::install();$fact=fn(Paymenter\Extensions\Servers\Domains\Models\Domain $x,string $label)=>array_values(array_intersect_key(DomainDecisions::for($x->fresh())[$label],['value'=>1,'sub'=>1]));
[, $paymentDetails]=$fact($d,'Renewal');
ServiceCancellation::create(['service_id'=>$d->service_id,'type'=>'end_of_period','reason'=>'Customer renewal display control']);same('Off',$ownerPresenter->present($d->fresh(),false)->renewal,'Native future cancellation is Off on customer page');
same(['Off','Cancels at period end'],$fact($d,'Renewal'),'Staff facts reflect native customer stop');expect(!isset(DomainDecisions::for($d->fresh())['Next invoice']),'Period-end cancellation reads as one state');
$review->run($staff,$d->id,'resume',$ticket($d,'resume'),'Resume customer display control');same('On',$ownerPresenter->present($d->fresh(),false)->renewal,'Resume is On on customer page');
same(['On',$paymentDetails],$fact($d,'Renewal'),'Resume restores the payment details for staff');same(['Off','Service cancellation pending'],$fact($pending->domain,'Renewal'),'Staff facts retain intent review');
Illuminate\Support\Facades\DB::table('domains_domains')->where('id',$pending->domain_id)->update(['status'=>'cancelled']);expect(!isset(DomainDecisions::for($pending->domain->fresh())['Renewal']),'Auto-renew does not apply once the domain is cancelled');Illuminate\Support\Facades\DB::table('domains_domains')->where('id',$pending->domain_id)->update(['status'=>'registration_pending']);
// Real owned action modals and refusal/success copy, with no sensitive model form fill.
\Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationSchema::install();
staffPanel();Auth::login($staff);$pageClass=Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain::class;
$page=Livewire\Livewire::actingAs($staff)->test($pageClass,['record'=>$d->id])->assertSuccessful();
$page->assertActionDoesNotExist('reprice');$page->assertActionVisible('stop')->mountAction('stop')->assertActionMounted('stop');$page->unmountAction();
// Stop and Resume sit in the Renewal row itself.
$renewalButtons=static function(string $html):array{$doc=new DOMDocument();@$doc->loadHTML('<?xml encoding="UTF-8">'.$html);$x=new DOMXPath($doc);
    $rows=$x->query('//div[@data-domains-row][starts-with(normalize-space(div[contains(concat(" ",@class," ")," domains-panel-row-k ")]),"Auto-renew")]');
    $all=fn(?DOMNode $in)=>array_values(array_filter(array_map(fn($b)=>trim(preg_replace('/\s+/',' ',$b->textContent)),iterator_to_array($x->query($in?'.//button':'//button',$in))),fn(string $b)=>in_array($b,HoldingActions::LABELS,true)));
    return [$rows->length,$rows->length===1?$all($rows->item(0)):[],$all(null)];};
$stopRow=$renewalButtons($page->html());same([1,['Turn off'],['Turn off']],$stopRow,'Turn off shows once, in the Renewal row: '.json_encode($stopRow));
$onPolicy=$d->fresh()->renewal_policy;
$d->fresh()->update(['renewal_policy'=>[...$onPolicy,'owner_auto_renew'=>false]]);
$offPage=Livewire\Livewire::actingAs($staff)->test($pageClass,['record'=>$d->id])->assertActionVisible('stop');
$block=$offPage->instance()->getAction('stop')->getLabel();
expect($block!==$stopRow[1][0],'Blocking customer renewal is distinct from turning off an enabled setting');
$offPage->assertSee($block)->mountAction('stop')->assertActionMounted('stop');
same($block,$offPage->instance()->getMountedAction()->getModalSubmitActionLabel(),'The confirmation offers the same action');
$d->fresh()->update(['renewal_policy'=>$onPolicy]);
$afterRenewal=$clock->instant;$clock->instant=new DateTimeImmutable('2026-10-18T12:00:00Z');
activeCommerceFacts($clock->now(),$clock->now()->modify('+1 day'),$ports);
$unregistered=$new(placeholderComFixtureName('holding-unregistered-placeholder.com'),paid:false);$clock->instant=$afterRenewal;
// Rows that differ only in a decision input read the page's own holding actions instead of mounting the page again.
// Like a page test, the reader acts as staff: checkout fixtures sign the customer in.
$holdingShown=static function(int $id,string $name)use($staff):bool{Auth::setUser($staff);
    return (bool)collect(HoldingActions::make(Paymenter\Extensions\Servers\Domains\Models\Domain::findOrFail($id)))->first(fn($a)=>$a->getName()===$name)?->isVisible();};
same(false,$holdingShown($unregistered->domain_id,'stop'),'An unregistered domain offers no Turn off');
$beforeInvalidReason=$d->fresh()->getRawOriginal();
$page->callAction('stop',['reason'=>"Reviewed\u{2029}renewal"])->assertHasActionErrors(['reason'=>'regex']);
same($beforeInvalidReason,$d->fresh()->getRawOriginal(),'Renewal reason field error changes no holding');
$page->unmountAction();
$stopPage=Livewire\Livewire::actingAs($staff)->test($pageClass,['record'=>$d->id])->mountAction('stop');
same("Stops new renewal invoices. Invoices already sent stay payable, and renewal requests already created may still run.",$stopPage->instance()->getMountedAction()->getModalDescription(),'Actual stop dialog explains retained debt and issued requests');
$stopPage->setActionData(['reason'=>'Stop through owned staff modal'])->callMountedAction()->assertNotified('Auto-renew turned off')->assertRedirect(Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource::getUrl('view',['record'=>$d->id]));same(true,$d->fresh()->renewal_policy['renewals_stopped'],'Actual modal invokes owned action');
same([1,['Turn on'],['Turn on']],$renewalButtons(Livewire\Livewire::actingAs($staff)->test($pageClass,['record'=>$d->id])->html()),'After a stop, Turn on shows once, in the Renewal row');
$stalePage=Livewire\Livewire::actingAs($staff)->test($pageClass,['record'=>$d->id])->mountAction('resume');
$s->fresh()->forceFill(['label'=>'Changed after modal opened'])->save();$stalePage->setActionData(['reason'=>'Stale modal refusal control'])->callMountedAction()->assertNotified(Filament\Notifications\Notification::make()->danger()->title("Couldn't update renewal")->body('This domain changed. Reload the page and try again.'))->assertSet('mountedActions',[]);
$permissionPage=Livewire\Livewire::actingAs($staff)->test($pageClass,['record'=>$d->id])->mountAction('resume')->setActionData(['reason'=>'Permission changed after review']);$beforeRevocation=$d->fresh()->getRawOriginal('renewal_policy');$staff->role->update(['permissions'=>['admin.domains.view']]);
$permissionPage->call('callMountedAction')->assertActionDoesNotExist('resume');same($beforeRevocation,$d->fresh()->getRawOriginal('renewal_policy'),'Revoked role cannot execute mounted action');$staff->role->update(['permissions'=>$permissions]);
$policy=$d->fresh()->renewal_policy;$d->fresh()->update(['renewal_policy'=>[...$policy,'staff_holdings'=>array_fill(0,100,$a)]]);
// A full history renders 100 audit rows per page view; the writer refusal is the effect, so it is read there.
$refusal=null;try{$review->run($staff,$d->id,'resume',$ticket($d,'resume'),'Audit retention limit control');}catch(DomainException $error){$refusal=$error->getMessage();}
same('Holding audit full or unavailable.',$refusal,'A full history refuses the change');
$d->fresh()->update(['renewal_policy'=>$policy]);same(true,$d->fresh()->renewal_policy['renewals_stopped'],'Full history refusal changes no holding policy');
Auth::login($staff);
// Fresh dialogs reach the shared ownership refusal for resume.
foreach(['missing-anchor','unconfirmed-anchor','immediate-cancellation'] as $fault){
    $savedPolicy=$d->fresh()->renewal_policy;$savedOp=$original->fresh()->getRawOriginal();
    if($fault==='missing-anchor'){$changed=$savedPolicy;unset($changed['billing_anchor']);$d->fresh()->update(['renewal_policy'=>$changed]);}
    elseif($fault==='unconfirmed-anchor'){DB::table('domains_operations')->where('id',$original->id)->update(['state'=>'pending']);}
    else{DB::table('service_cancellations')->insert(['service_id'=>$d->service_id,'type'=>'immediate','reason'=>'Retained cancellation requires review','created_at'=>now(),'updated_at'=>now()]);}
    $policyBefore=$d->fresh()->getRawOriginal('renewal_policy');
    // One dialog shows the shared refusal; the other faults reach the same reviewed writer refusal directly.
    if($fault==='missing-anchor'){Livewire\Livewire::actingAs($staff)->test($pageClass,['record'=>$d->id])->mountAction('resume')->assertActionMounted('resume')
        ->setActionData(['reason'=>'Review confirmed ownership before renewal changes'])->callMountedAction()
        ->assertNotified(Filament\Notifications\Notification::make()->danger()->title("Couldn't update renewal")->body("The service isn't active, the registration isn't confirmed yet, or the service has an immediate cancellation. Check the service, then try again."));}
    else{same(true,$holdingShown($d->id,'resume'),$fault.' still offers Turn on');$refusal=null;
        try{$review->run($staff,$d->id,'resume',$ticket($d,'resume'),'Review confirmed ownership before renewal changes');}catch(DomainException $error){$refusal=$error->getMessage();}
        same('Review confirmed domain ownership and billing status before resuming this holding.',$refusal,$fault.' reaches the shared ownership refusal');}
    same($policyBefore,$d->fresh()->getRawOriginal('renewal_policy'),$fault.' keeps renewal policy');
    $d->fresh()->update(['renewal_policy'=>$savedPolicy]);DB::table('domains_operations')->where('id',$original->id)->update($savedOp);
    if($fault==='immediate-cancellation'){DB::table('service_cancellations')->where('service_id',$d->service_id)->delete();}
}
$viewOnly=staffUser(['admin.domains.view']);$readonly=Livewire\Livewire::actingAs($viewOnly)->test($pageClass,['record'=>$d->id]);$readonly->assertActionDoesNotExist('stop');
Auth::login($staff);Livewire\Livewire::actingAs($staff)->test(Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\RelationManagers\RequestsRelationManager::class,['ownerRecord'=>$d->fresh(),'pageClass'=>$pageClass])
    ->assertSee('Auto-renew turned off')->assertSee('Stop through owned staff modal')->assertSee(trim($staff->first_name.' '.$staff->last_name)?:'Staff');
// Native guards and the same Eloquent instance are required: wasRecentlyCreated survives its first gateway save.
$gateway=\App\Models\Gateway::firstOrCreate(['extension'=>'Manual'],['name'=>'Manual','type'=>'gateway']);
$payment=\App\Models\InvoiceTransaction::create(['invoice_id'=>$original->invoice_id,'amount'=>'1.00','fee'=>'0.00','status'=>'succeeded']);
$payment->gateway()->associate($gateway);$payment->save();
same($gateway->id,$payment->fresh()->gateway_id,'A new staff payment can save its first gateway');
$refused=false;try{$payment->update(['gateway_id'=>null]);}catch(\DomainException){$refused=true;}
expect($refused,'A retained payment keeps its gateway on the same model instance');
same($gateway->id,$payment->fresh()->gateway_id,'Refused replacement leaves the original gateway in storage');
echo "Owned holding review, snapshots, audit, debt preservation, paid execution and real modals passed.\n";$nativeSuccessful=true;
