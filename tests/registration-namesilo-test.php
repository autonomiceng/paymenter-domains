<?php
// Synthetic NameSilo registration, profile and profile proof cases; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/stored-waits.php';
require __DIR__.'/Support/namesilo-registration-base.php';
require_once __DIR__.'/Support/fixture-cases.php';
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\ReadLimiter;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Jobs\RunOperation;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Money\Returns\{RefundCandidates, Refunds};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionAttempt, OperationAttempts, ProfileAttempt};
use Paymenter\Extensions\Servers\Domains\Registrars\{Accounts\AccountReadBudget, Enom, NameSilo};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\PriceHoldRetries;
use Paymenter\Extensions\Servers\Domains\Staff\Release\HeldRelease;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{StaffOperationReview, StaffOperations};
// One paid, still unsent NameSilo TEST order is bought before the checkpoint; each case sends it through the fixed
// OTE batch route with one synthetic reply mode for profile proof, purchase, readback and follow-up. The reset
// restores rows, the fake port and the clock, so every case starts from the same paid order.
// The NameSilo checkout dates its native invoice by Carbon: pin Carbon to the fixture clock, as the Enom checkout does.
Carbon\Carbon::setTestNow($clock->now()); Carbon\CarbonImmutable::setTestNow($clock->now());
$pinned = [$clock->now(), Carbon\Carbon::getTestNow(), Carbon\CarbonImmutable::getTestNow()];
$pin = static function () use ($clock, $pinned): void { [$clock->instant, $native, $immutable] = $pinned; Carbon\Carbon::setTestNow($native); Carbon\CarbonImmutable::setTestNow($immutable); };
$nameSiloModes = ['300', '301', '302', 'public', 'missingprivacy', 'amount', 'badns', 'mismatch',
    'remove', 'stillon', 'badexpiry', 'rereadfail', 'lost', 'unknown',
    'default', 'wrongcontact', 'authoritydrift', 'hyphenphone', 'wrongphone', 'missingphone'];
