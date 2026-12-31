<?php
// Adapted from Enom 444f31c TldResource price preview; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue\Staff;
use Paymenter\Extensions\Servers\Domains\Catalogue\{Intent, StaffCatalogue};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\CardFee;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Holding\History\HistoryWords;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain,Price,SalesPolicy,Tld};
use Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay;
use Paymenter\Extensions\Servers\Domains\Presentation\TldNames;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Accounts;
use Paymenter\Extensions\Servers\Domains\Staff\Access\{Staff, StaffGrants};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{RegistrarFacts, SiteRules};
use Paymenter\Extensions\Servers\Domains\Support\AccountPageReads;
/** Saved facts only. No reader factory, credentials or provider calls. */
final class TldFacts
{
    /** A sync read this term and the registrar has no cost for it, so it does not sell it. Nothing to do. */
    public const NOT_OFFERED='Not offered';
    public const NO_SELLER='No registrar chosen';
    public const SALES_OFF='New sales are off';
    /** Followed by the account's name. */
    public const OTHER_SELLER='New orders go to';
    /** Edit prices reads the same saved settings before it writes, so it can't repair them. */
    public const UNREADABLE_SETTINGS="Saved TLD settings can't be read, so Edit prices can't fix them. Ask your site admin to restore them from a backup.";
    public const TERMS_CHECKING='Set to sell; checking registrar terms';
    public const TERMS_FAILED="Set to sell; couldn't read registrar terms";
    /** The step when an account's own setup stops its TLDs. It ends with the account's name, as its list names it. */
    public const SETUP='Check registrar setup for ';
    public static function setupStep(int $server): string { return self::SETUP.(\App\Models\Server::whereKey($server)->value('name')??'Registrar account #'.$server).'.'; }
    /** Why a TLD isn't for sale when its account can't take new orders. */
    public const CHECK_ACCOUNT='Check registrar account';
    /** Why a TLD is not for sale when no term has current prices. */
    public const NEEDS_SYNC='Registrar cost missing';
    public static function bound($query)
    {
        return $query->whereExists(fn($q)=>$q->selectRaw('1')->from('domains_accounts as a')
            ->join('extensions as s','s.id','=','a.server_id')->where('s.extension','Domains')->where('s.type','server')
            ->whereColumn('a.server_id','domains_tlds.server_id')->whereColumn('a.registrar_key','domains_tlds.registrar_key')
            ->whereColumn('a.account_fingerprint','domains_tlds.account_fingerprint'));
    }
    public static function registrar(string $key): string { return Accounts::displayName($key)??\Paymenter\Extensions\Servers\Domains\Presentation\Missing::LABEL; }
    public static function holders(Tld $tld): int
    { return Domain::where(['server_id'=>$tld->server_id,'tld'=>$tld->tld,'account_fingerprint'=>$tld->account_fingerprint])->whereNotNull('reservation_name')->count(); }
    /** Server id of the account that takes new orders for this TLD, or null when none is selected. */
    public static function sellerId(string $tld): ?int
    { $id=SalesPolicy::where('tld',$tld)->value('server_id');return $id===null?null:(int)$id; }
    public static function prices(Tld $tld, ?StaffGrants $grants = null): array
    {return self::snapshot($tld,$grants)['prices'];}
    /** One server-only snapshot per row/render; never retain across requests or use as write authority.
     * Each row: action, term, retail (null when missing), flags (below_cost, cost_missing, not_offered, price_missing, needs_sync, unpublished),
     * fresh, observed and until; cost only with the costs permission. */
    private static function catalogue(): \Paymenter\Extensions\Servers\Domains\Catalogue\StaffCatalogue
    { return \Paymenter\Extensions\Servers\Domains\Catalogue\StaffCatalogue::routed() ?? throw new \DomainException(\Paymenter\Extensions\Servers\Domains\Installation\FreshInstallation::MESSAGE); }
    public static function snapshot(Tld $tld, ?StaffGrants $grants=null, ?\Paymenter\Extensions\Servers\Domains\Catalogue\StaffCatalogue $catalogue=null): array
    { return ($catalogue??self::catalogue())->page(collect([$tld]))[$tld->id]; }
    /** snapshot() for a page of TLD rows in a fixed number of reads: accounts, acceptances and default rules once per
     * account, including card fees; prices, sellers and domain counts once per page. Keyed by TLD id, each with 'seller' and 'holders' added. */
    public static function page(\Illuminate\Support\Collection $tlds, ?StaffGrants $grants=null, ?\Paymenter\Extensions\Servers\Domains\Catalogue\StaffCatalogue $catalogue=null): array
    { return ($catalogue??self::catalogue())->page($tlds); }


