<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/current-catalogue.php';
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\RegistrarFacts;
use Paymenter\Extensions\Servers\Domains\Domains;
use Paymenter\Extensions\Servers\Domains\Models\Account;

$account=Account::orderBy('server_id')->firstOrFail();
DB::table('domains_prices')->where('server_id',$account->server_id)->update(['observed_at'=>'2026-11-01 00:00:00']);
DB::table('domains_accounts')->where('server_id',$account->server_id)->update(['offer_feed_succeeded_at'=>1793577600]);
same(1793577600,RegistrarFacts::lastSync($account->server_id),'Completed active feed replaces retired fill timestamp');
$other=$bindings->configure(App\Models\Server::withoutEvents(static fn()=>App\Models\Server::create(['name'=>'Synthetic other','type'=>'server','extension'=>'Domains','enabled'=>true]))->id,'enom',Paymenter\Extensions\Servers\Domains\Data\Environment::Test,['token'=>'account-feed-other']);
DB::table('domains_accounts')->where('server_id',$other->serverId)->update(['offer_feed_succeeded_at'=>1893456000]);
DB::table('domains_accounts')->where('server_id',$account->server_id)->update(['offer_feed_succeeded_at'=>null]);
same(1793491200,RegistrarFacts::lastSync($account->server_id),'Another account feed cannot age current account prices');
$nativeSuccessful=true;
