<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal\Cycle;
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\{Domain};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Support\FreshTransaction;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffHoldingReview;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReviewRefused;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
/** Local billing preference. Issued invoices and registrar settings retain their own authority. */
final readonly class OwnerAutoRenew
{
    public function __construct(private Clock $clock) {}
    public static function available(array $l): bool
    {
        $d=$l['domain'];$service=$l['service']??$d->service;
        return !$d->adoptionPending() && $d->billing_managed && $d->status==='active'
            && $d->provider_expires_at!==null && $service?->status==='active' && !RenewalStop::blocked($l) && !RenewalRedemption::current($d);
    }
    public function set(User $actor,int $id,bool $enabled): void
    {
        OperationClaims::outside();$seed=Domain::findOrFail($id);
        FreshTransaction::run(function()use($actor,$seed,$enabled):void {
            $l=HoldingLocks::take($seed);$d=$l['domain'];
            if((int)$actor->id!==(int)$l['user']->id) {
                throw new \DomainException('Domain renewal is unavailable.');
            }
            if(!self::available($l)){throw new \DomainException('Auto-renew cannot be changed for this domain.');}
            $this->save($l,$actor,$enabled);
        });
    }
    public static function staffOffRefusal(array $l): ?string
    {
        return RenewalStop::ownerOff($l) || $l['staff']?->hasPermission(StaffHoldingReview::permission('stop'))
            ? null : 'You cannot turn off auto-renew. Ask domain staff with permission to turn off renewal invoices.';
    }
    public function offForStaffLocked(array $l): void
    {
        if (RenewalStop::ownerOff($l)) { return; }
        if (($l['advisory']??true) || DB::transactionLevel()!==1) { throw new \LogicException('Staff changes require holding locks.'); }
        if ($refusal=self::staffOffRefusal($l)) { throw new StaffReviewRefused($refusal); }
        $this->save($l,$l['staff'],false);
    }
    private function save(array $l,User $actor,bool $enabled): void
    {
        $d=$l['domain'];
        if($enabled===!RenewalStop::ownerOff($l)){return;}
        if(!$d->update(['renewal_policy'=>[...($d->renewal_policy??[]),'owner_auto_renew'=>$enabled]])){throw new \DomainException('Auto-renew could not be saved.');}
        Audit::append($d->id,'owner_auto_renew',['actor_id'=>(int)$actor->id,
            'before_revision'=>$enabled?'off':'on','after_revision'=>$enabled?'on':'off',
            'data'=>['enabled'=>$enabled],'at'=>$this->clock->now()],null,'domain',(int)$d->user_id);
    }
}
