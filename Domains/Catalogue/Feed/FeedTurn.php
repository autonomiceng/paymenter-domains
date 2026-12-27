<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue\Feed;
use Paymenter\Extensions\Servers\Domains\Operations\Work\ReadSweep;
use Paymenter\Extensions\Servers\Domains\Catalogue\{CallerRouting, Cost, Edit, FeedObserved, OfferState, Pricing, Revision, Writer};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{CardFee, PricingRules};
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeDiagnostics;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, AccountReadBudget};

use Illuminate\Support\Facades\{DB, Log};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingObservationWork;
use Paymenter\Extensions\Servers\Domains\Operations\FairDueScan;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, CostUnit, RequestBudget, RequestContext, RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Models\{Account, Tld};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{ReadDeferred, ReadFailure, ReadRefusal};

/** One claimed account turn: local republication, then lazy facts or the price feed, then a bounded drain. */
final class FeedTurn
{
    private const LEASE = 300;
    /** Seconds a draining turn leaves in its lease and in the tick to save its checkpoint. */
    private const SAVE = 60;
    /** Seconds one turn may publish for, once for prices that changed here and once for prices that were read, so other accounts and jobs get their turn. */
    private const PUBLISH = 60;
    /** Seconds of publishing between two saves of the rows still to do. */
    private const CHECKPOINT = 10;
    /** Seconds before a TLD whose saved prices couldn't be published is tried again. The next price read replaces its row. */
    private const RETRY = 600;
    public function __construct(private readonly Writer $writer, private readonly Clock $clock,
        private readonly AccountReadBudget $minute, private readonly \Closure $feed, private readonly \Closure $allowance,
        private readonly FeedQueue $queue, private readonly \Closure $soldFacts, private readonly ?\Closure $credentials = null,
        private readonly ?int $generation = null) {}

    public function run(int $server): string
    {
        $account = Account::where('server_id', $server)->sole(Account::AUTHORITY_COLUMNS); $b = AccountBindings::binding($account);
        try { $credential = $this->credentials ? ($this->credentials)($b) : null; }
        catch (ReadDeferred) { return 'read_deferred'; }
        $job = $this->claim($b);
        if (!$job) { return 'busy'; }
        $job->credentialRevision = $credential;
        $guard = function () use ($b, $job): void { $this->queue->current($b, $job); };
        $writer = $this->writer->withGuard($guard); $work = OfferState::decode($job->offer_work); $touched = [];
        // Each buffered row stays JSON until applied: decoded rows take several times the memory.
        $work['pending'] ??= [];
        try {
            $this->advance($writer, $b, $job, $credential, $work, $guard, $touched);
            unset($work['local_account']);
            if (empty($work['failed'])) { unset($work['local_failure'], $work['local_failed_at']); }
            $this->queue->save($b, $job, ['offer_work' => $work, 'offer_claim' => null, 'offer_lease' => 0]);
            return 'worked';
        } catch (\Throwable $error) {
            $this->keepFailure($b, $job, $work, $error);
            throw $error;
        } finally {
            if ($touched) {
                try {
                    CallerRouting::resolve(\Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionOffers::class)
                        ?->warnPriceMismatches(array_keys($touched), $b->serverId);
                } catch (\Throwable) { /* Diagnostics cannot replace the saved result or its original failure. */ }
            }
        }
    }

    private function claim(AccountBinding $b): ?object
    {
        $job = null;
        $this->queue->edit($b, function ($q, $row) use (&$job): void {
            if ((int) $row->offer_lease > $this->at()) { return; }
            $job = $row; $job->offer_claim = bin2hex(random_bytes(16));
            $job->factsRead = OfferState::decode($row->offer_work)['facts'] ?? [];
            $job->offer_lease = $this->at() + self::LEASE;
            $q->update(['offer_claim' => $job->offer_claim, 'offer_lease' => $job->offer_lease]);
        });
        return $job;
    }

