<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Accounts;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{SettingsInventory, SiteRules};
use Paymenter\Extensions\Servers\Domains\Money\Native\NativePaidHooks;
use App\Models\{Currency,Server};
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock,LiveActivationEvidence};
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Action};
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\HistoryAcceptance;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Profiles;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Presentation\Missing;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites;
/** Local readiness and retained receipts only. No transport, feature writes or processing authority. */
final class LiveActivation
{
    public const KEY=SettingsInventory::LIVE_ACTIVATION;
    public const FEATURES=['registration','renewal','management','transfer'];
    /** The site lists this account without a daily call or spend limit. */
    public const LIMITS='Ask your site admin to set this account’s daily limits.';
    public const LOGIN_REFUSED='API credentials rejected.';
    public const LOGIN_MISSING='No API credentials saved.';
    /** The site's list has no row for this Live account. The page and a refused write say the same. */
    public const UNLISTED='Ask your site admin to add this Live account and set its daily limits.';
    /** The registrar's dated reply is missing or says nothing about what is asked. The page and a refused write say the same.
     * $about names the subject where no heading does. */
    public static function replyMissing(string $registrar,?string $about=null): string
    {return 'Ask your site admin to record '.$registrar.'’s reply'.($about===null?'':' about '.$about).' and its date.';}
    private const HISTORY='order history';
    /** The one question about a copied site: the host this Live account was connected on, when this site is another. Null on its own site. */
    public static function copyOf(Account $a): ?string
    {return app(AccountBindings::class)->configurationStatus((int)$a->server_id)==='site_mismatch'?(string)parse_url((string)$a->live_site,PHP_URL_HOST):null;}
    /** What a copy says before any other cause, whatever its own Live list holds. */
    public static function copyStops(Account $a): ?string
    {return ($host=self::copyOf($a))===null?null:'This is a copy of '.$host.'. Requests stay off here.';}
    public function __construct(private readonly LiveActivationEvidence $provider,private readonly ?AccountFacts $facts=null) {}
    private function balance(Account $a): ?object
    {return ($saved=Account::whereKey($a->id)->value('balance_observation'))===null?null:(object)$saved;}
    private function workerReady(): bool
    {
        $last=\Paymenter\Extensions\Servers\Domains\Operations\FairDueScan::finished();$now=app(Clock::class)->now()->getTimestamp();
        return $last!==null&&(int)$last<=$now&&(int)$last>=$now-900;
    }
    /** Evidence is account/site bound, dated and traceable to a separately retained redacted provider answer. */
    public function evidence(AccountBinding $b): array
    {
        $e=$this->provider->account($b)['evidence']??null;
        if(!is_array($e)||($e['fingerprint']??null)!==$b->fingerprint||($e['site']??null)!==$this->provider->site()||!$this->dated($e)
            ||($e['currency']??null)!=='USD'||($e['complete_history']??null)!==true){
            throw new \DomainException(self::replyMissing($this->provider->label(),self::HISTORY));
        }
        $this->provider->requireControls($e);
        return $e;
    }
    private function dated(array $e): bool
    {
        $date=$e['confirmed_on']??null;$d=is_string($date)?\DateTimeImmutable::createFromFormat('!Y-m-d',$date):false;
        return $d&&$d->format('Y-m-d')===$date&&$date<=app(Clock::class)->now()->format('Y-m-d')
            &&is_string($e['reference']??null)&&preg_match('/^[A-Za-z0-9][A-Za-z0-9 ._:\/-]{2,159}$/D',$e['reference'])===1
            &&is_string($e['sha256']??null)&&preg_match('/^[a-f0-9]{64}$/D',$e['sha256'])===1;
    }
    public function history(AccountBinding $b,array $e,string $feature): HistoryAcceptance
    {
        $h=$e['history'][$feature]??null;
        try{
            if(!is_array($h)||!is_string($h['timezone']??null)||!is_int($h['lag']??null)||!is_int($h['retention']??null)){throw new \DomainException;}
            return new HistoryAcceptance($b,$h['timezone'],$h['lag'],$h['retention'],$b->registrarKey.'_'.$feature.'_v1');
        }catch(\Throwable){throw new \DomainException(self::replyMissing($this->provider->label(),self::HISTORY));}
    }
    /** Whether the site's dated answer covers this feature. Transfers ask at every send. */
    public function answered(AccountBinding $b,string $feature): bool
    {try{$this->history($b,$this->evidence($b),$feature);return true;}catch(\DomainException){return false;}}
    /** Whether a Live feature may send. A transfer also needs its dated answer and the History saved from it, asked each time before the approval, which is read last. Stopping any of them is the switch's job. */
    public function accepts(AccountBinding $b,string $feature): bool
    {return ($feature!=='transfer'||$this->transferHistory($b))&&$this->current($b);}
    /** A transfer's charge is proved from its saved History, so none is sold or sent without it, or while it says something else than the dated answer.
     * Asked without a lock: the question saves nothing. */
    public function transferHistory(AccountBinding $b): bool
    {try{return HistoryAcceptances::load($b,Action::Transfer,lock:false)==$this->history($b,$this->evidence($b),'transfer');}catch(\DomainException){return false;}}
    /** TEST history values cannot overwrite a separately confirmed Live contract. */
    public function requireHistory(HistoryAcceptance $h): void
    {
        if(!$this->provider->deployment($h->binding)){return;} // Standalone driver contracts do not grant managed Live authority.
        $feature=match($h->vocabulary){$h->binding->registrarKey.'_registration_v1'=>'registration',$h->binding->registrarKey.'_renewal_v1'=>'renewal',$h->binding->registrarKey.'_transfer_v1'=>'transfer',default=>throw new \DomainException('Live registrar history required.')};
        $expected=$this->history($h->binding,$this->evidence($h->binding),$feature);
        if([$h->timezone,$h->lagSeconds,$h->retentionSeconds]!==[$expected->timezone,$expected->lagSeconds,$expected->retentionSeconds]){throw new \DomainException('Live history changed. Ask your site admin to check the dated '.$this->provider->label().' answer before saving.');}
    }
    /** The saved approval still names this account, mode, login and site. A change to any of them reads as off,
     * and so does an account outside the site's Live runtime or one whose daily limits can't be read: it could send nothing. */
    public function current(AccountBinding $b): bool
    {
        if(!$this->provider->deployment($b)){return false;}
        try{$this->limits($b);return $this->names($b,$this->approval($b));}catch(\PDOException $error){throw $error;}catch(\Exception){return false;}
    }
    /** Whether a saved On comes back by itself once what stops it is gone. An approval that names another login or site
     * does not: staff approve again. What can't be read can't say so, and staff can still turn that off. */
    public function stands(AccountBinding $b): bool
    {
        try{$named=$this->approval($b);}catch(\PDOException $error){throw $error;}catch(\Exception){return true;}
        try{return $this->names($b,$named);}catch(\PDOException $error){throw $error;}catch(\Exception){return false;}
    }
    /** The saved approval is read last, so one withdrawn while the login was being checked still stops the send. */
    private function names(AccountBinding $b,array $named): bool
    {$saved=self::saved($b->serverId,$this->facts)[1];return is_array($saved)&&array_intersect_key($saved,$named)===$named;}
    /** @return array{0:?\App\Models\Setting,1:?array} The saved approval's row and what it names. */
    private static function saved(int $server,?AccountFacts $facts=null): array
    {$s=($facts?->server($server)->settings??Server::findOrFail($server)->settings())->where('key',self::KEY)->first();return [$s,$s?->encrypted?json_decode($s->value,true,8,JSON_THROW_ON_ERROR):null];}
    /** The login the saved approval names, kept in History: a saved key's random revision, never the key. Null with no approval. */
    public static function approvedLogin(int $server): ?string
    {return self::saved($server)[1]['login']??null;}
    /** A new key proved to hold this account's domains keeps the approval that named the key it replaces. */
    public static function followKey(AccountBinding $b,string $from,string $to): void
    {
        [$s,$saved]=self::saved($b->serverId);
        if(is_array($saved)&&($saved['login']??null)===$from){$saved['login']=$to;$s->value=json_encode($saved,JSON_THROW_ON_ERROR);$s->save();}
    }
    private function approval(AccountBinding $b): array
    {return ['fingerprint'=>$b->fingerprint,'environment'=>$b->environment->value,'login'=>$this->provider->login($b),'site'=>$this->provider->site()];}
    /** The site's entry for this account and its daily call and spend limits. Reading them sends nothing, so they are asked
     * before any check that needs a call. */
    public function limits(AccountBinding $b): void
    {
        $c=$this->provider->account($b);$calls=$c['daily_call_cap']??null;$spend=$c['daily_spend_limit_usd']??null;
        if(!is_int($calls)||$calls<1||!is_string($spend)||!preg_match('/^(?:0|[1-9][0-9]{0,8})\.[0-9]{1,6}$/D',$spend)||(float)$spend<=0){throw new \DomainException(self::LIMITS);}
    }
    /** Rechecked inside the review mutex. This also drives the page, so every refusal has a next step. */
    public function problems(Account $a,array $features,\Closure $priceReadiness): array
    {
        if(($copy=self::copyStops($a))!==null){return [$copy];}
        $status=app(AccountBindings::class)->configurationStatus((int)$a->server_id);
        $missing=[];$check=static function(\Closure $work)use(&$missing):void {try{$work();}catch(\DomainException $e){$missing[]=$e->getMessage();}};
        if(Missing::supportUrl()===null){$missing[]='Customers have no support contact. Turn tickets on.';}
        $b=AccountBindings::binding($a);$now=app(Clock::class)->now();
        $check(function()use($b):void {$this->limits($b);});
        $check(function()use($b):void {$this->provider->login($b);});
        if($status!=='matched'){$missing[]=$status==='credentials_missing'?self::LOGIN_MISSING:self::LOGIN_REFUSED;}
        $check(function()use($a,$b):void {
            // An account the site's list doesn't hold is already named by its limits above.
            if($this->provider->enabled($b,'catalogue')&&!app(RuntimePorts::class)->accepted($a)){throw new \DomainException('Your site admin must finish Site setup.');}
        });
        if(StaffSettingsWrites::workerBlocker()!==null||!$this->workerReady()){
            $missing[]='The background worker is not running. Your site admin can start it.';
        }
        if(NativePaidHooks::serviceMissing()!==[]){$missing[]='Payment updates aren’t reaching Domains. Ask your site admin to check the worker.';}
        if(!Currency::where('code','USD')->exists()){$missing[]='Add USD in Currencies.';}
        $balance=$this->balance($a);
        if(!$balance||$balance->currency!=='USD'||$balance->amount===null||$balance->last_error_code!==null||!$balance->read_at||(int)$balance->read_at>$now->getTimestamp()||(int)$balance->read_at<$now->getTimestamp()-86400){$missing[]='Couldn’t read the balance. Try again.';}
        if(($features['renewal']??false)&&SiteRules::read('renewal_billing')===null){$missing[]='Set '.SiteRules::LABELS['renewal_billing'].' in Domains > Settings.';}
        $check(function()use($b,$features):void {
            $e=$this->evidence($b);
            foreach(['registration','renewal'] as $feature){$this->history($b,$e,$feature);}
            if($features['transfer']??false){$this->history($b,$e,'transfer');}
        });
        $check(static function()use($priceReadiness,$b,$now):void {$priceReadiness($b,$now);});
        return array_values(array_unique($missing));
    }
    /** What turning on means for money, with the site's own limit. */
    public function charges(AccountBinding $b,bool $transfers): string
    {return $this->provider->label().' charges this account’s balance for registrations'.($transfers?', renewals and transfers':' and renewals').'. The daily limit is $'.number_format((float)$this->provider->account($b)['daily_spend_limit_usd'],2).'.';}
    /** What turning on saves. The proof hash is kept for audit and never compared. */
    public function receiptFor(AccountBinding $b): array
    {return [...$this->approval($b),'evidence'=>hash('sha256',json_encode($this->evidence($b),JSON_THROW_ON_ERROR))];}
}
