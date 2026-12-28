<?php
// Native staff review of the rules every registrar account follows; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';require __DIR__.'/Support/staff-tlds.php';
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\DomainSettings;
use Paymenter\Extensions\Servers\Domains\Catalogue\CatalogueFreshness;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Accounts;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\UnpaidHoldSetting;
use Paymenter\Extensions\Servers\Domains\Renewal\BillingCalendar;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\ReminderSchedules;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{AccountChecklist, BusinessSetting, SettingsInventory, SiteRules, StaffSettingsWrites};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
extract(commerceFixture(true));tldPanel();Carbon\Carbon::setTestNow($now);
[$enom,$silo]=[App\Models\Server::findOrFail($tlds[0]->server_id),App\Models\Server::findOrFail($tlds[1]->server_id)];
$cutoff = fn () => \Paymenter\Extensions\Servers\Domains\Contracts\Reads::renewalAutoPayCutoff('2027-10-18');
same(strtotime('2027-10-15T00:00:00Z'), $cutoff(), 'The earlier registrar limits a shared charge preview');
$bindings->setSales($silo->id, false);
same(strtotime('2027-10-17T00:00:00Z'), $cutoff(), 'An unused account cannot shorten the active registrar’s preview');
$bindings->setSales($silo->id, true);
$permissions=[Staff::VIEW,Staff::POLICY,Review::permission('renewal_billing')];
$u=staffUser($permissions);Auth::setUser($u);$writer=new StaffSettingsWrites($bindings);app()->instance(StaffSettingsWrites::class,$writer);
$review=static fn()=>fixtureRuleReview($u,'renewal_billing','Review renewal invoices');
$rules=static fn():array=>array_map(static fn(string $rule)=>SiteRules::read($rule),array_combine(array_keys(SiteRules::CHOICES),array_keys(SiteRules::CHOICES)));
$history=static fn(App\Models\Server $server):array=>array_values(array_filter(Review::historyRows($server),static fn(array $entry)=>in_array($entry['action'],array_intersect_key(Review::ACTIONS,SiteRules::CHOICES),true)));
$state=static fn():array=>[$rules(),$history($enom),$history($silo)];

// A new site has every rule set, and nothing an account still stores changes one.
$fresh=['price_freshness'=>48,'unpaid_hold'=>60,'renewal_billing'=>['issue'=>21,'due'=>7],'early_renewal'=>false,'late_renewal'=>false,'reminders'=>['enabled'=>true,'before'=>[1,3,7,30,60],'after'=>[3]],'registrar_privacy'=>['enom'=>'not_offered','namesilo'=>'included']];
same($fresh,$rules(),'A new site starts with every rule set');
foreach([$enom,$silo] as $server){
    foreach(['domains_issue_days'=>'90','domains_due_days'=>'45','domains_manual_renewals_enabled'=>'1','domains_unpaid_hold_minutes'=>'5','domains_price_freshness_hours'=>'24',
        'domains_transfer_creation_lock_days'=>'10','domains_enom_test_late_renewal'=>'{}'] as $key=>$value){$server->settings()->create(['key'=>$key,'type'=>'string','value'=>$value]);}
}
same($fresh,$rules(),'A key an account kept from before changes nothing');
same([['issue'=>21,'due'=>7],60,48,false],[BillingCalendar::timing(),UnpaidHoldSetting::minutes(),CatalogueFreshness::current()->hours,SiteRules::read('early_renewal')],'Invoices, unpaid orders, prices and early renewal read the site');

// One save through the form reaches both accounts, and each account's history keeps it.
$name=siteAction('renewal_billing');$open=static fn()=>Livewire::actingAs($u)->test(DomainSettings::class)->mountAction($name)->assertActionMounted($name);
$page=$open();$defaults=$page->get('mountedActions.0.data');
same([21,7],[(int)$defaults['issue_days'],(int)$defaults['due_days']],'The form opens with the saved days');
$page->setActionData(['issue_days'=>'30','due_days'=>'10','reason'=>'Move the renewal calendar after review'])->callMountedAction()->assertHasNoActionErrors()->assertNotified()->assertSet('mountedActions',[]);
same(['issue'=>30,'due'=>10],BillingCalendar::timing(),'setting.renewal-invoices: Every invoice reads the saved days');
foreach([$enom,$silo] as $server){
    same(1,count($history($server)),'One audit row per change on '.$server->name);$entry=$history($server)[0];
    same([$u->id,'completed','Move the renewal calendar after review',['issue'=>21,'due'=>7],['issue'=>30,'due'=>10]],
        [$entry['actor_id'],$entry['phase'],$entry['reason'],$entry['before']['renewal_billing'],$entry['after']['renewal_billing']],'registrar.history: The account history keeps who, why and both values');
}
fixtureSaveRule($u,'reminders',['before'=>'14','after'=>'2, 5']);
same(['enabled'=>true,'before'=>[14],'after'=>[2,5]],ReminderSchedules::read(),'setting.reminders: New reminder days keep the emails on');

