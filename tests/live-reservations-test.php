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
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLiveCallSchema;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLiveCalls;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\{ApiCallLimits, EnomLive, EnomSendRefused};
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
EnomLiveCalls::reserve($enom,new Money('0.000001','USD'));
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
same('2026-11-01',$calls->reserveCall($other, 'registerDomain', new Money('0.75','USD'), \Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer::Registration)[0],'A second provider uses the shared UTC reservation path');
same(['used'=>1,'spend_micros'=>750000],$calls->usage($other),'Providers with equal local identities keep separate counters');
same(['used'=>1, 'commands'=>['registerDomain'=>1], 'consumers'=>['Registration'=>1]], $calls->dailyCalls($other), 'The UTC ledger attributes each NameSilo call by command and consumer');
same(2,DB::table(EnomLiveCallSchema::TABLE)->count(),'Enom historical rows are retained alongside namespaced provider rows');
$sameAccount=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(Account::where('server_id',$other->serverId)->sole());$calls=new CallReservations($policy);
$refuses(fn()=>$calls->reserve($sameAccount,new Money('0.250001','USD')));
same(['used'=>1,'spend_micros'=>750000],$calls->usage($sameAccount),'A reconstructed binding cannot reset account spend');
$calls->reserve($sameAccount,new Money('0.25','USD'));
same(['used'=>2,'spend_micros'=>1000000],$calls->usage($other),'Reservations survive binding and service reconstruction');
$refuses(fn()=>$calls->reserve($other,new Money('0.000001','USD')));
$calls->reserve($other);$calls->reserve($sameAccount);$refuses(fn()=>$calls->reserve($other));
same(['used'=>4,'spend_micros'=>1000000],$calls->usage($other),'Calls and spend share an atomic cap; refusals refund nothing');
$clock->instant=$clock->instant->modify('+1 second');
same('2026-11-02',$calls->reserve($other),'UTC midnight starts the next day');
same(['used'=>1,'spend_micros'=>0],$calls->usage($other),'The new UTC day has independent usage');
same(3,DB::table(EnomLiveCallSchema::TABLE)->count(),'Prior-day usage remains durable');
try {
    CallReservations::withCheckoutHeadroom('namesilo','shared-local-account',static function()use($calls,$other):void {
        CallReservations::withCheckoutHeadroom('namesilo','shared-local-account',fn()=>$calls->reserve($other));
        $calls->reserve($other);
    });
    throw new LogicException('Background work spent checkout headroom');
}catch(ReadDeferred){} // A used-up share waits for the next UTC day rather than failing its read.
$calls->reserve($other);same(3,$calls->usage($other)['used'],'Nested headroom scopes restore after refusal');
$policy->allowed=false;$refuses(fn()=>$calls->reserve($other));$refuses(fn()=>$calls->usage($other));$policy->allowed=true;
foreach([['daily_call_cap'=>'4'],['daily_spend_limit_usd'=>'1e2'],['daily_spend_limit_usd'=>'-1.00']] as $bad){
    $saved=$policy->settings;$policy->settings=[...$saved,...$bad];$refuses(fn()=>$calls->reserve($other));$policy->settings=$saved;
}
$refuses(fn()=>$calls->reserve($other,new Money('0.01','EUR')));
$refuses(fn()=>$calls->reserve(new AccountBinding('namesilo',$other->serverId,Environment::Live,'wrong-local-account')));
$test=$account('namesilo','test-account','test');$refuses(fn()=>$calls->reserve($test));
DB::transaction(fn()=>$refuses(fn()=>$calls->reserve($other)));
same(['used'=>3,'spend_micros'=>0],$calls->usage($other),'Policy, currency, binding and transaction refusals consume no capacity');
// Historical account usage can predate the current server enrollment; no account rebinding is enabled here.
DB::table(EnomLiveCallSchema::TABLE)->insert(['account'=>hash('sha256',"namesilo\0live\0restored-local-account"),'day'=>'2026-11-02','used'=>3,'spend_micros'=>900000]);
$restored=$account('namesilo','restored-local-account');$restoredCalls=new CallReservations($policy);
same(['used'=>3,'spend_micros'=>900000],$restoredCalls->usage($restored),'A new local binding retains prior usage by stable identity');
$restoredCalls->reserve($restored,new Money('0.10','USD'));$refuses(fn()=>$restoredCalls->reserve($restored));
// The catalogue's narrower daily share is enforced by the same atomic reservation for either provider.
$cataloguePolicy=new class implements CallReservationPolicy {
    public function limits(AccountBinding $binding):array {return ['daily_call_cap'=>100,'daily_spend_limit_usd'=>'1.00'];}
};
foreach(['enom','namesilo'] as $provider){
    $identity='synthetic-catalogue-'.$provider;$catalogueBinding=$account($provider,$identity);
    $catalogueCalls=new CallReservations($cataloguePolicy);
    for($i=0;$i<25;$i++){$catalogueCalls->reserve($catalogueBinding);}
    same(25,$catalogueCalls->usage($catalogueBinding)['used'],'A catalogue group starts with five calls of our daily share available');
    $catalogueCalls->reserve($catalogueBinding); // a holding consumes capacity after the advisory snapshot
    $sent=0;
    $deferred=false;
    try{(static function()use($provider,$identity,$catalogueCalls,$catalogueBinding,&$sent):void {
        CallReservations::withCheckoutHeadroom($provider,$identity,static function()use($provider,$identity,$catalogueCalls,$catalogueBinding,&$sent):void {
            for($i=0;$i<5;$i++){
                CallReservations::withCheckoutHeadroom($provider,$identity,fn()=>$catalogueCalls->reserve($catalogueBinding));
                same(0,DB::transactionLevel(),'Synthetic Live physical send is outside database locks');$sent++;
            }
        },30);
    })();}catch(ReadDeferred){$deferred=true;}
    same([true,4],[$deferred,$sent],'Our atomic catalogue daily threshold refuses the extra '.$provider.' send');
    same(30,$catalogueCalls->usage($catalogueBinding)['used'],'Refused catalogue admission consumes no extra reservation');
    $catalogueCalls->reserve($catalogueBinding);
    same(31,$catalogueCalls->usage($catalogueBinding)['used'],'Ordinary '.$provider.' checkout keeps its full allowance after catalogue refusal');
    // Live catalogue reads go through the feed's own scope: thirty of the hundred calls, then only customer work.
    $share=\Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Offers::share($catalogueBinding,$identity);$read=0;
    try{for(;$read<31;$read++){$share(fn()=>$catalogueCalls->reserve($catalogueBinding));}}catch(CallRefused){}
    $catalogueCalls->reserve($catalogueBinding);
    same([30,62],[$read,$catalogueCalls->usage($catalogueBinding)['used']],'Live catalogue work uses only its share of calls, and customer work goes on');
}
// A login finds its own account. Another Live account whose identity can't be read, here an older one, stops no check of it.
$unreadable=$account('enom','unreadable-local-account');$second=$account('enom','second-local-account');
DB::table('domains_accounts')->where('server_id',$unreadable->serverId)->update(['stable_identity'=>'unreadable']);
config(['domains.enom_live.accounts.second-local-account'=>['fingerprint'=>$second->fingerprint,'daily_call_cap'=>1,'daily_spend_limit_usd'=>'1.00']]);
Account::withVerifiedBindingWrite(fn()=>Account::where('server_id',$second->serverId)->sole()->update(['live_site'=>'https://billing.example.com']));
same(CallReservations::day(),EnomLiveCalls::read('Second-Local-Account',\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ReadCommand::Balance),'A listed login reads beside an account that can’t be read');
same(1,(int)DB::table(EnomLiveCallSchema::TABLE)->where('account',hash('sha256','second-local-account'))->value('used'),'That read takes one call of its own daily limit');
// A lowered Live call cap counts for the next reservation, without resetting usage or the spend ceiling.
require_once __DIR__.'/Support/staff-tlds.php';
$staff=staffUser(['admin.domains.view','admin.domains.manage-policy',Review::permission('configure')]);
$capped=$account('enom','live-cap-uid');
Account::withVerifiedBindingWrite(fn()=>Account::where('server_id',$capped->serverId)->sole()->update(['live_site'=>'https://billing.example.com']));
config(['domains.enom_live.accounts.live-cap-uid'=>['fingerprint'=>$capped->fingerprint,'daily_call_cap'=>6,'daily_spend_limit_usd'=>'25.00']]);
EnomLiveCalls::reserve($capped);EnomLiveCalls::reserve($capped);
$ticket=Review::ticket($staff->id,$capped->serverId,null,'call_limits',Review::stamp($capped->serverId,null));
ApiCallLimits::save(new Review($staff->id,$capped->serverId,null,'call_limits',$ticket,'Adjust our Live runaway guard'),['day'=>1,'minute'=>3]);
$limit=null;try{EnomLiveCalls::reserve($capped);}catch(EnomSendRefused $error){$limit=$error->cause();}
same('call_cap_reached:1',$limit,'A lowered Live cap counts for the next reservation and names itself');
same(['25.00',2],[EnomLive::account($capped)['daily_spend_limit_usd'],(int)DB::table(EnomLiveCallSchema::TABLE)->where('account',hash('sha256','live-cap-uid'))->value('used')],
    'Lowering keeps the spend ceiling and never resets reservations');
