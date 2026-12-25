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
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationSchema;
// Saving global settings reloads Paymenter settings from the table.
App\Models\Setting::updateOrCreate(['key'=>'company_name','settingable_type'=>null,'settingable_id'=>null],['value'=>'Example Hosting','type'=>'string','encrypted'=>false]);config(['settings.company_name'=>'Example Hosting']);

(new \Paymenter\Extensions\Servers\Domains\Installation\Installation)->install();
staffPanel(); [$held,$active,$long]=staffData(); Paymenter\Extensions\Servers\Domains\Audit\EventSchema::install();
Illuminate\Support\Facades\View::addNamespace('domains',dirname(__DIR__).'/Domains/resources/views');
app()->instance(Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,new \Paymenter\Extensions\Servers\Domains\Support\SystemClock);
$viewer=staffUser([Staff::VIEW]); Auth::setUser($viewer);
$customer=App\Models\User::create(['first_name'=>'Ada','last_name'=>'Lovelace','email'=>'ada@example.test','password'=>'synthetic-password']);
DB::table('domains_domains')->where('id',$active->id)->update(['user_id'=>$customer->id]);$active=$active->fresh();

// An uncertain registration owns its next action even when an observation job has saved read failures.
$pending=$active->replicate(); $pending->fill(['domain'=>'unconfirmed.example.com','sld'=>'unconfirmed','status'=>'registration_pending','service_id'=>9901,
    'provider_expires_at'=>null,'provider_domain_id'=>null,'observation'=>[]]); $pending->save();
$purchaseReply=['code'=>'545','text'=>'Error 545 - Name server does not exist'];
$request=\Paymenter\Extensions\Servers\Domains\Models\Operation::create(['domain_id'=>$pending->id,'server_id'=>$pending->server_id,
    'registrar_key'=>$pending->registrar_key,'account_fingerprint'=>$pending->account_fingerprint,'service_id'=>$pending->service_id,
    'authority_generation'=>$pending->authority_generation,'operation_key'=>'saved-purchase-refusal','action'=>'register','state'=>'uncertain',
    'safe_code'=>'reconciliation_required','payload'=>[],
    'policy'=>[],...MoneyFacts::blank()]);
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
    expect(in_array($expected, array_map(static fn (DOMAttr $link) => $link->value, iterator_to_array($links)), true), 'staff.held: The page links to the original request');
};
$checkLink($pendingPage->html());
$pendingPage->assertSee('Registration not confirmed by the registrar.')->assertSee('Check request #'.$request->id)
    ->assertSee('Error 545 - Name server does not exist')->assertDontSee('No read queued')
    ->assertDontSee('The registrar read failed.')->assertActionHidden('resume_observation');
Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$pending->id])->assertDontSee('Error 545 - Name server does not exist');
echo "Pending registration staff evidence passed.\n"; $nativeSuccessful=true;
