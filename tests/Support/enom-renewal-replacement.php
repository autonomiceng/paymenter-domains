<?php
// Installed unsent-cycle settlement; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts;
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\DomainBilling;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations;
use Illuminate\Support\Facades\{Cache,DB};
$start('replacement');$op=$ops['replacement'];
config(['domains.enom_test_sends_per_day'=>$recentSends()+5]);(new RuntimeWork($clock,new RuntimePorts))->operation($op->id);same('held',$op->fresh()->state,'Replacement begins with proven unsent cap hold');
config(['domains.enom_test_sends_per_day'=>1000]);
$reviewAction=static function(string $action)use($op,$staff,$clock):void {
    $domain=$op->domain()->firstOrFail();$ticket=StaffOperationReview::ticket($staff->id,$domain->id,$op->id,$action,StaffOperationReview::stamp($op->fresh(),$domain),$clock);
    (new StaffOperations($clock))->run($staff,$domain->id,$op->id,$action,$ticket,'Review unsent renewal settlement and replacement');
};
$expiry=$op->domain->provider_expires_at->format('Y-m-d');$reviewAction('refund');same('rejected',$op->fresh()->state,'Audited unsent refund closes the old obligation');
$replacement=$make($op->domain);$old=$op->fresh()->getRawOriginal();
same(null,$op->fresh()->policy['renewal_replacement']['actor_id'],'Exact old credit automatically authorizes ordinary replacement');
same($op->operation_key.':replacement:1',$replacement->operation_key,'One independently authorized replacement');same($expiry,$replacement->domain->provider_expires_at->format('Y-m-d'),'Credit and replacement retain expiry');
$clock->at=new DateTimeImmutable('2027-10-20T12:00:00Z');Cache::flush();DB::table('domains_read_budgets')->where('server_id',$server->id)->delete();Paymenter\Extensions\Servers\Domains\Registrars\Enom\resetWire(['reply'=>$renewReply]);
(new RuntimeWork($clock,new RuntimePorts))->operation($replacement->id);same('pending',$replacement->fresh()->state,'Replacement paid obligation sends once');
$count=count($GLOBALS['enomWire']['forms']);(new RuntimeWork($clock,new RuntimePorts))->operation($replacement->id);
same(1,count(array_filter($GLOBALS['enomWire']['forms'],fn($p)=>$p['Command']==='Extend')),'Replacement never resends');same($old,$op->fresh()->getRawOriginal(),'Replacement preserves old obligation and refund evidence');
