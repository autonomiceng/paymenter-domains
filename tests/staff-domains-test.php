<?php
// Native Filament permission/filter/leak regressions; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/staff-panel.php';
require_once __DIR__.'/Support/FakeRegistrar.php';
require_once __DIR__.'/Support/renewal-attempts.php';
use Illuminate\Support\Facades\{Auth, DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\{ListDomains, ViewDomain};
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ViewOperation;
use Paymenter\Extensions\Servers\Domains\Money\Returns\RefundCandidates;
use Paymenter\Extensions\Servers\Domains\Admin\Support\OneLine;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{Labels, RequestFacts};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\{DomainDecisions, DomainNotices, StaffDomainSync};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainQueries;
use Paymenter\Extensions\Servers\Domains\Policies\DomainPolicy;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingObservationWork;
use Paymenter\Extensions\Servers\Domains\Tests\FakeClock;
staffPanel(); [$held,$active,$long]=staffData();
function staffFilter($page, string $name, mixed $value) {
    // Filament 4 defers filters: exercise the same Apply action as its native form.
    $page->filterTable($name,$value);
    return $page->set('tableDeferredFilters',$page->get('tableFilters'))->call('applyTableFilters');
}
$permissions=[Staff::VIEW,Staff::COSTS,Staff::METADATA,Staff::POLICY]; $policy=new DomainPolicy;
foreach (range(0,15) as $mask) {
    $granted=array_values(array_filter($permissions,fn($p,$i)=>(bool)($mask & (1<<$i)),ARRAY_FILTER_USE_BOTH));
    $user=staffUser($granted); Auth::setUser($user);
    $view=(bool)($mask&1); $cost=$view&&(bool)($mask&2); $metadata=$view&&(bool)($mask&4);
    same($view,$policy->viewAny($user),'staff.rights: Default-deny view matrix');
    same($view,$policy->view($user,$held),'Explicit record view matrix');
    same($cost,Staff::allows($user,Staff::COSTS),'Independent costs matrix');
    same($metadata,Staff::allows($user,Staff::METADATA),'Independent metadata matrix');
    same($view&&(bool)($mask&8),Staff::allows($user,Staff::POLICY),'Independent policy permission');
    expect(!$policy->update($user,$held)&&!$policy->create($user)&&!$policy->delete($user,$held),'No staff writes');
    $page=Livewire::actingAs($user)->test(ListDomains::class);
    if (!$view) { $page->assertForbidden(); continue; }
    $page->assertCanSeeTableRecords([$held,$active,$long])->assertSeeHtml('domains-name-cell');
    staffTableStandard($page,'Search domain or customer',['domain','customer','note','server_id']);staffRowsStandard($page,['server_id']);
    $page=Livewire::actingAs($user)->test(ViewDomain::class,['record'=>$held->id]);
    $page->assertSuccessful()->assertSet('data',null);
    $body=$page->html().json_encode($page->snapshot);
    expect(!str_contains($body,'PRIVATE-')&&!str_contains($body,'private-operation-'),'No secret/raw evidence in HTML or Livewire');
    expect(!str_contains($body,'827.43')&&!str_contains($body,'839.47')&&!str_contains($body,'Transfer code')&&!str_contains($body,'Auth code'),'Costs and metadata stay on the request page');
    // The request page keeps the independent cost and metadata permissions.
    $request=Livewire::actingAs($user)->test(ViewOperation::class,['record'=>$held->operations()->sole()->id]);
    $detail=$request->html().json_encode($request->snapshot);
    expect(!str_contains($detail,'PRIVATE-')&&!str_contains($detail,'private-operation-'),'No secret/raw evidence on the request page');
    same($cost,str_contains($request->html(),'827.43'),'staff.costs: Cost HTML independent permission');
    same($cost,str_contains($request->html(),'839.47'),'Actual nested charge permission');
    same($metadata,str_contains($request->html(),'Auth code'),'Metadata independent permission');
    expect(!str_contains(json_encode($request->snapshot),'827.43'),'No cost in public component data');
}
echo "Permission matrix passed.\n";
$wild=staffUser(['*']); Auth::setUser($wild);
expect(Staff::can(Staff::COSTS)&&Staff::can(Staff::METADATA)&&Staff::can(Staff::POLICY),'Native wildcard includes all read permissions');
expect(!$policy->update($wild,$held),'Wildcard cannot add staff writes');
$viewer=staffUser([Staff::VIEW]); Auth::setUser($viewer);
// Rejected paid obligations remain visible even when a credit retry failed.
$review=$long->operations()->sole();
DB::table('domains_operations')->where('id',$review->id)->update(['state'=>'rejected','funding_basis'=>'paid_invoice','safe_code'=>'transfer_code_timeout']);
$review->refresh();
expect(RefundCandidates::matches($review),'Paid timeout is a review candidate, never eligibility proof');
same(['No credit added','credit'],[RequestFacts::for($review)['refund'],RequestFacts::for($review)['refund_fix']],'Failed credit retry candidate is visible with its fix');
$review->safe_code='transfer_provider_rejected'; expect(!RefundCandidates::matches($review),'Sent rejection is not an unsent credit candidate');
DB::table('domains_operations')->where('id',$review->id)->update(['safe_code'=>'transfer_provider_rejected']);
$review->safe_code='transfer_code_timeout'; $review->funding_basis='complimentary';
$neverPaid=RequestFacts::for($review); expect(array_key_exists('refund',$neverPaid)&&!isset($neverPaid['refund_fix']),'Never-paid rejections do not imply customer credit');
same([null,\Paymenter\Extensions\Servers\Domains\Presentation\Missing::NO_PAID_INVOICE],[$neverPaid['refund'],$neverPaid['refund_sub']],'Never-paid refund is Missing with its cause');
// A cross-bound operation must never appear just because its domain_id was forged through privileged SQL.
DB::table('domains_operations')->where('domain_id',$active->id)->update(['safe_code'=>'PRIVATE-UNKNOWN']);
expect(!str_contains(Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$active->id])->html(),'PRIVATE-UNKNOWN'),'An unknown code never echoes');
$heldRequest=$held->operations()->sole();
DB::table('domains_operations')->where('domain_id',$active->id)->update(['domain_id'=>$held->id,'safe_code'=>'PRIVATE-FORGED-CODE']);
same([$heldRequest->id],array_column(domainHistory($held),'request'),'History has only the request of this holding');
Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>999999])->assertStatus(404);
$customer=staffUser([]); $customer->update(['role_id'=>null]);
Livewire::actingAs($customer)->test(ViewDomain::class,['record'=>$held->id])->assertForbidden();
// Direct support entry points require view too; cost-only/owner IDs grant nothing.
Auth::setUser($customer);
try { DomainDecisions::for($held); expect(false,'Customer read denied'); } catch (Symfony\Component\HttpKernel\Exception\HttpException $e) { same(403,$e->getStatusCode(),'Support default deny'); }
Auth::setUser($viewer); $op=$held->operations()->first();
$op->safe_code='PRIVATE-UNKNOWN'; same('Missing. Check the request history.',RequestFacts::for($op)['reason'],'Unknown private strings never echo');
foreach(['provider exception: secret','<script>secret</script>',"read_failed\nsecret",str_repeat('a',65),'unsafe__code','_unsafe'] as $invalid){
    same('Missing. Check the request history.',Labels::reason($invalid),'Invalid reason strings remain hidden');
}
same('Missing ('.str_repeat('a',64).'). Check the request history.',Labels::reason(str_repeat('a',64)),'Safe code length boundary remains visible');
same('$0.00',\Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay::exact('0'),'Known zero is distinct'); same(null,\Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay::exact(null),'Unknown cost is not zero');
same('$123,456,789,012,345,678.1234',\Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay::exact('123456789012345678.12340000'),'Exact money without floats');
// Historic admitted renewals retain the sealed authorization, even without a checkout estimate.
$costUser=staffUser([Staff::VIEW,Staff::COSTS]); Auth::setUser($costUser);
// Saved request rows on the held domain, so the renewal fixture builder can seal them. Each sets only the columns its probe names.
$saved=static fn(string $key,array $columns)=>tap((new Operation)->forceFill(['domain_id'=>$held->id,'service_id'=>$held->service_id,'server_id'=>$held->server_id,
    'registrar_key'=>$held->registrar_key,'operation_key'=>'staff-cost-'.$key,...$columns]))->saveQuietly();
