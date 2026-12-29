<?php
// MIT. See LICENSE.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal\Cycle;

use App\Models\{Credit, Invoice, User};
use Illuminate\Contracts\Encryption\DecryptException;
use Paymenter\Extensions\Servers\Domains\Catalogue\{Capabilities, OfferState, Pricing\PricingRule};
use Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainStateInputs;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Price, Tld};
use Paymenter\Extensions\Servers\Domains\Money\{Native\HoldingNativeLocks, StripeGateway};
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeCandidates;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Support\AccountPageReads;

/** The unissued customer bill for this expiry. No provider reads, payment permissions or reservations. */
final class PlannedRenewals
{
    public static function read(User $owner, array $ids, \DateTimeImmutable $now, ?Capabilities $catalogue): array
    {
        if (!$owner->id || !$ids) { return []; }
        if (count($ids) > 250) { throw new \InvalidArgumentException('At most 250 domains per page.'); }
        return AccountPageReads::during(static function () use ($owner, $ids, $now, $catalogue): array {
            $domains = Domain::whereKey($ids)->where('user_id',$owner->id)->nativeOwner($owner->id)
                ->with(['service.billingAgreement.gateway.settings','service.user.properties'])->get()->keyBy('id');
            if ($domains->isEmpty()) { return []; }
            $in = DomainStateInputs::of($domains);
            $managed = RuntimeCandidates::billing(Domain::whereKey($domains->keys()))->pluck('id')->flip();
            $credit = Credit::where(['user_id'=>$owner->id, 'currency_code'=>'USD'])->first();
            $endings = static fn($q) => $q->whereIn('server_id',$domains->pluck('server_id')->unique())->whereIn('tld',$domains->pluck('tld')->unique());
            $key = static fn($row) => $row->server_id.'|'.$row->tld;
            $tlds = $endings(Tld::query())->get()->keyBy($key);
            $prices = $endings(Price::where(['action'=>'renew','term'=>1]))->get()->groupBy($key);
            try { $terms = ($catalogue ?? Capabilities::routed())?->batch(); }
            catch (\DomainException) { $terms = null; }
            $out = [];
            foreach ($domains as $id => $d) {
                $rows = $in->stops($d) + ['service'=>$in->service($d), 'account'=>$in->account($d), 'credit'=>$credit,
                    'catalogue'=>$terms, 'tld'=>$tlds->get($key($d)), 'prices'=>$prices->get($key($d), [])];
                try { $out[$id] = self::plan($rows, $in, $managed->has($id), $now); }
                catch (\DomainException|DecryptException|\InvalidArgumentException) { $out[$id] = self::without('unavailable', 'unknown'); }
            }
            return $out;
        });
    }

    private static function without(string $reason, string $state = 'none'): array
    {
        return ['state'=>$state, 'reason'=>$reason, 'planned_issue'=>null, 'planned_due'=>null,
            'planned_charge'=>null, 'charge_state'=>$state];
    }

    private static function plan(array $l, DomainStateInputs $in, bool $managed, \DateTimeImmutable $now): array
    {
        $d = $l['domain'];
        $next = DomainBilling::nextInvoice($l, $in->owned($d), $in->timing(), $now);
        if ($next->none === NoInvoice::Owned) { return self::without('existing_renewal'); }
        if ($next->none === NoInvoice::Off) {
            return match (RenewalStop::offReason($l)) {
                'owner' => self::without('auto_renew_off'),
                'departed' => self::without(match ($l['policy']['departure']['reason'] ?? null) {
                    'other_registrar','other_account' => 'transferred_away',
                    'deleted' => 'deleted',
                    default => 'departed',
                }),
                'cancellation' => self::without('cancellation'),
                'unreadable' => self::without('unavailable', 'unknown'),
                default => self::without('renewals_stopped'),
            };
        }
        if ($next->complimentary) { return self::without('complimentary'); }
        if (!$d->billing_managed || !in_array($d->status, Domain::REGISTERED, true)) { return self::without('not_managed'); }
        if ($next->hold === RenewalHold::Ownership) { return self::without('departure_review'); }
        if ($next->hold !== null) { return self::without('paused'); }
        if ($next->none === NoInvoice::Late) { return self::without('too_late'); }
        if (!$managed || $next->none === NoInvoice::Undated || ($l['policy']['billing_anchor']['expiry'] ?? null) !== $d->provider_expires_at?->format('Y-m-d')) {
            return self::without('unavailable', 'unknown');
        }
        // Billing can retain an annual price through a catalogue outage. A forecast needs current term evidence.
        $facts = OfferState::savedFacts($l['tld']?->catalogue_facts);
        if ($next->none !== null || !$l['catalogue'] || !$facts?->fresh($now) || !$facts->safeRenewal() || !$facts->supports('renew', 1)) {
            return self::without('term_unavailable', 'unknown');
        }
        $offer = $l['catalogue']->holding(AccountBindings::binding($l['account']), $l['tld'], $l['prices']);
        if (!$offer['retail']) { return self::without('unavailable', 'unknown'); }
        $issue = max($next->dates['issue'], $now->format('Y-m-d'));
        $due = $next->dates['due'];
        try { $day = self::cardDay($l, $offer['retail']->retail, $issue, $due); $charge = $day === null ? 'none' : 'planned'; }
        catch (\Exception) { $day = null; $charge = 'unknown'; }
        return ['state'=>'planned', 'reason'=>null, 'planned_issue'=>$issue, 'planned_due'=>$due,
            'planned_charge'=>$day, 'charge_state'=>$charge];
    }

    private static function cardDay(array $l, string $retail, string $issue, string $due): ?string
    {
        $s = $l['service'];
        if ($s->subscription_id || $s->currency_code !== 'USD' || !RenewalAutoPay::ready($s)) { return null; }
        $gross = NativeDomainGuard::gross($retail, HoldingNativeLocks::tax($s->user));
        if (DomainBilling::usesCredit($l, PricingRule::minor($gross))) { return null; }
        $gateway = $s->billingAgreement->gateway;
        $stripe = AccountPageReads::get(__METHOD__, $gateway->id.'|'.$s->user_id, static function () use ($gateway, $s): ?StripeGateway {
            $stripe = StripeGateway::checked($gateway);
            if (!$stripe->takesPayments()) { return null; }
            $stripe->generation($s->user); // Issuing must be able to freeze this owner's consent.
            return $stripe;
        });
        if (!$stripe) { return null; }
        $invoice = new Invoice(['user_id'=>$s->user_id, 'currency_code'=>'USD', 'status'=>Invoice::STATUS_PENDING, 'due_at'=>$due]);
        $invoice->setRelation('user', $s->user);
        $schedule = AutoPayAuthorization::schedule($stripe, $invoice, $l['domain'], $l['domain']->registrar_key);
        return $schedule === null ? null : ($schedule ? $schedule['timing']['day'] : $issue);
    }
}
