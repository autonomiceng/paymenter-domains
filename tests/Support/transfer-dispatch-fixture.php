<?php
// Enom 444f31c request-gates/provider-disposition/transfer-codes; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/acquisition-evidence-fixture.php';
require_once __DIR__.'/reserved-fixtures.php';
require __DIR__.'/transfer-fixture.php';
require_once __DIR__.'/money-receipt.php';
require_once __DIR__.'/stored-waits.php';

use Paymenter\Extensions\Servers\Domains\Money\Returns\RefundProof;
$assertTransferDispatch = static function (int $i) use ($state,$newTransfer,$makeTransfer,&$engine,$refunds,$user,&$bridge,&$binding,$clock): void {
    foreach (['ok','301','302','lost','malformed'] as $mode) {
        $state->mode=$mode; $state->calls=[]; $state->reads=0; $before=$state->rdap; $op=$newTransfer(placeholderComFixtureName('send-'.$i.'-'.$mode.'-placeholder.com'),$i); $makeTransfer($i);
        // The registrar's pending reply keeps the transfer on its read schedule; a lost or unreadable reply waits for proof.
        $r=$engine->execute($op->id); same(in_array($mode,['lost','malformed'],true)?'uncertain':'pending',$r->state,'Ack remains financially unresolved: '.$r->safe_code);
        same(2,$state->reads,'Fresh admission repeated immediately before send'); expect($state->rdap-$before>=2,'Two fresh RDAP observations');
        $writes=array_values(array_intersect($state->calls,['TP_CreateOrder','transferDomain'])); same([$i===0?'TP_CreateOrder':'transferDomain'],$writes,'Exactly one transfer write');
        same(false,$r->acquisitionAttempt()?->transferAdmission()['premium'],'Independent ordinary evidence sealed');
        same('2027-01-01',$r->acquisitionAttempt()?->transferAdmission()['base_expiry'],'Original expiry frozen before send');
        same(false,$r->acquisitionAttempt()?->transferAdmission()['rdap_unchecked'],'Checked provenance retained');
        same(null,$r->cost['actual']??null,'Ack amount never actual cost'); same(null,$r->domain->provider_expires_at,'No premature billing anchor');
        $calls=$state->calls; $engine->execute($op->id); same($calls,$state->calls,'No replay');
        commerceReject(fn()=>RefundProof::requireUnsent($r,$r->domain)); commerceReject(fn()=>$refunds->refundHeld($user,$r->id,'staff_review'));
        commerceReject(fn()=>operationWrite($r->fresh(),['payload'=>[...$r->payload,'epp'=>null]]));
        commerceReject(fn()=>$bridge->transferIn(new \Paymenter\Extensions\Servers\Domains\Operations\AdmittedOperation($binding,$state->query,$op->operation_key,($r->acquisitionAttempt()?->attempt() ?? [])['claim_key'],1,'operation:'.$r->id.':seal',\Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims::payloadDigest($r),new Paymenter\Extensions\Servers\Domains\Data\Money('7.00','USD')),
            new Paymenter\Extensions\Servers\Domains\Data\RequestContext($binding,Paymenter\Extensions\Servers\Domains\Data\RequestOrigin::Background,$clock->now()->modify('+25 seconds'),new Paymenter\Extensions\Servers\Domains\Data\RequestBudget(1),$clock)));
    }
    // The registry's date from either fresh read is kept: the read right before the send can fail.
    $state->mode='ok';$state->reads=0;$state->calls=[];$op=$newTransfer(placeholderComFixtureName('second-read-lost-'.$i.'-placeholder.com'),$i);$makeTransfer($i);
    $state->during=static function(int $read)use($state):void{$state->rdapUnknown=$read===2;};
    // So are the nameservers saved before the claim: a claimed order never waits for them.
    checkedAttempt(['pending',2,'2027-01-01',$i===1?['ns1.provider.example','ns2.provider.example']:null],static fn()=>$engine->execute($op->id),
        static fn($r)=>[$r->state,$state->reads,...array_map(static fn($fact)=>$r->acquisitionAttempt()?->transferAdmission()[$fact]??null,['base_expiry','nameservers'])],'What only the earlier read saw is sealed');
    $state->during=null;$state->rdapUnknown=false;
    same(1,count(array_intersect($state->calls,['TP_CreateOrder','transferDomain'])),'It is sent once');
};

