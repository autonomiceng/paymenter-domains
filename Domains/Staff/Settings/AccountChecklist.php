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
use Paymenter\Extensions\Servers\Domains\Presentation\{AccountStatus,Missing,StaffTime,State};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{Accounts, RegistrarRegistry};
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
    private const PRICES='Prices sync daily. If updates stop, check the scheduler and background worker.';
    private const PAYMENTS='Starts domain orders when an invoice is paid. If it fails, restart the queue worker.';
    private const EDITOR='Adds the domain fields and warnings to Paymenter’s service page. If it fails, update Paymenter or Domains.';
    private const WORKER='Runs background work every minute: sending orders, retries and domain checks. If it stops, start the scheduler and the queue worker.';
    private static function row(string $label,?string $value,?string $tone=null,string|Htmlable|null $cause=null,?string $action=null,?string $help=null): array
    { return compact('label','value','tone','cause','action','help'); }
    /** @return list<array> */
    public static function setup(Account $a,array $status,?StaffCatalogue $offers=null, ?\Closure $sales=null): array
    {
        $check='Tests the saved login with the registrar.';
        // One connection problem stops every request. The page's notice says it once, so no row repeats it. With requests off nothing tests the login, so the row says when it last worked.
        $paused=$status['paused']??false;
        $connection=$paused||$status['label']===AccountStatus::SET['orders_paused'][0]?self::row('API connection','Last worked',null,Sheet::moment(RegistrarFacts::lastWorked($a)),$status['act']??true?'probe':null,$check):match($status['label']){AccountStatus::SET['connection_failed'][0]=>[...self::row('API connection','Connection failed','danger',$status['reason'],'probe',$check),'buttons'=>self::reconnect($a,$status)],
            // The head says Not connected. The row says why, with the one way out. With no login saved the credentials row asks for one.
            AccountStatus::SET['not_connected'][0]=>[...self::row('API connection',$status['reason']??State::NotReadYet->label(),'gray',null,null,$check),'buttons'=>self::reconnect($a,$status)],
            default=>self::row('API connection','OK','success',null,'probe',$check)};
        try { $binding=AccountBindings::binding($a); } catch (\Throwable) { $binding=null; }
        $tlds=self::tlds($a,$binding,$offers,$sales,in_array($status['label'],[AccountStatus::SET['connection_failed'][0],AccountStatus::SET['not_connected'][0]],true));
        $rows=[$connection,$tlds,self::prices($a,$binding,$tlds['choosing']),self::orders($a,$paused),self::sales($a)];
        if($binding!==null&&($late=self::lateRenewal($a,$binding))!==null){$rows[]=$late;}
        if($binding!==null&&$a->environment==='live'&&!self::transfersAnswered($a,$binding)){$rows[]=self::answer($a,'Transfers');}
        return $rows;
    }
    /** The way out for an account that isn't connected: the server's own settings when it is off there, the Site setup check when that is what fails. @return list<Action> */
    private static function reconnect(Account $a,array $status): array
    {
        if($status['reason']===AccountStatus::STATES['server_disabled'][1]){
            try{$url=\App\Admin\Resources\ServerResource::getUrl('edit',['record'=>$a->server_id]);}catch(\Throwable){$url=null;}
            return [Sheet::go('server_settings','Open settings',$url)];
        }
        return $status['label']===AccountStatus::SET['connection_failed'][0]&&self::runtime($a)['value']===null?[Sheet::go('review_site_setup','Review site setup','#content.system_checks')]:[];
    }
    /** The registrar's reply the site admin still owes this account, named by the row's label. It stops its own feature only, so it is a System check and the switch stays available. */
    private static function answer(Account $a,string $label): array
    { return [...self::row($label,'Not set','warning',LiveActivation::replyMissing(TldFacts::registrar($a->registrar_key))),'check'=>true]; }
    /** False for a Live account whose recorded reply says nothing about transfers. With no reply at all, the switch says so while requests are off, and this does while they are on. */
    private static function transfersAnswered(Account $a,AccountBinding $b): bool
    {
        $engine=EnomLiveActivation::engine($b);
        try{$e=$engine->evidence($b);}catch(\DomainException){return !$a->processing_enabled||!$engine->current($b);}
        try{$engine->history($b,$e,'transfer');return true;}catch(\DomainException){return false;}
    }
    /** A Live account the site's list of Live accounts doesn't name. Its site admin adds it by the Live account ID. */
    public static function unlisted(Account $a): bool
    {
        if($a->environment!=='live'){return false;}
        $listed=config('domains.'.$a->registrar_key.'_live.accounts');
        return !collect(is_array($listed)?$listed:[])->contains('fingerprint','===',$a->account_fingerprint);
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
        return RegistrarRegistry::settings($binding)->purchaseAccepted('renewal')?self::answer($a,'Late renewal'):self::row('Late renewal','Paused',null,self::REQUESTS_FIRST);
    }
    private const REQUESTS_FIRST='Turn Registrar requests on first.';
    /** Why DNS, nameservers and contacts changes are paused on an account that sends: 'setup' (site or account setup).
     * Null when changes are sent; a failed read ('unread') never is. */
    public static function managementPause(Account $a): ?string
    {
        try{return RegistrarRegistry::settings(AccountBindings::binding($a))->managementAccepted()?null:'setup';}catch(\Throwable){return 'unread';}
    }
    /** A pause only the site admin can lift, as [cause, fix] for a sentence that says why nothing was sent. */
    public const SITE_PAUSES=['setup'=>['changes are paused by site or account setup','ask your admin to review System checks'],'unread'=>['management readiness could not be read','ask your admin to review System checks']];
    /** One switch stops or starts every registrar request on this account, and on a Live account turning it on is the approval.
     * Off names what blocks it, or what Off means. On says when a refused login pauses it. It has no next step, so it skips the setup checks, which can build the order runtime. */
    private static function orders(Account $a,bool $paused): array
    {
        $on=(bool)$a->processing_enabled;
        return self::paused($a,self::row(self::REQUESTS,$on?'On':'Off',$on?'success':null,$on?($paused?'Paused automatically':null):($paused?null:self::blocked($a)??'Unsent orders, renewals and changes wait.'),'processing',self::REQUESTS_HELP));
    }
    /** New registrations and transfers in, on or off for this account alone. It keeps its saved word while requests are off, which pause it. */
    private static function sales(Account $a): array
    {
        $on=(bool)$a->sales_enabled;
        return self::row(self::SALES,$on?'On':'Off',$on?'success':null,$on&&!$a->processing_enabled?State::Paused->label():null,'sales','New registrations and transfers in. Renewals, DNS and contacts go on when this is off.');
    }
    public const SALES='New sales';
    public const REQUESTS='Registrar requests';
    public const REQUESTS_HELP='Covers registrations, transfers, renewals and changes to DNS, nameservers and contacts. Balance and price checks continue when requests are off.';
    /** The turn-on dialog: what stops a Live account, or its money line, then what returns to the queue when something waits.
     * A TEST account spends nothing, so with nothing waiting its dialog has no body. */
    public static function turnOn(Account $a): ?string
    {
        $money=null;
        if($a->environment==='live'){
            try{if(($stops=self::blocked($a))!==null){return $stops;}$money=EnomLiveActivation::charges($a,self::transfersAnswered($a,AccountBindings::binding($a)));}catch(\DomainException $refused){return $refused->getMessage();}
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
            return match(app(AccountBindings::class)->configurationStatus((int)$a->server_id)){'matched'=>StaffSettingsWrites::processingBlocker($a),'credentials_missing'=>LiveActivation::LOGIN_MISSING,default=>LiveActivation::LOGIN_REFUSED};
        }catch(\PDOException $error){throw $error;}catch(\Exception){return LiveActivation::LOGIN_REFUSED;}
    }
    /** Registrar requests Off needs attention when this account already manages domains. The row keeps its one line;
     * pausedChecks() lists the domains in System checks. No settings change here. */
    private static function paused(Account $a,array $row): array
    {
        if($row['value']!=='Off'){return $row;}
        $domains=Domain::where('server_id',$a->server_id)->where('billing_managed',true);$count=$domains->count();
        if($count>0){$row['paused']=['count'=>$count,'domain'=>$count===1?(int)$domains->value('id'):null,'server'=>(int)$a->server_id];}
        return $row;
    }
    /** One System checks row for managed domains that wait while Registrar requests are off, linked to the domain or the account's list. @return list<array> */
    public static function pausedChecks(array $rows): array
    {
        $paused=array_values(array_filter($rows,fn(array $row)=>isset($row['paused'])));
        if(!$paused){return [];}
        ['count'=>$count,'domain'=>$domain,'server'=>$server]=$paused[0]['paused'];
        try{$url=$domain!==null?DomainResource::getUrl('view',['record'=>$domain]):DomainResource::getUrl('index',['filters'=>['server_id'=>['value'=>(string)$server]]]);}catch(\Throwable){$url=null;}
        return [[...self::row('Managed domains waiting',(string)$count,'warning',null,null,'Turn on Registrar requests.'),
            'buttons'=>[Sheet::go('paused_domains',$domain!==null?'Open domain':'View domains',$url)]]];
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
        // A switch that is off or a connection problem pauses sales but keeps the saved choices, so the row counts both.
        $paused=!$endings&&$chosen&&(Accounts::salesStop($a)!==null||$connectionPaused);
        // With nothing for sale the For sale list is empty, so the row opens every TLD of the account. Choose is for staff who can set up sales.
        $choose=!$endings&&!$paused&&$failed===null;
        try { $url=match(true){$endings||$failed!==null=>WhatYouSell::salesUrl(['account'=>$a->server_id]),$paused||SetUpSales::canAccess()=>TldResource::getUrl('index',['account'=>$a->server_id]),default=>null}; } catch (\Throwable) { $url=null; }
        $cause=match(true){$failed!==null=>$failed,$paused||$endings=>null,default=>$url===null&&$a->sales_enabled?'Choose the TLDs you sell.':null};
        return [...self::row('TLDs for sale',match(true){(bool)$endings=>number_format(count($endings)),$paused=>'None of '.number_format(count($chosen)),$choose&&!$a->sales_enabled=>'None',default=>null},null,$cause),
            'url'=>$endings||$paused?$url:null,
            'selected'=>(bool)$chosen,'choosing'=>$choose,'buttons'=>[Sheet::go('what_you_sell_'.$a->server_id,$choose&&$a->sales_enabled?'Choose':'Change',$url)]];
    }
    /** The TLDs people know first, then a count. The full list is in TLDs & pricing. */
    private static function sample(array $endings): string
    {
        $first=array_values(array_unique([...array_intersect(['com','net','org'],$endings),...$endings]));
        $shown=implode(', ',array_map(fn($e)=>'.'.$e,array_slice($first,0,3)));
        return count($first)>3?$shown.' and '.(count($first)-3).' more':$shown;
    }
    /** $choosing: the row above has Choose, which opens the same list as this row's View. */
    private static function prices(Account $a,?object $binding,bool $choosing): array
    {
        if($binding===null){return [...self::row('TLD prices',null,null,'Restore the API connection first.',null,self::PRICES),'buttons'=>[]];}
        $buttons=self::priceButtons($a,$choosing);
        if ($offers=\Paymenter\Extensions\Servers\Domains\Catalogue\StaffCatalogue::routed()) {
            $status=$offers->progress((int)$a->server_id);
            if(!empty($status['tlds'])){
                // Only these TLDs failed, and their next try is due by itself. A cause shows when staff must act on it.
                return [...self::row('TLD prices','Sync failed','danger','Couldn’t save prices for '.self::sample($status['tlds']).'. We’ll try again automatically.'
                    .(TldFacts::syncStep($status['failure'])===null?'':' '.TldFacts::syncCause($status['failure']).'.').' Last attempt '.StaffTime::at((int)$status['failed_at']).'.',null,self::PRICES),'buttons'=>$buttons];
            }
            if(!empty($status['failure'])){return [...self::row('TLD prices','Sync failed','danger',TldFacts::syncCause($status['failure']).(isset($status['failed_at'])?', '.StaffTime::at((int)$status['failed_at']):'').'. Fix this cause first. Sync prices is an optional retry.',null,self::PRICES),'buttons'=>$buttons];}
            $updated=isset($status['succeeded_at']);
            // The read is done; the worker saves its prices over several turns.
            if($updated&&!empty($status['remaining'])){return [...self::row('TLD prices','Running',null,'Saving the latest prices.',null,self::PRICES),'buttons'=>$buttons];}
            $word=match($status['state']) {
                'ready'=>$updated?self::priceAge((int)$status['succeeded_at']):'Not read yet',
                'idle'=>'Not read yet',
                default=>ucfirst($status['state']),
            };
            return [...self::row('TLD prices',$word,null,$updated?Sheet::moment((int)$status['succeeded_at'],'Updated'):null,null,self::PRICES),'buttons'=>$buttons];
        }
        $failure=TldFacts::syncFailure((int)$a->server_id);
        if ($failure!==null) {
            $at=$failure['at']===null?'':', '.$failure['at'];
            $row=self::row('TLD prices','Sync failed','danger',$failure['cause'].$at.'. Fix this cause first. Sync prices is an optional retry.',null,self::PRICES);
            return [...$row,'buttons'=>$buttons];
        }
        $synced=RegistrarFacts::lastSync((int)$a->server_id);
        return [...self::row('TLD prices',$synced?self::priceAge($synced):null,null,$synced?Sheet::moment($synced,'Updated'):'No price refresh has finished yet. Check Site setup and the background worker. Sync prices is an optional retry.',null,self::PRICES),'buttons'=>$buttons];
    }
    private static function priceAge(int $updatedAt): string
    {
        $age=app(Clock::class)->now()->getTimestamp()-$updatedAt;
        $freshness=CatalogueFreshness::readable();
        return $freshness===null ? 'Couldn’t read the maximum price age' : ($age<$freshness->maxAge()?'Ready':'Out of date');
    }
    /** Sync covers every TLD of the account at once. Staff who can't sync can still open the TLD list. */
    /** Sync for staff who may sync a connected account. Otherwise View opens the prices, unless Choose already opens that list. */
    private static function priceButtons(Account $a,bool $choosing): array
    {
        try { $url=TldResource::getUrl('index'); } catch (\Throwable) { $url=null; }
        $sync=Sheet::button(SettingsActions::syncAll((int)$a->server_id)->label('Sync')->extraAttributes(['aria-label'=>'Sync prices'],merge:true));
        return [$sync,Sheet::go('open_tlds_'.$a->server_id,'View',$url)->extraAttributes(['aria-label'=>'View TLD prices'],merge:true)->visible(fn()=>$url!==null&&!$choosing&&!$sync->isVisible())];
    }
    /** Selected TLDs whose registrar terms we haven't read, so they sell one year at a time. Null when every one is read: a healthy account says nothing. */
    public static function terms(Account $a): ?array
    {
        $count=count(TldTerms::summary((int)$a->server_id)['attention']);
        if($count===0){return null;}
        try{$url=TldResource::getUrl('index',['filters'=>['server_id'=>['value'=>(string)$a->server_id],'needs_attention'=>['isActive'=>true]]]);}catch(\Throwable){$url=null;}
        return [...self::row('TLD terms',$count.' '.($count===1?'TLD':'TLDs').' affected','warning','Only one-year registrations are available.'),'buttons'=>[Sheet::go('selected_terms','View TLDs',$url)]];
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
            'buttons'=>[Sheet::go('domain_alerts','View domains',$url)]];
    }
    /** The System checks row for an account with Registrar requests on that sells no TLD: the cause and fix, and a link to TLDs & pricing. */
    public static function notSelling(Account $a,string $reason): array
    {
        try { $url=WhatYouSell::salesUrl(['account'=>$a->server_id]); } catch (\Throwable) { $url=null; }
        return [...self::row('Sales',AccountStatus::SET['not_selling'][0],'warning',$reason,null,'Whether customers can buy any TLD from this account while Registrar requests are on.'),
            'buttons'=>[Sheet::go('not_selling_'.$a->server_id,'Open TLDs & pricing',$url)]];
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
