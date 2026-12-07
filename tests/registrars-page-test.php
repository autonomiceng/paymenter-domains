<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use App\Models\Server;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarSetup;
use Paymenter\Extensions\Servers\Domains\Admin\Support\RegistrarFacts;

$registrarsPart='list';require __DIR__.'/Support/registrar-pages.php';
$nativeSuccessful=false;
// Failed balance reads remain visible with otherwise matched account credentials.
$server=Server::findOrFail($enom->server_id);fixtureBalance((int)$server->id,['last_error_code'=>'read_failed']);
expect($bindings->configurationAvailable((int)$server->id),'Saved credentials still match');
$cause=RegistrarFacts::balance($enom)['cause'];
$note=static function()use($staff,$server):string {
    $page=Livewire::actingAs($staff)->test(RegistrarSetup::class)->assertSuccessful();
    return (string)$page->instance()->getTable()->getColumn('note')->record($server)->getState();
};
$shown=$note();
expect($cause!==null&&str_contains($shown,$cause),'Failed balance check names its recovery step');
// When the saved settings themselves cannot load, the balance cause already explains that failure.
$server->settings()->where('key','domains_credentials')->delete();
expect(!$bindings->configurationAvailable((int)$server->id),'Missing saved credentials make the configuration unavailable');
$cause=RegistrarFacts::balance($enom)['cause'];$shown=$note();
expect($cause!==null&&str_contains($shown,$cause),'A balance configuration failure keeps its recovery step without repeating the status reason');
$nativeSuccessful=true;
