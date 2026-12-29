<?php
// Adapted from Enom 444f31c/b561b9f Services/DomainBilling.php; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal\Cycle;

use App\Models\{Invoice, InvoiceItem, User};
use Illuminate\Support\Facades\{Cache,DB};
use Paymenter\Extensions\Servers\Domains\Catalogue\{Pricing, Pricing\CurrentCost, Retail, TermSupport};
use Paymenter\Extensions\Servers\Domains\{Contracts\Clock, Renewal\BillingCalendar, Renewal\PaymentClearance, Renewal\PaymentClearanceFailure};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Contracts\ChangeReason;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{ChangeAccess, ChangeReference, OwnerFormStale};
use Paymenter\Extensions\Servers\Domains\Money\MoneyDecisions;
use Paymenter\Extensions\Servers\Domains\Money\Complimentary\{AccountComplimentaryRenewals, ComplimentaryInvoices};
use Paymenter\Extensions\Servers\Domains\Money\Native\{InvoiceDescription, MoneyOutcome, MoneyRequest};
use Paymenter\Extensions\Servers\Domains\Operations\Work\{RuntimeCandidates, RuntimeIneligible, RuntimeReason};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{BusinessSetting, SettingsInventory};
use Paymenter\Extensions\Servers\Domains\Support\{AccountPageReads, FreshTransaction};
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Money\Allocations\{AccountCredit, Posting};
use Paymenter\Extensions\Servers\Domains\Holding\Adoption\AdoptionRenewalEligibility;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAdmission;
use Paymenter\Extensions\Servers\Domains\Renewal\{RenewalCode, RenewalEligibility, RenewalPhase};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationClaims, Operations};
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalReplacements;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAuthority;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalRefused;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Accounts;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{LateRenewal, Profiles};
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingAnchor;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;

/** Native renewal debts and collection. Late debt requires fresh reads; only execution can dispatch. */
final class DomainBilling
{
    public const RENEWAL_OFF='Renewal is off for this adopted registration.';
    public const HORIZON_EXCEEDED='Renewal term exceeds the registry horizon.';
    public const OBLIGATION_REVIEW='Existing renewal obligation requires review.';
    public function __construct(private readonly AccountBindings $bindings, private readonly NativeDomainGuard $native, private readonly Clock $clock, private readonly ?\Paymenter\Extensions\Servers\Domains\Catalogue\Capabilities $catalogue = null) {}

    /** A null actor selects scheduled billing, skipped on native cancellation; manual billing requires the current owner. */
    /** @param ?array{expiry:mixed,total:mixed} $shown what the owner's form showed: the invoice is for that expiry and total, or there is none */
    public function invoice(int $domainId, ?User $actor = null, ?int $years = null, ?array $shown = null): ?Invoice
    {
        OperationClaims::outside(); $seed = Domain::findOrFail($domainId);
        if ($actor && (int)$actor->id !== (int)$seed->user_id) { throw new \DomainException('Domain renewal is unavailable.'); }
        $late = $this->lateQuote($seed, $actor !== null, $years);
        if ($late === MoneyOutcome::Deferred) { return null; }
        $issue = function (array $l) use ($actor, $years, $late, $shown): ?Invoice {
            if ($actor && (int)$actor->id !== (int)$l['user']->id) { throw new \DomainException('Domain renewal is unavailable.'); }
            $manual = $actor !== null;
            $plan = $this->plan($l, $manual, $years, $late, $shown);
            if (!$plan || isset($plan['invoice'])) { return $plan['invoice'] ?? null; }
            // A late renewal shows no total.
            if ($shown !== null && $shown['total'] !== ($late === null ? ($plan['amount'] ?? '0.00') : null)) { throw new OwnerFormStale; }
            if ($l['domain']->price_mode === 'complimentary') {
                return AccountComplimentaryRenewals::issue($l, $plan['years'], $plan['calendar'], $this->clock, $late);
            }
            return $this->issue($l, $plan, $manual, $late)[0];
        };
        if ($actor !== null) { return PaymentClearance::manual((int) $seed->user_id, fn () => $issue(HoldingLocks::take($seed, catalogue: $this->catalogue))); }
        $decision = MoneyDecisions::run(new MoneyRequest($seed), function (array $l) use ($issue): ?Invoice {
            // An explicit composition reads the same already locked catalogue rows as the native entry point.
            if ($this->catalogue !== null) { $l['offer'] = $this->catalogue->holding(AccountBindings::binding($l['account']), $l['tld'], $l['prices']); }
            return $issue($l);
        }, PaymentClearance::transaction((int) $seed->user_id));
        if ($decision->error instanceof PaymentClearanceFailure && $decision->error->openInvoices !== null) { return null; }
        if ($decision->error !== null) { throw $decision->error; }
        return $decision->value;
    }