// Replay of a used review refuses, and unchanged values refuse without a second audit row.
$saved=$state();
tldRefusal(fn()=>$writer->run(new Review($u->id,Review::ALL_ACCOUNTS,null,'renewal_billing',$defaults['review_key'],'Replay must refuse'),['issue_days'=>40,'due_days'=>10]),Review::CHANGED);
tldRefusal(fn()=>$writer->run($review(),['issue_days'=>'30','due_days'=>'10']),SiteRules::UNCHANGED);
// Bounds: each mutation of a valid submission refuses and leaves the rules and both histories untouched.
foreach([['issue_days'=>10],['issue_days'=>9],['issue_days'=>366],['due_days'=>BillingCalendar::MIN_DUE-1],['issue_days'=>-21],['issue_days'=>'21.5'],['due_days'=>'seven'],['issue_days'=>null],['due_days'=>[7]]] as $change){
    commerceReject(fn()=>$writer->run($review(),['issue_days'=>40,'due_days'=>10,...$change]));
}
$editor=staffUser(array_keys(Staff::permissions()));
commerceReject(fn()=>fixtureSaveRule($editor,'registrar_privacy',['registrar'=>'namesilo','privacy'=>'other']));
foreach([['price_freshness',['hours'=>CatalogueFreshness::MAX+1]],['unpaid_hold',['minutes'=>UnpaidHoldSetting::MIN-1]],['reminders',['before'=>'366']],['early_renewal',['on'=>'1']],['late_renewal',[]]] as [$rule,$data]){
    commerceReject(fn()=>fixtureSaveRule($editor,$rule,$data));
}
same($saved,$state(),'Refused values write nothing');
\Illuminate\Support\Facades\DB::transaction(fn()=>BusinessSetting::saveLocked(SettingsInventory::PRIVACY,['other'=>'included']));
$privacy=siteAction('namesilo_privacy');
$edit=static fn()=>Livewire::actingAs($editor)->test(DomainSettings::class)->mountAction($privacy)->assertActionMounted($privacy);
same('included',$edit()->get('mountedActions.0.data.privacy'),'Included by default');
$edit()->setActionData(['privacy'=>'not_offered'])->callMountedAction()->assertHasNoActionErrors()->assertNotified();
same('included',BusinessSetting::value(SettingsInventory::PRIVACY)['other']??null,'Editing NameSilo preserves another registrar’s choice');
same('not_offered',last($history($silo))['after']['registrar_privacy']['namesilo']??null,'History records the choice for the edited registrar');
same('not_offered',$edit()->get('mountedActions.0.data.privacy'),'A fresh form reads the saved choice');
foreach (['enom','namesilo'] as $key) {
    same(false,SiteRules::included($key,'com'),'setting.privacy: A new order gets no protection when not offered');
    $imported=new Domain(['registrar_key'=>$key,'tld'=>'com','provenance'=>'adopted']);
    foreach ([true,false] as $kept) {
        $imported->snapshot=['holding'=>['settings'=>['privacy'=>$kept]]];
        same($kept,\Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains::offersPrivacy($imported),'Imported entitlement controls the switch');
        same($kept,\Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains::storedFlag($imported,'privacy','privacy'),'Import keeps the observed value');
    }
    foreach ([true,false] as $on) {
        $ours=new Domain(['registrar_key'=>$key,'tld'=>'com','domain'=>'example.com','provenance'=>'native']);
        $ours->observation=['facts'=>\Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationProjection::section($ours,['operation_key'=>'observation','at'=>now()->format(DATE_ATOM),'facts'=>[]])+['privacy'=>$on]];
        same($on,\Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains::offersPrivacy($ours),'A domain that has protection keeps its switch');
    }
}
$edit()->setActionData(['privacy'=>'included'])->callMountedAction()->assertHasNoActionErrors();
Auth::setUser($u);
foreach([[365,364],[BillingCalendar::MIN_DUE+1,BillingCalendar::MIN_DUE]] as [$issue,$due]){$writer->run($review(),['issue_days'=>$issue,'due_days'=>$due]);same(['issue'=>$issue,'due'=>$due],BillingCalendar::timing(),'Calendar edge '.$issue.'/'.$due.' saves');}

// A form left open while someone else saves is refused. A save of another rule does not expire it.
$stale=$open();$writer->run($review(),['issue_days'=>50,'due_days'=>10]);$saved=$state();
$stale->setActionData(['issue_days'=>'40','due_days'=>'10','reason'=>'Stale page must refuse'])->callMountedAction()
    ->assertNotified();
same($saved,$state(),'A stale form writes nothing');
$kept=$open();fixtureSaveRule($u,'reminders',['on'=>false]);
$kept->setActionData(['issue_days'=>'40','due_days'=>'10','reason'=>'Another rule changed meanwhile'])->callMountedAction()->assertNotified();
same(['issue'=>40,'due'=>10],BillingCalendar::timing(),'A save of another rule leaves this form current');

