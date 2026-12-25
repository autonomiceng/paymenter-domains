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
// Oct 14 sends no notice. The wrong invoice stays with staff, and a renewal we hold back on purpose opens nothing.
$between=new DateTimeImmutable('2027-10-14T12:00:00Z');$openRenewal=static fn(int $domain):array=>DB::table('domains_obligation_alerts')->where('domain_id',$domain)
    ->whereIn('code',['invalid_invoice','held_obligation'])->whereNull('resolved_at')->pluck('code')->all();
$clock->instant=$between;same([false,['invalid_invoice']],[$reminders->remind($d->id),$openRenewal($d->id)],'A wrong invoice stays flagged between reminder days');
foreach(['paused','requests-off'] as $case){
    [$d]=$make(placeholderComFixtureName('between-'.$case.'-placeholder.com'));$clock->instant=$between;
    if($case==='paused'){$d->update(['renewal_policy'=>[...$d->renewal_policy,'automatic_spend_paused'=>true]]);}
    else{DB::table('domains_accounts')->where('server_id',$d->server_id)->update(['processing_enabled'=>false]);}
    same([false,[]],[$reminders->remind($d->id),$openRenewal($d->id)],'No daily alert between reminder days: '.$case);
}
DB::table('domains_accounts')->where('server_id',$d->server_id)->update(['processing_enabled'=>true]);
[$d,$invoice,$op]=$make(placeholderComFixtureName('paid-renewal-placeholder.com'));$op->update(['state'=>'queued']);
same(false,$reminders->remind($d->id),'Paid queued renewal needs no reminder');
[$d]=$make(placeholderComFixtureName('planned-invoice-placeholder.com'),false);$clock->instant=new DateTimeImmutable('2027-09-18T12:00:00Z');
\Paymenter\Extensions\Servers\Domains\Models\Price::where('action','renew')->update(['observed_at'=>$clock->now()->format('Y-m-d H:i:s')]);
expect($reminders->remind($d->id),'Source month-out scheduled invoice reminder');
same(\Paymenter\Extensions\Servers\Domains\Presentation\StaffTime::day('2027-09-27'),Mail::queued(DomainNotice::class)->last()->data['invoice_on'],'Known saved issue date');
// An early renewal closed with its payment returned is replaced on the usual day, so the notice names that day and staff get no alert.
[$d]=$make(placeholderComFixtureName('returned-early-placeholder.com'),false);$clock->instant=new DateTimeImmutable('2027-08-01T12:00:00Z');
$early=$billing->invoice($d->id,$d->service->user,1);$op=\Paymenter\Extensions\Servers\Domains\Models\Operation::where('invoice_id',$early->id)->sole();
DB::transaction(fn()=>$early->update(['status'=>'cancelled']));App\Helpers\ExtensionHelper::addPayment($early->id,null,'1.00');
(new \Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds($clock))->creditCancelledRenewal($op->id);
same(true,\Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalCycles::receiptRetired($op->fresh()),'Fixture: the early renewal closed with its payment');
$clock->instant=new DateTimeImmutable('2027-09-18T12:00:00Z');expect($reminders->remind($d->id),'The month-out notice goes out');
same([$d->domain,\Paymenter\Extensions\Servers\Domains\Presentation\StaffTime::day('2027-09-27')],[($mail=Mail::queued(DomainNotice::class)->last())->data['domain'],$mail->data['invoice_on']],'It names the replacement invoice day');
same(0,DB::table('domains_obligation_alerts')->where('domain_id',$d->id)->whereIn('code',['invalid_invoice','held_obligation','missing_obligation'])->count(),'No staff alert for a renewal billing replaces');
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
    return [$notice['data']['invoice_on'],$notice['data']['plain']??false,$notice['data']['paused']??false];
};
same([1,[\Paymenter\Extensions\Servers\Domains\Presentation\StaffTime::day('2027-09-27'),false,false]],[$counted(),$plan()],'Fixture: a renewal on sale is forecast and its invoice day promised');
$rate->update(['cost_enabled'=>false,'wholesale'=>null]);
same([0,[null,true,false]],[$counted(),$plan()],'A renewal billing will not issue is neither forecast nor promised');
$clock->instant=new DateTimeImmutable('2027-09-27T12:00:00Z');same(null,$billing->invoice($d->id),'Billing issues none on its day');
$rate->update($onSale);
// While we hold renewal invoices for the registrar account, the notice promises none and says what the domain page says.
[$d]=$make(placeholderComFixtureName('held-invoices-placeholder.com'),false);$held=$d;$clock->instant=new DateTimeImmutable('2027-09-18T12:00:00Z');
config(['domains.enom_identity.environment'=>'live']);
same(true,\Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Accounts::holdsRenewalInvoices(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$d->server_id)->sole())),'Fixture: the account holds renewal invoices');
expect($reminders->remind($d->id),'The required notice still goes out');
$heldMail=Mail::queued(DomainNotice::class)->last();same([$d->domain,null,true],[$heldMail->data['domain'],$heldMail->data['invoice_on'],$heldMail->data['paused']??false],'Held renewal invoices are not promised');
expect(str_contains($heldMail->render(),\Paymenter\Extensions\Servers\Domains\Presentation\RenewalPayment::PAUSED),'The mail says what the domain page says');
config(['domains.enom_identity.environment'=>null]);
// Registrar requests off holds them too, and the notice says the same.
[$d]=$make(placeholderComFixtureName('requests-off-placeholder.com'),false);$clock->instant=new DateTimeImmutable('2027-09-18T12:00:00Z');DB::table('domains_accounts')->where('server_id',$d->server_id)->update(['processing_enabled'=>false]);
expect($reminders->remind($d->id),'The required notice still goes out');$offMail=Mail::queued(DomainNotice::class)->last();
same([$d->domain,null,true],[$offMail->data['domain'],$offMail->data['invoice_on'],$offMail->data['paused']??false],'Requests off promises no invoice either');
DB::table('domains_accounts')->where('server_id',$d->server_id)->update(['processing_enabled'=>true]);
config(['domains.enom_identity.environment'=>'live']);$d=$held;
// Staff get the missing invoice alert from the day it would have been issued, and it stays open.
$missing=static function(string $day)use($clock,$reminders,$d):int {$clock->instant=new DateTimeImmutable($day.'T12:00:00Z');$reminders->remind($d->id);
    return DB::table('domains_obligation_alerts')->where(['domain_id'=>$d->id,'code'=>'missing_obligation'])->whereNull('resolved_at')->count();};
