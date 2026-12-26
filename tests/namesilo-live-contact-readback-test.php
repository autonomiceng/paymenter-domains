<?php
// Nightly: a database failure while reading the new contact back leaves the paid order to the next worker.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;
require __DIR__.'/native-app.php';
require __DIR__.'/Support/namesilo-live.php';
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountReadBudget, RegistrarBalances};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
$turnOn();$publishPrices();
// The daily balance read opens the account's call record, where a refused address or key is saved.
(new RegistrarBalances($bindings,$clock,new AccountReadBudget($clock)))->daily($account);
DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>true]);

// A failed query is our own database, never an answer about the contact.
$GLOBALS['liveProfileReply']=$profileReply;$broken=null;
DB::connection()->beforeExecuting(static function(string $sql)use(&$broken):void {
    if($broken===null||$broken[1]!==null&&!in_array($broken[1],$GLOBALS['liveCalls'],true)||array_diff($broken[0],array_map(
        static fn(array $frame):string=>basename($frame['file']??'','.php'),debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS)))!==[]){return;}
    $broken=null;throw new \Illuminate\Database\QueryException('sqlite',$sql,[],new \PDOException('Synthetic lock timeout'));
});
$forward=static function(int $seconds)use($clock):void {$clock->instant=$clock->now()->modify('+'.$seconds.' seconds');
    \Carbon\Carbon::setTestNow($clock->instant);\Carbon\CarbonImmutable::setTestNow($clock->instant);};
// The contact went out; the query that saves its reply fails. The next worker finds that contact and buys once.
$op=Operation::findOrFail($orders['register']['allowed']);
$op->update(['payload'=>[...$op->payload,'nameservers'=>['ns1.provider.example','ns2.provider.example'],'privacy'=>false]]);
$forward(60);$GLOBALS['liveCalls']=[];$broken=[['ProfileContactOperations','AdmittedTransport'],'contactAdd'];$thrown=null;
$run=static fn()=>(new \Paymenter\Extensions\Servers\Domains\Jobs\RunOperation($op->id))->handle(app(\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork::class));
$sent=static fn(string $command):int=>count(array_keys($GLOBALS['liveCalls'],$command,true));
try{$run();}catch(\Throwable $error){$thrown=$error::class;}
$op->refresh();same([\Illuminate\Database\QueryException::class,null,false,null,0],[$thrown,$broken,$op->state==='held',$op->safe_code,$sent('registerDomain')],
    'A database error while reading the contact back leaves the paid order unsent and unheld');
$forward(361);$run();same([1,1],[$sent('contactAdd'),$sent('registerDomain')],'The next worker adds one contact and buys once');
echo "A database error while reading the contact back leaves one contact and one purchase.\n";
$nativeSuccessful=true;