    /** What the next billing scan could issue with the owner's stop lifted. Only the copy is changed. */
    public function afterEnabling(array $l, array $dates): ?array
    {
        $now = $this->clock->now();
        if (!BillingCalendar::reached($dates['issue'], $now)) { return null; }
        $d = $l['domain'] = clone $l['domain'];
        $d->renewal_policy = [...($d->renewal_policy ?? []), 'owner_auto_renew'=>true];
        if (self::expired($d, $now)) { throw new RuntimeIneligible(RuntimeReason::OutsideCalendar); }
        if ($reason = RuntimeCandidates::billingReason($d)) { throw new RuntimeIneligible($reason); }
        try { $plan = $this->plan($l, false, 1, checked: true); }
        catch (RuntimeIneligible $e) {
            // The issue day has arrived but the scan cannot give enough notice. Check the manual route before offering it.
            if ($e->reason !== RuntimeReason::OutsideCalendar) { throw $e; }
            $last = BillingCalendar::lastDay($d, $now->getTimezone());
            if (BillingCalendar::passed($last, $now)) { throw $e; }
            try {
                $this->plan($l, true, 1, checked: true);
                RenewalCycles::nextCleared($l);
                $available = true;
            } catch (\DomainException) { $available = false; }
            return ['renew_now_by'=>$last, 'renew_now_available'=>$available];
        }
        if (!$plan || isset($plan['invoice'])) { return null; }
        RenewalCycles::nextCleared($l);
        $total = PricingRule::minor($plan['amount'] ?? '0.00');
        $credit = self::usesCredit($l, $total) ? $total : 0;
        return ['invoice'=>['years'=>1, 'expiry'=>$plan['calendar']['expiry'], 'due'=>$plan['calendar']['due'],
            'expected_expiry'=>TermSupport::extend($d->provider_expires_at, 1)->format('Y-m-d'),
            'currency'=>'USD', 'total_minor'=>$total, 'credit_minor'=>$credit, 'due_minor'=>$total - $credit,
            'auto_pay_possible'=>$total > $credit && RenewalAutoPay::ready($l['service'])]];
    }

    /** Scheduled billing applies credit only if it pays the full balance. */
    public static function usesCredit(array $l, int $remaining): bool
    {
        return $remaining > 0 && config('settings.credits_auto_use', true) && $l['credit']
            && PricingRule::minor($l['credit']->amount) >= $remaining;
    }

    public function previewChecked(Domain $seed, int $actor, array $input): array
    {
        return $this->checked($seed, $actor, CheckedRenewal::term($input));
    }

    public function submitChecked(Domain $seed, int $actor, ChangeReference $ref, CheckedRenewal $approved): array
    {
        return $this->checked($seed, $actor, $approved->years, $ref, $approved);
    }

    private function checked(Domain $seed, int $actor, int $years, ?ChangeReference $ref = null, ?CheckedRenewal $approved = null): array
    {
        $saved = false;
        $decision = function () use ($seed, $actor, $years, $ref, $approved, &$saved): array {
            $l = HoldingLocks::take($seed, $actor, catalogue: $this->catalogue);
            if ($actor !== (int)$l['user']->id) {
                ChangeAccess::permission($l['staff'], 'admin.invoices.create');
                if (!$l['staff']->hasPermission('admin.invoices.view')) { ChangeReason::Permission->stop(); }
            }
            if ($approved && ($receipt = $approved->replay($l, $actor, $ref))) { return $receipt; }
            $d = $l['domain'];
            $now = $this->clock->now();
            if ($d->price_mode !== 'standard' || !$d->provider_expires_at || self::expired($d, $now)
                || RenewalRedemption::current($d)) { ChangeReason::RenewalUnavailable->stop(); }
            $plan = $this->plan($l, true, $years, checked: true);
            $preview = CheckedRenewal::review($l, $actor, $years, $plan, $now, $approved);
            if (!$approved) { return $preview; }
            if (isset($plan['existing'])) {
                [$invoice, $op] = [$plan['invoice'], $plan['existing']];
            } else {
                [$invoice, $op] = $this->issue($l, $plan, true, null, $actor, $ref);
                // Midnight can fall between approval and the insert. The sweep uses the saved order time.
                $op->refresh();
                $early = RenewalCycles::unpaidCloseAt($plan['calendar']['issue'], $now) !== null;
                if (($op->policy['calendar'] ?? null) !== $plan['calendar'] || $early !== (RenewalCycles::earlyCloseAt($op, $now) !== null)) {
                    ChangeReason::BillingChanged->stop();
                }
            }
            $result = $approved->record($l, $actor, $ref, $invoice, $op, $now);
            $saved = true;
            return $result;
        };
        try { return PaymentClearance::withoutCancellation((int)$seed->user_id, $decision); }
        catch (\Exception $error) {
            if ($saved) { ChangeReason::OutcomeUnavailable->stop(); }
            throw $error;
        }
    }