$renewal=sealRenewal($saved('renewal',['action'=>'renew','state'=>'succeeded','cost'=>['actual'=>['amount'=>'8.95','currency'=>'USD']],
    'policy'=>['renewal'=>['cost_cap'=>['amount'=>'12.00','currency'=>'USD']]],...MoneyFacts::blank()]),amount:'8.9500');
$retained=$renewal->getAttributes(); $cost=fn(Operation $op)=>[($f=RequestFacts::for($op))['cost'],$f['cost_sub']];
same(['$8.95','Maximum cost: $8.95'],$cost($renewal),'Historic renewal shows authorized registrar cost');
same($retained,$renewal->getAttributes(),'Reading renewal facts never backfills retained cost evidence');
$renewal->action='renew'; Auth::setUser($viewer);
expect(!array_key_exists('cost',RequestFacts::for($renewal)),'Renewal authorization requires staff cost rights');
$op->policy=['management'=>['correction_link'=>['operation_key'=>'missing']]];
expect(!isset(RequestFacts::for($op)['correction']),'Correction state is internal and never shown');
$metadataUser=staffUser([Staff::VIEW,Staff::METADATA]); Auth::setUser($metadataUser);
$op->payload=['epp'=>null];
same([null,'Customer has not entered it'],[RequestFacts::for($op)['auth_code'],RequestFacts::for($op)['auth_code_sub']],'Null transfer-code slot is not a stored code');
$op->payload=['epp'=>'PRIVATE-EPP']; same('Saved',RequestFacts::for($op)['auth_code'],'staff.auth-code: Stored auth code reads Saved, never its value');
Auth::setUser($viewer);
$open=Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$held->id]);
// Same authenticated object and open components must lose revoked role permissions.
$role=$viewer->role; $role->update(['permissions'=>[]]);
$open->call('$refresh')->assertForbidden();
expect(!Staff::can()&&!DomainResource::canViewAny(),'Revocation reloads current role');
expect(!DomainResource::canCreate()&&!DomainResource::canEdit($held)&&!DomainResource::canDelete($held),'No resource writes');
echo "Staff domains: native Filament list/view/history, 16 permission combinations, filters, binding and secret/cost boundaries passed.\n";
$nativeSuccessful=true;
