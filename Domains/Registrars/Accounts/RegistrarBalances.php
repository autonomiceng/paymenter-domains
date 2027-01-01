<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Accounts;
use App\Models\Server;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{LoginRefused, ReadDeferred, RegistrarDown};
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\StaffAlert;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Paymenter\Extensions\Servers\Domains\{Contracts\Clock, Contracts\ReadLimiter, Money\MoneyDisplay};
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Disposition,RequestBudget,RequestContext,RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{Accounts, CallConsumer, CallLimits, Offers, RegistrarRegistry};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomSendRefused;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\RegistrarFacts;
use Paymenter\Extensions\Servers\Domains\Storefront\Storefront;
final readonly class RegistrarBalances
{
    public function __construct(private AccountBindings $bindings,private Clock $clock,private ReadLimiter $limiter) {}
    public function refresh(int $serverId): string
    {
        Staff::requireView();OperationClaims::outside();
        $a=Account::where('server_id',$serverId)->sole();
        if(!AccountReadBudget::claimBalance($a,'manual_due_at',$this->clock,60)){return 'rate_limited';}
        return $this->read($a,'manual',RequestOrigin::Interactive);
    }
    public function daily(Account $account): void
    {
        OperationClaims::outside();
        $binding=AccountBindings::binding($account);
        self::searchStopping($account);
        // While the registrar does not answer, this read is the test when no domain refresh took it: a minute after the test time,
        // through the same locked turn, so whoever comes second is refused. It is Test connection's balance-only read: every account can make it.
        $down=AccountReadBudget::down((int)$account->server_id);$now=$this->clock->now()->getTimestamp();$test=$down!==null&&$down['until']+60<=$now;
        if($down!==null&&$now-$down['since']>=3600){self::unanswered((int)$account->server_id,$down['since']);}
        if($down!==null&&!$test){return;}
        // TEST remains manual-only, except after a refused login: once a day until a read passes. Live reads need the reviewed account/site deployment, not a write opt-in.
        if (Offers::enomTestDeployment($binding) && !AccountReadBudget::balanceUnseen($account) && !$test) { return; }
        if ($account->registrar_key === 'enom' && $account->environment === 'live' && !Offers::catalogueReadable($binding)) { return; }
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
        $c=new RequestContext($binding,$source==='manual'?CallConsumer::Staff:CallConsumer::Balance,$origin,$this->clock->now()->modify('+25 seconds'),new RequestBudget(1),$this->clock,$test?AccountReadBudget::reading($this->limiter):($source==='daily'?AccountReadBudget::loginCheck($this->limiter):$this->limiter));
        $remaining=$c->budget->remaining();
        try{
            // Reserve the same per-login wire limiter used by the existing driver reads.
            $r=$c->withReservedWire(fn () => BalanceReads::read($reader,$c,$source));
            if(!$r->evidence()->balance||$r->disposition!==Disposition::Accepted){return 'read_failed';}
            AccountReadBudget::saveLoginRefused($binding,null);return 'refreshed';
        }catch(\Throwable $e){if($e instanceof EnomSendRefused){return 'test_call_refused';}if($e instanceof LoginRefused){return 'read_failed';}if($e instanceof RegistrarDown){return 'not_answering';}if($e instanceof ReadDeferred){return 'rate_limited';}BalanceReads::recordRead($binding,$c,$remaining,$source,error:$e);return 'read_failed';}
    }
    /** The account's calls of the day against search's share of them. A small limit can round that share down to none, which stops search all day.
     * Null without a limit, and near or past the share on an account that customers' searches can't reach; Calls & limits shows one that can't be read.
     * @return ?array{used:int,share:int,paused:bool} */
    public static function search(Account $account): ?array
    {
        try{
            $binding=AccountBindings::binding($account);
            $policy=Offers::reservations($binding);$limit=$policy->limits($binding)['daily_call_cap']??null;
            if(!is_int($limit)||$limit<1){return null;}
            $share=CallLimits::searchStops($limit,$binding->serverId);
            $used=(new CallReservations($policy,$binding->environment))->usage($binding)['used'];
            // The storefront says whether searches reach this account. Nobody needs to know while there are calls to spare.
            if($used*5>=$share*4&&!app(Storefront::class)->asks($account)){return null;}
        }catch(\PDOException $e){throw $e;}catch(\Exception){return null;}
        return ['used'=>$used,'share'=>$share,'paused'=>$used>=$share];
    }
    /** One bell a day, when four fifths of search's share of the account's calls are used, or later when search has already stopped.
     * Another one that day only for a limit staff have changed since. */
    private static function searchStopping(Account $account): void
    {
        if(($search=self::search($account))===null){return;}
        ['used'=>$used,'share'=>$share]=$search;$server=(int)$account->server_id;
        if($used*5<$share*4){return;}
        $name=Server::whereKey($server)->value('name')?:'Registrar account';
        StaffAlert::send($used<$share?'Domain search near limit':'Domain search paused',$share<1?$name.' has no calls for domain search. Raise its daily limit or search’s share.'
            :$name.' used '.number_format($used).' calls today. At '.number_format($share).', search pauses for the day to reserve calls for orders.','filament.admin.pages.registrar-account',Staff::VIEW,
            'search:'.$server.':'.CallReservations::day().':'.$share,['account'=>$server],RegistrarFacts::CALLS_ROW);
    }
    /** The bell for a registrar that has not answered for an hour, once for each wait. Without $since the wait is over, and it marks the bell read. */
    public static function unanswered(int $server,?int $since=null): void
    {
        $title=(Accounts::displayName((string)Account::where('server_id',$server)->value('registrar_key'))??'The registrar').' is not answering';
        [$route,$link]=['filament.admin.pages.registrar-account',['account'=>$server]];
        if($since===null){StaffAlert::clear($title,$route,$link);return;}
        StaffAlert::send($title,(Server::whereKey($server)->value('name')?:'Registrar account').' has been waiting for at least an hour.',$route,Staff::VIEW,'down:'.$server.':'.$since,$link);
    }
    public static function fundsUrl(string $registrar,string $environment): string
    {
        // The public Enom refill instructions do not publish a stable deep link; use account home.
        $namesilo=$environment==='live'?\Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\Environment::Live:\Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\Environment::Sandbox;
        return match($registrar){'enom'=>'https://cp.enom.com/','namesilo'=>$namesilo->origin().'/cart/add-funds',default=>throw new \DomainException('Unknown registrar.')};
    }
    /** A check that failed for no named reason. A row that carries the Check button leaves it out. */
    public const FAILED='Last check failed.';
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
        $cause=match(true){$paused=>null,!$available=>"Couldn't load the account's settings. Edit the API credentials.",
            $code==='configuration_unavailable'=>'Couldn’t load account settings. Review API credentials.',
            $code==='rate_limited'=>'Check delayed. Try again in a minute.',
            $code!==null=>self::FAILED,!$row?->read_at||$row->amount===null=>null,$unknown=>'Balance is not in USD. Ask the registrar to switch this account to USD.',default=>null};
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
        if(Offers::enomTestDeployment(AccountBindings::binding($a))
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
            if(!Audit::rows('account',$account->id,'notice_open',1)->first()){return;}
            DB::transaction(static function()use($account,$at):void {
                $a=Account::whereKey($account->id)->lockForUpdate()->sole();
                AccountBindings::binding($account)->requireMatch(AccountBindings::binding($a));
                if(Offers::enomTestDeployment(AccountBindings::binding($a))||!app(AccountBindings::class)->configurationAvailable((int)$a->server_id)){return;}
                $row=Audit::rows('account',$a->id,'notice_open',1,true)->first();$now=$at->getTimestamp();
                if(!$row||($now<(Audit::details($row)['retry_at']??0))){return;}
                Audit::deferNotice($row,$now);
                $name=Server::whereKey($a->server_id)->value('name')?:'Registrar account';
                try{
                    if(StaffAlert::send('Low balance',$name.' balance is below renewals due in 30 days.','filament.admin.pages.registrars',Staff::VIEW,'balance:'.$row->notice_key)){
                        Audit::closeNotice($row->id,'notice_accepted',$now);
                    }
                }catch(\Throwable){\Illuminate\Support\Facades\Log::warning('Registrar balance alert will be retried.');}
            });
        }catch(\Throwable){\Illuminate\Support\Facades\Log::warning('Registrar balance alert will be retried.');}
    }
}
