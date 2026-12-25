<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Actions;
use App\Models\Server;
use Filament\Actions\Action;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\TldResource\Pages\SetUpSales;
use Paymenter\Extensions\Servers\Domains\Catalogue\{Pricing, SalesSetup, StaffCatalogue, TermSupport};
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\{SalesSetupReview, SellTable, Snapshots, TldFacts};
use Paymenter\Extensions\Servers\Domains\Models\{SalesPolicy, Tld};
use Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay;
use Paymenter\Extensions\Servers\Domains\Presentation\State;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
use Paymenter\Extensions\Servers\Domains\Support\UnexpectedError;
/** Sell here on TLDs & pricing: one TLD's new orders go to another registrar through the same reviewed save as Set up sales.
 * Existing domains stay where they are. */
final class SellHere
{
    public const KEEP='keep';
    public const DEFAULT='default';

    /** A move can write fixed prices and the longest term, so it needs those rights as well. */
    public static function allowed(): bool
    {
        return Staff::can(Staff::COSTS)&&SetUpSales::canAccess()&&!array_filter(['acceptance','publish','override'],static fn(string $right)=>!Staff::can(Review::permission($right)));
    }

    public static function action(): Action
    {
        $plan=static fn($livewire):array=>$livewire->move;
        $table=static fn(string $choice)=>Html::make(static fn($livewire):View=>view('domains::admin.sell-here',['move'=>$livewire->move,'plan'=>$livewire->move['choices'][$choice]??null]));
        return Action::make('sellHere')
            ->modalHeading(static fn($livewire)=>'Move new .'.($plan($livewire)['tld']??'').' orders to '.($plan($livewire)['to']??'').'?')
            ->modalWidth('lg')->modalSubmitActionLabel('Move orders')
            ->modalFooterActions(static fn(Action $action)=>[$action->getModalCancelAction(),$action->getModalSubmitAction()])
            ->modalFooterActionsAlignment(\Filament\Support\Enums\Alignment::End)
            ->modalSubmitAction(static fn(Action $action,$livewire)=>collect($plan($livewire)['choices']??[])->whereNotNull('review_key')->isEmpty()?$action->disabled():$action)
            ->mountUsing(static function(Schema $schema,array $arguments,$livewire,Action $action):void {
                abort_unless(self::allowed(),403);
                try{$livewire->move=self::plan((string)($arguments['tld']??''),(int)($arguments['server']??0));}
                catch(\Throwable $error){self::refused($error,(int)($arguments['server']??0));$action->cancel();}
                $schema->fill(['pricing'=>self::KEEP]);
            })
            ->schema(static fn($livewire)=>[
                ToggleButtons::make('pricing')->hiddenLabel()->grouped()->required()->extraAttributes(['class'=>'domains-move-choice'])
                    ->options(static fn($livewire)=>array_intersect_key([self::KEEP=>'Keep prices',self::DEFAULT=>'Default pricing'],$plan($livewire)['choices']??[])),
                $table(self::KEEP)->visibleJs("\$get('pricing') !== '".self::DEFAULT."'"),
                $table(self::DEFAULT)->visibleJs("\$get('pricing') === '".self::DEFAULT."'"),
            ])
            ->action(static function(array $data,$livewire,Action $action):void {
                abort_unless(self::allowed(),403);
                $move=$plan=$livewire->move;$choice=$plan['choices'][$data['pricing']]??null;
                if(!isset($choice['review_key'])){$action->halt();}
                try{
                    $result=SalesSetup::routed()->save($move['server'],[$move['tld']],$choice['options'],$choice['review_key'],
                        'Moved new orders'.($move['from']===null?'':' from '.$move['from']).' to '.$move['to'].'. '.($data['pricing']===self::KEEP?'Kept prices.':'Default pricing.'));
                }catch(\Throwable $error){
                    if(!$error instanceof \DomainException||$error->getMessage()!==Review::CHANGED){self::refused($error,$move['server']);$action->halt();}
                    // Nothing was saved. The dialog stays open on the new amounts, and saving again needs their review.
                    try{$livewire->move=[...self::plan($move['tld'],$move['server']),'changed'=>true];}
                    catch(\Throwable $error){self::refused($error,$move['server']);$action->cancel();}
                    $action->halt();
                }
                $livewire->movedOrders();
                $checking=SalesSetupReview::saleState($result['outcomes'][$move['tld']])===State::Checking;
                Notification::make()->success()->title('New .'.$move['tld'].' orders go to '.$move['to'])
                    ->body($checking?SalesSetupReview::termsCheck($result['outcomes'][$move['tld']],true):null)->send();
            });
    }

