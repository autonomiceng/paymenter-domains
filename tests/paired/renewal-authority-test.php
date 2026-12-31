<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Real AE charges a retained renewal through the Domains renewal authority it resolves; only Stripe HTTP is faked.
require_once dirname(__DIR__).'/Support/reserved-fixtures.php';
require dirname(__DIR__).'/Support/reconciliation-fixture.php';
require_once dirname(__DIR__).'/Support/renewal-holding.php';
require_once dirname(__DIR__).'/Support/staff-panel.php';
require_once dirname(__DIR__).'/Support/ae-pair-clock.php';
$GLOBALS['pairedAeClock'] = $clock;
require dirname(__DIR__).'/Support/ae-pair.php';
use App\Models\{BillingAgreement, Credit, Gateway, Invoice};
use Illuminate\Support\Facades\{Exceptions, Mail, Queue};
use Paymenter\Extensions\Gateways\AeStripe\DomainsRenewal;
use Paymenter\Extensions\Gateways\AeStripe\Payments\{Attempt, Outcome, PaymentLock, RenewalState};
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock, DomainChanges, Reads, RenewalAuthority};
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\{AutoPayAuthorization, DomainBilling, OwnerAutoRenew};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\HolderPricing;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Holding\{Customer\OwnedDomains, Identity\NativeDomainGuard};
use Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerPorts;
use Paymenter\Extensions\Servers\Domains\Presentation\DomainPage;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;
$nativeSuccessful = false;
Queue::fake(); Mail::fake(); $reports = Exceptions::fake();
$customer = $user->properties()->create(['key'=>'stripe_id','value'=>'cus_fixture']);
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
fixtureRules($product->server, ['early_renewal'=>true]);
$agreement = BillingAgreement::create(['user_id'=>$user->id, 'gateway_id'=>Gateway::where('extension', 'AeStripe')->sole()->id,
    'name'=>'Synthetic card', 'external_reference'=>'pm_fixture']);
$acquire = reusableRenewalHolding(static function (string $name) use ($prepare, $reconcile): array {
    [$purchase, $binding] = $prepare($name);
    return [$reconcile->run($purchase->id), $binding];
}, $clock, $ports, $offers, $prices, $user);
[$original] = $acquire(placeholderComFixtureName('paired-renewal-placeholder.com'));
[$second] = $acquire(placeholderComFixtureName('paired-checked-renewal-placeholder.com'));
$assisted = $second->domain()->firstOrFail();
$assisted->service->update(['billing_agreement_id'=>$agreement->id]);
$domain = $original->domain()->firstOrFail(); $service = $domain->service;
$service->update(['billing_agreement_id'=>$agreement->id]);
$clock->instant = new DateTimeImmutable('2027-09-27T12:00:00Z');
\Paymenter\Extensions\Servers\Domains\Audit\EventSchema::install();
$owner = new OwnerAutoRenew($clock);

// A saved card and enough account credit are both available. Approval is for the invoice alone.
app()->instance(DomainBilling::class, $billing);
activeCommerceFacts($clock->now(), $clock->now()->modify('+30 days'), $ports);
$customer->update(['value'=>'']);
$plan = Reads::plannedRenewals($user, [$domain->id])[$domain->id];
same(['planned','unknown',null,null,[]], [$plan['state'],$plan['charge_state'],$plan['planned_charge'],$plan['credit_cover'],$sent],
    'A saved agreement without the gateway customer mapping cannot establish a card day');
