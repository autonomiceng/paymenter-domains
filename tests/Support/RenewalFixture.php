<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

namespace RestoreWork;

use App\Models\{Category, Invoice, Product, Server, Service, User};
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Data\Money;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationAttempts, OperationEvent, Operations, OperationWriter, SealTerms, StepKey, Transition};
use function check;

/** The offline restore test supplies check() and a paid invoice in an empty installation. */
final class RenewalFixture
{
    public static function seal(User $user, Invoice $paid): void
    {
        $server = Server::where('extension', 'Domains')->sole();
        $account = Account::withVerifiedBindingWrite(fn () => Account::create(['server_id' => $server->id,
            'registrar_key' => 'enom', 'environment' => 'test', 'stable_identity' => 'fixture']));
        $product = Product::create(['category_id' => Category::create(['slug' => 'fixture', 'name' => 'Fixture'])->id,
            'server_id' => $server->id, 'name' => 'Fixture', 'slug' => 'fixture']);
        $plan = $product->plans()->create(['name' => 'Year', 'type' => 'recurring', 'billing_unit' => 'year', 'billing_period' => 1]);
        $service = Service::withoutEvents(fn () => Service::create(['user_id' => $user->id, 'product_id' => $product->id,
            'plan_id' => $plan->id, 'price' => 30, 'currency_code' => 'USD', 'quantity' => 1, 'status' => 'active']));
        $paid->items()->update(['reference_type' => Service::class, 'reference_id' => $service->id]);
        $binding = ['server_id' => $server->id, 'registrar_key' => 'enom', 'account_fingerprint' => $account->account_fingerprint,
            'authority_generation' => 1, 'service_id' => $service->id];
        $domain = Domain::create($binding + ['user_id' => $user->id, 'domain' => 'restore.invalid', 'sld' => 'restore',
            'tld' => 'invalid', 'status' => 'active', 'provider_domain_id' => 'fixture-domain']);
        DB::transaction(static function () use ($domain, $binding, $paid) {
            $op = Operations::issue($binding + ['domain_id' => $domain->id, 'operation_key' => 'fixture-renew',
                'invoice_id' => $paid->id, 'invoice_item_id' => $paid->items()->sole()->id, 'action' => 'renew', 'state' => 'queued']);
            $now = new DateTimeImmutable();
            $writer = OperationWriter::at($now);
            $token = $writer->claim($op->id, StepKey::renew(), $now->modify('+60 seconds'));
            Operations::apply($op, OperationEvent::Claim);
            Operations::apply($op, OperationEvent::Seal);
            $terms = new SealTerms($op->transition_revision, hash('sha256', $op->operation_key),
                new Money('8.120000', 'USD'), 'ordinary', $now->modify('+60 seconds'));
            check($writer->seal($token, $terms, ['domain' => $domain->domain]) === Transition::Applied, 'Seal');
            check($writer->consumeGrant($token) === Transition::Applied, 'Send grant');
        });
    }

    public static function checkPending(): Invoice
    {
        $op = Operation::sole();
        [, $attempts] = OperationAttempts::stamp([$op->id]);
        $attempt = collect($attempts)->sole();
        check(Operations::worker($op) !== null, 'Pending renewal retains the sealed worker revision');
        $admission = OperationAttempts::sealedEvidence($op->id, StepKey::renew(), 'admission');
        check($op->state === 'pending' && $attempt['send_state'] === 'possibly_sent' && $attempt['grant_consumed_at']
            && $admission['evidence']['domain'] === 'restore.invalid', 'Sealed attempt and readable evidence');
        return Invoice::findOrFail($op->invoice_id);
    }
}
