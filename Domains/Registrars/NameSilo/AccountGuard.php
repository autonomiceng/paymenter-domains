<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;
use App\Models\Server;
use Illuminate\Support\Facades\Log;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,RequestContext};
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Operations\WriteHeld;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred;
/** Before a paid request: the account is still enabled, bound as the request expects and configured. No identity claim. */
final class AccountGuard
{
    public static function check(AccountBinding $binding,RequestContext $ctx): void
    {
        OperationClaims::outside();$binding->requireMatch($ctx->binding);
        try {
            if($binding->registrarKey!=='namesilo'){throw new \DomainException;}
            Server::whereKey($binding->serverId)->where('extension','Domains')->where('enabled',true)->firstOrFail();
            $binding->requireMatch(AccountBindings::binding(Account::where('server_id', $binding->serverId)->sole()));
            if (!app(AccountBindings::class)->configurationAvailable($binding->serverId)) { throw new \DomainException; }
        }catch(ReadDeferred|\PDOException $error){throw $error;}
        catch(\Throwable $e){
            try{Log::warning('NameSilo account guard held a request.',['exception_class'=>$e::class]);}
            catch(\Throwable){ /* Diagnostics must not bypass the hold. */ }
            throw new WriteHeld('namesilo_account_guard');
        }
    }
}