$paid = $nsNew(placeholderComFixtureName('ns-registration-placeholder.com'));
StoredWait::paidUnclaimed($paid)->check('The shared order is paid and has no attempt yet');same(null,$paid->acquisitionAttempt()?->attempt(),'The shared order is paid and has no attempt yet');
$paid = $paid->id;
// One table for both registrars: the kind of refusal alone decides the payment, the order and the retry.
activeFixtureSeller($fixturePorts,'com',(int)\Paymenter\Extensions\Servers\Domains\Models\SalesPolicy::where('tld','com')->value('revision'), $tlds[0]->server_id, true, true);
$staff = commerceUser(); $staff->update(['role_id' => App\Models\Role::create(['name' => 'Release', 'permissions' => ['admin.domains.view', 'admin.domains.manage', 'admin.domains.fund', 'admin.invoices.update', 'admin.domains.operations.release', 'admin.domains.operations.refund']])->id]);
$orders = ['enom' => [$bindingFor(0), $new(placeholderComFixtureName('enom-registration-placeholder.com'))->id], 'namesilo' => [$binding, $paid]];
require __DIR__.'/Support/registration-refusal-reply.php';
$enomError = static fn (string $code, string $text): string => '<interface-response><Command>Purchase</Command><ErrCount>1</ErrCount><Done>true</Done><RRPCode>'.$code.'</RRPCode><errors><Err1>'.$text.'</Err1></errors></interface-response>';
$nameSiloCodes = static fn (int ...$codes): array => array_map(static fn (int $code): string => $codeReply('registerDomain', $code), $codes);
$refusals = [
    'order' => ['enom' => [$purchaseRefusal], 'namesilo' => $nameSiloCodes(114, 263, 267)],
    'account' => ['enom' => [$accountRefusal('Purchase'), $enomError('500', 'Bad User name or Password')], 'namesilo' => $nameSiloCodes(...range(109, 113), ...[116, 117, 118, 120])],
    'funds' => ['namesilo' => $nameSiloCodes(119, 119)],
    'no_answer' => ['enom' => ['', null], 'namesilo' => ['', null]],
    // No reply that Enom sends for low funds is recorded, and a sign-in error beside an order contradicts itself.
    'unknown' => ['enom' => [$enomError('545', 'Error 545 - Name server does not exist'), $enomError('500', 'Insufficient funds'),
        str_replace('<errors>', '<OrderID>123</OrderID><errors>', $enomError('500', 'Bad User name or Password'))],
        'namesilo' => $nameSiloCodes(...range(101, 108), ...[115, 262])],
];
// The purchase switch guards only what runs inside: the fixture engine sends through its own transport.
$on = static function (Closure $work): mixed {
    config(['domains.enom_identity.environment' => 'test', 'domains.enom_catalogue.enabled' => true, 'domains.enom_writes.registration' => true]);
    try { return $work(); } finally { config(['domains.enom_writes.registration' => false]); }
};
$wait = static function (int $seconds) use ($clock): void {
    $clock->instant = $clock->now()->modify('+'.$seconds.' seconds'); Carbon\Carbon::setTestNow($clock->now()); Carbon\CarbonImmutable::setTestNow($clock->now());
};
foreach ($refusals as $kind => $registrars) { foreach ($registrars as $registrar => $replies) { foreach ($replies as $index => $body) {
    $cases['refused '.$kind.' '.$registrar.' '.$index] = static function () use ($pin, $registration, $makeEngine, $orders, $registrar, $kind, $index, $body, $exchange, $runRegistration, $clock, $user, $on, $wait, $staff, $releaseTwice, $cancelAndRefund, &$engine): void {
        $pin(); [$account, $id] = $orders[$registrar]; $sends = 0; $fixed = false;
        $makeEngine($account, static function ($origin, $command, $parameters, $timeout) use ($exchange, $body, &$sends, &$fixed): string {
            if (!in_array($command, ['Purchase', 'registerDomain'], true)) { return $exchange($origin, $command, $parameters, $timeout); }
            $sends++;
            return $fixed ? $exchange($origin, $command, $parameters, $timeout) : $body ?? throw new RuntimeException('Synthetic lost reply');
        });
        $credit = static fn () => PricingRule::minor((string) App\Models\Credit::where('user_id', $user->id)->sum('amount'));
        $before = $credit();
        $result = $runRegistration(Operation::findOrFail($id));
        $refunds = new Refunds($clock); $refunds->retryPending(); $refunds->retryPending();
        checkedAttempt([1], static fn () => $engine->execute($id), static function () use (&$sends): array { return [$sends]; }, 'An answered order is never sent again');
        $result->refresh(); $returned = $kind === 'order'; $ours = in_array($kind, ['account', 'funds'], true);
        same($returned ? ['rejected', 'registration_rejected', PricingRule::minor($result->amount), 1] : [$ours ? 'held' : 'uncertain', 'registration_pending', 0, 1],
            [$result->state, $result->domain->status, $credit() - $before, $sends], 'Only a refused order returns the payment, once, and nothing is sent again');
        same('paid', App\Models\Invoice::findOrFail($result->invoice_id)->status, 'The invoice stays paid');
        same(false, RefundCandidates::waitsForStaff($result), 'A returned payment needs no Staff Credit, and a waiting order offers none yet');
        same($body === null ? null : $kind, $result->acquisitionAttempt()->reply()['evidence']['evidence']['registrationRefusal']['record']['kind'] ?? null, 'The driver sorts its own reply');
        Illuminate\Support\Facades\Auth::setUser($staff);
        same($ours, $on(static fn () => HeldRelease::offered($result, $clock->now())), 'Staff can release only an order the registrar proved it did not place');
        if ($ours && $index === 1) { same(['rejected', PricingRule::minor($result->amount), 1], [...$cancelAndRefund($staff, $result, $clock), $sends], 'Cancel and refund returns the payment once'); }
        if (!$ours || $index > 0) { return; }
        // Staff fixed the account. Release pressed twice, and two workers, still buy the domain once.
        $fixed = true; same([true, false], $on(static fn () => $releaseTwice($staff, $result, $clock)), 'The second press changes nothing');
        same(['queued', 1], [Operation::findOrFail($id)->state, $sends], 'Release only puts the order back in line');
        $wait(61);
        foreach ([1, 2] as $worker) { checkedAttempt([2], static fn () => $engine->execute($id), static function () use (&$sends): array { return [$sends]; }, 'One worker sends the released order, the next adds nothing'); }
        same([2, 2], [$sends, OperationAttempts::sealedCount($id, AcquisitionAttempt::key('register'))], 'The release is one new send with its own attempt');
        expect(in_array(Operation::findOrFail($id)->state, ['pending', 'uncertain'], true), 'The accepted order waits for its proof');
        same('paid', App\Models\Invoice::findOrFail($result->invoice_id)->status, 'The payment stays with its order');
    };
} } }
/** The shared paid order at one registrar, whose purchase reply is always lost. */
$lost = static function (string $registrar, int &$sends) use ($pin, $registration, $makeEngine, $orders, $exchange, $clock, $fixturePorts): int {
    $pin(); [$account, $id] = $orders[$registrar]; $registration->calls = [];
    activeCommerceFacts($clock->now(), $clock->now()->modify('+30 days'), $fixturePorts);
    $makeEngine($account, static function ($origin, $command, $parameters, $timeout) use ($exchange, &$sends): string {
        if (!in_array($command, ['Purchase', 'registerDomain'], true)) { return $exchange($origin, $command, $parameters, $timeout); }
        $sends++; throw new RuntimeException('Synthetic lost reply');
    });
    return $id;
};
// The registrar's own drivers, whose wire no case may reach.
$drivers = ['enom' => static fn ($b, $uid) => new Enom\Driver(new Enom\ReadAdapter($b, $uid, 'synthetic', new class implements Enom\Api\Transport {
    public function send($env, $command, $parameters, $uid, $token, $timeoutMs): string { throw new LogicException('Unexpected send'); }
}), ['com']), 'namesilo' => static fn ($b) => new NameSilo\Driver(new NameSilo\Client($b, 'synthetic', new class implements NameSilo\Api\DeadlineTransport {
    public function send($env, $origin, $request, $key): NameSilo\Api\TransportResponse { throw new LogicException('Unexpected send'); }
    public function sendWithin($env, $origin, $request, $key, $timeoutMs): NameSilo\Api\TransportResponse { throw new LogicException('Unexpected send'); }
}))];
// A database error before the send is no answer about the order: nothing is held or sent, and the next worker sends it once.
$broken = [];
DB::listen(static function ($query) use (&$broken): void {
    if ($broken === [] || array_diff($broken, array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'function')) !== []) { return; }
    $broken = []; throw new QueryException('sqlite', $query->sql, [], new PDOException('Synthetic lock timeout'));
});
foreach (['enom claim' => ['claim', 'validate'], 'enom seal' => ['seal', 'validate'], 'namesilo account' => ['guardPurchase'],
    'namesilo claim' => ['claim', 'validate'], 'namesilo seal' => ['seal', 'validate'], 'enom read' => ['acquire', 'availability'], 'namesilo read' => ['acquire', 'availability']] as $case => $step) {
    $cases['database error '.$case] = static function () use ($lost, $case, $step, $on, $wait, $runRegistration, $registration, $drivers, $clock, &$broken, &$engine): void {
        $sends = 0; $id = $lost(explode(' ', $case)[0], $sends); $broken = $step;
        $run = static fn () => $runRegistration(Operation::findOrFail($id));
        if ($step[0] === 'acquire') { $registration->driver = $drivers[explode(' ', $case)[0]]; app()->instance(Runtime::class, new Runtime); app()->instance(ReadLimiter::class, new AccountReadBudget($clock)); }
        try { $step[0] === 'claim' ? $on($run) : $run(); $thrown = null; } catch (Throwable $error) { $thrown = $error::class; }
        finally { $registration->driver = null; app()->offsetUnset(Runtime::class); app()->offsetUnset(ReadLimiter::class); }
        $op = Operation::findOrFail($id);
        same([QueryException::class, false, null, 0], [$thrown, $op->state === 'held', $op->safe_code, $sends], 'The error neither holds nor sends the order');
        $wait(RunOperation::LEASE_SECONDS + 1);
        checkedAttempt(['uncertain', 1], static fn () => $engine->execute($id), static function (Operation $op) use (&$sends): array { return [$op->state, $sends]; }, 'The next worker sends the order once');
    };
}
// A price rise found before the send: three spaced tries, then staff Release, and one purchase once the price fits again.
foreach (array_keys($orders) as $registrar) {
    $cases['price rise '.$registrar] = static function () use ($lost, $registration, $registrar, $on, $wait, $runRegistration, $clock, $staff, &$engine): void {
        $sends = 0; $id = $lost($registrar, $sends); $registration->quote = '6.01';
        $retry = static fn (): bool => $on(static fn () => PriceHoldRetries::readmit($id, $clock));
        $held = static function (Operation $op) use (&$sends): array { return [$op->state, $op->safe_code, $sends]; };
        $rise = ['held', 'registrar_price_increased', 0];
        same($rise, $held($runRegistration(Operation::findOrFail($id))), 'A higher price holds the paid order unsent');
        foreach ([900, 3600, 21600] as $seconds) {
            $wait($seconds - 1); same(false, $retry(), 'A try waits its turn');
            $wait(1); same(true, $retry(), 'The order goes again by itself');
            checkedAttempt($rise, static fn () => $engine->execute($id), $held, 'The same higher price holds it again');
        }
        $wait(21600); same(false, $retry(), 'After three tries it waits for staff');
        $op = Operation::findOrFail($id); $registration->quote = null;
        Illuminate\Support\Facades\Auth::setUser($staff);
        same(true, $on(static fn () => HeldRelease::offered($op, $clock->now())), 'Staff can release it');
        $ticket = StaffOperationReview::ticket($staff->id, $op->domain_id, $id, 'release', StaffOperationReview::stamp($op, $op->domain), $clock);
        checkedAttempt(['queued', 0], static fn () => $on(static fn () => (new StaffOperations($clock))->run($staff, $op->domain_id, $id, 'release', $ticket, 'Synthetic price review')),
            static function () use ($id, &$sends): array { return [Operation::findOrFail($id)->state, $sends]; }, 'Release only puts the order back in line');
        checkedAttempt(['uncertain', 1], static fn () => $engine->execute($id), static function (Operation $op) use (&$sends): array { return [$op->state, $sends]; }, 'Once the price fits, the released order is sent once');
        same('paid', App\Models\Invoice::findOrFail($op->invoice_id)->status, 'The payment stays with its order');
    };
}
foreach ($nameSiloModes as $mode) {
    $cases[$mode] = static function () use ($mode, $pin, $registration, $makeEngine, $binding, $exchange, $runRegistration, $paid, $assertRetained, $ownerNameservers, $clock, $user, &$engine, &$profiles): void {
        $pin();
        $registration->mode = $mode; $registration->calls = []; $makeEngine($binding, $exchange);
        $result = $runRegistration(Paymenter\Extensions\Servers\Domains\Models\Operation::findOrFail($paid));
        if (in_array($mode, ['default', 'wrongcontact', 'authoritydrift', 'wrongphone', 'missingphone'], true)) {
            if ($mode === 'authoritydrift') {
                same('created', ProfileAttempt::load($result->id)->state(), 'Policy drift prevents verifying the saved contact');
            }
            same('held', $result->state, 'Invalid profile proof holds'); same('absent', ($result->acquisitionAttempt()?->attempt() ?? [])['seal'], 'No purchase seal on invalid proof');
            same(['contactAdd', 'contactList'], $registration->calls, 'Default/mismatched profile never reaches purchase'); return;
        }
        if ($mode === 'unknown') {
            same('uncertain', $result->state, 'Unknown purchase stays unresolved');
            same(['contactAdd', 'contactList', 'registerDomain'], $registration->calls, 'No follow-up/retry after unknown');
        } else {
            $corrections = match ($mode) { 'public', 'missingprivacy' => ['privacy'], '301' => ['nameservers'], '302' => ['contacts'], 'badns', 'mismatch' => ['nameservers'], 'stillon' => ['auto_renew'],
                'lost' => ['auto_renew', 'nameservers', 'contacts', 'privacy'], default => [] };
            if (in_array($mode, ['badexpiry', 'rereadfail'], true)) { $corrections = ['auto_renew', 'nameservers', 'contacts', 'privacy']; }
            $assertRetained($result, $corrections);
            $fact = $result->domain->fresh()->observation['nameservers'] ?? null;
            if ($mode === '300') {
                same(['ns2.provider.example', 'ns1.provider.example'], $fact['nameservers'] ?? null, 'NameSilo domain-info values are stored as observed');
                same('observed', $fact['state'] ?? null, 'NameSilo provenance is explicit');
                same(['ns2.provider.example', 'ns1.provider.example'], $ownerNameservers($result), 'NameSilo registration nameservers reach the owner detail page');
            } elseif ($mode === 'badns') {
                same(['ns1.provider.example', 'ns2.provider.example'], $fact['nameservers'] ?? null, 'Submitted values are retained when domain-info nameservers are malformed');
                same('requested', $fact['state'] ?? null, 'Malformed readback does not confirm submitted values');
            } elseif ($mode === 'mismatch') {
                same(['ns3.provider.example', 'ns1.provider.example'], $fact['nameservers'] ?? null, 'Mismatched domain-info values remain observed');
                same('observed', $fact['state'] ?? null, 'Mismatch does not become a requested value');
            } elseif (in_array($mode, ['badexpiry', 'rereadfail'], true)) {
                same(['ns2.provider.example', 'ns1.provider.example'], $fact['nameservers'] ?? null, 'Valid first domain-info nameservers survive unrelated readback errors');
                same('observed', $fact['state'] ?? null, 'First domain-info nameservers retain observed provenance');
            }
            same(null, ($result->acquisitionAttempt()?->attempt() ?? [])['registration']['order_reference'], 'No fabricated NameSilo order ID');
            same($mode === 'amount' ? null : '99.00', $result->acquisitionAttempt()?->reply()['evidence']['charge']['amount'] ?? null, 'Charge observation retained without accepting actual cost');
            same('6.00', $result->acquisitionAttempt()?->authorizedCost()['amount'], 'No retail cost floor at dispatch');
        }
        if (in_array($mode, ['remove', 'stillon'], true)) {
            same(['contactAdd', 'contactList', 'registerDomain', 'getDomainInfo', 'removeAutoRenewal', 'getDomainInfo'], $registration->calls, 'Removal followed by fresh readback');
        }
        $nativeBeforeReplay = nativeFinancialSnapshot($result);
        $before = $registration->calls; $engine->execute($result->id); same($before, $registration->calls, 'No replay/refund/fallback');
        same($nativeBeforeReplay, nativeFinancialSnapshot($result), 'Replay preserves native/financial state');
        expect($profiles->hasProof($result), 'Exact proof retained for current payload');
        $foreign = clone $result; $foreign->account_fingerprint = str_repeat('f', 64); expect(!$profiles->hasProof($foreign), 'Proof account isolated');
        $changed = clone $result; $changed->payload = $result->payload + ['changed' => true]; expect(!$profiles->hasProof($changed), 'Proof payload isolated');
        $otherOwner = clone $result; $otherDomain = clone $result->domain; $otherDomain->user_id = $user->id + 999; $otherOwner->setRelation('domain', $otherDomain);
        expect(!$profiles->hasProof($otherOwner), 'Proof owner isolated');
        $clock->instant = $clock->now()->modify('+121 seconds'); expect(!$profiles->hasProof($result), 'Stale profile proof refuses'); $clock->instant = $clock->now()->modify('-121 seconds');
    };
}
nativeFixtureCases($cases, compact('clock', 'registration', 'binding', 'claims', 'preflight', 'writer', 'bindings', 'user'));
echo "NameSilo registration cases passed\n";
$nativeSuccessful = true;
