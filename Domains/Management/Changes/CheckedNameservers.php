<?php
// MIT. See LICENSE.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Management\Changes;

use Paymenter\Extensions\Servers\Domains\Contracts\{ChangeReason, ManagementProtocol};
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{ObservationProjection, ObservationRecords};
use Paymenter\Extensions\Servers\Domains\Management\Records\{DnsRecord, OwnerRecords};
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{Profiles, RegistrarRegistry};

/** One delegation replacement. The shop can describe only its own zone. */
final class CheckedNameservers
{
    public static function input(Domain $d, ManagementProtocol $driver, #[\SensitiveParameter] array $edit): array
    {
        $hosts = $edit['nameservers'] ?? null;
        if (count($edit) !== 1 || !is_array($hosts) || !array_is_list($hosts) || count($hosts) > Profiles::MAX_NAMESERVERS) {
            ChangeReason::InvalidNameservers->stop();
        }
        foreach ($hosts as $host) {
            if (!is_string($host) || strlen($host) > 254 || strpbrk($host, "\r\n") !== false) { ChangeReason::InvalidNameservers->stop(); }
        }
        $list = OwnerNameservers::parse(implode("\n", $hosts), false, $d->registrar_key);
        if (count($list) !== count($hosts)) { ChangeReason::InvalidNameservers->stop(); }
        $input = $driver->validate('nameservers', ['nameservers'=>$list], $d->domain);
        if ($driver->sequences('nameservers') || $driver->prerequisite('nameservers', $input)) { ChangeReason::OtherSteps->stop(); }
        return $input;
    }

    /** An ordinary page can replace unsent work. A checked switch cannot displace it or race a queued zone edit. */
    public static function requireFree(array $l, ?int $except = null): void
    {
        $d = $l['domain'];
        foreach ($l['operations'] as $op) {
            if ($op->id !== $except && $op->authority_generation === $d->authority_generation
                && $op->account_fingerprint === $d->account_fingerprint
                && in_array(ManagementProgress::setting($op->action), ['nameservers','dns','forwarding','ds','glue'], true)
                && ChangeRequest::is($op) && ManagementProgress::pending($op, $d)) { ChangeReason::EarlierRequest->stop(); }
        }
    }

    /** Display facts and the private preconditions the writer must still find. */
    public static function review(Domain $d, int $actor, array $after): array
    {
        $before = OwnedDomains::storedNameservers($d) ?? ChangeReason::RecordsUnavailable->stop();
        sort($before);
        if (!array_diff($before, $after) && !array_diff($after, $before)) { ChangeReason::AlreadySet->stop(); }
        $profile = Profiles::of($d->registrar_key) ?? ChangeReason::ManagementUnavailable->stop();
        $local = static fn($host) => $profile->hostsDns([$host]);
        $from = array_values(array_filter($before, $local));
        $to = array_values(array_filter($after, $local));
        if (OwnerNameservers::refusal($d, $after)) { ChangeReason::NameserversDs->stop(); }
        $sections = ObservationProjection::sections($d);
        $records = OwnerRecords::forDomain($d, $sections);
        $known = array_column($records['glue'], 'ip', 'host');
        $glue = [];
        foreach ($after as $host) {
            if ($host === $d->domain) { ChangeReason::NameserversGlue->stop(); }
            if (str_ends_with($host, '.'.$d->domain)) { $glue[$host] = $known[$host] ?? ChangeReason::NameserversGlue->stop(); }
        }
        [$rows, $zone] = $from || $to ? self::zone($d, $records, $sections) : [[], null];
        // A per-host read must fit beside identity, delegation, DS, the optional two lists, one send and two readbacks.
        if ($profile->glueByHost && 6 + ($zone ? 2 : 0) + count($glue) > DomainManagement::MANAGEMENT_CALLS) {
            ChangeReason::OtherSteps->stop();
        }
        $view = ['domain'=>$d->domain, 'before'=>$before, 'after'=>$after, 'before_local'=>$from, 'after_local'=>$to,
            'before_external'=>$from !== $before, 'after_external'=>$to !== $after,
            'stop_serving'=>$from && !$to ? $rows : [], 'start_serving'=>!$from && $to ? $rows : [],
            'still_serving'=>$from && $to ? $rows : [],
            'forwarding'=>$zone['forwarding'] ?? null];
        return [$view, ['target'=>ChangeAccess::target($d, $actor), 'nameservers'=>$before, 'switch'=>compact('after','from','to','glue','zone')]];
    }

    private static function zone(Domain $d, array $records, array $sections): array
    {
        $profile = Profiles::of($d->registrar_key);
        if (!isset($records['dns']) || ($profile->separateSrv && !isset($records['srv']))) { ChangeReason::RecordsUnavailable->stop(); }
        $zone = [];
        if (RegistrarRegistry::dnsDelta($d->registrar_key)) {
            $inventory = OwnerRecords::nameSilo($d, $sections) ?? ChangeReason::RecordsUnavailable->stop();
            $zone['dns'] = RegistrarRegistry::dnsEditor($inventory)['digest'];
            $rows = array_map(static fn($r) => DnsRecord::row(RegistrarRegistry::dnsFields($r)) + ['ttl_seconds'=>$r['ttl']], $inventory['records']);
        } else {
            $zone['dns'] = ManagementPayload::digest($records['dns']);
            $zone['srv'] = ManagementPayload::digest($records['srv'], 'srv');
            $rows = array_map(static fn($r) => DnsRecord::row($r) + ['ttl_seconds'=>null], [...$records['dns'], ...$records['srv']]);
        }
        if ($profile->nativeForwarding) {
            $forward = ObservationRecords::current($d)['settings']['flags']['facts']['forwarding'] ?? null;
            if ($forward !== false && !is_string($forward)) { ChangeReason::RecordsUnavailable->stop(); }
            $zone['forwarding'] = $forward;
        }
        $order = static fn($r) => [match ($r['type']) { 'MX','MXE' => 0, 'TXT' => 1, default => 2 }, $r['type'], $r['name']];
        usort($rows, static fn($a,$b) => $order($a) <=> $order($b));
        return [$rows, $zone];
    }
}
