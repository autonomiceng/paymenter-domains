<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Console;

use App\Models\Server;
use Paymenter\Extensions\Servers\Domains\Models\{Account, SalesPolicy};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarFactories;
use Paymenter\Extensions\Servers\Domains\Services\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\TestSetup;

/** Reviewed staff choices for a TEST demo. Reads the account feed and each named ending's facts once. */
final class TestPrepare extends TestCommand
{
    protected $signature = 'domains:test-prepare {server : Domains server id} {endings* : Endings to sell as ending:longest-years, for example com:10}
        {--staff= : Email of the staff user the reviews record} {--first-free : Sell only the first ending given that no other account sells}';
    protected $description = 'Prepare the TEST catalogue, renewal settings and processing on a demo or local site';

    public static function nameSiloAccount(Server $server): ?Account
    {
        $account = Account::where('server_id', $server->id)->where('registrar_key', 'namesilo')->first();
        if ($account && !RegistrarFactories::runtimeAvailable(AccountBindings::binding($account))) {
            throw new TestRefused('the NameSilo TEST catalogue is unavailable',
                'enable the local TEST catalogue and upgrade any balance-only enrollment with domains:test-enroll --upgrade');
        }
        return $account;
    }

    protected function work(Server $server): int
    {
        $endings = [];
        foreach ((array) $this->argument('endings') as $token) {
            if (!preg_match('/^([a-z0-9][a-z0-9.-]{0,62}):([1-9]|10)$/D', (string) $token, $m) || isset($endings[$m[1]])) {
                throw new TestRefused('an ending given is not a new ending:longest-years pair', 'name each ending once as ending:years from 1 to 10, for example com:10');
            }
            $endings[$m[1]] = (int) $m[2];
        }
        $account = self::nameSiloAccount($server) ?? $this->enomAccount($server);
        $name = $account->registrar_key === 'namesilo' ? 'NameSilo' : 'Enom';
        $this->step = 'preparing the '.$name.' TEST catalogue';
        if ($this->option('first-free')) {
            // A saved seller keeps its ending even while its sales are paused, so only an ending with none, or this one, is free.
            $sellers = SalesPolicy::whereIn('tld', array_keys($endings))->pluck('server_id', 'tld');
            $endings = array_slice(array_filter($endings, static fn ($ending) => ($sellers[$ending] ?? $server->id) === $server->id, ARRAY_FILTER_USE_KEY), 0, 1, true)
                ?: throw new TestRefused('every ending given already has another seller', 'name an ending no other account sells');
        }
        (new TestSetup($account, $this->staff()))->prepare($endings);
        $this->line($name.' TEST catalogue prepared: '.implode(', ', array_keys($endings)).'. Processing is on and every offer resolves to this seller.');
        return self::SUCCESS;
    }
}
