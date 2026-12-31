<?php
// Adapted from autonomiceng/paymenter-enom 444f31c; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api;

use Paymenter\Extensions\Servers\Domains\Registrars\{Contract\ReadRefusal,CurlExchange,CurlGroup};

final class CurlTransport implements Transport
{
    /** @param \Closure(Environment, ReadCommand, string): \Closure $preflight Returns the final reservation check. */
    public function __construct(private readonly \Closure $preflight) {}

    public function send(Environment $environment, ReadCommand $command, #[\SensitiveParameter] array $parameters,
        #[\SensitiveParameter] string $uid, #[\SensitiveParameter] string $token, int $timeoutMs): string
    {
        $handle = null; $entered = false; $deadline=hrtime(true)+max(0,$timeoutMs)*1000000;
        try {
            $command->validate($parameters);
            if ($uid === '' || $token === '' || (getenv('SSLKEYLOGFILE') !== false && getenv('SSLKEYLOGFILE') !== '') || $timeoutMs < 1 || $timeoutMs > Client::MAX_TIMEOUT_MS) {
                throw new \RuntimeException('Registrar transport unavailable.');
            }
            $body = '';
            $handle = curl_init();
            if ($handle === false) { throw new \RuntimeException('Registrar transport unavailable.'); }
            $options = [
                CURLOPT_URL => $environment->origin(),
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => http_build_query(['Command' => $command->value, 'UID' => $uid,
                    'PW' => $token, 'ResponseType' => $command->responseType()] + $parameters, '', '&', PHP_QUERY_RFC3986),
                CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded', $command->bulkPricing() ? 'Accept: text/plain' : 'Accept: application/xml'],
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, $command): int {
                    if (strlen($chunk) > $command->bodyLimit() - strlen($body)) { return 0; }
                    $body .= $chunk;
                    return strlen($chunk);
                },
            ] + CurlExchange::options($timeoutMs);
            if (!curl_setopt_array($handle, $options)) { throw new \RuntimeException('Registrar transport incomplete.'); }
            $checkReservationDay = ($this->preflight)($environment, $command, $uid);
            $remaining = intdiv($deadline - hrtime(true), 1000000);
            if ($remaining < 1) { throw new \RuntimeException('Registrar transport incomplete.'); }
            $options = array_replace($options, CurlExchange::limits($remaining));
            if (!curl_setopt_array($handle, $options)) {
                throw new \RuntimeException('Registrar transport incomplete.');
            }
            $checkReservationDay();
            $entered = true;
            $reply = CurlExchange::exchange($options[CURLOPT_URL], $options[CURLOPT_POSTFIELDS], $options[CURLOPT_HTTPHEADER],
                $remaining, $command->bodyLimit(), static function () use ($handle, &$body): array {
                    if ((CurlGroup::send($handle) ?? curl_exec($handle)) === false) { throw new \RuntimeException('Registrar transport incomplete.'); }
                    return ['status' => curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'body' => $body];
                });
            if ($reply['status'] !== 200 || strlen($reply['body']) > $command->bodyLimit()) {
                throw new \RuntimeException('Registrar transport incomplete.');
            }
            return $reply['body'];
        } catch (ReadRefusal|\PDOException $error) {
            throw $error;
        } catch (\Throwable) {
            // Never retain credential-bearing cURL exceptions, callback arguments or their causes.
            throw $entered ? new \RuntimeException('Registrar transport incomplete.') : new ReadNotSent('Registrar transport incomplete.');
        } finally {
            if ($handle !== null && $handle !== false) { curl_close($handle); }
        }
    }
}
