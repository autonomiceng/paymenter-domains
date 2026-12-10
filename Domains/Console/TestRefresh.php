<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Console;

use App\Models\Server;
use Paymenter\Extensions\Servers\Domains\Catalogue\CatalogueActivation;
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\TestSetup;
use Paymenter\Extensions\Servers\Domains\Services\AccountBindings;

/** One account feed read and each sold ending's facts. A failed or deferred read refuses; nothing retries it. */
final class TestRefresh extends TestCommand
{
    protected $signature = 'domains:test-refresh {server : Domains server id} {--staff= : Email of the staff user allowed to sync prices}';
    protected $description = 'Refresh Enom TEST catalogue prices on a demo or local site, then check every sold offer';

    protected function work(Server $server): int
    {
        $account = $this->enomAccount($server);
        $identity = static fn (): array => [CatalogueActivation::generation(),
            app(AccountBindings::class)->offerCredentialRevision(AccountBindings::binding($account->fresh()))];
        $before = $identity();
        CatalogueActivation::active($before[0]);
        $catalogue = new TestSetup($account, $this->staff());
        $units = $catalogue->refreshUnits();
        $this->step = 'refreshing the Enom TEST catalogue';
        $catalogue->refresh($before[0]);
        if ($identity() !== $before) {
            throw new TestRefused('the catalogue generation or account credentials changed during the refresh', 'check the account on the registrar page, then run again');
        }
        $this->line('Enom TEST catalogue refreshed with an estimated '.$units.' Enom sends; every sold offer resolves to this seller.');
        return self::SUCCESS;
    }
}
