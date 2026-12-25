<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
$registrarsPart='account';require __DIR__.'/Support/registrar-pages.php';
$nativeSuccessful=false;
// The retired DNS switch of the account page opens nothing.
\Livewire\Livewire::withQueryParams(['switch'=>'template'])->actingAs($admin)->test(\Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount::class,['account'=>$enom->server_id])->assertSet('switch',null);
$nativeSuccessful=true;
