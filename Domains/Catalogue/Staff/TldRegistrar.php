<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue\Staff;
use App\Models\Server;
use Illuminate\Support\{Facades\Blade,HtmlString};
use Paymenter\Extensions\Servers\Domains\Catalogue\{Facts,OfferState,StaffCatalogue,StaffCommands};
use Paymenter\Extensions\Servers\Domains\Catalogue\Publication\SellerAvailability;
use Paymenter\Extensions\Servers\Domains\Catalogue\Publication\OfferTerms;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\{Account,SalesPolicy,Tld};
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeReason;
use Paymenter\Extensions\Servers\Domains\Presentation\{Fact,Reader,TldNames};
use Paymenter\Extensions\Servers\Domains\Admin\Actions\SettingsActions;
use Paymenter\Extensions\Servers\Domains\Registrars\{Accounts\AccountBindings, Dispatch\Accounts};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\RegistrarFacts;
use Paymenter\Extensions\Servers\Domains\Catalogue\Publication\{OfferPublication,OfferReader};
/** Registrar-choice wording lives here so the TLD page and dialog use the same causes. */
final class TldRegistrar
{
    private static function name(string $registrar): string {return Accounts::displayName($registrar)??'registrar';}
    private const NO_PRICES='No eligible prices saved.';
    private static function unreadablePrice(string $registrar,string $ending): string
    {return 'The saved '.self::name($registrar).' price for .'.$ending." can't be read.";}

    /** @return array<int,array{label:string,reason:?string,disabled:bool,price_issue:bool}> */
    public static function choices(int $id, ?bool $register=null, ?bool $transfer=null): array
    {
        $ending=Tld::findOrFail($id)->tld;$out=[];
        $policy=SalesPolicy::where('tld',$ending)->first();
        $register??=$policy?->register_enabled??false;
        $transfer??=$policy?->transfer_enabled??false;
        $rows=Tld::where('tld',$ending)->get()->keyBy('server_id');
        $servers=Server::whereIn('id',Account::pluck('server_id'))->orderBy('id')->get()->keyBy('id');
        $clock=app(Clock::class);
        foreach(Account::whereIn('server_id',$servers->keys())->orderBy('server_id')->get() as $account){
            $server=$servers[$account->server_id];
            $row=$rows[$account->server_id]??null;
            $prices=SellerAvailability::state($account,$row);
            $off=!$server->enabled||$server->extension!=='Domains';
            $facts=self::facts($account,$row);
            $unsupported=self::termsReason($account,$row,$facts,$clock->now(),$register,$transfer);
            $priceIssue=!$off&&$unsupported===null&&$prices!==SellerAvailability::READY;
            $reason=match(true){
                $off=>'This registrar account is off.',
                $unsupported!==null=>$unsupported,
                $prices===SellerAvailability::UNREADABLE=>self::unreadablePrice($account->registrar_key,$ending),
                $priceIssue=>self::NO_PRICES,
                default=>match(Accounts::salesStop($account)){null=>null,RuntimeReason::SalesOff=>TldFacts::SALES_OFF.' for this account.',default=>'Registrar requests are off for this account.'},
            };
            $out[(int)$account->server_id]=['label'=>(string)$server->name,'reason'=>$reason,'disabled'=>$reason!==null,'price_issue'=>$priceIssue];
        }
        return $out;
    }

    /** What the New sales dialog will do, or null when no TLD is touched. */
    public static function salesSwitch(array $plan): ?string
    {
        $say=static fn(int $n,string $one,string $many):string=>number_format($n).' '.($n===1?$one:$many);
        [$moved,$rest]=[count($plan['moved']),count($plan['stopped'])];
        $names=$rest===0?'':': '.TldNames::summary($plan['stopped'],2);
        if($moved===0){return $rest===0?null:$say($rest,'TLD stops','TLDs stop').' selling'.$names.'.';}
        $to=(string)Server::whereKey($plan['to'])->value('name');
        return implode(' ',array_filter([$say($moved,'TLD moves','TLDs move').' to '.$to.($plan['repriced']?', '.number_format($plan['repriced']).' at a new price':'').'.',
            self::transfersPause($plan['paused'],$moved,$to),$rest?$say($rest,'stops','stop').' selling'.$names.'.':null]));
    }
    /** Moved TLDs that sell transfers in, at an account that can't take them yet. The dialog and History say it the same way. */
    public static function transfersPause(int $n,int $moved,string $account,string $verb='pause'): ?string
    { return $n===0?null:'Transfer sales '.($n===$moved?'':'for '.number_format($n).' of them ').$verb.' until '.$account.' is ready.'; }