    private function advance(Writer $writer, AccountBinding $b, object $job, ?string $credential, array &$work, \Closure $guard, array &$touched): void
    {
        if ($this->credentials && ($work['credential_revision'] ?? null) !== $credential
            || $this->generation !== null && ($work['catalogue_generation'] ?? null) !== $this->generation) {
            // A durable buffer belongs to the credentials that fetched it, even after restart.
            $work['pending'] = $work['failed'] = []; $work['feed_due'] = $this->at(); $work['tries'] = 0;
            $work['credential_revision'] = $credential; $work['catalogue_generation'] = $this->generation;
        }
        $this->republish($writer, $b, $guard, $touched);
        // Republication may have queued facts for newly selected endings.
        $work['facts'] = $job->factsRead = OfferState::decode(DB::table('domains_accounts')->where('server_id', $b->serverId)->value('offer_work'))['facts'] ?? [];
        $endings = self::dueFacts($work, $this->at());
        if (empty($work['pending']) && !empty($work['failed']) && $work['local_failed_at'] + self::RETRY <= $this->at()) {
            $work['pending'] = array_values($work['failed']); $work['failed'] = []; $work['total'] = count($work['pending']);
        }
        if (!empty($work['pending'])) {
            if ($endings) { $this->facts($writer, $b, $job, $endings, $work, $guard, $touched); }
            $this->drain($writer, $b, $job, $work, $guard, $touched);
            return;
        }
        $due = ($work['feed_due'] ?? PHP_INT_MAX) <= $this->at();
        if ($endings && (!$due || ($work['last'] ?? '') === 'feed')) {
            $work['last'] = 'facts'; $this->facts($writer, $b, $job, $endings, $work, $guard, $touched);
        } elseif ($due) {
            $this->beginFeed($b, $job, $work);
            $work['last'] = 'feed';
            // Durable buffer precedes per-offer writes; a crash can resume without rereading.
            if (!$this->prices($b, $job, $work, $guard)) { $this->queue->save($b, $job, ['offer_work' => $work]); }
            $this->drain($writer, $b, $job, $work, $guard, $touched);
        }
    }

    /** Keep a durable pending buffer on local writer failure; never repeat its provider feed. The failure is the whole account's. */
    private function keepFailure(AccountBinding $b, object $job, array $work, \Throwable $error): void
    {
        $work['local_failure'] = ReadFailure::code($error); $work['local_failed_at'] = $this->at(); $work['local_account'] = true;
        try {
            $this->queue->save($b, $job, ['offer_work' => $work, 'offer_claim' => null, 'offer_lease' => 0]);
        } catch (\Throwable) {
            // Superseded work releases only the claim it owns; no buffer or success changes.
            DB::table('domains_accounts')->where('server_id', $b->serverId)->where('account_fingerprint', $b->fingerprint)
                ->where('offer_claim', $job->offer_claim)
                ->update(['offer_claim' => null, 'offer_lease' => 0]);
        }
    }
    private function beginFeed(AccountBinding $b, object $job, array &$work): void
    {
        $this->queue->edit($b, function ($q, $row) use ($b, $job, &$work): void {
            $this->queue->current($b, $job); $stored = OfferState::decode($row->offer_work);
            // The read gets a whole lease, however long this turn published before it.
            $job->offer_lease = $this->at() + self::LEASE;
            // This feed satisfies hints received during earlier local work in the same turn.
            if (!empty($stored['feed_hint'])) { $work['origin'] = $stored['origin']; }
            $stored['feed_claim'] = $work['feed_claim'] = $job->offer_claim;
            unset($stored['feed_hint'], $work['feed_hint']);
            $q->update(['offer_work' => OfferState::json($stored), 'offer_lease' => $job->offer_lease]);
        });
    }

