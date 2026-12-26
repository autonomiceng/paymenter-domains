<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// A domain change that fails, or that its first registrar reads leave unconfirmed, puts one notice in the staff bell that links to
// the request. Later reads of the same request do not notify again, and staff who can't open requests get none.
$fixtureRegistrars=['enom'];
require __DIR__.'/Support/management.php';
require __DIR__.'/Support/staff-panel.php';
require __DIR__.'/Support/staff-alerts.php';
use App\Models\Notification as NativeNotification;
use Illuminate\Support\Facades\Cache;
use Paymenter\Extensions\Servers\Domains\Data\NameserverEvidence;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarCheck;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
staffPanel();staffAlertFixture();
$viewer=staffUser([Staff::VIEW]);$blind=staffUser(['admin.domains.dns.view']);
$link=static fn($op)=>route('filament.admin.resources.registrar-requests.view',['record'=>$op->id]);
$notices=static fn($user,string $title,$op)=>NativeNotification::where('user_id',$user->id)->where('title',$title)->where('url',$link($op))->get()->map(static fn($row)=>[$row->body,$row->url])->all();
$noRequestNotice=static function($op,string $case)use($viewer,$link):void {
    same([],NativeNotification::where('user_id',$viewer->id)->where('url',$link($op))
        ->whereIn('title',['Registrar request needs a check','Registrar request failed'])->pluck('title')->all(),$case.' sends no request-specific staff notice');
};
$alert=static fn($op)=>ObligationAlerts::review($op->fresh(),$op->domain->operations()->get(),$op->domain->fresh(),$clock->now()->getTimestamp());
$later=static function(string $wait)use($clock):void{$clock->instant=$clock->now()->modify($wait);Carbon\Carbon::setTestNow($clock->now());Carbon\CarbonImmutable::setTestNow($clock->now());Cache::flush();};
// An unconfirmed write is quiet while its first reads are still planned, then it is Under review.
[$d,$driver]=$holding(placeholderComFixtureName('request-alert-unknown-placeholder.com'));
$state->fault='SetRegLock';$op=$submit($d,$driver,'lock',['locked'=>false]);
same('uncertain',$management->run($op->id,$driver)->state,'Fixture: the lock change is unconfirmed after its read');$state->fault='';
foreach([1,2,3] as $read){$later('+16 minutes');$management->reconcile($op->id,$driver);}
same([[],ObligationAlerts::CLEAR],[$notices($viewer,'Registrar request needs a check',$op),$alert($op)],'Nobody is asked while a planned read is ahead');
$later('+45 minutes');same(ObligationAlerts::ACTIVE,$alert($op),'A planned read that did not run needs staff');
same('uncertain',$management->reconcile($op->id,$driver)->state,'Fixture: the last early read still cannot confirm it');
same([['Transfer lock for '.$d->domain.' is under review.',$link($op)]],$notices($viewer,'Registrar request needs a check',$op),'Staff get one notice that links to the request');
same(ObligationAlerts::ACTIVE,$alert($op),'The domain has an open alert from the same moment');
same([],$notices($blind,'Registrar request needs a check',$op),'Staff who cannot open requests get no notice');
$later('+2 hours');
same('uncertain',$management->reconcile($op->id,$driver)->state,'Fixture: a later read still cannot confirm it');
same(1,count($notices($viewer,'Registrar request needs a check',$op)),'A later read of the same request does not notify again');
// An accepted registration waiting for order proof stays quiet. One whose reply was lost needs staff at once.
[$taken]=$prepare(placeholderComFixtureName('request-alert-taken-placeholder.com'),'accepted',
    NameserverEvidence::observed(['ns1.example.com','ns2.example.com'],'enom_getdns',$clock->now()));
$observation->fault='history-zero';
$reconcile->run($taken->id);
[$lost]=$prepare(placeholderComFixtureName('request-alert-lost-placeholder.com'),'null');
same(ObligationAlerts::ACTIVE,$alert($lost),'A lost reply needs staff at once');
RegistrarCheck::resumed($lost,$clock->now()->getTimestamp());
same([ObligationAlerts::CLEAR,ObligationAlerts::ACTIVE],[$alert($taken),$alert($lost)],'A planned read quiets only the accepted registration');
$nativeSuccessful=true;echo "Staff request alert passed.\n";
