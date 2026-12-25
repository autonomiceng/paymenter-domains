<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Accounts;
use Illuminate\Support\Facades\{DB,Schema};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{LoginRefused, ReadDeferred, RegistrarDown};
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\StaffAlert;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Paymenter\Extensions\Servers\Domains\{Contracts\Clock, Contracts\ReadLimiter, Money\MoneyDisplay};
use Paymenter\Extensions\Servers\Domains\Data\{Disposition,RequestBudget,RequestContext,RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{Accounts, RegistrarRegistry};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestCallLimit;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLive;
final readonly class RegistrarBalances
{
    public function __construct(private AccountBindings $bindings,private Clock $clock,private ReadLimiter $limiter) {}
    public function refresh(int $serverId): string
    {
        Staff::requireView();OperationClaims::outside();
        $a=Account::where('server_id',$serverId)->sole();
        if(!AccountReadBudget::claimBalance($a,'manual_due_at',$this->clock,60)){return 'rate_limited';}
        // Recheck current permission after the durable claim, immediately before any provider read.
        Staff::requireView();return $this->read($a,'manual',RequestOrigin::Interactive);
    }
    public function daily(Account $account): void
    {
        OperationClaims::outside();
        $binding=AccountBindings::binding($account);
        // While the registrar does not answer, this read is the test when no domain refresh took it: a minute after the test time,
        // through the same locked turn, so whoever comes second is refused. It is Test connection's balance-only read: every account can make it.
        $down=AccountReadBudget::down((int)$account->server_id);$now=$this->clock->now()->getTimestamp();$test=$down!==null&&$down['until']+60<=$now;
        if($down!==null&&$now-$down['since']>=3600){self::unanswered((int)$account->server_id,$down['since']);}
        if($down!==null&&!$test){return;}
        // TEST remains manual-only, except after a refused login: once a day until a read passes. Live reads need the reviewed account/site deployment, not a write opt-in.
        if(TestCatalogue::testDeployment($binding)&&!AccountReadBudget::balanceUnseen($account)&&!$test||($account->registrar_key==='enom'&&$account->environment==='live'&&!EnomLive::enabled($binding,'catalogue'))){return;}
        if(!\Paymenter\Extensions\Servers\Domains\Operations\FairDueScan::room(25)){return;}
        if($test){$this->read($account,'daily',RequestOrigin::Background,true);return;}
        $claimedUntil=AccountReadBudget::claimBalance($account,'daily_due_at',$this->clock,86400);
        if($claimedUntil!==null&&$this->read($account,'daily',RequestOrigin::Background)==='rate_limited'){
            AccountReadBudget::retryBalance($account,$claimedUntil,$this->clock->now()->getTimestamp());return;
        }
        self::alert($account,$this->clock->now());
    }
    private function read(Account $account,string $source,RequestOrigin $origin,bool $test=false): string
    {
        $binding=AccountBindings::binding($account);
        try{$reader=RegistrarRegistry::settings($binding)->balanceReader($this->bindings,$test?null:$account);}
        catch(\Throwable){BalanceReads::record($binding,null,$this->clock->now(),$source,'configuration_unavailable');return 'configuration_unavailable';}
        if(!\Paymenter\Extensions\Servers\Domains\Operations\FairDueScan::room(25)){return 'rate_limited';}
        $c=new RequestContext($binding,$origin,$this->clock->now()->modify('+25 seconds'),new RequestBudget(1),$this->clock,$test?AccountReadBudget::reading($this->limiter):($source==='daily'?AccountReadBudget::loginCheck($this->limiter):$this->limiter));
        $remaining=$c->budget->remaining();
        try{
            // Reserve the same per-login wire limiter used by the existing driver reads.
            $r=$c->withReservedWire(fn () => LiveReservations::forConsumer($source === 'manual' ? \Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer::Staff : \Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer::Balance, fn () => BalanceReads::read($reader,$c,$source)));
            if(!$r->evidence()->balance||$r->disposition!==Disposition::Accepted){return 'read_failed';}
            AccountReadBudget::saveLoginRefused($binding,null);return 'refreshed';
        }catch(\Throwable $e){if($e instanceof EnomTestCallLimit){return 'test_call_refused';}if($e instanceof LoginRefused){return 'read_failed';}if($e instanceof RegistrarDown){return 'not_answering';}if($e instanceof ReadDeferred){return 'rate_limited';}BalanceReads::recordRead($binding,$c,$remaining,$source,error:$e);return 'read_failed';}
    }
    /** The bell for a registrar that has not answered for an hour, once for each wait. Without $since the wait is over, and it marks the bell read. */
    public static function unanswered(int $server,?int $since=null): void
    {
        $title=(Accounts::displayName((string)Account::where('server_id',$server)->value('registrar_key'))??'The registrar').' is not answering';
        [$route,$link]=['filament.admin.pages.registrar-account',['account'=>$server]];
        if($since===null){StaffAlert::clear($title,$route,$link);return;}
        StaffAlert::send($title,(\App\Models\Server::whereKey($server)->value('name')?:'Registrar account').' has been waiting for at least an hour.',$route,Staff::VIEW,'down:'.$server.':'.$since,$link);
    }
    public static function fundsUrl(string $registrar,string $environment): string
    {
        // The public Enom refill instructions do not publish a stable deep link; use account home.
        $namesilo=$environment==='live'?\Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\Environment::Live:\Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\Environment::Sandbox;
        return match($registrar){'enom'=>'https://cp.enom.com/','namesilo'=>$namesilo->origin().'/cart/add-funds',default=>throw new \DomainException('Unknown registrar.')};
    }
    /** The step after a check that failed for no named reason. A row that carries the Check balance button leaves it out. */
    public const RECHECK='Last check failed. Use Check balance.';
    /** $paused: one connection problem stops every call, and the page says so once, so the last amount stays and no cause shows. */
    public static function facts(Account $a,\DateTimeImmutable $now,bool $paused=false): array
    {
        $saved=Account::whereKey($a->id)->value('balance_observation');$row=$saved===null?null:(object)$saved;
        // A native credential edit is not account verification. Retain the cache, but never
        // display its amount while the current server configuration cannot prove this binding.
        $available=app(AccountBindings::class)->configurationAvailable((int)$a->server_id);
        $forecast=BalanceForecast::for($a,$now);
        $code=$paused?null:$row?->last_error_code;
        $unknown=!$available||!$row?->read_at||$code!==null||$row->amount===null||$row->currency!==$forecast['currency'];
        $low=!$unknown&&WriteMoney::compare($row->amount,$forecast['total'])<0;
        // A balance never read says so in its word alone; a failed check hides the retained amount and names its cause.
        $cause=match(true){$paused=>null,!$available=>"Couldn't load the account's settings. Use Edit API credentials.",
            $code==='configuration_unavailable'=>"The last check couldn’t load the account settings. Use Check balance.",
            $code==='rate_limited'=>'Check delayed. Try again in a minute.',
            $code!==null=>self::RECHECK,!$row?->read_at||$row->amount===null=>null,$unknown=>'Balance is not in USD. Ask the registrar to switch this account to USD.',default=>null};
        return ['status'=>$unknown?\Paymenter\Extensions\Servers\Domains\Presentation\Missing::LABEL:($low?'Low balance':'OK'),'low'=>$low,'missing'=>$unknown?self::missing($row):null,
            'balance'=>$unknown?null:MoneyDisplay::exact($row->amount,$row->currency),'checked'=>$unknown?null:(int)$row->read_at,'attempted'=>$row->attempted_at??null,
            'cause'=>$cause,'total'=>MoneyDisplay::exact($forecast['total'],$forecast['currency']),'unknown'=>$forecast['unknown'],'unreadable'=>$forecast['unreadable'],'unpriced'=>$forecast['unpriced'],'unobserved'=>$forecast['unobserved']];
    }
    /** The word for a balance we can't show follows the data, not the page: never checked reads Not read yet, and a
     * check that ran and failed (or can't be shown) reads Couldn't read. */
    private static function missing(?object $row): \Paymenter\Extensions\Servers\Domains\Presentation\State
    { return $row===null||((int)$row->attempted_at===0&&!$row->read_at)?\Paymenter\Extensions\Servers\Domains\Presentation\State::NotReadYet:\Paymenter\Extensions\Servers\Domains\Presentation\State::CouldntRead; }
    /** The verified read, not a later delivery retry, owns the episode boundary. Called with the account locked. */
    public static function observe(Account $a,string $amount,\DateTimeImmutable $at): void
    {
        if(!Schema::hasTable(Audit::TABLE)||TestCatalogue::testDeployment(AccountBindings::binding($a))
            ||!app(AccountBindings::class)->configurationAvailable((int)$a->server_id)){return;}
        $forecast=BalanceForecast::for($a,$at);
        $episode=Audit::rows('account',$a->id,null,1,true)->first();
        $active=$episode&&in_array($episode->kind,['notice_open','notice_accepted'],true);
        if(WriteMoney::compare($amount,$forecast['total'])<0){
            if(!$active){Audit::append($a->id,'notice_open',['at'=>$at],bin2hex(random_bytes(32)),'account');}
            DB::afterCommit(static fn()=>self::alert($a,$at));
        }elseif($active&&$forecast['unknown']===0){Audit::closeNotice($episode->id,'balance_recovered',$at->getTimestamp());}
    }
    private static function alert(Account $account,\DateTimeImmutable $at): void
    {
        try{
            if(!Schema::hasTable(Audit::TABLE)||!Audit::rows('account',$account->id,'notice_open',1)->first()){return;}
            DB::transaction(static function()use($account,$at):void {
                $a=Account::whereKey($account->id)->lockForUpdate()->sole();
                AccountBindings::binding($account)->requireMatch(AccountBindings::binding($a));
                if(TestCatalogue::testDeployment(AccountBindings::binding($a))||!app(AccountBindings::class)->configurationAvailable((int)$a->server_id)){return;}
                $row=Audit::rows('account',$a->id,'notice_open',1,true)->first();$now=$at->getTimestamp();
                if(!$row||($now<(Audit::details($row)['retry_at']??0))){return;}
                Audit::deferNotice($row,$now);
                $name=\App\Models\Server::whereKey($a->server_id)->value('name')?:'Registrar account';
                try{
                    if(StaffAlert::send('Low balance',$name.' balance is below renewals due in 30 days.','filament.admin.pages.registrars',Staff::VIEW,'balance:'.$row->notice_key)){
                        Audit::closeNotice($row->id,'notice_accepted',$now);
                    }
                }catch(\Throwable){\Illuminate\Support\Facades\Log::warning('Registrar balance alert will be retried.');}
            });
        }catch(\Throwable){\Illuminate\Support\Facades\Log::warning('Registrar balance alert will be retried.');}
    }
}
