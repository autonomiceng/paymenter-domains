<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Support;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\{Partial, Row, Trace, Value};
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Page\Section;
use Paymenter\Extensions\Servers\Domains\Presentation\{Fact, Missing, Plain, Reader, State};
use Paymenter\Extensions\Servers\Domains\Models\Tld;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\{SellTable, TldFacts};
/** What the TLD page's sections say about prices: one section per registrar account that offers the TLD, and the
 * Activity trace. Facts come from TldFacts; this only places them. */
final class TldRows
{
    /** Keep one set of column headings across accounts. Compare only matching terms. */
    public static function accounts(array $accounts, bool $costs, ?string $linked = null): array
    {
        if (!$accounts) { return []; }
        $bands = [];
        $seller = collect($accounts)->firstWhere('selling', true);
        foreach (collect($accounts)->sortByDesc('seller') as $account) {
            $rows = [];
            foreach (['register'=>'Registration', 'renew'=>'Renewal', 'transfer'=>'Transfer'] as $action=>$label) {
                $price = $account[$action];
                $term = $price['term'] ?? 1;
                $current = $seller[$action] ?? null;
                $missing = match (true) {
                    $price === null => 'Off',
                    $price['money'] => null,
                    $price['value'] === Missing::LABEL => 'Not set',
                    $price['value'] === 'Not for sale' => 'Not for sale',
                    default => 'Not offered',
                };
                $rows[] = [
                    'key'=>$action.':'.$term, 'label'=>$label.($term === 1 ? '' : ', '.$term.' years'),
                    'cost'=>($price['costMoney'] ?? false) ? $price['cost'] : null,
                    'price'=>$price['value'] ?? null, 'missing'=>$missing, 'profit'=>$price['profit'] ?? null,
                    'gain'=>!$account['seller'] && ($current['term'] ?? null) === $term
                        && SellTable::tone($price['profit'] ?? null, $current['profit']) === 'success',
                    'note'=>($price['below'] ?? false) ? TldFacts::BELOW_COST : null,
                ];
            }
            if ($account['url'] === $linked) { $account['url'] = null; }
            $bands[] = $account + ['rows'=>$rows];
        }
        return [Section::body('account-prices', [Partial::make('domains::admin.price-table', [
            'bands'=>$bands, 'costs'=>$costs, 'compare'=>false, 'caption'=>'Registrar prices',
        ])])];
    }
    /** The rail: the newest changes, with the History tab holding the rest. */
    public static function activity(Tld $t): Section
    {
        $rows = TldFacts::history((int) $t->server_id, (int) $t->id);
        if ($rows === null) { return Section::make('Latest change', [Row::make('Changes', Value::state(State::CouldntRead, Reader::Staff, DomainDecisions::CHECK_KEY))]); }
        if ($rows === []) { return Section::make('Latest change', [Row::make('Changes', Value::plain(Plain::None))]); }
        $trace = Trace::make(Reader::Staff);
        foreach (array_slice($rows, 0, 1) as $r) {
            $at = is_string($r['time'] ?? null) && ($time = strtotime($r['time'])) !== false ? $time : null;
            $reason = trim((string) ($r['reason'] ?? ''));
            $trace->step((string) $r['change'], null, $at, (string) $r['by'], $reason === '' || Fact::isWord($reason) ? null : $reason);
        }
        return Section::make('Latest change', [$trace]);
    }
}