$customer->update(['value'=>'cus_fixture']);
$order = DomainChanges::RenewNow;
$owner->set($user, $assisted->id, false);
config(['settings.credits_auto_use'=>true]);
$credit = Credit::updateOrCreate(['user_id'=>$user->id,'currency_code'=>'USD'],['amount'=>'100.00']);
$preview = $order->preview($user, $user->id, $assisted->id, ['years'=>1]);
same('preview', $preview['state'], 'An order can be reviewed with Auto Pay on');
$placed = $order->submit($user, $user->id, $assisted->id, bin2hex(random_bytes(32)), $preview['token']);
$unpaid = Invoice::findOrFail($placed['invoice_id']);
same([false, 'pending', 0, 100.0, null, []], [$placed['reused'], $unpaid->status, $unpaid->transactions()->count(),
    (float)$credit->fresh()->amount, app(RenewalAuthority::class)->renewalAutoPayContext($unpaid->id), $sent],
    'The manual invoice is issued without spending credit or granting a charge');
$credit->update(['amount'=>'0.00']);

$autoRenew = DomainChanges::AutoRenew;
$previewOn = static fn () => $autoRenew->preview($user, $user->id, $assisted->id, ['enabled'=>true]);
$line = $previewOn()['change']['invoices'][0];
same(['unchanged', 'pending', null], [$line['effect'], $line['status'], $line['payment_state'] ?? null],
    'The switch leaves the unpaid manual renewal in place');
PaymentLock::withPaymentLock($unpaid, static function ($user, $invoice) use ($agreement): void {
    $attempt = Attempt::admit($user, $invoice, ['key'=>'fixture-approval', 'agreement_id'=>$agreement->id,
        'card'=>$agreement->external_reference, 'customer'=>'cus_fixture', 'amount_minor'=>(int) round($invoice->remaining * 100),
        'by_customer'=>true, 'needs_auto_pay'=>false, 'request'=>[]]);
    expect(Attempt::bind($user, $invoice, $attempt, 'pi_fixtureApproval'), 'Bind the manual payment attempt');
    Attempt::claim($user, $invoice, 1, ['payment_method'=>$agreement->external_reference]);
});
$checking = $previewOn();
$line = $checking['change']['invoices'][0];
same(['unchanged', 'pending', 'checking', []], [$line['effect'], $line['status'], $line['payment_state'] ?? null, $line['processing']],
    'The approval says a sent charge is being checked before there is any native transaction');
PaymentLock::withPaymentLock($unpaid, static fn ($user, $invoice) => Attempt::hold($invoice, Attempt::MISSING));
$reviewing = $previewOn();
same('reviewing', $reviewing['change']['invoices'][0]['payment_state'] ?? null, 'The approval distinguishes a charge under staff review');
$approvalRef = bin2hex(random_bytes(32));
same('billing_changed', $autoRenew->submit($user, $user->id, $assisted->id, $approvalRef, $checking['token'])['reason'],
    'The change in the displayed payment state requires another approval');
same('confirmed', $autoRenew->submit($user, $user->id, $assisted->id, $approvalRef, $reviewing['token'])['state'],
    'The switch can leave the reviewed payment in place');
same(['pending', 0, [], $unpaid->id], [$unpaid->fresh()->status, $unpaid->transactions()->count(), $sent, $billing->invoice($assisted->id)->id],
    'The switch and the scheduled scan leave the payment and invoice alone');
PaymentLock::withPaymentLock($unpaid, static fn ($user, $invoice) =>
    Attempt::end($user, $invoice, owed: true, verified: Outcome::Released));

// The binding Domains publishes at registration is the authority AE resolves; without it AE starts nothing.
expect(app()->bound(RenewalAuthority::class) && app(RenewalAuthority::class) instanceof AutoPayAuthorization, 'Domains binds its renewal authority');
$invoice = $billing->invoice($domain->id);
$schedule = static function () use ($user, &$invoice): array { return array_intersect_key((array) Attempt::schedule($user, $invoice),
    array_flip(['state', 'retries', 'cutoff', 'due_at', 'agreement_id', 'authority'])); };
