<?php
// Native operations queue regressions; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/staff-panel.php';
require __DIR__.'/Support/domain-name-cell.php';
use Illuminate\Support\Facades\{Auth,DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\{ListOperations,ViewOperation};
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountSpendingHolds;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{PaidUncertainty, RequestFacts, StaffReviewHistory};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Policies\OperationPolicy;
use Paymenter\Extensions\Servers\Domains\Presentation\RequestStatus;
staffPanel(); [$held,$active,$long]=staffData();
$viewer=staffUser([Staff::VIEW]); Auth::setUser($viewer); $ops=Operation::orderBy('id')->get();
DB::table('domains_operations')->where('id',$ops[0]->id)->update(['funding_basis'=>'paid_invoice','state'=>'uncertain']);
DB::table('domains_operations')->where('id',$ops[2]->id)->update(['funding_basis'=>'paid_invoice','state'=>'rejected','safe_code'=>'transfer_provider_rejected']);
$ops=Operation::orderBy('id')->get();
$page=Livewire::actingAs($viewer)->test(ListOperations::class)->assertSuccessful()->assertCanSeeTableRecords($ops);
expect(!str_contains($page->html().json_encode($page->snapshot),'PRIVATE-'),'Queue never serializes private evidence');
assertDomainNameOneLine($page->html(),$long->domain,'Requests list');
// The Registrar requests tab counts what waits on staff, and the closed help names a registrar only while it has an account.
$tab=collect($page->instance()->getSubNavigation())->first(fn($item)=>$item->getUrl()===OperationResource::getUrl('index'));
same([true,'1'],[$tab?->isActive(),$tab?->getBadge()],'The requests tab is marked and counts the one request waiting on staff');
$help=fn():string=>Livewire::actingAs($viewer)->test(ListOperations::class)->html();$helpRows=fn(string $html):int=>substr_count($html,'data-piece="settings-row"');
$registrars=DB::table('domains_accounts')->pluck('registrar_key','id');
DB::table('domains_accounts')->update(['registrar_key'=>'enom']);same(2,$helpRows($help()),'No NameSilo account, no NameSilo row');
DB::table('domains_accounts')->limit(1)->update(['registrar_key'=>'namesilo']);same(3,$helpRows($shown=$help()),'A NameSilo account adds its contact row');
// The help shows the scheduler's own timings, so the page can't drift from the code.
foreach([...\Paymenter\Extensions\Servers\Domains\Registration\Execution\ContactStepRetries::WAITS,\Paymenter\Extensions\Servers\Domains\Money\Allocations\FundsWaits::WAIT_DAYS*86400] as $wait){
    // A digit before the wait would make it another wait: "4 hours" is not found inside "24 hours".
    expect(preg_match('/(?<!\d)'.preg_quote(\Paymenter\Extensions\Servers\Domains\Presentation\Fact::waits([$wait])->text,'/').'/',$shown)===1,'The help shows the wait of '.$wait.' seconds');}
foreach($registrars as $id=>$key){DB::table('domains_accounts')->where('id',$id)->update(['registrar_key'=>$key]);}
foreach (['under_review'=>[$ops[0]], 'in_progress'=>[], 'failed'=>[$ops[2]], 'completed'=>[$ops[1]]] as $name=>$yes) {
    echo 'Filter '.$name."\n"; $p=Livewire::actingAs($viewer)->test(ListOperations::class)->filterTable('status',[$name]);
    $p->set('tableDeferredFilters',$p->get('tableFilters'))->call('applyTableFilters')->assertCanSeeTableRecords($yes)->assertCountTableRecords(count($yes));
}
$rejection=RequestFacts::notice($ops[2]);
Livewire::actingAs($viewer)->test(ViewOperation::class,['record'=>$ops[2]->id])->assertSuccessful()->assertSee('Failed')
    ->assertDontSeeText($rejection['title'])->assertSeeText($rejection['fallback'])
    ->assertDontSee(RequestFacts::for($ops[2])['registrar_refund'])->assertDontSee('No staff release');
$costs=staffUser([Staff::VIEW,Staff::COSTS]);
Livewire::actingAs($costs)->test(ViewOperation::class,['record'=>$ops[2]->id])->assertSee(RequestFacts::for($ops[2])['registrar_refund']);
expect(in_array(RequestStatus::UNCONFIRMED, array_column(StaffReviewHistory::timeline($ops[0], []), 'event'), true), 'History records the unconfirmed transfer');
Livewire::actingAs($viewer)->test(ViewOperation::class,['record'=>$ops[0]->id])
    ->assertSee(RequestStatus::UNCONFIRMED)->assertDontSee('WHOIS privacy');
Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$held->id])->assertSuccessful()->assertDontSee('WHOIS privacy');
same(['Request #'.$ops[0]->id.' unconfirmed'],PaidUncertainty::for($held),'Account-wide hold names the request');
// The registrar account page says the account-wide hold in its Balance and usage notice, as the Domains list does; the head keeps the account's own state.
$accountHold=PaidUncertainty::accounts((int)$ops[0]->server_id);expect($accountHold!==null,'Fixture holds paid changes on the account');
$accountPage=new \Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount;$accountPage->account=(int)$ops[0]->server_id;$accountHead=(fn()=>$this->accountHead()->line())->call($accountPage);
$holdText=static fn($html)=>html_entity_decode(strip_tags($html instanceof \Illuminate\Contracts\Support\Htmlable?$html->toHtml():(string)$html),ENT_QUOTES|ENT_HTML5);
// This fixture's catalogue is retired, so only the account's own head and the paid-request notice are built, not the System checks or the whole sheet.
$paidNotice=(fn()=>$this->notice('paid-orders')[0]??null)->call($accountPage);
$accountHolds=PaidUncertainty::holds((int)$ops[0]->server_id);
expect($paidNotice!==null&&str_contains((string)(fn()=>$this->rowValue->sub)->call($paidNotice),PaidUncertainty::line($accountHolds[0])),'Registrar account notice names the paid changes hold');
same($accountHolds[0]['label'],(fn()=>$this->controls[0]->getLabel())->call($paidNotice),'The notice links the held request');
expect(!str_contains($holdText($accountHead),$accountHolds[0]['label']),'Registrar account head shows only the account state');
same(true,RequestFacts::notice($ops[0])['unconfirmed']??false,'The pending paid order still needs confirmation');
same(null,RequestFacts::for($ops[1])['reason'],'Absent reason remains absent');
$completed=clone $ops[0];$completed->state='succeeded';
same([null,null],[RequestFacts::for($completed)['outcome'],RequestFacts::notice($completed)],'Confirmed completion takes precedence over sealed send history');
// Engine and staff share all-generation spending holds; paid terminal review is a separate fact.
expect(!\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountSpendingHolds::matches($ops[2]),'Sent rejection is paid outcome review, not an in-flight spending hold');
$nonCurrent=$ops[0]->replicate();$nonCurrent->operation_key='non-current-generation-complimentary';$nonCurrent->funding_basis='complimentary';$nonCurrent->save();DB::table('domains_operations')->where('id',$nonCurrent->id)->update(['authority_generation'=>2]);$nonCurrent->refresh();
expect(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountSpendingHolds::matches($nonCurrent),'Complimentary in-flight request blocks spending too');
expect(str_contains(implode(' ',PaidUncertainty::for($held)),'Request #'.$nonCurrent->id),'Non-current generations remain visible in account hold facts');
foreach(Operation::all() as $candidate){same(AccountSpendingHolds::query(Operation::whereKey($candidate->id))->exists(),AccountSpendingHolds::matches($candidate),'Engine/projection hold parity');}
foreach(Operation::all() as $candidate){same(\Paymenter\Extensions\Servers\Domains\Staff\Requests\OperationQueries::paidUncertainty(Operation::whereKey($candidate->id))->exists(),PaidUncertainty::summary($candidate)!==null,'Paid review SQL/projection parity');}