same([0,0,1,1],array_map($missing,['2027-09-18','2027-09-21','2027-09-27','2027-10-01']),'The alert opens on the issue day and stays open');
config(['domains.enom_identity.environment'=>null]);
[$d]=$make(placeholderComFixtureName('renewal-off-placeholder.com'),false);ServiceCancellation::create(['service_id'=>$d->service_id,'type'=>'end_of_period','reason'=>'Synthetic request']);
$cancelCounts=[App\Models\Invoice::count(),Paymenter\Extensions\Servers\Domains\Models\Operation::count()];
same(null,$billing->invoice($d->id),'Scheduled billing quietly skips a native cancellation before the notice');
same($cancelCounts,[App\Models\Invoice::count(),Paymenter\Extensions\Servers\Domains\Models\Operation::count()],'Cancellation notice flow creates no renewal debt');

expect($reminders->remind($d->id),'Renewal-off notice');
$offMail=Mail::queued(DomainNotice::class)->last();
same(null,$offMail->data['invoice'],'Cancelled renewal notice offers no payment instruction (absent invoice is null for retained templates)');
same(false,$offMail->data['complimentary'],'Native cancellation is not complimentary renewal');
expect(str_contains($offMail->render(),'Auto-renew is off'),'Actual cancelled-service mail says Auto-renew is off');
expect(str_contains($offMail->render(),'contact support before') && !str_contains($offMail->render(),'unless you renew it'),'Renewal-off mail points to support without promising self-service renewal');
expect(str_contains(view('domains::mail-text',$offMail->content()->with)->render(),'Auto-renew is off'),'Cancelled-service text alternative says Auto-renew is off');
expect(!DB::table('domains_obligation_alerts')->where('domain_id',$d->id)->whereIn('code',['missing_obligation','held_obligation','invalid_invoice'])->exists(),'Native cancellation alone creates no renewal billing review alert');
$offNotice=App\Models\Notification::where('user_id',$d->user_id)->latest('id')->firstOrFail();
expect(str_contains($offNotice->title,$d->domain)&&str_contains($offNotice->body,'Auto-renew is off. To keep this domain, contact support before it expires.'),'Actual native in-app reminder says auto-renew is off for the cancelled domain');

