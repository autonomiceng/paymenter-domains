<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Real engine, local Enom counter and native closure.
declare(strict_types=1);
require_once __DIR__.'/Support/acquisition-evidence-fixture.php';
require __DIR__.'/Support/operation-fixture.php';require __DIR__.'/Support/staff-panel.php';staffPanel();app()->instance(Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,$clock);
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer;
use Illuminate\Support\Facades\{Cache,Crypt,DB};
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionRetryProof, OperationSchema};
use Paymenter\Extensions\Servers\Domains\Data\Environment;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\HolderPricing;
use Paymenter\Extensions\Servers\Domains\Money\Allocations\FundsWaits;
use Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryAccounts;
use Paymenter\Extensions\Servers\Domains\Money\Returns\RefundProof;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\TestReservationPolicy;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationTerminalProof;
(new NativeDomainGuard(new HolderPricing(),$clock))->boot();
$staff=commerceUser();$staff->update(['role_id'=>App\Models\Role::create(['name'=>'History closure','permissions'=>['admin.domains.fund','admin.domains.view','admin.domains.manage','admin.invoices.update','admin.domains.operations.credit']])->id]);
ComplimentaryAccounts::set($user->id,$staff,true,'Synthetic history closure',$clock);$failures=[];
foreach(['register','transfer']as$action){
    config(['domains.enom_test_sends_per_day'=>1000,'domains.enom_test_sends_per_minute'=>100000]);
    $clock->instant=$now;Cache::flush();$op=$new(placeholderComFixtureName('comp-history-'.$action.'-placeholder.com'),false,true,$action);
    TestReservationPolicy::admit(Environment::Test,'account-enom','Check', CallConsumer::Staff);
    config(['domains.enom_test_sends_per_day'=>TestReservationPolicy::usage('account-enom')['day']]);
    $preflight->during=static fn()=>TestReservationPolicy::admit(Environment::Test,'account-enom','Check', CallConsumer::Staff);
    $held=$engine->execute($op->id);$preflight->during=null;
    same('held',$held->state,'Real Enom counter refusal holds the claimed '.$action);expect(isset($held->acquisitionAttempt()?->history()['test_call_refusals'][0]),'Engine retains real call refusal history');
    fixtureAcquisitionFundsWait($held, $now);
    $held->refresh();
    $history=($held->acquisitionAttempt()?->attempt() ?? [])['test_call_refusals'];$virgin=$held->getRawOriginal();$account=Account::where('server_id',$op->server_id)->sole();$money=$nativeMoney();
    $restore = changeAcquisitionEvidence($held, 'test_capacity', static fn (array $event) => array_diff_key($event, ['phase' => true]));
    try {
        FundsWaits::sweep($account, $now->modify('+3 days'));
        same('held', $op->fresh()->state, 'Malformed capacity history never closes '.$action);
        same($money, $nativeMoney(), 'Damaged history moves no money');
    } finally { $restore(); }
    // An interrupted/legacy rejected projection without terminal proof is not an actionable Close order.
    DB::table('domains_operations')->where('id',$op->id)->update(['state'=>'rejected']);
    $unsafe=$op->fresh();$retained=$unsafe->getRawOriginal();
    $page=Livewire\Livewire::actingAs($staff)->test(Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ViewOperation::class,['record'=>$op->id]);
    $page->assertActionHidden('credit');
    $page->call('mountAction','credit',[],[]);
    same($retained,$op->fresh()->getRawOriginal(),'Hidden closure cannot alter refusal evidence');same($money,$nativeMoney(),'Unsafe closure moves no funds');
    DB::table('domains_operations')->where('id',$op->id)->update($virgin);
    FundsWaits::sweep($account,$now->modify('+3 days'));$closed=$op->fresh();
    if([$closed->state,App\Models\Service::findOrFail($op->service_id)->status]!==['rejected','cancelled']){$failures[]=$action.': completed call history must close once';continue;}
    same($history,($closed->acquisitionAttempt()?->attempt() ?? [])['test_call_refusals'],'Exact call history survives completion');expect(OperationTerminalProof::safe($closed,$closed->domain),'Completed history proves terminal closure');
    RefundProof::requireUnsent($closed,$closed->domain);expect(!AcquisitionRetryProof::unsentHoldRetryable($closed),'Terminal proof never widens live send or retry authority');
    $audit = DB::table(OperationSchema::EVIDENCE)->where(['operation_id' => $op->id, 'kind' => 'terminal']);
    $stored = $audit->value('evidence');
    $bad = [...\Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationAttempts::decodeEvidence($stored), 'generation' => 999];
    $audit->update(['evidence' => Crypt::encryptString(json_encode($bad, JSON_THROW_ON_ERROR))]);
    try { expect(!OperationTerminalProof::safe($closed->fresh(), $closed->domain), 'Foreign generation refuses terminal proof'); }
    finally { $audit->update(['evidence' => $stored]); }
    $raw=$closed->getRawOriginal();FundsWaits::sweep($account,$now->modify('+4 days'));same($raw,$op->fresh()->getRawOriginal(),'Repeated sweep preserves the terminal history');same($money,$nativeMoney(),'Closure preserves Paid zero receipt and financial history');
}
foreach($failures as$failure){echo 'FAIL: '.$failure."\n";}expect($failures===[],implode('; ',$failures));same(0,$writer->calls,'No registrar purchase was sent');
echo "Native completed call history closes without live send authority\n";$nativeSuccessful=true;
