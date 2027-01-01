<?php
// Native renewal authority, preferences, retention and bounded cursors. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/reminders.php';
use App\Models\{NotificationTemplate,ServiceCancellation};
use Illuminate\Support\Facades\{DB,Mail};
use Paymenter\Extensions\Servers\Domains\Domains;
use Paymenter\Extensions\Servers\Domains\Mail\DomainNotice;

use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\{ReminderSchedules,ReminderSchema};
$enable();
[$d,$invoice,$op]=$make(placeholderComFixtureName('changed-invoice-placeholder.com'));DB::table('invoice_items')->where('id',$invoice->items()->sole()->id)->update(['price'=>'99.00']);
expect($reminders->remind($d->id),'The required notice still goes out');same(null,Mail::queued(DomainNotice::class)->last()->data['invoice'],'Changed invoice is never a payment instruction');
expect(DB::table('domains_obligation_alerts')->where('domain_id',$d->id)->where('code','invalid_invoice')->exists(),'Invalid invoice staff alert');
// Payment comes a moment before a worker takes the renewal.
[$d,$invoice,$op]=$make(placeholderComFixtureName('paid-not-taken-placeholder.com'));\App\Helpers\ExtensionHelper::addPayment($invoice->id,null,$invoice->total);
$reminders->remind($d->id);same(['waiting','paid',0],[$op->fresh()->state,$invoice->fresh()->status,DB::table('domains_obligation_alerts')->where('domain_id',$d->id)->where('code','invalid_invoice')->count()],'A paid renewal waiting for its worker is no invoice problem');
[$d]=$make(placeholderComFixtureName('planned-invoice-placeholder.com'),false);$clock->instant=new DateTimeImmutable('2027-09-18T12:00:00Z');
\Paymenter\Extensions\Servers\Domains\Models\Price::where('action','renew')->update(['observed_at'=>$clock->now()->format('Y-m-d H:i:s')]);
expect($reminders->remind($d->id),'Source month-out scheduled invoice reminder');
same(\Paymenter\Extensions\Servers\Domains\Presentation\StaffTime::day('2027-09-27'),Mail::queued(DomainNotice::class)->last()->data['invoice_on'],'Known saved issue date');
// The registrar turned the one-year renewal off: billing issues nothing, so the notice names no day and the forecast leaves it out.
[$d]=$make(placeholderComFixtureName('annual-disabled-placeholder.com'),false);$clock->instant=new DateTimeImmutable('2027-09-18T12:00:00Z');
$account=\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$d->server_id)->sole();$rate=DB::table('domains_prices')->where(['server_id'=>$d->server_id,'tld'=>$d->tld,'action'=>'renew','term'=>1]);$onSale=(array)$rate->first(['cost_enabled','wholesale']);
$counted=static fn():int=>array_sum(array_map(static function(bool $managed)use($account,$clock,$caps,$d):int {
    DB::table('domains_domains')->where('id',$d->id)->update(['billing_managed'=>$managed]);
    return ($managed?1:-1)*\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\BalanceForecast::for($account,$clock->now(),$caps)['count'];
},[false,true]));
$plan=static function()use($d,$caps,$clock,$bindings):array {
    $alerts=[];$notice=DB::transaction(function()use($d,$caps,$clock,$bindings,&$alerts):?array {
        return \Paymenter\Extensions\Servers\Domains\Renewal\Reminders\RenewalReminders::plan(\Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks::take($d->fresh(),catalogue:$caps),ReminderSchedules::read(),$clock->now(),$alerts,$bindings);});
    return [$notice['data']['invoice_on'],$notice['data']['plain']??false];
};
same([1,[\Paymenter\Extensions\Servers\Domains\Presentation\StaffTime::day('2027-09-27'),false]],[$counted(),$plan()],'Fixture: a renewal on sale is forecast and its invoice day promised');
$rate->update(['cost_enabled'=>false,'wholesale'=>null]);
same([0,[null,true]],[$counted(),$plan()],'A renewal billing will not issue is neither forecast nor promised');
$clock->instant=new DateTimeImmutable('2027-09-27T12:00:00Z');same(null,$billing->invoice($d->id),'Billing issues none on its day');
$rate->update($onSale);
// While we hold renewal invoices for the registrar account, staff get the missing invoice alert from the day it would have been issued, and it stays open.
[$d]=$make(placeholderComFixtureName('held-invoices-placeholder.com'),false);$clock->instant=new DateTimeImmutable('2027-09-18T12:00:00Z');
config(['domains.enom_identity.environment'=>'live']);
same(true,\Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Accounts::holdsRenewalInvoices(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$d->server_id)->sole())),'Fixture: the account holds renewal invoices');
$missing=static function(string $day)use($clock,$reminders,$d):int {$clock->instant=new DateTimeImmutable($day.'T12:00:00Z');$reminders->remind($d->id);
    return DB::table('domains_obligation_alerts')->where(['domain_id'=>$d->id,'code'=>'missing_obligation'])->whereNull('resolved_at')->count();};
