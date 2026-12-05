<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/reminders.php';
use Illuminate\Support\Facades\{DB,Mail};
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Paymenter\Extensions\Servers\Domains\Holding\Retention\EventRetention;
[$d,$invoice,$op]=$make(placeholderComFixtureName('retention-reminder-placeholder.com'));$enable();
expect($reminders->remind((int)$d->id),'Existing fixture produces an accepted reminder');
$receipt=fixtureNoticeEvents()->sole();same('notice_accepted',$receipt->kind,'Actual native queue acceptance');
$money=DB::table('domains_operations')->orderBy('id')->get()->toJson();
$at=Carbon\CarbonImmutable::createFromTimestampUTC(strtotime($receipt->occurred_at.' UTC'))->addMonthsNoOverflow(13)->getTimestamp()+1;
EventRetention::tick($at);
same('cold:notice_accepted',DB::table(Audit::TABLE)->find($receipt->id)->kind,'Closed reminder receipt leaves active history after thirteen months');
expect(!$reminders->remind((int)$d->id),'Same reminder cannot be queued again after its receipt archives');
$uncertain=DB::transaction(fn()=>Audit::append((int)$d->id,'notice_open',Audit::details($receipt),str_repeat('f',64),'domain',(int)$d->user_id));
for($pass=0;$pass<3;$pass++){EventRetention::tick($at+8*366*86400);}
same('notice_open',DB::table(Audit::TABLE)->find($uncertain)->kind,'Uncertain reminder stays active beyond three and seven year boundaries');
same('expired',DB::table(Audit::TABLE)->find($receipt->id)->kind,'Closed notice becomes a replay remnant');
expect(!$reminders->remind((int)$d->id),'Purging cold history still cannot replay the reminder');
same($money,DB::table('domains_operations')->orderBy('id')->get()->toJson(),'Financial operations stay byte-for-byte intact');
echo "Reminder receipts archive and expire without reopening delivery or deleting uncertain and financial evidence.\n";
$nativeSuccessful=true;