    /** Returns whether it saved the buffer with the success checkpoint. */
    private function prices(AccountBinding $b, object $job, array &$work, \Closure $guard): bool
    {
        $origin = RequestOrigin::from($work['origin'] ?? RequestOrigin::Background->value);
        try {
            $at = $this->clock->now();
            $feed = ($this->feed)($b); $calls = $feed->priceReads();
            $rows = $this->read($b, $origin, $calls, function ($context) use ($feed, $guard, $b, $job): array {
                $this->queue->save($b, $job, ['offer_feed_tried_at' => $this->at()]);
                return FeedRun::prices($feed, $context, $guard);
            }, $guard);
            // Only a complete account read can withdraw omitted terms, including a whole missing ending, but never one it could not read.
            $byEnding = $unread = [];
            // An unread ending has no costs, so its row changes no saved price and still lists an ending never seen before.
            foreach ($rows as $row) { $byEnding[$row->tld()] = $row->costs; if ($row->unread) { $unread[$row->tld()] = true; } }
            if ($unread !== []) {
                Log::warning('Registrar prices could not be read. The saved prices stay.', ['server_id' => $b->serverId, 'count' => count($unread), 'tlds' => array_slice(array_keys($unread), 0, 20)]);
                if (array_filter($byEnding) === []) { throw new \DomainException(RequestContext::READ_FAILED); }
            }
            $previous = DB::table('domains_prices')->where('server_id', $b->serverId)->where('account_fingerprint', $b->fingerprint)
                ->where('currency', 'USD')->where('cost_enabled', true)->select('tld', 'action', 'term', 'source');
            foreach ($previous->cursor() as $p) {
                if (isset($unread[$p->tld])) { continue; }
                $byEnding[$p->tld][$p->action.':'.$p->term] ??= new Cost($p->action, (int) $p->term, false, null,
                    CostUnit::TermTotal, $p->source, $at, $at->modify('+1 day'));
            }
            if (count($byEnding) > 5000) { throw new \DomainException('Oversized offer feed.'); }
            $pending = [];
            // What customers can buy, or staff priced, changes first.
            $byEnding = array_replace(array_intersect_key(array_flip($this->first($b)), $byEnding), $byEnding);
            foreach ($byEnding as $tld => $costs) { $pending[] = OfferState::json(['tld' => $tld, 'costs' => array_values(array_map(OfferState::encodeCost(...), $costs))]); }
            // The bound is the stored list: each row string re-encoded inside it, plus brackets and commas.
            $stored = 1 + count($pending) + array_sum(array_map(static fn (string $row): int => strlen(OfferState::json($row)), $pending));
            if ($stored > 8 * 1024 * 1024) { throw new \DomainException('Oversized offer feed.'); }
            $work['pending'] = $pending; $work['total'] = count($pending); $work['failed'] = []; $work['feed_due'] = $this->at() + 86400; $work['tries'] = 0;
            $work['origin'] = RequestOrigin::Background->value;
            // Provider success ends feed coalescing; later Sync requests need another feed.
            unset($work['feed_claim']);
            $this->queue->save($b, $job, ['offer_work' => $work, 'offer_feed_succeeded_at' => $this->at(), 'offer_feed_failure' => null]);
            return true;
        } catch (ReadRefusal) { $work['feed_due'] = $this->at() + 120; }
        catch (\Throwable $error) {
            $guard(); $work['tries'] = ($work['tries'] ?? 0) + 1;
            $work['feed_due'] = $this->at() + $this->backoff($work['tries']);
            $this->queue->save($b, $job, ['offer_feed_failed_at' => $this->at(), 'offer_feed_failure' => ReadFailure::code($error)]);
        }
        return false;
    }

    private function facts(Writer $writer, AccountBinding $b, object $job, array $endings, array &$work, \Closure $guard, array &$touched): void
    {
        $now = $this->clock->now();
        $waiting = HoldingObservationWork::due($b->serverId, $b->fingerprint, $now->getTimestamp())->exists();
        $limit = AccountReadBudget::turnLimit($b, CallConsumer::Catalogue, $now, $waiting);
        $until = $now->getTimestamp() + 60;
        foreach ($endings as $tld) {
            if (!ReadSweep::room() || $this->at() >= $until || !FairDueScan::room(255)) { break; }
            if (!$this->readFacts($writer, $b, $job, $tld, $work, $guard, $touched, $limit)) { break; }
        }
    }

    /** False means no more groups can start this turn. An ending that could not start stays due. */
    private function readFacts(Writer $writer, AccountBinding $b, object $job, string $tld, array &$work, \Closure $guard, array &$touched, int $limit): bool
    {
        $guard(); $state = $work['facts'][$tld];
        if (!empty($state['sold_only']) && !$this->queue->sold($b, $tld)) { unset($work['facts'][$tld]); $work['facts_removed'][] = $tld; return true; }
        try {
            $feed = ($this->feed)($b); $calls = $feed->factsReads();
            if ($calls === 0) {
                $work['facts'][$tld] = [...$state, 'unsupported' => true, 'due_at' => null];
                return true;
            }
            if ($job->offer_lease - $this->at() <= self::SAVE + $calls * 25 + 5) { return false; }
            $command = $this->read($b, RequestOrigin::Background, $calls, function ($context) use ($feed, $tld, &$state) {
                $state['tried_at'] = $this->at(); return $feed->facts($tld, $context);
            }, $guard, $limit);
            $guard(); $b->requireMatch($command->binding());
            if ($command->tld() !== $tld) { throw new \DomainException('Facts ending changed.'); }
            $writer->apply($command, $this->revision($b, $tld)); $touched[$tld] = true;
            $state['succeeded_at'] = $this->at(); $state['failure'] = null; $state['tries'] = 0;
            $due = max($this->at() + 120, $command->facts->freshUntil->getTimestamp());
        } catch (ReadRefusal) {
            if ($state !== $work['facts'][$tld]) {
                $work['facts'][$tld] = [...$state, 'due_at' => $this->at() + 120];
            }
            return false;
        }
        catch (\Throwable $error) {
            $guard(); $state['tries'] = ($state['tries'] ?? 0) + 1; $state['failed_at'] = $this->at(); $state['failure'] = ReadFailure::code($error);
            $due = $this->at() + $this->backoff($state['tries']);
        }
        $work['facts'][$tld] = [...$state, 'due_at' => $due];
        return true;
    }

