<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Support;
use Filament\Actions\Action;
use Illuminate\Contracts\Support\Htmlable;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\{Row, Trace, Value};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Presentation\{Fact, Missing, Reader, State};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\Operations;
/** A registrar request's status, facts and history (RequestFacts, StaffReviewHistory) as panel rows and a trace, for
 * the Detail page type. A missing value takes Not read yet when its cause says nothing is needed, else Couldn't read. */
final class RequestRows
{
    /** The request's own word from the closed list. In progress waits to start (Queued) or on the registrar (Checking).
     * A hold staff placed reads Under review (DESIGN.md Status). @param array{label:string} $status RequestFacts::status() */
    public static function state(array $status, Operation $op): State
    {
        return State::tryFrom(strtolower(str_replace(' ', '_', $status['label'])))
            ?? match ($status['label']) { 'In progress' => Operations::unclaimed($op) ? State::Queued : State::Checking, default => State::UnderReview };
    }
    /** The head owns the state. A scheduled check may need only its date and the check button.
     * @param ?array{string,int} $due */
    public static function notice(string|Htmlable|null $line, ?array $due, ?Action ...$actions): Row
    {
        [$label,$at]=$due??[null,null];
        $when=$at===null?null:Fact::next($at,$label);
        // A time stands beside its label; "due now" is part of the line.
        $value=$line===null?Value::fact($when):Value::fact(Fact::entered(self::sentence($line)),$when?->instant?$label:$when?->text,$when?->instant?Fact::date($at,Reader::Staff):null);
        return Row::noticeText('request',$value,...$actions);
    }
    /** A text fact with its line, or the state its cause gives when it has no value. */
    public static function text(?string $value, ?string $sub = null, ?string $cause = null): Value
    {
        $fact = $value === null ? null : (Fact::host($value) ?? Fact::names([$value]));
        return $fact === null ? self::missing($cause ?? $sub) : Value::fact($fact, self::sentence($sub));
    }
    /** Only the failed check on this hold. Null when the check saved no detail, and registrar text may contain account data. */
    public static function failedCheck(array $failure): ?Row
    {
        $label = match ($failure['step'] ?? null) {
            'availability' => 'Domain availability', 'price' => 'Registrar price', 'balance' => 'Registrar balance', 'contact' => 'Order contact',
            default => null,
        };
        $cause = self::failedCause($failure);
        $code = $failure['registrar_code'] ?? null;
        $detail = is_string($code) && preg_match('/^[0-9]{3,9}$/D', $code) ? 'Registrar code '.$code : null;
        return $label && $cause ? Row::make($label, self::text($cause, $detail)) : null;
    }
    public static function failedCause(array $failure): ?string
    {
        return match ($failure['cause'] ?? null) {
            'incomplete' => 'Incomplete response', 'not_sent' => 'Check not sent', 'error_reply' => 'Unusable response',
            'no_reply' => 'No usable reply', 'not_usd' => 'Balance must be in USD',
            default => null,
        };
    }
    /** A moment, or the state its cause gives when none was saved. */
    public static function time(?\DateTimeInterface $at, string $cause): Value
    { return $at === null ? self::missing($cause) : Value::fact(Fact::date($at, Reader::Staff)); }
    /** The invoice: its state with the invoice name and Auto Pay under it. A linked invoice with no readable state keeps its name. */
    public static function invoice(?string $name, ?string $state, ?string $sub): Value
    {
        if ($state === 'Refunded' && $name !== null) { return self::text($name, implode('. ', array_filter([$state, $sub]))); }
        $word = match ($state) { 'Paid' => State::Paid, 'Unpaid' => State::Unpaid, State::PaymentProcessing->label() => State::PaymentProcessing, 'Cancelled' => State::Cancelled, default => null };
        if ($word === null || $name === null) { return self::text($name, $sub); }
        return Value::state($word, Reader::Staff, self::sentence(implode('. ', array_filter([$name, $sub]))));
    }
    /** History rows, newest first, as rail steps. A step shows only its own outcome, as an event named by a status word
     * ("Completed"). The request's current word stays at the top of the page, never on its newest event.
     * @param list<array{time:?string,event:string,sub:?string,by:?string}> $rows */
    public static function trace(array $rows): Trace
    {
        $trace = Trace::make(Reader::Staff);
        foreach ($rows as $r) {
            $at = is_string($r['time'] ?? null) && ($t = strtotime($r['time'])) !== false ? $t : null;
            $reason = self::sentence($r['sub'] ?? null);
            $trace->step((string) $r['event'], self::own((string) $r['event']), $at, $r['by'] ?? null, $reason !== null && !Fact::isWord($reason) ? $reason : null);
        }
        return $trace;
    }
    /** The status word an event's name is, if it is one. */
    private static function own(string $text): ?State
    {
        $text = mb_strtolower(rtrim(trim($text), '.'));
        foreach (State::cases() as $case) { if (mb_strtolower($case->label()) === $text) { return $case; } }
        return null;
    }
    private static function missing(?string $cause): Value
    {
        $cause = self::sentence($cause);
        return Value::state($cause !== null && Missing::needsNothing($cause) ? State::NotReadYet : State::CouldntRead, Reader::Staff, $cause);
    }
    /** Plain text for the line under a value. A lone state or plain word gets its full stop, so it reads as a sentence. */
    public static function sentence(mixed $text): ?string
    {
        if ($text instanceof Htmlable) { $text = html_entity_decode(strip_tags($text->toHtml()), ENT_QUOTES); }
        $text = is_string($text) ? trim((string) preg_replace('/\s+/u', ' ', $text)) : '';
        if ($text === '') { return null; }
        return Fact::isWord($text) ? $text.'.' : $text;
    }
}