    private static function refused(\Throwable $error,int $server): void
    {
        UnexpectedError::log($error,'Sell here',$server);
        Notification::make()->danger()->persistent()->title("Couldn't move orders")->body($error instanceof \DomainException&&$error->getMessage()===Review::CHANGED
            ?'The registrar for new orders changed. Check the row and try again.':SettingsRefusals::refusal($error,'set_up_sales',server:$server))->send();
    }

    /** Both price choices, each as the reviewed save would leave it. */
    private static function plan(string $tld,int $server): array
    {
        $policy=SalesPolicy::where('tld',$tld)->first();
        $rows=TldFacts::bound(Tld::query()->where('tld',$tld))->get()->keyBy('server_id');
        $seller=$rows[(int)$policy?->server_id]??null;$target=$rows[$server]??null;
        if($target===null||$seller?->is($target)){throw new \DomainException(Review::CHANGED);}
        $names=Server::whereIn('id',[$seller?->server_id,$server])->pluck('name','id');
        $from=$seller===null?null:TldFacts::registrar((string)$seller->registrar_key);$to=TldFacts::registrar((string)$target->registrar_key);
        // Two accounts of one registrar are told apart by their own names.
        if($from===$to){[$from,$to]=[(string)$names[$seller->server_id],(string)$names[$server]];}
        $catalogue=StaffCatalogue::routed();$now=$seller===null?[]:$catalogue->matrix(collect([$seller]),1)['rows'][0]['prices']??[];
        $facts=$catalogue->page(collect([$target]),holders:false)[$target->id];
        // A TLD nobody sells, or one staff stopped, starts selling at the new registrar.
        $sold=['register'=>(bool)$policy?->register_enabled,'transfer'=>(bool)$policy?->transfer_enabled];if(!in_array(true,$sold,true)){$sold=['register'=>true,'transfer'=>true];}
        // The years customers can register for today come along when this account's own limit is shorter.
        $years=$seller===null?0:$catalogue->setting($seller,'max_years');$longest=$years>$catalogue->setting($target,'max_years')?$years:null;
        $limits=[];
        foreach(array_keys(SellTable::SALES) as $sale){$limits[$sale]=StaffCatalogue::limit($tld,$facts['facts'],$facts['offers'],$sale,1);}
        $preview=static function(array $pricing)use($server,$tld,$sold,$longest,$to,$target,$now,$limits):array {
            $options=[...$sold,'longest'=>$longest,...$pricing];$review=SalesSetup::routed()->preview($server,[$tld],$options);$row=$review['rows'][$tld];
            $prices=[];
            foreach(array_keys(SellTable::SALES) as $sale){
                if(!($sold[$sale]??true)||!StaffCatalogue::open((string)$target->registrar_key,$tld,$sale)){continue;}
                $after=$row['prices'][$sale.':1']??[];$sells=self::sells($after);
                $prices[$sale]=['was'=>$now[$sale]['price']??null,'price'=>$after['after']??null,'from'=>$now[$sale]['profit']??null,
                    // The loss that stops a sale stays in sight.
                    'to'=>$sells||($after['reason']??null)==='below_cost'?$after['profit']??null:null,'refused'=>$sells?null:$limits[$sale]??State::NotForSale->label()];
            }
            return ['options'=>$options,'review_key'=>$row['status']==='blocked'?null:$review['review_key'],'prices'=>$prices,...self::notes($row,array_keys($prices),$to,$target)];
        };
        $keep=$preview(['pricing'=>'keep']);
        // The target's own pricing stays when it already gives today's prices. Otherwise they are saved as fixed ones.
        $moved=array_filter($keep['prices'],static fn(array $p,string $sale)=>$limits[$sale]===null&&$p['was']!==null&&self::cents($p['was'])!==self::cents($p['price']),ARRAY_FILTER_USE_BOTH);
        $choices=[self::KEEP=>$keep];
        if($keep['review_key']!==null&&$moved!==[]){
            $fixed=static fn(string $sale)=>$now[$sale]['price']??$keep['prices'][$sale]['price']??$now['renew']['price']??null;
            $choices[self::KEEP]=$preview(['pricing'=>'custom','rule'=>['mode'=>'fixed','fixed_register'=>$fixed('register'),'fixed_renew'=>$fixed('renew'),'fixed_transfer'=>$fixed('transfer')]]);
        }
        if(!Pricing::hasOwn($target)){$choices[self::DEFAULT]=$keep;}
        elseif(Staff::can(Review::permission('remove_override'))){$choices[self::DEFAULT]=$preview(['pricing'=>'default']);}
        return compact('tld','server','from','to','choices');
    }