    public static function readsDue(Account $account, int $now): bool
    {
        if ($account->offer_lease > $now) { return false; }
        try { $work = OfferState::decode($account->offer_work); }
        catch (\JsonException) { return false; }
        return (empty($work['pending']) && ($work['feed_due'] ?? PHP_INT_MAX) <= $now)
            || self::dueFacts($work, $now) !== [];
    }

    /** Take one snapshot of due work, oldest first and then alphabetically. */
    private static function dueFacts(array $work, int $now): array
    {
        $due = [];
        foreach ($work['facts'] ?? [] as $tld => $state) {
            if (empty($state['unsupported']) && $state['due_at'] <= $now) { $due[$tld] = $state['due_at']; }
        }
        ksort($due, SORT_STRING);
        asort($due, SORT_NUMERIC);
        return array_keys($due);
    }

    private function read(AccountBinding $b, RequestOrigin $origin, int $calls, \Closure $read, ?\Closure $current = null, ?int $limit = null): mixed
    {
        FeedQueue::outside();
        if(!ReadSweep::room() || !FairDueScan::room(255)){throw new ReadDeferred('Runtime turn budget.');}
        if ($calls < 1 || $calls > 10) { throw new \DomainException('Invalid feed read count.'); }
        if (($this->allowance)($b, $origin) < $calls) { throw new ReadDeferred('Our catalogue read allowance is unavailable.'); }
        $limit ??= ReadSweep::ceiling($b, $this->clock->now());
        $budget = new FeedReadBudget($this->minute->restricted($limit), $b, $origin, $calls);
        try {
            if(!ReadSweep::room() || !FairDueScan::room(255)){throw new ReadDeferred('Runtime turn budget.');}
            return $read(new RequestContext($b, \Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer::Catalogue, $origin, ReadSweep::deadline() ?? $this->clock->now()->modify('+'.($calls * 25 + 5).' seconds'),
                new RequestBudget($calls), $this->clock, $budget, stopOnReadFailure: true, current: $current));
        } catch (\Throwable $error) {
            if (!ReadSweep::room(0)) { throw new ReadDeferred('Runtime turn budget.'); }
            throw $error;
        } finally { $budget->finish(); }
    }

    /** TLDs on sale or with their own price rule, in name order. @return list<string> */
    private function first(AccountBinding $b): array
    {
        $own = Tld::where('server_id', $b->serverId)->where('account_fingerprint', $b->fingerprint)->whereNotNull('catalogue_intent')
            ->get(['id', 'tld', 'catalogue_intent'])->filter(Pricing::hasOwn(...))->pluck('tld');
        return DB::table('domains_sales_policies')->where('server_id', $b->serverId)
            ->where(static fn ($q) => $q->where('register_enabled', true)->orWhere('transfer_enabled', true))->pluck('tld')->merge($own)->unique()->sort()->values()->all();
    }

    /** Publishes until the rows or this turn's time end, and saves what is left as it goes. */
    private function drain(Writer $writer, AccountBinding $b, object $job, array &$work, \Closure $guard, array &$touched): void
    {
        $spent = $unsaved = $this->timer();
        while (!empty($work['pending']) && ReadSweep::room(0) && $spent() < self::PUBLISH && $job->offer_lease - $this->at() > self::SAVE && FairDueScan::room(self::SAVE)) {
            if ($unsaved() >= self::CHECKPOINT) { $this->queue->save($b, $job, ['offer_work' => $work]); $unsaved = $this->timer(); }
            $row = OfferState::decode($work['pending'][0]);
            $tld = $row['tld'];
            $command = new FeedObserved($b, $tld, array_map(OfferState::cost(...), $row['costs']));
            try { $before = $this->revision($b, $tld); $published = !$writer->apply($command, $before)->matches($before); }
            catch (\Throwable $error) {
                // As in republish(): an obsolete claim stops the turn, one TLD's failure doesn't. Its row waits with its own read time.
                $guard();
                $work['failed'][$tld] = array_shift($work['pending']);
                $work['local_failure'] = ReadFailure::code($error); $work['local_failed_at'] = $this->at();
                (new RuntimeDiagnostics($this->clock))->attempt('publication', static fn () => throw $error,
                    (int) Tld::where('server_id', $b->serverId)->where('tld', $tld)->value('id'));
                continue;
            }
            // A daily price list that also supplies facts satisfies any outstanding per-ending request.
            if (isset($work['facts'][$tld]) && ($facts = $command->priceFacts())) {
                $work['facts'][$tld] = ['sold_only' => $work['facts'][$tld]['sold_only'] ?? false,
                    'succeeded_at' => $this->at(), 'due_at' => $facts->freshUntil->getTimestamp()];
            }
            // The writer already compared a repeated ending's plan prices, so later ones need no second check.
            if ($published || count($touched) < OfferWork::BATCH) { $touched[$tld] = true; }
            array_shift($work['pending']);
        }
    }

