<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// The installed paused-site proof counts an unreleased sealed renewal attempt as possibly sent, so a site with that
// request never reads as paused. The read selects sealed attempts whether or not the step still names them; the
// operation writer keeps a sealed attempt current until release, so only the writer's own state is built here.
require_once __DIR__.'/Support/operation-row.php';
require __DIR__.'/Support/renewal-execution.php';
require_once __DIR__.'/Support/stored-waits.php';
use Paymenter\Extensions\Servers\Domains\Domains;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionLane, AcquisitionResult, OperationWriter, StepKey, AttemptToken};

$db = Illuminate\Support\Facades\DB::class;
// Use a separate native paid order without a registrar attempt. Its deliberate staff hold does not prevent pause.
$acquisition = $paidRegistration(placeholderComFixtureName('proof-held-purchase-placeholder.com'));
$acquisitionDomain = $acquisition->domain()->sole();
$db::table('domains_operations')->where('id', $acquisition->id)->update([
    'state' => 'held', 'safe_code' => 'staff_review_required', 'retry_lane' => null, 'due_at' => null,
]);

[$op] = $makeRenewal(placeholderComFixtureName('proof-sealed-renewal-placeholder.com'), paid: false);
// The saved-work consumer registers commands in a plain console, without booting the runtime or native hooks.
(new Domains)->installed(checkOnly: true);
(new Domains)->boot(testConsoleOnly: true);
$artisan = new Illuminate\Console\Application(app(), app('events'), 'fixture');
$domain=$op->domain()->sole();
same(1,$artisan->call('domains:test-purchase',['name'=>$domain->domain,'user'=>(int)$domain->user_id]),'Purchase refuses outside TEST');
// Set the TEST identity after billing so the fixture's renewal gates stay as built.
config(['domains.enom_identity.environment' => 'test']);
$proof = static function () use ($op,$artisan): array {
    $code = $artisan->call('domains:test-proof', ['server' => (int) $op->server_id]);
    $out = json_decode(trim($artisan->output()), true, 16, JSON_THROW_ON_ERROR);
    $row = array_values(array_filter($out['requests'], static fn ($r) => $r['request'] === 'request:'.$op->id));
    return [$code, $out['paused'], $row[0]['never_sent'] ?? null, isset($out['fix'])];
};
StoredWait::unpaid($op, 'pending')->check('The unpaid renewal waits for payment with no attempt');
same([0, true, true, false], $proof(), 'An unpaid renewal before any attempt is never-sent and the site can pause');
$purchase=static function(int $user, ?string $name = null)use($artisan,$domain):array{
    same(0,$artisan->call('domains:test-purchase',['name'=>$name ?? $domain->domain,'user'=>$user]),'Purchase facts are readable');
    return json_decode(trim($artisan->output()),true,16,JSON_THROW_ON_ERROR);
};
$receipt=$purchase((int)$domain->user_id);
expect($receipt['proof']!==null && $receipt['proof']['service_id']===(int)$domain->service_id,'Completion requires retained registration proof');
same('absent',$purchase((int)$domain->user_id+9999)['outcome'],'Foreign owner receives no receipt');
same([(int)$op->invoice_id],$receipt['renewal_invoice_ids'],'Renewal invoices are native references');
same('completed', $receipt['outcome'], 'Settled registration reports completed');
$expiry=$domain->provider_expires_at->format('Y-m-d');
$db::table('domains_domains')->where('id',$domain->id)->update(['provider_expires_at'=>'2035-01-01']);
same(null,$purchase((int)$domain->user_id)['proof'],'Unconfirmed future expiry is not a purchase proof');
$db::table('domains_domains')->where('id',$domain->id)->update(['provider_expires_at'=>$expiry]);
// The console classifies the saved request, independently of payment settlement proof.
$db::beginTransaction();
try {
    $outcome = static function (string $state, ?string $reason) use ($acquisition, $acquisitionDomain, $db, $purchase): string {
        $db::table('domains_operations')->where('id', $acquisition->id)->update(['state' => $state, 'safe_code' => $reason]);
        $receipt = $purchase((int) $acquisitionDomain->user_id, $acquisitionDomain->domain);
        same('request:'.$acquisition->id, $receipt['candidate']['request'], 'Receipt identifies the paid order');
        same(null, $receipt['proof'], 'Uncompleted registration has no retained proof');
        return $receipt['outcome'];
    };
    same('closed', $outcome('rejected', 'refund_approved'), 'Refunded order is closed');
    same('waiting', $outcome('pending', null), 'Pending registrar request is waiting');
    same('stopped', $outcome('held', 'registrar_price_increased'), 'Registrar price hold stops purchase');
    same('stopped', $outcome('held', 'registrar_read_failed'), 'Registrar read failure stops purchase');
} finally { $db::rollBack(); }
$observe=static function(bool $observe, ?int $requestId = null)use($artisan,$op):array{
    $code=$artisan->call('domains:test-proof',['server'=>(int)$op->server_id,'--observe'=>$observe]);
    $out = json_decode(trim($artisan->output()),true,16,JSON_THROW_ON_ERROR);
    if ($requestId === null) { return [$code, $out['status']]; }
    $rows = array_values(array_filter($out['requests'], static fn ($r) => $r['request'] === 'request:'.$requestId));
    return [$code, $out['status'], $out['paused'], $rows[0] ?? null];
};
same([0,'paused'],$observe(true),'Observe accepts unpaid work');
$db::beginTransaction();
try {
    $db::table('domains_operations')->where('id',$op->id)->update(['state'=>'queued']);
    same([1,'scheduler_work'],$observe(false),'Pause first distinguishes scheduled work');
    same([1,'refused'],$observe(true),'Observe cannot report a running request as paused');
} finally { $db::rollBack(); }
StoredWait::unpaid($op, 'pending')->check('Restored unpaid work waits for payment again');
same([0,'paused'],$observe(true),'Restored unpaid work is paused again');
$db::table('domains_runtime_turns')->insert(['producer'=>'retired-fixture','server_id'=>99999]);
$artisan->call('domains:test-proof',['server'=>(int)$op->server_id,'--observe'=>true]);
$withOrphan=json_decode(trim($artisan->output()),true,16,JSON_THROW_ON_ERROR)['digest'];
$db::table('domains_runtime_turns')->where('server_id',99999)->delete();
$artisan->call('domains:test-proof',['server'=>(int)$op->server_id,'--observe'=>true]);
expect($withOrphan!==json_decode(trim($artisan->output()),true,16,JSON_THROW_ON_ERROR)['digest'],'Site-wide digest includes producer rows of retired accounts');
$db::table('domains_observation_work')->insert(['server_id'=>99999,'account_fingerprint'=>str_repeat('a',64),
    'domain_id'=>99999,'generation'=>1,'due_at'=>1,'claim'=>str_repeat('a',32),'lease_until'=>123]);