    /** Resolve the invoice or quote under the writer locks. Checked decisions never repair a prior request. */
    private function plan(array $l, bool $manual, ?int $years, ?array $late = null, ?array $shown = null, bool $checked = false): ?array
    {
        $d = $l['domain'];
        if ($l['identity_source']['kind'] === 'adoption') { HoldingAnchor::resolve($l); }
        if (RenewalStop::adopted($l)) {
            if ($manual) { throw new \DomainException(self::RENEWAL_OFF); }
            return null;
        }
        // A native cancellation disables scheduled billing without touching retained debts.
        if (!$manual && RenewalStop::stopped($l)) { return null; }
        if (!$d->provider_expires_at) { throw new RuntimeIneligible(RuntimeReason::MissingAnchor); }
        if ($shown !== null && $shown['expiry'] !== $d->provider_expires_at->format('Y-m-d')) { throw new OwnerFormStale; }
        $key = RenewalCycles::key($d);
        // Issued debt keeps its calendar, term and amount through later configuration changes.
        $existing = $l['operations']->filter(fn ($op) => $op->operation_key === $key || str_starts_with($op->operation_key, $key.':replacement:'))->last();
        if ($existing && !$checked) { RenewalReplacements::recover($existing, $l, $this->clock); }
        if ($existing && !RenewalCycles::replacementCandidate($existing, $d)) {
            // Only a restore helps in redemption, so an old Renew now form is not sent on to the invoice.
            if ($manual && RenewalRedemption::current($d)) { throw new RenewalRefused(RenewalCode::Restore); }
            if ($manual && self::expired($d, $this->clock->now()) && (!isset($existing->policy['renewal']['late']) || RenewalCycles::expiredInvoice($existing, $this->clock->now()))) { throw new RuntimeIneligible(RuntimeReason::OutsideCalendar); }
            return ['existing'=>$existing, 'invoice'=>self::existingInvoice($existing, $l, $checked ? null : $years)];
        }
        $years ??= 1;
        // Scheduled renewals stay annual; longer terms are owner requests only.
        if (!$manual && $years !== 1) { throw new \DomainException('Scheduled renewals are annual.'); }
        $calendar = $this->requireRequest($l, $manual, $years, $late !== null);
        $terms = self::renewalTerms($l, $this->clock->now(), $late !== null);
        if (!$manual && !($terms[$years]['available'] ?? false)) { return null; }
        $cap = TermSupport::cap($terms, $years);
        $term = $terms[$years]['rule'];
        if($d->price_mode==='complimentary'){
            if($late!==null&&($l['stamp']!==$late['stamp']||$late['valid_until']<=$this->clock->now()->modify('+25 seconds'))){throw new \DomainException('Renewal quote changed. Try again.');}
            return compact('calendar', 'years');
        }
        if ($late !== null && ($l['stamp'] !== $late['stamp'] || $late['valid_until'] <= $this->clock->now()->modify('+25 seconds') || !LateRenewal::accepted(AccountBindings::binding($l['account'])))) { throw new \DomainException('Renewal quote changed. Try again.'); }
        $annual = $this->native->quote($l);
        $price = $years > 1 ? self::termPrice($l, $years, Pricing::rule($l['tld'])) : $annual;
        if ($late !== null) { $price = LateRenewalQuote::price($l, $late, $price); }
        $amount = PricingRule::total($price['annual_gross'], $years);
        return compact('calendar', 'years', 'cap', 'term', 'annual', 'price', 'amount');
    }

