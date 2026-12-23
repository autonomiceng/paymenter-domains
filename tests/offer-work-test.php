<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/OfferFixture.php';
require __DIR__.'/native-app.php';
require __DIR__.'/Support/commerce.php';
require __DIR__.'/Support/native-commerce.php';
require __DIR__.'/Support/accounts.php';

use Illuminate\Support\Facades\{DB, Schema};
use Paymenter\Extensions\Servers\Domains\Catalogue\{CatalogueActivation, Context, Cost, Edit, FeedObserved, Intent, OfferState, Projection, Query, Writer};
use Paymenter\Extensions\Servers\Domains\Catalogue\Feed\OfferWork;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{CostUnit, Environment, RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Models\{Account, Tld};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\{Driver, OfferFeed, ReadAdapter};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\{ReadCommand, Transport, Environment as EnomEnvironment};
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\{Client as NsClient, Driver as NsDriver, OfferFeed as NsFeed};
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\{DeadlineTransport, Environment as NsEnvironment, RegistrarRequest, RequestContext as NsContext, TransportResponse};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget;

// Real SQLite account checkpoints and Writer transactions; only the wire and clock are fake.
extract(commerceFixture(active:true));
$b = \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(Account::where('server_id', $tlds[0]->server_id)->sole());
$n = \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(Account::where('server_id', $tlds[1]->server_id)->sole());
(new \Paymenter\Extensions\Servers\Domains\Tests\OfferFixture)->batch($b); (new \Paymenter\Extensions\Servers\Domains\Tests\OfferFixture)->batch($n);
DB::table('domains_tlds')->where('server_id', $b->serverId)->update(['catalogue_intent' => json_encode(['sell' => false])]);
$clock = new class($now->modify('+1 minute')) implements Clock {
    public function __construct(public DateTimeImmutable $time) {}
    public function now(): DateTimeImmutable { return $this->time; }
};
$wire = new class implements Transport {
    public array $calls = [];
    public int $extra = 0;
    public bool $omit = false;
    public string $renewEnabled = 'true';
    public ?ReadCommand $fail = null;
    public ?Closure $during = null;
    public function send(EnomEnvironment $environment, ReadCommand $command, array $parameters, string $uid, string $token, int $timeoutMs): string
    {
        expect(DB::transactionLevel() === 0, 'Every provider read happens outside database locks');
        $this->calls[] = $command;
        if ($this->during) { ($this->during)($command); }
        if ($this->fail === $command) { throw new RuntimeException('Synthetic wire failure with private body'); }
        $header = '<interface-response><Command>'.$command->value.'</Command><ErrCount>0</ErrCount><Done>true</Done>';
        if ($command === ReadCommand::Tlds) {
            $extra = '';
            for ($i = 0; $i < $this->extra; $i++) { $extra .= '<TLD>suffix'.chr(97 + intdiv($i, 26)).chr(97 + $i % 26).'</TLD>'; }
            return $header.'<TLDList><TLD>com</TLD><TLD>org</TLD><TLD>co.uk</TLD>'.$extra.'</TLDList></interface-response>';  }
        if ($command === ReadCommand::TldInfo) {
            return $header.'<TLDs><TLD><TLD>'.$parameters['TLD'].'</TLD><Registration><Minimum>1</Minimum><Maximum>2</Maximum><Unit>year</Unit><DNSRequired>false</DNSRequired></Registration><ExtAttributes>false</ExtAttributes><Renewal><AutoRenewOnly>false</AutoRenewOnly></Renewal></TLD></TLDs></interface-response>';
        }
        if ($command === ReadCommand::Attributes) { return $header.'<ResponseCount>0</ResponseCount></interface-response>'; }
        $renew = $this->omit && $parameters['Years'] === 2 ? '' : 'ResellerPriceRenew1=8.0000';
        return "Command={$command->value}\nErrCount=0\nDone=true\nCount=1\nTLD1=com\nResellerPriceReg1=7.0000\nRegisterEnabled1=true\n{$renew}\nRenewEnabled1={$this->renewEnabled}\nResellerPriceTran1=9.0000\nTransferEnabled1=true\nResellerPriceRGP1=0.00\nRGPEnabled1=false\n";
    }
};
$afterFeed = null;
$authorize = static function ($command) use (&$afterFeed): void {
    if ($afterFeed && $command instanceof FeedObserved && DB::transactionLevel() === 0) {
        $callback = $afterFeed; $afterFeed = null; $callback();
    }
};
$writer = new Writer(new Projection($native), $clock, $authorize, static fn () => true);
$reader = new Paymenter\Extensions\Servers\Domains\Catalogue\Publication\OfferReader($clock, $authorize, static fn () => true);
$nsWire = new class implements DeadlineTransport {
    public int $calls = 0;
    public ?Closure $during = null;
    public function send(NsEnvironment $environment, NsContext $context, RegistrarRequest $request, string $apiKey): TransportResponse
    { throw new LogicException('Deadline required.'); }
    public function sendWithin(NsEnvironment $environment, NsContext $context, RegistrarRequest $request, string $apiKey, int $timeoutMs): TransportResponse
    {
        expect(DB::transactionLevel() === 0, 'NameSilo provider reads also happen outside locks'); $this->calls++;
        if ($this->during) { ($this->during)(); }
        return new TransportResponse(200, json_encode(['request' => ['operation' => 'getPrices', 'ip' => '192.0.2.1'],
            'reply' => ['code' => 300, 'detail' => 'synthetic', 'com' => ['registration' => '7.00', 'renew' => '8.00', 'transfer' => '9.00']]], JSON_THROW_ON_ERROR));
    }
};
$factory = static fn ($binding) => $binding->registrarKey === 'namesilo'
    ? new NsFeed(new NsDriver(new NsClient($binding, 'placeholder-key', $nsWire), clock: $clock))
    : new OfferFeed(new Driver(new ReadAdapter($binding, Account::where('server_id', $binding->serverId)->sole()->stable_identity, 'placeholder-key', $wire), ['com', 'org', 'co.uk']));
$allowance = 25;
$worker = new OfferWork($writer, $clock, new AccountReadBudget($clock, 25), $factory,
    static function () use (&$allowance): int { return $allowance; });
$worker->accountTurn($b->serverId);
same(0, count($wire->calls), 'Local-only work never schedules an account feed');
same(null, $worker->status($b)['due_at'], 'Local-only work has no feed deadline');
same(null, $worker->status($b)['succeeded_at'], 'Local-only work has no completed feed');
same('ready', $worker->status($b)['state'], 'Finished local-only work without a feed deadline is ready');
$worker->sync($b); $worker->sync($b);
same('queued', $worker->status($b)['state'], 'Repeated manual sync coalesces before work starts');
$worker->accountTurn($b->serverId);
same(5, count($wire->calls), 'One account feed uses five reads, including discovered unpriced suffixes');
$worker->accountTurn($b->serverId);
same(5, count($wire->calls), 'Warm account feed is reused without another read');
$worker->sync($b, RequestOrigin::Background); $worker->accountTurn($b->serverId);
same(5, count($wire->calls), 'Repeated background hints reuse a warm account feed');
$due = $worker->status($b)['due_at'];
same($worker->status($b)['succeeded_at'] + 86400, $due, 'A successful feed is next due 24 hours later');
$clock->time = $clock->time->setTimestamp($due); $worker->sync($b, RequestOrigin::Background); $worker->accountTurn($b->serverId);
same(10, count($wire->calls), 'The scheduled hint reads the account feed once it is due');
expect(Tld::where('server_id', $b->serverId)->where('tld', 'co.uk')->exists(), 'An unpriced discovered suffix is retained for cold search');
same(false, $reader->loadBatch([new Query($b, ['co.uk'], 'register')], Context::Public)[0][0]->decision->available,
    'Discovery alone cannot publish or select a suffix');
$renewal = static fn () => $reader->loadBatch([new Query($b, ['com'], 'renew', 2)], Context::Staff)[0][0]->observation();
same('16.0000', $renewal()->total, 'Initial two-year bracket is priced');
$wire->omit = true;
$clock->time = $clock->time->modify('+61 seconds'); $worker->sync($b); $worker->accountTurn($b->serverId);
same([true, '16.0000'], [$renewal()->enabled, $renewal()->total], 'An enabled term sent without its price keeps the saved cost');
// A failed read waits for its saved retry time.
$retry = static function () use ($worker, $wire, $clock, $b): void {
    $clock->time = $clock->time->setTimestamp($worker->status($b)['due_at']); $before = count($wire->calls); $worker->accountTurn($b->serverId);
    same(5, count($wire->calls) - $before, 'The feed is read again');
};
$wire->omit = false; $wire->renewEnabled = ''; $retry();
same([true, '16.0000'], [$renewal()->enabled, $renewal()->total], 'So does a term with a blank flag');
same('read_failed', $worker->status($b)['failure'] ?? null, 'A list without one readable price is a failed read that staff see');
$wire->renewEnabled = 'false'; $retry();
same(false, $renewal()->enabled, 'A flag that says off withdraws it');
$wire->renewEnabled = 'true';
// Sync after durable provider success must survive the rest of the active writer turn.
$clock->time = $clock->time->modify('+61 seconds'); $worker->sync($b);
$afterFeed = static function () use ($worker, $b, $clock): void {
    same($clock->now()->getTimestamp(), $worker->status($b)['succeeded_at'], 'The provider success is stored before the manual Sync');
    same('running', $worker->status($b)['state'], 'The completed feed still owns its worker claim');
    same(3, $worker->status($b)['remaining'], 'The provider success stores its buffer before per-offer writes');
    $worker->sync($b);
};
$before = count($wire->calls); $worker->accountTurn($b->serverId);
same(5, count($wire->calls) - $before, 'Sync after provider success does not start an overlapping feed');
$worker->accountTurn($b->serverId);
same(10, count($wire->calls) - $before, 'Sync after provider success runs one feed on the next turn');
$worker->accountTurn($b->serverId);
same(10, count($wire->calls) - $before, 'Sync after provider success is consumed once');

$factsBefore = count($wire->calls);
$worker->requestFacts($b, 'co.uk'); $worker->requestFacts($b, 'co.uk');
$worker->accountTurn($b->serverId);
same($factsBefore + 2, count($wire->calls), 'Concurrent cold requests coalesce to two Enom fact reads');
$worker->requestFacts($b, 'co.uk'); $worker->accountTurn($b->serverId);
same($factsBefore + 2, count($wire->calls), 'Warm independent facts are reused');
same('ready', $worker->status($b, 'co.uk')['state'], 'Lazy fact success is visible without granting sale authority');
// A buffered account feed must not delay a cold search until the whole account has drained.
$clock->time = $clock->time->modify('+1 minute'); $wire->extra = 30;
$worker->requestFacts($b, 'org'); $worker->sync($b);
$before = count($wire->calls); $worker->accountTurn($b->serverId);
same(5, count($wire->calls) - $before, 'A large account still has one fixed-size feed read group');
same(5, $worker->status($b)['remaining'], 'One account turn settles the three repeated endings and publishes 25 new ones');
$wire->during = static function ($command) use ($worker, $b): void {
    if ($command === ReadCommand::TldInfo) { $worker->sync($b); }
};
$before = count($wire->calls); $worker->accountTurn($b->serverId); $wire->during = null;
same(2, count($wire->calls) - $before, 'A pending feed batch cannot starve requested facts');
same(0, $worker->status($b)['remaining'], 'Saved feed observations drain without rereading prices');
$before = count($wire->calls); $worker->accountTurn($b->serverId);
same(5, count($wire->calls) - $before, 'Manual Sync during buffer drain starts one feed after the buffer empties');
$worker->accountTurn($b->serverId);
same(5, count($wire->calls) - $before, 'Manual Sync during buffer drain is consumed once');
// Slow saves: the turn stops while it can still save its checkpoint inside its 300-second lease.
$clock->time = $clock->time->modify('+61 seconds'); $worker->sync($b);
$slow = static function () use (&$slow, &$afterFeed, $clock): void { $clock->time = $clock->time->modify('+50 seconds'); $afterFeed = $slow; };
$afterFeed = $slow; same('worked', $worker->accountTurn($b->serverId), 'A slow turn ends before its lease does'); $afterFeed = null;
same(28, $worker->status($b)['remaining'], 'A slow turn saves the five endings it finished');
$worker->accountTurn($b->serverId); same(0, $worker->status($b)['remaining'], 'The next turn finishes the buffer');
// Failed cold reads do not erase known facts, and repeated search hints cannot reset backoff.
$worker->requestFacts($b, 'suffixaa'); $wire->fail = ReadCommand::TldInfo;
$before = count($wire->calls); $worker->accountTurn($b->serverId);
$failure = $worker->status($b, 'suffixaa');
same('retrying', $failure['state'], 'A failed cold read exposes its automatic retry status');
same($clock->now()->getTimestamp(), $failure['failed_at'], 'A failure has its own age');
expect(!isset($failure['succeeded_at']), 'Failed metadata does not invent a successful observation');
$worker->requestFacts($b, 'suffixaa'); $worker->accountTurn($b->serverId);
same($before + 1, count($wire->calls), 'Repeated cold requests respect failure backoff and stop after the first failed wire');
$wire->fail = null; $clock->time = $clock->time->modify('+121 seconds'); $worker->accountTurn($b->serverId);
$success = $worker->status($b, 'suffixaa');
same('ready', $success['state'], 'Automatic retry recovers without a staff step');
same($failure['failed_at'], $success['failed_at'], 'A success does not rewrite failure age');
same($clock->now()->getTimestamp(), $success['succeeded_at'], 'A success is dated separately');
same(false, Schema::hasColumn('domains_tlds', 'offer_facts_work'), 'Queue owns fact attempts; the offer stores only independently aged observations');

// Local rule fan-out shares the worker without consuming any provider allowance.
$read = static fn ($binding = null, $tld = 'com') => $reader->loadBatch([new Query($binding ?? $b, [$tld], 'register')], Context::Staff)[0][0]->decision;
$writer->apply(Edit::defaults($b, 'com', new Intent(defaultSell: true)), $read()->revision);
same('staff_stopped', $read()->reason, 'Explicit staff Off keeps automatic metadata discovery stopped during default changes');
$before = count($wire->calls); $worker->accountTurn($b->serverId); $worker->accountTurn($b->serverId);
expect($read()->reason !== 'publication_pending', 'Bounded local rotation clears publication fences');
same($before, count($wire->calls), 'Rule fan-out needs no registrar reads');

// Failed feeds retain independently aged facts and the last successful run.
$factBytes = Tld::where('server_id', $b->serverId)->where('tld', 'co.uk')->value('catalogue_facts');
$lastGood = $worker->status($b)['succeeded_at']; $clock->time = $clock->time->modify('+61 seconds');
$wire->fail = ReadCommand::RetailPricing; $worker->sync($b); $worker->accountTurn($b->serverId);
$feedFailure = $worker->status($b);
same('retrying', $feedFailure['state'], 'A feed failure exposes its automatic retry');
same($lastGood, $feedFailure['succeeded_at'], 'Feed failure retains the previous success timestamp');
same($clock->now()->getTimestamp() + 120, $feedFailure['due_at'], 'A feed failure stores its retry backoff');
$before = count($wire->calls); $worker->sync($b); $worker->accountTurn($b->serverId);
same($before, count($wire->calls), 'Manual Sync coalesces with a scheduled failure retry');
$wire->fail = null; $clock->time = $clock->time->modify('+121 seconds'); $worker->accountTurn($b->serverId); $worker->accountTurn($b->serverId);
same($feedFailure['failed_at'], $worker->status($b)['failed_at'], 'Feed recovery preserves failure age');
same($factBytes, Tld::where('server_id', $b->serverId)->where('tld', 'co.uk')->value('catalogue_facts'), 'Feed retries never refresh metadata age');

// Our allowance refuses unsent work while another account can use its own smaller group.
$clock->time = $clock->time->modify('+61 seconds'); $allowance = 0; $before = count($wire->calls);
$tried = $worker->status($b)['tried_at']; $worker->sync($b); $worker->accountTurn($b->serverId);
same($before, count($wire->calls), 'No physical read starts without whole-group daily headroom');
same($tried, $worker->status($b)['tried_at'], 'Unsent capacity deferral does not invent an attempt');
same($clock->now()->getTimestamp() + 120, $worker->status($b)['due_at'], 'Unsent capacity deferral stores its short retry');
$allowance = 1; $worker->sync($n); $worker->accountTurn($n->serverId);
same(1, $nsWire->calls, 'NameSilo can read while Enom waits');
$worker->requestFacts($n, 'com'); $worker->accountTurn($b->serverId); $worker->accountTurn($n->serverId);
same(1, $nsWire->calls, 'Fresh NameSilo facts never create a per-TLD price read');
$siloStatus = $worker->status($n, 'com');
same('ready', $siloStatus['state'], 'NameSilo facts are ready from the account feed');
expect(!isset($siloStatus['tried_at']) && !isset($siloStatus['succeeded_at']) && !isset($siloStatus['failed_at']), 'Price facts require no separate request');
$worker->requestFacts($n, 'com');
$allowance = 25; $clock->time = $clock->time->modify('+121 seconds'); $worker->accountTurn($b->serverId); $worker->accountTurn($n->serverId); $worker->accountTurn($b->serverId); $worker->accountTurn($n->serverId);
same($before + 5, count($wire->calls), 'Deferred unsent work resumes with one feed, without a new staff action');
same($siloStatus, $worker->status($n, 'com'), 'Repeated hints leave current facts alone');

// Success age expires independently. Only lazily requested suffixes get cold reads.
$clock->time = $clock->time->modify('+31 days');
$costBytes = DB::table('domains_prices')->where('server_id', $b->serverId)->where('tld', 'com')->orderBy('id')->get()->toJson();
$before = count($wire->calls); $worker->accountTurn($b->serverId); $worker->accountTurn($n->serverId);
same(2, count($wire->calls) - $before, 'Expired requested facts use two reads before the next due account feed');
same('ready', $worker->status($n, 'com')['state'], 'Expired NameSilo facts refresh from the account list');
same($costBytes, DB::table('domains_prices')->where('server_id', $b->serverId)->where('tld', 'com')->orderBy('id')->get()->toJson(), 'Fact renewal cannot freshen costs');
$worker->accountTurn($b->serverId); $worker->accountTurn($n->serverId); $worker->accountTurn($b->serverId); $worker->accountTurn($n->serverId); $worker->accountTurn($b->serverId); $worker->accountTurn($n->serverId);
$before = count($wire->calls); $worker->accountTurn($b->serverId); $worker->accountTurn($n->serverId);
same($before, count($wire->calls), 'Unrequested discovered suffixes do not trigger a metadata sweep');

// Manual Sync during facts-only work must survive a warm account feed's active claim.
expect($worker->status($b)['due_at'] > $clock->now()->getTimestamp(), 'The account feed is warm before the facts-only turn');
$worker->requestFacts($b, 'suffixac');
$wire->during = static function ($command) use ($worker, $b): void {
    if ($command === ReadCommand::TldInfo) { $worker->sync($b); }
};
$before = count($wire->calls); $worker->accountTurn($b->serverId); $worker->accountTurn($n->serverId); $wire->during = null;
same(2, count($wire->calls) - $before, 'Manual Sync during facts reads waits for the next account turn');
$before = count($wire->calls); $worker->accountTurn($b->serverId); $worker->accountTurn($n->serverId);
same(5, count($wire->calls) - $before, 'Manual Sync made during facts-only work runs one feed group afterward');
$worker->accountTurn($b->serverId); $worker->accountTurn($n->serverId);
same(5, count($wire->calls) - $before, 'The retained manual Sync is consumed by exactly one feed group');

// Simulate process loss after a durable feed buffer, then reconstruct the worker.
$clock->time = $clock->time->modify('+61 seconds'); $wire->extra = 90;
$q = DB::table('domains_accounts')->where('server_id', $b->serverId);
$afterFeed = static function () use ($q, &$checkpoint): void { $checkpoint = (clone $q)->value('offer_work'); };
$worker->sync($b); $worker->accountTurn($b->serverId); $worker->accountTurn($n->serverId);
same(35, $worker->status($b)['remaining'], 'A large feed saves the work beyond its bounded turn');
$q->update(['offer_work' => $checkpoint]); // Process died after Writer commits but before the checkpoint save.
$published = static fn (): array => [...DB::table('domains_tlds')->orderBy('id')->get(), ...DB::table('domains_events')->orderBy('id')->get()];
$beforeReplay = $published();
$q->update(['offer_claim' => str_repeat('a', 32), 'offer_lease' => $clock->now()->getTimestamp() + 300]);
$before = count($wire->calls); $worker->accountTurn($b->serverId); $worker->accountTurn($n->serverId);
same(93, $worker->status($b)['remaining'], 'An unexpired crashed claim is not stolen');
$clock->time = $clock->time->modify('+301 seconds');
$worker = new OfferWork($writer, $clock, new AccountReadBudget($clock, 25), $factory,
    static function () use (&$allowance): int { return $allowance; });
$worker->accountTurn($b->serverId); $worker->accountTurn($n->serverId); same(10, $worker->status($b)['remaining'], 'Restart passes the endings already published and publishes the next 25');
same([], array_udiff($beforeReplay, $published(), static fn ($x, $y) => json_encode($x) <=> json_encode($y)), 'Replaying committed observations preserves revisions and audit');
$worker->accountTurn($b->serverId); $worker->accountTurn($n->serverId); same(0, $worker->status($b)['remaining'], 'The restarted worker finishes its durable buffer');
$history = array_count_values(array_column(array_map(static fn ($e) => json_decode(Illuminate\Support\Facades\Crypt::decryptString($e->details), true),
    DB::table('domains_events')->where('subject_id', $b->serverId)->where('kind', 'catalogue_sync')->get()->all()), 'tld'));
same(array_fill(0, 60, 1), array_map(static fn (int $i) => $history['suffix'.chr(97 + intdiv($i, 26)).chr(97 + $i % 26)] ?? 0, range(30, 89)), 'An interrupted feed publishes each new ending exactly once');
same($before, count($wire->calls), 'Crash recovery does not repeat a completed provider feed');

// A cold hint arriving while a feed reads outside locks must survive the worker's later save.
$clock->time = $clock->time->modify('+61 seconds'); $worker->sync($b);
$wire->during = static function () use ($worker, $b): void { $worker->requestFacts($b, 'suffixab'); $worker->sync($b); };
$before = count($wire->calls); $worker->accountTurn($b->serverId); $worker->accountTurn($n->serverId); $wire->during = null;
same(5, count($wire->calls) - $before, 'In-flight hints and manual sync do not start overlapping feeds');
$worker->accountTurn($b->serverId); $worker->accountTurn($n->serverId); $worker->accountTurn($b->serverId); $worker->accountTurn($n->serverId);
same('ready', $worker->status($b, 'suffixab')['state'], 'A cold hint made during provider reads survives buffered-work saves');

// A changed hint for the entry being read must not be overwritten by the old read's completion.
$worker->requestFacts($b, 'suffixba');
$wire->during = static function ($command) use ($q): void {
    if ($command !== ReadCommand::TldInfo) { return; }
    $work = OfferState::decode((clone $q)->value('offer_work'));
    $work['facts']['suffixba']['authority'] = 'changed-authority';
    $q->update(['offer_work' => OfferState::json($work)]);
};
$worker->accountTurn($b->serverId); $worker->accountTurn($n->serverId); $wire->during = null;
$retainedHint = $worker->status($b, 'suffixba')['authority']; $worker->accountTurn($b->serverId);

// A later queue generation or an account rebind during reads exposes no new observations.
$wire->extra = 91;
expect(!Tld::where('server_id', $b->serverId)->where('tld', 'suffixdm')->exists(), 'The superseded feed fixture includes a new suffix');
$clock->time = $clock->time->modify('+61 seconds'); $worker->sync($b);
$oldRevision = $read()->revision; $lastGood = $worker->status($b)['succeeded_at'];
$wire->during = static function ($command) use ($q): void { if ($command === ReadCommand::Tlds) { $q->update(['offer_claim' => str_repeat('b', 32)]); } };
commerceReject(static fn () => $worker->accountTurn($b->serverId)); $wire->during = null; $wire->extra = 150;
same(false, Tld::where('server_id', $b->serverId)->where('tld', 'suffixdm')->exists(), 'Superseded feed cannot insert a newly discovered suffix');
expect($oldRevision->matches($read()->revision), 'Superseded feed cannot apply or publish observations');
same($lastGood, $worker->status($b)['succeeded_at'], 'Superseded feed cannot acknowledge success');
same(str_repeat('b',32), (clone $q)->value('offer_claim'), 'A stale worker cannot release its replacement claim');
$q->update(['offer_claim' => null, 'offer_lease' => 0]);
$worker->sync($b);
$wire->during = static function ($command) use ($b): void {
    if ($command === ReadCommand::Tlds) { DB::table('domains_accounts')->where('server_id', $b->serverId)->update(['account_fingerprint' => str_repeat('0', 64)]); }
};
commerceReject(static fn () => $worker->accountTurn($b->serverId)); $wire->during = null;
DB::table('domains_accounts')->where('server_id', $b->serverId)->update(['account_fingerprint' => $b->fingerprint]);
expect($oldRevision->matches($read()->revision), 'Rebinding during reads cannot save observations to the former account');
$q->update(['offer_claim' => null, 'offer_lease' => 0]);

// The queue fence is also checked under writer locks, including new unpriced discovery.
$guarded = $writer->withGuard(static function (): void {
    expect(DB::transactionLevel() > 0, 'Queue guard is rechecked in the writer transaction');
    throw new DomainException('Synthetic superseded writer.');
});
commerceReject(static fn () => $guarded->apply(new FeedObserved($b, 'freshsuffix', []), $read($b, 'freshsuffix')->revision));
same(false, Tld::where('server_id', $b->serverId)->where('tld', 'freshsuffix')->exists(), 'Late generation refusal rolls back discovery too');

// A credential rotation invalidates a durable buffer even though the verified account identity is unchanged.
$q->update(['offer_work' => '{}', 'offer_claim' => null, 'offer_lease' => 0]);
$clock->time = $clock->time->modify('+301 seconds'); $credential = 'synthetic-revision-one';
$credentialPort = static function () use (&$credential): string { return $credential; };
$worker = new OfferWork($writer, $clock, new AccountReadBudget($clock, 25), $factory, static fn () => 25, $credentialPort);
$worker->sync($b); $worker->accountTurn($b->serverId); $worker->accountTurn($n->serverId);
same(35, $worker->status($b)['remaining'], 'The first credential revision owns a durable feed buffer');
$credential = 'synthetic-revision-two'; $clock->time = $clock->time->modify('+61 seconds');
$before = count($wire->calls); $worker->accountTurn($b->serverId); $worker->accountTurn($n->serverId);
same(5, count($wire->calls) - $before, 'Rotation discards the old buffer and fetches current account evidence before publishing more offers');
same(10, $worker->status($b)['remaining'], 'The replacement feed has its own complete bounded buffer');
$worker->accountTurn($b->serverId);
$worker->accountTurn($b->serverId);
same(0, $worker->status($b)['remaining'], 'The replacement buffer drains');
$clock->time = $clock->time->modify('+61 seconds'); $worker->sync($b);
$oldRevision = $read()->revision; $lastGood = $worker->status($b)['succeeded_at'];
$wire->during = static function ($command) use (&$credential): void {
    if ($command === ReadCommand::Tlds) { $credential = 'synthetic-revision-three'; }
};
commerceReject(static fn () => $worker->accountTurn($b->serverId)); $wire->during = null;
expect($oldRevision->matches($read()->revision), 'Rotation during the last wire read cannot publish or acknowledge the old credential evidence');
same($lastGood, $worker->status($b)['succeeded_at'], 'A credential-superseded feed cannot acknowledge success');
$clock->time = $clock->time->modify('+301 seconds'); $before = count($wire->calls);
$worker->accountTurn($b->serverId); $worker->accountTurn($n->serverId);
same(5, count($wire->calls) - $before, 'A later worker recovers an expired superseded claim with a fresh credential-bound feed');

// Production caller: a selected sold row with expired/unknown facts schedules its own metadata refresh.
$q->update(['offer_work' => json_encode(['credential_revision' => $credential]), 'offer_claim' => null, 'offer_lease' => 0]);
DB::table('domains_tlds')->where('server_id', $b->serverId)->where('tld', 'com')->update(['catalogue_facts' => null, 'catalogue_intent' => json_encode(['sell' => true])]);
DB::table('domains_runtime_turns')->where('producer', 'publication')->delete(); // The rotation starts over at .com.
$clock->time = $clock->time->modify('+301 seconds'); $before = count($wire->calls);
$worker->accountTurn($b->serverId); $worker->accountTurn($n->serverId); $worker->accountTurn($b->serverId); $worker->accountTurn($n->serverId);
same('ready', $worker->status($b, 'com')['state'], 'Sold set automatically requests unknown metadata');
same(2, count($wire->calls) - $before, 'Sold-set warming uses two metadata reads and no full-list sweep');

// Damage the first ending after the worker checks the sold set, just before its buffered cost write.
same(true, $read()->available, 'The affected offer starts with accepted facts and current prices');
$clock->time = $clock->time->modify('+61 seconds');
$com = DB::table('domains_tlds')->where('server_id', $b->serverId)->where('tld', 'com');
$damaged = OfferState::decode($com->value('catalogue_facts'));
$damaged['observedAt'] = 'invalid observation time';
$afterFeed = static fn () => $com->update(['catalogue_facts' => OfferState::json($damaged)]);
$pending = [];
foreach (['com' => '8.0000', 'org' => '9.0000'] as $ending => $total) {
    $cost = new Cost('register', 1, true, $total, CostUnit::TermTotal, 'enom_bulk_bucket_1',
        $clock->now(), $clock->now()->modify('+1 day'));
    $pending[] = ['tld' => $ending, 'costs' => [OfferState::encodeCost($cost)]];
}
$work = OfferState::decode((clone $q)->value('offer_work'));
$q->update(['offer_work' => OfferState::json([...$work, 'pending' => $pending])]);
$before = count($wire->calls);
same('worked', $worker->accountTurn($b->serverId), 'Unreadable facts cannot fail a buffered price turn');
same(0, $worker->status($b)['remaining'], 'The feed drains past the damaged ending to its sibling');
$costs = OfferState::query('domains_prices')->where('server_id', $b->serverId)->where('action', 'register')
    ->where('term', 1)->whereIn('tld', ['com', 'org'])->get()->keyBy('tld');
same(['8.0000', '9.0000'], [OfferState::savedCost($costs['com'])->total, OfferState::savedCost($costs['org'])->total],
    'Both endings commit their observed costs');
same($before, count($wire->calls), 'Draining prices does not fetch or fabricate facts');
same('unknown_facts', $read()->reason, 'Cost publication keeps the affected offer unavailable without current facts');
$expected = $read()->revision;
$locked = DB::transaction(static fn () => $reader->loadBatch([new Query($b, ['com'], 'register', expected: ['com' => $expected])], Context::Locked)[0][0]->decision);
same(false, $locked->available, 'A current price and revision cannot authorize checkout without facts');
$worker->requestSoldFacts($b, 'com');
$worker->accountTurn($b->serverId);
same($before + 2, count($wire->calls), 'The sold-set hint brings the ordinary facts refresh forward');
same('ready', $worker->status($b, 'com')['state'], 'The worker saves fresh accepted facts');
same(true, $read()->available, 'Fresh facts reopen the offer using the committed prices');

$clock->time = $clock->time->modify('+31 days'); $before = count($wire->calls);
$worker->accountTurn($b->serverId); $worker->accountTurn($n->serverId); $worker->accountTurn($b->serverId); $worker->accountTurn($n->serverId); $worker->accountTurn($b->serverId); $worker->accountTurn($n->serverId); $worker->accountTurn($b->serverId); $worker->accountTurn($n->serverId);
same(2, count($wire->calls) - $before, 'Sold-set facts expire independently and refresh automatically');

// A local sold-set hint can promote TEST facts while the worker still holds an older copy.
DB::table('domains_tlds')->where('server_id',$n->serverId)->where('tld','com')->update(['catalogue_intent'=>json_encode(['sell'=>true]),'catalogue_facts'=>null]);
DB::table('domains_sales_policies')->where('tld','com')->update(['server_id'=>$n->serverId,'registrar_key'=>$n->registrarKey,'account_fingerprint'=>$n->fingerprint,'register_enabled'=>true]);
$future=$clock->now()->getTimestamp()+86400;
DB::table('domains_accounts')->where('server_id',$n->serverId)->update(['offer_work'=>json_encode(['credential_revision'=>$credential,'facts'=>['com'=>['sold_only'=>true,'due_at'=>$future]]]),'offer_claim'=>null,'offer_lease'=>0]);
$nsBefore=$nsWire->calls;
$worker->accountTurn($n->serverId);
same($nsBefore+1,$nsWire->calls,'Republication promotes a missing observation for immediate refresh');
same('ready',$worker->status($n,'com')['state'],'A cold NameSilo refresh uses getPrices');
$oldDeadline=$worker->status($n,'com')['due_at'];
$clock->time=$clock->time->modify('+61 seconds');
$worker->sync($n);$worker->accountTurn($n->serverId);
expect($worker->status($n,'com')['due_at']>$oldDeadline,'Price sync postpones a redundant per-ending request');
$fresh=new \Paymenter\Extensions\Servers\Domains\Catalogue\Facts(['register'=>[1],'renew'=>[1],'transfer'=>[1]],[],true,false,false,'synthetic',$clock->now(),$clock->now()->modify('+1 day'));
DB::table('domains_tlds')->where('server_id',$n->serverId)->where('tld','com')->update(['catalogue_facts'=>\Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::encodeFacts($fresh)]);
DB::table('domains_accounts')->where('server_id',$n->serverId)->update(['offer_work'=>'{}','offer_claim'=>null,'offer_lease'=>0]);
$worker->requestFacts($n,'com');
same($fresh->freshUntil->getTimestamp(),$worker->status($n,'com')['due_at'],'A first hint for fresh TEST facts waits for their expiry');
// Republication creates the entry after the claim; a second hint promotes it while the feed reads.
DB::table('domains_accounts')->where('server_id',$n->serverId)->update(['offer_work'=>'{}','offer_claim'=>null,'offer_lease'=>0]);
// The feed read turns a callback failure into a provider failure, so record the deadline here and assert it after the turn.
$observedDue=null;
$nsWire->during=static function()use($worker,$n,&$observedDue):void{
    $observedDue=$worker->status($n,'com')['due_at'];
    DB::table('domains_tlds')->where('server_id',$n->serverId)->where('tld','com')->update(['catalogue_facts'=>null]);
    $worker->requestFacts($n,'com');
};
$nsBefore=$nsWire->calls;$worker->accountTurn($n->serverId);$nsWire->during=null;
same($fresh->freshUntil->getTimestamp(),$observedDue,'Republication queued the fresh facts after the claim');
same($nsBefore+1,$nsWire->calls,'The turn reads the feed after republication');
same($clock->now()->getTimestamp(),$worker->status($n,'com')['due_at'],'Worker save keeps a promotion made after it refreshed the facts');
// Shared account turns also revalidate the active catalogue generation.
$generation = CatalogueActivation::generation();
$guard = static function () use ($generation): void {
    if (DB::transactionLevel() > 0) { CatalogueActivation::active($generation); }
    elseif (CatalogueActivation::generation() !== $generation) { throw new DomainException('Synthetic generation changed.'); }
};
$writer = new Writer(new Projection($native), $clock, static function (): void {}, static fn () => false, current: $guard);
$worker = new OfferWork($writer, $clock, new AccountReadBudget($clock, 25, 25), $factory,
    static fn () => 25, $credentialPort, $generation, $guard);
$worker->sync($b);
$clock->time = $clock->time->modify('+301 seconds'); $wire->extra = 210;
$before = count($wire->calls);
same('worked', $worker->accountTurn($b->serverId), 'Shared scheduler executes one account turn');
same(5, count($wire->calls) - $before, 'New generation discards the former feed buffer');
same(37, $worker->status($b)['remaining'], 'Shared account turn publishes the two edited endings and 23 of the 60 new ones');
$restarted = new OfferWork($writer, $clock, new AccountReadBudget($clock, 25, 25), $factory,
    static fn () => 25, $credentialPort, $generation, $guard);
same('worked', $restarted->accountTurn($b->serverId), 'A reconstructed shared worker resumes its buffer');
same(12, $restarted->status($b)['remaining'], 'Restart drains one bounded batch');
same(5, count($wire->calls) - $before, 'Restart does not repeat physical feed reads');
$restarted->accountTurn($b->serverId);
$clock->time = $clock->time->modify('+61 seconds'); $worker->sync($b);
$lastGood = $worker->status($b)['succeeded_at'];
$physical = count($wire->calls);
$wire->during = static function ($command): void { if ($command === ReadCommand::RetailPricing) { advanceOfferGeneration(); } };
commerceReject(static fn () => $worker->accountTurn($b->serverId)); $wire->during = null;
same($physical + 1, count($wire->calls), 'Generation change stops the remaining physical feed group reads');
$row = DB::table('domains_accounts')->where('server_id', $b->serverId)->first();
same($lastGood, $row->offer_feed_succeeded_at, 'Superseded feed cannot acknowledge success');
same(null, $row->offer_claim, 'Stale completion releases only its own claim');
commerceReject(static fn () => $worker->sync($b), 'An obsolete generation cannot enqueue');
commerceReject(static fn () => $worker->status($b), 'Stale status cannot claim ready');
same('changed-authority', $retainedHint, 'A processed entry retains a changed hint');
$nativeSuccessful = true;
echo "Shared offer account generation checks passed.\n";
