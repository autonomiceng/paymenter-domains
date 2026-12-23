<?php
// Enom 444f31c DomainManager validation; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Management\Changes;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\RegistrarProfile;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{Profiles,RegistrarRegistry};
use Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactDetails;
use Paymenter\Extensions\Servers\Domains\Management\Records\DnsRecord;
class ManagementPayload
{
    /** SHA-1, SHA-256 and SHA-384 digests in hex characters (RFCs 4034, 4509, 6605). */
    public const DIGEST_LENGTHS = [1 => 40, 2 => 64, 4 => 96];
    public static function normalize(string $action, #[\SensitiveParameter] array $p, string $name, string $registrar): array
    {
        if ($action === 'forwarding') {
            $before=$p['before']??null; $target=$p['target']??null;
            if (!is_bool($before)) { DnsRecord::value('URL',$before); }
            if ($target!==false) { DnsRecord::value('URL',$target); }
            if ($target===$before) { throw new \DomainException; }
            return compact('before','target');
        }
        if ($action === 'nameservers') { return ['nameservers'=>self::nameservers($p['nameservers']??[],$registrar)]; }
        if ($action === 'lock') { if (!is_bool($p['locked'] ?? null)) { throw new \DomainException('Lock state required.'); } return ['locked' => $p['locked']]; }
        if ($action === 'contacts') {
            $role = $p['role'] ?? 'all'; if (!in_array($role, [...ContactDetails::ROLES, 'all'], true)) { throw new \DomainException('Invalid contact role.'); }
            $input=$p['contact']??[]; $extras=array_intersect_key($input,array_flip(['job_title','phone_ext','fax']));
            foreach($extras as $v){if(!is_string($v)||strlen($v)>255||preg_match('/[\x00-\x1f\x7f]/',$v)){throw new \DomainException('Invalid optional contact field.');}}
            $all = ContactDetails::validate($registrar, array_fill_keys(ContactDetails::ROLES, array_diff_key($input,$extras)));
            return ['role' => $role, 'contact' => $all['registrant']+array_map('trim',$extras)];
        }
        if (in_array($action, ['privacy_enable', 'privacy_disable', 'auto_renew_off', 'auth_code_email'], true)) { return []; }
        if (str_starts_with($action, 'glue_')) {
            $host = strtolower(rtrim(self::text($p['host'] ?? '', 253), '.'));
            if (!str_ends_with($host, '.'.$name) || !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) { throw new \DomainException('Glue must be a child of this domain.'); }
            if ($action === 'glue_delete') { return ['host' => $host]; }
            return ['host'=>$host,'ip'=>RegistrarRegistry::glueAddress($registrar,$p['ip']??'')];
        }
        if (in_array($action, ['ds_add', 'ds_delete'], true)) { return ['ds' => self::ds($p['ds'] ?? [], $registrar)]; }
        if (in_array($action, ['dns', 'srv'], true)) {
            $rows = $p['records'] ?? null; $digest = $p['preimage_digest'] ?? null;
            if (!is_array($rows) || !array_is_list($rows) || count($rows) > 50 || !is_string($digest) || !preg_match('/^[a-f0-9]{64}$/D', $digest)) { throw new \DomainException('Complete DNS list and preimage required.'); }
            return ['records' => array_map(fn (#[\SensitiveParameter] $row) => $action === 'dns' ? DnsRecord::host($row) : DnsRecord::srv($row), $rows), 'preimage_digest' => $digest];
        }
        throw new \DomainException('Unsupported management action.');
    }
    public static function nameservers(#[\SensitiveParameter] array $hosts,?string $registrar=null): array
    {
        if(!array_is_list($hosts)||count($hosts)<2||count($hosts)>Profiles::MAX_NAMESERVERS){throw new \DomainException('Invalid nameservers.');}
        $out=[];foreach($hosts as $host){$host=strtolower(rtrim(self::text($host,254),'.'));if(!filter_var($host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)||!str_contains($host,'.')||in_array($host,$out,true)){throw new \DomainException('Invalid nameserver.');}$out[]=$host;}
        $profile=Profiles::of($registrar);
        if (count($out)>($profile?->maxNameservers??Profiles::MAX_NAMESERVERS)) { throw new \DomainException('Enom nameserver limit.'); }
        foreach ($out as $host) { if ($profile?->acceptsSuffix($host)===false) { throw new \DomainException('Invalid nameserver host.'); } }
        return $out;
    }
    public static function text(#[\SensitiveParameter] mixed $v, int $limit): string
    { if (!is_string($v) || $v === '' || strlen($v) > $limit || preg_match('/[\x00-\x1f\x7f]/', $v)) { throw new \DomainException('Invalid management text.'); } return $v; }
    public static function integer(#[\SensitiveParameter] mixed $v, int $max = 65535): int
    {
        if ((!is_string($v) && !is_int($v)) || !preg_match('/^[0-9]+$/D', (string) $v)) { throw new \DomainException('Invalid record number.'); }
        $n = ltrim((string) $v, '0') ?: '0'; $m = (string) $max;
        if (strlen($n) > strlen($m) || strlen($n) === strlen($m) && strcmp($n, $m) > 0) { throw new \DomainException('Record number out of range.'); } return (int) $n;
    }
    /** A DS record in a form we know and, when $registrar is given, one that registrar takes. */
    public static function ds(#[\SensitiveParameter] array $r, ?string $registrar = null): array
    {
        $a = self::integer($r['algorithm'] ?? null); $t = self::integer($r['digest_type'] ?? null); $d = strtoupper(self::text($r['digest'] ?? '', 96));
        $taken = $registrar === null ? null : (Profiles::of($registrar)?->dsTypes ?? RegistrarProfile::COMMON_DS);
        if ($taken && (!in_array($a, $taken['algorithm'], true) || !in_array($t, $taken['digest_type'], true)) || !ctype_xdigit($d) || strlen($d) !== (self::DIGEST_LENGTHS[$t] ?? null)) { throw new \DomainException('Unsupported DS tuple.'); }
        return ['algorithm' => $a, 'digest_type' => $t, 'digest' => $d, 'key_tag' => self::integer($r['key_tag'] ?? null)];
    }
    public static function publicIp(#[\SensitiveParameter] string $ip): void
    {
        $b = filter_var($ip, FILTER_VALIDATE_IP) ? @inet_pton($ip) : false;
        if ($b === false) { throw new \DomainException('Invalid glue address.'); }
        $ranges = strlen($b) === 4 ? ['0.0.0.0/8','10.0.0.0/8','100.64.0.0/10','127.0.0.0/8','169.254.0.0/16','172.16.0.0/12','192.0.0.0/24','192.0.2.0/24','192.168.0.0/16','198.18.0.0/15','198.51.100.0/24','203.0.113.0/24','224.0.0.0/3']
            : ['::/127','::ffff:0:0/96','64:ff9b::/96','64:ff9b:1::/48','100::/64','2001:db8::/32','2001::/23','fc00::/7','fe80::/10','ff00::/8'];
        foreach ($ranges as $range) { [$network, $bits] = explode('/', $range); $n = inet_pton($network); $bytes = intdiv((int) $bits, 8); $rest = (int) $bits % 8;
            if (strncmp($b, $n, $bytes) === 0 && ($rest === 0 || ((ord($b[$bytes]) ^ ord($n[$bytes])) & (0xFF << (8 - $rest)) & 0xFF) === 0)) { throw new \DomainException('Glue requires a public address.'); }
        }
    }
    public static function canonical(string $kind, #[\SensitiveParameter] array $rows): array
    {
        $rows = array_map(function (#[\SensitiveParameter] $r) use ($kind) {
            $r = $kind === 'ds' ? self::ds($r) : DnsRecord::normal($kind, $r);
            ksort($r); return $r;
        }, $rows); usort($rows, fn ($a, $b) => strcmp(json_encode($a), json_encode($b))); return $rows;
    }
    public static function digest(#[\SensitiveParameter] array $rows, string $kind = 'dns'): string { return hash('sha256', json_encode(self::canonical($kind,$rows), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)); }
}
