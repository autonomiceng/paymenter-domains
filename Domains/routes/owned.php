<?php
// Enom 444f31c routes; MIT, Copyright (c) 2026 Autonomic Engineering. Loaded by Installation/Runtime/Runtime.php.
use Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnerActionController as Action;
use Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedDnsController as Dns;
use Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnerAutoRenewController as Billing;
use App\Http\Middleware\MustVerfiyEmail;
use Illuminate\Support\Facades\Route;
use Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedDomainController as Owner;
// Byte-sensitive POST values are decoded inside their owned controller handlers.
Route::middleware(['web','auth',MustVerfiyEmail::class,'throttle:60,1,domains.owner'])->group(function():void {
    Route::post('/domains/{domain}/setup',[Action::class,'setup'])->whereNumber('domain')->name('domains.domains.setup-save')->block(10,10);
    Route::post('/domains/{domain}/account-contacts',[Action::class,'contacts'])->whereNumber('domain')->name('domains.domains.contacts-save')->block(10,10);
    Route::post('/domains/{domain}/transfer-code',[Action::class,'code'])->whereNumber('domain')->name('domains.domains.code-save')->block(10,10);
    foreach (['auto-renew'=>'save','keep'=>'keep','cancel-order'=>'cancel'] as $path=>$method) {
        Route::post('/domains/{domain}/'.$path,[Billing::class,$method])->whereNumber('domain')->name('domains.domains.'.$path)->block(10,10);
    }
    Route::post('/domains/{domain}/renew',[\Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnerRenewalController::class,'renew'])->whereNumber('domain')->name('domains.domains.renew')->block(10,10);
    Route::post('/domains/{domain}/manage/{action}',[Action::class,'manage'])->whereNumber('domain')->where('action',implode('|',Action::ACTIONS))->name('domains.domains.manage')->block(10,10);
    Route::post('/domains/{domain}/dns',[Dns::class,'save'])->whereNumber('domain')->name('domains.domains.dns-save')->block(10,10);
    Route::get('/domains/{domain}/dns',[Dns::class,'show'])->whereNumber('domain')->name('domains.domains.dns');
    Route::get('/domains',[Owner::class,'index'])->name('domains.domains.index');
    Route::get('/domains/help',[\Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnerHelpController::class,'show'])->name('domains.help');
    Route::get('/domains/{domain}',[Owner::class,'show'])->whereNumber('domain')->name('domains.domains.show');
    Route::get('/domains/{domain}/setup',[Owner::class,'setup'])->whereNumber('domain')->name('domains.domains.setup');
    Route::get('/domains/{domain}/transfer-code',[Owner::class,'code'])->whereNumber('domain')->name('domains.domains.code');
});
// Open pages read their status on their own limit, so status reads never use up the limit for owner forms.
Route::middleware(['web','auth',MustVerfiyEmail::class,'throttle:120,1,domains.status'])->group(function():void {
    Route::get('/domains/{domain}/order-status',[Owner::class,'orderStatus'])->whereNumber('domain')->name('domains.domains.order-status');
    Route::get('/domains/{domain}/management-status',[Owner::class,'status'])->whereNumber('domain')->name('domains.domains.management-status');
});
