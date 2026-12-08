<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
use App\Models\Gateway;
use Illuminate\Support\Facades\{DB,Log};
use Paymenter\Extensions\Servers\Domains\Services\Installation;
use Paymenter\Extensions\Servers\Domains\Money\Returns\DisputeRecoveries;

class UnreadDisputeGateway extends \App\Classes\Extension\Gateway { public function pay(\App\Models\Invoice $invoice,$total){return '';} }
class_alias(UnreadDisputeGateway::class,'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');
(new Installation)->install();
$warnings=0;Log::listen(static function($event)use(&$warnings):void{if($event->level==='warning'){$warnings++;}});
$recovery=new DisputeRecoveries(new \Paymenter\Extensions\Servers\Domains\Data\SystemClock);
$recovery->sweep();same(0,$warnings,'No AE means no dispute read or warning');
Gateway::create(['extension'=>'AeStripe','name'=>'Synthetic Stripe','type'=>'gateway','enabled'=>true]);
$recovery->sweep();$recovery->sweep();
same(0,DB::table('domains_obligation_alerts')->count(),'An unreadable sweep opens no hold or retry record');
same(0,DB::table('domains_runtime_turns')->where('producer','dispute_scan')->count(),'An unreadable sweep never advances its cursor');
same(1,$warnings,'Two unreadable sweeps write one throttled warning');
$nativeSuccessful=true;echo "Unread lost dispute checks passed.\n";
