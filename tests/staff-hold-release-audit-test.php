<?php
// Native paid request and actual staff review actions. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/staff-operation-fixture.php';
use Filament\Actions\{Action, ActionGroup};
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ViewOperation;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\RelationManagers\RequestsRelationManager;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReviewHistory;
// Every visible Filament action the rendered page offers, by name, however it draws: the header actions, then every action in the
// content schema, notice actions and sheet links included. A menu reads as its label with its visible members, so More's are its own.
$actionSet=static function(Testable $page): array {
    $page->html(); $view=$page->instance();
    $names=static function(array $items)use(&$names): array {
        $visible=array_filter($items,static fn($item): bool=>($item instanceof Action||$item instanceof ActionGroup)&&$item->isVisible());
        $out=array_map(static fn($item): string=>$item instanceof ActionGroup?$item->getLabel().': '.implode(', ',$names($item->getFlatActions())):$item->getName(),array_values($visible));
        sort($out); return $out;
    };
    return ['header'=>$names($view->getCachedHeaderActions()),'content'=>$names($view->getSchema('content')->getFlatComponents())];
};
// An automatic balance hold offers no release or Check status outside More, and only Cancel and refund in More.
$writes=config('domains.enom_writes.registration');config(['domains.enom_writes.registration'=>false]);
$balanceHeld=$claims->holdUnclaimed($new(placeholderComFixtureName('staff-hold-balance-placeholder.com'))->id,'usd_balance_required');
config(['domains.enom_writes.registration'=>$writes]);
same(['held','usd_balance_required'],[$balanceHeld->state,$balanceHeld->safe_code],'Native automatic balance hold');
// Both pages also offer the sheet's Open domain and Open invoice links (ViewOperation::linked names them by label and row).
$sheetLinks=['open_205a37a2','open_ee0167ae'];
same(['header'=>['More: refund'],'content'=>$sheetLinks],$actionSet(Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$balanceHeld->id])),
    'An unsent automatic balance hold offers no release and only Cancel and refund in More');
$op=$new(placeholderComFixtureName('staff-hold-release-placeholder.com'));
// The request notice with Orders off, then on.
$titles=static fn():array=>array_map(static function(bool $on)use($op,$staff):string {
    Illuminate\Support\Facades\DB::table('domains_accounts')->where('server_id',$op->server_id)->update(['processing_enabled'=>$on]);Illuminate\Support\Once::flush();Illuminate\Support\Facades\Auth::setUser($staff);
    return (string)(Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts::notice($op->fresh())['title']??'');
},[false,true]);
$money=$nativeMoney();
foreach(['Customer asked to wait','Customer confirmed the next attempt'] as $cycle=>$reason){
    $service->run($staff,$op->domain_id,$op->id,'hold',$ticket($op->fresh(),'hold'),$reason);
    same('held',$op->fresh()->state,'Native request is held before page release');
    $said=$titles(); $name=trim($staff->first_name.' '.$staff->last_name);
    same([true,true,false],[str_contains($said[1],$name),str_contains($said[1],'Release hold'),str_contains($said[0],'Release hold')],'The hold names who made it, and Release hold only while Orders can send it');
    $page=Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$op->id]);
    same(['header'=>['More: refund'],'content'=>[...$sheetLinks,'release']],$actionSet($page),
        'An unsent staff hold offers one Release hold outside More, no Check status, and only Cancel and refund in More');
    $page->assertActionVisible('release')->mountAction('release')->assertActionMounted('release')->assertDontSee('Reason');
    same('held',$op->fresh()->state,'Opening the release confirmation keeps the hold');
    same(2*$cycle+1,count($op->fresh()->policy['staff_actions']),'Opening confirmation writes no release audit');
    $page->callMountedAction()->assertActionNotMounted('release')
        ->assertHasNoActionErrors()->assertNotified('Hold released')->assertDontSee('Reason');
    $page->assertDontSee('Put on hold by '.trim($staff->first_name.' '.$staff->last_name))->assertDontSee(\Paymenter\Extensions\Servers\Domains\Presentation\State::UnderReview->label())
        ->assertSee(\Paymenter\Extensions\Servers\Domains\Presentation\State::Queued->label())->assertSee('Hold released')->assertActionHidden('release')->assertActionVisible('hold');
    same('queued',$op->fresh()->state,'Confirmed release queues the request without asking for a reason');
    $said=$titles();
    same([true,false],[str_contains($said[0],'Orders'),str_contains($said[1],'Orders')],'After release the page asks for Orders only while Orders are off');
    $audit=$op->fresh()->policy['staff_actions'];
    same(2*($cycle+1),count($audit),'Exactly one completed audit entry for each action');
    same(array_fill(0,count($audit),'completed'),array_column($audit,'phase'),'No provisional audit phases');
    same(array_merge(...array_fill(0,$cycle+1,['hold','release'])),array_column($audit,'action'),'Exact action order');
    same(array_fill(0,count($audit),$staff->id),array_column($audit,'actor_id'),'Every audit belongs to the acting staff member');
}
$audit=$op->fresh()->policy['staff_actions'];
same(['Customer asked to wait','Release hold','Customer confirmed the next attempt','Release hold'],array_column($audit,'reason'),'Exact completed reasons across two cycles');
same(['Put on hold','Hold released','Put on hold','Hold released'],array_column(StaffReviewHistory::rows($op->fresh()),'event'),'Exact visible audit events');
same(['Customer asked to wait',null,'Customer confirmed the next attempt',null],array_column(StaffReviewHistory::rows($op->fresh()),'sub'),'Only entered reasons appear below events');
// Keep the same browser component through a further hold and release: no remount or refresh between actions.
$page->callAction('hold')->assertNotified(\Paymenter\Extensions\Servers\Domains\Admin\Actions\OperationActions::DONE['hold'])->assertSee(\Paymenter\Extensions\Servers\Domains\Presentation\State::UnderReview->label())->assertSee(trim($staff->first_name.' '.$staff->last_name))
    ->assertActionVisible('release')->assertActionHidden('hold');
$page->callAction('release')->assertNotified('Hold released')->assertSee(\Paymenter\Extensions\Servers\Domains\Presentation\State::Queued->label())->assertSee('Hold released')
    ->assertDontSee(\Paymenter\Extensions\Servers\Domains\Presentation\State::UnderReview->label())->assertDontSee('Put on hold by '.trim($staff->first_name.' '.$staff->last_name))->assertActionVisible('hold')->assertActionHidden('release');
same(6,count($op->fresh()->policy['staff_actions']),'Each same-page action gets a current one-use review ticket');
$page->assertSee('History')
    ->assertSee('Customer asked to wait')->assertSee('Customer confirmed the next attempt')->assertSee('Hold released');
$history=Livewire::actingAs($staff)->test(RequestsRelationManager::class,['ownerRecord'=>$op->domain->fresh(),'pageClass'=>ViewDomain::class]);
$history->assertSee('Search changes')->assertSee('Request #'.$op->id);
$dom=new DOMDocument;@$dom->loadHTML($history->html());
$links=(new DOMXPath($dom))->query('//a[contains(normalize-space(.),"Request #'.$op->id.' ")]');
expect($links->length>0,'History renders an actual request link');
$url=OperationResource::getUrl('view',['record'=>$op->id]);
foreach($links as $link){same($url,$link->getAttribute('href'),'History links to this exact native request');}
same($money,$nativeMoney(),'Hold and release retain all financial and queue rows');
echo "Native Hold and Release: confirmation, exact completed audit reasons, repeat cycles, no reason field and History request link passed.\n";
$nativeSuccessful=true;
