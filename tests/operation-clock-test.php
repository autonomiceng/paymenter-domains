<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
$fixtureEnding = 'example.com';
$fixtureReadyRegistration = true;
require __DIR__.'/Support/operation-fixture.php';
require_once __DIR__.'/Support/reserved-fixtures.php';
$createOperation = $new;
$new = static function (string $name, bool $paid = true, bool $setup = true, string $action = 'register', int $term = 1) use ($createOperation) {
    return $createOperation(reservedFixtureName($name), $paid, $setup, $action, $term);
};
// Fall-back duration arithmetic must not gain an hour while native timestamps stay local.
$siteTimezone = date_default_timezone_get(); $ordinaryInstant = $clock->instant;
// Each independent fall-back case carries current synthetic facts/costs, not October's expired feed.
$clockTlds = Illuminate\Support\Facades\DB::table('domains_tlds')->get(['id','catalogue_facts']);
$clockPrices = Illuminate\Support\Facades\DB::table('domains_prices')->get();
$restoreClockEvidence = static function () use ($clockTlds, $clockPrices): void {
    foreach ($clockTlds as $row) { Illuminate\Support\Facades\DB::table('domains_tlds')->where('id',$row->id)->update(['catalogue_facts'=>$row->catalogue_facts]); }
    foreach ($clockPrices as $row) { Illuminate\Support\Facades\DB::table('domains_prices')->where('id',$row->id)->update([...costColumns(costEvidence($row))]); }
};
try {
    foreach ([245, 246, 275] as $elapsed) {
        $entry = new DateTimeImmutable('2026-11-01T01:58:00-07:00');
        date_default_timezone_set($siteTimezone); $restoreClockEvidence();
        $clock->instant = $ordinaryInstant; $op = $new('fall-back-'.$elapsed.'.example.com'); $before = $writer->calls;
        date_default_timezone_set('America/Los_Angeles');
        $clock->instant = $entry->setTimezone(new DateTimeZone('America/Los_Angeles'));
        activeCommerceFacts($entry,$entry->modify('+1 day'));
        foreach ($clockPrices as $row) {
            if (costEvidence($row) === null) { continue; }
            $cost = Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::cost(Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::decode(costEvidence($row)));
            $fresh = new Paymenter\Extensions\Servers\Domains\Catalogue\Cost($cost->action,$cost->term,$cost->enabled,$cost->total,$cost->sourceUnit,$cost->source,$entry,$entry->modify('+1 day'),normalized:true);
            Illuminate\Support\Facades\DB::table('domains_prices')->where('id',$row->id)->update([...costColumns(Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::json(Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::encodeCost($fresh)))]);
        }
        $preflight->during = static fn () => $clock->instant = $entry->setTimezone(new DateTimeZone('UTC'))
            ->modify('+'.$elapsed.' seconds')->setTimezone(new DateTimeZone('America/Los_Angeles'));
        $result = $engine->execute($op->id);
        same($before + ($elapsed === 245 ? 1 : 0), $writer->calls, 'Fall-back cannot extend the last-send boundary: '.json_encode([$elapsed,$result->state,$result->safe_code,$result->acquisitionAttempt()?->attempt()]));
        if ($elapsed === 245) {
            same($entry->getTimestamp() + 270, $writer->context->deadline->getTimestamp(), 'Fall-back dispatch leaves finish reserve');
        } else { same('absent', ($result->acquisitionAttempt()?->attempt() ?? [])['seal'], 'Fall-back refuses unsealed after the elapsed boundary');
            same('pre_send_interrupted', $result->safe_code, 'Fall-back refuses because the finish margin is exhausted'); }
        $preflight->during = null;
    }
} finally {
    $restoreClockEvidence(); date_default_timezone_set($siteTimezone); $clock->instant = $ordinaryInstant; $preflight->during = null;
    Carbon\Carbon::setTestNow($ordinaryInstant); Carbon\CarbonImmutable::setTestNow($ordinaryInstant);
}
// Native datetime persistence drops offsets, so the monotonic clock must return site-local objects. Elapsed time is set
// explicitly, so the stored instant comes from the execution origin plus elapsed time, not from a wall read.
$siteTimezone = date_default_timezone_get(); $framework = Carbon\CarbonImmutable::getTestNow();
foreach (['America/Los_Angeles', 'Asia/Kolkata'] as $timezone) {
    $roundTrip = $new('clock-roundtrip-'.($timezone === 'Asia/Kolkata' ? 'east' : 'west').'.example.com');
    try {
        date_default_timezone_set($timezone); $entry = new DateTimeImmutable('2026-10-18T12:00:00Z'); Carbon\CarbonImmutable::setTestNow($entry);
        $elapsed = 0; $systemClock = new \Paymenter\Extensions\Servers\Domains\Data\SystemClock(static function () use (&$elapsed): int { return $elapsed; });
        $systemClock->withinExecution(function () use ($systemClock, $roundTrip, $entry, $timezone, &$elapsed): void {
            $elapsed = 2500000000;
            $instant = $systemClock->now();
            same([$timezone, $entry->getTimestamp() + 2], [$instant->getTimezone()->getName(), $instant->getTimestamp()], 'Execution clock returns site-local origin plus elapsed time');
            $roundTrip->update(['started_at' => $instant, 'lease_expires_at' => $instant->modify('+360 seconds')]);
            $stored = $roundTrip->fresh();
            same($instant->getTimestamp(), $stored->started_at->getTimestamp(), 'Execution start survives native timezone round trip');
            same($instant->getTimestamp() + 360, $stored->lease_expires_at->getTimestamp(), 'Claim lease survives native timezone round trip');
        });
    } finally { date_default_timezone_set($siteTimezone); Carbon\CarbonImmutable::setTestNow($framework); }
}
echo 'Operation clock boundary checks passed'.PHP_EOL;
$nativeSuccessful = true;
