<?php
// A refused registrar login stops every call, and each waiting request finishes once after the login works. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
use Illuminate\Support\Facades\{Auth,Cache};
use Paymenter\Extensions\Servers\Domains\Catalogue\{CallerRouting,OfferScheduler};
use Paymenter\Extensions\Servers\Domains\Catalogue\Feed\OfferWork;
use Paymenter\Extensions\Servers\Domains\Data\RequestOrigin;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard;
use Paymenter\Extensions\Servers\Domains\Installation\Installation;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\{Runtime,RuntimePorts};
use Paymenter\Extensions\Servers\Domains\Models\{Account,Operation};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountReadBudget,RegistrarBalances};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\LoginRefused;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\DomainBilling;
use Paymenter\Extensions\Servers\Domains\Staff\Release\HeldRelease;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{StaffOperationReview,StaffOperations};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\RegistrarFacts;
use function Paymenter\Extensions\Servers\Domains\Registrars\Enom\resetWire;
config(['domains.enom_identity.environment'=>'test','domains.enom_catalogue.enabled'=>true,'domains.enom_writes.registration'=>true,
    'domains.enom_writes.renewal'=>true,'domains.enom_writes.management'=>true,'domains.enom_test_sends_per_day'=>1000]);
require __DIR__.'/Support/commerce.php';
Runtime::register();app(Installation::class)->install();
$receipt=tempnam(sys_get_temp_dir(),'refused-login');unlink($receipt);
require __DIR__.'/Support/enom-test-sales-fixture.php';
$write('test_management',['accept'=>true,'verified'=>true]);
// Two registered domains: one renews, one takes a lock change.
$held=[];
foreach(['renewal','lock'] as $use){
    $first=$new(placeholderComFixtureName('refused-'.$use.'-placeholder.com'));$GLOBALS['testRegisteredName']=$first->domain->domain;
    for($i=0;$i<2;$i++){Cache::flush();$worker->operation($first->id);}
    same('succeeded',$first->fresh()->state,'The '.$use.' domain is registered');$held[$use]=$first->domain->fresh();$clock->at=$clock->at->modify('+61 seconds');
    unset($GLOBALS['testRegisteredName']);
}
$at=static function(string $time)use($clock,$binding,$staff):void {
    Auth::setUser($staff);
    $clock->at=$clock->at->modify($time);Carbon\Carbon::setTestNow($clock->at);Carbon\CarbonImmutable::setTestNow($clock->at);Cache::flush();installedOfferEvidence($binding,$clock);
};
$at('2027-09-27T12:00:00Z');
// One paid request of each kind, and a price sync.
fixtureRules($server, ['early_renewal'=>true]);
$invoice=(new DomainBilling($bindings,app(NativeDomainGuard::class),$clock,catalogue:$GLOBALS['caps']??null))->invoice($held['renewal']->id,$user);
$renewal=Operation::where('invoice_id',$invoice->id)->sole();App\Helpers\ExtensionHelper::addPayment($invoice->id,null,$renewal->amount);
$engine=app(RuntimePorts::class)->managementEngine($binding);$driver=app(RuntimePorts::class)->management($binding);
$requests=['registration'=>$new(placeholderComFixtureName('refused-registration-placeholder.com')),'renewal'=>$renewal,
    'lock'=>$engine->request($user,$held['lock']->id,'lock',['locked'=>false],bin2hex(random_bytes(32)),$driver)];
$work=[...array_map(static fn(Operation $op)=>static fn()=>$worker->operation($op->id),$requests),
    'prices'=>static function()use($binding,$server):void {OfferScheduler::routed()->sync($binding,RequestOrigin::Background);CallerRouting::resolve(OfferWork::class)->accountTurn($server->id);}];
