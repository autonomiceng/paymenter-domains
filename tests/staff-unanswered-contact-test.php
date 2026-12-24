<?php
// A paid NameSilo order whose contact step got no reply, or whose worker stopped during it. Nothing was bought.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/held-contact-fixture.php';
use Illuminate\Support\Facades\{Auth,DB};
use Paymenter\Extensions\Servers\Domains\Admin\Support\RequestRows;
use Paymenter\Extensions\Servers\Domains\Operations\Work\BalanceRetries;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\{ContactProfileHold, ContactStepRetries};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{RequestFacts, StaffReviewHistory};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionLane,AcquisitionResult,OperationWriter,ProfileAttempt,Transition};
use Paymenter\Extensions\Servers\Domains\Presentation\State;

// A new paid order with saved nameservers, ready for its contact step.
$order=static function(string $name)use($nsNew):Operation {
    $op=$nsNew(placeholderComFixtureName($name));
    $op->update(['payload'=>['nameservers'=>['ns1.provider.example','ns2.provider.example']]+$op->payload+['privacy'=>false]]);return $op;
};

MoneyReceiptGateway::$lost=false; // Each refund gets the gateway's reply.

// NameSilo never answers the contact request (request #57, Dec 17). The purchase was never sent, so nothing was bought.
// The order retries the contact step once, a day later like a failed registrar read; staff keep Cancel and refund, never Release.
$unanswered=static function(string $name,bool $made)use($order,$viaGateway,$sent,$execute,$clock,$staff):Operation {
    $op=$order($name);$viaGateway($op,'receipt_'.str_replace('-','_',strtok($name,'.')));
    $sent->lost=true;$sent->made=$made;$held=$execute($op)->fresh();$sent->lost=false;$clock->instant=$clock->now()->modify('+60 seconds');Auth::login($staff);
    same(['held',ContactProfileHold::CODE,'uncertain','absent'],[$held->state,$held->safe_code,ProfileAttempt::load($op->id)->state(),
        ($held->acquisitionAttempt()?->attempt() ?? [])['seal']],'The contact step got no answer and the purchase was never sealed');
    same(AcquisitionLane::ContactWait,AcquisitionResult::continuation($held)?->lane,'One automatic retry is scheduled');
    return $held;
};
$retried=static function(Operation $held)use($clock,$execute,$staff,$fixturePorts):Operation {
    expect(!ContactStepRetries::readmit($held->id,$clock),'The retry waits a day');
    $clock->instant=$clock->now()->modify('+'.BalanceRetries::DAILY_WAIT.' seconds');
    // The daily catalogue refresh keeps provider facts and costs current, as on a running site.
    activeCommerceFacts($clock->now(),$clock->now()->modify('+30 days'),$fixturePorts);activeCommerceCostObservations($clock->now(),$clock->now()->modify('+30 days'),$fixturePorts);
    expect(ContactStepRetries::readmit($held->id,$clock),'The due retry queues the order');
    $done=$execute($held->fresh())->fresh();Auth::login($staff);return $done;
};
$before=[$sent->contactAdd,$sent->registerDomain,MoneyReceiptGateway::$sends,$sent->lists];
$held=$unanswered('held-contact-unanswered-placeholder.com',false);
$link=route('filament.admin.resources.registrar-requests.view',['record'=>$held->id]);
$bell=static fn()=>App\Models\Notification::where('user_id',$staff->id)->where('url',$link)->get(['id','read_at']);
same($clock->now()->getTimestamp()-60+BalanceRetries::DAILY_WAIT,RequestFacts::notice($held)['next_check']??null,'Staff see when the retry runs');
same(State::Checking,RequestRows::state(RequestFacts::status($held),$held),'The request waits on its retry');
same([false,true],[$actions($held,$staff)['release']->isVisible(),$actions($held,$staff)['refund']->isVisible()],'The request page offers Cancel and refund, not Release');
Auth::login($staff);same([['refund',false]],$heldControls($held->domain->fresh()),'The domain page offers Cancel and refund on the held order row');
$refused(fn()=>$run($held,'release'),'Staff cannot run the retry',ContactProfileHold::RETRY_UNANSWERED);
same(0,$bell()->count(),'No bell notice while the retry is scheduled');
same(ContactProfileHold::RETRY_UNANSWERED,RequestFacts::notice($held)['title']??null,'The wait notice gives the retry as its cause');
// NameSilo holds no contact with these details and the second contactAdd gets no answer either.
$sent->lost=true;$held=$retried($held);$sent->lost=false;
same(['held',ContactProfileHold::CODE,'uncertain',null],[$held->state,$held->safe_code,ProfileAttempt::load($held->id)->state(),
    AcquisitionResult::continuation($held)?->lane],'The retry got no answer either, and nothing more is scheduled');
