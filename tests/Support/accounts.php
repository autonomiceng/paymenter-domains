<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Environment};
use Paymenter\Extensions\Servers\Domains\Models\Account;

if (!function_exists('fixtureAccount')) {
function fixtureAccount(int $serverId, string $registrar, string $identity): array
{
    App\Models\Server::create(['id' => $serverId, 'name' => 'Synthetic registrar', 'extension' => 'Domains', 'type' => 'server', 'enabled' => true]);
    $account = Account::withVerifiedBindingWrite(static fn () => Account::create(['server_id' => $serverId, 'registrar_key' => $registrar, 'environment' => Environment::Test->value, 'stable_identity' => $identity]));
    // Generic arithmetic fixtures retain their known percentage rule; real connections cover the new default.
    \Illuminate\Support\Facades\DB::transaction(static fn()=>\Paymenter\Extensions\Servers\Domains\Staff\Settings\BusinessSetting::saveLocked(\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRules::KEY,\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::DEFAULT));
    return ['server_id' => $serverId, 'registrar_key' => $registrar, 'account_fingerprint' => $account->account_fingerprint];
}

function fixtureBalance(int $serverId, ?array $changes=null): ?object
{
    $account=Account::where('server_id',$serverId)->sole();
    $saved=$account->balance_observation;
    if($changes!==null){$saved=$changes+($saved??[])+['amount'=>null,'currency'=>null,'read_at'=>null,'attempted_at'=>0,'last_error_code'=>null,'source'=>null];$account->updateQuietly(['balance_observation'=>$saved]);}
    return $saved===null?null:(object)$saved;
}
}