$policy=new OperationPolicy;
foreach ([[],[Staff::COSTS],[Staff::VIEW]] as $permissions) {
    $user=staffUser($permissions); Auth::setUser($user); $allowed=in_array(Staff::VIEW,$permissions,true);
    same($allowed,$policy->view($user,$ops[0]),'Operations default deny');
    $p=Livewire::actingAs($user)->test(ListOperations::class); $allowed?$p->assertSuccessful():$p->assertForbidden();
    expect(!$policy->update($user,$ops[0])&&!OperationResource::canEdit($ops[0]),'No generic row edit');
}
Auth::setUser($viewer);
DB::table('domains_operations')->where('id',$ops[1]->id)->update(['domain_id'=>$held->id]);
Livewire::actingAs($viewer)->test(ListOperations::class)->assertCanNotSeeTableRecords([$ops[1]]);
Livewire::actingAs($viewer)->test(ViewOperation::class,['record'=>$ops[1]->id])->assertStatus(404);
$open=Livewire::actingAs($viewer)->test(ViewOperation::class,['record'=>$ops[0]->id]);
$viewer->role->update(['permissions'=>[]]); $open->call('$refresh')->assertForbidden();
echo "Native operations queue, account holds, selector parity and authorization passed.\n";
$nativeSuccessful=true;
