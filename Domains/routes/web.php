<?php
// Adapted from Enom 444f31c routes/web.php; MIT, Copyright (c) 2026 Autonomic Engineering.
use Illuminate\Support\Facades\Route;
use Paymenter\Extensions\Servers\Domains\Admin\Support\StaffStyles;
use Paymenter\Extensions\Servers\Domains\Http\Controllers\StorefrontController as Storefront;
Route::get('/domains/assets/staff-{version}.css', [StaffStyles::class, 'asset'])
    ->where('version', '[a-f0-9]{64}')->name('domains.assets.staff');
// Runtime owns registration and the singleton native admission hooks.
Route::middleware(['web','auth'])->group(function():void {
    Route::get('/domains/cart/{item}/edit',[\Paymenter\Extensions\Servers\Domains\Http\Controllers\CartEditController::class,'edit'])->whereNumber('item')->name('domains.cart.edit');
    Route::post('/domains/cart/{item}/edit',[\Paymenter\Extensions\Servers\Domains\Http\Controllers\CartEditController::class,'update'])->whereNumber('item')->name('domains.cart.update')->block(10,10);
});
Route::middleware('web')->group(function (): void {
    Route::get('/domains/register', [Storefront::class, 'search'])->name('domains.domains.search');
    Route::get('/domains/transfer',[\Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedTransferController::class,'show'])->name('domains.domains.transfer');
    Route::get('/domains/search', [Storefront::class, 'searchAlias'])->name('domains.domains.search.alias');
    Route::get('/domains/pricing', [Storefront::class, 'pricing'])->name('domains.domains.pricing');
    // The session lock outlasts the search's read deadline, plus the typed name's transfer read and rendering.
    Route::post('/domains/check', [Storefront::class, 'check'])->name('domains.domains.check')->block(\Paymenter\Extensions\Servers\Domains\Storefront\Storefront::SEARCH_SECONDS + 10, 10);
    Route::post('/domains/order', [Storefront::class, 'order'])->name('domains.domains.order')->block(10, 10);
    Route::post('/domains/remove', [Storefront::class, 'remove'])->name('domains.domains.remove')->block(10, 10);
});
