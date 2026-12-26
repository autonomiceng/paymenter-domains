<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Staff domain alerts: which waits raise an alert for staff, and which inspection closes one.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/staff-panel.php';
require_once __DIR__.'/Support/FakeRegistrar.php';
require_once __DIR__.'/Support/management-attempts.php';
require_once __DIR__.'/Support/acquisition-evidence-fixture.php';
use App\Models\Invoice;
use Illuminate\Support\Facades\{Auth, DB, Schema};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\{DomainResource, OperationResource};
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\{ListDomains, ViewDomain};
use Paymenter\Extensions\Servers\Domains\Admin\Support\ListNote;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{Labels, PaidUncertainty, RequestFacts};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\{DomainDecisions, DomainNotices};
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainQueries;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Presentation\{DomainStatus, RequestStatus, State};
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementCorrections;
use Paymenter\Extensions\Servers\Domains\Tests\FakeClock;

$instant = new DateTimeImmutable(NATIVE_FIXTURE_INSTANT);
$clock = new FakeClock($instant);
$timestamp = $instant->getTimestamp();
staffPanel(); [, $seed]=staffData();
$viewer=staffUser([Staff::VIEW]); Auth::setUser($viewer);

Schema::disableForeignKeyConstraints();
Account::where('server_id',$seed->server_id)->update(['processing_enabled'=>true]);
$n=0;
$row=static function(string $status, ?string $action, ?string $state, ?string $code=null, int $days=120, array $alerts=[]) use ($seed, &$n, $timestamp): Domain {
    $n++; $label='w2-case-'.$n;
    $d=$seed->replicate()->fill(['domain'=>$label.'.example.com','sld'=>$label,'service_id'=>2000+$n,'status'=>$status,
        'provider_expires_at'=>today()->addDays($days)->format('Y-m-d')]);
    $d->save();
    DB::table('services')->insert(['id'=>$d->service_id,'user_id'=>$d->user_id,'order_id'=>1,'product_id'=>1,'plan_id'=>1,'status'=>'pending','quantity'=>1,'price'=>'5.00','currency_code'=>'USD']);
    if ($action) {
        $seed->operations()->sole()->replicate()->fill(['domain_id'=>$d->id,'service_id'=>$d->service_id,'authority_generation'=>$d->authority_generation,
            'operation_key'=>$label,'action'=>$action,'state'=>$state,'safe_code'=>$code,'policy'=>[],'payload'=>[],'cost'=>[],...MoneyFacts::blank()])->save();
    }
    foreach ($alerts as $alert) { ObligationAlerts::record($d,$alert,$timestamp); }
    return $d->fresh();
};
$request=static function(Domain $d, string $action, string $state, array $extra=[]) use ($seed, &$n): Operation {
    $n++;
    $op=$seed->operations()->sole()->replicate()->fill(['domain_id'=>$d->id,'service_id'=>$d->service_id,'authority_generation'=>$d->authority_generation,
        'operation_key'=>'w2-request-'.$n,'action'=>$action,'state'=>$state,'safe_code'=>null,'policy'=>[],'payload'=>[],'cost'=>[],...MoneyFacts::blank(),...$extra]);
    $op->save(); return $op;
};
$sent=static fn(Domain $d)=>['base_expires_at'=>$d->provider_expires_at->format('Y-m-d')];
$renewing=static function(?string $fix) use ($row, $request, $sent, $instant, $timestamp): array {
    $d=$row('active',null,null,null,730);
    $original=$request($d,'register','succeeded',['safe_code'=>'registration_correction_required','completed_at'=>now(),
        'policy'=>['reconciliation'=>['staff_alert'=>true,'reason'=>'correction_required','observed_corrections'=>[]]]]);
    fixturePurchaseAttempt($original, $instant, \Paymenter\Extensions\Servers\Domains\Operations\Authority\WireOutcome::reply(\Paymenter\Extensions\Servers\Domains\Data\SendState::Sent, 'accepted_with_discrepancy',
        ['corrections' => ['nameservers' => ['state' => 'authorization_required', 'readback_required' => true]]]));
    $correction=$fix===null?null:$request($d,'nameservers',$fix,['operation_key'=>$original->operation_key.'-fix','provider_order_id'=>null,'confirmed_expires_at'=>null,
        'policy'=>['management'=>['correction'=>$original->operation_key,'correction_link'=>['operation_key'=>$original->operation_key,'section'=>'nameservers','generation'=>$d->authority_generation]]]]);
    if ($fix==='succeeded') {
        fixtureManagementSeal($correction, $instant, [['operation_key'=>$correction->operation_key,'generation'=>$correction->authority_generation,'action'=>'nameservers','confirmed'=>true]]);
        $correction->fill(['completed_at'=>now()])->saveQuietly();
    }
    $renewal=$request($d,'renew','waiting',$sent($d));
    ObligationAlerts::record($d,'operation_review',$timestamp-60,(int)$original->id);
    return [$d->fresh(),$original,$renewal,$correction];
};
$wrong=[];
// An inspection closes only what is proven cleared, and the alert never flips while a fix moves along.
$apart=static fn(Domain $d)=>DB::table('domains_domains')->where('id',$d->id)->update(['domain'=>'w2-inspect-'.$d->id.'.example.com']);
$inspect=static function(Domain $d,array $raised=[]) use ($timestamp): void {
    $d=$d->fresh();
    ObligationAlerts::finish($d,[...ObligationAlerts::retained(['domain'=>$d,'operations'=>$d->operations()->get()],$timestamp),...$raised],$timestamp);
};
$open=static fn(Domain $d,string $code,?int $id)=>DB::table('domains_obligation_alerts')->where('domain_id',$d->id)->where('code',$code)
    ->where('operation_id',$id)->whereNull('resolved_at')->exists();
