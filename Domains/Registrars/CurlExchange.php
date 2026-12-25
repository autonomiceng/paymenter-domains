<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars;

final class CurlExchange
{
    /** What one lease of the account's call budget got: null nothing was sent, false something was sent, true for good once
     * any exchange got an HTTP 200. The budget empties it at acquire and reads it at release (AccountReadBudget). */
    public static ?bool $answered = null;
    public static function exchange(
        string $url,
        #[\SensitiveParameter] ?string $body,
        array $headers,
        int $timeoutMs,
        int $bodyLimit,
        #[\SensitiveParameter] \Closure $curl,
    ): array {
        $app = function_exists('app') ? \app() : null;
        self::$answered ??= false;
        $reply = $app?->bound(Transport::class) ? $app->make(Transport::class)->exchange($url, $body, $headers, $timeoutMs, $bodyLimit) : $curl();
        self::$answered = self::$answered || ($reply['status'] ?? null) === 200;
        return $reply;
    }
}
