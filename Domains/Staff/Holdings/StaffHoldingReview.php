<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Holdings;
use App\Models\User;
use Illuminate\Support\Facades\{Crypt,DB};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{DomainSnapshot,RequestBudget,RequestContext,RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Holding\HoldingWriter;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{HoldingObservationWork,ObservationProjection};
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain};
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalCycles;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\{RenewalAttempt,RenewalAuthority,RenewalReplacements};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\RetailLine;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationClaims, OperationEvent};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings,LiveReservations};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer;
use Paymenter\Extensions\Servers\Domains\Support\FreshTransaction;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\{HoldingAnchor, HoldingLocks};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReason;
/** Review a single holding. No catalogue publication; stop cancels the unpaid renewal invoice as the customer's switch does. */
final class StaffHoldingReview
{
    public const ACTIONS=['stop'=>'Turn off renewal invoices','resume'=>'Turn on renewal invoices','restored'=>'Confirm restore'];
    public const STAFF_REQUIRED='Current staff permissions required. Reload this page.';
    public const CHANGED='Holding changed. Reload this page and review it again.';
    public const HISTORY_FULL='Holding audit full or unavailable.';
    public const RESUME_UNPROVEN='Review confirmed domain ownership and billing status before resuming this holding.';
    public const RESTORE_OWED='A renewal of this holding is still open.';
    public const RESTORE_UNREAD='The registrar did not confirm the restored expiry.';
    public function __construct(private readonly Clock $clock){}
    public static function permission(string $action): string
    {if(!isset(self::ACTIONS[$action])){throw new \DomainException('Unknown holding action.');}return 'admin.domains.holdings.'.$action;}
    public static function stamp(array $l): string
    {
        // The page reads only these (HoldingNativeLocks), and the save must review the same ones.
        $l['operations']=$l['operations']->filter->openOrFunded();
        $ids=$l['operations']->pluck('invoice_id')->filter();$itemIds=$l['operations']->pluck('invoice_item_id')->filter();$service=$l['service'];
        $raw=static fn($rows)=>$rows->map(fn($r)=>$r->getRawOriginal())->values()->all();
        // Closure snapshots record a background observation, not a change in reviewed authority.
        $operations=$l['operations']->map(static function($op):array {
            $row=$op->getRawOriginal();$policy=$op->policy;
            if(in_array($op->action,['register','transfer'],true)){
                unset($policy['native_acquisition_closure'],$policy['native_acquisition_cancelled_at'],$row['updated_at']);
            }
            $row['policy']=$policy;return $row;
        })->values()->all();
        return hash('sha256',json_encode([$l['domain']->getRawOriginal(),$service->getRawOriginal(),$l['server']->getRawOriginal(),
            $l['account']->authorityStampAttributes(),$l['tld']->getRawOriginal(),$raw($l['prices']),$operations,
            $raw($l['cancel']->where('service_id',$service->id)),$raw($l['invoices']->whereIn('id',$ids)),
            $raw($l['items']->whereIn('id',$itemIds)),$raw($l['transactions']->whereIn('invoice_id',$ids)),
            is_int($l['tax'])?$l['tax']:$l['tax']->getRawOriginal(),config('settings.tax_enabled'),config('settings.tax_type')],JSON_THROW_ON_ERROR));
    }
    public static function ticket(int $actor,int $domain,string $action,string $stamp,Clock $clock): string
    {return Crypt::encryptString(json_encode(['actor'=>$actor,'domain'=>$domain,'action'=>$action,'stamp'=>$stamp,'key'=>bin2hex(random_bytes(16)),'until'=>$clock->now()->getTimestamp()+900],JSON_THROW_ON_ERROR));}
    /** Opens a staff review ticket: its facts, or null unless it is readable, for exactly these facts and within its 15 minutes. */
    public static function open(?string $ticket,array $for,int $now): ?array
    {
        try{$t=json_decode(Crypt::decryptString($ticket??''),true,8,JSON_THROW_ON_ERROR);}catch(\Exception){return null;}
        return array_map(static fn($k)=>$t[$k]??null,array_keys($for))===array_values($for)&&is_int($t['until']??null)&&$t['until']>$now&&$t['until']<=$now+900
            &&is_string($t['stamp']??null)&&is_string($t['key']??null)?$t:null;
    }
    public function run(User $actor,int $domain,string $action,string $ticket,string $reason): void
    {
        OperationClaims::outside();self::permission($action);$seed=Domain::findOrFail($domain);
        // No registrar call runs under the locks. The stamp in the ticket proves below that nothing changed since this read began.
        $read=$action==='restored'?$this->read($seed):null;
        $check=function(array $l)use($actor,$action,$ticket,$reason,$read):\Closure {
            $d=$l['domain'];$s=$l['service'];$staff=$l['staff'];
            if(!$staff||!$staff->hasPermission('admin.domains.view')||!$staff->hasPermission('admin.domains.manage')
                ||!$staff->hasPermission(self::permission($action))){throw new \DomainException(self::STAFF_REQUIRED);}
            if($action!=='restored'){StaffReason::require($reason);}
            [$t,$history]=self::verify($l,(int)$actor->id,$action,$ticket,$this->clock);
            $before=self::state($l);
            if($action!=='stop'){
                $binding=AccountBindings::binding($l['account']);$acquisitions=$l['operations']->whereIn('action',['register','transfer']);
                try{HoldingAnchor::resolve($l);}catch(\DomainException){throw new \DomainException(self::RESUME_UNPROVEN);}
                if($s->status!=='active'||$acquisitions->contains(fn($op)=>!HoldingAnchor::adopted($op,$l)&&($op->state!=='succeeded'||!RenewalAuthority::resolved($op,$d,$binding)))
                    ||$l['cancel']->where('service_id',$s->id)->contains(fn($r)=>!($r instanceof \App\Models\ServiceCancellation)||$r->type!=='end_of_period')){
                    throw new \DomainException(self::RESUME_UNPROVEN);}
            }
            return function()use($l,$d,$s,$staff,$t,$history,$before,$action,$reason,$read):void {
                if($action==='resume'){foreach($l['cancel']->where('service_id',$s->id)as$row){$row->delete();}}
                $expiry=$d->provider_expires_at;
                if($action==='restored'){$this->restore($l,$read);}
                else{$d->update(['renewal_policy'=>[...($d->renewal_policy??[]),'renewals_stopped'=>$action==='stop']]);}
                // No native Service write: retain its paid status and already-null expiry.
                $history[]=['key'=>$t['key'],'actor_id'=>(int)$staff->id,'action'=>$action,...($action==='restored'?[]:['reason'=>$reason]),'at'=>$this->clock->now()->format(DATE_ATOM),
                    'before'=>$before,'after'=>self::state($l)];
                $d->update(['renewal_policy'=>[...($d->renewal_policy??[]),'staff_holdings'=>$history]]);
                if($action==='restored'&&ObservationProjection::renewed($d,$expiry)){HoldingObservationWork::renewed($d,$this->clock->now());}
            };
        };
        if($action==='stop'){RenewalCycles::turnOff($seed,$this->clock,$check,(int)$actor->id);return;}
        FreshTransaction::run(static fn()=>$check(HoldingLocks::take($seed,(int)$actor->id))());
    }
    /** When staff last stopped renewals, from the holding's own history. */
    public static function stoppedAt(array $policy): ?\DateTimeImmutable
    {
        $at=collect($policy['staff_holdings']??[])->where('action','stop')->last()['at']??null;
        return $at===null?null:new \DateTimeImmutable($at);
    }
    /** The later date to confirm once staff restored this holding at the registrar. An unsettled renewal we sent there owns that date itself. */
    public static function restorable(array $l,\DateTimeImmutable $now): ?string
    {
        return $l['operations']->contains(fn($op)=>$op->action==='renew'&&in_array($op->state,OperationEvent::SENT,true)&&RenewalAttempt::of($op)->sealed())?null:ObservationProjection::restored($l['domain'],$now);
    }
    private function read(Domain $d): ?DomainSnapshot
    {
        try{
            $binding=AccountBindings::binding(Account::where('server_id',$d->server_id)->sole());
            $context=new RequestContext($binding,RequestOrigin::Interactive,$this->clock->now()->modify('+25 seconds'),new RequestBudget(5),$this->clock,Runtime::limiter());
            return LiveReservations::forConsumer(CallConsumer::Staff,fn()=>app(AccountBindings::class)->reader($binding->serverId)->readDomain($d->domain,$context))->evidence()->domain;
        }catch(\Exception){return null;}
    }
    /** Moves the confirmed date to the one staff reviewed, when the fresh read gives it for the same name and account and no renewal is open. */
    private function restore(array $l,?DomainSnapshot $read): void
    {
        $d=$l['domain'];$date=self::restorable($l,$this->clock->now())??throw new \DomainException(self::CHANGED);
        RenewalReplacements::restored($l,(int)$l['staff']->id,$this->clock);
        try{RenewalCycles::next($l);}catch(\DomainException){throw new \DomainException(self::RESTORE_OWED);}
        if($read?->owned!==true||$read->name!==$d->domain||$read->providerReference!==$d->provider_domain_id||substr((string)$read->expiry?->value,0,10)!==$date
            ||!hash_equals(AccountBindings::binding($l['account'])->fingerprint,$read->binding->fingerprint)){throw new \DomainException(self::RESTORE_UNREAD);}
        HoldingWriter::confirm($d,$date,$d->renewal_policy['billing_anchor']['operation_key']??null);
    }
    /** The 15-minute review key for this actor, holding and action, against the current locked rows. @return array{0:array,1:list<array>} */
    public static function verify(array $l,int $actorId,string $action,string $ticket,Clock $clock): array
    {
        $d=$l['domain'];
        $t=self::open($ticket,['actor'=>$actorId,'domain'=>(int)$d->id,'action'=>$action,'stamp'=>self::stamp($l)],$clock->now()->getTimestamp())
            ??throw new \DomainException(self::CHANGED);
        $history=$d->renewal_policy['staff_holdings']??[];
        if(!is_array($history)||!array_is_list($history)||count($history)>=100){throw new \DomainException(self::HISTORY_FULL);}
        if(array_filter($history,fn($r)=>($r['key']??null)===$t['key'])){throw new \DomainException(StaffSettingsReview::KEY_USED);}
        return [$t,$history];
    }
    private static function state(array $l): array
    {
        $d=$l['domain'];$s=$l['service'];return ['annual_gross'=>RetailLine::decimal($s->price),'currency'=>$s->currency_code,'expiry'=>$d->provider_expires_at?->format('Y-m-d'),
            'renewals_stopped'=>(bool)($d->renewal_policy['renewals_stopped']??false),
            'native_end_of_period'=>$s->cancellation()->where('type','end_of_period')->exists()];
    }
}
