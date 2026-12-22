<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Real AE charges a retained renewal through the Domains renewal authority it resolves; only Stripe HTTP is faked.
require_once dirname(__DIR__).'/Support/reserved-fixtures.php';
require dirname(__DIR__).'/Support/reconciliation-fixture.php';
require_once dirname(__DIR__).'/Support/renewal-holding.php';
require_once dirname(__DIR__).'/Support/ae-pair-clock.php';
$GLOBALS['pairedAeClock'] = $clock;
require dirname(__DIR__).'/Support/ae-pair.php';
use App\Models\{BillingAgreement, Gateway};
use Illuminate\Support\Facades\{Exceptions, Mail, Queue};
use Paymenter\Extensions\Gateways\AeStripe\DomainsRenewal;
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Attempt, RenewalState};
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock, RenewalAuthority};
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\{AutoPayAuthorization, DomainBilling, OwnerAutoRenew};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\HolderPricing;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard;
$nativeSuccessful = false;
Queue::fake(); Mail::fake(); $reports = Exceptions::fake();
$user->properties()->create(['key'=>'stripe_id','value'=>'cus_fixture']);
$intents = $sent = []; $onCreate = null;
fakePairedStripe(function ($method, $path, $data) use (&$intents, &$sent, &$onCreate) {
    $post = $method === 'post';
    if ($post && $path === '/v1/payment_intents') {
        $id = 'pi_fixture'.(count($intents) + 1); $sent[] = 'create';
        $intents[$id] = ['id'=>$id, 'object'=>'payment_intent', 'status'=>'requires_confirmation', 'amount'=>(int) $data['amount'], 'amount_received'=>0,
            'currency'=>strtolower($data['currency']), 'customer'=>$data['customer'], 'payment_method'=>$data['payment_method'],
            'confirmation_method'=>'manual', 'metadata'=>$data['metadata'], 'last_payment_error'=>null];
        if ($onCreate) { $hook = $onCreate; $onCreate = null; $hook(); }
        return $intents[$id];
    }
    if (preg_match('#^/v1/payment_intents/(pi_fixture\d+)(?:/(confirm|cancel))?$#D', $path, $match) && isset($intents[$match[1]])) {
        $intent = &$intents[$match[1]];
        if ($post && ($match[2] ?? '') === 'confirm') {
            // Every confirm is a definite decline, so the renewal keeps a waiting retry.
            $sent[] = 'confirm';
            $intent = ['status'=>'requires_payment_method', 'last_payment_error'=>['type'=>'card_error', 'code'=>'card_declined', 'decline_code'=>'generic_decline']] + $intent;
        } elseif ($post && ($match[2] ?? '') === 'cancel') { $sent[] = 'cancel'; $intent = ['status'=>'canceled'] + $intent; }
        elseif ($post) { throw new RuntimeException('Unexpected Stripe fixture write'); }
        return $intent;
    }
    if (!$post && str_starts_with($path, '/v1/payment_methods/')) { return ['id'=>basename($path), 'object'=>'payment_method', 'customer'=>'cus_fixture']; }
    throw new RuntimeException('Unexpected Stripe fixture request');
});
$guard = new NativeDomainGuard(new HolderPricing(), $clock); $guard->boot();
app()->instance(Clock::class, $clock); app()->instance(AccountBindings::class, $bindings);
$billing = new DomainBilling($bindings, $guard, $clock, catalogue: $GLOBALS['caps'] ?? null);
foreach (['domains_billing_enabled', 'domains_manual_renewals_enabled'] as $key) {
    $product->server->settings()->updateOrCreate(['key'=>$key], ['value'=>true, 'type'=>'boolean']);
}
$agreement = BillingAgreement::create(['user_id'=>$user->id, 'gateway_id'=>Gateway::where('extension', 'AeStripe')->sole()->id,
    'name'=>'Synthetic card', 'external_reference'=>'pm_fixture']);
