<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// The registry blocks transfers out for 60 days, so Transfer lock and Auth code say when transfers open.
require __DIR__.'/Support/management.php';
// A real registration completed at the fixture clock, with Transfer lock and Auth code both offered.
[$d,$driver,$registration]=$holding(placeholderComFixtureName('transfer-window-placeholder.com'));
require __DIR__.'/Support/owner-pages.php';
app('router')->getRoutes()->refreshNameLookups();
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
$now=new DateTimeImmutable('2026-11-10T07:00:00+00:00');
$op=static fn(string $action,string $state,?string $at)=>(new Operation)->forceFill(['action'=>$action,'state'=>$state,'completed_at'=>$at]);
$line=OwnedDomains::transferOutFrom($op('register','succeeded','2026-11-10T06:52:00+00:00'),$now);
expect(str_contains((string)$line,'Jan 9, 2027'),'A new registration says when transfers out open');
expect(str_contains((string)OwnedDomains::transferOutFrom($op('transfer','succeeded','2026-10-11T00:00:00+00:00'),$now),'Dec 10, 2026'),'A transfer in counts from its completion');
same(null,OwnedDomains::transferOutFrom($op('register','succeeded','2026-09-01T00:00:00+00:00'),$now),'Past the 60 days there is no line');
same(null,OwnedDomains::transferOutFrom($op('register','queued',null),$now),'An unfinished registration has no date yet');
same(null,OwnedDomains::transferOutFrom(null,$now),'A domain we did not register or transfer has no line');
// The owner page offers both transfer controls.
same('2026-10-18T12:00:00+00:00',$registration->fresh()->completed_at?->format(DATE_ATOM),'Fixture: the registration completed at the fixture clock');
$page=$owners->present($d->fresh());
same([true,true],[isset($page->management['lock']),isset($page->management['auth_code_email'])],'Transfer lock and auth-code email actions remain available');
// Redemption promises no transfer date: the domain can only be restored.
$date=static fn()=>array_column($owners->present($d->fresh())->management,'transferFrom');$before=$d->fresh()->getRawOriginal('observation');
expect($date()!==[],'A new domain names the day it can leave');
$inRedemption($d->fresh());$at=$clock->instant;$clock->instant=$d->fresh()->provider_expires_at->addDays(38)->toDateTimeImmutable();
$registration->fresh()->forceFill(['completed_at'=>$clock->instant->modify('-10 days')])->saveQuietly();
same([true,[]],[$owners->present($d->fresh())->redemption,$date()],'Redemption names none');
Illuminate\Support\Facades\DB::table('domains_domains')->where('id',$d->id)->update(['observation'=>$before]);$clock->instant=$at;
$registration->fresh()->forceFill(['completed_at'=>$at])->saveQuietly();
// After an emailed code the row says when it can be emailed again, then offers it again.
$email=$submit($d->fresh(),$driver,'auth_code_email');
same('succeeded',$management->run($email->id,$driver)->state,'Fixture: the registrar accepted the email');
$again=$email->fresh()->created_at->toDateTimeImmutable()->modify('+10 minutes');
app('view')->share('keys',array_fill_keys(\Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnerActionController::ACTIONS,str_repeat('a',64)));
app('view')->share('errors',new Illuminate\Support\ViewErrorBag);
$row=static fn()=>[storefrontDom(view('domains::management.owner-management',['domain'=>$owners->present($d->fresh()),'caps'=>['auth_code_email']])->render()),'//li[@id="auth_code_email"]'];
[$dom,$at]=$row();
same($again->getTimestamp(),strtotime($dom->query($at.'//time')->item(0)?->getAttribute('datetime')??''),'The row gives the time of the next email in the viewer\'s zone');
Carbon\Carbon::setTestNow($again->modify('+1 second'));Carbon\CarbonImmutable::setTestNow($again->modify('+1 second'));
[$dom,$at]=$row();
same(0,$dom->query($at.'//time')->length,'The time leaves once the wait is over');
$nativeSuccessful=true;echo "Transfer-out window passed.\n";
