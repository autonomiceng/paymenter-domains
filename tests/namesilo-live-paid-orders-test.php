<?php
// What happens to a paid Live order when our database, this server's address or the account's key fails it.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;
require __DIR__.'/native-app.php';
require __DIR__.'/Support/namesilo-live.php';
use Paymenter\Extensions\Servers\Domains\Catalogue\{Context, Query as OfferQuery};
use Paymenter\Extensions\Servers\Domains\Catalogue\Feed\OfferPorts;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestOffers;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, AccountReadBudget, RegistrarBalances};
use Paymenter\Extensions\Servers\Domains\Data\Environment;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\LoginRefused;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestHoldReasons;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
$turnOn();$catalogue=$publishPrices();
// The daily balance read opens the account's call record, where a refused address or key is saved.
(new RegistrarBalances($bindings,$clock,new AccountReadBudget($clock)))->daily($account);
DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>true]);

// Staff should be directed to the site switch before retrying a paid registration.
$restore = nativeFixtureCheckpoint();
$registrationId = $orders['register']['allowed'];
$before = count($GLOBALS['liveCalls']);
try {
    config(['domains.namesilo_live.management' => false]);
    (new \Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork($clock, $ports))->operation($registrationId);
    $held = Operation::findOrFail($registrationId);
    same(['held', 'write_disabled'], [$held->state, $held->safe_code], 'Worker saves a no-send hold');
    expect(RequestOffers::relevant('release', $held), 'Staff can otherwise release this held purchase');
    expect(RequestHoldReasons::releaseBlocked($held) !== null, 'Release is blocked until Live Management is on');
    config(['domains.namesilo_live.management' => true]);
    same(null, RequestHoldReasons::releaseBlocked($held->fresh()), 'Restoring Live Management removes that block');
    same($before, count($GLOBALS['liveCalls']), 'The hold and guidance made no registrar requests');
} finally {
    config(['domains.namesilo_live.management' => true]);
    $restore();
}

// A failed query is our own database, never an answer about the account or its contact: the paid order stays unsent with no hold, and the next worker buys it.
$GLOBALS['liveProfileReply']=$profileReply;$broken=null;$restore=nativeRegistrarCheckpoint($clock,$registration);
DB::connection()->beforeExecuting(static function(string $sql)use(&$broken):void {
    if($broken===null||$broken[1]!==null&&!in_array($broken[1],$GLOBALS['liveCalls'],true)||array_diff($broken[0],array_map(
        static fn(array $frame):string=>basename($frame['file']??'','.php'),debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS)))!==[]){return;}
    $broken=null;throw new \Illuminate\Database\QueryException('sqlite',$sql,[],new \PDOException('Synthetic lock timeout'));
});
$forward=static function(int $seconds)use($clock):void {$clock->instant=$clock->now()->modify('+'.$seconds.' seconds');
    \Carbon\Carbon::setTestNow($clock->instant);\Carbon\CarbonImmutable::setTestNow($clock->instant);};
foreach(['register receipt'=>[['LiveActivation','WriteAcceptance'],null],'register contact send'=>[['ProfileContactOperations','AdmittedTransport'],null],
    'register contact read'=>[['ProfileContactOperations','AdmittedTransport'],'contactAdd'],'transfer switch'=>[['NameSiloFeatureSettings','AdmittedTransport'],null],
    'transfer contact send'=>[['ProfileContactOperations','AdmittedTransport'],null]] as $case=>$fault){
    [$action]=explode(' ',$case);$op=Operation::findOrFail($orders[$action]['allowed']);
    DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>true]);
    $op->update(['payload'=>[...$op->payload,'nameservers'=>['ns1.provider.example','ns2.provider.example'],'privacy'=>false]]);
    $forward(60);$GLOBALS['liveCalls']=[];$broken=$fault;$thrown=null;
    $run=static fn()=>(new \Paymenter\Extensions\Servers\Domains\Jobs\RunOperation($op->id))->handle(app(\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork::class));
    $sent=static fn(string $command):int=>count(array_keys($GLOBALS['liveCalls'],$command,true));
    try{$run();}catch(\Throwable $error){$thrown=$error::class;}
    $op->refresh();same([\Illuminate\Database\QueryException::class,null,false,null,0],[$thrown,$broken,$op->state==='held',$op->safe_code,$sent($action.'Domain')],
        'A database error at the '.$case.' leaves the paid order unsent and unheld');
    $forward(361);$run();same([1,1],[$sent('contactAdd'),$sent($action.'Domain')],'The next worker adds one contact and buys once');
    $restore();
}