$acquire = reusableRenewalHolding(static function (string $name) use ($prepare, $reconcile): array {
    [$purchase, $binding] = $prepare($name);
    return [$reconcile->run($purchase->id), $binding];
}, $clock, $ports, $offers, $prices, $user);
[$original] = $acquire(placeholderComFixtureName('paired-renewal-placeholder.com'));
$domain = $original->domain()->firstOrFail(); $service = $domain->service;
$service->update(['billing_agreement_id'=>$agreement->id]);
$clock->instant = new DateTimeImmutable('2027-09-27T12:00:00Z');
\Paymenter\Extensions\Servers\Domains\Audit\EventSchema::install();
$owner = new OwnerAutoRenew($clock);

// The binding Domains publishes at registration is the authority AE resolves; without it AE starts nothing.
expect(app()->bound(RenewalAuthority::class) && app(RenewalAuthority::class) instanceof AutoPayAuthorization, 'Domains binds its renewal authority');
$invoice = $billing->invoice($domain->id);
$schedule = static fn (): array => array_intersect_key((array) Attempt::schedule($user, $invoice),
    array_flip(['state', 'retries', 'cutoff', 'due_at', 'agreement_id', 'authority']));
$context = app(RenewalAuthority::class)->renewalAutoPayContext($invoice->id);
expect(is_array($context), 'The issued renewal is eligible for Auto Pay');
// AE reads the fixture clock (ae-pair-clock.php), so the cutoff is compared at the fixture's time on every run date.
expect($context['cutoff'] > pairedAeTime(), 'The renewal is inside its cutoff at the fixture time');
same($context, $schedule()['authority'][DomainsRenewal::CONTEXT] ?? null, 'AE froze the bound authority context on its attempt');
same([['create', 'confirm'], 'pending', RenewalState::Waiting, 0], [$sent, $invoice->fresh()->status, $schedule()['state'], $schedule()['retries']],
    'The locked recheck allowed exactly one confirm; its decline waits for a retry');
same([['state'=>'existing_invoice', 'invoice_url'=>route('invoices.show', $invoice)], null], DomainsRenewal::calendar($service, []),
    'AE shows the issued invoice as the renewal calendar');
same([], $reports->reported(), 'The first charge reports nothing');
// A page or mail asks for the next try with no transaction open.
$nextTry = static fn (): ?int => $gateway->autoPayRetryAt($invoice->fresh());
same($schedule()['due_at'], $nextTry(), 'A declined domain renewal publishes its next try');

// Each retry scan below runs with the waiting retry due.
$scan = static function () use ($clock, $schedule, $gateway, &$sent): array {
    $due = $schedule();
    $clock->instant = $clock->now()->setTimestamp((int) $due['due_at']);
    $sent = []; $gateway->retryChargeAttempts(); return $due;
};
$owner->set($user, $domain->id, false);
same(null, $nextTry(), 'Auto-renew Off: no next try is published');
$due = $scan();
same([[], $due, []], [$sent, $schedule(), $reports->reported()], 'Auto-renew Off: the due retry sends nothing and keeps the waiting attempt');
$owner->set($user, $domain->id, true);

app()->offsetUnset(RenewalAuthority::class);
$due = $scan();
same([[], $due], [$sent, $schedule()], 'Unbound authority: the due retry starts no attempt and keeps the schedule');
same([LogicException::class], array_map(get_class(...), $reports->reported()), 'The missing authority is reported once');

app()->bind(RenewalAuthority::class, AutoPayAuthorization::class);
$scan();
same([['create', 'confirm'], 1, RenewalState::Waiting, 1], [$sent, $schedule()['retries'], $schedule()['state'], count($reports->reported())],
    'Rebound authority: the due retry confirms once');
// Auto-renew turned Off after AE reserves the retry: its recheck under the payment lock refuses the confirm.
$onCreate = static fn () => $owner->set($user, $domain->id, false);
$scan();
// A stop is final and AE reads no retry count on a stopped schedule, so the count is not pinned; no debit is kept.
same([['create', 'cancel'], RenewalState::Stopped, null, 1], [$sent, $schedule()['state'] ?? null,
    Attempt::find($user, $invoice), count($reports->reported())],
    'A revocation before confirm cancels the reserved retry without a confirm');
echo "paired case: renewal authority context, recheck, calendar, Auto-renew Off and unbound\n";
$nativeSuccessful = true;
