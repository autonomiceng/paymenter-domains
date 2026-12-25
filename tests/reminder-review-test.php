<?php
// Saved-evidence and alert regressions. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/operation-row.php';
require_once __DIR__.'/Support/reserved-fixtures.php';
require __DIR__.'/Support/reminders.php';
use App\Models\{NotificationTemplate,ServiceCancellation};
use Illuminate\Support\Facades\DB;

use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\ReminderTemplates;
[$d]=$make(placeholderComFixtureName('disabled-alert-placeholder.com'),false);$d->update(['provider_expires_at'=>null]);
same(false,$reminders->remind($d->id),'Disabled delivery still inspects');
expect(DB::table('domains_obligation_alerts')->where('domain_id',$d->id)->where('code','unknown_expiry')->exists(),'Disabled schedule gets expiry alert');
$enable();
[$d]=$make(placeholderComFixtureName('complimentary-notice-placeholder.com'),false);DB::table('domains_domains')->where('id',$d->id)->update(['price_mode'=>'complimentary']);
$clock->instant=new DateTimeImmutable('2027-09-18T12:00:00Z');expect($reminders->remind($d->id),'Complimentary month-out has no invoice promise');
$clock->instant=new DateTimeImmutable('2027-10-05T12:00:00Z');same(false,$reminders->remind($d->id),'No false invoice alert for complimentary pricing');
same(0,DB::table('domains_obligation_alerts')->where('domain_id',$d->id)->where('code','missing_obligation')->count(),'Complimentary invoice is not expected');
$clock->instant=new DateTimeImmutable('2027-10-11T12:00:00Z');$reminders->remind($d->id);
expect(DB::table('domains_obligation_alerts')->where('domain_id',$d->id)->where('code','missing_execution')->exists(),'Missing complimentary execution is visible at due date');
[$d]=$make(placeholderComFixtureName('failure-retained-placeholder.com'));$template=NotificationTemplate::where('key','domains_domain_expiring')->sole();$body=$template->body;
$template->update(['body'=>'{{ $unknown->property }}']);same(false,$reminders->remind($d->id),'Render error has no handoff');
$clock->instant=$clock->now()->modify('+3 days');$reminders->remind($d->id);
expect(DB::table('domains_obligation_alerts')->where('domain_id',$d->id)->where('code','template_failed')->whereNull('resolved_at')->exists(),'Unsent failure does not resolve outside its window');
$template->update(['body'=>$body]);$clock->instant=$clock->now()->modify('-3 days');expect($reminders->remind($d->id),'Fixed template retries');
same(0,DB::table('domains_obligation_alerts')->where('domain_id',$d->id)->where('code','template_failed')->whereNull('resolved_at')->count(),'Accepted notice resolves prior rendering failure');
[$d]=$make(placeholderComFixtureName('issued-calendar-placeholder.com'));fixtureRules($d->service->product->server, ['issue_days'=>'invalid']);
expect($reminders->remind($d->id),'Issued invoice keeps immutable calendar despite later malformed settings');fixtureRules($d->service->product->server, ['issue_days'=>null]);
[$d]=$make(placeholderComFixtureName('missing-template-placeholder.com'));$template->delete();same(false,$reminders->remind($d->id),'Missing template never becomes a preference suppression');
same(0,fixtureNoticeEvents($d->id)->count(),'No claim for absent template');ReminderTemplates::ensure();expect($reminders->remind($d->id),'Restored template remains retryable');
[$d,$invoice,$op]=$make(placeholderComFixtureName('retired-unpaid-expiry-placeholder.com'));(new \Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalCycles($bindings,$clock))->retireUnpaid($op->id);
$clock->instant=new DateTimeImmutable('2027-10-21T12:00:00Z');expect($reminders->remind($d->id),'Retired unpaid cycle still gets expiry notice');
expect(DB::table('domains_obligation_alerts')->where('domain_id',$d->id)->where('code','renewal_unpaid')->exists(),'Retired unpaid debt has an accurate label');
// An early renewal the sweep closed is not a missed renewal: the scheduled invoice is still to come.
[$d,,$op]=$make(placeholderComFixtureName('early-unpaid-closed-placeholder.com'));$op=$op->fresh();$clock->instant=new DateTimeImmutable('2027-09-20T12:00:00Z');
DB::table('domains_operations')->where('id',$op->id)->update(['policy'=>encrypt(json_encode([...$op->policy,'calendar'=>['issue'=>'2027-10-01','due'=>'2027-10-11']]),false)]);
(new \Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalCycles($bindings,$clock))->closeEarlyUnpaid($d->id);same('renewal_cancelled_unpaid',$op->fresh()->safe_code,'Early renewal closed');
$reminders->remind($d->id);same(0,DB::table('domains_obligation_alerts')->where('domain_id',$d->id)->where('code','renewal_unpaid')->count(),'A closed early renewal asks nobody to chase payment');
[$d]=$make(placeholderComFixtureName('overdue-reminder-placeholder.com'));$clock->instant=new DateTimeImmutable('2027-10-17T12:00:00Z');expect($reminders->remind($d->id),'Overdue invoice still has safe notice');
expect(\Illuminate\Support\Facades\Mail::queued(\Paymenter\Extensions\Servers\Domains\Mail\DomainNotice::class)->last()->data['overdue'],'One-day notice never asks customer to meet a past due date');
// The evening of the due day in the site's zone is already the next day in UTC: the mail goes by the site's day, as the pages do.
[$d]=$make(placeholderComFixtureName('due-evening-placeholder.com'));$clock->instant=new DateTimeImmutable('2027-10-12T03:00:00Z');config(['domains.time_zone'=>'America/Los_Angeles']);
expect($reminders->remind($d->id),'The notice goes out on the due evening');
$mail=\Illuminate\Support\Facades\Mail::queued(\Paymenter\Extensions\Servers\Domains\Mail\DomainNotice::class)->last();
same([$d->domain,'Oct 11, 2027',false],[$mail->data['domain'],$mail->data['due'],$mail->data['overdue']],'Not past due before the site day ends');config(['domains.time_zone'=>null]);
// Future-only stop preserves the existing invoice reminder and its original execution path.
[$d]=$make(placeholderComFixtureName('issued-stop-reminder-placeholder.com'));ServiceCancellation::create(['service_id'=>$d->service_id,'type'=>'end_of_period','reason'=>'Stop future cycles']);
expect($reminders->remind($d->id),'Issued debt reminder continues under end-of-period stop');
same(true,\Illuminate\Support\Facades\Mail::queued(\Paymenter\Extensions\Servers\Domains\Mail\DomainNotice::class)->last()->data['invoice'],'Stopped holding reminder still links retained debt');
// An existing invoice must not promise a renewal that current authority refuses.
foreach(['cancelled','paused','anchor','revision'] as $case){
    [$d]=$make(placeholderComFixtureName('invoice-authority-'.$case.'-placeholder.com'));
    if($case==='cancelled'){ServiceCancellation::create(['service_id'=>$d->service_id,'type'=>'immediate','reason'=>'Synthetic request']);}
    if($case==='paused'){$d->update(['renewal_policy'=>[...$d->renewal_policy,'automatic_spend_paused'=>true]]);}
    if($case==='anchor'){$p=$d->renewal_policy;unset($p['billing_anchor']);$d->update(['renewal_policy'=>$p]);}
    if($case==='revision'){$d->update(['confirmed_revision'=>$d->confirmed_revision+1]);}
    expect($reminders->remind($d->id),'The required notice still goes out: '.$case);
    same(null,\Illuminate\Support\Facades\Mail::queued(\Paymenter\Extensions\Servers\Domains\Mail\DomainNotice::class)->last()->data['invoice'],'No misleading invoice payment promise: '.$case);
    expect(DB::table('domains_obligation_alerts')->where('domain_id',$d->id)->where('code','held_obligation')->exists(),'Current authority refusal alerts staff: '.$case);
}
// A recorded registration credit must not wait behind an accepted renewal window.
[$d,$invoice,$renew]=$make(placeholderComFixtureName('credit-during-renewal-placeholder.com'));expect($reminders->remind($d->id),'Renewal window already accepted');
$credit=\App\Models\Credit::firstOrCreate(['user_id'=>$d->user_id,'currency_code'=>'USD'],['amount'=>'12.00']);
$order=\Paymenter\Extensions\Servers\Domains\Models\Operation::create(operationRow(['domain_id'=>$d->id,'service_id'=>$d->service_id,'server_id'=>$d->server_id,
    'registrar_key'=>$d->registrar_key,'account_fingerprint'=>$d->account_fingerprint,'authority_generation'=>$d->authority_generation,'operation_key'=>'order-credit-notice',
    'action'=>'register','term'=>1,'funding_basis'=>'paid_invoice','state'=>'rejected','payload'=>[],'invoice_id'=>$invoice->id]));