same([$before[0]+2,$before[1],$before[3]+1],[$sent->contactAdd,$sent->registerDomain,$sent->lists],'The retry looked for the contact once, sent one more contact request and no purchase');
same(ContactProfileHold::RETRIED_UNANSWERED,ContactProfileHold::releaseBlocked($held),'Staff see that the retry happened');
same('refund',RequestFacts::notice($held)['action']??null,'Cancel and refund is the primary step');
Auth::setUser($costStaff);same('Not charged yet',RequestFacts::for($held->fresh())['cost']??null,'A held order that bought nothing shows no cost to read');Auth::setUser($staff);
$clock->instant=$clock->now()->modify('+2 days');
expect(!ContactStepRetries::readmit($held->id,$clock),'There is no second retry');
DB::transaction(static function()use($held,$clock):void {
    Operation::whereKey($held->id)->lockForUpdate()->firstOrFail();
    same(Transition::Stale,(new OperationWriter($clock))->retryProfile(ProfileAttempt::load($held->id,true)->facts->token,$clock->now()->modify('+60 seconds'),[]),
        'The saved retry refuses another');
});
same([false],$bell()->map(fn($n)=>$n->read_at!==null)->all(),'Staff get one unread bell notice once the retry is spent');$notice=$bell()->sole();
$run($held->fresh(),'refund');
same(['rejected','original_payment',$before[0]+2,$before[1],$before[2]+1],[$held->fresh()->state,MoneyFacts::returnOf($held->fresh())['to']??null,
    $sent->contactAdd,$sent->registerDomain,MoneyReceiptGateway::$sends],'Cancel and refund returns the payment once; two contact requests and no purchase');
expect($notice->fresh()->read_at!==null,'The bell notice clears once the order is cancelled');
$holds=array_filter(StaffReviewHistory::timeline($held->fresh(),StaffReviewHistory::rows($held->fresh())),fn($r)=>in_array($r['event'],['Put on hold','Back on hold'],true));
same([['Put on hold',ContactProfileHold::RETRY_UNANSWERED],['Back on hold',ContactProfileHold::RETRIED_UNANSWERED]],array_map(fn($r)=>[$r['event'],$r['sub']],array_values($holds)),
    'Each hold says NameSilo did not confirm the contact step at that point, never that nothing was sent');
echo "An unanswered contact step retries once, then can be cancelled and refunded.\n";

// NameSilo made the contact but its reply was lost: the retry adopts it from a list that left others out, sends no second contactAdd and buys once.
$before=[$sent->contactAdd,$sent->registerDomain,$sent->lists];
$sent->partial=true;$done=$retried($unanswered('held-contact-adopted-placeholder.com',true));$sent->made=$sent->partial=false;
same([$before[0]+1,$before[1]+1,$before[2]+1],[$sent->contactAdd,$sent->registerDomain,$sent->lists],'One contact request, one contact list read and one purchase');
same('verified',ProfileAttempt::load($done->id)->state(),'The adopted contact was read back like a created one');
expect($done->state!=='held','The registration went on');
echo "The retry adopts the contact NameSilo already made.\n";

// NameSilo holds no matching contact: the retry sends the contactAdd again and buys once.
$before=[$sent->contactAdd,$sent->registerDomain,$sent->lists];
$done=$retried($unanswered('held-contact-resent-placeholder.com',false));
same([$before[0]+2,$before[1]+1,$before[2]+1],[$sent->contactAdd,$sent->registerDomain,$sent->lists],'Two contact requests, one list read and one purchase');
expect($done->state!=='held','The registration went on');
echo "The retry resends the contact when none matches.\n";

