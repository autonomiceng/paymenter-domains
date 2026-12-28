<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars;

final class CurlExchange
{
    /** What one lease of the account's call budget got: null nothing was sent, false something was sent, true for good once
     * any exchange got an HTTP 200. The budget empties it at acquire and reads it at release (AccountReadBudget). */
    public static ?bool $answered = null;
    /** What every registrar send sets: checked certificates, HTTPS only, no proxy, no redirects, a fresh connection, no output
     * and an end to a stalled reply. A caller adds its own with `+`, where the key on the left stays. */
    public static function options(int $timeoutMs): array
    {
        return self::limits($timeoutMs) + [
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_MAXREDIRS => 0, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*',
            CURLOPT_VERBOSE => false, CURLOPT_HEADER => false, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_LOW_SPEED_LIMIT => 32, CURLOPT_LOW_SPEED_TIME => 10, CURLOPT_FRESH_CONNECT => true, CURLOPT_FORBID_REUSE => true,
        ];
    }
    /** At most 8 seconds of the time left may go to connecting. Set again just before a send, when the checks have used some. */
    public static function limits(int $timeoutMs): array
    { return [CURLOPT_CONNECTTIMEOUT_MS => min(8000, $timeoutMs), CURLOPT_TIMEOUT_MS => $timeoutMs]; }
    /** @param bool $account the reply comes from the account's registrar. A public service's reply says nothing about the account. */
    public static function exchange(
        string $url,
        #[\SensitiveParameter] ?string $body,
        array $headers,
        int $timeoutMs,
        int $bodyLimit,
        #[\SensitiveParameter] \Closure $curl,
        bool $account = true,
    ): array {
        $app = function_exists('app') ? \app() : null;
        if ($account) { self::$answered ??= false; }
        $reply = $app?->bound(Transport::class) ? $app->make(Transport::class)->exchange($url, $body, $headers, $timeoutMs, $bodyLimit) : $curl();
        if ($account) { self::$answered = self::$answered || ($reply['status'] ?? null) === 200; }
        return $reply;
    }
}