$context = app(RenewalAuthority::class)->renewalAutoPayContext($invoice->id);
expect(is_array($context), 'The issued renewal is eligible for Auto Pay');
// AE reads the fixture clock (ae-pair-clock.php), so the cutoff is compared at the fixture's time on every run date.
expect($context['cutoff'] > pairedAeTime(), 'The renewal is inside its cutoff at the fixture time');
same($context, $schedule()['authority'][DomainsRenewal::CONTEXT] ?? null, 'AE froze the bound authority context on its attempt');
same([['create', 'confirm'], 'pending', RenewalState::Waiting, 0], [$sent, $invoice->fresh()->status, $schedule()['state'], $schedule()['retries']],
    'The locked recheck allowed exactly one confirm; its decline waits for a retry');
same([], $reports->reported(), 'The first charge reports nothing');
// A page or mail asks for the next try with no transaction open.
$nextTry = static function () use ($gateway, &$invoice): ?int { return $gateway->autoPayRetryAt($invoice->fresh()); };
same($schedule()['due_at'], $nextTry(), 'A declined domain renewal publishes its next try');

// Each retry scan below runs with the waiting retry due.
$scan = static function () use ($clock, $schedule, $gateway, &$sent): array {
    $due = $schedule();
    $clock->instant = $clock->now()->setTimestamp((int) $due['due_at']);
    $sent = []; $gateway->retryChargeAttempts(); return $due;
};
$sent = [];
$preview = $order->preview($user, $user->id, $domain->id, ['years'=>1]);
same('preview', $preview['state'], 'A prior invoice has a known retry');
$reuse = $preview['change'];
same([true,$invoice->id,$nextTry(),true,$reuse['due_minor']], [$reuse['reused'],$reuse['invoice_id'],$reuse['auto_pay']['at'],
    $reuse['auto_pay']['retry'],$reuse['auto_pay']['amount_minor']], 'Reuse identifies the charge that stays scheduled');
$prior = $schedule();
$reuseRef = bin2hex(random_bytes(32));
$joined = $order->submit($user, $user->id, $domain->id, $reuseRef, $preview['token']);
same([true,$invoice->id,$prior,[]], [$joined['reused'],$joined['invoice_id'],$schedule(),$sent], 'Reuse leaves the same charge waiting');
same($joined, $order->status($user, $user->id, $domain->id, $reuseRef), 'The receipt belongs to the exact scheduled invoice');

$checked = DomainChanges::AutoRenew;
$review = $checked->preview($user, $user->id, $domain->id, ['enabled'=>false]);
same('preview', $review['state'], 'A waiting retry has a known effect');
$line = $review['change']['invoices'][0];
same([$invoice->id, 'cancel', $nextTry(), true, $line['due_minor']], [$line['invoice_id'], $line['effect'],
    $line['stop_auto_pay']['at'], $line['stop_auto_pay']['retry'], $line['stop_auto_pay']['amount_minor']],
    'The customer sees the exact retry that will stop');
$ref = bin2hex(random_bytes(32));
$attemptSwitch = static fn() => $checked->submit($user, $user->id, $domain->id, $ref, $review['token']);
$originalName = $agreement->name;
BillingAgreement::whereKey($agreement->id)->update(['name'=>'Revised payment method']);
same('billing_changed', $attemptSwitch()['reason'], 'The reviewed saved method changed');
same([[], 'pending', $line['stop_auto_pay']['at']], [$sent, $invoice->fresh()->status, $nextTry()], 'The old approval leaves the invoice and retry alone');
BillingAgreement::whereKey($agreement->id)->update(['name'=>$originalName]);
$review = $checked->preview($user, $user->id, $domain->id, ['enabled'=>false]);
$done = $checked->submit($user, $user->id, $domain->id, $ref, $review['token']);
same('confirmed', $done['state'], 'The approved retry stops with its invoice');
same($done, $checked->status($user, $user->id, $domain->id, $ref), 'A lost reply needs no gateway call');
$gateway->retryChargeAttempts();
same([[], 'cancelled', [], null, []], [$sent, $invoice->fresh()->status, $schedule(), $nextTry(), $reports->reported()],
    'Auto-renew Off ends the waiting retry with its invoice, and nothing is sent');