// The contact list reply is malformed: the retry holds as a failed check and sends no second contactAdd.
// So does a reply without the list, or whose note counts more contacts than it sent.
foreach(['"unexpected"','null','[],"note":"success : showing 1001-1000 of 14 contacts"','{"contact_id":"900"},"note":"success : showing 1-1 of 14 contacts"','missing'] as $i=>$malformed){
    $before=[$sent->contactAdd,$sent->registerDomain,$sent->lists];$held=$unanswered("held-contact-malformed-$i-placeholder.com",false);
    $sent->malformed=$malformed;$held=$retried($held);$sent->malformed=false;
    same(['held','registrar_read_failed',['step'=>'contact','cause'=>'error_reply']],[$held->state,$held->safe_code,$held->policy['read_failure']??null],"A contact list of $malformed holds as an error reply");
    same([$before[0]+1,$before[1],$before[2]+1],[$sent->contactAdd,$sent->registerDomain,$sent->lists],"Contact list of $malformed: one contact request, one list read and no purchase");
}
echo "A malformed contact list holds the retry.\n";

// A worker that saved the retry and stopped before sending: the next worker takes the saved claim, never a second retry.
$held=$unanswered('held-contact-restart-placeholder.com',false);$before=[$sent->contactAdd,$sent->registerDomain,$sent->lists];
DB::transaction(static function()use($held,$clock):void {
    $row=Operation::whereKey($held->id)->lockForUpdate()->firstOrFail();$step=ProfileAttempt::load($held->id,true);
    expect((new OperationWriter($clock))->retryProfile($step->facts->token,$clock->now()->modify('+60 seconds'),
        ['payload_digest'=>$step->payloadDigest,'parent_claim'=>$step->parentClaim]) instanceof Paymenter\Extensions\Servers\Domains\Operations\Authority\AttemptToken,'The first worker saved the retry');
});
$done=$retried($held->fresh());
same([$before[0]+1,$before[1]+1,$before[2]+1],[$sent->contactAdd,$sent->registerDomain,$sent->lists],'The next worker sent one contact request and bought once');
echo "A restarted retry sends the contact step at most once.\n";

// The worker is killed after the contact step sealed and before it saved NameSilo's reply. Once its lease ends, the next
// worker records the contactAdd as unanswered, so the order takes the same retry and Cancel and refund as a lost reply.
$op=$order('held-contact-killed-placeholder.com');$viaGateway($op,'receipt_held_contact_killed');$before=[$sent->contactAdd,$sent->registerDomain];
// A worker killed mid-send keeps everything it committed and runs nothing more: a fiber left suspended at contactAdd.
$sent->kill=true;$killed=new Fiber(fn()=>$execute($op));$killed->start();$sent->kill=false;$grants->active=null; // Its in-process send scope died with it.
expect($killed->isSuspended()&&DB::transactionLevel()===0,'The worker stopped during contactAdd with no open transaction');
same(['sealed','absent'],[ProfileAttempt::load($op->id)->state(),($op->fresh()->acquisitionAttempt()?->attempt() ?? [])['seal']],'The contact step sealed with no reply and the purchase never sealed');
$clock->instant=$clock->now()->modify('+'.(Paymenter\Extensions\Servers\Domains\Jobs\RunOperation::LEASE_SECONDS+60).' seconds');
$held=$execute($op->fresh())->fresh();Auth::login($staff);
same(['held',ContactProfileHold::CODE,'uncertain',AcquisitionLane::ContactWait],[$held->state,$held->safe_code,ProfileAttempt::load($op->id)->state(),
    AcquisitionResult::continuation($held)?->lane],'The next worker records the unanswered contact step and schedules its one retry');
same([true,$before[1]],[$actions($held,$staff)['refund']->isVisible(),$sent->registerDomain],'Cancel and refund is offered and nothing was bought');
// The automatic retry's worker is killed the same way: the retry is spent, so the order waits for staff to cancel and refund.
$sent->kill=true;$killedRetry=new Fiber(fn()=>$retried($held));$killedRetry->start();$sent->kill=false;$grants->active=null;
expect($killedRetry->isSuspended(),'The retry worker stopped during contactAdd');
$clock->instant=$clock->now()->modify('+'.(Paymenter\Extensions\Servers\Domains\Jobs\RunOperation::LEASE_SECONDS+60).' seconds');
$held=$execute($op->fresh())->fresh();Auth::login($staff);
same(['held',ContactProfileHold::CODE,'uncertain',null,ContactProfileHold::RETRIED_UNANSWERED],[$held->state,$held->safe_code,ProfileAttempt::load($op->id)->state(),
    AcquisitionResult::continuation($held)?->lane,ContactProfileHold::releaseBlocked($held)],'The killed retry is unanswered too and nothing more is scheduled');
