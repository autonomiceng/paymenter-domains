<?php
// Synthetic Purchase refusal evidence and native payment returns; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
$fixtureEnding='example.com';
require __DIR__.'/Support/registration-fixture.php';
require_once __DIR__.'/Support/reserved-fixtures.php';
require_once __DIR__.'/Support/fixture-checkpoint.php';
require_once __DIR__.'/Support/acquisition-evidence-fixture.php';
use Illuminate\Support\Facades\{Crypt, DB};
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationSchema;
use Paymenter\Extensions\Servers\Domains\Services\{MoneyWorkSchema, ObservationCandidates, ObservationSchema, RefundProof, StaffOperationReview, StaffOperations};
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ListOperations;
use Paymenter\Extensions\Servers\Domains\Admin\Support\NavigationCount;
$createOperation=$new;
$new=static function(string $name,bool $paid=true,bool $setup=true,string $action='register',int $term=1)use($createOperation){
    return $createOperation(reservedFixtureName($name),$paid,$setup,$action,$term);
};
$binding=$bindingFor(0);

// Sanitized configured-nameserver refusal captured by the separate TEST probe on 2026-11-07.
$purchaseRefusal='<interface-response><RRPCode>541</RRPCode><RRPText>Data management policy violation; host ns2.provider.example is subordinate to provider.example, which does not exist yet</RRPText>'
    .'<Contacts><RegistrantEmailAddress>PRIVATE-CONTACT</RegistrantEmailAddress></Contacts><Command>PURCHASE</Command><APIType>API.NET</APIType><Language>eng</Language>'
    .'<ErrCount>1</ErrCount><errors><Err1>Validation error. Failed to create order.</Err1></errors><ResponseCount>1</ResponseCount>'
    .'<responses><response><ResponseNumber>309242</ResponseNumber><ResponseString>Validation error; failed to add; order(s)</ResponseString></response></responses>'
    .'<MinPeriod>1</MinPeriod><MaxPeriod>10</MaxPeriod><Server>TEST</Server><Site>Enom</Site><IsLockable>True</IsLockable><IsRealTimeTLD>True</IsRealTimeTLD>'
    .'<TimeDifference>+00.00</TimeDifference><ExecTime>0.01</ExecTime><Done>true</Done><TrackingKey>synthetic-tracking</TrackingKey>'
    .'<RequestDateTime>11/7/2026 6:42:36 AM</RequestDateTime><debug/></interface-response>';