    /** Only the chosen plan reaches the service projection and invoice insert. @return array{Invoice, Operation} */
    private function issue(array $l, array $plan, bool $manual, ?array $late, ?int $checkedActor = null, ?ChangeReference $ref = null): array
    {
        $d = $l['domain']; $s = $l['service'];
        ['calendar'=>$calendar, 'years'=>$years, 'amount'=>$amount, 'term'=>$term, 'cap'=>$cap, 'price'=>$price] = $plan;
        // The service keeps its normal annual price even when this invoice uses another bracket.
        if ($this->native->project($l) !== $plan['annual']) { throw new OwnerFormStale; }
        return RenewalCycles::issue($l, function (string $key) use ($d, $s, $l, $manual, $calendar, $years, $amount, $term, $cap, $late, $price, $checkedActor, $ref): array {
            $invoice = new Invoice(['user_id' => $s->user_id, 'currency_code' => 'USD', 'status' => Invoice::STATUS_PENDING, 'due_at' => $calendar['due']]);
            $invoice->send_create_email = false;
            if (!$invoice->save()) { throw new \DomainException(self::OBLIGATION_REVIEW); }
            $item = $invoice->items()->create(['reference_type' => null, 'reference_id' => null, 'quantity' => 1, 'price' => $amount,
                'description' => InvoiceDescription::renewal($d->domain, $d->provider_expires_at, $years)]);
            if (!$item->exists) { throw new \DomainException(self::OBLIGATION_REVIEW); }
            $cost = $l['offer']['cost']?->total ?? null;
            if ($term === null) { $cap = $cost !== null && $years === 1 ? ['amount' => PricingRule::decimal(PricingRule::units($cost), 4), 'currency' => 'USD'] : null; }
            if ($late !== null) { $cap = $late['cost']; }
            $operation = Operations::issue(['domain_id' => $d->id, 'service_id' => $s->id, 'server_id' => $d->server_id,
                'registrar_key' => $d->registrar_key, 'account_fingerprint' => $d->account_fingerprint, 'authority_generation' => $d->authority_generation,
                'invoice_id' => $invoice->id, 'invoice_item_id' => $item->id, 'operation_key' => $key, 'action' => 'renew', 'term' => $years,
                'authorized_by'=>$checkedActor, 'funding_basis' => 'paid_invoice', 'state' => 'waiting', 'base_expires_at' => $calendar['expiry'], 'expected_expires_at' => TermSupport::extend($d->provider_expires_at, $years)->format('Y-m-d'),
                'policy' => ['calendar' => $calendar, 'price' => $price, 'renewal' => ['confirmed_revision' => $d->confirmed_revision,
                    ...($ref ? ['reference'=>$ref->hex] : []),
                    'provider_domain_id' => $d->provider_domain_id, 'cost_cap' => $cap, ...($term !== null ? ['term_rule' => $term] : []), ...($late !== null ? ['late' => ['expiry' => $late['expiry'], 'deadline' => $late['deadline']]] : []), 'term' => $years, 'product_id' => (int) $s->product_id, 'annual_plan_id' => (int) $s->plan_id,
                    'user_id' => (int) $s->user_id, 'order_id' => (int) $s->order_id]], 'payload' => []]);
            if ($price['staff_alert'] !== null || $price['retained']) {
                $d->update(['observation' => [...($d->observation ?? []), 'renewal_price_alert' => ['operation_key' => $key,
                    'code' => $price['staff_alert'] ?? 'unknown_margin', 'at' => $this->clock->now()->format(DATE_ATOM)]]]);
            }
            // Match native renewal credit policy; HoldingLocks already locked the invoice-currency credit row.
            // A late order showed no total, so its customer pays the invoice after seeing it.
            $remaining = PricingRule::minor($invoice->fresh()->remaining);
            // A checked order authorizes the invoice alone, even with sufficient account credit.
            if ($checkedActor === null && ($late === null || !$manual) && self::usesCredit($l, $remaining)) {
                AccountCredit::post($l, Posting::autoPay((int) $invoice->id, $remaining));
            }
            (new AutoPayAuthorization($this->clock))->issued($operation, $invoice->fresh(), $l, !$manual);
            // Core's "new invoice" mail and bell row were held back above because the line did not exist yet. Send them once
            // the invoice commits, unless credit or Auto Pay already paid it (the paid mail covers that). The bill stands
            // by then, so a failed notice is reported and does not fail the billing that already committed.
            $id = $invoice->id;
            DB::afterCommit(static function () use ($id): void {
                try {
                    $issued = Invoice::find($id);
                    if ($issued && $issued->status === Invoice::STATUS_PENDING) { event(new \App\Events\Invoice\Finalized($issued, true)); }
                } catch (\Throwable $error) {
                    report(new \RuntimeException("The new invoice notice for renewal invoice {$id} failed. The invoice is still due.", previous: $error));
                }
            });
            return [$invoice->fresh(), $operation];
        });
    }

