<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Contract;

use Paymenter\Extensions\Servers\Domains\Data\{DomainSnapshot, OrderEvidence, TransferStatus};

/** A fact from a purchase parser, before it can make another request. */
final readonly class PurchaseReadFact
{
    private function __construct(public DomainSnapshot|OrderEvidence|TransferStatus $value,
        public ?string $reference = null, public ?string $credited = null, public ?string $gross = null,
        public bool $open = false, public bool $ambiguous = false) {}

    public static function order(OrderEvidence $order, ?string $credited, ?string $gross, bool $open): self
    { return new self($order, $order->providerReference, $credited, $gross, $open); }

    public static function ownership(DomainSnapshot $domain): self { return new self($domain); }

    public static function transfer(TransferStatus $status, ?string $reference): self { return new self($status, $reference); }

    public static function ambiguity(OrderEvidence $order): self
    { return new self($order, $order->providerReference, ambiguous: true); }
}
