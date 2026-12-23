<?php
// Synthetic admission-hold recovery; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/renewal-execution.php';
require __DIR__.'/Support/staff-panel.php';
use Illuminate\Support\Facades\{Auth,Cache,DB,Queue};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\{RuntimeComposition, RuntimePorts};
use Paymenter\Extensions\Servers\Domains\Operations\Work\{RuntimeDispatch, RuntimeSchema, RuntimeWork};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{WriteAcceptance, WriteFeatures};
use Paymenter\Extensions\Servers\Domains\Renewal\RenewalCode;
use Paymenter\Extensions\Servers\Domains\Storefront\Search\Rdap;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationSchema;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ReadCommand;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalAcceptance;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck;
use Paymenter\Extensions\Servers\Domains\Jobs\RunOperation;
app()->instance(Clock::class,$clock);
$staff=staffUser(['admin.domains.view','admin.domains.manage','admin.domains.operations.release','admin.domains.operations.refund','admin.invoices.update']);Auth::setUser($staff);
$release=static function($op)use($staff,$clock):void {
    $op=$op->fresh();$domain=$op->domain()->firstOrFail();
    $ticket=StaffOperationReview::ticket($staff->id,$domain->id,$op->id,'release',StaffOperationReview::stamp($op,$domain),$clock);
    (new StaffOperations($clock))->run($staff,$domain->id,$op->id,'release',$ticket,'Corrected admission reader and reviewed unsent renewal');
};
[$op,$d,$b,$invoice]=$makeRenewal(placeholderComFixtureName('release-admission-placeholder.com'));[$engine,$writer,$completion]=$compose($b);
$state->hold='unknown';same('held',$engine->run($op->id,$writer)->state,'Unconfirmed provider state holds before dispatch');
same('renewal_state_unconfirmed',$op->fresh()->safe_code,'Exact admission refusal');same(null,renewalAttempt($op),'No original attempt');
Auth::login($staff);
$notice=\Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts::notice($op->fresh());
same('release',$notice['action']??null,'Unsent admission hold names normal readmission');
$baseline=$op->fresh()->getRawOriginal();
// Raw fixture writes model retained/adversarial evidence without manufacturing a new obligation.
$restore=static fn()=>DB::table('domains_operations')->where('id',$op->id)->update($baseline);
$set=static function(array $attributes)use($op):void {Operation::withoutEvents(fn()=>$op->fresh()->update($attributes));};
$refuse=static function(string $why,?string $words=null)use($op,$d,$release):void {
    $before=[$op->fresh()->getRawOriginal(),$d->fresh()->getRawOriginal(),DB::table('invoices')->get()->map(fn($row)=>(array)$row)->all(),DB::table('invoice_transactions')->get()->map(fn($row)=>(array)$row)->all()];
    try{$release($op);throw new RuntimeException('Release incorrectly accepted: '.$why);}catch(DomainException $e){if($words!==null){same($words,$e->getMessage(),'Refusal says the cause and next step: '.$why);}}
    same($before,[$op->fresh()->getRawOriginal(),$d->fresh()->getRawOriginal(),DB::table('invoices')->get()->map(fn($row)=>(array)$row)->all(),DB::table('invoice_transactions')->get()->map(fn($row)=>(array)$row)->all()],'Refusal changes no retained state: '.$why);
};
$included=[RenewalCode::State,RenewalCode::Cost,RenewalCode::Owner,RenewalCode::AutoRenew,RenewalCode::Term,RenewalCode::Authority];
foreach(RenewalCode::cases() as $code){
    $restore();$set(['safe_code'=>$code->value]);
    if(in_array($code,$included,true)){$release($op);same('queued',$op->fresh()->state,'Correctable refusal releases: '.$code->value);same(null,$op->fresh()->safe_code,'Refusal cleared');}
    else{$refuse($code->value);}
}
// A sealed attempt whose reply was lost, sealed through the renewal fixture builder.
$lostReply=['reply'=>'lost'];$sealedOnly=['seal'=>'sealed'];$closed=['terminal'=>'local'];
$attemptRows=static function()use($op):array{
    $steps=DB::table(OperationSchema::STEPS)->where('operation_id',$op->id)->pluck('id');$rows=static fn($query)=>$query->orderBy('id')->get()->map(fn($row)=>(array)$row)->all();
    return [$rows(DB::table(OperationSchema::STEPS)->whereIn('id',$steps)),$rows(DB::table(OperationSchema::ATTEMPTS)->whereIn('step_id',$steps)),$rows(DB::table(OperationSchema::EVIDENCE)->where('operation_id',$op->id))];};
