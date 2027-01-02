<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Settings;
use App\Models\Server;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\{RegistrarAccount,RegistrarSetup};
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource;
use Filament\Schemas\View\Components\TextComponent;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\{Blade,DB,Schema};
use Illuminate\Support\HtmlString;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Operation,Price};
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeReason;
use Paymenter\Extensions\Servers\Domains\Presentation\{AccountStatus, StaffTime, State};
use Paymenter\Extensions\Servers\Domains\Admin\Support\Sheet;
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\TldFacts;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, AccountReadBudget, CallReservations, RegistrarBalances};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{LoginRefused, SiteSettingMissing};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\OperationQueries;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{Accounts, CallLimits, Offers, Profiles, RegistrarRegistry};
use Paymenter\Extensions\Servers\Domains\Support\DemoData;
use Paymenter\Extensions\Servers\Domains\Support\AccountPageReads;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;
/** Facts shared by the Registrars list and the registrar account page. Values are null when Missing; 'cause' says why. */
final class RegistrarFacts
{
    /** Where the account page shows today's calls, with the button that raises their limit. */
    public const CALLS_ROW = '#domains-panel-content-sheet-api-row-api-calls';
    /** Our own count of today's calls, or the limit it runs against, can't be read. */
    public const CALLS_UNREAD='Count or limit unavailable';
    public const MODE_HELP='Test and Live have separate logins, domains and balances. To go live, connect a Live account.';
    /** Rows a link can land on: each switch's anchor name and row on the account page. */
    public const SWITCHES=['orders'=>AccountChecklist::REQUESTS,'sales'=>AccountChecklist::SALES];
    /** The link to a registrar account's page here, in one form on every staff page. */
    public const OPEN='Open registrar account';
    /** The account's own page, or the Registrars list when the account is gone. Null without access. $switch lands on that switch (SWITCHES). */
    public static function accountUrl(?int $server, ?string $switch=null): ?string
    {
        if (!RegistrarAccount::canAccess()) { return null; }
        $listed=AccountPageReads::get(__METHOD__,(int)$server,static fn()=>Server::where('extension','Domains')->whereKey($server)->exists());
        if (!$listed) { return RegistrarSetup::getUrl(); }
        return $switch===null?RegistrarAccount::getUrl(['account'=>$server]):RegistrarAccount::getUrl(['account'=>$server,'switch'=>$switch]).'#switch-'.$switch;
    }
    /** $label linked to the account's page. Null without access. */
    public static function accountLink(?int $server, string $label): ?HtmlString
    {
        $url=self::accountUrl($server);
        return $url?new HtmlString(Blade::render('<x-filament::link :href="$url" size="sm">{{ $label }}</x-filament::link>',['url'=>$url,'label'=>$label])):null;
    }
    public static function warn(string $text): HtmlString { return self::tone($text,'warning'); }
    /** A sub-line in the danger or warning colour. Filament's own colour classes, so it reads the same without a skin. With $url it links there. */
    public static function tone(string $text,string $tone,?string $url=null): HtmlString
    {
        $class=e(Arr::toCssClasses(['domains-'.($tone==='danger'?'err':'warn'),...\Filament\Support\get_component_color_classes(TextComponent::class,$tone),'underline'=>$url!==null]));
        return new HtmlString($url===null?'<span class="'.$class.'">'.e($text).'</span>':'<a class="'.$class.'" href="'.e($url).'">'.e($text).'</a>');
    }
    /** The account with its login pause, in the one read a page makes of it. */
    public static function account(int $server): ?Account
    {
        return Account::where('server_id',$server)->addSelect(['login_refused'=>DB::table('domains_read_budgets')->select('login_refused')
            ->whereColumn('server_id','domains_accounts.server_id')])->first();
    }
    public static function off(string $registrar): string
    { return TldFacts::registrar($registrar).' is off on this site.'; }