// Only a registrar that refused our account or balance proves it took no transfer. Staff Release then sends it once more.
require __DIR__.'/registration-refusal-reply.php';
$assertTransferRefused = static function (int $i) use ($state, $newTransfer, $makeTransfer, &$engine, $clock, $accountRefusal, $codeReply, $releaseTwice): void {
    $role = App\Models\Role::create(['name' => 'Transfer release', 'permissions' => ['admin.domains.view', 'admin.domains.manage', 'admin.domains.fund', 'admin.invoices.update', 'admin.domains.operations.release']]);
    $staff = commerceUser(); $staff->update(['role_id' => $role->id]); $send = $i === 0 ? 'TP_CreateOrder' : 'transferDomain';
    $replies = $i === 0 ? ['account' => $accountRefusal($send), 'order' => str_replace('Bad User name or Password', 'Domain is locked', $accountRefusal($send))]
        : ['account' => $codeReply($send, 110), 'funds' => $codeReply($send, 119), 'order' => $codeReply($send, 265)];
    foreach ($replies as $kind => $reply) {
        $state->mode = 'refused'; $state->refusal = $reply; $state->calls = [];
        $op = $newTransfer(placeholderComFixtureName('refused-'.$i.'-'.$kind.'-placeholder.com'), $i);
        $sends = static fn (): int => count(array_keys($state->calls, $send, true));
        $run = static function (int $total, ?Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteFeatures $features = null) use ($makeTransfer, $i, &$engine, $op, $sends) { $makeTransfer($i, $features); return checkedAttempt([$total], static fn () => $engine->execute($op->id), static fn (): array => [$sends()], 'Transfer sends so far'); };
        $run(1); refundTurn(); $held = $run(1);
        same([$kind === 'order' ? 'uncertain' : 'held', $kind === 'order' ? 'reconciliation_required' : 'registrar_refused_'.$kind, 'transfer_pending', 1],
            [$held->state, $held->safe_code, $held->domain->status, $sends()], 'The answered transfer waits, is not returned and is not sent again: '.$kind);
        if ($kind === 'order') { commerceReject(static fn () => RefundProof::requireUnsent($held, $held->domain)); continue; }
        RefundProof::requireUnsent($held, $held->domain);
        // Past the auth code deadline a released transfer could not be sent, so the notice names Cancel and refund.
        $now = $clock->instant; app()->instance(Paymenter\Extensions\Servers\Domains\Contracts\Clock::class, $clock); Illuminate\Support\Facades\Auth::setUser($staff);
        $clock->instant = Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs::deadline($held, $now);
        same('refund', Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts::notice($held->fresh())['action'] ?? null, 'A refused transfer past its deadline can only be cancelled'); $clock->instant = $now;
        same([true, false], $releaseTwice($staff, $held, $clock), 'The second press changes nothing'); same(1, $sends(), 'Release itself sends nothing');
        // Transfers went off before the worker reached the released order. Once they are on, staff release it again.
        $state->mode = ''; $stopped = $run(1, new Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteFeatures);
        same(['held', 'write_disabled'], [$stopped->state, $stopped->safe_code], 'Transfers off stop the released transfer before it is sent');
        same([true, false], $releaseTwice($staff, $stopped, $clock), 'The stopped transfer is released again, once');
        $run(2); $sent = $run(2);
        same(['pending', 2], [$sent->state, $sends()], 'The released transfer is sent once: '.$kind);
    }
};
// Paired native authority refusals: real funding/reservation rows and synthetic provider reads.
$assertTransferGuards=static function(int $i)use($state,$newTransfer,$makeTransfer,&$engine,$offers):void {
    // Reuse one native paid fixture; each refusal starts from the same unsent operation.
    // Funding reversal is last and remains retained, as native financial evidence requires.
    $op=$newTransfer(placeholderComFixtureName('guard-'.$i.'-placeholder.com'),$i);
    $unsent=$op->getRawOriginal();
    foreach(['deployment','account','orders','reservation','balance','cost','funding'] as $fault){
        $state->calls=[];$state->reads=0;$state->mode='';$state->missingCost=false;$state->quote='7.00';$state->funds='100.00';
        $op->refresh();
        if($fault==='deployment'){
            $policy=\Illuminate\Support\Facades\DB::table('domains_sales_policies')->where('tld','com')->first();
            \Illuminate\Support\Facades\DB::table('domains_sales_policies')->where('id',$policy->id)->update(['transfer_enabled'=>false]);
            try{commerceReject(fn()=>$offers->selection('com','transfer',1));}
            finally{\Illuminate\Support\Facades\DB::table('domains_sales_policies')->where('id',$policy->id)->update(['transfer_enabled'=>$policy->transfer_enabled]);}
        }
        $makeTransfer($i,$fault==='deployment'?new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteFeatures:null);
        $accounts=\Illuminate\Support\Facades\DB::table('domains_accounts')->where('server_id',$op->server_id);
        $before=$accounts->first();$reservation=$op->domain->reservation_name;
        if($fault==='account'){$accounts->update(['account_fingerprint'=>str_repeat('0',64)]);}
        if($fault==='orders'){$accounts->update(['processing_enabled'=>false]);}
        if($fault==='funding'){$payment=App\Models\InvoiceTransaction::where('invoice_id',$op->invoice_id)->sole();MoneyReceiptGateway::observe(['invoice_id'=>$op->invoice_id,'payment_intent_id'=>$payment->transaction_id,'allocation_key'=>'stripe:refund:synthetic','state'=>'refunded','amount_minor'=>1]);}
        if($fault==='reservation'){\Illuminate\Support\Facades\DB::table('domains_domains')->where('id',$op->domain_id)->update(['reservation_name'=>null]);}
        if($fault==='balance'){$state->funds='1.00';}
        if($fault==='cost'){$state->missingCost=true;}
        try{
            $r=$engine->execute($op->id);
            $reason=match($fault){'deployment'=>'write_disabled','account'=>$i===1?'namesilo_account_guard':'enom_test_transfer_setup_required','orders'=>'processing','balance'=>'registrar_balance_insufficient','cost'=>'registrar_price_missing','funding'=>'invoice_unpaid',default=>'claim_authority_invalid'};
            same($reason,$r->safe_code,'Specific guard refuses: '.$i.' '.$fault.' / '.$r->safe_code);
            expect(!isset(($r->acquisitionAttempt()?->attempt() ?? [])['dispatch_attempted_at']),'Guard refuses before send: '.$i.' '.$fault);
            same([],array_values(array_intersect($state->calls,['TP_CreateOrder','transferDomain'])),'Guard grants no transfer write: '.$i.' '.$fault);
            expect($r->state!=='succeeded','Guard cannot complete a refused transfer');
        }finally{
            $accounts->update(['account_fingerprint'=>$before->account_fingerprint,'processing_enabled'=>$before->processing_enabled]);
            \Illuminate\Support\Facades\DB::table('domains_domains')->where('id',$op->domain_id)->update(['reservation_name'=>$reservation]);
            if ($fault !== 'funding') {
                restoreAcquisitionFixture($unsent);
            }
            $state->missingCost=false;$state->quote='7.00';$state->funds='100.00';
        }
    }
    \Illuminate\Support\Facades\DB::table('domains_read_budgets')->where('server_id',$op->server_id)->delete();
};
