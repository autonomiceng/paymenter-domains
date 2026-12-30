<?php
// Enom d1392a8 renewal execute/late-paid parity; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/renewal-execution.php';
use Illuminate\Support\Facades\{Artisan, Cache, DB};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
[$op, $d, $b, $invoice] = $makeRenewal(placeholderComFixtureName('renew-execute-placeholder.com')); [$engine, $writer, $completion] = $compose($b);
// A paid status without succeeded native funds never permits dispatch.
$tx = $invoice->transactions()->sole(); commerceReject(fn () => $tx->update(['amount' => '999.00'])); commerceReject(fn () => $tx->delete());
$oldId = $tx->id; $tx->id += 999; commerceReject(fn () => $tx->delete()); $tx->id = $oldId;
$before = serialize(DB::table('invoices')->get()); $items = serialize(DB::table('invoice_items')->get());
fixtureRules($product->server, ['early_renewal' => false]);
activeFixtureSeller($fixturePorts,'com',(int)\Paymenter\Extensions\Servers\Domains\Models\SalesPolicy::where('tld','com')->value('revision'), $tlds[1]->server_id, true, true);
$tlds[0]->update(tldColumns(['enabled' => false, 'renew_enabled' => false],$tlds[0]));
// A database error reading registrar settings reaches the caller as an error, never a renewal refusal or hold.
$broken = 1; DB::listen(static function ($query) use (&$broken): void {
    if ($broken < 1 || !collect(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS))->contains(fn ($f) => ($f['function'] ?? '') === 'configuration' && str_ends_with($f['class'] ?? '', 'AccountBindings'))) { return; }
    $broken--; $cause = new PDOException('Synthetic connection loss'); $cause->errorInfo = ['HY000', 2006, 'Synthetic'];
    throw new Illuminate\Database\QueryException('sqlite', $query->sql, [], $cause);
});
$stateBefore = $op->fresh()->state; $codeBefore = $op->fresh()->safe_code;
try { $engine->run($op->id, $writer); $thrown = null; } catch (Throwable $error) { $thrown = $error; }
same([Illuminate\Database\QueryException::class, $stateBefore, $codeBefore, 0], [$thrown === null ? null : $thrown::class, $op->fresh()->state, $op->fresh()->safe_code, $state->writes], 'A settings read database error is an error, not a refusal');
// Two deadlocks in the locked capture change nothing and leave the renewal runnable.
$stateBefore = $op->fresh()->state; $fails = 2;
DB::listen(static function ($query) use (&$fails): void {
    if ($fails < 1 || DB::transactionLevel() !== 1) { return; } $fails--;
    $cause = new PDOException('Synthetic deadlock'); $cause->errorInfo = ['40001', 1213, 'Synthetic'];
    throw new Illuminate\Database\QueryException('sqlite', $query->sql, [], $cause);
});
same([$stateBefore, 0, 0], [$engine->run($op->id, $writer)->state, $fails, $state->writes], 'Contention twice in capture changes nothing');
expect(\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeCandidates::handler($op->fresh(),$clock->now(),true)!==null,'The renewal remains runnable');
same('pending', $engine->run($op->id, $writer)->state, 'Late paid obligation survives preferences, seller, sales flags and stale retail');
same(1, $state->writes, 'One renewal write'); same(12, count($state->calls), 'Initial and final full read sequences, single reservation');
same('2027-10-18', $d->fresh()->provider_expires_at->format('Y-m-d'), 'Acknowledgement cannot advance expiry');
same(null, $d->service->fresh()->expires_at, 'Native expiry stays null');
$nativeBeforeReplay = nativeFinancialSnapshot($op);
$engine->run($op->id, $writer); same(1, $state->writes, 'No replay after acknowledgement');
same($nativeBeforeReplay, nativeFinancialSnapshot($op), 'Replay preserves native/financial state');
$state->expiry = '2028-10-18T00:00:00Z'; $state->after = '2028-10-17T23:59:59Z';
$state->orderExpiry = '2028-10-18T00:00:01Z'; $state->charge = '8.00';
// A database error inside the completion capture rolls it back and reaches the caller; no earlier write commits.
$broken = 1; $rowBefore = $op->fresh()->only(['state', 'safe_code', 'policy']);
try { $completion->run($op->id); $thrown = null; } catch (Throwable $error) { $thrown = $error; }
same([Illuminate\Database\QueryException::class, $rowBefore], [$thrown === null ? null : $thrown::class, $op->fresh()->only(['state', 'safe_code', 'policy'])], 'A completion read database error changes nothing');
same('succeeded', $completion->run($op->id)->state, 'Unique original charge plus full term completes');
same('2028-10-18', $d->fresh()->provider_expires_at->format('Y-m-d'), 'Confirmed provider expiry stored');
same($op->operation_key, $d->fresh()->renewal_policy['billing_anchor']['operation_key'], 'Latest completed renewal anchor advances');
same(null, $d->service->fresh()->expires_at, 'Completion preserves null native expiry');
same($before, serialize(DB::table('invoices')->get()), 'Renewal execution never rewrites debt'); same($items, serialize(DB::table('invoice_items')->get()), 'Issued line unchanged');
$nativeBeforeReplay = nativeFinancialSnapshot($op);
$completion->run($op->id); same(1, $state->writes, 'Completion idempotent');
same($nativeBeforeReplay, nativeFinancialSnapshot($op), 'Replay preserves native/financial state');
// Subsequent cycle accepts original registration plus completed renewal history.
$clock->instant = new DateTimeImmutable('2028-09-27T12:00:00Z');
fixtureRules($product->server, ['early_renewal' => true]);
activeCommerceFacts($clock->now(),$clock->now()->modify('+30 days'),$ports);$observeRenewalCost($b);
$bill2 = $billing->invoice($d->id, $user); $op2 = Operation::where('invoice_id', $bill2->id)->sole();
same('2028-10-18', $op2->base_expires_at->format('Y-m-d'), 'Next debt uses renewed anchor');
App\Helpers\ExtensionHelper::addProcessingPayment($bill2, null, $op2->amount, '0.00', 'renewal-callback');
$pending = $bill2->transactions()->sole(); $pending->update(['fee'=>'0.10']); commerceReject(fn () => $pending->update(['amount'=>'999.00','status'=>'succeeded']));
App\Helpers\ExtensionHelper::addPayment($bill2, null, $op2->amount, '0.00', 'renewal-callback');
App\Helpers\ExtensionHelper::addPayment($bill2, null, $op2->amount, '0.20', 'renewal-callback');
$settled = nativeFinancialSnapshot($op2);
commerceReject(fn () => App\Helpers\ExtensionHelper::addFailedPayment($bill2, null, '1.00', '0.50', 'renewal-callback'));
same(0, Artisan::call('app:cron-job'), 'Daily cron runs after a delayed payment failure');
same($settled, nativeFinancialSnapshot($op2), 'A late failure and cron preserve the funded renewal and its price');
same(1,$bill2->transactions()->count(),'Repeated gateway callback retains one signed credit');
same('paid', $bill2->fresh()->status, 'Native processing callback settles the full invoice');
unset($state->orderExpiry);
$state->expiry = '10/18/2028 5:00:00 AM'; $state->day = '10/18/2028'; $state->after = '2029-10-18'; $state->order = '9003'; $state->orderYear = '2028';
$clock->instant = new DateTimeImmutable('2028-10-18T11:59:00Z'); Cache::flush();
same('pending', $engine->run($op2->id, $writer)->state, 'Second renewal executes from latest completed anchor');
$state->expiry = '2029-10-18'; same('succeeded', $completion->run($op2->id)->state, 'Second renewal completes');
$engine->run($op2->id, $writer);
same(2, $state->writes, 'Exactly one order for each paid renewal, including after worker replay');
same(2, $d->fresh()->confirmed_revision - 1, 'Each renewal advances one revision');
echo "Paid renewal, late preferences, financial retention and repeated cycles passed\n"; $nativeSuccessful = true;
