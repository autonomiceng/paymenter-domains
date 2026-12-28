<?php
// Queue serialization, real observer and the native page cache require one isolated application.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/owner-records.php';
require_once __DIR__.'/Support/staff-panel.php';
require_once __DIR__.'/Support/notification-fixture.php';
use Illuminate\Support\Facades\{Artisan,Auth,Cache,DB,Queue};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain;
use Paymenter\Extensions\Servers\Domains\Jobs\SyncDomainRecords;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{
    DomainObservation, ObservationSchema,
};
ObservationSchema::install();[$d,$driver]=$holding(placeholderComFixtureName('staff-sync-placeholder.com'));
staffPanel();$actor=staffUser([Staff::VIEW,'admin.domains.manage']);Auth::setUser($actor);
$actor->update(['first_name'=>'Alex','last_name'=>'Admin']);
$observer=new DomainObservation($readBindings,$clock,new AccountReadBudget($clock),$ports);
app()->instance(DomainObservation::class,$observer);
Queue::swap(Queue::getFacadeRoot()->queue);
config(['queue.default'=>'database','queue.connections.database.retry_after'=>360,'cache.default'=>'database']);
Illuminate\Support\Facades\Schema::create('cache',function($t){$t->string('key')->primary();$t->mediumText('value');$t->integer('expiration');});
Illuminate\Support\Facades\Schema::create('cache_locks',function($t){$t->string('key')->primary();$t->string('owner');$t->integer('expiration');});
Cache::flush();
$page=Livewire\Livewire::actingAs($actor)->test(ViewDomain::class,['record'=>$d->id]);
$page->assertSee('Not read');
$clock->instant=$clock->now()->modify('+61 seconds');
$page->callAction('sync_now')->assertNotified('Sync queued')->assertSee('Sync in progress')->assertActionDisabled('sync_now');
$clock->instant=$clock->now()->modify('+31 seconds');
$page->call('pollManagement')->assertActionDisabled('sync_now');
expect(str_contains($page->html(),'wire:poll.10s.'),'A slow read stays under observation at the slower cadence');
same(1,DB::table('jobs')->count(),'One queued job');
// Sync now locks the account before the read work, the order scheduler discovery uses, so the two cannot deadlock.
$connection=DB::connection();$grammar=$connection->getQueryGrammar();$transactions=0;
Illuminate\Support\Facades\Event::listen(Illuminate\Database\Events\TransactionBeginning::class,static function()use(&$transactions):void{if(DB::transactionLevel()===1){$transactions++;}});
$trace=new class($connection,$transactions) extends Illuminate\Database\Query\Grammars\SQLiteGrammar {
    public array $reads=[];
    public function __construct($connection,private int &$transactions){parent::__construct($connection);}
    public function compileSelect(Illuminate\Database\Query\Builder $query){
        if($query->lock&&DB::transactionLevel()>0){$this->reads[]=[$this->transactions,$query->from];}
        return parent::compileSelect($query);
    }
};
$connection->setQueryGrammar($trace);
try{Artisan::call('queue:work',['--stop-when-empty'=>true,'--sleep'=>0,'--tries'=>1]);}finally{$connection->setQueryGrammar($grammar);}
$work=array_values(array_unique(array_column(array_filter($trace->reads,fn($r)=>$r[1]==='domains_observation_work'),0)));
expect($work!==[],'Sync now checks its read work under a lock');
foreach($work as $transaction){
    $tables=array_column(array_filter($trace->reads,fn($r)=>$r[0]===$transaction),1);
    expect(array_search('domains_accounts',$tables,true)!==false&&array_search('domains_accounts',$tables,true)<array_search('domains_observation_work',$tables,true),'Sync now locks the account before its read work');
}
same(0,DB::table('jobs')->count(),'Worker consumes the job');
same(0,DB::table('failed_jobs')->count(),'No failed queue job');
same(0,App\Models\Notification::where('user_id',$actor->id)->count(),'A first successful read only confirms records and stays out of the bell');
same($clock->now()->format(DATE_ATOM),$d->fresh()->last_synced_at->format(DATE_ATOM),'staff.sync: Worker advances saved domain facts');
$page->call('pollManagement')->assertSee('0 records');
// The real queued sync retains its staff identity.
$saved=$d->fresh()->observation;
same([[$actor->id,'Alex Admin'],[$actor->id,'Alex Admin']],array_map(fn(array $entry)=>[$entry['actor_id'],$entry['actor_name']??null],$saved['sync_history']),'Sync request and completion retain the acting staff member');
// A pre-read failure used to disappear into the notification inbox, leaving old facts with no page explanation.
$last=$d->fresh()->last_synced_at->format(DATE_ATOM);
DB::table('extensions')->where('id',$d->server_id)->update(['enabled'=>false]);
same(true,SyncDomainRecords::enqueue($actor->id,$d->fresh()),'A second explicit sync can queue after completion');
Artisan::call('queue:work',['--stop-when-empty'=>true,'--sleep'=>0,'--tries'=>1]);
same("Couldn't sync domain",App\Models\Notification::where('user_id',$actor->id)->latest('id')->value('title'),'The job runs and records its failed read');
same($last,$d->fresh()->last_synced_at->format(DATE_ATOM),'A failed read preserves the last successful sync time');
$page->call('pollManagement')->assertSee("Couldn't sync domain")->assertSee('Check the registrar account, then try Sync now again.');
// Manual Sync now parks only idle scheduled reads when the domain is outside this account.
DB::table('extensions')->where('id',$d->server_id)->update(['enabled'=>true]);
// The completed registration already queued this holding's scheduled read.
$work=DB::table('domains_observation_work')->where(['server_id'=>$d->server_id,'account_fingerprint'=>$d->account_fingerprint,
    'domain_id'=>$d->id,'generation'=>$d->authority_generation,'phase'=>\Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingObservationWork::phase($d->fresh())])->sole()->id;
