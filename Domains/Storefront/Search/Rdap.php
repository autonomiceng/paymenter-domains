<?php
// Adapted from Enom 444f31c/d2c55e2 Services/Rdap.php; MIT, Copyright (c) 2026 Autonomic Engineering.

namespace Paymenter\Extensions\Servers\Domains\Storefront\Search;

use Paymenter\Extensions\Servers\Domains\Catalogue\TermSupport;
use Paymenter\Extensions\Servers\Domains\Registrars\{CurlExchange, CurlGroup, SendFailure};
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Throwable;

/** Public transfer checks. Only IANA bootstrap endpoints are used; referrals are ignored. */
final class Rdap
{
    private const BOOTSTRAP = 'https://data.iana.org/rdap/dns.json';
    private const BODY_LIMIT = 2097152;
    /** Shown with a transfer offer when the public lookup gave no usable answer. */
    public const UNCHECKED = 'The public registry lookup is unavailable; transfer eligibility remains unverified.';
    private ?array $bootstrap = null;
    /** What this reader last failed to read: the registry 'list' or an 'answer'. A sweep then stops asking. */
    public ?string $failed = null;

    /** Transport receives URL and remaining milliseconds; returns status/body without redirects. */
    public function __construct(private $transport = null)
    {
        if ($transport !== null && !is_callable($transport)) { throw new \InvalidArgumentException('Invalid lookup transport.'); }
    }

    public function precheck(string $domain, int $creationDays = 60, int $transferDays = 60, ?DateTimeImmutable $today = null, ?\Paymenter\Extensions\Servers\Domains\Data\RequestContext $context = null): array
    {
        $unknown = ['allowed' => true, 'code' => null, 'warning' => self::UNCHECKED, 'expires_at' => null];
        try {
            if (strlen($domain) > 253 || !preg_match('/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*\.[a-z]{2,63}\z/D', $domain)
                || $creationDays < 0 || $creationDays > 365 || $transferDays < 0 || $transferDays > 365) { return $unknown; }
            $bootstrap = $this->bootstrap ??= $this->request(self::BOOTSTRAP, $context);
            $ending = substr($domain, strrpos($domain, '.') + 1);
            $endpoint = null;
            foreach ($bootstrap['services'] ?? [] as $service) {
                if (!is_array($service) || !is_array($service[0] ?? null) || !in_array($ending, $service[0], true)) { continue; }
                if ($endpoint !== null) { return $unknown; }
                foreach ($service[1] ?? [] as $candidate) {
                    if (is_string($candidate) && $this->safeUrl($candidate)) { $endpoint = rtrim($candidate, '/'); break; }
                }
            }
            // A TLD without a public lookup lists no nameservers, and asking again can't change that.
            if ($endpoint === null) { return $unknown + (($bootstrap['services'] ?? []) ? ['nameservers' => []] : []); }
            $data = $this->request($endpoint.'/domain/'.rawurlencode($domain), $context, true);
            if ($data === null) { return ['allowed' => false, 'code' => 'transfer_not_registered', 'warning' => null, 'expires_at' => null]; }
            if (($data['objectClassName'] ?? null) !== 'domain' || !is_string($data['ldhName'] ?? null)
                || strtolower($data['ldhName']) !== $domain) { return $unknown; }
            // The nameservers stand when the rest of the answer can't be used, but only as a whole list: null when we can't read a name.
            $hosts = array_map(static fn ($row) => is_string($host = $row['ldhName'] ?? null) && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) ? strtolower(rtrim($host, '.')) : null, (array) ($data['nameservers'] ?? []));
            $unknown['nameservers'] = in_array(null, $hosts, true) ? null : array_values($hosts);
            // A signed domain only works with the nameservers that hold its keys. Without the list this is empty.
            if (($data['secureDNS']['delegationSigned'] ?? null) === true) { $unknown['signed_nameservers'] = $unknown['nameservers'] ?? []; }
            if (!is_array($data['status'] ?? null) || !$data['status']) { return $unknown; }
            $statuses = [];
            foreach ($data['status'] as $status) {
                if (!is_string($status)) { return $unknown; }
                $statuses[] = strtolower(preg_replace('/[\s_-]+/', '', $status));
            }
            $dates = [];
            foreach ($data['events'] ?? [] as $event) {
                if (!is_array($event)) { return $unknown; }
                $action = $event['eventAction'] ?? null;
                if (!in_array($action, ['registration', 'transfer', 'expiration'], true)) { continue; }
                $date = self::date($event['eventDate'] ?? null);
                if (!$date || isset($dates[$action])) { return $unknown; }
                $dates[$action] = $date;
            }
            $today = ($today ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'));
            $created = $dates['registration'] ?? null;
            $expiry = $dates['expiration'] ?? null;
            $transferred = $dates['transfer'] ?? null;
            if (!$created || $created > $today || $expiry && $expiry <= $created
                || $transferred && ($transferred > $today || $transferred < $created || $expiry && $transferred >= $expiry)) { return $unknown; }
            $result = ['allowed' => true, 'code' => null, 'warning' => null, 'expires_at' => $expiry?->format('Y-m-d'),
                'registrar_locked' => (bool) array_intersect($statuses, ['clienttransferprohibited', 'servertransferprohibited'])] + $unknown;
            foreach (['redemptionperiod' => 'transfer_redemption', 'pendingdelete' => 'transfer_pending_delete', 'pendingtransfer' => 'transfer_pending'] as $status => $code) {
                if (in_array($status, $statuses, true)) { return array_replace($result, ['allowed' => false, 'code' => $code]); }
            }
            // A dated window explains when waiting can end, even if the registrar also reports a lock.
            $until = $created->modify('+'.$creationDays.' days'); $code = 'transfer_creation_lock';
            if ($transferred && $transferred->modify('+'.$transferDays.' days') > $until) {
                $until = $transferred->modify('+'.$transferDays.' days'); $code = 'transfer_previous_lock';
            }
            if ($today < $until) { return array_replace($result, ['allowed' => false, 'code' => $code, 'retry_at' => $until->format(DATE_ATOM)]); }
            foreach (['clienttransferprohibited' => 'transfer_locked', 'servertransferprohibited' => 'transfer_locked'] as $status => $code) {
                if (in_array($status, $statuses, true)) { return array_replace($result, ['allowed' => false, 'code' => $code]); }
            }
            if (!$expiry) { return $unknown; }
            if (TermSupport::beyondHorizon(TermSupport::extend($expiry, 1), $today)) {
                return array_replace($result, ['allowed' => false, 'code' => 'transfer_maximum_term']);
            }
            return $result;
        } catch (Throwable) { $this->failed = $this->bootstrap === null ? 'list' : 'answer'; return $unknown; }
    }

