<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Enom;
use Paymenter\Extensions\Servers\Domains\Management\Records\DnsRecord;
/** Service records on Enom's wire. A name below the domain travels inside the protocol, as in TCP.office. */
final class SrvRecords
{
    public static function read(#[\SensitiveParameter] array $v): array
    {
        [$protocol, $name] = explode('.', ltrim($v['protocol'] ?? '', '_'), 2) + [1 => ''];
        return DnsRecord::srv(['service' => ltrim($v['hostname'] ?? $v['name'] ?? '', '_'), 'protocol' => $protocol, 'name' => $name,
            'target' => $v['address'] ?? null, 'priority' => $v['priority'] ?? null, 'weight' => $v['weight'] ?? null, 'port' => $v['port'] ?? null,
            ...isset($v['hostid']) ? ['host_id' => $v['hostid']] : []]);
    }
    /**
     * The saved record each asked record takes over, by its place in the list. One call replaces the whole list only if every saved
     * ID is used before a row goes without one: Enom keeps a record whose ID is left out while another row is new, and reports no error.
     * An ID can go to any other record. Measured at the TEST registrar on 2026-12-22.
     */
    public static function ids(#[\SensitiveParameter] array $saved, #[\SensitiveParameter] array $asked): array
    {
        $free = $ids = [];
        foreach ($saved as $row) { $free[$row['host_id'] ?? throw new \DomainException('SRV record ID missing.')] = DnsRecord::normal('srv', $row); }
        foreach ($asked as $i => $row) {
            $id = array_search(DnsRecord::normal('srv', $row), $free, true);
            if ($id !== false) { $ids[$i] = $id; unset($free[$id]); }
        }
        foreach (array_keys(array_diff_key($asked, $ids)) as $i) {
            if (!$free) { break; }
            $ids[$i] = array_key_first($free); unset($free[$ids[$i]]);
        }
        return $ids;
    }
    public static function wire(#[\SensitiveParameter] array $records, array $ids): array
    {
        $out = [];
        foreach ($records as $i => $row) {
            $n = $i + 1; if (isset($ids[$i])) { $out['HostID'.$n] = $ids[$i]; }
            $out += ['Service'.$n => $row['service'], 'Protocol'.$n => strtoupper($row['protocol']).(isset($row['name']) ? '.'.$row['name'] : ''),
                'Target'.$n => $row['target'], 'Priority'.$n => $row['priority'], 'Weight'.$n => $row['weight'], 'Port'.$n => $row['port']];
        }
        return $out;
    }
}
