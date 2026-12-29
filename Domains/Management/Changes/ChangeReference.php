<?php
// MIT. See LICENSE.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Management\Changes;

use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Paymenter\Extensions\Servers\Domains\Contracts\ChangeReason;
use Paymenter\Extensions\Servers\Domains\Models\Operation;

/** One namespace across the original owner's domains, actors and kinds of change. */
final readonly class ChangeReference
{
    public string $hex;
    public string $operationKey;
    public string $eventKey;

    public function __construct(private int $owner, string $reference)
    {
        if (preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/Di', $reference)) {
            $reference = hash('sha256', strtolower($reference));
        }
        if (!preg_match('/^[a-f0-9]{64}$/D', $reference)) { ChangeReason::InvalidReference->stop(); }
        $this->hex = $reference;
        $this->operationKey = 'manage:checked:'.$owner.':'.$reference;
        $this->eventKey = self::eventKey($this->operationKey);
    }

    /** Only the digest in this customer's checked request namespace can label a history row. */
    public static function fromOperation(int $owner, string $key): ?string
    {
        return preg_match('/^manage:checked:'.$owner.':([a-f0-9]{64})$/D', $key, $match) ? $match[1] : null;
    }

    public static function eventKey(string $operationKey): string { return hash('sha256', $operationKey); }

    /** With an approval the writer holds the owner row. Check both namespaces using current reads. */
    public function event(string $kind, int $domain, ?int $actor = null, ?string $digest = null): ?array
    {
        $writing = $digest !== null;
        if ($writing && Operation::where('operation_key', $this->operationKey)->lockForUpdate()->first()) {
            ChangeReason::ReferenceConflict->stop();
        }
        $row = DB::table(Audit::TABLE)->where('notice_key', $this->eventKey)
            ->when($writing, static fn($q) => $q->lockForUpdate())->first();
        if (!$row || (!$writing && $row->kind === 'expired')) { return null; }
        if ($row->subject_type !== 'domain' || (int)$row->subject_id !== $domain || (int)$row->owner_id !== $this->owner
            || !in_array($row->kind, [$kind,'cold:'.$kind], true)) { ChangeReason::ReferenceConflict->stop(); }
        try { $entry = Audit::details($row); }
        catch (\DomainException) { ChangeReason::OutcomeUnavailable->stop(); }
        if (!is_string($entry['checked'] ?? null) || ($entry['actor_id'] ?? null) !== (int)$row->actor_id
            || ($writing && ((int)$row->actor_id !== $actor || !hash_equals($digest, $entry['checked'])))) {
            ChangeReason::ReferenceConflict->stop();
        }
        return ['event_id'=>(int)$row->id, 'data'=>$entry['data'] ?? []];
    }
}
