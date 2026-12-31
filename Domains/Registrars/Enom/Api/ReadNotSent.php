<?php
// MIT. See LICENSE.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api;

/** A local transport failure before entering the exchange. */
final class ReadNotSent extends \RuntimeException {}
