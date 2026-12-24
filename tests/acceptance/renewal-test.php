<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

use App\Helpers\ExtensionHelper;
use App\Models\{BillingAgreement, Gateway, Invoice, User};

require __DIR__.'/installed-acceptance.php';

$issueDays = 30;
$settings('billing', ['issue_days' => $issueDays, 'due_days' => 10,
    'reason' => 'Set the schedule for the synthetic annual renewal.']);

require_once dirname(__DIR__).'/Support/money-receipt.php';
final class AcceptanceGateway extends MoneyReceiptGateway
{
    public static array $charges = [];

    public function chargeDomainsRenewal(Invoice $invoice): bool
    {
        $auth=app(\Paymenter\Extensions\Servers\Domains\Renewal\Cycle\AutoPayAuthorization::class);
        $context=$auth->renewalAutoPayContext($invoice->id);
        if (!$context || !Illuminate\Support\Facades\DB::transaction(fn()=>$auth->renewalAutoPayStillAllowed($invoice->id,$context))) {return false;}
        self::$charges[] = [$invoice->id, (float) $invoice->remaining, $invoice->user_id];
        ExtensionHelper::addPayment($invoice, null, $invoice->remaining, transactionId: 'scheduled-renewal-'.$invoice->id);
        return true;
    }
}
class_alias(AcceptanceGateway::class, 'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');

$issueRenewal = static function (User $user, string $page, string $expiry) use ($http, $ownerForm, $tick, $issueDays): Invoice {
    $url = $page.'/auto-renew';
    $http->post($url, [...$ownerForm($user, $page, $url), 'enabled' => '1'])->assertRedirect($page)->assertSessionHasNoErrors();

    // Refresh the wholesale offer before invoice day so the invoice records a current spending limit.
    $expiry = new DateTimeImmutable($expiry);
    $tick($expiry->modify('-'.($issueDays + 1).' days')->setTime(23, 55)->format(DATE_ATOM));
    $tick();
    same(1, Invoice::whereBelongsTo($user)->count(), 'Renewal does not invoice before the configured date');
    $tick($expiry->modify('-'.$issueDays.' days')->setTime(0, 1)->format(DATE_ATOM));
    $tick();
    same(2, Invoice::whereBelongsTo($user)->count(), 'One renewal invoice is issued alongside the registration');
    return Invoice::whereBelongsTo($user)->latest('id')->firstOrFail();
};

$scenario('Manual renewal issues a native invoice and extends only after it is paid', static function () use (
    $holding, $ownerForm, $http, $pay, $tick, $outcome
): void {
    [$user, $service, $name, $page, $expiry] = $holding('manual-renewal-placeholder');
    $url = $page.'/renew';
    $form = $ownerForm($user, $page.'?edit=renew', $url);
    $payment = $http->post($url, [...$form, 'years' => '1'])->assertSessionHasNoErrors();
    $invoice = Invoice::whereBelongsTo($user)->where('status', 'pending')->sole();
    $payment->assertRedirect(route('invoices.show', ['invoice' => $invoice, 'pay' => 1]));
    same(13.0, (float) $invoice->total, 'One annual renewal at published retail');
    $tick();
    same(['active', 'pending', 0.0, 1, 0, 0, $expiry], $outcome($name), 'Unpaid renewal cannot extend the domain');
    $pay($invoice);
    $tick();
    $tick();
    $extended = (new DateTimeImmutable($expiry))->modify('+1 year')->format('Y-m-d');
    same(null, $service->fresh()->expires_at, 'Native renewal does not own registrar expiry');
    same(['active', 'paid', 0.0, 1, 1, 0, $extended], $outcome($name), 'Payment authorizes one annual extension');
});

