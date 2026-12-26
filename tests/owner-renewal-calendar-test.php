<?php
// Native owner renewal calendar; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use App\Models\Invoice;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
// Native checkout, locked invoice creation and owner confirmation share the existing financial fixture.
$registrationNames=['owner-renew-placeholder.com','owner-renew-late-placeholder.com'];
require __DIR__.'/Support/owner-renewal-fixture.php';
require __DIR__.'/Support/owner-renewal-terms.php';
$binding=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$d->server_id)->sole());
$publishOwnerCalendarTerms($binding);
$setting('early_renewal',true);
// A two-year request on the last request day keeps horizon-bounded terms; owner-renewal-test.php runs the annual
// last day with auto-renew off and what expiry does to the cycle.
$d->update(['renewal_policy'=>[...($d->renewal_policy??[]),'owner_auto_renew'=>true]]);
$clock->instant=new DateTimeImmutable('2027-10-17T23:59:59Z');
same(['terms'=>[1,2],'order_by'=>'2027-10-17'],array_intersect_key($billing->renewalChoices($d),['terms'=>1,'order_by'=>1,'late'=>1]),'Last-day preview offers two years');
$response=$controller->renew($req($d,['years'=>'2']),$d->id);
$lastOp=Operation::where('domain_id',$d->id)->where('action','renew')->sole();$lastInvoice=Invoice::findOrFail($lastOp->invoice_id);
same(route('invoices.show',['invoice'=>$lastInvoice,'pay'=>1]),$response->getTargetUrl(),'Last-day POST accepts two-year request');
same('2027-10-17',$lastInvoice->due_at->format('Y-m-d'),'Late invoice is due today');
same($lastInvoice->id,$billing->invoice($d->id,$user,2)->id,'Late duplicate reuses invoice');
same($lastInvoice->id,$billing->invoice($d->id)->id,'Scheduled billing reuses late manual cycle');
same(1,Operation::where('domain_id',$d->id)->where('action','renew')->count(),'One late cycle invoice');

$nativeSuccessful=true;echo "Owner two-year last-day renewal passed.\n";
