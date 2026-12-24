<?php
// Synthetic native transfer deadlines, credit notices and channel semantics. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/transfer-fixture.php';require __DIR__.'/Support/staff-panel.php';require __DIR__.'/Support/reminder-mail.php';
require_once __DIR__.'/Support/template-defaults.php';require_once __DIR__.'/Support/reserved-fixtures.php';
$createTransfer = $newTransfer;
$newTransfer = static function (string $name, int $i = 0, bool $paid = true, bool $code = true) use ($createTransfer) {
    return $createTransfer(placeholderComFixtureName($name), $i, $paid, $code);
};
use App\Models\{EmailLog,Notification,NotificationTemplate};
use Illuminate\Support\Facades\{DB,Mail};
use Paymenter\Extensions\Servers\Domains\Mail\DomainNotice;
use Paymenter\Extensions\Servers\Domains\Contracts\Reads;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\ReminderTemplates;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\Reminders;
foreach(['domains_transfer_code_paid','domains_transfer_code_reminder'] as $key){
    $template=NotificationTemplate::where('key',$key)->sole();$default=Reads::stockTemplates()[$key]['body'];
    $shipped=priorReminderDefaults()[$key]['body'];
    foreach([...$shipped,$shipped[0]."\n",'Custom transfer email'] as $body){
        $template->update(['body'=>$body]);ReminderTemplates::ensure();
        same(in_array($body,$shipped,true)?$default:$body,$template->fresh()->body,'Only the exact shipped transfer body upgrades');
    }
    $template->update(['body'=>$default]);ReminderTemplates::ensure();same($default,$template->fresh()->body,'Transfer upgrade is stable');
}
$staff=staffUser([\Paymenter\Extensions\Servers\Domains\Staff\Access\Staff::VIEW,\Paymenter\Extensions\Servers\Domains\Staff\Access\Staff::POLICY]);
fixtureSaveReminders($staff, $tlds[0]->server_id, true, '60,30,7,1', '3', 'transfer_test');
$reminders=new Reminders($clock,$bindings);$renders=[];
// The day a notice shows is the last full one before the real cutoff, so nobody who trusts it is too late.
$lastFullDay=static function(string $shown,\Paymenter\Extensions\Servers\Domains\Models\Operation $op)use($clock):bool{
    $over=(new DateTimeImmutable($shown,\Paymenter\Extensions\Servers\Domains\Presentation\StaffTime::zone()))->setTime(0,0)->modify('+1 day');
    $cutoff=TransferInputs::deadline($op->fresh(),$clock->now());return $over<=$cutoff&&$over->modify('+1 day')>$cutoff;
};
foreach([0,1] as $i){
    $clock->instant=$now;$op=$newTransfer('transfer-notice-placeholder-'.$i.'.com',$i,true,false);$d=$op->domain;if($i===1){$op->update(['state'=>'held','safe_code'=>'contact_details_required']);}
    if($i===1){fixtureReminders($tlds[0]->server_id, ['before_days'=>'[366]']);}
    expect($reminders->remind($d->id),'Paid transfer with missing code is notified for each holder');
    if($i===1){
        expect(DB::table('domains_obligation_alerts')->where('domain_id',$d->id)->where('code','reminder_failed')->whereNull('resolved_at')->exists(),'Unreadable days still alert staff');
        fixtureReminders($tlds[0]->server_id, ['before_days'=>'[1,7,30,60]']);
    }
    expect(Reads::transferAwaitsCode($op->domain->service),'Published read: the code request goes out');
    same(false,$reminders->remind($d->id),'Paid notice deduplicates');
    $mail=Mail::queued(DomainNotice::class)->last();same('domains_transfer_code_paid',$mail->emailTemplate->key,'Initial paid template');
    // The price can still be adjusted before the deadline, so only the receipt of the return names an amount.
    expect(!str_contains($mail->render(),'$'),'Paid notice names no amount');
    expect($lastFullDay($mail->data['deadline'],$op),'Paid notice shows the last full day');
    $renders[]=str_replace([$d->domain,url('/domains/'.$d->id.'/transfer-code')],['example.com','https://example.test/domain'],$mail->render());
    $clock->instant=$now->modify('+23 days');expect($reminders->remind($d->id),'Final-week notice');
    expect(!str_contains(Mail::queued(DomainNotice::class)->last()->render(),'$'),'Deadline reminder names no amount');
    expect($lastFullDay(Mail::queued(DomainNotice::class)->last()->data['deadline'],$op),'Deadline reminder shows the last full day');
    same(false,$reminders->remind($d->id),'Final-week notice deduplicates');
    $clock->instant=$now->modify('+30 days');same(false,$reminders->remind($d->id),'No code request at cutoff');
    $inputs->expireMissingCode($op->id);config(['settings.mail_disable'=>true]);
    same(false,\Paymenter\Extensions\Servers\Domains\Holding\Identity\DomainReservations::held($d->domain),'A returned payment frees the name at both registrars');
    $queued=Mail::queued(DomainNotice::class)->count();$appCount=Notification::where('user_id',$d->user_id)->count();
    same(false,$reminders->remind($d->id),'Forced credit mail cannot fall back to app-only acceptance');
    same(0,fixtureNoticeEvents($d->id,'domains_domain_order_refunded')->count(),'Unavailable forced credit mail consumes no delivery identity');
    expect(DB::table('domains_obligation_alerts')->where('domain_id',$d->id)->where('code','template_failed')->whereNull('resolved_at')->exists(),'Unavailable forced credit mail alerts staff');
    same($queued,Mail::queued(DomainNotice::class)->count(),'Unavailable credit mail queues nothing');
    same($appCount,Notification::where('user_id',$d->user_id)->count(),'Credit app notice waits for mandatory mail');
    config(['settings.mail_disable'=>false]);expect($reminders->remind($d->id),'Only actual account credit is notified');
    same($queued+1,Mail::queued(DomainNotice::class)->count(),'Restored forced credit mail queues exactly once');
    same('notice_accepted',fixtureNoticeEvents($d->id,'domains_domain_order_refunded')->sole()->kind,'Restored credit claim is accepted');
    same(0,DB::table('domains_obligation_alerts')->where('domain_id',$d->id)->where('code','template_failed')->whereNull('resolved_at')->count(),'Accepted credit resolves unavailable-mail alert');
    same(false,$reminders->remind($d->id),'Credit notice deduplicates');
    $last=Mail::queued(DomainNotice::class)->last();same('domains_domain_order_refunded',$last->emailTemplate->key,'Account credit wording');
    expect(str_contains($last->render(),(string)$op->amount),'The receipt names the amount returned');
    expect(!str_contains($last->render(),'registry did not accept'),'No invented registry rejection');
    $credited=$op->fresh();$initial=MoneyFacts::returnOf($credited);MoneyFacts::retainLate($credited,MoneyFacts::credit($initial['credit'],[array_key_first($initial['paid'])=>100],$initial['at']));expect($reminders->remind($d->id),'A later credit on the same request gets its own notice');same(false,$reminders->remind($d->id),'Later credit notice deduplicates');
}
same($renders[0],$renders[1],'Identical customer message for both holders');
// Domains amounts ignore the administrator's native USD format.
$currency = App\Models\Currency::where('code', 'USD')->sole();
$currencyFormat = $currency->only(['format', 'prefix', 'suffix']);
$tld = $tlds[0]; $rule = $tld->only(['catalogue_intent']);
try {
    $currency->update(['format' => '1.000,00', 'prefix' => 'US$', 'suffix' => 'USD']);
    $intent=\Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::decode($tld->catalogue_intent);$tld->update(['catalogue_intent'=>\Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::json([...$intent,'pricing_rule'=>\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::validate(['mode'=>'fixed','markup'=>'0','round_up'=>'none','fixed'=>['register'=>'20.00','renew'=>'20.00','transfer'=>'1234.56']])])]);
    activeFixtureRepublish($fixturePorts,$fixtureClock,$tld->fresh()); activeFixtureRepublish($fixturePorts,$fixtureClock,$tld->id, $now);
    $clock->instant = $now; $op = $newTransfer(placeholderComFixtureName('custom-native-money-placeholder.com'), 0, true, false);
    expect($reminders->remind($op->domain_id), 'M1 custom-format paid transfer queues its real notice');
    $clock->instant = $now->modify('+30 days'); $inputs->expireMissingCode($op->id); expect($reminders->remind($op->domain_id), 'M1 custom-format return queues its receipt');
    $mail = Mail::queued(DomainNotice::class)->last();
    same(['domains_domain_order_refunded', true], [$mail->emailTemplate->key,
        str_contains(html_entity_decode(strip_tags($mail->render()), ENT_QUOTES | ENT_HTML5), '$1,234.56')],
        'M1 real queued transfer template uses the fixed USD format');
    $queued = Mail::queued(DomainNotice::class)->count();
    same([false, $queued], [$reminders->remind($op->domain_id), Mail::queued(DomainNotice::class)->count()], 'M1 formatted notice remains deduplicated');
} finally {
    $currency->update($currencyFormat); $tld->update($rule);
    activeFixtureRepublish($fixturePorts,$fixtureClock,$tld->fresh()); activeFixtureRepublish($fixturePorts,$fixtureClock,$tld->id, $now);
}
$clock->instant=$now;$op=$newTransfer(placeholderComFixtureName('unknown-payment-time-placeholder.com'),0,true,false);
$p=$op->policy;unset($p['paid_at']);DB::table('domains_operations')->where('id',$op->id)->update(['policy'=>encrypt(json_encode($p),false)]);
same(false,$reminders->remind($op->domain_id),'Unknown payment timestamp never guesses deadline');
expect(DB::table('domains_obligation_alerts')->where('domain_id',$op->domain_id)->where('code','unknown_payment_time')->exists(),'Payment time staff alert');
$op=$newTransfer(placeholderComFixtureName('already-has-code-placeholder.com'),0,true,true);same(false,$reminders->remind($op->domain_id),'No missing-code email after valid code');
same(false,Reads::transferAwaitsCode($op->domain->service),'Published read: a saved code is not asked for');
// Temporary mail unavailability never consumes a mandatory notice.
$op=$newTransfer(placeholderComFixtureName('mail-unavailable-placeholder.com'),0,true,false);config(['settings.mail_disable'=>true]);
same(false,$reminders->remind($op->domain_id),'Unavailable forced channel alerts without a claim');
same(0,fixtureNoticeEvents($op->domain_id)->count(),'Temporary unavailability is retryable');
config(['settings.mail_disable'=>false]);expect($reminders->remind($op->domain_id),'Restored forced channel can send');
$op=$newTransfer(placeholderComFixtureName('historical-credit-placeholder.com'),0,true,false);$clock->instant=$now->modify('+30 days');$inputs->expireMissingCode($op->id);
same(false,Reads::transferAwaitsCode($op->domain->service),'Published read: a closed transfer no longer asks for its code');
$clock->instant=$now->modify('+33 days');expect($reminders->remind($op->domain_id),'Never-handed old credit recovers automatically');
same(hash('sha256',$op->domain_id.':refund:'.$op->id),fixtureNoticeEvents($op->domain_id)->sole()->notice_key,'Recovery keeps original delivery key');
same(false,(new Reminders($clock,$bindings))->remind($op->domain_id),'Recovered overdue credit stays once-only after restart');
$credited=$op->fresh();$initial=MoneyFacts::returnOf($credited);MoneyFacts::retainLate($credited,MoneyFacts::credit($initial['credit'],[array_key_first($initial['paid'])=>100],$initial['at']));
expect($reminders->remind($op->domain_id),'Never-handed overdue late credit also recovers');
same(false,$reminders->remind($op->domain_id),'Overdue late credit sends once');
$clock->instant=$now;
// Uncertain handoff is durable and cannot replay, even after a process restart.
$op=$newTransfer(placeholderComFixtureName('uncertain-mail-placeholder.com'),0,true,false);$clock->instant=$now->modify('+30 days');$inputs->expireMissingCode($op->id);$clock->instant=$now->modify('+33 days');$before=Mail::queued(DomainNotice::class)->count();
EmailLog::creating(static function(){throw new RuntimeException('Synthetic queue boundary failure');});
same(false,$reminders->remind($op->domain_id),'Handoff failure returns safely');
same(false,(new Reminders($clock,$bindings))->remind($op->domain_id),'Restart never resends uncertain handoff');
same('domains_domain_order_refunded',\Paymenter\Extensions\Servers\Domains\Audit\Audit::details(fixtureNoticeEvents($op->domain_id)->sole())['template'],'Uncertain overdue refund retains exact delivery for review');
same($before,Mail::queued(DomainNotice::class)->count(),'No replay after handoff failure');
expect(DB::table('domains_obligation_alerts')->where('domain_id',$op->domain_id)->where('code','delivery_uncertain')->exists(),'Handoff uncertainty visible');
same(0,count($state->calls),'No provider writes from reminders');same(0,$state->reads,'No provider reads from reminders');
echo "Both holders: native paid/code cutoff, actual credit notices, neutral content and uncertain handoff passed.\n";$nativeSuccessful=true;