    /** "Default pricing", "Fixed price" or "Custom markup" for a TLD row. */
    public static function pricing(Tld $t): string
    { $catalogue=self::catalogue();return match($catalogue->own($t)){null=>\Paymenter\Extensions\Servers\Domains\Presentation\Missing::LABEL,
        false=>'Default pricing',true=>$catalogue->pricing((int)$t->server_id,$t)['mode']==='fixed'?'Fixed price':'Custom markup'}; }

    /** The renewal price row for one year, the row the list and the prices table show. */
    public static function renewal(array $rows): ?array
    { return collect($rows)->first(fn($r)=>$r['action']==='renew'&&$r['term']===1)??collect($rows)->firstWhere('action','renew'); }
    public const BELOW_COST='Below cost';
    /** "Below cost" when the cost is known and above the price, null otherwise. */
    public static function costNote(?array $row): ?string
    { return $row!==null&&in_array('below_cost',$row['flags'],true)?self::BELOW_COST:null; }
    /** "1 year", "3 years" or "1 to 3 years". */
    public static function terms(Tld $t): string
    {
        $catalogue=self::catalogue();$min=$catalogue->setting($t,'min_years');$max=$catalogue->setting($t,'max_years');
        $years=static fn(int $n):string=>$n.' '.($n===1?'year':'years');
        return $min===$max?$years((int)$min):$min.' to '.$years((int)$max);
    }
    /** Saved account refresh, shared by list cells and dialogs. Refreshes run by themselves, so the text gives no retry step. */
    public static function refreshText(array $status): string
    {
        $date=static fn($at)=>$at?\Paymenter\Extensions\Servers\Domains\Presentation\StaffTime::at((int)$at):null;
        $waiting = !empty($status['publishing']) || !empty($status['publication_failed']);
        $read = ($at=$date($status['succeeded_at']??null))?($waiting?'Price feed read ':'Prices updated ').$at.'.':'Prices not updated yet.';
        if (!empty($status['publication_failed'])) {
            $retry = $status['publication_retry_at'] ?? null;
            if ($retry === null) { return $read.' Publication retries automatically.'; }
            if ($retry <= app(Clock::class)->now()->getTimestamp()) { return $read.' Waiting for the next publication run.'; }
            return $read.' Publication retries at '.$date($retry).'.';
        }
        return $read.(($at=$date($status['due_at']??null))?' Next update '.$at.'.':' No update scheduled.');
    }
    public const DEFAULT_UNREAD='Default pricing can’t be read.', DEFAULT_FIX=self::DEFAULT_UNREAD.' Edit it in Domains > Settings.';
    /** What is wrong with a TLD's saved pricing and its fix. $form names the open form, which needs no way to itself. */
    public static function ruleProblem(array $fact, ?string $form=null): string
    {
        $edit=$form==='override'?'':' in Edit prices';
        return match($fact['invalid_rule_kind']??'pricing'){
            'fixed'=>'Enter a positive price for registration, renewal and transfer.',
            'markup'=>"Check the markup and rounding$edit.",
            'default'=>$form==='default_pricing'?self::DEFAULT_UNREAD:self::DEFAULT_FIX,
            'account_defaults'=>"This account's TLD defaults are invalid. Open TLD defaults in TLDs & pricing and save them.",
            'unreadable'=>self::UNREADABLE_SETTINGS,
            default=>"This TLD’s pricing can’t be read. Enter new prices$edit.",
        };
    }
    public const APPLYING_PRICES = 'Applying saved prices';
    public const PUBLICATION_RETRY = 'Saved prices are waiting to publish';
    public static function feedConfirmed(array $refresh): bool
    { return empty($refresh['publishing'])&&empty($refresh['publication_failed'])
        &&($refresh['selected_at']??null)!==null&&($refresh['succeeded_at']??0)>$refresh['selected_at']; }
    private static function feedGap(array $fact): string
    {
        $r=$fact['refresh']??[];
        if(!empty($r['publication_failed'])){return self::PUBLICATION_RETRY;}
        if(!empty($r['publishing'])){return self::APPLYING_PRICES;}
        if(self::feedConfirmed($r)){return "Not in the registrar's price feed; not for sale";}
        $cause=isset($r['failure'])?self::syncCause($r['failure']):(($fact['sales']['reason']??null)===self::CHECK_ACCOUNT?self::CHECK_ACCOUNT.'.':
            (($r['succeeded_at']??null)?'No successful refresh after this TLD was selected is recorded.':'No successful refresh recorded for this account.'));
        return 'Price feed not read yet: '.$cause;
    }
    /** One display decision for list and account-table money cells. No new read or enqueue on a GET. */
    public static function priceState(array $fact,string $action='renew',string $field='retail',bool $refresh=true): array
    {
        $row=collect($fact['prices'])->where('action',$action)->sortBy('term')->first();
        $notOffered=in_array('not_offered',$row['flags']??[],true);
        $name=ucfirst(['register'=>'registration','renew'=>'renewal','transfer'=>'transfer'][$action]);
        $selected=$fact['selected']??false;$invalid=$fact['invalid_rule']??false;
        $value=$row[$field]??null;
        // Selecting another registrar publishes its acquisition prices from saved costs.
        if (($fact['alternate'] ?? false) && !$invalid && $field === 'retail' && $action !== 'renew'
            && $value === null && ($row['synced'] ?? false) && !$notOffered && !in_array('cost_missing', $row['flags'], true)) {
            return ['value'=>'Not for sale','cause'=>null,'tone'=>null,'missing'=>false,'money'=>false];
        }
        // Bad account defaults stop sales only; holders keep their saved renewal price.
        $kept=$invalid&&$value!==null&&$action==='renew'&&$field==='retail'&&($fact['invalid_rule_kind']??null)==='account_defaults';
        $cause=match(true){
            $invalid=>self::ruleProblem($fact),
            $notOffered=>$name.' not offered by this registrar',
            !$selected&&($fact['seller']??null)===null=>self::NO_SELLER,
            !collect($fact['prices'])->contains(fn($p)=>$p['synced'])=>self::feedGap($fact),
            $value!==null=>self::costNote($row),
            default=>$name.($field==='cost'?' cost':' price').' missing. '.($field==='cost'?'The registrar feed must supply this exact term.':'Edit prices must supply a valid price.'),
        };
        $missing=$invalid||($value===null&&!$notOffered&&$selected);
        if($refresh&&$value===null&&!$notOffered){$cause=rtrim($cause,'.').'. '.self::refreshText($fact['refresh']??[]);}
        if($kept){return ['value'=>$value,'cause'=>$cause,'tone'=>null,'missing'=>false,'money'=>true];}
        return ['value'=>$invalid?\Paymenter\Extensions\Servers\Domains\Presentation\Missing::LABEL:($notOffered?$cause:($value??($missing?\Paymenter\Extensions\Servers\Domains\Presentation\Missing::LABEL:'Not for sale'))),
            'cause'=>$notOffered&&!$invalid?null:$cause,'tone'=>$missing||($value!==null&&self::costNote($row))?'danger':null,'missing'=>$missing,'money'=>!$invalid&&!$notOffered&&$value!==null];
    }
    /** Every account's row of this TLD, with its server's name, read once for a page. */
    public static function accountRows(Tld $t): \Illuminate\Support\Collection
    { return AccountPageReads::get(__METHOD__, $t->tld, static fn () => self::bound(Tld::query()->where('tld',$t->tld))->with('server:id,name')->orderBy('server_id')->get()); }
    /** Every account's row of this TLD and their snapshots, read once for a page. A snapshot row depends only on its own TLD row. */
    private static function accountsPage(Tld $t, StaffGrants $grants): array
    {
        return AccountPageReads::get(__METHOD__, $t->tld, static function () use ($t, $grants): array {
            $rows=self::accountRows($t);
            return [$rows,$rows->isEmpty()?[]:self::page($rows,$grants)];
        });
    }
    /** snapshot() of a TLD page's own row, from the page's read of every account that offers the TLD. */
    public static function pageSnapshot(Tld $t, StaffGrants $grants): array
    { return self::accountsPage($t,$grants)[1][$t->id]??self::snapshot($t,$grants); }
    /** One entry per registrar account that offers this TLD: the facts the page's price sections show. Each price is
     * Each term has a price or the reason it is missing. Cost and profit need the costs grant. Transfer is null while transfers are off.
     * @return list<array{seller:bool,selling:bool,name:string,url:?string,demo:bool,pricing:string,holders:int,note:string,fix:?array{label:string,url:string},register:array,renew:array,transfer:?array}> */
    public static function accounts(Tld $t, StaffGrants $grants): array
    {
        [$rows,$facts]=self::accountsPage($t,$grants);
        if($rows->isEmpty()){return [];}
        $out=[];
        try{$fee=$grants->costs?CardFee::read():null;}catch(\DomainException|\InvalidArgumentException){$fee=null;}
        $said=$facts[$t->id]['sales']['reason']??null;
        foreach($rows as $row){
            $fact=$facts[$row->id];$prices=$fact['prices'];$own=(int)$row->id===(int)$t->id;$causes=[];$gap=false;
            $first=static fn(string $action)=>collect($prices)->where('action',$action)->sortBy('term')->first();
            $price=static function(string $action,string $field='retail')use($fact,&$causes,&$gap):array{
                $state=self::priceState($fact,$action,$field,false);
                if($state['cause']!==null&&$state['cause']!==''){$causes[]=$state['cause'];}
                $gap=$gap||($state['cause']!==null&&in_array($state['value'],[\Paymenter\Extensions\Servers\Domains\Presentation\Missing::LABEL,'Not for sale'],true));
                return $state;
            };
            $both=static function(string $action)use($price,$first,$grants,$fact,$fee):array{
                $retail=$price($action);$cost=$grants->costs?$price($action,'cost'):null;
                $term=$first($action)['term']??1;
                $offer=$fact['offers'][$action.':'.$term]??null;
                $margin=$fee&&$retail['money']&&($cost['money']??false)&&$offer
                    ?StaffCatalogue::margin($offer->staffRetail(),StaffCatalogue::currentCost($offer->observation()),$fee):null;
                return ['term'=>$term,'profit'=>$margin['profit']??null,'loss'=>$margin['loses_money']??false,'value'=>(string)$retail['value'],'money'=>$retail['money'],'cost'=>$cost['value']??null,'costMoney'=>$cost['money']??false,'below'=>self::costNote($first($action))!==null];
            };
            $transfers=Intent::transfersOn($fact['intent']??[],$fact['intent']??[]);
            $transfer=$first('transfer');$off=!($fact['unreadable']??false)&&!($fact['invalid_rule']??false)&&!$transfers&&($transfer['retail']??null)===null;
            $register=$both('register');$renew=$both('renew');$transfer=$off?null:$both('transfer');
            $causes=array_diff(array_unique($causes),[self::BELOW_COST,self::NO_SELLER],$own?[$said]:[]);
            $note=implode(' ',array_map(fn(string $c)=>rtrim($c,'.').'.',$causes));
            // Another account's refresh is not on this page yet. The page's own account shows it in Price sync.
            if($gap&&!$own&&!($fact['invalid_rule']??false)){$note=trim($note.' '.self::refreshText($fact['refresh']??[]));}
            $fix=null;
            if(($fact['invalid_rule']??false)&&($fact['invalid_rule_kind']??null)!=='unreadable'){
                try{$kind=$fact['invalid_rule_kind']??null;$label=match($kind){'default'=>'Edit default pricing','account_defaults'=>'Edit TLD defaults',default=>'Edit prices'};
                    $url=match($kind){'default'=>\Paymenter\Extensions\Servers\Domains\Admin\Pages\DomainSettings::at(\Paymenter\Extensions\Servers\Domains\Admin\Pages\DomainSettings::PRICING),'account_defaults'=>\Paymenter\Extensions\Servers\Domains\Admin\Pages\WhatYouSell::salesUrl(['account'=>(int)$row->server_id]),default=>\Paymenter\Extensions\Servers\Domains\Admin\Resources\TldResource::getUrl('view',['record'=>$row])};
                    $fix=['label'=>$label,'url'=>$url];}catch(\Throwable){}
            }
            $out[]=['seller'=>($fact['seller']??null)===(int)$row->server_id,'selling'=>$fact['sales']['label']==='For sale',
                'name'=>(string)$row->server?->name,'url'=>RegistrarFacts::accountUrl((int)$row->server_id),'demo'=>(bool)$fact['demo'],
                'pricing'=>(string)$fact['pricing'],'holders'=>(int)$fact['holders'],'note'=>$note,'fix'=>$fix,'register'=>$register,'renew'=>$renew,'transfer'=>$transfer];
        }
        return $out;
    }