$check=static function(string $name,mixed $want,mixed $got) use (&$wrong): void { if ($want!==$got) { $wrong[]=$name.': got '.json_encode($got).', want '.json_encode($want); } };
// Stored finished inputs only, never a state moved backwards: a confirmed fix closes the registration's alert and leaves
// other work open; no fix, or a fix rejected unsent, keeps it open.
[$closed,$closedOriginal]=$renewing('succeeded'); $apart($closed); ObligationAlerts::record($closed,'template_failed',$timestamp); $inspect($closed);
$check('Finished fix closes',false,$open($closed,'operation_review',$closedOriginal->id));
$check('Inspection leaves other work open',true,$open($closed,'template_failed',null));
foreach ([null,'rejected'] as $state) {
    [$kept,$keptOriginal]=$renewing($state); $apart($kept); $inspect($kept); $inspect($kept);
    $check('Unfinished fix stays open: '.($state??'none'),true,$open($kept,'operation_review',$keptOriginal->id));
}
// A real staff hold and release, and a below-cost registration keeping its alert on success: staff-operation-actions-test.php.
$planned=$row('active',null,null,null,730); $apart($planned); $plannedRequest=$request($planned,'renew','waiting',$sent($planned));
$plannedKey=ObligationAlerts::record($planned,'held_obligation',$timestamp,(int)$plannedRequest->id); $inspect($planned,[$plannedKey]);
$check('Alert raised by this inspection stays open',true,$open($planned,'held_obligation',$plannedRequest->id));
// Waits the system retries on its own raise nothing. Anything abnormal alerts at once. Real sent transfers: staff-transfer-status-test.php;
// a transfer row saved with the registration poll limit reason predates the transfer reasons and stays quiet while it reads pending.
$read=static fn(?string $status,string $reason='original_attempt_unresolved')=>['reconciliation'=>['staff_alert'=>true,'reason'=>$reason,...($status?['transfer_status'=>$status,'read_at'=>$timestamp]:[])]];
$sentOk=['seal'=>'sealed','execution'=>['disposition'=>'pending']]; $retry=['renewal_execution'=>['staff_alert'=>true,'reason'=>'retry','refundable_later'=>false]];
foreach ([
    'pending transfer keeps polling past the old limit'=>[false,'transfer','uncertain','reconciliation_required',$read('pending','poll_limit_reached'),120,1,$sentOk],
    'renewal rate limit retry'=>[false,'renew','queued','renewal_rate_limited',$retry,120,0,[]],
    'renewal read retry'=>[false,'renew','queued','renewal_reads_unavailable',$retry,120,0,[]],
    'urgent paid renewal retry'=>[true,'renew','queued','renewal_reads_unavailable',$retry,5,0,[]],
    'renewal needs funds'=>[true,'renew','queued','registrar_balance_insufficient_or_unknown',$retry,120,0,[]],
    'renewal needs setup'=>[true,'renew','queued','renewal_acceptance_required',$retry,120,0,[]],
    'renewal fraud hold'=>[true,'renew','held','staff_review_required',$retry,120,0,[]],
    'renewal charge overrun'=>[true,'renew','succeeded','actual_charge_changed',$retry,120,0,[]],
] as $name=>[$want,$action,$state,$code,$policy,$days,$age,$attempt]) {
    $d=$row('active',null,null,null,$days); $apart($d);
    $start=now()->subDays($age);
    $op=$request($d,$action,$state,['safe_code'=>$code,'policy'=>$policy]);
    if ($action==='transfer' && $attempt===$sentOk) { sealTransferForPolling($op, $start->getTimestamp(), reply: array_diff_key($sentOk, ['seal'=>true])); }
    $inspect($d);
    $check('Alert: '.$name,$want,$open($d,$action==='renew'&&$state==='held'?'held_obligation':'operation_review',$op->id));
}
// The shared read behind the menu count, the Alerts filter and the detail list keeps a held renewal until staff release it.
$heldShown=static function(bool $released) use ($row,$apart,$request,$sent,$instant,$timestamp): bool {
    $d=$row('active',null,null,null,730); $apart($d);
    $op=$request($d,'renew','queued',[...$sent($d),'policy'=>$released?['staff_actions'=>[['action'=>'release','phase'=>'completed','at'=>$instant->format(DATE_ATOM)]]]:[]]);
    $key=ObligationAlerts::record($d,'held_obligation',$timestamp-60,(int)$op->id);
    return ObligationAlerts::open([$d->id])->where('alert_key',$key)->exists();
};
$check('Held renewal alert in the shared read, unreleased then released',[true,false],[$heldShown(false),$heldShown(true)]);
if ($wrong) { fwrite(STDERR,implode("\n",$wrong)."\n"); }
same([],$wrong,'Every alert opens and closes by its rule');
$nativeSuccessful=true; echo "Staff domain alerts open and close by their rules.\n";
