<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementProgress;
// Native management completion and customer Blade share durable operation evidence.
require __DIR__.'/Support/management.php';

[$d,$driver]=$holding(placeholderComFixtureName('customer-deferred-placeholder.com'));
$op=$submit($d,$driver,'nameservers',['nameservers'=>['ns1.example.net','ns2.example.net']]);
Carbon\Carbon::setTestNow($clock->now()->modify('+45 seconds'));
expect(!ManagementProgress::for($d->fresh())['nameservers']['slow'],'A new request without deferrals has a grace period');
Carbon\Carbon::setTestNow($clock->now()->modify('+120 seconds'));
expect(ManagementProgress::for($d->fresh())['nameservers']['slow'],'Without deferrals the grace period starts at creation');
// An old request gets a fresh grace period after its latest unsent deferral.
$deferred=$clock->now()->modify('+10 minutes');
fixtureManagementDeferrals($op,[$clock->now(),$deferred]);$op->update(['safe_code'=>'management_deferred']);
Carbon\Carbon::setTestNow($deferred->modify('+45 seconds'));
$row=ManagementProgress::for($d->fresh())['nameservers'];
expect($row['pending']&&!$row['slow']&&!str_contains($row['text'],'longer'),'Latest deferral grants a fresh grace period despite the old creation time');
Carbon\Carbon::setTestNow($deferred->modify('+120 seconds'));
$row=ManagementProgress::for($d->fresh())['nameservers'];
expect($row['slow']&&str_contains($row['text'],'longer'),'A queued deferral taking 120 seconds warns the customer');
// The worker reclaims the deferred change; while its new claim is live the customer still sees the long wait.
$clock->instant=$deferred->modify('+3 minutes');Carbon\Carbon::setTestNow($clock->now());$seen=null;
$state->during=static function()use($d,$op,$clock,&$seen):void{$facts=$op->fresh()->managementAttempt()?->facts;
    $seen=[$facts?->claiming($clock->now()),ManagementProgress::for($d->fresh())['nameservers']['slow']??null];};
$management->run($op->id,$driver);
same([true,true],$seen,'Reclaiming a deferred change cannot hide a long wait');
$nativeSuccessful=true; echo "Customer deferred progress passed.\n";