$owner->set($user, $domain->id, true); $invoice = $billing->invoice($domain->id);
same([['create', 'confirm'], 'pending', RenewalState::Waiting, 0], [$sent, $invoice->fresh()->status, $schedule()['state'], $schedule()['retries']],
    'Auto-renew On: the new invoice gets its own first charge');

app()->offsetUnset(RenewalAuthority::class);
$due = $scan();
same([[], $due], [$sent, $schedule()], 'Unbound authority: the due retry starts no attempt and keeps the schedule');
same([LogicException::class], array_map(get_class(...), $reports->reported()), 'The missing authority is reported once');

app()->bind(RenewalAuthority::class, AutoPayAuthorization::class);
$scan();
same([['create', 'confirm'], 1, RenewalState::Waiting, 1], [$sent, $schedule()['retries'], $schedule()['state'], count($reports->reported())],
    'Rebound authority: the due retry confirms once');
// Auto-renew turned Off while AE creates the retry: creation never charges, and the cancelled invoice refuses the confirm.
$onCreate = static fn () => $owner->set($user, $domain->id, false);
$scan();
same([['create'], [], null, 'cancelled', false, 1], [$sent, $schedule(), Attempt::find($user, $invoice), $invoice->fresh()->status,
    $domain->fresh()->renewal_policy['owner_auto_renew'], count($reports->reported())],
    'A revocation before confirm ends the retry with its invoice');
// A pause keeps the waiting try, and the pages name the pause without promising that try. Only the gateway's own final stop ends it. The customer page, the staff row and the gateway's record agree.
require dirname(__DIR__, 2).'/Domains/routes/owned.php'; app('router')->getRoutes()->refreshNameLookups();
$owner->set($user, $domain->id, true); $invoice = $billing->invoice($domain->id);
$staff = staffUser(['admin.domains.view']);
$answer = static function () use ($domain, $clock, $staff, $invoice): array {
    $page = (new OwnedDomains($clock, new OwnerPorts))->present($domain->fresh());
    same($page->invoiceLink['auto_pay_paused'] ?? false, Reads::autoPayPaused((int) $invoice->id), 'A host reads the answer the page gives');
    auth()->setUser($staff); $renewal = DomainDecisions::for($domain->fresh())['Renewal']['sub']; auth()->forgetUser();
    $said = array_filter([false, true], static fn ($paused) => str_contains($renewal, DomainPage::autoPayWord(false, $paused)));
    return [$page->autoPayCovers, $page->invoiceLink['auto_pay_paused'] ?? null, DomainPage::slots($page, null, null)['auto_pay']['value'], array_values($said)];
};
same(RenewalState::Waiting, $schedule()['state'], 'The new invoice waits for its next try'); $waiting = $answer();
same([true, null, []], [$waiting[0], $waiting[1], $waiting[3]], 'A waiting try is covered');
$bundled = Gateway::withoutEvents(static fn () => Gateway::create(['name'=>'Bundled', 'extension'=>'Stripe', 'type'=>'gateway', 'enabled'=>false]));
same([[false, true, DomainPage::autoPayWord(false, true), [true]], RenewalState::Waiting], [$answer(), $schedule()['state']], 'Paused payments keep the waiting try');
Gateway::withoutEvents(static fn () => $bundled->forceDelete());
same($waiting, $answer(), 'The try has its day again once payments resume');
for ($tries = 0; $schedule()['state'] === RenewalState::Waiting && $tries < 5; $tries++) { $scan(); }
same([[false, false, DomainPage::autoPayWord(false), [false]], RenewalState::Stopped, 'pending'], [$answer(), $schedule()['state'], $invoice->fresh()->status], 'The last decline ends the tries');
echo "paired case: renewal authority context, recheck, calendar, Auto-renew Off and unbound\n";
$nativeSuccessful = true;
