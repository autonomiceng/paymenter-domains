<?php
// Enom 444f31c Api/RegistrarClient + f7175ff DomainOperations; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Enom;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, AttemptEvidence, TransferStatus};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ProtocolResult;
final class TransferState
{
    public static function validReference(mixed $reference): bool
    { return is_string($reference) && preg_match('/^[1-9][0-9]{0,19}$/D', $reference) === 1; }

    public static function read(AttemptEvidence $attempt, ProtocolResult $reply): TransferStatus
    {
        $h = $reply->value('transferorder'); $d = $reply->value('transferorder.transferorderdetail');
        if ($reply->status !== 'success' || !$attempt->transferReference || !is_array($h) || array_is_list($h) || !is_array($d) || array_is_list($d)
            || ($h['transferorderid'] ?? null) !== $attempt->transferReference || !is_string($d['sld'] ?? null) || !is_string($d['tld'] ?? null)
            || strtolower($d['sld'].'.'.$d['tld']) !== $attempt->query->name) { return TransferStatus::Unknown; }
        $header = $h['statusid'] ?? null; $detail = $d['statusid'] ?? null;
        if ($header === '3' && $detail === '5') { return TransferStatus::Completed; }
        // Enom TEST closed cancelled orders as 3 with 27 (2026-12-23). Only 27 was measured under 3.
        if (in_array($header, ['2','3'], true) && in_array($detail, ['2','4','6','7','8','15','16','17','18','19','20','21','22','23','24','25','26','27','30','31','32','33','34','36','37','45','101'], true)) { return TransferStatus::Rejected; }
        if (in_array($header, ['0','1','4','5'], true) && in_array($detail, ['0','1','3','9','10','11','12','13','14','28','29','35','100'], true)) { return TransferStatus::Pending; }
        return TransferStatus::Unknown;
    }

    /** The one order a lost send made, as its row in Enom's list for the name, asked and answered at these times.
     * False while none shows, null when unclear: neither proves anything. */
    public static function sentOrder(AttemptEvidence $attempt, ProtocolResult $list, \DateTimeImmutable $asked, \DateTimeImmutable $answered): array|false|null
    {
        $rows = $list->value('transferorder') ?? [];
        if (is_array($rows) && !array_is_list($rows)) { $rows = [$rows]; }
        if ($list->status !== 'success' || !is_array($rows) || $list->value('ordercount') !== (string) count($rows)) { return null; }
        // Enom's times have no zone. Both come from its clock in one reply, so their difference is the order's age
        // at some moment between our asking and its answer. That dates the order to a range, not a point.
        $time = static fn (mixed $v): int|false => is_string($v) && ($t = \DateTimeImmutable::createFromFormat('!n/j/Y g:i:s A', $v, new \DateTimeZone('UTC')))
            && $t->format('n/j/Y g:i:s A') === $v ? $t->getTimestamp() : false;
        $stamp = $time($list->value('requestdatetime')); $sent = $attempt->grantConsumedAt->getTimestamp(); $found = []; $fits = false;
        foreach ($rows as $row) {
            $made = $time($row['orderdate'] ?? null);
            if ($stamp === false || $made === false) { return null; }
            $first = $asked->getTimestamp() - ($stamp - $made) - $sent; $last = $answered->getTimestamp() - ($stamp - $made) - $sent;
            // Enom dates an order about a second after we send. A send ends within 25.
            if ($last >= -5 && $first <= 30) { $found[] = $row; $fits = $first >= -5 && $last <= 30; }
        }
        if ($found === []) { return false; }
        $login = $found[0]['loginid'] ?? null; $b = $attempt->binding;
        return count($found) === 1 && $fits && self::validReference($found[0]['transferorderid'] ?? null) && is_string($login) && $login !== ''
            && (new AccountBinding('enom', $b->serverId, $b->environment, $login))->matches($b) ? $found[0] : null;
    }
}
