<?php
// Adapted from Enom Api/RegistrarClient.php; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api;

final class CurlTransport implements DeadlineTransport
{
    public const BODY_LIMIT = 1048576;

    /** @param \Closure(Environment, string): void $beforeSend */
    public function __construct(private readonly \Closure $beforeSend) {}

    public function send(Environment $environment, RequestContext $context, RegistrarRequest $request,
        #[\SensitiveParameter] string $apiKey): TransportResponse
    {
        return $this->sendWithin($environment, $context, $request, $apiKey, 25000);
    }

    public function sendWithin(Environment $environment, RequestContext $context, RegistrarRequest $request,
        #[\SensitiveParameter] string $apiKey, int $timeoutMs): TransportResponse
    {
        if ($timeoutMs < 1 || $timeoutMs > 25000) { throw new \InvalidArgumentException('Invalid read deadline.'); }
        $deadline=hrtime(true)+$timeoutMs*1000000;
        if (!function_exists('curl_init') || $apiKey === '' || getenv('SSLKEYLOGFILE')) {
            throw new ReadNotSent('Registrar transport unavailable.');
        }
        $body = '';
        $handle = null;
        $started = false;
        try {
            $query = ['version' => 1, 'type' => 'json', 'key' => $apiKey] + $request->parameters();
            $url = $environment->origin().'/'.$context->value.'/'.$request->command.'?'
                .http_build_query($query, '', '&', PHP_QUERY_RFC3986);
            $handle = curl_init();
            if ($handle === false) { throw new \RuntimeException('Registrar transport unavailable.'); }
            $options = [
                CURLOPT_URL => $url,
                CURLOPT_HTTPGET => true,
                CURLOPT_HTTPHEADER => ['Accept: application/json'],
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_MAXREDIRS => 0,
                CURLOPT_PROXY => '',
                CURLOPT_NOPROXY => '*',
                CURLOPT_VERBOSE => false,
                CURLOPT_HEADER => false,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_TIMEOUT => 25,
                CURLOPT_CONNECTTIMEOUT_MS => min(8000, $timeoutMs),
                CURLOPT_TIMEOUT_MS => $timeoutMs,
                CURLOPT_LOW_SPEED_LIMIT => 32,
                CURLOPT_LOW_SPEED_TIME => 10,
                CURLOPT_FRESH_CONNECT => true,
                CURLOPT_FORBID_REUSE => true,
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                    if (strlen($chunk) > self::BODY_LIMIT - strlen($body)) { return 0; }
                    $body .= $chunk;
                    return strlen($chunk);
                },
            ];
            if (!curl_setopt_array($handle,$options)) { throw new \RuntimeException('Registrar transport incomplete.'); }
            ($this->beforeSend)($environment, $request->command);
            $remaining=intdiv($deadline-hrtime(true),1000000);
            if ($remaining<1) { throw new \RuntimeException('Registrar transport incomplete.'); }
            $options[CURLOPT_CONNECTTIMEOUT_MS]=min(8000,$remaining);$options[CURLOPT_TIMEOUT_MS]=$remaining;
            if (!curl_setopt_array($handle,$options)) { throw new \RuntimeException('Registrar transport incomplete.'); }
            $started = true; \Paymenter\Extensions\Servers\Domains\Registrars\CurlExchange::$answered ??= false;
            if (curl_exec($handle) === false) {
                throw new \RuntimeException('Registrar transport incomplete.');
            }
            $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            \Paymenter\Extensions\Servers\Domains\Registrars\CurlExchange::$answered = \Paymenter\Extensions\Servers\Domains\Registrars\CurlExchange::$answered || $status === 200;
            return new TransportResponse($status, $body);
        } catch (\Throwable) {
            // cURL and injected exceptions may contain a credential-bearing URL; discard the cause.
            if (!$started) { throw new ReadNotSent('Registrar transport incomplete.'); }
            throw new \RuntimeException('Registrar transport incomplete.');
        } finally {
            if ($handle !== null && $handle !== false) { curl_close($handle); }
        }
    }
}