    /** Fetch late evidence outside invoice locks. A deferred capture stops issuance until the billing scan revisits it. */
    private function lateQuote(Domain $d,bool $manual,?int $years): array|MoneyOutcome|null
    {
        if(!DomainBilling::expired($d,$this->clock->now())){return null;}
        $capture=function(array $l)use($manual,$years):?array{
            $d=$l['domain'];
            if(!$manual&&RenewalStop::stopped($l)){return null;}
            // Existing payable debt keeps its frozen terms, even when the feature is switched off.
            if($l['operations']->contains(fn($op)=>$op->action==='renew'&&$op->base_expires_at==$d->provider_expires_at&&!RenewalCycles::replacementCandidate($op, $d))){return null;}
            $b=AccountBindings::binding($l['account']);
            if(!self::late($l,$this->clock->now())||($years!==null&&$years!==1)){throw new RuntimeIneligible(RuntimeReason::OutsideCalendar);}
            $this->requireRequest($l,$manual,1,true);
            return [$b,$l['stamp'],new \Paymenter\Extensions\Servers\Domains\Renewal\RenewalRequest($d->id,$d->authority_generation,$d->confirmed_revision,$d->provider_expires_at->format('Y-m-d'),$d->provider_domain_id,manual:$manual)];
        };
        if($manual){$captured=FreshTransaction::run(fn()=>$capture(HoldingLocks::take($d,catalogue:$this->catalogue)));}
        else{
            $decision=MoneyDecisions::run(new MoneyRequest($d),function(array $l)use($capture):?array{
                if($this->catalogue!==null){$l['offer']=$this->catalogue->holding(AccountBindings::binding($l['account']),$l['tld'],$l['prices']);}
                return $capture($l);
            });
            if($decision->error!==null){throw $decision->error;}
            if($decision->outcome===MoneyOutcome::Deferred){return MoneyOutcome::Deferred;}
            $captured=$decision->value;
        }
        if($captured===null){return null;}
        [$b,$stamp,$request]=$captured;
        // The billing cursor wraps every tick. Reserve a short retry window before optional scheduled reads.
        $retry='domains.late-quote.'.hash('sha256',$d->id.':'.$b->fingerprint.':'.$d->authority_generation.':'.$d->confirmed_revision.':'.$d->provider_expires_at->format('Y-m-d'));$now=$this->clock->now()->getTimestamp();
        if(!$manual){
            if((int)Cache::get($retry,0)>$now){throw new RuntimeIneligible(RuntimeReason::OutsideCalendar);}
            Cache::put($retry,$now+900,900);
        }
        $a=LateRenewal::admission($b);
        $decision=(new RenewalAdmission(new RenewalAuthority($this->bindings,$this->clock,$this->catalogue),$this->bindings,$a,$this->clock))->check($request);
        $stamp=RenewalRedemption::save($d,$request,$decision->status,$this->clock->now(),$stamp);
        if(!$decision->allowed()||$decision->status!==\Paymenter\Extensions\Servers\Domains\Data\RenewalStatus::Grace||!$decision->cost||!$decision->renewalUntil||!$decision->providerExpiry){
            // Renew now names a redemption read as the paid renewal does. Scheduled billing skips it quietly.
            if($manual&&$decision->code===RenewalCode::Restore){throw new RenewalRefused(RenewalCode::Restore);}
            throw new RuntimeIneligible(RuntimeReason::OutsideCalendar);
        }
        return ['stamp'=>$stamp,'valid_until'=>$decision->validUntil,'expiry'=>$decision->providerExpiry,'deadline'=>$decision->renewalUntil->format(DATE_ATOM),
            'cost'=>['amount'=>$decision->cost->amount,'currency'=>'USD']];
    }

