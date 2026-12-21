<?php
// Native queue, admitted feed, writer and owner term evaluator must agree after upgrade.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/enom-catalogue-wire.php';
require __DIR__.'/Support/staff-panel.php';
require __DIR__.'/Support/offer-generation.php';
use App\Models\{Server,Setting};
use Illuminate\Support\Facades\{Auth,DB};
use Paymenter\Extensions\Servers\Domains\Catalogue\{CallerPorts,CallerRouting,CatalogueActivation,Context,Edit,Facts,FactsObserved,OfferScheduler,OfferState,Query,TermSupport};
use Paymenter\Extensions\Servers\Domains\Catalogue\Feed\OfferWork;
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\TestSetup;
use Paymenter\Extensions\Servers\Domains\Data\Environment;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Tld};
use Paymenter\Extensions\Servers\Domains\Installation\Installation;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestSendLimit;
config(['domains.enom_identity.environment'=>'test','domains.enom_catalogue.enabled'=>true,
    'domains.enom_identity.verify'=>true,'domains.enom_identity.daily_call_cap'=>1000]);
Runtime::register();app(Installation::class)->install();
$staff=staffUser(array_keys(Paymenter\Extensions\Servers\Domains\Staff\Access\Staff::permissions()));Auth::setUser($staff);
$clock=new class implements Paymenter\Extensions\Servers\Domains\Contracts\Clock {
    public DateTimeImmutable $at;
    public function __construct(){ $this->at=new DateTimeImmutable('2026-11-06T12:00:00Z'); }
    public function now():DateTimeImmutable{return $this->at;}
};
app()->instance(Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,$clock);
$server=Server::create(['name'=>'Synthetic upgrade TEST','type'=>'server','extension'=>'Domains','enabled'=>true]);
$b=app(AccountBindings::class)->configure($server->id,'enom',Environment::Test,['uid'=>'secret-uid','token'=>'secret-token']);
$GLOBALS['catalogueBulk']=static fn($years)=>['com'=>['10.00','8.95','10.00']];$GLOBALS['catalogueList']=['com'];
$ports=CallerPorts::routed();$scheduler=OfferScheduler::routed();$worker=CallerRouting::resolve(OfferWork::class);
// A configured account has queued its first feed, but no worker has read it yet.
same(['state'=>'queued'],$scheduler->status($b),'Fresh account feed has no current generation');
$console = (require __DIR__.'/Support/demo-console.php')();
$code=$console->call('domains:test-prepare',['server'=>$server->id,'endings'=>['net:1'],'--staff'=>$staff->email]);
$out=$console->output();
expect($code===1&&str_contains($out,'The account feed has no .net ending')&&str_contains($out,'Name an ending this Enom TEST account offers'),
    'Prepare reads the first feed and refuses only the unavailable ending with its fix: '.trim($out));
$status=$scheduler->status($b);
same(['ready',$clock->now()->getTimestamp()],[$status['state'],$status['succeeded_at']??null],'Prepare completed the first feed read');
$q=new Query($b,['com'],'register');$revision=fn()=>$ports->readOffers($q,Context::Staff)[0]->revision;
$old=new Facts(['register'=>[1],'renew'=>[1],'transfer'=>[1]],[],true,false,false,'enom_tld_facts',
    $clock->now()->modify('-1 day'),$clock->now()->modify('+29 days'));
