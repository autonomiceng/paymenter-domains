<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. The two test assertions, shared by the source-tree and installed runners.
declare(strict_types=1);
require_once __DIR__.'/request-context.php';

function expect(bool $condition, string $message): void
{
    if (!$condition) { throw new RuntimeException($message); }
}

/** A strict comparison whose failure names the expected and the actual value. */
function same(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message."\nexpected: ".shown($expected)."\nactual:   ".shown($actual));
    }
}

/** Names the caller of every registrar call this script makes itself. The product's own paths name theirs and win. */
function callsAs(\Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer $consumer): void
{ (new ReflectionProperty(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\CallReservations::class, 'consumers'))->setValue(null, [$consumer]); }

/** A value as JSON with its type where JSON hides it, capped so a large row cannot flood the log; never throws. */
function shown(mixed $value): string
{
    // JSON writes every case of an enum without a backing value as 0, so cases go by name, in arrays too.
    $named = static function (mixed $item) use (&$named): mixed {
        return $item instanceof UnitEnum ? $item::class.'::'.$item->name : (is_array($item) ? array_map($named, $item) : $item);
    };
    try {
        $json = json_encode($named($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION
            | JSON_PARTIAL_OUTPUT_ON_ERROR, 16);
    } catch (Throwable) {
        $json = false; // A serializer that throws must not hide the failed assertion.
    }
    $text = $json === false ? get_debug_type($value)
        : (is_object($value) && !$value instanceof UnitEnum ? get_debug_type($value).' '.$json : $json);
    return strlen($text) > 2000 ? substr($text, 0, 2000).' ...' : $text;
}
