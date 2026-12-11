<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/transfer-fixture.php';
require __DIR__.'/Support/reminder-mail.php';
require_once __DIR__.'/Support/reserved-fixtures.php';
use Illuminate\Support\Facades\{DB,Mail};
use Paymenter\Extensions\Servers\Domains\Mail\DomainNotice;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\ReminderSchedules;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\Reminders;
use Paymenter\Extensions\Servers\Domains\Holding\Retention\EventRetention;
use Paymenter\Extensions\Servers\Domains\Audit\Audit;

$op=$newTransfer(placeholderComFixtureName('retention-refund-placeholder.com'),0,true,false);
ReminderSchedules::enroll($op->server_id);
$reminders=new Reminders($clock,$bindings);
$clock->instant=$now->modify('+30 days');$inputs->expireMissingCode($op->id);
expect($reminders->remind($op->domain_id),'Initial account credit notice is accepted');
$first=fixtureNoticeEvents($op->domain_id)->sole();
same('notice_accepted',$first->kind,'Initial refund handoff completed');
same(hash('sha256',$op->domain_id.':refund:'.$op->id),$first->notice_key,'Initial refund identity');

$clock->instant=Carbon\CarbonImmutable::createFromTimestampUTC(strtotime($first->occurred_at.' UTC'))->addMonthsNoOverflow(13)->addSecond()->toDateTimeImmutable();
EventRetention::tick($clock->now()->getTimestamp());
same('cold:notice_accepted',DB::table(Audit::TABLE)->find($first->id)->kind,'Initial refund receipt is cold');

$initial=MoneyFacts::returnOf($op->fresh());MoneyFacts::retainLate($op,MoneyFacts::credit($initial['credit'],[array_key_first($initial['paid'])=>100],$clock->now()->format(DATE_ATOM)));
$queued=Mail::queued(DomainNotice::class)->count();
expect($reminders->remind($op->domain_id),'A later credit is notified after the initial refund receipt archives');
same($queued+1,Mail::queued(DomainNotice::class)->count(),'Exactly one later credit notice is queued');
$second=fixtureNoticeEvents($op->domain_id)->sole();
same(['notice_accepted',hash('sha256',$op->domain_id.':refund:'.$op->id.':0')],[$second->kind,$second->notice_key],'Later credit has its own accepted identity');
same(false,$reminders->remind($op->domain_id),'Later credit notice does not repeat');

$clock->instant=Carbon\CarbonImmutable::createFromTimestampUTC(strtotime($second->occurred_at.' UTC'))->addYearsNoOverflow(4)->toDateTimeImmutable();
for($pass=0;$pass<3;$pass++){EventRetention::tick($clock->now()->getTimestamp());}
same(0,fixtureNoticeEvents($op->domain_id)->count(),'Both refund receipts leave active storage');
same(2,DB::table(Audit::TABLE)->where('kind','expired')->whereNull('details')->whereIn('id',[$first->id,$second->id])->count(),'Both cold refund receipts expire');
foreach([$first,$second] as $receipt){expect(Audit::used($receipt->notice_key),'Each refund identity survives cold expiry');}
same(false,(new Reminders($clock,$bindings))->remind($op->domain_id),'Neither credit notice replays after cold expiry and restart');
same($queued+1,Mail::queued(DomainNotice::class)->count(),'Cold expiry queues no duplicate credit notices');
echo "Archived refund receipts allow later credit notices without replay after cold expiry.\n";
$nativeSuccessful=true;
