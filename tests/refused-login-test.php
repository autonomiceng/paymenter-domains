<?php
// A refused registrar login stops every call, and each waiting request finishes once after the login works. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
use Illuminate\Support\Facades\{Auth,Cache,DB};
use Paymenter\Extensions\Servers\Domains\Catalogue\{CallerRouting,OfferScheduler};
use Paymenter\Extensions\Servers\Domains\Catalogue\Feed\OfferWork;
use Paymenter\Extensions\Servers\Domains\Data\RequestOrigin;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard;
use Paymenter\Extensions\Servers\Domains\Installation\Installation;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\{Runtime,RuntimePorts};
use Paymenter\Extensions\Servers\Domains\Models\{Account,Operation};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\RegistrarBalances;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\DomainBilling;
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
$refused=[];$doing='';$during=null;
$registrar=static function(array $p)use(&$refused,&$doing,&$during,$s,$held,$reply,$renewReply):string {
    $command=$p['Command'];$text=($p['ResponseType']??'')==='Text';
    if(in_array($p['PW'],$refused,true)){
        if($during){$then=$during;$during=null;$options=$GLOBALS['enomWire']['options'];$then();$GLOBALS['enomWire']['options']=$options;}
        return $text?"Command=".strtoupper($command)."\nErrCount=1\nErr1=Bad User name or Password\nResponseCount=1\nResponseNumber1=304155\nResponseString1=Validation error; invalid ; loginid\nDone=true\n"
            :'<interface-response><Command>'.strtoupper($command).'</Command><ErrCount>1</ErrCount><errors><Err1>Bad User name or Password</Err1></errors><ResponseCount>1</ResponseCount><responses><response><ResponseNumber>304155</ResponseNumber><ResponseString>Validation error; invalid ; loginid</ResponseString></response></responses><Done>true</Done></interface-response>';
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
foreach($requests as $kind=>$op){expect(in_array($op->fresh()->state,['queued','waiting'],true),'The '.$kind.' still waits: '.$op->fresh()->state);}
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
echo "Refused login: one call each, no more while it lasts, and every request finished once.\n";
$nativeSuccessful=true;
