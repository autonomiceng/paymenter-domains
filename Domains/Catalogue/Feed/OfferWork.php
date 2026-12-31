<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue\Feed;
use Paymenter\Extensions\Servers\Domains\Catalogue\{CatalogueActivation, OfferState, Query, Writer};

use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Models\Tld;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget;

/** Account worker on the shared scheduler.
 * $feed supplies bound adapters using existing admitted transports (including daily wire caps).
 * $allowance supplies OUR daily headroom for this origin, preserving capacity for holding reads. */
final class OfferWork
{
    public const BATCH = 25;
    /** A saved price row that could not publish is tried again after this delay. */
    public const PUBLICATION_RETRY = 600;
    /** Seconds between two price reads that staff start. */
    private const AGAIN = 60;
    private readonly FeedQueue $queue;
    private readonly FeedTurn $turn;
    public function __construct(private readonly Writer $writer, private readonly Clock $clock,
        private readonly AccountReadBudget $minute, private readonly \Closure $feed, private readonly \Closure $allowance,
        private readonly ?\Closure $credentials = null, private readonly ?int $generation = null,
        private readonly ?\Closure $guard = null) {
        if (($generation === null) !== ($guard === null)) { throw new \LogicException('Generation and guard must be composed together.'); }
        $this->queue = new FeedQueue($clock, $credentials, $guard);
        $this->turn = new FeedTurn($writer, $clock, $minute, $feed, $allowance, $this->queue, $this->requestSoldFacts(...),
            $credentials, $generation);
    }

    /** Manual and automatic triggers enqueue the same account job. No provider I/O. */
    public function sync(AccountBinding $binding, RequestOrigin $origin = RequestOrigin::Interactive, ?int $expectedGeneration = null): void
    {
        $this->queue->edit($binding, function ($q, $row) use ($origin, $expectedGeneration): void {
            if ($expectedGeneration !== null && $expectedGeneration !== CatalogueActivation::generation()) { throw new \DomainException('Queued offer generation changed.'); }
            $work = OfferState::decode($row->offer_work);
            $claimed = (int) $row->offer_lease > $this->at();
            if ($claimed && ($work['feed_claim'] ?? null) === $row->offer_claim) { return; }
            // Prices already read are saved first. The next automatic read keeps its wait after a failure; staff's own starts a minute after the last one.
            if (!empty($work['pending']) || (($work['tries'] ?? 0) > 0 && $origin !== RequestOrigin::Interactive)) { return; }
            $work['feed_due'] = $origin === RequestOrigin::Interactive ? max($this->at(), (int) $row->offer_feed_tried_at + self::AGAIN) : ($work['feed_due'] ?? $this->at());
            if (!isset($work['origin']) || $origin === RequestOrigin::Interactive) { $work['origin'] = $origin->value; }
            if ($claimed) { $work['feed_hint'] = true; }
            $q->update(['offer_work' => OfferState::json($work)]);
        });
    }

    /** Search/read hints only for a discovered offer. Repeated hints preserve failure backoff. */
    public function requestFacts(AccountBinding $binding, string $tld, bool $soldOnly = false): void
    {
        new Query($binding, [$tld], 'register');
        $this->queue->edit($binding, function ($q, $row) use ($binding, $tld, $soldOnly): void {
            $t = Tld::where('server_id', $binding->serverId)->where('tld', $tld)->firstOrFail();
            $this->queue->offerBinding($binding, $t); $work = OfferState::decode($row->offer_work);
            $facts = OfferState::savedFacts($t->catalogue_facts);
            $state = $work['facts'][$tld] ?? null;
            if ($state !== null && ($facts !== null || !empty($state['tries']) || !empty($state['unsupported'])
                || ($state['due_at'] ?? 0) <= $this->at())) { return; }
            if ($state === null && count($work['facts'] ?? []) >= 5000) { throw new \DomainException('Offer facts queue is full.'); }
            $work['facts'][$tld] = ['sold_only' => $state['sold_only'] ?? $soldOnly,
                'due_at' => $facts?->fresh($this->clock->now()) ? $facts->freshUntil->getTimestamp() : $this->at()];
            $q->update(['offer_work' => OfferState::json($work)]);
        });
    }

    /** Production hints are restricted to the selected sold set, never every discovered ending. */
    public function requestSoldFacts(AccountBinding $binding, string $tld): void
    {
        if (!$this->queue->sold($binding, $tld)) { return; }
        $this->requestFacts($binding, $tld, true);
    }

