<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registration\Execution;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{CallRefused, ReadDeferred, ReadRefusal};
use Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactDetails;
use Paymenter\Extensions\Servers\Domains\Operations\{OperationFailure, OperationRefused, WriteHeld};
use Paymenter\Extensions\Servers\Domains\Registrars\{Accounts\AccountBindings, Dispatch\Profiles};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\RegistryInputs;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\Environment;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock,WriteReservation};
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,AccountBindingMismatch,Money,RequestBudget,RequestContext,RequestDeadlineReached,RequestOrigin,SendState};
use Paymenter\Extensions\Servers\Domains\Models\{Account,Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{
    AcquisitionAdmission, AcquisitionResult, AttemptToken, OperationClaims, Operations, OperationWriter,
    ProfileAttempt, SealTerms, StepKey, Transition, WireOutcome,
};
/** One contactAdd on the order's profile step, then read-only recovery by its durably returned ID. Explicit injection only. */
final class ProfileContactOperations
{
    private readonly \SensitiveParameterValue $exchange;
    public function __construct(private readonly AccountBinding $binding,private readonly OperationClaims $claims,
        private readonly Clock $clock,private readonly WriteReservation $reservation,#[\SensitiveParameter] \Closure $exchange,
        #[\SensitiveParameter] private readonly ?\Closure $diagnostic=null)
    {
        if(!Profiles::of($binding->registrarKey)?->profileFirst||!$reservation->bindsTo($binding)){throw new \DomainException('Profile transport binding unavailable.');}
        $this->exchange=new \SensitiveParameterValue($exchange);
    }
    public function bindsTo(AccountBinding $binding): bool {return $this->binding->matches($binding);}
    public function prepare(Operation $op,RequestContext $ctx): string
    {
        OperationClaims::outside();$this->binding->requireMatch($ctx->binding);
        if($ctx->origin!==RequestOrigin::Background){throw new WriteHeld('contact_profile_proof_required');}
        $contacts=ContactDetails::validate($this->binding->registrarKey,$op->payload['contacts']??null);
        if(count(array_unique(array_map(static fn($c)=>json_encode($c,JSON_THROW_ON_ERROR),$contacts)))!==1){throw new WriteHeld('contact_profile_proof_required');}
        $parameters=RegistrationProfiles::parameters($contacts['registrant']);
        $parameters += RegistryInputs::validate($this->binding->registrarKey, $op->domain->tld, $op->payload['registry_schema'], $op->payload['registry'], $op->action);
        $step=$this->authority($op,function(Operation $r)use($op,$ctx):ProfileAttempt {
            $step=ProfileAttempt::load((int)$r->id,true);
            if($step){$this->matches($r,$op,$step);}
            $binding=['payload_digest'=>OperationClaims::payloadDigest($op),'parent_claim'=>$op->acquisitionAttempt()->claimKey()];
            // A contactAdd that got no answer has one retry, admitted by ContactStepRetries. Later workers find it claimed.
            $retry=$step?->state()==='uncertain'&&!ProfileAttempt::retried((int)$r->id,true)
                &&AcquisitionResult::window($r)?->origin===AcquisitionAdmission::ContactRetry->value;
            // Any worker may seal the step's live unsealed claim; an ended one is replaced with the same binding.
            if(!$retry&&$step&&($step->state()!=='ready'||$step->facts->claiming($this->clock->now()))){return $step;}
            $claim=$retry?$this->writer()->retryProfile($step->facts->token,$ctx->deadline,$binding)
                :$this->writer()->claim((int)$r->id,StepKey::profile(),$ctx->deadline,$binding);
            if(!$claim instanceof AttemptToken){throw new \DomainException('Profile attempt unavailable.');}
            return $this->step($r,$op);
        },'before');
        try {return $this->profile($op);}catch(\PDOException $error){throw $error;}catch(\Throwable){} // Fresh verified evidence survives worker reconstruction.
        $worker=null;
        try {
            $feature=match($op->action){'register'=>'registration_contact','transfer'=>'transfer_contact'};
            return $this->reservation->run($feature,(int)$op->id,function()use($step,$op,$ctx,$parameters,&$worker):string {
                try {
                    if($step->state()==='ready'&&!(ProfileAttempt::retried((int)$op->id)&&$this->adopt($op,$ctx,$parameters,$worker))){
                        $this->create($op,$ctx,$parameters,$worker);
                    }
                    $current=ProfileAttempt::load((int)$op->id);
                    if(!in_array($current?->state(),['created','verified'],true)){throw new WriteHeld('contact_profile_proof_required');}
                    return $this->readback($current,$op,$ctx,$parameters);
                }catch(\Throwable $e){
                    // Only the sealing worker knows how its send ended. It proves no send while its grant is still unconsumed.
                    // When our own database stopped it unsent, the step opens again for the next worker.
                    if($worker!==null){$unsent=$this->reservation->unconsumed((int)$op->id);
                        $this->retain($op,$worker,fn()=>$unsent?WireOutcome::localRefusal('contact_grant_unconsumed'):WireOutcome::unknown(),$unsent&&$e instanceof \PDOException);}
                    throw $this->cause($e,$op,$worker);
                }
            });
        }catch(\Throwable $e){throw $this->cause($e,$op,$worker);}
    }
    /** A refusal before the contact step sealed sent nothing, so it keeps its own hold and retry path instead of the contact hold. */
    private function cause(\Throwable $e,Operation $op,?AttemptToken $worker): \Throwable
    {
        if($e instanceof WriteHeld||$worker===null&&$e instanceof \PDOException){return $e;}
        try{$state=ProfileAttempt::load((int)$op->id)?->state();}catch(\DomainException){$state=null;}
        if(($e instanceof \PDOException||$e instanceof OperationRefused&&$e->reason===OperationFailure::FundingChanged)&&in_array($state,['ready','created','verified'],true)){return $e;}
        // A new contact stopped before its seal. A saved contact only needs its readback.
        if ($e instanceof CallRefused && $e->dailyLimit() !== null
            && ($this->binding->environment === \Paymenter\Extensions\Servers\Domains\Data\Environment::Live)
            && ($worker === null && $state === 'ready' || in_array($state, ['created', 'verified'], true))) { return $e; }
        if($worker!==null||$state!=='ready'){return new WriteHeld('contact_profile_proof_required');}
        if(!Account::where('server_id',$this->binding->serverId)->first()?->processing_enabled){return new WriteHeld('processing');}
        // Local limits hold as rate limited, outside the quick requeue, so ContactStepRetries paces and bounds every retry.
        if($e instanceof ReadDeferred||$e instanceof CallRefused||$e instanceof RequestDeadlineReached
            ||$e instanceof \RuntimeException&&$e->getMessage()===RequestBudget::EXHAUSTED){return new WriteHeld('write_rate_limited');}
        return new WriteHeld('contact_profile_proof_required');
    }
    private function create(Operation $op,RequestContext $ctx,array $parameters,?AttemptToken &$worker): void
    {
        $ctx->claimRead($this->binding);
        $ctx->withReservedWire(function()use($op,$ctx,$parameters,&$worker):void {
            $this->reservation->reserve('contactAdd',$parameters); // Own grant, never the purchase grant; zero monetary cost.
            $worker=$this->seal($op,$ctx,reserved:true);
            $body=$ctx->withinClaimedWire($this->binding,function(int $remaining)use($op,$worker,$parameters):string {
                $this->consume($op,$worker);
                return $this->exchange('contactAdd',$parameters,$remaining);
            });
            $id=self::reply($body,'contactAdd')['contact_id']??null;if(is_int($id)){$id=(string)$id;}
            if(!is_string($id)||!preg_match('/^[1-9][0-9]{0,19}$/D',$id)){throw new \DomainException('Profile creation unresolved.');}
            // Retain returned identity before any readback or parent-authority check can fail, even after the seal's lease ended.
            if(!$this->retain($op,$worker,fn()=>WireOutcome::reply(SendState::Sent,'created',['contact_id'=>$id]))){
                throw new \DomainException('Profile response authority changed.');
            }
        });
    }
    /** The retry first reads the account's contacts: the unanswered contactAdd may have made one with these exact details.
     * A match becomes the step's contact, so no duplicate is made. False when none matches; a failed read retries as a read. */
    private function adopt(Operation $op,RequestContext $ctx,array $parameters,?AttemptToken &$worker): bool
    {
        $sent=false;
        try{$body=$ctx->withinRead($this->binding,function(int $remaining)use(&$sent):string {$sent=true;return $this->exchange('contactList',[],$remaining);});}
        catch(\Throwable $e){if(!$sent||$e instanceof ReadRefusal||$e instanceof \PDOException){throw $e;}throw WriteHeld::checkFailed('contact','no_reply');}
        try{$reply=self::reply($body,'contactList');}catch(\Throwable){throw WriteHeld::checkFailed('contact','error_reply');}
        $id=self::created($this->binding,$op->fresh(),$reply,$parameters);
        if($id===null){return false;}
        $worker=$this->seal($op,$ctx,reserved:false);$this->consume($op,$worker);
        if(!$this->retain($op,$worker,fn()=>WireOutcome::reply(SendState::Sent,'created',['contact_id'=>$id,'adopted'=>true]))){
            throw new \DomainException('Profile response authority changed.');
        }
        return true;
    }
    /** The contact with these exact details that this owner may use, from the account's contact list. Null: the complete list has none. */
    public static function created(AccountBinding $binding,Operation $owner,#[\SensitiveParameter] array $reply,#[\SensitiveParameter] array $parameters): ?string
    {
        $rows=$reply['contact']??null;
        if(!is_array($rows)){throw WriteHeld::checkFailed('contact','error_reply');} // A malformed list proves nothing, so it never leads to a second contactAdd.
        $rows=array_is_list($rows)?$rows:[$rows];
        foreach($rows as $row){
            $candidate=is_array($row)?(string)($row['contact_id']??''):'';
            try{RegistrationProfiles::requireReadback(['contact'=>$row],$parameters,$candidate);}catch(WriteHeld){continue;}
            if(self::ownsFingerprint($owner,self::fingerprint($binding,$candidate))!==false){return $candidate;}
        }
        // The note counts every contact, so a total above the rows means this answer left some out.
        if(is_string($note=$reply['note']??null)&&preg_match('/ of ([0-9]+) contacts?$/D',$note,$m)&&(int)$m[1]>count($rows)){throw WriteHeld::checkFailed('contact','error_reply');}
        return null;
    }
    private function seal(Operation $op,RequestContext $ctx,bool $reserved): AttemptToken
    {
        return $this->authority($op,function(Operation $r)use($op,$ctx,$reserved):AttemptToken {
            $s=$this->step($r,$op);
            if($s->state()!=='ready'){throw new \DomainException('Profile attempt already claimed.');}
            if($reserved){$ctx->requireReservedCapacity();}
            $terms=new SealTerms((int)$r->transition_revision,$s->payloadDigest,new Money('0.00','USD'),'contact_profile',
                min($ctx->deadline,$this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->modify('+30 seconds')));
            if($this->writer()->seal($s->facts->token,$terms)!==Transition::Applied){throw new \DomainException('Profile attempt already claimed.');}
            return $s->facts->token;
        });
    }
    private function consume(Operation $op,AttemptToken $worker): void
    {
        $this->authority($op,function(Operation $r)use($op,$worker):void {
            $this->step($r,$op);
            if($this->writer()->consumeGrant($worker)!==Transition::Applied){throw new \DomainException('Profile send authority expired.');}
        });
    }
    /** The sealing worker's one outcome for its dispatched attempt; a step with a reply keeps it. */
    private function retain(Operation $op,AttemptToken $worker,\Closure $outcome,bool $reopen=false): bool
    {
        return DB::transaction(function()use($op,$worker,$outcome,$reopen):bool {
            Operation::whereKey($op->id)->lockForUpdate()->firstOrFail(['id']);
            return $this->writer()->recordReply($worker,$outcome())===Transition::Applied&&(!$reopen||$this->writer()->releaseUnsent($worker)===Transition::Applied);
        });
    }
    private function readback(ProfileAttempt $step,Operation $op,RequestContext $ctx,array $parameters): string
    {
        $id=$step->providerId;$sent=false;
        // A sent read that fails is a failed registrar check that retries; only a reply that differs is a contact problem.
        // A read refused before it left the host (a ReadRefusal) keeps the contact step's retry, so it never uses up registrar read retries.
        try{$body=$ctx->withinRead($this->binding,function(int $remaining)use($id,&$sent):string {$sent=true;return $this->exchange('contactList',['contact_id'=>$id],$remaining);});}
        catch(\Throwable $e){if(!$sent||$e instanceof ReadRefusal||$e instanceof \PDOException){throw $e;}throw WriteHeld::checkFailed('contact','no_reply');}
        try{$reply=self::reply($body,'contactList');}
        catch(\Throwable){$code=json_decode($body,true)['reply']['code']??null;throw WriteHeld::checkFailed('contact','error_reply',is_int($code)||is_string($code)?(string)$code:null);} // Only a numeric code is kept.
        RegistrationProfiles::requireReadback($reply,$parameters,$id);
        $this->authority($op,function(Operation $r)use($op,$id):void {
            $s=$this->step($r,$op);
            if(!in_array($s->state(),['created','verified'],true)||$s->providerId!==$id){throw new \DomainException('Profile evidence unavailable.');}
            self::retainId($r,$this->binding,$id);
            if($this->writer()->recordProfileReadback($s->facts->token)!==Transition::Applied){throw new \DomainException('Profile evidence unavailable.');}
        },'after');
        return $this->profile($op);
    }
    public function profile(Operation $op): string
    {
        $r=$op->fresh();$s=$this->step($r,$op);$at=$s->observedAt;$now=$this->clock->now();
        if($s->state()!=='verified'||$at===null||$at>$now||$at<=$now->setTimezone(new \DateTimeZone('UTC'))->modify('-120 seconds')
            ||self::ownsFingerprint($r,self::fingerprint($this->binding,$s->providerId))!==true){throw new WriteHeld('contact_profile_proof_required');}
        return $s->providerId;
    }
    public static function fingerprint(AccountBinding $binding,#[\SensitiveParameter] string $id): string
    {
        $account=Account::where('server_id',$binding->serverId)->sole();$binding->requireMatch(AccountBindings::binding($account));
        $key=$account->profile_index_key;
        if(!is_string($key)||!preg_match('/^[a-f0-9]{64}$/D',$key)||!preg_match('/^[1-9][0-9]{0,19}$/D',$id)){throw new \DomainException('Profile index unavailable.');}
        return hash_hmac('sha256',$id,$key);
    }
    /** Null means unclaimed. Only retainId may take that claim. Later requests need the first holding's owner on every read. */
    public static function ownsFingerprint(Operation $r,string $hash): ?bool
    {
        if($r->profile_fingerprint!==null){return $r->profile_fingerprint===$hash;}
        $current=$r->domain;
        if($current?->user_id===null||$current->account_fingerprint!==$r->account_fingerprint){return false;}
        $claim=Operation::where('server_id',$r->server_id)->where('profile_fingerprint',$hash)->first(['domain_id','account_fingerprint']);
        if(!$claim){return null;}
        return $claim->account_fingerprint===$r->account_fingerprint&&$claim->domain?->user_id===$current->user_id
            &&$claim->domain->account_fingerprint===$r->account_fingerprint;
    }
    /** Caller holds the current operation and account locks, after exact non-default readback. */
    public static function retainId(Operation $r,AccountBinding $binding,#[\SensitiveParameter] string $id): void
    {
        if(!DB::transactionLevel()||$r->server_id!==$binding->serverId||$r->account_fingerprint!==$binding->fingerprint){throw new \DomainException('Profile account changed.');}
        $hash=self::fingerprint($binding,$id);
        $owned=self::ownsFingerprint($r,$hash);
        if($owned===true){return;}
        if($r->profile_fingerprint!==null){throw new \DomainException('Profile identity changed.');}
        if($owned===false){throw new \DomainException('Contact profile is already assigned.');}
        Operations::profile($r,$hash);
    }
    private function authority(Operation $op,\Closure $work,?string $stage=null): mixed
    {
        try {
            $result=$this->claims->withProfileAuthority($op,function($binding,$r)use($work){$this->binding->requireMatch($binding);return $work($r);});
        }catch(ProfileAuthorityMismatch|AccountBindingMismatch $error){
            if($stage!==null&&$this->diagnostic!==null){($this->diagnostic)($stage,false);}
            throw $error;
        }
        if($stage!==null&&$this->diagnostic!==null){($this->diagnostic)($stage,true);}
        return $result;
    }
    private function step(Operation $r,Operation $op): ProfileAttempt
    {
        $s=ProfileAttempt::load((int)$r->id,DB::transactionLevel()>0);
        if(!$s){throw new ProfileAuthorityMismatch('Profile operation authority changed.');}
        $this->matches($r,$op,$s);return $s;
    }
    private function matches(Operation $r,Operation $op,ProfileAttempt $s): void
    {
        if($r->server_id!==$this->binding->serverId||$op->server_id!==$r->server_id||$op->registrar_key!==$this->binding->registrarKey
            ||$r->account_fingerprint!==$this->binding->fingerprint||$op->account_fingerprint!==$r->account_fingerprint
            ||$r->authority_generation!==$op->authority_generation||($op->relationLoaded('domain')&&$op->domain->user_id!==$r->domain->user_id)
            ||$s->payloadDigest!==OperationClaims::payloadDigest($op)
            ||$s->parentClaim!==$op->acquisitionAttempt()?->claimKey()){throw new ProfileAuthorityMismatch('Profile operation authority changed.');}
    }
    private function writer(): OperationWriter {return new OperationWriter($this->clock);}
    private function exchange(string $command,#[\SensitiveParameter] array $parameters,int $remaining): string
    {
        OperationClaims::outside();
        $origin=($this->binding->environment===\Paymenter\Extensions\Servers\Domains\Data\Environment::Live?Environment::Live:Environment::Sandbox)->url($command,true);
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