// NameSilo refuses this server's address on a write. The pause starts and names the address.
$op=Operation::findOrFail($orders['register']['allowed']);DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>true]);
$op->update(['payload'=>[...$op->payload,'nameservers'=>['ns1.provider.example','ns2.provider.example'],'privacy'=>false]]);
$GLOBALS['liveCalls']=[];$GLOBALS['liveRefused']=113;
for($i=0;$i<2;$i++){$forward(361);(new \Paymenter\Extensions\Servers\Domains\Jobs\RunOperation($op->id))->handle(app(\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork::class));}
same([['contactAdd'],LoginRefused::ADDRESS.' 192.0.2.10'],[$GLOBALS['liveCalls'],AccountReadBudget::loginRefused($server->id)],'A refused write pauses the account after one call');
$GLOBALS['liveRefused']=null;$restore();
// A refused key stops a paid registration and a paid renewal. A new key for the account sends each once, after staff turn requests on again.
$run=static function(string $name)use(&$waiting,$forward):void {$forward(361);(new \Paymenter\Extensions\Servers\Domains\Jobs\RunOperation($waiting[$name]))->handle(app(\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork::class));};
$expires=null;$ordered=null;
$GLOBALS['liveReplies']=[
    'getDomainInfo'=>static function()use($clock,$registration,&$expires):array {return ['created'=>$clock->now()->format('Y-m-d'),'expires'=>$expires,'status'=>'Active','locked'=>'Yes','private'=>'No','auto_renew'=>'No',
        'nameservers'=>[['nameserver'=>'ns1.provider.example','position'=>1],['nameserver'=>'ns2.provider.example','position'=>2]],
        'contact_ids'=>array_fill_keys(['billing','technical','registrant','administrative'],(string)$registration->id)];},
    'listOrders'=>static function()use(&$ordered):array {return ['order'=>[['order_number'=>'901','order_date'=>$ordered[0]]]];},
    'orderDetails'=>static function()use(&$ordered):array {return ['order_number'=>'901','order_date'=>$ordered[0],'total'=>'6.00','order_details'=>[['description'=>$ordered[1].' - registration','years_qty'=>'1','status'=>'Processed','subtotal'=>'6.00']]];},
];
foreach(['allowed','lost'] as $scenario){$op=Operation::findOrFail($orders['register'][$scenario]);$op->update(['payload'=>[...$op->payload,'nameservers'=>['ns1.provider.example','ns2.provider.example'],'privacy'=>false]]);}
DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>true]);
\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\HistoryAcceptances::save(new \Paymenter\Extensions\Servers\Domains\Registrars\Contract\HistoryAcceptance($binding,'UTC',60,86400,'namesilo_registration_v1'));
require_once __DIR__.'/Support/staff-panel.php';
$review=static function()use($server):\Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview {
    $class=\Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview::class;$actor=staffUser(['admin.domains.view','admin.domains.manage-policy',$class::permission('configure')]);
    return new $class($actor->id,$server->id,null,'configure',$class::ticket($actor->id,$server->id,null,'configure',$class::stamp($server->id,null)),'Replace the refused key');
};
$waiting=['first'=>$orders['register']['allowed'],'registration'=>$orders['register']['lost']];
$GLOBALS['liveCalls']=[];$run('first');$op=Operation::findOrFail($waiting['first']);$held=$op->domain;
$expires=$clock->now()->modify('+1 year')->format('Y-m-d');$ordered=[$clock->now()->modify('+1 second')->format('Y-m-d H:i:s'),$held->domain];
$run('first');same('succeeded',$op->fresh()->state,'The Live domain to renew is registered');
fixtureRules($server, ['scheduled_invoices'=>true, 'early_renewal'=>true]);
$bill=(new \Paymenter\Extensions\Servers\Domains\Renewal\Cycle\DomainBilling($bindings,app(\Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard::class),$clock,catalogue:$GLOBALS['caps']??null))->invoice($held->id,$user);
$waiting['renewal']=Operation::where('invoice_id',$bill->id)->sole()->id;\App\Helpers\ExtensionHelper::addPayment($bill->id,null,$bill->fresh()->total);
$GLOBALS['liveCalls']=[];$GLOBALS['liveRefused']=110;$run('renewal');$run('registration');
same(1,count($GLOBALS['liveCalls']),'After one refused read nothing more is sent');
$GLOBALS['liveRefused']=null;$GLOBALS['liveExpectedKey']='placeholder-repaired-key';$GLOBALS['liveCalls']=[];
$repair=new RegistrarRegistry;$repair->register('namesilo',['api_key'],new AccountVerifier,static fn()=>throw new \LogicException('Saving a key reads no domain'),
    authenticator:new class implements \Paymenter\Extensions\Servers\Domains\Contracts\CredentialAuthenticator {public function authenticate(Environment $environment,#[\SensitiveParameter] array $credentials): void {}});
$newKey=static function(string $key)use($repair,$server,$review):string {
    try{(new AccountBindings($repair))->configure($server->id,'namesilo',Environment::Live,['api_key'=>$key],$review());return 'saved';}catch(\DomainException $e){return $e->getMessage();}
};
// A new key is checked with one read of the newest verified domain the account holds. No answer and a key for another account save nothing.
$old=$bindings->credentialRevision($binding);
$GLOBALS['liveFail']=true;same([AccountBindings::KEY_UNANSWERED,$old],[$newKey('placeholder-repaired-key'),$bindings->credentialRevision($binding)],'No answer saves nothing');unset($GLOBALS['liveFail']);
$GLOBALS['liveRefused']=200;same([AccountBindings::KEY_ELSEWHERE,$old],[$newKey('placeholder-repaired-key'),$bindings->credentialRevision($binding)],'A key for another account is refused and the old key stays');$GLOBALS['liveRefused']=null;
foreach([AccountBindings::KEY_ELSEWHERE,AccountBindings::KEY_UNANSWERED] as $said){same($said,\Paymenter\Extensions\Servers\Domains\Admin\Actions\SettingsActions::refusal(new \DomainException($said),'configure'),'Staff read the key refusal as it is written');}
$title=static fn(string $said)=>\Paymenter\Extensions\Servers\Domains\Admin\Actions\SettingsActions::refused(new \DomainException($said),'configure',[],0,null)->getTitle();
same([true,true],[$title(AccountBindings::KEY_ELSEWHERE)===$title(AccountBindings::KEY_UNANSWERED),$title(AccountBindings::KEY_UNANSWERED)!==$title('Another refusal.')],'A refused key has one title of its own');
same(['getDomainInfo','getDomainInfo'],$GLOBALS['liveCalls'],'Each check is one read');
// With nothing held yet the key is saved unread, and the approval keeps naming the old key.
$synced=$held->fresh()->last_synced_at;DB::table('domains_domains')->where('id',$held->id)->update(['last_synced_at'=>null]);$GLOBALS['liveCalls']=[];
same(['saved',[]],[$newKey('placeholder-repaired-key'),$GLOBALS['liveCalls']],'A first key has no domain to read');
DB::table('domains_domains')->where('id',$held->id)->update(['last_synced_at'=>$synced]);
// So both paid requests wait until staff turn requests on again with the real switch.
$sent=static function():array {$count=array_count_values($GLOBALS['liveCalls']);return [$count['registerDomain']??0,$count['renewDomain']??0];};
for($i=0;$i<2;$i++){$run('registration');$run('renewal');}
same([[0,0],false],[$sent(),$account->fresh()->processing_enabled],'A new key sends nothing while requests read off');
// What staff see to before turning on: the worker has run and prices are synced.
\Paymenter\Extensions\Servers\Domains\Operations\FairDueScan::save('operation',0,['finished_at'=>$clock->now()->getTimestamp()]);
$revision=$catalogue->readOffers(new OfferQuery($binding,['com'],'register'),Context::Staff)[0]->revision;
foreach((new OfferPorts($bindings,$clock))->feed($binding)->prices($context()) as $row){$revision=$catalogue->apply($row,$revision);}
$workers=['cache.default'=>'database','cache.stores.database.driver'=>'database','session.driver'=>'database','queue.default'=>'database',
    'queue.connections.database.driver'=>'database','queue.connections.database.retry_after'=>900];$before=array_map(config(...),array_combine(array_keys($workers),array_keys($workers)));config($workers);
$actor=staffUser(array_keys(\Paymenter\Extensions\Servers\Domains\Staff\Access\Staff::permissions()));$class=\Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview::class;
(new \Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites($bindings,true))->run(new $class($actor->id,$server->id,null,'processing',
    $class::ticket($actor->id,$server->id,null,'processing',$class::stamp($server->id,null)),'Turn requests on again'),['enabled'=>true,'confirmed'=>true],$clock->now());
config($before);
for($i=0;$i<4;$i++){$run('registration');$run('renewal');}
same([1,1],$sent(),'Off and on again sends the paid registration and renewal once each: '.json_encode([$GLOBALS['liveCalls'],Operation::whereIn('id',$waiting)->get(['state','safe_code'])]));
$approvedLogin=$bindings->credentialRevision($binding);
// A key that holds the newest domain keeps requests on: the approval follows it and staff approve nothing again.
$GLOBALS['liveExpectedKey']='placeholder-held-key';$GLOBALS['liveCalls']=[];
same(['saved',['getDomainInfo'],true],[$newKey('placeholder-held-key'),$GLOBALS['liveCalls'],$account->fresh()->processing_enabled],'A key that holds the newest domain keeps requests on after one read');
// A domain a sync reported missing proves nothing about a key: it may sit in the key’s own account now. With no other
// domain to read, the key is saved unread and requests read off until staff turn them on again.
\Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords::failPrimary($held->fresh(),$clock->now(),'domain_not_in_account');
expect(\Paymenter\Extensions\Servers\Domains\Holding\Retention\DepartureChecks::suspected($held->fresh()),'The sync’s missing report opens the departure review');
$GLOBALS['liveExpectedKey']='placeholder-moved-key';$GLOBALS['liveCalls']=[];
same(['saved',[],false],[$newKey('placeholder-moved-key'),$GLOBALS['liveCalls'],$account->fresh()->processing_enabled],'A domain reported missing never carries the approval to a new key');
// History keeps which login was approved, and a later key change doesn't rewrite it.
$approval=collect(\Paymenter\Extensions\Servers\Domains\Audit\Audit::recent($server->id,'staff_settings'))->last(static fn(array $e):bool=>($e['reason']??null)==='Turn requests on again'&&($e['phase']??null)==='completed');
same([$approvedLogin,true],[$approval['after']['live_activation']['login']??null,$approvedLogin!==$bindings->credentialRevision($binding)],'The approval’s History entry names the login that was approved after the key changes');
$GLOBALS['liveExpectedKey']='placeholder-live-key';unset($GLOBALS['liveReplies']);$restore();

echo "Paid NameSilo Live orders are sent once after a failed query, a refused address and a new key.\n";
$nativeSuccessful=true;
