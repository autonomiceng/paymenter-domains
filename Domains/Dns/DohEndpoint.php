<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Dns;
/** Operator-approved HTTPS identity plus public bootstrap; no unbounded endpoint DNS lookup. */
final readonly class DohEndpoint
{
    public const HOST = 'cloudflare-dns.com';
    /** Where resolvers answer unless they say otherwise (RFC 8484). */
    private const PATH = '/dns-query';
    public const URL = 'https://'.self::HOST.self::PATH;
    public const IP = '1.1.1.1';
    public string $host;
    public function __construct(public string $url, public string $ip)
    {
        $p = parse_url($url);
        if (strlen($url) > 2048 || !is_array($p) || ($p['scheme'] ?? null) !== 'https' ||
            isset($p['user']) || isset($p['pass']) || isset($p['query']) || isset($p['fragment']) ||
            (isset($p['port']) && $p['port'] !== 443) || preg_match('/[\x00-\x20\x7f\\\\]/', $url) ||
            !is_string($p['host'] ?? null) || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)
            || self::translated($ip)) {
            throw new \InvalidArgumentException('Use an HTTPS public host and a public bootstrap IP address.');
        }
        $this->host = DnsQuery::hostname($p['host']);
        if (preg_match('/(?:^|\.)(?:[0-9]+|0x[0-9a-f]+)\z/iD', $this->host) || $this->host !== strtolower($p['host']) || preg_match('/(?:^|\.)(?:localhost|local|internal|invalid|test|example|onion)\z/iD', $this->host)) {
            throw new \InvalidArgumentException('Use a public resolver hostname.');
        }
    }
    /** A bare hostname gets the standard path. Keep an explicit URL or path intact. */
    public static function at(string $address, string $ip): self
    {
        $address = trim($address);
        if (str_starts_with($address, 'https://')) { return new self($address, $ip); }
        return new self('https://'.$address.(str_contains($address, '/') ? '' : self::PATH), $ip);
    }
    /** Translation prefixes can route an apparently global IPv6 address to private IPv4. */
    private static function translated(string $ip): bool
    {
        $packed = inet_pton($ip);
        return $packed !== false && strlen($packed) === 16
            && (substr($packed, 0, 12) === substr(inet_pton('64:ff9b::'), 0, 12)
                || substr($packed, 0, 6) === substr(inet_pton('64:ff9b:1::'), 0, 6));
    }
}
