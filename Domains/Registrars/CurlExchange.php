<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars;

final class CurlExchange
{
    public static function exchange(
        string $url,
        #[\SensitiveParameter] ?string $body,
        array $headers,
        int $timeoutMs,
        int $bodyLimit,
        #[\SensitiveParameter] \Closure $curl,
    ): array {
        $app = function_exists('app') ? \app() : null;
        if ($app?->bound(Transport::class)) {
            return $app->make(Transport::class)->exchange($url, $body, $headers, $timeoutMs, $bodyLimit);
        }
        return $curl();
    }
}
