<?php
// Native reminder review and all fallback slots. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';require __DIR__.'/Support/staff-panel.php';
require_once __DIR__.'/Support/FakeRegistrar.php';
use Illuminate\Support\Facades\{DB,Route};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\{DomainDecisions, DomainNotices, StaffDomainSync};
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Paymenter\Extensions\Servers\Domains\Tests\FakeClock;
(new \Paymenter\Extensions\Servers\Domains\Installation\Installation)->install();
$instant = new DateTimeImmutable(NATIVE_FIXTURE_INSTANT);
$timestamp = $instant->getTimestamp();
app()->instance(Clock::class, new FakeClock($instant));
staffPanel();[$held,$active,$long]=staffData();
// Register the account destination the read-problem notice links to, as the installed panel does.
$panel=\Filament\Facades\Filament::getCurrentPanel();$panel->pages([RegistrarAccount::class]);
Route::name('filament.admin.')->prefix($panel->getPath())->group(fn()=>RegistrarAccount::registerRoutes($panel));
app('router')->getRoutes()->refreshNameLookups();
Illuminate\Support\Facades\View::addNamespace('domains',dirname(__DIR__).'/Domains/resources/views');
// One click on the domain page closes what a retry cannot: an open failed notice and an uncertain email, with no resend. Nothing open, no button.
$checked=$active->fresh();DB::table('domains_domains')->where('id',$checked->id)->update(['user_id'=>staffUser([])->id]);$checked->refresh();
\Paymenter\Extensions\Servers\Domains\Catalogue\Publication\OfferSchema::install();Paymenter\Extensions\Servers\Domains\Audit\EventSchema::install();
$rights=array_map([\Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview::class,'permission'],['alert_review','delivery_review']);$review=staffUser([Staff::VIEW,Staff::POLICY,...$rights]);
Livewire::actingAs($review)->test(ViewDomain::class,['record'=>$checked->id])->assertActionHidden('notice_review');
ObligationAlerts::record($checked->fresh(),'template_failed',$timestamp);
$uncertain=DB::transaction(fn()=>Audit::append($checked->id,'notice_open',['template'=>'domains_transfer_code_paid','claimed_at'=>$timestamp],hash('sha256','one-click'),'domain',(int)$checked->user_id));
Livewire::actingAs(staffUser([Staff::VIEW,...$rights]))->test(ViewDomain::class,['record'=>$checked->id])->assertActionHidden('notice_review');
$page=Livewire::actingAs($review)->test(ViewDomain::class,['record'=>$checked->id])->assertActionVisible('notice_review');$page->callAction(\Filament\Actions\Testing\TestAction::make('notice_review')->arguments($page->instance()->getAction('notice_review',false)->getArguments()));
same(['notice_reviewed',0],[DB::table(Audit::TABLE)->find($uncertain)->kind,DB::table('domains_obligation_alerts')->where('domain_id',$checked->id)->where('code','template_failed')->whereNull('resolved_at')->count()],'staff.reminder-checked: One click closes both');
Livewire::actingAs($review)->test(ViewDomain::class,['record'=>$checked->id])->assertActionHidden('notice_review');
echo "Staff domain reminder review passed.\n";$nativeSuccessful=true;