same([1,'refused'],$observe(true),'A claim on a retired account\'s producer prevents pausing');
$db::table('domains_observation_work')->where('server_id',99999)->delete();
// A held acquisition can pause before any attempt, but not with scheduled balance work or a current worker.
$db::beginTransaction();
try {
    $heldRequest = ['request' => 'request:'.$acquisition->id, 'state' => 'held', 'safe_code' => 'staff_review_required',
        'invoice_id' => (int) $acquisition->invoice_id, 'never_sent' => true];
    $acquisitionProof = static fn () => $observe(true, (int) $acquisition->id);
    same([0, 'paused', true, $heldRequest], $acquisitionProof(), 'Unsent acquisition staff hold can pause');
    $db::table('domains_operations')->where('id', $acquisition->id)->update(['safe_code' => 'usd_balance_required']);
    $balanceRequest = array_replace($heldRequest, ['safe_code' => 'usd_balance_required']);
    same([0, 'paused', true, $balanceRequest], $acquisitionProof(), 'Unsent USD balance hold can pause');
    AcquisitionResult::schedule($acquisition, AcquisitionLane::BalanceWait, $clock->now()->getTimestamp() + 900);
    same([1, 'scheduler_work', false, $balanceRequest], $acquisitionProof(), 'Scheduled USD balance retry prevents pause');
    AcquisitionResult::schedule($acquisition, null, null);
    same([0, 'paused', true, $balanceRequest], $acquisitionProof(), 'Cleared USD balance retry can pause');
    $db::table('domains_operations')->where('id', $acquisition->id)->update(['safe_code' => 'staff_review_required']);
    $token = (new OperationWriter($clock))->claim((int) $acquisition->id, new StepKey('register', 1), $clock->now()->modify('+25 seconds'));
    expect($token instanceof AttemptToken && $acquisition->fresh()->acquisitionStart() !== null, 'Real acquisition claim exists on the hold');
    same([1, 'refused', false, array_replace($heldRequest, ['never_sent' => false])], $acquisitionProof(),
        'Held acquisition with a worker claim cannot pause');
} finally { $db::rollBack(); }
// An unsealed renewal claim is running work until release. A management attempt may already have sent.
$writer = new OperationWriter($clock);
foreach ([[StepKey::renew(), '-25 seconds'], [StepKey::renew(), '+25 seconds'], [StepKey::management(), '+25 seconds']] as [$key,$until]) {
    $db::beginTransaction();
    try {
        $token=$writer->claim((int)$op->id,$key,$clock->now()->modify($until),null,$clock->now()->modify('-60 seconds'));
        expect($token instanceof AttemptToken,'A real attempt claim exists');
        same([1,'refused'],$observe(true),'Even an expired unreleased claim prevents pause');
        same('Applied',$writer->releasePreSeal($token)->name,'The unsealed claim releases');
        same($key->type==='renew'?[0,'paused']:[1,'refused'],$observe(true),'Released renewal is unsent; management still may have sent');
    } finally { $db::rollBack(); }
}
$db::beginTransaction();
try {
    foreach (['paid','cancelled'] as $status) {
        $db::table('invoices')->where('id',$op->invoice_id)->update(['status'=>$status]);
        same([1,'refused'],$observe(true),'Waiting request requires a pending invoice');
    }
    $db::table('invoices')->where('id',$op->invoice_id)->update(['status'=>'pending']);
    $db::table('domains_operations')->where('id',$op->id)->update(['state'=>'held','safe_code'=>'staff_review_required']);
    same([0,'paused'],$observe(true),'Unsent staff hold can pause independently of payment wait');
    $db::table('domains_operations')->where('id',$op->id)->update(['retry_lane'=>'balance_wait']);
    same([1,'scheduler_work'],$observe(true),'A scheduled retry is not a deliberate staff hold');
} finally { $db::rollBack(); }
StoredWait::unpaid($op, 'pending')->check('The unpaid renewal waits for payment again before sealing');
sealRenewal($op);
same([1, false, false, true], $proof(), 'A sealed renewal attempt keeps the site from pausing and the proof names the fix');
$nativeSuccessful = true;
