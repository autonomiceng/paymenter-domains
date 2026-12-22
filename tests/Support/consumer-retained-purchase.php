<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Tests;

use App\Helpers\ExtensionHelper;
use StoredWait;
use Illuminate\Support\Facades\{Cache, DB};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\NameserverEvidence;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;

trait ConsumerRetainedPurchase
{
    /** One purchase per fresh native app. The consumer owns gateway receipts and the customer email. */
    public static function retainedPurchase(string $name, string $scenario, ?string $heldName = null): array
    {
        self::requireSyntheticRun();
        if (!in_array($scenario, ['walk', 'held'], true) || ($scenario === 'held') !== ($heldName !== null)) {
            throw new \DomainException('Choose a walk renewal or a second registration to hold.');
        }
        $installedFixture = true;
        require __DIR__.'/renewal-execution.php';
        app()->instance(Clock::class, $clock);
        app()->instance(AccountBindings::class, $bindings);
        $preflight->cost = '8.95';
        $nameservers = $heldName === null ? null : NameserverEvidence::observed(
            ['dns1.name-services.com', 'dns2.name-services.com'], 'enom_getdns', $clock->now());
        [$registration, $binding] = $prepare($name, 'accepted', $nameservers);
        \checkedAttempt(['succeeded'], fn()=>$reconcile->run($registration->id), fn($r)=>[$r->state], 'Confirmed registration');
        $domain = $registration->domain()->sole();
        $state->name = $domain->domain;
        $state->price = '8.00';
        $clock->instant = new \DateTimeImmutable('2027-09-27T12:00:00Z');
        \activeCommerceFacts($clock->now(), $clock->now()->modify('+30 days'), $ports);
        $observeRenewalCost($binding);
        $product->server->settings()->updateOrCreate(['key'=>'domains_manual_renewals_enabled'], ['value'=>true, 'type'=>'boolean']);
        $issue = static function () use ($billing, $domain, $user): Operation {
            $invoice = \checkedAttempt(['pending', 1], fn()=>$billing->invoice($domain->id, $user, 1),
                fn($invoice)=>[$invoice->status, $invoice->items()->count()], 'Issue one renewal line');
            $request = $domain->operations()->where('invoice_id', $invoice->id)->sole();
            StoredWait::unpaid($request, 'pending')->check('Renewal awaits payment');
            return $request;
        };
        $renewal = $issue();
        \checkedWait(StoredWait::paidUnclaimed($renewal), fn()=>ExtensionHelper::addPayment($renewal->invoice, null, $renewal->amount),
            fn()=>$state->writes, 'Payment does not send the renewal');
        $clock->instant = new \DateTimeImmutable('2027-10-18T11:59:00Z');
        Cache::flush();
        [$engine, $writer, $completion] = $compose($binding);
        \checkedAttempt(['pending', 1], fn()=>$engine->run($renewal->id, $writer), fn($r)=>[$r->state, $state->writes], 'One renewal send');
        $state->expiry = '2028-10-18';
        $state->charge = '8.00';
        \checkedAttempt(['succeeded', 1], fn()=>$completion->run($renewal->id), fn($r)=>[$r->state, $state->writes], 'Confirmed renewal receipt');

        $clock->instant = $now;
        Cache::flush();
        \activeCommerceFacts($clock->now(), $clock->now()->modify('+1 day'), $ports);
        $result = ['user_id'=>(int)$user->id, 'name'=>$name, 'server_id'=>(int)$domain->server_id,
            'service_id'=>(int)$domain->service_id, 'order_id'=>(int)$domain->service->order_id,
            'invoice_id'=>(int)$registration->invoice_id, 'paid_renewal_invoice_id'=>(int)$renewal->invoice_id];
        if ($heldName === null) {
            $clock->instant = new \DateTimeImmutable('2027-10-18T12:00:00Z');
            $walk = $issue();
            // This fresh catalogue has no historical transfer sales. Leave the other seller intact.
            $transfer = $native->product($tlds[0], 'transfer');
            DB::table('products')->where('id', $transfer->id)->delete();
            DB::table('domains_prices')->where('server_id', $domain->server_id)->where('tld', 'com')->where('action', 'transfer')->delete();
            return $result + ['renewal_invoice_id'=>(int)$walk->invoice_id];
        }

        require_once __DIR__.'/staff-panel.php';
        $held = $new($heldName, false);
        $staff = \staffUser(['admin.domains.view', 'admin.domains.manage', 'admin.domains.operations.hold']);
        self::runStaffAction($staff->id, 'request:'.$held->id, 'hold', 'Keep this registration unsent for staff review');
        \checkedWait(StoredWait::heldBeforeAttempt($held, 'staff_review_required', 'paid'),
            fn()=>ExtensionHelper::addPayment($held->invoice, null, $held->invoice->total, '0.00'),
            fn()=>$reads->calls, 'Payment keeps the held registration unsent');
        $clock->instant = $now->modify('+61 seconds');
        Cache::flush();
        return $result + ['held_invoice_id'=>(int)$held->invoice_id, 'held_request'=>'request:'.$held->id,
            'now'=>$clock->now()->format(DATE_ATOM)];
    }
}
