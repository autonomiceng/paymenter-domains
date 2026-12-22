<?php
// Real action ports with explicitly supplied offline exchanges. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, WriteAcceptance, WriteFeatures};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\{
    AcquisitionPort, AcquisitionPorts, ProfileContactOperations, RegistrationProfiles,
};
use Paymenter\Extensions\Servers\Domains\Storefront\Search\Rdap;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck;
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock,WriteReservation};
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Money};
final class OfflineProfileReservation implements WriteReservation
{
    public ?int $active=null;
    public bool $reserved=false;
    public bool $consumed=false;
    public bool $cap=false;
    public ?Closure $fail=null;
    public function __construct(private readonly AccountBinding $binding,private readonly ?string $expectedFeature=null){}
    public function bindsTo(AccountBinding $binding):bool{return $this->binding->matches($binding);}
    public function run(string $feature,int $id,Closure $work):mixed
    {
        expect(in_array($feature,['registration_contact','transfer_contact'],true),'Contact creation owns acquisition authority');
        if($this->expectedFeature!==null){same($this->expectedFeature,$feature,'Contact creation uses its parent action');}
        expect($this->active===null,'No nested profile send scope');
        $this->active=$id;$this->reserved=$this->consumed=false;
        try{return $work();}finally{$this->active=null;}
    }
    public function reserve(string $command,#[SensitiveParameter] array $parameters,?Money $cost=null):void
    {
        same('contactAdd',$command,'Only creation reserves');
        same(null,$cost,'Profile creation has no monetary spend');
        if($this->fail){($this->fail)();}
        if($this->cap){throw new RuntimeException('Synthetic local cap');}
        $this->reserved=true;
    }
    public function unconsumed(int $id):bool{return $this->active===$id&&$this->reserved&&!$this->consumed;}
}
function offlineRegistrationProfiles(AccountBinding $binding,OperationClaims $claims,Clock $clock,Closure $exchange,?Closure $diagnostic=null):RegistrationProfiles
{
    $reservation=new OfflineProfileReservation($binding);
    $wire=static function(string $origin,string $command,#[SensitiveParameter] array $parameters,int $timeout)use($reservation,$exchange):string {
        if($command==='contactAdd'){
            expect($reservation->active!==null&&$reservation->unconsumed($reservation->active),'Contact creation consumes its own live grant');
            $reservation->consumed=true;
        }
        return $exchange($origin,$command,$parameters,$timeout);
    };
    return new RegistrationProfiles($binding,new ProfileContactOperations($binding,$claims,$clock,$reservation,$wire,$diagnostic));
}
function offlineAcquisition(AccountBinding $binding,AccountBindings $bindings,Clock $clock,WriteFeatures $features,
    Closure $exchange,?TransferPrecheck $precheck=null):AcquisitionPorts
{
    $profiles=$binding->registrarKey==='namesilo'?offlineRegistrationProfiles($binding,new OperationClaims($bindings,$clock),$clock,$exchange):null;
    $accepted=new WriteAcceptance($binding,true,true,25,$profiles,catalogue: $GLOBALS['caps']??null);
    $registration=$binding->registrarKey==='enom'
        ?new Paymenter\Extensions\Servers\Domains\Registrars\Enom\Registration($binding,$exchange)
        :new Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Registration($binding,$profiles,$exchange);
    $transfer=$binding->registrarKey==='enom'
        ?new Paymenter\Extensions\Servers\Domains\Registrars\Enom\Transfer($binding,$exchange)
        :new Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Transfer($binding,$profiles,$exchange);
    $precheck??=new TransferPrecheck(new Rdap($exchange));
    return new AcquisitionPorts($binding,
        AcquisitionPort::registration($binding,$bindings,$clock,$features,$accepted,$registration,$profiles),
        AcquisitionPort::transfer($binding,$bindings,$clock,$features,$accepted,$transfer,$precheck,$profiles));
}
