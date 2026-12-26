<?php
// A refused registrar login stops every call, and each waiting request finishes once after the login works. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
use Illuminate\Support\Facades\Auth;
use Paymenter\Extensions\Servers\Domains\Catalogue\OfferScheduler;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\LoginRefused;
use Paymenter\Extensions\Servers\Domains\Staff\Release\HeldRelease;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{StaffOperationReview,StaffOperations};
require __DIR__.'/Support/registrar-pause-fixture.php';
$repairs=[
    'registration'=>static fn()=>$configure('SECOND-TEST-TOKEN'),
    'renewal'=>static function()use(&$refused,$write):void {$refused=[];$write('probe');},
    'lock'=>static function()use(&$refused,$daily,$at,$status):void {
        same([1,0],[$daily(),$daily()],'One balance read a day tries the refused login');same('Connection failed',$status(),'A refused daily read keeps the pause');
        $refused=[];$at('+1 day');same(1,$daily(),'The next day tries it again');
    },
    'prices'=>static function()use($configure,$key):void {$configure($key());},
];
foreach($repairs as $finder=>$repair){
    $at('+31 minutes');$refused=[$key()];
    same(1,count($sent($finder)),'The '.$finder.' is refused after one call');
    same('Connection failed',$status(),'The account shows the refused login');
    same([],$sent(...array_keys($work)),'No waiting work asks again after the '.$finder.' was refused');
    if($finder==='prices'){$refused=[];}
    $repair();same('Active',$status(),'The pause ends after the '.$finder.' was refused');
}
same(true,(bool)Account::where('server_id',$server->id)->sole()->processing_enabled,'registrar.key: Saving a key for the same account keeps Orders on');
foreach($requests as $kind=>$op){same('queued',$op->fresh()->state,'The '.$kind.' still waits');}
same([],$requests['registration']->fresh()->acquisitionAttempt()?->history()['capacity_deferrals']??[],'The registration keeps its tries');
// A late reply to the key staff just replaced says nothing about the new one.
$at('+31 minutes');$refused=[$key()];$during=static fn()=>$configure('THIRD-TEST-TOKEN');
$sent('lock');
same('Active',$status(),'A late refusal of the replaced key does not pause the new key');
$calls=[];$synced=static fn():?int=>OfferScheduler::routed()->status($binding)['succeeded_at']??null;
foreach(array_keys($work) as $kind){
    $op=$requests[$kind]??null;
    if($kind==='registration'){$GLOBALS['testRegisteredName']=$op->domain->domain;}
    for($turn=0;$turn<5&&($op===null?$synced()===null:$op->fresh()->state!=='succeeded');$turn++){$at('+16 minutes');$calls=[...$calls,...$sent($kind)];}
    unset($GLOBALS['testRegisteredName']);
    if($op){same('succeeded',$op->fresh()->state,'The '.$kind.' finishes by itself: '.$op->fresh()->safe_code);}
}
$count=array_count_values($calls);
same([1,1,1],[$count['Purchase']??0,$count['Extend']??0,$count['SetRegLock']??0],'Each request is sent once');
expect($synced()!==null,'The price sync finishes by itself: '.json_encode([$calls,OfferScheduler::routed()->status($binding)]));
// Staff check a request without an answer. While the login is refused the check costs nothing, and the same ticket works afterwards.
$at('+31 minutes');$lost='SetRegLock';$lock=$engine->request($user,$held['lock']->id,'lock',['locked'=>true],bin2hex(random_bytes(32)),$driver);
$doing='lock';$worker->operation($lock->id);same('uncertain',$lock->fresh()->state,'The lock change got no answer');
$refused=[$key()];same(1,count($sent('prices')),'A price read finds the refused key');
$ticket=StaffOperationReview::ticket($staff->id,$lock->domain_id,$lock->id,'recheck',StaffOperationReview::stamp($lock->fresh(),$lock->domain->fresh()),$clock);
$check=static function()use($staff,$lock,$ticket,$clock,&$doing):array {
    $doing='lock';$before=count($GLOBALS['enomWire']['forms']);$stopped=false;
    try{(new StaffOperations($clock))->run($staff,$lock->domain_id,$lock->id,'recheck',$ticket,'Check the lock change');}catch(LoginRefused){$stopped=true;}
    return [$stopped,count($GLOBALS['enomWire']['forms'])>$before];
};
$saved=static fn():string=>json_encode([$lock->fresh()->getAttributes(),$lock->fresh()->managementAttempt()]);$before=$saved();
same([true,false],$check(),'Check status stops before anything is sent');same($before,$saved(),'It counts no read against the request');
$refused=[];$write('probe');$at('+61 seconds');same([false,true],$check(),'The same check goes out once the login works');
// The registrar refuses this server's address. The pause says which one, and Test connection ends it.
$at('+31 minutes');$refused=[$key()];$refusal=$badAddress;
same(1,count($sent('prices')),'A refused address is found by one call');
same([[],LoginRefused::ADDRESS.' 192.0.2.10'],[$sent(...array_keys($work)),AccountReadBudget::loginRefused($server->id)],'It stops every call, and the pause keeps the address');
$refused=[];$write('probe');same('Active',$status(),'A passed Test connection ends the pause');
// The registrar refuses the paid command itself. The pause starts, and the order keeps its own path: held for staff, who queue one more try.
$at('+31 minutes');$refused=[$key()];$refusal=$badKey;$only='Purchase';$paid=$new(placeholderComFixtureName('refused-purchase-placeholder.com'));$GLOBALS['testRegisteredName']=$paid->domain->domain;
$paidRun=static function()use(&$doing,$worker,$paid):array {$doing='registration';$before=count($GLOBALS['enomWire']['forms']);$worker->operation($paid->id);return array_column(array_slice($GLOBALS['enomWire']['forms'],$before),'Command');};
for($turn=0;$turn<3&&$paid->fresh()->safe_code===null;$turn++){$paidRun();}
same(['held','registrar_refused_account','Connection failed'],[$paid->fresh()->state,$paid->fresh()->safe_code,$status()],'A refused purchase waits for staff and pauses the account');
same([],$sent('prices'),'Nothing more is sent after a refused purchase');
$only=null;$refused=[];$write('probe');$at('+16 minutes');
same([],$paidRun(),'A working login alone does not send the purchase again');
Auth::setUser($staff);$row=$paid->fresh();expect(HeldRelease::offered($row,$clock->now()),'Staff can queue one more try');
(new StaffOperations($clock))->run($staff,$row->domain_id,$row->id,'release',StaffOperationReview::ticket($staff->id,$row->domain_id,$row->id,'release',StaffOperationReview::stamp($row,$row->domain),$clock),'The key works again');
$calls=[];for($turn=0;$turn<5&&$paid->fresh()->state!=='succeeded';$turn++){$at('+61 seconds');$calls=[...$calls,...$paidRun()];}
same(['succeeded',1],[$paid->fresh()->state,array_count_values($calls)['Purchase']??0],'The released purchase goes out once: '.$paid->fresh()->safe_code);
unset($GLOBALS['testRegisteredName']);
echo "Refused login: one call each, no more while it lasts, and every request finished once.\n";
$nativeSuccessful=true;