foreach([
    $closed,
    $lostReply,
    $sealedOnly,
    ['completed_at'=>$clock->now()],
    ['cost'=>['estimated'=>'8.00','currency'=>'USD']],['provider_order_id'=>'9002'],
    ['confirmed_expires_at'=>'2028-10-18'],['policy'=>[...$op->fresh()->policy,'dispatch_attempted_at'=>$clock->now()->format(DATE_ATOM)]],
] as $evidence){$restore();
    $check=static function()use($op,$refuse,$evidence):void{$refuse('non-virgin '.implode(',',array_keys($evidence)));
        if(!Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalCycles::virgin($op->fresh())){expect(!isset(\Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts::for($op->fresh())['admission']),'Non-virgin request has no release instruction');}};
    // The temporary seal is removed with the rest of the row, so no later case runs on a leftover seal.
    if($evidence===$lostReply){$rows=$attemptRows();
        withSealedRenewal($op,static function()use($op,$check):void{same(\Paymenter\Extensions\Servers\Domains\Operations\ExecutionRecord::RecordedNull,renewalAttempt($op)?->replyRecord(),'The sealed renewal records its lost reply');$check();},at:$clock->now(),reply:RenewalReply::unknown());
        same($rows,$attemptRows(),'The temporary seal puts back every earlier step, attempt and evidence row');}
    // A sealed attempt with no reply yet is possibly sent.
    elseif($evidence===$sealedOnly){withSealedRenewal($op,static fn()=>$check(),at:$clock->now());}
    // Local terminal proof recorded before any seal.
    elseif($evidence===$closed){DB::transaction(fn()=>Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationWriter::at($clock->now())->recordTerminal((int)$op->id,'renewal_cancelled_unpaid',['operation_key'=>$op->operation_key]));
        try{$check();}finally{DB::table('domains_operation_evidence')->where(['operation_id'=>$op->id,'kind'=>'terminal'])->delete();}}
    else{$set($evidence);$check();}}
$restore();$payment=DB::table('invoice_transactions')->where('invoice_id',$invoice->id)->sole();
DB::table('invoice_transactions')->where('id',$payment->id)->update(['amount'=>'0.00']);$refuse('stale payment despite paid label');
DB::table('invoice_transactions')->where('id',$payment->id)->update(['amount'=>$payment->amount]);
MoneyFacts::retainQuietly($op,'account_credit');$refuse('refunded funding');
$restore();$d->service->update(['status'=>'cancelled']);$refuse('cancelled lifecycle',"This renewal can't be released because its domain or service was cancelled or stopped. Use Cancel and refund instead.");DB::table('services')->where('id',$op->service_id)->update(['status'=>'active']);
$restore();$cancel=App\Models\ServiceCancellation::create(['service_id'=>$op->service_id,'type'=>'immediate','reason'=>'Synthetic renewal stop']);$refuse('immediate cancellation');$cancel->delete();
$restore();
DB::transaction(static fn()=>(new Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationWriter($clock))->claim((int)$op->id,Paymenter\Extensions\Servers\Domains\Operations\Authority\StepKey::renew(),$clock->now()->modify('+360 seconds')));
$release($op);same('queued',$op->fresh()->state,'Staff release queues existing paid obligation');
expect(Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationAttempts::current((int)$op->id,Paymenter\Extensions\Servers\Domains\Operations\Authority\StepKey::renew())===null,'Release removes retained admission claim');
expect(!isset($op->fresh()->policy['renewal_execution']),'Release removes stale hold guidance and alert flags');
expect(!isset(\Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts::for($op->fresh())['admission']),'Queued request has no held-release instruction');
same(0,$state->writes,'Staff release grants no send');
$offline=static fn()=>throw new LogicException('No unrelated exchange permitted');$features=new WriteFeatures(renewal:true);
$composition=RuntimeComposition::make($b,$renewBindings,$clock,$features,new WriteAcceptance($b,true,true,25,catalogue: $GLOBALS['caps']??null),new RenewalAcceptance($b,true,true,25,true),
    new TransferPrecheck(new Rdap($offline)),new Paymenter\Extensions\Servers\Domains\Registrars\Enom\Registration($b,$offline),
    new Paymenter\Extensions\Servers\Domains\Registrars\Enom\Transfer($b,$offline),$offline,new Paymenter\Extensions\Servers\Domains\Registrars\Enom\Management($b,$offline));