// A day change after the conditional update must refuse while retaining that reservation.
DB::listen(static function($query)use($clock):void {
    if(str_starts_with($query->sql,'update')&&str_contains($query->sql,EnomLiveCallSchema::TABLE)){$clock->instant=$clock->instant->modify('+1 day');}
});
$refuses(fn()=>$calls->reserve($other));
same(4,(int)DB::table(EnomLiveCallSchema::TABLE)->where(['account'=>hash('sha256',"namesilo\0live\0shared-local-account"),'day'=>'2026-11-02'])->value('used'),'Rollover refusal retains the unsent reservation');
Schema::rename(EnomLiveCallSchema::TABLE,'domains_live_reservations_unreadable');
// A database error is an error, never a used-up limit.
foreach([fn()=>$calls->reserve($other),fn()=>$calls->usage($other),fn()=>$calls->headroomOpen($other),fn()=>$calls->catalogueAllowance($other),fn()=>EnomLiveCalls::reserve($enom)] as $work){
    try{$work();$thrown=null;}catch(Throwable $error){$thrown=$error::class;}
    same(Illuminate\Database\QueryException::class,$thrown,'An unreadable ledger is not a limit');
}
Schema::rename('domains_live_reservations_unreadable',EnomLiveCallSchema::TABLE);
echo "Shared Live reservations preserve account lineage, provider isolation, UTC limits and checkout headroom.\n";
$nativeSuccessful=true;
