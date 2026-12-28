<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Real encrypted bindings and conditional SQL counters need the native SQLite fixture; no transport is installed.
require __DIR__.'/native-app.php';
require_once __DIR__.'/Support/FakeRegistrar.php';
use App\Models\Server;
use Illuminate\Support\Facades\{DB,Schema};
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock,CallReservationPolicy};
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Environment,Money};
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Installation\Installation;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\CallReservations;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{CallConsumer, CallLimits};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLiveCallSchema;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLiveCalls;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\{ApiCallLimits, EnomLive, EnomSendRefused};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\RegistrarFacts;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{CallRefused, ReadDeferred};
use Paymenter\Extensions\Servers\Domains\Tests\FakeClock;
(new Installation)->install();
$clock=new FakeClock(new DateTimeImmutable('2026-11-01T23:59:59Z'));app()->instance(Clock::class,$clock);
$account=static function(string $provider,string $identity,string $environment='live'): AccountBinding {
    $s=Server::create(['name'=>'Synthetic reservation account','type'=>'server','extension'=>'Domains','enabled'=>true]);
    $a=Account::withVerifiedBindingWrite(fn()=>Account::create(['server_id'=>$s->id,'registrar_key'=>$provider,'environment'=>$environment,'stable_identity'=>$identity]));
    return \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding($a);
};
$enom=$account('enom','shared-local-account');$other=$account('namesilo','shared-local-account');
config(['app.url'=>'https://billing.example.com','domains.enom_identity.environment'=>'live','domains.enom_live.accounts'=>['shared-local-account'=>['fingerprint'=>$enom->fingerprint,'daily_call_cap'=>4,'daily_spend_limit_usd'=>'1.00']]]);
Account::withVerifiedBindingWrite(fn()=>Account::where('server_id',$enom->serverId)->sole()->update(['live_site'=>'https://billing.example.com']));
// Existing Enom rows must be consumed in place, including micro-dollar precision.
DB::table(EnomLiveCallSchema::TABLE)->insert(['account'=>hash('sha256','shared-local-account'),'day'=>'2026-11-01','used'=>1,'spend_micros'=>500000]);
EnomLiveCalls::reserve($enom, CallConsumer::Staff, new Money('0.000001','USD'));
same(500001,(int)DB::table(EnomLiveCallSchema::TABLE)->value('spend_micros'),'Enom preserves its deployed ledger and exact precision');
// A synthetic policy exercises the shared contract only; it grants no installed NameSilo authority.
$policy=new class implements CallReservationPolicy {
    public array $settings=['daily_call_cap'=>4,'daily_spend_limit_usd'=>'1.00'];
    public bool $allowed=true;
    public function limits(AccountBinding $binding): array {
        if(!$this->allowed||$binding->registrarKey!=='namesilo'){throw new DomainException('Synthetic policy refuses.');}
        return $this->settings;
    }
};
$calls=new CallReservations($policy);
$refuses=static function(callable $work):void {try{$work();throw new LogicException('Expected reservation refusal');}catch(CallRefused){}};
same('2026-11-01',$calls->reserveCall($other, 'registerDomain', CallConsumer::Registration, new Money('0.75','USD'))[0],'A second provider uses the shared UTC reservation path');
same(['used'=>1,'spend_micros'=>750000],$calls->usage($other),'Providers with equal local identities keep separate counters');
same(['used'=>1, 'commands'=>['registerDomain'=>1], 'consumers'=>['Registration'=>1]], $calls->dailyCalls($other), 'The UTC ledger attributes each NameSilo call by command and consumer');
same(2,DB::table(EnomLiveCallSchema::TABLE)->count(),'Enom historical rows are retained alongside namespaced provider rows');
$sameAccount=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(Account::where('server_id',$other->serverId)->sole());$calls=new CallReservations($policy);
$refuses(fn()=>$calls->reserve($sameAccount, CallConsumer::Staff, new Money('0.250001','USD')));
same(['used'=>1,'spend_micros'=>750000],$calls->usage($sameAccount),'A reconstructed binding cannot reset account spend');
$calls->reserve($sameAccount, CallConsumer::Staff, new Money('0.25','USD'));
same(['used'=>2,'spend_micros'=>1000000],$calls->usage($other),'Reservations survive binding and service reconstruction');
$refuses(fn()=>$calls->reserve($other, CallConsumer::Staff, new Money('0.000001','USD')));
$calls->reserve($other, CallConsumer::Staff);$calls->reserve($sameAccount, CallConsumer::Staff);$refuses(fn()=>$calls->reserve($other, CallConsumer::Staff));
same(['used'=>4,'spend_micros'=>1000000],$calls->usage($other),'Calls and spend share an atomic cap; refusals refund nothing');
$clock->instant=$clock->instant->modify('+1 second');
same('2026-11-02',$calls->reserve($other, CallConsumer::Staff),'UTC midnight starts the next day');
same(['used'=>1,'spend_micros'=>0],$calls->usage($other),'The new UTC day has independent usage');
same(3,DB::table(EnomLiveCallSchema::TABLE)->count(),'Prior-day usage remains durable');
try {
    $calls->reserve($other, CallConsumer::Catalogue);$calls->reserve($other, CallConsumer::Catalogue);
    throw new LogicException('Price reads spent checkout headroom');
}catch(ReadDeferred){} // A used-up share waits for the next UTC day rather than failing its read.
$calls->reserve($other, CallConsumer::Staff);same(3,$calls->usage($other)['used'],'Other work goes on after a share is used up');
// A read must say who it is for, and the reads of one search, which run side by side, never answer for each other.
$who=static function():string {try{return CallReservations::consumer()->name;}catch(CallRefused){return 'refused';}};
$search=static function()use($who):void {CallReservations::forConsumer(CallConsumer::Storefront,static function()use($who):void {Fiber::suspend($who());Fiber::suspend($who());});};
$one=new Fiber($search);$two=new Fiber($search);
$seen=[$who(),$one->start(),$two->start(),$one->resume(),$one->resume(),$two->resume(),$who()];$two->resume();
same(['refused','Storefront','Storefront','Storefront',null,'Storefront','refused',true],[...$seen,$one->isTerminated()],'A read nobody named is refused, also beside a running search');
$policy->allowed=false;$refuses(fn()=>$calls->reserve($other, CallConsumer::Staff));$refuses(fn()=>$calls->usage($other));$policy->allowed=true;
foreach([['daily_call_cap'=>'4'],['daily_spend_limit_usd'=>'1e2'],['daily_spend_limit_usd'=>'-1.00']] as $bad){
    $saved=$policy->settings;$policy->settings=[...$saved,...$bad];$refuses(fn()=>$calls->reserve($other, CallConsumer::Staff));$policy->settings=$saved;
}
$refuses(fn()=>$calls->reserve($other, CallConsumer::Staff, new Money('0.01','EUR')));
$refuses(fn()=>$calls->reserve(new AccountBinding('namesilo',$other->serverId,Environment::Live,'wrong-local-account'), CallConsumer::Staff));
$test=$account('namesilo','test-account','test');$refuses(fn()=>$calls->reserve($test, CallConsumer::Staff));
DB::transaction(fn()=>$refuses(fn()=>$calls->reserve($other, CallConsumer::Staff)));
same(['used'=>3,'spend_micros'=>0],$calls->usage($other),'Policy, currency, binding and transaction refusals consume no capacity');
// Historical account usage can predate the current server enrollment; no account rebinding is enabled here.
DB::table(EnomLiveCallSchema::TABLE)->insert(['account'=>hash('sha256',"namesilo\0live\0restored-local-account"),'day'=>'2026-11-02','used'=>3,'spend_micros'=>900000]);
$restored=$account('namesilo','restored-local-account');$restoredCalls=new CallReservations($policy);
same(['used'=>3,'spend_micros'=>900000],$restoredCalls->usage($restored),'A new local binding retains prior usage by stable identity');
$restoredCalls->reserve($restored, CallConsumer::Staff, new Money('0.10','USD'));$refuses(fn()=>$restoredCalls->reserve($restored, CallConsumer::Staff));
$unasked=static fn():int=>throw new LogicException('Only search asks for its saved share');
same([null,4,5534023222112865484],[CallConsumer::Registration->limit(7,$unasked),CallConsumer::Holding->limit(7,$unasked),CallConsumer::Holding->limit(PHP_INT_MAX,$unasked)],'A share is exact for any limit, and paid orders have none to read');
// Each kind of read stops at its own point of one day's calls, for either provider, and orders keep the rest.
$sharePolicy=new class implements CallReservationPolicy {
    public function limits(AccountBinding $binding):array {return ['daily_call_cap'=>100,'daily_spend_limit_usd'=>'1.00'];}
};
foreach(['enom','namesilo'] as $provider){
    $identity='synthetic-shares-'.$provider;$shared=$account($provider,$identity);$shareCalls=new CallReservations($sharePolicy);$sent=[];
    foreach([CallConsumer::Storefront,CallConsumer::Catalogue,CallConsumer::Holding,CallConsumer::Cart] as $share){
        $sent[$share->name]=0;$deferred=false;
        try{while($sent[$share->name]<100){
            $shareCalls->reserve($shared,$share);
            same(0,DB::transactionLevel(),'Synthetic Live physical send is outside database locks');$sent[$share->name]++;
        }}catch(ReadDeferred){$deferred=true;}
        same([true,0],[$deferred,$shareCalls->left($shared,$share)],'A used-up share defers its reads');
    }
    $paid=[CallConsumer::Registration,CallConsumer::Transfer,CallConsumer::Renewal,CallConsumer::CustomerManagement,CallConsumer::Balance];
    for($orders=0;$orders<20;$orders++){$shareCalls->reserve($shared,$paid[$orders%5]);}
    $refuses(fn()=>$shareCalls->reserve($shared, CallConsumer::Staff));
    same([['Storefront'=>40,'Catalogue'=>10,'Holding'=>10,'Cart'=>20],100],[$sent,$shareCalls->usage($shared)['used']],'Search can use 40 of 100 calls; prices, background reads, signed-in carts and paid orders each keep a part it cannot touch');
}
// A login finds its own account. Another Live account whose identity can't be read, here an older one, stops no check of it.
$unreadable=$account('enom','unreadable-local-account');$second=$account('enom','second-local-account');
DB::table('domains_accounts')->where('server_id',$unreadable->serverId)->update(['stable_identity'=>'unreadable']);
config(['domains.enom_live.accounts.second-local-account'=>['fingerprint'=>$second->fingerprint,'daily_call_cap'=>1,'daily_spend_limit_usd'=>'1.00']]);
Account::withVerifiedBindingWrite(fn()=>Account::where('server_id',$second->serverId)->sole()->update(['live_site'=>'https://billing.example.com']));
same(CallReservations::day(),EnomLiveCalls::read('Second-Local-Account',\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ReadCommand::Balance, CallConsumer::Staff),'A listed login reads beside an account that can’t be read');
same(1,(int)DB::table(EnomLiveCallSchema::TABLE)->where('account',hash('sha256','second-local-account'))->value('used'),'That read takes one call of its own daily limit');
// A lowered Live call cap counts for the next reservation, without resetting usage or the spend ceiling.
require_once __DIR__.'/Support/staff-tlds.php';
$staff=staffUser(['admin.domains.view','admin.domains.manage-policy',Review::permission('configure')]);
$capped=$account('enom','live-cap-uid');
Account::withVerifiedBindingWrite(fn()=>Account::where('server_id',$capped->serverId)->sole()->update(['live_site'=>'https://billing.example.com']));
config(['domains.enom_live.accounts.live-cap-uid'=>['fingerprint'=>$capped->fingerprint,'daily_call_cap'=>6,'daily_spend_limit_usd'=>'25.00']]);
EnomLiveCalls::reserve($capped, CallConsumer::Staff);EnomLiveCalls::reserve($capped, CallConsumer::Staff);
$ticket=Review::ticket($staff->id,$capped->serverId,null,'call_limits',Review::stamp($capped->serverId,null));
CallLimits::save(new Review($staff->id,$capped->serverId,null,'call_limits',$ticket,'Adjust our Live runaway guard'),['day'=>1,'minute'=>3]);
$limit=null;try{EnomLiveCalls::reserve($capped, CallConsumer::Staff);}catch(EnomSendRefused $error){$limit=$error->cause();}
same('call_cap_reached:1',$limit,'A lowered Live cap counts for the next reservation and names itself');
$row=static fn()=>Account::where('server_id',$capped->serverId)->sole();
same([['day'=>1,'minute'=>3],true],[ApiCallLimits::forAccount($row()),RegistrarFacts::minute($row())!==null],'A Live account has its own calls per minute, and the page shows them');
$save=static function(array $limits)use($staff,$capped):void {CallLimits::save(new Review($staff->id,$capped->serverId,null,'call_limits',Review::ticket($staff->id,$capped->serverId,null,'call_limits',Review::stamp($capped->serverId,null)),'Adjust our Live runaway guard'),$limits);};
$save(['day'=>1,'minute'=>600,'search'=>70]);
same(['{"day":1}',['day'=>1,'minute'=>600]],[json_encode(json_decode((string)DB::table('domains_accounts')->where('server_id',$capped->serverId)->value('call_limits'),true)),ApiCallLimits::forAccount($row())],'The default is not saved, so the version before can read the row');
same(['25.00',2],[EnomLive::account($capped)['daily_spend_limit_usd'],(int)DB::table(EnomLiveCallSchema::TABLE)->where('account',hash('sha256','live-cap-uid'))->value('used')],
    'Lowering keeps the spend ceiling and never resets reservations');