$run($held,'refund');
same(['rejected','original_payment',$before[0]+2,$before[1]],[$held->fresh()->state,MoneyFacts::returnOf($held->fresh())['to']??null,$sent->contactAdd,$sent->registerDomain],
    'Cancel and refund returns the payment; two contact requests and no purchase');
echo "A worker killed after the contact step sealed recovers without staff.\n";

// Staff turn Orders off while a worker is stopped mid contactAdd, and its lease ends during the pause. The tick that holds the
// order for Orders settles the contact step under the same lock, so turning Orders on gives the order its retry, not a stuck hold.
$op=$order('held-contact-paused-killed-placeholder.com');$viaGateway($op,'receipt_held_contact_paused_killed');$before=[$sent->contactAdd,$sent->registerDomain];
$sent->kill=true;$killed=new Fiber(fn()=>$execute($op));$killed->start();$sent->kill=false;$grants->active=null;
expect($killed->isSuspended()&&ProfileAttempt::load($op->id)->state()==='sealed','The worker stopped during contactAdd');
DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>false]);
$clock->instant=$clock->now()->modify('+'.(Paymenter\Extensions\Servers\Domains\Jobs\RunOperation::LEASE_SECONDS+60).' seconds');
$dispatch=new \Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeDispatch($clock);
same(null,$dispatch->route($op->fresh(),false),'Orders off routes no work');
same(['held',ContactProfileHold::CODE,'uncertain',AcquisitionLane::ContactWait],[$op->fresh()->state,$op->fresh()->safe_code,ProfileAttempt::load($op->id)->state(),
    AcquisitionResult::continuation($op->fresh())?->lane],'The tick holds the unanswered contact step and schedules its one retry');
DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>true]);
$dispatch->route($op->fresh(),false);$held=$execute($op->fresh())->fresh();Auth::login($staff);
same(['held',ContactProfileHold::CODE,'uncertain',AcquisitionLane::ContactWait],[$held->state,$held->safe_code,ProfileAttempt::load($op->id)->state(),
    AcquisitionResult::continuation($held)?->lane],'Orders on schedules the one contact retry');
same([true,$before[0]+1,$before[1]],[$actions($held,$staff)['refund']->isVisible(),$sent->contactAdd,$sent->registerDomain],
    'Cancel and refund is offered; one contact request and nothing bought');
$retried($held);
same([$before[0]+2,$before[1]+1],[$sent->contactAdd,$sent->registerDomain],'The retry sends the contact again and buys once');
echo "Orders paused while a worker stopped mid contact send still give the order its retry.\n";


// Orders stay off past the saved check time. The dispatcher skips the retry, which stays due: the page gives no time, says
// the retry waits for Orders and leads to the switch, and Cancel and refund stays by the invoice instead of becoming the way out.
$gone=$unanswered('held-contact-cancelled-placeholder.com',false);
DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>false]);
$clock->instant=$clock->now()->modify('+'.(BalanceRetries::DAILY_WAIT+3600).' seconds');
$waits=RequestFacts::notice($gone->fresh());
same([ContactProfileHold::RETRY_WAITS_FOR_ORDERS,null,null,'registrars',null,'refund'],[$waits['title']??null,$waits['next_check']??null,$waits['next_try']??null,
    $waits['link']??null,$waits['action']??null,$waits['payment_action']??null],'A pause past the saved check shows no expired time: '.json_encode($waits));
same('Not sent. Orders are off for this account.',RequestFacts::reason($gone->fresh()),'The request reason says Orders are off');
expect(ContactStepRetries::candidate($gone->fresh())&&$actions($gone,$staff)['refund']->isVisible(),'The retry stays due and Cancel and refund stays available');
DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>true]);
// Staff cancel during the wait: the cancelled request no longer promises the retry.
$run($gone,'refund');
same(['rejected',null],[$gone->fresh()->state,RequestFacts::notice($gone->fresh())['title']??null],'A request cancelled before its retry no longer promises one');

$nativeSuccessful=true;
