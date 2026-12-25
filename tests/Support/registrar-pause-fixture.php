<?php
// One Enom TEST account with two registered domains, a paid registration, renewal and lock change, a price sync and a registrar
// that can refuse a login. Set $fixtureStart for another clock. The file that requires this imports the names it uses itself.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use Illuminate\Support\Facades\{Auth,Cache};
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
require __DIR__.'/commerce.php';
Runtime::register();app(Installation::class)->install();
$receipt=tempnam(sys_get_temp_dir(),'refused-login');unlink($receipt);
require __DIR__.'/enom-test-sales-fixture.php';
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
$at($fixtureStart??'2027-09-27T12:00:00Z');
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
require __DIR__.'/enom-renewal-wire.php';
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