    private static function date(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value) || !preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d+)?(?:Z|[+-]\d\d:\d\d)\z/D', $value)) { return null; }
        try {
            $date = new DateTimeImmutable($value);
            $errors = DateTimeImmutable::getLastErrors();
            return $errors && ($errors['warning_count'] || $errors['error_count']) ? null : $date->setTimezone(new DateTimeZone('UTC'));
        } catch (Throwable) { return null; }
    }

    public static function safeUrl(string $url): bool
    {
        $parts = parse_url($url);
        return is_array($parts) && ($parts['scheme'] ?? null) === 'https'
            && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['query']) && !isset($parts['fragment'])
            && (!isset($parts['port']) || $parts['port'] === 443) && isset($parts['host'])
            && preg_match('/\A[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?\z/iD', $parts['host'])
            && str_contains($parts['host'], '.') && !filter_var($parts['host'], FILTER_VALIDATE_IP)
            && !preg_match('/(?:^|\.)(?:localhost|local|internal|invalid|test)\z/iD', $parts['host'])
            && !preg_match('/[\x00-\x20\x7f\\\\]/', $url);
    }

    /** A null result means an empty or RDAP-shaped 404 from the bootstrap-selected domain endpoint. */
    private function request(string $url, ?\Paymenter\Extensions\Servers\Domains\Data\RequestContext $context, bool $domainObject = false): ?array
    {
        if (!$this->safeUrl($url)) { throw new RuntimeException('Lookup endpoint is unavailable.'); }
        $timeout = min(8000, $context?->claimRead($context->binding) ?? 8000);
        $response = $this->transport !== null ? ($this->transport)($url, $timeout) : $this->send($url, $timeout, context: $context);
        if (!is_array($response) || !is_string($response['body'] ?? null)
            || strlen($response['body']) > self::BODY_LIMIT) { throw new RuntimeException('Lookup response is unavailable.'); }
        if ($domainObject && ($response['status'] ?? null) === 404) {
            if (self::missing($response['body'])) { return null; }
            throw new RuntimeException('Lookup response is unavailable.');
        }
        if (($response['status'] ?? null) !== 200) { throw new RuntimeException('Lookup response is unavailable.'); }
        $data = json_decode($response['body'], true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($data)) { throw new RuntimeException('Lookup response is unavailable.'); }
        return $data;
    }

    /** Shared strict selected-domain-endpoint 404 rule; never applies to bootstrap replies. */
    public static function missing(string $body): bool
    {
        if ($body === '') { return true; }
        try {
            $error = json_decode($body, false, 32, JSON_THROW_ON_ERROR);
            return $error instanceof \stdClass && (!property_exists($error, 'errorCode') || $error->errorCode === 404);
        } catch (Throwable) { return false; }
    }

    /** Public RDAP transport: the bounded reader has already resolved and validated these pins. */
    public function pinned(string $url, int $timeout, array $addresses): array
    {
        if (!self::safeUrl($url) || $timeout < 1 || !$addresses) { throw new RuntimeException('Lookup endpoint is unavailable.'); }
        foreach ($addresses as $ip) {
            if (!is_string($ip) || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)
                || str_starts_with(strtolower($ip), '::ffff:')) { throw new RuntimeException('Lookup endpoint is unavailable.'); }
        }
        return $this->send($url, min(8000, $timeout), $addresses);
    }

    private static function completedStatus(bool $ok, int $errno, int $status, string $body): ?int
    {
        // An unclean close proves absence only when a complete RDAP error object arrived.
        return $ok || ($errno === CURLE_RECV_ERROR && $status === 404 && $body !== '' && self::missing($body)) ? $status : null;
    }

    private function send(string $url, int $timeout, ?array $pins = null, ?\Paymenter\Extensions\Servers\Domains\Data\RequestContext $context = null): array
    {
        $headers = ['Accept: application/rdap+json, application/json'];
        try {
            return CurlExchange::exchange($url, null, $headers, $timeout, self::BODY_LIMIT,
                fn () => $this->curl($url, $timeout, $pins, $headers, $context), account: false);
        } catch (SendFailure) {
            throw new RuntimeException('Lookup response is unavailable.');
        }
    }

    private function curl(string $url, int $timeout, ?array $pins, array $headers, ?\Paymenter\Extensions\Servers\Domains\Data\RequestContext $context): array
    {
        $host = parse_url($url, PHP_URL_HOST);
        $records = $pins === null ? dns_get_record($host, DNS_A | DNS_AAAA) : array_map(static fn($ip) => ['ip' => $ip], $pins);
        $addresses = [];
        foreach ($records ?: [] as $record) {
            $address = $record['ip'] ?? $record['ipv6'] ?? null;
            if (!$address) { continue; }
            if (!filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)
                || str_starts_with(strtolower($address), '::ffff:')) { throw new RuntimeException('Lookup endpoint is unavailable.'); }
            $addresses[] = str_contains($address, ':') ? '['.$address.']' : $address;
        }
        if (!$addresses || getenv('SSLKEYLOGFILE')) { throw new RuntimeException('Lookup endpoint is unavailable.'); }
        if ($pins === null && $context) {
            $now = $context->now(); $deadline = $context->deadline;
            $timeout = min($timeout, ($deadline->getTimestamp() - $now->getTimestamp()) * 1000
                + intdiv((int) $deadline->format('u') - (int) $now->format('u'), 1000));
            if ($timeout < 1) { throw new RuntimeException('Lookup deadline reached.'); }
        }
        $body = ''; $retryAfter = null;
        $curl = curl_init($url);
        curl_setopt_array($curl, [CURLOPT_FOLLOWLOCATION => false, CURLOPT_MAXREDIRS => 0,
            CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*', CURLOPT_VERBOSE => false,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT_MS => min(3000, $timeout), CURLOPT_TIMEOUT_MS => $timeout, CURLOPT_RESOLVE => [$host.':443:'.implode(',', $addresses)],
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$retryAfter): int {
                if (preg_match('/^Retry-After:\s*(.{1,128})\s*$/iD', trim($line), $m)) { $retryAfter = trim($m[1]); }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > self::BODY_LIMIT) { return 0; }
                $body .= $chunk;
                return strlen($chunk);
            }]);
        try {
            $ok = (CurlGroup::send($curl) ?? curl_exec($curl)) !== false;
            $status = self::completedStatus($ok, curl_errno($curl), curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $body);
            if ($status === null) { throw new RuntimeException('Lookup response is unavailable.'); }
            return ['status' => $status, 'body' => $body, 'retry_after' => $retryAfter];
        } finally { curl_close($curl); }
    }
}
