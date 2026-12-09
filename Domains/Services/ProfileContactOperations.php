<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Services;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\LiveReservationLimit;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock,WriteReservation};
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,AccountBindingMismatch,RequestContext,RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Models\{Account,Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\Operations;
/** One contactAdd, then read-only recovery by its durably returned ID. Explicit injection only. */
final class ProfileContactOperations
{
    private readonly \SensitiveParameterValue $exchange;
    public function __construct(private readonly AccountBinding $binding,private readonly OperationClaims $claims,
        private readonly Clock $clock,private readonly WriteReservation $reservation,#[\SensitiveParameter] \Closure $exchange,
        #[\SensitiveParameter] private readonly ?\Closure $diagnostic=null)
    {
        if($binding->registrarKey!=='namesilo'||!$reservation->bindsTo($binding)){throw new \DomainException('Profile transport binding unavailable.');}
        $this->exchange=new \SensitiveParameterValue($exchange);
    }
    public function bindsTo(AccountBinding $binding): bool {return $this->binding->matches($binding);}
    public function prepare(Operation $op,RequestContext $ctx): string
    {
        OperationClaims::outside();$this->binding->requireMatch($ctx->binding);
        if($ctx->origin!==RequestOrigin::Background){throw new WriteHeld('contact_profile_proof_required');}
        $contacts=ContactDetails::validate('namesilo',$op->payload['contacts']??null);
        if(count(array_unique(array_map(static fn($c)=>json_encode($c,JSON_THROW_ON_ERROR),$contacts)))!==1){throw new WriteHeld('contact_profile_proof_required');}
        $parameters=RegistrationProfiles::parameters($contacts['registrant']);
        $step=$this->authority($op,function(Operation $r)use($op):array {
            if($r->getRawOriginal('contact_step')===null){$this->update($r,['state'=>'ready','payload_digest'=>OperationClaims::payloadDigest($op),
                'claim_key'=>bin2hex(random_bytes(16)),'parent_claim'=>$op->acquisitionAttempt()->claimKey(),'seal'=>'absent','send_state'=>'definitely_unsent']);}
            $this->matches($r,$op);return $r->contact_step;
        },'before');
        try {return $this->profile($op);}catch(\Throwable){} // Fresh verified evidence survives worker reconstruction.
        $worker=null;
        try {
            $feature=match($op->action){'register'=>'registration_contact','transfer'=>'transfer_contact'};
            return $this->reservation->run($feature,(int)$op->id,function()use($step,$op,$ctx,$parameters,&$worker):string {
                try {
                    if($step['state']==='ready'){$this->create($op,$ctx,$parameters,$worker);}
                    elseif($step['state']==='sealed'&&Operations::ended(new \DateTimeImmutable($step['lease_until']),$this->clock->now())){
                        $this->change($op,static fn($s)=>$s['state']==='sealed'?[...$s,'state'=>'uncertain','execution'=>'unknown']:[]);
                    }
                    $current=$op->fresh()->contact_step;
                    if(!in_array($current['state'],['created','verified'],true)){throw new WriteHeld('contact_profile_proof_required');}
                    return $this->readback($current,$op,$ctx,$parameters);
                }catch(\Throwable $e){
                    $this->change($op,function($s)use($op,$worker):array {
                        if($worker===null||$s['state']!=='sealed'||($s['worker_key']??null)!==$worker){return [];}
                        // The matching worker can prove no send while its grant is still unconsumed.
                        $unsent=$this->reservation->unconsumed((int)$op->id);
                        return [...$s,'state'=>$unsent?'unsent':'uncertain','execution'=>$unsent?'definitely_unsent':'unknown'];
                    });
                    throw $this->cause($e,$op,$worker);
                }
            });
        }catch(\Throwable $e){throw $this->cause($e,$op,$worker);}
    }
    /** A refusal before the contact step sealed sent nothing, so it keeps its own hold and retry path instead of the contact hold. */
    private function cause(\Throwable $e,Operation $op,?string $worker): \Throwable
    {
        if($e instanceof WriteHeld){return $e;}
        $state=$op->fresh()->contact_step['state']??null;
        if($e instanceof OperationRefused&&$e->reason===OperationFailure::FundingChanged&&in_array($state,['ready','created','verified'],true)){return $e;}
        if($worker!==null||$state!=='ready'){return new WriteHeld('contact_profile_proof_required');}
        if(!Account::where('server_id',$this->binding->serverId)->value('processing_enabled')){return new WriteHeld('processing');}
        // Local limits hold as rate limited, outside the quick requeue, so ContactStepRetries paces and bounds every retry.
        if($e instanceof ReadDeferred||$e instanceof LiveReservationLimit
            ||$e instanceof \RuntimeException&&in_array($e->getMessage(),['Registrar request deadline reached.','Registrar request budget exhausted.'],true)){return new WriteHeld('write_rate_limited');}
        return new WriteHeld('contact_profile_proof_required');
    }
    private function create(Operation $op,RequestContext $ctx,array $parameters,?string &$worker): void
    {
        $ctx->claimRead($this->binding);
        $ctx->withReservedWire(function()use($op,$ctx,$parameters,&$worker):void {
            $this->reservation->reserve('contactAdd',$parameters); // Own grant, never the purchase grant; zero monetary cost.
            $worker=bin2hex(random_bytes(16));
            $this->authority($op,function(Operation $r)use($op,$ctx,$worker):void {
                $this->matches($r,$op);$s=$r->contact_step;
                if($s['state']!=='ready'){throw new \DomainException('Profile attempt already claimed.');}
                $ctx->requireReservedCapacity();
                $this->update($r,[...$s,'state'=>'sealed','seal'=>'sealed','send_state'=>'possibly_sent',
                    'worker_key'=>$worker,'lease_until'=>min($ctx->deadline,$this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->modify('+30 seconds'))->format(DATE_ATOM)]);
            });
            $dispatchAt=null;
            $body=$ctx->withinClaimedWire($this->binding,function(int $remaining)use($op,$worker,$parameters,&$dispatchAt):string {
                $dispatchAt=$this->authority($op,function(Operation $r)use($op,$worker):string {
                    $this->matches($r,$op);$s=$r->contact_step;
                    if($s['state']!=='sealed'||($s['worker_key']??null)!==$worker||isset($s['dispatch_at'])
                        ||Operations::ended(new \DateTimeImmutable($s['lease_until']),$this->clock->now())){throw new \DomainException('Profile send authority expired.');}
                    $at=$this->clock->now()->format(DATE_ATOM);
                    $this->update($r,[...$s,'dispatch_at'=>$at]);return $at;
                });
                return $this->exchange('contactAdd',$parameters,$remaining);
            });
            $id=self::reply($body,'contactAdd')['contact_id']??null;if(is_int($id)){$id=(string)$id;}
            if(!is_string($id)||!preg_match('/^[1-9][0-9]{0,19}$/D',$id)){throw new \DomainException('Profile creation unresolved.');}
            // Retain returned identity before any readback or parent-authority check can fail.
            $this->change($op,function($s)use($id,$worker,$dispatchAt):array {
                if(!in_array($s['state'],['sealed','uncertain'],true)||($s['worker_key']??null)!==$worker
                    ||$dispatchAt===null||($s['dispatch_at']??null)!==$dispatchAt){throw new \DomainException('Profile response authority changed.');}
                return [...$s,'state'=>'created','provider_id'=>$id,'received_at'=>$this->clock->now()->format(DATE_ATOM)];
            });
        });
    }
    private function readback(array $step,Operation $op,RequestContext $ctx,array $parameters): string
    {
        $id=$step['provider_id'];
        $body=$ctx->withinRead($this->binding,fn($remaining)=>$this->exchange('contactList',['contact_id'=>$id],$remaining));
        RegistrationProfiles::requireReadback(self::reply($body,'contactList'),$parameters,$id);
        $this->authority($op,function(Operation $r)use($op,$id):void {
            $this->matches($r,$op);$s=$r->contact_step;
            if(!in_array($s['state'],['created','verified'],true)||$s['provider_id']!==$id){throw new \DomainException('Profile evidence unavailable.');}
            self::retainId($r,$this->binding,$id);
            $this->update($r,[...$s,'state'=>'verified','observed_at'=>$this->clock->now()->format(DATE_ATOM)]);
        },'after');
        return $this->profile($op);
    }
    public function profile(Operation $op): string
    {
        $r=$op->fresh();$this->matches($r,$op);$s=$r->contact_step;
        $at=new \DateTimeImmutable($s['observed_at']??'1970-01-01T00:00:00Z');
        if($s['state']!=='verified'||$at>$this->clock->now()||$at<=$this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->modify('-120 seconds')
            ||$r->profile_fingerprint!==self::fingerprint($this->binding,$s['provider_id'])){throw new WriteHeld('contact_profile_proof_required');}
        return $s['provider_id'];
    }
    public static function fingerprint(AccountBinding $binding,#[\SensitiveParameter] string $id): string
    {
        $account=Account::where('server_id',$binding->serverId)->sole();$binding->requireMatch(AccountBindings::binding($account));
        $key=$account->profile_index_key;
        if(!is_string($key)||!preg_match('/^[a-f0-9]{64}$/D',$key)||!preg_match('/^[1-9][0-9]{0,19}$/D',$id)){throw new \DomainException('Profile index unavailable.');}
        return hash_hmac('sha256',$id,$key);
    }
    /** Caller holds the current operation and account locks, after exact non-default readback. */
    public static function retainId(Operation $r,AccountBinding $binding,#[\SensitiveParameter] string $id): void
    {
        if(!DB::transactionLevel()||$r->server_id!==$binding->serverId||$r->account_fingerprint!==$binding->fingerprint){throw new \DomainException('Profile account changed.');}
        $hash=self::fingerprint($binding,$id);
        if($r->profile_fingerprint===$hash){return;}
        if($r->profile_fingerprint!==null){throw new \DomainException('Profile identity changed.');}
        try {
            if(Operation::whereKey($r->id)->whereNull('profile_fingerprint')->toBase()->update(['profile_fingerprint'=>$hash])!==1){throw new \DomainException('Profile identity changed.');}
        }
        catch(\Illuminate\Database\QueryException){throw new \DomainException('Contact profile is already assigned.');}
        $r->profile_fingerprint=$hash;$r->syncOriginalAttribute('profile_fingerprint');
    }
    private function authority(Operation $op,\Closure $work,?string $stage=null): mixed
    {
        try {
            $result=$this->claims->withProfileAuthority($op,function($binding,$owner,$r)use($work){$this->binding->requireMatch($binding);return $work($r);});
        }catch(ProfileAuthorityMismatch|AccountBindingMismatch $error){
            if($stage!==null&&$this->diagnostic!==null){($this->diagnostic)($stage,false);}
            throw $error;
        }
        if($stage!==null&&$this->diagnostic!==null){($this->diagnostic)($stage,true);}
        return $result;
    }
    private function matches(Operation $r,Operation $op): void
    {
        $s=$r->contact_step;
        if(!$s||$r->server_id!==$this->binding->serverId||$op->server_id!==$r->server_id||$op->registrar_key!=='namesilo'
            ||$r->account_fingerprint!==$this->binding->fingerprint||$op->account_fingerprint!==$r->account_fingerprint
            ||$r->authority_generation!==$op->authority_generation||($op->relationLoaded('domain')&&$op->domain->user_id!==$r->domain->user_id)
            ||$s['payload_digest']!==OperationClaims::payloadDigest($op)
            ||$s['parent_claim']!==$op->acquisitionAttempt()?->claimKey()){throw new ProfileAuthorityMismatch('Profile operation authority changed.');}
    }
    private function change(Operation $op,\Closure $changes): void
    {DB::transaction(function()use($op,$changes):void {$r=Operation::whereKey($op->id)->lockForUpdate()->firstOrFail();$next=$changes($r->contact_step);if($next!==[]){$this->update($r,$next);}});}
    /** Only locked current rows reach this writer; never persist a caller's stale step. */
    private function update(Operation $r,array $after): void
    {
        $before=$r->contact_step??[];
        foreach(['payload_digest','claim_key','parent_claim','worker_key','lease_until','dispatch_at','provider_id','received_at','execution'] as $key){
            if(array_key_exists($key,$before)&&($after[$key]??null)!==$before[$key]){throw new \DomainException('Profile attempt evidence is immutable.');}
        }
        if(($before['seal']??null)==='sealed'&&($after['seal']??null)!=='sealed'){throw new \DomainException('Profile seal is retained.');}
        $allowed=[''=>['ready'],'ready'=>['ready','sealed'],'sealed'=>['sealed','created','unsent','uncertain'],'created'=>['created','verified'],
            'verified'=>['verified'],'unsent'=>['unsent'],'uncertain'=>['uncertain']];
        // A matching dispatched worker may retain a late receipt, never new send authority.
        $late=($before['state']??null)==='uncertain'&&$after['state']==='created'
            &&($before['seal']??null)==='sealed'&&isset($before['worker_key'],$before['dispatch_at'])
            &&!isset($before['provider_id'])&&preg_match('/^[1-9][0-9]{0,19}$/D',$after['provider_id']??'')&&isset($after['received_at']);
        if(!$late&&!in_array($after['state'],$allowed[$before['state']??'']??[],true)){throw new \DomainException('Profile attempt cannot replay.');}
        if(isset($before['observed_at'])&&(!isset($after['observed_at'])||new \DateTimeImmutable($after['observed_at'])<new \DateTimeImmutable($before['observed_at']))){throw new \DomainException('Profile observation cannot go backwards.');}
        $r->contact_step=$after;
        Operation::whereKey($r->id)->toBase()->update(['contact_step'=>$r->getAttributes()['contact_step']]);
    }
    private function exchange(string $command,#[\SensitiveParameter] array $parameters,int $remaining): string
    {
        OperationClaims::outside();
        $origin=($this->binding->environment===\Paymenter\Extensions\Servers\Domains\Data\Environment::Live
            ?\Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\Environment::Live:\Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\Environment::Sandbox)->origin().'/apibatch';
        return ($this->exchange->getValue())($origin,$command,$parameters,min(25000,$remaining));
    }
    private static function reply(#[\SensitiveParameter] string $body,string $command): array
    {
        if(strlen($body)>1048576){throw new \DomainException('Profile response unavailable.');}
        $data=json_decode($body,true,24,JSON_THROW_ON_ERROR);
        if(($data['request']['operation']??null)!==$command||!in_array($data['reply']['code']??null,[300,'300'],true)){throw new \DomainException('Profile response unavailable.');}
        return $data['reply'];
    }
    public function __debugInfo(): array {return [];}
    public function __serialize(): never {throw new \LogicException('Profile authorities cannot be persisted.');}
    public function __clone(): void {throw new \LogicException('Profile authorities cannot be cloned.');}
}
