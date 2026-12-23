<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Presentation;
/** What a domain page shows in each state: the slots under its title and its rows, each with the one action that opens now.
 * The customer and staff pages both ask here and only draw the answer, so no view offers a form or a link its row does not name. */
final readonly class DomainSheet
{
    /** The page's sections and their rows, in order. */
    public const SECTIONS = ['DNS' => ['nameservers', 'dns', 'ds', 'glue'], 'Registration' => ['auto_renew', 'contacts', 'lock', 'privacy', 'auth_code_email']];
    /** Every slot by its key, with its name. The pages print the keys (data-domains-key) on slots and rows alike. */
    public const SLOTS = ['status' => 'Status', 'expires' => 'Expires', 'renewal_price' => 'Renewal price', 'restore_fee' => 'Restore fee', 'invoice' => 'Invoice', 'due' => 'Due', 'auto_pay' => 'Auto Pay'];
    /** @param array<string,?string> $slots @param array<string,array<string,?string>> $rows each section's rows @param array<string,?string> $actions every row's, also of one that does not show */
    private function __construct(private bool $redemption, public array $slots, public array $rows, private array $actions) {}
    /** @param array<string,array> $records by row, what this reader has: its family (RecordFamilies::read), records, progress, the actions granted, and held while none of them opens
     * @param ?array{action:?string,covers?:?bool} $invoice this expiry's renewal invoice (DomainStates::renewalInvoice), null without one; covers: Auto Pay covers it (DomainStates::autoPay) */
    public static function of(bool $redemption, array $records, ?array $invoice = null): self
    {
        $actions = array_map(fn (string $row) => $redemption ? null : self::opens($row, $records[$row] ?? []), array_combine($all = array_merge(...array_values(self::SECTIONS)), $all));
        $shows = fn (string $row): bool => isset($records[$row]) && match ($row) {
            'dns', 'auto_renew' => !$redemption,
            // A DS record breaks a domain nobody signs, so the row needs a DNS host that can, or a record to remove.
            'ds' => self::known($records[$row]) || !$redemption && in_array($records['dns']['family']['host'] ?? null, ['hosting', 'other'], true),
            // Without a host the way to add one is in the nameserver editor, so the row shows only when that is closed.
            'glue' => self::known($records[$row]) || $actions['glue'] !== null && $actions['nameservers'] === null,
            'privacy' => PrivacyVisibility::SHOWN,
            default => true,
        };
        return new self($redemption, ['status' => null, 'expires' => null, $redemption ? 'restore_fee' : 'renewal_price' => null,
            ...($invoice === null ? [] : ['invoice' => $invoice['action']]), ...(($invoice['action'] ?? null) === 'pay' ? ['due' => null] : []), ...(isset($invoice['covers']) ? ['auto_pay' => null] : [])],
            array_filter(array_map(fn (array $rows) => array_intersect_key($actions, array_flip(array_filter($rows, $shows))), self::SECTIONS)), $actions);
    }
    /** The editor a row opens, else the hosting panel that holds its records, else support for records on our own nameservers. */
    private static function opens(string $row, array $have): ?string
    {
        if ($have['held'] ?? false) { return null; }
        $granted = $have['actions'] ?? [];
        return match (true) {
            $row === 'glue' && !empty($have['records']) && array_diff_key($granted, ['glue_add' => 1]) !== [] => 'glue',
            $row === 'glue' => isset($granted['glue_add']) ? 'glue_add' : null,
            $row === 'auto_renew' => array_key_first($granted),
            $row === 'ds' && !isset($granted['ds_add']) && empty($have['records']) => null,
            $granted !== [] && ($row !== 'dns' || isset($have['records'])) => $row,
            default => isset($have['family']['hosting']) ? 'hosting' : (($have['family']['host'] ?? null) === 'ours' ? 'support' : null),
        };
    }
    /** How many DNS records wait at the registrar while other nameservers answer, the same for customers and staff. */
    public static function saved(int $count): string { return ($count ?: 'None').' saved at the registrar'; }
    /** A record is on file, or a change to one is under way, failed or was just refused. */
    private static function known(array $have): bool
    {
        return !empty($have['records']) || !empty($have['progress']) || !empty($have['retry']) || ($have['family']['count'] ?? 0) > 0 || !empty($have['family']['confirmed']['value']);
    }
    /** What the row opens now, null for nothing. It answers for a row that does not show too: the nameserver editor offers the first glue record. */
    public function action(string $row): ?string { return $this->actions[$row] ?? null; }
    public function shows(string $row): bool { return array_key_exists($row, array_merge(...array_values($this->rows))); }
    /** In redemption only a restore is possible, so the customer page offers its ticket and nothing else. */
    public function offersChanges(): bool { return !$this->redemption; }
    /** An invoice for this expiry is the way to pay, so a second request has no button beside it. */
    public function offersRenewal(): bool { return !$this->redemption && !array_key_exists('invoice', $this->slots); }
}
