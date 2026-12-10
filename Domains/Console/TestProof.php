<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Console;

use App\Models\Server;
use Paymenter\Extensions\Servers\Domains\Operations\Work\LifecycleProof;

/**
 * Whether the named servers can pause: the lifecycle digest, whether nothing runs, and each open request with whether
 * it was never sent. A sent acquisition, any management attempt or an unreleased sealed renewal, current or not,
 * keeps the site from pausing. Reads at most LifecycleProof::ROWS rows per table. Exits 1 when not paused, with the fix.
 */
final class TestProof extends TestCommand
{
    protected $signature = 'domains:test-proof {server : Domains server id} {--also=* : Further Domains server ids in the same scope} {--observe : Refuse queued work instead of reporting scheduler work}';
    protected $description = 'Print the paused-site proof for TEST servers as JSON without changing anything';

    protected function work(Server $server): int
    {
        $servers = [(int) $server->id];
        foreach ((array) $this->option('also') as $id) {
            if (!Server::whereKey((int) $id)->where('extension', 'Domains')->exists()
                || \Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id', (int) $id)->where('environment', '!=', 'test')->exists()) {
                throw new TestRefused('a server id given with --also is not a TEST Domains server', 'pass only Domains server ids without a live account with --also');
            }
            $servers[] = (int) $id;
        }
        $this->step = 'reading the lifecycle proof';
        $proof = LifecycleProof::snapshot(['servers' => array_values(array_unique($servers))], siteWide: true, observe: (bool) $this->option('observe'));
        if (!$proof['paused']) {
            $proof['fix'] = 'Let the queue worker finish running work and resolve each open request listed here on the Domains page, then run domains:test-proof again.';
        }
        $this->line(json_encode($proof, JSON_THROW_ON_ERROR));
        return $proof['paused'] ? self::SUCCESS : self::FAILURE;
    }
}
