<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Operations\FairDueScan;
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork;

/** The scheduler's refund turn for the accounts given, or for every account: paid returns and then complimentary closures,
 * each run to the end of its list. This is the product's own selection: a request it leaves alone is one the product
 * never returns by itself. Returns how many pages it read. */
function refundTurn(Account ...$accounts): int
{
    $work = app(RuntimeWork::class); $turn = new ReflectionMethod($work, 'refunds'); $pages = 0;
    foreach ($accounts ?: Account::orderBy('server_id')->get() as $account) {
        foreach (['refund' => false, 'complimentary' => true] as $producer => $complimentary) {
            do { $turn->invoke($work, $account, $complimentary, false); $pages++; }
            while ((int) FairDueScan::position($producer, (int) $account->server_id)->after_id !== 0);
        }
    }
    return $pages;
}
