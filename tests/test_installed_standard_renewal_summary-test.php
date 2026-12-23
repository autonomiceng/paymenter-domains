<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Native issued debt and owner/list projections must agree; a DTO-only fixture misses invoice membership.
require __DIR__.'/Support/renewal-execution.php';
require __DIR__.'/Support/owner-pages.php';
use Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainSummaries;
use Paymenter\Extensions\Servers\Domains\Presentation\{DomainListRow,DomainPage};
[$op,$d,$binding,$invoice]=$makeRenewal(placeholderComFixtureName('standard-summary-placeholder.com'));
$clock->instant=new DateTimeImmutable('2027-09-27T12:00:00Z');
$summary=fn()=>(new DomainSummaries)->one($user,$d->id,$clock->now()->getTimestamp());
$detail=fn($s)=>DomainPage::slots($owners->present($d->fresh()),$s,null)['invoice']['state'];
// The list's note, as the state it names.
$list=fn($s)=>array_search(DomainListRow::renewal($s)['note'],['paid'=>DomainPage::PAID_LABEL.' '.strtolower(DomainPage::INVOICE['paid']),'review'=>DomainPage::PAID_LABEL.': '.DomainPage::INVOICE['review']],true);
$s=$summary();
same('paid',$detail($s),'Valid standard invoice is Paid on the detail page');
same('paid',$list($s),'Valid standard invoice is Paid on the list');
// Paid, but the registrar has not confirmed the renewal: the detail says Under review, so the list must too (demo R18b).
$state=$op->fresh()->state;$op->forceFill(['state'=>'uncertain'])->saveQuietly();
$s=$summary();
same('review',$detail($s),'Detail keeps an unconfirmed paid renewal under review');
same('review',$list($s),'List agrees with detail on an unconfirmed paid renewal');
expect(!$s->renewalInvoicePaid && !$s->renewalInvoiceMissing,'Unconfirmed paid renewal is neither Paid nor not issued');
$op->forceFill(['state'=>$state])->saveQuietly();
same('paid',$list($summary()),'Restored renewal is Paid on the list again');
// Turning off future invoices does not hide an already funded repeat wait.
$policy=$d->renewal_policy;$d->update(['renewal_policy'=>[...$policy,'owner_auto_renew'=>false]]);
$s=$summary();expect($s->renewalInvoicePaid,'Future invoices Off retains issued Paid state');
same('paid',$list($s),'Off still names the retained paid cycle');
same('paid',$detail($s),'Detail keeps the same retained paid cycle');
$d->update(['renewal_policy'=>$policy]);
// A cancelled invoice needs the same full membership checks on list and detail.
$invoice->forceFill(['status'=>'cancelled'])->saveQuietly();$s=$summary();
// This invoice was paid, so cancelling it cannot prove the renewal unpaid and unsent: both stay under review.
same('review',$list($s),'Valid cancelled debt agrees on list');
same('review',$detail($s),'Valid cancelled debt agrees on detail');
$invoice->forceFill(['user_id'=>commerceUser()->id])->saveQuietly();$s=$summary();
same('review',$detail($s),'Foreign cancelled invoice remains under review');
same('review',$list($s),'Foreign cancellation is not trusted by list');
$invoice->forceFill(['status'=>'paid','user_id'=>$user->id])->saveQuietly();
// A zero extra line preserves the paid amount but invalidates the exact standard renewal debt shape.
// Privileged retained-state mutation: live billing guards already refuse this malformed shape.
App\Models\InvoiceItem::withoutEvents(fn()=>$invoice->items()->create(['description'=>'Synthetic extra renewal line','quantity'=>1,'price'=>'0.00','reference_type'=>null,'reference_id'=>null]));
same('paid',$invoice->fresh()->status,'Extra-line fixture retains the native paid status');
same(2,$invoice->items()->count(),'Extra-line fixture retains both invoice members');
$s=$summary();
same('review',$detail($s),'Detail refuses a standard invoice with an extra line');
$row=DomainListRow::renewal($s);
same('review',$list($s),'List agrees with detail instead of trusting the Paid status');
expect(!$s->renewalInvoicePaid && !$row['invoiceMissing'],'Invalid issued debt is under review rather than Paid or not issued');
$nativeSuccessful=true;echo "Standard paid renewal invoice membership agrees on list and detail.\n";
