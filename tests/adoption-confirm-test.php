<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/operation-row.php';
// Exact case effects are compared across processes, and no FakeClock is bound: keep the fixture boot instant.
$nativeFixedClock=true;
require __DIR__.'/Support/adoption-confirm.php';
require_once __DIR__.'/Support/reserved-fixtures.php';
require_once __DIR__.'/Support/fixture-cases.php';
require_once __DIR__.'/Support/observation-work.php';
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer;
use Paymenter\Extensions\Servers\Domains\Money\Allocations\{RenewalFunding, RenewalReservation};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\DomainObservation;
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeDispatch;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget;
use Paymenter\Extensions\Servers\Domains\Renewal\RenewalRequest;
use App\Models\{Invoice, InvoiceItem, Server, Service, ServiceCancellation};
use Paymenter\Extensions\Servers\Domains\Holding\Customer\NameHosting;
use Illuminate\Support\Facades\{DB, Queue};
use Paymenter\Extensions\Servers\Domains\Data\Money;
use Paymenter\Extensions\Servers\Domains\Data\Adoption\StaffContext;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingAnchor;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\RenewalReminders;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\{DomainBilling, RenewalCycles};
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAuthority;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalStop;
// Confirmed adoption cases share one committed-fixture preparation; each case restores rows, schema, listeners,
// container, config, clocks and fake ports before the next.
extract($fixture=adoptionCommitFixture());
// Atomic adoption history, rollback, end-of-period cancellation and all renewal stops.
$cases['consequences']=static function()use($fixture):void {extract($fixture);
require dirname(__DIR__).'/Domains/routes/owned.php'; app('router')->getRoutes()->refreshNameLookups();
$server = $product->server;
fixtureRules($server, ['early_renewal'=>true]);
$invoices = [];
foreach (['paid', 'cancelled', 'pending'] as $status) {
    $invoice = Invoice::create(['user_id' => $owner->id, 'currency_code' => 'USD', 'status' => $status]);
    $item = InvoiceItem::create(['invoice_id' => $invoice->id, 'reference_type' => $service->getMorphClass(), 'reference_id' => $service->id,
        'description' => 'Historical '.$status.' registration invoice', 'quantity' => 1, 'price' => '10.00']);
    $invoices[$status] = [$invoice, $item];
}
$context = new StaffContext($staff->id, 'Confirmed original customer service and historical relations', true);
same('unresolved_debt', $reader->preview($target, $context)->code, 'Dispatchable unpaid native debt blocks even with do-not-renew');
DB::table('invoice_items')->where('id', $invoices['pending'][1]->id)->delete(); DB::table('invoices')->where('id', $invoices['pending'][0]->id)->delete();
DB::table('roles')->where('id', $staff->role_id)->update(['permissions' => json_encode(array_values(array_diff($permissions, ['admin.invoices.view'])))]);
$review = $reader->preview($target, $context); same('ready', $review->code, 'Paid/cancelled exact same-owner history eligible without invoice write authority');
$a = $review; $confirm = fn () => $commit->confirm($a->ticket(), $staff);
$money = scenarioMoney(); $native = $service->fresh()->getAttributes();
$failure = true;
ServiceCancellation::created(static function () use (&$failure): void { if ($failure) { $failure = false; throw new DomainException('Injected cancellation failure'); } });
$refused = false; try { $confirm(); } catch (DomainException) { $refused = true; }
expect($refused, 'Injected cancellation failure refused');
same([0,0], [Domain::count(), ServiceCancellation::count()], 'Whole transaction rolled back');
same($native, $service->fresh()->getAttributes(), 'Native projection rolls back'); same($money, scenarioMoney(), 'Failure leaves finances byte-identical');
$lateHoldingRead=false;$cancellationOrder=[];
DB::listen(static function($query)use(&$lateHoldingRead):void{
    if(DB::transactionLevel()!==1){return;}
    $sql=strtolower($query->sql);
    if(str_starts_with($sql,'select * from "users"')){$lateHoldingRead=false;}
    if(str_starts_with($sql,'select ')&&str_contains($sql,'from "domains_domains"')){$lateHoldingRead=true;}
});
App\Models\ServiceCancellation::creating(static function()use(&$cancellationOrder,&$lateHoldingRead):void{$cancellationOrder[]=$lateHoldingRead;});
$d = $confirm(); $c = ServiceCancellation::sole();
same([false],$cancellationOrder,'New holding cancellation precedes domain/adoption reads under the native prefix');
same('end_of_period', $c->type, 'import.no-renewal: Adoption uses end-of-period cancellation'); same($service->id, (int) $c->service_id, 'Cancellation is on domain service');
same($c->id, (int) $d->snapshot['holding']['cancellation_id'], 'Durable cancellation identity'); same('active', $service->fresh()->status, 'Display stays active'); same(null, $service->fresh()->expires_at, 'Native expiry remains null');
same($staff->id, $d->snapshot['holding']['actor_id'], 'Imported actor is retained');
same($context->reason, $d->snapshot['holding']['reason'], 'Imported reason is retained');
// A retained billing-window alert must never contradict original renewal-off intent.
staffPanel(); \Illuminate\Support\Facades\Auth::login($staff);
$d->update(['observation' => [...($d->observation ?? []), 'adoption_review' => ['inside_issue_window' => true, 'near_due' => true]]]);
$facts = \Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions::for($d->fresh());
same(['Off', 'Set at import'], [$facts['Renewal']['value'], $facts['Renewal']['sub']], 'Renewal-off staff fact reflects original intent');
same(null, \Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainNotices::notice($d->fresh()), 'Renewal off at import: no cutoff notice');
\Livewire\Livewire::actingAs($staff)->test(\Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain::class, ['record' => $d->id])
    ->assertSee('Set at import')->assertDontSee('Imported after the invoice date');
same($money, scenarioMoney(), 'Adoption history never rewrites invoice/payment/reference/credit'); same(0, Operation::count(), 'History never fabricates operation/funding/refund candidates');
(new App\Listeners\CancellationCreatedListener)->handle(new App\Events\ServiceCancellation\Created($c));
same('active', $service->fresh()->status, 'Native end-of-period listener cannot terminate adoption'); same($money, scenarioMoney(), 'Native cancellation listener does not cancel history');
$authority = scenarioAuthority($d);
$clock->time = $clock->time->modify('+1 day'); same($d->id, $confirm()->id, 'Duplicate returns original adopted holding');
same(1, ServiceCancellation::count(), 'Duplicate reuses original cancellation'); same($authority, scenarioAuthority($d), 'Duplicate preserves authority bytes');
$l = DB::transaction(fn () => HoldingLocks::take($d)); same('adoption', $l['identity_source']['kind'], 'DNR has structural adoption identity');
same('adoption', HoldingAnchor::resolve($l)->kind, 'DNR read-only anchor available'); expect(RenewalStop::blocksRenewal($l), 'Original DNR blocks issued as well as future authority');
$clock->time = new DateTimeImmutable('2027-09-29T00:00:00Z'); $billing = new DomainBilling($bindings, $guard, $clock,catalogue: $GLOBALS['caps']??null);
same(null, $billing->invoice($d->id), 'Scheduled adoption renewal-off creates no invoice');
$refuse = static function (callable $call, string $label): void { $yes = false; try { $call(); } catch (DomainException|LogicException $e) { $yes = true; } expect($yes, $label); };
$refuse(fn () => $billing->invoice($d->id, $owner), 'Manual renewal-off refused');
$refuse(fn () => (new RenewalCycles($bindings, $clock))->complimentary($d->id, $staff, 1, new Money('8.00', 'USD'), 'reviewed'), 'Complimentary renewal-off refused');
$alerts = []; $schedule = ['before' => [1, 7, 30], 'after' => [1]];
foreach (['2027-09-20' => 'domains_domain_expiring', '2027-10-13' => 'domains_domain_expiring', '2027-10-19' => null, '2027-10-21' => 'domains_domain_expired'] as $day => $template) {
    $clock->time = new DateTimeImmutable($day.'T00:00:00Z'); $notice = RenewalReminders::plan($l, $schedule, $clock->now(), $alerts, $bindings);
    same([$template, $template ? [true, null] : null, []], [$notice['template'] ?? null, $notice ? [$notice['data']['plain'], $notice['data']['invoice']] : null, $alerts], 'Adopted renewal-off gets only the required plain notice: '.$day);
}
$ports = new \Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerPorts();
$presenter = new \Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains($clock, $ports);
same('Expired', $presenter->present($d, false)->status, 'Null-native-expiry adopted display becomes expired without writes');
same('active', $d->fresh()->status, 'Expired display never terminates ledger holding'); same('example.com', $d->fresh()->reservation_name, 'Expired holding retains name');
same($money, scenarioMoney(), 'Every renewal-off entry leaves all financial history unchanged'); same(0, Operation::count(), 'No manual or complimentary operation');
// A fully funded synthetic externally inserted issued row must not bypass the stop.
$issued = Invoice::create(['user_id' => $owner->id, 'currency_code' => 'USD', 'status' => 'pending', 'due_at' => '2027-10-13']);
$issued->send_create_email = false;
$line = $issued->items()->create(['reference_type' => null, 'reference_id' => null, 'description' => 'Synthetic already issued renewal', 'quantity' => 1, 'price' => '10.00']);
App\Helpers\ExtensionHelper::addPayment($issued, null, '10.00');
$money = scenarioMoney();
$op = Operation::create(operationRow(['domain_id' => $d->id, 'service_id' => $d->service_id, 'server_id' => $d->server_id, 'registrar_key' => $d->registrar_key,
    'account_fingerprint' => $d->account_fingerprint, 'authority_generation' => $d->authority_generation, 'operation_key' => RenewalCycles::key($d),
    'action' => 'renew', 'term' => 1, 'state' => 'queued', 'funding_basis' => 'paid_invoice',
    'base_expires_at' => $d->provider_expires_at, 'expected_expires_at' => $d->provider_expires_at->addYear(), 'payload' => [],
    'policy' => ['price' => ['annual_gross' => '10.00'], 'calendar' => ['due' => '2027-10-13'], 'renewal' => ['confirmed_revision' => $d->confirmed_revision, 'provider_domain_id' => $d->provider_domain_id, 'term' => 1,
        'product_id' => (int) $service->product_id, 'annual_plan_id' => (int) $service->plan_id, 'user_id' => (int) $service->user_id, 'order_id' => (int) $service->order_id]]], $line));
$l = DB::transaction(fn () => HoldingLocks::take($d));
$counterfactual = $l; $counterfactual['advisory']=true; $counterfactual['domain'] = clone $d; $counterfactual['domain']->snapshot = ['holding' => [...$d->snapshot['holding'], 'do_not_renew' => false]]; $counterfactual['cancel'] = collect();
$reservation = RenewalFunding::requireCurrent($op, $counterfactual);
expect($reservation instanceof RenewalReservation, 'Funded fixture has no independent funding refusal masking DNR');
try {
    RenewalFunding::requireCurrent($op, $l);
    throw new LogicException('Funded issued execution admitted a stopped renewal');
} catch (DomainException $stop) {
    $stopReason = $stop->getMessage();
}
$refuse(fn () => RenewalFunding::requireAuthority($op, $l), 'Issued funding authority respects original DNR');
$refuse(fn () => (new RenewalAuthority($bindings, $clock,offers: $GLOBALS['caps']??null))->capture(new RenewalRequest($d->id, $d->authority_generation, $d->confirmed_revision, $d->provider_expires_at->format('Y-m-d'), $d->provider_domain_id, 1, $op->operation_key)), 'Issued admission respects original DNR');
$dispatch = new RuntimeDispatch($clock); same(false, $dispatch->current($op), 'Installed renewal dispatch entry suppresses DNR');
$queued = count(Queue::pushedJobs()); $dispatch->enqueue($op->id, true); same($queued, count(Queue::pushedJobs()), 'DNR enqueue emits no job hint');
$accepted = new \Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalAcceptance($binding, true, true, 25);
$features = new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteFeatures(renewal: true);
$authorityPort = new RenewalAuthority($bindings, $clock,offers: $GLOBALS['caps']??null);
$admission = new \Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAdmission($authorityPort, $bindings, $accepted, $clock);
$engine = new \Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalExecution($bindings, $authorityPort, $admission, $accepted, $features, $clock);
$writes = 0; $writer = new \Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RenewalWriter($binding, $features, $accepted, fn () => $engine, static function () use (&$writes): never { $writes++; throw new LogicException('Forbidden renewal send'); });
$calls = count($wire->calls);
// The executor reaches the stopped renewal only at an account that sends: a Live one the site lists, with its requests approved.
$outside = config('domains'); approvedEnomLiveFixture($binding->serverId);
same('held', $engine->run($op->id, $writer)->state, 'Direct installed executor holds funded DNR before admission');
same('renewal_funding_or_authority', $op->fresh()->safe_code, 'Executor reaches current funding/authority refusal');
same([$calls, 0], [count($wire->calls), $writes], 'No read or monetary command from DNR executor');
// Inject an exact live grant to exercise consume independently of executor admission.
$descriptor = new \Paymenter\Extensions\Servers\Domains\Operations\AdmittedOperation($binding,
    new \Paymenter\Extensions\Servers\Domains\Data\Query($d->domain, \Paymenter\Extensions\Servers\Domains\Data\Action::Renew, 1),
    $op->operation_key, 'synthetic-claim', $d->authority_generation, 'synthetic-funding', str_repeat('a', 64), new Money('8.00', 'USD'),
    new \Paymenter\Extensions\Servers\Domains\Data\DateEvidence($d->provider_expires_at->format('Y-m-d'), \Paymenter\Extensions\Servers\Domains\Data\ExpiryPrecision::Date, 'renewal_base'));
$ctx = requestContext($binding, CallConsumer::Staff, $clock, 60, 1);
$grantMap = (new ReflectionProperty($engine, 'grants'))->getValue($engine);
$grantMap[$descriptor] = ['context' => $ctx, 'stamp' => $l['stamp'], 'id' => $op->id,
    'revision' => $op->fresh()->transition_revision, 'mode' => 'ordinary', 'writer' => $writer,
    'binding' => $binding, 'query' => $descriptor->query, 'claim' => 'synthetic-claim', 'digest' => str_repeat('a', 64)];
try {
    $engine->consume($descriptor, $ctx, $writer);
    throw new LogicException('Last local consume boundary admitted a stopped renewal');
} catch (\Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RenewalUnsent $refusal) {
    expect($refusal->getPrevious()?->getMessage() === $stopReason, 'Final consume preserves the funding authority refusal');
}
// The refused grant is spent: the writer now has no grant and refuses before the wire.
try { $writer->renew($descriptor, $ctx); throw new LogicException('Writer sent without a live grant'); }
catch (DomainException $missing) { same('No live renewal grant.', $missing->getMessage(), 'Writer refuses a descriptor without a live grant'); }
same(0, $writes, 'Final consume never reaches writer');
config(['domains' => $outside]);
// Sent original attempts still need outcome reconciliation; no second execution is authorized.
foreach (['pending', 'uncertain'] as $sentState) {
    DB::table('domains_operations')->where('id', $op->id)->update(['state' => $sentState]);
    expect($dispatch->current($op->fresh()), 'DNR retains original '.$sentState.' outcome reconciliation');
}
$retainedCancellation=$c->getRawOriginal();$retainedAdoption=$d->getRawOriginal('snapshot');
foreach(['type'=>'immediate','service_id'=>$service->id+999,'reason'=>'Changed original renewal stop']as$field=>$value){
    $candidate=$c->fresh();$refused=false;
    try{$candidate->update([$field=>$value]);}catch(Illuminate\Validation\ValidationException $e){
        same('This cancellation stopped renewal when the domain was imported, so it has to stay.',$e->errors()['reason'][0]??null,'Retained cancellation update has its exact refusal');$refused=true;
    }
    expect($refused,'Original cancellation '.$field.' update is guarded');
    same($retainedCancellation,$c->fresh()->getRawOriginal(),'Update refusal retains cancellation bytes');
    same($retainedAdoption,$d->fresh()->getRawOriginal('snapshot'),'Update refusal retains adoption identity');
    same($money,scenarioMoney(),'Update refusal retains financial history');
}
$refusedDelete = false; try { $c->delete(); } catch (Illuminate\Validation\ValidationException) { $refusedDelete = true; }
expect($refusedDelete, 'Original adoption cancellation deletion is guarded');
same(1, ServiceCancellation::count(), 'Original renewal stop retained');
$projected = ServiceCancellation::query()->select('id')->findOrFail($c->id); $refusedDelete = false;
try { $projected->delete(); } catch (Illuminate\Validation\ValidationException) { $refusedDelete = true; }
expect($refusedDelete && ServiceCancellation::count() === 1, 'A projected cancellation without its service ID is still guarded');
DB::table('service_cancellations')->where('id', $c->id)->delete();
expect(RenewalStop::stopped(RenewalStop::read($d)), 'Removing native cancellation never means renewal on');
$refuse(fn () => $billing->invoice($d->id, $owner), 'Missing original cancellation requires review, never grants renewal');
same($money, scenarioMoney(), 'Synthetic issued-row probing never changes history finances');
};
// Ordinary holding discovery does not require an adoption wake.
$cases['discovery']=static function()use($fixture):void {extract($fixture);
$r=$reader->preview($target,$context); same('ready',$r->code,'Adoption preview is ready');$money=scenarioMoney();$calls=count($wire->calls);
$d=$commit->confirm($r->ticket(), $staff);
same('adopted',$d->fresh()->provenance,'Adoption is committed');
same($calls+4,count($wire->calls),'Confirmation reads registrar once');
$authority=scenarioAuthority($d);
// Start the ordinary scheduler without any retained account or holding work.
DB::table('domains_observation_work')->where('domain_id',$d->id)->delete();
fixtureScan('holding',(int)$d->server_id);
$observer=new DomainObservation($bindings,$clock,new AccountReadBudget($clock));
$work=observationFixtureScheduler($observer,$clock,$fixturePorts);
$reads=fn()=>count(array_filter($wire->calls,fn($call)=>$call[0]==='GetDomainInfo'));
$before=$reads();
$work->tick(2);
same([$before+1,$d->domain,true],[$reads(),$d->fresh()->observation['facts']['name']??null,$d->fresh()->observation['facts']['owned']??null],'Ordinary account enrollment and holding discovery read the adopted holding');
same($d->id,$commit->confirm($r->ticket(), $staff)->id,'Replay returns the original holding');
$work->tick(2);
same($before+1,$reads(),'Replay adds no second holding read');
same($authority,scenarioAuthority($d),'Discovery and replay preserve adoption authority');
same($money,scenarioMoney(),'Discovery and replay preserve finances');
};
// Retained cancellation reuse, immediate conflict and exact-object grant isolation.
$cases['intent']=static function()use($fixture):void {extract($fixture);
// Privileged fixtures represent retained native intent, not a new adoption writer.
$id = DB::table('service_cancellations')->insertGetId(['service_id' => $service->id, 'type' => 'immediate', 'reason' => 'Conflicting old cancellation', 'created_at' => now(), 'updated_at' => now()]);
$r = $reader->preview($target, $context); $money = scenarioMoney();
expect($r->code !== 'ready', 'Immediate cancellation conflict refuses preview'); same(0, Domain::count(), 'Conflicting cancellation creates no holding');
DB::table('service_cancellations')->where('id', $id)->update(['type' => 'end_of_period']);
$r = $reader->preview($target, $context); same('ready', $r->code, 'Existing end-of-period can be retained');
$a = $r; same(true, $a->evidence['do_not_renew'], 'Existing stop cannot become renewal on');
$d = $commit->confirm($a->ticket(), $staff);
same($id, (int) $d->fresh()->snapshot['holding']['cancellation_id'], 'Original cancellation ID reused'); same(1, ServiceCancellation::count(), 'No duplicate cancellation');
same('end_of_period', ServiceCancellation::sole()->type, 'Retained type never immediate'); same($money, scenarioMoney(), 'Existing intent does not rewrite history');
// Event-time clones and unrelated guarded objects never inherit the exact-object grant.
DB::table('domains_domains')->where('id', $d->id)->delete();
DB::table('service_cancellations')->where('id', $id)->delete(); DB::table('services')->where('id', $service->id)->update(['status' => 'pending']);
DB::table('invoices')->delete();
$seen = false; ServiceCancellation::creating(static function (ServiceCancellation $c) use (&$seen): void {
    if ($seen) { return; } $seen = true; $clone = clone $c; $clone->save();
    same('immediate', $clone->fresh()->type, 'Clone uses ordinary unpaid-cancellation guard, not adoption grant');
    throw new DomainException('Injected cross-object cancellation save');
});
$r = $reader->preview($target, new Paymenter\Extensions\Servers\Domains\Data\Adoption\StaffContext($staff->id, 'Verify isolated grant', true));
$a = $r; $yes = false;
try { $commit->confirm($a->ticket(), $staff); } catch (DomainException) { $yes = true; }
expect($seen && $yes, 'Nested other-object cancellation aborts adoption'); same(0, Domain::count(), 'Cross-object callback rolls holding back'); same(0, ServiceCancellation::count(), 'Cross-object callback rolls cancellation back');
};
// The customer's hosting on a server keeps the name: Confirm imports the domain beside it, and the domain finds it as its hosting.
$cases['hosting']=static function()use($fixture):void {extract($fixture);
$panel = Server::create(['name' => 'Synthetic hosting', 'extension' => 'SyntheticHosting', 'type' => 'server', 'enabled' => true]);
$hostingProduct = $product->replicate(); $hostingProduct->slug = 'synthetic-hosting'; $hostingProduct->server_id = $panel->id; $hostingProduct->save();
$hosting = Service::withoutEvents(static function()use($owner,$order,$hostingProduct,$plan):Service {
    $row = Service::create(['user_id'=>$owner->id,'order_id'=>$order->id,'product_id'=>$hostingProduct->id,
        'plan_id'=>$plan->id,'quantity'=>1,'price'=>'5.00','currency_code'=>'USD','status'=>'active']);
    $row->properties()->create(['key'=>'domain','value'=>'Example.com.']); return $row;
});
$r = $reader->preview($target, $context); same('ready', $r->code, 'Hosting on a server does not block the import');
$d = $commit->confirm($r->ticket(), $staff);
same(['adopted', 'active', 'active'], [$d->fresh()->provenance, $service->fresh()->status, $hosting->fresh()->status], 'Confirm imports the domain and leaves the hosting as it was');
expect(NameHosting::active($owner->id, 'example.com'), 'The imported domain finds that hosting as its own');
};
$cases['cutoff']=static function()use($fixture):void {extract($fixture);
    foreach ($wire->payloads as $key=>$body) { $wire->payloads[$key]=str_replace('10/19/2027','10/25/2026',$body); }
    DB::table('domains_prices')->where('action','renew')->update(['cost_enabled'=>null]);
    $review=$reader->preview($target,$context);
    same('2026-10-19',$review->evidence['calendar']['due'],'Review occurs on the cutoff');
    $d=$commit->confirm($review->ticket(),$staff);
    $result=$d->observation['adoption_review'];
    same([null,false,true],[$review->details['renewal_due'],$result['inside_issue_window'],$result['near_due']],'No ordinary invoice scheduled from the due day onward');
    same(['unknown_margin',null],[$review->details['price_notice'],$result['price']??null],'Missing cost warns at review without labelling the domain');
};
$cases['draft']=static function()use($fixture):void {extract($fixture);
    DB::table('properties')->where('id', $property->id)->update(['value'=>'another.example']);
    $draft = new \Paymenter\Extensions\Servers\Domains\Data\Adoption\Target('example.com', null, $owner->id, $binding->serverId, $binding->environment);
    $day = '2020-05-06';
    $context = new StaffContext($staff->id, 'Matched the original order.', true, $day);
    same('mapping_unconfirmed', $reader->preview($draft,new StaffContext($staff->id,'Future date',false,'2030-01-02'))->code, 'A future original order date is refused');
    $preview = fn () => $reader->preview($draft, $context);
    $role = fn (array $grants) => DB::table('roles')->where('id',$staff->role_id)->update(['permissions'=>json_encode([...$permissions,...$grants])]);
    foreach (['admin.orders.create','admin.services.create'] as $grant) {
        $role([$grant]); $read = $preview();
        same('ready', $read->code, 'Preview needs no create grants');
        try { $commit->confirm($read->ticket(),$staff); throw new RuntimeException('Missing create grant accepted'); }
        catch (\Paymenter\Extensions\Servers\Domains\Holding\Adoption\AdoptionRefused $e) {
            same(\Paymenter\Extensions\Servers\Domains\Data\Adoption\RefusalCode::Permission,$e->reason,'Both create permissions required to confirm');
        }
    }
    $role(['admin.orders.create','admin.services.create']);
    $counts = fn () => [App\Models\Order::count(), Service::count(), App\Models\Property::count(), Domain::count(), ServiceCancellation::count()];
    $before = $counts(); $money = scenarioMoney();
    $review = $preview(); same('ready', $review->code, 'New service review');
    same(null, $review->evidence['native_identity']['service_id'], 'No invented service');
    same($before, $counts(), 'Review inserts nothing');
    $confirm = fn () => $commit->confirm($review->ticket(), $staff);
    $wire->payloads['GetRenew'] = '<auto-renew>true</auto-renew>';
    try { $confirm(); throw new RuntimeException('Changed registrar facts accepted'); } catch (DomainException) {}
    same($before, $counts(), 'Fresh check refused');
    $wire->payloads['GetRenew'] = '<auto-renew>false</auto-renew>';
    $fail = true;
    ServiceCancellation::created(static function () use (&$fail): void { if ($fail) { $fail = false; throw new DomainException('Injected failure'); } });
    try { $confirm(); throw new RuntimeException('Cancellation failure accepted'); } catch (DomainException) {}
    expect(!$fail, 'Reached cancellation after native creation');
    same($before, $counts(), 'Failure rolls back every new native row');
    $domain = $confirm(); $created = $domain->service;
    $siteDay = fn ($at) => $at->setTimezone(\Paymenter\Extensions\Servers\Domains\Presentation\StaffTime::zone())->toDateString();
    same([$day,$day,$day],[$review->details['original_order_date'],$siteDay($created->created_at),$siteDay($created->order->created_at)],'Only the new order and service use the reviewed original day');
    expect($created->updated_at->gt($created->created_at) && $created->properties()->sole()->created_at->gt($created->created_at),'Import records and edits keep their own time');
    same(array_map(fn ($n) => $n + 1, $before), $counts(), 'import.create: One order, service, property, domain and stop');
    same([$owner->id,$product->id,$plan->id,'USD',1,null,null,'active','example.com'], [$created->user_id,$created->product_id,$created->plan_id,$created->currency_code,$created->quantity,$created->billing_agreement_id,$created->expires_at,$created->status,$created->properties()->sole()->value], 'Customer gets annual active domain');
    same($review->evidence['retail']['annual_gross'], number_format((float)$created->price,2,'.',''), 'Tax applied once');
    same(ServiceCancellation::sole()->id, $domain->snapshot['holding']['cancellation_id'], 'New service keeps renewal stop');
    $calls = count($wire->calls); $clock->time = $clock->now()->modify('+1 day');
    same($domain->id, $confirm()->id, 'Draft replay returns the original holding');
    same($calls, count($wire->calls), 'Replay makes no request');
    same([], array_diff(array_column($wire->calls,0), ['GetDomainInfo','GetRenew','GetDomainExp','GetExtendInfo']), 'Only exact-name reads');
    same($money, scenarioMoney(), 'No invoice, credit or charge'); same(0, Operation::count(), 'No request queued');
};
nativeFixtureCases($cases,$fixture);
$nativeSuccessful=true;
