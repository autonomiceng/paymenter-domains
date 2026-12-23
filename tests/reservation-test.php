<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/operation-row.php';
require __DIR__.'/native-app.php';
require_once __DIR__.'/Support/reserved-fixtures.php';
require __DIR__.'/Support/accounts.php';

use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\Reads;
use Paymenter\Extensions\Servers\Domains\Data\Query;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\CanonicalName;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationTerminalProof;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\DomainReservations;
use Paymenter\Extensions\Servers\Domains\Installation\FoundationSchema;

FoundationSchema::install();
$accounts = [1 => fixtureAccount(1, 'enom', 'account-one'), 2 => fixtureAccount(2, 'namesilo', 'account-two')];
$seq = 1;
$make = static function (string $name = 'example.com', array $overrides = []) use (&$seq, $accounts): Domain {
    return DomainReservations::reserve(array_replace(['service_id' => $seq++, 'user_id' => 1, 'server_id' => 1,
        'domain' => $name,
        'status' => 'pending'], $accounts[$overrides['server_id'] ?? 1], $overrides), ['com', 'co.uk', 'test']);
};
$reject = static function (callable $call): void {
    try { $call(); expect(false, 'Reservation safety refusal escaped'); }
    catch (DomainException|InvalidArgumentException|Illuminate\Database\QueryException) { /* expected */ }
};
foreach ([' X.COM. ' => 'x.com', 'A.CO.UK' => 'a.co.uk', placeholderComFixtureName((str_repeat('a',51).'-placeholder').'.com') => placeholderComFixtureName((str_repeat('a',51).'-placeholder').'.com')] as $input => $name) {
    same($name, CanonicalName::normalize($input), 'Canonical normalization');
    Query::requireName($name);
}
foreach (['x.com..', "x.com\n", 'é.com', 'xn--bcher-kva.com', 'ab--cd.com', '-x.com', 'x-.com',
    str_repeat('a', 64).'.com', 'x', 'x.c', 'sub.x.com', 'x.net', 'x.com/path'] as $bad) {
    $reject(static fn () => CanonicalName::parse($bad, ['com']));
}
$maximum = implode('.', [str_repeat('a', 63), str_repeat('b', 63), str_repeat('c', 61), str_repeat('d', 63)]);
same(253, strlen(CanonicalName::normalize($maximum)), 'Maximum FQDN length');
$reject(static fn () => CanonicalName::normalize('a'.$maximum));
$original = $make(' X.TEST. ');
same('x.test', $original->reservation_name, 'Single-character label reserved');
foreach (['register', 'transfer'] as $action) {
    foreach ([['server_id' => 2, 'registrar_key' => 'namesilo'], ['user_id' => 2], []] as $binding) {
        try { $make('x.test', $binding); expect(false, 'Duplicate '.$action.' reservation accepted'); }
        catch (DomainException $e) { same('This domain already has an order.', $e->getMessage(), 'Specific duplicate '.$action.' refusal'); }
        same('x.test', $original->fresh()->reservation_name, 'Duplicate '.$action.' attempt retains original reservation');
    }
}
same(1, Domain::count(), 'Duplicates across action/account/owner create no row');
try { Domain::create(array_replace($original->getAttributes(), ['id' => 90, 'service_id' => 90])); expect(false, 'Direct global duplicate escaped'); }
catch (Illuminate\Database\QueryException $e) { expect(str_contains($e->getMessage(), 'reservation_name'), 'Global name unique arbitrates direct creation'); }
$original->status = 'cancelled'; $original->save();
try { DomainReservations::releaseTerminal('X.TEST.'); expect(false, 'Unproved cancelled reservation released'); }
catch (DomainException $e) { same('This domain already has an order.', $e->getMessage(), 'Specific duplicate refusal'); }
$original->status = 'registration_rejected'; $original->save();
$op = Operation::create(operationRow(['domain_id' => $original->id, 'service_id' => $original->service_id,
    'server_id' => 1, 'registrar_key' => 'enom', 'account_fingerprint' => $accounts[1]['account_fingerprint'],
    'authority_generation' => 1, 'operation_key' => 'terminal:register', 'action' => 'register', 'state' => 'rejected']));
