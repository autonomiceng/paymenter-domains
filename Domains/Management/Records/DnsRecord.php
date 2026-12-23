<?php
// Record rules from Enom 444f31c DomainManager validation; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Management\Records;
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementPayload;
/** What a DNS record is at every registrar: its types, fields, limits and normal form. A driver only translates it to and from its API. */
final class DnsRecord
{
    /** Every registrar stores these. */
    public const SHARED = ['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'SRV'];
    /** The types with a name and one value. URL, FRAME and MXE are Enom's own. */
    private const VALUES = ['A', 'AAAA', 'CNAME', 'URL', 'FRAME', 'MX', 'MXE', 'TXT'];

    /** A record with a name and one value, checked and kept as typed. */
    public static function host(#[\SensitiveParameter] array $r): array
    {
        $name = ManagementPayload::text($r['name'] ?? '', 253); $type = strtoupper(ManagementPayload::text($r['type'] ?? '', 10)); $address = ManagementPayload::text($r['address'] ?? '', 2048);
        if (!preg_match('/^(?:@|\*|(?:\*\.)?[a-z0-9_-]+(?:\.[a-z0-9_-]+)*\.?)$/iD', $name) || !in_array($type, self::VALUES, true)
            || (in_array($type, ['CNAME', 'MX'], true) && !str_ends_with($address, '.'))) { throw new \DomainException('Invalid DNS record.'); }
        self::value($type, $address);
        return ['name' => $name, 'type' => $type, 'address' => $address, 'mx_pref' => $type === 'MX' ? ManagementPayload::integer($r['mx_pref'] ?? 10) : 10];
    }
    /** A service record. Its name is the part before the domain, and is left out for the domain itself. */
    public static function srv(#[\SensitiveParameter] array $r): array
    {
        $s = ManagementPayload::text($r['service'] ?? '', 14); $p = strtolower(ManagementPayload::text($r['protocol'] ?? '', 3)); $t = ManagementPayload::text($r['target'] ?? '', 254);
        $name = $r['name'] ?? ''; $name = $name === '' || $name === '@' ? null : ManagementPayload::text($name, 230);
        if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,12}[a-z0-9])?$/D', $s) || !in_array($p, ['tcp', 'udp'], true) || !str_ends_with($t, '.')
            || ($name !== null && !preg_match('/^[a-z0-9_-]+(?:\.[a-z0-9_-]+)*$/iD', $name))) { throw new \DomainException('Invalid SRV record.'); }
        self::value('CNAME', $t);
        $row = ['service' => $s, 'protocol' => $p, ...($name === null ? [] : ['name' => $name]), 'target' => $t]; foreach (['priority', 'weight', 'port'] as $f) { $row[$f] = ManagementPayload::integer($r[$f] ?? null); }
        if (isset($r['host_id'])) { $row['host_id'] = ManagementPayload::integer($r['host_id'], PHP_INT_MAX); } return $row;
    }
    /** @return array{service:string,protocol:string,name:string} the parts of a service record's full name, such as _sip._tcp.office. */
    public static function srvParts(string $owner): array
    {
        if (!preg_match('/^_([^.]+)\._([^.]+)(?:\.(.+))?$/D', $owner, $m)) { throw new \DomainException('Invalid SRV record.'); }
        return ['service' => $m[1], 'protocol' => $m[2], 'name' => $m[3] ?? ''];
    }
    /** One value, checked and in normal form. A target is lower case and ends in the root dot. */
    public static function value(string $type, #[\SensitiveParameter] mixed $value): string
    {
        if (!is_string($value) || strlen($value) > 2048 || preg_match('/[\x00-\x1f\x7f]/', $value)) { throw new \DomainException('Invalid DNS value.'); }
        if ($type === 'TXT') { return $value; }
        if (in_array($type, ['A', 'MXE', 'AAAA'], true)) {
            if (!filter_var($value, FILTER_VALIDATE_IP, $type === 'AAAA' ? FILTER_FLAG_IPV6 : FILTER_FLAG_IPV4)) { throw new \DomainException('Invalid DNS address.'); }
            return inet_ntop(inet_pton($value));
        }
        if (in_array($type, ['CNAME', 'MX'], true)) {
            $target = strtolower(str_ends_with($value, '.') ? substr($value, 0, -1) : $value);
            if (strlen($target) > 253 || str_ends_with($target, '.') || !str_contains($target, '.') || !filter_var($target, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) { throw new \DomainException('Invalid DNS target.'); }
            return $target.'.';
        }
        if (in_array($type, ['URL', 'FRAME'], true) && filter_var($value, FILTER_VALIDATE_URL) && in_array(strtolower(parse_url($value, PHP_URL_SCHEME) ?? ''), ['http', 'https'], true)) { return $value; }
        throw new \DomainException('Invalid DNS value.');
    }
    /** One record in normal form, so two spellings of it compare equal. */
    public static function normal(string $kind, #[\SensitiveParameter] array $r): array
    {
        if ($kind === 'srv') {
            $r = self::srv($r); unset($r['host_id']); $r['target'] = strtolower($r['target']); if (isset($r['name'])) { $r['name'] = strtolower($r['name']); }
            return $r;
        }
        $r = self::host($r); return ['name' => strtolower(rtrim($r['name'], '.')), 'address' => self::value($r['type'], $r['address'])] + $r;
    }
}
