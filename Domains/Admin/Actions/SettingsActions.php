<?php
// Enom 444f31c pricing/setup action layout; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Actions;
use Paymenter\Extensions\Servers\Domains\Support\AccountPageReads;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\WhatYouSell;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Value;
use Paymenter\Extensions\Servers\Domains\Catalogue\{
    CatalogueFreshness, OfferState, Pricing, SalesMove, SalesSetup, StaffCatalogue, TermSupport,
};
use Paymenter\Extensions\Servers\Domains\Admin\Support\{FieldRules, HelpHint};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{CardFee, PricingRule, PricingRules};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, AccountReadBudget};
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\{SalesSetupReview, SettingsCatalogue, TldFacts, TldRegistrar};
use Paymenter\Extensions\Servers\Domains\Catalogue\Publication\{OfferTerms, ReviewedPublication};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\{Money\MoneyDisplay, Presentation\Fact, Presentation\Reader, Presentation\StaffTime, Presentation\State};
use Filament\Actions\{Action,ActionGroup};
use Filament\Forms\Components\{Checkbox,Hidden,Radio,Select,Textarea,TextInput};
use Filament\Schemas\Components\{Text,View};
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\{Get,Set};
use Illuminate\Support\Facades\Auth;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Tld};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{AccountChecklist, RegistrarFacts, StaffSettingsWrites};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{Accounts, Profiles, RegistrarRegistry};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Support\UnexpectedError;
final class SettingsActions
{
    /** Each switch clicks straight through; the audit keeps who, when, before and after. Popups: spends money or stops sales. */
    /** The largest margin the pricing dialogs take, as a percentage or a USD amount per year. Larger is almost always a typo. */
    private const MARGIN_MAX=500;
    /** Keep one snapshot per form, including empty arrays and absent rows. */
    private static function cached(\Closure $read): \Closure
    {
        $loaded=false;$value=null;
        return static function()use($read,&$loaded,&$value){
            if(!$loaded){$value=$read();$loaded=true;}
            return $value;
        };
    }
    /** Visibility only. Writers authorize afresh. */
    private static function canSee(string $permission): bool { return Staff::can($permission); }
    /** Why a margin can't be used, or null when it can. Matches the field's own rules so the preview never shows a price for it.
     * The server takes the exact text, so a sign or spaces around the number are refused here too. The limit applies to a new
     * margin only: a larger saved one, which the server takes, stays usable for other edits in its own mode (800% is not $800). */
    private static function margin(mixed $value, mixed $saved = null, ?string $mode = null, ?string $savedMode = null): ?string
    {
        if($value===null||is_string($value)&&trim($value)===''){return 'Enter a margin.';}
        if(!is_scalar($value)){return 'Enter a number.';}
        $value=(string)$value;
        if(str_starts_with(trim($value),'-')){return 'Enter 0 or more.';}
        if(!preg_match('/^[0-9]+(\.[0-9]+)?$/D',$value)){return 'Enter a number.';}
        $kept=is_string($saved)&&is_numeric($saved)&&$mode===$savedMode&&bccomp($value,$saved,2)===0;
        if(!$kept&&bccomp($value,(string)self::MARGIN_MAX,2)>0){return 'Enter '.self::MARGIN_MAX.' or less.';}
        return preg_match('/\.[0-9]{3,}$/',$value)?'Use at most two decimal places.':null;
    }
    /** The one plain sentence a settings dialog opens with, or null when its title and fields say it all. Detail lives in details(). */
    public static function description(string $name): ?string
    {
        return match($name){
            'override'=>'Issued invoices keep their prices.',
            'seller'=>'Existing domains stay with their registrar.',
            'import'=>'Gets current costs from the registrar for the TLDs this account sells.',
            'call_limits'=>'Shared by every connection using this login. A limit below current usage stops calls until usage drops.',
            default=>null,
        };
    }
    /** The chooser shows the sales effect once staff select a registrar and the orders it should take. */
    private static function sellerDescription(int $tld, ?int $seller, bool $selectable): string
    {
        if ($selectable) {
            return self::description('seller');
        }
        return $seller === null ? '' : 'Removing the registrar stops new orders for .'.Tld::findOrFail($tld)->tld
            .'. '.self::description('seller');
    }

    private static function sellerSalePreview(string $ending, ?int $current, array $choices, Get $get): ?Value
    {
        $selected = (int) $get('seller');
        $register = (bool) $get('register');
        $transfer = (bool) $get('transfer');
        $carts = $current === null || $current === $selected ? '' :
            ' Checkout removes .'.$ending.' from carts that used the previous registrar.';
        if (!$selected || !$register && !$transfer) {
            return $current === null ? null : Value::state(State::NotForSale, Reader::Staff,
                'New orders stop after saving. Checkout removes .'.$ending.' from open carts.');
        }
        if ($choices[$selected]['disabled'] ?? true) {
            return null;
        }
        try {
            $preview = SalesSetup::routed()?->preview($selected, [$ending], [
                'register' => $register, 'transfer' => $transfer, 'longest' => null, 'pricing' => 'keep',
            ]);
        } catch (\DomainException|\InvalidArgumentException) {
            $preview = null;
        }
        $row = $preview['rows'][$ending] ?? null;
        if ($row === null || $row['status'] === 'blocked') {
            return Value::state(State::NeedsReview, Reader::Staff, $row === null
                ? 'Check the registrar account and its saved prices.'
                : SalesSetupReview::blocked($row['reason']));
        }
        $state = SalesSetupReview::saleState($row);
        if ($state === State::Checking) {
            return Value::fact(Fact::entered('Checks after saving'), 'Confirm to queue the registrar check. Sales start when the checks pass.'.$carts);
        }
        $note = match ($state) {
            State::ForSale => self::sellerPriceOnSave($row['prices']),
            default => $row['account_off'] ? SalesSetupReview::accountOff($row).' for this account.'
                : 'Check the registrar account and its prices before selling.',
        };
        return Value::state($state, Reader::Staff, $note.$carts);
    }

