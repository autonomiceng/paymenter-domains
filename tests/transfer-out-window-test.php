<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// The registry blocks transfers out for 60 days, so the Transfer lock dialog says when transfers open, and the row does once the lock is off.
require __DIR__.'/Support/management.php';
// A real registration completed at the fixture clock, with Transfer lock and Auth code both offered.
[$d,$driver,$registration]=$holding(placeholderComFixtureName('transfer-window-placeholder.com'));
require __DIR__.'/Support/owner-pages.php';
app('router')->getRoutes()->refreshNameLookups();
use Paymenter\Extensions\Servers\Domains\Presentation\StaffTime;
// The owner page offers both transfer controls.
same('2026-10-18T12:00:00+00:00',$registration->fresh()->completed_at?->format(DATE_ATOM),'Fixture: the registration completed at the fixture clock');
$page=$owners->present($d->fresh());
same([true,true],[isset($page->management['lock']),isset($page->management['auth_code_email'])],'Transfer lock and auth-code email actions remain available');
// The day the lock dialog gets, as the page gives it: 60 days after the registration completed, and none after that.
$date=static fn()=>array_column($owners->present($d->fresh())->management,'transferOutDate');$before=$d->fresh()->getRawOriginal('observation');
$completed=static function(DateTimeImmutable $at)use($registration):void{$registration->fresh()->forceFill(['completed_at'=>$at])->saveQuietly();};
$day=static fn(string $from)=>[StaffTime::day($clock->now()->modify($from))];
same($day('+60 days'),$date(),'A new registration gives the day transfers out open');
$completed($clock->now()->modify('-30 days'));same($day('+30 days'),$date(),'The 60 days count from the completion');
$completed($clock->now()->modify('-61 days'));same([],$date(),'Past the 60 days there is no date');
$completed($clock->now());
// Redemption promises no transfer date: the domain can only be restored.
$inRedemption($d->fresh());$at=$clock->instant;$clock->instant=$d->fresh()->provider_expires_at->addDays(38)->toDateTimeImmutable();
$registration->fresh()->forceFill(['completed_at'=>$clock->instant->modify('-10 days')])->saveQuietly();
same([true,[]],[$owners->present($d->fresh())->redemption,$date()],'Redemption names none');
Illuminate\Support\Facades\DB::table('domains_domains')->where('id',$d->id)->update(['observation'=>$before]);$clock->instant=$at;
$registration->fresh()->forceFill(['completed_at'=>$at])->saveQuietly();
app('view')->share('keys',array_fill_keys(\Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnerActionController::ACTIONS,str_repeat('a',64)));
app('view')->share('errors',new Illuminate\Support\ViewErrorBag);
// With the lock on, the dialog says the day and the row does not. Once it is off no dialog opens, so the row says it.
$lockRow=static fn()=>storefrontDom(view('domains::management.owner-management',['domain'=>$owners->present($d->fresh()),'caps'=>['lock']])->render())->query('//li[@id="lock"]//*[contains(@class,"domains-row__v")]')->item(0)->textContent;
$turn=static function(bool $locked)use($submit,$management,$d,$driver):void{same('succeeded',$management->run($submit($d->fresh(),$driver,'lock',['locked'=>$locked])->id,$driver)->state,'Fixture: the registrar confirmed the lock');Illuminate\Support\Facades\Cache::flush();};
$turn(true);same(false,str_contains($lockRow(),$day('+60 days')[0]),'A locked domain keeps the day in its dialog');
$turn(false);same(true,str_contains($lockRow(),$day('+60 days')[0]),'An unlocked domain reads the day on its row');
$completed($clock->now()->modify('-61 days'));same(false,str_contains($lockRow(),$day('-1 day')[0]),'Past the 60 days the row has no day');
$completed($clock->now());
// After an emailed code the row says when it can be emailed again, then offers it again.
$email=$submit($d->fresh(),$driver,'auth_code_email');
same('succeeded',$management->run($email->id,$driver)->state,'Fixture: the registrar accepted the email');
$again=$email->fresh()->created_at->toDateTimeImmutable()->modify('+10 minutes');
$row=static fn()=>[storefrontDom(view('domains::management.owner-management',['domain'=>$owners->present($d->fresh()),'caps'=>['auth_code_email']])->render()),'//li[@id="auth_code_email"]'];
[$dom,$at]=$row();
same($again->getTimestamp(),strtotime($dom->query($at.'//time')->item(0)?->getAttribute('datetime')??''),'The row gives the time of the next email in the viewer\'s zone');
Carbon\Carbon::setTestNow($again->modify('+1 second'));Carbon\CarbonImmutable::setTestNow($again->modify('+1 second'));
[$dom,$at]=$row();
same(0,$dom->query($at.'//time')->length,'The time leaves once the wait is over');
$nativeSuccessful=true;echo "Transfer-out window passed.\n";