    /** Read-only eligibility shared by billing, owner previews and notices; writer callers hold HoldingLocks. */
    public static function requireAuthority(array $l,AccountBindings $bindings,bool $manual=false):void
    {
        $d=$l['domain'];
        if (RenewalOwnership::blocked($d)) { throw new RuntimeIneligible(RuntimeReason::LifecycleNotReady); }
        AdoptionRenewalEligibility::requireBilling($d);
        if($l['advisory']??false){$bindings->requireProcessing(AccountBindings::binding($l['account']),$l['server'],$l['account']);}
        else{$bindings->requireProcessingLocked($l['server'],$l['account']);}
        match (RenewalEligibility::decide($l, RenewalPhase::Issue, manual: $manual)) {
            RenewalCode::Paused => throw new RuntimeIneligible(RuntimeReason::SpendingPaused),
            RenewalCode::Prior => throw new \DomainException('Confirmed renewal anchor or prior outcome requires review.'),
            RenewalCode::Cost => throw new RenewalRefused(RenewalCode::Cost),
            RenewalCode::Authority => throw new RuntimeIneligible(RuntimeReason::LifecycleNotReady),
            default => null,
        };
    }

    /** The owner's read uses the same clock and catalogue as billing. */
    public function plannedRenewals(User $owner, array $domainIds): array
    { return PlannedRenewals::read($owner, $domainIds, $this->clock->now(), $this->catalogue); }

    /** The next scheduled renewal invoice, or why there is none. Read-only: invoice() proves the same again under its locks.
     * $l: HoldingLocks' rows, or the ones a batch read. $owned: a renewal for this expiry exists that billing won't replace (DomainStateInputs::ownedCycles for a batch).
     * With $l['service'] and $l['account'] it asks RenewalHold too. $timing: the site's invoice days, null when they can't be read. $now: billing's clock, in its own time zone. $bindings: as in refuses(). */
    public static function nextInvoice(array $l, bool $owned, ?array $timing, \DateTimeImmutable $now, ?AccountBindings $bindings = null): NextInvoice
    {
        $d = $l['domain'];
        $dates = $timing && $d->provider_expires_at ? BillingCalendar::dates($d->provider_expires_at, ...$timing) : null;
        $scheduled = $dates ? BillingCalendar::scheduled($dates, $d->registrar_key, $now, $d->price_mode === 'complimentary') : null;
        $hold = array_key_exists('service', $l) ? RenewalHold::of($l) : null;
        return new NextInvoice($scheduled ?? $dates, match (true) { $owned => NoInvoice::Owned,
            RenewalStop::stopped($l) || AdoptionRenewalEligibility::unproven($d) => NoInvoice::Off, $dates === null => $hold !== null ? NoInvoice::Held : NoInvoice::Undated, self::refuses($l, $now, $bindings) => NoInvoice::Refused,
            $scheduled === null => NoInvoice::Late, $hold !== null => NoInvoice::Held, default => null }, $hold, $d->price_mode === 'complimentary');
    }

    /** invoice()'s own checks for a new annual renewal, on the rows the caller read. Without the catalogue rows none is asked.
     * $bindings: $l is the whole locked holding, so its authority, its closed renewals and its price are asked too. */
    private static function refuses(array $l, \DateTimeImmutable $now, ?AccountBindings $bindings): bool
    {
        if (!array_key_exists('catalogue', $l)) { return false; }
        try {
            if ($bindings) {
                self::requireAuthority($l, $bindings); RenewalCycles::next($l);
                if ($l['domain']->price_mode === 'standard') { app(NativeDomainGuard::class)->quote($l); }
            }
            // An expired name keeps its own answer, Late.
            return RenewalOwnership::blocked($l['domain']) || !(self::renewalTerms($l, $now, self::expired($l['domain'], $now))[1]['available'] ?? false);
        } catch (RuntimeIneligible $stop) { return $stop->reason !== RuntimeReason::ProcessingOff; // Requests off pauses the invoice. It is no refusal of this renewal.
        } catch (\Throwable) { return true; }
    }