// Reminders that are on while the site sends no mail say so on their own line. Only staff who can open the mail settings get the link.
$warned=static function(App\Models\User $reader,bool $on,bool $mailOff)use($u): array {
    if(SiteRules::on('reminders')!==$on){fixtureSaveRule($u,'reminders',['on'=>$on]);}config(['settings.mail_disable'=>$mailOff,'mail.from.address'=>'shop@example.test']);
    $page=new DOMDocument;@$page->loadHTML('<?xml encoding="utf-8" ?>'.Livewire::actingAs($reader)->test(DomainSettings::class)->html());$row=new DOMXPath($page);
    return [$row->query('//*[@data-piece="warning"][@data-domains-tone="warn"]')->length,$row->evaluate('string(//*[@data-piece="warning"]//a/@href)')];
};
$mail=App\Admin\Pages\Settings::getUrl(['tab'=>'mail::data::tab']);$admin=staffUser(['*']);
same([[1,$mail],[1,''],[0,''],[0,'']],[$warned($admin,true,true),$warned($u,true,true),$warned($admin,true,false),$warned($admin,false,true)],'A mail fault stands apart from the schedule and leads to its setting');
Auth::setUser($u);config(['settings.mail_disable'=>false]);

// Values that can't be read stop what depends on them until staff save new ones.
fixtureRules($enom,['due_days'=>BillingCalendar::MIN_DUE-1]);commerceReject(fn()=>BillingCalendar::timing());same(null,SiteRules::read('renewal_billing'),'An invalid calendar is reported, never repaired');
fixtureReminders(['before_days'=>'[366]']);same(null,ReminderSchedules::read(),'Unreadable days send no reminders');
$broken=Livewire::actingAs($u)->test(DomainSettings::class)->assertSuccessful()->mountAction(siteAction('reminders'));
same(null,$broken->get('mountedActions.0.data.before'),'Unreadable days have no invented default');
$broken->setActionData(['before'=>'7, 30','after'=>'3','reason'=>'Save new reminder days'])->callMountedAction()->assertNotified();
same(['before'=>[7,30],'after'=>[3]],array_intersect_key((array)ReminderSchedules::read(),['before'=>1,'after'=>1]),'New days replace the unreadable ones');

// Permission: no form without the action permission or policy, and the writer refuses a minted ticket.
$saved=$state();
foreach([[Staff::VIEW,Staff::POLICY],[Staff::VIEW,Review::permission('renewal_billing')]] as $reduced){
    $u->role->update(['permissions'=>$reduced]);
    Livewire::actingAs($u->fresh())->test(DomainSettings::class)->assertSuccessful()->assertActionDoesNotExist($name);
    commerceReject(fn()=>$writer->run($review(),['issue_days'=>60,'due_days'=>10]));
}
$u->role->update(['permissions'=>$permissions]);
$other=staffUser([Staff::VIEW,Staff::POLICY,Review::permission('processing')]);$valid=['issue_days'=>60,'due_days'=>10];$stamp=(string)Review::ruleStamp('renewal_billing');
commerceReject(fn()=>$writer->run(fixtureRuleReview($other,'renewal_billing'),$valid));
commerceReject(fn()=>$writer->run(new Review($u->id,Review::ALL_ACCOUNTS,null,'renewal_billing',Review::ticket($other->id,Review::ALL_ACCOUNTS,null,'renewal_billing',$stamp),'Ticket bound to another actor'),$valid));
commerceReject(fn()=>$writer->run(new Review($u->id,Review::ALL_ACCOUNTS,null,'renewal_billing',Review::ticket($u->id,Review::ALL_ACCOUNTS,null,'reminders',$stamp),'Ticket bound to another action'),$valid));
same($saved,$state(),'Denied submissions write nothing');

// Scheduled invoices follow the account's Registrar requests, on the account, domain and settings rows alike.
$writer->run($review(),$valid);
enomTestSite();
$switcher=staffUser([...$permissions,Review::permission('processing')]);$requests=setupAction('processing',(int)$enom->id);$binding=AccountBindings::binding(Account::where('server_id',$enom->id)->sole());
$page=static fn()=>Livewire::actingAs($switcher)->test(\Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount::class,['account'=>$enom->id])->mountAction($requests)->assertActionMounted($requests);
$shown=function()use($enom,$binding,$switcher):array {
    Auth::setUser($switcher);$account=Account::where('server_id',$enom->id)->sole();
    $rows=array_column(AccountChecklist::setup($account,['label'=>'Active','reason'=>null]),'value','label');
    return [(new Accounts($binding))->featureAccepted('renewal'),Accounts::renewalHold($account)===null,$rows[AccountChecklist::REQUESTS],isset($rows['Renewals'])];
};
$on=(bool)Account::where('server_id',$enom->id)->sole()->processing_enabled;
if(!$on){$page()->callMountedAction();}
same([true,true,'On',false],$shown(),'Requests on: renewals are sent and invoiced, with no row or choice of their own');
$page()->callMountedAction();same([true,false,'Off',false],$shown(),'Requests off: no renewal invoice goes out');
same(0,$enom->settings()->whereIn('key',['domains_enom_test_renewal','domains_billing_enabled'])->count(),'Nothing is saved for renewals');
echo "Site rules: defaults, both accounts, audit, bounds, replay, stale and permission refusals passed.\n";$nativeSuccessful=true;
