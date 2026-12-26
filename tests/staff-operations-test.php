<?php
// Native operations queue regressions; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/staff-panel.php';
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
// The Registrar requests tab is marked and counts what waits on staff.
$tab=collect($page->instance()->getSubNavigation())->first(fn($item)=>$item->getUrl()===OperationResource::getUrl('index'));
same([true,'1'],[$tab?->isActive(),$tab?->getBadge()],'request.list: The requests tab is marked and counts the one request waiting on staff');
$rejection=RequestFacts::notice($ops[2]);
Livewire::actingAs($viewer)->test(ViewOperation::class,['record'=>$ops[2]->id])->assertSuccessful()->assertSee('Failed')
    ->assertDontSeeText($rejection['title'])->assertSeeText($rejection['fallback'])
    ->assertDontSee(RequestFacts::for($ops[2])['registrar_refund'])->assertDontSee('No staff release');
$costs=staffUser([Staff::VIEW,Staff::COSTS]);
Livewire::actingAs($costs)->test(ViewOperation::class,['record'=>$ops[2]->id])->assertSee(RequestFacts::for($ops[2])['registrar_refund']);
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
echo "Native operations queue, spending hold parity and authorization passed.\n";
$nativeSuccessful=true;
