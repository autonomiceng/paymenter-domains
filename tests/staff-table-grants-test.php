<?php
// Native render-local authorization regressions; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/staff-panel.php';
use Illuminate\Support\Facades\{Auth,DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\{ListOperations,ViewOperation};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{PaidUncertainty, RequestFacts, RequestNotice};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
staffPanel();[$held,$active,$long]=staffData();
app()->instance(Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,new \Paymenter\Extensions\Servers\Domains\Support\SystemClock);
$viewer=staffUser([Staff::VIEW,Staff::COSTS,Staff::METADATA])->load('role');Auth::setUser($viewer);
$op=$held->operations()->sole();
// A correction row exercises domain lookup and both paid-summary branches across the set.
DB::table('domains_operations')->where('id',$op->id)->update(['state'=>'uncertain','funding_basis'=>'paid_invoice']);
$op->refresh();$op->policy=['management'=>['correction_link'=>['operation_key'=>'missing']]];
// Encrypted policy fixtures retain model immutability by changing raw synthetic bytes only.
DB::table('domains_operations')->where('id',$op->id)->update(['policy'=>$op->getAttributes()['policy']]);$op->refresh();
$queue=Livewire::actingAs($viewer)->test(ListOperations::class)->searchTable($held->domain);
$queue->assertCountTableRecords(1);
for($i=1;$i<=3;$i++){
    $copy=$op->replicate();$copy->operation_key='table-grants-'.$i;$copy->state=$i===1?'rejected':'uncertain';
    $copy->safe_code=$i===1?'transfer_provider_rejected':null;$copy->save();
}
$queue->call('$refresh')->assertCountTableRecords(4);
// Costs and request metadata live on the request page only; the list shows neither.
$queue->assertCanSeeTableRecords([$op])->assertSee(\Paymenter\Extensions\Servers\Domains\Staff\Requests\Labels::action($op->action).' #'.$op->id)->assertDontSee('827.43')->assertDontSee('839.47')->assertDontSee('Auth code');
expect(!str_contains(json_encode($queue->snapshot),'827.43')&&!str_contains(json_encode($queue->snapshot),'StaffGrants'),'Render grants/costs never enter public component data');
foreach([[Staff::VIEW],[Staff::VIEW,Staff::COSTS],[Staff::VIEW,Staff::METADATA],['*']] as $permissions){
    DB::table('roles')->where('id',$viewer->role_id)->update(['permissions'=>json_encode($permissions)]);
    $cost=in_array('*',$permissions,true)||in_array(Staff::COSTS,$permissions,true);
    $metadata=in_array('*',$permissions,true)||in_array(Staff::METADATA,$permissions,true);
    $queue->call('$refresh')->assertSuccessful();
    expect(!str_contains($queue->html(),'827.43')&&!str_contains($queue->html(),'Auth code'),'Lists never show costs or metadata');
    $html=Livewire::actingAs($viewer)->test(ViewOperation::class,['record'=>$op->id])->assertSuccessful()->html();
    same([$cost,$cost],[str_contains($html,'839.47'),str_contains($html,'827.43')],'Request page costs follow fresh grants');
    same($metadata,str_contains($html,'Auth code'),'Request page metadata follows fresh grants');
    $facts=RequestFacts::for($op);same($cost,array_key_exists('cost',$facts),'Default caller checks current costs');
    same($metadata,array_key_exists('auth_code',$facts),'Default caller checks current metadata');
}
DB::table('roles')->where('id',$viewer->role_id)->update(['permissions'=>'[]']);
same([Staff::VIEW,Staff::COSTS,Staff::METADATA],$viewer->role->permissions,'Acting user retains a deliberately stale loaded role');
$queue->call('$refresh')->assertForbidden();
foreach([fn()=>RequestFacts::for($op),fn()=>RequestNotice::for($op),fn()=>PaidUncertainty::summary($op)] as $read){
    try{$read();expect(false,'Default support caller requires fresh view');}
    catch(Symfony\Component\HttpKernel\Exception\HttpException $e){same(403,$e->getStatusCode(),'Revoked default support read denied');}
}
echo "Native request cost and metadata grants and next-request revocation passed.\n";
$nativeSuccessful=true;