    /** Validate retained debt without changing the invoice or operation. Writers pass their locked rows. */
    public static function existingInvoice(Operation $op, array $l, ?int $years = null, bool $allowCancelled = false): Invoice
    {
        if(isset($op->policy['account_complimentary'])){
            if($years!==null&&$years!==(int)$op->term){throw new \DomainException('Complimentary term is fixed.');}
            ComplimentaryInvoices::require($op,$l);return $l['invoices']->firstWhere('id',$op->invoice_id);
        }
        [$invoice] = self::renewalLine($op, $l) ?? [null];
        if (!$invoice?->due_at || !$op->base_expires_at || !$op->expected_expires_at || ($years !== null && (int) $op->term !== $years)
            || (!$allowCancelled && $invoice->status === Invoice::STATUS_CANCELLED)
            || $op->base_expires_at?->format('Y-m-d') !== ($op->policy['calendar']['expiry'] ?? null)
            || $op->expected_expires_at?->format('Y-m-d') !== TermSupport::extend($op->base_expires_at, (int) $op->term)?->format('Y-m-d')
            || $invoice->due_at?->format('Y-m-d') !== ($op->policy['calendar']['due'] ?? null)) { throw new \DomainException(self::OBLIGATION_REVIEW); }
        return $invoice;
    }

    /** Retail rounds each year before multiplication. Freeze the selected row and its per-year tax basis. */
    private static function termPrice(array $l, int $years, array $rule): array
    {
        $row = $l['prices']->where('currency', 'USD')->sole('term', $years);
        $cost = CurrentCost::read($row);
        $total = Retail::quote($cost, $rule);
        $net = PricingRule::decimal(intdiv(PricingRule::minor($total), $years));
        return ['id' => $row->id, 'revision' => $row->revision, 'annual_net' => $net,
            'annual_gross' => NativeDomainGuard::gross($net, $l['tax']), 'currency' => 'USD', 'unit' => 'term_total',
            'retained' => false, 'staff_alert' => PricingRule::covers($total, $cost->total) ? null : 'below_cost'];
    }

    /** The invoice and line this renewal was issued as, null when either no longer belongs to it, to its domain or to its customer, or the amount changed.
     * Callers add what they need of dates, status and money. $alone: the invoice has no other line. @return ?array{Invoice, InvoiceItem} */
    public static function renewalLine(Operation $op, array $l, bool $alone = true): ?array
    {
        $invoice = $l['invoices']->firstWhere('id', $op->invoice_id); $item = $l['items']->firstWhere('id', $op->invoice_item_id);
        return $op->action === 'renew' && $op->funding_basis === 'paid_invoice' && $op->names($l['domain']) && $invoice && $item
            && (int) $invoice->user_id === (int) $l['service']?->user_id && $invoice->currency_code === 'USD'
            && (int) $item->invoice_id === (int) $invoice->id && $item->reference_type === null && $item->reference_id === null && (string) $item->quantity === '1'
            && (!$alone || $l['items']->where('invoice_id', $invoice->id)->count() === 1) && self::issuedLine($op, $item) ? [$invoice, $item] : null;
    }

    /** The renewal line still owes what was issued: the frozen annual price times the term, positive. */
    private static function issuedLine(Operation $op, InvoiceItem $item): bool
    { try { return PricingRule::minor($item->price) > 0 && PricingRule::minor($item->price) === PricingRule::minor(PricingRule::total((string) ($op->policy['price']['annual_gross'] ?? ''), (int) $op->term)); } catch (\InvalidArgumentException|\RuntimeException) { return false; } }

    /** Owner renewal form lines: each offered year with its total, first-year and later-year price, and new expiry.
     * Totals equal the invoice amount (annual price times years); renewal invoices after it stay annual.
     * Reads without a transaction or row locks. The writer repeats every check under HoldingLocks. */
    public function renewalChoices(Domain $d): array
    {
        $l = HoldingLocks::page($d, catalogue: $this->catalogue);
        $l['settings'] = $l['server']->settings()->orderBy('id')->get();
        RenewalCycles::next($l);
        $late = self::late($l, $this->clock->now());
        $this->requireRequest($l, true, $late ? 1 : null, $late);
        $support = self::renewalTerms($l, $this->clock->now(), $late);
        if ($late) { return ['terms' => ($support[1]['available'] ?? false) ? [1] : [], 'order_by' => null, 'late' => true]; }
        $annual = $l['domain']->price_mode==='complimentary'?'0.00':$this->native->quote($l)['annual_gross'];
        $terms = array_keys(array_filter($support, static fn (array $term) => $term['available']));
        $lines = [];
        foreach ($terms as $years) {
            $rate = $years === 1 || $l['domain']->price_mode === 'complimentary' ? $annual
                : self::termPrice($l, $years, $rule ??= Pricing::rule($l['tld']))['annual_gross'];
            $lines[$years] = TermSupport::lines($rate, $rate, $years) + ['expiry' => $support[$years]['expiry']];
        }
        return ['terms' => $terms, 'order_by' => BillingCalendar::lastDay($l['domain'], $this->clock->now()->getTimezone()),
            'lines' => $lines];
    }

