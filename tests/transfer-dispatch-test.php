<?php
// Transfer dispatch: Enom and NameSilo sends, refusals and the price ceiling; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
$fixtureRetainedTransfer = true;
require_once __DIR__.'/Support/reserved-fixtures.php';
require __DIR__.'/Support/transfer-dispatch-fixture.php';
require_once __DIR__.'/Support/fixture-cases.php';
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Data\RequestBudget;
use Paymenter\Extensions\Servers\Domains\Data\RequestContext;
use Paymenter\Extensions\Servers\Domains\Data\RequestOrigin;
use Paymenter\Extensions\Servers\Domains\Money\Returns\RefundProof;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\ProfileAttempt;
use Paymenter\Extensions\Servers\Domains\Operations\Work\BalanceRetries;
use Paymenter\Extensions\Servers\Domains\Operations\WriteHeld;
use Paymenter\Extensions\Servers\Domains\Presentation\StaffTime;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{RequestFacts, RequestNotice};
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;
$cases = [];
// Request gates, provider disposition and transfer codes on each registrar.
$cases['enom'] = static function () use (&$waiting, &$newTransfer, &$dispatch, &$clock, &$job, &$inputs, &$user, &$wake, &$assertTransferGuards, &$assertTransferDispatch, &$balanceRow, &$binding, &$state, &$reader, &$call, &$assertTransferRefused, &$op, &$makeTransfer, &$r, &$engine, &$shape, &$expected, &$send, &$exchange, &$origin, &$command, &$parameters, &$timeout, &$sent, &$i, &$registrar, &$enom, &$tld, &$fixturePorts, &$now, &$name, &$cart, &$item, &$native, &$dom, &$field, &$page, &$choice, &$input, &$values, &$before, &$event, &$params, &$prepareTransfer, &$result, &$dir, &$slot, &$session, &$retail, &$renewal, &$action, &$offers, &$term, &$total, &$endings, &$results, &$label, &$html, &$x, &$node, &$key, &$notice, &$history, &$step, &$said, &$seen, &$n, &$t, &$read, &$path, &$a, &$facts, &$fact, &$mounts, &$clicks, &$calls, &$shown, &$counts, &$text, &$value, &$case, &$entry, &$m, &$li, &$kind, &$d, &$entries, &$e, &$example, &$parsed, &$schema, &$ending, &$query, &$revision, &$costs, &$price): void {
    // An unpaid-input sweep cannot suppress the wake after the customer saves the code.
    \Illuminate\Support\Facades\Queue::fake();
    $waiting=$newTransfer(placeholderComFixtureName('dispatch-code-race-placeholder.com'),0,true,false);
    $dispatch=new \Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeDispatch($clock);
    $job=\Paymenter\Extensions\Servers\Domains\Jobs\RunOperation::class;
    $dispatch->enqueue($waiting->id);\Illuminate\Support\Facades\Queue::assertNotPushed($job);
    $inputs->submitCode(Illuminate\Http\Request::create('/','POST',['transfer_code'=>'SyntheticOnly'])->setUserResolver(fn()=>$user),$waiting->id);
    $dispatch->enqueue($waiting->id);\Illuminate\Support\Facades\Queue::assertPushed($job,fn($wake)=>$wake->operationId===$waiting->id);
    $assertTransferGuards(0);
    $assertTransferDispatch(0);
    $balanceRow=fixtureBalance((int) $binding->serverId);
    same(['100.00','USD',null,'preflight'],[$balanceRow->amount,$balanceRow->currency,$balanceRow->last_error_code,$balanceRow->source],'Successful transfer preflight retains exact account balance');
    same(2,$state->reads,'Transfer performs exactly two fresh preflight reader acquisitions');
    foreach(array_slice($state->readers,-2) as $reader){same(1,count(array_filter($reader->calls,fn($call)=>$call==='balance')),'Each transfer observation reads balance exactly once');}

    $assertTransferRefused(0);
    $state->mode='';
    $op=$newTransfer(placeholderComFixtureName('rdap-unchecked-placeholder.com')); $makeTransfer(); $state->rdapUnknown=true; $r=$engine->execute($op->id);
    same(true,$r->acquisitionAttempt()?->transferAdmission()['rdap_unchecked'],'Explicit unchecked provenance'); same(null,$r->acquisitionAttempt()?->transferAdmission()['base_expiry'],'Missing baseline never inferred');
    // Enom TP_CreateOrder: the documented nested ID and an agreeing top-level ID are retained; disagreeing IDs retain none.
    foreach (['nested'=>'7001','top'=>'7001','agree'=>'7001','conflict'=>null] as $shape=>$expected) {
        $state->mode='ok'; $state->rdapUnknown=false; $state->createShape=$shape; $state->calls=[]; $state->reads=0; $op=$newTransfer(placeholderComFixtureName('shape-'.$shape.'-placeholder.com')); $makeTransfer();
        $r=$engine->execute($op->id); same($expected,$r->acquisitionAttempt()?->reply()['evidence']['evidence']['transferReference']??null,'Transfer order ID read from the '.$shape.' shape');
        same(null,$r->provider_order_id,'Transfer reference never becomes a billing order ID');
    }
    $state->createShape='nested';

    // Native checkout, payment and code entry must carry each registrar's .us choices to its own transfer request.
    require_once __DIR__.'/Support/us-offer.php';
    require_once __DIR__.'/Support/storefront.php';
    storefrontViews();
    $send = $exchange;
    $exchange = static function ($origin, $command, $parameters, $timeout) use ($send, &$sent) {
        $sent[$command] = array_intersect_key($parameters, array_flip(['UseContacts','app_agree','us_nexus','us_purpose','global_cc_us','usnc','usap']));
        return $send($origin, $command, $parameters, $timeout);
    };
    foreach (['enom','namesilo'] as $i=>$registrar) {
        $makeTransfer($i);
        $enom = $registrar === 'enom';
        $sent = [];
        $tld = usOffer($fixturePorts, $binding, $now, 'transfer');
        $name = $registrar.'-placeholder.us';
        $cart = commerceCart($user);
        $item = commerceAdd($cart, $native->product($tld, 'transfer'), $name);
        app('request')->cookies->set('cart', $cart->ulid);
        Illuminate\Support\Once::flush();
        $dom = storefrontDom(view('domains::checkout-contact')->render());
        foreach (['category','purpose','country'] as $field) {
            same(!$enom && $field === 'country' ? 0 : 1, $dom->query("//select[@name='us[$item->id][$field]']")->length,
                'Checkout asks once for each applicable field');
        }
        $page = Livewire\Livewire::actingAs($user)->withCookies(['cart'=>$cart->ulid])->test(App\Livewire\Cart::class)->set('use_credits',false);
        $choice = $enom ? ['category'=>'C31','purpose'=>'P2','country'=>'CA'] : ['category'=>'C21','purpose'=>'P4'];
        $input = static fn ($values) => ['contact'=>commerceOrderContact($user), 'us'=>[$item->id=>$values]];
        $before = App\Models\Invoice::count();
        $page->call('checkout')
            ->assertDispatched('notify', static fn ($event, $params) => $params[0]['type'] === 'error');
        same([], $page->instance()->getErrorBag()->keys(), 'A cart without the form gets no field errors');
        same($before, App\Models\Invoice::count(), 'A cart without registry fields cannot invoice a .us order');
        $page->call('checkout', $input(['category'=>'C99'] + $choice))
            ->assertHasErrors(["us.$item->id.category"])->assertNotDispatched('notify');
        if ($enom) {
            $page->call('checkout', $input(array_diff_key($choice, ['country'=>true])))->assertHasErrors(["us.$item->id.country"]);
        }
        same($before, App\Models\Invoice::count(), 'Invalid .us transfer creates no invoice');
        $page->call('checkout', $input($choice))->assertHasNoErrors();
        $op = Paymenter\Extensions\Servers\Domains\Models\Domain::where('domain',$name)->sole()->operations()->sole();
        $expected = $enom ? ['us_nexus'=>'C31','us_purpose'=>'P2','global_cc_us'=>'CA'] : ['usnc'=>'C21','usap'=>'P4'];
        same($expected, $op->payload['registry'], 'Transfer freezes the selected attributes');
        $prepareTransfer($op);
        $result = $engine->execute($op->id);
        same('pending', $result->state, 'Transfer awaits completion: '.$result->safe_code);
        if ($enom) {
            same(['UseContacts'=>0]+$expected, $sent['TP_CreateOrder'], 'New contacts and .us attributes go together');
        } else {
            same($expected, $sent['contactAdd'], 'The verified profile carries the frozen nexus');
            same($expected, $sent['transferDomain'], 'The transfer uses the same nexus as the profile');
        }
        $makeTransfer($i);
        $tld = appOffer($fixturePorts, $binding, $now, 'transfer');
        $name = $registrar.'-placeholder.app';
        $cart = commerceCart($user);
        commerceAdd($cart, $native->product($tld,'transfer'), $name);
        $sent = [];
        Livewire\Livewire::actingAs($user)->withCookies(['cart'=>$cart->ulid])->test(App\Livewire\Cart::class)
            ->set('use_credits',false)->call('checkout', ['contact'=>commerceOrderContact($user)])->assertHasNoErrors();
        $op = Paymenter\Extensions\Servers\Domains\Models\Domain::where('domain',$name)->sole()->operations()->sole();
        $prepareTransfer($op);
        $result = $engine->execute($op->id);
        same('pending', $result->state, 'HTTPS transfer awaits completion: '.$result->safe_code);
        same($enom ? ['UseContacts'=>0,'app_agree'=>'Yes'] : [], $sent[$enom?'TP_CreateOrder':'transferDomain']??null,
            'Only Enom requests the HTTPS acknowledgement');
    }
    echo "Transfer dispatch, .us registry fields, RDAP provenance and order references passed.\n";
};
$cases['namesilo'] = static function () use (&$assertTransferGuards, &$assertTransferDispatch, &$assertTransferRefused, &$op, &$newTransfer, &$makeTransfer, &$state, &$held, &$engine, &$clock, &$claims, &$sent, &$profile, &$role, &$staff, &$refunds, &$closed, &$claim, &$binding, &$at, &$instant, &$ports, &$due, &$last, &$toDaily, &$name, &$try, &$row, &$policy, &$daily, &$credits, &$late, &$cutoff, &$viewer, &$notice, &$words): void {
    $assertTransferGuards(1);
    $assertTransferDispatch(1);
    $assertTransferRefused(1);
    // A contact read with no reply retries by itself on the read schedule, then sends without staff.
    $op = $newTransfer(placeholderComFixtureName('transfer-contact-read-retry-placeholder.com'), 1);
    $makeTransfer(1); $state->calls = []; $state->mode = ''; $state->contactReadLost = true;
    $held = $engine->execute($op->id); $state->contactReadLost = false;
    same(['held', 'registrar_read_failed', ['step' => 'contact', 'cause' => 'no_reply']],
        [$held->state, $held->safe_code, $held->policy['read_failure'] ?? null], 'A lost contact read holds as a failed check');
    expect(BalanceRetries::pending($held), 'The failed contact read waits on the automatic retry');
    $clock->instant = $clock->now()->modify('+900 seconds');
    expect($claims->readmitBalance($op->id), 'The due retry goes back to the queue with no staff action');
    $makeTransfer(1); $sent = $engine->execute($op->id);
    same('pending', $sent->state, 'The retried transfer is sent');
    same(['contactAdd', 'contactList', 'contactList', 'transferDomain'], $state->calls, 'One contact, read again, then one transfer');
    expect(!isset($sent->policy['staff_actions']), 'No staff action was needed');
    // A saved contact from the original claim still binds an unsent refund after clearing the transfer code.
    $op = $newTransfer(placeholderComFixtureName('transfer-saved-contact-return-placeholder.com'), 1);
    $makeTransfer(1);
    $state->funds = '1.00';
    $held = $engine->execute($op->id);
    same(['held', 'registrar_balance_insufficient'], [$held->state, $held->safe_code], 'The transfer remains unsent and refundable');
    $profile = ProfileAttempt::load($held->id);
    same(['verified', $held->acquisitionAttempt()->claimKey(), OperationClaims::payloadDigest($held)],
        [$profile->state(), $profile->parentClaim, $profile->payloadDigest], 'The durable contact binds the held transfer claim');
    $role = App\Models\Role::create(['name' => 'Transfer returns', 'permissions' => ['admin.domains.manage', 'admin.invoices.update']]);
    $staff = commerceUser();
    $staff->update(['role_id' => $role->id]);
    same(['amount' => $held->amount, 'currency' => 'USD'], $refunds->refundHeld($staff, $held->id, 'customer_cancelled'),
        'The saved contact still allows one exact refund');
    $closed = $held->fresh();
    expect(!array_key_exists('epp', $closed->payload), 'An unsent closure with a saved contact clears the code');
    same($profile->payloadDigest, ProfileAttempt::load($closed->id)->payloadDigest, 'Closure preserves the original contact binding');
    same(null, $refunds->creditRejected($closed->id), 'Replay cannot refund a second time');
    $claim = DB::table('domains_operation_evidence')->where(['operation_id' => $closed->id, 'kind' => 'claim'])
        ->whereIn('attempt_id', DB::table('domains_operation_attempts')->where('ordinal', 1)->whereIn('step_id',
            DB::table('domains_operation_steps')->where(['operation_id' => $closed->id, 'step_type' => 'contact_profile'])->select('id'))->select('id'));
    $binding = json_decode(Illuminate\Support\Facades\Crypt::decryptString($claim->value('evidence')), true);
    $claim->update(['evidence' => Illuminate\Support\Facades\Crypt::encryptString(json_encode([...$binding, 'payload_digest' => str_repeat('0', 64)]))]);
    commerceReject(fn () => RefundProof::requireUnsent($closed, $closed->domain));
    // A transfer on its daily read retry: staff can still cancel it, and the auth code deadline still ends it. Neither later wake sends.
    $at = static function (DateTimeImmutable $instant) use ($clock, $ports): void {
        $clock->instant = $instant; Carbon\Carbon::setTestNow($instant); Carbon\CarbonImmutable::setTestNow($instant); Illuminate\Support\Facades\Cache::flush();
        activeCommerceFacts($instant, $instant->modify('+3 days'), $ports); activeCommerceCostObservations($instant, $instant->modify('+3 days'), $ports);
    };
    $due = static fn ($op) => Paymenter\Extensions\Servers\Domains\Operations\Authority\AcquisitionResult::continuation($op->fresh())?->dueAt;
    // One automatic retry, then the saved count skips to the last quick try; the next failure at $last schedules the daily retry.
    $toDaily = static function (string $name, ?Closure $last = null) use ($newTransfer, $makeTransfer, $state, &$engine, $claims, $clock, $at, $due): Paymenter\Extensions\Servers\Domains\Models\Operation {
        $op = $newTransfer(placeholderComFixtureName($name), 1); $makeTransfer(1); $state->mode = ''; $state->contactReadLost = true;
        $engine->execute($op->id);
        foreach ([0, 1] as $try) {
            if ($try === 1) {
                $row = $op->fresh(); $policy = $row->policy; $policy['read_retries'] = BalanceRetries::READ_LIMIT - 1; $row->policy = $policy;
                DB::table('domains_operations')->where('id', $op->id)->update(['policy' => $row->getAttributes()['policy']]);
            }
            $at($try === 1 && $last ? $last($op) : $clock->now()->setTimestamp($due($op)));
            expect($claims->readmitBalance($op->id), $name.': retry '.($try + 1).' goes back by itself'); $makeTransfer(1); $engine->execute($op->id);
        }
        same(['held', 'registrar_read_failed', $clock->now()->getTimestamp() + BalanceRetries::DAILY_WAIT], [$op->fresh()->state, $op->fresh()->safe_code, $due($op)], $name.': the read retries daily');
        $state->contactReadLost = false; $state->calls = [];
        return $op;
    };
    $daily = $toDaily('transfer-daily-cancel-placeholder.com');
    same(['amount' => $daily->amount, 'currency' => 'USD'], $refunds->refundHeld($staff, $daily->id, 'customer_cancelled'), 'Staff cancel a transfer on its daily read retry');
    $credits = App\Models\Credit::where('user_id', $daily->domain->user_id)->sum('amount');
    $at($clock->now()->modify('+'.BalanceRetries::DAILY_WAIT.' seconds'));
    expect(!$claims->readmitBalance($daily->id), 'The cancelled transfer has no later wake');
    same(['rejected', [], $credits], [$daily->fresh()->state, $state->calls, App\Models\Credit::where('user_id', $daily->domain->user_id)->sum('amount')], 'A cancelled transfer sends nothing and is refunded once');
    // The last quick try fails half a day before the auth code deadline, so its daily wake lands after it.
    $late = $toDaily('transfer-daily-cutoff-placeholder.com', static fn ($op) => TransferInputs::deadline($op->fresh(), $clock->now())->modify('-12 hours'));
    $cutoff = TransferInputs::deadline($late->fresh(), $clock->now())->getTimestamp();
    $viewer = commerceUser(); $viewer->update(['role_id' => App\Models\Role::create(['name' => 'Transfer reads', 'permissions' => [Paymenter\Extensions\Servers\Domains\Staff\Access\Staff::VIEW, 'admin.domains.manage']])->id]);
    Illuminate\Support\Facades\Auth::setUser($viewer); $notice = RequestNotice::for($late->fresh());
    same(null, $notice['next_try'] ?? null, 'No next try is promised past the auth code deadline');
    foreach ([$notice['title'] ?? '', (string) RequestFacts::reason($late->fresh())] as $words) {
        expect(!str_contains($words, StaffTime::at($cutoff)) && !str_contains($words, StaffTime::at($due($late))), 'The detail and the list predict nothing past the deadline');
    }
    $at($clock->now()->setTimestamp($due($late)));
    expect(!$claims->readmitBalance($late->id), 'The wake after the deadline does not readmit the transfer');
    same(['held', 'transfer_setup_review_required', false, []], [$late->fresh()->state, $late->fresh()->safe_code, BalanceRetries::pending($late->fresh()), $state->calls],
        'The deadline ends the daily retry with nothing sent');
    same('refund', RequestNotice::for($late->fresh())['action'] ?? null, 'Cancel and refund is left, not the setup review');
    echo "NameSilo transfer one-use dispatch and uncertainty passed.\n";
};
// Native paid dispatch is needed to prove the hold, absent seal and unchanged invoice, not just an exception.
$cases['ceiling'] = static function () use (&$i, &$registrar, &$case, &$quote, &$refuseAt, &$op, &$newTransfer, &$makeTransfer, &$state, &$read, &$frozen, &$finance, &$r, &$engine, &$writes, &$after, &$calls, &$original, &$fault, &$line, &$saved, &$ctx, &$binding, &$clock, &$fresh, &$held): void {
    foreach (['enom', 'namesilo'] as $i => $registrar) {
        foreach (['first' => ['99.00', 1], 'second' => ['99.00', 2], 'fraction' => ['7.000001', 1],
            'equal' => ['7.0000', null], 'lower' => ['6.99', null]] as $case => [$quote, $refuseAt]) {
            $op = $newTransfer(placeholderComFixtureName('ceiling-'.$registrar.'-'.$case.'-placeholder.com'), $i);
            $makeTransfer($i); $state->calls = []; $state->reads = 0; $state->quote = '7.00';
            $state->during = static function (int $read) use ($state, $quote, $refuseAt): void {
                $state->quote = $refuseAt === null || $read >= $refuseAt ? $quote : '7.00';
            };
            same(['7.0000', '9.10'], [$op->cost['estimated'], $op->amount], 'Paid transfer has frozen cost and issued total');
            $frozen = [$op->amount, $op->cost, $op->policy['checkout_digest'], $op->policy['price']];
            $finance = nativeFinancialSnapshot($op); unset($finance['domain']);
            $r = $engine->execute($op->id);
            $writes = array_values(array_intersect($state->calls, ['TP_CreateOrder', 'transferDomain']));
            if ($refuseAt !== null) {
                same([], $writes, 'Above-ceiling transfer never calls transferIn: '.$registrar.' '.$case);
                same(['held', 'registrar_price_increased', 'absent'], [$r->state, $r->safe_code, ($r->acquisitionAttempt()?->attempt() ?? [])['seal']], 'Same unsent price hold as registration: '.$registrar.' '.$case.' / '.$r->safe_code);
                same($refuseAt, $state->reads, 'Each fresh observation enforces the ceiling');
            } else {
                same([$i === 0 ? 'TP_CreateOrder' : 'transferDomain'], $writes, 'In-ceiling transfer sends once: '.$r->state.' / '.$r->safe_code);
                // A pending acknowledgement keeps the read schedule. NameSilo's equal quote echoes a four-decimal order amount
                // the reply parser cannot trust, so that send is unresolved and staff check it.
                same($i === 0 || $case === 'lower' ? 'pending' : 'uncertain', $r->state, 'Acknowledgement keeps the existing unresolved disposition: '.$registrar.' '.$case);
                same(2, $state->reads, 'In-ceiling transfer passes both observations');
            }
            same($frozen, [$r->amount, $r->cost, $r->policy['checkout_digest'], $r->policy['price']], 'Dispatch preserves frozen operation evidence');
            $after = nativeFinancialSnapshot($r); unset($after['domain']);
            same($finance, $after, 'Dispatch preserves invoice, item, payment, service and credit rows');
            $calls = $state->calls; $engine->execute($op->id); same($calls, $state->calls, 'Held or sent transfer is never replayed');
        }
        $state->during = null; $state->quote = '7.00';
        if ($i !== 0) { continue; }
        // As in registration, the issued total is an independent limit and malformed frozen evidence fails closed.
        $op = $newTransfer(placeholderComFixtureName('ceiling-'.$registrar.'-evidence-placeholder.com'), $i); $makeTransfer($i);
        $original = clone $op;
        foreach (['total', 'missing', 'currency', 'unit', 'invalid'] as $fault) {
            $op = clone $original;
            if ($fault === 'total') { $line = clone $op->item; $line->price = '6.99'; $op->setRelation('item', $line); }
            else { $saved = $op->cost; match ($fault) {
                'missing' => $saved['estimated'] = null, 'currency' => $saved['currency'] = 'EUR',
                'unit' => $saved['unit'] = 'year', 'invalid' => $saved['estimated'] = 'invalid',
            }; $op->cost = $saved; }
            $ctx = new RequestContext($binding, RequestOrigin::Background, $clock->now()->modify('+60 seconds'), new RequestBudget(12), $clock);
            try { $fresh->inspect($op, $op->domain, $ctx); throw new LogicException('Invalid frozen transfer authority accepted: '.$fault); }
            catch (WriteHeld $held) { same($fault === 'total' ? 'registrar_price_increased' : 'registrar_price_missing', $held->reason, 'Registration refusal reused: '.$fault); }
        }
    }
    echo "Transfer fresh quotes respect both frozen spending limits before dispatch.\n";
};
nativeFixtureCases($cases, compact('state', 'clock'));
$nativeSuccessful = true;