$missing('2027-09-18');$held=Mail::queued(DomainNotice::class)->last();
same([$d->domain,true,true],[$held->data['domain'],$held->data['plain'],$held->data['renewal_held']],'The 30 day notice knows that a hold stops the invoice');
// Stock text of an earlier release promised a restart behind $paused. A copy that staff edited keeps that branch, and must not reach it.
same('generic',trim(Illuminate\Support\Facades\Blade::render('@if($plain ?? false)@if($paused ?? false)promise @else generic @endif @endif',$held->data)),'An edited earlier template promises nothing');
same([0,0,1,1],array_map($missing,['2027-09-18','2027-09-21','2027-09-27','2027-10-01']),'The alert opens on the issue day and stays open');
config(['domains.enom_identity.environment'=>null]);
// Spending paused for the one domain: billing refuses that renewal, and its customer reads the same notice.
[$d]=$make(placeholderComFixtureName('spending-paused-placeholder.com'),false);$clock->instant=new DateTimeImmutable('2027-09-18T12:00:00Z');
$d->update(['renewal_policy'=>[...$d->renewal_policy,'automatic_spend_paused'=>true]]);
expect($reminders->remind($d->id),'The 30 day notice goes out while spending is paused');$held=Mail::queued(DomainNotice::class)->last();
same([$d->domain,true,true,null],[$held->data['domain'],$held->data['plain'],$held->data['renewal_held'],$held->data['invoice_on']],'The 30 day notice says that auto-renew is paused and promises no invoice');
[$d]=$make(placeholderComFixtureName('renewal-off-placeholder.com'),false);ServiceCancellation::create(['service_id'=>$d->service_id,'type'=>'end_of_period','reason'=>'Synthetic request']);
$cancelCounts=[App\Models\Invoice::count(),Paymenter\Extensions\Servers\Domains\Models\Operation::count()];
same(null,$billing->invoice($d->id),'Scheduled billing quietly skips a native cancellation before the notice');
same($cancelCounts,[App\Models\Invoice::count(),Paymenter\Extensions\Servers\Domains\Models\Operation::count()],'Cancellation notice flow creates no renewal debt');

expect($reminders->remind($d->id),'Renewal-off notice');
$offMail=Mail::queued(DomainNotice::class)->last();
same(null,$offMail->data['invoice'],'Cancelled renewal notice offers no payment instruction (absent invoice is null for retained templates)');