$reject(static fn () => DomainReservations::releaseTerminal('x.test')); // missing proof
MoneyFacts::retain($op, MoneyFacts::credit(null, []));
$reject(static fn () => DomainReservations::releaseTerminal('x.test'));
same('x.test', $original->fresh()->reservation_name, 'A credit marker cannot release the name');
MoneyFacts::restore($op, null);
$op->refresh();
$record = static function (Operation $op): void {
    DB::transaction(static fn () => OperationTerminalProof::recordUnsent(
        Operation::whereKey($op->id)->lockForUpdate()->firstOrFail(), null, new DateTimeImmutable('2026-10-18T12:00:00Z')));
    $op->refresh();
};
$record($op);
foreach ([['state' => 'uncertain'], ['authority_generation' => 0], ['account_fingerprint' => null],
    ['provider_order_id' => '123'], ['cost' => ['actual' => '12.34']], ['server_id' => 2], ['authority_generation' => 2]] as $changes) {
    $baseline = $op->getRawOriginal();
    Operation::withoutEvents(static fn () => $op->fill($changes)->save());
    $reject(static fn () => DomainReservations::releaseTerminal('x.test'));
    DB::table('domains_operations')->where('id', $op->id)->update($baseline);
    $op->refresh();
}
foreach (['provider_expires_at' => '2027-10-18', 'provider_domain_id' => 'owned'] as $field => $value) {
    $original->$field = $value; $original->save();
    $reject(static fn () => DomainReservations::releaseTerminal('x.test'));
    $original->$field = null; $original->save();
}
$reject(static fn () => $original->delete());
same('x.test', $original->fresh()->reservation_name, 'Ordinary deletion retains reservation');
$reject(static fn () => $original->update(['reservation_name' => null]));
$original->refresh();
$reject(static fn () => $original->update(['domain' => 'other-placeholder.com']));
$original->refresh();
// Paid registrations retain the name until committed account credit, even with unsent proof.
$reject(static fn () => DomainReservations::releaseTerminal('x.test'));
same('reserved', Reads::reservationStatus('x.test', null), 'The cart shows a name whose payment has not gone back as taken');
// No payment to return from here on: transfer-inputs-test checks the returned payment through the search and checkout.
DB::table('domains_operations')->where('id', $op->id)->update(['funding_basis' => 'complimentary']); $op->refresh();
same(null, Reads::reservationStatus('x.test', null), 'The cart offers a name that a finished order no longer keeps');
// A checkout failure restores both terminal reservation and native writes.
try {
    DB::transaction(static function () use ($make): void {
        App\Models\User::create(['email' => 'rollback@example.invalid', 'password' => bcrypt('synthetic')]);
        $make('x.test', ['server_id' => 2, 'registrar_key' => 'namesilo']);
        throw new RuntimeException('checkout rollback');
    });
} catch (RuntimeException $e) { same('checkout rollback', $e->getMessage(), 'Checkout abort'); }
same(0, App\Models\User::count(), 'Outer native checkout rolled back');
same('x.test', $original->fresh()->reservation_name, 'Release rolled back with checkout');
same(1, Domain::count(), 'New ledger row rolled back');
$replacement = $make('x.test', ['server_id' => 2, 'registrar_key' => 'namesilo', 'user_id' => 2]);
same(null, $original->fresh()->reservation_name, 'Safe terminal reservation released');
same('x.test', $replacement->reservation_name, 'Replacement holds same global name');
same('terminal:register', $op->fresh()->operation_key, 'Financial deduplication retained');
// A transfer without terminal proof cannot release a name either, even after a claimed credit.
$replacement->update(['status' => 'transfer_rejected']);
$proof = $op->replicate();
$proof->fill(['domain_id' => $replacement->id, 'service_id' => $replacement->service_id,
    'registrar_key' => 'namesilo', 'server_id' => 2, 'account_fingerprint' => $accounts[2]['account_fingerprint'],
    'operation_key' => 'provider:transfer', 'action' => 'transfer']);
$proof->save();
$reject(static fn () => DomainReservations::releaseTerminal('x.test'));
// All operations, including ancillary work, must be terminal and resolved.
$third = $make(placeholderComFixtureName('history-placeholder.com')); $third->update(['status' => 'registration_rejected']);
$initial = $op->replicate(); $initial->fill(['domain_id' => $third->id, 'service_id' => $third->service_id, 'operation_key' => 'history:initial']); $initial->save();
$record($initial);
$extra = $initial->replicate(); $extra->fill(['operation_key' => 'history:other', 'action' => 'nameservers', 'state' => 'pending']); $extra->save();
$reject(static fn () => $extra->delete());
same(2, $third->operations()->count(), 'Ordinary deletion retains unresolved work');
$reject(static fn () => DomainReservations::releaseTerminal('history-placeholder.com'));
foreach (['id' => 999, 'domain_id' => 999, 'service_id' => 999, 'server_id' => 2, 'registrar_key' => 'namesilo',
    'account_fingerprint' => str_repeat('f', 64), 'authority_generation' => 2, 'action' => 'transfer'] as $field => $value) {
    $reject(static fn () => \Paymenter\Extensions\Servers\Domains\Operations\Authority\Operations::apply($initial->fresh(), \Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationEvent::Note, [$field => $value])); $initial->refresh();
}
$reject(static fn () => $third->update(['id' => 999]));
$third->refresh();
same(2, $third->operations()->count(), 'Primary key edit retains operation relationships');
$cancelled = $make(placeholderComFixtureName('cancelled-placeholder.com')); $cancelled->update(['status' => 'cancelled']);
$cancelOp = $op->replicate(); $cancelOp->fill(['domain_id' => $cancelled->id, 'service_id' => $cancelled->service_id, 'operation_key' => 'cancelled:initial']); $cancelOp->save();
$record($cancelOp);
DomainReservations::releaseTerminal('cancelled-placeholder.com');
same(null, $cancelled->fresh()->reservation_name, 'Proven unsent cancelled holding releases');
echo "Reservations: shared names, global duplicates, safe terminal release and native rollback passed.\n";
$nativeSuccessful = true;