// Each response starts from the same untouched paid fixture. Only test setup restores its raw operation row.
$negative = $new('saved-response.example.com');
$restore = nativeFixtureCheckpoint();
$refunds=new \Paymenter\Extensions\Servers\Domains\Services\Refunds($clock);
// Error evidence survives the real driver, sealed finish and later recovery without authorizing a replay or credit.
$diagnostics=[];
$badCounts=['missing_errors_count','empty_errors_count','absent_count','incomplete','missing_response','zero_count','invalid_count','padded_errcount','nested_contact_control','contact_list','contact_attributes','contact_text'];
foreach ([...$badCounts,'refusal','contradictory','lost'] as $case) {
    $calls=[];
    $wire=static function($origin,$command,$parameters,$timeout) use (&$calls,$case,$purchaseRefusal): string {
        $calls[]=$command;
        if ($case==='lost') { throw new RuntimeException('PRIVATE-TRANSPORT'); }
        if(in_array($case,['missing_errors_count','empty_errors_count'],true)){
            $reply=preg_replace('#<errors>.*?</errors>#s',$case==='empty_errors_count'?'<errors/>':'',$purchaseRefusal);
            return str_replace('<ErrCount>1</ErrCount>','<ErrCount>'.($case==='empty_errors_count'?'3':'2').'</ErrCount>',$reply);
        }
        if($case==='padded_errcount'){return str_replace('<ErrCount>1</ErrCount>','<ErrCount>01</ErrCount>',$purchaseRefusal);}
        if(str_starts_with($case,'contact_')||$case==='nested_contact_control'){return preg_replace('#<Contacts>.*?</Contacts>#s',match($case){'nested_contact_control'=>'<Contacts><ErrCount>5</ErrCount></Contacts>','contact_list'=>'<Contacts><RegistrantEmailAddress>PRIVATE-ONE</RegistrantEmailAddress><RegistrantEmailAddress>PRIVATE-TWO</RegistrantEmailAddress></Contacts>','contact_attributes'=>'<Contacts id="1"><RegistrantEmailAddress>PRIVATE-CONTACT</RegistrantEmailAddress></Contacts>',default=>'<Contacts>PRIVATE-CONTACT</Contacts>'},$purchaseRefusal);}
        if($case==='absent_count'){return str_replace('<ResponseCount>1</ResponseCount>','',$purchaseRefusal);}
        if($case==='missing_response'){return preg_replace('#<responses>.*?</responses>#s','',$purchaseRefusal);}
        if(in_array($case,['incomplete','zero_count','invalid_count'],true)){
            return str_replace('<ResponseCount>1</ResponseCount>','<ResponseCount>'.match($case){'incomplete'=>'2','zero_count'=>'0',default=>'invalid'}.'</ResponseCount>',$purchaseRefusal);
        }
        if ($case==='contradictory') { return str_replace('</interface-response>','<OrderID>1234</OrderID></interface-response>',$purchaseRefusal); }
        $text='Error 545 - Name server does not exist';
        return '<interface-response><Command>Purchase</Command><ErrCount>1</ErrCount><Done>true</Done><RRPCode>545</RRPCode>'
            .'<errors><Err1>'.$text.'</Err1></errors><debug>PRIVATE-TOKEN</debug>'
            .'</interface-response>';
    };
    $makeEngine($binding,$wire); $op=$negative->fresh(); $money=nativeFinancialSnapshot($op);
    $result=$runRegistration($op);
    if(in_array($case,$badCounts,true)){
        $return=$refunds->creditRejected($result->id);
        echo $case.': '.json_encode(['state'=>$result->state,'return'=>$return,'service'=>App\Models\Service::findOrFail($result->service_id)->status])."\n";
        same(null,$return,'An incomplete refusal envelope cannot authorize a native payment return');
    }
    same(['uncertain','sealed',$case==='lost'?null:'unknown','possibly_sent'],[$result->state,($result->acquisitionAttempt()?->attempt() ?? [])['seal'],$result->acquisitionAttempt()?->reply()['evidence']['execution']['disposition']??null,
        ($result->acquisitionAttempt()?->attempt() ?? [])['send_state']],'Purchase error/lost reply retains uncertain sent authority: '.$case);
    $expected=match($case){'lost'=>null,
        'missing_errors_count','empty_errors_count'=>['code'=>'541','text'=>'Validation error; failed to add; order(s)'],'padded_errcount','nested_contact_control','contact_list','contact_attributes','contact_text','contradictory','absent_count','incomplete','missing_response','zero_count','invalid_count'=>['code'=>'541','text'=>'Validation error. Failed to create order.'],
        default=>['code'=>'545','text'=>'Error 545 - Name server does not exist']};
    $diagnostics[] = [$case, $expected, $result->acquisitionAttempt()?->reply()['evidence']['evidence']['registrarReply'] ?? null];
    same(null,$refunds->creditRejected($result->id),'Ambiguous reply cannot enter the credit path');
    commerceReject(fn()=>\Paymenter\Extensions\Servers\Domains\Services\RefundProof::requireReturnable($result,$result->domain));
    $saved=$result->fresh()->acquisitionAttempt()?->attempt();
    $ciphertext = DB::table(OperationSchema::EVIDENCE)->where(['operation_id' => $result->id, 'kind' => 'reply'])->value('evidence');
    expect(is_string($ciphertext) && !str_contains($ciphertext, 'Name server'), 'Reply is retained inside encrypted attempt storage');
    expect(!str_contains(json_encode($saved),'PRIVATE-')&&!str_contains(json_encode($saved),'owner@example.test'),'No echoed private payload retained');
    expect(!array_key_exists('registration',$saved)&&!array_key_exists('terminal',$saved),'Error is neither completion nor terminal proof');
    $engine->execute($result->id);
    same(['Purchase'],$calls,'No ancillary send or replay for Purchase error: '.$case);
    same($saved,$result->fresh()->acquisitionAttempt()?->attempt(),'Original reply is immutable on later execution');
    same($money,nativeFinancialSnapshot($result),'Error/lost reply does not credit or alter invoice history');
    if(array_key_exists('evidence',$saved)){commerceReject(fn()=>$result->update(['attempt'=>array_replace($saved,['evidence'=>[]])]));}
    $restore();
    echo 'Uncertain Purchase retained: '.$case."\n";
}

