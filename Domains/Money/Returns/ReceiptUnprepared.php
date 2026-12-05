<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Money\Returns;
/** A receipt share met under the locks without matching preparation; ReceiptReturns::close prepares again and reruns once. */
final class ReceiptUnprepared extends \DomainException {}