    /** On sale after the move, at once or when the registrar's terms are read. */
    private static function sells(array $price): bool
    { return ($price['available']??false)||SalesSetupReview::waits($price['reason']??null); }

    /** What customers can buy today and after the move, by each sale the table shows and years, and why the first refused term isn't sold.
     * @return array<string,array{today:array<int,string>,after:array<int,string>,reason:?string}> */
    private static function terms(array $row,array $shown): array
    {
        $terms=[];
        foreach(array_intersect($row['actions_after'],$shown) as $sale){
            $terms[$sale]=['today'=>[],'after'=>[],'reason'=>null];
            foreach(TermSupport::saleYears($sale) as $years){
                $key=$sale.':'.$years;$price=$row['prices'][$key];
                if(isset($row['previous_sales'][$key])){$terms[$sale]['today'][$years]=$row['previous_sales'][$key];}
                if(self::sells($price)){$terms[$sale]['after'][$years]=$price['after'];}else{$terms[$sale]['reason']??=$price['reason'];}
            }
        }
        return $terms;
    }

    /** What the 1-year prices above don't show about registrations. Losing the 1-year one is a warning.
     * @return array{warnings:list<string>,notes:list<string>} */
    private static function registrations(array $today,array $after): array
    {
        $warnings=$notes=[];if($today===[]||$after===[]){return compact('warnings','notes');}
        $years=array_keys($after);$to=max($years);
        if(array_diff_key($today,$after)!==[]){
            $says='New registrations are '.match(true){$to===1=>'one year',$years===range(1,$to)=>'up to '.$to.' years',default=>SettingsActions::years($years)}.' only.';
            if(isset($today[1])&&!isset($after[1])){$warnings[]=$says;}else{$notes[]=$says;}
        }
        // A new 1-year price stands in the table above, so longer ones are no surprise.
        $changed=array_keys(array_filter($after,static fn(string $price,int $years)=>isset($today[$years])&&self::cents($today[$years])!==self::cents($price),ARRAY_FILTER_USE_BOTH));
        if($changed!==[]&&$changed[0]>1){$notes[]='Prices change for '.$changed[0].' years'.($changed[0]<$to?' and more':'').'.';}
        return compact('warnings','notes');
    }

    private static function cents(?string $amount): ?string {return $amount===null?null:MoneyDisplay::charge($amount);}
    /** What else saving changes, or why it can't save. @return array{warnings:list<string>,notes:list<string>} */
    private static function notes(array $row,array $shown,string $to,Tld $target): array
    {
        if($row['status']==='blocked'){return ['warnings'=>[],'notes'=>[SalesSetupReview::blocked($row['reason'],$to)]];}
        $terms=self::terms($row,$shown);$stops=[];
        // A sale customers don't have today can't stop, unless the TLD sells nothing yet and starts here.
        foreach(array_filter($terms,static fn(array $sale)=>$sale['today']!==[])?:$terms as $sale=>$term){
            if($term['after']===[]){$stops[lcfirst((string)SalesSetupReview::priceNote($sale.':1',$term['reason'],SalesSetupReview::accountOff($row)))][]=$sale==='register'?'registrations':'transfers';}
        }
        $warnings=array_map(static fn(string $why,array $sales)=>'New '.implode(' and ',$sales).' stop after the move: '.$why.'.',array_keys($stops),$stops);
        $registrations=self::registrations($terms['register']['today']??[],$terms['register']['after']??[]);
        $warnings=[...$warnings,...$registrations['warnings']];$notes=$registrations['notes'];
        if(SalesSetupReview::saleState($row)===State::Checking){$notes[]=SalesSetupReview::termsCheck($row,false);}
        [$was,$renewal]=[self::cents($row['retained_before']),self::cents($row['retained_after'])];
        if($was!==null&&$renewal!==null&&$was!==$renewal&&($count=Snapshots::holders(collect([$target]))->sum())>0){
            $warnings[]=number_format($count).' .'.$target->tld.($count===1?' domain':' domains').' already at '.$to.' will renew at '.$renewal.', not '.$was.'.';
        }
        return compact('warnings','notes');
    }
}
