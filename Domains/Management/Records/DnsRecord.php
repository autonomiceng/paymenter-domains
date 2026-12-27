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
    public const CHOICES = ['flags' => ['0' => '0', '128' => '128'], 'tag' => ['issue' => 'issue', 'issuewild' => 'issuewild', 'iodef' => 'iodef']];
    /** Each type as people edit it: its label, what its value is called and the kind of value. URL, FRAME and MXE are Enom's own. */
    public const TYPES = ['A' => ['A (IPv4)', 'IPv4 address', 'ipv4'], 'AAAA' => ['AAAA (IPv6)', 'IPv6 address', 'ipv6'], 'CNAME' => ['CNAME (alias)', 'Points to', 'host'],
        'MX' => ['MX (mail)', 'Mail server', 'host'], 'TXT' => ['TXT (text)', 'Value', 'text'], 'SRV' => ['SRV (service)', 'Target', 'host'],
        'CAA' => ['CAA (certificate authority)', 'Value', 'caa'], 'URL' => ['URL (redirect)', 'Web address', 'url'], 'FRAME' => ['FRAME (masked redirect)', 'Web address', 'url'], 'MXE' => ['MXE (mail IP)', 'IPv4 address', 'ipv4']];
    public const WEB_ADDRESS = 'Enter a web address, such as https://example.com.';
    private const SERVICE = '/^[a-z0-9](?:[a-z0-9-]{0,12}[a-z0-9])?$/D';
    private const LABEL = '[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?';

    /** @return array<string,array{0:string,1:?string}> the form's fields for a type, in order: label and help. A CAA value's help follows the tag. */
    public static function fields(string $type, ?string $tag = null): array
    {
        $name = ['name' => ['Name', null]];
        $value = ['value' => [self::TYPES[$type][1], ['CNAME' => 'A name, such as shop.example.com.', 'CAA' => $tag === 'iodef' ? 'Such as mailto:security@example.com.' : 'Enter the domain without quotes, such as letsencrypt.org.'][$type] ?? null]];
        return match ($type) {
            'CAA' => $name + ['flags' => ['Flags', null], 'tag' => ['Tag', null]] + $value,
            'MX' => $name + $value + ['priority' => ['Priority', 'Lowest is tried first.']],
            'SRV' => ['service' => ['Service', 'Such as sip.'], 'protocol' => ['Protocol', null]] + $name + $value
                + ['port' => ['Port', null], 'priority' => ['Priority', null], 'weight' => ['Weight', null]],
            default => $name + $value,
        };
    }
    /** The form for a type. What was typed for another type stays. */
    public static function blank(string $type, #[\SensitiveParameter] array $in = []): array
    {
        $row = ['type' => $type]; foreach (self::fields($type) as $field => $_) { $row[$field] = $in[$field] ?? ['flags' => '0', 'tag' => 'issue', 'protocol' => 'tcp', 'priority' => '10', 'weight' => '5'][$field] ?? ''; }
        return $row;
    }
    /** A stored record as people read and edit it: the domain itself has no name, and a target has no root dot. */
    public static function row(#[\SensitiveParameter] array $r): array
    {
        $type = $r['type'] ?? 'SRV'; $name = strtolower(rtrim($r['name'] ?? '', '.')); $name = $name === '@' ? '' : $name;
        if ($r['unsupported']??false) { return ['type'=>$type,'name'=>$name,'value'=>$r['address'],'unsupported'=>true]; }
        if ($type === 'CAA') { return ['type' => $type, 'name' => $name, 'flags' => $r['flags'], 'tag' => $r['tag'], 'value' => $r['value']]; }
        if ($type === 'SRV') {
            $r = isset($r['service']) ? ['name' => $name] + $r : self::srvParts($name) + $r;
            return ['type' => $type, 'service' => $r['service'], 'protocol' => $r['protocol'], 'name' => $r['name'], 'value' => rtrim($r['target'], '.'),
                'port' => (string) $r['port'], 'priority' => (string) $r['priority'], 'weight' => (string) $r['weight']];
        }
        return ['type' => $type, 'name' => $name, 'value' => (self::TYPES[$type][2] ?? '') === 'host' ? rtrim($r['address'], '.') : $r['address'],
            ...$type === 'MX' ? ['priority' => (string) $r['mx_pref']] : []];
    }
    /** A row's name in front of the domain, empty for the domain itself. */
    public static function owner(array $row): string
    { return $row['type'] === 'SRV' ? rtrim('_'.$row['service'].'._'.$row['protocol'].'.'.$row['name'], '.') : $row['name']; }
    /** What someone typed, as a row. Fixed without a word: spaces and capitals, the domain inside a name, a root dot, a target without its domain, a service's whole name, quotes around a text and its
     * line breaks, a whole MX or CAA value in one field, and a target pasted as a web address. Numbers and an IPv6 address come out as they are sent,
     * so the same record typed another way is the same row. */
    public static function typed(#[\SensitiveParameter] array $in, string $domain): array
    {
        $type = is_string($in['type'] ?? null) && isset(self::TYPES[$in['type']]) ? $in['type'] : 'A'; $r = ['type' => $type];
        foreach (self::fields($type) as $field => $_) { $v = $in[$field] ?? ''; $r[$field] = is_string($v) ? (string) preg_replace('/^\s+|\s+$/u', '', $v) : ''; }
        $short = static function (string $name) use ($domain): string {
            // A root dot ends a whole name. One outside the domain keeps it, and is no name here.
            $whole = strtolower($name); $name = rtrim($whole, '.');
            return in_array($name, ['@', $domain], true) ? '' : (str_ends_with($name, '.'.$domain) ? substr($name, 0, -strlen('.'.$domain)) : $whole);
        };
        $r['name'] = $short($r['name']);
        if ($type === 'SRV') {
            $service = $short($r['service']); $r['protocol'] = strtolower($r['protocol']);
            if (preg_match('/^_?([^.]+)\._(tcp|udp)(?:\.(.+))?$/D', $service, $m)) { [$service, $r['protocol'], $r['name']] = [$m[1], $m[2], $m[3] ?? $r['name']]; }
            $r['service'] = ltrim($service, '_');
        }
        $value = $r['value'];
        if ($type === 'MX' && preg_match('/^(\d{1,5})\s+(\S+)$/D', $value, $m)) { [, $r['priority'], $value] = $m; }
        if ($type === 'CAA' && preg_match('/^(\d+)\s+('.implode('|', self::CHOICES['tag']).')\s+(.+)$/iD', $value, $m)) { [$r['flags'], $r['tag'], $value] = [$m[1], strtolower($m[2]), $m[3]]; }
        if (self::TYPES[$type][2] === 'host') { $value = preg_replace('~^https?://|/$~i', '', $value); }
        $r['value'] = match (self::TYPES[$type][2]) {
            'host' => match (true) { $value === '@' => $domain, $value === '' || strpbrk($value, '.:') !== false => strtolower(rtrim($value, '.')), default => strtolower($value).'.'.$domain },
            'text', 'caa' => preg_replace('/^"([^"]*)"$/D', '$1', str_replace(["\r", "\n"], '', $value)),
            'ipv4', 'ipv6' => rescue(fn () => self::value($type, $value), $value, false), default => $value,
        };
        foreach (array_intersect_key($r, ['port' => 1, 'priority' => 1, 'weight' => 1]) as $field => $v) { $r[$field] = preg_replace('/^0+(?=\d)/', '', $v); }
        return $r;
    }
    /** @return array<string,string> what is wrong with a typed row, by field. $others are the list's other rows. */
    public static function errors(#[\SensitiveParameter] array $r, string $domain, #[\SensitiveParameter] array $others): array
    {
        // The same record twice is one record, and says so before anything about its name.
        if (in_array($r, array_map(fn ($row) => array_map(strval(...), $row), $others), true)) { return ['value' => 'This record already exists.']; }
        $kind = self::TYPES[$r['type']][2]; $wrong = [];
        foreach (self::fields($r['type']) as $field => $_) {
            $v = $r[$field];
            $ok = match ($field) {
                'name' => $v === '' || strlen(self::owner($r).'.'.$domain) <= 253 && preg_match('/^(?:'.($r['type'] === 'SRV' ? '' : '\*|').self::LABEL.')(?:\.'.self::LABEL.')*$/D', $v),
                'flags', 'tag' => isset(self::CHOICES[$field][$v]),
                'service' => preg_match(self::SERVICE, $v), 'protocol' => in_array($v, ['tcp', 'udp'], true),
                'value' => $v !== '' && !($kind === 'host' && filter_var($v, FILTER_VALIDATE_IP)) && rescue(fn () => self::value($r['type'] === 'SRV' ? 'CNAME' : $r['type'], $v), report: false) !== null && ($kind !== 'caa' || self::caa($r['tag'], $v)),
                default => preg_match('/^[0-9]{1,5}$/D', $v) && (int) $v <= 65535,
            };
            if ($ok) { continue; }
            $wrong[$field] = match ($field) {
                'name' => 'Enter a name, such as www.', 'protocol' => 'Choose TCP or UDP.',
                'flags' => 'Choose 0 or 128.', 'tag' => 'Choose issue, issuewild or iodef.',
                'service' => 'Enter a service name of up to 14 letters, numbers or hyphens, such as sip.',
                'value' => match ($kind) {
                    'ipv4' => 'Enter an IPv4 address, such as 203.0.113.10. To point to a name, choose '.($r['type'] === 'MXE' ? 'MX.' : 'CNAME.'),
                    'ipv6' => 'Enter an IPv6 address, such as 2001:db8::10. To point to a name, choose CNAME.',
                    'host' => 'Enter a name, such as mail.example.com, not an address.',
                    'url' => self::WEB_ADDRESS, 'text' => 'Enter the text for this record.',
                    'caa' => match (true) {
                        $r['tag'] === 'iodef' => 'Enter a full web address or mailto: followed by an email address.',
                        self::caa($r['tag'], trim((string) strstr($v, ';', true))) => 'This form doesn’t support CAA parameters.',
                        default => 'Enter the certificate authority’s domain, such as letsencrypt.org, or ; to allow none.',
                    },
                },
                default => 'Enter a number from 0 to 65535.',
            };
        }
        // A name with a CNAME record can have no other record.
        $taken = array_column(array_filter($others, fn ($row) => self::owner($row) === self::owner($r)), 'type');
        if ($taken && ($r['type'] === 'CNAME' || in_array('CNAME', $taken, true))) {
            $wrong += ['name' => $r['type'] === 'CNAME' ? 'This name already has records. Choose a different name for the CNAME.' : 'This name already has a CNAME record. Check the name with your provider.'];
        }
        return $wrong;
    }
    /** A CAA value its tag can carry: a certificate authority's host name, or ; for none; for iodef, where reports go. */
    private static function caa(string $tag, string $v): bool
    {
        if ($tag !== 'iodef') { return $v === ';' || str_contains($v, '.') && filter_var($v, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false; }
        return stripos($v, 'mailto:') === 0 ? filter_var(substr($v, 7), FILTER_VALIDATE_EMAIL) !== false : rescue(fn () => self::value('URL', $v), report: false) !== null;
    }
    /** A checked row as the engine takes it. */
    public static function record(#[\SensitiveParameter] array $row): array
    {
        if ($row['type'] === 'CAA') { return $row; }
        $value = $row['value'].(self::TYPES[$row['type']][2] === 'host' ? '.' : '');
        return $row['type'] === 'SRV' ? self::srv(['target' => $value] + $row)
            : self::host(['name' => $row['name'] === '' ? '@' : $row['name'], 'type' => $row['type'], 'address' => $value, 'mx_pref' => $row['priority'] ?? 10]);
    }

    /** A well-formed host we cannot write. Keep its exact value for display and the pre-send comparison only. */
    public static function unsupportedHost(#[\SensitiveParameter] array $r): array
    {
        $type=ManagementPayload::text($r['type']??null,32);
        if (!preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/D',$type) || strtoupper($type)==='SRV') { throw new \DomainException('Invalid record type.'); }
        return ['type'=>$type,'name'=>ManagementPayload::text($r['name']??null,253),
            'address'=>ManagementPayload::text($r['address']??null,2048),'mx_pref'=>ManagementPayload::integer($r['mx_pref']??10),'unsupported'=>true];
    }
    /** A record with a name and one value, checked and kept as typed. */
    public static function host(#[\SensitiveParameter] array $r): array
    {
        $name = ManagementPayload::text($r['name'] ?? '', 253); $type = strtoupper(ManagementPayload::text($r['type'] ?? '', 10)); $address = ManagementPayload::text($r['address'] ?? '', 2048);
        if (!preg_match('/^(?:@|\*|(?:\*\.)?[a-z0-9_-]+(?:\.[a-z0-9_-]+)*\.?)$/iD', $name) || !isset(self::TYPES[$type]) || in_array($type, ['SRV', 'CAA'], true)
            || (in_array($type, ['CNAME', 'MX'], true) && !str_ends_with($address, '.'))) { throw new \DomainException('Invalid DNS record.'); }
        self::value($type, $address);
        return ['name' => $name, 'type' => $type, 'address' => $address, 'mx_pref' => $type === 'MX' ? ManagementPayload::integer($r['mx_pref'] ?? 10) : 10];
    }
    /** A service record. Its name is the part before the domain, and is left out for the domain itself. */
    public static function srv(#[\SensitiveParameter] array $r): array
    {
        $s = ManagementPayload::text($r['service'] ?? '', 14); $p = strtolower(ManagementPayload::text($r['protocol'] ?? '', 3)); $t = ManagementPayload::text($r['target'] ?? '', 254);
        $name = $r['name'] ?? ''; $name = $name === '' || $name === '@' ? null : ManagementPayload::text($name, 230);
        if (!preg_match(self::SERVICE, $s) || !in_array($p, ['tcp', 'udp'], true) || !str_ends_with($t, '.')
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
        if ($type === 'TXT' || $type === 'CAA') { return $value; }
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
        if (($r['unsupported']??false)===true) { return self::unsupportedHost($r); }
        $r = self::host($r); return ['name' => strtolower(rtrim($r['name'], '.')), 'address' => self::value($r['type'], $r['address'])] + $r;
    }
}
