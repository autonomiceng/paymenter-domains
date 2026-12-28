<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Support;
use Filament\Actions\Action;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\{Row, Value};
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementProgress;
use Paymenter\Extensions\Servers\Domains\Presentation\{Fact, Missing, Plain, Reader, State};
/** A domain's facts (DomainDecisions) as panel rows, for the domain's Detail page. A value the registrar did not return
 * reads Couldn't read, one not read yet Not read yet; On, Off and the other plain words stay plain. An open alert keeps
 * the value and says the alert under it; a change in progress takes the place of the edit button but leaves read access. */
final class DomainRows
{
    /** One fact row: its value, the line under it, its "?", its alert or change, and at most two actions. Only a change still waiting with no step of its own trades its delay sentence for its request's link; the row's own actions stay as the page gave them. */
    public static function row(string $label, array $fact, array $actions = [], ?string $shown = null, bool $besideAction = false): Row
    {
        [$sub, $link] = RegistrarRows::line($fact['sub'] ?? null, 'row_'.substr(md5($label), 0, 6));
        $alert = $fact['value'] !== null && in_array($fact['tone'] ?? null, ['danger', 'warning'], true) && $sub !== null;
        $value = self::value($fact, $alert ? null : $sub);
        if (in_array($label, ['Service','Registrar'], true)) { $value = $value->linked($fact['url'] ?? null); }
        $row = Row::make($shown ?? $label, $value)->key('fact_'.md5($label));
        if ($alert) { $row->result(Value::state($fact['tone'] === 'danger' ? State::Failed : State::NeedsReview, Reader::Staff, $sub)); }
        $progress = $fact['progress'] ?? null;
        $request = ($progress['waiting'] ?? false) && $progress['text'] === ManagementProgress::SLOW && ($url = \Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainNotices::requestUrl(['request' => $progress['delayed'] ?? null])) !== null ? Sheet::link('row_request', 'Open request #'.$progress['delayed'], $url) : null;
        if (isset($progress['emailRequest']) && ($url = \Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainNotices::requestUrl(['request'=>$progress['emailRequest']]))) {
            $request = Sheet::link('code_request', 'Request #'.$progress['emailRequest'], $url);
        }
        if (is_array($progress)) { self::progress($row, $progress, $alert, $besideAction, $request !== null); }
        if (isset($fact['registrarWarning'])) { $row->result(Value::state(State::NeedsReview, Reader::Staff, $fact['registrarWarning'])); }
        $actions = array_values(array_filter([...$actions, $link, $request]));
        $actions = array_slice($actions, 0, Row::MAX_ACTIONS);
        if ($actions !== []) { $row->actions(...$actions); }
        // A row the customer's page explains says the customer's line. A row only staff have brings its own.
        if (($help = \Paymenter\Extensions\Servers\Domains\Presentation\OwnerHelp::staff($label) ?? $fact['help'] ?? null)) { $row->help((string) $help); }
        return $row->lines($fact['lines'] ?? []);
    }
    /** A change line on $row: waiting, or its result by tone. A row with an open alert keeps the alert as its result. $linked: the change takes too long and the row links its request, so Delayed stands with no sentence that repeats it. */
    public static function progress(Row $row, array $progress, bool $alert = false, bool $besideAction = false, bool $linked = false): Row
    {
        if (($text = RegistrarRows::sentence($progress['text'] ?? null)) === null) { return $row; }
        if ($progress['waiting'] ?? false) {
            $state = Value::state(($progress['delayed'] ?? false) ? State::Delayed : (($progress['tone'] ?? null) === 'warning' ? State::NeedsReview : ($progress['state'] ?? State::Checking)), Reader::Staff, $linked || $progress['text'] === State::Checking->label() ? null : $text);
            return $besideAction || $linked ? $row->result($state) : $row->running($state);
        }
        if (!$alert && isset($progress['emailRequest'])) { return $row->result(Value::warning($text)); }
        return $alert ? $row : $row->result(Value::state(match ($progress['tone'] ?? null) { 'danger' => State::Failed, 'warning' => State::NeedsReview, default => State::Completed }, Reader::Staff, $progress['text'] === ManagementProgress::SAVED ? null : $text));
    }
    /** A fact's value. $sub is the sentence under it. */
    public static function value(array $fact, ?string $sub): Value
    {
        if (isset($fact['confirmed'])) { return self::family(['kind'=>'switch','state'=>'complete','read_failed'=>true,'confirmed'=>$fact['confirmed']],$fact['shownReads']??[]); }
        $v = $fact['value'];
        if ($v instanceof Value) { return $v; }
        // A complete read that found nothing saved here is a setting to add, not a failed read.
        if ($v === null && ($fact['read'] ?? null) === 'complete') { return Value::state(State::NotSet, Reader::Staff, $sub); }
        if ($v === null) { return Value::state($sub !== null && Missing::needsNothing($sub) ? State::NotReadYet : State::CouldntRead, Reader::Staff, $sub); }
        if ($v === Missing::NOT_READ) { return Value::state(State::NotReadYet, Reader::Staff, $sub); }
        if (isset($fact['at']) && (is_int($fact['at']) || $fact['at'] instanceof \DateTimeInterface)) { return Value::fact(Fact::date($fact['at'], Reader::Staff), $sub); }
        if (is_array($v)) {
            // A list of sentences (open alerts) is a job: every sentence stays on the page, under Needs review.
            if (array_filter($v, static fn (mixed $i): bool => (bool) preg_match('/[.!?]$/', trim((string) $i))) !== []) {
                return Value::state(State::NeedsReview, Reader::Staff, RegistrarRows::sentence(implode(' ', array_filter([...array_map(static fn (mixed $i): string => trim((string) $i), $v), $sub]))));
            }
            $f = Fact::lines(array_map('strval', $v));
        } else {
            if (($plain = Plain::tryFrom(strtolower((string) preg_replace('/[^A-Za-z]+/', '_', trim((string) $v))))) !== null) { return Value::plain($plain, $sub); }
            if (($state = RegistrarRows::state((string) $v)) !== null) { return Value::state($state, Reader::Staff, $sub); }
            $f = Fact::names([(string) $v]);
        }
        if ($f === null) { return Value::state(is_array($v) ? State::NotSet : State::CouldntRead, Reader::Staff, $sub); }
        $at = $fact['asOf'] ?? null;
        if (is_string($at)) { $at = strtotime($at) ?: null; }
        if (!is_int($at) && !$at instanceof \DateTimeInterface) { return Value::fact($f, $sub); }
        return Value::fact($f, trim($sub.' As of'), Fact::date($at, Reader::Staff));
    }
    /** A registrar record family's read state, for a row with no saved value of its own. $shown: read times the page says above it. */
    public static function family(array $family, array $shown = []): Value
    {
        return \Paymenter\Extensions\Servers\Domains\Presentation\RecordFamilies::value($family,Reader::Staff,$shown);
    }
    /** One notice for a section from its items, most urgent first: their sentences in order, with the first action.
     * A failed read says since when the records are incomplete in place of its shared reason and its times. Under it
     * staff keep any step they have, that its retries stopped, and the fixed cause or saved error the reader kept
     * (HoldingReadRetry::reason, ReadFailure::detail). Diagnostic details stay in the saved read. The rows below keep what was last confirmed.
     * @param list<array{0:State,1:mixed,2:?Action}> $items */
    public static function notice(string $key, array $items, string $record, ?array $read=null): ?Row
    {
        $items = array_values(array_filter($items, static fn (array $i): bool => RegistrarRows::sentence($i[1]) !== null));
        if ($items === []) { return null; }
        $action = array_values(array_filter(array_column($items, 2)))[0] ?? null;
        $said = static fn (array $list): string => implode(' ', array_map(static fn (array $i): string => (string) RegistrarRows::sentence($i[1]), $list));
        $stopped = $read !== null && $read['read_stopped'] && !($read['read_retry_at'] ?? null) && ($n = $read['read_attempts']) ? 'Stopped after '.$n.($n === 1 ? ' attempt.' : ' attempts.') : null;
        if (($read['read_failed'] ?? false) && ($since = strtotime((string) ($read['read_since'] ?? $read['read_failed_at'])))) {
            $value = Value::stateAt(State::CouldntRead, Reader::Staff, 'Incomplete since', Fact::date($since, Reader::Staff));
            $step = implode(' ', array_filter([$said(array_filter($items, static fn (array $i): bool => RegistrarRows::sentence($i[1]) !== ($read['read_cause'] ?? null))), $stopped, $read['read_reason'] ?? null]));
            if ($step !== '') { $value = $value->note($step); }
            return Row::notice($key, $value, $action);
        }
        // A read with no failure time keeps its reason.
        $value = Value::state($items[0][0], Reader::Staff, $said($items), $record);
        if ($stopped !== null) { $value = $value->note($stopped); }
        $next = $read === null ? null : $read['read_retry_at'] ?? ($read['read_queued'] ? null : $read['next_read']);
        return Row::notice($key, $next === null ? $value : $value->next((int) $next, 'Next check'), $action);
    }
}