    private function republish(Writer $writer, AccountBinding $b, \Closure $guard, array &$touched): void
    {
        // Shared pricing failures still stop the account; only an unreadable own rule is skipped.
        $fee = CardFee::read(); $default = (new PricingRules)->defaultRule(false, $fee);
        $spent = $this->timer(); $seen = [];
        // An idle account reads one batch. A change that reaches every TLD goes on batch by batch while it has something to publish and time.
        do {
            $published = 0;
            foreach ($this->behind($b) as $t) {
                if (isset($seen[$t->id])) { continue; }
                if (!ReadSweep::room(0) || $spent() >= self::PUBLISH || !FairDueScan::room(self::SAVE)) { return; }
                $seen[$t->id] = true; $published += (int) $this->publish($writer, $b, $t, $default, $fee, $guard, $touched);
            }
        } while ($published && $spent() < self::PUBLISH);
    }

    /** One batch of rows whose published prices may be behind. TLDs the account sells go first, in their own rotation, so an account-wide
     * change never leaves them waiting behind every unsold row. The other rows share what is left of the batch. */
    private function behind(AccountBinding $b): \Generator
    {
        $sold = array_map(static fn (Tld $t) => $t->id, OfferState::soldBehind($b, OfferState::decode($this->queue->account($b)->catalogue_defaults)));
        $left = OfferWork::BATCH;
        foreach (FairDueScan::rows('publication_sold', $b->serverId, Tld::whereIn('id', $sold), $left) as $t) { $left--; yield $t; }
        if ($left > 0) { yield from FairDueScan::rows('publication', $b->serverId, Tld::where('server_id', $b->serverId)->whereNotIn('id', $sold), $left); }
    }

    /** Publishes one TLD again when its published prices are behind. Returns whether it did. */
    private function publish(Writer $writer, AccountBinding $b, Tld $t, array $default, array $fee, \Closure $guard, array &$touched): bool
    {
        $this->queue->offerBinding($b, $t);
        if ($t->catalogue_published_revision === null && Pricing::hasOwn($t)) {
            try { Pricing::rule($t, $default, $fee); }
            catch (\DomainException|\InvalidArgumentException) { return false; }
        }
        $defaults = OfferState::decode($this->queue->account($b)->catalogue_defaults);
        $policy = DB::table('domains_sales_policies')->where('tld', $t->tld)->first();
        if (OfferState::sold($t, $defaults, $policy)) { ($this->soldFacts)($b, $t->tld); }
        if (OfferState::isPublished($t, $defaults, $policy)) { return false; }
        $revision = OfferState::revision($t, $defaults, $policy);
        try { $writer->apply(Edit::republish($b, $t->tld), $revision); $touched[$t->tld] = true; return true; }
        catch (\Throwable $error) {
            // An obsolete account claim still stops the turn; one failed projection cannot pin the scan.
            $guard();
            (new RuntimeDiagnostics($this->clock))->attempt('publication', static fn () => throw $error, (int) $t->id);
            return false;
        }
    }

    private function revision(AccountBinding $b, string $tld): Revision
    {
        $t = Tld::where('server_id', $b->serverId)->where('tld', $tld)->first();
        $a = $this->queue->account($b); $p = DB::table('domains_sales_policies')->where('tld', $tld)->first();
        return new Revision((int) ($t?->catalogue_revision ?? 0), OfferState::decode($a->catalogue_defaults)['_revision'] ?? 0, (int) ($p?->revision ?? 0));
    }
    /** Seconds since now, by whichever clock moved further, as in FairDueScan::ring(). */
    private function timer(): \Closure
    { $at = $this->at(); $wall = hrtime(true); return fn (): float => max((hrtime(true) - $wall) / 1e9, $this->at() - $at); }
    private function backoff(int $tries): int { return [120, 600, 3600, 21600][min(3, $tries - 1)]; }
    private function at(): int { return $this->clock->now()->getTimestamp(); }
}
