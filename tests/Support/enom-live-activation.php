<?php
// The installed switch, its encrypted approval and native billing share one transaction. A turn-on reads the balance and sends nothing else.
// Every provider fact below is synthetic OFFLINE test input, never a registrar's answer.
// MIT, Copyright (c) 2026 Autonomic Engineering.
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Data\Action;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountReadBudget, LiveApproval, HistoryAcceptances};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Accounts;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\LoginRefused;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
$on=['enabled'=>true,'confirmed'=>true];$off=['enabled'=>false,'confirmed'=>true];
$beforeWire=count($GLOBALS['enomWire']['forms']);
$sends=static fn():bool=>Account::where('server_id',$server->id)->sole()->processing_enabled;
$saved=static fn():array=>[$sends(),$server->settings()->where('key',LiveApproval::KEY)->exists()];
$problems=static fn():int=>count(LiveApproval::problems($a->fresh(),LiveApproval::features($binding)));
// Each refusal below has one cause and saves neither the approval nor On.
$refused=static function(string $why,?callable $work=null)use($write,$on,$saved):void {
    $before=$saved();
    try{$work?$work():$write('processing',$on);throw new LogicException($why.' must refuse');}catch(DomainException){}
    same($before,$saved(),$why.' saves nothing');
};
\Paymenter\Extensions\Servers\Domains\Operations\FairDueScan::save('operation',0,['finished_at'=>$clock->now()->getTimestamp()]);
same(1,$problems(),'Only the registrar’s dated answer is missing');$refused('A missing dated answer');
// These are deliberately labeled synthetic and installed only in this socket-free fixture.
$syntheticEvidence=['fingerprint'=>$binding->fingerprint,'site'=>'https://billing.example.com','confirmed_on'=>'2026-10-20','reference'=>'OFFLINE synthetic Enom answer',
    'sha256'=>hash('sha256','OFFLINE synthetic Enom answer'),'currency'=>'USD','complete_history'=>true,
    'history'=>['registration'=>['timezone'=>'America/Los_Angeles','lag'=>60,'retention'=>86400],'renewal'=>['timezone'=>'America/Los_Angeles','lag'=>60,'retention'=>86400]]];
// A row as well as config: a global setting save reloads config('settings') when the next request ends.
App\Models\Setting::updateOrCreate(['key'=>'tickets_disabled','settingable_type'=>null,'settingable_id'=>null],['value'=>true,'type'=>'boolean']);
$accountConfig['evidence']=$syntheticEvidence;config(['domains.enom_live.accounts'=>['live-uid'=>$accountConfig],'settings.tickets_disabled'=>true,'domains.support_url'=>null]);
same(1,$problems(),'Only the support contact is missing');$refused('No support contact');
config(['domains.support_url'=>'https://support.example.com']);same(0,$problems(),'The account is ready');
// Missing daily limits need no call. With no current balance either, the row, the dialog and the refusal all name the missing setting, and no balance is read.
$limits='Set daily_call_cap and daily_spend_limit_usd for this account in domains.enom_live.accounts in the server config.';$observed=DB::table('domains_accounts')->where('server_id',$server->id)->value('balance_observation');
config(['domains.enom_live.accounts.live-uid.daily_call_cap'=>null]);DB::table('domains_accounts')->where('server_id',$server->id)->update(['balance_observation'=>null]);$limitWire=count($GLOBALS['enomWire']['forms']);
$refused('Missing daily limits',static function()use($write,$on,$server,&$said):void {
    try{$write('processing',$on);}catch(DomainException $e){$said=Paymenter\Extensions\Servers\Domains\Admin\Actions\SettingsRefusals::refusal($e,'processing',[],(int)$server->id);throw $e;}
});
same([$limits,$limits,$limits,$limitWire],[LiveApproval::problems($a->fresh(),LiveApproval::features($binding))[0]??null,Paymenter\Extensions\Servers\Domains\Staff\Settings\AccountChecklist::turnOn($a->fresh()),$said,count($GLOBALS['enomWire']['forms'])],
    'Missing daily limits come before the balance in the row, the dialog and the refusal, and send nothing');
DB::table('domains_accounts')->where('server_id',$server->id)->update(['balance_observation'=>$observed]);config(['domains.enom_live.accounts'=>['live-uid'=>$accountConfig]]);
$GLOBALS['enomWire']['initFail']=true;$refused('A failed balance read');$GLOBALS['enomWire']['initFail']=false;
// The dialog belongs to the person who opened it, and turning a Live account on keeps its own right.
$dialog=static fn(App\Models\User $actor,?App\Models\User $opener=null)=>new Review($actor->id,$server->id,null,'processing',
    Review::ticket(($opener??$actor)->id,$server->id,null,'processing',Review::stamp($server->id,null)),'Turn synthetic requests on');
$other=staffUser(array_keys(Staff::permissions()));
$refused('Another person’s dialog',static fn()=>$settings->run($dialog($other,$staff),$on));
$limited=staffUser(array_values(array_diff(array_keys(Staff::permissions()),[Review::permission('activate')])));
Auth::setUser($limited);$refused('A missing right',static fn()=>$settings->run($dialog($limited),$on));Auth::setUser($staff);
// A refused History entry undoes the approval and On: the second entry is the save itself.
$failAudit=true;$auditInserts=0;
DB::connection()->beforeExecuting(static function(string $sql)use(&$failAudit,&$auditInserts):void {
    if($failAudit&&str_starts_with($sql,'insert into "'.Paymenter\Extensions\Servers\Domains\Audit\Audit::TABLE.'"')&&++$auditInserts===2){throw new DomainException('Synthetic audit append refusal');}
});
try{$refused('A refused History entry');}finally{$failAudit=false;}
same(3,$auditInserts,'History keeps the request and the refusal around the save that rolled back');
// The real switch on the page, one click and its confirmation.
$switch=setupAction('processing',(int)$server->id);
Livewire::actingAs($staff)->test(Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount::class,['account'=>$server->id])
    ->mountAction($switch)->assertActionMounted($switch)->callMountedAction()->assertHasNoActionErrors();