    /** The account's own state. A request that needs review shows on the Registrar requests row, not here.
     * @return array{label:string,tone:string,reason:?string} */
    public static function status(Server $server, ?Account $account, ?\Closure $sales = null): array
    {
        $configuration=app(AccountBindings::class)->configurationStatus((int)$server->id);
        if ($configuration==='configuration_unavailable'&&$account&&!app(AccountBindings::class)->hasRegistrar($account->registrar_key)) {
            return AccountStatus::paused(self::off($account->registrar_key),'Set '.SiteSettingMissing::environmentKey($account->registrar_key).' to '.$account->environment.' in the server config.','Off in site settings', false);
        }
        if ($configuration!=='matched'||!$account) { return AccountStatus::for($configuration); }
        $refusal=array_key_exists('login_refused',$account->getAttributes())?$account->login_refused:AccountReadBudget::loginRefused((int)$server->id);
        if ($refusal!==null) { return AccountStatus::paused(...self::refusedLogin($account->registrar_key,$refusal)); }
        if (($down=AccountReadBudget::down((int)$server->id))!==null) { return AccountStatus::paused(TldFacts::registrar($account->registrar_key).' is not answering.',null,'Not answering',false,$down['until']); }
        if (DemoData::paused($account)) { return AccountStatus::for($configuration,false,AccountStatus::DEMO_PAUSED); }
        // With every call paused, orders and renewals wait too, so this comes before the states about new sales.
        $waits=$account->processing_enabled?self::waiting($account):null;
        if ($waits!==null&&self::state($waits)===State::CallsPaused) { return $waits; }
        if (Accounts::salesStop($account)===RuntimeReason::SalesOff) { return AccountStatus::salesOff(); }
        if ($account->processing_enabled&&($why=self::notSelling($account, $sales))!==null) { return AccountStatus::notSelling($why); }
        return $waits??AccountStatus::for($configuration,(bool)$account->processing_enabled);
    }
    /** The status of an account whose search, or every call, waits for the daily limit to reset. Null while calls go out. */
    public static function waiting(Account $account): ?array
    {
        $calls=self::calls($account);
        $key=match($calls['state']??null){State::SearchPaused=>'search_paused',State::CallsPaused=>'calls_paused',default=>null};
        return $key===null?null:AccountStatus::waiting($key,'API calls: '.$calls['value'].'. '.$calls['sub']);
    }
    /** What the registrar refused, the step when the fix is in its own account, and the refusal in a few words. @return array{string,?string,string} */
    public static function refusedLogin(string $registrar, ?string $refusal): array
    {
        $name=TldFacts::registrar($registrar);[$what,$ip]=[...explode(' ',(string)$refusal),null];
        $user=Accounts::usesApiUser($registrar);
        return $what===LoginRefused::ADDRESS?[$name.' rejected this server’s IP address.','Allow '.($ip??'this server’s IP address').' in your '.$name.' account.','Server IP rejected']
            :[$name.' rejected the '.($user?'user ID or API token':'API key').'.',null,$user?'ID or token rejected':'API key rejected'];
    }
    /** Staff words for something they tried while the login is refused, linked to the account, which says what to fix. HTML. */
    public static function refusedLoginHelp(int $server): string
    {
        return self::linked(str_starts_with((string)AccountReadBudget::loginRefused($server),LoginRefused::ADDRESS)
            ?'The registrar rejected this server’s IP address, so check the notice on the registrar account.'
            :'The registrar rejected the login, so check the API credentials on the registrar account.','registrar account',$server);
    }
    /** Staff words for a $unsent ('check' or 'change') they tried while the registrar does not answer, with a link to the account, which shows the next check. HTML. */
    public static function notAnsweringHelp(int $server,string $unsent): string
    { return self::linked('The registrar is not answering. We didn’t send this '.$unsent.'. Open registrar account','Open registrar account',$server); }
    /** $text as HTML, with $label in it linked to the account's page. */
    public static function linked(string $text,string $label,int $server): string
    {
        $url=self::accountUrl($server);
        return $url===null?e($text):str_replace(e($label),'<a class="domains-panel-link" href="'.e($url).'">'.e($label).'</a>',e($text));
    }
    /** When this account's login last worked: a price sync or balance read, or the check that connected it. */
    public static function lastWorked(Account $account): int
    { return max((int)$account->offer_feed_succeeded_at,(int)($account->balance_observation['read_at']??0),(int)$account->created_at?->getTimestamp()); }
    /** Why an account sells no TLD to new customers, with the fix, or null while it sells one (or its sales can't be read).
     * Only TLDs whose new orders go to this account can sell, so only those are read, and the first one for sale ends the read.
     * The most common reason names the cause; its fix is the one the TLD page gives. */
    /** No TLD is selected for this account. The TLDs for sale row asks staff to choose, so the account pages add no notice. */
    public const NOTHING_SELECTED='No TLDs are for sale. Choose the TLDs you sell, or turn New sales off.';
    public static function notSelling(Account $account, ?\Closure $sales = null): ?string
    {
        $selling=false;$reasons=[];
        try {
            $catalogue=\Paymenter\Extensions\Servers\Domains\Catalogue\StaffCatalogue::routed();
            if ($catalogue===null) { return null; }
            $b=AccountBindings::binding($account);
            $chosen=DB::table('domains_sales_policies')->where('server_id',$account->server_id)->where('account_fingerprint',$b->fingerprint)->where('registrar_key',$b->registrarKey)
                ->where(fn($q)=>$q->where('register_enabled',true)->orWhere('transfer_enabled',true))->pluck('tld');
            $snapshot = $chosen->isEmpty() ? null : $sales?->__invoke($account);
            \Paymenter\Extensions\Servers\Domains\Models\Tld::where('server_id',$account->server_id)->where('account_fingerprint',$b->fingerprint)->where('registrar_key',$b->registrarKey)
                ->whereIn('tld',$chosen)->when($snapshot!==null,fn($q)=>$q->select('id','tld'))
                ->chunkById(\Paymenter\Extensions\Servers\Domains\Catalogue\StaffCatalogue::SALES_BATCH,function($rows)use($catalogue,$snapshot,&$selling,&$reasons):bool {
                    $page=$snapshot??$catalogue->accountSales($rows);
                    foreach ($rows as $t) {
                        if (in_array(true,$page[$t->id]['acquisition'],true)) { $selling=true;return false; }
                        $reasons[$page[$t->id]['sales']['reason']??'Check TLD settings'][]=$t->tld;
                    }
                    return true;
                });
        } catch (\Exception) { return null; }
        if ($selling) { return null; }
        // A standby account has a second fix: turn its New sales off.
        if ($reasons===[]) { return self::NOTHING_SELECTED; }
        uasort($reasons,static fn(array $x,array $y)=>count($y)<=>count($x));
        $label=(string)array_key_first($reasons);
        return $label.' for '.\Paymenter\Extensions\Servers\Domains\Presentation\TldNames::summary($reasons[$label]).'.'.(isset(TldFacts::FIXES[$label])?' '.TldFacts::FIXES[$label]:'');
    }
    /** Registrar requests list words that are still open: all but Completed, Failed and Cancelled. */
    public const OPEN_REQUESTS=['awaiting_payment','payment_processing','action_required','in_progress','queued','on_hold','under_review','delayed'];
    /** Requests on this account, counted with the Registrar requests list's own query and Status filter, so each count's link opens exactly
     * those rows. 'staff' holds the statuses that wait on staff (the menu count), by status.
     * @return array{open:int,staff:array<string,int>} */
    public static function requests(int $server): array
    {
        // One read of the Orders switches, so the counts agree with each other.
        $off=OperationQueries::ordersOffAccounts();
        $statuses=OperationQueries::statusCounts(OperationResource::getEloquentQuery()->where('server_id',$server),self::OPEN_REQUESTS,$off);
        return ['open'=>array_sum($statuses),'staff'=>array_intersect_key($statuses,array_flip(OperationResource::NEEDS_STAFF)),'statuses'=>$statuses];
    }
    /** The Registrar requests list for this account with these statuses ticked in its Status filter. Null without access. */
    public static function requestsUrl(int $server,array $statuses,bool $paid=false,bool $paidUncertainty=false): ?string
    {
        try { return OperationResource::getUrl('index',['filters'=>['server_id'=>['values'=>[(string)$server]],'status'=>['values'=>array_values($statuses)],...($paid?['paid'=>['isActive'=>true]]:[]),...($paidUncertainty?['paid_uncertainty'=>['isActive'=>true]]:[])]]); }
        catch (\Throwable) { return null; }
    }
    /** Add funds and balance checks apply once the account is set up and its server is on. */
    /** The state word for an account's status, from the words the account status carries. */
    public static function state(array $status): State
    {
        return match ($status['label']) {
            AccountStatus::SET['orders_paused'][0] => State::OrdersPaused,
            AccountStatus::SET['sales_off'][0] => State::NotSelling,
            AccountStatus::SET['not_selling'][0] => State::NotForSale,
            AccountStatus::SET['not_connected'][0] => State::NotConnected,
            AccountStatus::SET['connection_failed'][0] => State::ConnectionFailed,
            AccountStatus::SET['search_paused'][0] => State::SearchPaused,
            AccountStatus::SET['calls_paused'][0] => State::CallsPaused,
            default => State::Active,
        };
    }
    public static function connected(?Account $account, array $status): bool
    { return $account!==null&&$status['label']!==AccountStatus::SET['not_connected'][0]; }
    public static function mode(?Account $account): ?string
    { return $account?($account->environment==='live'?'Live':'Test'):null; }
    /** The balance facts every page reads; 'missing' is the State for a balance it can't show (RegistrarBalances::facts).
     * @return array{value:?string,checked:?int,attempted:?int,low:bool,missing:?State,cause:?string,due:string,without_cost:int,funds:?string} */
    public static function balance(Account $account,array $status=[]): array
    {
        $f=RegistrarBalances::facts($account,app(Clock::class)->now(),$status['paused']??false);
        return ['value'=>$f['balance'],'checked'=>$f['checked'],'attempted'=>$f['attempted'],'low'=>$f['low'],'missing'=>$f['missing'],'cause'=>$f['cause'],'due'=>$f['total'],'without_cost'=>$f['unknown'],'unreadable'=>$f['unreadable'],'unpriced'=>$f['unpriced'],'unobserved'=>$f['unobserved'],
            'funds'=>RegistrarBalances::fundsUrl($account->registrar_key,$account->environment)];
    }
    /** Why Renewal costs leaves renewals out, and who fills them. Only a gap staff must fix acts (amber).
     * A renewal waiting on the daily price read fills in by itself; 'at' is when that read is next due.
     * @return ?array{text:string,act:bool,at:?int} */
    public static function dueGap(Account $account,array $b): ?array
    {
        $n=static fn(int $count)=>$count.' '.($count===1?'renewal':'renewals');
        if ($b['unreadable']>0) { return ['text'=>DomainDecisions::UNREADABLE,'act'=>true,'at'=>null]; }
        $undated=$b['without_cost']-$b['unpriced'];
        $gap=$undated>0?['text'=>$n($undated).' with no known date, so not counted. Check the invoice days and the domain expiry.','act'=>true,'at'=>null]:null;
        if ($b['unpriced']===0) { return $gap; }
        try { $catalogue=\Paymenter\Extensions\Servers\Domains\Catalogue\StaffCatalogue::routed();$read=$catalogue?->progress((int)$account->server_id)??[]; }
        catch (\Throwable) { $catalogue=null;$read=[]; }
        $priced=$catalogue===null
            ?['text'=>$n($b['unpriced']).' not priced yet. '.\Paymenter\Extensions\Servers\Domains\Installation\FreshInstallation::MESSAGE,'act'=>true,'at'=>null]
            :self::readGap($n($b['unpriced']),$read,app(Clock::class)->now()->getTimestamp(),$b['unobserved']??[]);
        return $gap===null?$priced:[...$gap,'text'=>$gap['text'].' '.$priced['text']];
    }
    /** Unpriced renewals by the price read's state. We retry a failed read automatically (OfferWork backoff), so only a
     * cause staff must fix (TldFacts::SYNC_STEPS) is amber, with its step. @return array{text:string,act:bool,at:?int} */
    public static function readGap(string $count,array $read,int $now,array $unobserved=[]): array
    {
        $at=isset($read['due_at'])&&(int)$read['due_at']>$now?(int)$read['due_at']:null;
        if (!empty($read['failure'])) {
            $cause=strtok(TldFacts::syncCause($read['failure']),'.');
            if (($step=TldFacts::syncStep($read['failure']))!==null) {
                return ['text'=>$count.' not priced yet. The price read failed: '.$cause.'. '.ltrim($step.' We then fill the cost on the next read.'),'act'=>true,'at'=>null];
            }
            return ['text'=>$count.' not priced yet. The price read failed: '.$cause.'. '.\Paymenter\Extensions\Servers\Domains\Presentation\Missing::fills('after we retry the read'),
                'act'=>false,'at'=>($read['state']??null)==='retrying'?$at:null];
        }
        if($unobserved&&($read['succeeded_at']??0)>$now-86400&&empty($read['remaining'])){
            $steps=array_map(static fn(string $tld)=>'Ask the registrar for a 1-year renewal cost for .'.$tld.'.',array_keys($unobserved));
            return ['text'=>$count.' not priced yet. '.implode(' ',$steps),'act'=>true,'at'=>null];
        }
        $at=($read['state']??null)==='ready'?$at:null;
        return ['text'=>$count.' not priced yet. '.\Paymenter\Extensions\Servers\Domains\Presentation\Missing::fills($at===null?'after the price read now queued':'after the next price read'),'act'=>false,'at'=>$at];
    }
    /** The gap as a page sub-line: amber when staff act, plain otherwise. */
    public static function dueLine(?array $gap): ?HtmlString
    {
        if ($gap===null) { return null; }
        if ($gap['act']) { return self::warn($gap['text']); }
        return new HtmlString(e($gap['text']).($gap['at']===null?'':', '.Sheet::moment($gap['at'])->toHtml()).'.');
    }