    /** The one fix for each reason a TLD with a saved price is not for sale. */
    public const FIXES=['Cost out of date'=>'See the next refresh on this TLD.','Cost missing'=>'The registrar price feed must supply the exact cost.','Prices not published'=>'Open Edit prices and save.',self::PUBLICATION_RETRY=>'Publication retries automatically.','Below cost'=>'Raise the price in Edit prices.','Price missing'=>'Open Edit prices and save.','Prices need checking'=>'Check the registrar account and the last refresh failure.',self::NO_SELLER=>'Open the TLD and use Choose registrar.',self::SALES_OFF=>'Turn them on in Registrars, or choose another registrar.'];
    public const ASK_SELLER='Ask staff who can change the registrar.';
    /** What a registrar asks that checkout can't meet, after "this registrar". OfferTerms::unsupportedCause picks one. */
    public const UNSUPPORTED=["needs registry details checkout doesn't collect",'renews only automatically',
        "doesn't confirm renewals can be sent",'has requirements checkout cannot meet'];
    public const SELL_ELSEWHERE='Use Change registrar to choose another account.';
    private const DETAILS='heckout can’t collect the details this registrar needs';
    /** The sales reason for an unmet requirement. $set: staff set the TLD to sell. */
    public static function unmet(string $cause,bool $set=false): string
    {return ($set?'Set to sell, but ':'').($cause===self::UNSUPPORTED[0]?($set?'c':'C').self::DETAILS:($set?'this':'This').' registrar '.$cause);}
    /** A sales reason that names an unmet registrar requirement: the fix is another registrar, not this one. */
    public static function unsupported(?string $reason): bool
    {
        return $reason!==null&&collect(self::UNSUPPORTED)->contains(fn(string $cause)=>in_array($reason,[self::unmet($cause),self::unmet($cause,true)],true));
    }
    /** Change registrar needs both rights, so registrar hints name it only to staff who can use it. */
    public static function canChangeSeller(): bool
    {return Staff::can(Staff::POLICY)&&Staff::can(\Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview::permission('seller'));}
    /** With $tld, Change registrar is the fix only where another account can sell it. */
    public static function fixText(string $reason,?bool $changeSeller=null,?Tld $tld=null):string
    {
        if($tld!==null&&self::unsupported($reason)&&!TldRegistrar::alternative($tld,$seller=self::sellerId($tld->tld))){return TldRegistrar::none($seller!==null);}
        if(self::unsupported($reason)){return ($changeSeller??self::canChangeSeller())?self::SELL_ELSEWHERE:self::ASK_SELLER;}
        return $reason===self::NO_SELLER&&!($changeSeller??self::canChangeSeller())?self::ASK_SELLER:(self::FIXES[$reason]??'');
    }