    private static function sellerPriceOnSave(array $prices): string
    {
        $term = SalesSetupReview::firstSale($prices);
        [$action, $years] = explode(':', $term);
        $price = Fact::money($prices[$term]['after'], code: true);
        $order = $action === 'register' ? 'a '.$years.'-year registration' : 'a transfer';
        return 'Sales are available immediately after saving. The price for '.$order.' is '.$price->text.'.';
    }
    /** The rest of what staff may want to know, behind the dialog's "?" helper. Null when the sentence says it all. */
    public static function details(string $name): ?string
    {
        return match($name){
            'tld_settings'=>'More years or turning sales back on must match this account’s setup. Renewals stay on while customers own this TLD.',
            'seller'=>'Renewals stay with the registrar that holds the domain. If this one can’t sell, no other takes over. On some test accounts, this TLD’s cart items from the old registrar are removed.',
            'configure'=>'Credentials are saved encrypted. The registrar and Test or Live mode stay fixed. You can rotate the key on this account.',
            default=>null,
        };
    }
    /** Shared pricing inputs, including margin validation and reset when its unit changes. */
    public static function pricingRuleFields(\Closure $rule, \Closure $own, bool $allowFixed = true,
        string $methodLabel = 'Pricing', bool $requireFixed = false): array
    {
        $fields = [];
        $markupUnit = static fn(mixed $mode): ?string => match ($mode) {
            'markup_percent', 'markup_fee_percent' => 'percent',
            'markup_amount' => 'usd',
            default => null,
        };
        // Remember the markup's unit while fixed pricing hides the input.
        $fields[]=Hidden::make('last_markup_unit')->default(fn()=>$markupUnit($rule()['mode']??null))->dehydrated(false);
        $fields[]=Select::make('mode')->label($methodLabel)->options(['markup_percent'=>'Percentage markup on cost','markup_fee_percent'=>'Markup on cost and card fee','markup_amount'=>'Dollar markup on cost',
            // One own price for every TLD ignores each TLD's cost, so own prices are set per TLD only.
            ...($allowFixed?['fixed'=>'Fixed price']:[])])->required()->live()->default(fn()=>$rule()['mode']??null)->visible($own)
            ->afterStateUpdated(static function (mixed $state, Get $get, Set $set) use ($markupUnit): void {
                $unit = $markupUnit($state);
                if ($unit === null) {
                    return;
                }
                $previous = $get('last_markup_unit');
                if ($previous !== null && $previous !== $unit) {
                    $set('markup', null);
                }
                $set('last_markup_unit', $unit);
            });
        $fields[]=TextInput::make('markup')->label('Markup')->prefix(fn($get)=>$get('mode')==='markup_amount'?'$':null)->suffix(fn($get)=>$get('mode')==='markup_amount'?null:'%')->default(fn()=>$rule()['markup']??null)->required()->maxLength(12)->live(debounce:500)
            ->rule(static fn($get):\Closure=>static function(string $attribute,mixed $value,\Closure $fail)use($rule,$get):void{if(($error=self::margin($value,$rule()['markup']??null,$get('mode'),$rule()['mode']??null))!==null){$fail($error);}})
            ->visible(fn($get)=>$own($get)&&$get('mode')!=='fixed');
        $fields[]=Select::make('round_up')->label('Rounding')->options(PricingRule::ROUNDING_LABELS)->default(fn()=>$rule()['round_up']??null)->required()->live()
            ->visible(fn($get)=>$own($get)&&$get('mode')!=='fixed');
        foreach(['register'=>'Register','renew'=>'Renew','transfer'=>'Transfer'] as $key=>$label){$fields[]=TextInput::make('fixed_'.$key)->label($key==='register'?'First registration year':$label.' price per year')->prefix('$')->default(fn()=>$rule()['fixed'][$key]??null)->maxLength(14)->required($requireFixed)->live(debounce:500)
            ->visible(fn($get)=>$own($get)&&$get('mode')==='fixed');}
        return $fields;
    }
    /** One account setup action, keyed by its name (e.g. "processing"). $at names the field its dialog opens at, when it isn't the first. */
    public static function setup(int $server,string $stamp,string $name,?string $at=null): Action
    { return self::make($server,null,$stamp,true,[$name],$at)[0]; }
    /** Default pricing and the card fee, shared by every account. Its stamp reads every account, so it is taken when the dialog opens. */
    public static function defaultPricing(): Action
    { return self::make(Review::ALL_ACCOUNTS,null,fn()=>Review::stamp(Review::ALL_ACCOUNTS,null),true,['default_pricing'])[0]; }
    public static function make(int $server,?int $tld,string|\Closure $stamp,bool $setup=false,?array $only=null,?string $at=null): array
    {
        $out=[];$names=$setup?['configure','probe','call_limits','processing','sales','default_pricing']:['override','tld_settings','seller'];
        if($only!==null){$names=array_values(array_intersect($names,$only));}
        $target=fn()=>\App\Models\Server::find($server)?->name ?? 'Server #'.$server;
        foreach($names as $id){
            $name=$id;$switch=in_array($id,['processing','sales'],true);$on=fn()=>self::switchOn($server,$name);
            $fields=[Hidden::make('review_key')->default(fn()=>Review::ticket((int)Auth::id(),$server,$tld,$name,$switch?Review::stamp($server,$tld):value($stamp)))];
            if(in_array($name,['default_pricing','override'],true)){array_push($fields,...self::pricingFields($name,$server,$tld,$stamp));}
            if($name==='tld_settings'){array_push($fields,...self::termFields($server,$tld));}
            $sellerSubmit=true;$submitLabel='Confirm';$cancelLabel=null;$submitAction=null;
            if($name==='seller'){
                ['fields'=>$sellerFields,'policy'=>$policy,'selectable'=>$selectable,'submit'=>$sellerSubmit,'submitLabel'=>$submitLabel,'cancelLabel'=>$cancelLabel,'submitAction'=>$submitAction]=self::sellerForm($tld);
                array_push($fields,...$sellerFields);
            }
            if($name==='configure'){array_push($fields,...self::connectionFields($server));}
            if($name==='call_limits'){array_push($fields,...self::callLimitFields($server,$at));}
            if(!in_array($name,['default_pricing','override',...Review::NO_REASON],true)){$fields[]=FieldRules::reason()->visible($sellerSubmit);}
            if(($help=self::details($name))!==null){(collect($fields)->last(fn($f)=>$f instanceof Checkbox&&in_array($f->getName(),['verified','confirmed'],true))
                ??collect($fields)->first(fn($f)=>$f instanceof Select||$f instanceof Textarea))?->hintAction(HelpHint::make($help));}
            $processing=fn()=>(bool)Account::where('server_id',$server)->first()?->processing_enabled;
            $cannotEnable=fn()=>$name==='processing'&&!$on()&&!app(AccountBindings::class)->configurationAvailable($server);
            $registrar=fn()=>AccountPageReads::get(self::class.'.registrar', $server, fn()=>Account::where('server_id',$server)->value('registrar_key'));
            // Setup buttons that can't run are hidden, not disabled (layout.md section 6).
            $blocked=fn()=>$cannotEnable()||($name==='configure'&&!app(StaffSettingsWrites::class)->connectionAvailable($registrar()))||($name==='probe'&&!app(StaffSettingsWrites::class)->connectionAvailable((string)$registrar()))||($name==='call_limits'&&!Profiles::of($registrar())?->editableCallLimits);
            $turn=fn()=>$on()?'Turn off':'Turn on';
            // Turning New sales off offers the whole move to the account that can take the most. The write counts again.
            $plan=self::cached(static fn():?array=>$name==='sales'&&$on()?SalesSetup::routed()?->salesOff($server):null);
            $moves=static fn():bool=>($plan()['to']??null)!==null;
            $warning=self::cached(static fn():?string=>match(true){$name==='processing'=>self::requestsWarning($server),$on()=>($p=$plan())===null||$p['to']===null&&!$processing()?null:TldRegistrar::salesSwitch($p),default=>self::salesReturn($server)});
            $label=$setup?fn()=>self::setupLabel($name,$registrar()!==null):Review::ACTIONS[$name];
            // Filament adds its own sentence to a confirmation with no description, so those dialogs open as plain forms. Turning requests on is no warning either.
            $probeWarning=fn()=>Profiles::of($registrar())?->probeWarning;
            $description=match(true){
                $switch=>$warning,
                $name==='probe'=>$probeWarning,
                $name==='override'=>fn()=>$target().'. Issued invoices keep their prices.',
                $name==='configure'=>static function(Action $action): ?string {
                    $key=$action->getRawData()['registrar']??null;
                    return is_string($key)?Profiles::of($key)?->connectionWarning:null;
                },
                $name==='seller'&&$tld!==null=>fn()=>self::sellerDescription((int)$tld,$policy()?->server_id,$selectable()),
                default=>self::description($name),
            };
            $confirm=match(true){$name==='call_limits'=>false,$switch=>$on,$name==='probe'=>fn()=>$probeWarning()!==null,default=>self::description($name)!==null};
            $pricingDialog=in_array($name,['default_pricing','override'],true);
            $out[]=Action::make($id.($setup&&$server!==Review::ALL_ACCOUNTS?'_'.$server:''))->label($label)->color(fn()=>$name==='processing'&&$processing()||$name==='sales'&&$on()?'danger':'gray')->modalWidth(match($name){'call_limits'=>null,'default_pricing','override','sales'=>'2xl',default=>'lg'})
                ->visible(fn()=>!($setup&&$blocked())&&(!in_array($name,Review::PUBLISHES,true)||self::canSee(Review::permission('publish')))&&self::canSee(Staff::POLICY)&&(collect(Review::rights($name))->every(fn($right)=>self::canSee($right))||($name==='override'&&self::canSee(Review::permission('remove_override')))))
                ->requiresConfirmation($confirm)->extraModalWindowAttributes($pricingDialog?['class'=>'domains-price-dialog']:[],merge:true)
                ->stickyModalFooter($pricingDialog)->modalAlignment($switch?\Filament\Support\Enums\Alignment::Center:($pricingDialog?\Filament\Support\Enums\Alignment::Start:null))->modalFooterActionsAlignment($switch?\Filament\Support\Enums\Alignment::Center:null)->modalIcon($name==='probe'?self::READ_ICON:null)->modalIconColor($name==='probe'?'gray':null)->modalHeading($setup?fn()=>$switch?$turn().($name==='sales'?' new sales?':' registrar requests?'):self::setupHeading($name,$registrar()!==null):$label)
                ->modalHidden(fn()=>$name==='sales'&&$warning()===null)->modalDescription($description)
                ->modalSubmitActionLabel($setup?fn()=>$switch?$turn().($moves()?' and move':''):self::submitLabel($name,$registrar()!==null):($name==='override'?'Save and publish':$submitLabel))->modalCancelActionLabel($cancelLabel)
                ->modalSubmitAction($submitAction)->extraModalFooterActions(fn(Action $action)=>$moves()?[$action->makeModalSubmitAction('stay',['stay'=>true])->label('Turn off')]:[])
                ->schema($switch?[$fields[0],self::direction($on),...($name==='sales'?[Hidden::make('seller')->default(fn()=>$plan()['to']??null)]:[])]:$fields)
                ->action(function(#[\SensitiveParameter] array $data,array $arguments,$livewire)use($name,$server,$tld,$setup,$switch){
                    try{
                        if($switch){
                            $on=($data['on']??null)===true;
                            if(self::stood($server,$name,$on)){$livewire->redirect(\Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount::getUrl(['account'=>$server]));return;}
                            $data=[...$data,'enabled'=>$on,'confirmed'=>true,'reason'=>match(true){$name==='sales'=>'',$on=>'Turned on',default=>'Turned off'},...(($arguments['stay']??false)?['seller'=>null]:[])];
                        }

                        $default=$name==='override'&&($data['pricing']??null)==='default';
                        $r=new Review((int)Auth::id(),$server,$tld,$default?'remove_override':$name,(string)($data[$default?'default_key':'review_key']??''),trim((string)($data['reason']??'')));
                        $summary=app(StaffSettingsWrites::class)->run($r,$data);
                        $account=Account::where('server_id',$server)->first();
                        Notification::make()->status(($summary['audit_failed']??false)||($summary['failed']??[])!==[]||($summary['pending']??false)?'warning':'success')->title(self::savedTitle($name,$summary,$account,$setup))
                            ->body(match($name){'default_pricing'=>self::published($summary),
                                'call_limits'=>'Further calls wait while usage is at or above a limit.',default=>null})->send();
                        if($switch){$livewire->redirect(\Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount::getUrl(['account'=>$server]));}
                    }catch(\Throwable $error){
                        $words=UnexpectedError::explain($error,$name.' setting',$tld??$server);
                        if($name==='call_limits'){Notification::make()->danger()->title("Couldn't save call limits")->body($words)->send();return;}
                        $notice=SettingsRefusals::refused($error,$name,$data,$server,$tld);
                        if($setup&&$name!=='probe'&&$notice->getTitle()!==SettingsRefusals::KEY_NOT_SAVED){$notice->title("Couldn't save");}
                        $notice->send();}
                    finally{$livewire->mountedActions=[];}
                });
        }
        return $out;
    }
    /** The pricing form for Default pricing or one TLD: its saved rule, the card fee and what customers pay. */
    private static function pricingFields(string $name,int $server,?int $tld,string|\Closure $stamp): array
    {
        $fields=[];
        // Saving writes rule and fee together. The form shows only the rule's own fields, so no fee may swap them for the built-in rule.
        $savedRule=self::cached(static function()use($tld,$name,$server):array{
            $kind='default';
            try{
                $t=$tld&&$name==='override'?Tld::findOrFail($tld):null;
                if($t){$kind='pricing';$kind=SettingsCatalogue::ruleKind($t);}
                $rule=SettingsCatalogue::savedRule($server,$t);
                return ['rule'=>$rule,'error'=>null];
            }catch(\Throwable){return ['rule'=>null,'error'=>TldFacts::ruleProblem(['invalid_rule_kind'=>$kind],$name)];}
        });
        $rule=static fn()=>$savedRule()['rule'];
        $fields[]=\Filament\Schemas\Components\Text::make(fn()=>$savedRule()['error'])
            ->key('invalid_saved_rule')->visible(fn()=>$savedRule()['error']!==null);
        $default=self::cached(static function(){try{return (new PricingRules)->defaultRule();}catch(\Exception){return null;}});
        $own=static fn($get)=>$name!=='override'||$get('pricing')!=='default';
        if($name==='override'){
            // "Use Default pricing" saves as remove_override, so it keeps that permission and history label.
            $fields[]=Hidden::make('default_key')->default(fn()=>Review::ticket((int)Auth::id(),$server,$tld,'remove_override',value($stamp)));
            $fields[]=Radio::make('pricing')->label('Pricing')->inline()->live()->required()
                ->options(fn()=>array_filter(['default'=>'Default'.($default()===null?' (not readable)':''),'custom'=>'Custom'],
                    fn($key)=>self::canSee(Review::permission($key==='default'?'remove_override':'override')),ARRAY_FILTER_USE_KEY))
                ->default(fn()=>(SettingsCatalogue::usesDefault($tld)&&self::canSee(Review::permission('remove_override')))||!self::canSee(Review::permission('override'))?'default':'custom');
        }
        array_push($fields,...self::pricingRuleFields($rule,$own,allowFixed:$name!=='default_pricing',methodLabel:'Pricing method'));
        $saved=self::cached(static function():?array{try{return CardFee::read();}catch(\Exception){return null;}});
        if($name==='default_pricing'){
            $fields[]=\Filament\Schemas\Components\Group::make([
                TextInput::make('fee_percent')->label('Card fee')->suffix('%')->default(fn()=>$saved()['percent']??null)->required()->maxLength(6)->live(debounce:500)
                    ->hintAction(HelpHint::make('Estimated per payment. International cards and refunds can cost more.')),
                TextInput::make('fee_fixed')->label('Fixed fee')->prefix('$')->default(fn()=>$saved()['fixed']??null)->required()->maxLength(12)->live(debounce:500),
            ])->columns(['default'=>2])->extraAttributes(['class'=>'domains-fee-pair']);
        }
        $fields[]=FieldRules::reason();
        $newFee=static fn($get)=>CardFee::validate(['percent'=>$get('fee_percent'),'fixed'=>$get('fee_fixed')]);
        $entered=static function($get)use($name,$default,$saved,$newFee,$rule):?array{
            if($name==='override'&&$get('pricing')==='default'){return $default();}
            if($get('mode')!=='fixed'&&self::margin($get('markup'),$rule()['markup']??null,$get('mode'),$rule()['mode']??null)!==null){return null;}
            try{return PricingRule::validate(['mode'=>$get('mode'),'markup'=>$get('markup')??'0','round_up'=>$get('round_up')??'none',
                'fixed'=>['register'=>$get('fixed_register'),'renew'=>$get('fixed_renew'),'transfer'=>$get('fixed_transfer')],
                ...($get('mode')==='markup_fee_percent'?['card_fee'=>$name==='override'?$saved():$newFee($get)]:[])]);}
            catch(\Exception){return null;}
        };
        $pays=fn($get)=>($r=$entered($get))!==null?PricingRule::describe($r,true)
            :($get('mode')!=='fixed'&&($bad=self::margin($get('markup'),$rule()['markup']??null,$get('mode'),$rule()['mode']??null))!==null?$bad:'Enter prices to see what customers pay.');
        if($name==='override'){$fields[]=\Filament\Schemas\Components\Text::make(fn($get)=>$pays($get))->key('formula');$fields[]=\Filament\Schemas\Components\Html::make(fn($get)=>self::preview($tld,$entered($get)))->key('preview');}
        else{
            $reach=self::cached(static fn()=>self::reach());
            $feeMoves=static function($get)use($saved,$newFee):bool{try{return $newFee($get)!==$saved();}catch(\Exception){return false;}};
            $fields[]=\Filament\Schemas\Components\Html::make(static function($get)use($entered,$newFee){
                try{
                    if(!($rule=$entered($get))||!Staff::can(Staff::COSTS)){return '';}
                    $fee=$newFee($get);$cost='8.95';$price=\Paymenter\Extensions\Servers\Domains\Catalogue\Retail::marked($cost,$rule);
                    $profit=CardFee::profit($price,$cost,$fee);
                    $charge=bcsub($price,CardFee::profit($price,'0',$fee),4);
                    return new \Illuminate\Support\HtmlString(view('domains::admin.price-example',compact('cost','price','charge','profit'))->render());
                }catch(\InvalidArgumentException){return '';}
            })->key('example');
            $fields[]=\Filament\Schemas\Components\Text::make(fn()=>self::reachDefault($reach()))->key('reach');
            $fields[]=\Filament\Schemas\Components\Text::make(fn()=>$reach()['own'].' '.($reach()['own']===1?'TLD':'TLDs').' with '.($reach()['own']===1?'its':'their').' own pricing '.($reach()['own']===1?'counts':'count').' the card fee and also '.($reach()['own']===1?'changes':'change').'.')->key('reach_own')->visible(fn($get)=>$reach()['own']>0&&$feeMoves($get));
            $fields[]=\Filament\Schemas\Components\Text::make(fn()=>'Off in Paymenter, so skipped: '.implode(', ',$reach()['off']).'. Prices there catch up once it is back on.')->key('reach_off')->visible(fn()=>$reach()['off']!==[]);
        }
        return $fields;
    }
    /** A TLD's terms and sale switches, offered within what the account's saved terms allow. */
    private static function termFields(int $server,?int $tld): array
    {
        $fields=[];
        // Offer only what the saved account terms allow; the writer still checks every change.
        $allowed=self::cached(static fn()=>self::allowedTerms($server,$tld));
        $fields[]=\Filament\Schemas\Components\Text::make(fn()=>($a=$allowed())===null?'':($a['register']===[]?'This account is not set up to sell new .'.$a['ending'].' registrations. Change sales in TLDs & pricing.':'This account is set up to sell .'.$a['ending'].' for '.self::years($a['register']).'. Change years in TLDs & pricing.'))->key('allowed')->visible(fn()=>$allowed()!==null);
        foreach(['min_years'=>'Minimum registration years','max_years'=>'Maximum registration years'] as $key=>$label){
            $max=fn()=>$key==='min_years'?TermSupport::MIN_YEARS:($allowed()['max']??TermSupport::MAX_YEARS);
            $fields[]=TextInput::make($key)->label($label)->integer()->minValue(TermSupport::MIN_YEARS)->maxValue($max)->required()->default(fn()=>SettingsCatalogue::setting($tld,$key))
                ->validationMessages(['min'=>fn()=>'Pick from '.TermSupport::MIN_YEARS.' to '.$max().'.','max'=>fn()=>'Pick from '.TermSupport::MIN_YEARS.' to '.$max().'.']);
        }
        foreach(['enabled'=>'For sale','register'=>'Allow registrations','transfer'=>'Allow transfers','renew'=>'Allow renewals'] as $key=>$label){
            $column=match($key){'enabled'=>'enabled',default=>$key.'_enabled'};
            $field=Checkbox::make($key)->label($label)->default(fn()=>SettingsCatalogue::setting($tld,$key));
            if(in_array($key,['register','transfer'],true)){
                $refused=static fn()=>($a=$allowed())!==null&&!$a[$key.'_allowed']&&!Tld::findOrFail($tld)->$column;
                $field->disabled($refused)->helperText(fn()=>$refused()?($key==='register'?'Registrations':'Transfers').' are not set up for .'.$allowed()['ending'].' on this account. Change sales in TLDs & pricing.':null);
            }
            $fields[]=$field;
        }
        $fields[]=\Filament\Schemas\Components\Text::make('These switches control new sales here. They do not renew domains at the registrar.');
        $fields[]=Checkbox::make('verified')->label('I checked these against this account’s setup');
        return $fields;
    }
    /** Who sells a TLD's new orders: the registrar choice, its saved policy, and whether the dialog can submit it. */
    private static function sellerForm(?int $tld): array
    {
        $fields=[];
        $policy=self::cached(static fn()=>\Paymenter\Extensions\Servers\Domains\Models\SalesPolicy::where('tld',Tld::findOrFail($tld)->tld)->first());
        $choices=static function(bool $register,bool $transfer)use($tld):array {
            static $results=[];
            $key=(int)$register.':'.(int)$transfer;
            return $results[$key]??=TldRegistrar::choices($tld,$register,$transfer);
        };
        $proposed=fn(Get $get)=>$choices((bool)$get('register'),(bool)$get('transfer'));
        $selectable=fn()=>TldRegistrar::selectable($choices(false,false))
            ||TldRegistrar::selectable($choices(false,true));
        $hasSeller=fn()=>$policy()?->server_id!==null;
        $sellerSubmit=fn()=>$selectable()||$hasSeller();
        $submitLabel=fn()=>$selectable()?'Confirm':'Remove registrar';
        $cancelLabel=fn()=>$sellerSubmit()?'Cancel':'Close';
        $submitAction=static function(Action $action,$livewire)use($sellerSubmit,$choices): Action|false {
            if(!$sellerSubmit()){return false;}
            $data=$livewire->getMountedAction()?->getRawData()??[];
            $selected=$data['seller']??null;
            return $action->disabled(filled($selected)
                &&($choices((bool)($data['register']??false),(bool)($data['transfer']??false))[(int)$selected]['disabled']??true));
        };
        $fields[]=Text::make(fn(Get $get)=>TldRegistrar::choiceSummary($proposed($get)));
        $fields[]=Select::make('seller')->label('Registrar for new orders')
            ->options(fn(Get $get)=>array_map(static fn($row)=>$row['label'],$proposed($get)))
            ->disableOptionWhen(fn($value,Get $get)=>$proposed($get)[(int)$value]['disabled']??true)
            ->placeholder('None')->default(fn()=>$policy()?->server_id)->live()->visible($sellerSubmit)->dehydratedWhenHidden();
        $fields[]=Checkbox::make('register')->label('Allow registrations')->default(fn()=>$policy()?->register_enabled??false)->live()->visible($selectable)->dehydratedWhenHidden();
        $fields[]=Checkbox::make('transfer')->label('Allow transfers')->default(fn()=>$policy()?->transfer_enabled??false)->live()->visible($selectable)->dehydratedWhenHidden();
        $fields[]=View::make('domains::admin.seller-sale-preview')->visible($selectable)
            ->viewData(fn (Get $get) => ['preview' => self::sellerSalePreview(
                Tld::findOrFail($tld)->tld, $policy()?->server_id, $proposed($get), $get)]);
        return ['fields'=>$fields,'policy'=>$policy,'selectable'=>$selectable,'submit'=>$sellerSubmit,'submitLabel'=>$submitLabel,'cancelLabel'=>$cancelLabel,'submitAction'=>$submitAction];
    }
    /** The registrar login for an account. */
    private static function connectionFields(int $server): array
    {
        $fields=[];
        $fields[]=Select::make('registrar')->label('Registrar')->options(Accounts::NAMES)->default(fn()=>Account::where('server_id',$server)->value('registrar_key'))->live()->required();
        $fields[]=Select::make('environment')->label('Account type')->options(['test'=>'Test','live'=>'Live'])->default(fn()=>Account::where('server_id',$server)->value('environment')??'test')->required();
        foreach(RegistrarRegistry::CREDENTIAL_KEYS as $registrar=>$keys){
            $labels=Profiles::of($registrar)->credentialLabels;
            foreach($keys as $key){$fields[]=TextInput::make($key)->label($labels[$key])->password()->revealable()->autocomplete('one-time-code')->maxLength(RegistrarRegistry::CREDENTIAL_MAX)->visible(fn($get)=>$get('registrar')===$registrar)->required();}
        }
        return $fields;
    }
    /** The account's saved call limits. */
    private static function callLimitFields(int $server,?string $at): array
    {
        $fields=[];
        $account=Account::where('server_id',$server)->firstOrFail();
        $limits=RegistrarRegistry::callLimits($account);
        $test=$account->environment==='test';
        // Filament casts numeric fields to floats after validating integer input.
        $fields[]=TextInput::make('day')->label('Daily call limit')->default($limits['day']??null)->required()->integer()->minValue(1)->maxValue(RegistrarRegistry::CALL_LIMIT_MAX)
            ->dehydrateStateUsing(static fn($state):int=>(int)$state)
            ->helperText($test?'Counts sends in this 24-hour window.':'Resets at midnight UTC.');
        $fields[]=TextInput::make('minute')->label('Calls per minute')->default($limits['minute']??null)->required()->integer()->minValue(1)->maxValue(RegistrarRegistry::CALL_LIMIT_MAX)
            ->dehydrateStateUsing(static fn($state):int=>(int)$state)->hintAction(HelpHint::make('Higher lets more visitors search at once.'))
            ->autofocus($at==='minute');
        return $fields;
    }
    /** The toast title after a save. A Default pricing save that left some TLDs unpublished says so, beside its warning colour. */
    public static function savedTitle(string $name,?array $summary,?Account $account,bool $setup): string
    {
        return match(true){($summary['audit_failed']??false)=>"Saved, but the result wasn't recorded",$name==='processing'=>$account?->processing_enabled?'Requests on':'Requests off',$name==='sales'=>$account?->sales_enabled?'New sales on':'New sales off',$name==='probe'=>'Connection works',
            $name==='call_limits'=>'Call limits saved',$name==='override'=>'Prices published',$name==='default_pricing'&&($summary['failed']??[])!==[]=>'Saved. Some prices not published',$setup=>'Saved',default=>'Change recorded'};
    }
    /** A read that changes nothing gets a plain icon, not the warning triangle kept for changes that spend money or stop sales. */
    private const READ_ICON='heroicon-o-signal';
    /** Sync needs an account whose price list we can read. */
    public static function syncOffered(?Account $account): bool
    { return SettingsCatalogue::syncReadable($account); }
    /** One Sync prices button in a head: one account syncs, several open a menu of their names. @param list<int> $servers @return list<Action|ActionGroup> */
    public static function syncMenu(array $servers): array
    { return count($servers)<2?array_map(fn(int $s)=>self::syncAll($s),$servers):[ActionGroup::make(array_map(fn(int $s)=>self::syncAll($s,true),$servers))->label('Sync prices')->button()->color('gray')->icon('heroicon-m-chevron-down')->iconPosition('after')->dropdownTeleport()]; }
    /** Even on a TLD page, Sync prices reads every TLD on the account. $named labels it with the account alone, as a Sync prices menu item. */
    public static function syncAll(int $server,bool $named=false,?string $tld=null): Action
    {
        return Action::make('sync_prices_'.$server)->label(fn()=>$named?(\App\Models\Server::find($server)?->name ?? 'Server #'.$server):'Sync prices')->color('gray')
            ->visible(fn()=>self::canSee(Staff::POLICY)&&self::canSee(Review::permission('import'))&&self::syncOffered(Account::page($server)))
            ->requiresConfirmation()->modalHeading($tld===null?'Sync prices':'Sync prices for every TLD on this account?')
            ->modalDescription(fn()=>$tld===null?self::description('import'):'Gets current costs from the registrar for every TLD this account sells, not only .'.$tld.'. It runs in the background.')
            ->modalSubmitActionLabel('Sync prices')
            ->fillForm(fn()=>['review_key'=>Review::ticket((int)Auth::id(),$server,null,'import',Review::stamp($server,null))])
            ->schema([Hidden::make('review_key')])
            ->action(function(#[\SensitiveParameter] array $data,$livewire)use($server){
                try{
                    self::syncPrices($server,(string)($data['review_key']??''),$livewire);
                }catch(\Throwable $error){
                    UnexpectedError::log($error,'price sync',$server);
                    Notification::make()->danger()->title("Couldn't sync prices")->body(SettingsRefusals::refusal($error,'import',[],$server))->send();
                }finally{$livewire->mountedActions=[];}
            });
    }
    /** Manual sync keeps the account's retry delay. Report the saved result after the reviewed request. */
    public static function syncPrices(int $server,string $key,\Livewire\Component $page): void
    {
        if(($refusal=AccountReadBudget::loginRefused($server))!==null){
            [$reason,$step]=RegistrarFacts::refusedLogin((string)Account::where('server_id',$server)->value('registrar_key'),$refusal);
            Notification::make()->danger()->title("Couldn't sync prices")->body(RegistrarFacts::linked($reason.' '.($step??'Edit API credentials.'),'Edit API credentials',$server))->send();return;
        }
        SettingsCatalogue::queueSync((int)Auth::id(),$server,$key);
        $progress=StaffCatalogue::routed()?->progress($server);
        $failure=$progress['failure']??null;
        $due=$progress['due_at']??null;
        if($failure!==null&&($due===null||$due>app(Clock::class)->now()->getTimestamp())){
            $next=$due===null?(TldFacts::syncStep($failure)?:'Check this registrar account on Registrars.'):'Next update '.StaffTime::at((int)$due).'.';
            $cause=strtok(TldFacts::currentCause($server,$failure),'.');
            Notification::make()->warning()->title('Price sync delayed')->body($cause.'. '.$next)->send();
            return;
        }
        $page->priceReads[$server]=['started'=>app(Clock::class)->now()->getTimestamp()];
        Notification::make()->success()->title('Price sync queued')->send();
    }
    /** Live preview: each sold term's cost, current price and the price saving would publish. */
    private static function preview(?int $tld,?array $rule): \Illuminate\Support\HtmlString
    {
        $t=$tld?Tld::find($tld):null;
        if($t===null||$rule===null){return new \Illuminate\Support\HtmlString('');}
        try{$rows=SettingsCatalogue::preview($t,$rule);}catch(\Throwable){$rows=[];}
        if($rows===[]){return new \Illuminate\Support\HtmlString('<p>Exact registrar costs missing. '.e(TldFacts::refreshText(TldFacts::snapshot($t)['refresh']??[])).'</p>');}
        $registrarRequirement=self::cached(fn()=>self::previewRegistrarRequirement($t));
        $costs=Staff::can(Staff::COSTS);
        try{$fee=$costs?CardFee::read():null;}catch(\InvalidArgumentException|\DomainException){$fee=null;}
        $notices=$steps=$annual=$longer=$years=[];$changes=$losses=0;$compare=false;
        foreach($rows as $row){
            $note=self::previewNote($row,$t,$registrarRequirement,$steps);
            $action=$row['action'];$term=$row['term'];
            if($note!==null){$notices[$note][$action][]=$term;}
            $margin=$fee&&$row['synced']?StaffCatalogue::margin($row['new'],$row['cost'],$fee):null;
            $item=['key'=>$action.':'.$term,'label'=>$term===1?self::PRICES[$action]:$term.' years',
                'cost'=>$costs?MoneyDisplay::exact($row['cost']):null,'now'=>Fact::money($row['current'])?->text,
                'price'=>Fact::money($row['new'])?->text??'None',
                'profit'=>$margin['profit']??null,'loss'=>$margin['loses_money']??false];
            $changed=($item['now']??'None')!==$item['price'];
            if($term===1){$annual[]=$item;$compare=$compare||$changed;}
            else{$years[$term]=$term;$longer[self::PRICES[$action]][]=$item;$changes+=(int)$changed;$losses+=(int)$item['loss'];}
        }
        $html=view('domains::admin.price-preview',compact('annual','longer','costs','compare','changes','losses','years'))->render();
        $summary='';
        foreach($notices as $note=>$actions){
            $affected=[];
            foreach($actions as $action=>$terms){
                $affected[]=self::PRICES[$action].' ('.self::years($terms).')';
            }
            $summary.='<li><strong>'.e(implode(', ',$affected)).'</strong><br>'.e($note).'</li>';
        }
        return new \Illuminate\Support\HtmlString(($summary===''?'':'<ul class="domains-price-notices domains-warn">'.$summary.'</ul>').$html);
    }
    /** A price's name in the preview, the same in a table row and in the warning above it. */
    private const PRICES=['register'=>'Registration','renew'=>'Renewal','transfer'=>'Transfer'];
    private static function previewNote(array $row,Tld $t,\Closure $registrarRequirement,array &$steps): ?string
    {
        if($row['hold']===null&&$row['synced']&&$row['cost']===null){return TldFacts::NOT_OFFERED.' by this registrar for this term.';}
        if($row['hold']==='stale_price'||(!$row['synced']&&$row['action']==='renew')){
            return 'Cost out of date.';
        }
        if($row['alert']==='below_cost'){return 'Below cost. Renewals are still billed and affected domains get an alert.';}
        return match($row['hold']){
            'below_cost'=>TldFacts::BELOW_COST.': not sold. '.TldFacts::FIXES[TldFacts::BELOW_COST],
            'staff_stopped'=>'Sales are off.',
            'staff_term_stopped'=>$steps['terms']??=State::NotForSale->label().'. '.WhatYouSell::editStep('Select the TLD in TLDs & pricing and use Edit selected.'),
            'renewal_stopped'=>'Renewals are off for this TLD. Check its sales settings.',
            'seller_changed'=>'This account is not set to sell this action.',
            'account_unavailable'=>$steps['account']??=TldFacts::setupStep((int)$t->server_id),
            'unknown_facts'=>'Registrar terms are missing. Check them on the TLD page.',
            'stale_facts'=>'Registrar terms are out of date. Check them on the TLD page.',
            'unsupported_facts'=>$registrarRequirement(),
            'unsupported_term','provider_disabled'=>'A required term is not offered by this registrar. Check the TLD terms.',
            'unknown_price'=>'A required cost is missing from the registrar price feed.',
            'unpublished_price'=>'A required price is missing. Check the prices for this term and annual renewal.',
            'cost_limit'=>'Over the cost limit. '.($steps['limit']??=WhatYouSell::editStep('Check the cost limit under TLD defaults in TLDs & pricing.',Staff::COSTS)),
            null=>$row['new']===null?'Price missing. Check the costs and pricing for this term.':null,
            default=>'Check why sales are off on the TLD page.',
        };
    }
    private static function previewRegistrarRequirement(Tld $t): string
    {
        $reason=TldFacts::unmet(OfferTerms::unsupportedCause(OfferState::facts($t->catalogue_facts),(string)$t->registrar_key,(string)$t->tld));
        return $reason.'. '.TldFacts::fixText($reason,tld: $t);
    }
    /** What saving Default pricing publishes: TLDs on enabled accounts, and who waits for a price sync. */
    private static function reach(): array
    {
        $accounts=Account::get(['server_id','registrar_key','environment','stable_identity','account_fingerprint'])->keyBy('server_id');
        $off=\App\Models\Server::where('extension','Domains')->where('enabled',false)->whereIn('id',$accounts->keys())->orderBy('id')->pluck('name','id');
        $tlds=TldFacts::bound(Tld::query())->whereNotIn('server_id',$off->keys())->orderBy('tld')->get();
        $own=Pricing::own(...);
        $tlds=$tlds->filter(function(Tld $t)use($own):bool{
            try{$rule=$own($t);return $rule===null||$rule['mode']==='markup_fee_percent';}
            // The table's sell-note names unreadable own rules and their fix; they cannot follow this save.
            catch(\DomainException|\InvalidArgumentException){return false;}
        });
        $followers=$tlds->filter(fn($t)=>$own($t)===null);
        $servers=$followers->pluck('server_id')->unique()->values()->all();
        $prices=\Paymenter\Extensions\Servers\Domains\Models\Price::whereIn('server_id',$servers)->whereIn('tld',$followers->pluck('tld')->unique())->whereIn('action',Tld::ACTIONS)->where('currency','USD')->orderBy('id')->get()
            ->groupBy(fn($p)=>$p->server_id.':'.$p->registrar_key.':'.$p->account_fingerprint.':'.$p->tld);
        $freshness=CatalogueFreshness::readable();
        $clock=app(Clock::class);
        $waiting=$followers->filter(function(Tld $t)use($accounts,$freshness,$clock,$prices):bool{
            $rows=$prices->get($t->server_id.':'.$t->registrar_key.':'.$t->account_fingerprint.':'.$t->tld,collect());
            if($freshness===null||!isset($accounts[$t->server_id])){return true;}
            try{return !Pricing::currentCosts($t,$rows,$freshness,$clock);}
            catch(\Throwable){return true;}
        });
        return ['default'=>SettingsCatalogue::followers(),'own'=>$tlds->count()-$followers->count(),'waiting'=>$waiting->pluck('tld')->unique()->values()->all(),'off'=>$off->values()->all()];
    }
    private static function reachDefault(array $reach): string
    {
        return self::usedBy($reach['default']).' Issued invoices keep their prices.'.($reach['waiting']===[]?'':' Prices stay unchanged for '.\Paymenter\Extensions\Servers\Domains\Presentation\TldNames::summary($reach['waiting']).' until costs are available.');
    }
    /** One count of the TLDs on Default pricing, in the Settings row and its form. */
    public static function usedBy(int $count): string { return 'Used by '.number_format($count).' '.($count===1?'TLD':'TLDs').' for sale.'; }
    /** Notification text after changing price freshness: the TLDs whose prices are not published yet. Publishing a
     * price does not take orders while Orders are paused, so the text speaks of prices, not sales. */
    public static function republished(?array $summary): ?string
    {
        $failed=$summary['failed']??[];$left=(int)($summary['left']??0);
        $later=$left>0?'Prices for '.$left.' '.($left===1?'TLD':'TLDs').' are waiting to publish. They publish in the background. To publish one now, open Edit prices on the TLD and use Save and publish.':null;
        if($failed!==[]){return implode(' ',array_filter(['Prices for '.\Paymenter\Extensions\Servers\Domains\Presentation\TldNames::summary($failed).' are not published, so '.(count($failed)===1?'it is':'they are').' not for sale. Open Edit prices on the TLD and use Save and publish.',$later]));}
        return ($summary['pending']??false)?'Prices are waiting to publish. They publish in the background. To publish one now, open Edit prices on a TLD and use Save and publish.':$later;
    }
    /** Notification text after a Default pricing save. Each account that failed is named. */
    private static function published(array $summary): string
    {
        $count=$summary['published'];$failed=[];
        foreach($summary['failed'] as $account=>$tlds){$failed[]=$account.($tlds===[]?'':' ('.implode(', ',$tlds).')');}
        return implode(' ',array_filter([
            $count===0?'No prices changed.':'Published new prices for '.$count.' '.($count===1?'TLD':'TLDs').'.',
            $failed===[]?null:'Could not publish '.implode(', ',$failed).'. Check the exact missing cost or pricing rule on the TLD page. Sync prices is an optional retry.',
            $summary['skipped']===[]?null:'Off in Paymenter, so skipped: '.implode(', ',$summary['skipped']).'.',
            ($summary['audit_failed']??false)?"Nothing was undone: your change and any prices published stay in place. Only the record of this result couldn't be saved.":null,
        ]));
    }
    /** Whether the switch's dialog turns it off. Requests whose saved On would send again by itself count as on, so staff can turn that off for good. */
    private static function switchOn(int $server,string $name): bool
    { return ($a=Account::page($server))!==null&&($name==='sales'?$a->sales_enabled:Accounts::stands($a)); }
    /** One way for every on/off dialog. It says what it will do when it opens, and that direction is taken then, with the
     * ticket: never worked out at submit. $on: whether the dialog turns the switch off. */
    public static function direction(\Closure $on): Hidden
    { return Hidden::make('on')->default(static fn():bool=>!$on()); }
    /** The switch already stands where the dialog wanted it, so nothing is written and the page shows it as it is. */
    private static function stood(int $server,string $name,bool $on): bool
    { $a=Account::where('server_id',$server)->sole();return $name==='sales'?$a->sales_enabled===$on:($on?$a->processing_enabled:!$a->getRawOriginal('processing_enabled')); }
    /** What the Registrar requests switch does: it spends money when it goes on and stops everything when it goes off. */
    private static function requestsWarning(int $server): ?string
    {
        $a=Account::where('server_id',$server)->sole();
        return !Accounts::stands($a)?AccountChecklist::turnOn($a):'Everything stops at this registrar: new orders, renewals and changes to DNS, nameservers and contacts wait.'
            .($a->sales_enabled?' To stop only new sales, turn New sales off instead.':'');
    }
    /** The TLDs set to sell here when New sales goes on. None while requests are off, which still stop them. */
    private static function salesReturn(int $server): ?string
    {
        $n=Account::where('server_id',$server)->sole()->processing_enabled?count(SalesMove::selling($server)):0;
        return $n===0?null:number_format($n).' '.($n===1?'TLD is':'TLDs are').' set to sell here.';
    }
    private static function setupLabel(string $name,bool $connected): string
    {
        return match(true){$name==='processing'=>AccountChecklist::REQUESTS,$name==='sales'=>AccountChecklist::SALES,$name==='configure'=>$connected?'Edit API credentials':'Connect account',
            $name==='call_limits'=>'Edit',$name==='default_pricing'=>'Default pricing',default=>Review::ACTIONS[$name]??$name};
    }
    /** Dialog title: what the button does, as a question. */
    private static function setupHeading(string $name,bool $connected): string
    {
        return match(true){$name==='default_pricing'=>'Edit default pricing',$name==='call_limits'=>'Edit our call limits',
            default=>self::setupLabel($name,$connected).'?'};
    }
    private static function submitLabel(string $name,bool $connected): string
    {
        return match(true){$name==='configure'&&!$connected=>'Connect',
            $name==='probe'=>'Test connection',$name==='default_pricing'=>'Save and publish',default=>'Save'};
    }
    /** "1 to 3 years" for a run of terms, "1 or 3 years" otherwise. */
    public static function years(array $terms): string
    {
        sort($terms);$last=end($terms);
        $list=$last-$terms[0]===count($terms)-1&&count($terms)>2?$terms[0].' to '.$last:(count($terms)===1?(string)$last:implode(', ',array_slice($terms,0,-1)).' or '.$last);
        return $list.' '.($last===1?'year':'years');
    }
    /** What the saved account terms allow for one TLD, with its current bounds; null when unreadable. */
    private static function allowedTerms(int $server,?int $tld): ?array { return SettingsCatalogue::allowedTerms($server,$tld); }
    /** The real reason a change to a TLD's terms was refused, in plain words; null leaves the shared guidance. */
    public static function termsRefusal(string $message,array $data,int $server,?int $tld): ?string
    {
        $min=filter_var($data['min_years']??null,FILTER_VALIDATE_INT);$max=filter_var($data['max_years']??null,FILTER_VALIDATE_INT);
        // Pick the words first, so a refusal that is not about terms never reads the catalogue.
        $text=match($message){
            OfferTerms::WIDENING_REQUIRED=>fn(?array $a,string $ending)=>match(true){
                $a!==null&&$a['register']===[]=>'This account is not set up to sell new '.$ending.' registrations. Change this in TLDs & pricing.',
                $a!==null&&(!in_array($min,$a['register'],true)||!in_array($max,$a['register'],true))=>'This account is set up to sell '.$ending.' for '.self::years($a['register']).'. '.(count($a['register'])===max($a['register'])-min($a['register'])+1?'Pick from '.min($a['register']).' to '.max($a['register']).', or change its terms in TLDs & pricing.':'Pick only those, or change its terms in TLDs & pricing.'),
                default=>'To add years, tick the box to confirm they match this account’s setup. Check TLDs & pricing.'},
            ReviewedPublication::HOLDERS_NEED_RENEWAL=>fn(?array $a,string $ending)=>'Customers still own '.$ending.' domains here, so renewals must stay on.',
            default=>null};
        if($text===null){return null;}
        $a=self::allowedTerms($server,$tld);
        return $text($a,isset($a['ending'])?'.'.$a['ending']:'this TLD').' Nothing was saved.';
    }
}
