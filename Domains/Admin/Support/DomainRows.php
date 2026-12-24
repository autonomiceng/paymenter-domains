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
    /** One fact row: its value, the line under it, its "?", its alert or change, and at most two actions. */
    public static function row(string $label, array $fact, array $actions = [], ?string $shown = null, bool $besideAction = false): Row
    {
        [$sub, $link] = RegistrarRows::line($fact['sub'] ?? null, 'row_'.substr(md5($label), 0, 6));
        $alert = $fact['value'] !== null && in_array($fact['tone'] ?? null, ['danger', 'warning'], true) && $sub !== null;
        $row = Row::make($shown ?? $label, self::value($fact, $alert ? null : $sub))->key('fact_'.md5($label));
        if ($alert) { $row->result(Value::state($fact['tone'] === 'danger' ? State::Failed : State::NeedsReview, Reader::Staff, $sub)); }
        $progress = $fact['progress'] ?? null;
        if (is_array($progress)) { self::progress($row, $progress, $alert, $besideAction); }
        $actions = array_values(array_filter([...$actions, $link]));
        $actions = array_slice($actions, 0, Row::MAX_ACTIONS);
        if ($actions !== []) { $row->actions(...$actions); }
        if (!empty($fact['help'])) { $row->help((string) $fact['help']); }
        return $row;
    }
    /** A change line on $row: waiting, or its result by tone. A row with an open alert keeps the alert as its result. */
    public static function progress(Row $row, array $progress, bool $alert = false, bool $besideAction = false): Row
    {
        if (($text = RegistrarRows::sentence($progress['text'] ?? null)) === null) { return $row; }
        if ($progress['waiting'] ?? false) {
            $state = Value::state(($progress['delayed'] ?? false) ? State::Delayed : (($progress['tone'] ?? null) === 'warning' ? State::NeedsReview : ($progress['state'] ?? State::Checking)), Reader::Staff, $progress['text'] === State::Checking->label() ? null : $text);
            return $besideAction ? $row->result($state) : $row->running($state);
        }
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
     * @param list<array{0:State,1:mixed,2:?Action}> $items */
    public static function notice(string $key, array $items, string $record, ?array $read=null): ?Row
    {
        $items = array_values(array_filter($items, static fn (array $i): bool => RegistrarRows::sentence($i[1]) !== null));
        if ($items === []) { return null; }
        $action = array_values(array_filter(array_column($items, 2)))[0] ?? null;
        // Staff read a failed read's fixed cause in place of the shared reason it explains (HoldingReadRetry::reason).
        $cause = $read['read_reason'] ?? null; $replaced = false;
        $line = implode(' ', array_map(static function (array $i) use ($cause, $read, &$replaced): string {
            $sentence = (string) RegistrarRows::sentence($i[1]);
            if ($cause === null || $sentence !== $read['read_cause']) { return $sentence; }
            $replaced = true; return $cause;
        }, $items));
        if ($cause !== null && !$replaced) { $line .= ' '.$cause; }
        $value=Value::state($items[0][0],Reader::Staff,$line,$record);
        if ($read) {
            if ($read['read_failed_at']) { $value=$value->when(strtotime($read['read_failed_at']),'Last failure'); }
            if (($next=$read['read_retry_at']??($read['read_queued']?null:$read['next_read']))!==null) { $value=$value->when($next,'Next check'); }
            // The failed-read streak and its saved error say since when, how many reads failed and what the reader saw (ReadFailure::detail).
            // The first failure starts the streak, so its start shows only once a later failure differs (P-WRD-2).
            if (($since=$read['read_since']??null)&&strtotime($since)!==strtotime((string)$read['read_failed_at'])) { $value=$value->when(strtotime($since),'Failing since'); }
            // A daily retry runs past the capped tries, so it counts the streak; otherwise the tries are the count.
            if (($read['read_retry_at']??null)&&($read['read_failures']??null)) { $value=$value->detail(Fact::count($read['read_failures'],'Attempts')); }
            elseif ($n=$read['read_attempts']) { $value=$value->note(($read['read_stopped']&&!($read['read_retry_at']??null)?'Stopped after ':'').$n.($n===1?' attempt.':' attempts.')); }
            if ($read['read_error']??null) { $value=$value->detail(...array_filter(array_map(Fact::code(...),explode(' at ',$read['read_error'])))); }
        }
        return Row::notice($key,$value,$action);
    }
}
