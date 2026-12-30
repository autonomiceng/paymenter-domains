<?php
// Native service over a managed domain: lifecycle, projection and the renewal guard; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/reconciliation-fixture.php';
require __DIR__.'/Support/staff-panel.php';
require_once __DIR__.'/Support/fixture-cases.php';
use App\Models\Coupon;
use App\Models\Invoice;
use App\Models\InvoiceTransaction;
use App\Models\Order;
use App\Models\Role;
use App\Models\Service;
use App\Models\ServiceCancellation;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\View;
use Paymenter\Extensions\Servers\Domains\Admin\Support\NativeEditorNotice;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\HolderPricing;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\RetailLine;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeCancellation;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeExpiry;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeIdentity;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeIntentSchema;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Models\Price;
use Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\DomainBilling;
function lifecycleReject(callable $call,string $message=NativeCancellation::MESSAGE): void
{
    $caught=false;try{$call();}catch(Illuminate\Validation\ValidationException $e){same($message,$e->errors()['reason'][0],'Safe customer and staff refusal');$caught=true;}
    expect($caught,'Expected scoped lifecycle refusal');
}
$cases = [];
$cases['lifecycle'] = static function () use (&$guard, &$clock, &$invoiceBinding, &$paid, &$new, &$s, &$type, &$before, &$status, &$statusAlias, &$method, &$caught, &$e, &$alias, &$unpaid, &$c, &$cron, &$fake, &$complete, &$prepare, &$reconcile, &$race, &$armed, &$calls, &$writer, &$row, &$engine, &$failed, &$fail, &$l, &$host, &$order, &$user, &$hosting, &$hostingCancel, &$command, &$console, &$tester, &$html, &$staff, &$edit, &$hostPage): void {
    Queue::fake();NativeIntentSchema::install();
    // Guard-first boot used to clear numeric model attrs while the SQL extras stayed non-null.
    $guard=new NativeDomainGuard(new HolderPricing(),$clock);$guard->boot();
    app()->instance(\Paymenter\Extensions\Servers\Domains\Registration\Checkout\InvoiceBinding::class,$invoiceBinding);
    NativeIdentity::boot();NativeCancellation::boot();NativeCancellation::boot();
    $paid=$new(placeholderComFixtureName('lifecycle-paid-placeholder.com'));$s=$paid->domain->service;
    foreach(['immediate','end_of_period']as$type){
        $before=ServiceCancellation::count();lifecycleReject(fn()=>ServiceCancellation::create(['service_id'=>$s->id,'type'=>$type,'reason'=>'Synthetic request']));
        same($before,ServiceCancellation::count(),'Refused before native created/listener side effects');
    }
    foreach(['suspended','cancelled']as$status){lifecycleReject(fn()=>$s->fresh()->update(['status'=>$status]));}
    lifecycleReject(fn()=>$s->fresh()->increment('id',0,['STATUS'=>'cancelled']));
    $statusAlias=Service::selectRaw('id, ? as STATUS, status',['cancelled'])->findOrFail($s->id);
    lifecycleReject(fn()=>$statusAlias->increment('id',0,['STATUS'=>'cancelled']));
    $statusAlias=Service::selectRaw("id, 'cancelled' as status, status as STATUS")->findOrFail($s->id);
    lifecycleReject(fn()=>$statusAlias->increment('id',0,['status'=>'cancelled']));
    lifecycleReject(fn()=>(new ServiceCancellation)->forceFill(['SERVICE_ID'=>$s->id,'type'=>'immediate','reason'=>'Alias control'])->save());
    same('pending',$s->fresh()->status,'Unsafe statuses did not persist');
    same(0,DB::table('domains_native_intents')->count(),'Refusal records no cancellation intent');
    $s->fresh()->increment('id',0,['label'=>'Numeric control']);
    same('Numeric control',$s->fresh()->label,'Numeric managed update without expiry extras succeeds');
    $s->fresh()->decrement('id',0);same(null,$s->fresh()->expires_at,'Bare numeric update succeeds');
    foreach(['increment','decrement']as$method){
        $caught=false;try{$s->fresh()->$method('id',0,['expires_at'=>'2030-01-01']);}catch(DomainException $e){same(NativeExpiry::NUMERIC_MESSAGE,$e->getMessage(),'Explicit numeric expiry refusal');$caught=true;}
        expect($caught,'Numeric extra refused even with billing guard booted first');same(null,$s->fresh()->expires_at,'Numeric date never stored');
    }
    $alias=Service::selectRaw('id, expires_at as EXPIRES_AT, expires_at')->findOrFail($s->id);
    $caught=false;try{$alias->increment('id',0,['EXPIRES_AT'=>'2030-01-01']);}catch(DomainException $e){$caught=$e->getMessage()===NativeExpiry::NUMERIC_MESSAGE;}
    expect($caught,'Canonical null cannot hide an expiry alias in numeric SQL extras');
    $alias=Service::selectRaw("id, '2030-01-01 00:00:00' as expires_at, expires_at as EXPIRES_AT")->findOrFail($s->id);
    $caught=false;try{$alias->increment('id',0,['expires_at'=>'2030-01-01 00:00:00']);}catch(DomainException $e){$caught=$e->getMessage()===NativeExpiry::NUMERIC_MESSAGE;}
    expect($caught,'Clean projected canonical expiry cannot hide behind a null alias');
    $s->fresh()->update(['expires_at'=>'2030-01-01','label'=>'Staff save']);same(null,$s->fresh()->expires_at,'Ordinary staff-equivalent save clears expiry');
    $read = static fn () => \Paymenter\Extensions\Servers\Domains\Money\Native\HoldingNativeLocks::lockServices([$s->id]);
    commerceReject($read);
    // A database rollback can leave the framework's nesting counter positive.
    DB::beginTransaction();
    DB::connection()->getPdo()->rollBack();
    try { commerceReject($read); } finally { DB::rollBack(); }
    DB::transaction(fn () => (new App\Services\Service\RenewServiceService)->handle($s->fresh()));
    same('active',$s->fresh()->status,'Vanilla paid Active write succeeds with paid in-flight acquisition');
    same(null,$s->fresh()->expires_at,'Vanilla paid loop date discarded');
    // Unpaid native cancellation and cron-style status remain allowed, with durable intent.
    $unpaid=$new(placeholderComFixtureName('lifecycle-unpaid-placeholder.com'),paid:false);
    $c=ServiceCancellation::create(['service_id'=>$unpaid->service_id,'type'=>'immediate','reason'=>'Unpaid request']);
    (new App\Listeners\CancellationCreatedListener)->handle(new App\Events\ServiceCancellation\Created($c));
    same('cancelled',$unpaid->domain->service->fresh()->status,'Unpaid native listener succeeds');
    $cron=$new(placeholderComFixtureName('lifecycle-cron-placeholder.com'),paid:false);
    DB::transaction(fn()=>$cron->domain->service->update(['status'=>'cancelled']));
    same('cancelled',$cron->domain->service->fresh()->status,'Unpaid status inside native outer transaction succeeds');
    // A terminal label alone is insufficient, while original funded reconciliation proof is enough.
    $fake=$new(placeholderComFixtureName('lifecycle-fake-terminal-placeholder.com'));DB::table('domains_operations')->where('id',$fake->id)->update(['state'=>'succeeded']);
    lifecycleReject(fn()=>ServiceCancellation::create(['service_id'=>$fake->service_id,'type'=>'end_of_period','reason'=>'Forged terminal label']));
    [$complete]=$prepare(placeholderComFixtureName('lifecycle-completed-placeholder.com'));same('succeeded',$reconcile->run($complete->id)->state,'Original completion proof established');
    ServiceCancellation::create(['service_id'=>$complete->service_id,'type'=>'end_of_period','reason'=>'Stop future renewal']);
    same('active',$complete->domain->service->fresh()->status,'Terminal end-of-period cancellation does not delete or cancel registrar/native holding');
    // Pause after creating guard, before SQL. Payment and real engine execution see the committed
    // owned intent even though no native cancellation row exists yet. Transport is synthetic only.
    $race=$new(placeholderComFixtureName('lifecycle-race-placeholder.com'),paid:false);$armed=true;$calls=$writer->calls;
    ServiceCancellation::creating(static function(ServiceCancellation $row)use($race,&$armed,$engine,$writer,$calls):void {
        if(!$armed||(int)$row->service_id!==(int)$race->service_id){return;}$armed=false;
        same(0,DB::transactionLevel(),'No observer-owned transaction spans creating/created');
        same(0,ServiceCancellation::where('service_id',$race->service_id)->count(),'Native SQL has not run');
        DB::table('invoices')->where('id',$race->invoice_id)->update(['status'=>'paid']);
        InvoiceTransaction::create(['invoice_id'=>$race->invoice_id,'amount'=>$race->amount,'fee'=>'0.00','status'=>'succeeded']);
        (new App\Services\Service\RenewServiceService)->handle(Service::findOrFail($race->service_id));
        $engine->execute($race->id);same($calls,$writer->calls,'Intent blocks claim/seal/consume before native INSERT');
    });
    ServiceCancellation::create(['service_id'=>$race->service_id,'type'=>'end_of_period','reason'=>'Race control']);
    // Failed native INSERT retains intent. No timeout or staff acknowledgement can erase it.
    $failed=$new(placeholderComFixtureName('lifecycle-failed-insert-placeholder.com'),paid:false);$fail=true;
    ServiceCancellation::creating(static function(ServiceCancellation $row)use($failed,&$fail):void {
        if($fail&&(int)$row->service_id===(int)$failed->service_id){$fail=false;throw new RuntimeException('Synthetic later callback failure');}
    });
    try{ServiceCancellation::create(['service_id'=>$failed->service_id,'type'=>'end_of_period','reason'=>'Failure control']);}catch(RuntimeException $e){same('Synthetic later callback failure',$e->getMessage(),'Expected diagnostic failure');}
    same(0,DB::transactionLevel(),'Exception leaks no transaction');
    same(1,DB::table('domains_native_intents')->where('service_id',$failed->service_id)->count(),'Failure retains durable protection');
    DB::transaction(function()use($failed):void {$l=HoldingLocks::take($failed->domain);expect($l['cancel']->contains('service_id',$failed->service_id),'All owned holding authority sees intent');});
    // Unrelated hosting stays native, including expiry and cancellation.
    $host=commerceHosting();$order=App\Models\Order::findOrFail(DB::table('orders')->insertGetId(['user_id'=>$user->id,'currency_code'=>'USD','created_at'=>now(),'updated_at'=>now()]));
    $hosting=Service::create(['order_id'=>$order->id,'user_id'=>$user->id,'product_id'=>$host->id,'plan_id'=>$host->plans()->first()->id,'quantity'=>1,'price'=>'10.00','currency_code'=>'USD','status'=>'pending']);
    $hosting->update(['expires_at'=>'2030-01-01','status'=>'suspended']);expect($hosting->fresh()->expires_at!==null,'Hosting date unchanged');
    $hostingCancel=ServiceCancellation::create(['service_id'=>$hosting->id,'type'=>'end_of_period','reason'=>'Hosting remains native']);
    lifecycleReject(fn()=>$hostingCancel->update(['service_id'=>$s->id]));
    same($hosting->id,$hostingCancel->fresh()->service_id,'Ordinary hosting cancellation reassignment onto paid domain refused');
    $hostingCancel->fresh()->update(['reason'=>'Ordinary hosting update']);
    same('Ordinary hosting update',$hostingCancel->fresh()->reason,'Unrelated ordinary cancellation update succeeds');
    // Explicit idempotent cleanup command; validation changes nothing and never clears hosting.
    DB::table('services')->where('id',$s->id)->update(['expires_at'=>'2030-01-01']);
    $command=new Paymenter\Extensions\Servers\Domains\Console\ClearNativeExpiry;
    $console=new Symfony\Component\Console\Application;$console->add($command);$command->setLaravel(app());
    $tester=new Symfony\Component\Console\Tester\CommandTester($command);
    same(1,$tester->execute([]),'Validation reports retained dates');expect($s->fresh()->expires_at!==null,'Validation is read-only');
    same(0,$tester->execute(['--clear'=>true]),'Explicit cleanup succeeds');same(null,$s->fresh()->expires_at,'Cleanup clears routed date');
    same(0,$tester->execute(['--clear'=>true]),'Cleanup idempotent');expect($hosting->fresh()->expires_at!==null,'Cleanup excludes hosting');
    staffPanel();Auth::login(staffUser(['admin.domains.view']));View::addNamespace('domains',dirname(__DIR__).'/Domains/resources/views');
    $html=NativeEditorNotice::render($s->fresh());
    expect(str_contains($html,'/domains/'.$paid->domain_id),'Notice links owned domain');same('',NativeEditorNotice::render($hosting),'No hosting notice');
    NativeEditorNotice::boot();expect(Filament\Support\Facades\FilamentView::hasRenderHook(Filament\View\PanelsRenderHook::PAGE_START,[App\Admin\Resources\ServiceResource\Pages\EditService::class]),'Public native Edit Service render hook registered');
    $staff=staffUser(['admin.domains.view','admin.services.view','admin.services.viewAny','admin.services.update']);
    $edit=Livewire\Livewire::actingAs($staff)->test(App\Admin\Resources\ServiceResource\Pages\EditService::class,['record'=>$s->id])->assertSuccessful();
    expect(str_contains($edit->html(),'/domains/'.$paid->domain_id),'Actual native editor renders the notice linking the owned domain');
    $edit->call('save')->assertHasFormErrors(['expires_at']); // Native Active form validation remains unchanged.
    $edit->fillForm(['expires_at'=>'2030-01-01','label'=>'Actual staff save'])->call('save')->assertHasNoFormErrors();
    same(null,$s->fresh()->expires_at,'Actual native staff form clears expiry');
    $edit->fillForm(['status'=>'cancelled'])->call('save')->assertHasFormErrors(['status'])->assertSee(NativeCancellation::MESSAGE);
    same('active',$s->fresh()->status,'Actual staff refusal preserves paid status');
    $hostPage=Livewire\Livewire::actingAs($staff)->test(App\Admin\Resources\ServiceResource\Pages\EditService::class,['record'=>$hosting->id]);
    expect(!str_contains($hostPage->html(),'/domains/'.$paid->domain_id),'Native hosting editor has no domain notice');
    echo "Native lifecycle expiry/cancellation/intent ordering/terminal proof/hosting/console/notice controls passed.\n";
};
$cases['projection'] = static function () use (&$guard, &$clock, &$invoiceBinding, &$initial, &$new, &$s, &$original, &$prepare, &$reconcile, &$d, &$other, &$reprice, &$money, &$nativeMoney, &$projection, &$attack, &$busy, &$owned, &$row, &$cases, &$planned, &$label, &$change, &$before, &$late, &$locked, &$attacks, &$forged, &$user, &$fiber, &$native, &$field, &$value, &$rollover, &$roll, &$staleNative, &$held, &$role, &$staff, &$refunds, &$unpaid, &$funding, &$domain, &$op): void {
    same(2,(new ReflectionMethod(NativeDomainGuard::class,'persist'))->getNumberOfParameters(),'Projection accepts only the service and values; it owns its preimage');
    Queue::fake();
    $guard = new NativeDomainGuard(new HolderPricing(), $clock); $guard->boot();
    app()->instance(\Paymenter\Extensions\Servers\Domains\Registration\Checkout\InvoiceBinding::class, $invoiceBinding);
    NativeIdentity::boot();
    $initial = $new(placeholderComFixtureName('projection-initial-placeholder.com'), term: 3);
    $s = $initial->domain->service;
    same(1, (int) $s->plan->billing_period, 'Admitted checkout projects the annual plan');
    same('year', $s->plan->billing_unit, 'Initial annual plan remains native');
    same('10.40', RetailLine::decimal($s->price), 'Initial owned retail projection');
    same(null, $s->expires_at, 'Initial projection keeps native expiry null');
    expect(!NativeDomainGuard::identityProjection($s), 'Initial grant removed after save');

    // A real funded original-attempt reconciliation exercises the owned completion capability.
    [$original] = $prepare(placeholderComFixtureName('projection-completed-placeholder.com'));
    same('succeeded', $reconcile->run($original->id)->state, 'Completion preserves full original-attempt proof');
    $d = $original->domain; $s = $d->service;
    same('active', $s->status, 'Owned initial completion projects native paid status');
    $other = commerceUser();
    $reprice = static fn () => DB::transaction(fn () => $guard->project(HoldingLocks::take($d)));
    $money = $nativeMoney();
    DB::table('services')->where('id', $s->id)->update(['price' => '9.99']);
    $projection = $reprice();
    same('10.40', $projection['annual_gross'], 'Owned pricing returns exact annual gross');
    same('10.40', RetailLine::decimal($s->fresh()->price), 'Owned pricing saves the exact projection');
    same($money, $nativeMoney(), 'Projection never reprices issued financial history');

    // Mutations run after saving consumes the capability, before updating validates it again.
    $attack = null; $busy = false; $owned = null;
    Service::saving(static function (Service $row) use (&$attack, &$busy, &$owned): void {
        if (!$attack || $busy || !NativeDomainGuard::identityProjection($row)) { return; }
        $busy = true; $owned = $row;
        try { $attack($row); } finally { $busy = false; }
    });
    $cases = [
        'row id' => static fn ($row) => $row->forceFill(['id' => 999999]),
        'extra field' => static fn ($row) => $row->forceFill(['label' => 'Forged projection']),
        'missing field' => static fn ($row) => $row->forceFill(['price' => '9.99']),
        'new value' => static fn ($row) => $row->forceFill(['price' => '0.01']),
        'owner' => static fn ($row) => $row->forceFill(['user_id' => $other->id]),
        'product' => static fn ($row) => $row->forceFill(['product_id' => 999999]),
        'expected state' => static function ($row): void {
            $planned = $row->getAttributes();
            $row->setRawAttributes([...$row->getRawOriginal(), 'status' => 'pending'], true);
            $row->setRawAttributes($planned); // Change only the preimage, preserving planned timestamps.
        },
        'table' => static fn ($row) => $row->setTable('missing_services'),
        'key column' => static fn ($row) => $row->setKeyName('user_id'),
        'same object reuse' => static fn ($row) => $row->save(),
    ];
    foreach ($cases as $label => $change) {
        DB::table('services')->where('id', $s->id)->update(['price' => '9.99']);
        $before = $s->fresh()->getAttributes(); $attack = $change;
        commerceReject($reprice); $attack = null;
        same($before, $s->fresh()->getAttributes(), $label.' refused atomically');
        expect(!NativeDomainGuard::identityProjection($owned), $label.' leaves no reusable grant');
        $reprice();
        same('10.40', RetailLine::decimal($s->fresh()->price), $label.' does not poison the next owned save');
    }

    // A later updating callback runs after the scoped guard; the savepoint must contain it.
    $late = false;
    Service::updating(static function (Service $row) use (&$late): void {
        if ($late && NativeDomainGuard::identityProjection($row)) { $row->price = '0.01'; }
    });
    DB::table('services')->where('id', $s->id)->update(['price' => '9.99']);
    DB::transaction(static function () use ($d, $guard, &$late): void {
        $late = true;
        $locked = HoldingLocks::take($d); $before = $locked['service']->getAttributes();
        commerceReject(static fn () => $guard->project($locked));
        same($before, $locked['service']->getAttributes(), 'Caught refusal restores the locked in-memory preimage');
        expect($locked['service']->timestamps, 'Timestamp mode restored after refusal');
        $late = false; // Deliberately catch inside the outer transaction, then commit it.
    });
    same('9.99', RetailLine::decimal($s->fresh()->price), 'Late callback SQL rolls back even when caller catches refusal');
    $reprice();

    // A fresh instance, clone or a different Service/Order never inherits the active grant.
    $attacks = 0;
    $attack = static function (Service $row) use ($s, $other, &$attacks): void {
        foreach ([$row->fresh(), clone $row] as $forged) {
            expect(!NativeDomainGuard::identityProjection($forged), 'Exact PHP object is required');
            commerceReject(static fn () => $forged->forceFill(['price' => '0.01'])->save()); $attacks++;
        }
        commerceReject(static fn () => $s->order->fresh()->update(['user_id' => $other->id])); $attacks++;
    };
    DB::table('services')->where('id', $s->id)->update(['price' => '9.99']); $reprice(); $attack = null;
    same(3, $attacks, 'Native writes cannot ride on the owned pricing grant');
    same($user->id, (int) $s->order->fresh()->user_id, 'No Order projection authority exists');

    // Re-entry also refuses a no-dirty save, where the preimage equals the desired projection.
    $attack = static fn ($row) => $row->save();
    commerceReject($reprice); $attack = null;
    expect(!NativeDomainGuard::identityProjection($owned), 'No-dirty nested save cannot reuse consumption');

    // Failures close grants, including saves with no SQL update.
    $attack = static fn () => throw new DomainException('Synthetic projection failure');
    commerceReject($reprice); $attack = null;
    expect(!NativeDomainGuard::identityProjection($owned), 'Exception always closes the grant');
    $reprice();
    $reprice(); // A no-dirty save still consumes one saving event and closes its grant.
    expect(!NativeDomainGuard::identityProjection($owned), 'No-dirty grant cannot escape');

    // Native paid loop is independent of owned capabilities, even during a suspended projection.
    $attack = static fn () => Fiber::suspend('owned-before-update');
    DB::table('services')->where('id', $s->id)->update(['price' => '9.99', 'status' => 'pending']);
    $fiber = new Fiber($reprice);
    same('owned-before-update', $fiber->start(), 'Owned writer paused after its grant is consumed');
    $attack = null;
    $native = $s->fresh();
    (new App\Services\Service\RenewServiceService)->handle($native);
    same('active', $s->fresh()->status, 'Real native paid loop continues during owned projection');
    same(null, $s->fresh()->expires_at, 'Native paid-loop expiry is silently neutralized');
    foreach (['price' => '10.40', 'user_id' => $other->id, 'product_id' => 999999] as $field => $value) {
        commerceReject(static fn () => $s->fresh()->update([$field => $value]));
    }
    $fiber->resume(); expect($fiber->isTerminated(), 'Owned pricing finishes after native save');
    same('10.40', RetailLine::decimal($s->fresh()->price), 'Concurrent native status save preserves owned price');
    same('active', $s->fresh()->status, 'Owned price update preserves concurrent native paid status');
    same(null, $s->fresh()->expires_at, 'Both paths retain null native expiry');
    expect(!NativeDomainGuard::identityProjection($owned), 'Concurrent schedule leaves no grant');

    // Native first, then owned: the owned prefix observes the native paid state before projection.
    $s->fresh()->update(['status' => 'suspended']);
    (new App\Services\Service\RenewServiceService)->handle($s->fresh());
    $reprice(); same('active', $s->fresh()->status, 'Native-first schedule remains native Active');
    Queue::assertPushed(App\Jobs\Server\CreateJob::class);
    Queue::assertPushed(App\Jobs\Server\UnsuspendJob::class);

    // Same-second preimage: a later updating listener moves time across the second boundary.
    $rollover = true;
    Service::updating(static function (Service $row) use (&$rollover): void {
        if ($rollover && NativeDomainGuard::identityProjection($row)) {
            Carbon\Carbon::setTestNow(Carbon\Carbon::getTestNow()->copy()->addSecond());
            Carbon\CarbonImmutable::setTestNow(Carbon\Carbon::getTestNow());
        }
    });
    $roll = $new(placeholderComFixtureName('projection-rollover-placeholder.com')); $rollover = false;
    same('10.40', RetailLine::decimal($roll->domain->service->price), 'Clock rollover cannot reject admitted checkout');
    expect($roll->domain->service->timestamps, 'Timestamp mode remains native after success');
    Carbon\Carbon::setTestNow($clock->now()); Carbon\CarbonImmutable::setTestNow($clock->now());

    // Native model loaded first, owned reprice commits, then the real paid loop saves stale state.
    DB::table('services')->where('id', $s->id)->update(['price' => '9.99', 'status' => 'pending']);
    $staleNative = $s->fresh(); $reprice();
    (new App\Services\Service\RenewServiceService)->handle($staleNative);
    same('active', $s->fresh()->status, 'Stale clean native price cannot block paid activation');
    same('10.40', RetailLine::decimal($s->fresh()->price), 'Stale native paid loop preserves committed owned retail');
    same(null, $s->fresh()->expires_at, 'Stale native paid loop still normalizes expiry');

    // Owned refund decisions retain exact funded definitely-unsent evidence; native status remains writable.
    $held = $new(placeholderComFixtureName('projection-refund-placeholder.com')); $held->update(['state' => 'held', 'safe_code' => 'staff_review']);
    $role = Role::create(['name' => 'Projection reviewer', 'permissions' => ['admin.domains.manage', 'admin.invoices.update']]);
    $staff = commerceUser(); $staff->update(['role_id' => $role->id]);
    $refunds = new Refunds($clock);
    same(['amount' => $held->amount, 'currency' => 'USD'], $refunds->refundHeld($staff, $held->id, 'customer_cancelled'), 'Exact unsent refund round trip');
    same('cancelled', $held->domain->service->status, 'Refund projects only the original native Service');
    same(null, $held->domain->service->expires_at, 'Terminal projection keeps null expiry');
    same(null, $refunds->creditRejected($held->id), 'Refund capability cannot cause a second credit');
    expect(!NativeDomainGuard::identityProjection($held->domain->service), 'Refund grant removed');

    // No completion capability can be minted from paid status without current full funding.
    $unpaid = $new(placeholderComFixtureName('projection-unfunded-placeholder.com'), false);
    DB::table('invoices')->where('id', $unpaid->invoice_id)->update(['status' => 'paid']);
    commerceReject(static fn () => DB::transaction(function () use ($unpaid): void {
        $funding = Paymenter\Extensions\Servers\Domains\Money\Native\InvoiceFunding::lock($unpaid->invoice_id);
        $domain = $unpaid->domain()->lockForUpdate()->firstOrFail();
        $op = $domain->operations()->lockForUpdate()->sole();
        $funding->completeInitial($op, $domain);
    }));
    same('pending', $unpaid->domain->service->status, 'Unfunded completion cannot project Active');
    same(0, DB::transactionLevel(), 'All owned transactions close');
    echo "Exact native projection capabilities, forgery/refusal, single use and paid-loop schedules passed\n";
};
$cases['renewal-guard'] = static function () use (&$guard, &$clock, &$original, &$prepare, &$reconcile, &$d, &$service, &$before, &$page, &$schema, &$form, &$field, &$component, &$actions, &$action, &$calculated, &$save, &$refuseSave, &$changes, &$message, &$locked, &$e, &$priceRefusal, &$freshPrice, &$holderBinding, &$caps, &$priorInstant, &$expiredPrice, &$delete, &$user, &$parentPage, &$record, &$parentDelete, &$otherOwner, &$order, &$product, &$retained, &$spoofed, &$native, &$tlds, &$key, &$value, &$server, &$billing, &$bindings, &$bill, &$price, &$coupon, &$job): void {
    $guard = new NativeDomainGuard(new HolderPricing(), $clock); $guard->boot(); Queue::fake();
    [$original] = $prepare(placeholderComFixtureName('native-guard-placeholder.com')); same('succeeded', $reconcile->run($original->id)->state, 'Real completed holding');
    $d = $original->domain; $service = $d->service; $before = DB::table('invoice_items')->where('id', $original->invoice_item_id)->first();
    // Execute the actual native admin form's Recalculate Price action and EditRecord persistence method.
    $page = new App\Admin\Resources\ServiceResource\Pages\EditService;
    $page->record = $service;
    $schema = Filament\Schemas\Schema::make($page)->record($service);
    $form = App\Admin\Resources\ServiceResource::form($schema);
    $field = collect($form->getFlatComponents(true))->first(fn ($component) => $component instanceof Filament\Forms\Components\TextInput && $component->getName() === 'price');
    expect($field !== null, 'Native price field found');
    $actions = $field->getHintActions(); $action = reset($actions);
    $calculated = null;
    $action->evaluate($action->getActionFunction(), ['component' => $field, 'service' => $service]);
    $calculated = $field->getState();
    same($service->calculatePrice(), number_format($calculated, 2, '.', ''), 'Actual native admin recalc follows acquisition plan');
    expect(number_format($calculated, 2, '.', '') !== RetailLine::decimal($service->price), 'Acquisition recalc differs from holder annual retail');
    $save = new ReflectionMethod($page, 'handleRecordUpdate');
    // Take the real outer holding prefix before the actual native persistence method.
    $refuseSave = static function (array $changes, string $message) use ($d, $save, $page): void {
        $before = $d->service->fresh()->getRawOriginal();
        try {
            DB::transaction(static function () use ($d, $save, $page, $changes): void {
                $locked = HoldingLocks::take($d);
                $save->invoke($page, $locked['service'], $changes);
            });
        } catch (DomainException $e) {
            same($message, $e->getMessage(), 'Exact locked native save refusal: '.$e->getMessage());
            same($before, $d->service->fresh()->getRawOriginal(), 'Rejected native save leaves the persisted service unchanged');
            return;
        }
        expect(false, 'Expected locked native save refusal');
    };
    $priceRefusal = 'This change affects managed domain identity and was refused.';
    $refuseSave(['price' => $calculated], $priceRefusal); // Dirty acquisition price differs from holder retail.
    $refuseSave(['plan_id' => null], $priceRefusal);
    // Even a price matching retail requires owned authority, with recent or old synced costs.
    DB::table('services')->where('id', $service->id)->update(['price' => '9.99']);
    $freshPrice = (new HolderPricing())->renewal($d, 'USD', $clock->now());
    same('10.40', $freshPrice->retail, 'Native matching-price scenario uses current holder retail');
    $holderBinding = AccountBindings::binding(\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id', $d->server_id)->sole());
    expect($caps->cost($holderBinding, $d->tld) !== null, 'Matching-price scenario starts with a fresh observed cost');
    expect($freshPrice->retained, 'Fresh costs do not replace the contractual retained holder retail');
    $refuseSave(['price' => '10.40'], $priceRefusal);
    $priorInstant = $clock->instant; $clock->instant = $clock->now()->modify('+2 days');
    same(null, $caps->cost($holderBinding, $d->tld), 'Matching-price scenario also covers an expired observed cost');
    $expiredPrice = (new HolderPricing())->renewal($d, 'USD', $clock->now());
    expect($expiredPrice->retained, 'Expired cost uses retained retail in the locked price-save scenario');
    same('10.40', $expiredPrice->retail, 'Expired costs preserve the same contractual holder retail');
    $refuseSave(['price' => '10.40'], $priceRefusal);
    $clock->instant = $priorInstant;
    DB::table('services')->where('id', $service->id)->update(['price' => '10.40']);
    $delete = (new ReflectionMethod($page, 'getHeaderActions'))->invoke($page)[0]; $delete->record($service);
    commerceReject(fn () => $delete->evaluate($delete->getActionFunction(), ['data' => ['deleteExtensionServer' => false], 'record' => $service]));
    expect(Service::whereKey($service->id)->exists(), 'Actual native service delete action preserves holding');
    foreach ([[new App\Admin\Resources\UserResource\Pages\EditUser, $user],
        [new App\Admin\Resources\OrderResource\Pages\EditOrder, $service->order]] as [$parentPage, $record]) {
        $parentDelete = (new ReflectionMethod($parentPage, 'getHeaderActions'))->invoke($parentPage)[0]; $parentDelete->record($record);
        commerceReject(fn () => $parentDelete->evaluate($parentDelete->getActionFunction()));
        expect($record->fresh() !== null, 'Native parent delete action cannot cascade away a holding');
    }

    $otherOwner = commerceUser(); $order = $service->order;
    commerceReject(fn () => $order->update(['user_id' => $otherOwner->id]));
    same($user->id, (int) $order->fresh()->user_id, 'Holding order cannot be reparented');
    // An already-drifted historical parent must also fail closed before a native cascade.
    DB::table('orders')->where('id', $order->id)->update(['user_id' => $otherOwner->id]);
    commerceReject(fn () => $otherOwner->delete());
    DB::table('orders')->where('id', $order->id)->update(['user_id' => $user->id]);
    $otherOwner->delete(); expect(Service::whereKey($service->id)->exists(), 'Unrelated owner deletion leaves holding intact');
    foreach ([$user, $order->fresh(), $service, $product->fresh(), $service->plan, Invoice::findOrFail($original->invoice_id)] as $retained) {
        $spoofed = $retained->fresh()->forceFill(['id' => 999999]);
        commerceReject(fn () => $spoofed->delete());
        expect($retained->fresh() !== null, 'Original-key deletion guard preserves retained native evidence');
    }
    commerceReject(fn () => $service->fresh()->forceFill(['id' => 999999])->save());
    commerceReject(fn () => App\Models\InvoiceItem::findOrFail($original->invoice_item_id)->forceFill(['id' => 999999])->save());
    same('10.40', RetailLine::decimal($service->fresh()->price), 'Native admin cannot persist acquisition retail as renewal');
    same((array) $before, (array) DB::table('invoice_items')->where('id', $original->invoice_item_id)->first(), 'Admin recalc never reprices issued invoice');
    foreach (['plan_id' => null, 'product_id' => $native->product($tlds[1], 'register')->id, 'quantity' => 2,
        'currency_code' => 'EUR', 'user_id' => commerceUser()->id, 'coupon_id' => 99, 'price' => '0.00'] as $key => $value) {
        commerceReject(fn () => DB::transaction(fn () => $service->fresh()->update([$key => $value])));
    }
    commerceReject(fn () => $d->update(['price_mode' => 'complimentary']));
    commerceReject(fn () => $d->update(['billing_managed' => false]));
    commerceReject(fn () => $product->update(['server_id' => $tlds[1]->server_id]));
    commerceReject(fn () => $service->plan->update(['billing_period' => 3]));
    commerceReject(fn () => $service->plan->delete()); commerceReject(fn () => $product->delete());
    commerceReject(fn () => $service->configs()->create(['config_option_id' => 1, 'config_value_id' => 1]));
    commerceReject(fn () => Invoice::findOrFail($original->invoice_id)->items()->create(['reference_type' => Service::class,
        'reference_id' => $service->id, 'quantity' => 1, 'price' => '10.40', 'description' => 'Unexpected renewal']));
    // Exclusive tax must use the native gross service-price basis, once, without coupon discounts.
    config(['settings.tax_enabled' => true, 'settings.tax_type' => 'exclusive']);
    App\Models\TaxRate::create(['name' => 'Synthetic', 'country' => 'US', 'state' => null, 'rate' => 10]);
    $server = $product->fresh()->server; fixtureRules($server, ['early_renewal'=>true]);
    $billing = new DomainBilling($bindings, $guard, $clock,catalogue: $GLOBALS['caps']??null); $bill = $billing->invoice($d->id, $user);
    same('11.44', RetailLine::decimal($service->fresh()->price), 'Holder projection adds exclusive tax once');
    same('11.44', $bill->items->sole()->price, 'Invoice shares native gross tax basis');
    DB::table('services')->where('id', $service->id)->update(['price' => '9.99']);
    $refuseSave(['price' => '11.44'], $priceRefusal);
    same('9.99', RetailLine::decimal($service->fresh()->price), 'Native price edits require an owned projection even at current retail');
    // Unknown-cost retained retail also grants no manual edit authority under Option E.
    $price = Price::where(['server_id' => $server->id, 'action' => 'renew'])->sole(); $price->update(['wholesale' => null, 'cost_enabled' => null, 'revision' => $price->revision + 1]);
    DB::table('services')->where('id', $service->id)->update(['price' => '9.99']);
    $refuseSave(['price' => '11.44'], $priceRefusal);
    $service->fresh()->update(['status' => 'suspended', 'expires_at' => '2030-01-01']);
    same('suspended', $service->fresh()->status, 'Lifecycle-only save proceeds during unknown price');
    same(null, $service->fresh()->expires_at, 'Native date normalization survives lifecycle save');
    same('9.99', RetailLine::decimal($service->fresh()->price), 'Lifecycle save keeps the unchanged old price');
    // A retained complimentary mode permits lifecycle saves, without granting price-edit authority.
    DB::table('domains_domains')->where('id', $d->id)->update(['price_mode' => 'complimentary']);
    DB::transaction(static function () use ($d): void {
        $locked = HoldingLocks::take($d); $locked['service']->update(['status' => 'active']);
    });
    same('active', $service->fresh()->status, 'Complimentary lifecycle save proceeds');
    same('9.99', RetailLine::decimal($service->fresh()->price), 'Complimentary lifecycle save preserves retail');
    $refuseSave(['price' => '11.44'], $priceRefusal);
    DB::table('domains_domains')->where('id', $d->id)->update(['price_mode' => 'standard']);
    // Retained coupon association is usage accounting only; zero or missing acquisition-plan prices grant nothing.
    $coupon = Coupon::create(['code' => 'RETAIN', 'type' => 'percentage', 'value' => 100, 'recurring' => 0]);
    DB::table('services')->where('id', $service->id)->update(['coupon_id' => $coupon->id, 'status' => 'active']);
    $service->plan->prices()->delete();
    $refuseSave(['price' => $service->fresh()->calculatePrice()], $priceRefusal);
    same('9.99', RetailLine::decimal($service->fresh()->price), 'Coupon/plan-null zero cannot create complimentary renewal');
    same($coupon->id, (int) $service->fresh()->coupon_id, 'Coupon usage association retained');
    foreach ([App\Jobs\Server\CreateJob::class, App\Jobs\Server\UnsuspendJob::class,
        Paymenter\Extensions\Servers\Domains\Jobs\RunOperation::class] as $job) { Queue::assertNotPushed($job); }
    echo "Native admin recalc/save, tax, config, annual mapping, coupon and lifecycle guards passed\n";
};
nativeFixtureCases($cases, compact('clock'));
$nativeSuccessful = true;
