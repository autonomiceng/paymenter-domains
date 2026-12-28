<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registration\Checkout;

/** One set of local reads for all lines of a cart, where a line that can't be read refuses only itself. */
final class SharedRead
{
    /**
     * Reads the lines together. Only when that fails are they read one by one, to find the ones at fault. A failing
     * database is no line's fault, so that error ends the read.
     *
     * @param array<int, mixed> $lines by cart line
     * @param \Closure(array<int, mixed>): array<int, mixed> $read
     * @return array<int, mixed> what the read returned by cart line, or the \Throwable that refused the line
     */
    public static function perLine(array $lines, \Closure $read): array
    {
        try { return $read($lines); }
        catch (\PDOException $error) { throw $error; }
        catch (\Throwable $error) { if (count($lines) === 1) { return [array_key_first($lines) => $error]; } }
        $result = [];
        foreach ($lines as $id => $line) { $result += self::perLine([$id => $line], $read); }
        return $result;
    }
}