$ports->apply(new FactsObserved($b,'com',$old),$revision());
$ports->apply(Edit::seller($b,'com',['register']),$revision());
// Reproduce the retained month-long queue entry from the demo, not a new cold facts request.
$queue=DB::table('domains_accounts')->where('server_id',$server->id);
$work=OfferState::decode((clone $queue)->value('offer_work'));
$work['facts']['com']=['sold_only'=>true,'due_at'=>$old->freshUntil->getTimestamp(),'succeeded_at'=>$old->observedAt->getTimestamp(),'tries'=>0];
$queue->update(['offer_work'=>OfferState::json($work)]);
same('17.9000',OfferState::cost(OfferState::decode(costEvidence(OfferState::query('domains_prices')->where('server_id',$server->id)->where('action','renew')->where('term',2)->first())))->total,'Fresh two-year cost already exists');
// Completion of retained provider work is independent of upgraded term authority and of a later catalogue generation.
$activation=Setting::whereNull('settingable_type')->where('key',CatalogueActivation::KEY)->sole();$saved=$activation->value;advanceOfferGeneration();
$before=count($GLOBALS['catalogueCalls']);
same(true,$worker->settled($b,$clock->now()->modify('-1 second'),['com']),'Completed old facts settle without current generation');
same($before,count($GLOBALS['catalogueCalls']),'Settlement is read-only and never calls the provider');
same(false,$worker->settled($b,$clock->now(),['com']),'Same-second completion cannot prove a prior attempt');
$broken=$work;$broken['facts']['com']['failure']='provider_transport_failed';
$queue->update(['offer_work'=>OfferState::json($broken)]);
same(false,$worker->settled($b,$clock->now()->modify('-1 second'),['com']),'Failed facts cannot settle an interrupted refresh');
$queue->update(['offer_work'=>OfferState::json($work)]);$activation->forceFill(['value'=>$saved])->save();
$scheduler->requestFacts($b,'com');
same($old->freshUntil->getTimestamp(),$scheduler->status($b,'com')['due_at'],'Retained Enom metadata keeps its independent age');
$facts=OfferState::facts(Tld::where('server_id',$server->id)->where('tld','com')->sole()->catalogue_facts);
same(range(1,10),$facts->terms['renew'],'Enabled price brackets supply all renewal terms on upgrade');
$caps = new \Paymenter\Extensions\Servers\Domains\Catalogue\Capabilities($ports, $clock, static fn() => null);
same(true, $caps->termReadiness($b, 'com')['renew'][10]['available'], 'Ten years available from today');
// A deferred cold facts read stops TEST setup at once with what happened and the fix, instead of spending its turn limit.
DB::table('domains_tlds')->where('server_id',$server->id)->where('tld','com')->update(['catalogue_facts'=>null]);
$work=OfferState::decode((clone $queue)->value('offer_work'));unset($work['facts']['com']);$queue->update(['offer_work'=>OfferState::json($work)]);
config([EnomTestSendLimit::PER_DAY=>0]);$before=count($GLOBALS['catalogueCalls']);$refused='';
try{(new TestSetup(Account::where('server_id',$server->id)->sole(),$staff))->prepare(['com'=>1]);}catch(DomainException $e){$refused=$e->getMessage();}
expect(str_starts_with($refused,'The facts read for .com did not complete')&&str_contains($refused,'check that TEST sends are on')&&str_contains($refused,'run again after the limit resets'),'A deferred facts read stops setup with its fix: '.$refused);
same([$before,'queued'],[count($GLOBALS['catalogueCalls']),$scheduler->status($b,'com')['state']],'A deferred facts read sends nothing and stays queued');
// Setup over many endings is bounded by our send budget, not an endings count: the first run stops when the budget is
// spent and keeps what it read, so runs after the limit resets read only the rest.
$many=['org','info','biz','us','co','io','me','tv','cc','ws','mobi','name','pro','xyz','club','online','site','store','tech','app','dev','blog','shop','live','space','world'];
$GLOBALS['catalogueList']=['com',...$many];$GLOBALS['catalogueBulk']=static fn($years)=>array_fill_keys(['com',...$many],['10.00','8.95','10.00']);
$uid=Account::where('server_id',$server->id)->sole()->stable_identity;$used=EnomTestSendLimit::usage($uid)['catalogue'];
for($cap=1;\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\CatalogueShare::limit($cap)<$used+20;++$cap);
config([EnomTestSendLimit::PER_DAY=>$cap,EnomTestSendLimit::PER_MINUTE=>100000]);$clock->at=$clock->at->modify('+2 minutes');$scheduler->sync($b);
$endings=array_fill_keys($many,1);$setup=static fn()=>new TestSetup(Account::where('server_id',$server->id)->sole(),$staff);$refused='';
try{$setup()->prepare($endings);}catch(DomainException $e){$refused=$e->getMessage();}
$ready=static fn()=>count(array_filter($many,static fn($t)=>$scheduler->status($b,$t)['state']==='ready'));$spent=EnomTestSendLimit::usage($uid);
expect(str_starts_with($refused,'The facts read for .')&&str_contains($refused,'run again after the limit resets'),'A run that spends the send budget stops with its fix: '.$refused);
$first=$ready();expect($first>0&&$first<26&&$spent['catalogue']+2>$spent['catalogue_limit'],'The stopped run spent the budget and keeps the facts it read: '.$first);
// Our catalogue reads also stop at 25 a minute, so later runs a minute apart finish the rest. The reviews after the
// reads need TEST writes this fixture leaves off, so a run that gets past every facts read ends there.
config([EnomTestSendLimit::PER_DAY=>1000]);$before=count($GLOBALS['catalogueCalls']);$runs=0;
do{$clock->at=$clock->at->modify('+2 minutes');++$runs;$refused='';try{$setup()->prepare($endings);}catch(DomainException $e){$refused=$e->getMessage();}}
while(str_starts_with($refused,'The facts read for .')&&$runs<5);
$after=[str_starts_with($refused,'The facts read for .'),$ready(),count($GLOBALS['catalogueCalls'])-$before];
same([false,26,2*(26-$first)],$after,'Later runs read only the remaining endings and finish every facts read: '.json_encode([$first,$runs,$refused]));
foreach($many as $t){$ports->apply(Edit::seller($b,$t,['register']),$ports->readOffers(new Query($b,[$t],'register'),Context::Staff)[0]->revision);}
$sel=$setup()->selected();same([26,false],[count($sel),in_array('us',$sel,true)],'Readiness and refresh read every sold ending but .us, whose facts rule out registration here');
echo "Retained Enom facts upgrade: ok\n";$nativeSuccessful=true;