$paid=DB::table('invoice_transactions')->insertGetId(['invoice_id'=>$invoice->id,'amount'=>'12.00','fee'=>'0.00','status'=>'succeeded','created_at'=>now(),'updated_at'=>now()]);
MoneyFacts::retain($order,MoneyFacts::credit($credit->id,[$paid=>1200],$clock->now()->format(DATE_ATOM)));
expect($reminders->remind($d->id),'Recorded credit sends during an already accepted renewal window');
same(false,$reminders->remind($d->id),'Credit remains idempotent');
$clock->instant=$clock->now()->modify('+3 days');$reminders->remind($d->id);
same(0,DB::table('domains_obligation_alerts')->where('domain_id',$d->id)->where('code','credit_notice_overdue')->count(),'Accepted credit never becomes overdue');
[$d]=$make(placeholderComFixtureName('expired-without-invoice-placeholder.com'),false);$clock->instant=new DateTimeImmutable('2027-10-21T12:00:00Z');
expect($reminders->remind($d->id),'Expiry notice needs no live invoice or price promise');
[$d]=$make(placeholderComFixtureName('complimentary-off-placeholder.com'),false);DB::table('domains_domains')->where('id',$d->id)->update(['price_mode'=>'complimentary']);
ServiceCancellation::create(['service_id'=>$d->service_id,'type'=>'end_of_period','reason'=>'Synthetic request']);expect($reminders->remind($d->id),'Complimentary cancellation still receives renewal-off notice');
same(false,\Illuminate\Support\Facades\Mail::queued(\Paymenter\Extensions\Servers\Domains\Mail\DomainNotice::class)->last()->data['complimentary'],'Renewal-off takes precedence over complimentary pricing');
echo "Independent inspection, account drift, complimentary notices, retained failures and template recovery passed.\n";$nativeSuccessful=true;
