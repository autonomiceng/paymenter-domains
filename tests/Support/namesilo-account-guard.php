<?php
// Synthetic account guard read capacity; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
function withNameSiloGuardLimiter(int $allowed,Closure $run): mixed
{
    $runtime=\Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime::class;
    $contract=Paymenter\Extensions\Servers\Domains\Contracts\ReadLimiter::class;
    $previousRuntime=app()->bound($runtime)?app($runtime):null;
    $previousLimiter=app()->bound($contract)?app($contract):null;
    $limiter=new class($allowed) implements Paymenter\Extensions\Servers\Domains\Contracts\ReadLimiter {
        public int $calls=0;
        public function __construct(public int $remaining){}
        public function acquire(Paymenter\Extensions\Servers\Domains\Data\AccountBinding $binding,Paymenter\Extensions\Servers\Domains\Data\RequestOrigin $origin): string
        {
            $this->calls++;if($this->remaining--<=0){throw new \Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred('Synthetic local capacity refusal');}
            return 'synthetic-lease';
        }
        public function release(Paymenter\Extensions\Servers\Domains\Data\AccountBinding $binding,Paymenter\Extensions\Servers\Domains\Data\RequestOrigin $origin,string $token): void {}
    };
    app()->instance($runtime,new $runtime);app()->instance($contract,$limiter);
    same($limiter,app($contract),'The scoped guard fixture owns its explicit capacity limiter');
    try{return $run($limiter);}finally{
        $previousRuntime!==null?app()->instance($runtime,$previousRuntime):app()->offsetUnset($runtime);
        $previousLimiter!==null?app()->instance($contract,$previousLimiter):app()->offsetUnset($contract);
    }
}
