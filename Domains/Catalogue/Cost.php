<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue;

use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Action, CostUnit, Disposition, DriverResult, Query};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{CanonicalName, PriceSource};
use Paymenter\Extensions\Servers\Domains\Services\PricingRule;

/** Exact-term USD observation. Annual input is valid only for the explicitly evidenced term; renewals beyond 1 year are exact totals. */
final readonly class Cost
{
    public ?string $total;
    public function __construct(public string $action, public int $term, public bool $enabled,
        ?string $amount, public CostUnit $sourceUnit, public string $source,
        public \DateTimeImmutable $observedAt, public \DateTimeImmutable $freshUntil,
        public string $currency = 'USD', bool $normalized = false)
    {
        if (!in_array($action, ['register', 'renew', 'transfer'], true) || !TermSupport::valid($term)
            || ($action === 'transfer' && $term !== 1)
            // A longer renewal is an exact provider total; annual units would be a guessed annual-times-years cap.
            || ($action === 'renew' && $term !== 1 && $sourceUnit !== CostUnit::TermTotal) || $currency !== 'USD'
            || $enabled !== ($amount !== null) || $freshUntil <= $observedAt
            || !preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $source)) {
            throw new \InvalidArgumentException('Invalid exact-term cost observation.');
        }
        $total = $amount === null ? null : PricingRule::decimal(
            PricingRule::units($amount) * ($sourceUnit === CostUnit::Annual && !$normalized ? $term : 1), 4);
        if ($total !== null) { PricingRule::units($total); }
        $this->total = $total;
    }

    /** An advisory order price has its own expiry and no feed publication authority. */
    public static function advisory(DriverResult $result, AccountBinding $binding, Query $query, string $tld, \DateTimeImmutable $now): self
    {
        $binding->requireMatch($result->binding);
        CanonicalName::parse($query->name, [$tld]);
        $quote = $result->evidence()->quote;
        if ($result->disposition !== Disposition::Accepted || !$quote || !$query->matches($quote->query)
            || $quote->cost?->currency !== 'USD' || !PriceSource::tryFrom($quote->source)?->acceptsAdvisory($binding, $quote->unit)
            || ($query->action !== Action::Register && $query->years !== 1) || $quote->observedAt > $now
            || ($quote->validUntil !== null && $quote->validUntil <= $now)) {
            throw new \DomainException('Current matching advisory quote required.');
        }
        $amount = $quote->cost->amount;
        try { $units = PricingRule::units($amount); }
        catch (\InvalidArgumentException) { throw new \DomainException('Unsupported quote precision.'); }
        // The product price total came from one annual bracket rate.
        if ($quote->unit === CostUnit::TermTotal && $units % $query->years !== 0) {
            throw new \DomainException('Unsupported selected-term precision.');
        }
        $limit = $now->modify('+5 minutes');
        return new self($query->action->value, $query->years, true, $amount,
            $quote->unit, $quote->source, $quote->observedAt, min($quote->validUntil ?? $limit, $limit));
    }

    public function key(): string { return $this->action.':'.$this->term; }
    public function fresh(\DateTimeImmutable $now): bool { return $this->observedAt <= $now && $now < $this->freshUntil; }
}
