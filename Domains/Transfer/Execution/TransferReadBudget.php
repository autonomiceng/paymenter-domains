<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Transfer\Execution;
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock,ReadLimiter};
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget;
/** A full pass fits 25 reads, below our background/60-total minute guards. A sent transfer is paid work, so only the whole day's limit stops its checks. */
final class TransferReadBudget implements ReadLimiter
{
    private readonly AccountReadBudget $minute;
    private readonly ?ReadLimiter $runtime;
    public function __construct(Clock $clock,?ReadLimiter $runtime=null)
    {
        // Transfer checks share the account minute with searches and ordinary holding refreshes.
        $this->minute=$runtime instanceof AccountReadBudget?$runtime->restricted(25):new AccountReadBudget($clock,25);
        // The standard runtime limiter uses the same ledger. Other deployment guards must still run.
        $this->runtime=$runtime instanceof AccountReadBudget?null:$runtime;
    }
    public function acquire(AccountBinding $binding,RequestOrigin $origin): string
    {
        $token=$this->minute->acquire($binding,$origin);
        try{return json_encode([$token,$this->runtime?->acquire($binding,$origin)],JSON_THROW_ON_ERROR);}
        catch(\Throwable $e){$this->minute->release($binding,$origin,$token);throw $e;}
    }
    public function release(AccountBinding $binding,RequestOrigin $origin,string $token): void
    {
        [$minute,$runtime]=json_decode($token,true,4,JSON_THROW_ON_ERROR);
        try{if($runtime!==null){$this->runtime->release($binding,$origin,$runtime);}}
        finally{$this->minute->release($binding,$origin,$minute);}
    }
}
