<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/staff-operation-fixture.php';
use Paymenter\Extensions\Servers\Domains\Registration\Execution\ContactRecovery;
require_once __DIR__.'/Support/ConsumerFixtures.php';
use Paymenter\Extensions\Servers\Domains\Tests\ConsumerFixtures as Fixtures;
$contacts=Fixtures::contactFields((int)$user->id);
expect(Fixtures::registrarContactAccepts('enom',$contacts),'Complete fixture account contact is accepted');

// Scheduler recovery uses the same paid, unsent and ownership checks, without a staff click.
$user->properties()->where('key','phone')->update(['value'=>'']);
$automatic=$new(placeholderComFixtureName('automatic-contact-recovery-placeholder.com'),true,true,'register');$held=Fixtures::holdContact('request:'.$automatic->id);
same('held',$held['state'],'Fixture invokes real contact hold');
same(false,Fixtures::registrarContactAccepts('enom',Fixtures::contactFields((int)$user->id)),'Missing phone is refused by registrar validation');
$financial=nativeFinancialSnapshot($automatic);
app(\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeDispatch::class)->enqueue($automatic->id);
same('held',$automatic->fresh()->state,'Incomplete account stays held');
$user->properties()->where('key','phone')->update(['value'=>'+1.2025550100']);
app(\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeDispatch::class)->enqueue($automatic->id);
same('queued',$automatic->fresh()->state,'Valid account details automatically readmit the original registration');
same($financial,nativeFinancialSnapshot($automatic),'Automatic contact recovery never changes money');
same('account_automatic',ContactRecovery::readmissions($automatic)[0]['source']??null,'System recovery is identified in the audit');
same(0,$state->writes,'Automatic contact recovery never sends directly');
$nativeSuccessful=true;