$scenario('Scheduled Auto Pay settles the renewal once and fulfills the paid invoice', static function () use (
    $holding, $issueRenewal, $outcome, $tick
): void {
    [$user, $service, $name, $page, $expiry] = $holding('autopay-renewal-placeholder');
    Gateway::create(['extension' => 'AeStripe', 'type' => 'gateway', 'name' => 'Acceptance gateway', 'enabled' => true]);
    $agreement = ExtensionHelper::makeBillingAgreement($user, 'AeStripe', 'Test account', 'fixture-agreement', 'card', now()->addYear());
    $service->update(['billing_agreement_id' => $agreement->id]);

    $invoice = $issueRenewal($user, $page, $expiry);
    $tick();
    $tick();
    same([[$invoice->id, 13.0, $user->id]], AcceptanceGateway::$charges, 'One saved-payment charge settles the original renewal invoice');
    $extended = (new DateTimeImmutable($expiry))->modify('+1 year')->format('Y-m-d');
    same(['active', 'paid', 0.0, 1, 1, 0, $extended], $outcome($name), 'Scheduled payment authorizes one annual extension');
});

$scenario('An unpaid scheduled renewal stays payable past due and cancels at expiry', static function () use (
    $holding, $issueRenewal, $http, $outcome, $tick, $staff
): void {
    [$user, , $name, $page, $expiry] = $holding('unpaid-renewal-placeholder');
    $invoice = $issueRenewal($user, $page, $expiry);
    // One past-due rule on a Pacific install: not past due at 5 PM on the due day for the customer or staff, past due the next day.
    $zone = date_default_timezone_get(); date_default_timezone_set('America/Los_Angeles'); config(['app.timezone' => 'America/Los_Angeles']);
    $day = $invoice->fresh()->due_at->format('Y-m-d'); $domain = \Paymenter\Extensions\Servers\Domains\Models\Domain::where('domain', $name)->sole();
    $clock = app(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class);
    foreach (['17:00' => [0, false], '00:30' => [1, true]] as $time => [$days, $past]) {
        $at = (new DateTimeImmutable($day.' '.$time, new DateTimeZone('America/Los_Angeles')))->modify('+'.$days.' days');
        app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class, new class($at) implements \Paymenter\Extensions\Servers\Domains\Contracts\Clock {
            public function __construct(private DateTimeImmutable $at) {} public function now(): DateTimeImmutable { return $this->at; } });
        $customer = app()->build(\Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains::class)->present($domain->fresh());
        same([$day, $past], [$customer->renewalDue, $customer->renewalPastDue], 'Customer past due at '.$at->format(DATE_ATOM));
        Illuminate\Support\Facades\Auth::setUser($staff);
        same(\Paymenter\Extensions\Servers\Domains\Presentation\StaffTime::due($day, $past), \Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions::for($domain->fresh())['Next invoice']['value'] ?? null, 'Staff past due at '.$at->format(DATE_ATOM));
    }
    app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class, $clock); date_default_timezone_set($zone); config(['app.timezone' => $zone]);
    $tick($invoice->due_at->toImmutable()->addDay()->format(DATE_ATOM));
    same(['active', 'pending', 0.0, 1, 0, 0, $expiry], $outcome($name), 'The unpaid debt remains payable after its due date');
    $http->asOwner($user)->get($page)->assertOk()->assertSee(route('invoices.show', $invoice))
        ->assertSeeHtml(['data-domains-state="past_due"', 'datetime="'.$invoice->due_at->format('Y-m-d').'"']);
    // Past due belongs to the renewal invoice's line only: the same domain's registration line carries no due date and no past due.
    $presenter = app(\Paymenter\Extensions\Servers\Domains\Holding\Customer\NativePresenter::class);
    $registration = Invoice::whereBelongsTo($user)->where('id', '!=', $invoice->id)->oldest('id')->firstOrFail();
    $lines = $presenter->invoice($user, $registration->id);
    same([[null, false]], array_values(array_map(fn ($dto) => [$dto->renewalDue, $dto->renewalPastDue], $lines)), 'Another invoice line clears past due with the due date');
    same([[$invoice->fresh()->due_at->format('Y-m-d'), true]], array_values(array_map(fn ($dto) => [$dto->renewalDue, $dto->renewalPastDue], $presenter->invoice($user, $invoice->id))), 'The pending renewal line keeps its due date and past due');
    $tick((new DateTimeImmutable($expiry))->modify('+1 day')->format(DATE_ATOM));
    same('cancelled', $invoice->fresh()->status, 'The same invoice retires after registrar expiry');
    same(['active', 'cancelled', 0.0, 1, 0, 0, $expiry], $outcome($name), 'An unpaid renewal spends and returns nothing');
});

$finish();
