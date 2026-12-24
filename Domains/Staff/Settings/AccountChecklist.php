<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Settings;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\{DomainDecisions, DomainQueries};
use App\Admin\Pages\Settings;
use Filament\Actions\Action;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\WhatYouSell;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\{DomainResource,TldResource};
use Paymenter\Extensions\Servers\Domains\Admin\Resources\TldResource\Pages\SetUpSales;
use Paymenter\Extensions\Servers\Domains\Catalogue\{
    CatalogueFreshness, Facts, Intent, StaffCatalogue,
};
use Paymenter\Extensions\Servers\Domains\Admin\Actions\SettingsActions;
use Paymenter\Extensions\Servers\Domains\Admin\Support\{NativeEditorNotice, PricingEditorNotice, Sheet};
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\{TldFacts, TldTerms};
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeServiceRefusal;
use Paymenter\Extensions\Servers\Domains\Installation\Registry;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\{NativeServerGuard, RuntimePorts};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, EnomLiveActivation, LiveActivation};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain,Operation,Price};
use Paymenter\Extensions\Servers\Domains\Presentation\{AccountStatus,Fact,Missing,Reader,StaffTime};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\LateRenewal;
use Paymenter\Extensions\Servers\Domains\Data\AccountBinding;
use Paymenter\Extensions\Servers\Domains\Money\Native\NativePaidHooks;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
/** Rows for a registrar account's sections and System checks.
 * A row is {label, value (null = Missing), tone, cause, help, action}; a cause shows under its value.
 * action names a SettingsActions setup action. A value of On or Off shows as a switch. */