    public static function selectable(array $choices, ?int $except=null): bool
    {
        foreach($choices as $id=>$choice){
            if($id!==$except&&!$choice['disabled']){return true;}
        }
        return false;
    }

    /** Can an account other than the one that takes new orders sell this TLD? An account without a row for it has no prices. */
    public static function alternative(Tld $tld, ?int $seller): bool
    { return Tld::where('tld',$tld->tld)->where('server_id','!=',$seller??$tld->server_id)->exists()&&self::selectable(self::choices((int)$tld->id),$seller); }

    public static function none(bool $other=false): string
    {return $other?'No other eligible registrar.':'No eligible registrar.';}

    /** Status comes from the account feed, even when the account has no local row for this TLD. */
    public static function priceRecovery(array $choices): array
    {
        $catalogue=StaffCatalogue::routed();
        $out=[];
        foreach($choices as $id=>$choice){
            if(!$choice['price_issue']){continue;}
            try{$status=$catalogue?->progress($id)??[];}catch(\Throwable){$status=[];}
            $state=$status['state']??null;
            $queued=$state==='queued'&&(isset($status['due_at'])||!empty($status['remaining']));
            $failure=$status['failure']??null;
            $applying=!empty($status['remaining'])&&isset($status['succeeded_at']);
            $updated=$failure===null&&!$applying&&$state==='ready'&&isset($status['succeeded_at'])?Fact::date((int)$status['succeeded_at'],Reader::Staff):null;
            $reason=match(true){
                $failure!==null=>$choice['reason'].' Price sync failed. '.rtrim(TldFacts::syncCause($failure),'.').'.',
                $applying=>$choice['reason'].' Saving the latest prices.',
                $state==='running'=>$choice['reason'].' Price sync is running for this account.',
                $queued=>$choice['reason'].' Price sync queued.',
                default=>$choice['reason'],
            };
            $url=self::canRecheck($id,$status)?RegistrarFacts::accountUrl($id):null;
            $out[$id]=['label'=>$choice['label'],'reason'=>$reason,'updated'=>$updated,'url'=>$url];
        }
        return $out;
    }

    public static function canRecheck(int $id,?array $status=null): bool
    {
        // The account action also needs a bound TLD to enter the existing import writer.
        if(!SettingsActions::syncAll($id)->isVisible()){return false;}
        try{
            $status??=StaffCatalogue::routed()?->progress($id)??[];
            if(isset($status['failure'])||in_array($status['state']??null,['running','retrying'],true)
                ||($status['state']??null)==='queued'&&(isset($status['due_at'])||!empty($status['remaining']))){return false;}
            $binding=AccountBindings::binding(Account::where('server_id',$id)->sole());
            $first=Tld::where('server_id',$id)->orderBy('id')->first();
            return $first!==null&&$first->account_fingerprint===$binding->fingerprint&&$first->registrar_key===$binding->registrarKey;
        }catch(\Exception){return false;}
    }

    /** One paragraph for each registrar that can't be chosen, starting with its name. It stands outside the native select, so it stays visible when that opens. */
    public static function choiceSummary(array $choices): HtmlString
    {
        $prices=self::priceRecovery($choices);
        $lines=self::selectable($choices)?[]:[$choices===[]?e(self::none()):'No registrar can take new orders:'];
        foreach($choices as $id=>$choice){
            $price=$prices[$id]??null;
            $reason=$price['reason']??$choice['reason'];
            if($reason===null){continue;}
            $line='<strong>'.e($choice['label']).':</strong> '.e($reason);
            if(isset($price['updated'])){$line.=' Prices updated '.view('domains::components.panel.fact',['fact'=>$price['updated']])->render().'.';}
            if(($url=$price['url']??null)!==null){
                $line.=' '.Blade::render('<x-filament::link :href="$url" size="sm">{{ $label }}</x-filament::link>',['url'=>$url,'label'=>'Open '.$choice['label']]);
            }
            $lines[]=$line;
        }
        // Spans, because Filament puts this inside a paragraph.
        return new HtmlString($lines===[]?'':'<span class="domains-reasons"><span>'.implode('</span><span>',$lines).'</span></span>');
    }

