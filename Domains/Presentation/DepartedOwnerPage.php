<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Presentation;
use Paymenter\Extensions\Servers\Domains\Admin\Support\DepartedPage;
use Paymenter\Extensions\Servers\Domains\Dns\CompanyLabels;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
/** The customer page of a confirmed departure (mocks 02, 02b, 02c), read from its saved record and the confirmation's
 * history entry only. It is read-only: the one link out is the way back, transfer or register again, on the existing
 * order pages. */
final class DepartedOwnerPage
{
    /** @return ?array{deleted:bool,company:string,back:array{0:string,1:string},support:string,note:string,rows:list<array>} */
    public static function of(Domain $d, ?DomainSummary $summary): ?array
    {
        $r = DepartedPage::record($d);
        if ($r === null) { return null; }
        $deleted = $r['reason'] === 'deleted'; $company = CompanyLabels::company() ?: 'us';
        $zone = StaffTime::zone();
        $at = is_string($r['confirmed_at'] ?? null) && ($t = strtotime($r['confirmed_at'])) !== false ? (new \DateTimeImmutable('@'.$t))->setTimezone($zone) : null;
        $rows = [];
        if ($d->created_at !== null && $at !== null) {
            $rows[] = ['label' => 'With '.$company, 'value' => StaffTime::day(\Carbon\Carbon::parse($d->created_at)->setTimezone($zone)).' to '.StaffTime::day($at)];
        }
        if ($d->provider_expires_at !== null) { $rows[] = ['label' => 'Last known expiry', 'value' => StaffTime::day($d->provider_expires_at), 'note' => 'From our last registrar read.']; }
        // Other nameservers: customer surfaces say nothing about DNS (README, DNS lines).
        match ($r['dns_case'] ?? null) {
            'registrar' => $rows[] = ['label' => 'DNS records', 'value' => $deleted ? 'Stopped at deletion' : 'Stopped at the transfer',
                'note' => $deleted ? "This domain used our registrar's DNS. Its records stopped working when the domain was deleted." : "This domain used our registrar's DNS. Its records stopped working when the transfer completed. If you haven't already, set up DNS at your new host."],
            default => null,
        };
        $name = ['name' => $d->domain];
        return ['deleted' => $deleted, 'company' => $company,
            'back' => $deleted ? ['Register again', route('domains.domains.search', $name)] : ['Transfer back to '.$company, route('domains.domains.transfer', $name)],
            'support' => $deleted ? "Didn't expect this? " : "Didn't move this domain? ",
            'note' => 'This domain is no longer with '.$company.'. Its invoices and history stay here.', 'rows' => $rows];
    }
}
