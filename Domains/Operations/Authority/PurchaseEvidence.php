<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Authority;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Paymenter\Extensions\Servers\Domains\Registrars\{Contract\PurchaseReadFact, Dispatch\Profiles};
use Paymenter\Extensions\Servers\Domains\Data\{Action, AttemptEvidence, DomainSnapshot, ExpiryPrecision, OrderEvidence, TransferStatus};
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\ReconciliationEvidence;

final readonly class PurchaseEvidence
{
    /** @param ?array{reference:string, charged_usd:?string, credited_usd:string|list<string>|null, seen_open:bool} $order */
    private function __construct(public int $revision = 0, public ?array $order = null, public bool $transferSeenOpen = false,
        public string $ownership = 'none', public bool $conflict = false, public bool $transferSeenCompleted = false) {}

    public static function load(?string $stored): ?self
    {
        if ($stored === null) { return new self; }
        try { $v = json_decode(Crypt::decryptString($stored), true, 5, JSON_THROW_ON_ERROR); }
        catch (DecryptException|\JsonException) { return null; }
        $order = $v['order'] ?? null;
        if (!is_array($v) || array_keys(array_diff_key($v, ['transfer_seen_completed' => true])) !== ['revision', 'order', 'transfer_seen_open', 'ownership', 'conflict']
            || (array_key_exists('transfer_seen_completed', $v) && !is_bool($v['transfer_seen_completed']))
            || !is_int($v['revision']) || $v['revision'] < 1 || !is_bool($v['transfer_seen_open']) || !is_bool($v['conflict'])
            || !in_array($v['ownership'], ['none', 'owned', 'expected_expiry'], true)
            || ($order !== null && (!is_array($order) || array_keys($order) !== ['reference', 'charged_usd', 'credited_usd', 'seen_open']
                || !is_string($order['reference']) || !preg_match('/^[A-Za-z0-9_.:-]{1,128}$/D', $order['reference'])
                || !is_bool($order['seen_open']) || !self::decimal($order['charged_usd'])
                || !self::credits($order['credited_usd'], $v['conflict'])))) { return null; }
        return new self($v['revision'], $order, $v['transfer_seen_open'], $v['ownership'], $v['conflict'], $v['transfer_seen_completed'] ?? false);
    }

    private static function decimal(mixed $amount): bool
    { return $amount === null || (is_string($amount) && preg_match('/^(?:0|[1-9][0-9]{0,17})\.[0-9]{2}(?:[0-9]{0,3}[1-9])?$/D', $amount)); }

    private static function credits(mixed $amount, bool $conflict): bool
    {
        if (!is_array($amount)) { return self::decimal($amount); }
        if (!$conflict || !array_is_list($amount) || count($amount) < 2) { return false; }
        foreach ($amount as $value) { if ($value === null || !self::decimal($value)) { return false; } }
        return count(array_unique($amount)) === count($amount);
    }

    /** @return list<string> */
    public function creditTotals(): array { return (array) ($this->order['credited_usd'] ?? null); }

    public function positive(): bool
    { return $this->order !== null || $this->transferSeenOpen || $this->transferSeenCompleted || $this->ownership !== 'none' || $this->conflict; }

    public function encrypted(int $advance = 0): string
    {
        return Crypt::encryptString(json_encode(['revision' => $this->revision + $advance, 'order' => $this->order,
            'transfer_seen_open' => $this->transferSeenOpen, 'ownership' => $this->ownership, 'conflict' => $this->conflict, 'transfer_seen_completed' => $this->transferSeenCompleted], JSON_THROW_ON_ERROR));
    }

    public function merge(AttemptEvidence $attempt, PurchaseReadFact $fact, \DateTimeImmutable $at): self
    {
        $order = $this->order; $open = $this->transferSeenOpen; $ownership = $this->ownership; $completed = $this->transferSeenCompleted; $incompatible = false;
        $value = $fact->value;
        if ($value instanceof DomainSnapshot) {
            if (!$value->binding->matches($attempt->binding) || $value->name !== $attempt->query->name) { return $this; }
            if ($value->expiry && $attempt->expectedExpiry && substr($value->expiry->value, 0, 10) === substr($attempt->expectedExpiry->value, 0, 10)) {
                $ownership = 'expected_expiry';
            } elseif ($value->owned === true && $ownership === 'none') { $ownership = 'owned'; }
        } elseif ($value instanceof TransferStatus) {
            if ($fact->reference === $attempt->transferReference && ($fact->reference !== null || Profiles::of($attempt->binding->registrarKey)?->transferNumber === false)) {
                $open = $open || in_array($value, [TransferStatus::Pending, TransferStatus::NeedsAction], true);
                $completed = $completed || $value === TransferStatus::Completed;
            }
        } else {
            $ref = $fact->reference;
            if (!$value->query->matches($attempt->query) || !$value->binding->matches($attempt->binding)) { return $this; }
            $captured = $attempt->providerReference !== null;
            $date = $value->processedAt;
            $fits = $date && ReconciliationEvidence::processedWithin($attempt, $date, $ref, $at);
            if (!$captured && $date?->precision === ExpiryPrecision::Instant && !$fits) { return $this; }
            $bound = !$fact->ambiguous && $ref !== null && $fits && ($captured
                ? $ref === $attempt->providerReference && $attempt->executionFacts !== null
                : $date->precision === ExpiryPrecision::Instant && $attempt->historyAcceptance?->covers($attempt, $at));
            if (!$bound || ($order !== null && $order['reference'] !== $ref)) {
                return $this->conflict && ($ref === null || $ref === ($order['reference'] ?? null)) ? $this : new self($this->revision + 1, $order, $open, $ownership, true, $completed);
            }
            $amount = $value->charge?->currency === 'USD' ? $value->charge->amount : $fact->gross;
            $order ??= ['reference' => $ref, 'charged_usd' => null, 'credited_usd' => null, 'seen_open' => false];
            foreach (['charged_usd' => $amount, 'credited_usd' => $fact->credited] as $field => $amount) {
                if ($amount === null || !preg_match('/^(?:0|[1-9][0-9]{0,17})\.[0-9]{1,6}$/D', $amount)) { continue; }
                [$whole, $fraction] = explode('.', $amount);
                $amount = $whole.'.'.str_pad(rtrim($fraction, '0'), 2, '0');
                // A bound transfer can report different credit totals. Keep them with the matching gross charge.
                if ($field === 'credited_usd' && $attempt->query->action === Action::Transfer) {
                    $totals = (array) $order[$field];
                    if ($incompatible || in_array($amount, $totals, true)) { continue; }
                    $order[$field] = $totals === [] ? $amount : [...$totals, $amount];
                    $incompatible = $totals !== [];
                    continue;
                }
                if ($order[$field] !== null && $order[$field] !== $amount) { $incompatible = true; }
                $order[$field] ??= $amount;
            }
            $order['seen_open'] = $order['seen_open'] || $fact->open;
        }
        return !$incompatible && $order === $this->order && $open === $this->transferSeenOpen && $ownership === $this->ownership && $completed === $this->transferSeenCompleted
            ? $this : new self($this->revision + 1, $order, $open, $ownership, $this->conflict || $incompatible, $completed);
    }
}
