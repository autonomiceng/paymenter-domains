<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Native transfer staff boundaries.
declare(strict_types=1);
use Paymenter\Extensions\Servers\Domains\Staff\Release\HeldRelease;
require __DIR__.'/Support/staff-transfer.php';
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ViewOperation;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{RequestFacts, StaffOperationReview};
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{StaffOperations,StaffOperationWrites};
// With Orders off, a paid transfer that is claimed waits instead of being sent.
Illuminate\Support\Facades\Auth::setUser($staff);
$ready=$newTransfer(placeholderComFixtureName('staff-ready-namesilo-placeholder.com'),1);
Illuminate\Support\Facades\DB::table('domains_accounts')->where('server_id',$ready->server_id)->update(['processing_enabled'=>false]);
(new \Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims($bindings,$clock))->claim((int)$ready->id);
$ready=$ready->fresh();same('processing',$ready->safe_code,'Orders off holds the paid saved-code transfer');
Illuminate\Support\Facades\DB::table('domains_accounts')->where('server_id',$ready->server_id)->update(['processing_enabled'=>true]);
$op=$newTransfer(placeholderComFixtureName('staff-saved-transfer-placeholder.com'));$op->update(['state'=>'held','safe_code'=>'staff_review_required']);
// A request that is not held, or not an order, is never offered release, and the locked writer refuses it.
foreach([['queued','register'],['rejected','transfer'],['succeeded','renew'],['held','contacts']] as [$savedState,$savedAction]){
    $candidate=$op->fresh();$candidate->state=$savedState;$candidate->action=$savedAction;
    same(false,HeldRelease::offered($candidate,$clock->now()),'Non-held or unsupported request cannot be released');
    commerceReject(fn()=>HeldRelease::require($candidate,[],$clock->now()));
}
Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$op->id])->callAction('release')->assertNotified('Hold released');
same('queued',$op->fresh()->state,'Saved-code held transfer may queue only before cutoff');
$run($op,'hold');$clock->instant=$now->modify('+30 days');commerceReject(fn()=>$run($op,'release'));
Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$op->id])->callAction('refund',['reason'=>'Close proven unsent saved-code transfer'])->assertNotified('Request cancelled');
$closed=$op->fresh();$terminal=$closed->acquisitionTerminalProof();
same('account_credit',MoneyFacts::returnOf($closed)['to'],'Exact saved-code credit');
same(['local','definitely_unsent',['operation_key'=>$closed->operation_key,'generation'=>$closed->authority_generation],null],
    [$terminal['source']??null,$terminal['outcome']??null,$terminal['evidence']??null,$closed->acquisitionAttemptFacts()],
    'Virgin closure records local negative proof without creating a purchase attempt');
$clock->instant=$now;
foreach(['transfer_not_registered','staff_review_required']as$reason){
    $unpaid=$reason==='staff_review_required';$row=$newTransfer(placeholderComFixtureName('staff-transfer-'.($unpaid?'unpaid':'404').'-placeholder.com'),0,!$unpaid);
    $row->update(['state'=>'held','safe_code'=>$reason]);$before=[$row->fresh()->state,$row->fresh()->acquisitionAttempt()?->attempt(),MoneyFacts::evidence($row->fresh()),$row->domain->fresh()->reservation_name];
    foreach(['release','refund','credit','disposition']as$action){commerceReject(fn()=>$run($row,$action));}
    same($before,[$row->fresh()->state,$row->fresh()->acquisitionAttempt()?->attempt(),MoneyFacts::evidence($row->fresh()),$row->domain->fresh()->reservation_name],'404 without fresh proof and never-paid holds retained');
}
// A paid transfer held before its owner saves the code is not offered release, and the writer refuses it.
$row=$newTransfer(placeholderComFixtureName('staff-transfer-missing-code-placeholder.com'),0,true,false);Illuminate\Support\Facades\Auth::setUser($staff); // Checkout signs the customer in.
$run($row,'hold');$row=$row->fresh();
$before=$row->getRawOriginal();commerceReject(fn()=>$run($row,'release'));
same($before,$row->fresh()->getRawOriginal(),'Release without the code leaves the request intact');
same(false,HeldRelease::offered($row,$clock->now()),'Release needs the saved code');
// The owner can fill the gap once: the hold stays until staff release it, and the saved code is frozen.
$save=static function(string $value)use($inputs,$user,$row):void{$r=Illuminate\Http\Request::create('/internal-transfer-input','POST',['transfer_code'=>$value]);$r->setUserResolver(fn()=>$user);$inputs->submitCode($r,$row->id);};
$save('LateCode');
same(['held','LateCode'],[$row->fresh()->state,$row->fresh()->payload['epp']],'The hold stays until staff release it');
same(true,HeldRelease::offered($row->fresh(),$clock->now()),'Release comes back once the code is saved');
try{$save('OtherCode');expect(false,'A saved code stays frozen under a staff hold');}catch(DomainException){}
same('LateCode',$row->fresh()->payload['epp'],'The held code is unchanged');
same([], $state->calls,'Staff never sends transfer or registrar refund');same(0,$state->reads,'Pages and local actions never read registrar');
echo "Native saved-code, cutoff, missing fresh404 and never-paid refusals passed.\n";$nativeSuccessful=true;