expect(LiveApproval::current($binding)&&$sends(),'The switch saves the approval and turns requests on');
// On only while the site lists the account, as a send is.
config(['domains.enom_live.accounts'=>[]]);$unlisted=$sends();config(['domains.enom_live.accounts'=>['live-uid'=>$accountConfig]]);
same([false,true],[$unlisted,$sends()],'An account taken off the site’s Live list reads off until it is listed again');
same(60,HistoryAcceptances::load($binding,Action::Register)->lagSeconds,'Turning on saves the registration history rule from the dated answer');
// Changes and renewals follow the switch. Transfers stay off without their own dated answer.
expect((new Accounts($binding))->featureAccepted('management'),'With Registrar requests on, changes are sent with nothing else asked');
$account=static fn()=>Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$server->id)->sole();
same([true,true,false],[(new Accounts($binding))->featureAccepted('renewal'),Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Accounts::renewalHold($account())===null,(new Accounts($binding))->featureAccepted('transfer')],
    'Renewals and their invoices turn on with requests, transfers stay off');
// The approval can't be read: that is a failure, not a paused account.
$failRead=false;DB::connection()->beforeExecuting(static function(string $sql)use(&$failRead):void {if($failRead){throw new PDOException('Synthetic lost connection');}});
$row=$account();$hold=static fn()=>Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Accounts::renewalHold($row);
same(null,$hold(),'A sending account holds no renewal invoice');
$failRead=true;try{$answer=$hold();}catch(PDOException){$answer='thrown';}finally{$failRead=false;}
same('thrown',$answer,'A database error is thrown, never read as Paused');
config(['domains.enom_live.accounts'=>[]]);same(Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalHold::Connection,$hold(),'Requests saved on without a standing approval: the approval is the reason, not the switch');
config(['domains.enom_live.accounts'=>['live-uid'=>$accountConfig]]);
same(60,HistoryAcceptances::load($binding,Action::Renew)->lagSeconds,'Turning on saves the renewal history rule from the dated answer');
same(0,$server->settings()->whereIn('key',['domains_enom_live_renewal','domains_billing_enabled'])->count(),'Nothing else is saved for renewals');
$late=Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLateRenewal::class;
expect(!$late::available($binding),'Turning requests on cannot replace late-renewal evidence');
fixtureRules($server,['late_renewal'=>true]);expect(!$late::accepted($binding),'The site switch never replaces the account evidence');fixtureRules($server,['late_renewal'=>false]);
$syntheticLate=['contract'=>$late::CONTRACT,'reference'=>'OFFLINE synthetic late answer','sha256'=>hash('sha256','OFFLINE synthetic late answer'),
    'verified_at'=>'2026-10-20T12:00:00+00:00','expiry_timezone'=>'America/Los_Angeles','deadline'=>'expiry_plus_delete_day','price'=>'getextendinfo_check_renewal'];
config(['domains.enom_live.accounts.live-uid.late_renewal_evidence'=>$syntheticLate]);
expect($late::available($binding)&&!$late::accepted($binding),'Supported synthetic evidence still requires the site switch');
fixtureRules($server,['late_renewal'=>true]);expect($late::accepted($binding),'The site switch and the account evidence allow late renewal together');
config(['domains.enom_live.accounts.live-uid.late_renewal_evidence'=>null]);expect(!$late::accepted($binding),'Removed evidence refuses Live late renewal while the site switch is on');
fixtureRules($server,['late_renewal'=>false]);
// Off needs no check: a worker that stopped, a missing answer and an account that can't be read all still pause.
$write('publish',[],$tld->id);$stale=$dialog($staff);
\Paymenter\Extensions\Servers\Domains\Operations\FairDueScan::save('operation',0,['finished_at'=>$clock->now()->getTimestamp()-901]);
config(['domains.enom_live.accounts.live-uid.evidence'=>null]);$savedIdentity=Account::where('server_id',$server->id)->sole()->getRawOriginal('stable_identity');
DB::table('domains_accounts')->where('server_id',$server->id)->update(['stable_identity'=>'broken ciphertext']);
$write('processing',$off);expect(!$sends(),'Off works with nothing ready');
DB::table('domains_accounts')->where('server_id',$server->id)->update(['stable_identity'=>$savedIdentity]);config(['domains.enom_live.accounts'=>['live-uid'=>$accountConfig]]);
// On again is a fresh approval, so it waits for the worker. A dialog opened before the pause is stale.
$refused('A stopped worker');
\Paymenter\Extensions\Servers\Domains\Operations\FairDueScan::save('operation',0,['finished_at'=>$clock->now()->getTimestamp()]);
$refused('A dialog opened before the last change',static fn()=>$settings->run($stale,$on));
AccountReadBudget::saveLoginRefused($binding,LoginRefused::KEY);
$write('processing',$on);expect($sends()&&(new Accounts($binding))->featureAccepted('renewal')&&(new Accounts($binding))->featureAccepted('management'),'Off and on again keeps the other switches');
same(null,AccountReadBudget::loginRefused((int)$server->id),'The balance read that passed while turning on ends the pause of a refused login, so reads go on');
// Turning requests on invalidated the old publication.
$write('publish',[],$tld->id);
same(['GetBalance'],array_values(array_unique(array_column(array_slice($GLOBALS['enomWire']['forms'],$beforeWire),'Command'))),'The page, refusals and turn-ons read the balance and send nothing else');