DB::table('domains_observation_work')->where('id',$work)->update(['safe_code'=>'refreshed','due_at'=>$clock->now()->getTimestamp()+86400]);
$observation->fault='owner';$clock->instant=$clock->now()->modify('+61 seconds');
$page->call('pollManagement')->callAction('sync_now')->assertNotified('Sync queued');
Artisan::call('queue:work',['--stop-when-empty'=>true,'--sleep'=>0,'--tries'=>1]);
$page->call('pollManagement')->assertActionVisible('check_departure')->assertActionHidden('sync_now');
same('departure_registry',DB::table('domains_observation_work')->where('id',$work)->value('safe_code'),'Manual absence schedules registry evidence before the automatic recheck');
// An ownership read can finish with drift. That is an outcome, not a successful record sync.
$observation->fault='';$observation->expiryYears=2;$clock->instant=$clock->now()->modify('+61 seconds');
$page->call('pollManagement')->callAction('check_departure')->assertHasNoActionErrors();
Artisan::call('queue:work',['--stop-when-empty'=>true,'--sleep'=>0,'--tries'=>1]);
$page->call('pollManagement')->assertSee('Sync needs a check')->assertDontSee('Sync in progress')->assertActionEnabled('sync_now');
same('Sync needs a check',SyncDomainRecords::result($d->fresh())['title'],'Unresolved registrar facts cannot claim Domain synced');
$check=App\Models\Notification::where('title','Sync needs a check')->where('url',route('filament.admin.resources.domains.view',['record'=>$d->id]))->sole();
// An owned read with no expiry cannot settle the expiry mismatch.
$observation->fault='no_expiry';$clock->instant=$clock->now()->modify('+61 seconds');$observer->run($d->id);
same(null,$d->fresh()->observation['facts']['expiry']??null,'The registrar read reported no expiry');
same(null,$check->fresh()->read_at,'A read without an expiry leaves Sync needs a check unread');
$observation->fault='';$observation->expiryYears=null;$clock->instant=$clock->now()->modify('+61 seconds');same('refreshed',$observer->run($d->id),'The registrar facts match the saved domain again');
expect($check->fresh()->read_at!==null,'A later complete read without the mismatch marks Sync needs a check read');
// The observer reads all contact fields, including an explicitly blank email.
$binding=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$d->server_id)->sole());
$reader=new \Paymenter\Extensions\Servers\Domains\Registrars\Enom\ObservationReader($binding,$exchange);
$observer=new DomainObservation($readBindings,$clock,new AccountReadBudget($clock),observationReader:fn()=>$reader);
app()->instance(DomainObservation::class,$observer);
$observation->nameservers=$state->ns;
$state->contacts=array_fill_keys(['registrant','admin','tech','auxbilling'],['FirstName'=>'Synthetic','LastName'=>'Staff','Address1'=>'1 Example Street','City'=>'Portland','StateProvince'=>'OR','PostalCode'=>'97201','Country'=>'US','EmailAddress'=>'synthetic@example.com','Phone'=>'+1.5035550123']);
$state->contacts['registrant']['EmailAddress']='';
// Finish the real job after the poll starts, just as the page checks whether it can stop.
// The response that removes the poll must already include the new facts.
$clock->instant=$clock->now()->modify('+61 seconds');
$page->call('pollManagement')->callAction('sync_now')->assertNotified('Sync queued');
expect(str_contains($page->html(),'wire:poll.'),'The button starts following its queued read');
$clock->instant=$clock->now()->modify('+6 seconds');
$job=Queue::connection()->pop();
Illuminate\Support\Facades\Event::listen(Illuminate\Cache\Events\RetrievingKey::class,static function($event)use(&$job){
    if ($job && str_ends_with($event->key,':pending')) {
        $running=$job; $job=null;
        $cache=\Paymenter\Extensions\Servers\Domains\Support\AccountPageReads::class;
        $pageReads=request()->attributes->get($cache); $cache::end();
        try { $running->fire(); } finally { request()->attributes->set($cache,$pageReads); }
    }
});
$page->call('pollManagement')->assertSuccessful();
same(null,$job,'The worker finished at the pending check');
same('Domain synced',SyncDomainRecords::result($d->fresh())['title'],'The read succeeded');
if (str_contains($page->html(),'wire:poll.')) { $page->call('pollManagement'); }
expect(!str_contains($page->html(),'wire:poll.'),'A finished read leaves no idle poll');
same($clock->now()->getTimestamp(),$page->instance()->getRecord()->last_synced_at->getTimestamp(),'The final render has the worker’s saved facts');
same(['success'],array_column(fixtureNotifications(),'status'),'The initiating page confirms completion once');
$page->call('pollManagement');
same([],fixtureNotifications(),'Further refreshes never repeat the confirmation');
$nativeSuccessful=true;echo "Native database worker refreshes saved facts and the open staff page.\n";