    /** Renewal years for the locked holding, none after its last day unless the caller holds a late quote. Without a catalogue offer, only annual renewal is supported. */
    public static function renewalTerms(array $l, \DateTimeImmutable $now, bool $late = false): array
    {
        $d = $l['domain'];
        if (RenewalRedemption::current($d)) { throw new RenewalRefused(RenewalCode::Restore); }
        if (!TermSupport::annualBilling($d->tld) || BillingCalendar::passed(BillingCalendar::lastDay($d, $now->getTimezone()), $now) && !$late) { return []; }
        if (AdoptionRenewalEligibility::unproven($d)) { return []; }
        $terms = $l['catalogue']?->renewalTerms(AccountBindings::binding($l['account']), $l['tld'], $l['prices'], $d->provider_expires_at)
            ?? TermSupport::renewal(null, null, $d->provider_expires_at, $now);
        return AdoptionRenewalEligibility::annualOnly($d) ? array_intersect_key($terms, [1=>true]) : $terms;
    }

    /** New-debt eligibility only. Existing invoices keep their own dates and terms. */
    private function requireRequest(array $l, bool $manual, ?int $years = null, bool $late = false): array
    {
        self::requireAuthority($l, $this->bindings, $manual);
        $timing = BillingCalendar::timing();
        $expiry = $l['domain']->provider_expires_at ?? throw new RuntimeIneligible(RuntimeReason::MissingAnchor);
        $calendar = BillingCalendar::dates($expiry, ...$timing);
        // Scheduled invoices follow Registrar requests, checked with the authority above. An owner's early one follows the site's rule.
        if ($manual && BusinessSetting::value(SettingsInventory::EARLY_RENEWAL) !== true) { throw new RuntimeIneligible(RuntimeReason::BillingOff); }
        // No new invoice for a renewal that can't go out, site gate and the other environment included. Issued invoices stay payable; paid renewals wait with their reason.
        if (Accounts::holdsRenewalInvoices(AccountBindings::binding($l['account']))) { throw new RuntimeIneligible(RuntimeReason::BillingOff); }
        $now = $this->clock->now();
        $today = $now->format('Y-m-d');
        if (!$manual && !$late) {
            $calendar = BillingCalendar::scheduled($calendar, $l['domain']->registrar_key, $now, $l['domain']->price_mode === 'complimentary')
                ?? throw new RuntimeIneligible(RuntimeReason::OutsideCalendar);
        }
        if (!$late && ($today > BillingCalendar::lastDay($l['domain'], $now->getTimezone()) || !$manual && $today < $calendar['issue'])) { throw new RuntimeIneligible(RuntimeReason::OutsideCalendar); }
        $term = $years ?? 1;
        if (!TermSupport::valid($term) || TermSupport::beyondHorizon(TermSupport::extend($expiry, $term), $now)) {
            throw new \DomainException(self::HORIZON_EXCEEDED);
        }
        if ($late && $l['operations']->contains(fn ($op) => $op->action === 'renew' && $op->base_expires_at == $l['domain']->provider_expires_at && isset($op->policy['renewal']['late']))) { throw new RuntimeIneligible(RuntimeReason::OutsideCalendar); }
        if ($late) { $calendar['issue'] = $calendar['due'] = $today; }
        elseif ($manual) { $calendar['due'] = max($calendar['due'], $today); }
        return $calendar;
    }

    /** The domain expired and its account still takes late renewals. */
    public static function late(array $l, \DateTimeImmutable $now): bool
    {
        $d = $l['domain'];
        if (!self::expired($d, $now) || !Profiles::of($d->registrar_key)?->allowsLate($d->tld, $d->provider_expires_at->format('Y-m-d'), $now)) {
            return false;
        }
        $accepted = static fn() => LateRenewal::accepted(AccountBindings::binding($l['account']));
        return isset($l['account_facts']) ? AccountPageReads::get(__METHOD__, (int)$d->server_id, $accepted) : $accepted();
    }

    public static function expired(Domain $domain, \DateTimeImmutable $now): bool { return BillingCalendar::reached($domain->provider_expires_at?->format('Y-m-d'), $now); }
}
