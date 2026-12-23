<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;

use Paymenter\Extensions\Servers\Domains\Management\Records\DnsRecord;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\CanonicalName;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\{Outcome, RegistrarResult, ReplyState};

/** Pure DNS parsing for reads and record changes. No transport or grant of its own. */
final class Dns
{
    private const NO_RECORDS = 'No DNS records associated with this domain';
    public const DEFAULT_NAMESERVERS = ['ns1.dnsowl.com', 'ns2.dnsowl.com', 'ns3.dnsowl.com'];

    public static function defaultDns(array $rows): bool
    { return $rows !== [] && !array_diff($rows, self::DEFAULT_NAMESERVERS); }

    /** Shared name/type/address/mx_pref shape, retaining provider record_id and ttl. Server-side only. */
    public static function inventory(#[\SensitiveParameter] string $body, string $domain): array
    {
        $unknown = ['state' => 'unknown', 'records' => []];
        try {
            $domain = CanonicalName::normalize($domain);
            $reply = self::reply($body, 'dnsListRecords');
            // The whole reply for a list with no records. Any other reply without the list stays unread.
            if (count($reply) === 2 && $reply['detail'] === self::NO_RECORDS) { return ['state' => 'complete', 'records' => []]; }
            $rows = $reply['resource_record'] ?? null;
            if ($rows instanceof \stdClass) {
                $fields = (array) $rows;
                if (!$fields) { return $unknown; }
                foreach (array_keys($fields) as $field) { if (is_numeric((string) $field)) { return $unknown; } }
                $rows = [$rows];
            } elseif (!is_array($rows)) { return $unknown; }
            $complete = !array_diff(array_keys($reply), ['code', 'detail', 'resource_record']);
            if (count($rows) > 50) { $complete = false; }
            $records = []; $seen = [];
            foreach (array_slice($rows, 0, 50) as $row) {
                try {
                    if (!$row instanceof \stdClass) { throw new \DomainException; }
                    $row = (array) $row;
                    $record = self::readRecord($row, $domain);
                    if (isset($seen[$record['record_id']]) || array_diff(array_keys($row),
                        ['record_id', 'type', 'host', 'value', 'ttl', 'distance'])) { $complete = false; }
                    $seen[$record['record_id']] = true;
                    $records[] = $record;
                } catch (\DomainException|\TypeError) { $complete = false; }
            }
            if ($rows && !$records) { return $unknown; }
            return ['state' => $complete ? 'complete' : 'partial', 'records' => $records];
        } catch (\Throwable) { return $unknown; }
    }

    /** NameSilo's refusal of this command: one of these codes in an exact, whole reply. */
    public static function refused(#[\SensitiveParameter] string $body, string $command, array $codes): bool
    { try { return count(self::reply($body, $command, $codes)) === 2; } catch (\DomainException|\JsonException) { return false; } }

    /** Original response acknowledgement only. It is never confirmation of current DNS state. */
    public static function acknowledgement(#[\SensitiveParameter] string $body, DnsMapping $mapping): RegistrarResult
    {
        try {
            if (!in_array($mapping->command, ['dnsAddRecord', 'dnsUpdateRecord', 'dnsDeleteRecord'], true)) {
                return new RegistrarResult(Outcome::Unknown);
            }
            $reply = self::reply($body, $mapping->command);
            $delete = $mapping->command === 'dnsDeleteRecord';
            if (array_diff(array_keys($reply), $delete ? ['code', 'detail'] : ['code', 'detail', 'record_id'])) {
                return new RegistrarResult(Outcome::Unknown, 300);
            }
            $facts = [];
            if (!$delete) {
                $id = self::id($reply['record_id'] ?? null);
                if ($mapping->command === 'dnsUpdateRecord' && $id === $mapping->parameters()['rrid']) {
                    return new RegistrarResult(Outcome::Unknown, 300);
                }
                $facts['record_id'] = $id;
            }
            return new RegistrarResult(Outcome::Success, 300, $facts, replyState: ReplyState::Decoded);
        } catch (\Throwable) { return new RegistrarResult(Outcome::Unknown); }
    }

    private static function readRecord(#[\SensitiveParameter] array $row, string $domain): array
    {
        return self::record(self::providerHost($domain,$row['host']??null),$row['type']??null,$row['value']??null,
            $row['record_id']??null,$row['ttl']??null,$row['distance']??null);
    }

    public static function validateStored(array $row,string $domain): void
    {
        $name=self::host($domain,$row['name']??'');
        $distance=($row['type']??null)==='SRV' ? ($row['priority']??null) : ($row['mx_pref']??10);
        if (!preg_match('//u',$row['address']??'') || $row!==self::record($name,$row['type']??null,$row['address']??null,
            $row['record_id']??null,$row['ttl']??null,$distance)) { throw new \DomainException('Invalid stored DNS record.'); }
    }

    /** One row as the list shows it. NameSilo keeps the priority of MX and SRV in distance, and the rest of SRV in one value. */
    private static function record(string $name,mixed $type,#[\SensitiveParameter] mixed $value,mixed $id,mixed $ttl,mixed $distance): array
    {
        if (!in_array($type,[...DnsRecord::SHARED,'CAA'],true)) { throw new \DomainException; }
        $id=self::id($id);$ttl=self::integer($ttl,2147483647);$distance=self::integer($distance,65535);$srv=[];
        if ($type==='SRV') {
            $address=DnsRecord::value('TXT',$value);$parts=explode(':',$address);
            if (count($parts)!==3) { throw new \DomainException; }
            $srv=['priority'=>$distance,'weight'=>self::integer($parts[0],65535),'port'=>self::integer($parts[1],65535),
                'target'=>$parts[2]==='.' ? '.' : DnsRecord::value('CNAME',$parts[2])];
        } else { $address=$type==='CAA' ? self::caa($value) : DnsRecord::value($type,$value); }
        return ['name'=>$name===''?'@':$name,'type'=>$type,'address'=>$address,
            'mx_pref'=>$type==='MX'?$distance:10,'record_id'=>$id,'ttl'=>$ttl,...$srv];
    }
    /** The row a sent record reads back as, without an ID until the registrar gives one. */
    public static function expected(string $type,#[\SensitiveParameter] array $wire,?string $id): array
    {
        $row=self::record($wire['rrhost'],$type,$wire['rrvalue'],$id??'new',$wire['rrttl'],$wire['rrdistance']??0);
        if ($id===null) { unset($row['record_id']); }
        return $row;
    }

    /** Owners come absolute or, as the OTE lists them, relative to the zone; a root dot always means absolute. */
    private static function providerHost(string $domain, #[\SensitiveParameter] string $host): string
    {
        $name = strtolower(self::withoutRootDot($host));
        if ($name === $domain || $host === '') { return ''; }
        if (str_ends_with($name, '.'.$domain)) { return self::host($domain, substr($name, 0, -strlen('.'.$domain))); }
        if (str_ends_with($host, '.')) { throw new \DomainException; }
        return self::host($domain, $name);
    }

    /** Shared unrooted owners are relative; only a root dot selects an absolute owner. Apex is empty. */
    public static function host(string $domain, #[\SensitiveParameter] string $name): string
    {
        $domain = CanonicalName::normalize($domain);
        if ($name === '@' || $name === '') { return ''; }
        $rooted = str_ends_with($name, '.');
        $name = strtolower(self::withoutRootDot($name));
        if ($rooted) {
            if ($name === $domain) { return ''; }
            if (!str_ends_with($name, '.'.$domain)) { throw new \DomainException('DNS owner is outside the domain.'); }
            $name = substr($name, 0, -strlen('.'.$domain));
        }
        if (strlen($name.'.'.$domain) > 253) { throw new \DomainException('DNS owner is too long.'); }
        foreach (explode('.', $name) as $i => $label) {
            if ($i === 0 && $label === '*') { continue; }
            if (!preg_match('/^[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?$/D', $label)) {
                throw new \DomainException('Invalid DNS owner.');
            }
        }
        return $name;
    }

    public static function id(#[\SensitiveParameter] mixed $id): string
    {
        if (!is_string($id) || !preg_match('/^[a-zA-Z0-9]{1,128}$/D', $id)) { throw new \DomainException('Invalid DNS record ID.'); }
        return $id;
    }

    public static function integer(mixed $value, int $max): int
    {
        if ((!is_int($value) && !is_string($value)) || !preg_match('/^(?:0|[1-9][0-9]{0,9})$/D', (string) $value)
            || (int) $value > $max) { throw new \DomainException('Invalid DNS integer.'); }
        return (int) $value;
    }

    /** CAA is kept as its wire text: we have no edit for it. */
    private static function caa(#[\SensitiveParameter] mixed $value): string
    {
        $parts = explode(':', DnsRecord::value('TXT', $value), 3);
        if (count($parts) !== 3 || !preg_match('/^[a-zA-Z0-9]+$/D', $parts[1]) || $parts[2] === '') { throw new \DomainException('Invalid CAA triplet.'); }
        self::integer($parts[0], 255);
        return $value;
    }

    private static function withoutRootDot(string $name): string
    { return str_ends_with($name, '.') ? substr($name, 0, -1) : $name; }

    /** JSON object duplicates would otherwise silently erase records, IDs or completeness metadata. */
    private static function uniqueKeys(#[\SensitiveParameter] string $body): void
    {
        preg_match_all('/"(?:[^"\\\\]|\\\\.)*"|[{}\[\]]/s', $body, $tokens, PREG_OFFSET_CAPTURE);
        $stack = [];
        foreach ($tokens[0] as [$token, $offset]) {
            if ($token === '{' || $token === '[') { $stack[] = []; }
            elseif ($token === '}' || $token === ']') { array_pop($stack); }
            elseif ($stack && preg_match('/\G\s*:/', $body, $unused, 0, $offset + strlen($token))) {
                $key = json_decode($token, true, 24, JSON_THROW_ON_ERROR);
                $top = count($stack) - 1;
                if (isset($stack[$top][$key])) { throw new \DomainException; }
                $stack[$top][$key] = true;
            }
        }
    }

    private static function reply(#[\SensitiveParameter] string $body, string $operation, array $codes = [300]): array
    {
        if (strlen($body) > 1048576) { throw new \DomainException; }
        self::uniqueKeys($body);
        $data = json_decode($body, false, 24, JSON_THROW_ON_ERROR);
        if (!is_object($data) || !is_object($data->request ?? null) || ($data->request->operation ?? null) !== $operation
            || !is_object($data->reply ?? null) || !in_array($data->reply->code ?? null, [...$codes, ...array_map('strval', $codes)], true)
            || !is_string($data->reply->detail ?? null)) { throw new \DomainException; }
        return (array) $data->reply;
    }
}
