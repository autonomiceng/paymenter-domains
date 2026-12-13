<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
use Paymenter\Extensions\Servers\Domains\Catalogue\{Cost, Facts, TermSupport};
use Paymenter\Extensions\Servers\Domains\Data\CostUnit;
$at = static fn (string $v) => new DateTimeImmutable($v);
$throws = static function (callable $f, string $message): void { try { $f(); } catch (InvalidArgumentException|DomainException) { return; } expect(false, $message); };
$now = $at('2026-11-04T12:00:00+00:00');
$facts = new Facts(['register' => [1, 2], 'renew' => range(1, 10), 'transfer' => [1]],
    [], true, true, false, 'synthetic', $now, $now->modify('+1 day'));
$cost = static fn (int $y, ?string $amount, string $until = '2026-11-04T13:00:00+00:00', CostUnit $unit = CostUnit::TermTotal)
    => new Cost('renew', $y, $amount !== null, $amount, $unit, 'synthetic_quote', $at('2026-11-04T11:00:00+00:00'), $at($until));
$costs = ['renew:1' => $cost(1, '14.0000'), 'renew:2' => $cost(2, '24.0000'), 'renew:3' => $cost(3, '36.0000')];
$expiry = $at('2027-11-20T00:00:00+00:00');
$terms = TermSupport::renewal($facts, $costs, $expiry, $now);
same(range(1, 8), array_keys($terms), 'Existing registration time reduces the remaining years');
same('2035-11-20', $terms[8]['expiry'], 'Term extends the current expiry');
same('24.0000', TermSupport::cap($terms, 2)['amount'], 'Term price wins over annual multiplication');
$throws(fn () => TermSupport::cap($terms, 4), 'Missing term cannot create new debt');
same('unknown_price', $terms[4]['reason'], 'Missing price does not borrow another term');
same('provider_disabled', TermSupport::renewal($facts, ['renew:2' => $cost(2, null)], $expiry, $now)[2]['reason'], 'Disabled term stays unavailable');
same('stale_price', TermSupport::renewal($facts, $costs, $expiry, $now->modify('+2 hours'))[2]['reason'], 'Stale term blocked');
same('stale_facts', TermSupport::renewal($facts, $costs, $expiry, $now->modify('+1 day'))[2]['reason'], 'Expired metadata blocks new longer terms');
same([1], array_keys(TermSupport::renewal(null, null, $expiry, $now)), 'Missing catalogue keeps the annual path');
same([], TermSupport::renewal($facts, $costs, $now->modify('+10 years'), $now), 'Nothing fits beyond the horizon');
same('2029-02-28', TermSupport::extend($at('2028-02-29'), 1)->format('Y-m-d'), 'Leap day clips to February');
$issued = ['term' => 2, 'cost_cap' => TermSupport::cap($terms, 2), 'term_rule' => $terms[2]['rule']];
same(true, TermSupport::admits(2, $issued), 'Frozen exact price supports the issued term');
same(false, TermSupport::admits(3, $issued), 'Cannot substitute another term');
same(false, TermSupport::admits(2, ['cost_cap' => ['amount' => '20.0000']] + $issued), 'Lower cap refuses execution');
same(false, TermSupport::admits(2, array_diff_key($issued, ['term_rule' => 1])), 'No longer debt without a frozen cost');

// Paymenter supports APP_TIMEZONE; staff readiness must still use the UTC calendar near midnight.
$zone = date_default_timezone_get();
try {
    date_default_timezone_set('America/Los_Angeles');
    $midnight = $at('2028-02-28T16:30:00-08:00');
    $utcReady = TermSupport::readiness(null, [], $midnight);
    same(range(1, 10), array_keys($utcReady['renew']), 'Staff readiness keeps all ten UTC calendar years in a western timezone');
} finally { date_default_timezone_set($zone); }

// Price lines using the approved mock amounts.
same(['years' => 3, 'first_year' => '12.00', 'renewal' => '14.00', 'renewal_years' => 2, 'total' => '40.00'], TermSupport::lines('12.00', '14.00', 3), 'First year plus renewal x (years - 1)');
same(['26.00', '138.00', '28.00'], [TermSupport::lines('12', '14.00', 2)['total'], TermSupport::lines('12.00', '14.00', 10)['total'], TermSupport::lines('14.00', '14.00', 2)['total']], 'Mock totals');
$throws(fn () => TermSupport::lines('12.00', '14.00', 11), 'Lines stop at ten years');
echo "demo-c terms: ok\n";
