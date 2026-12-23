<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/acquisition-evidence-fixture.php';
require __DIR__.'/Support/namesilo-no-id-registered.php';
use Illuminate\Support\Facades\{Cache, DB};
use Paymenter\Extensions\Servers\Domains\Data\{
    Action, Disposition, Query, RenewalStatus, RequestBudget, RequestContext, RequestOrigin, ResultReason, SendState,
};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, AccountReadBudget};
use Paymenter\Extensions\Servers\Domains\Holding\Identity\{HoldingAnchor, HoldingLocks};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\DomainObservation;
use Paymenter\Extensions\Servers\Domains\Renewal\{RenewalCode, RenewalRequest};
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAuthority;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalAcceptance;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAdmission;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\{DomainStateInputs, DomainStates};
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts;
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;
use Paymenter\Extensions\Servers\Domains\Storefront\Search\Rdap;
// Ordinary admission uses the completed nonpremium purchase, never a fabricated provider domain ID.
$renewBindings = new AccountBindings($registry);
$admission = new RenewalAdmission(
    new RenewalAuthority($renewBindings, $clock,offers: $GLOBALS['caps']??null), $renewBindings,
    new RenewalAcceptance($binding, true, true, 25, true), $clock);
$holding = $result->domain->fresh();
$request = static fn (?string $id = null) => new RenewalRequest($holding->id,
    $holding->authority_generation, $holding->confirmed_revision, '2027-10-18', $id);
$check = static function () use ($wire, $admission, $request) {
    Cache::flush(); $wire->commands = []; return $admission->check($request());
};
(require __DIR__.'/Support/renewal-acceptance.php')($fixturePorts, $fixtureClock, $binding, $check,
    static fn () => $admission->refresh($request()), static fn () => $wire->commands,
    static function (Closure $hook) use ($wire) { $wire->during = $hook; });