$calls=[];
$makeEngine($binding,static function($origin,$command,$parameters,$timeout)use(&$calls,$purchaseRefusal):string{$calls[]=$command;return $purchaseRefusal;});
$op=$new('confirmed-order-refusal.example.com'); $money=$nativeMoney();
$creditBefore=\Paymenter\Extensions\Servers\Domains\Services\PricingRule::minor((string)App\Models\Credit::sum('amount'));
$op->update(['payload' => $op->payload + ['nameservers' => ['ns1.provider.example', 'ns2.provider.example'], 'privacy' => false]]);
$claim = $claims->claim($op->id);
expect($claim !== null, 'Paid registration obtains its original claim');
$origin = $claim[0]->acquisitionWorker;
$deferred = $claims->defer($claim[0]);
same(['queued', 'write_rate_limited', []], [$deferred->state, $deferred->safe_code, $calls], 'Capacity deferral permits retry before any send');
$result=$runRegistration($op);
$attempt = $result->acquisitionAttempt();
$worker = $attempt->facts->token;
same($origin->attemptId, $attempt->originId(), 'Replacement worker retains the funded claim');
expect($origin->claimKey !== $worker->claimKey, 'Replacement worker has a distinct claim key');
echo "Order-creation refusal recorded.\n";
same('rejected',$result->state,'The exact failed-to-create-order envelope follows registration refusal recovery');
same(['rejected','sent'],[$result->acquisitionAttempt()?->reply()['evidence']['execution']['disposition'],$result->acquisitionAttempt()?->reply()['evidence']['execution']['send_state']],
    'A registrar refusal is sent provider proof, never definitely unsent');
same(['Purchase'],$calls,'Definite refusal performs one original Purchase and no ancillary send');
same($money,$nativeMoney(),'Refusal recording preserves native invoice and payment history');
commerceReject(fn()=>\Paymenter\Extensions\Servers\Domains\Services\RefundProof::requireUnsent($result,$result->domain));
// The attempt still has its seal and decision, but an inline copy cannot fill in a missing reply.
DB::beginTransaction();
try {
    DB::table('domains_operations')->where('id', $result->id)->update(['attempt' => Crypt::encryptString(json_encode($result->fresh()->acquisitionAttempt()?->attempt(), JSON_THROW_ON_ERROR))]);
    DB::table(OperationSchema::EVIDENCE)->where(['operation_id' => $result->id, 'kind' => 'reply'])->delete();
    $current = $result->fresh();
    same(null, RefundProof::purchaseReturn($current, $current->domain), 'A retired inline reply cannot authorize a sent return');
} finally { DB::rollBack(); }
foreach (['missing', 'claim_key', 'account_fingerprint', 'operation_key'] as $changed) {
    $foreign = static function (array $proof) use ($changed, $worker): array {
        if ($changed === 'missing') { unset($proof['evidence']['registrationRefusal']); }
        else { $proof['evidence']['registrationRefusal']['record'][$changed] = $changed === 'claim_key' ? $worker->claimKey : 'foreign'; }
        return $proof;
    };
    commerceReject(fn () => $result->fresh()->update(['attempt' => $foreign($result->acquisitionAttempt()?->attempt())]));
    $restoreReply = changeAcquisitionEvidence($result, 'reply', $foreign);
    try {
        $current = $result->fresh();
        same(null, RefundProof::purchaseReturn($current, $current->domain), 'Bound reply refuses '.$changed);
    } finally { $restoreReply(); }
}
require __DIR__.'/Support/owner-pages.php';
$page=$owners->present($result->domain->fresh());
same('credit',$page->refundTo,'Rejected customer page uses the actual return capability');
$expires=\Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::expires($page,null,null);
same(['Not registered','Any refund goes to your account credit.'],[$expires['value']??null,$expires['note']??null],'Rejected registration has a final expiry value and honest return destination');
same(null,\Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::nextInvoice($page,null,null),'Rejected registration predicts no future renewal invoice');
$refunds=new \Paymenter\Extensions\Servers\Domains\Services\Refunds($clock);
$account = Account::where('server_id', $result->server_id)->sole();
ObservationSchema::install();
MoneyWorkSchema::install();
DB::table('domains_observation_queues')->insertOrIgnore(['server_id'=>$account->server_id,'account_fingerprint'=>$account->account_fingerprint]);
$restoreRefusal = nativeFixtureCheckpoint();
$observe = ObservationCandidates::next('refund')[$account->server_id] ?? [];
$retry = $refunds->retryPending($result->id - 1, 1);
$restoreRefusal();
$direct = $refunds->creditRejected($result->id);
$restoreRefusal();
DB::table(MoneyWorkSchema::TABLE)->insert(['server_id'=>$account->server_id,'account_fingerprint'=>$account->account_fingerprint,
    'kind'=>'refund_rejected','subject_id'=>$result->id,'revision'=>1,'turn'=>1]);
