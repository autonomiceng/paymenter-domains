<?php
// An old click says what already happened. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/staff-operation-fixture.php';
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ViewOperation;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
$open=fn($op)=>Livewire::actingAs($staff)->test(ViewOperation::class,['record'=>$op->id])->assertSuccessful();
$force=static fn(Operation $op,array $values)=>Operation::withoutEvents(static fn()=>$op->fresh()->update($values));

// An old click never looks like a new success: it says what already happened and refreshes the page.
$stale=$held(placeholderComFixtureName('truth-stale-placeholder.com'));
$first=$open($stale);$second=$open($stale);
$first->callAction('release')->assertNotified('Hold released');
$audit=count($stale->fresh()->policy['staff_actions']);
$second->call('mountAction','release')->assertNotified('Hold already released')->assertSee(\Paymenter\Extensions\Servers\Domains\Presentation\State::Queued->label())
    ->assertDontSee(\Paymenter\Extensions\Servers\Domains\Presentation\State::UnderReview->label())->assertActionHidden('release')->assertActionVisible('hold');
$first->call('mountAction','release')->assertNotified('Hold already released');
same($audit,count($stale->fresh()->policy['staff_actions']),'An old Release writes nothing');
// That click refreshed the page, so its next action runs from current facts.
$second->callAction('hold')->assertNotified(\Paymenter\Extensions\Servers\Domains\Admin\Actions\OperationActions::DONE['hold'])->assertSee(\Paymenter\Extensions\Servers\Domains\Presentation\State::UnderReview->label())->assertActionVisible('release');
same(['held',$audit+1],[$stale->fresh()->state,count($stale->fresh()->policy['staff_actions'])],'Put on hold works on the same page after an old click');
$first->call('mountAction','hold')->assertNotified('Already on hold')->assertSee(\Paymenter\Extensions\Servers\Domains\Presentation\State::UnderReview->label())->assertActionHidden('hold');
same($audit+1,count($stale->fresh()->policy['staff_actions']),'An old Put on hold writes nothing');
// The page that already acted is current again, so a double click on it writes once.
$second->callAction('release')->assertNotified('Hold released')->call('mountAction','release')->assertNotified('Hold already released');
same($audit+2,count($stale->fresh()->policy['staff_actions']),'A double click on one page writes once');
echo "Old clicks passed.\n";

$nativeSuccessful=true;
