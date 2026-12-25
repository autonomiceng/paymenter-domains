<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// An adopted domain whose earlier history is proved: its renewal invoices keep the original provenance, and that
// history does not block a departure. Each case starts from the same adopted holding.
require __DIR__.'/Support/adopted-renewal.php';
require_once __DIR__.'/Support/staff-panel.php';
require_once __DIR__.'/Support/fixture-cases.php';
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingAnchor;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;
use Paymenter\Extensions\Servers\Domains\Holding\Retention\DepartureChecks;
use Paymenter\Extensions\Servers\Domains\Holding\Retention\HoldingDeparture;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Money\Native\MoneyOutcome;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffHoldingReview;
extract(adoptedRenewalFixture(retainedHistory: true));
$cases = [];
$cases['renewal-invoices'] = static function () use ($domain, $clock, $compose, $binding, $observeRenewal, $billing, $owner, $state, $staff): void {
$original = $domain->getRawOriginal('snapshot');
same(1, $domain->operations()->count(), 'Only retained proved-unsent history exists');
same(null, $domain->snapshot['checkout'] ?? null, 'Adoption has no checkout');
$domain->update(['observation' => ['ordinary' => true], 'last_synced_at' => $clock->now()]);
same(1, $domain->fresh()->confirmed_revision, 'Observation metadata does not advance confirmed authority');
same('adoption', DB::transaction(fn () => HoldingAnchor::resolve(HoldingLocks::take($domain)))->kind, 'Initial union branch');
adoptedRenewalSwitch(compact('clock', 'staff', 'domain'));
[$engine, $writer, $completion] = $compose($binding);
foreach ([2027, 2028] as $year) {
    $clock->time = new DateTimeImmutable($year.'-09-29T12:00:00Z');
    $observeRenewal();
    $invoice = $billing->invoice($domain->id, $owner); $op = Operation::where('invoice_id', $invoice->id)->sole();
    same('renew', $op->action, 'Only renewal obligation issued');
    same(null, $invoice->items()->sole()->reference_id, 'Renewal native line has no acquisition reference');
    same(1 + $year - 2027, $op->policy['renewal']['confirmed_revision'], 'Debt freezes verified chain revision');
    \App\Helpers\ExtensionHelper::addPayment($invoice, null, $op->amount);
    $state->expiry = '10/20/'.$year.' 5:00:00 AM'; $state->day = '10/20/'.$year; $state->after = ($year + 1).'-10-20';
    $state->orderYear = (string) $year; $state->order = (string) (9002 + $year - 2027); $state->charge = '8.00';
    $clock->time = new DateTimeImmutable($year.'-10-20T11:59:00Z'); Cache::flush();
    same('pending', $engine->run($op->id, $writer)->state, 'Funded adopted renewal executes once');
    $state->expiry = $state->after;
    same('succeeded', $completion->run($op->id)->state, 'Original charge and full added year complete renewal');
    $domain->refresh();
    same($state->after, $domain->provider_expires_at->format('Y-m-d'), 'Confirmed expiry advances');
    same(2 + $year - 2027, $domain->confirmed_revision, 'Verified renewal advances one revision');
    same('completed_operation', DB::transaction(fn () => HoldingAnchor::resolve(HoldingLocks::take($domain)))->kind, 'Completed union branch');
    same($original, $domain->getRawOriginal('snapshot'), 'Original adoption snapshot bytes retained');
    same(null, $domain->service->fresh()->expires_at, 'Native expiry stays null');
    $sealed = $op->fresh()->getRawOriginal('policy'); $changed = $op->fresh()->policy; $changed['renewal']['confirmed_revision'] = 99;
    DB::table('domains_operations')->where('id', $op->id)->update(['policy' => encrypt(json_encode($changed), false)]);
    try { holdingRefused(fn () => DB::transaction(fn () => HoldingAnchor::resolve(HoldingLocks::take($domain))), 'Completed state cannot bypass prior revision chain'); }
    finally { DB::table('domains_operations')->where('id', $op->id)->update(['policy' => $sealed]); }
}
same(2, $state->writes, 'Exactly two synthetic renewal writes');
same(1, $domain->operations()->whereIn('action', ['register', 'transfer'])->count(), 'Only original unsent acquisition history retained');
echo "Live-bound adopted renewal invoices, two completed cycles and original provenance retention passed.\n";
};
$cases['departure'] = static function () use ($clock, $domain): void {
$GLOBALS['clock']=$clock;staffPanel();
$history=$domain->operations()->where('action','register')->sole();
same(['rejected',$domain->authority_generation-1],[$history->state,$history->authority_generation],'The adopted holding keeps its proved unsent acquisition history');
// A fresh definite absence read puts the adopted holding under departure review.
$domain->update(['observation'=>[...($domain->observation??[]),'renewal_ownership'=>['identity'=>ObservationRecords::identity($domain),'owned'=>false,'at'=>$clock->now()->format(DATE_ATOM)]]]);
same(true,DepartureChecks::suspected($domain->fresh()),'The adopted holding is under review');

$preview=HoldingDeparture::preview($domain->fresh(),$clock->now()->getTimestamp());
same(null,$preview['block'],'Retained adoption history does not block confirmation');
$staff=staffUser([Staff::VIEW,'admin.domains.manage',HoldingDeparture::PERMISSION]);
$ticket=StaffHoldingReview::ticket((int)$staff->id,(int)$domain->id,HoldingDeparture::ACTION,StaffHoldingReview::stamp(HoldingLocks::take($domain->fresh(),advisory:true)),$clock);
$result=(new HoldingDeparture($clock))->confirm($staff,(int)$domain->id,$ticket,'other_registrar','Checked the registrar account.');
same([MoneyOutcome::Applied,null],[$result->outcome,$result->error?->getMessage()],'Confirmation completes for the adopted holding');
same(['departed','rejected'],[$domain->fresh()->status,$history->fresh()->state],'The holding departs and its history stays as it was');

echo "Proved adoption history does not block a departure.\n";
};
nativeFixtureCases($cases, compact('clock', 'domain', 'state'));
echo "An adopted domain with proved history renews with its provenance and can depart.\n"; $nativeSuccessful = true;
