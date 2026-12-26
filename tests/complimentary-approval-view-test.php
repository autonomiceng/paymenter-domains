<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/renewal-execution.php';
require __DIR__.'/Support/staff-panel.php';
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryAccounts;
staffPanel();
$staff=staffUser([Staff::VIEW,Staff::COSTS,'admin.domains.manage','admin.domains.fund']);
$hold=static function(string $name)use($makeRenewal,$user,$staff,$clock):array {
    ComplimentaryAccounts::set($user->id,$staff,false,'Prepare ordinary original registration',$clock);
    [$op,$d]=$makeRenewal(placeholderComFixtureName($name),false,1,false,static fn()=>ComplimentaryAccounts::set($user->id,$staff,true,'Gift account',$clock));
    $op->update(['state'=>'held','safe_code'=>'registrar_price_increased','policy'=>[...$op->policy,'complimentary_cost_review'=>['amount'=>'8.01','usual'=>'8.00']]]);
    return [$op,$d];
};
$failures=[];
$check=static function(string $name,Closure $test)use(&$failures):void {
    try{$test();}catch(Throwable $e){
        $root=$e;while($root->getPrevious()){$root=$root->getPrevious();}
        $frames=array_filter($root->getTrace(),static fn($f)=>str_contains($f['file']??'', '/Domains/'));
        $paths=array_map(static fn($f)=>basename($f['file']).':'.$f['line'],$frames);
        $failures[]=$name.': '.$e->getMessage().' '.implode(', ',$paths);
    }
};
[$op,$d]=$hold('approval-success-placeholder.com');
$check('Approval feedback',static function()use($staff,$d,$op):void {
    Livewire::actingAs($staff)->test(ViewDomain::class,['record'=>$d->id])->callAction('approveComplimentaryCost',['reason'=>'Approved exact registrar quote'])->assertHasNoActionErrors()->assertNotified('Registrar cost approved');
    same('queued',$op->fresh()->state,'staff.free-cost: Successful approval releases its held request');
});
[$stale,$d]=$hold('approval-stale-placeholder.com');
$check('Stale approval feedback',static function()use($staff,$d,$stale):void {
    $page=Livewire::actingAs($staff)->test(ViewDomain::class,['record'=>$d->id])->mountAction('approveComplimentaryCost')->setActionData(['reason'=>'Approve shown quote']);
    $change=true;
    DB::listen(static function($q)use(&$change,$stale):void {
        if($change&&DB::transactionLevel()===0&&str_starts_with($q->sql,'select * from "domains_operations" where "domains_operations"."id" =')){
            $change=false;DB::table('domains_operations')->where('id',$stale->id)->update(['safe_code'=>'staff_review_required']);
        }
    });
    $before=$stale->policy['staff_actions']??[];
    $page->callMountedAction()->assertHasNoActionErrors();
    expect(!$change,'The request changed before the locked approval read');
    same('staff_review_required',$stale->fresh()->safe_code,'A different hold is not released');
    same($before,$stale->fresh()->policy['staff_actions']??[],'A stale approval adds no audit entry');
});
// Native rendering and dispatch are required: a service-only check cannot detect a cost leak in either modal or callout.
$all=[Staff::VIEW,Staff::COSTS,'admin.domains.manage','admin.domains.fund'];
[$restricted,$d]=$hold('approval-cost-hidden-placeholder.com');
$check('Costs hidden without cost permission',static function()use($staff,$d):void {
    $staff->role()->first()->update(['permissions'=>[Staff::VIEW,'admin.domains.fund']]);
    Livewire::actingAs($staff)->test(ViewDomain::class,['record'=>$d->id])
        ->assertActionHidden('approveComplimentaryCost')->assertDontSee('Needs approval: registrar cost');
});
[$notice,$d]=$hold('approval-cost-reader-placeholder.com');
$check('Cost readers cannot approve',static function()use($staff,$d):void {
    $staff->role()->first()->update(['permissions'=>[Staff::VIEW,Staff::COSTS]]);
    Livewire::actingAs($staff)->test(ViewDomain::class,['record'=>$d->id])->assertActionHidden('approveComplimentaryCost');
});
$staff->role()->first()->update(['permissions'=>$all]);
[$fractional,$d]=$hold('approval-exact-placeholder.com');
$fractional->update(['policy'=>[...$fractional->policy,'complimentary_cost_review'=>['amount'=>'8.0040','usual'=>'8.0000']]]);
$check('Exact stored approval costs',static function()use($staff,$d,$fractional):void {
    $page=Livewire::actingAs($staff)->test(ViewDomain::class,['record'=>$d->id]);
    $page->mountAction('approveComplimentaryCost')->setActionData(['reason'=>'Approve the exact displayed amount']);
    $page->callMountedAction()->assertHasNoActionErrors()->assertNotified('Registrar cost approved');
    $approval=$fractional->fresh()->policy['staff_actions'][0];
    same('queued',$fractional->fresh()->state,'The displayed exact quote can be approved');
    same(0,\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteMoney::compare('8.0040',$approval['approved_cost']),'The approval audit retains the exact displayed amount');
});
[$changed,$d]=$hold('approval-replaced-quote-placeholder.com');
$check('Quote changed after modal opens',static function()use($staff,$d,$changed):void {
    $page=Livewire::actingAs($staff)->test(ViewDomain::class,['record'=>$d->id])->mountAction('approveComplimentaryCost')
        ->setActionData(['reason'=>'Approve the displayed quote']);
    expect(str_contains($page->effects['partials']['action-modals.0']??'','registrar cost $8.01'),'The mounted modal displayed the original quote');
    $changed->update(['policy'=>[...$changed->policy,'complimentary_cost_review'=>['amount'=>'8.02','usual'=>'8.00']]]);
    $before=$changed->policy['staff_actions']??[];
    $page->callMountedAction()->assertHasNoActionErrors();
    same(['held',$before],[$changed->fresh()->state,$changed->fresh()->policy['staff_actions']??[]],'An unseen replacement quote must remain held without an approval audit');
    same('8.02',$changed->fresh()->policy['complimentary_cost_review']['amount'],'The replacement quote remains available for a fresh review');
});
[$retry,$d]=$hold('approval-release-retry-placeholder.com');
$check('Release waits until the cost is approved',static function()use($staff,$retry,$d):void {
    $page=Livewire::actingAs($staff)->test(\Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ViewOperation::class,['record'=>$retry->id]);
    $page->assertActionDisabled('release');
    same(['held','registrar_price_increased'],[$retry->fresh()->state,$retry->fresh()->safe_code],'Rendering the request changes nothing');
});
expect($failures===[],implode("\n",$failures));
echo "Native approval, stale quote and cost access passed\n";$nativeSuccessful=true;