    /** Stored history labels, which are the action names staff saw, mapped to what changed. */
    private const CHANGES=[
        'Edit reminder emails'=>'Reminder emails edited','Edit renewal schedule'=>'Renewal schedule edited',
        'Edit renewal invoices'=>'Renewal invoices edited','Edit price freshness'=>'Price freshness edited',
        'Test connection'=>'Connection tested','Edit API credentials'=>'API credentials changed',
        'Edit call limits'=>'Call limits changed','Set up TLD sales'=>'Sales set up',
        'Edit expiry reminder emails'=>'Reminder emails edited','Change early renewal'=>'Early renewal changed',
        'Edit auto-renew invoices'=>'Renewal invoices edited','Change late renewal'=>'Late renewal changed',
        'Edit staff review'=>'Staff review changed','Edit card fee'=>'Card fee changed','Edit restore cost'=>'Restore cost changed','Edit default rule'=>'Default pricing changed','Edit default pricing'=>'Default pricing changed','Save TLD override'=>'Prices changed','Use default rule'=>'Switched to Default pricing',
        'Select seller'=>'Registrar for new orders changed','Change registrar for new orders'=>'Registrar for new orders changed','Publish prices'=>'Prices published','Review TLD availability'=>'Terms changed',
        'Review lifecycle facts'=>'Grace and redemption changed','Sync TLD prices'=>'Prices synced',
        'catalogue_republish'=>'Prices published','catalogue_feed'=>'Prices synced','catalogue_facts'=>'Terms checked',
        'catalogue_defaults'=>'Default sales settings changed','catalogue_override'=>'Sales settings changed',
        'catalogue_seller'=>'Registrar for new orders changed','catalogue_retail'=>'Renewal price changed','catalogue_sync'=>'Price sync queued'];
    /** Large edits omit detail maps, so they cannot prove a TLD was unaffected. */
    private static function unknownSalesScope(array $input): bool
    {return !isset($input['rows'],$input['changes']);}
    private const SALES_SWITCH='Turn New sales on or off';
    /** The New sales switch in History, for the account or one TLD. The account that took the TLDs has only those. @return array{0:string,1:list<string>} */
    private static function salesSwitch(array $input,?string $ending): array
    {
        $names=static fn(string $key):array=>array_keys($ending===null?($input[$key]??[]):array_intersect_key($input[$key]??[],[$ending=>true]));
        [$moved,$rest]=[$names('rows'),$names('changes')];
        if(!isset($input['enabled'])){return [self::CHANGES['Select seller'],['Moved here: '.TldNames::summary($moved,2)]];}
        $count=static fn(string $key):int=>$ending===null?(int)($input['counts'][$key]??0):0;$new=$count('repriced');
        $to=$moved===[]?'':(\App\Models\Server::whereKey($input['seller'])->value('name')??'another registrar account');
        return ['New sales turned '.($input['enabled']?'on':'off'),array_filter([
            $moved===[]?null:'Moved to '.$to.': '.TldNames::summary($moved,2).($new?', '.number_format($new).' at a new price':''),
            rtrim((string)TldRegistrar::transfersPause($count('paused'),count($moved),$to,'paused'),'.'),
            $rest===[]?null:($input['enabled']?'Set to sell here: ':'Stopped selling: ').TldNames::summary($rest,2)])];
    }
    /** Newest first: time, change, reason and who made it. An entry that can't be read or worded is one line. Null when none can be decrypted. */
    public static function history(int $serverId,?int $tldId=null): ?array
    {
        $ending=null;
        $rows=\Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview::historyRows(\App\Models\Server::findOrFail($serverId));
        if($rows!==[]&&!array_filter($rows,static fn($r)=>!isset($r['unreadable']))){return null;}
        if($tldId){
            // A price sync is saved for the account; show it only on the TLDs it synced.
            $ending=Tld::whereKey($tldId)->value('tld');
            $rows=array_filter($rows,static function($r)use($tldId,$ending):bool {
                if($r['tld_id']??null){return $r['tld_id']===$tldId;}
                if(isset($r['tld'])){return $r['tld']===$ending;}
                if($r['action']==='Sync TLD prices'){return is_string($ending)&&(($r['input']['ending']??null)===$ending||in_array($ending,(array)($r['input']['endings']??[]),true));}
                if($r['action']==='Set up TLD sales'){return isset($r['input']['rows'][$ending]);}
                if($r['action']===self::SALES_SWITCH){return isset($r['input']['rows'][$ending])||isset($r['input']['changes'][$ending]);}
                if($r['action']==='Edit TLDs for sale'){return is_string($ending)&&(self::unknownSalesScope($r['input'])||isset($r['input']['rows'][$ending])||array_key_exists($ending,(array)($r['input']['changes']??[]))||($r['input']['rule_changed']??false));}
                return in_array($r['action'],['Edit card fee','Edit default rule','Edit default pricing','Publish prices'],true);
            });
        }
        if(!Staff::can(Staff::COSTS)){$rows=array_filter($rows,static fn($r)=>$r['action']!=='Edit restore cost');}
        // One row per sync, not one per TLD it wrote.
        $rows=self::outcomes(array_filter($rows,fn($r)=>$r['phase']!=='catalogue_imported'));
        $names=Staff::can('admin.users.view')?\App\Models\User::whereIn('id',array_column($rows,'actor_id'))->get(['id','first_name','last_name','email'])->mapWithKeys(fn($u)=>[$u->id=>trim($u->first_name.' '.$u->last_name)?:$u->email])->all():[];
        $by=static fn($r)=>$r['actor_id']===null?'System':($names[$r['actor_id']]??'Staff #'.$r['actor_id']);
        $at=static fn($r):string=>\Carbon\CarbonImmutable::parse($r['at'])->toIso8601String();
        // Older single-ending edits saved only the id. Resolve them together on the account page.
        $ids=$tldId?[]:array_filter(array_column($rows,'tld_id'));
        $endings=$ids?Tld::whereIn('id',$ids)->pluck('tld','id')->all():[];
        $line=static function($r)use($tldId,$ending,$by,$at,$endings){
            $change=self::CHANGES[$r['action']]??($r['action']?:HistoryWords::UNREADABLE);
            if($r['action']==='Sync TLD prices'&&is_string($r['input']['ending']??null)){$change.=' for .'.$r['input']['ending'];}
            $detail=[];
            if($r['action']===self::SALES_SWITCH){[$change,$detail]=self::salesSwitch($r['input'],$ending);}
            if(($rule=SiteRules::change($r))!==null){[$change,$line]=$rule;if($line!==null){$detail[]=$line;}}
            if($r['action']==='catalogue_republish'){$detail[]='.'. $r['tld'].': Prices recalculated using the current pricing and sales settings.';}
            if($r['action']==='catalogue_feed'){$detail[]='.'. $r['tld'].': Registrar costs checked.';}
            if($r['action']==='catalogue_facts'){$detail[]='.'. $r['tld'].': Registrar terms and requirements checked.';}
            if($r['action']==='Edit call limits'){
                foreach(['day'=>['Daily calls',''],'search'=>['Domain search','%'],'minute'=>['Calls per minute','']] as $key=>[$label,$unit]){
                    $old=$r['before']['call_limits'][$key]??null;$new=$r['after']['call_limits'][$key]??null;
                    if($old!==$new){$detail[]=$label.': '.($old===null?'Missing':$old.$unit).' → '.($new===null?'Missing':$new.$unit);}
                }
            }
            if($r['action']==='Edit restore cost'){
                $values=array_unique(array_map(static fn($state)=>MoneyDisplay::charge($state['restore_cost']),[$r['before'],$r['after']]));
                $detail[]=implode(' → ',$values);
                if(count($values)===1){$change='Restore cost saved';}
            }
            if($r['action']==='Edit TLDs for sale'){
                $change='Sales settings changed';$input=$r['input'];
                $edited=$tldId?array_intersect_key((array)($input['rows']??[]),[$ending=>true]):(array)($input['rows']??[]);
                foreach(array_slice($edited,0,5,true) as $name=>$row){
                    $parts=[];
                    foreach($row['new'] as $field=>$value){
                        if(array_key_exists($field,$row['old']??[])&&$row['old'][$field]===$value){continue;}
                        $parts[]=match($field){
                            'choice'=>match($value){'sell'=>'Sell','skip'=>"Don't sell",default=>'Use default rule'},
                            'longest'=>$value===null?'default term':'up to '.$value.' years',
                            'transfer'=>'transfers '.($value===null?'follow default':($value?'on':'off')),
                            default=>null};
                    }
                    if(array_filter($parts)!==[]){$detail[]='.'. $name.': '.implode('; ',array_filter($parts));}
                }
                if($edited===[]&&(array)($input['changes']??[])===[]&&!self::unknownSalesScope($input)&&!($input['rule_changed']??false)){$change='No sales settings changed';}
                if(($input['rule_changed']??false)&&isset($input['rule'])){$rule=$input['rule'];$detail[]='Default: '.($rule['mode']==='only'?"don't sell new TLDs":'sell new TLDs').'; '.($rule['max_cost']===null?'no cost limit':'cost limit USD '.$rule['max_cost']).'; up to '.$rule['years'].' years; transfers '.($rule['transfers']?'on':'off');}
                if($detail===[]&&is_string($ending)&&array_key_exists($ending,(array)($input['changes']??[]))){$detail[]='.'. $ending.': '.($input['changes'][$ending]===null?'New sales stopped':'Sales terms updated');}
                if(self::unknownSalesScope($input)&&$edited===[]&&(!is_string($ending)||!array_key_exists($ending,(array)($input['changes']??[])))){
                    $counts=$input['counts']??[];$count=max((int)($counts['rows']??0),(int)($counts['added']??0)+(int)($counts['removed']??0),(int)($counts['cleared']??0));
                    if($count>0){$change='Sales changed for '.$count.' TLDs';}
                    $detail[]='For this account; affected TLDs were not recorded.';
                }
            }
            if(!$tldId){
                $suffix=$endings[$r['tld_id']??0]??null;
                if($r['action']==='Set up TLD sales'&&!empty($r['input']['rows'])){
                    $change.=' for '.TldNames::summary(array_keys($r['input']['rows']),2);
                }elseif($suffix!==null&&in_array($r['action'],['Save TLD override','Use default rule','Change registrar for new orders','Select seller','Publish prices'],true)){
                    $change.=' for .'.$suffix;
                }
            }
            $phase=(string)$r['phase'];
            if(in_array($r['action'],['Pause or resume orders','Turn Registrar requests on or off'],true)){
                $enabled=$r['after']['processing']??$r['input']['enabled']??null;
                $change=$phase==='completed'&&is_bool($enabled)?'Registrar requests turned '.($enabled?'on':'off'):'Registrar requests';
            }
            if($r['action']==='Test connection'){
                if($phase==='connection_requested'){$change='Connection test';}
                if($phase==='connection_verified'){$detail[]='Passed';}
                if(in_array($phase,['connection_unverified','connection_refused'],true)){$detail[]='Failed';$phase='connection_unverified';}
            }
            if(str_ends_with($phase,'_requested')){$change.=' started';}elseif(str_ends_with($phase,'_refused')){$change.=': refused';}elseif($phase==='publication_completed'){$change.=': publishing finished';}
            $reason=(string)($r['reason']??''); // Catalogue observation audits have no staff-entered reason.
            if(in_array($reason,['Turned on','Turned off'],true)&&$change==='Registrar requests '.lcfirst($reason)){$reason='';}
            return ['time'=>$at($r),'change'=>$change,'reason'=>implode('. ',[...$detail,...($reason===''?[]:[$reason])]),'by'=>$by($r),...(isset($r['tld'])?['tld'=>(string)$r['tld']]:[])];
        };
        return array_map(static function($r)use($line,$by,$at){
            try{if(!isset($r['unreadable'])){return $line($r);}}catch(\PDOException $e){throw $e;}catch(\Throwable $e){report($e);}
            return ['time'=>$at($r),'change'=>HistoryWords::UNREADABLE,'reason'=>'','by'=>$by($r)];
        },array_reverse(array_values($rows)));
    }
    /** A change that asks the registrar first is audited when it starts, when it has a result and when it ends. Staff read one row: the result,
     * or the last thing known when there is none. */
    private static function outcomes(array $rows): array
    {
        $asked='/^(?:connection|processing|authentication|verification)_(requested|finished|refused)$/D';$results=[];$ends=[];
        foreach($rows as $r){
            if(!isset($r['key'])){continue;}
            if(!preg_match($asked,(string)$r['phase'],$m)){$results[$r['key']]=true;}elseif($m[1]!=='requested'){$ends[$r['key']]=true;}
        }
        return array_filter($rows,static fn($r)=>!isset($r['key'])||!preg_match($asked,(string)$r['phase'],$m)||!isset($results[$r['key']])&&($m[1]!=='requested'||!isset($ends[$r['key']])));
    }
    /** Account history: settings and price changes, newest first. Back-to-back system runs of one kind read as one
     * row with a count, so they don't push staff changes off the first page. */
    public static function accountHistory(int $serverId): ?array
    {
        $rows=self::history($serverId);
        return $rows===null?null:self::group($rows);
    }
    /** Seconds between two rows of one system run. Runs further apart, such as daily ones, stay separate rows. */
    private const RUN_GAP=60;
    /** Rows newest first. A run of system rows of one kind, one per TLD, becomes one row naming the TLDs. */
    public static function group(array $rows): array
    {
        $out=[];
        foreach($rows as $row){
            $last=count($out)-1;
            if(isset($row['tld'])&&$row['by']==='System'&&$last>=0&&$out[$last]['by']==='System'&&($out[$last]['kind']??$out[$last]['change'])===$row['change']&&isset($out[$last]['tlds'])
                &&abs(strtotime((string)$out[$last]['oldest'])-strtotime((string)$row['time']))<=self::RUN_GAP){
                $out[$last]['tlds'][]=$row['tld'];$out[$last]['oldest']=$row['time'];continue;
            }
            $out[]=isset($row['tld'])&&$row['by']==='System'?[...$row,'kind'=>$row['change'],'tlds'=>[$row['tld']],'oldest'=>$row['time']]:$row;
        }
        return array_map(static function(array $row):array {
            if(!isset($row['tlds'])){return $row;}
            $tlds=array_values(array_unique($row['tlds']));$change=$row['kind'];unset($row['tlds'],$row['kind'],$row['tld'],$row['oldest']);
            if(count($tlds)===1){return [...$row,'change'=>$change];}
            $note=($at=strpos($row['reason'],': '))!==false?substr($row['reason'],$at+2):'';
            return [...$row,'change'=>$change.' for '.count($tlds).' TLDs','reason'=>trim(\Paymenter\Extensions\Servers\Domains\Presentation\TldNames::summary($tlds).': '.$note,' :')];
        },$out);
    }
    /** Plain causes for the stored catalogue failure codes. */
    public const CAUSES=['read_failed'=>'Registrar read failed','read_unavailable'=>'Registrar read failed',
        'read_exception'=>'Unexpected error during the read','read_deadline'=>"Registrar didn't answer in time",
        'read_no_evidence'=>'Registrar returned no prices','read_identity_changed'=>'Registrar account changed during the read',
        'account_unavailable'=>'Registrar account not found','binding_mismatch'=>'Registrar account changed',
        'configuration_unverified'=>"Couldn't verify the registrar account settings",
        'encryption_unavailable'=>"Can't read saved credentials. Ask your site admin",'storage_unavailable'=>'Database error',
        'catalogue_reader_unavailable'=>"Couldn't load the registrar account's settings",
        'catalogue_acceptance_unavailable'=>'TLDs for sale not saved for this account','catalogue_acceptance_changed'=>'TLDs for sale changed during the sync',
        'catalogue_evidence_missing'=>'Registrar returned no prices for this TLD',
        'catalogue_evidence_invalid'=>'Registrar returned prices for terms this account does not support',
        'catalogue_call_capacity'=>"Our call limit cannot cover the price sync",
        'catalogue_import_failed'=>"Couldn't save the new prices",'catalogue_interrupted'=>'Sync stopped before it finished'];
    /** Price-read failures staff must fix, each with its next step, or none where the account page's own notice has it. We retry every other failure automatically. */
    public const SYNC_STEPS=['account_unavailable'=>'Check this registrar account on Registrars.',
        'binding_mismatch'=>'','configuration_unverified'=>'','catalogue_reader_unavailable'=>'',
        'encryption_unavailable'=>'Ask your site admin to check the encryption key.',
        'catalogue_acceptance_unavailable'=>'Open TLDs & pricing and save the TLDs for sale for this account.',
        'catalogue_evidence_invalid'=>'Open TLDs & pricing and check the terms for this account.',
        'catalogue_call_capacity'=>'Raise the daily call limit with Edit on API calls.'];
    public static function syncStep(?string $code): ?string { return self::SYNC_STEPS[$code]??null; }
    public static function syncCause(?string $code): string { return self::CAUSES[$code]??self::CAUSES['read_exception']; }
    /** The current price sync failure: an active hold, or a retained failure newer than the latest saved prices.
     * Returns the plain cause and the failure time (null when the stored failure has no time). */
    public static function syncFailure(int $serverId, ?\Carbon\CarbonImmutable $lastPrices=null): ?array
    { $s=self::catalogue()->progress($serverId);return empty($s['failure'])?null:['cause'=>self::syncCause($s['failure']),'timestamp'=>$s['failed_at']??null,'at'=>isset($s['failed_at'])?\Paymenter\Extensions\Servers\Domains\Presentation\StaffTime::at((int)$s['failed_at']):null]; }
    /** The plain cause for a failure code. A call-capacity failure names the calls needed and left when we know them.
     * The TLD list and the staff alert use the same words; the alert keeps the numbers from when it fired. */
    public static function currentCause(int $serverId, ?string $code): string { return self::syncCause($code); }
}
