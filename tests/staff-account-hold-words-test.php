<?php
// The account-wide hold: no line for a product we don't sell, and the Registrars list names the step without it.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/staff-panel.php';
use Illuminate\Support\Facades\{Auth, DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarSetup;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\PaidUncertainty;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Domains;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
(new Domains([]))->installed();
staffPanel(); staffData();
$setupPanel=\Filament\Facades\Filament::getPanel('admin');
\Illuminate\Support\Facades\Route::name('filament.admin.')->prefix($setupPanel->getPath())->middleware($setupPanel->getMiddleware())
    ->group(function()use($setupPanel){RegistrarSetup::registerRoutes($setupPanel);Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount::registerRoutes($setupPanel);});
app('router')->getRoutes()->refreshNameLookups(); app('router')->getRoutes()->refreshActionLookups();
Illuminate\Support\Facades\View::addNamespace('domains',dirname(__DIR__).'/Domains/resources/views');
app()->instance(Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,new \Paymenter\Extensions\Servers\Domains\Support\SystemClock);
Auth::setUser(staffUser([Staff::VIEW]));
[$heldOp,,$longOp]=Operation::orderBy('id')->get()->all();
same($heldOp->account_fingerprint,$longOp->account_fingerprint,'Both requests sit on one registrar account');
// Two unconfirmed paid requests with sealed transfer deadlines.
foreach ([[$heldOp, 223], [$longOp, 152]] as [$order, $hours]) {
    restoreAcquisitionFixture([...$order->getRawOriginal(),
        'state' => 'uncertain', 'safe_code' => null, 'funding_basis' => 'paid_invoice',
    ]);
    fixturePurchaseAttempt($order, now()->subHours($hours)->startOfMinute()->toDateTimeImmutable());
}
same(\Paymenter\Extensions\Servers\Domains\Presentation\State::Delayed, PaidUncertainty::waitState($heldOp->fresh()), 'An overdue transfer asks staff to check it');
same(\Paymenter\Extensions\Servers\Domains\Presentation\State::Checking, PaidUncertainty::waitState($longOp->fresh()), 'A transfer inside its normal window waits on the registrar');
$line=fn(Operation $op)=>(string)PaidUncertainty::holdSummary($op->fresh());
same(['',''],[$line($heldOp),$line($longOp)],'While WHOIS privacy is not sold the request has no hold line');
// The Registrars list shows the held account's step in amber, not a clear row.
$list=Livewire::test(RegistrarSetup::class)->instance();
$server=$list->getTableRecords()->firstWhere('id',$heldOp->server_id);
$note=$list->getTable()->getColumn('note')->record($server);
// This fixture account has no loadable settings, so the Note also says that; the held step must be there in its own words.
expect(str_contains((string)$note->getState(),'Check 2 requests. No registrar result yet.'),'The list Note names the held account step: '.$note->getState());
expect(!str_contains((string)$note->getState(),'WHOIS privacy'),'The list Note never names WHOIS privacy');
same('warn',$note->getExtraAttributes()['data-domains-tone']??null,'The held Note is amber');
// One request reads the full hold snapshot once, including empty account results.
$attributes=request()->attributes;
$attributes->remove('domains.paid_uncertainty.holds');
DB::flushQueryLog();DB::enableQueryLog();
$step=PaidUncertainty::accountStep((int)$heldOp->server_id);
$holdReads=static fn()=>array_values(array_filter(DB::getQueryLog(),fn($q)=>str_contains($q['query'],'domains_')));
$reads=$holdReads();
same($step,PaidUncertainty::accountStep((int)$heldOp->server_id),'Sibling rows reuse the same hold step');
same(null,PaidUncertainty::accountStep(999999),'An account outside the holds stays clear');
same($reads,$holdReads(),'Additional registrar rows do not repeat hold queries');
DB::disableQueryLog();
// A fresh request must see an updated result rather than an earlier snapshot.
$attributes->remove('domains.paid_uncertainty.holds');
DB::table('domains_operations')->whereIn('id',[$heldOp->id,$longOp->id])->update(['state'=>'succeeded']);
same(null,PaidUncertainty::accountStep((int)$heldOp->server_id),'The next request sees settled holds');
// The hold list reads a fixed number of queries however many held renewal accounts it names: each account's oldest request decides Delayed.
require_once __DIR__.'/Support/renewal-attempts.php';
$renewals=0;
$holdRenewal=static function()use($heldOp,&$renewals):void {
    $row=(array)DB::table('domains_operations')->where('id',$heldOp->id)->first();unset($row['id']);
    $id=(int)DB::table('domains_operations')->insertGetId([...$row,'action'=>'renew','state'=>'uncertain','safe_code'=>null,'funding_basis'=>'paid_invoice',
        'server_id'=>900+(++$renewals),'operation_key'=>'renew:hold-count:'.$renewals,'invoice_id'=>null,'invoice_item_id'=>null]);
    sealRenewal(Operation::findOrFail($id),at:now()->subHour()->toDateTimeImmutable());
};
$holdCount=static function():array {
    DB::flushQueryLog();DB::enableQueryLog();
    try { $holds=PaidUncertainty::holds();return [count($holds),count(DB::getQueryLog())]; }
    finally { DB::disableQueryLog();DB::flushQueryLog(); }
};
$holdRenewal();$holdRenewal();
$holdCount();[$shownTwo,$two]=$holdCount();
for($i=0;$i<6;$i++){$holdRenewal();}
[$shownEight,$eight]=$holdCount();
same([2,8],[$shownTwo,$shownEight],'Each held renewal account has its own line');
same($two,$eight,'The hold list reads a fixed number of queries however many renewal accounts are held ('.$two.' with 2, '.$eight.' with 8)');
echo "Account hold words passed.\n";
$nativeSuccessful=true;
