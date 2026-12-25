<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Settings;
use App\Models\Server;
use Paymenter\Extensions\Servers\Domains\Catalogue\SalesSetup;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain,Tld};
use Paymenter\Extensions\Servers\Domains\Data\{Environment, RequestBudget, RequestContext, RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\{Runtime, RuntimePorts};
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarAnswers;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{
    AccountBindings, AccountReadBudget, BalanceReads, EnomLiveActivation, HistoryAcceptances,
};
use Paymenter\Extensions\Servers\Domains\Support\SystemClock;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\SandboxEnrollment;
use Paymenter\Extensions\Servers\Domains\Installation\{FreshInstallation, Verification};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\ApiCallLimits;
use Paymenter\Extensions\Servers\Domains\Support\UnexpectedError;
/** Local reviews and deliberately composed account reads; connection access defaults off. */
class StaffSettingsWrites
{
    public const PROCESSING_UNCHANGED='Processing state unchanged.';
    public const WORKERS_REQUIRED='Runtime acceptance and shared workers are required.';
    public const CHECKS_OFF='Connection checks are unavailable.';
    public const NOT_VERIFIED='Connection not verified.';
    public const SANDBOX_CONFIRM='Sandbox contract confirmation required.';
    public function __construct(private readonly AccountBindings $bindings,private readonly bool $allowInjectedProbes=false) {}
    protected function catalogue(): ?\Paymenter\Extensions\Servers\Domains\Catalogue\StaffCommands
    {return \Paymenter\Extensions\Servers\Domains\Catalogue\CallerRouting::resolve(\Paymenter\Extensions\Servers\Domains\Catalogue\StaffCommands::class);}
    public static function workerBlocker(): ?string
    {
        $shared = ['redis', 'database', 'memcached'];
        $queue = 'queue.connections.'.config('queue.default');
        return match (true) {
            !in_array(config('cache.stores.'.config('cache.default').'.driver'), $shared, true)
            || !in_array(config('cache.stores.'.(config('cache.limiter') ?? config('cache.default')).'.driver'), $shared, true) => 'Use a shared cache (database, Redis or Memcached), then try again.',
            !in_array(config('session.driver'), $shared, true) => 'Use shared sessions (database, Redis or Memcached), then try again.',
            !in_array(config($queue.'.driver'), ['redis', 'database'], true) => 'Use a background queue (database or Redis), then start the queue worker.',
            (int) config($queue.'.retry_after', 0) < 900 => 'Set the queue retry time to at least 900 seconds, then restart the queue worker.',
            default => null,
        };
    }
    public static function processingBlocker(Account $account): ?string
    {return self::workerBlocker() ?? (app(RuntimePorts::class)->accepted($account) ? null : 'The order runtime is not ready for this account. See Site setup in System checks.');}
    public function connectionAvailable(?string $registrar=null): bool
    {return $this->allowInjectedProbes&&($registrar===null||$this->bindings->hasRegistrar($registrar));}
    /** Returns the publish summary for a default pricing change, or the TLDs left unpublished after changing price
     * freshness, otherwise null. */
    public function run(StaffSettingsReview $r,#[\SensitiveParameter] array $data,?\DateTimeImmutable $now=null): ?array
    {
        if(in_array($r->action,\Paymenter\Extensions\Servers\Domains\Catalogue\StaffCommands::ACTIONS,true)){return ($this->catalogue() ?? throw new \DomainException(FreshInstallation::MESSAGE))->run($r,$data);}
        $clock=app()->bound(Clock::class)?app(Clock::class):new SystemClock;
        if($now!==null){
            $clock=new class($now) implements Clock {
                private readonly int $started;
                public function __construct(private readonly \DateTimeImmutable $instant){$this->started=hrtime(true);}
                public function now(): \DateTimeImmutable
                {return $this->instant->modify('+'.intdiv(hrtime(true)-$this->started,1000).' microseconds');}
            };
        }
        $now??=$clock->now();$r->input($data);
        if($r->action==='enom_answer'){RegistrarAnswers::record($r,$data,$now);return null;}
        if(isset(SiteRules::CHOICES[$r->action])){SiteRules::save($r,$data);return $r->action==='price_freshness'?$this->republishSold():null;}
        if($r->action==='call_limits'){ApiCallLimits::save($r,$data);return null;}
        if($r->action==='restore_cost'){\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\RestoreCost::save($r,$data);return null;}
        if($r->action==='enroll_sandbox'){
            if(($data['confirmed']??false)!==true){throw new \DomainException(self::SANDBOX_CONFIRM);}
            if(!is_string($data['label']??null)||array_diff(array_keys($data),['environment','label','api_key','confirmed','reason','review_key'])){throw new \DomainException(SandboxEnrollment::INVALID_INPUT);}
            if(($data['environment']??null)!=='test'){throw new \DomainException(SandboxEnrollment::UNAVAILABLE);}
            $this->bindings->enrollSandbox($r->serverId,Environment::Test,
                $data['label'],['api_key'=>$data['api_key']??''],$r);return null;
        }
        if($r->action==='processing'){
            if(($data['confirmed']??false)!==true){throw new \DomainException('Explicit processing confirmation required.');}
            $enabled=($data['enabled']??false)===true;
            if($enabled){Verification::forOrders();} // Schema verification creates reference tables; keep DDL outside financial locks.
            $write=function()use($r,$enabled):void {
                // A saved On that reads off can be turned on again, or off.
                $account=Account::where('server_id',$r->serverId)->sole();
                if($enabled?$account->processing_enabled:!$account->getRawOriginal('processing_enabled')){throw new \DomainException(self::PROCESSING_UNCHANGED);}
                $this->bindings->setProcessing($r->serverId,$enabled,function($server,$account)use($r):void {
                    if(self::processingBlocker($account)!==null){
                        throw new \DomainException(self::WORKERS_REQUIRED);
                    }
                    $this->bindings->requireReadableLocked($server,$account);
                    if($account->environment!=='live'){return;}
                    // On a Live account the switch is the approval, so it keeps the right Activate asked for.
                    $r->requireRights(StaffSettingsReview::permission('activate'),'admin.domains.costs');
                    EnomLiveActivation::approve($account);
                });
            };
            $account=Account::where('server_id',$r->serverId)->sole();
            if($enabled&&$account->environment==='live'){
                if(!$this->connectionAvailable($account->registrar_key)){throw new \DomainException(self::CHECKS_OFF);}
                EnomLiveActivation::requireSiteEntry($account); // Needs no call, so it refuses before the balance read. approve() asks again under the lock.
                $this->afterBalanceRead($r,$clock,$now,'processing','Couldn’t read the balance. Try again.',function(bool $read)use($r,$write):void {if($read){$write();$r->record();}});
            }else{$r->local($write);}
            return null;
        }
        if($r->action==='sales'){
            if(($data['confirmed']??false)!==true){throw new \DomainException('Explicit sales confirmation required.');}
            (SalesSetup::routed()??throw new \DomainException(FreshInstallation::MESSAGE))->sales($r,($data['enabled']??false)===true,isset($data['seller'])?(int)$data['seller']:null);
            return null;
        }
        if($r->action==='history'&&($data['accept']??false)===true){
            $a=Account::where('server_id',$r->serverId)->firstOrFail();$binding=AccountBindings::binding($a);
            if(($data['verified']??false)!==true){throw new \DomainException('Independent history verification required.');}
            $action=\Paymenter\Extensions\Servers\Domains\Data\Action::from((string)($data['history_action']??''));
            $vocabulary=$binding->registrarKey.match($action){\Paymenter\Extensions\Servers\Domains\Data\Action::Register=>'_registration_v1',\Paymenter\Extensions\Servers\Domains\Data\Action::Renew=>'_renewal_v1',\Paymenter\Extensions\Servers\Domains\Data\Action::Transfer=>'_transfer_v1',default=>throw new \DomainException('History action unsupported.')};
            $lag=filter_var($data['lag']??null,FILTER_VALIDATE_INT);$retention=filter_var($data['retention']??null,FILTER_VALIDATE_INT);
            if($lag===false||$retention===false){throw new \DomainException('Integer history limits required.');}
            HistoryAcceptances::save(new \Paymenter\Extensions\Servers\Domains\Registrars\Contract\HistoryAcceptance($binding,(string)($data['timezone']??''),$lag,$retention,$vocabulary),$r);return null;
        }
        if(in_array($r->action,['configure','probe'],true)){
            // Production boot explicitly opts into connection reads; processing remains independent.
            $registrar=$r->action==='configure'?(string)($data['registrar']??''):(string)Account::where('server_id',$r->serverId)->value('registrar_key');
            if(!$this->connectionAvailable($registrar)){throw new \DomainException(self::CHECKS_OFF);}
            if($r->action==='configure'){
                $credentials=$data['credentials']??$this->bindings->credentialInput($registrar,$data);
                $this->bindings->configure($r->serverId,$registrar,Environment::from((string)($data['environment']??'')),$credentials,$r);return null;
            }
            $binding=AccountBindings::binding(Account::where('server_id',$r->serverId)->firstOrFail());
            $this->afterBalanceRead($r,$clock,$now,'connection',self::NOT_VERIFIED,function(bool $read)use($r,$binding):void {
                if($read){AccountReadBudget::saveLoginRefused($binding,null);}
                $r->record($read?'connection_verified':'connection_unverified');});
            return null;
        }
        $r->local(function()use($r,$data,$now):void{
            $s=Server::whereKey($r->serverId)->lockForUpdate()->firstOrFail();$a=Account::where('server_id',$s->id)->lockForUpdate()->firstOrFail();$t=$r->tldId?Tld::whereKey($r->tldId)->lockForUpdate()->firstOrFail():null;
            if($t&&($t->registrar_key!==$a->registrar_key||$t->account_fingerprint!==$a->account_fingerprint)){throw new \DomainException('TLD binding mismatch.');}
            if($r->action==='history'){
                HistoryAcceptances::revokeLocked(AccountBindings::binding($a),\Paymenter\Extensions\Servers\Domains\Data\Action::from((string)($data['history_action']??'')));return;
            }
            throw new \DomainException('Unsupported settings action.');
        });

        return null;
    }

    /** One balance read outside the locks, between a recorded request and its locked review of the same ticket. */
    private function afterBalanceRead(StaffSettingsReview $r,Clock $clock,\DateTimeImmutable $now,string $name,string $refusal,\Closure $locked): void
    {
        $r->local(fn()=>null,$name.'_requested');$phase=$name.'_refused';
        try{
            $binding=AccountBindings::binding(Account::where('server_id',$r->serverId)->firstOrFail());
            $driver=RegistrarRegistry::settings($binding)->balanceReader($this->bindings);
            $result=BalanceReads::read($driver,new RequestContext($binding,RequestOrigin::Interactive,$now->modify('+10 seconds'),new RequestBudget(1),$clock,AccountReadBudget::loginCheck(Runtime::limiter())),'manual');
            $read=$result->disposition===\Paymenter\Extensions\Servers\Domains\Data\Disposition::Accepted;
            \Illuminate\Support\Facades\DB::transaction(function()use($r,$read,$locked){$r->lockActor();$r->lockAccounts();$r->check(true);$locked($read);});
            if(!$read){throw new \DomainException($refusal);}$phase=$name.'_finished';
        }finally{$r->finish($phase);}
    }
    /** Republish the TLDs every account sells after a site-wide change. The background turn republishes what is left,
     * and everything without the installed catalogue. @return array{failed:list<string>,pending:bool,left:int} */
    private function republishSold(): array
    {
        $out=['failed'=>[],'pending'=>false,'left'=>0];
        foreach(Account::whereIn('server_id',Server::where('extension','Domains')->where('enabled',true)->select('id'))->orderBy('server_id')->pluck('server_id') as $server){
            try{
                $done=$this->catalogue()?->republishSold((int)$server);
                if($done===null){$out['pending']=true;continue;}
                $out['failed']=[...$out['failed'],...$done['failed']];$out['left']+=$done['left'];
            }catch(\Throwable $error){
                // The setting is saved, and one account that can't publish must not stop the others.
                UnexpectedError::log($error,'account republish',(int)$server);$out['pending']=true;
            }
        }
        return $out;
    }
    /** Rule and fee save together. Then each account publishes on its own, and saving again retries what failed. */



}