$decision = $check();
same(RenewalCode::Admitted, $decision->code, 'Completed nonpremium NameSilo holder admits ordinary renewal');
same(RenewalStatus::Ordinary, $decision->status, 'Only ordinary NameSilo state admitted');
same('8.95', $decision->cost?->amount, 'Exact annual account renewal cost retained');
same(['getDomainInfo', 'getPrices', 'getDomainInfo', 'getAccountBalance'], $wire->commands, 'Four bounded named reads, no writes');
same(null, $holding->provider_domain_id, 'Absent provider-domain ID is never fabricated');
$wire->price = '99.00'; $decision = $check();
same(RenewalCode::Admitted, $decision->code, 'Below-cost NameSilo renewal remains admitted');
same('below_cost', $decision->staffAlert, 'Below-cost NameSilo renewal only alerts staff'); $wire->price = '8.95';
$raw = $result->fresh();
same(false, $raw->acquisitionAttempt()?->registrationAdmission()['premium'], 'Sealed registration retains explicit nonpremium admission');
$before = serialize(DB::table('invoices')->get());
$ops = serialize(DB::table('domains_operations')->get());
$check();
same($before, serialize(DB::table('invoices')->get()), 'No NameSilo invoice mutation');
same($ops, serialize(DB::table('domains_operations')->get()), 'No NameSilo operation mutation');
same(null, $holding->service->fresh()->expires_at, 'Native expiry remains null');
// Each independent calendar case retains current protocol facts; in-read boundary hooks only advance time.
$renewalAt=static function(DateTimeImmutable $at,bool $publish=false)use($clock,$ports):void {
    $clock->instant=$at;activeCommerceFacts($at,$at->modify('+2 days'),$publish?$ports:null);
};
$renewalAt(new DateTimeImmutable('2027-10-16T12:00:00Z'),true);
same(RenewalCode::Admitted, $check()->code, 'Exactly two UTC calendar days admits');
foreach (['2027-10-17', '2027-10-18', '2027-10-19'] as $day) {
    $renewalAt(new DateTimeImmutable($day.'T12:00:00Z'));
    same(RenewalCode::State, $check()->code, 'One day/today/past stays unknown');
    same(['getDomainInfo'], $wire->commands, 'Unsafe date stops before quotes');
}
$renewalAt(new DateTimeImmutable('2027-10-17T00:30:00+14:00'));
same(RenewalCode::Admitted, $check()->code, 'UTC date controls margin across positive offset');
$renewalAt(new DateTimeImmutable('2027-10-16T23:30:00-02:00'));
same(RenewalCode::State, $check()->code, 'UTC date controls margin across negative offset');
$renewalAt(new DateTimeImmutable('2027-10-16T23:59:59Z'));
$decision = $check();
same('2027-10-17T00:00:00+00:00', $decision->validUntil?->format(DATE_ATOM), 'Validity stops when UTC margin ceases');
$wire->during = static function ($command) use ($clock) { $clock->instant = new DateTimeImmutable('2027-10-17T00:00:01Z'); };
same(RenewalCode::State, $check()->code, 'Date boundary during initial read refuses');
$renewalAt(new DateTimeImmutable('2027-10-16T23:59:59Z'));
$wire->during = static function () use ($wire, $clock) {
    $wire->during = static fn () => $clock->instant = new DateTimeImmutable('2027-10-17T00:00:01Z');
};
same(RenewalCode::State, $check()->code, 'Date boundary during quote remains unknown');
$renewalAt(new DateTimeImmutable('2027-10-16T23:59:59Z'));
$wire->during = static function () use ($wire, $clock) {
    $wire->during = static function () use ($wire, $clock) {
        $wire->during = static fn () => $clock->instant = new DateTimeImmutable('2027-10-17T00:00:01Z');
    };
};
same(RenewalCode::Changed, $check()->code, 'Date boundary during final reads refuses expired margin');
$renewalAt(new DateTimeImmutable('2026-10-18T12:15:01Z'));
foreach (['Unknown', 'active', 'Active ', 'Expired', 'Redemption', ''] as $status) {
    $wire->status = $status;
    same(RenewalCode::State, $check()->code, 'Unaccepted status stays unknown');
}
$wire->status = 'Active';
foreach (['expires', 'status'] as $field) {
    $wire->omit = [$field];
    same(RenewalCode::Reads, $check()->code, 'A reply missing its expiry or status is not an answer');
}
$wire->omit = [];
foreach (['2027-02-30', '', '2027-10-18T00:00:00Z'] as $expiry) {
    $wire->expiry = $expiry;
    same(RenewalCode::State, $check()->code, 'Malformed/non-date expiry refuses');
}
$wire->expiry = '2027-10-18'; $wire->quote = false;
same(RenewalCode::State, $check()->code, 'Missing exact suffix quote stays unknown');
$wire->quote = true;
foreach (['getDomainInfo', 'getPrices', 'getAccountBalance'] as $command) {
    $wire->codes = [$command => 110];
    same(RenewalCode::Reads, $check()->code, 'A refused key says nothing about the domain, its price or the funds: '.$command);
}
$wire->codes = ['getDomainInfo' => 200];
same(RenewalCode::State, $check()->code, 'NameSilo saying the domain is not in the account still stops');
$wire->codes = [];
$wire->auto = 'Yes';
same(RenewalCode::AutoRenew, $check()->code, 'NameSilo auto-renew on refuses');
$wire->auto = 'No'; $wire->balance = '8.94';
same(RenewalCode::Balance, $check()->code, 'Insufficient NameSilo balance refuses');
$wire->balance = '8.95';
same(RenewalCode::Admitted, $check()->code, 'Exact NameSilo balance admits');
// Privileged fixture edits exercise absence and contradictions; ordinary evidence edits are refused above.
$originalAdmission = $result->fresh()->acquisitionAttempt()->registrationAdmission();
foreach ([null, ['premium' => true], ['premium' => null], ['name' => 'another-placeholder.com'], ['years' => 2], ['cost' => ['amount' => '1.00', 'currency' => 'USD']]] as $change) {
    $restore = changeAcquisitionEvidence($result, 'admission', static function (array $facts) use ($change): array {
        if ($change === null) { unset($facts['registration_admission']); }
        else { $facts['registration_admission'] = array_replace($facts['registration_admission'], $change); }
        return $facts;
    });
    try {
        same(RenewalCode::Cost, $check()->code, 'Missing/contradictory local nonpremium proof refuses');
    } finally { $restore(); }
}
$saved = $result->fresh()->getRawOriginal('cost');
foreach (['500.00', '8.94', '8.950000'] as $amount) {
    $cost = $result->fresh()->cost;
    $cost['actual']['amount'] = $amount;
    $restore = changeAcquisitionEvidence($result, 'settlement', static function (array $facts) use ($cost): array {
        $facts['reconciliation']['charge'] = $cost['actual'];
        return $facts;
    });
    try {
        $result->fresh()->forceFill(['cost' => $cost])->saveQuietly();
        same($amount === '8.950000' ? RenewalCode::Admitted : RenewalCode::Cost, $check()->code, 'Actual charge must equal nonpremium authorization after decimal normalization');
    } finally {
        $restore();
        DB::table('domains_operations')->where('id', $result->id)->update(['cost' => $saved]);
    }
}
Cache::flush();
same(RenewalCode::Anchor, $admission->check($request('fabricated'))->code, 'No-ID request cannot fabricate a domain ID');
$reader = $renewBindings->reader($binding->serverId);
$ctx = static fn (int $budget) => new RequestContext($binding, RequestOrigin::Background, $clock->now()->modify('+30 seconds'), new RequestBudget($budget), $clock);
$query = new Query($holding->domain, Action::Renew, 1);
foreach ([0, 1] as $budget) {
    $assessment = $reader->renewalAssessment($query, $ctx($budget));
    same(Disposition::Unknown, $assessment->disposition, 'Exhausted read budget remains unknown');
    same(ResultReason::Unresolved, $assessment->reason, 'Exhausted subread budget preserves transient uncertainty');
    same(SendState::PossiblySent, $assessment->sendState, 'Exhausted subread never claims a confirmed provider response');
}
$assessment = $reader->renewalAssessment($query, $ctx(2));
same(null, $assessment->evidence()->premium, 'Provider never fabricates nonpremium evidence');
$wire->during = static fn () => DB::table('domains_domains')->where('id', $holding->id)->update(['confirmed_revision' => 2]);
same(RenewalCode::Anchor, $check()->code, 'Changed NameSilo authority during reads refuses');
// Past its expiry, the scheduled sweep asks the registry once a day. NameSilo itself never says redemption.
DB::table('domains_domains')->where('id', $holding->id)->update(['confirmed_revision' => 1]);
(new \Paymenter\Extensions\Servers\Domains\Installation\Installation)->install();
app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class, $clock);
$registry = null; $asked = 0;
$answer = static function (string $url) use (&$registry, &$asked, $holding): array {
    if (str_contains($url, '/dns.json')) { return ['status' => 200, 'body' => json_encode(['services' => [[['com'], ['https://rdap.example.com/']]]])]; }
    $asked++; if ($registry === null) { throw new RuntimeException('Synthetic registry outage'); }
    return ['status' => 200, 'body' => json_encode(['objectClassName' => 'domain', 'ldhName' => $holding->domain, 'status' => $registry, 'events' => [
        ['eventAction' => 'registration', 'eventDate' => '2026-10-18T00:00:00Z'], ['eventAction' => 'expiration', 'eventDate' => '2028-10-18T00:00:00Z']]])];
};
app()->bind(Rdap::class, static fn () => new Rdap($answer));
$sweep = static function (string $day, ?array $status) use ($clock, $holding, &$registry, &$asked): array {
    $clock->instant = new DateTimeImmutable($day.'T12:00:00Z'); $registry = $status; $before = $asked;
    foreach ([1, 2] as $turn) {
        fixtureScan('domain', (int) $holding->server_id, $holding->id - 1);
        (new RuntimeWork($clock, app(RuntimePorts::class)))->tick(); $clock->instant = $clock->now()->modify('+61 seconds');
    }
    $d = $holding->fresh();
    return [$asked - $before, DomainStates::project($d, DomainStateInputs::load([$d->id => $d], [$d->service_id => $d->service]), $clock->now())->status[0], DomainDecisions::status($d)['key']];
};
same([0, 'active', 'active'], $sweep('2027-10-17', ['redemption period']), 'Before its expiry the registry is not asked');
same([1, 'expired', 'expired'], $sweep('2027-11-20', ['auto renew period']), 'A clean registry answer leaves an expired domain renewable, with one read a day');
same([1, 'redemption', 'redemption'], $sweep('2027-11-21', ['redemption period']), 'Redemption at the registry shows to the customer and staff');
same([1, 'redemption', 'redemption'], $sweep('2027-11-22', null), 'An unreachable registry keeps the last answer and is not asked again that day');
same([1, 'redemption', 'redemption'], $sweep('2027-12-22', ['pending delete']), 'Pending delete stays in redemption');
same([1, 'expired', 'expired'], $sweep('2027-12-23', ['active']), 'The registry listing neither state ends it');
same([1, 'expired', 'expired'], $sweep('2027-12-24', null), 'An unreachable registry never starts redemption');
// Staff restored it at NameSilo: sync shows the later date, and once they confirm it the registry is not asked again.
require_once __DIR__.'/Support/staff-panel.php'; app()->instance(AccountBindings::class, $renewBindings);
$wire->expiry = '2028-10-18'; (new DomainObservation($renewBindings, $clock, new AccountReadBudget($clock)))->run($holding->id);
same(null, restoreRefusal($holding, staffUser(['admin.domains.view', 'admin.domains.manage', 'admin.domains.holdings.restored']), $clock), 'Staff confirm a NameSilo restore');
same(['2028-10-18', 2], [$holding->fresh()->provider_expires_at->format('Y-m-d'), $holding->fresh()->confirmed_revision], 'The confirmed date follows NameSilo');
same('completed_operation', DB::transaction(fn () => HoldingAnchor::resolve(HoldingLocks::take($holding)))->kind, 'The restored holding can be billed');
same([0, 'active', 'active'], $sweep('2027-12-25', ['redemption period']), 'A restored domain is active');
echo "Native NameSilo no-ID completion and ordinary renewal admission passed\n"; $nativeSuccessful = true;
