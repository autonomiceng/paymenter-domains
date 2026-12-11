<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. The two test assertions, shared by the source-tree and installed runners.
declare(strict_types=1);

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

/** A value as JSON with its type where JSON hides it, capped so a large row cannot flood the log. */
function shown(mixed $value): string
{
    $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION
        | JSON_PARTIAL_OUTPUT_ON_ERROR, 16);
    $text = $json === false ? get_debug_type($value) : (is_object($value) ? get_debug_type($value).' '.$json : $json);
    return strlen($text) > 2000 ? substr($text, 0, 2000).' ...' : $text;
}
