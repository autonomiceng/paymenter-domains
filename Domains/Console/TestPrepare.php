<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Console;

use App\Models\Server;
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\TestSetup;

/** Reviewed staff choices for an Enom TEST demo. Reads the account feed and each named ending's facts once. */
final class TestPrepare extends TestCommand
{
    protected $signature = 'domains:test-prepare {server : Domains server id} {endings* : Endings to sell as ending:longest-years, for example com:10}
        {--staff= : Email of the staff user the reviews record}';
    protected $description = 'Prepare the Enom TEST catalogue, renewal settings and processing on a demo or local site';

    protected function work(Server $server): int
    {
        $endings = [];
        foreach ((array) $this->argument('endings') as $token) {
            if (!preg_match('/^([a-z0-9][a-z0-9.-]{0,62}):([1-9]|10)$/D', (string) $token, $m) || isset($endings[$m[1]])) {
                throw new TestRefused('an ending given is not a new ending:longest-years pair', 'name each ending once as ending:years from 1 to 10, for example com:10');
            }
            $endings[$m[1]] = (int) $m[2];
        }
        $this->step = 'preparing the Enom TEST catalogue';
        (new TestSetup($this->enomAccount($server), $this->staff()))->prepare($endings);
        $this->line('Enom TEST catalogue prepared: '.implode(', ', array_keys($endings)).'. Processing is on and every offer resolves to this seller.');
        return self::SUCCESS;
    }
}