[$d]=$make(placeholderComFixtureName('expired-off-placeholder.com'),false);ServiceCancellation::create(['service_id'=>$d->service_id,'type'=>'end_of_period','reason'=>'Synthetic request']);
$clock->instant=new DateTimeImmutable('2027-10-21T12:00:00Z');
expect($reminders->remind($d->id),'Expired notice at configured three-day window');
// ICANN requires the expiry emails: a customer's preferences turn off only the in-app notice.
[$d]=$make(placeholderComFixtureName('preference-off-placeholder.com'));$template=NotificationTemplate::where('key','domains_domain_expiring')->sole();
$d->service->user->notificationsPreferences()->create(['notification_template_id'=>$template->id,'mail_enabled'=>false,'in_app_enabled'=>false]);
$sent=static fn():array=>[Mail::queued(DomainNotice::class)->count(),\App\Models\Notification::where('user_id',$d->user_id)->count()];
[$mails,$notices]=$sent();expect($reminders->remind($d->id),'An opted-out customer still gets the expiry email');
same([$mails+1,$notices],$sent(),'The opt-out stops only the in-app notice');
$d->service->user->notificationsPreferences()->delete();
// While the site can't send mail the notice waits, and goes out on both channels once it can.
[$waiting]=$make(placeholderComFixtureName('mail-off-placeholder.com'));config(['settings.mail_disable'=>true]);
same(false,$reminders->remind($waiting->id),'Mail off holds the notice');same([$mails+1,$notices],$sent(),'Mail off sends nothing');
config(['settings.mail_disable'=>false]);expect($reminders->remind($waiting->id),'The held notice sends once mail is back');
same([$mails+2,$notices+1],$sent(),'Both channels delivered');
// Customized schedules survive uninstall and schema reinstallation.
(new Domains([]))->uninstalled();
ReminderSchema::install();
$row=fixtureReminders();same(true,(bool)$row->enabled,'Reinstall retains customized schedule');
$staff->role->update(['permissions'=>[\Paymenter\Extensions\Servers\Domains\Staff\Access\Staff::VIEW]]);
commerceReject(fn()=>fixtureSaveRule($staff, 'reminders', ['on'=>true, 'before'=>'1', 'after'=>'3'], 'revoked_role', $row->revision));
// Real scheduled selection must expose failures without leaking the exception message.
[$broken]=$make(placeholderComFixtureName('throwing-reminder-placeholder.com'));[$healthy]=$make(placeholderComFixtureName('following-reminder-placeholder.com'));
$throwOnRead=[];
\Paymenter\Extensions\Servers\Domains\Models\Domain::retrieved(static function($domain)use(&$throwOnRead):void {
    if(isset($throwOnRead[$domain->id])&&$domain->getRawOriginal('domain')!==null){unset($throwOnRead[$domain->id]);throw new RuntimeException('private-reminder-provider-contact-credential');}
});
$handler=new class extends \Monolog\Handler\AbstractHandler {
    public array $warnings=[];
    public function handle(\Monolog\LogRecord $record):bool
    {
        if($record->message!=='Domains reminder check failed.'){return false;}
        $this->warnings[]=['level'=>$record->level,'message'=>$record->message,'context'=>$record->context];
        return true;
    }
};
$logger=logger()->getLogger();$logger->pushHandler($handler);
try {
    DB::table('domains_runtime_turns')->where('producer','reminder')->where('server_id','>',0)->update(['due_at'=>$clock->now()->getTimestamp()+300]);
    fixtureScan('reminder',(int)$broken->server_id,$broken->id-1);
    $throwOnRead=[$broken->id=>true];
    same(1,$reminders->sweep(1,2),'Sweep continues to the healthy next domain with no duplicate notice');
    expect(DB::table('domains_obligation_alerts')->where('domain_id',$broken->id)->where('code','reminder_failed')->exists(),'Throwing reminder retains staff evidence');
}finally{$logger->popHandler();}
same([['level'=>\Monolog\Level::Warning,'message'=>'Domains reminder check failed.',
    'context'=>['domain_id'=>$broken->id,'exception_class'=>RuntimeException::class]]],$handler->warnings,'Warnings contain only class and domain ID, never private exception text or objects');
expect(fixtureNoticeEvents($healthy->id)->where('kind','notice_accepted')->isNotEmpty(),'Later holding still receives its notice');
echo "Native invoice authority, scheduled, off and expired notices, preferences, mail outage, retained schedule and log secrecy passed.\n";$nativeSuccessful=true;
