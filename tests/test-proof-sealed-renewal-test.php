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
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationWriter, StepKey, AttemptToken};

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
$purchase=static function(int $user)use($artisan,$domain):array{
    same(0,$artisan->call('domains:test-purchase',['name'=>$domain->domain,'user'=>$user]),'Purchase facts are readable');
    return json_decode(trim($artisan->output()),true,16,JSON_THROW_ON_ERROR);
};
$receipt=$purchase((int)$domain->user_id);
expect($receipt['proof']!==null && $receipt['proof']['service_id']===(int)$domain->service_id,'Completion requires retained registration proof');
same('absent',$purchase((int)$domain->user_id+9999)['outcome'],'Foreign owner receives no receipt');
same([(int)$op->invoice_id],$receipt['renewal_invoice_ids'],'Renewal invoices are native references');
$db=Illuminate\Support\Facades\DB::class;
$expiry=$domain->provider_expires_at->format('Y-m-d');
$db::table('domains_domains')->where('id',$domain->id)->update(['provider_expires_at'=>'2035-01-01']);
same(null,$purchase((int)$domain->user_id)['proof'],'Unconfirmed future expiry is not a purchase proof');
$db::table('domains_domains')->where('id',$domain->id)->update(['provider_expires_at'=>$expiry]);
$observe=static function(bool $observe)use($artisan,$op):array{
    $code=$artisan->call('domains:test-proof',['server'=>(int)$op->server_id,'--observe'=>$observe]);
    return [$code,json_decode(trim($artisan->output()),true,16,JSON_THROW_ON_ERROR)['status']];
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
