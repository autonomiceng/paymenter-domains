<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal\Cycle;
use Paymenter\Extensions\Servers\Domains\Holding\Adoption\AdoptionRenewalEligibility;
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\{ChangeReason, Clock};
use Paymenter\Extensions\Servers\Domains\{Models\Domain, Holding\Retention\DepartureChecks, Renewal\BillingCalendar};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Support\FreshTransaction;
use Paymenter\Extensions\Servers\Domains\Management\Changes\ChangeReference;
use Paymenter\Extensions\Servers\Domains\Renewal\PaymentClearance;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffHoldingReview;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReviewRefused;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
/** Local billing preference. Turning it off cancels the unpaid renewal invoice; paid renewals and registrar settings keep their own authority. */
final readonly class OwnerAutoRenew
{
    public function __construct(private Clock $clock) {}
    public static function available(array $l): bool
    {
        $d=$l['domain'];$service=$l['service']??$d->service;
        return !$d->adoptionPending() && !AdoptionRenewalEligibility::unproven($d) && $d->billing_managed && $d->status==='active'
            && $d->provider_expires_at!==null && $service?->status==='active' && !RenewalStop::blocked($l) && !RenewalRedemption::current($d);
    }
    /** Only the native end-of-period request goes. The owner's saved choice stays as it was. */
    public static function canKeep(array $l,?array $timing,\DateTimeImmutable $now): bool
    {
        $d=$l['domain'];
        return $timing && $d->provider_expires_at && $d->status==='active' && ($l['service']??$d->service)?->status==='active'
            && RenewalStop::offReason($l)==='cancellation' && !RenewalStop::blocksRenewal($l) && !DepartureChecks::suspected($d)
            && BillingCalendar::scheduled(BillingCalendar::dates($d->provider_expires_at,...$timing),$d->registrar_key,$now,$d->price_mode==='complimentary')!==null;
    }
    public function keep(User $owner,int $id): void
    {
        OperationClaims::outside();$seed=Domain::findOrFail($id);
        FreshTransaction::run(function()use($seed,$owner):void {
            $l=HoldingLocks::take($seed);$d=$l['domain'];
            if(!$owner->is($l['user'])||!self::canKeep($l,BillingCalendar::timing(),$this->clock->now())
                ||!$l['cancel']->where('service_id',$d->service_id)->sole()->delete()){throw new \DomainException('Service cancellation changed.');}
        });
    }
    public function set(User $actor,int $id,bool $enabled): void
    {
        OperationClaims::outside();$seed=Domain::findOrFail($id);
        $check=function(array $l)use($actor,$enabled):?\Closure {
            if((int)$actor->id!==(int)$l['user']->id) {
                throw new \DomainException('Domain renewal is unavailable.');
            }
            if(!self::available($l)){throw new \DomainException('Auto-renew cannot be changed for this domain.');}
            // Nothing to save, so an old form can't cancel what the customer ordered after turning it off.
            return $enabled===!RenewalStop::ownerOff($l)?null:fn()=>$this->save($l,$actor,['enabled'=>$enabled]);
        };
        if(!$enabled){RenewalCycles::turnOff($seed,$this->clock,$check);return;}
        FreshTransaction::run(static function()use($seed,$check):void {
            if($save=$check(HoldingLocks::take($seed))){$save();}
        });
    }
    public function submitChecked(User $actor, Domain $seed, ChangeReference $ref, CheckedAutoRenew $approved): array
    {
        $saved = false;
        try {
            return PaymentClearance::withoutCancellation((int)$seed->user_id, function () use ($actor, $seed, $ref, $approved, &$saved): array {
                $l = HoldingLocks::take($seed, (int)$actor->id);
                $choice = $approved->check($l, (int)$actor->id, $ref);
                if (isset($choice['event_id'])) { return $choice; }
                if (!$approved->enabled) { RenewalCycles::closeForOffLocked($l, $this->clock, changing: true); }
                $id = $this->save($l, $actor, $choice, $ref, $approved->digest());
                $saved = true;
                return ['event_id'=>$id] + $choice;
            });
        } catch (\Exception $error) {
            // A failure in commit or a callback after commit is not evidence that nothing changed.
            if ($saved) { ChangeReason::OutcomeUnavailable->stop(); }
            throw $error;
        }
    }

    /** When the owner's choice last changed, from its audit row. */
    public static function changedAt(int $domain): ?CarbonImmutable
    {
        $at=DB::table(Audit::TABLE)->where(['subject_type'=>'domain','subject_id'=>$domain,'kind'=>'owner_auto_renew'])->max('occurred_at');
        return $at===null?null:CarbonImmutable::parse($at,'UTC');
    }
    public static function staffOffRefusal(array $l): ?string
    {
        return RenewalStop::ownerOff($l) || $l['staff']?->hasPermission(StaffHoldingReview::permission('stop'))
            ? null : 'You cannot turn off auto-renew. Ask domain staff with permission to turn off renewal invoices.';
    }
    /** Saves Off under the caller's money locks. The caller then runs RenewalCycles::closeOffUnpaid outside them. */
    public function offForStaffLocked(array $l): void
    {
        if (RenewalStop::ownerOff($l)) { return; }
        if (($l['advisory']??true) || DB::transactionLevel()!==1) { throw new \LogicException('Staff changes require holding locks.'); }
        if ($refusal=self::staffOffRefusal($l)) { throw new StaffReviewRefused($refusal); }
        $this->save($l,$l['staff'],['enabled'=>false]);
    }
    private function save(array $l,User $actor,array $choice,?ChangeReference $ref=null,?string $digest=null): int
    {
        $enabled = $choice['enabled'];
        $d=$l['domain'];
        if(!$d->update(['renewal_policy'=>[...($d->renewal_policy??[]),'owner_auto_renew'=>$enabled]])){throw new \DomainException('Auto-renew could not be saved.');}
        return Audit::append($d->id,'owner_auto_renew',['actor_id'=>(int)$actor->id,
            ...($ref === null ? [] : ['checked'=>$digest, 'reference'=>$ref->hex]),
            'before_revision'=>$enabled?'off':'on','after_revision'=>$enabled?'on':'off',
            'data'=>$choice,'at'=>$this->clock->now()],$ref?->eventKey,'domain',(int)$d->user_id);
    }
}
