<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;

use Paymenter\Extensions\Servers\Domains\Data\{
    Action, AttemptEvidence, DateEvidence, Evidence, ExpiryPrecision, Money, OrderEvidence, RequestContext,
};
use Paymenter\Extensions\Servers\Domains\Operations\ExecutionRecord;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{CanonicalName, HistoryAcceptance};
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\{Outcome, RegistrarRequest as Request};

/** Incomplete, synthetic-contract candidate search. Completeness requires explicit account acceptance. */
final class Correlation
{
    public function __construct(private readonly Client $client) {}
    public function candidates(#[\SensitiveParameter] AttemptEvidence $attempt, #[\SensitiveParameter] RequestContext $context): array
    {
        return $this->inspect($attempt, $context)->candidates;
    }
    public function inspect(AttemptEvidence $attempt, RequestContext $context): Evidence
    {
        $this->client->binding->requireMatch($context->binding); $this->client->binding->requireMatch($attempt->binding);
        if ($attempt->windowEnd->getTimestamp() - $attempt->windowStart->getTimestamp() > 604800) { return new Evidence; }
        $policy = $attempt->historyAcceptance; $complete = $policy?->covers($attempt, $context->now()) ?? false;
        $candidates = [];
        $reading = 'order_list';
        $markGap = static function () use ($context, &$complete, &$reading): void { $context->exchangeFailed(); $context->readMissed($reading); $complete = false; };
        $readingListedOrders = false;
        $label = match ($attempt->query->action) { Action::Register => 'registration', Action::Renew => 'renewal', Action::Transfer => 'transfer' };
        try {
            if ($attempt->providerReference !== null) { $batches = [[$attempt->providerReference]]; }
            else {
                // Broad discovery uses the accepted provider clock; date-filter semantics still require acceptance.
                $zone = new \DateTimeZone($policy?->timezone ?? 'UTC');
                $from = $attempt->windowStart->setTimezone($zone)->modify('-1 day')->format('Y-m-d');
                $to = $attempt->windowEnd->setTimezone($zone)->modify('+1 day')->format('Y-m-d');
                $reply = $this->client->read(Request::listOrders($from, $to), $context);
                if ($reply->outcome !== Outcome::Success) { $context->readMissed($reading, $reply->failure()); return new Evidence; }
                $rows = self::rows($reply->value('order'));
                // A row listed at an exact time outside the send window cannot be this attempt's order, so other
                // orders in the listing never count toward the cap. Rows without an exact time are always read.
                $outside = array_filter($rows, static fn (mixed $row): bool => self::outsideWindow($row, $attempt, $policy, $context->now()));
                $inside = array_diff_key($rows, $outside);
                if (count($inside) > 20) { $markGap(); return new Evidence; }
                $ids = self::ids($rows);
                $readingListedOrders = $ids !== [];
                if ($reply->value('history_complete') !== true || count($ids) !== count($rows)) { $markGap(); }
                $batches = [self::ids($inside), self::ids($outside)];
            }
            foreach ($batches as $later => $ids) {
                // Orders outside the window are read only when none inside it matched: one of them may be this name's,
                // which leaves history incomplete. A match inside the window skips them.
                if ($later && ($candidates !== [] || $ids === [])) { break; }
                if ($later && count($ids) > 20) { $readingListedOrders = false; $markGap(); return new Evidence; }
                $reading = 'order_detail';
                foreach ($ids as $id) {
                    // Leave one request for the domain read that follows. History cut short here is an interrupted read.
                    if ($context->budget->remaining() < 2) { $markGap(); break 2; }
                    $reply = $this->client->read(Request::orderDetails($id), $context);
                    if ($reply->outcome !== Outcome::Success) {
                        $context->readMissed($reading, $reply->failure());
                        if ($readingListedOrders) { $markGap(); }
                        $complete = false; continue;
                    }
                    if ($reply->value('history_complete') !== true) { $markGap(); }
                    $rows = self::rows($reply->value('order_details'));
                    if (!$rows || count($rows) > 200) { $markGap(); continue; }
                    foreach ($rows as $row) {
                        $description = is_string($row['description'] ?? null) ? $row['description'] : '';
                        if (!preg_match('/^(.+) - ((?i:registration|renewal|transfer))$/D', $description, $parts)) { $markGap(); continue; }
                        try { $name = CanonicalName::normalize($parts[1]); }
                        catch (\InvalidArgumentException) { $markGap(); continue; }
                        if ($name !== $attempt->query->name || strtolower($parts[2]) !== $label) { continue; }
                        $term = $row['years_qty'] ?? null;
                        if ($parts[1] !== $name || !is_string($term) || !preg_match('/^[1-9][0-9]?$/D', $term)) { $markGap(); continue; }
                        if ($term !== (string) $attempt->query->years) { continue; }
                        $date = $policy?->date($reply->value('order_date'));
                        // Support binds an exact order and its otherwise unproven provider clock. Readback must agree.
                        if($attempt->execution===ExecutionRecord::StaffAnswer&&$attempt->supportedOrderDate!==null){
                            if($reply->value('order_date')!==(new \DateTimeImmutable($attempt->supportedOrderDate->value))->format('Y-m-d H:i:s')){
                                $context->sawAmbiguity(new OrderEvidence($attempt->binding, $attempt->query, providerReference: $id));
                                $complete = false; continue;
                            }
                            $date=$attempt->supportedOrderDate;
                        }
                        try { $date ??= new DateEvidence($reply->value('order_date'), ExpiryPrecision::Date, 'namesilo_order'); }
                        catch (\InvalidArgumentException|\TypeError) {} // No invented timezone for a naive timestamp.
                        if ($date?->precision === ExpiryPrecision::Instant
                            && (new \DateTimeImmutable($date->value) < $attempt->windowStart || new \DateTimeImmutable($date->value) > $attempt->latestOrder(new OrderProof, $context->now()))) {
                            if ($attempt->providerReference !== null) {
                                $context->sawAmbiguity(new OrderEvidence($attempt->binding, $attempt->query, providerReference: $id, processedAt: $date));
                            }
                            $complete = false; continue;
                        }
                        $charge = null;
                        $credited = array_key_exists('credited_amount', $row) || array_key_exists('credited_date', $row);
                        if (($row['status'] ?? null) === 'Processed' && !$credited) {
                            try { $charge = new Money($row['subtotal'] ?? '', 'USD'); } catch (\InvalidArgumentException|\TypeError) {}
                        }
                        $candidates[] = new OrderEvidence($attempt->binding, $attempt->query, $charge, $id, $date); $context->sawCandidate(end($candidates), $row['credited_amount'] ?? null,
                            ($row['status'] ?? null) === 'Credited' || $credited
                                ? ($row['subtotal'] ?? null) : null);
                        if (count($candidates) === 200) { return new Evidence(candidates: $candidates); }
                    }
                }
            }
            $readingListedOrders = false;
        } catch (\PDOException $error) { throw $error; } catch (\RuntimeException|\InvalidArgumentException $error) { $context->readMissed($reading, $error); $complete = false; } // Exhaustion/refusal never resolves the original attempt.
        finally { if ($readingListedOrders) { $markGap(); } }
        return new Evidence(candidates: $candidates, historyComplete: $complete);
    }
    private static function outsideWindow(mixed $row, AttemptEvidence $attempt, ?HistoryAcceptance $policy, \DateTimeImmutable $now): bool
    {
        // A staff answer binds its own order date, and without accepted history no listed time is exact.
        if (!is_array($row) || $policy === null || $attempt->execution === ExecutionRecord::StaffAnswer) { return false; }
        $date = $policy->date($row['order_date'] ?? null);
        if ($date?->precision !== ExpiryPrecision::Instant) { return false; }
        $at = new \DateTimeImmutable($date->value);
        return $at < $attempt->windowStart || $at > $attempt->latestOrder(new OrderProof, $now);
    }
    private static function ids(array $rows): array
    {
        return array_values(array_unique(array_filter(array_column($rows, 'order_number'), 'is_string')));
    }
    private static function rows(mixed $rows): array
    {
        return is_array($rows) ? (array_is_list($rows) ? $rows : [$rows]) : [];
    }
}
