<?php
// MIT. See LICENSE.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Management\Changes;

use Paymenter\Extensions\Servers\Domains\Contracts\ChangeReason;

/** One namespace across the original owner's domains, actors and kinds of change. */
final readonly class ChangeReference
{
    public string $hex;
    public string $operationKey;
    public string $eventKey;

    public function __construct(int $owner, string $reference)
    {
        if (preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/Di', $reference)) {
            $reference = hash('sha256', strtolower($reference));
        }
        if (!preg_match('/^[a-f0-9]{64}$/D', $reference)) { ChangeReason::InvalidReference->stop(); }
        $this->hex = $reference;
        $this->operationKey = 'manage:checked:'.$owner.':'.$reference;
        $this->eventKey = self::eventKey($this->operationKey);
    }

    public static function eventKey(string $operationKey): string { return hash('sha256', $operationKey); }
}