final class AccountChecklist
{
    /** The worker runs every minute; no run for this long means it stopped. */
    public const WORKER_STALE_SECONDS=900;
    public const TRANSFER_LABEL='Transfers (Experimental)';
    private const PRICES='Prices sync daily. If updates stop, check the scheduler and background worker.';
    private const PAYMENTS='Starts domain orders when an invoice is paid. If it fails, restart the queue worker.';
    private const EDITOR='Adds the domain fields and warnings to Paymenter’s service page. If it fails, update Paymenter or Domains.';
    private const WORKER='Runs background work every minute: sending orders, retries and domain checks. If it stops, start the scheduler and the queue worker.';
    private const NOT_YET='Not available yet';
    private const TRANSFERS='Lets customers move a domain here with an auth code, for TLDs with Transfers on in TLDs & pricing. Orders must be on too.';
    private const RENEWALS='Can issue renewal invoices, use customer credit, try saved Auto Pay and send paid renewals. Off: no new invoices. Issued invoices stay payable, and paid renewals wait.';
    private const MANAGEMENT='Sends changes to DNS records, nameservers and contact details to the registrar. Off: those changes are not sent.';
    private static function row(string $label,?string $value,?string $tone=null,string|Htmlable|null $cause=null,?string $action=null,?string $help=null): array
    { return compact('label','value','tone','cause','action','help'); }
    private static function unavailable(string $label,string $why): array { return self::row($label,self::NOT_YET,null,null,null,$why); }
    /** Staff can't change the site config, so a row says who can. release-runbook.md lists what the site admin sets. */
    private static function siteOff(Account $a): string
    { return ($a->environment==='live'?'Live sales are not set up on this site yet.':'This site does not offer this yet.').' Your site admin can turn it on.'; }
    /** @return list<array> */
    public static function setup(Account $a,array $status,?StaffCatalogue $offers=null, ?\Closure $sales=null): array
    {
        $check='Tests the saved login with the registrar.';
        // One connection problem stops every request. The page's notice says it once, so no row repeats it.
        $paused=$status['paused']??false;
        $connection=$paused?[...self::row('API connection','Last worked '.StaffTime::at($at=RegistrarFacts::lastWorked($a)),null,null,$status['act']?'probe':null,$check),'fact'=>Fact::date($at,Reader::Staff,'Last worked')]:match($status['label']){AccountStatus::SET['connection_failed'][0]=>self::row('API connection','Connection failed','danger',$status['reason'],'probe',$check),
            AccountStatus::SET['not_connected'][0]=>self::row('API connection','Not connected','gray',$status['reason'],'configure',$check),
            default=>self::row('API connection','OK','success',null,'probe',$check)};
        try { $binding=AccountBindings::binding($a); } catch (\Throwable) { $binding=null; }
        $tlds=self::tlds($a,$binding,$offers,$sales,$paused);
        $rows=[$connection,$tlds,self::prices($a,$binding),self::orders($a,$paused)];
        $gates=app(RuntimePorts::class)->acquisitionGates($a);
        $off=fn(?bool $gate)=>match(true){$gate===null=>'Not set up on this site yet. See System checks.',default=>self::siteOff($a)};
        // Off on this site stops transfers too, and the notice already says who can turn it on. A refused login leaves the switch and its own step.
        $rows[]=$paused&&!$status['act']?[...self::row(self::TRANSFER_LABEL,'Paused',null,null,null,self::TRANSFERS),'quiet'=>true]:self::transfers($a,$binding,$gates['transfer'],$off);
        $settings=$binding?RegistrarRegistry::settings($binding):null;
        foreach(['renewal'=>['Renewals',self::RENEWALS],'management'=>['DNS, nameservers and contacts',self::MANAGEMENT]] as $key=>[$label,$help]){
            $switch=$switches[$key]=$settings?->switch($key);
            $row=match(true){
                $switch===null=>[...self::unavailable($label,$help),'cause'=>'Restore the API connection first.'],
                !$switch['available']=>self::unavailable($label,self::siteOff($a)),
                default=>self::writeSwitch($a,$label,$key,$switch['on'],$help)};
            $rows[]=$key==='management'&&$switch!==null&&($switch['available']||!$paused)?[...$row,'cause'=>$row['cause']??($paused?null:self::managementLine($a)),'help'=>$help]:$row;
        }
        if($binding!==null&&($late=self::lateRenewal($a,$binding))!==null){$rows[]=$late;}
        if($binding!==null&&$a->environment==='live'&&!self::transfersAnswered($binding)){$rows[]=self::answer($a,'Transfers');}
        return $rows;
    }
    /** The registrar's reply the site admin still owes this account, named by the row's label. It stops its own feature only, so it is a System check and the switch stays available. */
    private static function answer(Account $a,string $label): array
    { return [...self::row($label,'Not set','warning',LiveActivation::replyMissing(TldFacts::registrar($a->registrar_key))),'check'=>true]; }
    /** False for a Live account whose recorded reply says nothing about transfers. True when it does, or with no reply at all: the switch says that. */
    private static function transfersAnswered(AccountBinding $b): bool
    {
        $engine=EnomLiveActivation::engine($b);
        try{$e=$engine->evidence($b);}catch(\DomainException){return true;}
        try{$engine->history($b,$e,'transfer');return true;}catch(\DomainException){return false;}
    }
    /** A Live account the site's list of Live accounts doesn't name. Its site admin adds it by the Live account ID. */
    public static function unlisted(Account $a): bool
    {
        if($a->environment!=='live'){return false;}
        $listed=config('domains.'.$a->registrar_key.'_live.accounts');
        return !collect(is_array($listed)?$listed:[])->contains('fingerprint',$a->account_fingerprint);
    }
    /** The site allows late renewal and this account can't do it yet, with why. Null when it can, or while the site rule is off. */
    private static function lateRenewal(Account $a,AccountBinding $binding): ?array
    {
        if(!SiteRules::on('late_renewal')){return null;}
        if(!RegistrarRegistry::lateRenewal($a->registrar_key)){return self::row('Late renewal','Not supported by this registrar');}
        if(LateRenewal::chargeChanged($binding->registrarKey,$binding->fingerprint)){
            return self::row('Late renewal','Paused',null,\Paymenter\Extensions\Servers\Domains\Staff\Requests\Labels::reason('actual_charge_changed'));
        }
        if(RegistrarRegistry::settings($binding)->lateRenewalAvailable()){return null;}
        return RegistrarRegistry::settings($binding)->purchaseAccepted('renewal')?self::answer($a,'Late renewal'):self::row('Late renewal','Paused',null,'Turn on Renewals first.');
    }
    /** Live stays off until activation; sent transfers keep reconciling after revocation. */
    private static function transfers(Account $a,?object $binding,?bool $gate,\Closure $off): array
    {
        if($a->environment==='live'&&$binding===null){return [...self::unavailable(self::TRANSFER_LABEL,self::TRANSFERS),'cause'=>'Restore the API connection first.'];}
        $switch=$binding===null?null:RegistrarRegistry::settings($binding)->switch('transfer');
        if($a->environment==='live'){
            if(!$switch['available']){return self::unavailable(self::TRANSFER_LABEL,self::siteOff($a));}
            return self::writeSwitch($a,self::TRANSFER_LABEL,'transfer',$switch['on'],'Lets customers move a domain here with an auth code, for TLDs with Transfers on in TLDs & pricing. Orders must be on too.');
        }
        if($switch!==null&&$switch['available']){$on=$switch['on'];return self::row(self::TRANSFER_LABEL,$on?'On':'Off',$on?'success':null,self::transferCause($on),'test_transfer',self::TRANSFERS);}
        $help=match(true){$a->registrar_key!=='enom'=>self::siteOff($a),$binding===null=>'Restore the API connection first.',
            config('domains.enom_identity.environment')!=='test'=>'Set domains.enom_identity.environment to test in the site config, then reload this page.',
            config('domains.enom_catalogue.enabled')!==true=>'Set domains.enom_catalogue.enabled to true in the site config, then reload this page.',
            default=>'Set domains.enom_writes.transfer to true in the site config, then turn on Transfers here.'};
        return $gate===true?self::row(self::TRANSFER_LABEL,'On','success',self::transferCause(true),null,self::TRANSFERS):self::unavailable(self::TRANSFER_LABEL,$help);
    }
    private const OFF='Turned off by staff.';
    private const REQUESTS_FIRST='Turn Registrar requests on first.';
    private static function transferCause(bool $on): ?string
    {
        return $on?null:self::OFF;
    }
    /** A Live feature needs Registrar requests approved first. Renewals also start invoices, so a bad calendar stops them turning on. */
    private static function writeSwitch(Account $a,string $label,string $key,bool $on,string $help): array
    {
        $live=$a->environment==='live';$action=($live?'live_':'test_').$key;
        $row=self::paused($a,match(true){$on=>self::row($label,'On','success',$key==='transfer'?self::transferCause(true):null,$action,$help),
            $live&&!EnomLiveActivation::current(AccountBindings::binding($a))=>self::row($label,'Off',null,self::REQUESTS_FIRST,null,$help),
            $key==='renewal'&&SiteRules::read('renewal_billing')===null=>self::row($label,'Off',null,'Renewal billing is paused. Save the invoice days in Domains > Settings first.',null,$help),
            default=>self::row($label,'Off',null,$key==='transfer'?self::transferCause(false):null,$action,$help)});
        return $row;
    }
    /** Why DNS, nameservers and contacts changes are paused, first closure first: 'setup' (site or account setup), 'requests' (a Live account
     * not turned on), then 'off' (the switch). A saved On can outlive the first two. Null only when changes are sent; a failed read ('unread') never is. */
    public static function managementPause(Account $a): ?string
    {
        try{$b=AccountBindings::binding($a);$settings=RegistrarRegistry::settings($b);
            return match(true){$settings->managementAccepted()=>null,!$settings->managementEnabled()=>'setup',
                $a->environment==='live'&&!EnomLiveActivation::current($b)=>'requests',default=>'off'};}catch(\Throwable){return 'unread';}
    }
    /** A pause only the site admin can lift, as [cause, fix] for a sentence that says why nothing was sent. */
    public const SITE_PAUSES=['setup'=>['changes are paused by site or account setup','ask your site admin to check setup'],'unread'=>['management readiness could not be read','ask your site admin to check setup']];
    /** The DNS row's line. The row already says Off, so staff who can turn it on only read who turned it off. */
    private static function managementLine(Account $a): ?string
    {
        return match($pause=self::managementPause($a)){null=>null,'requests'=>self::REQUESTS_FIRST,
            'off'=>Staff::can(Staff::POLICY)&&Staff::can(StaffSettingsReview::permission(($a->environment==='live'?'live_':'test_').'management'))?self::OFF:'Ask staff who manage registrar settings to turn this on.',
            default=>ucfirst(self::SITE_PAUSES[$pause][0]).'. '.ucfirst(self::SITE_PAUSES[$pause][1]).'.'};
    }
    /** One switch stops or starts every registrar request on this account, and on a Live account turning it on is the approval.
     * Off names what blocks it, or what Off means. On has no next step, so it skips the setup checks, which can build the order runtime. */
    private static function orders(Account $a,bool $paused): array
    {
        $on=(bool)$a->processing_enabled;
        return self::paused($a,self::row(self::REQUESTS,$on?'On':'Off',$on?'success':null,$on||$paused?null:self::blocked($a)??'Sales pause. Unsent orders, renewals and changes wait.','processing','Covers registrations, transfers, renewals and changes to DNS, nameservers and contacts. Balance and price checks continue when requests are off.'));
    }
    public const REQUESTS='Registrar requests';
    /** The turn-on dialog: what stops a Live account, or its money line, then what returns to the queue when something waits.
     * A TEST account spends nothing, so with nothing waiting its dialog has no body. */
    public static function turnOn(Account $a): ?string
    {
        $money=null;
        if($a->environment==='live'){
            try{if(($stops=self::blocked($a))!==null){return $stops;}$money=EnomLiveActivation::charges($a,self::transfersAnswered(AccountBindings::binding($a)));}catch(\DomainException $refused){return $refused->getMessage();}
        }
        // Unsent work: queued for a worker, or a paid order held while requests were off.
        $waits=Operation::where('server_id',$a->server_id)->where(fn($q)=>$q->where('state','queued')->orWhere(fn($q)=>$q->where('state','held')->where('safe_code','processing')))->exists();
        return implode(' ',array_filter([$money,$waits?'Waiting orders, renewals and changes return to the queue.':null]))?:null;
    }
    /** The first thing that stops this account turning on: a copied site, a Live account the site doesn't list, then the words the writer refuses with. Null when nothing does. */
    public static function blocked(Account $a): ?string
    {
        try{
            if(($copy=LiveActivation::copyStops($a))!==null){return $copy;}
            if(self::unlisted($a)){return LiveActivation::UNLISTED;}
            if($a->environment==='live'){return EnomLiveActivation::problems($a,EnomLiveActivation::features(AccountBindings::binding($a)))[0]??null;}
            return app(AccountBindings::class)->configurationAvailable((int)$a->server_id)?StaffSettingsWrites::processingBlocker($a):LiveActivation::loginRefused($a->registrar_key);
        }catch(\PDOException $error){throw $error;}catch(\Exception){return LiveActivation::loginRefused($a->registrar_key);}
    }
    /** An Off feature needs attention when this account already manages domains. The row keeps its one line;
     * pausedChecks() lists the domains in System checks. No settings change here. */
    private static function paused(Account $a,array $row): array
    {
        if($row['value']!=='Off'||in_array($row['label'],[self::TRANSFER_LABEL],true)){return $row;}
        $domains=Domain::where('server_id',$a->server_id)->where('billing_managed',true);$count=$domains->count();
        if($count>0){$row['paused']=['count'=>$count,'domain'=>$count===1?(int)$domains->value('id'):null,'server'=>(int)$a->server_id];}
        return $row;
    }
    /** One System checks row for managed domains that wait on Off switches, linked to the domain or the account's list.
     * Every switch counts the same managed domains. @return list<array> */
    public static function pausedChecks(array $rows): array
    {
        $paused=array_values(array_filter($rows,fn(array $row)=>isset($row['paused'])));
        if(!$paused){return [];}
        ['count'=>$count,'domain'=>$domain,'server'=>$server]=$paused[0]['paused'];
        // Switch names are plural (Orders, Renewals).
        $labels=array_column($paused,'label');$last=array_pop($labels);$off=($labels?implode(', ',$labels).' and ':'').$last.' are off.';
        try{$url=$domain!==null?DomainResource::getUrl('view',['record'=>$domain]):DomainResource::getUrl('index',['filters'=>['server_id'=>['value'=>(string)$server]]]);}catch(\Throwable){$url=null;}
        return [[...self::row('Managed domains waiting',(string)$count,'warning',$off,null,'Managed domains on this account that wait until these switches are on.'),
            'buttons'=>[Action::make('paused_domains')->label($domain!==null?'Open domain':'View domains')->link()->size('sm')->url($url)->visible($url!==null)]]];
    }
    private static function tlds(Account $a,?object $binding,?StaffCatalogue $offers,?\Closure $sales,bool $connectionPaused): array
    {
        $failed=null;
        try {
            $offers??=\Paymenter\Extensions\Servers\Domains\Catalogue\StaffCatalogue::routed();$endings=[];$chosen=[];
            if($offers){
                $snapshot=$sales?->__invoke();
                \Paymenter\Extensions\Servers\Domains\Models\Tld::where('server_id',$binding->serverId)->where('account_fingerprint',$binding->fingerprint)
                    ->orderBy('id')->chunkById(\Paymenter\Extensions\Servers\Domains\Catalogue\StaffCatalogue::ACCOUNT_BATCH,function($rows)use($offers,$snapshot,&$endings,&$chosen):void {
                        $page=$snapshot??$offers->accountSales($rows);
                        foreach($rows as $t){$sales=$page[$t->id]['acquisition'];if($page[$t->id]['selected']){$chosen[]=$t->tld;}if($sales['register']||$sales['transfer']){$endings[]=$t->tld;}}
                    });
            }
        } catch (\Throwable $error) { $endings=[];$chosen=[];$failed=DomainDecisions::unreadable($error,(int)$a->server_id); }
        // Orders off or a connection problem pauses sales but keeps the saved choices, so the row counts both.
        $paused=!$endings&&$chosen&&(!$a->processing_enabled||$connectionPaused);
        // With nothing for sale the For sale list is empty, so Choose opens every TLD of the account, for staff who can set up sales.
        $choose=!$endings&&!$paused&&$failed===null;
        try { $url=match(true){!$choose=>WhatYouSell::salesUrl(['account'=>$a->server_id]),SetUpSales::canAccess()=>TldResource::getUrl('index',['account'=>$a->server_id]),default=>null}; } catch (\Throwable) { $url=null; }
        $cause=match(true){$failed!==null=>$failed,$paused=>number_format(count($chosen)).' selected',(bool)$endings=>null,default=>$url===null?'Choose the TLDs you sell.':null};
        return [...self::row('TLDs for sale',$endings?number_format(count($endings)):($paused?'None':null),null,$cause),
            'selected'=>(bool)$chosen,'buttons'=>[Sheet::link('what_you_sell_'.$a->server_id,$choose?'Choose':'Change',$url)]];
    }
    /** The TLDs people know first, then a count. The full list is in TLDs & pricing. */
    private static function sample(array $endings): string
    {
        $first=array_values(array_unique([...array_intersect(['com','net','org'],$endings),...$endings]));
        $shown=implode(', ',array_map(fn($e)=>'.'.$e,array_slice($first,0,3)));
        return count($first)>3?$shown.' and '.(count($first)-3).' more':$shown;
    }
    private static function prices(Account $a,?object $binding): array
    {
        if($binding===null){return [...self::row('TLD prices',null,null,'Restore the API connection first.',null,self::PRICES),'buttons'=>[]];}
        if ($offers=\Paymenter\Extensions\Servers\Domains\Catalogue\StaffCatalogue::routed()) {
            $status=$offers->progress((int)$a->server_id);
            if(!empty($status['tlds'])){
                // Only these TLDs failed, and their next try is due by itself. A cause shows when staff must act on it.
                return [...self::row('TLD prices','Sync failed','danger','Couldn’t save prices for '.self::sample($status['tlds']).'. We’ll try again automatically.'
                    .(TldFacts::syncStep($status['failure'])===null?'':' '.TldFacts::syncCause($status['failure']).'.').' Last attempt '.StaffTime::at((int)$status['failed_at']).'.',null,self::PRICES),'buttons'=>self::priceButtons($a)];
            }
            if(!empty($status['failure'])){return [...self::row('TLD prices','Sync failed','danger',TldFacts::syncCause($status['failure']).(isset($status['failed_at'])?', '.StaffTime::at((int)$status['failed_at']):'').'. Fix this cause first. Sync prices is an optional retry.',null,self::PRICES),'buttons'=>self::priceButtons($a)];}
            $updated=isset($status['succeeded_at']);
            // The read is done; the worker saves its prices over several turns.
            if($updated&&!empty($status['remaining'])){return [...self::row('TLD prices','Running',null,'Saving the latest prices.',null,self::PRICES),'buttons'=>self::priceButtons($a)];}
            $word=match($status['state']) {
                'ready'=>$updated?self::priceAge((int)$status['succeeded_at']):'Not read yet',
                'idle'=>'Not read yet',
                default=>ucfirst($status['state']),
            };
            return [...self::row('TLD prices',$word,null,$updated?Sheet::moment((int)$status['succeeded_at'],'Updated'):'Not updated yet.',null,self::PRICES),'buttons'=>self::priceButtons($a)];
        }
        $failure=TldFacts::syncFailure((int)$a->server_id);
        if ($failure!==null) {
            $at=$failure['at']===null?'':', '.$failure['at'];
            $row=self::row('TLD prices','Sync failed','danger',$failure['cause'].$at.'. Fix this cause first. Sync prices is an optional retry.',null,self::PRICES);
            return [...$row,'buttons'=>self::priceButtons($a)];
        }
        $synced=RegistrarFacts::lastSync((int)$a->server_id);
        return [...self::row('TLD prices',$synced?self::priceAge($synced):null,null,$synced?Sheet::moment($synced,'Updated'):'No price refresh has finished yet. Check Site setup and the background worker. Sync prices is an optional retry.',null,self::PRICES),'buttons'=>self::priceButtons($a)];
    }
    private static function priceAge(int $updatedAt): string
    {
        $age=app(Clock::class)->now()->getTimestamp()-$updatedAt;
        $freshness=CatalogueFreshness::readable();
        return $freshness===null ? 'Couldn’t read the maximum price age' : ($age<$freshness->maxAge()?'Ready':'Out of date');
    }
    /** Sync covers every TLD of the account at once. Staff who can't sync can still open the TLD list. */
    private static function priceButtons(Account $a): array
    {
        try { $url=TldResource::getUrl('index'); } catch (\Throwable) { $url=null; }
        $sync=Sheet::button(SettingsActions::syncAll((int)$a->server_id));
        return [$sync,Action::make('open_tlds_'.$a->server_id)->label('Open TLDs')->link()->size('sm')->url($url)->visible(fn()=>$url!==null&&!$sync->isVisible())];
    }
    /** Selected TLDs whose registrar terms we haven't read, so they sell one year at a time. Null when every one is read: a healthy account says nothing. */
    public static function terms(Account $a): ?array
    {
        $count=count(TldTerms::summary((int)$a->server_id)['attention']);
        if($count===0){return null;}
        try{$url=TldResource::getUrl('index',['filters'=>['server_id'=>['value'=>(string)$a->server_id],'needs_attention'=>['isActive'=>true]]]);}catch(\Throwable){$url=null;}
        return [...self::row('TLD terms',$count.' '.($count===1?'TLD':'TLDs').' affected','warning','Only one-year registrations are available.'),'buttons'=>[Sheet::link('selected_terms','View TLDs',$url)]];
    }
    /** Failing checks first. @return array{failing:list<array>,passing:list<array>} */
    public static function system(): array
    {
        $paid=NativePaidHooks::notices();
        $checks=[self::worker(),match(true){
            $paid['Paymenter payment events']!=='Available'=>self::row('Payment events',null,'danger','Service listeners are missing. Restart the queue worker.',null,self::PAYMENTS),
            $paid['Start after payment']!=='Available'=>self::row('Payment events','Delayed','warning',null,null,'Paid orders start on the next scheduled run. Restart the queue worker to fix it.'),
            default=>self::row('Payment events','OK',null,null,null,self::PAYMENTS)}];
        if(!config('settings.credits_enabled',false)){$checks[]=self::row('Account credit','Off','warning',self::creditsCause(),null,'Off hides the customer’s Account credit page. Refunds to account credit still arrive.');}
        $editor=NativeEditorNotice::missing();
        $checks[]=$editor===null?self::row('Domain editor','OK',null,null,null,self::EDITOR):self::row('Domain editor',null,'danger','Update Paymenter or Domains.',null,'Paymenter is missing '.$editor.'.');
        if (($missing=PricingEditorNotice::missing())!==null) { $checks[]=self::row('Pricing change warning',null,'danger','Update Paymenter or Domains. Until then, check each TLD is still for sale after a price change.',null,'Paymenter is missing '.$missing.'.'); }
        if (($missing=NativeServerGuard::deletionNoticeMissing())!==null) { $checks[]=self::row('Account delete warning',null,'danger','Update Paymenter or Domains. Deleting a registrar account is still refused.',null,'Paymenter is missing '.$missing.'.'); }
        if (($missing=NativeServiceRefusal::missing())!==null) { $checks[]=self::row('Service change warning',null,'danger','Update Paymenter or Domains. Unsafe service changes are still refused.',null,'Paymenter is missing '.$missing.'.'); }
        if (!\Paymenter\Extensions\Servers\Domains\Money\StripeGateway::disputeReadAvailable()) {
            $checks[]=self::row('Account dispute holds',null,'danger',\Paymenter\Extensions\Servers\Domains\Money\Returns\AccountMoneyHolds::UNAVAILABLE);
        }
        // Only the host can supply this: Paymenter has no support contact setting, and mail_from_address may be a no-reply inbox.
        $checks[]=self::supportContact();
        $failing=array_values(array_filter($checks,fn($c)=>in_array($c['tone'],['danger','warning'],true)));
        return ['failing'=>$failing,'passing'=>array_values(array_filter($checks,fn($c)=>!in_array($c,$failing,true)))];
    }
    /** The way to Settings, for staff who can open it. */
    private static function creditsCause(): string|HtmlString
    {
        $hidden='Refunds to account credit still arrive, but customers can’t see them.';
        try { $url=Settings::canAccess()?Settings::getUrl():null; } catch (\Throwable) { $url=null; }
        return $url?new HtmlString(e($hidden).' <a class="fi-link domains-link" href="'.e($url).'">Turn on account credit in Settings</a>'):$hidden.' Turn on account credit in Settings.';
    }
    private static function supportContact(): array
    {
        if(Missing::supportUrl()!==null){return self::row('Support contact','OK',null,null,null,'Where customers go when they need help: the ticket form, or a link your site admin sets.');}
        $cause=config('settings.tickets_disabled',false)?'Your site admin can set a support link.'
            :"The ticket form is missing on this site and no working contact is set, so customers can't reach you. Ask your site admin to set a support link.";
        return self::row('Support contact',null,'danger',$cause,null,'It takes an http:, https:, mailto: or tel: link.');
    }
    /** Per-account check: the site must supply the registrar runtime. */
    public static function runtime(Account $a): array
    {
        $help='Checks the registrar runtime is registered on this site. API connection checks the saved credentials separately.';
        if(($host=LiveActivation::copyOf($a))!==null){return self::row('Site setup',null,'danger','Manage registrar requests at '.$host.'.',null,$help);}
        if(app(RuntimePorts::class)->registered($a)){return self::row('Site setup','OK',null,null,null,$help);}
        $cause=match(true){self::unlisted($a)=>'This Live account isn’t listed.',
            \Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Accounts\NameSiloSandbox::enrolled($a)=>'This account uses the old balance-only TEST connection. Connect an authenticated TEST account.',
            default=>"The registrar connection isn't set up on this site. Check the registrar's site settings, then connect the account again."};
        return self::row('Site setup',null,'danger',$cause,null,$help);
    }
    /** Domains on this account with an open alert, linked to the filtered list. */
    public static function alerts(Account $a): array
    {
        // The same rule as the list's Open alerts filter it links to, so the count matches the rows.
        $count=DomainQueries::openAlertCount(Domain::where('server_id',$a->server_id));
        $help='Domains on this registrar account with open alerts. The sidebar counts all registrar accounts.';
        if ($count===0) { return self::row('Domain alerts','OK','success',null,null,$help); }
        try { $url=DomainResource::getUrl('index',['filters'=>['server_id'=>['value'=>(string)$a->server_id],'alerts'=>['isActive'=>true]]]); } catch (\Throwable) { $url=null; }
        return [...self::row('Domain alerts',(string)$count,'warning',null,null,$help),
            'buttons'=>[Action::make('domain_alerts')->label('View domains')->link()->size('sm')->url($url)->visible($url!==null)]];
    }
    /** The System checks row for an account with Orders on that sells no TLD: the cause and fix, and a link to TLDs & pricing. */
    public static function notSelling(Account $a,string $reason): array
    {
        try { $url=WhatYouSell::salesUrl(['account'=>$a->server_id]); } catch (\Throwable) { $url=null; }
        return [...self::row('Sales',AccountStatus::SET['not_selling'][0],'warning',$reason,null,'Whether customers can buy any TLD from this account while Orders is on.'),
            'buttons'=>[Action::make('not_selling_'.$a->server_id)->label('Open TLDs & pricing')->link()->size('sm')->url($url)->visible($url!==null)]];
    }
    private static function worker(): array
    {
        $last=Registry::installed()?\Paymenter\Extensions\Servers\Domains\Operations\FairDueScan::finished():null;
        if (!$last) { return self::row('Background worker',null,'danger','No run recorded yet. Start the scheduler and the queue worker.',null,self::WORKER); }
        $stale=app(Clock::class)->now()->getTimestamp()-(int)$last>self::WORKER_STALE_SECONDS;
        return $stale?self::row('Background worker',null,'danger','Last run '.StaffTime::at((int)$last).'. Check the scheduler and the queue worker.',null,self::WORKER):self::row('Background worker','OK',null,Sheet::moment((int)$last,'Last run'),null,self::WORKER);
    }
    public static function termReadiness(?AccountBinding $binding,string $ending): array
    {
        try {
            if($binding===null){throw new \DomainException;}
            $caps=\Paymenter\Extensions\Servers\Domains\Catalogue\Capabilities::routed() ?? throw new \DomainException;
            $ready=$caps->termReadiness($binding,$ending);
            $facts=$caps->facts($binding,$ending);
            return self::termRows($ready,$facts);
        } catch (\Throwable) {
            // Price update times come from the price feed on the TLD page and in the price rows; this row names only the next terms read.
            $due=null;
            try{if($binding){
                $work=DB::table('domains_accounts')->where('server_id',$binding->serverId)->where('account_fingerprint',$binding->fingerprint)->value('offer_work');
                $due=\Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::decode($work)['facts'][$ending]['due_at']??null;
            }}catch(\Throwable){/* Saved refresh metadata is also missing; never invent a next check. */}
            return self::missingTermRows($ending,$due);
        }
    }
    private static function termRows(array $ready,Facts $facts): array
    {
        $register=$facts->terms['register']??[];
        $renew=array_keys(array_filter($ready['renew'],fn($t)=>$t['available']));
        $held=array_values(array_filter($ready['renew'],fn($t)=>!$t['available']));
        return [
            ['Registration',self::termYears($register),$register===[1]?'Only the annual term is confirmed. Longer terms stay off.':null],
            ['Early renewal',self::termYears($renew),$held?self::termReason($held[0]['reason']):null],
            ['Renewal horizon','10 years from today','The time left on the registration reduces the years that can be added.'],
            ['Grace renewal','Off','Review registry rules and safe deadlines before enabling grace renewal.'],
            ['Redemption','Off','Restoration is separate. Review the restoration options on the domain.'],
        ];
    }
    private static function missingTermRows(string $ending,mixed $due): array
    {
        return [['Supported terms','Missing',"We haven't read the registrar's terms for .".$ending.', so terms longer than 1 year stay off.'
            .($due?' Next terms check '.StaffTime::at((int)$due).'.':'')]];
    }
    public static function termYears(array $years): string
    { sort($years);return $years===[]?'Off':(count($years)>1&&$years===range(min($years),max($years))?min($years).' to '.max($years):implode(', ',$years)).' '.($years===[1]?'year':'years'); }
    private static function termReason(?string $reason): string
    {
        return match($reason) {
            'stale_facts','stale_price'=>'The saved terms are out of date. The scheduled check refreshes them.',
            default=>'Current terms are not saved yet. Review the registrar terms. Where the registrar supports it, the scheduled check fills them.',
        };
    }
    /** The saved sales choice is independent of whether pricing follows the default rule. */
    public static function savedTransfers(\Paymenter\Extensions\Servers\Domains\Models\Tld $t,array $rule): bool
    {
        $intent=\Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::decode($t->catalogue_intent);
        $seller=\Paymenter\Extensions\Servers\Domains\Models\SalesPolicy::where('tld',$t->tld)->where('server_id',$t->server_id)->where('registrar_key',$t->registrar_key)->where('account_fingerprint',$t->account_fingerprint)->first();
        return $seller?->transfer_enabled===true&&Intent::transfersOn($intent,['defaultTransfers'=>$rule['transfers']??null]);
    }
    public static function termPrices(\Paymenter\Extensions\Servers\Domains\Models\Tld $t): array
    {
        if(!Staff::can(Staff::COSTS)){return [];}
        try{return array_values(array_filter(\Paymenter\Extensions\Servers\Domains\Catalogue\StaffCatalogue::routed()?->preview($t,\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing::rule($t))??[],fn($r)=>$r['action']==='register'));}
        catch(\Exception){return [];}
    }
}
