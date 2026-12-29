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
            $methods = self::methods($domains->pluck('service')->filter(RenewalAutoPay::ready(...)));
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
                    'catalogue'=>$terms, 'tld'=>$tlds->get($key($d)), 'prices'=>$prices->get($key($d), []),
                    'methods'=>$methods, 'account_facts'=>$in->accountFacts()];
                try { $out[$id] = self::plan($rows, $in, $managed->has($id), $now); }
                catch (\DomainException|DecryptException|\InvalidArgumentException) { $out[$id] = self::without('unavailable', 'unknown'); }
            }
            return $out;
        });
    }

    private static function without(string $reason, string $state = 'none'): array
    {
        return ['state'=>$state, 'reason'=>$reason, 'planned_issue'=>null, 'planned_due'=>null] + self::charge($state);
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
        if ($next->none === NoInvoice::Late) {
            return DomainBilling::late($l, $now) ? self::without('late_renewal_check', 'unknown') : self::without('too_late');
        }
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
        try { $charge = self::card($l, $offer['retail']->retail, $issue, $due); }
        catch (\Exception) { $charge = self::charge('unknown'); }
        return ['state'=>'planned', 'reason'=>null, 'planned_issue'=>$issue, 'planned_due'=>$due] + $charge;
    }

    /** One local enrollment read per gateway for this batch of services. */
    private static function methods(\Illuminate\Support\Collection $services): array
    {
        $methods = [];
        foreach ($services->groupBy('billingAgreement.gateway_id') as $group) {
            $s = $group->first();
            $agreements = $group->pluck('billingAgreement')->keyBy('id');
            try {
                $stripe = StripeGateway::checked($s->billingAgreement->gateway);
                if (!$stripe->takesPayments()) { continue; }
                $stripe->generation($s->user);
                $verified = $stripe->verifiedMethods($s->user, $agreements);
                foreach ($agreements as $id => $agreement) { $methods[$id] = ($verified[$id] ?? false) ? $stripe : null; }
            } catch (\Exception) {
                foreach ($agreements as $id => $agreement) { $methods[$id] = null; }
            }
        }
        return $methods;
    }

    private static function charge(string $state, ?string $day = null, ?array $cover = null): array
    {
        return ['planned_charge'=>$day, 'charge_state'=>$state, 'credit_cover'=>$cover];
    }

    private static function card(array $l, string $retail, string $issue, string $due): array
    {
        $s = $l['service'];
        if ($s->subscription_id || $s->currency_code !== 'USD' || !$s->billing_agreement_id || !array_key_exists($s->billing_agreement_id, $l['methods'])) {
            return self::charge('none');
        }
        $stripe = $l['methods'][$s->billing_agreement_id];
        if (!$stripe) { return self::charge('unknown'); }
        $invoice = new Invoice(['user_id'=>$s->user_id, 'currency_code'=>'USD', 'status'=>Invoice::STATUS_PENDING, 'due_at'=>$due]);
        $invoice->setRelation('user', $s->user);
        $schedule = AutoPayAuthorization::schedule($stripe, $invoice, $l['domain'], $l['domain']->registrar_key);
        if ($schedule === null) { return self::charge('none'); }
        $day = $schedule ? $schedule['timing']['day'] : $issue;
        $total = PricingRule::minor(NativeDomainGuard::gross($retail, HoldingNativeLocks::tax($s->user)));
        if (!DomainBilling::usesCredit($l, $total)) { return self::charge('planned', $day); }
        return self::charge('none', cover: ['currency'=>'USD', 'balance_minor'=>PricingRule::minor($l['credit']->amount),
            'invoice_minor'=>$total, 'charge_without_credit'=>$day]);
    }
}
