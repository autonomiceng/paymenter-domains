<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Authority;

/** One step of an operation. A renewal has a single renew step, sequence 1; a NameSilo order's contact profile is sequence 0, before its purchase. */
final readonly class StepKey
{
    public function __construct(public string $type, public int $sequence)
    {
        if (!preg_match('/^[a-z_]{1,32}$/D', $type) || $sequence < 0) { throw new \InvalidArgumentException('Invalid operation step.'); }
    }

    public static function management(): self { return new self('management', 1); }

    public static function renew(): self { return new self('renew', 1); }

    public static function profile(): self { return new self('contact_profile', 0); }
}
