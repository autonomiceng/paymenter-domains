<?php
// A registrar that stops answering is found by two failed background calls in a row. Then every kind of work waits without spending
// a try, a domain's own refresh or the balance read tests it, and each request finishes once after it answers. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer;
use App\Models\Notification;
use Illuminate\Support\Facades\{Auth,DB};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{HoldingObservationWork,HoldingReadRetry};
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\RegistrarFacts;
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock,ReadLimiter};
use Paymenter\Extensions\Servers\Domains\Data\RequestOrigin;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings,AccountReadBudget,RegistrarBalances};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\RegistrarDown;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{StaffOperationReview,StaffOperations};
// Two days before the renewal's expiry, so the renewal is in its last days.
$fixtureStart='2027-10-19T12:00:00Z';
require __DIR__.'/Support/registrar-pause-fixture.php';
$s->bill='10/20/2027 6:00:00 AM';
// The registrar answers every command except those $dead names: with HTTP 502, as NameSilo did.
$dead=static fn(string $command):bool=>false;
$GLOBALS['enomWire']['during']=static function(array $form)use(&$dead):void {$GLOBALS['enomWire']['status']=$dead($form['Command'])?502:200;};
$every=static fn(string $command):bool=>true;$none=static fn(string $command):bool=>false;
$counts=static fn(string ...$kinds):string=>json_encode(array_map(static fn(string $kind)=>[$requests[$kind]->fresh()->getAttributes(),$requests[$kind]->fresh()->acquisitionAttempt()?->history(),$requests[$kind]->fresh()->managementAttempt()],$kinds));
$state=static fn(string $kind):string=>$requests[$kind]->fresh()->state.' '.$requests[$kind]->fresh()->safe_code;
$down=static fn():bool=>AccountReadBudget::down($server->id)!==null;
// Each run starts a second later, as a new worker turn does.
$run=static function(string ...$kinds)use($sent,$at):array {$at('+1 second');return $sent(...$kinds);};
// Scheduled reads of the two registered domains, and what staff and the customer were told.
$read=static function()use($server,$binding,$at):array {
    $at('+1 second');$before=count($GLOBALS['enomWire']['forms']);
    $code=app(HoldingObservationWork::class)->turn((object)['server_id'=>$server->id,'account_fingerprint'=>$binding->fingerprint],static fn()=>null);
    return [$code,count($GLOBALS['enomWire']['forms'])-$before];
};
$reads=static fn():string=>DB::table('domains_observation_work')->whereIn('domain_id',[$held['renewal']->id,$held['lock']->id])->orderBy('id')->get(['tries','safe_code','due_at'])->toJson();
$page=static fn():array=>RegistrarFacts::status($server->fresh(),Account::where('server_id',$server->id)->sole());
$bells=static fn():int=>Notification::where('user_id',$staff->id)->whereNull('read_at')->count();
$told=static fn():int=>Notification::where('user_id',$user->id)->count();
[$bellsBefore,$toldBefore]=[$bells(),$told()];
// A call a person makes says nothing about the account when it fails: Check balance here, a shopper's search the same way.
$dead=$every;$at('+31 minutes');
same('read_failed',app(RegistrarBalances::class)->refresh($server->id),'Check balance gets no reply');
$at('+61 seconds');app(RegistrarBalances::class)->refresh($server->id);
same('Active',$status(),'Failed checks by staff start no wait');
// One failed background read with a reply after it starts nothing, and costs its request one try as before.
$dead=static fn(string $command):bool=>$command==='Check';
$run('registration');
same(['held registrar_read_failed',1,'Active'],[$state('registration'),$requests['registration']->fresh()->policy['read_retries']??0,$status()],'One failed read holds its order for a retry and starts no wait');
// A send without an answer keeps its own handling. It is the first failure; the next failed call in a row starts the wait.
$dead=$none;$lost='SetRegLock';$run('lock');same('uncertain',$requests['lock']->fresh()->state,'The lock change got no answer');
$dead=$every;
same(1,count($run('renewal')),'The renewal read gets no reply');
$waiting=$counts('registration','renewal','lock');
same([],$run(...array_keys($work)),'Nothing is sent while the registrar does not answer: '.$state('registration').', '.$state('renewal').', '.$state('lock'));
expect($down(),'Two failed calls in a row start the wait');
same([true,AccountReadBudget::down($server->id)['until']],[$page()['paused']??false,$page()['next']??null],'The registrar account says it once, with the next check');
// Domain reads that came due an hour ago wait too: no call, no try, and none shows as overdue.
DB::table('domains_observation_work')->update(['due_at'=>$clock->now()->getTimestamp()-3600,'lease_until'=>0]);$late=$reads();
same([['read_deferred',0],$late,false],[$read(),$reads(),HoldingReadRetry::status($held['lock']->fresh(),$clock->now())['read_overdue']],'A due domain read waits without a try');
// Staff check the unanswered lock change. It costs neither the ticket nor a counted read.
$check=static function(string $kind='lock')use($staff,$requests,$clock,&$doing):array {
    $op=$requests[$kind];
    $ticket=StaffOperationReview::ticket($staff->id,$op->domain_id,$op->id,'recheck',StaffOperationReview::stamp($op->fresh(),$op->domain->fresh()),$clock);
    $doing=$kind;$before=count($GLOBALS['enomWire']['forms']);$stopped=false;Auth::setUser($staff);
    try{(new StaffOperations($clock))->run($staff,$op->domain_id,$op->id,'recheck',$ticket,'Check the '.$kind);}catch(RegistrarDown){$stopped=true;}
    return [$stopped,count($GLOBALS['enomWire']['forms'])>$before];
};
same([true,false],$check(),'Check status stops before anything is sent');
$busy=false;try{app(ReadLimiter::class)->acquire($binding,RequestOrigin::Interactive);}catch(RegistrarDown){$busy=true;}
expect($busy,'A shopper lookup is refused at once');
// The test time passes. No request and no price read is ever the test, so the renewal keeps the failed read it recorded.
$at('+16 minutes');
same([[],$waiting],[$run(...array_keys($work)),$counts('registration','renewal','lock')],'Every request waits and keeps its history past the test time');
// A domain's own refresh is the test. It fails, and that costs the domain nothing.
same([['read_deferred',1],$late,['read_deferred',0]],[$read(),$reads(),$read()],'One call of a domain refresh tests the registrar, without a try, and nothing follows until the next test');
// The balance read would test a minute after the next test time. A refresh that takes the turn first leaves it nothing to send.
$at('+11 minutes');DB::table('domains_observation_work')->update(['lease_until'=>0]);
$racing=new class($clock,$read) implements Clock {
    private int $calls=0;
    public function __construct(private Clock $clock,private Closure $first) {}
    public function now(): DateTimeImmutable { if(++$this->calls===2){($this->first)();} return $this->clock->now(); }
};
$before=count($GLOBALS['enomWire']['forms']);
(new RegistrarBalances(app(AccountBindings::class),$racing,app(ReadLimiter::class)))->daily(Account::where('server_id',$server->id)->sole());
same(['GetDomainInfo'],array_column(array_slice($GLOBALS['enomWire']['forms'],$before),'Command'),'The balance read loses to the refresh that took the turn');
// It answers again. A refresh is the passing test, and the renewal in its last days goes out by itself.
$dead=$none;$at('+11 minutes');DB::table('domains_observation_work')->update(['lease_until'=>0]);
expect($read()[1]>0,'The next test goes out ten minutes later');
same([false,'Active'],[$down(),$status()],'A reply ends the wait');
$lost='Extend';$calls=[];for($turn=0;$turn<5&&!in_array('Extend',$calls,true);$turn++){$at('+16 minutes');$calls=[...$calls,...$sent('renewal')];}
expect(in_array('Extend',$calls,true),'The renewal in its last days goes out after recovery: '.json_encode($calls).' '.$state('renewal'));
// The half hour is over: the other domain is read too, and nobody was rung or written to. This fixture's
// registrar has no DNS records to give, so what a domain read saves is no part of this test.
expect($read()[1]>0,'Each domain is read again within minutes');
same([$bellsBefore,$toldBefore],[$bells(),$told()],'An outage under an hour rings no bell and tells the customer nothing');
same([false,true],$check(),'The check goes out once the registrar answers');
$at('+61 seconds');same(['uncertain',[false,true]],[$requests['renewal']->fresh()->state,$check('renewal')],'Check status asks about a renewal without an answer: '.$state('renewal'));
// The held order comes back by itself and is sent once. The fixture's order history is dated for another clock, so what
// each request reads after its send is no part of this test.
$GLOBALS['testRegisteredName']=$requests['registration']->domain->domain;
$lost='Purchase';for($turn=0;$turn<5&&!in_array('Purchase',$calls,true);$turn++){$at('+16 minutes');$calls=[...$calls,...$sent('registration')];}
$at('+61 seconds');same(['uncertain',[false,true]],[$requests['registration']->fresh()->state,$check('registration')],'Check status asks about a registration without an answer: '.$state('registration'));
unset($GLOBALS['testRegisteredName']);
$all=array_count_values(array_column($GLOBALS['enomWire']['forms'],'Command'));
same([1,1,1],[$all['Extend']??0,$all['Purchase']??0,$all['SetRegLock']??0],'Each request is sent once, and the unanswered lock change is never sent again');
// A price feed is one lease of several calls, and one reply in it is an answer. So a feed that gets replies and then a 502 is
// no failure of the account, and the failed refresh after it is the first failure in a row, not the second.
DB::table('domains_observation_work')->update(['due_at'=>$clock->now()->getTimestamp()+30*86400]);
$dead=static fn(string $command):bool=>$command==='GetTLDList';$at('+31 minutes');
same('GetTLDList',array_slice($sent('prices'),-1)[0]??null,'The feed gets its prices and then a 502');
$dead=$every;$bellsBefore=$bells();DB::table('domains_observation_work')->update(['due_at'=>$clock->now()->getTimestamp()-60,'lease_until'=>0]);
same([['read_failed',1],false],[$read(),$down()],'A failed refresh after that feed costs its try and starts nothing');
// From here the account only reads its catalogue, as a TEST account does during setup: Registrar requests are off and
// none is open. The next failed call in a row starts the wait: a feed with no reply at all. With no refresh due, the
// balance read is the test a minute after the test time, also on this account.
DB::table('domains_accounts')->where('server_id',$server->id)->update(['processing_enabled'=>false]);
DB::table('domains_operations')->where('server_id',$server->id)->update(['state'=>'succeeded']);
DB::table('domains_observation_work')->update(['due_at'=>$clock->now()->getTimestamp()+30*86400]);
$at('+31 minutes');same([1,true],[count($sent('prices')),$down()],'Two failed reads in a row start the wait');
$at('+61 seconds');same(0,$daily(),'The balance read leaves the test time to a refresh');
$at('+61 seconds');same([1,$bellsBefore],[$daily(),$bells()],'Then the balance read is the test; it fails, and under an hour nobody is rung');
// After an hour staff get one bell. It is marked read when the registrar answers.
$at('+61 minutes');$daily();$at('+61 seconds');$daily();
same($bellsBefore+1,$bells(),'An hour without a reply rings once');
$dead=$none;$at('+10 minutes');
same([1,false,$bellsBefore],[$daily(),$down(),$bells()],'A reply to the balance read ends the wait and marks the bell read');
// Staff hear once, while search still works, that it is about to stop for the day; the account page says when it has.
$used=static function(int $calls)use($server,&$resets):array {
    DB::table('domains_enom_live_calls')->update(['used'=>$calls]);
    $row=RegistrarFacts::calls(Account::where('server_id',$server->id)->sole());
    preg_match_all('/\d+/',$row['value'].' '.explode($resets,$row['sub'])[0],$numbers);
    return [$numbers[0],$row['state'],str_contains($row['sub'],$resets)];
};
// Customers' searches ask this account: it takes new sales and sells a TLD.
$sells=Account::where('server_id',$server->id)->sole();DB::table('domains_accounts')->where('id',$sells->id)->update(['processing_enabled'=>true,'sales_enabled'=>true]);
DB::table('domains_sales_policies')->updateOrInsert(['tld'=>'com'],['server_id'=>$server->id,'registrar_key'=>$sells->registrar_key,'account_fingerprint'=>$sells->account_fingerprint,'register_enabled'=>true]);
config(['domains.enom_test_sends_per_day'=>100,'domains.enom_test_sends_per_minute'=>1000]);
$check=static fn()=>\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\TestReservationPolicy::admit(\Paymenter\Extensions\Servers\Domains\Data\Environment::Test,Account::where('server_id',$server->id)->sole()->stable_identity,'Check', CallConsumer::Staff);
$check();$resets=\Paymenter\Extensions\Servers\Domains\Presentation\StaffTime::at(json_decode((string)DB::table('domains_enom_live_calls')->latest('day')->value('call_counts'),true)['day_until']);$used(31);$daily();same($bellsBefore,$bells(),'No bell under four fifths of the search share');
same([['32','100','40'],null,true],$used(32),'Search still works');$daily();$daily();same($bellsBefore+1,$bells(),'One bell before search stops');
same([['41','100','40'],\Paymenter\Extensions\Servers\Domains\Presentation\State::SearchPaused,true],$used(41),'The account page says that search has stopped');
$paused=static fn():array=>array_column(array_filter(\Paymenter\Extensions\Servers\Domains\Contracts\Reads::needsStaff(),static fn(array $row):bool=>$row['code']==='search_paused'),'server');
same([$server->id],$paused(),'Paused search needs staff');$used(39);same([],$paused(),'It ends by itself once search works again');
$limits=static fn(int $day)=>DB::table('domains_accounts')->where('id',$sells->id)->update(['call_limits'=>json_encode(['day'=>$day,'minute'=>1000])]);
$limits(2);same([['0','2'],\Paymenter\Extensions\Servers\Domains\Presentation\State::SearchPaused],array_slice($used(0),0,2),'The row gives no point where search pauses when it has no calls');same([$server->id],$paused(),'A limit that leaves search no calls needs staff before any call is used');$limits(100);$used(41);
// An account that customers' searches never ask stops none of them.
foreach([[$server->getTable(),'enabled',$server->id],['domains_accounts','sales_enabled',$sells->id],['domains_accounts','processing_enabled',$sells->id],['domains_sales_policies','register_enabled',DB::table('domains_sales_policies')->where('tld','com')->value('id')]] as [$table,$switch,$id]){
    DB::table($table)->where('id',$id)->update([$switch=>false]);same([],$paused(),"No search to pause without $switch");DB::table($table)->where('id',$id)->update([$switch=>true]);
}
$daily();same($bellsBefore+1,$bells(),'The same day rings once');
// A busy hour can pass both points between two turns: the bell then says that search has stopped, with the real count.
$at('+1 day');$check();$used(41);$daily();
$bell=\App\Models\Notification::latest('id')->first();
expect(str_ends_with((string)$bell->url,RegistrarFacts::CALLS_ROW),'The bell opens the API calls row');
same(['Domain search paused',true],[$bell->title,str_ends_with($bell->body,' used 41 calls today. At 40, search pauses for the day to reserve calls for orders.')],'A stopped search is not called near its limit');
echo "Registrar down: two failed calls start one wait, nothing is spent while it lasts, and every request is sent once.\n";
$nativeSuccessful=true;
