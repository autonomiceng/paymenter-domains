<?php
// Pending registration: the request owns recovery and its saved Purchase reply stays permission checked.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/staff-panel.php';
require_once __DIR__.'/Support/acquisition-evidence-fixture.php';
use Illuminate\Support\Facades\{Auth, DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ViewOperation;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Staff;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationSchema;
// Saving global settings reloads Paymenter settings from the table.
App\Models\Setting::updateOrCreate(['key'=>'company_name','settingable_type'=>null,'settingable_id'=>null],['value'=>'Example Hosting','type'=>'string','encrypted'=>false]);config(['settings.company_name'=>'Example Hosting']);

(new Paymenter\Extensions\Servers\Domains\Services\Installation)->install();
staffPanel(); [$held,$active,$long]=staffData(); Paymenter\Extensions\Servers\Domains\Services\DomainAuditSchema::install();
Illuminate\Support\Facades\View::addNamespace('domains',dirname(__DIR__).'/Domains/resources/views');
app()->instance(Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,new Paymenter\Extensions\Servers\Domains\Data\SystemClock);
$viewer=staffUser([Staff::VIEW]); Auth::setUser($viewer);
$customer=App\Models\User::create(['first_name'=>'Ada','last_name'=>'Lovelace','email'=>'ada@example.test','password'=>'synthetic-password']);
DB::table('domains_domains')->where('id',$active->id)->update(['user_id'=>$customer->id]);$active=$active->fresh();

// An uncertain registration owns its next action even when an observation job has saved read failures.
$pending=$active->replicate(); $pending->fill(['domain'=>'unconfirmed.example.com','sld'=>'unconfirmed','status'=>'registration_pending','service_id'=>9901,
    'provider_expires_at'=>null,'provider_order_id'=>null,'provider_domain_id'=>null,'observation'=>[]]); $pending->save();
$purchaseReply=['code'=>'545','text'=>'Error 545 - Name server does not exist'];
$request=\Paymenter\Extensions\Servers\Domains\Models\Operation::create(['domain_id'=>$pending->id,'server_id'=>$pending->server_id,
    'registrar_key'=>$pending->registrar_key,'account_fingerprint'=>$pending->account_fingerprint,'service_id'=>$pending->service_id,
    'authority_generation'=>$pending->authority_generation,'operation_key'=>'saved-purchase-refusal','action'=>'register','state'=>'uncertain',
    'safe_code'=>'reconciliation_required','currency'=>'USD','amount'=>'18.00','payload'=>[],
    'policy'=>[],'funding'=>[]]);
fixturePurchaseAttempt($request, new DateTimeImmutable, \Paymenter\Extensions\Servers\Domains\Operations\Authority\WireOutcome::unknown([
    'execution'=>['disposition'=>'unknown','send_state'=>'possibly_sent','reason'=>'unresolved','discrepancies'=>[]],
    'evidence'=>['registrarReply'=>$purchaseReply],
]));
$pendingWork=DB::table('domains_observation_work')->insertGetId(['server_id'=>$pending->server_id,'account_fingerprint'=>$pending->account_fingerprint,
    'domain_id'=>$pending->id,'generation'=>$pending->authority_generation,'due_at'=>time()+60,'safe_code'=>'read_failed','tries'=>4]);
$metadataViewer=staffUser([Staff::VIEW,Staff::METADATA]);
$pendingPage=Livewire::actingAs($metadataViewer)->test(ViewDomain::class,['record'=>$pending->id]);
$checkLink = static function (string $html) use ($request): void {
    $dom = new DOMDocument;
    @$dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
    $links = (new DOMXPath($dom))->query('//a[normalize-space(.)="Check request #'.$request->id.'"]/@href');
    $expected = OperationResource::getUrl('view', ['record'=>$request->id]);
    expect(in_array($expected, array_map(static fn (DOMAttr $link) => $link->value, iterator_to_array($links)), true), 'The page links to the original request');
};
$checkLink($pendingPage->html());
$pendingPage->assertSee('Registration not confirmed by the registrar.')->assertSee('Check request #'.$request->id)
    ->assertSee('Error 545 - Name server does not exist')->assertDontSee('No read queued')->assertDontSee('Registrar reads keep failing')
    ->assertDontSee('The registrar read failed.')->assertActionHidden('resume_observation');
Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$pending->id])->assertDontSee('Error 545 - Name server does not exist');
// Unreadable request data keeps the notice and its request link, whether reading it throws or returns unreadable.
$operation = DB::table('domains_operations')->where('id', $request->id);
$reply = DB::table(OperationSchema::EVIDENCE)->where(['operation_id' => $request->id, 'kind' => 'reply']);
foreach (['policy' => [$operation, 'enom_test_reconciliation_call_cap'], 'evidence' => [$reply, 'reconciliation_required']] as $field => [$data, $code]) {
    $original = $data->value($field);
    $data->update([$field => 'd09-explicit-unreadable-fixture']);
    $operation->update(['safe_code' => $code]);
    $unreadablePage=Livewire::actingAs($metadataViewer)->test(ViewDomain::class,['record'=>$pending->id])->assertSuccessful()
        ->assertSee('Registration not confirmed by the registrar.')->assertSee(\Paymenter\Extensions\Servers\Domains\Admin\Support\DomainFacts::UNREADABLE)
        ->assertSee('Check request #'.$request->id)->assertDontSee('Error 545 - Name server does not exist');
    $checkLink($unreadablePage->html());
    if($field==='policy'){Livewire::actingAs($metadataViewer)->test(ViewOperation::class,['record'=>$request->id])
        ->assertSuccessful()->assertSee(\Paymenter\Extensions\Servers\Domains\Admin\Support\DomainFacts::UNREADABLE);}
    $data->update([$field => $original]);
    $operation->update(['safe_code'=>$request->safe_code]);
}
same(4,DB::table('domains_observation_work')->where('id',$pendingWork)->value('tries'),'Display preserves saved observation work');
$pending->update(['observation'=>['record_failure'=>['identity'=>ObservationRecords::identity($pending),'code'=>'domain_not_in_account','at'=>gmdate(DATE_ATOM)]]]);
Livewire::actingAs($metadataViewer)->test(ViewDomain::class,['record'=>$pending->id])->assertSee('Registration not confirmed by the registrar.')
    ->assertSee('Check request #'.$request->id)->assertDontSee('Register or transfer the domain')->assertDontSee('No read queued');
// Resume sync waits for the registration, so a stopped sync links the running registration request that the status line does not name.
$operation->update(['state'=>'running','safe_code'=>null]);
$pending->update(['observation'=>[]]);ObservationRecords::hold($pending->fresh(),'records_unavailable',new DateTimeImmutable());
Livewire::actingAs($metadataViewer)->test(ViewDomain::class,['record'=>$pending->id])
    ->assertSee('Registrar records can sync after registration is confirmed.')->assertSee('Check request #'.$request->id);
echo "Pending registration staff evidence passed.\n"; $nativeSuccessful=true;
