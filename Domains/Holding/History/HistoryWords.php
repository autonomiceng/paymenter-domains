<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\History;
use Illuminate\Support\{HtmlString, Str};
use Paymenter\Extensions\Servers\Domains\Dns\CompanyLabels;
use Paymenter\Extensions\Servers\Domains\Management\Records\{DnsRecord, SiteDnsDefault};
use Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay;
use Paymenter\Extensions\Servers\Domains\Presentation\{StaffTime, Tone};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Profiles;
/** The words of a domain's history: the kind, outcome and facts of one entry (DomainHistory) in, its colour, title and lines out.
 * A line never repeats its title. */
final class HistoryWords
{
    /** [done, under way, never sent, the request's own name]. %s is on, off, added, edited or deleted. */
    private const TITLES = [
        'register' => ['Domain registered', 'Registering domain', 'Domain not registered', 'Registration'],
        'transfer' => ['Domain transferred in', 'Transferring domain', 'Domain not transferred', 'Transfer'],
        'renew' => ['Domain renewed', 'Renewing domain', 'Domain not renewed', 'Renewal'],
        'nameservers' => ['Nameservers changed', 'Changing nameservers', 'Nameservers not changed', 'Nameserver change'],
        'contacts' => ['Contacts updated', 'Updating contacts', 'Contacts not updated', 'Contact change'],
        'lock' => ['Transfer lock turned %s', 'Changing transfer lock', 'Transfer lock not changed', 'Transfer lock change'],
        'privacy' => ['WHOIS privacy turned %s', 'Changing WHOIS privacy', 'WHOIS privacy not changed', 'WHOIS privacy change'],
        'auth_code_email' => ['Auth code emailed', 'Emailing auth code', 'Auth code not emailed', 'Auth code email'],
        'forwarding' => ['Forwarding turned %s', 'Changing forwarding', 'Forwarding not changed', 'Forwarding change'],
        'dns' => ['DNS record %s', 'Changing DNS records', 'DNS records not changed', 'DNS change'],
        'ds' => ['DS record %s', 'Changing DS records', 'DS records not changed', 'DS record change'],
        'glue' => ['Glue record %s', 'Changing glue records', 'Glue records not changed', 'Glue record change'],
    ];
    public const UNREADABLE = 'Change we can’t read';
    /** What happened without a request, or what we can't read of one. */
    private const EVENTS = ['expiry' => 'Expiry changed', 'auto_renew' => 'Auto-renew turned %s', 'stop' => 'Auto-renew turned off', 'resume' => 'Auto-renew turned on',
        'restored' => 'Domain restored', 'expired' => 'Domain expired', 'unreadable' => self::UNREADABLE];
    private const FIELDS = ['first_name' => 'name', 'last_name' => 'name', 'organization_name' => 'organization', 'address1' => 'address', 'address2' => 'address', 'city' => 'address',
        'state_province' => 'address', 'postal_code' => 'address', 'country' => 'address', 'email_address' => 'email', 'phone' => 'phone', 'phone_ext' => 'phone', 'fax' => 'fax', 'job_title' => 'job title'];
    private const VALUE = 60;
    private ?array $ours = null;
    public function __construct(private readonly ?string $registrarKey, private readonly string $registrar) {}
    /** Whether a change to this setting has words. One without is our own housekeeping. */
    public static function tells(string $setting): bool { return isset(self::TITLES[$setting]); }
    public static function tone(string $kind, string $outcome): Tone
    {
        return match (true) {
            in_array($kind, ['expired', 'unreadable'], true), in_array($outcome, ['unconfirmed', 'found', 'cancelled'], true) => Tone::Off,
            $outcome === 'done' => Tone::Ok, in_array($outcome, ['refused', 'unsent'], true) => Tone::Failed, default => Tone::Progress,
        };
    }
    public function title(string $kind, string $outcome, array $facts): string
    {
        if ($kind === 'refund') { return self::TITLES[$facts['action']][3].' refunded'; }
        if ($kind === 'departed') { return $facts['reason'] === 'deleted' ? 'Domain deleted' : 'Domain transferred away'; }
        [$done, $doing, $not, $request] = self::TITLES[$kind] ?? [self::EVENTS[$kind], '', '', ''];
        if ($facts['waiting'] ?? false) { return $request.' queued'; }
        $word = $facts['change'] ?? (isset($facts['on']) ? ($facts['on'] ? 'on' : 'off') : null);
        if ($kind === 'dns') {
            if (self::partly($outcome, $facts)) { return 'DNS records partly changed'; }
            $word = count($facts['records'] ?? []) === 1 ? self::edit($facts['records'][0]) : null; $done = $word === null ? 'DNS records changed' : $done;
        }
        return match ($outcome) {
            'done' => sprintf($done, $word), 'found' => sprintf($done, $word).' at '.$this->registrar,
            // The answer proves how the transfer ended, not which registrar stopped it.
            'refused' => $kind === 'transfer' ? 'Transfer failed' : ($kind === 'nameservers' ? 'Nameservers' : $request).' rejected by '.$this->registrar,
            'unconfirmed' => $request.' not confirmed', 'cancelled' => $request.' cancelled', 'unsent' => $not,
            'held', 'review' => in_array($kind, DomainHistory::ORDERS, true) ? $request.' under review' : $doing, default => $doing,
        };
    }
    /** @param bool $last no later entry is about this setting, so advice still helps
     * @return list<string|HtmlString> what changed, then why it waits or did not happen */
    public function lines(string $kind, string $outcome, array $facts, bool $last): array
    {
        if (self::partly($outcome, $facts)) {
            return [self::counts($facts['records']), match ($outcome) { 'refused' => ucfirst($this->registrar).' rejected the rest.', 'unsent' => 'The rest was not sent to '.$this->registrar.'.', default => ucfirst($this->registrar).' did not confirm the rest.' }];
        }
        $why = match ($outcome) {
            'sent' => $kind === 'transfer' ? 'Waiting for the current registrar to release it.' : 'Waiting for '.$this->registrar.' to confirm.',
            'review' => 'Support is checking with '.$this->registrar.'.',
            'queued', 'held' => $facts['reason'] ?? (($facts['waiting'] ?? false) ? 'Will continue automatically.' : 'Not sent yet.'),
            'refused' => $last && $kind === 'nameservers' ? 'Check the spelling, then try again.' : null,
            'unsent' => match ($facts['code'] ?? null) {
                'name_unavailable' => ucfirst($this->registrar).' says the name is taken.', 'premium_name' => 'We don’t sell premium names.',
                'order_not_supported' => ucfirst($this->registrar).' doesn’t take this order.', 'transfer_code_timeout' => 'The auth code didn’t arrive in time.',
                default => $kind === 'auth_code_email' ? null : 'Not sent to '.$this->registrar.'.',
            },
            default => null,
        };
        return array_values(array_filter([...$this->what($kind, $outcome, $facts), $why], static fn ($line) => (string) $line !== ''));
    }
    private function what(string $kind, string $outcome, array $f): array
    {
        switch ($kind) {
            case 'nameservers':
                $to = $this->servers($f['to']); $from = isset($f['from']) ? $this->servers($f['from']) : null;
                return [new HtmlString(match (true) { $outcome === 'refused' => $to === e($this->registrar) ? ucfirst($to) : $to, $from === null || $from === $to || $outcome === 'unsent' => 'To '.$to, default => 'From '.$from.' to '.$to })];
            case 'contacts':
                $names = array_values(array_unique(array_intersect_key(self::FIELDS, array_flip($f['fields'])))); $role = ['all' => '', 'auxbilling' => 'billing '][$f['role']] ?? $f['role'].' ';
                return [ucfirst(trim($role.Str::replaceLast(', ', ' and ', implode(', ', $names))))];
            case 'forwarding': return [$f['to'] === null ? null : 'To '.$f['to']];
            case 'ds': return [$f['key_tag'] === null ? null : 'Key tag '.$f['key_tag']];
            case 'glue': return [self::mono(trim($f['host'].' '.$f['ip']))];
            case 'dns': return self::records($f['records'] ?? []);
            case 'expiry': return ['From '.StaffTime::day($f['from']).' to '.StaffTime::day($f['to'])];
            case 'refund': return [implode(', ', array_filter([$f['card'] > 0 ? MoneyDisplay::charge($f['card']).' to the card' : null, $f['credit'] > 0 ? MoneyDisplay::charge($f['credit']).' added to account credit' : null]))];
            case 'departed':
                if ($f['reason'] !== 'other_account') { return []; }
                return [$this->registrar === 'the registrar' ? 'To another account at the registrar' : 'To another '.$this->registrar.' account'];
            case 'register': case 'transfer': case 'renew':
                if ($outcome !== 'done') { return []; }
                $years = $f['years'] === null ? null : $f['years'].' '.Str::plural('year', $f['years']).($kind === 'transfer' ? ' added' : '');
                return [ucfirst(implode(', ', array_filter([$years, $f['free'] ? 'complimentary' : null])))];
            default: return [];
        }
    }
    /** @param array{0:?array,1:?array} $change a record before and after */
    private static function edit(array $change): string { return $change[0] === null ? 'added' : ($change[1] === null ? 'deleted' : 'edited'); }
    /** Some of the records in a change that did not finish were saved. */
    private static function partly(string $outcome, array $facts): bool { return $outcome !== 'done' && ($facts['records'] ?? []) !== []; }
    /** @param list<array{0:?array,1:?array}> $changes */
    private static function counts(array $changes): string
    {
        $counts = array_count_values(array_map(self::edit(...), $changes));
        return implode(', ', array_map(static fn (string $word, int $n) => $n.' '.$word, array_keys($counts), $counts));
    }
    /** @param list<array{0:?array,1:?array}> $changes */
    private static function records(array $changes): array
    {
        if (count($changes) !== 1) { return [self::counts($changes)]; }
        [$old, $new] = $changes[0]; $row = $new ?? $old;
        $name = static fn (array $r) => $r['type'].' '.(DnsRecord::owner($r) ?: '@');
        $value = static fn (array $r) => Str::limit(implode(' ', array_filter([$r['flags'] ?? null, $r['tag'] ?? null, $r['priority'] ?? null, $r['weight'] ?? null, $r['port'] ?? null, $r['value']], static fn ($v) => $v !== null)), self::VALUE, '…');
        return [self::mono($name($row)), self::mono($value($row)), $old && $new ? new HtmlString('Was '.self::mono(($name($old) === $name($new) ? '' : $name($old).' ').$value($old))) : null];
    }
    /** Whose nameservers these are: ours, the registrar's, or the names themselves. An empty set asks for the registrar's own. */
    private function servers(array $hosts): string
    {
        $set = static fn (array $list) => collect($list)->map(static fn ($host) => strtolower(rtrim((string) $host, '.')))->sort()->values()->all();
        $this->ours ??= $set(SiteDnsDefault::profile()?->nameservers ?? []);
        if ($hosts !== [] && $set($hosts) === $this->ours && ($company = CompanyLabels::company()) !== '') { return e($company); }
        return $hosts === [] || Profiles::of($this->registrarKey)?->hostsDns($set($hosts)) ? e($this->registrar) : self::mono(implode(', ', $hosts))->toHtml();
    }
    /** A name or value to compare letter by letter, in the type the DNS rows use. */
    private static function mono(string $text): HtmlString { return new HtmlString('<span class="domains-mono">'.e($text).'</span>'); }
}
