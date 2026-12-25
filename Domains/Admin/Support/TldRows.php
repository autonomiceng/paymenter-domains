<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Support;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\{Row, Trace, Value};
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Page\Section;
use Paymenter\Extensions\Servers\Domains\Presentation\{Fact, Missing, Plain, Reader, State};
use Paymenter\Extensions\Servers\Domains\Models\Tld;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\TldFacts;
/** What the TLD page's sections say about prices: one section per registrar account that offers the TLD, and the
 * Activity trace. Facts come from TldFacts; this only places them. */
final class TldRows
{
    private const COST_HELP = 'Registrations and transfers below cost are held. Renewals are billed.';
    /** Every account's Registration row carries the same cost help, so each section reads alone. An account the page head already links ($linked) gets no second link.
     * @param list<array> $accounts TldFacts::accounts() @return list<Section> */
    public static function accounts(array $accounts, bool $costs, ?string $linked = null): array
    {
        return array_map(function (array $a) use ($costs, $linked): Section {
            $fix = $a['fix'] === null ? null : Sheet::link('fix_'.md5($a['name']), $a['fix']['label'], $a['fix']['url']);
            $pricing = Row::make('Pricing', Value::fact(Fact::entered($a['pricing']) ?? Fact::count(0), $a['note'] === '' ? null : $a['note']));
            $registration = self::price('Registration', $a['register']);
            $rows = [$fix === null ? $pricing : $pricing->actions($fix), $costs ? $registration->help(self::COST_HELP) : $registration, self::price('Renewal', $a['renew']),
                self::price('Transfer', $a['transfer']), Row::make('Domains', Value::fact(Fact::count($a['holders'])))];
            $section = Section::make($a['name'].($a['demo'] ? ' (demo data)' : ''), $rows, key: 'account-'.md5($a['name']));
            return $a['url'] === null || $a['url'] === $linked ? $section : $section->link(Sheet::link('open_'.md5($a['name']), \Paymenter\Extensions\Servers\Domains\Staff\Settings\RegistrarFacts::OPEN, $a['url']));
        }, $accounts);
    }
    /** An unsold term can still have a registrar cost. Never present it as the retail price. */
    private static function price(string $label, ?array $p): Row
    {
        if ($p === null) { return Row::make($label, Value::plain(Plain::Off)); }
        $value = $p['value'];
        $cost = $p['cost'] === null ? null : ($p['costMoney'] ? 'Cost '.$p['cost'].'.' : 'Cost missing.');
        if ($value === 'Not for sale') {
            return $p['costMoney'] ? Row::make($label.' cost', Value::fact(Fact::moneyText($p['cost']))) : Row::make($label.' price', Value::plain(Plain::None));
        }
        return Row::make($label, match (true) {
            $value === Missing::LABEL => Value::state(State::NotSet, Reader::Staff, $p['costMoney'] ? $cost : null),
            !$p['money'] => Value::state(State::NotSupported, Reader::Staff),
            $p['below'] => Value::state(State::BelowCost, Reader::Staff, trim($value.'. '.$cost)),
            default => Value::fact(Fact::moneyText($value), $cost),
        });
    }
    /** The rail: the newest changes, with the History tab holding the rest. */
    public static function activity(Tld $t): Section
    {
        $rows = TldFacts::history((int) $t->server_id, (int) $t->id);
        if ($rows === null) { return Section::make('Activity', [Row::make('Changes', Value::state(State::CouldntRead, Reader::Staff, DomainDecisions::CHECK_KEY))]); }
        if ($rows === []) { return Section::make('Activity', [Row::make('Changes', Value::plain(Plain::None))]); }
        $trace = Trace::make(Reader::Staff);
        foreach (array_slice($rows, 0, Sheet::RAIL_STEPS) as $r) {
            $at = is_string($r['time'] ?? null) && ($time = strtotime($r['time'])) !== false ? $time : null;
            $reason = trim((string) ($r['reason'] ?? ''));
            $trace->step((string) $r['change'], null, $at, (string) $r['by'], $reason === '' || Fact::isWord($reason) ? null : $reason);
        }
        return Section::make('Activity', [$trace]);
    }
}
