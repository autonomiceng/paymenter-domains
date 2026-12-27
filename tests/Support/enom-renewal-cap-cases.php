<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer;
use Illuminate\Support\Facades\Cache;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts;
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\TestReservationPolicy;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations;
use function Paymenter\Extensions\Servers\Domains\Registrars\Enom\resetWire;
$renewalGroup='cap';
$renewalCases=['cap'];
require __DIR__.'/enom-renewal-holders.php';
fixtureRules($server, ['early_renewal'=>true]);
require __DIR__.'/enom-renewal-execution-fixture.php';
$start('cap');$op=$ops['cap'];$clock->at=new DateTimeImmutable('2027-10-16T12:00:00Z');
$try=static function()use($op,$clock):array{(new RuntimeWork($clock,new RuntimePorts))->operation($op->id);$now=$op->fresh();
    return [$now->state,$now->safe_code,\Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt::of($now)->sealed(),count(array_filter($GLOBALS['enomWire']['forms'],fn($p)=>$p['Command']==='Extend'))];};
config(['domains.enom_test_sends_per_day'=>'invalid']);same(['held','enom_test_renewal_call_cap',false,0],$try(),'A stop other than our limit is held unsent for staff');
config(['domains.enom_test_sends_per_day'=>1000,'domains.enom_identity.environment'=>null]);$domain=$op->domain()->firstOrFail();$offTicket=StaffOperationReview::ticket($staff->id,$domain->id,$op->id,'release',StaffOperationReview::stamp($op->fresh(),$domain),$clock);
try{(new StaffOperations($clock))->run($staff,$domain->id,$op->id,'release',$offTicket,'Reviewed hold while TEST renewal is off');throw new LogicException('Off cannot release renewal cap');}catch(DomainException){}
same('held',$op->fresh()->state,'Deployment off retains cap hold');config(['domains.enom_identity.environment'=>'test']);$ticket=StaffOperationReview::ticket($staff->id,$domain->id,$op->id,'release',StaffOperationReview::stamp($op->fresh(),$domain),$clock);
(new StaffOperations($clock))->run($staff,$domain->id,$op->id,'release',$ticket,'Reviewed unsent renewal and restored TEST call capacity');same('queued',$op->fresh()->state,'Audited release makes unsent cap retryable');
// The limit is reached between two reads and is never raised: only its 24 hours end.
Cache::flush();while($recentSends()<30){TestReservationPolicy::admit(\Paymenter\Extensions\Servers\Domains\Data\Environment::Test,'test-uid','GetBalance', CallConsumer::Staff);}
config(['domains.enom_test_sends_per_day'=>$recentSends()+11]);same(['queued','renewal_rate_limited',false,0],$try(),'A renewal stopped by our limit goes back in the queue');same(11,count($GLOBALS['enomWire']['forms']),'The refused twelfth read is not sent');
$revision=$op->fresh()->transition_revision;$try();same($revision,$op->fresh()->transition_revision,'It waits for its next try');
$clock->at=$clock->at->modify('+25 hours');Carbon\Carbon::setTestNow(Carbon\Carbon::now()->addHours(25));Cache::flush();
same('pending',$try()[0],'It is sent after the limit resets');same(1,$try()[3],'It is sent once');
file_put_contents($receipt.'.renewal',json_encode(['operation'=>$op->id,'money'=>$money()],JSON_THROW_ON_ERROR));

$nativeSuccessful=true;
echo "Installed renewal cap passed.\n";