    private const LIMIT_UNSET='Daily call limit not set.';
    /** Each Enom login shares our saved cap; TEST uses a 24-hour window and Live resets at UTC midnight, which staff read in their own time. A reached limit reads All calls paused,
     * because calls resume by themselves; a missing or 0 limit stays Failed, because staff must fix it.
     * @return ?array{value:?string,tone:?string,state:?State,sub:?string,help:?string} */
    public static function calls(Account $account): ?array
    {
        $profile = Profiles::of($account->registrar_key);
        if (!$profile) { return null; }
        $usage = self::usage($account); $test = $profile->editableCallLimits && $account->environment !== 'live';
        if ($test && ($usage === null || $usage['off'])) {
            // The site's own TEST limit is 0 or invalid, or the count can't be read. The text says which.
            return ['value'=>$usage === null ? null : number_format($usage['used']).' of '.number_format($usage['limit']), 'tone'=>$usage === null ? null : 'danger', 'state'=>null,
                'sub'=>Offers::enomTestFacts($account), 'help'=>null];
        }
        if ($usage === null) {
            $sub = $profile->editableCallLimits ? 'Check the API credentials and Live account setup.' : null;
            return ['value'=>self::CALLS_UNREAD, 'tone'=>null, 'state'=>null, 'sub'=>$sub, 'help'=>null];
        }
        $help = match (true) { $test => 'Failed calls count.', $profile->editableCallLimits => 'Failed and unsent calls count.', default => null };
        if (!is_int($usage['limit']) || $usage['limit'] < 1) {
            return ['value'=>null, 'tone'=>'danger', 'state'=>State::Failed, 'sub'=>self::LIMIT_UNSET, 'help'=>$help];
        }
        $full = $usage['used'] >= $usage['limit']; $stops = $full ? null : CallLimits::searchStops($usage['limit'], (int) $account->server_id);
        // The alert's answer: on an account that searches can't reach, the limit is not what stops search.
        $search = !$full && $usage['used'] >= $stops && (RegistrarBalances::search($account)['paused'] ?? false);
        return ['value'=>number_format($usage['used']).' of '.number_format($usage['limit']).($full || $search ? ' used' : ''), 'tone'=>null,
            'state'=>$full ? State::CallsPaused : ($search ? State::SearchPaused : null),
            'sub'=>implode(' ', array_filter([match (true) { $full => 'Orders wait too.', $stops < 1 => !$search ? null : 'No calls available for domain search at this limit.', default => 'Search pauses at '.number_format($stops).'.' }, $usage['resets'] === null ? null : $usage['resets'].'.'])), 'help'=>$help];
    }
    /** What the account has called against its daily limit, and when that count starts again. 'off' is a TEST limit of 0. Null when a part can't be read.
     * @return ?array{used:int,limit:?int,resets:?string,off:bool} */
    public static function usage(Account $account): ?array
    {
        $midnight = static fn (): string => 'Resets '.StaffTime::at(app(Clock::class)->now()->setTimezone(new \DateTimeZone('UTC'))->modify('tomorrow')->getTimestamp());
        if (!Profiles::of($account->registrar_key)?->editableCallLimits) {
            $calls = self::nameSiloCalls($account);
            return $calls === null ? null : ['used'=>$calls['used'], 'limit'=>$calls['limit'], 'resets'=>$midnight(), 'off'=>false];
        }
        if ($account->environment !== 'live') {
            $u = Offers::enomTestUsage($account);
            if ($u === null || $u['day_limit'] === null || $u['minute_limit'] === null || $u['day'] === null) { return null; }
            // The 24 hours start with the first call.
            return ['used'=>$u['day'], 'limit'=>$u['day_limit'], 'resets'=>$u['day_until'] === null ? null : 'Resets '.StaffTime::at($u['day_until']), 'off'=>$u['day_limit'] === 0 || $u['minute_limit'] === 0];
        }
        try {
            $binding = AccountBindings::binding($account);
            $limit = Offers::reservations($binding)->limits($binding)['daily_call_cap'] ?? 0;
            return ['used'=>CallReservations::loginUsage($binding->registrarKey, $account->stable_identity, $binding->environment)['used'], 'limit'=>$limit, 'resets'=>$midnight(), 'off'=>false];
        } catch (\PDOException $error) { throw $error; } catch (\Exception) { return null; }
    }
    /** This minute's use of Calls per minute, and when a full minute last made visitors wait for search. Null where staff can't set it.
     * @return ?array{value:string,waited:?HtmlString} */
    public static function minute(Account $account): ?array
    {
        $limit = RegistrarRegistry::callLimits($account)['minute'] ?? null;
        if (!$limit) { return null; }
        $minute = AccountReadBudget::minute((int) $account->server_id);
        // A limit raised since then has answered it.
        $reached = $minute['reached'] !== null && $minute['reached']['limit'] >= $limit ? $minute['reached']['at'] : null;
        return ['value' => number_format($minute['used']).' of '.number_format($limit),
            'waited' => $reached === null ? null : self::warn('Visitors waited for search results · '.StaffTime::at($reached))];
    }
    public static function nameSiloCalls(Account $account): ?array
    {
        try {
            $binding = AccountBindings::binding($account);
            $policy = Offers::reservations($binding);
            $calls = (new CallReservations($policy, $binding->environment))->dailyCalls($binding);
            foreach (['commands', 'consumers'] as $group) { arsort($calls[$group]); }
            return [...$calls, 'limit'=>$policy->limits($binding)['daily_call_cap']];
        } catch (\Exception) { return null; }
    }

    /** When the registrar's prices were last read, as a timestamp. */
    public static function lastSync(int $server): ?int
    {
        $account=Account::where('server_id',$server)->first(['account_fingerprint','offer_feed_succeeded_at']);if(!$account){return null;}
        $key=['server_id'=>$server,'account_fingerprint'=>$account->account_fingerprint];
        // Worker turns also run when there is no registrar read. Only completed price reads belong here.
        $at=Price::where($key)->max('observed_at');$price=$at?\Carbon\CarbonImmutable::parse($at, 'UTC')->getTimestamp():0;
        $feed=(int)$account->offer_feed_succeeded_at;
        return max($price,$feed)?:null;
    }
    /** Verified Enom user ID for the account's mode. NameSilo has no user ID. */
    public static function apiUser(Account $account): ?string
    { try{return config('domains.enom_identity.environment')===$account->environment?$account->stable_identity:null;}catch(\Throwable){return null;} }
}
