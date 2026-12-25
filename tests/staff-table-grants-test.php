<?php
// Native render-local authorization regressions; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/staff-panel.php';
use Illuminate\Support\Facades\{Auth,DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\{ListOperations,ViewOperation};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{PaidUncertainty, RequestFacts};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
staffPanel();[$held,$active,$long]=staffData();
app()->instance(Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,new \Paymenter\Extensions\Servers\Domains\Support\SystemClock);
$viewer=staffUser([Staff::VIEW,Staff::COSTS,Staff::METADATA])->load('role');Auth::setUser($viewer);
$op=$held->operations()->sole();
// A correction row exercises domain lookup and both paid-summary branches across the set.
DB::table('domains_operations')->where('id',$op->id)->update(['state'=>'uncertain','funding_basis'=>'paid_invoice']);
$op->refresh();$op->policy=['management'=>['correction_link'=>['operation_key'=>'missing']]];
// Encrypted policy fixtures retain model immutability by changing raw synthetic bytes only.
DB::table('domains_operations')->where('id',$op->id)->update(['policy'=>$op->getAttributes()['policy']]);$op->refresh();
function measuredRefresh($page, string $label): array
{
    DB::enableQueryLog();DB::flushQueryLog();$page->call('$refresh')->assertSuccessful();
    $queries=DB::getQueryLog();DB::disableQueryLog();
    $count=static fn(string $table)=>count(array_filter($queries,static fn($q)=>preg_match('/\bfrom\s+["`]?'.preg_quote($table,'/').'["`]?\b/i',$q['query'])));
    $counts=[$count('users'),$count('roles')];expect(min($counts)>0,$label.' actually reloads current grants');
    echo $label.': '.json_encode($counts)." user/role queries\n";
    return $counts;
}
$queue=Livewire::actingAs($viewer)->test(ListOperations::class)->searchTable($held->domain);
$queue->assertCountTableRecords(1);
$queueOne=measuredRefresh($queue,'Queue 1 row');
for($i=1;$i<=3;$i++){
    $copy=$op->replicate();$copy->operation_key='table-grants-'.$i;$copy->state=$i===1?'rejected':'uncertain';
    $copy->safe_code=$i===1?'transfer_provider_rejected':null;$copy->save();
}
$queue->call('$refresh')->assertCountTableRecords(4);
$queueMany=measuredRefresh($queue,'Queue 4 rows');
same($queueOne,$queueMany,'Queue permission queries do not grow with row count');
// Costs and request metadata live on the request page only; the list shows neither.
$queue->assertSee('Request #'.$op->id)->assertDontSee('827.43')->assertDontSee('839.47')->assertDontSee('Auth code');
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
// The account summaries also resolve grants once before mapping their rows.
foreach(['for','reviews'] as $method){
    nextRequest();DB::enableQueryLog();DB::flushQueryLog();PaidUncertainty::$method($held);$queries=DB::getQueryLog();DB::disableQueryLog();
    same(1,count(array_filter($queries,fn($q)=>str_contains($q['query'],'from "users"'))),'Account '.$method.' reloads user once');
}
DB::table('roles')->where('id',$viewer->role_id)->update(['permissions'=>'[]']);
same([Staff::VIEW,Staff::COSTS,Staff::METADATA],$viewer->role->permissions,'Acting user retains a deliberately stale loaded role');
$queue->call('$refresh')->assertForbidden();
foreach([fn()=>RequestFacts::for($op),fn()=>RequestFacts::notice($op),fn()=>PaidUncertainty::summary($op)] as $read){
    try{$read();expect(false,'Default support caller requires fresh view');}
    catch(Symfony\Component\HttpKernel\Exception\HttpException $e){same(403,$e->getStatusCode(),'Revoked default support read denied');}
}
echo "Native row-independent permission queries and next-request revocation passed.\n";
$nativeSuccessful=true;
