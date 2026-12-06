<?php
// Synthetic post-seal guard regressions; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/reserved-fixtures.php';
require_once __DIR__.'/Support/acquisition-evidence-fixture.php';
require __DIR__.'/Support/write-fixture.php';
require_once __DIR__.'/Support/fixture-cases.php';
use App\Models\InvoiceTransaction;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Services\WriteAcceptance;
// Each case changes one current authority or saved evidence fact after the seal, just before the Enom bridge
// would send, on its own paid operation from the one prepared write fixture. The reset restores rows and fakes.
$pinned = [$clock->now(), Carbon\Carbon::getTestNow(), Carbon\CarbonImmutable::getTestNow()];
$pin = static function () use ($clock, $pinned): void { [$clock->instant, $native, $immutable] = $pinned; Carbon\Carbon::setTestNow($native); Carbon\CarbonImmutable::setTestNow($immutable); };
$boundaryCases = ['funding', 'seal-reference', 'owner', 'generation', 'reservation', 'pause', 'peer', 'acceptance', 'lease',
    'context', 'budget', 'reference', 'charge', 'cost', 'policy', 'candidates', 'refund'];
foreach ($boundaryCases as $change) {
    $cases[$change] = static function () use ($change, $new, $pin, $build, $enomBinding, $dispatch, $transport, $bindings, $clock, $fixturePorts, $fixtureClock, &$engine): void {
        $pin();
        $op = $new(placeholderComFixtureName('boundary-'.$change.'-placeholder.com'));
        $beforeClock = $clock->instant;
        $build($enomBinding, $op);
        $changedSeal = false;
        $dispatch->before = static function ($admitted, $context) use ($change, $op, $bindings, $enomBinding, $clock, $fixturePorts, $fixtureClock, &$changedSeal) {
            $domain = $op->domain;
            match ($change) {
                'funding' => InvoiceTransaction::create(['invoice_id' => $op->invoice_id, 'amount' => '-0.01', 'fee' => '0.00', 'status' => 'succeeded']),
                'seal-reference' => changeAcquisitionEvidence($op->fresh(), 'admission', static function (array $facts) use ($op, &$changedSeal): array {
                    $attempt = $op->fresh()->acquisitionAttempt();
                    $funding = $attempt?->claimFunding();
                    $changedSeal = is_string($facts['funding_reference']['proof_digest'] ?? null)
                        && $funding !== null && $attempt->sealFunding() === $funding;
                    $facts['funding_reference']['proof_digest'] = str_repeat('0', 64);
                    return $facts;
                }),
                'owner' => DB::table('services')->where('id', $op->service_id)->update(['user_id' => 99999]),
                'generation' => DB::table('domains_domains')->where('id', $domain->id)->update(['authority_generation' => 2]),
                'reservation' => DB::table('domains_domains')->where('id', $domain->id)->update(['reservation_name' => null]),
                'pause' => $bindings->setProcessing($op->server_id, false),
                'peer' => DB::table('domains_operations')->insert(['operation_key' => 'peer-'.$op->id, 'domain_id' => $domain->id, 'service_id' => $op->service_id,
                    'server_id' => $op->server_id, 'registrar_key' => 'enom', 'account_fingerprint' => $op->account_fingerprint, 'authority_generation' => 1, 'action' => 'contacts', 'state' => 'uncertain']),
                'acceptance' => fixtureObserveOfferFacts($fixturePorts,$fixtureClock,$enomBinding, []),
                'lease' => $clock->instant = $op->fresh()->lease_expires_at->toDateTimeImmutable(),
                'reference', 'charge', 'candidates' => (static function () use ($change, $op) {
                    $current = $op->fresh(); $key = ['reference' => 'provider_reference', 'charge' => 'charge', 'candidates' => 'order_candidates'][$change];
                    $current->update(['attempt' => [...$current->acquisitionAttempt()?->attempt(), $key => null]]);
                })(),
                'refund' => (static function () use ($op) { $current = $op->fresh(); $current->update(['funding' => [...$current->funding, 'refund' => null]]); })(),
                'cost' => (static function () use ($op) { $current = $op->fresh(); $current->update(['cost' => [...$current->cost, 'actual' => null]]); })(),
                'policy' => (static function () use ($op) { $current = $op->fresh(); $current->update(['policy' => [...$current->policy, 'dispatch_attempted_at' => null]]); })(),
                'context' => null, // exact identity refusal below
                'budget' => (static function () use ($context) { while ($context->budget->remaining()) { $context->claimRead($context->binding); } })(),
            };
        };
        if ($change === 'context') { $dispatch->before = static function ($admitted, $context) use (&$engine) {
            commerceReject(fn () => $engine->consume($admitted, clone $context, new WriteAcceptance($admitted->binding, catalogue: $GLOBALS['caps'] ?? null)));
            throw new RuntimeException('Refuse wrong scope');
        }; }
        $before = count($transport->calls); $result = $engine->execute($op->id);
        if ($change === 'seal-reference') {
            same([true, null], [$changedSeal, $result->fresh()->acquisitionAttempt()?->sealFunding()],
                'Changing the digest invalidates a previously valid funding reference');
        }
        same($before, count($transport->calls), 'Post-seal '.$change.' refuses transport');
        $reply = $result->acquisitionAttempt()?->reply()['evidence'] ?? [];
        if ($change === 'budget') {
            same('uncertain', $result->state, 'Exhaustion after grant consumption retains uncertainty');
            expect(array_key_exists('execution', $reply) && $reply['execution'] === null, 'No registrar outcome is recorded');
        } else {
            same(['held', 'acquisition_definitely_unsent'], [$result->state, $result->safe_code], 'Refusal with an unconsumed grant holds');
            same('definitely_unsent', $reply['execution']['send_state'] ?? null, 'The reply records the local unsent proof');
        }
        if ($change === 'pause') { $bindings->setProcessing($op->server_id, true, syntheticActivation()); }
        if ($change === 'acceptance') { fixtureObserveOfferFacts($fixturePorts,$fixtureClock,$enomBinding, ['com' => ['register' => [1, 3], 'renew' => [1], 'transfer' => [1], 'registry' => true, 'renewal_safe' => true]]); }
        if ($change === 'lease') { $clock->instant = $beforeClock; }
    };
}
nativeFixtureCases($cases, compact('clock', 'dispatch', 'transport', 'preflight', 'writer', 'claims', 'bindings', 'user', 'enomBinding', 'fixturePorts', 'fixtureClock'));
$nativeSuccessful = true; echo "Sealed bridge current authority, evidence, cost, policy and outcome checks passed.\n";