$deferred = $refunds->creditRetired($account);
same([false, 0, null, [], true], [in_array($result->id, $observe, true), $retry, $direct, $deferred, $money === $nativeMoney()],
    'Observation selection, refund retry, direct recovery and queued work leave a sent refusal for staff');
$staff = commerceUser();
$role = App\Models\Role::create(['name'=>'Return refused purchases','permissions'=>['admin.domains.view','admin.domains.manage','admin.domains.operations.credit','admin.invoices.update']]);
$staff->update(['role_id'=>$role->id]);
require_once __DIR__.'/Support/staff-panel.php';
staffPanel();
$needsStaff = static function () use ($staff, $result): array {
    NavigationCount::forget('requests');
    $list = Livewire\Livewire::actingAs($staff)->test(ListOperations::class)
        ->filterTable('status', OperationResource::NEEDS_STAFF);
    $list->set('tableDeferredFilters', $list->get('tableFilters'))->call('applyTableFilters');
    return [$list->instance()->getTableRecords()->pluck('id')->contains($result->id), (int) OperationResource::getNavigationBadge()];
};
[$listed, $count] = $needsStaff();
$result->refresh(); $domain = $result->domain;
$ticket = StaffOperationReview::ticket($staff->id, $domain->id, $result->id, 'credit', StaffOperationReview::stamp($result, $domain), $clock);
(new StaffOperations($clock))->run($staff, $domain->id, $result->id, 'credit', $ticket, 'Return the confirmed Enom refusal');
same($result->amount, $result->fresh()->funding['refund']['amount'] ?? null, 'Staff Credit returns the paid line');
[$listedAfter, $countAfter] = $needsStaff();
same([true, false, 1], [$listed, $listedAfter, $count - $countAfter], 'The needs-action list and badge include the sent refusal until Staff Credit returns it');
same($creditBefore+\Paymenter\Extensions\Servers\Domains\Services\PricingRule::minor($result->amount),
    \Paymenter\Extensions\Servers\Domains\Services\PricingRule::minor((string)App\Models\Credit::sum('amount')),'One exact native account credit');
$after=$nativeMoney(); foreach(['invoices','invoice_items','invoice_transactions'] as $table){same($money[$table],$after[$table],'Original invoice history stays unchanged: '.$table);}
same(null,$refunds->creditRejected($result->id),'Repeated recovery cannot credit twice');
$beforeCallback=$result->fresh()->acquisitionAttempt()?->attempt(); $claims->finish($result);
same($beforeCallback,$result->fresh()->acquisitionAttempt()?->attempt(),'A repeated completion callback cannot replace the refusal');
same(null,$refunds->creditRejected($result->id),'Callback retry cannot create another credit');
$engine->execute($result->id);same(['Purchase'],$calls,'Terminal refusal never replays the original Purchase');
same('registration_rejected',$result->domain->fresh()->status,'Existing credit recovery retains the rejected registration');
expect(\Paymenter\Extensions\Servers\Domains\Services\OperationTerminalProof::safe($result->fresh(),$result->domain->fresh()),'Terminal provider proof stays bound to its original holding');
\Paymenter\Extensions\Servers\Domains\Services\DomainReservations::releaseTerminal($result->domain->domain);
same(null,$result->domain->fresh()->reservation_name,'Only completed refusal and credit can release the name');

// Check the terminal outcome before diagnostics, so the old behavior fails on its unresolved paid order.
foreach ($diagnostics as [$case, $expected, $reply]) {
    same($expected, $reply, 'Bounded original Purchase reply retained: '.$case);
}

$nativeSuccessful=true;

echo "Purchase evidence and native refusal returns passed.\n";
