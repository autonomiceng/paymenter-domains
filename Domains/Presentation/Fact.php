<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Presentation;
use Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay;
use Illuminate\Database\Eloquent\Model;
/** Data a page shows as a value: a model attribute, a date, money, a count, a list of names, a host name or a provider
 * code. No constructor takes free text, so a status word can't arrive as a fact. A constructor that reads data returns
 * null when there is nothing to show; the page then takes a state from Availability instead of printing a blank. */
final class Fact
{
    /** How the value reads: text, code and host are names (host and code in mono), money and count are numbers. */
    public const KINDS = ['text', 'code', 'host', 'money', 'count', 'date', 'entered'];
    /** @param ?list<string> $items The whole list, one per line, when the fact is a list. @param ?string $label Label before a date or time. */
    private function __construct(public readonly string $kind, public readonly string $text, public readonly ?string $datetime = null, public readonly ?string $title = null, public readonly bool $instant = false, public readonly ?array $items = null, public readonly ?string $label = null, public readonly array $dates = [])
    { assert($kind === 'code' || $kind === 'entered' || !self::isWord($text), 'A fact never reads as a state or plain word: '.$text); }

    /** A model attribute. Status and state columns are refused: their word comes from State. */
    public static function attr(Model $model, string $column): ?self
    {
        if (preg_match('/(?:^|_)(?:status|state)$/D', $column) === 1) { throw new \InvalidArgumentException('A status column takes a State, not a fact: '.$column); }
        $value = $model->getAttribute($column);
        if ($value instanceof \BackedEnum) { $value = $value->value; }
        if (is_bool($value) || $value instanceof \DateTimeInterface || !is_scalar($value) && $value !== null) {
            throw new \InvalidArgumentException('Use Plain for a yes or no and Fact::date for a time: '.$column);
        }
        $text = trim((string) $value);
        return $text === '' ? null : new self('text', $text);
    }
    /** @param ?string $label Label before the number, as a time's: "Attempts 7." */
    public static function count(int $count, ?string $label = null): self
    {
        if ($label !== null && (trim($label) === '' || self::isWord(trim($label)))) { throw new \InvalidArgumentException('A count label is a few words, never a state or plain word.'); }
        return new self('count', number_format($count), label: $label === null ? null : trim($label));
    }
    public static function money(?string $decimal, string $currency = 'USD', bool $code = false): ?self
    { return self::moneyText(MoneyDisplay::exact($decimal, $currency, $code)); }
    public static function moneyText(?string $text): ?self
    { return $text === null ? null : new self('money', $text); }
    /** Host lists keep host metadata. At most three names, then a count: "Enom TEST, NameSilo and 4 more". Callers order them, most used first. @param list<string> $names */
    public static function names(array $names): ?self
    {
        $names = array_values(array_filter(array_map(static fn (string $name): string => trim(preg_replace('/\s+/u', ' ', $name)), $names), static fn (string $name): bool => $name !== ''));
        if ($names === []) { return null; }
        $kind = count(array_filter($names, static fn (string $name): bool => self::host($name) !== null)) === count($names) ? 'host' : 'text';
        return new self($kind, implode(', ', array_slice($names, 0, 3)).(count($names) > 3 ? ' and '.(count($names) - 3).' more' : ''));
    }
    /** Our own words as written, so their no-break spaces stay. names() evens out the spaces in a typed or pasted name. */
    public static function words(string $text): self { return new self('text', $text); }
    /** One line a person typed, such as a reason, shown back as typed. It is never a state word: a reason that reads
     * "Failed" is still the reason. Null when nothing was typed. */
    public static function entered(?string $text): ?self
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) $text));
        return $text === '' ? null : new self('entered', $text);
    }
    /** A host name, alone or followed by its addresses, keeps the host look. A bare address among names stays text.
     * @param list<string> $items Every entry, one per line. Null when there is nothing to list.
     * @param array<string,self> $dates A confirmation under the named line, keyed by value so filtering cannot move it. */
    public static function lines(array $items, array $dates = []): ?self
    {
        $items = array_values(array_filter(array_map(static fn (string $item): string => trim(preg_replace('/\s+/u', ' ', $item)), $items), static fn (string $item): bool => $item !== ''));
        if ($items === []) { return null; }
        $hostLine = static function (string $item): bool {
            $tokens = explode(' ', $item);
            $name = array_shift($tokens);
            return self::host($name) !== null && self::ip($name) === null && array_filter($tokens, static fn (string $t): bool => self::ip($t) === null) === [];
        };
        $kind = count(array_filter($items, $hostLine)) === count($items) ? 'host' : 'text';
        return new self($kind, implode(', ', $items), items: $items, dates: $dates);
    }
    /** TLDs, popular ones first: ".com, .net, .org and 596 more". @param list<string> $tlds without the dot */
    public static function tlds(array $tlds): ?self { return $tlds === [] ? null : new self('text', TldNames::summary($tlds)); }
    /** A domain or nameserver name, in mono. Null for anything that isn't a host name. */
    public static function host(?string $name): ?self
    {
        $name = strtolower(rtrim(trim((string) $name), '.'));
        return strlen($name) <= 253 && preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}$/D', $name) === 1 ? new self('host', $name) : null;
    }
    /** An IP address, in mono like a host name. Null for anything that isn't one. */
    public static function ip(?string $ip): ?self
    { return $ip !== null && filter_var($ip, FILTER_VALIDATE_IP) !== false ? new self('host', $ip) : null; }
    /** A provider's own code, in mono, so staff can report it. Null for anything that doesn't look like a code, so provider text never echoes.
     * A code is opaque, so it may be spelled like one of our words ("failed"); it shows as the code under Not recognized, never as the word. */
    public static function code(?string $code): ?self
    { return $code !== null && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:\/-]{0,63}$/D', $code) === 1 ? new self('code', $code) : null; }
    /** A moment. Staff read date and time in their browser's zone (the moment partial), with UTC on hover and the site's
     * staff zone, named, as the text without script. Customers read the date only, a calendar day. $label puts a few
     * words before the value, as in "Next request check <time>". */
    public static function date(int|\DateTimeInterface $at, Reader $reader, ?string $label = null): self
    {
        $label = $label === null ? null : trim($label);
        if ($label === '' || $label !== null && self::isWord($label)) { throw new \InvalidArgumentException('A time label is a few words, never a state or plain word.'); }
        $at = $at instanceof \DateTimeInterface ? $at->getTimestamp() : $at;
        if ($reader === Reader::Customer) { $day = StaffTime::local($at); return new self('date', StaffTime::day($day), $day->format('Y-m-d'), null, false, null, $label); }
        $utc = new \DateTimeImmutable('@'.$at);
        return new self('date', StaffTime::at($at), $utc->format('Y-m-d\TH:i:s\Z'), StaffTime::utc($at), true, null, $label);
    }
    /** A calendar date such as an expiry, the same for every reader, with no zone change. Null when it isn't a date. */
    public static function day(string|\DateTimeInterface|null $date): ?self
    {
        $day = StaffTime::calendarDay($date);
        return $day === null ? null : new self('date', StaffTime::day($day), $day->format('Y-m-d'));
    }
    /** Days around an expiry, as the reminder schedule reads: "60, 30, 7 and 1 day before, 3 days after". Null for no days.
     * @param list<int> $before newest first @param list<int> $after */
    public static function days(array $before, array $after): ?self
    {
        $list = static fn (array $days): string => count($days) > 1 ? implode(', ', array_slice($days, 0, -1)).' and '.end($days) : (string) $days[0];
        $part = static fn (array $days, string $when): ?string => $days === [] ? null : $list($days).' '.(end($days) === 1 ? 'day' : 'days').' '.$when;
        $text = implode(', ', array_filter([$part(array_map('intval', $before), 'before'), $part(array_map('intval', $after), 'after')]));
        return $text === '' ? null : new self('text', $text);
    }
    /** Waits in seconds, as a schedule reads: "15 minutes, 4 hours and 12 hours", "3 days". Null for no waits. @param list<int> $seconds */
    public static function waits(array $seconds): ?self
    {
        $one = static function (int $s): string {
            foreach ([[86400, ' day', ' days'], [3600, ' hour', ' hours'], [60, ' minute', ' minutes'], [1, ' second', ' seconds']] as [$unit, $single, $plural]) {
                if ($s % $unit === 0) { $n = intdiv($s, $unit); return $n.($n === 1 ? $single : $plural); }
            }
            return $s.' seconds';
        };
        $items = array_map($one, array_map('intval', $seconds));
        if ($items === []) { return null; }
        return new self('text', count($items) > 1 ? implode(', ', array_slice($items, 0, -1)).' and '.end($items) : $items[0]);
    }
    /** True when $text is a State or Plain word, so computed text can't pass for one. */
    public static function isWord(string $text): bool
    {
        $text = mb_strtolower(trim($text));
        foreach ([...State::cases(), ...Plain::cases()] as $case) { if (mb_strtolower($case->label()) === $text) { return true; } }
        return false;
    }
}