[$d]=$make(placeholderComFixtureName('expired-off-placeholder.com'),false);ServiceCancellation::create(['service_id'=>$d->service_id,'type'=>'end_of_period','reason'=>'Synthetic request']);
$clock->instant=new DateTimeImmutable('2027-10-21T12:00:00Z');
expect($reminders->remind($d->id),'Expired notice at configured three-day window');
// ICANN requires the expiry emails: a customer's preferences turn off only the in-app notice.
[$d]=$make(placeholderComFixtureName('preference-off-placeholder.com'));$template=NotificationTemplate::where('key','domains_domain_expiring')->sole();
$d->service->user->notificationsPreferences()->create(['notification_template_id'=>$template->id,'mail_enabled'=>false,'in_app_enabled'=>false]);
$sent=static fn():array=>[Mail::queued(DomainNotice::class)->count(),\App\Models\Notification::where('user_id',$d->user_id)->count()];
[$mails,$notices]=$sent();expect($reminders->remind($d->id),'An opted-out customer still gets the expiry email');
same([$mails+1,$notices],$sent(),'The opt-out stops only the in-app notice');
// Staff can still turn the email off. A window with no channel is suppressed once, without repeated attempts.
[$quiet]=$make(placeholderComFixtureName('no-channel-placeholder.com'));$template->update(['mail_enabled'=>'never']);
same(false,$reminders->remind($quiet->id),'No channel sends nothing');same([$mails+1,$notices],$sent(),'No channel queues no mail');
same('notice_suppressed',fixtureNoticeEvents($quiet->id)->sole()->kind,'Suppressed outcome retained');
$template->update(['mail_enabled'=>'force']);$d->service->user->notificationsPreferences()->delete();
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
// A durable bounded cursor progresses; repeated fixed-time invocation cannot storm an account.
$batch=iterator_to_array(ReminderSchedules::next($clock->now()->getTimestamp(),2),false);same(2,count($batch),'Per-account limit');
$next=iterator_to_array(ReminderSchedules::next($clock->now()->getTimestamp(),2),false);expect(!array_intersect($batch,$next),'Other account turn is independent');
$again=iterator_to_array(ReminderSchedules::next($clock->now()->getTimestamp()),false);same([],$again,'Cadence prevents fixed-time repeat work');
commerceReject(fn()=>iterator_to_array(ReminderSchedules::next($clock->now()->getTimestamp(),26),false));
// Real scheduled selection must expose failures without leaking the exception message.
[$broken]=$make(placeholderComFixtureName('throwing-reminder-placeholder.com'));[$healthy]=$make(placeholderComFixtureName('following-reminder-placeholder.com'));
$throwOnRead=[];
\Paymenter\Extensions\Servers\Domains\Models\Domain::retrieved(static function($domain)use(&$throwOnRead):void {
    if(isset($throwOnRead[$domain->id])&&$domain->getRawOriginal('domain')!==null){unset($throwOnRead[$domain->id]);throw new RuntimeException('private-reminder-provider-contact-credential');}
});
$handler=new class extends \Monolog\Handler\AbstractHandler {
    public array $warnings=[];public bool $fail=false;
    public function handle(\Monolog\LogRecord $record):bool
    {
        if($record->message!=='Domains reminder check failed.'){return false;}
        $this->warnings[]=['level'=>$record->level,'message'=>$record->message,'context'=>$record->context];
        if($this->fail){throw new RuntimeException('private-logger-credential');}return true;
    }
};
$logger=logger()->getLogger();$logger->pushHandler($handler);
try {
    foreach([false,true]as$loggerFails){
        DB::table('domains_runtime_turns')->where('producer','reminder')->where('server_id','>',0)->update(['due_at'=>$clock->now()->getTimestamp()+300]);
        fixtureScan('reminder',(int)$broken->server_id,$broken->id-1);
        $throwOnRead=[$broken->id=>true];$handler->fail=$loggerFails;
        same($loggerFails?0:1,$reminders->sweep(1,2),'Sweep continues to healthy next domain even if warning handler throws; no duplicate notice');
        expect(DB::table('domains_obligation_alerts')->where('domain_id',$broken->id)->where('code','reminder_failed')->exists(),'Throwing reminder retains staff evidence');
    }
}finally{$logger->popHandler();}
same(array_fill(0,2,['level'=>\Monolog\Level::Warning,'message'=>'Domains reminder check failed.',
    'context'=>['domain_id'=>$broken->id,'exception_class'=>RuntimeException::class]]),$handler->warnings,'Warnings contain only class and domain ID, never private exception text or objects');
expect(fixtureNoticeEvents($healthy->id)->where('kind','notice_accepted')->isNotEmpty(),'Later holding still receives its notice');
[$unmanaged]=$make(placeholderComFixtureName('unmanaged-reminder-placeholder.com'));
DB::table('domains_domains')->where('id',$unmanaged->id)->update(['billing_managed'=>false]);
same(false,$reminders->remind($unmanaged->id),'Unmanaged holding quietly skips before managed authority locks');
expect(!fixtureNoticeEvents($unmanaged->id)->isNotEmpty(),'Unmanaged holding sends no notice');
expect(!DB::table('domains_obligation_alerts')->where('domain_id',$unmanaged->id)->exists(),'Unmanaged holding creates no reminder failure alert');
echo "Native invoice authority, scheduled/off/expired notices, preferences, retained migration and bounded cursor checks passed.\n";$nativeSuccessful=true;