$composition['renewal']=$engine;$composition['renewal_writer']=$writer;$composition['renewal_completion']=$completion;
$ports=new RuntimePorts;$ports->register($b->fingerprint,fn()=>$composition);$work=new RuntimeWork($clock,$ports);
RuntimeSchema::install();$dispatch=new RuntimeDispatch($clock);app()->instance(RuntimeDispatch::class,$dispatch);
$dispatch->enqueue($op->id);Queue::assertPushed(RunOperation::class,fn($job)=>$job->operationId===$op->id);
Cache::flush();$state->calls=[];(new RunOperation($op->id))->handle($work);
same('held',$op->fresh()->state,'Unfixed reader still refuses normal runtime admission');same(0,$state->writes,'Release cannot bypass original refusal');
$state->hold='False';$release($op);Cache::flush();$state->calls=[];
$money=[DB::table('invoices')->count(),DB::table('invoice_transactions')->count(),$op->fresh()->invoice_id];
(new RunOperation($op->id))->handle($work);same('pending',$op->fresh()->state,'Fixed reader freshly admits through normal runtime');
$admissionReads=[ReadCommand::Info,ReadCommand::RenewalInfo,ReadCommand::Check,ReadCommand::Info,ReadCommand::Renewal,ReadCommand::Balance];
same([...$admissionReads,...$admissionReads],$state->calls,'Both complete admission read sets repeated before send');same(1,$state->writes,'Exactly one admitted send');
(new RunOperation($op->id))->handle($work);same(1,$state->writes,'Duplicate runtime delivery cannot send again');
same($money,[DB::table('invoices')->count(),DB::table('invoice_transactions')->count(),$op->fresh()->invoice_id],'No new invoice or payment required');
// Enom refused our sign-in: the renewal waits for staff, never for the automatic retry, and Release sends it once more. Any other error stays unconfirmed.
require __DIR__.'/Support/registration-refusal-reply.php';
foreach(['refused'=>$accountRefusal('Extend'),'refunded'=>$accountRefusal('Extend'),'late'=>$accountRefusal('Extend'),'other'=>str_replace('Bad User name or Password','Domain is locked',$accountRefusal('Extend'))] as $kind=>$reply){
    [$op,$d,$b]=$makeRenewal(placeholderComFixtureName('release-'.$kind.'-placeholder.com'));$state->hold='False';$state->writeReply=$reply;$writes=$state->writes;$clock->instant=new DateTimeImmutable('2027-10-17T12:00:00Z');
    $runRenewal($op,$b);$clock->instant=$clock->now()->modify('+16 minutes');Cache::flush();
    $held=\Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalRetries::recover($op->id,$clock);$runRenewal($op,$b);
    same([...$kind!=='other'?['held','registrar_refused_account']:['uncertain','renewal_confirmation_required'],1],[$held->state,$held->safe_code,$state->writes-$writes],'An answered renewal is not sent again by itself: '.$kind);
    if($kind==='other'){commerceReject(static fn()=>\Paymenter\Extensions\Servers\Domains\Money\Returns\RefundProof::requireUnsent($held,$held->domain));continue;}
    \Paymenter\Extensions\Servers\Domains\Money\Returns\RefundProof::requireUnsent($held,$held->domain);
    if($kind==='refunded'){same(['rejected',Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::minor($held->amount)],$cancelAndRefund($staff,$held,$clock),'Cancel and refund returns the payment once');continue;}
    same([true,false],$releaseTwice($staff,$held,$clock),'The second press changes nothing');same(1,$state->writes-$writes,'Release itself sends nothing');
    if($kind==='late'){
        // Orders stayed off, so no worker picked it up while it could still be sent.
        $clock->instant=new DateTimeImmutable('2027-10-19T00:00:00Z');
        \Paymenter\Extensions\Servers\Domains\Money\Allocations\FundsWaits::sweep(\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$op->server_id)->sole(),$clock->now());
        same(['held','registrar_refused_account',1],[$op->fresh()->state,$op->fresh()->safe_code,$state->writes-$writes],'Too late to send: the payment waits for staff');
        same(['rejected',Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::minor($held->amount)],$cancelAndRefund($staff,$held,$clock),'Staff return it once');continue;
    }
    $state->writeReply=null;Cache::flush();$runRenewal($op,$b);$runRenewal($op,$b);
    same(['pending',2],[$op->fresh()->state,$state->writes-$writes],'The released renewal is sent once');
}
echo "Unsent renewal admission release and runtime readmission passed\n";$nativeSuccessful=true;