// A day change after the conditional update must refuse while retaining that reservation.
DB::listen(static function($query)use($clock):void {
    if(str_starts_with($query->sql,'update')&&str_contains($query->sql,EnomLiveCallSchema::TABLE)){$clock->instant=$clock->instant->modify('+1 day');}
});
$refuses(fn()=>$calls->reserve($other, CallConsumer::Staff));
same(4,(int)DB::table(EnomLiveCallSchema::TABLE)->where(['account'=>hash('sha256',"namesilo\0live\0shared-local-account"),'day'=>'2026-11-02'])->value('used'),'Rollover refusal retains the unsent reservation');
Schema::rename(EnomLiveCallSchema::TABLE,'domains_live_reservations_unreadable');
// A database error is an error, never a used-up limit.
foreach([fn()=>$calls->reserve($other, CallConsumer::Staff),fn()=>$calls->usage($other),fn()=>$calls->left($other,CallConsumer::Storefront),fn()=>EnomLiveCalls::reserve($enom, CallConsumer::Staff)] as $work){
    try{$work();$thrown=null;}catch(Throwable $error){$thrown=$error::class;}
    same(Illuminate\Database\QueryException::class,$thrown,'An unreadable ledger is not a limit');
}
Schema::rename('domains_live_reservations_unreadable',EnomLiveCallSchema::TABLE);
echo "Shared Live reservations preserve account lineage, provider isolation, UTC limits and checkout headroom.\n";
$nativeSuccessful=true;
