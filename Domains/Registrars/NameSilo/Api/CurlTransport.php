<?php
// Adapted from Enom Api/RegistrarClient.php; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api;
use Paymenter\Extensions\Servers\Domains\Registrars\{CurlExchange, CurlGroup};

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
                // Before the shared millisecond limits: cURL keeps one value for both, and the last one set counts.
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_TIMEOUT => 25,
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                    if (strlen($chunk) > self::BODY_LIMIT - strlen($body)) { return 0; }
                    $body .= $chunk;
                    return strlen($chunk);
                },
            ] + CurlExchange::options($timeoutMs);
            if (!curl_setopt_array($handle,$options)) { throw new \RuntimeException('Registrar transport incomplete.'); }
            ($this->beforeSend)($environment, $request->command);
            $remaining=intdiv($deadline-hrtime(true),1000000);
            if ($remaining<1) { throw new \RuntimeException('Registrar transport incomplete.'); }
            $options=array_replace($options,CurlExchange::limits($remaining));
            if (!curl_setopt_array($handle,$options)) { throw new \RuntimeException('Registrar transport incomplete.'); }
            $started = true; CurlExchange::$answered ??= false;
            if ((CurlGroup::send($handle) ?? curl_exec($handle)) === false) {
                throw new \RuntimeException('Registrar transport incomplete.');
            }
            $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            CurlExchange::$answered = CurlExchange::$answered || $status === 200;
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
