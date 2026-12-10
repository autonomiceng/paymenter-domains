<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// The installed paused-site proof counts an unreleased sealed renewal attempt as possibly sent, so a site with that
// request never reads as paused. The read selects sealed attempts whether or not the step still names them; the
// operation writer keeps a sealed attempt current until release, so only the writer's own state is built here.
require_once __DIR__.'/Support/operation-row.php';
require __DIR__.'/Support/renewal-execution.php';
require_once __DIR__.'/Support/stored-waits.php';
use Paymenter\Extensions\Servers\Domains\Console\TestProof;

[$op] = $makeRenewal(placeholderComFixtureName('proof-sealed-renewal-placeholder.com'), paid: false);
// The proof command runs only under the TEST identity; set it after billing so the fixture's renewal gates stay as built.
config(['domains.enom_identity.environment' => 'test']);
// This fixture installs Domains without booting its runtime, so the command is registered here.
Illuminate\Support\Facades\Artisan::registerCommand(new TestProof);
$proof = static function () use ($op): array {
    $code = Illuminate\Support\Facades\Artisan::call('domains:test-proof', ['server' => (int) $op->server_id]);
    $out = json_decode(trim(Illuminate\Support\Facades\Artisan::output()), true, 16, JSON_THROW_ON_ERROR);
    $row = array_values(array_filter($out['requests'], static fn ($r) => $r['request'] === 'request:'.$op->id));
    return [$code, $out['paused'], $row[0]['never_sent'] ?? null, isset($out['fix'])];
};
StoredWait::unpaid($op, 'pending')->check('The unpaid renewal waits for payment with no attempt');
same([0, true, true, false], $proof(), 'An unpaid renewal before any attempt is never-sent and the site can pause');
sealRenewal($op);
same([1, false, false, true], $proof(), 'A sealed renewal attempt keeps the site from pausing and the proof names the fix');
$nativeSuccessful = true;
