<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/reminders.php';
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Money\Returns\DisputeRecoveries;

// A lost dispute removed credit returned on a peer order: the customer gets one removal notice.
$peer=$new('credit-notice-peer-placeholder.com');
[$domain]=$make(placeholderComFixtureName('credit-removed-notice-placeholder.com'),false);
$op=Operation::where('domain_id',$domain->id)->where('action','register')->sole();
$dispute='synthetic_credit_removed';
$committed=$clock->now()->modify('-59 minutes');
DB::table('domains_operations')->where('id',$peer->id)->update(['invoice_id'=>$op->invoice_id,'state'=>'rejected']);$peer->refresh();
$payment=\App\Models\InvoiceTransaction::where('invoice_id',$op->invoice_id)->where('amount','>','0')->sole();
DB::table('invoice_transactions')->where('id',$payment->id)->update(['amount'=>'5.00']);
MoneyFacts::retain($peer,MoneyFacts::credit(null,[(int)$payment->id=>300]));
MoneyFacts::hold($peer,MoneyFacts::loss($dispute,(int)$payment->id,300,100,100,null,$committed->format(DATE_ATOM)));
DB::table('domains_obligation_alerts')->insert(['alert_key'=>DisputeRecoveries::key('dispute_recovery',$dispute),
    'domain_id'=>$domain->id,'generation'=>$domain->authority_generation,'code'=>'dispute_recovery',
    'operation_id'=>$op->id,'first_seen'=>$committed->getTimestamp(),'last_seen'=>$committed->getTimestamp(),'resolved_at'=>$committed->getTimestamp()]);
$delivery=static fn()=>DB::table(\Paymenter\Extensions\Servers\Domains\Audit\Audit::TABLE)->where('notice_key',hash('sha256',$domain->id.':recovery:'.$dispute));
same(true,$reminders->remind((int)$domain->id),'The reminder check delivers the credit notice');
same('notice_accepted',$delivery()->sole()->kind,'email.dispute: The credit notice has a recorded delivery');
$reminders->remind((int)$domain->id);
same(1,$delivery()->count(),'Repeated reminder checks do not duplicate the credit notice');
$nativeSuccessful=true;
