<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Identity;
/** Incomplete native marker identity refuses writers while public checks await repair. */
final class HoldingNativeMarkersUnavailable extends \DomainException {}