    private static function facts(Account $account,?Tld $row): ?Facts
    {
        if($row===null||$row->account_fingerprint!==$account->account_fingerprint||$row->registrar_key!==$account->registrar_key){return null;}
        try{return OfferState::facts($row->catalogue_facts);}catch(\Exception){return null;}
    }
    public static function transferRefusal(string $ending): string
    {
        return 'This registrar does not offer transfers for .'.$ending.'. Turn off transfers or choose another registrar.';
    }

    /** Known terms must fit the proposed sale. The writer can record intent while independent terms are pending. */
    private static function termsReason(Account $account,?Tld $row,?Facts $facts,\DateTimeImmutable $now,bool $register,bool $transfer): ?string
    {
        if(!$row||!$facts){return null;}
        $ending=$row->tld;$registrar=(string)$account->registrar_key;
        $cause=static fn():string=>TldFacts::unmet(OfferTerms::unsupportedCause($facts,$registrar,$ending)).' for .'.$ending.'.';
        $base=OfferTerms::termsBlock($facts,$registrar,$ending,false,1,false,$now);
        if($base==='unsupported_facts'){return $cause();}
        if($base==='unsupported_term'){return 'This registrar does not offer annual renewals for .'.$ending.'.';}
        if(!$facts->fresh($now)){return null;}
        try{
            $intent=OfferState::decode($row->catalogue_intent);
            $defaults=OfferState::decode($account->catalogue_defaults);
        }catch(\Throwable){return "Saved sales settings can't be read for .".$ending.'.';}
        $longest=(int)($intent['longest']??$defaults['defaultLongest']??1);
        if(($register||!$transfer)&&($block=OfferTerms::termsBlock($facts,$registrar,$ending,true,$longest,false,$now))!==null){
            return $block==='unsupported_facts'?$cause():'This registrar has no registration term within the saved limit for .'.$ending.'.';
        }
        if($transfer&&OfferTerms::termsBlock($facts,$registrar,$ending,false,$longest,true,$now)!==null){
            return self::transferRefusal($ending);
        }
        return null;
    }
    public static function refusal(\Throwable $error,array $data,?int $id): ?string
    {
        $ending=$id?Tld::whereKey($id)->value('tld'):null;
        if($ending===null){return 'This TLD changed. Reload the page and choose its registrar again.';}
        $account=Account::where('server_id',(int)($data['seller']??0))->first();
        $terms=null;
        if($error->getMessage()===OfferTerms::WIDENING_REQUIRED&&$account!==null){
            $row=Tld::where('server_id',$account->server_id)->where('tld',$ending)->first();
            $clock=app(Clock::class);
            $terms=self::termsReason($account,$row,self::facts($account,$row),$clock->now(),
                (bool)($data['register']??false),(bool)($data['transfer']??false));
        }
        return match($error->getMessage()){
            StaffCommands::OFFER_MISSING,StaffCommands::PRICE_MISSING=>self::NO_PRICES,
            StaffCommands::PRICE_UNREADABLE=>self::unreadablePrice($account?->registrar_key??'',$ending),
            StaffCommands::ACCOUNT_MISSING=>'This registrar account was removed. Choose another registrar.',
            OfferPublication::ACCOUNT_OFF=>'This registrar account is off. Turn it on in Servers.',
            OfferTerms::WIDENING_REQUIRED=>$terms===null?null:$terms.' Nothing was saved.',
            OfferReader::BINDING_CHANGED,OfferTerms::PRICE_CHANGED,OfferPublication::GROUP_CHANGED,OfferPublication::OFFER_GONE=>'Saved registrar prices changed. Reopen Change registrar and try again.',
            default=>null,
        };
    }
}
