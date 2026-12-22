<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Money};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\LiveReservations;
use Paymenter\Extensions\Servers\Domains\Registrars\{Contract\LiveReservationLimit,Dispatch\CallConsumer};
/** Worker-local transport guard. Armed after fresh funded admission, before the engine seals the attempt. */
final class SendReservation implements \Paymenter\Extensions\Servers\Domains\Contracts\WriteReservation
{
    private ?array $scope=null;
    public function __construct(private readonly AccountBinding $binding,private readonly NameSiloLiveReservationPolicy|TestReservationPolicy $policy,
        private readonly ?\Closure $acceptsSend = null) {}
    public function bindsTo(AccountBinding $binding): bool {return $this->binding->matches($binding);}
    public function run(string $feature,int $operationId,\Closure $work): mixed
    {
        $contact=in_array($feature,['registration_contact','transfer_contact'],true);
        if($this->scope!==null||$operationId<1||(!$contact&&!in_array($feature,['registration','transfer','renewal','management'],true))){throw new LiveReservationLimit;}
        $policyFeature=$contact?'management':$feature;
        $this->policy->requireFeature($this->binding,$policyFeature);
        $this->scope=['feature'=>$feature,'policy'=>$policyFeature,'contact'=>$contact,'id'=>$operationId,'grant'=>null,'consumed'=>false];
        try { return $work(); }
        finally {
            $scope = $this->scope;
            $this->scope = null;
            if (!$scope['consumed'] && isset($scope['return'])) { $scope['return'](); }
        }
    }
    public function reserve(string $command,#[\SensitiveParameter] array $parameters,?Money $cost=null): void
    {
        OperationClaims::outside();
        $s=$this->scope;
        if(!$s||$s['grant']!==null||$s['consumed']){throw new LiveReservationLimit;}
        $feature=AdmittedTransport::feature($command);
        if($feature!==$s['policy']||($s['contact']&&$command!=='contactAdd')||in_array($command,['registerDomain','transferDomain','renewDomain'],true)&&($cost===null||$cost->currency!=='USD'||!preg_match('/[1-9]/',$cost->amount))){throw new LiveReservationLimit;}
        AdmittedTransport::parameters($command,$parameters);
        $this->policy->requireFeature($this->binding,$feature);
        $digest = self::digest($parameters);
        [$day, $return] = (new LiveReservations($this->policy, $this->binding->environment))->reserveCall($this->binding, $command, $cost, CallConsumer::operation($s['feature']));
        $this->scope['grant'] = [$command, $digest, $day];
        $this->scope['return'] = $return;
    }
    private static function digest(#[\SensitiveParameter] array $parameters): string
    {ksort($parameters);return hash('sha256',json_encode($parameters,JSON_THROW_ON_ERROR));}
    public function consume(string $command,#[\SensitiveParameter] array $parameters,\Closure $prepareDeadline): void
    {
        $s=$this->scope;$g=$s['grant']??null;
        if(!$g||$s['consumed']||$g!==[$command,self::digest($parameters),LiveReservations::day()]){throw new LiveReservationLimit;}
        $this->policy->requireFeature($this->binding,$s['policy']);
        if ($this->acceptsSend !== null && !($this->acceptsSend)($s['feature'],$command)) { throw new LiveReservationLimit; }
        $prepareDeadline();
        if ($g[2] !== LiveReservations::day()) { throw new LiveReservationLimit; }
        $this->scope['consumed']=true;
    }
    public function unconsumed(int $operationId): bool
    {return $this->scope!==null&&$this->scope['id']===$operationId&&$this->scope['grant']!==null&&!$this->scope['consumed'];}
    public function __debugInfo(): array {return [];}
    public function __serialize(): never {throw new \LogicException('Send reservations cannot be persisted.');}
    public function __clone(): void {throw new \LogicException('Send reservations cannot be cloned.');}
}
