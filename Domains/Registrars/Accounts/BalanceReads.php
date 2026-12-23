<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Accounts;
use Illuminate\Support\Facades\{DB,Log,Schema};
use Paymenter\Extensions\Servers\Domains\Contracts\RegistrarDriver;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Disposition,DriverResult,Money,RequestContext};
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestCallLimit;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred;
/** Recording never changes a spending guard's result or makes another provider request. */
final class BalanceReads
{
    public static function read(RegistrarDriver $reader, RequestContext $context, string $source): DriverResult
    {
        $remaining = $context->budget->remaining();
        try {
            $result = $reader->balance($context);
            $context->binding->requireMatch($result->binding);
        } catch (\Throwable $e) {
            self::recordRead($context->binding,$context,$remaining,$source,error:$e);
            throw $e;
        }
        $money = $result->disposition === Disposition::Accepted ? $result->evidence()->balance : null;
        self::recordRead($context->binding,$context,$remaining,$source,$money);
        return $result;
    }
    /** Local refusals retain the last balance; accepted money may come from a cached read. */
    public static function recordRead(AccountBinding $binding, RequestContext $context, int $remaining, string $source, ?Money $money=null, ?\Throwable $error=null): void
    {
        $consumed=$context->budget->remaining()<$remaining;
        if($error!==null){
            if(!$consumed||$error instanceof ReadDeferred||$error instanceof EnomTestCallLimit||$error instanceof \PDOException){return;}
            $money=null;
        }
        if($money||$consumed){self::record($binding,$money,$context->now(),$source,$money?null:'read_failed');}
    }
    public static function record(AccountBinding $binding, ?Money $money, \DateTimeImmutable $at, string $source, ?string $error=null): void
    {
        // Standalone protocol tests and pre-upgrade fixtures have no extension storage.
        try {
            if (!class_exists(DB::class) || !app()->bound('db') || !Schema::hasColumn('domains_accounts','balance_observation')) { return; }
            if (!in_array($source,['daily','preflight','renewal','manual'],true)) { throw new \LogicException('Invalid balance source.'); }
            DB::transaction(function()use($binding,$money,$at,$source,$error):void {
                $a=Account::where('server_id',$binding->serverId)->lockForUpdate()->firstOrFail();
                $binding->requireMatch(AccountBindings::binding($a));
                $row=$a->balance_observation??['amount'=>null,'currency'=>null,'read_at'=>null];
                if (($row['attempted_at']??0)>$at->getTimestamp()) { return; }
                $values=['source'=>$source,'attempted_at'=>$at->getTimestamp(),
                    'last_error_code'=>$money?null:(in_array($error,['read_failed','rate_limited','configuration_unavailable'],true)?$error:'read_failed')];
                if ($money) { $values += ['amount'=>$money->amount,'currency'=>$money->currency,'read_at'=>$at->getTimestamp()]; }
                $a->updateQuietly(['balance_observation'=>$values+$row]);
                if ($money) { AccountReadBudget::saveRefusedKey($binding, null); }
                if($money?->currency==='USD'){
                    // A failed notice step keeps this balance; the episode retries on the next read.
                    try{DB::transaction(fn()=>RegistrarBalances::observe($a,$money->amount,$at));}
                    catch(\PDOException $e){throw $e;}
                    catch(\Throwable $e){Log::warning('Registrar balance notice will be retried.',['exception_class'=>$e::class]);}
                }
            });
        } catch (\Throwable $e) { Log::warning('Registrar balance could not be recorded.',['exception_class'=>$e::class]); }
    }
}