// The registrar: it refuses the keys in $refused the way Enom TEST does, in the reply form each command asks for.
$s=(object)['name'=>$held['renewal']->domain,'after'=>false,'price'=>'10.00','auto'=>'0','expiry'=>'10/21/2027 5:00:00 AM','day'=>'10/21/2027','bill'=>'9/29/2027 6:00:00 AM','order'=>'9002','confirmed'=>'2028-10-21','charge'=>'10.00','orders'=>[],'locked'=>1];
require __DIR__.'/Support/enom-renewal-wire.php';
$refused=[];$doing='';$during=null;$only=null;$lost=null;
$refusal=$badKey=['Bad User name or Password','304155','Validation error; invalid ; loginid'];$badAddress=['User not permitted from this IP address - 192.0.2.10','713254','Policy error; unauthorized; user(s)'];
$registrar=static function(array $p)use(&$refused,&$refusal,&$only,&$lost,&$doing,&$during,$s,$held,$reply,$renewReply):string {
    $command=$p['Command'];$text=($p['ResponseType']??'')==='Text';
    if($lost===$command){$lost=null;throw new RuntimeException('Synthetic lost reply');}
    if(in_array($p['PW'],$refused,true)&&($only===null||$only===$command)){
        [$error,$number,$words]=$refusal;
        if($during){$then=$during;$during=null;$options=$GLOBALS['enomWire']['options'];$then();$GLOBALS['enomWire']['options']=$options;}
        return $text?"Command=".strtoupper($command)."\nErrCount=1\nErr1=$error\nResponseCount=1\nResponseNumber1=$number\nResponseString1=$words\nDone=true\n"
            :'<interface-response><Command>'.strtoupper($command).'</Command><ErrCount>1</ErrCount><errors><Err1>'.$error.'</Err1></errors><ResponseCount>1</ResponseCount><responses><response><ResponseNumber>'.$number.'</ResponseNumber><ResponseString>'.$words.'</ResponseString></response></responses><Done>true</Done></interface-response>';
    }
    if($text){return "tld1: com\nregisterprice1: 99.00\nresellerpricereg1: 10.00\nregisterenabled1: true\nrenewprice1: 99.00\nresellerpricerenew1: 10.00\nrenewenabled1: true\ntransferprice1: 99.00\nresellerpricetran1: 0.00\ntransferenabled1: false\nresellerpricergp1: 0.00\nrgpenabled1: false\nCommand: ".strtoupper($command)."\nErrCount: 0\nMaxPeriod: 10\nDone: true";}
    if($command==='SetRegLock'){$s->locked=(int)($p['UnlockRegistrar']==='0');}
    if($command==='Extend'){$s->after=true;}
    if($doing==='lock'&&in_array($command,['SetRegLock','GetRegLock'],true)){return '<interface-response><Command>'.$command.'</Command><ErrCount>0</ErrCount><Done>true</Done>'.($command==='GetRegLock'?'<Reg-Lock>'.$s->locked.'</Reg-Lock>':'').'</interface-response>';}
    return match($doing){'renewal'=>$renewReply($p),'registration'=>str_replace('2027-10-21','2028-09-27',$reply($p)),default=>$reply($p)};
};
resetWire(['reply'=>$registrar]);
$sent=static function(string ...$kinds)use(&$doing,$work):array {
    $before=count($GLOBALS['enomWire']['forms']);
    foreach($kinds as $kind){$doing=$kind;$work[$kind]();}
    return array_column(array_slice($GLOBALS['enomWire']['forms'],$before),'Command');
};
$status=static fn():string=>RegistrarFacts::status($server->fresh(),Account::where('server_id',$server->id)->sole())['label'];
$key=static fn():string=>json_decode($server->settings()->where('key','domains_credentials')->sole()->value,true)['token'];
$configure=static fn(string $token)=>$write('configure',['registrar'=>'enom','environment'=>'test','uid'=>'test-uid','token'=>$token]);
$daily=static function()use($server):int {$before=count($GLOBALS['enomWire']['forms']);app(RegistrarBalances::class)->daily(Account::where('server_id',$server->id)->sole());return count($GLOBALS['enomWire']['forms'])-$before;};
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
same(true,(bool)Account::where('server_id',$server->id)->value('processing_enabled'),'Saving a key for the same account keeps Orders on');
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
