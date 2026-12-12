<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
use Paymenter\Extensions\Servers\Domains\Catalogue\{Context, Cost, Evaluator, Facts, FeedObserved, Intent, Query, Retail, Revision, Snapshot};
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, CostUnit, Environment};

$now = new DateTimeImmutable('2026-11-10T20:00:00Z');
$seen = $now->modify('-1 hour'); $until = $now->modify('+1 day');
$revision = new Revision(7, 3, 2);
$binding = new AccountBinding('enom', 1, Environment::Test, 'synthetic-account');
$cost = static fn (string $action, int $term, string $amount, CostUnit $unit = CostUnit::TermTotal): Cost =>
    new Cost($action, $term, true, $amount, $unit, 'enom_bulk_bucket_2', $seen, $until);
$facts = new Facts(['register' => [1, 2, 5], 'renew' => [1]], [], true, false, false, 'exact_terms', $seen, $until);
// Enom TEST quotes .net at 15.55 for one year and one yearly rate of 8.95 for two to nine years.
$feed = static fn (array $extra = []): FeedObserved => new FeedObserved($binding, 'net', [$cost('register', 1, '15.5500'), $cost('renew', 1, '8.9500'),
    $cost('register', 2, '8.9500', CostUnit::Annual), $cost('register', 5, '8.9500', CostUnit::Annual), ...$extra]);
$offer = static fn (array $retail, ?FeedObserved $f = null): Snapshot => new Snapshot($f ?? $feed(), $facts, new Intent(defaultLongest: 5), $revision, $revision,
    $retail, $binding, accountReady: true, retainedAnnualRetail: $retail['renew:1']);
$evaluator = new Evaluator;
$two = new Query($binding, ['net'], 'register', 2, expected: ['net' => $revision]);
$five = new Query($binding, ['net'], 'register', 5, expected: ['net' => $revision]);

$retail = ['register:1' => '16.99', 'register:2' => '17.89', 'register:5' => '60.00', 'renew:1' => '9.99'];
foreach ([Context::Staff, Context::Public, Context::Locked] as $context) {
    $d = $evaluator->evaluate($offer($retail), $two, $context, $now);
    same(false, $d->available, 'The selected bracket must be covered');
}
same('below_cost', $evaluator->evaluate($offer($retail), $two, Context::Staff, $now)->reason, 'Staff see the below-cost reason');
$retail['register:2'] = '17.90';
foreach ([[$two, '17.9000'], [$five, '44.7500']] as [$query, $expected]) {
    $d = $evaluator->evaluate($offer($retail), $query, Context::Staff, $now);
    same([true, $expected], [$d->available, $d->staffCost], 'The selected bracket determines cost and the sale floor');
}
echo "multi-year sale cost: ok\n";
