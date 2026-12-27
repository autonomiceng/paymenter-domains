<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use Illuminate\Support\Facades\Auth;
use function Paymenter\Extensions\Servers\Domains\Registrars\Enom\resetWire;
$renewalGroup='race';
$renewalCases=['race', 'issuance'];
require __DIR__.'/enom-renewal-holders.php';
fixtureRules($server, ['early_renewal'=>true]);
require __DIR__.'/enom-renewal-execution-fixture.php';
Auth::setUser($staff);$count=count($GLOBALS['enomWire']['forms']);same(['Registrar requests'=>true,'New sales'=>true],panelSwitches(\Livewire\Livewire::test(Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount::class,['account'=>$server->id])->html()),'The account page has two switches, both on');same($count,count($GLOBALS['enomWire']['forms']),'Staff page makes zero provider calls');
$continued=json_decode(file_get_contents($receipt.'.renewal'),true,512,JSON_THROW_ON_ERROR);$continued['race_operation']=$ops['race']->id;$continued['issuance_domain']=$holders['issuance']->id;$continued['user']=$user->id;$continued['money']=$money();file_put_contents($receipt.'.renewal',json_encode($continued,JSON_THROW_ON_ERROR));
file_put_contents($receipt,json_encode(retained(),JSON_THROW_ON_ERROR));$nativeSuccessful=true;

$nativeSuccessful=true;
echo "Installed renewal race passed.\n";
