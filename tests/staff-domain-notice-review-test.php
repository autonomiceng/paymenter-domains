<?php
// Native reminder review and all fallback slots. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';require __DIR__.'/Support/staff-panel.php';
require_once __DIR__.'/Support/FakeRegistrar.php';
use Illuminate\Support\Facades\{DB,Route};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount;
use Paymenter\Extensions\Servers\Domains\Admin\Support\DomainNotices;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;
use Paymenter\Extensions\Servers\Domains\Services\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Paymenter\Extensions\Servers\Domains\Tests\FakeClock;
(new \Paymenter\Extensions\Servers\Domains\Services\Installation)->install();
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
same(['notice_reviewed',0],[DB::table(Audit::TABLE)->find($uncertain)->kind,DB::table('domains_obligation_alerts')->where('domain_id',$checked->id)->where('code','template_failed')->whereNull('resolved_at')->count()],'One click closes both');
Livewire::actingAs($review)->test(ViewDomain::class,['record'=>$checked->id])->assertActionHidden('notice_review');
// A retained handoff needs its review button even when unreadable data removes both normal slots.
DB::transaction(fn()=>Audit::append($checked->id,'notice_open',['template'=>'domains_transfer_code_paid','claimed_at'=>$timestamp],hash('sha256','fallback-review'),'domain',(int)$checked->user_id));
foreach (['auto-renew','alerts','neither'] as $slot) {
    if ($slot==='alerts') {
        DB::table('domains_domains')->where('id',$checked->id)->update(['renewal_policy'=>'not-encrypted']);
        ObligationAlerts::record($checked->fresh(),'template_failed',$timestamp);
    }
    if ($slot==='neither') { DB::table('domains_obligation_alerts')->where('domain_id',$checked->id)->update(['resolved_at'=>$timestamp]); }
    $facts=DomainDecisions::for($checked->fresh());
    same($slot==='auto-renew',isset($facts['Renewal']),'Auto-renew slot: '.$slot);
    same($slot==='alerts',isset($facts['Open alerts']),'Open alerts slot: '.$slot);
    $page=Livewire::actingAs($review)->test(ViewDomain::class,['record'=>$checked->id])->assertActionVisible('notice_review');
    same(1,substr_count(html_entity_decode(strip_tags($page->html()),ENT_QUOTES),'Mark reminder checked'),'Review button renders once with slot: '.$slot);
}
$page->callAction(\Filament\Actions\Testing\TestAction::make('notice_review')->arguments($page->instance()->getAction('notice_review',false)->getArguments()));
same('notice_reviewed',DB::table(Audit::TABLE)->where('notice_key',hash('sha256','fallback-review'))->value('kind'),'Fallback review handles the retained handoff');
// A read problem leads the head, but late money and refunded-debt payments keep their words and invoice link beside it.
$money=staffUser([Staff::VIEW,'admin.invoices.update']);
$late=\App\Models\Invoice::withoutEvents(fn()=>\App\Models\Invoice::create(['user_id'=>$money->id,'currency_code'=>'USD','status'=>'paid','due_at'=>now()]));
$order=$long->fresh()->latestAcquisition;DB::table('domains_operations')->where('id',$order->id)->update(['invoice_id'=>$late->id]);
$observed=$long->fresh()->observation;$observed['record_failure']=['identity'=>\Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords::identity($long->fresh()),'code'=>'domain_not_in_account','at'=>$timestamp];
$long->update(['observation'=>$observed]);
$invoiceUrl=\App\Admin\Resources\InvoiceResource::getUrl('edit',['record'=>$late->id]);
$accountUrl=RegistrarAccount::getUrl(['account'=>$long->server_id]);
$head=static function(string $payment,string $label)use($money,$long,$invoiceUrl,$accountUrl):void {
    $html=Livewire::actingAs($money)->test(ViewDomain::class,['record'=>$long->id])->html();$text=html_entity_decode(strip_tags($html),ENT_QUOTES);
    expect(str_contains($text,'Domain is not in the registrar account.'),$label.': the read problem still leads');
    expect(str_contains($text,$payment),$label.': the payment notice stays beside the read problem');
    expect(str_contains($html,'href="'.e($invoiceUrl).'"'),$label.': the invoice link stays beside the read problem');
    // A notice keeps one link: the read problem keeps its own, and the invoice gets its own row with its link.
    expect(in_array($accountUrl,panelNoticeLinks($html),true),$label.': the read problem keeps its account link');
    expect(str_contains((string)panelRowText($html,'Invoice to check'),'Open invoice'),$label.': the invoice has its own row with Open invoice');
};
ObligationAlerts::record($long->fresh(),'acquisition_late_money',$timestamp,$order->id);
$head('Payment activity after the order closed. Check the invoice and payments before contacting the customer.','Late money');
DB::table('domains_obligation_alerts')->where('domain_id',$long->id)->where('code','acquisition_late_money')->update(['resolved_at'=>$timestamp]);
$replacement=$order->replicate();$replacement->fill(['operation_key'=>'notice-review-replacement','action'=>'renew','state'=>'rejected','safe_code'=>'refund_approved','invoice_id'=>$late->id,'policy'=>['renewal_replacement'=>['actor_id'=>null]]])->save();
$head('Payment received after credit. Check the invoice.','Replacement invoice');
// A stopped record read names its request beside the invoice link: staff need both.
$observed=$long->fresh()->observation;unset($observed['record_failure']);$long->update(['observation'=>$observed]);
\Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords::hold($long->fresh(),'glue_unavailable',$instant);
Illuminate\Support\Facades\Auth::setUser($money);$stopped=DomainNotices::notice($long->fresh());
expect(($stopped['resume']??false)===true&&str_contains((string)$stopped['body'],'Payment received after credit.'),'The stopped read leads and the payment stays beside it');
expect(!DomainDecisions::syncNow($long->fresh()),'This viewer cannot sync the held domain');
expect(str_starts_with((string)$stopped['body'],DomainDecisions::restart($long->fresh())),'The glue hold supplies the recovery step available to this viewer');
$step=(string)DomainNotices::head($long->fresh(),DomainDecisions::status($long->fresh()),(int)$order->id)['step'];
expect(str_contains($step,'href="'.e($invoiceUrl).'"'),'The invoice link stays beside a stopped read that names a request');
expect(str_contains($step,'>Check request #'.$order->id.'</a>'),'The stopped read still names its request');
// One page render reads the payment notice once. The replacement history loads its invoice items per read.
$items=0;DB::listen(function($q)use(&$items):void{if(preg_match('/from "invoice_items" where "invoice_id" in/',$q->sql)){$items++;}});
$page=Livewire::actingAs($money)->test(ViewDomain::class,['record'=>$long->id]);
same(1,$items,'The page reads the payment notice once per render');
// A refresh reads it again: the same page drops the notice once the payment is resolved.
expect(str_contains(panelNoticesText($page->html()),'Payment received after credit.'),'The page shows the payment notice before it is resolved');
DB::table('domains_operations')->where('id',$replacement->id)->update(['action'=>'register']);
expect(str_contains(panelNoticesText($page->html()),'Payment received after credit.'),'Within one render the page reuses the notice it read');
$page->call('pollManagement');
expect(!str_contains(panelNoticesText($page->html()),'Payment received after credit.'),'A refresh reads the notice again');
echo "Staff domain reminder review and fallback slots passed.\n";$nativeSuccessful=true;
