<?php
// Real paid transfers and staff actions: a row fixture cannot prove the saved audit and rendered header agree.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/staff-operation-fixture.php';
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ViewOperation;
use Paymenter\Extensions\Servers\Domains\Presentation\State;

$failures=[];
$check=static function(bool $passed,string $message)use(&$failures):void { if(!$passed){$failures[]=$message;} };
$staff->update(['first_name'=>'Alex','last_name'=>'Admin']);
$page=static function($op)use($staff):string {
    $html=Livewire::actingAs($staff)->test(ViewDomain::class,['record'=>$op->domain_id])->assertSuccessful()->html();
    // The head says the domain's own state; the status step is the notice that follows it.
    $read=domainPage($html);
    return implode(' ',[$read['status']['text'],...array_column($read['notices']??[],'text')]);
};
foreach([false,true] as $ordersOn){
    DB::table('domains_accounts')->update(['processing_enabled'=>true]);
    $op=$new(placeholderComFixtureName('hold-status-'.($ordersOn?'running':'paused').'-placeholder.com'),action:'transfer');
    $money=$nativeMoney();
    Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$op->id])
        ->callAction('hold')->assertHasNoActionErrors()->assertNotified(\Paymenter\Extensions\Servers\Domains\Admin\Actions\OperationActions::DONE['hold']);
    $head=$page($op);
    $check(str_contains($head,State::UnderReview->label())&&str_contains($head,'put on hold by staff'),'Held transfer header names the staff hold');
    DB::table('domains_accounts')->where('server_id',$op->server_id)->update(['processing_enabled'=>$ordersOn]);
    $clock->instant=$clock->now()->modify('+1 minute');
    Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$op->id])->assertActionEnabled('release')
        ->callAction('release')->assertHasNoActionErrors()->assertNotified('Hold released');
    same(['queued',null],[$op->fresh()->state,$op->fresh()->safe_code],'Release clears the hold with Orders on or off');
    same($ordersOn,(bool)\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$op->server_id)->sole()->processing_enabled,'Release preserves the Orders switch');
    same(0,$state->writes,'Hold and release do not send purchases');
    $head=$page($op);
    $check(!str_contains(strtolower($head),'put on hold by'),'Released header drops the old staff hold');
    if($ordersOn){
        $check(str_contains($head,'Pending transfer')&&str_contains($head,'Transfer in progress.'),'Running orders leave the domain transfer in progress');
    }else{
        $check(str_contains($head,'Pending transfer')&&str_contains($head,\Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts::ORDERS_OFF),'Paused orders are the current header cause: '.$head);
        // slop-sweep: after "Registrar requests are off." the step says only "Turn them on in Registrars."
        $check(str_contains($head,'Turn them on in Registrars')&&!str_contains($head,'Check request #'),'Paused header names one next step: '.$head);
    }
    // Demo #71 was held again after its release; the header must show that newer action too.
    $clock->instant=$clock->now()->modify('+1 minute');
    Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$op->id])
        ->callAction('hold')->assertHasNoActionErrors()->assertNotified(\Paymenter\Extensions\Servers\Domains\Admin\Actions\OperationActions::DONE['hold']);
    $head=$page($op);
    $check(str_contains($head,'put on hold by staff'),'A new staff hold is the real current cause');
    same($money,$nativeMoney(),'Hold and release preserve money and queue rows');
}
// An Orders hold can be released before staff turn Orders on; it only queues the paid request.
DB::table('domains_accounts')->update(['processing_enabled'=>true]);
$paused=$new(placeholderComFixtureName('orders-held-release-placeholder.com'),action:'transfer');
$paused->update(['state'=>'held','safe_code'=>'processing']);
DB::table('domains_accounts')->where('server_id',$paused->server_id)->update(['processing_enabled'=>false]);
$money=$nativeMoney();$attempt=$paused->acquisitionAttempt()?->attempt();
Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$paused->id])->assertActionVisible('release')->assertActionEnabled('release')
    ->callAction('release')->assertHasNoActionErrors()->assertNotified('Hold released');
same(['queued',null],[$paused->fresh()->state,$paused->fresh()->safe_code],'An Orders hold releases into the queue while Orders is off');
same([$money,$attempt,0],[$nativeMoney(),$paused->fresh()->acquisitionAttempt()?->attempt(),$state->writes],'Orders hold release preserves money and no-send proof');
// A queued paid renewal needs the same Orders-on instruction in its header.
DB::table('domains_accounts')->update(['processing_enabled'=>true]);
[$renewal,$renewalDomain]=$makeRenewal(placeholderComFixtureName('orders-renewal-placeholder.com'));
DB::table('domains_operations')->where('id',$renewal->id)->update(['state'=>'queued']);
foreach([false,true] as $ordersOn){
    DB::table('domains_accounts')->where('server_id',$renewal->server_id)->update(['processing_enabled'=>$ordersOn]);
    $head=$page($renewal);
    same(!$ordersOn,str_contains($head,'Turn them on in Registrars.'),'Queued renewal header matches the account Orders switch: '.$head);
}
if($failures){fwrite(STDERR,implode("\n",$failures)."\n");}
same([],$failures,'Domain header reflects the current hold');
echo "Staff domain Hold/Release: paused and running orders, release and later hold passed.\n";
$nativeSuccessful=true;