    /** Safe local status; no cost, credentials, raw error or acceptance-list copies. */
    public function status(AccountBinding $binding, ?string $tld = null): array
    {
        $this->queue->fence($binding); $row = $this->queue->account($binding, true);
        $work = OfferState::decode($row->offer_work);
        if ($this->generation !== null && ($work['catalogue_generation'] ?? null) !== $this->generation) { return ['state' => 'queued']; }
        $failure = self::publicationFailure($work, $tld);
        if ($tld !== null) {
            $t = Tld::where('server_id', $binding->serverId)->where('tld', $tld)->firstOrFail(); $this->queue->offerBinding($binding, $t);
            if ($failure) { return $failure; }
            $state = $work['facts'][$tld] ?? []; $facts = OfferState::facts($t->catalogue_facts);
            $status = match (true) {
                $facts?->fresh($this->clock->now()) => 'ready',
                !$state => 'unknown',
                !empty($state['unsupported']) => 'unsupported',
                !empty($state['failure']) => 'retrying',
                default => 'queued',
            };
            return [...$state, 'state' => $status,
                'due_at' => $state['due_at'] ?? null];
        }
        if ($row->offer_work === null) { return ['state' => 'idle']; }
        $feed = ['state' => (int) $row->offer_lease > $this->at() ? 'running' : (!empty($work['pending']) || ($work['feed_due'] ?? PHP_INT_MAX) <= $this->at() ? 'queued' : (!empty($row->offer_feed_failure) ? 'retrying' : 'ready')),
            'interactive' => ($work['origin'] ?? null) === RequestOrigin::Interactive->value,
            'tried_at' => $row->offer_feed_tried_at, 'succeeded_at' => $row->offer_feed_succeeded_at,
            'failed_at' => $row->offer_feed_failed_at, 'failure' => $row->offer_feed_failure,
            'due_at' => $work['feed_due'] ?? null, 'remaining' => count($work['pending'] ?? []), 'total' => $work['total'] ?? 0];
        return $failure ? [...$feed, ...$failure, 'feed_status' => $feed] : $feed;
    }

    /** Failure to apply saved prices, scoped to those ending rows or to the whole account. */
    public static function publicationFailure(array $work, ?string $tld): array
    {
        if (empty($work['local_failure'])) { return []; }
        $tlds = empty($work['local_account']) ? array_keys($work['failed'] ?? []) : [];
        if ($tld !== null && $tlds && !isset($work['failed'][$tld])) { return []; }

        return ['state' => 'retrying', 'failure' => $work['local_failure'], 'local_failure' => true,
            'failed_at' => $work['local_failed_at'], 'due_at' => null, 'tlds' => $tlds,
            'publication_retry_at' => $tlds && empty($work['pending']) ? $work['local_failed_at'] + self::PUBLICATION_RETRY : null];
    }

    /** Account-wide feed status when an unrelated ending has a local publication failure. */
    public static function statusForEnding(array $status, string $tld): array
    {
        return !empty($status['tlds']) && !in_array($tld, $status['tlds'], true) ? $status['feed_status'] : $status;
    }

    /** Read-only completion proof for retained work, independent of a later authority change.
     * This does not assert current saleability or authorize another provider read. Callers must
     * separately verify the retained publication and fence their initiating identity. */
    public function settled(AccountBinding $binding, \DateTimeImmutable $after, array $endings): bool
    {
        $row = $this->queue->account($binding, true);
        $work = OfferState::decode($row->offer_work); $now = $this->clock->now();
        if ($row->offer_claim !== null || (int) $row->offer_lease > $this->at()
            || (int) $row->offer_feed_succeeded_at <= $after->getTimestamp()
            || (int) $row->offer_feed_succeeded_at > $this->at()
            || (int) $row->offer_feed_tried_at > (int) $row->offer_feed_succeeded_at
            || $row->offer_feed_failure !== null || !empty($work['pending']) || !empty($work['local_failure'])
            || !empty($work['tries']) || !empty($work['feed_hint']) || ($work['feed_due'] ?? 0) <= $this->at()
            || $this->generation !== null && ($work['catalogue_generation'] ?? null) !== $this->generation
            || $this->credentials && ($work['credential_revision'] ?? null) !== ($this->credentials)($binding, false)) { return false; }
        if (!$endings) { return false; }
        foreach ($endings as $ending) {
            $t = Tld::where('server_id', $binding->serverId)->where('tld', $ending)->first();
            if (!$t) { return false; }
            $this->queue->offerBinding($binding, $t);
            $facts = OfferState::facts($t->catalogue_facts); $state = $work['facts'][$ending] ?? [];
            if (!$facts || !$facts->fresh($now) || $facts->observedAt > $now
                || empty($state['succeeded_at']) || $state['succeeded_at'] > $this->at() || $state['succeeded_at'] < $facts->observedAt->getTimestamp()
                || ($state['tried_at'] ?? 0) > $state['succeeded_at'] || !empty($state['failure'])
                || !empty($state['tries']) || !empty($state['unsupported']) || ($state['due_at'] ?? 0) <= $this->at()) { return false; }
        }
        return true;
    }

    public function accountTurn(int $server): string { FeedQueue::outside(); return $this->turn->run($server); }

    private function at(): int { return $this->clock->now()->getTimestamp(); }
}
